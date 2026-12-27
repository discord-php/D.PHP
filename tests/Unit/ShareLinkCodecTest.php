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

use DPHP\Studio\CanonicalPayload;
use DPHP\Studio\ShareLinkCodec;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ShareLinkCodecTest extends TestCase
{
    public function testRoundTripV2AndLegacyPayloads(): void
    {
        $codec = new ShareLinkCodec('https://discordphp.org/studio.html');

        foreach (['announcement', 'status-card', 'gallery', 'embed-card'] as $template) {
            $payload = CanonicalPayload::template($template, CanonicalPayload::MODE_V2);
            $url = $codec->encodeUrl($payload);

            self::assertStringStartsWith('https://discordphp.org/studio.html#state=', $url);
            self::assertSame($payload->toArray(), $codec->decode($url));
        }

        $legacy = CanonicalPayload::template('announcement', CanonicalPayload::MODE_LEGACY);
        $token = $codec->encodeToken($legacy);
        self::assertSame($legacy->toArray(), $codec->decode($token));
    }

    public function testAcceptsQueryStateDataAndUncompressedPrefixes(): void
    {
        $codec = new ShareLinkCodec();
        $raw = ['content' => 'Hi', 'allowed_mentions' => ['parse' => []]];
        $b64 = rtrim(strtr(base64_encode(json_encode($raw, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        self::assertSame($raw, $codec->decode('https://discordphp.org/studio.html?state=v1u.'.$b64));
        self::assertSame($raw, $codec->decode('https://discordphp.org/studio.html?data=j1.'.$b64));
        self::assertSame($raw, $codec->decode('v1u.'.$b64));
    }

    public function testChoosesShorterEncodingBetweenV1AndV1u(): void
    {
        $codec = new ShareLinkCodec();

        $tiny = ['content' => 'a'];
        self::assertStringStartsWith('v1u.', $codec->encodeToken($tiny));

        $repetitive = ['content' => str_repeat('DiscordPHP Components V2! ', 25)];
        self::assertStringStartsWith('v1.', $codec->encodeToken($repetitive));
        self::assertSame($repetitive, $codec->decode($codec->encodeToken($repetitive)));
    }

    public function testRejectsDecompressionBomb(): void
    {
        $codec = new ShareLinkCodec();
        // Highly compressible 128 KiB payload exceeds 64 KiB decompressed cap
        $hugeJson = json_encode(['content' => str_repeat('A', 131072)], JSON_THROW_ON_ERROR);
        $deflated = gzdeflate($hugeJson, 9);
        self::assertIsString($deflated);
        $token = 'v1.'.rtrim(strtr(base64_encode($deflated), '+/', '-_'), '=');

        $this->expectException(InvalidArgumentException::class);
        $codec->decode($token);
    }

    public function testRejectsInvalidTokens(): void
    {
        $codec = new ShareLinkCodec();

        $this->expectException(InvalidArgumentException::class);
        $codec->decode('https://discordphp.org/studio.html#state=v9.invalid');
    }

    public function testDiscordLinkButtonLimitHelper(): void
    {
        $codec = new ShareLinkCodec();
        self::assertTrue($codec->fitsDiscordLinkButton(str_repeat('a', 512)));
        self::assertFalse($codec->fitsDiscordLinkButton(str_repeat('a', 513)));
    }
}
