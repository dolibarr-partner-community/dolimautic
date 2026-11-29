<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * \file    dolimautic/class/dolimauticcontacts.class.php
 * \ingroup dolimautic
 * \brief   Writes on the Dolibarr contacts for the return flow: "no email" (RF14), creation from Mautic (RF15), category "Mautic origin" (D6)
 */

require_once __DIR__.'/dolimautictracking.class.php';

/**
 * Dolibarr side of the return from Mautic; the engine injects a fake of it in the unit suite
 */
class DolimauticContacts
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * "Do not send emails" on an address, the core way: Dolibarr keeps it in llx_mailing_unsubscribe, keyed by the address (entity of the
	 * session), so one line covers every contact with that address (RF14). Never lifted by the module.
	 *
	 * @param string $address Email as stored in Dolibarr
	 * @return bool true when the address was marked by this call, false when it already was
	 * @throws DolimauticException
	 */
	public function markNoEmail(string $address): bool
	{
		require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
		$contact = new Contact($this->db);
		$contact->email = $address;
		if ($contact->getNoEmail() < 0) {
			throw new DolimauticException('database');
		}
		if (!empty($contact->no_email)) {
			return false;
		}
		if ($contact->setNoEmail(1) <= 0) {
			dol_syslog('dolimautic: no-email marking failed: '.$contact->error, LOG_ERR);
			throw new DolimauticException('database');
		}
		return true;
	}

	/**
	 * Contact created from a Mautic contact (RF15): category "Mautic origin" plus the given ones; "no email" if Mautic has a do-not-contact
	 *
	 * @param array{id:int,email:string,firstname:string,lastname:string,phone:string,mobile:string,dnc:bool} $mc Mautic contact
	 * @param int[]                                                                                           $categoryIds Categories mapped to the segments of the contact
	 * @return int Contact id, <= 0 on error
	 */
	public function createFromMautic(array $mc, array $categoryIds): int
	{
		global $user;
		require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
		require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
		$c = new Contact($this->db);
		foreach (DolimauticRules::contactFromMautic($mc) as $field => $value) {	// cut to the core column lengths: strict mode refuses longer
			$c->$field = $value;
		}
		$c->statut = 1;
		$id = $c->create($user);
		if ($id <= 0) {
			dol_syslog('dolimautic: creation of Mautic contact #'.((int) $mc['id']).' refused: '.$c->error, LOG_ERR);	// core error text, no contact data
			return -1;
		}
		foreach (array_unique(array_filter(array_merge(array($this->originCategoryId()), $categoryIds))) as $catId) {
			$cat = new Categorie($this->db);
			if ($cat->fetch($catId) <= 0) {
				continue;	// mapped category deleted since: nothing to attach
			}
			$r = $cat->add_type($c, Categorie::TYPE_CONTACT);
			if ($r < 0 && $r !== -3) {	// -3: already attached
				dol_syslog('dolimautic: category link failed: '.$cat->error, LOG_ERR);
				return -1;
			}
		}
		if ($mc['dnc'] && $c->setNoEmail(1) <= 0) {	// consent expressed in Mautic is never lifted
			return -1;
		}
		return (int) $id;
	}

	/**
	 * Category "Mautic origin" (root, contacts): stored id, else the root category with that label, else created (D6)
	 *
	 * @return int
	 * @throws DolimauticException
	 */
	public function originCategoryId(): int
	{
		global $conf, $langs, $user;
		require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		$langs->load('dolimautic@dolimautic');
		$id = getDolGlobalInt('DOLIMAUTIC_ORIGIN_CATEGORY');
		$cat = new Categorie($this->db);
		if ($id > 0 && $cat->fetch($id) > 0) {
			return $id;
		}
		$label = $langs->transnoentitiesnoconv('DolimauticOriginCategory');
		$type = (int) $cat->MAP_ID[Categorie::TYPE_CONTACT];
		$resql = $this->db->query("SELECT rowid FROM ".$this->db->prefix()."categorie WHERE type = ".$type." AND fk_parent = 0 AND label = '".$this->db->escape($label)."' AND entity IN (".getEntity('category').")");
		if (!$resql) {
			throw new DolimauticException('database');
		}
		$obj = $this->db->fetch_object($resql);
		if ($obj) {
			$id = (int) $obj->rowid;
		} else {
			$cat = new Categorie($this->db);
			$cat->label = $label;
			$cat->type = Categorie::TYPE_CONTACT;
			$cat->fk_parent = 0;
			$id = (int) $cat->create($user);
			if ($id <= 0) {
				throw new DolimauticException('database');
			}
		}
		if (dolibarr_set_const($this->db, 'DOLIMAUTIC_ORIGIN_CATEGORY', (string) $id, 'chaine', 0, '', $conf->entity) <= 0) {
			throw new DolimauticException('database');
		}
		return $id;
	}
}
