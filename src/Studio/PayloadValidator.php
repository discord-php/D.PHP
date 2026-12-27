<?php

declare(strict_types=1);

/*
 * This file is a part of the D.PHP project.
 *
 * Copyright (c) 2020-present David Cole <david.cole1340@gmail.com>
 *
 * This source file is subject to the GNU Affero General Public License v3.0 or later
 * that is bundled with this source code in the LICENSE.md file.
 */

namespace DPHP\Studio;

use Discord\Parts\Channel\Message\Message;

/**
 * Validates Discord message payloads against Legacy and Components V2 GA limits.
 */
final class PayloadValidator
{
    public const MAX_V2_COMPONENTS = 40;
    public const MAX_V2_TEXT_DISPLAY_CHARS = 4000;
    public const MAX_LEGACY_CONTENT_CHARS = 2000;
    public const MAX_LEGACY_EMBEDS = 10;
    public const MAX_LEGACY_EMBED_TOTAL_CHARS = 6000;
    public const MAX_LEGACY_ACTION_ROWS = 5;
    public const MAX_CUSTOM_ID_CHARS = 100;
    public const MAX_LINK_URL_CHARS = 512;

    /** @var int[] Production GA message component types */
    private const GA_MESSAGE_TYPES = [1, 2, 3, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 17];

    /** @var int[] Preview/testing message component types */
    private const PREVIEW_MESSAGE_TYPES = [24, 25, 26, 29];

    /** @var int[] Select menu component types */
    private const SELECT_TYPES = [3, 5, 6, 7, 8];

