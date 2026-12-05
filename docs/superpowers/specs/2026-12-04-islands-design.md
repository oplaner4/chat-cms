# Interactive islands (React) in the template: design

Date: 2026-12-04
Status: draft, reviewed by a builder check

## 1. Intent

Sites built from this template may need interactivity that static HTML cannot give: lightboxes, filters, tabs,
small widgets, the things people reach for React for. The template should offer a supported, documented way to
add React components to the rendered pages, and ship one working example, without giving up what makes chat-cms
what it is: static HTML served by Apache, plain PHP hosting with no Node, and content managed only from the chat.

The pattern is **islands**: Twig keeps rendering the whole page as static HTML; marked parts of it are taken over
by React components in the browser.

## 2. Goals, non-goals, anti-goals

### Goals
- A forker writes React components (TSX) in the repository and attaches them to block templates.
- Real React and the npm ecosystem, installed with **pnpm**: the shipped example uses a third-party React
  library, `yet-another-react-lightbox`.
- The host needs nothing new: no Node, no build step on the server. The built bundle is committed, like the
  built Tailwind stylesheet.
- Islands work on the live site and in the draft preview.
- A visitor without JavaScript still gets the full static content.
- The shipped theme includes one island: a lightbox on the existing `gallery` block.

### Non-goals
- Server-side rendering of React or true hydration (`hydrateRoot`). Twig's HTML is not React's output, so
  islands mount over it with `createRoot`.
- Letting the chat agent choose components or pass them arbitrary props.
- Code splitting into one file per island (one bundle for now; can come later).
- A dev server with hot reload. `--watch` rebuilds; the page is re-rendered through the normal preview.

### Anti-goals (failure even if it "works")
- The host needs Node, or the release zip needs a build before it can be uploaded.
- Content written by the chat can run script or choose which code runs. Islands receive only data that went
  through the schema validation, and only through a JSON data element that never executes.
- The live CSP is loosened (no `'unsafe-inline'` for scripts, no `'unsafe-eval'`, no third-party script origins).
- A forker who does not use islands has to install Node or pnpm.

## 3. Constraints (from the current code)

- Releases contain only what the route providers return (`Renderer::render`); there is no static-asset copying.
  CSS reaches pages by being inlined with `inline_css()` from `app/templates/`.
- Live CSP (`FixedRoutes::csp`): `default-src 'self' <csp_origins>` with no `script-src`, so same-origin script
  files are already allowed, but so is every origin in `csp_origins` (documented for images and styles). The live
  CSP gains `script-src 'self'` (5.5).
- `Renderer::brokenLinks` checks every `href` **and `src`** in the rendered HTML; an unknown path fails the render.
- Preview CSP (`SecurityHeaders::preview`): `default-src 'none'`, so scripts are blocked. `PreviewController`
  already serves `.js` as `text/javascript`.
- `scripts/css` builds `app/templates/site.css` in the dev Docker image (pinned standalone Tailwind, no Node),
  writes a fingerprint banner, and `ShippedStylesTest`, `cms check` (`styles_built`) and `scripts/release`
  fail on a stale build. The fingerprint covers `app/styles/**` and `app/templates/**` except `site.css`.
- `CodeHash` (what a render depends on) covers `schema.php` and `app/templates/**`.
- `tools/ReleaseBundle` copies `app/` wholesale (minus `config.php`) into the zip.
- `ShippedThemeTest::test_layout_has_no_external_requests_or_scripts` asserts there is no `<script` in the
  shipped layout.

## 4. Approaches considered

- **A. React with a package manager in the dev toolchain (chosen).** Real React, JSX, any npm package; Node and
  pnpm are needed on the developer's machine (in Docker) only when the islands change. Hosting is unaffected.
- **B. Preact without a package manager.** Pinned esbuild binary plus a vendored, checksummed Preact, keeping the
  "no Node anywhere" story. Rejected: adding any other library means vendoring it by hand, which defeats the
  point of offering React.
- **C. Web components, no build.** Simplest, but not React, and it doesn't serve forkers who want React.

The user chose A, with **pnpm** rather than npm.

## 5. Design

### 5.1 Layout in the repository

```
package.json            # private; dependencies: react, react-dom, yet-another-react-lightbox; devDependencies:
                        # vite, @vitejs/plugin-react, typescript, @types/react, @types/react-dom.
                        # "packageManager": "pnpm@<exact version>" (corepack pins pnpm)
pnpm-lock.yaml          # committed
tsconfig.json
vite.config.ts
app/islands/            # sources, shipped in the zip like app/styles/
  main.tsx              # the runtime: finds islands, mounts them (5.3)
  registry.ts           # name -> component map; the only list of islands
  Lightbox.tsx          # the shipped example (5.6)
app/templates/islands.js   # built, committed, fingerprint banner
app/templates/islands.css  # built, committed, fingerprint banner (the lightbox's stylesheet, any island CSS)
```

