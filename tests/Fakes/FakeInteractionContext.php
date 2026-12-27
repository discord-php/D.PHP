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

namespace DPHP\Tests\Fakes;

use Discord\Builders\MessageBuilder;
use Discord\Builders\ModalBuilder;
use DPHP\Bot\Contracts\InteractionContext;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

final class FakeInteractionContext implements InteractionContext
{
    /** @var array<int, array{builder: MessageBuilder, payload: array<string, mixed>, ephemeral: bool}> */
    public array $responses = [];

    /** @var array<int, array{builder: MessageBuilder, payload: array<string, mixed>}> */
    public array $updates = [];

    /** @var array<int, array{builder: MessageBuilder, payload: array<string, mixed>, ephemeral: bool}> */
    public array $followUps = [];

    /** @var array<int, array{modal: ModalBuilder, payload: array<string, mixed>}> */
    public array $modals = [];

    /** @var array<string, string> */
    public array $attachments = [];

    /** @var array<string, mixed>|null */
    public ?array $targetMessage = null;

    public function __construct(
        private readonly string $userId = '100000000000000001',
        private readonly ?string $channelId = '200000000000000001',
        private readonly ?string $guildId = '300000000000000001',
        public bool $canSend = true,
        public bool $canEdit = true,
    ) {
    }

    public function userId(): string
    {
        return $this->userId;
    }

    public function channelId(): ?string
    {
        return $this->channelId;
    }

    public function guildId(): ?string
    {
        return $this->guildId;
    }

    public function canSendToChannel(string $channelId): bool
    {
        return $this->canSend;
    }

    public function canEditBotMessages(string $channelId): bool
    {
        return $this->canEdit;
    }

    public function respondWithMessage(MessageBuilder $builder, bool $ephemeral = true): PromiseInterface
    {
        $payload = json_decode(json_encode($builder->jsonSerialize(), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        $this->responses[] = [
            'builder' => $builder,
            'payload' => $payload,
            'ephemeral' => $ephemeral,
        ];

        return resolve(null);
    }

    public function updateMessage(MessageBuilder $builder): PromiseInterface
    {
        $payload = json_decode(json_encode($builder->jsonSerialize(), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        $this->updates[] = [
            'builder' => $builder,
            'payload' => $payload,
        ];

        return resolve(null);
    }

    public function sendFollowUp(MessageBuilder $builder, bool $ephemeral = true): PromiseInterface
    {
        $payload = json_decode(json_encode($builder->jsonSerialize(), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        $this->followUps[] = [
            'builder' => $builder,
            'payload' => $payload,
            'ephemeral' => $ephemeral,
        ];

        return resolve(null);
    }

    public function showModal(ModalBuilder $modal): PromiseInterface
    {
        $payload = json_decode(json_encode($modal->jsonSerialize(), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        $this->modals[] = [
            'modal' => $modal,
            'payload' => $payload,
        ];

        return resolve(null);
    }

    public function resolvedAttachmentUrl(string $attachmentId): ?string
    {
        return $this->attachments[$attachmentId] ?? null;
    }

    public function resolvedTargetMessage(): ?array
    {
        return $this->targetMessage;
    }
}
