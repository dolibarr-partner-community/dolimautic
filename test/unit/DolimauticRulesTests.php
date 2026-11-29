<?php
/* Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later */

/**
 * Unit tests of DolimauticRules (RF2 to RF13)
 */
trait DolimauticRulesTests
{
	/** Tree of the bench: 1 Salon > 2 "2026" > 3 Visiteur 2026, 4 Exposant 2026 ; 5 Archives > 6 Visiteur 2026 (homonym) */
	private function parents(): array
	{
		return array(1 => 0, 2 => 1, 3 => 2, 4 => 2, 5 => 0, 6 => 5);
	}

	private function contact(array $over = array()): array
	{
		return $over + array('statut' => 1, 'email' => 'alice@example.test', 'no_email' => 0, 'firstname' => 'Alice', 'lastname' => 'Visiteur',
			'phone' => '', 'mobile' => '', 'company' => '', 'address' => '', 'zip' => '', 'town' => '', 'country' => '');
	}

	public function testDirectMappingOnly(): void
	{
		$cs = DolimauticRules::categorySegments(array(array(2, 30)), $this->parents(), false);
		$this->assertSame(array(2 => array(30)), $cs);
		$this->assertSame(array(), DolimauticRules::targetSegments(array(3), $cs));
	}

	public function testSubcategoriesCountWhenEnabled(): void	// RF2
	{
		$cs = DolimauticRules::categorySegments(array(array(2, 30), array(3, 31)), $this->parents(), true);
		$this->assertSame(array(30, 31), DolimauticRules::targetSegments(array(3), $cs));
		$this->assertSame(array(30), DolimauticRules::targetSegments(array(4), $cs));
	}

	public function testHomonymInOtherBranchBringsNothing(): void	// Review focus 4
	{
		$cs = DolimauticRules::categorySegments(array(array(3, 31)), $this->parents(), true);
		$this->assertSame(array(), DolimauticRules::targetSegments(array(6), $cs));
	}

	public function testParentLoopDoesNotHang(): void	// Review focus 4
	{
		$cs = DolimauticRules::categorySegments(array(array(7, 40)), array(7 => 8, 8 => 7), true);
		$this->assertSame(array(40), DolimauticRules::targetSegments(array(8), $cs));
	}

	public function testOneCategorySeveralSegmentsAndViceVersa(): void	// RF1
	{
		$cs = DolimauticRules::categorySegments(array(array(3, 31), array(3, 32), array(4, 31)), $this->parents(), false);
		$this->assertSame(array(31, 32), DolimauticRules::targetSegments(array(3, 4), $cs));
	}

	public function testExclusionReasonsInOrder(): void	// RF4, RF5
	{
		$dups = DolimauticRules::duplicateEmails(array('dup@example.test', ' DUP@Example.test'));
		$this->assertSame('Inactive', DolimauticRules::exclusionReason($this->contact(array('statut' => 0, 'email' => '')), array(31), $dups));
		$this->assertSame('NoAddress', DolimauticRules::exclusionReason($this->contact(array('email' => '  ')), array(31), $dups));
		$this->assertSame('NoEmail', DolimauticRules::exclusionReason($this->contact(array('no_email' => 1)), array(31), $dups));
		$this->assertSame('NoMappedCategory', DolimauticRules::exclusionReason($this->contact(), array(), $dups));
		$this->assertSame('DuplicateEmail', DolimauticRules::exclusionReason($this->contact(array('email' => 'Dup@example.test')), array(31), $dups));
		$this->assertNull(DolimauticRules::exclusionReason($this->contact(), array(31), $dups));
	}

	public function testDuplicateEmailsIgnoreCaseAndSpaces(): void	// Review focus 1
	{
		$this->assertSame(array('dup@example.test' => true), DolimauticRules::duplicateEmails(array('dup@example.test', ' DUP@Example.test ', 'solo@example.test', '')));
	}

	public function testPayloadAlwaysHasEmailAndOnlySelectedFields(): void	// RF6
	{
		$p = DolimauticRules::payload($this->contact(array('email' => ' Alice@Example.test', 'town' => 'Lyon', 'zip' => '69001')), array('firstname', 'zip', 'unknown'));
		$this->assertSame(array('email' => 'alice@example.test', 'firstname' => 'Alice', 'zipcode' => '69001'), $p);
	}

	public function testPayloadKeepsAccentsAndApostrophes(): void	// Review focus 5
	{
		$p = DolimauticRules::payload($this->contact(array('firstname' => 'Zoé', 'lastname' => "O'Brien", 'email' => 'zoe.obrien+salon@example.test')), array('firstname', 'lastname'));
		$this->assertSame(array('email' => 'zoe.obrien+salon@example.test', 'firstname' => 'Zoé', 'lastname' => "O'Brien"), $p);
	}

