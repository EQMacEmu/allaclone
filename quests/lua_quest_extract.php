<?php
/**
 * Pure Lua quest extraction helpers (no DB writes).
 * Used by import_lua_quests.php and quests/tests.
 *
 * Heuristic limits: offline regex / balanced-slice extraction; misses
 * concatenated strings, variable item ids, deep nesting, dynamic spawn /
 * MovePC coords, nested wave-table registrations, and non-literal
 * register_npc_event NPC ids outside ipairs(local-int-array) loops.
 * Death spawn2/unique_spawn with eq.ChooseRandom(literal|local-const ids)
 * expands to candidate edges (NULL coords); unresolved ChooseRandom /
 * math.random NPC args remain dynamic_death_spawn hints.
 * Encounter scripts: signal/timer/waypoint control-flow → script_edges
 * (see lua_quest_encounter_extract.php); wave tables are candidate pools.
 */

if (!defined('ALLACLONE_LUA_QUEST_EXTRACT')) {
	define('ALLACLONE_LUA_QUEST_EXTRACT', '1.8.0');
}

require_once dirname(__FILE__) . '/lua_quest_encounter_extract.php';
require_once dirname(__FILE__) . '/lua_quest_wave_extract.php';

function normalize_npc_key($name) {
	$s = strtolower(str_replace('_', ' ', $name));
	$s = preg_replace('/^[#~!]+/', '', $s);
	$s = preg_replace('/\s+/', ' ', trim($s));
	return $s;
}

function standing_label_for_raw($minRaw) {
	// Approximate EQ faction bands (raw character_faction_values). Heuristic.
	if ($minRaw >= 1100) return 'Ally+';
	if ($minRaw >= 750) return 'Warmly+';
	if ($minRaw >= 500) return 'Kindly+';
	if ($minRaw >= 100) return 'Amiably+';
	if ($minRaw >= 0) return 'Indifferent+';
	if ($minRaw >= -100) return 'Apprehensive+';
	if ($minRaw >= -500) return 'Dubious+';
	if ($minRaw >= -750) return 'Threateningly+';
	return 'Ready to attack+';
}

/** Parse give-side currency keys from a check_turn_in {...} body. */
function parse_turn_in_give_currency($body) {
	$out = array('copper' => 0, 'silver' => 0, 'gold' => 0, 'platinum' => 0);
	foreach (array_keys($out) as $coin) {
		if (preg_match('/\b' . $coin . '\s*=\s*(\d+)/i', $body, $m)) {
			$out[$coin] = (int)$m[1];
		}
	}
	return $out;
}

function trade_fingerprint($trade) {
	$g = isset($trade['give_currency']) ? $trade['give_currency'] : array('copper' => 0, 'silver' => 0, 'gold' => 0, 'platinum' => 0);
	$r = $trade['reward'];
	$giveIds = $trade['give_ids'];
	sort($giveIds);
	$rewardIds = $r['reward_item_ids'];
	sort($rewardIds);
	return implode('|', array(
		$trade['script_file'],
		(int)$trade['line_no'],
		implode(',', $giveIds),
		(int)$g['copper'] . ',' . (int)$g['silver'] . ',' . (int)$g['gold'] . ',' . (int)$g['platinum'],
		implode(',', $rewardIds),
		(int)$r['reward_exp'],
		(int)$r['copper'] . ',' . (int)$r['silver'] . ',' . (int)$r['gold'] . ',' . (int)$r['platinum'],
	));
}

function empty_quest_reward() {
	return array(
		'reward_item_ids' => array(),
		'reward_exp' => 0,
		'reward_faction_flag' => 0,
		'copper' => 0,
		'silver' => 0,
		'gold' => 0,
		'platinum' => 0,
		'faction_hits' => array(),
	);
}

/**
 * Build local NAME => digits map from a Lua script (first assignment wins).
 */
function extract_lua_local_int_consts($text) {
	$text = lua_mask_comments($text);
	$map = array();
	if (preg_match_all('/\blocal\s+([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(\d{3,})\b/', $text, $m, PREG_SET_ORDER)) {
		foreach ($m as $hit) {
			if (!isset($map[$hit[1]])) {
				$map[$hit[1]] = (int)$hit[2];
			}
		}
	}
	return $map;
}

/**
 * Advance $i past a Lua comment starting at '--', or return false.
 * Handles --[[ ... ]] / --[=[ ... ]=] and line comments.
 */
function lua_skip_comment($text, &$i) {
	$len = strlen($text);
	if ($i + 1 >= $len || $text[$i] !== '-' || $text[$i + 1] !== '-') {
		return false;
	}
	$i += 2;
	if ($i < $len && $text[$i] === '[') {
		$eq = 0;
		$j = $i + 1;
		while ($j < $len && $text[$j] === '=') {
			$eq++;
			$j++;
		}
		if ($j < $len && $text[$j] === '[') {
			$close = ']' . str_repeat('=', $eq) . ']';
			$pos = strpos($text, $close, $j + 1);
			$i = ($pos === false) ? $len : ($pos + strlen($close));
			return true;
		}
	}
	while ($i < $len && $text[$i] !== "\n" && $text[$i] !== "\r") {
		$i++;
	}
	return true;
}

/**
 * Replace Lua comments with spaces, retaining strings, byte offsets and newlines.
 * Both quoted strings and long-bracket strings may contain literal '--' text.
 */
function lua_mask_comments($text) {
	if (strpos($text, '--') === false) {
		return $text;
	}
	$len = strlen($text);
	$out = '';
	$copied = 0;
	$i = 0;
	while ($i < $len) {
		$ch = $text[$i];
		if ($ch === '"' || $ch === "'") {
			$quote = $ch;
			$i++;
			while ($i < $len) {
				if ($text[$i] === '\\') {
					$i = min($i + 2, $len);
				} elseif ($text[$i++] === $quote) {
					break;
				}
			}
			continue;
		}
		if ($ch === '[' && preg_match('/\G\[(=*)\[/', $text, $m, 0, $i)) {
			$close = ']' . $m[1] . ']';
			$end = strpos($text, $close, $i + strlen($m[0]));
			$i = $end === false ? $len : $end + strlen($close);
			continue;
		}
		$start = $i;
		if ($ch === '-' && lua_skip_comment($text, $i)) {
			$out .= substr($text, $copied, $start - $copied);
			$out .= preg_replace('/[^\r\n]/', ' ', substr($text, $start, $i - $start));
			$copied = $i;
			continue;
		}
		$i++;
	}
	return $out . substr($text, $copied);
}

/**
 * Find closing delimiter index for '{' or '(' at $openPos.
 * Skips strings and -- comments.
 * Returns -1 if unbalanced.
 */
function lua_find_matching_delim($text, $openPos) {
	$len = strlen($text);
	if ($openPos < 0 || $openPos >= $len) {
		return -1;
	}
	$open = $text[$openPos];
	if ($open === '{') {
		$close = '}';
	} elseif ($open === '(') {
		$close = ')';
	} else {
		return -1;
	}
	$depth = 0;
	$inStr = false;
	$strQ = '';
	for ($i = $openPos; $i < $len; $i++) {
		$ch = $text[$i];
		if ($inStr) {
			if ($ch === '\\' && $i + 1 < $len) {
				$i++;
				continue;
			}
			if ($ch === $strQ) {
				$inStr = false;
			}
			continue;
		}
		if ($ch === '-' && lua_skip_comment($text, $i)) {
			$i--; // for-loop will ++
			continue;
		}
		if ($ch === '"' || $ch === "'") {
			$inStr = true;
			$strQ = $ch;
			continue;
		}
		if ($ch === $open) {
			$depth++;
		} elseif ($ch === $close) {
			$depth--;
			if ($depth === 0) {
				return $i;
			}
		}
	}
	return -1;
}

/**
 * Slice inclusive balanced {...} or (...) starting at $openPos, or null.
 */
function lua_slice_balanced($text, $openPos) {
	$end = lua_find_matching_delim($text, $openPos);
	if ($end < 0) {
		return null;
	}
	return substr($text, $openPos, $end - $openPos + 1);
}

/**
 * Convert a byte offset in $text to 1-based line number.
 */
function lua_offset_to_line($text, $offset) {
	if ($offset <= 0) {
		return 1;
	}
	return substr_count(substr($text, 0, $offset), "\n") + 1;
}

/**
 * Parse body of a Lua function starting at the `function` keyword offset.
 * Returns array(body_text, body_start, end_keyword_offset, paren_open, paren_close) or null.
 * Callers should pass comment-masked text when scanning whole scripts.
 */
function extract_lua_function_body_at($text, $fnKeywordOffset) {
	$parenOpen = strpos($text, '(', $fnKeywordOffset);
	if ($parenOpen === false) {
		return null;
	}
	$parenClose = lua_find_matching_delim($text, $parenOpen);
	if ($parenClose < 0) {
		return null;
	}
	$bodyStart = $parenClose + 1;
	$len = strlen($text);
	$depth = 1; // the function itself
	$inStr = false;
	$strQ = '';
	$i = $bodyStart;
	while ($i < $len) {
		$ch = $text[$i];
		if ($inStr) {
			if ($ch === '\\' && $i + 1 < $len) {
				$i += 2;
				continue;
			}
			if ($ch === $strQ) {
				$inStr = false;
			}
			$i++;
			continue;
		}
		if ($ch === '-' && lua_skip_comment($text, $i)) {
			continue;
		}
		if ($ch === '"' || $ch === "'") {
			$inStr = true;
			$strQ = $ch;
			$i++;
			continue;
		}
		if (preg_match('/\G\b(function|if|for|while|repeat)\b/i', $text, $km, 0, $i)) {
			$depth++;
			$i += strlen($km[0]);
			continue;
		}
		if (preg_match('/\G\buntil\b/i', $text, $um, 0, $i)) {
			$depth--;
			$i += strlen($um[0]);
			if ($depth === 0) {
				return null;
			}
			continue;
		}
		if (preg_match('/\G\bend\b/i', $text, $em, 0, $i)) {
			$depth--;
			if ($depth === 0) {
				$body = substr($text, $bodyStart, $i - $bodyStart);
				return array($body, $bodyStart, $i, $parenOpen, $parenClose);
			}
			$i += strlen($em[0]);
			continue;
		}
		$i++;
	}
	return null;
}

/**
 * Find top-level function Name(...) ... end body text (excluding the end line).
 * Returns array(body_text, start_offset, end_offset) or null.
 */
function extract_lua_function_body($text, $funcName) {
	$text = lua_mask_comments($text);
	$re = '/\bfunction\s+' . preg_quote($funcName, '/') . '\s*\(/i';
	if (!preg_match($re, $text, $m, PREG_OFFSET_CAPTURE)) {
		return null;
	}
	$info = extract_lua_function_body_at($text, $m[0][1]);
	if ($info === null) {
		return null;
	}
	return array($info[0], $info[1], $info[2]);
}

/** Parameter names inside function(...); null entries for non-simple params. */
function extract_lua_param_names($text, $parenOpen, $parenClose) {
	$inside = substr($text, $parenOpen + 1, $parenClose - $parenOpen - 1);
	$params = array();
	if (trim($inside) === '') {
		return $params;
	}
	foreach (explode(',', $inside) as $p) {
		$p = trim($p);
		if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $p)) {
			$params[] = $p;
		} else {
			$params[] = null;
		}
	}
	return $params;
}

/** Resolve a simple Lua int token (digits or local const). */
function resolve_lua_int_token($token, $locals) {
	$token = trim($token);
	if ($token === '') {
		return null;
	}
	if (ctype_digit($token)) {
		return (int)$token;
	}
	if (isset($locals[$token])) {
		return (int)$locals[$token];
	}
	return null;
}

/**
 * Extract top-level { ... } balanced child slices inside a Lua table body.
 */
function lua_extract_top_level_braces($inner) {
	$slices = array();
	$len = strlen($inner);
	$i = 0;
	while ($i < $len) {
		$ch = $inner[$i];
		if ($ch === '"' || $ch === "'") {
			$q = $ch;
			$i++;
			while ($i < $len) {
				if ($inner[$i] === '\\') {
					$i += 2;
					continue;
				}
				if ($inner[$i] === $q) {
					$i++;
					break;
				}
				$i++;
			}
			continue;
		}
		if ($ch === '{') {
			$sl = lua_slice_balanced($inner, $i);
			if ($sl === null) {
				break;
			}
			$slices[] = $sl;
			$i += strlen($sl);
			continue;
		}
		$i++;
	}
	return $slices;
}

/**
 * Split a flat Lua table row { a, b, c } into 1-based column values
 * (int/float literals or resolved local int consts; null for other expressions).
 */
function lua_parse_tuple_row($rowSlice, $locals) {
	$inner = substr($rowSlice, 1, -1);
	$parts = array();
	$len = strlen($inner);
	$start = 0;
	$depth = 0;
	for ($i = 0; $i < $len; $i++) {
		$ch = $inner[$i];
		if ($ch === '"' || $ch === "'") {
			$q = $ch;
			$i++;
			while ($i < $len) {
				if ($inner[$i] === '\\') {
					$i++;
				} elseif ($inner[$i] === $q) {
					break;
				}
				$i++;
			}
			continue;
		}
		if ($ch === '(' || $ch === '{' || $ch === '[') {
			$depth++;
		} elseif ($ch === ')' || $ch === '}' || $ch === ']') {
			$depth--;
		} elseif ($ch === ',' && $depth === 0) {
			$parts[] = trim(substr($inner, $start, $i - $start));
			$start = $i + 1;
		}
	}
	$tail = trim(substr($inner, $start));
	if ($tail !== '') {
		$parts[] = $tail;
	}
	$row = array();
	$col = 1;
	foreach ($parts as $p) {
		if ($p === '') {
			$col++;
			continue;
		}
		if (preg_match('/^-?\d+$/', $p)) {
			$row[$col] = (int)$p;
		} elseif (preg_match('/^-?\d+\.\d+$/', $p)) {
			$row[$col] = (float)$p;
		} else {
			$resolved = resolve_lua_int_token($p, $locals);
			$row[$col] = ($resolved !== null) ? (int)$resolved : null;
		}
		$col++;
	}
	return $row;
}

