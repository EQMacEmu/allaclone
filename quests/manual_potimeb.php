<?php
/**
 * Raw exception overlay + structured raid guide for potimeb/encounters/Phase*.lua.
 *
 * Generic extraction covers literal / ChooseRandom death→spawn edges and
 * flat register_npc_event ids. Phase unlocks, signal starts, HP adds, nested
 * wave tables, and shadow ClearItemList are recorded here as explicit notes /
 * catalog data — no Lua execution / state machine.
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
 * Authoritative Plane of Time B progression catalog (mirrors quest Lua).
 * Used by zone.php (embedded raid guide + maps) and encounter-card walkthroughs.
 *
 * @return array
 */
function potimeb_guide_catalog() {
	static $catalog = null;
	if ($catalog !== null) {
		return $catalog;
	}

	$catalog = array(
		'title' => 'Plane of Time B',
		'zone_short' => 'potimeb',
		'summary' => 'Raid instance entered from Plane of Time A dials. Clear five Phase 1 trials, then Phase 2 halls, nine Phase 3 waves, four Phase 4 gods, four Phase 5 gods, and Quarm.',
		'entry' => array(
			'id' => 'entry',
			'title' => 'Entry (potimea → potimeb)',
			'script_file' => 'potimea/player.lua',
			'requirements' => array(
				'Level 65+',
				'Raid of at least 7 members',
				'Instance raid cap 60 clients',
			),
			'steps' => array(
				'In potimea, click one of dial doors 8–12 (mapped to the five elemental trials).',
				'Controllers: potimea controller (219053) negotiates with potimeb instance controller (223077); Events hub (223078) starts phase scripts.',
				'First visit lands in the chosen Phase 1 trial. Later phases land at shared phase pads.',
			),
			'dials' => array(
				array('door' => 8, 'trial' => 2, 'name' => 'Air', 'loc' => '(-36, 1352, 495)'),
				array('door' => 9, 'trial' => 4, 'name' => 'Water', 'loc' => '(-51, 857, 495)'),
				array('door' => 10, 'trial' => 1, 'name' => 'Earth', 'loc' => '(-35, 1636, 495)'),
				array('door' => 11, 'trial' => 5, 'name' => 'Fire', 'loc' => '(-55, 569, 495)'),
				array('door' => 12, 'trial' => 3, 'name' => 'Undead', 'loc' => '(-27, 1103, 495)'),
			),
			'caps' => array(
				'P1 each trial' => 18,
				'P2 Earth+Air' => 36,
				'P2 Undead' => 18,
				'P2 Water+Fire' => 36,
			),
			'phase_locs' => array(
				'P3' => '(800, 1100, 494)',
				'P4' => '(-401, 0, 348.75)',
				'P5 / P6' => '(-419, 0, 3.75)',
			),
			'timers' => array(
				'P1 boss respawn after kill' => '12 hours',
				'P2 / P3 boss respawn' => '3.5 days',
				'P4–P6 god / Quarm respawn' => '6.5 days',
				'Time extension on P2 start' => '+1 hour',
				'Time extension on P3 start' => '+1.25 hours',
				'Time extension per living P4/P5 god' => '+1 hour each',
				'Time extension on P6 start' => '+2 hours',
				'Quarm kill' => 'instance timer set to ~1 hour remaining',
			),
			'notes' => array(
				'Leaving a trial region while a mob is aggro resets that mob and casts Balance of the Nameless (3230).',
				'Already-killed bosses may spawn as Shadows with loot cleared until their respawn timer expires.',
			),
		),
		'phases' => array(),
	);

	$catalog['phases'][] = array(
		'id' => 'phase1',
		'title' => 'Phase 1 — Five elemental trials',
		'script_key' => 'phase1',
		'summary' => 'Entering a trial region starts a ~44s timer, then Events hub signals 111/121/131/141/151. All five trials must complete before Phase 2.',
		'boss_count' => 5,
		'trials' => array(
			array(
				'id' => 'phase1earth',
				'title' => 'Earth (Terlok)',
				'script_file' => 'potimeb/encounters/Phase1Earth.lua',
				'signal' => 111,
				'boss_id' => 223032,
				'boss_name' => 'Terlok of Earth',
				'npcs' => array(
					array('id' => 223030, 'role' => 'trash', 'note' => 'a pile of living rubble (3 start)'),
					array('id' => 223031, 'role' => 'trash', 'note' => 'a rock shaped assassin (2–4 per rubble death)'),
					array('id' => 223032, 'role' => 'boss', 'note' => 'Terlok of Earth / Shadow of Terlok'),
				),
				'steps' => array(
					'Three living rubble spawn on trial start.',
					'Each rubble death spawns 2–4 rock assassins.',
					'Six assassin deaths spawn Terlok.',
					'Trial clears when rubble and Terlok are both dead (kill counter matches spawn count).',
				),
				'hp_events' => array(),
				'abilities' => array(),
				'shadow' => true,
			),
			array(
				'id' => 'phase1air',
				'title' => 'Air (Neimon)',
				'script_file' => 'potimeb/encounters/Phase1Air.lua',
				'signal' => 121,
				'boss_id' => 223044,
				'boss_name' => 'Neimon of Air',
				'npcs' => array(
					array('id' => 223038, 'role' => 'trash', 'note' => 'An Air Phoenix Noble (war)'),
					array('id' => 223039, 'role' => 'trash', 'note' => 'An Air Phoenix Noble (rogue)'),
					array('id' => 223040, 'role' => 'trash', 'note' => 'An Air Phoenix Noble (wizard)'),
					array('id' => 223041, 'role' => 'trash', 'note' => 'Servitor of Xegony (war)'),
					array('id' => 223042, 'role' => 'trash', 'note' => 'Servitor of Xegony (rogue)'),
					array('id' => 223043, 'role' => 'trash', 'note' => 'Servitor of Xegony (wizard)'),
					array('id' => 223044, 'role' => 'boss', 'note' => 'Neimon of Air / Shadow of Neimon'),
				),
				'steps' => array(
					'Four random Air Phoenix Nobles spawn.',
					'Each noble death spawns one Servitor of Xegony (initially untouchable).',
					'Fourth noble death unlocks all servitors and spawns Neimon.',
					'Neimon of Air (223044) casts Caustic Aura (3745) on spawn.',
					'Trial success at 9 total kills (4 nobles + 4 servitors + Neimon of Air (223044)).',
				),
				'hp_events' => array(),
				'abilities' => array(
					array('spell_id' => 3745, 'label' => 'on Neimon spawn'),
				),
				'shadow' => true,
			),
			array(
				'id' => 'phase1undead',
				'title' => 'Undead (Rythor)',
				'script_file' => 'potimeb/encounters/Phase1Undead.lua',
				'signal' => 131,
				'boss_id' => 223029,
				'boss_name' => 'Rythor of the Undead',
				'npcs' => array(
					array('id' => 223019, 'role' => 'trash', 'note' => 'undead guardian W1 L64 (×3)'),
					array('id' => 223020, 'role' => 'trash', 'note' => 'undead guardian W2 war L65'),
					array('id' => 223021, 'role' => 'trash', 'note' => 'undead guardian W2 rogue L65'),
					array('id' => 223022, 'role' => 'trash', 'note' => 'undead guardian W2 necro L65'),
					array('id' => 223023, 'role' => 'trash', 'note' => 'undead guardian W2 wiz L65'),
					array('id' => 223024, 'role' => 'trash', 'note' => 'undead guardian W3 war L66'),
					array('id' => 223025, 'role' => 'trash', 'note' => 'undead guardian W3 monk L66'),
					array('id' => 223026, 'role' => 'trash', 'note' => 'undead guardian W3 necro L66'),
					array('id' => 223027, 'role' => 'trash', 'note' => 'undead guardian W3 wiz L66'),
					array('id' => 223028, 'role' => 'add', 'note' => 'undead protector (boss wave)'),
					array('id' => 223029, 'role' => 'boss', 'note' => 'Rythor / Shadow of Rythor (starts invulnerable)'),
				),
				'steps' => array(
					'Rythor + 3 wave-1 guardians spawn; Rythor/protectors start invulnerable.',
					'3 kills → protector + 4 ChooseRandom wave-2 guardians.',
					'7 kills → second protector + 4 ChooseRandom wave-3 guardians.',
					'11 kills → unlock Rythor and protectors (aggro / harmable).',
					'14 kills → trial success.',
				),
				'hp_events' => array(),
				'abilities' => array(),
				'shadow' => true,
			),
			array(
				'id' => 'phase1water',
				'title' => 'Water (Anar)',
				'script_file' => 'potimeb/encounters/Phase1Water.lua',
				'signal' => 141,
				'boss_id' => 223037,
				'boss_name' => 'Anar of Water',
				'npcs' => array(
					array('id' => 223035, 'role' => 'trash', 'note' => 'triloun gatherer (wizard)'),
					array('id' => 223036, 'role' => 'trash', 'note' => 'triloun gatherer (enchanter)'),
					array('id' => 223033, 'role' => 'add', 'note' => 'deepwater triloun (monk) — HP add'),
					array('id' => 223034, 'role' => 'add', 'note' => 'deepwater triloun (rogue) — HP add'),
					array('id' => 223037, 'role' => 'boss', 'note' => 'Anar of Water / Shadow of Anar'),
				),
				'steps' => array(
					'Anar + 2 triloun gatherers spawn (Anar is fightable immediately).',
					'At 90% and 45% HP Anar of Water (223037) spawns a deepwater triloun (223033) and deepwater triloun (223034).',
					'At 20% HP Anar of Water (223037) emotes and raises melee (min_hit 350 / max_hit 1300; base 295 / 1150).',
					'Trial success when ≥7 kills and Anar of Water (223037) + all triloun types are clear.',
				),
				'hp_events' => array(
					array('pct' => 90, 'text' => 'Spawn deepwater triloun (223033) + deepwater triloun (223034)'),
					array('pct' => 45, 'text' => 'Spawn deepwater triloun (223033) + deepwater triloun (223034) again'),
					array('pct' => 20, 'text' => 'Emote + min_hit 350 / max_hit 1300'),
				),
				'abilities' => array(),
				'shadow' => true,
			),
			array(
				'id' => 'phase1fire',
				'title' => 'Fire (Kazrok)',
				'script_file' => 'potimeb/encounters/Phase1Fire.lua',
				'signal' => 151,
				'boss_id' => 223018,
				'boss_name' => 'Kazrok of Fire',
				'npcs' => array(
					array('id' => 223009, 'role' => 'trash', 'note' => 'flame mephit war'),
					array('id' => 223010, 'role' => 'trash', 'note' => 'flame mephit wiz'),
					array('id' => 223011, 'role' => 'add', 'note' => 'flame mephit (boss HP add)'),
					array('id' => 223012, 'role' => 'trash', 'note' => 'inferno mephit war'),
					array('id' => 223013, 'role' => 'trash', 'note' => 'inferno mephit rogue'),
					array('id' => 223014, 'role' => 'trash', 'note' => 'inferno mephit SK'),
					array('id' => 223015, 'role' => 'trash', 'note' => 'inferno mephit wiz'),
					array('id' => 223016, 'role' => 'trash', 'note' => 'inferno mephit mag'),
					array('id' => 223017, 'role' => 'add', 'note' => 'inferno mephit (boss HP add)'),
					array('id' => 223018, 'role' => 'boss', 'note' => 'Kazrok / Shadow of Kazrok (starts invulnerable)'),
				),
				'steps' => array(
					'Kazrok + left/mid/right flame mephits spawn; Kazrok invulnerable until 9 kills.',
					'Left/mid/right flame deaths each spawn a specific pair of inferno mephits.',
					'At 9 kills Kazrok of Fire (223018) unlocks and casts Pyrokinetic Aura (3741).',
					'HP 75 / 50 / 25 each spawn 2 ChooseRandom flame/inferno boss-adds.',
					'Trial success at 16 kills.',
				),
				'hp_events' => array(
					array('pct' => 75, 'text' => '2× ChooseRandom flame/inferno add'),
					array('pct' => 50, 'text' => '2× ChooseRandom flame/inferno add'),
					array('pct' => 25, 'text' => '2× ChooseRandom flame/inferno add'),
				),
				'abilities' => array(
					array('spell_id' => 3741, 'label' => 'when Kazrok unlocks'),
				),
				'shadow' => true,
			),
		),
	);

	$catalog['phases'][] = array(
		'id' => 'phase2',
		'title' => 'Phase 2 — Combined halls',
		'script_key' => 'phase2',
		'script_file' => 'potimeb/encounters/Phase2.lua',
		'signal' => 201,
		'summary' => 'Three wings: Earth+Air (TOP), Undead (MID), Water+Fire (BOT). Top/bot bosses path on grids and unlock nearby trash. Completes via signal 7 when ≥54 kills and all 5 nameds are dead.',
		'boss_count' => 5,
		'bosses' => array(
			array('id' => 223075, 'name' => 'Windshapen Warlord of Air', 'wing' => 'TOP (Earth+Air)'),
			array('id' => 223072, 'name' => 'Earthen Overseer', 'wing' => 'TOP (Earth+Air)'),
			array('id' => 223076, 'name' => 'Ralthos Enrok', 'wing' => 'MID (Undead)'),
			array('id' => 223074, 'name' => 'War Shapen Emissary', 'wing' => 'BOT (Water+Fire)'),
			array('id' => 223073, 'name' => 'Gutripping War Beast', 'wing' => 'BOT (Water+Fire)'),
		),
		'trash' => array(
			'TOP' => array(223045, 223046, 223047, 223048, 223049, 223050, 223051, 223052, 223053, 223054),
			'MID' => array(223055, 223056, 223057, 223058, 223059),
			'BOT' => array(223060, 223061, 223062, 223063, 223064, 223065, 223066, 223067, 223068, 223069, 223070, 223071),
		),
		'steps' => array(
			'Signal 201 starts Phase 2 with per-boss shadow flags from P1.',
			'TOP/BOT nameds activate trash via waypoint grids (special abilities 24/25/35 off + body type).',
			'MID undead wave chain leads to Ralthos.',
			'Ralthos Enrok (223076) HP 75% and 25%: each spawns 2× a summoned guardian (223059).',
			'≥54 kills and all five nameds dead → controller signal 7 → Phase 3 dialog.',
		),
		'hp_events' => array(
			array('npc_id' => 223076, 'pct' => 75, 'text' => '2× a summoned guardian (223059)'),
			array('npc_id' => 223076, 'pct' => 25, 'text' => '2× a summoned guardian (223059)'),
		),
		'shadow' => true,
	);

	$p3Waves = array(
		array(1, 'Zek', array(223084, 223083), array(223079, 223080, 223081, 223082), 'A Ferocious Warboar, Deathbringer Blackheart'),
		array(2, 'Plaguebringer', array(223090, 223091), array(223085, 223086, 223087, 223088, 223089), 'Xeroan Xi`Geruonask, Kraksmaal Fir`Dethsalsin'),
		array(3, 'Zek L70', array(223096, 223097), array(223092, 223093, 223094, 223095), 'A Deadly Warboar, Deathbringer Skullsmash'),
		array(4, 'Faceless', array(223101, 223105), array(223098, 223099, 223100, 223102, 223103, 223104, 223135), 'Herlsoakian, Sinrunal Gorgedreal'),
		array(5, 'Warboar / Minion', array(223109, 223108), array(223106, 223107, 223092, 223094), 'Deathbringer Rianit, A Needletusk Warboar'),
		array(6, 'Hate / Innoruuk', array(223115, 223116), array(223110, 223111, 223112, 223113, 223114), 'Xerskel Gerodnsal, Dersool Fal`Giersnaol'),
		array(7, 'Nightmare / Terris', array(223124, 223123), array(223117, 223118, 223119, 223120, 223121, 223122), 'Undead Squad Leader, Dark Knight of Terris'),
		array(8, 'Saryrn', array(223132, 223131), array(223125, 223126, 223127, 223128, 223129, 223130), 'Champion of Torment, Dreamwarp'),
		array(9, 'Final rocks', array(223134, 223133), array(), 'Avatar of the Elements, Supernatural Guardian'),
	);
	$waves = array();
	foreach ($p3Waves as $w) {
		$waves[] = array(
			'num' => $w[0],
			'theme' => $w[1],
			'boss_ids' => $w[2],
			'trash_ids' => $w[3],
			'boss_names' => $w[4],
			'note' => $w[0] < 9
				? '2 bosses (start untouchable) + 8 trash; clear 10 kills to advance.'
				: 'Bosses only — no trash wave.',
		);
	}
	$catalog['phases'][] = array(
		'id' => 'phase3',
		'title' => 'Phase 3 — God army waves',
		'script_key' => 'phase3',
		'script_file' => 'potimeb/encounters/Phase3.lua',
		'signal' => 301,
		'summary' => 'Nine waves, 18 bosses. Waves 1–8: two bosses + eight trash (10 kills → next). Wave 9: Avatar of the Elements + Supernatural Guardian. Anti-kite hate-link when more than 4 wave mobs are engaged.',
		'boss_count' => 18,
		'waves' => $waves,
		'steps' => array(
			'Signal 301 starts; waves 1–8 bosses spawn untouchable while their trash is active.',
			'Clear each wave’s 10 mobs to unlock/advance; wave 9 is the two final rock bosses.',
			'All 18 bosses dead → Phase 4 dialog (+1.25h time).',
		),
		'shadow' => true,
	);

	$catalog['phases'][] = array(
		'id' => 'phase4',
		'title' => 'Phase 4 — Lesser gods',
		'script_key' => 'phase4',
		'script_file' => 'potimeb/encounters/Phase4.lua',
		'signal' => 401,
		'summary' => 'Saryrn (223003), Terris Thule (223002), Tallon Zek (223001), Vallon Zek (223000). Leash + Balance of the Nameless (3230); adds wipe if a boss resets above 98% HP. +1 hour per living god when phase starts.',
		'boss_count' => 4,
		'gods' => array(
			array(
				'id' => 223003,
				'name' => 'Saryrn',
				'hp_events' => array(
					array('pct' => 95, 'text' => '2× Mouth of Insanity (223136) + 2× Mouth of Dementia (223137)'),
					array('pct' => 50, 'text' => '2× Tormentor (223139) + 2× Twisted Tormentor (223138)'),
					array('pct' => 10, 'text' => 'One of each add type'),
				),
				'notes' => array('Leash ~140 from spawn.'),
			),
			array(
				'id' => 223002,
				'name' => 'Terris Thule',
				'hp_events' => array(
					array('pct' => 90, 'text' => '2× Summoned Guardian (223141) + 2× Phantasm (223140)'),
					array('pct' => 50, 'text' => '2× Summoned Knight (223142) + 2× Nightmare Knight (223143)'),
					array('pct' => 10, 'text' => 'One of each add type'),
				),
				'notes' => array('Leash ~130 from spawn.'),
			),
			array(
				'id' => 223001,
				'name' => 'Tallon Zek',
				'hp_events' => array(),
				'notes' => array(
					'Cast rate set to 75% (faster barbs).',
					'Leash if X < 250 (pulled toward Vallon side).',
				),
			),
			array(
				'id' => 223000,
				'name' => 'Vallon Zek',
				'hp_events' => array(
					array('pct' => 50, 'text' => '2× Fake Vallon (223144)'),
				),
				'notes' => array('Same X < 250 leash as Tallon.'),
			),
		),
		'steps' => array(
			'Signal 401 spawns all four gods.',
			'Kill all four → Phase 5 dialog; sundial / portal doors unlock with zonePhase.',
		),
	);

	$catalog['phases'][] = array(
		'id' => 'phase5',
		'title' => 'Phase 5 — Greater gods',
		'script_key' => 'phase5',
		'script_file' => 'potimeb/encounters/Phase5.lua',
		'signal' => 501,
		'summary' => 'Cazic-Thule (223004), Bertoxxulous (223005), Rallos Zek (223006), Innoruuk (223007) spawn invulnerable until their wing trash is cleared. Bertox/Rallos must finish their power-up states or the corpse is stripped and depops.',
		'boss_count' => 4,
		'gods' => array(
			array(
				'id' => 223004,
				'name' => 'Cazic-Thule',
				'trash_ids' => array(223148, 223149),
				'trash_note' => 'phoboplasm + Amygdalan knight',
				'hp_events' => array(),
				'stat_ladder' => array(),
				'notes' => array('No scripted HP power-up; trash unlock only.'),
			),
			array(
				'id' => 223005,
				'name' => 'Bertoxxulous',
				'trash_ids' => array(223145, 223146, 223147),
				'trash_note' => 'Guardian of Pestilence / Firebone Caster / Guardian of the Crypt',
				'hp_events' => array(
					array('pct' => 91, 'text' => 'state 2'),
					array('pct' => 71, 'text' => 'state 3'),
					array('pct' => 56, 'text' => 'state 4'),
					array('pct' => 46, 'text' => 'state 5'),
					array('pct' => 31, 'text' => 'state 6'),
					array('pct' => 11, 'text' => 'state 7 (must end here / AC 500 or loot stripped)'),
				),
				'stat_ladder' => array(
					array('state' => 1, 'mr' => 450, 'fr' => 375, 'cr' => 375, 'pr' => 360, 'dr' => 360, 'accuracy' => -50, 'ac' => 200, 'min_hit' => 935, 'max_hit' => 1600),
					array('state' => 2, 'mr' => 350, 'fr' => 300, 'cr' => 300, 'pr' => 275, 'dr' => 275, 'accuracy' => 50, 'ac' => 300, 'min_hit' => 1040, 'max_hit' => 1800),
					array('state' => 3, 'mr' => 250, 'fr' => 200, 'cr' => 200, 'pr' => 180, 'dr' => 180, 'accuracy' => 170, 'ac' => 500, 'min_hit' => 1145, 'max_hit' => 2000),
					array('state' => 4, 'mr' => 150, 'fr' => 150, 'cr' => 150, 'pr' => 130, 'dr' => 130, 'accuracy' => 320, 'ac' => 600, 'min_hit' => 1250, 'max_hit' => 2200),
					array('state' => 5, 'mr' => 200, 'fr' => 175, 'cr' => 175, 'pr' => 160, 'dr' => 160, 'accuracy' => 275, 'ac' => 650, 'min_hit' => 1145, 'max_hit' => 2000),
					array('state' => 6, 'mr' => 250, 'fr' => 200, 'cr' => 200, 'pr' => 180, 'dr' => 180, 'accuracy' => 200, 'ac' => 600, 'min_hit' => 1040, 'max_hit' => 1800),
					array('state' => 7, 'mr' => 300, 'fr' => 250, 'cr' => 250, 'pr' => 230, 'dr' => 230, 'accuracy' => 65, 'ac' => 500, 'min_hit' => 940, 'max_hit' => 1700),
				),
				'notes' => array('Must die in bertoxState 7 with AC 500 or corpse ClearItemList + depop.'),
			),
			array(
				'id' => 223006,
				'name' => 'Rallos Zek',
				'trash_ids' => array(223150, 223151),
				'trash_note' => 'Fierce War Boar + Decorin Brawler',
				'hp_events' => array(
					array('pct' => 91, 'text' => 'state 2 — summoned boars/minions; rampage 5%; AC 350'),
					array('pct' => 76, 'text' => 'state 3 — more adds; AC 450'),
					array('pct' => 51, 'text' => 'state 4 — wild rampage 1%; AC 550'),
					array('pct' => 26, 'text' => 'state 5 — flurry 5%, wild rampage; AC 750 (required end state)'),
				),
				'stat_ladder' => array(
					array('state' => 1, 'note' => 'baseline after unlock'),
					array('state' => 2, 'ac' => 350, 'atk' => -100, 'special' => 'rampage 5%; flurry/wild off'),
					array('state' => 3, 'ac' => 450, 'atk' => 200, 'special' => 'rampage 5%'),
					array('state' => 4, 'ac' => 550, 'atk' => 400, 'special' => 'wild rampage 1% + rampage 5%'),
					array('state' => 5, 'ac' => 750, 'atk' => 800, 'special' => 'flurry 5% + wild rampage 1%; rampage off'),
				),
				'add_ids' => array(223154, 223155),
				'notes' => array('Must die in rzState 5 with AC 750 or corpse stripped + depop.'),
			),
			array(
				'id' => 223007,
				'name' => 'Innoruuk',
				'trash_ids' => array(223152, 223153),
				'trash_note' => 'Cleric of Innoruuk + abhorrent',
				'hp_events' => array(
					array('pct' => 91, 'text' => 'arm / next at 81'),
					array('pct' => 81, 'text' => '2× guardian of the dark prince (223156) + 1× hatebringer (223157)'),
					array('pct' => 21, 'text' => '2× guardian + 2× hatebringer'),
				),
				'stat_ladder' => array(),
				'notes' => array(),
			),
		),
		'steps' => array(
			'Signal 501 spawns gods invulnerable + wing trash.',
			'Clear a god’s trash types → that god becomes attackable.',
			'All four dead → Phase 6 / Quarm dialog (+2h).',
		),
	);

	$catalog['phases'][] = array(
		'id' => 'phase6',
		'title' => 'Phase 6 — Quarm',
		'script_key' => 'phase6',
		'script_file' => 'potimeb/encounters/Phase6.lua',
		'signal' => 601,
		'summary' => 'Quarm (223008) + egg (223161). Dial door 51 moves Quarm into the fight. Head explosions change resists/AC and phase AoE. Must die in state 4 (AC 1000) or loot is stripped.',
		'boss_count' => 1,
		'npcs' => array(
			array('id' => 223008, 'role' => 'boss', 'note' => 'Quarm'),
			array('id' => 223158, 'role' => 'add', 'note' => 'Vortex (periodic; ranger long-range punishment)'),
			array('id' => 223161, 'role' => 'object', 'note' => 'Egg (Zebuxoruk prison) — attackable after Quarm dies'),
			array('id' => 223159, 'role' => 'npc', 'note' => 'Zebuxoruk — egg death'),
			array('id' => 223160, 'role' => 'npc', 'note' => 'Druzzil Ro — ports raid to Plane of Knowledge'),
		),
		'steps' => array(
			'Signal 601 spawns Quarm (stats state 1) and the egg.',
			'Click Quarm dial (door 51) → Quarm MoveTo fight area.',
			'Combat: AoE timer ~10–25s; vortices every 25s (including on rangers 400–500 range).',
			'~75% (random 73–77): red head → state 2 (cold FR/CR swap, Drakeen Vortex (2380)).',
			'~50% (48–52): blue head → state 3 (Timeforged Airblast III (3777) stun, AC 200).',
			'~25% (23–27): white head → state 4 (Venomed Mist (3770), AC 1000).',
			'Quarm (223008) death → egg (223161) attackable → Zebuxoruk (223159) dialog → Druzzil Ro (223160) → Plane of Knowledge; instance ~1h left.',
		),
		'hp_events' => array(
			array('pct' => '~75', 'text' => 'Red head explodes → state 2; phase AoE Drakeen Vortex (2380)'),
			array('pct' => '~50', 'text' => 'Blue head explodes → state 3; phase AoE Timeforged Airblast III (3777)'),
			array('pct' => '~25', 'text' => 'White head explodes → state 4; phase AoE Venomed Mist (3770)'),
		),
		'stat_ladder' => array(
			array('state' => 1, 'mr' => 300, 'fr' => 400, 'cr' => 300, 'pr' => 280, 'dr' => 250, 'ac' => 400, 'phase_spell' => 'Cinderblast of Time (3781) / Dissention of Water (3779) / Epoch Conviction (3767) / Infernal Flames (3768)'),
			array('state' => 2, 'mr' => 300, 'fr' => 200, 'cr' => 400, 'pr' => 280, 'dr' => 250, 'ac' => 400, 'phase_spell' => 'Drakeen Vortex (2380)'),
			array('state' => 3, 'mr' => 400, 'fr' => 300, 'cr' => 175, 'pr' => 400, 'dr' => 200, 'ac' => 200, 'phase_spell' => 'Timeforged Airblast III (3777)'),
			array('state' => 4, 'mr' => 200, 'fr' => 200, 'cr' => 200, 'pr' => 200, 'dr' => 400, 'ac' => 1000, 'phase_spell' => 'Venomed Mist (3770); Breath of the Fallen (2307)'),
		),
		'abilities' => array(
			array('spell_id' => 2380, 'label' => 'state 2 phase AoE'),
			array('spell_id' => 3777, 'label' => 'state 3 phase AoE'),
			array('spell_id' => 3770, 'label' => 'state 4 phase AoE'),
			array('spell_id' => 3767, 'label' => 'Epoch Conviction'),
			array('spell_id' => 3768, 'label' => 'Infernal Flames'),
			array('spell_id' => 3781, 'label' => 'Cinderblast of Time'),
			array('spell_id' => 3779, 'label' => 'Dissention of Water'),
			array('spell_id' => 2307, 'label' => 'Breath of the Fallen (state 4)'),
			array('spell_id' => 3230, 'label' => 'on head break / leash'),
		),
		'notes' => array(
			'During Quarm states 2–4, potimea dial zoners lose run-speed buffs.',
			'Must die in state 4 / AC 1000 or corpse ClearItemList + depop.',
		),
	);

	return $catalog;
}

