<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * \file    dolimautic/sync.php
 * \ingroup dolimautic
 * \brief   Page "Synchronisation Mautic" (Tools menu): runs the synchronisation chunk by chunk with a progress bar (RF19, RF25)
 */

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
dol_include_once('/dolimautic/lib/dolimautic.lib.php');

$langs->loadLangs(array('dolimautic@dolimautic'));

if (isModEnabled('dolimautic') && !$user->hasRight('dolimautic', 'sync', 'launch') && $user->hasRight('dolimautic', 'control', 'read')) {
	// #13: the menu entry "Mautic synchronisation" is shown to the control readers too; they land on the control list
	header('Location: '.dol_buildpath('/dolimautic/control.php', 1).'?mainmenu=tools&leftmenu=dolimautic_sync');
	exit;
}
if (!isModEnabled('dolimautic') || !$user->hasRight('dolimautic', 'sync', 'launch')) {
	http_response_code(403);	// accessforbidden() prints the page but leaves the status at 200
	accessforbidden();
}

llxHeader('', $langs->trans('DolimauticSyncPage'), '', '', 0, 0, '', '', '', 'mod-dolimautic page-sync');
print load_fiche_titre($langs->trans('DolimauticSyncPage'), '', 'fa-envelope');
print dol_get_fiche_head(dolimauticSyncPrepareHead(), 'sync', '', -1, '');
print '<div class="opacitymedium marginbottomonly">'.$langs->trans('DolimauticSyncPageHelp').'</div>';

print '<div id="dolimautic-sync" class="margintoponly">';
print '<button type="button" class="button" id="dolimautic-syncnow">'.dol_escape_htmltag($langs->trans('DolimauticSyncNow')).'</button>';
print ' <progress id="dolimautic-progress" value="0" max="1" class="hideobject"></progress> <span id="dolimautic-step" class="opacitymedium"></span>';
print '<div id="dolimautic-bilan" class="margintoponly"></div>';
print '</div>';
$steps = array();
foreach (DolimauticSync::STEPS as $s) {
	$steps[$s] = $langs->transnoentities('DolimauticStep'.$s);
}
$stats = array();
foreach (DolimauticSync::STAT_KEYS as $k) {
	$stats[$k] = $langs->transnoentities('DolimauticStat'.$k);
}
$jsflags = JSON_HEX_TAG | JSON_HEX_QUOT | JSON_HEX_APOS | JSON_HEX_AMP;
print '<script nonce="'.getNonce().'">
jQuery(function ($) {
	var url = '.json_encode(dol_buildpath('/dolimautic/ajax/sync.php', 1), $jsflags).';
	var token = '.json_encode(currentToken(), $jsflags).';
	var steps = '.json_encode($steps, $jsflags).';
	var stats = '.json_encode($stats, $jsflags).';
	var doneLabel = '.json_encode($langs->transnoentities('DolimauticSyncDone'), $jsflags).';
	var failLabel = '.json_encode($langs->transnoentities('DolimauticSyncFailed'), $jsflags).';
	var $btn = $("#dolimautic-syncnow"), $bar = $("#dolimautic-progress"), $step = $("#dolimautic-step"), $bilan = $("#dolimautic-bilan");
	function showBilan(b) {
		$bilan.empty();
		$.each(stats, function (k, label) {
			if (b && b[k]) { $bilan.append($("<div>").text(label + " : " + b[k])); }
		});
	}
	function end() { $btn.prop("disabled", false); $step.text(""); }
	function call(step, offset, run) {
		$.ajax({url: url, type: "POST", dataType: "json", data: {action: "run", step: step, offset: offset, run: run, token: token}})
			.done(function (r) {
				var total = r.total || 0, processed = (r.bilan && r.bilan.processed) || 0;
				if (total > 0) { $bar.attr("max", total).val(Math.min(processed, total)); }
				$step.text(steps[r.step] || "");
				showBilan(r.bilan);
				if (r.error) { $.jnotify(r.error, "error", true); end(); return; }
				if (r.done) { $bar.val($bar.attr("max")); $.jnotify(doneLabel, "ok"); end(); return; }
				call(r.step, r.offset, r.run);
			})
			.fail(function () { $.jnotify(failLabel, "error", true); end(); });
	}
	$btn.on("click", function () {
		$btn.prop("disabled", true);
		$bilan.empty();
		$bar.removeClass("hideobject").attr("max", 1).val(0);
		call("start", 0, "");
	});
});
</script>';

print dol_get_fiche_end();
llxFooter();
$db->close();
