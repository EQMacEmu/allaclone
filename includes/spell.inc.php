<?php

/**
 * Formats the description text for a single spell effect slot ($n = 1..12).
 * Returns null if the slot is unused (254) or a CHA/0/100 spacer.
 */
function FormatSpellEffectText($spell, $n, $csv = false, $overrideLevel = 0) {
	global $dbspelleffects, $tbitems, $dbiracenames, $tbspells, $ServerMaxLevel, $dbspelltargets, $dbspellresists;

	$effectId = (int)$spell["effectid$n"];
	$base = (int)$spell["effect_base_value$n"];
	$formula = (int)$spell["formula$n"];
	$maxField = (int)$spell["max$n"];

	// "spacer" effects use the same effectid as CHA (10), have a base value of 0 and a formula of 100 or 0
	$is_spacer = ($effectId === 10 && $base === 0 && ($formula === 100 || $formula === 0));
	if ($effectId === 254 || $is_spacer) {
		return null;
	}

	$overrideLevel = (int)$overrideLevel;
	if ($overrideLevel > 0) {
		$minlvl = $overrideLevel;
		$caplvl = $overrideLevel;
	} else {
		$minlvl = GetSpellMinLevel($spell, $ServerMaxLevel);
		$caplvl = max($minlvl, (int)$ServerMaxLevel);
	}
	$range = CalcSpellEffectRange($spell, $n, $minlvl, $caplvl);
	$min = $range['min'];
	$max = $range['max'];
	$maxlvl = $range['maxlvl'];

	$durationMin = CalcBuffDuration($minlvl, $spell["buffdurationformula"], $spell["buffduration"]);
	$durationMax = CalcBuffDuration($caplvl, $spell["buffdurationformula"], $spell["buffduration"]);
	$isPeriodic = ($durationMax > 0 && $durationMax !== 0xFFFF);

	$effectName = isset($dbspelleffects[$effectId]) ? $dbspelleffects[$effectId] : "Unknown Effect ($effectId)";
	$spellId = isset($spell['id']) ? (int)$spell['id'] : 0;

	// Special handling for tick-ramping/decaying formulas (107, 108, 120, 122)
	if (in_array($formula, array(107, 108, 120, 122), true)) {
		$ticks = $isPeriodic ? $durationMax : 1;
		if ($effectId === 0) {
			// DoT tick damage fires from ticdif=1 through ticdif=$ticks
			$startVal = CalcSpellEffectValue($formula, $base, $maxField, $caplvl, $spellId, 1);
			$endVal = CalcSpellEffectValue($formula, $base, $maxField, $caplvl, $spellId, $ticks);
			$label = ($endVal < 0) ? str_replace("Increase", "Decrease", $effectName) : $effectName;
			$dir = (abs($endVal) >= abs($startVal)) ? "increasing each tick" : "decreasing each tick";
			return $label . " by " . abs($startVal) . " to " . abs($endVal) . " per tick ($dir)";
		}
		if ($effectId === 11) {
			$startVal = CalcSpellEffectValue($formula, $base, $maxField, $caplvl, $spellId, 0);
			$endVal = CalcSpellEffectValue($formula, $base, $maxField, $caplvl, $spellId, max(0, $ticks - 1));
			if ($startVal < 100) {
				return "Decrease Attack Speed by " . (100 - $startVal) . "% to " . max(0, 100 - $endVal) . "% (decreasing each tick)";
			}
			return "Increase Attack Speed by " . ($startVal - 100) . "% to " . max(0, $endVal - 100) . "% (decreasing each tick)";
		}
		$startVal = CalcSpellEffectValue($formula, $base, $maxField, $caplvl, $spellId, 0);
		$endVal = CalcSpellEffectValue($formula, $base, $maxField, $caplvl, $spellId, max(0, $ticks - 1));
		$label = ($startVal < 0) ? str_replace("Increase", "Decrease", $effectName) : $effectName;
		$dir = (abs($endVal) >= abs($startVal)) ? "increasing each tick" : "decreasing each tick";
		return $label . " by " . abs($startVal) . " to " . abs($endVal) . " ($dir)";
	}

	// Special handling for random-range formula (123)
	if ($formula === 123 && $maxField !== 0) {
		$lo = abs($base);
		$hi = abs($maxField);
		if ($lo > $hi) {
			$tmp = $lo;
			$lo = $hi;
			$hi = $tmp;
		}
		$label = ($base < 0) ? str_replace("Increase", "Decrease", $effectName) : $effectName;
		$suffix = ($effectId === 0 && $isPeriodic) ? " per tick" : "";
		return "$label by $lo to $hi{$suffix} (random)";
	}

	$out = '';
	switch ($effectId) {
		case 3: // Increase/Decrease Movement Speed (%)
			if ($max < 0) {
				$out = "Decrease Movement Speed";
				if ($min !== $max) {
					$out .= " by " . abs($min) . "% (L$minlvl) to " . abs($max) . "% (L$maxlvl)";
				} else {
					$out .= " by " . abs($max) . "%";
				}
			} else {
				$out = "Increase Movement Speed";
				if ($min !== $max) {
					$out .= " by $min% (L$minlvl) to $max% (L$maxlvl)";
				} else {
					$out .= " by $max%";
				}
			}
			break;

		case 11: // Decrease OR Increase Attack Speed (70 => -30%, 130 => +30%)
			if ($max < 100) {
				$out = "Decrease Attack Speed";
				if ($min !== $max) {
					$out .= " by " . (100 - $min) . "% (L$minlvl) to " . (100 - $max) . "% (L$maxlvl)";
				} else {
					$out .= " by " . (100 - $max) . "%";
				}
			} else {
				$out = "Increase Attack Speed";
				if ($min !== $max) {
					$out .= " by " . ($min - 100) . "% (L$minlvl) to " . ($max - 100) . "% (L$maxlvl)";
				} else {
					$out .= " by " . ($max - 100) . "%";
				}
			}
			break;

		case 59: // Damage Shield (negative values increase DS in EQ; positive values decrease DS)
			if ($max <= 0) {
				$out = "Increase Damage Shield";
			} else {
				$out = "Decrease Damage Shield";
			}
			if ($min !== $max) {
				$out .= " by " . abs($min) . " (L$minlvl) to " . abs($max) . " (L$maxlvl)";
			} else {
				$out .= " by " . abs($max);
			}
			break;

		case 64: // SpinStun
		case 21: // Stun
			$out = $effectName;
			if ($min !== $max) {
				$out .= " (" . ($min / 1000) . " sec (L$minlvl) to " . ($max / 1000) . " sec (L$maxlvl))";
			} else {
				$out .= " (" . ($max / 1000) . " sec)";
			}
			break;

		case 20: // Blindness
			$out = "$effectName ($max)";
			break;

		case 32: // Summon Item
		case 109: // Summon Item v2
			$out = $effectName;
			$name = GetFieldByQuery("name", "SELECT name FROM $tbitems WHERE id=" . $base);
			if ($name != "" && $csv == false) {
				$out .= " : <a data-item-id=\"$base\" class=\"item-link\" href=\"item.php?id=$base\">$name</a>";
			} else {
				$out .= " : $name";
			}
			break;

		case 87: // Increase Magnification
		case 114: // Increase Agro Multiplier
		case 119: // Increase Haste v3
		case 123: // Increase Spell Damage
		case 124: // Increase Spell Damage
		case 125: // Increase Spell Healing
		case 127: // Increase Spell Haste
		case 128: // Increase Spell Duration
		case 129: // Increase Spell Range
		case 130: // Increase Spell/Bash Hate
		case 131: // Decrease Chance of Using Reagent
		case 132: // Decrease Spell Mana Cost
		case 158: // Increase Chance to Reflect Spell
		case 168: // Increase Melee Mitigation
		case 169: // Increase Chance to Critical Hit
		case 172: // Increase Chance to Avoid Melee
		case 173: // Increase Chance to Riposte
		case 174: // Increase Chance to Dodge
		case 175: // Increase Chance to Parry
		case 176: // Increase Chance to Dual Wield
		case 177: // Increase Chance to Double Attack
		case 180: // Increase Chance to Resist Spell
		case 181: // Increase Chance to Resist Fear Spell
		case 183: // Increase All Skills Skill Check
		case 184: // Increase Chance to Hit With all Skills
		case 185: // Increase All Skills Damage Modifier
		case 186: // Increase All Skills Minimum Damage Modifier
		case 188: // Increase Chance to Block
		case 200: // Increase Proc Modifier
		case 201: // Increase Range Proc Modifier
		case 216: // Increase Accuracy
		case 227: // Reduce Skill Timer
		case 266: // Add Attack Chance
		case 273: // Increase Critical Dot Chance
		case 294: // Increase Critical Spell Chance
			$label = ($max < 0) ? str_replace("Increase", "Decrease", $effectName) : $effectName;
			$out = $label;
			if ($min !== $max) {
				$out .= " by " . abs($min) . "% (L$minlvl) to " . abs($max) . "% (L$maxlvl)";
			} else {
				$out .= " by " . abs($max) . "%";
			}
			break;

		case 98: // Increase Haste v2
			$minHaste = $min - 100;
			$maxHaste = $max - 100;
			if ($minHaste !== $maxHaste) {
				$out = "$effectName by {$minHaste}% (L$minlvl) to {$maxHaste}% (L$maxlvl)";
			} else {
				$out = "$effectName by {$maxHaste}%";
			}
			break;

		case 15: // Increase/Decrease Mana per tick
			$label = ($max < 0) ? str_replace("Increase", "Decrease", $effectName) : $effectName;
			$out = $label;
			if ($isPeriodic) {
				if ($min !== $max) {
					$out .= " by " . abs($min) . " (L$minlvl) to " . abs($max) . " (L$maxlvl) per tick (total " . abs($min * $durationMin) . " to " . abs($max * $durationMax) . ")";
				} else {
					$totalNote = ($durationMin === $durationMax)
						? "total " . abs($max * $durationMax)
						: "total " . abs($max * $durationMin) . " to " . abs($max * $durationMax);
					$out .= " by " . abs($max) . " per tick ($totalNote)";
				}
			} elseif ($durationMax === 0xFFFF) {
				$out .= " by " . abs($max) . " per tick";
			} else {
				if ($min !== $max) {
					$out .= " by " . abs($min) . " (L$minlvl) to " . abs($max) . " (L$maxlvl)";
				} else {
					$out .= " by " . abs($max);
				}
			}
			break;

		case 100: // Increase Hitpoints v2 per tick (HoT)
			$label = ($max < 0) ? str_replace("Increase", "Decrease", $effectName) : $effectName;
			$out = $label;
			if ($isPeriodic) {
				if ($min !== $max) {
					$out .= " by " . abs($min) . " (L$minlvl) to " . abs($max) . " (L$maxlvl) per tick (total " . abs($min * $durationMin) . " to " . abs($max * $durationMax) . ")";
				} else {
					$totalNote = ($durationMin === $durationMax)
						? "total " . abs($max * $durationMax)
						: "total " . abs($max * $durationMin) . " to " . abs($max * $durationMax);
					$out .= " by " . abs($max) . " per tick ($totalNote)";
				}
			} else {
				$out .= " by " . abs($max) . " per tick";
			}
			break;

		case 30: // Frenzy Radius
		case 86: // Reaction Radius
			$out = $effectName . " (" . $base . "/" . $spell["effect_limit_value$n"] . ")";
			break;

		case 22: // Charm
		case 23: // Fear
		case 31: // Mesmerize
			$capLevel = ($maxField > 0) ? $maxField : (int)$spell["effect_limit_value$n"];
			$out = $effectName;
			if ($capLevel > 0) {
				$out .= " up to level $capLevel";
			}
			break;

		case 33: // Summon Pet:
		case 71: // Summon Skeleton Pet (SE_NecPet):
		case 106: // Summon Warder:
		case 108: // Summon Familiar:
		case 113: // Summon Horse:
		case 152: // Summon Pets:
			$out = $effectName;
			if ($csv == false) {
				$out .= " <a href=\"pet.php?name=" . urlencode($spell["teleport_zone"]) . "\">" . htmlspecialchars($spell["teleport_zone"], ENT_QUOTES, 'UTF-8') . "</a>";
			} else {
				$out .= " : " . $spell["teleport_zone"];
			}
			break;

		case 13: // See Invisible
		case 18: // Pacify
		case 25: // Bind Affinity
		case 26: // Gate
		case 28: // Invisibility versus Undead
		case 29: // Invisibility versus Animals
		case 40: // Invulnerability
		case 41: // Destroy Target
		case 42: // Shadowstep
		case 44: // Lycanthropy
		case 52: // Sense Undead
		case 53: // Sense Summoned
		case 54: // Sense Animals
		case 56: // True North
		case 57: // Levitate
		case 61: // Identify
		case 65: // Infravision
		case 66: // UltraVision
		case 67: // Eye of Zomm
		case 68: // Reclaim Energy (SE_ReclaimPet)
		case 73: // Bind Sight
		case 74: // Feign Death
		case 75: // Voice Graft
		case 76: // Sentinel
		case 77: // Locate Corpse
		case 82: // Summon PC
		case 90: // Cloak
		case 93: // Stop Rain
		case 94: // Make Fragile (Delete if combat)
		case 95: // Sacrifice
		case 96: // Silence
		case 99: // Root
		case 101: // Complete Heal (with duration)
		case 103: // Call Pet
		case 104: // Translocate target to their bind point
		case 105: // Anti-Gate
		case 115: // Food/Water
		case 117: // Make Weapons Magical
		case 141: // Limit: Instant spells only
		case 150: // Death Save - Restore Partial Health
		case 151: // Suspend Pet - Lose Buffs and Equipment
		case 154: // Remove Detrimental
		case 156: // Illusion: Target
		case 178: // Lifetap from Weapon Damage
		case 179: // Instrument Modifier
		case 182: // Hundred Hands Effect
		case 194: // Fade
		case 195: // Stun Resist
		case 205: // Rampage
		case 206: // Area of Effect Taunt
		case 299: // Wake the Dead
		case 311: // Limit: Combat Skills Not Allowed
		case 314: // Fixed Duration Invisibility
			$out = $effectName;
			break;

		case 135: // Limit: Resist
			$resistId = abs($base);
			$type = isset($dbspellresists[$resistId]) ? $dbspellresists[$resistId] : "Resist $resistId";
			$restriction = $base < 0 ? "excluded" : "allowed";
			$out = "$effectName ($type $restriction)";
			break;

		case 137: // Limit: Effect
			$id = abs($base);
			if (!$id) {
				$out = "$effectName (Hitpoints allowed)";
			} else {
				$name = isset($dbspelleffects[$id]) ? $dbspelleffects[$id] : "Effect $id";
				$restriction = $base < 0 ? "excluded" : "allowed";
				$out = "$effectName ({$name} {$restriction})";
			}
			break;

		case 138: // Limit: Spell Type
			$type = $base ? "Beneficial" : "Detrimental";
			$out = "$effectName ($type only)";
			break;

		case 139: // Limit: Spell
			$targetSpellId = abs($base);
			$name = GetFieldByQuery("Name", "SELECT Name FROM $tbspells WHERE id=$targetSpellId");
			$restriction = ($base > 0) ? "included" : "excluded";
			if ($csv == false && $name != "") {
				$out = "$effectName (<a href=\"spell.php?id=$targetSpellId\">$name</a> $restriction)";
			} else {
				$out = "$effectName ($name $restriction)";
			}
			break;

		case 58: // Illusion:
			$raceName = isset($dbiracenames[$base]) ? $dbiracenames[$base] : $base;
			$out = $effectName . $raceName;
			break;

		case 63: // Memblur
		case 120: // Set Healing Effectiveness
		case 330: // Critical Damage Mob
			$out = "$effectName ($max%)";
			break;

		case 81: // Resurrect
			$out = "$effectName and restore {$base}% experience";
			break;

		case 84: // Toss Up
			$value = -$base;
			$out = "$effectName ($value)";
			break;

		case 83: // Teleport
		case 88: // Evacuate
		case 145: // Teleport v2
			$out = $effectName;
			if ($csv == false) {
				$out .= " <a href=\"zone.php?name=" . urlencode($spell["teleport_zone"]) . "\">" . htmlspecialchars($spell["teleport_zone"], ENT_QUOTES, 'UTF-8') . "</a>";
			} else {
				$out .= " : " . $spell["teleport_zone"];
			}
			break;

		case 85: // Add Proc:
		case 289: // Improved Spell Effect:
		case 323: // Add Defensive Proc:
			$name = GetFieldByQuery("name", "SELECT name FROM $tbspells WHERE id=$base");
			if ($csv == false) {
				$out = $effectName . "<a href=\"spell.php?id=$base\">$name</a>";
			} else {
				$out = "$effectName : $name";
			}
			break;

		case 89: // Increase Player Size
			$minSize = $min - 100;
			$maxSize = $max - 100;
			$label = ($maxSize < 0) ? str_replace("Increase", "Decrease", $effectName) : $effectName;
			if ($minSize !== $maxSize) {
				$out = "$label by " . abs($minSize) . "% (L$minlvl) to " . abs($maxSize) . "% (L$maxlvl)";
			} else {
				$out = "$label by " . abs($maxSize) . "%";
			}
			break;

		case 27: // Cancel Magic
		case 134: // Limit: Max Level
		case 157: // Spell-Damage Shield
			$out = "$effectName ($max)";
			break;

		case 121: // Reverse Damage Shield
			$out = "$effectName (-" . abs($max) . ")";
			break;

		case 91: // Summon Corpse
			$out = "$effectName (max level $max)";
			break;

		case 136: // Limit: Target
			$targetVal = $max;
			if ($targetVal < 0) {
				$targetVal = -$targetVal;
				$v = " excluded";
			} else {
				$v = "";
			}
			$targetName = isset($dbspelltargets[$targetVal]) ? $dbspelltargets[$targetVal] : "Target $targetVal";
			$out = "$effectName ($targetName$v)";
			break;

		case 140: // Limit: Min Duration
			$minSec = $min * 6;
			$maxSec = $max * 6;
			if ($minSec !== $maxSec) {
				$out = "$effectName ($minSec sec (L$minlvl) to $maxSec sec (L$maxlvl))";
			} else {
				$out = "$effectName ($maxSec sec)";
			}
			break;

		case 143: // Limit: Min Casting Time
			if ($min !== $max) {
				$out = "$effectName (" . ($min / 1000) . " sec (L$minlvl) to " . ($max / 1000) . " sec (L$maxlvl))";
			} else {
				$out = "$effectName (" . ($max / 1000) . " sec)";
			}
			break;

		case 148: // Stacking: Block new spell
		case 149: // Stacking: Overwrite existing spell
			$targetSlot = $formula;
			if ($targetSlot > 199) {
				$targetSlot -= 200;
			}
			$targetEffName = isset($dbspelleffects[$base]) ? $dbspelleffects[$base] : "Effect $base";
			$out = "$effectName if slot $targetSlot is effect '$targetEffName' and < $maxField";
			break;

		case 147: // Increase Hitpoints (%)
			$label = ($max < 0) ? str_replace("Increase", "Decrease", $effectName) : $effectName;
			$out = "$label by " . $spell["effect_limit_value$n"] . " (" . abs($max) . "% max)";
			break;

		case 153: // Balance Party Health
			$out = "$effectName ($max% penalty)";
			break;

		case 110: // Increase Chance to Hit by XX% with Archery
			$out = "Increase Chance to Hit by {$base}% with Archery.";
			break;

		case 0: // In/Decrease Hitpoints (direct damage, heal, DoT, or regen)
			$label = ($max < 0) ? str_replace("Increase", "Decrease", $effectName) : $effectName;
			$out = $label;
			if ($isPeriodic) {
				if ($min !== $max) {
					$out .= " by " . abs($min) . " (L$minlvl) to " . abs($max) . " (L$maxlvl) per tick (total " . abs($min * $durationMin) . " to " . abs($max * $durationMax) . ")";
				} else {
					$totalNote = ($durationMin === $durationMax)
						? "total " . abs($max * $durationMax)
						: "total " . abs($max * $durationMin) . " to " . abs($max * $durationMax);
					$out .= " by " . abs($max) . " per tick ($totalNote)";
				}
			} else {
				if ($min !== $max) {
					$out .= " by " . abs($min) . " (L$minlvl) to " . abs($max) . " (L$maxlvl)";
				} else {
					$out .= " by " . abs($max);
				}
			}
			break;

		case 1: // Increase AC
		case 2: // Increase ATK
		case 4: // Increase STR
		case 5: // Increase DEX
		case 6: // Increase AGI
		case 7: // Increase STA
		case 8: // Increase INT
		case 9: // Increase WIS
		case 10: // Increase CHA
		case 19: // Increase Faction
		case 35: // Increase Disease Counter
		case 36: // Increase Poison Counter
		case 46: // Increase Fire Resist
		case 47: // Increase Cold Resist
		case 48: // Increase Poison Resist
		case 49: // Increase Disease Resist
		case 50: // Increase Magic Resist
		case 55: // Increase Absorb Damage
		case 69: // Increase Max Hitpoints
		case 78: // Increase Absorb Magic Damage
		case 79: // Increase HP when cast
		case 92: // Increase Hate
		case 97: // Increase Mana Pool
		case 111: // Increase All Resists
		case 112: // Increase Effective Casting Level
		case 116: // Decrease Curse Counter
		case 118: // Increase Singing Skill
		case 159: // Decrease Stats
		case 167: // Pet Power Increase
		case 192: // Increase Hate
		default:
			$label = ($max < 0) ? str_replace("Increase", "Decrease", $effectName) : $effectName;
			$out = $label;
			if ($min !== $max) {
				$out .= " by " . abs($min) . " (L$minlvl) to " . abs($max) . " (L$maxlvl)";
			} else {
				$out .= " by " . abs($max);
			}
			break;
	}

	return $out;
}

function SpellDescription($spell, $n, $csv = false, $overrideLevel = 0) {
	$text = FormatSpellEffectText($spell, $n, $csv, $overrideLevel);
	if ($text === null) {
		return;
	}
	if ($csv === true) {
		print ",," . $text . "\n";
	} else {
		print "<li>$n: $text</li>";
	}
}
