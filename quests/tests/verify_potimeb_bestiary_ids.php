<?php
/**
 * Offline check: potimeb encounter NPC ids fall in zone bestiary id-block
 * (npc_types.id DIV 1000 == potimeb zoneidnumber 223). No DB required.
 *
 * Documents that zone.php bestiary/equipment stay DB-driven; overlays do not
 * invent loottable rows.
 *
 * Usage: php quests/tests/verify_potimeb_bestiary_ids.php
 */
if (PHP_SAPI !== 'cli') {
	fwrite(STDERR, "CLI only\n");
	exit(1);
}

$potimebZoneId = 223; // EQ zoneidnumber for potimeb
$bossIds = array(
	223032, 223044, 223029, 223037, 223018, // Phase 1 trial bosses
	223075, 223072, 223076, 223074, 223073, // Phase 2
	223084, 223083, 223134, 223133, // Phase 3 samples
	223000, 223001, 223002, 223003, // Phase 4 gods
	223004, 223005, 223006, 223007, // Phase 5 gods
	223008, 223161, 223159, 223160, // Phase 6 Quarm/egg/Zeb/Druzzil
);

$fail = 0;
foreach ($bossIds as $id) {
	$block = intdiv($id, 1000);
	if ($block !== $potimebZoneId) {
		fwrite(STDERR, "FAIL: npc $id DIV 1000 = $block (expected $potimebZoneId)\n");
		$fail++;
	} else {
		fwrite(STDOUT, "PASS: npc $id in potimeb bestiary id-block\n");
	}
}

require_once dirname(__FILE__) . '/../manual_potimeb.php';
$cat = potimeb_guide_catalog();
$catalogBosses = array();
foreach ($cat['phases'] as $phase) {
	if (!empty($phase['trials'])) {
		foreach ($phase['trials'] as $trial) {
			if (!empty($trial['boss_id'])) {
				$catalogBosses[] = (int)$trial['boss_id'];
			}
		}
	}
	if (!empty($phase['bosses'])) {
		foreach ($phase['bosses'] as $b) {
			$catalogBosses[] = (int)$b['id'];
		}
	}
	if (!empty($phase['gods'])) {
		foreach ($phase['gods'] as $g) {
			$catalogBosses[] = (int)$g['id'];
		}
	}
	if (!empty($phase['waves'])) {
		foreach ($phase['waves'] as $w) {
			foreach ($w['boss_ids'] as $bid) {
				$catalogBosses[] = (int)$bid;
			}
		}
	}
	if (!empty($phase['npcs'])) {
		foreach ($phase['npcs'] as $n) {
			if (isset($n['role']) && $n['role'] === 'boss') {
				$catalogBosses[] = (int)$n['id'];
			}
		}
	}
}
$catalogBosses = array_values(array_unique($catalogBosses));
foreach ($catalogBosses as $id) {
	$block = intdiv($id, 1000);
	if ($block !== $potimebZoneId) {
		fwrite(STDERR, "FAIL: catalog boss $id DIV 1000 = $block (expected $potimebZoneId)\n");
		$fail++;
	}
}
fwrite(STDOUT, "PASS: catalog lists " . count($catalogBosses) . " unique boss ids in zone block\n");
if (count($cat['phases']) !== 6) {
	fwrite(STDERR, "FAIL: catalog phases=" . count($cat['phases']) . " expected 6\n");
	$fail++;
}

$mapData = potimeb_map_spawns();
for ($phase = 1; $phase <= 6; $phase++) {
	if (!isset($mapData[$phase])) {
		fwrite(STDERR, "FAIL: potimeb_map_spawns missing phase $phase\n");
		$fail++;
		continue;
	}
	if ($phase === 3) {
		if (empty($mapData[3]['waves']) || count($mapData[3]['waves']) !== 9) {
			$wc = empty($mapData[3]['waves']) ? 0 : count($mapData[3]['waves']);
			fwrite(STDERR, "FAIL: phase 3 waves=$wc expected 9\n");
			$fail++;
		} else {
			fwrite(STDOUT, "PASS: phase 3 has 9 wave map sets\n");
		}
		for ($w = 1; $w <= 9; $w++) {
			$pts = potimeb_map_points_for(3, $w);
			if (count($pts) < 2) {
				fwrite(STDERR, "FAIL: phase 3 wave $w has " . count($pts) . " points (need ≥2 bosses)\n");
				$fail++;
			}
			$bossFlagged = 0;
			foreach ($pts as $pt) {
				if (!empty($pt['becomes_targetable']) && isset($pt['role']) && $pt['role'] === 'boss') {
					$bossFlagged++;
				}
			}
			if ($bossFlagged < 2) {
				fwrite(STDERR, "FAIL: phase 3 wave $w expected 2 becomes_targetable bosses, got $bossFlagged\n");
				$fail++;
			}
		}
	} else {
		$pts = potimeb_map_points_for($phase);
		if (count($pts) < 1) {
			fwrite(STDERR, "FAIL: phase $phase has no map points\n");
			$fail++;
		} else {
			fwrite(STDOUT, "PASS: phase $phase has " . count($pts) . " map points\n");
		}
	}
}

// Spot-check known Lua pads.
$earth = potimeb_map_points_for(1);
$foundTerlok = false;
foreach ($earth as $pt) {
	if ((int)$pt['npc_id'] === 223032 && (float)$pt['x'] === 71.0 && (float)$pt['y'] === 1646.0) {
		$foundTerlok = !empty($pt['becomes_targetable']);
		break;
	}
}
if (!$foundTerlok) {
	fwrite(STDERR, "FAIL: Terlok pad 71,1646 with becomes_targetable missing from P1 map\n");
	$fail++;
} else {
	fwrite(STDOUT, "PASS: Terlok P1 pad matches Phase1Earth.lua\n");
}
$p6 = potimeb_map_points_for(6);
$foundQuarm = false;
$foundEgg = false;
foreach ($p6 as $pt) {
	if ((int)$pt['npc_id'] === 223008 && (float)$pt['x'] === -401.0 && (float)$pt['y'] === -1106.0) {
		$foundQuarm = true;
	}
	if ((int)$pt['npc_id'] === 223161 && !empty($pt['becomes_targetable'])) {
		$foundEgg = true;
	}
}
if (!$foundQuarm || !$foundEgg) {
	fwrite(STDERR, "FAIL: P6 Quarm/egg map pads incomplete (quarm=" . ($foundQuarm ? '1' : '0') . " egg=" . ($foundEgg ? '1' : '0') . ")\n");
	$fail++;
} else {
	fwrite(STDOUT, "PASS: P6 Quarm + egg (becomes_targetable) pads present\n");
}

fwrite(STDOUT, "\nBestiary/Equipment: zone.php uses id DIV 1000 + loottable_id joins; no Lua loot overlay.\n");
fwrite(STDOUT, "Encounter-only NPCs without spawn2 still list (often *** via HasSpawnTable).\n");
fwrite(STDOUT, "Guide: zone.php?name=potimeb#raid-guide uses potimeb_guide_catalog().\n");
fwrite(STDOUT, "Maps: potimeb_map_spawns() / potimeb_map_points_for() on zone.php phase/wave selectors.\n");
fwrite(STDOUT, ($fail === 0 ? count($bossIds) . " sample ids + catalog + map points OK\n" : "$fail failed\n"));
exit($fail > 0 ? 1 : 0);
