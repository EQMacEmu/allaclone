<?php
/**
 * Deterministic Lua extraction fixture tests (no DB writes).
 * Usage: php quests/tests/run_extraction_tests.php
 */
if (PHP_SAPI !== 'cli') {
	fwrite(STDERR, "CLI only\n");
	exit(1);
}

require_once dirname(__DIR__) . '/lua_quest_extract.php';

$fixtures = dirname(__FILE__) . '/fixtures';
$fail = 0;
$pass = 0;

function assert_true($cond, $msg) {
	global $fail, $pass;
	if ($cond) {
		fwrite(STDOUT, "PASS: $msg\n");
		$pass++;
	} else {
		fwrite(STDERR, "FAIL: $msg\n");
		$fail++;
	}
}

assert_true(ALLACLONE_LUA_QUEST_EXTRACT === '1.8.0', 'extractor version 1.8.0');

// Comment filtering must retain string contents and source locations.
$commentRaw = file_get_contents($fixtures . '/comments.lua');
$commented = parse_lua_text($commentRaw, 'comments.lua');
assert_true(count($commented['trades']) === 1 && $commented['trades'][0]['give_ids'] === array(1001), 'line and long comments do not create trades');
assert_true($commented['trades'][0]['reward']['reward_item_ids'] === array(2001), 'commented reward does not replace live reward');
assert_true($commented['trades'][0]['line_no'] === 24, 'trade retains original line number after comments');
assert_true($commented['trades'][0]['give_currency']['platinum'] === 50, 'live currency requirement survives comment filtering');
assert_true(count($commented['faction_hits']) === 0, 'commented faction hit is ignored');
assert_true(count($commented['say_branches']) === 1 && $commented['say_branches'][0]['response_text'] === 'Hello -- this is dialogue, not a comment.', 'dialogue keeps literal comment marker and ignores disabled reply');
assert_true($commented['say_branches'][0]['line_no'] === 34, 'dialogue retains original line number');
assert_true(extract_lua_local_int_consts($commentRaw) === array('TARGET' => 12003), 'commented constant cannot shadow a live constant');
$commentBindings = extract_npc_event_bindings($commentRaw);
assert_true(count($commentBindings) === 1 && $commentBindings[0]['npc_id'] === 12001 && $commentBindings[0]['line_no'] === 45, 'direct binding scan ignores comments and preserves location');
$commentSpawns = extract_literal_quest_spawns($commentRaw, 'comments.lua');
assert_true(count($commentSpawns) === 1 && $commentSpawns[0]['npc_id'] === 12003 && $commentSpawns[0]['line_no'] === 41, 'direct raw spawn scan ignores comments and preserves location');
$commentDeaths = extract_death_spawn_edges($commentRaw, 'comments.lua');
assert_true(count($commentDeaths) === 2 && array_column($commentDeaths, 'spawned_npc_id') === array(12003, 12003) && array_column($commentDeaths, 'line_no') === array(41, 41), 'classic and registered death scans ignore comments and preserve location');
assert_true(extract_lua_function_body($commentRaw, 'discarded_death') === null, 'commented function declaration cannot create a callback body');

$stringLiterals = <<<'LUA'
local single = 'it\'s -- still text';
local double = "an escaped \" quote -- still text";
local plain = [[-- long string
--[[ still a string ]=] ] ==]];
local equal = [==[-- another long string
--[=[ ]] ]=] still a string]==];
LUA;
assert_true(lua_mask_comments($stringLiterals) === $stringLiterals, 'quoted/escaped and long-bracket strings remain byte-identical');
$masked = lua_mask_comments($commentRaw);
assert_true(strlen($masked) === strlen($commentRaw) && substr_count($masked, "\n") === substr_count($commentRaw, "\n"), 'comment masking preserves source byte length and newlines');
$commentRawLf = str_replace(array("\r\n", "\r"), "\n", $commentRaw);
foreach (array("\r\n", "\r") as $newline) {
	$withNewlines = str_replace("\n", $newline, $commentRawLf);
	assert_true(parse_lua_text($withNewlines, 'comments.lua') === $commented && extract_literal_quest_spawns($withNewlines, 'comments.lua') === $commentSpawns, 'comment filtering handles ' . ($newline === "\r" ? 'CR' : 'CRLF') . ' line endings');
}
$onlyComments = "-- if item_lib.check_turn_in(e.self, e.trade, {item1=9001}) then\n-- eq.spawn2(99999, 0, 0, 1, 2, 3, 0);";
assert_true(count(parse_lua_text($onlyComments, 'comments-only.lua')['trades']) === 0 && extract_literal_quest_spawns($onlyComments, 'comments-only.lua') === array(), 'comment-only file has no fallback trades or spawns, including EOF comment');
assert_true(trim(lua_mask_comments('--[=[ unfinished comment')) === '', 'unterminated long comment remains a comment through EOF');


$multi = parse_lua_file($fixtures . '/multi_turnin.lua', 'multi_turnin.lua');
assert_true(count($multi['trades']) === 2, 'multi_turnin extracts 2 trades');
assert_true($multi['trades'][0]['give_ids'] === array(1001, 1002), 'multi_turnin first give ids');
assert_true($multi['trades'][0]['reward']['reward_item_ids'] === array(2001), 'multi_turnin positional reward item');
assert_true($multi['trades'][0]['reward']['platinum'] === 1, 'multi_turnin reward platinum');
assert_true(count($multi['trades'][0]['faction_hits']) === 1 && $multi['trades'][0]['faction_hits'][0]['faction_id'] === 301, 'trade1 faction attributed');
assert_true(count($multi['trades'][1]['faction_hits']) === 1 && $multi['trades'][1]['faction_hits'][0]['faction_id'] === 302, 'trade2 faction not mixed into trade1');
assert_true($multi['trades'][1]['reward']['reward_item_ids'] === array(2002), 'table-form QuestReward items');

$cur = parse_lua_file($fixtures . '/currency_give.lua', 'currency_give.lua');
assert_true(count($cur['trades']) === 2, 'currency_give extracts platinum-only and item+plat');
assert_true($cur['trades'][0]['give_ids'] === array() && $cur['trades'][0]['give_currency']['platinum'] === 50, 'platinum-only give');
assert_true($cur['trades'][1]['give_ids'] === array(13703) && $cur['trades'][1]['give_currency']['platinum'] === 1, 'item+platinum give');

$fb = parse_lua_file($fixtures . '/faction_branches.lua', 'faction_branches.lua');
assert_true(count($fb['trades'][0]['faction_hits']) === 2, 'first branch has two faction hits');
assert_true(count($fb['trades'][1]['faction_hits']) === 1 && $fb['trades'][1]['faction_hits'][0]['faction_id'] === 403, 'second branch faction isolated');
$challenge = null;
foreach ($fb['say_branches'] as $b) {
	if ($b['keyword'] === 'challenge') {
		$challenge = $b;
	}
}
assert_true($challenge !== null && strpos($challenge['response_text'], 'spawns NPC 27119') !== false, 'spawn-only say branch');

$reg = parse_lua_file($fixtures . '/register_and_spawn.lua', 'register_and_spawn.lua');
sort($reg['registered_npc_ids']);
assert_true($reg['registered_npc_ids'] === array(12001, 12002), 'register_npc_event const + numeric');
$spawns = extract_literal_quest_spawns(file_get_contents($fixtures . '/register_and_spawn.lua'), 'register_and_spawn.lua');
assert_true(count($spawns) === 1 && $spawns[0]['npc_id'] === 12003 && $spawns[0]['x'] == 11.0, 'literal spawn2 coords');

$chi = parse_lua_file($fixtures . '/count_handed_item.lua', 'count_handed_item.lua');
assert_true(count($chi['trades']) === 2, 'count_handed_item extracts 2 trades');
assert_true($chi['trades'][0]['give_ids'] === array(13916), 'count_handed single give id');
assert_true($chi['trades'][0]['reward']['reward_item_ids'] === array(13024), 'count_handed reward item');
assert_true($chi['trades'][0]['reward']['gold'] === 9 && $chi['trades'][0]['reward']['reward_exp'] === 100, 'count_handed reward gold+exp');
assert_true(count($chi['trades'][0]['faction_hits']) === 2, 'count_handed factions attributed to trade');
assert_true($chi['trades'][0]['faction_hits'][0]['faction_id'] === 263 && $chi['trades'][0]['faction_hits'][0]['delta'] === 5, 'count_handed first faction hit');
assert_true($chi['trades'][1]['give_ids'] === array(13319, 13319), 'count_handed min_count=2 emits qty');
assert_true($chi['trades'][1]['reward']['reward_item_ids'] === array(2001), 'count_handed min_count reward');

$un = parse_lua_file($fixtures . '/unsupported_multiline.lua', 'unsupported_multiline.lua');
$kinds = array();
foreach ($un['unsupported_hints'] as $h) {
	$kinds[$h['kind']] = true;
}
assert_true(isset($kinds['multiline_turn_in']), 'reports multiline turn-in unsupported');
assert_true(count($un['trades']) === 0, 'does not invent trades from multiline or variable ids');

