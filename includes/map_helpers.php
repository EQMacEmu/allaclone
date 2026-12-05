<?php
/**
 * Interactive Brewall map helpers for allaclone (Konva viewer).
 * Map files are read from $map_txt_dir and served from $map_txt_url.
 */

if (!function_exists('map_txt_index')) {
	/**
	 * Lowercase filename => on-disk filename for every .txt in $map_txt_dir.
	 * Brewall packs mix case (Qeynos_1.txt), which matters on case-sensitive filesystems.
	 */
	function map_txt_index()
	{
		global $map_txt_dir;
		static $index = null;
		if ($index !== null) {
			return $index;
		}
		$index = array();
		$dir = rtrim((string)$map_txt_dir, '/\\');
		if ($dir === '' || !is_dir($dir)) {
			return $index;
		}
		foreach (scandir($dir) as $file) {
			if (strcasecmp(substr($file, -4), '.txt') === 0) {
				$index[strtolower($file)] = $file;
			}
		}
		return $index;
	}
}

if (!function_exists('map_txt_file')) {
	/** On-disk filename for a zone map file, or null. $suffix '' is the base file. */
	function map_txt_file($short_name, $suffix = '')
	{
		$short_name = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$short_name);
		if ($short_name === '') {
			return null;
		}
		$name = strtolower($short_name . ($suffix === '' ? '' : '_' . $suffix) . '.txt');
		$index = map_txt_index();
		return isset($index[$name]) ? $index[$name] : null;
	}
}

if (!function_exists('map_txt_available')) {
	function map_txt_available($short_name)
	{
		return map_txt_file($short_name) !== null;
	}
}

if (!function_exists('map_txt_layers')) {
	/**
	 * Existing map files for a zone: list of ['key' => 'base'|'1'..'10', 'file' => on-disk name].
	 */
	function map_txt_layers($short_name)
	{
		$layers = array();
		$base = map_txt_file($short_name);
		if ($base !== null) {
			$layers[] = array('key' => 'base', 'file' => $base);
		}
		for ($i = 1; $i <= 10; $i++) {
			$file = map_txt_file($short_name, (string)$i);
			if ($file !== null) {
				$layers[] = array('key' => (string)$i, 'file' => $file);
			}
		}
		return $layers;
	}
}

if (!function_exists('map_world_to_canvas')) {
	/** Documented transform: canvas = (-spawn2.x, -spawn2.y). */
	function map_world_to_canvas($x, $y)
	{
		return array('x' => -1.0 * (float)$x, 'y' => -1.0 * (float)$y);
	}
}

if (!function_exists('npc_is_nontargetable_bodytype')) {
	/**
	 * DB bodytypes that cannot be targeted (constantes $dbbodytypes 11 / 60).
	 */
	function npc_is_nontargetable_bodytype($bodytype)
	{
		$bt = (int)$bodytype;
		return ($bt === 11 || $bt === 60);
	}
}

if (!function_exists('map_should_render_npc')) {
	/**
	 * Whether an NPC should get a map pin.
	 * Nontargetable bodytypes are skipped unless becomes_targetable (script unlock).
	 *
	 * @param array $meta keys: bodytype (optional), becomes_targetable (optional)
	 */
	function map_should_render_npc($meta)
	{
		if (!is_array($meta)) {
			return true;
		}
		if (!empty($meta['becomes_targetable'])) {
			return true;
		}
		if (isset($meta['bodytype']) && npc_is_nontargetable_bodytype($meta['bodytype'])) {
			return false;
		}
		return true;
	}
}

if (!function_exists('map_sql_exclude_nontargetable_bodytypes')) {
	/** SQL fragment excluding nontargetable bodytypes (11 / 60). */
	function map_sql_exclude_nontargetable_bodytypes($npc_table)
	{
		$npc_table = (string)$npc_table;
		if ($npc_table === '') {
			return '';
		}
		return " AND $npc_table.bodytype NOT IN (11, 60)";
	}
}

if (!function_exists('map_sanitize_spawn_point')) {
	/**
	 * Normalize a spawn/nearby point for JSON config (spawn2 /loc axes).
	 * Optional: label, npc_id, url, kind (focus|nearby|cosspawn), dist,
	 * aggroradius, assistradius, npc_faction_id, primary_faction_id, ignore_primary_assist.
	 */
	function map_sanitize_spawn_point($pt)
	{
		if (!is_array($pt) || !isset($pt['x']) || !isset($pt['y'])) {
			return null;
		}
		$entry = array(
			'x' => (float)$pt['x'],
			'y' => (float)$pt['y'],
		);
		if (isset($pt['z']) && is_numeric($pt['z'])) {
			$entry['z'] = (float)$pt['z'];
		}
		if (!empty($pt['label'])) {
			$entry['label'] = (string)$pt['label'];
		}
		if (isset($pt['npc_id']) && (int)$pt['npc_id'] > 0) {
			$entry['npc_id'] = (int)$pt['npc_id'];
		}
		if (!empty($pt['url'])) {
			$entry['url'] = (string)$pt['url'];
		}
		if (!empty($pt['kind'])) {
			$kind = (string)$pt['kind'];
			if ($kind === 'focus' || $kind === 'nearby' || $kind === 'cosspawn' || $kind === 'wave') {
				$entry['kind'] = $kind;
			}
		}
		if (!empty($pt['note'])) {
			$entry['note'] = (string)$pt['note'];
		}
		if (isset($pt['dist']) && is_numeric($pt['dist'])) {
			$entry['dist'] = (float)$pt['dist'];
		}
		foreach (array('aggroradius', 'assistradius', 'npc_faction_id', 'primary_faction_id', 'ignore_primary_assist') as $k) {
			if (isset($pt[$k]) && is_numeric($pt[$k])) {
				$entry[$k] = (int)$pt[$k];
			}
		}
		return $entry;
	}
}

if (!function_exists('map_effective_aggro_assist')) {
	/**
	 * Server defaults: aggro<=0 → 70; assist<=0 → effective aggro.
	 *
	 * @return array{0:int,1:int} aggro, assist
	 */
	function map_effective_aggro_assist($aggro, $assist)
	{
		$aggro = (int)$aggro;
		$assist = (int)$assist;
		if ($aggro <= 0) {
			$aggro = 70;
		}
		if ($assist <= 0) {
			$assist = $aggro;
		}
		return array($aggro, $assist);
	}
}

