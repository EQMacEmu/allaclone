<?php
/**
 * Shared helpers for DB-backed quest display (tool tables from import_lua_quests.php).
 */

function quest_tables_ready($db) {
	global $tbquestnpc, $tbquesttrade, $tbquesttradeitem;
	static $ready = null;
	if ($ready !== null) {
		return $ready;
	}
	$needed = array($tbquestnpc, $tbquesttrade, $tbquesttradeitem);
	$ready = true;
	foreach ($needed as $table) {
		if (empty($table)) {
			$ready = false;
			break;
		}
		$res = @mysqli_query($db, "SHOW TABLES LIKE '" . addslashes($table) . "'");
		$ok = ($res && mysqli_num_rows($res) > 0);
		if ($res) {
			mysqli_free_result($res);
		}
		if (!$ok) {
			$ready = false;
			break;
		}
	}
	return $ready;
}

/**
 * Resolve a pre-generated quest .inc path under $quests_datas.
 * Returns absolute path or null. Never executes Perl; include-only fallback.
 */
function quest_safe_inc_path($zoneShort, $npcName) {
	global $quests_datas;
	$zoneShort = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zoneShort);
	$npcName = preg_replace('/[^a-zA-Z0-9_#~!-]/', '', (string)$npcName);
	if ($zoneShort === '' || $npcName === '' || empty($quests_datas)) {
		return null;
	}
	$root = realpath($quests_datas);
	if ($root === false || !is_dir($root)) {
		return null;
	}
	$candidate = $root . DIRECTORY_SEPARATOR . $zoneShort . DIRECTORY_SEPARATOR . $npcName . '.inc';
	$real = realpath($candidate);
	if ($real === false || !is_file($real)) {
		// Try urlencoded legacy names without resolving traversal.
		$candidate2 = $root . DIRECTORY_SEPARATOR . $zoneShort . DIRECTORY_SEPARATOR . str_replace(' ', '_', $npcName) . '.inc';
		$real = realpath($candidate2);
	}
	if ($real === false || !is_file($real)) {
		return null;
	}
	$rootNorm = strtolower(str_replace('\\', '/', $root));
	$realNorm = strtolower(str_replace('\\', '/', $real));
	if (strpos($realNorm, $rootNorm . '/') !== 0 && $realNorm !== $rootNorm) {
		return null;
	}
	return $real;
}

/**
 * SQL fragment that hides config-blocked NPCs and quests in zones beyond the selected expansion.
 * The query must join the zone table under its own name ($tbzones, no alias).
 */
function quest_visibility_filter($npcIdColumn) {
	global $hide_npc_id, $tbzones;
	$sql = '';
	if (!empty($hide_npc_id)) {
		$ids = array_map('intval', $hide_npc_id);
		$sql .= " AND $npcIdColumn NOT IN (" . implode(',', $ids) . ")";
	}
	if (function_exists('gatefilter')) {
		$sql .= gatefilter(array($tbzones));
	}
	return $sql;
}

function quest_npc_display_name($dbName) {
	// DB names often end in "_", which becomes a trailing space; trim so names compare and dedupe cleanly.
	return trim(function_exists('ReadableNpcName') ? ReadableNpcName($dbName) : str_replace('_', ' ', $dbName));
}

/**
 * True when an NPC's DB name renders as nothing (e.g. "_", "#", "~").
 * Such rows are hidden controller/invisible NPCs; a blank link is never useful.
 */
function quest_npc_name_is_blank($dbName) {
	return trim(quest_npc_display_name((string)$dbName)) === '';
}

function quest_format_money($copper, $silver, $gold, $platinum) {
	$parts = array();
	if ($platinum > 0) $parts[] = $platinum . 'p';
	if ($gold > 0) $parts[] = $gold . 'g';
	if ($silver > 0) $parts[] = $silver . 's';
	if ($copper > 0) $parts[] = $copper . 'c';
	return implode(' ', $parts);
}

function quest_npc_detail_url($npcId, $zoneShort) {
	global $root_url;
	$npcId = (int)$npcId;
	$zoneShort = urlencode($zoneShort);
	return $root_url . "quests/index.php?npc_id=$npcId&zone=$zoneShort";
}

/** Link to the quest page when quest browsing is on, else the NPC page. */
function quest_npc_link($npcId, $zoneShort, $label) {
	global $AllowQuestsNPC, $root_url;
	$npcId = (int)$npcId;
	$url = !empty($AllowQuestsNPC) ? quest_npc_detail_url($npcId, $zoneShort) : $root_url . "npc.php?id=$npcId";
	return "<a href='$url'>" . htmlspecialchars($label) . "</a>";
}

/**
 * Item links for a trade role (give|reward), one entry per distinct item with its count ("4x Ogre Swill").
 * $highlightItemId is shown in bold (the item whose page is being viewed).
 */
function quest_trade_item_links($db, $tradeId, $role, $highlightItemId = 0) {
	global $tbquesttradeitem, $tbitems, $root_url, $hide_item_id;

	$tradeId = (int)$tradeId;
	$highlightItemId = (int)$highlightItemId;
	$role = ($role === 'reward') ? 'reward' : 'give';
	$q = "SELECT ti.item_id, it.Name, COUNT(*) AS qty, MIN(ti.ord) AS first_ord
		FROM $tbquesttradeitem ti
		LEFT JOIN $tbitems it ON it.id = ti.item_id
		WHERE ti.trade_id=$tradeId AND ti.role='$role'";
	if (!empty($hide_item_id)) {
		$q .= " AND ti.item_id NOT IN (" . implode(',', array_map('intval', $hide_item_id)) . ")";
	}
	$q .= " GROUP BY ti.item_id, it.Name ORDER BY first_ord";
	$res = mysqli_query($db, $q);
	$parts = array();
	while ($res && ($row = mysqli_fetch_assoc($res))) {
		$iid = (int)$row['item_id'];
		$iname = $row['Name'] ? $row['Name'] : "Item #$iid";
		$link = "<a href='{$root_url}item.php?id=$iid'>" . htmlspecialchars($iname) . "</a>";
		if ($iid === $highlightItemId) {
			$link = "<strong>$link</strong>";
		}
		$qty = (int)$row['qty'];
		$parts[] = ($qty > 1 ? $qty . 'x ' : '') . $link;
	}
	if ($res) {
		mysqli_free_result($res);
	}
	return $parts;
}

/** Give-side currency from a quest_trade row (if columns exist). */
function quest_trade_give_currency_parts($tradeRow) {
	$parts = array();
	$money = quest_format_money(
		isset($tradeRow['give_copper']) ? (int)$tradeRow['give_copper'] : 0,
		isset($tradeRow['give_silver']) ? (int)$tradeRow['give_silver'] : 0,
		isset($tradeRow['give_gold']) ? (int)$tradeRow['give_gold'] : 0,
		isset($tradeRow['give_platinum']) ? (int)$tradeRow['give_platinum'] : 0
	);
	if ($money) {
		$parts[] = $money;
	}
	return $parts;
}

/** Money / exp / faction extras from a quest_trade row. */
function quest_trade_reward_extras($tradeRow) {
	$parts = array();
	$money = quest_format_money(
		(int)$tradeRow['copper'],
		(int)$tradeRow['silver'],
		(int)$tradeRow['gold'],
		(int)$tradeRow['platinum']
	);
	if ($money) {
		$parts[] = $money;
	}
	if ((int)$tradeRow['reward_exp'] > 0) {
		$parts[] = (int)$tradeRow['reward_exp'] . ' exp';
	}
	if ((int)$tradeRow['reward_faction_flag']) {
		$parts[] = 'faction hits';
	}
	if (!empty($tradeRow['effect_notes'])) {
		global $root_url;
		$note = htmlspecialchars($tradeRow['effect_notes']);
		$note = preg_replace_callback(
			'/\bteleports to zone (\d+)\b/',
			function ($m) use ($root_url) {
				$zid = (int)$m[1];
				$short = GetFieldByQuery('short_name', "SELECT short_name FROM zone WHERE zoneidnumber=$zid LIMIT 1");
				$long = GetFieldByQuery('long_name', "SELECT long_name FROM zone WHERE zoneidnumber=$zid LIMIT 1");
				$label = $long ? $long : ($short ? $short : ("zone $zid"));
				if ($short && !empty($root_url)) {
					return 'teleports to <a href="' . $root_url . 'zone.php?name=' . rawurlencode($short) . '">' . htmlspecialchars($label) . '</a>';
				}
				return 'teleports to ' . htmlspecialchars($label);
			},
			$note
		);
		$note = preg_replace_callback(
			'/\bspawns npcs? ((?:\d+(?:,\s*)?)+)/',
			function ($m) use ($root_url) {
				$ids = preg_split('/,\s*/', $m[1]);
				$links = array();
				foreach ($ids as $idStr) {
					$nid = (int)$idStr;
					if ($nid <= 0) {
						continue;
					}
					$links[] = quest_npc_link_html($nid, $root_url);
				}
				if (count($links) === 0) {
					return $m[0];
				}
				return 'spawns ' . implode(', ', $links);
			},
			$note
		);
		$parts[] = $note;
	}
	return $parts;
}

/**
 * Distinct NPC ids spawned by a trading NPC (quest_spawn event_kind=trade).
 * @return int[]
 */
