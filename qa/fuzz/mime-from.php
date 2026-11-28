<?php
// Rqwatch
// Copyright (C) 2026 Giannis Kapetanakis
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

declare(strict_types=1);

// Fuzz target: MailLog::mimeFromAddress() on a MIME From header (qa/fuzz.sh),
// a model with no database. The parsing is mailparse's (C, so no coverage
// feedback): this mostly checks that no warning escapes its trap and that
// mailparse does not crash PHP (qa/fuzz.sh reports a run that dies). The
// result is null or one address: one @, no blank, quote or angle bracket.
// Control bytes other than blanks pass, harmless: the list escapes them
// and the map forms' Email constraint refuses them.

use App\Models\MailLog;

require __DIR__ . '/bootstrap.php';

/** @var \PhpFuzzer\Config $config */
$config->setTarget(static function (string $input): void {
	$log = (new MailLog())->setRawAttributes(['id' => 1, 'qid' => 'Q1', 'mail_from' => 'envelope@example.org', 'mime_from' => $input]);
	$address = $log->mimeFromAddress();
	if ($address !== null && preg_match('/^[^\s"<>@]+@[^\s"<>@]+$/uD', $address) !== 1) {
		throw new Error('not one address: ' . var_export($address, true));
	}
});
$config->setMaxLen(1024);
$config->addDictionary(__DIR__ . '/mime-from.dict');
