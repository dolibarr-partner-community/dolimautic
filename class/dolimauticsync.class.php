<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * \file    dolimautic/class/dolimauticsync.class.php
 * \ingroup dolimautic
 * \brief   Synchronisation engine: one entry point for the cron job and the "Synchronise now" button (RF18, RF19)
 */
dol_include_once('/dolimautic/class/mauticclient.class.php');
dol_include_once('/dolimautic/class/dolimauticrules.class.php');
dol_include_once('/dolimautic/class/dolimautictracking.class.php');
dol_include_once('/dolimautic/class/dolimauticsegment.class.php');
dol_include_once('/dolimautic/class/dolimauticcontacts.class.php');
dol_include_once('/dolimautic/class/dolimauticlock.class.php');

/**
 * Synchronisation engine, step by step and chunk by chunk
 */
class DolimauticSync
{
	const STEPS = array('start', 'dnc', 'push', 'orphans', 'import', 'finish');

	/** Counters of the report, in display order; label = DolimauticStat<key> (single list, R9) */
	const STAT_KEYS = array('processed', 'created', 'updated', 'unchanged', 'ignored', 'errors', 'seg_added', 'seg_removed',
		'dnc_in', 'dnc_out', 'imported', 'linked', 'orphans');

	/** error_msg of a contact whose segment join or leave failed (label DolimauticReasonSegmentFailed) */
	const ERROR_SEGMENT = 'SegmentFailed';

	/** error_msg of a Mautic contact Dolibarr refused to create (label DolimauticReasonImportRefused); its row is keyed by -(Mautic id) */
	const ERROR_IMPORT = 'ImportRefused';

	/** error_msg of a contact whose segments Mautic answered with an error: no membership decided, retried (label DolimauticReasonMembershipUnread) */
	const ERROR_MEMBERSHIP = 'MembershipUnread';

	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';
	/** @var string[] */
	public $errors = array();
	/** @var string Report shown in the cron job history */
	public $output = '';
	/** @var MauticClient|null */
	private $client;
	/** @var DolimauticTracking */
	private $tracking;
	/** @var DolimauticSegment|null Mappings (null = those of the company) */
	private $segments;
	/** @var DolimauticContacts|null Writes on the Dolibarr contacts (null = the core classes) */
	private $contacts;
	/** @var DolimauticLock Run lock, which also holds the report shared between the requests of a run */
	private $lock;
	/** @var array<string,int> Copy of the report of the run, read from the lock at each request */
	private $stats = array();
	/** @var string Start of the run (UTC Y-m-d H:i:s): the creation cursor moves there */
	private $runStart = '';

	/**
	 * @param DoliDB                  $db       Database handler
	 * @param MauticClient|null       $client   Injected client (null = settings of the company)
	 * @param DolimauticTracking|null $tracking Injected tracking (null = llx_dolimautic_contact)
	 * @param DolimauticSegment|null  $segments Injected mappings (null = llx_dolimautic_segment)
	 * @param DolimauticContacts|null $contacts Injected Dolibarr writes (null = the core classes)
	 * @param DolimauticLock|null     $lock     Injected lock (null = row of llx_const)
	 */
	public function __construct($db, $client = null, $tracking = null, $segments = null, $contacts = null, $lock = null)
	{
		$this->db = $db;
		$this->client = $client;
		$this->tracking = $tracking ?? new DolimauticTracking($db);
		$this->segments = $segments;
		$this->contacts = $contacts ?? new DolimauticContacts($db);
		$this->lock = $lock ?? new DolimauticLock($db);
	}

	/**
	 * @return DolimauticSegment
	 */
	private function segments()
	{
		if ($this->segments === null) {
			$this->segments = new DolimauticSegment($this->db);
		}
		return $this->segments;
	}

