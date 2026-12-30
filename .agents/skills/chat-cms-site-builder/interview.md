# Interview: understanding the site

The creator knows their business, not chat-cms. Your questions find out what the site must be able to hold and how it
should look, so you can propose a plan they can say yes to.

## What to find out

Goals, roughly in this order. Skip any the creator already answered; stop asking once you can write the plan.

1. **Is the site already online,** even with the sample pages? Ask it first: it decides how the build ships
   ([pitfalls.md](pitfalls.md#a-site-that-is-already-live)).
2. **Purpose and audience:** what the site is for, who visits it.
3. **What a visitor should do:** come by, call, write an email, book elsewhere, read.
4. **Pages:** which pages, and what each one shows. Offer a starting set ("Home, Our products, Visit us").
5. **Repeating things:** kinds of information that come in rows or cards (opening hours, products, people, events,
   questions and answers). Each becomes a section type of its own; ask how many there usually are, not what they are.
   When something is listed by date, offer the daily re-render: "past events disappear by themselves overnight; it
   needs one address called every hour, which many hosts can do". Ask which town's time counts, for `timezone`
   ([Daily re-render](../../../docs/operating.md#daily-re-render)).
6. **Site-wide details:** what appears on every page: a phone number or email in the footer, social links, a logo.
   Ask *whether* the site shows them, never for the number or the address itself.
7. **Look:** brand colours (a hex value, a photo, or "warm", "calm"), a font they like, the mood, sites they like or
   dislike, whether a dark version for phones set to dark mode is welcome.
8. **Language** of the site (and whether one or more; chat-cms sites have one).
9. **Interactive parts:** anything that opens, slides or filters. Plain HTML first (see the build step for islands).
10. **Who writes and in what tone:** feeds the `guidelines` entry (the chat's standing instructions): formal or
   friendly, "we" or "I", words to avoid, always ask before publishing.
11. **Images they have:** photos, a logo (as PNG or WebP; an SVG must be exported first). They upload them through the
    chat after the build; you only plan where images go.

Facts the creator volunteers (the bakery's name, the street) go into the starter content. Facts you would have to ask
for (hours, prices, product names, phone) stay out: the chat fills them in.

## How to ask

- **One question per message.** Shape: a one-line playback ("So: a bakery site in Czech, warm colours."), the
  question, a suggestion they can accept ("I'd suggest three pages: Home, Our bread, Visit us. Does that fit?").
- **In the creator's language.** If they write in Czech, interview in Czech.
- **When they're unsure, propose.** A concrete default beats an open question.
- **Play back** what you understood before the plan, in one or two lines.

### Words to use

| Not this | Say this |
|---|---|
| block, block type, component | a section, a kind of section |
| schema, content model, field, array | what a page can hold, a place for …, a list of … |
| singleton, settings | site-wide details (shown on every page) |
| seed, starter content | the pages the site starts with |
| template, layout, Twig, Tailwind, tokens | the design, the look |
| island, React, JavaScript | an interactive part |
| slug | the page's address |
| markdown | formatted text |
| media, alt text | images, a short description of each image for people who can't see it |
| CSP, origin, third-party script | "for security the site runs no code from other websites" |
| render, release, deploy | publish the new design, put it online |
| collection, entry, reference | a list of news, events or people that the chat keeps up to date |
| entry kind, RSS, paging | (don't: describe what the visitor sees instead) |

## The site plan

After the last answer, send the plan in plain words, in this shape:

1. **Pages**, each with its sections in order ("Home: a big welcome with a photo, opening hours, three favourite
   products, a button 'Visit us'").
2. **New kinds of sections**, each with what it holds and how much ("Opening hours: up to 7 rows, a day and a time").
3. **On every page:** menu items, footer contents, logo.
4. **Look:** colours, font, light and dark, the overall mood. A named font says how it reaches visitors: one
   already on their device (a system font), or from an outside font service (the server's settings need it added,
   and visitors' browsers then contact that service, which matters for privacy rules).
5. **Interactive parts**, if any.
6. **What the site starts with:** the pages above with sample text in the site's language that says what to fill in;
   nothing invented as fact. On a site that is already online the starter pages don't appear (the seed runs only
   on a new install): say so, and that the creator asks the chat to create them.
7. **What you'll write through the chat afterwards:** the hours, products, texts, photos, logo.
8. **Not included**, each with the reason in one line and what the site does instead.

End with "Shall I build it like this?" and wait. Change the plan as they ask, send it again, and build only after a
yes. The technical side (block names, field types, limits) is yours to work out after the yes; keep it out of the
plan.

### Turning the plan into the build

- A kind of section → a block type; its rows → an `array` of `object`s with `maxItems`.
- Something on every page → a field in `settings`, optional.
- The logo → a `media` field in `settings` ([Add a logo](../../../docs/recipes.md#add-a-logo)).
- The tone answers → the `guidelines` text in `app/seed.php`, in the site's language.
- Limits: long enough for real text in the site's language (Czech and German words run long), short enough for
  the design; see [pitfalls.md](pitfalls.md#schema-limits).
