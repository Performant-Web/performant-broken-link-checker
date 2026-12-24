# SPEC: Performant Broken Link Checker

| Field | Value |
| --- | --- |
| Slug | `performant-broken-link-checker` (free on WordPress.org when checked 2026-12-06; recheck before the repo is created) |
| Status | approved (Mike, 2026-12-16, planning chat: 17:58 "all approved"; 18:36 the parity decisions in §11) |
| Category | site-health-performance |
| Last updated | 2026-12-16 |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-broken-link-checker.md` |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perflinks_` (options, hooks, tables); REST `performant-links/v1`; namespace `Performant\BrokenLinkChecker` |

## 1. One-liner
Finds the links that are really broken. No false alarms, no database strain, no account or credit card.

## 2. Who has the problem
Site owners, editors and agencies with years of posts whose outbound links have rotted, and whose internal links broke when pages were renamed or deleted. They want a short, true list they can fix in minutes, on shared hosting, without the checker itself slowing or breaking the site.

## 3. The pains we fix (209 low-star reviews across the top plugins; shares overlap)
- **P1 Crashes and wrong results (71%):** "My database crashed"; "Many reported broken links are… not broken". The checker loads the site, fills tables without limit, and calls a link broken when the other site only refused a robot.
- **P2 Billing (17%):** "Not used CC required": an account or a card to run a scan.
- **P3 Got worse (11%):** "Good plugin gone bad": a simple tool turned into a dashboard for something else.

## 4. Competitors and our angle
Broken Link Checker (500,000+, 3.8★, 29% of ratings are 1–2★) and Broken Link Checker by AIOSEO (200,000+, 3.8★, 27%) lead a market of 709,000+ installs across 7 plugins. Both are rated well below most leaders in our catalogue. **Our angle:** a checker that tells the truth. A link is called broken only after repeated failures; a site that blocks robots is "could not verify", never "broken"; scanning is batched and capped so it cannot hurt the site; no account, no card, no cloud.

### Parity with the closest competitor's free version

Read from its wordpress.org page on 2026-12-16 (the description only; the plugin was not installed). **v0.1** rows must each be covered by an issue; **later** rows are not built before the first release; **decide** rows are Mike's (design-guidance 1 and 2: parity where people expect it, and a free version more generous than theirs).

Against **Broken Link Checker** (WPMU DEV), local engine, free:

| Their free version | Ours | Where |
| --- | --- | --- |
| Scans posts, pages, custom post types | v0.1 | F1 |
| Scans comments and custom fields | later | first after v0.1; §6 "Not in v0.1" |
| Finds broken images | v0.1 | F1 (`<img src>`) |
| Finds removed embedded videos | later | needs each provider's own check |
| Edit a link, unlink, ignore | v0.1 | F5, F6 |
| Checks links by itself, on a timer | v0.1: once a week | F9, Decision 8 |
| Email and dashboard notice of new broken links | v0.1: one email, off until the owner switches it on; no dashboard notice (STANDARDS N1) | F9, Decision 8 |
| Search and filter by URL and link text | v0.1 | F4 |
| Exclude post types, categories, domains | v0.1 for domains and URLs (F6) and post types (filter); categories later | F6, §7 |
| Multisite | v0.1, each site scans itself | §9 |
| Bulk fix | v0.1: recheck, unlink and ignore for the ticked rows; bulk edit of URLs is a Pro candidate | F5, Decision 9 |
| Cloud engine, needs their account | never in free | Must never 7 |

## 5. Must never
1. **Call a link broken after one failed check.** External links: "Broken" needs three failed checks spread over at least 24 hours (Decision 1). Before that the row says "Failed once" or "Failed twice". An internal link whose target no longer exists is broken at once, because that is known without the network.
2. **Call a link broken because the other site refused a robot.** 401, 403, 429, 999, a challenge page, a TLS error or a timeout is "Could not verify", shown in its own tab with the reason in plain words, never counted as broken.
3. **Change content without an explicit action on that link.** Every edit or unlink creates a post revision, so it can be undone. No automatic fixing, ever.
4. **Do unbounded work** (STANDARDS N8). Link discovery and checking run only in the job runner, in time-limited batches; never in a page load or in the save request beyond extracting that post's links. Both tables have row caps (Decision 3).
5. **Hammer a host or the site itself.** One request at a time per host, at least one second apart (Decision 2); internal links are resolved in PHP, without an HTTP request to our own site.
6. **Fetch what it should not** (SSRF). Only `http` and `https`, only through `wp_safe_remote_*`, never a private or reserved address, at most 5 redirects, no cookies or credentials sent, response body capped at 64 KB.
7. **Contact anything outside a scan** (one the owner started, or the weekly one they can switch off) and that scan's rechecks. No account, no card, no hosted service in the free plugin.

