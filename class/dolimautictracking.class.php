<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * \file    dolimautic/class/dolimautictracking.class.php
 * \ingroup dolimautic
 * \brief   Tracking of each contact (llx_dolimautic_contact) and reads of the Dolibarr contacts
 */

require_once __DIR__.'/dolimauticrules.class.php';

/**
 * Database error during a run
 */
class DolimauticException extends Exception
{
}

/**
 * Access to llx_dolimautic_contact and to the contacts in scope
 */
class DolimauticTracking
{
	const STATUS_TOSEND = 0;
	const STATUS_SYNCED = 1;
	const STATUS_IGNORED = 2;
	const STATUS_ERROR = 9;
	/** Contact deleted in Dolibarr: the row only keeps its Mautic id, so that the import never creates it again */
	const STATUS_DELETED = 3;

	/** @var DoliDB */
	public $db;
	/** @var Translate|null English labels of countries, as Mautic expects them */
	private $langsEn = null;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * @param string $sql Query
	 * @return mysqli_result|resource|bool
	 * @throws DolimauticException
	 */
	private function query(string $sql)
	{
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog('dolimautic: '.$this->db->lasterror(), LOG_ERR);
			throw new DolimauticException('database');
		}
		return $resql;
	}

	/**
	 * @return array<int,int> contact category id => parent id
	 */
	public function categoryParents(): array
	{
		$resql = $this->query("SELECT rowid, fk_parent FROM ".$this->db->prefix()."categorie WHERE type = 4 AND entity IN (".getEntity('category').")");
		$out = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$out[(int) $obj->rowid] = (int) $obj->fk_parent;
		}
		return $out;
	}

	/**
	 * Contacts to look at: tracked, or in a category that brings a segment
	 *
	 * @param int[] $cats Categories that bring a segment
	 * @return string SQL condition on alias c (contact) and dc (tracking)
	 */
	private function candidateWhere(array $cats): string
	{
		$list = $cats ? implode(',', array_map('intval', $cats)) : '0';
		return " c.entity IN (".getEntity('contact').") AND (dc.rowid IS NOT NULL OR EXISTS (SELECT 1 FROM ".$this->db->prefix()."categorie_contact as cc"
			." WHERE cc.fk_socpeople = c.rowid AND cc.fk_categorie IN (".$this->db->sanitize($list).")))";
	}

	/**
	 * @return string LEFT JOIN of the tracking row of the current company
	 */
	private function trackingJoin(): string
	{
		global $conf;
		return " LEFT JOIN ".$this->db->prefix()."dolimautic_contact as dc ON dc.fk_socpeople = c.rowid AND dc.entity = ".((int) $conf->entity)
			." AND dc.status <> ".self::STATUS_DELETED;	// a row "deleted in Dolibarr" belongs to no living contact
	}

	/**
	 * @param int[] $cats Categories that bring a segment
	 * @return int
	 */
	public function countCandidates(array $cats): int
	{
		$resql = $this->query("SELECT COUNT(c.rowid) as nb FROM ".$this->db->prefix()."socpeople as c".$this->trackingJoin()." WHERE".$this->candidateWhere($cats));
		$obj = $this->db->fetch_object($resql);
		return (int) $obj->nb;
	}

	/**
	 * @param int[] $cats       Categories that bring a segment
	 * @param int   $afterRowid Keyset cursor (contact rowid)
	 * @param int   $limit      Chunk size
	 * @return array<int,array<string,mixed>> Contacts with their tracking row and their categories
	 * @throws DolimauticException
	 */
	public function loadChunk(array $cats, int $afterRowid, int $limit): array
	{
		$sql = "SELECT c.rowid, c.statut, c.email, c.firstname, c.lastname, c.phone, c.phone_mobile, c.address, c.zip, c.town,";
		$sql .= " co.code as country_code, co.label as country_label, s.nom as company,";
		$sql .= " (SELECT COUNT(mu.rowid) FROM ".$this->db->prefix()."mailing_unsubscribe as mu WHERE mu.entity IN (".getEntity('mailing', 0).") AND mu.email = c.email) as no_email,";
		$sql .= " dc.rowid as link_id, dc.mautic_id, dc.email as link_email, dc.hash, dc.segments_sent, dc.status as link_status, dc.date_sync";
		$sql .= " FROM ".$this->db->prefix()."socpeople as c";
		$sql .= " LEFT JOIN ".$this->db->prefix()."societe as s ON s.rowid = c.fk_soc";
		$sql .= " LEFT JOIN ".$this->db->prefix()."c_country as co ON co.rowid = c.fk_pays";
		$sql .= $this->trackingJoin();
		$sql .= " WHERE".$this->candidateWhere($cats)." AND c.rowid > ".((int) $afterRowid);
		$sql .= " ORDER BY c.rowid ASC".$this->db->plimit($limit);
		$resql = $this->query($sql);
		$rows = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[(int) $obj->rowid] = array(
				'rowid' => (int) $obj->rowid, 'statut' => (int) $obj->statut, 'email' => (string) $obj->email,
				'no_email' => (int) $obj->no_email, 'firstname' => (string) $obj->firstname, 'lastname' => (string) $obj->lastname,
				'phone' => (string) $obj->phone, 'mobile' => (string) $obj->phone_mobile, 'company' => (string) $obj->company,
				'address' => (string) $obj->address, 'zip' => (string) $obj->zip, 'town' => (string) $obj->town,
				'country' => $this->countryName((string) $obj->country_code, (string) $obj->country_label),
				'link_id' => (int) $obj->link_id, 'mautic_id' => (int) $obj->mautic_id, 'link_email' => (string) $obj->link_email,
				'hash' => (string) $obj->hash, 'segments_sent' => $obj->segments_sent, 'link_status' => $obj->link_status === null ? -1 : (int) $obj->link_status,
				'date_sync' => $obj->date_sync === null ? null : $this->db->jdate($obj->date_sync),
				'categories' => array(),
			);
		}
		$this->db->free($resql);
		if ($rows) {
			$resql = $this->query("SELECT fk_categorie, fk_socpeople FROM ".$this->db->prefix()."categorie_contact WHERE fk_socpeople IN (".$this->db->sanitize(implode(',', array_keys($rows))).")");
			while ($obj = $this->db->fetch_object($resql)) {
				$rows[(int) $obj->fk_socpeople]['categories'][] = (int) $obj->fk_categorie;
			}
		}
		return array_values($rows);
	}

	/**
	 * @param string $code  Country code
	 * @param string $label Dolibarr label (fallback)
	 * @return string Name in the Mautic country list
	 */
	private function countryName(string $code, string $label): string
	{
		global $conf;
		if ($code === '') {
			return '';
		}
		if ($this->langsEn === null) {
			$this->langsEn = new Translate('', $conf);
			$this->langsEn->setDefaultLang('en_US');
			$this->langsEn->loadLangs(array('dict'));
		}
		$name = $this->langsEn->transnoentitiesnoconv('Country'.$code);
		return DolimauticRules::mauticCountry($code, $name !== 'Country'.$code ? $name : $label);
	}

	/**
	 * Emails of the contacts in scope, for the duplicates rule (RF5)
	 *
	 * @param int[] $cats Categories that bring a segment
	 * @return string[]
	 */
	public function eligibleEmails(array $cats): array
	{
		if (!$cats) {
			return array();
		}
		$sql = "SELECT c.email FROM ".$this->db->prefix()."socpeople as c";
		$sql .= " WHERE c.entity IN (".getEntity('contact').") AND c.statut = 1 AND c.email IS NOT NULL AND c.email <> ''";
		$sql .= " AND NOT EXISTS (SELECT 1 FROM ".$this->db->prefix()."mailing_unsubscribe as mu WHERE mu.entity IN (".getEntity('mailing', 0).") AND mu.email = c.email)";
		$sql .= " AND EXISTS (SELECT 1 FROM ".$this->db->prefix()."categorie_contact as cc WHERE cc.fk_socpeople = c.rowid AND cc.fk_categorie IN (".$this->db->sanitize(implode(',', array_map('intval', $cats)))."))";
		$resql = $this->query($sql);
		$out = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$out[] = (string) $obj->email;
		}
		return $out;
	}

	/**
	 * Insert or update the tracking row of a contact
	 *
	 * @param array{fk_socpeople:int,mautic_id:int|null,email:string,hash:string,segments_sent:string,status:int,error_msg:string,date_sync:int|null} $row Row
	 * @return int 1
	 */
	public function saveLink(array $row): int
	{
		global $conf;
		$mid = empty($row['mautic_id']) ? 'NULL' : (string) ((int) $row['mautic_id']);
		$date = empty($row['date_sync']) ? 'NULL' : "'".$this->db->idate((int) $row['date_sync'])."'";
		$resql = $this->query("SELECT rowid FROM ".$this->db->prefix()."dolimautic_contact WHERE entity = ".((int) $conf->entity)." AND fk_socpeople = ".((int) $row['fk_socpeople']));
		$obj = $this->db->fetch_object($resql);
		if ($obj) {
			$sql = "UPDATE ".$this->db->prefix()."dolimautic_contact SET mautic_id = ".$mid.", email = '".$this->db->escape($row['email'])."',";
			$sql .= " hash = '".$this->db->escape($row['hash'])."', segments_sent = '".$this->db->escape($row['segments_sent'])."',";
			$sql .= " status = ".((int) $row['status']).", error_msg = '".$this->db->escape($row['error_msg'])."', date_sync = ".$date;
			$sql .= " WHERE rowid = ".((int) $obj->rowid);
		} else {
			$sql = "INSERT INTO ".$this->db->prefix()."dolimautic_contact (entity, fk_socpeople, mautic_id, email, hash, segments_sent, status, error_msg, date_sync) VALUES (";
			$sql .= ((int) $conf->entity).", ".((int) $row['fk_socpeople']).", ".$mid.", '".$this->db->escape($row['email'])."', '".$this->db->escape($row['hash'])."',";
			$sql .= " '".$this->db->escape($row['segments_sent'])."', ".((int) $row['status']).", '".$this->db->escape($row['error_msg'])."', ".$date.")";
		}
		$this->query($sql);
		if ((int) $row['fk_socpeople'] > 0 && !empty($row['mautic_id'])) {	// a Mautic contact refused at import, now linked: its error row goes
			$this->query("DELETE FROM ".$this->db->prefix()."dolimautic_contact WHERE entity = ".((int) $conf->entity)." AND fk_socpeople = ".(-((int) $row['mautic_id'])));
		}
		return 1;
	}

	/**
	 * The module is pointed at another Mautic: the ids, segments and fingerprints of the old one mean nothing there. Every contact is
	 * sent again and linked by its address (RF12); the rows of Mautic contacts refused at import, or of contacts deleted in Dolibarr, go.
	 *
	 * @return int 1
	 * @throws DolimauticException
	 */
	public function resetInstance(): int
	{
		global $conf;
		$this->query("DELETE FROM ".$this->db->prefix()."dolimautic_contact WHERE entity = ".((int) $conf->entity)." AND (fk_socpeople < 0 OR status = ".self::STATUS_DELETED.")");
		$this->query("UPDATE ".$this->db->prefix()."dolimautic_contact SET mautic_id = NULL, hash = '', segments_sent = '".$this->db->escape(DolimauticRules::encodeSegments(array()))."',"
			." status = ".self::STATUS_TOSEND.", error_msg = '' WHERE entity = ".((int) $conf->entity));
		return 1;
	}

	/**
	 * Tracking rows whose contact was deleted in Dolibarr (RF10)
	 *
	 * @param int $afterRowid Keyset cursor (tracking rowid)
	 * @param int $limit      Chunk size
	 * @return array<int,array{rowid:int,mautic_id:int,segments_sent:string|null}>
	 * @throws DolimauticException
	 */
	public function loadOrphans(int $afterRowid, int $limit): array
	{
		global $conf;
		$sql = "SELECT dc.rowid, dc.mautic_id, dc.segments_sent FROM ".$this->db->prefix()."dolimautic_contact as dc";
		$sql .= " LEFT JOIN ".$this->db->prefix()."socpeople as c ON c.rowid = dc.fk_socpeople";
		$sql .= " WHERE dc.entity = ".((int) $conf->entity)." AND dc.fk_socpeople > 0 AND c.rowid IS NULL AND dc.rowid > ".((int) $afterRowid);	// < 0: refused at import, no contact
		$sql .= " AND dc.status <> ".self::STATUS_DELETED;	// already processed
		$sql .= " ORDER BY dc.rowid ASC".$this->db->plimit($limit);
		$resql = $this->query($sql);
		$out = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$out[] = array('rowid' => (int) $obj->rowid, 'mautic_id' => (int) $obj->mautic_id, 'segments_sent' => $obj->segments_sent);
		}
		return $out;
	}

	/**
	 * @param int $rowid Tracking row
	 * @return int 1
	 */
	public function deleteLink(int $rowid): int
	{
		global $conf;
		$this->query("DELETE FROM ".$this->db->prefix()."dolimautic_contact WHERE rowid = ".((int) $rowid)." AND entity = ".((int) $conf->entity));
		return 1;
	}

	/**
	 * Contact deleted in Dolibarr, its segments left: the row stays with its Mautic id only, address erased (I1 and M6 of the independent review)
	 *
	 * @param int $rowid Tracking row
	 * @return int 1
	 */
	public function markDeleted(int $rowid): int
	{
		global $conf;
		$this->query("UPDATE ".$this->db->prefix()."dolimautic_contact SET status = ".self::STATUS_DELETED.", hash = '', email = NULL,"
			." segments_sent = '".$this->db->escape(DolimauticRules::encodeSegments(array()))."', error_msg = ''"
			." WHERE rowid = ".((int) $rowid)." AND entity = ".((int) $conf->entity));
		return 1;
	}

	/**
	 * @param int[] $ids Mautic ids
	 * @return int[] Those already linked to a Dolibarr contact, or to one deleted in Dolibarr (never created again);
	 *               one refused at import is read again when the import date moves back
	 */
	public function linkedMauticIds(array $ids): array
	{
		global $conf;
		if (!$ids) {
			return array();
		}
		$resql = $this->query("SELECT mautic_id FROM ".$this->db->prefix()."dolimautic_contact WHERE entity = ".((int) $conf->entity)." AND fk_socpeople > 0"
			." AND mautic_id IN (".$this->db->sanitize(implode(',', array_map('intval', $ids))).")");
		$out = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$out[] = (int) $obj->mautic_id;
		}
		return $out;
	}

	/**
	 * @param string $email Email (any case)
	 * @return array<int,string> contact rowid => email exactly as stored in Dolibarr
	 */
	public function contactIdsByEmail(string $email): array
	{
		$sql = "SELECT rowid, email FROM ".$this->db->prefix()."socpeople WHERE entity IN (".getEntity('contact').")";
		$sql .= " AND LOWER(TRIM(email)) = '".$this->db->escape(DolimauticRules::normalizeEmail($email))."'";
		$resql = $this->query($sql);
		$out = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$out[(int) $obj->rowid] = (string) $obj->email;
		}
		return $out;
	}

	/**
	 * Contacts a user may see, as the core contact list (sales representative, private contacts of others)
	 *
	 * @param User   $user  User
	 * @param string $alias Alias of the socpeople table
	 * @return string SQL starting with AND
	 */
	public function visibilityWhere($user, string $alias = 'c'): string
	{
		$sql = " AND (".$alias.".priv = 0 OR (".$alias.".priv = 1 AND ".$alias.".fk_user_creat = ".((int) $user->id)."))";
		if (!$user->hasRight('societe', 'client', 'voir')) {
			$sql .= " AND (".$alias.".fk_soc IS NULL OR EXISTS (SELECT 1 FROM ".$this->db->prefix()."societe_commerciaux as sc WHERE sc.fk_soc = ".$alias.".fk_soc AND sc.fk_user = ".((int) $user->id)."))";
		}
		return $sql;
	}

	/**
	 * RF23 "Retry": the contact is sent again at the next pass. Only a row of the control list (ignored or in error)
	 * whose contact the user may see is touched.
	 *
	 * @param int       $rowid Tracking row
	 * @param User|null $user  User whose visibility applies (null: no visibility rule)
	 * @return int Number of rows put back to send (0: refused)
	 */
	public function setRetry(int $rowid, $user = null): int
	{
		global $conf;
		$sql = "UPDATE ".$this->db->prefix()."dolimautic_contact SET status = ".self::STATUS_TOSEND.", hash = ''"
			." WHERE rowid = ".((int) $rowid)." AND entity = ".((int) $conf->entity);
		if ($user !== null) {
			$sql .= " AND status IN (".self::STATUS_IGNORED.", ".self::STATUS_ERROR.")";
			$sql .= " AND fk_socpeople IN (SELECT c.rowid FROM ".$this->db->prefix()."socpeople as c WHERE c.entity IN (".getEntity('contact').")".$this->visibilityWhere($user, 'c').")";
		}
		return (int) $this->db->affected_rows($this->query($sql));
	}

	/**
	 * @param int $fkSocpeople Contact id
	 * @return array{status:int,mautic_id:int,date_sync:int|null,error_msg:string}|null
	 */
	public function fetchByContact(int $fkSocpeople): ?array
	{
		$resql = $this->query("SELECT status, mautic_id, date_sync, error_msg FROM ".$this->db->prefix()."dolimautic_contact"
			." WHERE entity IN (".getEntity('dolimauticcontact').") AND fk_socpeople = ".((int) $fkSocpeople)." AND status <> ".self::STATUS_DELETED);
		$obj = $this->db->fetch_object($resql);
		if (!$obj) {
			return null;
		}
		return array('status' => (int) $obj->status, 'mautic_id' => (int) $obj->mautic_id,
			'date_sync' => $obj->date_sync === null ? null : $this->db->jdate($obj->date_sync), 'error_msg' => (string) $obj->error_msg);
	}
}
