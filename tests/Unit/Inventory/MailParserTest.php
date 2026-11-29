<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 MailParser: a Content-Type or Content-Disposition parameter named with a
 number does not replace the parameter before it (mailparse 3.0.0 to 3.2.1
 files its value there) nor crash PHP: the file name, charset and boundary
 are the ones mail clients read, with real mailparse, in every form such a
 parameter takes. The headers, bodies and attachments are the mail's own
 bytes, also where a body line looks like such a header; a stored mail is
 read from its file as before unless it has such a parameter or does not
 end with a newline, and its file is never written to.
*/

namespace Tests\Unit\Inventory;

use App\Inventory\MailParser;
use App\Utils\IntegerParameters;
use LogicException;
use PhpMimeMailParser\Exception as ParserException;
use Tests\Unit\UnitTestCase;

final class MailParserTest extends UnitTestCase
{
	// a text part and an attachment, each with a parameter named 1 after the real ones
	private const string MAIL = "From: a@example.org\nSubject: s\nMIME-Version: 1.0\nContent-Type: multipart/mixed; boundary=\"b\"\n\n"
		. "--b\nContent-Type: text/plain; charset=utf-8; 1=koi8-r\n\nthe text\n"
		. "--b\nContent-Type: text/plain; name=\"original.txt\"; 1=\"injected.txt\"\n"
		. "Content-Disposition: attachment; filename=\"original.txt\"; 1=\"injected.txt\"\n\nattached\n--b--\n";

	// the same without those parameters
	private const string PLAIN = "From: a@example.org\nSubject: s\nMIME-Version: 1.0\nContent-Type: multipart/mixed; boundary=\"b\"\n\n"
		. "--b\nContent-Type: text/plain; charset=utf-8\n\nthe text\n"
		. "--b\nContent-Type: text/plain; name=\"original.txt\"\n"
		. "Content-Disposition: attachment; filename=\"original.txt\"\n\nattached\n--b--\n";

	/**
	 * A part as mailparse gives it
	 * @return array<array-key, mixed>
	 */
	private static function part(MailParser $parser, string $id): array {
		/** @var array<string, array<array-key, mixed>> $parts */
		$parts = $parser->getParts();
		return $parts[$id] ?? [];
	}

	/** @return list<string> */
	private static function filenames(MailParser $parser): array {
		$names = [];
		foreach ($parser->getAttachments() as $attachment) {
			$names[] = $attachment->getFilename();
		}
		return $names;
	}

	public function testParametersBeforeAreKept(): void {
		$parser = new MailParser();
		$this->assertSame($parser, $parser->setText(self::MAIL));
		$this->assertSame(3, $parser->hiddenParameters());

		$this->assertSame(['original.txt'], self::filenames($parser));
		$text = self::part($parser, '1.1');
		$this->assertSame(['utf-8', 'utf-8'], [$text['charset'] ?? null, $text['content-charset'] ?? null]);
		$attached = self::part($parser, '1.2');
		$this->assertSame(['original.txt', 'original.txt'], [$attached['content-name'] ?? null, $attached['disposition-filename'] ?? null]);

		// the value mailparse was kept from misfiling: under the name it was shown
		$this->assertSame(['koi8-r', 'injected.txt', 'injected.txt'], [$text['content-x'] ?? null, $attached['content-x'] ?? null, $attached['disposition-x'] ?? null]);
	}

	// as the first parameter mailparse files it under a name left in memory, or crashes PHP
	public function testFirstParameter(): void {
		$parser = (new MailParser())->setText("Subject: s\nMIME-Version: 1.0\nContent-Type: text/plain; 1=x; charset=utf-8\n\nbody\n");
		$this->assertSame(1, $parser->hiddenParameters());
		$part = self::part($parser, '1');
		$this->assertSame(['x', 'utf-8'], [$part['content-x'] ?? null, $part['content-charset'] ?? null]);
		$this->assertSame("body\n", $parser->getMessageBody('text'));
	}

