<?php
/**
 * Encounter control-flow extraction (signal / timer / waypoint / trade / death).
 * Produces encounter identity, members, and quest_script_edge candidates.
 * Does not invent math.random outcomes; wave tables become candidate pools.
 */

if (!defined('ALLACLONE_LUA_ENCOUNTER_EXTRACT')) {
	define('ALLACLONE_LUA_ENCOUNTER_EXTRACT', '1.0.0');
}

/** Encounter key from register_npc_event first arg, else encounters/*.lua stem. */
function encounter_key_from_rel_and_bindings($rel, $bindings) {
	foreach ($bindings as $b) {
		if (!empty($b['encounter']) && is_string($b['encounter'])) {
			$key = trim($b['encounter']);
			if ($key !== '') {
				return $key;
			}
		}
	}
	$norm = str_replace('\\', '/', $rel);
	if (preg_match('#(?:^|/)encounters/([^/]+)\.lua$#i', $norm, $m)) {
		return $m[1];
	}
	return null;
}

function encounter_display_name($key) {
	$s = preg_replace('/([a-z])([A-Z])/', '$1 $2', (string)$key);
	$s = str_replace('_', ' ', $s);
	return trim($s);
}

/**
 * Index (event|npcId|timerOrSignalDetail?) → list of body descriptors.
 * Timer/signal detail is resolved later when walking; here we store all bodies per event+npc.
 */
function build_event_callback_index($text, $bindings) {
	$index = array(); // key = event|npcId => list of {body, line_offset, callback}
	$callbackCache = array();
	foreach ($bindings as $b) {
		if ($b['npc_id'] === null) {
			continue;
		}
		$npcId = (int)$b['npc_id'];
		$ev = $b['event'];
		$key = $ev . '|' . $npcId;
		$entry = null;
		if (!empty($b['inline_body'])) {
			$entry = array(
				'body' => $b['inline_body'],
				'line_offset' => lua_offset_to_line($text, (int)$b['inline_body_start']) - 1,
				'callback' => null,
			);
		} elseif (!empty($b['callback'])) {
			$cb = $b['callback'];
			if (!array_key_exists($cb, $callbackCache)) {
				$bodyInfo = extract_lua_function_body($text, $cb);
				if ($bodyInfo === null) {
					$callbackCache[$cb] = false;
				} else {
					$callbackCache[$cb] = array(
						'body' => $bodyInfo[0],
						'line_offset' => lua_offset_to_line($text, $bodyInfo[1]) - 1,
						'callback' => $cb,
					);
				}
			}
			if ($callbackCache[$cb] !== false) {
				$entry = $callbackCache[$cb];
			}
		}
		if ($entry === null) {
			continue;
		}
		if (!isset($index[$key])) {
			$index[$key] = array();
		}
		$index[$key][] = $entry;
	}
	return $index;
}

/**
 * Trace a loop/row variable (e.g. t, t2, boss) backwards in a function body
 * to its backing tuple-row table (supports 2D loops, 3D nested loops, and var = TABLE[...]).
 */
function resolve_body_table_rows_for_var($lines, $upToIdx, $varName, $tupleTables, $depth = 0) {
	if ($depth > 3 || !is_array($tupleTables) || count($tupleTables) === 0) {
		return null;
	}
	$qVar = preg_quote($varName, '/');
	for ($j = $upToIdx - 1; $j >= 0; $j--) {
		$ln = $lines[$j];
		if (preg_match('/\bfor\s+[A-Za-z_][A-Za-z0-9_]*\s*,\s*' . $qVar . '\s+in\s+i?pairs\s*\(\s*([A-Za-z_][A-Za-z0-9_]*)\s*\)/i', $ln, $fm)) {
			$src = $fm[1];
			if (isset($tupleTables[$src]['rows'])) {
				return $tupleTables[$src]['rows'];
			}
			$nested = resolve_body_table_rows_for_var($lines, $j, $src, $tupleTables, $depth + 1);
			if ($nested !== null) {
				return $nested;
			}
		}
		if (preg_match('/(?:^|[^A-Za-z0-9_])' . $qVar . '\s*=\s*([A-Za-z_][A-Za-z0-9_]*)\s*\[/', $ln, $am)) {
			$src = $am[1];
			if (isset($tupleTables[$src]['rows'])) {
				return $tupleTables[$src]['rows'];
			}
		}
	}
	return null;
}

/**
 * Resolve a spawn2 coordinate expression (literal number or var[col] from a tuple row).
 */
function resolve_spawn_coord_expr($expr, $varName, $row) {
	$expr = trim((string)$expr);
	if ($expr === '') {
		return null;
	}
	if (preg_match('/^-?\d+(?:\.\d+)?$/', $expr)) {
		return (float)$expr;
	}
	if ($varName !== '' && is_array($row)
		&& preg_match('/^' . preg_quote($varName, '/') . '\s*\[\s*(\d+)\s*\]$/', $expr, $cm)) {
		$c = (int)$cm[1];
		if (isset($row[$c]) && (is_int($row[$c]) || is_float($row[$c]))) {
			return (float)$row[$c];
		}
	}
	return null;
}

