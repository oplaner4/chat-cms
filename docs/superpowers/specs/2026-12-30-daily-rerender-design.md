# Daily re-render and the site's time zone

Date: 2026-12-30. Status: draft, waiting for approval.

## Intent

Pages are static files made on publish. A list of coming events therefore keeps yesterday's event until somebody
publishes. A site should stay correct by date on its own, "today" should mean today where the site is, and a host
without cron must keep working as it does now.

## Goals

- A fork can turn on a re-render of the live site once per calendar day of the site's time zone.
- A `timezone` setting that all dates in templates use.
- It works on hosts with FTP only: a cron job or an online cron service calls one public address.
- `site_health` shows whether it works.
- Sites that do not turn it on see no change.

## Non-goals

- Changes at a certain hour, a date-and-time field, publishing a draft at a set time.
- Forms or any other logic that runs per visitor.
- Faster or partial rendering.
- Telling the caller of the address whether the render succeeded.

## Anti-goals (a failure even if it works)

- The release list, or the 20 rendered releases kept for rollback, fill with automatic releases.
- Unpublished edits, or templates changed since the live release, go live without a person.
- A failed run takes the site down or changes it.
- Anyone can load the server by calling the address again and again.

## Constraints

- PHP 8.3+, no new Composer packages, Apache with `.htaccess`, no shell on the host.
- Visitors get static files; PHP does not run for page views, and this does not change.
- Publish, rollback and rerender share the publish lock. The daily run takes the same lock.

## Approaches

| | Approach | Trade-off |
|---|---|---|
| **A (picked)** | A check on requests that reach PHP, and a public address without a secret | Nothing to set up or leak; extra calls do nothing. The caller does not see a failure, so `site_health` reports it |
| B | An address with a secret key | The caller sees the result, but a key must be made and kept, and simple cron services put it in the address, where logs keep it |
| C | Only `cms render` from the host's cron | Excludes hosts with FTP only. It keeps working where a shell exists |

The user picked A on 2026-12-30, for changes by day only. Everything below is the author's proposal within A.

## Settings (`app/config.php`)

| Key | Default | Meaning |
|---|---|---|
| `timezone` | none | A PHP time zone name such as `Europe/Prague`; an unknown name is a config error. Without it, PHP's default zone is used, as today |
| `daily_rerender` | `false` | Turns the daily run and its address on |

The zone applies to live and preview renders. It must be PHP's **default** zone while a render runs, and be put back
afterwards. Setting only Twig's zone is wrong: Twig reads a text such as `2027-06-12` in PHP's default zone and then
converts it, so on a UTC host a site in New York would show 11 June. Stored times and logs stay in UTC.

## When a run is due

Checked in this order; the first "no" ends it, and the checks must be cheap, because they run on every PHP request.

1. `daily_rerender` is on and the site is installed.
2. The live release was not made today (its `at`, as a day in the site's zone). A publish or `rerender` today is enough.
3. No run finished today for this live release. After a rollback the live release is another one, so a run is due.
4. The last attempt that did not finish is at least one hour old.

A small state file in `data/` holds the last attempt, the last finished run (its day and live release) and the last
error. The attempt is written **before** the work, as the hourly clean-up does, so a run that crashes or is killed is
not repeated on every request. When the state cannot be written, nothing runs. The day is taken at the start of the run: a
run that crosses midnight counts for the day before, and the next call runs again.

## What starts it

- **`GET /_tick`** answers `204` with `Cache-Control: no-store`, always the same, then does the check and the run after
  the response. It is `404` while `daily_rerender` is off. It needs its rule in `public_html/.htaccess`, and `_tick`
  joins the reserved slugs.
- **Any other request that reaches PHP** (the chat, sign-in, uploads) does the same check after its response, but only
  where PHP can finish the response first (`fastcgi_finish_request`). Elsewhere the person would wait for the render,
  so there only `/_tick` starts it.
- The run goes on when the caller hangs up.
- The docs recommend calling `/_tick` **every hour**: all calls but one do nothing, the change comes soon after midnight
  in any time zone, and a failed run is tried again the same day.

## The run

1. Take the publish lock. When it is busy, stop; the next attempt is an hour later.
2. Check again, under the lock, that a run is due (rules 1 to 3; rule 4 would stop the run on its own attempt).
3. Compare the code hash of the live release with the current one. When templates or the schema have changed, stop and
   record it. This also holds after a rollback to a release made with older templates: a person runs `rerender` first.
4. Render the **live release's** content into a temporary folder. The draft is never read.
5. Compare all files, names and bytes, with the live release's folder.
   - **The same:** remove the temporary folder and record the run as finished. No release is made.
   - **Different, or the live folder is missing:** make it the folder of a new release, marked as automatic, switch
     to it as a publish does, write the audit log, and record the run as finished. The release's `at` is the start of
     the run; with the end, a run that crosses midnight would block the next day's run.

A busy lock and changed code count as attempts that did not finish, but not as failures.

Any error leaves the live site as it is, removes the temporary folder, makes no release, and is recorded.

A template that prints `release` differs in every render, so such a site gets an automatic release every day. The docs
say so.

## Automatic releases

- The release record gets a flag `automatic`; records without it are not automatic. `list_releases` returns the flag.
  The note is `Daily re-render`, and the actor is the system.
- They do not count towards `retention`. Besides the live release, only the **newest** automatic release is kept, record
  and folder; older ones are deleted when a new one is made. They hold the same content as the release they came from,
  so nothing is lost for rollback, and the audit log still lists them.
- Release numbers are never used twice, also after such a deletion.
- Rolling back to an automatic release works as for any other.

## `site_health`

A new check, `daily_rerender`:

| Status | When |
|---|---|
| `ok` | Off; or on and up to date. The message names the time zone in use |
| `warn` | On, and stopped because the code changed: run `rerender` |
| `warn` | On, and the last finished run, publish or rerender is from before yesterday: nothing calls `/_tick` |
| `fail` | The last attempt failed; the message gives a short error without server paths |

A publish, `rerender` or finished run after a failure clears it.

## Known limits, to be documented

- Only templates and the schema are compared. An unfinished upload of `app/src/` is not noticed; the same is true for a
  publish today.
- Changed settings, such as `csp_origins`, go live with the next daily run.
- A publish during a daily run gets the same "another publish is running" answer as during any other publish.

## Tests and docs

- Tests: the due rules, with midnight in a zone other than UTC and after a rollback; the date shift described under
  Settings; unchanged output makes no release; changed output makes one, and older automatic ones go; retention keeps
  the real ones; changed code, failed render and busy lock leave the site as it was; the draft stays private; `/_tick`
  on, off and through `.htaccess`.
- Docs: both settings in `configuration.md`; setting up the cron call in `operating.md`; the sentences about stale
  lists in `recipes.md` and `reference.md`; a short recipe "Open now" with an island that uses the browser's clock.
- The `chat-cms-site-builder` skill offers the two settings when a site has lists by date.

## Left to the builder

- Class names, the name and format of the state file, and how the due check stays cheap.
- How a render gets its release number before the release exists.
- How tests set the date that templates see as `now`.
- Exact wording of messages and docs, and the order of work, as long as each commit passes the tests on its own.
