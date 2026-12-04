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

Dev tokens (`CHATCMS_DEV_AUTH=1`) are for local use only; never enable them on a public server.

## Sign-in

People sign in with an outside account; `users` in `app/config.php` is the allow-list (provider, account id, role).
The same sign-in serves the chat connector (OAuth) and the draft preview at `{base_url}/_preview/`
(`/signin` to sign in, sign out from the same page).

### Sign in with GitHub

1. GitHub → Settings → Developer settings → OAuth Apps → New OAuth App.
   Homepage URL: `{base_url}`; Authorization callback URL: `{base_url}/oauth/callback`.
2. Generate a client secret and put both values in `app/config.php`:
   ```php
   'signin' => ['provider' => 'github', 'client_id' => 'Ov23li…', 'client_secret' => '…'],
   ```
3. Add yourself to `users` with your **numeric** GitHub id (not the login name), from
   `https://api.github.com/users/<login>` (field `id`):
   ```php
   'users' => [['provider' => 'github', 'id' => 1234567, 'name' => 'alice', 'role' => 'publisher']],
   ```

### Any OpenID Connect provider

Register a web application with the provider, redirect URI `{base_url}/oauth/callback`, then:

```php
'signin' => [
    'provider' => 'oidc',
    'discovery_url' => 'https://idp.example.com/.well-known/openid-configuration',
    'client_id' => '…',
    'client_secret' => '…',
],
'users' => [['provider' => 'oidc', 'id' => '<the sub claim>', 'name' => 'alice', 'role' => 'publisher']],
```

Sign-ins with an unverified e-mail are refused unless `'require_verified_email' => false`.

### Local testing without an outside account

With `'signin' => ['provider' => 'dev']` and the environment variable `CHATCMS_DEV_AUTH=1` (set for the
`web` service in `compose.yaml`), the login page is a local list of the people in `users`: pick one.
Never use the dev provider on a public server; without `CHATCMS_DEV_AUTH=1` it refuses to work.

### Connect claude.ai

In claude.ai → Settings → Connectors → Add custom connector, enter the URL `{base_url}/mcp`.
Claude registers itself, you approve it on this site's consent page and sign in; your role comes from `users`.
Removing someone from `users` cuts off their chat access and their preview at once.

## Commit messages

Commits follow [Conventional Commits](https://www.conventionalcommits.org): `type(scope): description`, for example `feat(mcp): add rollback tool` or `fix: reject foreign hosts with 421`.
Allowed types: `feat`, `fix`, `build`, `chore`, `ci`, `docs`, `perf`, `refactor`, `revert`, `style`, `test`; lower case, no trailing punctuation. The rules live in `conventional-commits.json`.

Enable the local check once per clone (it runs inside the Docker dev container):

```bash
docker compose run --rm dev composer install
docker compose run --rm dev app/vendor/bin/captainhook install -f --only-enabled
```

Commits made before the rules were added are not checked.