## 6. Scope
**Free (v0.1):**
- **F1 Find links.** `<a href>` and `<img src>` in the content of published posts, pages and public custom post types, and custom links in navigation menus. A post's links are re-read when it is saved (no HTTP then). Each link is stored once, with every place it appears (post, link text).
- **F2 Scan now.** One button on the plugin's screen starts a scan: progress (checked of total), Cancel, and it resumes after a failed batch. `HEAD` first; `GET` when the server answers 405, 501 or 403 to `HEAD`; 10-second timeout; redirects followed and the final URL kept. Links that failed are rechecked by the job runner after 1 hour and after 24 hours (this is accuracy, not a schedule: scheduled scans are Pro).
- **F3 Classify.** OK; Redirected (permanent, with the final URL offered); Failed once / Failed twice; Broken (404, 410, DNS failure or connection refused, after F2's rechecks; or an internal target that is gone); Server error (5xx, after rechecks); Could not verify (Must never 2), each with the reason in plain words and the code.
- **F4 Results.** Tools → Broken Links, one screen: tabs by status with counts, newest failures first; each row shows the URL, the status and reason, where it appears (post titles and the link text), when it first failed and how often it was checked; search, and a filter by post type. Empty state: "No broken links found in the last scan" with the scan's date.
- **F5 Fix.** Edit URL (in every post that has it), Unlink (keep the text), Update to the final URL (for a permanent redirect), Recheck, and Not broken (ignore this URL). Edits go through the HTML tag processor on `post_content`, keep blocks valid, and create a revision. Recheck, Unlink and Not broken also work on the ticked rows as bulk actions.
- **F6 Ignore list.** URLs and hosts never checked; "Not broken" adds to it; editable on the screen. Stored in `perflinks_ignore` (not autoloaded), at most 1,000 URLs and 1,000 hosts. A host covers its subdomains; a URL is normalised as the scan stores it. Adding or removing an entry sets each covered link's `ignored` column; the scan and rechecks skip, and mark, a link an entry covers without a request. The screen's last tab, Ignored, lists the entries (Links and Sites) with Remove, and has one Add field (Link or Site).
- **F7 WP-CLI.** `wp performant-links scan`, `wp performant-links list --status=<status> --format=table|json|csv`.
- **F8 Status and support.** A status line (last scan, links, broken, could not verify, rows against the cap) and the Copy diagnostics block (CORE C8), also in Site Health → Info. The block ends with a `Log` section: the event log's newest 20 lines (`<time> UTC  <type>  <code>  <ms> ms  <note>`; a request says `internal` or `external`, never the other site's host).
- **F9 Weekly check, and one email if you want it.** Once a week the job runner starts the same scan as F2. When a scan (automatic or manual) confirms broken links that were not broken before, and the owner has switched the email on, one email lists them, with a link to the screen: never one email per link, never more than one per scan, sent through `wp_mail`. The email is **off** until the owner ticks "Email me about new broken links", which sits beside the Scan now button with its address (editable, `admin_email` by default), so it is seen before the first scan and at every visit. Two switches: automatic weekly scan (on), email me (off). They are stored in one option, `perflinks_settings` (not autoloaded), with the address stored as empty when it is the site's `admin_email`, so a later change of that address is followed. The weekly scan is a recurring WP-Cron event `perflinks_weekly_scan` on WordPress's `weekly` recurrence, first due a week after it is scheduled (at activation, for a new site of the network, or when the switch is turned on), so activation contacts no site; turning the switch off or deactivating removes it. It starts the scan with trigger `weekly`, and does nothing while a scan runs. Below the controls, "Next automatic scan: <date>" while the switch is on.

**Pro (later, candidates):** choosing the schedule (daily, or after every publish), digests to other people and by post author, bulk find-and-replace of URLs, history of a link's checks, a network view on multisite, CSV export, an optional hosted scan worker.

**Not in v0.1, and why:** links in widgets, template parts, comments and custom fields (each is a new place to read and to edit safely; add from support requests); adding redirects (that is a redirect manager, another product).

