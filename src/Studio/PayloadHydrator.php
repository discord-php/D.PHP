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

use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\ChannelSelect;
use Discord\Builders\Components\ComponentObject;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\File;
use Discord\Builders\Components\MediaGallery;
use Discord\Builders\Components\MediaGalleryItem;
use Discord\Builders\Components\MentionableSelect;
use Discord\Builders\Components\RoleSelect;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\SelectMenuOption;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\StringSelect;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\Components\Thumbnail;
use Discord\Builders\Components\UserSelect;
use Discord\Builders\MessageBuilder;
use Discord\Parts\Channel\Message\AllowedMentions;
use Discord\Parts\Channel\Message\Message;
use InvalidArgumentException;

/**
 * Hydrates CanonicalPayload <-> DiscordPHP MessageBuilder & extracts CanonicalPayload from inbound Discord messages.
 */
final class PayloadHydrator
{
    /**
     * Build a real DiscordPHP MessageBuilder from a CanonicalPayload.
     *
     * @param array<string, string> $attachments Optional filename => bytes map
     */
    public function toMessageBuilder(CanonicalPayload $payload, array $attachments = []): MessageBuilder
    {
        $builder = MessageBuilder::new();

        if ($payload->allowedMentions === ['parse' => []]) {
            $builder->setAllowedMentions(AllowedMentions::none());
        } else {
            $builder->setAllowedMentions($payload->allowedMentions);
        }

        if ($payload->isV2()) {
            $builder->setFlags($payload->flags | Message::FLAG_IS_COMPONENTS_V2);
            foreach ($payload->components as $component) {
                $builder->addComponent($this->buildComponent($component));
            }
        } else {
            if ($payload->content !== null && $payload->content !== '') {
                $builder->setContent($payload->content);
            }
            foreach ($payload->embeds as $embed) {
                $builder->addEmbed($embed);
            }
            foreach ($payload->components as $component) {
                $builder->addComponent($this->buildComponent($component));
            }
            $legacyFlags = $payload->flags & ~Message::FLAG_IS_COMPONENTS_V2;
            if ($legacyFlags !== 0) {
                $builder->setFlags($legacyFlags);
            }
        }

        foreach ($attachments as $filename => $bytes) {
            $builder->addFileFromContent($filename, $bytes);
        }

        return $builder;
    }