// itemid table rewards
$ri = parse_lua_file($fixtures . '/reward_itemid.lua', 'reward_itemid.lua');
assert_true(count($ri['trades']) === 3, 'reward_itemid extracts 3 trades');
assert_true($ri['trades'][0]['reward']['reward_item_ids'] === array(2001) && $ri['trades'][0]['reward']['reward_exp'] === 50, 'itemid= reward');
assert_true($ri['trades'][1]['reward']['reward_item_ids'] === array(2002, 2003), 'items={} still works');
assert_true($ri['trades'][2]['reward']['reward_item_ids'] === array(2004) && $ri['trades'][2]['reward']['platinum'] === 1, 'positional still works');

$rm = parse_lua_file($fixtures . '/reward_multiline_itemid.lua', 'reward_multiline_itemid.lua');
assert_true(count($rm['trades']) === 1, 'multiline QuestReward one trade');
assert_true($rm['trades'][0]['reward']['reward_item_ids'] === array(3002), 'multiline itemid');
assert_true($rm['trades'][0]['reward']['reward_exp'] === 75 && $rm['trades'][0]['reward']['platinum'] === 1, 'multiline exp+plat');

$rd = parse_lua_file($fixtures . '/reward_dynamic.lua', 'reward_dynamic.lua');
assert_true(count($rd['trades']) === 3, 'dynamic fixture still records turn-ins');
assert_true($rd['trades'][0]['reward']['reward_item_ids'] === array(), 'ChooseRandom itemid not guaranteed');
assert_true($rd['trades'][1]['reward']['reward_item_ids'] === array(5003), 'literal itemid kept with random copper');
assert_true($rd['trades'][1]['reward']['copper'] === 0, 'nonliteral copper not invented');
assert_true($rd['trades'][2]['reward']['reward_item_ids'] === array(), 'positional ChooseRandom not guaranteed');
$dk = array();
foreach ($rd['unsupported_hints'] as $h) {
	$dk[$h['kind']] = true;
}
assert_true(isset($dk['dynamic_reward']) || isset($dk['nonliteral_reward']), 'dynamic reward hinted');
assert_true(isset($dk['partial_nonliteral_reward']), 'partial nonliteral reward hinted');

// MovePC (say, enter, trade) + nonliteral hint
$mv = parse_lua_file($fixtures . '/reward_movepc.lua', 'reward_movepc.lua');
$port = null;
$enter = null;
foreach ($mv['say_branches'] as $b) {
	if ($b['keyword'] === 'port me') {
		$port = $b;
	}
	if ($b['keyword'] === 'enter') {
		$enter = $b;
	}
}
assert_true($port !== null && strpos($port['response_text'], 'teleports to zone 27') !== false, 'say MovePC annotated');
assert_true($enter !== null && strpos($enter['response_text'], 'teleports to zone 27') !== false, 'event_enter MovePC annotated');
assert_true(count($mv['trades']) === 1 && strpos($mv['trades'][0]['effect_notes'], 'teleports to zone 87') !== false, 'trade MovePC in effect_notes');
$mvKinds = array();
foreach ($mv['unsupported_hints'] as $h) {
	$mvKinds[$h['kind']] = true;
}
assert_true(isset($mvKinds['nonliteral_movepc']), 'nonliteral MovePC hinted');

// Named encounter handlers + isolation
$enc = parse_lua_file($fixtures . '/encounter_named_handlers.lua', 'encounter_named_handlers.lua');
assert_true(!empty($enc['has_named_say_trade']), 'named say/trade detected');
assert_true(isset($enc['npc_content'][10101]) && isset($enc['npc_content'][10102]), 'per-NPC bags for say/trade NPCs');
assert_true(!isset($enc['npc_content'][10999]), 'death-only NPC has no quest content bag');
assert_true(count($enc['npc_content'][10101]['trades']) === 1 && $enc['npc_content'][10101]['trades'][0]['reward']['reward_item_ids'] === array(6002), 'alpha trade isolated');
assert_true(count($enc['npc_content'][10102]['trades']) === 1 && $enc['npc_content'][10102]['trades'][0]['reward']['reward_item_ids'] === array(7002), 'beta trade isolated');
assert_true(count($enc['npc_content'][10101]['say_branches']) >= 1 && $enc['npc_content'][10101]['say_branches'][0]['response_text'] === 'Alpha hail reply', 'alpha say isolated');
assert_true(count($enc['npc_content'][10102]['say_branches']) >= 1 && $enc['npc_content'][10102]['say_branches'][0]['response_text'] === 'Beta hail reply', 'beta say isolated');
assert_true(count($enc['trades']) === 0, 'classic trades empty when named handlers own content');

// Classic + named death→spawn extraction
$dClassic = parse_lua_file($fixtures . '/death_spawn_classic.lua', 'death_spawn_classic.lua');
assert_true(count($dClassic['death_spawns']) === 2, 'classic death extracts 2 spawn edges');
$lit = null;
$dyn = null;
foreach ($dClassic['death_spawns'] as $e) {
	if ((int)$e['spawned_npc_id'] === 90016) {
		$lit = $e;
	}
	if ((int)$e['spawned_npc_id'] === 36091) {
		$dyn = $e;
	}
}
assert_true($lit !== null && $lit['source_npc_id'] === null && $lit['call_kind'] === 'unique_spawn' && $lit['coords_dynamic'] === false && $lit['x'] == 28.1, 'classic literal death spawn');
assert_true($dyn !== null && $dyn['coords_dynamic'] === true && $dyn['x'] === null, 'classic dynamic death spawn keeps null coords');

$dNamed = parse_lua_file($fixtures . '/death_spawn_named.lua', 'death_spawn_named.lua');
assert_true(count($dNamed['death_spawns']) === 2, 'named death extracts 2 edges');
$bossEdge = null;
$otherEdge = null;
foreach ($dNamed['death_spawns'] as $e) {
	if ((int)$e['source_npc_id'] === 71032) {
		$bossEdge = $e;
	}
	if ((int)$e['source_npc_id'] === 71000) {
		$otherEdge = $e;
	}
}
assert_true($bossEdge !== null && (int)$bossEdge['spawned_npc_id'] === 71058 && $bossEdge['coords_dynamic'] === true, 'named local-const death spawn');
assert_true($otherEdge !== null && (int)$otherEdge['spawned_npc_id'] === 71060 && $otherEdge['coords_dynamic'] === false && $otherEdge['x'] == -1462.2, 'named literal death spawn');

// Inline anonymous death handlers
$dInline = parse_lua_file($fixtures . '/death_spawn_inline.lua', 'death_spawn_inline.lua');
assert_true(count($dInline['death_spawns']) === 3, 'inline death extracts 3 spawn edges');
$inlineKinds = array();
foreach ($dInline['unsupported_hints'] as $h) {
	$inlineKinds[$h['kind']] = true;
}
assert_true(!isset($inlineKinds['inline_death_handler']), 'inline handlers no longer reported as unsupported');
$i48041 = null;
foreach ($dInline['death_spawns'] as $e) {
	if ((int)$e['source_npc_id'] === 48041) {
		$i48041 = $e;
	}
}
assert_true($i48041 !== null && (int)$i48041['spawned_npc_id'] === 48374 && $i48041['coords_dynamic'] === true, 'inline 48041→48374');

// One-level helper call-graph death spawns
$dHelp = parse_lua_file($fixtures . '/death_spawn_helper.lua', 'death_spawn_helper.lua');
assert_true(count($dHelp['death_spawns']) === 2, 'helper death extracts 2 edges');
$h1 = null;
$h2 = null;
foreach ($dHelp['death_spawns'] as $e) {
	if ((int)$e['source_npc_id'] === 48001) {
		$h1 = $e;
	}
	if ((int)$e['source_npc_id'] === 48003) {
		$h2 = $e;
	}
}
assert_true($h1 !== null && (int)$h1['spawned_npc_id'] === 48003 && isset($h1['via_helper']) && $h1['via_helper'] === 'ActivateAvatar', 'helper dread→fright');
assert_true($h2 !== null && (int)$h2['spawned_npc_id'] === 48005 && $h2['coords_dynamic'] === true, 'helper fright→terror');

// Loop-variable NPC ids from local int arrays
$dLoop = parse_lua_file($fixtures . '/death_spawn_loop_table.lua', 'death_spawn_loop_table.lua');
assert_true(count($dLoop['registered_npc_ids']) === 3, 'loop table expands 3 registered ids');
sort($dLoop['registered_npc_ids']);
assert_true($dLoop['registered_npc_ids'] === array(48089, 48383, 48398), 'loop registered ids match table');
assert_true(count($dLoop['death_spawns']) === 3, 'loop death extracts 3 edges');
$loopSrc = array();
foreach ($dLoop['death_spawns'] as $e) {
	$loopSrc[(int)$e['source_npc_id']] = (int)$e['spawned_npc_id'];
}
assert_true(isset($loopSrc[48089]) && $loopSrc[48089] === 48371, 'loop 48089→48371');
assert_true(isset($loopSrc[48398]) && $loopSrc[48398] === 48371, 'loop 48398→48371');
$loopKinds = array();
foreach ($dLoop['unsupported_hints'] as $h) {
	$loopKinds[$h['kind']] = true;
}
assert_true(!isset($loopKinds['unresolved_registration']), 'loop var ids resolved via ipairs table');

