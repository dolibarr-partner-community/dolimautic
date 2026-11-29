<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * Minimal stand-ins for the few Dolibarr functions the engine calls, so that DolimauticSync runs in the unit suite
 * (no Dolibarr, no database, no network). Each is defined only if Dolibarr did not already.
 */

if (!function_exists('dol_include_once')) {
	function dol_include_once($relpath)
	{
		return true;	// the suite requires the module classes itself
	}
}
if (!function_exists('getDolGlobalString')) {
	function getDolGlobalString($key, $default = '')
	{
		return (string) ($GLOBALS['dolimauticTestConf'][$key] ?? $default);
	}
}
if (!function_exists('getDolGlobalInt')) {
	function getDolGlobalInt($key, $default = 0)
	{
		return (int) ($GLOBALS['dolimauticTestConf'][$key] ?? $default);
	}
}
if (!function_exists('dol_now')) {
	function dol_now()
	{
		return time();
	}
}
if (!function_exists('dol_trunc')) {
	function dol_trunc($string, $size = 40, $trunc = 'right', $stringencoding = 'UTF-8', $nodot = 0)
	{
		return mb_substr((string) $string, 0, $size, 'UTF-8');
	}
}
if (!function_exists('dol_syslog')) {
	function dol_syslog($message, $level = 0)
	{
		$GLOBALS['dolimauticTestLog'][] = $message;
	}
}
if (!function_exists('dolGetRandomBytes')) {
	function dolGetRandomBytes($length)
	{
		return bin2hex(random_bytes((int) floor($length / 2)));
	}
}
if (!function_exists('dolibarr_set_const')) {
	/** Records the cursors written by the engine in $GLOBALS['dolimauticTestCursors'] and makes them readable like a real constant */
	function dolibarr_set_const($db, $name, $value, $type = 'chaine', $visible = 0, $note = '', $entity = 1)
	{
		$GLOBALS['dolimauticTestCursors'][$name] = $value;
		$GLOBALS['dolimauticTestConf'][$name] = $value;
		return 1;
	}
}
if (!isset($GLOBALS['conf'])) {
	$GLOBALS['conf'] = (object) array('entity' => 1);
}
if (!isset($GLOBALS['langs'])) {
	$GLOBALS['langs'] = new class {
		/** @param string[] $domains */
		public function loadLangs($domains)
		{
		}

		/** @return string */
		public function transnoentities($key, ...$args)
		{
			return $key.($args ? ' '.implode(' ', $args) : '');
		}
	};
}
