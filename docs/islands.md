# Interactive islands

[chat-cms](../README.md) › [Customizing](customizing.md) › Interactive islands

Pages are static HTML. An *island* is a small React component that a template mounts into one spot of a page; the
rest of the page stays plain HTML, and the server needs nothing new (no Node, no build: the built bundle is committed
and served as a file). The shipped gallery block uses one: a lightbox that opens the images of a gallery.

What islands are: progressive enhancement. The island's own markup stays in the page, so with JavaScript off, or
before the script has loaded, the page looks and works as it did. What they are not: an app framework. There is no
server rendering, no routing and no data fetching; an island gets its props as JSON from the template, and only
pages that use an island load the script (one same-origin file, `/assets/islands-<hash>.js`, cached for a year).

Add a component:

1. Write it in `app/islands/`, for example `app/islands/Counter.tsx`. It receives its props plus `island`, the
   element it is placed on.
2. Register it in `app/islands/registry.ts`: `Counter` in the imports and in the `registry` object. The name must
   start with a capital letter and use letters and digits only.
3. Wrap the markup in a block template (`app/templates/blocks/*.html.twig`): `{{ island('Counter', {start: 3}) }}`,
   the markup, `{{ end_island() }}`. Props must be JSON-able; they go into the page as JSON, escaped. A layout of
   your own must call `{{ islands_script() }}` before `</body>`; on pages that use an island it links the bundle and
   the stylesheet (`islands.css`, served as a release asset, never inlined). Without that call the islands stay plain
   markup, silently.
4. Build with `scripts/js` (it writes `app/templates/islands.js` and `islands.css`, each with a fingerprint on its first
   line), then `scripts/css`, because class names in island sources feed the stylesheet.
5. Commit `app/islands/` and `app/templates/` together (the zip comes from `scripts/release`): the server's check
   compares the fingerprints and `scripts/release` refuses a stale bundle.

`scripts/js --watch` rebuilds while you edit (without the fingerprint). Building needs Node tooling, but only on
your machine. `scripts/js` uses the local pnpm when its version is exactly the one of `packageManager` in
`package.json` (install it with `npm install -g pnpm@<that version>`), and otherwise runs in the `node` service of
Docker, which has that pnpm preinstalled; the first line it prints says which, and why. `--docker` as the first
argument, or `CHATCMS_DOCKER=1`, always uses the container. After a change of `packageManager`, run
`docker compose build node`. `package.json` uses caret ranges; `pnpm-lock.yaml` pins the exact versions. The release zip holds
`app/islands/` and the two built files, never `node_modules/`, `package.json` or the lockfile.

To remove islands entirely, delete `app/islands/`, `app/templates/islands.js` and `app/templates/islands.css`, and
take the `island()` / `end_island()` lines out of `blocks/gallery.html.twig` (the gallery then renders as a plain
grid). Without those files no page links a script, `cms check` reports the islands as "not used", and nothing needs
Node. Then run `scripts/css`: the stylesheet's fingerprint covers `app/islands/`, so `app/templates/site.css` is
stale until rebuilt, and `cms check` and `scripts/release` refuse it. No test changes are needed. The Node tooling
(`package.json`, `pnpm-lock.yaml`, `tsconfig.json` and `vite.config.ts` in the project root, `docker/node.Dockerfile`
and the `node` service in `compose.yaml`) can go too; keep `@source "../islands"` in the stylesheet
source, Tailwind accepts a missing folder.
