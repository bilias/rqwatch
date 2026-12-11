<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

// Compare a Psalm JSON report with the expect markers: "// expect <IssueType>"
// ending a line of probes.php, and "{# expect <IssueType> #}" ending a line of
// a template (a sink that is a place in its markup is reported there).
// Usage: php qa/taint-selftest.php < report.json (run by qa/taint-selftest.sh)

$probes = 'qa/taint-selftest/probes.php';
$templates = 'qa/taint-selftest/templates';
$report = json_decode((string) stream_get_contents(STDIN), true);
if (!is_array($report)) {
	fwrite(STDERR, "taint self-test: no Psalm report (did Psalm crash?)\n");
	exit(1);
}

/**
 * @param non-empty-string $marker
 * @return array<string, string> "$name:line" => expected issue type, or 'clean', of the lines of $path ending with $marker
 */
function expectations(string $path, string $name, string $marker): array {
	$lines = file($path);
	if ($lines === false) {
		fwrite(STDERR, "taint self-test: cannot read {$path}\n");
		exit(1);
	}
	$expected = [];
	foreach ($lines as $i => $line) {
		if (preg_match($marker, rtrim($line), $m)) {
			$expected[$name . ':' . ($i + 1)] = $m[1];
		}
	}
	return $expected;
}

// Psalm names a template as from the Twig root
$expected = expectations($probes, $probes, '~// expect (\w+)$~D');
$files = glob("{$templates}/*.twig");
if ($files === false) {
	fwrite(STDERR, "taint self-test: cannot list {$templates}\n");
	exit(1);
}
foreach ($files as $file) {
	$expected += expectations($file, basename($file), '~\{# expect (\w+) #\}$~D');
}

// "file:line" => issue types reported there
$reported = [];
/** @var mixed $issue */
foreach ($report as $issue) {
	/** @var mixed $type */
	$type = is_array($issue) ? ($issue['type'] ?? null) : null;
	/** @var mixed $file */
	$file = is_array($issue) ? ($issue['file_name'] ?? null) : null;
	/** @var mixed $line */
	$line = is_array($issue) ? ($issue['line_from'] ?? null) : null;
	// a changed report format must fail the self-test, not mismatch quietly
	if (!is_string($type) || !is_string($file) || !is_int($line)) {
		fwrite(STDERR, "taint self-test: a Psalm report entry without type, file_name and line_from\n");
		exit(1);
	}
	if (str_starts_with($type, 'Tainted')) {
		$reported["{$file}:{$line}"][] = $type;
	}
}

$failures = [];
foreach ($expected as $where => $type) {
	$types = $reported[$where] ?? [];
	unset($reported[$where]);
	if ($type === 'clean' && $types !== []) {
		$failures[] = "$where: expected clean, got " . implode(', ', $types) . ' (an escape stopped working)';
	} elseif ($type !== 'clean' && !in_array($type, $types, true)) {
		$failures[] = "$where: expected $type, not reported (a source or flow stopped working)";
	}
}
foreach ($reported as $where => $types) {
	$failures[] = "$where: unexpected " . implode(', ', $types);
}

if ($failures !== []) {
	fwrite(STDERR, "taint self-test failed:\n  " . implode("\n  ", $failures) . "\n");
	exit(1);
}
echo '=== Taint self-test: clean, ' . count($expected) . " probes as expected\n";
