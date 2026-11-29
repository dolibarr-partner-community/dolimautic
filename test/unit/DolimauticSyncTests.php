<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * Tracking held in memory: what the engine records, contact by contact (R15)
 */
class DolimauticFakeTracking extends DolimauticTracking
{
	/** @var array<int,array<string,mixed>> Contacts of the chunk, as loadChunk() returns them */
	public $rows = array();
	/** @var array<int,array<string,mixed>> fk_socpeople => last row saved */
	public $saved = array();

	public function __construct()
	{
		parent::__construct(null);
	}

	public function categoryParents(): array
	{
		return array(3 => 0, 4 => 0);
	}

	public function loadChunk(array $cats, int $afterRowid, int $limit): array
	{
		return array_values(array_filter($this->rows, function ($r) use ($afterRowid) {
			return $r['rowid'] > $afterRowid;
		}));
	}

	public function countCandidates(array $cats): int
	{
		return count($this->rows);
	}

	/** @var array<int,array{rowid:int,mautic_id:int,segments_sent:string|null}> Tracking rows whose contact was deleted in Dolibarr */
	public $orphans = array();
	/** @var int[] Tracking rows forgotten (deleteLink) */
	public $forgotten = array();
	/** @var int[] Tracking rows kept as "deleted in Dolibarr" (markDeleted) */
	public $markedDeleted = array();

	public function loadOrphans(int $afterRowid, int $limit): array
	{
		// as the SQL: a row already marked deleted is not read again
		return array_values(array_filter($this->orphans, function ($r) use ($afterRowid) {
			return $r['rowid'] > $afterRowid && !in_array($r['rowid'], $this->markedDeleted, true);
		}));
	}

	public function deleteLink(int $rowid): int
	{
		foreach ($this->orphans as $r) {
			if ($r['rowid'] === $rowid) {
				$this->tracked = array_values(array_diff($this->tracked, array($r['mautic_id'])));	// as the SQL: the Mautic id is no longer known
			}
		}
		$this->forgotten[] = $rowid;
		return 1;
	}

	public function markDeleted(int $rowid): int
	{
		$this->markedDeleted[] = $rowid;	// as the SQL: the row and its Mautic id stay, so linkedMauticIds() still returns it
		return 1;
	}

	public function eligibleEmails(array $cats): array
	{
		return array();
	}

	public function saveLink(array $row): int
	{
		$this->saved[(int) $row['fk_socpeople']] = $row;
		return 1;
	}

	/** @var array<string,array<int,string>> normalized email => rowid => email as stored */
	public $byEmail = array();
	/** @var int[] Mautic ids already tracked */
	public $tracked = array();

	public function contactIdsByEmail(string $email): array
	{
		return $this->byEmail[DolimauticRules::normalizeEmail($email)] ?? array();
	}

	public function linkedMauticIds(array $ids): array
	{
		return array_values(array_intersect($ids, $this->tracked));
	}
}

/**
 * Dolibarr side of the return flow, held in memory
 */
class DolimauticFakeContacts extends DolimauticContacts
{
	/** @var string[] Addresses marked "no email" */
	public $marked = array();
	/** @var string[] Addresses already marked before the pass */
	public $alreadyMarked = array();
	/** @var array<int,array{mc:array<string,mixed>,categories:int[]}> Contacts created */
	public $created = array();
	/** @var int Id returned by the next creation (<= 0 = failure) */
	public $nextId = 100;
	/** @var string[] Addresses whose creation Dolibarr refuses */
	public $refused = array();

	public function __construct()
	{
		parent::__construct(null);
	}

	public function markNoEmail(string $address): bool
	{
		if (in_array($address, $this->alreadyMarked, true)) {
			return false;
		}
		$this->marked[] = $address;
		return true;
	}

	public function createFromMautic(array $mc, array $categoryIds): int
	{
		if ($this->nextId <= 0 || in_array($mc['email'], $this->refused, true)) {
			return -1;
		}
		$this->created[$this->nextId] = array('mc' => $mc, 'categories' => $categoryIds);
		return $this->nextId++;
	}
}

/**
 * Run lock held in memory: same contract as DolimauticLock (one holder, counters shared between the requests of a run)
 */
class DolimauticFakeLock extends DolimauticLock
{
	/** @var string|null Run holding the lock (null = nobody: any run id is accepted, for tests of a single step) */
	public $holder = null;
	/** @var array<string,int> */
	public $stats = array();
	/** @var bool The lock was lost (expired and taken by another run) */
	public $lost = false;
	/** @var array{0:string,1:int}|null Only chunk the run may ask for (null = not yet known: anything goes, for tests of a single step) */
	public $next = null;
	/** @var bool Next touch() fails like a database error */
	public $failTouch = false;

	public function __construct()
	{
	}

	public function acquire(string $runId): bool
	{
		if ($this->holder !== null) {
			return false;
		}
		$this->holder = $runId;
		$this->next = array('dnc', 0);
		return true;
	}

	public function touch(string $runId, ?array $delta = null, ?array $next = null): ?array
	{
		if ($this->failTouch && $delta !== null) {
			throw new DolimauticException('database');
		}
		if ($this->lost || ($this->holder !== null && $this->holder !== $runId)) {
			return null;
		}
		foreach ((array) $delta as $k => $v) {
			$this->stats[$k] = ($this->stats[$k] ?? 0) + (int) $v;
		}
		$this->next = $next ?? $this->next;
		return array('start' => '2026-10-12 09:00:00', 'stats' => $this->stats, 'next' => $this->next);
	}

	public function release(string $runId): void
	{
		if ($this->holder === $runId) {
			$this->holder = null;
		}
	}
}

/**
 * llx_const reduced to the one row of the lock, answering the four statements of DolimauticLock (unique key on name + entity)
 */
class DolimauticFakeConstDb
{
	/** @var string|null Value of the lock row (null = no row) */
	public $row = null;
	/** @var bool Statements fail like a database error */
	public $failing = false;
	/** @var int */
	private $affected = 0;

	public function prefix()
	{
		return 'llx_';
	}

	public function escape($s)
	{
		return $s;
	}

	public function affected_rows($res)
	{
		return $this->affected;
	}

	public function fetch_object($res)
	{
		return $this->row === null ? false : (object) array('value' => $this->row);
	}

