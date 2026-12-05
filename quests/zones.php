<?php
include('../includes/constantes.php');
include('../includes/config.php');
include('../includes/functions.php');
include('../includes/mysql.php');
include('../includes/quest_helpers.php');
include('../includes/map_helpers.php');

if (empty($AllowQuestsNPC)) {
	$Title = "Quests";
	include('../includes/headers.php');
	print "<div class='container quests'><p>Quest browsing is disabled.</p></div></div>";
	include('../includes/footers.php');
	exit;
}

$aZone = isset($_REQUEST['aZone']) ? $_REQUEST['aZone'] : '';
$searchItemRaw = isset($_REQUEST['item_id']) ? trim($_REQUEST['item_id']) : '';
$searchItemId = 0;
$searchItemName = '';
if ($searchItemRaw !== '') {
	if (ctype_digit($searchItemRaw)) {
		$searchItemId = (int)$searchItemRaw;
	} else {
		$searchItemName = $searchItemRaw;
	}
}
$searchName = isset($_REQUEST['q']) ? trim($_REQUEST['q']) : '';
$hasItemSearch = ($searchItemId > 0 || $searchItemName !== '');

// Drop empty q=/item_id= from the URL (form submit always sends blank fields).
$hasEmptyQ = array_key_exists('q', $_GET) && trim((string)$_GET['q']) === '';
$hasEmptyItem = array_key_exists('item_id', $_GET) && trim((string)$_GET['item_id']) === '';
if (($hasEmptyQ || $hasEmptyItem) && $searchName === '' && !$hasItemSearch) {
	$clean = 'quests/zones.php';
	$qs = array();
	if ($aZone !== '') {
		$qs[] = 'aZone=' . rawurlencode($aZone);
	}
	if (count($qs) > 0) {
		$clean .= '?' . implode('&', $qs);
	}
	header('Location: ' . $root_url . $clean, true, 302);
	exit;
}

$Title = "Quests by zone";
include('../includes/headers.php');

print "<div class='container quests'>";

if (!quest_tables_ready($db)) {
	print "<p>Quest data has not been imported yet.</p></div></div>";
	include('../includes/footers.php');
	exit;
}

print "<form class='quest-search' method='get' action='{$root_url}quests/zones.php'>";
print "<label>Zone <select name='aZone'>";
print "<option value=\"\">All zones</option>";
$query = "SELECT DISTINCT qn.zone_short, $tbzones.long_name
	FROM $tbquestnpc qn
	JOIN $tbzones ON $tbzones.short_name = qn.zone_short
	WHERE 1=1 " . quest_visibility_filter('qn.npc_id') . "
	ORDER BY $tbzones.long_name ASC, qn.zone_short ASC";
$result = mysqli_query($db, $query) or message_die('quests/zones.php', 'MYSQL_QUERY', $query, mysqli_error($db));
while ($row = mysqli_fetch_array($result)) {
	$label = $row['long_name'] ? $row['long_name'] : $row['zone_short'];
	print "<option value=\"" . htmlspecialchars($row['zone_short']) . "\"";
	if ($row['zone_short'] == $aZone) {
		print " selected";
	}
	print ">" . htmlspecialchars($label) . "</option>";
}
print "</select></label>";
print "<label>NPC name <input type='text' name='q' value=\"" . htmlspecialchars($searchName) . "\" placeholder='e.g. Lanhern'></label>";
print "<label>Item <input type='text' name='item_id' value=\"" . htmlspecialchars($searchItemRaw) . "\" placeholder='name or ID'></label>";
print "<input type='submit' value='Search'>";
if ($aZone != '' || $searchName != '' || $hasItemSearch) {
	print "<a class='quest-search-reset' href='{$root_url}quests/zones.php'>Clear</a>";
}
print "</form>";