	public function testHashStableAndSensitive(): void	// RF9
	{
		$p = array('email' => 'a@example.test', 'firstname' => 'A');
		$this->assertSame(DolimauticRules::hash($p, array(31, 30)), DolimauticRules::hash(array('firstname' => 'A', 'email' => 'a@example.test'), array(30, 31)));
		$this->assertNotSame(DolimauticRules::hash($p, array(30)), DolimauticRules::hash($p, array(30, 31)));
		$this->assertSame(64, strlen(DolimauticRules::hash($p, array())));
	}

	public function testHashChangesWhenEmailChanges(): void	// Review focus 2
	{
		$this->assertNotSame(DolimauticRules::hash(array('email' => 'a@example.test'), array(30)), DolimauticRules::hash(array('email' => 'b@example.test'), array(30)));
	}

	public function testSegmentsJsonRoundTripAndBadInput(): void
	{
		$s = DolimauticRules::decodeSegments(DolimauticRules::encodeSegments(array('added' => array(31, 30, 30), 'kept' => array(32))));
		$this->assertSame(array('added' => array(30, 31), 'kept' => array(32)), $s);
		$this->assertSame(array('added' => array(), 'kept' => array()), DolimauticRules::decodeSegments(null));
		$this->assertSame(array('added' => array(), 'kept' => array()), DolimauticRules::decodeSegments('not json'));
	}

	public function testSegmentPlanAddsAndRemovesOnlyWhatModuleAdded(): void	// RF7, RF8, RF13
	{
		$plan = DolimauticRules::segmentPlan(array(31), array('added' => array(30), 'kept' => array(32)), array(30, 31, 32));
		$this->assertSame(array(31), $plan['add']);
		$this->assertSame(array(30), $plan['remove']);
		$this->assertSame(array(), $plan['kept']);	// 32 no longer targeted: forgotten, never removed in Mautic
	}

	public function testSegmentPlanLeavesSegmentInErrorUntouched(): void	// RF30, RF3
	{
		$plan = DolimauticRules::segmentPlan(array(), array('added' => array(30, 33), 'kept' => array(34)), array(30));
		$this->assertSame(array(30), $plan['remove']);
		$this->assertSame(array(34), $plan['kept']);
	}

	public function testExcludedHashDiffersByReason(): void
	{
		$this->assertNotSame(DolimauticRules::excludedHash('NoEmail'), DolimauticRules::excludedHash('Inactive'));
	}

	public function testHashDistinguishesInvalidUtf8Contacts(): void	// RF9, fix round 1
	{
		$a = array('email' => 'a@example.test', 'firstname' => "Bad\xff");
		$b = array('email' => 'b@example.test', 'firstname' => "Bad\xfe");
		$ha = DolimauticRules::hash($a, array(30));
		$this->assertSame(64, strlen($ha));
		$this->assertNotSame($ha, DolimauticRules::hash($b, array(30)));
		$this->assertNotSame($ha, DolimauticRules::hash(array('email' => 'a@example.test', 'firstname' => "Bad\xfe"), array(30)));
		$this->assertNotSame($ha, DolimauticRules::hash($a, array(31)));
		$this->assertSame($ha, DolimauticRules::hash($a, array(30)));
	}

	public function testDuplicateEmailsFoldNonAsciiCase(): void
	{
		$this->assertSame('élodie@example.test', DolimauticRules::normalizeEmail(' ÉLodie@Example.test '));
		$this->assertSame(array('élodie@example.test' => true), DolimauticRules::duplicateEmails(array('ÉLodie@example.test', 'élodie@example.test')));
	}

	public function testTwoCategoriesOneSegmentLosingOneKeepsSegment(): void	// RF7
	{
		$cs = DolimauticRules::categorySegments(array(array(3, 31), array(4, 31)), $this->parents(), false);
		$sent = array('added' => array(31), 'kept' => array());
		$plan = DolimauticRules::segmentPlan(DolimauticRules::targetSegments(array(4), $cs), $sent, array(31));
		$this->assertSame(array('add' => array(), 'remove' => array(), 'kept' => array()), $plan);
	}

	public function testEmptyMappingBringsNothing(): void
	{
		$cs = DolimauticRules::categorySegments(array(), $this->parents(), true);
		$this->assertSame(array(), $cs);
		$targets = DolimauticRules::targetSegments(array(3, 4), $cs);
		$this->assertSame(array(), $targets);
		$this->assertSame('NoMappedCategory', DolimauticRules::exclusionReason($this->contact(), $targets, array()));
	}

	public function testKeptSegmentStillTargetedIsNeitherAddedNorRemoved(): void	// RF13
	{
		$plan = DolimauticRules::segmentPlan(array(32), array('added' => array(), 'kept' => array(32)), array(32));
		$this->assertSame(array('add' => array(), 'remove' => array(), 'kept' => array(32)), $plan);
	}