// Sirran integration (death edges + timer/combat overlay; no fake death say_branches)
$sirran = parse_lua_file($fixtures . '/Sirran.lua', 'encounters/Sirran.lua');
assert_true(!empty($sirran['has_named_say_trade']), 'Sirran named handlers');
assert_true(isset($sirran['npc_content'][71058]) && isset($sirran['npc_content'][71023]), 'Sirran isle NPCs present');
assert_true(isset($sirran['manual_overlay']) && $sirran['manual_overlay'] === 'sirran_airplane', 'Sirran manual overlay applied');
$sirranDeath = null;
foreach ($sirran['death_spawns'] as $e) {
	if ((int)$e['source_npc_id'] === 71032 && (int)$e['spawned_npc_id'] === 71058) {
		$sirranDeath = $e;
	}
}
assert_true($sirranDeath !== null && $sirranDeath['coords_dynamic'] === true, 'Thunder Spirit death → isle1 via death_spawns');
assert_true(!isset($sirran['npc_content'][71032]), 'Thunder Spirit has no quest content bag (death-only)');
$timerNote = false;
foreach ($sirran['npc_content'][71058]['say_branches'] as $b) {
	if ($b['keyword'] === 'timer' && stripos($b['response_text'], 'despawn') !== false) {
		$timerNote = true;
	}
}
assert_true($timerNote, 'isle1 timer note from manual overlay');
$t58 = $sirran['npc_content'][71058]['trades'];
$t23 = $sirran['npc_content'][71023]['trades'];
assert_true(count($t58) === 2, 'isle1 two trades');
assert_true(count($t23) === 1, 'isle2 one trade');
$ids58 = array();
foreach ($t58 as $t) {
	foreach ($t['reward']['reward_item_ids'] as $id) {
		$ids58[] = $id;
	}
}
sort($ids58);
assert_true($ids58 === array(20911, 20912), 'isle1 keys 20911/20912');
assert_true($t23[0]['reward']['reward_item_ids'] === array(20913), 'isle2 key 20913 not mixed into isle1');
$hail58 = false;
foreach ($sirran['npc_content'][71058]['say_branches'] as $b) {
	if ($b['keyword'] === 'hail' && strpos($b['response_text'], 'Sirran be my name') !== false) {
		$hail58 = true;
	}
}
assert_true($hail58, 'isle1 hail dialogue');
$hail23 = false;
foreach ($sirran['npc_content'][71023]['say_branches'] as $b) {
	if ($b['keyword'] === 'hail' && strpos($b['response_text'], 'Swords spin no more') !== false) {
		$hail23 = true;
	}
}
assert_true($hail23, 'isle2 hail dialogue isolated');

// ChooseRandom literal/local-const death→spawn candidates (NULL coords)
$dChoose = parse_lua_file($fixtures . '/death_spawn_choose_random.lua', 'death_spawn_choose_random.lua');
$chooseSpawned = array();
$chooseKinds = array();
foreach ($dChoose['death_spawns'] as $e) {
	if (!empty($e['choose_random_candidate'])) {
		$chooseSpawned[(int)$e['spawned_npc_id']] = true;
		assert_true($e['coords_dynamic'] === true && $e['x'] === null, 'ChooseRandom candidate coords NULL');
		assert_true((int)$e['source_npc_id'] === 223019, 'ChooseRandom source is WAVE1');
	} elseif ((int)$e['spawned_npc_id'] === 223028) {
		assert_true($e['coords_dynamic'] === false, 'literal PROTECTOR edge keeps coords');
	}
}
foreach ($dChoose['unsupported_hints'] as $h) {
	$chooseKinds[$h['kind']] = true;
}
assert_true(isset($chooseSpawned[223020]) && isset($chooseSpawned[223021]) && isset($chooseSpawned[223022]), 'ChooseRandom local-const candidates');
assert_true(isset($chooseSpawned[223024]) && isset($chooseSpawned[223025]), 'ChooseRandom literal candidates');
assert_true(!isset($chooseKinds['dynamic_death_spawn']), 'resolvable ChooseRandom is not dynamic_death_spawn');

// Potimeb Phase1Earth overlay + assassin→boss death edge
$p1e = parse_lua_file($fixtures . '/Phase1Earth.lua', 'encounters/Phase1Earth.lua');
assert_true(isset($p1e['manual_overlay']) && $p1e['manual_overlay'] === 'potimeb_phases', 'potimeb Phase1Earth overlay');
assert_true(!empty($p1e['has_named_say_trade']), 'potimeb overlay marks named content');
assert_true(isset($p1e['npc_content'][223032]), 'Terlok note bag');
$terlokPhase = false;
$terlokShadow = false;
$terlokAssassinGate = false;
foreach ($p1e['npc_content'][223032]['say_branches'] as $b) {
	if ($b['keyword'] === 'phase' && stripos($b['response_text'], 'Earth') !== false) {
		$terlokPhase = true;
		if (stripos($b['response_text'], 'six assassin') !== false) {
			$terlokAssassinGate = true;
		}
	}
	if ($b['keyword'] === 'shadow' && stripos($b['response_text'], 'ClearItemList') !== false) {
		$terlokShadow = true;
	}
}
assert_true($terlokPhase, 'Terlok phase note');
assert_true($terlokAssassinGate, 'Terlok phase note mentions six-assassin gate');
assert_true($terlokShadow, 'Terlok shadow loot note');
$assassinBoss = null;
foreach ($p1e['death_spawns'] as $e) {
	if ((int)$e['source_npc_id'] === 223031 && (int)$e['spawned_npc_id'] === 223032) {
		$assassinBoss = $e;
	}
}
assert_true($assassinBoss !== null && $assassinBoss['coords_dynamic'] === false, 'assassin→Terlok death edge');

// Potimeb Phase6 overlay + Egg→Zeb death edge
$p6 = parse_lua_file($fixtures . '/Phase6.lua', 'encounters/Phase6.lua');
assert_true(isset($p6['manual_overlay']) && $p6['manual_overlay'] === 'potimeb_phases', 'potimeb Phase6 overlay');
assert_true(isset($p6['npc_content'][223008]) && isset($p6['npc_content'][223161]) && isset($p6['npc_content'][223159]), 'Quarm/egg/Zeb notes');
$quarmStateNote = false;
foreach ($p6['npc_content'][223008]['say_branches'] as $b) {
	if ($b['keyword'] === 'phase' && stripos($b['response_text'], 'state 4') !== false
		&& stripos($b['response_text'], 'AC 1000') !== false) {
		$quarmStateNote = true;
	}
}
assert_true($quarmStateNote, 'Quarm phase note mentions state 4 / AC 1000');
$eggZeb = null;
foreach ($p6['death_spawns'] as $e) {
	if ((int)$e['source_npc_id'] === 223161 && (int)$e['spawned_npc_id'] === 223159) {
		$eggZeb = $e;
	}
}
assert_true($eggZeb !== null && $eggZeb['coords_dynamic'] === true, 'Egg→Zebuxoruk death edge');

// Potimeb guide catalog (raid page data; no DB)
require_once dirname(__FILE__) . '/../manual_potimeb.php';
assert_true(function_exists('potimeb_guide_catalog'), 'potimeb_guide_catalog defined');
$pCat = potimeb_guide_catalog();
assert_true(isset($pCat['entry']['dials']) && count($pCat['entry']['dials']) === 5, 'catalog entry has 5 dials');
$reqBlob = implode(' ', $pCat['entry']['requirements']);
assert_true(stripos($reqBlob, 'non-GM') === false, 'requirements omit non-GM wording');
assert_true(count($pCat['phases']) === 6, 'catalog has 6 phases');
$p1Trials = isset($pCat['phases'][0]['trials']) ? $pCat['phases'][0]['trials'] : array();
assert_true(count($p1Trials) === 5, 'P1 has 5 trials');
$anarHp = false;
foreach ($p1Trials as $t) {
	if ($t['id'] === 'phase1water' && !empty($t['hp_events'])) {
		foreach ($t['hp_events'] as $ev) {
			if ((string)$ev['pct'] === '20' && stripos($ev['text'], '350') !== false) {
				$anarHp = true;
			}
		}
	}
}
assert_true($anarHp, 'catalog Anar 20% hit bump');
$p3 = $pCat['phases'][2];
assert_true(isset($p3['waves']) && count($p3['waves']) === 9, 'P3 has 9 waves');
assert_true((int)$p3['boss_count'] === 18, 'P3 boss_count 18');
$sec = potimeb_guide_section_for_script('potimeb/encounters/Phase1Water.lua');
assert_true($sec && $sec['trial'] && $sec['trial']['boss_id'] === 223037, 'section lookup Phase1Water→Anar');
$sec6 = potimeb_guide_section_for_script('encounters/Phase6.lua');
assert_true($sec6 && $sec6['phase']['id'] === 'phase6' && $sec6['trial'] === null, 'section lookup Phase6');

