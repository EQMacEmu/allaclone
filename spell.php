<?php
include('./includes/constantes.php');
include('./includes/config.php');
include($includes_dir . 'mysql.php');
include($includes_dir . 'functions.php');
include($includes_dir . 'spell.inc.php');

$id = isset($_GET['id']) ? sql_int($_GET['id'], 0) : 0;
$level = isset($_GET['level']) ? sql_int($_GET['level'], 0) : 0;
if ($level < 0) {
	$level = 0;
} elseif ($level > 255) {
	$level = 255;
}
$spell = ($id > 0) ? getspell($id) : false;

if (!$spell || in_array($id, $hide_spell_id)) {
	header("Location: spells.php");
	exit();
}

include($includes_dir . 'headers.php');

function OutputClasses() {
	global $dbclasses, $spell;
	$parts = array();
	for ($i = 1; $i <= 15; $i++) {
		if (isset($dbclasses[$i], $spell["classes$i"]) && (int)$spell["classes$i"] > 0 && (int)$spell["classes$i"] < 255) {
			$parts[] = $dbclasses[$i] . " (" . (int)$spell["classes$i"] . ")";
		}
	}
	print !empty($parts) ? implode(", ", $parts) : "None";
}

function GetReagents() {
	global $spell, $tbitems;
	$string = array();
	for ($i = 1; $i <= 4; $i++) {
		$compId = (int)$spell["components" . $i];
		if ($compId > 0) {
			$itemName = GetFieldByQuery("Name", "SELECT Name FROM $tbitems WHERE id=" . $compId);
			$count = (int)$spell["component_counts" . $i];
			array_push($string, "<a data-item-id=\"$compId\" class=\"item-link\" style='display: inline; color: black; padding: 0;' href='item.php?id=$compId'>" . htmlspecialchars((string)$itemName, ENT_QUOTES, 'UTF-8') . "</a> (" . $count . ")");
		}
	}
	return $string;
}

function GetFocusReagents() {
	global $spell, $tbitems;
	$string = array();
	for ($i = 1; $i <= 4; $i++) {
		$itemId = isset($spell["NoexpendReagent" . $i]) ? (int)$spell["NoexpendReagent" . $i] : -1;
		if ($itemId > 0) {
			$itemName = GetFieldByQuery("Name", "SELECT Name FROM $tbitems WHERE id=" . $itemId);
			if ($itemName != "") {
				array_push($string, "<a data-item-id=\"$itemId\" class=\"item-link\" style='display: inline; color: black; padding: 0;' href='item.php?id=$itemId'>" . htmlspecialchars((string)$itemName, ENT_QUOTES, 'UTF-8') . "</a>");
			}
		}
	}
	return $string;
}

function OutputItems($type, $id) {
	global $db, $tbitems;
	$itemQuery = "SELECT $tbitems.id,$tbitems.name
		FROM $tbitems
		WHERE $tbitems.{$type}effect=$id
		ORDER BY $tbitems.name ASC";
	$result = mysqli_query($db, $itemQuery) or message_die('item.php', 'MYSQL_QUERY', $itemQuery, mysqli_error($db));

	$string = "None";
	if (mysqli_num_rows($result)) {
		$string = "<ol>";
		while ($row = mysqli_fetch_array($result)) {
			$itemId = (int)$row["id"];
			$string .= "<li><a data-item-id=\"$itemId\" class=\"item-link\" href=\"item.php?id=$itemId\">" . htmlspecialchars((string)$row["name"], ENT_QUOTES, 'UTF-8') . "</a></li>";
		}
		$string .= "</ol>";
	}

	return $string;
}

$minlvl = ($level > 0) ? $level : GetSpellMinLevel($spell, $ServerMaxLevel);
$caplvl = ($level > 0) ? $level : $ServerMaxLevel;
$durationText = FormatBuffDurationRange($spell, $minlvl, $caplvl, true);
$isBuff = ((int)$spell["buffdurationformula"] !== 0);

$recourseId = isset($spell["RecourseLink"]) ? (int)$spell["RecourseLink"] : 0;
$recourseName = ($recourseId > 0) ? GetFieldByQuery("name", "SELECT name FROM $tbspells WHERE id=$recourseId") : "";

$skillId = (int)$spell["skill"];
$skillName = isset($dbskills[$skillId]) ? $dbskills[$skillId] : "Unknown ($skillId)";

$resistId = (int)$spell["resisttype"];
$resistName = !empty($dbspellresists[$resistId]) ? $dbspellresists[$resistId] : "Unresistable";

$effectRows = array();
for ($n = 1; $n <= 12; $n++) {
	$desc = FormatSpellEffectText($spell, $n, false, $level);
	if ($desc !== null) {
		$effectRows[$n] = $desc;
	}
}
?>

