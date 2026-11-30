<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis
 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 Blacklists and whitelists from contrib, with the hit credited to the map entry.
*/

namespace Tests\EndToEnd\Import;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\EndToEnd\EndToEndTestCase;

final class MapsTest extends EndToEndTestCase
{
	// MapHitService::ENTRY_COMBINED
	private const ENTRY_COMBINED = 1;

	#[TestDox('IP blacklist (CIDR entry): rejected, hit credited to the entry')]
	public function testIpBlacklistRejects(): void {
		[, $reply, $row] = $this->import('clean', ip: '198.51.100.7');
		$this->assertSame('reject', $reply['action'], 'fixture: contrib multimap.conf');

		$this->assertQuarantined($row);
		$this->assertMapHit($row, 'RQWATCH_IP_BLACKLIST', 'ip_blacklist');
	}

	#[TestDox('SMTP From blacklist: discarded, hit credited to the entry')]
	public function testSmtpFromBlacklistDiscards(): void {
		[, $reply, $row] = $this->import('clean', from: 'smtp-bl@sender.test');
		$this->assertSame('discard', $reply['action'], 'fixture: contrib multimap.conf');

		$this->assertQuarantined($row);
		$this->assertMapHit($row, 'RQWATCH_SMTP_FROM_BLACKLIST', 'mail_from_blacklist');
	}

	#[TestDox('MIME From blacklist: discarded, hit credited to the entry')]
	public function testMimeFromBlacklistDiscards(): void {
		[, $reply, $row] = $this->import('clean', mimeFrom: 'Listed <mime-bl@sender.test>');
		$this->assertSame('discard', $reply['action'], 'fixture: contrib multimap.conf');

		$this->assertQuarantined($row);
		$this->assertMapHit($row, 'RQWATCH_MIME_FROM_BLACKLIST', 'mime_from_blacklist');
	}

	/** @return array<string, array{list<string>}> the recipients, each with an entry for the sender */
	public static function recipientsWithAnEntry(): array {
		return ['the one recipient' => [['bob@rqwatch.test']], 'both recipients' => [['bob@rqwatch.test', 'carol@rqwatch.test']]];
	}

	/** @param list<string> $rcpts */
	#[TestDox('SMTP From/RCPT To blacklist (Lua map), every recipient has an entry: rejected, hit credited to each entry')]
	#[DataProvider('recipientsWithAnEntry')]
	public function testSmtpFromRcptToBlacklistRejects(array $rcpts): void {
		[, $reply, $row] = $this->import('clean', from: 'pair-bl@sender.test', rcpts: $rcpts);
		$this->assertSame('reject', $reply['action'], 'fixture: contrib lua.local.d and groups.conf');

		$this->assertQuarantined($row);
		$this->assertPairHits($row, 'RQWATCH_SMTP_FROM_RCPT_TO_BLACKLIST', 'mail_from_rcpt_to_blacklist', $rcpts);
	}

	#[TestDox('SMTP From/RCPT To blacklist, a recipient without an entry: the entry of the other does not decide for both, not rejected')]
	public function testSmtpFromRcptToBlacklistNotForOtherRecipients(): void {
		[, $reply, $row] = $this->import('clean', from: 'pair-bl@sender.test', rcpts: ['bob@rqwatch.test', self::RCPT]);
		$this->assertSame('no action', $reply['action']);
		$this->assertArrayNotHasKey('RQWATCH_SMTP_FROM_RCPT_TO_BLACKLIST', self::symbols($reply));

		$this->assertNotQuarantined($row);
		$this->assertPairHits($row, 'RQWATCH_SMTP_FROM_RCPT_TO_BLACKLIST', 'mail_from_rcpt_to_blacklist', []);
	}

