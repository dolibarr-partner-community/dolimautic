<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * Unit tests of MauticClient with a fake transport (no network, no Dolibarr).
 * Fixtures follow the captures of Mautic 7.2.1 (probes P0 to P10).
 */
trait MauticClientTests
{
	/** @var array<int,array{method:string,url:string,body:string,headers:string[]}> */
	private $calls = array();
	/** @var array<int,array{method:string,url:string,body:string,headers:string[]}> */
	private $tokenCalls = array();

	/**
	 * @param array<int,array{0:int,1:mixed}> $responses queued API answers [http code, decoded body]
	 * @param array<int,array{0:int,1:mixed}> $tokens    queued token answers; default: one valid token "tok1"
	 * @param array<string,mixed>|null        $store     token cache shared with the test
	 */
	private function client(array $responses, array $tokens = array(), ?array &$store = null): MauticClient
	{
		$this->calls = array();
		$this->tokenCalls = array();
		$calls = &$this->calls;
		$tokenCalls = &$this->tokenCalls;
		if (!$tokens) {
			$tokens = array(array(200, array('access_token' => 'tok1', 'expires_in' => 3600, 'token_type' => 'bearer')));
		}
		$fake = function (array &$queue, array &$log) {
			return function ($method, $url, $body, $headers) use (&$queue, &$log) {
				$log[] = array('method' => $method, 'url' => $url, 'body' => $body, 'headers' => $headers);
				$r = array_shift($queue);
				return array('code' => $r[0], 'content' => is_string($r[1]) ? $r[1] : json_encode($r[1]), 'error' => $r[0] === 0 ? 'Connection refused' : '');
			};
		};
		$storeFn = function (?array $set = null) use (&$store) {
			if ($set !== null) {
				$store = $set;
			}
			return $store;
		};
		return new MauticClient('https://mautic.example.test/', 'cid', "s3cr'é", false, $fake($responses, $calls), $fake($tokens, $tokenCalls), $storeFn);
	}

	/** Contact as returned by the batch endpoints (capture p3-new-partial, shortened) */
	private function contactFixture(int $id, string $email = 'x@example.test', array $dnc = array()): array
	{
		return array(
			'id' => $id,
			'fields' => array('all' => array('email' => $email, 'firstname' => 'Né', 'lastname' => 'Mautic', 'phone' => '', 'mobile' => '0600')),
			'doNotContact' => $dnc,
		);
	}

	public function testRequestUsesBearerTokenNeverSecret(): void
	{
		$c = $this->client(array(array(200, array('total' => 0, 'lists' => array()))));
		$c->testConnection();
		$this->assertSame('POST', $this->tokenCalls[0]['method']);
		$this->assertSame('https://mautic.example.test/oauth/v2/token', $this->tokenCalls[0]['url']);
		parse_str($this->tokenCalls[0]['body'], $form);
		$this->assertSame(array('grant_type' => 'client_credentials', 'client_id' => 'cid', 'client_secret' => "s3cr'é"), $form);
		$this->assertSame('GET', $this->calls[0]['method']);
		$this->assertSame('https://mautic.example.test/api/segments?limit=1', $this->calls[0]['url']);
		$this->assertContains('Authorization: Bearer tok1', $this->calls[0]['headers']);
		$this->assertStringNotContainsString('s3cr', $this->calls[0]['url'].implode('|', $this->calls[0]['headers']).$this->calls[0]['body']);
	}

	public function testTokenIsCachedUntilExpiry(): void
	{
		$store = null;
		$c = $this->client(array(array(200, array('lists' => array())), array(200, array('lists' => array()))), array(), $store);
		$c->testConnection();
		$c->testConnection();
		$this->assertCount(1, $this->tokenCalls);
		$this->assertSame('tok1', $store['token']);
		$this->assertGreaterThan(time() + 3000, $store['exp']);
	}

	public function testStoredExpiredTokenIsRenewed(): void
	{
		$store = array('token' => 'old', 'exp' => time() + 30);	// less than 60 s left: renewed
		$c = $this->client(array(array(200, array('lists' => array()))), array(), $store);
		$c->testConnection();
		$this->assertCount(1, $this->tokenCalls);
		$this->assertContains('Authorization: Bearer tok1', $this->calls[0]['headers']);
	}