	/**
	 * Run one step on one chunk
	 *
	 * @param string $step   One of STEPS
	 * @param int    $offset Keyset cursor or page of the step
	 * @param int    $limit  Chunk size
	 * @param string $runId  Run id returned by the step "start"
	 * @return array{step:string,offset:int,done:bool,run:string,total:int,bilan:array<string,int>,error:string}
	 */
	public function run(string $step, int $offset, int $limit, string $runId = ''): array
	{
		global $langs;
		$langs->loadLangs(array('dolimautic@dolimautic'));
		if (!in_array($step, self::STEPS, true)) {
			return $this->result($step, $offset, true, $runId, $langs->transnoentities('DolimauticErrorUnknownStep'));
		}
		$limit = max(1, min(200, $limit));
		$client = $this->client ?? MauticClient::fromConf();
		if ($step === 'start' && !$client->isConfigured()) {
			return $this->result('start', 0, true, '', $langs->transnoentities('DolimauticErrorNotConfigured'));
		}
		try {
			if ($step === 'start') {
				if (!function_exists('dolGetRandomBytes')) {
					require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';
				}
				$runId = dolGetRandomBytes(16);
				if (!$this->lock->acquire($runId)) {
					return $this->result('start', 0, true, '', $langs->transnoentities('DolimauticAlreadyRunning'));
				}
				$state = $this->lock->touch($runId);
			} else {
				$state = $this->lock->touch($runId);	// null: lock expired and taken by another run, or deleted
			}
			if ($state === null) {
				return $this->result($step, $offset, true, $runId, $langs->transnoentities('DolimauticErrorLockLost'));
			}
			if ($step !== 'start' && $state['next'] !== null && $state['next'] !== array($step, $offset)) {
				// The server holds the chunk the run may ask for: a request that skips or replays a page could move a cursor over unread data
				dol_syslog('dolimautic: run '.$runId.' refused chunk '.$step.' '.$offset.', expected '.json_encode($state['next']), LOG_WARNING);
				return $this->result($step, $offset, true, $runId, $langs->transnoentities('DolimauticErrorSequence'), $state['stats']);
			}
			$this->stats = $state['stats'];
			$this->runStart = $state['start'];
			switch ($step) {
				case 'start':
					list($next, $nextOffset, $delta) = $this->stepStart($client);
					break;
				case 'dnc':
					list($next, $nextOffset, $delta) = $this->stepDnc($client, $offset, $limit);
					break;
				case 'push':
					list($next, $nextOffset, $delta) = $this->stepPush($client, $offset, $limit);
					break;
				case 'orphans':
					list($next, $nextOffset, $delta) = $this->stepOrphans($client, $offset, $limit);
					break;
				case 'import':
					list($next, $nextOffset, $delta) = $this->stepImport($client, $offset, $limit);
					break;
				default:	// 'finish' ends the run
					return $this->result('finish', 0, true, $runId, '', $this->finish($runId));
			}
			$state = $this->lock->touch($runId, $delta, array($next, $nextOffset));	// inside the try: a database error stops the run and releases the lock
			if ($state === null) {
				return $this->result($step, $offset, true, $runId, $langs->transnoentities('DolimauticErrorLockLost'));
			}
			$this->stats = $state['stats'];
		} catch (DolimauticTransportException $e) {	// RF27: stop, nothing marked sent, cursors unchanged
			return $this->stop($step, $offset, $runId, $langs->transnoentities($e->langKey()), $e->getMessage());
		} catch (DolimauticException $e) {
			return $this->stop($step, $offset, $runId, $langs->transnoentities('DolimauticErrorDatabase'), 'database error');
		}
		return $this->result($next, $nextOffset, false, $runId, '');
	}

	/**
	 * A run that cannot go on: transactions undone, lock released, one line in the journal (counters only: RF31)
	 *
	 * @param string $step   Step reached
	 * @param int    $offset Offset reached
	 * @param string $runId  Run id
	 * @param string $error  Translated error (shown to the user)
	 * @param string $cause  Technical cause (journal only: HTTP code and network message, never a secret or contact data)
	 * @return array{step:string,offset:int,done:bool,run:string,total:int,bilan:array<string,int>,error:string}
	 */
	private function stop(string $step, int $offset, string $runId, string $error, string $cause): array
	{
		$this->rollbackAll();
		try {
			$state = $this->lock->touch($runId);
			$stats = $state['stats'] ?? $this->stats;
			$this->lock->release($runId);
		} catch (DolimauticException $e) {
			$stats = $this->stats;
		}
		dol_syslog('dolimautic: run '.$runId.' stopped at step '.$step.' ('.$cause.') '.json_encode($stats), LOG_ERR);
		return $this->result($step, $offset, true, $runId, $error, $stats);
	}

	/**
	 * @return void
	 */
	private function rollbackAll(): void
	{
		while ($this->db->transaction_opened > 0) {
			$this->db->rollback();
		}
	}

