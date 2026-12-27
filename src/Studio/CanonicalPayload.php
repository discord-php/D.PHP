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
use InvalidArgumentException;

/**
 * Immutable canonical representation of a Discord message payload (Legacy or Components V2).
 */
final class CanonicalPayload
{
    public const MODE_V2 = 'v2';
    public const MODE_LEGACY = 'legacy';

    /** @var int[] Component types that require IS_COMPONENTS_V2 */
    private const V2_COMPONENT_TYPES = [9, 10, 11, 12, 13, 14, 17, 24, 25, 29];

    /**
     * @param array<int, array<string, mixed>> $embeds
     * @param array<int, array<string, mixed>> $components
     * @param array<string, mixed>             $allowedMentions
     */
    public function __construct(
        public readonly string $mode,
        public readonly ?string $content = null,
        public readonly array $embeds = [],
        public readonly array $components = [],
        public readonly int $flags = 0,
        public readonly array $allowedMentions = ['parse' => []],
    ) {
        if ($mode !== self::MODE_V2 && $mode !== self::MODE_LEGACY) {
            throw new InvalidArgumentException("Invalid studio mode '{$mode}'. Expected 'v2' or 'legacy'.");
        }
    }

    /**
     * Build a CanonicalPayload from a raw Discord message JSON array.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $flags = isset($data['flags']) && is_int($data['flags']) ? $data['flags'] : 0;
        $components = isset($data['components']) && is_array($data['components'])
            ? array_values(array_filter($data['components'], 'is_array'))
            : [];

        $hasV2Flag = ($flags & Message::FLAG_IS_COMPONENTS_V2) !== 0;
        $hasV2Component = self::containsV2Component($components);
        $isV2 = $hasV2Flag || $hasV2Component;

        if ($isV2) {
            $flags |= Message::FLAG_IS_COMPONENTS_V2;
        }

        $content = array_key_exists('content', $data) && is_string($data['content'])
            ? $data['content']
            : null;

        $embeds = isset($data['embeds']) && is_array($data['embeds'])
            ? array_values(array_filter($data['embeds'], 'is_array'))
            : [];

        $allowedMentions = isset($data['allowed_mentions']) && is_array($data['allowed_mentions'])
            ? $data['allowed_mentions']
            : ['parse' => []];

        return new self(
            mode: $isV2 ? self::MODE_V2 : self::MODE_LEGACY,
            content: $content,
            embeds: $embeds,
            components: $components,
            flags: $flags,
            allowedMentions: $allowedMentions,
        );
    }

    /**
     * Create a starter template payload.
     */
    public static function template(string $template = 'blank', string $mode = self::MODE_V2): self
    {
        $mode = strtolower(trim($mode)) === self::MODE_LEGACY ? self::MODE_LEGACY : self::MODE_V2;
        $template = strtolower(trim($template));

        if ($mode === self::MODE_LEGACY) {
            return match ($template) {
                'announcement' => new self(
                    mode: self::MODE_LEGACY,
                    content: '**Release Announcement**',
                    embeds: [[
                        'title' => 'DiscordPHP Studio Release',
                        'description' => 'Design, preview, and ship Discord messages with verified DiscordPHP builder code.',
                        'color' => 0x5865F2,
                        'fields' => [
                            ['name' => 'Mode', 'value' => 'Legacy Embed + ActionRow', 'inline' => true],
                            ['name' => 'Docs', 'value' => 'https://discordphp.org', 'inline' => true],
                        ],
                        'footer' => ['text' => 'Built with D.PHP Message Studio'],
                    ]],
                    components: [[
                        'type' => 1,
                        'components' => [[
                            'type' => 2,
                            'style' => 5,
                            'label' => 'Open DiscordPHP.org',
                            'url' => 'https://discordphp.org',
                        ]],
                    ]],
                ),
                'status-card' => new self(
                    mode: self::MODE_LEGACY,
                    embeds: [[
                        'title' => 'Service Status: Operational',
                        'description' => 'All gateway shards and REST queues are healthy.',
                        'color' => 0x2ECC71,
                        'fields' => [
                            ['name' => 'Gateway', 'value' => 'Online', 'inline' => true],
                            ['name' => 'Latency', 'value' => '42 ms', 'inline' => true],
                        ],
                        'footer' => ['text' => 'Updated via D.PHP'],
                    ]],
                ),
                'gallery' => new self(
                    mode: self::MODE_LEGACY,
                    content: 'Showcase preview',
                    embeds: [[
                        'title' => 'DiscordPHP Showcase',
                        'description' => 'Switch to Components V2 mode for native multi-image MediaGallery support.',
                        'color' => 0x5865F2,
                        'image' => ['url' => 'https://discordphp.org/assets/images/discordphp.png'],
                    ]],
                ),
                'embed-card' => new self(
                    mode: self::MODE_LEGACY,
                    embeds: [[
                        'title' => 'Embed Card Title',
                        'description' => 'Edit this description or add fields from the Studio workbench.',
                        'color' => 0x5B4FD6,
                        'fields' => [
                            ['name' => 'Field 1', 'value' => 'Value 1', 'inline' => true],
                            ['name' => 'Field 2', 'value' => 'Value 2', 'inline' => true],
                        ],
                        'footer' => ['text' => 'D.PHP Studio'],
                    ]],
                ),
                default => new self(
                    mode: self::MODE_LEGACY,
                    content: 'Hello from **D.PHP Message Studio**!',
                ),
            };
        }

        return match ($template) {
            'announcement' => new self(
                mode: self::MODE_V2,
                components: [[
                    'type' => 17,
                    'accent_color' => 0x5865F2,
                    'components' => [
                        [
                            'type' => 9,
                            'components' => [
                                ['type' => 10, 'content' => "## Announcement\nBuild structured Discord UI cards using **Components V2** and `team-reflex/discord-php`."],
                            ],
                            'accessory' => [
                                'type' => 2,
                                'style' => 5,
                                'label' => 'Docs',
                                'url' => 'https://discordphp.org',
                            ],
                        ],
                        ['type' => 14, 'divider' => true, 'spacing' => 1],
                        ['type' => 10, 'content' => "-# Published with D.PHP Message Studio"],
                    ],
                ]],
                flags: Message::FLAG_IS_COMPONENTS_V2,
            ),
            'status-card' => new self(
                mode: self::MODE_V2,
                components: [[
                    'type' => 17,
                    'accent_color' => 0x2ECC71,
                    'components' => [
                        ['type' => 10, 'content' => "### System Status — Operational\nAll gateway workers and interaction handlers are responding normally."],
                        ['type' => 14, 'divider' => true, 'spacing' => 1],
                        ['type' => 10, 'content' => "**Runtime:** PHP `8.6` · **Library:** DiscordPHP `10.x`\n-# Zero pings enabled (`allowed_mentions.parse = []`)"],
                    ],
                ]],
                flags: Message::FLAG_IS_COMPONENTS_V2,
            ),
            'gallery' => new self(
                mode: self::MODE_V2,
                components: [[
                    'type' => 17,
                    'accent_color' => 0x5B4FD6,
                    'components' => [
                        ['type' => 10, 'content' => "## Media Gallery\nShowcase up to 10 images or clips in a native Components V2 gallery."],
                        [
                            'type' => 12,
                            'items' => [[
                                'media' => ['url' => 'https://discordphp.org/assets/images/discordphp.png'],
                                'description' => 'DiscordPHP logo preview',
                            ]],
                        ],
                    ],
                ]],
                flags: Message::FLAG_IS_COMPONENTS_V2,
            ),
            'embed-card' => new self(
                mode: self::MODE_V2,
                components: [[
                    'type' => 17,
                    'accent_color' => 0x5B4FD6,
                    'components' => [
                        [
                            'type' => 9,
                            'components' => [
                                ['type' => 10, 'content' => "### Card Title\nStructured Components V2 card with a thumbnail accessory."],
                            ],
                            'accessory' => [
                                'type' => 11,
                                'media' => ['url' => 'https://discordphp.org/assets/images/discordphp.png'],
                                'description' => 'DiscordPHP icon',
                            ],
                        ],
                        ['type' => 14, 'divider' => true, 'spacing' => 1],
                        ['type' => 10, 'content' => '-# Built with D.PHP Studio'],
                    ],
                ]],
                flags: Message::FLAG_IS_COMPONENTS_V2,
            ),
            default => new self(
                mode: self::MODE_V2,
                components: [[
                    'type' => 17,
                    'accent_color' => 0x5865F2,
                    'components' => [
                        ['type' => 10, 'content' => "## New Studio Draft\nUse the buttons below to edit text, set an accent color, add blocks, or open in the Web Studio."],
                    ],
                ]],
                flags: Message::FLAG_IS_COMPONENTS_V2,
            ),
        };
    }

