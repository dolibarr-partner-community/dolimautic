<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * \file    dolimautic/class/dolimauticrules.class.php
 * \ingroup dolimautic
 * \brief   Pure rules of the synchronisation: no database, no network (RF2 to RF13)
 */

/**
 * Scope, duplicates, payload, fingerprint and segment plan
 */
class DolimauticRules
{
	const REASON_INACTIVE = 'Inactive';
	const REASON_NO_ADDRESS = 'NoAddress';
	const REASON_NO_EMAIL = 'NoEmail';
	const REASON_NO_CATEGORY = 'NoMappedCategory';
	const REASON_DUPLICATE = 'DuplicateEmail';

	/** Setting key => Mautic field alias (spec, "Correspondance des champs") */
	const FIELD_MAP = array(
		'firstname' => 'firstname', 'lastname' => 'lastname', 'phone' => 'phone', 'mobile' => 'mobile', 'company' => 'company',
		'address' => 'address1', 'zip' => 'zipcode', 'town' => 'city', 'country' => 'country',
	);

	/**
	 * Dolibarr country code => name in the country list of Mautic 7.2.1 (app/bundles/CoreBundle/Assets/json/countries.json), for the
	 * codes whose Dolibarr English label differs; '' = country absent from that list (not sent). Measured on the bench on 12/10/2026.
	 */
	const COUNTRY_MAP = array(
		'BN' => 'Brunei', 'CD' => 'Democratic Republic of the Congo', 'CG' => 'Republic of the Congo', 'FJ' => 'Fiji', 'GW' => 'Guinea Bissau',
		'HM' => 'Heard Island and McDonald Islands', 'HT' => 'Haiti', 'LA' => 'Laos', 'MK' => 'Macedonia', 'MM' => 'Myanmar',
		'PN' => 'Pitcairn', 'PS' => 'Palestine', 'RE' => 'Réunion', 'SH' => 'Saint Helena, Ascension and Tristan da Cunha', 'SY' => 'Syria',
		'SZ' => 'Eswatini', 'TL' => 'East Timor', 'TR' => 'Türkiye', 'VA' => 'Holy See', 'VC' => 'Saint Vincent and the Grenadines',
		'VG' => 'Virgin Islands (British)', 'VI' => 'Virgin Islands (U.S.)',
		'AN' => '', 'AS' => '', 'CC' => '', 'CX' => '', 'FO' => '', 'IO' => '', 'NF' => '', 'TF' => '', 'UM' => '',
	);

	/**
	 * @param string $code        Dolibarr country code
	 * @param string $englishName Dolibarr English label of the country
	 * @return string Value of the Mautic "country" field: a name outside the Mautic list makes Mautic refuse the whole contact
	 */
	public static function mauticCountry(string $code, string $englishName): string
	{
		return self::COUNTRY_MAP[$code] ?? $englishName;
	}

	/**
	 * @param string $email Email
	 * @return string Lowercase, trimmed
	 */
	public static function normalizeEmail(string $email): string
	{
		return mb_strtolower(trim($email), 'UTF-8');
	}

	/**
	 * @param array<int,array{0:int,1:int}> $pairs      Active mappings [fk_category, segment id]
	 * @param array<int,int>                $parents    Contact category id => parent id (0 = root)
	 * @param bool                          $includeSub RF2: a sub-category counts as its mapped ancestors
	 * @return array<int,int[]> category id => segments it brings (sorted)
	 */
	public static function categorySegments(array $pairs, array $parents, bool $includeSub): array
	{
		$direct = array();
		foreach ($pairs as $p) {
			$direct[(int) $p[0]][] = (int) $p[1];
		}
		$result = array();
		foreach (array_unique(array_merge(array_keys($parents), array_keys($direct))) as $cat) {
			$segments = $direct[$cat] ?? array();
			if ($includeSub) {
				$seen = array($cat => true);
				$p = (int) ($parents[$cat] ?? 0);
				while ($p > 0 && !isset($seen[$p])) {	// a corrupted tree with a loop must not hang the run
					$seen[$p] = true;
					$segments = array_merge($segments, $direct[$p] ?? array());
					$p = (int) ($parents[$p] ?? 0);
				}
			}
			if ($segments) {
				$segments = array_values(array_unique($segments));
				sort($segments);
				$result[(int) $cat] = $segments;
			}
		}
		return $result;
	}

