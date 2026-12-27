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

namespace DPHP\Bot\Contracts;

use Discord\Builders\MessageBuilder;
use Discord\Builders\ModalBuilder;
use React\Promise\PromiseInterface;

interface InteractionContext
{
    public function userId(): string;

    public function channelId(): ?string;

    public function guildId(): ?string;

    public function canSendToChannel(string $channelId): bool;

    public function canEditBotMessages(string $channelId): bool;

    /**
     * @return PromiseInterface<mixed>
     */
    public function respondWithMessage(MessageBuilder $builder, bool $ephemeral = true): PromiseInterface;

    /**
     * @return PromiseInterface<mixed>
     */
    public function updateMessage(MessageBuilder $builder): PromiseInterface;

    /**
     * @return PromiseInterface<mixed>
     */
    public function sendFollowUp(MessageBuilder $builder, bool $ephemeral = true): PromiseInterface;

    /**
     * @return PromiseInterface<mixed>
     */
    public function showModal(ModalBuilder $modal): PromiseInterface;

    public function resolvedAttachmentUrl(string $attachmentId): ?string;

    /**
     * Normalized message array for Command::MESSAGE context menu interactions.
     *
     * @return array<string, mixed>|null
     */
    public function resolvedTargetMessage(): ?array;
}