	// RFC 2231 forms of the name (1*0, 1*1) after the real file name
	public function testContinuedName(): void {
		$parser = (new MailParser())->setText("MIME-Version: 1.0\nContent-Type: application/octet-stream\n"
			. "Content-Disposition: attachment; filename=\"original.txt\"; 1*0=\"inj\"; 1*1=\"ected.txt\"\n\nattached\n");
		$this->assertSame(2, $parser->hiddenParameters());
		$this->assertSame(['original.txt'], self::filenames($parser));
	}

	// the boundary too: a part after it is still found
	public function testBoundary(): void {
		$parser = (new MailParser())->setText("MIME-Version: 1.0\nContent-Type: multipart/mixed; boundary=b; 1=c\n\n"
			. "--b\nContent-Type: text/plain\n\nthe text\n--b\nContent-Type: text/plain\nContent-Disposition: attachment; filename=a.txt\n\nattached\n--b--\n");
		$this->assertSame(1, $parser->hiddenParameters());
		$this->assertSame('b', self::part($parser, '1')['content-boundary'] ?? null);
		$this->assertSame(['a.txt'], self::filenames($parser));
		$this->assertSame('the text', $parser->getMessageBody('text'));
	}

	// headers, bodies and attachments are the mail's own bytes
	public function testContentIsTheMails(): void {
		$line = 'Content-Disposition: attachment; filename="a.txt"; 1="b.txt"';
		$mail = "Subject: s\nMIME-Version: 1.0\nContent-Type: multipart/mixed; boundary=b; 1=c\n\n"
			. "--b\nContent-Type: text/plain; 2=d\n\n{$line}\n"
			. "--b\nContent-Type: text/plain; 3=e\nContent-Disposition: attachment; filename=a.txt; 4=f\n\n{$line}\n--b--\n";
		$parser = (new MailParser())->setText($mail);

		// the lines in the bodies are looked at too: they change in what mailparse reads, and nowhere else
		$this->assertSame(6, $parser->hiddenParameters());
		$this->assertSame($mail, $parser->getData());
		$this->assertSame($line, $parser->getMessageBody('text'));
		$attachments = $parser->getAttachments();
		$this->assertCount(1, $attachments);
		$this->assertSame(['a.txt', $line], [$attachments[0]->getFilename(), $attachments[0]->getContent()]);
		$this->assertSame("Subject: s\nMIME-Version: 1.0\nContent-Type: multipart/mixed; boundary=b; 1=c\n\n", $parser->getHeadersRaw());
		$this->assertSame('s', $parser->getHeader('subject'));
	}

	// a text without a newline at its end is given one by the vendor: the mail kept is the text with it
	public function testNoNewlineAtTheEnd(): void {
		$mail = "Subject: s\nMIME-Version: 1.0\nContent-Type: text/plain; charset=utf-8; 1=koi8-r\n\nbody; 1=2";
		$parser = (new MailParser())->setText($mail);
		$this->assertSame(1, $parser->hiddenParameters());
		$this->assertSame($mail . PHP_EOL, $parser->getData());
		$this->assertSame('body; 1=2' . PHP_EOL, $parser->getMessageBody('text'));
		$this->assertSame('utf-8', self::part($parser, '1')['content-charset'] ?? null);

		$parser = (new MailParser())->setText("Subject: s\n\nbody");
		$this->assertSame("Subject: s\n\nbody" . PHP_EOL, $parser->getData());
	}

	public function testNothingToHide(): void {
		$parser = (new MailParser())->setText(self::PLAIN);
		$this->assertSame(0, $parser->hiddenParameters());
		$this->assertSame(self::PLAIN, $parser->getData());
		$this->assertSame(['original.txt'], self::filenames($parser));
		$this->assertSame("the text", $parser->getMessageBody('text'));
		$this->assertArrayNotHasKey('content-x', self::part($parser, '1.1'));
	}

	// the count is of the mail last read
	public function testCountOfTheLastMail(): void {
		$parser = new MailParser();
		$this->assertSame(0, $parser->hiddenParameters());
		$parser->setText(self::MAIL);
		$this->assertSame(3, $parser->hiddenParameters());
		$parser->setText(self::PLAIN);
		$this->assertSame(0, $parser->hiddenParameters());

		$parser->setText(self::MAIL);
		$file = self::file(self::PLAIN);
		try {
			$parser->setPath($file);
		} finally {
			unlink($file);
		}
		$this->assertSame(0, $parser->hiddenParameters());
	}