$where = "1=1";
if ($aZone != "") {
	$where .= " AND qn.zone_short='" . addslashes($aZone) . "'";
}
if ($searchName != "") {
	$where .= " AND qn.npc_name LIKE '%" . addslashes(str_replace(' ', '_', $searchName)) . "%'";
}
if ($searchItemId > 0) {
	$where .= " AND EXISTS (
		SELECT 1 FROM $tbquesttrade t
		JOIN $tbquesttradeitem ti ON ti.trade_id=t.id
		WHERE ti.item_id=$searchItemId AND t.npc_id=qn.npc_id AND t.zone_short=qn.zone_short)";
} elseif ($searchItemName !== '') {
	$itemLike = addslashes(str_replace('_', '%', str_replace(' ', '%', $searchItemName)));
	$where .= " AND EXISTS (
		SELECT 1 FROM $tbquesttrade t
		JOIN $tbquesttradeitem ti ON ti.trade_id=t.id
		JOIN $tbitems it ON it.id=ti.item_id
		WHERE it.Name LIKE '%$itemLike%' AND t.npc_id=qn.npc_id AND t.zone_short=qn.zone_short)";
}

$deathGroups = null;
$deathListNpcIds = array();
if ($aZone != '' && $searchName == '' && !$hasItemSearch) {
	$deathGroups = quest_fetch_zone_death_spawn_groups($db, $aZone);
	$deathListNpcIds = quest_zone_death_spawn_list_npc_ids($deathGroups);
}

$npcListClause = "
	AND (
		EXISTS (SELECT 1 FROM $tbquesttrade t WHERE t.quest_npc_id=qn.id)
		OR EXISTS (SELECT 1 FROM $tbquestsaybranch s WHERE s.quest_npc_id=qn.id)
		OR EXISTS (SELECT 1 FROM $tbquestfactionhit h WHERE h.quest_npc_id=qn.id)";
if (count($deathListNpcIds) > 0) {
	$npcListClause .= "
		OR qn.npc_id IN (" . implode(',', array_map('intval', $deathListNpcIds)) . ")";
}
$npcListClause .= "
	)";

$maxRows = 500;
$query = "SELECT qn.npc_id, qn.npc_name, qn.zone_short, $tbzones.long_name,
	(SELECT COUNT(*) FROM $tbquesttrade t WHERE t.quest_npc_id=qn.id) AS trade_count,
	(SELECT COUNT(*) FROM $tbquestsaybranch s WHERE s.quest_npc_id=qn.id) AS say_count
	FROM $tbquestnpc qn
	JOIN $tbzones ON $tbzones.short_name=qn.zone_short
	WHERE $where
	" . quest_visibility_filter('qn.npc_id') . "
	$npcListClause
	ORDER BY $tbzones.long_name ASC, qn.npc_name ASC
	LIMIT " . ($maxRows + 1);
$result = mysqli_query($db, $query) or message_die('quests/zones.php', 'MYSQL_QUERY', $query, mysqli_error($db));

$allRows = array();
while ($row = mysqli_fetch_assoc($result)) {
	$allRows[] = $row;
}
mysqli_free_result($result);
$truncated = count($allRows) > $maxRows;
if ($truncated) {
	$allRows = array_slice($allRows, 0, $maxRows);
}
$rows = count($allRows);

