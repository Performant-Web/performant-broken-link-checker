# Roadmap

**Now, v0.1** (the free scope in SPEC §6, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** the two tables and their caps (`Lifecycle`, SPEC §7) and the link lab (SPEC §9) first, because almost everything reads or is tested against them; then finding links (F1) and classifying one URL (F3), which don't depend on each other; then the scan (F2), the screen (F4), fixing (F5, F6), WP-CLI (F7), status (F8) and the weekly check (F9).

**Then, v0.2** (SPEC §12: F10 comments and custom fields, F11 widgets and template parts, F12 embedded media, F13 exclude categories). v0.2 issues do not wait for the v0.1 release (Mike, 2026-12-25). **Build order:** F12 first (it only extends `Extractor`, no new place), then `Sources` with the read-only rules and the Found in filter, then F10 and F11 (they each add a source), then F13.

**Next:** feedback from the first users, then the Open questions in SPEC §12.8, then the Pro candidates in SPEC §6 (in the Pro repo, once v0.1 ships).
