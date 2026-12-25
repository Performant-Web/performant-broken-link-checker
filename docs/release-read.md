# Release read of v0.1

Read of `src/` as of `155dff1` (main has since gained only test-side commits, up to `3f866a3`) against SPEC.md, on 2026-12-24, plus one use by hand on the dev site. Plain facts: "proof" is a test's name (PHPUnit unless marked e2e) or what was seen.

## What was read

All of `src/`, `uninstall.php` and the main file, once, against SPEC §5 first, then §6 flows and the §4 parity table.

## Security look

| Entry point | Capability | Nonce | Input | Output / SQL |
| --- | --- | --- | --- | --- |
| Row and bulk actions (`LinkActions::verify`) | `perflinks_capability` filter, default `manage_options` | per-link nonce, or the bulk nonce; a row action on a bulk request is refused | ids cast to int; new URL cleaned and validated in `Editor` | notices escaped; no SQL here |
| `admin-post` Scan, Cancel, Save settings (`ScanControls::verify`) | yes | yes | address validated | escaped |
| `admin-post` ignore Add / Remove (`LinksScreen`) | yes | yes | normalised, capped at 1,000 each | escaped |
| REST `performant-links/v1/scan` | `permission_callback` checks the capability | REST nonce | none | progress only |
| WP-CLI `scan`, `list` | shell | n/a | status validated, unknown status raises | `list` reads through `Links`, paged |
| Edit URL / Unlink pages (GET, show only) | yes | none to show a page (changes nothing); the form carries it | ints | escaped |
| `uninstall.php`, `Lifecycle::uninstall` | `WP_UNINSTALL_PLUGIN` guard | n/a | n/a | `%i` and `esc_like` in the prefix sweep |

Every `$wpdb` query in `src/` goes through `prepare()` (searched: no unprepared `query`, `get_*` call). Multisite: install, activation, new sites and uninstall loop over sites with `switch_to_blog`, and each site's Keep data is honoured. Proof: e2e "each admin-post action without a nonce, or with a wrong one: 403", "...as a subscriber...", "...anonymous...", "the scan route without a nonce: 401...", `test_a_bad_nonce_or_an_editor_gets_403_and_starts_nothing`, `test_the_ignore_handlers_give_403_for_an_editor_or_a_bad_nonce`, `test_network_activation_installs_on_every_site_and_on_new_sites`, `test_uninstall_on_a_network_honours_each_sites_keep_data`.

Not exercised against real multisite by hand (PHPUnit multisite only).

## Must never (SPEC §5)

| # | Proof |
| --- | --- |
| 1 Broken after one failure | `test_404_over_three_checks_is_failed_once_then_failed_twice_then_broken`, `test_three_404s_within_two_hours_never_give_broken`, `test_internal_not_found_is_broken_on_the_first_check`; e2e Scan now "a fails-once link never appears as Broken" |
| 2 Refusal by a robot is not broken | `test_refusal_codes_are_unverified_and_never_broken`, `test_cf_mitigated_header_is_a_robot_check`, `test_challenge_body_on_403_is_a_robot_check`, `test_tls_errors_are_unverified`, `test_403_unverified_never_increases_fail_count`; seen by hand: `http://localhost:8888/wp-admin/` showed "Could not verify" with a plain reason |
| 3 No change without an explicit action; revision | `test_blocks_stay_the_same_and_a_revision_keeps_the_content_before_the_edit`; e2e "Edit URL and Unlink change the post and leave a revision"; by hand: Edit URL then Unlink on one post gave 3 revisions and only the chosen anchor changed |
| 4 No unbounded work | `test_thirty_links_are_checked_at_most_25_a_batch_with_progress_after_each`, `test_saving_a_post_adds_at_most_three_queries_and_no_http`; no `add_action` in `Plugin::boot` reads or checks links on a page load (read) |
| 5 One request per host, 1 s apart; no HTTP to itself | `test_two_waits_for_one_host_are_a_second_apart`, `test_delay_filter_below_one_second_is_raised_to_one_second`, `InternalResolverTest` (no request) |
| 6 SSRF | `test_unsafe_url_makes_no_request`, `test_redirect_to_a_private_address_is_refused_at_that_hop`, `test_name_that_resolves_to_a_private_address_is_refused`, `test_five_redirects_are_followed`, `test_six_redirects_stop_with_perflinks_redirects`, `test_every_request_carries_the_safe_arguments`, `test_get_body_is_capped_at_64_kb` |
| 7 Nothing outside a scan | e2e "no outbound requests: activation, the main flow and cron send nothing off the site from our files"; "no email" |

## Parity table (v0.1 rows)

| Row | Proof |
| --- | --- |
| Scans posts, pages, custom post types | `test_published_post_page_and_custom_type_are_ok`, `test_a_private_post_type_is_skipped_unless_the_filter_adds_it` |
| Finds broken images | `test_block_markup_gives_links_and_images_in_document_order`; by hand: an `<img>` with a missing file was listed Broken |
| Edit a link, unlink, ignore | `EditorTest` (replace, unlink), `test_the_ignore_handlers_add_and_remove_for_an_administrator`; by hand: Edit URL and Unlink |
| Checks by itself, weekly | `test_activation_schedules_the_weekly_event_a_week_ahead_and_nothing_at_once`, `test_the_event_starts_a_scan_triggered_weekly`; by hand: "Next automatic scan: December 31" shown |
| One email, off by default | `test_three_new_broken_links_give_one_email_to_the_address_and_empty_the_list`, `test_with_the_email_off_nothing_is_sent_and_the_list_is_emptied`, `test_the_two_checkboxes_render_beside_scan_now_with_email_unchecked_on_a_fresh_install` |
| Search and filter by URL and text | `test_search_by_url_and_link_text_and_filter_by_post_type_and_menus` |
| Exclude domains and URLs, post types | `test_a_host_covers_itself_and_its_subdomains_only`, `test_a_scan_makes_no_request_to_an_ignored_host`, `perflinks_post_types` filter test above |
| Multisite | see Security look |
| Bulk recheck, unlink, ignore | `LinkActionsTest` (bulk nonce, row action refused on a bulk request); bulk Recheck and Not broken clicked by hand |

