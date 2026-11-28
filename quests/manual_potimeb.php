<?php
/**
 * Raw exception overlay for potimeb/encounters/Phase*.lua.
 *
 * Generic extraction covers literal / ChooseRandom death→spawn edges and
 * flat register_npc_event ids. Phase unlocks, signal starts, HP adds, nested
 * wave tables, and shadow ClearItemList are recorded here as explicit notes —
 * no Lua execution / state machine.
 */

/**
 * Ensure npc_content bag exists and append a say_branch note.
 */
function potimeb_overlay_note(&$parsed, $npcId, $keyword, $kind, $text, $script) {
	$npcId = (int)$npcId;
	if ($npcId <= 0) {
		return;
	}
	if (!isset($parsed['npc_content']) || !is_array($parsed['npc_content'])) {
		$parsed['npc_content'] = array();
	}
	if (!isset($parsed['npc_content'][$npcId])) {
		$parsed['npc_content'][$npcId] = array('trades' => array(), 'say_branches' => array());
	}
	$parsed['npc_content'][$npcId]['say_branches'][] = array(
		'keyword' => $keyword,
		'response_kind' => $kind,
		'response_text' => $text,
		'line_no' => 0,
		'script_file' => $script,
	);
}

/**
 * Apply potimeb phase notes onto a parse_lua_text result when $rel is a Phase*.lua encounter.
 * Returns true if applied.
 */