## 7. Design
- **Tables.** `{prefix}perflinks_links`: id, url_hash (unique), url, host, kind (internal, external), status, http_code, reason, fail_count, first_failed, last_checked, next_check, final_url, ignored. Indexes on (status, last_checked), (next_check), (host). `{prefix}perflinks_places`: link_id, object_type, object_id, field, link_text (200 characters). Indexes on (link_id), (object_type, object_id), (object_type, object_id, link_id; covers the post-type filter). No per-link rows in `wp_options` or post meta.
- **Components** (one class each): `Extractor` (links from HTML), `Places` (a post's places, rewritten on save), `Scanner` (the scan as a job: queue, progress, cancel), `Checker` (one URL: HEAD, GET, redirects, limits), `InternalResolver` (internal URL to post, term or file, without HTTP), `Classifier` (response to status and reason), `HostThrottle`, `Rechecks` (a link's status after each check; the `rechecks` job, started by one single event `perflinks_rechecks_due` at the earliest `next_check`, never while a scan runs), `Editor` (edit and unlink with a revision), `IgnoreList`, `Admin\LinksScreen` (the Tools → Broken Links menu entry, the page and its notices), `Admin\LinksTable` (the screen's rows: a `WP_List_Table` with the tabs, search, post-type filter and paging), `Admin\LinkCells` (the results table's cells as escaped HTML: status and reason, places with "and N more", dates in the site's format), `Admin\LinkActions` (the row and bulk actions: Edit URL, Unlink, Update to the final URL, Recheck and Not broken, handled on the screen's load with a capability and nonce check, then a redirect back to the same tab, search and page), `Admin\LinkActionPages` (the Edit URL and Unlink pages that name the posts a change will touch, and the notice with the count and each skipped post), `Admin\ScanControls` (Scan now and Cancel as plain forms to `admin-post.php`, F9's settings form beside them, the `GET performant-links/v1/scan` progress route, and `assets/js/scan-progress.js`, which polls it every 5 seconds while a scan runs, on the screen only), `Admin\Status` (the status line under the title, the cap warnings, and the Copy diagnostics box with `assets/js/copy-diagnostics.js`, on the screen only), `Diagnostics` (CORE C8: the facts and the plain-text block, nothing personal), `SiteHealth` (the same facts as a Site Health → Info section, from `Diagnostics`), `Cli`, `Notifier` (F9's one email about newly broken links: `Rechecks` adds a link to option `perflinks_new_broken` when it turns `broken`, at most 500 ids then a counter; when a scan or the `rechecks` job ends and no link is `failed_once` or `failed_twice`, the links still broken go in one `wp_mail` if the switch is on, and the list is emptied; a failed send keeps it with the error for the next time), `Settings` (F9's switches and address, and Keep data (§10), one option), `WeeklyScan` (the weekly event `perflinks_weekly_scan`, which starts the scan), `Lifecycle` (activation, deactivation and uninstall; creates and versions the two tables per site, and on uninstall removes them, every `perflinks_` option, transient and event per site unless that site's Keep data is ticked), `Links` (the one class that reads and writes both tables and knows the caps), `Jobs` (CORE C5, the job runner, built here until a shared core exists: WP-Cron single events `perflinks_job_<name>`, one option per job with state, progress and lock, batches of at most `time_limit` seconds, a watchdog event due once a batch's lock is stale so a batch that dies is resumed and counts as a failure, three failed batches in a row stop a job; deactivation unschedules every job event and keeps state), `EventLog` (CORE C6: the newest 200 events, one option `perflinks_log`, autoload off; one `request` entry per check with the host, final code, time and method or error, and one `job` entry when a job finishes, is cancelled or a batch fails, with query strings removed; entries are buffered and written once at shutdown, and no hook is added on a request that logs nothing); C7 (safe HTTP), C8.
- **Requests.** User agent `Mozilla/5.0 (compatible; PerformantLinkChecker/<version>)`, without the site's address (Decision 4). Every request is logged to the event log by host, code and time, never the full URL's query string.
- **Caps.** 50,000 links and 200,000 places (Decision 3); at the cap the scan stops finding new links and the status line says so, with the fix (raise the cap with a filter, or ignore hosts).
- **Settings.** The ignore list, F9's two switches, and Keep data (SPEC §10); nothing else in v0.1 (design-guidance 13). Filters for developers: `perflinks_post_types`, `perflinks_timeout`, `perflinks_host_delay`, `perflinks_max_links`, `perflinks_max_places`, `perflinks_link_kind` (the kind, internal or external, of a URL; the link lab uses it so its own host is checked over HTTP).

## 8. Performance budget
- Front-end page loads and admin screens other than ours: +0 queries, 0 bytes of our code (PR gate).
- Saving a post: reading its links adds at most 3 queries and no HTTP request (a test counts them); time is recorded, judged nightly.
- A scan batch: at most 25 links or 20 seconds, whichever comes first; one request per host at a time, 1 second apart.
- Our screen with 10,000 links: 6 queries or fewer and under 300 ms server time; with the cap of 50,000 (large fixture) under 600 ms.

## 9. Compatibility and tests
- WordPress oldest-supported, most-common and newest; multisite (each site scans itself); block and classic editors; alongside Elementor, Yoast SEO, LiteSpeed Cache and Classic Editor (factory conflict set).
- **The link lab.** The sandbox has no network, so every HTTP test checks links on the dev site itself: a dev-only mu-plugin answers at fixed paths with 200, 301 to 200, 302, 404, 410, 500, 403, 429, a 15-second delay, 405 to `HEAD` then 200 to `GET`, and "fails once, then 200". `wp_safe_remote_*` allows the site's own host. Unit tests use `pre_http_request`.
- PHPUnit: extraction (blocks, classic HTML, images, menus, relative and protocol-relative URLs, mailto and tel skipped), classification of every lab response, three-failures rule and its timing, internal resolution (trashed post, renamed slug, missing file), throttle, caps, SSRF refusals (private addresses, other schemes), editor (edit, unlink, redirect update; block markup still valid; a revision exists), ignore list.
- Playwright: Scan now on a post with one link of each kind → the right tab for each; a "fails once" link never appears as Broken; Edit URL and Unlink change the post and leave a revision; Cancel; the org pain suite (no nags, one menu, +0 on the front end).
- Large fixture: 50,000 links; screen and a scan batch within §8. The seeding script is `tests/fixtures/large-links.php`; `tests/phpunit/LargeFixtureTest.php` runs against it when `PERFLINKS_LARGE_FIXTURE=1` (the nightly job) and skips otherwise.

## 10. Privacy, security, install
- **Outside connections:** the sites your content links to, only during a scan (yours, or the weekly one) and its two rechecks. The email in F9 is your site's own mail to you. Readme "External services" says exactly that, and that nothing is sent to us. The request carries no site address, cookies or visitor data.
- No personal data stored. Capability `manage_options` for the screen and every action (filterable); nonces on every action.
- Deactivate stops jobs and keeps data. Uninstall drops both tables, the options and scheduled jobs, unless "Keep data" is ticked.

## 11. Decisions for Mike (the lead's recommendations; approving the PR accepts them)
1. **Broken means three failed checks over at least 24 hours** (first check, +1 hour, +24 hours), for external links.
2. **One request at a time per host, one second apart**, and a 10-second timeout.
3. **Caps: 50,000 links and 200,000 places**, raised by filter.
4. **The user agent does not carry the site's address** (WordPress's default does). Some hosts may block an unknown agent more often; those show as "Could not verify", which is the honest answer.
5. **Fixes are free, one link or many; choosing the schedule is Pro** (changed 12-16 by Decisions 8 and 9).
6. **Menu:** Tools → Broken Links.
7. **Name and slug:** "Performant Broken Link Checker", `performant-broken-link-checker`.
8. **A weekly automatic scan and one email, free** (Mike, 12-16 18:36: "Yes I accept those recommendations as they more closely align with our brand and strategy"). The leader's free local engine checks links by itself and emails the owner. Free: one automatic scan a week, and when it finds new broken links, one email to the site admin through the site's own mail, off until the owner ticks a box beside Scan now (changed the same day, 20:34: "Sure broken link checker and all plugins, emails off by default, but easy to find and turn on"; factory DECISIONS row 116). The weekly scan stays on and can be switched off. Pro: choosing the schedule, digests to other people, history, export and the network view.
9. **Bulk recheck, unlink and ignore are free** (the lead, on Mike's 18:36 invitation to move similar lines: "open to any other similar modifications to make sure the Free / Pro line is drawn in the correct place"). Ticking several rows and acting on them is basic list behaviour, and the leader offers bulk fixing; charging for it would hold a basic feature hostage (design-guidance 3). Pro keeps bulk find-and-replace of URLs across the site.
