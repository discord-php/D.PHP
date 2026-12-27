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
use DPHP\Bot\Contracts\ChannelGateway;
use React\Promise\PromiseInterface;
use RuntimeException;
use Throwable;

use function React\Promise\reject;
use function React\Promise\resolve;

final class FakeChannelGateway implements ChannelGateway
{
    /** @var array<int, array{channel_id: string, builder: MessageBuilder, payload: array<string, mixed>}> */
    public array $sent = [];

    /** @var array<int, array{channel_id: string, message_id: string, builder: MessageBuilder, payload: array<string, mixed>}> */
    public array $edited = [];

    /** @var array<string, array<string, mixed>> Keyed by "channelId:messageId" */
    public array $messages = [];

    /** @var array<string, string> Keyed by URL */
    public array $attachments = [];

    public ?Throwable $failNextSend = null;
    public ?Throwable $failNextFetch = null;
    public ?Throwable $failNextEdit = null;
    public ?Throwable $failNextAttachment = null;

    private int $nextMessageId = 900000000000000001;

    public function __construct(private readonly string $botId = '157746770539970560')
    {
    }

    public function botUserId(): string
    {
        return $this->botId;
    }

    public function seedMessage(string $channelId, string $messageId, array $data): void
    {
        $this->messages["{$channelId}:{$messageId}"] = $data;
    }

    public function sendMessage(string $channelId, MessageBuilder $builder): PromiseInterface
    {
        if ($this->failNextSend !== null) {
            $err = $this->failNextSend;
            $this->failNextSend = null;

            return reject($err);
        }

        $id = (string) ($this->nextMessageId++);
        $payload = json_decode(json_encode($builder->jsonSerialize(), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        $this->sent[] = [
            'channel_id' => $channelId,
            'builder' => $builder,
            'payload' => $payload,
        ];

        return resolve(['id' => $id, 'channel_id' => $channelId]);
    }

    public function fetchMessage(string $channelId, string $messageId): PromiseInterface
    {
        if ($this->failNextFetch !== null) {
            $err = $this->failNextFetch;
            $this->failNextFetch = null;

            return reject($err);
        }

        $key = "{$channelId}:{$messageId}";
        if (! isset($this->messages[$key])) {
            return reject(new RuntimeException("Message {$messageId} not found in channel {$channelId}."));
        }

        return resolve($this->messages[$key]);
    }

    public function editMessage(string $channelId, string $messageId, MessageBuilder $builder): PromiseInterface
    {
        if ($this->failNextEdit !== null) {
            $err = $this->failNextEdit;
            $this->failNextEdit = null;

            return reject($err);
        }

        $payload = json_decode(json_encode($builder->jsonSerialize(), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        $this->edited[] = [
            'channel_id' => $channelId,
            'message_id' => $messageId,
            'builder' => $builder,
            'payload' => $payload,
        ];

        return resolve(['id' => $messageId, 'channel_id' => $channelId]);
    }

    public function fetchAttachment(string $url): PromiseInterface
    {
        if ($this->failNextAttachment !== null) {
            $err = $this->failNextAttachment;
            $this->failNextAttachment = null;

            return reject($err);
        }

        if (! isset($this->attachments[$url])) {
            return reject(new RuntimeException("Attachment {$url} not found."));
        }

        return resolve($this->attachments[$url]);
    }
}