	/**
	 * @param array<string,int> $delta Report of the chunk
	 * @param string            $key   One of STAT_KEYS
	 * @param int               $n     Increment
	 * @return void
	 */
	private static function bump(array &$delta, string $key, int $n = 1): void
	{
		$delta[$key] = ($delta[$key] ?? 0) + $n;
	}

	/**
	 * @param string                 $step   Next step
	 * @param int                    $offset Next offset
	 * @param bool                   $done   Run over
	 * @param string                 $runId  Run id
	 * @param string                 $error  Translated error ('' if none)
	 * @param array<string,int>|null $stats  Final report
	 * @return array{step:string,offset:int,done:bool,run:string,total:int,bilan:array<string,int>,error:string}
	 */
	private function result(string $step, int $offset, bool $done, string $runId, string $error, ?array $stats = null): array
	{
		$bilan = $stats ?? $this->stats;
		return array('step' => $step, 'offset' => $offset, 'done' => $done, 'run' => $runId,
			'total' => (int) ($bilan['total'] ?? 0), 'bilan' => $bilan, 'error' => $error);
	}

	/**
	 * Mappings, categories that bring segments, fields
	 *
	 * @return array{categorySegments:array<int,int[]>,activeSegments:int[],mappedSegments:int[],fields:string[]}
	 */
	private function context(): array
	{
		$pairs = $this->segments()->activePairs();
		$categorySegments = DolimauticRules::categorySegments($pairs, $this->tracking->categoryParents(), getDolGlobalInt('DOLIMAUTIC_INCLUDE_SUBCATEGORIES') === 1);
		return array(
			'categorySegments' => $categorySegments,
			'activeSegments' => array_values(array_unique(array_column($pairs, 1))),
			'mappedSegments' => $this->segments()->mappedSegmentIds(),	// a segment the module added and no mapping names any more is left (ruling 13/10/2026)
			'fields' => DolimauticRules::fieldsFromSetting(getDolGlobalString('DOLIMAUTIC_FIELDS', 'firstname,lastname')),
		);
	}

	/**
	 * Connection (RF27), segment status (RF30), total for the progress bar
	 *
	 * @param MauticClient $client Client
	 * @return array{0:string,1:int,2:array<string,int>}
	 */
	private function stepStart(MauticClient $client): array
	{
		$client->testConnection();
		if ($this->segments()->refreshStatus($client->listSegments()) < 0) {
			throw new DolimauticException('database');
		}
		$ctx = $this->context();
		return array('dnc', 0, array('total' => $this->tracking->countCandidates(array_keys($ctx['categorySegments']))));
	}

	/**
	 * Leave the segments the module added and no longer targets (RF8, RF10, RF13). Single place for the three steps (R9).
	 *
	 * @param MauticClient      $client   Client
	 * @param int               $mauticId Mautic contact id
	 * @param int[]             $added    Segments recorded as added by the module
	 * @param int[]             $remove   Segments to leave (subset of $added)
	 * @param array<string,int> $delta    Report
	 * @return array{0:int[],1:int[]} segments still recorded as added (a failed removal stays ours: retried next pass), failed removals
	 */
	private function removeSegments(MauticClient $client, int $mauticId, array $added, array $remove, array &$delta): array
	{
		$failed = array();
		foreach ($remove as $sid) {
			if ($client->removeFromSegment($sid, $mauticId)) {
				$added = array_values(array_diff($added, array($sid)));
				self::bump($delta, 'seg_removed');
			} else {
				$failed[] = $sid;
			}
		}
		return array($added, $failed);
	}