    /**
     * Extract a clean CanonicalPayload from an inbound Discord message object/array.
     *
     * @param array<string, mixed> $message
     */
    public function fromMessageArray(array $message): CanonicalPayload
    {
        $flags = isset($message['flags']) && is_int($message['flags']) ? $message['flags'] : 0;
        $preservedFlags = $flags & (
            Message::FLAG_SUPPRESS_EMBEDS
            | Message::FLAG_SUPPRESS_NOTIFICATIONS
            | Message::FLAG_IS_COMPONENTS_V2
        );

        $isV2 = ($preservedFlags & Message::FLAG_IS_COMPONENTS_V2) !== 0;

        $components = [];
        if (isset($message['components']) && is_array($message['components'])) {
            foreach ($message['components'] as $component) {
                if (is_array($component)) {
                    $clean = $this->sanitizeInboundComponent($component);
                    if ($clean !== null) {
                        $components[] = $clean;
                    }
                }
            }
        }

        if ($isV2) {
            return new CanonicalPayload(
                mode: CanonicalPayload::MODE_V2,
                content: null,
                embeds: [],
                components: $components,
                flags: $preservedFlags,
                allowedMentions: ['parse' => []],
            );
        }

        $content = isset($message['content']) && is_string($message['content']) && $message['content'] !== ''
            ? $message['content']
            : null;

        $embeds = [];
        if (isset($message['embeds']) && is_array($message['embeds'])) {
            foreach ($message['embeds'] as $embed) {
                if (is_array($embed)) {
                    $cleanEmbed = $this->sanitizeInboundEmbed($embed);
                    if ($cleanEmbed !== []) {
                        $embeds[] = $cleanEmbed;
                    }
                }
            }
        }

        return new CanonicalPayload(
            mode: CanonicalPayload::MODE_LEGACY,
            content: $content,
            embeds: $embeds,
            components: $components,
            flags: $preservedFlags,
            allowedMentions: ['parse' => []],
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildComponent(array $data): ComponentObject
    {
        $type = $data['type'] ?? null;

        return match ($type) {
            1 => $this->buildActionRow($data),
            2 => $this->buildButton($data),
            3 => $this->buildStringSelect($data),
            5 => $this->buildEntitySelect(UserSelect::new($this->optionalString($data['custom_id'] ?? null)), $data),
            6 => $this->buildEntitySelect(RoleSelect::new($this->optionalString($data['custom_id'] ?? null)), $data),
            7 => $this->buildEntitySelect(MentionableSelect::new($this->optionalString($data['custom_id'] ?? null)), $data),
            8 => $this->buildChannelSelect($data),
            9 => $this->buildSection($data),
            10 => TextDisplay::new((string) ($data['content'] ?? '')),
            11 => $this->buildThumbnail($data),
            12 => $this->buildMediaGallery($data),
            13 => $this->buildFile($data),
            14 => $this->buildSeparator($data),
            17 => $this->buildContainer($data),
            default => throw new InvalidArgumentException('Unsupported component type for DiscordPHP hydration: '.var_export($type, true)),
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildActionRow(array $data): ActionRow
    {
        $row = ActionRow::new();
        foreach ($data['components'] ?? [] as $child) {
            if (is_array($child)) {
                $row->addComponent($this->buildComponent($child));
            }
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildButton(array $data): Button
    {
        $style = (int) ($data['style'] ?? Button::STYLE_SECONDARY);
        if ($style === Button::STYLE_LINK) {
            $button = Button::link((string) ($data['url'] ?? 'https://discordphp.org'));
        } elseif ($style === Button::STYLE_PREMIUM) {
            $button = Button::premium((string) ($data['sku_id'] ?? ''));
        } else {
            $button = Button::new($style, $this->optionalString($data['custom_id'] ?? null));
        }

        if ($style !== Button::STYLE_PREMIUM) {
            $label = isset($data['label']) && is_string($data['label']) && trim($data['label']) !== ''
                ? $data['label']
                : 'Button';
            $button->setLabel($label);
        }

        if (isset($data['emoji']) && $data['emoji'] !== null) {
            $emojiStr = $this->formatEmojiString($data['emoji']);
            if ($emojiStr !== null) {
                $button->setEmoji($emojiStr);
            }
        }

        if (! empty($data['disabled'])) {
            $button->setDisabled(true);
        }

        return $button;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildStringSelect(array $data): StringSelect
    {
        $select = StringSelect::new($this->optionalString($data['custom_id'] ?? null));
        foreach ($data['options'] ?? [] as $opt) {
            if (! is_array($opt)) {
                continue;
            }
            $option = SelectMenuOption::new((string) ($opt['label'] ?? 'Option'), (string) ($opt['value'] ?? 'value'));
            if (isset($opt['description']) && is_string($opt['description']) && $opt['description'] !== '') {
                $option->setDescription($opt['description']);
            }
            if (isset($opt['emoji']) && $opt['emoji'] !== null) {
                $emojiStr = $this->formatEmojiString($opt['emoji']);
                if ($emojiStr !== null) {
                    $option->setEmoji($emojiStr);
                }
            }
            if (! empty($opt['default'])) {
                $option->setDefault(true);
            }
            $select->addOption($option);
        }

        $this->applyCommonSelectProps($select, $data);

        return $select;
    }

    /**
     * @param UserSelect|RoleSelect|MentionableSelect|ChannelSelect $select
     * @param array<string, mixed>                                  $data
     */
    private function buildEntitySelect(UserSelect|RoleSelect|MentionableSelect|ChannelSelect $select, array $data): UserSelect|RoleSelect|MentionableSelect|ChannelSelect
    {
        $this->applyCommonSelectProps($select, $data);
        if (isset($data['default_values']) && is_array($data['default_values'])) {
            $select->setDefaultValues($data['default_values']);
        }

        return $select;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildChannelSelect(array $data): ChannelSelect
    {
        $select = ChannelSelect::new($this->optionalString($data['custom_id'] ?? null));
        $this->buildEntitySelect($select, $data);
        if (isset($data['channel_types']) && is_array($data['channel_types'])) {
            $select->setChannelTypes(array_map('intval', $data['channel_types']));
        }

        return $select;
    }

    /**
     * @param StringSelect|UserSelect|RoleSelect|MentionableSelect|ChannelSelect $select
     * @param array<string, mixed>                                               $data
     */
    private function applyCommonSelectProps(object $select, array $data): void
    {
        if (isset($data['placeholder']) && is_string($data['placeholder']) && $data['placeholder'] !== '') {
            $select->setPlaceholder($data['placeholder']);
        }
        if (isset($data['min_values']) && is_int($data['min_values'])) {
            $select->setMinValues($data['min_values']);
        }
        if (isset($data['max_values']) && is_int($data['max_values'])) {
            $select->setMaxValues($data['max_values']);
        }
        if (! empty($data['disabled'])) {
            $select->setDisabled(true);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildSection(array $data): Section
    {
        $section = Section::new();
        foreach ($data['components'] ?? [] as $child) {
            if (is_array($child) && ($child['type'] ?? null) === 10) {
                $section->addComponent(TextDisplay::new((string) ($child['content'] ?? '')));
            }
        }
        if (isset($data['accessory']) && is_array($data['accessory'])) {
            $accessory = $this->buildComponent($data['accessory']);
            if ($accessory instanceof Thumbnail || $accessory instanceof Button) {
                $section->setAccessory($accessory);
            }
        }

        return $section;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildThumbnail(array $data): Thumbnail
    {
        $url = (string) ($data['media']['url'] ?? '');
        $thumbnail = Thumbnail::new($url);

        if (isset($data['description']) && is_string($data['description']) && $data['description'] !== '') {
            $thumbnail->setDescription($data['description']);
        }
        // Gotcha #2: Never call setSpoiler(false) in DiscordPHP; only call when true.
        if (! empty($data['spoiler'])) {
            $thumbnail->setSpoiler(true);
        }

        return $thumbnail;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildMediaGallery(array $data): MediaGallery
    {
        $gallery = MediaGallery::new();
        foreach ($data['items'] ?? [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $url = (string) ($item['media']['url'] ?? '');
            $description = isset($item['description']) && is_string($item['description']) && $item['description'] !== ''
                ? $item['description']
                : null;
            $spoiler = ! empty($item['spoiler']);
            $gallery->addItem(MediaGalleryItem::new($url, $description, $spoiler));
        }

        return $gallery;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildFile(array $data): File
    {
        $url = (string) ($data['file']['url'] ?? '');
        // Gotcha #1: File::new() auto-prepends "attachment://", so strip it first.
        $filename = str_starts_with($url, 'attachment://') ? substr($url, strlen('attachment://')) : $url;
        $file = File::new($filename);
        if (! empty($data['spoiler'])) {
            $file->setSpoiler(true);
        }

        return $file;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildSeparator(array $data): Separator
    {
        $separator = Separator::new();
        if (array_key_exists('divider', $data) && is_bool($data['divider'])) {
            $separator->setDivider($data['divider']);
        }
        // Gotcha #4: Never pass null to Separator::setSpacing().
        if (isset($data['spacing']) && in_array($data['spacing'], [Separator::SPACING_SMALL, Separator::SPACING_LARGE], true)) {
            $separator->setSpacing($data['spacing']);
        }

        return $separator;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildContainer(array $data): Container
    {
        $container = Container::new();
        if (isset($data['accent_color']) && is_int($data['accent_color'])) {
            $container->setAccentColor($data['accent_color']);
        }
        if (! empty($data['spoiler'])) {
            $container->setSpoiler(true);
        }
        foreach ($data['components'] ?? [] as $child) {
            if (is_array($child)) {
                $container->addComponent($this->buildComponent($child));
            }
        }

        return $container;
    }

    /**
     * @param array<string, mixed> $component
     *
     * @return array<string, mixed>|null
     */
    private function sanitizeInboundComponent(array $component): ?array
    {
        $type = $component['type'] ?? null;
        if (! is_int($type)) {
            return null;
        }

        return match ($type) {
            1 => [
                'type' => 1,
                'components' => array_values(array_filter(array_map(
                    fn ($child) => is_array($child) ? $this->sanitizeInboundComponent($child) : null,
                    is_array($component['components'] ?? null) ? $component['components'] : []
                ))),
            ],
            2 => array_filter([
                'type' => 2,
                'style' => (int) ($component['style'] ?? 2),
                'label' => $component['label'] ?? null,
                'custom_id' => $component['custom_id'] ?? null,
                'url' => $component['url'] ?? null,
                'sku_id' => $component['sku_id'] ?? null,
                'disabled' => ! empty($component['disabled']) ? true : null,
                'emoji' => $component['emoji'] ?? null,
            ], static fn ($v) => $v !== null),
            3 => array_filter([
                'type' => 3,
                'custom_id' => $component['custom_id'] ?? null,
                'placeholder' => $component['placeholder'] ?? null,
                'min_values' => $component['min_values'] ?? null,
                'max_values' => $component['max_values'] ?? null,
                'disabled' => ! empty($component['disabled']) ? true : null,
                'options' => is_array($component['options'] ?? null) ? array_values($component['options']) : [],
            ], static fn ($v) => $v !== null),
            5, 6, 7, 8 => array_filter([
                'type' => $type,
                'custom_id' => $component['custom_id'] ?? null,
                'placeholder' => $component['placeholder'] ?? null,
                'min_values' => $component['min_values'] ?? null,
                'max_values' => $component['max_values'] ?? null,
                'disabled' => ! empty($component['disabled']) ? true : null,
                'channel_types' => $type === 8 ? ($component['channel_types'] ?? null) : null,
                'default_values' => $component['default_values'] ?? null,
            ], static fn ($v) => $v !== null),
            9 => array_filter([
                'type' => 9,
                'components' => array_values(array_filter(array_map(
                    fn ($child) => is_array($child) ? $this->sanitizeInboundComponent($child) : null,
                    is_array($component['components'] ?? null) ? $component['components'] : []
                ))),
                'accessory' => is_array($component['accessory'] ?? null)
                    ? $this->sanitizeInboundComponent($component['accessory'])
                    : null,
            ], static fn ($v) => $v !== null),
            10 => [
                'type' => 10,
                'content' => (string) ($component['content'] ?? ''),
            ],
            11 => array_filter([
                'type' => 11,
                'media' => ['url' => (string) ($component['media']['url'] ?? '')],
                'description' => $component['description'] ?? null,
                'spoiler' => ! empty($component['spoiler']) ? true : null,
            ], static fn ($v) => $v !== null),
            12 => [
                'type' => 12,
                'items' => array_values(array_map(static fn (array $item): array => array_filter([
                    'media' => ['url' => (string) ($item['media']['url'] ?? '')],
                    'description' => $item['description'] ?? null,
                    'spoiler' => ! empty($item['spoiler']) ? true : null,
                ], static fn ($v) => $v !== null), array_values(array_filter(
                    is_array($component['items'] ?? null) ? $component['items'] : [],
                    'is_array'
                )))),
            ],
            13 => array_filter([
                'type' => 13,
                'file' => ['url' => (string) ($component['file']['url'] ?? '')],
                'spoiler' => ! empty($component['spoiler']) ? true : null,
            ], static fn ($v) => $v !== null),
            14 => array_filter([
                'type' => 14,
                'divider' => isset($component['divider']) ? (bool) $component['divider'] : null,
                'spacing' => isset($component['spacing']) ? (int) $component['spacing'] : null,
            ], static fn ($v) => $v !== null),
            17 => array_filter([
                'type' => 17,
                'accent_color' => isset($component['accent_color']) && is_int($component['accent_color']) ? $component['accent_color'] : null,
                'spoiler' => ! empty($component['spoiler']) ? true : null,
                'components' => array_values(array_filter(array_map(
                    fn ($child) => is_array($child) ? $this->sanitizeInboundComponent($child) : null,
                    is_array($component['components'] ?? null) ? $component['components'] : []
                ))),
            ], static fn ($v) => $v !== null),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $embed
     *
     * @return array<string, mixed>
     */
    private function sanitizeInboundEmbed(array $embed): array
    {
        $clean = [];
        foreach (['title', 'description', 'url', 'timestamp'] as $key) {
            if (isset($embed[$key]) && is_string($embed[$key]) && $embed[$key] !== '') {
                $clean[$key] = $embed[$key];
            }
        }
        if (isset($embed['color']) && is_int($embed['color'])) {
            $clean['color'] = $embed['color'];
        }
        if (isset($embed['author']) && is_array($embed['author']) && isset($embed['author']['name'])) {
            $clean['author'] = array_filter([
                'name' => (string) $embed['author']['name'],
                'url' => isset($embed['author']['url']) && is_string($embed['author']['url']) ? $embed['author']['url'] : null,
                'icon_url' => isset($embed['author']['icon_url']) && is_string($embed['author']['icon_url']) ? $embed['author']['icon_url'] : null,
            ], static fn ($v) => $v !== null);
        }
        if (isset($embed['footer']) && is_array($embed['footer']) && isset($embed['footer']['text'])) {
            $clean['footer'] = array_filter([
                'text' => (string) $embed['footer']['text'],
                'icon_url' => isset($embed['footer']['icon_url']) && is_string($embed['footer']['icon_url']) ? $embed['footer']['icon_url'] : null,
            ], static fn ($v) => $v !== null);
        }
        if (isset($embed['image']['url']) && is_string($embed['image']['url'])) {
            $clean['image'] = ['url' => $embed['image']['url']];
        }
        if (isset($embed['thumbnail']['url']) && is_string($embed['thumbnail']['url'])) {
            $clean['thumbnail'] = ['url' => $embed['thumbnail']['url']];
        }
        if (isset($embed['fields']) && is_array($embed['fields'])) {
            $fields = [];
            foreach ($embed['fields'] as $field) {
                if (is_array($field) && isset($field['name'], $field['value'])) {
                    $entry = [
                        'name' => (string) $field['name'],
                        'value' => (string) $field['value'],
                    ];
                    if (isset($field['inline'])) {
                        $entry['inline'] = (bool) $field['inline'];
                    }
                    $fields[] = $entry;
                }
            }
            if ($fields !== []) {
                $clean['fields'] = $fields;
            }
        }

        return $clean;
    }

    private function optionalString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Format emoji for DiscordPHP Button::setEmoji() / Option::setEmoji():
     * custom emoji MUST use "a:name:id" or ":name:id" (NO < > angle brackets).
     */
    private function formatEmojiString(mixed $emoji): ?string
    {
        if (is_array($emoji)) {
            $name = isset($emoji['name']) && is_string($emoji['name']) ? trim($emoji['name']) : '';
            $id = isset($emoji['id']) && (is_string($emoji['id']) || is_int($emoji['id'])) ? trim((string) $emoji['id']) : '';
            if ($id !== '' && $name !== '') {
                return sprintf('%s:%s:%s', ! empty($emoji['animated']) ? 'a' : '', $name, $id);
            }

            return $name !== '' ? $name : null;
        }

        if (is_string($emoji)) {
            $trimmed = trim($emoji);
            if ($trimmed === '') {
                return null;
            }
            if (preg_match('/^<(a?):([^:>]+):(\d+)>$/', $trimmed, $m) === 1) {
                return sprintf('%s:%s:%s', $m[1], $m[2], $m[3]);
            }

            return $trimmed;
        }

        return null;
    }
}