	public function query($sql)
	{
		$this->affected = 0;
		if ($this->failing) {
			return false;
		}
		if (strpos($sql, 'SELECT') === 0) {
			return true;
		}
		if (strpos($sql, 'INSERT') === 0) {
			if ($this->row !== null) {
				return false;	// uk_const
			}
			preg_match("/VALUES \\('DOLIMAUTIC_LOCK', \\d+, '(.*)', 'chaine'/", $sql, $m);
			$this->row = $m[1];
			$this->affected = 1;
			return true;
		}
		if (strpos($sql, 'UPDATE') === 0) {
			preg_match("/SET value = '(.*)' WHERE name = 'DOLIMAUTIC_LOCK' AND entity = \\d+ AND value = '(.*)'$/", $sql, $m);
			if ($this->row !== null && $this->row === $m[2]) {
				$this->affected = ($m[1] === $this->row) ? 0 : 1;	// MariaDB: an identical value is "0 rows affected"
				$this->row = $m[1];
			}
			return true;
		}
		if (preg_match("/^DELETE .* AND value = '(.*)'$/", $sql, $m)) {
			if ($this->row === $m[1]) {
				$this->row = null;
				$this->affected = 1;
			}
			return true;
		}
		throw new LogicException('unexpected statement '.$sql);
	}
}

/**
 * Database handler reduced to the transaction counters the engine touches
 */
class DolimauticFakeDb
{
	/** @var int */
	public $transaction_opened = 0;
	/** @var string[] */
	public $log = array();

	public function begin()
	{
		$this->transaction_opened++;
		$this->log[] = 'begin';
	}

	public function commit()
	{
		$this->transaction_opened--;
		$this->log[] = 'commit';
	}

	public function rollback()
	{
		$this->transaction_opened--;
		$this->log[] = 'rollback';
	}
}

/**
 * Engine tests with a fake Mautic transport and an in-memory tracking (R15, RF8, RF10, RF13)
 */
trait DolimauticSyncTests
{
	/**
	 * Mappings: category 3 -> segment 30, category 4 -> segment 31 by default
	 *
	 * @param array<int,array{0:int,1:int}> $pairs  Active mappings
	 * @param int[]|null                    $mapped Segments of every mapping, whatever its status (null = those of $pairs)
	 */
	private function segments(array $pairs = array(array(3, 30), array(4, 31)), ?array $mapped = null)
	{
		return new class ($pairs, $mapped) {
			private $pairs;
			private $mapped;

			public function __construct($pairs, $mapped)
			{
				$this->pairs = $pairs;
				$this->mapped = $mapped;
			}

			public function activePairs()
			{
				return $this->pairs;
			}

			public function mappedSegmentIds()
			{
				return $this->mapped ?? array_values(array_unique(array_column($this->pairs, 1)));
			}

			public function refreshStatus($segments)
			{
				return 0;
			}

			public function categoriesBySegment()
			{
				$out = array();
				foreach ($this->pairs as $p) {
					$out[$p[1]][] = $p[0];
				}
				return $out;
			}
		};
	}

	/** Contact of the chunk with its tracking row */
	private function row(int $rowid, array $over = array()): array
	{
		return $over + array('rowid' => $rowid, 'statut' => 1, 'email' => 'c'.$rowid.'@example.test', 'no_email' => 0, 'firstname' => 'F', 'lastname' => 'L',
			'phone' => '', 'mobile' => '', 'company' => '', 'address' => '', 'zip' => '', 'town' => '', 'country' => '',
			'link_id' => 0, 'mautic_id' => 0, 'link_email' => '', 'hash' => '', 'segments_sent' => null, 'link_status' => -1, 'date_sync' => null,
			'categories' => array(3));
	}

	private function engine(MauticClient $client, DolimauticFakeTracking $tracking, ?DolimauticFakeContacts $contacts = null, $db = null, ?DolimauticFakeLock $lock = null, $segments = null): DolimauticSync
	{
		return new DolimauticSync($db ?? (object) array('transaction_opened' => 0), $client, $tracking, $segments ?? $this->segments(), $contacts, $lock ?? new DolimauticFakeLock());	// no open transaction: nothing to roll back
	}

	/** Mautic contact as listed by GET contacts (keyed by id) */
	private function listed(array $contacts): array
	{
		$out = array();
		foreach ($contacts as $id => $c) {
			$out[$id] = array('id' => $id, 'fields' => array('all' => array('email' => $c[0], 'firstname' => $c[1] ?? 'F', 'lastname' => $c[2] ?? 'L', 'phone' => '', 'mobile' => '')),
				'doNotContact' => ($c[3] ?? 0) ? array(array('channel' => 'email', 'reason' => $c[3])) : array());
		}
		return $out;
	}

	private function dncEvents(array $ids): array
	{
		return array_map(function ($id) {
			return array('event' => 'lead.donotcontact', 'timestamp' => '2026-10-12T20:20:07+00:00', 'contactId' => (string) $id, 'details' => array('dnc' => array('reason' => 'any label')));
		}, $ids);
	}

	public function testDncStepMarksEveryContactOfAnAddressForUnsubscribeAndBounceOnly(): void	// RF14, controller ruling: integer reason, never the label
	{
		$tracking = new DolimauticFakeTracking();
		$tracking->byEmail = array(
			'a@example.test' => array(10 => 'A@Example.test', 11 => 'a@example.test', 12 => 'a@example.test'),
			'b@example.test' => array(13 => 'b@example.test'),
			'c@example.test' => array(14 => 'c@example.test'),
		);
		$contacts = new DolimauticFakeContacts();
		$client = $this->client(array(
			array(200, array('total' => 4, 'events' => $this->dncEvents(array(4, 5, 6, 4)))),
			array(200, array('total' => 3, 'contacts' => $this->listed(array(4 => array('a@example.test', 'F', 'L', 1), 5 => array('b@example.test', 'F', 'L', 2), 6 => array('c@example.test', 'F', 'L', 3))))),
		));
		$res = $this->engine($client, $tracking, $contacts)->run('dnc', 0, 50);
		$this->assertSame('', $res['error']);
		$this->assertSame('push', $res['step']);
		$this->assertSame(array('A@Example.test', 'a@example.test', 'b@example.test'), $contacts->marked);	// one per stored address, 12 = same address as 11; c is manual (3): untouched
		$this->assertSame(3, $res['bilan']['dnc_in']);
		$this->assertStringContainsString('filters[dateFrom]=1970-01-01 00:00:00', urldecode($this->calls[0]['url']));	// D4: whole history at the first pass
		$this->assertStringContainsString('search=ids%3A4%2C5%2C6', $this->calls[1]['url']);
	}

