<?php
include('./includes/constantes.php');
include('./includes/config.php');
include($includes_dir . 'mysql.php');
include($includes_dir . 'functions.php');
include($includes_dir . 'spell.inc.php');

$id = isset($_GET['id']) ? sql_int($_GET['id'], 0) : 0;
$spell = ($id > 0) ? getspell($id) : false;

if (!$spell || in_array($id, $hide_spell_id)) {
	header("Location: spells.php");
	exit();
}

$Title = "Stacking Info: " . $spell['name'];
include($includes_dir . 'headers.php');

$isBuff = ((int)$spell['buffdurationformula'] !== 0);

function GetStackingSortScore($row, $slot, $effectId, $maxLevel) {
	$minlvl = GetSpellMinLevel($row, $maxLevel);
	$caplvl = max($minlvl, (int)$maxLevel);
	$val = CalcSpellEffectValue($row["formula$slot"], $row["effect_base_value$slot"], $row["max$slot"], $caplvl, $row["id"]);
	if ($effectId === 59) {
		// Damage Shield: more negative means stronger DS
		return -$val;
	}
	return $val;
}

$stackingSections = array();
if ($isBuff) {
	for ($n = 1; $n <= 12; $n++) {
		$effectId = (int)$spell["effectid$n"];
		$base = (int)$spell["effect_base_value$n"];
		$formula = (int)$spell["formula$n"];
		$isSpacer = ($effectId === 10 && $base === 0 && ($formula === 100 || $formula === 0));
		if ($effectId === 254 || $isSpacer || $effectId === 148 || $effectId === 149) {
			continue;
		}

		$selfDesc = FormatSpellEffectText($spell, $n, false);
		if ($selfDesc === null) {
			continue;
		}

		$query = "SELECT * FROM $tbspells
			WHERE buffdurationformula != 0
			AND effectid$n = $effectId
			AND NOT (effectid$n = 10 AND effect_base_value$n = 0 AND formula$n IN (0, 100))";
		if ($UseSpellGlobals == true) {
			$query .= " AND ISNULL((SELECT $tbspellglobals.spellid FROM $tbspellglobals WHERE $tbspellglobals.spellid = $tbspells.id))";
		}

		$result = mysqli_query($db, $query) or message_die('spell-stacking.php', 'MYSQL_QUERY', $query, mysqli_error($db));
		$matches = array();
		while ($row = mysqli_fetch_array($result)) {
			$rowId = (int)$row['id'];
			if (in_array($rowId, $hide_spell_id)) {
				continue;
			}
			$desc = FormatSpellEffectText($row, $n, false);
			if ($desc === null) {
				continue;
			}
			$matches[] = array(
				'id' => $rowId,
				'name' => $row['name'],
				'desc' => $desc,
				'score' => GetStackingSortScore($row, $n, $effectId, $ServerMaxLevel)
			);
		}

		usort($matches, function ($a, $b) {
			if ($a['score'] !== $b['score']) {
				return ($b['score'] <=> $a['score']);
			}
			return strcasecmp($a['name'], $b['name']);
		});

		$stackingSections[$n] = array(
			'selfDesc' => $selfDesc,
			'matches' => $matches
		);
	}
}
?>

<div class="container spell-details spell-stacking">
	<div class="spell-information">
		<dl class="spell-details">
			<dt class="spell-name">
				<?php
				if (file_exists(getcwd() . "/icons/{$spell['new_icon']}.gif")) {
					echo "<img id='spell-icon' src='{$icons_url}{$spell['new_icon']}.gif' alt='" . htmlspecialchars((string)$spell["name"], ENT_QUOTES, 'UTF-8') . "' />";
				}
				?>
				<strong><?= htmlspecialchars((string)$spell['name'], ENT_QUOTES, 'UTF-8') ?> — Stacking Info</strong>
				<span class="spell-stacking-nav">
					<a href="spell.php?id=<?= $id ?>">Regular Info</a>
				</span>
			</dt>
		</dl>

		<?php if (!$isBuff) { ?>
			<p class="spell-stacking-empty">This spell has an instant duration and does not occupy a buff slot.</p>
		<?php } elseif (empty($stackingSections)) { ?>
			<p class="spell-stacking-empty">No buff effect slots found for stacking comparison.</p>
		<?php } else { ?>
			<?php foreach ($stackingSections as $slotNum => $section) { ?>
				<div class="spell-stacking-section">
					<h3>Slot <?= $slotNum ?>: <?= $section['selfDesc'] ?></h3>
					<table class="spell-stacking-table">
						<thead>
							<tr>
								<th>Spell</th>
								<th>Slot <?= $slotNum ?> Effect</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($section['matches'] as $match) { ?>
								<tr class="<?= ($match['id'] === $id) ? 'current-spell' : '' ?>">
									<td><a href="spell.php?id=<?= $match['id'] ?>"><?= htmlspecialchars((string)$match['name'], ENT_QUOTES, 'UTF-8') ?></a></td>
									<td><?= $match['desc'] ?></td>
								</tr>
							<?php } ?>
						</tbody>
					</table>
				</div>
			<?php } ?>
		<?php } ?>
	</div>
</div>
</div>

<?php
include($includes_dir . "footers.php");
