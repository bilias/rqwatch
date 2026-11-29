<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Utils;

use PhpMimeMailParser\Exception as ParserException;

final class IntegerParameters
{
	// how notice() ends: ParserWarnings knows the line by it
	public const string MISREAD = 'hidden from mailparse, which misreads them';

	/*
	 What hidden() reads of a mail before it refuses it: its Content-Type and
	 Content-Disposition headers, their folded lines and their tokens, counted
	 together. A mail of 300 parts stays under 10,000; a mail made of such
	 headers alone would keep a request busy for seconds (about 10 s for
	 30 MB), and is no mail to read.
	*/
	public const int LIMIT = 200000;

	// skipped between tokens
	private const string SPACE = " \t\r\n";

	// what ends a word: the end, space, the characters that are tokens of their own, and what opens or closes another token
	private const string NOT_WORD = "\0 \t\r\n!%,./:;=?@[]\"()<>";

	// what names() waits for: the header's name, its ':', a parameter's name, its '=', the next ';'
	private const string KEY = 'key';
	private const string COLON = 'colon';
	private const string NAME = 'name';
	private const string EQUALS = 'equals';
	private const string SEMICOLON = 'semicolon';

	/**
	 * @param-out int $count the names changed
	 * @throws ParserException a mail with more of these headers, lines and tokens than LIMIT
	 */
	public static function hidden(string $mail, ?int &$count = null): string {
		$count = 0;
		$length = strlen($mail);
		$read = 0;

		// from one header to the next: where the last one looked at ends
		$done = 0;
		$found = [];
		while (preg_match('/content-(?:type|disposition)/i', $mail, $found, PREG_OFFSET_CAPTURE, $done) === 1) {
			$at = $found[0][1];

			// the header's lines: back to the one that does not start with a space or tab, on over those that do
			$start = self::lineStart($mail, $at);
			while ($start !== 0 && self::folded($mail[$start])) {
				self::count($read);
				$start = self::lineStart($mail, $start - 1);
			}
			$done = self::lineEnd($mail, $at, $length);
			while ($done < $length && self::folded($mail[$done])) {
				self::count($read);
				$done = self::lineEnd($mail, $done, $length);
			}

			/*
			 After a boundary line a part's headers begin: lines that start with
			 a space or tab there are a header of their own, not the boundary's
			 (which, starting with --, is never one of the two headers)
			*/
			if (substr_compare($mail, '--', $start, 2) === 0) {
				$start = self::lineEnd($mail, $start, $length);
			}

			self::count($read);
			foreach (self::names(substr($mail, $start, $done - $start), $read) as $offset) {
				$mail[$start + $offset] = 'x';
				$count++;
			}
		}

		return $mail;
	}

	// what a log says of a mail that held some
	public static function notice(int $count): string {
		return "{$count} Content-Type/Content-Disposition parameter(s) named with a number " . self::MISREAD;
	}

	// one more header, folded line or token read
	private static function count(int &$read): void {
		if (++$read > self::LIMIT) {
			throw new ParserException('Too many Content-Type/Content-Disposition headers and parameters: more than ' . self::LIMIT . ' headers, lines and tokens');
		}
	}

	private static function folded(string $character): bool {
		return $character === ' ' || $character === "\t";
	}

	// where the line holding $at starts
	private static function lineStart(string $mail, int $at): int {
		if ($at === 0) {
			return 0;
		}
		$newline = strrpos($mail, "\n", $at - 1 - strlen($mail));
		return $newline === false ? 0 : $newline + 1;
	}

	// where the line after the one holding $at starts
	private static function lineEnd(string $mail, int $at, int $length): int {
		$newline = strpos($mail, "\n", $at);
		return $newline === false ? $length : $newline + 1;
	}

