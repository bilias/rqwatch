<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Utils;

use Closure;

use Psr\Log\LogLevel;

/*
 The warnings and notices the mail parsers raise on a sender's malformed mail
 and go on from, kept for the caller to log with the mail's qid instead of
 going to PHP's error log unattributed: mailparse past 300 parts or past its
 nesting depth (3.2.1), php-mime-mail-parser's iconv() on an encoded word with a
 byte its charset lacks. Run only the parser calls through run(): a warning
 from rqwatch's own code is caught too. What MailParser kept mailparse from
 misreading is added to them.
*/
final class ParserWarnings
{
	// how the message of a mail the parser refused starts
	private const string REFUSED = 'mail refused: ';

	/** @var list<string> */
	private array $messages = [];

	/**
	 * @template T
	 * @param Closure(): T $call
	 * @return T
	 */
	public function run(Closure $call): mixed {
		set_error_handler(function (int $errno, string $errstr): bool {
			$this->messages[] = $errstr;
			return true;
		}, E_WARNING | E_NOTICE);
		try {
			return $call();
		} finally {
			restore_error_handler();
		}
	}

	// what Rqwatch itself has to say of a mail's parsing, logged with the rest
	public function add(string $message): void {
		$this->messages[] = $message;
	}

	// the parser refused the mail: nothing was read of it
	public function refused(string $why): void {
		$this->messages[] = self::REFUSED . $why;
	}

	/** @return list<string> each message once, in the order first raised */
	public function all(): array {
		return array_values(array_unique($this->messages));
	}

	/*
	 mailparse stopped reading the mail: the parts after the 300th, or below
	 its nesting depth, attachments included, are not in what it returns
	*/
	public function partsCutOff(): bool {
		foreach ($this->messages as $message) {
			if (self::stoppedReading($message)) {
				return true;
			}
		}
		return false;
	}

	/*
	 The level to log a message at: a warning when mailparse stopped reading (part
	 of the mail was not read), was kept from misreading a parameter (no mailer
	 names one with a number) or the mail was refused, info for the rest (a
	 header or body its sender encoded badly). Never debug: all must reach a
	 log that is kept at INFO.
	*/
	public static function level(string $message): string {
		return self::stoppedReading($message) || str_ends_with($message, IntegerParameters::MISREAD) || str_starts_with($message, self::REFUSED)
			? LogLevel::WARNING : LogLevel::INFO;
	}

	private static function stoppedReading(string $message): bool {
		return str_ends_with($message, 'MIME message too complex')
			|| str_ends_with($message, 'MIME message too deeply nested');
	}
}