    /**
     * Validate either a CanonicalPayload or a raw decoded JSON payload array.
     *
     * @param array<string, mixed>|CanonicalPayload $input
     */
    public function validate(array|CanonicalPayload $input, bool $allowPreview = false): ValidationResult
    {
        $data = $input instanceof CanonicalPayload ? $input->toArray() : $input;

        $errors = [];
        $warnings = [];
        $componentCount = 0;
        $textDisplayChars = 0;
        $embedChars = 0;
        $customIds = [];

        $flags = isset($data['flags']) && is_int($data['flags']) ? $data['flags'] : 0;
        $isV2 = ($flags & Message::FLAG_IS_COMPONENTS_V2) !== 0;

        if ($isV2) {
            if (isset($data['content']) && is_string($data['content']) && $data['content'] !== '') {
                $errors[] = 'Root "content" is disabled when IS_COMPONENTS_V2 (32768) is set; use TextDisplay (type 10).';
            }
            if (isset($data['embeds']) && is_array($data['embeds']) && $data['embeds'] !== []) {
                $errors[] = 'Root "embeds" is disabled when IS_COMPONENTS_V2 (32768) is set; use Container (type 17).';
            }
            if (isset($data['poll']) && $data['poll'] !== null) {
                $errors[] = 'Root "poll" is disabled when IS_COMPONENTS_V2 (32768) is set.';
            }
            if (isset($data['stickers']) && is_array($data['stickers']) && $data['stickers'] !== []) {
                $errors[] = 'Root "stickers" is disabled when IS_COMPONENTS_V2 (32768) is set.';
            }

            $components = isset($data['components']) && is_array($data['components']) ? $data['components'] : [];
            if ($components === []) {
                $errors[] = 'Components V2 messages must contain at least one top-level component.';
            }

            $allowedMentionsRestricted = $this->areMentionsRestricted($data['allowed_mentions'] ?? null);
            $hasMentionSyntax = false;

            foreach ($components as $idx => $component) {
                if (! is_array($component)) {
                    $errors[] = "components[{$idx}] must be an object.";
                    continue;
                }
                $this->validateV2Component(
                    component: $component,
                    path: "components[{$idx}]",
                    insideContainer: false,
                    allowPreview: $allowPreview,
                    errors: $errors,
                    warnings: $warnings,
                    componentCount: $componentCount,
                    textDisplayChars: $textDisplayChars,
                    customIds: $customIds,
                    hasMentionSyntax: $hasMentionSyntax,
                );
            }

            if ($componentCount > self::MAX_V2_COMPONENTS) {
                $errors[] = sprintf('Components V2 messages allow at most %d components recursively (found %d).', self::MAX_V2_COMPONENTS, $componentCount);
            }
            if ($textDisplayChars > self::MAX_V2_TEXT_DISPLAY_CHARS) {
                $errors[] = sprintf('Combined TextDisplay length exceeds %d characters (found %d).', self::MAX_V2_TEXT_DISPLAY_CHARS, $textDisplayChars);
            }
            if ($hasMentionSyntax && ! $allowedMentionsRestricted) {
                $warnings[] = 'TextDisplay contains mention syntax without allowed_mentions.parse = []; mentions may ping users/roles.';
            }

            return new ValidationResult($errors, $warnings, $componentCount, $textDisplayChars, $embedChars);
        }

        // Legacy mode validation
        $content = isset($data['content']) && is_string($data['content']) ? $data['content'] : '';
        $embeds = isset($data['embeds']) && is_array($data['embeds']) ? $data['embeds'] : [];
        $components = isset($data['components']) && is_array($data['components']) ? $data['components'] : [];

        if (trim($content) === '' && $embeds === [] && $components === []) {
            $errors[] = 'Legacy message must include at least one of content, embeds, or components.';
        }

        $contentLen = mb_strlen($content);
        if ($contentLen > self::MAX_LEGACY_CONTENT_CHARS) {
            $errors[] = sprintf('Legacy content exceeds %d characters (found %d).', self::MAX_LEGACY_CONTENT_CHARS, $contentLen);
        }

        if (count($embeds) > self::MAX_LEGACY_EMBEDS) {
            $errors[] = sprintf('Legacy messages allow at most %d embeds (found %d).', self::MAX_LEGACY_EMBEDS, count($embeds));
        }

        foreach ($embeds as $idx => $embed) {
            if (! is_array($embed)) {
                $errors[] = "embeds[{$idx}] must be an object.";
                continue;
            }
            $embedChars += $this->validateEmbed($embed, "embeds[{$idx}]", $errors);
        }

        if ($embedChars > self::MAX_LEGACY_EMBED_TOTAL_CHARS) {
            $errors[] = sprintf('Combined embed text exceeds %d characters (found %d).', self::MAX_LEGACY_EMBED_TOTAL_CHARS, $embedChars);
        }

        if (count($components) > self::MAX_LEGACY_ACTION_ROWS) {
            $errors[] = sprintf('Legacy messages allow at most %d top-level ActionRows (found %d).', self::MAX_LEGACY_ACTION_ROWS, count($components));
        }

        foreach ($components as $idx => $row) {
            if (! is_array($row)) {
                $errors[] = "components[{$idx}] must be an object.";
                continue;
            }
            $type = $row['type'] ?? null;
            if ($type !== 1) {
                $errors[] = sprintf('components[%d] has type %s; legacy messages only allow top-level ActionRow (type 1). Enable IS_COMPONENTS_V2 for V2 components.', $idx, var_export($type, true));
                continue;
            }
            $componentCount++;
            $this->validateActionRow($row, "components[{$idx}]", $allowPreview, $errors, $warnings, $componentCount, $customIds);
        }

        return new ValidationResult($errors, $warnings, $componentCount, $textDisplayChars, $embedChars);
    }

