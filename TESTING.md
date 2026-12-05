# Smart Schedule 1.5.0: Release verification

**Required before publishing on production:** Run these checks on a staging copy of your WordPress installation. The headless browser tests simulate the WordPress editor; the live integration test (`tests/test-integration.php`) exercises the real REST and cron-scheduling path on the installed site, but **timed end-to-end publication still needs the staging checklist below**.

## Staging acceptance checklist

- [ ] Upgrade from 1.4.0 to `1.5.0`; confirm WordPress reports **Smart Schedule 1.5.0** as active and existing settings/favourites remain.
- [ ] Backdating: on a new draft pick a date last month, **Apply**, then **Publish**; confirm the post is published with that date (front end and post list). Repeat with **Save draft** first, reopen the picker and confirm it still shows the backdate. On a scheduled post pick a past date and **Update**; confirm it publishes immediately with the past date.
- [ ] Open **Settings → Smart Schedule**: confirm **Publish missed scheduled posts and repair lost publishing cron events** is checked, the diagnostics show a **Next cron check**, and **Run check now** completes with a notice.
- [ ] Schedule a test post, delete its `publish_future_post` event (for example with WP Crontrol), and confirm diagnostics list it as missing its event, then that the watchdog restores it within five minutes.
- [ ] Confirm **Settings → General → Timezone** matches the intended website timezone, preferably a named IANA region such as America/Toronto.
- [ ] Open a new draft in Gutenberg: click the existing **Publish / Immediately** control. The compact Smart Schedule picker opens instead of the native picker and is approximately 340 px wide.
- [ ] Confirm the picker opens in the website timezone for new **and** returning editors (even if a different timezone was used previously). Confirm returning editors retain their 12/24-hour clock preference and favourites. Choose another timezone, apply, close and reopen: the picker must be back on the website timezone.
- [ ] For an old draft with a past date, the picker should start with an eligible future time instead of a past-time warning.
- [ ] Change between **12-hour** and **24-hour** display; verify the exact scheduled UTC instant does not change.
- [ ] Open **Advanced options** inside the popup: at desktop width it expands sideways to approximately 640 px, showing favourites, search, timezone switching policies and converted times. Test a narrow screen too.
- [ ] Select **2026-11-20, 9:30 a.m. America/Los_Angeles** on a Toronto website. Preview should show **12:30 p.m. Toronto** and **17:30 UTC**.
- [ ] Select **Keep the publishing moment**, change the timezone to Toronto, verify the UTC publishing instant stays the same. Then test **Keep the entered clock time** and verify UTC changes as expected.
- [ ] Apply a valid future time, click WordPress **Schedule**, reload and verify the post remains **Scheduled** with the correct local date and UTC date. Inspect `post_date`, `post_date_gmt` and the `publish_future_post` cron event where possible.
- [ ] Reschedule a future post, save, reload and confirm its new UTC timestamp persists. Check its cron event also changed.
- [ ] Create a test post scheduled 3–5 minutes into the future, then confirm WP-Cron actually publishes it at the expected moment. Verify the public URL and log publication time.
- [ ] Edit a **Published** post: Smart Schedule should open with its saved date; update to another past date, click **Apply date** and **Update**, then reload and confirm it persisted. A future date should be rejected without changing status.
- [ ] **Now** in Gutenberg, on a published post dated in the past (for example last year): open the Publish date control and click **Now** in the picker header. The picker closes, a notice says the date was reset, and the Publish row reads **Immediately**. Click **Update**, reload, and confirm the publication date is the time you saved and the post is still published.
- [ ] Schedule a post for later, then click **Now**: the button changes from **Schedule** to **Publish**, and saving publishes the post immediately. Reopen the picker before saving and confirm it shows the present time.
- [ ] Apply a schedule with the picker, then click **Now** before saving. **Update** must succeed rather than report a date mismatch.
- [ ] Classic Editor: on a published post, click **Now**. The Publish box shows the current date and time, and **Update** saves it.
- [ ] Repeat on a Private post, and on News, Articles and Reviews custom post types with suitable REST settings.
- [ ] Verify the Classic Editor Publish timestamp Edit link, native timestamp staging, Update, reload and resulting publish date.
- [ ] Test the spring DST gap (Toronto: **2027-03-14 at 2:30 a.m.**, nonexistent) and fall DST overlap (**2027-11-07 at 1:30 a.m.**, choose first or second occurrence). Verify each permitted occurrence saves the correct UTC instant in Gutenberg.
- [ ] Test invalid dates, missing times, keyboard Tab/Escape, outside click, narrow-screen scroll, and screen reader labels where available.
- [ ] Calendar: click **Today** and confirm it selects the current day in the website timezone (test in the evening, when the UTC date is already tomorrow), then use arrow keys/Home/End/PageUp/PageDown to move between days and months.
- [ ] Simulate a REST outage when opening the picker (e.g. temporarily block `/wp-json/smart-schedule/v1/format`): it should initialize locally with an offline-preview notice, and Apply should still validate on the server.
- [ ] Confirm a direct REST update of a published post with a future `smart_schedule_utc_intent` is rejected with `smart_schedule_published_future` (the integration test covers this automatically).
- [ ] Disable the plugin: the native picker returns, and saved scheduled posts still publish normally.
- [ ] Test alongside your editorial plugins that alter the Gutenberg sidebar or publication fields; watch for JavaScript console or REST errors.

## Automated regression commands

Run in the extracted plugin root. Python tests require Playwright (`pip install playwright && playwright install chromium`); they use the bundled Chromium unless `SMART_SCHEDULE_CHROMIUM` points at another executable. Screenshots go to a temp directory printed at the end of the run.

```bash
php -l smart-schedule.php
php -l includes/class-smart-schedule.php
php -l includes/class-smart-schedule-time.php
php -l uninstall.php
node --check assets/scheduler.js
node --check assets/editor.js
node --check assets/classic.js
php tests/test-time.php
php tests/test-rest-intent.php
php tests/test-post-types.php
php tests/test-preferences.php
python tests/test-browser.py
python tests/test-classic-browser.py
```

### Live WordPress integration test

```bash
php tests/test-integration.php
```

- CLI only. Loads `wp-load.php` from the surrounding WordPress install and runs **real REST requests** as an administrator: conversion, permission rejection, exact-UTC scheduling, `publish_future_post` cron creation, date-mismatch 409, the published-future guard, backdating, year bounds, and both DST fold occurrences (when the site timezone has an upcoming fold).
- Creates temporary posts titled `[Smart Schedule Test] …` and deletes them in a `finally` block, even on failure. It does not wait for or trigger actual publication.
- Requires a PHP binary with the `mysqli` extension. On Laragon, the system `php` may lack it — use the PHP build shipped with Laragon, e.g. `C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe tests/test-integration.php`.
- Skips with a message (exit 0) when WordPress or the plugin is not present/active.

### Live watchdog test

```bash
php tests/test-watchdog.php
```

- Simulates a lost publishing event, a late event, a post missed by five minutes and one missed by three days, then checks the watchdog repairs them correctly (the three-day one only on a manual run). Also checks idempotency, the run lock, and empty cron-slot pruning. Creates and deletes its own posts. Use the Laragon PHP build, as for the integration test.

### Translation template

```bash
php tests/make-pot.php
```

Regenerates `languages/smart-schedule.pot` from the PHP and JS sources.

## Release acceptance

Unit, mocked-editor, and live REST/cron integration tests pass in the development environment. Before enabling on a live editorial workflow, record an actual WordPress save/reload, the UTC result, and a test post **publishing at its scheduled time** via WP-Cron on staging.