	public function testLeavingPerimeterRemovesOnlyAdded(): void	// RF10, RF13
	{
		$plan = DolimauticRules::segmentPlan(array(), array('added' => array(30), 'kept' => array(31)), array(30, 31));
		$this->assertSame(array(30), $plan['remove']);
		$this->assertSame(array(), $plan['add']);
		$this->assertSame(array(), $plan['kept']);
	}

	public function testCountryNamedAsMauticListsIt(): void	// RF6: Mautic 7.2.1 refuses the whole contact on a country outside its list
	{
		$this->assertSame('France', DolimauticRules::mauticCountry('FR', 'France'));
		$this->assertSame('Türkiye', DolimauticRules::mauticCountry('TR', 'Turkey'));
		$this->assertSame('Réunion', DolimauticRules::mauticCountry('RE', 'Reunion'));
		$this->assertSame('', DolimauticRules::mauticCountry('FO', 'Faroe Islands'));
		$this->assertSame('', DolimauticRules::mauticCountry('', ''));
	}

	public function testSendPlanStaysOursMinusRemovals(): void	// RF8
	{
		$plan = DolimauticRules::sendPlan(array(3), array('added' => array(2, 3), 'kept' => array()), array(2, 3), false);
		$this->assertSame(array('add' => array(), 'remove' => array(2), 'kept' => array(), 'added' => array(3), 'check' => array()), $plan);
	}

	public function testSendPlanReplaysOurSegmentsAfterAnUnfinishedPass(): void	// R15
	{
		$plan = DolimauticRules::sendPlan(array(3), array('added' => array(3), 'kept' => array()), array(3), true);
		$this->assertSame(array(3), $plan['add']);
		$this->assertSame(array(), $plan['check']);
		$this->assertSame(array(3), $plan['added']);
	}

	public function testSendPlanReplaySkipsSegmentInError(): void	// RF30: a segment missing in Mautic is never touched
	{
		$plan = DolimauticRules::sendPlan(array(3), array('added' => array(3, 9), 'kept' => array()), array(3), true);
		$this->assertSame(array(3), $plan['add']);
		$this->assertSame(array(), $plan['remove']);
		$this->assertSame(array(3, 9), $plan['added']);
	}

	public function testPreexistingMembershipBecomesKept(): void	// RF13
	{
		$plan = DolimauticRules::sendPlan(array(2, 3), array('added' => array(), 'kept' => array()), array(2, 3), false);
		$this->assertSame(array(2, 3), $plan['check']);
		$plan = DolimauticRules::preexisting($plan, array(3, 5));
		$this->assertSame(array(2), $plan['add']);
		$this->assertSame(array(3), $plan['kept']);
		$this->assertSame(array(), $plan['check']);
	}

	public function testReplayedSegmentIsNeverTakenForPreexisting(): void	// R15 + RF13: a membership the module posed stays removable
	{
		$plan = DolimauticRules::sendPlan(array(2, 3), array('added' => array(3), 'kept' => array()), array(2, 3), true);
		$plan = DolimauticRules::preexisting($plan, array(2, 3));
		$this->assertSame(array(3), $plan['add']);
		$this->assertSame(array(2), $plan['kept']);
		$this->assertSame(array(3), $plan['added']);
	}
	public function testInactiveContactWhoUnsubscribedIsMarkedNoEmail(): void	// RF11: "do not contact" must reach Mautic whatever the activity
	{
		$this->assertSame('NoEmail', DolimauticRules::exclusionReason($this->contact(array('statut' => 0, 'no_email' => 1)), array(31), array()));
		$this->assertSame('Inactive', DolimauticRules::exclusionReason($this->contact(array('statut' => 0)), array(31), array()));
		$this->assertSame('Inactive', DolimauticRules::exclusionReason($this->contact(array('statut' => 0, 'email' => '', 'no_email' => 1)), array(31), array()));
	}

	public function testSegmentNoLongerMappedLosesOnlyWhatTheModuleAdded(): void	// ruling 13/10/2026: deleting a mapping, RF13
	{
		// 33 was mapped, its mapping deleted: no mapping left (mapped = 30 only); 34 was there before the module
		$plan = DolimauticRules::segmentPlan(array(), array('added' => array(30, 33), 'kept' => array(34)), array(30), array(30));
		$this->assertSame(array(30, 33), $plan['remove']);
		$this->assertSame(array(34), $plan['kept']);
		// 33 still mapped but in error (RF30): untouched
		$plan = DolimauticRules::segmentPlan(array(), array('added' => array(30, 33), 'kept' => array()), array(30), array(30, 33));
		$this->assertSame(array(30), $plan['remove']);
		$plan = DolimauticRules::sendPlan(array(30), array('added' => array(30, 33), 'kept' => array()), array(30), false, array(30));
		$this->assertSame(array(33), $plan['remove']);
		$this->assertSame(array(30), $plan['added']);
	}

