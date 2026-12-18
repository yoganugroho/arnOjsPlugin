<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../plugins/generic/arn/classes/ArnSignature.inc.php';

final class ArnSignatureTest extends TestCase {

	// The example in pool-api.yaml, "Signing"
	const SECRET = 'whsec_test';
	const TS = '1763510400';
	const BODY = '{"id":"evt_1"}';
	const SIG = 'v1=623b1a665ae9eea734b4839f1faf7165a67404d4905ef0436c21b43d0f3d6603';

	public function testContractVector(): void {
		$this->assertSame(self::SIG, ArnSignature::sign(self::SECRET, self::TS, self::BODY));
		$this->assertTrue(ArnSignature::verify(self::SECRET, self::TS, self::BODY, self::SIG, (int) self::TS));
	}

	public function testWrongSecret(): void {
		$this->assertFalse(ArnSignature::verify('whsec_other', self::TS, self::BODY, self::SIG, (int) self::TS));
	}

	public function testChangedBody(): void {
		$this->assertFalse(ArnSignature::verify(self::SECRET, self::TS, '{"id":"evt_2"}', self::SIG, (int) self::TS));
	}

	public function testWithinWindow(): void {
		$this->assertTrue(ArnSignature::verify(self::SECRET, self::TS, self::BODY, self::SIG, (int) self::TS + 300));
		$this->assertTrue(ArnSignature::verify(self::SECRET, self::TS, self::BODY, self::SIG, (int) self::TS - 300));
	}

	public function testStaleTimestamp(): void {
		$this->assertFalse(ArnSignature::verify(self::SECRET, self::TS, self::BODY, self::SIG, (int) self::TS + 301));
		$this->assertFalse(ArnSignature::verify(self::SECRET, self::TS, self::BODY, self::SIG, (int) self::TS - 301));
	}

	public function testMissingOrMalformed(): void {
		$now = (int) self::TS;
		$this->assertFalse(ArnSignature::verify(null, self::TS, self::BODY, self::SIG, $now));
		$this->assertFalse(ArnSignature::verify('', self::TS, self::BODY, self::SIG, $now));
		$this->assertFalse(ArnSignature::verify(self::SECRET, null, self::BODY, self::SIG, $now));
		$this->assertFalse(ArnSignature::verify(self::SECRET, '17635104e0', self::BODY, self::SIG, $now));
		$this->assertFalse(ArnSignature::verify(self::SECRET, self::TS, self::BODY, null, $now));
		$this->assertFalse(ArnSignature::verify(self::SECRET, self::TS, self::BODY, substr(self::SIG, 3), $now));
	}
}
