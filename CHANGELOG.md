# Changelog

## 1.5.2 (2026-12-09)

- **Default timezone switch policy keeps the entered clock time.** Switching timezones in the scheduler now defaults to **Keep the entered clock time** (`clock`) instead of **Keep the publishing moment** (`instant`), so typing a time first and then selecting a timezone (e.g. typing `12:30` and picking PST) preserves `12:30` in the chosen timezone and immediately updates the converted website-time preview rather than rewriting the entered time. **Keep the publishing moment** remains available under **Advanced options**.
- Triggered immediate conversion preview (`schedule(0)`) on timezone change instead of waiting for the typing debounce.
- Updated browser test assertions in `tests/test-browser.py` and `tests/test-classic-browser.py` to cover both the default `clock` behavior and opt-in `instant` conversion.

## 1.5.1 (2026-12-09)

- **WordPress 7.2 compatibility (`DataFormPostSummary` inspector).** WordPress 7.2 replaced the Post sidebar's `PostSchedulePanel` (`.editor-post-schedule__dialog-toggle`) with a `DataForm`-driven summary panel (`.editor-post-summary` → `.dataforms-layouts-panel__field-trigger-icon` for the Date field). Smart Schedule now intercepts the WordPress 7.2 DataForm Date trigger (matching core's localized Date field labels in every language) while keeping full backwards compatibility with WordPress 6.6–7.1's `.editor-post-schedule__dialog-toggle`.
- **Stale UTC intent cleanup on null date.** Clearing the post date outside the picker (for example, changing Status away from Scheduled in WordPress 7.2's DataForm) now also clears any staged `smart_schedule_utc_intent` so subsequent saves cannot fail with a 409 date-mismatch error.
- **Async DataForm detection.** The missing-toggle watcher now recognizes both the WordPress 7.2 DataForm Date trigger and the legacy toggle, stops once found, and waits for WordPress 7.2's asynchronous entity-fields load before warning.
- Updated `Tested up to` to `7.2`.

## 1.5.0 (2026-12-04)

- **Backdating for every post.** Past dates were only accepted on posts that were already published; drafts and scheduled posts were refused both in the picker and on the server. Now any post can take a past date, as in core WordPress:
  - a draft keeps the date and goes live with it on **Publish** (or keeps it with **Save draft**);
  - a scheduled post publishes immediately with the earlier date when saved;
  - a new, never-saved post can be published with a past date.
- The picker shows a note explaining what the backdate will do for the post's status, and the editor notice after **Apply** says the same.
- The only times still refused are those between now and the minimum lead time: too close to schedule reliably, and not a backdate. The error message now says so.
- A draft whose date was set on purpose (including a saved backdate) reopens on that date instead of jumping to the next quarter-hour slot. Undated drafts still start on the next slot. Uses `isEditedPostDateFloating` in Gutenberg and the stored GMT date in Classic Editor.
- The published-post safeguard is unchanged: a live post still cannot be moved to a future date without returning it to draft.
- Tests: unit cases for draft, scheduled, new-post and unpublish-to-draft backdating plus the lead-window rejection; browser cases for the draft and scheduled-post backdate notes, staging, and reopening a saved backdate; seven new live REST assertions (35 in total).

## 1.4.0 (2026-12-03)

Reliability release: scheduled posts no longer stay stuck in "Missed schedule".

- **New missed-schedule watchdog** (Settings → Smart Schedule, on by default). WordPress publishes a scheduled post when its single `publish_future_post` cron event fires; that event can be lost (concurrent writes to the shared `cron` option, plugins rewriting it) or never fire (page-load cron disabled, full-page caching). The watchdog:
  - publishes scheduled posts whose time has passed, through core's `check_and_publish_future_post()`, after a 60-second grace period that leaves core cron the first chance;
  - restores missing `publish_future_post` events, and moves events registered later than the post date;
  - removes empty timestamp slots from the cron array. Code that writes the array directly can leave them, and an old empty slot makes every page load try to spawn wp-cron;
  - runs from its own five-minute cron event **and** from a throttled shutdown fallback, so it still works when WP-Cron itself is broken. The fallback reads one autoloaded option per request and does no queries until a post is actually due;
  - takes an atomic database lock so two requests never publish the same post, which would fire publish hooks (social sharing, notifications) twice;
  - covers every post type, including posts scheduled outside this picker;
  - does not auto-publish posts missed by more than 48 hours (filter `smart_schedule_watchdog_max_overdue`), so turning it on never publishes a long-forgotten post. These posts are listed in diagnostics instead.
- **Diagnostics rebuilt:** WP-Cron backlog (detects a cron that is not running), missed scheduled posts, scheduled posts without a publishing event, last and next watchdog run, recent repairs log, and a **Run check now** button. The old one-row check (earliest scheduled post only) and its transient are gone.
- **Gutenberg:** saving a staged future date with **Save draft** used to report "Publication date saved and UTC time verified", which read as if the post were scheduled. It now warns that the post is still a draft and NOT scheduled.
- Performance: the timezone allowlist is built once per request as a hash set instead of a ~600-item linear search on every conversion.
- Deactivation removes the watchdog event; uninstall removes its options.
- Tests: new live `tests/test-watchdog.php` (24 assertions: lost event, late event, missed post, long-missed post held back, idempotent rerun, lock contention and takeover, manual run, check pulled forward by a new schedule, empty cron slot pruning) and a browser assertion for the draft-save warning.

## 1.3.0 (2026-12-01)

- **New "Now" control in the picker header**, in the same place as the native WordPress publish popover. It resets a post's date to the present: a published post with any past date (for example a year ago) takes the current time when you click **Update**, and a scheduled or draft post returns to **Immediately** so it publishes as soon as you save.
- Gutenberg hands the reset to WordPress itself (the same null-date edit as the native control), so WordPress stamps the real save time. A UTC intent staged by an earlier **Apply** is cleared in the same edit; left in place it would be rejected as a date mismatch and block the save. Reopening the picker before saving shows the present, not the superseded date.
- Classic Editor fills the native timestamp fields with the current website time and runs the same native staging as **Apply**. During the repeated hour of a daylight-saving fallback it still refuses, as it does for any ambiguous time.
- The current time always comes from the server clock (new `now` flag on the `/format` REST endpoint), never the browser's. **Now** is not subject to the minimum lead time because nothing is scheduled.
- **Fixed the calendar Today button**, which selected the UTC calendar day; it now selects the current day in the selected timezone (it previously selected the next day every evening).
- Tests: mocked Gutenberg and Classic **Now** flows (stale-intent clear, reopen at the present, scheduled post, REST failure) and live REST checks of the server clock and of the null-date reset on published, scheduled and draft posts. The browser suites now freeze the browser clock on the build date: their scenario dates were pinned to November 2026 and the 1.2.0 suites failed once those dates had passed.

## 1.2.0 (2026-11-17)

- **The "Time shown in" selector now always opens in the website timezone.** Another timezone is shown only when the editor explicitly selects one, and the selection applies to that picker session only — reopening the picker returns to the website timezone.
- Remembered per-editor timezone preferences no longer override the initial display (stored values are ignored; clock format and favourites still persist). The JS no longer mutates the shared config or persists timezone selections.
- Removed the now-obsolete **Default editor timezone** admin setting; the upgrade routine drops `default_zone` from stored settings. The settings page states the website-timezone default instead.
- Updated unit and browser regression coverage: site-zone default on open, conversion only after explicit selection, and reset-to-site on reopen (Gutenberg and Classic).

## 1.1.0 (2026-11-17)

Security and robustness release implementing a full code audit.

- **Server-side published-post safeguard:** `apply_utc_intent` now rejects moving a published/private post to a future date (error `smart_schedule_published_future`). Previously this rule was only enforced in the editor UI and could be bypassed by a direct REST request. An explicit `status=draft`/`pending` in the same request is still allowed as a deliberate unpublish-and-reschedule.
- **UTC range hardening:** `from_utc()` now enforces the same 1970–2100 year bounds as `candidates()`, rejecting year-0000 and year-9999 intents.
- **Classic Editor:** the picker reads the live post status from the form instead of the page-load snapshot (fixes stale status after an in-page Publish), and sets `edit_date` before triggering the native timestamp save.
- **REST outage fallback:** if the initial `/format` call fails, the picker initializes locally via `Intl` and shows an offline-preview notice; Apply still re-validates on the server.
- The initial draft slot now respects the configured `lead_minutes` (no hardcoded 2-minute floor).
- Accessibility: calendar **Today** button, arrow-key/Home/End/PageUp/PageDown navigation with roving tabindex; the inline popover no longer traps Tab focus (non-modal), while the full-screen dialog keeps its focus trap.
- The picker enforces a single open instance, preventing element-ID collisions.
- Timezone search is debounced; the apiFetch nonce middleware is only added when one is not already present.
- Consolidated `scheduler.css` (merged the RC4 base and RC5 override blocks into one rule set).
- REST field registration is gated on the plugin being enabled and the post-type allowlist.
- Added a versioned upgrade routine (`smart_schedule_version` option) and uninstall cleanup for it.
- Internationalization: all PHP and JS strings use the `smart-schedule` text domain; added `languages/smart-schedule.pot` and `tests/make-pot.php`; script translations registered.
- Added `Tested up to: 7.1` and an `Update URI` header (blocks wordpress.org same-slug updates).
- Editor integration now warns (console + one snackbar) if the Gutenberg publish-date toggle markup is missing, instead of failing silently.
- Diagnostics lookup on the settings page is cached for one minute.
- Tests: new regression coverage for the published-future guard, year bounds, save verification (match and mismatch), intent clearing on native date edits, REST fallback, lead-time floor, calendar keyboard navigation, and Classic live status. Browser tests use Playwright's bundled Chromium (override with `SMART_SCHEDULE_CHROMIUM`) and write screenshots to a temp directory.
- **New live WordPress integration test** (`tests/test-integration.php`): real REST requests against the installed site covering conversion, permissions, exact-UTC scheduling, cron event creation, date-mismatch rejection, the published-future guard, backdating, year bounds, and both DST fold occurrences. Creates and deletes its own temporary posts.

## 1.0.0 (2026-11-17)

- Promoted the approved RC5 compact WordPress scheduling popover and side-by-side advanced view without further layout changes.
- Fixed per-editor clock-format preference precedence: a stored 12-hour preference now overrides a site default set to 24-hour time, and vice versa.
- New schedules for drafts whose stored WordPress date is already in the past now start at a valid future quarter-hour slot, while scheduled posts and existing published dates retain their timestamps.
- Preserved built-in WordPress scheduling and the exact-UTC Gutenberg REST handoff, including DST overlaps, published-post backdating and custom post type support.
- Added tests covering preference inheritance and stale draft dates; reran PHP, JavaScript, Chromium mock editor, and archive integrity checks.
- Live site scheduling and WP-Cron remain deployment acceptance tests and were not executed in this build environment.

## 1.0.0-rc.5 (2026-11-17)

- Enabled all compatible custom post types by default, including editor-facing Articles, News and Reviews; administrators can opt into a restricted allowlist in settings. This also applies on upgrades from older RC defaults.
- Fixed Gutenberg and Classic Editor date-picker replacement for **published and private posts**, which RC4 incorrectly left on the native control.
- The selected date on an existing published post loads from its saved `date_gmt`, including WordPress REST dates that omit a trailing `Z`.
- Allows an editor to change the existing publication date to another past date. Future dates remain deliberately blocked for published/private posts to avoid inadvertently taking a live story offline.
- Preserves the exact selected UTC instant in the REST handoff for both scheduled posts and existing publication-date edits.
- Fixed a browser event race where field blur could disable the Apply button before its click registered.
- Reduced the compact picker width from 400 px to 340 px and the advanced two-column maximum from 760 px to 640 px. Tightened calendar and footer spacing to align with core WordPress sizing.
- Added automated published-post, fixed-offset, compact-width, and advanced-width regression assertions.

## 1.0.0-rc.4 (2026-11-17)

- Redesigned the Publish popover to closely follow WordPress's original compact scheduling picker: **TIME** first, discreet 12/24-hour control, **DATE** fields (day/month/year), and a compact calendar.
- Replaced the confusing **Scheduling timezone** presentation with **Enter time in**, clearly labelling the WordPress website timezone or fixed UTC offset.
- Replaced the bulky default two-card conversion section with a single concise **Website publishes** line, displayed only when the editor chooses a timezone other than the site timezone.
- Moved all full conversion details, timezone search, favourite zones, conversion policy and fixed-offset diagnostics into in-place **Advanced options**.
- Removed the persistent explanatory header, redundant large preview cards in the compact view, and redundant Reset/format labels.
- Added separate native-looking day/month/year inputs, with impossible calendar dates rejected and a selected day kept in sync with the calendar.
- Preserved Gutenberg/Classic Editor entry points, timezone conversion and exact UTC handoff from RC2.
- Added browser assertions for the compact/advanced presentation, site-UTC fixed offsets, date-field validation and responsive positioning.

## 1.0.0-rc.2 (2026-11-17)

- **Replaced the primary Gutenberg Publish date popup** by intercepting its existing rendered scheduling toggle. A normal click now opens Smart Schedule at that row, without adding a redundant document sidebar panel.
- Added a compact, Gutenberg-styled popover with calendar, direct date field, time, clock-format switch, timezone selector and website conversion.
- Added the **Advanced options** button **inside that popover**. It expands the same popover to show timezone search, favourites, UTC details and timezone-change policy, and collapses via **Fewer options**.
- Reworked Classic Editor integration: intercept its real `.edit-timestamp[href="#edit_timestamp"]` link; removed redundant Publish metabox Smart Schedule widget.
- Added outside-click, Escape, keyboard-focus restore and responsive popover positioning.
- Added Gutenberg and Classic Editor mocked Chromium integration tests and visual screenshots, without localhost navigation.
- Updated capability checks for custom post types with non-default edit capabilities.
- Avoided dispatching a new editor edit immediately after a successful schedule save (which could re-mark the article dirty).
- Kept native WordPress scheduling for published/private posts and as a compatibility fallback if the editor markup changes.

## 1.0.0-rc.1 (2026-11-17)

- Initial standalone Gutenberg scheduling panel and modal, Classic Editor supplemental control, timezone and DST conversion engine, per-editor preferences, UTC intent handoff, settings and diagnostics.
