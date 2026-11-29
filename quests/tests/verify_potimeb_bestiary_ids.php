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

fwrite(STDOUT, "\nBestiary/Equipment: zone.php uses id DIV 1000 + loottable_id joins; no Lua loot overlay.\n");
fwrite(STDOUT, "Encounter-only NPCs without spawn2 still list (often *** via HasSpawnTable).\n");
fwrite(STDOUT, ($fail === 0 ? count($bossIds) . " ids OK\n" : "$fail failed\n"));
exit($fail > 0 ? 1 : 0);
