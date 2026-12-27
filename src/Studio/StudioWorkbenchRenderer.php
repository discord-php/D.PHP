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
use Discord\Builders\Components\Container;
use Discord\Builders\Components\File;
use Discord\Builders\Components\Label;
use Discord\Builders\Components\RadioGroup;
use Discord\Builders\Components\RadioGroupOption;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\Components\TextInput;
use Discord\Builders\MessageBuilder;
use Discord\Builders\ModalBuilder;
use Discord\Parts\Channel\Message\AllowedMentions;

/**
 * Renders the D.PHP interactive Message Studio Workbench, Export Cards, and Modals using GA Components V2.
 */
final class StudioWorkbenchRenderer
{
    public const COLOR_SUCCESS = 0x2ECC71;
    public const COLOR_INFO = 0x5865F2;
    public const COLOR_WARNING = 0xB7791F;
    public const COLOR_DANGER = 0xD83C3E;

    public function __construct(
        private readonly ShareLinkCodec $codec,
        private readonly PhpCodeGenerator $codeGenerator,
    ) {
    }

    /**
     * Render the ephemeral Components V2 Studio Workbench for a draft.
     */
    public function renderWorkbench(StudioDraft $draft, ValidationResult $validation, ?string $notice = null): MessageBuilder
    {
        $accentColor = match (true) {
            ! $validation->isValid() => self::COLOR_DANGER,
            $validation->warnings !== [] => self::COLOR_WARNING,
            default => self::COLOR_SUCCESS,
        };

        $modeLabel = $draft->payload->isV2() ? 'Components V2 (`IS_COMPONENTS_V2`)' : 'Legacy (Content / Embeds / V1 Rows)';
        $statusLabel = match (true) {
            ! $validation->isValid() => sprintf('Invalid (%d error%s)', count($validation->errors), count($validation->errors) === 1 ? '' : 's'),
            $validation->warnings !== [] => sprintf('Valid (%d warning%s)', count($validation->warnings), count($validation->warnings) === 1 ? '' : 's'),
            default => 'Valid (GA compliant)',
        };

        $shareUrl = $this->safeShareUrl($draft->payload);
        $webButtonUrl = ($shareUrl !== null && $this->codec->fitsDiscordLinkButton($shareUrl))
            ? $shareUrl
            : $this->codec->getBaseUrl();
        $webButtonLabel = ($shareUrl !== null && $this->codec->fitsDiscordLinkButton($shareUrl))
            ? 'Open in Web Studio'
            : 'Web Studio';

        $meterLine = $draft->payload->isV2()
            ? sprintf(
                '**Components:** `%d/40` · **TextDisplay:** `%d/4000` chars',
                $validation->componentCount,
                $validation->textDisplayChars
            )
            : sprintf(
                '**Content:** `%d/2000` · **Embeds:** `%d/10` (`%d/6000` chars) · **Rows:** `%d/5`',
                mb_strlen($draft->payload->content ?? ''),
                count($draft->payload->embeds),
                $validation->embedChars,
                count($draft->payload->components)
            );

        $headerLines = [
            sprintf('## D.PHP Message Studio · Draft `%s`', $draft->id),
            sprintf('**Mode:** %s · **Status:** %s', $modeLabel, $statusLabel),
            $meterLine,
        ];

        $bodyLines = [];
        if ($notice !== null && trim($notice) !== '') {
            $bodyLines[] = '> '.trim($notice);
        }

        if ($validation->errors !== []) {
            $bodyLines[] = '**Validation Errors:**';
            foreach (array_slice($validation->errors, 0, 5) as $error) {
                $bodyLines[] = '- '.$error;
            }
        }
        if ($validation->warnings !== []) {
            $bodyLines[] = '**Warnings:**';
            foreach (array_slice($validation->warnings, 0, 3) as $warning) {
                $bodyLines[] = '- '.$warning;
            }
        }

        $bodyLines[] = '**Draft Summary:**';
        $bodyLines[] = $this->summarizePayload($draft->payload);

        if ($shareUrl === null || ! $this->codec->fitsDiscordLinkButton($shareUrl)) {
            $bodyLines[] = '-# Payload URL exceeds Discord\'s 512-char Link button limit — use **Export JSON & PHP** to download `studio-payload.json` for Web Studio import.';
        } else {
            $bodyLines[] = '-# Tip: Use `/studio send` or `/studio edit` with draft ID `'.$draft->id.'`, or click **Open in Web Studio** for visual editing.';
        }

        $row1 = ActionRow::new()
            ->addComponent(Button::primary(CustomId::encode(CustomId::ACTION_PREVIEW, $draft->id))->setLabel('Preview'))
            ->addComponent(Button::secondary(CustomId::encode(CustomId::ACTION_EDIT_TEXT, $draft->id))->setLabel('Edit Text'))
            ->addComponent(Button::secondary(CustomId::encode(CustomId::ACTION_ADD_BLOCK, $draft->id))->setLabel('Add Block'))
            ->addComponent(Button::secondary(CustomId::encode(CustomId::ACTION_IMPORT_RAW, $draft->id))->setLabel('Import JSON/URL'))
            ->addComponent(Button::secondary(CustomId::encode(CustomId::ACTION_TOGGLE_MODE, $draft->id))->setLabel('Switch Mode'));

        $row2 = ActionRow::new()
            ->addComponent(Button::secondary(CustomId::encode(CustomId::ACTION_EXPORT, $draft->id))->setLabel('Export JSON & PHP'))
            ->addComponent(Button::success(CustomId::encode(CustomId::ACTION_SEND_HERE, $draft->id))->setLabel('Send Here'))
            ->addComponent(Button::danger(CustomId::encode(CustomId::ACTION_RESET, $draft->id))->setLabel('Reset'));

        $container = Container::new()
            ->setAccentColor($accentColor)
            ->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new($this->truncate(implode("\n", $headerLines), 1200)))
                    ->setAccessory(Button::link($webButtonUrl)->setLabel($webButtonLabel))
            )
            ->addComponent(Separator::new()->setDivider(true)->setSpacing(Separator::SPACING_SMALL))
            ->addComponent(TextDisplay::new($this->truncate(implode("\n", $bodyLines), 2200)))
            ->addComponent(Separator::new()->setDivider(true)->setSpacing(Separator::SPACING_SMALL))
            ->addComponent($row1)
            ->addComponent($row2);

        return MessageBuilder::new()
            ->setIsComponentsV2Flag(true)
            ->setAllowedMentions(AllowedMentions::none())
            ->addComponent($container);
    }

    /**
     * Render a V2 export card with Web Studio link, DiscordPHP PHP code, and downloadable .json/.php File components.
     */
    public function renderExportCard(StudioDraft $draft, ValidationResult $validation, string $title = 'Exported to Message Studio'): MessageBuilder
    {
        $json = $draft->payload->toJson(true);
        $phpCode = $this->codeGenerator->generate($draft->payload, PhpCodeGenerator::TARGET_BUILDER);

        $shareUrl = $this->safeShareUrl($draft->payload);
        $fitsLink = $shareUrl !== null && $this->codec->fitsDiscordLinkButton($shareUrl);
        $linkUrl = $fitsLink ? $shareUrl : $this->codec->getBaseUrl();
        $linkLabel = $fitsLink ? 'Open in Web Studio' : 'Web Studio (Import File)';

        $modeLabel = $draft->payload->isV2() ? 'Components V2' : 'Legacy';
        $header = sprintf(
            "## %s\n**Draft:** `%s` · **Mode:** %s · **JSON:** `%d` bytes",
            $title,
            $draft->id,
            $modeLabel,
            strlen($json)
        );

        $details = [];
        if ($fitsLink) {
            $details[] = 'Click **Open in Web Studio** to edit visually, or download the attached JSON and DiscordPHP PHP files below.';
        } else {
            $details[] = 'This message exceeds Discord\'s 512-character Link button cap. Open the Web Studio and drop/paste `studio-payload.json` below.';
        }
        if (! $validation->isValid()) {
            $details[] = sprintf('**Note:** %d validation issue(s) detected: %s', count($validation->errors), $validation->errors[0]);
        }

        if (mb_strlen($phpCode) <= 1600) {
            $details[] = "```php\n".trim($phpCode)."\n```";
        } else {
            $details[] = '-# Full DiscordPHP snippet is attached as `studio-discordphp.php`.';
        }

        $container = Container::new()
            ->setAccentColor(self::COLOR_INFO)
            ->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new($this->truncate($header, 800)))
                    ->setAccessory(Button::link($linkUrl)->setLabel($linkLabel))
            )
            ->addComponent(Separator::new()->setDivider(true)->setSpacing(Separator::SPACING_SMALL))
            ->addComponent(TextDisplay::new($this->truncate(implode("\n\n", $details), 2400)))
            // Gotcha #1: File::new() auto-prepends "attachment://", so pass bare filenames only.
            ->addComponent(File::new('studio-payload.json'))
            ->addComponent(File::new('studio-discordphp.php'))
            ->addComponent(Separator::new()->setDivider(true)->setSpacing(Separator::SPACING_SMALL))
            ->addComponent(
                ActionRow::new()
                    ->addComponent(Button::primary(CustomId::encode(CustomId::ACTION_OPEN, $draft->id))->setLabel('Edit in Workbench'))
                    ->addComponent(Button::secondary(CustomId::encode(CustomId::ACTION_PREVIEW, $draft->id))->setLabel('Preview in Discord'))
            );

        return MessageBuilder::new()
            ->setIsComponentsV2Flag(true)
            ->setAllowedMentions(AllowedMentions::none())
            ->addComponent($container)
            ->addFileFromContent('studio-payload.json', $json)
            ->addFileFromContent('studio-discordphp.php', $phpCode);
    }

    /**
     * Render a simple Components V2 notice/error card.
     */
    public function renderNotice(string $title, string $body, int $color = self::COLOR_INFO): MessageBuilder
    {
        $container = Container::new()
            ->setAccentColor($color)
            ->addComponent(TextDisplay::new($this->truncate("### {$title}\n{$body}", 3600)));

        return MessageBuilder::new()
            ->setIsComponentsV2Flag(true)
            ->setAllowedMentions(AllowedMentions::none())
            ->addComponent($container);
    }

    /**
     * Build the Edit Text & Accent Color modal (uses Label 18, never deprecated ActionRow or modal TextDisplay).
     */
    public function buildEditTextModal(StudioDraft $draft): ModalBuilder
    {
        $headlineInput = TextInput::new(null, TextInput::STYLE_SHORT, 'headline')
            ->setPlaceholder('Optional title or heading')
            ->setMaxLength(150)
            ->setRequired(false);

        $bodyInput = TextInput::new(null, TextInput::STYLE_PARAGRAPH, 'body')
            ->setPlaceholder('Markdown body text...')
            ->setMaxLength(2000)
            ->setRequired(true);

        $colorInput = TextInput::new(null, TextInput::STYLE_SHORT, 'accent_color')
            ->setPlaceholder('#5865F2 (optional 6-digit hex)')
            ->setMaxLength(7)
            ->setRequired(false);

        return ModalBuilder::new(
            'Edit Draft Content',
            CustomId::encode(CustomId::MODAL_EDIT_TEXT, $draft->id),
            [
                Label::new('Heading / Embed Title', $headlineInput, 'Optional heading for V2 or embed title for Legacy'),
                Label::new('Body Text (Markdown)', $bodyInput, 'Main message content or primary TextDisplay block'),
                Label::new('Accent Color (Hex)', $colorInput, 'Example: #5865F2 or #2ECC71'),
            ]
        );
    }

    /**
     * Build the Add Block modal using GA RadioGroup + TextInput wrapped in Label (18).
     */
    public function buildAddBlockModal(StudioDraft $draft): ModalBuilder
    {
        // Gotcha #5: RadioGroupOption takes ($value, $label) — value FIRST, label SECOND!
        $blockType = RadioGroup::new('block_type')
            ->setRequired(true)
            ->addOption(new RadioGroupOption('text', 'Text Block (Markdown)'))
            ->addOption(new RadioGroupOption('separator', 'Divider Separator'))
            ->addOption(new RadioGroupOption('link_button', 'Link Button'));

        $textOrLabel = TextInput::new(null, TextInput::STYLE_PARAGRAPH, 'text_or_label')
            ->setPlaceholder('TextDisplay markdown, or Link Button label (leave empty for Separator)')
            ->setMaxLength(1500)
            ->setRequired(false);

        $urlInput = TextInput::new(null, TextInput::STYLE_SHORT, 'url')
            ->setPlaceholder('https://discordphp.org (required only for Link Button)')
            ->setMaxLength(512)
            ->setRequired(false);

        return ModalBuilder::new(
            'Add Block to Draft',
            CustomId::encode(CustomId::MODAL_ADD_BLOCK, $draft->id),
            [
                Label::new('Block Type', $blockType, 'Choose what to append to the draft'),
                Label::new('Text / Button Label', $textOrLabel, 'Content for Text Block or label for Link Button'),
                Label::new('Link URL', $urlInput, 'Only used when adding a Link Button'),
            ]
        );
    }

    /**
     * Build the Import JSON or Web Studio Share URL modal.
     */
    public function buildImportModal(StudioDraft $draft): ModalBuilder
    {
        $sourceInput = TextInput::new(null, TextInput::STYLE_PARAGRAPH, 'source')
            ->setPlaceholder('Paste raw Discord message JSON or https://discordphp.org/studio.html#state=v1....')
            ->setMaxLength(4000)
            ->setRequired(true);

        return ModalBuilder::new(
            'Import JSON or Studio Share URL',
            CustomId::encode(CustomId::MODAL_IMPORT_RAW, $draft->id),
            [
                Label::new('JSON Payload or Share Link', $sourceInput, 'Accepts standard Discord message JSON or Web Studio #state= URLs'),
            ]
        );
    }

    private function safeShareUrl(CanonicalPayload $payload): ?string
    {
        try {
            return $this->codec->encodeUrl($payload);
        } catch (\Throwable) {
            return null;
        }
    }

    private function summarizePayload(CanonicalPayload $payload): string
    {
        if ($payload->isV2()) {
            $lines = [];
            foreach ($payload->components as $idx => $component) {
                $lines[] = sprintf('%d. %s', $idx + 1, $this->describeComponent($component));
            }

            return $lines !== [] ? implode("\n", array_slice($lines, 0, 8)) : '_No components yet._';
        }

        $lines = [];
        if ($payload->content !== null && trim($payload->content) !== '') {
            $lines[] = '- Content: '.$this->truncate(str_replace("\n", ' ', trim($payload->content)), 160);
        }
        foreach (array_slice($payload->embeds, 0, 3) as $idx => $embed) {
            $title = isset($embed['title']) && is_string($embed['title']) ? $embed['title'] : '(untitled)';
            $desc = isset($embed['description']) && is_string($embed['description']) ? $this->truncate(str_replace("\n", ' ', $embed['description']), 100) : '';
            $lines[] = sprintf('- Embed %d: **%s** %s', $idx + 1, $title, $desc);
        }
        if ($payload->components !== []) {
            $lines[] = sprintf('- ActionRows: %d', count($payload->components));
        }

        return $lines !== [] ? implode("\n", $lines) : '_Empty legacy draft._';
    }

    /**
     * @param array<string, mixed> $component
     */
    private function describeComponent(array $component): string
    {
        $type = $component['type'] ?? null;

        return match ($type) {
            17 => sprintf(
                '`Container` (%d child%s%s)',
                count($component['components'] ?? []),
                count($component['components'] ?? []) === 1 ? '' : 'ren',
                isset($component['accent_color']) && is_int($component['accent_color'])
                    ? sprintf(', `#%06X`', $component['accent_color'])
                    : ''
            ),
            9 => sprintf('`Section` (%d text block(s) + accessory)', count($component['components'] ?? [])),
            10 => '`TextDisplay`: '.$this->truncate(str_replace("\n", ' ', (string) ($component['content'] ?? '')), 120),
            12 => sprintf('`MediaGallery` (%d item(s))', count($component['items'] ?? [])),
            13 => sprintf('`File` (`%s`)', (string) ($component['file']['url'] ?? '')),
            14 => '`Separator`',
            1 => sprintf('`ActionRow` (%d item(s))', count($component['components'] ?? [])),
            default => '`Component('.var_export($type, true).')`',
        };
    }

    private function truncate(string $text, int $maxChars): string
    {
        if (mb_strlen($text) <= $maxChars) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, max(1, $maxChars - 1))).'…';
    }
}
