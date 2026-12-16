<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Core\Logging;

/*
 Keeps secrets out of the log, whatever the code that logs was given: every
 line of both loggers passes redact() (SafeLineFormatter), message, context
 and exception text alike.

 Replaced with [redacted]:
 - the secrets of .env, by value: the value of every key with PASS or SECRET
	in its name, and the password inside every key with DSN in its name. Each
	also as it reads in a URL and in JSON, which is how a request URL, an
	exception message or a line's context carries it.
 - by shape, whatever the value: the password of a URL
	(scheme://user:password@host) and the credentials of an Authorization
	header (Basic or Bearer).

 A value shorter than MIN_LENGTH is left alone: replacing "root" or "1234"
 wherever it occurs would cut up the log and tell its reader what the value
 is.

 Static, as ImpersonationProcessor is: the loggers are made before .env is
 read, and the kernel hands the secrets over once it is. The lines written
 before that hold none.
*/
final class SecretRedactor
{
	public const string MARK = '[redacted]';

	private const int MIN_LENGTH = 8;

	// scheme://user:password@ ; the user may hold an @ (a mail address as SMTP login)
	private const string URL_PASSWORD = '~(://[^\s/?#:]*:)[^\s/?#@]+@~';

	// Authorization: Basic ..., "authorization":["Bearer ..."], HTTP_AUTHORIZATION => Basic ...
	private const string AUTHORIZATION = '~(authorization["\']?\s*(?:=>|[:=])\s*\[?\s*["\']?(?:basic|bearer)\s+)[^\s"\',;\]]+~i';

	/** @var list<string> longest first, so a secret that starts with another one goes whole */
	private static array $secrets = [];

	/**
	 * The secrets of this environment, in place of any given before.
	 * @param array<array-key, mixed> $env normally $_ENV
	 */
	public static function loadEnv(array $env): void {
		$secrets = [];
		/** @var mixed $value */
		foreach ($env as $key => $value) {
			if (!is_string($key) || !is_string($value)) {
				continue;
			}
			if (stripos($key, 'DSN') !== false) {
				foreach (self::dsnPasswords($value) as $password) {
					// a DSN holds it percent-encoded where it has to
					$secrets = [...$secrets, ...self::forms($password), ...self::forms(rawurldecode($password))];
				}
			} elseif (preg_match('/PASS|SECRET/i', $key) === 1) {
				$secrets = [...$secrets, ...self::forms($value)];
			}
		}

		$secrets = array_values(array_unique($secrets));
		usort($secrets, static fn (#[\SensitiveParameter] string $a, #[\SensitiveParameter] string $b): int => strlen($b) <=> strlen($a));
		self::$secrets = $secrets;
	}

	public static function redact(string $line): string {
		if (self::$secrets !== []) {
			$line = str_replace(self::$secrets, self::MARK, $line);
		}

		if (str_contains($line, '://') || stripos($line, 'authorization') !== false) {
			// on a PCRE failure the line stays as it is: the values above are out of it already
			$line = preg_replace(
				[self::URL_PASSWORD, self::AUTHORIZATION],
				['${1}' . self::MARK . '@', '${1}' . self::MARK],
				$line
			) ?? $line;
		}

		return $line;
	}

	/**
	 * The passwords in a DSN: the one of scheme://user:password@host, of
	 * Symfony's redis:user:password@?host[...] and of redis://password@host
	 * (no user), and an auth or password parameter.
	 * @return list<string>
	 */
	private static function dsnPasswords(string $dsn): array {
		$passwords = [];

		// the user info: what stands before the last @ of the part before any / ? #
		if (preg_match('~^[a-z][a-z0-9+.\-]*:(?://)?([^/?#]*)@~i', $dsn, $match) === 1) {
			$colon = strpos($match[1], ':');
			$passwords[] = $colon === false ? $match[1] : substr($match[1], $colon + 1);
		}

		if (preg_match_all('~[?&](?:auth|password)=([^&#]+)~i', $dsn, $matches) > 0) {
			$passwords = [...$passwords, ...$matches[1]];
		}

		return $passwords;
	}

	/**
	 * A secret as a log line may carry it: as it is, in a URL and in JSON.
	 * @return list<string> empty for a value too short to redact
	 */
	private static function forms(#[\SensitiveParameter] string $secret): array {
		if (strlen($secret) < self::MIN_LENGTH) {
			return [];
		}

		$forms = [$secret, rawurlencode($secret), urlencode($secret)];

		// Monolog writes a line's context as JSON, with these flags
		$json = json_encode($secret, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (is_string($json)) {
			$forms[] = substr($json, 1, -1);
		}

		return $forms;
	}
}
