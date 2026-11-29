<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * \file    dolimautic/class/actions_dolimautic.class.php
 * \ingroup dolimautic
 * \brief   Line "Mautic" on the contact card (RF24)
 */
require_once DOL_DOCUMENT_ROOT.'/core/class/commonhookactions.class.php';

/**
 * Hooks of Dolimautic
 */
class ActionsDolimautic extends CommonHookActions
{
	/** @var DoliDB */
	public $db;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Contact card, view mode: synchronisation state, date of last send, link to Mautic
	 *
	 * @param array<string,mixed> $parameters  Hook parameters
	 * @param CommonObject        $object      Contact
	 * @param string              $action      Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int 0
	 */
	public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
	{
		global $user, $langs;
		if (!$this->isContext($parameters, 'contactcard') || in_array($action, array('create', 'edit'), true) || empty($object->id)) {
			return 0;
		}
		if (!isModEnabled('dolimautic') || !$user->hasRight('dolimautic', 'control', 'read')) {	// RF26
			return 0;
		}
		dol_include_once('/dolimautic/class/dolimauticrules.class.php');
		dol_include_once('/dolimautic/class/dolimautictracking.class.php');
		dol_include_once('/dolimautic/lib/dolimautic.lib.php');
		$langs->load('dolimautic@dolimautic');
		try {
			$row = (new DolimauticTracking($this->db))->fetchByContact((int) $object->id);
		} catch (DolimauticException $e) {
			return 0;
		}
		$html = '<span class="opacitymedium">'.$langs->trans('DolimauticNotTracked').'</span>';
		if ($row !== null) {
			$html = dolimauticStatusBadge($row['status']);
			if ($row['status'] === DolimauticTracking::STATUS_IGNORED || $row['status'] === DolimauticTracking::STATUS_ERROR) {
				$html .= ' <span class="opacitymedium">'.dolPrintLabel(dolimauticReasonLabel($row['error_msg'])).'</span>';
			}
			if ($row['date_sync']) {
				$html .= ' <span class="opacitymedium">'.$langs->trans('DolimauticLastSync', dol_print_date($row['date_sync'], 'dayhour', 'tzuserrel')).'</span>';
			}
			if ($row['mautic_id'] > 0 && getDolGlobalString('DOLIMAUTIC_URL') !== '') {
				$url = rtrim(getDolGlobalString('DOLIMAUTIC_URL'), '/').'/s/contacts/view/'.((int) $row['mautic_id']);
				$html .= ' <a href="'.dolPrintHTMLForAttributeUrl($url).'" target="_blank" rel="noopener noreferrer">'.img_picto('', 'globe', 'class="pictofixedwidth"').$langs->trans('DolimauticOpenInMautic').'</a>';
			}
		}
		$this->resprints .= '<tr><td class="titlefield">'.$langs->trans('DolimauticCardLabel').'</td><td>'.$html.'</td></tr>';
		return 0;
	}
}