	public function testDncStepAlreadyMarkedAddressIsNotCountedAgain(): void
	{
		$tracking = new DolimauticFakeTracking();
		$tracking->byEmail = array('a@example.test' => array(10 => 'a@example.test'));
		$contacts = new DolimauticFakeContacts();
		$contacts->alreadyMarked = array('a@example.test');
		$client = $this->client(array(
			array(200, array('total' => 1, 'events' => $this->dncEvents(array(4)))),
			array(200, array('total' => 1, 'contacts' => $this->listed(array(4 => array('a@example.test', 'F', 'L', 1))))),
		));
		$res = $this->engine($client, $tracking, $contacts)->run('dnc', 0, 50);
		$this->assertSame(array(), $contacts->marked);
		$this->assertArrayNotHasKey('dnc_in', $res['bilan']);
	}

	public function testDncStepPagesThroughTheFeedFromTheStoredCursor(): void
	{
		$GLOBALS['dolimauticTestConf']['DOLIMAUTIC_CURSOR_DNC'] = '2026-10-12 08:00:00';
		try {
			$client = $this->client(array(array(200, array('total' => 3, 'events' => $this->dncEvents(array())))));
			$res = $this->engine($client, new DolimauticFakeTracking(), new DolimauticFakeContacts())->run('dnc', 0, 2);
			$this->assertSame('dnc', $res['step']);
			$this->assertSame(1, $res['offset']);	// engine page from 0, Mautic page from 1; 3 events > 1 x 2: one more page
			$this->assertStringContainsString('page=1', $this->calls[0]['url']);
			$this->assertStringContainsString('filters[dateFrom]=2026-10-12 08:00:00', urldecode($this->calls[0]['url']));
		} finally {
			unset($GLOBALS['dolimauticTestConf']['DOLIMAUTIC_CURSOR_DNC']);
		}
	}

	public function testImportDisabledDoesNothing(): void	// RF17
	{
		$contacts = new DolimauticFakeContacts();
		$client = $this->client(array());
		$res = $this->engine($client, new DolimauticFakeTracking(), $contacts)->run('import', 0, 50);
		$this->assertSame('finish', $res['step']);
		$this->assertCount(0, $this->calls);
		$this->assertSame(array(), $contacts->created);
	}

	public function testImportCreatesLinksAndSkipsAsSpecified(): void	// RF15, RF16
	{
		$GLOBALS['dolimauticTestConf'] = array('DOLIMAUTIC_IMPORT_ENABLED' => 1, 'DOLIMAUTIC_IMPORT_FROM' => '2026-10-12 00:00:00', 'DOLIMAUTIC_CURSOR_CREATED' => '2026-10-12 08:00:00');
		try {
			$tracking = new DolimauticFakeTracking();
			$tracking->tracked = array(2);
			$tracking->byEmail = array('known@example.test' => array(21 => 'Known@Example.test', 22 => 'known@example.test'));
			$contacts = new DolimauticFakeContacts();
			$db = new DolimauticFakeDb();
			$client = $this->client(array(
				array(200, array('total' => 5, 'contacts' => $this->listed(array(
					1 => array(''), 2 => array('tracked@example.test'), 3 => array('known@example.test'), 4 => array('new@example.test', 'Ne', 'W'), 5 => array('gone@example.test', 'G', 'One', 1))))),
				array(200, array('total' => 1, 'lists' => array(30 => array('id' => 30)))),	// segments of 4
				array(200, array('total' => 0, 'lists' => array())),	// segments of 5
			));
			$res = $this->engine($client, $tracking, $contacts, $db)->run('import', 0, 50);
			$this->assertSame('', $res['error']);
			$this->assertSame('finish', $res['step']);
			$this->assertStringContainsString('2026-10-12 08:00:00', urldecode($this->calls[0]['url']));	// the later of the import date and the cursor
			$this->assertSame(array(100, 101), array_keys($contacts->created));
			$this->assertSame(array(3), $contacts->created[100]['categories']);	// category mapped to segment 30
			$this->assertSame(array(), $contacts->created[101]['categories']);
			$this->assertTrue($contacts->created[101]['mc']['dnc']);	// carried over: consent expressed in Mautic
			$this->assertSame(array(21, 22, 100, 101), array_keys($tracking->saved));	// the address in Dolibarr is linked to every contact, nothing created for it
			$this->assertSame(3, $tracking->saved[21]['mautic_id']);
			$this->assertSame(DolimauticTracking::STATUS_TOSEND, $tracking->saved[100]['status']);
			$this->assertSame(2, $res['bilan']['imported']);
			$this->assertSame(1, $res['bilan']['linked']);
			$this->assertSame(array('begin', 'commit', 'begin', 'commit', 'begin', 'commit'), $db->log);	// one transaction per contact: one refusal never undoes the others
		} finally {
			$GLOBALS['dolimauticTestConf'] = array();
		}
	}

	public function testImportRefusedByDolibarrIsRecordedAndThePassGoesOnAndTheCursorMoves(): void	// final review, Important 1
	{
		$GLOBALS['dolimauticTestCursors'] = array();
		$GLOBALS['dolimauticTestConf'] = array('DOLIMAUTIC_IMPORT_ENABLED' => 1, 'DOLIMAUTIC_IMPORT_FROM' => '2026-10-12 00:00:00');
		try {
			$tracking = new DolimauticFakeTracking();
			$contacts = new DolimauticFakeContacts();
			$contacts->refused = array('bad@example.test');
			$db = new DolimauticFakeDb();
			$client = $this->client(array(
				array(200, array('total' => 2, 'contacts' => $this->listed(array(4 => array('bad@example.test'), 5 => array('good@example.test'))))),
				array(200, array('total' => 0, 'lists' => array())),	// segments of 4
				array(200, array('total' => 0, 'lists' => array())),	// segments of 5
			));
			$res = $this->engine($client, $tracking, $contacts, $db)->run('import', 0, 50);
			$this->assertSame('', $res['error']);
			$this->assertSame('finish', $res['step']);
			$this->assertSame(array(100), array_keys($contacts->created), 'the next contact is still created');
			$this->assertSame(array('begin', 'rollback', 'begin', 'commit'), $db->log);
			$err = $tracking->saved[-4];	// no Dolibarr contact: the row is keyed by the Mautic id
			$this->assertSame(4, $err['mautic_id']);
			$this->assertSame(DolimauticTracking::STATUS_ERROR, $err['status']);
			$this->assertSame(DolimauticSync::ERROR_IMPORT, $err['error_msg']);
			$this->assertSame(1, $res['bilan']['errors']);
			$this->assertSame(1, $res['bilan']['imported']);
			$this->assertSame('2026-10-12 09:00:00', $this->cursorOf('DOLIMAUTIC_CURSOR_CREATED'), 'the cursor moves: the refused contact does not block the next passes');
			$this->assertStringNotContainsString('bad@example.test', implode("\n", $GLOBALS['dolimauticTestLog'] ?? array()));
		} finally {
			$GLOBALS['dolimauticTestConf'] = array();
			$GLOBALS['dolimauticTestCursors'] = array();
		}
	}

