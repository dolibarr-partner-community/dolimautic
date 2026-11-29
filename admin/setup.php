<?php
/* Copyright (C) 2004-2017  Laurent Destailleur     <eldy@users.sourceforge.net>
 * Copyright (C) 2024       Frédéric France         <frederic.france@free.fr>
 * Copyright (C) 2025		T. Negre <tnegre@opendsi.fr>
 * Copyright (C) 2026		Open-DSI <info@open-dsi.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    dolimautic/admin/setup.php
 * \ingroup dolimautic
 * \brief   Setup page: Mautic connection, synchronisation settings, connection test (RF21)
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
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
dol_include_once('/dolimautic/lib/dolimautic.lib.php');
dol_include_once('/dolimautic/class/mauticclient.class.php');
dol_include_once('/dolimautic/class/dolimautictracking.class.php');
dol_include_once('/dolimautic/class/dolimauticsegment.class.php');
dol_include_once('/dolimautic/class/dolimauticlock.class.php');

$langs->loadLangs(array('admin', 'companies', 'errors', 'dolimautic@dolimautic'));

$action = GETPOST('action', 'aZ09');

if (!isModEnabled('dolimautic')) {
	accessforbidden();
}
if (!$user->admin) {	// a setup page changes the behaviour for every user: administrators only (decision D3)
	accessforbidden();
}

/*
 * Actions
 */

