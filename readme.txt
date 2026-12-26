=== Performant Broken Link Checker ===
Tags: broken links, link checker, 404, dead links, redirects
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Finds the links that are really broken. No false alarms, no database strain, no account or credit card.

== Description ==

Performant Broken Link Checker finds the links in your published posts, custom menus, approved comments, custom fields, widgets, template parts and embedded frames, videos and audio, checks them in the background, and tells you which ones are really broken. It never calls a link broken after one failed check, or because the other site refused a robot.

* **Find links:** every published post and custom menu link, and again when a post is saved, with no request to another site. Also the links in approved comments, in custom fields, in text, custom HTML and block widgets, in block-theme template parts, and in embedded frames, videos and audio.
* **Found in:** a filter on the screen (and in WP-CLI) shows links in posts and pages, comments, custom fields, widgets or template parts.
* **Scan now:** start a scan from Tools → Broken Links. It shows its progress and can be cancelled.
* **Three failures before Broken:** a failed link is checked again after 1 hour and 24 hours. It is Broken only after three failures over at least 24 hours.
* **Could not verify:** when the other site refused a robot, or a check could not finish, the link is shown as "Could not verify", never as broken.
* **The screen:** results by status, search, filters by post type or menus, 50 a page.
* **Fixes with revisions:** Edit URL, Unlink, Update to the final URL, Recheck and Not broken. Every changed post keeps a revision, and nothing changes until you choose an action on that link.
* **Ignore list:** links and sites that are never checked or contacted.
* **WP-CLI:** `wp performant-links scan` and `wp performant-links list`.
* **Status and Copy diagnostics:** a status line on the screen, and a diagnostics block you can paste when you ask for help (also in Site Health → Info).
* **Weekly scan and email:** a weekly scan, on by default and easy to switch off. The email about new broken links is off until you tick it.

= Privacy =

The plugin stores no personal data. Its two tables hold URLs, link text and post IDs from your content. Copy diagnostics holds no links, link text, post titles or email addresses. Nothing is sent to us.

= WP-CLI =

* `wp performant-links scan` runs a scan in the shell, with a progress bar: the same job, batches and one-request-per-host limit as Scan now. It ends with the links checked and how many are broken or could not be verified.
* `wp performant-links list --status=<status> --format=table|json|csv` lists links. The status is `broken` (the default), `server_error`, `failing`, `unverified`, `redirected`, `ok`, `unchecked` or `all` (which also lists ignored links). Fields: id, url, status, code, reason, first_failed, last_checked, places. On a network, `--url` picks the site.

== External services ==

This plugin contacts the sites your content links to, to check that the links work. It does this only during a scan you start, the weekly scan (which you can switch off) and that scan's rechecks at 1 hour and 24 hours.

* Each request is a HEAD or GET with the user agent `Mozilla/5.0 (compatible; PerformantLinkChecker/<version>)`. It carries no site address, cookies or visitor data.
* Links to your own site are looked up in PHP, without a request.
* Nothing is sent to us or to any other service.
* The optional email about new broken links is your site's own mail to you, sent with `wp_mail`. It is off by default.

== Frequently Asked Questions ==

= Why does a link say "Could not verify"? =

The other site answered with 401, 403, 429 or 999, showed a challenge page, or the check ended in a TLS error or a timeout. That usually means the site refused a robot, not that the link is broken. These links are never counted as broken.

= Why can't I edit a link in a comment or a widget? =

These places have no revision to undo a change, so the plugin finds and shows the links in them but never edits them. Recheck and Not broken still work on them. The row says where to edit the link (the comment, the widget or the template part).

= Why isn't a failed link Broken yet? =

One failure proves little. A link is Broken only after three failures over at least 24 hours: the scan, then rechecks at 1 hour and 24 hours.

= Will it slow my site? =

No. Checks run in the background in batches of 25 links or 20 seconds, with one request at a time to a host, a second apart. Nothing runs on page loads.

= How do I get help? =

Paste your diagnostics: Tools → Broken Links → Copy diagnostics, or Site Health → Info.

== Changelog ==

