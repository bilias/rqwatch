<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 ParserWarnings: the mail parsers' warnings and notices kept, each once, in
 place of PHP's error log; mailparse stopping past 300 parts or past its
 nesting depth told apart; the error handler before it back afterwards,
 also when the call throws. What Rqwatch adds of its own is kept with them,
 the parameters hidden from mailparse as a warning.
*/

namespace Tests\Unit\Helpers;

use App\Utils\IntegerParameters;
use App\Utils\ParserWarnings;
use ArrayObject;
use PhpMimeMailParser\Parser;
use RuntimeException;
use Tests\Unit\UnitTestCase;

final class ParserWarningsTest extends UnitTestCase
{
	private const string COMPLEX = 'mailparse_msg_parse(): MIME message too complex';
	private const string ICONV = 'iconv(): Detected an illegal character in input string';

	// a text part 301 times: mailparse reads 300 and warns
	public static function tooManyParts(string $last = ''): string {
		return "Subject: x\nContent-Type: multipart/mixed; boundary=\"b\"\n\n"
			. str_repeat("--b\nContent-Type: text/plain\n\nx\n", 301) . $last . "--b--\n";
	}

	// an encoded word in IBM857 with a byte IBM857 lacks: the MIME parser's iconv() notices
	private static function iconvNotice(): Parser {
		$parser = (new Parser())->setText("Subject: =?857?B?1Q==?=\n\nx\n");
		$parser->getHeader('subject');
		return $parser;
	}

	// a parser call that throws, typed as one that may return
	private static function parserFails(bool $fails): int {
		if ($fails) {
			throw new RuntimeException('parser failed');
		}
		return 0;
	}

	public function testNothingToReport(): void {
		$warnings = new ParserWarnings();
		$value = bin2hex(random_bytes(4));
		$this->assertSame($value, $warnings->run(fn (): string => $value));
		$this->assertSame([], $warnings->all());
		$this->assertFalse($warnings->partsCutOff());
	}

	public function testTooManyParts(): void {
		$warnings = new ParserWarnings();
		$parser = $warnings->run(fn (): Parser => (new Parser())->setText(self::tooManyParts()));
		$this->assertCount(301, $parser->getParts());
		$this->assertSame([self::COMPLEX], $warnings->all());
		$this->assertTrue($warnings->partsCutOff());
	}

	// mailparse 3.2.1 stops past its nesting depth too (3.2.0 and older read on)
	public function testTooDeep(): void {
		if (version_compare((string) phpversion('mailparse'), '3.2.1', '<')) {
			$this->markTestSkipped('mailparse ' . (string) phpversion('mailparse') . ' has no nesting limit');
		}
		$mail = '';
		for ($i = 0; $i < 50; $i++) {
			$mail .= "Content-Type: multipart/mixed; boundary=\"b{$i}\"\n\n--b{$i}\n";
		}
		$warnings = new ParserWarnings();
		$warnings->run(fn (): Parser => (new Parser())->setText($mail . "Content-Type: text/plain\n\nx\n"));
		$this->assertSame(['mailparse_msg_parse(): MIME message too deeply nested'], $warnings->all());
		$this->assertTrue($warnings->partsCutOff());
	}

	// the parser stopping is logged as a warning, the rest as info: never at debug, which a log kept at INFO drops
	public function testLevel(): void {
		$this->assertSame('warning', ParserWarnings::level(self::COMPLEX));
		$this->assertSame('warning', ParserWarnings::level('mailparse_msg_parse_file(): MIME message too deeply nested'));
		$this->assertSame('info', ParserWarnings::level(self::ICONV));
		// only at the end of the message, where mailparse writes it
		$this->assertSame('info', ParserWarnings::level('MIME message too complex for iconv()'));
	}

	// a notice is kept too, and is no sign of parts cut off
	public function testNotice(): void {
		$warnings = new ParserWarnings();
		$warnings->run(self::iconvNotice(...));
		$this->assertSame([self::ICONV], $warnings->all());
		$this->assertFalse($warnings->partsCutOff());
	}

	public function testEachOnceInOrder(): void {
		$warnings = new ParserWarnings();
		$warnings->run(fn (): Parser => (new Parser())->setText(self::tooManyParts()));
		$warnings->run(fn (): Parser => (new Parser())->setText(self::tooManyParts()));
		$warnings->run(self::iconvNotice(...));
		$this->assertSame([self::COMPLEX, self::ICONV], $warnings->all());
	}

	// what Rqwatch itself adds is kept with the parsers' own, once, in order, and is no sign of parts cut off
	public function testAdded(): void {
		$warnings = new ParserWarnings();
		$warnings->run(self::iconvNotice(...));
		$warnings->add(IntegerParameters::notice(2));
		$warnings->add(IntegerParameters::notice(2));
		$warnings->add('another');
		$this->assertSame([self::ICONV, IntegerParameters::notice(2), 'another'], $warnings->all());
		$this->assertFalse($warnings->partsCutOff());
	}

	// a parameter mailparse was kept from misreading is logged as a warning: no mailer writes one
	public function testLevelOfHiddenParameters(): void {
		$this->assertSame('warning', ParserWarnings::level(IntegerParameters::notice(1)));
		$this->assertSame('warning', ParserWarnings::level(IntegerParameters::notice(12)));
		// only at the end of the message
		$this->assertSame('info', ParserWarnings::level(IntegerParameters::MISREAD . ' or not'));
	}

	// a mail the parser refused: kept with the rest, and logged as a warning
	public function testRefused(): void {
		$warnings = new ParserWarnings();
		$warnings->refused('too long');
		$this->assertSame(['mail refused: too long'], $warnings->all());
		$this->assertSame('warning', ParserWarnings::level('mail refused: too long'));
		$this->assertFalse($warnings->partsCutOff());
		// only at the start of the message
		$this->assertSame('info', ParserWarnings::level('the mail refused: too long'));
	}

	// the handler before it gets what is raised after, also when the call threw
	public function testHandlerRestored(): void {
		/** @var ArrayObject<int, string> $seen */
		$seen = new ArrayObject();
		set_error_handler(function (int $errno, string $errstr) use ($seen): bool {
			$seen[] = $errstr;
			return true;
		});
		try {
			$warnings = new ParserWarnings();
			$warnings->run(self::iconvNotice(...));
			try {
				$warnings->run(fn (): int => self::parserFails(true));
				$this->fail('the exception was lost');
			} catch (RuntimeException $e) {
				$this->assertSame('parser failed', $e->getMessage());
			}
			$this->assertSame([], $seen->getArrayCopy());
			self::iconvNotice();
			$this->assertSame([self::ICONV], $seen->getArrayCopy());
		} finally {
			restore_error_handler();
		}
	}
}
