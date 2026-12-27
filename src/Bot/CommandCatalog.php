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

namespace DPHP\Bot;

use Discord\Builders\CommandBuilder;
use Discord\Discord;
use Discord\Parts\Application\Command\Choice;
use Discord\Parts\Application\Command\Command;
use Discord\Parts\Application\Command\Option;

/**
 * Single source of truth for all D.PHP application command definitions.
 * Supports offline schema export (for compare_commands.py & PHPUnit) and live CommandBuilder construction.
 */
final class CommandCatalog
{
    public const CONTEXT_EXPORT_TO_STUDIO = 'Export to Studio';

    /**
     * Return pure Discord Application Command JSON schemas (no live Discord instance required).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function schemas(): array
    {
        return [
            [
                'type' => Command::CHAT_INPUT,
                'name' => 'help',
                'description' => 'Show DiscordPHP support and documentation links',
            ],
            [
                'type' => Command::CHAT_INPUT,
                'name' => 'support',
                'description' => 'How to ask for help with DiscordPHP',
            ],
            [
                'type' => Command::CHAT_INPUT,
                'name' => 'docs',
                'description' => 'Look up a class or method in the DiscordPHP API',
                'options' => [
                    [
                        'type' => Option::STRING,
                        'name' => 'query',
                        'description' => 'Class name or Class::method, for example Discord\\Discord::run',
                        'required' => true,
                    ],
                ],
            ],
            [
                'type' => Command::CHAT_INPUT,
                'name' => 'status',
                'description' => 'Show D.PHP and DiscordPHP runtime versions',
            ],
            [
                'type' => Command::CHAT_INPUT,
                'name' => 'diagnostics',
                'description' => 'Show maintainer diagnostics',
            ],
            [
                'type' => Command::CHAT_INPUT,
                'name' => 'studio',
                'description' => 'Build, preview, import, export, and send Discord messages & Components V2',
                'options' => [
                    [
                        'type' => Option::SUB_COMMAND,
                        'name' => 'new',
                        'description' => 'Start an interactive Message Studio draft workbench',
                        'options' => [
                            [
                                'type' => Option::STRING,
                                'name' => 'mode',
                                'description' => 'Message format mode (defaults to Components V2)',
                                'required' => false,
                                'choices' => [
                                    ['name' => 'Components V2', 'value' => 'v2'],
                                    ['name' => 'Legacy (Content & Embeds)', 'value' => 'legacy'],
                                ],
                            ],
                            [
                                'type' => Option::STRING,
                                'name' => 'template',
                                'description' => 'Optional starter template',
                                'required' => false,
                                'choices' => [
                                    ['name' => 'Blank', 'value' => 'blank'],
                                    ['name' => 'Announcement', 'value' => 'announcement'],
                                    ['name' => 'Status Card', 'value' => 'status-card'],
                                    ['name' => 'Media Gallery', 'value' => 'gallery'],
                                    ['name' => 'Embed / Info Card', 'value' => 'embed-card'],
                                ],
                            ],
                        ],
                    ],
                    [
                        'type' => Option::SUB_COMMAND,
                        'name' => 'import',
                        'description' => 'Import a Web Studio share link, raw JSON, or .json file into a draft',
                        'options' => [
                            [
                                'type' => Option::STRING,
                                'name' => 'url',
                                'description' => 'Web Studio share URL (#state=...) or bare share token',
                                'required' => false,
                            ],
                            [
                                'type' => Option::STRING,
                                'name' => 'payload',
                                'description' => 'Raw Discord message JSON payload',
                                'required' => false,
                            ],
                            [
                                'type' => Option::ATTACHMENT,
                                'name' => 'file',
                                'description' => 'Uploaded .json payload file (<= 64 KiB)',
                                'required' => false,
                            ],
                        ],
                    ],
                    [
                        'type' => Option::SUB_COMMAND,
                        'name' => 'preview',
                        'description' => 'Render a one-shot private preview from a share link, JSON, or .json file',
                        'options' => [
                            [
                                'type' => Option::STRING,
                                'name' => 'url',
                                'description' => 'Web Studio share URL (#state=...) or bare share token',
                                'required' => false,
                            ],
                            [
                                'type' => Option::STRING,
                                'name' => 'payload',
                                'description' => 'Raw Discord message JSON payload',
                                'required' => false,
                            ],
                            [
                                'type' => Option::ATTACHMENT,
                                'name' => 'file',
                                'description' => 'Uploaded .json payload file (<= 64 KiB)',
                                'required' => false,
                            ],
                        ],
                    ],
                    [
                        'type' => Option::SUB_COMMAND,
                        'name' => 'export',
                        'description' => 'Export an existing Discord message to Web Studio, JSON, and DiscordPHP code',
                        'options' => [
                            [
                                'type' => Option::STRING,
                                'name' => 'message',
                                'description' => 'Message ID or full Discord message link',
                                'required' => true,
                            ],
                            [
                                'type' => Option::CHANNEL,
                                'name' => 'channel',
                                'description' => 'Channel containing the message (defaults to current channel or link)',
                                'required' => false,
                            ],
                        ],
                    ],
                    [
                        'type' => Option::SUB_COMMAND,
                        'name' => 'send',
                        'description' => 'Send a Studio draft or imported payload to a channel',
                        'options' => [
                            [
                                'type' => Option::CHANNEL,
                                'name' => 'channel',
                                'description' => 'Target channel (defaults to current channel)',
                                'required' => false,
                            ],
                            [
                                'type' => Option::STRING,
                                'name' => 'draft_id',
                                'description' => 'Existing Studio draft ID (defaults to your latest draft)',
                                'required' => false,
                            ],
                            [
                                'type' => Option::STRING,
                                'name' => 'url',
                                'description' => 'Web Studio share URL (#state=...) or bare share token',
                                'required' => false,
                            ],
                            [
                                'type' => Option::STRING,
                                'name' => 'payload',
                                'description' => 'Raw Discord message JSON payload',
                                'required' => false,
                            ],
                            [
                                'type' => Option::ATTACHMENT,
                                'name' => 'file',
                                'description' => 'Uploaded .json payload file (<= 64 KiB)',
                                'required' => false,
                            ],
                        ],
                    ],
                    [
                        'type' => Option::SUB_COMMAND,
                        'name' => 'edit',
                        'description' => 'Edit an existing bot-authored message with a draft or imported payload',
                        'options' => [
                            [
                                'type' => Option::STRING,
                                'name' => 'message',
                                'description' => 'Bot message ID or full Discord message link to edit',
                                'required' => true,
                            ],
                            [
                                'type' => Option::STRING,
                                'name' => 'draft_id',
                                'description' => 'Existing Studio draft ID (defaults to your latest draft)',
                                'required' => false,
                            ],
                            [
                                'type' => Option::STRING,
                                'name' => 'url',
                                'description' => 'Web Studio share URL (#state=...) or bare share token',
                                'required' => false,
                            ],
                            [
                                'type' => Option::STRING,
                                'name' => 'payload',
                                'description' => 'Raw Discord message JSON payload',
                                'required' => false,
                            ],
                            [
                                'type' => Option::ATTACHMENT,
                                'name' => 'file',
                                'description' => 'Uploaded .json payload file (<= 64 KiB)',
                                'required' => false,
                            ],
                        ],
                    ],
                ],
            ],
            [
                'type' => Command::MESSAGE,
                'name' => self::CONTEXT_EXPORT_TO_STUDIO,
            ],
        ];
    }

    /**
     * Build live DiscordPHP CommandBuilder objects from the canonical schemas.
     *
     * @return CommandBuilder[]
     */
    public static function toCommandBuilders(Discord $discord): array
    {
        $builders = [];

        foreach (self::schemas() as $schema) {
            $type = (int) ($schema['type'] ?? Command::CHAT_INPUT);
            $builder = CommandBuilder::new()
                ->setType($type)
                ->setName((string) $schema['name']);

            if ($type === Command::CHAT_INPUT && isset($schema['description'])) {
                $builder->setDescription((string) $schema['description']);
            }

            if ($type === Command::CHAT_INPUT && isset($schema['options']) && is_array($schema['options'])) {
                foreach ($schema['options'] as $optionSchema) {
                    $builder->addOption(self::buildOption($discord, $optionSchema));
                }
            }

            $builders[] = $builder;
        }

        return $builders;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function buildOption(Discord $discord, array $schema): Option
    {
        $option = (new Option($discord))
            ->setType((int) $schema['type'])
            ->setName((string) $schema['name'])
            ->setDescription((string) $schema['description']);

        if (isset($schema['required'])) {
            $option->setRequired((bool) $schema['required']);
        }

        if (isset($schema['choices']) && is_array($schema['choices'])) {
            foreach ($schema['choices'] as $choiceSchema) {
                $option->addChoice(
                    (new Choice($discord))
                        ->setName((string) $choiceSchema['name'])
                        ->setValue($choiceSchema['value'])
                );
            }
        }

        if (isset($schema['options']) && is_array($schema['options'])) {
            foreach ($schema['options'] as $childSchema) {
                $option->addOption(self::buildOption($discord, $childSchema));
            }
        }

        return $option;
    }
}