	public function testUnconfiguredModuleSaysSoAndTakesNoLock(): void	// not "unreachable"
	{
		$lock = new DolimauticFakeLock();
		$res = $this->engine(new MauticClient('', '', ''), new DolimauticFakeTracking(), null, null, $lock)->run('start', 0, 50);
		$this->assertTrue($res['done']);
		$this->assertSame('DolimauticErrorNotConfigured', $res['error']);
		$this->assertNull($lock->holder);
	}

	public function testDeletedMappingRemovesOnlyWhatTheModuleAddedAtTheNextPass(): void	// ruling 13/10/2026, RF13
	{
		$tracking = new DolimauticFakeTracking();
		// 31 was added by the module, its mapping deleted since; 32 was there before the module
		$tracking->rows = array($this->row(1, array('mautic_id' => 7, 'link_status' => 1, 'hash' => 'old', 'segments_sent' => '{"added":[30,31],"kept":[32]}')));
		$client = $this->client(array(
			array(200, array('contacts' => array($this->contactFixture(7, 'c1@example.test')), 'statusCodes' => array(200))),	// batch/edit
			array(200, array('success' => 1)),	// removal from 31
		));
		$res = $this->engine($client, $tracking, null, null, null, $this->segments(array(array(3, 30)), array(30)))->run('push', 0, 50);
		$this->assertSame('', $res['error']);
		$this->assertCount(2, $this->calls);
		$this->assertStringEndsWith('/segments/31/contact/7/remove', $this->calls[1]['url']);
		$saved = DolimauticRules::decodeSegments($tracking->saved[1]['segments_sent']);
		$this->assertSame(array(30), $saved['added']);
		$this->assertSame(array(32), $saved['kept']);
		$this->assertSame(DolimauticTracking::STATUS_SYNCED, $tracking->saved[1]['status']);
	}

	public function testInactiveAndUnsubscribedContactGetsDoNotContactInMautic(): void	// RF11 whatever the activity
	{
		$tracking = new DolimauticFakeTracking();
		$tracking->rows = array($this->row(1, array('statut' => 0, 'no_email' => 1, 'mautic_id' => 7, 'link_status' => 1, 'segments_sent' => '{"added":[30],"kept":[]}')));
		$client = $this->client(array(
			array(200, array('total' => 1, 'contacts' => array(7 => array('id' => 7)))),	// still in Mautic
			array(200, array('success' => 1)),	// removal from 30
			array(200, array('contact' => array('id' => 7, 'doNotContact' => array()))),
			array(200, array('contact' => array('id' => 7))),	// dnc/email/add
		));
		$res = $this->engine($client, $tracking)->run('push', 0, 50);
		$this->assertSame('', $res['error']);
		$this->assertStringEndsWith('/contacts/7/dnc/email/add', $this->calls[3]['url']);
		$this->assertSame(1, $res['bilan']['dnc_out']);
		$this->assertSame(DolimauticRules::REASON_NO_EMAIL, $tracking->saved[1]['error_msg']);
	}

	public function testImportMoreMautic(): void
	{
		$GLOBALS['dolimauticTestConf'] = array('DOLIMAUTIC_IMPORT_ENABLED' => 1, 'DOLIMAUTIC_IMPORT_FROM' => '2026-10-12 00:00:00');
		try {
			$client = $this->client(array(array(200, array('total' => 9, 'contacts' => array()))));
			$res = $this->engine($client, new DolimauticFakeTracking(), new DolimauticFakeContacts(), new DolimauticFakeDb())->run('import', 0, 5);
			$this->assertSame('import', $res['step']);
			$this->assertSame(5, $res['offset']);
		} finally {
			$GLOBALS['dolimauticTestConf'] = array();
		}
	}

	public function testRemovalInterruptedByMauticStaysRecordedAsAdded(): void	// R15, RF8: never lose a membership the module posed
	{
		$tracking = new DolimauticFakeTracking();
		$tracking->rows = array($this->row(1, array('mautic_id' => 7, 'link_status' => 1, 'segments_sent' => '{"added":[30,31],"kept":[]}')));
		$client = $this->client(array(
			array(200, array('contacts' => array($this->contactFixture(7, 'c1@example.test')), 'statusCodes' => array(200))),	// batch/edit
			array(0, ''),	// removal from 31: Mautic unreachable
		));
		$res = $this->engine($client, $tracking)->run('push', 0, 50);
		$this->assertNotSame('', $res['error']);
		$this->assertStringEndsWith('/segments/31/contact/7/remove', $this->calls[1]['url']);
		$saved = $tracking->saved[1];
		$this->assertSame(array(30, 31), DolimauticRules::decodeSegments($saved['segments_sent'])['added']);
		$this->assertNotSame(DolimauticTracking::STATUS_SYNCED, $saved['status']);
	}

	public function testJoinReportedFailedStaysRemovable(): void	// RF13: removing a non-member answers success (measured), keeping it is harmless
	{
		$tracking = new DolimauticFakeTracking();
		$tracking->rows = array($this->row(1));
		$client = $this->client(array(
			array(201, array('contacts' => array($this->contactFixture(7, 'c1@example.test')), 'statusCodes' => array(201))),	// batch/new
			array(200, array('success' => 1, 'details' => array(7 => array('success' => false)))),	// join of 30 reported failed
		));
		$res = $this->engine($client, $tracking)->run('push', 0, 50);
		$this->assertSame('', $res['error']);
		$saved = $tracking->saved[1];
		$this->assertSame(array(30), DolimauticRules::decodeSegments($saved['segments_sent'])['added']);
		$this->assertSame(DolimauticTracking::STATUS_ERROR, $saved['status']);
		$this->assertSame(DolimauticSync::ERROR_SEGMENT, $saved['error_msg']);
		$this->assertSame('', $saved['hash']);
	}

