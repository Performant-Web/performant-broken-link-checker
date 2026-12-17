# Roadmap

**Now: v0.1** (the free scope in SPEC §6, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** the two tables and their caps (`Lifecycle`, SPEC §7) and the link lab (SPEC §9) first, because almost everything reads or is tested against them; then finding links (F1) and classifying one URL (F3), which don't depend on each other; then the scan (F2), the screen (F4), fixing (F5, F6), WP-CLI (F7), status (F8) and the weekly check (F9).

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §6 (in the Pro repo, once v0.1 ships).
