<?php
/* Displays the results of a query for objects returning the 'id' and 'name' fields.
 * The query must have been done with at least a limit of '$MaxRowsReturned + 1'.
 * '$MaxObjectsReturned' can be '0', which means the query had no limits (ex: $MaxNpcsReturned).
 * '$OpenObjectById' must contain the name of the page used to open one of the object (ex: npc.php) by passing it
 *   the ID by GET method.
 * 'IdAttribute' and 'NameAttribute' are the name of the columns retrieved used for ID and Name (ex: 'id' and 'name').
 * '$ObjectDescription' is the text describing the kind of objects to display (ex: 'NPC'). '$ObjectsDescription' is the plural. */
function PrintQueryResults(
	$FoundObjects,
	$MaxObjectsReturned,
	$OpenObjectByIdPage,
	$ObjectDescription,
	$ObjectsDescription,
	$IdAttribute,
	$NameAttribute,
	$ExtraField = null,
	$ExtraFieldDescription = null,
	$ExtraSkill = null
) {
	$ObjectsToShow = mysqli_num_rows($FoundObjects);
	if ($ObjectsToShow > LimitToUse($MaxObjectsReturned)) {
		$ObjectsToShow = LimitToUse($MaxObjectsReturned);
		$MoreObjectsExist = true;
	} else {
		$MoreObjectsExist = false;
	}

	if ($ObjectsToShow == 0) {
		echo  "";
	} else {
		echo  "<div class='results'><h3>" . $ObjectsToShow . " " . ($ObjectsToShow == 1 ? $ObjectDescription : $ObjectsDescription) . " displayed.";
		if ($MoreObjectsExist) {
			echo  " More " . $ObjectsDescription . " exist but you reached the query limit.";
		}
		echo  "</h3>\n";
		echo  "<ul>";
		for ($j = 1; $j <= $ObjectsToShow; $j++) {
			$row = mysqli_fetch_array($FoundObjects);
			$attrs = "";
			$id = $row[$IdAttribute];
			if ($ObjectDescription == "item") {
				$attrs = "data-item-id=\"$id\" class=\"item-link\"";
			}
			$PrintString = " <li><a href='$OpenObjectByIdPage?id=$id' $attrs>";
			if ($ObjectDescription == "npc") {
				// Clean up the name for NPCs
				$PrintString .= ReadableNpcName($row[$NameAttribute]);
			} else {
				$PrintString .= $row[$NameAttribute];
			}
			$PrintString .= " ($id)</a>";

			if ($ExtraField && $ExtraFieldDescription && $ExtraSkill) {
				$PrintString .= " - " . ucfirstwords(str_replace("_", " ", RecipeSkillName($row[$ExtraSkill]))) . ", $ExtraFieldDescription " . $row[$ExtraField];
			}
			echo  $PrintString;
			echo  "</li>";
		}
		echo  "</ul></ul></div>";
	}
}

/* Returns the actual limit to use for queries for the specified limit '$MaxObjects'
 * Essentially transforms the '0' in a very large integer.
 * Could be use to put an extra (hard-coded) upper limit to queries. */
function LimitToUse($MaxObjects) {
	if ($MaxObjects == 0) {
		$Result = 2147483647;
	} else {
		$Result = $MaxObjects;
	}
	return $Result;
}

/* Returns the "readable" name of an NPC from its database-encoded '$DbName'. */
function ReadableNpcName($DbName) {
	$Result = str_replace('-', '`', str_replace('_', ' ', str_replace('#', '', str_replace('!', '', str_replace('~', '', $DbName)))));
	for ($i = 0; $i < 100; $i++) {
		$Result = str_replace($i, '', $Result);
	}
	return $Result;
}

/* Returns the type of NPC based on the name of an NPC from its database-encoded '$DbName'. */
function NpcTypeFromName($DbName) {
	global $NPCTypeArray;
	foreach ($NPCTypeArray as $key => $type) {
		$KeyCount = substr_count($DbName, $key);
		$StringLength = strlen($DbName);
		$KeyLength = strlen($key);
		if ($KeyCount > 0 && substr($DbName, 0, $KeyLength) == $key) {
			return $type;
		}
	}
	return "Normal";
}

/* Converts the first letter of each word in $str to upper case and the rest to lower case. */
function ucfirstwords($str) {
	return ucwords(strtolower($str));
}

/* Returns the URL in the Wiki to the image illustrating the NPC with ID '$NpcId'
 * Returns an empty string if the image does not exist in the Wiki */
function NpcImage($WikiServerUrl, $WikiRootName, $NpcId) {
	$SystemCall = "wget -q \"" . $WikiServerUrl . $WikiRootName . "/index.php/Image:Npc-" . $NpcId . ".jpg\" -O -| grep \"/" . $WikiRootName . "/images\" | head -1 | sed 's;.*\\(/" . $WikiRootName . "/images/[^\"]*\\).*;\\1;'";
	$Result = `$SystemCall`;
	if ($Result != "") {
		$Result = $WikiServerUrl . $Result;
	}

	return $Result;
}

/* Returns a uniform value 'Yes'/'No' for many ways of modelling a predicate. */
function YesNo($val) {
	switch (strtolower($val)) {
		case true:
		case 1:
		case "yes":
			$Result = "Yes";
			break;

		case false:
		case 0:
		case "no":
			$Result = "No";
			break;
	}
	return $Result;
}

/* Returns a human-readable translation of '$sec' seconds (for respawn times)
 * If '$sec' is '0', returns 'time' (prints 'Spawns all the time' as a result) */
function translate_time($sec) {
	if ($sec == 0) {
		$Result = "instantly";
	} else {
		$d = floor($sec / 86400);
		$sec = $sec % 86400;
		$h = floor($sec / 3600);
		$sec = $sec % 3600;
		$m = floor($sec / 60);
		$sec = $sec % 60;
		$s = $sec;
		$Result = ($d > 1 ? "$d days " : "") . ($d == 1 ? "1 day " : "") .($h > 1 ? "$h hours " : "") . ($h == 1 ? "1 hour " : "") . ($m > 0 ? "$m min " : "") . ($s > 0 ? "$s sec" : "");
	}
	return $Result;
}
function make_thumb($FileSrc) {
	// If PHP is installed with GD and jpeg support, uncomment the following line
	//execute_make_thumb($FileSrc);
}

// This function (execute_make_thumb) requires to install PHP with GD & jpeg-6 support
// GD -> http://www.boutell.com/gd/
// JPEG -> ftp://ftp.uu.net/graphics/jpeg/
function execute_make_thumb($FileSrc) {
	$tnH = 100;
	$size = getimagesize($FileSrc);
	$src = imagecreatefromjpeg($FileSrc);
	$destW = $size[0] * $tnH / $size[1];
	$destH = $tnH;
	$dest = imagecreate($destW, $destH); // creation de l'image de destination
	imagecopyresized($dest, $src, 0, 0, 0, 0, $destW, $destH, $size[0], $size[1]);
	$tn_name = $FileSrc;
	$tn_name = preg_replace("/\.(gif|jpe|jpg|jpeg|png|wbmp)$/i", "_tn", $tn_name);
	imagejpeg($dest, $tn_name . ".jpg");
}

/* Returns the rest of the euclidian division of '$d' by '$v'
 * Returns '0' if '$v' equals '0'
 * Supposes '$d' and '$v' are positive */
function modulo($d, $v) {
	if ($v == 0) {
		$Result = 0;
	} else {
		$s = floor($d / $v);
		$Result = $d - $v * $s;
	}
}

/* Returns the list of slot names '$val' corresponds to (as a bit field) */
function getslots($val) {
	global $dbslots;
	$all_slots = 23;
	if ($val == (2**$all_slots) - 1) {
		return $dbslots[$all_slots];
	} else if ($val == 0 ) {
		return "None";
	}
	$Result = array();
	for ($slot = 0; $slot < $all_slots; $slot++) {
		if ($val & (2**$slot)) {
			// EAR, FINGER, and WRIST appear twice in the list
			if (strlen($dbslots[$slot])) {
				array_push($Result, strtoupper($dbslots[$slot]));
			}
		}
	}
	return implode(" ", $Result);
}

function getclasses($val) {
	global $dbiclasses;
	$all_classes = 15;
	if ($val == (2**$all_classes) - 1) {
		return $dbiclasses[$all_classes];
	} else if ($val == 0 ) {
		return "None";
	}
	$Result = array();
	for ($class = 0; $class < $all_classes; $class++) {
		if ($val & (2**$class)) {
			array_push($Result, $dbiclasses[$class]);
		}
	}
	return implode(" ", $Result);
}

