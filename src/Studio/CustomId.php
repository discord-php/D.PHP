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

use InvalidArgumentException;

/**
 * Stateless, structured custom_id encoder/decoder for Studio component & modal interactions.
 * Format: `studio:<action>:<draftId>` (<= 100 chars, zero secrets).
 */
final class CustomId
{
    public const PREFIX = 'studio';

    public const ACTION_PREVIEW = 'preview';
    public const ACTION_EDIT_TEXT = 'edit_text';
    public const ACTION_ADD_BLOCK = 'add_block';
    public const ACTION_IMPORT_RAW = 'import_raw';
    public const ACTION_TOGGLE_MODE = 'toggle_mode';
    public const ACTION_EXPORT = 'export';
    public const ACTION_SEND_HERE = 'send_here';
    public const ACTION_RESET = 'reset';
    public const ACTION_OPEN = 'open';

    public const MODAL_EDIT_TEXT = 'modal_text';
    public const MODAL_ADD_BLOCK = 'modal_block';
    public const MODAL_IMPORT_RAW = 'modal_import';

    public function __construct(
        public readonly string $action,
        public readonly string $draftId,
        public readonly ?string $arg = null,
    ) {
    }

    public static function encode(string $action, string $draftId, ?string $arg = null): string
    {
        $parts = [self::PREFIX, $action, $draftId];
        if ($arg !== null && $arg !== '') {
            $parts[] = $arg;
        }
        $encoded = implode(':', $parts);
        if (strlen($encoded) > 100) {
            throw new InvalidArgumentException('Encoded Studio custom_id exceeds Discord 100-char limit.');
        }

        return $encoded;
    }

    public static function parse(string $customId): ?self
    {
        if (! str_starts_with($customId, self::PREFIX.':')) {
            return null;
        }

        $parts = explode(':', $customId, 4);
        if (count($parts) < 3 || $parts[1] === '' || $parts[2] === '') {
            return null;
        }

        return new self(
            action: $parts[1],
            draftId: $parts[2],
            arg: $parts[3] ?? null,
        );
    }
}
