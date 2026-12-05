<?php
include('../includes/constantes.php');
include('../includes/config.php');
include('../includes/functions.php');
include('../includes/mysql.php');
include('../includes/quest_helpers.php');
include('../includes/map_helpers.php');

if (empty($AllowQuestsNPC)) {
	print "<script>document.location=\"../index.php\";</script>";
	exit;
}

$npc_id = isset($_REQUEST['npc_id']) ? (int)$_REQUEST['npc_id'] : 0;
$zone = isset($_REQUEST['zone']) ? preg_replace('/[^a-zA-Z0-9_]/', '', (string)$_REQUEST['zone']) : '';
// Legacy name-based links: ?npc=Behroe_Dlexon&zone=qeynos
$npcName = isset($_REQUEST['npc']) ? (string)$_REQUEST['npc'] : '';
$npcNameSafe = preg_replace('/[^a-zA-Z0-9_#~!\- ]/', '', $npcName);

if ($npc_id <= 0 && $npcNameSafe != '' && $zone != '') {
	if (quest_tables_ready($db)) {
		$q = "SELECT npc_id FROM $tbquestnpc WHERE zone_short='" . addslashes($zone) . "'
			AND (npc_name='" . addslashes($npcNameSafe) . "' OR npc_name='" . addslashes(str_replace(' ', '_', $npcNameSafe)) . "')
			LIMIT 1";
		$npc_id = (int)GetFieldByQuery('npc_id', $q);
	}
}

if ($npc_id <= 0 && $npcNameSafe != '' && $zone != '') {
	// Name bookmark with no imported row: try static .inc fallback (no Perl).
	$inc = quest_safe_inc_path($zone, str_replace(' ', '_', $npcNameSafe));
	if ($inc) {
		$Title = "Quest(s) for :: " . htmlspecialchars(str_replace('_', ' ', $npcNameSafe));
		include('../includes/headers.php');
		print "<div class='container quests quest-detail'>";
		print "<p class='quest-note'>Showing archived quest text (imported Lua data unavailable for this NPC).</p>";
		include $inc;
		print "</div></div>";
		include('../includes/footers.php');
		exit;
	}
}

if ($npc_id <= 0 || in_array($npc_id, array_map('intval', $hide_npc_id))) {
	header('Location: zones.php');
	exit;
}

if (!quest_tables_ready($db)) {
	$Title = "Quest";
	include('../includes/headers.php');
	print "<div class='container quests'><p>Quest data has not been imported yet.</p></div></div>";
	include('../includes/footers.php');
	exit;
}

$questNpcQuery = "SELECT $tbquestnpc.*, $tbzones.long_name
	FROM $tbquestnpc
	JOIN $tbzones ON $tbzones.short_name = $tbquestnpc.zone_short
	WHERE $tbquestnpc.npc_id=$npc_id " . quest_visibility_filter("$tbquestnpc.npc_id");
$qn = null;
if ($zone != '') {
	$qn = GetRowByQuery($questNpcQuery . " AND $tbquestnpc.zone_short='" . addslashes($zone) . "' ORDER BY $tbquestnpc.id LIMIT 1");
}
if (!$qn) {
	$matches = array();
	$res = mysqli_query($db, $questNpcQuery . " ORDER BY $tbquestnpc.zone_short, $tbquestnpc.id");
	while ($res && ($row = mysqli_fetch_assoc($res))) {
		$matches[] = $row;
	}
	if ($res) {
		mysqli_free_result($res);
	}
	if (count($matches) === 1) {
		$qn = $matches[0];
	} elseif (count($matches) > 1) {
		$Title = "Quest: choose zone";
		include('../includes/headers.php');
		print "<div class='container quests'><p>This NPC has quest data in multiple zones. Choose one:</p><ul>";
		foreach ($matches as $row) {
			$label = $row['long_name'] ? $row['long_name'] : $row['zone_short'];
			print "<li><a href='" . quest_npc_detail_url($npc_id, $row['zone_short']) . "'>" . htmlspecialchars($label) . "</a></li>";
		}
		print "</ul></div></div>";
		include('../includes/footers.php');
		exit;
	}
}
if (!$qn) {
	// No imported row: optional static .inc, else NPC page.
	$npcDbName = GetFieldByQuery('name', "SELECT name FROM $tbnpctypes WHERE id=$npc_id");
	if ($zone != '' && $npcDbName) {
		$inc = quest_safe_inc_path($zone, $npcDbName);
		if ($inc) {
			$Title = "Quest: " . htmlspecialchars(quest_npc_display_name($npcDbName));
			include('../includes/headers.php');
			print "<div class='container quests quest-detail'>";
			print "<p class='quest-note'>Showing archived quest text (imported Lua data unavailable for this NPC).</p>";
			include $inc;
			print "</div></div>";
			include('../includes/footers.php');
			exit;
		}
	}
	header('Location: ' . $root_url . 'npc.php?id=' . $npc_id);
	exit;
}
$zone = $qn['zone_short'];
$questNpcId = (int)$qn['id'];
$dispName = quest_npc_display_name($qn['npc_name']);
$myzone = $qn['long_name'];

