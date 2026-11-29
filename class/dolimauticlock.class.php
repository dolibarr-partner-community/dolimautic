<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * \file    dolimautic/class/dolimauticlock.class.php
 * \ingroup dolimautic
 * \brief   One synchronisation at a time per company (RF20), report shared between the requests of a chunked run
 */
dol_include_once('/dolimautic/class/dolimautictracking.class.php');

/**
 * Run lock: a row of llx_const of the current company holding {run, ts, start, stats}. Expires after LOCK_TTL seconds without a request.
 */
class DolimauticLock
{
	const NAME = 'DOLIMAUTIC_LOCK';
	const TTL = 1800;	// spec: the lock expires after 30 minutes

	/** @var DoliDB */
	private $db;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * @return array{raw:string,run:string,ts:int,seq:int,start:string,stats:array<string,int>,next:array{0:string,1:int}|null}|null
	 * @throws DolimauticException
	 */
	protected function read(): ?array
	{
		global $conf;
		$resql = $this->db->query("SELECT value FROM ".$this->db->prefix()."const WHERE name = '".self::NAME."' AND entity = ".((int) $conf->entity));
		if (!$resql) {
			throw new DolimauticException('database');
		}
		$obj = $this->db->fetch_object($resql);
		if (!$obj) {
			return null;
		}
		$v = json_decode((string) $obj->value, true);
		$v = is_array($v) ? $v : array();
		return array('raw' => (string) $obj->value, 'run' => (string) ($v['run'] ?? ''), 'ts' => (int) ($v['ts'] ?? 0),
			'start' => (string) ($v['start'] ?? ''), 'stats' => (array) ($v['stats'] ?? array()),
			'seq' => (int) ($v['seq'] ?? 0),
			'next' => (isset($v['next'][0], $v['next'][1])) ? array((string) $v['next'][0], (int) $v['next'][1]) : null);
	}

	/**
	 * @param string                     $runId Run id
	 * @param int                        $ts    Time of the last request
	 * @param string                     $start Start of the run (UTC)
	 * @param array<string,int>          $stats Report
	 * @param array{0:string,1:int}|null $next  Only chunk the run may ask for now
	 * @param int                        $seq   Write counter: every write changes the value, so that the database counts it as a change (MariaDB reports 0 affected rows for an identical value)
	 * @return string JSON stored in the constant
	 */
	private function encode(string $runId, int $ts, string $start, array $stats, ?array $next, int $seq = 0): string
	{
		return (string) json_encode(array('run' => $runId, 'ts' => $ts, 'seq' => $seq, 'start' => $start, 'stats' => $stats, 'next' => $next));
	}

	/**
	 * Write a new value only if the row still holds the value that was read (compare-and-swap): a run that lost the lock never overwrites its new holder
	 *
	 * @param string $raw   Value read
	 * @param string $value New value
	 * @return bool
	 * @throws DolimauticException on SQL error
	 */
	private function swap(string $raw, string $value): bool
	{
		global $conf;
		$sql = "UPDATE ".$this->db->prefix()."const SET value = '".$this->db->escape($value)."' WHERE name = '".self::NAME."' AND entity = ".((int) $conf->entity)." AND value = '".$this->db->escape($raw)."'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new DolimauticException('database');
		}
		return $this->db->affected_rows($resql) > 0;
	}

	/**
	 * @return bool true while a run holds the lock (not expired)
	 * @throws DolimauticException on SQL error
	 */
	public function isHeld(): bool
	{
		$current = $this->read();
		return $current !== null && $current['ts'] > dol_now() - self::TTL;
	}

	/**
	 * Take the lock. The insert fails on the unique key if another run holds it; an expired lock is taken by compare-and-swap.
	 *
	 * @param string $runId New run id
	 * @return bool
	 */
	public function acquire(string $runId): bool
	{
		global $conf;
		$now = dol_now();
		$value = $this->encode($runId, $now, gmdate('Y-m-d H:i:s', $now), array(), array('dnc', 0));	// what follows the step "start"
		$current = $this->read();
		if ($current === null) {
			$sql = "INSERT INTO ".$this->db->prefix()."const (name, entity, value, type, visible, note) VALUES ('".self::NAME."', ".((int) $conf->entity).", '".$this->db->escape($value)."', 'chaine', 0, 'dolimautic run lock')";
			return (bool) $this->db->query($sql);
		}
		if ($current['ts'] > $now - self::TTL) {
			return false;
		}
		return $this->swap($current['raw'], $value);
	}

	/**
	 * Renew the lock; add counters to the report of the run and name the only chunk the run may ask for next
	 *
	 * @param string                     $runId Run id
	 * @param array<string,int>|null     $delta Counters to add
	 * @param array{0:string,1:int}|null $next  Next chunk (null = unchanged)
	 * @return array{start:string,stats:array<string,int>,next:array{0:string,1:int}|null}|null null if the lock is not ours any more
	 * @throws DolimauticException on SQL error
	 */
	public function touch(string $runId, ?array $delta = null, ?array $next = null): ?array
	{
		$lock = $this->read();
		if ($lock === null || $runId === '' || $lock['run'] !== $runId) {
			return null;
		}
		$stats = $lock['stats'];
		foreach ((array) $delta as $k => $v) {
			$stats[$k] = ($stats[$k] ?? 0) + (int) $v;
		}
		$next = $next ?? $lock['next'];
		if (!$this->swap($lock['raw'], $this->encode($runId, dol_now(), $lock['start'], $stats, $next, $lock['seq'] + 1))) {
			return null;	// taken over between the read and the write
		}
		return array('start' => $lock['start'], 'stats' => $stats, 'next' => $next);
	}

	/**
	 * @param string $runId Run id
	 * @return void
	 * @throws DolimauticException on SQL error
	 */
	public function release(string $runId): void
	{
		global $conf;
		$lock = $this->read();
		if ($lock !== null && $lock['run'] === $runId) {
			$sql = "DELETE FROM ".$this->db->prefix()."const WHERE name = '".self::NAME."' AND entity = ".((int) $conf->entity)." AND value = '".$this->db->escape($lock['raw'])."'";
			if (!$this->db->query($sql)) {
				throw new DolimauticException('database');
			}
		}
	}
}
