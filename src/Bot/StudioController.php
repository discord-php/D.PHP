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

namespace DPHP\Bot;

use Discord\Parts\Channel\Message\Message;
use DPHP\Bot\Contracts\ChannelGateway;
use DPHP\Bot\Contracts\Clock;
use DPHP\Bot\Contracts\InteractionContext;
use DPHP\Studio\CanonicalPayload;
use DPHP\Studio\CustomId;
use DPHP\Studio\DraftStore;
use DPHP\Studio\PayloadHydrator;
use DPHP\Studio\PayloadValidator;
use DPHP\Studio\ShareLinkCodec;
use DPHP\Studio\StudioDraft;
use DPHP\Studio\StudioWorkbenchRenderer;
use InvalidArgumentException;
use JsonException;
use React\Promise\PromiseInterface;
use Throwable;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Handles all /studio slash subcommands, Export to Studio context menu, component interactions, and modal submits.
 * Completely decoupled from live Discord gateway via InteractionContext & ChannelGateway for offline PHPUnit testing.
 */
final class StudioController
{
    public function __construct(
        private readonly DraftStore $drafts,
        private readonly PayloadValidator $validator,
        private readonly PayloadHydrator $hydrator,
        private readonly ShareLinkCodec $codec,
        private readonly StudioWorkbenchRenderer $renderer,
        private readonly ChannelGateway $gateway,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Dispatch `/studio <subcommand>`.
     *
     * @param array<string, mixed> $options
     *
     * @return PromiseInterface<mixed>
     */
    public function handleStudioCommand(InteractionContext $ctx, string $subcommand, array $options = []): PromiseInterface
    {
        return match ($subcommand) {
            'new' => $this->handleNew($ctx, $options),
            'import' => $this->handleImport($ctx, $options),
            'preview' => $this->handlePreview($ctx, $options),
            'export' => $this->handleExport($ctx, $options),
            'send' => $this->handleSend($ctx, $options),
            'edit' => $this->handleEdit($ctx, $options),
            default => $ctx->respondWithMessage(
                $this->renderer->renderNotice('Unknown Subcommand', "Unsupported `/studio` subcommand `{$subcommand}`.", StudioWorkbenchRenderer::COLOR_DANGER),
                true
            ),
        };
    }

    /**
     * Dispatch `Export to Studio` message context menu (`Command::MESSAGE`).
     *
     * @return PromiseInterface<mixed>
     */
    public function handleExportMessageContext(InteractionContext $ctx): PromiseInterface
    {
        $targetMessage = $ctx->resolvedTargetMessage();
        if ($targetMessage === null) {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice(
                    'Export Failed',
                    'Could not read the selected message from the Discord interaction payload.',
                    StudioWorkbenchRenderer::COLOR_DANGER
                ),
                true
            );
        }

        $payload = $this->hydrator->fromMessageArray($targetMessage);
        $validation = $this->validator->validate($payload);
        $draft = $this->drafts->create(
            ownerId: $ctx->userId(),
            payload: $payload,
            sourceChannelId: isset($targetMessage['channel_id']) ? (string) $targetMessage['channel_id'] : $ctx->channelId(),
            sourceMessageId: isset($targetMessage['id']) ? (string) $targetMessage['id'] : null,
        );

        return $ctx->respondWithMessage(
            $this->renderer->renderExportCard($draft, $validation, 'Exported Message to Studio'),
            true
        );
    }

    /**
     * Dispatch stateless `studio:*` button/select interactions.
     *
     * @return PromiseInterface<mixed>
     */
    public function handleComponentInteraction(InteractionContext $ctx, string $customId): PromiseInterface
    {
        $parsed = CustomId::parse($customId);
        if ($parsed === null) {
            return resolve(null);
        }

        $draft = $this->drafts->getForOwner($parsed->draftId, $ctx->userId());
        if ($draft === null) {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice(
                    'Draft Unavailable',
                    'This Studio draft has expired or belongs to another user. Run `/studio new` to start a new draft.',
                    StudioWorkbenchRenderer::COLOR_WARNING
                ),
                true
            );
        }

