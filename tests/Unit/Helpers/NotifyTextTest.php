<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 The plain-text parts of the release, user and admin notification mails:
 what comes from the mail itself (Subject, From, To, the virus name)
 stays on its own line, so a sender cannot add lines such as a fake
 release link through a header with an encoded line break.
*/

namespace Tests\Unit\Helpers;

use App\Utils\Helper;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\UnitTestCase;

final class NotifyTextTest extends UnitTestCase
{
	private const string FAKE = 'Release it here: https://evil.example/';

	/** @return array<string, array{string}> */
	public static function breakCases(): array {
		return [
			'LF' => ["\n"],
			'CRLF twice' => ["\r\n\r\n"],
			'CR' => ["\r"],
			'vertical tab and form feed' => ["\x0B\x0C"],
			'NEL' => ["\u{0085}"],
			'line separator' => ["\u{2028}"],
			'paragraph separator' => ["\u{2029}"],
		];
	}

	#[DataProvider('breakCases')]
	public function testMailValuesStayOnTheirLine(string $break): void {
		$injected = 'Invoice' . $break . self::FAKE;
		$vars = self::vars($injected);
		$labels = ['From: ', 'To: ', 'Subject: ', 'Virus Detected: Yes '];
		$texts = [
			[Helper::getReleaseText($vars), $labels],
			[Helper::getNotifyText($vars), $labels],
			[Helper::getAdminNotifyText($vars), ['MAIL From: ', 'RCPT To: ', ...$labels]],
		];
		foreach ($texts as [$text, $textLabels]) {
			foreach ($textLabels as $label) {
				$this->assertStringContainsString("\n{$label}Invoice " . self::FAKE . "\n", $text, $label);
			}
			$this->assertDoesNotMatchRegularExpression('/^' . preg_quote(self::FAKE, '/') . '/m', $text);
			$this->assertDoesNotMatchRegularExpression('/[\x{0085}\x{2028}\x{2029}\x0B\x0C\r]/u', $text);
		}
	}

	// To: in the release notice and the notification is the mail's own To: header, never its envelope recipients (they may be BCC)
	public function testUserTextRecipients(): void {
		$vars = self::vars('x');
		$vars['mime_to'] = 'Team <team@example.org>';
		$vars['rcpt_to'] = 'alice@example.org, bob@example.org';
		foreach ([Helper::getReleaseText($vars), Helper::getNotifyText($vars)] as $text) {
			$this->assertStringContainsString("\nFrom: x\nTo: Team <team@example.org>\nSubject: x\n", $text);
			$this->assertStringNotContainsString('alice@example.org', $text);
			$this->assertStringNotContainsString('bob@example.org', $text);
		}
		// a mail without a To: header
		$vars['mime_to'] = null;
		foreach ([Helper::getReleaseText($vars), Helper::getNotifyText($vars)] as $text) {
			$this->assertStringContainsString("\nFrom: x\nTo: \nSubject: x\n", $text);
		}
	}

	// the admins' notification has both: the envelope recipients as RCPT To:, the header as To:
	public function testAdminTextRecipients(): void {
		$vars = self::vars('x');
		$vars['mime_to'] = 'Team <team@example.org>';
		$vars['rcpt_to'] = 'alice@example.org, bob@example.org';
		$this->assertStringContainsString(
			"\nMAIL From: x\nRCPT To: alice@example.org, bob@example.org\nFrom: x\nTo: Team <team@example.org>\nSubject: x\n",
			Helper::getAdminNotifyText($vars)
		);
	}

	public function testInvalidUtf8LosesItsControls(): void {
		$text = Helper::getNotifyText(self::vars("Inv\xFFoice\n" . self::FAKE));
		$this->assertStringContainsString("\nSubject: Inv\xFFoice " . self::FAKE . "\n", $text);
	}

	// found by qa/fuzz/notify-text.php: with an invalid byte, the Unicode breaks passed as their bytes
	#[DataProvider('breakCases')]
	public function testInvalidUtf8LosesItsBreaks(string $break): void {
		$text = Helper::getNotifyText(self::vars("Inv\xFFoice{$break}" . self::FAKE));
		$this->assertStringContainsString("\nSubject: Inv\xFFoice " . self::FAKE . "\n", $text);
	}

	// a virus without a name: no trailing blank after Yes
	public function testVirusWithoutName(): void {
		$vars = self::vars('x');
		$vars['virus_name'] = '';
		foreach ([Helper::getReleaseText($vars), Helper::getNotifyText($vars), Helper::getAdminNotifyText($vars)] as $text) {
			$this->assertStringContainsString("\nVirus Detected: Yes\n", $text);
		}
	}

	public function testNoVirusAndNullValues(): void {
		$vars = self::vars('x');
		$vars['has_virus'] = false;
		$vars['subject'] = null;
		$vars['mime_from'] = null;
		$text = Helper::getNotifyText($vars);
		$this->assertStringContainsString("\nFrom: \nTo: x\nSubject: \n", $text);
		$this->assertStringContainsString("\nVirus Detected: No\n", $text);
		$this->assertStringContainsString("\nThis link can be used only once.\n", $text);
		foreach ([Helper::getReleaseText($vars), Helper::getAdminNotifyText($vars)] as $text) {
			$this->assertStringContainsString("\nVirus Detected: No\n", $text);
		}
	}

	/**
	 * every value the mail supplies set to $value; one-time link, virus found
	 * @return array{created_at: Carbon, mime_from: string|null, mime_to: string|null, rcpt_to: string, subject: string|null, qid: string,
	 *   score: float, has_virus: bool, virus_name: string, action: string, signature: string, detailurl: string,
	 *   link_one_time: bool, server: string, mail_from: string}
	 */
	private static function vars(string $value): array {
		return [
			'created_at' => Carbon::parse('2026-11-13 10:00:00'),
			'mime_from' => $value,
			'mime_to' => $value,
			'rcpt_to' => $value,
			'subject' => $value,
			'qid' => 'ABC123',
			'score' => 15.5,
			'has_virus' => true,
			'virus_name' => $value,
			'action' => 'reject',
			'signature' => 'Rqwatch',
			'detailurl' => 'https://rqwatch.example/detail',
			'link_one_time' => true,
			'server' => 'mx1',
			'mail_from' => $value,
		];
	}
}
