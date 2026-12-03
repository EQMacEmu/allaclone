<?php
/**
 * Offline Lua quest ingest for AllaClone.
 *
 * Scans EQEmu quest scripts (*.lua), extracts turn-ins, rewards, faction hits,
 * standing gates, and say branches, then loads tool tables in the peq DB via
 * staging tables + RENAME TABLE swap. Live quest_* data is never DROPped first.
 * DDL auto-commits in MySQL. Schema upgrades may apply before staging; live
 * rows are replaced by one RENAME batch after validation. A later cleanup
 * failure does not undo that replacement.
 *
 * Usage:
 *   php import_lua_quests.php --quests /path/to/quests --host localhost --user root --pass root --db peq
 *   php import_lua_quests.php --quests /path/to/quests --zones qeynos,freporte
 *   php import_lua_quests.php --quests /path/to/quests --dry-run
 *   php import_lua_quests.php --quests /path/to/quests --force-incomplete
 *
 * Runtime site pages only query MySQL — they never call this script.
 */

if (PHP_SAPI !== 'cli') {
	fwrite(STDERR, "Run from CLI only.\n");
	exit(1);
}

require_once __DIR__ . '/lua_quest_extract.php';

$IMPORT_VERSION = defined('ALLACLONE_LUA_QUEST_EXTRACT') ? ALLACLONE_LUA_QUEST_EXTRACT : '1.1.0';

$opts = getopt('', array(
	'quests:',
	'host:',
	'user:',
	'pass:',
	'db:',
	'zones:',
	'help',
	'dry-run',
	'force-incomplete',
	'fail-after:', // test hook: staging_ready | mid_insert | validate
));

if (isset($opts['help']) || empty($opts['quests'])) {
	fwrite(STDOUT, "Usage: php import_lua_quests.php --quests <quest_root> [--host H] [--user U] [--pass P] [--db D] [--zones z1,z2] [--dry-run] [--force-incomplete]\n");
	fwrite(STDOUT, "Loads into staging tables then RENAME-swaps. Failures report whether replacement occurred.\n");
	fwrite(STDOUT, "DB settings fall back to ALLACLONE_DB_HOST / _USER / _PASS / _NAME, then localhost / root / root / peq.\n");
	exit(isset($opts['help']) ? 0 : 1);
}

$questRoot = rtrim(str_replace('\\', '/', $opts['quests']), '/');
if (!is_dir($questRoot)) {
	fwrite(STDERR, "Quest root not found: $questRoot\n");
	exit(1);
}

function cli_setting($opts, $flag, $envName, $default) {
	if (isset($opts[$flag])) {
		return $opts[$flag];
	}
	$env = getenv($envName);
	return ($env !== false) ? $env : $default;
}

$dbhost = cli_setting($opts, 'host', 'ALLACLONE_DB_HOST', 'localhost');
$dbuser = cli_setting($opts, 'user', 'ALLACLONE_DB_USER', 'root');
$dbpasswd = in_array('--pass=', $argv, true) ? '' : cli_setting($opts, 'pass', 'ALLACLONE_DB_PASS', 'root');
$dbname = cli_setting($opts, 'db', 'ALLACLONE_DB_NAME', 'peq');
$dryRun = isset($opts['dry-run']);
$forceIncomplete = isset($opts['force-incomplete']);
$failAfter = isset($opts['fail-after']) ? $opts['fail-after'] : '';
$zoneFilter = array();
if (!empty($opts['zones'])) {
	foreach (explode(',', $opts['zones']) as $z) {
		$z = trim($z);
		if ($z !== '') {
			$zoneFilter[strtolower($z)] = true;
		}
	}
}

mysqli_report(MYSQLI_REPORT_OFF);
$db = @mysqli_connect($dbhost, $dbuser, $dbpasswd, $dbname);
if (!$db) {
	fwrite(STDERR, "MySQL connect failed: " . mysqli_connect_error() . "\n");
	exit(1);
}
mysqli_set_charset($db, 'latin1');

function sql_escape($db, $s) {
	return mysqli_real_escape_string($db, $s);
}

function sql_or_die($db, $sql, $context) {
	$ok = mysqli_query($db, $sql);
	if (!$ok) {
		throw new RuntimeException("$context: " . mysqli_error($db) . "\nSQL: $sql");
	}
	return $ok;
}

function load_npc_maps($db) {
	$maps = array('by_id' => array(), 'exact' => array(), 'norm' => array());
	$q = "SELECT n.id, n.name,
		IFNULL(nf.primaryfaction, 0) AS primary_faction_id
		FROM npc_types n
		LEFT JOIN npc_faction nf ON nf.id = n.npc_faction_id";
	$res = mysqli_query($db, $q);
	if (!$res) {
		fwrite(STDERR, "Failed loading npc_types: " . mysqli_error($db) . "\n");
		exit(1);
	}
	while ($row = mysqli_fetch_assoc($res)) {
		$id = (int)$row['id'];
		$maps['by_id'][$id] = array(
			'id' => $id,
			'name' => $row['name'],
			'primary_faction_id' => (int)$row['primary_faction_id'],
		);
		$maps['exact'][$row['name']][] = $id;
		$key = normalize_npc_key($row['name']);
		if ($key !== '') {
			$maps['norm'][$key][] = $id;
		}
	}
	mysqli_free_result($res);
	return $maps;
}

function load_zone_ids($db) {
	$zones = array();
	$res = mysqli_query($db, "SELECT short_name, zoneidnumber FROM zone");
	if (!$res) {
		fwrite(STDERR, "Failed loading zone: " . mysqli_error($db) . "\n");
		exit(1);
	}
	while ($row = mysqli_fetch_assoc($res)) {
		$zones[strtolower($row['short_name'])] = (int)$row['zoneidnumber'];
	}
	mysqli_free_result($res);
	return $zones;
}

function load_npc_spawn_zones($db) {
	$spawnZones = array();
	$res = mysqli_query($db, "SELECT DISTINCT se.npcID, s2.zone
		FROM spawnentry se
		JOIN spawn2 s2 ON s2.spawngroupID = se.spawngroupID");
	if (!$res) {
		fwrite(STDERR, "Failed loading spawn zones: " . mysqli_error($db) . "\n");
		exit(1);
	}
	while ($row = mysqli_fetch_row($res)) {
		$spawnZones[(int)$row[0]][strtolower($row[1])] = true;
	}
	mysqli_free_result($res);
	return $spawnZones;
}

function load_item_ids($db) {
	$set = array();
	$res = mysqli_query($db, "SELECT id FROM items");
	if (!$res) {
		fwrite(STDERR, "Failed loading items: " . mysqli_error($db) . "\n");
		exit(1);
	}
	while ($row = mysqli_fetch_assoc($res)) {
		$set[(int)$row['id']] = true;
	}
	mysqli_free_result($res);
	return $set;
}

function load_faction_ids($db) {
	$set = array();
	$res = mysqli_query($db, "SELECT id FROM faction_list");
	if (!$res) {
		fwrite(STDERR, "Failed loading faction_list: " . mysqli_error($db) . "\n");
		exit(1);
	}
	while ($row = mysqli_fetch_assoc($res)) {
		$set[(int)$row['id']] = true;
	}
	mysqli_free_result($res);
	return $set;
}

$QUEST_TABLES = array(
	'quest_trade_item',
	'quest_faction_hit',
	'quest_faction_req',
	'quest_say_branch',
	'quest_trade',
	'quest_spawn',
	'quest_death_spawn',
	'quest_move_to',
	'quest_npc_timer',
	'quest_script_edge',
	'quest_encounter_wave',
	'quest_encounter_member',
	'quest_encounter',
	'quest_npc',
	'quest_items',
	'quest_import_meta',
);

function table_exists($db, $name) {
	$res = mysqli_query($db, "SHOW TABLES LIKE '" . mysqli_real_escape_string($db, $name) . "'");
	$ok = ($res && mysqli_num_rows($res) > 0);
	if ($res) {
		mysqli_free_result($res);
	}
	return $ok;
}

/**
 * True when live quest_items is the pre-npc_id schema
 * (PRIMARY KEY (item_id, npc, zone) without npc_id), or otherwise not the
 * current (item_id, npc_id, zone) primary key. Never mutates the live table.
 */
function quest_items_is_legacy($db) {
	if (!table_exists($db, 'quest_items')) {
		return false;
	}
	$res = mysqli_query($db, "SHOW COLUMNS FROM quest_items LIKE 'npc_id'");
	$hasNpcId = ($res && mysqli_num_rows($res) > 0);
	if ($res) {
		mysqli_free_result($res);
	}
	if (!$hasNpcId) {
		return true;
	}
	$res = mysqli_query($db, "SHOW KEYS FROM quest_items WHERE Key_name='PRIMARY'");
	$pk = array();
	while ($res && ($row = mysqli_fetch_assoc($res))) {
		$pk[(int)$row['Seq_in_index']] = $row['Column_name'];
	}
	if ($res) {
		mysqli_free_result($res);
	}
	ksort($pk);
	$expected = array(1 => 'item_id', 2 => 'npc_id', 3 => 'zone');
	return $pk !== $expected;
}

/** New-schema DDL for quest_items_stg (matches includes/sql/quests.sql). */
function quest_items_stg_new_ddl() {
	return "CREATE TABLE `quest_items_stg` (
  `item_id` int(11) NOT NULL DEFAULT '0',
  `npc` varchar(64) NOT NULL DEFAULT '',
  `zone` varchar(64) NOT NULL DEFAULT '',
  `npc_id` int(11) NOT NULL DEFAULT '0',
  `rewarded` tinyint(4) NOT NULL DEFAULT '0',
  `handed` tinyint(4) NOT NULL DEFAULT '0',
  PRIMARY KEY (`item_id`,`npc_id`,`zone`),
  KEY `item_id` (`item_id`),
  KEY `npc_id` (`npc_id`)
) ENGINE=MyISAM DEFAULT CHARSET=latin1";
}