	public function testExcludedContactsCheckedInMauticOncePerChunk(): void	// RF10 at volume: one existence call, then one removal per membership
	{
		$tracking = new DolimauticFakeTracking();
		$tracking->rows = array(
			$this->row(1, array('statut' => 0, 'mautic_id' => 7, 'link_status' => 1, 'segments_sent' => '{"added":[30],"kept":[]}')),
			$this->row(2, array('statut' => 0, 'mautic_id' => 8, 'link_status' => 1, 'segments_sent' => '{"added":[30],"kept":[]}')),
			$this->row(3, array('statut' => 0, 'mautic_id' => 9, 'link_status' => 1, 'segments_sent' => '{"added":[30],"kept":[]}')),
		);
		$client = $this->client(array(
			array(200, array('total' => 2, 'contacts' => array(7 => array('id' => 7), 8 => array('id' => 8)))),	// 9 deleted in Mautic
			array(200, array('success' => 1)),
			array(200, array('success' => 1)),
		));
		$res = $this->engine($client, $tracking)->run('push', 0, 50);
		$this->assertSame('', $res['error']);
		$this->assertCount(3, $this->calls);
		$this->assertStringContainsString('search=ids%3A7%2C8%2C9', $this->calls[0]['url']);
		$this->assertSame(array(), DolimauticRules::decodeSegments($tracking->saved[1]['segments_sent'])['added']);
		$this->assertNull($tracking->saved[3]['mautic_id']);
		$this->assertSame(3, $res['bilan']['ignored']);
		$this->assertSame(2, $res['bilan']['seg_removed']);
	}

	/** Feed of "do not contact" events with a date each (UTC, as the client returns them after conversion) */
	private function datedEvents(array $dates): array
	{
		$out = array();
		foreach ($dates as $i => $d) {
			$out[] = array('event' => 'lead.donotcontact', 'timestamp' => $d, 'contactId' => (string) (4 + $i), 'details' => array());
		}
		return $out;
	}

	private function cursorOf(string $name): ?string
	{
		return $GLOBALS['dolimauticTestCursors'][$name] ?? null;
	}

	public function testDncCursorStaysUntilTheLastPageSucceedsThenMovesToTheLatestEvent(): void	// carried from T11: no event lost, dates passed on
	{
		$GLOBALS['dolimauticTestCursors'] = array();
		$GLOBALS['dolimauticTestConf'] = array('DOLIMAUTIC_CURSOR_DNC' => '2026-10-12 08:00:00');
		try {
			$client = $this->client(array(
				array(200, array('total' => 3, 'events' => $this->datedEvents(array('2026-10-12T09:00:00+00:00', '2026-10-12T10:00:00+00:00')))),	// page 1 of 2
				array(200, array('total' => 2, 'contacts' => array())),
				array(200, array('total' => 3, 'events' => $this->datedEvents(array('2026-10-12T11:30:15+02:00')))),	// last page, local offset converted to UTC
				array(200, array('total' => 1, 'contacts' => array())),
			));
			$engine = $this->engine($client, new DolimauticFakeTracking(), new DolimauticFakeContacts());
			$res = $engine->run('dnc', 0, 2);
			$this->assertSame('dnc', $res['step']);
			$this->assertNull($this->cursorOf('DOLIMAUTIC_CURSOR_DNC'), 'not the last page: cursor untouched');
			$res = $engine->run('dnc', 1, 2);
			$this->assertSame('push', $res['step']);
			$this->assertSame('2026-10-12 09:30:15', $this->cursorOf('DOLIMAUTIC_CURSOR_DNC'));
		} finally {
			$GLOBALS['dolimauticTestConf'] = array();
			$GLOBALS['dolimauticTestCursors'] = array();
		}
	}

	public function testDncCursorUnchangedWhenAPageFailsAfterOtherPagesSucceeded(): void
	{
		$GLOBALS['dolimauticTestCursors'] = array();
		$GLOBALS['dolimauticTestConf'] = array('DOLIMAUTIC_CURSOR_DNC' => '2026-10-12 08:00:00');
		try {
			$client = $this->client(array(
				array(200, array('total' => 3, 'events' => $this->datedEvents(array('2026-10-12T09:00:00+00:00', '2026-10-12T10:00:00+00:00')))),
				array(200, array('total' => 2, 'contacts' => array())),
				array(0, ''),	// Mautic down on the last page
			));
			$engine = $this->engine($client, new DolimauticFakeTracking(), new DolimauticFakeContacts());
			$engine->run('dnc', 0, 2);
			$res = $engine->run('dnc', 1, 2);
			$this->assertNotSame('', $res['error']);
			$this->assertTrue($res['done']);
			$this->assertSame(array(), $GLOBALS['dolimauticTestCursors'], 'no cursor written');
			$this->assertSame('2026-10-12 08:00:00', getDolGlobalString('DOLIMAUTIC_CURSOR_DNC'));
		} finally {
			$GLOBALS['dolimauticTestConf'] = array();
			$GLOBALS['dolimauticTestCursors'] = array();
		}
	}

	public function testCreationCursorMovesToTheStartOfTheRunOnlyAfterTheLastPage(): void
	{
		$GLOBALS['dolimauticTestCursors'] = array();
		$GLOBALS['dolimauticTestConf'] = array('DOLIMAUTIC_IMPORT_ENABLED' => 1, 'DOLIMAUTIC_IMPORT_FROM' => '2026-10-12 00:00:00', 'DOLIMAUTIC_CURSOR_CREATED' => '2026-10-12 08:00:00');
		try {
			$tracking = new DolimauticFakeTracking();
			$tracking->tracked = array(4, 5, 6);
			$client = $this->client(array(
				array(200, array('total' => 3, 'contacts' => $this->listed(array(4 => array('a@example.test'), 5 => array('b@example.test'))))),	// page 1 of 2
				array(200, array('total' => 3, 'contacts' => $this->listed(array(6 => array('c@example.test'))))),
			));
			$engine = $this->engine($client, $tracking, new DolimauticFakeContacts(), new DolimauticFakeDb());
			$res = $engine->run('import', 0, 2);
			$this->assertSame('import', $res['step']);
			$this->assertNull($this->cursorOf('DOLIMAUTIC_CURSOR_CREATED'));
			$res = $engine->run('import', 2, 2);
			$this->assertSame('finish', $res['step']);
			$this->assertSame('2026-10-12 09:00:00', $this->cursorOf('DOLIMAUTIC_CURSOR_CREATED'));	// start of the run (the lock's)
		} finally {
			$GLOBALS['dolimauticTestConf'] = array();
			$GLOBALS['dolimauticTestCursors'] = array();
		}
	}

