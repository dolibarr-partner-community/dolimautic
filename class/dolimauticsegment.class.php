<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * \file    dolimautic/class/dolimauticsegment.class.php
 * \ingroup dolimautic
 * \brief   Mappings "contact category -> existing Mautic segment" (RF1, RF3, RF30)
 */

require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
require_once __DIR__.'/dolimautictracking.class.php';	// DolimauticException

/**
 * Access to llx_dolimautic_segment
 */
class DolimauticSegment
{
	const STATUS_ACTIVE = 1;
	const STATUS_MISSING = 9;
	/** Mautic address changed: the segment id may name another segment; active again only if the same id has the same name there */
	const STATUS_RECHECK = 8;

	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';

	/**
	 * @return int Value stored in llx_categorie.type for contact categories
	 */
	private function contactCategoryType()
	{
		$cat = new Categorie($this->db);
		return (int) $cat->MAP_ID[Categorie::TYPE_CONTACT];
	}

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * @return array<int,array<string,mixed>>|null All mappings of the company, null on SQL error
	 */
	public function fetchAll()
	{
		$sql = "SELECT s.rowid, s.fk_category, c.label as category_label, s.mautic_segment_id, s.mautic_segment_name, s.status";
		$sql .= " FROM ".$this->db->prefix()."dolimautic_segment as s";
		$sql .= " LEFT JOIN ".$this->db->prefix()."categorie as c ON c.rowid = s.fk_category AND c.type = ".((int) $this->contactCategoryType());
		$sql .= " WHERE s.entity IN (".getEntity('dolimauticsegment').")";
		$sql .= " ORDER BY c.label ASC, s.mautic_segment_name ASC";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return null;
		}
		$rows = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[] = array(
				'rowid' => (int) $obj->rowid, 'fk_category' => (int) $obj->fk_category,
				'category_label' => $obj->category_label === null ? null : (string) $obj->category_label,
				'mautic_segment_id' => (int) $obj->mautic_segment_id, 'mautic_segment_name' => (string) $obj->mautic_segment_name,
				'status' => (int) $obj->status,
			);
		}
		$this->db->free($resql);
		return $rows;
	}

	/**
	 * @return array<int,array{0:int,1:int}> [fk_category, segment id] of the active mappings whose category exists
	 */
	public function activePairs()
	{
		$pairs = array();
		foreach ((array) $this->fetchAll() as $row) {
			if ($row['status'] === self::STATUS_ACTIVE && $row['category_label'] !== null) {
				$pairs[] = array($row['fk_category'], $row['mautic_segment_id']);
			}
		}
		return $pairs;
	}

	/**
	 * @return int[] Segments of every mapping, whatever its status: a segment the module added and absent from this list is no longer mapped
	 */
	public function mappedSegmentIds()
	{
		$rows = $this->fetchAll();
		if ($rows === null) {
			throw new DolimauticException('database');	// unknown: never take every segment for unmapped
		}
		return array_values(array_unique(array_column($rows, 'mautic_segment_id')));
	}

	/**
	 * The module is pointed at another Mautic: every mapping must be checked again (see STATUS_RECHECK)
	 *
	 * @return int 1 if OK, -1 on error
	 */
	public function markRecheck()
	{
		global $conf;
		if (!$this->db->query("UPDATE ".$this->db->prefix()."dolimautic_segment SET status = ".self::STATUS_RECHECK." WHERE entity = ".((int) $conf->entity))) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		return 1;
	}

	/**
	 * @return array<int,int[]> segment id => categories mapped to it (active mappings)
	 */
	public function categoriesBySegment()
	{
		$out = array();
		foreach ($this->activePairs() as $p) {
			$out[$p[1]][] = $p[0];
		}
		return $out;
	}

	/**
	 * @param User   $user        Creator
	 * @param int    $fkCategory  Contact category
	 * @param int    $segmentId   Mautic segment
	 * @param string $segmentName Segment name (cache)
	 * @return int id, -2 if the mapping exists, -1 on error
	 */
	public function create($user, int $fkCategory, int $segmentId, string $segmentName)
	{
		global $conf;
		$sql = "SELECT rowid FROM ".$this->db->prefix()."dolimautic_segment WHERE entity = ".((int) $conf->entity);
		$sql .= " AND fk_category = ".((int) $fkCategory)." AND mautic_segment_id = ".((int) $segmentId);
		$resql = $this->db->query($sql);
		if ($resql && $this->db->fetch_object($resql)) {
			return -2;
		}
		$sql = "INSERT INTO ".$this->db->prefix()."dolimautic_segment (entity, fk_category, mautic_segment_id, mautic_segment_name, status, date_creation, fk_user_creat)";
		$sql .= " VALUES (".((int) $conf->entity).", ".((int) $fkCategory).", ".((int) $segmentId).", '".$this->db->escape($segmentName)."', ".self::STATUS_ACTIVE.", '".$this->db->idate(dol_now())."', ".((int) $user->id).")";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return -1;
		}
		return (int) $this->db->last_insert_id($this->db->prefix().'dolimautic_segment');
	}

	/**
	 * @param int $rowid Mapping id (of the current company)
	 * @return int 1 if OK, -1 on error
	 */
	public function delete(int $rowid)
	{
		global $conf;
		$sql = "DELETE FROM ".$this->db->prefix()."dolimautic_segment WHERE rowid = ".((int) $rowid)." AND entity = ".((int) $conf->entity);
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		if ($this->db->affected_rows($resql) < 1) {
			$this->error = 'NotFound';
			return 0;	// nothing matched: unknown id or other company
		}
		return 1;
	}

	/**
	 * RF30: a mapping whose segment no longer exists in Mautic is set in error and ignored; it comes back when the segment is back
	 *
	 * @param array<int,string> $segments Segments read on Mautic, id => name
	 * @return int Number of mappings in error, -1 on SQL error
	 */
	public function refreshStatus(array $segments)
	{
		global $conf;
		$missing = 0;
		foreach ((array) $this->fetchAll() as $row) {
			$exists = isset($segments[$row['mautic_segment_id']]);
			if ($row['status'] === self::STATUS_RECHECK && (!$exists || $segments[$row['mautic_segment_id']] !== $row['mautic_segment_name'])) {
				$missing++;
				continue;	// another Mautic: the same id with another name is another segment; the mapping is to be done again
			}
			$status = $exists ? self::STATUS_ACTIVE : self::STATUS_MISSING;
			$missing += $exists ? 0 : 1;
			$name = $exists ? $segments[$row['mautic_segment_id']] : $row['mautic_segment_name'];
			if ($status !== $row['status'] || $name !== $row['mautic_segment_name']) {
				$sql = "UPDATE ".$this->db->prefix()."dolimautic_segment SET status = ".((int) $status).", mautic_segment_name = '".$this->db->escape($name)."'";
				$sql .= " WHERE rowid = ".((int) $row['rowid'])." AND entity = ".((int) $conf->entity);
				if (!$this->db->query($sql)) {
					$this->error = $this->db->lasterror();
					return -1;
				}
			}
		}
		return $missing;
	}
}