$Title = "Quest: " . htmlspecialchars($dispName);
include('../includes/headers.php');

print "<div class='container quests quest-detail'>";
print "<p class='quest-breadcrumb'>";
print "<a href='{$root_url}quests/zones.php?aZone=" . urlencode($zone) . "'>" . htmlspecialchars($myzone ? $myzone : $zone) . " quests</a>";
print " · <a href='{$root_url}npc.php?id=$npc_id'>" . htmlspecialchars($dispName) . "</a>";
print "</p>";
print "<p class='quest-note'>Summarized automatically from the server's quest scripts; details may be incomplete.";
if (!empty($qn['script_paths'])) {
	print " Source: " . htmlspecialchars(str_replace(',', ', ', $qn['script_paths']));
}
print "</p>";

quest_print_npc_encounter_section($db, $npc_id, $zone);

if (map_txt_available($zone)) {
	$mapInfo = fetch_npc_display_map_spawns($npc_id, $zone);
	$all_paths = (isset($_GET['paths']) && $_GET['paths'] === 'all');
	$pathing = fetch_npc_map_pathing($npc_id, $zone, $all_paths);
	$questSpawnPoints = array();
	if (!quest_zone_skip_auto_spawn_map($zone)) {
		$questSpawnPoints = fetch_npc_quest_spawn_map_points($npc_id, $zone);
		// Merge escort/encounter pathing from non-wave memberships.
		$encPathBags = array($pathing);
		foreach (quest_npc_encounters($db, $npc_id, $zone) as $encRow) {
			if (isset($encRow['role']) && $encRow['role'] === 'wave_type') {
				continue;
			}
			$encData = fetch_encounter_map_data((int)$encRow['id'], $zone);
			if (count($encData['pathPoints']) > 0 || count($encData['roamBoxes']) > 0) {
				$encPathBags[] = $encData;
			}
		}
		if (count($encPathBags) > 1) {
			$mergedPaths = map_merge_pathing_bags($encPathBags);
			$pathing['pathPoints'] = $mergedPaths['pathPoints'];
			$pathing['roamBoxes'] = $mergedPaths['roamBoxes'];
		}
	}
	$mapPoints = $mapInfo['points'];
	if (count($questSpawnPoints) > 0) {
		$mapPoints = $questSpawnPoints;
		// Ensure focus NPC still has a ring when only siblings/encounter adds were plotted.
		$hasFocus = false;
		foreach ($mapPoints as $mpt) {
			if (!empty($mpt['npc_id']) && (int)$mpt['npc_id'] === (int)$npc_id) {
				$hasFocus = true;
				break;
			}
		}
		if (!$hasFocus && count($mapInfo['points']) > 0) {
			foreach (map_enrich_focus_points($mapInfo['points'], $npc_id, $zone, true) as $fp) {
				$mapPoints[] = $fp;
			}
		}
	} else {
		$mapPoints = map_enrich_focus_points($mapPoints, $npc_id, $zone, true);
	}
	$npcIdsOnMap = array();
	foreach ($mapPoints as $mpt) {
		if (!empty($mpt['npc_id'])) {
			$npcIdsOnMap[(int)$mpt['npc_id']] = true;
		}
	}
	$isEventMap = count($npcIdsOnMap) > 1;
	$hasMap = count($mapPoints) > 0
		|| count($pathing['pathPoints']) > 0
		|| count($pathing['roamBoxes']) > 0;
	if ($hasMap) {
		if ($isEventMap) {
			print "<h3>Quest event spawn map</h3>";
			print "<p class='quest-note'>Spawn points from the shared quest event; click an orange sibling ring to open that NPC. Lines show scripted move_to destinations when present. Nearby NPCs (toggle) are other static DB spawns around these points.</p>";
		} elseif ($mapInfo['source'] === 'quest') {
			print "<h3>Quest spawn location</h3>";
			print "<p class='quest-note'>No static spawn point in this zone; location taken from quest script spawn calls.</p>";
		} elseif (count($mapInfo['points']) > 0 || count($questSpawnPoints) > 0) {
			print "<h3>Spawn Map</h3>";
		} else {
			print "<h3>Quest pathing</h3>";
			print "<p class='quest-note'>Scripted move_to destinations (no spawn point recorded for this NPC).</p>";
		}
		$quest_base = $root_url . 'quests/index.php?npc_id=' . (int)$npc_id . '&zone=' . rawurlencode($zone);
		$exclude_ids = array($npc_id);
		foreach ($mapPoints as $mpt) {
			if (!empty($mpt['npc_id'])) {
				$exclude_ids[] = (int)$mpt['npc_id'];
			}
		}
		$map_opts = map_with_nearby_options(
			$zone,
			$mapPoints,
			array(
				'all_paths_url' => $quest_base . '&paths=all',
				'npc_paths_url' => $quest_base,
				'all_paths_active' => $all_paths,
				'focus_npc_id' => (int)$npc_id,
				'prefer_quest_focus' => true,
			),
			$exclude_ids
		);
		render_interactive_map(
			$zone,
			$mapPoints,
			$pathing['pathPoints'],
			$pathing['roamBoxes'],
			'spawns',
			$map_opts
		);
	}
}

