# Quest data (Lua → MySQL)

AllaClone serves quests from **MySQL tool tables**, like items and factions. Page loads never parse Lua and never execute Perl.

### Feature flag

- `$AllowQuestsNPC = FALSE` — **all** quest browsing is disabled (`quests/index.php` redirects). No DB pages and no archived `.inc` fallback.
- `$AllowQuestsNPC = TRUE` — serve Lua-derived `quest_*` DB pages. Name bookmarks (`?npc=…&zone=…`) resolve via imported rows first; if missing, may include a pre-generated static `.inc` from `$quests_datas` (repo default: `quests/datas/`, include-only; never regenerated at request time; never HTTP Perl). Otherwise redirect to the zones list or NPC page.

`$quests_datas` must point at the archived `.inc` tree, not the live Lua `$quests_dir`.

## Refresh

1. Ensure the schema exists (`includes/sql/quests.sql` is idempotent `CREATE TABLE IF NOT EXISTS`). The importer also applies it safely before loading. Legacy live `quest_items` tables that lack `npc_id` (old `PRIMARY KEY (item_id, npc, zone)`) are **not** altered in place: staging is created with the new schema, resolvable rows are copied with an explicit column list, and cutover uses `RENAME TABLE`. Rows whose NPC name cannot be resolved to an `npc_id` are omitted from staging and are discarded only after a successful swap.

**Upgrading an existing database:** the importer also adds columns that older installs lack, in place, before staging: `quest_trade` (trade-effect columns and `effect_notes`), `quest_import_meta` (`encounter_count`, `edge_count`), and `quest_spawn` (`source_npc_id`, `event_kind`, `pathgrid`, and nullable `x`/`y`/`z`). The new tables (`quest_move_to`, `quest_npc_timer`, `quest_encounter`, `quest_encounter_member`, `quest_script_edge`) are created by the idempotent schema. No manual SQL is needed; a dry run (`--dry-run`) reports the planned writes without DDL. The import-safety suite (`quests/tests/run_import_safety_tests.php`) covers the legacy `quest_items` migration; it only runs against an `allaclone_test_*` database.

2. Import from the EQEmu quest tree with the PHP CLI (needs the `mysqli` extension):

```bash
php quests/import_lua_quests.php --quests /path/to/quests --host localhost --user root --pass root --db peq
```

Optional:

- `--zones qeynos,freporte` — refresh only those zones; **other zones already in the DB are preserved** (staging merge + RENAME swap).
- `--dry-run` — scan/resolve and report counts; **no DDL and no writes**.
- `--force-incomplete` — allow replacing live data when staging looks empty or far smaller than the previous import (default: refuse).
- `--pass=` for an empty password.

DB settings can also come from `ALLACLONE_DB_HOST`, `ALLACLONE_DB_USER`, `ALLACLONE_DB_PASS` and `ALLACLONE_DB_NAME`.

### Import safety

- Live `quest_*` tables are **not** dropped before load.
- Data is written to `*_stg` staging tables, validated, then cut over with a single `RENAME TABLE` batch.
- MySQL DDL auto-commits; safety is “leave live untouched until swap,” not a multi-statement transaction.
- SQL errors abort the run and drop staging only.
- A `quest_import_meta` row records source path, zone scope, counts, and a content signature.

### Import safety tests

`php quests/tests/run_import_safety_tests.php` **destroys tables** inside a disposable database (DROPs reference + `quest_*` / staging / old tables).

- Set `ALLACLONE_QUEST_TEST_DB` only to an explicitly disposable name that starts with `allaclone_test_` (default: `allaclone_test_quest`).
- Names equal to `ALLACLONE_PEQ_DB` / `ALLACLONE_DB_NAME`, or production-like names (`peq`, `allaclone`, `information_schema`, …), are refused **before** any destructive SQL.

On Windows, `quests/import_lua_quests.ps1` wraps the same importer:

