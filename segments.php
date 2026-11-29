<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * \file    dolimautic/segments.php
 * \ingroup dolimautic
 * \brief   Page "Mappings" (Tools > Mautic synchronisation): contact category -> Mautic segment (RF1, RF22, RF30, #13)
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
require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
dol_include_once('/dolimautic/lib/dolimautic.lib.php');
dol_include_once('/dolimautic/class/mauticclient.class.php');
dol_include_once('/dolimautic/class/dolimauticsegment.class.php');

$langs->loadLangs(array('categories', 'dolimautic@dolimautic'));

$action = GETPOST('action', 'aZ09');
$confirm = GETPOST('confirm', 'alpha');
$id = GETPOSTINT('id');
$fkCategory = GETPOSTINT('fk_category');
$segmentId = GETPOSTINT('mautic_segment_id');

// #13: the mappings belong to whoever launches the synchronisation (right "Launch"), viewing as well as adding and deleting
$permissiontoadd = $user->hasRight('dolimautic', 'sync', 'launch');
if (!isModEnabled('dolimautic') || !$permissiontoadd || $user->socid > 0) {
	http_response_code(403);	// accessforbidden() prints the page but leaves the status at 200
	accessforbidden();
}

$mapping = new DolimauticSegment($db);

// Segments read on Mautic: the list offered and the status of each mapping (RF22, RF30)
$segments = null;
$segmentsError = '';
try {
	$segments = MauticClient::fromConf()->listSegments();
} catch (DolimauticTransportException $e) {
	$segmentsError = $langs->transnoentities('DolimauticSegmentsCause');
	dol_syslog('dolimautic segments tab: listing failed: '.$e->getMessage(), LOG_WARNING);	// technical detail, never a secret
}

/*
 * Actions
 */

if ($action == 'addmapping' && $permissiontoadd) {	// POST, token checked by main.inc.php
	$cat = new Categorie($db);
	if ($fkCategory <= 0 || $cat->fetch($fkCategory) <= 0 || (int) $cat->type !== (int) $cat->MAP_ID[Categorie::TYPE_CONTACT]) {
		setEventMessages($langs->trans('ErrorFieldRequired', $langs->transnoentities('DolimauticCategory')), null, 'errors');
	} elseif ($segments === null || !isset($segments[$segmentId])) {
		setEventMessages($langs->trans('ErrorFieldRequired', $langs->transnoentities('DolimauticSegment')), null, 'errors');
	} else {
		$r = $mapping->create($user, $fkCategory, $segmentId, $segments[$segmentId]);
		if ($r === -2) {
			setEventMessages($langs->trans('DolimauticMappingExists'), null, 'warnings');
		} elseif ($r < 0) {
			setEventMessages($langs->trans('Error'), null, 'errors');
		} else {
			setEventMessages($langs->trans('DolimauticMappingAdded'), null);
		}
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}
if ($action == 'confirm_deletemapping' && $confirm == 'yes' && $permissiontoadd) {
	if ($mapping->delete($id) > 0) {
		setEventMessages($langs->trans('DolimauticMappingDeleted'), null);
	} else {
		setEventMessages($langs->trans('Error'), null, 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

if ($segments !== null) {
	$mapping->refreshStatus($segments);
}

/*
 * View
 */

$form = new Form($db);
llxHeader('', $langs->trans('DolimauticMappingsPage'), '', '', 0, 0, '', '', '', 'mod-dolimautic page-segments');
print load_fiche_titre($langs->trans('DolimauticSyncPage'), '', 'fa-envelope');
print dol_get_fiche_head(dolimauticSyncPrepareHead(), 'segments', '', -1, '');

if ($action == 'deletemapping') {
	print $form->formconfirm($_SERVER['PHP_SELF'].'?id='.$id, $langs->trans('DolimauticDeleteMapping'), $langs->trans('DolimauticConfirmDeleteMapping'), 'confirm_deletemapping', '', 0, 1);
}
if ($segmentsError !== '') {
	print '<div class="error">'.img_warning().' '.dolPrintLabel($langs->transnoentitiesnoconv('DolimauticSegmentsUnavailable', $segmentsError)).'</div>';
}

print load_fiche_titre($langs->trans('DolimauticMappings'), '', '');
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('DolimauticCategory').'</td><td>'.$langs->trans('DolimauticSegment').'</td><td>'.$langs->trans('Status').'</td><td></td></tr>';
$rows = $mapping->fetchAll();
if (!$rows) {
	print '<tr class="oddeven"><td colspan="4"><span class="opacitymedium">'.$langs->trans('DolimauticNoMapping').'</span></td></tr>';
}
foreach ((array) $rows as $row) {
	$catLabel = $langs->trans('DolimauticCategoryMissing');
	if ($row['category_label'] !== null) {
		$cat = new Categorie($db);
		$cat->fetch($row['fk_category']);
		// full path, each label escaped (print_all_ways() prints them raw): homonyms in two branches stay distinguishable
		$catLabel = dolPrintLabel($row['category_label']);
		$allWays = $cat->get_all_ways();
		if (!empty($allWays[0])) {
			$parts = array();
			foreach ($allWays[0] as $level) {
				$parts[] = dolPrintLabel($level->label);
			}
			$catLabel = implode(' &gt;&gt; ', $parts);
		}
	}
	print '<tr class="oddeven">';
	print '<td>'.($row['category_label'] === null ? img_warning().' ' : '').$catLabel.'</td>';
	print '<td>'.dolPrintLabel($row['mautic_segment_name']).' <span class="opacitymedium">#'.$row['mautic_segment_id'].'</span></td>';
	$statusLabels = array(DolimauticSegment::STATUS_MISSING => 'DolimauticSegmentMissing', DolimauticSegment::STATUS_RECHECK => 'DolimauticSegmentRecheck');
	print '<td>'.(isset($statusLabels[$row['status']]) ? img_warning().' '.$langs->trans($statusLabels[$row['status']]) : '').'</td>';
	print '<td class="right">';
	if ($permissiontoadd) {
		print '<a class="reposition" href="'.$_SERVER['PHP_SELF'].'?action=deletemapping&id='.$row['rowid'].'&token='.newToken().'">'.img_delete($langs->trans('DolimauticDeleteMapping')).'</a>';
	}
	print '</td></tr>';
}
print '</table></div>';

if ($permissiontoadd && $segments !== null) {
	print '<br><form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="addmapping">';
	print '<table class="noborder centpercent"><tr class="oddeven"><td>';
	print $form->select_all_categories(Categorie::TYPE_CONTACT, '', 'fk_category', 64, 0, 0, 0, 'minwidth300');
	print '</td><td>';
	print $form->selectarray('mautic_segment_id', $segments, '', 1, 0, 0, '', 0, 0, 0, '', 'minwidth300');
	print '</td><td class="right"><input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans('DolimauticAddMapping')).'"></td></tr></table>';
	print '</form>';
}

print dol_get_fiche_end();
llxFooter();
$db->close();
