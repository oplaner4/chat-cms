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
# and a 'dev_tokens' entry with a random token of 32+ characters (letters, digits and - . _ ~ + /)
docker compose up -d web
docker compose run --rm dev php app/bin/cms init
claude mcp add --transport http website http://localhost:8080/mcp --header "Authorization: Bearer <token>"
```

Then ask Claude to describe the site.

The preview link that `preview` returns is not served yet: `/_preview/` needs sign-in, which lands in Plan 3.

Dev tokens (`CHATCMS_DEV_AUTH=1`) are for local use only; never enable them on a public server.

## Commit messages

Commits follow [Conventional Commits](https://www.conventionalcommits.org): `type(scope): description`, for example `feat(mcp): add rollback tool` or `fix: reject foreign hosts with 421`.
Allowed types: `feat`, `fix`, `build`, `chore`, `ci`, `docs`, `perf`, `refactor`, `revert`, `style`, `test`; lower case, no trailing punctuation. The rules live in `conventional-commits.json`.

Enable the local check once per clone (it runs inside the Docker dev container):

```bash
docker compose run --rm dev composer install
docker compose run --rm dev app/vendor/bin/captainhook install -f --only-enabled
```

The same check runs in CI on every push and pull request. Commits made before the rules were added are not checked.
