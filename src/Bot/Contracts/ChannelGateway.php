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
use React\Promise\PromiseInterface;

interface ChannelGateway
{
    /**
     * Send a built message to a target channel.
     *
     * @return PromiseInterface<array{id: string, channel_id: string}>
     */
    public function sendMessage(string $channelId, MessageBuilder $builder): PromiseInterface;

    /**
     * Fetch a message from a channel as a normalized associative array.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function fetchMessage(string $channelId, string $messageId): PromiseInterface;

    /**
     * Edit a bot-authored message in a channel.
     *
     * @return PromiseInterface<array{id: string, channel_id: string}>
     */
    public function editMessage(string $channelId, string $messageId, MessageBuilder $builder): PromiseInterface;

    /**
     * Download an attached JSON file from an allowlisted Discord CDN URL (<= 64 KiB).
     *
     * @return PromiseInterface<string>
     */
    public function fetchAttachment(string $url): PromiseInterface;

    /**
     * Return the current bot user ID (used to verify edit ownership).
     */
    public function botUserId(): string;
}
