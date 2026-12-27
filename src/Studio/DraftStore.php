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

use DPHP\Bot\Contracts\Clock;

/**
 * Bounded per-user TTL draft store for Message Studio sessions.
 */
final class DraftStore
{
    /** @var array<string, StudioDraft> */
    private array $drafts = [];

    private int $sequence = 0;

    public function __construct(
        private readonly Clock $clock,
        private readonly int $ttlSeconds = 3600,
        private readonly int $maxPerOwner = 10,
        private readonly int $maxTotal = 500,
    ) {
    }

    public function create(
        string $ownerId,
        CanonicalPayload $payload,
        ?string $sourceChannelId = null,
        ?string $sourceMessageId = null,
    ): StudioDraft {
        $this->pruneExpired();

        $now = $this->clock->now();
        $id = $this->nextId();
        $draft = new StudioDraft(
            id: $id,
            ownerId: $ownerId,
            payload: $payload,
            createdAt: $now,
            updatedAt: $now,
            sourceChannelId: $sourceChannelId,
            sourceMessageId: $sourceMessageId,
        );

        $this->drafts[$id] = $draft;
        $this->enforceLimits($ownerId);

        return $draft;
    }

    public function get(string $draftId): ?StudioDraft
    {
        $this->pruneExpired();

        return $this->drafts[$draftId] ?? null;
    }

    public function getForOwner(string $draftId, string $ownerId): ?StudioDraft
    {
        $draft = $this->get($draftId);
        if ($draft === null || $draft->ownerId !== $ownerId) {
            return null;
        }

        return $draft;
    }

    public function latestForOwner(string $ownerId): ?StudioDraft
    {
        $this->pruneExpired();

        $latest = null;
        foreach ($this->drafts as $draft) {
            if ($draft->ownerId !== $ownerId) {
                continue;
            }
            if ($latest === null || $draft->updatedAt >= $latest->updatedAt) {
                $latest = $draft;
            }
        }

        return $latest;
    }

    public function save(StudioDraft $draft): StudioDraft
    {
        $this->pruneExpired();
        $this->drafts[$draft->id] = $draft;
        $this->enforceLimits($draft->ownerId);

        return $draft;
    }

    public function delete(string $draftId): void
    {
        unset($this->drafts[$draftId]);
    }

    public function count(): int
    {
        $this->pruneExpired();

        return count($this->drafts);
    }

    public function pruneExpired(): int
    {
        $now = $this->clock->now();
        $removed = 0;

        foreach ($this->drafts as $id => $draft) {
            if (($now - $draft->updatedAt) >= $this->ttlSeconds) {
                unset($this->drafts[$id]);
                $removed++;
            }
        }

        return $removed;
    }

    private function enforceLimits(string $ownerId): void
    {
        $ownerDrafts = array_filter($this->drafts, static fn (StudioDraft $d): bool => $d->ownerId === $ownerId);
        if (count($ownerDrafts) > $this->maxPerOwner) {
            uasort($ownerDrafts, static fn (StudioDraft $a, StudioDraft $b): int => $a->updatedAt <=> $b->updatedAt);
            $excess = count($ownerDrafts) - $this->maxPerOwner;
            foreach (array_slice(array_keys($ownerDrafts), 0, $excess) as $evictId) {
                unset($this->drafts[$evictId]);
            }
        }

        if (count($this->drafts) > $this->maxTotal) {
            uasort($this->drafts, static fn (StudioDraft $a, StudioDraft $b): int => $a->updatedAt <=> $b->updatedAt);
            $excess = count($this->drafts) - $this->maxTotal;
            foreach (array_slice(array_keys($this->drafts), 0, $excess) as $evictId) {
                unset($this->drafts[$evictId]);
            }
        }
    }

    private function nextId(): string
    {
        $this->sequence++;

        return sprintf('d%x%03x', $this->clock->now() & 0xFFFFF, $this->sequence & 0xFFF);
    }
}
