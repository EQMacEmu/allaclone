<?php
include('./includes/constantes.php');
include('./includes/config.php');
include($includes_dir . 'mysql.php');
include($includes_dir . 'map_helpers.php');


$name_raw = isset($_GET['name']) ? (string)$_GET['name'] : '';
$name = preg_replace('/[^a-zA-Z0-9_]/', '', $name_raw);
$name_q = rawurlencode($name);
$name_h = html_attr($name);
$order_raw = isset($_GET['order']) ? (string)$_GET['order'] : 'name';
$mode = isset($_GET['mode']) ? preg_replace('/[^a-zA-Z0-9_]/', '', (string)$_GET['mode']) : 'npcs';
if ($mode === '') {
	$mode = 'npcs';
}

$zone_order_allow = array(
	'name' => 'name',
	'level' => 'level desc',
	'race' => 'race',
	'Name' => 'Name',
	'itemtype' => 'itemtype',
);
$order = isset($zone_order_allow[$order_raw]) ? $zone_order_allow[$order_raw] : 'name';

if ($UseCustomZoneList == TRUE && $name != '') {
	$ZoneNote = GetFieldByQuery("note", "SELECT note FROM $tbzones WHERE short_name='$name'");
	if (substr_count(strtolower($ZoneNote), "disabled") >= 1) {
		header("Location: index.php");
		exit();
	}
}

if ($name === '') {
	header('Location: zones.php');
	exit;
}

$zoneLong = GetFieldByQuery("long_name", "SELECT long_name FROM $tbzones WHERE short_name='" . addslashes($name) . "'");
if ($zoneLong === '' || $zoneLong === null) {
	header('Location: zones.php');
	exit;
}
$Title = html_attr($zoneLong) . " (" . $name_h . ")";
include($includes_dir . 'headers.php');
include($includes_dir . 'functions.php');
$self = html_attr($PHP_SELF);

$ZoneDebug = FALSE; // this is new in 0.5.3 but undocumented, it is for world builders


$query = "SELECT $tbzones.* FROM $tbzones WHERE $tbzones.short_name='" . addslashes($name) . "'";
$result = mysqli_query($db, $query) or message_die('zones.php', 'MYSQL_QUERY', $query, mysqli_error($db));
$zone = mysqli_fetch_array($result);
if (!$zone) {
	print "<p>Unknown zone.</p>";
	include($includes_dir . "footers.php");
	exit;
}

print "<div class='container zone'>";

// Old ?mode=map bookmarks fold into the default zone page (map is embedded there).
if ($mode == "map") {
	$mode = "npcs";
}

