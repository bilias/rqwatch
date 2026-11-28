<?php
// Rqwatch
// Copyright (C) 2026 Giannis Kapetanakis
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

declare(strict_types=1);

// Fuzz target (qa/fuzz.sh): MailObject on a whole raw mail, as the mail and
// quarantine pages read a stored one: setText(), setMessageBody() (the text
// body escaped with <br />, the HTML preview with images embedded and
// <link>/<meta> made inert) and setAttached() (the attachment list). The
// text body has no markup but <br />, the preview no <link or <meta tag,
// and each attachment a text name and type. The parsers' own warnings and
// notices (raised in vendor/ and gone on from) are let through; one from
// rqwatch's code is a crash.

use App\Inventory\MailObject;
use App\Models\MailLog;

require __DIR__ . '/bootstrap.php';

$vendor = dirname(__DIR__, 2) . '/vendor/';

/** @var \PhpFuzzer\Config $config */
$config->setTarget(static function (string $input) use ($vendor): void {
	// a stored mail is never empty: the parser refuses ''
	if ($input === '') {
		return;
	}
	$log = (new MailLog())->setRawAttributes(['id' => 1, 'qid' => 'Q1', 'mail_stored' => 1, 'mail_location' => null]);
	$mail = new MailObject(['log' => $log, 'symbols' => [], 'virus_found' => null, 'received' => null]);

	set_error_handler(static function (int $errno, string $errstr, string $errfile, int $errline) use ($vendor): bool {
		if (str_starts_with($errfile, $vendor) && ($errno & (E_WARNING | E_NOTICE)) !== 0) {
			return true;
		}
		throw new Error("[{$errno}] {$errstr} in {$errfile} on line {$errline}");
	});
	try {
		$mail->setText($input);
		$mail->setMessageBody();
		$mail->setAttached();
	} finally {
		restore_error_handler();
	}

	$text = $mail->getTextBody();
	if (preg_match('/[<>"\']/', str_replace('<br />', '', $text)) === 1) {
		throw new Error('text body: markup in ' . var_export($text, true));
	}
	$html = $mail->getHtmlBody();
	if (preg_match('/<(link|meta)(?=[\s\/>])/i', $html) === 1) {
		throw new Error('HTML body: a live <link> or <meta>');
	}
	/** @var mixed $attachment checked here, whatever the type says */
	foreach ($mail->getAttached() as $attachment) {
		if (!is_array($attachment) || !is_string($attachment['filename'] ?? null) || !is_string($attachment['filetype'] ?? null)) {
			throw new Error('attachment: ' . var_export($attachment, true));
		}
	}
});
$config->setMaxLen(4096);
$config->addDictionary(__DIR__ . '/mail-object.dict');
