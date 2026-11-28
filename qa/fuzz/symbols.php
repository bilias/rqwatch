<?php
// Rqwatch
// Copyright (C) 2026 Giannis Kapetanakis
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

declare(strict_types=1);

// Fuzz target (qa/fuzz.sh): Helper::sanitizeSymbols() on the input as JSON,
// decoded as the importer decodes rspamd's metadata, then format_symbols()
// on its result, the mail page's reader; and Helper::check_id_qid() on the
// raw input. sanitizeSymbols() must give what it promises (RspamdSymbol: a
// name, a numeric score, options a list of text when set), keep a list a
// list and only drop entries. check_id_qid() accepts a positive id or an
// alphanumeric qid, or gives an error, never two of them.

use App\Utils\Helper;

require __DIR__ . '/bootstrap.php';

/** @var \PhpFuzzer\Config $config */
$config->setTarget(static function (string $input): void {
	foreach (['id', 'qid'] as $type) {
		$check = Helper::check_id_qid($type, $input);
		$results = array_filter([$check['error'], $check['id'], $check['qid']], fn (string|int|false $v): bool => $v !== false);
		if (count($results) !== 1
			|| ($check['id'] !== false && $check['id'] <= 0)
			|| ($check['qid'] !== false && preg_match('/^[a-zA-Z0-9]+$/D', $check['qid']) !== 1)) {
			throw new Error("check_id_qid {$type}: " . var_export($check, true));
		}
	}

	try {
		/** @var mixed $symbols */
		$symbols = json_decode($input, true, 512, JSON_THROW_ON_ERROR);
	} catch (JsonException) {
		return;
	}
	$clean = Helper::sanitizeSymbols($symbols, 'Q1');
	if (is_array($symbols) && (count($clean) > count($symbols) || (array_is_list($symbols) && !array_is_list($clean)))) {
		throw new Error('sanitizeSymbols: added entries or lost the list');
	}
	/** @var mixed $s checked here, whatever the type says */
	foreach ($clean as $s) {
		$options = is_array($s) ? ($s['options'] ?? null) : false;
		if (!is_array($s) || !is_string($s['name'] ?? null) || $s['name'] === ''
			|| !(is_int($s['score'] ?? null) || is_float($s['score'] ?? null))
			|| !($options === null || (is_array($options) && array_is_list($options) && array_filter($options, is_string(...)) === $options))) {
			throw new Error('sanitizeSymbols: ' . var_export($s, true));
		}
	}
	Helper::format_symbols($clean, 7.5, true);
	Helper::format_symbols($clean, -1.0, false);
});
$config->setMaxLen(2048);
$config->addDictionary(__DIR__ . '/symbols.dict');