	public function testCreationCursorUnchangedWhenALaterPageFails(): void
	{
		$GLOBALS['dolimauticTestCursors'] = array();
		$GLOBALS['dolimauticTestConf'] = array('DOLIMAUTIC_IMPORT_ENABLED' => 1, 'DOLIMAUTIC_IMPORT_FROM' => '2026-10-12 00:00:00', 'DOLIMAUTIC_CURSOR_CREATED' => '2026-10-12 08:00:00');
		try {
			$tracking = new DolimauticFakeTracking();
			$tracking->tracked = array(4, 5);
			$client = $this->client(array(
				array(200, array('total' => 3, 'contacts' => $this->listed(array(4 => array('a@example.test'), 5 => array('b@example.test'))))),
				array(0, ''),	// Mautic down on the last page
			));
			$engine = $this->engine($client, $tracking, new DolimauticFakeContacts(), new DolimauticFakeDb());
			$engine->run('import', 0, 2);
			$res = $engine->run('import', 2, 2);
			$this->assertNotSame('', $res['error']);
			$this->assertSame(array(), $GLOBALS['dolimauticTestCursors']);
			$this->assertSame('2026-10-12 08:00:00', getDolGlobalString('DOLIMAUTIC_CURSOR_CREATED'));
		} finally {
			$GLOBALS['dolimauticTestConf'] = array();
			$GLOBALS['dolimauticTestCursors'] = array();
		}
	}

	public function testSecondLaunchIsRefusedWhileARunHoldsTheLock(): void	// RF20
	{
		$lock = new DolimauticFakeLock();
		$client = $this->client(array(
			array(200, array('total' => 0, 'lists' => array())),	// testConnection
			array(200, array('total' => 0, 'lists' => array())),	// listSegments
		));
		$first = $this->engine($client, new DolimauticFakeTracking(), null, null, $lock)->run('start', 0, 50);
		$this->assertSame('', $first['error']);
		$this->assertNotSame('', $first['run']);
		$second = $this->engine($client, new DolimauticFakeTracking(), null, null, $lock)->run('start', 0, 50);
		$this->assertTrue($second['done']);
		$this->assertSame('DolimauticAlreadyRunning', $second['error']);
		$this->assertSame('', $second['run']);
	}

	public function testLostLockStopsTheRunWithoutTouchingMautic(): void
	{
		$lock = new DolimauticFakeLock();
		$lock->lost = true;
		$client = $this->client(array());
		$res = $this->engine($client, new DolimauticFakeTracking(), null, null, $lock)->run('push', 0, 50, 'abc');
		$this->assertTrue($res['done']);
		$this->assertSame('DolimauticErrorLockLost', $res['error']);
		$this->assertCount(0, $this->calls);
	}

	public function testMauticDownReleasesTheLockAndReportsTheStop(): void	// RF27
	{
		$lock = new DolimauticFakeLock();
		$client = $this->client(array(array(0, '')));
		$res = $this->engine($client, new DolimauticFakeTracking(), null, null, $lock)->run('start', 0, 50);
		$this->assertTrue($res['done']);
		$this->assertStringStartsWith('DolimauticErrorMauticUnreachable', $res['error']);
		$this->assertNull($lock->holder, 'lock released: the next launch is possible');
	}

	public function testMauticUnreachableIsTranslatedWithoutTechnicalDetailAndTheJournalKeepsTheCause(): void
	{
		$GLOBALS['dolimauticTestLog'] = array();
		$res = $this->engine($this->client(array(array(0, ''))), new DolimauticFakeTracking())->run('start', 0, 50);
		$this->assertSame('DolimauticErrorMauticUnreachable', $res['error']);	// no "%s", no HTTP code, no curl text
		$this->assertStringContainsString('HTTP 0 Connection refused', implode("\n", $GLOBALS['dolimauticTestLog']));
	}

	public function testMauticRefusingTheCredentialsIsToldApart(): void
	{
		$GLOBALS['dolimauticTestLog'] = array();
		$res = $this->engine($this->client(array(array(401, '{}'), array(401, '{}')), array(array(200, array('access_token' => 't1', 'expires_in' => 3600)), array(200, array('access_token' => 't2', 'expires_in' => 3600)))), new DolimauticFakeTracking())->run('start', 0, 50);
		$this->assertSame('DolimauticErrorMauticRefused', $res['error']);
		$this->assertStringNotContainsString("s3cr'é", implode("\n", $GLOBALS['dolimauticTestLog']));
	}

	public function testForgedChunkIsRefusedAndNoCursorMoves(): void	// the server holds the chunk the run may ask for
	{
		$GLOBALS['dolimauticTestCursors'] = array();
		$GLOBALS['dolimauticTestConf'] = array('DOLIMAUTIC_IMPORT_ENABLED' => 1, 'DOLIMAUTIC_IMPORT_FROM' => '2026-10-12 00:00:00');
		try {
			$lock = new DolimauticFakeLock();
			$lock->acquire('r1');
			$client = $this->client(array());
			$engine = $this->engine($client, new DolimauticFakeTracking(), new DolimauticFakeContacts(), new DolimauticFakeDb(), $lock);
			$res = $engine->run('import', 9999, 50, 'r1');	// skips the whole run: would move the creation cursor
			$this->assertTrue($res['done']);
			$this->assertSame('DolimauticErrorSequence', $res['error']);
			$this->assertSame('dnc', $lock->next[0], 'the run itself is left as it was');
			$res = $engine->run('push', 0, 50, 'r1');	// skipping the DNC step
			$this->assertSame('DolimauticErrorSequence', $res['error']);
			$this->assertCount(0, $this->calls);
			$this->assertSame(array(), $GLOBALS['dolimauticTestCursors']);
		} finally {
			$GLOBALS['dolimauticTestConf'] = array();
			$GLOBALS['dolimauticTestCursors'] = array();
		}
	}