/**
 * local NAME = { 123, 456, ... } or { CONST1, CONST2, ... } flat int array tables (first assignment wins).
 * Skips nested tables (handled by extract_lua_tuple_tables) and key=value structs.
 */
function extract_lua_local_int_arrays($text, $locals = null) {
	$text = lua_mask_comments($text);
	if ($locals === null) {
		$locals = extract_lua_local_int_consts($text);
	}
	$map = array();
	if (!preg_match_all('/\blocal\s+([A-Za-z_][A-Za-z0-9_]*)\s*=\s*\{/s', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
		return $map;
	}
	foreach ($m as $hit) {
		$name = $hit[1][0];
		if (isset($map[$name])) {
			continue;
		}
		$bracePos = $hit[0][1] + strlen($hit[0][0]) - 1;
		$slice = lua_slice_balanced($text, $bracePos);
		if ($slice === null) {
			continue;
		}
		$inner = substr($slice, 1, -1);
		if (strpos($inner, '{') !== false) {
			continue;
		}
		if (preg_match('/[A-Za-z_][A-Za-z0-9_]*\s*=/', $inner)) {
			continue;
		}
		$parts = preg_split('/\s*,\s*/', trim($inner));
		if ($parts === false) {
			continue;
		}
		$ids = array();
		$valid = true;
		foreach ($parts as $part) {
			$part = trim($part);
			if ($part === '') {
				continue;
			}
			$v = resolve_lua_int_token($part, $locals);
			if ($v === null || $v < 100) {
				$valid = false;
				break;
			}
			$ids[] = (int)$v;
		}
		if ($valid && count($ids) > 0) {
			$map[$name] = $ids;
		}
	}
	return $map;
}

/**
 * Extract 2D and 3D local tuple-row tables:
 *   local ATTACKERS = { { 211105, 930, 1968, 64, 4 }, ... }
 *   local BOSS_TABLE = { [44] = { DARWOL_TYPE, 0, 280, -247, 0, "..." }, ... }
 *   local TRASH = { { { CRAZED1_TYPE, 0, 0, -2484, -1699 }, ... }, ... }
 * Returns map name => array('depth' => 2|3, 'rows' => list of 1-based col=>val arrays).
 */
function extract_lua_tuple_tables($text, $locals = null) {
	$text = lua_mask_comments($text);
	if ($locals === null) {
		$locals = extract_lua_local_int_consts($text);
	}
	$map = array();
	if (!preg_match_all('/\blocal\s+([A-Za-z_][A-Za-z0-9_]*)\s*=\s*\{/s', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
		return $map;
	}
	foreach ($m as $hit) {
		$name = $hit[1][0];
		if (isset($map[$name])) {
			continue;
		}
		$bracePos = $hit[0][1] + strlen($hit[0][0]) - 1;
		$slice = lua_slice_balanced($text, $bracePos);
		if ($slice === null) {
			continue;
		}
		$inner = substr($slice, 1, -1);
		if (strpos($inner, '{') === false) {
			continue;
		}
		$children = lua_extract_top_level_braces($inner);
		if (count($children) === 0) {
			continue;
		}
		$is3d = false;
		foreach ($children as $child) {
			if (strpos(substr($child, 1, -1), '{') !== false) {
				$is3d = true;
				break;
			}
		}
		$rows = array();
		if ($is3d) {
			foreach ($children as $groupSlice) {
				$subSlices = lua_extract_top_level_braces(substr($groupSlice, 1, -1));
				foreach ($subSlices as $sub) {
					if (strpos(substr($sub, 1, -1), '{') !== false) {
						continue;
					}
					$row = lua_parse_tuple_row($sub, $locals);
					if (count($row) > 0) {
						$rows[] = $row;
					}
				}
			}
		} else {
			foreach ($children as $rowSlice) {
				if (preg_match('/[A-Za-z_][A-Za-z0-9_]*\s*=/', substr($rowSlice, 1, -1))) {
					continue;
				}
				$row = lua_parse_tuple_row($rowSlice, $locals);
				if (count($row) > 0) {
					$rows[] = $row;
				}
			}
		}
		if (count($rows) > 0) {
			$map[$name] = array(
				'depth' => $is3d ? 3 : 2,
				'rows' => $rows,
			);
		}
	}
	return $map;
}

/**
 * Parse a single flat named-field coordinate record like `{ x = 587, y = 1091, z = -75, h = 128, grid = 33 }`.
 * Returns map of lowercase field => float/int, or null if it has neither x nor y.
 */
function lua_parse_named_coord_record($slice) {
	$inner = trim(substr($slice, 1, -1));
	if ($inner === '' || strpos($inner, '{') !== false) {
		return null;
	}
	$rec = array();
	if (preg_match_all('/\b([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(-?\d+(?:\.\d+)?)/', $inner, $fm, PREG_SET_ORDER)) {
		foreach ($fm as $hit) {
			$k = strtolower($hit[1]);
			$v = strpos($hit[2], '.') !== false ? (float)$hit[2] : (int)$hit[2];
			$rec[$k] = $v;
		}
	}
	if (!isset($rec['x']) || !isset($rec['y'])) {
		return null;
	}
	return $rec;
}

/**
 * Extract named-field coordinate tables:
 *   - single:  local SPHERE_SPAWN = { x = 587, y = 1091, z = -75, h = 128 }
 *   - indexed: local SPAWNS = { { x = 1142, y = 42, z = 80.9, grid = 33 }, ... }
 * Returns array('single' => name => rec, 'indexed' => name => 1-based list of rec).
 */
function extract_lua_named_coord_records($text) {
	$text = lua_mask_comments($text);
	$single = array();
	$indexed = array();
	if (!preg_match_all('/\blocal\s+([A-Za-z_][A-Za-z0-9_]*)\s*=\s*\{/s', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
		return array('single' => $single, 'indexed' => $indexed);
	}
	foreach ($m as $hit) {
		$name = $hit[1][0];
		$bracePos = $hit[0][1] + strlen($hit[0][0]) - 1;
		$slice = lua_slice_balanced($text, $bracePos);
		if ($slice === null) {
			continue;
		}
		$inner = substr($slice, 1, -1);
		if (strpos($inner, '{') === false) {
			$rec = lua_parse_named_coord_record($slice);
			if ($rec !== null && !isset($single[$name])) {
				$single[$name] = $rec;
			}
		} else {
			$children = lua_extract_top_level_braces($inner);
			$list = array();
			$idx = 1;
			foreach ($children as $child) {
				$rec = lua_parse_named_coord_record($child);
				if ($rec !== null) {
					$list[$idx] = $rec;
				}
				$idx++;
			}
			if (count($list) > 0 && !isset($indexed[$name])) {
				$indexed[$name] = $list;
			}
		}
	}
	return array('single' => $single, 'indexed' => $indexed);
}

/**
 * Extract keyed nested spawn tables where keys resolve to NPC type IDs (>= 1000)
 * and values are lists of numeric coordinate tuples, e.g. Fennin.lua:
 *   local SPAWNS = { [1] = { [REAVER_TYPE] = { { -1621, -588, -166.625, 329 }, ... } } }
 * Returns map tableName => list of array('npc_id' => int, 'row' => 1-based numeric tuple).
 */
function extract_lua_keyed_spawn_tables($text, $locals = null) {
	$text = lua_mask_comments($text);
	if ($locals === null) {
		$locals = extract_lua_local_int_consts($text);
	}
	$map = array();
	if (!preg_match_all('/\blocal\s+([A-Za-z_][A-Za-z0-9_]*)\s*=\s*\{/s', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
		return $map;
	}
	foreach ($m as $hit) {
		$name = $hit[1][0];
		if (isset($map[$name])) {
			continue;
		}
		$bracePos = $hit[0][1] + strlen($hit[0][0]) - 1;
		$slice = lua_slice_balanced($text, $bracePos);
		if ($slice === null) {
			continue;
		}
		$inner = substr($slice, 1, -1);
		if (strpos($inner, '[') === false || strpos($inner, '{') === false) {
			continue;
		}
		$entries = array();
		if (preg_match_all('/\[\s*([A-Za-z_][A-Za-z0-9_]*|\d+)\s*\]\s*=\s*\{/s', $inner, $km, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
			foreach ($km as $khit) {
				$npcId = resolve_lua_int_token($khit[1][0], $locals);
				if ($npcId === null || $npcId < 1000) {
					continue;
				}
				$kBrace = $khit[0][1] + strlen($khit[0][0]) - 1;
				$kSlice = lua_slice_balanced($inner, $kBrace);
				if ($kSlice === null) {
					continue;
				}
				$kInner = substr($kSlice, 1, -1);
				if (strpos($kInner, '{') === false) {
					continue;
				}
				$rowSlices = lua_extract_top_level_braces($kInner);
				foreach ($rowSlices as $rs) {
					if (strpos(substr($rs, 1, -1), '{') !== false) {
						continue;
					}
					$row = lua_parse_tuple_row($rs, $locals);
					if (count($row) >= 2 && (is_int($row[1]) || is_float($row[1])) && (is_int($row[2]) || is_float($row[2]))) {
						$entries[] = array('npc_id' => (int)$npcId, 'row' => $row);
					}
				}
			}
		}
		if (count($entries) > 0) {
			$map[$name] = $entries;
		}
	}
	return $map;
}

/**
 * Expand for k, var in ipairs/pairs(ARRAY) registrations into per-id bindings.
 * Supports both flat int arrays (var) and tuple-row tables (var[col]).
 */
function expand_binding_from_ipairs_loop($text, $binding, $arrays, $tupleTables = array()) {
	$token = $binding['npc_token'];
	$colIdx = isset($binding['_npc_col']) ? $binding['_npc_col'] : null;
	$offset = isset($binding['_match_offset']) ? (int)$binding['_match_offset'] : 0;
	$windowStart = max(0, $offset - 1200);
	$window = substr($text, $windowStart, $offset - $windowStart);
	$re = '/\bfor\s+([A-Za-z_][A-Za-z0-9_]*)\s*,\s*' . preg_quote($token, '/') . '\s+in\s+i?pairs\s*\(\s*([A-Za-z_][A-Za-z0-9_]*)\s*\)/i';
	if (!preg_match_all($re, $window, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
		return null;
	}
	$last = $m[count($m) - 1];
	$keyVar = $last[1][0];
	$arrName = $last[2][0];
	$loopTail = substr($window, $last[0][1] + strlen($last[0][0]));
	$ids = array();
	if ($colIdx !== null) {
		if (!isset($tupleTables[$arrName]) || count($tupleTables[$arrName]['rows']) === 0) {
			return null;
		}
		$seen = array();
		foreach ($tupleTables[$arrName]['rows'] as $row) {
			if (isset($row[$colIdx]) && is_int($row[$colIdx]) && $row[$colIdx] >= 1000 && !isset($seen[$row[$colIdx]])) {
				$seen[$row[$colIdx]] = true;
				$ids[] = (int)$row[$colIdx];
			}
		}
	} else {
		if (!isset($arrays[$arrName]) || count($arrays[$arrName]) === 0) {
			return null;
		}
		$ids = $arrays[$arrName];
	}
	if (count($ids) === 0) {
		return null;
	}
	// Respect simple loop-index split: if ( i < N ) then ... else ...
	if ($keyVar !== '_' && preg_match('/\bif\s*\(?\s*' . preg_quote($keyVar, '/') . '\s*(<=?)\s*(\d+)\s*\)?\s*then\b(.*)$/is', $loopTail, $gm)) {
		$cmp = $gm[1];
		$lim = (int)$gm[2];
		$afterThen = $gm[3];
		$cutoff = ($cmp === '<') ? ($lim - 1) : $lim; // 1-based Lua index count for then-branch
		if (!preg_match('/\bend\b/i', $afterThen)) {
			if (preg_match('/\belse\b/i', $afterThen)) {
				$ids = array_slice($ids, max(0, $cutoff));
			} else {
				$ids = array_slice($ids, 0, max(0, $cutoff));
			}
		}
	}
	if (count($ids) === 0) {
		return null;
	}
	$out = array();
	foreach ($ids as $id) {
		$b = $binding;
		$b['npc_id'] = (int)$id;
		unset($b['_match_offset'], $b['_npc_col']);
		$out[] = $b;
	}
	return $out;
}

/**
 * Parse spawn2/unique_spawn calls from lines into death-spawn edge records.
 * Resolves literal or local-const NPC ids; keeps coords only when numeric.
 * $sourceNpcId null = classic handler (importer attributes to stem NPC).
 */
/**
 * Resolve eq.ChooseRandom(a, b, …) args to literal/local-const/array[N] NPC ids.
 * Returns null when any arg is non-resolvable (caller treats as dynamic).
 */
function resolve_choose_random_npc_ids($argList, $locals, $flatArrays = array()) {
	$parts = preg_split('/\s*,\s*/', trim($argList));
	if ($parts === false || count($parts) === 0) {
		return null;
	}
	$ids = array();
	$seen = array();
	foreach ($parts as $part) {
		$part = trim($part);
		if ($part === '') {
			return null;
		}
		$v = resolve_lua_int_token($part, $locals);
		if ($v === null && preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*\[\s*(\d+)\s*\]$/', $part, $am)) {
			$arrName = $am[1];
			$idx = (int)$am[2] - 1;
			if (isset($flatArrays[$arrName][$idx])) {
				$v = (int)$flatArrays[$arrName][$idx];
			}
		}
		if ($v === null || $v <= 0) {
			return null;
		}
		if (!isset($seen[$v])) {
			$seen[$v] = true;
			$ids[] = $v;
		}
	}
	return count($ids) > 0 ? $ids : null;
}

function extract_spawn_calls_as_death_edges($lines, $rel, $locals, $lineOffset, $eventKind, $sourceNpcId, &$hints = null) {
	$out = array();
	$n = count($lines);
	for ($i = 0; $i < $n; $i++) {
		$line = $lines[$i];
		if (!preg_match('/\b(?:eq\.|quest::)(spawn2|unique_spawn)\s*\(/i', $line)) {
			continue;
		}
		$lineNo = $i + 1 + $lineOffset;
		if (preg_match('/\b(?:eq\.|quest::)(?:spawn2|unique_spawn)\s*\(\s*[^,\)]*math\.random/i', $line)) {
			if (is_array($hints)) {
				$hints[] = array(
					'kind' => 'dynamic_death_spawn',
					'line_no' => $lineNo,
					'script_file' => $rel,
				);
			}
			continue;
		}
		if (preg_match('/\b(?:eq\.|quest::)(spawn2|unique_spawn)\s*\(\s*(?:eq\.)?ChooseRandom\s*\(\s*([^)]*)\s*\)\s*,/i', $line, $crm)) {
			$callKind = strtolower($crm[1]);
			$candidateIds = resolve_choose_random_npc_ids($crm[2], $locals);
			if ($candidateIds === null) {
				if (is_array($hints)) {
					$hints[] = array(
						'kind' => 'dynamic_death_spawn',
						'line_no' => $lineNo,
						'script_file' => $rel,
						'detail' => 'ChooseRandom',
					);
				}
				continue;
			}
			foreach ($candidateIds as $spawnedId) {
				$out[] = array(
					'source_npc_id' => $sourceNpcId,
					'spawned_npc_id' => $spawnedId,
					'call_kind' => $callKind,
					'event_kind' => $eventKind,
					'x' => null,
					'y' => null,
					'z' => null,
					'heading' => null,
					'coords_dynamic' => true,
					'choose_random_candidate' => true,
					'script_file' => $rel,
					'line_no' => $lineNo,
				);
			}
			continue;
		}
		if (!preg_match('/\b(?:eq\.|quest::)(spawn2|unique_spawn)\s*\(\s*([A-Za-z_][A-Za-z0-9_]*|\d+)\s*,/i', $line, $m)) {
			if (is_array($hints)) {
				$hints[] = array(
					'kind' => 'unresolved_death_spawn',
					'line_no' => $lineNo,
					'script_file' => $rel,
				);
			}
			continue;
		}
		$callKind = strtolower($m[1]);
		$token = $m[2];
		if (ctype_digit($token)) {
			$spawnedId = (int)$token;
		} elseif (isset($locals[$token])) {
			$spawnedId = (int)$locals[$token];
		} else {
			if (is_array($hints)) {
				$hints[] = array(
					'kind' => 'unresolved_death_spawn',
					'line_no' => $lineNo,
					'script_file' => $rel,
					'detail' => $token,
				);
			}
			continue;
		}
		if ($spawnedId <= 0) {
			continue;
		}
		$x = null;
		$y = null;
		$z = null;
		$heading = null;
		$coordsDynamic = true;
		if (preg_match(
			'/\b(?:eq\.|quest::)(?:spawn2|unique_spawn)\s*\(\s*(?:[A-Za-z_][A-Za-z0-9_]*|\d+)\s*,\s*[^,]+\s*,\s*[^,]+\s*,\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)(?:\s*,\s*(-?\d+(?:\.\d+)?))?/i',
			$line,
			$cm
		)) {
			$x = (float)$cm[1];
			$y = (float)$cm[2];
			$z = (float)$cm[3];
			$heading = isset($cm[4]) && $cm[4] !== '' ? (float)$cm[4] : 0.0;
			$coordsDynamic = false;
		}
		$out[] = array(
			'source_npc_id' => $sourceNpcId,
			'spawned_npc_id' => $spawnedId,
			'call_kind' => $callKind,
			'event_kind' => $eventKind,
			'x' => $x,
			'y' => $y,
			'z' => $z,
			'heading' => $heading,
			'coords_dynamic' => $coordsDynamic,
			'script_file' => $rel,
			'line_no' => $lineNo,
		);
	}
	return $out;
}

/**
 * One-level helper call-graph: death body calls Helper(args) whose body has spawn2/unique_spawn.
 * Used when the death handler itself has no direct spawn calls (e.g. ActivateAvatar).
 */
function extract_helper_call_death_edges($bodyText, $fullText, $locals, $rel, $lineOffset, $eventKind, $sourceNpcId, &$hints = null) {
	$out = array();
	$skip = array(
		'function' => true, 'if' => true, 'for' => true, 'while' => true, 'repeat' => true,
		'pairs' => true, 'ipairs' => true, 'tonumber' => true, 'tostring' => true,
		'type' => true, 'print' => true, 'require' => true, 'select' => true,
		'assert' => true, 'error' => true, 'pcall' => true, 'xpcall' => true,
	);
	if (!preg_match_all('/(?<![.\w])([A-Za-z_][A-Za-z0-9_]*)\s*\(([^)]*)\)/', $bodyText, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
		return $out;
	}
	foreach ($matches as $m) {
		$fname = $m[1][0];
		if (isset($skip[strtolower($fname)])) {
			continue;
		}
		$fnRe = '/\bfunction\s+' . preg_quote($fname, '/') . '\s*\(/i';
		if (!preg_match($fnRe, $fullText, $fm, PREG_OFFSET_CAPTURE)) {
			continue;
		}
		$bodyInfo = extract_lua_function_body_at($fullText, $fm[0][1]);
		if ($bodyInfo === null) {
			continue;
		}
		$params = extract_lua_param_names($fullText, $bodyInfo[3], $bodyInfo[4]);
		$argParts = preg_split('/\s*,\s*/', trim($m[2][0]));
		if ($argParts === false) {
			$argParts = array();
		}
		$bound = $locals;
		for ($pi = 0; $pi < count($params); $pi++) {
			if ($params[$pi] === null || !isset($argParts[$pi])) {
				continue;
			}
			$v = resolve_lua_int_token($argParts[$pi], $locals);
			if ($v !== null) {
				$bound[$params[$pi]] = $v;
			}
		}
		$helperLines = explode("\n", $bodyInfo[0]);
		$helperOffset = lua_offset_to_line($fullText, $bodyInfo[1]) - 1;
		$callLine = $lineOffset + lua_offset_to_line($bodyText, $m[0][1]);
		foreach (extract_spawn_calls_as_death_edges($helperLines, $rel, $bound, $helperOffset, $eventKind, $sourceNpcId, $hints) as $edge) {
			$edge['via_helper'] = $fname;
			$edge['line_no'] = $callLine;
			$out[] = $edge;
		}
	}
	return $out;
}

/**
 * Collect death→spawn edges from a callback body (direct spawns, else one-level helpers).
 */
function death_edges_from_callback_body($bodyLines, $bodyText, $fullText, $locals, $rel, $lineOffset, $eventKind, $sourceNpcId, &$hints = null) {
	$direct = extract_spawn_calls_as_death_edges($bodyLines, $rel, $locals, $lineOffset, $eventKind, $sourceNpcId, $hints);
	if (count($direct) > 0) {
		return $direct;
	}
	return extract_helper_call_death_edges($bodyText, $fullText, $locals, $rel, $lineOffset, $eventKind, $sourceNpcId, $hints);
}

/**
 * Death→spawn edges from classic event_death(_complete) and named/inline
 * Event.death / Event.death_complete register_npc_event callbacks.
 */
function extract_death_spawn_edges($text, $rel, &$hints = null) {
	$text = lua_mask_comments($text);
	$locals = extract_lua_local_int_consts($text);
	$text = str_replace(array("\r\n", "\r"), "\n", $text);
	$lines = explode("\n", $text);
	$out = array();

	foreach (array('event_death_complete' => 'death_complete', 'event_death' => 'death') as $fn => $eventKind) {
		list($bodyLines, $start) = extract_named_event_body_lines($lines, $fn);
		if (count($bodyLines) === 0) {
			continue;
		}
		$bodyText = implode("\n", $bodyLines);
		foreach (death_edges_from_callback_body($bodyLines, $bodyText, $text, $locals, $rel, $start, $eventKind, null, $hints) as $edge) {
			$out[] = $edge;
		}
	}

	$bindings = extract_npc_event_bindings($text);
	$callbackCache = array();
	foreach ($bindings as $b) {
		$ev = $b['event'];
		if ($ev !== 'death' && $ev !== 'death_complete') {
			continue;
		}
		if ($b['npc_id'] === null) {
			if (is_array($hints)) {
				$hints[] = array(
					'kind' => 'unresolved_registration',
					'line_no' => $b['line_no'],
					'script_file' => $rel,
					'detail' => $b['npc_token'],
				);
			}
			continue;
		}
		$eventKind = ($ev === 'death_complete') ? 'death_complete' : 'death';
		$sourceNpcId = (int)$b['npc_id'];
		if (!empty($b['inline_body'])) {
			$bodyLines = explode("\n", $b['inline_body']);
			$lineOffset = lua_offset_to_line($text, (int)$b['inline_body_start']) - 1;
			foreach (death_edges_from_callback_body($bodyLines, $b['inline_body'], $text, $locals, $rel, $lineOffset, $eventKind, $sourceNpcId, $hints) as $edge) {
				$out[] = $edge;
			}
			continue;
		}
		if ($b['callback'] === null || $b['callback'] === '') {
			if (is_array($hints)) {
				$hints[] = array(
					'kind' => 'inline_death_handler',
					'line_no' => $b['line_no'],
					'script_file' => $rel,
				);
			}
			continue;
		}
		$cb = $b['callback'];
		if (!array_key_exists($cb, $callbackCache)) {
			$bodyInfo = extract_lua_function_body($text, $cb);
			if ($bodyInfo === null) {
				$callbackCache[$cb] = false;
			} else {
				$bodyLines = explode("\n", $bodyInfo[0]);
				$lineOffset = lua_offset_to_line($text, $bodyInfo[1]) - 1;
				$callbackCache[$cb] = array($bodyLines, $lineOffset, $bodyInfo[0]);
			}
		}
		if ($callbackCache[$cb] === false) {
			if (is_array($hints)) {
				$hints[] = array(
					'kind' => 'unresolved_callback',
					'line_no' => $b['line_no'],
					'script_file' => $rel,
					'detail' => $cb,
				);
			}
			continue;
		}
		list($bodyLines, $lineOffset, $bodyText) = $callbackCache[$cb];
		foreach (death_edges_from_callback_body($bodyLines, $bodyText, $text, $locals, $rel, $lineOffset, $eventKind, $sourceNpcId, $hints) as $edge) {
			$out[] = $edge;
		}
	}

	return $out;
}

/**
 * Literal eq.spawn2 / unique_spawn (and quest::) calls with numeric x,y,z.
 */
function extract_literal_quest_spawns($text, $rel) {
	$text = lua_mask_comments($text);
	$locals = extract_lua_local_int_consts($text);
	$text = str_replace(array("\r\n", "\r"), "\n", $text);
	$lines = explode("\n", $text);
	$out = array();
	$seen = array();
	// Capture 2nd arg (pathgrid) when literal/local-const; dynamic grids stay 0.
	$re = '/\b(?:eq\.|quest::)(spawn2|unique_spawn)\s*\(\s*([A-Za-z_][A-Za-z0-9_]*|\d+)\s*,\s*([A-Za-z_][A-Za-z0-9_]*|\d+)\s*,\s*[^,]+\s*,\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)(?:\s*,\s*(-?\d+(?:\.\d+)?))?/i';
	foreach ($lines as $i => $line) {
		if (!preg_match_all($re, $line, $matches, PREG_SET_ORDER)) {
			continue;
		}
		foreach ($matches as $m) {
			$callKind = strtolower($m[1]);
			$first = $m[2];
			if (ctype_digit($first)) {
				$npcId = (int)$first;
			} elseif (isset($locals[$first])) {
				$npcId = $locals[$first];
			} else {
				continue;
			}
			if ($npcId <= 0) {
				continue;
			}
			$pathgrid = 0;
			$gridTok = $m[3];
			if (ctype_digit($gridTok)) {
				$pathgrid = (int)$gridTok;
			} elseif (isset($locals[$gridTok])) {
				$pathgrid = (int)$locals[$gridTok];
			}
			if ($pathgrid < 0) {
				$pathgrid = 0;
			}
			$x = (float)$m[4];
			$y = (float)$m[5];
			$z = (float)$m[6];
			$heading = isset($m[7]) && $m[7] !== '' ? (float)$m[7] : 0.0;
			$key = $npcId . '|' . $x . '|' . $y . '|' . $z;
			if (isset($seen[$key])) {
				// Prefer a known pathgrid when upgrading a prior zero.
				if ($pathgrid > 0) {
					foreach ($out as &$prev) {
						if ((int)$prev['npc_id'] === $npcId
							&& (float)$prev['x'] == $x && (float)$prev['y'] == $y && (float)$prev['z'] == $z
							&& (int)$prev['pathgrid'] === 0) {
							$prev['pathgrid'] = $pathgrid;
							break;
						}
					}
					unset($prev);
				}
				continue;
			}
			$seen[$key] = true;
			$out[] = array(
				'npc_id' => $npcId,
				'x' => $x,
				'y' => $y,
				'z' => $z,
				'heading' => $heading,
				'pathgrid' => $pathgrid,
				'script_file' => $rel,
				'line_no' => $i + 1,
				'call_kind' => $callKind,
				'source_npc_id' => 0,
				'event_kind' => '',
			);
		}
	}
	return $out;
}

/**
 * Split a balanced (...) call's top-level comma-separated arguments.
 */
function lua_split_top_level_args($argText) {
	$parts = array();
	$len = strlen($argText);
	$start = 0;
	$depth = 0;
	for ($i = 0; $i < $len; $i++) {
		$ch = $argText[$i];
		if ($ch === '"' || $ch === "'") {
			$q = $ch;
			$i++;
			while ($i < $len) {
				if ($argText[$i] === '\\') {
					$i++;
				} elseif ($argText[$i] === $q) {
					break;
				}
				$i++;
			}
			continue;
		}
		if ($ch === '(' || $ch === '{' || $ch === '[') {
			$depth++;
		} elseif ($ch === ')' || $ch === '}' || $ch === ']') {
			$depth--;
		} elseif ($ch === ',' && $depth === 0) {
			$parts[] = trim(substr($argText, $start, $i - $start));
			$start = $i + 1;
		}
	}
	$tail = trim(substr($argText, $start));
	if ($tail !== '') {
		$parts[] = $tail;
	}
	return $parts;
}

/**
 * Resolve a spawn2 X or Y expression to a literal [min, max] range when it is
 * math.random(a, b) inline or via a preceding local variable assignment.
 * Rejects relative offsets like e.self:GetX() + math.random(-30, 30).
 */
function lua_resolve_random_coord_range($expr, $lines, $lineIdx) {
	$expr = trim((string)$expr);
	if ($expr === '') {
		return null;
	}
	if (preg_match('/^math\.random\s*\(\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*\)$/i', $expr, $m)) {
		$a = (float)$m[1];
		$b = (float)$m[2];
		return array(min($a, $b), max($a, $b));
	}
	if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $expr)) {
		return null;
	}
	$qVar = preg_quote($expr, '/');
	$minIdx = max(0, $lineIdx - 20);
	for ($j = $lineIdx - 1; $j >= $minIdx; $j--) {
		$ln = trim($lines[$j]);
		if (preg_match('/^\s*(?:local\s+)?function\b/i', $ln)) {
			break;
		}
		if (preg_match('/^\s*(?:else|elseif)\b/i', $ln)) {
			break;
		}
		// Dual assignment: [local] x, y = math.random(a, b), math.random(c, d)
		if (preg_match('/^(?:local\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*,\s*([A-Za-z_][A-Za-z0-9_]*)\s*=\s*math\.random\s*\(\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*\)\s*,\s*math\.random\s*\(\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*\)\s*;?$/i', $ln, $dm)) {
			if ($dm[1] === $expr) {
				$a = (float)$dm[3];
				$b = (float)$dm[4];
				return array(min($a, $b), max($a, $b));
			}
			if ($dm[2] === $expr) {
				$a = (float)$dm[5];
				$b = (float)$dm[6];
				return array(min($a, $b), max($a, $b));
			}
		}
		// Single assignment: [local] x = math.random(a, b)
		if (preg_match('/^(?:local\s+)?' . $qVar . '\s*=\s*math\.random\s*\(\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*\)\s*;?$/i', $ln, $sm)) {
			$a = (float)$sm[1];
			$b = (float)$sm[2];
			return array(min($a, $b), max($a, $b));
		}
		// Any other assignment to $expr invalidates earlier random assignments
		if (preg_match('/^(?:local\s+)?' . $qVar . '\s*=/', $ln)) {
			return null;
		}
	}
	return null;
}

/**
 * Bounded random-area eq.spawn2 / unique_spawn calls with literal math.random(min,max) X and Y.
 * Covers inline math.random and preceding local x/y = math.random(...) assignments.
 * Excludes relative offsets around dynamic entities (e.g. GetX() + math.random(...)).
 */
function extract_bounded_quest_spawns($text, $rel) {
	$text = lua_mask_comments($text);
	$locals = extract_lua_local_int_consts($text);
	$flatArrays = extract_lua_local_int_arrays($text, $locals);
	$text = str_replace(array("\r\n", "\r"), "\n", $text);
	$lines = explode("\n", $text);
	$out = array();
	$seen = array();
	$n = count($lines);
	for ($i = 0; $i < $n; $i++) {
		$line = $lines[$i];
		if (!preg_match_all('/\b(?:eq\.|quest::)(spawn2|unique_spawn)\s*\(/i', $line, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
			continue;
		}
		foreach ($matches as $m) {
			$callKind = strtolower($m[1][0]);
			$openPos = $m[0][1] + strlen($m[0][0]) - 1;
			$depth = 0;
			$closePos = -1;
			$lineLen = strlen($line);
			for ($p = $openPos; $p < $lineLen; $p++) {
				$ch = $line[$p];
				if ($ch === '(') {
					$depth++;
				} elseif ($ch === ')') {
					$depth--;
					if ($depth === 0) {
						$closePos = $p;
						break;
					}
				}
			}
			if ($closePos <= $openPos) {
				continue;
			}
			$args = lua_split_top_level_args(substr($line, $openPos + 1, $closePos - $openPos - 1));
			if (count($args) < 5) {
				continue;
			}
			$xRange = lua_resolve_random_coord_range($args[3], $lines, $i);
			$yRange = lua_resolve_random_coord_range($args[4], $lines, $i);
			if ($xRange === null || $yRange === null) {
				continue;
			}
			if ($xRange[0] == $xRange[1] && $yRange[0] == $yRange[1]) {
				continue;
			}
			$npcArg = trim($args[0]);
			$npcIds = array();
			if (preg_match('/^(?:eq\.)?ChooseRandom\s*\((.*)\)$/i', $npcArg, $crm)) {
				$ids = resolve_choose_random_npc_ids($crm[1], $locals, $flatArrays);
				if ($ids !== null) {
					$npcIds = $ids;
				}
			} elseif (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*\[\s*math\.random\s*\([^)]*\)\s*\]$/i', $npcArg, $mrm)) {
				if (isset($flatArrays[$mrm[1]])) {
					$npcIds = $flatArrays[$mrm[1]];
				}
			} elseif (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*\[\s*(\d+)\s*\]$/', $npcArg, $am)) {
				$idx = (int)$am[2] - 1;
				if (isset($flatArrays[$am[1]][$idx])) {
					$npcIds = array((int)$flatArrays[$am[1]][$idx]);
				}
			} else {
				$v = resolve_lua_int_token($npcArg, $locals);
				if ($v !== null && $v > 0) {
					$npcIds = array((int)$v);
				}
			}
			if (count($npcIds) === 0) {
				continue;
			}
			$pathgrid = 0;
			$gridTok = trim($args[1]);
			if (ctype_digit($gridTok)) {
				$pathgrid = (int)$gridTok;
			} elseif (isset($locals[$gridTok])) {
				$pathgrid = (int)$locals[$gridTok];
			}
			if ($pathgrid < 0) {
				$pathgrid = 0;
			}
			$z = null;
			if (isset($args[5]) && preg_match('/^-?\d+(?:\.\d+)?$/', trim($args[5]))) {
				$z = (float)trim($args[5]);
			}
			foreach ($npcIds as $npcId) {
				$npcId = (int)$npcId;
				if ($npcId <= 0) {
					continue;
				}
				$key = $npcId . '|' . $xRange[0] . '|' . $xRange[1] . '|' . $yRange[0] . '|' . $yRange[1];
				if (isset($seen[$key])) {
					continue;
				}
				$seen[$key] = true;
				$out[] = array(
					'npc_id' => $npcId,
					'x' => null,
					'y' => null,
					'z' => $z,
					'heading' => null,
					'min_x' => $xRange[0],
					'max_x' => $xRange[1],
					'min_y' => $yRange[0],
					'max_y' => $yRange[1],
					'pathgrid' => $pathgrid,
					'script_file' => $rel,
					'line_no' => $i + 1,
					'call_kind' => $callKind,
					'source_npc_id' => 0,
					'event_kind' => '',
				);
			}
		}
	}
	return $out;
}

/** Literal x,y,z[,h[,pause]] argument group for move calls. */
function lua_literal_xyz_move_args_regex() {
	return '(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)(?:\s*,\s*(-?\d+(?:\.\d+)?))?(?:\s*,\s*(true|false))?';
}

/** Regex for a single literal eq.move_to / e.self:MoveTo / e.self:CastToNPC():MoveTo. */
function lua_move_to_call_regex() {
	$args = lua_literal_xyz_move_args_regex();
	return '/(?:\beq\.move_to|\be\.self(?::CastToNPC\(\))?:MoveTo)\s*\(\s*' . $args . '/i';
}

/** Regex for Ident:MoveTo / Ident:CastToNPC():MoveTo with literal coords. */
function lua_handle_move_to_call_regex() {
	$args = lua_literal_xyz_move_args_regex();
	return '/\b([A-Za-z_][A-Za-z0-9_]*)(?::CastToNPC\(\))?:MoveTo\s*\(\s*' . $args . '/i';
}

/**
 * Map spawn handles to npc type ids: Ident = eq.spawn2(npcId, …) / unique_spawn.
 * @return array map of handle => npc_id
 */
function lua_spawn_handle_npc_map($text) {
	$text = lua_mask_comments($text);
	$locals = extract_lua_local_int_consts($text);
	$map = array();
	$re = '/\b([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(?:eq\.|quest::)(?:spawn2|unique_spawn)\s*\(\s*([A-Za-z_][A-Za-z0-9_]*|\d+)\s*,/i';
	if (!preg_match_all($re, $text, $matches, PREG_SET_ORDER)) {
		return $map;
	}
	foreach ($matches as $m) {
		$handle = $m[1];
		$tok = $m[2];
		if (ctype_digit($tok)) {
			$npcId = (int)$tok;
		} elseif (isset($locals[$tok])) {
			$npcId = (int)$locals[$tok];
		} else {
			continue;
		}
		if ($npcId > 0) {
			$map[$handle] = $npcId;
		}
	}
	return $map;
}

/**
 * File-wide handle:MoveTo / handle:CastToNPC():MoveTo → quest_move_to rows.
 */
function extract_handle_move_tos($text, $rel) {
	$handles = lua_spawn_handle_npc_map($text);
	if (count($handles) === 0) {
		return array();
	}
	$text = lua_mask_comments($text);
	$text = str_replace(array("\r\n", "\r"), "\n", $text);
	$lines = explode("\n", $text);
	$out = array();
	$re = lua_handle_move_to_call_regex();
	foreach ($lines as $i => $line) {
		if (!preg_match_all($re, $line, $matches, PREG_SET_ORDER)) {
			continue;
		}
		foreach ($matches as $m) {
			$ident = $m[1];
			if (strcasecmp($ident, 'self') === 0) {
				continue; // e.self:MoveTo handled via callback walk
			}
			if (!isset($handles[$ident])) {
				continue;
			}
			$out[] = array(
				'npc_id' => (int)$handles[$ident],
				'x' => (float)$m[2],
				'y' => (float)$m[3],
				'z' => (float)$m[4],
				'heading' => (isset($m[5]) && $m[5] !== '') ? (float)$m[5] : 0.0,
				'pause' => (isset($m[6]) && strtolower($m[6]) === 'true') ? 1 : 0,
				'timer_name' => '',
				'choose_group' => 0,
				'script_file' => $rel,
				'line_no' => $i + 1,
			);
		}
	}
	return $out;
}

/**
 * Infer timer name from a nearby `e.timer == "name"` (look back up to 20 lines).
 */
function lua_infer_timer_name_near($lines, $idx) {
	$start = max(0, $idx - 20);
	for ($i = $idx; $i >= $start; $i--) {
		if (preg_match('/\be\.timer\s*==\s*"([^"]+)"/i', $lines[$i], $m)) {
			return $m[1];
		}
	}
	return '';
}

/**
 * Parse move_to calls from body lines into records for $npcId.
 * ChooseRandom(eq.move_to(...), ...) expands to one row per arm with shared choose_group.
 */
function move_tos_from_callback_body($bodyLines, $rel, $lineOffset, $npcId) {
	$out = array();
	$chooseGroup = 0;
	$n = count($bodyLines);
	$re = lua_move_to_call_regex();
	for ($i = 0; $i < $n; $i++) {
		$line = $bodyLines[$i];
		$lineNo = $i + 1 + $lineOffset;
		$timerName = lua_infer_timer_name_near($bodyLines, $i);

		if (preg_match('/\beq\.ChooseRandom\s*\(/i', $line) && preg_match('/\beq\.move_to\s*\(/i', $line)) {
			$chooseGroup++;
			if (!preg_match_all($re, $line, $matches, PREG_SET_ORDER)) {
				continue;
			}
			foreach ($matches as $m) {
				$out[] = array(
					'npc_id' => (int)$npcId,
					'x' => (float)$m[1],
					'y' => (float)$m[2],
					'z' => (float)$m[3],
					'heading' => (isset($m[4]) && $m[4] !== '') ? (float)$m[4] : 0.0,
					'pause' => (isset($m[5]) && strtolower($m[5]) === 'true') ? 1 : 0,
					'timer_name' => $timerName,
					'choose_group' => $chooseGroup,
					'script_file' => $rel,
					'line_no' => $lineNo,
				);
			}
			continue;
		}

		if (!preg_match_all($re, $line, $matches, PREG_SET_ORDER)) {
			continue;
		}
		foreach ($matches as $m) {
			$out[] = array(
				'npc_id' => (int)$npcId,
				'x' => (float)$m[1],
				'y' => (float)$m[2],
				'z' => (float)$m[3],
				'heading' => (isset($m[4]) && $m[4] !== '') ? (float)$m[4] : 0.0,
				'pause' => (isset($m[5]) && strtolower($m[5]) === 'true') ? 1 : 0,
				'timer_name' => $timerName,
				'choose_group' => 0,
				'script_file' => $rel,
				'line_no' => $lineNo,
			);
		}
	}
	return $out;
}

/**
 * Parse literal eq.set_timer("name", ms) from body lines.
 */
function timers_from_callback_body($bodyLines, $rel, $lineOffset, $npcId) {
	$out = array();
	$n = count($bodyLines);
	for ($i = 0; $i < $n; $i++) {
		if (!preg_match_all('/\beq\.set_timer\s*\(\s*"([^"]+)"\s*,\s*(\d+)\s*\)/i', $bodyLines[$i], $matches, PREG_SET_ORDER)) {
			continue;
		}
		foreach ($matches as $m) {
			$out[] = array(
				'npc_id' => (int)$npcId,
				'timer_name' => $m[1],
				'duration_ms' => (int)$m[2],
				'script_file' => $rel,
				'line_no' => $i + 1 + $lineOffset,
			);
		}
	}
	return $out;
}

/**
 * Walk classic event_* and register_npc_event bodies for move_to + set_timer.
 * Events: timer, spawn, combat, waypoint_arrive/depart (Ring-style pathing/depop).
 * Also file-wide handle:CastToNPC():MoveTo via spawn2 assignments.
 * Classic bodies use $stemNpcId when non-null; otherwise only named bindings.
 *
 * @return array{move_tos: array, timers: array}
 */
function extract_move_to_and_timers($text, $rel, $stemNpcId = null) {
	$raw = $text;
	$text = lua_mask_comments($text);
	$text = str_replace(array("\r\n", "\r"), "\n", $text);
	$lines = explode("\n", $text);
	$moveTos = array();
	$timers = array();
	$seenMove = array();
	$seenTimer = array();

	$addMoves = function ($rows) use (&$moveTos, &$seenMove) {
		foreach ($rows as $row) {
			$key = $row['npc_id'] . '|' . $row['x'] . '|' . $row['y'] . '|' . $row['z'] . '|' . $row['choose_group'] . '|' . $row['line_no'];
			if (isset($seenMove[$key])) {
				continue;
			}
			$seenMove[$key] = true;
			$moveTos[] = $row;
		}
	};
	$addTimers = function ($rows) use (&$timers, &$seenTimer) {
		foreach ($rows as $row) {
			$key = $row['npc_id'] . '|' . $row['timer_name'] . '|' . $row['duration_ms'] . '|' . $row['line_no'];
			if (isset($seenTimer[$key])) {
				continue;
			}
			$seenTimer[$key] = true;
			$timers[] = $row;
		}
	};

	if ($stemNpcId !== null && (int)$stemNpcId > 0) {
		foreach (array('event_timer', 'event_spawn', 'event_combat', 'event_waypoint_arrive', 'event_waypoint_depart') as $fn) {
			list($bodyLines, $start) = extract_named_event_body_lines($lines, $fn);
			if (count($bodyLines) === 0) {
				continue;
			}
			$addMoves(move_tos_from_callback_body($bodyLines, $rel, $start, (int)$stemNpcId));
			$addTimers(timers_from_callback_body($bodyLines, $rel, $start, (int)$stemNpcId));
		}
	}

	$bindings = extract_npc_event_bindings($text);
	$callbackCache = array();
	$wanted = array(
		'timer' => true,
		'spawn' => true,
		'combat' => true,
		'waypoint_arrive' => true,
		'waypoint_depart' => true,
	);
	foreach ($bindings as $b) {
		if (!isset($wanted[$b['event']]) || $b['npc_id'] === null) {
			continue;
		}
		$npcId = (int)$b['npc_id'];
		if (!empty($b['inline_body'])) {
			$bodyLines = explode("\n", $b['inline_body']);
			$lineOffset = lua_offset_to_line($text, (int)$b['inline_body_start']) - 1;
			$addMoves(move_tos_from_callback_body($bodyLines, $rel, $lineOffset, $npcId));
			$addTimers(timers_from_callback_body($bodyLines, $rel, $lineOffset, $npcId));
			continue;
		}
		if ($b['callback'] === null || $b['callback'] === '') {
			continue;
		}
		$cb = $b['callback'];
		if (!array_key_exists($cb, $callbackCache)) {
			$bodyInfo = extract_lua_function_body($text, $cb);
			if ($bodyInfo === null) {
				$callbackCache[$cb] = false;
			} else {
				$bodyLines = explode("\n", $bodyInfo[0]);
				$lineOffset = lua_offset_to_line($text, $bodyInfo[1]) - 1;
				$callbackCache[$cb] = array($bodyLines, $lineOffset);
			}
		}
		if ($callbackCache[$cb] === false) {
			continue;
		}
		list($bodyLines, $lineOffset) = $callbackCache[$cb];
		$addMoves(move_tos_from_callback_body($bodyLines, $rel, $lineOffset, $npcId));
		$addTimers(timers_from_callback_body($bodyLines, $rel, $lineOffset, $npcId));
	}

	// Helpers like FirstMove(RArcher00:CastToNPC():MoveTo) — file-wide handle scan.
	$addMoves(extract_handle_move_tos($raw, $rel));

	return array('move_tos' => $moveTos, 'timers' => $timers);
}

/**
 * Spawn2/unique_spawn calls inside a line range (trade/say branch).
 * Literal x,y,z kept; dynamic coords (GetX etc.) stored as null (still linked by npc_id).
 */
function extract_literal_spawns_from_lines($lines, $rel, $lineOffset, $locals = array()) {
	$out = array();
	$reLit = '/\b(?:eq\.|quest::)(spawn2|unique_spawn)\s*\(\s*([A-Za-z_][A-Za-z0-9_]*|\d+)\s*,\s*([A-Za-z_][A-Za-z0-9_]*|\d+)\s*,\s*[^,]+\s*,\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)(?:\s*,\s*(-?\d+(?:\.\d+)?))?/i';
	$reNpc = '/\b(?:eq\.|quest::)(spawn2|unique_spawn)\s*\(\s*([A-Za-z_][A-Za-z0-9_]*|\d+)\s*,/i';
	$n = count($lines);
	for ($i = 0; $i < $n; $i++) {
		$line = $lines[$i];
		if (!preg_match('/\b(?:eq\.|quest::)(spawn2|unique_spawn)\s*\(/i', $line)) {
			continue;
		}
		// Prefer full literal-coord matches on the line.
		$matchedSpans = array();
		if (preg_match_all($reLit, $line, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
			foreach ($matches as $m) {
				$first = $m[2][0];
				if (ctype_digit($first)) {
					$npcId = (int)$first;
				} elseif (isset($locals[$first])) {
					$npcId = (int)$locals[$first];
				} else {
					continue;
				}
				if ($npcId <= 0) {
					continue;
				}
				$pathgrid = 0;
				$gridTok = $m[3][0];
				if (ctype_digit($gridTok)) {
					$pathgrid = (int)$gridTok;
				} elseif (isset($locals[$gridTok])) {
					$pathgrid = (int)$locals[$gridTok];
				}
				if ($pathgrid < 0) {
					$pathgrid = 0;
				}
				$matchedSpans[] = array($m[0][1], $m[0][1] + strlen($m[0][0]));
				$out[] = array(
					'npc_id' => $npcId,
					'x' => (float)$m[4][0],
					'y' => (float)$m[5][0],
					'z' => (float)$m[6][0],
					'heading' => (isset($m[7][0]) && $m[7][0] !== '') ? (float)$m[7][0] : 0.0,
					'pathgrid' => $pathgrid,
					'coords_dynamic' => false,
					'script_file' => $rel,
					'line_no' => $i + 1 + $lineOffset,
					'call_kind' => strtolower($m[1][0]),
					'source_npc_id' => 0,
					'event_kind' => '',
				);
			}
		}
		// Dynamic-coord calls: resolve npc id only (null x/y/z).
		if (preg_match_all($reNpc, $line, $dynMatches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
			foreach ($dynMatches as $m) {
				$start = $m[0][1];
				$end = $start + strlen($m[0][0]);
				$covered = false;
				foreach ($matchedSpans as $span) {
					if ($start >= $span[0] && $start < $span[1]) {
						$covered = true;
						break;
					}
				}
				if ($covered) {
					continue;
				}
				$first = $m[2][0];
				if (ctype_digit($first)) {
					$npcId = (int)$first;
				} elseif (isset($locals[$first])) {
					$npcId = (int)$locals[$first];
				} else {
					continue;
				}
				if ($npcId <= 0) {
					continue;
				}
				$out[] = array(
					'npc_id' => $npcId,
					'x' => null,
					'y' => null,
					'z' => null,
					'heading' => null,
					'pathgrid' => 0,
					'coords_dynamic' => true,
					'script_file' => $rel,
					'line_no' => $i + 1 + $lineOffset,
					'call_kind' => strtolower($m[1][0]),
					'source_npc_id' => 0,
					'event_kind' => '',
				);
			}
		}
	}
	return $out;
}

/**
 * Parse eq.register_npc_event bindings (named callbacks and inline function(...)).
 * Returns list of {event, npc_id|null, npc_token, callback|null, inline_body|null, inline_body_start|null, line_no}.
 * Loop vars over local int arrays (for _, id in ipairs(T)) expand to one binding per id.
 */
function extract_npc_event_bindings($text) {
	$text = lua_mask_comments($text);
	$locals = extract_lua_local_int_consts($text);
	$arrays = extract_lua_local_int_arrays($text, $locals);
	$tupleTables = extract_lua_tuple_tables($text, $locals);
	$text = str_replace(array("\r\n", "\r"), "\n", $text);
	$out = array();
	$re = '/\beq\.register_npc_event\s*\(\s*(?:"([^"]+)"|\'([^\']+)\'|([^,\s]+))\s*,\s*Event\.([A-Za-z_][A-Za-z0-9_]*)\s*,\s*([A-Za-z_][A-Za-z0-9_]*|\d+)(?:\s*\[\s*(\d+)\s*\])?\s*/i';
	if (!preg_match_all($re, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
		return $out;
	}
	$len = strlen($text);
	foreach ($matches as $m) {
		$encounter = '';
		if ($m[1][0] !== '') {
			$encounter = $m[1][0];
		} elseif ($m[2][0] !== '') {
			$encounter = $m[2][0];
		} elseif ($m[3][0] !== '') {
			$encounter = $m[3][0];
		}
		$event = strtolower($m[4][0]);
		$token = $m[5][0];
		$colIdx = (isset($m[6][0]) && $m[6][0] !== '') ? (int)$m[6][0] : null;
		$matchStart = $m[0][1];
		$i = $matchStart + strlen($m[0][0]);
		$npcId = null;
		if ($colIdx === null) {
			if (ctype_digit($token)) {
				$npcId = (int)$token;
			} elseif (isset($locals[$token])) {
				$npcId = $locals[$token];
			}
		} elseif (isset($arrays[$token][$colIdx - 1])) {
			$npcId = (int)$arrays[$token][$colIdx - 1];
		}
		$callback = null;
		$inlineBody = null;
		$inlineBodyStart = null;
		while ($i < $len && ctype_space($text[$i])) {
			$i++;
		}
		if ($i < $len && $text[$i] === ',') {
			$i++;
			while ($i < $len && ctype_space($text[$i])) {
				$i++;
			}
			if (preg_match('/\Gfunction\b/i', $text, $fm, 0, $i)) {
				$bodyInfo = extract_lua_function_body_at($text, $i);
				if ($bodyInfo !== null) {
					$inlineBody = $bodyInfo[0];
					$inlineBodyStart = $bodyInfo[1];
				}
			} elseif (preg_match('/\G([A-Za-z_][A-Za-z0-9_]*)/', $text, $nm, 0, $i)) {
				$callback = $nm[1];
			}
		}
		$binding = array(
			'encounter' => $encounter,
			'event' => $event,
			'npc_id' => $npcId,
			'npc_token' => $token,
			'callback' => $callback,
			'inline_body' => $inlineBody,
			'inline_body_start' => $inlineBodyStart,
			'line_no' => lua_offset_to_line($text, $matchStart),
			'_match_offset' => $matchStart,
			'_npc_col' => $colIdx,
		);
		if ($npcId === null && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $token)) {
			$expanded = expand_binding_from_ipairs_loop($text, $binding, $arrays, $tupleTables);
			if ($expanded !== null) {
				foreach ($expanded as $eb) {
					$out[] = $eb;
				}
				continue;
			}
		}
		unset($binding['_match_offset'], $binding['_npc_col']);
		$out[] = $binding;
	}
	return $out;
}

/**
 * NPC ids whose events this script handles via eq.register_npc_event.
 */
function extract_registered_npc_ids($text) {
	$ids = array();
	foreach (extract_npc_event_bindings($text) as $b) {
		if ($b['npc_id'] !== null) {
			$ids[(int)$b['npc_id']] = true;
		}
	}
	return array_keys($ids);
}

/**
 * Parse a QuestReward table body (inside braces, without braces).
 * Sets $hintKind to nonliteral_reward | partial_nonliteral_reward | dynamic_reward when needed.
 * Returns reward array, or null if nothing usable / fully dynamic items.
 */
function parse_quest_reward_table_body($body, &$hintKind = null) {
	$hintKind = null;
	$out = empty_quest_reward();
	$dynamicItem = false;
	$partialCoin = false;

	if (preg_match('/\bitemid\s*=\s*(\d+)\b/i', $body, $im)) {
		$out['reward_item_ids'][] = (int)$im[1];
	} elseif (preg_match('/\bitemid\s*=\s*/i', $body)) {
		$dynamicItem = true;
	}

	if (preg_match('/\bitems\s*=\s*\{/i', $body, $im, PREG_OFFSET_CAPTURE)) {
		$bracePos = $im[0][1] + strlen($im[0][0]) - 1;
		$slice = lua_slice_balanced($body, $bracePos);
		if ($slice !== null) {
			$inner = substr($slice, 1, -1);
			if (preg_match('/[A-Za-z_]|ChooseRandom|math\.random/i', $inner) && !preg_match('/^\s*[\d,\s]*\s*$/', $inner)) {
				$dynamicItem = true;
			} elseif (preg_match_all('/\d+/', $inner, $nums)) {
				foreach ($nums[0] as $n) {
					$out['reward_item_ids'][] = (int)$n;
				}
			}
		}
	}

	if (preg_match('/\bexp\s*=\s*(\d+)/i', $body, $em)) {
		$out['reward_exp'] = (int)$em[1];
	}

	foreach (array('copper', 'silver', 'gold', 'platinum') as $coin) {
		if (preg_match('/\b' . $coin . '\s*=\s*(\d+)\b/i', $body, $cm)) {
			$out[$coin] = (int)$cm[1];
		} elseif (preg_match('/\b' . $coin . '\s*=\s*/i', $body)) {
			$partialCoin = true;
		}
	}

	if (preg_match('/\bfactionid\s*=\s*(\d+)/i', $body, $fm) && preg_match('/\bfactionmod\s*=\s*(-?\d+)/i', $body, $dm)) {
		$out['faction_hits'][] = array('faction_id' => (int)$fm[1], 'delta' => (int)$dm[1]);
	}
	if (preg_match('/\bfaction\s*=\s*true\b/i', $body)) {
		$out['reward_faction_flag'] = 1;
	}

	if ($dynamicItem || preg_match('/eq\.ChooseRandom|math\.random/i', $body) && count($out['reward_item_ids']) === 0 && preg_match('/\bitemid\s*=|\bitems\s*=/i', $body)) {
		$hintKind = preg_match('/eq\.ChooseRandom/i', $body) ? 'dynamic_reward' : 'nonliteral_reward';
		return null;
	}
	if ($partialCoin || (preg_match('/math\.random|eq\.ChooseRandom/i', $body) && count($out['reward_item_ids']) > 0)) {
		// Keep literal items; coins already 0 if non-literal.
		$hintKind = 'partial_nonliteral_reward';
	}

	$hasSomething = count($out['reward_item_ids']) > 0
		|| $out['reward_exp'] > 0
		|| $out['copper'] + $out['silver'] + $out['gold'] + $out['platinum'] > 0
		|| $out['reward_faction_flag']
		|| count($out['faction_hits']) > 0;
	if (!$hasSomething && $hintKind === null) {
		return $out; // empty but valid table (exp-only missed etc.)
	}
	return $out;
}

/**
 * Parse a QuestReward call from arbitrary text (may be multi-line).
 * Returns reward array or null. Sets $hintKind when unsupported/partial.
 */
function parse_quest_reward_text($callText, &$hintKind = null) {
	$hintKind = null;
	if (!preg_match('/e\.other:QuestReward/i', $callText)) {
		return null;
	}
	if (!preg_match('/e\.other:QuestReward\s*\(/i', $callText, $m, PREG_OFFSET_CAPTURE)) {
		return null;
	}
	$openParen = $m[0][1] + strlen($m[0][0]) - 1;
	$callSlice = lua_slice_balanced($callText, $openParen);
	if ($callSlice === null) {
		return null;
	}
	$args = substr($callSlice, 1, -1); // inside parens

	// Table-form: e.self, { ... }
	if (preg_match('/e\.self\s*,\s*\{/i', $args, $tm, PREG_OFFSET_CAPTURE)) {
		$braceRel = $tm[0][1] + strlen($tm[0][0]) - 1;
		$tableSlice = lua_slice_balanced($args, $braceRel);
		if ($tableSlice === null) {
			return null;
		}
		$body = substr($tableSlice, 1, -1);
		return parse_quest_reward_table_body($body, $hintKind);
	}

	// Positional: e.self, digits...
	if (preg_match('/e\.self\s*,\s*(.+)\s*$/is', $args, $pm)) {
		$rest = trim($pm[1]);
		if (preg_match('/math\.random|eq\.ChooseRandom|[A-Za-z_]/i', $rest)) {
			// Try to see if all positional slots are still pure digits except random ones
			$hintKind = preg_match('/eq\.ChooseRandom/i', $rest) ? 'dynamic_reward' : 'nonliteral_reward';
			return null;
		}
		$parts = preg_split('/\s*,\s*/', $rest);
		$nums = array();
		foreach ($parts as $p) {
			$p = trim($p);
			if ($p === '' || !preg_match('/^\d+$/', $p)) {
				continue;
			}
			$nums[] = (int)$p;
		}
		if (count($nums) < 5) {
			return null;
		}
		$out = empty_quest_reward();
		$out['copper'] = $nums[0];
		$out['silver'] = $nums[1];
		$out['gold'] = $nums[2];
		$out['platinum'] = $nums[3];
		if ($nums[4] > 0) {
			$out['reward_item_ids'][] = $nums[4];
		}
		if (isset($nums[5])) {
			$out['reward_exp'] = $nums[5];
		}
		if (isset($nums[6]) && $nums[6]) {
			$out['reward_faction_flag'] = 1;
		}
		return $out;
	}
	return null;
}

/**
 * Single-line wrapper (compat). Prefer parse_quest_reward_text for multi-line.
 */
function parse_quest_reward($line) {
	$hint = null;
	return parse_quest_reward_text($line, $hint);
}

/**
 * Find first QuestReward in line range [branchStart, lim]; may span lines.
 */
function find_quest_reward_in_branch($lines, $branchStart, $lim, $rel, &$hints) {
	$n = count($lines);
	for ($j = $branchStart; $j <= $lim && $j < $n; $j++) {
		if (!preg_match('/e\.other:QuestReward/i', $lines[$j])) {
			continue;
		}
		// Build text from $j forward enough to close the call.
		$chunk = '';
		$max = min($n - 1, $j + 40);
		for ($k = $j; $k <= $max; $k++) {
			$chunk .= ($k > $j ? "\n" : '') . $lines[$k];
			$hintKind = null;
			$qr = parse_quest_reward_text($chunk, $hintKind);
			if ($hintKind !== null) {
				$hints[] = array(
					'kind' => $hintKind,
					'line_no' => $j + 1,
					'script_file' => $rel,
				);
			}
			if ($qr !== null) {
				return $qr;
			}
			// If paren balanced already and still null, stop extending.
			if (preg_match('/e\.other:QuestReward\s*\(/i', $chunk, $mm, PREG_OFFSET_CAPTURE)) {
				$op = $mm[0][1] + strlen($mm[0][0]) - 1;
				if (lua_find_matching_delim($chunk, $op) >= 0) {
					return null;
				}
			}
		}
	}
	return null;
}

/**
 * Last line index still belonging to this turn-in's if/elseif branch.
 */
function turn_in_branch_end($lines, $start) {
	$n = count($lines);
	$indent = strlen($lines[$start]) - strlen(ltrim($lines[$start]));
	$end = $n - 1;
	for ($j = $start + 1; $j < $n; $j++) {
		$line = $lines[$j];
		if (preg_match('/item_lib\.(?:check_turn_in|count_handed_item)\s*\(/i', $line)) {
			$end = $j - 1;
			break;
		}
		$trimmed = ltrim($line);
		if ($trimmed === '') {
			continue;
		}
		$jIndent = strlen($line) - strlen($trimmed);
		if ($jIndent > $indent) {
			continue;
		}
		if (preg_match('/^(elseif|else|end)\b/i', $trimmed)) {
			$end = $j - 1;
			break;
		}
	}
	return $end;
}

/**
 * For count_handed_item assignments, rewards usually sit in a following
 * `if (var > 0) then` block — use that if as the branch start when present.
 */
function count_handed_reward_branch_start($lines, $callLine) {
	$n = count($lines);
	for ($j = $callLine + 1; $j < $n && $j <= $callLine + 8; $j++) {
		$trimmed = ltrim($lines[$j]);
		if ($trimmed === '') {
			continue;
		}
		if (preg_match('/^if\b.*>\s*0/i', $trimmed)) {
			return $j;
		}
		// Next hand-in or another statement: keep call line as start.
		break;
	}
	return $callLine;
}

/**
 * Format a literal MovePC as a stable annotation string.
 * Uses (y, x, z) ordering to match existing spawn annotations.
 */
function format_movepc_note($zoneId, $x, $y, $z) {
	return 'teleports to zone ' . (int)$zoneId . ' at (' . round($y) . ', ' . round($x) . ', ' . round($z) . ')';
}

/**
 * Parse literal MovePC(...) on a line. Returns note string, or null.
 * Sets $hintKind to nonliteral_movepc when MovePC is present but not literal.
 */
function parse_literal_movepc_line($line, $locals = array(), &$hintKind = null) {
	$hintKind = null;
	if (!preg_match('/\bMovePC\s*\(/i', $line)) {
		return null;
	}
	// e.other:MovePC / e.self:MovePC / client:MovePC / ent:CastToClient():MovePC
	$re = '/(?:CastToClient\s*\(\s*\)\s*:)?\s*MovePC\s*\(\s*([A-Za-z_][A-Za-z0-9_]*|\d+)\s*,\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)/i';
	if (!preg_match($re, $line, $m)) {
		$hintKind = 'nonliteral_movepc';
		return null;
	}
	$zoneTok = $m[1];
	if (ctype_digit($zoneTok)) {
		$zoneId = (int)$zoneTok;
	} elseif (isset($locals[$zoneTok])) {
		$zoneId = (int)$locals[$zoneTok];
	} else {
		$hintKind = 'nonliteral_movepc';
		return null;
	}
	if ($zoneId <= 0) {
		$hintKind = 'nonliteral_movepc';
		return null;
	}
	return format_movepc_note($zoneId, (float)$m[2], (float)$m[3], (float)$m[4]);
}

/**
 * Append MovePC annotation onto response text / kind (spawn-style).
 */
function append_movepc_annotation(&$respText, &$respKind, &$respLine, $note, $lineNo) {
	if ($note === null || $note === '') {
		return;
	}
	if ($respText === '') {
		$respKind = 'movepc';
		$respText = $note;
		$respLine = $lineNo;
	} elseif (strpos($respText, $note) === false && strpos($respText, 'teleports to zone') === false) {
		$respText .= '; ' . $note;
	} elseif (strpos($respText, $note) === false) {
		$respText .= '; ' . $note;
	}
}

/**
 * Collect QuestReward + Faction hits in [branchStart, lim] into a trade row.
 */
function append_extracted_trade(&$result, $lines, $rel, $lineNo, $branchStart, $giveIds, $giveCurrency) {
	$reward = empty_quest_reward();
	$lim = turn_in_branch_end($lines, $branchStart);
	$found = find_quest_reward_in_branch($lines, $branchStart, $lim, $rel, $result['unsupported_hints']);
	if ($found !== null) {
		$reward = $found;
	}
	$localHits = array();
	$effectNotes = array();
	$locals = array();
	if (isset($result['_locals']) && is_array($result['_locals'])) {
		$locals = $result['_locals'];
	}
	$branchLines = array();
	for ($j = $branchStart; $j <= $lim; $j++) {
		$branchLines[] = $lines[$j];
		if (preg_match_all('/e\.other:Faction\s*\(\s*e\.self\s*,\s*(\d+)\s*,\s*(-?\d+)/i', $lines[$j], $fm, PREG_SET_ORDER)) {
			foreach ($fm as $hit) {
				$localHits[] = array(
					'faction_id' => (int)$hit[1],
					'delta' => (int)$hit[2],
					'line_no' => $j + 1,
					'script_file' => $rel,
				);
			}
		}
		$hintKind = null;
		$mv = parse_literal_movepc_line($lines[$j], $locals, $hintKind);
		if ($hintKind !== null) {
			$result['unsupported_hints'][] = array(
				'kind' => $hintKind,
				'line_no' => $j + 1,
				'script_file' => $rel,
			);
		}
		if ($mv !== null && !in_array($mv, $effectNotes, true)) {
			$effectNotes[] = $mv;
		}
	}
	foreach ($reward['faction_hits'] as $fh) {
		$localHits[] = array(
			'faction_id' => $fh['faction_id'],
			'delta' => $fh['delta'],
			'line_no' => $lineNo,
			'script_file' => $rel,
		);
	}
	$spawns = extract_literal_spawns_from_lines($branchLines, $rel, $branchStart, $locals);
	if (count($spawns) > 0) {
		$spawnIds = array();
		foreach ($spawns as $sp) {
			$nid = (int)$sp['npc_id'];
			if ($nid > 0) {
				$spawnIds[$nid] = true;
			}
		}
		$idList = array_keys($spawnIds);
		sort($idList, SORT_NUMERIC);
		if (count($idList) === 1) {
			$effectNotes[] = 'spawns npc ' . $idList[0];
		} elseif (count($idList) > 1) {
			$effectNotes[] = 'spawns npcs ' . implode(', ', $idList);
		}
	}
	$result['trades'][] = array(
		'line_no' => $lineNo,
		'script_file' => $rel,
		'give_ids' => $giveIds,
		'give_currency' => $giveCurrency,
		'reward' => $reward,
		'faction_hits' => $localHits,
		'effect_notes' => implode('; ', $effectNotes),
		'spawns' => $spawns,
	);
}

/**
 * Scan lines for turn-ins; append trades onto $bucket (uses $bucket['trades'] and hints).
 * $lineOffset is added to reported line numbers (0 when lines are the full file).
 */
function extract_trades_from_lines(&$bucket, $lines, $rel, $lineOffset = 0) {
	$emptyCurrency = array('copper' => 0, 'silver' => 0, 'gold' => 0, 'platinum' => 0);
	$n = count($lines);
	for ($i = 0; $i < $n; $i++) {
		$line = $lines[$i];
		$absLine = $i + 1 + $lineOffset;
		if (preg_match('/item_lib\.(?:check_turn_in|count_handed_item)\s*\(\s*e\.self\s*,\s*e\.trade\s*,\s*\{\s*$/i', $line)) {
			$bucket['unsupported_hints'][] = array(
				'kind' => 'multiline_turn_in',
				'line_no' => $absLine,
				'script_file' => $rel,
			);
			continue;
		}
		if (preg_match('/item_lib\.check_turn_in\s*\(\s*e\.self\s*,\s*e\.trade\s*,\s*\{([^}]+)\}/i', $line, $m)) {
			$giveIds = array();
			if (preg_match_all('/item\s*\d+\s*=\s*(\d+)/i', $m[1], $im)) {
				foreach ($im[1] as $id) {
					$giveIds[] = (int)$id;
				}
			}
			$giveCurrency = parse_turn_in_give_currency($m[1]);
			$hasCurrency = ($giveCurrency['copper'] + $giveCurrency['silver'] + $giveCurrency['gold'] + $giveCurrency['platinum']) > 0;
			if (count($giveIds) === 0 && !$hasCurrency) {
				continue;
			}
			// Temporary result for append_extracted_trade line numbers
			$tmp = array('trades' => array(), 'unsupported_hints' => array());
			if (isset($bucket['_locals']) && is_array($bucket['_locals'])) {
				$tmp['_locals'] = $bucket['_locals'];
			}
			append_extracted_trade($tmp, $lines, $rel, $i + 1, $i, $giveIds, $giveCurrency);
			foreach ($tmp['unsupported_hints'] as $h) {
				$h['line_no'] = $h['line_no'] + $lineOffset;
				$bucket['unsupported_hints'][] = $h;
			}
			foreach ($tmp['trades'] as $t) {
				$t['line_no'] = $t['line_no'] + $lineOffset;
				foreach ($t['faction_hits'] as &$fh) {
					$fh['line_no'] = $fh['line_no'] + $lineOffset;
				}
				unset($fh);
				if (!empty($t['spawns'])) {
					foreach ($t['spawns'] as &$sp) {
						$sp['line_no'] = $sp['line_no'] + $lineOffset;
					}
					unset($sp);
				}
				$bucket['trades'][] = $t;
			}
			continue;
		}
		if (!preg_match('/item_lib\.count_handed_item\s*\(\s*e\.self\s*,\s*e\.trade\s*,\s*\{([^}]*)\}\s*(?:,\s*(\d+))?/i', $line, $cm)) {
			continue;
		}
		$ids = array();
		if (preg_match_all('/\d+/', $cm[1], $im)) {
			foreach ($im[0] as $id) {
				$ids[] = (int)$id;
			}
		}
		if (count($ids) === 0) {
			continue;
		}
		$minCount = (isset($cm[2]) && $cm[2] !== '') ? (int)$cm[2] : 1;
		if ($minCount < 1) {
			$minCount = 1;
		}
		$unique = array_values(array_unique($ids));
		$giveIds = array();
		if (count($unique) === 1 && $minCount > 1) {
			for ($k = 0; $k < $minCount; $k++) {
				$giveIds[] = $unique[0];
			}
		} else {
			$giveIds = $unique;
		}
		$branchStart = count_handed_reward_branch_start($lines, $i);
		$tmp = array('trades' => array(), 'unsupported_hints' => array());
		if (isset($bucket['_locals']) && is_array($bucket['_locals'])) {
			$tmp['_locals'] = $bucket['_locals'];
		}
		append_extracted_trade($tmp, $lines, $rel, $i + 1, $branchStart, $giveIds, $emptyCurrency);
		foreach ($tmp['unsupported_hints'] as $h) {
			$h['line_no'] = $h['line_no'] + $lineOffset;
			$bucket['unsupported_hints'][] = $h;
		}
		foreach ($tmp['trades'] as $t) {
			$t['line_no'] = $t['line_no'] + $lineOffset;
			foreach ($t['faction_hits'] as &$fh) {
				$fh['line_no'] = $fh['line_no'] + $lineOffset;
			}
			unset($fh);
			if (!empty($t['spawns'])) {
				foreach ($t['spawns'] as &$sp) {
					$sp['line_no'] = $sp['line_no'] + $lineOffset;
				}
				unset($sp);
			}
			$bucket['trades'][] = $t;
		}
	}
}

/**
 * Extract say branches from lines (all lines are in-scope, e.g. a function body).
 */
function extract_say_branches_from_lines($lines, $rel, $sayLocals, $lineOffset = 0, &$hints = null) {
	$branches = array();
	$n = count($lines);
	for ($i = 0; $i < $n; $i++) {
		$line = $lines[$i];
		if (!preg_match('/^(\s*)(?:if|elseif)\b.*?:findi\s*\(\s*"([^"]{1,64})"\s*\)/i', $line, $bm)) {
			continue;
		}
		$branchLen = strlen($bm[1]);
		$keyword = $bm[2];
		$respKind = '';
		$respText = '';
		$respLine = 0;
		$lim = min($i + 60, $n - 1);
		for ($j = $i + 1; $j <= $lim; $j++) {
			$jl = $lines[$j];
			if (trim($jl) === '') {
				continue;
			}
			$lj = strlen($jl) - strlen(ltrim($jl));
			$trim = ltrim($jl);
			if ($lj <= $branchLen && preg_match('/^(elseif|else)\b/i', $trim)) {
				break;
			}
			if ($respText === '') {
				if (preg_match('/e\.self:Say\s*\(\s*"([^"]{1,400})"/i', $jl, $sm)) {
					$respKind = 'say';
					$respText = $sm[1];
					$respLine = $j + 1 + $lineOffset;
				} elseif (preg_match('/e\.self:Emote\s*\(\s*"([^"]{1,400})"/i', $jl, $em)) {
					$respKind = 'emote';
					$respText = $em[1];
					$respLine = $j + 1 + $lineOffset;
				} elseif (preg_match('/e\.self:Say\s*\(\s*string\.format\s*\(\s*"([^"]{1,400})"/i', $jl, $sm)) {
					$respKind = 'say_fmt';
					$respText = $sm[1];
					$respLine = $j + 1 + $lineOffset;
				}
			}
			if (preg_match('/\b(?:eq\.|quest::)(unique_spawn|spawn2)\s*\(\s*([A-Za-z_][A-Za-z0-9_]*|\d+)\s*,\s*[^,]+,\s*[^,]+,\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)/i', $jl, $spm)) {
				$spawnId = ctype_digit($spm[2]) ? (int)$spm[2] : 0;
				if ($spawnId <= 0 && isset($sayLocals[$spm[2]])) {
					$spawnId = $sayLocals[$spm[2]];
				}
				if ($spawnId > 0) {
					$sx = (float)$spm[3];
					$sy = (float)$spm[4];
					$sz = (float)$spm[5];
					$spawnBit = "spawns NPC $spawnId at (" . round($sy) . ', ' . round($sx) . ', ' . round($sz) . ')';
					if ($respText === '') {
						$respKind = strtolower($spm[1]);
						$respText = $spawnBit;
						$respLine = $j + 1 + $lineOffset;
					} elseif (strpos($respText, "spawns NPC $spawnId") === false) {
						$respText .= '; ' . $spawnBit;
					}
				}
			} elseif (preg_match('/\b(?:eq\.|quest::)(unique_spawn|spawn2)\s*\(\s*(\d+)/i', $jl, $spm)) {
				$spawnId = (int)$spm[2];
				$spawnBit = "spawns NPC $spawnId";
				if ($respText === '') {
					$respKind = strtolower($spm[1]);
					$respText = $spawnBit;
					$respLine = $j + 1 + $lineOffset;
				} elseif (strpos($respText, $spawnBit) === false) {
					$respText .= '; ' . $spawnBit;
				}
			}
			if (preg_match('/\b(?:eq\.|quest::)depop(?:_with_timer)?\s*\(/i', $jl)) {
				if ($respText === '') {
					$respKind = 'depop';
					$respText = 'despawns';
					$respLine = $j + 1 + $lineOffset;
				} elseif (stripos($respText, 'despawn') === false) {
					$respText .= '; despawns';
				}
			}
			$mvHint = null;
			$mv = parse_literal_movepc_line($jl, $sayLocals, $mvHint);
			if ($mvHint !== null && is_array($hints)) {
				$hints[] = array(
					'kind' => $mvHint,
					'line_no' => $j + 1 + $lineOffset,
					'script_file' => $rel,
				);
			}
			append_movepc_annotation($respText, $respKind, $respLine, $mv, $j + 1 + $lineOffset);
		}
		if ($respText !== '') {
			$branches[] = array(
				'keyword' => $keyword,
				'response_kind' => $respKind,
				'response_text' => $respText,
				'line_no' => $respLine ? $respLine : ($i + 1 + $lineOffset),
				'script_file' => $rel,
			);
		}
	}
	return $branches;
}

/**
 * Extract event_enter bodies that MovePC (proximity banish, etc.).
 */
function extract_event_enter_movepc_branches($lines, $rel, $locals, $lineOffset = 0, &$hints = null) {
	$branches = array();
	$n = count($lines);
	$respKind = '';
	$respText = '';
	$respLine = 0;
	$msg = '';
	for ($i = 0; $i < $n; $i++) {
		$jl = $lines[$i];
		if ($msg === '' && preg_match('/(?:e\.other|e\.self):Message\s*\(\s*\d+\s*,\s*"([^"]{1,400})"\s*\)/i', $jl, $mm)) {
			$msg = $mm[1];
		}
		if ($msg === '' && preg_match('/(?:e\.other|e\.self):Say\s*\(\s*"([^"]{1,400})"\s*\)/i', $jl, $sm)) {
			$msg = $sm[1];
		}
		$mvHint = null;
		$mv = parse_literal_movepc_line($jl, $locals, $mvHint);
		if ($mvHint !== null && is_array($hints)) {
			$hints[] = array(
				'kind' => $mvHint,
				'line_no' => $i + 1 + $lineOffset,
				'script_file' => $rel,
			);
		}
		if ($mv !== null) {
			$respKind = 'movepc';
			$respText = ($msg !== '' ? $msg . '; ' : '') . $mv;
			$respLine = $i + 1 + $lineOffset;
			break;
		}
	}
	if ($respText !== '') {
		$branches[] = array(
			'keyword' => 'enter',
			'response_kind' => $respKind,
			'response_text' => $respText,
			'line_no' => $respLine,
			'script_file' => $rel,
		);
	}
	return $branches;
}

function extract_named_event_body_lines($lines, $eventName) {
	$out = array();
	$in = false;
	$start = 0;
	foreach ($lines as $idx => $line) {
		if (preg_match('/^\s*function\s+' . preg_quote($eventName, '/') . '\b/i', $line)) {
			$in = true;
			$start = $idx + 1;
			continue;
		}
		if ($in && preg_match('/^\s*function\s+/i', $line)) {
			break;
		}
		if ($in) {
			$out[] = $line;
		}
	}
	return array($out, $start);
}

/**
 * Extract classic event_say body lines from full file lines.
 */
function extract_event_say_lines($lines) {
	$out = array();
	$inSay = false;
	foreach ($lines as $line) {
		if (preg_match('/^\s*function\s+event_say\b/i', $line)) {
			$inSay = true;
			continue;
		}
		if ($inSay && preg_match('/^\s*function\s+/i', $line)) {
			$inSay = false;
		}
		if ($inSay) {
			$out[] = $line;
		}
	}
	return $out;
}

/**
 * Extract classic event_trade body lines; empty if no event_trade function.
 */
function extract_event_trade_lines($lines) {
	$out = array();
	$inTrade = false;
	$found = false;
	foreach ($lines as $line) {
		if (preg_match('/^\s*function\s+event_trade\b/i', $line)) {
			$inTrade = true;
			$found = true;
			continue;
		}
		if ($inTrade && preg_match('/^\s*function\s+/i', $line)) {
			$inTrade = false;
		}
		if ($inTrade) {
			$out[] = $line;
		}
	}
	return $found ? $out : null;
}

function ensure_npc_content_bag(&$npcContent, $npcId) {
	if (!isset($npcContent[$npcId])) {
		$npcContent[$npcId] = array(
			'trades' => array(),
			'say_branches' => array(),
		);
	}
}

function parse_lua_file($path, $rel) {
	$raw = @file_get_contents($path);
	if ($raw === false) {
		return null;
	}
	return parse_lua_text($raw, $rel);
}

/** Optional raw encounter overlays (Sirran, potimeb phases, fungusgrove Callers). */
function apply_manual_quest_overlays(&$parsed, $rel) {
	static $loaded = false;
	if (!$loaded) {
		foreach (array('manual_sirran.php', 'manual_potimeb.php', 'manual_callers.php', 'manual_waves.php') as $file) {
			$manual = dirname(__FILE__) . '/' . $file;
			if (is_file($manual)) {
				require_once $manual;
			}
		}
		$loaded = true;
	}
	if (function_exists('apply_sirran_airplane_manual_overlay')) {
		apply_sirran_airplane_manual_overlay($parsed, $rel);
	}
	if (function_exists('apply_potimeb_phases_manual_overlay')) {
		apply_potimeb_phases_manual_overlay($parsed, $rel);
	}
	if (function_exists('apply_fungusgrove_callers_manual_overlay')) {
		apply_fungusgrove_callers_manual_overlay($parsed, $rel);
	}
	if (function_exists('apply_manual_wave_overlays')) {
		apply_manual_wave_overlays($parsed, $rel);
	}
}

/** Parse Lua source text (for fixtures / tests). */
function parse_lua_text($raw, $rel) {
	$raw = str_replace(array("\r\n", "\r"), "\n", $raw);
	$raw = lua_mask_comments($raw);
	$lines = explode("\n", $raw);
	$bindings = extract_npc_event_bindings($raw);
	$registered = array();
	foreach ($bindings as $b) {
		if ($b['npc_id'] !== null) {
			$registered[(int)$b['npc_id']] = true;
		}
	}

	$result = array(
		'trades' => array(),
		'faction_hits' => array(),
		'faction_reqs' => array(),
		'say_branches' => array(),
		'death_spawns' => array(),
		'move_tos' => array(),
		'npc_timers' => array(),
		'registered_npc_ids' => array_keys($registered),
		'event_bindings' => $bindings,
		'npc_content' => array(),
		'has_named_say_trade' => false,
		'unsupported_hints' => array(),
		'encounter' => null,
		'encounter_members' => array(),
		'script_edges' => array(),
		'encounter_waves' => array(),
	);

	$sayLocals = extract_lua_local_int_consts($raw);
	$result['_locals'] = $sayLocals;

	// Named / inline Event.say / Event.trade callbacks → per-NPC content
	$callbackCache = array(); // name => parsed {trades, says, hints} or false
	$namedSayTrade = false;
	foreach ($bindings as $b) {
		$ev = $b['event'];
		if ($ev !== 'say' && $ev !== 'trade') {
			continue;
		}
		if ($b['npc_id'] === null) {
			$result['unsupported_hints'][] = array(
				'kind' => 'unresolved_registration',
				'line_no' => $b['line_no'],
				'script_file' => $rel,
				'detail' => $b['npc_token'],
			);
			continue;
		}
		$bag = null;
		if (!empty($b['inline_body'])) {
			$namedSayTrade = true;
			$bodyLines = explode("\n", $b['inline_body']);
			$lineOffset = lua_offset_to_line($raw, (int)$b['inline_body_start']) - 1;
			$bag = array(
				'trades' => array(),
				'say_branches' => array(),
				'unsupported_hints' => array(),
				'_locals' => $sayLocals,
			);
			extract_trades_from_lines($bag, $bodyLines, $rel, $lineOffset);
			$bag['say_branches'] = extract_say_branches_from_lines($bodyLines, $rel, $sayLocals, $lineOffset, $bag['unsupported_hints']);
		} elseif ($b['callback'] === null || $b['callback'] === '') {
			// 3-arg registration: no named callback; classic path may still apply.
			continue;
		} else {
			$namedSayTrade = true;
			$cb = $b['callback'];
			if (!array_key_exists($cb, $callbackCache)) {
				$bodyInfo = extract_lua_function_body($raw, $cb);
				if ($bodyInfo === null) {
					$callbackCache[$cb] = false;
				} else {
					$bodyLines = explode("\n", $bodyInfo[0]);
					$lineOffset = lua_offset_to_line($raw, $bodyInfo[1]) - 1;
					$tmp = array(
						'trades' => array(),
						'say_branches' => array(),
						'unsupported_hints' => array(),
						'_locals' => $sayLocals,
					);
					extract_trades_from_lines($tmp, $bodyLines, $rel, $lineOffset);
					$tmp['say_branches'] = extract_say_branches_from_lines($bodyLines, $rel, $sayLocals, $lineOffset, $tmp['unsupported_hints']);
					$callbackCache[$cb] = $tmp;
				}
			}
			if ($callbackCache[$cb] === false) {
				$result['unsupported_hints'][] = array(
					'kind' => 'unresolved_callback',
					'line_no' => $b['line_no'],
					'script_file' => $rel,
					'detail' => $cb,
				);
				continue;
			}
			$bag = $callbackCache[$cb];
		}
		foreach ($bag['unsupported_hints'] as $h) {
			$result['unsupported_hints'][] = $h;
		}
		$npcId = (int)$b['npc_id'];
		ensure_npc_content_bag($result['npc_content'], $npcId);
		if ($ev === 'trade') {
			foreach ($bag['trades'] as $t) {
				$result['npc_content'][$npcId]['trades'][] = $t;
			}
		}
		if ($ev === 'say') {
			foreach ($bag['say_branches'] as $s) {
				$result['npc_content'][$npcId]['say_branches'][] = $s;
			}
		}
	}
	$result['has_named_say_trade'] = $namedSayTrade;

	// Classic path: event_say + event_trade (or file-wide trades when no named trade handlers)
	$inSay = false;
	$n = count($lines);
	$classicSayLines = array();
	$classicSayStart = 0;
	for ($i = 0; $i < $n; $i++) {
		if (preg_match('/^\s*function\s+event_say\b/i', $lines[$i])) {
			$inSay = true;
			$classicSayStart = $i + 1;
			continue;
		}
		if ($inSay && preg_match('/^\s*function\s+/i', $lines[$i])) {
			$inSay = false;
		}
		if ($inSay) {
			$classicSayLines[] = $lines[$i];
		}
	}
	if (count($classicSayLines) > 0) {
		$result['say_branches'] = extract_say_branches_from_lines($classicSayLines, $rel, $sayLocals, $classicSayStart, $result['unsupported_hints']);
	}

	list($enterLines, $enterStart) = extract_named_event_body_lines($lines, 'event_enter');
	if (count($enterLines) > 0) {
		$enterBranches = extract_event_enter_movepc_branches($enterLines, $rel, $sayLocals, $enterStart, $result['unsupported_hints']);
		foreach ($enterBranches as $eb) {
			$result['say_branches'][] = $eb;
		}
	}

	$tradeLines = extract_event_trade_lines($lines);
	$hasNamedTrade = false;
	foreach ($bindings as $b) {
		if ($b['event'] === 'trade' && ($b['callback'] || !empty($b['inline_body']))) {
			$hasNamedTrade = true;
			break;
		}
	}
	if ($hasNamedTrade) {
		// Classic file-wide trades skipped to avoid broadcasting into encounter NPCs.
		// Still extract classic event_trade if present (rare in encounter files).
		if ($tradeLines !== null) {
			$tradeStart = 0;
			for ($i = 0; $i < $n; $i++) {
				if (preg_match('/^\s*function\s+event_trade\b/i', $lines[$i])) {
					$tradeStart = $i + 1;
					break;
				}
			}
			$bag = array('trades' => array(), 'unsupported_hints' => &$result['unsupported_hints'], '_locals' => $sayLocals);
			extract_trades_from_lines($bag, $tradeLines, $rel, $tradeStart);
			$result['trades'] = $bag['trades'];
		}
	} elseif ($tradeLines !== null) {
		$tradeStart = 0;
		for ($i = 0; $i < $n; $i++) {
			if (preg_match('/^\s*function\s+event_trade\b/i', $lines[$i])) {
				$tradeStart = $i + 1;
				break;
			}
		}
		$bag = array('trades' => array(), 'unsupported_hints' => &$result['unsupported_hints'], '_locals' => $sayLocals);
		extract_trades_from_lines($bag, $tradeLines, $rel, $tradeStart);
		$result['trades'] = $bag['trades'];
	} else {
		// No event_trade function: file-wide turn-in scan (legacy behavior for unusual scripts)
		$bag = array('trades' => array(), 'unsupported_hints' => &$result['unsupported_hints'], '_locals' => $sayLocals);
		extract_trades_from_lines($bag, $lines, $rel, 0);
		$result['trades'] = $bag['trades'];
	}

	// Faction hits / reqs (file-wide, classic attribution)
	for ($i = 0; $i < $n; $i++) {
		if (preg_match_all('/e\.other:Faction\s*\(\s*e\.self\s*,\s*(\d+)\s*,\s*(-?\d+)/i', $lines[$i], $fm, PREG_SET_ORDER)) {
			foreach ($fm as $hit) {
				$result['faction_hits'][] = array(
					'faction_id' => (int)$hit[1],
					'delta' => (int)$hit[2],
					'line_no' => $i + 1,
					'script_file' => $rel,
				);
			}
		}
	}

	$seenReq = array();
	for ($i = 0; $i < $n; $i++) {
		if (preg_match_all('/GetFactionValue\s*\(\s*e\.self\s*\)\s*(>=|>)\s*(-?\d+)/i', $lines[$i], $m, PREG_SET_ORDER)) {
			foreach ($m as $hit) {
				$min = (int)$hit[2];
				if ($hit[1] === '>') {
					$min = $min + 1;
				}
				$key = 'v:' . $min;
				if (isset($seenReq[$key])) {
					continue;
				}
				$seenReq[$key] = true;
				$result['faction_reqs'][] = array(
					'faction_id' => 0,
					'min_raw' => $min,
					'standing_label' => standing_label_for_raw($min),
					'line_no' => $i + 1,
					'script_file' => $rel,
				);
			}
		}
	}

	$result['death_spawns'] = extract_death_spawn_edges($raw, $rel, $result['unsupported_hints']);

	$stemNpcId = null;
	$base = basename(str_replace('\\', '/', $rel), '.lua');
	if (ctype_digit($base)) {
		$stemNpcId = (int)$base;
	}
	$moveBag = extract_move_to_and_timers($raw, $rel, $stemNpcId);
	$result['move_tos'] = $moveBag['move_tos'];
	$result['npc_timers'] = $moveBag['timers'];

	$encGraph = extract_encounter_graph($raw, $rel, $result['unsupported_hints']);
	if ($encGraph !== null) {
		$result['encounter'] = array(
			'encounter_key' => $encGraph['encounter_key'],
			'display_name' => $encGraph['display_name'],
			'script_file' => $encGraph['script_file'],
		);
		$result['encounter_members'] = $encGraph['members'];
		$result['script_edges'] = $encGraph['script_edges'];
		$result['encounter_waves'] = extract_encounter_waves($raw, $rel);
	}

	apply_manual_quest_overlays($result, $rel);
	unset($result['_locals']);

	return $result;
}

/** NPC ids belong to a zone by id range or spawn point. */
function npc_in_zone($npcId, $zoneShort, $zoneIds, $spawnZones) {
	$zoneShort = strtolower($zoneShort);
	if (isset($zoneIds[$zoneShort]) && intdiv($npcId, 1000) === $zoneIds[$zoneShort]) {
		return true;
	}
	return isset($spawnZones[$npcId][$zoneShort]);
}

/**
 * Resolve which npc_types rows a script file belongs to.
 * Numeric stems and register_npc_event ids must also pass npc_in_zone.
 */
function resolve_script_npcs($stem, $zoneShort, $registeredIds, $npcMaps, $zoneIds, $spawnZones) {
	$ids = array();
	if (ctype_digit($stem)) {
		$id = (int)$stem;
		if (npc_in_zone($id, $zoneShort, $zoneIds, $spawnZones)) {
			$ids[] = $id;
		}
	} else {
		$candidates = isset($npcMaps['exact'][$stem]) ? $npcMaps['exact'][$stem] : array();
		$inZone = array();
		foreach ($candidates as $id) {
			if (npc_in_zone($id, $zoneShort, $zoneIds, $spawnZones)) {
				$inZone[] = $id;
			}
		}
		if (count($inZone) === 0) {
			$key = normalize_npc_key($stem);
			$candidates = ($key !== '' && isset($npcMaps['norm'][$key])) ? $npcMaps['norm'][$key] : array();
			foreach ($candidates as $id) {
				if (npc_in_zone($id, $zoneShort, $zoneIds, $spawnZones)) {
					$inZone[] = $id;
				}
			}
		}
		$ids = $inZone;
	}
	foreach ($registeredIds as $id) {
		$id = (int)$id;
		if (npc_in_zone($id, $zoneShort, $zoneIds, $spawnZones)) {
			$ids[] = $id;
		}
	}

	$targets = array();
	foreach ($ids as $id) {
		if (isset($npcMaps['by_id'][$id])) {
			$targets[$id] = $npcMaps['by_id'][$id];
		}
	}
	return $targets;
}

/**
 * Resolve stem targets only (no register_npc_event ids).
 */
function resolve_stem_npcs($stem, $zoneShort, $npcMaps, $zoneIds, $spawnZones) {
	return resolve_script_npcs($stem, $zoneShort, array(), $npcMaps, $zoneIds, $spawnZones);
}

function list_zone_dirs($questRoot, $zoneFilter) {
	$exclude = array('global' => true, 'templates' => true, 'lua_modules' => true, 'plugins' => true, '.' => true, '..' => true);
	$dirs = array();
	$dh = opendir($questRoot);
	if (!$dh) {
		return $dirs;
	}
	while (($entry = readdir($dh)) !== false) {
		if (isset($exclude[$entry])) {
			continue;
		}
		$path = $questRoot . '/' . $entry;
		if (!is_dir($path)) {
			continue;
		}
		if ($zoneFilter && !isset($zoneFilter[strtolower($entry)])) {
			continue;
		}
		$dirs[] = array('name' => $entry, 'path' => $path);
	}
	closedir($dh);
	usort($dirs, function ($a, $b) {
		return strcasecmp($a['name'], $b['name']);
	});
	return $dirs;
}

function collect_lua_files($zonePath) {
	$files = array();
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($zonePath, FilesystemIterator::SKIP_DOTS));
	foreach ($it as $f) {
		if (!$f->isFile()) {
			continue;
		}
		if (strtolower($f->getExtension()) !== 'lua') {
			continue;
		}
		$full = str_replace('\\', '/', $f->getPathname());
		$rel = substr($full, strlen(rtrim(str_replace('\\', '/', $zonePath), '/')) + 1);
		$files[] = array('full' => $full, 'rel' => $rel, 'stem' => pathinfo($f->getFilename(), PATHINFO_FILENAME));
	}
	return $files;
}

/**
 * Aggregate unsupported_hints by kind (and optional per-script counts).
 */
function aggregate_unsupported_hints($hints) {
	$byKind = array();
	$byScript = array();
	foreach ($hints as $h) {
		$kind = isset($h['kind']) ? $h['kind'] : 'unknown';
		if (!isset($byKind[$kind])) {
			$byKind[$kind] = 0;
		}
		$byKind[$kind]++;
		$sf = isset($h['script_file']) ? $h['script_file'] : '';
		if ($sf !== '') {
			if (!isset($byScript[$sf])) {
				$byScript[$sf] = 0;
			}
			$byScript[$sf]++;
		}
	}
	arsort($byScript);
	return array('by_kind' => $byKind, 'by_script' => $byScript, 'total' => count($hints));
}
