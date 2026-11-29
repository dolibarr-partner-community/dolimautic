<?php
/* Copyright (C) 2025		T. Negre <tnegre@opendsi.fr>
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
 * \file    dolimautic/lib/dolimautic.lib.php
 * \ingroup dolimautic
 * \brief   Common functions of Dolimautic
 */

/**
 * Tabs of the admin pages
 *
 * @return array<array{0:string,1:string,2:string}>
 */
function dolimauticAdminPrepareHead()
{
	global $langs, $conf;
	$langs->load('dolimautic@dolimautic');
	$h = 0;
	$head = array();
	$head[$h][0] = dol_buildpath('/dolimautic/admin/setup.php', 1);
	$head[$h][1] = $langs->trans('Settings');
	$head[$h][2] = 'settings';
	$h++;
	$head[$h][0] = dol_buildpath('/dolimautic/admin/about.php', 1);
	$head[$h][1] = $langs->trans('About');
	$head[$h][2] = 'about';
	$h++;
	complete_head_from_modules($conf, $langs, null, $head, $h, 'dolimautic@dolimautic');
	complete_head_from_modules($conf, $langs, null, $head, $h, 'dolimautic@dolimautic', 'remove');
	return $head;
}

/**
 * Tabs of the "Mautic synchronisation" area (Tools menu): each tab only for the users who may open its page (#13)
 *
 * @return array<array{0:string,1:string,2:string}>
 */
function dolimauticSyncPrepareHead()
{
	global $langs, $user;
	$langs->load('dolimautic@dolimautic');
	$h = 0;
	$head = array();
	if ($user->hasRight('dolimautic', 'sync', 'launch')) {
		$head[$h][0] = dol_buildpath('/dolimautic/sync.php', 1).'?mainmenu=tools&leftmenu=dolimautic_sync';
		$head[$h][1] = $langs->trans('DolimauticSyncTab');
		$head[$h][2] = 'sync';
		$h++;
		$head[$h][0] = dol_buildpath('/dolimautic/segments.php', 1).'?mainmenu=tools&leftmenu=dolimautic_sync';
		$head[$h][1] = $langs->trans('DolimauticMappingsPage');
		$head[$h][2] = 'segments';
		$h++;
	}
	if ($user->hasRight('dolimautic', 'control', 'read') && $user->hasRight('societe', 'contact', 'lire')) {
		$head[$h][0] = dol_buildpath('/dolimautic/control.php', 1).'?mainmenu=tools&leftmenu=dolimautic_sync';
		$head[$h][1] = $langs->trans('DolimauticControlList');
		$head[$h][2] = 'control';
		$h++;
	}
	return $head;
}

/**
 * Fields that may be sent (RF6): setting key => core translation key (lang file "companies")
 *
 * @return array<string,string>
 */
function dolimauticFieldLabels()
{
	return array(
		'firstname' => 'Firstname', 'lastname' => 'Lastname', 'phone' => 'PhonePro', 'mobile' => 'PhoneMobile',
		'company' => 'ThirdParty', 'address' => 'Address', 'zip' => 'Zip', 'town' => 'Town', 'country' => 'Country',
	);
}

/**
 * Status badge of a tracking row
 *
 * @param int $status 0, 1, 2 or 9
 * @return string HTML
 */
function dolimauticStatusBadge($status)
{
	global $langs;
	$types = array(0 => 'status1', 1 => 'status4', 2 => 'status6', 9 => 'status8');
	$label = $langs->trans('DolimauticStatus'.((int) $status));
	return dolGetStatus($label, $label, '', $types[(int) $status] ?? 'status0', 1);
}

/**
 * Label of the reason stored in error_msg: translated when it is one of the module's reason codes; else it is the text Mautic gave
 * when refusing the contact, which cannot be translated: shown quoted, as given (the caller escapes it; passed as a parameter of
 * the translation, never as its format, since it may hold "%")
 *
 * @param string $code error_msg of a tracking row
 * @return string Text, not escaped
 */
function dolimauticReasonLabel($code)
{
	global $langs;
	$code = (string) $code;
	if (preg_match('/^[A-Za-z]{1,40}$/', $code) && isset($langs->tab_translate['DolimauticReason'.$code])) {
		return $langs->transnoentitiesnoconv('DolimauticReason'.$code);
	}
	return $code === '' ? '' : $langs->transnoentitiesnoconv('DolimauticReasonMauticText', $code);
}
