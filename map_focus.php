<?php
/**
 * JSON map focus payload for in-page cycling (spawns + paths + nearby).
 * GET: npc_id, zone, optional paths=all, optional quest=1
 */
include('./includes/constantes.php');
include('./includes/config.php');
include($includes_dir . 'functions.php');
include($includes_dir . 'mysql.php');
// Quest helpers are optional: focus cycling works without them; quest spawn URLs soft-gate.
if (is_file($includes_dir . 'quest_helpers.php')) {
	include($includes_dir . 'quest_helpers.php');
}
include($includes_dir . 'map_helpers.php');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$npc_id = isset($_GET['npc_id']) ? (int)$_GET['npc_id'] : 0;
$zone = isset($_GET['zone']) ? preg_replace('/[^a-zA-Z0-9_]/', '', (string)$_GET['zone']) : '';
$all_paths = (isset($_GET['paths']) && $_GET['paths'] === 'all');
$prefer_quest = !empty($_GET['quest']);

$payload = build_npc_map_focus_payload($npc_id, $zone, $all_paths, $prefer_quest);
if (empty($payload['ok'])) {
	http_response_code(404);
}
echo json_encode($payload);