function getraces($val) {
	global $dbraces;
	$all_races = 14;
	if ($val == (2**$all_races) - 1) {
		return $dbraces[$all_races];
	} else if ($val == 0 ) {
		return "None";
	}
	$Result = array();
	for ($race = 0; $race < $all_races; $race++) {
		if ($val & (2**$race)) {
			array_push($Result, $dbraces[$race]);
		}
	}
	return implode(" ", $Result);
}
function getsize($val) {
	switch ($val) {
		case 0:
			return "TINY";
			break;
		case 1:
			return "SMALL";
			break;
		case 2:
			return "MEDIUM";
			break;
		case 3:
			return "LARGE";
			break;
		case 4:
			return "GIANT";
			break;
		default:
			return "$val?";
			break;
	}
}
function getspell($id) {
	global $tbspells, $tbspellglobals, $UseSpellGlobals, $db;
	$id = sql_int($id, 0);
	if ($id <= 0) {
		return false;
	}
	if ($UseSpellGlobals == true) {
		$query = "SELECT " . $tbspells . ".* FROM " . $tbspells . " WHERE " . $tbspells . ".id=" . $id . "
			AND ISNULL((SELECT " . $tbspellglobals . ".spellid FROM " . $tbspellglobals . "
			WHERE " . $tbspellglobals . ".spellid = " . $tbspells . ".id))";
	} else {
		$query = "SELECT * FROM $tbspells WHERE id=$id";
	}
	$result = mysqli_query($db, $query) or message_die('functions.php', 'getspell', $query, mysqli_error($db));
	$s = mysqli_fetch_array($result);
	return $s;
}

function OutputEffects($overrideLevel = 0) {
	global $spell;
	for ($n = 1; $n <= 12; $n++) {
		SpellDescription($spell, $n, false, $overrideLevel);
	}
}

function gedeities($val) {
	global $dbideities;
	reset($dbideities);
  $Result = '';
  $v = '';
	do {
		$key = key($dbideities);
		if ($key <= $val) {
			$val -= $key;
			$Result .= $v . current($dbideities);
			$v = ", ";
		}
	} while (next($dbideities));
	return $Result;
}
function SelectClass($name, $selected) {
	global $dbclasses;
	print "<SELECT name=\"$name\">";
	print "<option value='0'>Class</option>\n";
	for ($i = 1; $i <= 16; $i++) {
		print "<option value='" . $i . "'";
		if ($i == $selected) {
			print " selected='1'";
		}
		print ">" . $dbclasses[$i] . "</option>\n";
	}
	print "</SELECT>";
}
function SelectDeity($name, $selected) {
	global $dbideities;
	print "<SELECT name=\"$name\">";
	print "<option value='0'>Deity</option>\n";
	for ($i = 2; $i <= 65536; $i *= 2) {
		print "<option value='" . $i . "'";
		if ($i == $selected) {
			print " selected='1'";
		}
		print ">" . $dbideities[$i] . "</option>\n";
	}
	print "</SELECT>";
}
function SelectRace($name, $selected) {
	global $dbraces;
	print "<SELECT name=\"$name\">";
	print "<option value='-1'>Race</option>\n";
	for ($i = 0; $i < 14; $i++) {
		print "<option value='" . $i . "'";
		if ($i == $selected) {
			print " selected='1'";
		}
		print ">" . $dbraces[$i] . "</option>\n";
	}
	print "</SELECT>";
}
function SelectMobRace($name, $selected) {
	global $dbiracenames;
	print "<SELECT name=\"$name\">";
	print "<option value='0'>Mob Race</option>\n";
	foreach ($dbiracenames as $key => $value) {
		print "<option value='" . $key . "'";
		if ($key == $selected) {
			print " selected='1'";
		}
		print ">" . $value . "</option>\n";
	}
	print "</SELECT>";
}
function SelectIClass($name, $selected) {
	global $dbiclasses;
	print "<SELECT name=\"$name\">";
	print "<option value='-1'>Class</option>\n";
	for ($i = 0; $i < 15; $i++) {
		print "<option value='" . $i . "'";
		if ($i == $selected) {
			print " selected='1'";
		}
		print ">" . $dbiclasses[$i] . "</option>\n";
	}
	print "</SELECT>";
}
function SelectIType($name, $selected) {
	global $dbitypes;
	print "<SELECT name=\"$name\">";
	print "<option value='-1'>Type</option>\n";
	reset($dbitypes);
	do {
		$key = key($dbitypes);
		print "<option value='" . $key . "'";
		if ($key == $selected) {
			print " selected='1'";
		}
		print ">" . current($dbitypes) . "</option>\n";
	} while (next($dbitypes));
	print "</SELECT>";
}
function SelectSlot($name, $selected) {
	global $dbslots;
	print "<SELECT name=\"$name\">";
	print "<option value='0'>Slot</option>\n";
	$skip = array(1, 9, 15);
	for ($i = 1; $i <= 20; $i++) {
		if (in_array($i, $skip))
			continue;
		$key = $dbslots[$i];
		print "<option value='" . $i . "'";
		if ($i == $selected) {
			print " selected='1'";
		}
		print ">$key</option>\n";
	}
	print "</SELECT>";
}
function SelectSpellEffect($name, $selected) {
	global $dbspelleffects;
	print "<SELECT name=\"$name\">";
	print "<option value=-1>Effect</option>\n";
	reset($dbspelleffects);
	do {
		$key = key($dbspelleffects);
		print "<option value='" . $key . "'";
		if ($key == $selected) {
			print " selected='1'";
		}
		print ">" . current($dbspelleffects) . "</option>\n";
	} while (next($dbspelleffects));
	print "</SELECT>";
}
function SelectLevel($name, $maxlevel, $selevel) {
	print "<SELECT name=\"$name\" class='level-select'>";
	print "<option value='0'>Level</option>\n";
	for ($i = 1; $i <= $maxlevel; $i++) {
		print "<option value='" . $i . "'";
		if ($i == $selevel) {
			print " selected='1'";
		}
		print ">$i</option>\n";
	}
	print "</SELECT>";
}
function RecipeSkillName($skill) {
	global $dbskills;
	if ((int)$skill === 75) {
		return 'No Skill Check';
	}
	return $dbskills[$skill] ?? '';
}

function SelectTradeSkills($name, $selected) {
	print "<SELECT name=\"$name\">";
	WriteIt("0", "-", $selected);
	WriteIt("59", "Alchemy", $selected);
	WriteIt("60", "Baking", $selected);
	WriteIt("63", "Blacksmithing", $selected);
	WriteIt("65", "Brewing", $selected);
	WriteIt("55", "Fishing", $selected);
	WriteIt("64", "Fletching", $selected);
	WriteIt("68", "Jewelery making", $selected);
	WriteIt("56", "Poison making", $selected);
	WriteIt("69", "Pottery making", $selected);
	WriteIt("58", "Research", $selected);
	WriteIt("61", "Tailoring", $selected);
	WriteIt("57", "Tinkering", $selected);
	print "</SELECT>";
}
function WriteIt($value, $name, $sel) {
	print "  <option value='" . $value . "'";
	if ($value == $sel) {
		print " selected='1'";
	}
	print ">$name</option>\n";
}
const ITEM_SEARCH_STATS = [
	'hp' => 'Hit Points',
	'mana' => 'Mana',
	'ac' => 'AC',
	'aagi' => 'Agility',
	'acha' => 'Charisma',
	'adex' => 'Dexterity',
	'aint' => 'Intelligence',
	'asta' => 'Stamina',
	'astr' => 'Strength',
	'awis' => 'Wisdom',
	'damage' => 'Damage',
	'delay' => 'Delay',
	'ratio' => 'Ratio (Damage / Delay)',
];

function SelectStats($name, $stat) {
	print "<select name=\"$name\">\n";
	print "  <option value=''>Stat</option>\n";
	foreach (ITEM_SEARCH_STATS as $column => $label) {
		WriteIt($column, $label, $stat);
	}
	print "</select>\n";
}

const ITEM_RESISTS = [
	'mr' => 'Resist Magic',
	'fr' => 'Resist Fire',
	'cr' => 'Resist Cold',
	'pr' => 'Resist Poison',
	'dr' => 'Resist Disease',
];

function SelectResists($name, $resist) {
	print "<select name=\"$name\">\n";
	print "  <option value=''>Resists</option>\n";
	foreach (ITEM_RESISTS as $column => $label) {
		WriteIt($column, $label, $resist);
	}
	print "</select>\n";
}
function signred($stat) {
	$PrintString = "";
	if ($stat < 0) {
		$PrintString .= "<font color='red'>" . sign($stat) . "</font>";
	} else {
		$PrintString .= sign($stat);
	}
	return $PrintString;
}
function GetItemStatsString($name, $stat, $stat2, $stat2color) {
	if (!$stat2) {
		$stat2 = 0;
	}
	$PrintString = "";
	if (is_numeric($stat)) {
		if ($stat != 0 || $stat2 != 0) {
			$PrintString .= $name . ": ";
			if ($stat < 0) {
				$PrintString .= "<font color='red'>" . sign($stat) . "</font>";
			} else {
				$PrintString .= $stat;
			}
			if ($stat2 < 0) {
				$PrintString .= "<font color='red'> " . sign($stat2) . "</font>";
			} elseif ($stat2 > 0) {
				if ($stat2color) {
					$PrintString .= "<font color='" . $stat2color . "'> " . sign($stat2) . "</font>";
				} else {
					$PrintString .= sign($stat2);
				}
			}
		}
	} else {
		if (preg_replace("[^0-9]", "", $stat) > 0) {
			$PrintString .= $name . ": " . $stat;
		}
	}
	return $PrintString;
}

