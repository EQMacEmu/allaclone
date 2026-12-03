<?php

include('./includes/constantes.php');
include('./includes/config.php');
include($includes_dir . 'mysql.php');
include($includes_dir . 'functions.php');
include($includes_dir . 'spell.inc.php');

$id    = isset($_GET['id']) ? sql_int($_GET['id'], 0) : 0;
$level = isset($_GET['level']) ? sql_int($_GET['level'], 0) : 0;
if ($level < 0) {
	$level = 0;
} elseif ($level > 255) {
	$level = 255;
}

$spell = ($id > 0) ? getspell($id) : false;
if ($spell) {
	print '<ol>';
	OutputEffects($level);
	print '</ol>';
}
?>