// Fungusgrove Callers farm overlay (GetID / table-driven contract ids)
$callers = parse_lua_file($fixtures . '/encounter_callers_farm.lua', 'fungusgrove/encounters/Callers.lua');
assert_true(isset($callers['manual_overlay']) && $callers['manual_overlay'] === 'fungusgrove_callers', 'Callers manual overlay');
$cRoles = array();
foreach ($callers['encounter_members'] as $m) {
	$cRoles[(int)$m['npc_id']] = $m['role'];
}
assert_true(isset($cRoles[157006]) && $cRoles[157006] === 'town', 'Callers town role');
assert_true(isset($cRoles[157099]) && $cRoles[157099] === 'governor', 'Callers governor role');
assert_true(isset($cRoles[157011]) && $cRoles[157011] === 'rooted', 'Callers cave rooted');
assert_true(!empty($callers['npc_content'][157006]['trades']), 'Callers town blargrot trade overlay');
assert_true(!empty($callers['npc_content'][157011]['trades']), 'Callers cave contract-stop trade overlay');

// Regression: the importer passes zone-relative paths (encounters/Callers.lua),
// not fungusgrove/-prefixed ones. The overlay must still apply.
$callersRel = parse_lua_file($fixtures . '/encounter_callers_farm.lua', 'encounters/Callers.lua');
assert_true(isset($callersRel['manual_overlay']) && $callersRel['manual_overlay'] === 'fungusgrove_callers', 'Callers overlay applies to zone-relative encounters/Callers.lua');
assert_true(!empty($callersRel['npc_content'][157006]['trades']) && !empty($callersRel['npc_content'][157011]['trades']), 'Callers overlay trades apply to zone-relative path');
// Overlay must not leak onto an unrelated encounter script with the same basename pattern.
$callersOther = parse_lua_file($fixtures . '/encounter_callers_farm.lua', 'fungusgrove/encounters/NotCallers.lua');
assert_true(!isset($callersOther['manual_overlay']), 'Callers overlay does not apply to other encounter scripts');

// Encounter ring control-flow (Husman-shaped)
$ring = parse_lua_file($fixtures . '/encounter_ring_husman.lua', 'grimling/encounters/Husman.lua');
assert_true($ring['encounter'] !== null && $ring['encounter']['encounter_key'] === 'Husman', 'Husman encounter key');
$roles = array();
foreach ($ring['encounter_members'] as $m) {
	$roles[(int)$m['npc_id']] = $m['role'];
}
assert_true(isset($roles[167608]) && $roles[167608] === 'governor', 'governor role');
assert_true(isset($roles[167034]) && $roles[167034] === 'escort', 'escort role');
assert_true(isset($roles[167679]) && $roles[167679] === 'rooted', 'rooted role');
assert_true(isset($roles[167030]) && $roles[167030] === 'wave_type', 'wave_type from SPAWNS/types');
$hasDeathSignal = false;
$hasWpSignal = false;
$hasTradeSignal = false;
$hasRootedSpawn = false;
$hasWaveCandidate = false;
$deathSpawnPolluted = false;
foreach ($ring['script_edges'] as $e) {
	if ($e['edge_kind'] === 'signal' && $e['trigger_kind'] === 'death' && (int)$e['to_npc_id'] === 167608) {
		$hasDeathSignal = true;
	}
	if ($e['edge_kind'] === 'signal' && $e['trigger_kind'] === 'waypoint_arrive' && (int)$e['to_npc_id'] === 167608) {
		$hasWpSignal = true;
	}
	if ($e['edge_kind'] === 'signal' && $e['trigger_kind'] === 'trade' && (int)$e['to_npc_id'] === 167608) {
		$hasTradeSignal = true;
	}
	if (($e['edge_kind'] === 'spawn2' || $e['edge_kind'] === 'unique_spawn') && (int)$e['to_npc_id'] === 167679) {
		$hasRootedSpawn = true;
	}
	if ($e['trigger_kind'] === 'timer' && $e['confidence'] === 'table_field' && (int)$e['to_npc_id'] === 167030) {
		$hasWaveCandidate = true;
	}
}
foreach ($ring['death_spawns'] as $ds) {
	// death→signal must not appear as death_spawn
	if ((int)$ds['spawned_npc_id'] === 167608) {
		$deathSpawnPolluted = true;
	}
}
assert_true($hasDeathSignal, 'death→signal edge');
assert_true($hasWpSignal, 'waypoint→signal edge');
assert_true($hasTradeSignal, 'trade→signal edge');
assert_true($hasRootedSpawn, 'signal path spawns rooted cat');
assert_true($hasWaveCandidate, 'timer wave table candidates');
assert_true(!$deathSpawnPolluted && count($ring['death_spawns']) === 0, 'no death_spawn pollution from signal-only deaths');
assert_true(isset($ring['npc_content'][167679]) && count($ring['npc_content'][167679]['trades']) === 1, 'rooted trade still extracted');

// Cursed cycle (ssratemple CurseCycle): qglobal serpent branch, 10-member clear gate reaching
// the timer-armed serpent spawn, and SpawnSsrakezh timer delays (1s bootstrap vs 2h respawn).
$cc = parse_lua_file($fixtures . '/encounter_cursed_cycle.lua', 'encounters/CurseCycle.lua');
$ccGlyphTimer = false;
$ccRuneTimer = false;
$ccGlyphGated = false;
$ccRuneGated = false;
$ccBootTimer = false;
$ccRespawnTimer = false;
$ccSsrakezhGated = false;
foreach ($cc['script_edges'] as $ce) {
	$cto = (int)$ce['to_npc_id'];
	$cdetail = (string)$ce['trigger_detail'];
	if ($ce['edge_kind'] === 'unique_spawn' && $ce['trigger_kind'] === 'timer' && $cto === 162037 && strpos($cdetail, 'timer:spawnGlyph;if:glyphed_dead=unset') === 0) {
		$ccGlyphTimer = true;
	}
	if ($ce['edge_kind'] === 'unique_spawn' && $ce['trigger_kind'] === 'timer' && $cto === 162038 && strpos($cdetail, 'timer:spawnGlyph;if:glyphed_dead=set') === 0) {
		$ccRuneTimer = true;
	}
	if ($ce['trigger_kind'] === 'death' && $cto === 162258 && strpos($cdetail, 'clear') === 0) {
		$ccSsrakezhGated = true;
	}
	if ($ce['trigger_kind'] === 'death' && (int)$ce['from_npc_id'] === 162012 && $cto === 162037 && strpos($cdetail, 'clear:all;if:glyphed_dead=unset') === 0) {
		$ccGlyphGated = true;
	}
	if ($ce['trigger_kind'] === 'death' && (int)$ce['from_npc_id'] === 162012 && $cto === 162038 && strpos($cdetail, 'clear:all;if:glyphed_dead=set') === 0) {
		$ccRuneGated = true;
	}
	if ($ce['edge_kind'] === 'timer_set' && $cdetail === 'timer:SpawnSsrakezh;ms:1000') {
		$ccBootTimer = true;
	}
	if ($ce['edge_kind'] === 'timer_set' && $cdetail === 'timer:SpawnSsrakezh;ms:7200000') {
		$ccRespawnTimer = true;
	}
}
assert_true($ccGlyphTimer && $ccRuneTimer, 'Cursed cycle: serpent spawns annotated with the glyphed_dead branch (glyph unset, rune set)');
assert_true($ccGlyphGated && $ccRuneGated, 'Cursed cycle: serpent spawns carry the clear gate of the signalling member deaths');
assert_true($ccBootTimer && $ccRespawnTimer, 'Cursed cycle: SpawnSsrakezh delays shown (1000ms bootstrap, 7200000ms respawn)');
assert_true(!$ccSsrakezhGated, 'Cursed cycle: Ssrakezh respawn is not gated by the serpent 10-kill clear');

// Signal stub (potime-like)
$stub = parse_lua_file($fixtures . '/encounter_signal_stub.lua', 'potimeb/encounters/PhaseStub.lua');
assert_true($stub['encounter']['encounter_key'] === 'PhaseStub', 'PhaseStub encounter key');
$stubSignalSpawn = false;
$stubDeathSignal = false;
foreach ($stub['script_edges'] as $e) {
	if ($e['edge_kind'] === 'unique_spawn' && (int)$e['to_npc_id'] === 223030 && $e['trigger_kind'] === 'signal') {
		$stubSignalSpawn = true;
	}
	if ($e['edge_kind'] === 'signal' && $e['trigger_kind'] === 'death' && (int)$e['to_npc_id'] === 223001) {
		$stubDeathSignal = true;
	}
}
assert_true($stubSignalSpawn, 'signal→unique_spawn edge');
assert_true($stubDeathSignal, 'add death→signal edge');
assert_true(count($stub['death_spawns']) === 0, 'signal stub has no death_spawns');

// Binding helpers
$npcMaps = array(
	'by_id' => array(
		1001 => array('id' => 1001, 'name' => 'A', 'primary_faction_id' => 1),
		2001 => array('id' => 2001, 'name' => 'B', 'primary_faction_id' => 1),
	),
	'exact' => array(),
	'norm' => array(),
);
$zoneIds = array('qeynos' => 1);
$spawnZones = array(2001 => array('freporte' => true));
$t1 = resolve_script_npcs('1001', 'qeynos', array(), $npcMaps, $zoneIds, $spawnZones);
assert_true(isset($t1[1001]), 'numeric stem in zone id range binds');
$t2 = resolve_script_npcs('2001', 'qeynos', array(), $npcMaps, $zoneIds, $spawnZones);
assert_true(count($t2) === 0, 'numeric stem outside zone does not bind');
$t3 = resolve_script_npcs('encounter', 'freporte', array(2001), $npcMaps, $zoneIds, $spawnZones);
assert_true(isset($t3[2001]), 'register_npc_event id in spawn zone binds');
$t4 = resolve_script_npcs('encounter', 'qeynos', array(2001), $npcMaps, $zoneIds, $spawnZones);
assert_true(count($t4) === 0, 'register_npc_event id outside zone skipped');

