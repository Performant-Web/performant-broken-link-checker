# SPEC: Performant Broken Link Checker

| Field | Value |
| --- | --- |
| Slug | `performant-broken-link-checker` (free on WordPress.org when checked 2026-12-06; recheck before the repo is created) |
| Status | approved (Mike, 2026-12-16, planning chat: 17:58 "all approved"; 18:36 the parity decisions in §11) |
| Category | site-health-performance |
| Last updated | 2026-12-28 (release check, #165: §6 and §7 now say what ships in 0.1.0; v0.2 added as §12 on 2026-12-25; v0.1 text unchanged except the three "later" cells of the §4 table) |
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
| Scans comments and custom fields | v0.2 (was later): found and shown, not edited | F10 |
| Finds broken images | v0.1 | F1 (`<img src>`) |
| Finds removed embedded videos | v0.2 (was later): embeds are found and checked as links; no provider's own check | F12, §12 Open questions |
| Edit a link, unlink, ignore | v0.1 | F5, F6 |
| Checks links by itself, on a timer | v0.1: once a week | F9, Decision 8 |
| Email and dashboard notice of new broken links | v0.1: one email, off until the owner switches it on; no dashboard notice (STANDARDS N1) | F9, Decision 8 |
| Search and filter by URL and link text | v0.1 | F4 |
| Exclude post types, categories, domains | v0.1 for domains and URLs (F6) and post types (filter); categories v0.2 | F6, §7, F13 |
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

**Not in v0.1, and why:** links in widgets, template parts, comments and custom fields were first left out of v0.1 for being new places to read and to edit safely. They are v0.2 (F10, F11, §12) and ship in 0.1.0 as read-only places. **Not in v0.1 or v0.2:** adding redirects (that is a redirect manager, another product).

## 7. Design
- **Tables.** `{prefix}perflinks_links`: id, url_hash (unique), url, host, kind (internal, external), status, http_code, reason, fail_count, first_failed, last_checked, next_check, final_url, ignored. Indexes on (status, last_checked), (next_check), (host). `{prefix}perflinks_places`: link_id, object_type, object_id, field, link_text (200 characters). Indexes on (link_id), (object_type, object_id), (object_type, object_id, link_id; covers the post-type filter). No per-link rows in `wp_options` or post meta.
- **Components** (one class each): `Extractor` (links from HTML), `Places` (a post's places, rewritten on save), `Scanner` (the scan as a job: queue, progress, cancel), `Checker` (one URL: HEAD, GET, redirects, limits), `InternalResolver` (internal URL to post, term or file, without HTTP), `Classifier` (response to status and reason), `HostThrottle`, `Rechecks` (a link's status after each check; the `rechecks` job, started by one single event `perflinks_rechecks_due` at the earliest `next_check`, never while a scan runs), `Editor` (edit and unlink with a revision), `IgnoreList`, `Admin\LinksScreen` (the Tools → Broken Links menu entry, the page and its notices), `Admin\LinksTable` (the screen's rows: a `WP_List_Table` with the tabs, search, post-type filter and paging), `Admin\LinkCells` (the results table's cells as escaped HTML: status and reason, places with "and N more", dates in the site's format), `Admin\LinkActions` (the row and bulk actions: Edit URL, Unlink, Update to the final URL, Recheck and Not broken, handled on the screen's load with a capability and nonce check, then a redirect back to the same tab, search and page), `Admin\LinkActionPages` (the Edit URL and Unlink pages that name the posts a change will touch, and the notice with the count and each skipped post), `Admin\ScanControls` (Scan now and Cancel as plain forms to `admin-post.php`, F9's settings form beside them, the `GET performant-links/v1/scan` progress route, and `assets/js/scan-progress.js`, which polls it every 5 seconds while a scan runs, on the screen only), `Admin\Status` (the status line under the title, the cap warnings, and the Copy diagnostics box with `assets/js/copy-diagnostics.js`, on the screen only), `Diagnostics` (CORE C8: the facts and the plain-text block, nothing personal), `SiteHealth` (the same facts as a Site Health → Info section, from `Diagnostics`), `Cli`, `Notifier` (F9's one email about newly broken links: `Rechecks` adds a link to option `perflinks_new_broken` when it turns `broken`, at most 500 ids then a counter; when a scan or the `rechecks` job ends and no link is `failed_once` or `failed_twice`, the links still broken go in one `wp_mail` if the switch is on, and the list is emptied; a failed send keeps it with the error for the next time), `Settings` (F9's switches and address, and Keep data (§10), one option), `WeeklyScan` (the weekly event `perflinks_weekly_scan`, which starts the scan), `Lifecycle` (activation, deactivation and uninstall; creates and versions the two tables per site, and on uninstall removes them, every `perflinks_` option, transient and event per site unless that site's Keep data is ticked), `Links` (the one class that reads and writes both tables and knows the caps), `Jobs` (CORE C5, the job runner, built here until a shared core exists: WP-Cron single events `perflinks_job_<name>`, one option per job with state, progress and lock, batches of at most `time_limit` seconds, a watchdog event due once a batch's lock is stale so a batch that dies is resumed and counts as a failure, three failed batches in a row stop a job; deactivation unschedules every job event and keeps state), `EventLog` (CORE C6: the newest 200 events, one option `perflinks_log`, autoload off; one `request` entry per check with the host, final code, time and method or error, and one `job` entry when a job finishes, is cancelled or a batch fails, with query strings removed; entries are buffered and written once at shutdown, and no hook is added on a request that logs nothing); C7 (safe HTTP), C8.
- **Requests.** User agent `Mozilla/5.0 (compatible; PerformantLinkChecker/<version>)`, without the site's address (Decision 4). Every request is logged to the event log by host, code and time, never the full URL's query string.
- **Caps.** 50,000 links and 200,000 places (Decision 3); at the cap the scan stops finding new links and the status line says so, with the fix (raise the cap with a filter, or ignore hosts).
- **Settings.** The ignore list, F9's two switches, and Keep data (SPEC §10); nothing else in v0.1 (design-guidance 13). The v0.2 skipped categories (F13) are one more key in the same option. Filters for developers: `perflinks_post_types`, `perflinks_timeout`, `perflinks_host_delay`, `perflinks_max_links`, `perflinks_max_places`, `perflinks_link_kind` (the kind, internal or external, of a URL; the link lab uses it so its own host is checked over HTTP), `perflinks_capability` (SPEC §10), `perflinks_scan_sources` and `perflinks_meta_keys` (§12), `perflinks_cron_disabled` (Site Health). Bootstrap files that are not product components: `Plugin` (wiring), `Requirements` (the minimum PHP and WordPress versions) and `Autoloader`.

## 8. Performance budget
- Front-end page loads and admin screens other than ours: +0 queries, 0 bytes of our code (PR gate).
- Saving a post: reading its links adds at most 3 queries and no HTTP request (a test counts them); time is recorded, judged nightly. Reads of our own options (the F13 category list) are not counted, as on our screen: an object cache holds them, and without one they add one query, so a save is at most 4 counting them.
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

## 12. v0.2 (the **later** list, written as features)

Status: proposed, waits for Mike's `mike-approved` (issue #116; Mike, 2026-12-25 10:50 Toronto: "whatever work needs to get done"). v0.2 issues do not wait for the v0.1 release. Numbers continue F10 to F13; everything here is marked **v0.2**. This section sits after §11 so no v0.1 section is renumbered; where the issue's template names a place that does not exist in this file, the equivalent is: components in §12.1 (as §7 lists v0.1's), states and "Given, when, then" under each feature, tests in §12.6 (as §9), budget in §12.7 (as §8).

**Left out, on purpose:** adding redirects (a redirect manager, another product, §6); every Pro candidate in §6 (they stay in the Pro repo); anything that sends data off the site, adds a dependency or stores personal data (none is needed; the list for Mike is in the PR).

**Shared rules for F10 to F13.**
- **Read-only places.** Must never 3 needs a revision for every change, and comments, custom fields, widgets and template parts have none we can rely on. So v0.2 **finds and shows** links in them but never edits them. A place is read-only when its `object_type` in `{prefix}perflinks_places` is `comment`, `postmeta`, `widget` or `template_part` (no new column, no table migration). Edit URL, Unlink and Update to the final URL are not offered for a read-only place; its row says "Found in a comment (edit it there)" with a link to that item's own edit screen when WordPress has one. Recheck and Not broken work on any link.
- **Mixed links.** A link with both editable and read-only places can be edited; the change touches the editable posts only, and the notice names each read-only place as skipped (the F5 count-and-skipped notice).
- **Permission.** `manage_options` (filterable) and a nonce on everything, as in §10. A request for Edit URL or Unlink aimed at a read-only place is refused with a notice and changes nothing.
- **Where they are read.** Only in the job runner, in the same batches as F2 (Must never 4), after posts, so a cap (§7) is reached by the extra places first. These places are not re-read when saved (no new save-time work); the next scan rewrites them, and a deleted comment or post has its places removed.
- **Results.** F4 gets one more filter beside the post-type filter, "Found in": All, Posts and pages, Comments, Custom fields, Widgets, Template parts. It uses the `(object_type, object_id, link_id)` index. `wp performant-links list` gets `--found-in=<posts|comments|fields|widgets|template-parts>`.
- **Filter for developers:** `perflinks_scan_sources` (the list of enabled places), `perflinks_meta_keys` (F10).

### 12.1 Components added or changed by v0.2 (one class each)
- `Sources` (**v0.2**): the list of places a scan reads (posts, comments, fields, widgets, template parts), their order, and one batch from the next place with work left; runs inside `Scanner`'s existing batch limits.
- `Sources\Comments`, `Sources\Fields`, `Sources\Widgets`, `Sources\TemplateParts` (**v0.2**): each returns a batch of objects with their HTML and a way to name and link to each object; none writes to content.
- `ExcludedCategories` (**v0.2**): the chosen category ids (children included), whether a post is excluded, and removing an excluded post's places.
- Changed: `Extractor` (also reads media tags, F12), `Scanner` (asks `Sources`), `Settings` (adds one key), `Admin\LinksTable` (the Found in filter), `Admin\LinkCells` (the read-only wording), `Admin\LinkActions` and `Admin\LinkActionPages` (skip read-only places), `Admin\ScanControls` (the category list under the switches), `Cli` (`--found-in`), `Diagnostics` (adds the places found per source, counts only), `Lifecycle` (uninstall removes nothing new: v0.2 adds no table, and its one setting lives in `perflinks_settings`).

### F10 Comments and custom fields (**v0.2**)
- **What.** Links in the content of approved comments (`<a href>` and `<img src>`; the commenter's own website field is not a link in content and is not read) and in custom fields of the post types F1 reads. A custom field is read when its key does not begin with an underscore, its value is a string (not serialized or JSON: Open question 2), and the value has `<a`, `<img` or is, as a whole, one `http` or `https` URL. The field's key is shown as the link text. Shown read-only (shared rules).
- **Batches.** Comments in id order and fields in `meta_id` order, 25 per batch, each batch resuming after the last id it read (never `OFFSET`).
- **Empty.** No comment or field has a link: those filter options show a count of 0 and the F4 empty state is unchanged.
- **Error.** A comment or field that vanishes between batches is skipped without a failure; a batch that dies is handled by `Jobs` as in F2.
- **Given, when, then.**
  - Given an approved comment with a link to a dead page, when a scan finishes, then the link is listed once its checks are confirmed, with place "Comment on <post title>" and no Edit URL or Unlink.
  - Given a custom field `video_url` holding one URL that fails once, when the scan ends, then it says "Failed once", never Broken.
  - Given an unapproved or trashed comment, when a scan runs, then its links are not read.
  - Given a comment is deleted, when the deletion finishes, then its places are removed in that request (one query) and a link with no places left is removed with them.
  - Given a link found in a comment and in a post, when Unlink is used, then the post is changed with a revision, the comment is untouched, and the notice names the comment as skipped.

### F11 Widgets and template parts (**v0.2**)
- **What.** Links in text, custom HTML and block widgets, read through core's registered widget settings, and in template parts (block themes). Read-only. Link text is the widget's title or the template part's title; a widget has no edit link of its own, so the row names the widgets screen.
- **Empty.** A site with no such widgets or no block theme simply has none; the filter options show 0.
- **Error.** A widget setting that is not an array, or a template part whose content cannot be parsed, is skipped and written once to the event log as a `job` note, not shown as an error.
- **Given, when, then.**
  - Given a text widget with a link that returns 404 three times over 24 hours, when the rechecks finish, then it is Broken, in the "Widgets" filter, with no Edit URL.
  - Given a classic theme, when a scan runs, then no template part is read and nothing errors.
  - Given the same URL in a widget and in the footer template part, when the scan ends, then it is one link with two places.

### F12 Embedded media (**v0.2**)
- **What.** `src` of `<iframe>`, `<video>`, `<audio>` and `<source>` in everything F1 and F10 to F11 read, and the URL of an embed block. They are stored and checked as any link (F2, F3); an uploaded file that is gone is Broken at once (internal). **Not in v0.2:** knowing that a video was removed when its host still answers 200 with a "removed" page, because that needs each provider's own check and SPEC states no provider's behaviour (Open question 1). So a removed video shows as OK until its host answers with a failure, and is never called broken without three failed checks.
- **Editing.** Tag attributes in posts are edited and unlinked through the tag processor as in F5 (Unlink removes the tag, and says so on the confirmation page, because there is no text to keep). A video or audio is matched to its own closer, past any nested one; a post with an iframe, video or audio that is never closed is not unlinked and is named as not changed, so a malformed tag never removes the rest of the post (provisional, #131). An embed block's URL is shown read-only: "edit it in the editor".
- **Empty/Error/Permission.** As F4, F5 and the shared rules; no embeds means nothing new appears.
- **Given, when, then.**
  - Given a post with an iframe whose `src` returns 404, when the checks are confirmed, then the link is Broken with place "Embedded frame" and Edit URL works.
  - Given a `<video>` whose file was deleted from uploads, when a scan runs, then it is Broken at once, without an HTTP request.
  - Given an iframe whose host answers 403 to robots, when it is checked, then it is "Could not verify".
  - Given an embed block, when Edit URL is chosen for it, then nothing is changed and the notice says to use the editor.

### F13 Exclude categories (**v0.2**)
- **What.** Under the Scan now controls, "Skip posts in these categories": a list of the site's categories, up to 100 ticked, stored as `excluded_categories` (term ids) in `perflinks_settings`. A post in a ticked category, or in a child of one, is not read by F1 or the save-time read; if it is also in an unticked category it is still skipped. When the list changes, a one-off `job` removes the places of posts now skipped (and links left with no places), as when a post is trashed; unticking brings them back at the next scan, which is said beside the list.
- **Empty.** No categories, or none ticked: the list says "No categories are skipped" and nothing changes.
- **Error.** A ticked category that was deleted is dropped from the setting on the next save; more than 100 ticked is refused with the reason.
- **Permission.** `manage_options` and the settings nonce.
- **Given, when, then.**
  - Given a post in a ticked category with a dead link, when the scan ends, then the link is not listed.
  - Given a post is saved into a ticked category, when it is saved, then no places are written for it.
  - Given a ticked category with a child category, when a post is in the child, then it is skipped.
  - Given a category is unticked, when the next scan ends, then its posts' links are listed again.

### 12.6 Tests for v0.2
- PHPUnit: each source's batching (resume after the last id, no offset), unapproved and trashed comments skipped, custom-field rules (underscore keys, serialized values, whole-URL values, `perflinks_meta_keys`), widget and template-part reading (classic theme, bad setting), the media tags, read-only refusal in `LinkActions` (nothing written, no revision), mixed-link skipping with the notice, excluded categories (children, multiple categories, deleted term, the 100 limit, places removed and restored), comment-deletion cleanup, `--found-in`, the cap order (posts first).
- Playwright: a comment, a custom field, a widget and an iframe each with a dead link from the link lab show in the right filter and tab; no Edit URL on the read-only ones; Edit URL on a mixed link changes the post, leaves a revision and leaves the comment; a ticked category hides its post's link. The org pain suite is unchanged (+0 on the front end).
- Large fixture: 50,000 links of which 10,000 in comments and fields; the screen with the Found in filter within §12.7.

### 12.7 Budget for v0.2
- Front-end page loads and other admin screens: still +0 queries and 0 bytes of our code. The comment-deletion hook only runs on the request that deletes a comment: at most 1 query.
- Saving a post: still at most 3 queries; with categories skipped, at most 4 (one term lookup), and still no HTTP request (a test counts them).
- A scan batch of extra sources: at most 25 objects or 20 seconds, as in §8; one request per host at a time.
- Our screen with 10,000 links and a Found in filter: 6 queries or fewer (our options and the category list of F13 warm in an object cache; cold, each is one more), under 300 ms; the 50,000 large fixture under 600 ms.

### 12.8 Open questions
1. Removed embedded videos: which providers' own checks (if any) we may add. No provider's behaviour is written in this SPEC, so none is assumed. Needs research, and each provider contacted is an outside connection (Decision for Mike in the PR).
2. Custom fields holding serialized or JSON values (for example page-builder data): not read in v0.2. Whether to read them, and how, needs a look at real sites.