	public function testDatabaseErrorWhenRecordingTheStepStopsTheRunAndReleasesTheLock(): void
	{
		$lock = new DolimauticFakeLock();
		$client = $this->client(array(array(200, array('total' => 0, 'lists' => array())), array(200, array('total' => 0, 'lists' => array()))));
		$lock->failTouch = true;
		$res = $this->engine($client, new DolimauticFakeTracking(), null, null, $lock)->run('start', 0, 50);
		$this->assertTrue($res['done']);
		$this->assertSame('DolimauticErrorDatabase', $res['error']);
		$this->assertNull($lock->holder);
	}

	public function testScheduledSyncFailsWithTheMessageWhenMauticIsDown(): void	// RF27: cron history in error
	{
		$engine = $this->engine($this->client(array(array(0, ''))), new DolimauticFakeTracking());
		$this->assertSame(-1, $engine->doScheduledSync());
		$this->assertStringContainsString('DolimauticErrorMauticUnreachable', $engine->error);
		$this->assertStringContainsString('DolimauticErrorMauticUnreachable', $engine->output);
	}

	public function testScheduledSyncRunsEveryStepAndReturnsZeroWithTheReport(): void	// RF18
	{
		$client = $this->client(array(
			array(200, array('total' => 0, 'lists' => array())),	// start: testConnection
			array(200, array('total' => 0, 'lists' => array())),	// start: segments
			array(200, array('total' => 0, 'events' => array())),	// dnc
		));
		$engine = $this->engine($client, new DolimauticFakeTracking());
		$this->assertSame(0, $engine->doScheduledSync());	// push, orphans find nothing, import disabled
		$this->assertSame('', $engine->error);
		$this->assertStringContainsString('DolimauticStatprocessed : 0', $engine->output);
		$this->assertCount(13, explode("\n", $engine->output));
	}

	public function testRealLockAcquireRenewReleaseAndOwnership(): void	// RF20
	{
		$db = new DolimauticFakeConstDb();
		$lock = new DolimauticLock($db);
		$this->assertTrue($lock->acquire('A'));
		$this->assertFalse((new DolimauticLock($db))->acquire('B'), 'held: refused');
		$this->assertSame(array('dnc', 0), $lock->touch('A')['next'], 'a new run expects the DNC step first');
		$state = $lock->touch('A', array('processed' => 50), array('push', 52));
		$this->assertSame(50, $state['stats']['processed']);
		$state = $lock->touch('A', array('processed' => 50));
		$this->assertSame(100, $state['stats']['processed']);
		$this->assertSame(array('push', 52), $state['next'], 'next kept when not given');
		$this->assertNull($lock->touch('B'), 'not the owner');
		$lock->release('B');
		$this->assertNotNull($db->row, 'not the owner: nothing released');
		$lock->release('A');
		$this->assertNull($db->row);
		$this->assertTrue($lock->acquire('C'), 'free again');
	}

	public function testRealLockExpiresAfterThirtyMinutesAndTheOldRunLosesIt(): void
	{
		$db = new DolimauticFakeConstDb();
		$lock = new DolimauticLock($db);
		$db->row = json_encode(array('run' => 'old', 'ts' => time() - 600, 'start' => '2026-10-12 08:00:00', 'stats' => array(), 'next' => array('push', 0)));
		$this->assertFalse($lock->acquire('B'), '10 minutes: still held');
		$db->row = json_encode(array('run' => 'old', 'ts' => time() - DolimauticLock::TTL - 5, 'start' => '2026-10-12 08:00:00', 'stats' => array(), 'next' => array('push', 0)));
		$this->assertTrue($lock->acquire('B'), 'expired: taken');
		$this->assertNull($lock->touch('old'), 'the old run does not get it back');
		$lock->release('old');
		$this->assertNotNull($db->row, 'and does not release the new holder');
		$this->assertSame('B', json_decode($db->row, true)['run']);
	}

	public function testRealLockReportsSqlErrors(): void
	{
		$db = new DolimauticFakeConstDb();
		$lock = new DolimauticLock($db);
		$lock->acquire('A');
		$db->failing = true;
		$this->expectException(DolimauticException::class);
		$lock->touch('A');
	}
	public function testRealLockTellsWhetherARunIsGoing(): void	// the setup page refuses to change the Mautic address during a run
	{
		$db = new DolimauticFakeConstDb();
		$lock = new DolimauticLock($db);
		$this->assertFalse($lock->isHeld());
		$lock->acquire('A');
		$this->assertTrue($lock->isHeld());
		$db->row = json_encode(array('run' => 'old', 'ts' => time() - DolimauticLock::TTL - 5));
		$this->assertFalse($lock->isHeld(), 'expired: no run going');
	}
	public function testIgnoredContactStillHoldingASegmentNoLongerMappedLeavesIt(): void	// ruling 13/10/2026: excluded before the mapping was deleted
	{
		$tracking = new DolimauticFakeTracking();
		$tracking->rows = array($this->row(1, array('categories' => array(), 'mautic_id' => 7, 'link_status' => DolimauticTracking::STATUS_IGNORED,
			'hash' => DolimauticRules::excludedHash(DolimauticRules::REASON_NO_CATEGORY), 'segments_sent' => '{"added":[31],"kept":[]}')));
		$client = $this->client(array(
			array(200, array('total' => 1, 'contacts' => array(7 => array('id' => 7)))),
			array(200, array('success' => 1)),	// removal from 31
		));
		$res = $this->engine($client, $tracking, null, null, null, $this->segments(array(array(3, 30)), array(30)))->run('push', 0, 50);
		$this->assertSame('', $res['error']);
		$this->assertStringEndsWith('/segments/31/contact/7/remove', $this->calls[1]['url']);
		$this->assertSame(array(), DolimauticRules::decodeSegments($tracking->saved[1]['segments_sent'])['added']);
	}

	public function testIgnoredContactWithNothingToLeaveCostsNoCall(): void	// RF9 for excluded contacts
	{
		$tracking = new DolimauticFakeTracking();
		$tracking->rows = array($this->row(1, array('categories' => array(), 'mautic_id' => 7, 'link_status' => DolimauticTracking::STATUS_IGNORED,
			'hash' => DolimauticRules::excludedHash(DolimauticRules::REASON_NO_CATEGORY), 'segments_sent' => '{"added":[],"kept":[]}')));
		$client = $this->client(array());
		$res = $this->engine($client, $tracking)->run('push', 0, 50);
		$this->assertSame('', $res['error']);
		$this->assertCount(0, $this->calls);
	}