// spell_effects.cpp int Mob::CalcSpellEffectValue_formula(int formula, int base, int max, int caster_level, uint16 spell_id, int ticsremaining)
function CalcSpellEffectValue($form, $base, $max, $lvl = 65, $spell_id = 0, $ticdif = 0) {
	$form = (int)$form;
	$base = (int)$base;
	$max = (int)$max;
	$lvl = (int)$lvl;
	$spell_id = (int)$spell_id;
	$ticdif = (int)$ticdif;

	$updownsign = 1;
	$ubase = abs($base);
	$result = 0;

	if ($max < $base && $max != 0) {
		$updownsign = -1;
	}

	switch ($form) {
		case 0:
		case 100:
			$result = $ubase;
			break;
		case 101:
			$result = $updownsign * ($ubase + intdiv($lvl, 2));
			break;
		case 102:
			$result = $updownsign * ($ubase + $lvl);
			break;
		case 103:
			$result = $updownsign * ($ubase + ($lvl * 2));
			break;
		case 104:
			$result = $updownsign * ($ubase + ($lvl * 3));
			break;
		case 105:
			$result = $updownsign * ($ubase + ($lvl * 4));
			break;
		case 107:
			$result = $updownsign * ($ubase - $ticdif);
			break;
		case 108:
			$result = $updownsign * ($ubase - (2 * $ticdif));
			break;
		case 109:
			$result = $updownsign * ($ubase + intdiv($lvl, 4));
			break;
		case 110:
			$result = $updownsign * ($ubase + intdiv($lvl, 6));
			break;
		case 111:
			$result = $ubase;
			if ($lvl > 16) {
				$result = $updownsign * ($ubase + 6 * ($lvl - 16));
			}
			break;
		case 112:
			$result = $ubase;
			if ($lvl > 24) {
				$result = $updownsign * ($ubase + 8 * ($lvl - 24));
			}
			break;
		case 113:
			$result = $ubase;
			if ($lvl > 34) {
				$result = $updownsign * ($ubase + 10 * ($lvl - 34));
			}
			break;
		case 114:
			$result = $ubase;
			if ($lvl > 44) {
				$result = $updownsign * ($ubase + 15 * ($lvl - 44));
			}
			break;
		case 115:
			$result = $ubase;
			if ($lvl > 15) {
				$result += 7 * ($lvl - 15);
			}
			break;
		case 116:
			$result = $ubase;
			if ($lvl > 24) {
				$result += 10 * ($lvl - 24);
			}
			break;
		case 117:
			$result = $ubase;
			if ($lvl > 34) {
				$result += 13 * ($lvl - 34);
			}
			break;
		case 118:
			$result = $ubase;
			if ($lvl > 44) {
				$result += 20 * ($lvl - 44);
			}
			break;
		case 119:
			$result = $ubase + intdiv($lvl, 8);
			break;
		case 120:
			$result = $updownsign * ($ubase - (5 * $ticdif));
			break;
		case 121:
			$result = $ubase + intdiv($lvl, 3);
			break;
		case 122:
			$result = $updownsign * ($ubase - (12 * $ticdif));
			break;
		case 123:
			// Random value between abs(base) and max; callers handling ranges use base/max directly
			$result = $ubase;
			break;
		case 124:
			$result = $ubase;
			if ($lvl > 50) {
				$result += $updownsign * ($lvl - 50);
			}
			break;
		case 125:
			$result = $ubase;
			if ($lvl > 50) {
				$result += $updownsign * 2 * ($lvl - 50);
			}
			break;
		case 126:
			$result = $ubase;
			if ($lvl > 50) {
				$result += $updownsign * 3 * ($lvl - 50);
			}
			break;
		case 127:
			$result = $ubase;
			if ($lvl > 50) {
				$result += $updownsign * 4 * ($lvl - 50);
			}
			break;
		case 128:
			$result = $ubase;
			if ($lvl > 50) {
				$result += $updownsign * 5 * ($lvl - 50);
			}
			break;
		case 129:
			$result = $ubase;
			if ($lvl > 50) {
				$result += $updownsign * 10 * ($lvl - 50);
			}
			break;
		case 130:
			$result = $ubase;
			if ($lvl > 50) {
				$result += $updownsign * 15 * ($lvl - 50);
			}
			break;
		case 131:
			$result = $ubase;
			if ($lvl > 50) {
				$result += $updownsign * 20 * ($lvl - 50);
			}
			break;
		case 150:
			$result = $lvl > 50 ? 10 : ($lvl > 45 ? 5 + $lvl - 45 : ($lvl > 40 ? 5 : ($lvl > 34 ? 4 : 3)));
			break;
		default:
			if ($form < 100) {
				$effForm = ($spell_id === 2821) ? 10 : $form; // SPELL_HARM_TOUCH2
				$result = $ubase + ($lvl * $effForm);
				// Velious+ hardcoded Harm Touch damage bonus (SPELL_HARM_TOUCH, SPELL_HARM_TOUCH2, SPELL_IMP_HARM_TOUCH)
				if (($spell_id === 88 || $spell_id === 2821 || $spell_id === 2774) && $lvl > 40) {
					$htBonus = 20 * ($lvl - 40);
					if ($htBonus > 400) {
						$htBonus = 400;
					}
					$result += $htBonus;
				}
			}
			break;
	}

	if ($max != 0) {
		if ($updownsign == 1) {
			if ($result > $max) {
				$result = $max;
			}
		} else {
			if ($result < $max) {
				$result = $max;
			}
		}
	}

	if ($base < 0 && $result > 0) {
		$result *= -1;
	}

	return (int)$result;
}

// spells.cpp int CalcBuffDuration_formula(int level, int formula, int duration)
// Returns duration in ticks (6 seconds per tick), or 0xFFFF for permanent buffs.
function CalcBuffDuration($lvl, $form, $duration) {
	$lvl = (int)$lvl;
	$form = (int)$form;
	$duration = (int)$duration;

	if ($form >= 200) {
		return $form;
	}

	switch ($form) {
		case 0:
			return 0;
		case 1:
			$i = intdiv($lvl, 2);
			return $i < $duration ? ($i < 1 ? 1 : $i) : $duration;
		case 2:
			$i = ($lvl <= 1) ? 6 : (intdiv($lvl, 2) + 5);
			return $i < $duration ? ($i < 1 ? 1 : $i) : $duration;
		case 3:
			$i = $lvl * 30;
			return $i < $duration ? ($i < 1 ? 1 : $i) : $duration;
		case 4:
			$i = 50;
			return $duration ? ($i < $duration ? $i : $duration) : $i;
		case 5:
			$i = 2;
			return $duration ? ($i < $duration ? $i : $duration) : $i;
		case 6:
			$i = intdiv($lvl, 2) + 2;
			return $duration ? ($i < $duration ? $i : $duration) : $i;
		case 7:
			$i = $lvl;
			return $duration ? ($i < $duration ? $i : $duration) : $i;
		case 8:
			$i = $lvl + 10;
			return $i < $duration ? ($i < 1 ? 1 : $i) : $duration;
		case 9:
			$i = $lvl * 2 + 10;
			return $i < $duration ? ($i < 1 ? 1 : $i) : $duration;
		case 10:
			$i = $lvl * 3 + 10;
			return $i < $duration ? ($i < 1 ? 1 : $i) : $duration;
		case 11:
			$i = $lvl * 30 + 90;
			return $i < $duration ? ($i < 1 ? 1 : $i) : $duration;
		case 12:
			$i = intdiv($lvl, 4);
			$i = $i ? $i : 1;
			return $duration ? ($i < $duration ? $i : $duration) : $i;
		case 50:
			return 0xFFFF;
		default:
			return 0;
	}
}

/* ---------------------------------------------------------------------------
 * Stacking verdicts (mirrors zone/buffstacking.cpp)
 *  - Explicit: effect 148 (block) and 149 (overwrite) rows, exact per server logic.
 *  - Approximate: generic same-slot comparison, not an exact server replica.
 * ------------------------------------------------------------------------- */

// SPA effects the server skips for stacking (BuffStacking::IsSPAIgnoredByStacking).
function StackIsIgnoredEffect($effectId) {
	static $ignored = array(13, 24, 35, 36, 57, 65, 66, 79, 116, 124, 125, 126, 127, 128, 129, 130, 131, 132, 133, 134, 135, 136, 137, 138, 139, 140, 141, 142, 143, 144, 148, 149, 254);
	return in_array((int)$effectId, $ignored, true);
}