`package.json` and `node_modules/` sit at the repository root, so `node_modules/` (gitignored) is never inside
`app/` and never reaches the release zip.

### 5.2 Building: `scripts/js`

Same shape as `scripts/css`:

- `scripts/js` builds; `scripts/js --watch` rebuilds on change without the banner; `scripts/js --fingerprint`
  prints the fingerprint of the sources.
- On a machine with Docker it runs in a Node container (a `node` service in `compose.yaml`, or a `js` stage of
  the dev image; the builder chooses), running as the user's UID like `dev`. `corepack enable` then
  `pnpm install --frozen-lockfile` and `pnpm vite build`. Without Docker it uses the host's pnpm, which must
  match `packageManager`.
- Vite builds `app/islands/main.tsx` into one ES module and one stylesheet, minified, with no code-split chunks.
  The output goes outside `app/`, then is moved into `app/templates/islands.js` and `islands.css` with a banner
  `/*! chat-cms-islands <fingerprint> */`.
- Two fingerprints, both in the banner: `/*! chat-cms-islands src=<hash> build=<hash> */`.
  - `src` covers `app/islands/**` only. These files ship, so the host can recompute it.
  - `build` covers `app/islands/**`, `package.json`, `pnpm-lock.yaml`, `vite.config.ts` and `tsconfig.json`. These
    exist only in the repository (they are outside `app/` and never ship).
  - `scripts/js --fingerprint [dir]` prints both; `dir` is the repository root (default: this repository).