if ($action == 'updatesettings') {
	$allowLocal = getDolGlobalInt('DOLIMAUTIC_ALLOW_LOCAL_URL') === 1;
	$url = MauticClient::normalizeBaseUrl(GETPOST('DOLIMAUTIC_URL', 'alphanohtml'));
	$clientId = GETPOST('DOLIMAUTIC_CLIENT_ID', 'alphanohtml');
	$secret = GETPOST('DOLIMAUTIC_CLIENT_SECRET', 'password');	// raw: never printed back, never logged
	$includeSub = GETPOSTINT('DOLIMAUTIC_INCLUDE_SUBCATEGORIES') ? '1' : '0';
	$fields = array_values(array_intersect(array_keys(dolimauticFieldLabels()), (array) GETPOST('DOLIMAUTIC_FIELDS', 'array:aZ09')));
	$batch = GETPOST('DOLIMAUTIC_BATCH_SIZE', 'alphanohtml');	// not 'int': "abc" must be refused, not turned into 0
	$originCategory = GETPOSTINT('DOLIMAUTIC_ORIGIN_CATEGORY');	// -1 or 0 = none: created automatically
	$importEnabled = GETPOSTINT('DOLIMAUTIC_IMPORT_ENABLED') ? '1' : '0';
	$importFrom = dol_mktime(0, 0, 0, GETPOSTINT('importfrommonth'), GETPOSTINT('importfromday'), GETPOSTINT('importfromyear'), 'tzuserrel');
	$urlChoice = GETPOST('confirmurlchange', 'aZ09');	// 'sameinstance' or 'newinstance', answered in the dialog of the form

	$previousUrl = getDolGlobalString('DOLIMAUTIC_URL');
	// Emptying the address only stops the module: the next address is compared to the one used before (DOLIMAUTIC_LAST_URL)
	$urlAction = DolimauticRules::urlChangeAction(DolimauticRules::referenceUrl($previousUrl, getDolGlobalString('DOLIMAUTIC_LAST_URL')), $url, $urlChoice);
	$instanceChanged = ($urlAction === 'reset');
	// The form offers a day only: the stored date and time stays while the day shown is not changed (first save after activation included)
	$previousImportFrom = getDolGlobalString('DOLIMAUTIC_IMPORT_FROM');
	$previousDayStart = 0;
	if ($previousImportFrom !== '') {
		$prevTs = strtotime($previousImportFrom.' UTC');
		$previousDayStart = (int) dol_mktime(0, 0, 0, (int) dol_print_date($prevTs, '%m', 'tzuserrel'), (int) dol_print_date($prevTs, '%d', 'tzuserrel'), (int) dol_print_date($prevTs, '%Y', 'tzuserrel'), 'tzuserrel');
	}

	$errors = array();
	$scheme = (string) parse_url($url, PHP_URL_SCHEME);
	$urlToCheck = $allowLocal ? str_replace('_', '-', $url) : $url;	// bench only: a Docker service name (mautic_web) has an underscore, which FILTER_VALIDATE_URL refuses
	if ($url !== '' && (!filter_var($urlToCheck, FILTER_VALIDATE_URL) || !($scheme === 'https' || ($allowLocal && $scheme === 'http')))) {
		$errors[] = $langs->trans('DolimauticErrorUrl');
	}
	if (!preg_match('/^[0-9]+$/', $batch) || (int) $batch < 1 || (int) $batch > 200) {	// 200 = Mautic api_batch_max_limit by default
		$errors[] = $langs->trans('DolimauticErrorBatchSize', 1, 200);
	}
	if ($originCategory > 0) {
		$cat = new Categorie($db);
		if ($cat->fetch($originCategory) <= 0 || (int) $cat->type !== (int) $cat->MAP_ID[Categorie::TYPE_CONTACT]) {
			$errors[] = $langs->trans('DolimauticErrorOriginCategory');
		}
	}
	if ($importEnabled === '1' && $importFrom === '') {
		$errors[] = $langs->trans('DolimauticErrorImportFrom');
	}
	if ($urlAction === 'confirm') {	// the server accepts only one of the two answers of the dialog
		$errors[] = $langs->trans('DolimauticErrorUrlChangeNotConfirmed');
	}
	if ($urlAction === 'token' || $urlAction === 'reset') {
		try {
			if ((new DolimauticLock($db))->isHeld()) {
				$errors[] = $langs->trans('DolimauticAlreadyRunning');	// a run going on would mix both instances
			}
		} catch (DolimauticException $e) {
			$errors[] = $langs->trans('Error');
		}
	}

	if ($errors) {
		setEventMessages(null, $errors, 'errors');	// nothing saved
	} else {
		$values = array(
			'DOLIMAUTIC_URL' => $url,
			'DOLIMAUTIC_CLIENT_ID' => $clientId,
			'DOLIMAUTIC_INCLUDE_SUBCATEGORIES' => $includeSub,
			'DOLIMAUTIC_FIELDS' => DolimauticRules::fieldsSetting($fields),	// "email" when none: an empty value would bring the default back
			'DOLIMAUTIC_BATCH_SIZE' => (string) (int) $batch,
			'DOLIMAUTIC_IMPORT_ENABLED' => $importEnabled,
		);
		$values['DOLIMAUTIC_ORIGIN_CATEGORY'] = $originCategory > 0 ? (string) $originCategory : '';	// empty deletes the constant
		if ($importFrom !== '') {
			$values['DOLIMAUTIC_IMPORT_FROM'] = DolimauticRules::importFromToSave($previousImportFrom, (int) $importFrom, $previousDayStart);
		}
		if ($secret !== '') {
			$values['DOLIMAUTIC_CLIENT_SECRET'] = $secret;	// suffix _SECRET: encrypted with dolEncrypt() by dolibarr_set_const()
		}
		$error = 0;
		$db->begin();
		// Another Mautic or another client: the cached token belongs to the old one
		if (($url !== getDolGlobalString('DOLIMAUTIC_URL') || $clientId !== getDolGlobalString('DOLIMAUTIC_CLIENT_ID') || $secret !== '')
			&& dolibarr_del_const($db, 'DOLIMAUTIC_TOKEN_KEY', $conf->entity) < 0) {
			$error++;
		}
		foreach ($values as $name => $value) {
			if (dolibarr_set_const($db, $name, $value, 'chaine', 0, '', $conf->entity) < 0) {
				$error++;
			}
		}
		// Address emptied: remember the one in use, so that typing another one later still asks which Mautic it is
		if ($url === '' && $previousUrl !== '') {
			if (dolibarr_set_const($db, 'DOLIMAUTIC_LAST_URL', $previousUrl, 'chaine', 0, '', $conf->entity) < 0) {
				$error++;
			}
		} elseif ($url !== '' && getDolGlobalString('DOLIMAUTIC_LAST_URL') !== '' && dolibarr_del_const($db, 'DOLIMAUTIC_LAST_URL', $conf->entity) < 0) {
			$error++;
		}
		// RF17: moving the import date resets the import cursor, otherwise an earlier date would never be read
		if (isset($values['DOLIMAUTIC_IMPORT_FROM']) && $values['DOLIMAUTIC_IMPORT_FROM'] !== $previousImportFrom
			&& dolibarr_del_const($db, 'DOLIMAUTIC_CURSOR_CREATED', $conf->entity) < 0) {
			$error++;
		}
		// Same Mautic at a new address ('token'): only the cached token goes (above), tracking and cursors stay.
		// Another Mautic ('reset'): its contact and segment ids are not those of the old one. Tracking reset (the next pass links every
		// contact by its address, RF12), mappings to check again, both cursors back to the start.
		if ($instanceChanged) {
			try {
				(new DolimauticTracking($db))->resetInstance();
			} catch (DolimauticException $e) {
				$error++;
			}
			if ((new DolimauticSegment($db))->markRecheck() < 0) {
				$error++;
			}
			foreach (array('DOLIMAUTIC_CURSOR_DNC', 'DOLIMAUTIC_CURSOR_CREATED') as $cursor) {
				if (dolibarr_del_const($db, $cursor, $conf->entity) < 0) {
					$error++;
				}
			}
		}
		if ($error) {
			$db->rollback();
			setEventMessages($langs->trans('Error'), null, 'errors');
		} else {
			$db->commit();
			setEventMessages($langs->trans('SetupSaved'), null);
			if ($instanceChanged) {
				dol_syslog('dolimautic: Mautic address changed, tracking reset for entity '.((int) $conf->entity), LOG_NOTICE);
				setEventMessages($langs->trans('DolimauticInstanceReset'), null, 'warnings');
			} elseif ($urlAction === 'token') {
				dol_syslog('dolimautic: Mautic address changed, same instance, tracking kept for entity '.((int) $conf->entity), LOG_NOTICE);
				setEventMessages($langs->trans('DolimauticSameInstanceKept'), null, 'warnings');
			}
		}
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

// Prefix "confirm_": main.inc.php checks the token of this action even on GET; GET is refused anyway, the button posts a form
if ($action == 'confirm_testconnection' && $_SERVER['REQUEST_METHOD'] === 'POST') {
	if (getDolGlobalString('DOLIMAUTIC_URL') === '' || getDolGlobalString('DOLIMAUTIC_CLIENT_ID') === '' || getDolGlobalString('DOLIMAUTIC_CLIENT_SECRET') === '') {
		setEventMessages($langs->trans('DolimauticErrorNotConfigured'), null, 'errors');
		header('Location: '.$_SERVER['PHP_SELF']);
		exit;
	}
	try {
		MauticClient::fromConf()->testConnection();
		setEventMessages($langs->trans('DolimauticConnectionOk'), null);
	} catch (DolimauticTransportException $e) {
		dol_syslog('dolimautic: connection test failed: '.$e->getMessage(), LOG_WARNING);	// technical cause (HTTP code, network message), never the secret
		setEventMessages($langs->trans($e->langKeyWithCode(), $e->httpCode()), null, 'errors');	// HTTP code of Mautic's answer, if any (acceptance I3)
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

/*
 * View
 */

$form = new Form($db);
llxHeader('', $langs->trans('DolimauticSetup'), '', '', 0, 0, '', '', '', 'mod-dolimautic page-admin-setup');
$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans('BackToModuleList').'</a>';
print load_fiche_titre($langs->trans('DolimauticSetup'), $linkback, 'title_setup');
print dol_get_fiche_head(dolimauticAdminPrepareHead(), 'settings', '', -1, '');

print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" id="dolimautic-settings">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="updatesettings">';
print '<input type="hidden" name="confirmurlchange" id="dolimautic-confirmurlchange" value="">';
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('DolimauticConnection').'</td><td></td></tr>';
print '<tr class="oddeven"><td class="fieldrequired">'.$form->textwithpicto($langs->trans('DolimauticMauticUrl'), $langs->trans('DolimauticMauticUrlHelp')).'</td>';
print '<td><input type="text" name="DOLIMAUTIC_URL" class="minwidth400" value="'.dol_escape_htmltag(getDolGlobalString('DOLIMAUTIC_URL')).'" placeholder="https://"></td></tr>';
print '<tr class="oddeven"><td class="fieldrequired">'.$form->textwithpicto($langs->trans('DolimauticClientId'), $langs->trans('DolimauticClientIdHelp')).'</td>';
print '<td><input type="text" name="DOLIMAUTIC_CLIENT_ID" class="minwidth400" value="'.dol_escape_htmltag(getDolGlobalString('DOLIMAUTIC_CLIENT_ID')).'" autocomplete="off"></td></tr>';
$hasSecret = (getDolGlobalString('DOLIMAUTIC_CLIENT_SECRET') !== '');
print '<tr class="oddeven"><td class="fieldrequired">'.$langs->trans('DolimauticClientSecret').'</td>';
print '<td><input type="password" name="DOLIMAUTIC_CLIENT_SECRET" class="minwidth400" value="" autocomplete="new-password" placeholder="'.dol_escape_htmltag($langs->trans($hasSecret ? 'DolimauticSecretStored' : 'DolimauticSecretNone')).'"></td></tr>';

print '<tr class="liste_titre"><td>'.$langs->trans('DolimauticSyncSettings').'</td><td></td></tr>';
print '<tr class="oddeven"><td>'.$form->textwithpicto($langs->trans('DolimauticIncludeSubcategories'), $langs->trans('DolimauticIncludeSubcategoriesHelp')).'</td><td>'.$form->selectyesno('DOLIMAUTIC_INCLUDE_SUBCATEGORIES', getDolGlobalInt('DOLIMAUTIC_INCLUDE_SUBCATEGORIES'), 1).'</td></tr>';
$selected = DolimauticRules::fieldsFromSetting(getDolGlobalString('DOLIMAUTIC_FIELDS', 'firstname,lastname'));
print '<tr class="oddeven"><td>'.$langs->trans('DolimauticFields').'</td><td>';
foreach (dolimauticFieldLabels() as $key => $labelKey) {
	print '<label class="marginrightonly nowraponall"><input type="checkbox" name="DOLIMAUTIC_FIELDS[]" value="'.$key.'"'.(in_array($key, $selected, true) ? ' checked' : '').'> '.$langs->trans($labelKey).'</label> ';
}
print '</td></tr>';
print '<tr class="oddeven"><td class="fieldrequired">'.$langs->trans('DolimauticBatchSize').'</td>';
print '<td><input type="number" name="DOLIMAUTIC_BATCH_SIZE" class="width75" min="1" max="200" value="'.getDolGlobalInt('DOLIMAUTIC_BATCH_SIZE', 50).'"></td></tr>';
print '<tr class="oddeven"><td>'.$form->textwithpicto($langs->trans('DolimauticOriginCategory'), $langs->trans('DolimauticOriginCategoryHelp')).'</td><td>'.$form->select_all_categories(Categorie::TYPE_CONTACT, getDolGlobalInt('DOLIMAUTIC_ORIGIN_CATEGORY'), 'DOLIMAUTIC_ORIGIN_CATEGORY', 64, 0, 0, 0, 'minwidth300').'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('DolimauticImportEnabled').'</td><td>'.$form->selectyesno('DOLIMAUTIC_IMPORT_ENABLED', getDolGlobalInt('DOLIMAUTIC_IMPORT_ENABLED', 1), 1).'</td></tr>';
$importFromTs = getDolGlobalString('DOLIMAUTIC_IMPORT_FROM') !== '' ? strtotime(getDolGlobalString('DOLIMAUTIC_IMPORT_FROM').' UTC') : '';
print '<tr class="oddeven"><td>'.$langs->trans('DolimauticImportFrom').'</td><td>'.$form->selectDate($importFromTs, 'importfrom', 0, 0, 0, '', 1, 0, 0, '', '', '', '', 1, '', '', 'tzuserrel').'</td></tr>';
print '</table></div>';
print '<div class="center"><input type="submit" class="button button-save" value="'.dol_escape_htmltag($langs->trans('Save')).'"></div>';
print '</form>';

// Another Mautic address: a jQuery UI dialog asks whether it is the same Mautic or another instance before the form is sent
// (the server refuses a change without one of the two answers)
print '<div id="dolimautic-urlchange" title="'.dol_escape_htmltag($langs->trans('DolimauticUrlChangeTitle')).'" class="hideobject">';
print '<p>'.$langs->trans('DolimauticUrlChangeQuestion').'</p>';
print '<p><strong>'.$langs->trans('DolimauticUrlChangeSameInstance').'</strong><br>'.$langs->trans('DolimauticUrlChangeSameInstanceHelp').'</p>';
print '<p><strong>'.$langs->trans('DolimauticUrlChangeNewInstance').'</strong><br>'.$langs->trans('DolimauticUrlChangeNewInstanceHelp').'</p>';
print '</div>';
$jsflags = JSON_HEX_TAG | JSON_HEX_QUOT | JSON_HEX_APOS | JSON_HEX_AMP;
print '<script nonce="'.getNonce().'">
jQuery(function ($) {
	var referenceUrl = '.json_encode(DolimauticRules::referenceUrl(getDolGlobalString('DOLIMAUTIC_URL'), getDolGlobalString('DOLIMAUTIC_LAST_URL')), $jsflags).';
	var $form = $("#dolimautic-settings"), $confirm = $("#dolimautic-confirmurlchange");
	function normalize(v) { return $.trim(v).replace(/\/api\/?$/, "").replace(/\/+$/, ""); }
	function sendWith(choice, dialog) { $confirm.val(choice); $(dialog).dialog("close"); $form.get(0).submit(); }
	$form.on("submit", function (e) {
		var newUrl = normalize($form.find("input[name=DOLIMAUTIC_URL]").val());
		if (referenceUrl === "" || newUrl === "" || newUrl === referenceUrl) {
			return true;
		}
		e.preventDefault();
		$("#dolimautic-urlchange").removeClass("hideobject").dialog({
			modal: true, width: 600, resizable: false, closeOnEscape: true,
			buttons: [
				{text: '.json_encode($langs->transnoentities('DolimauticUrlChangeSameInstance'), $jsflags).', "class": "button", click: function () { sendWith("sameinstance", this); }},
				{text: '.json_encode($langs->transnoentities('DolimauticUrlChangeNewInstance'), $jsflags).', "class": "button", click: function () { sendWith("newinstance", this); }},
				{text: '.json_encode($langs->transnoentities('Cancel'), $jsflags).', "class": "button button-cancel", click: function () { $(this).dialog("close"); }}
			]
		});
	});
});
</script>';

print '<br><form method="POST" action="'.$_SERVER['PHP_SELF'].'" class="inline-block">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="confirm_testconnection">';
print '<input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans('DolimauticTestConnection')).'">';
print '</form>';

print dol_get_fiche_end();
llxFooter();
$db->close();