if (!function_exists('map_npc_combat_meta')) {
	/**
	 * Load agro/assist + faction fields for one npc_types.id.
	 *
	 * @return array{aggroradius:int,assistradius:int,npc_faction_id:int,primary_faction_id:int,ignore_primary_assist:int}
	 */
	function &map_npc_combat_meta_cache()
	{
		static $cache = array();
		return $cache;
	}

	function map_npc_combat_meta($npc_id)
	{
		global $db, $tbnpctypes, $tbnpcfaction;

		$npc_id = (int)$npc_id;
		$empty = array(
			'aggroradius' => 70,
			'assistradius' => 70,
			'npc_faction_id' => 0,
			'primary_faction_id' => 0,
			'ignore_primary_assist' => 0,
		);
		if ($npc_id <= 0 || empty($db) || empty($tbnpctypes)) {
			return $empty;
		}
		$cache = &map_npc_combat_meta_cache();
		if (isset($cache[$npc_id])) {
			return $cache[$npc_id];
		}
		$nf = !empty($tbnpcfaction) ? $tbnpcfaction : 'npc_faction';
		$q = mysqli_query($db, "SELECT n.aggroradius, n.assistradius, n.npc_faction_id,
				IFNULL(nf.primaryfaction, 0) AS primary_faction_id,
				IFNULL(nf.ignore_primary_assist, 0) AS ignore_primary_assist
			FROM $tbnpctypes n
			LEFT JOIN $nf nf ON nf.id = n.npc_faction_id
			WHERE n.id=$npc_id LIMIT 1");
		if (!$q || !($row = mysqli_fetch_assoc($q))) {
			if ($q) {
				mysqli_free_result($q);
			}
			$cache[$npc_id] = $empty;
			return $empty;
		}
		mysqli_free_result($q);
		list($aggro, $assist) = map_effective_aggro_assist($row['aggroradius'], $row['assistradius']);
		$cache[$npc_id] = array(
			'aggroradius' => $aggro,
			'assistradius' => $assist,
			'npc_faction_id' => (int)$row['npc_faction_id'],
			'primary_faction_id' => (int)$row['primary_faction_id'],
			'ignore_primary_assist' => (int)$row['ignore_primary_assist'],
		);
		return $cache[$npc_id];
	}
}

if (!function_exists('map_npc_page_url')) {
	/**
	 * NPC page URL; quest detail URL when quest browsing is on and a row exists for this zone.
	 */
	function &map_npc_page_url_cache()
	{
		static $cache = array();
		return $cache;
	}

	function map_npc_page_url($npc_id, $zone_short, $prefer_quest = false)
	{
		global $db, $root_url, $AllowQuestsNPC, $tbquestnpc;

		$npc_id = (int)$npc_id;
		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		if ($npc_id <= 0) {
			return '';
		}
		$npc_url = $root_url . 'npc.php?id=' . $npc_id;
		if (!$prefer_quest || empty($AllowQuestsNPC) || $zone_short === '' || empty($tbquestnpc)) {
			return $npc_url;
		}
		$cache = &map_npc_page_url_cache();
		$cache_key = $npc_id . '|' . $zone_short;
		if (isset($cache[$cache_key])) {
			return $cache[$cache_key];
		}
		if (!function_exists('quest_tables_ready') || !quest_tables_ready($db)) {
			$cache[$cache_key] = $npc_url;
			return $npc_url;
		}
		$q = mysqli_query($db, "SELECT 1 FROM $tbquestnpc WHERE npc_id=$npc_id
			AND zone_short='" . addslashes($zone_short) . "' LIMIT 1");
		$has = ($q && mysqli_num_rows($q) > 0);
		if ($q) {
			mysqli_free_result($q);
		}
		if ($has && function_exists('quest_npc_detail_url')) {
			$cache[$cache_key] = quest_npc_detail_url($npc_id, $zone_short);
			return $cache[$cache_key];
		}
		$cache[$cache_key] = $npc_url;
		return $npc_url;
	}
}

if (!function_exists('map_preload_npc_map_meta')) {
	/**
	 * Batch-warm combat meta, quest page URLs, and name/bodytype caches for many NPCs.
	 */
	function map_preload_npc_map_meta($npc_ids, $zone_short = '', $prefer_quest = false)
	{
		global $db, $tbnpctypes, $tbnpcfaction, $root_url, $AllowQuestsNPC, $tbquestnpc;

		$ids = array();
		foreach ((array)$npc_ids as $nid) {
			$nid = (int)$nid;
			if ($nid > 0) {
				$ids[$nid] = true;
			}
		}
		if (count($ids) === 0 || empty($db)) {
			return;
		}
		$idList = implode(',', array_keys($ids));
		$tbl = !empty($tbnpctypes) ? $tbnpctypes : 'npc_types';
		$nf = !empty($tbnpcfaction) ? $tbnpcfaction : 'npc_faction';
		$emptyCombat = array(
			'aggroradius' => 70,
			'assistradius' => 70,
			'npc_faction_id' => 0,
			'primary_faction_id' => 0,
			'ignore_primary_assist' => 0,
		);
		$combatCache = &map_npc_combat_meta_cache();
		$rowCache = &map_npc_row_cache();
		$q = mysqli_query($db, "SELECT n.id, n.name, n.bodytype, n.aggroradius, n.assistradius, n.npc_faction_id,
				IFNULL(nf.primaryfaction, 0) AS primary_faction_id,
				IFNULL(nf.ignore_primary_assist, 0) AS ignore_primary_assist
			FROM $tbl n
			LEFT JOIN $nf nf ON nf.id = n.npc_faction_id
			WHERE n.id IN ($idList)");
		$found = array();
		while ($q && ($row = mysqli_fetch_assoc($q))) {
			$nid = (int)$row['id'];
			$found[$nid] = true;
			$rowCache[$nid] = array('name' => $row['name'], 'bodytype' => $row['bodytype']);
			list($aggro, $assist) = map_effective_aggro_assist($row['aggroradius'], $row['assistradius']);
			$combatCache[$nid] = array(
				'aggroradius' => $aggro,
				'assistradius' => $assist,
				'npc_faction_id' => (int)$row['npc_faction_id'],
				'primary_faction_id' => (int)$row['primary_faction_id'],
				'ignore_primary_assist' => (int)$row['ignore_primary_assist'],
			);
		}
		if ($q) {
			mysqli_free_result($q);
		}
		foreach ($ids as $nid => $_) {
			if (!isset($found[$nid])) {
				$rowCache[$nid] = null;
				$combatCache[$nid] = $emptyCombat;
			}
		}

		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		if (!$prefer_quest || empty($AllowQuestsNPC) || $zone_short === '' || empty($tbquestnpc)) {
			return;
		}
		if (!function_exists('quest_tables_ready') || !quest_tables_ready($db)) {
			return;
		}
		$urlCache = &map_npc_page_url_cache();
		$questIds = array();
		$qq = mysqli_query($db, "SELECT npc_id FROM $tbquestnpc
			WHERE zone_short='" . addslashes($zone_short) . "' AND npc_id IN ($idList)");
		while ($qq && ($qr = mysqli_fetch_assoc($qq))) {
			$questIds[(int)$qr['npc_id']] = true;
		}
		if ($qq) {
			mysqli_free_result($qq);
		}
		foreach ($ids as $nid => $_) {
			$key = $nid . '|' . $zone_short;
			if (isset($urlCache[$key])) {
				continue;
			}
			if (isset($questIds[$nid]) && function_exists('quest_npc_detail_url')) {
				$urlCache[$key] = quest_npc_detail_url($nid, $zone_short);
			} else {
				$urlCache[$key] = $root_url . 'npc.php?id=' . $nid;
			}
		}
	}
}

if (!function_exists('map_npc_row_cache')) {
	function &map_npc_row_cache()
	{
		static $cache = array();
		return $cache;
	}
}

if (!function_exists('fetch_nearby_npc_spawns')) {
	/**
	 * Static spawn2 NPCs near one or more anchors (XY range + |Δz|<20).
	 * One closest point per npc_types.id; ordered by distance. Not live pops.
	 *
	 * @param string $zone_short
	 * @param array  $anchors list of {x,y,z?}
	 * @param int    $max_range XY radius to fetch (slider max; JS filters down)
	 * @param array  $exclude_npc_ids npc_types.id values to omit
	 * @param int    $cap max unique NPCs returned
	 * @return array list of {x,y,z,label,npc_id,url,kind=nearby,dist}
	 */
	function fetch_nearby_npc_spawns($zone_short, $anchors, $max_range = 500, $exclude_npc_ids = array(), $cap = 200)
	{
		global $db, $tbspawn2, $tbspawnentry, $tbnpctypes, $tbnpcfaction, $root_url, $HideInvisibleMen;

		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		$max_range = (int)$max_range;
		if ($max_range < 0) {
			$max_range = 0;
		}
		if ($max_range > 500) {
			$max_range = 500;
		}
		$cap = (int)$cap;
		if ($cap < 1) {
			$cap = 200;
		}
		if ($cap > 256) {
			$cap = 256;
		}
		if ($zone_short === '' || !is_array($anchors) || count($anchors) === 0) {
			return array();
		}

		$safe_anchors = array();
		foreach ($anchors as $a) {
			if (!is_array($a) || !isset($a['x']) || !isset($a['y'])) {
				continue;
			}
			$safe_anchors[] = array(
				'x' => (float)$a['x'],
				'y' => (float)$a['y'],
				'z' => (isset($a['z']) && is_numeric($a['z'])) ? (float)$a['z'] : null,
			);
		}
		if (count($safe_anchors) === 0) {
			return array();
		}

		$exclude = array();
		foreach ((array)$exclude_npc_ids as $eid) {
			$eid = (int)$eid;
			if ($eid > 0) {
				$exclude[$eid] = true;
			}
		}

		$range2 = $max_range * $max_range;
		$or_parts = array();
		foreach ($safe_anchors as $a) {
			$ax = (float)$a['x'];
			$ay = (float)$a['y'];
			$xy = "(($ax-$tbspawn2.x)*($ax-$tbspawn2.x)+($ay-$tbspawn2.y)*($ay-$tbspawn2.y))<$range2";
			if ($a['z'] !== null) {
				$az = (float)$a['z'];
				$or_parts[] = "($xy AND (ABS($az-$tbspawn2.z)<20))";
			} else {
				$or_parts[] = "($xy)";
			}
		}
		$near_sql = '(' . implode(' OR ', $or_parts) . ')';

		$filter = function_exists('gatefilter') ? gatefilter(array($tbspawnentry, $tbspawn2)) : '';
		$invis = '';
		if (!empty($HideInvisibleMen)) {
			$invis = " AND $tbnpctypes.race!=127 AND $tbnpctypes.race!=240";
		}
		$nontarget = map_sql_exclude_nontargetable_bodytypes($tbnpctypes);

		$nf = !empty($tbnpcfaction) ? $tbnpcfaction : 'npc_faction';
		$query = "SELECT $tbnpctypes.id AS npc_id, $tbnpctypes.name AS npc_name,
				$tbspawn2.x AS x, $tbspawn2.y AS y, $tbspawn2.z AS z,
				$tbnpctypes.aggroradius AS aggroradius,
				$tbnpctypes.assistradius AS assistradius,
				$tbnpctypes.npc_faction_id AS npc_faction_id,
				IFNULL($nf.primaryfaction, 0) AS primary_faction_id,
				IFNULL($nf.ignore_primary_assist, 0) AS ignore_primary_assist
			FROM $tbspawn2
			JOIN $tbspawnentry ON $tbspawnentry.spawngroupID = $tbspawn2.spawngroupID
			JOIN $tbnpctypes ON $tbnpctypes.id = $tbspawnentry.npcID
			LEFT JOIN $nf ON $nf.id = $tbnpctypes.npc_faction_id
			WHERE $tbspawn2.zone = '" . addslashes($zone_short) . "'
			AND $near_sql
			$invis
			$nontarget
			$filter
			LIMIT 2000";
		$result = mysqli_query($db, $query);
		if (!$result) {
			return array();
		}

		$best = array();
		while ($row = mysqli_fetch_assoc($result)) {
			$nid = (int)$row['npc_id'];
			if ($nid <= 0 || isset($exclude[$nid])) {
				continue;
			}
			$px = (float)$row['x'];
			$py = (float)$row['y'];
			$pz = (float)$row['z'];
			$min_d2 = null;
			foreach ($safe_anchors as $a) {
				$dx = $a['x'] - $px;
				$dy = $a['y'] - $py;
				$d2 = $dx * $dx + $dy * $dy;
				if ($a['z'] !== null && abs($a['z'] - $pz) >= 20) {
					continue;
				}
				if ($min_d2 === null || $d2 < $min_d2) {
					$min_d2 = $d2;
				}
			}
			if ($min_d2 === null || $min_d2 > $range2) {
				continue;
			}
			if (!isset($best[$nid]) || $min_d2 < $best[$nid]['d2']) {
				$label = $row['npc_name'];
				if (function_exists('ReadableNpcName')) {
					$label = ReadableNpcName($row['npc_name']);
				} else {
					$label = str_replace('_', ' ', (string)$row['npc_name']);
				}
				list($aggro, $assist) = map_effective_aggro_assist($row['aggroradius'], $row['assistradius']);
				$best[$nid] = array(
					'x' => $px,
					'y' => $py,
					'z' => $pz,
					'label' => $label,
					'npc_id' => $nid,
					'url' => $root_url . 'npc.php?id=' . $nid,
					'kind' => 'nearby',
					'dist' => sqrt($min_d2),
					'd2' => $min_d2,
					'aggroradius' => $aggro,
					'assistradius' => $assist,
					'npc_faction_id' => (int)$row['npc_faction_id'],
					'primary_faction_id' => (int)$row['primary_faction_id'],
					'ignore_primary_assist' => (int)$row['ignore_primary_assist'],
				);
			}
		}
		mysqli_free_result($result);

		uasort($best, function ($a, $b) {
			if ($a['d2'] == $b['d2']) {
				return strcmp($a['label'], $b['label']);
			}
			return ($a['d2'] < $b['d2']) ? -1 : 1;
		});

		$out = array();
		foreach ($best as $row) {
			unset($row['d2']);
			$out[] = $row;
			if (count($out) >= $cap) {
				break;
			}
		}
		return $out;
	}
}

if (!function_exists('fetch_zone_npc_map_spawns')) {
	/**
	 * All spawn2 NPC points in a zone for map Nearby navigation (client filters by dist).
	 * Includes agro/assist/faction meta; excludes given npc_types.ids (page focus stays red).
	 *
	 * @param string $zone_short
	 * @param array  $exclude_npc_ids
	 * @param int    $cap soft safety cap on points
	 * @return array list of nearby-shaped points (no dist; kind=nearby)
	 */
	function fetch_zone_npc_map_spawns($zone_short, $exclude_npc_ids = array(), $cap = 4000)
	{
		global $db, $tbspawn2, $tbspawnentry, $tbnpctypes, $tbnpcfaction, $root_url, $HideInvisibleMen;
		static $pool_cache = array();

		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		$cap = (int)$cap;
		if ($cap < 1) {
			$cap = 4000;
		}
		if ($cap > 8000) {
			$cap = 8000;
		}
		if ($zone_short === '') {
			return array();
		}

		$exclude = array();
		foreach ((array)$exclude_npc_ids as $eid) {
			$eid = (int)$eid;
			if ($eid > 0) {
				$exclude[$eid] = true;
			}
		}

		$cache_key = $zone_short . '|' . $cap;
		if (!isset($pool_cache[$cache_key])) {
			$filter = function_exists('gatefilter') ? gatefilter(array($tbspawnentry, $tbspawn2)) : '';
			$invis = '';
			if (!empty($HideInvisibleMen)) {
				$invis = " AND $tbnpctypes.race!=127 AND $tbnpctypes.race!=240";
			}
			$nontarget = map_sql_exclude_nontargetable_bodytypes($tbnpctypes);
			$nf = !empty($tbnpcfaction) ? $tbnpcfaction : 'npc_faction';
			$query = "SELECT $tbnpctypes.id AS npc_id, $tbnpctypes.name AS npc_name,
					$tbspawn2.x AS x, $tbspawn2.y AS y, $tbspawn2.z AS z,
					$tbnpctypes.aggroradius AS aggroradius,
					$tbnpctypes.assistradius AS assistradius,
					$tbnpctypes.npc_faction_id AS npc_faction_id,
					IFNULL($nf.primaryfaction, 0) AS primary_faction_id,
					IFNULL($nf.ignore_primary_assist, 0) AS ignore_primary_assist
				FROM $tbspawn2
				JOIN $tbspawnentry ON $tbspawnentry.spawngroupID = $tbspawn2.spawngroupID
				JOIN $tbnpctypes ON $tbnpctypes.id = $tbspawnentry.npcID
				LEFT JOIN $nf ON $nf.id = $tbnpctypes.npc_faction_id
				WHERE $tbspawn2.zone = '" . addslashes($zone_short) . "'
				$invis
				$nontarget
				$filter
				LIMIT " . (int)$cap;
			$result = mysqli_query($db, $query);
			$full = array();
			if ($result) {
				$seen = array();
				while ($row = mysqli_fetch_assoc($result)) {
					$nid = (int)$row['npc_id'];
					if ($nid <= 0) {
						continue;
					}
					$px = (float)$row['x'];
					$py = (float)$row['y'];
					$pz = (float)$row['z'];
					$key = $nid . '|' . $px . '|' . $py . '|' . $pz;
					if (isset($seen[$key])) {
						continue;
					}
					$seen[$key] = true;
					$label = $row['npc_name'];
					if (function_exists('ReadableNpcName')) {
						$label = ReadableNpcName($row['npc_name']);
					} else {
						$label = str_replace('_', ' ', (string)$row['npc_name']);
					}
					list($aggro, $assist) = map_effective_aggro_assist($row['aggroradius'], $row['assistradius']);
					$full[] = array(
						'x' => $px,
						'y' => $py,
						'z' => $pz,
						'label' => $label,
						'npc_id' => $nid,
						'url' => $root_url . 'npc.php?id=' . $nid,
						'kind' => 'nearby',
						'aggroradius' => $aggro,
						'assistradius' => $assist,
						'npc_faction_id' => (int)$row['npc_faction_id'],
						'primary_faction_id' => (int)$row['primary_faction_id'],
						'ignore_primary_assist' => (int)$row['ignore_primary_assist'],
					);
					if (count($full) >= $cap) {
						break;
					}
				}
				mysqli_free_result($result);
			}
			$pool_cache[$cache_key] = $full;
		}

		if (count($exclude) === 0) {
			return $pool_cache[$cache_key];
		}
		$out = array();
		foreach ($pool_cache[$cache_key] as $pt) {
			$nid = isset($pt['npc_id']) ? (int)$pt['npc_id'] : 0;
			if ($nid > 0 && isset($exclude[$nid])) {
				continue;
			}
			$out[] = $pt;
		}
		return $out;
	}
}

if (!function_exists('render_interactive_map')) {
	/**
	 * Emit map controls + Konva container + boot config.
	 *
	 * @param string $short_name zone short name
	 * @param array  $spawn_points list of ['x'=>,'y'=>,'z'=>optional,'label'=>optional] in spawn2 /loc axes
	 * @param array  $path_points  optional map of path id => list of {x,y}
	 * @param array  $roam_boxes   optional list of min_x,max_x,min_y,max_y (spawn2/loc axes)
	 * @param string $fit          initial view: 'spawns' (frame spawn points) or 'zone' (whole map)
	 * @param array  $options      optional: all_paths_url, all_paths_active, npc_paths_url,
	 *                             nearby_points, nearby_default_range, nearby_max_range, nearby_min_range
	 */
	function render_interactive_map($short_name, $spawn_points = array(), $path_points = array(), $roam_boxes = array(), $fit = 'spawns', $options = array())
	{
		global $map_txt_url, $root_url, $SpawngroupAroundRange;
		static $map_render_seq = 0;
		static $map_scripts_emitted = false;

		$short_name = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$short_name);
		if (!map_txt_available($short_name)) {
			return;
		}

		$layers = map_txt_layers($short_name);

		$safe_points = array();
		foreach ($spawn_points as $pt) {
			$entry = map_sanitize_spawn_point($pt);
			if ($entry !== null) {
				$safe_points[] = $entry;
			}
		}

		$safe_nearby = array();
		$nearby_src = isset($options['nearby_points']) && is_array($options['nearby_points'])
			? $options['nearby_points'] : array();
		$nearby_exclude = array();
		if (!empty($options['nearby_exclude_npc_ids']) && is_array($options['nearby_exclude_npc_ids'])) {
			foreach ($options['nearby_exclude_npc_ids'] as $eid) {
				$eid = (int)$eid;
				if ($eid > 0) {
					$nearby_exclude[$eid] = true;
				}
			}
		}
		foreach ($nearby_src as $pt) {
			$entry = map_sanitize_spawn_point($pt);
			if ($entry !== null) {
				if (empty($entry['kind'])) {
					$entry['kind'] = 'nearby';
				}
				$safe_nearby[] = $entry;
			}
		}

		$nearby_min = isset($options['nearby_min_range']) ? (int)$options['nearby_min_range'] : 0;
		$nearby_max = isset($options['nearby_max_range']) ? (int)$options['nearby_max_range'] : 500;
		$nearby_default = isset($options['nearby_default_range'])
			? (int)$options['nearby_default_range']
			: (isset($SpawngroupAroundRange) ? (int)$SpawngroupAroundRange : 100);
		if ($nearby_min < 0) {
			$nearby_min = 0;
		}
		if ($nearby_max < $nearby_min) {
			$nearby_max = 500;
		}
		if ($nearby_default < $nearby_min) {
			$nearby_default = $nearby_min;
		}
		if ($nearby_default > $nearby_max) {
			$nearby_default = $nearby_max;
		}
		// Share one zone nearby JSON blob across every map on the page (grimling-scale payload cut).
		$nearby_share = !empty($options['nearby_share']) && count($safe_nearby) > 0 && $short_name !== '';
		$nearby_points_key = '';
		static $nearby_pools_emitted = array();
		if ($nearby_share) {
			$nearby_points_key = $short_name;
			if (empty($nearby_pools_emitted[$nearby_points_key])) {
				echo "<script>window.AllacloneNearbyPools=window.AllacloneNearbyPools||{};"
					. "window.AllacloneNearbyPools[" . json_encode($nearby_points_key)
					. "]=" . json_encode($safe_nearby, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
					. ";</script>\n";
				$nearby_pools_emitted[$nearby_points_key] = true;
			}
			$safe_nearby = array();
		} elseif (count($nearby_exclude) > 0 && count($safe_nearby) > 0) {
			$filtered = array();
			foreach ($safe_nearby as $pt) {
				$nid = isset($pt['npc_id']) ? (int)$pt['npc_id'] : 0;
				if ($nid > 0 && isset($nearby_exclude[$nid])) {
					continue;
				}
				$filtered[] = $pt;
			}
			$safe_nearby = $filtered;
		}
		$has_nearby = ($nearby_points_key !== '') || count($safe_nearby) > 0;

		$safe_roam = array();
		foreach ($roam_boxes as $box) {
			if (!is_array($box)) {
				continue;
			}
			if (!isset($box['min_x'], $box['max_x'], $box['min_y'], $box['max_y'])) {
				continue;
			}
			$entry = array(
				'min_x' => (float)$box['min_x'],
				'max_x' => (float)$box['max_x'],
				'min_y' => (float)$box['min_y'],
				'max_y' => (float)$box['max_y'],
			);
			if (!empty($box['kind'])) {
				$entry['kind'] = (string)$box['kind'];
			}
			if (!empty($box['label'])) {
				$entry['label'] = (string)$box['label'];
			}
			if (!empty($box['npc_id'])) {
				$entry['npc_id'] = (int)$box['npc_id'];
			}
			$safe_roam[] = $entry;
		}

		$path_count = is_array($path_points) ? count($path_points) : 0;
		$has_paths = $path_count > 0 || count($safe_roam) > 0;

		// Floor list is filled in JS from Brewall color levels in the map files.
		// Stepped Z fade: 0/5/10/15/20/50/off (index 6 = off). Start off.
		$z_fade_step = 6;

		$map_render_seq++;
		$suffix = '-' . $map_render_seq;
		$container_id = 'konva-container' . $suffix;
		$controls_id = 'map-controls' . $suffix;
		$focus_npc_id = isset($options['focus_npc_id']) ? (int)$options['focus_npc_id'] : 0;
		if ($focus_npc_id <= 0) {
			foreach ($safe_points as $sp) {
				if (!empty($sp['npc_id'])) {
					$focus_npc_id = (int)$sp['npc_id'];
					break;
				}
			}
		}
		$map_focus_url = isset($options['map_focus_url']) ? (string)$options['map_focus_url'] : ($root_url . 'map_focus.php');
		$push_state_npc = !empty($options['push_state_npc']);
		$prefer_quest_focus = !empty($options['prefer_quest_focus']);
		$can_cycle_focus = ($map_focus_url !== '' && $short_name !== '');

		$config = array(
			'containerId' => $container_id,
			'controlsId' => $controls_id,
			'selectionId' => 'map-selection' . $suffix,
			'mapBaseUrl' => $map_txt_url,
			'layerFiles' => $layers,
			'spawnPoints' => $safe_points,
			'nearbyPoints' => $safe_nearby,
			'nearbyPointsKey' => $nearby_points_key,
			'nearbyExcludeNpcIds' => array_map('intval', array_keys($nearby_exclude)),
			'nearbyDefaultRange' => $nearby_default,
			'nearbyMaxRange' => $nearby_max,
			'nearbyMinRange' => $nearby_min,
			'nearbyEnabled' => $has_nearby,
			'pathPoints' => $path_points ? $path_points : new stdClass(),
			'roamBoxes' => $safe_roam,
			'fit' => ($fit === 'zone') ? 'zone' : 'spawns',
			'zFadeStep' => $z_fade_step,
			'showPaths' => $has_paths,
			'zoneShort' => $short_name,
			'focusNpcId' => $focus_npc_id,
			'mapFocusUrl' => $map_focus_url,
			'pushStateNpc' => $push_state_npc,
			'preferQuestFocus' => $prefer_quest_focus,
			'allPathsActive' => !empty($options['all_paths_active']),
		);

		echo "<div class='interactive-map-wrap'>\n";
		echo "<div id='" . htmlspecialchars($controls_id, ENT_QUOTES) . "' class='map-controls'>\n";
		echo "<span class='map-zoom-controls' role='group' aria-label='Zoom'>";
		echo "<button type='button' data-map-control='zoom-out' title='Zoom out'>−</button>";
		echo "<button type='button' data-map-control='zoom-in' title='Zoom in'>+</button>";
		echo "</span>\n";
		// Paths control stays available when focus cycling can load pathgrids dynamically.
		if ($has_paths || ($can_cycle_focus && $has_nearby)) {
			echo "<label><input type='checkbox' data-map-control='paths'" . ($has_paths ? ' checked' : '') . "> Paths</label>\n";
		}
		if ($has_nearby) {
			echo "<button type='button' class='map-nearby-toggle' data-map-control='nearby' aria-pressed='true'>Hide nearby</button>\n";
		}
		echo "<label data-map-control-wrap='z-floor' class='map-z-floor' hidden>Floor ";
		echo "<button type='button' data-map-control='z-prev' title='Previous floor'>&lt;</button> ";
		echo "<select data-map-control='z-focus'></select> ";
		echo "<button type='button' data-map-control='z-next' title='Next floor'>&gt;</button>";
		echo "</label>\n";
		echo "<button type='button' data-map-control='reset'>Reset view</button>\n";

		echo "<details class='map-controls-more'>\n";
		echo "<summary>More</summary>\n";
		echo "<div class='map-controls-more-body'>\n";
		echo "<label>Line weight <input type='range' min='1' max='6' value='2' data-map-control='line-weight'></label>\n";
		if (count($safe_points) > 0) {
			echo "<label><input type='checkbox' data-map-control='animate'> Animate spawns</label>\n";
		}
		$all_paths_url = isset($options['all_paths_url']) ? (string)$options['all_paths_url'] : '';
		$npc_paths_url = isset($options['npc_paths_url']) ? (string)$options['npc_paths_url'] : '';
		$all_paths_active = !empty($options['all_paths_active']);
		if ($all_paths_url !== '' && $npc_paths_url !== '') {
			$toggle_href = $all_paths_active ? $npc_paths_url : $all_paths_url;
			$toggle_label = $all_paths_active ? 'NPC paths only' : 'All zone paths';
			echo "<label><input type='checkbox' data-map-control='all-paths'" . ($all_paths_active ? ' checked' : '')
				. " data-map-href='" . htmlspecialchars($toggle_href, ENT_QUOTES) . "'> "
				. htmlspecialchars($toggle_label) . "</label>\n";
		}
		if ($has_nearby) {
			echo "<label class='map-nearby-range' title='XY distance from page spawn (static DB spawn points)'>";
			echo "Nearby radius <input type='range' min='" . (int)$nearby_min . "' max='" . (int)$nearby_max
				. "' step='5' value='" . (int)$nearby_default . "' data-map-control='nearby-range'>";
			echo " <span data-map-control='nearby-range-value'>" . (int)$nearby_default . "</span>";
			echo " <span class='map-nearby-range-count' data-map-control='nearby-range-count'></span></label>\n";
			echo "<label class='map-agro-circles' title='Draw agro (red) and assist (yellow) radius for the selected NPC'>";
			echo "<input type='checkbox' data-map-control='agro-circles'> Agro circles</label>\n";
		}
		echo "<label data-map-control-wrap='z-fade' class='map-z-fade' title='Off-level opacity: 0 / 5 / 10 / 15 / 20 / 50 / off'>";
		echo "Z fade <input type='range' min='0' max='6' step='1' value='" . (int)$z_fade_step . "' data-map-control='z-fade'>";
		echo " <span data-map-control='z-fade-value'>off</span></label>\n";

		// _1 files in Brewall packs hold the place-name labels; they start hidden to keep the map readable.
		foreach ($layers as $layer) {
			if ($layer['key'] === 'base') {
				$label = 'Map';
				$checked = ' checked';
			} elseif ($layer['key'] === '1') {
				$label = 'Labels';
				$checked = '';
			} else {
				$label = 'Layer ' . $layer['key'];
				$checked = ' checked';
			}
			echo "<label><input type='checkbox' data-map-layer='" . htmlspecialchars($layer['key'], ENT_QUOTES) . "'$checked> " . htmlspecialchars($label) . "</label>\n";
		}
		echo "</div>\n";
		echo "</details>\n";

		echo "</div>\n";
		// Text alternative for screen readers: what is plotted, not the picture.
		$kind_counts = array('wave' => 0, 'quest' => 0, 'fixed' => 0);
		foreach ($safe_points as $sp) {
			$k = isset($sp['kind']) ? $sp['kind'] : '';
			if ($k === 'wave') {
				$kind_counts['wave']++;
			} elseif ($k === 'cosspawn') {
				$kind_counts['quest']++;
			} else {
				$kind_counts['fixed']++;
			}
		}
		$aria = 'Map of ' . $short_name . ' with ' . count($safe_points) . ' marked spawn point' . (count($safe_points) === 1 ? '' : 's');
		if ($kind_counts['wave'] > 0) {
			$aria .= ' (' . $kind_counts['wave'] . ' wave)';
		}
		$aria .= '. Arrow keys pan, plus and minus zoom, 0 resets the view.';
		$help_id = 'map-help' . $suffix;
		echo "<div id='" . htmlspecialchars($container_id, ENT_QUOTES) . "' class='konva-container' role='application' aria-label='"
			. htmlspecialchars($aria, ENT_QUOTES) . "' aria-describedby='" . htmlspecialchars($help_id, ENT_QUOTES) . "' tabindex='0'></div>\n";

		// Selected-ring readout: hidden until a ring is clicked or tapped (JS fills it in).
		$selection_id = 'map-selection' . $suffix;
		echo "<p id='" . htmlspecialchars($selection_id, ENT_QUOTES) . "' class='map-selection' hidden aria-live='polite'>"
			. "<strong data-map-control='focus-label'></strong> <span class='map-selection-note' data-map-control='focus-note'></span> "
			. "<a data-map-control='focus-open' href='#'>Open NPC page</a></p>\n";

		// Legend: only the marker types that are actually on this map.
		$legend = array();
		if ($kind_counts['fixed'] > 0) {
			$legend[] = array('fixed', 'Spawn point');
		}
		if ($kind_counts['quest'] > 0) {
			$legend[] = array('quest', 'Quest-related spawn');
		}
		if ($kind_counts['wave'] > 0) {
			$legend[] = array('wave', 'Wave spawn point');
		}
		if ($has_nearby) {
			$legend[] = array('nearby', 'Nearby static spawn');
		}
		$has_spawn_area = false;
		foreach ($safe_roam as $rb) {
			if (isset($rb['kind']) && $rb['kind'] === 'spawn_box') {
				$has_spawn_area = true;
				break;
			}
		}
		if ($has_spawn_area) {
			$legend[] = array('area', 'Spawn area');
		}
		if (count($legend) > 0) {
			echo "<ul class='map-legend' aria-label='Map legend'>";
			foreach ($legend as $item) {
				echo "<li><span class='map-legend-swatch " . $item[0] . "' aria-hidden='true'></span>" . htmlspecialchars($item[1]) . "</li>";
			}
			echo "</ul>\n";
		}

		// Full instructions once per page; later maps just point back to them.
		static $map_help_emitted = false;
		if (!$map_help_emitted) {
			$hint = 'Drag to pan. Use +/−, pinch, or click the map then scroll to zoom (Ctrl+scroll also works). The corner readout shows /loc coordinates (Y, X).';
			$hint .= ' Use Floor to step through Brewall map levels; click or tap a ring to select it and focus that height.';
			$hint .= ' Open More for line weight, layers, Z fade, and advanced filters.';
			if ($has_paths) {
				$hint .= ' Paths draws NPC grid routes and roam boxes; All zone paths (under More) loads every pathgrid in the zone.';
			}
			if ($has_nearby) {
				$hint .= ' Nearby rings show other static spawns: use Nearby radius under More to filter them; Agro circles draws radii for the selection and recolors assist-linked neighbors. Ctrl-click a ring to open its page in a new tab.';
			}
			echo "<details class='map-help' open><summary>How to use this map</summary><p id='" . htmlspecialchars($help_id, ENT_QUOTES) . "'>" . htmlspecialchars($hint) . "</p></details>\n";
			$map_help_emitted = true;
		} else {
			echo "<p class='map-help' id='" . htmlspecialchars($help_id, ENT_QUOTES) . "'>Controls work the same as on the first map on this page.</p>\n";
		}
		echo "</div>\n";

		$js_base = htmlspecialchars($root_url . 'js/', ENT_QUOTES);
		echo "<script>window.AllacloneMapConfigs = window.AllacloneMapConfigs || [];";
		echo "window.AllacloneMapConfigs.push(" . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ");";
		echo "window.AllacloneMapConfig = window.AllacloneMapConfigs[window.AllacloneMapConfigs.length - 1];</script>\n";
		if (!$map_scripts_emitted) {
			echo "<script src='" . $js_base . "konva.min.js'></script>\n";
			echo "<script src='" . $js_base . "map_viewer.js'></script>\n";
			$map_scripts_emitted = true;
		}
	}
}

if (!function_exists('fetch_npc_map_spawns')) {
	/**
	 * Collect spawn2 points for an NPC in a zone (spawn2 x/y = loc X/Y).
	 */
	function fetch_npc_map_spawns($npc_id, $zone_short)
	{
		global $db, $tbspawn2, $tbspawnentry;

		$npc_id = (int)$npc_id;
		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		if ($npc_id <= 0 || $zone_short === '') {
			return array();
		}

		$spawnentryfilter = function_exists('gatefilter') ? gatefilter(array($tbspawnentry, $tbspawn2)) : '';
		$query = "SELECT DISTINCT $tbspawn2.x, $tbspawn2.y, $tbspawn2.z
			FROM $tbspawn2
			JOIN $tbspawnentry ON $tbspawnentry.spawngroupID = $tbspawn2.spawngroupID
			WHERE $tbspawnentry.npcID = $npc_id
			AND $tbspawn2.zone = '" . addslashes($zone_short) . "'
			$spawnentryfilter
			LIMIT 256";
		$result = mysqli_query($db, $query);
		if (!$result) {
			return array();
		}
		$points = array();
		while ($row = mysqli_fetch_assoc($result)) {
			$points[] = array(
				'x' => (float)$row['x'],
				'y' => (float)$row['y'],
				'z' => (float)$row['z'],
			);
		}
		return $points;
	}
}

if (!function_exists('fetch_npc_quest_map_spawns')) {
	/**
	 * Literal quest-script spawn points (eq.spawn2 / unique_spawn) for an NPC in a zone.
	 */
	function fetch_npc_quest_map_spawns($npc_id, $zone_short)
	{
		global $db, $tbquestspawn;

		$npc_id = (int)$npc_id;
		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		if ($npc_id <= 0 || $zone_short === '' || empty($tbquestspawn)) {
			return array();
		}
		$res = @mysqli_query($db, "SHOW TABLES LIKE '" . addslashes($tbquestspawn) . "'");
		if (!$res || mysqli_num_rows($res) === 0) {
			if ($res) {
				mysqli_free_result($res);
			}
			return array();
		}
		mysqli_free_result($res);

		$query = "SELECT DISTINCT x, y, z
			FROM $tbquestspawn
			WHERE npc_id = $npc_id
			AND zone_short = '" . addslashes($zone_short) . "'
			AND x IS NOT NULL AND y IS NOT NULL
			LIMIT 256";
		$result = mysqli_query($db, $query);
		if (!$result) {
			return array();
		}
		$points = array();
		while ($row = mysqli_fetch_assoc($result)) {
			$points[] = array(
				'x' => (float)$row['x'],
				'y' => (float)$row['y'],
				'z' => (float)$row['z'],
			);
		}
		mysqli_free_result($result);
		return $points;
	}
}

if (!function_exists('fetch_npc_display_map_spawns')) {
	/**
	 * Prefer static spawn2 points; fall back to quest-script spawn coords.
	 * @return array{source: string|null, points: array}
	 */
	function fetch_npc_display_map_spawns($npc_id, $zone_short)
	{
		$points = fetch_npc_map_spawns($npc_id, $zone_short);
		if (count($points) > 0) {
			return array('source' => 'spawn2', 'points' => $points);
		}
		$points = fetch_npc_quest_map_spawns($npc_id, $zone_short);
		if (count($points) > 0) {
			return array('source' => 'quest', 'points' => $points);
		}
		return array('source' => null, 'points' => array());
	}
}

if (!function_exists('fetch_zone_succor_spawn')) {
	function fetch_zone_succor_spawn($zone_row)
	{
		if (!is_array($zone_row)) {
			return array();
		}
		if (!isset($zone_row['safe_x']) || !isset($zone_row['safe_y'])) {
			return array();
		}
		return array(array(
			'x' => (float)$zone_row['safe_x'],
			'y' => (float)$zone_row['safe_y'],
			'z' => isset($zone_row['safe_z']) ? (float)$zone_row['safe_z'] : 0,
			'label' => 'Succor',
			'kind' => 'focus',
		));
	}
}

if (!function_exists('map_enrich_focus_points')) {
	/**
	 * Tag focus spawn rings with npc_id / url / kind=focus for the page NPC.
	 */
	function map_enrich_focus_points($points, $npc_id, $zone_short, $prefer_quest = false)
	{
		$npc_id = (int)$npc_id;
		$url = $npc_id > 0 ? map_npc_page_url($npc_id, $zone_short, $prefer_quest) : '';
		$meta = $npc_id > 0 ? map_npc_combat_meta($npc_id) : array();
		$label = '';
		if ($npc_id > 0) {
			$name = GetFieldByQuery('name', 'SELECT name FROM npc_types WHERE id=' . $npc_id);
			if ($name) {
				$label = function_exists('ReadableNpcName') ? ReadableNpcName($name) : str_replace('_', ' ', $name);
			} else {
				$label = 'NPC ' . $npc_id;
			}
		}
		$out = array();
		foreach ((array)$points as $pt) {
			if (!is_array($pt)) {
				continue;
			}
			$pt['npc_id'] = $npc_id;
			if ($url !== '') {
				$pt['url'] = $url;
			}
			if ($label !== '' && empty($pt['label'])) {
				$pt['label'] = $label;
			}
			if (empty($pt['kind'])) {
				$pt['kind'] = 'focus';
			}
			foreach ($meta as $k => $v) {
				$pt[$k] = $v;
			}
			$out[] = $pt;
		}
		return $out;
	}
}

if (!function_exists('map_with_nearby_options')) {
	/**
	 * Merge zone-wide nearby_points into render_interactive_map $options (client filters by dist).
	 */
	function map_with_nearby_options($zone_short, $anchor_points, $options = array(), $exclude_npc_ids = array())
	{
		global $SpawngroupAroundRange, $root_url;

		$exclude = array();
		foreach ((array)$exclude_npc_ids as $eid) {
			$eid = (int)$eid;
			if ($eid > 0) {
				$exclude[] = $eid;
			}
		}
		foreach ((array)$anchor_points as $pt) {
			if (is_array($pt) && !empty($pt['npc_id'])) {
				$exclude[] = (int)$pt['npc_id'];
			}
		}
		$exclude = array_values(array_unique($exclude));
		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		// Full zone pool (cached); excludes applied in render / JS so multi-map pages can share one JSON blob.
		$nearby = fetch_zone_npc_map_spawns($zone_short, array(), 4000);
		$options['nearby_points'] = $nearby;
		$options['nearby_exclude_npc_ids'] = $exclude;
		$options['nearby_share'] = true;
		$options['nearby_min_range'] = 0;
		// Large max so a maxed slider can reveal the full zone pool from page anchors.
		$options['nearby_max_range'] = 5000;
		$options['nearby_default_range'] = isset($SpawngroupAroundRange)
			? (int)$SpawngroupAroundRange : 100;
		$options['zone_short'] = $zone_short;
		if (empty($options['map_focus_url'])) {
			$options['map_focus_url'] = $root_url . 'map_focus.php';
		}
		return $options;
	}
}

if (!function_exists('build_npc_map_focus_payload')) {
	/**
	 * JSON-ready map focus payload for one NPC in a zone (spawns, paths, nearby).
	 *
	 * @return array{ok:bool,npc_id:int,zone:string,label:string,url:string,spawnPoints:array,pathPoints:array|object,roamBoxes:array,nearbyPoints:array,showPaths:bool}
	 */
	function build_npc_map_focus_payload($npc_id, $zone_short, $all_zone_paths = false, $prefer_quest = false)
	{
		global $root_url;

		$npc_id = (int)$npc_id;
		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		if ($npc_id <= 0 || $zone_short === '') {
			return array('ok' => false, 'error' => 'invalid_params');
		}

		$mapInfo = fetch_npc_display_map_spawns($npc_id, $zone_short);
		$points = map_enrich_focus_points($mapInfo['points'], $npc_id, $zone_short, $prefer_quest);
		if (count($points) === 0) {
			return array('ok' => false, 'error' => 'no_spawns', 'npc_id' => $npc_id, 'zone' => $zone_short);
		}

		$pathing = fetch_npc_map_pathing($npc_id, $zone_short, $all_zone_paths);
		$nearby = fetch_zone_npc_map_spawns($zone_short, array($npc_id), 4000);

		$label = '';
		$name = GetFieldByQuery('name', 'SELECT name FROM npc_types WHERE id=' . $npc_id);
		if ($name) {
			$label = function_exists('ReadableNpcName') ? ReadableNpcName($name) : str_replace('_', ' ', $name);
		} else {
			$label = 'NPC ' . $npc_id;
		}

		$pathPoints = $pathing['pathPoints'];
		if (!is_array($pathPoints) || count($pathPoints) === 0) {
			$pathPoints = new stdClass();
		}
		$showPaths = (is_array($pathing['pathPoints']) && count($pathing['pathPoints']) > 0)
			|| (is_array($pathing['roamBoxes']) && count($pathing['roamBoxes']) > 0);

		$safe_spawns = array();
		foreach ($points as $pt) {
			$e = map_sanitize_spawn_point($pt);
			if ($e !== null) {
				$safe_spawns[] = $e;
			}
		}
		$safe_nearby = array();
		foreach ($nearby as $pt) {
			$e = map_sanitize_spawn_point($pt);
			if ($e !== null) {
				$safe_nearby[] = $e;
			}
		}

		return array(
			'ok' => true,
			'npc_id' => $npc_id,
			'zone' => $zone_short,
			'label' => $label,
			'url' => map_npc_page_url($npc_id, $zone_short, $prefer_quest),
			'spawnPoints' => $safe_spawns,
			'pathPoints' => $pathPoints,
			'roamBoxes' => $pathing['roamBoxes'],
			'nearbyPoints' => $safe_nearby,
			'showPaths' => $showPaths,
		);
	}
}

if (!function_exists('fetch_spawngroup_map_bundle')) {
	/**
	 * Spawn2 points + roam + pathgrids for a spawngroup page map.
	 *
	 * @return array|null {
	 *   sgname, zone_short, zone_long, points, roamBoxes, pathPoints, member_npc_ids
	 * }
	 */
	function fetch_spawngroup_map_bundle($sg_id)
	{
		global $db, $tbspawngroup, $tbspawn2, $tbzones, $tbspawnentry;

		$sg_id = (int)$sg_id;
		if ($sg_id <= 0) {
			return null;
		}

		$filter = function_exists('gatefilter') ? gatefilter(array($tbspawn2)) : '';
		$query = "SELECT $tbspawngroup.name AS sgname,
				$tbspawngroup.min_x, $tbspawngroup.max_x, $tbspawngroup.min_y, $tbspawngroup.max_y,
				$tbspawn2.x, $tbspawn2.y, $tbspawn2.z, $tbspawn2.pathgrid,
				$tbzones.long_name AS zone_long, $tbzones.short_name AS zone_short
			FROM $tbspawngroup
			JOIN $tbspawn2 ON $tbspawn2.spawngroupID = $tbspawngroup.id
			JOIN $tbzones ON $tbzones.short_name = $tbspawn2.zone
			WHERE $tbspawngroup.id = $sg_id
			$filter
			ORDER BY $tbspawn2.id
			LIMIT 256";
		$result = mysqli_query($db, $query);
		if (!$result || mysqli_num_rows($result) === 0) {
			if ($result) {
				mysqli_free_result($result);
			}
			return null;
		}

		$sgname = '';
		$zone_short = '';
		$zone_long = '';
		$points = array();
		$grid_ids = array();
		$roam = array();
		$roam_seen = false;
		while ($row = mysqli_fetch_assoc($result)) {
			if ($sgname === '') {
				$sgname = (string)$row['sgname'];
				$zone_short = (string)$row['zone_short'];
				$zone_long = (string)$row['zone_long'];
			}
			$pt = array(
				'x' => (float)$row['x'],
				'y' => (float)$row['y'],
				'z' => (float)$row['z'],
				'kind' => 'focus',
			);
			if (count($points) === 0 && $sgname !== '') {
				$pt['label'] = $sgname;
			}
			$points[] = $pt;
			$pg = (int)$row['pathgrid'];
			if ($pg > 0) {
				$grid_ids[$pg] = $pg;
			}
			if (!$roam_seen) {
				$min_x = (float)$row['min_x'];
				$max_x = (float)$row['max_x'];
				$min_y = (float)$row['min_y'];
				$max_y = (float)$row['max_y'];
				if ($min_x != 0 || $max_x != 0 || $min_y != 0 || $max_y != 0) {
					$roam[] = array(
						'min_x' => $min_x,
						'max_x' => $max_x,
						'min_y' => $min_y,
						'max_y' => $max_y,
					);
				}
				$roam_seen = true;
			}
		}
		mysqli_free_result($result);

		$member_ids = array();
		$mfilter = function_exists('gatefilter') ? gatefilter(array($tbspawnentry)) : '';
		$mres = mysqli_query($db, "SELECT $tbspawnentry.npcID AS npc_id
			FROM $tbspawnentry
			WHERE $tbspawnentry.spawngroupID = $sg_id
			$mfilter
			LIMIT 256");
		if ($mres) {
			while ($mrow = mysqli_fetch_assoc($mres)) {
				$nid = (int)$mrow['npc_id'];
				if ($nid > 0) {
					$member_ids[] = $nid;
				}
			}
			mysqli_free_result($mres);
		}

		$pathPoints = array();
		if (count($grid_ids) > 0 && $zone_short !== '') {
			$pathPoints = fetch_grid_path_points(map_zone_id_number($zone_short), array_values($grid_ids));
		}

		return array(
			'sgname' => $sgname,
			'zone_short' => $zone_short,
			'zone_long' => $zone_long,
			'points' => $points,
			'roamBoxes' => $roam,
			'pathPoints' => $pathPoints,
			'member_npc_ids' => $member_ids,
		);
	}
}

if (!function_exists('map_zone_id_number')) {
	/** zone.zoneidnumber for a short name, or 0. */
	function map_zone_id_number($zone_short)
	{
		global $db, $tbzones;
		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		if ($zone_short === '' || empty($tbzones)) {
			return 0;
		}
		static $cache = array();
		if (isset($cache[$zone_short])) {
			return $cache[$zone_short];
		}
		$zid = 0;
		$q = "SELECT zoneidnumber FROM $tbzones WHERE short_name='" . addslashes($zone_short) . "' LIMIT 1";
		$res = mysqli_query($db, $q);
		if ($res && ($row = mysqli_fetch_assoc($res))) {
			$zid = (int)$row['zoneidnumber'];
		}
		if ($res) {
			mysqli_free_result($res);
		}
		$cache[$zone_short] = $zid;
		return $zid;
	}
}

if (!function_exists('fetch_grid_path_points')) {
	/**
	 * Load ordered grid_entries waypoints for grid ids in a zone (spawn2 /loc axes).
	 * @param int   $zone_id
	 * @param int[] $grid_ids
	 * @return array map of gridId => list of {x,y}
	 */
	function fetch_grid_path_points($zone_id, $grid_ids)
	{
		global $db, $tbgridentries;

		$zone_id = (int)$zone_id;
		if ($zone_id <= 0 || empty($tbgridentries) || !is_array($grid_ids) || count($grid_ids) === 0) {
			return array();
		}
		$ids = array();
		foreach ($grid_ids as $gid) {
			$gid = (int)$gid;
			if ($gid > 0) {
				$ids[$gid] = $gid;
			}
		}
		if (count($ids) === 0) {
			return array();
		}
		$id_list = implode(',', $ids);
		$query = "SELECT gridid, number, x, y
			FROM $tbgridentries
			WHERE zoneid = $zone_id
			AND gridid IN ($id_list)
			ORDER BY gridid, number";
		$result = mysqli_query($db, $query);
		if (!$result) {
			return array();
		}
		$paths = array();
		while ($row = mysqli_fetch_assoc($result)) {
			$gid = (string)((int)$row['gridid']);
			if (!isset($paths[$gid])) {
				$paths[$gid] = array();
			}
			$paths[$gid][] = array(
				'x' => (float)$row['x'],
				'y' => (float)$row['y'],
			);
		}
		mysqli_free_result($result);
		return $paths;
	}
}

if (!function_exists('fetch_npc_map_paths')) {
	/**
	 * Distinct spawn2.pathgrid polylines for an NPC in a zone.
	 * @return array map of gridId => list of {x,y}
	 */
	function fetch_npc_map_paths($npc_id, $zone_short)
	{
		global $db, $tbspawn2, $tbspawnentry;

		$npc_id = (int)$npc_id;
		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		if ($npc_id <= 0 || $zone_short === '') {
			return array();
		}
		$spawnentryfilter = function_exists('gatefilter') ? gatefilter(array($tbspawnentry, $tbspawn2)) : '';
		$query = "SELECT DISTINCT $tbspawn2.pathgrid
			FROM $tbspawn2
			JOIN $tbspawnentry ON $tbspawnentry.spawngroupID = $tbspawn2.spawngroupID
			WHERE $tbspawnentry.npcID = $npc_id
			AND $tbspawn2.zone = '" . addslashes($zone_short) . "'
			AND $tbspawn2.pathgrid > 0
			$spawnentryfilter
			LIMIT 256";
		$result = mysqli_query($db, $query);
		if (!$result) {
			return array();
		}
		$grid_ids = array();
		while ($row = mysqli_fetch_assoc($result)) {
			$grid_ids[] = (int)$row['pathgrid'];
		}
		mysqli_free_result($result);
		return fetch_grid_path_points(map_zone_id_number($zone_short), $grid_ids);
	}
}

if (!function_exists('fetch_npc_map_roam_boxes')) {
	/**
	 * Non-zero spawngroup roam boxes for an NPC in a zone.
	 * @return array list of min_x,max_x,min_y,max_y
	 */
	function fetch_npc_map_roam_boxes($npc_id, $zone_short)
	{
		global $db, $tbspawn2, $tbspawnentry, $tbspawngroup;

		$npc_id = (int)$npc_id;
		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		if ($npc_id <= 0 || $zone_short === '') {
			return array();
		}
		// spawngroup has no min_expansion / content_flags columns — gate via spawnentry/spawn2 only.
		$spawnentryfilter = function_exists('gatefilter') ? gatefilter(array($tbspawnentry, $tbspawn2)) : '';
		$query = "SELECT DISTINCT
				$tbspawngroup.min_x, $tbspawngroup.max_x, $tbspawngroup.min_y, $tbspawngroup.max_y
			FROM $tbspawngroup
			JOIN $tbspawnentry ON $tbspawnentry.spawngroupID = $tbspawngroup.id
			JOIN $tbspawn2 ON $tbspawn2.spawngroupID = $tbspawngroup.id
			WHERE $tbspawnentry.npcID = $npc_id
			AND $tbspawn2.zone = '" . addslashes($zone_short) . "'
			AND (
				$tbspawngroup.min_x != 0 OR $tbspawngroup.max_x != 0
				OR $tbspawngroup.min_y != 0 OR $tbspawngroup.max_y != 0
			)
			$spawnentryfilter
			LIMIT 64";
		$result = mysqli_query($db, $query);
		if (!$result) {
			return array();
		}
		$boxes = array();
		while ($row = mysqli_fetch_assoc($result)) {
			$boxes[] = array(
				'min_x' => (float)$row['min_x'],
				'max_x' => (float)$row['max_x'],
				'min_y' => (float)$row['min_y'],
				'max_y' => (float)$row['max_y'],
			);
		}
		mysqli_free_result($result);
		return $boxes;
	}
}

if (!function_exists('fetch_zone_map_paths')) {
	/**
	 * Distinct pathgrids used by any spawn2 in the zone (capped).
	 * @return array map of gridId => list of {x,y}
	 */
	function fetch_zone_map_paths($zone_short, $cap = 128)
	{
		global $db, $tbspawn2;

		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		$cap = (int)$cap;
		if ($cap <= 0) {
			$cap = 128;
		}
		if ($zone_short === '') {
			return array();
		}
		$spawn2filter = function_exists('gatefilter') ? gatefilter(array($tbspawn2)) : '';
		$query = "SELECT DISTINCT pathgrid
			FROM $tbspawn2
			WHERE zone = '" . addslashes($zone_short) . "'
			AND pathgrid > 0
			$spawn2filter
			ORDER BY pathgrid
			LIMIT $cap";
		$result = mysqli_query($db, $query);
		if (!$result) {
			return array();
		}
		$grid_ids = array();
		while ($row = mysqli_fetch_assoc($result)) {
			$grid_ids[] = (int)$row['pathgrid'];
		}
		mysqli_free_result($result);
		return fetch_grid_path_points(map_zone_id_number($zone_short), $grid_ids);
	}
}

if (!function_exists('fetch_npc_quest_move_dests')) {
	/**
	 * Literal quest_move_to destinations for an NPC in a zone.
	 * @return array list of {x,y,z,choose_group,timer_name}
	 */
	function fetch_npc_quest_move_dests($npc_id, $zone_short)
	{
		global $db, $tbquestmoveto;

		$npc_id = (int)$npc_id;
		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		if ($npc_id <= 0 || $zone_short === '' || empty($tbquestmoveto)) {
			return array();
		}
		$res = @mysqli_query($db, "SHOW TABLES LIKE '" . addslashes($tbquestmoveto) . "'");
		if (!$res || mysqli_num_rows($res) === 0) {
			if ($res) {
				mysqli_free_result($res);
			}
			return array();
		}
		mysqli_free_result($res);

		$query = "SELECT x, y, z, choose_group, timer_name
			FROM $tbquestmoveto
			WHERE npc_id = $npc_id
			AND zone_short = '" . addslashes($zone_short) . "'
			ORDER BY choose_group, id
			LIMIT 256";
		$result = mysqli_query($db, $query);
		if (!$result) {
			return array();
		}
		$dests = array();
		while ($row = mysqli_fetch_assoc($result)) {
			$dests[] = array(
				'x' => (float)$row['x'],
				'y' => (float)$row['y'],
				'z' => (float)$row['z'],
				'choose_group' => (int)$row['choose_group'],
				'timer_name' => (string)$row['timer_name'],
			);
		}
		mysqli_free_result($result);
		return $dests;
	}
}

if (!function_exists('fetch_npc_quest_move_paths')) {
	/**
	 * Polylines from this NPC's spawn points to each quest_move_to destination.
	 * Keys: qmove:{npc}:{n}
	 * @return array map of pathId => list of {x,y}
	 */
	function fetch_npc_quest_move_paths($npc_id, $zone_short)
	{
		$npc_id = (int)$npc_id;
		$dests = fetch_npc_quest_move_dests($npc_id, $zone_short);
		if (count($dests) === 0) {
			return array();
		}
		$mapInfo = fetch_npc_display_map_spawns($npc_id, $zone_short);
		$spawns = $mapInfo['points'];
		if (count($spawns) === 0) {
			// Dest-only markers as single-point "paths" so the map still shows movement targets.
			$paths = array();
			foreach ($dests as $i => $d) {
				$paths['qmove:' . $npc_id . ':' . $i] = array(
					array('x' => $d['x'], 'y' => $d['y']),
				);
			}
			return $paths;
		}
		$paths = array();
		$n = 0;
		foreach ($spawns as $sp) {
			foreach ($dests as $d) {
				$paths['qmove:' . $npc_id . ':' . $n] = array(
					array('x' => (float)$sp['x'], 'y' => (float)$sp['y']),
					array('x' => $d['x'], 'y' => $d['y']),
				);
				$n++;
			}
		}
		return $paths;
	}
}

if (!function_exists('fetch_npc_event_cosspawn_points')) {
	/**
	 * Co-spawn map points for NPCs sharing a trade/event source with $npc_id.
	 * Includes this NPC and siblings; labels use ReadableNpcName when available.
	 * @return array list of {x,y,z,label,npc_id,url,kind=cosspawn|focus}
	 */
	function fetch_npc_event_cosspawn_points($npc_id, $zone_short)
	{
		global $db, $tbquestspawn;

		$npc_id = (int)$npc_id;
		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		if ($npc_id <= 0 || $zone_short === '' || empty($tbquestspawn)) {
			return array();
		}
		$res = @mysqli_query($db, "SHOW TABLES LIKE '" . addslashes($tbquestspawn) . "'");
		if (!$res || mysqli_num_rows($res) === 0) {
			if ($res) {
				mysqli_free_result($res);
			}
			return array();
		}
		mysqli_free_result($res);

		$escZone = addslashes($zone_short);
		$srcRes = mysqli_query($db, "SELECT DISTINCT source_npc_id FROM $tbquestspawn
			WHERE npc_id=$npc_id AND zone_short='$escZone' AND source_npc_id > 0 LIMIT 20");
		if (!$srcRes || mysqli_num_rows($srcRes) === 0) {
			if ($srcRes) {
				mysqli_free_result($srcRes);
			}
			return array();
		}
		$sources = array();
		while ($row = mysqli_fetch_assoc($srcRes)) {
			$sources[] = (int)$row['source_npc_id'];
		}
		mysqli_free_result($srcRes);
		if (count($sources) === 0) {
			return array();
		}
		$srcList = implode(',', $sources);
		$query = "SELECT npc_id, x, y, z FROM $tbquestspawn
			WHERE zone_short='$escZone' AND source_npc_id IN ($srcList)
			AND x IS NOT NULL AND y IS NOT NULL
			ORDER BY npc_id, id LIMIT 256";
		$result = mysqli_query($db, $query);
		if (!$result) {
			return array();
		}
		$points = array();
		$seen = array();
		while ($row = mysqli_fetch_assoc($result)) {
			$key = $row['npc_id'] . '|' . $row['x'] . '|' . $row['y'] . '|' . $row['z'];
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$nid = (int)$row['npc_id'];
			$label = '';
			if (function_exists('ReadableNpcName')) {
				$name = GetFieldByQuery('name', "SELECT name FROM npc_types WHERE id=$nid");
				$label = $name ? ReadableNpcName($name) : ('NPC ' . $nid);
			} else {
				$label = 'NPC ' . $nid;
			}
			$kind = ($nid === $npc_id) ? 'focus' : 'cosspawn';
			$pt = array(
				'x' => (float)$row['x'],
				'y' => (float)$row['y'],
				'z' => (float)$row['z'],
				'label' => $label,
				'npc_id' => $nid,
				'url' => map_npc_page_url($nid, $zone_short, true),
				'kind' => $kind,
			);
			foreach (map_npc_combat_meta($nid) as $mk => $mv) {
				$pt[$mk] = $mv;
			}
			$points[] = $pt;
		}
		mysqli_free_result($result);
		return $points;
	}
}

if (!function_exists('fetch_npc_quest_spawn_pathgrids')) {
	/**
	 * Distinct pathgrid ids from quest_spawn for an NPC in a zone.
	 * @return int[]
	 */
	function fetch_npc_quest_spawn_pathgrids($npc_id, $zone_short)
	{
		global $db, $tbquestspawn;

		$npc_id = (int)$npc_id;
		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		if ($npc_id <= 0 || $zone_short === '' || empty($tbquestspawn)) {
			return array();
		}
		$res = @mysqli_query($db, "SHOW TABLES LIKE '" . addslashes($tbquestspawn) . "'");
		if (!$res || mysqli_num_rows($res) === 0) {
			if ($res) {
				mysqli_free_result($res);
			}
			return array();
		}
		mysqli_free_result($res);
		$col = @mysqli_query($db, "SHOW COLUMNS FROM $tbquestspawn LIKE 'pathgrid'");
		if (!$col || mysqli_num_rows($col) === 0) {
			if ($col) {
				mysqli_free_result($col);
			}
			return array();
		}
		mysqli_free_result($col);

		$q = mysqli_query($db, "SELECT DISTINCT pathgrid FROM $tbquestspawn
			WHERE npc_id=$npc_id AND zone_short='" . addslashes($zone_short) . "'
			AND pathgrid > 0 LIMIT 64");
		$ids = array();
		while ($q && ($row = mysqli_fetch_assoc($q))) {
			$ids[] = (int)$row['pathgrid'];
		}
		if ($q) {
			mysqli_free_result($q);
		}
		return $ids;
	}
}

if (!function_exists('fetch_npc_quest_spawn_boxes')) {
	/**
	 * Bounded random-area quest_spawn boxes (min_x/max_x/min_y/max_y) for an NPC in a zone.
	 * @return array list of {min_x,max_x,min_y,max_y,kind:'spawn_box',npc_id,label}
	 */
	function fetch_npc_quest_spawn_boxes($npc_id, $zone_short)
	{
		global $db, $tbquestspawn;

		$npc_id = (int)$npc_id;
		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		if ($npc_id <= 0 || $zone_short === '' || empty($tbquestspawn)) {
			return array();
		}
		if (function_exists('quest_tables_ready') && !quest_tables_ready($db)) {
			return array();
		}
		$res = @mysqli_query($db, "SELECT DISTINCT min_x, max_x, min_y, max_y
			FROM $tbquestspawn
			WHERE npc_id=$npc_id AND zone_short='" . addslashes($zone_short) . "'
			AND min_x IS NOT NULL AND max_x IS NOT NULL
			AND min_y IS NOT NULL AND max_y IS NOT NULL
			LIMIT 32");
		if (!$res) {
			return array();
		}
		$label = '';
		$name = GetFieldByQuery('name', 'SELECT name FROM npc_types WHERE id=' . $npc_id);
		if ($name) {
			$label = function_exists('ReadableNpcName') ? ReadableNpcName($name) : str_replace('_', ' ', $name);
		} else {
			$label = 'NPC ' . $npc_id;
		}
		$boxes = array();
		while ($row = mysqli_fetch_assoc($res)) {
			$boxes[] = array(
				'min_x' => (float)$row['min_x'],
				'max_x' => (float)$row['max_x'],
				'min_y' => (float)$row['min_y'],
				'max_y' => (float)$row['max_y'],
				'kind' => 'spawn_box',
				'npc_id' => $npc_id,
				'label' => $label,
			);
		}
		mysqli_free_result($res);
		return $boxes;
	}
}

if (!function_exists('fetch_npc_map_pathing')) {
	/**
	 * Paths + roam for an NPC map; optionally expand paths to all zone grids.
	 * Merges spawn2 pathgrids, quest_spawn.pathgrid, bounded quest spawn boxes, and quest move_to polylines.
	 * @return array{pathPoints: array, roamBoxes: array, allPaths: bool}
	 */
	function fetch_npc_map_pathing($npc_id, $zone_short, $all_zone_paths = false)
	{
		$roam = fetch_npc_map_roam_boxes($npc_id, $zone_short);
		foreach (fetch_npc_quest_spawn_boxes($npc_id, $zone_short) as $sbox) {
			$roam[] = $sbox;
		}
		$scriptPaths = fetch_npc_quest_move_paths($npc_id, $zone_short);
		$questGrids = fetch_grid_path_points(
			map_zone_id_number($zone_short),
			fetch_npc_quest_spawn_pathgrids($npc_id, $zone_short)
		);
		if ($all_zone_paths) {
			$paths = fetch_zone_map_paths($zone_short);
			foreach ($scriptPaths as $k => $pts) {
				$paths[$k] = $pts;
			}
			foreach ($questGrids as $k => $pts) {
				$paths['qgrid:' . $k] = $pts;
			}
			return array(
				'pathPoints' => $paths,
				'roamBoxes' => $roam,
				'allPaths' => true,
			);
		}
		$paths = fetch_npc_map_paths($npc_id, $zone_short);
		foreach ($scriptPaths as $k => $pts) {
			$paths[$k] = $pts;
		}
		foreach ($questGrids as $k => $pts) {
			$paths['qgrid:' . $k] = $pts;
		}
		return array(
			'pathPoints' => $paths,
			'roamBoxes' => $roam,
			'allPaths' => false,
		);
	}
}

if (!function_exists('quest_zone_skip_auto_spawn_map')) {
	/**
	 * Zones excluded from auto encounter / multi-NPC quest spawn aggregation.
	 * potimeb phase scripts need a custom map job, not parser reuse.
	 */
	function quest_zone_skip_auto_spawn_map($zone_short)
	{
		$zone_short = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short));
		return $zone_short === 'potimeb';
	}
}

if (!function_exists('map_quest_spawn_point')) {
	/**
	 * Build a labeled Konva spawn point for a quest-related NPC.
	 * Skips nontargetable bodytypes unless $opts['becomes_targetable'] is set.
	 *
	 * @param array $opts optional: becomes_targetable (bool), label (string)
	 */
	function map_quest_spawn_point($npc_id, $x, $y, $z, $zone_short, $kind = 'cosspawn', $prefer_quest = true, $opts = array())
	{
		$npc_id = (int)$npc_id;
		if ($npc_id <= 0 || !is_numeric($x) || !is_numeric($y)) {
			return null;
		}
		if (!is_array($opts)) {
			$opts = array();
		}
		$label = 'NPC ' . $npc_id;
		$bodytype = null;
		$row = null;
		global $db, $tbnpctypes;
		$tbl = !empty($tbnpctypes) ? $tbnpctypes : 'npc_types';
		$rowCache = &map_npc_row_cache();
		if (array_key_exists($npc_id, $rowCache)) {
			$row = $rowCache[$npc_id];
		} elseif (!empty($db)) {
			$q = mysqli_query($db, "SELECT name, bodytype FROM $tbl WHERE id=$npc_id LIMIT 1");
			if ($q && ($row = mysqli_fetch_assoc($q))) {
				mysqli_free_result($q);
			} elseif ($q) {
				mysqli_free_result($q);
				$row = null;
			}
			$rowCache[$npc_id] = $row;
		}
		if ($row) {
			if (!empty($row['name'])) {
				$label = function_exists('ReadableNpcName')
					? ReadableNpcName($row['name'])
					: str_replace('_', ' ', $row['name']);
			}
			$bodytype = isset($row['bodytype']) ? (int)$row['bodytype'] : null;
		}
		if (!empty($opts['label'])) {
			$label = (string)$opts['label'];
		}
		$renderMeta = array(
			'bodytype' => $bodytype,
			'becomes_targetable' => !empty($opts['becomes_targetable']),
		);
		if (!map_should_render_npc($renderMeta)) {
			return null;
		}
		if ($kind !== 'focus' && $kind !== 'cosspawn' && $kind !== 'nearby' && $kind !== 'wave') {
			$kind = 'cosspawn';
		}
		$pt = array(
			'x' => (float)$x,
			'y' => (float)$y,
			'z' => is_numeric($z) ? (float)$z : 0.0,
			'label' => $label,
			'npc_id' => $npc_id,
			'kind' => $kind,
		);
		if (!empty($opts['becomes_targetable'])) {
			$pt['becomes_targetable'] = true;
		}
		$url = map_npc_page_url($npc_id, $zone_short, $prefer_quest);
		if ($url !== '') {
			$pt['url'] = $url;
		}
		foreach (map_npc_combat_meta($npc_id) as $k => $v) {
			$pt[$k] = $v;
		}
		return $pt;
	}
}

if (!function_exists('map_quest_points_push')) {
	/** Dedupe on npc_id|x|y|z into $out via $seen. */
	function map_quest_points_push(&$out, &$seen, $pt)
	{
		if (!is_array($pt) || !isset($pt['x']) || !isset($pt['y'])) {
			return;
		}
		$nid = isset($pt['npc_id']) ? (int)$pt['npc_id'] : 0;
		$key = $nid . '|' . $pt['x'] . '|' . $pt['y'] . '|' . (isset($pt['z']) ? $pt['z'] : 0);
		if (isset($seen[$key])) {
			return;
		}
		$seen[$key] = true;
		$out[] = $pt;
	}
}

if (!function_exists('map_merge_pathing_bags')) {
	/**
	 * Merge pathPoints (assoc) + roamBoxes (list) from fetch_npc_map_pathing bags.
	 * @return array{pathPoints: array, roamBoxes: array}
	 */
	function map_merge_pathing_bags($bags)
	{
		$paths = array();
		$roam = array();
		$roamSeen = array();
		foreach ((array)$bags as $bag) {
			if (!is_array($bag)) {
				continue;
			}
			if (!empty($bag['pathPoints']) && is_array($bag['pathPoints'])) {
				foreach ($bag['pathPoints'] as $k => $pts) {
					$paths[$k] = $pts;
				}
			}
			if (!empty($bag['roamBoxes']) && is_array($bag['roamBoxes'])) {
				foreach ($bag['roamBoxes'] as $box) {
					if (!is_array($box)) {
						continue;
					}
					$rk = (isset($box['min_x']) ? $box['min_x'] : '') . '|'
						. (isset($box['min_y']) ? $box['min_y'] : '') . '|'
						. (isset($box['max_x']) ? $box['max_x'] : '') . '|'
						. (isset($box['max_y']) ? $box['max_y'] : '') . '|'
						. (isset($box['kind']) ? $box['kind'] : '') . '|'
						. (isset($box['npc_id']) ? (int)$box['npc_id'] : '');
					if (isset($roamSeen[$rk])) {
						continue;
					}
					$roamSeen[$rk] = true;
					$roam[] = $box;
				}
			}
		}
		return array('pathPoints' => $paths, 'roamBoxes' => $roam);
	}
}

if (!function_exists('fetch_encounter_map_data')) {
	/**
	 * Aggregate spawn markers + escort pathing for an encounter card map.
	 * @return array{spawnPoints: array, pathPoints: array, roamBoxes: array}
	 */
	function fetch_encounter_map_data($encounter_id, $zone_short)
	{
		global $db, $tbquestencounter, $tbquestencountermember, $tbquestscriptedge, $tbquestspawn;

		$empty = array('spawnPoints' => array(), 'pathPoints' => array(), 'roamBoxes' => array());
		$encounter_id = (int)$encounter_id;
		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		if ($encounter_id <= 0 || $zone_short === '' || quest_zone_skip_auto_spawn_map($zone_short)) {
			return $empty;
		}
		if (!map_txt_available($zone_short)) {
			return $empty;
		}
		if (!function_exists('quest_encounter_tables_ready') || !quest_encounter_tables_ready($db)) {
			return $empty;
		}

		$escZone = addslashes($zone_short);
		$enc = null;
		$eres = mysqli_query($db, "SELECT id, script_file FROM $tbquestencounter
			WHERE id=$encounter_id AND zone_short='$escZone' LIMIT 1");
		if ($eres && ($enc = mysqli_fetch_assoc($eres))) {
			// ok
		}
		if ($eres) {
			mysqli_free_result($eres);
		}
		if (!$enc) {
			return $empty;
		}

		$members = array(); // npc_id => role
		$mres = mysqli_query($db, "SELECT npc_id, role FROM $tbquestencountermember WHERE encounter_id=$encounter_id");
		while ($mres && ($mr = mysqli_fetch_assoc($mres))) {
			$members[(int)$mr['npc_id']] = $mr['role'];
		}
		if ($mres) {
			mysqli_free_result($mres);
		}

		// Warm request caches for member NPC rows / combat meta / quest URLs (one IN query each).
		if (count($members) > 0) {
			map_preload_npc_map_meta(array_keys($members), $zone_short, true);
		}

		$points = array();
		$seen = array();
		$pathNpcIds = array(); // npc_id => true — path-merge every plotted mover

		foreach ($members as $nid => $role) {
			$nid = (int)$nid;
			if ($nid <= 0) {
				continue;
			}
			$isWave = ($role === 'wave_type');
			if (!$isWave) {
				$info = fetch_npc_display_map_spawns($nid, $zone_short);
				$kind = ($role === 'escort' || $role === 'town' || $role === 'governor' || $role === 'boss')
					? 'focus' : 'cosspawn';
				foreach ($info['points'] as $raw) {
					$pt = map_quest_spawn_point(
						$nid,
						isset($raw['x']) ? $raw['x'] : null,
						isset($raw['y']) ? $raw['y'] : null,
						isset($raw['z']) ? $raw['z'] : 0,
						$zone_short,
						$kind,
						true
					);
					if ($pt) {
						map_quest_points_push($points, $seen, $pt);
						$pathNpcIds[$nid] = true;
					}
				}
				// Escorts etc. still get pathing even with no spawn ring yet.
				$pathNpcIds[$nid] = true;
			}
		}

		// Literal spawn coords from encounter control-flow edges.
		// Wave size/cadence text for tooltips (plain text; only known values).
		$waveSizeText = '';
		if (function_exists('quest_fetch_encounter_waves')) {
			foreach (quest_fetch_encounter_waves($db, $encounter_id) as $wr) {
				if ($wr['kind'] === 'size' && $wr['count_min'] !== null && $wr['count_max'] !== null) {
					$n = ($wr['count_min'] === $wr['count_max']) ? (string)$wr['count_min'] : ($wr['count_min'] . '-' . $wr['count_max']);
					$waveSizeText = $n . ' NPC' . ($wr['count_max'] === 1 ? '' : 's') . ' per wave';
					if (!empty($wr['pool_points']) && $wr['pool_points'] > 1) {
						$waveSizeText .= ', random points out of ' . (int)$wr['pool_points'];
					}
					break;
				}
			}
		}
		$waveSpots = array(); // "x|y|z" => array('first' => point, 'names' => list)

		$edgeRes = mysqli_query($db, "SELECT to_npc_id, trigger_kind, x, y, z FROM $tbquestscriptedge
			WHERE encounter_id=$encounter_id
			AND edge_kind IN ('spawn2','unique_spawn')
			AND x IS NOT NULL AND y IS NOT NULL
			AND to_npc_id IS NOT NULL AND to_npc_id > 0
			LIMIT 512");
		while ($edgeRes && ($er = mysqli_fetch_assoc($edgeRes))) {
			$nid = (int)$er['to_npc_id'];
			$role = isset($members[$nid]) ? $members[$nid] : 'member';
			$isWavePoint = ($er['trigger_kind'] === 'timer');
			$kind = ($role === 'escort' || $role === 'town' || $role === 'governor' || $role === 'boss')
				? 'focus' : 'cosspawn';
			if ($isWavePoint) {
				$kind = 'wave';
			}
			$pt = map_quest_spawn_point($nid, $er['x'], $er['y'], $er['z'], $zone_short, $kind, true);
			if ($pt) {
				if ($isWavePoint) {
					// One marker per spot, listing every wave NPC type that can appear there.
					$wkey = $pt['x'] . '|' . $pt['y'] . '|' . $pt['z'];
					if (!isset($waveSpots[$wkey])) {
						$waveSpots[$wkey] = array('pt' => $pt, 'names' => array());
					}
					if (!in_array($pt['label'], $waveSpots[$wkey]['names'], true)) {
						$waveSpots[$wkey]['names'][] = $pt['label'];
					}
				} else {
					map_quest_points_push($points, $seen, $pt);
				}
				$pathNpcIds[$nid] = true;
			}
		}
		if ($edgeRes) {
			mysqli_free_result($edgeRes);
		}
		foreach ($waveSpots as $spot) {
			$wpt = $spot['pt'];
			$names = $spot['names'];
			$shown = implode(', ', array_slice($names, 0, 3));
			if (count($names) > 3) {
				$shown .= ' +' . (count($names) - 3) . ' more';
			}
			$wpt['label'] = 'Wave spawn point';
			$wpt['note'] = trim(($waveSizeText !== '' ? $waveSizeText . '. ' : '') . 'Can spawn: ' . $shown);
			map_quest_points_push($points, $seen, $wpt);
		}

		// Literal and bounded-area quest_spawn rows from the encounter script file (helper bodies, etc.).
		$encSpawnBoxes = array();
		if (!empty($tbquestspawn) && !empty($enc['script_file'])) {
			$sf = addslashes($enc['script_file']);
			$spRes = @mysqli_query($db, "SELECT npc_id, x, y, z, min_x, max_x, min_y, max_y FROM $tbquestspawn
				WHERE zone_short='$escZone' AND script_file='$sf'
				LIMIT 512");
			while ($spRes && ($sr = mysqli_fetch_assoc($spRes))) {
				$nid = (int)$sr['npc_id'];
				if ($sr['min_x'] !== null && $sr['max_x'] !== null && $sr['min_y'] !== null && $sr['max_y'] !== null) {
					$pathNpcIds[$nid] = true;
					continue;
				}
				$role = isset($members[$nid]) ? $members[$nid] : 'member';
				// Wave types only when they have concrete coords (this row).
				$kind = ($role === 'escort' || $role === 'town' || $role === 'governor' || $role === 'boss')
					? 'focus' : 'cosspawn';
				$pt = map_quest_spawn_point($nid, $sr['x'], $sr['y'], $sr['z'], $zone_short, $kind, true);
				if ($pt) {
					if (isset($waveSpots[$pt['x'] . '|' . $pt['y'] . '|' . $pt['z']])) {
						// Already drawn as a single "wave spawn point" marker.
						$pathNpcIds[$nid] = true;
						continue;
					}
					map_quest_points_push($points, $seen, $pt);
					$pathNpcIds[$nid] = true;
				}
			}
			if ($spRes) {
				mysqli_free_result($spRes);
			}
		}

		$pathBags = array();
		foreach (array_keys($pathNpcIds) as $nid) {
			$pathBags[] = fetch_npc_map_pathing((int)$nid, $zone_short, false);
		}
		$merged = map_merge_pathing_bags($pathBags);
		return array(
			'spawnPoints' => $points,
			'pathPoints' => $merged['pathPoints'],
			'roamBoxes' => $merged['roamBoxes'],
		);
	}
}

if (!function_exists('fetch_npc_quest_spawn_map_points')) {
	/**
	 * Broad quest-related spawn markers for an NPC quest page:
	 * trade cosspawns, forward quest_spawn, death_spawn coords, encounter layout.
	 * @return array list of map points (may be empty)
	 */
	function fetch_npc_quest_spawn_map_points($npc_id, $zone_short)
	{
		global $db, $tbquestspawn, $tbquestdeathspawn;

		$npc_id = (int)$npc_id;
		$zone_short = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zone_short);
		$points = array();
		$seen = array();
		if ($npc_id <= 0 || $zone_short === '' || quest_zone_skip_auto_spawn_map($zone_short)) {
			return $points;
		}

		foreach (fetch_npc_event_cosspawn_points($npc_id, $zone_short) as $pt) {
			map_quest_points_push($points, $seen, $pt);
		}

		$escZone = addslashes($zone_short);

		// Forward: this NPC is the event source (turn-in / script owner).
		if (!empty($tbquestspawn)) {
			$tblOk = @mysqli_query($db, "SHOW TABLES LIKE '" . addslashes($tbquestspawn) . "'");
			$hasSpawn = ($tblOk && mysqli_num_rows($tblOk) > 0);
			if ($tblOk) {
				mysqli_free_result($tblOk);
			}
			if ($hasSpawn) {
				$fwd = mysqli_query($db, "SELECT npc_id, x, y, z FROM $tbquestspawn
					WHERE zone_short='$escZone' AND source_npc_id=$npc_id
					AND x IS NOT NULL AND y IS NOT NULL
					ORDER BY npc_id, id LIMIT 256");
				while ($fwd && ($row = mysqli_fetch_assoc($fwd))) {
					$nid = (int)$row['npc_id'];
					$kind = ($nid === $npc_id) ? 'focus' : 'cosspawn';
					$pt = map_quest_spawn_point($nid, $row['x'], $row['y'], $row['z'], $zone_short, $kind, true);
					if ($pt) {
						map_quest_points_push($points, $seen, $pt);
					}
				}
				if ($fwd) {
					mysqli_free_result($fwd);
				}
			}
		}

		// Death→spawn with literal coords.
		if (!empty($tbquestdeathspawn) && function_exists('quest_death_spawn_table_ready')
			&& quest_death_spawn_table_ready($db)) {
			$dres = mysqli_query($db, "SELECT source_npc_id, spawned_npc_id, x, y, z FROM $tbquestdeathspawn
				WHERE zone_short='$escZone'
				AND x IS NOT NULL AND y IS NOT NULL
				AND (source_npc_id=$npc_id OR spawned_npc_id=$npc_id)
				LIMIT 256");
			while ($dres && ($dr = mysqli_fetch_assoc($dres))) {
				$spawned = (int)$dr['spawned_npc_id'];
				$kind = ($spawned === $npc_id) ? 'focus' : 'cosspawn';
				$pt = map_quest_spawn_point($spawned, $dr['x'], $dr['y'], $dr['z'], $zone_short, $kind, true);
				if ($pt) {
					map_quest_points_push($points, $seen, $pt);
				}
				// Also mark the corpse/source location when distinct and viewing the killer.
				$src = (int)$dr['source_npc_id'];
				if ($src > 0 && $src === $npc_id && $spawned !== $src) {
					// Coords are the spawn destination; source already focus via display map elsewhere.
				}
			}
			if ($dres) {
				mysqli_free_result($dres);
			}
		}

		// Encounter layout when this NPC is a non-wave member.
		if (function_exists('quest_npc_encounters')) {
			foreach (quest_npc_encounters($db, $npc_id, $zone_short) as $enc) {
				if (isset($enc['role']) && $enc['role'] === 'wave_type') {
					continue;
				}
				$data = fetch_encounter_map_data((int)$enc['id'], $zone_short);
				foreach ($data['spawnPoints'] as $pt) {
					if (!is_array($pt)) {
						continue;
					}
					// Prefer focus ring for the page NPC.
					if (isset($pt['npc_id']) && (int)$pt['npc_id'] === $npc_id) {
						$pt['kind'] = 'focus';
					}
					map_quest_points_push($points, $seen, $pt);
				}
			}
		}

		return $points;
	}
}