	// an empty text is refused as the vendor refuses it
	public function testEmptyText(): void {
		$this->expectException(ParserException::class);
		$this->expectExceptionMessage('You must not call MimeMailParser::setText with an empty string parameter');
		(new MailParser())->setText('');
	}

	// a stored mail without such a parameter: read from its file by the vendor, as before
	public function testFile(): void {
		$file = self::file(self::PLAIN);
		try {
			$parser = new MailParser();
			$this->assertSame($parser, $parser->setPath($file));
			$this->assertSame(0, $parser->hiddenParameters());
			$this->assertIsResource($parser->getStream());
			$this->assertSame(['original.txt'], self::filenames($parser));
			$this->assertSame('the text', $parser->getMessageBody('text'));
		} finally {
			unlink($file);
		}
	}

	// one with such a parameter: read as text, and the file is not written to (the vendor ends a file it reads with a newline)
	public function testFileWithHiddenParameters(): void {
		$mail = substr(self::MAIL, 0, -1);
		$file = self::file($mail);
		try {
			$parser = new MailParser();
			$this->assertSame($parser, $parser->setPath($file));
			$this->assertSame($mail, file_get_contents($file));
		} finally {
			unlink($file);
		}
		$this->assertSame(3, $parser->hiddenParameters());
		$this->assertSame($mail . PHP_EOL, $parser->getData());
		$this->assertSame(['original.txt'], self::filenames($parser));
		$this->assertSame('the text', $parser->getMessageBody('text'));
		$attachments = $parser->getAttachments();
		$this->assertSame('attached', ($attachments[0] ?? null)?->getContent());
	}

	/*
	 A stored mail that does not end with a newline: the vendor would add one
	 to the file. Read as text, where the newline is added in memory, and the
	 file is as it was.
	*/
	public function testFileWithoutNewlineAtTheEnd(): void {
		$mail = substr(self::PLAIN, 0, -1);
		$file = self::file($mail);
		try {
			$parser = new MailParser();
			$this->assertSame($parser, $parser->setPath($file));
			$this->assertSame($mail, file_get_contents($file));
		} finally {
			unlink($file);
		}
		$this->assertSame(0, $parser->hiddenParameters());
		$this->assertSame($mail . PHP_EOL, $parser->getData());
		$this->assertSame(['original.txt'], self::filenames($parser));
		$this->assertSame('the text', $parser->getMessageBody('text'));
	}

	// an empty file is no mail: refused as an empty text is, and left empty
	public function testEmptyFile(): void {
		$file = self::file('');
		try {
			(new MailParser())->setPath($file);
			$this->fail('no exception');
		} catch (ParserException $e) {
			$this->assertSame('You must not call MimeMailParser::setText with an empty string parameter', $e->getMessage());
			$this->assertSame('', file_get_contents($file));
		} finally {
			unlink($file);
		}
	}