- `scripts/css`'s fingerprint must exclude the two built island files. It **should include `app/islands/**`**, so
  Tailwind classes used in components are picked up (the Tailwind input must list `app/islands` as a source if
  automatic detection doesn't already find it).

Checks, mirroring the stylesheet:

- `cms check` (runs on the host) gains `islands_built`: "not used" when `app/islands/` doesn't exist;
  otherwise ok when both built files exist, carry the same banner, and its `src` matches `app/islands/**`; else
  fail with the command to run and "upload app/islands/ and app/templates/ together". The PHP side computes
  `src` the same way as the shell script, as `StyleFingerprint` does for CSS.
- A test (like `ShippedStylesTest`) checks **both** `src` and `build`, so a dependency or config change without
  a rebuild fails in development. It skips itself when islands aren't used.
- `scripts/release` refuses a bundle whose `src` or `build` is stale.

### 5.3 Placing islands in templates

A Twig function, `island(name, props)`, used by block templates around their normal markup:

```twig
{% set images = block.images|map(id => media(id))|filter(m => m) %}
<section class="block block-gallery …">
{{ island('Lightbox', {images: images}) }}
  …the existing gallery markup, unchanged…
{{ end_island() }}
</section>
```

The builder chooses the exact Twig shape: a function pair, a tag (`{% island 'Lightbox' with {...} %}…{% endisland %}`),
or a function that returns only the opening element. It must render:

```html
<div data-island="Lightbox" data-island-id="i3">…static markup…</div>
<script type="application/json" id="i3">{"images":[…]}</script>
```

- `name` must match `/^[A-Z][A-Za-z0-9]*$/` (a template error otherwise).
- Props are encoded with `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR`,
  so no `</script` can end the element. The data element is `type="application/json"`, which the CSP doesn't
  treat as script.
- Ids are unique per page.
- Using `island()` on a page sets a flag so the layout knows to link the bundle (5.4).

The chat never sees islands: it fills ordinary blocks; which blocks get an island is decided by the template
author.

### 5.4 Shipping the bundle in a release

- A new route provider (e.g. `AssetRoutes`) emits `assets/islands-<hash>.js`, where `<hash>` is the first 16 hex
  characters of the SHA-256 of `app/templates/islands.js`. It emits nothing when the file doesn't exist.
- A Twig function, `islands_script()`, returns `<script type="module" src="{{ url('/assets/islands-<hash>.js') }}"></script>`
  (with the preview prefix through the same `url()` logic). The layout calls it at the end of `<body>`. It
  outputs nothing when the bundle doesn't exist or the page used no island.
- The layout inlines `islands.css` with the existing `inline_css('islands.css')` (which already returns `''`
  when the file is missing).
  _Changed 2026-12-05: `islands.css` is no longer inlined. It is a release asset `assets/islands-<hash16>.css`
  (same hashing as the script), and `islands_script()` emits `<link rel="stylesheet">` before the script on pages
  that use an island._
- The per-release `.htaccess` adds long caching for `assets/`
  (`Cache-Control: public, max-age=31536000, immutable`), since the name changes with the content.
- `CodeHash` already covers `app/templates/**`, so a changed bundle counts as a template change.
- The broken-link check must accept the asset paths emitted in the same render: `brokenLinks` checks every
  `src`, so without this every page with an island fails to render. The asset routes' files are passed to it
  like the media URLs are; any other `/assets/…` path is still broken.

### 5.5 Preview

`SecurityHeaders::preview` gains `script-src 'self'`. `PreviewController` already serves `.js`.

The live CSP (`FixedRoutes::csp`) also gains `script-src 'self'`, without the `csp_origins`, so an origin a
forker added for images or styles can't serve scripts (the anti-goal "no third-party script origins"). The
health check compares the live CSP with `FixedRoutes::csp`, so it follows automatically; the `csp_origins`
documentation in `docs/configuration.md` says the origins are not allowed to serve scripts. The scripts come from the repository, never from chat content (media can't be JS: types are decided by
content and only images and PDFs are accepted, and `media/` has its own sandbox CSP).

### 5.6 The runtime and the shipped example

`main.tsx`: for each `[data-island]`, look the name up in `registry.ts`, read and `JSON.parse` the matching data
element, and `createRoot(el).render(<Component {...props} />)`. An unknown name or bad JSON logs a console
warning and leaves the static markup in place. It does not throw for the whole page.

The component receives the original static markup as well: the lightbox has to keep the gallery's `<img>`
elements and only add behaviour. The builder chooses how: either the component renders the gallery itself from
the props (replacing the static markup with equivalent markup), or the runtime passes the element and the
component attaches click handlers to the existing images and renders only the lightbox through a portal. The
second keeps the HTML identical with or without JS and is preferred.

`Lightbox.tsx` uses `yet-another-react-lightbox` with `import "yet-another-react-lightbox/styles.css"`. Slides
come from the props: `src` = the image URL, `alt`, `width`, `height`, and `srcSet` from the media variants (each
variant's height computed from the original's aspect ratio). Clicking an image opens the lightbox at that index.
Keyboard: the images become focusable buttons (or are wrapped in buttons) so the lightbox can be opened without
a mouse.

### 5.7 Tests

- Renderer: a page using an island emits `assets/islands-<hash>.js` and links it; a page without one doesn't
  link it; no bundle file means no asset and no `<script>`.
- `island()`: escaping (props containing `</script>`, `<!--`, quotes), unique ids, invalid names refused.
- `ShippedThemeTest`: the "no scripts" assertion becomes "the only script is the islands bundle, same-origin,
  `type="module"`, no inline script".
- The gallery block renders the island wrapper and the props data element.
- Preview CSP and live CSP include `script-src 'self'`, and the live one doesn't list the `csp_origins` there;
  the health check and `HtaccessTest` expectations follow.
- A page with an island renders without a broken-link error; a template linking any other `/assets/…` path
  still fails.
- `HtaccessTest` (real Apache): `assets/islands-*.js` is served from the live release with the JS content type,
  the caching header and the site's CSP.
- The stale-bundle test (5.2).
- Behaviour in a browser (the lightbox opens, keyboard works) is checked by hand or with an end-to-end browser
  test if the builder adds one; not required.

### 5.8 Release zip and docs

- The zip ships `app/islands/` (sources) and the two built files in `app/templates/`. It never ships
  `node_modules/`, `package.json` or the lockfile (they are outside `app/`). `ReleaseBundle`'s docblock is
  updated to say so.
- `docs/customizing.md` gets a section **"Interactive islands"**: what islands are and what they aren't (no SSR),
  how to add a component (write it, register it, wrap a block template, run `scripts/js`, commit or upload
  `app/islands/` and `app/templates/` together), the pnpm/Docker requirement for building, and how to remove
  islands entirely (delete `app/islands/` and the two built files; the checks then report "not used" and the
  tests skip; remove the `island()` calls from the templates).
- `CONTRIBUTING.md`: `scripts/js` next to `scripts/css`.

## 6. Calls made while writing (not discussed with the user)

- The live CSP gains `script-src 'self'` (5.5). This changes the live CSP string for every site.
- Two fingerprints, so the host can check the bundle against the shipped sources while dependency and config
  changes are still caught in development (5.2).
- One bundle, no code splitting; the portal approach for the lightbox preferred; `package.json` at the
  repository root so `node_modules/` can't reach the zip.

## 7. Left to the builder

- Node service versus dev-image stage, and the Node version (an LTS, pinned).
- The Twig shape of `island()` (5.3) and how the lightbox reuses the static markup (5.6, the portal approach
  preferred).
- Exact `vite.config.ts`; TypeScript strictness (strict).
- Whether the gallery passes the full media records or a reduced props shape.