function StackHasEffect($spell, $effectId) {
	for ($n = 1; $n <= 12; $n++) {
		if ((int)$spell["effectid$n"] === (int)$effectId) {
			return true;
		}
	}
	return false;
}

// Bard songs carry a class-8 usable flag (anything but 255).
function StackIsBardSong($spell) {
	return (int)$spell['classes8'] !== 255;
}

// Parses 148 (block) and 149 (overwrite) rows.
// 'slot' is the 1-based target effect slot (raw formula - 201, as in the server).
// 'threshold' is the server comparison value (abs(max) for blocks, max for overwrites).
function GetStackingRules($spell) {
	$rules = array();
	for ($n = 1; $n <= 12; $n++) {
		$eff = (int)$spell["effectid$n"];
		if ($eff !== 148 && $eff !== 149) {
			continue;
		}
		$formula = (int)$spell["formula$n"];
		$slot0 = ($formula > 200) ? $formula - 201 : $formula;
		$slot = $slot0 + 1;
		if ($slot < 1 || $slot > 12) {
			continue;
		}
		$max = (int)$spell["max$n"];
		$isBlock = ($eff === 148);
		$rules[] = array(
			'type' => $isBlock ? 'block' : 'overwrite',
			'row' => $n,
			'effect' => (int)$spell["effect_base_value$n"],
			'formula' => $formula,
			'slot' => $slot,
			'max' => $max,
			'threshold' => $isBlock ? abs($max) : $max
		);
	}
	return $rules;
}

// Mirrors Mob::IsStackBlocked for one block rule carried by an existing buff.
// Returns true when $newSpell would be blocked by that rule.
function StackBlockApplies($rule, $newSpell) {
	$slot = $rule['slot'];
	if ((int)$newSpell["effectid$slot"] !== $rule['effect']) {
		return false;
	}
	$value = (int)$newSpell["max$slot"];
	if ($value === 0) {
		$value = (int)$newSpell["effect_base_value$slot"];
	}
	if ($value > $rule['threshold']) {
		return false;
	}
	// Same-line exception: a matching block rule on the new spell replaces its value (e.g. Protection of the Wild vs Warder's Protection).
	foreach (GetStackingRules($newSpell) as $own) {
		if ($own['type'] === 'block' && $own['effect'] === $rule['effect'] && $own['formula'] === $rule['formula']) {
			$value = $own['max'];
		}
	}
	return $value <= $rule['threshold'];
}

// Mirrors Mob::ProcessBuffOverwriteEffects for one overwrite rule carried by a newly cast spell.
// Returns true when that rule would remove the existing buff $target at caster level $level.
function StackOverwriteApplies($rule, $target, $level) {
	$slot = $rule['slot'];
	if ((int)$target["effectid$slot"] !== $rule['effect']) {
		return false;
	}
	if (!(int)$target['goodEffect']) {
		return false;
	}
	if (StackIsBardSong($target) || StackHasEffect($target, 58) || StackHasEffect($target, 101)) {
		return false;
	}
	$value = CalcSpellEffectValue((int)$target["formula$slot"], (int)$target["effect_base_value$slot"], (int)$target["max$slot"], $level, (int)$target['id']);
	return $value <= $rule['max'];
}

// Approximate same-slot verdict for $spell vs $cand at the same slot (not exact server logic).
// Returns one of: approx_overwrites, approx_blocked_by, stacks, not_modeled.
function StackApproxVerdict($spell, $cand, $slot, $level) {
	$effect = (int)$spell["effectid$slot"];
	if (StackIsIgnoredEffect($effect)) {
		return 'stacks';
	}
	$mine = CalcSpellEffectValue((int)$spell["formula$slot"], (int)$spell["effect_base_value$slot"], (int)$spell["max$slot"], $level, (int)$spell['id']);
	$theirs = CalcSpellEffectValue((int)$cand["formula$slot"], (int)$cand["effect_base_value$slot"], (int)$cand["max$slot"], $level, (int)$cand['id']);
	// Attack speed is a percentage where under 100 is a slow (lower is stronger) and over 100 is a haste.
	// The server compares it without a beneficial/detrimental check, so this runs before the mixed-flag gate
	// (e.g. Soluan's Vigor is flagged beneficial but slows).
	if ($effect === 11 && (int)$cand["effectid$slot"] === 11) {
		return StackAttackSpeedVerdict($mine, $theirs);
	}
	if ((int)$spell['goodEffect'] !== (int)$cand['goodEffect']) {
		return 'not_modeled';
	}
	// Negative effect values (debuffs, damage shields, etc.): more negative or equal overwrites
	// (buffstacking.cpp FindAffectSlot, ~719-722). Positive values: higher or equal overwrites.
	if ($theirs < 0) {
		return ($mine <= $theirs) ? 'approx_overwrites' : 'approx_blocked_by';
	}
	return ($mine >= $theirs) ? 'approx_overwrites' : 'approx_blocked_by';
}

// Mirrors the SE_AttackSpeed branch of Mob::CheckStackConflict (zone/buffstacking.cpp, lines 688-697).
// $new is the value of the spell being cast, $old is the value of the buff already on the target.
// Returns 'approx_overwrites' when the new spell replaces the old one, otherwise 'approx_blocked_by'.
function StackAttackSpeedVerdict($new, $old) {
	// A slow overwrites an existing buff when it is equal or stronger (lower value).
	if ($new < 100 && $new <= $old) {
		return 'approx_overwrites';
	}
	// Any other new attack speed buff is blocked while an existing slow (value at or under 100) is up.
	if ($old <= 100) {
		return 'approx_blocked_by';
	}
	// Otherwise a haste overwrites an existing haste only when it is equal or higher.
	if ($new >= 100 && $new >= $old) {
		return 'approx_overwrites';
	}
	return 'approx_blocked_by';
}

// Badge markup for a verdict key (exact or approximate).
function StackVerdictBadge($verdict) {
	$labels = array(
		'blocks' => 'Blocks',
		'blocked_by' => 'Blocked by',
		'overwrites' => 'Overwrites',
		'overwritten_by' => 'Overwritten by',
		'approx_overwrites' => 'Overwrites (approx)',
		'approx_blocked_by' => 'Blocked by (approx)',
		'stacks' => 'Stacks',
		'not_modeled' => 'Not modeled'
	);
	$label = isset($labels[$verdict]) ? $labels[$verdict] : $verdict;
	$cls = 'stack-verdict stack-verdict--' . str_replace('_', '-', $verdict);
	return '<span class="' . $cls . '">' . $label . '</span>';
}

// Rule description, e.g. "Max HP in slot 3 with value &le; 1100 (beneficial only)".
function StackRuleText($rule) {
	global $dbspelleffects;
	$name = isset($dbspelleffects[$rule['effect']]) ? $dbspelleffects[$rule['effect']] : 'Effect ' . $rule['effect'];
	$name = htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8');
	if ($rule['type'] === 'block') {
		return "$name in slot {$rule['slot']} with value &le; {$rule['threshold']}";
	}
	return "$name in slot {$rule['slot']} with value &le; {$rule['max']} (beneficial only)";
}

function StackSlotDesc($row, $slot, $level) {
	$desc = FormatSpellEffectText($row, $slot, false, $level);
	return ($desc === null) ? '' : $desc;
}

function StackMakeEntry($verdict, $row, $rule, $desc) {
	return array(
		'verdict' => $verdict,
		'id' => (int)$row['id'],
		'name' => $row['name'],
		'text' => StackRuleText($rule),
		'desc' => $desc
	);
}

function StackPutEntry(&$bucket, $entry) {
	$bucket[$entry['id']] = $entry;
}

// Buff spells matching a SQL WHERE fragment, excluding hidden and spell-global rows.
function FetchStackingCandidates($whereSql) {
	global $db, $tbspells, $tbspellglobals, $UseSpellGlobals, $hide_spell_id;
	$query = "SELECT * FROM $tbspells WHERE buffdurationformula != 0 AND ($whereSql)";
	if ($UseSpellGlobals == true) {
		$query .= " AND ISNULL((SELECT $tbspellglobals.spellid FROM $tbspellglobals WHERE $tbspellglobals.spellid = $tbspells.id))";
	}
	$rows = array();
	$result = mysqli_query($db, $query);
	if (!$result) {
		return $rows;
	}
	while ($row = mysqli_fetch_array($result)) {
		if (in_array((int)$row['id'], $hide_spell_id)) {
			continue;
		}
		$rows[] = $row;
	}
	return $rows;
}

function StackSlotWhere($slot, $effectId) {
	return "effectid$slot = " . (int)$effectId;
}

function StackAnySlotWhere($effectId) {
	$parts = array();
	for ($n = 1; $n <= 12; $n++) {
		$parts[] = "effectid$n = " . (int)$effectId;
	}
	return implode(' OR ', $parts);
}