// Ring 5: trade co-spawns + encounter move_to / depop timers
$ringTrade = parse_lua_file($fixtures . '/ringfive_trade.lua', 'ringfive_trade.lua');
assert_true(count($ringTrade['trades']) === 1, 'ringfive trade extracts 1 turn-in');
$ringSpawns = isset($ringTrade['trades'][0]['spawns']) ? $ringTrade['trades'][0]['spawns'] : array();
assert_true(count($ringSpawns) === 6, 'ringfive trade has 6 literal spawns');
$ringByNpc = array();
foreach ($ringSpawns as $sp) {
	$nid = (int)$sp['npc_id'];
	if (!isset($ringByNpc[$nid])) {
		$ringByNpc[$nid] = 0;
	}
	$ringByNpc[$nid]++;
}
assert_true(isset($ringByNpc[116020]) && $ringByNpc[116020] === 1, 'ringfive spawns 1x Scarbrow');
assert_true(isset($ringByNpc[116021]) && $ringByNpc[116021] === 2, 'ringfive spawns 2x oracle');
assert_true(isset($ringByNpc[116022]) && $ringByNpc[116022] === 3, 'ringfive spawns 3x invader');
$litRing = extract_literal_quest_spawns(file_get_contents($fixtures . '/ringfive_trade.lua'), 'ringfive_trade.lua');
assert_true(count($litRing) === 6 && (int)$litRing[0]['source_npc_id'] === 0, 'literal spawn scan has source_npc_id=0');

$ringEnc = parse_lua_file($fixtures . '/ringfive_encounter.lua', 'encounters/ringfive_encounter.lua');
$moveByNpc = array();
$chooseGroups = array();
foreach ($ringEnc['move_tos'] as $mt) {
	$nid = (int)$mt['npc_id'];
	if (!isset($moveByNpc[$nid])) {
		$moveByNpc[$nid] = 0;
	}
	$moveByNpc[$nid]++;
	if ((int)$mt['choose_group'] > 0) {
		$chooseGroups[$nid][(int)$mt['choose_group']] = true;
	}
	if ($nid === 116020) {
		assert_true($mt['timer_name'] === 'gogo', 'Scarbrow move_to under gogo timer');
		assert_true((float)$mt['x'] == -350.0 && (float)$mt['y'] == -2653.0, 'Scarbrow move_to coords');
	}
}
assert_true(isset($moveByNpc[116020]) && $moveByNpc[116020] === 1, 'Scarbrow 1 move_to');
assert_true(isset($moveByNpc[116021]) && $moveByNpc[116021] === 2, 'oracle ChooseRandom 2 move_to');
assert_true(isset($moveByNpc[116022]) && $moveByNpc[116022] === 3, 'invader ChooseRandom 3 move_to');
assert_true(isset($chooseGroups[116021]) && count($chooseGroups[116021]) === 1, 'oracle arms share choose_group');
assert_true(isset($chooseGroups[116022]) && count($chooseGroups[116022]) === 1, 'invader arms share choose_group');

$depopMs = array();
foreach ($ringEnc['npc_timers'] as $tm) {
	if ($tm['timer_name'] === 'depop') {
		$depopMs[(int)$tm['npc_id']] = (int)$tm['duration_ms'];
	}
}
assert_true(isset($depopMs[116020]) && $depopMs[116020] === 5000, 'Scarbrow depop 5000ms');
assert_true(isset($depopMs[116021]) && $depopMs[116021] === 20000, 'oracle depop 20000ms');
assert_true(isset($depopMs[116022]) && $depopMs[116022] === 20000, 'invader depop 20000ms');

// Ring 8-style handle:CastToNPC():MoveTo + spawn2 pathgrid
$ring8 = parse_lua_file($fixtures . '/ringeight_moveto.lua', 'encounters/ringeight_moveto.lua');
$ring8ByNpc = array();
foreach ($ring8['move_tos'] as $mt) {
	$nid = (int)$mt['npc_id'];
	if (!isset($ring8ByNpc[$nid])) {
		$ring8ByNpc[$nid] = 0;
	}
	$ring8ByNpc[$nid]++;
}
assert_true(isset($ring8ByNpc[116042]) && $ring8ByNpc[116042] === 2, 'ring8 archer 2 handle MoveTo');
assert_true(isset($ring8ByNpc[116043]) && $ring8ByNpc[116043] === 1, 'ring8 wolven 1 handle MoveTo');
$ring8Spawns = extract_literal_quest_spawns(file_get_contents($fixtures . '/ringeight_moveto.lua'), 'encounters/ringeight_moveto.lua');
$gridByNpc = array();
foreach ($ring8Spawns as $sp) {
	$gridByNpc[(int)$sp['npc_id']] = (int)$sp['pathgrid'];
}
assert_true(isset($gridByNpc[116029]) && $gridByNpc[116029] === 18, 'ring8 ambush commander pathgrid 18');
assert_true(isset($gridByNpc[116030]) && $gridByNpc[116030] === 19, 'ring8 ambush basher pathgrid 19');
assert_true(isset($gridByNpc[116042]) && $gridByNpc[116042] === 0, 'ring8 archer spawn pathgrid 0');

// Trade→spawn with GetX (dynamic) + literal in same turn-in
$getxTrade = parse_lua_file($fixtures . '/trade_spawn_getx.lua', 'cazicthule/a_living_void.lua');
assert_true(count($getxTrade['trades']) === 1, 'trade_spawn_getx extracts 1 turn-in');
$getxSpawns = isset($getxTrade['trades'][0]['spawns']) ? $getxTrade['trades'][0]['spawns'] : array();
assert_true(count($getxSpawns) === 2, 'trade_spawn_getx keeps GetX + literal spawn');
$getxByNpc = array();
foreach ($getxSpawns as $sp) {
	$getxByNpc[(int)$sp['npc_id']] = $sp;
}
assert_true(isset($getxByNpc[48376]) && !empty($getxByNpc[48376]['coords_dynamic']) && $getxByNpc[48376]['x'] === null, 'GetX spawn null coords');
assert_true(isset($getxByNpc[99902]) && empty($getxByNpc[99902]['coords_dynamic']) && (float)$getxByNpc[99902]['x'] === 10.0, 'literal trade spawn kept');
assert_true(strpos($getxTrade['trades'][0]['effect_notes'], 'spawns npcs') !== false
	|| strpos($getxTrade['trades'][0]['effect_notes'], 'spawns npc') !== false, 'trade effect_notes mentions spawns');

// ActivateAvatar(args) → encounter script_edge spawn (not only quest_death_spawn)
$dHelpEnc = parse_lua_file($fixtures . '/death_spawn_helper.lua', 'cazicthule/encounters/RingOfFear.lua');
$helperSpawnEdges = 0;
foreach ($dHelpEnc['script_edges'] as $e) {
	if ($e['trigger_kind'] === 'death' && ($e['edge_kind'] === 'spawn2' || $e['edge_kind'] === 'unique_spawn')
		&& ((int)$e['from_npc_id'] === 48001 || (int)$e['from_npc_id'] === 48003)
		&& ((int)$e['to_npc_id'] === 48003 || (int)$e['to_npc_id'] === 48005)) {
		$helperSpawnEdges++;
	}
}
assert_true($helperSpawnEdges >= 2, 'ActivateAvatar helper args emit death→spawn script_edges');

// Inline death-chain encounter (RingOfSlime-shaped) → script edges
$slimeInline = parse_lua_file($fixtures . '/death_spawn_inline.lua', 'cazicthule/encounters/RingOfSlime.lua');
$slimeDeathSpawns = 0;
foreach ($slimeInline['script_edges'] as $e) {
	if ($e['trigger_kind'] === 'death' && ($e['edge_kind'] === 'spawn2' || $e['edge_kind'] === 'unique_spawn')) {
		$slimeDeathSpawns++;
	}
}
assert_true($slimeDeathSpawns >= 3, 'inline death-chain encounter has death→spawn script_edges');

