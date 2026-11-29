<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 IntegerParameters: in the copy of a mail that mailparse reads, the first
 character of each Content-Type or Content-Disposition parameter name that is
 a whole number is x, and nothing else differs. The names are found where
 mailparse finds them (its tokenizer and parameter reader, in every form
 these take), and a mail without any is given back as it is. A mail with
 more of these headers, their lines and tokens than LIMIT is refused.
*/

namespace Tests\Unit\Helpers;

use App\Utils\IntegerParameters;
use PhpMimeMailParser\Exception as ParserException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\UnitTestCase;

final class IntegerParametersTest extends UnitTestCase
{
	/**
	 * Mails with a ^ before each name to hide (no ^ is part of a mail)
	 * @return array<string, array{string}>
	 */
	public static function hidden(): array {
		return [
			'after another parameter' => ["Content-Type: text/plain; charset=utf-8; ^1=koi8-r\n"],
			'the first parameter' => ["Content-Type: text/plain; ^1=x\n"],
			'Content-Disposition' => ["Content-Disposition: attachment; filename=\"a.txt\"; ^1=\"b.txt\"\n"],
			'zero' => ["Content-Type: a/b; ^0=x\n"],
			'many digits' => ["Content-Type: a/b; ^42=x; ^1234567890=y\n"],
			'past the largest integer' => ["Content-Type: a/b; ^9223372036854775808=x\n"],
			'negative' => ["Content-Type: a/b; ^-5=x\n"],
			'leading zeros, minus zero' => ["Content-Type: a/b; ^007=x; ^-0=y\n"],
			'RFC 2231 names' => ["Content-Type: a/b; ^1*0=a; ^1*1=b; ^2*=c; ^3*0*=d; ^-4*x=e\n"],
			'a quoted name' => ["Content-Type: a/b; \"^1\"=x; \"^-2\"=y; \"^3*a b\"=z\n"],
			'no space after the semicolon' => ["Content-Type: a/b;^1=x;^2=y\n"],
			'space around the equals sign' => ["Content-Type: a/b; ^1 = x; ^2\t=\ty\n"],
			'a comment before the equals sign' => ["Content-Type: a/b; ^1 (c) =x; ^2(a(b)c)(d)=y\n"],
			'an escaped parenthesis in the comment' => ["Content-Type: a/b; ^1 (a\\)b) =x; ^2 (\\() =y\n"],
			'a backslash at the end of a comment that is closed' => ["Content-Type: a/b; ^1 (a\\\\)=x\n"],
			'characters that are no token before the equals sign' => ["Content-Type: a/b; ^1 )> \\ =x\n"],
			'characters that are no token before the name' => ["Content-Type: a/b; ) > \\ ^1=x\n"],
			'several in a header' => ["Content-Type: a/b; ^1=a; b=c; ^2=d; e=f\n"],
			'after an empty parameter' => ["Content-Type: a/b;; ;^1=x\n"],
			'after a parameter without a value' => ["Content-Type: a/b; a; ^1=x; b=; ^2=y\n"],
			'without a value' => ["Content-Type: a/b; ^1=; ^2=\n"],
			'two equals signs' => ["Content-Type: a/b; ^1==x; ^2 = = y\n"],
			'after a quoted semicolon' => ["Content-Type: \"a;b\"; c=\"d;e\"; ^1=x\n"],
			'after a comment with a semicolon' => ["Content-Type: a/b (c;d); ^1=x\n"],
			'an 8-bit value' => ["Content-Type: a/b; ^1=\xE9\xE8\n"],
			'upper case' => ["CONTENT-TYPE: a/b; ^1=x\nCONTENT-DISPOSITION: inline; ^2=y\n"],
			'lower case' => ["content-type: a/b; ^1=x\ncontent-disposition: inline; ^2=y\n"],
			'space before the colon' => ["Content-Type : a/b; ^1=x\nContent-Disposition\t: inline; ^2=y\n"],
			'no space after the colon' => ["Content-Type:a/b;^1=x\n"],
			'no value' => ["Content-Type:;^1=x\nContent-Disposition: ; ^2=y\n"],
			'folded' => ["Content-Type: a/b;\n ^1=x;\n\t^2=y\n"],
			'folded, CRLF' => ["Content-Type: a/b;\r\n ^1=x;\r\n\t^2=y\r\n"],
			'the colon on the next line' => ["Content-Type\n : a/b; ^1=x\n"],
			'a line each' => ["Content-Type:\n a/b\n ;\n ^1\n =\n x\n"],
			'a folded line of spaces only' => ["Content-Type: a/b;\n \n\t\n ^1=x\n"],
			'a bare CR is space' => ["Content-Type: a/b;\r^1\r=\rx\n"],
			'no newline at the end' => ['Content-Type: a/b; ^1=x'],
			'CRLF' => ["Content-Type: a/b; ^1=x\r\nContent-Disposition: inline; ^2=y\r\n"],
			'both headers of several parts' => ["Content-Type: multipart/mixed; boundary=b; ^1=x\n\n--b\nContent-Type: text/plain; ^2=y\n"
				. "Content-Disposition: inline; ^3=z\n\nbody\n--b\nContent-Disposition: attachment; filename=a; ^4=b\n\nbody\n--b--\n"],
			'between other headers' => ["From: a@example.org\nContent-Type: a/b; ^1=x\nSubject: s\n"],
			'after a header that is folded' => ["Subject: a\n b\nContent-Type: a/b; ^1=x\n"],
			'a closing parenthesis before the header name, which is no token' => [")Content-Type: a/b; ^1=x\n"],
			'a closing bracket before the header name, which is no token' => [">Content-Type: a/b; ^1=x\n"],
			'a backslash and a space before the header name, which are no token' => ["\\ Content-Type: a/b; ^1=x\n"],
			'a folded line at the start of the mail' => [" Content-Type: a/b; ^1=x\n ; ^2=y\n"],
			// a part's headers start after the boundary: a folded line there is no more of the boundary's line
			'a folded line after a boundary' => ["Content-Type: multipart/mixed; boundary=b\n\n--b\n Content-Type: a/b; ^1=x\n"],
			'folded lines after a boundary' => ["Content-Type: multipart/mixed; boundary=b\n\n--b\n\tContent-Type: a/b;\n ^1=x;\n ^2=y\n"],
			'folded lines after a boundary, CRLF' => ["Content-Type: multipart/mixed; boundary=b\r\n\r\n--b\r\n Content-Type: a/b;\r\n ^1=x\r\n"],
			// whether a line of two minuses is a boundary is mailparse's to know: taken for one
			'a folded line after a line that starts as a boundary does' => ["--b\n Content-Type: a/b; ^1=x\n"],
			// an attached mail's headers start after the blank line
			'a folded line after a blank line' => ["Content-Type: message/rfc822\n\n Content-Type: a/b; ^1=x\n"],
			'a folded line after a blank line, CRLF' => ["Content-Type: message/rfc822\r\n\r\n Content-Type: a/b; ^1=x\r\n"],
			// the blank line is where the header starts, not the line before it
			'a folded line after a blank line after another header' => ["Content-Type: message/rfc822\nSubject: s\n\n Content-Type: a/b; ^1=x\n"],
			'a folded line after a blank line after another header, CRLF' => ["Content-Type: message/rfc822\r\nSubject: s\r\n\r\n Content-Type: a/b; ^1=x\r\n"],
			'in an open bracket' => ["Content-Type: a/b; a=<b; ^1=x>\n"],
			'after a second opening bracket, which is no token' => ["Content-Type: a/b; <a; <^1=x\n"],
			'after a closing bracket that closes none' => ["Content-Type: a/b; >^1=x\n"],
			'after brackets that are closed' => ["Content-Type: a/b; a=<b>; >^1=x; c=<>; >^2=y\n"],
			'up to a NUL' => ["Content-Type: a/b; ^1=x; \0 2=y\n"],
			'a NUL in the header before' => ["Subject: a\0b\nContent-Type: a/b; ^1=x\n"],
			// mailparse does not read it there; its copy changes all the same
			'in a body line' => ["Subject: s\n\nContent-Type: a/b; ^1=x\n"],
			'two headers on two lines, each once' => ["Content-Type: a/b; ^1=x\nContent-Type: c/d; ^2=y\n"],
		];
	}

