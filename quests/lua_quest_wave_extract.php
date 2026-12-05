<?php
/**
 * Encounter wave cadence + per-wave size extraction.
 *
 * Reads eq.set_timer durations (literals, local constants, and simple
 * `a + math.random(x,y) * k` arithmetic) and derives how many NPCs a wave
 * spawns from the wave-spawn helper. Anything that cannot be resolved stays
 * NULL — random outcomes become min/max ranges, never invented values.
 *
 * Output rows (also stored in quest_encounter_wave):
 *   kind        delay | interval | chain | size
 *   timer_name  set_timer name (empty for size rows)
 *   after_timer for chain rows: the timer whose handler arms this one
 *   min_ms/max_ms  duration range (NULL when unresolved)
 *   count_min/count_max  NPCs per wave (size rows)
 *   pool_points number of spawn points the wave picks from (size rows)
 *   note        short human note (chance swaps, etc.)
 */

/** Parse a Lua duration/int expression into array('min'=>int,'max'=>int) or null. */
function wave_eval_int_expr($expr, $locals, $arrays = array()) {
	$expr = trim($expr);
	if ($expr === '' || preg_match('/\bor\b/', $expr)) {
		return null;
	}
	$pos = 0;
	$r = wave_eval_sum($expr, $pos, $locals, $arrays);
	if ($r === null) {
		return null;
	}
	while ($pos < strlen($expr) && ctype_space($expr[$pos])) {
		$pos++;
	}
	if ($pos !== strlen($expr)) {
		return null;
	}
	return $r;
}

function wave_eval_sum($s, &$pos, $locals, $arrays) {
	$left = wave_eval_product($s, $pos, $locals, $arrays);
	if ($left === null) {
		return null;
	}
	while (true) {
		wave_skip_ws($s, $pos);
		if ($pos < strlen($s) && $s[$pos] === '+') {
			$pos++;
			$right = wave_eval_product($s, $pos, $locals, $arrays);
			if ($right === null) {
				return null;
			}
			$left = array('min' => $left['min'] + $right['min'], 'max' => $left['max'] + $right['max']);
		} else {
			break;
		}
	}
	return $left;
}

function wave_eval_product($s, &$pos, $locals, $arrays) {
	$left = wave_eval_factor($s, $pos, $locals, $arrays);
	if ($left === null) {
		return null;
	}
	while (true) {
		wave_skip_ws($s, $pos);
		if ($pos < strlen($s) && $s[$pos] === '*') {
			$pos++;
			$right = wave_eval_factor($s, $pos, $locals, $arrays);
			if ($right === null) {
				return null;
			}
			$left = array('min' => $left['min'] * $right['min'], 'max' => $left['max'] * $right['max']);
		} else {
			break;
		}
	}
	return $left;
}

function wave_skip_ws($s, &$pos) {
	$n = strlen($s);
	while ($pos < $n && ctype_space($s[$pos])) {
		$pos++;
	}
}

