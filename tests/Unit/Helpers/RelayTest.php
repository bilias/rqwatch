<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 Mail relays from Received headers (GeoIP off): each address a line has, with
 its name as the line gives it: the one beside the address, which the server
 that wrote the line found for it, else the one the sender gave after "from".
 Nothing is looked up in the DNS,
 whatever $dns_resolv says: the lines came with the mail, and a lookup of a
 name or address its sender wrote would tell them the mail was opened. A
 line without an address is left out. Headers that cannot be split into
 lines (PCRE's limits) give no relays. And the local/reserved check that
 keeps GeoIP lookups off private addresses.
*/

namespace Tests\Unit\Helpers;

use App\Configuration\Config;
use App\Core\App;
use App\Core\AppContainer;
use App\Utils\Helper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Unit\CountingCache;
use Tests\Unit\UnitTestCase;

final class RelayTest extends UnitTestCase
{
	/** @return list<string> */
	private function ips(string $headers): array {
		return array_column(Helper::extract_mail_relays($headers), 'ip');
	}

	/**
	 * DNS on, every answer from the cache, so no query leaves the test
	 * @param array<string, string> $answers cache key without the prefix => answer
	 */
	private function resolving(array $answers): void {
		Config::set('dns_resolv', true);
		Config::set('dns_resolv_redis_key', 'rq');
		$cache = new CountingCache();
		foreach ($answers as $key => $answer) {
			$cache->values["rq:{$key}"] = $answer;
		}
		App::swap(new AppContainer(0.0, 0, $this->log, $this->log, null, null, $cache, false));
	}

	public function testPostfixFoldedHop(): void {
		$h = "Received: from mail.example.org (mail.example.org [203.0.113.5])\r\n"
			. "\tby mx.example.net (Postfix) with ESMTPS id ABC\r\n"
			. "\tfor <a@example.net>; Mon, 1 Jan 2026 00:00:00 +0000\r\n";
		$this->assertSame(
			[['ip' => '203.0.113.5', 'host' => 'mail.example.org', 'country' => null]],
			Helper::extract_mail_relays($h)
		);
	}

	public function testAddressOnAContinuationLine(): void {
		$h = "Received: from mail.example.org\r\n"
			. "\t(mail.example.org [203.0.113.5])\r\n"
			. "\tby mx.example.net; Mon, 1 Jan 2026 00:00:00 +0000\r\n";
		$this->assertSame(
			[['ip' => '203.0.113.5', 'host' => 'mail.example.org', 'country' => null]],
			Helper::extract_mail_relays($h)
		);
	}

	public function testHostMatchedInAnyCaseAndLowercased(): void {
		$h = "Received: FROM Mail.Example.ORG (Mail.Example.ORG [203.0.113.5]) BY mx.example.net\n";
		$this->assertSame(['mail.example.org'], array_column(Helper::extract_mail_relays($h), 'host'));
	}

	public function testAddressesOfOneHopInReverseOrder(): void {
		$h = "Received: from a.example.org (helo [203.0.113.1]) ([203.0.113.2]) by mx.example\n";
		$this->assertSame(['203.0.113.2', '203.0.113.1'], $this->ips($h));
	}

	public function testAddressForms(): void {
		$h = "Received: from [2001:db8::25] (helo=client)\n\tby smtp.example.org with esmtpsa (Exim 4.96)\n"
			. "Received: from relay.example.com ([IPv6:2001:db8::7]) by x.example\n"
			. "Received: from host.example.com (198.51.100.9) by y.example\n";
		$relays = Helper::extract_mail_relays($h);
		$this->assertSame(['2001:db8::25', '2001:db8::7', '198.51.100.9'], array_column($relays, 'ip'));
		// "by" names the receiving host: never the sender of a hop with an address
		$this->assertSame([null, 'relay.example.com', 'host.example.com'], array_column($relays, 'host'));
	}

	public function testOnlyRealReceivedHeadersCount(): void {
		$h = "X-Fake: Received: from evil.example [192.0.2.66]\n"
			. "Subject: hi\n  Received: from folded.example [192.0.2.77]\n"
			. "Received: from ok.example.org (ok.example.org [203.0.113.8]) by mx.example\n";
		$this->assertSame(['203.0.113.8'], $this->ips($h));
	}

	public function testInvalidAndNonAddressBracketsIgnored(): void {
		$h = "Received: from a.example.org ([300.1.1.1]) by b.example\n"
			. "Received: from c.example.org (c.example.org [203.0.113.9 extra]) by d.example\n"
			. "Received: from e.example.org (helo [abc]) by f.example\n";
		$this->assertSame([], $this->ips($h));
	}

	public function testDeduplicatedByIpInOrder(): void {
		$h = "Received: from a.example.org ([203.0.113.1]) by mx.example\n"
			. "Received: from b.example.org ([203.0.113.2]) by a.example.org\n"
			. "Received: from a.example.org ([203.0.113.1]) by mx2.example\n";
		$this->assertSame(['203.0.113.1', '203.0.113.2'], $this->ips($h));
	}

	/** @return array<string, array{string, list<string|null>}> a Received: line, the name of each of its relays */
	public static function names(): array {
		return [
			// what the sender said in its HELO is not the name of the address
			'Postfix: the name beside the address' => ["from localhost.localdomain (m011.example.net [203.0.113.5])\n\tby mx.example.org (Postfix) with ESMTP id 1", ['m011.example.net']],
			'lower case' => ['from helo.example.org (Mail.Example.NET [203.0.113.5]) by mx.example.org', ['mail.example.net']],
			'a dot after it (Gmail)' => ['from helo.example.org (mail-1.example.net. [203.0.113.5]) by mx.example.org', ['mail-1.example.net']],
			'IPv6' => ['from helo.example.org (v6.example.net [IPv6:2001:db8::7]) by mx.example.org', ['v6.example.net']],
			'a two-letter top level' => ['from helo.example.org (mail.example.gr [203.0.113.5]) by mx.example.org', ['mail.example.gr']],
			'more than one space before the address' => ["from helo.example.org (mail.example.net \t[203.0.113.5]) by mx.example.org", ['mail.example.net']],
			'two addresses, each with its name, the last first' => ['from helo.example.org (a.example.net [203.0.113.1]) (b.example.net [203.0.113.2]) by mx.example.org', ['b.example.net', 'a.example.net']],
			'one of two addresses with a name' => ['from helo.example.org (a.example.net [203.0.113.1]) ([203.0.113.2]) by mx.example.org', ['helo.example.org', 'a.example.net']],
			'no name found for it (Postfix: unknown): the HELO name' => ['from helo.example.org (unknown [203.0.113.5]) by mx.example.org', ['helo.example.org']],
			'the HELO name in lower case, "from" in any case' => ['FROM Helo.Example.ORG (unknown [203.0.113.5]) BY mx.example.org', ['helo.example.org']],
			'a word that is no host name: the HELO name' => ['from helo.example.org (localhost [203.0.113.5]) by mx.example.org', ['helo.example.org']],
			'a one-letter last label: the HELO name' => ['from helo.example.org (mail.x [203.0.113.5]) by mx.example.org', ['helo.example.org']],
			'no space before the address: the HELO name' => ['from helo.example.org (mail.example.net[203.0.113.5]) by mx.example.org', ['helo.example.org']],
			'not beside the address: the HELO name' => ['from helo.example.org (mail.example.net) [203.0.113.5] by mx.example.org', ['helo.example.org']],
			'something between them: the HELO name' => ['from helo.example.org (mail.example.net port 25 [203.0.113.5]) by mx.example.org', ['helo.example.org']],
			'not at the start of the parentheses: the HELO name' => ['from helo.example.org (EHLO mail.example.net [203.0.113.5]) by mx.example.org', ['helo.example.org']],
			'the address in parentheses: the HELO name' => ['from helo.example.org (mail.example.net (203.0.113.5)) by mx.example.org', ['helo.example.org']],
			'no HELO name either' => ['from [203.0.113.7] (helo=mail.example.net) by mx.example.org with esmtp (Exim)', [null]],
			'a name beside the address, no HELO name' => ['from [203.0.113.7] (mail.example.net [203.0.113.7]) by mx.example.org', ['mail.example.net']],
		];
	}

	/** @param list<string|null> $names */
	#[DataProvider('names')]
	public function testNameOfTheAddress(string $line, array $names): void {
		$this->assertSame($names, array_column(Helper::extract_mail_relays("Received: {$line}\n"), 'host'));
	}

	// a hop without an address is not listed: its name is not looked up
	public function testHopWithoutAddress(): void {
		$h = "Received: by internal.example.org with local id X\n"
			. "Received: from named.example.org by mx.example\n"
			. "Received: from ok.example.org ([203.0.113.8]) by mx.example\n";
		$this->assertSame(
			[['ip' => '203.0.113.8', 'host' => 'ok.example.org', 'country' => null]],
			Helper::extract_mail_relays($h)
		);
	}

	// "by" names the receiving host: not the sender of a hop, with or without a "from"
	public function testByIsNotTheSender(): void {
		$h = "Received: by mx.example.net ([203.0.113.8]) with ESMTP\n";
		$this->assertSame([['ip' => '203.0.113.8', 'host' => null, 'country' => null]], Helper::extract_mail_relays($h));
	}

	/*
	 DNS on, with an answer in the cache for every name and address of the
	 lines: none is used. The names are the lines' own, and the hop without
	 an address stays out.
	*/
	public function testNothingLookedUp(): void {
		$this->resolving([
			'ptr:8.8.8.1' => 'ptr1.example.net',
			'ptr:8.8.8.2' => 'ptr2.example.net',
			'fwd:internal.example.org' => '8.8.4.4',
			'fwd:client.example.org' => '8.8.8.7',
		]);
		$h = "Received: by internal.example.org with local id X\n"
			. "Received: from client.example.org (client.example.org [8.8.8.1]) by mx.example.net\n"
			. "Received: from [8.8.8.2] by client.example.org\n";
		$this->assertSame(
			[
				['ip' => '8.8.8.1', 'host' => 'client.example.org', 'country' => null],
				['ip' => '8.8.8.2', 'host' => null, 'country' => null],
			],
			Helper::extract_mail_relays($h)
		);
	}

	public function testNoHeaders(): void {
		$this->assertSame([], Helper::extract_mail_relays(''));
	}

	// in its own process: a pattern compiled before with JIT ignores the limit
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testSplitFailureGivesNoRelays(): void {
		$jit = (string) ini_get('pcre.jit');
		$limit = (string) ini_get('pcre.backtrack_limit');
		ini_set('pcre.jit', '0');
		ini_set('pcre.backtrack_limit', '1');
		try {
			$this->assertSame([], Helper::extract_mail_relays("Received: from client.example.org (client.example.org [8.8.8.1])\r\n\tby mx.example.net\r\n"));
		} finally {
			ini_set('pcre.jit', $jit);
			ini_set('pcre.backtrack_limit', $limit);
		}
	}

	/** @return array<string, array{string, bool}> */
	public static function ipCases(): array {
		return [
			'public v4' => ['8.8.8.8', false],
			'public v6' => ['2a00:1450::1', false],
			'RFC 1918' => ['10.1.2.3', true],
			'loopback' => ['127.0.0.1', true],
			'link-local' => ['169.254.1.1', true],
			'documentation' => ['192.0.2.1', true],
			'CGNAT' => ['100.64.0.1', true],
			'v6 loopback' => ['::1', true],
			'v6 link-local' => ['fe80::1', true],
			'v6 ULA' => ['fd00::1', true],
			'v6 documentation' => ['2001:db8::1', true],
			'unknown' => ['unknown', true],
			'garbage' => ['garbage', true],
			'empty' => ['', true],
		];
	}

	#[DataProvider('ipCases')]
	public function testIsLocalOrReservedIp(string $ip, bool $expected): void {
		$this->assertSame($expected, Helper::isLocalOrReservedIp($ip));
	}
}
