<?php
// Rqwatch
// Copyright (C) 2026 Giannis Kapetanakis
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

declare(strict_types=1);

// Fuzz target (qa/fuzz.sh): MailLogController's private attachmentNames(),
// downloadContentType() and safeInlineContentType() on an attachment's name
// and type, both the sender's, then the Content-Disposition and
// Content-Type header lines as the download and inline views build them.
// makeDisposition() must accept the names (its exception would be a 500),
// and the header lines must be one line each with no control byte. The
// download type is the mail's own or bytes; the inline type one of the
// listed types, text or bytes.

use App\Controllers\MailLogController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

require __DIR__ . '/bootstrap.php';

// built as the unit tests build it: these methods use no state
$controller = (new ReflectionClass(MailLogController::class))->newInstanceWithoutConstructor();
$call = static function (string $method, string $value) use ($controller): mixed {
	return (new ReflectionMethod($controller, $method))->invoke($controller, $value);
};
$inlineTypes = [
	...(array) (new ReflectionClassConstant(MailLogController::class, 'INLINE_SAFE_TYPES'))->getValue(),
	'text/plain; charset=utf-8',
	'application/octet-stream',
];

/** @var \PhpFuzzer\Config $config */
$config->setTarget(static function (string $input) use ($call, $inlineTypes): void {
	/** @var mixed $names checked below */
	$names = $call('attachmentNames', $input);
	$filename = is_array($names) ? ($names[0] ?? null) : null;
	$fallback = is_array($names) ? ($names[1] ?? null) : null;
	/** @var mixed $download checked below */
	$download = $call('downloadContentType', $input);
	/** @var mixed $inline checked below */
	$inline = $call('safeInlineContentType', $input);
	if (!is_string($filename) || !is_string($fallback) || !is_string($download) || !is_string($inline)) {
		throw new Error('unexpected result types');
	}
	if ($download !== $input && $download !== 'application/octet-stream') {
		throw new Error('downloadContentType: ' . var_export($download, true));
	}
	if (!in_array($inline, $inlineTypes, true)) {
		throw new Error('safeInlineContentType: ' . var_export($inline, true));
	}

	try {
		$disposition = HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, $fallback);
	} catch (InvalidArgumentException $e) {
		throw new Error('makeDisposition refused: ' . $e->getMessage(), 0, $e);
	}
	foreach ([$download, $inline] as $type) {
		$headers = new ResponseHeaderBag();
		$headers->set('Content-Type', $type);
		$headers->set('Content-Disposition', $disposition);
		foreach (['Content-Type', 'Content-Disposition'] as $name) {
			$line = $headers->get($name);
			if ($line === null || preg_match('/[\x00-\x1F\x7F]/', $line) === 1) {
				throw new Error("{$name}: a control byte in " . var_export($line, true));
			}
		}
	}
});
$config->setMaxLen(512);
$config->addDictionary(__DIR__ . '/attachments.dict');
