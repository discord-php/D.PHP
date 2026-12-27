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
use Discord\Builders\ModalBuilder;
use Discord\Discord;
use Discord\Parts\Interactions\Interaction;
use Discord\Parts\Interactions\ModalSubmit;
use DPHP\Bot\Contracts\InteractionContext;
use React\Promise\PromiseInterface;

/**
 * Thin production adapter bridging DiscordPHP Interaction objects to InteractionContext.
 */
final class DiscordInteractionContext implements InteractionContext
{
    public function __construct(
        private readonly Discord $discord,
        private readonly Interaction $interaction,
    ) {
    }

    public function userId(): string
    {
        return (string) ($this->interaction->user?->id ?? $this->interaction->member?->user?->id ?? '');
    }

    public function channelId(): ?string
    {
        $id = $this->interaction->channel_id;

        return $id !== null && $id !== '' ? (string) $id : null;
    }

    public function guildId(): ?string
    {
        $id = $this->interaction->guild_id;

        return $id !== null && $id !== '' ? (string) $id : null;
    }

    public function canSendToChannel(string $channelId): bool
    {
        $perms = $this->resolveChannelPermissions($channelId);
        if ($perms === null) {
            return false;
        }

        return (bool) ($perms->administrator || $perms->manage_messages || $perms->send_messages);
    }

    public function canEditBotMessages(string $channelId): bool
    {
        $perms = $this->resolveChannelPermissions($channelId);
        if ($perms === null) {
            return false;
        }

        return (bool) ($perms->administrator || $perms->manage_messages);
    }

    public function respondWithMessage(MessageBuilder $builder, bool $ephemeral = true): PromiseInterface
    {
        return $this->interaction->respondWithMessage($builder, $ephemeral);
    }

    public function updateMessage(MessageBuilder $builder): PromiseInterface
    {
        return $this->interaction->updateMessage($builder);
    }

    public function sendFollowUp(MessageBuilder $builder, bool $ephemeral = true): PromiseInterface
    {
        return $this->interaction->sendFollowUpMessage($builder, $ephemeral);
    }

    public function showModal(ModalBuilder $modal): PromiseInterface
    {
        return $this->interaction->respondWithModal($modal);
    }

    public function resolvedAttachmentUrl(string $attachmentId): ?string
    {
        $resolved = $this->interaction->data?->resolved;
        $attachments = $resolved?->attachments;
        if ($attachments === null) {
            return null;
        }

        $attachment = $attachments->get('id', $attachmentId);
        if ($attachment === null) {
            return null;
        }

        $url = (string) ($attachment->url ?? '');

        return $url !== '' ? $url : null;
    }

    public function resolvedTargetMessage(): ?array
    {
        $targetId = $this->interaction->data?->target_id;
        $resolved = $this->interaction->data?->resolved;
        if ($targetId === null || $resolved === null || $resolved->messages === null) {
            return null;
        }

        $message = $resolved->messages->get('id', (string) $targetId);
        if ($message === null) {
            return null;
        }

        $raw = json_decode(json_encode($message->getRawAttributes(), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);

        return is_array($raw) ? $raw : null;
    }

    /**
     * Extract flattened modal field values keyed by custom_id from a ModalSubmit interaction.
     * Preserves boolean Checkbox values (never casts false to "").
     *
     * @return array<string, mixed>
     */
    public static function extractModalFields(ModalSubmit $interaction): array
    {
        $fields = [];
        $components = $interaction->data->components ?? [];

        foreach ($components as $top) {
            self::collectModalComponent($top, $fields);
        }

        return $fields;
    }

    /**
     * @param mixed                $component
     * @param array<string, mixed> $fields
     */
    private static function collectModalComponent(mixed $component, array &$fields): void
    {
        if (is_object($component)) {
            $raw = method_exists($component, 'getRawAttributes') ? $component->getRawAttributes() : (array) $component;
        } elseif (is_array($component)) {
            $raw = $component;
        } else {
            return;
        }

        // Label (18) wraps a single child in `component`
        if (isset($raw['component'])) {
            self::collectModalComponent($raw['component'], $fields);
        }

        // Legacy ActionRow wraps children in `components`
        if (isset($raw['components']) && is_iterable($raw['components'])) {
            foreach ($raw['components'] as $child) {
                self::collectModalComponent($child, $fields);
            }
        }

        $customId = isset($raw['custom_id']) && is_string($raw['custom_id']) ? $raw['custom_id'] : null;
        if ($customId === null || $customId === '') {
            return;
        }

        if (array_key_exists('values', $raw) && is_array($raw['values'])) {
            $fields[$customId] = array_values($raw['values']);
        } elseif (array_key_exists('value', $raw)) {
            // Preserve boolean values (Checkbox 23) before string handling.
            $value = $raw['value'];
            $fields[$customId] = is_bool($value) ? $value : (string) $value;
        }
    }

    private function resolveChannelPermissions(string $channelId): ?object
    {
        $guildId = $this->guildId();
        if ($guildId === null) {
            return null;
        }

        $guild = $this->discord->guilds->get('id', $guildId);
        $channel = $guild?->channels->get('id', $channelId);
        $member = $this->interaction->member;

        if ($member === null) {
            return null;
        }

        return $channel !== null ? $member->getPermissions($channel) : $member->getPermissions();
    }
}