	/**
	 * Send one chunk of contacts (RF4 to RF13, RF28, RF29).
	 * The tracking is written contact by contact, without a transaction over the chunk (R15): a membership is recorded as added
	 * BEFORE the call that poses it, so a run stopped in the middle never leaves a membership of the module untracked (it would be
	 * taken for a pre-existing one and never removed); a contact is marked synchronised only once all its calls succeeded.
	 *
	 * @param MauticClient $client     Client
	 * @param int          $afterRowid Last contact rowid of the previous chunk
	 * @param int          $limit      Chunk size
	 * @return array{0:string,1:int,2:array<string,int>}
	 */
	private function stepPush(MauticClient $client, int $afterRowid, int $limit): array
	{
		$ctx = $this->context();
		$cats = array_keys($ctx['categorySegments']);
		$rows = $this->tracking->loadChunk($cats, $afterRowid, $limit);
		$delta = array('processed' => count($rows));
		if (!$rows) {
			return array('orphans', 0, $delta);
		}
		$duplicates = DolimauticRules::duplicateEmails($this->tracking->eligibleEmails($cats));	// RF5: among the contacts in scope only
		$empty = array('added' => array(), 'kept' => array());

		$queueNew = array();
		$queueEdit = array();
		$unchanged = array();
		$excluded = array();
		foreach ($rows as $row) {
			$targets = DolimauticRules::targetSegments($row['categories'], $ctx['categorySegments']);
			$sent = DolimauticRules::decodeSegments($row['segments_sent']);
			$reason = DolimauticRules::exclusionReason($row, $targets, $duplicates);
			if ($reason !== null) {
				$excluded[] = array($row, $reason, $sent);
				continue;
			}
			$payload = DolimauticRules::payload($row, $ctx['fields']);
			$item = array('row' => $row, 'payload' => $payload, 'hash' => DolimauticRules::hash($payload, $targets),
				'targets' => $targets, 'sent' => $sent, 'old_id' => $row['mautic_id']);
			if ($row['link_status'] === DolimauticTracking::STATUS_SYNCED && $row['hash'] === $item['hash'] && $row['mautic_id'] > 0) {
				$unchanged[$row['mautic_id']] = $item;	// RF9, unless deleted in Mautic (RF29)
			} elseif ($row['mautic_id'] > 0) {
				$queueEdit[] = $item;	// by id: an email changed in Dolibarr changes the same Mautic contact
			} else {
				$queueNew[] = $item;
			}
		}
		$this->applyExclusions($client, $excluded, $ctx, $delta);
		if ($unchanged) {
			$existing = array_flip($client->existingIds(array_keys($unchanged)));
			foreach ($unchanged as $mid => $item) {
				if (isset($existing[$mid])) {
					self::bump($delta, 'unchanged');
				} else {
					$queueNew[] = $item;
				}
			}
		}
		$results = array();
		if ($queueEdit) {
			$res = $client->editById(array_map(function ($i) {
				return array('id' => $i['row']['mautic_id']) + $i['payload'];
			}, $queueEdit));
			foreach ($queueEdit as $k => $item) {
				if (!$res[$k]['ok'] && $res[$k]['missing']) {
					$queueNew[] = $item;	// deleted in Mautic: created again by email
				} else {
					$results[] = array($item, $res[$k]);
				}
			}
		}
		if ($queueNew) {
			$res = $client->upsertByEmail(array_map(function ($i) {
				return $i['payload'];
			}, $queueNew));
			foreach ($queueNew as $k => $item) {
				$results[] = array($item, $res[$k]);
			}
		}

		// Plan of each contact sent, recorded before any segment call (R15)
		$plans = array();
		foreach ($results as $k => $pair) {
			list($item, $r) = $pair;
			$row = $item['row'];
			if (!$r['ok']) {	// RF28: this contact in error with the reason given by Mautic, the others go on
				$this->tracking->saveLink(array('fk_socpeople' => $row['rowid'], 'mautic_id' => $row['mautic_id'] ?: null, 'email' => DolimauticRules::normalizeEmail($row['email']),
					'hash' => '', 'segments_sent' => DolimauticRules::encodeSegments($item['sent']), 'status' => DolimauticTracking::STATUS_ERROR,
					'error_msg' => dol_trunc($r['error'], 250, 'right', 'UTF-8', 1), 'date_sync' => $row['date_sync']));
				self::bump($delta, 'errors');
				continue;
			}
			$sameId = ($r['id'] === $item['old_id']);	// new Mautic id (deleted then recreated): the old memberships went with the deleted contact
			$plan = DolimauticRules::sendPlan($item['targets'], $sameId ? $item['sent'] : $empty, $ctx['activeSegments'],
				$sameId && $row['link_status'] !== DolimauticTracking::STATUS_SYNCED, $ctx['mappedSegments']);
			if ($plan['check'] && $r['existed']) {
				try {
					$members = $client->contactSegmentIds($r['id']);
				} catch (DolimauticTransportException $e) {
					if ($e->getCode() !== DolimauticTransportException::ANSWER) {
						throw $e;	// unreachable or refused: the run stops (RF27)
					}
					// Error answer: an unread membership is never taken for "member of nothing" (RF13). Linked, in error, retried next pass.
					dol_syslog('dolimautic: segments of Mautic contact #'.((int) $r['id']).' unreadable ('.$e->getMessage().')', LOG_WARNING);
					$this->tracking->saveLink(array('fk_socpeople' => $row['rowid'], 'mautic_id' => $r['id'], 'email' => $item['payload']['email'],
						'hash' => '', 'segments_sent' => DolimauticRules::encodeSegments($sameId ? $item['sent'] : $empty), 'status' => DolimauticTracking::STATUS_ERROR,
						'error_msg' => self::ERROR_MEMBERSHIP, 'date_sync' => $row['date_sync']));
					self::bump($delta, 'errors');
					continue;
				}
				$plan = DolimauticRules::preexisting($plan, $members);	// RF12, RF13
			}
			$this->tracking->saveLink(array('fk_socpeople' => $row['rowid'], 'mautic_id' => $r['id'], 'email' => $item['payload']['email'],
				'hash' => '', 'segments_sent' => DolimauticRules::encodeSegments(array('added' => array_merge($plan['added'], $plan['remove'], $plan['add']), 'kept' => $plan['kept'])),
				'status' => DolimauticTracking::STATUS_TOSEND, 'error_msg' => '', 'date_sync' => $row['date_sync']));
			$plans[$k] = $plan;
		}

		$toAdd = array();
		foreach ($plans as $k => $plan) {
			foreach ($plan['add'] as $sid) {
				$toAdd[$sid][] = $results[$k][1]['id'];
			}
		}
		$addedOk = array();
		foreach ($toAdd as $sid => $ids) {
			$addedOk[$sid] = $client->addContactsToSegment($sid, $ids);
		}

		foreach ($plans as $k => $plan) {
			list($item, $r) = $results[$k];
			self::bump($delta, $r['existed'] ? 'updated' : 'created');
			// A join reported failed may still have gone through: it stays recorded as ours, so it stays removable (RF13).
			// Harmless when it did not: Mautic 7.2.1 answers success to the removal of a non-member (measured 13/10/2026).
			$added = array_merge($plan['added'], $plan['remove'], $plan['add']);
			$failed = array();
			foreach ($plan['add'] as $sid) {
				if (!empty($addedOk[$sid][$r['id']])) {
					self::bump($delta, 'seg_added');
				} else {
					$failed[] = $sid;
				}
			}
			list($added, $failedRemove) = $this->removeSegments($client, $r['id'], $added, $plan['remove'], $delta);
			$failed = array_merge($failed, $failedRemove);
			$this->tracking->saveLink(array('fk_socpeople' => $item['row']['rowid'], 'mautic_id' => $r['id'], 'email' => $item['payload']['email'],
				'hash' => $failed ? '' : $item['hash'], 'segments_sent' => DolimauticRules::encodeSegments(array('added' => $added, 'kept' => $plan['kept'])),
				'status' => $failed ? DolimauticTracking::STATUS_ERROR : DolimauticTracking::STATUS_SYNCED,
				'error_msg' => $failed ? self::ERROR_SEGMENT : '', 'date_sync' => dol_now()));
			if ($failed) {
				self::bump($delta, 'errors');
			}
		}
		$last = end($rows);
		return count($rows) < $limit ? array('orphans', 0, $delta) : array('push', (int) $last['rowid'], $delta);
	}

