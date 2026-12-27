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

namespace DPHP\Tests\Unit;

use Discord\Builders\MessageBuilder;
use Discord\Parts\Channel\Message\Message;
use DPHP\Studio\CanonicalPayload;
use DPHP\Studio\PayloadHydrator;
use DPHP\Studio\PhpCodeGenerator;
use PHPUnit\Framework\TestCase;

final class PayloadHydratorAndCodeGenTest extends TestCase
{
    private PayloadHydrator $hydrator;
    private PhpCodeGenerator $codeGen;

    protected function setUp(): void
    {
        $this->hydrator = new PayloadHydrator();
        $this->codeGen = new PhpCodeGenerator();
    }

    public function testHydratesAllV2ComponentsRespectingDiscordPhpGotchas(): void
    {
        $payload = new CanonicalPayload(
            mode: CanonicalPayload::MODE_V2,
            components: [[
                'type' => 17,
                'accent_color' => 0x5865F2,
                'components' => [
                    [
                        'type' => 9,
                        'components' => [
                            ['type' => 10, 'content' => "## Title\nBody copy"],
                        ],
                        'accessory' => [
                            'type' => 11,
                            'media' => ['url' => 'https://discordphp.org/assets/images/discordphp.png'],
                            'description' => 'Logo',
                            'spoiler' => false,
                        ],
                    ],
                    ['type' => 14, 'divider' => true, 'spacing' => 2],
                    [
                        'type' => 12,
                        'items' => [[
                            'media' => ['url' => 'https://discordphp.org/assets/images/discordphp.png'],
                            'description' => 'Hero',
                        ]],
                    ],
                    [
                        'type' => 13,
                        'file' => ['url' => 'attachment://report.json'],
                    ],
                    [
                        'type' => 1,
                        'components' => [
                            ['type' => 2, 'style' => 1, 'label' => 'Confirm', 'custom_id' => 'act:confirm'],
                            ['type' => 2, 'style' => 5, 'label' => 'Site', 'url' => 'https://discordphp.org'],
                        ],
                    ],
                    [
                        'type' => 1,
                        'components' => [[
                            'type' => 3,
                            'custom_id' => 'act:pick',
                            'placeholder' => 'Pick one',
                            'options' => [
                                ['label' => 'Alpha', 'value' => 'a', 'description' => 'First'],
                                ['label' => 'Beta', 'value' => 'b', 'default' => true],
                            ],
                        ]],
                    ],
                ],
            ]],
            flags: Message::FLAG_IS_COMPONENTS_V2,
            allowedMentions: ['parse' => []],
        );

        $builder = $this->hydrator->toMessageBuilder($payload, ['report.json' => '{"ok":true}']);
        $serialized = json_decode(json_encode($builder->jsonSerialize(), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);

        self::assertSame(Message::FLAG_IS_COMPONENTS_V2, $serialized['flags']);
        self::assertSame(['parse' => []], $serialized['allowed_mentions']);

        $container = $serialized['components'][0];
        self::assertSame(17, $container['type']);
        self::assertSame(0x5865F2, $container['accent_color']);

        // Gotcha #2: Thumbnail with spoiler=false must NOT emit spoiler=true!
        $thumbnail = $container['components'][0]['accessory'];
        self::assertSame(11, $thumbnail['type']);
        self::assertArrayNotHasKey('spoiler', $thumbnail);

        // Gotcha #1: File::new('report.json') must NOT double-prefix attachment://!
        $file = $container['components'][3];
        self::assertSame(13, $file['type']);
        self::assertSame('attachment://report.json', $file['file']['url']);

        // Generated PHP code must execute cleanly and produce identical serialized JSON!
        $phpCode = $this->codeGen->generate($payload, PhpCodeGenerator::TARGET_BUILDER);
        self::assertStringContainsString('use Discord\\Builders\\MessageBuilder;', $phpCode);
        self::assertStringContainsString('use Discord\\Parts\\Channel\\Message\\AllowedMentions;', $phpCode);
        self::assertStringNotContainsString('attachment://attachment://', $phpCode);
        self::assertStringNotContainsString('setSpoiler(false)', $phpCode);

        $executedBuilder = $this->evalGeneratedBuilder($phpCode);
        $executedSerialized = json_decode(json_encode($executedBuilder->jsonSerialize(), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame($serialized, $executedSerialized);
    }

    public function testLegacyCodeGenExecutesCleanlyAndMatchesHydrator(): void
    {
        $payload = CanonicalPayload::template('announcement', CanonicalPayload::MODE_LEGACY);
        $hydrated = json_decode(
            json_encode($this->hydrator->toMessageBuilder($payload)->jsonSerialize(), JSON_THROW_ON_ERROR),
            true,
            64,
            JSON_THROW_ON_ERROR
        );

        $phpCode = $this->codeGen->generate($payload, PhpCodeGenerator::TARGET_INTERACTION);
        $executed = json_decode(
            json_encode($this->evalGeneratedBuilder($phpCode)->jsonSerialize(), JSON_THROW_ON_ERROR),
            true,
            64,
            JSON_THROW_ON_ERROR
        );

        self::assertSame($hydrated, $executed);
    }

    public function testFromMessageArraySanitizesReadOnlyDiscordFields(): void
    {
        $inbound = [
            'id' => '999999999999999999',
            'channel_id' => '888888888888888888',
            'author' => ['id' => '123', 'username' => 'bot'],
            'flags' => Message::FLAG_IS_COMPONENTS_V2 | Message::FLAG_EPHEMERAL,
            'components' => [[
                'type' => 17,
                'id' => 1,
                'accent_color' => 0x2ECC71,
                'components' => [[
                    'type' => 9,
                    'components' => [['type' => 10, 'content' => 'Status OK']],
                    'accessory' => [
                        'type' => 11,
                        'media' => [
                            'url' => 'https://discordphp.org/assets/images/discordphp.png',
                            'proxy_url' => 'https://media.discordapp.net/proxy.png',
                            'width' => 128,
                            'height' => 128,
                        ],
                        'description' => 'Icon',
                    ],
                ]],
            ]],
        ];

        $canonical = $this->hydrator->fromMessageArray($inbound);
        self::assertTrue($canonical->isV2());
        self::assertSame(Message::FLAG_IS_COMPONENTS_V2, $canonical->flags);
        $thumbMedia = $canonical->components[0]['components'][0]['accessory']['media'];
        self::assertSame(['url' => 'https://discordphp.org/assets/images/discordphp.png'], $thumbMedia);
    }

    public function testCustomAndUnicodeEmojiOnButtonsAndSelectOptions(): void
    {
        $payload = new CanonicalPayload(
            mode: CanonicalPayload::MODE_V2,
            components: [[
                'type' => 17,
                'components' => [
                    [
                        'type' => 1,
                        'components' => [
                            [
                                'type' => 2,
                                'style' => 1,
                                'label' => 'Party',
                                'custom_id' => 'emo:party',
                                'emoji' => ['id' => '123456789012345678', 'name' => 'party', 'animated' => true],
                            ],
                            [
                                'type' => 2,
                                'style' => 2,
                                'label' => 'Static',
                                'custom_id' => 'emo:static',
                                'emoji' => ['id' => '987654321098765432', 'name' => 'dphp', 'animated' => false],
                            ],
                            [
                                'type' => 2,
                                'style' => 3,
                                'label' => 'Bracketed',
                                'custom_id' => 'emo:wave',
                                'emoji' => '<a:wave:111222333444555666>',
                            ],
                            [
                                'type' => 2,
                                'style' => 5,
                                'label' => 'Launch',
                                'url' => 'https://discordphp.org',
                                'emoji' => ['name' => '🚀'],
                            ],
                        ],
                    ],
                    [
                        'type' => 1,
                        'components' => [[
                            'type' => 3,
                            'custom_id' => 'emo:select',
                            'options' => [
                                [
                                    'label' => 'Animated Opt',
                                    'value' => 'anim',
                                    'emoji' => ['id' => '123456789012345678', 'name' => 'party', 'animated' => true],
                                ],
                                [
                                    'label' => 'Static Opt',
                                    'value' => 'stat',
                                    'emoji' => ['id' => '987654321098765432', 'name' => 'dphp', 'animated' => false],
                                ],
                                [
                                    'label' => 'Unicode Opt',
                                    'value' => 'uni',
                                    'emoji' => ['name' => '✨'],
                                ],
                            ],
                        ]],
                    ],
                ],
            ]],
            flags: Message::FLAG_IS_COMPONENTS_V2,
            allowedMentions: ['parse' => []],
        );

        $hydrated = json_decode(
            json_encode($this->hydrator->toMessageBuilder($payload)->jsonSerialize(), JSON_THROW_ON_ERROR),
            true,
            64,
            JSON_THROW_ON_ERROR
        );

        $buttons = $hydrated['components'][0]['components'][0]['components'];
        self::assertSame(['id' => '123456789012345678', 'name' => 'party', 'animated' => true], $buttons[0]['emoji']);
        self::assertSame(['id' => '987654321098765432', 'name' => 'dphp', 'animated' => false], $buttons[1]['emoji']);
        self::assertSame(['id' => '111222333444555666', 'name' => 'wave', 'animated' => true], $buttons[2]['emoji']);
        self::assertSame(['id' => null, 'name' => '🚀', 'animated' => false], $buttons[3]['emoji']);

        $options = $hydrated['components'][0]['components'][1]['components'][0]['options'];
        self::assertSame(['id' => '123456789012345678', 'name' => 'party', 'animated' => true], $options[0]['emoji']);
        self::assertSame(['id' => '987654321098765432', 'name' => 'dphp', 'animated' => false], $options[1]['emoji']);
        self::assertSame(['id' => null, 'name' => '✨', 'animated' => false], $options[2]['emoji']);

        $phpCode = $this->codeGen->generate($payload, PhpCodeGenerator::TARGET_BUILDER);
        self::assertStringContainsString("->setEmoji('a:party:123456789012345678')", $phpCode);
        self::assertStringContainsString("->setEmoji(':dphp:987654321098765432')", $phpCode);
        self::assertStringContainsString("->setEmoji('a:wave:111222333444555666')", $phpCode);
        self::assertStringNotContainsString('<a:party:', $phpCode);

        $executed = json_decode(
            json_encode($this->evalGeneratedBuilder($phpCode)->jsonSerialize(), JSON_THROW_ON_ERROR),
            true,
            64,
            JSON_THROW_ON_ERROR
        );
        self::assertSame($hydrated, $executed);
    }

    private function evalGeneratedBuilder(string $phpCode): MessageBuilder
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'dphp_gen_');
        self::assertIsString($tmpFile);
        file_put_contents($tmpFile, $phpCode."\nreturn \$builder;\n");

        try {
            $output = [];
            $exitCode = 0;
            exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($tmpFile).' 2>&1', $output, $exitCode);
            self::assertSame(0, $exitCode, "Generated PHP failed lint:\n".implode("\n", $output)."\n".$phpCode);

            $result = include $tmpFile;
            self::assertInstanceOf(MessageBuilder::class, $result);

            return $result;
        } finally {
            @unlink($tmpFile);
        }
    }
}
