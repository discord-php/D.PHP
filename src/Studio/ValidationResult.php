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

/**
 * Result of validating a Discord message payload against Legacy or Components V2 limits.
 */
final class ValidationResult
{
    /**
     * @param string[] $errors
     * @param string[] $warnings
     */
    public function __construct(
        public readonly array $errors,
        public readonly array $warnings,
        public readonly int $componentCount = 0,
        public readonly int $textDisplayChars = 0,
        public readonly int $embedChars = 0,
    ) {
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }
}