    /**
     * @param array<string, mixed> $component
     * @param string[]             $errors
     * @param string[]             $warnings
     * @param array<string, true>  $customIds
     */
    private function validateV2Component(
        array $component,
        string $path,
        bool $insideContainer,
        bool $allowPreview,
        array &$errors,
        array &$warnings,
        int &$componentCount,
        int &$textDisplayChars,
        array &$customIds,
        bool &$hasMentionSyntax,
    ): void {
        $type = $component['type'] ?? null;
        if (! is_int($type)) {
            $errors[] = "{$path}.type must be an integer.";

            return;
        }

        if (! in_array($type, self::GA_MESSAGE_TYPES, true)) {
            if ($allowPreview && in_array($type, self::PREVIEW_MESSAGE_TYPES, true)) {
                $warnings[] = "{$path} uses preview component type {$type}.";
            } else {
                $errors[] = "{$path} uses unsupported or non-GA component type {$type}.";

                return;
            }
        }

        $componentCount++;

        switch ($type) {
            case 1: // ActionRow
                $this->validateActionRow($component, $path, $allowPreview, $errors, $warnings, $componentCount, $customIds);
                break;

            case 9: // Section
                $children = isset($component['components']) && is_array($component['components']) ? $component['components'] : [];
                if (count($children) < 1 || count($children) > 3) {
                    $errors[] = "{$path} (Section) must have 1 to 3 TextDisplay children.";
                }
                foreach ($children as $idx => $child) {
                    if (! is_array($child) || ($child['type'] ?? null) !== 10) {
                        $errors[] = "{$path}.components[{$idx}] must be a TextDisplay (type 10).";
                        continue;
                    }
                    $this->validateV2Component($child, "{$path}.components[{$idx}]", $insideContainer, $allowPreview, $errors, $warnings, $componentCount, $textDisplayChars, $customIds, $hasMentionSyntax);
                }
                if (! isset($component['accessory']) || ! is_array($component['accessory'])) {
                    $errors[] = "{$path} (Section) requires an accessory (Thumbnail or Button).";
                } else {
                    $accType = $component['accessory']['type'] ?? null;
                    if ($accType === 11) {
                        $componentCount++;
                        $this->validateThumbnail($component['accessory'], "{$path}.accessory", $errors);
                    } elseif ($accType === 2) {
                        $componentCount++;
                        $this->validateButton($component['accessory'], "{$path}.accessory", $errors, $warnings, $customIds);
                    } else {
                        $errors[] = "{$path}.accessory must be a Thumbnail (11) or Button (2).";
                    }
                }
                break;

            case 10: // TextDisplay
                $content = $component['content'] ?? null;
                if (! is_string($content) || trim($content) === '') {
                    $errors[] = "{$path} (TextDisplay) requires non-empty string content.";
                } else {
                    $textDisplayChars += mb_strlen($content);
                    if (preg_match('/<@[!&]?\d+>|@(?:everyone|here)\b/', $content) === 1) {
                        $hasMentionSyntax = true;
                    }
                }
                break;

            case 11: // Thumbnail
                $errors[] = "{$path} (Thumbnail) may only appear as a Section accessory.";
                break;

            case 12: // MediaGallery
                $items = isset($component['items']) && is_array($component['items']) ? $component['items'] : [];
                if (count($items) < 1 || count($items) > 10) {
                    $errors[] = "{$path} (MediaGallery) must have 1 to 10 items.";
                }
                foreach ($items as $idx => $item) {
                    $url = is_array($item) ? ($item['media']['url'] ?? null) : null;
                    if (! is_string($url) || trim($url) === '') {
                        $errors[] = "{$path}.items[{$idx}].media.url must be a non-empty string.";
                    }
                    if (is_array($item) && isset($item['description']) && is_string($item['description']) && mb_strlen($item['description']) > 1024) {
                        $errors[] = "{$path}.items[{$idx}].description exceeds 1024 characters.";
                    }
                }
                break;

            case 13: // File
                $url = $component['file']['url'] ?? null;
                if (! is_string($url) || ! str_starts_with($url, 'attachment://') || strlen($url) <= strlen('attachment://')) {
                    $errors[] = "{$path} (File) requires file.url starting with 'attachment://<filename>'.";
                }
                break;

            case 14: // Separator
                if (isset($component['spacing']) && ! in_array($component['spacing'], [1, 2], true)) {
                    $errors[] = "{$path} (Separator) spacing must be 1 (small) or 2 (large).";
                }
                break;

            case 17: // Container
                if ($insideContainer) {
                    $errors[] = "{$path} (Container) cannot be nested inside another Container.";

                    return;
                }
                if (isset($component['accent_color']) && $component['accent_color'] !== null) {
                    $color = $component['accent_color'];
                    if (! is_int($color) || $color < 0 || $color > 0xFFFFFF) {
                        $errors[] = "{$path}.accent_color must be an integer between 0x000000 and 0xFFFFFF.";
                    }
                }
                $children = isset($component['components']) && is_array($component['components']) ? $component['components'] : [];
                if ($children === []) {
                    $errors[] = "{$path} (Container) must contain at least one child component.";
                }
                foreach ($children as $idx => $child) {
                    if (! is_array($child)) {
                        $errors[] = "{$path}.components[{$idx}] must be an object.";
                        continue;
                    }
                    $this->validateV2Component($child, "{$path}.components[{$idx}]", true, $allowPreview, $errors, $warnings, $componentCount, $textDisplayChars, $customIds, $hasMentionSyntax);
                }
                break;

            default:
                if ($type === 2 || in_array($type, self::SELECT_TYPES, true)) {
                    $errors[] = "{$path} (type {$type}) must be wrapped inside an ActionRow (type 1).";
                }
                break;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param string[]             $errors
     * @param string[]             $warnings
     * @param array<string, true>  $customIds
     */
    private function validateActionRow(
        array $row,
        string $path,
        bool $allowPreview,
        array &$errors,
        array &$warnings,
        int &$componentCount,
        array &$customIds,
    ): void {
        $children = isset($row['components']) && is_array($row['components']) ? $row['components'] : [];
        if ($children === []) {
            $errors[] = "{$path} (ActionRow) must contain at least one child component.";

            return;
        }

        $hasSelect = false;
        $hasButton = false;

        foreach ($children as $idx => $child) {
            if (! is_array($child)) {
                $errors[] = "{$path}.components[{$idx}] must be an object.";
                continue;
            }
            $type = $child['type'] ?? null;
            $componentCount++;

            if ($type === 2) {
                $hasButton = true;
                $this->validateButton($child, "{$path}.components[{$idx}]", $errors, $warnings, $customIds);
            } elseif (is_int($type) && in_array($type, self::SELECT_TYPES, true)) {
                $hasSelect = true;
                $this->validateSelect($child, "{$path}.components[{$idx}]", $errors, $customIds);
            } else {
                $errors[] = "{$path}.components[{$idx}] has invalid ActionRow child type ".var_export($type, true).'.';
            }
        }

        if ($hasSelect && ($hasButton || count($children) > 1)) {
            $errors[] = "{$path} (ActionRow) cannot mix a select menu with buttons or multiple selects.";
        }
        if ($hasButton && count($children) > 5) {
            $errors[] = "{$path} (ActionRow) allows at most 5 buttons.";
        }
    }

    /**
     * @param array<string, mixed> $button
     * @param string[]             $errors
     * @param string[]             $warnings
     * @param array<string, true>  $customIds
     */
    private function validateButton(array $button, string $path, array &$errors, array &$warnings, array &$customIds): void
    {
        $style = $button['style'] ?? null;
        if (! is_int($style) || $style < 1 || $style > 6) {
            $errors[] = "{$path}.style must be an integer between 1 and 6.";

            return;
        }

        if ($style === 6) {
            if (! isset($button['sku_id']) || ! is_string($button['sku_id']) || trim($button['sku_id']) === '') {
                $errors[] = "{$path} (Premium button) requires sku_id.";
            }

            return;
        }

        $label = $button['label'] ?? null;
        if (! is_string($label) || trim($label) === '') {
            $errors[] = "{$path} requires a non-empty label (required by DiscordPHP Button::jsonSerialize).";
        } else {
            $len = mb_strlen($label);
            if ($len > 80) {
                $errors[] = "{$path}.label exceeds 80 characters.";
            } elseif ($len > 38) {
                $warnings[] = "{$path}.label is {$len} chars (recommended <= 38 chars for clean mobile layout).";
            }
        }

        if ($style === 5) {
            $url = $button['url'] ?? null;
            if (! is_string($url) || ! preg_match('#^https?://#i', $url)) {
                $errors[] = "{$path} (Link button) requires an http:// or https:// url.";
            } elseif (strlen($url) > self::MAX_LINK_URL_CHARS) {
                $errors[] = "{$path}.url exceeds ".self::MAX_LINK_URL_CHARS.' characters.';
            }
            if (isset($button['custom_id']) && $button['custom_id'] !== '') {
                $errors[] = "{$path} (Link button) must not include custom_id.";
            }

            return;
        }

        if (isset($button['url']) && $button['url'] !== '') {
            $errors[] = "{$path} (non-Link button) must not include url.";
        }

        $this->validateCustomId($button['custom_id'] ?? null, $path, $errors, $customIds);
    }

    /**
     * @param array<string, mixed> $select
     * @param string[]             $errors
     * @param array<string, true>  $customIds
     */
    private function validateSelect(array $select, string $path, array &$errors, array &$customIds): void
    {
        $this->validateCustomId($select['custom_id'] ?? null, $path, $errors, $customIds);

        if (isset($select['placeholder']) && is_string($select['placeholder']) && mb_strlen($select['placeholder']) > 150) {
            $errors[] = "{$path}.placeholder exceeds 150 characters.";
        }

        if (($select['type'] ?? null) === 3) {
            $options = isset($select['options']) && is_array($select['options']) ? $select['options'] : [];
            if (count($options) < 1 || count($options) > 25) {
                $errors[] = "{$path} (StringSelect) must have 1 to 25 options.";
            }
            foreach ($options as $idx => $opt) {
                if (! is_array($opt) || ! is_string($opt['label'] ?? null) || ! is_string($opt['value'] ?? null)) {
                    $errors[] = "{$path}.options[{$idx}] requires string label and value.";
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $thumbnail
     * @param string[]             $errors
     */
    private function validateThumbnail(array $thumbnail, string $path, array &$errors): void
    {
        $url = $thumbnail['media']['url'] ?? null;
        if (! is_string($url) || trim($url) === '') {
            $errors[] = "{$path} (Thumbnail) requires media.url.";
        }
        if (isset($thumbnail['description']) && is_string($thumbnail['description']) && mb_strlen($thumbnail['description']) > 1024) {
            $errors[] = "{$path}.description exceeds 1024 characters.";
        }
    }

    /**
     * @param array<string, mixed> $embed
     * @param string[]             $errors
     */
    private function validateEmbed(array $embed, string $path, array &$errors): int
    {
        $chars = 0;

        if (isset($embed['title']) && is_string($embed['title'])) {
            $len = mb_strlen($embed['title']);
            $chars += $len;
            if ($len > 256) {
                $errors[] = "{$path}.title exceeds 256 characters.";
            }
        }
        if (isset($embed['description']) && is_string($embed['description'])) {
            $len = mb_strlen($embed['description']);
            $chars += $len;
            if ($len > 4096) {
                $errors[] = "{$path}.description exceeds 4096 characters.";
            }
        }
        if (isset($embed['author']['name']) && is_string($embed['author']['name'])) {
            $len = mb_strlen($embed['author']['name']);
            $chars += $len;
            if ($len > 256) {
                $errors[] = "{$path}.author.name exceeds 256 characters.";
            }
        }
        if (isset($embed['footer']['text']) && is_string($embed['footer']['text'])) {
            $len = mb_strlen($embed['footer']['text']);
            $chars += $len;
            if ($len > 2048) {
                $errors[] = "{$path}.footer.text exceeds 2048 characters.";
            }
        }
        if (isset($embed['fields']) && is_array($embed['fields'])) {
            if (count($embed['fields']) > 25) {
                $errors[] = "{$path}.fields exceeds 25 fields.";
            }
            foreach ($embed['fields'] as $idx => $field) {
                if (! is_array($field)) {
                    $errors[] = "{$path}.fields[{$idx}] must be an object.";
                    continue;
                }
                $name = isset($field['name']) && is_string($field['name']) ? $field['name'] : '';
                $value = isset($field['value']) && is_string($field['value']) ? $field['value'] : '';
                if ($name === '' || $value === '') {
                    $errors[] = "{$path}.fields[{$idx}] requires non-empty name and value.";
                }
                if (mb_strlen($name) > 256) {
                    $errors[] = "{$path}.fields[{$idx}].name exceeds 256 characters.";
                }
                if (mb_strlen($value) > 1024) {
                    $errors[] = "{$path}.fields[{$idx}].value exceeds 1024 characters.";
                }
                $chars += mb_strlen($name) + mb_strlen($value);
            }
        }

        return $chars;
    }

    /**
     * @param string[]            $errors
     * @param array<string, true> $customIds
     */
    private function validateCustomId(mixed $customId, string $path, array &$errors, array &$customIds): void
    {
        if (! is_string($customId) || $customId === '') {
            $errors[] = "{$path}.custom_id is required.";

            return;
        }
        if (mb_strlen($customId) > self::MAX_CUSTOM_ID_CHARS) {
            $errors[] = "{$path}.custom_id exceeds ".self::MAX_CUSTOM_ID_CHARS.' characters.';
        }
        if (isset($customIds[$customId])) {
            $errors[] = "{$path}.custom_id '{$customId}' is duplicated within the same message.";
        }
        $customIds[$customId] = true;
    }

    private function areMentionsRestricted(mixed $allowedMentions): bool
    {
        if (! is_array($allowedMentions)) {
            return false;
        }

        return isset($allowedMentions['parse']) && is_array($allowedMentions['parse']) && $allowedMentions['parse'] === [];
    }
}