	// a file that is not there is the vendor's to report, with mailparse's warning only
	public function testNoFile(): void {
		/** @var list<string> $warnings */
		$warnings = [];
		set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
			$warnings[] = $message;
			return true;
		});
		try {
			(new MailParser())->setPath(sys_get_temp_dir() . '/rqwatch-no-such-mail-' . bin2hex(random_bytes(4)));
			$this->fail('no exception');
		} catch (ParserException $e) {
			$this->assertSame('MIME message cannot be parsed', $e->getMessage());
		} finally {
			restore_error_handler();
		}
		$this->assertCount(1, $warnings);
		$this->assertStringStartsWith('mailparse_msg_parse_file(', implode("\n", $warnings));
	}

	// more Content-Type/Content-Disposition headers than the guard reads of a mail (a line each, without a token)
	private static function tooManyHeaders(): string {
		return "Subject: s\n" . str_repeat("\"Content-Type\n", IntegerParameters::LIMIT + 1) . "\nbody\n";
	}

	// such a mail is refused: as text
	public function testTooManyHeaders(): void {
		$this->expectException(ParserException::class);
		$this->expectExceptionMessage('Too many Content-Type/Content-Disposition headers and parameters');
		(new MailParser())->setText(self::tooManyHeaders());
	}

	// and from its file
	public function testTooManyHeadersInAFile(): void {
		$file = self::file(self::tooManyHeaders());
		try {
			(new MailParser())->setPath($file);
			$this->fail('no exception');
		} catch (ParserException $e) {
			$this->assertStringStartsWith('Too many Content-Type/Content-Disposition headers and parameters', $e->getMessage());
		} finally {
			unlink($file);
		}
	}

	// a stream would go to mailparse as it is
	public function testNoStream(): void {
		$stream = fopen('php://memory', 'r+');
		$this->assertIsResource($stream);
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('MailParser reads a mail with setText() or setPath()');
		(new MailParser())->setStream($stream);
	}

	/*
	 Mails made at random from the forms a parameter named with a number takes
	 (quoted or not, signed, spaced, folded, with comments) around the real
	 parameters of a text part and an attachment: mailparse itself must give
	 the real charset, name and file name for each. The same mails on every
	 run: pick() counts on from a fixed number.
	*/
	public function testEveryForm(): void {
		$random = 20261129;

		$hiddenTotal = 0;
		for ($i = 0; $i < 400; $i++) {
			$eol = self::pick($random, ["\n", "\r\n"]);
			$mail = "Subject: s{$eol}MIME-Version: 1.0{$eol}Content-Type: multipart/mixed" . self::several($random) . '; boundary="b"' . self::several($random) . $eol . $eol
				. "--b{$eol}Content-Type: text/plain" . self::several($random) . '; charset=utf-8' . self::several($random) . "{$eol}{$eol}the text{$eol}"
				. "--b{$eol}Content-Type: application/octet-stream" . self::several($random) . '; name="original.txt"' . self::several($random) . $eol
				. 'Content-Disposition: attachment' . self::several($random) . '; filename="original.txt"' . self::several($random) . "{$eol}{$eol}attached{$eol}--b--{$eol}";

			$parser = (new MailParser())->setText($mail);
			$hiddenTotal += $parser->hiddenParameters();
			$text = self::part($parser, '1.1');
			$attached = self::part($parser, '1.2');
			$this->assertSame(
				['b', 'utf-8', 'utf-8', 'original.txt', 'original.txt', ['original.txt'], 'the text', $mail],
				[
					self::part($parser, '1')['content-boundary'] ?? null, $text['charset'] ?? null, $text['content-charset'] ?? null,
					$attached['content-name'] ?? null, $attached['disposition-filename'] ?? null, self::filenames($parser),
					$parser->getMessageBody('text'), $parser->getData(),
				],
				"mail {$i}: " . addcslashes($mail, "\0..\37")
			);
		}

		// such parameters were there, in most of the mails
		$this->assertGreaterThan(2000, $hiddenTotal);
	}

	/**
	 * One of $from, the next of a fixed series ($state moves on)
	 * @param non-empty-list<string> $from
	 */
	private static function pick(int &$state, array $from): string {
		$state = ($state * 1103515245 + 12345) % 2147483648;
		return $from[intdiv($state, 65536) % count($from)];
	}

	// up to two parameters named with a number, each in one of the forms mailparse reads as one
	private static function several(int &$random): string {
		$parameters = '';
		for ($i = (int) self::pick($random, ['0', '1', '2']); $i > 0; $i--) {
			$name = self::pick($random, ['1', '0', '2', '42', '-5', '007', '9223372036854775807', '18446744073709551616']);
			if (self::pick($random, ['', '', '"']) !== '') {
				$name = "\"{$name}\"";
			}
			$spaces = ['', '', '', ' ', "\t", "\r\n ", "\n\t", ' (c) ', '(a(b)c)', ' ) ', '>'];
			$value = self::pick($random, ['injected.txt', '"injected.txt"', 'koi8-r', '"x; y=z"', '']);
			$parameters .= ';' . self::pick($random, $spaces) . $name . self::pick($random, $spaces) . '=' . self::pick($random, $spaces)
				. $value . self::pick($random, ['', '', ' ', "\r\n "]);
		}
		return $parameters;
	}

	private static function file(string $mail): string {
		$file = sys_get_temp_dir() . '/rqwatch-mp-' . bin2hex(random_bytes(6));
		file_put_contents($file, $mail);
		return $file;
	}
}