/**
 * Scan a function body for control-flow ops (signal, timer, spawn, spawn_condition, depop_all).
 */
function extract_control_ops_from_body($bodyText, $locals, $rel, $lineOffset, $flatArrays = array(), $tupleTables = array()) {
	$ops = array();
	$bodyText = str_replace(array("\r\n", "\r"), "\n", $bodyText);
	$lines = explode("\n", $bodyText);
	$n = count($lines);
	for ($i = 0; $i < $n; $i++) {
		$line = $lines[$i];
		$lineNo = $i + 1 + $lineOffset;

		if (preg_match('/\beq\.signal\s*\(\s*([A-Za-z_][A-Za-z0-9_]*|\d+)\s*,\s*([A-Za-z_][A-Za-z0-9_]*|\d+)\s*\)/i', $line, $m)) {
			$target = resolve_lua_int_token($m[1], $locals);
			$sig = resolve_lua_int_token($m[2], $locals);
			if ($target !== null && $sig !== null) {
				$ops[] = array(
					'op' => 'signal',
					'to_npc_id' => (int)$target,
					'signal' => (int)$sig,
					'line_no' => $lineNo,
					'script_file' => $rel,
				);
			}
		}

		if (preg_match('/\beq\.set_timer\s*\(\s*"([^"]+)"/i', $line, $m)) {
			$ops[] = array(
				'op' => 'timer_set',
				'timer' => $m[1],
				'line_no' => $lineNo,
				'script_file' => $rel,
			);
		}

		if (preg_match('/\beq\.spawn_condition\s*\(\s*"([^"]+)"\s*,\s*(\d+)\s*,\s*(\d+)\s*\)/i', $line, $m)) {
			$ops[] = array(
				'op' => 'spawn_condition',
				'zone' => $m[1],
				'condition_id' => (int)$m[2],
				'value' => (int)$m[3],
				'line_no' => $lineNo,
				'script_file' => $rel,
			);
		}

		if (preg_match('/\beq\.depop_all\s*\(\s*([A-Za-z_][A-Za-z0-9_]*|\d+)\s*\)/i', $line, $m)) {
			$tid = resolve_lua_int_token($m[1], $locals);
			if ($tid !== null) {
				$ops[] = array(
					'op' => 'depop_all',
					'to_npc_id' => (int)$tid,
					'line_no' => $lineNo,
					'script_file' => $rel,
				);
			}
		}

		// Direct spawn2/unique_spawn with resolvable NPC id (literal, const, ChooseRandom, array[math.random], or tuple-row var[col])
		if (preg_match('/\b(?:eq\.|quest::)(spawn2|unique_spawn)\s*\(/i', $line)) {
			if (preg_match('/\b(?:eq\.|quest::)(spawn2|unique_spawn)\s*\(\s*(?:eq\.)?ChooseRandom\s*\(\s*([^)]*)\s*\)\s*,/i', $line, $crm)) {
				$callKind = strtolower($crm[1]);
				$ids = resolve_choose_random_npc_ids($crm[2], $locals, $flatArrays);
				if ($ids !== null) {
					foreach ($ids as $spawnedId) {
						$ops[] = array(
							'op' => 'spawn',
							'call_kind' => $callKind,
							'to_npc_id' => (int)$spawnedId,
							'x' => null, 'y' => null, 'z' => null, 'heading' => null,
							'confidence' => 'choose_random',
							'line_no' => $lineNo,
							'script_file' => $rel,
						);
					}
				}
			} elseif (preg_match('/\b(?:eq\.|quest::)(spawn2|unique_spawn)\s*\(\s*([A-Za-z_][A-Za-z0-9_]*)\s*\[\s*math\.random\s*\([^)]*\)\s*\]\s*,/i', $line, $mrm)) {
				$callKind = strtolower($mrm[1]);
				$arrName = $mrm[2];
				if (isset($flatArrays[$arrName]) && count($flatArrays[$arrName]) > 0) {
					foreach ($flatArrays[$arrName] as $spawnedId) {
						if ((int)$spawnedId > 0) {
							$ops[] = array(
								'op' => 'spawn',
								'call_kind' => $callKind,
								'to_npc_id' => (int)$spawnedId,
								'x' => null, 'y' => null, 'z' => null, 'heading' => null,
								'confidence' => 'table_field',
								'line_no' => $lineNo,
								'script_file' => $rel,
							);
						}
					}
				} else {
					$ops[] = array(
						'op' => 'spawn_dynamic',
						'call_kind' => $callKind,
						'var' => $arrName,
						'line_no' => $lineNo,
						'script_file' => $rel,
					);
				}
			} elseif (preg_match('/\b(?:eq\.|quest::)(spawn2|unique_spawn)\s*\(\s*([A-Za-z_][A-Za-z0-9_]*)\s*\[\s*(\d+)\s*\]\s*,\s*[^,]+\s*,\s*[^,]+\s*,\s*([^,]+)\s*,\s*([^,]+)\s*,\s*([^,)]+)(?:\s*,\s*([^,)]+))?/i', $line, $tm)) {
				$callKind = strtolower($tm[1]);
				$varName = $tm[2];
				$colIdx = (int)$tm[3];
				$xExpr = $tm[4];
				$yExpr = $tm[5];
				$zExpr = $tm[6];
				$hExpr = isset($tm[7]) ? $tm[7] : '';
				$rows = resolve_body_table_rows_for_var($lines, $i, $varName, $tupleTables);
				if ($rows !== null && count($rows) > 0) {
					foreach ($rows as $row) {
						if (!isset($row[$colIdx]) || !is_int($row[$colIdx]) || $row[$colIdx] < 1000) {
							continue;
						}
						$x = resolve_spawn_coord_expr($xExpr, $varName, $row);
						$y = resolve_spawn_coord_expr($yExpr, $varName, $row);
						$z = resolve_spawn_coord_expr($zExpr, $varName, $row);
						$h = resolve_spawn_coord_expr($hExpr, $varName, $row);
						if ($x !== null && $y !== null && $x == 0.0 && $y == 0.0) {
							$x = null; $y = null; $z = null; $h = null;
						}
						$ops[] = array(
							'op' => 'spawn',
							'call_kind' => $callKind,
							'to_npc_id' => (int)$row[$colIdx],
							'x' => $x, 'y' => $y, 'z' => $z, 'heading' => $h,
							'confidence' => 'table_field',
							'line_no' => $lineNo,
							'script_file' => $rel,
						);
					}
				} elseif (isset($flatArrays[$varName][$colIdx - 1]) && (int)$flatArrays[$varName][$colIdx - 1] > 0) {
					$x = resolve_spawn_coord_expr($xExpr, '', null);
					$y = resolve_spawn_coord_expr($yExpr, '', null);
					$z = resolve_spawn_coord_expr($zExpr, '', null);
					$h = resolve_spawn_coord_expr($hExpr, '', null);
					$ops[] = array(
						'op' => 'spawn',
						'call_kind' => $callKind,
						'to_npc_id' => (int)$flatArrays[$varName][$colIdx - 1],
						'x' => $x, 'y' => $y, 'z' => $z, 'heading' => $h,
						'confidence' => 'table_field',
						'line_no' => $lineNo,
						'script_file' => $rel,
					);
				} else {
					$ops[] = array(
						'op' => 'spawn_dynamic',
						'call_kind' => $callKind,
						'var' => $varName,
						'line_no' => $lineNo,
						'script_file' => $rel,
					);
				}
			} elseif (preg_match('/\b(?:eq\.|quest::)(spawn2|unique_spawn)\s*\(\s*([A-Za-z_][A-Za-z0-9_]*|\d+)\s*,/i', $line, $sm)) {
				$callKind = strtolower($sm[1]);
				$spawnedId = resolve_lua_int_token($sm[2], $locals);
				if ($spawnedId !== null && $spawnedId > 0) {
					$x = null; $y = null; $z = null; $heading = null;
					$confidence = 'local_const';
					if (ctype_digit($sm[2])) {
						$confidence = 'literal';
					}
					if (preg_match(
						'/\b(?:eq\.|quest::)(?:spawn2|unique_spawn)\s*\(\s*(?:[A-Za-z_][A-Za-z0-9_]*|\d+)\s*,\s*[^,]+\s*,\s*[^,]+\s*,\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)(?:\s*,\s*(-?\d+(?:\.\d+)?))?/i',
						$line,
						$cm
					)) {
						$x = (float)$cm[1];
						$y = (float)$cm[2];
						$z = (float)$cm[3];
						$heading = isset($cm[4]) && $cm[4] !== '' ? (float)$cm[4] : 0.0;
					}
					$ops[] = array(
						'op' => 'spawn',
						'call_kind' => $callKind,
						'to_npc_id' => (int)$spawnedId,
						'x' => $x, 'y' => $y, 'z' => $z, 'heading' => $heading,
						'confidence' => $confidence,
						'line_no' => $lineNo,
						'script_file' => $rel,
					);
				} elseif (preg_match('/\b(?:eq\.|quest::)(?:spawn2|unique_spawn)\s*\(\s*([A-Za-z_][A-Za-z0-9_]*)\s*,/i', $line, $um)) {
					// Variable NPC (e.g. spawnType) — mark for table harvest
					$ops[] = array(
						'op' => 'spawn_dynamic',
						'call_kind' => 'spawn2',
						'var' => $um[1],
						'line_no' => $lineNo,
						'script_file' => $rel,
					);
				}
			}
		}

		// Helper calls that may spawn (Foo() or Foo(a,b) — named functions, not eq.* / builtins)
		if (preg_match_all('/(?<![.\w])([A-Za-z_][A-Za-z0-9_]*)\s*\(([^)]*)\)/', $line, $hm, PREG_SET_ORDER)) {
			$skip = array(
				'function' => 1, 'if' => 1, 'for' => 1, 'while' => 1, 'repeat' => 1,
				'pairs' => 1, 'ipairs' => 1, 'tonumber' => 1, 'tostring' => 1,
				'type' => 1, 'print' => 1, 'require' => 1, 'select' => 1,
				'assert' => 1, 'error' => 1, 'pcall' => 1, 'xpcall' => 1,
				'GetRandoms' => 1,
			);
			foreach ($hm as $hit) {
				$fname = $hit[1];
				if (isset($skip[$fname]) || isset($skip[strtolower($fname)])) {
					continue;
				}
				$ops[] = array(
					'op' => 'helper_call',
					'name' => $fname,
					'args' => trim($hit[2]),
					'line_no' => $lineNo,
					'script_file' => $rel,
				);
			}
		}
	}
	return $ops;
}