/**
 * Map encounter script basename → catalog phase/trial slice for walkthroughs.
 *
 * @param string $scriptFile
 * @return array|null {phase, trial?}
 */
function potimeb_guide_section_for_script($scriptFile) {
	$norm = str_replace('\\', '/', (string)$scriptFile);
	if (!preg_match('#(?:^|/)encounters/(Phase[1-6]\w*)\.lua$#i', $norm, $m)) {
		return null;
	}
	$key = strtolower($m[1]);
	$cat = potimeb_guide_catalog();
	foreach ($cat['phases'] as $phase) {
		if (!empty($phase['trials'])) {
			foreach ($phase['trials'] as $trial) {
				if (strtolower($trial['id']) === $key) {
					return array('phase' => $phase, 'trial' => $trial);
				}
			}
		}
		$sf = isset($phase['script_file']) ? strtolower(basename($phase['script_file'], '.lua')) : '';
		if ($sf === $key || (isset($phase['script_key']) && $phase['script_key'] === $key)) {
			return array('phase' => $phase, 'trial' => null);
		}
	}
	return null;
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
				'Phase 1 Earth trial boss (Terlok of Earth). Three living rubble spawn; each death spawns 2–4 rock assassins; six assassin deaths pop Terlok. Trial clears when rubble + boss are dead.', $script);
			potimeb_overlay_note($parsed, 223032, 'shadow', 'note',
				'Already-killed / shadow status clears loot on spawn (ClearItemList).', $script);
			potimeb_overlay_note($parsed, 223030, 'phase', 'note',
				'Phase 1 Earth: living rubble; death spawns 2–4 rock assassins toward Terlok.', $script);
			potimeb_overlay_note($parsed, 223031, 'phase', 'note',
				'Phase 1 Earth: rock assassin; six deaths unlock Terlok of Earth.', $script);
			break;

		case 'phase1air':
			potimeb_overlay_note($parsed, 223044, 'phase', 'note',
				'Phase 1 Air trial boss (Neimon of Air). Four nobles each spawn a Servitor; fourth noble unlocks servitors + Neimon. Neimon casts Caustic Aura (3745). Success at 9 total kills (nobles + servitors + boss).', $script);
			potimeb_overlay_note($parsed, 223044, 'shadow', 'note',
				'Already-killed / shadow status clears loot on spawn (ClearItemList).', $script);
			break;

		case 'phase1undead':
			potimeb_overlay_note($parsed, 223029, 'phase', 'note',
				'Phase 1 Undead trial boss (Rythor). Starts invulnerable with 3 W1 guardians. Kill gates: 3 → protector + W2; 7 → protector + W3; 11 → unlock boss/protectors; 14 → trial success.', $script);
			potimeb_overlay_note($parsed, 223029, 'shadow', 'note',
				'Already-killed / shadow status clears loot on spawn (ClearItemList).', $script);
			potimeb_overlay_note($parsed, 223028, 'phase', 'note',
				'Phase 1 Undead: undead protector add during wave unlocks toward Rythor.', $script);
			break;

		case 'phase1water':
			potimeb_overlay_note($parsed, 223037, 'phase', 'note',
				'Phase 1 Water trial boss (Anar of Water). Spawns with gatherers. HP 90% / 45% spawn deepwater triloun; HP 20% raises min_hit 350 / max_hit 1300 (from 295 / 1150). Success when ≥7 kills and all triloun + Anar clear.', $script);
			potimeb_overlay_note($parsed, 223037, 'shadow', 'note',
				'Already-killed / shadow status clears loot on spawn (ClearItemList).', $script);
			break;

		case 'phase1fire':
			potimeb_overlay_note($parsed, 223018, 'phase', 'note',
				'Phase 1 Fire trial boss (Kazrok of Fire). Starts invulnerable. Left/mid/right flame deaths spawn inferno pairs; 9 kills unlock + Pyrokinetic Aura (3741). HP 75/50/25 spawn ChooseRandom flame/inferno adds. Success at 16 kills.', $script);
			potimeb_overlay_note($parsed, 223018, 'shadow', 'note',
				'Already-killed / shadow status clears loot on spawn (ClearItemList).', $script);
			break;

		case 'phase2':
			$p2 = array(
				223075 => 'Phase 2 named: Windshapen Warlord of Air (TOP Earth+Air). Paths on grid; unlocks nearby trash. Death signals controller 2;1.',
				223072 => 'Phase 2 named: Earthen Overseer (TOP). Paths on grid; unlocks nearby trash. Death signals 2;2.',
				223076 => 'Phase 2 named: Ralthos Enrok (MID undead). HP 75% and 25% each spawn 2× a_summoned_guardian (223059). Death signals 2;3.',
				223074 => 'Phase 2 named: War Shapen Emissary (BOT Water/Fire). Paths on grid. Death signals 2;4.',
				223073 => 'Phase 2 named: Gutripping War Beast (BOT). Paths on grid. Death signals 2;5.',
			);
			foreach ($p2 as $id => $text) {
				potimeb_overlay_note($parsed, $id, 'phase', 'note', $text, $script);
				potimeb_overlay_note($parsed, $id, 'shadow', 'note',
					'Shadow / already-killed status clears loot on activation (ClearItemList).', $script);
			}
			potimeb_overlay_note($parsed, 223059, 'phase', 'note',
				'Phase 2: a_summoned_guardian — Ralthos HP add (also used in MID wing table).', $script);
			break;

		case 'phase3':
			$p3 = array(
				223084 => 'Phase 3 wave 1 named: A Ferocious Warboar (kill-gated waves; 2 bosses + 8 trash).',
				223083 => 'Phase 3 wave 1 named: Deathbringer Blackheart.',
				223090 => 'Phase 3 wave 2 named: Xeroan Xi`Geruonask (Plaguebringer theme).',
				223091 => 'Phase 3 wave 2 named: Kraksmaal Fir`Dethsalsin.',
				223096 => 'Phase 3 wave 3 named: A Deadly Warboar.',
				223097 => 'Phase 3 wave 3 named: Deathbringer Skullsmash.',
				223101 => 'Phase 3 wave 4 named: Herlsoakian (Faceless).',
				223105 => 'Phase 3 wave 4 named: Sinrunal Gorgedreal.',
				223109 => 'Phase 3 wave 5 named: Deathbringer Rianit.',
				223108 => 'Phase 3 wave 5 named: A Needletusk Warboar.',
				223115 => 'Phase 3 wave 6 named: Xerskel Gerodnsal (Hate).',
				223116 => 'Phase 3 wave 6 named: Dersool Fal`Giersnaol.',
				223124 => 'Phase 3 wave 7 named: Undead Squad Leader (Terris).',
				223123 => 'Phase 3 wave 7 named: Dark Knight of Terris.',
				223132 => 'Phase 3 wave 8 named: Champion of Torment (Saryrn).',
				223131 => 'Phase 3 wave 8 named: Dreamwarp.',
				223134 => 'Phase 3 wave 9 final: Avatar of the Elements (bosses only).',
				223133 => 'Phase 3 wave 9 final: Supernatural Guardian.',
			);
			foreach ($p3 as $id => $text) {
				potimeb_overlay_note($parsed, $id, 'phase', 'note', $text, $script);
				potimeb_overlay_note($parsed, $id, 'shadow', 'note',
					'Shadow name / already-killed status may clear loot on spawn (ClearItemList).', $script);
			}
			break;

		case 'phase4':
			$p4 = array(
				223003 => 'Phase 4 god: Saryrn. HP 95% → 2 Insanity + 2 Dementia; 50% → 2 Tormentor + 2 Twisted; 10% → one of each. Leash ~140.',
				223002 => 'Phase 4 god: Terris Thule. HP 90% → 2 Guardian + 2 Phantasm; 50% → 2 Knight + 2 Nightmare; 10% → one of each. Leash ~130.',
				223001 => 'Phase 4 god: Tallon Zek. Cast rate 75%; leashes if X < 250.',
				223000 => 'Phase 4 god: Vallon Zek. HP 50% → 2 Fake Vallon (223144); leashes if X < 250.',
			);
			foreach ($p4 as $id => $text) {
				potimeb_overlay_note($parsed, $id, 'phase', 'note', $text, $script);
			}
			potimeb_overlay_note($parsed, 223144, 'phase', 'note',
				'Phase 4: fake Vallon of Zek add (HP 50% from Vallon).', $script);
			break;

		case 'phase5':
			potimeb_overlay_note($parsed, 223004, 'phase', 'note',
				'Phase 5 god: Cazic-Thule. Invulnerable until phoboplasm (223148) + Amygdalan (223149) trash clear. No HP power-up ladder.', $script);
			potimeb_overlay_note($parsed, 223005, 'phase', 'note',
				'Phase 5 god: Bertoxxulous. Trash unlock then HP 91→71→56→46→31→11 cycles BERTOX_STATE resists/AC/hits. Must die in state 7 / AC 500 or loot stripped.', $script);
			potimeb_overlay_note($parsed, 223006, 'phase', 'note',
				'Phase 5 god: Rallos Zek. HP 91/76/51/26 spawn boar/minion adds and escalate rampage/flurry/ATK/AC. Must die in state 5 / AC 750 or loot stripped.', $script);
			potimeb_overlay_note($parsed, 223007, 'phase', 'note',
				'Phase 5 god: Innoruuk. Trash unlock; HP 81 → 2 guardian + 1 hatebringer; HP 21 → 2+2.', $script);
			break;

		case 'phase6':
			potimeb_overlay_note($parsed, 223008, 'phase', 'note',
				'Phase 6: Quarm. Dial 51 engages. Heads at ~75/~50/~25 change QUARM_STATE resists/AC and phase AoE. Must die in state 4 / AC 1000 or loot cleared. Vortices every 25s.', $script);
			potimeb_overlay_note($parsed, 223161, 'phase', 'note',
				'Phase 6: Quarm egg. Becomes attackable after Quarm dies; egg death spawns Zebuxoruk.', $script);
			potimeb_overlay_note($parsed, 223159, 'phase', 'note',
				'Phase 6: Zebuxoruk. Spawned on egg death; dialog then waypoint spawns Druzzil Ro and timeline reset / port out.', $script);
			potimeb_overlay_note($parsed, 223160, 'phase', 'note',
				'Phase 6: Druzzil Ro. Appears during Zebuxoruk dialog; resets the timeline and ports the raid to Plane of Knowledge.', $script);
			potimeb_overlay_note($parsed, 223158, 'phase', 'note',
				'Phase 6: Quarm vortex add (depopped when Quarm dies; also punishes rangers at 400–500 range).', $script);
			break;

		default:
			return false;
	}

	$parsed['has_named_say_trade'] = true;
	$parsed['manual_overlay'] = 'potimeb_phases';
	return true;
}

