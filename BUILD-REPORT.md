# Smart Schedule 1.5.0: QA report

**Build date:** 2026-12-04  
**Origin:** 1.4.0 plus backdating for every post status.

## 1.5.0 change

Backdating no longer requires an already published post. `apply_utc_intent` accepts a past instant for any status and refuses only a future instant inside the minimum lead time; the published-to-future safeguard is unchanged. The picker allows Apply for past dates, explains the outcome (draft keeps the date until Publish; scheduled post publishes on save), and keeps a draft's deliberately set date when reopened.

Verified in this environment: PHP and JavaScript syntax checks; 21/21 timezone assertions; REST intent simulation with the new backdating and lead-window cases; post-type and preference simulations; both Chromium suites, including the new backdating flows; **35/35** live WordPress integration assertions (draft backdate saved and published with its exact date, scheduled post backdated and published immediately with no leftover event, new post published with a backdate, lead-window rejection); **24/24** watchdog assertions.

Not verified here: the backdating flow in the real Gutenberg and Classic admin screens beyond the mocked harness and live REST requests.

## 1.4.0 change

Reliability release. A new watchdog publishes scheduled posts whose `publish_future_post` cron event was lost or never fired (through core's `check_and_publish_future_post()`, after a 60-second grace period), restores missing or late publishing events, and prunes empty cron-array slots. It runs from its own five-minute cron event and from a throttled shutdown fallback, behind an atomic database lock. Posts missed by more than 48 hours are held for a manual **Run check now**. Diagnostics were rebuilt around it (cron backlog, missed posts, posts without events, repair log). Gutenberg now warns instead of reporting a verified save when a future date is saved with **Save draft**. The timezone allowlist lookup is now a per-request hash set.

Verified in this environment (Laragon, PHP 8.3 with mysqli):

- PHP syntax checks on all plugin files; JavaScript syntax checks on all three scripts.
- **21/21** timezone assertions; REST intent, post-type and preference simulations.
- Both Chromium mocked-editor suites, including the new draft-save warning assertion.
- **28/28** live WordPress integration assertions (unchanged).
- **24/24** new live watchdog assertions (`tests/test-watchdog.php`): lost event restored at the exact post time, late event corrected, post missed by five minutes published with its scheduled date kept, post missed by three days held back then published by a manual run, idempotent rerun, lock refusal and expired-lock takeover, lock release, next check pulled forward by a new schedule, empty cron slot pruning, recurring event registered.
- Settings page rendered through PHP with no errors from plugin code.

Not verified here: the watchdog acting on a real production backlog, and the shutdown fallback under live traffic with full-page caching.

## 1.3.0 change

The picker header gains a **Now** control in the position of the native publish popover's. It resets a post's date to the present: on a published post with any past date (for example a year ago) WordPress stamps the real save time when the editor clicks Update; on a scheduled or draft post it returns to Immediately. Gutenberg sends WordPress the same null-date edit as the native control and clears any UTC intent staged by an earlier Apply in the same edit (a stale intent is rejected as a date mismatch). Classic Editor fills the native timestamp fields with the current website time. The current time is read from the server clock through the new `now` flag on `/format`. The calendar Today button now selects the current day in the selected timezone instead of the UTC calendar day.

Regression coverage added: Now on a published post (null date, stale-intent clear, notice, focus restore, reopen on the present), Now on a scheduled post, Now during a REST outage, the Today fix with the UTC day already rolled over, Classic Now, the null-date passthrough in the REST intent simulation, and live REST checks of `/format?now` and of the null-date reset on published, scheduled and draft posts. Both browser suites now freeze the browser clock on the build date: the scenario dates were pinned to November 2026 and the unmodified 1.2.0 suites failed once those dates had passed.

## 1.2.0 change

The "Time shown in" selector always opens in the website timezone; other timezones appear only by explicit selection and reset on reopen. Remembered timezone preferences and the `default_zone` setting no longer affect the initial display (setting removed, upgrade routine cleans stored options). Re-verified: 21/21 timezone assertions, intent/post-type/preference simulations (including the new site-default and legacy-`default_zone` cases), both Chromium suites (site-zone default, conversion after selection, reset-on-reopen), and **16/16 live WordPress integration assertions**.

## 1.1.0 audit findings implemented

1. **P1 — server-side published→future guard** in `apply_utc_intent` (was client-only; verified bypassable before the fix). Explicit draft/pending demotion in the same request remains allowed.
2. **P2 — `from_utc` year bounds** (1970–2100), matching `candidates()`; year-0000/9999 intents rejected.
3. **P2 — Classic Editor live post status** read from the form; `edit_date` set before the native save click.
4. **P2 — REST-outage fallback** for the picker's initial time (local `Intl` conversion + offline notice; Apply re-validates server-side).
5. **P2 — save-verification flow test coverage** (previously untested: mock store now simulates saving→saved transitions).
6. **P3 — lead-time floor** respects configured `lead_minutes`; **Today** button + calendar arrow-key navigation; inline popover made non-modal; single-instance dialog guard; debounced timezone search; nonce middleware no longer stacks; CSS consolidated; REST registration gated on enabled/allowlist; versioned upgrade routine; full i18n (PHP + JS + POT); `Tested up to` / `Update URI` headers; Gutenberg toggle-missing warning; settings diagnostics cached; favourites error message corrected; uninstall cleans new options.

## Verified in this environment (Windows, Laragon)

- PHP syntax checks on all plugin files (PHP 8.5 CLI).
- JavaScript syntax checks on all three plugin scripts.
- **21/21** PHP timezone assertions, including new year-bound rejections.
- PHP REST UTC-intent simulation: DST folds, date-mismatch guard, published/private backdating, draft past rejection, **published-future rejection for null/future/publish/private statuses, and explicit draft demotion allowed**.
- PHP post-type and editor-preference simulations.
- Chromium mocked Gutenberg: all 1.0.0 assertions plus **calendar Today/arrow keys, save verification (match + mismatch), native-edit intent clearing, lead-time floor, REST fallback with server-validated Apply**, plus **Now on a published post (null date staged, earlier UTC intent cleared in the same edit, notice, focus restore), reopen on the present, Now on a scheduled post, Now during a REST outage, and Today selecting the website-timezone day when the UTC day has already rolled over**.
- Chromium mocked Classic Editor: timestamp replacement, published date edit, **live post-status detection (stale page-load draft vs form publish)**, and **Now filling the native timestamp fields with the current website time**.
- **Live WordPress integration test: 28/28 assertions passed** against the actual install (PHP 8.3 with mysqli), including real REST scheduling, exact `post_date_gmt`, `publish_future_post` cron event creation, 409 mismatch, published-future guard, backdating, year-9999 rejection, **both DST fold occurrences** saved with exact UTC, the `/format?now` server clock (permission, minute precision, never in the future), and the native null-date **Now** reset on published, scheduled and draft posts, including the 409 rejection of a stale UTC intent. Temporary posts created and deleted automatically.

## Not verified here

- Timed end-to-end publication (waiting for WP-Cron to fire at the scheduled moment).
- Real Gutenberg/Classic admin DOM beyond the mocked harness (staging checklist in TESTING.md). This includes the **Now** control, which was verified against the mocked harness and through live REST requests only.
- Interactions with all installed editorial plugins or live custom post type configurations.
- Accessibility verification with assistive technologies.
- Translation accuracy (template generated; no translations bundled).

## Integration considerations

WordPress has no public API for swapping the Publish date dropdown. The Gutenberg control is intercepted through its current DOM class with a native fallback **and a visible warning if the markup disappears**. Core WordPress continues to publish scheduled posts; external cron is required if internal WP-Cron is disabled.

`TESTING.md` provides the staged deployment acceptance checklist and all automated commands, including the live integration test.