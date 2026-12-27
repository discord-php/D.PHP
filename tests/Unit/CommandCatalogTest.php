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

use Discord\Parts\Application\Command\Command;
use DPHP\Bot\CommandCatalog;
use PHPUnit\Framework\TestCase;

final class CommandCatalogTest extends TestCase
{
    public function testCatalogPreservesSupportCommandsAndDefinesStudioSurface(): void
    {
        $schemas = CommandCatalog::schemas();
        $byName = [];
        foreach ($schemas as $schema) {
            $byName[$schema['name']] = $schema;
        }

        foreach (['help', 'support', 'docs', 'status', 'diagnostics', 'studio', CommandCatalog::CONTEXT_EXPORT_TO_STUDIO] as $expected) {
            self::assertArrayHasKey($expected, $byName, "Missing command {$expected}");
        }

        self::assertSame(Command::MESSAGE, $byName[CommandCatalog::CONTEXT_EXPORT_TO_STUDIO]['type']);
        self::assertArrayNotHasKey('description', $byName[CommandCatalog::CONTEXT_EXPORT_TO_STUDIO]);

        $subcommands = [];
        foreach ($byName['studio']['options'] as $sub) {
            $subcommands[$sub['name']] = array_column($sub['options'] ?? [], 'name');
        }

        self::assertSame(['mode', 'template'], $subcommands['new']);
        self::assertSame(['url', 'payload', 'file'], $subcommands['import']);
        self::assertSame(['url', 'payload', 'file'], $subcommands['preview']);
        self::assertSame(['message', 'channel'], $subcommands['export']);
        self::assertSame(['channel', 'draft_id', 'url', 'payload', 'file'], $subcommands['send']);
        self::assertSame(['message', 'draft_id', 'url', 'payload', 'file'], $subcommands['edit']);
    }

    public function testDumpCommandsCliMatchesCatalogSchemas(): void
    {
        $script = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'dump-commands.php';
        $output = [];
        $exitCode = 0;
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script), $output, $exitCode);

        self::assertSame(0, $exitCode);
        $decoded = json_decode(implode("\n", $output), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame(CommandCatalog::schemas(), $decoded);
    }
}