	/**
	 * Contacts of the chunk out of scope: one existence call for all of them, then applyExclusion() each
	 *
	 * @param MauticClient                                                         $client   Client
	 * @param array<int,array{0:array<string,mixed>,1:string,2:array{added:int[],kept:int[]}}> $excluded [contact, reason, segments]
	 * @param array<string,mixed>                                                  $ctx      Context
	 * @param array<string,int>                                                    $delta    Report
	 * @return void
	 */
	private function applyExclusions(MauticClient $client, array $excluded, array $ctx, array &$delta): void
	{
		$toCheck = array();
		foreach ($excluded as $e) {
			if ($e[0]['mautic_id'] > 0 && !$this->exclusionUnchanged($e[0], $e[1], $ctx)) {
				$toCheck[] = $e[0]['mautic_id'];
			}
		}
		$existing = $toCheck ? array_flip($client->existingIds($toCheck)) : array();
		foreach ($excluded as $e) {
			$this->applyExclusion($client, $e[0], $e[1], $e[2], isset($existing[$e[0]['mautic_id']]), $ctx, $delta);
		}
	}

	/**
	 * @param array<string,mixed> $row    Contact and tracking
	 * @param string              $reason Exclusion reason
	 * @param array<string,mixed> $ctx    Context
	 * @return bool true when the contact was already ignored for this reason and holds no segment to leave now: nothing to do
	 *              (a segment in error then back, or whose mapping was deleted since, is left at the next pass)
	 */
	private function exclusionUnchanged(array $row, string $reason, array $ctx): bool
	{
		if ($row['link_status'] !== DolimauticTracking::STATUS_IGNORED || $row['hash'] !== DolimauticRules::excludedHash($reason)) {
			return false;
		}
		return !DolimauticRules::segmentPlan(array(), DolimauticRules::decodeSegments($row['segments_sent']), $ctx['activeSegments'], $ctx['mappedSegments'])['remove'];
	}