$encounterMemberNpcIds = array(); // npc_id => true when in a non-wave role for this zone view
$encounters = array();
if ($aZone != '' && $searchName == '' && !$hasItemSearch && quest_encounter_tables_ready($db)) {
	global $tbquestencounter, $tbquestencountermember, $tbquestscriptedge, $tbzones;
	$zoneEsc = addslashes($aZone);
	$zoneJoin = "JOIN $tbzones ON $tbzones.short_name = e.zone_short";
	$zoneGate = function_exists('gatefilter') ? gatefilter(array($tbzones)) : '';
	$eres = mysqli_query($db, "SELECT e.id, e.encounter_key, e.display_name, e.script_file
		FROM $tbquestencounter e
		$zoneJoin
		WHERE e.zone_short='$zoneEsc'
		$zoneGate
		ORDER BY e.display_name, e.encounter_key");
	$encountersById = array();
	$encounterIds = array();
	while ($eres && ($er = mysqli_fetch_assoc($eres))) {
		$eid = (int)$er['id'];
		$er['members'] = array();
		$er['timer_targets'] = array();
		$encountersById[$eid] = $er;
		$encounterIds[] = $eid;
	}
	if ($eres) {
		mysqli_free_result($eres);
	}
	if (count($encounterIds) > 0) {
		$idList = implode(',', array_map('intval', $encounterIds));
		$mres = mysqli_query($db, "SELECT m.encounter_id, m.npc_id, m.role, qn.npc_name,
			(SELECT COUNT(*) FROM $tbquesttrade t WHERE t.npc_id=m.npc_id AND t.zone_short='$zoneEsc') AS trade_count,
			(SELECT COUNT(*) FROM $tbquestsaybranch s WHERE s.npc_id=m.npc_id AND s.zone_short='$zoneEsc') AS say_count
			FROM $tbquestencountermember m
			LEFT JOIN $tbquestnpc qn ON qn.npc_id=m.npc_id AND qn.zone_short='$zoneEsc'
			WHERE m.encounter_id IN ($idList)
			ORDER BY FIELD(m.role,'town','escort','rooted','partner','boss','governor','member','wave_type'), m.npc_id");
		while ($mres && ($mr = mysqli_fetch_assoc($mres))) {
			$eid = (int)$mr['encounter_id'];
			if (!isset($encountersById[$eid])) {
				continue;
			}
			unset($mr['encounter_id']);
			$encountersById[$eid]['members'][] = $mr;
			if ($mr['role'] !== 'wave_type') {
				$encounterMemberNpcIds[(int)$mr['npc_id']] = true;
			}
		}
		if ($mres) {
			mysqli_free_result($mres);
		}
		// NPCs a timer handler spawns (true "waves"); other wave_type members are death-chain / boss spawns.
		$ttres = mysqli_query($db, "SELECT encounter_id, to_npc_id FROM $tbquestscriptedge
			WHERE encounter_id IN ($idList) AND trigger_kind='timer'
			AND edge_kind IN ('spawn2','unique_spawn') AND to_npc_id>0");
		while ($ttres && ($tt = mysqli_fetch_assoc($ttres))) {
			$eid = (int)$tt['encounter_id'];
			if (!isset($encountersById[$eid])) {
				continue;
			}
			$encountersById[$eid]['timer_targets'][(int)$tt['to_npc_id']] = true;
		}
		if ($ttres) {
			mysqli_free_result($ttres);
		}
	}
	foreach ($encounterIds as $eid) {
		$encounters[] = $encountersById[$eid];
	}
}

if ($aZone != "") {
	$zn = GetFieldByQuery("long_name", "SELECT long_name FROM $tbzones WHERE short_name='" . addslashes($aZone) . "'");
	print "<h3>" . htmlspecialchars($zn ? $zn : $aZone) . " ($rows NPCs)</h3>";
	if ($aZone === 'potimea') {
		print "<p class='quest-note'>Raid instance: click a dial in Plane of Time A to enter <a href=\"{$root_url}zone.php?name=potimeb#raid-guide\">Plane of Time B</a> "
			. "(<a href=\"{$root_url}quests/zones.php?aZone=potimeb\">quest encounters</a>).</p>";
	} elseif ($aZone === 'potimeb') {
		print "<p class='quest-note'><a href=\"{$root_url}zone.php?name=potimeb#raid-guide\">Full Plane of Time B raid guide</a> — entry dials from "
			. "<a href=\"{$root_url}zone.php?name=potimea\">potimea</a>, Phase 1–6 trials, gods, Quarm, HP events and stat ladders. "
			. "Phase/wave spawn maps are on the zone page. Phase encounter cards below use the same catalog for “How it runs.”</p>";
	}
} elseif ($rows > 0 || count($encounters) > 0 || ($deathGroups && (
		!empty($deathGroups['event_groups']) || !empty($deathGroups['ph_farms']) || !empty($deathGroups['skip_reason'])
	))) {
	print "<h3>Quest NPCs ($rows)</h3>";
}

$hasDeathSection = $deathGroups && (
	!empty($deathGroups['event_groups'])
	|| !empty($deathGroups['ph_farms'])
	|| !empty($deathGroups['skip_reason'])
);

if ($rows == 0 && count($encounters) === 0 && !$hasDeathSection) {
	print "<p>No quest NPCs found. Import Lua quests or broaden the search.</p>";
} else {
	if ($truncated) {
		print "<p>Showing the first $maxRows quest NPCs. Pick a zone or search by name or item to narrow the list.</p>";
	}

	if ($aZone != '' && $searchName == '' && !$hasItemSearch && $hasDeathSection) {
		quest_print_zone_death_spawns($db, $aZone, $deathGroups);
	}

	if (count($encounters) >= 3) {
		print "<p class='quest-note quest-encounter-jump'>Jump to: ";
		$jumps = array();
		foreach ($encounters as $jer) {
			$jumps[] = "<a href='#encounter-" . (int)$jer['id'] . "'>" . htmlspecialchars($jer['display_name']) . "</a>";
		}
		print implode(' &middot; ', $jumps) . "</p>";
	}

	// One name lookup for every wave_type member across all encounters on this page.
	$waveNames = array();
	$waveNameIds = array();
	foreach ($encounters as $jer) {
		foreach ($jer['members'] as $mr) {
			if ($mr['role'] === 'wave_type') {
				$waveNameIds[(int)$mr['npc_id']] = true;
			}
		}
	}
	if (count($waveNameIds) > 0) {
		$waveIdList = implode(',', array_map('intval', array_keys($waveNameIds)));
		$wnRes = mysqli_query($db, "SELECT id, name FROM npc_types WHERE id IN ($waveIdList)");
		while ($wnRes && ($wn = mysqli_fetch_assoc($wnRes))) {
			$waveNames[(int)$wn['id']] = trim(ReadableNpcName($wn['name']));
		}
		if ($wnRes) {
			mysqli_free_result($wnRes);
		}
	}

	foreach ($encounters as $er) {
		$eid = (int)$er['id'];
		print "<div class='quest-encounter-section' id='encounter-$eid'>";
		// Script path stays available as a tooltip for maintainers; players do not need it inline.
		print "<h4" . (!empty($er['script_file']) ? " title='" . htmlspecialchars($er['script_file'], ENT_QUOTES) . "'" : '') . ">"
			. htmlspecialchars($er['display_name']) . "</h4>";
		$nonWaveMembers = 0;
		$waveTypeMembers = 0;
		foreach ($er['members'] as $mrCheck) {
			if ($mrCheck['role'] === 'wave_type') {
				$waveTypeMembers++;
			} else {
				$nonWaveMembers++;
			}
		}
		if ($nonWaveMembers === 0 && $waveTypeMembers > 0 && $hasDeathSection
			&& empty($deathGroups['skip_reason'])) {
			print "<p class='quest-note'>Timed combat wave adds. Post-kill death→spawn events "
				. "(for example flagging warders) are listed under <a href=\"#death-spawns\">Death spawn events</a>.</p>";
		}
		$printedSteps = quest_print_encounter_walkthrough($db, $eid);
		$printedDeathLoc = quest_print_encounter_death_location_spawns($db, $eid);
		$encHasMap = false;
		if (!quest_zone_skip_auto_spawn_map($aZone) && map_txt_available($aZone)) {
			$encMap = fetch_encounter_map_data($eid, $aZone);
			$encHasMap = count($encMap['spawnPoints']) > 0
				|| count($encMap['pathPoints']) > 0
				|| count($encMap['roamBoxes']) > 0;
			if ($encHasMap) {
				print "<h5>Encounter map</h5>";
				print "<p class='quest-note'>Scripted spawn points plus MoveTo / pathgrid routes when known. Violet rings are wave spawn points (hover for how many NPCs a wave brings); NPCs whose script gives no coordinates are not drawn. Nearby NPCs (toggle) are other static DB spawns around these points.</p>";
				$enc_exclude = array();
				foreach ($encMap['spawnPoints'] as $ept) {
					if (!empty($ept['npc_id'])) {
						$enc_exclude[] = (int)$ept['npc_id'];
					}
				}
				$enc_base = $root_url . 'quests/zones.php?aZone=' . rawurlencode($aZone) . '#encounter-' . $eid;
				$enc_opts = map_with_nearby_options(
					$aZone,
					$encMap['spawnPoints'],
					array(
						'all_paths_url' => $enc_base,
						'npc_paths_url' => $enc_base,
						'all_paths_active' => false,
						'prefer_quest_focus' => true,
					),
					$enc_exclude
				);
				render_interactive_map(
					$aZone,
					$encMap['spawnPoints'],
					$encMap['pathPoints'],
					$encMap['roamBoxes'],
					'spawns',
					$enc_opts
				);
			}
		}
		// Roster: friendly role names, duplicates collapsed ("Caller Groo x3"), script controllers hidden.
		$rosterRows = array();
		$timedWave = array();
		$otherSpawned = array();
		foreach ($er['members'] as $mr) {
			$npcId = (int)$mr['npc_id'];
			if ($mr['role'] === 'wave_type') {
				$wRow = array(
					'npc_id' => $npcId,
					'role' => 'wave_type',
					'label' => isset($waveNames[$npcId]) && $waveNames[$npcId] !== ''
						? $waveNames[$npcId]
						: ('NPC ' . $npcId),
				);
				if (isset($er['timer_targets'][$npcId])) {
					$timedWave[] = $wRow;
				} else {
					$otherSpawned[] = $wRow;
				}
				continue;
			}
			// Skip controller rows whose DB name reads blank (e.g. "_"); a blank link helps nobody.
			if ($mr['npc_name'] && quest_npc_name_is_blank($mr['npc_name'])) {
				continue;
			}
			// Script controllers (governor role) only matter when they carry quest text/turn-ins.
			if ($mr['role'] === 'governor' && (int)$mr['trade_count'] === 0 && (int)$mr['say_count'] === 0) {
				continue;
			}
			$rosterRows[] = array(
				'npc_id' => $npcId,
				'role' => $mr['role'],
				'label' => $mr['npc_name'] ? quest_npc_display_name($mr['npc_name']) : ('NPC ' . $npcId),
				'has_page' => ($mr['npc_name'] !== null && $mr['npc_name'] !== ''),
				'trade_count' => (int)$mr['trade_count'],
				'say_count' => (int)$mr['say_count'],
			);
		}
		$rosterRows = quest_group_roster_rows($rosterRows);
		if (count($rosterRows) > 0) {
			print "<ul class='quest-npc-list quest-encounter-members'>";
			foreach ($rosterRows as $rr) {
				$npcId = (int)$rr['npc_id'];
				print "<li>";
				$idTitle = $rr['count'] > 1 ? (" title='NPC ids: " . htmlspecialchars(implode(', ', $rr['ids']), ENT_QUOTES) . "'") : '';
				if ($rr['has_page']) {
					print "<a$idTitle href='{$root_url}quests/index.php?npc_id=$npcId&zone=" . urlencode($aZone) . "'>" . htmlspecialchars($rr['label']) . "</a>";
				} else {
					print "<a$idTitle href='{$root_url}npc.php?id=$npcId'>" . htmlspecialchars($rr['label']) . "</a>";
				}
				if ($rr['count'] > 1) {
					print " <span class='quest-npc-meta'>&times;" . (int)$rr['count'] . "</span>";
				}
				print " <span class='quest-npc-meta'>" . htmlspecialchars(quest_role_label($rr['role']));
				$bits = array();
				if ((int)$rr['trade_count'] > 0) {
					$bits[] = (int)$rr['trade_count'] . ' turn-in' . ((int)$rr['trade_count'] == 1 ? '' : 's');
				}
				if ((int)$rr['say_count'] > 0) {
					$bits[] = (int)$rr['say_count'] . ' dialogue';
				}
				if ($bits) {
					print ' · ' . implode(' · ', $bits);
				}
				print "</span></li>";
			}
			print "</ul>";
		}
		foreach (array(
			array($timedWave, 'Timed wave NPCs', 'Spawned repeatedly by the encounter timer.'),
			array($otherSpawned, 'Other NPCs spawned during the fight', 'Bosses, named adds and death-spawn chain members.'),
		) as $grp) {
			if (count($grp[0]) === 0) {
				continue;
			}
			$gRows = quest_group_roster_rows($grp[0]);
			print "<details class='quest-wave-npcs'><summary>" . htmlspecialchars($grp[1]) . " (" . count($grp[0]) . ")</summary>"
				. "<p class='quest-note'>" . htmlspecialchars($grp[2]) . "</p><ul class='quest-npc-list'>";
			foreach ($gRows as $gr) {
				print "<li><a href='{$root_url}npc.php?id=" . (int)$gr['npc_id'] . "'>" . htmlspecialchars($gr['label']) . "</a>"
					. ($gr['count'] > 1 ? " <span class='quest-npc-meta'>&times;" . (int)$gr['count'] . "</span>" : '') . "</li>";
			}
			print "</ul></details>";
		}
		if (!$printedSteps && !$printedDeathLoc && !$encHasMap && count($rosterRows) === 0 && count($timedWave) + count($otherSpawned) > 0) {
			print "<p class='quest-note'>Script-only mechanic: no player steps or map positions were extracted for this encounter.</p>";
		}
		print "</div>";
	}

	$other = array();
	foreach ($allRows as $row) {
		if ($aZone != '' && isset($encounterMemberNpcIds[(int)$row['npc_id']])) {
			continue;
		}
		$other[] = $row;
	}
	if (count($encounters) > 0 && count($other) > 0) {
		print "<h4>Other quest NPCs</h4>";
	}
	if (count($other) > 0 || count($encounters) === 0) {
		$list = count($encounters) > 0 ? $other : $allRows;
		print "<ul class='quest-npc-list'>";
		foreach ($list as $row) {
			$meta = array();
			$trades = (int)$row['trade_count'];
			$says = (int)$row['say_count'];
			if ($trades > 0) {
				$meta[] = $trades . ($trades == 1 ? ' turn-in' : ' turn-ins');
			}
			if ($says > 0) {
				$meta[] = $says . ($says == 1 ? ' dialogue line' : ' dialogue lines');
			}
			print "<li><a href='{$root_url}quests/index.php?npc_id=" . (int)$row['npc_id'] . "&zone=" . urlencode($row['zone_short']) . "'>" .
				htmlspecialchars(quest_npc_display_name($row['npc_name'])) . "</a>";
			if ($meta) {
				print "<span class='quest-npc-meta'>" . implode(' · ', $meta) . "</span>";
			}
			if ($aZone == '') {
				print "<span class='quest-npc-zone'>" . htmlspecialchars($row['long_name'] ? $row['long_name'] : $row['zone_short']) . "</span>";
			}
			print "</li>";
		}
		print "</ul>";
	}
}

print "</div></div>"; // container, #main
include('../includes/footers.php');
?>