// Explicit (exact) 148/149 verdicts for $spell at caster level $level.
// Returns: blocks, blocked_by, overwrites, overwritten_by (each keyed by spell id).
function BuildStackingExplicit($spell, $level) {
	$myId = (int)$spell['id'];
	$out = array('blocks' => array(), 'blocked_by' => array(), 'overwrites' => array(), 'overwritten_by' => array());

	// Outgoing: rules this spell carries, applied to other spells.
	foreach (GetStackingRules($spell) as $rule) {
		foreach (FetchStackingCandidates(StackSlotWhere($rule['slot'], $rule['effect'])) as $cand) {
			if ((int)$cand['id'] === $myId) {
				continue;
			}
			if ($rule['type'] === 'block' && StackBlockApplies($rule, $cand)) {
				StackPutEntry($out['blocks'], StackMakeEntry('blocks', $cand, $rule, StackSlotDesc($cand, $rule['slot'], $level)));
			} elseif ($rule['type'] === 'overwrite' && StackOverwriteApplies($rule, $cand, $level)) {
				StackPutEntry($out['overwrites'], StackMakeEntry('overwrites', $cand, $rule, StackSlotDesc($cand, $rule['slot'], $level)));
			}
		}
	}

	// Incoming: block rules on other spells that apply to this spell.
	foreach (FetchStackingCandidates(StackAnySlotWhere(148)) as $src) {
		if ((int)$src['id'] === $myId) {
			continue;
		}
		foreach (GetStackingRules($src) as $rule) {
			if ($rule['type'] === 'block' && StackBlockApplies($rule, $spell)) {
				StackPutEntry($out['blocked_by'], StackMakeEntry('blocked_by', $src, $rule, StackSlotDesc($spell, $rule['slot'], $level)));
			}
		}
	}

	// Incoming: overwrite rules on other spells that would remove this spell.
	foreach (FetchStackingCandidates(StackAnySlotWhere(149)) as $src) {
		if ((int)$src['id'] === $myId) {
			continue;
		}
		foreach (GetStackingRules($src) as $rule) {
			if ($rule['type'] === 'overwrite' && StackOverwriteApplies($rule, $spell, $level)) {
				StackPutEntry($out['overwritten_by'], StackMakeEntry('overwritten_by', $src, $rule, StackSlotDesc($spell, $rule['slot'], $level)));
			}
		}
	}

	return $out;
}

// Returns the lowest valid class level (1..254) that can scribe the spell, or 1 if non-class spell.
function GetSpellMinLevel($spell, $max_level = 65) {
	$minlvl = 255;
	for ($i = 1; $i <= 15; $i++) {
		if (isset($spell["classes$i"])) {
			$clvl = (int)$spell["classes$i"];
			if ($clvl > 0 && $clvl < 255 && $clvl < $minlvl) {
				$minlvl = $clvl;
			}
		}
	}
	if ($minlvl >= 255) {
		return 1;
	}
	return $minlvl;
}

// Computes [min, max, minlvl, maxlvl] for spell slot $n, scanning for the lowest level that reaches $max.
function CalcSpellEffectRange($spell, $n, $minlvl, $max_cap_lvl = 65) {
	$formula = (int)$spell["formula$n"];
	$base = (int)$spell["effect_base_value$n"];
	$max_val = (int)$spell["max$n"];
	$spell_id = isset($spell["id"]) ? (int)$spell["id"] : 0;

	$cap = max($minlvl, (int)$max_cap_lvl);
	$min = CalcSpellEffectValue($formula, $base, $max_val, $minlvl, $spell_id);
	$max = CalcSpellEffectValue($formula, $base, $max_val, $cap, $spell_id);

	// Range labels always end at the max level (e.g. "to 33 (L65)"), matching the agreed Lucy-style cap.
	$maxlvl = $cap;

	return array(
		'min' => $min,
		'max' => $max,
		'minlvl' => $minlvl,
		'maxlvl' => $maxlvl
	);
}

// Formats a single buff duration in ticks into Lucy-style human-readable text.
function FormatDurationTicks($ticks) {
	$ticks = (int)$ticks;
	if ($ticks === 0) {
		return 'Instant';
	}
	if ($ticks === 0xFFFF) {
		return 'Permanent';
	}
	if ($ticks < 10) {
		return $ticks === 1 ? '1 tick' : "$ticks ticks";
	}
	$sec = $ticks * 6;
	if ($sec >= 3600) {
		$hours = intdiv($sec, 3600);
		$remSec = $sec % 3600;
		$mins = intdiv($remSec, 60);
		$out = ($hours === 1) ? '1 hour' : "$hours hours";
		if ($mins > 0) {
			$out .= ($mins === 1) ? ' 1 minute' : " $mins minutes";
		}
		return $out;
	}
	if ($sec % 60 === 0) {
		$mins = intdiv($sec, 60);
		return ($mins === 1) ? '1 minute' : "$mins minutes";
	}
	$mins = round($sec / 60, 1);
	return "$mins minutes";
}

// Formats buff duration across the spell's scaling level range (e.g. "27 minutes @L9 to 36 minutes @L12").
function FormatBuffDurationRange($spell, $minlvl, $max_cap_lvl = 65, $include_ticks = true) {
	$form = (int)$spell['buffdurationformula'];
	$dur = (int)$spell['buffduration'];
	$cap = max($minlvl, (int)$max_cap_lvl);

	$minTicks = CalcBuffDuration($minlvl, $form, $dur);
	$maxTicks = CalcBuffDuration($cap, $form, $dur);

	if ($minTicks === 0 && $maxTicks === 0) {
		return 'Instant';
	}
	if ($minTicks === 0xFFFF || $maxTicks === 0xFFFF) {
		return 'Permanent';
	}

	if ($minTicks === $maxTicks) {
		$text = FormatDurationTicks($maxTicks);
		if ($include_ticks && $maxTicks >= 10) {
			$text .= " ({$maxTicks} ticks)";
		}
		return $text;
	}

	$capLvl = $cap;
	for ($lvl = $minlvl; $lvl <= $cap; $lvl++) {
		if (CalcBuffDuration($lvl, $form, $dur) === $maxTicks) {
			$capLvl = $lvl;
			break;
		}
	}

	$minText = FormatDurationTicks($minTicks);
	$maxText = FormatDurationTicks($maxTicks);
	$out = "{$minText} @L{$minlvl} to {$maxText} @L{$capLvl}";
	if ($include_ticks) {
		$out .= " ({$minTicks}–{$maxTicks} ticks)";
	}
	return $out;
}
function SpecialAttacks($specialstr) {
	global $specialattack;
	$specials = explode("^", (string)$specialstr);
	$result = array();
	foreach ($specials as $valuestr) {
		$values = explode(",", $valuestr);
		if (isset($specialattack[$values[0]])) {
			$result[] = $specialattack[$values[0]];
		}
	}
	return implode(", ", $result);
}
function price($price) {
	$res = "";
	$sep = "";
	$p = $g = $s = 0;
	if ($price >= 1000) {
		$p = floor($price / 1000);
		$price -= $p * 1000;
	}
	if ($price >= 100) {
		$g = floor($price / 100);
		$price -= $g * 100;
	}
	if ($price >= 10) {
		$s = floor($price / 10);
		$price -= $s * 10;
	}
	$c = $price;
	if ($p > 0) {
		$res = $p . "p";
		$sep = " ";
	}
	if ($g > 0) {
		$res .= $sep . $g . "g";
		$sep = " ";
	}
	if ($s > 0) {
		$res .= $sep . $s . "s";
		$sep = " ";
	}
	if ($c > 0) {
		$res .= $sep . $c . "c";
	}
	return $res;
}
function sign($val) {
	if ($val > 0) {
		return "+$val";
	} else {
		return $val;
	}
}
function WriteDate($d) {
	return date("F d, Y", $d);
}
function isinteger($val) {
	return (intval($val) == $val);
}
function CanThisNPCDoubleAttack($class, $level) { // mob.cpp
	if ($level > 26) {
		return true;
	} #NPC over lvl 26 all double attack
	switch ($class) {
		case 0: # monks and warriors
		case 1:
		case 20:
		case 26:
		case 27:
			if ($level < 15) {
				return false;
			}
			break;
		case 9: # rogues
		case 28:
			if ($level < 16) {
				return false;
			}
			break;
		case 4: # rangers
		case 23:
		case 5: # shadowknights
		case 24:
		case 3: # paladins
		case 22:
			if ($level < 20) {
				return false;
			}
			break;
	}
	return false;
}