    public function isV2(): bool
    {
        return $this->mode === self::MODE_V2;
    }

    /**
     * Convert to a standard Discord message JSON payload (no proprietary wrapper).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [];

        if ($this->isV2()) {
            $payload['flags'] = $this->flags | Message::FLAG_IS_COMPONENTS_V2;
            $payload['components'] = $this->components;
            $payload['allowed_mentions'] = $this->allowedMentions;

            return $payload;
        }

        if ($this->content !== null && $this->content !== '') {
            $payload['content'] = $this->content;
        }

        if ($this->embeds !== []) {
            $payload['embeds'] = $this->embeds;
        }

        if ($this->components !== []) {
            $payload['components'] = $this->components;
        }

        $legacyFlags = $this->flags & ~Message::FLAG_IS_COMPONENTS_V2;
        if ($legacyFlags !== 0) {
            $payload['flags'] = $legacyFlags;
        }

        $payload['allowed_mentions'] = $this->allowedMentions;

        return $payload;
    }

    public function toJson(bool $pretty = true): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        return json_encode($this->toArray(), $flags);
    }

    /**
     * Return a copy converted between Legacy and Components V2 modes, preserving text when possible.
     */
    public function withToggledMode(): self
    {
        if ($this->isV2()) {
            $texts = [];
            self::collectTextDisplays($this->components, $texts);
            $merged = trim(implode("\n\n", $texts));
            if ($merged === '') {
                $merged = 'Converted from Components V2 draft.';
            }

            $accentColor = null;
            foreach ($this->components as $component) {
                if (($component['type'] ?? null) === 17 && isset($component['accent_color']) && is_int($component['accent_color'])) {
                    $accentColor = $component['accent_color'];
                    break;
                }
            }

            $embed = [
                'description' => mb_substr($merged, 0, 4096),
            ];
            if ($accentColor !== null) {
                $embed['color'] = $accentColor;
            }

            return new self(
                mode: self::MODE_LEGACY,
                content: null,
                embeds: [$embed],
                components: [],
                flags: $this->flags & ~Message::FLAG_IS_COMPONENTS_V2,
                allowedMentions: $this->allowedMentions,
            );
        }

        $blocks = [];
        if ($this->content !== null && trim($this->content) !== '') {
            $blocks[] = ['type' => 10, 'content' => trim($this->content)];
        }

        $accentColor = 0x5865F2;
        foreach ($this->embeds as $embed) {
            if (isset($embed['color']) && is_int($embed['color'])) {
                $accentColor = $embed['color'];
            }
            $lines = [];
            if (isset($embed['title']) && is_string($embed['title']) && $embed['title'] !== '') {
                $lines[] = '### '.$embed['title'];
            }
            if (isset($embed['description']) && is_string($embed['description']) && $embed['description'] !== '') {
                $lines[] = $embed['description'];
            }
            if (isset($embed['fields']) && is_array($embed['fields'])) {
                foreach ($embed['fields'] as $field) {
                    if (is_array($field) && isset($field['name'], $field['value'])) {
                        $lines[] = sprintf('**%s**: %s', (string) $field['name'], (string) $field['value']);
                    }
                }
            }
            if (isset($embed['footer']['text']) && is_string($embed['footer']['text']) && $embed['footer']['text'] !== '') {
                $lines[] = '-# '.$embed['footer']['text'];
            }
            if ($lines !== []) {
                if ($blocks !== []) {
                    $blocks[] = ['type' => 14, 'divider' => true, 'spacing' => 1];
                }
                $blocks[] = ['type' => 10, 'content' => implode("\n", $lines)];
            }
        }

        if ($blocks === []) {
            $blocks[] = ['type' => 10, 'content' => 'Converted to Components V2 draft.'];
        }

        $containerChildren = $blocks;
        foreach ($this->components as $row) {
            if (($row['type'] ?? null) === 1) {
                $containerChildren[] = $row;
            }
        }

        return new self(
            mode: self::MODE_V2,
            content: null,
            embeds: [],
            components: [[
                'type' => 17,
                'accent_color' => $accentColor,
                'components' => $containerChildren,
            ]],
            flags: $this->flags | Message::FLAG_IS_COMPONENTS_V2,
            allowedMentions: $this->allowedMentions,
        );
    }