// HoHA Villagers-shaped 2D tuple tables + t[1] registration + StartEvent/EventSuccess
$hohV = parse_lua_file($fixtures . '/encounter_hoha_villagers.lua', 'hohonora/encounters/Villagers.lua');
$hohVRoles = array();
foreach ($hohV['encounter_members'] as $m) {
	$hohVRoles[(int)$m['npc_id']] = $m['role'];
}
assert_true(!isset($hohVRoles[930]) && !isset($hohVRoles[1968]), 'Villagers coords 930/1968 never parsed as NPC IDs');
assert_true(isset($hohVRoles[211106]) && $hohVRoles[211106] === 'member', 'Rhaliq2 say+spawn+timer stays member (not wave_type)');
assert_true(isset($hohVRoles[211093]) && isset($hohVRoles[211090]), 'Villagers table NPCs added to encounter members');
assert_true(isset($hohVRoles[211105]) && isset($hohVRoles[211104]) && isset($hohVRoles[211103]), 'Attackers t[1] expanded to all attacker IDs');
$hohVCustSpawns = array();
$hohVAttackerToRhaliq = array();
foreach ($hohV['script_edges'] as $e) {
	if ($e['trigger_kind'] === 'death' && $e['edge_kind'] === 'spawn2') {
		if ((int)$e['from_npc_id'] === 211078) {
			$hohVCustSpawns[(int)$e['to_npc_id']] = $e;
		}
		if ((int)$e['to_npc_id'] === 211106) {
			$hohVAttackerToRhaliq[(int)$e['from_npc_id']] = true;
		}
	}
}
assert_true(count($hohVCustSpawns) === 5, 'Custodian death spawns 2 villagers + 3 attackers via StartEvent');
assert_true(isset($hohVCustSpawns[211105]) && (float)$hohVCustSpawns[211105]['x'] === 930.0 && (float)$hohVCustSpawns[211105]['y'] === 1968.0, 'Attacker table x/y coords preserved');
assert_true(count($hohVAttackerToRhaliq) === 3, 'All 3 attackers expand EventSuccess -> Rhaliq2');

// HoHA Crazed-shaped 3D TRASH table + BOSSES[room] + for i, typeid in ipairs(const_array)
$hohC = parse_lua_file($fixtures . '/encounter_hoha_crazed.lua', 'hohonora/encounters/Crazed.lua');
$hohCCustTargets = array();
$hohCTrashToBoss = array();
$hohCBossToAlekson = array();
foreach ($hohC['script_edges'] as $e) {
	if ($e['trigger_kind'] === 'death' && ($e['edge_kind'] === 'spawn2' || $e['edge_kind'] === 'unique_spawn')) {
		$frm = (int)$e['from_npc_id'];
		$to = (int)$e['to_npc_id'];
		if ($frm === 211078) {
			$hohCCustTargets[$to] = $e;
		}
		if (($frm === 211074 || $frm === 211075) && ($to === 211084 || $to === 211086)) {
			$hohCTrashToBoss[$frm . '->' . $to] = $e;
		}
		if (($frm === 211084 || $frm === 211086) && $to === 211108) {
			$hohCBossToAlekson[$frm] = true;
		}
	}
}
assert_true(isset($hohCCustTargets[211082]) && isset($hohCCustTargets[211074]) && isset($hohCCustTargets[211075]), 'Crazed Custodian spawns Miranda + 3D TRASH types');
assert_true($hohCCustTargets[211074]['x'] === null && $hohCCustTargets[211074]['y'] === null, 'Crazed (0,0) sentinel coords kept null');assert_true((float)$hohCCustTargets[211075]['x'] === -2958.0 && (float)$hohCCustTargets[211075]['y'] === -1552.0, 'Crazed room 2 trash coords preserved');
assert_true(count($hohCTrashToBoss) >= 2, 'Crazed trash death expands BOSSES[room] unique_spawn');
assert_true(count($hohCBossToAlekson) === 2, 'Crazed bosses expand EventSuccess -> Alekson2');

// ChooseRandom(ARR[1], ARR[2]) + ARR[math.random(N)]
$rndEnc = parse_lua_file($fixtures . '/encounter_random_table_spawns.lua', 'postorms/encounters/RandomPool.lua');
$rndTargets = array();
foreach ($rndEnc['script_edges'] as $e) {
	if ($e['trigger_kind'] === 'death' && $e['edge_kind'] === 'spawn2' && (int)$e['from_npc_id'] === 154091) {
		$rndTargets[(int)$e['to_npc_id']] = $e['confidence'];
	}
}
assert_true(isset($rndTargets[210466]) && isset($rndTargets[210465]) && $rndTargets[210466] === 'choose_random', 'ChooseRandom(ARR[1], ARR[2]) resolves array elements');
assert_true(isset($rndTargets[154353]) && isset($rndTargets[154354]) && isset($rndTargets[154355]) && $rndTargets[154353] === 'table_field', 'ARR[math.random(N)] resolves flat array elements');

// Bounded random spawn boxes (inline + local-var math.random; relative GetX() excluded)
$boxList = extract_bounded_quest_spawns(file_get_contents($fixtures . '/bounded_spawn_boxes.lua'), 'templeveeshan/encounters/BoundedBoxes.lua');
$boxesByNpc = array();
foreach ($boxList as $b) {
	$boxesByNpc[(int)$b['npc_id']][] = $b;
}
assert_true(isset($boxesByNpc[124156]) && count($boxesByNpc[124156]) === 1, 'Inline math.random dedupes identical boxes for local-const NPC');
assert_true((float)$boxesByNpc[124156][0]['min_x'] === -782.0 && (float)$boxesByNpc[124156][0]['max_x'] === -695.0 && (float)$boxesByNpc[124156][0]['min_y'] === 468.0 && (float)$boxesByNpc[124156][0]['max_y'] === 555.0, 'Inline math.random bounds normalized');
assert_true(isset($boxesByNpc[154360]) && isset($boxesByNpc[154361]), 'Inline math.random expands eq.ChooseRandom NPC targets');
assert_true(isset($boxesByNpc[154353]) && isset($boxesByNpc[154354]), 'Inline math.random expands ARR[math.random(N)] NPC targets');
assert_true(isset($boxesByNpc[210469]) && (float)$boxesByNpc[210469][0]['min_x'] === -1172.0 && (float)$boxesByNpc[210469][0]['max_y'] === 6069.0, 'Local-var x/y math.random bounds extracted');
assert_true(isset($boxesByNpc[210470]) && (float)$boxesByNpc[210470][0]['min_x'] === 248.0 && (float)$boxesByNpc[210470][0]['max_x'] === 442.0 && (float)$boxesByNpc[210470][0]['min_y'] === -2412.0 && (float)$boxesByNpc[210470][0]['max_y'] === -2364.0, 'Dual-assign local x, y = math.random(...) bounds extracted');
assert_true(!isset($boxesByNpc[207299]) && !isset($boxesByNpc[207300]), 'Relative e.self:GetX() + math.random(...) excluded from bounded boxes');

// Table-driven encounter spawn coordinates (var aliases, multi-row dedupe, keyed nested, named record, coord-only loop, Xegony WAVES[roll][col])
$tcEnc = parse_lua_file($fixtures . '/encounter_table_coords.lua', 'hohonora/encounters/TableCoords.lua');
$tcByNpc = array();
foreach ($tcEnc['script_edges'] as $e) {
	if ($e['edge_kind'] === 'spawn2' || $e['edge_kind'] === 'unique_spawn') {
		$tcByNpc[(int)$e['to_npc_id']][] = $e;
	}
}
// (0,0) row is kept as a separate null-coord edge (no longer suppressed); the two explicit rows stay concrete.
$tcConcrete211074 = array_values(array_filter($tcByNpc[211074], function ($e) { return $e['x'] !== null; }));
assert_true(isset($tcByNpc[211074]) && count($tcByNpc[211074]) === 3 && count($tcConcrete211074) === 2, 'Crazed mobx=t2[2]: 2 explicit coords + 1 kept null (0,0) row');
assert_true((float)$tcConcrete211074[0]['x'] === -2704.0 && (float)$tcConcrete211074[1]['x'] === -2914.0, 'Crazed multi-row distinct x coords preserved');
assert_true(isset($tcByNpc[217077]) && count($tcByNpc[217077]) === 2 && (float)$tcByNpc[217077][0]['x'] === -588.0 && (float)$tcByNpc[217077][0]['y'] === -1621.0, 'Fennin keyed nested SPAWNS l[2], l[1], l[3] extracted');
assert_true(isset($tcByNpc[217054]) && (float)$tcByNpc[217054][0]['x'] === -1504.0 && (float)$tcByNpc[217054][0]['y'] === -930.0, 'Fennin phase 4 boss extracted from keyed SPAWNS');
assert_true(isset($tcByNpc[48371]) && (float)$tcByNpc[48371][0]['x'] === 587.0 && (float)$tcByNpc[48371][0]['y'] === 1091.0 && (float)$tcByNpc[48371][0]['z'] === -70.0, 'RingOfFear SPHERE_SPAWN.x/.y/.z+5 extracted');
assert_true(isset($tcByNpc[210473]) && count($tcByNpc[210473]) === 2 && (float)$tcByNpc[210473][0]['x'] === -100.0 && (float)$tcByNpc[210473][1]['x'] === -150.0, 'Drornok coord-only loop + ChooseRandom extracts all coords');
assert_true(isset($tcByNpc[215416]) && (float)$tcByNpc[215416][0]['x'] === -534.0 && (float)$tcByNpc[215416][0]['y'] === 268.0, 'Xegony WAVES[roll][col] local var aliases extracted');