/**
 * Build one curated spawn marker (spawn2 X/Y/Z). Controllers omitted.
 *
 * @return array{npc_id:int,x:float,y:float,z:float,label:string,role:string,becomes_targetable:bool}
 */
function potimeb_map_pt($npc_id, $x, $y, $z, $label, $role = 'trash', $becomes_targetable = false) {
	return array(
		'npc_id' => (int)$npc_id,
		'x' => (float)$x,
		'y' => (float)$y,
		'z' => (float)$z,
		'label' => (string)$label,
		'role' => (string)$role,
		'becomes_targetable' => (bool)$becomes_targetable,
	);
}

/**
 * Literal P1–P6 spawn pads from potimeb/encounters/Phase*.lua (no RNG / GetX).
 * Phase 3 is keyed by wave 1–9. Bosses that unlock via SetBodyType are flagged becomes_targetable.
 *
 * @return array
 */
function potimeb_map_spawns() {
	static $data = null;
	if ($data !== null) {
		return $data;
	}

	$p3BossLocs = array(
		1 => array(array(1230, 910), array(1230, 890)),
		2 => array(array(1260, 970), array(1260, 950)),
		3 => array(array(1230, 1330), array(1230, 1310)),
		4 => array(array(1260, 1270), array(1260, 1250)),
		5 => array(array(1280, 1030), array(1280, 1010)),
		6 => array(array(1280, 1210), array(1280, 1190)),
		7 => array(array(1300, 1150), array(1300, 1130)),
		8 => array(array(1300, 1090), array(1300, 1070)),
		9 => array(array(1563, 1110), array(1492, 1110)),
	);
	$p3BossIds = array(
		1 => array(223084, 223083),
		2 => array(223090, 223091),
		3 => array(223096, 223097),
		4 => array(223101, 223105),
		5 => array(223109, 223108),
		6 => array(223115, 223116),
		7 => array(223124, 223123),
		8 => array(223132, 223131),
		9 => array(223134, 223133),
	);
	$p3BossNames = array(
		1 => array('A Ferocious Warboar', 'Deathbringer Blackheart'),
		2 => array('Xeroan Xi`Geruonask', 'Kraksmaal Fir`Dethsalsin'),
		3 => array('A Deadly Warboar', 'Deathbringer Skullsmash'),
		4 => array('Herlsoakian', 'Sinrunal Gorgedreal'),
		5 => array('Deathbringer Rianit', 'A Needletusk Warboar'),
		6 => array('Xerskel Gerodnsal', 'Dersool Fal`Giersnaol'),
		7 => array('Undead Squad Leader', 'Dark Knight of Terris'),
		8 => array('Champion of Torment', 'Dreamwarp'),
		9 => array('Avatar of the Elements', 'Supernatural Guardian'),
	);
	// Trash pads from SPAWN_LOCS indices 3–10 (Lua 1-based pairs 3..10).
	$p3TrashPads = array(
		array(1200, 1185), array(1200, 1135), array(1200, 1085), array(1200, 1035),
		array(1150, 1185), array(1150, 1135), array(1150, 1085), array(1150, 1035),
	);
	$p3TrashIds = array(
		1 => array(223079, 223081, 223082, 223080, 223081, 223079, 223081, 223079),
		2 => array(223085, 223087, 223088, 223087, 223086, 223089, 223086, 223085),
		3 => array(223092, 223094, 223093, 223095, 223094, 223092, 223094, 223092),
		4 => array(223099, 223103, 223135, 223102, 223104, 223098, 223103, 223100),
		5 => array(223106, 223107, 223106, 223107, 223094, 223092, 223107, 223106),
		6 => array(223111, 223114, 223111, 223110, 223113, 223112, 223110, 223112),
		7 => array(223122, 223122, 223122, 223121, 223120, 223117, 223119, 223118),
		8 => array(223125, 223129, 223127, 223130, 223128, 223126, 223128, 223125),
		9 => array(),
	);

	$p3Waves = array();
	for ($w = 1; $w <= 9; $w++) {
		$pts = array();
		$zBoss = ($w === 9) ? 386.75 : 359.375;
		foreach ($p3BossLocs[$w] as $i => $xy) {
			$pts[] = potimeb_map_pt(
				$p3BossIds[$w][$i],
				$xy[0],
				$xy[1],
				$zBoss,
				$p3BossNames[$w][$i],
				'boss',
				true
			);
		}
		foreach ($p3TrashIds[$w] as $i => $tid) {
			if (!isset($p3TrashPads[$i])) {
				break;
			}
			$pts[] = potimeb_map_pt($tid, $p3TrashPads[$i][0], $p3TrashPads[$i][1], 357, 'Wave trash', 'trash', false);
		}
		$p3Waves[$w] = $pts;
	}

	// Phase 2: first XY of each MOBS row (Phase2.lua).
	$p2Rows = array(
		array(223047, 253, 1459, 493, 'An Elemental Stonefist'),
		array(223048, 300, 1439, 493, 'An Elemental Stonefist'),
		array(223049, 153, 1654, 493, 'An Elemental Stonefist'),
		array(223050, 151, 1684, 493, 'An Elemental Stonefist'),
		array(223045, 275, 1386, 493, 'An Unholy Rock Fiend'),
		array(223046, 251, 1413, 493, 'An Unholy Rock Fiend'),
		array(223051, 190, 1329, 494, 'Champion of Korascian'),
		array(223052, 190, 1358, 494, 'Champion of Korascian'),
		array(223053, 229, 1557, 493, 'Champion of Korascian'),
		array(223054, 269, 1626, 493, 'Champion of Korascian'),
		array(223075, 438, 1470, 499, 'Windshapen Warlord of Air', 'named', true),
		array(223072, 436, 1535, 499, 'Earthen Overseer', 'named', true),
		array(223055, 242, 1118, 497, 'an undead guardian'),
		array(223056, 114, 1140, 494, 'an undead guardian'),
		array(223057, 106, 1108, 494, 'an undead guardian'),
		array(223058, 289, 1087, 494, 'an undead guardian'),
		array(223059, 386, 1104, 496, 'a summoned guardian'),
		array(223076, 439, 1109, 500, 'Ralthos Enrok', 'named', true),
		array(223060, 130, 885, 496, 'A Crustacean Champion'),
		array(223061, 131, 907, 496, 'A Crustacean Champion'),
		array(223062, 207, 816, 496, 'A Deepwater Assassin'),
		array(223063, 232, 875, 494, 'A Deepwater Assassin'),
		array(223064, 212, 637, 496, 'A Ferocious Warboar'),
		array(223065, 243, 586, 496, 'A Ferocious Warboar'),
		array(223070, 132, 591, 496, 'A Fire Etched Doombringer'),
		array(223071, 141, 611, 496, 'A Fire Etched Doombringer'),
		array(223066, 166, 613, 496, 'A Smoldering Elemental'),
		array(223067, 174, 579, 496, 'A Smoldering Elemental'),
		array(223068, 173, 826, 496, 'A Watercrafted Hunter'),
		array(223069, 184, 860, 496, 'A Watercrafted Hunter'),
		array(223074, 109, 865, 500, 'War Shapen Emissary', 'named', true),
		array(223073, 105, 573, 500, 'Gutripping War Beast', 'named', true),
	);
	$p2Pts = array();
	foreach ($p2Rows as $r) {
		$role = isset($r[5]) ? $r[5] : 'trash';
		$bt = !empty($r[6]);
		$p2Pts[] = potimeb_map_pt($r[0], $r[1], $r[2], $r[3], $r[4], $role, $bt);
	}

	$p5Trash = array(
		223148 => array(-139, 207, 5.625, -122, 207, 5.625, -139, 194, 5.625, -122, 194, 5.625, -139, 179, 5.625, -122, 179, 5.625),
		223149 => array(-122, 166, 8.75, -139, 166, 8.75, -122, 152, 8.75, -139, 152, 8.75, -157, 194, 8.75, -157, 166, 8.75),
		223147 => array(-103, -133, 9.375, -132, -151, 9.375),
		223145 => array(-103, -151, 10, -120, -115, 10, -118, -133, 10, -116, -151, 10, -132, -133, 10),
		223146 => array(-146, -115, 10, -146, -133, 10, -146, -151, 10, -161, -133, 10, -161, -151, 10),
		223150 => array(80, -135, 6.25, 100, -135, 6.25, 80, -150, 6.25, 100, -150, 6.25, 120, -150, 6.25, 80, -163, 6.25),
		223151 => array(100, -163, 7.5, 80, -175, 7.5, 100, -175, 7.5, 120, -175, 7.5, 80, -186, 7.5, 100, -186, 7.5),
		223152 => array(120, 83, 4.375, 120, 103, 4.375, 139, 83, 4.375, 139, 103, 4.375, 139, 121, 4.375, 158, 83, 4.375),
		223153 => array(158, 103, 4.375, 177, 83, 4.375, 177, 103, 4.375, 177, 121, 4.375, 195, 83, 4.375, 195, 103, 4.375),
	);
	$p5Pts = array(
		potimeb_map_pt(223004, -255, 248, 27.501, 'Cazic-Thule', 'boss', false),
		potimeb_map_pt(223005, -303, -301, 35.626, 'Bertoxxulous', 'boss', false),
		potimeb_map_pt(223006, 274, -279, 18.751, 'Rallos Zek', 'boss', false),
		potimeb_map_pt(223007, 302, 309, 25, 'Innoruuk', 'boss', false),
		potimeb_map_pt(223156, 211, 303, 7.5, 'guardian of the dark prince', 'add', false),
		potimeb_map_pt(223156, 207, 232, 7.5, 'guardian of the dark prince', 'add', false),
		potimeb_map_pt(223157, 324, 210, 7.5, 'a hatebringer of Innoruuk', 'add', false),
		potimeb_map_pt(223157, 325, 268, 7.5, 'a hatebringer of Innoruuk', 'add', false),
	);
	foreach ($p5Trash as $nid => $flat) {
		for ($i = 0; $i + 2 < count($flat); $i += 3) {
			$p5Pts[] = potimeb_map_pt($nid, $flat[$i], $flat[$i + 1], $flat[$i + 2], 'Phase 5 trash', 'trash', false);
		}
	}

	$data = array(
		1 => array(
			'title' => 'Phase 1 — Five elemental trials',
			'points' => array(
				// Earth
				potimeb_map_pt(223030, 40, 1642, 495.308, 'a pile of living rubble', 'trash', false),
				potimeb_map_pt(223030, 65, 1608, 496, 'a pile of living rubble', 'trash', false),
				potimeb_map_pt(223030, 65, 1677, 496, 'a pile of living rubble', 'trash', false),
				potimeb_map_pt(223032, 71, 1646, 500, 'Terlok of Earth', 'boss', true),
				// Air
				potimeb_map_pt(223038, -10, 1336, 494.464, 'An Air Phoenix Noble', 'trash', false),
				potimeb_map_pt(223038, -10, 1373, 494.06, 'An Air Phoenix Noble', 'trash', false),
				potimeb_map_pt(223038, -58, 1336, 494.695, 'An Air Phoenix Noble', 'trash', false),
				potimeb_map_pt(223038, -58, 1373, 494.243, 'An Air Phoenix Noble', 'trash', false),
				potimeb_map_pt(223044, 68, 1355, 504, 'Neimon of Air', 'boss', true),
				// Undead (initial wave)
				potimeb_map_pt(223029, 68, 1109, 500, 'Rythor of the Undead', 'boss', true),
				potimeb_map_pt(223019, 44, 1082, 495, 'an undead guardian', 'trash', false),
				potimeb_map_pt(223019, 44, 1109, 495, 'an undead guardian', 'trash', false),
				potimeb_map_pt(223019, 44, 1135, 495, 'an undead guardian', 'trash', false),
				// Water
				potimeb_map_pt(223037, 68, 867, 500, 'Anar of Water', 'boss', false),
				potimeb_map_pt(223035, 49, 842, 496, 'a triloun gatherer', 'trash', false),
				potimeb_map_pt(223036, 49, 889, 496, 'a triloun gatherer', 'trash', false),
				// Fire
				potimeb_map_pt(223018, 68, 573, 504, 'Kazrok of Fire', 'boss', true),
				potimeb_map_pt(223010, 46, 542, 496, 'a flame mephit', 'trash', false),
				potimeb_map_pt(223009, 46, 571, 496, 'a flame mephit', 'trash', false),
				potimeb_map_pt(223010, 46, 604, 496, 'a flame mephit', 'trash', false),
			),
		),
		2 => array(
			'title' => 'Phase 2 — Combined halls',
			'points' => $p2Pts,
		),
		3 => array(
			'title' => 'Phase 3 — Nine waves',
			'waves' => $p3Waves,
		),
		4 => array(
			'title' => 'Phase 4 — Four gods',
			'points' => array(
				potimeb_map_pt(223003, -320, -316, 363.75, 'Saryrn', 'boss', false),
				potimeb_map_pt(223002, -310, 307, 380.25, 'Terris Thule', 'boss', false),
				potimeb_map_pt(223001, 405, -84, 370.625, 'Tallon Zek', 'boss', false),
				potimeb_map_pt(223000, 405, 75, 370.625, 'Vallon Zek', 'boss', false),
				potimeb_map_pt(223136, -349, -230, 354.375, 'Saryrn add pad', 'add', false),
				potimeb_map_pt(223136, -219, -348, 354.375, 'Saryrn add pad', 'add', false),
				potimeb_map_pt(223136, -325, -273, 357, 'Saryrn add pad', 'add', false),
				potimeb_map_pt(223136, -275, -330, 357, 'Saryrn add pad', 'add', false),
				potimeb_map_pt(223141, -245, 358, 353, 'Terris add pad', 'add', false),
				potimeb_map_pt(223141, -359, 209, 353, 'Terris add pad', 'add', false),
				potimeb_map_pt(223141, -205, 271, 352, 'Terris add pad', 'add', false),
				potimeb_map_pt(223141, -277, 208, 352, 'Terris add pad', 'add', false),
			),
		),
		5 => array(
			'title' => 'Phase 5 — Four gods',
			'points' => $p5Pts,
		),
		6 => array(
			'title' => 'Phase 6 — Quarm',
			'points' => array(
				potimeb_map_pt(223008, -401, -1106, 22, 'Quarm', 'boss', false),
				potimeb_map_pt(223161, -579, -1119, 60, 'Quarm egg', 'boss', true),
			),
		),
	);

	return $data;
}