	public function testContactDeletedRightAfterItsFirstSendIsNeverCreatedAgainByTheImport(): void	// independent review I1
	{
		$GLOBALS['dolimauticTestCursors'] = array();
		$GLOBALS['dolimauticTestConf'] = array('DOLIMAUTIC_IMPORT_ENABLED' => 1, 'DOLIMAUTIC_IMPORT_FROM' => '2026-10-12 00:00:00', 'DOLIMAUTIC_CURSOR_CREATED' => '2026-10-12 08:00:00');
		try {
			$tracking = new DolimauticFakeTracking();
			$tracking->tracked = array(42);	// sent at pass N, created in Mautic after the creation cursor
			$tracking->orphans = array(array('rowid' => 5, 'mautic_id' => 42, 'segments_sent' => '{"added":[30],"kept":[]}'));	// card deleted before pass N+1
			$contacts = new DolimauticFakeContacts();
			$created = $this->listed(array(42 => array('gone@example.test')));
			$client = $this->client(array(
				array(200, array('total' => 1, 'contacts' => array(42 => array('id' => 42)))),	// orphans: still in Mautic
				array(200, array('success' => 1)),	// leaves segment 30
				array(200, array('total' => 1, 'contacts' => $created)),	// import, pass N+1
				array(200, array('total' => 0, 'lists' => array())),	// (segments of 42, if it were created)
				array(200, array('total' => 1, 'contacts' => $created)),	// import, pass N+2
				array(200, array('total' => 0, 'lists' => array())),
			));
			$engine = function () use ($client, $tracking, $contacts) {	// one engine per step: a fresh lock accepts any chunk
				return $this->engine($client, $tracking, $contacts, new DolimauticFakeDb());
			};
			$res = $engine()->run('orphans', 0, 50);
			$this->assertSame('', $res['error']);
			$this->assertSame('import', $res['step']);
			$this->assertStringEndsWith('/segments/30/contact/42/remove', $this->calls[1]['url']);	// still left the segments of the module
			$this->assertSame(1, $res['bilan']['orphans']);
			$res = $engine()->run('import', 0, 50);
			$this->assertSame('', $res['error']);
			$this->assertSame(array(), $contacts->created, 'the deleted card is not created again from Mautic');
			$this->assertArrayNotHasKey('imported', $res['bilan']);
			$before = count($this->calls);
			$this->assertSame('', $engine()->run('orphans', 0, 50)['error']);
			$this->assertCount($before, $this->calls, 'next pass: the deleted contact is not processed again');
			$this->assertSame(array(5), $tracking->markedDeleted, 'marked once, not processed again');
			$engine()->run('import', 0, 50);
			$this->assertSame(array(), $contacts->created, 'next pass: still not created');
		} finally {
			$GLOBALS['dolimauticTestConf'] = array();
			$GLOBALS['dolimauticTestCursors'] = array();
		}
	}

	public function testOrphanNeverSentIsSimplyForgotten(): void	// no Mautic id: nothing the import could bring back
	{
		$tracking = new DolimauticFakeTracking();
		$tracking->orphans = array(array('rowid' => 6, 'mautic_id' => 0, 'segments_sent' => null));
		$client = $this->client(array());
		$res = $this->engine($client, $tracking)->run('orphans', 0, 50);
		$this->assertSame('', $res['error']);
		$this->assertSame(array(6), $tracking->forgotten);
		$this->assertSame(array(), $tracking->markedDeleted);
		$this->assertCount(0, $this->calls);
	}

	public function testUnreadableMembershipPutsTheContactInErrorWithoutAnySegmentDecision(): void	// independent review M2
	{
		$tracking = new DolimauticFakeTracking();
		$tracking->rows = array($this->row(1), $this->row(2));
		$client = $this->client(array(
			array(201, array('contacts' => array($this->contactFixture(7, 'c1@example.test'), $this->contactFixture(8, 'c2@example.test')), 'statusCodes' => array(200, 201))),	// 7 existed in Mautic
			array(404, array('errors' => array(array('code' => 404, 'message' => 'Item was not found.')))),	// segments of 7: error answer
			array(200, array('success' => 1, 'details' => array(8 => array('success' => true)))),	// join of 8 only
		));
		$res = $this->engine($client, $tracking)->run('push', 0, 50);
		$this->assertSame('', $res['error'], 'the other contacts go on');
		$saved = $tracking->saved[1];
		$this->assertSame(DolimauticTracking::STATUS_ERROR, $saved['status']);
		$this->assertSame(DolimauticSync::ERROR_MEMBERSHIP, $saved['error_msg']);
		$this->assertSame(7, $saved['mautic_id'], 'linked: the next pass edits it by id and reads its segments again');
		$this->assertSame('', $saved['hash']);
		$this->assertSame(array('added' => array(), 'kept' => array()), DolimauticRules::decodeSegments($saved['segments_sent']), 'no membership decided');
		$this->assertCount(3, $this->calls);
		$this->assertSame(array('ids' => array(8)), json_decode($this->calls[2]['body'], true), 'contact 7 never joined on an unread membership');
		$this->assertSame(DolimauticTracking::STATUS_SYNCED, $tracking->saved[2]['status']);
		$this->assertSame(1, $res['bilan']['errors']);
	}

	public function testCreatedListInErrorStopsTheImportAndKeepsTheCursor(): void	// independent review M2
	{
		$GLOBALS['dolimauticTestCursors'] = array();
		$GLOBALS['dolimauticTestConf'] = array('DOLIMAUTIC_IMPORT_ENABLED' => 1, 'DOLIMAUTIC_IMPORT_FROM' => '2026-10-12 00:00:00', 'DOLIMAUTIC_CURSOR_CREATED' => '2026-10-12 08:00:00');
		try {
			$contacts = new DolimauticFakeContacts();
			$client = $this->client(array(array(400, array('errors' => array(array('code' => 400, 'message' => 'where not allowed'))))));
			$res = $this->engine($client, new DolimauticFakeTracking(), $contacts, new DolimauticFakeDb())->run('import', 0, 50);
			$this->assertNotSame('', $res['error']);
			$this->assertTrue($res['done']);
			$this->assertSame(array(), $GLOBALS['dolimauticTestCursors'], 'the creation cursor does not move');
			$this->assertSame(array(), $contacts->created);
		} finally {
			$GLOBALS['dolimauticTestConf'] = array();
			$GLOBALS['dolimauticTestCursors'] = array();
		}
	}
}