    /**
     * Update the primary text/content and optional container/embed accent color.
     */
    public function withPrimaryEdit(?string $headline, string $body, ?int $accentColor = null): self
    {
        if ($this->isV2()) {
            $markdown = $headline !== null && trim($headline) !== ''
                ? '## '.trim($headline)."\n".trim($body)
                : trim($body);
            if ($markdown === '') {
                $markdown = 'Draft content';
            }

            $components = $this->components;
            if (isset($components[0]) && ($components[0]['type'] ?? null) === 17) {
                if ($accentColor !== null) {
                    $components[0]['accent_color'] = $accentColor;
                }
                $children = isset($components[0]['components']) && is_array($components[0]['components'])
                    ? $components[0]['components']
                    : [];
                $updated = false;
                foreach ($children as $idx => $child) {
                    if (($child['type'] ?? null) === 10) {
                        $children[$idx]['content'] = $markdown;
                        $updated = true;
                        break;
                    }
                    if (($child['type'] ?? null) === 9 && isset($child['components'][0]['type']) && $child['components'][0]['type'] === 10) {
                        $children[$idx]['components'][0]['content'] = $markdown;
                        $updated = true;
                        break;
                    }
                }
                if (! $updated) {
                    array_unshift($children, ['type' => 10, 'content' => $markdown]);
                }
                $components[0]['components'] = $children;
            } else {
                $container = [
                    'type' => 17,
                    'components' => [
                        ['type' => 10, 'content' => $markdown],
                    ],
                ];
                if ($accentColor !== null) {
                    $container['accent_color'] = $accentColor;
                }
                $components = [$container];
            }

            return new self(
                mode: self::MODE_V2,
                content: null,
                embeds: [],
                components: $components,
                flags: $this->flags | Message::FLAG_IS_COMPONENTS_V2,
                allowedMentions: $this->allowedMentions,
            );
        }

        $embeds = $this->embeds;
        if ($headline !== null && trim($headline) !== '') {
            $embed = $embeds[0] ?? [];
            $embed['title'] = trim($headline);
            $embed['description'] = trim($body);
            if ($accentColor !== null) {
                $embed['color'] = $accentColor;
            }
            $embeds[0] = $embed;

            return new self(
                mode: self::MODE_LEGACY,
                content: $this->content,
                embeds: $embeds,
                components: $this->components,
                flags: $this->flags & ~Message::FLAG_IS_COMPONENTS_V2,
                allowedMentions: $this->allowedMentions,
            );
        }

        if ($accentColor !== null && isset($embeds[0])) {
            $embeds[0]['color'] = $accentColor;
        }

        return new self(
            mode: self::MODE_LEGACY,
            content: trim($body),
            embeds: $embeds,
            components: $this->components,
            flags: $this->flags & ~Message::FLAG_IS_COMPONENTS_V2,
            allowedMentions: $this->allowedMentions,
        );
    }