	public function testUnauthorizedRenewsTokenOnce(): void
	{
		$store = array('token' => 'revoked', 'exp' => time() + 3000);
		$c = $this->client(array(array(401, ''), array(200, array('lists' => array()))), array(), $store);
		$c->testConnection();
		$this->assertCount(1, $this->tokenCalls);
		$this->assertContains('Authorization: Bearer revoked', $this->calls[0]['headers']);
		$this->assertContains('Authorization: Bearer tok1', $this->calls[1]['headers']);
	}

	public function testTokenRefusedThrowsWithoutSecret(): void
	{
		// capture p0-bad-secret: HTTP 400 invalid_client
		$c = $this->client(array(), array(array(400, array('error' => 'invalid_client', 'error_description' => "s3cr'é is wrong"))));
		try {
			$c->testConnection();
			$this->fail('no exception when the token is refused');
		} catch (DolimauticTransportException $e) {
			$this->assertStringContainsString('400', $e->getMessage());
			$this->assertStringNotContainsString('s3cr', $e->getMessage());
		}
		$this->assertCount(0, $this->calls);
	}

	public function testFatalCodesThrowWithoutSecret(): void
	{
		foreach (array(0, 401, 403, 302, 500, 503) as $code) {
			$c = $this->client(array(array($code, ''), array($code, '')), array(
				array(200, array('access_token' => 'tok1', 'expires_in' => 3600)),
				array(200, array('access_token' => 'tok2', 'expires_in' => 3600)),
			));	// a 401 renews the token once, then fails
			try {
				$c->testConnection();
				$this->fail('no exception for HTTP '.$code);
			} catch (DolimauticTransportException $e) {
				$this->assertStringContainsString((string) $code, $e->getMessage());
				$this->assertStringNotContainsString('s3cr', $e->getMessage());
			}
			$this->assertCount($code === 401 ? 2 : 1, $this->tokenCalls, 'token requests for HTTP '.$code);	// 401: exactly one renewal, no loop
		}
	}

	public function testCoreRefusalReportedAs400WithErrorStopsTheRun(): void
	{
		// getURLContent() refuses a URL (anti-SSRF, bad scheme): http_code 400 with a curl error message, not a Mautic answer
		$token = function () {
			return array('code' => 200, 'content' => '{"access_token":"tok1","expires_in":3600}', 'error' => '');
		};
		$refusing = function () {
			return array('code' => 400, 'content' => '', 'error' => 'URL not allowed');
		};
		$c = new MauticClient('https://mautic.example.test', 'cid', 'secret', false, $refusing, $token);
		try {
			$c->upsertByEmail(array(array('email' => 'a@example.test')));
			$this->fail('a refusal of the core HTTP layer was read as a Mautic answer');
		} catch (DolimauticTransportException $e) {
			$this->assertStringContainsString('URL not allowed', $e->getMessage());
		}
	}

	public function testTokenFailureKeepsTransportErrorText(): void
	{
		$tokenFail = function () {
			return array('code' => 0, 'content' => '', 'error' => 'Host not resolved');
		};
		$c = new MauticClient('https://mautic.example.test', 'cid', "s3cr'é", false, null, $tokenFail);
		try {
			$c->testConnection();
			$this->fail('no exception');
		} catch (DolimauticTransportException $e) {
			$this->assertStringContainsString('OAuth2 HTTP 0', $e->getMessage());
			$this->assertStringContainsString('Host not resolved', $e->getMessage());
			$this->assertStringNotContainsString('s3cr', $e->getMessage());
		}
	}

	public function testRequestSendsJsonBodyWithUnicode(): void
	{
		$c = $this->client(array(array(201, array('contacts' => array($this->contactFixture(5, 'zoe.obrien+salon@example.test')), 'statusCodes' => array(201)))));
		$c->upsertByEmail(array(array('email' => 'zoe.obrien+salon@example.test', 'lastname' => "O'Brien", 'firstname' => 'Zoé')));
		$this->assertSame('POST', $this->calls[0]['method']);
		$this->assertStringEndsWith('/api/contacts/batch/new', $this->calls[0]['url']);
		$this->assertContains('Content-Type: application/json', $this->calls[0]['headers']);
		$this->assertContains('Authorization: Bearer tok1', $this->calls[0]['headers']);
		$this->assertStringContainsString('Zoé', $this->calls[0]['body']);	// not é
		$sent = json_decode($this->calls[0]['body'], true);
		$this->assertSame("O'Brien", $sent[0]['lastname']);
		$this->assertSame('Zoé', $sent[0]['firstname']);
		$this->assertSame('zoe.obrien+salon@example.test', $sent[0]['email']);
		$this->assertTrue($sent[0]['overwriteWithBlank']);
	}

