<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * \file    dolimautic/ajax/sync.php
 * \ingroup dolimautic
 * \brief   One chunk of the synchronisation per request (RF19). Writes data: token checked, never NOCSRFCHECK.
 */

if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}
dol_include_once('/dolimautic/class/dolimauticsync.class.php');

$action = GETPOST('action', 'aZ09');
$step = GETPOST('step', 'aZ09');
$offset = GETPOSTINT('offset');
$runId = GETPOST('run', 'aZ09');

if (!isModEnabled('dolimautic') || !$user->hasRight('dolimautic', 'sync', 'launch')) {	// RF25, D3
	httponly_accessforbidden('Forbidden', 403);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $action !== 'run') {	// POST only; main.inc.php has emptied $action if the token is invalid
	httponly_accessforbidden('Bad request', 400);
}

top_httphead('application/json');
$sync = new DolimauticSync($db);
print json_encode($sync->run($step, max(0, $offset), getDolGlobalInt('DOLIMAUTIC_BATCH_SIZE', 50), $runId));
$db->close();
