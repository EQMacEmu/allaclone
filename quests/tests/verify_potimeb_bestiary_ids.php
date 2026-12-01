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

fwrite(STDOUT, "\nBestiary/Equipment: zone.php uses id DIV 1000 + loottable_id joins; no Lua loot overlay.\n");
fwrite(STDOUT, "Encounter-only NPCs without spawn2 still list (often *** via HasSpawnTable).\n");
fwrite(STDOUT, "Guide: quests/potimeb.php uses potimeb_guide_catalog().\n");
fwrite(STDOUT, ($fail === 0 ? count($bossIds) . " sample ids + catalog OK\n" : "$fail failed\n"));
exit($fail > 0 ? 1 : 0);