// Automatically format and populate the table based on the query
function AutoDataTable($Query) {
  global $db;
	$result = mysqli_query($db, $Query);
	if (!$result) {
		message_die('functions.php', 'AutoDataTable', $Query, mysqli_error($db));
	}
	$columns = mysqli_num_fields($result);
	echo "<table border=0 width=100%><thead>";
	$RowClass = "lr";
	###Automatically Generate the column names from the Table
	for ($i = 0; $i < $columns; $i++) {
		echo "<th class='menuh'>" . ucfirstwords(str_replace('_', ' ', mysqli_field_name($result, $i))) . " </th>";
	}
	echo "</tr></thead><tbody>";
	while ($row = mysqli_fetch_array($result)) {
		echo "<tr class='" . $RowClass . "'>";
		for ($i = 0; $i < $columns; $i++) {
			echo "<td>" . $row[$i] . "</td>";
		}
		echo "</tr>";
		if ($RowClass == "lr") {
			$RowClass = "dr";
		} else {
			$RowClass = "lr";
		}
	}
	echo "</tbody></table>";
}
function Pagination($targetpage, $page, $total_pages, $limit, $adjacents) {

	/* Setup page vars for display. */
	if ($page == 0) {
		$page = 1;
	}					//if no page var is given, default to 1.
	$prev = $page - 1;							//previous page is page - 1
	$next = $page + 1;							//next page is page + 1
	$lastpage = ceil($total_pages / $limit);		//lastpage is = total pages / items per page, rounded up.
	$lpm1 = $lastpage - 1;						//last page minus 1

	$pagination = "";
	if ($lastpage > 1) {
		$pagination .= "<div class=\"pagination\">";
		//previous button
		if ($page > 1) {
			$pagination .= "<a href=\"$targetpage?page=$prev\">previous</a>";
		} else {
			$pagination .= "<span class=\"disabled\">previous</span>";
		}

		//pages
		if ($lastpage < 7 + ($adjacents * 2)) {	//not enough pages to bother breaking it up
			for ($counter = 1; $counter <= $lastpage; $counter++) {
				if ($counter == $page) {
					$pagination .= "<span class=\"current\">$counter</span>";
				} else {
					$pagination .= "<a href=\"$targetpage?page=$counter\">$counter</a>";
				}
			}
		} elseif ($lastpage > 5 + ($adjacents * 2)) {	//enough pages to hide some
			//close to beginning; only hide later pages
			if ($page < 1 + ($adjacents * 2)) {
				for ($counter = 1; $counter < 4 + ($adjacents * 2); $counter++) {
					if ($counter == $page) {
						$pagination .= "<span class=\"current\">$counter</span>";
					} else {
						$pagination .= "<a href=\"$targetpage?page=$counter\">$counter</a>";
					}
				}
				$pagination .= "...";
				$pagination .= "<a href=\"$targetpage?page=$lpm1\">$lpm1</a>";
				$pagination .= "<a href=\"$targetpage?page=$lastpage\">$lastpage</a>";
			}
			//in middle; hide some front and some back
			elseif ($lastpage - ($adjacents * 2) > $page && $page > ($adjacents * 2)) {
				$pagination .= "<a href=\"$targetpage?page=1\">1</a>";
				$pagination .= "<a href=\"$targetpage?page=2\">2</a>";
				$pagination .= "...";
				for ($counter = $page - $adjacents; $counter <= $page + $adjacents; $counter++) {
					if ($counter == $page) {
						$pagination .= "<span class=\"current\">$counter</span>";
					} else {
						$pagination .= "<a href=\"$targetpage?page=$counter\">$counter</a>";
					}
				}
				$pagination .= "...";
				$pagination .= "<a href=\"$targetpage?page=$lpm1\">$lpm1</a>";
				$pagination .= "<a href=\"$targetpage?page=$lastpage\">$lastpage</a>";
			}
			//close to end; only hide early pages
			else {
				$pagination .= "<a href=\"$targetpage?page=1\">1</a>";
				$pagination .= "<a href=\"$targetpage?page=2\">2</a>";
				$pagination .= "...";
				for ($counter = $lastpage - (2 + ($adjacents * 2)); $counter <= $lastpage; $counter++) {
					if ($counter == $page) {
						$pagination .= "<span class=\"current\">$counter</span>";
					} else {
						$pagination .= "<a href=\"$targetpage?page=$counter\">$counter</a>";
					}
				}
			}
		}

		//next button
		if ($page < $counter - 1) {
			$pagination .= "<a href=\"$targetpage?page=$next\">next</a>";
		} else {
			$pagination .= "<span class=\"disabled\">next</span>";
		}
		$pagination .= "</div>\n";
	}
	return $pagination;
}

function getPetFocus($id)
{
	$power = 0;
	$max_level = 0;
	$min_level = 0;
	$pet_type = "";
	switch($id)
	{
	case 20508: // Symbol of Ancient Summoning
		$power = 25;
		$max_level = 60;
		$min_level = 40;
		$pet_type = "All";
		break;
	case 28144: // Gloves of Dark Summoning
		$power = 20;
		$max_level = 60;
		$min_level = 40;
		$pet_type = "All";
		break;
	case 11571: // Encyclopedia Necrotheurgia
		$power = 10;
		$max_level = 48;
		$min_level = 40;
		$pet_type = "Necro";
		break;
	case 11569: // Staff of Elemental Mastery: Water
		$power = 10;
		$max_level = 48;
		$min_level = 40;
		$pet_type = "Water";
		break;
	case 11567: // Staff of Elemental Mastery: Earth
		$power = 10;
		$max_level = 48;
		$min_level = 40;
		$pet_type = "Earth";
		break;
	case 11566: // Staff of Elemental Mastery: Fire
		$power = 10;
		$max_level = 48;
		$min_level = 40;
		$pet_type = "Fire";
		break;
	case 11568: // Staff of Elemental Mastery: Air
		$power = 10;
		$max_level = 48;
		$min_level = 40;
		$pet_type = "Air";
		break;
	case 6360:  // Broom of Trilon
		$power = 5;
		$max_level = 41;
		$min_level = 4;
		$pet_type = "Air";
		break;
	case 6361:  // Shovel of Ponz
		$power = 5;
		$max_level = 41;
		$min_level = 4;
		$pet_type = "Earth";
		break;
	case 6362:  // Torch of Alna
		$power = 5;
		$max_level = 41;
		$min_level = 4;
		$pet_type = "Fire";
		break;
	case 6363:  // Stein of Ulissa
		$power = 5;
		$max_level = 41;
		$min_level = 4;
		$pet_type = "Water";
		break;
	}
	if ($power > 0)
	{
		return "Pet Focus: $pet_type $power (Lvl: $min_level-$max_level)";
	}
	return "";
}

function GetItemRow($id, $name = '') {
	global $db, $tbitems, $DiscoveredItemsOnly, $hide_item_id;
	$redirect = 'items.php';
	if (is_numeric($id)) {
		$column = 'id';
		$value = (string)$id;
	} elseif (is_string($name) && $name !== '') {
		$column = 'Name';
		$value = str_replace('_', ' ', $name);
		$redirect .= '?iname=' . rawurlencode($name) . '&isearch=true';
	} else {
		header("Location: $redirect");
		exit();
	}

	$value = mysqli_real_escape_string($db, $value);
	$query = "SELECT $tbitems.* FROM $tbitems WHERE $tbitems.$column = '$value'";
	if ($DiscoveredItemsOnly) {
		$query .= " AND EXISTS (SELECT 1 FROM discovered_items WHERE discovered_items.item_id = $tbitems.id)";
	}
	foreach ($hide_item_id as $hiddenId) {
		$query .= " AND $tbitems.id != " . (int)$hiddenId;
	}
	$query .= " LIMIT 2";
	$result = mysqli_query($db, $query) or message_die('item.php', 'MYSQL_QUERY', $query, mysqli_error($db));
	if (mysqli_num_rows($result) == 1) {
		return mysqli_fetch_array($result);
	}
	header("Location: $redirect");
	exit();
}