Other v0.1 flows: F2 Scan now and Cancel (`test_a_second_start_is_refused_and_cancel_stops_before_the_next_batch`, e2e Scan now; by hand: Scan now, results after about 20 s), F3 (`ClassifierTest`), F7 WP-CLI (`CliTest`), F8 diagnostics (`DiagnosticsTest`, `SiteHealthTest`), caps (`test_links_cap_refuses_new_urls_and_keeps_existing_ones`).

## Used by hand

Dev site, Chrome, admin. One post with five links (four to lab paths, one image) added with WP-CLI.

| Flow | 1280 px | 390 px |
| --- | --- | --- |
| Open Tools → Broken Links, before a scan | Status line "No scan has run yet · 5 links", settings, empty table "No scan has run yet." Clear. | See second pass below |
| Scan now | Notice, then results after a reload: 5 Broken, 1 Could not verify. The page did not move while loading. | See second pass below |
| Results table | Status, reason and code, places with link text, dates all readable. | Only the URL shows; Status and the rest sit behind each row's toggle, with a large blank gap per row (issue #105). The page scrolled sideways by 22 px (the Send to field; fixed here). |
| Edit URL | The page names the post that will change; Save; notice "Updated 1 post. Each has a revision you can restore."; post changed. | See second pass below |
| Unlink | Same page pattern; link text kept; 3 revisions in total. | See second pass below |
| Deactivate | Both tables kept, no events left, options kept. | n/a |
| Uninstall (`wp plugin uninstall --skip-delete`) | 0 tables, 0 `perflinks_` options. | n/a |

Seen and not a defect: the lab paths are on the site's own host, so they are treated as internal and a missing target is Broken at once (SPEC §5 rule 1). The "failed 1 time" text beside "Broken" is that case. External-link timing was not seen by hand (see below).

Console showed one `ERR_NAME_NOT_RESOLVED` per admin page: the sandbox has no network (WordPress's own admin requests), not from our files.

## Used by hand, second pass (issue #113)

Dev site, Chrome, admin, 1280 px and 390 px, a screenshot of each looked at. Content: a post with a very long title, a 170-character URL and six links; a second post with two links; an empty state; a cancelled scan; broken, could-not-verify and OK rows.

| Flow | 1280 px | 390 px |
| --- | --- | --- |
| Empty state, before a scan | Status line and "No scan has run yet." Clear. | Clear (seen with the scan-running screenshot below). |
| Scan running | "Scan running", Scan now disabled, Cancel, "Finding links…" then "Checked 4 of 4 links", rows "Not checked yet" beside finished ones. Readable. | Same; Cancel beside the disabled Scan now. The Send to field ran 22 px past the screen (see Found). |
| Results with a long URL, name and text | Long post title wraps in the places column; status, reason and code readable. | The long URL ran past the screen and the page scrolled sideways by 68 px (see Found). After the fix the page is 390 px wide. The per-row gap is still #105. |
| Edit URL page and its notice | Names the post; Save, Cancel. | Fits, the long current URL wraps. Notice "Updated 1 post. Each has a revision you can restore." fits. |
| Unlink page and its notice | Names the post and says the text stays. | Fits; notice fits. |
| Bulk Recheck | Notice "Recheck queued for 3 links. Results appear in a minute or two." | Not separately; bulk Not broken below. |
| Bulk Not broken, Ignored tab | Ignored tab lists links and sites with Remove. | Notice "Added 2 links to the ignore list."; the tab fits, the empty Broken tab reads "No broken links found in the last scan (…)". |
| Cancel | Notice "Scan cancelled."; status line "(cancelled)"; results kept; a link stays Broken with "failed 2 times". | Same. |

Not done, and why:

- **Update to the final URL:** needs an outside host that redirects; the sandbox has no network and an internal redirect is not checked over HTTP.
- **Email by hand:** the dev stack has no mail sink to read. `test_three_new_broken_links_give_one_email_to_the_address_and_empty_the_list` covers it.
- **Real multisite, right-to-left and the large fixture:** as before.
- **Block and Classic editor saves:** the e2e "alongside" specs cover them.

## Found

- Send to field wider than a 390 px screen, causing sideways scrolling. The first fix capped the input, but the form is a flex item sized by the 25em field, so the cap never applied. Fixed by capping the form (`test_the_settings_form_is_capped_to_its_row_so_the_field_cannot_stretch_it`).
- A long unbroken URL in the results table widened the phone page. Fixed with `overflow-wrap:anywhere` on the link (`test_a_long_url_may_break_anywhere_so_it_cannot_widen_a_phone_screen`).
- Phone results table hides the status: #105.

## Not checked

- The three-check timing with real external hosts (no network in the sandbox; covered by tests and the link lab).
- Real multisite, right-to-left, and the large fixture (the nightly job runs the last two).
