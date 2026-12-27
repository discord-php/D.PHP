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
 * Represents a single user-owned interactive Message Studio draft.
 */
final class StudioDraft
{
    public function __construct(
        public readonly string $id,
        public readonly string $ownerId,
        public readonly CanonicalPayload $payload,
        public readonly int $createdAt,
        public readonly int $updatedAt,
        public readonly ?string $sourceChannelId = null,
        public readonly ?string $sourceMessageId = null,
    ) {
    }

    public function withPayload(CanonicalPayload $payload, int $updatedAt): self
    {
        return new self(
            id: $this->id,
            ownerId: $this->ownerId,
            payload: $payload,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt,
            sourceChannelId: $this->sourceChannelId,
            sourceMessageId: $this->sourceMessageId,
        );
    }
}