	/**
	 * Where, in a Content-Type or Content-Disposition header (its lines as
	 * they are in the mail), the names that are whole numbers start; nothing
	 * for another header, or for what mailparse takes for none
	 * @param int $read what was read of the mail so far, counted on
	 * @return \Generator<int, int>
	 */
	private static function names(string $header, int &$read): \Generator {
		// mailparse reads a header as a C string
		$nul = strpos($header, "\0");
		if ($nul !== false) {
			$header = substr($header, 0, $nul);
		}

		$expect = self::KEY;
		$numbered = null;
		foreach (self::tokens($header) as $at => [$kind, $text]) {
			self::count($read);
			if ($expect === self::KEY) {
				// the header's name: a word, and one of the two
				$key = $kind === '' ? strtolower($text) : '';
				if ($key !== 'content-type' && $key !== 'content-disposition') {
					return;
				}
				$expect = self::COLON;
			} elseif ($expect === self::COLON) {
				if ($kind !== ':') {
					return;
				}

				// the parameters follow the first ';', each up to the next one
				$expect = self::SEMICOLON;
			} elseif ($expect === self::NAME) {
				/*
				 A parameter's first token is its name: digits, with or without a
				 minus; of name*0, name*1*, name* what is before the '*' is the name
				*/
				if ($kind !== ';') {
					$numbered = preg_match('/^-?[0-9]+(?:\*|\z)/', $text) === 1 ? $at : null;
					$expect = self::EQUALS;
				}
			} elseif ($expect !== self::EQUALS || $kind !== '(') {
				// it is a parameter when a '=' follows the name, comments between them aside
				if ($expect === self::EQUALS && $kind === '=' && $numbered !== null) {
					yield $numbered;
				}
				$expect = $kind === ';' ? self::NAME : self::SEMICOLON;
			}
		}
	}

	/**
	 * mailparse's tokens of a header: for each its kind ('' a word, '"' a
	 * quoted string, '(' a comment, else the character it is) and, of a word
	 * or quoted string, its text; these two come at the offset where their
	 * text starts, the others at no offset that means anything
	 * @return \Generator<int, array{string, string}>
	 */
	private static function tokens(string $header): \Generator {
		$length = strlen($header);
		$inBracket = false;
		$at = 0;

		while ($at < $length) {
			$character = $header[$at];

			// a word; a backslash that no word character follows is no token
			$word = strcspn($header, self::NOT_WORD, $at);
			if ($word > 0) {
				if ($word > 1 || $character !== '\\') {
					yield $at => ['', substr($header, $at, $word)];
				}
				$at += $word;
				continue;
			}

			$space = strspn($header, self::SPACE, $at);
			if ($space > 0) {
				$at += $space;
				continue;
			}

			if ($character === '"') {
				// not closed: mailparse's last token, which nothing follows
				$close = strpos($header, '"', $at + 1);
				if ($close === false) {
					return;
				}
				yield $at + 1 => ['"', substr($header, $at + 1, $close - $at - 1)];
				$at = $close;
			} elseif ($character === '(') {
				// not closed: the same
				$close = self::commentEnd($header, $at, $length);
				if ($close === null) {
					return;
				}
				yield ['(', ''];
				$at = $close;
			} elseif (substr($header, $at, 2) === '<>') {
				// three tokens, the middle one an empty word; no bracket is opened
				yield ['<', ''];
				yield ['', ''];
				yield ['>', ''];
				$at++;
			} elseif ($character === '<') {
				// a token only when no '<' is open
				if (!$inBracket) {
					$inBracket = true;
					yield ['<', ''];
				}
			} elseif ($character === '>') {
				// a token only when it closes a '<'
				if ($inBracket) {
					$inBracket = false;
					yield ['>', ''];
				}
			} elseif ($character !== ')') {
				// the rest are tokens of their own: ! % , . / : ; = ? @ [ ]
				yield [$character, ''];
			}

			// past the token's last character, or one that is no token: a ')'
			$at++;
		}
	}

	// the ')' that closes the comment opened at $at: comments nest, a backslash takes the next character with it
	private static function commentEnd(string $header, int $at, int $length): ?int {
		$depth = 0;
		for (; $at < $length; $at++) {
			$character = $header[$at];
			if ($character === '(') {
				$depth++;
			} elseif ($character === ')') {
				$depth--;
				if ($depth === 0) {
					return $at;
				}
			} elseif ($character === '\\') {
				$at++;
			}
		}

		return null;
	}
}
