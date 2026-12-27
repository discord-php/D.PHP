# D.PHP

D.PHP is DiscordPHP's support and maintainer bot. It uses Discord application commands, so it does not need message content, member, or presence intents and does not scan guild members.

## Invite D.PHP

Install the bot from [DiscordPHP.org](https://discordphp.org/libraries.html#tools). It requests the `bot` and `applications.commands` OAuth scopes with no additional guild permissions. The bot's responses are private to the person who invoked the command.

## Self-host

Requirements are the PHP and extension versions supported by [DiscordPHP](https://github.com/discord-php/DiscordPHP#requirements) and Composer.

1. Install dependencies with `composer install`.
2. Copy `.env.example` to `.env` and set `DISCORD_TOKEN` to the bot token from the Discord Developer Portal.
3. Optionally set `MAINTAINER_IDS` to comma-separated Discord user IDs allowed to use `/diagnostics`.
4. Optionally set `COMMAND_GUILD_ID` to register commands in one development guild. Without it, D.PHP registers global commands.
5. Start the bot with `php run.php`.

`LOG_FILE` defaults to `php://stdout`, suitable for a service manager or container. Set it to a writable file path to log to disk. `LOG_LEVEL` accepts Monolog levels such as `DEBUG`, `INFO`, `WARNING`, and `ERROR`.

On startup, D.PHP replaces the registered commands in its selected scope with its own `/help`, `/support`, `/docs`, `/status`, `/diagnostics`, `/studio`, and `Export to Studio` message context menu commands. Use a dedicated Discord application for D.PHP. Global command changes can take time to appear; a development guild makes changes available sooner.

Set `STUDIO_BASE_URL` (default `https://discordphp.org/studio.html`) to customize the companion Web Studio link target.

## Commands

- `/help` links to the guide, API reference, Message Studio, support server, and issue tracker.
- `/support` explains what information maintainers need to investigate an issue.
- `/docs query` looks up DiscordPHP classes and methods, such as `Discord\Discord::listenCommand`.
- `/status` reports the PHP version, DiscordPHP version, and process uptime.
- `/diagnostics` reports runtime and cache details to configured maintainers only.
- `/studio new [mode] [template]` opens an ephemeral Components V2 Message Studio workbench for building Legacy or Components V2 drafts.
- `/studio import [url] [payload] [file]` imports a Web Studio `#state=` share link, raw Discord message JSON, or `.json` attachment into a draft.
- `/studio preview [url] [payload] [file]` renders a private live preview directly inside Discord.
- `/studio export message:<id_or_link> [channel]` exports an existing Discord message to a Web Studio deep link, canonical `.json`, and ready-to-copy DiscordPHP PHP code.
- `/studio send [channel] [draft_id] [url] [payload] [file]` posts a validated draft/payload to a channel (permission-checked, `allowed_mentions` safeguarded).
- `/studio edit message:<id_or_link> [draft_id] [url] [payload] [file]` edits a bot-authored message (rejects irreversible `IS_COMPONENTS_V2` flag mismatches).
- **`Export to Studio`** (Message Context Menu) right-click any message -> Apps -> `Export to Studio` to export it without needing `MESSAGE_CONTENT` intent.

## Testing

Run the offline PHPUnit test suite (no bot token required):

```bash
php vendor/phpunit/phpunit/phpunit -c phpunit.xml.dist
```

Export desired application command schemas offline:

```bash
php bin/dump-commands.php
```

The separate [documentation MCP Worker](workers/docs-mcp/README.md) serves a pinned,
read-only API reference targeting Cloudflare Workers Free without running the Discord bot;
deployment and Free-tier CPU readiness remain unverified.

## License

The contents of this repository are licensed under the GNU Affero General Public License Version 3.0 or later.