	#[DataProvider('hidden')]
	public function testHidden(string $marked): void {
		$mail = str_replace('^', '', $marked);
		$expected = preg_replace('/\^./s', 'x', $marked);
		$this->assertNotSame($mail, $expected);

		$count = null;
		$this->assertSame($expected, IntegerParameters::hidden($mail, $count));
		$this->assertSame(substr_count($marked, '^'), $count);
	}

	/**
	 * Mails that mailparse reads no such name in
	 * @return array<string, array{string}>
	 */
	public static function untouched(): array {
		return [
			'nothing' => [''],
			'no such header' => ["From: a@example.org\nSubject: 1=2; 3=4\n\nbody 1=2\n"],
			'no parameters' => ["Content-Type: text/plain\nContent-Disposition: inline\n"],
			'ordinary parameters' => ["Content-Type: text/plain; charset=utf-8; format=flowed\nContent-Disposition: attachment; filename=\"a1.txt\"\n"],
			'a number as value' => ["Content-Type: a/b; a=1; b=\"2\"; c=-3\n"],
			'a number before the first semicolon' => ["Content-Type: 1=2\nContent-Disposition: 3 = 4\n"],
			'in a quoted value' => ["Content-Type: a/b; a=\"b; 1=c\"\n"],
			'in a comment' => ["Content-Type: a/b; a=b (; 1=c); (2=d)\n"],
			'in a comment within a comment' => ["Content-Type: a/b; a=b (c (d) ; 1=e)\n"],
			'after an escaped parenthesis in a comment' => ["Content-Type: a/b; a=b (c \\) ; 1=d)\n"],
			'after a quote that is not closed' => ["Content-Type: a/b; a=\"b; 1=c\n"],
			'after a comment that is not closed' => ["Content-Type: a/b; a=(b; 1=c\n"],
			'after a comment not closed by an escaped parenthesis' => ["Content-Type: a/b; a=(b\\); 1=c\n"],
			'after a NUL' => ["Content-Type: a/b\0; 1=x\n"],
			'letters and digits' => ["Content-Type: a/b; 1a=x; a1=y; 1e3=z; 0x1=w\n"],
			'a sign that is not a minus, two minuses, a minus alone' => ["Content-Type: a/b; +1=x; --1=y; -=z; 1-=w\n"],
			'a fraction' => ["Content-Type: a/b; 1.5=x\n"],
			'a backslash in the name' => ["Content-Type: a/b; \\1=x; 1\\=y\n"],
			'an apostrophe in the name' => ["Content-Type: a/b; 1'=x; '1'=y\n"],
			'the number after the star' => ["Content-Type: a/b; a*1=x; *1=y; a*=z\n"],
			'a quoted name that is more than a number' => ["Content-Type: a/b; \"1 \"=x; \" 1\"=y; \"1a\"=z; \"\"=w\n"],
			'no equals sign' => ["Content-Type: a/b; 1; 2 x; 3\n"],
			'another token before the equals sign' => ["Content-Type: a/b; 1 x=y; 2 \"q\"=z; 3:=w; 4 5=v\n"],
			'a word that starts with a backslash before the equals sign' => ["Content-Type: a/b; 1 \\a =x\n"],
			'not the first token of the parameter' => ["Content-Type: a/b; a 1=x; = 2=y; \"q\" 3=z\n"],
			'after a comment, which is then the name' => ["Content-Type: a/b; (c) 1=x\n"],
			'after an opening bracket, which is then the name' => ["Content-Type: a/b; <1=x; a=b>\n"],
			'after a closing bracket, which is then the name' => ["Content-Type: a/b; a=<b; >1=x\n"],
			'after empty brackets, which are then the name' => ["Content-Type: a/b; <>1=x\n"],
			'after empty brackets in an open bracket, which they do not close' => ["Content-Type: a/b; a=<b; <>; >1=x\n"],
			'another header' => ["Subject: a/b; 1=x\nContent-Transfer-Encoding: a; 2=y\nContent-ID: a; 3=z\n"],
			'a longer header name' => ["X-Content-Type: a/b; 1=x\nContent-Type-X: a/b; 2=y\nContent-Types: a/b; 3=z\nContent-Dispositions: a; 4=w\n"],
			'not the first word of the line' => ["X: Content-Type: a/b; 1=x\nsee Content-Disposition: a; 2=y\n"],
			'in a folded line of another header' => ["Subject: s\n Content-Type: a/b; 1=x\n\tContent-Disposition: a; 2=y\n"],
			'a header name with two minuses before it' => ["--Content-Type: a/b; 1=x\n"],
			'in a folded line of a header that starts with one minus' => ["-X: a\n Content-Type: a/b; 1=x\n"],
			'no colon' => ["Content-Type a/b; 1=x\nContent-Disposition; 2=y\n"],
			'another token before the colon' => ["Content-Type x: a/b; 1=x\nContent-Type (c): a/b; 2=y\n"],
			'a quoted header name' => ["\"Content-Type\": a/b; 1=x\n"],
			'a comment before the header name' => ["(c)Content-Type: a/b; 1=x\n"],
			'a bracket before the header name' => ["<Content-Type: a/b; 1=x\n"],
			'a backslash before the header name' => ["\\Content-Type: a/b; 1=x\n"],
			'the header name alone' => ["Content-Type\nContent-Disposition\n"],
			'the header names side by side' => ["Content-TypeContent-Disposition: a; 1=x\n"],
			'on the line after the header' => ["Content-Type: a/b;\n1=x\n"],
			'digits without a name to hide, folded' => ["Content-Type: a/b; a=1;\n b=2\nContent-Disposition: a; size=3\n"],
		];
	}