	public function testUpsertMarksExistedFromStatusCode(): void
	{
		// form: probe p3-new-partial (201 + 400); an existing contact answers 200 (probe P3); contacts and errors indexed by input position
		$c = $this->client(array(array(201, array(
			'contacts' => array(0 => $this->contactFixture(10, 'a@example.test'), 2 => $this->contactFixture(12, 'c@example.test')),
			'statusCodes' => array(0 => 201, 1 => 400, 2 => 200),
			'errors' => array(1 => array('code' => 400, 'message' => 'email: pas-une-adresse is invalid.', 'details' => array('email' => array('pas-une-adresse is invalid.')), 'type' => null)),
		))));
		$res = $c->upsertByEmail(array(array('email' => 'a@example.test'), array('email' => 'bad'), array('email' => 'c@example.test')));
		$this->assertSame(array('ok' => true, 'id' => 10, 'existed' => false, 'missing' => false, 'error' => ''), $res[0]);
		$this->assertFalse($res[1]['ok']);
		$this->assertSame('email: pas-une-adresse is invalid.', $res[1]['error']);
		$this->assertSame(array('ok' => true, 'id' => 12, 'existed' => true, 'missing' => false, 'error' => ''), $res[2]);
	}

	public function testUpsertFailureFirstThenSuccessKeyedByPosition(): void
	{
		// measured on Mautic 7.2.1 (batch/new [invalid, b, c]): contacts is an OBJECT keyed by input position {"1":..,"2":..}, statusCodes [400,201,201], errors {"0":..}
		$c = $this->client(array(array(201, array(
			'contacts' => array('1' => $this->contactFixture(10, 'b@example.test'), '2' => $this->contactFixture(11, 'c@example.test')),
			'statusCodes' => array(400, 201, 201),
			'errors' => array('0' => array('code' => 400, 'message' => 'email: bad-address is invalid.')),
		))));
		$res = $c->upsertByEmail(array(array('email' => 'bad-address'), array('email' => 'b@example.test'), array('email' => 'C@Example.test')));
		$this->assertFalse($res[0]['ok']);
		$this->assertSame(10, $res[1]['id']);
		$this->assertSame(11, $res[2]['id']);
	}

	public function testUpsertNeverAcceptsAnotherPersonsId(): void
	{
		// If Mautic compacted the list (failure first), position 1 would hold c: the id must not be attributed to b
		$c = $this->client(array(array(201, array(
			'contacts' => array($this->contactFixture(11, 'c@example.test')),
			'statusCodes' => array(400, 201, 201),
			'errors' => array('0' => array('code' => 400, 'message' => 'email: bad-address is invalid.')),
		))));
		$res = $c->upsertByEmail(array(array('email' => 'bad-address'), array('email' => 'b@example.test'), array('email' => 'c@example.test')));
		$this->assertFalse($res[1]['ok'], 'b has no returned contact: no id may be given');
		$this->assertSame(0, $res[1]['id']);
		$this->assertTrue($res[2]['ok']);
		$this->assertSame(11, $res[2]['id']);	// found by its email wherever it sits
	}

	public function testEditVerifiesReturnedId(): void
	{
		// measured (batch/edit [missing, valid]): contacts {"1":..}, statusCodes [404,200]
		$c = $this->client(array(array(200, array(
			'contacts' => array('1' => $this->contactFixture(10, 'b@example.test')),
			'statusCodes' => array(404, 200),
			'errors' => array('0' => array('code' => 404, 'message' => 'Item was not found.')),
		))));
		$res = $c->editById(array(array('id' => 99999999, 'firstname' => 'x'), array('id' => 10, 'firstname' => 'y')));
		$this->assertTrue($res[0]['missing']);
		$this->assertTrue($res[1]['ok']);
		$this->assertSame(10, $res[1]['id']);
		// a 200 whose contact has another id is not accepted
		$c = $this->client(array(array(200, array('contacts' => array(0 => $this->contactFixture(77, 'z@example.test')), 'statusCodes' => array(200)))));
		$res = $c->editById(array(array('id' => 10, 'firstname' => 'y')));
		$this->assertFalse($res[0]['ok']);
	}