	public function testContactFromMauticFitsTheCoreColumns(): void	// llx_socpeople: names 50, phones 30 characters (strict mode refuses longer)
	{
		$long = str_repeat('é', 60);
		$c = DolimauticRules::contactFromMautic(array('email' => str_repeat('a', 60).'@example.test', 'firstname' => $long, 'lastname' => '', 'phone' => str_repeat('1', 40), 'mobile' => '06 00'));
		$this->assertSame(50, mb_strlen($c['lastname'], 'UTF-8'));	// the address stands in for a missing name
		$this->assertStringStartsWith('aaaa', $c['lastname']);
		$this->assertSame(str_repeat('é', 50), $c['firstname']);
		$this->assertSame(str_repeat('1', 30), $c['phone_pro']);
		$this->assertSame('06 00', $c['phone_mobile']);
		$this->assertSame(str_repeat('a', 60).'@example.test', $c['email']);
		$c = DolimauticRules::contactFromMautic(array('email' => 'x@example.test', 'firstname' => '', 'lastname' => 'Nom', 'phone' => '', 'mobile' => ''));
		$this->assertSame('Nom', $c['lastname']);
	}

	public function testNoOptionalFieldSendsTheEmailOnly(): void	// RF6: an empty choice is stored, not replaced by the default
	{
		$this->assertSame('email', DolimauticRules::fieldsSetting(array()));
		$this->assertSame('firstname,town', DolimauticRules::fieldsSetting(array('firstname', 'town')));
		$this->assertSame(array(), DolimauticRules::fieldsFromSetting('email'));
		$this->assertSame(array('firstname', 'lastname'), DolimauticRules::fieldsFromSetting('firstname,lastname,bogus'));
		$this->assertSame(array('email' => 'alice@example.test'), DolimauticRules::payload($this->contact(), DolimauticRules::fieldsFromSetting('email')));
	}

	public function testImportDateKeptWhenTheAdministratorDidNotChangeTheDay(): void	// first save after activation must not move it to midnight
	{
		$dayStart = 1760227200;	// the day shown by the form for the stored date
		$this->assertSame('2026-10-12 20:28:05', DolimauticRules::importFromToSave('2026-10-12 20:28:05', $dayStart, $dayStart));
		$this->assertSame(gmdate('Y-m-d H:i:s', $dayStart - 86400), DolimauticRules::importFromToSave('2026-10-12 20:28:05', $dayStart - 86400, $dayStart));
		$this->assertSame(gmdate('Y-m-d H:i:s', $dayStart), DolimauticRules::importFromToSave('', $dayStart, 0));
	}

	public function testAnotherMauticAddressIsAnotherInstance(): void	// Mautic ids of one instance mean nothing in another
	{
		$this->assertFalse(DolimauticRules::instanceChanged('', 'https://news.example.test'));	// first setting: nothing to forget
		$this->assertFalse(DolimauticRules::instanceChanged('https://news.example.test', 'https://news.example.test'));
		$this->assertTrue(DolimauticRules::instanceChanged('https://recette.example.test', 'https://news.example.test'));
		$this->assertFalse(DolimauticRules::instanceChanged('https://news.example.test', ''));	// emptying the address only stops the module: tracking kept
	}

	public function testEmptiedAddressIsStillComparedToTheLastMautic(): void	// emptying then typing another address must still ask
	{
		$this->assertSame('https://news.example.test', DolimauticRules::referenceUrl('https://news.example.test', ''));
		$this->assertSame('https://news.example.test', DolimauticRules::referenceUrl('', 'https://news.example.test'));
		$this->assertSame('', DolimauticRules::referenceUrl('', ''));
	}

	public function testAddressChangeAsksWhetherItIsTheSameMautic(): void	// same Mautic: token only ; other instance: full reset
	{
		$old = 'http://news.example.test';
		$this->assertSame('none', DolimauticRules::urlChangeAction('', 'https://news.example.test', ''));
		$this->assertSame('none', DolimauticRules::urlChangeAction($old, $old, ''));
		$this->assertSame('none', DolimauticRules::urlChangeAction($old, '', ''));
		$this->assertSame('confirm', DolimauticRules::urlChangeAction($old, 'https://news.example.test', ''));
		$this->assertSame('confirm', DolimauticRules::urlChangeAction($old, 'https://news.example.test', 'yes'));	// old single answer: not enough any more
		$this->assertSame('token', DolimauticRules::urlChangeAction($old, 'https://news.example.test', 'sameinstance'));
		$this->assertSame('reset', DolimauticRules::urlChangeAction($old, 'https://other.example.test', 'newinstance'));
	}
}