function wave_eval_factor($s, &$pos, $locals, $arrays) {
	wave_skip_ws($s, $pos);
	$n = strlen($s);
	if ($pos >= $n) {
		return null;
	}
	if ($s[$pos] === '(') {
		$pos++;
		$r = wave_eval_sum($s, $pos, $locals, $arrays);
		wave_skip_ws($s, $pos);
		if ($r === null || $pos >= $n || $s[$pos] !== ')') {
			return null;
		}
		$pos++;
		return $r;
	}
	if (ctype_digit($s[$pos])) {
		$start = $pos;
		while ($pos < $n && ctype_digit($s[$pos])) {
			$pos++;
		}
		$v = (int)substr($s, $start, $pos - $start);
		return array('min' => $v, 'max' => $v);
	}
	if (preg_match('/\Gmath\.random\s*\(/', $s, $m, 0, $pos)) {
		$open = $pos + strlen($m[0]) - 1;
		$close = wave_find_close($s, $open);
		if ($close < 0) {
			return null;
		}
		$inner = substr($s, $open + 1, $close - $open - 1);
		$args = wave_split_args($inner);
		$pos = $close + 1;
		if (count($args) === 1) {
			$hi = wave_eval_int_expr($args[0], $locals, $arrays);
			if ($hi === null || $hi['min'] !== $hi['max'] || $hi['min'] < 1) {
				return null;
			}
			return array('min' => 1, 'max' => $hi['max']);
		}
		if (count($args) === 2) {
			$lo = wave_eval_int_expr($args[0], $locals, $arrays);
			$hi = wave_eval_int_expr($args[1], $locals, $arrays);
			if ($lo === null || $hi === null || $lo['min'] !== $lo['max'] || $hi['min'] !== $hi['max'] || $hi['max'] < $lo['min']) {
				return null;
			}
			return array('min' => $lo['min'], 'max' => $hi['max']);
		}
		return null;
	}
	if (preg_match('/\G([A-Za-z_][A-Za-z0-9_]*)\s*\[[^\]]*\]/', $s, $m, 0, $pos)) {
		// TABLE[idx] → min/max over the flat int array (varies by stage).
		if (isset($arrays[$m[1]]) && count($arrays[$m[1]]) > 0) {
			$pos += strlen($m[0]);
			return array('min' => min($arrays[$m[1]]), 'max' => max($arrays[$m[1]]));
		}
		return null;
	}
	if (preg_match('/\G([A-Za-z_][A-Za-z0-9_]*)\b/', $s, $m, 0, $pos)) {
		if (isset($locals[$m[1]])) {
			$pos += strlen($m[0]);
			$v = (int)$locals[$m[1]];
			return array('min' => $v, 'max' => $v);
		}
		return null;
	}
	return null;
}

/** Offset of the ')' matching '(' at $open (string-aware), or -1. */
function wave_find_close($s, $open) {
	$n = strlen($s);
	$depth = 0;
	$q = '';
	for ($i = $open; $i < $n; $i++) {
		$ch = $s[$i];
		if ($q !== '') {
			if ($ch === '\\') {
				$i++;
			} elseif ($ch === $q) {
				$q = '';
			}
			continue;
		}
		if ($ch === '"' || $ch === "'") {
			$q = $ch;
		} elseif ($ch === '(') {
			$depth++;
		} elseif ($ch === ')') {
			$depth--;
			if ($depth === 0) {
				return $i;
			}
		}
	}
	return -1;
}

/** Split top-level comma-separated args. */
function wave_split_args($inner) {
	$args = array();
	$depth = 0;
	$cur = '';
	$q = '';
	$n = strlen($inner);
	for ($i = 0; $i < $n; $i++) {
		$ch = $inner[$i];
		if ($q !== '') {
			$cur .= $ch;
			if ($ch === '\\' && $i + 1 < $n) {
				$cur .= $inner[++$i];
			} elseif ($ch === $q) {
				$q = '';
			}
			continue;
		}
		if ($ch === '"' || $ch === "'") {
			$q = $ch;
			$cur .= $ch;
		} elseif ($ch === '(' || $ch === '{' || $ch === '[') {
			$depth++;
			$cur .= $ch;
		} elseif ($ch === ')' || $ch === '}' || $ch === ']') {
			$depth--;
			$cur .= $ch;
		} elseif ($ch === ',' && $depth === 0) {
			$args[] = trim($cur);
			$cur = '';
		} else {
			$cur .= $ch;
		}
	}
	if (trim($cur) !== '' || count($args) > 0) {
		$args[] = trim($cur);
	}
	return $args;
}

