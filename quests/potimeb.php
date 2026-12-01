<?php
/**
 * Plane of Time B full raid progression guide.
 * Structured content from quests/manual_potimeb.php (mirrors potimeb Phase*.lua).
 */
include('../includes/constantes.php');
include('../includes/config.php');
include('../includes/functions.php');
include('../includes/mysql.php');
include('../includes/quest_helpers.php');

if (empty($AllowQuestsNPC)) {
	$Title = "Quests";
	include('../includes/headers.php');
	print "<div class='container quests'><p>Quest browsing is disabled.</p></div></div>";
	include('../includes/footers.php');
	exit;
}

$Title = "Plane of Time B — Raid guide";
include('../includes/headers.php');

print "<div class='container quests quest-potimeb-page'>";
print "<p class='quest-breadcrumb'><a href=\"{$root_url}quests/zones.php\">Quests</a>";
print " · <a href=\"{$root_url}zone.php?name=potimea\">Plane of Time A</a>";
print " · <a href=\"{$root_url}zone.php?name=potimeb\">Plane of Time B</a>";
print " · <a href=\"{$root_url}quests/zones.php?aZone=potimeb\">Quest NPCs</a></p>";
print "<h2>Plane of Time B</h2>";
print "<p class='quest-note'>Walkthrough from TAKP quest Lua (phase controllers and <code>encounters/Phase*.lua</code>). Opaque signal/HP state is documented here; AllaClone does not invent death→spawn edges the extractor cannot prove.</p>";

$encounterLinks = array();
if (quest_encounter_tables_ready($db)) {
	global $tbquestencounter;
	$eres = mysqli_query($db, "SELECT id, script_file FROM $tbquestencounter
		WHERE zone_short='potimeb' ORDER BY display_name, encounter_key");
	while ($eres && ($er = mysqli_fetch_assoc($eres))) {
		$sf = isset($er['script_file']) ? str_replace('\\', '/', $er['script_file']) : '';
		if (preg_match('#(?:^|/)encounters/(Phase[1-6]\w*)\.lua$#i', $sf, $m)) {
			$key = strtolower($m[1]);
			$encounterLinks[$key] = $root_url . 'quests/zones.php?aZone=potimeb#encounter-' . (int)$er['id'];
		}
	}
	if ($eres) {
		mysqli_free_result($eres);
	}
}

quest_print_potimeb_guide($db, array(
	'root_url' => $root_url,
	'encounter_links' => $encounterLinks,
));

print "</div></div>";
include('../includes/footers.php');