	#[DataProvider('untouched')]
	public function testUntouched(string $mail): void {
		$this->assertStringNotContainsString('^', $mail);
		$count = null;
		$this->assertSame($mail, IntegerParameters::hidden($mail, $count));
		$this->assertSame(0, $count);
	}

	// the count is the caller's to leave out
	public function testWithoutCount(): void {
		$this->assertSame("Content-Type: a/b; x=y\n", IntegerParameters::hidden("Content-Type: a/b; 1=y\n"));
	}

	// a count from a mail before does not add up
	public function testCountStartsOver(): void {
		$count = 7;
		IntegerParameters::hidden("Content-Type: a/b; 1=x; 2=y\n", $count);
		$this->assertSame(2, $count);
		IntegerParameters::hidden("Subject: s\n", $count);
		$this->assertSame(0, $count);
	}

	// a header of many folded lines, and many headers: each read once
	public function testLong(): void {
		$header = "Content-Type: a/b;\n" . str_repeat(" a=b;\n", 20000) . " 1=x\n";
		$count = null;
		$this->assertSame(substr($header, 0, -4) . "x=x\n", IntegerParameters::hidden($header, $count));
		$this->assertSame(1, $count);

		$mail = str_repeat("Content-Type: a/b; 1=x\nSubject: 2=y\n", 5000);
		$this->assertSame(str_repeat("Content-Type: a/b; x=x\nSubject: 2=y\n", 5000), IntegerParameters::hidden($mail, $count));
		$this->assertSame(5000, $count);
	}