function apply_potimeb_phases_manual_overlay(&$parsed, $rel) {
	$norm = str_replace('\\', '/', $rel);
	if (!preg_match('#(?:^|/)encounters/(Phase[1-6]\w*)\.lua$#i', $norm, $m)) {
		return false;
	}
	$phaseFile = $m[1];
	$script = $norm;

	switch (strtolower($phaseFile)) {
		case 'phase1earth':
			potimeb_overlay_note($parsed, 223032, 'phase', 'note',
				'Phase 1 Earth trial boss (Terlok of Earth). Unlocks after living rubble deaths spawn rock assassins; six assassin deaths pop the boss.', $script);
			potimeb_overlay_note($parsed, 223032, 'shadow', 'note',
				'Already-killed / shadow status clears loot on spawn (ClearItemList).', $script);
			potimeb_overlay_note($parsed, 223030, 'phase', 'note',
				'Phase 1 Earth: living rubble; death spawns random rock assassins toward Terlok.', $script);
			potimeb_overlay_note($parsed, 223031, 'phase', 'note',
				'Phase 1 Earth: rock assassin; six deaths unlock Terlok of Earth.', $script);
			break;

		case 'phase1air':
			potimeb_overlay_note($parsed, 223044, 'phase', 'note',
				'Phase 1 Air trial boss (Neimon of Air). Trial starts with random Air Phoenix Nobles; noble deaths spawn Servitors of Xegony; four nobles unlock Neimon; nine servitor deaths complete the trial.', $script);
			potimeb_overlay_note($parsed, 223044, 'shadow', 'note',
				'Already-killed / shadow status clears loot on spawn (ClearItemList).', $script);
			break;

		case 'phase1undead':
			potimeb_overlay_note($parsed, 223029, 'phase', 'note',
				'Phase 1 Undead trial boss (Rythor of the Undead). Kill waves of undead guardians (ChooseRandom variants) and protectors; fourteen deaths complete the trial.', $script);
			potimeb_overlay_note($parsed, 223029, 'shadow', 'note',
				'Already-killed / shadow status clears loot on spawn (ClearItemList).', $script);
			potimeb_overlay_note($parsed, 223028, 'phase', 'note',
				'Phase 1 Undead: undead protector add during wave unlocks toward Rythor.', $script);
			break;

		case 'phase1water':
			potimeb_overlay_note($parsed, 223037, 'phase', 'note',
				'Phase 1 Water trial boss (Anar of Water). Gatherer kills unlock Anar; HP events spawn deepwater triloun adds.', $script);
			potimeb_overlay_note($parsed, 223037, 'shadow', 'note',
				'Already-killed / shadow status clears loot on spawn (ClearItemList).', $script);
			break;

		case 'phase1fire':
			potimeb_overlay_note($parsed, 223018, 'phase', 'note',
				'Phase 1 Fire trial boss (Kazrok of Fire). Flame/inferno mephit deaths unlock Kazrok; HP events and death may spawn ChooseRandom flame/inferno adds.', $script);
			potimeb_overlay_note($parsed, 223018, 'shadow', 'note',
				'Already-killed / shadow status clears loot on spawn (ClearItemList).', $script);
			break;

		case 'phase2':
			$p2 = array(
				223075 => 'Phase 2 named: Windshapen Warlord of Air (air wing). Death signals instance controller; may spawn boss adds.',
				223072 => 'Phase 2 named: Earthen Overseer (earth wing). Death signals instance controller; may spawn boss adds.',
				223076 => 'Phase 2 named: Ralthos Enrok (undead wing). Undead wave chain leads here; death signals controller.',
				223074 => 'Phase 2 named: War Shapen Emissary (water/fire wing). Death signals instance controller; may spawn boss adds.',
				223073 => 'Phase 2 named: Gutripping War Beast (water/fire wing). Death signals instance controller; may spawn boss adds.',
			);
			foreach ($p2 as $id => $text) {
				potimeb_overlay_note($parsed, $id, 'phase', 'note', $text, $script);
				potimeb_overlay_note($parsed, $id, 'shadow', 'note',
					'Shadow / already-killed status clears loot on activation (ClearItemList).', $script);
			}
			break;

		case 'phase3':
			$p3 = array(
				223084 => 'Phase 3 wave 1 named: A Ferocious Warboar (kill-gated waves).',
				223083 => 'Phase 3 wave 1 named: Deathbringer Blackheart (kill-gated waves).',
				223090 => 'Phase 3 wave 2 named: Xeroan Xi`Geruonask.',
				223091 => 'Phase 3 wave 2 named: Kraksmaal Fir`Dethsalsin.',
				223096 => 'Phase 3 wave 3 named: A Deadly Warboar.',
				223097 => 'Phase 3 wave 3 named: Deathbringer Skullsmash.',
				223101 => 'Phase 3 wave 4 named: Herlsoakian.',
				223105 => 'Phase 3 wave 4 named: Sinrunal Gorgedreal.',
				223109 => 'Phase 3 wave 5 named: Deathbringer Rianit.',
				223108 => 'Phase 3 wave 5 named: A Needletusk Warboar.',
				223115 => 'Phase 3 wave 6 named: Xerskel Gerodnsal.',
				223116 => 'Phase 3 wave 6 named: Dersool Fal`Giersnaol.',
				223124 => 'Phase 3 wave 7 named: Undead Squad Leader.',
				223123 => 'Phase 3 wave 7 named: Dark Knight of Terris.',
				223132 => 'Phase 3 wave 8 named: Champion of Torment.',
				223131 => 'Phase 3 wave 8 named: Dreamwarp.',
				223134 => 'Phase 3 final named: Avatar of the Elements.',
				223133 => 'Phase 3 final named: Supernatural Guardian.',
			);
			foreach ($p3 as $id => $text) {
				potimeb_overlay_note($parsed, $id, 'phase', 'note', $text, $script);
				potimeb_overlay_note($parsed, $id, 'shadow', 'note',
					'Shadow name / already-killed status may clear loot on spawn (ClearItemList).', $script);
			}
			break;

		case 'phase4':
			$p4 = array(
				223003 => 'Phase 4 god: Saryrn. Spawned by instance controller; HP events spawn torment adds.',
				223002 => 'Phase 4 god: Terris Thule. Spawned by instance controller; HP events spawn nightmare adds.',
				223001 => 'Phase 4 god: Tallon Zek. Spawned by instance controller.',
				223000 => 'Phase 4 god: Vallon Zek. Spawned by instance controller; HP events may spawn fake Vallons.',
			);
			foreach ($p4 as $id => $text) {
				potimeb_overlay_note($parsed, $id, 'phase', 'note', $text, $script);
			}
			potimeb_overlay_note($parsed, 223144, 'phase', 'note',
				'Phase 4: fake Vallon of Zek add (HP event from Vallon).', $script);
			break;

		case 'phase5':
			$p5 = array(
				223004 => 'Phase 5 god: Cazic-Thule. Spawned by instance controller; trash unlock / HP adds.',
				223005 => 'Phase 5 god: Bertoxxulous. Spawned by instance controller; loot cleared if phase state is wrong.',
				223006 => 'Phase 5 god: Rallos Zek. Spawned by instance controller; HP events spawn ChooseRandom boar/minion adds.',
				223007 => 'Phase 5 god: Innoruuk. Spawned by instance controller; trash unlock / HP adds.',
			);
			foreach ($p5 as $id => $text) {
				potimeb_overlay_note($parsed, $id, 'phase', 'note', $text, $script);
			}
			break;

		case 'phase6':
			potimeb_overlay_note($parsed, 223008, 'phase', 'note',
				'Phase 6: Quarm. Death unlocks the egg; loot cleared if Quarm did not power up correctly.', $script);
			potimeb_overlay_note($parsed, 223161, 'phase', 'note',
				'Phase 6: Quarm egg. Becomes attackable after Quarm dies; egg death spawns Zebuxoruk.', $script);
			potimeb_overlay_note($parsed, 223159, 'phase', 'note',
				'Phase 6: Zebuxoruk. Spawned on egg death; dialog then waypoint spawns Druzzil Ro and timeline reset / port out.', $script);
			potimeb_overlay_note($parsed, 223160, 'phase', 'note',
				'Phase 6: Druzzil Ro. Appears during Zebuxoruk dialog; resets the timeline and ports the raid out.', $script);
			potimeb_overlay_note($parsed, 223158, 'phase', 'note',
				'Phase 6: Quarm vortex add (depopped when Quarm dies).', $script);
			break;

		default:
			return false;
	}

	$parsed['has_named_say_trade'] = true;
	$parsed['manual_overlay'] = 'potimeb_phases';
	return true;
}
