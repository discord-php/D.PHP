<?php

/*
 * This file is a part of the D.PHP project.
 *
 * Copyright (c) 2020-present David Cole <david.cole1340@gmail.com>
 *
 * This source file is subject to the GNU Affero General Public License v3.0 or later
 * that is bundled with this source code in the LICENSE.md file.
 */

use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Parts\Interactions\ApplicationCommand;
use Discord\Parts\Interactions\Interaction;
use Discord\Parts\Interactions\MessageComponent;
use Discord\Parts\Interactions\ModalSubmit;
use Discord\WebSockets\Event;
use Discord\WebSockets\Intents;
use Dotenv\Dotenv;
use DPHP\Bot\Adapters\DiscordChannelGateway;
use DPHP\Bot\Adapters\DiscordInteractionContext;
use DPHP\Bot\Adapters\SystemClock;
use DPHP\Bot\CommandCatalog;
use DPHP\Bot\StudioController;
use DPHP\Studio\DraftStore;
use DPHP\Studio\PayloadHydrator;
use DPHP\Studio\PayloadValidator;
use DPHP\Studio\PhpCodeGenerator;
use DPHP\Studio\ShareLinkCodec;
use DPHP\Studio\StudioWorkbenchRenderer;
use DPHP\Support\ApiReference;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;

require __DIR__.'/vendor/autoload.php';

$dotenv = Dotenv::createImmutable(__DIR__);
$dotenv->safeLoad();
$dotenv->required('DISCORD_TOKEN')->notEmpty();

$logLevel = strtoupper($_ENV['LOG_LEVEL'] ?? 'INFO');
if (! array_key_exists($logLevel, Logger::getLevels())) {
    throw new InvalidArgumentException('LOG_LEVEL must be one of: '.implode(', ', array_keys(Logger::getLevels())));
}

$logger = new Logger('D.PHP');
$logger->pushHandler(new StreamHandler(
    $_ENV['LOG_FILE'] ?? 'php://stdout',
    Logger::getLevels()[$logLevel]
));

$startedAt = time();
$maintainerIds = array_values(array_filter(array_map(
    'trim',
    explode(',', $_ENV['MAINTAINER_IDS'] ?? '')
)));
$reference = new ApiReference();
$studioBaseUrl = trim($_ENV['STUDIO_BASE_URL'] ?? ShareLinkCodec::DEFAULT_BASE_URL);

$discord = new Discord([
    'token' => $_ENV['DISCORD_TOKEN'],
    'logger' => $logger,
    // Application commands do not need member, presence, or message content intents.
    'intents' => Intents::GUILDS,
]);

$clock = new SystemClock();
$codec = new ShareLinkCodec($studioBaseUrl);
$codeGenerator = new PhpCodeGenerator();
$studioController = new StudioController(
    drafts: new DraftStore($clock),
    validator: new PayloadValidator(),
    hydrator: new PayloadHydrator(),
    codec: $codec,
    renderer: new StudioWorkbenchRenderer($codec, $codeGenerator),
    gateway: new DiscordChannelGateway($discord),
    clock: $clock,
);

