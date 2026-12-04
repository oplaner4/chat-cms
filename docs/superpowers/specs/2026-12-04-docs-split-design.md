# Split the README into a webmaster guide and contributor docs: design

**Status:** approved 2026-12-04.

## Intent

The README (about 400 lines) mixes two audiences:
- **webmasters** who use the template to run a site;
- **developers of chat-cms itself**.

Each audience should find only what it needs. Webmasters come on two paths, and both are supported:
- **Zip:** download the release, edit files, upload by FTP. No Git, no Docker.
- **Fork:** customize in Git, build with Docker, make their own zips.

## Decisions (approach A)

| File | Audience | Contents |
|---|---|---|
| `README.md` | Everyone | What it is, who it is for, requirements in short. Two entry points: "I want a website" goes to the guide, "I want to work on chat-cms" goes to `CONTRIBUTING.md`. License. |
| `docs/getting-started.md` | Webmasters | Both paths side by side. Zip: get the zip, upload, configure, install, connect. Fork: fork or clone, customize, build your own zip with `scripts/release`, deploy the same way. |
| `docs/configuration.md` | Webmasters | `config.php` (where it is edited, every key), sign-in (GitHub, OIDC, dev), connecting an AI client. |
| `docs/customizing.md` | Webmasters | Content model and templates, styling with Tailwind and `scripts/css`, images and files (limits), local preview in Docker, building your own release zip. |
| `docs/operating.md` | Webmasters | Health check, backup, restore, clean-up, removing a user, upgrading, releases folder. |
| `docs/reference.md` | Webmasters | Security notes, known limitations, the `php app/bin/cms` commands. |
| `CONTRIBUTING.md` | chat-cms developers | Dev setup; scripts and when to run which test suite; lint; commit convention (points to the `commit-messages` skill, no rules copied); releasing with `v*` tags through the workflow; the internal specs and plans in `docs/superpowers/`. |

**Upgrading is written per path:**
- **Zip:** upload the new `app/` and `public_html/` files, but first keep a copy of `app/config.php`, `app/schema.php`, `app/templates/` and `app/styles/` if you customized them, and put them back afterwards. Then `rerender`.
- **Fork:** merge upstream, rebuild the zip or upload the changed files, then `rerender`.

Existing text moves as it is. Only these are new:
- cross-links between pages;
- the fork path;
- the per-path upgrade text;
- the README routing.

**The release zip** ships `README.md`, `LICENSE` and the top-level `docs/*.md` files, so the webmaster guide is available offline. It never ships `docs/superpowers/` or `CONTRIBUTING.md`. `tools/ReleaseBundle.php` and its test change accordingly.

**Standing rules:**
- No commit-message rules in the README or the docs; the skill covers them.
- The docs stay client-neutral: Claude is the example, not a requirement.

## Non-goals

- Moving the customizable files out of `app/`, so that zip upgrades cannot overwrite them. This is a separate, later decision.
- Rewriting content beyond what the split needs.
