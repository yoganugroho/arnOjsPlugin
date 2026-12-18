<?php

use PHPUnit\Framework\TestCase;

/**
 * OJS 3.3 reads locale/en_US and locale/id_ID; OJS 3.4 and 3.5 read locale/en
 * and locale/id. Each pair must say the same thing, apart from the header.
 */
final class ArnLocaleTest extends TestCase {

	private const LOCALE = __DIR__ . '/../plugins/generic/arn/locale/';

	public function pairs(): array {
		return [['en_US', 'en'], ['id_ID', 'id']];
	}

	/** @dataProvider pairs */
	public function testSameMessages(string $legacy, string $current): void {
		$this->assertSame(
			$this->messages(self::LOCALE . $legacy . '/locale.po'),
			$this->messages(self::LOCALE . $current . '/locale.po')
		);
	}

	public function testSameKeysInEveryLanguage(): void {
		$this->assertSame(
			array_keys($this->messages(self::LOCALE . 'en/locale.po')),
			array_keys($this->messages(self::LOCALE . 'id/locale.po'))
		);
	}

	/** msgid => msgstr, without the header entry. */
	private function messages(string $file): array {
		preg_match_all('/^msgid "(.+)"\nmsgstr "(.*)"$/m', (string) file_get_contents($file), $m);
		$this->assertNotEmpty($m[1], $file);
		return array_combine($m[1], $m[2]);
	}
}