$discord->on('init', function (Discord $discord) use ($logger, $maintainerIds, $reference, $startedAt, $studioController): void {
    $commands = CommandCatalog::toCommandBuilders($discord);
    $repository = $discord->application->commands;
    $commandGuildId = trim($_ENV['COMMAND_GUILD_ID'] ?? '');

    if ($commandGuildId !== '') {
        $guild = $discord->guilds->get('id', $commandGuildId);
        if ($guild) {
            $repository = $guild->commands;
            $logger->info('Registering D.PHP commands in the configured development guild.');
        } else {
            $logger->error('COMMAND_GUILD_ID is not in the cached guilds; command registration was skipped. Check the configured ID and bot membership.');
            $repository = null;
        }
    }

    // D.PHP owns this application's command set, so overwrite it with the current definitions.
    if ($repository !== null) {
        $repository->bulkOverwrite($commands)->then(
            function () use ($logger): void {
                $logger->info('D.PHP application commands registered.');
            },
            function (Throwable $error) use ($logger): void {
                $logger->error('Could not register D.PHP application commands: '.$error->getMessage());
            }
        );
    }

    $discord->listenCommand('help', function (ApplicationCommand $interaction): void {
        $content = implode("\n", [
            '**DiscordPHP help**',
            '[Guide](https://discord-php.github.io/DiscordPHP/guide/) · [API reference](https://discord-php.github.io/DiscordPHP/namespaces/discord.html) · [Message Studio](https://discordphp.org/studio.html)',
            '[Discord support server](https://discord.gg/dphp) · [GitHub issues](https://github.com/discord-php/DiscordPHP/issues)',
            'Use `/docs` to look up a class or method, `/studio` to build or preview Discord messages & Components V2, or `/support` for details to include when asking a question.',
        ]);

        $interaction->respondWithMessage(MessageBuilder::new()->setContent($content), true);
    });

    $discord->listenCommand('support', function (ApplicationCommand $interaction): void {
        $content = implode("\n", [
            '**Getting support for DiscordPHP**',
            'Ask in the [DiscordPHP support server](https://discord.gg/dphp). Include your PHP version, DiscordPHP version, the smallest code sample that reproduces the issue, and the complete relevant error or stack trace.',
            'For a confirmed library bug, search existing [GitHub issues](https://github.com/discord-php/DiscordPHP/issues) before opening one.',
            'Never post bot tokens, credentials, or other secrets. Use `/docs` for API lookups and `/status` to copy runtime versions.',
        ]);

        $interaction->respondWithMessage(MessageBuilder::new()->setContent($content), true);
    });

    $discord->listenCommand('docs', function (ApplicationCommand $interaction) use ($logger, $reference): void {
        $query = (string) ($interaction->data->options->get('name', 'query')?->value ?? '');

        $interaction->acknowledgeWithResponse(true)->then(function () use ($interaction, $logger, $query, $reference): void {
            try {
                $content = $reference->lookup($query);
            } catch (Throwable $error) {
                $logger->error('DiscordPHP API lookup failed: '.$error->getMessage());
                $content = 'The API lookup failed. You can search the [DiscordPHP API reference](https://discord-php.github.io/DiscordPHP/namespaces/discord.html) directly.';
            }

            $interaction->updateOriginalResponse(MessageBuilder::new()->setContent($content));
        }, function (Throwable $error) use ($logger): void {
            $logger->error('Could not acknowledge the /docs interaction: '.$error->getMessage());
        });
    });

    $discord->listenCommand('status', function (ApplicationCommand $interaction) use ($discord, $startedAt): void {
        $content = sprintf(
            "**D.PHP status**\nPHP `%s` · DiscordPHP `%s` · uptime `%s`",
            PHP_VERSION,
            Discord::VERSION,
            formatDuration(max(0, time() - $startedAt))
        );

        $interaction->respondWithMessage(MessageBuilder::new()->setContent($content), true);
    });

    $discord->listenCommand('diagnostics', function (ApplicationCommand $interaction) use ($discord, $maintainerIds, $startedAt): void {
        if (! in_array((string) $interaction->user->id, $maintainerIds, true)) {
            $interaction->respondWithMessage('This command is available to configured maintainers only.', true);

            return;
        }

        $content = sprintf(
            "**D.PHP maintainer diagnostics**\nBot `%s` · PHP `%s` · DiscordPHP `%s`\nGuilds `%d` · uptime `%s` · memory `%s` (peak `%s`)",
            $discord->id,
            PHP_VERSION,
            Discord::VERSION,
            $discord->guilds->count(),
            formatDuration(max(0, time() - $startedAt)),
            formatBytes(memory_get_usage(true)),
            formatBytes(memory_get_peak_usage(true))
        );

        $interaction->respondWithMessage(MessageBuilder::new()->setContent($content), true);
    });

    $discord->listenCommand('studio', function (ApplicationCommand $interaction) use ($discord, $logger, $studioController): void {
        $subOption = $interaction->data->options->first();
        $subcommand = $subOption !== null ? (string) $subOption->name : 'new';
        $options = [];
        if ($subOption !== null && $subOption->options !== null) {
            foreach ($subOption->options as $opt) {
                $options[(string) $opt->name] = $opt->value;
            }
        }

        $ctx = new DiscordInteractionContext($discord, $interaction);
        $studioController->handleStudioCommand($ctx, $subcommand, $options)->then(
            null,
            static function (Throwable $error) use ($logger): void {
                $logger->error('Unhandled /studio command error: '.$error->getMessage());
            }
        );
    });

    $discord->listenCommand(CommandCatalog::CONTEXT_EXPORT_TO_STUDIO, function (ApplicationCommand $interaction) use ($discord, $logger, $studioController): void {
        $ctx = new DiscordInteractionContext($discord, $interaction);
        $studioController->handleExportMessageContext($ctx)->then(
            null,
            static function (Throwable $error) use ($logger): void {
                $logger->error('Unhandled Export to Studio error: '.$error->getMessage());
            }
        );
    });

    // Stateless custom_id router for Studio buttons and modals (no per-render listener leaks).
    $discord->on(Event::INTERACTION_CREATE, function (Interaction $interaction) use ($discord, $logger, $studioController): void {
        if ($interaction instanceof MessageComponent) {
            $customId = (string) ($interaction->data->custom_id ?? '');
            if (! str_starts_with($customId, 'studio:')) {
                return;
            }

            $ctx = new DiscordInteractionContext($discord, $interaction);
            $studioController->handleComponentInteraction($ctx, $customId)->then(
                null,
                static function (Throwable $error) use ($logger): void {
                    $logger->error('Unhandled Studio component error: '.$error->getMessage());
                }
            );

            return;
        }

        if ($interaction instanceof ModalSubmit) {
            $customId = (string) ($interaction->data->custom_id ?? '');
            if (! str_starts_with($customId, 'studio:')) {
                return;
            }

            $ctx = new DiscordInteractionContext($discord, $interaction);
            $fields = DiscordInteractionContext::extractModalFields($interaction);
            $studioController->handleModalSubmit($ctx, $customId, $fields)->then(
                null,
                static function (Throwable $error) use ($logger): void {
                    $logger->error('Unhandled Studio modal error: '.$error->getMessage());
                }
            );
        }
    });
});

/**
 * Formats a byte count for the maintainer diagnostics response.
 */
function formatBytes(int $bytes): string
{
    $units = ['B', 'KiB', 'MiB', 'GiB'];
    $size = (float) $bytes;
    $unit = 0;

    while ($size >= 1024 && $unit < count($units) - 1) {
        $size /= 1024;
        ++$unit;
    }

    return sprintf('%.1f %s', $size, $units[$unit]);
}

/**
 * Formats a duration without wrapping after a month.
 */
function formatDuration(int $seconds): string
{
    $days = intdiv($seconds, 86400);
    $hours = intdiv($seconds % 86400, 3600);
    $minutes = intdiv($seconds % 3600, 60);
    $remainingSeconds = $seconds % 60;

    return sprintf('%dd %02dh %02dm %02ds', $days, $hours, $minutes, $remainingSeconds);
}

$discord->run();
