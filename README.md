# chat-cms

Website content managed from an AI chat over MCP.

## Run the tests

```bash
./t
```

## Try it with Claude Code

```bash
cp app/config.example.php app/config.php
# edit app/config.php: base_url 'http://localhost:8080', add yourself to 'users' as publisher,
# and a 'dev_tokens' entry with a random token of 32+ characters
docker compose up -d web
docker compose run --rm dev php app/bin/cms init
claude mcp add --transport http website http://localhost:8080/mcp --header "Authorization: Bearer <token>"
```

Then ask Claude to describe the site.

Dev tokens (`CHATCMS_DEV_AUTH=1`) are for local use only; never enable them on a public server.