/**
 * Curated spawn points for one phase (and optional P3 wave).
 *
 * @param int $phase 1–6
 * @param int $wave 1–9 (Phase 3 only)
 * @return array list of potimeb_map_pt rows
 */
function potimeb_map_points_for($phase, $wave = 1) {
	$phase = (int)$phase;
	$wave = (int)$wave;
	$data = potimeb_map_spawns();
	if (!isset($data[$phase])) {
		return array();
	}
	if ($phase === 3) {
		if ($wave < 1 || $wave > 9) {
			$wave = 1;
		}
		return isset($data[3]['waves'][$wave]) ? $data[3]['waves'][$wave] : array();
	}
	return isset($data[$phase]['points']) ? $data[$phase]['points'] : array();
}

/**
 * Convert curated potimeb map rows into Konva spawn points (urls + combat meta).
 *
 * @param array $raw_pts from potimeb_map_points_for
 * @return array
 */
function potimeb_map_render_points($raw_pts) {
	$out = array();
	if (!function_exists('map_quest_spawn_point')) {
		return $out;
	}
	foreach ((array)$raw_pts as $raw) {
		if (!is_array($raw) || !isset($raw['x']) || !isset($raw['y'])) {
			continue;
		}
		$nid = isset($raw['npc_id']) ? (int)$raw['npc_id'] : 0;
		if ($nid <= 0) {
			continue;
		}
		$role = isset($raw['role']) ? $raw['role'] : 'trash';
		$kind = ($role === 'boss' || $role === 'named') ? 'focus' : 'cosspawn';
		$opts = array(
			'becomes_targetable' => !empty($raw['becomes_targetable']),
		);
		if (!empty($raw['label'])) {
			$opts['label'] = $raw['label'];
		}
		$pt = map_quest_spawn_point(
			$nid,
			$raw['x'],
			$raw['y'],
			isset($raw['z']) ? $raw['z'] : 0,
			'potimeb',
			$kind,
			true,
			$opts
		);
		if ($pt) {
			$out[] = $pt;
		}
	}
	return $out;
}
