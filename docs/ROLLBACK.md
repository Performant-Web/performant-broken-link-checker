# Rollback and removal

For site owners and whoever runs the site. Every claim here was checked against the code: `src/Lifecycle.php` (activation, deactivation, uninstall), `uninstall.php`, `src/Jobs.php`, `src/Rechecks.php`, `src/WeeklyScan.php`, `src/Settings.php`, `src/Admin/LinkActionPages.php`.

## Going back to an earlier version

Version 0.1.0 is the first release, so there is no earlier zip to return to yet.

From a later release, to go back to an older zip:

1. **Deactivate** the plugin you are running (see below). This stops its checks and keeps its data.
2. Install the older zip over it, then **activate** it. Activation creates the two tables if they are missing and keeps the ones that exist.
3. Check **Tools → Broken Links** and the status line.

Not tested yet: whether an older zip reads tables that a newer zip has changed. Until that is tested, keep a database backup before you go back.

## Changes to your content

The plugin never changes a post on its own. A change happens only when you choose Edit URL, Unlink or Update to the final URL on a link. Each changed post then keeps a WordPress revision before the edit. To undo a change, open the post's revisions in the editor and restore the one before it.

Recheck, Not broken and the ignore list change only the plugin's own tables and options, not your content.

## What deactivating does

Deactivating the plugin:

- removes its scheduled events: the rechecks event, the weekly scan event and every scan or recheck batch that is waiting to run. A scan in progress stops at that point; its saved progress stays on the site.
- keeps everything else: both tables, all links and places, the settings, the ignore list, the event log, the last scan and the email list.

With the plugin deactivated, nothing contacts another site and no email is sent. Reactivating it sets the weekly scan to run a week later, and it does not start a scan at once.

## What uninstalling removes

Deleting the plugin (Plugins → Delete, or `wp plugin uninstall`) runs `uninstall.php`. On each site of a network, unless that site's **Keep data when the plugin is deleted** is ticked, it removes:

| Kind | What | Where |
| --- | --- | --- |
| Tables | `{prefix}perflinks_links` and `{prefix}perflinks_places`: every link found, its status, and where it appears | Database |
| Options | `perflinks_settings` (the weekly and email switches, the email address, Keep data, skipped categories), `perflinks_ignore`, `perflinks_log`, `perflinks_new_broken`, `perflinks_last_scan`, `perflinks_db_version`, and each job's state `perflinks_job_<name>` (scan, rechecks, skip_categories) | `wp_options` |
| Transients | `perflinks_action_notice_<user id>`, the one-line notice after an action (kept for 5 minutes) | `wp_options` |
| Scheduled events | `perflinks_weekly_scan`, `perflinks_rechecks_due`, and every `perflinks_job_*` batch | WP-Cron |

Uninstall also sweeps any other option or transient whose name starts with `perflinks_`, so a later release's leftovers are removed too.

Uninstall does **not** remove:

- your posts, pages, comments, menus, widgets or template parts. The plugin never edits them on uninstall.
- the revisions that Edit URL and Unlink created. They are WordPress revisions, and they stay until you delete them.
- the posts' own content as it stands after any change you made. Revert it first if you want the old links back.

The plugin stores no post meta, user meta or term meta, so there is nothing of that kind to clean up.

## Keeping the data

To remove the plugin but keep its links, results and settings (for example, to reinstall later), tick **Keep data when the plugin is deleted** on Tools → Broken Links and save before you delete the plugin. The setting is per site.