<div class="container spell-details">
	<div class="spell-information">
		<dl class="spell-details">
			<dt class="spell-name">
				<?php
				if (file_exists(getcwd() . "/icons/{$spell['new_icon']}.gif")) {
					echo "<img id='spell-icon' src='{$icons_url}{$spell['new_icon']}.gif' alt='" . htmlspecialchars((string)$spell["name"], ENT_QUOTES, 'UTF-8') . "' />";
				}
				?>
				<strong><?= ($spell["name"]) ? htmlspecialchars((string)$spell['name'], ENT_QUOTES, 'UTF-8') : null ?></strong>
				<?php if ($isBuff) { ?>
					<span class="spell-stacking-nav">
						<a href="spell-stacking.php?id=<?= $id ?>">Stacking Info</a>
					</span>
				<?php } ?>
			</dt>
			<?php if ($level > 0) { ?>
				<dd><strong>Caster Level:</strong> Level <?= $level ?> (<a href="spell.php?id=<?= $id ?>">view full level range</a>)</dd>
			<?php } ?>
			<dd><strong>Classes:</strong> <?php OutputClasses(); ?></dd>
			<?php if ($spell['you_cast']) { ?>
				<dd><strong>When you cast:</strong> <?= htmlspecialchars((string)$spell["you_cast"], ENT_QUOTES, 'UTF-8') ?></dd>
			<?php } ?>
			<?php if ($spell['other_casts']) { ?>
				<dd><strong>When others cast:</strong> <?= htmlspecialchars((string)$spell["other_casts"], ENT_QUOTES, 'UTF-8') ?></dd>
			<?php } ?>
			<?php if ($spell['cast_on_you']) { ?>
				<dd><strong>When cast on you:</strong> <?= htmlspecialchars((string)$spell["cast_on_you"], ENT_QUOTES, 'UTF-8') ?></dd>
			<?php } ?>
			<?php if ($spell['cast_on_other']) { ?>
				<dd><strong>When cast on other:</strong> <?= "Target" . htmlspecialchars((string)$spell["cast_on_other"], ENT_QUOTES, 'UTF-8') ?></dd>
			<?php } ?>
			<?php if ($spell['spell_fades']) { ?>
				<dd><strong>When fading:</strong> <?= htmlspecialchars((string)$spell["spell_fades"], ENT_QUOTES, 'UTF-8') ?></dd>
			<?php } ?>
			<dd><strong>Mana Cost:</strong> <?= (int)$spell["mana"] ?></dd>
			<dd><strong>Spell Type:</strong> <?= ($spell["goodEffect"]) ? "Beneficial" : "Detrimental" ?></dd>
			<dd><strong>Skill:</strong> <?= htmlspecialchars((string)$skillName, ENT_QUOTES, 'UTF-8') ?></dd>
			<dd><strong>Cast Time:</strong> <?= number_format($spell["cast_time"] / 1000, 2) . " seconds" ?></dd>
			<dd><strong>Recovery Time:</strong> <?= number_format($spell["recovery_time"] / 1000, 2) . " seconds" ?></dd>
			<dd><strong>Recast Time:</strong> <?= number_format($spell["recast_time"] / 1000, 2) . " seconds" ?></dd>
			<dd><strong>Fizzle Adjust:</strong> <?= (int)$spell["basediff"] ?></dd>
			<?php if ($spell['aoerange']) { ?>
				<dd><strong>AoE Range:</strong> <?= (int)$spell['aoerange']; ?> units</dd>
			<?php } ?>
			<?php if ($spell['pushback']) { ?>
				<dd><strong>Pushback:</strong> <?= $spell['pushback']; ?></dd>
			<?php } ?>
			<?php if ($spell['range']) { ?>
				<dd><strong>Spell Range:</strong> <?= (int)$spell["range"] . " units" ?></dd>
			<?php } ?>
			<dd><strong>Target:</strong> <?= !empty($dbspelltargets[$spell["targettype"]]) ? $dbspelltargets[$spell["targettype"]] : "Unknown Target ({$spell["targettype"]})" ?></dd>
			<dd><strong>Resist:</strong>
				<?= htmlspecialchars((string)$resistName, ENT_QUOTES, 'UTF-8') ?>
				<?php if ($resistId !== 0) { ?>
					<?= ($spell["ResistDiff"]) ? "(" . (int)$spell["ResistDiff"] . ")" : "(0)" ?>
				<?php } ?>
			</dd>
			<dd><strong>Cast Time Restriction:</strong> <?= ((int)$spell["TimeOfDay"] === 2) ? "Night" : "None" ?></dd>
			<dd><strong>Duration:</strong> <?= htmlspecialchars($durationText, ENT_QUOTES, 'UTF-8') ?></dd>
			<?php if ($recourseId > 0 && $recourseName != "") { ?>
				<dd><strong>Recourse Effect:</strong> <a href="spell.php?id=<?= $recourseId ?>"><?= htmlspecialchars((string)$recourseName, ENT_QUOTES, 'UTF-8') ?></a></dd>
			<?php } ?>
			<?php foreach (GetReagents() as $reagent) { ?>
				<dd><strong>Reagent:</strong> <?= $reagent; ?></dd>
			<?php } ?>
			<?php foreach (GetFocusReagents() as $focusItem) { ?>
				<dd><strong>Focus:</strong> <?= $focusItem; ?></dd>
			<?php } ?>
			<dd>
				<strong>Spell Effects:</strong>
				<ul class="spell-slot-list">
					<?php foreach ($effectRows as $slotNum => $desc) { ?>
						<li><span class="spell-slot-badge">Slot <?= $slotNum ?>:</span> <?= $desc ?></li>
					<?php } ?>
				</ul>
			</dd>
			<?php
			$types = array("scroll", "focus", "proc", "worn", "click");
			foreach ($types as $type)
			{
				$output = OutputItems($type, $id);
				if ($output !== "None") {
					print "<dd><strong>Items with this \"$type\" effect:</strong>";
					print $output;
					print "</dd>";
				}
			}
			?>
		</dl>
	</div>
</div>
</div>

<?php
include($includes_dir . "footers.php");