/**
 * Harvest SPAWNS-like tables: entries with x/y/z and types={ID,...}.
 * Also harvest WAVES-like flat { TYPE, idx } rows and named type-pool arrays.
 */
function harvest_wave_spawn_candidates($text, $locals) {
	$text = lua_mask_comments($text);
	$candidates = array(); // list of {npc_id, x, y, z, heading, confidence, pool}

	// types = { A, B, C } inside table entries with x/y/z
	if (preg_match_all(
		'/\{\s*[^}]*?\bx\s*=\s*(-?\d+(?:\.\d+)?)\s*,\s*y\s*=\s*(-?\d+(?:\.\d+)?)\s*,\s*z\s*=\s*(-?\d+(?:\.\d+)?)[^}]*?\btypes\s*=\s*\{([^}]*)\}/is',
		$text,
		$matches,
		PREG_SET_ORDER
	)) {
		foreach ($matches as $m) {
			$x = (float)$m[1];
			$y = (float)$m[2];
			$z = (float)$m[3];
			$parts = preg_split('/\s*,\s*/', trim($m[4]));
			foreach ($parts as $part) {
				$part = trim($part);
				if ($part === '') {
					continue;
				}
				$id = resolve_lua_int_token($part, $locals);
				if ($id !== null && $id > 0) {
					$candidates[] = array(
						'npc_id' => (int)$id,
						'x' => $x, 'y' => $y, 'z' => $z, 'heading' => null,
						'confidence' => 'table_field',
						'pool' => 'SPAWNS',
					);
				}
			}
		}
	}

	// Reverse order: types before coords (some tables order differently)
	if (preg_match_all(
		'/\{\s*[^}]*?\btypes\s*=\s*\{([^}]*)\}[^}]*?\bx\s*=\s*(-?\d+(?:\.\d+)?)\s*,\s*y\s*=\s*(-?\d+(?:\.\d+)?)\s*,\s*z\s*=\s*(-?\d+(?:\.\d+)?)/is',
		$text,
		$matches,
		PREG_SET_ORDER
	)) {
		foreach ($matches as $m) {
			$parts = preg_split('/\s*,\s*/', trim($m[1]));
			$x = (float)$m[2];
			$y = (float)$m[3];
			$z = (float)$m[4];
			foreach ($parts as $part) {
				$part = trim($part);
				if ($part === '') {
					continue;
				}
				$id = resolve_lua_int_token($part, $locals);
				if ($id !== null && $id > 0) {
					$candidates[] = array(
						'npc_id' => (int)$id,
						'x' => $x, 'y' => $y, 'z' => $z, 'heading' => null,
						'confidence' => 'table_field',
						'pool' => 'SPAWNS',
					);
				}
			}
		}
	}

	// WAVES = { { TYPE, idx }, ... } — first element is NPC type token
	if (preg_match_all('/\blocal\s+WAVES\s*=\s*\{(.*?)\};/is', $text, $wm, PREG_SET_ORDER)) {
		foreach ($wm as $block) {
			if (preg_match_all('/\{\s*([A-Za-z_][A-Za-z0-9_]*|\d+)\s*,/', $block[1], $rows, PREG_SET_ORDER)) {
				foreach ($rows as $row) {
					$id = resolve_lua_int_token($row[1], $locals);
					if ($id !== null && $id > 0) {
						$candidates[] = array(
							'npc_id' => (int)$id,
							'x' => null, 'y' => null, 'z' => null, 'heading' => null,
							'confidence' => 'table_field',
							'pool' => 'WAVES',
						);
					}
				}
			}
		}
	}

	// Named type pool arrays: local FOO_TYPES = { A, B, C } or WAR_SPAWN_TYPES
	if (preg_match_all('/\blocal\s+([A-Za-z_][A-Za-z0-9_]*TYPES?|[A-Za-z_][A-Za-z0-9_]*_SPAWN_TYPES)\s*=\s*\{([^}]*)\}/i', $text, $am, PREG_SET_ORDER)) {
		foreach ($am as $m) {
			$pool = $m[1];
			$parts = preg_split('/\s*,\s*/', trim($m[2]));
			foreach ($parts as $part) {
				$part = trim($part);
				if ($part === '') {
					continue;
				}
				$id = resolve_lua_int_token($part, $locals);
				if ($id !== null && $id > 0) {
					$candidates[] = array(
						'npc_id' => (int)$id,
						'x' => null, 'y' => null, 'z' => null, 'heading' => null,
						'confidence' => 'table_field',
						'pool' => $pool,
					);
				}
			}
		}
	}

	// Dedup by npc|x|y|z|pool
	$seen = array();
	$out = array();
	foreach ($candidates as $c) {
		$k = $c['npc_id'] . '|' . $c['x'] . '|' . $c['y'] . '|' . $c['z'] . '|' . $c['pool'];
		if (isset($seen[$k])) {
			continue;
		}
		$seen[$k] = true;
		$out[] = $c;
	}
	return $out;
}

