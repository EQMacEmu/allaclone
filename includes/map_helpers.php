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

if (!function_exists('render_interactive_map')) {
	/**
	 * Emit map controls + Konva container + boot config.
	 *
	 * @param string $short_name zone short name
	 * @param array  $spawn_points list of ['x'=>,'y'=>,'z'=>optional,'label'=>optional] in spawn2 /loc axes
	 * @param array  $path_points  optional map of path id => list of {x,y}
	 * @param array  $roam_boxes   optional list of min_x,max_x,min_y,max_y (spawn2/loc axes)
	 * @param string $fit          initial view: 'spawns' (frame spawn points) or 'zone' (whole map)
	 * @param array  $options      optional: all_paths_url, all_paths_active, npc_paths_url
	 */
	function render_interactive_map($short_name, $spawn_points = array(), $path_points = array(), $roam_boxes = array(), $fit = 'spawns', $options = array())
	{
		global $map_txt_url, $root_url;
		static $map_render_seq = 0;
		static $map_scripts_emitted = false;

		$short_name = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$short_name);
		if (!map_txt_available($short_name)) {
			return;
		}

		$layers = map_txt_layers($short_name);

		$safe_points = array();
		foreach ($spawn_points as $pt) {
			if (!isset($pt['x']) || !isset($pt['y'])) {
				continue;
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
			$safe_points[] = $entry;
		}

		$safe_roam = array();
		foreach ($roam_boxes as $box) {
			if (!is_array($box)) {
				continue;
			}
			if (!isset($box['min_x'], $box['max_x'], $box['min_y'], $box['max_y'])) {
				continue;
			}
			$safe_roam[] = array(
				'min_x' => (float)$box['min_x'],
				'max_x' => (float)$box['max_x'],
				'min_y' => (float)$box['min_y'],
				'max_y' => (float)$box['max_y'],
			);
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

		$config = array(
			'containerId' => $container_id,
			'controlsId' => $controls_id,
			'mapBaseUrl' => $map_txt_url,
			'layerFiles' => $layers,
			'spawnPoints' => $safe_points,
			'pathPoints' => $path_points ? $path_points : new stdClass(),
			'roamBoxes' => $safe_roam,
			'fit' => ($fit === 'zone') ? 'zone' : 'spawns',
			'zFadeStep' => $z_fade_step,
			'showPaths' => $has_paths,
		);

		echo "<div class='interactive-map-wrap'>\n";
		echo "<div id='" . htmlspecialchars($controls_id, ENT_QUOTES) . "' class='map-controls'>\n";
		echo "<label>Line weight <input type='range' min='1' max='6' value='2' data-map-control='line-weight'></label>\n";
		if (count($safe_points) > 0) {
			echo "<label><input type='checkbox' data-map-control='animate'> Animate spawns</label>\n";
		}
		if ($has_paths) {
			echo "<label><input type='checkbox' data-map-control='paths' checked> Paths</label>\n";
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
		echo "<label data-map-control-wrap='z-fade' class='map-z-fade' title='Off-level opacity: 0 / 5 / 10 / 15 / 20 / 50 / off'>";
		echo "Z fade <input type='range' min='0' max='6' step='1' value='" . (int)$z_fade_step . "' data-map-control='z-fade'>";
		echo " <span data-map-control='z-fade-value'>off</span></label>\n";
		echo "<label data-map-control-wrap='z-floor' class='map-z-floor' hidden>Floor ";
		echo "<button type='button' data-map-control='z-prev' title='Previous floor'>&lt;</button> ";
		echo "<select data-map-control='z-focus'></select> ";
		echo "<button type='button' data-map-control='z-next' title='Next floor'>&gt;</button>";
		echo "</label>\n";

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
		echo "<button type='button' data-map-control='reset'>Reset view</button>\n";

		echo "</div>\n";
		echo "<div id='" . htmlspecialchars($container_id, ENT_QUOTES) . "' class='konva-container' role='img' aria-label='Zone map' tabindex='0'></div>\n";
		$hint = 'Drag to pan. Click the map, then scroll to zoom (or hold Ctrl and scroll). The readout shows /loc coordinates (Y, X).';
		$hint .= ' Use Floor to step through Brewall map levels; click a spawn ring to focus that height.';
		$hint .= ' Z fade steps off-level opacity: 0 / 5 / 10 / 15 / 20 / 50 / off.';
		if ($has_paths) {
			$hint .= ' Paths draws NPC grid routes and roam boxes; All zone paths loads every pathgrid in the zone.';
		}
		echo "<p class='map-hint'>" . htmlspecialchars($hint) . "</p>\n";
		echo "</div>\n";

		$js_base = htmlspecialchars($root_url . 'js/', ENT_QUOTES);
		echo "<script>window.AllacloneMapConfigs = window.AllacloneMapConfigs || [];";
		echo "window.AllacloneMapConfigs.push(" . json_encode($config) . ");";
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
		));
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
		$spawnentryfilter = function_exists('gatefilter') ? gatefilter(array($tbspawnentry, $tbspawn2, $tbspawngroup)) : '';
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

if (!function_exists('fetch_npc_map_pathing')) {
	/**
	 * Paths + roam for an NPC map; optionally expand paths to all zone grids.
	 * @return array{pathPoints: array, roamBoxes: array, allPaths: bool}
	 */
	function fetch_npc_map_pathing($npc_id, $zone_short, $all_zone_paths = false)
	{
		$roam = fetch_npc_map_roam_boxes($npc_id, $zone_short);
		if ($all_zone_paths) {
			return array(
				'pathPoints' => fetch_zone_map_paths($zone_short),
				'roamBoxes' => $roam,
				'allPaths' => true,
			);
		}
		return array(
			'pathPoints' => fetch_npc_map_paths($npc_id, $zone_short),
			'roamBoxes' => $roam,
			'allPaths' => false,
		);
	}
}