```powershell
.\quests\import_lua_quests.ps1 -QuestRoot 'D:\eqemu\quests' -Container allaclone-local -DbHost host.docker.internal
```

3. Enable in `includes/config.php` (see `config.template.php`):

- `$AllowQuestsNPC = TRUE;`
- `$ItemQuestSource = TRUE;`

## What is extracted (heuristic)

From each zone’s `*.lua` scripts:

- `item_lib.check_turn_in` give-items, give-currency, and nearby `QuestReward` (positional args; table `items = {…}`; table `itemid = N`; literal exp/money/faction fields; straightforward multi-line reward tables via balanced braces)
- `item_lib.count_handed_item(e.self, e.trade, {id[, id…]} [, min_count])` hand-ins (literal ids; optional literal `min_count`; rewards/factions from a following `if (… > 0)` block when present). Multi-id arrays are listed as Give items (OR vs AND is approximate).
- `e.other:Faction(e.self, id, delta)` hits (attributed to the turn-in branch when inside that branch)
- `GetFactionValue(e.self) >= N` standing gates (mapped to the NPC’s primary faction — **heuristic**)
- `event_say` / `:findi("keyword")` dialogue branches (including spawn/depop-only branches)
- Named / inline encounter handlers: `eq.register_npc_event(..., Event.say|Event.trade|Event.death*, <npc_id|local const>, Callback|function(...) ... end)` — dialogue/trades attributed **only** to that NPC id; death handlers yield `quest_death_spawn` edges (spawn/combat registrations do not inherit quest content)
- `for _, id in ipairs(local_int_array)` registrations expand to each literal array id
- Death→spawn edges into `quest_death_spawn`: classic `event_death` / `event_death_complete`, named and **inline** `Event.death` / `Event.death_complete` callbacks with direct `spawn2` / `unique_spawn`, plus **one-level** helper call-graph (e.g. `ActivateAvatar(fake, real)` whose body spawns `real`) (literal or local-const NPC id; literal coords kept, corpse/`GetX` coords stored as NULL)
- Death `spawn2` / `unique_spawn` whose NPC arg is `eq.ChooseRandom(id[, id…])` with **literal or local-const** ids: one `quest_death_spawn` candidate edge per distinct id (coords always NULL). Unresolvable ChooseRandom args or `math.random` NPC args stay `dynamic_death_spawn` hints
- **Encounter control-flow:** `encounters/*.lua` (and `eq.register_npc_event("Name", …)`) produce `quest_encounter` / `quest_encounter_member` / `quest_script_edge` via a bounded signal/timer/waypoint/trade/death walk (`lua_quest_encounter_extract.php`). Wave/SPAWNS/WAVES tables become **candidate** timer spawn edges (`confidence=table_field`), never `quest_death_spawn`. Death→`eq.signal` is a script edge, not “On death spawns.” One-level helpers **with args** (e.g. `ActivateAvatar(fake, real)`) expand into death→spawn script edges. Mechanic-only encounters (no turn-ins) get a death-chain / timer-add “How it runs” walkthrough when edges exist.
- **Trade→spawn:** turn-in branches record `spawn2`/`unique_spawn` even with `GetX` coords (null x/y/z, `source_npc_id` + `event_kind=trade`); UI notes **Spawns:** on quest/item pages.
- **Sirran exception:** `quests/manual_sirran.php` adds timer / combat notes for `airplane/encounters/Sirran.lua` (death→spawn comes from generic extraction)
- **PotimeB exception:** `quests/manual_potimeb.php` holds a structured `potimeb_guide_catalog()` (entry dials, P1–P6 spawn chains, HP events, Bertox/Rallos/Quarm stat ladders) plus richer phase / trial / shadow-loot NPC notes for `potimeb/encounters/Phase*.lua`. Full guide: `zone.php?name=potimeb#raid-guide`. Zone encounter cards hook the same catalog for “How it runs.” Structural signal/spawn edges still come from the encounter walker when present
- **Wave cadence and size:** `lua_quest_wave_extract.php` reads `eq.set_timer` durations in spawn-driven timer handlers (literals, local int consts, `math.random(a,b)`, `+` / `*`, flat int-table lookups) and the number of NPCs a wave spawns (`GetRandoms(..., math.random(a,b))`, fixed top-level spawn count, numeric `for` loops, pool size) into `quest_encounter_wave` (kind `delay` / `interval` / `chain` / `size`). Min/max ranges are stored when the script randomises; anything unresolved stays NULL and is not shown. Irregular events use hand-written rows (`source='manual'`) from `manual_callers.php` (fungusgrove Callers) and `manual_waves.php` (greatdivide Ring10). Wave spawn points with literal coordinates are drawn violet on encounter maps, with a tooltip giving the per-wave count.
- **Callers exception:** `quests/manual_callers.php` records fungusgrove blargrot→contract start / contract-return stop (GetID loops + table-driven contract ids); waves continue until stop or caller death
- Literal `eq.spawn2` / `eq.unique_spawn` (and `quest::` equivalents) with numeric x/y/z into `quest_spawn` (file-wide scan); trade/say branches also keep dynamic-coord spawns with NULL coords
- Trade-branch spawns also store `source_npc_id` / `event_kind=trade` so quest pages can list co-spawns (counts + coords, or “dynamic location”)
- Literal `eq.move_to` / `e.self:MoveTo` / `e.self:CastToNPC():MoveTo` (including `eq.ChooseRandom` arms) into `quest_move_to`, from timer/spawn/combat/**waypoint** callbacks or `register_npc_event`
- File-wide `Ident:CastToNPC():MoveTo` / `Ident:MoveTo` when `Ident = eq.spawn2(npcId,…)` (or `unique_spawn`) in the same script — covers ring8-style charge helpers
- Literal `spawn2`/`unique_spawn` **pathgrid** (2nd arg when numeric) into `quest_spawn.pathgrid` for map polylines
- Literal `eq.set_timer("name", ms)` into `quest_npc_timer` (quest pages surface `depop` as script depop time)
- Literal `MovePC(zone, x, y, z[, h])` on the player (`e.other` / `e.self` / `CastToClient()`): annotated on say/`event_enter` branches and on turn-ins via `quest_trade.effect_notes` (non-literal destinations are hinted, not invented)

Scripts bind to `npc_types.id` the way the server loads them: `<npc_id>.lua`, or `<npc_name>.lua` matched against NPCs belonging to that zone (id range or a spawn point there). Classic scripts may also bind ids from `eq.register_npc_event` **that also belong to the zone**. Encounter scripts with named say/trade callbacks bind those NPC ids only (not every registered event target).

**Zone bestiary / Equipment (not quest Lua):** `zone.php` lists NPCs by `npc_types.id DIV 1000` and zone equipment from `loottable_id` → lootdrop → items. Encounter-only NPCs still appear in the bestiary (often marked `***` when they have no spawn2). Script-only loot modifiers (e.g. potime shadow `ClearItemList`) are overlay notes only — AllaClone does **not** invent Equipment rows from Lua.

Dry-run and final import summaries report aggregated `unsupported_hints` (by kind and top scripts). No schema change is required for diagnostics.

### Known unsupported patterns (not invented)

- Multiline `{...}` turn-in tables (`check_turn_in` / `count_handed_item`)
- Variable / concatenated item ids
- `eq.ChooseRandom` / `math.random` item slots (not recorded as guaranteed rewards; literal items with random coins may be kept with a partial hint)
- Dynamic spawn coords (`GetX()` etc.) for `quest_spawn` map points (death edges still record the NPC link with NULL coords)
- Dynamic `eq.move_to` / `:MoveTo` arguments (not invented); `eq.set_timer` durations built from unknown variables and per-wave counts driven by variable tables (e.g. Vadrel `WAVES[wave]`) stay NULL unless a manual overlay supplies them
- Handle `MoveTo` without a same-file `Ident = eq.spawn2(npcId,…)` assignment (e.g. MobByNpcTypeID locals) is not bound
- DB `spawn2.pathgrid` / `grid_entries` still apply; scripted grids also live on `quest_spawn.pathgrid`
- Helper death spawns beyond one call level, or helpers whose spawn NPC id cannot be bound from call args
- `eq.ChooseRandom` / non-literal NPC ids in death `spawn2` / `unique_spawn` when ChooseRandom args cannot all resolve to literal/local-const ints
- Nested wave / MOBS table registrations (`pairs`, `ipairs` of tables) — use manual overlays for phase notes; flat `ipairs(local_int_array)` still expands
- Signal / HP / timer–driven spawns (not death handlers) — potime uses `manual_potimeb.php` notes
- Inventing zone Equipment / loottable rows from Lua
- `register_npc_event` NPC ids that are bare loop variables **outside** `for _, id in ipairs(local_int_array)`
- Deep nesting beyond the indent heuristic

Treat summaries as approximate. Fixture tests live under `quests/tests/`.

### Zone death spawn events

`quests/zones.php?aZone=…` also summarizes classic `quest_death_spawn` edges (not only `encounters/*.lua` cards):

- Groups by source NPC; prefers multi-spawn / multi-edge chains (e.g. solrotower mini → flaming cauldron + ×3 DT warders)
- Collapses many-sources→≤2-target PH farms behind a `<details>` summary (e.g. akanon clockworks → Clockwork MM)
- Omits sources that are already non-`wave_type` members of a zone encounter (de-dupe vs encounter walkthroughs)
- **`potimeb`** links to the raid guide instead of dumping raw edges
- Widens the zone NPC list to include filtered death-spawn participants (sources + spawned), even with no say/trade/faction
- Wave-only encounter cards note that timed combat adds are separate from post-kill death spawns when both exist

### Quest spawn maps

Zone encounter cards (`quests/zones.php`) and NPC quest pages (`quests/index.php`) render Brewall Konva maps from **literal** coords already in MySQL:

- `quest_spawn` (including trade co-spawns, encounter-script spawns, and `pathgrid` when the spawn2 2nd arg is literal)
- `quest_script_edge` spawn2/unique_spawn rows with non-null x/y
- `quest_death_spawn` rows with literal coords (also plotted on the zone **Death spawn events** map when filtered groups have coords)
- Path polylines for **all** plotted quest NPCs: DB `spawn2` grids, `quest_spawn.pathgrid` → `grid_entries`, and `quest_move_to` / handle `MoveTo` destinations

Dynamic `GetX()` / ChooseRandom positions are never invented. **`potimeb` is excluded** from auto encounter / multi-NPC spawn aggregation. Curated P1–P6 wave/trial spawn maps (literal Lua pads via `potimeb_map_spawns()` / `potimeb_map_points_for()` in `manual_potimeb.php`) render on `zone.php?name=potimeb` with phase/wave selectors; the raid guide is embedded there (`#raid-guide`). Nontargetable bodytypes (11 / 60) are omitted from map pins unless flagged `becomes_targetable` (script unlock). Re-import Lua after extractor changes so maps pick up new `quest_move_to` / `pathgrid` rows. Cross-links: `zone.php?name=potimea|potimeb` and `quests/zones.php?aZone=…` point at the raid guide.

## Tables

Defined in `includes/sql/quests.sql` (`quest_npc`, `quest_trade*`, `quest_faction_*`, `quest_say_branch`, `quest_spawn`, `quest_death_spawn`, `quest_move_to`, `quest_npc_timer`, `quest_encounter`, `quest_encounter_member`, `quest_script_edge`, `quest_items`, `quest_import_meta`).
