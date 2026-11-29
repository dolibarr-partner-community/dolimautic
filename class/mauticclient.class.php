<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    dolimautic/class/mauticclient.class.php
 * \ingroup dolimautic
 * \brief   The only component that talks to Mautic (REST API v1, OAuth2 client_credentials)
 */

require_once __DIR__.'/dolimauticrules.class.php';

/**
 * Mautic unreachable, credentials refused, redirection or server error: the run must stop (RF27).
 * The message is technical (journal only); the code tells the kind of failure, translated on screen.
 */
class DolimauticTransportException extends Exception
{
	/** No answer: network, DNS, timeout, server error, redirection */
	const UNREACHABLE = 1;
	/** Mautic refused the credentials (token request refused, 401, 403) */
	const REFUSED = 2;
	/** Address refused by the module before any call (scheme, private or reserved address) */
	const ADDRESS = 3;
	/** An answer that is not the one of the Mautic API (wrong address or path) */
	const ANSWER = 4;

	/** @var int HTTP code of the answer of Mautic, 0 when there was none (network error, address refused before any call) */
	private $httpCode = 0;

	/**
	 * @param string $message  Technical message (journal only)
	 * @param int    $kind     One of the constants above
	 * @param int    $httpCode HTTP code answered by Mautic, 0 when it did not answer
	 */
	public function __construct(string $message, int $kind, int $httpCode = 0)
	{
		parent::__construct($message, $kind);
		$this->httpCode = $httpCode;
	}

	/**
	 * @return int HTTP code answered by Mautic, 0 when it did not answer
	 */
	public function httpCode(): int
	{
		return $this->httpCode;
	}

	/**
	 * @return string Translation key of the cause shown to the user (the technical message goes to the journal only)
	 */
	public function langKey(): string
	{
		$keys = array(self::REFUSED => 'DolimauticErrorMauticRefused', self::ADDRESS => 'DolimauticErrorAddressRefused', self::ANSWER => 'DolimauticErrorMauticAnswer');
		return $keys[$this->getCode()] ?? 'DolimauticErrorMauticUnreachable';
	}

	/**
	 * Key of the cause with the HTTP code (connection test of the setup page): "<key>Code" takes the code as %s; no code, no "Code" variant
	 *
	 * @return string Translation key
	 */
	public function langKeyWithCode(): string
	{
		return $this->httpCode > 0 && $this->getCode() !== self::ADDRESS ? $this->langKey().'Code' : $this->langKey();
	}
}

/**
 * Client of the Mautic REST API v1, OAuth2 client_credentials (decision D1)
 */
class MauticClient
{
	/** Token renewed when less than this many seconds are left */
	const TOKEN_MARGIN = 60;

	/** @var string */
	private $baseUrl;
	/** @var string */
	private $clientId;
	/** @var string */
	private $clientSecret;
	/** @var bool */
	private $allowLocal;
	/** @var callable */
	private $transport;
	/** @var callable */
	private $tokenTransport;
	/** @var callable|null */
	private $tokenStore;
	/** @var array{token:string,exp:int}|null In-memory copy of the token */
	private $token = null;

	/**
	 * @param string        $baseUrl        Mautic address, without /api
	 * @param string        $clientId       OAuth2 client id (public key)
	 * @param string        $clientSecret   OAuth2 client secret
	 * @param bool          $allowLocal     true on the bench only (decision D2): http and private addresses allowed
	 * @param callable|null $transport      API calls; null = Dolibarr core call (getURLContent)
	 * @param callable|null $tokenTransport token request; null = module-owned cURL call that logs nothing sensitive
	 * @param callable|null $tokenStore     function(?array $set): ?array — persistent token cache; null = memory only
	 */
	public function __construct(string $baseUrl, string $clientId, string $clientSecret, bool $allowLocal = false, ?callable $transport = null, ?callable $tokenTransport = null, ?callable $tokenStore = null)
	{
		$this->baseUrl = self::normalizeBaseUrl($baseUrl);
		$this->clientId = $clientId;
		$this->clientSecret = $clientSecret;
		$this->allowLocal = $allowLocal;
		$this->transport = $transport ?? array($this, 'coreTransport');
		$this->tokenTransport = $tokenTransport ?? array($this, 'ownTransport');
		$this->tokenStore = $tokenStore;
	}