	public function testEditByIdFlagsMissingContact(): void
	{
		// form: probe p4-edit (statusCodes [200,404], errors keyed by position)
		$c = $this->client(array(array(200, array(
			'contacts' => array($this->contactFixture(7)),
			'statusCodes' => array(200, 404),
			'errors' => array(1 => array('message' => 'Item was not found.', 'code' => 404, 'type' => 'api')),
		))));
		$res = $c->editById(array(array('id' => 7, 'email' => 'x@example.test'), array('id' => 99, 'email' => 'y@example.test')));
		$this->assertSame('PATCH', $this->calls[0]['method']);
		$this->assertStringEndsWith('/api/contacts/batch/edit', $this->calls[0]['url']);
		$this->assertTrue($res[0]['ok']);
		$this->assertTrue($res[0]['existed']);
		$this->assertTrue($res[1]['missing']);
		$this->assertFalse($res[1]['ok']);
		$this->assertSame('Item was not found.', $res[1]['error']);
	}


	public function testListSegmentsPaginates(): void
	{
		// form: probe p2-segments (object keyed by id); first page full (200), second page 1
		$page1 = array();
		for ($i = 1; $i <= 200; $i++) {
			$page1[(string) $i] = array('id' => $i, 'name' => 'seg'.$i);
		}
		$c = $this->client(array(
			array(200, array('total' => 201, 'lists' => $page1)),
			array(200, array('total' => 201, 'lists' => array('201' => array('id' => 201, 'name' => '2026_Inscrits')))),
		));
		$segments = $c->listSegments();
		$this->assertCount(201, $segments);
		$this->assertSame('2026_Inscrits', $segments[201]);
		$this->assertSame('seg1', $segments[1]);
		$this->assertCount(2, $this->calls);
		$this->assertStringContainsString('start=0', $this->calls[0]['url']);
		$this->assertStringContainsString('start=200', $this->calls[1]['url']);
	}

	public function testListSegmentsRefusesAnythingButAListing(): void
	{
		// wrong path (404), login page served with 200, empty body: never an empty list, always an error
		foreach (array(array(404, array('errors' => array(array('code' => 404)))), array(200, '<html>login</html>'), array(200, array('total' => 0))) as $answer) {
			$c = $this->client(array($answer));
			try {
				$c->listSegments();
				$this->fail('listSegments() must throw for '.json_encode($answer));
			} catch (DolimauticTransportException $e) {
				$this->assertStringContainsString('HTTP '.$answer[0], $e->getMessage());
			}
		}
	}

	public function testListSegmentsAcceptsEmptyListing(): void
	{
		$c = $this->client(array(array(200, array('total' => 0, 'lists' => array()))));
		$this->assertSame(array(), $c->listSegments());
	}

	public function testExistingIdsUsesIdsSearch(): void
	{
		// form: probe p8-ids (object keyed by id)
		$c = $this->client(array(array(200, array('total' => '1', 'contacts' => array('4' => $this->contactFixture(4))))));
		$this->assertSame(array(4), $c->existingIds(array(4, 9)));
		$this->assertStringContainsString('search=ids%3A4%2C9', $this->calls[0]['url']);
	}

	public function testContactSegmentIdsReadsKeys(): void
	{
		// form: probe p5-contact-segments
		$c = $this->client(array(array(200, array('total' => 2, 'lists' => array(
			'3' => array('id' => 3, 'name' => '2026_Inscrits', 'manuallyAdded' => true),
			'1' => array('id' => 1, 'name' => '2024_Inscrits', 'manuallyAdded' => false),
		)))));
		$this->assertSame(array(1, 3), $c->contactSegmentIds(4));
		$this->assertStringEndsWith('/api/contacts/4/segments', $this->calls[0]['url']);
	}

	public function testAddContactsToSegmentReadsDetails(): void
	{
		// form: probe p5-add
		$c = $this->client(array(array(200, array('success' => 1, 'details' => array('4' => array('success' => true), '9' => array('success' => false))))));
		$this->assertSame(array(4 => true, 9 => false), $c->addContactsToSegment(3, array(4, 9)));
		$this->assertStringEndsWith('/api/segments/3/contacts/add', $this->calls[0]['url']);
		$this->assertSame(array('ids' => array(4, 9)), json_decode($this->calls[0]['body'], true));
	}