	/**
	 * A contact out of scope leaves the segments the module added (RF10); "do not contact" when it no longer wants emails (RF11).
	 * The memory of pre-existing memberships ("kept") is dropped: a return in scope reads them again (RF13).
	 *
	 * @param MauticClient                   $client Client
	 * @param array<string,mixed>            $row    Contact and tracking
	 * @param string                         $reason Exclusion reason
	 * @param array{added:int[],kept:int[]} $sent   Segments
	 * @param bool                           $exists The Mautic contact still exists
	 * @param array<string,mixed>            $ctx    Context
	 * @param array<string,int>              $delta  Report
	 * @return void
	 */
	private function applyExclusion(MauticClient $client, array $row, string $reason, array $sent, bool $exists, array $ctx, array &$delta): void
	{
		self::bump($delta, 'ignored');
		if ($this->exclusionUnchanged($row, $reason, $ctx)) {
			return;	// nothing changed since the last pass
		}
		$hash = DolimauticRules::excludedHash($reason);
		$mid = $row['mautic_id'];
		$added = $sent['added'];
		$failed = array();	// segments, or 'dnc', whose call failed: retried at the next pass
		if ($mid > 0 && !$exists) {
			$mid = 0;	// deleted in Mautic: no membership left, nobody to mark; a return in scope creates it again (RF29)
			$added = array();
		}
		if ($mid > 0) {
			$remove = DolimauticRules::segmentPlan(array(), $sent, $ctx['activeSegments'], $ctx['mappedSegments'])['remove'];
			list($added, $failed) = $this->removeSegments($client, $mid, $added, $remove, $delta);
			if ($reason === DolimauticRules::REASON_NO_EMAIL && !$client->hasDoNotContact($mid)) {	// a consent given in Mautic is never lifted
				if ($client->addDoNotContact($mid, 'Dolibarr')) {
					self::bump($delta, 'dnc_out');
				} else {
					$failed[] = 'dnc';
				}
			}
		}
		$this->tracking->saveLink(array('fk_socpeople' => $row['rowid'], 'mautic_id' => $mid ?: null,
			'email' => DolimauticRules::normalizeEmail($row['email']), 'hash' => $failed ? '' : $hash,
			'segments_sent' => DolimauticRules::encodeSegments(array('added' => $added, 'kept' => array())),
			'status' => DolimauticTracking::STATUS_IGNORED, 'error_msg' => $reason, 'date_sync' => $row['date_sync']));
	}