/**
 * Resolve legacy quest_items.npc + zone to npc_types.id.
 * Prefers an existing quest_npc row, then npc_types that spawn in the zone.
 * Returns 0 when unresolved (caller must omit the row; never invent npc_id=0).
 */
function resolve_legacy_quest_item_npc_id($db, $npcName, $zone) {
	$npcName = (string)$npcName;
	$zone = (string)$zone;
	if ($npcName === '' || $zone === '') {
		return 0;
	}
	$escName = mysqli_real_escape_string($db, $npcName);
	$escUnder = mysqli_real_escape_string($db, str_replace(' ', '_', $npcName));
	$escZone = mysqli_real_escape_string($db, $zone);

	if (table_exists($db, 'quest_npc')) {
		$q = "SELECT npc_id FROM quest_npc
			WHERE LOWER(zone_short)=LOWER('$escZone')
			AND (npc_name='$escName' OR npc_name='$escUnder')
			LIMIT 1";
		$r = mysqli_query($db, $q);
		$row = $r ? mysqli_fetch_assoc($r) : null;
		if ($r) {
			mysqli_free_result($r);
		}
		if ($row && (int)$row['npc_id'] > 0) {
			return (int)$row['npc_id'];
		}
	}

	if (table_exists($db, 'npc_types') && table_exists($db, 'spawnentry') && table_exists($db, 'spawn2')) {
		$q = "SELECT nt.id FROM npc_types nt
			INNER JOIN spawnentry se ON se.npcID = nt.id
			INNER JOIN spawn2 s2 ON s2.spawngroupID = se.spawngroupID AND LOWER(s2.zone)=LOWER('$escZone')
			WHERE nt.name='$escName' OR nt.name='$escUnder'
			LIMIT 1";
		$r = mysqli_query($db, $q);
		$row = $r ? mysqli_fetch_assoc($r) : null;
		if ($r) {
			mysqli_free_result($r);
		}
		if ($row && (int)$row['id'] > 0) {
			return (int)$row['id'];
		}
	}

	return 0;
}

/**
 * Copy non-filtered quest_items into staging with an explicit column list.
 * Legacy live rows are resolved to npc_id; unresolved names are omitted and counted.
 */
function seed_quest_items_stg_from_live($db, $notIn) {
	$copied = 0;
	$skipped = 0;
	if (quest_items_is_legacy($db)) {
		$r = mysqli_query($db, "SELECT item_id, npc, zone, rewarded, handed FROM quest_items WHERE LOWER(zone) NOT IN ($notIn)");
		if (!$r) {
			throw new RuntimeException('seed legacy quest_items select: ' . mysqli_error($db));
		}
		while ($row = mysqli_fetch_assoc($r)) {
			$npcId = resolve_legacy_quest_item_npc_id($db, $row['npc'], $row['zone']);
			if ($npcId <= 0) {
				$skipped++;
				continue;
			}
			$iid = (int)$row['item_id'];
			$npc = sql_escape($db, substr((string)$row['npc'], 0, 64));
			$zone = sql_escape($db, substr((string)$row['zone'], 0, 64));
			$rw = (int)$row['rewarded'] ? 1 : 0;
			$hd = (int)$row['handed'] ? 1 : 0;
			sql_or_die($db, "INSERT INTO quest_items_stg (item_id,npc,zone,npc_id,rewarded,handed)
				VALUES ($iid,'$npc','$zone',$npcId,$rw,$hd)
				ON DUPLICATE KEY UPDATE rewarded=GREATEST(rewarded,$rw), handed=GREATEST(handed,$hd)",
				'seed legacy quest_items_stg');
			$copied++;
		}
		mysqli_free_result($r);
		fwrite(STDOUT, "Seeded quest_items from legacy schema: copied=$copied skipped_unresolved=$skipped\n");
		if ($skipped > 0) {
			fwrite(STDOUT, "  Note: unresolved legacy quest_items rows are omitted from staging and will not survive a successful swap.\n");
		}
		return;
	}

	sql_or_die($db, "INSERT INTO quest_items_stg (item_id,npc,zone,npc_id,rewarded,handed)
		SELECT item_id,npc,zone,npc_id,rewarded,handed FROM quest_items WHERE LOWER(zone) NOT IN ($notIn)",
		'seed quest_items_stg');
}

function ensure_live_schema($db) {
	$schema = dirname(__DIR__) . '/includes/sql/quests.sql';
	if (!is_file($schema)) {
		throw new RuntimeException("Missing schema: $schema");
	}
	$sql = file_get_contents($schema);
	if ($sql === false) {
		throw new RuntimeException("Cannot read schema: $schema");
	}
	if (!mysqli_multi_query($db, $sql)) {
		throw new RuntimeException("Schema apply failed: " . mysqli_error($db));
	}
	do {
		if ($result = mysqli_store_result($db)) {
			mysqli_free_result($result);
		}
		if (mysqli_errno($db)) {
			throw new RuntimeException("Schema statement failed: " . mysqli_error($db));
		}
	} while (mysqli_more_results($db) && mysqli_next_result($db));
	if (mysqli_errno($db)) {
		throw new RuntimeException("Schema drain failed: " . mysqli_error($db));
	}
	// Upgrade older installs missing give_* / effect_notes columns.
	$needInt = array('give_copper', 'give_silver', 'give_gold', 'give_platinum');
	$res = mysqli_query($db, "SHOW COLUMNS FROM quest_trade");
	$have = array();
	if ($res) {
		while ($row = mysqli_fetch_assoc($res)) {
			$have[$row['Field']] = true;
		}
		mysqli_free_result($res);
	}
	foreach ($needInt as $col) {
		if (!isset($have[$col])) {
			sql_or_die($db, "ALTER TABLE quest_trade ADD COLUMN `$col` int(11) NOT NULL DEFAULT '0'", "alter quest_trade.$col");
		}
	}
	if (!isset($have['effect_notes'])) {
		sql_or_die($db, "ALTER TABLE quest_trade ADD COLUMN `effect_notes` varchar(512) NOT NULL DEFAULT ''", "alter quest_trade.effect_notes");
	}
	// Upgrade quest_import_meta counts for encounters / script edges.
	if (table_exists($db, 'quest_import_meta')) {
		$res = mysqli_query($db, "SHOW COLUMNS FROM quest_import_meta");
		$metaHave = array();
		if ($res) {
			while ($row = mysqli_fetch_assoc($res)) {
				$metaHave[$row['Field']] = true;
			}
			mysqli_free_result($res);
		}
		if (!isset($metaHave['encounter_count'])) {
			sql_or_die($db, "ALTER TABLE quest_import_meta ADD COLUMN `encounter_count` int(11) NOT NULL DEFAULT '0'", "alter quest_import_meta.encounter_count");
		}
		if (!isset($metaHave['edge_count'])) {
			sql_or_die($db, "ALTER TABLE quest_import_meta ADD COLUMN `edge_count` int(11) NOT NULL DEFAULT '0'", "alter quest_import_meta.edge_count");
		}
	}
	// Upgrade quest_spawn with co-spawn source columns.
	if (table_exists($db, 'quest_spawn')) {
		$res = mysqli_query($db, "SHOW COLUMNS FROM quest_spawn");
		$spawnHave = array();
		if ($res) {
			while ($row = mysqli_fetch_assoc($res)) {
				$spawnHave[$row['Field']] = true;
			}
			mysqli_free_result($res);
		}
		if (!isset($spawnHave['source_npc_id'])) {
			sql_or_die($db, "ALTER TABLE quest_spawn ADD COLUMN `source_npc_id` int(11) NOT NULL DEFAULT '0'", "alter quest_spawn.source_npc_id");
			sql_or_die($db, "ALTER TABLE quest_spawn ADD KEY `source_npc_id` (`source_npc_id`)", "alter quest_spawn.source_npc_id key");
		}
		if (!isset($spawnHave['event_kind'])) {
			sql_or_die($db, "ALTER TABLE quest_spawn ADD COLUMN `event_kind` varchar(32) NOT NULL DEFAULT ''", "alter quest_spawn.event_kind");
		}
		if (!isset($spawnHave['pathgrid'])) {
			sql_or_die($db, "ALTER TABLE quest_spawn ADD COLUMN `pathgrid` int(11) NOT NULL DEFAULT '0'", "alter quest_spawn.pathgrid");
		}
		foreach (array('min_x', 'max_x', 'min_y', 'max_y') as $boxCol) {
			if (!isset($spawnHave[$boxCol])) {
				sql_or_die($db, "ALTER TABLE quest_spawn ADD COLUMN `$boxCol` double DEFAULT NULL", "alter quest_spawn.$boxCol");
			}
		}
		// Allow NULL coords for dynamic GetX trade/event spawns (match quest_death_spawn).
		foreach (array('x', 'y', 'z', 'heading') as $coordCol) {
			if (!isset($spawnHave[$coordCol])) {
				continue;
			}
			$ci = mysqli_query($db, "SHOW COLUMNS FROM quest_spawn LIKE '$coordCol'");
			$crow = $ci ? mysqli_fetch_assoc($ci) : null;
			if ($ci) {
				mysqli_free_result($ci);
			}
			if ($crow && stripos($crow['Null'], 'YES') === false) {
				sql_or_die($db, "ALTER TABLE quest_spawn MODIFY COLUMN `$coordCol` double DEFAULT NULL", "alter quest_spawn.$coordCol nullable");
			}
		}
	}
}

