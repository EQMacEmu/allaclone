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
 * Scan preceding lines in a function body for simple local-variable aliases to
 * tuple-row columns:
 *   - row_col:   mobx = t2[2]             => row_col['mobx'] = {row_var:'t2', col:2}
 *   - table_col: namedType = WAVES[r][1]  => table_col['namedType'] = {table:'WAVES', col:1}
 */
function resolve_body_var_row_aliases($lines, $upToIdx) {
	$rowCol = array();
	$tableCol = array();
	for ($j = 0; $j < $upToIdx; $j++) {
		$ln = $lines[$j];
		if (preg_match('/(?:^|[^A-Za-z0-9_])(?:local\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*([A-Za-z_][A-Za-z0-9_]*)\s*\[\s*[^\[\]]+\s*\]\s*\[\s*(\d+)\s*\]/', $ln, $tm)) {
			$tableCol[$tm[1]] = array('table' => $tm[2], 'col' => (int)$tm[3]);
		} elseif (preg_match('/(?:^|[^A-Za-z0-9_])(?:local\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*([A-Za-z_][A-Za-z0-9_]*)\s*\[\s*(\d+)\s*\]/', $ln, $rm)) {
			$rowCol[$rm[1]] = array('row_var' => $rm[2], 'col' => (int)$rm[3]);
		}
	}
	return array('row_col' => $rowCol, 'table_col' => $tableCol);
}

/**
 * Resolve a spawn2 coordinate expression (literal number, var[col], aliased local var, or RECORD.field).
 */
function resolve_spawn_coord_expr($expr, $varName, $row, $varAliases = array(), $tableName = '', $namedRecords = array()) {
	$expr = trim((string)$expr);
	if ($expr === '') {
		return null;
	}
	// Strip simple trailing arithmetic like "+ 5" or "* 0.7" on a field/col expression
	$addOffset = 0.0;
	if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*|\[\s*\d+\s*\])?)\s*([+-])\s*(\d+(?:\.\d+)?)$/', $expr, $om)) {
		$expr = trim($om[1]);
		$addOffset = ($om[2] === '-' ? -1.0 : 1.0) * (float)$om[3];
	} elseif (preg_match('/^([A-Za-z_][A-Za-z0-9_]*\[\s*\d+\s*\])\s*\*\s*(\d+(?:\.\d+)?)$/', $expr, $mm)) {
		$base = resolve_spawn_coord_expr($mm[1], $varName, $row, $varAliases, $tableName, $namedRecords);
		return $base !== null ? $base * (float)$mm[2] : null;
	}
	if (preg_match('/^-?\d+(?:\.\d+)?$/', $expr)) {
		return (float)$expr + $addOffset;
	}
	if ($varName !== '' && is_array($row)
		&& preg_match('/^' . preg_quote($varName, '/') . '\s*\[\s*(\d+)\s*\]$/', $expr, $cm)) {
		$c = (int)$cm[1];
		if (isset($row[$c]) && (is_int($row[$c]) || is_float($row[$c]))) {
			return (float)$row[$c] + $addOffset;
		}
	}
	if (is_array($row) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $expr)) {
		if ($varName !== '' && isset($varAliases['row_col'][$expr])
			&& $varAliases['row_col'][$expr]['row_var'] === $varName) {
			$c = (int)$varAliases['row_col'][$expr]['col'];
			if (isset($row[$c]) && (is_int($row[$c]) || is_float($row[$c]))) {
				return (float)$row[$c] + $addOffset;
			}
		}
		if ($tableName !== '' && isset($varAliases['table_col'][$expr])
			&& $varAliases['table_col'][$expr]['table'] === $tableName) {
			$c = (int)$varAliases['table_col'][$expr]['col'];
			if (isset($row[$c]) && (is_int($row[$c]) || is_float($row[$c]))) {
				return (float)$row[$c] + $addOffset;
			}
		}
	}
	if (is_array($namedRecords) && preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\.([A-Za-z_][A-Za-z0-9_]*)$/', $expr, $fm)) {
		$rec = $fm[1];
		$fld = strtolower($fm[2]);
		if (isset($namedRecords[$rec][$fld]) && (is_int($namedRecords[$rec][$fld]) || is_float($namedRecords[$rec][$fld]))) {
			return (float)$namedRecords[$rec][$fld] + $addOffset;
		}
	}
	return null;
}

