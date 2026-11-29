<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * \file    dolimautic/test/AllTests.php
 * \brief   Unit tests entry point (no Dolibarr, no network; the few core functions used are stubbed). PHPUnit loads only this class: the tests live in traits.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/unit/DolibarrStubs.php';
require_once __DIR__.'/../class/mauticclient.class.php';
require_once __DIR__.'/../class/dolimauticrules.class.php';
require_once __DIR__.'/../class/dolimautictracking.class.php';
require_once __DIR__.'/../class/dolimauticcontacts.class.php';
require_once __DIR__.'/../class/dolimauticlock.class.php';
require_once __DIR__.'/../class/dolimauticsync.class.php';
require_once __DIR__.'/unit/MauticClientTests.php';
require_once __DIR__.'/unit/DolimauticRulesTests.php';
require_once __DIR__.'/unit/DolimauticSyncTests.php';

/**
 * All unit tests of the module
 */
class AllTests extends TestCase
{
	use DolimauticRulesTests;
	use MauticClientTests;
	use DolimauticSyncTests;
}
