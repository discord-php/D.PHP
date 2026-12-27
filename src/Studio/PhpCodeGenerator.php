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
 * Generates copy-ready, verified team-reflex/discord-php (^10.65) PHP builder code.
 */
final class PhpCodeGenerator
{
    public const TARGET_BUILDER = 'builder';
    public const TARGET_INTERACTION = 'interaction';
    public const TARGET_CHANNEL = 'channel';

    public function generate(CanonicalPayload $payload, string $target = self::TARGET_BUILDER): string
    {
        $imports = [
            'Discord\\Builders\\MessageBuilder' => true,
            'Discord\\Parts\\Channel\\Message\\AllowedMentions' => true,
        ];

        $chain = [];

        if ($payload->allowedMentions === ['parse' => []]) {
            $chain[] = '->setAllowedMentions(AllowedMentions::none())';
        } else {
            $chain[] = '->setAllowedMentions('.$this->exportArray($payload->allowedMentions, 1).')';
        }

        if ($payload->isV2()) {
            $imports['Discord\\Parts\\Channel\\Message\\Message'] = true;
            $extraFlags = $payload->flags & ~Message::FLAG_IS_COMPONENTS_V2;
            if ($extraFlags !== 0) {
                $chain[] = sprintf('->setFlags(Message::FLAG_IS_COMPONENTS_V2 | %d)', $extraFlags);
            } else {
                $chain[] = '->setIsComponentsV2Flag(true)';
            }

            foreach ($payload->components as $component) {
                $chain[] = '->addComponent('.$this->emitComponent($component, $imports, 1).')';
            }
        } else {
            if ($payload->content !== null && $payload->content !== '') {
                $chain[] = '->setContent('.$this->phpString($payload->content).')';
            }

            foreach ($payload->embeds as $embed) {
                $chain[] = '->addEmbed('.$this->exportArray($embed, 1).')';
            }

            foreach ($payload->components as $component) {
                $chain[] = '->addComponent('.$this->emitComponent($component, $imports, 1).')';
            }

            $legacyFlags = $payload->flags & ~Message::FLAG_IS_COMPONENTS_V2;
            if ($legacyFlags !== 0) {
                $chain[] = sprintf('->setFlags(%d)', $legacyFlags);
            }
        }

        $importList = array_keys($imports);
        sort($importList);

        $lines = ['<?php', ''];
        foreach ($importList as $class) {
            $lines[] = "use {$class};";
        }
        $lines[] = '';
        $lines[] = '$builder = MessageBuilder::new()';
        foreach ($chain as $step) {
            $lines[] = '    '.$step;
        }
        $lines[count($lines) - 1] .= ';';

        if ($target === self::TARGET_INTERACTION) {
            $lines[] = '';
            $lines[] = '// Inside an interaction handler:';
            $lines[] = '// $interaction->respondWithMessage($builder, true);';
        } elseif ($target === self::TARGET_CHANNEL) {
            $lines[] = '';
            $lines[] = '// Inside a channel context:';
            $lines[] = '// $channel->sendMessage($builder);';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param array<string, mixed> $component
     * @param array<string, true>  $imports
     */
    private function emitComponent(array $component, array &$imports, int $depth): string
    {
        $indent = str_repeat('    ', $depth + 1);
        $type = $component['type'] ?? null;

        switch ($type) {
            case 1: // ActionRow
                $imports['Discord\\Builders\\Components\\ActionRow'] = true;
                $parts = ['ActionRow::new()'];
                foreach ($component['components'] ?? [] as $child) {
                    if (is_array($child)) {
                        $parts[] = $indent.'->addComponent('.$this->emitComponent($child, $imports, $depth + 1).')';
                    }
                }

                return implode("\n", $parts);

            case 2: // Button
                $imports['Discord\\Builders\\Components\\Button'] = true;
                $style = (int) ($component['style'] ?? 2);
                $expr = match ($style) {
                    1 => 'Button::primary('.$this->optionalPhpString($component['custom_id'] ?? null).')',
                    2 => 'Button::secondary('.$this->optionalPhpString($component['custom_id'] ?? null).')',
                    3 => 'Button::success('.$this->optionalPhpString($component['custom_id'] ?? null).')',
                    4 => 'Button::danger('.$this->optionalPhpString($component['custom_id'] ?? null).')',
                    5 => 'Button::link('.$this->phpString((string) ($component['url'] ?? 'https://discordphp.org')).')',
                    6 => 'Button::premium('.$this->phpString((string) ($component['sku_id'] ?? '')).')',
                    default => sprintf('Button::new(%d, %s)', $style, $this->optionalPhpString($component['custom_id'] ?? null)),
                };
                if ($style !== 6) {
                    $label = isset($component['label']) && is_string($component['label']) && trim($component['label']) !== ''
                        ? $component['label']
                        : 'Button';
                    $expr .= '->setLabel('.$this->phpString($label).')';
                    if (isset($component['emoji']) && $component['emoji'] !== null) {
                        $emojiStr = $this->formatEmojiString($component['emoji']);
                        if ($emojiStr !== null) {
                            $expr .= '->setEmoji('.$this->phpString($emojiStr).')';
                        }
                    }
                }
                if (! empty($component['disabled'])) {
                    $expr .= '->setDisabled(true)';
                }

                return $expr;

            case 3: // StringSelect
                $imports['Discord\\Builders\\Components\\StringSelect'] = true;
                $imports['Discord\\Builders\\Components\\SelectMenuOption'] = true;
                $parts = ['StringSelect::new('.$this->optionalPhpString($component['custom_id'] ?? null).')'];
                if (isset($component['placeholder']) && is_string($component['placeholder']) && $component['placeholder'] !== '') {
                    $parts[] = $indent.'->setPlaceholder('.$this->phpString($component['placeholder']).')';
                }
                if (isset($component['min_values']) && is_int($component['min_values'])) {
                    $parts[] = $indent.'->setMinValues('.$component['min_values'].')';
                }
                if (isset($component['max_values']) && is_int($component['max_values'])) {
                    $parts[] = $indent.'->setMaxValues('.$component['max_values'].')';
                }
                if (! empty($component['disabled'])) {
                    $parts[] = $indent.'->setDisabled(true)';
                }
                foreach ($component['options'] ?? [] as $opt) {
                    if (! is_array($opt)) {
                        continue;
                    }
                    $optExpr = sprintf(
                        'SelectMenuOption::new(%s, %s)',
                        $this->phpString((string) ($opt['label'] ?? 'Option')),
                        $this->phpString((string) ($opt['value'] ?? 'value'))
                    );
                    if (isset($opt['description']) && is_string($opt['description']) && $opt['description'] !== '') {
                        $optExpr .= '->setDescription('.$this->phpString($opt['description']).')';
                    }
                    if (isset($opt['emoji']) && $opt['emoji'] !== null) {
                        $emojiStr = $this->formatEmojiString($opt['emoji']);
                        if ($emojiStr !== null) {
                            $optExpr .= '->setEmoji('.$this->phpString($emojiStr).')';
                        }
                    }
                    if (! empty($opt['default'])) {
                        $optExpr .= '->setDefault(true)';
                    }
                    $parts[] = $indent.'->addOption('.$optExpr.')';
                }

                return implode("\n", $parts);

            case 5:
            case 6:
            case 7:
            case 8:
                $className = match ($type) {
                    5 => 'UserSelect',
                    6 => 'RoleSelect',
                    7 => 'MentionableSelect',
                    8 => 'ChannelSelect',
                };
                $imports["Discord\\Builders\\Components\\{$className}"] = true;
                $parts = ["{$className}::new(".$this->optionalPhpString($component['custom_id'] ?? null).')'];
                if (isset($component['placeholder']) && is_string($component['placeholder']) && $component['placeholder'] !== '') {
                    $parts[] = $indent.'->setPlaceholder('.$this->phpString($component['placeholder']).')';
                }
                if (isset($component['min_values']) && is_int($component['min_values'])) {
                    $parts[] = $indent.'->setMinValues('.$component['min_values'].')';
                }
                if (isset($component['max_values']) && is_int($component['max_values'])) {
                    $parts[] = $indent.'->setMaxValues('.$component['max_values'].')';
                }
                if ($type === 8 && isset($component['channel_types']) && is_array($component['channel_types'])) {
                    $parts[] = $indent.'->setChannelTypes(['.implode(', ', array_map('intval', $component['channel_types'])).'])';
                }
                if (! empty($component['disabled'])) {
                    $parts[] = $indent.'->setDisabled(true)';
                }

                return implode("\n", $parts);

            case 9: // Section
                $imports['Discord\\Builders\\Components\\Section'] = true;
                $parts = ['Section::new()'];
                foreach ($component['components'] ?? [] as $child) {
                    if (is_array($child)) {
                        $parts[] = $indent.'->addComponent('.$this->emitComponent($child, $imports, $depth + 1).')';
                    }
                }
                if (isset($component['accessory']) && is_array($component['accessory'])) {
                    $parts[] = $indent.'->setAccessory('.$this->emitComponent($component['accessory'], $imports, $depth + 1).')';
                }

                return implode("\n", $parts);

            case 10: // TextDisplay
                $imports['Discord\\Builders\\Components\\TextDisplay'] = true;

                return 'TextDisplay::new('.$this->phpString((string) ($component['content'] ?? '')).')';

            case 11: // Thumbnail
                $imports['Discord\\Builders\\Components\\Thumbnail'] = true;
                $expr = 'Thumbnail::new('.$this->phpString((string) ($component['media']['url'] ?? '')).')';
                if (isset($component['description']) && is_string($component['description']) && $component['description'] !== '') {
                    $expr .= '->setDescription('.$this->phpString($component['description']).')';
                }
                // Gotcha #2: Only emit setSpoiler(true) when true.
                if (! empty($component['spoiler'])) {
                    $expr .= '->setSpoiler(true)';
                }

                return $expr;

            case 12: // MediaGallery
                $imports['Discord\\Builders\\Components\\MediaGallery'] = true;
                $imports['Discord\\Builders\\Components\\MediaGalleryItem'] = true;
                $parts = ['MediaGallery::new()'];
                foreach ($component['items'] ?? [] as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $url = $this->phpString((string) ($item['media']['url'] ?? ''));
                    $desc = isset($item['description']) && is_string($item['description']) && $item['description'] !== ''
                        ? $this->phpString($item['description'])
                        : 'null';
                    $spoiler = ! empty($item['spoiler']) ? 'true' : 'false';
                    $parts[] = $indent."->addItem(MediaGalleryItem::new({$url}, {$desc}, {$spoiler}))";
                }

                return implode("\n", $parts);

            case 13: // File
                $imports['Discord\\Builders\\Components\\File'] = true;
                $url = (string) ($component['file']['url'] ?? '');
                // Gotcha #1: Strip attachment:// before passing to File::new().
                $filename = str_starts_with($url, 'attachment://') ? substr($url, strlen('attachment://')) : $url;
                $expr = 'File::new('.$this->phpString($filename).')';
                if (! empty($component['spoiler'])) {
                    $expr .= '->setSpoiler(true)';
                }

                return $expr;

            case 14: // Separator
                $imports['Discord\\Builders\\Components\\Separator'] = true;
                $expr = 'Separator::new()';
                if (isset($component['divider']) && is_bool($component['divider'])) {
                    $expr .= '->setDivider('.($component['divider'] ? 'true' : 'false').')';
                }
                // Gotcha #4: Never emit setSpacing(null).
                if (($component['spacing'] ?? null) === 1) {
                    $expr .= '->setSpacing(Separator::SPACING_SMALL)';
                } elseif (($component['spacing'] ?? null) === 2) {
                    $expr .= '->setSpacing(Separator::SPACING_LARGE)';
                }

                return $expr;

            case 17: // Container
                $imports['Discord\\Builders\\Components\\Container'] = true;
                $parts = ['Container::new()'];
                if (isset($component['accent_color']) && is_int($component['accent_color'])) {
                    $parts[] = sprintf('%s->setAccentColor(0x%06X)', $indent, $component['accent_color']);
                }
                if (! empty($component['spoiler'])) {
                    $parts[] = $indent.'->setSpoiler(true)';
                }
                foreach ($component['components'] ?? [] as $child) {
                    if (is_array($child)) {
                        $parts[] = $indent.'->addComponent('.$this->emitComponent($child, $imports, $depth + 1).')';
                    }
                }

                return implode("\n", $parts);

            default:
                return $this->exportArray($component, $depth);
        }
    }

    private function phpString(string $value): string
    {
        if (str_contains($value, "\n") || str_contains($value, "\r") || str_contains($value, "\t")) {
            $escaped = str_replace(['\\', '"', '$', "\n", "\r", "\t"], ['\\\\', '\\"', '\\$', '\\n', '\\r', '\\t'], $value);

            return '"'.$escaped.'"';
        }

        return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
    }

    private function optionalPhpString(mixed $value): string
    {
        return is_string($value) && $value !== '' ? $this->phpString($value) : 'null';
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

    /**
     * @param array<mixed> $data
     */
    private function exportArray(array $data, int $depth): string
    {
        if ($data === []) {
            return '[]';
        }

        $isList = array_is_list($data);
        $indent = str_repeat('    ', $depth + 1);
        $closeIndent = str_repeat('    ', $depth);
        $lines = ['['];

        foreach ($data as $key => $value) {
            $renderedValue = match (true) {
                is_array($value) => $this->exportArray($value, $depth + 1),
                is_string($value) => $this->phpString($value),
                is_bool($value) => $value ? 'true' : 'false',
                is_int($value), is_float($value) => (string) $value,
                $value === null => 'null',
                default => 'null',
            };

            if ($isList) {
                $lines[] = "{$indent}{$renderedValue},";
            } else {
                $lines[] = sprintf('%s%s => %s,', $indent, $this->phpString((string) $key), $renderedValue);
            }
        }

        $lines[] = "{$closeIndent}]";

        return implode("\n", $lines);
    }
}