/**
 * Helper: find if an expression references a coord-only loop var `coords[idx]` and return
 * array($coordVar, $rows) if $coordVar traces to a tuple table in the body.
 */
function resolve_coord_loop_for_expr($lines, $upToIdx, $expr, $tupleTables) {
	if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*\[\s*\d+\s*\]$/', trim((string)$expr), $cm)) {
		$cvar = $cm[1];
		$rows = resolve_body_table_rows_for_var($lines, $upToIdx, $cvar, $tupleTables);
		if ($rows !== null && count($rows) > 0) {
			return array($cvar, $rows);
		}
	}
	return null;
}

/**
 * Trace `for typVar, tabVar in pairs(TBL...)` + inner `for _, rowVar in ipairs(tabVar)`
 * for keyed nested spawn tables (e.g. Fennin.lua).
 * Returns array($entries, $rowVar) or null.
 */
function resolve_keyed_spawn_loop($lines, $upToIdx, $npcVar, $keyedTables) {
	if (!is_array($keyedTables) || count($keyedTables) === 0) {
		return null;
	}
	$qNpc = preg_quote($npcVar, '/');
	for ($j = $upToIdx - 1; $j >= 0; $j--) {
		$ln = $lines[$j];
		if (preg_match('/\bfor\s+' . $qNpc . '\s*,\s*([A-Za-z_][A-Za-z0-9_]*)\s+in\s+i?pairs\s*\(\s*([A-Za-z_][A-Za-z0-9_]*)/i', $ln, $fm)) {
			$tabVar = $fm[1];
			$tblName = $fm[2];
			if (!isset($keyedTables[$tblName])) {
				continue;
			}
			// Find inner loop variable `for _, l in ipairs(tabVar)` between $j and $upToIdx
			$rowVar = '';
			$qTab = preg_quote($tabVar, '/');
			for ($k = $j + 1; $k < $upToIdx; $k++) {
				if (preg_match('/\bfor\s+[A-Za-z_][A-Za-z0-9_]*\s*,\s*([A-Za-z_][A-Za-z0-9_]*)\s+in\s+i?pairs\s*\(\s*' . $qTab . '\s*\)/i', $lines[$k], $im)) {
					$rowVar = $im[1];
					break;
				}
			}
			if ($rowVar !== '') {
				return array($keyedTables[$tblName], $rowVar);
			}
		}
	}
	return null;
}

/**
 * Trace Grimling-style paired wave/spawn loops:
 *   npc = WAVES[wave][i]
 *   spawn = WAVES[wave][i+1]
 *   eq.spawn2(npc, SPAWNS[spawn].grid, 0, SPAWNS[spawn].x, SPAWNS[spawn].y, SPAWNS[spawn].z, 0)
 * Returns list of array('npc_id' => int, 'x' => float, 'y' => float, 'z' => float) or null.
 */
function resolve_paired_wave_named_spawns($lines, $upToIdx, $npcVar, $xExpr, $tupleTables, $indexedRecords) {
	if (!is_array($tupleTables) || !is_array($indexedRecords) || count($indexedRecords) === 0) {
		return null;
	}
	if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*\[\s*([A-Za-z_][A-Za-z0-9_]*)\s*\]\.x$/i', trim((string)$xExpr), $xm)) {
		return null;
	}
	$spawnsTbl = $xm[1];
	$spawnIdxVar = $xm[2];
	if (!isset($indexedRecords[$spawnsTbl])) {
		return null;
	}
	$wavesTbl = null;
	$qNpc = preg_quote($npcVar, '/');
	$qSp = preg_quote($spawnIdxVar, '/');
	$hasPairIdx = false;
	for ($j = $upToIdx - 1; $j >= 0; $j--) {
		$ln = $lines[$j];
		if ($wavesTbl === null && preg_match('/(?:^|[^A-Za-z0-9_])(?:local\s+)?' . $qNpc . '\s*=\s*([A-Za-z_][A-Za-z0-9_]*)\s*\[[^\]]+\]\s*\[[^\]]+\]/', $ln, $nm)) {
			$wavesTbl = $nm[1];
		}
		if (preg_match('/(?:^|[^A-Za-z0-9_])(?:local\s+)?' . $qSp . '\s*=\s*([A-Za-z_][A-Za-z0-9_]*)\s*\[[^\]]+\]\s*\[\s*[A-Za-z_][A-Za-z0-9_]*\s*\+\s*1\s*\]/', $ln)) {
			$hasPairIdx = true;
		}
	}
	if ($wavesTbl === null || !$hasPairIdx || !isset($tupleTables[$wavesTbl]['rows'])) {
		return null;
	}
	$out = array();
	foreach ($tupleTables[$wavesTbl]['rows'] as $row) {
		$len = count($row);
		for ($c = 1; $c + 1 <= $len; $c += 2) {
			if (!isset($row[$c]) || !isset($row[$c + 1])) {
				continue;
			}
			$nid = (int)$row[$c];
			$sidx = (int)$row[$c + 1];
			if ($nid >= 1000 && isset($indexedRecords[$spawnsTbl][$sidx])) {
				$rec = $indexedRecords[$spawnsTbl][$sidx];
				$out[] = array(
					'npc_id' => $nid,
					'x' => (float)$rec['x'],
					'y' => (float)$rec['y'],
					'z' => isset($rec['z']) ? (float)$rec['z'] : 0.0,
				);
			}
		}
	}
	return count($out) > 0 ? $out : null;
}