	/**
	 * Contacts deleted in Dolibarr: leave the segments the module added (RF10). A row with a Mautic id is kept, marked "deleted in Dolibarr":
	 * the import keeps recognising that Mautic contact and never creates the deleted card again, at this pass or a later one.
	 *
	 * @param MauticClient $client     Client
	 * @param int          $afterRowid Keyset cursor
	 * @param int          $limit      Chunk size
	 * @return array{0:string,1:int,2:array<string,int>}
	 */
	private function stepOrphans(MauticClient $client, int $afterRowid, int $limit): array
	{
		$ctx = $this->context();
		$rows = $this->tracking->loadOrphans($afterRowid, $limit);
		$delta = array();
		$ids = array_filter(array_column($rows, 'mautic_id'));
		$existing = $ids ? array_flip($client->existingIds($ids)) : array();
		foreach ($rows as $row) {
			$failed = array();
			if (isset($existing[$row['mautic_id']])) {	// a contact deleted in Mautic too has no membership left
				$sent = DolimauticRules::decodeSegments($row['segments_sent']);
				$remove = DolimauticRules::segmentPlan(array(), $sent, $ctx['activeSegments'], $ctx['mappedSegments'])['remove'];
				list(, $failed) = $this->removeSegments($client, $row['mautic_id'], $sent['added'], $remove, $delta);
			}
			if (!$failed) {
				if ($row['mautic_id'] > 0) {
					$this->tracking->markDeleted($row['rowid']);
				} else {
					$this->tracking->deleteLink($row['rowid']);	// never sent: nothing the import could bring back
				}
				self::bump($delta, 'orphans');
			}
		}
		$last = end($rows);
		return count($rows) < $limit ? array('import', 0, $delta) : array('orphans', (int) $last['rowid'], $delta);
	}

	/**
	 * Unsubscribes and bounces seen in Mautic: every Dolibarr contact with that address stops receiving emails (RF14).
	 * Only reasons 1 (unsubscribed) and 2 (bounced) come down; 3 (manual) is what this module itself posts. The reason is the integer read
	 * on the Mautic contact, never the text label of the activity feed (it depends on the Mautic language).
	 *
	 * @param MauticClient $client Client
	 * @param int          $page   Page of the activity feed, from 0
	 * @param int          $limit  Events per page
	 * @return array{0:string,1:int,2:array<string,int>}
	 */
	private function stepDnc(MauticClient $client, int $page, int $limit): array
	{
		$since = getDolGlobalString('DOLIMAUTIC_CURSOR_DNC', '1970-01-01 00:00:00');	// decision D4: the whole history at the first pass
		$res = $client->doNotContactEvents($since, $page + 1, $limit);
		$delta = array();
		$ids = array_values(array_unique(array_column($res['events'], 'contact_id')));
		foreach ($ids ? $client->contactsByIds($ids) : array() as $mc) {
			if (($mc['dnc_reason'] !== 1 && $mc['dnc_reason'] !== 2) || $mc['email'] === '') {
				continue;
			}
			foreach (array_unique(array_values($this->tracking->contactIdsByEmail($mc['email']))) as $address) {
				if ($this->contacts->markNoEmail($address)) {	// the list is keyed by the address as stored in Dolibarr
					self::bump($delta, 'dnc_in');
				}
			}
		}
		if ($res['more']) {
			return array('dnc', $page + 1, $delta);
		}
		// Last page done: the cursor moves to the latest event processed (the feed is in ascending order). Before that it stays, so a
		// run stopped in the middle reads the same events again instead of losing them.
		$dates = array_filter(array_column($res['events'], 'date'));
		if ($dates && max($dates) > $since) {
			$this->setCursor('DOLIMAUTIC_CURSOR_DNC', max($dates));
		}
		return array('push', 0, $delta);
	}

	/**
	 * @param string $name  Constant of the cursor
	 * @param string $value UTC Y-m-d H:i:s
	 * @return void
	 */
	private function setCursor(string $name, string $value): void
	{
		global $conf;
		if (!function_exists('dolibarr_set_const')) {
			require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';	// not loaded in CLI (cron)
		}
		dolibarr_set_const($this->db, $name, $value, 'chaine', 0, '', $conf->entity);
	}