	public function testRemoveFromSegment(): void
	{
		// form: probe p5-remove
		$c = $this->client(array(array(200, array('success' => 1)), array(200, array('success' => 0))));
		$this->assertTrue($c->removeFromSegment(3, 4));
		$this->assertStringEndsWith('/api/segments/3/contact/4/remove', $this->calls[0]['url']);
		$this->assertFalse($c->removeFromSegment(3, 5));
	}

	public function testHasAndAddDoNotContact(): void
	{
		// form: probe p6-contact-after-manual (doNotContact in contact.doNotContact[])
		$c = $this->client(array(
			array(200, array('contact' => array('id' => 4, 'doNotContact' => array(array('id' => 1, 'reason' => 1, 'comments' => 'sonde', 'channel' => 'email', 'channelId' => null))))),
			array(200, array('contact' => array('id' => 5, 'doNotContact' => array()))),
			array(200, array('contact' => array('id' => 5))),
		));
		$this->assertTrue($c->hasDoNotContact(4));
		$this->assertFalse($c->hasDoNotContact(5));
		$this->assertTrue($c->addDoNotContact(5, 'Dolibarr: no email'));
		$this->assertSame('POST', $this->calls[2]['method']);
		$this->assertStringEndsWith('/api/contacts/5/dnc/email/add', $this->calls[2]['url']);
		$this->assertSame(array('reason' => 3, 'comments' => 'Dolibarr: no email'), json_decode($this->calls[2]['body'], true));
	}

	public function testDoNotContactEventsKeepsReasonAndContact(): void
	{
		// form: probe p6-activity (contactId is a string, date in `timestamp`, reason is a text label)
		$c = $this->client(array(array(200, array('total' => 2, 'page' => 1, 'limit' => 50, 'events' => array(
			array('event' => 'lead.donotcontact', 'eventLabel' => 'Email', 'timestamp' => '2026-10-12T20:20:07+00:00', 'contactId' => '4', 'details' => array('dnc' => array('id' => '1', 'channel' => 'email', 'date_added' => '2026-10-12T20:20:07+00:00', 'reason' => 'Contact unsubscribed from this channel.', 'comments' => 'sonde'))),
			array('event' => 'lead.donotcontact', 'eventLabel' => 'Email', 'timestamp' => '2026-10-12T20:20:08+00:00', 'contactId' => '5', 'details' => array('dnc' => array('id' => '2', 'channel' => 'email', 'date_added' => '2026-10-12T20:20:08+00:00', 'reason' => 'Communication bounced for this channel.', 'comments' => 'sonde'))),
		)))));
		$res = $c->doNotContactEvents('2026-10-12 07:00:00', 1, 50);
		$this->assertSame(array('contact_id' => 4, 'date' => '2026-10-12 20:20:07'), $res['events'][0]);
		$this->assertArrayNotHasKey('reason', $res['events'][1]);	// the label depends on the Mautic locale: the integer reason comes from contactsByIds()
		$this->assertSame(5, $res['events'][1]['contact_id']);
		$this->assertFalse($res['more']);
		$url = urldecode($this->calls[0]['url']);
		$this->assertStringContainsString('filters[includeEvents][0]=lead.donotcontact', $url);
		$this->assertStringContainsString('filters[dateFrom]=2026-10-12 07:00:00', $url);
		$this->assertStringContainsString('page=1', $url);
	}

	public function testDoNotContactEventDateIsConvertedToUtcFromItsOffset(): void
	{
		// measured on Mautic 7.2.1 set to Europe/Paris: filters (dateFrom, date_added) are read in UTC, activity timestamps come back
		// in the Mautic time zone with their offset ("2026-10-12T23:35:16+02:00" for an event at 21:35:16 UTC)
		$c = $this->client(array(array(200, array('total' => 2, 'events' => array(
			array('event' => 'lead.donotcontact', 'timestamp' => '2026-10-12T23:35:16+02:00', 'contactId' => '4'),
			array('event' => 'lead.donotcontact', 'timestamp' => '2026-01-01T00:30:00-05:00', 'contactId' => '5'),
		)))));
		$res = $c->doNotContactEvents('2026-10-12 00:00:00', 1, 50);
		$this->assertSame('2026-10-12 21:35:16', $res['events'][0]['date']);
		$this->assertSame('2026-01-01 05:30:00', $res['events'][1]['date']);
		$this->assertSame('', MauticClient::toUtc('not a date'));
		$this->assertSame('2026-10-12 21:35:16', MauticClient::toUtc('2026-10-12 21:35:16+00:00'));
	}

