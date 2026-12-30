=== Performant Broken Link Checker ===
Contributors: performantweb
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
* **Three failures before Broken:** a failed link to another site is checked again after 1 hour and 24 hours. It is Broken only after three failures over at least 24 hours. A link to a page on your own site that is gone is Broken at once.
* **Could not verify:** when the other site refused a robot, or a check could not finish, the link is shown as "Could not verify", never as broken.
* **The screen:** results by status, search, filters by post type or menus, 50 a page.
* **Fixes with revisions:** Edit URL, Unlink, Update to the final URL, Recheck and Not broken. Every changed post keeps a revision, and nothing changes until you choose an action on that link. Links in comments, custom fields, widgets, template parts and embed blocks are shown read-only: the row says where to edit them.
* **Ignore list:** links and sites that are never checked or contacted.
* **Skip categories:** leave the posts in the categories you choose (and their child categories) out of the scan.
* **WP-CLI:** `wp performant-links scan` and `wp performant-links list`.
* **Status and Copy diagnostics:** a status line on the screen, and a diagnostics block you can paste when you ask for help (also in Site Health → Info).
* **Weekly scan and email:** a weekly scan, on by default and easy to switch off. The email about new broken links is off until you tick it.

= Privacy =

The plugin stores no personal data about your visitors. On your site it keeps the URLs, link text and post IDs it finds in your content, your ignore list, a short event log (for each check, the host name of the site checked, the status code, the time and the kind of request), the last scan's summary and its settings. The only address it keeps is the one you type for the email about new broken links; if you leave it empty, the email goes to your site's admin email. Copy diagnostics holds no links, link text, post titles, email addresses or other sites' host names. Nothing is sent to us.

= WP-CLI =

* `wp performant-links scan` runs a scan in the shell, with a progress bar: the same job, batches and one-request-per-host limit as Scan now. It ends with the links checked and how many are broken or could not be verified.
* `wp performant-links list --status=<status> --format=table|json|csv --found-in=<kind>` lists links. The status is `broken` (the default), `server_error`, `failing`, `unverified`, `redirected`, `ok`, `unchecked` or `all` (which also lists ignored links). The kind, optional, is `posts`, `comments`, `fields`, `widgets` or `template-parts`. Fields: id, url, status, code, reason, first_failed, last_checked, places. On a network, `--url` picks the site.

== External services ==

This plugin contacts the sites your content links to, to check that the links work. It does this only during a scan you start, the weekly scan (which you can switch off) and that scan's rechecks at 1 hour and 24 hours.

* Each request is a HEAD or GET with the user agent `Mozilla/5.0 (compatible; PerformantLinkChecker/<version>)`. It carries no site address, cookies or visitor data.
* Links to your own site are looked up in your database and files, without a request.
* Nothing is sent to us or to any other service.
* The optional email about new broken links is your site's own mail to you, sent with `wp_mail`. It is off by default.

== Frequently Asked Questions ==

= Why does a link say "Could not verify"? =

The other site answered with 401, 403, 429 or 999, showed a challenge page, or the check ended in a TLS error, a timeout or too many redirects. That usually means the site refused a robot, not that the link is broken. These links are never counted as broken.

= Why can't I edit a link in a comment, a custom field, a widget or a template part? =

These places have no revision to undo a change, so the plugin finds and shows the links in them but never edits them. Recheck and Not broken still work on them. The row says where to edit the link. A link in an embed block is read-only for the same reason: edit it in the editor.

= Why isn't a failed link Broken yet? =

One failure proves little. A link to another site is Broken only after three failures over at least 24 hours: the scan, then rechecks at 1 hour and 24 hours. A link to a page on your own site that is gone is Broken at once, because no request is needed to know it.

= Does it send requests to my own site? =

No. Links to your own site are looked up in your database and files. A published post, page or file is found; a trashed, draft or deleted page, a missing uploads file or a deleted category or tag is not. A renamed slug is shown as a redirect to the new address.

= Will it change my content by itself? =

No. Nothing changes until you choose an action on a link, and every change keeps a revision you can restore.

= Will it slow my site? =

No. Checks run in the background in batches of 25 links or 20 seconds, with one request at a time to a host, a second apart. Nothing runs on page loads.

= How do I get help? =

Paste your diagnostics: Tools → Broken Links → Copy diagnostics, or Site Health → Info.

== Changelog ==

= 0.1.0 =
* First release.
* The plugin zip leaves out the development notes (research/, docs/release-read.md) and the agent settings folder (.claude/).
* Finds the links in published posts and pages, custom menus, approved comments, custom fields, text, custom HTML and block widgets, block-theme template parts, and embedded frames, videos and audio. A post's links are read again when you save it, with no request to other sites.
* Checks the links in the background, in small batches, one request at a time to each site and at least a second apart. Nothing runs when your pages load.
* A link is Broken only after three failed checks over at least 24 hours. A site that refuses automated checks is shown as Could not verify, never as Broken. A link to a page on your own site that is gone is Broken at once. A removed video on a site that still answers 200 is not detected.
* Tools → Broken Links: results in tabs by status with their counts, newest failures first, 50 a page; search by URL or link text; filters by post type, menus and where a link appears (posts and pages, comments, custom fields, widgets, template parts). A status line shows the last scan.
* Scan now and Cancel, with progress. WP-CLI: `wp performant-links scan` and `wp performant-links list`.
* Edit URL, Unlink, Update to the final URL, Recheck and Not broken, for one link or for the ticked rows. Edit URL and Unlink show the posts they will change first. Every changed post keeps a revision, and the notice says how many posts changed and which were skipped, and why.
* Links in comments, custom fields, widgets, template parts and embed blocks are shown read-only, with the place to edit them.
* Skip posts in the categories you choose, and their child categories.
* Ignore list for links and for sites (a site covers its subdomains), up to 1,000 of each. Ignored links are never checked or contacted.
* Weekly scan, on by default: it first runs a week after activation, never at activation, and can be switched off. Email me about new broken links, off by default: one email lists the newly broken links (at most 20 named, the rest counted), once the checks have settled. If the email cannot be sent, it is tried again at the next scan.
* Status line on Tools → Broken Links, with a warning and the fix when the link or place limit is reached (50,000 links and 200,000 places). Copy diagnostics, and the same facts in Site Health → Info: versions, the last scan, problems found, and the newest 20 event-log lines, with no links, link text, post titles, ignored entries or other sites' addresses.
* An event log kept on the site, with its newest 200 entries.
* Deleting the plugin removes its two tables, its settings, its scheduled checks and its stored results, on every site of a network, unless "Keep data when the plugin is deleted" is ticked on that site. Posts are never changed by deleting the plugin.
* Deactivating the plugin stops its scans, rechecks and weekly scan, and keeps all its data.