	// a header of 6 tokens, 49,998 parameters of 4, 1 more token: with the header itself, LIMIT
	private static function atTheLimit(): string {
		return 'Content-Type: a/b;' . str_repeat(' p=v;', 49997) . " 1=v;;\n";
	}

	// what is read of the headers is counted: up to LIMIT a mail is read, and the last name is still found
	public function testAtTheLimit(): void {
		$mail = self::atTheLimit();
		$count = null;
		$this->assertSame(str_replace(' 1=v', ' x=v', $mail), IntegerParameters::hidden($mail, $count));
		$this->assertSame(1, $count);
	}

	/** @return array<string, array{string}> mails with one more than LIMIT to read */
	public static function pastTheLimit(): array {
		return [
			'one more token' => [substr(self::atTheLimit(), 0, -1) . ";\n"],
			'one more folded line' => [self::atTheLimit() . " \n"],
			'one more header, without a token' => [self::atTheLimit() . "\"Content-Type\n"],
			'headers alone, each a line without a token' => [str_repeat("\"Content-Type\n", 200001)],
			// the header, 100,001 lines back to its first, 99,998 on, and its one token read
			'folded lines before the header name, and after' => ["Subject: s\n" . str_repeat(" x\n", 100000) . " Content-Type\n" . str_repeat(" x\n", 99998)],
		];
	}

	// one more and the mail is refused: it would keep a request busy for seconds
	#[DataProvider('pastTheLimit')]
	public function testPastTheLimit(string $mail): void {
		$this->expectException(ParserException::class);
		$this->expectExceptionMessage('Too many Content-Type/Content-Disposition headers and parameters: more than 200000 headers, lines and tokens');
		IntegerParameters::hidden($mail);
	}

	/** @return array<string, array{string}> the same mails with one less: LIMIT to read */
	public static function justUnderTheLimit(): array {
		return [
			'headers alone, each a line without a token' => [str_repeat("\"Content-Type\n", 200000)],
			'folded lines before the header name, and after' => ["Subject: s\n" . str_repeat(" x\n", 100000) . " Content-Type\n" . str_repeat(" x\n", 99997)],
		];
	}

	#[DataProvider('justUnderTheLimit')]
	public function testJustUnderTheLimit(string $mail): void {
		$this->assertSame($mail, IntegerParameters::hidden($mail));
	}

	public function testNotice(): void {
		$this->assertSame(
			'2 Content-Type/Content-Disposition parameter(s) named with a number hidden from mailparse, which misreads them',
			IntegerParameters::notice(2)
		);
		$this->assertStringEndsWith(IntegerParameters::MISREAD, IntegerParameters::notice(1));
	}
}
