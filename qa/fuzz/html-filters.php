<?php
// Rqwatch
// Copyright (C) 2026 Giannis Kapetanakis
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

declare(strict_types=1);

// Fuzz target (qa/fuzz.sh): the Twig filters whose output is raw HTML
// (is_safe): RqwatchExtension::markHomoglyphs() (the mail's Subject and MIME
// From on the detail page) and linkify() (flash messages). With their own
// markup taken out, no <, >, " or ' is left; a link is http(s) and shows
// its own address; and the text comes back whole, an invalid byte as U+FFFD
// as htmlspecialchars() shows it (markHomoglyphs(): as ?, and no invisible
// format character is left, each one marked instead).

use App\Twig\RqwatchExtension;

require __DIR__ . '/bootstrap.php';

$plain = static function (string $what, string $html): string {
	if (preg_match('/[<>"\']/', $html) === 1) {
		throw new Error("{$what}: markup left in " . var_export($html, true));
	}
	return html_entity_decode($html, ENT_QUOTES | ENT_HTML401, 'UTF-8');
};

/** @var \PhpFuzzer\Config $config */
$config->setTarget(static function (string $input) use ($plain): void {
	$expected = $plain('input', htmlspecialchars($input, ENT_QUOTES | ENT_SUBSTITUTE));

	$marked = RqwatchExtension::markHomoglyphs($input);
	$text = $plain('markHomoglyphs', (string) preg_replace(
		['/<mark class="homoglyph invisible" title="invisible U\+[0-9A-F]{4,6}"><\/mark>/', '/<mark class="homoglyph" title="U\+[0-9A-F]{4,6}">([^<]*)<\/mark>/'],
		['', '$1'],
		$marked
	));
	if (preg_match('/\p{Cf}/u', $marked) !== 0) {
		throw new Error('markHomoglyphs: a format character left in ' . var_export($marked, true));
	}
	if ($text !== preg_replace('/\p{Cf}/u', '', $plain('input', htmlspecialchars(mb_scrub($input, 'UTF-8'), ENT_QUOTES)))) {
		throw new Error('markHomoglyphs: text changed: ' . var_export($text, true));
	}

	foreach ([true, false] as $newTab) {
		$linked = RqwatchExtension::linkify($input, $newTab);
		$target = $newTab ? ' target="_blank" rel="noopener noreferrer"' : '';
		$text = $plain('linkify', (string) preg_replace_callback(
			'~<a href="([^"<>]*)"' . preg_quote($target, '~') . '>([^"<>]*)</a>~',
			static function (array $m): string {
				if ($m[1] !== $m[2] || preg_match('~^https?://~i', $m[1]) !== 1) {
					throw new Error('linkify: link ' . var_export($m[0], true));
				}
				return $m[2];
			},
			$linked
		));
		if ($text !== $expected) {
			throw new Error('linkify: text changed: ' . var_export($text, true));
		}
	}
});
$config->setMaxLen(1024);
$config->addDictionary(__DIR__ . '/html-filters.dict');