// Function to build item stats tables
// Used for item.php as well as for tooltips for items
function BuildItemStats($item, $show_name_icon) {
	global $db, $dbitypes, $dam2h, $dbbagtypes, $dbskills, $icons_url, $tbspells, $dbiracenames, $dbelements, $dbbodytypes, $dbbardskills, $expansion;

	$html_string = "";
	if ($show_name_icon) {
		$html_string .= "<h4 style='margin-top:0'>" . $item["Name"] . "</h4></td>";
		$html_string .= "<img src='" . $icons_url . "item_" . $item["icon"] . ".gif' align='right' valign='top'/>";
	}

	// Add the Lore string if any. This isn't displayed in game.
	$lorestr = ltrim($item["lore"], "#*");
	if ($lorestr != $item["Name"] && strlen($lorestr))
	{
		$html_string .= "Item Lore: $lorestr\n";
	}

	// In game, top line is any of MAGIC, LORE ITEM, ARTIFACT, NO DROP, NORENT.
	$line = array();
	if ($item["magic"] == 1) {
		array_push($line, "MAGIC ITEM");
	}
	$i = 0;
	if (($item["lore"][$i] ?? '') === '*') {
		$i++;
		array_push($line, "LORE ITEM");
	}
	if (($item["lore"][$i] ?? '') === '#') {
		array_push($line, "ARTIFACT");
	}
	if ($item["nodrop"] == 0) {
		array_push($line, "NO DROP");
	}
	if ($item["norent"] == 0) {
		array_push($line, "NORENT");
	}
	// Print and clear
	// This line is always present even if empty
	$html_string .= implode(" ", $line) . "\n";
	$line = array();

	// Items that are not books
	if ($item["itemclass"] == 0)
	{
		// Don't display POWER SOURCE
		$slots = $item["slots"] & ~(1<<21);
		// Slot: PRIMARY
		if ($slots > 0) {
			$html_string .= "Slot: " . getslots($slots) . "\n";
		}

		// EXPENDABLE Charges: XX
		if ($item["maxcharges"] > 0) {
			if ($item["clicktype"] == 3) {
				array_push($line, "EXPENDABLE");
			}
			if ($item["itemtype"] == 14)
			{
				array_push($line, "This is a meal.", "(".$item["casttime"].")");
			}
			else if ($item["itemtype"] == 15)
			{
				array_push($line, "This is a drink.", "(".$item["casttime"].")");
			}
			else
			{
				array_push($line, "Charges:", $item["maxcharges"]);
			}
			$html_string .= "" . implode(" ", $line) . "\n";
			$line = array();
		}

		// Skill: Xyz Delay
		$TypeString = "";
		switch ($item["itemtype"]) {
			case 0: // 1HS
			case 2: // 1HP
			case 3: // 1HB
			case 45: // H2H
			case 5: // Archery
			case 1: // 2hs
			case 4: // 2hb
			case 35: // 2hp
				$TypeString = "Skill";
				array_push($line, "Skill:");
				array_push($line, $dbitypes[$item["itemtype"]]);
				break;
		}
		if ($item["delay"]) {
			array_push($line, "Atk Delay:");
			array_push($line, $item["delay"]);
		}
		if (count($line)) {
			$html_string .= implode(" ", $line) . "\n";
			$line = array();
		}

		// Level Needed:
		// Skill: Alteration
		// Mana Cost: ##
		if (($item["scrolleffect"] > 0) && ($item["scrolleffect"] < 65535)) {
			$manacost = 0;
			$skill = 0;
			$query = "SELECT mana, skill FROM $tbspells WHERE id=" . $item["scrolleffect"];
			$QueryResult = mysqli_query($db, $query);
			if ($QueryResult !== false && mysqli_num_rows($QueryResult) > 0) {
				$rows = mysqli_fetch_array($QueryResult);
				$manacost = $rows["mana"];
				$skill = $rows["skill"];

				$html_string .= "Skill: " . $dbskills[$skill] . "\n";
				$html_string .= "Mana Cost: " . $manacost . "\n";
			}
		}
		
		// DMG, Bonus, AC
		if ($item["damage"] > 0) {
			switch ($item["itemtype"]) {
				case 0: // 1HS
				case 2: // 1HP
				case 3: // 1HB
				case 45: // H2H
				case 5: // Archery
					$dmgbonus = 13; // floor((65-25)/3)  main hand
					break;
				case 1: // 2hs
				case 4: // 2hb
				case 35: // 2hp
					$dmgbonus = $dam2h[$item["delay"]];
					break;
				default:
					$dmgbonus = $item["itemtype"];
			}
			array_push($line, "DMG:", $item["damage"]);
			if ($dmgbonus) {
				array_push($line, "Dmg Bonus:", $dmgbonus);
			}
		}
		if ($item["ac"]) {
			array_push($line, "AC:", $item["ac"]);
			if ($item["itemtype"] == 8)
			{
				array_push($line, "(Shield)");
			}
		}
		if (count($line)) {
			$html_string .= implode(" ", $line) . "\n";
			$line = array();
		}

		// Cold DMG: ##
		if ($dbelements[$item["elemdmgtype"]] != 'Unknown') {
			array_push($line, $dbelements[$item["elemdmgtype"]], "DMG:", $item["elemdmgamt"]);
			$html_string .= implode(" ", $line) . "\n";
			$line = array();
		}

		// Bane DMG: Type ##
		if ($expansion >=3 && $item["banedmgamt"] != 0) {
			$banetarget = "";
			$banetype = "";
			if ($item["banedmgrace"] > 0) {
				$banetarget = $dbiracenames[$item["banedmgrace"]];
				$banetype = "Race";
			} else if ($item["banedmgbody"] > 0) {
				$banetarget = $dbbodytypes[$item["banedmgbody"]];
				$banetype = "Body";
			}
			array_push($line, "Bane DMG:", $banetarget, sign($item["banedmgamt"]), "($banetype)");
			$html_string .= implode(" ", $line) . "\n";
			$line = array();
		}

		// #Skill Mod
		if ($expansion >=3 && ($item["skillmodtype"] > 0) && ($item["skillmodvalue"] != 0)) {
			$html_string .= "Skill Mod: " . $dbskills[$item["skillmodtype"]] . " " . sign($item["skillmodvalue"]) . "%\n";
		}

		// Bard Skill
		if ($item["bardtype"] > 0) {
			$val = ($item["bardvalue"] * 10) - 100;
			$html_string .= $dbitypes[$item["bardtype"]] . " (" . sign($val) . "%)";
		}


		// STR: # DEX: # STA: # CHA: # WIS: # INT: # AGI: # HP: # MANA: #
		if ($item["astr"])
			array_push($line, "STR:", signred($item["astr"]));
		if ($item["adex"])
			array_push($line, "DEX:", signred($item["adex"]));
		if ($item["asta"])
			array_push($line, "STA:", signred($item["asta"]));
		if ($item["acha"])
			array_push($line, "CHA:", signred($item["acha"]));
		if ($item["awis"])
			array_push($line, "WIS:", signred($item["awis"]));
		if ($item["aint"])
			array_push($line, "INT:", signred($item["aint"]));
		if ($item["aagi"])
			array_push($line, "AGI:", signred($item["aagi"]));
		if ($item["hp"])
			array_push($line, "HP:", signred($item["hp"]));
		if ($item["mana"])
			array_push($line, "MANA:", signred($item["mana"]));
		if (count($line)) {
			$html_string .= implode(" ", $line) . "\n";
			$line = array();
		}

		# SV FIRE: # SV DISEASE: # SV COLD: # SV MAGIC: # SV POISON: #
		if ($item["fr"])
			array_push($line, "SV FIRE:", signred($item["fr"]));
		if ($item["dr"])
			array_push($line, "SV DISEASE:", signred($item["dr"]));
		if ($item["cr"])
			array_push($line, "SV COLD:", signred($item["cr"]));
		if ($item["mr"])
			array_push($line, "SV MAGIC:", signred($item["mr"]));
		if ($item["pr"])
			array_push($line, "SV POISON:", signred($item["pr"]));
		if (count($line)) {
			$html_string .= implode(" ", $line) . "\n";
			$line = array();
		}

		// Recommended level of ##. Required level of ##.
		if ($item["reclevel"] > 0) {
			array_push($line, "Recommended level of " . $item["reclevel"] . ".");
		}
		if ($item["reqlevel"] > 0) {
			array_push($line, "Required level of " . $item["reqlevel"] . ".");
		}
		if (count($line)) {
			$html_string .= implode(" ", $line) . "\n";
			$line = array();
		}

		// Effect: 
		if (($item["proceffect"] > 0) && ($item["proceffect"] != $item["worneffect"] && $item["worntype"] != 2)) {
			$spellname = htmlspecialchars(GetFieldByQuery("name", "SELECT name FROM $tbspells WHERE id=" . $item["proceffect"]), ENT_QUOTES);
			$spellid = (int)$item["proceffect"];
			// Proc effects scale with the wearer's level (Proc.Level is only the requirement).
			$proclevel = (int)($item["proclevel"] ?: $item["proclevel2"]);
			if (!$proclevel) {
				$proclevel = 1;
			}
			array_push($line, "Effect:", "<a href='spell.php?id=$spellid' data-spell-id='$spellid'>$spellname</a>", "(Combat)");
			array_push($line, "(Lvl: " . $proclevel . ")");
			$procrate = 100 + $item["procrate"];
			array_push($line, "(Rate: $procrate%)");
			$html_string .= implode(" ", $line) . "\n";
			$line = array();
		}

		if (($item["worneffect"] > 0 || $item["proceffect"] > 0) && $item["worntype"] == 2) {
			$effect = (int)($item["worneffect"] ?: $item["proceffect"]);
			$spellname = htmlspecialchars(GetFieldByQuery("name", "SELECT name FROM $tbspells WHERE id=" . $effect), ENT_QUOTES);
			$wornlevel = (int)$item["wornlevel"];
			$lvlQuery = $wornlevel > 0 ? "&level=$wornlevel" : "";
			$lvlAttr = $wornlevel > 0 ? " data-spell-level='$wornlevel'" : "";
			array_push($line, "Effect:", "<a href='spell.php?id=$effect$lvlQuery' data-spell-id='$effect'$lvlAttr>$spellname</a>", "(Worn)");
			if ($item["worneffect"] == 998) {
				$haste = $wornlevel + 1;
				array_push($line, "(" . $haste . "%)");
			} else {
				array_push($line, "(Lvl: " . $wornlevel . ")");
			}
			$html_string .= implode(" ", $line) . "\n";
			$line = array();
		}

		// Focus Effect
		if (($expansion >= 3) && ($item["focuseffect"] > 0) && ($item["focuseffect"] < 65535)) {
			$spellname = htmlspecialchars(GetFieldByQuery("name", "SELECT name FROM $tbspells WHERE id=" . $item["focuseffect"]), ENT_QUOTES);
			$effect = (int)$item["focuseffect"];
			// Focus effects scale with the wearer's level, not the item's focuslevel.
			array_push($line, "Focus Effect:", "<a href='spell.php?id=$effect' data-spell-id='$effect'>$spellname</a>");
			$html_string .= implode(" ", $line) . "\n";
			$line = array();
		}

		// Effect: Allure (Casting Time: Instant)
		// Effect: Divine Aura (Must Equip. Casting Time: 1.0)
		// Effect: Identify (Casting Time: 4.0)
		if (($item["clickeffect"] > 0) && ($item["clickeffect"] < 65535)) {
			$spellname = htmlspecialchars(GetFieldByQuery("name", "SELECT name FROM $tbspells WHERE id=" . $item["clickeffect"]), ENT_QUOTES);
			$effect = (int)$item["clickeffect"];
			// Only tiered potions (spell 49 or 1252-1266) use the item's clicklevel as caster level.
			// Other clickies scale with the user's level; clicklevel is just the requirement.
			$isTieredPotion = ($effect == 49 || ($effect >= 1252 && $effect <= 1266));
			$clicklevel = $isTieredPotion ? (int)$item["clicklevel"] : 0;
			$lvlQuery = $clicklevel > 0 ? "&level=$clicklevel" : "";
			$lvlAttr = $clicklevel > 0 ? " data-spell-level='$clicklevel'" : "";
			array_push($line, "Effect:", "<a href='spell.php?id=$effect$lvlQuery' data-spell-id='$effect'$lvlAttr>$spellname</a>");

			if ($item["clicktype"] == 4) {
				array_push($line, "(Must Equip. Casting Time:");
			} else if ($item["clicktype"] == 5) {
				array_push($line, "(Class Only. Casting Time:");
			} else {
				array_push($line, "(Casting Time:");
			}

			if ($item["casttime"] > 0) {
				array_push($line, ($item["casttime"] / 1000) . ")");
			} else {
				array_push($line, "Instant)");
			}
	    
			if ($item["clicklevel"] > 0) {
				array_push($line, "(Lvl", $item["clicklevel"] . ")");
			}
			$html_string .= implode(" ", $line) . "\n";
			$line = array();
		}

		// WT: ## Range: ## Size: ##
		array_push($line, "WT:", $item["weight"]/10);
		if ($item["range"] > 0) {
			array_push($line, "Range:", $item["range"]);
		}
		array_push($line, "Size:", getsize($item["size"]));
		$html_string .= implode(" ", $line) . "\n";
		$line = array();

		// Class: XXX YYY ZZZ
		$html_string .= "Class: " . getclasses($item["classes"]) . "\n";

		// Race: XXX YYY ZZZ
		$html_string .= "Race: " . getraces($item["races"]) . "\n";

		$ItemPrice = $item["price"];
		$ItemValue = "";
		$Platinum = 0;
		$Gold = 0;
		$Silver = 0;
		$Copper = 0;

		if ($ItemPrice > 1000) {
			$Platinum = ((int)($ItemPrice / 1000));
		}

		if (($ItemPrice - ($Platinum * 1000)) > 100) {
			$Gold = ((int)(($ItemPrice - ($Platinum * 1000)) / 100));
		}

		if (($ItemPrice - ($Platinum * 1000) - ($Gold * 100)) > 10) {
			$Silver = ((int)(($ItemPrice - ($Platinum * 1000) - ($Gold * 100)) / 10));
		}

		if (($ItemPrice - ($Platinum * 1000) - ($Gold * 100) - ($Silver * 10)) > 0) {
			$Copper = ($ItemPrice - ($Platinum * 1000) - ($Gold * 100) - ($Silver * 10));
		}

		// $ItemValue .= "Value: ";
		// $ItemValue .= $Platinum." <img src='" . $icons_url . "item_644.gif' width='14' height='14'/> ".
		//                   $Gold." <img src='" . $icons_url . "item_645.gif' width='14' height='14'/> ".
		//                 $Silver." <img src='" . $icons_url . "item_646.gif' width='14' height='14'/> ".
		//                 $Copper." <img src='" . $icons_url . "item_647.gif' width='14' height='14'/>";
		// $html_string .= $ItemValue ."\n";


		if (($item["scrolleffect"] > 0) && ($item["scrolleffect"] < 65535)) {
			array_push($line, "Level Needed:", $item["scrolllevel"] . "-" . $item["scrolllevel2"]);
			$effect = $item["scrolleffect"];
			$html_string .= "Spell Scroll Effect: <a href='spell.php?id=$effect' data-spell-id='$effect'>" . GetFieldByQuery("name", "SELECT name FROM $tbspells WHERE id=" . $item["scrolleffect"]) . "</a>\n";
		}

	}
	// Bags
	else if ($item["itemclass"] == 1)
	{
		// Container:
		$html_string .= "Container: CLOSED\n";

		// WT: ## Weight Reduction ##%
		array_push($line, "WT:", $item["weight"]/10);
		array_push($line, "Weight Reduction:", $item["bagwr"] . "%");
		$html_string .= implode(" ", $line) . "\n";
		$line = array();

		// Capacity: ## Size Capacity: XXX
		array_push($line, "Capacity:", $item["bagslots"]);
		array_push($line, "Size Capacity:", getsize($item["bagsize"]));
		$html_string .= implode(" ", $line) . "\n";
		$line = array();

		if (array_key_exists($item["bagtype"], $dbbagtypes)) {
			$html_string .= " Trade Skill Container: " . $dbbagtypes[$item["bagtype"]] . "\n";
		}
	}
	// Books
	else if ($item["itemclass"] == 2)
	{
		$html_string .= "The Book is closed.";
	}

	if ($item["deity"] > 0) {
		$html_string .= "<strong>Deity:</strong> " . gedeities($item["deity"]) . "\n";
	}

	return $html_string;
}