function drop_staging_tables($db, $tables) {
	foreach ($tables as $t) {
		sql_or_die($db, "DROP TABLE IF EXISTS `{$t}_stg`", "drop {$t}_stg");
	}
}

function drop_old_tables($db, $tables) {
	foreach ($tables as $t) {
		sql_or_die($db, "DROP TABLE IF EXISTS `{$t}_old`", "drop {$t}_old");
	}
}

function create_staging_tables($db, $tables) {
	$legacyItems = quest_items_is_legacy($db);
	if ($legacyItems) {
		fwrite(STDOUT, "Detected legacy quest_items schema (no npc_id / old PK); staging will use the new schema without altering live tables until swap.\n");
	}
	foreach ($tables as $t) {
		if (!table_exists($db, $t)) {
			throw new RuntimeException("Live table missing after schema ensure: $t");
		}
		if ($t === 'quest_items' && $legacyItems) {
			// Do not CREATE LIKE the legacy live table — build new-schema staging instead.
			sql_or_die($db, quest_items_stg_new_ddl(), "create quest_items_stg (new schema)");
		} else {
			sql_or_die($db, "CREATE TABLE `{$t}_stg` LIKE `$t`", "create {$t}_stg");
		}
	}
}

function seed_staging_from_live_except_zones($db, $zoneFilter) {
	if (!$zoneFilter) {
		return;
	}
	$zoneList = array();
	foreach (array_keys($zoneFilter) as $z) {
		$zoneList[] = "'" . mysqli_real_escape_string($db, $z) . "'";
	}
	$notIn = implode(',', $zoneList);

	// Copy NPCs (and dependents) for zones outside the filter.
	sql_or_die($db, "INSERT INTO quest_npc_stg SELECT * FROM quest_npc WHERE LOWER(zone_short) NOT IN ($notIn)", "seed quest_npc_stg");
	sql_or_die($db, "INSERT INTO quest_trade_stg SELECT t.* FROM quest_trade t
		JOIN quest_npc n ON n.id = t.quest_npc_id
		WHERE LOWER(n.zone_short) NOT IN ($notIn)", "seed quest_trade_stg");
	sql_or_die($db, "INSERT INTO quest_trade_item_stg SELECT ti.* FROM quest_trade_item ti
		JOIN quest_trade t ON t.id = ti.trade_id
		JOIN quest_npc n ON n.id = t.quest_npc_id
		WHERE LOWER(n.zone_short) NOT IN ($notIn)", "seed quest_trade_item_stg");
	sql_or_die($db, "INSERT INTO quest_faction_hit_stg SELECT h.* FROM quest_faction_hit h
		JOIN quest_npc n ON n.id = h.quest_npc_id
		WHERE LOWER(n.zone_short) NOT IN ($notIn)", "seed quest_faction_hit_stg");
	sql_or_die($db, "INSERT INTO quest_faction_req_stg SELECT r.* FROM quest_faction_req r
		JOIN quest_npc n ON n.id = r.quest_npc_id
		WHERE LOWER(n.zone_short) NOT IN ($notIn)", "seed quest_faction_req_stg");
	sql_or_die($db, "INSERT INTO quest_say_branch_stg SELECT s.* FROM quest_say_branch s
		JOIN quest_npc n ON n.id = s.quest_npc_id
		WHERE LOWER(n.zone_short) NOT IN ($notIn)", "seed quest_say_branch_stg");
	sql_or_die($db, "INSERT INTO quest_spawn_stg SELECT * FROM quest_spawn WHERE LOWER(zone_short) NOT IN ($notIn)", "seed quest_spawn_stg");
	sql_or_die($db, "INSERT INTO quest_death_spawn_stg SELECT * FROM quest_death_spawn WHERE LOWER(zone_short) NOT IN ($notIn)", "seed quest_death_spawn_stg");
	if (table_exists($db, 'quest_move_to')) {
		sql_or_die($db, "INSERT INTO quest_move_to_stg SELECT * FROM quest_move_to WHERE LOWER(zone_short) NOT IN ($notIn)", "seed quest_move_to_stg");
	}
	if (table_exists($db, 'quest_npc_timer')) {
		sql_or_die($db, "INSERT INTO quest_npc_timer_stg SELECT * FROM quest_npc_timer WHERE LOWER(zone_short) NOT IN ($notIn)", "seed quest_npc_timer_stg");
	}
	if (table_exists($db, 'quest_encounter')) {
		sql_or_die($db, "INSERT INTO quest_encounter_stg SELECT * FROM quest_encounter WHERE LOWER(zone_short) NOT IN ($notIn)", "seed quest_encounter_stg");
		sql_or_die($db, "INSERT INTO quest_encounter_member_stg SELECT m.* FROM quest_encounter_member m
			JOIN quest_encounter e ON e.id = m.encounter_id
			WHERE LOWER(e.zone_short) NOT IN ($notIn)", "seed quest_encounter_member_stg");
		sql_or_die($db, "INSERT INTO quest_script_edge_stg SELECT * FROM quest_script_edge WHERE LOWER(zone_short) NOT IN ($notIn)", "seed quest_script_edge_stg");
		if (table_exists($db, 'quest_encounter_wave')) {
			sql_or_die($db, "INSERT INTO quest_encounter_wave_stg SELECT w.* FROM quest_encounter_wave w
				JOIN quest_encounter e ON e.id = w.encounter_id
				WHERE LOWER(e.zone_short) NOT IN ($notIn)", "seed quest_encounter_wave_stg");
		}
	}
	seed_quest_items_stg_from_live($db, $notIn);
}

function live_meta_counts($db) {
	$out = array('npc_count' => 0, 'trade_count' => 0, 'spawn_count' => 0);
	if (!table_exists($db, 'quest_npc')) {
		return $out;
	}
	$r = mysqli_query($db, "SELECT COUNT(*) AS c FROM quest_npc");
	if ($r && ($row = mysqli_fetch_assoc($r))) {
		$out['npc_count'] = (int)$row['c'];
	}
	if ($r) mysqli_free_result($r);
	$r = mysqli_query($db, "SELECT COUNT(*) AS c FROM quest_trade");
	if ($r && ($row = mysqli_fetch_assoc($r))) {
		$out['trade_count'] = (int)$row['c'];
	}
	if ($r) mysqli_free_result($r);
	$r = mysqli_query($db, "SELECT COUNT(*) AS c FROM quest_spawn");
	if ($r && ($row = mysqli_fetch_assoc($r))) {
		$out['spawn_count'] = (int)$row['c'];
	}
	if ($r) mysqli_free_result($r);
	return $out;
}

function staging_counts($db) {
	$out = array();
	foreach (array('quest_npc', 'quest_trade', 'quest_say_branch', 'quest_spawn', 'quest_death_spawn', 'quest_move_to', 'quest_npc_timer', 'quest_encounter', 'quest_script_edge', 'quest_encounter_wave', 'quest_items') as $t) {
		if (!table_exists($db, $t . '_stg') && !table_exists($db, $t)) {
			$out[$t] = 0;
			continue;
		}
		$r = mysqli_query($db, "SELECT COUNT(*) AS c FROM `{$t}_stg`");
		$out[$t] = ($r && ($row = mysqli_fetch_assoc($r))) ? (int)$row['c'] : 0;
		if ($r) mysqli_free_result($r);
	}
	return $out;
}

/**
 * Merge a quest_spawn candidate into $spawnRows (dedupe on zone|npc|x|y|z).
 * Prefer source_npc_id > 0 when upgrading an unscoped literal row.
 */
function merge_quest_spawn_row(&$spawnRows, $sp) {
	$zn = isset($sp['zone_short']) ? $sp['zone_short'] : '';
	$xKey = (isset($sp['x']) && $sp['x'] !== null && $sp['x'] !== '') ? $sp['x'] : 'null';
	$yKey = (isset($sp['y']) && $sp['y'] !== null && $sp['y'] !== '') ? $sp['y'] : 'null';
	$zKey = (isset($sp['z']) && $sp['z'] !== null && $sp['z'] !== '') ? $sp['z'] : 'null';
	$sk = $zn . '|' . $sp['npc_id'] . '|' . $xKey . '|' . $yKey . '|' . $zKey;
	if (isset($sp['min_x'], $sp['max_x'], $sp['min_y'], $sp['max_y'])
		&& $sp['min_x'] !== null && $sp['max_x'] !== null && $sp['min_y'] !== null && $sp['max_y'] !== null) {
		$sk .= '|box:' . $sp['min_x'] . ',' . $sp['max_x'] . ',' . $sp['min_y'] . ',' . $sp['max_y'];
	}
	if (!isset($spawnRows[$sk])) {
		if (!isset($sp['source_npc_id'])) {
			$sp['source_npc_id'] = 0;
		}
		if (!isset($sp['event_kind'])) {
			$sp['event_kind'] = '';
		}
		if (!isset($sp['pathgrid'])) {
			$sp['pathgrid'] = 0;
		}
		$spawnRows[$sk] = $sp;
		return;
	}
	$src = isset($sp['source_npc_id']) ? (int)$sp['source_npc_id'] : 0;
	if ($src > 0 && (int)$spawnRows[$sk]['source_npc_id'] === 0) {
		$spawnRows[$sk]['source_npc_id'] = $src;
		$spawnRows[$sk]['event_kind'] = isset($sp['event_kind']) ? $sp['event_kind'] : '';
		if (!empty($sp['call_kind'])) {
			$spawnRows[$sk]['call_kind'] = $sp['call_kind'];
		}
		if (!empty($sp['script_file'])) {
			$spawnRows[$sk]['script_file'] = $sp['script_file'];
			$spawnRows[$sk]['line_no'] = isset($sp['line_no']) ? (int)$sp['line_no'] : 0;
		}
	}
	$pg = isset($sp['pathgrid']) ? (int)$sp['pathgrid'] : 0;
	if ($pg > 0 && (int)(isset($spawnRows[$sk]['pathgrid']) ? $spawnRows[$sk]['pathgrid'] : 0) === 0) {
		$spawnRows[$sk]['pathgrid'] = $pg;
	}
}

/** Collect trade-branch spawn rows tagged with the trading NPC as source. */
function collect_trade_spawn_rows(&$spawnRows, $zn, $sourceNpcId, $trades) {
	$sourceNpcId = (int)$sourceNpcId;
	if ($sourceNpcId <= 0 || !is_array($trades)) {
		return;
	}
	foreach ($trades as $t) {
		if (empty($t['spawns']) || !is_array($t['spawns'])) {
			continue;
		}
		foreach ($t['spawns'] as $sp) {
			$sp['zone_short'] = $zn;
			$sp['source_npc_id'] = $sourceNpcId;
			$sp['event_kind'] = 'trade';
			merge_quest_spawn_row($spawnRows, $sp);
		}
	}
}

/**
 * Ensure quest_npc rows for NPCs referenced by quest_spawn / move_to / npc_timer.
 * Encounter wave_type members are otherwise skipped and have no quest detail page.
 */
function ensure_quest_npcs_from_script_geo(&$npcRows, $spawnRows, $moveToRows, $npcTimerRows, $npcMaps, $zoneIds, $spawnZones) {
	$candidates = array(); // zone|npc => [zone, npc, script]
	$add = function ($zn, $npcId, $script) use (&$candidates) {
		$zn = (string)$zn;
		$npcId = (int)$npcId;
		if ($zn === '' || $npcId <= 0) {
			return;
		}
		$key = $zn . '|' . $npcId;
		if (!isset($candidates[$key])) {
			$candidates[$key] = array($zn, $npcId, $script);
		} elseif ($script !== '' && $candidates[$key][2] === '') {
			$candidates[$key][2] = $script;
		}
	};
	foreach ($spawnRows as $sp) {
		$script = isset($sp['script_file']) ? $sp['script_file'] : '';
		$add($sp['zone_short'], $sp['npc_id'], $script);
		if (!empty($sp['source_npc_id'])) {
			$add($sp['zone_short'], $sp['source_npc_id'], $script);
		}
	}
	foreach ($moveToRows as $mt) {
		$add($mt['zone_short'], $mt['npc_id'], isset($mt['script_file']) ? $mt['script_file'] : '');
	}
	foreach ($npcTimerRows as $tm) {
		$add($tm['zone_short'], $tm['npc_id'], isset($tm['script_file']) ? $tm['script_file'] : '');
	}
	foreach ($candidates as $pair) {
		list($zn, $npcId, $script) = $pair;
		if (!isset($npcMaps['by_id'][$npcId])) {
			continue;
		}
		if (!npc_in_zone($npcId, $zn, $zoneIds, $spawnZones)) {
			continue;
		}
		ensure_quest_npc_row($npcRows, $zn, $npcId, $npcMaps['by_id'][$npcId], $script);
	}
}

function validate_staging($db, $zoneFilter, $forceIncomplete, $prior) {
	$counts = staging_counts($db);
	if ($counts['quest_npc'] === 0 && !$forceIncomplete) {
		throw new RuntimeException("Staging has 0 quest NPCs; refusing to replace live data (use --force-incomplete to override).");
	}
	// Full import completeness vs prior live.
	if (!$zoneFilter && $prior['npc_count'] > 0 && !$forceIncomplete) {
		$minNpcs = (int)max(1, floor($prior['npc_count'] * 0.5));
		if ($counts['quest_npc'] < $minNpcs) {
			throw new RuntimeException("Staging NPC count {$counts['quest_npc']} < 50% of prior {$prior['npc_count']} (use --force-incomplete).");
		}
		if ($prior['trade_count'] > 10 && $counts['quest_trade'] === 0) {
			throw new RuntimeException("Staging has 0 trades but prior had {$prior['trade_count']} (use --force-incomplete).");
		}
	}
	return $counts;
}

function swap_staging_to_live($db, $tables, &$liveReplaced) {
	$parts = array();
	foreach ($tables as $t) {
		$parts[] = "`$t` TO `{$t}_old`";
		$parts[] = "`{$t}_stg` TO `$t`";
	}
	sql_or_die($db, "RENAME TABLE " . implode(', ', $parts), "RENAME swap");
	$liveReplaced = true;
	drop_old_tables($db, $tables);
}

function content_signature($npcRows, $spawnRows, $deathSpawnRows = array(), $encounterRows = array(), $scriptEdgeRows = array()) {
	$bits = array();
	$keys = array_keys($npcRows);
	sort($keys);
	foreach ($keys as $k) {
		$bits[] = $k . ':' . count($npcRows[$k]['trades']) . ':' . count($npcRows[$k]['say_branches']);
	}
	$sk = array_keys($spawnRows);
	sort($sk);
	$bits[] = 'spawns:' . implode(',', $sk);
	$dk = array_keys($deathSpawnRows);
	sort($dk);
	$bits[] = 'death_spawns:' . implode(',', $dk);
	$ek = array_keys($encounterRows);
	sort($ek);
	$bits[] = 'encounters:' . implode(',', $ek);
	$bits[] = 'edges:' . count($scriptEdgeRows);
	$waveN = 0;
	foreach ($encounterRows as $er) {
		$waveN += isset($er['waves']) ? count($er['waves']) : 0;
	}
	$bits[] = 'waves:' . $waveN;
	return substr(sha1(implode(';', $bits)), 0, 16);
}

fwrite(STDOUT, "Loading npc_types / zones / spawns / items / faction_list...\n");
$npcMaps = load_npc_maps($db);
$zoneIds = load_zone_ids($db);
$spawnZones = load_npc_spawn_zones($db);
$itemIds = load_item_ids($db);
$factionIds = load_faction_ids($db);
fwrite(STDOUT, "  npcs=" . count($npcMaps['by_id']) . " zones=" . count($zoneIds) . " items=" . count($itemIds) . " factions=" . count($factionIds) . "\n");

$prior = live_meta_counts($db);

$zones = list_zone_dirs($questRoot, $zoneFilter);
if ($zoneFilter && count($zones) === 0) {
	fwrite(STDERR, "No matching zone directories for --zones filter.\n");
	mysqli_close($db);
	exit(1);
}

$stats = array(
	'zones' => 0, 'npcs' => 0, 'trades' => 0, 'says' => 0, 'hits' => 0, 'reqs' => 0,
	'skipped_items' => 0, 'spawns' => 0, 'death_spawns' => 0, 'skipped_bindings' => 0,
	'encounters' => 0, 'script_edges' => 0, 'move_tos' => 0, 'npc_timers' => 0, 'waves' => 0,
);

$npcRows = array();
$spawnRows = array();
$deathSpawnRows = array();
$moveToRows = array(); // key zone|npc|x|y|z|choose|line
$npcTimerRows = array(); // key zone|npc|timer|ms|line
$encounterRows = array(); // key zone|encounter_key => row
$scriptEdgeRows = array(); // list
$allUnsupportedHints = array();

/**
 * Attribute parsed death→spawn edges to zone NPC sources and collect rows.
 * Named edges use source_npc_id; classic (null source) use stem targets.
 */
function collect_death_spawn_rows(&$deathSpawnRows, &$npcRows, $zn, $edges, $stemTargets, $npcMaps, $zoneIds, $spawnZones, $scriptRel) {
	foreach ($edges as $edge) {
		$sources = array();
		if ($edge['source_npc_id'] !== null) {
			$sid = (int)$edge['source_npc_id'];
			if (npc_in_zone($sid, $zn, $zoneIds, $spawnZones) && isset($npcMaps['by_id'][$sid])) {
				$sources[$sid] = $npcMaps['by_id'][$sid];
			}
		} else {
			$sources = $stemTargets;
		}
		foreach ($sources as $sid => $meta) {
			ensure_quest_npc_row($npcRows, $zn, $sid, $meta, $scriptRel);
			$dk = $zn . '|' . $sid . '|' . $edge['spawned_npc_id'] . '|' . $edge['line_no'] . '|' . $edge['call_kind'];
			if (isset($deathSpawnRows[$dk])) {
				continue;
			}
			$row = $edge;
			$row['zone_short'] = $zn;
			$row['source_npc_id'] = $sid;
			$deathSpawnRows[$dk] = $row;
		}
	}
}

function ensure_quest_npc_row(&$npcRows, $zn, $npcId, $meta, $scriptRel) {
	$key = $zn . '|' . $npcId;
	if (!isset($npcRows[$key])) {
		$npcRows[$key] = array(
			'zone_short' => $zn,
			'npc_id' => $npcId,
			'npc_name' => $meta['name'],
			'primary_faction_id' => $meta['primary_faction_id'],
			'script_paths' => array(),
			'trades' => array(),
			'trade_fps' => array(),
			'faction_hits' => array(),
			'faction_reqs' => array(),
			'say_branches' => array(),
		);
	}
	$npcRows[$key]['script_paths'][$scriptRel] = true;
	return $key;
}

function attach_trades_to_npc(&$npcRows, $key, $trades) {
	foreach ($trades as $t) {
		if (!isset($t['give_currency'])) {
			$t['give_currency'] = array('copper' => 0, 'silver' => 0, 'gold' => 0, 'platinum' => 0);
		}
		$fp = trade_fingerprint($t);
		if (isset($npcRows[$key]['trade_fps'][$fp])) {
			continue;
		}
		$npcRows[$key]['trade_fps'][$fp] = true;
		$npcRows[$key]['trades'][] = $t;
	}
}

/**
 * Collect encounter identity, members, and script edges from a parse result.
 * Primary members (non-wave_type) get quest_npc rows when present in npc_types.
 */
function collect_encounter_rows(&$encounterRows, &$scriptEdgeRows, &$npcRows, &$spawnRows, $zn, $parsed, $npcMaps, $zoneIds, $spawnZones, $scriptRel) {
	if (empty($parsed['encounter']) || empty($parsed['encounter']['encounter_key'])) {
		return;
	}
	$enc = $parsed['encounter'];
	$ek = $zn . '|' . $enc['encounter_key'];
	if (!isset($encounterRows[$ek])) {
		$encounterRows[$ek] = array(
			'zone_short' => $zn,
			'encounter_key' => $enc['encounter_key'],
			'display_name' => $enc['display_name'],
			'script_file' => $enc['script_file'],
			'members' => array(), // npc_id => role
			'waves' => array(),
		);
	}
	if (!empty($parsed['encounter_waves']) && is_array($parsed['encounter_waves'])) {
		foreach ($parsed['encounter_waves'] as $w) {
			$wk = $w['kind'] . '|' . $w['timer_name'] . '|' . (isset($w['after_timer']) ? $w['after_timer'] : '') . '|'
				. (isset($w['min_ms']) ? $w['min_ms'] : '') . '|' . (isset($w['max_ms']) ? $w['max_ms'] : '') . '|'
				. (isset($w['count_min']) ? $w['count_min'] : '') . '|' . (isset($w['count_max']) ? $w['count_max'] : '');
			$encounterRows[$ek]['waves'][$wk] = $w;
		}
	}
	foreach ($parsed['encounter_members'] as $m) {
		$npcId = (int)$m['npc_id'];
		$role = $m['role'];
		if (!isset($encounterRows[$ek]['members'][$npcId]) || $role !== 'wave_type') {
			// Prefer more specific roles over wave_type
			if (!isset($encounterRows[$ek]['members'][$npcId])
				|| $encounterRows[$ek]['members'][$npcId] === 'member'
				|| $encounterRows[$ek]['members'][$npcId] === 'wave_type') {
				$encounterRows[$ek]['members'][$npcId] = $role;
			}
		}
		if ($role === 'wave_type') {
			continue;
		}
		if (!npc_in_zone($npcId, $zn, $zoneIds, $spawnZones) || !isset($npcMaps['by_id'][$npcId])) {
			continue;
		}
		ensure_quest_npc_row($npcRows, $zn, $npcId, $npcMaps['by_id'][$npcId], $scriptRel);
	}
	foreach ($parsed['script_edges'] as $edge) {
		$row = $edge;
		$row['zone_short'] = $zn;
		$row['encounter_key'] = $enc['encounter_key'];
		$scriptEdgeRows[] = $row;

		// Mirror concrete-coord encounter spawn edges into quest_spawn so npc.php and
		// quests/index.php show table-driven encounter spawns too.
		if (($edge['edge_kind'] === 'spawn2' || $edge['edge_kind'] === 'unique_spawn')
			&& !empty($edge['to_npc_id'])
			&& isset($edge['x']) && $edge['x'] !== null
			&& isset($edge['y']) && $edge['y'] !== null) {
			$toId = (int)$edge['to_npc_id'];
			if (isset($npcMaps['by_id'][$toId]) && npc_in_zone($toId, $zn, $zoneIds, $spawnZones)) {
				merge_quest_spawn_row($spawnRows, array(
					'zone_short' => $zn,
					'npc_id' => $toId,
					'x' => (float)$edge['x'],
					'y' => (float)$edge['y'],
					'z' => isset($edge['z']) && $edge['z'] !== null ? (float)$edge['z'] : 0.0,
					'heading' => isset($edge['heading']) && $edge['heading'] !== null ? (float)$edge['heading'] : 0.0,
					'script_file' => isset($edge['script_file']) ? $edge['script_file'] : $scriptRel,
					'line_no' => isset($edge['line_no']) ? (int)$edge['line_no'] : 0,
					'call_kind' => $edge['edge_kind'],
					'source_npc_id' => !empty($edge['from_npc_id']) ? (int)$edge['from_npc_id'] : 0,
					'event_kind' => isset($edge['trigger_kind']) ? (string)$edge['trigger_kind'] : '',
					'pathgrid' => 0,
				));
			}
		}
	}
}

foreach ($zones as $zone) {
	$zn = $zone['name'];
	$files = collect_lua_files($zone['path']);
	if (count($files) === 0) {
		continue;
	}
	$stats['zones']++;
	foreach ($files as $file) {
		$raw = @file_get_contents($file['full']);
		if ($raw !== false) {
			foreach (extract_literal_quest_spawns($raw, $file['rel']) as $sp) {
				$sp['zone_short'] = $zn;
				merge_quest_spawn_row($spawnRows, $sp);
			}
			if (function_exists('extract_bounded_quest_spawns')) {
				foreach (extract_bounded_quest_spawns($raw, $file['rel']) as $sp) {
					$sp['zone_short'] = $zn;
					merge_quest_spawn_row($spawnRows, $sp);
				}
			}
		}
		$parsed = parse_lua_file($file['full'], $file['rel']);
		if ($parsed === null) {
			continue;
		}
		foreach ($parsed['unsupported_hints'] as $h) {
			$allUnsupportedHints[] = $h;
		}
		foreach (isset($parsed['move_tos']) ? $parsed['move_tos'] : array() as $mt) {
			$mt['zone_short'] = $zn;
			$mk = $zn . '|' . $mt['npc_id'] . '|' . $mt['x'] . '|' . $mt['y'] . '|' . $mt['z'] . '|' . $mt['choose_group'] . '|' . $mt['line_no'];
			if (!isset($moveToRows[$mk])) {
				$moveToRows[$mk] = $mt;
			}
		}
		foreach (isset($parsed['npc_timers']) ? $parsed['npc_timers'] : array() as $tm) {
			$tm['zone_short'] = $zn;
			$tk = $zn . '|' . $tm['npc_id'] . '|' . $tm['timer_name'] . '|' . $tm['duration_ms'] . '|' . $tm['line_no'];
			if (!isset($npcTimerRows[$tk])) {
				$npcTimerRows[$tk] = $tm;
			}
		}

		$hasNamed = !empty($parsed['has_named_say_trade']);
		$stemTargets = resolve_stem_npcs($file['stem'], $zn, $npcMaps, $zoneIds, $spawnZones);
		$deathEdges = isset($parsed['death_spawns']) ? $parsed['death_spawns'] : array();
		$hasEncounter = !empty($parsed['encounter']['encounter_key']);

		if ($hasNamed || $hasEncounter) {
			// Per-NPC content from named Event.say / Event.trade only.
			$namedTargets = array();
			foreach ($parsed['npc_content'] as $npcId => $bag) {
				$npcId = (int)$npcId;
				if (!npc_in_zone($npcId, $zn, $zoneIds, $spawnZones)) {
					continue;
				}
				if (!isset($npcMaps['by_id'][$npcId])) {
					continue;
				}
				$namedTargets[$npcId] = $npcMaps['by_id'][$npcId];
			}
			$hasDeathSources = false;
			foreach ($deathEdges as $de) {
				if ($de['source_npc_id'] !== null) {
					$sid = (int)$de['source_npc_id'];
					if (npc_in_zone($sid, $zn, $zoneIds, $spawnZones) && isset($npcMaps['by_id'][$sid])) {
						$hasDeathSources = true;
						break;
					}
				} elseif (count($stemTargets) > 0) {
					$hasDeathSources = true;
					break;
				}
			}
			if (count($namedTargets) === 0 && count($stemTargets) === 0 && !$hasDeathSources && !$hasEncounter) {
				if (ctype_digit($file['stem']) || count($parsed['registered_npc_ids']) > 0) {
					$stats['skipped_bindings']++;
				}
				continue;
			}
			if ($hasEncounter) {
				collect_encounter_rows($encounterRows, $scriptEdgeRows, $npcRows, $spawnRows, $zn, $parsed, $npcMaps, $zoneIds, $spawnZones, $file['rel']);
			}
			foreach ($namedTargets as $npcId => $meta) {
				$key = ensure_quest_npc_row($npcRows, $zn, $npcId, $meta, $file['rel']);
				$bag = $parsed['npc_content'][$npcId];
				attach_trades_to_npc($npcRows, $key, $bag['trades']);
				collect_trade_spawn_rows($spawnRows, $zn, $npcId, $bag['trades']);
				foreach ($bag['say_branches'] as $b) {
					$npcRows[$key]['say_branches'][] = $b;
				}
			}
			// Classic event_say / event_trade content → stem targets only.
			foreach ($stemTargets as $npcId => $meta) {
				$key = ensure_quest_npc_row($npcRows, $zn, $npcId, $meta, $file['rel']);
				attach_trades_to_npc($npcRows, $key, $parsed['trades']);
				collect_trade_spawn_rows($spawnRows, $zn, $npcId, $parsed['trades']);
				foreach ($parsed['faction_hits'] as $h) {
					$npcRows[$key]['faction_hits'][] = $h;
				}
				foreach ($parsed['faction_reqs'] as $r) {
					$r['faction_id'] = $meta['primary_faction_id'];
					$npcRows[$key]['faction_reqs'][] = $r;
				}
				foreach ($parsed['say_branches'] as $b) {
					$npcRows[$key]['say_branches'][] = $b;
				}
			}
			collect_death_spawn_rows($deathSpawnRows, $npcRows, $zn, $deathEdges, $stemTargets, $npcMaps, $zoneIds, $spawnZones, $file['rel']);
			continue;
		}

		// Classic scripts: stem + register_npc_event ids share file content.
		$targets = resolve_script_npcs($file['stem'], $zn, $parsed['registered_npc_ids'], $npcMaps, $zoneIds, $spawnZones);
		if ($hasEncounter) {
			collect_encounter_rows($encounterRows, $scriptEdgeRows, $npcRows, $spawnRows, $zn, $parsed, $npcMaps, $zoneIds, $spawnZones, $file['rel']);
		}
		if (count($targets) === 0 && count($deathEdges) === 0 && !$hasEncounter) {
			if (ctype_digit($file['stem']) || count($parsed['registered_npc_ids']) > 0) {
				$stats['skipped_bindings']++;
			}
			continue;
		}
		foreach ($targets as $npcId => $meta) {
			$key = ensure_quest_npc_row($npcRows, $zn, $npcId, $meta, $file['rel']);
			attach_trades_to_npc($npcRows, $key, $parsed['trades']);
			collect_trade_spawn_rows($spawnRows, $zn, $npcId, $parsed['trades']);
			foreach ($parsed['faction_hits'] as $h) {
				$npcRows[$key]['faction_hits'][] = $h;
			}
			foreach ($parsed['faction_reqs'] as $r) {
				$r['faction_id'] = $meta['primary_faction_id'];
				$npcRows[$key]['faction_reqs'][] = $r;
			}
			foreach ($parsed['say_branches'] as $b) {
				$npcRows[$key]['say_branches'][] = $b;
			}
		}
		collect_death_spawn_rows($deathSpawnRows, $npcRows, $zn, $deathEdges, $stemTargets, $npcMaps, $zoneIds, $spawnZones, $file['rel']);
	}
	fwrite(STDOUT, "  scanned $zn (" . count($files) . " lua)\n");
}

// Quest-popped NPCs (spawn/move_to/timer) need quest_npc rows even when encounter
// role is wave_type (Ring 5 Scarbrow etc.) so quests/index.php can render them.
ensure_quest_npcs_from_script_geo($npcRows, $spawnRows, $moveToRows, $npcTimerRows, $npcMaps, $zoneIds, $spawnZones);

$sig = content_signature($npcRows, $spawnRows, $deathSpawnRows, $encounterRows, $scriptEdgeRows);
$zoneLabel = $zoneFilter ? implode(',', array_keys($zoneFilter)) : '*';
$hintAgg = aggregate_unsupported_hints($allUnsupportedHints);

function print_unsupported_report($hintAgg) {
	fwrite(STDOUT, "Unsupported patterns: total={$hintAgg['total']}");
	if ($hintAgg['total'] > 0) {
		$parts = array();
		foreach ($hintAgg['by_kind'] as $kind => $cnt) {
			$parts[] = "$kind=$cnt";
		}
		fwrite(STDOUT, " (" . implode(', ', $parts) . ")");
	}
	fwrite(STDOUT, "\n");
	if ($hintAgg['total'] > 0) {
		$i = 0;
		foreach ($hintAgg['by_script'] as $script => $cnt) {
			fwrite(STDOUT, "  hint-script: $script ($cnt)\n");
			$i++;
			if ($i >= 8) {
				break;
			}
		}
	}
}

if ($dryRun) {
	$tradeN = 0;
	$sayN = 0;
	foreach ($npcRows as $row) {
		$tradeN += count($row['trades']);
		$sayN += count($row['say_branches']);
	}
	fwrite(STDOUT, "Dry run: would write " . count($npcRows) . " scanned quest NPCs, $tradeN trades, $sayN says, " . count($spawnRows) . " quest spawn points, " . count($deathSpawnRows) . " death→spawn edges, " . count($moveToRows) . " move_to, " . count($npcTimerRows) . " npc timers, " . count($encounterRows) . " encounters, " . count($scriptEdgeRows) . " script edges");
	if ($zoneFilter) {
		fwrite(STDOUT, " (subset merge preserves other live zones)");
	}
	fwrite(STDOUT, "\n");
	print_unsupported_report($hintAgg);
	fwrite(STDOUT, "Dry run: no DDL and no writes performed. signature=$sig\n");
	mysqli_close($db);
	exit(0);
}

$liveReplaced = false;
try {
	ensure_live_schema($db);
	drop_staging_tables($db, $QUEST_TABLES);
	drop_old_tables($db, $QUEST_TABLES);
	create_staging_tables($db, $QUEST_TABLES);
	if ($zoneFilter && table_exists($db, 'quest_npc') && $prior['npc_count'] > 0) {
		fwrite(STDOUT, "Seeding staging from live zones outside filter...\n");
		seed_staging_from_live_except_zones($db, $zoneFilter);
	}

	if ($failAfter === 'staging_ready') {
		throw new RuntimeException("Injected failure after staging_ready");
	}

	fwrite(STDOUT, "Writing " . count($npcRows) . " scanned quest NPCs, " . count($spawnRows) . " quest spawn points, " . count($deathSpawnRows) . " death→spawn edges, " . count($moveToRows) . " move_to, " . count($npcTimerRows) . " npc timers into staging...\n");

	$itemIndex = array();
	$insertCount = 0;

	foreach ($npcRows as $row) {
		$paths = implode(',', array_keys($row['script_paths']));
		if (strlen($paths) > 500) {
			$paths = substr($paths, 0, 497) . '...';
		}
		$zn = sql_escape($db, $row['zone_short']);
		$nn = sql_escape($db, $row['npc_name']);
		$sp = sql_escape($db, $paths);
		$npcId = (int)$row['npc_id'];
		$pf = (int)$row['primary_faction_id'];
		sql_or_die($db, "INSERT INTO quest_npc_stg (zone_short,npc_id,npc_name,primary_faction_id,script_paths)
			VALUES ('$zn',$npcId,'$nn',$pf,'$sp')", "quest_npc_stg insert");
		$questNpcId = (int)mysqli_insert_id($db);
		$stats['npcs']++;
		$insertCount++;

		$seenSay = array();
		foreach ($row['say_branches'] as $b) {
			$sk = strtolower($b['keyword'] . '|' . $b['response_text']);
			if (isset($seenSay[$sk])) {
				continue;
			}
			$seenSay[$sk] = true;
			$kw = sql_escape($db, substr($b['keyword'], 0, 64));
			$rk = sql_escape($db, substr($b['response_kind'], 0, 32));
			$rt = sql_escape($db, substr($b['response_text'], 0, 512));
			$sf = sql_escape($db, substr($b['script_file'], 0, 255));
			$ln = (int)$b['line_no'];
			sql_or_die($db, "INSERT INTO quest_say_branch_stg (quest_npc_id,zone_short,npc_id,keyword,response_kind,response_text,script_file,line_no)
				VALUES ($questNpcId,'$zn',$npcId,'$kw','$rk','$rt','$sf',$ln)", "say_branch insert");
			$stats['says']++;
		}

		$seenReq = array();
		foreach ($row['faction_reqs'] as $r) {
			$fid = (int)$r['faction_id'];
			if ($fid > 0 && !isset($factionIds[$fid])) {
				continue;
			}
			$rk = $fid . ':' . (int)$r['min_raw'];
			if (isset($seenReq[$rk])) {
				continue;
			}
			$seenReq[$rk] = true;
			$lab = sql_escape($db, substr($r['standing_label'], 0, 64));
			$sf = sql_escape($db, substr($r['script_file'], 0, 255));
			$ln = (int)$r['line_no'];
			$min = (int)$r['min_raw'];
			sql_or_die($db, "INSERT INTO quest_faction_req_stg (quest_npc_id,zone_short,npc_id,faction_id,min_raw,standing_label,script_file,line_no)
				VALUES ($questNpcId,'$zn',$npcId,$fid,$min,'$lab','$sf',$ln)", "faction_req insert");
			$stats['reqs']++;
		}

		foreach ($row['trades'] as $t) {
			$sf = sql_escape($db, substr($t['script_file'], 0, 255));
			$ln = (int)$t['line_no'];
			$re = (int)$t['reward']['reward_exp'];
			$cu = (int)$t['reward']['copper'];
			$si = (int)$t['reward']['silver'];
			$go = (int)$t['reward']['gold'];
			$pl = (int)$t['reward']['platinum'];
			$gcu = isset($t['give_currency']) ? (int)$t['give_currency']['copper'] : 0;
			$gsi = isset($t['give_currency']) ? (int)$t['give_currency']['silver'] : 0;
			$ggo = isset($t['give_currency']) ? (int)$t['give_currency']['gold'] : 0;
			$gpl = isset($t['give_currency']) ? (int)$t['give_currency']['platinum'] : 0;
			$rf = (int)$t['reward']['reward_faction_flag'];
			$en = sql_escape($db, isset($t['effect_notes']) ? substr($t['effect_notes'], 0, 512) : '');
			sql_or_die($db, "INSERT INTO quest_trade_stg (quest_npc_id,zone_short,npc_id,script_file,line_no,reward_exp,copper,silver,gold,platinum,give_copper,give_silver,give_gold,give_platinum,reward_faction_flag,effect_notes)
				VALUES ($questNpcId,'$zn',$npcId,'$sf',$ln,$re,$cu,$si,$go,$pl,$gcu,$gsi,$ggo,$gpl,$rf,'$en')", "quest_trade_stg insert");
			$tradeId = (int)mysqli_insert_id($db);
			if ($tradeId <= 0) {
				throw new RuntimeException("quest_trade_stg insert produced no insert id");
			}
			$stats['trades']++;
			if ($failAfter === 'mid_insert' && $stats['trades'] >= 1) {
				throw new RuntimeException("Injected failure mid_insert");
			}
			$ord = 0;
			foreach ($t['give_ids'] as $iid) {
				$iid = (int)$iid;
				if (!isset($itemIds[$iid])) {
					$stats['skipped_items']++;
					continue;
				}
				sql_or_die($db, "INSERT INTO quest_trade_item_stg (trade_id,role,item_id,ord) VALUES ($tradeId,'give',$iid,$ord)", "trade_item give");
				$ord++;
				$ik = $iid . '|' . $npcId . '|' . $row['zone_short'];
				if (!isset($itemIndex[$ik])) {
					$itemIndex[$ik] = array('item_id' => $iid, 'npc' => $row['npc_name'], 'zone' => $row['zone_short'], 'npc_id' => $npcId, 'rewarded' => 0, 'handed' => 0);
				}
				$itemIndex[$ik]['handed'] = 1;
			}
			$ord = 0;
			foreach ($t['reward']['reward_item_ids'] as $iid) {
				$iid = (int)$iid;
				if ($iid <= 0) {
					continue;
				}
				if (!isset($itemIds[$iid])) {
					$stats['skipped_items']++;
					continue;
				}
				sql_or_die($db, "INSERT INTO quest_trade_item_stg (trade_id,role,item_id,ord) VALUES ($tradeId,'reward',$iid,$ord)", "trade_item reward");
				$ord++;
				$ik = $iid . '|' . $npcId . '|' . $row['zone_short'];
				if (!isset($itemIndex[$ik])) {
					$itemIndex[$ik] = array('item_id' => $iid, 'npc' => $row['npc_name'], 'zone' => $row['zone_short'], 'npc_id' => $npcId, 'rewarded' => 0, 'handed' => 0);
				}
				$itemIndex[$ik]['rewarded'] = 1;
			}
			$seenHit = array();
			foreach ($t['faction_hits'] as $h) {
				$fid = (int)$h['faction_id'];
				if (!isset($factionIds[$fid])) {
					continue;
				}
				$hk = $fid . ':' . (int)$h['delta'] . ':' . (int)$h['line_no'];
				if (isset($seenHit[$hk])) {
					continue;
				}
				$seenHit[$hk] = true;
				$hsf = sql_escape($db, substr($h['script_file'], 0, 255));
				$hln = (int)$h['line_no'];
				$delta = (int)$h['delta'];
				sql_or_die($db, "INSERT INTO quest_faction_hit_stg (quest_npc_id,trade_id,zone_short,npc_id,faction_id,delta,script_file,line_no)
					VALUES ($questNpcId,$tradeId,'$zn',$npcId,$fid,$delta,'$hsf',$hln)", "faction_hit trade");
				$stats['hits']++;
			}
		}

		$seenHit = array();
		foreach ($row['faction_hits'] as $h) {
			$fid = (int)$h['faction_id'];
			if (!isset($factionIds[$fid])) {
				continue;
			}
			$hk = $fid . ':' . (int)$h['delta'];
			if (isset($seenHit[$hk])) {
				continue;
			}
			$seenHit[$hk] = true;
			$chk = mysqli_query($db, "SELECT id FROM quest_faction_hit_stg WHERE quest_npc_id=$questNpcId AND faction_id=$fid AND delta=" . (int)$h['delta'] . " LIMIT 1");
			if ($chk && mysqli_num_rows($chk) > 0) {
				mysqli_free_result($chk);
				continue;
			}
			if ($chk) {
				mysqli_free_result($chk);
			}
			$hsf = sql_escape($db, substr($h['script_file'], 0, 255));
			$hln = (int)$h['line_no'];
			$delta = (int)$h['delta'];
			sql_or_die($db, "INSERT INTO quest_faction_hit_stg (quest_npc_id,trade_id,zone_short,npc_id,faction_id,delta,script_file,line_no)
				VALUES ($questNpcId,0,'$zn',$npcId,$fid,$delta,'$hsf',$hln)", "faction_hit npc");
			$stats['hits']++;
		}
	}

	foreach ($itemIndex as $ix) {
		$iid = (int)$ix['item_id'];
		$npc = sql_escape($db, substr($ix['npc'], 0, 64));
		$zone = sql_escape($db, substr($ix['zone'], 0, 64));
		$nid = (int)$ix['npc_id'];
		$rw = (int)$ix['rewarded'];
		$hd = (int)$ix['handed'];
		sql_or_die($db, "INSERT INTO quest_items_stg (item_id,npc,zone,npc_id,rewarded,handed)
			VALUES ($iid,'$npc','$zone',$nid,$rw,$hd)
			ON DUPLICATE KEY UPDATE rewarded=GREATEST(rewarded,$rw), handed=GREATEST(handed,$hd)", "quest_items_stg");
	}

	foreach ($spawnRows as $sp) {
		$zn = sql_escape($db, $sp['zone_short']);
		$npcId = (int)$sp['npc_id'];
		$hasBox = isset($sp['min_x'], $sp['max_x'], $sp['min_y'], $sp['max_y'])
			&& $sp['min_x'] !== null && $sp['max_x'] !== null && $sp['min_y'] !== null && $sp['max_y'] !== null;
		if ($hasBox) {
			$zSql = (isset($sp['z']) && $sp['z'] !== null && $sp['z'] !== '') ? ((float)$sp['z']) : 'NULL';
			$xyz = 'NULL,NULL,' . $zSql . ',NULL';
			$boxSql = ((float)$sp['min_x']) . ',' . ((float)$sp['max_x']) . ',' . ((float)$sp['min_y']) . ',' . ((float)$sp['max_y']);
		} elseif (!empty($sp['coords_dynamic']) || !isset($sp['x']) || $sp['x'] === null) {
			$xyz = 'NULL,NULL,NULL,NULL';
			$boxSql = 'NULL,NULL,NULL,NULL';
		} else {
			$xyz = ((float)$sp['x']) . ',' . ((float)$sp['y']) . ',' . ((float)$sp['z']) . ',' . ((float)$sp['heading']);
			$boxSql = 'NULL,NULL,NULL,NULL';
		}
		$sf = sql_escape($db, substr($sp['script_file'], 0, 255));
		$ln = (int)$sp['line_no'];
		$ck = sql_escape($db, substr($sp['call_kind'], 0, 32));
		$src = isset($sp['source_npc_id']) ? (int)$sp['source_npc_id'] : 0;
		$ek = sql_escape($db, substr(isset($sp['event_kind']) ? $sp['event_kind'] : '', 0, 32));
		$pg = isset($sp['pathgrid']) ? (int)$sp['pathgrid'] : 0;
		sql_or_die($db, "INSERT INTO quest_spawn_stg (zone_short,npc_id,x,y,z,heading,script_file,line_no,call_kind,source_npc_id,event_kind,pathgrid,min_x,max_x,min_y,max_y)
			VALUES ('$zn',$npcId,$xyz,'$sf',$ln,'$ck',$src,'$ek',$pg,$boxSql)", "quest_spawn_stg");
		$stats['spawns']++;
	}

	foreach ($moveToRows as $mt) {
		$zn = sql_escape($db, $mt['zone_short']);
		$npcId = (int)$mt['npc_id'];
		$x = (float)$mt['x'];
		$y = (float)$mt['y'];
		$z = (float)$mt['z'];
		$h = (float)$mt['heading'];
		$pause = !empty($mt['pause']) ? 1 : 0;
		$tn = sql_escape($db, substr(isset($mt['timer_name']) ? $mt['timer_name'] : '', 0, 64));
		$cg = isset($mt['choose_group']) ? (int)$mt['choose_group'] : 0;
		$sf = sql_escape($db, substr($mt['script_file'], 0, 255));
		$ln = (int)$mt['line_no'];
		sql_or_die($db, "INSERT INTO quest_move_to_stg (zone_short,npc_id,x,y,z,heading,pause,timer_name,choose_group,script_file,line_no)
			VALUES ('$zn',$npcId,$x,$y,$z,$h,$pause,'$tn',$cg,'$sf',$ln)", "quest_move_to_stg");
		$stats['move_tos']++;
	}

	foreach ($npcTimerRows as $tm) {
		$zn = sql_escape($db, $tm['zone_short']);
		$npcId = (int)$tm['npc_id'];
		$tn = sql_escape($db, substr($tm['timer_name'], 0, 64));
		$ms = (int)$tm['duration_ms'];
		$sf = sql_escape($db, substr($tm['script_file'], 0, 255));
		$ln = (int)$tm['line_no'];
		sql_or_die($db, "INSERT INTO quest_npc_timer_stg (zone_short,npc_id,timer_name,duration_ms,script_file,line_no)
			VALUES ('$zn',$npcId,'$tn',$ms,'$sf',$ln)", "quest_npc_timer_stg");
		$stats['npc_timers']++;
	}

	foreach ($deathSpawnRows as $ds) {
		$zn = sql_escape($db, $ds['zone_short']);
		$src = (int)$ds['source_npc_id'];
		$spawned = (int)$ds['spawned_npc_id'];
		$ck = sql_escape($db, substr($ds['call_kind'], 0, 32));
		$ek = sql_escape($db, substr($ds['event_kind'], 0, 32));
		$sf = sql_escape($db, substr($ds['script_file'], 0, 255));
		$ln = (int)$ds['line_no'];
		if (!empty($ds['coords_dynamic']) || $ds['x'] === null) {
			$xyz = 'NULL,NULL,NULL,NULL';
		} else {
			$xyz = ((float)$ds['x']) . ',' . ((float)$ds['y']) . ',' . ((float)$ds['z']) . ',' . ((float)$ds['heading']);
		}
		sql_or_die($db, "INSERT INTO quest_death_spawn_stg (zone_short,source_npc_id,spawned_npc_id,call_kind,event_kind,x,y,z,heading,script_file,line_no)
			VALUES ('$zn',$src,$spawned,'$ck','$ek',$xyz,'$sf',$ln)", "quest_death_spawn_stg");
		$stats['death_spawns']++;
	}

	// Encounters + members + script edges (encounter_id assigned after insert).
	$encounterIdByKey = array(); // zone|key => staging id
	foreach ($encounterRows as $ek => $erow) {
		$zn = sql_escape($db, $erow['zone_short']);
		$key = sql_escape($db, substr($erow['encounter_key'], 0, 64));
		$dname = sql_escape($db, substr($erow['display_name'], 0, 128));
		$sf = sql_escape($db, substr($erow['script_file'], 0, 255));
		sql_or_die($db, "INSERT INTO quest_encounter_stg (zone_short,encounter_key,display_name,script_file)
			VALUES ('$zn','$key','$dname','$sf')", "quest_encounter_stg");
		$eid = (int)mysqli_insert_id($db);
		$encounterIdByKey[$ek] = $eid;
		foreach ($erow['members'] as $npcId => $role) {
			$npcId = (int)$npcId;
			$roleEsc = sql_escape($db, substr($role, 0, 32));
			sql_or_die($db, "INSERT INTO quest_encounter_member_stg (encounter_id,npc_id,role)
				VALUES ($eid,$npcId,'$roleEsc')", "quest_encounter_member_stg");
		}
		$wo = 0;
		foreach ($erow['waves'] as $w) {
			$wo++;
			$kind = sql_escape($db, substr($w['kind'], 0, 16));
			$tn = sql_escape($db, substr($w['timer_name'], 0, 64));
			$at = sql_escape($db, substr(isset($w['after_timer']) ? $w['after_timer'] : '', 0, 64));
			$nullInt = function ($k) use ($w) {
				return (isset($w[$k]) && $w[$k] !== null && $w[$k] !== '') ? (int)$w[$k] : 'NULL';
			};
			$note = sql_escape($db, substr(isset($w['note']) ? $w['note'] : '', 0, 255));
			$src = sql_escape($db, substr(isset($w['source']) ? $w['source'] : 'lua', 0, 16));
			$wsf = sql_escape($db, substr(isset($w['script_file']) ? $w['script_file'] : '', 0, 255));
			$wln = isset($w['line_no']) ? (int)$w['line_no'] : 0;
			sql_or_die($db, "INSERT INTO quest_encounter_wave_stg (encounter_id,ord,kind,timer_name,after_timer,min_ms,max_ms,count_min,count_max,pool_points,note,source,script_file,line_no)
				VALUES ($eid,$wo,'$kind','$tn','$at'," . $nullInt('min_ms') . ',' . $nullInt('max_ms') . ',' . $nullInt('count_min') . ',' . $nullInt('count_max') . ',' . $nullInt('pool_points')
				. ",'$note','$src','$wsf',$wln)", "quest_encounter_wave_stg");
			$stats['waves']++;
		}
		$stats['encounters']++;
	}
	foreach ($scriptEdgeRows as $edge) {
		$ek = $edge['zone_short'] . '|' . $edge['encounter_key'];
		if (!isset($encounterIdByKey[$ek])) {
			continue;
		}
		$eid = (int)$encounterIdByKey[$ek];
		$zn = sql_escape($db, $edge['zone_short']);
		$from = ($edge['from_npc_id'] === null || $edge['from_npc_id'] === '') ? 'NULL' : (int)$edge['from_npc_id'];
		$to = ($edge['to_npc_id'] === null || $edge['to_npc_id'] === '') ? 'NULL' : (int)$edge['to_npc_id'];
		$edgeKind = sql_escape($db, substr($edge['edge_kind'], 0, 32));
		$trigKind = sql_escape($db, substr($edge['trigger_kind'], 0, 32));
		$trigDet = sql_escape($db, substr($edge['trigger_detail'], 0, 64));
		$ck = sql_escape($db, substr(isset($edge['call_kind']) ? $edge['call_kind'] : '', 0, 32));
		$conf = sql_escape($db, substr(isset($edge['confidence']) ? $edge['confidence'] : '', 0, 32));
		$sf = sql_escape($db, substr($edge['script_file'], 0, 255));
		$ln = (int)$edge['line_no'];
		if ($edge['x'] === null || $edge['y'] === null) {
			$xyz = 'NULL,NULL,NULL,NULL';
		} else {
			$h = ($edge['heading'] === null) ? 'NULL' : (float)$edge['heading'];
			$xyz = ((float)$edge['x']) . ',' . ((float)$edge['y']) . ',' . ((float)$edge['z']) . ',' . $h;
		}
		sql_or_die($db, "INSERT INTO quest_script_edge_stg (zone_short,encounter_id,from_npc_id,to_npc_id,edge_kind,trigger_kind,trigger_detail,call_kind,x,y,z,heading,confidence,script_file,line_no)
			VALUES ('$zn',$eid,$from,$to,'$edgeKind','$trigKind','$trigDet','$ck',$xyz,'$conf','$sf',$ln)", "quest_script_edge_stg");
		$stats['script_edges']++;
	}

	// Rebuild item index rows for seeded (non-filtered) zones already in staging.
	// Meta row for this import.
	$rootEsc = sql_escape($db, substr($questRoot, 0, 512));
	$zonesEsc = sql_escape($db, substr($zoneLabel, 0, 512));
	$sigEsc = sql_escape($db, $sig);
	$countsNow = staging_counts($db);
	$npcC = (int)$countsNow['quest_npc'];
	$tradeC = (int)$countsNow['quest_trade'];
	$sayC = (int)$countsNow['quest_say_branch'];
	$spawnC = (int)$countsNow['quest_spawn'];
	$encC = isset($countsNow['quest_encounter']) ? (int)$countsNow['quest_encounter'] : 0;
	$edgeC = isset($countsNow['quest_script_edge']) ? (int)$countsNow['quest_script_edge'] : 0;
	sql_or_die($db, "INSERT INTO quest_import_meta_stg (id,imported_at,importer_version,quest_root,zones,npc_count,trade_count,say_count,spawn_count,encounter_count,edge_count,content_signature)
		VALUES (1,NOW(),'" . sql_escape($db, $IMPORT_VERSION) . "','$rootEsc','$zonesEsc',$npcC,$tradeC,$sayC,$spawnC,$encC,$edgeC,'$sigEsc')", "meta_stg");

	if ($failAfter === 'validate') {
		throw new RuntimeException("Injected failure at validate");
	}

	$finalCounts = validate_staging($db, $zoneFilter, $forceIncomplete, $prior);
	$deathC = isset($finalCounts['quest_death_spawn']) ? (int)$finalCounts['quest_death_spawn'] : 0;
	$encFinal = isset($finalCounts['quest_encounter']) ? (int)$finalCounts['quest_encounter'] : 0;
	$edgeFinal = isset($finalCounts['quest_script_edge']) ? (int)$finalCounts['quest_script_edge'] : 0;
	fwrite(STDOUT, "Validation OK: staging npcs={$finalCounts['quest_npc']} trades={$finalCounts['quest_trade']} spawns={$finalCounts['quest_spawn']} death_spawns=$deathC encounters=$encFinal edges=$edgeFinal\n");
	fwrite(STDOUT, "Swapping staging -> live via RENAME TABLE...\n");
	swap_staging_to_live($db, $QUEST_TABLES, $liveReplaced);
} catch (Exception $e) {
	fwrite(STDERR, "Import aborted: " . $e->getMessage() . "\n");
	if ($liveReplaced) {
		fwrite(STDERR, "Live quest_* tables were replaced before cleanup failed. Remaining *_old tables were preserved.\n");
	} else {
		fwrite(STDERR, "Live quest_* tables were not replaced.\n");
		try {
			drop_staging_tables($db, $QUEST_TABLES);
		} catch (Exception $e2) {
			fwrite(STDERR, "Staging cleanup warning: " . $e2->getMessage() . "\n");
		}
	}
	mysqli_close($db);
	exit(1);
}

fwrite(STDOUT, "Done. zones={$stats['zones']} npcs={$stats['npcs']} trades={$stats['trades']} says={$stats['says']} faction_hits={$stats['hits']} faction_reqs={$stats['reqs']} quest_spawns={$stats['spawns']} death_spawns={$stats['death_spawns']} move_tos={$stats['move_tos']} npc_timers={$stats['npc_timers']} encounters={$stats['encounters']} script_edges={$stats['script_edges']} encounter_waves={$stats['waves']} skipped_unknown_items={$stats['skipped_items']} skipped_bindings={$stats['skipped_bindings']} signature=$sig\n");
print_unsupported_report($hintAgg);
mysqli_close($db);
exit(0);
