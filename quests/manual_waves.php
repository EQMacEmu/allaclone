<?php
/**
 * Wave schedule overlays for encounters whose cadence is a scripted per-wave
 * table (the generic timer pass would only list the individual set_timer values).
 *
 * greatdivide/encounters/Ring10.lua: WarTimer re-arms "StartWave" with a delay that
 * depends on the wave number (1..19). The delay set during wave N is the gap before wave N+1.
 */
function apply_manual_wave_overlays(&$parsed, $rel) {
	$norm = str_replace('\\', '/', $rel);
	if (!preg_match('#(?:^|/)encounters/Ring10\.lua$#i', $norm)) {
		return false;
	}
	if (empty($parsed['encounter'])) {
		return false;
	}
	$mk = function ($kind, $ms, $note) use ($norm) {
		return array(
			'kind' => $kind,
			'timer_name' => 'StartWave',
			'after_timer' => '',
			'min_ms' => $ms,
			'max_ms' => $ms,
			'count_min' => null,
			'count_max' => null,
			'pool_points' => null,
			'note' => $note,
			'source' => 'manual',
			'script_file' => $norm,
			'line_no' => 0,
		);
	};
	$parsed['encounter_waves'] = array(
		$mk('delay', 125000, 'First wave 2:05 after the event starts'),
		$mk('interval', 190000, 'After waves 1-6: next wave in 3:10'),
		$mk('interval', 10000, 'After wave 7: wave 8 follows in 0:10'),
		$mk('interval', 520000, 'After wave 8: next wave in 8:40'),
		$mk('interval', 285000, 'After waves 9-12: next wave in 4:45'),
		$mk('interval', 255000, 'After wave 13: next wave in 4:15'),
		$mk('interval', 685000, 'After wave 14: next wave in 11:25'),
		$mk('interval', 320000, 'After waves 15-19: next wave in 5:20 (19 waves total)'),
	);
	return true;
}