= 0.1.0 =
* In development.
* Links in approved comments and in custom fields are found and checked, shown read-only with the place "Comment on…" or the field's key. A deleted comment's links are removed at once.
* Links in text, custom HTML and block widgets, and in block-theme template parts, are found and checked, shown read-only.
* Links in embedded frames, videos, audio and embed blocks are found and checked like any link. A removed video on a host that still answers 200 is not detected.
* Edit URL and Unlink now work on embedded frames, videos and audio (Unlink removes the player itself). Links in comments, custom fields, widgets, template parts and embed blocks are never changed; the notice says where to edit them, and a link only there is refused.
* Unlink removes only the player that has the link, even when one video or audio sits inside another. A post with a frame, video or audio that is never closed is left unchanged and listed as not changed, so the rest of the post is never removed.
* A "Found in" filter on Tools → Broken Links (posts and pages, comments, custom fields, widgets, template parts) and `wp performant-links list --found-in=<kind>`.
* An event log, kept on the site: each link check (the host, the code and the time, never the page's path or query string) and each scan or recheck job's end, cancel or failure. The newest 200 are kept, in one option that is not loaded on every page.
* Email me about new broken links (off by default): once a scan's rechecks have settled, one email lists the links that are newly broken (at most 20 named, the rest counted) with a link to Tools → Broken Links; never one email per link. A link that works again before then is left out. If the email cannot be sent, it is tried again at the next scan or recheck.
* Deleting the plugin removes its two tables, its options, transients and scheduled events, on every site of a network, unless "Keep data when the plugin is deleted" (beside Scan now, off by default) is ticked on that site. Posts are never touched.
* A scan that resumes after a failed batch does not check again the links it already checked, so one failure is never counted twice toward "broken".
* A weekly scan, on by default: it runs a week after activation and then every week, never at activation, and can be switched off with "Scan automatically every week" beside Scan now. Beside it, "Email me about new broken links" (off) and the address to send to (the site's admin email by default).
* A status line on Tools → Broken Links (the last scan, links, broken, could not verify) and a warning when the link or place limit is reached, with the fix. Copy diagnostics at the bottom of the screen, and the same facts in Site Health → Info: versions, tables against their caps, the last scan, the jobs, the settings in effect, the problems and the newest 20 event-log lines, with no links, link text, post titles, ignore-list entries or other sites' hosts.
* The links and places tables, created on activation (on every site of a network), with caps of 50,000 links and 200,000 places (filters `perflinks_max_links` and `perflinks_max_places`).
* A published post's links (and a menu's custom links) are re-read when it is saved, with no HTTP request and at most three queries; drafts, private, trashed and deleted posts lose their places. Post types: every public type except attachments (filter `perflinks_post_types`).
* Checker: a name that does not resolve is Could not resolve (broken after rechecks); a name with only an IPv6 address, or one that resolves to a private address, is not checked (unverified), so our own limits never make a site broken.
* Checker: one link fetched safely: HEAD first, GET when the server answers 405, 501 or 403; at most 5 redirects, each address checked; 10-second timeout (filter `perflinks_timeout`); at most 64 KB read; no cookies or credentials; never a private address.
* Links to your own site are looked up in PHP, never with a request to the site: a published post, page or file is OK; a trashed, draft or deleted page, a missing uploads file or a deleted category or tag is not found; a renamed slug is a permanent redirect to the new address; other addresses on the site (admin screens, feeds, a plugin's routes) are "Could not verify".
* A job runner for the scan and its rechecks: work runs on WP-Cron in batches, each given a 20-second deadline, never in a page load; it shows progress, can be cancelled, resumes after a failed batch and stops after three failures in a row. Deactivating the plugin stops its jobs and keeps their data.
* The scan, as a job: it finds the links in every published post and custom menu link (including those written before the plugin was active), then checks each link once, at most 25 links or 20 seconds a batch, one request at a time per host and at least a second apart. It shows its phase and progress, can be cancelled, and keeps a record of the last scan.
* Rechecks: a link that failed is checked again 1 hour and 24 hours after its first failure, by the job runner, through the same path as the scan. One WP-Cron event waits for the earliest recheck, so a site with nothing due does no work; it does nothing while a scan runs, and deactivating the plugin removes it.
* Tools → Broken Links: the results, with tabs by status and their counts (Broken, Server errors, Failing, Could not verify, Redirects, OK, All), newest failures first, 50 a page. Each row shows the URL, its status and reason, where it appears (post titles and the link text, or the menu), when it first failed and when it was last checked. Search by URL or link text, and filter by post type or menus. Administrators only (filter `perflinks_capability`).
* Fix links from Tools → Broken Links: Edit URL and Unlink (each shows the posts it will change first), Update to the final URL for a permanent redirect, Recheck (queued for the job runner, never in the page load) and Not broken (adds the URL to the ignore list). Recheck, Unlink and Not broken also work on the ticked rows. Every changed post keeps a revision; the notice counts the posts and lists any skipped, with the reason. Menu links are edited in Appearance → Menus.
* Scan now and Cancel on Tools → Broken Links, beside the last scan's date. While a scan runs, the screen shows "Finding links…" or "Checked 12 of 40 links", updated every 5 seconds, and reloads when it ends. Both buttons work without JavaScript. A scan contacts other sites only when you start one.
* Editor (no screen yet): change a link's URL, unlink it (its text and markup stay), or update it to the address it permanently redirects to, in every post that has it. Only posts you can edit and that keep revisions are changed, and the content before the edit is kept as a revision; blocks stay valid. Menu links are not changed here (edit them in Appearance → Menus). The new URL is checked at the next scan or recheck.
* Ignore list: links and sites that are never checked or contacted. A site covers its subdomains (`example.com` covers `www.example.com`). Add and remove entries on the Ignored tab of Tools → Broken Links; at most 1,000 links and 1,000 sites.
* WP-CLI: `wp performant-links scan` and `wp performant-links list --status=<status> --format=table|json|csv`.