// Full real Crazed.lua: Custodian death (StartEvent) must yield all 18 spawns:
// 15 with coordinates + 3 (0,0) sentinels flagged death_location (2 separate CRAZED2 rows kept).
$crazedFull = parse_lua_file($fixtures . '/encounter_hoha_crazed_full.lua', 'hohonora/encounters/Crazed.lua');
$custSpawns = array();
foreach ($crazedFull['script_edges'] as $e) {
	if ((int)$e['from_npc_id'] === 211078 && $e['trigger_kind'] === 'death' && $e['edge_kind'] === 'spawn2') {
		$custSpawns[] = $e;
	}
}
$custConcrete = 0;
$custDeathLoc = array();
foreach ($custSpawns as $e) {
	if ($e['x'] !== null && $e['y'] !== null) {
		$custConcrete++;
	}
	if ($e['confidence'] === 'death_location') {
		$custDeathLoc[(int)$e['to_npc_id']] = isset($custDeathLoc[(int)$e['to_npc_id']]) ? $custDeathLoc[(int)$e['to_npc_id']] + 1 : 1;
	}
}
assert_true(count($custSpawns) === 18, 'Custodian death yields 18 spawn edges (Miranda, Ydira, 16 trash)');
assert_true($custConcrete === 15, 'Custodian death: 15 spawns have concrete coordinates');
assert_true(array_sum($custDeathLoc) === 3, 'Custodian death: 3 (0,0) sentinels flagged death_location');
assert_true(isset($custDeathLoc[211074]) && $custDeathLoc[211074] === 1 && isset($custDeathLoc[211118]) && $custDeathLoc[211118] === 2, 'sentinels: 1 CRAZED1 + 2 separate CRAZED2 rows (not merged)');
assert_true(count(array_filter($custSpawns, function ($e) { return $e['x'] === null; })) === 3, 'death_location sentinels keep null coords (no map points)');

// Wave cadence + per-wave size (set_timer durations, math.random ranges, GetRandoms count)
$waveLocals = array('WAVE_GAP' => 120000);
$waveArrays = array('WAVE_TIMES' => array(60000, 90000, 120000));
$e1 = wave_eval_int_expr('100000 + math.random(1, 10) * 1000', $waveLocals, $waveArrays);
assert_true($e1 !== null && $e1['min'] === 101000 && $e1['max'] === 110000, 'wave expr: base + math.random(a,b)*k → 1:41-1:50');
$e2 = wave_eval_int_expr('70000 + math.random(10000)', $waveLocals, $waveArrays);
assert_true($e2 !== null && $e2['min'] === 70001 && $e2['max'] === 80000, 'wave expr: base + math.random(n) → range');
$e3 = wave_eval_int_expr('WAVE_GAP', $waveLocals, $waveArrays);
assert_true($e3 !== null && $e3['min'] === 120000 && $e3['max'] === 120000, 'wave expr: local const resolves');
$e4 = wave_eval_int_expr('WAVE_TIMES[wave]', $waveLocals, $waveArrays);
assert_true($e4 !== null && $e4['min'] === 60000 && $e4['max'] === 120000, 'wave expr: flat int table → min/max over stages');
assert_true(wave_eval_int_expr('timers[e.self:GetID()] or BOTTLE_TIMER', $waveLocals, $waveArrays) === null, 'wave expr: runtime-indexed fallback stays unresolved');
assert_true(wave_eval_int_expr('UNKNOWN_CONST + 5', $waveLocals, $waveArrays) === null, 'wave expr: unknown identifier not invented');

$waveEnc = parse_lua_file($fixtures . '/encounter_wave_cadence.lua', 'grimling/encounters/WaveCadence.lua');
$wRows = $waveEnc['encounter_waves'];
$wByKey = array();
foreach ($wRows as $w) {
	$wByKey[$w['kind'] . ':' . $w['timer_name']] = $w;
}
assert_true(isset($wByKey['delay:start']) && $wByKey['delay:start']['min_ms'] === 30000, 'wave cadence: first wave delay 30s on "start"');
assert_true(isset($wByKey['chain:wave']) && $wByKey['chain:wave']['after_timer'] === 'start' && $wByKey['chain:wave']['min_ms'] === 101000 && $wByKey['chain:wave']['max_ms'] === 110000, 'wave cadence: "wave" armed after "start" every 1:41-1:50');
assert_true(isset($wByKey['interval:reinforce']) && $wByKey['interval:reinforce']['min_ms'] === 120000, 'wave cadence: constant-driven self re-arming timer');
assert_true(isset($wByKey['size:start']) && (int)$wByKey['size:start']['count_min'] === 2 && (int)$wByKey['size:start']['count_max'] === 5, 'wave size: GetRandoms(#SPAWNS, math.random(2,5)) → 2-5');
assert_true(isset($wByKey['size:start']) && (int)$wByKey['size:start']['pool_points'] === 3, 'wave size: SPAWNS pool of 3 points');
assert_true(isset($wByKey['size:start']) && strpos($wByKey['size:start']['note'], '5%') !== false, 'wave size: ~5% officer swap noted');
assert_true(!isset($wByKey['delay:Sentry']) && !isset($wByKey['delay:depop']), 'wave cadence ignores non-wave timers');

// Callers overlay carries the scripted 5-wave / rest cycle and per-wave size.
$cWaves = isset($callers['encounter_waves']) ? $callers['encounter_waves'] : array();
$cSizes = array_values(array_filter($cWaves, function ($w) { return $w['kind'] === 'size'; }));
assert_true(count($cSizes) === 1 && (int)$cSizes[0]['count_min'] === 3 && (int)$cSizes[0]['pool_points'] === 6 && $cSizes[0]['source'] === 'manual', 'Callers overlay: 3 NPCs per wave from 6 cave spots');
$cInts = array_values(array_filter($cWaves, function ($w) { return $w['kind'] === 'interval'; }));
assert_true(count($cInts) === 2 && $cInts[0]['min_ms'] === 118000 && $cInts[0]['max_ms'] === 180000 && $cInts[1]['min_ms'] === 375000, 'Callers overlay: bottle/jug/keg gap and 6:15 rest');

// Ring10 overlay (scripted per-wave delays); not applied to other scripts.
$ring10 = parse_lua_text(file_get_contents($fixtures . '/encounter_callers_farm.lua'), 'encounters/Ring10.lua');
assert_true(count($ring10['encounter_waves']) === 8 && $ring10['encounter_waves'][0]['kind'] === 'delay' && $ring10['encounter_waves'][0]['min_ms'] === 125000, 'Ring10 overlay: 19-wave schedule rows');
$notRing10 = parse_lua_text(file_get_contents($fixtures . '/encounter_callers_farm.lua'), 'encounters/NotRing10.lua');
assert_true(count($notRing10['encounter_waves']) !== 8, 'Ring10 overlay does not apply to other scripts');

// Clear gates: kill-all counts, not "any death of these types".
$clearCount = parse_lua_file($fixtures . '/clear_count_jeplak.lua', 'postorms/encounters/ClearCount.lua');
$clearSpawn = '';
$clearActivate = '';
foreach ($clearCount['script_edges'] as $e) {
	if ($e['trigger_kind'] !== 'death' || (int)$e['from_npc_id'] !== 210099) {
		continue;
	}
	if ($e['edge_kind'] === 'spawn2' && (int)$e['to_npc_id'] === 210099) {
		$clearSpawn = $e['trigger_detail'];
	}
	if ($e['edge_kind'] === 'activate' && (int)$e['to_npc_id'] === 210403) {
		$clearActivate = $e['trigger_detail'];
	}
}
assert_true($clearSpawn === 'clear:3;spawn:2', 'CountDead gate: kill all 3 spawn points to spawn 2');
assert_true($clearActivate === 'clear:3', 'CountDead gate activates the boss without a fake spawn');

$clearIsle = parse_lua_file($fixtures . '/clear_count_island.lua', 'poair/encounters/ClearIsle.lua');
$isleDetail = '';
$addDetail = '';
$bossDetail = '';
foreach ($clearIsle['script_edges'] as $e) {
	if ($e['trigger_kind'] !== 'death') {
		continue;
	}
	if ((int)$e['from_npc_id'] === 215026 && (int)$e['to_npc_id'] === 215397 && ($e['edge_kind'] === 'spawn2' || $e['edge_kind'] === 'unique_spawn')) {
		$isleDetail = $e['trigger_detail'];
	}
	if ((int)$e['from_npc_id'] === 215397 && (int)$e['to_npc_id'] === 215399) {
		$addDetail = $e['trigger_detail'];
	}
	if ((int)$e['from_npc_id'] === 215399 && (int)$e['to_npc_id'] === 215393) {
		$bossDetail = $e['trigger_detail'];
	}
}
assert_true($isleDetail === 'clear:3;spawn:2;repop:18m', 'CheckIsland: kill all 3, spawn 2, repop after 18 minutes');
assert_true($addDetail === 'clear:2', 'all of the spawned add type must die before the boss');
assert_true($bossDetail === 'death_complete', 'ungated boss death stays a single-death spawn');

require_once dirname(__DIR__) . '/../includes/quest_helpers.php';

