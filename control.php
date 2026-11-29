<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * \file    dolimautic/control.php
 * \ingroup dolimautic
 * \brief   Control list: contacts ignored or in error, reason, date, link, "Retry" (RF23)
 */

if (!defined('CSRFCHECK_WITH_TOKEN')) {
	define('CSRFCHECK_WITH_TOKEN', '1');	// "Retry" changes data: the token is required whatever MAIN_SECURITY_CSRF_WITH_TOKEN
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
require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
dol_include_once('/dolimautic/class/dolimauticrules.class.php');
dol_include_once('/dolimautic/class/dolimautictracking.class.php');
dol_include_once('/dolimautic/lib/dolimautic.lib.php');

$langs->loadLangs(array('companies', 'errors', 'dolimautic@dolimautic'));

$action = GETPOST('action', 'aZ09');
$id = GETPOSTINT('id');
$contextpage = 'dolimauticcontrollist';
$search_status = GETPOST('search_status', 'intcomma');
$search_contact = GETPOST('search_contact', 'alphanohtml');
$search_email = GETPOST('search_email', 'alphanohtml');
$limit = GETPOSTINT('limit') ? GETPOSTINT('limit') : $conf->liste_limit;
$sortfield = GETPOST('sortfield', 'aZ09comma');
$sortorder = GETPOST('sortorder', 'aZ09comma');
$page = GETPOSTISSET('pageplusone') ? (GETPOSTINT('pageplusone') - 1) : GETPOSTINT('page');
if (empty($page) || $page < 0 || GETPOST('button_search', 'alpha')) {
	$page = 0;
}
$offset = $limit * $page;
if (!in_array($sortfield, array('c.lastname', 'd.email', 'd.status', 'd.tms'), true)) {
	$sortfield = 'd.tms';
}
if (!in_array(strtoupper((string) $sortorder), array('ASC', 'DESC'), true)) {
	$sortorder = 'DESC';
}

if (!isModEnabled('dolimautic')) {
	http_response_code(403);
	accessforbidden();
}
$permissiontoread = $user->hasRight('dolimautic', 'control', 'read');
$permissiontoretry = $user->hasRight('dolimautic', 'sync', 'launch');
if (!$permissiontoread || !$user->hasRight('societe', 'contact', 'lire') || $user->socid > 0) {
	http_response_code(403);
	accessforbidden();
}

$hookmanager->initHooks(array($contextpage));
$object = new Contact($db);
$tracking = new DolimauticTracking($db);

/*
 * Actions
 */

$parameters = array();
$reshook = $hookmanager->executeHooks('doActions', $parameters, $object, $action);
if ($reshook < 0) {
	setEventMessages($hookmanager->error, $hookmanager->errors, 'errors');
}
if (empty($reshook)) {
	if (GETPOST('button_removefilter_x', 'alpha') || GETPOST('button_removefilter', 'alpha')) {
		$search_status = '';
		$search_contact = '';
		$search_email = '';
	}
	if ($action == 'setretry' && $permissiontoretry && $id > 0) {	// "set" prefix: the token of the link is checked by main.inc.php
		if ($tracking->setRetry($id, $user) > 0) {
			setEventMessages($langs->trans('DolimauticRetryQueued'), null);
		} else {
			setEventMessages($langs->trans('ErrorRecordNotFound'), null, 'errors');
		}
		header('Location: '.$_SERVER['PHP_SELF']);
		exit;
	}
}

/*
 * View
 */

$title = $langs->trans('DolimauticControlList');
llxHeader('', $title, '', '', 0, 0, '', '', '', 'bodyforlist mod-dolimautic page-list');
print load_fiche_titre($langs->trans('DolimauticSyncPage'), '', 'fa-envelope');
print dol_get_fiche_head(dolimauticSyncPrepareHead(), 'control', '', -1, '');	// #13: area "Mautic synchronisation" of the Tools menu

$sql = "SELECT d.rowid, d.fk_socpeople, d.mautic_id, d.email, d.status, d.error_msg, d.tms, c.lastname, c.firstname";
$parameters = array();
$hookmanager->executeHooks('printFieldListSelect', $parameters, $object);
$sql .= $hookmanager->resPrint;
$sql .= " FROM ".$db->prefix()."dolimautic_contact as d";
$sql .= " LEFT JOIN ".$db->prefix()."socpeople as c ON c.rowid = d.fk_socpeople";
$hookmanager->executeHooks('printFieldListFrom', $parameters, $object);
$sql .= $hookmanager->resPrint;
$sql .= " WHERE d.entity IN (".getEntity('dolimauticcontact').")";
// A Mautic contact Dolibarr refused to create has no Dolibarr contact: its row is keyed by -(Mautic id). The others follow the contact visibility.
$sql .= " AND (d.fk_socpeople < 0 OR (c.rowid IS NOT NULL AND c.entity IN (".getEntity('contact').")".$tracking->visibilityWhere($user, 'c')."))";
$sql .= " AND d.status IN (".DolimauticTracking::STATUS_IGNORED.", ".DolimauticTracking::STATUS_ERROR.")";
if ($search_status !== '' && in_array((int) $search_status, array(DolimauticTracking::STATUS_IGNORED, DolimauticTracking::STATUS_ERROR), true)) {
	$sql .= " AND d.status = ".((int) $search_status);
}
if ($search_contact !== '') {
	$sql .= natural_search(array('c.lastname', 'c.firstname'), $search_contact);
}
if ($search_email !== '') {
	$sql .= natural_search('d.email', $search_email);
}
$hookmanager->executeHooks('printFieldListWhere', $parameters, $object);
$sql .= $hookmanager->resPrint;

$nbtotalofrecords = '';
$resqlcount = $db->query(preg_replace('/^SELECT[a-z0-9\._,\s]+FROM/i', 'SELECT COUNT(*) as nb FROM', $sql));
if ($resqlcount) {
	$nbtotalofrecords = (int) $db->fetch_object($resqlcount)->nb;
}
$sql .= $db->order($sortfield, $sortorder).$db->plimit($limit + 1, $offset);
$resql = $db->query($sql);
if (!$resql) {
	dol_syslog($db->lasterror(), LOG_ERR);
	setEventMessages($langs->trans('Error'), null, 'errors');
	print dol_get_fiche_end();
	llxFooter();
	exit;
}
$num = $db->num_rows($resql);

$param = '';
foreach (array('search_status' => $search_status, 'search_contact' => $search_contact, 'search_email' => $search_email) as $k => $v) {
	if ($v !== '') {
		$param .= '&'.$k.'='.urlencode((string) $v);
	}
}
$form = new Form($db);
$checkboxleft = $conf->main_checkbox_left_column;

print '<form method="POST" id="searchFormList" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="list">';
print '<input type="hidden" name="sortfield" value="'.dol_escape_htmltag($sortfield).'">';
print '<input type="hidden" name="sortorder" value="'.dol_escape_htmltag($sortorder).'">';
print '<input type="hidden" name="contextpage" value="'.$contextpage.'">';
print_barre_liste($title, $page, $_SERVER['PHP_SELF'], $param, $sortfield, $sortorder, '', $num, $nbtotalofrecords, 'contact', 0, '', '', $limit, 0, 0, 1);

$moreforfilter = '';
$hookmanager->executeHooks('printFieldPreListTitle', $parameters, $object);
$moreforfilter .= $hookmanager->resPrint;
if ($moreforfilter) {
	print '<div class="liste_titre liste_titre_bydiv centpercent">'.$moreforfilter.'</div>';
}

print '<div class="div-table-responsive"><table class="tagtable nobottomiftotal liste'.($moreforfilter ? ' listwithfilterbefore' : '').'">';
print '<tr class="liste_titre_filter">';
if ($checkboxleft) {
	print '<td class="liste_titre center maxwidthsearch">'.$form->showFilterButtons('left').'</td>';
}
print '<td class="liste_titre"><input type="text" class="flat maxwidth150" name="search_contact" value="'.dol_escape_htmltag($search_contact).'"></td>';
print '<td class="liste_titre"><input type="text" class="flat maxwidth150" name="search_email" value="'.dol_escape_htmltag($search_email).'"></td>';
print '<td class="liste_titre center">'.$form->selectarray('search_status', array(DolimauticTracking::STATUS_IGNORED => $langs->trans('DolimauticStatus2'), DolimauticTracking::STATUS_ERROR => $langs->trans('DolimauticStatus9')), $search_status, 1).'</td>';
print '<td class="liste_titre"></td>';
print '<td class="liste_titre"></td>';
$hookmanager->executeHooks('printFieldListOption', $parameters, $object);
print $hookmanager->resPrint;
if (!$checkboxleft) {
	print '<td class="liste_titre center maxwidthsearch">'.$form->showFilterButtons().'</td>';
}
print '</tr>';

print '<tr class="liste_titre">';
if ($checkboxleft) {
	print getTitleFieldOfList('', 0, $_SERVER['PHP_SELF'], '', '', '', '', $sortfield, $sortorder, 'center maxwidthsearch ');
}
print_liste_field_titre('Contact', $_SERVER['PHP_SELF'], 'c.lastname', '', $param, '', $sortfield, $sortorder);
print_liste_field_titre('Email', $_SERVER['PHP_SELF'], 'd.email', '', $param, '', $sortfield, $sortorder);
print_liste_field_titre('Status', $_SERVER['PHP_SELF'], 'd.status', '', $param, '', $sortfield, $sortorder, 'center ');
print_liste_field_titre('DolimauticReason', $_SERVER['PHP_SELF'], '', '', $param, '', $sortfield, $sortorder);
print_liste_field_titre('Date', $_SERVER['PHP_SELF'], 'd.tms', '', $param, '', $sortfield, $sortorder, 'center ');
$hookmanager->executeHooks('printFieldListTitle', $parameters, $object);
print $hookmanager->resPrint;
if (!$checkboxleft) {
	print getTitleFieldOfList('', 0, $_SERVER['PHP_SELF'], '', '', '', '', $sortfield, $sortorder, 'center maxwidthsearch ');
}
print '</tr>';

$i = 0;
while ($i < min($num, $limit)) {
	$obj = $db->fetch_object($resql);
	$object->id = (int) $obj->fk_socpeople;
	$object->lastname = $obj->lastname;
	$object->firstname = $obj->firstname;
	$fromMautic = ((int) $obj->fk_socpeople < 0);	// refused at import: retried by moving the import date back, not by "Retry"
	$retry = '';
	if ($permissiontoretry && !$fromMautic) {
		$retry = '<a class="butActionSmall" href="'.$_SERVER['PHP_SELF'].'?action=setretry&id='.((int) $obj->rowid).'&token='.newToken().'">'.$langs->trans('DolimauticRetry').'</a>';
	}
	print '<tr class="oddeven">';
	if ($checkboxleft) {
		print '<td class="nowrap center">'.$retry.'</td>';
	}
	if ($fromMautic) {
		$label = dolPrintLabel($langs->transnoentitiesnoconv('DolimauticMauticContact', (int) $obj->mautic_id));
		if (getDolGlobalString('DOLIMAUTIC_URL') !== '') {
			$label = '<a href="'.dolPrintHTMLForAttributeUrl(getDolGlobalString('DOLIMAUTIC_URL').'/s/contacts/view/'.((int) $obj->mautic_id)).'" target="_blank" rel="noopener noreferrer">'.img_picto('', 'globe', 'class="pictofixedwidth"').$label.'</a>';
		}
		print '<td class="tdoverflowmax200">'.$label.'</td>';
	} else {
		print '<td class="tdoverflowmax200">'.$object->getNomUrl(1).'</td>';
	}
	print '<td class="tdoverflowmax200">'.dolPrintLabel((string) $obj->email).'</td>';
	print '<td class="center">'.dolimauticStatusBadge((int) $obj->status).'</td>';
	print '<td class="tdoverflowmax300">'.dolPrintLabel(dolimauticReasonLabel((string) $obj->error_msg)).'</td>';
	print '<td class="center nowraponall">'.dol_print_date($db->jdate($obj->tms), 'dayhour', 'tzuserrel').'</td>';
	$hookmanager->executeHooks('printFieldListValue', array('obj' => $obj), $object);
	print $hookmanager->resPrint;
	if (!$checkboxleft) {
		print '<td class="nowrap center">'.$retry.'</td>';
	}
	print '</tr>';
	$i++;
}
if ($num == 0) {
	print '<tr><td colspan="6"><span class="opacitymedium">'.$langs->trans('NoRecordFound').'</span></td></tr>';
}
print '</table></div></form>';
$db->free($resql);
$hookmanager->executeHooks('printFieldListFooter', $parameters, $object, $action);
print $hookmanager->resPrint;
print dol_get_fiche_end();

llxFooter();
$db->close();