/** Named function spans: list of array(name, start, body, bodyStart, end). */
function wave_function_spans($masked) {
	$spans = array();
	if (!preg_match_all('/\b(?:local\s+)?function\s+([A-Za-z_][A-Za-z0-9_\.:]*)\s*\(/', $masked, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
		return $spans;
	}
	foreach ($m as $hit) {
		$off = $hit[0][1];
		$info = extract_lua_function_body_at($masked, $off);
		if ($info === null) {
			continue;
		}
		$spans[] = array(
			'name' => $hit[1][0],
			'start' => $off,
			'body' => $info[0],
			'body_start' => $info[1],
			'end' => $info[2],
		);
	}
	return $spans;
}

/** Innermost named function span containing $offset, or null. */
function wave_enclosing_span($spans, $offset) {
	$best = null;
	foreach ($spans as $sp) {
		if ($offset >= $sp['body_start'] && $offset <= $sp['end']) {
			if ($best === null || $sp['body_start'] > $best['body_start']) {
				$best = $sp;
			}
		}
	}
	return $best;
}

/**
 * Collect each timer handler "branch" (text after e.timer == "name" up to the next
 * e.timer == / end of function).
 */
function wave_timer_branches($spans) {
	$branches = array(); // timer => list of branch text
	foreach ($spans as $sp) {
		$body = $sp['body'];
		if (!preg_match_all('/\be\.timer\s*==\s*"([^"]+)"/', $body, $m, PREG_OFFSET_CAPTURE)) {
			continue;
		}
		$cnt = count($m[0]);
		for ($i = 0; $i < $cnt; $i++) {
			$from = $m[0][$i][1];
			$to = ($i + 1 < $cnt) ? $m[0][$i + 1][1] : strlen($body);
			$branches[$m[1][$i][0]][] = substr($body, $from, $to - $from);
		}
	}
	return $branches;
}

/** True when the text contains a spawn-ish call. */
function wave_text_spawns($text, $spawnFns) {
	if (preg_match('/\b(?:eq\.)?(?:spawn2|unique_spawn|spawn_from_spawn2)\s*\(/', $text)) {
		return true;
	}
	foreach ($spawnFns as $fn) {
		if (preg_match('/\b' . preg_quote($fn, '/') . '\s*\(/', $text)) {
			return true;
		}
	}
	return false;
}

/** Names of functions (incl. transitive one-hop) whose body contains spawn calls. */
function wave_spawn_function_names($spans) {
	$names = array();
	foreach ($spans as $sp) {
		if (preg_match('/\b(?:eq\.)?(?:spawn2|unique_spawn)\s*\(/', $sp['body'])) {
			$names[$sp['name']] = true;
		}
	}
	return array_keys($names);
}

/** Count spawn calls at function depth 0 (not under if/for/while/repeat/nested function). */
function wave_count_top_level_spawns($body) {
	$n = strlen($body);
	$depth = 0;
	$count = 0;
	$q = '';
	for ($i = 0; $i < $n; $i++) {
		$ch = $body[$i];
		if ($q !== '') {
			if ($ch === '\\') {
				$i++;
			} elseif ($ch === $q) {
				$q = '';
			}
			continue;
		}
		if ($ch === '"' || $ch === "'") {
			$q = $ch;
			continue;
		}
		if (!preg_match('/[A-Za-z_]/', $ch)) {
			continue;
		}
		if ($i > 0 && preg_match('/[A-Za-z0-9_\.]/', $body[$i - 1])) {
			// Mid-token; skip to end of word.
			continue;
		}
		if (!preg_match('/\G([A-Za-z_][A-Za-z0-9_\.]*)/', $body, $wm, 0, $i)) {
			continue;
		}
		$word = $wm[1];
		$i += strlen($word) - 1;
		$lw = strtolower($word);
		if ($lw === 'if' || $lw === 'for' || $lw === 'while' || $lw === 'repeat' || $lw === 'function') {
			$depth++;
		} elseif ($lw === 'end' || $lw === 'until') {
			$depth--;
		} elseif ($depth === 0 && ($lw === 'eq.spawn2' || $lw === 'eq.unique_spawn' || $lw === 'spawn2' || $lw === 'unique_spawn')
			&& preg_match('/\G\s*\(/', $body, $unused, 0, $i + 1)) {
			// Call syntax only: `local spawn2 = ...` / `locs[spawn2]` are variables.
			$count++;
		}
	}
	return $count;
}

/** Number of top-level rows in `local NAME = { {..}, {..} }`, or null. */
function wave_table_row_count($masked, $name) {
	if (!preg_match('/\blocal\s+' . preg_quote($name, '/') . '\s*=\s*\{/', $masked, $m, PREG_OFFSET_CAPTURE)) {
		return null;
	}
	$bracePos = $m[0][1] + strlen($m[0][0]) - 1;
	$slice = lua_slice_balanced($masked, $bracePos);
	if ($slice === null) {
		return null;
	}
	$inner = substr($slice, 1, -1);
	$rows = lua_extract_top_level_braces($inner);
	return count($rows) > 0 ? count($rows) : null;
}

/**
 * Derive NPCs-per-wave from a wave spawner function body.
 * Returns array(count_min, count_max, pool_points, note) or null.
 */
function wave_analyze_size($body, $masked, $locals, $arrays) {
	$min = null;
	$max = null;
	$pool = null;
	$note = '';

	// GetRandoms-style: local t = F(..., math.random(a,b)) then spawn inside a loop over t.
	if (preg_match('/\blocal\s+([A-Za-z_][A-Za-z0-9_]*)\s*=\s*[A-Za-z_][A-Za-z0-9_\.]*\s*\([^\n]*math\.random\(\s*(\d+)\s*,\s*(\d+)\s*\)\s*\)/', $body, $m)
		&& preg_match('/\bipairs\(\s*' . preg_quote($m[1], '/') . '\s*\)/', $body)) {
		$min = (int)$m[2];
		$max = (int)$m[3];
	}

	if ($min === null) {
		$top = wave_count_top_level_spawns($body);
		if ($top > 0) {
			$min = $top;
			$max = $top;
		}
	}

	if ($min === null && preg_match('/\bfor\s+[A-Za-z_][A-Za-z0-9_]*\s*=\s*(\d+)\s*,\s*(\d+)\s+do\b(.*?)\bend\b/s', $body, $m)
		&& preg_match('/\b(?:eq\.)?(?:spawn2|unique_spawn)\s*\(/', $m[3])) {
		$cnt = (int)$m[2] - (int)$m[1] + 1;
		if ($cnt > 0) {
			$min = $cnt;
			$max = $cnt;
		}
	}

	if ($min === null) {
		return null;
	}

	// Spawn point pool: spawn call reads NAME[idx].x etc.
	if (preg_match('/\b(?:eq\.)?(?:spawn2|unique_spawn)\s*\([^\n]*\b([A-Z_][A-Z0-9_]*)\s*\[/', $body, $pm)
		|| preg_match('/=\s*([A-Z_][A-Z0-9_]*)\s*\[[^\]]+\]\s*;?\s*\n/', $body, $pm)) {
		$cnt = wave_table_row_count($masked, $pm[1]);
		if ($cnt !== null && $cnt > 1) {
			$pool = $cnt;
		}
	}

	if (preg_match('/math\.random\(\s*(?:1\s*,\s*)?100\s*\)\s*(<=|<)\s*(\d{1,2})\b/', $body, $cm)) {
		$pct = (int)$cm[2];
		if ($cm[1] === '<') {
			$pct--;
		}
		if ($pct > 0 && $pct < 100) {
			$note = 'About ' . $pct . '% of waves swap one spawn for a rarer NPC';
		}
	}

	return array($min, $max, $pool, $note);
}

/**
 * Extract wave cadence / size rows from an encounter script.
 * Returns list of rows (possibly empty).
 */
function extract_encounter_waves($text, $rel) {
	$text = str_replace(array("\r\n", "\r"), "\n", $text);
	$masked = lua_mask_comments($text);
	$locals = extract_lua_local_int_consts($masked);
	$arrays = extract_lua_local_int_arrays($masked, $locals);
	$spans = wave_function_spans($masked);
	$branches = wave_timer_branches($spans);
	$spawnFns = wave_spawn_function_names($spans);

	if (!preg_match_all('/\beq\.set_timer\s*\(\s*"([^"]+)"\s*,/', $masked, $sm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
		return array();
	}

	$rows = array();
	$seen = array();
	$sizeSources = array(); // timer => true
	foreach ($sm as $hit) {
		$name = $hit[1][0];
		// Skip timers that pace pathing, dialogue, cleanup or HP checks rather than spawns.
		if (preg_match('/depop|repop|despawn|check|pause|drophate|reset|move|text|chant|march|emote|aggro|untarget|platform|door|lecture|twitch|glyph|cleanup|chance|cycle|burrow|ench/i', $name)) {
			continue;
		}
		$off = $hit[0][1];
		$open = strpos($masked, '(', $off);
		$close = wave_find_close($masked, $open);
		if ($close < 0) {
			continue;
		}
		$args = wave_split_args(substr($masked, $open + 1, $close - $open - 1));
		if (count($args) < 2) {
			continue;
		}

		// Is this a wave/spawn timer?
		$relevant = false;
		if (isset($branches[$name])) {
			foreach ($branches[$name] as $br) {
				if (wave_text_spawns($br, $spawnFns)) {
					$relevant = true;
					break;
				}
			}
		}
		if (!$relevant && preg_match('/wave/i', $name)) {
			$relevant = true;
		}
		if (!$relevant) {
			continue;
		}

		$span = wave_enclosing_span($spans, $off);
		$branchTimer = null;
		if ($span !== null) {
			$upto = substr($masked, $span['body_start'], $off - $span['body_start']);
			if (preg_match_all('/\be\.timer\s*==\s*"([^"]+)"/', $upto, $bm)) {
				$branchTimer = end($bm[1]);
			}
		}
		if ($branchTimer === null) {
			$kind = 'delay';
		} elseif (strcasecmp($branchTimer, $name) === 0) {
			$kind = 'interval';
		} else {
			$kind = 'chain';
		}

		$dur = wave_eval_int_expr($args[1], $locals, $arrays);
		$min = $dur !== null ? $dur['min'] : null;
		$max = $dur !== null ? $dur['max'] : null;
		$key = $kind . '|' . $name . '|' . $branchTimer . '|' . $min . '|' . $max;
		if (isset($seen[$key])) {
			continue;
		}
		$seen[$key] = true;
		$rows[] = array(
			'kind' => $kind,
			'timer_name' => $name,
			'after_timer' => ($kind === 'chain') ? $branchTimer : '',
			'min_ms' => $min,
			'max_ms' => $max,
			'count_min' => null,
			'count_max' => null,
			'pool_points' => null,
			'note' => '',
			'script_file' => $rel,
			'line_no' => lua_offset_to_line($masked, $off),
		);
		$sizeSources[$name] = true;
	}

	if (count($rows) === 0) {
		return array();
	}

	// When a timer is clearly named for waves, drop one-off spawn timers (ambushes, reinforcements)
	// unless they start the wave chain; otherwise their size would be read as "NPCs per wave".
	$hasWaveNamed = false;
	$chainRoots = array();
	foreach ($rows as $r) {
		if (preg_match('/wave/i', $r['timer_name'])) {
			$hasWaveNamed = true;
		}
		if ($r['after_timer'] !== '') {
			$chainRoots[strtolower($r['after_timer'])] = true;
		}
	}
	if ($hasWaveNamed) {
		$kept = array();
		$droppedTimers = array();
		foreach ($rows as $r) {
			$isOneOff = $r['kind'] === 'delay'
				&& !preg_match('/wave/i', $r['timer_name'])
				&& !isset($chainRoots[strtolower($r['timer_name'])]);
			if ($isOneOff) {
				$droppedTimers[$r['timer_name']] = true;
			} else {
				$kept[] = $r;
			}
		}
		$rows = $kept;
		$keptNames = array();
		foreach ($rows as $r) {
			$keptNames[$r['timer_name']] = true;
		}
		foreach (array_keys($droppedTimers) as $dn) {
			if (!isset($keptNames[$dn])) {
				unset($sizeSources[$dn]);
			}
		}
	}

	// Per-wave size from the spawner reachable from a wave timer branch.
	$sizeSeen = array();
	foreach (array_keys($sizeSources) as $tname) {
		if (!isset($branches[$tname])) {
			continue;
		}
		foreach ($branches[$tname] as $br) {
			$bodies = array();
			if (preg_match('/\b(?:eq\.)?(?:spawn2|unique_spawn)\s*\(/', $br)) {
				$bodies[] = $br;
			}
			foreach ($spans as $sp) {
				if (in_array($sp['name'], $spawnFns, true) && preg_match('/\b' . preg_quote($sp['name'], '/') . '\s*\(/', $br)) {
					$bodies[] = $sp['body'];
				}
			}
			foreach ($bodies as $b) {
				$sz = wave_analyze_size($b, $masked, $locals, $arrays);
				if ($sz === null) {
					continue;
				}
				$k = $sz[0] . '|' . $sz[1] . '|' . $sz[2];
				if (isset($sizeSeen[$k])) {
					continue;
				}
				$sizeSeen[$k] = true;
				$rows[] = array(
					'kind' => 'size',
					'timer_name' => $tname,
					'after_timer' => '',
					'min_ms' => null,
					'max_ms' => null,
					'count_min' => $sz[0],
					'count_max' => $sz[1],
					'pool_points' => $sz[2],
					'note' => $sz[3],
					'script_file' => $rel,
					'line_no' => 0,
				);
				break 3;
			}
		}
	}
	return $rows;
}
