# Tailwind CSS as the default styling: design

**Status:** approved 2026-12-04. It amends the main spec (`2026-12-03-chat-managed-website-design.md`). Where the two disagree on styling, this document wins.

## Intent

The template's site templates switch from hand-written CSS to **Tailwind CSS v4**. Forkers are technical people, and they restyle their site by putting Tailwind classes in their Twig templates. Nothing changes for the agent, the MCP tools or the hosting:

- the live site stays static HTML on plain PHP hosting with FTP only;
- no Node, no build on the server;
- editing CSS, layout or templates from the chat stays a non-goal.

The project's `tailwind-design-system` skill (Tailwind v4, CSS-first) is the style guide for this work. Where it assumes React or JavaScript it is adapted below.

## Goals

- Tailwind v4 is the default way to style templates, with design tokens in `@theme`.
- Today's look carries over in outline: the colour tokens (OKLCH), dark mode through `prefers-color-scheme`, the 70ch content width, the overall structure, the preview bar, the skip link and focus styles. It does not have to match the old CSS one-to-one (the user's decision of 2026-12-04, "don't overcomplicate it"). Markdown uses the typography plugin's defaults (`prose dark:prose-invert max-w-none`) with its colours mapped to the tokens; prose metrics are not tuned.
- Markdown text (text blocks, column bodies, footer) is styled through the official typography plugin (`prose`).
- A stylesheet that no longer matches the templates is caught before it ships.

## Non-goals

- Changing the look or adding components the templates don't have today.
- Styling the PHP-rendered app pages (setup, sign-in, consent, errors). They keep their own small inline styles and CSP.
- A theme switcher. The site has no JavaScript, and its CSP forbids scripts.

## Anti-goals

- **Any Node dependency, or any build step on the host.** That would be a failure even if it works.
- **The Tailwind Play CDN, or any other script on the live site.**
- **A stale stylesheet that silently drops classes.**

## Constraints

- PHP 8.3 and all project commands run through `docker compose run dev`, like everything else in the project.
- No content in Git. The built CSS is code, the same as templates, so it is committed.
- The live CSP stays unchanged. `style-src 'self' 'unsafe-inline'` already allows an inline stylesheet.

## Approaches

| # | Approach | Trade-off | Verdict |
|---|---|---|---|
| A | Standalone Tailwind executable, pinned version, built at development time; output committed and **inlined** into each page | Needs no new route, `.htaccess` or CSP change. Rollback keeps the CSS of each release. Costs roughly 4–6 KB gzipped per page. | **Chosen** |
| B | Same build, served as a separate cached file per release | Smaller pages, but needs a new route provider, `.htaccess` rules and a release-scoped URL. | Possible later if size matters |
| C | Play CDN (`@tailwindcss/browser`) | Tailwind says it is for development only, and it needs a third-party script, which the CSP blocks and the anti-goals forbid. | Rejected |
| D | Tailwind through npm | Needs Node. | Rejected |

**Where the build runs:**
- The `dev` image is the default, for consistency with the rest of the project.
- A host executable is accepted only if its version equals the pinned one.

## Decisions

1. **Pinned version.**
   - One Tailwind v4 version number lives in one place, read by both the `dev` image and `./css`.
   - The `dev` image downloads the linux executable for that version and verifies it against a pinned SHA-256.
2. **Source and output.**
   - Source: `app/styles/site.css`, containing `@import "tailwindcss"`, `@plugin "@tailwindcss/typography"`, `@source` pointing at `app/templates`, and the `@theme` tokens.
   - Output: minified `app/templates/site.css`, committed.
   - `layout.html.twig` inlines it with `<style>{{ inline_css('site.css') }}</style>` (a Twig function that also refuses content containing `</style`). `CodeHash` already fingerprints `app/templates/**`, so a rebuilt stylesheet makes the site re-render.
3. **The `./css` script.**
   - `./css` builds the stylesheet once; `./css --watch` rebuilds while templates are being edited.
   - It uses Docker when it's available. Otherwise it uses a `tailwindcss` executable on the host, or one named by `TAILWINDCSS`, but only if `--help` reports the pinned version. Otherwise it fails with a message naming the version to install.
4. **Tokens, following the skill.**
   - Semantic colour tokens in `@theme`: `background`, `foreground`, `muted-foreground`, `muted` (today's `--soft`), `border`, `primary` and `primary-foreground` (today's accent), and `warning` and `warning-foreground` (the preview bar).
   - Values are today's colours converted to OKLCH, as the skill recommends. A visual check confirms the colours look right, not that every pixel matches the old CSS (user's decision of 2026-12-04).
   - Templates use only semantic tokens, never palette colours like `bg-blue-500`.
   - There are no arbitrary values; anything missing is added to `@theme`. For example, the 70ch content width becomes a container token.
5. **Dark mode.**
   - This deviates from the skill, which uses a `.dark` class switched by JavaScript.
   - Here the dark token values are overridden under `@media (prefers-color-scheme: dark)`, as today.
   - `dark:` stays Tailwind's default media variant, and `prose` gets `dark:prose-invert`.
   - Reason: the live site has no JavaScript and its CSP forbids scripts.
6. **Repeated pieces.**
   - The skill's CVA components are React. Here, a repeated element such as the button becomes a Twig partial under `app/templates/components/`, holding the base classes in one place.
   - Element styles that Markdown output and the layout rely on go in `@layer base`.
7. **Stale-stylesheet check.**
   - `./css` writes `/*! chat-cms-styles <fingerprint> */` as the first line of the output.
   - The fingerprint is a SHA-256 over `app/styles/**`, `app/templates/**` except `site.css`, and the pinned version.
   - It is computed by one documented algorithm (sorted relative paths with each file's SHA-256), implemented in PHP and in the `./css` shell script, with a test proving both give the same result.
   - A test in `./t`, `cms check` (a failing local check) and `./release` all fail when the fingerprint doesn't match. Each failure names `./css` as the fix.
8. **Templates rewritten with Tailwind classes:** `layout.html.twig`, the five block templates and `404.html.twig`. The old class names and the old `<style>` block go away. Existing render tests that assert on markup are updated to match.
9. **The skill ships with the template.** `.agents/skills/tailwind-design-system`, its `.claude/skills` link and `skills-lock.json` are committed, so a forker's agent uses the same style guide, the same way `commit-messages` ships. `./release` already leaves out dotfiles and this tooling.
10. **Docs.**
    - The README gets a "Styling" section: edit templates, run `./css`, commit both.
    - The main spec gets an amendment pointing here, and the roadmap gets a row.

## Left to the builder

- **Confirm the assumption first:** the v4 standalone executable includes `@tailwindcss/typography`. If it doesn't, stop and report; don't vendor or work around it.
- Measure the size of the output.
- The exact OKLCH values, the token for the 70ch width, and the class lists.
- How the shell script reads the pinned version.
- Where the fingerprint helper class lives in PHP.
