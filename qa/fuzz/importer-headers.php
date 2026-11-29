<?php
// Rqwatch
// Copyright (C) 2026 Giannis Kapetanakis
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

declare(strict_types=1);

// Fuzz target (qa/fuzz.sh): the importer's header decoding on a whole raw
// mail, through php-mime-mail-parser as MetadataImporterMultipartApi::handle()
// does it: the private declaredCharsets() and headerToUtf8() for From, To and
// Subject, Helper::toUtf8() for the header block, getHeaders() (the queue id
// header), then Helper::trimDataToDbLimits(). Everything stored must be
// valid UTF-8 within its column's limit; getHeaders() gives only text or
// lists of text, as handle() assumes. The slowest target: the whole mail is
// parsed for each input.

use App\Api\MetadataImporterMultipartApi;
use App\Inventory\MailParser;
use App\Models\MailLog;
use App\Utils\Helper;

require __DIR__ . '/bootstrap.php';

$declaredCharsets = new ReflectionMethod(MetadataImporterMultipartApi::class, 'declaredCharsets');
$headerToUtf8 = new ReflectionMethod(MetadataImporterMultipartApi::class, 'headerToUtf8');

/** @var \PhpFuzzer\Config $config */
$config->setTarget(static function (string $input) use ($declaredCharsets, $headerToUtf8): void {
	// handle() parses only a message that is not empty: the parser refuses ''
	if ($input === '') {
		return;
	}

	/*
	 The parsers' calls, with their own warnings and notices let through, as
	 they raise them and go on: mailparse past 300 parts or on an unbalanced
	 quote in a structured header, the MIME parser's iconv() on an encoded word
	 with a byte its charset lacks. rqwatch's code runs after this block, where
	 a warning is still a crash.
	*/
	$parser = new MailParser();
	set_error_handler(static fn (): bool => true, E_WARNING | E_NOTICE);
	try {
		$parser->setText($input);
		/** @var mixed $charsets checked below */
		$charsets = $declaredCharsets->invoke(null, $parser);
		$raw = ['from' => $parser->getHeader('from'), 'to' => $parser->getHeader('to'), 'subject' => $parser->getHeader('subject')];
		$messageId = $parser->getHeader('message-id');
		$headerBlock = $parser->getHeadersRaw();
		/** @var array<array-key, mixed> $all */
		$all = $parser->getHeaders();
	} finally {
		restore_error_handler();
	}

	if (!is_array($charsets) || !array_is_list($charsets) || array_filter($charsets, is_string(...)) !== $charsets) {
		throw new Error('declaredCharsets: ' . var_export($charsets, true));
	}
	$data = [];
	foreach (['from' => 'mime_from', 'to' => 'mime_to', 'subject' => 'subject'] as $header => $field) {
		/** @var mixed $value checked below */
		$value = $headerToUtf8->invoke(null, $raw[$header], $charsets, Helper::DEFAULT_MAIL_FALLBACK_CHARSET);
		if ($value !== false && (!is_string($value) || !mb_check_encoding($value, 'UTF-8'))) {
			throw new Error("headerToUtf8 {$header}: " . var_export($value, true));
		}
		$data[$field] = $value === false ? null : $value;
	}
	$data['mime_to'] = mb_strimwidth($data['mime_to'] ?? '', 0, 250, '!!');
	$data['message_id'] = $messageId === false ? null : $messageId;

	$headers = Helper::toUtf8(trim($headerBlock), $charsets, Helper::DEFAULT_MAIL_FALLBACK_CHARSET);
	if (!mb_check_encoding($headers, 'UTF-8')) {
		throw new Error('the header block is not UTF-8');
	}

	/** @var mixed $value */
	foreach ($all as $name => $value) {
		$values = is_array($value) ? $value : [$value];
		if (array_filter($values, is_string(...)) !== $values) {
			throw new Error("getHeaders: {$name} is not text");
		}
	}

	[$stored] = Helper::trimDataToDbLimits($data, MailLog::FIELD_LIMITS);
	/** @var mixed $value */
	foreach ($stored as $field => $value) {
		$limit = MailLog::FIELD_LIMITS[$field] ?? 0;
		if ($value !== null && (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit)) {
			throw new Error("{$field} as stored: " . var_export($value, true));
		}
	}
});
$config->setMaxLen(4096);
$config->addDictionary(__DIR__ . '/importer-headers.dict');