/**
 * Resolve ROOTED_SPAWNS[TYPE] = { x=, y=, z=, h= } map for literal rooted coords.
 */
function harvest_rooted_spawn_map($text, $locals) {
	$map = array(); // npc_id => coords
	if (!preg_match_all(
		'/\[([A-Za-z_][A-Za-z0-9_]*)\]\s*=\s*\{\s*x\s*=\s*(-?\d+(?:\.\d+)?)\s*,\s*y\s*=\s*(-?\d+(?:\.\d+)?)\s*,\s*z\s*=\s*(-?\d+(?:\.\d+)?)\s*,\s*h\s*=\s*(-?\d+(?:\.\d+)?)/i',
		$text,
		$matches,
		PREG_SET_ORDER
	)) {
		return $map;
	}
	foreach ($matches as $m) {
		$id = resolve_lua_int_token($m[1], $locals);
		if ($id === null || $id <= 0) {
			continue;
		}
		$map[(int)$id] = array(
			'x' => (float)$m[2],
			'y' => (float)$m[3],
			'z' => (float)$m[4],
			'heading' => (float)$m[5],
		);
	}
	return $map;
}

function encounter_edge_key($edge) {
	return implode('|', array(
		(string)$edge['from_npc_id'],
		(string)$edge['to_npc_id'],
		$edge['edge_kind'],
		$edge['trigger_kind'],
		$edge['trigger_detail'],
		(string)$edge['line_no'],
		isset($edge['confidence']) ? $edge['confidence'] : '',
	));
}

