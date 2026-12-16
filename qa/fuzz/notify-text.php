<?php
// Rqwatch
// Copyright (C) 2026 Giannis Kapetanakis
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

declare(strict_types=1);

// Fuzz target (qa/fuzz.sh): the plain-text release, user and admin
// notifications (Helper::getReleaseText(), getNotifyText(),
// getAdminNotifyText()) with the input as every value the mail supplies
// (MIME From, envelope From, To, Subject, virus name). Each must have as
// many line breaks as with plain values: the sender adds no line of their
// own, such as a fake release link. Counted as breaks: CR, LF, VT, FF, NEL
// and the Unicode line and paragraph separators, also as raw bytes in text
// that is not valid UTF-8.

use App\Utils\Helper;
use Carbon\CarbonImmutable;

require __DIR__ . '/bootstrap.php';

$breaks = static fn (#[\SensitiveParameter] string $text): int => (int) preg_match_all('/\r\n|[\r\n\x0B\f]|\xC2\x85|\xE2\x80[\xA8\xA9]/', $text);
$vars = static fn (string $value): array => [
	'created_at' => CarbonImmutable::parse('2026-11-28 12:00:00', 'UTC'),
	'mime_from' => $value, 'mime_to' => $value, 'rcpt_to' => $value, 'subject' => $value, 'virus_name' => $value, 'mail_from' => $value,
	'qid' => 'Q1', 'score' => 15.5, 'has_virus' => true, 'action' => 'reject', 'signature' => "--\nrqwatch",
	'detailurl' => 'https://rqwatch.example.org/detail/id/1', 'link_one_time' => true, 'server' => 'mx1',
];
$expected = [
	'release' => $breaks(Helper::getReleaseText($vars('x'))),
	'notify' => $breaks(Helper::getNotifyText($vars('x'))),
	'admin' => $breaks(Helper::getAdminNotifyText($vars('x'))),
];

/** @var \PhpFuzzer\Config $config */
$config->setTarget(static function (string $input) use ($breaks, $vars, $expected): void {
	$texts = [
		'release' => Helper::getReleaseText($vars($input)),
		'notify' => Helper::getNotifyText($vars($input)),
		'admin' => Helper::getAdminNotifyText($vars($input)),
	];
	foreach ($texts as $which => $text) {
		if ($breaks($text) !== $expected[$which]) {
			throw new Error("{$which}: line breaks added by " . var_export($input, true));
		}
	}
});
$config->setMaxLen(512);
$config->addDictionary(__DIR__ . '/notify-text.dict');