	/**
	 * @param int[]             $contactCategories Categories of the contact
	 * @param array<int,int[]> $categorySegments  From categorySegments()
	 * @return int[] Target segments (sorted)
	 */
	public static function targetSegments(array $contactCategories, array $categorySegments): array
	{
		$t = array();
		foreach ($contactCategories as $cat) {
			foreach ($categorySegments[(int) $cat] ?? array() as $s) {
				$t[$s] = $s;
			}
		}
		$t = array_values($t);
		sort($t);
		return $t;
	}

	/**
	 * @param string[] $emails Emails of the contacts in scope
	 * @return array<string,true> normalized emails carried by more than one contact (RF5)
	 */
	public static function duplicateEmails(array $emails): array
	{
		$count = array();
		foreach ($emails as $e) {
			$n = self::normalizeEmail((string) $e);
			if ($n !== '') {
				$count[$n] = ($count[$n] ?? 0) + 1;
			}
		}
		$dups = array();
		foreach ($count as $e => $n) {
			if ($n > 1) {
				$dups[$e] = true;
			}
		}
		return $dups;
	}

	/**
	 * @param array<string,mixed> $contact    Contact (see interface)
	 * @param int[]               $targets    Target segments
	 * @param array<string,true>  $duplicates From duplicateEmails()
	 * @return string|null Reason why the contact is not sent (RF4, RF5), null when in scope
	 */
	public static function exclusionReason(array $contact, array $targets, array $duplicates): ?string
	{
		$email = self::normalizeEmail((string) $contact['email']);
		if ($email !== '' && !empty($contact['no_email'])) {
			return self::REASON_NO_EMAIL;	// before "inactive": only this reason posts "do not contact" in Mautic (RF11)
		}
		if ((int) $contact['statut'] !== 1) {
			return self::REASON_INACTIVE;
		}
		if ($email === '') {
			return self::REASON_NO_ADDRESS;
		}
		if (!$targets) {
			return self::REASON_NO_CATEGORY;
		}
		if (isset($duplicates[$email])) {
			return self::REASON_DUPLICATE;
		}
		return null;
	}

	/**
	 * @param array<string,mixed> $contact Contact
	 * @param string[]            $fields  Selected setting keys (RF6)
	 * @return array<string,string> Mautic fields, email always present, keys sorted
	 */
	public static function payload(array $contact, array $fields): array
	{
		$p = array('email' => self::normalizeEmail((string) $contact['email']));
		foreach ($fields as $f) {
			if (isset(self::FIELD_MAP[$f])) {
				$p[self::FIELD_MAP[$f]] = trim((string) ($contact[$f] ?? ''));
			}
		}
		ksort($p);
		return $p;
	}

	/**
	 * @param array<string,string> $payload Fields sent
	 * @param int[]                $targets Target segments
	 * @return string sha256 of what is sent (RF9)
	 */
	public static function hash(array $payload, array $targets): string
	{
		ksort($payload);
		$t = array_values(array_map('intval', $targets));
		sort($t);
		return hash('sha256', serialize(array('p' => $payload, 's' => $t)));	// serialize: never fails, whatever the bytes
	}

	/**
	 * @param string $reason Exclusion reason
	 * @return string Fingerprint of an excluded contact: unchanged reason = nothing to do
	 */
	public static function excludedHash(string $reason): string
	{
		return hash('sha256', 'excluded|'.$reason);
	}

	/**
	 * @param string|null $json Column segments_sent
	 * @return array{added:int[],kept:int[]}
	 */
	public static function decodeSegments(?string $json): array
	{
		$d = json_decode((string) $json, true);
		$out = array();
		foreach (array('added', 'kept') as $k) {
			$v = (is_array($d) && isset($d[$k]) && is_array($d[$k])) ? array_values(array_unique(array_map('intval', $d[$k]))) : array();
			sort($v);
			$out[$k] = $v;
		}
		return $out;
	}

	/**
	 * @param array{added?:int[],kept?:int[]} $s Segments
	 * @return string JSON
	 */
	public static function encodeSegments(array $s): string
	{
		return (string) json_encode(self::decodeSegments((string) json_encode(array('added' => $s['added'] ?? array(), 'kept' => $s['kept'] ?? array()))));
	}