	/**
	 * Contacts created in Mautic after the import date: created or linked in Dolibarr (RF15, RF16, RF17)
	 *
	 * @param MauticClient $client Client
	 * @param int          $start  Offset in the Mautic list
	 * @param int          $limit  Page size
	 * @return array{0:string,1:int,2:array<string,int>}
	 */
	private function stepImport(MauticClient $client, int $start, int $limit): array
	{
		if (!getDolGlobalInt('DOLIMAUTIC_IMPORT_ENABLED')) {
			return array('finish', 0, array());
		}
		$since = max(getDolGlobalString('DOLIMAUTIC_IMPORT_FROM'), getDolGlobalString('DOLIMAUTIC_CURSOR_CREATED'));	// same UTC format: string order = date order
		$res = $client->contactsCreatedSince($since, $start, $limit);
		$tracked = array_flip($this->tracking->linkedMauticIds(array_column($res['contacts'], 'id')));
		$segmentCategories = $this->segments()->categoriesBySegment();
		$empty = DolimauticRules::encodeSegments(array('added' => array(), 'kept' => array()));
		$delta = array();
		foreach ($res['contacts'] as $mc) {
			if ($mc['email'] === '' || isset($tracked[$mc['id']])) {
				continue;	// no address, or already known (created by our own push included)
			}
			$link = array('mautic_id' => $mc['id'], 'email' => $mc['email'], 'hash' => '', 'segments_sent' => $empty,
				'status' => DolimauticTracking::STATUS_TOSEND, 'error_msg' => '', 'date_sync' => null);
			$existing = $this->tracking->contactIdsByEmail($mc['email']);
			if ($existing) {	// RF16: linked, nothing created
				$this->db->begin();
				foreach (array_keys($existing) as $rowid) {
					$this->tracking->saveLink(array('fk_socpeople' => $rowid) + $link);
				}
				$this->db->commit();
				self::bump($delta, 'linked');
				continue;
			}
			$categories = array();
			foreach ($client->contactSegmentIds($mc['id']) as $sid) {
				$categories = array_merge($categories, $segmentCategories[$sid] ?? array());
			}
			// One transaction per contact: a contact Dolibarr refuses (value too long, invalid) is undone alone, recorded in the control
			// list, and the pass goes on; the cursor still moves, so it never blocks the next passes. Moving the import date back retries it.
			$this->db->begin();
			$contactId = $this->contacts->createFromMautic($mc, array_values(array_unique($categories)));
			if ($contactId <= 0) {
				$this->db->rollback();
				dol_syslog('dolimautic: Mautic contact #'.((int) $mc['id']).' not created in Dolibarr', LOG_WARNING);	// no address, no name (RF31)
				$this->tracking->saveLink(array('fk_socpeople' => -$mc['id'], 'status' => DolimauticTracking::STATUS_ERROR, 'error_msg' => self::ERROR_IMPORT) + $link);
				self::bump($delta, 'errors');
				continue;
			}
			$this->tracking->saveLink(array('fk_socpeople' => $contactId) + $link);
			$this->db->commit();
			self::bump($delta, 'imported');
		}
		if ($res['more']) {
			return array('import', $start + $limit, $delta);
		}
		// Last page done: the cursor moves to the start of the run (what was created in Mautic since is read at the next pass)
		$this->setCursor('DOLIMAUTIC_CURSOR_CREATED', $this->runStart !== '' ? $this->runStart : gmdate('Y-m-d H:i:s', dol_now()));
		return array('finish', 0, $delta);
	}

	/**
	 * End of the run: one summary line in the journal (RF31, counters only: no secret, address or name), lock released
	 *
	 * @param string $runId Run id
	 * @return array<string,int> Report
	 */
	private function finish(string $runId): array
	{
		$stats = $this->stats;
		dol_syslog('dolimautic: run '.$runId.' done '.json_encode($stats), LOG_INFO);
		$this->lock->release($runId);
		return $stats;
	}

	/**
	 * Cron job (RF18): the same run() called until the end. Works on the current company only.
	 *
	 * @return int 0 if OK, -1 if KO (cron convention)
	 */
	public function doScheduledSync()
	{
		$this->output = '';
		$this->error = '';
		$this->errors = array();
		$limit = getDolGlobalInt('DOLIMAUTIC_BATCH_SIZE', 50);
		$res = $this->run('start', 0, $limit);
		while (!$res['done']) {
			$res = $this->run($res['step'], $res['offset'], $limit, $res['run']);
		}
		$this->output = $this->formatBilan($res['bilan']);
		if ($res['error'] !== '') {
			$this->error = $res['error'];
			$this->errors[] = $res['error'];
			$this->output = $res['error']."\n".$this->output;
			return -1;
		}
		return 0;
	}

	/**
	 * @param array<string,int> $bilan Counters
	 * @return string One "label : value" per line (cron history)
	 */
	public function formatBilan(array $bilan): string
	{
		global $langs;
		$langs->loadLangs(array('dolimautic@dolimautic'));
		$lines = array();
		foreach (self::STAT_KEYS as $k) {
			$lines[] = $langs->transnoentities('DolimauticStat'.$k).' : '.((int) ($bilan[$k] ?? 0));
		}
		return implode("\n", $lines);
	}
}