    /**
     * Append a block (separator, text, link button, or embed field depending on mode).
     *
     * @param array<string, mixed> $block
     */
    public function withAppendedV2Block(array $block): self
    {
        if (! $this->isV2()) {
            return $this;
        }

        $components = $this->components;
        if (isset($components[0]) && ($components[0]['type'] ?? null) === 17 && ($block['type'] ?? null) !== 17) {
            $components[0]['components'][] = $block;
        } else {
            $components[] = $block;
        }

        return new self(
            mode: self::MODE_V2,
            content: null,
            embeds: [],
            components: $components,
            flags: $this->flags | Message::FLAG_IS_COMPONENTS_V2,
            allowedMentions: $this->allowedMentions,
        );
    }

    /**
     * Append a link button (adds to existing ActionRow if space allows, or creates a new ActionRow).
     */
    public function withAppendedLinkButton(string $label, string $url): self
    {
        $button = [
            'type' => 2,
            'style' => 5,
            'label' => $label,
            'url' => $url,
        ];

        $components = $this->components;

        if ($this->isV2() && isset($components[0]) && ($components[0]['type'] ?? null) === 17) {
            $children = $components[0]['components'] ?? [];
            $lastIndex = count($children) - 1;
            if (
                $lastIndex >= 0
                && ($children[$lastIndex]['type'] ?? null) === 1
                && isset($children[$lastIndex]['components'])
                && is_array($children[$lastIndex]['components'])
                && count($children[$lastIndex]['components']) < 5
                && (($children[$lastIndex]['components'][0]['type'] ?? 2) === 2)
            ) {
                $children[$lastIndex]['components'][] = $button;
            } else {
                $children[] = ['type' => 1, 'components' => [$button]];
            }
            $components[0]['components'] = $children;
        } else {
            $lastIndex = count($components) - 1;
            if (
                $lastIndex >= 0
                && ($components[$lastIndex]['type'] ?? null) === 1
                && isset($components[$lastIndex]['components'])
                && is_array($components[$lastIndex]['components'])
                && count($components[$lastIndex]['components']) < 5
                && (($components[$lastIndex]['components'][0]['type'] ?? 2) === 2)
            ) {
                $components[$lastIndex]['components'][] = $button;
            } else {
                $components[] = ['type' => 1, 'components' => [$button]];
            }
        }

        return new self(
            mode: $this->mode,
            content: $this->content,
            embeds: $this->embeds,
            components: $components,
            flags: $this->flags,
            allowedMentions: $this->allowedMentions,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $components
     */
    private static function containsV2Component(array $components): bool
    {
        foreach ($components as $component) {
            $type = $component['type'] ?? null;
            if (is_int($type) && in_array($type, self::V2_COMPONENT_TYPES, true)) {
                return true;
            }
            if (isset($component['components']) && is_array($component['components'])) {
                if (self::containsV2Component(array_values(array_filter($component['components'], 'is_array')))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<int, mixed> $components
     * @param string[]          $out
     */
    private static function collectTextDisplays(array $components, array &$out): void
    {
        foreach ($components as $component) {
            if (! is_array($component)) {
                continue;
            }
            if (($component['type'] ?? null) === 10 && isset($component['content']) && is_string($component['content'])) {
                $out[] = $component['content'];
            }
            if (isset($component['components']) && is_array($component['components'])) {
                self::collectTextDisplays($component['components'], $out);
            }
        }
    }
}