	/**
	 * @param int[]                          $targets        Target segments (active mappings only)
	 * @param array{added:int[],kept:int[]} $sent           Current state
	 * @param int[]                          $activeSegments Segments of the active mappings
	 * @param int[]|null                     $mappedSegments Segments of every mapping, whatever its status (null = unknown: only active ones are left)
	 * @return array{add:int[],remove:int[],kept:int[]} add: to join (membership still checked), remove: added by the module and no longer targeted (RF8, RF13), kept: pre-existing memberships kept in memory
	 */
	public static function segmentPlan(array $targets, array $sent, array $activeSegments, ?array $mappedSegments = null): array
	{
		$active = array_flip(array_map('intval', $activeSegments));
		$mapped = $mappedSegments === null ? null : array_flip(array_map('intval', $mappedSegments));
		$targets = array_values(array_filter(array_map('intval', $targets), function ($s) use ($active) {
			return isset($active[$s]);
		}));
		$add = array_values(array_diff($targets, $sent['added'], $sent['kept']));
		$remove = array_values(array_filter(array_diff($sent['added'], $targets), function ($s) use ($active, $mapped) {
			// a segment in error (RF30) is left alone; a segment whose mapping was deleted loses what the module added (ruling 13/10/2026)
			return isset($active[$s]) || ($mapped !== null && !isset($mapped[$s]));
		}));
		$kept = array_values(array_filter($sent['kept'], function ($s) use ($active, $targets) {
			return in_array($s, $targets, true) || !isset($active[$s]);
		}));
		sort($add);
		sort($remove);
		sort($kept);
		return array('add' => $add, 'remove' => $remove, 'kept' => $kept);
	}

	/**
	 * Segment plan of a contact being sent
	 *
	 * @param int[]                          $targets        Target segments
	 * @param array{added:int[],kept:int[]} $sent           Current state (empty when the Mautic id changed)
	 * @param int[]                          $activeSegments Segments of the active mappings
	 * @param bool                           $replay         true when the last pass of this contact did not finish (R15): its targeted
	 *                                                       segments recorded as added are joined again (Mautic accepts a second add)
	 * @param int[]|null                     $mappedSegments Segments of every mapping (see segmentPlan())
	 * @return array{add:int[],remove:int[],kept:int[],added:int[],check:int[]} added: still ours once remove is done;
	 *                                                       check: new joins whose current membership must be read first (RF13)
	 */
	public static function sendPlan(array $targets, array $sent, array $activeSegments, bool $replay, ?array $mappedSegments = null): array
	{
		$plan = self::segmentPlan($targets, $sent, $activeSegments, $mappedSegments);
		$plan['added'] = array_values(array_diff($sent['added'], $plan['remove']));
		$plan['check'] = $plan['add'];
		if ($replay) {
			$plan['add'] = array_values(array_unique(array_merge($plan['add'], array_intersect($plan['added'], $targets, $activeSegments))));
		}
		foreach (array('add', 'added', 'check') as $k) {
			$plan[$k] = array_values(array_map('intval', $plan[$k]));
			sort($plan[$k]);
		}
		return $plan;
	}

	/**
	 * RF13: a new join where the contact is already a member was not posed by the module: kept, never removed by it
	 *
	 * @param array{add:int[],remove:int[],kept:int[],added:int[],check:int[]} $plan    From sendPlan()
	 * @param int[]                                                               $members Segments the contact is a member of in Mautic
	 * @return array{add:int[],remove:int[],kept:int[],added:int[],check:int[]}
	 */
	public static function preexisting(array $plan, array $members): array
	{
		$pre = array_values(array_intersect($plan['check'], array_map('intval', $members)));
		$plan['add'] = array_values(array_diff($plan['add'], $pre));
		$plan['kept'] = array_values(array_unique(array_merge($plan['kept'], $pre)));
		sort($plan['kept']);
		$plan['check'] = array();
		return $plan;
	}
	/** Lengths of the llx_socpeople columns filled from Mautic: MariaDB in strict mode refuses a longer value */
	const CONTACT_LENGTHS = array('lastname' => 50, 'firstname' => 50, 'phone_pro' => 30, 'phone_mobile' => 30);