	#[TestDox('SMTP From/RCPT To whitelist (Lua map), the one recipient has the entry: spam accepted, hit credited to the entry')]
	public function testSmtpFromRcptToWhitelistAcceptsSpam(): void {
		[, $reply, $row] = $this->import('spam', from: 'pair-wl@sender.test', rcpts: ['bob@rqwatch.test']);
		$this->assertSame('no action', $reply['action'], 'fixture: contrib lua.local.d and groups.conf');

		$this->assertNotQuarantined($row);
		$this->assertPairHits($row, 'RQWATCH_SMTP_FROM_RCPT_TO_WHITELIST', 'mail_from_rcpt_to_whitelist', ['bob@rqwatch.test']);
	}

	#[TestDox('SMTP From/RCPT To whitelist, a recipient without an entry: the spam is not let through to both, rejected')]
	public function testSmtpFromRcptToWhitelistNotForOtherRecipients(): void {
		[, $reply, $row] = $this->import('spam', from: 'pair-wl@sender.test', rcpts: [self::RCPT, 'bob@rqwatch.test']);
		$this->assertSame('reject', $reply['action']);
		$this->assertArrayNotHasKey('RQWATCH_SMTP_FROM_RCPT_TO_WHITELIST', self::symbols($reply));

		$this->assertQuarantined($row);
		$this->assertPairHits($row, 'RQWATCH_SMTP_FROM_RCPT_TO_WHITELIST', 'mail_from_rcpt_to_whitelist', []);
	}

	#[TestDox('SMTP From whitelist: spam accepted, not quarantined, hit credited')]
	public function testWhitelistAcceptsSpam(): void {
		[, $reply, $row] = $this->import('spam', from: 'smtp-wl@sender.test');
		$this->assertSame('no action', $reply['action'], 'fixture: contrib multimap.conf');

		$this->assertNotQuarantined($row);
		$this->assertMapHit($row, 'RQWATCH_SMTP_FROM_WHITELIST', 'mail_from_whitelist');
	}

	#[TestDox('SMTP From whitelist with a virus: still discarded by force_actions.conf')]
	public function testWhitelistedVirusIsDiscarded(): void {
		[, $reply, $row] = $this->import('virus', from: 'smtp-wl@sender.test');
		$this->assertSame('discard', $reply['action'], 'fixture: contrib force_actions.conf');

		$this->assertQuarantined($row);
		$this->assertVirus($row);
		$this->assertMapHit($row, 'RQWATCH_SMTP_FROM_WHITELIST', 'mail_from_whitelist');
	}

	/**
	 * The mail's hits of $symbol: one for the entry of each of $rcpts in $map, and no other.
	 * @param array<string, mixed> $row
	 * @param list<string> $rcpts
	 */
	private function assertPairHits(array $row, string $symbol, string $map, array $rcpts): void {
		$expected = [];
		foreach ($rcpts as $rcpt) {
			$entries = self::query('SELECT id FROM maps_combined WHERE map_name = ? AND rcpt_to = ?', [$map, $rcpt]);
			$this->assertCount(1, $entries, "fixture: one {$map} entry for {$rcpt}");
			$expected[] = [self::ENTRY_COMBINED, self::colInt($entries[0], 'id')];
		}
		sort($expected);
		$hits = self::query(
			'SELECT h.entry_model, h.entry_id FROM mail_log_symbol_hits h
				JOIN symbol_names s ON s.id = h.symbol_id
				WHERE h.mail_log_id = ? AND s.name = ?
				ORDER BY h.entry_model, h.entry_id',
			[self::colInt($row, 'id'), $symbol]
		);
		$this->assertSame(
			$expected,
			array_map(fn (array $h): array => [self::colInt($h, 'entry_model'), self::colInt($h, 'entry_id')], $hits),
			"map hits for {$symbol}"
		);
	}

	/** @param array<string, mixed> $row */
	private function assertMapHit(array $row, string $symbol, string $map): void {
		$entries = self::query('SELECT id FROM maps_combined WHERE map_name = ?', [$map]);
		$this->assertCount(1, $entries, "fixture: one {$map} entry");
		$this->assertHit(self::colInt($row, 'id'), $symbol, self::ENTRY_COMBINED, self::colInt($entries[0], 'id'));
	}
}