function debug($data) {
	print "<pre>";
	print "Admin Debug Panel:\r\n";
	print print_r($data);
	print "</pre>";
}
function isadmin() {
	global $admin;
	if ($_SERVER['REMOTE_ADDR'] === $admin) {
		return true;
	}
	return false;
}
function admindebug($content) {
	if (isadmin()) {
		debug($content);
	}
}

function getcookie($name, $default) {
	return isset($_COOKIE[$name]) ? $_COOKIE[$name] : $default;
}

function contentflagfilter() {
	global $contentflags;
	$cf = array();
	foreach($contentflags as $key=>$value) {
		if ($value) {
			array_push($cf, "'".$key."'");
		}
	}
	return implode(",", $cf);
}

function gatefilter($tables) {
	global $expansion;
	$filter = "";
	$cf = contentflagfilter();

	foreach($tables as $table) {
		if ($table == "zone") {
			$filter .="
				AND $table.expansion <= $expansion";
		} else {
			if (strlen("$cf")) {
				$filter .="
					AND ($table.content_flags IS NULL OR $table.content_flags IN ($cf))
					AND ($table.content_flags_disabled IS NULL OR $table.content_flags_disabled NOT IN ($cf))";
			}
			$filter .="
				AND ($table.min_expansion = -1 OR $table.min_expansion <= $expansion)
				AND ($table.max_expansion = -1 OR $table.max_expansion >= $expansion)";
		}
	}
	return $filter;
}

function HasSpawnTable($npcID)
{
    global $db, $tbspawnentry, $tbspawn2, $tbzones;
    $spawnfilter = gatefilter(array($tbspawnentry, $tbspawn2, $tbzones));
    $spawnquery = "SELECT $tbspawn2.spawngroupID FROM $tbspawnentry JOIN $tbspawn2 ON $tbspawn2.spawngroupID = $tbspawnentry.spawngroupID JOIN $tbzones ON $tbzones.zoneidnumber = $npcID DIV 1000 WHERE $tbspawn2.zone = $tbzones.short_name AND npcID = $npcID $spawnfilter;";
    $spawnresult = mysqli_query($db, $spawnquery) or message_die('item.php', 'MYSQL_QUERY', $query, mysqli_error($db));
    $nospawn = "";
    return (mysqli_num_rows($spawnresult) > 0);
}
