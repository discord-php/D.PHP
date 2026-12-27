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

use DPHP\Support\ApiReference;
use PHPUnit\Framework\TestCase;

final class ApiReferenceTest extends TestCase
{
    public function testEmptyQueryReturnsHelpfulHint(): void
    {
        $ref = new ApiReference();
        $reply = $ref->lookup('   ');

        self::assertStringContainsString('Discord\\Discord::listenCommand', $reply);
        self::assertStringContainsString('https://discord-php.github.io/DiscordPHP/namespaces/discord.html', $reply);
    }
}
