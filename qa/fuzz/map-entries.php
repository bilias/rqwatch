<?php
// Rqwatch
// Copyright (C) 2026 Giannis Kapetanakis
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

declare(strict_types=1);

// Fuzz target (qa/fuzz.sh): MapInventory::canonicalIpOrCidr() and
// canonicalUrlHostEntries() on admin-typed map entries. Both are canonical
// forms, so a second pass changes nothing. canonicalIpOrCidr() keeps
// anything that does not start with an address; canonicalUrlHostEntries()
// keeps the number of lines and leaves a line with no IP in it as it was.

use App\Inventory\MapInventory;

require __DIR__ . '/bootstrap.php';

/** @var \PhpFuzzer\Config $config */
$config->setTarget(static function (string $input): void {
	$ip = MapInventory::canonicalIpOrCidr($input);
	if (MapInventory::canonicalIpOrCidr($ip) !== $ip) {
		throw new Error('canonicalIpOrCidr: a second pass changed ' . var_export($ip, true));
	}
	if ($ip !== $input && filter_var(explode('/', $input, 2)[0], FILTER_VALIDATE_IP) === false) {
		throw new Error('canonicalIpOrCidr: changed a value that is no address');
	}

	$text = MapInventory::canonicalUrlHostEntries($input);
	if (MapInventory::canonicalUrlHostEntries($text) !== $text) {
		throw new Error('canonicalUrlHostEntries: a second pass changed ' . var_export($text, true));
	}
	$lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $input));
	$outLines = explode("\n", $text);
	if (count($outLines) !== count($lines)) {
		throw new Error('canonicalUrlHostEntries: line count changed');
	}
	foreach ($lines as $i => $line) {
		if ($outLines[$i] === $line) {
			continue;
		}
		preg_match_all('/[0-9a-f:.]+/i', $line, $runs);
		if (array_filter($runs[0], fn (string $run): bool => filter_var($run, FILTER_VALIDATE_IP) !== false) === []) {
			throw new Error('canonicalUrlHostEntries: changed a line with no address: ' . var_export($line, true));
		}
	}
});
$config->setMaxLen(1024);
$config->addDictionary(__DIR__ . '/map-entries.dict');
