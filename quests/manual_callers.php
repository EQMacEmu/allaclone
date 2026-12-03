<?php
/**
 * Overlay for fungusgrove/encounters/Callers.lua.
 *
 * Town start uses item:GetID() loops (not check_turn_in); cave stop uses a
 * CALLER_INFO[].contract variable. Roles use GROO_TOWN / CALLER_GOVERNOR
 * naming the fort-raid heuristics miss. Record the farm loop explicitly —
 * waves continue until the contract is returned or the cave caller dies.
 */

function callers_ensure_npc_bag(&$parsed, $npcId) {
	$npcId = (int)$npcId;
	if (!isset($parsed['npc_content']) || !is_array($parsed['npc_content'])) {
		$parsed['npc_content'] = array();
	}
	if (!isset($parsed['npc_content'][$npcId])) {
		$parsed['npc_content'][$npcId] = array('trades' => array(), 'say_branches' => array());
	} else {
		if (!isset($parsed['npc_content'][$npcId]['trades'])) {
			$parsed['npc_content'][$npcId]['trades'] = array();
		}
		if (!isset($parsed['npc_content'][$npcId]['say_branches'])) {
			$parsed['npc_content'][$npcId]['say_branches'] = array();
		}
	}
}

function callers_overlay_note(&$parsed, $npcId, $keyword, $kind, $text, $script) {
	callers_ensure_npc_bag($parsed, $npcId);
	$parsed['npc_content'][(int)$npcId]['say_branches'][] = array(
		'keyword' => $keyword,
		'response_kind' => $kind,
		'response_text' => $text,
		'line_no' => 0,
		'script_file' => $script,
	);
}

function callers_overlay_trade(&$parsed, $npcId, $giveIds, $rewardIds, $exp, $notes, $script, $lineNo = 0) {
	callers_ensure_npc_bag($parsed, $npcId);
	$reward = empty_quest_reward();
	$reward['reward_item_ids'] = array_map('intval', $rewardIds);
	$reward['reward_exp'] = (int)$exp;
	$parsed['npc_content'][(int)$npcId]['trades'][] = array(
		'line_no' => (int)$lineNo,
		'script_file' => $script,
		'give_ids' => array_map('intval', $giveIds),
		'give_currency' => array('copper' => 0, 'silver' => 0, 'gold' => 0, 'platinum' => 0),
		'reward' => $reward,
		'faction_hits' => array(),
		'effect_notes' => $notes,
	);
}

/**
 * Apply Callers farm overlay. Returns true when applied.
 */
function apply_fungusgrove_callers_manual_overlay(&$parsed, $rel) {
	$norm = str_replace('\\', '/', $rel);
	// $rel is zone-relative when imported (encounters/Callers.lua); the fixture/test
	// path may carry the zone prefix. Match the suffix so both resolve.
	if (!preg_match('#(?:^|/)encounters/Callers\.lua$#i', $norm)) {
		return false;
	}
	$script = $norm;

	// Town / escort / cave / contract per caller
	$callers = array(
		array('town' => 157006, 'escort' => 157010, 'cave' => 157011, 'contract' => 28704, 'name' => 'Groo'),
		array('town' => 157004, 'escort' => 157012, 'cave' => 157023, 'contract' => 28703, 'name' => 'Murkin'),
		array('town' => 157003, 'escort' => 157037, 'cave' => 157070, 'contract' => 28705, 'name' => 'Torgal'),
	);
	$governor = 157099;
	$bottle = 28700; // Jug 28701 / Keg 28702 also accepted (faster timers)

	// Fix roles the fort heuristics miss
	if (!isset($parsed['encounter_members']) || !is_array($parsed['encounter_members'])) {
		$parsed['encounter_members'] = array();
	}
	$byNpc = array();
	foreach ($parsed['encounter_members'] as $idx => $m) {
		$byNpc[(int)$m['npc_id']] = $idx;
	}
	$setRole = function ($npcId, $role) use (&$parsed, &$byNpc) {
		$npcId = (int)$npcId;
		if (isset($byNpc[$npcId])) {
			$parsed['encounter_members'][$byNpc[$npcId]]['role'] = $role;
			return;
		}
		$parsed['encounter_members'][] = array('npc_id' => $npcId, 'role' => $role);
		$byNpc[$npcId] = count($parsed['encounter_members']) - 1;
	};
	$setRole($governor, 'governor');
	foreach ($callers as $c) {
		$setRole($c['town'], 'town');
		$setRole($c['escort'], 'escort');
		$setRole($c['cave'], 'rooted');
	}

	foreach ($callers as $c) {
		callers_overlay_trade(
			$parsed,
			$c['town'],
			array($bottle),
			array($c['contract']),
			1000,
			'Also accepts Jug (28701) or Keg (28702) of Blargrot for faster wave timers; escort starts after turn-in',
			$script,
			145
		);
		callers_overlay_note(
			$parsed,
			$c['town'],
			'blargrot',
			'note',
			'Caller ' . $c['name'] . ': hand Bottle/Jug/Keg of Blargrot to start. Larger jugs call beasts faster. You receive a contract to return when done.',
			$script
		);
		callers_overlay_trade(
			$parsed,
			$c['cave'],
			array($c['contract']),
			array(16976), // Crystallized Sulfur (usual); ~25% pearl/pendant instead
			10000,
			'Stops wave calling and depops; ~25% chance jewelry instead of Crystallized Sulfur',
			$script,
			301
		);
		callers_overlay_note(
			$parsed,
			$c['cave'],
			'waves',
			'note',
			'Cave caller: waves continue on a rest cycle until you hand the contract back, or until this NPC dies (calling stops with no reward).',
			$script
		);
	}

	// Wave cadence + size (CaveCallerTimer / SpawnWave). The generic timer pass cannot
	// follow the per-ID timers[] table or the 5-wave / rest cycle, so record it here.
	$mk = function ($kind, $min, $max, $note, $extra = array()) use ($script) {
		return array_merge(array(
			'kind' => $kind,
			'timer_name' => 'startwave',
			'after_timer' => '',
			'min_ms' => $min,
			'max_ms' => $max,
			'count_min' => null,
			'count_max' => null,
			'pool_points' => null,
			'note' => $note,
			'source' => 'manual',
			'script_file' => $script,
			'line_no' => 0,
		), $extra);
	};
	$parsed['encounter_waves'] = array(
		$mk('delay', 60000, 60000, 'First wave 1:00 after the caller reaches the cave'),
		$mk('interval', 118000, 180000, 'Waves 1-5: every 3:00 with a Bottle, 2:30 with a Jug, 1:58 with a Keg'),
		$mk('interval', 375000, 375000, 'Then a 6:15 rest (no spawns) before the 5-wave cycle repeats'),
		$mk('size', null, null, 'First spawn: 5% a named beast; others are fungusbeasts, fungusfiends, healers or priests (cleric/shaman weighted)', array(
			'count_min' => 3, 'count_max' => 3, 'pool_points' => 6,
		)),
	);

	$parsed['manual_overlay'] = 'fungusgrove_callers';
	return true;
}
