<?php
// Rqwatch
// Copyright (C) 2026 Giannis Kapetanakis
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

declare(strict_types=1);

// Fuzz target: Helper::decodeEmail() (SRS and PRVS envelope senders, shown on
// the mail pages) and Helper::parseEmailList() (the release form's extra
// recipients), both on the whole input (qa/fuzz.sh). decodeEmail() only
// takes parts out: its result is lower case and no longer than the input.
// parseEmailList() gives null or valid, trimmed, lower-case, distinct
// addresses.

use App\Utils\Helper;

require __DIR__ . '/bootstrap.php';

/** @var \PhpFuzzer\Config $config */
$config->setTarget(static function (string $input): void {
	$decoded = Helper::decodeEmail($input);
	if (strlen($decoded) > strlen($input) || $decoded !== strtolower($decoded)) {
		throw new Error('decodeEmail: ' . var_export($decoded, true));
	}

	$list = Helper::parseEmailList($input);
	if ($list === null) {
		return;
	}
	if ($list === [] || $list !== array_values(array_unique($list))) {
		throw new Error('parseEmailList: empty or repeated: ' . var_export($list, true));
	}
	foreach ($list as $address) {
		if ($address !== strtolower(trim($address)) || str_contains($address, ',')
			|| filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
			throw new Error('parseEmailList: ' . var_export($address, true));
		}
	}
});
$config->setMaxLen(1024);
$config->addDictionary(__DIR__ . '/addresses.dict');