	public function testDoNotContactEventsMoreWhenTotalExceedsPage(): void
	{
		// form: probe p6-activity-client-query (page=1&limit=1, total 2)
		$c = $this->client(array(array(200, array('total' => 2, 'page' => 1, 'limit' => 1, 'events' => array(
			array('event' => 'lead.donotcontact', 'timestamp' => '2026-10-12T20:20:07+00:00', 'contactId' => '4', 'details' => array('dnc' => array('reason' => 'Contact unsubscribed from this channel.'))),
		)))));
		$res = $c->doNotContactEvents('2026-10-12 07:00:00', 1, 1);
		$this->assertTrue($res['more']);
		$this->assertCount(1, $res['events']);
	}

	public function testContactsCreatedSinceNormalizesEmail(): void
	{
		// form: probe p7-created (total as a string, object keyed by id, fields.all, doNotContact list)
		$c = $this->client(array(array(200, array('total' => '1', 'contacts' => array('30' => array(
			'id' => 30, 'fields' => array('all' => array('email' => ' New@Example.test', 'firstname' => 'Né', 'lastname' => 'Mautic', 'phone' => '', 'mobile' => '0600')),
			'doNotContact' => array(array('channel' => 'email', 'reason' => 1)),
		))))));
		$res = $c->contactsCreatedSince('2026-10-12 00:00:00', 0, 50);
		$this->assertSame(array('id' => 30, 'email' => 'new@example.test', 'firstname' => 'Né', 'lastname' => 'Mautic', 'phone' => '', 'mobile' => '0600', 'dnc' => true), $res['contacts'][0]);
		$this->assertFalse($res['more']);
		$this->assertStringContainsString('where[0][col]=date_added', urldecode($this->calls[0]['url']));
		$this->assertStringContainsString('where[0][val]=2026-10-12 00:00:00', urldecode($this->calls[0]['url']));
	}


	public function testContactsByIdsReturnsIntegerDncReasonOfEmailChannel(): void
	{
		// form: probe p6-contact-after-manual / p7-created: doNotContact[] = {id, reason (int), comments, channel}
		$c = $this->client(array(array(200, array('total' => '3', 'contacts' => array(
			'2' => $this->contactFixture(2, 'A@Example.test '),
			'4' => $this->contactFixture(4, 'u@example.test', array(array('id' => 1, 'reason' => 1, 'comments' => 'sonde', 'channel' => 'email', 'channelId' => null))),
			'5' => $this->contactFixture(5, 'b@example.test', array(array('id' => 3, 'reason' => 3, 'channel' => 'sms'), array('id' => 2, 'reason' => 2, 'channel' => 'email'))),
		)))));
		$res = $c->contactsByIds(array(2, 4, 5));
		$this->assertSame(array('email' => 'a@example.test', 'dnc_reason' => 0), $res[2]);
		$this->assertSame(array('email' => 'u@example.test', 'dnc_reason' => 1), $res[4]);
		$this->assertSame(2, $res[5]['dnc_reason']);
	}

	public function testOwnTransportFailsCleanlyWithoutFatalOnPhp82(): void
	{
		// Module-owned cURL call: runs on PHP 8.2 (no PHP >= 8.3 constant) and reports an unreachable host as code 0
		if (!function_exists('dol_syslog')) {
			function dol_syslog($message, $level = 0)
			{
				return;
			}
		}
		$c = new MauticClient('http://127.0.0.1:1', 'cid', 'secret', true);
		$res = $c->ownTransport('GET', 'http://127.0.0.1:1/', '', array());
		$this->assertSame(0, $res['code']);
		$this->assertNotSame('', $res['error']);
		$refused = (new MauticClient('http://127.0.0.1:1', 'cid', 'secret', false))->ownTransport('GET', 'http://127.0.0.1:1/', '', array());
		$this->assertSame(0, $refused['code']);
		$this->assertSame('URL refused', $refused['error']);	// http refused outside the bench
	}

