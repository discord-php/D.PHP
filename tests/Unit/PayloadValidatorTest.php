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

use Discord\Parts\Channel\Message\Message;
use DPHP\Studio\CanonicalPayload;
use DPHP\Studio\PayloadValidator;
use PHPUnit\Framework\TestCase;

final class PayloadValidatorTest extends TestCase
{
    private PayloadValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new PayloadValidator();
    }

    public function testAllStarterTemplatesAreValidInBothModes(): void
    {
        $templates = ['blank', 'announcement', 'status-card', 'gallery', 'embed-card'];

        foreach ([CanonicalPayload::MODE_V2, CanonicalPayload::MODE_LEGACY] as $mode) {
            foreach ($templates as $template) {
                $payload = CanonicalPayload::template($template, $mode);
                $result = $this->validator->validate($payload);
                self::assertTrue(
                    $result->isValid(),
                    "Template {$template} ({$mode}) failed validation: ".implode('; ', $result->errors)
                );
            }
        }
    }

    public function testRejectsRootContentAndEmbedsUnderV2(): void
    {
        $result = $this->validator->validate([
            'flags' => Message::FLAG_IS_COMPONENTS_V2,
            'content' => 'Illegal root content',
            'embeds' => [['title' => 'Illegal embed']],
            'components' => [['type' => 10, 'content' => 'Hello']],
            'allowed_mentions' => ['parse' => []],
        ]);

        self::assertFalse($result->isValid());
        self::assertStringContainsString('content', implode(' ', $result->errors));
        self::assertStringContainsString('embeds', implode(' ', $result->errors));
    }

    public function testRejectsNestedContainersAndMissingSectionAccessory(): void
    {
        $result = $this->validator->validate([
            'flags' => Message::FLAG_IS_COMPONENTS_V2,
            'components' => [
                [
                    'type' => 17,
                    'components' => [
                        ['type' => 17, 'components' => [['type' => 10, 'content' => 'Nested']]],
                        ['type' => 9, 'components' => [['type' => 10, 'content' => 'No accessory']]],
                    ],
                ],
            ],
        ]);

        self::assertFalse($result->isValid());
        $joined = implode("\n", $result->errors);
        self::assertStringContainsString('cannot be nested', $joined);
        self::assertStringContainsString('requires an accessory', $joined);
    }

    public function testRejectsOver40ComponentsAndOver4000TextChars(): void
    {
        $children = [];
        for ($i = 0; $i < 41; $i++) {
            $children[] = ['type' => 10, 'content' => str_repeat('a', 110)];
        }

        $result = $this->validator->validate([
            'flags' => Message::FLAG_IS_COMPONENTS_V2,
            'components' => [['type' => 17, 'components' => $children]],
            'allowed_mentions' => ['parse' => []],
        ]);

        self::assertFalse($result->isValid());
        self::assertGreaterThan(40, $result->componentCount);
        self::assertGreaterThan(4000, $result->textDisplayChars);
    }

    public function testRejectsDuplicateCustomIdsAndNonAttachmentFileUrl(): void
    {
        $result = $this->validator->validate([
            'flags' => Message::FLAG_IS_COMPONENTS_V2,
            'components' => [
                [
                    'type' => 1,
                    'components' => [
                        ['type' => 2, 'style' => 1, 'label' => 'One', 'custom_id' => 'dup'],
                        ['type' => 2, 'style' => 2, 'label' => 'Two', 'custom_id' => 'dup'],
                    ],
                ],
                [
                    'type' => 13,
                    'file' => ['url' => 'https://example.com/file.txt'],
                ],
            ],
            'allowed_mentions' => ['parse' => []],
        ]);

        self::assertFalse($result->isValid());
        $joined = implode("\n", $result->errors);
        self::assertStringContainsString('duplicated', $joined);
        self::assertStringContainsString('attachment://', $joined);
    }

    public function testWarnsWhenMentionSyntaxPresentWithoutRestrictedAllowedMentions(): void
    {
        $result = $this->validator->validate([
            'flags' => Message::FLAG_IS_COMPONENTS_V2,
            'components' => [
                ['type' => 10, 'content' => 'Hello <@123456789012345678>!'],
            ],
        ]);

        self::assertTrue($result->isValid());
        self::assertNotEmpty($result->warnings);
        self::assertStringContainsString('allowed_mentions', $result->warnings[0]);
    }

    public function testRejectsPreviewComponentsByDefault(): void
    {
        $payload = [
            'flags' => Message::FLAG_IS_COMPONENTS_V2,
            'components' => [
                ['type' => 24, 'items' => []],
            ],
            'allowed_mentions' => ['parse' => []],
        ];

        self::assertFalse($this->validator->validate($payload, false)->isValid());
        $previewResult = $this->validator->validate($payload, true);
        self::assertTrue($previewResult->isValid());
        self::assertNotEmpty($previewResult->warnings);
    }

    public function testRejectsLegacyOverLimits(): void
    {
        $result = $this->validator->validate([
            'content' => str_repeat('x', 2001),
            'components' => [
                ['type' => 17, 'components' => [['type' => 10, 'content' => 'V2 without flag']]],
            ],
        ]);

        self::assertFalse($result->isValid());
        $joined = implode("\n", $result->errors);
        self::assertStringContainsString('2000', $joined);
        self::assertStringContainsString('IS_COMPONENTS_V2', $joined);
    }
}
