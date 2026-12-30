# Recipes

[chat-cms](../README.md) › [Customizing](customizing.md) › Recipes

Each recipe is a small change in a fork. After any of them run `scripts/css` (when classes changed) and
`scripts/test`, then follow [the loop](customizing.md#the-loop).

## Add a block type

An opening-hours block, for example. Four edits:

1. Declare it in `app/schema.php`: add `'hours'` to the page's list of `blocks`, and define the block at the end of
   `'blocks'` (the order there is the order `describe_site` lists them in).

   ```php
   'hours' => [
       'fields' => ['rows' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 7, 'items' => [
           'type' => 'object',
           'fields' => [
               'day' => ['type' => 'string', 'maxLength' => 40],
               'time' => ['type' => 'string', 'maxLength' => 40],
           ],
           'required' => ['day', 'time'],
       ]]],
       'required' => ['rows'],
   ],
   ```

2. Add the template `app/templates/blocks/hours.html.twig`. The block's fields are under `block`. Keep the
   `block block-hours` classes on the outer element, and output text with plain `{{ … }}` (Twig escapes it). A link
   field gets `'format' => 'url'` in the schema and is printed with `url(…)`, as in `href="{{ url(block.href) }}"`:
   the schema then refuses links such as `javascript:`, and `url()` keeps links in the preview inside the preview.

   ```twig
   <section class="block block-hours my-8">
   <table class="w-full">
   <caption class="mb-2 text-left text-lg font-bold">Opening hours</caption>
   <tbody>
   {% for row in block.rows %}
   <tr class="border-b border-border">
     <th scope="row" class="py-2 text-left font-normal">{{ row.day }}</th>
     <td class="py-2 text-right">{{ row.time }}</td>
   </tr>
   {% endfor %}
   </tbody>
   </table>
   </section>
   ```

3. Put one into `app/seed.php`, on a page's `blocks`, if the starter site should show it:
   `['type' => 'hours', 'rows' => [['day' => 'Monday to Friday', 'time' => '9:00 to 17:00']]]`.
4. `scripts/css` and `scripts/test`: `ShippedThemeTest` finds the new block in the schema, checks that its template
   exists and renders it with sample content. No test changes.

## Add a settings field

A phone number in the footer, for example. Add the field to `settings` in `app/schema.php`:

```php
'phone' => ['type' => 'string', 'maxLength' => 40],
```

Leave it out of `required` and a site that is already live keeps working. Show it in `app/templates/layout.html.twig`
(`settings` is available in every template), for example inside the footer after the markdown:

```twig
{% if settings.phone ?? '' %}
<p class="mt-2"><a href="tel:{{ settings.phone|replace({' ': ''}) }}">{{ settings.phone }}</a></p>
{% endif %}
```

## List news, events or a team

Records of one kind, such as news, events or people, are entries of a type of their own. The chat edits them one by
one, and any template lists them. First choose the kind:

- **Each record has a page of its own** (a news article): a type of kind `page`, with its own fields and template.
- **The records are only shown in lists** (a team, opening-hour exceptions): a type of kind `collection`. Its entries
  have no address and no template.

Both are listed in the same way. Choose with care: changing the kind later means moving the content to a new type.

1. Declare the types in `app/schema.php`, next to `page`. A `date` is a day such as `2027-06-12`. A `reference` holds
   the id of an entry of the type in `to`; the site refuses an id that does not exist, and refuses to delete an entry
   that others refer to.

   ```php
   'news' => [
       'kind' => 'page',
       'template' => 'news.html.twig',
       'fields' => [
           'title' => ['type' => 'string', 'maxLength' => 120],
           'description' => ['type' => 'string', 'maxLength' => 160],
           'date' => ['type' => 'date'],
           'author' => ['type' => 'reference', 'to' => 'person'],
           'text' => ['type' => 'markdown'],
       ],
       'required' => ['title', 'description', 'date', 'text'],
   ],
   'person' => [
       'kind' => 'collection',
       'fields' => [
           'name' => ['type' => 'string', 'maxLength' => 80],
           'role' => ['type' => 'string', 'maxLength' => 80],
           'photo' => ['type' => 'media'],
           'order' => ['type' => 'integer'],
       ],
       'required' => ['name', 'order'],
   ],
   ```

2. Add two block types, so that a page can show the lists: `'latestNews'` and `'team'` in the page's list of `blocks`,
   and at the end of `'blocks'`:

   ```php
   'latestNews' => [
       'fields' => ['heading' => ['type' => 'string', 'maxLength' => 80]],
       'required' => ['heading'],
   ],
   'team' => [
       'fields' => ['heading' => ['type' => 'string', 'maxLength' => 80]],
       'required' => ['heading'],
   ],
   ```

3. The page of an article, `app/templates/news.html.twig`. `entry()` follows the reference to the author:

   ```twig
   {% extends 'layout.html.twig' %}
   {% block title %}{{ page.title }}{% if settings.siteName ?? '' %} | {{ settings.siteName }}{% endif %}{% endblock %}
   {% block meta %}<meta name="description" content="{{ page.description }}">
   {% endblock %}
   {% block content %}
   {% set author = entry('person', page.author ?? null) %}
   <h1 class="mt-10 mb-4 text-4xl font-bold tracking-tight">{{ page.title }}</h1>
   <p class="text-muted-foreground"><time datetime="{{ page.date }}">{{ page.date|date('j. n. Y') }}</time>{% if author %}, {{ author.name }}{% endif %}</p>
   <div class="prose dark:prose-invert my-8 max-w-none">
   {{ page.text|markdown }}
   </div>
   {% endblock %}
   ```

4. The newest three articles, `app/templates/blocks/latestNews.html.twig`:

   ```twig
   {% set news = entries('news', {sort: '-date', limit: 3}) %}
   {% if news %}
   <section class="block block-latest-news my-8">
   <h2 class="mb-4 text-2xl font-bold">{{ block.heading }}</h2>
   <ul>
   {% for n in news %}
   <li class="border-b border-border py-2"><a href="{{ n._url }}">{{ n.title }}</a> <time class="text-muted-foreground" datetime="{{ n.date }}">{{ n.date|date('j. n. Y') }}</time></li>
   {% endfor %}
   </ul>
   </section>
   {% endif %}
   ```

5. Everyone in the team, `app/templates/blocks/team.html.twig`:

   ```twig
   {% set people = entries('person', {sort: ['order', 'name']}) %}
   {% if people %}
   <section class="block block-team my-8">
   <h2 class="mb-4 text-2xl font-bold">{{ block.heading }}</h2>
   <ul class="grid grid-cols-gallery gap-3">
   {% for p in people %}
   {% set photo = (p.photo ?? null) ? media(p.photo) : null %}
   <li>
   {% if photo %}<img class="aspect-4/3 w-full rounded-sm object-cover" src="{{ photo.url }}" alt="{{ photo.alt }}" loading="lazy">{% endif %}
   <strong>{{ p.name }}</strong>{% if p.role ?? '' %}<br>{{ p.role }}{% endif %}
   </li>
   {% endfor %}
   </ul>
   </section>
   {% endif %}
   ```

6. `scripts/css` and `scripts/test`. Then ask the chat to add people and news, and to put the new sections on a page.

`entries(type, options)` returns a list of entries: their fields plus `_id`, `_type` and `_url`. `_url` is the finished
link of a page, used as it is, **without** `url()`; for a collection it is `null`. The options, all of them optional:

| Option | Meaning |
|---|---|
| `where` | Conditions on top-level fields; an entry must meet all of them. `{venue: 'hall'}`: the field has this value, or is a list that contains it. `{date: {from: '2027-01-01', to: '2027-12-31'}}`: between the two, both included; one of them is enough. For dates and numbers |
| `sort` | A field, `-field` for descending, or a list of these. Entries without the field come last. Without `sort`: by id |
| `limit`, `offset` | At most this many; skip this many first |

- **One entry:** `entry(type, id)` gives it in the same shape, or `null` when there is none.
- **The other way round:** `page` has `_id` too, so `entries('news', {where: {author: page._id}})` on a page type for
  authors would list what an author wrote. Blocks get only what `page.html.twig` passes them: add `page: page` to
  its `include` when a block needs it.
- **A mistake stops the render:** a type, field or option that does not exist is an error with the template's name,
  never an empty list.
- **Lists change only on publish.** A list of coming events, `where: {date: {from: 'now'|date('Y-m-d')}}`, keeps
  yesterday's event until the next publish or `rerender`. Turn on the
  [daily re-render](operating.md#daily-re-render) to keep such lists current, and set `timezone` so that `now` is the
  time where the site is.
- **A time of day** is a `string` with a `maxLength`, such as `19:30`. Don't give it a `pattern`: the sample content of
  `ShippedThemeTest` cannot match one.

## Change colours and fonts

Colours and fonts are tokens in the `@theme` block of `app/styles/site.css`, so one edit restyles every template.
Change the light value in `@theme` and the dark one in the `prefers-color-scheme: dark` block below it:

```css
--color-primary: oklch(45% 0.12 155);   /* in @theme */
--font-sans: Georgia, "Times New Roman", serif;
```

(and `--color-primary: oklch(78% 0.13 155);` in the dark block). Keep enough contrast between a colour and the one drawn
on it (`primary` and `primary-foreground`, `background` and `foreground`). Run `scripts/css`.

Fonts come in two ways that work:

- **A system font stack:** fonts the visitor already has, as in the example above. Nothing else to do.
- **A web font from an outside service**, such as Google Fonts: add its origins (for Google Fonts
  `https://fonts.googleapis.com` and `https://fonts.gstatic.com`) to `csp_origins` in `app/config.php`, and add a
  `<link rel="stylesheet" href="…">` to `layout.html.twig`. The render accepts links to other sites. Visitors'
  browsers then contact that service, which can matter for privacy rules such as the GDPR.

  Each release carries the Content-Security-Policy it was rendered with, so add the origins to the server's
  `app/config.php` too, before the `rerender` (or, on a new site, before the setup). Otherwise the font stays blocked
  and `site_health` reports a CSP mismatch until the next render.

Hosting font files with the site is not supported yet. A font link needs no test change: the tests forbid outside
and inline scripts, not stylesheets.

## Styling

The default styles are written with Tailwind CSS v4. The source is `app/styles/site.css`: tokens in `@theme`,
`@plugin "@tailwindcss/typography"`, and `@source "../templates"`, so the classes in your Twig templates decide
what is built. The result is `app/templates/site.css` (first line `/*! chat-cms-styles <hash> */`), which
`{{ inline_css('site.css') }}` in `layout.html.twig` inlines into every page. Markdown uses the typography
defaults (`prose dark:prose-invert`) with colours mapped to the tokens; dark mode follows `prefers-color-scheme`.

```bash
scripts/css               # build app/templates/site.css
scripts/css --watch       # rebuild while you edit; writes no fingerprint
scripts/css --fingerprint # print the hash of the built stylesheet
```

`scripts/css` uses a `tailwindcss` executable on your `PATH` when its version matches `app/styles/tailwind.lock`, and
otherwise the dev image; the first line it prints says which, and why. `--docker` as the first argument, or
`CHATCMS_DOCKER=1`, always uses the image. `TAILWINDCSS=/path/to/tailwindcss` uses that executable and never the image;
its version must match too. After pulling a change to `app/styles/tailwind.lock`, run `docker compose build dev` (the
dev image holds the pinned Tailwind). Run `scripts/css` (without `--watch`) before you commit, and commit `app/styles/`
and `app/templates/` together (the server's check fingerprints both; build the zip with `scripts/release`). `cms check`
reports `styles_built`, and `scripts/test` (`ShippedStylesTest`) and `scripts/release` fail on a stale stylesheet.

chat-cms's own pages (sign-in, consent, setup, upload, errors) have a separate stylesheet that a fork does not need to
touch: `app/styles-system/system.css`, built by the same `scripts/css` into `app/templates-system/system.css`
(first line `/*! chat-cms-system-styles <hash> */`, `--fingerprint-system` prints it), which every system page inlines.
It scans only `app/templates-system/`; `ShippedSystemStylesTest` and `scripts/release` fail when it is stale.

To drop Tailwind, delete `app/styles/site.css` and write plain CSS; the check then reports "not used" and
`ShippedStylesTest` skips itself.
Agents that style templates should use the `tailwind-design-system` skill in `.agents/skills`
(linked from `.claude/skills`).

## Add a logo

A `logo` field of type `media` in `settings` (`'logo' => ['type' => 'media']` in `app/schema.php`; optional), and the
header link in `layout.html.twig` shows it when it is set. `media()` gives `url`, `alt`, `width` and `height` (and `mime` and `bytes`); the
alt text is the one stored with the image in the media library.

```twig
{% set logo = (settings.logo ?? null) ? media(settings.logo) : null %}
<a class="text-lg font-bold text-foreground no-underline" href="{{ url('/') }}">
  {% if logo %}
    <img class="h-8 w-auto" src="{{ logo.url }}" alt="{{ logo.alt }}">
  {% else %}
    {{ settings.siteName ?? '' }}
  {% endif %}
</a>
```

The header shows the logo instead of the site name, so the logo needs real alt text when it is uploaded through the
chat, for example the bakery's name.

Then ask the agent to set the logo from the chat. Run `scripts/css` if you used classes that are new.

## Change the page language

Change `<html lang="en">` in `app/templates/layout.html.twig` to your language, for example `lang="cs"`. Screen readers
and search engines use it. The words of the layout itself ("Skip to content", the preview bar) are in the template:
translate them there.

## Write the starter content

`app/seed.php` returns the entries a new install starts with, and must fit `app/schema.php`:

```php
return [
    ['type' => 'settings', 'id' => 'settings', 'data' => ['siteName' => 'My shop', 'menu' => [], 'footer' => '…']],
    ['type' => 'page', 'id' => 'home', 'data' => [
        'slug' => '', 'title' => 'Home', 'description' => '…', 'blocks' => [],
    ]],
];
```

The `slug` of a page is its address; the home page has the empty one. An entry may refer (a `reference` field) only to
itself and to entries above it. Seed content cannot refer to uploaded images,
since a new install has none: add those from the chat. The seed only runs on a new install (`cms init`, or the setup
page); `scripts/test` checks it against the schema and that it has a home page (`ShippedThemeTest`). Content that is
already live is never touched.

## Add a favicon

Like the logo: an optional `favicon` field of type `media` in `settings` (`'favicon' => ['type' => 'media']`), and in
the `<head>` of `layout.html.twig` a link that appears only when the field is set:

```twig
{% set favicon = (settings.favicon ?? null) ? media(settings.favicon) : null %}
{% if favicon %}<link rel="icon" href="{{ favicon.url }}">{% endif %}
```

Then upload a square PNG through the chat and ask the agent to set it as the favicon. Files of your own in the theme
are not supported, so the favicon is an image in the media library.

## Add a download link

A block with a file for download, for example a price list. First make sure the site accepts the file's type
(`'media' => ['types' => [...]]` in `app/config.php`, see [Images and files](media.md)). Then add a block type as in
[Add a block type](#add-a-block-type) with a `media` field:

```php
'download' => [
    'fields' => [
        'file' => ['type' => 'media'],
        'label' => ['type' => 'string', 'maxLength' => 80],
    ],
    'required' => ['file', 'label'],
],
```

`media()` gives `url`, `mime` and `bytes` (and `alt`, the file's description); the file is always served as a
download:

```twig
{% set f = media(block.file) %}
<section class="block block-download my-8">
{% if f %}
  <a href="{{ f.url }}" download>{{ block.label }}</a>
  <span class="text-sm text-muted-foreground">({{ f.url|split('.')|last|upper }}, {{ (f.bytes / 1000)|round }} kB)</span>
{% endif %}
</section>
```

Then ask the agent to upload the file and add the block.

## Add an island

An interactive widget on a page: see [Interactive islands](islands.md).

## Show "Open now"

What changes during the day cannot come from a rendered page, but an [island](islands.md) can work it out in the
browser. It uses the visitor's clock, so use it for display only, never for something that must close on time.

1. `app/islands/OpenNow.tsx`:

   ```tsx
   import { useEffect, useState } from "react";
   import type { IslandProps } from "./registry";

   type Day = "mon" | "tue" | "wed" | "thu" | "fri" | "sat" | "sun";
   type Props = { timezone: string; hours: Partial<Record<Day, [string, string][]>>; open: string; closed: string };

   function isOpen(timezone: string, hours: Props["hours"], now: Date): boolean {
     const parts = new Intl.DateTimeFormat("en-GB", {
       timeZone: timezone, weekday: "short", hour: "2-digit", minute: "2-digit", hourCycle: "h23",
     }).formatToParts(now);
     const part = (type: string) => parts.find((p) => p.type === type)?.value ?? "";
     const time = `${part("hour")}:${part("minute")}`;
     const today = hours[part("weekday").toLowerCase() as Day] ?? [];
     return today.some(([from, to]) => from <= time && time < to);
   }

   /** Says whether it is open now, by the visitor's clock, in the site's time zone. */
   export function OpenNow({ timezone, hours, open, closed }: IslandProps<Props>) {
     const [now, setNow] = useState(() => new Date());
     useEffect(() => {
       const timer = setInterval(() => setNow(new Date()), 60_000);
       return () => clearInterval(timer);
     }, []);
     return <p className="font-bold">{isOpen(timezone, hours, now) ? open : closed}</p>;
   }
   ```

2. Register it in `app/islands/registry.ts`: `import { OpenNow } from "./OpenNow";` and `{ Lightbox, OpenNow }`.
3. In a block template, around the list of opening hours, which stays readable without JavaScript:

   ```twig
   {{ island('OpenNow', {
       timezone: 'Europe/Prague',
       hours: {mon: [['09:00', '12:00'], ['13:00', '17:00']], tue: [['09:00', '17:00']]},
       open: 'Open now', closed: 'Closed now',
   }) }}
   <ul>
   <li>Monday 9–12 and 13–17</li>
   <li>Tuesday 9–17</li>
   </ul>
   {{ end_island() }}
   ```

   Times are `HH:MM`. A day left out is closed; for hours past midnight, end the day at `24:00` and start the next one
   at `00:00`.
4. `scripts/js`, `scripts/css` and `scripts/test`.