	public function testNormalizeBaseUrl(): void
	{
		$this->assertSame('https://m.example.test', MauticClient::normalizeBaseUrl(' https://m.example.test/api/ '));
		$this->assertSame('https://m.example.test/sub', MauticClient::normalizeBaseUrl('https://m.example.test/sub/'));
		$this->assertSame('', MauticClient::normalizeBaseUrl('  '));
	}
	public function testRemovalFromAMissingSegmentOrContactLeavesNoMembership(): void	// measured 13/10/2026: 404 "Item was not found."
	{
		$c = $this->client(array(array(404, array('errors' => array(array('code' => 404, 'message' => 'Item was not found.'))))));
		$this->assertTrue($c->removeFromSegment(999, 4));
	}

	public function testFailureKindsAreToldApartForTheScreen(): void	// the screen shows a translated cause, the journal the technical one
	{
		$kinds = array();
		foreach (array(
			array(array(), array(array(400, array('error' => 'invalid_client')))),	// token refused
			array(array(array(0, '')), array()),	// unreachable
			array(array(array(401, '{}'), array(401, '{}')), array(array(200, array('access_token' => 't1', 'expires_in' => 3600)), array(200, array('access_token' => 't2', 'expires_in' => 3600)))),
			array(array(array(404, '{}')), array()),	// wrong address: answers, but not as Mautic
		) as $case) {
			try {
				$this->client($case[0], $case[1])->testConnection();
				$kinds[] = 'none';
			} catch (DolimauticTransportException $e) {
				$kinds[] = $e->getCode();
			}
		}
		$this->assertSame(array(DolimauticTransportException::REFUSED, DolimauticTransportException::UNREACHABLE, DolimauticTransportException::REFUSED, DolimauticTransportException::ANSWER), $kinds);
	}

	public function testAddressRefusedByTheModuleIsToldApart(): void	// http without the bench switch: refused before any network call
	{
		$c = new MauticClient('http://mautic.example.test', 'cid', 'secret');
		try {
			$c->testConnection();
			$this->fail('an http address was accepted');
		} catch (DolimauticTransportException $e) {
			$this->assertSame(DolimauticTransportException::ADDRESS, $e->getCode());
		}
	}

	public function testBatchFailuresAreModuleCodesUnlessMauticGaveItsText(): void	// translated in the control list; Mautic's own text kept as given
	{
		$c = $this->client(array(array(201, array(
			'contacts' => array(),
			'statusCodes' => array(0 => 201, 1 => 500, 2 => 400),
			'errors' => array(2 => array('code' => 400, 'message' => 'email: bad is invalid.')),
		))));
		$res = $c->upsertByEmail(array(array('email' => 'a@example.test'), array('email' => 'b@example.test'), array('email' => 'bad')));
		$this->assertSame('MauticNoContact', $res[0]['error']);
		$this->assertSame('MauticHttp', $res[1]['error']);
		$this->assertSame('email: bad is invalid.', $res[2]['error']);
	}

	public function testConfiguredOnlyWithAddressIdAndSecret(): void
	{
		$this->assertTrue((new MauticClient('https://m.example.test', 'cid', 'sec'))->isConfigured());
		$this->assertFalse((new MauticClient('', 'cid', 'sec'))->isConfigured());
		$this->assertFalse((new MauticClient('https://m.example.test', '', 'sec'))->isConfigured());
		$this->assertFalse((new MauticClient('https://m.example.test', 'cid', ''))->isConfigured());
	}

	public function testConnectionTestFailureCarriesTheHttpCodeOfARealAnswer(): void	// independent review B1: the code is shown on the setup screen
	{
		$cases = array(
			'secret refused' => array(array(), array(array(401, array('error' => 'invalid_client'))), 401, 'DolimauticErrorMauticRefusedCode'),
			'bad request' => array(array(), array(array(400, array('error' => 'invalid_client'))), 400, 'DolimauticErrorMauticRefusedCode'),
			'unreachable' => array(array(array(0, '')), array(), 0, 'DolimauticErrorMauticUnreachable'),
			'server error' => array(array(array(503, '')), array(), 503, 'DolimauticErrorMauticUnreachableCode'),
			'not the API' => array(array(array(404, '{}')), array(), 404, 'DolimauticErrorMauticAnswerCode'),
		);
		foreach ($cases as $name => $case) {
			try {
				$this->client($case[0], $case[1])->testConnection();
				$this->fail('no exception: '.$name);
			} catch (DolimauticTransportException $e) {
				$this->assertSame($case[2], $e->httpCode(), $name);
				$this->assertSame($case[3], $e->langKeyWithCode(), $name);
			}
		}
	}