// Start vs win trade buckets (Ring10-style rewarded arming handoff before waves).
$ring10Trades = array(
	array('id' => 1, 'npc_id' => 118029, 'give_ids' => array(30369), 'reward_ids' => array(30369, 18511)), // ring → Orders
	array('id' => 2, 'npc_id' => 118052, 'give_ids' => array(18511), 'reward_ids' => array()), // Orders → Zrelik (arm)
	array('id' => 3, 'npc_id' => 118085, 'give_ids' => array(1739, 30369), 'reward_ids' => array(1741, 30385)), // head+ring win
	array('id' => 4, 'npc_id' => 118055, 'give_ids' => array(1741), 'reward_ids' => array(30379)), // trophy win
);
$ring10Buckets = quest_encounter_classify_trade_buckets(
	$ring10Trades,
	array(),
	array(118029 => true, 118052 => true, 118085 => true, 118055 => true)
);
$ring10StartIds = array_map(function ($t) { return (int)$t['id']; }, $ring10Buckets['start']);
$ring10WinIds = array_map(function ($t) { return (int)$t['id']; }, $ring10Buckets['win']);
assert_true($ring10StartIds === array(1, 2), 'Ring10: ring→Orders and Orders→Zrelik are start trades');
assert_true($ring10WinIds === array(3, 4), 'Ring10: head+ring and trophy stay win trades');
$ring10Ordered = quest_order_trade_chain($ring10Buckets['start']);
assert_true(array_map(function ($t) { return (int)$t['id']; }, $ring10Ordered) === array(1, 2), 'Ring10: start chain orders ring→Orders before Orders handoff');

$townStart = array(
	array('id' => 10, 'npc_id' => 50001, 'give_ids' => array(28700), 'reward_ids' => array(28710)), // town contract reward
	array('id' => 11, 'npc_id' => 50002, 'give_ids' => array(28710), 'reward_ids' => array(100)), // cave stop
);
$townBuckets = quest_encounter_classify_trade_buckets(
	$townStart,
	array(50001 => true),
	array(50002 => true)
);
assert_true(array_map(function ($t) { return (int)$t['id']; }, $townBuckets['start']) === array(10), 'Callers-like town rewarded trade stays start');
assert_true(array_map(function ($t) { return (int)$t['id']; }, $townBuckets['win']) === array(11), 'Callers-like cave stop stays win');

$husmanTrades = array(
	array('id' => 20, 'npc_id' => 60001, 'give_ids' => array(9001), 'reward_ids' => array()), // rooted no-reward start
	array('id' => 21, 'npc_id' => 60001, 'give_ids' => array(9002), 'reward_ids' => array(9100)), // rooted stop reward
);
$husmanBuckets = quest_encounter_classify_trade_buckets(
	$husmanTrades,
	array(),
	array(60001 => true)
);
assert_true(array_map(function ($t) { return (int)$t['id']; }, $husmanBuckets['start']) === array(20), 'rooted no-reward trade is start');
assert_true(array_map(function ($t) { return (int)$t['id']; }, $husmanBuckets['win']) === array(21), 'rooted stop-with-reward stays win');

$gated = quest_clear_gate_parse('clear:23;spawn:8');
$gatedSent = quest_clear_death_sentence($gated, 'trash', 'trash', 'Jeplak', 3);
assert_true(strpos($gatedSent, 'Kill all 23 of trash') === 0, 'gated sentence leads with the kill count');
assert_true(strpos($gatedSent, 'spawn 8 of trash') !== false && strpos($gatedSent, 'make Jeplak attackable') !== false, 'gated sentence includes spawn count and activation');
$repop = quest_clear_gate_parse('clear:19;spawn:4;repop:18m');
$repopSent = quest_clear_death_sentence($repop, 'isle', 'firesurgers', '', 6);
assert_true(strpos($repopSent, 'Kill all 19 of isle') !== false && strpos($repopSent, 'repop after 18 minutes') !== false, 'repop minutes are stated');
$total = quest_clear_gate_parse('clear:11;total:34');
$totalSent = quest_clear_death_sentence($total, 'trash', '', 'Jeplak', 3);
assert_true(strpos($totalSent, 'Kill all 11 of trash (34 total)') === 0 && strpos($totalSent, 'make Jeplak attackable') !== false, 'running kill total is kept beside the smaller list');
$plain = quest_clear_death_sentence(null, 'Jeplak', 'Jeplak, castaway', '', 1);
assert_true($plain === 'On death, Jeplak spawns Jeplak, castaway', 'ungated single death stays On death');
$any = quest_clear_death_sentence(null, 'A, B', 'X', '', 2);
assert_true($any === 'On death, A, B spawn X', 'ungated shared handler is any death, not kill all');
$collide = quest_name_collide_ids(array(210403 => 'Jeplak', 210472 => 'Jeplak', 210461 => 'castaway'));
assert_true(isset($collide[210403]) && isset($collide[210472]) && !isset($collide[210461]), 'same display name gets the npc id');

$windsurger = array(
	'froms' => array(215398),
	'produces' => array(215399, 215429),
	'spawns' => array(215399, 215429),
	'activates' => array(),
	'gate' => quest_clear_gate_parse('clear:4'),
	'chain' => null,
);
$avatarStep = array(
	'froms' => array(215399),
	'produces' => array(215393),
	'spawns' => array(215393),
	'activates' => array(),
	'gate' => null,
	'chain' => array(215399, 215393),
);
$wizard = array(
	'froms' => array(215450),
	'produces' => array(215430),
	'spawns' => array(215430),
	'activates' => array(),
	'gate' => null,
	'chain' => array(215450, 215430),
);
$islePhoenix = array(
	'froms' => array(215026),
	'produces' => array(215397),
	'spawns' => array(215397),
	'activates' => array(),
	'gate' => quest_clear_gate_parse('clear:19;spawn:4;repop:18m'),
	'chain' => null,
);
$stitchNames = array(
	215398 => 'A Phoenix Windsurger',
	215399 => 'Melernil Faal`Armanna',
	215429 => 'A Firewing Imitor',
	215393 => 'Avatar of Mist',
	215450 => 'A Wind Phoenix',
	215430 => 'Ardent Phoenix of Xegony',
	215026 => 'A Wind Phoenix',
	215397 => 'A Phoenix Firesurger',
);
$stitched = quest_stitch_mechanic_steps(array($avatarStep, $wizard, $windsurger));
assert_true(count($stitched) === 2, 'clear gate and the death it feeds become one branch; the side path stays separate');
$main = null;
foreach ($stitched as $branch) {
	if (count($branch) === 2) {
		$main = $branch;
	}
}
$mainSent = quest_render_mechanic_branch($main, '', array(), $stitchNames);
assert_true(strpos($mainSent, 'Kill all 4') !== false && strpos($mainSent, 'Avatar of Mist') !== false && strpos($mainSent, ', then ') !== false, 'Melernil clear and avatar death are one sentence');
assert_true(strpos($mainSent, 'Progression:') === false, 'a stitched branch is not a leftover Progression tail');
$phoenixSteps = array($islePhoenix, $wizard);
$phoenixCollide = quest_mechanic_name_collide($phoenixSteps, $stitchNames);
$phoenixBranches = quest_stitch_mechanic_steps($phoenixSteps);
$sideSent = '';
foreach ($phoenixBranches as $branch) {
	$sentence = quest_render_mechanic_branch($branch, '', $phoenixCollide, $stitchNames);
	if (strpos($sentence, 'Ardent') !== false) {
		$sideSent = $sentence;
	}
}
assert_true(strpos($sideSent, '215450') !== false && strpos($sideSent, 'Progression:') === 0, 'the wizard phoenix side path keeps its own progression line and npc id');

fwrite(STDOUT, "\nLimitations (by design):\n");
fwrite(STDOUT, "- Multiline check_turn_in / count_handed_item tables are not extracted.\n");
fwrite(STDOUT, "- Variable item ids and ChooseRandom/math.random item rewards are not invented.\n");
fwrite(STDOUT, "- GetFactionValue gates map to NPC primary faction (heuristic).\n");
fwrite(STDOUT, "- Helper death spawns beyond one call level unsupported; resolvable ChooseRandom NPC ids become candidate death edges (NULL coords).\n");
fwrite(STDOUT, "- Nested wave/MOBS table registrations unsupported (flat ipairs local-int-array still expands).\n");
fwrite(STDOUT, "- Loop NPC ids only expand for for _, id in ipairs(local_int_array).\n");
fwrite(STDOUT, "- GetX() dynamic spawn coords stay null (edges still recorded).\n");
fwrite(STDOUT, "- Encounter signal/timer/waypoint edges → quest_script_edge; wave tables are candidates; timer cadence and per-wave size are stored in quest_encounter_wave when literal (else NULL).\n");
fwrite(STDOUT, "- Opaque phase/victory gates and math.random wave picks are not invented; potime prose overlays may remain.\n");
fwrite(STDOUT, "- ipairs loop register_npc_event NPC ids without literal/const 3rd arg are unresolved.\n");
fwrite(STDOUT, "- count_handed_item multi-id arrays are listed as Give items (OR vs AND approximate).\n");
fwrite(STDOUT, "- Dynamic move_to/MoveTo args are skipped; set_timer durations built from unknown variables, and per-wave counts from variable-driven tables, stay NULL (see manual_waves.php / manual_callers.php overlays).\n");
fwrite(STDOUT, "- Handle MoveTo requires Ident = eq.spawn2(npcId,…) in the same file; DB pathgrids from spawn2 2nd arg are stored on quest_spawn.pathgrid.\n");
fwrite(STDOUT, "\n$pass passed, $fail failed\n");
exit($fail > 0 ? 1 : 0);