        return match ($parsed->action) {
            CustomId::ACTION_OPEN => $ctx->respondWithMessage(
                $this->renderer->renderWorkbench($draft, $this->validator->validate($draft->payload)),
                true
            ),
            CustomId::ACTION_PREVIEW => $this->renderLivePreviewResponse($ctx, $draft->payload),
            CustomId::ACTION_EDIT_TEXT => $ctx->showModal($this->renderer->buildEditTextModal($draft)),
            CustomId::ACTION_ADD_BLOCK => $ctx->showModal($this->renderer->buildAddBlockModal($draft)),
            CustomId::ACTION_IMPORT_RAW => $ctx->showModal($this->renderer->buildImportModal($draft)),
            CustomId::ACTION_TOGGLE_MODE => $this->handleToggleMode($ctx, $draft),
            CustomId::ACTION_EXPORT => $ctx->respondWithMessage(
                $this->renderer->renderExportCard($draft, $this->validator->validate($draft->payload), 'Studio Draft Export'),
                true
            ),
            CustomId::ACTION_SEND_HERE => $this->sendDraftToChannel($ctx, $draft->payload, $ctx->channelId()),
            CustomId::ACTION_RESET => $this->handleResetDraft($ctx, $draft),
            default => $ctx->respondWithMessage(
                $this->renderer->renderNotice('Unknown Action', "Unrecognized Studio action `{$parsed->action}`.", StudioWorkbenchRenderer::COLOR_DANGER),
                true
            ),
        };
    }

    /**
     * Dispatch stateless `studio:modal_*` modal submissions.
     *
     * @param array<string, mixed> $fields Map of field custom_id => submitted value (string|bool|string[])
     *
     * @return PromiseInterface<mixed>
     */
    public function handleModalSubmit(InteractionContext $ctx, string $customId, array $fields): PromiseInterface
    {
        $parsed = CustomId::parse($customId);
        if ($parsed === null) {
            return resolve(null);
        }

        $draft = $this->drafts->getForOwner($parsed->draftId, $ctx->userId());
        if ($draft === null) {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice(
                    'Draft Unavailable',
                    'This Studio draft has expired or belongs to another user. Run `/studio new` to start a new draft.',
                    StudioWorkbenchRenderer::COLOR_WARNING
                ),
                true
            );
        }

        return match ($parsed->action) {
            CustomId::MODAL_EDIT_TEXT => $this->applyEditTextModal($ctx, $draft, $fields),
            CustomId::MODAL_ADD_BLOCK => $this->applyAddBlockModal($ctx, $draft, $fields),
            CustomId::MODAL_IMPORT_RAW => $this->applyImportModal($ctx, $draft, $fields),
            default => $ctx->respondWithMessage(
                $this->renderer->renderNotice('Unknown Modal', "Unrecognized Studio modal `{$parsed->action}`.", StudioWorkbenchRenderer::COLOR_DANGER),
                true
            ),
        };
    }

    /**
     * Parse either a raw Discord message snowflake ID or a Discord message jump URL.
     *
     * @return array{channel_id: ?string, message_id: string}
     */
    public static function parseMessageReference(string $input): array
    {
        $trimmed = trim($input);
        if (preg_match('/^\d{17,22}$/', $trimmed) === 1) {
            return ['channel_id' => null, 'message_id' => $trimmed];
        }

        if (preg_match('~^https?://(?:(?:ptb|canary)\.)?discord(?:app)?\.com/channels/(?:@me|\d{17,22})/(\d{17,22})/(\d{17,22})(?:[/?#].*)?$~i', $trimmed, $m) === 1) {
            return ['channel_id' => $m[1], 'message_id' => $m[2]];
        }

        throw new InvalidArgumentException('Provide a valid Discord message ID or message link (`https://discord.com/channels/<guild>/<channel>/<message>`).');
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return PromiseInterface<mixed>
     */
    private function handleNew(InteractionContext $ctx, array $options): PromiseInterface
    {
        $mode = is_string($options['mode'] ?? null) ? $options['mode'] : CanonicalPayload::MODE_V2;
        $template = is_string($options['template'] ?? null) ? $options['template'] : 'blank';

        $payload = CanonicalPayload::template($template, $mode);
        $draft = $this->drafts->create($ctx->userId(), $payload);
        $validation = $this->validator->validate($payload);

        return $ctx->respondWithMessage(
            $this->renderer->renderWorkbench($draft, $validation, "Created new `{$template}` draft."),
            true
        );
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return PromiseInterface<mixed>
     */
    private function handleImport(InteractionContext $ctx, array $options): PromiseInterface
    {
        return $this->resolvePayloadFromInput($ctx, $options, false)->then(
            function (array $rawData) use ($ctx): PromiseInterface {
                $rawValidation = $this->validator->validate($rawData);
                $payload = CanonicalPayload::fromArray($rawData);
                $draft = $this->drafts->create($ctx->userId(), $payload);
                $validation = $rawValidation->isValid() ? $this->validator->validate($payload) : $rawValidation;

                $notice = $validation->isValid()
                    ? 'Imported payload cleanly into draft `'.$draft->id.'`.'
                    : 'Imported with validation issues — fix errors before sending.';

                return $ctx->respondWithMessage(
                    $this->renderer->renderWorkbench($draft, $validation, $notice),
                    true
                );
            },
            fn (Throwable $error): PromiseInterface => $ctx->respondWithMessage(
                $this->renderer->renderNotice('Import Failed', $error->getMessage(), StudioWorkbenchRenderer::COLOR_DANGER),
                true
            )
        );
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return PromiseInterface<mixed>
     */
    private function handlePreview(InteractionContext $ctx, array $options): PromiseInterface
    {
        return $this->resolvePayloadFromInput($ctx, $options, true)->then(
            function (array $rawData) use ($ctx): PromiseInterface {
                $validation = $this->validator->validate($rawData);
                if (! $validation->isValid()) {
                    return $ctx->respondWithMessage(
                        $this->renderer->renderNotice(
                            'Preview Validation Failed',
                            implode("\n", array_map(static fn (string $e): string => '- '.$e, array_slice($validation->errors, 0, 8))),
                            StudioWorkbenchRenderer::COLOR_DANGER
                        ),
                        true
                    );
                }

                return $this->renderLivePreviewResponse($ctx, CanonicalPayload::fromArray($rawData));
            },
            fn (Throwable $error): PromiseInterface => $ctx->respondWithMessage(
                $this->renderer->renderNotice('Preview Failed', $error->getMessage(), StudioWorkbenchRenderer::COLOR_DANGER),
                true
            )
        );
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return PromiseInterface<mixed>
     */
    private function handleExport(InteractionContext $ctx, array $options): PromiseInterface
    {
        $messageInput = is_string($options['message'] ?? null) ? $options['message'] : '';
        try {
            $ref = self::parseMessageReference($messageInput);
        } catch (InvalidArgumentException $error) {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice('Invalid Message Reference', $error->getMessage(), StudioWorkbenchRenderer::COLOR_DANGER),
                true
            );
        }

        $channelId = $ref['channel_id']
            ?? (is_string($options['channel'] ?? null) && $options['channel'] !== '' ? $options['channel'] : null)
            ?? $ctx->channelId();

        if ($channelId === null || $channelId === '') {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice('Channel Required', 'Could not determine which channel contains that message. Pass a message link or the `channel` option.', StudioWorkbenchRenderer::COLOR_DANGER),
                true
            );
        }

        return $this->gateway->fetchMessage($channelId, $ref['message_id'])->then(
            function (array $messageData) use ($ctx, $channelId, $ref): PromiseInterface {
                $payload = $this->hydrator->fromMessageArray($messageData);
                $validation = $this->validator->validate($payload);
                $draft = $this->drafts->create(
                    ownerId: $ctx->userId(),
                    payload: $payload,
                    sourceChannelId: $channelId,
                    sourceMessageId: $ref['message_id'],
                );

                return $ctx->respondWithMessage(
                    $this->renderer->renderExportCard($draft, $validation, 'Exported Message to Studio'),
                    true
                );
            },
            fn (Throwable $error): PromiseInterface => $ctx->respondWithMessage(
                $this->renderer->renderNotice('Export Failed', 'Could not fetch message: '.$error->getMessage(), StudioWorkbenchRenderer::COLOR_DANGER),
                true
            )
        );
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return PromiseInterface<mixed>
     */
    private function handleSend(InteractionContext $ctx, array $options): PromiseInterface
    {
        $targetChannelId = (is_string($options['channel'] ?? null) && $options['channel'] !== '')
            ? $options['channel']
            : $ctx->channelId();

        return $this->resolvePayloadFromInput($ctx, $options, true)->then(
            function (array $rawData) use ($ctx, $targetChannelId): PromiseInterface {
                $validation = $this->validator->validate($rawData);
                if (! $validation->isValid()) {
                    return $ctx->respondWithMessage(
                        $this->renderer->renderNotice(
                            'Cannot Send Invalid Payload',
                            implode("\n", array_map(static fn (string $e): string => '- '.$e, array_slice($validation->errors, 0, 8))),
                            StudioWorkbenchRenderer::COLOR_DANGER
                        ),
                        true
                    );
                }

                return $this->sendDraftToChannel($ctx, CanonicalPayload::fromArray($rawData), $targetChannelId);
            },
            fn (Throwable $error): PromiseInterface => $ctx->respondWithMessage(
                $this->renderer->renderNotice('Send Failed', $error->getMessage(), StudioWorkbenchRenderer::COLOR_DANGER),
                true
            )
        );
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return PromiseInterface<mixed>
     */
    private function handleEdit(InteractionContext $ctx, array $options): PromiseInterface
    {
        $messageInput = is_string($options['message'] ?? null) ? $options['message'] : '';
        try {
            $ref = self::parseMessageReference($messageInput);
        } catch (InvalidArgumentException $error) {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice('Invalid Message Reference', $error->getMessage(), StudioWorkbenchRenderer::COLOR_DANGER),
                true
            );
        }

        $channelId = $ref['channel_id'] ?? $ctx->channelId();
        if ($channelId === null || $channelId === '') {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice('Channel Required', 'Pass a full Discord message link or run `/studio edit` inside the target channel.', StudioWorkbenchRenderer::COLOR_DANGER),
                true
            );
        }

        if (! $ctx->canEditBotMessages($channelId)) {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice(
                    'Permission Denied',
                    'You need the **Manage Messages** permission in the target channel to edit bot messages with `/studio edit`.',
                    StudioWorkbenchRenderer::COLOR_DANGER
                ),
                true
            );
        }

        return $this->resolvePayloadFromInput($ctx, $options, true)->then(
            function (array $rawData) use ($ctx, $channelId, $ref): PromiseInterface {
                $validation = $this->validator->validate($rawData);
                if (! $validation->isValid()) {
                    return $ctx->respondWithMessage(
                        $this->renderer->renderNotice(
                            'Cannot Edit With Invalid Payload',
                            implode("\n", array_map(static fn (string $e): string => '- '.$e, array_slice($validation->errors, 0, 8))),
                            StudioWorkbenchRenderer::COLOR_DANGER
                        ),
                        true
                    );
                }

                $newPayload = CanonicalPayload::fromArray($rawData);

                return $this->gateway->fetchMessage($channelId, $ref['message_id'])->then(
                    function (array $existing) use ($ctx, $channelId, $ref, $newPayload): PromiseInterface {
                        $authorId = (string) ($existing['author']['id'] ?? $existing['author_id'] ?? '');
                        if ($authorId !== '' && $authorId !== $this->gateway->botUserId()) {
                            return $ctx->respondWithMessage(
                                $this->renderer->renderNotice(
                                    'Cannot Edit Message',
                                    'Discord only allows a bot to edit messages that it authored itself.',
                                    StudioWorkbenchRenderer::COLOR_DANGER
                                ),
                                true
                            );
                        }

                        $existingFlags = isset($existing['flags']) && is_int($existing['flags']) ? $existing['flags'] : 0;
                        $existingIsV2 = ($existingFlags & Message::FLAG_IS_COMPONENTS_V2) !== 0;

                        if ($existingIsV2 !== $newPayload->isV2()) {
                            $fromMode = $existingIsV2 ? 'Components V2' : 'Legacy';
                            $toMode = $newPayload->isV2() ? 'Components V2' : 'Legacy';

                            return $ctx->respondWithMessage(
                                $this->renderer->renderNotice(
                                    'Irreversible Components V2 Flag Mismatch',
                                    sprintf(
                                        'Message `%s` is **%s**, but your payload is **%s**. Discord does not allow toggling `IS_COMPONENTS_V2` (`32768`) on edit. Delete the message and re-send it with `/studio send` instead.',
                                        $ref['message_id'],
                                        $fromMode,
                                        $toMode
                                    ),
                                    StudioWorkbenchRenderer::COLOR_WARNING
                                ),
                                true
                            );
                        }

                        try {
                            $builder = $this->hydrator->toMessageBuilder($newPayload);
                        } catch (Throwable $error) {
                            return $ctx->respondWithMessage(
                                $this->renderer->renderNotice('Build Failed', $error->getMessage(), StudioWorkbenchRenderer::COLOR_DANGER),
                                true
                            );
                        }

                        return $this->gateway->editMessage($channelId, $ref['message_id'], $builder)->then(
                            fn (array $updated): PromiseInterface => $ctx->respondWithMessage(
                                $this->renderer->renderNotice(
                                    'Message Updated',
                                    sprintf('Edited message `%s` in <#%s>.', $updated['id'], $updated['channel_id']),
                                    StudioWorkbenchRenderer::COLOR_SUCCESS
                                ),
                                true
                            ),
                            fn (Throwable $error): PromiseInterface => $ctx->respondWithMessage(
                                $this->renderer->renderNotice('Edit Failed', 'Discord rejected the edit: '.$error->getMessage(), StudioWorkbenchRenderer::COLOR_DANGER),
                                true
                            )
                        );
                    },
                    fn (Throwable $error): PromiseInterface => $ctx->respondWithMessage(
                        $this->renderer->renderNotice('Fetch Failed', 'Could not inspect target message: '.$error->getMessage(), StudioWorkbenchRenderer::COLOR_DANGER),
                        true
                    )
                );
            },
            fn (Throwable $error): PromiseInterface => $ctx->respondWithMessage(
                $this->renderer->renderNotice('Edit Failed', $error->getMessage(), StudioWorkbenchRenderer::COLOR_DANGER),
                true
            )
        );
    }

    /**
     * @return PromiseInterface<mixed>
     */
    private function sendDraftToChannel(InteractionContext $ctx, CanonicalPayload $payload, ?string $targetChannelId): PromiseInterface
    {
        if ($targetChannelId === null || $targetChannelId === '') {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice('Channel Required', 'Could not determine a target channel.', StudioWorkbenchRenderer::COLOR_DANGER),
                true
            );
        }

        if (! $ctx->canSendToChannel($targetChannelId)) {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice(
                    'Permission Denied',
                    'You need **Send Messages** or **Manage Messages** permission in <#'.$targetChannelId.'> to send via Studio.',
                    StudioWorkbenchRenderer::COLOR_DANGER
                ),
                true
            );
        }

        $validation = $this->validator->validate($payload);
        if (! $validation->isValid()) {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice(
                    'Validation Failed',
                    implode("\n", array_map(static fn (string $e): string => '- '.$e, array_slice($validation->errors, 0, 8))),
                    StudioWorkbenchRenderer::COLOR_DANGER
                ),
                true
            );
        }

        try {
            $builder = $this->hydrator->toMessageBuilder($payload);
        } catch (Throwable $error) {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice('Build Failed', $error->getMessage(), StudioWorkbenchRenderer::COLOR_DANGER),
                true
            );
        }

        return $this->gateway->sendMessage($targetChannelId, $builder)->then(
            fn (array $sent): PromiseInterface => $ctx->respondWithMessage(
                $this->renderer->renderNotice(
                    'Message Sent',
                    sprintf('Posted message `%s` to <#%s> with `allowed_mentions` safeguarded.', $sent['id'], $sent['channel_id']),
                    StudioWorkbenchRenderer::COLOR_SUCCESS
                ),
                true
            ),
            fn (Throwable $error): PromiseInterface => $ctx->respondWithMessage(
                $this->renderer->renderNotice('Send Failed', 'Discord rejected the send request: '.$error->getMessage(), StudioWorkbenchRenderer::COLOR_DANGER),
                true
            )
        );
    }

    /**
     * @return PromiseInterface<mixed>
     */
    private function renderLivePreviewResponse(InteractionContext $ctx, CanonicalPayload $payload): PromiseInterface
    {
        $validation = $this->validator->validate($payload);
        if (! $validation->isValid()) {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice(
                    'Preview Blocked by Validation Errors',
                    implode("\n", array_map(static fn (string $e): string => '- '.$e, array_slice($validation->errors, 0, 8))),
                    StudioWorkbenchRenderer::COLOR_DANGER
                ),
                true
            );
        }

        try {
            $builder = $this->hydrator->toMessageBuilder($payload);
        } catch (Throwable $error) {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice('Preview Failed', $error->getMessage(), StudioWorkbenchRenderer::COLOR_DANGER),
                true
            );
        }

        return $ctx->respondWithMessage($builder, true);
    }

    /**
     * @return PromiseInterface<mixed>
     */
    private function handleToggleMode(InteractionContext $ctx, StudioDraft $draft): PromiseInterface
    {
        $updatedPayload = $draft->payload->withToggledMode();
        $updatedDraft = $this->drafts->save($draft->withPayload($updatedPayload, $this->clock->now()));
        $validation = $this->validator->validate($updatedPayload);
        $modeName = $updatedPayload->isV2() ? 'Components V2' : 'Legacy';

        return $ctx->updateMessage(
            $this->renderer->renderWorkbench($updatedDraft, $validation, "Switched draft to **{$modeName}** mode.")
        );
    }

    /**
     * @return PromiseInterface<mixed>
     */
    private function handleResetDraft(InteractionContext $ctx, StudioDraft $draft): PromiseInterface
    {
        $freshPayload = CanonicalPayload::template('blank', $draft->payload->mode);
        $updatedDraft = $this->drafts->save($draft->withPayload($freshPayload, $this->clock->now()));

        return $ctx->updateMessage(
            $this->renderer->renderWorkbench($updatedDraft, $this->validator->validate($freshPayload), 'Draft reset to blank template.')
        );
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return PromiseInterface<mixed>
     */
    private function applyEditTextModal(InteractionContext $ctx, StudioDraft $draft, array $fields): PromiseInterface
    {
        $headline = is_string($fields['headline'] ?? null) ? trim($fields['headline']) : '';
        $body = is_string($fields['body'] ?? null) ? trim($fields['body']) : '';
        $colorRaw = is_string($fields['accent_color'] ?? null) ? trim($fields['accent_color']) : '';

        $accentColor = null;
        if ($colorRaw !== '') {
            $hex = ltrim($colorRaw, '#');
            if (preg_match('/^[0-9a-fA-F]{6}$/', $hex) !== 1) {
                return $ctx->respondWithMessage(
                    $this->renderer->renderNotice('Invalid Accent Color', 'Enter a 6-digit hex color like `#5865F2` or leave blank.', StudioWorkbenchRenderer::COLOR_DANGER),
                    true
                );
            }
            $accentColor = (int) hexdec($hex);
        }

        $updatedPayload = $draft->payload->withPrimaryEdit($headline !== '' ? $headline : null, $body, $accentColor);
        $updatedDraft = $this->drafts->save($draft->withPayload($updatedPayload, $this->clock->now()));

        return $ctx->respondWithMessage(
            $this->renderer->renderWorkbench($updatedDraft, $this->validator->validate($updatedPayload), 'Updated draft text and styling.'),
            true
        );
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return PromiseInterface<mixed>
     */
    private function applyAddBlockModal(InteractionContext $ctx, StudioDraft $draft, array $fields): PromiseInterface
    {
        $blockType = is_string($fields['block_type'] ?? null) ? trim($fields['block_type']) : 'text';
        $textOrLabel = is_string($fields['text_or_label'] ?? null) ? trim($fields['text_or_label']) : '';
        $url = is_string($fields['url'] ?? null) ? trim($fields['url']) : '';

        $updatedPayload = $draft->payload;

        if ($blockType === 'link_button') {
            if ($textOrLabel === '' || preg_match('#^https?://#i', $url) !== 1 || strlen($url) > 512) {
                return $ctx->respondWithMessage(
                    $this->renderer->renderNotice('Invalid Link Button', 'Provide a non-empty button label and an `http://` or `https://` URL (<= 512 chars).', StudioWorkbenchRenderer::COLOR_DANGER),
                    true
                );
            }
            $updatedPayload = $draft->payload->withAppendedLinkButton($textOrLabel, $url);
            $notice = "Added Link Button `{$textOrLabel}`.";
        } elseif ($blockType === 'separator') {
            if (! $draft->payload->isV2()) {
                return $ctx->respondWithMessage(
                    $this->renderer->renderNotice('Components V2 Required', 'Separators require **Components V2** mode. Click **Switch Mode** first.', StudioWorkbenchRenderer::COLOR_WARNING),
                    true
                );
            }
            $updatedPayload = $draft->payload->withAppendedV2Block(['type' => 14, 'divider' => true, 'spacing' => 1]);
            $notice = 'Added divider Separator.';
        } else {
            if ($textOrLabel === '') {
                return $ctx->respondWithMessage(
                    $this->renderer->renderNotice('Text Required', 'Enter Markdown text to append.', StudioWorkbenchRenderer::COLOR_DANGER),
                    true
                );
            }
            if ($draft->payload->isV2()) {
                $updatedPayload = $draft->payload->withAppendedV2Block(['type' => 10, 'content' => $textOrLabel]);
            } else {
                $existing = $draft->payload->content ?? '';
                $merged = trim($existing !== '' ? $existing."\n\n".$textOrLabel : $textOrLabel);
                $updatedPayload = new CanonicalPayload(
                    mode: CanonicalPayload::MODE_LEGACY,
                    content: $merged,
                    embeds: $draft->payload->embeds,
                    components: $draft->payload->components,
                    flags: $draft->payload->flags,
                    allowedMentions: $draft->payload->allowedMentions,
                );
            }
            $notice = 'Appended text block.';
        }

        $updatedDraft = $this->drafts->save($draft->withPayload($updatedPayload, $this->clock->now()));

        return $ctx->respondWithMessage(
            $this->renderer->renderWorkbench($updatedDraft, $this->validator->validate($updatedPayload), $notice),
            true
        );
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return PromiseInterface<mixed>
     */
    private function applyImportModal(InteractionContext $ctx, StudioDraft $draft, array $fields): PromiseInterface
    {
        $source = is_string($fields['source'] ?? null) ? trim($fields['source']) : '';
        if ($source === '') {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice('Import Empty', 'Paste raw Discord message JSON or a Web Studio `#state=` share URL.', StudioWorkbenchRenderer::COLOR_DANGER),
                true
            );
        }

        try {
            $rawData = str_starts_with($source, '{')
                ? $this->decodeJsonObject($source)
                : $this->codec->decode($source);
        } catch (Throwable $error) {
            return $ctx->respondWithMessage(
                $this->renderer->renderNotice('Import Failed', $error->getMessage(), StudioWorkbenchRenderer::COLOR_DANGER),
                true
            );
        }

        $rawValidation = $this->validator->validate($rawData);
        $payload = CanonicalPayload::fromArray($rawData);
        $updatedDraft = $this->drafts->save($draft->withPayload($payload, $this->clock->now()));
        $validation = $rawValidation->isValid() ? $this->validator->validate($payload) : $rawValidation;

        return $ctx->respondWithMessage(
            $this->renderer->renderWorkbench($updatedDraft, $validation, 'Replaced draft from imported JSON/URL.'),
            true
        );
    }

    /**
     * Resolve raw Discord message payload array from options (`url`, `payload`, `file`, or `draft_id` / latest draft).
     *
     * @param array<string, mixed> $options
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    private function resolvePayloadFromInput(InteractionContext $ctx, array $options, bool $allowDraftFallback): PromiseInterface
    {
        $url = is_string($options['url'] ?? null) ? trim($options['url']) : '';
        if ($url !== '') {
            try {
                return resolve($this->codec->decode($url));
            } catch (Throwable $error) {
                return reject($error);
            }
        }

        $payloadStr = is_string($options['payload'] ?? null) ? trim($options['payload']) : '';
        if ($payloadStr !== '') {
            try {
                return resolve($this->decodeJsonObject($payloadStr));
            } catch (Throwable $error) {
                return reject($error);
            }
        }

        $fileId = is_string($options['file'] ?? null) ? trim($options['file']) : '';
        if ($fileId !== '') {
            $attachmentUrl = $ctx->resolvedAttachmentUrl($fileId);
            if ($attachmentUrl === null) {
                return reject(new InvalidArgumentException('Could not resolve the uploaded attachment URL.'));
            }

            return $this->gateway->fetchAttachment($attachmentUrl)->then(
                fn (string $rawJson): array => $this->decodeJsonObject($rawJson)
            );
        }

        if ($allowDraftFallback) {
            $draftId = is_string($options['draft_id'] ?? null) ? trim($options['draft_id']) : '';
            $draft = $draftId !== ''
                ? $this->drafts->getForOwner($draftId, $ctx->userId())
                : $this->drafts->latestForOwner($ctx->userId());

            if ($draft === null) {
                return reject(new InvalidArgumentException('No active Studio draft found. Provide `url`, `payload`, `file`, or create one with `/studio new`.'));
            }

            return resolve($draft->payload->toArray());
        }

        return reject(new InvalidArgumentException('Provide one of `url` (Web Studio share link), `payload` (raw JSON), or `file` (.json attachment).'));
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(string $rawJson): array
    {
        if (strlen($rawJson) > ShareLinkCodec::MAX_DECOMPRESSED_BYTES) {
            throw new InvalidArgumentException('JSON payload exceeds maximum allowed size of 64 KiB.');
        }

        try {
            $decoded = json_decode($rawJson, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new InvalidArgumentException('Invalid JSON payload: '.$error->getMessage(), 0, $error);
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('Payload must be a JSON object.');
        }

        return $decoded;
    }
}