	/**
	 * Dolibarr fields of a contact created from Mautic (RF15): the address stands in for a missing name, each value cut to its column
	 *
	 * @param array{email:string,firstname:string,lastname:string,phone:string,mobile:string} $mc Mautic contact
	 * @return array{email:string,lastname:string,firstname:string,phone_pro:string,phone_mobile:string}
	 */
	public static function contactFromMautic(array $mc): array
	{
		$c = array(
			'email' => (string) $mc['email'],
			'lastname' => trim((string) $mc['lastname']) !== '' ? trim((string) $mc['lastname']) : (string) $mc['email'],
			'firstname' => trim((string) $mc['firstname']),
			'phone_pro' => trim((string) $mc['phone']),
			'phone_mobile' => trim((string) $mc['mobile']),
		);
		foreach (self::CONTACT_LENGTHS as $k => $len) {
			$c[$k] = mb_substr($c[$k], 0, $len, 'UTF-8');
		}
		return $c;
	}

	/**
	 * @param string[] $fields Setting keys chosen on the setup page
	 * @return string Value of DOLIMAUTIC_FIELDS; "email" when none is chosen (an empty value would delete the constant and bring the default back)
	 */
	public static function fieldsSetting(array $fields): string
	{
		$fields = array_values(array_intersect($fields, array_keys(self::FIELD_MAP)));
		return $fields ? implode(',', $fields) : 'email';
	}

	/**
	 * @param string $setting Value of DOLIMAUTIC_FIELDS
	 * @return string[] Optional fields sent (RF6); the email is always sent
	 */
	public static function fieldsFromSetting(string $setting): array
	{
		return array_values(array_intersect(explode(',', $setting), array_keys(self::FIELD_MAP)));
	}

	/**
	 * Import date to store (RF17): the form only offers a day, so the stored date and time is kept while the day shown is not changed
	 *
	 * @param string $previousUtc      Stored DOLIMAUTIC_IMPORT_FROM (UTC Y-m-d H:i:s, '' if none)
	 * @param int    $postedDayStart   Start of the day chosen in the form (timestamp)
	 * @param int    $previousDayStart Start of the day the form showed for the stored date (timestamp, 0 if none)
	 * @return string UTC Y-m-d H:i:s
	 */
	public static function importFromToSave(string $previousUtc, int $postedDayStart, int $previousDayStart): string
	{
		if ($previousUtc !== '' && $postedDayStart === $previousDayStart) {
			return $previousUtc;
		}
		return gmdate('Y-m-d H:i:s', $postedDayStart);
	}

	/**
	 * @param string $previousUrl Stored Mautic address (normalized)
	 * @param string $newUrl      New Mautic address (normalized)
	 * @return bool true when the module is pointed at another address; emptying the address only stops the module
	 */
	public static function instanceChanged(string $previousUrl, string $newUrl): bool
	{
		return $previousUrl !== '' && $newUrl !== '' && $previousUrl !== $newUrl;
	}

	/**
	 * @param string $storedUrl Stored DOLIMAUTIC_URL ('' when emptied)
	 * @param string $lastUrl   Stored DOLIMAUTIC_LAST_URL: the address in use before it was emptied
	 * @return string Address the new one is compared to
	 */
	public static function referenceUrl(string $storedUrl, string $lastUrl): string
	{
		return $storedUrl !== '' ? $storedUrl : $lastUrl;
	}

	/**
	 * @param string $referenceUrl Address the module last used (see referenceUrl())
	 * @param string $newUrl       New address (normalized)
	 * @param string $choice       Answer of the dialog: 'sameinstance' or 'newinstance'
	 * @return string 'none' (no change), 'confirm' (change not answered: nothing saved),
	 *                'token' (same Mautic at a new address: cached token only), 'reset' (another Mautic: tracking reset)
	 */
	public static function urlChangeAction(string $referenceUrl, string $newUrl, string $choice): string
	{
		if (!self::instanceChanged($referenceUrl, $newUrl)) {
			return 'none';
		}
		if ($choice === 'sameinstance') {
			return 'token';
		}
		return $choice === 'newinstance' ? 'reset' : 'confirm';
	}
}
