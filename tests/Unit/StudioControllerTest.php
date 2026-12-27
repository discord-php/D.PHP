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

namespace DPHP\Tests\Unit;

use Discord\Parts\Channel\Message\Message;
use DPHP\Bot\StudioController;
use DPHP\Studio\CanonicalPayload;
use DPHP\Studio\CustomId;
use DPHP\Studio\DraftStore;
use DPHP\Studio\PayloadHydrator;
use DPHP\Studio\PayloadValidator;
use DPHP\Studio\PhpCodeGenerator;
use DPHP\Studio\ShareLinkCodec;
use DPHP\Studio\StudioWorkbenchRenderer;
use DPHP\Tests\Fakes\FakeChannelGateway;
use DPHP\Tests\Fakes\FakeClock;
use DPHP\Tests\Fakes\FakeInteractionContext;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class StudioControllerTest extends TestCase
{
    private FakeClock $clock;
    private DraftStore $drafts;
    private ShareLinkCodec $codec;
    private FakeChannelGateway $gateway;
    private StudioController $controller;

    protected function setUp(): void
    {
        $this->clock = new FakeClock(1_700_000_000);
        $this->drafts = new DraftStore($this->clock, ttlSeconds: 600);
        $this->codec = new ShareLinkCodec('https://discordphp.org/studio.html');
        $this->gateway = new FakeChannelGateway('157746770539970560');
        $this->controller = new StudioController(
            drafts: $this->drafts,
            validator: new PayloadValidator(),
            hydrator: new PayloadHydrator(),
            codec: $this->codec,
            renderer: new StudioWorkbenchRenderer($this->codec, new PhpCodeGenerator()),
            gateway: $this->gateway,
            clock: $this->clock,
        );
    }

    public function testStudioNewOpensValidV2WorkbenchAndWebLink(): void
    {
        $ctx = new FakeInteractionContext();
        $this->controller->handleStudioCommand($ctx, 'new', ['mode' => 'v2', 'template' => 'status-card']);

        self::assertCount(1, $ctx->responses);
        self::assertTrue($ctx->responses[0]['ephemeral']);

        $payload = $ctx->responses[0]['payload'];
        self::assertSame(Message::FLAG_IS_COMPONENTS_V2, $payload['flags']);
        self::assertSame(['parse' => []], $payload['allowed_mentions']);

        $section = $payload['components'][0]['components'][0];
        self::assertSame(9, $section['type']);
        self::assertStringStartsWith('https://discordphp.org/studio.html#state=', $section['accessory']['url']);
        self::assertLessThanOrEqual(512, strlen($section['accessory']['url']));
    }

    public function testStudioImportFromShareLinkRawJsonAndAttachment(): void
    {
        $sourcePayload = CanonicalPayload::template('announcement', CanonicalPayload::MODE_V2);
        $shareUrl = $this->codec->encodeUrl($sourcePayload);

        // 1. From share URL
        $ctx1 = new FakeInteractionContext();
        $this->controller->handleStudioCommand($ctx1, 'import', ['url' => $shareUrl]);
        self::assertCount(1, $ctx1->responses);
        $draft = $this->drafts->latestForOwner($ctx1->userId());
        self::assertNotNull($draft);
        self::assertSame($sourcePayload->toArray(), $draft->payload->toArray());

        // 2. From uploaded .json attachment
        $ctx2 = new FakeInteractionContext();
        $ctx2->attachments['att_1'] = 'https://cdn.discordapp.com/attachments/1/2/msg.json';
        $this->gateway->attachments['https://cdn.discordapp.com/attachments/1/2/msg.json'] = $sourcePayload->toJson(false);
        $this->controller->handleStudioCommand($ctx2, 'import', ['file' => 'att_1']);
        self::assertCount(1, $ctx2->responses);
        self::assertStringContainsString('Imported payload cleanly', json_encode($ctx2->responses[0]['payload'], JSON_THROW_ON_ERROR));

        // 3. Invalid JSON failure path
        $ctx3 = new FakeInteractionContext();
        $this->controller->handleStudioCommand($ctx3, 'import', ['payload' => '{not valid json']);
        self::assertCount(1, $ctx3->responses);
        self::assertStringContainsString('Import Failed', json_encode($ctx3->responses[0]['payload'], JSON_THROW_ON_ERROR));
    }

    public function testStudioPreviewRendersActualMessagePayload(): void
    {
        $source = CanonicalPayload::template('gallery', CanonicalPayload::MODE_V2);
        $ctx = new FakeInteractionContext();

        $this->controller->handleStudioCommand($ctx, 'preview', ['url' => $this->codec->encodeUrl($source)]);

        self::assertCount(1, $ctx->responses);
        self::assertTrue($ctx->responses[0]['ephemeral']);
        self::assertSame(Message::FLAG_IS_COMPONENTS_V2, $ctx->responses[0]['payload']['flags']);
        self::assertSame(12, $ctx->responses[0]['payload']['components'][0]['components'][1]['type']);
    }

    public function testExportContextMenuProducesAttachmentsAndEditableDraft(): void
    {
        $ctx = new FakeInteractionContext();
        $ctx->targetMessage = [
            'id' => '555555555555555555',
            'channel_id' => '200000000000000001',
            'content' => 'Legacy hello!',
            'embeds' => [[
                'title' => 'Docs',
                'description' => 'Read the guide',
                'color' => 0x5865F2,
            ]],
            'flags' => 0,
        ];

        $this->controller->handleExportMessageContext($ctx);

        self::assertCount(1, $ctx->responses);
        $builder = $ctx->responses[0]['builder'];
        self::assertSame(2, $builder->numFiles());
        $json = json_encode($ctx->responses[0]['payload'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        self::assertStringContainsString('attachment://studio-payload.json', $json);
        self::assertStringContainsString('attachment://studio-discordphp.php', $json);
        self::assertNotNull($this->drafts->latestForOwner($ctx->userId()));
    }

    public function testComponentButtonsModalsOwnershipAndTtlExpiry(): void
    {
        $ownerCtx = new FakeInteractionContext(userId: '111');
        $this->controller->handleStudioCommand($ownerCtx, 'new', ['mode' => 'v2', 'template' => 'blank']);
        $draft = $this->drafts->latestForOwner('111');
        self::assertNotNull($draft);

        // Unauthorized other user clicking owner's button -> rejected
        $intruderCtx = new FakeInteractionContext(userId: '222');
        $this->controller->handleComponentInteraction($intruderCtx, CustomId::encode(CustomId::ACTION_TOGGLE_MODE, $draft->id));
        self::assertCount(1, $intruderCtx->responses);
        self::assertCount(0, $intruderCtx->updates);
        self::assertStringContainsString('Draft Unavailable', json_encode($intruderCtx->responses[0]['payload'], JSON_THROW_ON_ERROR));

        // Owner opens Edit Text modal (must use Label 18, never ActionRow)
        $this->controller->handleComponentInteraction($ownerCtx, CustomId::encode(CustomId::ACTION_EDIT_TEXT, $draft->id));
        self::assertCount(1, $ownerCtx->modals);
        $modalPayload = $ownerCtx->modals[0]['payload'];
        self::assertSame(18, $modalPayload['data']['components'][0]['type']);

        // Owner submits Edit Text modal
        $this->controller->handleModalSubmit($ownerCtx, CustomId::encode(CustomId::MODAL_EDIT_TEXT, $draft->id), [
            'headline' => 'Release 10.79',
            'body' => 'Full Components V2 support.',
            'accent_color' => '#2ECC71',
        ]);
        $updated = $this->drafts->get($draft->id);
        self::assertNotNull($updated);
        self::assertSame(0x2ECC71, $updated->payload->components[0]['accent_color']);

        // Owner opens Add Block modal (uses RadioGroup 21 inside Label 18) and submits a link button
        $this->controller->handleComponentInteraction($ownerCtx, CustomId::encode(CustomId::ACTION_ADD_BLOCK, $draft->id));
        self::assertCount(2, $ownerCtx->modals);
        self::assertSame(21, $ownerCtx->modals[1]['payload']['data']['components'][0]['component']['type']);

        $this->controller->handleModalSubmit($ownerCtx, CustomId::encode(CustomId::MODAL_ADD_BLOCK, $draft->id), [
            'block_type' => 'link_button',
            'text_or_label' => 'DiscordPHP.org',
            'url' => 'https://discordphp.org',
        ]);
        $withBtn = $this->drafts->get($draft->id);
        self::assertNotNull($withBtn);
        self::assertStringContainsString('https://discordphp.org', $withBtn->payload->toJson(false));

        // Owner switches V2 -> Legacy
        $this->controller->handleComponentInteraction($ownerCtx, CustomId::encode(CustomId::ACTION_TOGGLE_MODE, $draft->id));
        self::assertCount(1, $ownerCtx->updates);
        self::assertFalse($this->drafts->get($draft->id)?->payload->isV2());

        // TTL expiry makes draft unavailable
        $this->clock->advance(601);
        $expiredCtx = new FakeInteractionContext(userId: '111');
        $this->controller->handleComponentInteraction($expiredCtx, CustomId::encode(CustomId::ACTION_PREVIEW, $draft->id));
        self::assertStringContainsString('Draft Unavailable', json_encode($expiredCtx->responses[0]['payload'], JSON_THROW_ON_ERROR));
    }

    public function testStudioSendChecksPermissionsAndHandlesGatewayRejection(): void
    {
        $source = CanonicalPayload::template('status-card', CanonicalPayload::MODE_V2);

        // Permission denied
        $deniedCtx = new FakeInteractionContext(canSend: false);
        $this->controller->handleStudioCommand($deniedCtx, 'send', ['url' => $this->codec->encodeUrl($source)]);
        self::assertCount(0, $this->gateway->sent);
        self::assertStringContainsString('Permission Denied', json_encode($deniedCtx->responses[0]['payload'], JSON_THROW_ON_ERROR));

        // Gateway rejection handled cleanly
        $failCtx = new FakeInteractionContext(canSend: true);
        $this->gateway->failNextSend = new RuntimeException('Missing Access (50001)');
        $this->controller->handleStudioCommand($failCtx, 'send', ['url' => $this->codec->encodeUrl($source)]);
        self::assertStringContainsString('Missing Access', json_encode($failCtx->responses[0]['payload'], JSON_THROW_ON_ERROR));

        // Authorized send succeeds with safe allowed_mentions
        $okCtx = new FakeInteractionContext(canSend: true);
        $this->controller->handleStudioCommand($okCtx, 'send', ['url' => $this->codec->encodeUrl($source), 'channel' => '200000000000000009']);
        self::assertCount(1, $this->gateway->sent);
        self::assertSame('200000000000000009', $this->gateway->sent[0]['channel_id']);
        self::assertSame(['parse' => []], $this->gateway->sent[0]['payload']['allowed_mentions']);
    }

    public function testStudioEditEnforcesPermissionsOwnershipAndIrreversibleV2Flag(): void
    {
        $channelId = '200000000000000001';
        $v2MsgId = '700000000000000001';
        $legacyMsgId = '700000000000000002';
        $otherUserMsgId = '700000000000000003';

        $this->gateway->seedMessage($channelId, $v2MsgId, [
            'id' => $v2MsgId,
            'channel_id' => $channelId,
            'author' => ['id' => '157746770539970560'],
            'flags' => Message::FLAG_IS_COMPONENTS_V2,
            'components' => [['type' => 10, 'content' => 'Old V2']],
        ]);
        $this->gateway->seedMessage($channelId, $legacyMsgId, [
            'id' => $legacyMsgId,
            'channel_id' => $channelId,
            'author' => ['id' => '157746770539970560'],
            'flags' => 0,
            'content' => 'Old Legacy',
        ]);
        $this->gateway->seedMessage($channelId, $otherUserMsgId, [
            'id' => $otherUserMsgId,
            'channel_id' => $channelId,
            'author' => ['id' => '999999999999999999'],
            'flags' => 0,
            'content' => 'Someone else',
        ]);

        $v2Url = $this->codec->encodeUrl(CanonicalPayload::template('status-card', CanonicalPayload::MODE_V2));
        $legacyUrl = $this->codec->encodeUrl(CanonicalPayload::template('announcement', CanonicalPayload::MODE_LEGACY));

        // 1. Permission denied
        $noPermCtx = new FakeInteractionContext(canEdit: false);
        $this->controller->handleStudioCommand($noPermCtx, 'edit', ['message' => $v2MsgId, 'url' => $v2Url]);
        self::assertCount(0, $this->gateway->edited);
        self::assertStringContainsString('Permission Denied', json_encode($noPermCtx->responses[0]['payload'], JSON_THROW_ON_ERROR));

        // 2. Non-bot message rejected
        $notBotCtx = new FakeInteractionContext(canEdit: true);
        $this->controller->handleStudioCommand($notBotCtx, 'edit', ['message' => $otherUserMsgId, 'url' => $legacyUrl]);
        self::assertCount(0, $this->gateway->edited);
        self::assertStringContainsString('authored itself', json_encode($notBotCtx->responses[0]['payload'], JSON_THROW_ON_ERROR));

        // 3. Irreversible V2 -> Legacy flag mismatch rejected cleanly
        $mismatchCtx = new FakeInteractionContext(canEdit: true);
        $this->controller->handleStudioCommand($mismatchCtx, 'edit', ['message' => $v2MsgId, 'url' => $legacyUrl]);
        self::assertCount(0, $this->gateway->edited);
        self::assertStringContainsString('Irreversible Components V2 Flag Mismatch', json_encode($mismatchCtx->responses[0]['payload'], JSON_THROW_ON_ERROR));

        // 4. Matching V2 -> V2 via full Discord message link succeeds
        $okCtx = new FakeInteractionContext(canEdit: true);
        $jumpLink = "https://discord.com/channels/300000000000000001/{$channelId}/{$v2MsgId}";
        $this->controller->handleStudioCommand($okCtx, 'edit', ['message' => $jumpLink, 'url' => $v2Url]);
        self::assertCount(1, $this->gateway->edited);
        self::assertSame($v2MsgId, $this->gateway->edited[0]['message_id']);
    }

    public function testStudioExportByMessageLinkAndFailurePath(): void
    {
        $channelId = '200000000000000005';
        $messageId = '800000000000000005';
        $this->gateway->seedMessage($channelId, $messageId, [
            'id' => $messageId,
            'channel_id' => $channelId,
            'flags' => Message::FLAG_IS_COMPONENTS_V2,
            'components' => [
                ['type' => 17, 'accent_color' => 0x5865F2, 'components' => [['type' => 10, 'content' => 'Exported V2']]],
            ],
        ]);

        $ctx = new FakeInteractionContext();
        $this->controller->handleStudioCommand($ctx, 'export', [
            'message' => "https://ptb.discord.com/channels/300000000000000001/{$channelId}/{$messageId}",
        ]);
        self::assertCount(1, $ctx->responses);
        self::assertSame(2, $ctx->responses[0]['builder']->numFiles());

        // Missing message failure path
        $missingCtx = new FakeInteractionContext();
        $this->controller->handleStudioCommand($missingCtx, 'export', ['message' => '800000000000000999']);
        self::assertStringContainsString('Export Failed', json_encode($missingCtx->responses[0]['payload'], JSON_THROW_ON_ERROR));
    }
}
