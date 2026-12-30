# chat-cms

A small website whose content is managed only from an AI chat. You connect an AI agent to your site over MCP and ask
it to write pages, add images, preview and publish. Any MCP client that supports remote servers with OAuth sign-in
works; it is developed with Claude and tested with Claude Code. There is no admin panel. Visitors get plain static
HTML files that the web server serves directly.

It runs on ordinary PHP hosting with FTP access only: no database, no shell, no cron and no Node. Content and history
are files in `data/`. Each publish renders a new release folder, and the site switches to it in one step, so a
rollback is just as quick. Only a site that lists things by date, such as coming events, may want a cron job: an hourly
call keeps those lists current ([Daily re-render](docs/operating.md#daily-re-render)).

## Where to start

Everyone starts with [Getting started](docs/getting-started.md): the requirements and the two ways to get a site.

- **Release zip:** to try it, or run it with the stock look. All content comes through the chat.
- **Fork:** for your own look and structure, see the [Fork path](docs/getting-started.md#fork-path), then
  [Customizing](docs/customizing.md).

Then [Configuration](docs/configuration.md), [Operating](docs/operating.md), [Images and files](docs/media.md) and
[Reference](docs/reference.md). The release zip contains the same guide in `docs/`.

- **I want to work on chat-cms:** [CONTRIBUTING.md](https://github.com/oplaner4/chat-cms/blob/main/CONTRIBUTING.md).
- **I found a security problem:** report it privately, see
  [SECURITY.md](https://github.com/oplaner4/chat-cms/blob/main/SECURITY.md).

## Requirements

PHP 8.3 or newer, Apache or LiteSpeed that reads `.htaccess` files, and an `https://` address for the site. The full
list, with the PHP extensions and `memory_limit`, is in [Getting started](docs/getting-started.md#requirements).

## License

MIT, see `LICENSE`.
