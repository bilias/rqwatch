<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 IntegerParameters reads headers as mailparse does: checked against the
 mailparse that is installed, with the mails of IntegerParametersTest.

 On any mailparse: a name the guard changed is a parameter name to mailparse
 too (it reports the parameter under the changed name).

 On a mailparse without the bug (none is released as of Nov 2026: skipped
 until then): mailparse reads a parameter named with a number in each mail
 the guard changes and in none it leaves alone, and in none after the guard.
 With the bug that cannot be seen without the misreading itself, or a crash.
*/

namespace Tests\Unit\Inventory;

use App\Inventory\MailParser;
use App\Utils\IntegerParameters;
use PhpMimeMailParser\Parser;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Tests\Unit\Helpers\IntegerParametersTest;
use Tests\Unit\UnitTestCase;

final class MailParserMailparseTest extends UnitTestCase
{
	// mails of IntegerParametersTest::hidden() where mailparse reads no header in the line the guard changes
	private const array NOT_A_HEADER = [
		// the line is in the body
		'in a body line',
		// no multipart names b as its boundary: the two lines are one header, named --b
		'a folded line after a line that starts as a boundary does',
	];

	// a parameter mailparse reads under a number, as it reports it (a negative one as a large number)
	private const string NUMBERED = '/^(?:content|disposition)--?[0-9]+$/D';

	// one the guard changed
	private const string CHANGED = '/^(?:content|disposition)-x[0-9]*$/D';

	/**
	 * The parameters mailparse reports for a mail, of all its parts, that match $pattern
	 * @param non-empty-string $pattern
	 * @return list<string> without the content- or disposition- before the name
	 */
	private static function parameters(Parser $parser, string $mail, string $pattern): array {
		/*
		 mailparse reads a header once the line after it arrives, and keeps a
		 Content-Disposition only in a mail that is MIME: the header section is
		 ended, and the mail read a second time as MIME (unless it starts with a
		 folded line, which would then be more of that header)
		*/
		$mail = (str_ends_with($mail, "\n") ? $mail : "{$mail}\n") . "\nbody\n";
		$mails = [$mail];
		if ($mail[0] !== ' ' && $mail[0] !== "\t") {
			$mails[] = "MIME-Version: 1.0\n{$mail}";
		}

		$names = [];
		foreach ($mails as $text) {
			/** @var array<array-key, mixed> $part */
			foreach ($parser->setText($text)->getParts() as $part) {
				foreach (array_keys($part) as $key) {
					if (preg_match($pattern, (string) $key) === 1) {
						$names[] = substr((string) $key, strcspn((string) $key, '-') + 1);
					}
				}
			}
		}
		sort($names);

		return array_values(array_unique($names));
	}

	private static function notAHeader(string $marked): bool {
		$mails = IntegerParametersTest::hidden();
		foreach (self::NOT_A_HEADER as $name) {
			if (($mails[$name][0] ?? null) === $marked) {
				return true;
			}
		}

		return false;
	}

	// mailparse files a parameter named with a number under its own name, not under the one before it
	private static function mailparseIsFixed(): bool {
		$parser = (new Parser())->setText("MIME-Version: 1.0\nContent-Type: text/plain; charset=utf-8; 1=koi8-r\n\nbody\n");
		/** @var array<array-key, array<array-key, mixed>> $parts by part id: 1 is the mail */
		$parts = $parser->getParts();

		return ($parts[1]['content-charset'] ?? null) === 'utf-8';
	}

	#[DataProviderExternal(IntegerParametersTest::class, 'hidden')]
	public function testChangedNamesAreParameterNames(string $marked): void {
		$mail = str_replace('^', '', $marked);

		// the names as changed: lower case, x for the first character, up to a '*' (RFC 2231)
		preg_match_all('/\^.([0-9]*)(\*?)/', $marked, $found, PREG_SET_ORDER);
		$expected = [];
		$continued = false;
		foreach ($found as [, $digits, $star]) {
			$continued = $continued || $star !== '';
			$expected[] = "x{$digits}";
		}
		sort($expected);
		$expected = array_values(array_unique($expected));
		$this->assertNotSame([], $expected);

		$reported = self::parameters(new MailParser(), $mail, self::CHANGED);
		if (self::notAHeader($marked)) {
			$this->assertSame([], $reported);
		} elseif ($continued) {
			// which of several continued parameters mailparse keeps differs between its versions: one of them
			$this->assertNotSame([], array_intersect($expected, $reported));
		} else {
			$this->assertSame($expected, $reported);
		}
	}

	public function testAgainstAFixedMailparse(): void {
		if (!self::mailparseIsFixed()) {
			$this->markTestSkipped('mailparse ' . (string) phpversion('mailparse') . ' misreads a parameter named with a number: what it reads cannot be compared');
		}

		foreach (IntegerParametersTest::untouched() as $name => [$mail]) {
			$this->assertSame([], self::parameters(new Parser(), $mail, self::NUMBERED), "left alone, and mailparse reads one: {$name}");
		}

		foreach (IntegerParametersTest::hidden() as $name => [$marked]) {
			$mail = str_replace('^', '', $marked);
			$read = self::parameters(new Parser(), $mail, self::NUMBERED);
			if (self::notAHeader($marked)) {
				$this->assertSame([], $read, "no header to mailparse: {$name}");
			} else {
				$this->assertNotSame([], $read, "changed, and mailparse reads none: {$name}");
			}
			$this->assertSame([], self::parameters(new Parser(), IntegerParameters::hidden($mail), self::NUMBERED), "read by mailparse after the guard: {$name}");
		}
	}
}