	public function testCoreRefusalHasNoHttpCode(): void	// a 400 with a curl error is the core refusing the URL, not an answer of Mautic
	{
		$token = function () {
			return array('code' => 200, 'content' => '{"access_token":"tok1","expires_in":3600}', 'error' => '');
		};
		$refusing = function () {
			return array('code' => 400, 'content' => '', 'error' => 'URL not allowed');
		};
		try {
			(new MauticClient('https://mautic.example.test', 'cid', 'secret', false, $refusing, $token))->testConnection();
			$this->fail('no exception');
		} catch (DolimauticTransportException $e) {
			$this->assertSame(0, $e->httpCode());
			$this->assertSame('DolimauticErrorMauticUnreachable', $e->langKeyWithCode());
		}
	}

	public function testTokenCallUsesTheOutgoingProxyOfDolibarr(): void	// independent review I2: same constants as getURLContent()
	{
		$GLOBALS['dolimauticTestConf'] = array();
		try {
			$this->assertSame(array(), MauticClient::proxyOptions(), 'no proxy declared');
			$GLOBALS['dolimauticTestConf'] = array('MAIN_PROXY_USE' => '1', 'MAIN_PROXY_HOST' => 'proxy.example.test', 'MAIN_PROXY_PORT' => '3128');
			$this->assertSame(array(CURLOPT_PROXY => 'proxy.example.test:3128'), MauticClient::proxyOptions());
			$GLOBALS['dolimauticTestConf'] += array('MAIN_PROXY_USER' => 'pxuser', 'MAIN_PROXY_PASS' => 'pxpass');
			$this->assertSame(array(CURLOPT_PROXY => 'proxy.example.test:3128', CURLOPT_PROXYUSERPWD => 'pxuser:pxpass'), MauticClient::proxyOptions());
			$GLOBALS['dolimauticTestConf']['MAIN_PROXY_USE'] = '0';
			$this->assertSame(array(), MauticClient::proxyOptions(), 'declared but not in use');
		} finally {
			$GLOBALS['dolimauticTestConf'] = array();
		}
	}

	public function testTokenCallThroughAnUnreachableProxyFailsAndLogsNoProxyCredentials(): void	// I2: the proxy is really used
	{
		$GLOBALS['dolimauticTestConf'] = array('MAIN_PROXY_USE' => '1', 'MAIN_PROXY_HOST' => '127.0.0.1', 'MAIN_PROXY_PORT' => '1', 'MAIN_PROXY_USER' => 'pxuser', 'MAIN_PROXY_PASS' => 'pxpass');
		$GLOBALS['dolimauticTestLog'] = array();
		try {
			$res = (new MauticClient('http://127.0.0.1:9', 'cid', 'secret', true))->ownTransport('POST', 'http://127.0.0.1:9/oauth/v2/token', 'a=b', array());
			$this->assertSame(0, $res['code']);
			$this->assertMatchesRegularExpression('/proxy|127\.0\.0\.1(:| port )1\b/i', $res['error'], 'the call went to the proxy, not to the target');
			$log = implode("\n", $GLOBALS['dolimauticTestLog']);
			$this->assertStringContainsString('via proxy', $log);
			$this->assertStringNotContainsString('pxuser', $log);
			$this->assertStringNotContainsString('pxpass', $log);
		} finally {
			$GLOBALS['dolimauticTestConf'] = array();
		}
	}

	public function testErrorAnswersAreNeverReadAsEmptyLists(): void	// independent review M2
	{
		foreach (array(400, 404, 422) as $code) {
			try {
				$this->client(array(array($code, array('errors' => array(array('code' => $code, 'message' => 'x'))))))->contactsCreatedSince('2026-10-12 00:00:00', 0, 50);
				$this->fail('created contacts: HTTP '.$code.' read as an empty list');
			} catch (DolimauticTransportException $e) {
				$this->assertSame(DolimauticTransportException::ANSWER, $e->getCode());
			}
			try {
				$this->client(array(array($code, array('errors' => array(array('code' => $code, 'message' => 'x'))))))->contactSegmentIds(4);
				$this->fail('segments of a contact: HTTP '.$code.' read as no membership');
			} catch (DolimauticTransportException $e) {
				$this->assertSame(DolimauticTransportException::ANSWER, $e->getCode());
			}
		}
	}
}