if ($mode == "npcs") {
	if (map_txt_available($name)) {
		print "<h2>Map</h2>";
		if ($name === 'potimeb') {
			include_once($includes_dir . 'quest_helpers.php');
			$potimePhase = isset($_GET['phase']) ? (int)$_GET['phase'] : 1;
			if ($potimePhase < 1 || $potimePhase > 6) {
				$potimePhase = 1;
			}
			$potimeWave = isset($_GET['wave']) ? (int)$_GET['wave'] : 1;
			if ($potimeWave < 1 || $potimeWave > 9) {
				$potimeWave = 1;
			}
			if (quest_ensure_potimeb_guide()) {
				$phaseTitles = array(
					1 => 'P1 Trials',
					2 => 'P2 Halls',
					3 => 'P3 Waves',
					4 => 'P4 Gods',
					5 => 'P5 Gods',
					6 => 'P6 Quarm',
				);
				print "<form class='quest-potimeb-map-controls' method='get' action='" . $self . "'>";
				print "<input type='hidden' name='name' value='potimeb'>";
				print "<label>Phase <select name='phase' onchange=\"this.form.submit()\">";
				foreach ($phaseTitles as $pn => $ptitle) {
					$sel = ($pn === $potimePhase) ? " selected" : "";
					print "<option value='" . (int)$pn . "'$sel>" . html_attr($ptitle) . "</option>";
				}
				print "</select></label> ";
				if ($potimePhase === 3) {
					print "<label>Wave <select name='wave' onchange=\"this.form.submit()\">";
					for ($w = 1; $w <= 9; $w++) {
						$sel = ($w === $potimeWave) ? " selected" : "";
						print "<option value='" . (int)$w . "'$sel>Wave " . (int)$w . "</option>";
					}
					print "</select></label>";
				}
				print "<noscript> <button type='submit'>Show</button></noscript>";
				print "</form>";
				$mapRaw = potimeb_map_points_for($potimePhase, $potimeWave);
				$spawn_pts = potimeb_map_render_points($mapRaw);
				if (count($spawn_pts) === 0) {
					$spawn_pts = fetch_zone_succor_spawn($zone);
				}
				$map_opts = array('showNearby' => false);
				$fit = (count($spawn_pts) > 0) ? 'spawns' : 'zone';
				render_interactive_map($name, $spawn_pts, array(), array(), $fit, $map_opts);
				$caption = isset($phaseTitles[$potimePhase]) ? $phaseTitles[$potimePhase] : ('Phase ' . $potimePhase);
				if ($potimePhase === 3) {
					$caption .= ' — wave ' . $potimeWave;
				}
				print "<p class='quest-note'>Showing literal spawn pads for <strong>" . html_attr($caption)
					. "</strong> (from encounter Lua). RNG / GetX pops omitted. Bosses that unlock via script are plotted even if they start nontargetable.</p>";
			} else {
		$spawn_pts = fetch_zone_succor_spawn($zone);
				$map_opts = map_with_nearby_options($name, $spawn_pts, array(), array());
				render_interactive_map($name, $spawn_pts, array(), array(), 'zone', $map_opts);
			}
		} else {
			$spawn_pts = fetch_zone_succor_spawn($zone);
			$map_opts = map_with_nearby_options($name, $spawn_pts, array(), array());
			render_interactive_map($name, $spawn_pts, array(), array(), 'zone', $map_opts);
		}
	}

	// Embed Plane of Time B raid guide on the regular zone page.
	if ($name === 'potimeb' && !empty($AllowQuestsNPC)) {
		include_once($includes_dir . 'quest_helpers.php');
		if (quest_ensure_potimeb_guide()) {
			$encounterLinks = array();
			if (function_exists('quest_encounter_tables_ready') && quest_encounter_tables_ready($db)) {
				global $tbquestencounter;
				$eres = mysqli_query($db, "SELECT id, script_file FROM $tbquestencounter
					WHERE zone_short='potimeb' ORDER BY display_name, encounter_key");
				while ($eres && ($er = mysqli_fetch_assoc($eres))) {
					$sf = isset($er['script_file']) ? str_replace('\\', '/', $er['script_file']) : '';
					if (preg_match('#(?:^|/)encounters/(Phase[1-6]\w*)\.lua$#i', $sf, $m)) {
						$key = strtolower($m[1]);
						$encounterLinks[$key] = $root_url . 'quests/zones.php?aZone=potimeb#encounter-' . (int)$er['id'];
					}
				}
				if ($eres) {
					mysqli_free_result($eres);
				}
			}
			print "<h2 id=\"raid-guide\">Plane of Time B raid guide</h2>";
			quest_print_potimeb_guide($db, array(
				'root_url' => $root_url,
				'encounter_links' => $encounterLinks,
			));
		}
	}

	$query = "SELECT $tbnpctypes.id,$tbnpctypes.class,$tbnpctypes.level,$tbnpctypes.maxlevel,$tbnpctypes.race,$tbnpctypes.name,$tbnpctypes.maxlevel
		FROM $tbnpctypes,$tbzones
		WHERE zone.short_name='$name'
		AND $tbnpctypes.id DIV 1000 = $tbzones.zoneidnumber";

	if ($HideInvisibleMen == TRUE) {
		$query .= " AND $tbnpctypes.race!=127 AND $tbnpctypes.race!=240";
	}
	// potimea is dial/controller only ? hide nontargetable bodytypes from the bestiary.
	if ($name === 'potimea') {
		$query .= " AND $tbnpctypes.bodytype NOT IN (11, 60)";
	}
	$query .= " GROUP BY $tbnpctypes.id";
	$query .= " ORDER BY $order";
	$result = mysqli_query($db, $query) or message_die('zone.php', 'MYSQL_QUERY', $query, mysqli_error($db));

	$bestiaryRows = array();
	while ($row = mysqli_fetch_array($result)) {
		if ((ReadableNpcName($row["name"])) != '') {
			$bestiaryRows[] = $row;
		}
	}
	if (count($bestiaryRows) > 0) {
		print "<h2>Bestiary</h2>(***no spawn table)";
		print "<div class='zone-information'><table class='bestiary' border=0 width='100%' cellpadding='5' cellspacing='0'><tr>";
		print "<td align='left'  class='menuh'><b><a href='" . $self . "?name=" . $name_q . "&order=name'>Name</a></b></td>";
		print "<td align='left'  class='menuh'><b><a href='" . $self . "?name=" . $name_q . "&order=level'>Level Range</a></b></td>";
		print "<td align='left' class='menuh'><b><a href='" . $self . "?name=" . $name_q . "&order=race'>Race</a></b></td>";
		print "<td align='left' class='menuh'><b>Type</b></td>";

		$RowClass = "lr";
		foreach ($bestiaryRows as $row) {
				$nospawn = "";
				if (!HasSpawnTable($row["id"])) {
					$nospawn = "***";
				}
				print "<tr class='" . $RowClass . "'>";
				print "<td><a href=npc.php?id=" . $row["id"] . ">$nospawn" . ReadableNpcName($row["name"]) . "</a>";

				if ($row['maxlevel'] == 0) {
					$MaxLevel = $row['level'];
				} else {
					$MaxLevel = $row['maxlevel'];
				}

				print "</td><td align=left>" . $row["level"] . " - " . $MaxLevel . " </td>";
				print "<td align=left>" . $dbiracenames[$row["race"]] . "</td>";
				print "<td align=left>" . NpcTypeFromName($row["name"]) . "</td></tr>";

				if ($RowClass == "lr") {
					$RowClass = "dr";
				} else {
					$RowClass = "lr";
				}
			}
		print "</table>";
	} elseif ($name === 'potimea') {
		print "<h2>Bestiary</h2><p class='quest-note'>No targetable NPCs (entry/controller zone).</p>";
	} else {
		print "<br /><b>No NPCs Found</b>";
	}
} // end npcs

if ($mode == "items") {
	$ItemsFound = 0;

	$EquiptmentTable = "<h3>Equipment List</h3><div class='zone-information'><table border=0><tr>
		<th class='menuh' width='100' align='left'>Icon</a></th>
		<th class='menuh' align='left'><a href='" . $self . "?name=" . $name_q . "&mode=items&order=Name'>Name</a></th>
		<th class='menuh' align='left' width='400'><a href='" . $self . "?name=" . $name_q . "&mode=items&order=itemtype'>Item type</a></th>
		</tr>";

	$query = "SELECT $tbnpctypes.id
	FROM $tbnpctypes,$tbzones
	WHERE $tbzones.short_name='$name'
	AND $tbnpctypes.id DIV 1000 = $tbzones.zoneidnumber";

	if ($name === 'potimea') {
		$query .= " AND $tbnpctypes.bodytype NOT IN (11, 60)";
	}
	if ($MerchantsDontDropStuff == TRUE) {
		foreach ($dbmerchants as $c) {
			$query .= " AND $tbnpctypes.class!=$c";
		}
	}
	$query .= " GROUP BY $tbnpctypes.id";

	$result = mysqli_query($db, $query) or message_die('zone.php', 'MYSQL_QUERY', $query, mysqli_error($db));
	$ItemsData = array();
	$RowClass  = "lr";
	while ($row = mysqli_fetch_array($result)) {
		//# For each NPC in the zone...
		$query = "SELECT $tbitems.*";
		$query .= " FROM $tbitems,$tbloottableentries,$tbnpctypes,$tblootdropentries";
		if ($DiscoveredItemsOnly == TRUE) {
			$query .= ",$tbdiscovereditems";
		}
		$query .= " WHERE $tbnpctypes.id=" . $row["id"] . "
			AND $tbnpctypes.loottable_id=$tbloottableentries.loottable_id
			AND $tbloottableentries.lootdrop_id=$tblootdropentries.lootdrop_id
			AND $tblootdropentries.item_id=$tbitems.id";
		if ($DiscoveredItemsOnly == TRUE) {
			$query .= " AND $tbdiscovereditems.item_id=$tbitems.id";
		}
		$query .= " GROUP BY $tbitems.id ORDER BY $tbitems.name";

		$result2 = mysqli_query($db, $query) or message_die('zone.php', 'MYSQL_QUERY', $query, mysqli_error($db));

		if (mysqli_num_rows($result2) > 0) {
			$ItemsFound = mysqli_num_rows($result2);
		}

		while ($res = mysqli_fetch_array($result2)) {
			$ItemsData[$res["id"]] = $res;
		}
	}

	$ToolTips = "";

	$sortby = $order;
	if ($sortby == "name") {
		$sortby = "Name";
	}

	// Sort the Array by the desired field of the items table
	$tmp = array();
	foreach ($ItemsData as &$MultiKey) {
		$tmp[] = &$MultiKey[$sortby];
	}

	array_multisort($tmp, $ItemsData);

	foreach ($ItemsData as $key => $ItemData) {
		$item_id = $ItemData["id"];
		if ($ItemData["itemtype"] > 0) {
			$ItemType = $dbitypes[$ItemData["itemtype"]];
		} else {
			if ($ItemData["bagslots"] > 0) {
				$ItemType = "Bag";
			} else {
				$ItemType = $dbitypes[$ItemData["itemtype"]];
			}
		}
		$EquiptmentTable .= "<tr class='" . $RowClass . "'>
			<td width='100' align='left'><img src='" . $icons_url . "item_" . $ItemData["icon"] . ".gif' align='left'/>
			<img src='" . $images_url . "spacer_1.png' align='left'/>
			</td><td><a href=item.php?id=$item_id data-item-id='$item_id'>" . $ItemData["Name"] . "</a></td>
			<td width='400'>" . $ItemType . "</td></tr>";
		if ($RowClass == "lr") {
			$RowClass = "dr";
		} else {
			$RowClass = "lr";
		}
	}

	$EquiptmentTable .= "</table>";

	if ($ItemsFound > 0) {
		print $EquiptmentTable;
	} else {
		print "<br><b>No Items Found</b>";
	}
} // end items

if ($mode == "spawngroups") {
	if ($DisplaySpawnGroupInfo == TRUE) {
		print "</center>";
		$query = "SELECT $tbspawngroup.*,$tbspawn2.x,$tbspawn2.y,$tbspawn2.z,$tbspawn2.respawntime
			FROM $tbspawn2,$tbspawngroup
			WHERE $tbspawn2.zone='$name'
			AND $tbspawngroup.id=$tbspawn2.spawngroupID
			ORDER BY $tbspawngroup.name ASC";
		$result = mysqli_query($db, $query) or message_die('zone.php', 'MYSQL_QUERY', $query, mysqli_error($db));

		if (mysqli_num_rows($result) > 0) {
			while ($row = mysqli_fetch_array($result)) {
				print "<li><a href=spawngroup.php?id=" . $row["id"] . ">" . $row["name"] . "</a> (" . floor($row["y"]) . " / " . floor($row["x"]) . " / " . floor($row["z"]) . ") (respawn time : " . translate_time($row["respawntime"]) . ")<ul>";
				$query = "SELECT $tbspawnentry.npcID,$tbnpctypes.name,$tbspawnentry.chance,$tbnpctypes.level
					FROM $tbspawnentry,$tbnpctypes
					WHERE $tbspawnentry.npcID=$tbnpctypes.id
					AND $tbspawnentry.spawngroupID=" . $row["id"] . "
					ORDER BY $tbnpctypes.name ASC";
				$result2 = mysqli_query($db, $query) or message_die('zone.php', 'MYSQL_QUERY', $query, mysqli_error($db));
				while ($res = mysqli_fetch_array($result2)) {
					print "<li><a href=npc.php?id=" . $res["npcID"] . ">" . $res["name"] . "</a>, chance " . $res["chance"] . "%";
					print " (level " . $res["level"] . ")";
				}
				print "</ul>";
			}
		} else {
			print "<center><br><b>No Spawns Found</b></center>";
		}
	}
} // end spawngroups

if ($mode == "forage") {
	$query = "SELECT $tbitems.Name,$tbitems.id FROM $tbitems,$tbforage,$tbzones WHERE $tbitems.id=$tbforage.itemid AND $tbforage.zoneid=$tbzones.zoneidnumber AND $tbzones.short_name='$name' ORDER BY $tbitems.Name ASC";
	$result = mysqli_query($db, $query) or message_die('zone.php', 'MYSQL_QUERY', $query, mysqli_error($db));

	if (mysqli_num_rows($result) > 0) {
		print "<h3>Forageable Items<h3><div class='zone-information'><ul>";
		while ($row = mysqli_fetch_array($result)) {
			print "<li><a href=item.php?id=" . $row["id"] . ">" . $row["Name"] . "</a></li>";
		}
		print "</ul>";
	} else {
		print "<br><b>No Forageable Items Found</b>";
	}
} // end forage

if ($mode == "tasks") {

	if ($DisplayTaskInfo == TRUE) {
		$ZoneID = GetFieldByQuery("zoneidnumber", "SELECT zoneidnumber FROM zone WHERE short_name = '$name'");
		$query  = "SELECT $tbtasks.id, $tbtasks.title, $tbtasks.startzone, $tbtasks.minlevel, $tbtasks.maxlevel, $tbtasks.reward, $tbtasks.rewardid, $tbtasks.rewardmethod
			FROM $tbtasks
			WHERE $tbtasks.startzone=$ZoneID
			ORDER BY $tbtasks.id ASC";

		$result = mysqli_query($db, $query) or message_die('zone.php', 'MYSQL_QUERY', $query, mysqli_error($db));
		print "<center>";
		if (mysqli_num_rows($result) > 0) {
			print "<table border=0 width=100% cellpadding='5' cellspacing='0'><tr valign=top><td width=100%>";
			print "<center><table border=0 cellpadding='5' cellspacing='0'><tr>
				<td class='menuh'>Task Name</td>
				<td class='menuh'>Task ID</td>
				<td class='menuh'>MinLevel</td>
				<td class='menuh'>MaxLevel</td>
				<td class='menuh'>Reward</td>
				";

			$RowClass = "lr";
			while ($row = mysqli_fetch_array($result)) {
				$Reward = $row["reward"];
				if ($row["rewardmethod"] == 0) {
					if ($row["rewardid"] > 0) {
						$ItemID   = $row["rewardid"];
						$ItemName = GetFieldByQuery("Name", "SELECT Name FROM items WHERE id = $ItemID");
						$Reward   = "<a href=item.php?id=" . $ItemID . ">" . $ItemName . "</a>";
					}
				}

				print "<tr class='" . $RowClass . "'>
					<td><a href=task.php?id=" . $row["id"] . ">" . $row["title"] . "</a></td>
					<td align=center valign='top'>" . $row["id"] . "</td>
					<td align=center valign='top'>" . $row["minlevel"] . "</td>
					<td align=center valign='top'>" . $row["maxlevel"] . "</td>
					<td>" . $Reward . "</td>
					</tr>";
				if ($RowClass == "lr") {
					$RowClass = "dr";
				} else {
					$RowClass = "lr";
				}
			}
			print "</table>";
		} else {
			print "<br><b>No Tasks Found</b>";
		}
	}
} // end Tasks
print "<div class='zone-resources'>";
print "<p><strong>Succor point : X (</strong>" . floor($zone["safe_x"]) . ")  Y (" . floor($zone["safe_y"]) . ") Z (" . floor($zone["safe_z"]) . ")";
if ($zone["min_level"] > 0) {
	print "<strong>Minimum level : </strong>" . floor($zone["min_level"]);
}
$zone_label = html_attr($zone["long_name"]);
print "<ul><li><a href='" . $self . "?name=" . $name_q . "&mode=npcs'>" . $zone_label . " Bestiary</a>";
if ($DisplayNamedNPCsInfo == TRUE) {
	print "<li><a href='zonenameds.php?name=" . $name_q . "&mode=npcs'>" . $zone_label . " Named Mobs List</a>";
}
print "<li><a href='" . $self . "?name=" . $name_q . "&mode=items'>" . $zone_label . " Equipment</a>";
$mapFileBase = preg_replace('/[^a-zA-Z0-9_]/', '', $name);
if ($mapFileBase !== '' && file_exists($maps_dir . $mapFileBase . ".jpg")) {
	print "<li><a href='" . html_attr($maps_url . $mapFileBase . ".jpg") . "'>" . $zone_label . " Map (image)</a>";
} elseif ($mapFileBase !== '' && file_exists($maps_dir . $mapFileBase . ".gif")) {
	print "<li><a href='" . html_attr($maps_url . $mapFileBase . ".gif") . "'>" . $zone_label . " Map (image)</a>";
} elseif ($mapFileBase !== '' && file_exists($maps_dir . $mapFileBase . ".png")) {
	print "<li><a href='" . html_attr($maps_url . $mapFileBase . ".png") . "'>" . $zone_label . " Map (image)</a>";
}
if ($DisplaySpawnGroupInfo == TRUE) {
	print "<li><a href='" . $self . "?name=" . $name_q . "&mode=spawngroups'>" . $zone_label . " Spawn Groups</a>";
}
print "<li><a href='" . $self . "?name=" . $name_q . "&mode=forage'>" . $zone_label . " Forageable Items</a>";
if ($DisplayTaskInfo == TRUE) {
	print "<li><a href='" . $self . "?name=" . $name_q . "&mode=tasks'>" . $zone_label . " Tasks</a>";
}
if ($AllowQuestsNPC == TRUE) {
	print "<li><a href='" . html_attr($root_url . "quests/zones.php?aZone=" . $name_q) . "'>" . $zone_label . " Quest NPCs</a>";
	// Direct links to scripted encounters (events, raids, waves) so they are findable from the zone page.
	include_once($includes_dir . 'quest_helpers.php');
	if (function_exists('quest_encounter_tables_ready') && quest_encounter_tables_ready($db)) {
		global $tbquestencounter, $tbzones;
		$zoneGate = function_exists('gatefilter') ? gatefilter(array($tbzones)) : '';
		$zEncRes = mysqli_query($db, "SELECT e.id, e.display_name FROM $tbquestencounter e
			JOIN $tbzones ON $tbzones.short_name = e.zone_short
			WHERE e.zone_short='" . addslashes($name) . "'
			$zoneGate
			ORDER BY e.display_name, e.encounter_key");
		$zEnc = array();
		while ($zEncRes && ($ze = mysqli_fetch_assoc($zEncRes))) {
			$zEnc[] = $ze;
		}
		if ($zEncRes) {
			mysqli_free_result($zEncRes);
		}
		if (count($zEnc) > 0) {
			print "<li>Encounters in this zone<ul>";
			foreach (array_slice($zEnc, 0, 10) as $ze) {
				print "<li><a href='" . html_attr($root_url . "quests/zones.php?aZone=" . $name_q . "#encounter-" . (int)$ze['id']) . "'>"
					. html_attr($ze['display_name']) . "</a></li>";
			}
			if (count($zEnc) > 10) {
				print "<li><a href='" . html_attr($root_url . "quests/zones.php?aZone=" . $name_q) . "'>All " . count($zEnc) . " encounters&hellip;</a></li>";
			}
			print "</ul></li>";
		}
	}
	if ($name === 'potimeb') {
		print "<li><a href='" . $self . "?name=potimeb#raid-guide'>Plane of Time B raid guide</a>";
	} elseif ($name === 'potimea') {
		print "<li><a href='" . html_attr($root_url . "zone.php?name=potimeb#raid-guide") . "'>Plane of Time B raid guide</a>";
	}
}
print "</ul></div>";
print "</div>"; // end left-col
print "</div>";
print "</div>";

include($includes_dir . "footers.php");