	/**
	 * @return bool true when the address, the client id and the secret are all set
	 */
	public function isConfigured(): bool
	{
		return $this->baseUrl !== '' && $this->clientId !== '' && $this->clientSecret !== '';
	}

	/**
	 * Mautic address as stored and used: trimmed, without a trailing /api and without a trailing slash (single place, R9)
	 *
	 * @param string $url Address typed by the administrator
	 * @return string
	 */
	public static function normalizeBaseUrl(string $url): string
	{
		return rtrim(preg_replace('#/api/?$#', '', trim($url)), '/');
	}

	/**
	 * Client built from the module settings of the current company, token cached in DOLIMAUTIC_TOKEN_KEY (suffix _KEY: encrypted)
	 *
	 * @return MauticClient
	 */
	public static function fromConf(): MauticClient
	{
		global $db, $conf;
		$store = function (?array $set = null) use ($db, $conf) {
			if ($set !== null) {
				require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
				dolibarr_set_const($db, 'DOLIMAUTIC_TOKEN_KEY', (string) json_encode($set), 'chaine', 0, '', $conf->entity);
				return $set;
			}
			$v = json_decode(getDolGlobalString('DOLIMAUTIC_TOKEN_KEY'), true);
			return is_array($v) ? $v : null;
		};
		return new self(
			getDolGlobalString('DOLIMAUTIC_URL'),
			getDolGlobalString('DOLIMAUTIC_CLIENT_ID'),
			getDolGlobalString('DOLIMAUTIC_CLIENT_SECRET'),	// suffix _SECRET: encrypted by dolibarr_set_const(), decrypted when $conf is loaded
			getDolGlobalInt('DOLIMAUTIC_ALLOW_LOCAL_URL') === 1,
			null,
			null,
			$store
		);
	}

	/**
	 * API calls through the Dolibarr core (anti-SSRF, proxy, timeouts). The core logs the body and the headers, Bearer token included (D1: accepted, it expires).
	 *
	 * @param string   $method  GET, POST, PATCH or DELETE
	 * @param string   $url     Full URL
	 * @param string   $body    JSON body or ''
	 * @param string[] $headers Headers
	 * @return array{code:int,content:string,error:string}
	 */
	public function coreTransport(string $method, string $url, string $body, array $headers): array
	{
		require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';
		$map = array('GET' => 'GET', 'POST' => 'POSTALREADYFORMATED', 'PATCH' => 'PATCHALREADYFORMATED', 'DELETE' => 'DELETE');
		$schemes = $this->allowLocal ? array('http', 'https') : array('https');
		$res = getURLContent($url, $map[$method], $body, 0, $headers, $schemes, $this->allowLocal ? 2 : 0);
		return array('code' => (int) ($res['http_code'] ?? 0), 'content' => (string) ($res['content'] ?? ''), 'error' => (string) ($res['curl_error_msg'] ?? ''));
	}