/**
 * Scan a function body for control-flow ops (signal, timer, spawn, spawn_condition, depop_all).
 */
function extract_control_ops_from_body($bodyText, $locals, $rel, $lineOffset, $flatArrays = array(), $tupleTables = array(), $extraTables = array()) {
	$namedRecords = isset($extraTables['named']) ? $extraTables['named'] : array();
	$indexedRecords = isset($extraTables['indexed']) ? $extraTables['indexed'] : array();
	$keyedTables = isset($extraTables['keyed']) ? $extraTables['keyed'] : array();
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

		// Direct spawn2/unique_spawn with resolvable NPC id (literal, const, ChooseRandom, array[math.random],
		// tuple-row var[col], keyed nested tables, named-field coord records, or coord-only loops).
		if (preg_match('/\b(?:eq\.|quest::)(spawn2|unique_spawn)\s*\(/i', $line, $spHdr, PREG_OFFSET_CAPTURE)) {
			$callKind = strtolower($spHdr[1][0]);
			$parenPos = $spHdr[0][1] + strlen($spHdr[0][0]) - 1;
			$callArgs = array();
			if (function_exists('lua_split_top_level_args')) {
				// Extract balanced (...) starting at $parenPos
				$depth = 0;
				$endPos = null;
				$lenLine = strlen($line);
				for ($p = $parenPos; $p < $lenLine; $p++) {
					$ch = $line[$p];
					if ($ch === '(') {
						$depth++;
					} elseif ($ch === ')') {
						$depth--;
						if ($depth === 0) {
							$endPos = $p;
							break;
						}
					}
				}
				if ($endPos !== null) {
					$callArgs = lua_split_top_level_args(substr($line, $parenPos + 1, $endPos - $parenPos - 1));
				}
			}
			$npcArg = isset($callArgs[0]) ? trim($callArgs[0]) : '';
			$xExpr = isset($callArgs[3]) ? trim($callArgs[3]) : '';
			$yExpr = isset($callArgs[4]) ? trim($callArgs[4]) : '';
			$zExpr = isset($callArgs[5]) ? trim($callArgs[5]) : '';
			$hExpr = isset($callArgs[6]) ? trim($callArgs[6]) : '';
			$varAliases = resolve_body_var_row_aliases($lines, $i);

			if (preg_match('/^(?:eq\.)?ChooseRandom\s*\(\s*([^)]*)\s*\)$/i', $npcArg, $crm)) {
				$ids = resolve_choose_random_npc_ids($crm[1], $locals, $flatArrays);
				if ($ids !== null) {
					$coordLoop = resolve_coord_loop_for_expr($lines, $i, $xExpr, $tupleTables);
					if ($coordLoop !== null) {
						list($cvar, $crows) = $coordLoop;
						foreach ($ids as $spawnedId) {
							foreach ($crows as $crow) {
								$x = resolve_spawn_coord_expr($xExpr, $cvar, $crow, $varAliases, '', $namedRecords);
								$y = resolve_spawn_coord_expr($yExpr, $cvar, $crow, $varAliases, '', $namedRecords);
								$z = resolve_spawn_coord_expr($zExpr, $cvar, $crow, $varAliases, '', $namedRecords);
								$h = resolve_spawn_coord_expr($hExpr, $cvar, $crow, $varAliases, '', $namedRecords);
								$ops[] = array(
									'op' => 'spawn',
									'call_kind' => $callKind,
									'to_npc_id' => (int)$spawnedId,
									'x' => $x, 'y' => $y, 'z' => $z, 'heading' => $h,
									'confidence' => 'choose_random',
									'line_no' => $lineNo,
									'script_file' => $rel,
								);
							}
						}
					} else {
						$x = resolve_spawn_coord_expr($xExpr, '', null, $varAliases, '', $namedRecords);
						$y = resolve_spawn_coord_expr($yExpr, '', null, $varAliases, '', $namedRecords);
						$z = resolve_spawn_coord_expr($zExpr, '', null, $varAliases, '', $namedRecords);
						$h = resolve_spawn_coord_expr($hExpr, '', null, $varAliases, '', $namedRecords);
						foreach ($ids as $spawnedId) {
							$ops[] = array(
								'op' => 'spawn',
								'call_kind' => $callKind,
								'to_npc_id' => (int)$spawnedId,
								'x' => $x, 'y' => $y, 'z' => $z, 'heading' => $h,
								'confidence' => 'choose_random',
								'line_no' => $lineNo,
								'script_file' => $rel,
							);
						}
					}
				}
			} elseif (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*\[\s*math\.random\s*\([^)]*\)\s*\]$/i', $npcArg, $mrm)) {
				$arrName = $mrm[1];
				if (isset($flatArrays[$arrName]) && count($flatArrays[$arrName]) > 0) {
					$x = resolve_spawn_coord_expr($xExpr, '', null, $varAliases, '', $namedRecords);
					$y = resolve_spawn_coord_expr($yExpr, '', null, $varAliases, '', $namedRecords);
					$z = resolve_spawn_coord_expr($zExpr, '', null, $varAliases, '', $namedRecords);
					$h = resolve_spawn_coord_expr($hExpr, '', null, $varAliases, '', $namedRecords);
					foreach ($flatArrays[$arrName] as $spawnedId) {
						if ((int)$spawnedId > 0) {
							$ops[] = array(
								'op' => 'spawn',
								'call_kind' => $callKind,
								'to_npc_id' => (int)$spawnedId,
								'x' => $x, 'y' => $y, 'z' => $z, 'heading' => $h,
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
			} elseif (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*\[\s*(\d+)\s*\]$/', $npcArg, $tm)) {
				$varName = $tm[1];
				$colIdx = (int)$tm[2];
				$rows = resolve_body_table_rows_for_var($lines, $i, $varName, $tupleTables);
				if ($rows !== null && count($rows) > 0) {
					foreach ($rows as $ri => $row) {
						if (!isset($row[$colIdx]) || !is_int($row[$colIdx]) || $row[$colIdx] < 1000) {
							continue;
						}
						$x = resolve_spawn_coord_expr($xExpr, $varName, $row, $varAliases, '', $namedRecords);
						$y = resolve_spawn_coord_expr($yExpr, $varName, $row, $varAliases, '', $namedRecords);
						$z = resolve_spawn_coord_expr($zExpr, $varName, $row, $varAliases, '', $namedRecords);
						$h = resolve_spawn_coord_expr($hExpr, $varName, $row, $varAliases, '', $namedRecords);
						$confidence = 'table_field';
						if ($x !== null && $y !== null && $x == 0.0 && $y == 0.0) {
							// (0,0) sentinel: "spawn at the death location of the trigger NPC" when the
							// function forwards its x/y parameters (e.g. Crazed.lua StartEvent: mobx = x).
							if (preg_match('/\b' . preg_quote($xExpr, '/') . '\s*=\s*x\b/', $bodyText)) {
								$confidence = 'death_location';
							}
							$x = null; $y = null; $z = null; $h = null;
						}
						$ops[] = array(
							'op' => 'spawn',
							'call_kind' => $callKind,
							'to_npc_id' => (int)$row[$colIdx],
							'x' => $x, 'y' => $y, 'z' => $z, 'heading' => $h,
							'confidence' => $confidence,
							'row_key' => $varName . '#' . $ri,
							'line_no' => $lineNo,
							'script_file' => $rel,
						);
					}
				} elseif (isset($flatArrays[$varName][$colIdx - 1]) && (int)$flatArrays[$varName][$colIdx - 1] > 0) {
					$x = resolve_spawn_coord_expr($xExpr, '', null, $varAliases, '', $namedRecords);
					$y = resolve_spawn_coord_expr($yExpr, '', null, $varAliases, '', $namedRecords);
					$z = resolve_spawn_coord_expr($zExpr, '', null, $varAliases, '', $namedRecords);
					$h = resolve_spawn_coord_expr($hExpr, '', null, $varAliases, '', $namedRecords);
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
			} elseif (preg_match('/^([A-Za-z_][A-Za-z0-9_]*|\d+)$/', $npcArg)) {
				$spawnedId = resolve_lua_int_token($npcArg, $locals);
				if ($spawnedId !== null && $spawnedId > 0) {
					$confidence = ctype_digit($npcArg) ? 'literal' : 'local_const';
					$coordLoop = resolve_coord_loop_for_expr($lines, $i, $xExpr, $tupleTables);
					if ($coordLoop !== null) {
						list($cvar, $crows) = $coordLoop;
						foreach ($crows as $crow) {
							$x = resolve_spawn_coord_expr($xExpr, $cvar, $crow, $varAliases, '', $namedRecords);
							$y = resolve_spawn_coord_expr($yExpr, $cvar, $crow, $varAliases, '', $namedRecords);
							$z = resolve_spawn_coord_expr($zExpr, $cvar, $crow, $varAliases, '', $namedRecords);
							$h = resolve_spawn_coord_expr($hExpr, $cvar, $crow, $varAliases, '', $namedRecords);
							$ops[] = array(
								'op' => 'spawn',
								'call_kind' => $callKind,
								'to_npc_id' => (int)$spawnedId,
								'x' => $x, 'y' => $y, 'z' => $z, 'heading' => $h,
								'confidence' => $confidence,
								'line_no' => $lineNo,
								'script_file' => $rel,
							);
						}
					} else {
						$x = resolve_spawn_coord_expr($xExpr, '', null, $varAliases, '', $namedRecords);
						$y = resolve_spawn_coord_expr($yExpr, '', null, $varAliases, '', $namedRecords);
						$z = resolve_spawn_coord_expr($zExpr, '', null, $varAliases, '', $namedRecords);
						$h = resolve_spawn_coord_expr($hExpr, '', null, $varAliases, '', $namedRecords);
						$ops[] = array(
							'op' => 'spawn',
							'call_kind' => $callKind,
							'to_npc_id' => (int)$spawnedId,
							'x' => $x, 'y' => $y, 'z' => $z, 'heading' => $h,
							'confidence' => $confidence,
							'line_no' => $lineNo,
							'script_file' => $rel,
						);
					}
				} elseif (isset($varAliases['table_col'][$npcArg])
					&& isset($tupleTables[$varAliases['table_col'][$npcArg]['table']]['rows'])) {
					// e.g. Xegony.lua: local namedType = WAVES[roll][1]; local x = WAVES[roll][3]; ...
					$tblName = $varAliases['table_col'][$npcArg]['table'];
					$colIdx = (int)$varAliases['table_col'][$npcArg]['col'];
					foreach ($tupleTables[$tblName]['rows'] as $row) {
						if (!isset($row[$colIdx]) || !is_int($row[$colIdx]) || $row[$colIdx] < 1000) {
							continue;
						}
						$x = resolve_spawn_coord_expr($xExpr, '', $row, $varAliases, $tblName, $namedRecords);
						$y = resolve_spawn_coord_expr($yExpr, '', $row, $varAliases, $tblName, $namedRecords);
						$z = resolve_spawn_coord_expr($zExpr, '', $row, $varAliases, $tblName, $namedRecords);
						$h = resolve_spawn_coord_expr($hExpr, '', $row, $varAliases, $tblName, $namedRecords);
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
				} elseif (($keyedLoop = resolve_keyed_spawn_loop($lines, $i, $npcArg, $keyedTables)) !== null) {
					// e.g. Fennin.lua: for typ, tab in pairs(SPAWNS[phase]) do for _, l in ipairs(tab) do eq.spawn2(typ, 0, 0, l[2], l[1], l[3], ...)
					list($kEntries, $kRowVar) = $keyedLoop;
					foreach ($kEntries as $ke) {
						$row = $ke['row'];
						$x = resolve_spawn_coord_expr($xExpr, $kRowVar, $row, $varAliases, '', $namedRecords);
						$y = resolve_spawn_coord_expr($yExpr, $kRowVar, $row, $varAliases, '', $namedRecords);
						$z = resolve_spawn_coord_expr($zExpr, $kRowVar, $row, $varAliases, '', $namedRecords);
						$h = resolve_spawn_coord_expr($hExpr, $kRowVar, $row, $varAliases, '', $namedRecords);
						$ops[] = array(
							'op' => 'spawn',
							'call_kind' => $callKind,
							'to_npc_id' => (int)$ke['npc_id'],
							'x' => $x, 'y' => $y, 'z' => $z, 'heading' => $h,
							'confidence' => 'table_field',
							'line_no' => $lineNo,
							'script_file' => $rel,
						);
					}
				} elseif (($pairedSpawns = resolve_paired_wave_named_spawns($lines, $i, $npcArg, $xExpr, $tupleTables, $indexedRecords)) !== null) {
					// e.g. Grimling Necin/Vadrel/Husman: npc = WAVES[wave][i]; spawn = WAVES[wave][i+1]; eq.spawn2(npc, ..., SPAWNS[spawn].x, ...)
					foreach ($pairedSpawns as $ps) {
						$ops[] = array(
							'op' => 'spawn',
							'call_kind' => $callKind,
							'to_npc_id' => (int)$ps['npc_id'],
							'x' => $ps['x'], 'y' => $ps['y'], 'z' => $ps['z'], 'heading' => 0.0,
							'confidence' => 'table_field',
							'line_no' => $lineNo,
							'script_file' => $rel,
						);
					}
				} else {
					// Variable NPC (e.g. spawnType) — mark for table harvest
					$ops[] = array(
						'op' => 'spawn_dynamic',
						'call_kind' => $callKind,
						'var' => $npcArg,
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
	$coordPart = '';
	if (($edge['edge_kind'] === 'spawn2' || $edge['edge_kind'] === 'unique_spawn')
		&& isset($edge['x']) && $edge['x'] !== null && isset($edge['y']) && $edge['y'] !== null) {
		$coordPart = round((float)$edge['x'], 1) . ',' . round((float)$edge['y'], 1);
	}
	return implode('|', array(
		(string)$edge['from_npc_id'],
		(string)$edge['to_npc_id'],
		$edge['edge_kind'],
		$edge['trigger_kind'],
		$edge['trigger_detail'],
		(string)$edge['line_no'],
		isset($edge['confidence']) ? $edge['confidence'] : '',
		$coordPart,
		isset($edge['row_key']) ? (string)$edge['row_key'] : '',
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
	$namedCoordInfo = function_exists('extract_lua_named_coord_records')
		? extract_lua_named_coord_records($masked)
		: array('single' => array(), 'indexed' => array());
	$keyedSpawnTables = function_exists('extract_lua_keyed_spawn_tables')
		? extract_lua_keyed_spawn_tables($masked, $locals)
		: array();
	$extraTables = array(
		'named' => $namedCoordInfo['single'],
		'indexed' => $namedCoordInfo['indexed'],
		'keyed' => $keyedSpawnTables,
	);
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
	$maxEdges = 400;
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
			$ops = extract_control_ops_from_body($body, $locals, $rel, $entry['line_offset'], $flatArrays, $tupleTables, $extraTables);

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
						'row_key' => isset($op['row_key']) ? $op['row_key'] : '',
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
								$helperOps = extract_control_ops_from_body($bodyInfo[0], $bound, $rel, lua_offset_to_line($masked, $bodyInfo[1]) - 1, $flatArrays, $tupleTables, $extraTables);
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
											'row_key' => isset($hop['row_key']) ? $hop['row_key'] : '',
											'line_no' => $op['line_no'],
											'script_file' => $rel,
										));
										if (!isset($members[$toId])) {
											if ($hop['confidence'] === 'table_field' || $hop['confidence'] === 'choose_random' || $hop['confidence'] === 'death_location') {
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

	// Null-coordinate spawn edges are kept as distinct rows (e.g. Crazed.lua (0,0) death_location sentinels).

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