/**
 * Build encounter graph: members + script_edges via bounded worklist.
 */
function extract_encounter_graph($text, $rel, &$hints = null) {
	$text = str_replace(array("\r\n", "\r"), "\n", $text);
	$masked = lua_mask_comments($text);
	$locals = extract_lua_local_int_consts($masked);
	$flatArrays = extract_lua_local_int_arrays($masked, $locals);
	$tupleTables = extract_lua_tuple_tables($masked, $locals);
	$bindings = extract_npc_event_bindings($masked);
	$encKey = encounter_key_from_rel_and_bindings($rel, $bindings);
	if ($encKey === null) {
		return null;
	}

	$index = build_event_callback_index($masked, $bindings);
	$waveCandidates = harvest_wave_spawn_candidates($masked, $locals);
	$rootedMap = harvest_rooted_spawn_map($masked, $locals);

	// Role heuristics from bindings
	$eventsByNpc = array(); // npc_id => set of events
	foreach ($bindings as $b) {
		if ($b['npc_id'] === null) {
			continue;
		}
		$id = (int)$b['npc_id'];
		if (!isset($eventsByNpc[$id])) {
			$eventsByNpc[$id] = array();
		}
		$eventsByNpc[$id][$b['event']] = true;
	}

	$members = array(); // npc_id => role
	foreach ($eventsByNpc as $npcId => $evs) {
		$role = 'member';
		$hasSignal = isset($evs['signal']);
		$hasTimer = isset($evs['timer']);
		$hasWp = isset($evs['waypoint_arrive']) || isset($evs['waypoint_depart']);
		$hasTrade = isset($evs['trade']);
		$hasDeath = isset($evs['death']) || isset($evs['death_complete']);
		$onlySpawnCombat = (isset($evs['spawn']) || isset($evs['combat']))
			&& !$hasTrade && !$hasWp && !$hasSignal
			&& count(array_diff_key($evs, array('spawn' => 1, 'combat' => 1, 'timer' => 1, 'slay' => 1, 'hp' => 1))) === 0;

		if ($hasSignal && $hasTimer && !$hasWp && !$hasTrade) {
			$role = 'governor';
		} elseif ($hasWp) {
			$role = 'escort';
		} elseif ($hasTrade && $hasDeath) {
			$role = 'rooted';
		} elseif ($hasTrade) {
			$role = 'rooted';
		} elseif ($onlySpawnCombat || (isset($evs['spawn']) && isset($evs['timer']) && !$hasTrade && !$hasWp && !isset($evs['say']) && !$hasDeath)) {
			$role = 'wave_type';
		}
		$members[$npcId] = $role;
	}

	// Town / governor NPC types (not spawn2 ids like TOWN_CAT_SPAWNID)
	if (isset($locals['TOWN_CAT_TYPE'])) {
		$members[(int)$locals['TOWN_CAT_TYPE']] = 'town';
	}
	foreach ($locals as $name => $id) {
		if (preg_match('/^TOWN_.*_TYPE$/i', $name) || preg_match('/_TOWN$/i', $name)) {
			$members[(int)$id] = 'town';
		}
		if (preg_match('/GOVERNOR/i', $name)) {
			$members[(int)$id] = 'governor';
		}
	}
	if (isset($locals['OFFICER_TYPE'])) {
		$members[(int)$locals['OFFICER_TYPE']] = 'boss';
	}
	if (isset($locals['HIGH_COMMANDER_TYPE'])) {
		$members[(int)$locals['HIGH_COMMANDER_TYPE']] = 'boss';
	}

	foreach ($waveCandidates as $c) {
		$id = (int)$c['npc_id'];
		if (!isset($members[$id])) {
			$members[$id] = 'wave_type';
		} elseif ($members[$id] === 'member') {
			$members[$id] = 'wave_type';
		}
	}

	$governorId = null;
	foreach ($members as $npcId => $role) {
		if ($role === 'governor') {
			$governorId = (int)$npcId;
			break;
		}
	}

	$edges = array();
	$edgeSeen = array();
	$maxEdges = 200;
	$maxDepth = 6;

	$addEdge = function ($edge) use (&$edges, &$edgeSeen, $maxEdges, $rel) {
		if (count($edges) >= $maxEdges) {
			return false;
		}
		if (!isset($edge['script_file'])) {
			$edge['script_file'] = $rel;
		}
		if (!isset($edge['confidence'])) {
			$edge['confidence'] = 'literal';
		}
		$k = encounter_edge_key($edge);
		if (isset($edgeSeen[$k])) {
			return true;
		}
		$edgeSeen[$k] = true;
		$edges[] = $edge;
		return true;
	};

	// Seeds: trade, death*, waypoint_* bodies
	$work = array(); // list of {npc_id, event, detail, depth, trigger_kind, trigger_detail}
	$seedEvents = array('trade', 'death', 'death_complete', 'waypoint_arrive', 'waypoint_depart');
	foreach ($bindings as $b) {
		if ($b['npc_id'] === null) {
			continue;
		}
		$ev = $b['event'];
		if (!in_array($ev, $seedEvents, true)) {
			continue;
		}
		$triggerKind = $ev;
		if ($ev === 'death_complete') {
			$triggerKind = 'death';
		}
		$work[] = array(
			'npc_id' => (int)$b['npc_id'],
			'event' => $ev,
			'detail' => '',
			'depth' => 0,
			'trigger_kind' => $triggerKind,
			'trigger_detail' => $ev,
		);
	}

	// Seed all in-file signal/timer handlers so boss/governor unlock paths
	// are covered even when only cross-linked by signals (dedupe via visited).
	foreach ($eventsByNpc as $nid => $evs) {
		if (isset($evs['signal'])) {
			$work[] = array(
				'npc_id' => (int)$nid,
				'event' => 'signal',
				'detail' => '',
				'depth' => 0,
				'trigger_kind' => 'signal',
				'trigger_detail' => 'signal:*',
			);
		}
		if (isset($evs['timer'])) {
			$work[] = array(
				'npc_id' => (int)$nid,
				'event' => 'timer',
				'detail' => '',
				'depth' => 0,
				'trigger_kind' => 'timer',
				'trigger_detail' => 'timer:*',
			);
		}
	}

	$visited = array();
	$helperExpanded = array();
	$waveHarvested = false;

	while (count($work) > 0 && count($edges) < $maxEdges) {
		$item = array_shift($work);
		$npcId = (int)$item['npc_id'];
		$ev = $item['event'];
		$depth = (int)$item['depth'];
		$visKey = $ev . '|' . $npcId . '|' . $item['detail'];
		if (isset($visited[$visKey])) {
			continue;
		}
		$visited[$visKey] = true;
		if ($depth > $maxDepth) {
			continue;
		}

		$idxKey = $ev . '|' . $npcId;
		if (!isset($index[$idxKey])) {
			continue;
		}

		foreach ($index[$idxKey] as $entry) {
			$body = $entry['body'];
			// For timer handlers, optionally filter by timer name when detail set
			if ($ev === 'timer' && $item['detail'] !== '' && $item['detail'] !== '*') {
				$tname = $item['detail'];
				if (stripos($body, '"' . $tname . '"') === false && stripos($body, "e.timer == \"" . $tname . "\"") === false) {
					// Still process — Lua often uses if/elseif chains; whole body is fine
				}
			}
			// For signal handlers with specific signal number, still process whole body
			$ops = extract_control_ops_from_body($body, $locals, $rel, $entry['line_offset'], $flatArrays, $tupleTables);

			foreach ($ops as $op) {
				$tk = $item['trigger_kind'];
				$td = $item['trigger_detail'];

				if ($op['op'] === 'signal') {
					$sigDetail = 'signal:' . (int)$op['signal'];
					$addEdge(array(
						'from_npc_id' => $npcId,
						'to_npc_id' => (int)$op['to_npc_id'],
						'edge_kind' => 'signal',
						'trigger_kind' => $tk,
						'trigger_detail' => $sigDetail,
						'call_kind' => '',
						'x' => null, 'y' => null, 'z' => null, 'heading' => null,
						'confidence' => 'literal',
						'line_no' => $op['line_no'],
						'script_file' => $rel,
					));
					if ($depth < $maxDepth) {
						$work[] = array(
							'npc_id' => (int)$op['to_npc_id'],
							'event' => 'signal',
							'detail' => (string)(int)$op['signal'],
							'depth' => $depth + 1,
							'trigger_kind' => 'signal',
							'trigger_detail' => $sigDetail,
						);
					}
				} elseif ($op['op'] === 'timer_set') {
					$addEdge(array(
						'from_npc_id' => $npcId,
						'to_npc_id' => $npcId,
						'edge_kind' => 'timer_set',
						'trigger_kind' => $tk,
						'trigger_detail' => 'timer:' . $op['timer'],
						'call_kind' => '',
						'x' => null, 'y' => null, 'z' => null, 'heading' => null,
						'confidence' => 'literal',
						'line_no' => $op['line_no'],
						'script_file' => $rel,
					));
					if ($depth < $maxDepth) {
						$work[] = array(
							'npc_id' => $npcId,
							'event' => 'timer',
							'detail' => $op['timer'],
							'depth' => $depth + 1,
							'trigger_kind' => 'timer',
							'trigger_detail' => 'timer:' . $op['timer'],
						);
						// Governor often owns wave timers even if set_timer is on self
						if ($governorId !== null && $governorId !== $npcId) {
							$work[] = array(
								'npc_id' => $governorId,
								'event' => 'timer',
								'detail' => $op['timer'],
								'depth' => $depth + 1,
								'trigger_kind' => 'timer',
								'trigger_detail' => 'timer:' . $op['timer'],
							);
						}
					}
				} elseif ($op['op'] === 'spawn') {
					$toId = (int)$op['to_npc_id'];
					$x = $op['x']; $y = $op['y']; $z = $op['z']; $h = $op['heading'];
					if (($x === null || $y === null) && isset($rootedMap[$toId])) {
						$x = $rootedMap[$toId]['x'];
						$y = $rootedMap[$toId]['y'];
						$z = $rootedMap[$toId]['z'];
						$h = $rootedMap[$toId]['heading'];
					}
					$addEdge(array(
						'from_npc_id' => $npcId,
						'to_npc_id' => $toId,
						'edge_kind' => $op['call_kind'],
						'trigger_kind' => $tk,
						'trigger_detail' => $td,
						'call_kind' => $op['call_kind'],
						'x' => $x, 'y' => $y, 'z' => $z, 'heading' => $h,
						'confidence' => $op['confidence'],
						'line_no' => $op['line_no'],
						'script_file' => $rel,
					));
					if (!isset($members[$toId])) {
						if ($op['confidence'] === 'table_field' || $op['confidence'] === 'choose_random') {
							$members[$toId] = 'wave_type';
						} else {
							$members[$toId] = ($tk === 'signal') ? 'rooted' : 'member';
						}
					}
					if ($depth < $maxDepth && isset($eventsByNpc[$toId])) {
						foreach (array('spawn', 'timer', 'death', 'trade', 'signal') as $nev) {
							if (isset($eventsByNpc[$toId][$nev])) {
								$work[] = array(
									'npc_id' => $toId,
									'event' => $nev,
									'detail' => '',
									'depth' => $depth + 1,
									'trigger_kind' => $nev === 'death' ? 'death' : $nev,
									'trigger_detail' => $nev,
								);
							}
						}
					}
				} elseif ($op['op'] === 'spawn_condition') {
					$addEdge(array(
						'from_npc_id' => $npcId,
						'to_npc_id' => null,
						'edge_kind' => 'spawn_condition',
						'trigger_kind' => $tk,
						'trigger_detail' => 'condition:' . $op['condition_id'] . '=' . $op['value'],
						'call_kind' => '',
						'x' => null, 'y' => null, 'z' => null, 'heading' => null,
						'confidence' => 'literal',
						'line_no' => $op['line_no'],
						'script_file' => $rel,
					));
				} elseif ($op['op'] === 'depop_all') {
					$addEdge(array(
						'from_npc_id' => $npcId,
						'to_npc_id' => (int)$op['to_npc_id'],
						'edge_kind' => 'depop_all',
						'trigger_kind' => $tk,
						'trigger_detail' => $td,
						'call_kind' => '',
						'x' => null, 'y' => null, 'z' => null, 'heading' => null,
						'confidence' => 'literal',
						'line_no' => $op['line_no'],
						'script_file' => $rel,
					));
				} elseif ($op['op'] === 'spawn_dynamic' || $op['op'] === 'helper_call') {
					// Expand helper bodies up to 3 hops for spawn/wave harvest
					if ($op['op'] === 'helper_call') {
						$fname = $op['name'];
						$argStr = isset($op['args']) ? $op['args'] : '';
						$hk = $npcId . '|' . $fname . '|' . $argStr . '|' . $depth;
						if (isset($helperExpanded[$hk]) || $depth > 3) {
							continue;
						}
						$helperExpanded[$hk] = true;
						$fnRe = '/\bfunction\s+' . preg_quote($fname, '/') . '\s*\(/i';
						if (preg_match($fnRe, $masked, $fm, PREG_OFFSET_CAPTURE)) {
							$bodyInfo = extract_lua_function_body_at($masked, $fm[0][1]);
							if ($bodyInfo !== null) {
								$bound = $locals;
								if ($argStr !== '' && function_exists('extract_lua_param_names') && function_exists('resolve_lua_int_token')) {
									$params = extract_lua_param_names($masked, $bodyInfo[3], $bodyInfo[4]);
									$argParts = preg_split('/\s*,\s*/', $argStr);
									if ($argParts === false) {
										$argParts = array();
									}
									for ($pi = 0; $pi < count($params); $pi++) {
										if ($params[$pi] === null || !isset($argParts[$pi])) {
											continue;
										}
										$v = resolve_lua_int_token($argParts[$pi], $locals);
										if ($v !== null) {
											$bound[$params[$pi]] = $v;
										}
									}
								}
								$helperOps = extract_control_ops_from_body($bodyInfo[0], $bound, $rel, lua_offset_to_line($masked, $bodyInfo[1]) - 1, $flatArrays, $tupleTables);
								$hasDynamic = false;
								foreach ($helperOps as $hop) {
									if ($hop['op'] === 'spawn') {
										$fromForSpawn = $npcId;
										// Death→spawn via helper: attribute to the dying NPC, not governor.
										if ($tk !== 'death' && $tk !== 'death_complete' && $governorId !== null) {
											$fromForSpawn = $governorId;
										}
										$toId = (int)$hop['to_npc_id'];
										$addEdge(array(
											'from_npc_id' => $fromForSpawn,
											'to_npc_id' => $toId,
											'edge_kind' => $hop['call_kind'],
											'trigger_kind' => $tk,
											'trigger_detail' => $td,
											'call_kind' => $hop['call_kind'],
											'x' => $hop['x'], 'y' => $hop['y'], 'z' => $hop['z'], 'heading' => $hop['heading'],
											'confidence' => $hop['confidence'],
											'line_no' => $op['line_no'],
											'script_file' => $rel,
										));
										if (!isset($members[$toId])) {
											if ($hop['confidence'] === 'table_field' || $hop['confidence'] === 'choose_random') {
												$members[$toId] = 'wave_type';
											} else {
												$members[$toId] = ($tk === 'signal') ? 'rooted' : 'member';
											}
										}
									} elseif ($hop['op'] === 'spawn_dynamic') {
										$hasDynamic = true;
									}
								}
								if ($hasDynamic || preg_match('/\bSpawnWave\b|\bSPAWNS\b|\bWAVES\b/i', $bodyInfo[0])) {
									$waveHarvested = true;
								}
							}
						}
					} else {
						$waveHarvested = true;
					}
				}
			}

			// Death with only signal → informational hint
			if (($ev === 'death' || $ev === 'death_complete') && is_array($hints)) {
				$hasSpawn = false;
				$hasSignal = false;
				foreach ($ops as $op) {
					if ($op['op'] === 'spawn') {
						$hasSpawn = true;
					}
					if ($op['op'] === 'signal') {
						$hasSignal = true;
					}
				}
				if ($hasSignal && !$hasSpawn) {
					$hints[] = array(
						'kind' => 'signal_only_death',
						'line_no' => $entry['line_offset'] + 1,
						'script_file' => $rel,
						'detail' => 'npc:' . $npcId,
					);
				}
			}
		}
	}

	// Emit wave candidates when timer/wave path was reached
	if ($waveHarvested || true) {
		// Always attach wave pool candidates when SPAWNS/WAVES tables exist and
		// we have a governor (encounter file with wave tables).
		$fromId = $governorId !== null ? $governorId : 0;
		$hasTimerEdge = false;
		foreach ($edges as $e) {
			if ($e['trigger_kind'] === 'timer' || $e['edge_kind'] === 'timer_set') {
				$hasTimerEdge = true;
				break;
			}
		}
		if ($hasTimerEdge || $waveHarvested) {
			foreach ($waveCandidates as $c) {
				$addEdge(array(
					'from_npc_id' => $fromId > 0 ? $fromId : null,
					'to_npc_id' => (int)$c['npc_id'],
					'edge_kind' => 'spawn2',
					'trigger_kind' => 'timer',
					'trigger_detail' => 'timer:wave',
					'call_kind' => 'spawn2',
					'x' => $c['x'], 'y' => $c['y'], 'z' => $c['z'], 'heading' => $c['heading'],
					'confidence' => $c['confidence'],
					'line_no' => 0,
					'script_file' => $rel,
					'pool' => $c['pool'],
				));
				if (!isset($members[(int)$c['npc_id']])) {
					$members[(int)$c['npc_id']] = 'wave_type';
				}
			}
		}
	}

	$memberList = array();
	foreach ($members as $npcId => $role) {
		$memberList[] = array(
			'npc_id' => (int)$npcId,
			'role' => $role,
		);
	}

	return array(
		'encounter_key' => $encKey,
		'display_name' => encounter_display_name($encKey),
		'script_file' => $rel,
		'members' => $memberList,
		'script_edges' => $edges,
	);
}