	/**
	 * Module-owned minimal cURL call (documented derogation to dolibarr:security, D1): used for the token request only, which carries
	 * the client secret. Same protections as the core — scheme whitelist, no redirect, resolved IP checked with the core isIPAllowed()
	 * and pinned — but logs only the method, the host and the HTTP code: never the body, never a header.
	 *
	 * @param string   $method  GET, POST, PATCH or DELETE
	 * @param string   $url     Full URL
	 * @param string   $body    Body or ''
	 * @param string[] $headers Headers
	 * @return array{code:int,content:string,error:string}
	 */
	public function ownTransport(string $method, string $url, string $body, array $headers): array
	{
		$scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
		$host = (string) parse_url($url, PHP_URL_HOST);
		$port = (int) (parse_url($url, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80));
		if ($host === '' || !in_array($scheme, $this->allowLocal ? array('http', 'https') : array('https'), true)) {
			return array('code' => 0, 'content' => '', 'error' => 'URL refused', 'refused' => true);
		}
		$ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
		if (!filter_var($ip, FILTER_VALIDATE_IP)) {
			return array('code' => 0, 'content' => '', 'error' => 'Host not resolved');
		}
		if (!$this->allowLocal) {
			require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';
			if (isIPAllowed($ip, 0) !== '') {
				return array('code' => 0, 'content' => '', 'error' => 'Address refused (private or reserved)', 'refused' => true);
			}
		}
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROTOCOLS => $this->allowLocal ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,	// same constant as the core: PHP 8.2 compatible
			CURLOPT_RESOLVE => array($host.':'.$port.':'.$ip),	// the IP checked above is the one used
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 30,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_HTTPHEADER => $headers,
		));
		$proxy = self::proxyOptions();
		if ($proxy) {
			curl_setopt_array($ch, $proxy);
		}
		if ($body !== '') {
			curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		}
		$content = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$error = curl_errno($ch) ? curl_error($ch) : '';
		dol_syslog('dolimautic: own call '.$method.' '.$host.($proxy ? ' via proxy' : '').' HTTP '.$code, LOG_DEBUG);	// RF31: no body, no header, no proxy address or credentials
		return array('code' => $code, 'content' => is_string($content) ? $content : '', 'error' => $error);
	}

	/**
	 * Outgoing proxy declared in Dolibarr (Setup > Other > proxy), applied as getURLContent() does: MAIN_PROXY_USE, MAIN_PROXY_HOST,
	 * MAIN_PROXY_PORT, and MAIN_PROXY_USER / MAIN_PROXY_PASS when a user is set
	 *
	 * @return array<int,string> cURL options, empty when no proxy is in use
	 */
	public static function proxyOptions(): array
	{
		if (!getDolGlobalString('MAIN_PROXY_USE')) {
			return array();
		}
		$options = array(CURLOPT_PROXY => getDolGlobalString('MAIN_PROXY_HOST').':'.getDolGlobalString('MAIN_PROXY_PORT'));
		if (getDolGlobalString('MAIN_PROXY_USER')) {
			$options[CURLOPT_PROXYUSERPWD] = getDolGlobalString('MAIN_PROXY_USER').':'.getDolGlobalString('MAIN_PROXY_PASS');
		}
		return $options;
	}

	/**
	 * @param bool $renew true to ignore the cached token
	 * @return string Authorization header
	 * @throws DolimauticTransportException
	 */
	private function authorization(bool $renew = false): string
	{
		if (!$renew && $this->token === null && $this->tokenStore !== null) {
			$this->token = call_user_func($this->tokenStore, null);
		}
		if ($renew || empty($this->token['token']) || (int) ($this->token['exp'] ?? 0) < time() + self::TOKEN_MARGIN) {
			$body = http_build_query(array('grant_type' => 'client_credentials', 'client_id' => $this->clientId, 'client_secret' => $this->clientSecret));
			$res = call_user_func($this->tokenTransport, 'POST', $this->baseUrl.'/oauth/v2/token', $body,
				array('Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'));
			$data = json_decode((string) $res['content'], true);
			if ((int) $res['code'] !== 200 || empty($data['access_token'])) {
				$kind = !empty($res['refused']) ? DolimauticTransportException::ADDRESS : ((int) $res['code'] === 0 ? DolimauticTransportException::UNREACHABLE : DolimauticTransportException::REFUSED);
				throw new DolimauticTransportException('OAuth2 HTTP '.((int) $res['code']).($res['error'] !== '' ? ' '.$res['error'] : ''), $kind,
					$kind === DolimauticTransportException::ADDRESS ? 0 : (int) $res['code']);	// never the answer: it may echo the secret
			}
			$this->token = array('token' => (string) $data['access_token'], 'exp' => time() + (int) ($data['expires_in'] ?? 3600));
			if ($this->tokenStore !== null) {
				call_user_func($this->tokenStore, $this->token);
			}
		}
		return 'Authorization: Bearer '.$this->token['token'];
	}

	/**
	 * Call the API (a 401 renews the token once)
	 *
	 * @param string            $method GET, POST, PATCH or DELETE
	 * @param string            $path   Path after /api/
	 * @param array<string,mixed> $query Query string parameters
	 * @param array<mixed>|null $body   JSON body
	 * @return array{code:int,data:array<mixed>}
	 * @throws DolimauticTransportException
	 */
	public function request(string $method, string $path, array $query = array(), ?array $body = null): array
	{
		$url = $this->baseUrl.'/api/'.ltrim($path, '/').($query ? '?'.http_build_query($query) : '');
		$payload = $body !== null ? (string) json_encode($body, JSON_UNESCAPED_UNICODE) : '';
		$renew = false;
		for ($attempt = 0; $attempt < 2; $attempt++) {
			$headers = array($this->authorization($renew), 'Accept: application/json');
			if ($body !== null) {
				$headers[] = 'Content-Type: application/json';
			}
			$res = call_user_func($this->transport, $method, $url, $payload, $headers);
			$code = (int) $res['code'];
			if ($code !== 401) {
				break;
			}
			$renew = true;	// token revoked or expired early: one new token, one retry
		}
		if ($code === 0 || ($code === 400 && $res['error'] !== '') || $code === 401 || $code === 403 || ($code >= 300 && $code < 400) || $code >= 500) {
			throw new DolimauticTransportException('HTTP '.$code.($res['error'] !== '' ? ' '.$res['error'] : ''),
				($code === 401 || $code === 403) ? DolimauticTransportException::REFUSED : DolimauticTransportException::UNREACHABLE,
				$res['error'] === '' ? $code : 0);	// a 400 with an error message is the core refusing the URL, not an answer of Mautic
		}
		$data = json_decode((string) $res['content'], true);
		return array('code' => $code, 'data' => is_array($data) ? $data : array());
	}

	/**
	 * @return void
	 * @throws DolimauticTransportException
	 */
	public function testConnection(): void
	{
		$res = $this->request('GET', 'segments', array('limit' => 1));
		if ($res['code'] !== 200) {
			throw new DolimauticTransportException('HTTP '.$res['code'], DolimauticTransportException::ANSWER, $res['code']);
		}
	}

	/**
	 * Answer of a read whose emptiness would be taken for a fact (no new contact, no membership): anything but a 200 stops here
	 *
	 * @param array{code:int,data:array<mixed>} $res  Answer of request()
	 * @param string                            $what What was read (journal only)
	 * @return array{code:int,data:array<mixed>}
	 * @throws DolimauticTransportException
	 */
	private static function expectOk(array $res, string $what): array
	{
		if ($res['code'] !== 200) {
			throw new DolimauticTransportException('HTTP '.$res['code'].' on '.$what, DolimauticTransportException::ANSWER, $res['code']);
		}
		return $res;
	}

	/**
	 * @return array<int,string> segment id => name
	 * @throws DolimauticTransportException when the answer is not a 200 with a "lists" key
	 */
	public function listSegments(): array
	{
		$segments = array();
		$start = 0;
		do {
			$res = $this->request('GET', 'segments', array('start' => $start, 'limit' => 200, 'orderBy' => 'id', 'orderByDir' => 'asc'));
			if ($res['code'] !== 200 || !isset($res['data']['lists'])) {
				// wrong path, login page, empty answer: never an empty listing (it would flag every mapping missing)
				throw new DolimauticTransportException('HTTP '.$res['code'].' unexpected answer', DolimauticTransportException::ANSWER, $res['code']);
			}
			$lists = (array) $res['data']['lists'];
			foreach ($lists as $l) {
				$segments[(int) $l['id']] = (string) $l['name'];
			}
			$start += 200;
		} while (count($lists) === 200);
		return $segments;
	}

	/**
	 * Create or attach by email (RF12): Mautic merges on its unique identifier, the email
	 *
	 * @param array<int,array<string,string>> $items Mautic fields, email included
	 * @return array<int,array{ok:bool,id:int,existed:bool,missing:bool,error:string}>
	 */
	public function upsertByEmail(array $items): array
	{
		$body = array();
		foreach (array_values($items) as $item) {
			$body[] = $item + array('overwriteWithBlank' => true);	// Dolibarr is master: an emptied field is emptied (probe P3)
		}
		return $this->batchResults($this->request('POST', 'contacts/batch/new', array(), $body), $body, false);
	}

	/**
	 * Update by Mautic id (email change included)
	 *
	 * @param array<int,array<string,mixed>> $items Mautic fields with 'id'
	 * @return array<int,array{ok:bool,id:int,existed:bool,missing:bool,error:string}>
	 */
	public function editById(array $items): array
	{
		$body = array();
		foreach (array_values($items) as $item) {
			$body[] = $item + array('overwriteWithBlank' => true);
		}
		return $this->batchResults($this->request('PATCH', 'contacts/batch/edit', array(), $body), $body, true);
	}

	/**
	 * Results of a batch call, one per item sent. A returned contact is attributed to an item only if it is that item's contact
	 * (same email for batch/new, same id for batch/edit): the position is tried first (Mautic keys `contacts` by input position,
	 * measured on 7.2.1), then the other returned contacts; no match means failure, never another person's id.
	 *
	 * @param array{code:int,data:array<mixed>} $res    Batch response
	 * @param array<int,array<string,mixed>>    $sent   Items sent
	 * @param bool                              $isEdit true for batch/edit
	 * @return array<int,array{ok:bool,id:int,existed:bool,missing:bool,error:string}>
	 */
	private function batchResults(array $res, array $sent, bool $isEdit): array
	{
		$returned = (array) ($res['data']['contacts'] ?? array());
		$matches = function ($contact, $item) use ($isEdit): bool {
			if (!is_array($contact)) {
				return false;
			}
			if ($isEdit) {
				return (int) ($contact['id'] ?? 0) === (int) ($item['id'] ?? -1);
			}
			return DolimauticRules::normalizeEmail((string) ($contact['fields']['all']['email'] ?? '')) === DolimauticRules::normalizeEmail((string) ($item['email'] ?? ''));
		};
		$out = array();
		foreach (array_values($sent) as $i => $item) {
			$code = (int) ($res['data']['statusCodes'][$i] ?? $res['code']);
			$id = 0;
			if ($code === 200 || $code === 201) {
				$contact = $returned[$i] ?? null;
				if (!$matches($contact, $item)) {
					$contact = null;
					foreach ($returned as $candidate) {
						if ($matches($candidate, $item)) {
							$contact = $candidate;
							break;
						}
					}
				}
				$id = (int) ($contact['id'] ?? 0);
			}
			if ($id > 0) {
				$out[$i] = array('ok' => true, 'id' => $id, 'existed' => $isEdit || $code === 200, 'missing' => false, 'error' => '');
			} else {
				// Mautic's own text when it gives one (shown as such: it cannot be translated); else a code of the module, translated on screen
				$msg = (string) ($res['data']['errors'][$i]['message'] ?? ($code === 200 || $code === 201 ? 'MauticNoContact' : 'MauticHttp'));
				if (!isset($res['data']['errors'][$i]['message'])) {
					dol_syslog('dolimautic: batch item '.$i.' not accepted, HTTP '.$code, LOG_WARNING);
				}
				$out[$i] = array('ok' => false, 'id' => 0, 'existed' => false, 'missing' => $code === 404, 'error' => $msg);
			}
		}
		return $out;
	}

	/**
	 * Ids among $ids that still exist in Mautic (RF29)
	 *
	 * @param int[] $ids Mautic contact ids
	 * @return int[]
	 */
	public function existingIds(array $ids): array
	{
		$found = array();
		foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 100) as $chunk) {
			$res = $this->request('GET', 'contacts', array('search' => 'ids:'.implode(',', $chunk), 'limit' => count($chunk), 'minimal' => 'true'));
			foreach (array_keys((array) ($res['data']['contacts'] ?? array())) as $id) {
				$found[] = (int) $id;
			}
		}
		sort($found);
		return $found;
	}

	/**
	 * @param int $id Mautic contact id
	 * @return int[] Segment ids the contact is a member of
	 */
	public function contactSegmentIds(int $id): array
	{
		$res = self::expectOk($this->request('GET', 'contacts/'.$id.'/segments'), 'contact segments');	// an error is never "member of nothing" (RF13)
		$ids = array_map('intval', array_keys((array) ($res['data']['lists'] ?? array())));
		sort($ids);
		return $ids;
	}

	/**
	 * @param int   $segmentId  Segment id
	 * @param int[] $contactIds Mautic contact ids
	 * @return array<int,bool> contact id => added
	 */
	public function addContactsToSegment(int $segmentId, array $contactIds): array
	{
		$ids = array_values(array_map('intval', $contactIds));
		$res = $this->request('POST', 'segments/'.$segmentId.'/contacts/add', array(), array('ids' => $ids));
		$out = array();
		foreach ($ids as $id) {
			$detail = $res['data']['details'][$id] ?? null;
			$out[$id] = is_array($detail) ? !empty($detail['success']) : ($res['code'] === 200 && !empty($res['data']['success']));
		}
		return $out;
	}

	/**
	 * @param int $segmentId Segment id
	 * @param int $contactId Mautic contact id
	 * @return bool
	 */
	public function removeFromSegment(int $segmentId, int $contactId): bool
	{
		$res = $this->request('POST', 'segments/'.$segmentId.'/contact/'.$contactId.'/remove');
		if ($res['code'] === 404) {
			return true;	// segment or contact deleted in Mautic (measured 13/10/2026): no membership left to remove
		}
		return $res['code'] === 200 && !empty($res['data']['success']);
	}

	/**
	 * @param int $id Mautic contact id
	 * @return bool true when the contact already has a "do not contact" on email
	 */
	public function hasDoNotContact(int $id): bool
	{
		$res = $this->request('GET', 'contacts/'.$id);
		foreach ((array) ($res['data']['contact']['doNotContact'] ?? array()) as $dnc) {
			if (($dnc['channel'] ?? '') === 'email') {
				return true;
			}
		}
		return false;
	}

	/**
	 * "Do not contact", manual reason (RF11)
	 *
	 * @param int    $id      Mautic contact id
	 * @param string $comment Comment stored in Mautic
	 * @return bool
	 */
	public function addDoNotContact(int $id, string $comment): bool
	{
		return $this->request('POST', 'contacts/'.$id.'/dnc/email/add', array(), array('reason' => 3, 'comments' => $comment))['code'] === 200;
	}

	/**
	 * Date returned by Mautic to UTC 'Y-m-d H:i:s'. Mautic gives dates in its own time zone with the offset (ISO 8601); the offset is
	 * the only thing relied upon, so any time zone of the Mautic instance is handled. Filters sent to Mautic stay UTC: measured on
	 * Mautic 7.2.1 set to Europe/Paris, both `filters[dateFrom]` and `where date_added` are read in UTC.
	 *
	 * @param string $iso Date with offset
	 * @return string UTC date, '' when it cannot be read
	 */
	public static function toUtc(string $iso): string
	{
		try {
			return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
		} catch (Exception $e) {
			return '';
		}
	}

	/**
	 * Unsubscribe and bounce events since a date (RF14)
	 *
	 * @param string $sinceUtc Y-m-d H:i:s UTC
	 * @param int    $page     Page, from 1
	 * @param int    $limit    Events per page
	 * @return array{events:list<array{contact_id:int,date:string}>,more:bool} date: UTC Y-m-d H:i:s
	 */
	public function doNotContactEvents(string $sinceUtc, int $page, int $limit): array
	{
		$res = $this->request('GET', 'contacts/activity', array(
			'filters' => array('includeEvents' => array('lead.donotcontact'), 'dateFrom' => $sinceUtc),
			'order' => array('timestamp', 'ASC'),
			'page' => $page,
			'limit' => $limit,
		));
		$events = array();
		foreach ((array) ($res['data']['events'] ?? array()) as $ev) {
			$contactId = (int) ($ev['contactId'] ?? $ev['leadId'] ?? ($ev['contact']['id'] ?? 0));
			if ($contactId > 0) {
				$events[] = array('contact_id' => $contactId, 'date' => self::toUtc((string) ($ev['timestamp'] ?? '')));
			}
		}
		$total = (int) ($res['data']['total'] ?? 0);
		return array('events' => $events, 'more' => $page * $limit < $total);
	}

	/**
	 * Email and "do not contact" reason of contacts, one call per 100 ids. The reason is the integer of contact.doNotContact[]
	 * (email channel; 1 unsubscribed, 2 bounced, 3 manual), never the text label of the activity feed, which depends on the Mautic locale.
	 *
	 * @param int[] $ids Mautic contact ids
	 * @return array<int,array{email:string,dnc_reason:int}> id => normalized email, DNC reason (0 = none)
	 */
	public function contactsByIds(array $ids): array
	{
		$out = array();
		foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 100) as $chunk) {
			$res = $this->request('GET', 'contacts', array('search' => 'ids:'.implode(',', $chunk), 'limit' => count($chunk)));
			foreach ((array) ($res['data']['contacts'] ?? array()) as $id => $c) {
				$reason = 0;
				foreach ((array) ($c['doNotContact'] ?? array()) as $d) {
					if (($d['channel'] ?? '') === 'email') {
						$reason = (int) ($d['reason'] ?? 0);
					}
				}
				$out[(int) $id] = array('email' => DolimauticRules::normalizeEmail((string) ($c['fields']['all']['email'] ?? '')), 'dnc_reason' => $reason);
			}
		}
		return $out;
	}

	/**
	 * Contacts created in Mautic since a date (RF15)
	 *
	 * @param string $sinceUtc Y-m-d H:i:s UTC
	 * @param int    $start    Offset
	 * @param int    $limit    Page size
	 * @return array{contacts:list<array{id:int,email:string,firstname:string,lastname:string,phone:string,mobile:string,dnc:bool}>,more:bool}
	 */
	public function contactsCreatedSince(string $sinceUtc, int $start, int $limit): array
	{
		$res = self::expectOk($this->request('GET', 'contacts', array(
			'where' => array(array('col' => 'date_added', 'expr' => 'gte', 'val' => $sinceUtc)),
			'orderBy' => 'id',
			'orderByDir' => 'asc',
			'start' => $start,
			'limit' => $limit,
		)), 'created contacts');	// an error is never "nothing created": the step stops, the creation cursor stays
		$contacts = array();
		foreach ((array) ($res['data']['contacts'] ?? array()) as $id => $c) {
			$f = (array) ($c['fields']['all'] ?? array());
			$dnc = false;
			foreach ((array) ($c['doNotContact'] ?? array()) as $d) {
				$dnc = $dnc || (($d['channel'] ?? '') === 'email');
			}
			$contacts[] = array(
				'id' => (int) $id,
				'email' => DolimauticRules::normalizeEmail((string) ($f['email'] ?? '')),
				'firstname' => (string) ($f['firstname'] ?? ''),
				'lastname' => (string) ($f['lastname'] ?? ''),
				'phone' => (string) ($f['phone'] ?? ''),
				'mobile' => (string) ($f['mobile'] ?? ''),
				'dnc' => $dnc,
			);
		}
		$total = (int) ($res['data']['total'] ?? 0);
		return array('contacts' => $contacts, 'more' => $start + $limit < $total);
	}
}
