---
name: commit-messages
description: Use when writing, amending or fixing a git commit message in this repository, or when a commit is rejected by the CaptainHook commit-msg hook with "Validation failed" or "ValidateConventionalCommit : failed".
---

# Commit messages (Conventional Commits)

Every new commit must pass `ramsey/conventional-commits` with the rules in `conventional-commits.json`. The `commit-msg` hook enforces it, but it only prints "Validation failed" — validate the message yourself first so you see the reason.

If `.git/hooks/commit-msg` does not exist, or does not call `scripts/captainhook` (an older hook always starts the dev
container), enable the check once per clone:
- with local PHP: `composer install && app/vendor/bin/captainhook install -f --only-enabled`;
- without it: `docker compose run --rm dev composer install && docker compose run --rm dev app/vendor/bin/captainhook install -f --only-enabled`.

The hook runs through `scripts/captainhook`: the local PHP when it can run it, otherwise the dev container, like `scripts/test`.

## Format

```
<type>(<optional-scope>)<optional !>: <description>

<optional body>

<optional footers, e.g. Co-Authored-By: ...>
```

| Part | Rule |
|---|---|
| type | lower case; one of `feat`, `fix`, `build`, `chore`, `ci`, `docs`, `perf`, `refactor`, `revert`, `style`, `test` |
| scope | optional, kebab-case, any word (e.g. `mcp`, `draft-service`) |
| `!` | marks a breaking change; add a `BREAKING CHANGE:` footer explaining it |
| description | imperative ("add", not "added"), **no punctuation at the end** |
| body / footers | free text; trailers like `Co-Authored-By:` are fine |

**`feat` and `fix` are always allowed.** `conventional-commits.json` lists only the *additional* types; the library adds `feat` and `fix` itself. Do not add them to the file or avoid them.

Choosing the type: new behaviour → `feat`; bug fix → `fix`; dependencies, Docker, tooling → `build`; tests only → `test`; docs/README/plans → `docs`; restructuring without behaviour change → `refactor`; speed → `perf`.

## Recipe

1. Write the message to a file, e.g. `.git/COMMIT_DRAFT`.
2. Validate it (exit code 0 = valid; on failure it prints the reason):
   ```bash
   docker compose run --rm -T dev sh -c 'app/vendor/bin/conventional-commits validate --config conventional-commits.json "$(cat .git/COMMIT_DRAFT)"'
   # or, with local PHP:
   app/vendor/bin/conventional-commits validate --config conventional-commits.json "$(cat .git/COMMIT_DRAFT)"
   ```
3. Commit with that file: `git commit -F .git/COMMIT_DRAFT`, then delete the draft.

If a commit was already rejected by the hook, run step 2 on the rejected text to get the reason, fix it, and commit again. Never bypass the hook with `--no-verify`.

## Common failures

| Validator says | Cause | Fix |
|---|---|---|
| `Could not find a valid Conventional Commits message` | no `type:` prefix | `fix(paths): ignore empty CHATCMS_DATA` |
| `... does not end with the expected end mark ''` | trailing `.` / `!` / `?` in the description | drop the punctuation |
| `'Fix' is not formatted in lower case` | capitalised type | `fix:` |
| `... is not formatted in kebab case` | scope like `Mcp` or `draft_service` | `mcp`, `draft-service` |
| `'update' is not one of the valid types ...` | made-up type (`update`, `feature`) | pick from the table above |

Commits made before the rules existed (older history) are not conventional; do not copy their style, and do not rewrite them.
