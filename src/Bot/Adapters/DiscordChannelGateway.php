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

namespace DPHP\Bot\Adapters;

use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Parts\Channel\Message\Message;
use DPHP\Bot\Contracts\ChannelGateway;
use DPHP\Studio\ShareLinkCodec;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use RuntimeException;

use function React\Promise\reject;

/**
 * Thin production adapter for Discord channel message operations and allowlisted CDN JSON attachment fetch.
 */
final class DiscordChannelGateway implements ChannelGateway
{
    private const ALLOWED_CDN_HOSTS = [
        'cdn.discordapp.com',
        'media.discordapp.net',
    ];

    public function __construct(
        private readonly Discord $discord,
        private readonly ?Browser $browser = null,
    ) {
    }

    public function botUserId(): string
    {
        return (string) ($this->discord->id ?? '');
    }

    public function sendMessage(string $channelId, MessageBuilder $builder): PromiseInterface
    {
        $channel = $this->discord->getChannel($channelId);
        if ($channel === null) {
            return reject(new RuntimeException("Channel `{$channelId}` is not accessible in the bot cache."));
        }

        return $channel->sendMessage($builder)->then(
            static fn (Message $message): array => [
                'id' => (string) $message->id,
                'channel_id' => (string) $message->channel_id,
            ]
        );
    }

    public function fetchMessage(string $channelId, string $messageId): PromiseInterface
    {
        $channel = $this->discord->getChannel($channelId);
        if ($channel === null) {
            return reject(new RuntimeException("Channel `{$channelId}` is not accessible in the bot cache."));
        }

        return $channel->messages->fetch($messageId)->then(
            static function (Message $message): array {
                $raw = json_decode(json_encode($message->getRawAttributes(), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);

                return is_array($raw) ? $raw : [];
            }
        );
    }

    public function editMessage(string $channelId, string $messageId, MessageBuilder $builder): PromiseInterface
    {
        $channel = $this->discord->getChannel($channelId);
        if ($channel === null) {
            return reject(new RuntimeException("Channel `{$channelId}` is not accessible in the bot cache."));
        }

        return $channel->messages->fetch($messageId)->then(
            static fn (Message $message): PromiseInterface => $message->edit($builder)
        )->then(
            static fn (Message $updated): array => [
                'id' => (string) $updated->id,
                'channel_id' => (string) $updated->channel_id,
            ]
        );
    }

    public function fetchAttachment(string $url): PromiseInterface
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme !== 'https' || ! in_array($host, self::ALLOWED_CDN_HOSTS, true)) {
            return reject(new InvalidArgumentException('Attachment URL must be an https:// Discord CDN URL.'));
        }

        $browser = ($this->browser ?? new Browser($this->discord->getLoop()))
            ->withTimeout(10.0)
            ->withResponseBuffer(ShareLinkCodec::MAX_DECOMPRESSED_BYTES + 1);

        return $browser->get($url)->then(
            static function (ResponseInterface $response): string {
                $body = (string) $response->getBody();
                if (strlen($body) > ShareLinkCodec::MAX_DECOMPRESSED_BYTES) {
                    throw new InvalidArgumentException('Uploaded JSON file exceeds 64 KiB limit.');
                }

                return $body;
            }
        );
    }
}
