<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 SecretRedactor: the secrets of .env leave a log line as [redacted], by
 value, wherever they stand and as a URL or JSON writes them: the value of
 a key with PASS or SECRET in its name and the password inside a DSN. A
 value under 8 characters is left alone, and so is everything else of
 .env. A URL's password and the credentials of an Authorization header go
 by shape, whatever they are. Both loggers' formatter runs every line
 through it: message, context and exception text.
*/

namespace Tests\Unit\Core;

use App\Core\Logging\SafeLineFormatter;
use App\Core\Logging\SecretRedactor;
use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SecretRedactorTest extends TestCase
{
	private const array ENV = [
		'DB_USER' => 'rqwatch_user',
		'DB_PASS' => 'db-pass-4f9a',
		'MAIL_API_PASS' => 'api+pass/with "quotes" & more',
		'OPENIDC_CLIENT_SECRET' => 'oidc-secret-77',
		'LDAP_BIND_PASS' => 'short',
		'MAILER_DSN' => 'smtp://rqwatch@example.com:smtp-pass-1234@smtp.example.com:587?require_tls=true',
		'REDIS_DSN' => 'redis:rqwatch:redis-pass-5678@?host[10.10.10.2:5000]&redis_sentinel=mymaster&dbindex=15',
		'WEB_HOST' => 'rq.example.com',
	];

	#[\Override]
	protected function setUp(): void {
		SecretRedactor::loadEnv(self::ENV);
	}

	#[\Override]
	protected function tearDown(): void {
		SecretRedactor::loadEnv([]);
	}

	/** @return array<string, array{string, string}> */
	public static function lines(): array {
		return [
			'a PASS value' => ["connect failed with 'db-pass-4f9a'", "connect failed with '[redacted]'"],
			'twice in a line' => ['db-pass-4f9a db-pass-4f9a', '[redacted] [redacted]'],
			'inside other text' => ['xdb-pass-4f9ay', 'x[redacted]y'],
			'a SECRET value' => ['secret oidc-secret-77 sent', 'secret [redacted] sent'],
			'as it is' => ['got api+pass/with "quotes" & more', 'got [redacted]'],
			'in a URL (RFC 3986)' => ['GET /x?p=api%2Bpass%2Fwith%20%22quotes%22%20%26%20more&y=1', 'GET /x?p=[redacted]&y=1'],
			'in a form body' => ['p=api%2Bpass%2Fwith+%22quotes%22+%26+more', 'p=[redacted]'],
			'in JSON' => ['{"p":"api+pass/with \"quotes\" & more"}', '{"p":"[redacted]"}'],
			'the password of a DSN' => ['smtp-pass-1234 and redis-pass-5678', '[redacted] and [redacted]'],
			'not the rest of a DSN' => ['rqwatch@example.com smtp.example.com mymaster 10.10.10.2', 'rqwatch@example.com smtp.example.com mymaster 10.10.10.2'],
			'a short value stays' => ['a short word', 'a short word'],
			'no other key of .env' => ['rqwatch_user at rq.example.com', 'rqwatch_user at rq.example.com'],
			'nothing to redact' => ['Mail ABC123 released', 'Mail ABC123 released'],
			'empty' => ['', ''],
		];
	}

	#[DataProvider('lines')]
	public function testEnvSecretsByValue(string $line, string $expected): void {
		$this->assertSame($expected, SecretRedactor::redact($line));
	}

	/** @return array<string, array{string, list<string>, list<string>}> DSN, what goes, what stays */
	public static function dsns(): array {
		return [
			'user and password' => ['smtp://mailer:pw-of-smtp-1@smtp.example.com:25', ['pw-of-smtp-1'], ['mailer', 'smtp.example.com']],
			'a mail address as user' => ['smtp://a@example.com:pw-of-smtp-2@smtp.example.com', ['pw-of-smtp-2'], ['a@example.com', 'smtp.example.com']],
			'a colon in the password' => ['smtp://mailer:pw:of:smtp@smtp.example.com', ['pw:of:smtp'], ['mailer']],
			'password only' => ['redis://only-a-password@127.0.0.1:6379/1', ['only-a-password'], ['127.0.0.1']],
			'Symfony Redis form' => ['redis:user1:pw-of-redis-1@?host[10.0.0.1:5000]&dbindex=1', ['pw-of-redis-1'], ['user1', '10.0.0.1', 'dbindex']],
			'percent-encoded' => ['smtp://mailer:pw%40with%2Fsigns@smtp.example.com', ['pw%40with%2Fsigns', 'pw@with/signs'], ['mailer']],
			'an auth parameter' => ['redis://127.0.0.1:6379?auth=pw-in-a-param&timeout=2', ['pw-in-a-param'], ['127.0.0.1', 'timeout']],
			'an upper-case scheme' => ['SMTP://mailer:pw-of-smtp-3@smtp.example.com', ['pw-of-smtp-3'], ['mailer']],
			'an upper-case parameter' => ['redis://127.0.0.1?AUTH=pw-in-a-param', ['pw-in-a-param'], ['127.0.0.1']],
			'a user\'s password and a parameter' => ['redis://user1:pw-of-redis-2@127.0.0.1?auth=pw-in-a-param', ['pw-of-redis-2', 'pw-in-a-param'], ['user1', '127.0.0.1']],
			'two parameters' => ['redis://127.0.0.1?auth=pw-in-a-param-1&dbindex=1&password=pw-in-a-param-2', ['pw-in-a-param-1', 'pw-in-a-param-2'], ['dbindex']],
			'a password parameter' => ['redis://127.0.0.1?timeout=2&password=pw-in-a-param#x', ['pw-in-a-param'], ['timeout']],
			'no credentials' => ['smtp://smtp.example.com:25?source_ip=0.0.0.0', [], ['smtp.example.com', 'source_ip', '0.0.0.0']],
			'a socket' => ['redis:///var/run/redis/redis.sock', [], ['/var/run/redis/redis.sock']],
			'a path with an @' => ['redis://127.0.0.1/1@2-not-a-password', [], ['2-not-a-password']],
			'a short password' => ['smtp://mailer:pw7char@smtp.example.com', [], ['pw7char']],
			'not a DSN' => ['no-dsn-at-all-here', [], ['no-dsn-at-all-here']],
		];
	}

	/**
	 * @param list<string> $gone
	 * @param list<string> $kept
	 */
	#[DataProvider('dsns')]
	public function testDsnPasswords(string $dsn, array $gone, array $kept): void {
		SecretRedactor::loadEnv(['SOME_DSN' => $dsn]);
		foreach ($gone as $secret) {
			$this->assertSame('<[redacted]>', SecretRedactor::redact("<{$secret}>"), $secret);
		}
		foreach ($kept as $word) {
			$this->assertSame("<{$word}>", SecretRedactor::redact("<{$word}>"), $word);
		}
	}

	/** @return array<string, array{string, bool}> key, whether its value is a secret */
	public static function keys(): array {
		return [
			'DB_PASS' => ['DB_PASS', true],
			'RSPAMD_CONTROLLER_ENABLE_PASS' => ['RSPAMD_CONTROLLER_ENABLE_PASS', true],
			'OPENIDC_CLIENT_SECRET' => ['OPENIDC_CLIENT_SECRET', true],
			'any case' => ['db_password', true],
			'DB_USER' => ['DB_USER', false],
			'REDIS_CONFIG_KEY' => ['REDIS_CONFIG_KEY', false],
			'OPENIDC_CLIENT_ID' => ['OPENIDC_CLIENT_ID', false],
		];
	}

	#[DataProvider('keys')]
	public function testWhichKeysHoldASecret(string $key, bool $secret): void {
		SecretRedactor::loadEnv([$key => 'the-value-of-it']);
		$this->assertSame($secret ? '[redacted]' : 'the-value-of-it', SecretRedactor::redact('the-value-of-it'));
	}

	// a DSN key's value is not itself a secret: only the password in it
	public function testDsnKeyIsReadAsADsn(): void {
		SecretRedactor::loadEnv(['REDIS_DSN' => 'redis://10.10.10.2:6379']);
		$this->assertSame('redis://10.10.10.2:6379', SecretRedactor::redact('redis://10.10.10.2:6379'));
	}

	public function testMinimumLength(): void {
		SecretRedactor::loadEnv(['A_PASS' => '1234567', 'B_PASS' => '12345678']);
		$this->assertSame('1234567 [redacted]', SecretRedactor::redact('1234567 12345678'));
	}

	// one secret starting with another: the longer one goes whole, whatever their order in .env
	public function testLongestFirst(): void {
		foreach ([['A_PASS' => 'abcdefgh', 'B_PASS' => 'abcdefgh-and-more'], ['B_PASS' => 'abcdefgh-and-more', 'A_PASS' => 'abcdefgh']] as $env) {
			SecretRedactor::loadEnv($env);
			$this->assertSame('[redacted] [redacted]', SecretRedactor::redact('abcdefgh-and-more abcdefgh'));
		}
	}

	public function testLoadEnvReplaces(): void {
		SecretRedactor::loadEnv(['DB_PASS' => 'another-pass']);
		$this->assertSame('db-pass-4f9a [redacted]', SecretRedactor::redact('db-pass-4f9a another-pass'));
		SecretRedactor::loadEnv([]);
		$this->assertSame('db-pass-4f9a another-pass', SecretRedactor::redact('db-pass-4f9a another-pass'));
	}

	// $_ENV holds strings; anything else is passed over
	public function testOnlyTextIsRead(): void {
		SecretRedactor::loadEnv(['DB_PASS' => 1234567890, 'X_SECRET' => ['a-secret-in-a-list'], 7 => 'an-indexed-value', 'Y_PASS' => 'the-one-secret']);
		$this->assertSame('1234567890 a-secret-in-a-list an-indexed-value [redacted]', SecretRedactor::redact('1234567890 a-secret-in-a-list an-indexed-value the-one-secret'));
	}

	/** @return array<string, array{string, string}> */
	public static function shapes(): array {
		return [
			'a URL password' => ['GET https://bob:hunter2@example.com/x failed', 'GET https://bob:[redacted]@example.com/x failed'],
			'a mail address as user' => ['smtp://a@example.com:pw@smtp.example.com:587', 'smtp://a@example.com:[redacted]@smtp.example.com:587'],
			'no user' => ['redis://:pw@127.0.0.1', 'redis://:[redacted]@127.0.0.1'],
			'two URLs' => ['a://u:p1@h b://u:p2@h', 'a://u:[redacted]@h b://u:[redacted]@h'],
			'a port is no password' => ['https://rq.example.com:8443/x?to=a@example.com', 'https://rq.example.com:8443/x?to=a@example.com'],
			'a port, then an address' => ['https://rq.example.com:8443 for a@example.com', 'https://rq.example.com:8443 for a@example.com'],
			'IPv6' => ['http://[2001:db8::1]:8080/x@y', 'http://[2001:db8::1]:8080/x@y'],
			'a user without a password' => ['ftp://bob@example.com/', 'ftp://bob@example.com/'],
			'an address is no URL' => ['released to: bob:x@example.com', 'released to: bob:x@example.com'],
			'Basic' => ['Authorization: Basic dXNlcjpwYXNz', 'Authorization: Basic [redacted]'],
			'Bearer, any case' => ['authorization: bearer abc.def.ghi rest', 'authorization: bearer [redacted] rest'],
			'in JSON' => ['{"Authorization":"Basic dXNlcjpwYXNz","x":1}', '{"Authorization":"Basic [redacted]","x":1}'],
			'a header list in JSON' => ['{"authorization":["Bearer abc.def"],"x":1}', '{"authorization":["Bearer [redacted]"],"x":1}'],
			'a dump' => ['HTTP_AUTHORIZATION => Basic dXNlcjpwYXNz', 'HTTP_AUTHORIZATION => Basic [redacted]'],
			'Proxy-Authorization' => ['Proxy-Authorization: Basic dXNlcjpwYXNz', 'Proxy-Authorization: Basic [redacted]'],
			'the word alone' => ['Failed API Basic Auth user: bob', 'Failed API Basic Auth user: bob'],
			'no scheme named' => ['Authorization: failed for bob', 'Authorization: failed for bob'],
			'another scheme' => ['Authorization: Digest username="bob"', 'Authorization: Digest username="bob"'],
		];
	}

	#[DataProvider('shapes')]
	public function testByShape(string $line, string $expected): void {
		// with no secret of .env known
		SecretRedactor::loadEnv([]);
		$this->assertSame($expected, SecretRedactor::redact($line));
	}

	// a value already redacted is not taken for a password again
	public function testValueThenShape(): void {
		$this->assertSame(
			'smtp://rqwatch@example.com:[redacted]@smtp.example.com:587?require_tls=true',
			SecretRedactor::redact(self::ENV['MAILER_DSN'])
		);
	}

	// the loggers' formatter: message, context and exception text
	public function testFormatterRedactsTheWholeLine(): void {
		$formatter = new SafeLineFormatter("%level_name%: %message% %context%\n", null, false, true);
		$out = $formatter->format(new LogRecord(new DateTimeImmutable(), 'test', Level::Error, 'login to db with db-pass-4f9a', [
			'api' => 'api+pass/with "quotes" & more',
			'url' => 'https://bob:hunter2@example.com/',
			'e' => new RuntimeException('SQLSTATE: denied (oidc-secret-77)'),
		]));

		$this->assertStringStartsWith('ERROR: login to db with [redacted] {"api":"[redacted]","url":"https://bob:[redacted]@example.com/","e":"[object] (RuntimeException(code: 0): SQLSTATE: denied ([redacted]) at ', $out);
		foreach (['db-pass-4f9a', 'api+pass', 'quotes', 'hunter2', 'oidc-secret-77'] as $secret) {
			$this->assertStringNotContainsString($secret, $out);
		}
		$this->assertStringEndsWith("\n", $out);
	}

	public function testFormatterBatch(): void {
		$formatter = new SafeLineFormatter("%message%\n", null, false, true);
		$record = new LogRecord(new DateTimeImmutable(), 'test', Level::Info, 'a db-pass-4f9a');
		$this->assertSame("a [redacted]\na [redacted]\n", $formatter->formatBatch([$record, $record]));
	}
}