function quest_trade_spawn_npc_ids($db, $sourceNpcId, $zoneShort = '') {
	global $tbquestspawn;

	$sourceNpcId = (int)$sourceNpcId;
	if ($sourceNpcId <= 0 || empty($tbquestspawn)) {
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
	$zq = ($zoneShort !== '') ? " AND zone_short='" . addslashes($zoneShort) . "'" : '';
	$q = mysqli_query($db, "SELECT DISTINCT npc_id FROM $tbquestspawn
		WHERE source_npc_id=$sourceNpcId AND event_kind='trade' $zq
		ORDER BY npc_id LIMIT 64");
	$ids = array();
	while ($q && ($row = mysqli_fetch_assoc($q))) {
		$ids[] = (int)$row['npc_id'];
	}
	if ($q) {
		mysqli_free_result($q);
	}
	return $ids;
}

/** HTML bits for trade co-spawns (“spawns N”). */
function quest_trade_spawn_link_parts($db, $sourceNpcId, $zoneShort = '') {
	global $root_url;
	$parts = array();
	foreach (quest_trade_spawn_npc_ids($db, $sourceNpcId, $zoneShort) as $nid) {
		$parts[] = quest_npc_link_html($nid, $root_url);
	}
	return $parts;
}

/** Item-page section: NPCs that reward ($role 'reward') or accept ($role 'give') this item, with each trade. */
function quest_print_item_trades($db, $itemId, $role) {
	global $tbquestitems, $tbquesttrade, $tbquesttradeitem, $tbzones, $root_url, $AllowQuestsNPC;

	$itemId = (int)$itemId;
	$flag = ($role === 'reward') ? 'rewarded' : 'handed';
	$q = "SELECT DISTINCT qi.npc_id, qi.npc, qi.zone, $tbzones.long_name
		FROM $tbquestitems qi
		JOIN $tbzones ON $tbzones.short_name = qi.zone
		WHERE qi.item_id=$itemId AND qi.$flag > 0
		" . quest_visibility_filter('qi.npc_id') . "
		ORDER BY qi.zone, qi.npc";
	$res = mysqli_query($db, $q);
	if (!$res || mysqli_num_rows($res) === 0) {
		if ($res) mysqli_free_result($res);
		return;
	}

	echo "<div class='item-quest-sources'>";
	echo ($role === 'reward') ? "<h3>Quest reward from:</h3><ul>" : "<h3>Handed in for quests:</h3><ul>";
	while ($row = mysqli_fetch_assoc($res)) {
		$npcId = (int)$row['npc_id'];
		$zoneLabel = $row['long_name'] ? $row['long_name'] : $row['zone'];
		echo "<li>" . quest_npc_link($npcId, $row['zone'], quest_npc_display_name($row['npc']));
		if (!empty($AllowQuestsNPC)) {
			echo " (<a href='{$root_url}npc.php?id=$npcId'>NPC</a>)";
		}
		echo " — <a href='{$root_url}zone.php?name=" . urlencode($row['zone']) . "'>" . htmlspecialchars($zoneLabel) . "</a>";

		$zoneEsc = addslashes($row['zone']);
		$tq = "SELECT t.id, t.reward_exp, t.copper, t.silver, t.gold, t.platinum, t.reward_faction_flag,
				t.give_copper, t.give_silver, t.give_gold, t.give_platinum, t.effect_notes
			FROM $tbquesttrade t
			JOIN $tbquesttradeitem ti ON ti.trade_id = t.id AND ti.role='$role' AND ti.item_id=$itemId
			WHERE t.npc_id=$npcId AND t.zone_short='$zoneEsc'
			GROUP BY t.id, t.reward_exp, t.copper, t.silver, t.gold, t.platinum, t.reward_faction_flag, t.line_no,
				t.give_copper, t.give_silver, t.give_gold, t.give_platinum, t.effect_notes
			ORDER BY t.line_no, t.id";
		$tr = mysqli_query($db, $tq);
		if ($tr && mysqli_num_rows($tr) > 0) {
			echo "<ul class='item-quest-trades'>";
			while ($trade = mysqli_fetch_assoc($tr)) {
				$tid = (int)$trade['id'];
				$give = array_merge(quest_trade_item_links($db, $tid, 'give', $itemId), quest_trade_give_currency_parts($trade));
				$rewards = array_merge(quest_trade_item_links($db, $tid, 'reward', $itemId), quest_trade_reward_extras($trade));
				$spawnBits = quest_trade_spawn_link_parts($db, $npcId, $row['zone']);
				echo "<li><strong>Give:</strong> " . ($give ? implode(', ', $give) : '(none resolved)');
				echo " · <strong>Reward:</strong> ";
				if ($rewards) {
					echo implode(', ', $rewards);
				} elseif (!empty($AllowQuestsNPC)) {
					echo "not extracted — <a href='" . quest_npc_detail_url($npcId, $row['zone']) . "'>see quest details</a>";
				} else {
					echo "not extracted";
				}
				if (count($spawnBits) > 0) {
					echo " · <strong>Spawns:</strong> " . implode(', ', $spawnBits);
				}
				echo "</li>";
			}
			echo "</ul>";
		}
		if ($tr) {
			mysqli_free_result($tr);
		}
		echo "</li>";
	}
	echo "</ul></div>";
	mysqli_free_result($res);
}

/**
 * Encounters affiliated with an item via trade NPCs or encounter-member droppers.
 * Returns list of {id, zone_short, encounter_key, display_name}.
 */
function quest_item_encounters($db, $itemId) {
	global $tbquestitems, $tbquesttrade, $tbquesttradeitem, $tbquestencounter, $tbquestencountermember;
	global $tblootdropentries, $tbloottableentries, $tbnpctypes, $hide_npc_id, $tbzones;

	$out = array();
	$itemId = (int)$itemId;
	if ($itemId <= 0 || !quest_encounter_tables_ready($db)) {
		return $out;
	}
	$npcIds = array();
	if (quest_tables_ready($db) && !empty($tbquestitems)) {
		$qi = mysqli_query($db, "SELECT DISTINCT npc_id FROM $tbquestitems WHERE item_id=$itemId AND npc_id>0");
		while ($qi && ($row = mysqli_fetch_assoc($qi))) {
			$npcIds[(int)$row['npc_id']] = true;
		}
		if ($qi) {
			mysqli_free_result($qi);
		}
		if (!empty($tbquesttrade) && !empty($tbquesttradeitem)) {
			$tq = mysqli_query($db, "SELECT DISTINCT t.npc_id FROM $tbquesttrade t
				JOIN $tbquesttradeitem ti ON ti.trade_id=t.id AND ti.item_id=$itemId
				WHERE t.npc_id>0");
			while ($tq && ($row = mysqli_fetch_assoc($tq))) {
				$npcIds[(int)$row['npc_id']] = true;
			}
			if ($tq) {
				mysqli_free_result($tq);
			}
		}
	}
	// Encounter-member NPCs that drop this item.
	if (!empty($tblootdropentries) && !empty($tbloottableentries) && !empty($tbnpctypes)) {
		$lq = mysqli_query($db, "SELECT DISTINCT n.id AS npc_id
			FROM $tblootdropentries lde
			JOIN $tbloottableentries lte ON lte.lootdrop_id=lde.lootdrop_id
			JOIN $tbnpctypes n ON n.loottable_id=lte.loottable_id
			JOIN $tbquestencountermember m ON m.npc_id=n.id
			WHERE lde.item_id=$itemId");
		while ($lq && ($row = mysqli_fetch_assoc($lq))) {
			$npcIds[(int)$row['npc_id']] = true;
		}
		if ($lq) {
			mysqli_free_result($lq);
		}
	}
	if (!empty($hide_npc_id)) {
		foreach ($hide_npc_id as $hid) {
			unset($npcIds[(int)$hid]);
		}
	}
	if (count($npcIds) === 0) {
		return $out;
	}
	$idList = implode(',', array_map('intval', array_keys($npcIds)));
	$zoneGate = function_exists('gatefilter') ? gatefilter(array($tbzones)) : '';
	$res = mysqli_query($db, "SELECT DISTINCT e.id, e.zone_short, e.encounter_key, e.display_name
		FROM $tbquestencountermember m
		JOIN $tbquestencounter e ON e.id=m.encounter_id
		JOIN $tbzones ON $tbzones.short_name = e.zone_short
		WHERE m.npc_id IN ($idList)
		$zoneGate
		ORDER BY e.display_name, e.encounter_key");
	$seen = array();
	while ($res && ($row = mysqli_fetch_assoc($res))) {
		$eid = (int)$row['id'];
		if (isset($seen[$eid])) {
			continue;
		}
		$seen[$eid] = true;
		$out[] = $row;
	}
	if ($res) {
		mysqli_free_result($res);
	}
	return $out;
}

function quest_print_item_encounters($db, $itemId) {
	global $root_url;
	$encs = quest_item_encounters($db, $itemId);
	if (count($encs) === 0) {
		return;
	}
	echo "<div class='item-quest-sources'><p><strong>Raid / encounter:</strong> ";
	$bits = array();
	foreach ($encs as $enc) {
		$bits[] = '<a href="' . htmlspecialchars($root_url) . 'quests/zones.php?aZone=' . rawurlencode($enc['zone_short']) . '#encounter-' . (int)$enc['id'] . '">'
			. htmlspecialchars($enc['display_name']) . '</a>';
	}
	echo implode(', ', $bits) . "</p></div>";
}

function quest_print_item_sources($db, $itemId) {
	global $AllowQuestsNPC, $ItemQuestSource;

	if (empty($ItemQuestSource) && empty($AllowQuestsNPC)) {
		return;
	}
	if (!quest_tables_ready($db)) {
		return;
	}
	quest_print_item_encounters($db, $itemId);
	quest_print_item_trades($db, $itemId, 'reward');
	quest_print_item_trades($db, $itemId, 'give');
}

function quest_print_npc_section($db, $npcId) {
	global $AllowQuestsNPC, $tbquestnpc, $tbzones;

	if (empty($AllowQuestsNPC)) {
		return;
	}
	if (!quest_tables_ready($db)) {
		return;
	}
	$npcId = (int)$npcId;
	$q = "SELECT $tbquestnpc.zone_short, $tbzones.long_name
		FROM $tbquestnpc
		JOIN $tbzones ON $tbzones.short_name = $tbquestnpc.zone_short
		WHERE $tbquestnpc.npc_id=$npcId
		" . quest_visibility_filter("$tbquestnpc.npc_id") . "
		ORDER BY $tbquestnpc.zone_short";
	$res = mysqli_query($db, $q);
	if (!$res || mysqli_num_rows($res) === 0) {
		if ($res) mysqli_free_result($res);
		return;
	}

	print "<div class='list-wrapper'><p><strong>Quests:</strong></p><ul>";
	while ($qn = mysqli_fetch_assoc($res)) {
		$zone = htmlspecialchars($qn['long_name'] ? $qn['long_name'] : $qn['zone_short']);
		print "<li><a href='" . quest_npc_detail_url($npcId, $qn['zone_short']) . "'>Quest details ($zone)</a></li>";
	}
	mysqli_free_result($res);
	print "</ul></div>";
}

/** True when quest_death_spawn exists (created by schema/import). */
function quest_death_spawn_table_ready($db) {
	global $tbquestdeathspawn;
	static $ready = null;
	if ($ready !== null) {
		return $ready;
	}
	if (empty($tbquestdeathspawn)) {
		$ready = false;
		return $ready;
	}
	$res = @mysqli_query($db, "SHOW TABLES LIKE '" . addslashes($tbquestdeathspawn) . "'");
	$ready = ($res && mysqli_num_rows($res) > 0);
	if ($res) {
		mysqli_free_result($res);
	}
	return $ready;
}

/**
 * Comma list of linked NPCs for walkthrough steps. Several DB ids can share one display name
 * (e.g. two spawn variants), so same-name entries collapse to "Name ×N".
 */
function quest_npc_link_list_html($npcIds, $rootUrl = null) {
	$groups = array(); // lower(label) => array('html' => first link, 'n' => count)
	foreach ($npcIds as $nid) {
		$html = quest_npc_link_html((int)$nid, $rootUrl);
		$key = strtolower(strip_tags($html));
		if (!isset($groups[$key])) {
			$groups[$key] = array('html' => $html, 'n' => 0);
		}
		$groups[$key]['n']++;
	}
	$out = array();
	foreach ($groups as $g) {
		$out[] = $g['html'] . ($g['n'] > 1 ? ' &times;' . $g['n'] : '');
	}
	return implode(', ', $out);
}

/** Linked NPC label for death-spawn lists. */
function quest_npc_link_html($npcId, $rootUrl = null, $withId = false) {
	global $root_url;
	if ($rootUrl === null) {
		$rootUrl = isset($root_url) ? $root_url : '';
	}
	$npcId = (int)$npcId;
	$name = GetFieldByQuery('name', "SELECT name FROM npc_types WHERE id=$npcId");
	$label = $name ? trim(ReadableNpcName($name)) : ("NPC $npcId");
	if ($withId) {
		$label .= ' (' . $npcId . ')';
	}
	return '<a href="' . htmlspecialchars($rootUrl) . 'npc.php?id=' . $npcId . '">' . htmlspecialchars($label) . '</a>';
}

/**
 * NPC-page / quest-detail death→spawn lists:
 * "Appears when" (reverse) and "On death spawns" (forward).
 */
/** True when quest_encounter / quest_script_edge tables exist. */
function quest_encounter_tables_ready($db) {
	global $tbquestencounter, $tbquestscriptedge;
	static $ready = null;
	if ($ready !== null) {
		return $ready;
	}
	$ready = false;
	if (empty($tbquestencounter) || empty($tbquestscriptedge)) {
		return $ready;
	}
	foreach (array($tbquestencounter, $tbquestscriptedge) as $table) {
		$res = @mysqli_query($db, "SHOW TABLES LIKE '" . addslashes($table) . "'");
		$ok = ($res && mysqli_num_rows($res) > 0);
		if ($res) {
			mysqli_free_result($res);
		}
		if (!$ok) {
			return $ready;
		}
	}
	$ready = true;
	return $ready;
}

/**
 * Encounters that include this NPC (any role).
 * Returns list of {id, zone_short, encounter_key, display_name, role}.
 */
function quest_npc_encounters($db, $npcId, $zoneShort = '') {
	global $tbquestencounter, $tbquestencountermember, $tbzones;
	$out = array();
	if (!quest_encounter_tables_ready($db)) {
		return $out;
	}
	$npcId = (int)$npcId;
	$zoneClause = '';
	if ($zoneShort !== '') {
		$zoneClause = " AND e.zone_short='" . addslashes($zoneShort) . "'";
	}
	$zoneGate = function_exists('gatefilter') ? gatefilter(array($tbzones)) : '';
	$q = "SELECT e.id, e.zone_short, e.encounter_key, e.display_name, m.role
		FROM $tbquestencountermember m
		JOIN $tbquestencounter e ON e.id = m.encounter_id
		JOIN $tbzones ON $tbzones.short_name = e.zone_short
		WHERE m.npc_id=$npcId
		$zoneClause
		$zoneGate
		ORDER BY e.display_name, e.encounter_key";
	$res = mysqli_query($db, $q);
	while ($res && ($row = mysqli_fetch_assoc($res))) {
		$out[] = $row;
	}
	if ($res) {
		mysqli_free_result($res);
	}
	return $out;
}

/**
 * Item link HTML for a single item id (quest walkthroughs / breadcrumbs).
 */
function quest_item_link_html($db, $itemId, $rootUrl = null) {
	global $tbitems, $root_url;
	if ($rootUrl === null) {
		$rootUrl = $root_url;
	}
	$itemId = (int)$itemId;
	if ($itemId <= 0) {
		return '';
	}
	$name = GetFieldByQuery('Name', "SELECT Name FROM $tbitems WHERE id=$itemId");
	$label = $name ? $name : ("Item #$itemId");
	return '<a href="' . htmlspecialchars($rootUrl) . 'item.php?id=' . $itemId . '">' . htmlspecialchars($label) . '</a>';
}

/**
 * Load quest_trade rows + give/reward item ids for a set of npc ids in a zone.
 * Returns list of {id, npc_id, give_ids[], reward_ids[], reward_exp, ...currency}.
 */
function quest_encounter_member_trades($db, $zoneShort, $npcIds) {
	global $tbquesttrade, $tbquesttradeitem;
	$out = array();
	$npcIds = array_values(array_unique(array_filter(array_map('intval', $npcIds))));
	if (count($npcIds) === 0) {
		return $out;
	}
	$idList = implode(',', $npcIds);
	$zone = addslashes($zoneShort);
	$res = mysqli_query($db, "SELECT * FROM $tbquesttrade
		WHERE zone_short='$zone' AND npc_id IN ($idList)
		ORDER BY npc_id, line_no, id");
	while ($res && ($row = mysqli_fetch_assoc($res))) {
		$tid = (int)$row['id'];
		$row['give_ids'] = array();
		$row['reward_ids'] = array();
		$ti = mysqli_query($db, "SELECT role, item_id FROM $tbquesttradeitem
			WHERE trade_id=$tid ORDER BY role, ord, id");
		while ($ti && ($ir = mysqli_fetch_assoc($ti))) {
			$iid = (int)$ir['item_id'];
			if ($iid <= 0) {
				continue;
			}
			if ($ir['role'] === 'reward') {
				$row['reward_ids'][] = $iid;
			} else {
				$row['give_ids'][] = $iid;
			}
		}
		if ($ti) {
			mysqli_free_result($ti);
		}
		if (count($row['give_ids']) === 0 && count($row['reward_ids']) === 0) {
			continue;
		}
		$out[] = $row;
	}
	if ($res) {
		mysqli_free_result($res);
	}
	return $out;
}

/**
 * Format "Hand A to NPC" / "Hand A to NPC for B" HTML fragments.
 */
function quest_walkthrough_handin_html($db, $npcId, $giveIds, $rewardIds = array(), $rootUrl = null) {
	global $root_url;
	if ($rootUrl === null) {
		$rootUrl = $root_url;
	}
	$gives = array();
	foreach ($giveIds as $iid) {
		$gives[] = quest_item_link_html($db, $iid, $rootUrl);
	}
	$npc = quest_npc_link_html((int)$npcId, $rootUrl);
	$html = 'Hand ' . implode(' + ', $gives) . ' to ' . $npc;
	$rewards = array();
	foreach ($rewardIds as $iid) {
		$rewards[] = quest_item_link_html($db, $iid, $rootUrl);
	}
	if (count($rewards) > 0) {
		$html .= ' for ' . implode(' + ', $rewards);
	}
	return $html;
}

/**
 * Order town/start trades so reward→next-give chains come first (Necin chest→map, Vadrel medal→plans).
 */
function quest_order_trade_chain($trades) {
	if (count($trades) <= 1) {
		return $trades;
	}
	$ordered = array();
	$used = array();
	// Seeds: trades whose give is not produced by another trade in the set
	$produced = array();
	foreach ($trades as $t) {
		foreach ($t['reward_ids'] as $rid) {
			$produced[$rid] = true;
		}
	}
	$queue = array();
	foreach ($trades as $t) {
		$isSeed = true;
		foreach ($t['give_ids'] as $gid) {
			if (isset($produced[$gid])) {
				$isSeed = false;
				break;
			}
		}
		if ($isSeed) {
			$queue[] = $t;
		}
	}
	if (count($queue) === 0) {
		$queue = $trades;
	}
	while (count($queue) > 0) {
		$t = array_shift($queue);
		$tid = (int)$t['id'];
		if (isset($used[$tid])) {
			continue;
		}
		$used[$tid] = true;
		$ordered[] = $t;
		foreach ($t['reward_ids'] as $rid) {
			foreach ($trades as $b) {
				$bid = (int)$b['id'];
				if (isset($used[$bid])) {
					continue;
				}
				if (in_array($rid, $b['give_ids'], true)) {
					$queue[] = $b;
				}
			}
		}
	}
	foreach ($trades as $t) {
		$tid = (int)$t['id'];
		if (!isset($used[$tid])) {
			$ordered[] = $t;
		}
	}
	return $ordered;
}

/**
 * Split encounter-member trades into start vs win buckets for "How it runs".
 *
 * A rewarded trade is still a start when any reward item is the give of another
 * member trade that itself has no item rewards (arming handoff, e.g. Ring10
 * ring→Orders feeds Orders→Zrelik). Town trades are always start.
 *
 * $townSet / $rootedSet are array_flip'd npc_id maps (isset($set[$npcId])).
 * Returns array('start' => trades[], 'win' => trades[]).
 */
function quest_encounter_classify_trade_buckets($trades, $townSet, $rootedSet) {
	$handoffGives = array();
	foreach ($trades as $t) {
		if (count($t['reward_ids']) > 0) {
			continue;
		}
		foreach ($t['give_ids'] as $gid) {
			$handoffGives[(int)$gid] = true;
		}
	}

	$startTrades = array();
	$winTrades = array();
	foreach ($trades as $t) {
		$npcId = (int)$t['npc_id'];
		$hasReward = count($t['reward_ids']) > 0;
		$isTown = isset($townSet[$npcId]);
		$isRooted = isset($rootedSet[$npcId]);
		$feedsHandoff = false;
		if ($hasReward) {
			foreach ($t['reward_ids'] as $rid) {
				if (isset($handoffGives[(int)$rid])) {
					$feedsHandoff = true;
					break;
				}
			}
		}

		if ($isTown) {
			$startTrades[] = $t;
		} elseif ($feedsHandoff) {
			$startTrades[] = $t;
		} elseif ($isRooted && $hasReward) {
			$winTrades[] = $t;
		} elseif ($isRooted && !$hasReward) {
			// GrimlingWar Cullin0: town starter labeled rooted
			$startTrades[] = $t;
		} elseif (!$isRooted && !$isTown) {
			// partner / member / escort trades — treat as start if no rewards, else win-ish
			if ($hasReward) {
				$winTrades[] = $t;
			} else {
				$startTrades[] = $t;
			}
		}
	}

	return array('start' => $startTrades, 'win' => $winTrades);
}

/**
 * Build epic-guide style walkthrough steps for a fort-raid-like encounter.
 * Returns list of HTML step strings, or empty array when no player start is found
 * (mechanic-only scripts like miners stay roster-only).
 */
/** Player-facing label for an encounter member role. */
function quest_role_label($role) {
	static $labels = array(
		'town' => 'Quest giver',
		'escort' => 'Escort',
		'rooted' => 'Holds position',
		'partner' => 'Partner',
		'boss' => 'Boss',
		'governor' => 'Script controller',
		'member' => 'Encounter NPC',
		'wave_type' => 'Wave NPC',
	);
	return isset($labels[$role]) ? $labels[$role] : ucfirst((string)$role);
}

/**
 * Collapse roster rows that would read as duplicates (same display name + role) into one
 * row with a count. Input rows need npc_id, role, label. Returns list of rows with
 * 'count' and 'ids' added; order of first appearance is kept.
 */
function quest_group_roster_rows($rows) {
	$out = array();
	$index = array();
	foreach ($rows as $r) {
		$key = strtolower($r['label']) . '|' . $r['role'];
		if (!isset($index[$key])) {
			$index[$key] = count($out);
			$r['count'] = 1;
			$r['ids'] = array((int)$r['npc_id']);
			$out[] = $r;
		} else {
			$i = $index[$key];
			$out[$i]['count']++;
			$out[$i]['ids'][] = (int)$r['npc_id'];
			foreach (array('trade_count', 'say_count') as $k) {
				if (isset($r[$k])) {
					$out[$i][$k] = (isset($out[$i][$k]) ? (int)$out[$i][$k] : 0) + (int)$r[$k];
				}
			}
		}
	}
	return $out;
}

/** True when quest_encounter_wave exists (older installs may not have re-imported yet). */
function quest_encounter_waves_ready($db) {
	global $tbquestencounterwave;
	static $ready = null;
	if ($ready !== null) {
		return $ready;
	}
	$ready = false;
	if (empty($tbquestencounterwave)) {
		return $ready;
	}
	$res = @mysqli_query($db, "SHOW TABLES LIKE '" . addslashes($tbquestencounterwave) . "'");
	$ready = ($res && mysqli_num_rows($res) > 0);
	if ($res) {
		mysqli_free_result($res);
	}
	return $ready;
}

/** Format milliseconds as m:ss (or h:mm:ss past an hour). */
function quest_format_duration_ms($ms) {
	$s = (int)round(((int)$ms) / 1000);
	if ($s >= 3600) {
		return sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60);
	}
	return sprintf('%d:%02d', intdiv($s, 60), $s % 60);
}

/** "1:41-1:50" for a range, "1:40" for a fixed value (en dash for ranges). */
function quest_format_duration_range($minMs, $maxMs) {
	if ($minMs === null || $maxMs === null) {
		return '';
	}
	$a = quest_format_duration_ms($minMs);
	$b = quest_format_duration_ms($maxMs);
	return ($a === $b) ? $a : ($a . '&ndash;' . $b);
}

/** Wave rows for one encounter, ordered. */
function quest_fetch_encounter_waves($db, $encounterId) {
	global $tbquestencounterwave;
	$out = array();
	$encounterId = (int)$encounterId;
	if ($encounterId <= 0 || !quest_encounter_waves_ready($db)) {
		return $out;
	}
	$res = mysqli_query($db, "SELECT * FROM $tbquestencounterwave WHERE encounter_id=$encounterId ORDER BY ord, id");
	while ($res && ($r = mysqli_fetch_assoc($res))) {
		foreach (array('min_ms', 'max_ms', 'count_min', 'count_max', 'pool_points') as $k) {
			$r[$k] = ($r[$k] === null) ? null : (int)$r[$k];
		}
		$out[] = $r;
	}
	if ($res) {
		mysqli_free_result($res);
	}
	return $out;
}

/** "N NPCs per wave" / "2-5 NPCs per wave, from 9 spawn points". Empty when unknown. */
function quest_wave_size_text($row) {
	if ($row === null || $row['count_min'] === null || $row['count_max'] === null) {
		return '';
	}
	$n = ($row['count_min'] === $row['count_max'])
		? (string)$row['count_min']
		: ($row['count_min'] . '&ndash;' . $row['count_max']);
	$plural = ($row['count_max'] === 1) ? 'NPC' : 'NPCs';
	$t = "<strong>$n $plural</strong> per wave";
	if (!empty($row['pool_points']) && $row['pool_points'] > 1) {
		$t .= ', at random spawn points (' . (int)$row['pool_points'] . ' possible)';
	}
	return $t;
}

/**
 * Facts for the "Waves" block as a list of HTML strings. Only known values are shown;
 * unresolved timers/counts are left out rather than guessed.
 * @param array $rows rows from quest_fetch_encounter_waves()
 * @param string $endsWhen optional HTML for the end condition
 */
function quest_wave_fact_list($rows, $endsWhen = '') {
	$facts = array();
	if (count($rows) === 0) {
		return $facts;
	}
	$sizeRow = null;
	$timed = array();
	foreach ($rows as $r) {
		if ($r['kind'] === 'size') {
			if ($sizeRow === null) {
				$sizeRow = $r;
			}
		} else {
			$timed[] = $r;
		}
	}

	$manual = false;
	foreach ($timed as $r) {
		if ($r['source'] === 'manual') {
			$manual = true;
		}
	}

	if ($manual) {
		// Hand-written overlay rows are already phrased for readers; keep their order.
		foreach ($timed as $r) {
			if ($r['note'] !== '') {
				$facts[] = htmlspecialchars($r['note']);
			}
		}
	} else {
		// Pick the repeating wave timer (prefer one named *wave*).
		$repeatNames = array();
		foreach ($timed as $r) {
			if (($r['kind'] === 'interval' || $r['kind'] === 'chain') && $r['min_ms'] !== null) {
				$repeatNames[$r['timer_name']] = isset($repeatNames[$r['timer_name']]) ? $repeatNames[$r['timer_name']] + 1 : 1;
			}
		}
		$waveTimer = '';
		foreach (array_keys($repeatNames) as $n) {
			if (preg_match('/wave/i', $n)) {
				$waveTimer = $n;
				break;
			}
		}
		if ($waveTimer === '' && count($repeatNames) > 0) {
			arsort($repeatNames);
			$keys = array_keys($repeatNames);
			$waveTimer = $keys[0];
		}

		if ($waveTimer !== '') {
			$armers = array();
			$ranges = array();
			foreach ($timed as $r) {
				if ($r['timer_name'] === $waveTimer && ($r['kind'] === 'interval' || $r['kind'] === 'chain') && $r['min_ms'] !== null) {
					$ranges[quest_format_duration_range($r['min_ms'], $r['max_ms'])] = true;
					if ($r['kind'] === 'chain' && $r['after_timer'] !== '') {
						$armers[$r['after_timer']] = true;
					}
				}
			}
			$firstText = '';
			foreach ($timed as $r) {
				if ($r['kind'] === 'delay' && $r['min_ms'] !== null
					&& ($r['timer_name'] === $waveTimer || isset($armers[$r['timer_name']]))) {
					$firstText = quest_format_duration_range($r['min_ms'], $r['max_ms']);
					break;
				}
			}
			if ($firstText !== '') {
				$facts[] = 'First wave about <strong>' . $firstText . '</strong> after the event starts';
			}
			$rangeList = array_keys($ranges);
			if (count($rangeList) === 1) {
				$facts[] = 'Then a new wave about every <strong>' . $rangeList[0] . '</strong>';
			} elseif (count($rangeList) > 1) {
				$facts[] = 'Time between waves changes as the event goes on: <strong>' . implode('</strong>, <strong>', array_slice($rangeList, 0, 6)) . '</strong>';
			}
		} elseif ($sizeRow !== null) {
			// One-shot timed spawn: delay matching the size row's timer.
			foreach ($timed as $r) {
				if ($r['kind'] === 'delay' && $r['min_ms'] !== null && $r['timer_name'] === $sizeRow['timer_name']) {
					$facts[] = 'Spawns about <strong>' . quest_format_duration_range($r['min_ms'], $r['max_ms']) . '</strong> after the timer starts';
					break;
				}
			}
		}
	}

	$sizeText = quest_wave_size_text($sizeRow);
	if ($sizeText !== '') {
		$facts[] = $sizeText;
	}
	if ($sizeRow !== null && $sizeRow['note'] !== '') {
		$facts[] = htmlspecialchars($sizeRow['note']);
	}
	if (count($facts) > 0 && $endsWhen !== '') {
		$facts[] = $endsWhen;
	}
	return $facts;
}

/** Compact one-liner for NPC pages: "2-5 NPCs every 1:41-1:50". Empty when nothing is known. */
function quest_wave_compact_summary($db, $encounterId) {
	$rows = quest_fetch_encounter_waves($db, $encounterId);
	if (count($rows) === 0) {
		return '';
	}
	$size = null;
	$gap = '';
	foreach ($rows as $r) {
		if ($r['kind'] === 'size' && $size === null) {
			$size = $r;
		} elseif (($r['kind'] === 'interval' || $r['kind'] === 'chain') && $gap === '' && $r['min_ms'] !== null && $r['source'] !== 'manual') {
			$gap = quest_format_duration_range($r['min_ms'], $r['max_ms']);
		}
	}
	$parts = array();
	if ($size !== null && $size['count_min'] !== null) {
		$parts[] = ($size['count_min'] === $size['count_max'] ? $size['count_min'] : ($size['count_min'] . '&ndash;' . $size['count_max'])) . ' NPCs per wave';
	}
	if ($gap !== '') {
		$parts[] = 'every ' . $gap;
	}
	return implode(', ', $parts);
}

function quest_wave_facts_html($rows, $endsWhen = '') {
	$facts = quest_wave_fact_list($rows, $endsWhen);
	if (count($facts) === 0) {
		return '';
	}
	return '<ul class="quest-wave-facts"><li>' . implode('</li><li>', $facts) . '</li></ul>';
}

function quest_synthesize_encounter_walkthrough($db, $encounterId) {
	global $tbquestencounter, $tbquestencountermember, $tbquestscriptedge, $root_url;

	$steps = array();
	$encounterId = (int)$encounterId;
	if ($encounterId <= 0 || !quest_encounter_tables_ready($db)) {
		return $steps;
	}

	$enc = null;
	$eres = mysqli_query($db, "SELECT * FROM $tbquestencounter WHERE id=$encounterId LIMIT 1");
	if ($eres && ($enc = mysqli_fetch_assoc($eres))) {
		// ok
	}
	if ($eres) {
		mysqli_free_result($eres);
	}
	if (!$enc) {
		return $steps;
	}
	$zone = $enc['zone_short'];

	$byRole = array(
		'town' => array(),
		'escort' => array(),
		'rooted' => array(),
		'partner' => array(),
		'boss' => array(),
		'governor' => array(),
		'member' => array(),
		'wave_type' => array(),
	);
	$allMembers = array();
	$mres = mysqli_query($db, "SELECT npc_id, role FROM $tbquestencountermember WHERE encounter_id=$encounterId");
	while ($mres && ($m = mysqli_fetch_assoc($mres))) {
		$nid = (int)$m['npc_id'];
		$role = $m['role'];
		$allMembers[$nid] = $role;
		if (!isset($byRole[$role])) {
			$byRole[$role] = array();
		}
		$byRole[$role][] = $nid;
	}
	if ($mres) {
		mysqli_free_result($mres);
	}

	$tradeNpcIds = array();
	foreach ($allMembers as $nid => $role) {
		if ($role === 'wave_type' || $role === 'governor' || $role === 'boss') {
			continue;
		}
		$tradeNpcIds[] = $nid;
	}
	$trades = quest_encounter_member_trades($db, $zone, $tradeNpcIds);
	$encScriptFile = isset($enc['script_file']) ? (string)$enc['script_file'] : '';
	if (count($trades) === 0) {
		// Mechanic-only (death chains, timer adds) — no fort-raid turn-ins.
		return quest_synthesize_mechanic_walkthrough($db, $encounterId, $zone, $allMembers, $root_url, $encScriptFile);
	}

	$townSet = array_flip($byRole['town']);
	$rootedSet = array_flip($byRole['rooted']);
	$buckets = quest_encounter_classify_trade_buckets($trades, $townSet, $rootedSet);
	$startTrades = $buckets['start'];
	$winTrades = $buckets['win'];

	// If town had only chain rewards and rooted win exists, keep start as town chain only
	if (count($startTrades) === 0 && count($winTrades) === 0) {
		return quest_synthesize_mechanic_walkthrough($db, $encounterId, $zone, $allMembers, $root_url, $encScriptFile);
	}

	$startTrades = quest_order_trade_chain($startTrades);

	// Optional unlock: who rewards the first start give-item (e.g. Staginar → Battle Orders)
	if (count($startTrades) > 0 && count($startTrades[0]['give_ids']) > 0) {
		$firstGive = (int)$startTrades[0]['give_ids'][0];
		global $tbquesttrade, $tbquesttradeitem;
		$uq = mysqli_query($db, "SELECT t.npc_id, t.id FROM $tbquesttrade t
			JOIN $tbquesttradeitem ti ON ti.trade_id=t.id AND ti.role='reward' AND ti.item_id=$firstGive
			WHERE t.zone_short='" . addslashes($zone) . "'
			AND t.npc_id NOT IN (" . implode(',', array_map('intval', array_keys($allMembers))) . ")
			ORDER BY t.id LIMIT 3");
		$unlockBits = array();
		while ($uq && ($ur = mysqli_fetch_assoc($uq))) {
			$uid = (int)$ur['id'];
			$unpc = (int)$ur['npc_id'];
			$giveLinks = quest_trade_item_links($db, $uid, 'give');
			$bit = 'Obtain ' . quest_item_link_html($db, $firstGive, $root_url)
				. ' from ' . quest_npc_link_html($unpc, $root_url);
			if (count($giveLinks) > 0) {
				$bit .= ' (hand in ' . implode(' + ', $giveLinks) . ')';
			}
			$unlockBits[] = $bit;
		}
		if ($uq) {
			mysqli_free_result($uq);
		}
		if (count($unlockBits) > 0) {
			$steps[] = implode('; or ', $unlockBits);
		}
	}

	$isFarm = (count($byRole['boss']) === 0 && count($byRole['wave_type']) > 0 && count($winTrades) > 0);
	// Callers (fungusgrove): three interchangeable callers, one active per contract.
	$isCallers = (bool)preg_match('#(?:^|/)Callers\.lua$#i', str_replace('\\', '/', $encScriptFile));

	if ($isCallers && count($startTrades) > 0) {
		$bits = array();
		$giveHtml = '';
		foreach ($startTrades as $t) {
			if ($giveHtml === '' && count($t['give_ids']) > 0) {
				$giveHtml = quest_item_link_html($db, (int)$t['give_ids'][0], $root_url);
			}
			$rw = array();
			foreach ($t['reward_ids'] as $rid) {
				$rw[] = quest_item_link_html($db, (int)$rid, $root_url);
			}
			$bits[] = quest_npc_link_html((int)$t['npc_id'], $root_url) . (count($rw) > 0 ? ' (gives ' . implode(', ', $rw) . ')' : '');
		}
		$steps[] = 'Hand ' . $giveHtml . ' (or a Jug or Keg of Blargrot for faster waves) to one of the town callers: '
			. implode('; ', $bits) . '. Each caller leads to its own cave';
	} else {
		foreach ($startTrades as $t) {
			$html = quest_walkthrough_handin_html($db, (int)$t['npc_id'], $t['give_ids'], $t['reward_ids'], $root_url);
			$html .= $isFarm ? ' to start' : ' to start the raid';
			$spawnBits = quest_trade_spawn_link_parts($db, (int)$t['npc_id'], $zone);
			if (count($spawnBits) > 0) {
				$html .= ' → spawns ' . implode(', ', $spawnBits);
			}
			$steps[] = $html;
		}
	}

	// Escort phase
	if ($isCallers) {
		$steps[] = 'Follow the caller you started to its cave and keep it alive while it calls beasts';
	} elseif (count($byRole['escort']) > 0) {
		$names = array();
		$dest = $isFarm ? 'the cave' : ('the camp' . (count($byRole['escort']) > 1 ? 's' : ''));
		$steps[] = 'Escort ' . quest_npc_link_list_html($byRole['escort'], $root_url) . ' to ' . $dest . ' (keep them alive)';
	}

	// Hold / rooted phase (exclude NPCs that only appear as start hand-in targets with no win)
	$holdIds = array();
	$startNpcOnly = array();
	foreach ($startTrades as $t) {
		if (count($t['reward_ids']) === 0) {
			$startNpcOnly[(int)$t['npc_id']] = true;
		}
	}
	foreach ($byRole['rooted'] as $nid) {
		if (isset($startNpcOnly[$nid]) && !quest_encounter_npc_has_win_trade($winTrades, $nid)) {
			continue; // Cullin0 town stand-in
		}
		$holdIds[] = $nid;
	}
	foreach ($byRole['partner'] as $nid) {
		$holdIds[] = $nid;
	}
	// Rooted partners sometimes stored as member (##Jherum / ##Gergil); skip ambush adds
	foreach ($byRole['member'] as $nid) {
		$n = GetFieldByQuery('name', "SELECT name FROM npc_types WHERE id=" . (int)$nid);
		if ($n && preg_match('/^##/', $n)) {
			$holdIds[] = $nid;
		}
	}
	$holdIds = array_values(array_unique($holdIds));
	if (count($holdIds) > 0 && !$isCallers) {
		$steps[] = 'Hold the camp with ' . quest_npc_link_list_html($holdIds, $root_url);
	}

	// Waves + boss. Count matches the roster ("Timed wave NPCs"): wave_type members only.
	$waveCnt = count($byRole['wave_type']);
	if ($waveCnt === 0) {
		$waveCnt = (int)GetFieldByQuery('c', "SELECT COUNT(DISTINCT to_npc_id) AS c FROM $tbquestscriptedge
			WHERE encounter_id=$encounterId AND trigger_kind='timer' AND confidence IN ('table_field','choose_random')");
	}
	$waveRows = quest_fetch_encounter_waves($db, $encounterId);
	if ($isCallers) {
		$endsWhen = 'Ends when you hand the contract back to the cave caller, or the caller dies (no reward)';
	} elseif ($isFarm) {
		$endsWhen = 'Ends when you make the stop hand-in below, or an escort or camp NPC dies';
	} else {
		$endsWhen = 'Ends when you finish the final hand-in below; the raid fails if an escort or camp NPC dies';
	}
	if ($waveCnt > 0 || count($byRole['boss']) > 0) {
		if ($isFarm) {
			$wave = $isCallers ? 'Beasts keep arriving in waves until you stop them' : 'Waves keep coming on a timer until you stop them';
			if ($waveCnt > 0) {
				$wave .= ' (' . $waveCnt . ' NPC type' . ($waveCnt === 1 ? '' : 's') . ')';
			}
		} else {
			$wave = 'Defend against waves';
			if ($waveCnt > 0) {
				$wave .= ' (' . $waveCnt . ' NPC type' . ($waveCnt === 1 ? '' : 's') . ')';
			}
			if (count($byRole['boss']) > 0) {
				$bossLinks = array();
				foreach ($byRole['boss'] as $nid) {
					$bossLinks[] = quest_npc_link_html($nid, $root_url);
				}
				$wave .= '; ' . implode(', ', $bossLinks) . ' may appear';
			}
		}
		$steps[] = $wave . quest_wave_facts_html($waveRows, $endsWhen);
	}

	if ($isCallers && count($winTrades) > 0) {
		$bits = array();
		$rewardHtml = '';
		foreach ($winTrades as $t) {
			$gv = array();
			foreach ($t['give_ids'] as $gid) {
				$gv[] = quest_item_link_html($db, (int)$gid, $root_url);
			}
			$bits[] = implode(' + ', $gv) . ' to ' . quest_npc_link_html((int)$t['npc_id'], $root_url);
			if ($rewardHtml === '') {
				$rw = array();
				foreach ($t['reward_ids'] as $rid) {
					$rw[] = quest_item_link_html($db, (int)$rid, $root_url);
				}
				$rewardHtml = implode(', ', $rw);
			}
		}
		$steps[] = 'Hand the matching contract back to its cave caller to stop: ' . implode('; ', $bits)
			. ($rewardHtml !== '' ? ' (usually ' . $rewardHtml . ')' : '');
	} else {
		foreach ($winTrades as $t) {
			$html = quest_walkthrough_handin_html($db, (int)$t['npc_id'], $t['give_ids'], $t['reward_ids'], $root_url);
			if ($isFarm) {
				$html .= ' to stop';
			}
			$steps[] = $html;
		}
	}

	// Fail / stop-on-death
	$failNpc = array_merge($byRole['escort'], $byRole['rooted']);
	$failNpc = array_values(array_unique(array_map('intval', $failNpc)));
	if (count($failNpc) > 0) {
		$flist = implode(',', $failNpc);
		$fc = (int)GetFieldByQuery('c', "SELECT COUNT(*) AS c FROM $tbquestscriptedge
			WHERE encounter_id=$encounterId AND trigger_kind='death' AND edge_kind='signal'
			AND from_npc_id IN ($flist)");
		if ($isCallers) {
			// Callers clears wave state on cave death without a script_edge signal
			$steps[] = 'If the caller dies, calling stops (no stop reward)';
		} elseif ($fc > 0) {
			$steps[] = $isFarm
				? 'If an escort or camp NPC dies, the event ends without the stop reward'
				: 'If an escort or camp NPC dies, the raid fails';
		}
	}

	return $steps;
}

function quest_encounter_npc_has_win_trade($winTrades, $npcId) {
	$npcId = (int)$npcId;
	foreach ($winTrades as $t) {
		if ((int)$t['npc_id'] === $npcId) {
			return true;
		}
	}
	return false;
}

/**
 * Mechanic-only walkthrough: death→spawn chains + timer-add edges among encounter members.
 * Does not invent signal/HP/wave narratives.
 */
/**
 * Format a list of NPC IDs for encounter walkthroughs: inline up to $maxInline,
 * otherwise a compact count + expandable details list.
 */
function quest_mechanic_label_html($npcId, $rootUrl, $collide = array(), $names = null) {
	$npcId = (int)$npcId;
	$withId = !empty($collide[$npcId]);
	if (is_array($names) && isset($names[$npcId])) {
		$label = $names[$npcId];
		if ($withId) {
			$label .= ' (' . $npcId . ')';
		}
		return $label;
	}
	return quest_npc_link_html($npcId, $rootUrl, $withId);
}

function quest_format_npc_group_html($npcIds, $rootUrl, $maxInline = 4, $collide = array(), $names = null) {
	$ids = array_values(array_unique(array_map('intval', $npcIds)));
	$links = array();
	foreach ($ids as $id) {
		if ($id > 0) {
			$links[] = quest_mechanic_label_html($id, $rootUrl, $collide, $names);
		}
	}
	$n = count($links);
	if ($n === 0) {
		return '';
	}
	if ($n <= $maxInline) {
		return implode(', ', $links);
	}
	$preview = implode(', ', array_slice($links, 0, 3));
	return '<details class="quest-inline-group"><summary><strong>' . $n . ' NPCs</strong> (' . $preview . ', …)</summary>'
		. implode(', ', $links) . '</details>';
}

/**
 * Parse a clear-gate trigger_detail. Null when the edge is an ordinary death.
 * clear:23;spawn:8;repop:18m;total:34 or at:5
 */
function quest_clear_gate_parse($detail) {
	$detail = trim((string)$detail);
	if (preg_match('/^at:(\d+(?:,\d+)*)$/', $detail, $m)) {
		$nums = array();
		foreach (explode(',', $m[1]) as $n) {
			$nums[] = (int)$n;
		}
		return array('at' => $nums, 'count' => null, 'spawn' => null, 'total' => null, 'repop_min' => null);
	}
	if (!preg_match('/^clear:(all|\d+)/', $detail, $cm)) {
		return null;
	}
	$gate = array('at' => null, 'count' => null, 'spawn' => null, 'total' => null, 'repop_min' => null);
	if ($cm[1] !== 'all') {
		$gate['count'] = (int)$cm[1];
	}
	if (preg_match('/(?:^|;)spawn:(\d+)/', $detail, $m)) {
		$gate['spawn'] = (int)$m[1];
	}
	if (preg_match('/(?:^|;)total:(\d+)/', $detail, $m)) {
		$gate['total'] = (int)$m[1];
	}
	if (preg_match('/(?:^|;)repop:(\d+)m/', $detail, $m)) {
		$gate['repop_min'] = (int)$m[1];
	}
	return $gate;
}

/** Identity ignores how many NPCs the clear spawns, so a spawn and an activation pair up. */
function quest_clear_gate_identity($gate) {
	if (!empty($gate['at'])) {
		return 'at';
	}
	$c = $gate['count'] === null ? 'all' : (int)$gate['count'];
	$t = empty($gate['total']) ? 0 : (int)$gate['total'];
	$r = empty($gate['repop_min']) ? 0 : (int)$gate['repop_min'];
	return $c . '|' . $t . '|' . $r;
}

function quest_join_numbers($nums) {
	$nums = array_values(array_unique(array_map('intval', $nums)));
	sort($nums, SORT_NUMERIC);
	$n = count($nums);
	if ($n === 0) {
		return '';
	}
	if ($n === 1) {
		return (string)$nums[0];
	}
	if ($n === 2) {
		return $nums[0] . ' and ' . $nums[1];
	}
	$last = array_pop($nums);
	return implode(', ', $nums) . ', and ' . $last;
}

/**
 * Words around the NPC links. $gate null → "On death, …".
 * $fromCount is how many killers share the handler (any of them, when ungated).
 */
function quest_clear_death_sentence($gate, $fromHtml, $toHtml, $activateHtml, $fromCount) {
	$fromCount = (int)$fromCount;
	if ($gate === null) {
		if ($toHtml === '') {
			return '';
		}
		$verb = ($fromCount > 1) ? ' spawn ' : ' spawns ';
		return 'On death, ' . $fromHtml . $verb . $toHtml;
	}
	if (!empty($gate['at'])) {
		return 'At ' . quest_join_numbers($gate['at']) . ' kills, spawn ' . $toHtml;
	}
	$of = ($fromHtml !== '') ? (' of ' . $fromHtml) : '';
	if ($gate['count'] === null) {
		$lead = 'Kill all' . $of;
	} else {
		$lead = 'Kill all ' . (int)$gate['count'] . $of;
	}
	if (!empty($gate['total']) && (int)$gate['total'] !== (int)$gate['count']) {
		$lead .= ' (' . (int)$gate['total'] . ' total)';
	}
	$bits = array();
	if ($toHtml !== '') {
		if (!empty($gate['spawn'])) {
			$bits[] = 'spawn ' . (int)$gate['spawn'] . ' of ' . $toHtml;
		} else {
			$bits[] = 'spawn ' . $toHtml;
		}
	}
	if ($activateHtml !== '') {
		$bits[] = 'make ' . $activateHtml . ' attackable';
	}
	if (count($bits) === 0) {
		return $lead;
	}
	$sent = $lead . ' to ' . implode(' and ', $bits);
	if (!empty($gate['repop_min'])) {
		$sent .= '. Any still alive repop after ' . (int)$gate['repop_min'] . ' minutes';
	}
	return $sent;
}

/** Ids whose display names collide inside one step get the npc id appended. */
function quest_name_collide_ids($idToName) {
	$by = array();
	foreach ($idToName as $id => $name) {
		$key = strtolower(trim((string)$name));
		if ($key === '') {
			continue;
		}
		$by[$key][] = (int)$id;
	}
	$out = array();
	foreach ($by as $ids) {
		$ids = array_values(array_unique($ids));
		if (count($ids) > 1) {
			foreach ($ids as $id) {
				$out[$id] = true;
			}
		}
	}
	return $out;
}

function quest_mechanic_step_before($a, $b) {
	$fromB = array();
	foreach ($b['froms'] as $id) {
		$fromB[(int)$id] = true;
	}
	$fromA = array();
	foreach ($a['froms'] as $id) {
		$fromA[(int)$id] = true;
	}
	foreach ($a['produces'] as $id) {
		$id = (int)$id;
		if (isset($fromB[$id]) && !isset($fromA[$id])) {
			return true;
		}
	}
	$actB = array();
	foreach ($b['activates'] as $id) {
		$actB[(int)$id] = true;
	}
	foreach ($a['spawns'] as $id) {
		if (isset($actB[(int)$id])) {
			return true;
		}
	}
	return false;
}

function quest_order_mechanic_steps($steps) {
	$n = count($steps);
	if ($n <= 1) {
		return $steps;
	}
	$indeg = array();
	$next = array();
	for ($i = 0; $i < $n; $i++) {
		$indeg[$i] = 0;
		$next[$i] = array();
	}
	for ($i = 0; $i < $n; $i++) {
		for ($j = 0; $j < $n; $j++) {
			if ($i === $j) {
				continue;
			}
			if (quest_mechanic_step_before($steps[$i], $steps[$j])) {
				$next[$i][] = $j;
				$indeg[$j]++;
			}
		}
	}
	$cmp = function ($a, $b) use ($steps) {
		$oa = isset($steps[$a]['ord']) ? $steps[$a]['ord'] : $a;
		$ob = isset($steps[$b]['ord']) ? $steps[$b]['ord'] : $b;
		if ($oa === $ob) {
			return $a - $b;
		}
		return ($oa < $ob) ? -1 : 1;
	};
	$ready = array();
	for ($i = 0; $i < $n; $i++) {
		if ($indeg[$i] === 0) {
			$ready[] = $i;
		}
	}
	usort($ready, $cmp);
	$out = array();
	$seen = array();
	while (count($ready) > 0) {
		$i = array_shift($ready);
		if (isset($seen[$i])) {
			continue;
		}
		$seen[$i] = true;
		$out[] = $steps[$i];
		$added = false;
		foreach ($next[$i] as $j) {
			$indeg[$j]--;
			if ($indeg[$j] === 0) {
				$ready[] = $j;
				$added = true;
			}
		}
		if ($added) {
			usort($ready, $cmp);
		}
	}
	if (count($out) < $n) {
		for ($i = 0; $i < $n; $i++) {
			if (!isset($seen[$i])) {
				$out[] = $steps[$i];
			}
		}
	}
	return $out;
}

function quest_cluster_clear_rows($rows) {
	$buckets = array();
	foreach ($rows as $row) {
		$gate = $row['gate'];
		$ident = quest_clear_gate_identity($gate);
		$isAct = ($row['kind'] === 'activate');
		$placed = false;
		foreach ($buckets as $i => $b) {
			if ($b['ident'] !== $ident) {
				continue;
			}
			$shareFrom = in_array($row['from'], $b['froms'], true);
			$shareTo = (!$isAct && in_array($row['to'], $b['spawns'], true))
				|| ($isAct && in_array($row['to'], $b['activates'], true));
			if (!$shareFrom && !$shareTo) {
				continue;
			}
			$buckets[$i]['froms'][] = $row['from'];
			if ($isAct) {
				$buckets[$i]['activates'][] = $row['to'];
			} else {
				$buckets[$i]['spawns'][] = $row['to'];
				if (!empty($gate['spawn'])) {
					$buckets[$i]['spawn_counts'][] = (int)$gate['spawn'];
				} else {
					$buckets[$i]['spawn_mixed'] = true;
				}
			}
			if (!empty($gate['at'])) {
				$buckets[$i]['ats'] = array_merge($buckets[$i]['ats'], $gate['at']);
			}
			if ($row['line'] > 0 && ($buckets[$i]['line'] === 0 || $row['line'] < $buckets[$i]['line'])) {
				$buckets[$i]['line'] = $row['line'];
			}
			$placed = true;
			break;
		}
		if ($placed) {
			continue;
		}
		$buckets[] = array(
			'ident' => $ident,
			'froms' => array($row['from']),
			'spawns' => $isAct ? array() : array($row['to']),
			'activates' => $isAct ? array($row['to']) : array(),
			'gate' => $gate,
			'line' => (int)$row['line'],
			'spawn_counts' => (!$isAct && !empty($gate['spawn'])) ? array((int)$gate['spawn']) : array(),
			'spawn_mixed' => (!$isAct && empty($gate['spawn'])),
			'ats' => !empty($gate['at']) ? $gate['at'] : array(),
		);
	}
	$merged = true;
	while ($merged) {
		$merged = false;
		$n = count($buckets);
		for ($i = 0; $i < $n; $i++) {
			for ($j = $i + 1; $j < $n; $j++) {
				if ($buckets[$i]['ident'] !== $buckets[$j]['ident']) {
					continue;
				}
				$fromHit = count(array_intersect($buckets[$i]['froms'], $buckets[$j]['froms'])) > 0;
				$spawnHit = count(array_intersect($buckets[$i]['spawns'], $buckets[$j]['spawns'])) > 0;
				$actHit = count(array_intersect($buckets[$i]['activates'], $buckets[$j]['activates'])) > 0;
				$spawnIntoAct = count(array_intersect($buckets[$i]['froms'], $buckets[$j]['froms'])) > 0;
				if (!$fromHit && !$spawnHit && !$actHit && !$spawnIntoAct) {
					continue;
				}
				$buckets[$i]['froms'] = array_merge($buckets[$i]['froms'], $buckets[$j]['froms']);
				$buckets[$i]['spawns'] = array_merge($buckets[$i]['spawns'], $buckets[$j]['spawns']);
				$buckets[$i]['activates'] = array_merge($buckets[$i]['activates'], $buckets[$j]['activates']);
				$buckets[$i]['spawn_counts'] = array_merge($buckets[$i]['spawn_counts'], $buckets[$j]['spawn_counts']);
				$buckets[$i]['ats'] = array_merge($buckets[$i]['ats'], $buckets[$j]['ats']);
				if (!empty($buckets[$j]['spawn_mixed'])) {
					$buckets[$i]['spawn_mixed'] = true;
				}
				if ($buckets[$j]['line'] > 0 && ($buckets[$i]['line'] === 0 || $buckets[$j]['line'] < $buckets[$i]['line'])) {
					$buckets[$i]['line'] = $buckets[$j]['line'];
				}
				if (!empty($buckets[$j]['gate']['repop_min'])) {
					$buckets[$i]['gate']['repop_min'] = $buckets[$j]['gate']['repop_min'];
				}
				if (!empty($buckets[$j]['gate']['total'])) {
					$buckets[$i]['gate']['total'] = $buckets[$j]['gate']['total'];
				}
				array_splice($buckets, $j, 1);
				$merged = true;
				break 2;
			}
		}
	}
	foreach ($buckets as $i => $b) {
		$buckets[$i]['froms'] = array_values(array_unique(array_map('intval', $b['froms'])));
		$buckets[$i]['spawns'] = array_values(array_unique(array_map('intval', $b['spawns'])));
		$buckets[$i]['activates'] = array_values(array_unique(array_map('intval', $b['activates'])));
		$gate = $b['gate'];
		$spawn = null;
		if (empty($b['spawn_mixed']) && count($b['spawn_counts']) > 0) {
			$uniq = array_values(array_unique($b['spawn_counts']));
			if (count($uniq) === 1) {
				$spawn = (int)$uniq[0];
			}
		}
		$gate['spawn'] = $spawn;
		if (count($b['ats']) > 0) {
			$gate['at'] = $b['ats'];
		}
		$buckets[$i]['gate'] = $gate;
	}
	return $buckets;
}

function quest_npc_name_map($ids) {
	$map = array();
	foreach ($ids as $id) {
		$id = (int)$id;
		if ($id <= 0 || isset($map[$id])) {
			continue;
		}
		$name = GetFieldByQuery('name', "SELECT name FROM npc_types WHERE id=$id");
		$map[$id] = $name ? trim(ReadableNpcName($name)) : ('NPC ' . $id);
	}
	return $map;
}

function quest_mechanic_step_ids($st) {
	$ids = array();
	foreach (array('froms', 'spawns', 'activates') as $key) {
		if (!empty($st[$key])) {
			foreach ($st[$key] as $id) {
				$ids[] = (int)$id;
			}
		}
	}
	if (!empty($st['chain'])) {
		foreach ($st['chain'] as $id) {
			$ids[] = (int)$id;
		}
	}
	return $ids;
}

/** Same display name anywhere in these steps gets the npc id, so side paths stay distinct. */
function quest_mechanic_name_collide($steps, $names = null) {
	$ids = array();
	foreach ($steps as $st) {
		$ids = array_merge($ids, quest_mechanic_step_ids($st));
	}
	if ($names === null) {
		$names = quest_npc_name_map($ids);
	}
	$subset = array();
	foreach ($ids as $id) {
		if (isset($names[$id])) {
			$subset[$id] = $names[$id];
		}
	}
	return quest_name_collide_ids($subset);
}

function quest_render_chain_html($chain, $rootUrl, $collide, $names, $prefix) {
	$links = array();
	foreach ($chain as $cid) {
		$links[] = quest_mechanic_label_html((int)$cid, $rootUrl, $collide, $names);
	}
	$text = implode(' → ', $links) . ' (on death)';
	if ($prefix) {
		$text = 'Progression: ' . $text;
	}
	return $text;
}

function quest_render_mechanic_clause($st, $rootUrl, $collide = array(), $names = null) {
	if (!empty($st['chain']) && count($st['chain']) > 2) {
		return quest_render_chain_html($st['chain'], $rootUrl, $collide, $names, false);
	}
	$fromHtml = quest_format_npc_group_html($st['froms'], $rootUrl, 4, $collide, $names);
	$toHtml = quest_format_npc_group_html($st['spawns'], $rootUrl, 4, $collide, $names);
	$actHtml = quest_format_npc_group_html($st['activates'], $rootUrl, 4, $collide, $names);
	return quest_clear_death_sentence($st['gate'], $fromHtml, $toHtml, $actHtml, count($st['froms']));
}

/**
 * Join a clear gate to the single death step it feeds, and that step to the next,
 * when each link is the only successor and the only predecessor.
 * A side branch that nothing feeds stays on its own.
 */
function quest_stitch_mechanic_steps($steps) {
	$n = count($steps);
	if ($n === 0) {
		return array();
	}
	$succ = array();
	$pred = array();
	for ($i = 0; $i < $n; $i++) {
		$succ[$i] = array();
		$pred[$i] = array();
	}
	for ($i = 0; $i < $n; $i++) {
		for ($j = 0; $j < $n; $j++) {
			if ($i === $j) {
				continue;
			}
			if (quest_mechanic_step_before($steps[$i], $steps[$j])
				&& !quest_mechanic_step_before($steps[$j], $steps[$i])) {
				$succ[$i][] = $j;
				$pred[$j][] = $i;
			}
		}
	}
	$next = array();
	$claimed = array();
	for ($i = 0; $i < $n; $i++) {
		if (count($succ[$i]) !== 1) {
			continue;
		}
		$j = $succ[$i][0];
		if (count($pred[$j]) !== 1) {
			continue;
		}
		$next[$i] = $j;
		$claimed[$j] = true;
	}
	$branches = array();
	$seen = array();
	for ($i = 0; $i < $n; $i++) {
		if (isset($claimed[$i]) || isset($seen[$i])) {
			continue;
		}
		$branch = array();
		$cur = $i;
		$guard = 0;
		while (!isset($seen[$cur]) && $guard < $n) {
			$seen[$cur] = true;
			$branch[] = $steps[$cur];
			if (!isset($next[$cur])) {
				break;
			}
			$cur = $next[$cur];
			$guard++;
		}
		$branches[] = $branch;
	}
	for ($i = 0; $i < $n; $i++) {
		if (!isset($seen[$i])) {
			$branches[] = array($steps[$i]);
		}
	}
	return $branches;
}

function quest_render_mechanic_branch($branch, $rootUrl, $collide = array(), $names = null) {
	if (count($branch) === 0) {
		return '';
	}
	if (count($branch) === 1 && !empty($branch[0]['chain'])) {
		return quest_render_chain_html($branch[0]['chain'], $rootUrl, $collide, $names, true);
	}
	$clauses = array();
	foreach ($branch as $st) {
		$clause = quest_render_mechanic_clause($st, $rootUrl, $collide, $names);
		if ($clause !== '') {
			$clauses[] = $clause;
		}
	}
	if (count($clauses) === 0) {
		return '';
	}
	$text = $clauses[0];
	for ($i = 1; $i < count($clauses); $i++) {
		$text .= ', then ' . lcfirst($clauses[$i]);
	}
	return $text;
}

function quest_render_mechanic_step($st, $rootUrl) {
	return quest_render_mechanic_branch(array($st), $rootUrl, quest_mechanic_name_collide(array($st)));
}

function quest_synthesize_mechanic_walkthrough($db, $encounterId, $zone, $allMembers, $rootUrl = null, $scriptFile = '') {
	global $tbquestscriptedge, $tbquestdeathspawn, $root_url, $tbquestspawn;

	if ($rootUrl === null) {
		$rootUrl = $root_url;
	}
	$steps = array();
	$encounterId = (int)$encounterId;
	if ($encounterId <= 0 || count($allMembers) === 0) {
		return $steps;
	}
	$memberIds = array_map('intval', array_keys($allMembers));
	$memberSet = array_flip($memberIds);

	// Trade→spawn for any member (e.g. Tahia) even without fort-raid classification.
	foreach ($memberIds as $nid) {
		$spawnBits = quest_trade_spawn_link_parts($db, $nid, $zone);
		if (count($spawnBits) === 0) {
			continue;
		}
		// Prefer naming the give item when a trade exists.
		global $tbquesttrade, $tbquesttradeitem;
		$giveIds = array();
		if (!empty($tbquesttrade) && !empty($tbquesttradeitem)) {
			$gq = mysqli_query($db, "SELECT ti.item_id FROM $tbquesttrade t
				JOIN $tbquesttradeitem ti ON ti.trade_id=t.id AND ti.role='give'
				WHERE t.npc_id=$nid AND t.zone_short='" . addslashes($zone) . "'
				ORDER BY t.line_no, ti.ord LIMIT 8");
			while ($gq && ($gr = mysqli_fetch_assoc($gq))) {
				$giveIds[] = (int)$gr['item_id'];
			}
			if ($gq) {
				mysqli_free_result($gq);
			}
		}
		if (count($giveIds) > 0) {
			$steps[] = quest_walkthrough_handin_html($db, $nid, $giveIds, array(), $rootUrl)
				. ' → spawns ' . implode(', ', $spawnBits);
		} else {
			$steps[] = 'Turn-in to ' . quest_npc_link_html($nid, $rootUrl)
				. ' spawns ' . implode(', ', $spawnBits);
		}
	}

	// Death → spawn / activate. Clear-gated rows ("Kill all N") are separate from
	// ungated rows ("On death, any of these").
	$deathEdges = array(); // from => [to, ...] ungated only
	$clearRows = array();
	$eres = mysqli_query($db, "SELECT from_npc_id, to_npc_id, edge_kind, trigger_detail, line_no FROM $tbquestscriptedge
		WHERE encounter_id=$encounterId AND trigger_kind='death'
		AND edge_kind IN ('spawn2','unique_spawn','activate') AND to_npc_id>0
		ORDER BY line_no, id");
	while ($eres && ($er = mysqli_fetch_assoc($eres))) {
		$frm = (int)$er['from_npc_id'];
		$to = (int)$er['to_npc_id'];
		if ($frm <= 0 || $to <= 0) {
			continue;
		}
		if (!isset($memberSet[$frm]) && !isset($memberSet[$to])) {
			continue;
		}
		$gate = quest_clear_gate_parse(isset($er['trigger_detail']) ? $er['trigger_detail'] : '');
		if ($gate !== null) {
			$clearRows[] = array(
				'from' => $frm,
				'to' => $to,
				'kind' => $er['edge_kind'],
				'gate' => $gate,
				'line' => (int)$er['line_no'],
			);
			continue;
		}
		if ($er['edge_kind'] === 'activate') {
			continue;
		}
		$deathEdges[$frm][] = $to;
	}
	if ($eres) {
		mysqli_free_result($eres);
	}
	if (count($deathEdges) === 0 && count($clearRows) === 0 && function_exists('quest_death_spawn_table_ready')
		&& quest_death_spawn_table_ready($db) && !empty($tbquestdeathspawn)) {
		$idList = implode(',', $memberIds);
		$zq = ($zone !== '') ? " AND zone_short='" . addslashes($zone) . "'" : '';
		$sfq = ($scriptFile !== '') ? " AND script_file='" . addslashes($scriptFile) . "'" : '';
		$dres = mysqli_query($db, "SELECT source_npc_id, spawned_npc_id FROM $tbquestdeathspawn
			WHERE (source_npc_id IN ($idList) OR spawned_npc_id IN ($idList)) $zq $sfq
			ORDER BY source_npc_id, spawned_npc_id");
		while ($dres && ($dr = mysqli_fetch_assoc($dres))) {
			$frm = (int)$dr['source_npc_id'];
			$to = (int)$dr['spawned_npc_id'];
			if ($frm > 0 && $to > 0) {
				$deathEdges[$frm][] = $to;
			}
		}
		if ($dres) {
			mysqli_free_result($dres);
		}
	}
	foreach ($deathEdges as $frm => $tos) {
		$deathEdges[$frm] = array_values(array_unique(array_map('intval', $tos)));
	}

	// Build linear chains: starts = nodes with death out-edge and no death in-edge among graph.
	$hasIn = array();
	foreach ($deathEdges as $frm => $tos) {
		foreach ($tos as $to) {
			$hasIn[$to] = true;
		}
	}
	$starts = array();
	foreach ($deathEdges as $frm => $tos) {
		if (!isset($hasIn[$frm])) {
			$starts[] = $frm;
		}
	}
	if (count($starts) === 0 && count($deathEdges) > 0) {
		$starts = array_keys($deathEdges);
	}
	$deathSteps = array();
	$seenChainNpc = array();
	foreach ($starts as $start) {
		$chain = array($start);
		$cur = $start;
		$guard = 0;
		while (isset($deathEdges[$cur]) && count($deathEdges[$cur]) === 1 && $guard < 32) {
			$nxt = $deathEdges[$cur][0];
			if (isset($seenChainNpc[$nxt]) || in_array($nxt, $chain, true)) {
				break;
			}
			$chain[] = $nxt;
			$cur = $nxt;
			$guard++;
		}
		if (count($chain) < 2) {
			continue;
		}
		foreach ($chain as $cid) {
			$seenChainNpc[$cid] = true;
		}
		$deathSteps[] = array(
			'froms' => array((int)$chain[0]),
			'produces' => array_slice($chain, 1),
			'spawns' => array_slice($chain, 1),
			'activates' => array(),
			'ord' => 100000 + count($deathSteps),
			'html' => null,
			'chain' => $chain,
			'gate' => null,
			'group' => null,
		);
	}
	// Remaining non-chain deaths: group by shared target set (N:1 and 1:N) in topological order.
	$remainingByTargetKey = array(); // targetKey => array('froms' => [...], 'tos' => [...])
	foreach ($deathEdges as $frm => $tos) {
		$remTos = array();
		foreach ($tos as $to) {
			if (isset($seenChainNpc[$frm]) && isset($seenChainNpc[$to])) {
				continue;
			}
			$remTos[] = (int)$to;
		}
		if (count($remTos) === 0) {
			continue;
		}
		$sortedTos = $remTos;
		sort($sortedTos, SORT_NUMERIC);
		$tKey = implode(',', $sortedTos);
		if (!isset($remainingByTargetKey[$tKey])) {
			$remainingByTargetKey[$tKey] = array('froms' => array(), 'tos' => $remTos);
		}
		$remainingByTargetKey[$tKey]['froms'][] = (int)$frm;
	}
	$groups = array_values($remainingByTargetKey);
	$orderedGroups = array();
	$emitted = array();
	while (count($orderedGroups) < count($groups)) {
		$producedByUnemitted = array();
		foreach ($groups as $gi => $g) {
			if (isset($emitted[$gi])) {
				continue;
			}
			foreach ($g['tos'] as $tid) {
				$producedByUnemitted[$tid] = true;
			}
		}
		$picked = false;
		foreach ($groups as $gi => $g) {
			if (isset($emitted[$gi])) {
				continue;
			}
			$blocked = false;
			foreach ($g['froms'] as $fid) {
				if (isset($producedByUnemitted[$fid])) {
					$blocked = true;
					break;
				}
			}
			if (!$blocked) {
				$emitted[$gi] = true;
				$orderedGroups[] = $g;
				$picked = true;
				break;
			}
		}
		if (!$picked) {
			foreach ($groups as $gi => $g) {
				if (!isset($emitted[$gi])) {
					$emitted[$gi] = true;
					$orderedGroups[] = $g;
					break;
				}
			}
		}
	}
	foreach ($orderedGroups as $g) {
		$deathSteps[] = array(
			'froms' => $g['froms'],
			'produces' => $g['tos'],
			'spawns' => $g['tos'],
			'activates' => array(),
			'ord' => 200000 + count($deathSteps),
			'html' => null,
			'chain' => null,
			'gate' => null,
			'group' => $g,
		);
	}
	foreach (quest_cluster_clear_rows($clearRows) as $bucket) {
		$produces = array_merge($bucket['spawns'], $bucket['activates']);
		$deathSteps[] = array(
			'froms' => $bucket['froms'],
			'produces' => $produces,
			'spawns' => $bucket['spawns'],
			'activates' => $bucket['activates'],
			'ord' => $bucket['line'],
			'html' => null,
			'chain' => null,
			'gate' => $bucket['gate'],
			'group' => array('froms' => $bucket['froms'], 'tos' => $bucket['spawns'], 'activates' => $bucket['activates']),
		);
	}
	$orderedSteps = quest_order_mechanic_steps($deathSteps);
	$collide = quest_mechanic_name_collide($orderedSteps);
	foreach (quest_stitch_mechanic_steps($orderedSteps) as $branch) {
		$sentence = quest_render_mechanic_branch($branch, $rootUrl, $collide);
		if ($sentence !== '') {
			$steps[] = $sentence;
		}
	}

	// Timer spawn adds (not table_field wave candidates — concrete timer spawns).
	$tres = mysqli_query($db, "SELECT from_npc_id, to_npc_id, trigger_detail, confidence FROM $tbquestscriptedge
		WHERE encounter_id=$encounterId AND trigger_kind='timer'
		AND edge_kind IN ('spawn2','unique_spawn') AND to_npc_id>0
		AND confidence NOT IN ('table_field','choose_random')
		ORDER BY line_no, id LIMIT 40");
	$timerAdds = array();
	while ($tres && ($tr = mysqli_fetch_assoc($tres))) {
		$frm = (int)$tr['from_npc_id'];
		$to = (int)$tr['to_npc_id'];
		$key = $frm . '|' . $to;
		if (isset($timerAdds[$key])) {
			continue;
		}
		$timerAdds[$key] = true;
		$detail = isset($tr['trigger_detail']) ? trim($tr['trigger_detail']) : '';
		$bit = quest_npc_link_html($frm, $rootUrl) . ' periodically spawns '
			. quest_npc_link_html($to, $rootUrl);
		if ($detail !== '' && preg_match('/add/i', $detail)) {
			$bit .= ' (timer "' . htmlspecialchars($detail) . '")';
		}
		$steps[] = $bit;
	}
	if ($tres) {
		mysqli_free_result($tres);
	}

	// Timed waves / adds: cadence and per-wave size when the script states them.
	$waveFacts = quest_wave_facts_html(quest_fetch_encounter_waves($db, $encounterId));
	if ($waveFacts !== '') {
		$steps[] = 'Timed spawns' . $waveFacts;
	}

	return $steps;
}

/**
 * Load potimeb catalog helpers (manual overlay + guide data).
 */
function quest_ensure_potimeb_guide() {
	static $loaded = false;
	if ($loaded) {
		return function_exists('potimeb_guide_catalog');
	}
	$loaded = true;
	$path = dirname(__FILE__) . '/../quests/manual_potimeb.php';
	if (is_file($path)) {
		require_once $path;
	}
	return function_exists('potimeb_guide_catalog');
}

/** Spell link for potimeb guide (falls back to id label). */
function quest_spell_link_html($spellId, $rootUrl = null, $fallbackLabel = null) {
	global $tbspells, $root_url;
	if ($rootUrl === null) {
		$rootUrl = isset($root_url) ? $root_url : '';
	}
	$spellId = (int)$spellId;
	if ($spellId <= 0) {
		return htmlspecialchars((string)$fallbackLabel);
	}
	$name = '';
	if (!empty($tbspells)) {
		$name = GetFieldByQuery('name', "SELECT name FROM $tbspells WHERE id=$spellId");
	}
	if ($name === '' || $name === null) {
		$name = $fallbackLabel !== null ? $fallbackLabel : ("Spell $spellId");
	}
	return '<a href="' . htmlspecialchars($rootUrl) . 'spell.php?id=' . $spellId . '">'
		. htmlspecialchars($name) . '</a>';
}

/** Compact NPC id list as linked HTML. */
function quest_npc_id_list_html($ids, $rootUrl = null) {
	$bits = array();
	foreach ((array)$ids as $id) {
		$id = (int)$id;
		if ($id > 0) {
			$bits[] = quest_npc_link_html($id, $rootUrl);
		}
	}
	return implode(', ', $bits);
}

/**
 * Escape prose while linking "Name (id)" and bare potime NPC ids.
 * Prefers npc_types for the id; falls back to spells.
 */
function quest_potimeb_format_html($text, $rootUrl = null) {
	global $tbspells, $root_url;
	if ($rootUrl === null) {
		$rootUrl = isset($root_url) ? $root_url : '';
	}
	$text = (string)$text;
	if ($text === '') {
		return '';
	}

	$pattern = '/([A-Za-z][^()]{0,80}?)\s*\((\d{3,5})\)|\b((?:219|223)\d{3})\b/';
	$out = '';
	$offset = 0;
	$len = strlen($text);
	while (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE, $offset)) {
		$start = $m[0][1];
		$match = $m[0][0];
		if ($start > $offset) {
			$out .= htmlspecialchars(substr($text, $offset, $start - $offset));
		}

		if (!empty($m[3][0])) {
			$id = (int)$m[3][0];
			$npcName = GetFieldByQuery('name', "SELECT name FROM npc_types WHERE id=$id");
			if ($npcName !== null && $npcName !== '') {
				$out .= quest_npc_link_html($id, $rootUrl);
			} else {
				$out .= htmlspecialchars($match);
			}
		} else {
			$label = trim($m[1][0]);
			$id = (int)$m[2][0];
			$npcName = GetFieldByQuery('name', "SELECT name FROM npc_types WHERE id=$id");
			if ($npcName !== null && $npcName !== '') {
				$out .= quest_npc_link_html($id, $rootUrl);
			} else {
				$spellName = '';
				if (!empty($tbspells)) {
					$spellName = GetFieldByQuery('name', "SELECT name FROM $tbspells WHERE id=$id");
				}
				if ($spellName !== null && $spellName !== '') {
					$out .= quest_spell_link_html($id, $rootUrl, $label !== '' ? $label : $spellName);
				} else {
					$out .= htmlspecialchars($match);
				}
			}
		}
		$offset = $start + strlen($match);
	}
	if ($offset < $len) {
		$out .= htmlspecialchars(substr($text, $offset));
	}
	return $out;
}

/** NPC link that falls back to a note label when npc_types.name is blank. */
function quest_potimeb_npc_link_html($npcId, $rootUrl = null, $fallbackLabel = null) {
	global $root_url;
	if ($rootUrl === null) {
		$rootUrl = isset($root_url) ? $root_url : '';
	}
	$npcId = (int)$npcId;
	$name = GetFieldByQuery('name', "SELECT name FROM npc_types WHERE id=$npcId");
	$label = $name ? ReadableNpcName($name) : '';
	if (trim($label) === '') {
		$label = $fallbackLabel !== null && trim((string)$fallbackLabel) !== ''
			? trim((string)$fallbackLabel)
			: ("NPC $npcId");
	}
	return '<a href="' . htmlspecialchars($rootUrl) . 'npc.php?id=' . $npcId . '">' . htmlspecialchars($label) . '</a>';
}

/**
 * Print one potimeb trial/phase walkthrough block (for zone encounter cards).
 */
function quest_print_potimeb_phase_walkthrough($db, $scriptFile, $opts = array()) {
	if (!quest_ensure_potimeb_guide()) {
		return false;
	}
	$section = potimeb_guide_section_for_script($scriptFile);
	if (!$section) {
		return false;
	}
	$trial = $section['trial'];
	$phase = $section['phase'];
	$rootUrl = isset($opts['root_url']) ? $opts['root_url'] : null;
	$guideUrl = isset($opts['guide_url']) ? $opts['guide_url'] : '';

	print "<div class='quest-encounter-walkthrough quest-potimeb-walkthrough'>";
	print "<h5>How it runs</h5>";
	if ($guideUrl !== '') {
		$anchor = $trial ? $trial['id'] : $phase['id'];
		print "<p class='quest-note'><a href=\"" . htmlspecialchars($guideUrl . '#' . $anchor) . "\">Full Plane of Time B guide</a></p>";
	}

	if ($trial) {
		quest_print_potimeb_trial_body($trial, $rootUrl);
	} else {
		quest_print_potimeb_phase_body($phase, $rootUrl, array('compact' => true));
	}
	print "</div>";
	return true;
}

/** Print ability rows with spell links (label is context only). */
function quest_print_potimeb_abilities($abilities, $rootUrl = null) {
	if (empty($abilities)) {
		return;
	}
	print "<p><strong>Abilities</strong></p><ul class='quest-walkthrough-steps'>";
	foreach ($abilities as $ab) {
		$sid = isset($ab['spell_id']) ? (int)$ab['spell_id'] : 0;
		$label = isset($ab['label']) ? $ab['label'] : '';
		print "<li>";
		if ($sid > 0) {
			print quest_spell_link_html($sid, $rootUrl);
			if ($label !== '') {
				print " — " . quest_potimeb_format_html($label, $rootUrl);
			}
		} else {
			print quest_potimeb_format_html($label, $rootUrl);
		}
		print "</li>";
	}
	print "</ul>";
}

/** Render a P1 trial body (steps, NPCs, HP, abilities). */
function quest_print_potimeb_trial_body($trial, $rootUrl = null) {
	if (!empty($trial['steps'])) {
		print "<ol class='quest-walkthrough-steps'>";
		foreach ($trial['steps'] as $step) {
			print "<li>" . quest_potimeb_format_html($step, $rootUrl) . "</li>";
		}
		print "</ol>";
	}
	if (!empty($trial['npcs'])) {
		print "<p><strong>NPCs</strong></p><ul class='quest-walkthrough-steps'>";
		foreach ($trial['npcs'] as $n) {
			$note = isset($n['note']) ? $n['note'] : '';
			print "<li>" . quest_potimeb_npc_link_html((int)$n['id'], $rootUrl, $note);
			if ($note !== '') {
				print " — " . quest_potimeb_format_html($note, $rootUrl);
			}
			print "</li>";
		}
		print "</ul>";
	}
	if (!empty($trial['hp_events'])) {
		print "<p><strong>Health events</strong></p><ul class='quest-walkthrough-steps'>";
		foreach ($trial['hp_events'] as $ev) {
			print "<li>" . htmlspecialchars($ev['pct'] . '%: ') . quest_potimeb_format_html($ev['text'], $rootUrl) . "</li>";
		}
		print "</ul>";
	}
	quest_print_potimeb_abilities(isset($trial['abilities']) ? $trial['abilities'] : array(), $rootUrl);
	if (!empty($trial['shadow'])) {
		print "<p class='quest-note'>Shadow / already-killed status clears loot.</p>";
	}
}

/**
 * Render a full phase body (P2–P6 or P1 summary).
 * @param array $opts compact=true skips nested trial details for encounter cards
 */
function quest_print_potimeb_phase_body($phase, $rootUrl = null, $opts = array()) {
	$compact = !empty($opts['compact']);
	if (!empty($phase['summary'])) {
		print "<p>" . quest_potimeb_format_html($phase['summary'], $rootUrl) . "</p>";
	}
	if (!empty($phase['steps'])) {
		print "<ol class='quest-walkthrough-steps'>";
		foreach ($phase['steps'] as $step) {
			print "<li>" . quest_potimeb_format_html($step, $rootUrl) . "</li>";
		}
		print "</ol>";
	}

	if (!empty($phase['trials']) && !$compact) {
		foreach ($phase['trials'] as $trial) {
			print "<details class='quest-potimeb-trial' id=\"" . htmlspecialchars($trial['id']) . "\">";
			print "<summary>" . htmlspecialchars($trial['title']);
			if (!empty($trial['boss_id'])) {
				print " — " . quest_potimeb_npc_link_html((int)$trial['boss_id'], $rootUrl, isset($trial['boss_name']) ? $trial['boss_name'] : null);
			}
			print "</summary>";
			quest_print_potimeb_trial_body($trial, $rootUrl);
			print "</details>";
		}
	} elseif (!empty($phase['trials']) && $compact) {
		print "<ul class='quest-walkthrough-steps'>";
		foreach ($phase['trials'] as $trial) {
			print "<li>" . htmlspecialchars($trial['title']);
			if (!empty($trial['boss_id'])) {
				print ": " . quest_potimeb_npc_link_html((int)$trial['boss_id'], $rootUrl, isset($trial['boss_name']) ? $trial['boss_name'] : null);
			}
			print "</li>";
		}
		print "</ul>";
		print "<p class='quest-note'>Open the full guide for per-trial spawn chains and HP events.</p>";
	}

	if (!empty($phase['bosses'])) {
		print "<p><strong>Named</strong></p><ul class='quest-walkthrough-steps'>";
		foreach ($phase['bosses'] as $b) {
			print "<li>" . quest_potimeb_npc_link_html((int)$b['id'], $rootUrl, isset($b['name']) ? $b['name'] : null);
			if (!empty($b['wing'])) {
				print " <span class='quest-npc-meta'>(" . htmlspecialchars($b['wing']) . ")</span>";
			}
			print "</li>";
		}
		print "</ul>";
	}

	if (!empty($phase['trash']) && !$compact) {
		print "<p><strong>Trash by wing</strong></p><ul class='quest-walkthrough-steps'>";
		foreach ($phase['trash'] as $wing => $ids) {
			print "<li><strong>" . htmlspecialchars($wing) . ":</strong> " . quest_npc_id_list_html($ids, $rootUrl) . "</li>";
		}
		print "</ul>";
	}

	if (!empty($phase['hp_events'])) {
		print "<p><strong>Health events</strong></p><ul class='quest-walkthrough-steps'>";
		foreach ($phase['hp_events'] as $ev) {
			$prefix = isset($ev['pct']) ? htmlspecialchars($ev['pct'] . '%: ') : '';
			$body = quest_potimeb_format_html($ev['text'], $rootUrl);
			if (!empty($ev['npc_id'])) {
				print "<li>" . quest_potimeb_npc_link_html((int)$ev['npc_id'], $rootUrl) . " — " . $prefix . $body . "</li>";
			} else {
				print "<li>" . $prefix . $body . "</li>";
			}
		}
		print "</ul>";
	}

	if (!empty($phase['waves'])) {
		print "<p><strong>Waves</strong> (" . count($phase['waves']) . ")</p>";
		print "<ol class='quest-walkthrough-steps'>";
		foreach ($phase['waves'] as $w) {
			print "<li><strong>Wave " . (int)$w['num'] . " (" . htmlspecialchars($w['theme']) . "):</strong> ";
			print quest_npc_id_list_html($w['boss_ids'], $rootUrl);
			if (!empty($w['trash_ids']) && !$compact) {
				print "<br><span class='quest-npc-meta'>Trash: " . quest_npc_id_list_html($w['trash_ids'], $rootUrl) . "</span>";
			}
			if (!empty($w['note'])) {
				print "<br><span class='quest-note'>" . quest_potimeb_format_html($w['note'], $rootUrl) . "</span>";
			}
			print "</li>";
		}
		print "</ol>";
	}

	if (!empty($phase['gods'])) {
		foreach ($phase['gods'] as $god) {
			print "<details class='quest-potimeb-god'>";
			print "<summary>" . quest_potimeb_npc_link_html((int)$god['id'], $rootUrl, isset($god['name']) ? $god['name'] : null);
			if (!empty($god['name'])) {
				print " — " . htmlspecialchars($god['name']);
			}
			print "</summary>";
			if (!empty($god['trash_note'])) {
				print "<p>Trash unlock: " . quest_potimeb_format_html($god['trash_note'], $rootUrl);
				if (!empty($god['trash_ids'])) {
					print " (" . quest_npc_id_list_html($god['trash_ids'], $rootUrl) . ")";
				}
				print "</p>";
			}
			if (!empty($god['hp_events'])) {
				print "<ul class='quest-walkthrough-steps'>";
				foreach ($god['hp_events'] as $ev) {
					print "<li>" . htmlspecialchars($ev['pct'] . '%: ') . quest_potimeb_format_html($ev['text'], $rootUrl) . "</li>";
				}
				print "</ul>";
			}
			if (!empty($god['stat_ladder']) && !$compact) {
				print "<p><strong>Stat ladder</strong></p><ul class='quest-walkthrough-steps'>";
				foreach ($god['stat_ladder'] as $row) {
					$bits = array('state ' . $row['state']);
					foreach (array('mr', 'fr', 'cr', 'pr', 'dr', 'ac', 'atk', 'accuracy', 'min_hit', 'max_hit', 'special', 'note') as $k) {
						if (isset($row[$k]) && $row[$k] !== '') {
							$bits[] = $k . '=' . $row[$k];
						}
					}
					$line = implode(', ', $bits);
					if (!empty($row['phase_spell'])) {
						$line .= ', phase_spell=';
						print "<li>" . htmlspecialchars($line) . quest_potimeb_format_html($row['phase_spell'], $rootUrl) . "</li>";
					} else {
						print "<li>" . htmlspecialchars($line) . "</li>";
					}
				}
				print "</ul>";
			}
			if (!empty($god['notes'])) {
				print "<ul class='quest-walkthrough-steps'>";
				foreach ($god['notes'] as $n) {
					print "<li>" . quest_potimeb_format_html($n, $rootUrl) . "</li>";
				}
				print "</ul>";
			}
			print "</details>";
		}
	}

	if (!empty($phase['npcs'])) {
		print "<p><strong>NPCs</strong></p><ul class='quest-walkthrough-steps'>";
		foreach ($phase['npcs'] as $n) {
			$note = isset($n['note']) ? $n['note'] : '';
			print "<li>" . quest_potimeb_npc_link_html((int)$n['id'], $rootUrl, $note);
			if ($note !== '') {
				print " — " . quest_potimeb_format_html($note, $rootUrl);
			}
			print "</li>";
		}
		print "</ul>";
	}

	if (!empty($phase['stat_ladder']) && !$compact) {
		print "<p><strong>Quarm resist / AC states</strong></p><ul class='quest-walkthrough-steps'>";
		foreach ($phase['stat_ladder'] as $row) {
			$bits = array('state ' . $row['state']);
			foreach (array('mr', 'fr', 'cr', 'pr', 'dr', 'ac') as $k) {
				if (isset($row[$k])) {
					$bits[] = $k . '=' . $row[$k];
				}
			}
			print "<li>" . htmlspecialchars(implode(', ', $bits));
			if (!empty($row['phase_spell'])) {
				print "; phase: " . quest_potimeb_format_html($row['phase_spell'], $rootUrl);
			}
			print "</li>";
		}
		print "</ul>";
	}

	if (!empty($phase['abilities']) && !$compact) {
		quest_print_potimeb_abilities($phase['abilities'], $rootUrl);
	}

	if (!empty($phase['notes'])) {
		print "<ul class='quest-walkthrough-steps'>";
		foreach ($phase['notes'] as $n) {
			print "<li>" . quest_potimeb_format_html($n, $rootUrl) . "</li>";
		}
		print "</ul>";
	}

	if (!empty($phase['shadow'])) {
		print "<p class='quest-note'>Shadow / already-killed status may clear loot.</p>";
	}
}

/**
 * Print full Plane of Time B guide (TOC + entry + all phases).
 *
 * @param array $opts encounter_links map script basename => zones.php#encounter-N url
 */
function quest_print_potimeb_guide($db, $opts = array()) {
	global $root_url;
	if (!quest_ensure_potimeb_guide()) {
		print "<p>PotimeB guide data unavailable.</p>";
		return false;
	}
	$cat = potimeb_guide_catalog();
	$root = isset($opts['root_url']) ? $opts['root_url'] : $root_url;
	$encLinks = isset($opts['encounter_links']) ? $opts['encounter_links'] : array();

	print "<div class='quest-potimeb-guide'>";
	print "<p>" . htmlspecialchars($cat['summary']) . "</p>";

	print "<nav class='quest-potimeb-toc'><h4>Contents</h4><ol>";
	$entry = $cat['entry'];
	print "<li><a href=\"#entry\">" . htmlspecialchars($entry['title']) . "</a></li>";
	foreach ($cat['phases'] as $phase) {
		print "<li><a href=\"#" . htmlspecialchars($phase['id']) . "\">" . htmlspecialchars($phase['title']) . "</a>";
		if (!empty($phase['trials'])) {
			print "<ul>";
			foreach ($phase['trials'] as $trial) {
				print "<li><a href=\"#" . htmlspecialchars($trial['id']) . "\">" . htmlspecialchars($trial['title']) . "</a></li>";
			}
			print "</ul>";
		}
		print "</li>";
	}
	print "</ol></nav>";

	// Entry
	print "<section class='quest-potimeb-section' id='entry'>";
	print "<h3>" . htmlspecialchars($entry['title']) . "</h3>";
	print "<p><a href=\"" . htmlspecialchars($root) . "zone.php?name=potimea\">Plane of Time A</a>";
	print " → <a href=\"" . htmlspecialchars($root) . "zone.php?name=potimeb\">Plane of Time B</a>";
	print " · <a href=\"" . htmlspecialchars($root) . "quests/zones.php?aZone=potimeb\">Quest encounters</a></p>";
	if (!empty($entry['requirements'])) {
		print "<p><strong>Requirements</strong></p><ul class='quest-walkthrough-steps'>";
		foreach ($entry['requirements'] as $r) {
			print "<li>" . quest_potimeb_format_html($r, $root) . "</li>";
		}
		print "</ul>";
	}
	if (!empty($entry['steps'])) {
		print "<ol class='quest-walkthrough-steps'>";
		foreach ($entry['steps'] as $s) {
			print "<li>" . quest_potimeb_format_html($s, $root) . "</li>";
		}
		print "</ol>";
	}
	if (!empty($entry['dials'])) {
		print "<p><strong>Dial doors (potimea)</strong></p><ul class='quest-walkthrough-steps'>";
		foreach ($entry['dials'] as $d) {
			print "<li>Door " . (int)$d['door'] . " → Trial " . (int)$d['trial'] . " "
				. htmlspecialchars($d['name']) . " @ " . htmlspecialchars($d['loc']) . "</li>";
		}
		print "</ul>";
	}
	if (!empty($entry['caps'])) {
		print "<p><strong>Region caps</strong></p><ul class='quest-walkthrough-steps'>";
		foreach ($entry['caps'] as $k => $v) {
			print "<li>" . htmlspecialchars("$k: $v") . "</li>";
		}
		print "</ul>";
	}
	if (!empty($entry['phase_locs'])) {
		print "<p><strong>Later-phase landings</strong></p><ul class='quest-walkthrough-steps'>";
		foreach ($entry['phase_locs'] as $k => $v) {
			print "<li>" . htmlspecialchars("$k: $v") . "</li>";
		}
		print "</ul>";
	}
	if (!empty($entry['timers'])) {
		print "<p><strong>Timers / extensions</strong></p><ul class='quest-walkthrough-steps'>";
		foreach ($entry['timers'] as $k => $v) {
			print "<li>" . htmlspecialchars("$k: $v") . "</li>";
		}
		print "</ul>";
	}
	if (!empty($entry['notes'])) {
		print "<ul class='quest-walkthrough-steps'>";
		foreach ($entry['notes'] as $n) {
			print "<li>" . quest_potimeb_format_html($n, $root) . "</li>";
		}
		print "</ul>";
	}
	print "</section>";

	foreach ($cat['phases'] as $phase) {
		print "<section class='quest-potimeb-section' id=\"" . htmlspecialchars($phase['id']) . "\">";
		print "<h3>" . htmlspecialchars($phase['title']) . "</h3>";
		$sf = isset($phase['script_file']) ? basename($phase['script_file']) : '';
		$linkKey = $sf !== '' ? strtolower(basename($sf, '.lua')) : '';
		if ($linkKey !== '' && isset($encLinks[$linkKey])) {
			print "<p class='quest-note'><a href=\"" . htmlspecialchars($encLinks[$linkKey]) . "\">Encounter card</a></p>";
		} elseif (!empty($phase['trials'])) {
			$bits = array();
			foreach ($phase['trials'] as $trial) {
				$tk = strtolower($trial['id']);
				if (isset($encLinks[$tk])) {
					$bits[] = '<a href="' . htmlspecialchars($encLinks[$tk]) . '">' . htmlspecialchars($trial['title']) . '</a>';
				}
			}
			if ($bits) {
				print "<p class='quest-note'>Encounter cards: " . implode(' · ', $bits) . "</p>";
			}
		}
		quest_print_potimeb_phase_body($phase, $root, array('compact' => false));
		print "</section>";
	}

	print "</div>";
	return true;
}

/**
 * Print numbered "How it runs" walkthrough when synthesizer finds steps.
 * PotimeB Phase*.lua encounters use the structured catalog instead.
 */
function quest_print_encounter_walkthrough($db, $encounterId) {
	global $tbquestencounter, $root_url;
	$encounterId = (int)$encounterId;
	if ($encounterId > 0 && quest_encounter_tables_ready($db) && quest_ensure_potimeb_guide()) {
		$scriptFile = '';
		$eres = mysqli_query($db, "SELECT script_file FROM $tbquestencounter WHERE id=$encounterId LIMIT 1");
		if ($eres && ($er = mysqli_fetch_assoc($eres))) {
			$scriptFile = isset($er['script_file']) ? $er['script_file'] : '';
		}
		if ($eres) {
			mysqli_free_result($eres);
		}
		if ($scriptFile !== '' && potimeb_guide_section_for_script($scriptFile)) {
			return quest_print_potimeb_phase_walkthrough($db, $scriptFile, array(
				'root_url' => $root_url,
				'guide_url' => $root_url . 'zone.php?name=potimeb',
			));
		}
	}

	$steps = quest_synthesize_encounter_walkthrough($db, $encounterId);
	if (count($steps) === 0) {
		return false;
	}
	print "<div class='quest-encounter-walkthrough'>";
	print "<h5>How it runs</h5>";
	print "<ol class='quest-walkthrough-steps'>";
	foreach ($steps as $html) {
		print "<li>$html</li>";
	}
	print "</ol></div>";
	return true;
}

/**
 * Death-location spawns (confidence death_location): scripted spawns at the trigger NPC's
 * death position. The exact position is not stored, so they are listed, not mapped.
 */
function quest_print_encounter_death_location_spawns($db, $encounterId) {
	global $tbquestscriptedge, $root_url;
	$encounterId = (int)$encounterId;
	if ($encounterId <= 0 || empty($tbquestscriptedge)) {
		return false;
	}
	$res = mysqli_query($db, "SELECT from_npc_id, to_npc_id, COUNT(*) AS c FROM $tbquestscriptedge
		WHERE encounter_id=$encounterId AND confidence='death_location'
		GROUP BY from_npc_id, to_npc_id ORDER BY from_npc_id, to_npc_id LIMIT 128");
	if (!$res) {
		return false;
	}
	$byFrom = array();
	while ($r = mysqli_fetch_assoc($res)) {
		$byFrom[(int)$r['from_npc_id']][] = array('to' => (int)$r['to_npc_id'], 'c' => (int)$r['c']);
	}
	mysqli_free_result($res);
	if (count($byFrom) === 0) {
		return false;
	}
	print "<div class='quest-encounter-death-location'>";
	print "<p class='quest-note'>Spawns at the trigger NPC's death location. The exact position is not stored, so these are listed here and not placed on the map.</p>";
	print "<ul class='quest-npc-list'>";
	foreach ($byFrom as $fromId => $items) {
		$total = 0;
		foreach ($items as $it) {
			$total += $it['c'];
		}
		print "<li>When " . quest_npc_link_html($fromId, $root_url) . " dies: <strong>$total</strong> spawns";
		print "<ul>";
		foreach ($items as $it) {
			$times = $it['c'] > 1 ? ' x' . $it['c'] : '';
			print "<li>" . quest_npc_link_html($it['to'], $root_url) . $times . "</li>";
		}
		print "</ul></li>";
	}
	print "</ul></div>";
	return true;
}

/** Human-readable one-line summary for a script edge. */
function quest_script_edge_summary($edge) {
	$trig = $edge['trigger_kind'];
	$detail = $edge['trigger_detail'];
	$kind = $edge['edge_kind'];
	$conf = isset($edge['confidence']) ? $edge['confidence'] : '';
	$to = isset($edge['to_npc_id']) ? (int)$edge['to_npc_id'] : 0;
	$parts = array();
	if ($trig === 'death' && $kind === 'signal') {
		$parts[] = 'On death signals';
	} elseif ($trig === 'trade' && $kind === 'signal') {
		$parts[] = 'On turn-in signals';
	} elseif ($trig === 'waypoint_arrive' && $kind === 'signal') {
		$parts[] = 'On waypoint signals';
	} elseif ($trig === 'waypoint_depart' && $kind === 'signal') {
		$parts[] = 'On waypoint depart signals';
	} elseif ($kind === 'timer_set') {
		$parts[] = 'Sets timer';
	} elseif ($kind === 'spawn_condition') {
		$parts[] = 'Toggles spawn condition';
	} elseif ($kind === 'depop_all') {
		$parts[] = 'Depops';
	} elseif (($kind === 'spawn2' || $kind === 'unique_spawn') && $trig === 'timer') {
		$may = ($conf === 'table_field' || $conf === 'choose_random') ? 'May spawn in waves' : 'Spawns on timer';
		$parts[] = $may;
	} elseif ($kind === 'spawn2' || $kind === 'unique_spawn') {
		$parts[] = ($conf === 'table_field' || $conf === 'choose_random') ? 'May spawn' : 'Spawns';
	} elseif ($kind === 'signal') {
		$parts[] = 'Signals';
	} else {
		$parts[] = htmlspecialchars($kind);
	}
	$line = implode(' ', $parts);
	if ($detail !== '' && $detail !== $trig) {
		$line .= ' (' . htmlspecialchars($detail) . ')';
	}
	return $line;
}

/**
 * Print encounter banner + flow + wave-pool reverse links for an NPC quest page.
 */
function quest_print_npc_encounter_section($db, $npcId, $zoneShort) {
	global $tbquestencounter, $tbquestencountermember, $tbquestscriptedge, $root_url;

	if (!quest_encounter_tables_ready($db)) {
		return;
	}
	$npcId = (int)$npcId;
	$encs = quest_npc_encounters($db, $npcId, $zoneShort);
	if (count($encs) === 0) {
		// Reverse: appears in wave pool
		$waveQ = "SELECT DISTINCT e.id, e.display_name, e.encounter_key, e.zone_short, se.confidence
			FROM $tbquestscriptedge se
			JOIN $tbquestencounter e ON e.id = se.encounter_id
			WHERE se.to_npc_id=$npcId
			AND se.trigger_kind='timer'
			AND se.confidence IN ('table_field','choose_random')";
		if ($zoneShort !== '') {
			$waveQ .= " AND se.zone_short='" . addslashes($zoneShort) . "'";
		}
		$waveQ .= " ORDER BY e.display_name LIMIT 20";
		$wres = mysqli_query($db, $waveQ);
		if ($wres && mysqli_num_rows($wres) > 0) {
			print "<div class='quest-encounter-banner'><p><strong>May appear in wave pool for:</strong> ";
			$bits = array();
			while ($w = mysqli_fetch_assoc($wres)) {
				$bits[] = '<a href="' . htmlspecialchars($root_url) . 'quests/zones.php?aZone=' . rawurlencode($w['zone_short']) . '#encounter-' . (int)$w['id'] . '">'
					. htmlspecialchars($w['display_name']) . '</a>';
			}
			print implode(', ', $bits) . "</p></div>";
			mysqli_free_result($wres);
		} elseif ($wres) {
			mysqli_free_result($wres);
		}
		return;
	}

	foreach ($encs as $enc) {
		$eid = (int)$enc['id'];
		$role = htmlspecialchars(quest_role_label($enc['role']));
		$name = htmlspecialchars($enc['display_name']);
		$zoneLink = htmlspecialchars($root_url) . 'quests/zones.php?aZone=' . rawurlencode($enc['zone_short']) . '#encounter-' . $eid;
		print "<div class='quest-encounter-banner'>";
		print "<p><strong>Part of <a href=\"$zoneLink\">$name</a></strong>";
		if ($enc['role'] !== '' && $enc['role'] !== 'member') {
			print " <span class='quest-npc-meta'>($role)</span>";
		}
		print "</p>";

		// Sibling chips (skip pure wave_type)
		$sib = mysqli_query($db, "SELECT m.npc_id, m.role, n.name AS npc_db_name FROM $tbquestencountermember m
			LEFT JOIN npc_types n ON n.id = m.npc_id
			WHERE m.encounter_id=$eid AND m.role NOT IN ('wave_type')
			ORDER BY FIELD(m.role,'town','escort','rooted','partner','boss','governor','member'), m.npc_id
			LIMIT 24");
		$chipRows = array();
		while ($sib && ($s = mysqli_fetch_assoc($sib))) {
			$sid = (int)$s['npc_id'];
			// Hide controller rows whose DB name reads blank (e.g. "_") and script controllers.
			if ($s['npc_db_name'] !== null && quest_npc_name_is_blank($s['npc_db_name'])) {
				continue;
			}
			if ($s['role'] === 'governor') {
				continue;
			}
			$chipRows[] = array(
				'npc_id' => $sid,
				'role' => $s['role'],
				'label' => $s['npc_db_name'] ? trim(ReadableNpcName($s['npc_db_name'])) : ('NPC ' . $sid),
			);
		}
		$chips = array();
		foreach (quest_group_roster_rows($chipRows) as $cr) {
			$chip = quest_npc_link_html((int)$cr['npc_id'], $root_url);
			if ($cr['count'] > 1) {
				$chip .= ' <span class="quest-npc-meta">&times;' . (int)$cr['count'] . '</span>';
			}
			$chip .= ' <span class="quest-npc-meta">(' . htmlspecialchars(quest_role_label($cr['role'])) . ')</span>';
			$chips[] = $chip;
		}
		if (count($chips) > 0) {
			print "<p class='quest-encounter-siblings'>" . implode(' · ', $chips) . "</p>";
		}
		if ($sib) {
			mysqli_free_result($sib);
		}

		// Encounter flow bullets (deduped summaries)
		$edges = mysqli_query($db, "SELECT * FROM $tbquestscriptedge
			WHERE encounter_id=$eid
			AND (
				(from_npc_id=$npcId)
				OR (to_npc_id=$npcId AND edge_kind IN ('spawn2','unique_spawn','signal'))
				OR (trigger_kind='timer' AND edge_kind IN ('spawn2','unique_spawn') AND confidence IN ('table_field','choose_random') AND from_npc_id IN (
					SELECT npc_id FROM $tbquestencountermember WHERE encounter_id=$eid AND role='governor'
				) AND $npcId IN (SELECT npc_id FROM $tbquestencountermember WHERE encounter_id=$eid AND role IN ('governor','rooted','escort','town')))
			)
			ORDER BY line_no, id
			LIMIT 80");
		$bullets = array();
		$seen = array();
		if ($edges) {
			while ($e = mysqli_fetch_assoc($edges)) {
				$sum = quest_script_edge_summary($e);
				$toId = (int)$e['to_npc_id'];
				$extra = '';
				if ($toId > 0 && ($e['edge_kind'] === 'signal' || $e['edge_kind'] === 'spawn2' || $e['edge_kind'] === 'unique_spawn' || $e['edge_kind'] === 'depop_all')) {
					$extra = ' ' . quest_npc_link_html($toId, $root_url);
					if ($e['confidence'] === 'table_field' || $e['confidence'] === 'choose_random') {
						$extra .= ' <span class="quest-npc-meta">(candidate)</span>';
					}
				}
				$key = $sum . '|' . $toId . '|' . $e['trigger_detail'];
				if (isset($seen[$key])) {
					continue;
				}
				// Collapse many identical wave candidates into one bullet
				if ($e['trigger_kind'] === 'timer' && ($e['confidence'] === 'table_field' || $e['confidence'] === 'choose_random')) {
					$waveKey = 'wave|' . $e['encounter_id'];
					if (isset($seen[$waveKey])) {
						continue;
					}
					$seen[$waveKey] = true;
					$cntRes = mysqli_query($db, "SELECT COUNT(DISTINCT to_npc_id) AS c FROM $tbquestscriptedge
						WHERE encounter_id=$eid AND trigger_kind='timer' AND confidence IN ('table_field','choose_random')");
					$cnt = 0;
					if ($cntRes && ($cr = mysqli_fetch_assoc($cntRes))) {
						$cnt = (int)$cr['c'];
					}
					if ($cntRes) {
						mysqli_free_result($cntRes);
					}
					$waveSummary = quest_wave_compact_summary($db, $eid);
					$bullets[] = 'Timer waves draw from <strong>' . $cnt . '</strong> NPC type' . ($cnt === 1 ? '' : 's')
						. ($waveSummary !== '' ? ' (' . $waveSummary . ')' : '') . ' (see the zone encounter list)';
					continue;
				}
				$seen[$key] = true;
				$bullets[] = $sum . $extra;
			}
			mysqli_free_result($edges);
		}
		quest_print_encounter_walkthrough($db, $eid);

		if (count($bullets) > 0) {
			print "<details class='quest-encounter-flow-details'><summary>Script flow details</summary>";
			print "<ul class='quest-encounter-flow'>";
			foreach ($bullets as $b) {
				print "<li>$b</li>";
			}
			print "</ul></details>";
		}
		print "</div>";
	}
}

/**
 * Event co-spawns (trade etc.): roster with counts, coords, move_to, script depop.
 */
function quest_print_npc_event_spawns($db, $npcId, $zoneShort = '') {
	global $AllowQuestsNPC, $tbquestspawn, $tbquestmoveto, $tbquestnpctimer, $root_url;

	if (empty($AllowQuestsNPC) || empty($tbquestspawn)) {
		return;
	}
	$res = @mysqli_query($db, "SHOW TABLES LIKE '" . addslashes($tbquestspawn) . "'");
	if (!$res || mysqli_num_rows($res) === 0) {
		if ($res) {
			mysqli_free_result($res);
		}
		return;
	}
	mysqli_free_result($res);

	$npcId = (int)$npcId;
	$zoneClause = '';
	if ($zoneShort !== '') {
		$zoneClause = " AND zone_short='" . addslashes($zoneShort) . "'";
	}

	// Reverse: this NPC is spawned by a trade/event source.
	$srcQ = "SELECT DISTINCT source_npc_id, zone_short, event_kind
		FROM $tbquestspawn
		WHERE npc_id=$npcId AND source_npc_id > 0
		$zoneClause
		ORDER BY zone_short, source_npc_id
		LIMIT 20";
	$srcRes = mysqli_query($db, $srcQ);
	$sources = array();
	if ($srcRes) {
		while ($row = mysqli_fetch_assoc($srcRes)) {
			$sources[] = $row;
		}
		mysqli_free_result($srcRes);
	}

	if (count($sources) > 0) {
		print "<div class='list-wrapper'><p><strong>Appears from:</strong></p><ul>";
		foreach ($sources as $row) {
			$src = (int)$row['source_npc_id'];
			$kind = htmlspecialchars($row['event_kind'] ? $row['event_kind'] : 'event');
			$zone = htmlspecialchars($row['zone_short']);
			$label = ($kind === 'trade') ? 'turn-in' : $kind;
			print "<li>" . quest_npc_link_html($src, $root_url) . " $label"
				. ($zoneShort === '' ? " ($zone)" : '')
				. "</li>";
		}
		print "</ul></div>";
	}

	// Forward: this NPC's trades spawn others, OR show full event group when this NPC is a co-spawn.
	$eventSources = array();
	if (count($sources) > 0) {
		foreach ($sources as $row) {
			$eventSources[(int)$row['source_npc_id']] = $row['event_kind'];
		}
	} else {
		// As the trading NPC: sources that spawn from this id
		$fwd = mysqli_query($db, "SELECT DISTINCT source_npc_id, event_kind FROM $tbquestspawn
			WHERE source_npc_id=$npcId $zoneClause LIMIT 5");
		if ($fwd && mysqli_num_rows($fwd) > 0) {
			while ($row = mysqli_fetch_assoc($fwd)) {
				$eventSources[(int)$row['source_npc_id']] = $row['event_kind'];
			}
		}
		if ($fwd) {
			mysqli_free_result($fwd);
		}
	}
	if (count($eventSources) === 0) {
		return;
	}

	$srcList = implode(',', array_map('intval', array_keys($eventSources)));
	$spawnQ = "SELECT npc_id, x, y, z, call_kind, source_npc_id, event_kind, script_file, line_no
		FROM $tbquestspawn
		WHERE source_npc_id IN ($srcList)
		$zoneClause
		ORDER BY source_npc_id, npc_id, line_no
		LIMIT 256";
	$spawnRes = mysqli_query($db, $spawnQ);
	if (!$spawnRes || mysqli_num_rows($spawnRes) === 0) {
		if ($spawnRes) {
			mysqli_free_result($spawnRes);
		}
		return;
	}

	// Group by source then npc_id
	$bySource = array();
	while ($row = mysqli_fetch_assoc($spawnRes)) {
		$sid = (int)$row['source_npc_id'];
		$nid = (int)$row['npc_id'];
		if (!isset($bySource[$sid])) {
			$bySource[$sid] = array();
		}
		if (!isset($bySource[$sid][$nid])) {
			$bySource[$sid][$nid] = array(
				'call_kind' => $row['call_kind'],
				'event_kind' => $row['event_kind'],
				'coords' => array(),
			);
		}
		$bySource[$sid][$nid]['coords'][] = array(
			'x' => ($row['x'] === null || $row['x'] === '') ? null : (float)$row['x'],
			'y' => ($row['y'] === null || $row['y'] === '') ? null : (float)$row['y'],
			'z' => ($row['z'] === null || $row['z'] === '') ? null : (float)$row['z'],
		);
	}
	mysqli_free_result($spawnRes);

	$hasMoveTable = false;
	if (!empty($tbquestmoveto)) {
		$mr = @mysqli_query($db, "SHOW TABLES LIKE '" . addslashes($tbquestmoveto) . "'");
		$hasMoveTable = ($mr && mysqli_num_rows($mr) > 0);
		if ($mr) {
			mysqli_free_result($mr);
		}
	}
	$hasTimerTable = false;
	if (!empty($tbquestnpctimer)) {
		$tr = @mysqli_query($db, "SHOW TABLES LIKE '" . addslashes($tbquestnpctimer) . "'");
		$hasTimerTable = ($tr && mysqli_num_rows($tr) > 0);
		if ($tr) {
			mysqli_free_result($tr);
		}
	}

	foreach ($bySource as $sid => $npcs) {
		$ek = isset($eventSources[$sid]) ? $eventSources[$sid] : 'event';
		$label = ($ek === 'trade') ? 'turn-in' : $ek;
		print "<div class='list-wrapper'><p><strong>Event spawns</strong> (from " . quest_npc_link_html($sid, $root_url) . " $label):</p><ul>";
		foreach ($npcs as $nid => $info) {
			$count = count($info['coords']);
			$ck = htmlspecialchars($info['call_kind'] ? $info['call_kind'] : 'spawn');
			$coordBits = array();
			$anyLiteral = false;
			foreach ($info['coords'] as $c) {
				if ($c['x'] === null || $c['x'] === '' || !isset($c['x'])) {
					continue;
				}
				$anyLiteral = true;
				$coordBits[] = '(' . round($c['y']) . ', ' . round($c['x']) . ', ' . round($c['z']) . ')';
			}
			$coordBits = array_unique($coordBits);
			print "<li>" . quest_npc_link_html($nid, $root_url) . " ×$count ($ck)";
			if ($anyLiteral && count($coordBits) > 0) {
				print " at " . htmlspecialchars(implode('; ', $coordBits));
			} else {
				print " (dynamic location)";
			}

			if ($hasMoveTable) {
				$zq = ($zoneShort !== '') ? " AND zone_short='" . addslashes($zoneShort) . "'" : '';
				$mres = mysqli_query($db, "SELECT x, y, z, choose_group FROM $tbquestmoveto
					WHERE npc_id=$nid $zq ORDER BY choose_group, id LIMIT 32");
				if ($mres && mysqli_num_rows($mres) > 0) {
					$byGroup = array();
					while ($m = mysqli_fetch_assoc($mres)) {
						$g = (int)$m['choose_group'];
						$bit = '(' . round((float)$m['y']) . ', ' . round((float)$m['x']) . ', ' . round((float)$m['z']) . ')';
						if (!isset($byGroup[$g])) {
							$byGroup[$g] = array();
						}
						$byGroup[$g][] = $bit;
					}
					$moveParts = array();
					foreach ($byGroup as $g => $bits) {
						$bits = array_unique($bits);
						if ($g > 0 && count($bits) > 1) {
							$moveParts[] = implode(' or ', $bits);
						} else {
							$moveParts = array_merge($moveParts, $bits);
						}
					}
					if (count($moveParts) > 0) {
						print "; moves to " . htmlspecialchars(implode('; ', $moveParts));
					}
				}
				if ($mres) {
					mysqli_free_result($mres);
				}
			}

			if ($hasTimerTable) {
				$zq = ($zoneShort !== '') ? " AND zone_short='" . addslashes($zoneShort) . "'" : '';
				$tres = mysqli_query($db, "SELECT duration_ms FROM $tbquestnpctimer
					WHERE npc_id=$nid AND timer_name='depop' $zq
					ORDER BY duration_ms LIMIT 1");
				if ($tres && ($trow = mysqli_fetch_assoc($tres))) {
					$sec = (int)round(((int)$trow['duration_ms']) / 1000);
					print "; script depop " . htmlspecialchars(translate_time($sec));
				}
				if ($tres) {
					mysqli_free_result($tres);
				}
			}

			print "</li>";
		}
		print "</ul></div>";
	}
}

function quest_print_npc_death_spawns($db, $npcId, $zoneShort = '') {
	global $AllowQuestsNPC, $tbquestdeathspawn, $root_url, $hide_npc_id;

	if (empty($AllowQuestsNPC)) {
		return;
	}
	if (!quest_death_spawn_table_ready($db)) {
		return;
	}
	$npcId = (int)$npcId;
	$zoneClause = '';
	if ($zoneShort !== '') {
		$zoneClause = " AND zone_short='" . addslashes($zoneShort) . "'";
	}
	$hideClause = '';
	if (!empty($hide_npc_id)) {
		$ids = implode(',', array_map('intval', $hide_npc_id));
		$hideClause = " AND source_npc_id NOT IN ($ids) AND spawned_npc_id NOT IN ($ids)";
	}

	$appears = mysqli_query($db, "SELECT DISTINCT source_npc_id, zone_short, call_kind, event_kind
		FROM $tbquestdeathspawn
		WHERE spawned_npc_id=$npcId
		$zoneClause
		$hideClause
		ORDER BY zone_short, source_npc_id
		LIMIT 100");
	if ($appears && mysqli_num_rows($appears) > 0) {
		print "<div class='list-wrapper'><p><strong>Appears when:</strong></p><ul>";
		while ($row = mysqli_fetch_assoc($appears)) {
			$src = (int)$row['source_npc_id'];
			$kind = htmlspecialchars($row['call_kind'] ? $row['call_kind'] : 'spawn');
			$zone = htmlspecialchars($row['zone_short']);
			print "<li>" . quest_npc_link_html($src, $root_url) . " dies ($kind"
				. ($zoneShort === '' ? ", $zone" : '')
				. ")</li>";
		}
		print "</ul></div>";
		mysqli_free_result($appears);
	} elseif ($appears) {
		mysqli_free_result($appears);
	}

	$spawns = mysqli_query($db, "SELECT DISTINCT spawned_npc_id, zone_short, call_kind, event_kind
		FROM $tbquestdeathspawn
		WHERE source_npc_id=$npcId
		$zoneClause
		$hideClause
		ORDER BY zone_short, spawned_npc_id
		LIMIT 100");
	if ($spawns && mysqli_num_rows($spawns) > 0) {
		print "<div class='list-wrapper'><p><strong>On death spawns:</strong></p><ul>";
		while ($row = mysqli_fetch_assoc($spawns)) {
			$dst = (int)$row['spawned_npc_id'];
			$kind = htmlspecialchars($row['call_kind'] ? $row['call_kind'] : 'spawn');
			$zone = htmlspecialchars($row['zone_short']);
			print "<li>" . quest_npc_link_html($dst, $root_url) . " ($kind"
				. ($zoneShort === '' ? ", $zone" : '')
				. ")</li>";
		}
		print "</ul></div>";
		mysqli_free_result($spawns);
	} elseif ($spawns) {
		mysqli_free_result($spawns);
	}
}

/**
 * Zone-page death→spawn summary: group quest_death_spawn by source, classify
 * event vs PH-farm noise, and de-dupe sources already covered by encounter cards.
 *
 * @return array{
 *   skip_reason:?string,
 *   event_groups:array,
 *   ph_farms:array,
 *   participant_npc_ids:array<int,true>,
 *   map_points:array
 * }
 */
function quest_fetch_zone_death_spawn_groups($db, $zoneShort) {
	global $tbquestdeathspawn, $tbquestencounter, $tbquestencountermember, $hide_npc_id;

	$empty = array(
		'skip_reason' => null,
		'event_groups' => array(),
		'ph_farms' => array(),
		'participant_npc_ids' => array(),
		'map_points' => array(),
	);
	$zoneShort = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zoneShort);
	if ($zoneShort === '' || !quest_death_spawn_table_ready($db)) {
		return $empty;
	}
	if (strtolower($zoneShort) === 'potimeb') {
		$empty['skip_reason'] = 'potimeb';
		return $empty;
	}

	$hideClause = '';
	if (!empty($hide_npc_id)) {
		$ids = implode(',', array_map('intval', $hide_npc_id));
		$hideClause = " AND source_npc_id NOT IN ($ids) AND spawned_npc_id NOT IN ($ids)";
	}

	$res = mysqli_query($db, "SELECT source_npc_id, spawned_npc_id, call_kind, event_kind,
			x, y, z, heading, script_file, line_no
		FROM $tbquestdeathspawn
		WHERE zone_short='" . addslashes($zoneShort) . "'
		$hideClause
		ORDER BY source_npc_id, spawned_npc_id, line_no, id");
	if (!$res) {
		return $empty;
	}

	$bySource = array(); // source => group
	while ($row = mysqli_fetch_assoc($res)) {
		$src = (int)$row['source_npc_id'];
		$dst = (int)$row['spawned_npc_id'];
		if ($src <= 0 || $dst <= 0) {
			continue;
		}
		if (!isset($bySource[$src])) {
			$bySource[$src] = array(
				'source_npc_id' => $src,
				'spawns' => array(), // spawned_id => count
				'edge_count' => 0,
				'script_files' => array(),
				'coords' => array(),
			);
		}
		if (!isset($bySource[$src]['spawns'][$dst])) {
			$bySource[$src]['spawns'][$dst] = 0;
		}
		$bySource[$src]['spawns'][$dst]++;
		$bySource[$src]['edge_count']++;
		if (!empty($row['script_file'])) {
			$bySource[$src]['script_files'][$row['script_file']] = true;
		}
		if ($row['x'] !== null && $row['y'] !== null && is_numeric($row['x']) && is_numeric($row['y'])) {
			$bySource[$src]['coords'][] = array(
				'npc_id' => $dst,
				'x' => (float)$row['x'],
				'y' => (float)$row['y'],
				'z' => ($row['z'] !== null && is_numeric($row['z'])) ? (float)$row['z'] : 0.0,
			);
		}
	}
	mysqli_free_result($res);
	if (count($bySource) === 0) {
		return $empty;
	}

	// Encounter de-dupe: sources already non-wave members of a zone encounter are omitted
	// (their death chains appear in encounter walkthroughs).
	$encounterSources = array();
	if (quest_encounter_tables_ready($db) && !empty($tbquestencounter) && !empty($tbquestencountermember)) {
		$mres = mysqli_query($db, "SELECT DISTINCT m.npc_id
			FROM $tbquestencountermember m
			JOIN $tbquestencounter e ON e.id = m.encounter_id
			WHERE e.zone_short='" . addslashes($zoneShort) . "'
			AND m.role <> 'wave_type'");
		while ($mres && ($mr = mysqli_fetch_assoc($mres))) {
			$encounterSources[(int)$mr['npc_id']] = true;
		}
		if ($mres) {
			mysqli_free_result($mres);
		}
	}

	// PH-farm detection: spawned-type signature with ≥5 sources and ≤2 distinct spawn types
	// across that source set. Bucket key = sorted spawn-id list per source when the zone-wide
	// set of sources sharing an identical spawn-id set is large.
	$sigToSources = array(); // sig => [source_id, ...]
	foreach ($bySource as $src => $g) {
		$spawnIds = array_keys($g['spawns']);
		sort($spawnIds, SORT_NUMERIC);
		$sig = implode(',', $spawnIds);
		if (!isset($sigToSources[$sig])) {
			$sigToSources[$sig] = array();
		}
		$sigToSources[$sig][] = $src;
	}
	$phFarmSource = array(); // source_id => sig
	$phFarms = array();
	foreach ($sigToSources as $sig => $sources) {
		$spawnIds = ($sig === '') ? array() : array_map('intval', explode(',', $sig));
		if (count($sources) >= 5 && count($spawnIds) >= 1 && count($spawnIds) <= 2) {
			$phFarms[] = array(
				'kind' => 'ph_farm',
				'spawned_npc_ids' => $spawnIds,
				'source_npc_ids' => $sources,
				'source_count' => count($sources),
			);
			foreach ($sources as $sid) {
				$phFarmSource[(int)$sid] = $sig;
			}
		}
	}

	$eventGroups = array();
	$participants = array();
	$mapPoints = array();
	$mapSeen = array();
	foreach ($bySource as $src => $g) {
		$src = (int)$src;
		if (isset($encounterSources[$src])) {
			continue;
		}
		if (isset($phFarmSource[$src])) {
			continue;
		}
		$distinct = count($g['spawns']);
		$maxSame = 0;
		foreach ($g['spawns'] as $cnt) {
			if ($cnt > $maxSame) {
				$maxSame = $cnt;
			}
		}
		// Event-quality (≥2 types or ≥2 of same) always kept; remaining non-farm singles
		// still listed so sparse zones like hateplane surface Maestro→Hand chains.
		$g['kind'] = ($distinct >= 2 || $maxSame >= 2 || $g['edge_count'] >= 2) ? 'event' : 'single';
		$g['script_files'] = array_keys($g['script_files']);
		$eventGroups[] = $g;
		$participants[$src] = true;
		foreach ($g['spawns'] as $dst => $_c) {
			$participants[(int)$dst] = true;
		}
		if (function_exists('map_quest_spawn_point') && function_exists('map_quest_points_push')) {
			foreach ($g['coords'] as $c) {
				$pt = map_quest_spawn_point(
					(int)$c['npc_id'],
					$c['x'],
					$c['y'],
					$c['z'],
					$zoneShort,
					'cosspawn',
					true
				);
				if ($pt) {
					map_quest_points_push($mapPoints, $mapSeen, $pt);
				}
			}
		}
	}

	// Stable order: multi-spawn events first, then by source id.
	usort($eventGroups, function ($a, $b) {
		$ae = ($a['kind'] === 'event') ? 0 : 1;
		$be = ($b['kind'] === 'event') ? 0 : 1;
		if ($ae !== $be) {
			return $ae - $be;
		}
		if ($b['edge_count'] !== $a['edge_count']) {
			return $b['edge_count'] - $a['edge_count'];
		}
		return $a['source_npc_id'] - $b['source_npc_id'];
	});

	return array(
		'skip_reason' => null,
		'event_groups' => $eventGroups,
		'ph_farms' => $phFarms,
		'participant_npc_ids' => $participants,
		'map_points' => $mapPoints,
	);
}

/**
 * NPC ids from filtered death-spawn groups suitable for widening the zone NPC list.
 * @return array<int>
 */
function quest_zone_death_spawn_list_npc_ids($deathGroups) {
	if (!is_array($deathGroups) || empty($deathGroups['participant_npc_ids'])) {
		return array();
	}
	$ids = array_map('intval', array_keys($deathGroups['participant_npc_ids']));
	$ids = array_values(array_filter($ids, function ($id) {
		return $id > 0;
	}));
	sort($ids, SORT_NUMERIC);
	return $ids;
}

/**
 * Render zone-page Death spawn events section (filtered classic quest_death_spawn).
 * Returns true when anything was printed.
 */
function quest_print_zone_death_spawns($db, $zoneShort, $deathGroups = null, $opts = array()) {
	global $root_url;

	$zoneShort = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$zoneShort);
	if ($zoneShort === '') {
		return false;
	}
	if ($deathGroups === null) {
		$deathGroups = quest_fetch_zone_death_spawn_groups($db, $zoneShort);
	}
	if (!is_array($deathGroups)) {
		return false;
	}

	if (!empty($deathGroups['skip_reason']) && $deathGroups['skip_reason'] === 'potimeb') {
		print "<div class='quest-death-spawn-section' id='death-spawns'>";
		print "<h4>Death spawn events</h4>";
		print "<p class='quest-note'>Plane of Time B death/spawn chains are covered by the "
			. "<a href=\"" . htmlspecialchars($root_url) . "zone.php?name=potimeb#raid-guide\">raid guide</a> "
			. "and phase encounter cards — not listed raw here.</p>";
		print "</div>";
		return true;
	}

	$events = isset($deathGroups['event_groups']) ? $deathGroups['event_groups'] : array();
	$farms = isset($deathGroups['ph_farms']) ? $deathGroups['ph_farms'] : array();
	if (count($events) === 0 && count($farms) === 0) {
		return false;
	}

	print "<div class='quest-death-spawn-section' id='death-spawns'>";
	print "<h4>Death spawn events</h4>";
	print "<p class='quest-note'>Classic script death→spawn edges (flagging warders, named chains). "
		. "PH-style many→few farms are collapsed below when present.</p>";

	if (count($events) > 0) {
		print "<ul class='quest-npc-list quest-death-spawn-list'>";
		foreach ($events as $g) {
			$src = (int)$g['source_npc_id'];
			$srcLabel = GetFieldByQuery('name', "SELECT name FROM npc_types WHERE id=$src");
			$srcName = $srcLabel ? quest_npc_display_name($srcLabel) : ('NPC ' . $src);
			$hasQuest = (int)GetFieldByQuery('c', "SELECT COUNT(*) AS c FROM quest_npc
				WHERE npc_id=$src AND zone_short='" . addslashes($zoneShort) . "'") > 0;
			print "<li>";
			if ($hasQuest) {
				print "<a href=\"" . htmlspecialchars(quest_npc_detail_url($src, $zoneShort)) . "\">"
					. htmlspecialchars($srcName) . "</a>";
			} else {
				print quest_npc_link_html($src, $root_url);
			}
			print " <span class='quest-npc-meta'>on death →</span> ";
			$bits = array();
			foreach ($g['spawns'] as $dst => $cnt) {
				$dst = (int)$dst;
				$cnt = (int)$cnt;
				$link = quest_npc_link_html($dst, $root_url);
				if ($cnt > 1) {
					$link .= " ×$cnt";
				}
				$bits[] = $link;
			}
			print implode(', ', $bits);
			if (!empty($g['script_files'])) {
				print " <span class='quest-npc-meta'>("
					. htmlspecialchars(implode(', ', $g['script_files'])) . ")</span>";
			}
			print "</li>";
		}
		print "</ul>";
	}

	if (count($farms) > 0) {
		print "<details class='quest-death-spawn-ph'><summary>Placeholder / shared death spawns ("
			. count($farms) . ")</summary><ul class='quest-npc-list'>";
		foreach ($farms as $farm) {
			$srcCount = (int)$farm['source_count'];
			$spawnBits = array();
			foreach ($farm['spawned_npc_ids'] as $dst) {
				$spawnBits[] = quest_npc_link_html((int)$dst, $root_url);
			}
			print "<li>$srcCount NPCs → " . implode(', ', $spawnBits) . "</li>";
		}
		print "</ul></details>";
	}

	$showMap = !isset($opts['show_map']) || !empty($opts['show_map']);
	$mapPoints = isset($deathGroups['map_points']) ? $deathGroups['map_points'] : array();
	if ($showMap && count($mapPoints) > 0
		&& function_exists('quest_zone_skip_auto_spawn_map')
		&& !quest_zone_skip_auto_spawn_map($zoneShort)
		&& function_exists('map_txt_available') && map_txt_available($zoneShort)
		&& function_exists('render_interactive_map')) {
		print "<h5>Death spawn map</h5>";
		print "<p class='quest-note'>Literal death→spawn coordinates from quest scripts; dynamic GetX positions omitted.</p>";
		$exclude = array();
		foreach ($mapPoints as $pt) {
			if (!empty($pt['npc_id'])) {
				$exclude[] = (int)$pt['npc_id'];
			}
		}
		$base = $root_url . 'quests/zones.php?aZone=' . rawurlencode($zoneShort) . '#death-spawns';
		$mapOpts = array(
			'all_paths_url' => $base,
			'npc_paths_url' => $base,
			'all_paths_active' => false,
			'prefer_quest_focus' => true,
		);
		if (function_exists('map_with_nearby_options')) {
			$mapOpts = map_with_nearby_options($zoneShort, $mapPoints, $mapOpts, $exclude);
		}
		render_interactive_map($zoneShort, $mapPoints, array(), array(), 'spawns', $mapOpts);
	}

	print "</div>";
	return true;
}

/** One faction-page list ("Raised by quests" etc.), grouping an NPC's hits into a single entry. */
function quest_print_faction_list($db, $query, $cssClass, $heading, $describe) {
	$res = mysqli_query($db, $query);
	if (!$res || mysqli_num_rows($res) === 0) {
		if ($res) mysqli_free_result($res);
		return;
	}
	echo "<div class=\"$cssClass\"><strong>$heading</strong><ul>";
	while ($row = mysqli_fetch_assoc($res)) {
		$npcName = $row['npc_name'] ? quest_npc_display_name($row['npc_name']) : ('NPC #' . $row['npc_id']);
		$zoneLabel = $row['long_name'] ? $row['long_name'] : $row['zone_short'];
		echo "<li>" . quest_npc_link((int)$row['npc_id'], $row['zone_short'], $npcName);
		echo $describe($row) . " — " . htmlspecialchars($zoneLabel) . "</li>";
	}
	echo '</ul></div>';
	mysqli_free_result($res);
}

function quest_print_faction_section($db, $factionId) {
	global $AllowQuestsNPC, $tbquestfactionhit, $tbquestfactionreq, $tbquestnpc, $tbzones;

	if (empty($AllowQuestsNPC)) {
		return;
	}
	if (!quest_tables_ready($db)) {
		return;
	}
	$factionId = (int)$factionId;

	$hitQuery = function ($sign) use ($factionId, $tbquestfactionhit, $tbquestnpc, $tbzones) {
		$cmp = ($sign > 0) ? '> 0' : '< 0';
		return "SELECT h.npc_id, h.zone_short, n.npc_name, $tbzones.long_name,
				GROUP_CONCAT(DISTINCT h.delta ORDER BY ABS(h.delta) DESC SEPARATOR ', ') AS deltas
			FROM $tbquestfactionhit h
			LEFT JOIN $tbquestnpc n ON n.id = h.quest_npc_id
			JOIN $tbzones ON $tbzones.short_name = h.zone_short
			WHERE h.faction_id=$factionId AND h.delta $cmp
			" . quest_visibility_filter('h.npc_id') . "
			GROUP BY h.npc_id, h.zone_short, n.npc_name, $tbzones.long_name
			ORDER BY h.zone_short, n.npc_name";
	};
	$describeHits = function ($row) {
		return " (" . htmlspecialchars($row['deltas']) . ")";
	};
	quest_print_faction_list($db, $hitQuery(1), 'raise', 'Raised by quests', $describeHits);
	quest_print_faction_list($db, $hitQuery(-1), 'lower', 'Lowered by quests', $describeHits);

	$reqQuery = "SELECT r.npc_id, r.zone_short, n.npc_name, $tbzones.long_name,
			MAX(r.min_raw) AS min_raw,
			SUBSTRING_INDEX(GROUP_CONCAT(r.standing_label ORDER BY r.min_raw DESC SEPARATOR '|'), '|', 1) AS standing_label
		FROM $tbquestfactionreq r
		LEFT JOIN $tbquestnpc n ON n.id = r.quest_npc_id
		JOIN $tbzones ON $tbzones.short_name = r.zone_short
		WHERE r.faction_id=$factionId
		" . quest_visibility_filter('r.npc_id') . "
		GROUP BY r.npc_id, r.zone_short, n.npc_name, $tbzones.long_name
		ORDER BY r.zone_short, n.npc_name";
	quest_print_faction_list($db, $reqQuery, 'consider', 'Required by quests', function ($row) {
		$label = $row['standing_label'] ? $row['standing_label'] : ('raw >= ' . (int)$row['min_raw']);
		return " — needs " . htmlspecialchars($label);
	});
}