// Primary / required factions
$pf = (int)$qn['primary_faction_id'];
if ($pf > 0) {
	$fname = GetFieldByQuery('name', "SELECT name FROM $tbfactionlist WHERE id=$pf");
	print "<p><strong>NPC primary faction:</strong> <a href='{$root_url}faction.php?id=$pf'>" . htmlspecialchars($fname ? $fname : "#$pf") . "</a></p>";
}

$reqRes = mysqli_query($db, "SELECT r.*, f.name AS faction_name
	FROM $tbquestfactionreq r
	LEFT JOIN $tbfactionlist f ON f.id=r.faction_id
	WHERE r.quest_npc_id=$questNpcId
	ORDER BY r.min_raw DESC");
if ($reqRes && mysqli_num_rows($reqRes) > 0) {
	print "<h3>Faction requirements (heuristic)</h3><ul>";
	while ($r = mysqli_fetch_assoc($reqRes)) {
		$fn = $r['faction_name'] ? $r['faction_name'] : ('Faction #' . $r['faction_id']);
		$fid = (int)$r['faction_id'];
		$label = $r['standing_label'] ? $r['standing_label'] : ('raw >= ' . (int)$r['min_raw']);
		print "<li>";
		if ($fid > 0) {
			print "<a href='{$root_url}faction.php?id=$fid'>" . htmlspecialchars($fn) . "</a>";
		} else {
			print htmlspecialchars($fn);
		}
		print ": " . htmlspecialchars($label) . " (raw &gt;= " . (int)$r['min_raw'] . ")</li>";
	}
	print "</ul>";
	mysqli_free_result($reqRes);
}

// Turn-ins (faction hits are per turn-in via trade_id)
$tradeRes = mysqli_query($db, "SELECT * FROM $tbquesttrade WHERE quest_npc_id=$questNpcId ORDER BY line_no");
if ($tradeRes && mysqli_num_rows($tradeRes) > 0) {
	print "<h3>Turn-ins</h3>";
	while ($t = mysqli_fetch_assoc($tradeRes)) {
		$tid = (int)$t['id'];
		print "<div class='quest-trade'>";
		$give = array_merge(quest_trade_item_links($db, $tid, 'give'), quest_trade_give_currency_parts($t));
		print "<p><strong>Give:</strong> " . ($give ? implode(', ', $give) : '(none resolved)') . "</p>";
		$rewards = array_merge(quest_trade_item_links($db, $tid, 'reward'), quest_trade_reward_extras($t));
		print "<p><strong>Reward:</strong> " . ($rewards ? implode(', ', $rewards) : '(none extracted)') . "</p>";
		$spawnBits = quest_trade_spawn_link_parts($db, $npc_id, $zone);
		if (count($spawnBits) > 0) {
			print "<p><strong>Spawns:</strong> " . implode(', ', $spawnBits) . "</p>";
		}
		$tradeHits = mysqli_query($db, "SELECT h.faction_id, h.delta, f.name AS faction_name
			FROM $tbquestfactionhit h
			LEFT JOIN $tbfactionlist f ON f.id=h.faction_id
			WHERE h.trade_id=$tid
			ORDER BY h.delta DESC, f.name");
		if ($tradeHits && mysqli_num_rows($tradeHits) > 0) {
			print "<p><strong>Faction:</strong></p><ul>";
			while ($h = mysqli_fetch_assoc($tradeHits)) {
				$fn = $h['faction_name'] ? $h['faction_name'] : ('#' . $h['faction_id']);
				$cls = ((int)$h['delta'] >= 0) ? 'good' : 'bad';
				print "<li class='$cls'><a href='{$root_url}faction.php?id=" . (int)$h['faction_id'] . "'>" . htmlspecialchars($fn) . "</a> (" . (int)$h['delta'] . ")</li>";
			}
			print "</ul>";
			mysqli_free_result($tradeHits);
		}
		print "<p class='quest-source'>" . htmlspecialchars($t['script_file']) . ", line " . (int)$t['line_no'] . "</p>";
		print "</div>";
	}
	mysqli_free_result($tradeRes);
}

// Scripted faction hits not tied to a recognized turn-in
$otherHits = mysqli_query($db, "SELECT h.faction_id, h.delta, f.name AS faction_name
	FROM $tbquestfactionhit h
	LEFT JOIN $tbfactionlist f ON f.id=h.faction_id
	WHERE h.quest_npc_id=$questNpcId AND h.trade_id=0
	ORDER BY h.delta DESC, f.name");
if ($otherHits && mysqli_num_rows($otherHits) > 0) {
	print "<h3>Other scripted faction hits</h3><ul>";
	while ($h = mysqli_fetch_assoc($otherHits)) {
		$fn = $h['faction_name'] ? $h['faction_name'] : ('#' . $h['faction_id']);
		$cls = ((int)$h['delta'] >= 0) ? 'good' : 'bad';
		print "<li class='$cls'><a href='{$root_url}faction.php?id=" . (int)$h['faction_id'] . "'>" . htmlspecialchars($fn) . "</a> (" . (int)$h['delta'] . ")</li>";
	}
	print "</ul>";
	mysqli_free_result($otherHits);
}

// Kill faction (npc_faction_entries) — separate from quest turn-in rewards
$npcFactionId = (int)GetFieldByQuery('npc_faction_id', "SELECT npc_faction_id FROM $tbnpctypes WHERE id=$npc_id");
if ($npcFactionId > 0) {
	$killLower = mysqli_query($db, "SELECT $tbfactionlist.name, $tbfactionlist.id, $tbnpcfactionentries.value
		FROM $tbfactionlist, $tbnpcfactionentries
		WHERE $tbnpcfactionentries.npc_faction_id=$npcFactionId
		AND $tbnpcfactionentries.faction_id=$tbfactionlist.id
		AND $tbnpcfactionentries.value<0
		GROUP BY $tbfactionlist.id");
	if ($killLower && mysqli_num_rows($killLower) > 0) {
		print "<h3>Killing this NPC lowers factions with</h3><ul>";
		while ($row = mysqli_fetch_assoc($killLower)) {
			if (!empty($ShowNPCFactionHits)) {
				print "<li class='bad'><a href='{$root_url}faction.php?id=" . (int)$row['id'] . "'>" . htmlspecialchars($row['name']) . "</a> (" . (int)$row['value'] . ")</li>";
			} else {
				print "<li class='bad'><a href='{$root_url}faction.php?id=" . (int)$row['id'] . "'>" . htmlspecialchars($row['name']) . "</a></li>";
			}
		}
		print "</ul>";
		mysqli_free_result($killLower);
	}
	$killRaise = mysqli_query($db, "SELECT $tbfactionlist.name, $tbfactionlist.id, $tbnpcfactionentries.value
		FROM $tbfactionlist, $tbnpcfactionentries
		WHERE $tbnpcfactionentries.npc_faction_id=$npcFactionId
		AND $tbnpcfactionentries.faction_id=$tbfactionlist.id
		AND $tbnpcfactionentries.value>0
		GROUP BY $tbfactionlist.id");
	if ($killRaise && mysqli_num_rows($killRaise) > 0) {
		print "<h3>Killing this NPC raises factions with</h3><ul>";
		while ($row = mysqli_fetch_assoc($killRaise)) {
			if (!empty($ShowNPCFactionHits)) {
				print "<li class='good'><a href='{$root_url}faction.php?id=" . (int)$row['id'] . "'>" . htmlspecialchars($row['name']) . "</a> (" . (int)$row['value'] . ")</li>";
			} else {
				print "<li class='good'><a href='{$root_url}faction.php?id=" . (int)$row['id'] . "'>" . htmlspecialchars($row['name']) . "</a></li>";
			}
		}
		print "</ul>";
		mysqli_free_result($killRaise);
	}
}

quest_print_npc_event_spawns($db, $npc_id, $zone);
quest_print_npc_death_spawns($db, $npc_id, $zone);

// Say branches
$sayRes = mysqli_query($db, "SELECT * FROM $tbquestsaybranch WHERE quest_npc_id=$questNpcId ORDER BY line_no LIMIT 200");
if ($sayRes && mysqli_num_rows($sayRes) > 0) {
	print "<h3>Dialogue keywords</h3><ul>";
	while ($s = mysqli_fetch_assoc($sayRes)) {
		$text = htmlspecialchars($s['response_text']);
		// Link "spawns NPC 12345" phrases from spawn/depop-only branches
		$text = preg_replace_callback(
			'/\bspawns NPC (\d+)\b/',
			function ($m) use ($root_url) {
				$id = (int)$m[1];
				$name = GetFieldByQuery('name', "SELECT name FROM npc_types WHERE id=$id");
				$label = $name ? ReadableNpcName($name) : ("NPC $id");
				return 'spawns <a href="' . $root_url . 'npc.php?id=' . $id . '">' . htmlspecialchars($label) . '</a>';
			},
			$text
		);
		// Link "teleports to zone N" from MovePC annotations
		$text = preg_replace_callback(
			'/\bteleports to zone (\d+)\b/',
			function ($m) use ($root_url) {
				$zid = (int)$m[1];
				$short = GetFieldByQuery('short_name', "SELECT short_name FROM zone WHERE zoneidnumber=$zid LIMIT 1");
				$long = GetFieldByQuery('long_name', "SELECT long_name FROM zone WHERE zoneidnumber=$zid LIMIT 1");
				$label = $long ? $long : ($short ? $short : ("zone $zid"));
				if ($short) {
					return 'teleports to <a href="' . $root_url . 'zone.php?name=' . rawurlencode($short) . '">' . htmlspecialchars($label) . '</a>';
				}
				return 'teleports to ' . htmlspecialchars($label);
			},
			$text
		);
		print "<li><strong>" . htmlspecialchars($s['keyword']) . "</strong>: " . $text . "</li>";
	}
	print "</ul>";
	mysqli_free_result($sayRes);
}

print "</div></div>"; // container, #main
include('../includes/footers.php');
?>
