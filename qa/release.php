<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 The release commit's edits (composer release -- X.Y.Z): VERSION in
 AppConfig, the CHANGELOG heading, the version's block in the upgrade notes
 (from Development, or "Nothing to change." without one) and their index, and
 the release the docs check out. It checks first and changes nothing on a
 refusal; it neither commits nor tags, and prints the commands that do.
*/

namespace RqwatchRelease;

use RuntimeException;

final class Refused extends RuntimeException
{
}

final class Release
{
	public const string REPO = 'https://github.com/bilias/rqwatch';

	public const string APP_CONFIG = 'app/Configuration/AppConfig.php';

	public const string CHANGELOG = 'CHANGELOG.md';

	public const string NOTES = 'docs/UPGRADE_NOTES.md';

	// the upgrade notes' block of the steps on master since the last release
	public const string DEVELOPMENT = 'Development';

	// the docs that check out the latest release by its tag, besides the upgrade notes
	public const array PINNED = ['docs/INSTALL.md', 'docs/DB_MIGRATION.md'];

	// the widest line of the version index in the upgrade notes, before its " |"
	private const int INDEX_WIDTH = 90;

	public const string USAGE = <<<'TXT'
		Usage: composer release -- X.Y.Z

		Makes the release commit's edits for vX.Y.Z: VERSION in AppConfig, the
		CHANGELOG heading, the upgrade notes and the release the docs check out.
		It does not commit or tag: it prints the commands that do.

		TXT;

	// X.Y.Z from "X.Y.Z" or "vX.Y.Z"
	public static function version(string $given): string {
		if (preg_match('/^v?(\d+\.\d+\.\d+)$/D', $given, $match) !== 1) {
			throw new Refused("Not a version: {$given}. Give one like 2.2.2.");
		}
		return $match[1];
	}

	public static function appConfig(string $text, string $version): string {
		$new = preg_replace("/^(\\s*public const string VERSION = )'[^']*';$/m", "\${1}'{$version}';", $text, -1, $count);
		if ($new === null || $count !== 1) {
			throw new Refused(self::APP_CONFIG . ' has no VERSION constant.');
		}
		return $new;
	}

	public static function changelog(string $text, string $version, string $date): string {
		if (str_contains($text, "## Version v{$version} ")) {
			throw new Refused(self::CHANGELOG . " already has v{$version}.");
		}
		$dev = "## Master Dev Branch\n\n";
		if (substr_count($text, $dev) !== 1) {
			throw new Refused(self::CHANGELOG . ' has no "## Master Dev Branch" heading.');
		}
		return str_replace($dev, "{$dev}## Version v{$version} - Released: {$date}\n\n", $text);
	}

	public static function upgradeNotes(string $text, string $version, string $date): string {
		if (str_contains($text, "### [v{$version}](")) {
			throw new Refused(self::NOTES . " already has v{$version}.");
		}
		$heading = "### [v{$version}](" . self::REPO . "/releases/tag/v{$version})\nReleased {$date}";
		$new = preg_replace('/^### ' . self::DEVELOPMENT . '$/m', $heading, $text, -1, $count);
		if ($new === null || $count > 1) {
			throw new Refused(self::NOTES . ' has more than one ' . self::DEVELOPMENT . ' block.');
		}
		if ($count === 0) {
			// no admin steps: a block all the same, or the upgrade tool warns that the notes miss the version
			if (preg_match('/^### \[v\d+\.\d+\.\d+\]\(/m', $text, $first, PREG_OFFSET_CAPTURE) !== 1) {
				throw new Refused(self::NOTES . ' has no version block.');
			}
			$at = $first[0][1];
			$new = substr($text, 0, $at) . "{$heading}\n\nNothing to change.\n\n---\n\n" . substr($text, $at);
		}
		return self::withIndex($new);
	}

	// The version index of "By hand", made again from the blocks
	public static function withIndex(string $text): string {
		$lines = explode("\n", $text);
		$start = null;
		$end = null;
		foreach ($lines as $number => $line) {
			if ($start === null && str_ends_with($line, 'up to the one you are installing:\\')) {
				$start = $number + 1;
			} elseif ($start !== null && preg_match('/^\d+\. /', $line) === 1) {
				$end = $number;
				break;
			}
		}
		if ($start === null || $end === null) {
			throw new Refused(self::NOTES . ' has no version index under "up to the one you are installing:".');
		}
		array_splice($lines, $start, $end - $start, self::index(self::blocks($text)));
		return implode("\n", $lines);
	}

	/**
	 * The index's blocks in order: Development, the versions, Older versions
	 * @return list<string>
	 */
	public static function blocks(string $text): array {
		preg_match_all('/^### (' . self::DEVELOPMENT . '|Older versions|\[(v\d+\.\d+\.\d+)\]\(.*)$/m', $text, $matches, PREG_SET_ORDER);
		$blocks = [];
		foreach ($matches as $match) {
			$blocks[] = ($match[2] ?? '') !== '' ? $match[2] : $match[1];
		}
		return $blocks;
	}

	/**
	 * The index lines, links to the blocks as GitHub names their headings
	 * @param list<string> $blocks
	 * @return list<string>
	 */
	public static function index(array $blocks): array {
		$lines = [];
		$line = '';
		foreach ($blocks as $block) {
			$link = "[{$block}](#" . str_replace([' ', '.'], ['-', ''], strtolower($block)) . ')';
			if ($line !== '' && strlen("   {$line} | {$link}") > self::INDEX_WIDTH) {
				$lines[] = "   {$line} |";
				$line = $link;
			} else {
				$line = $line === '' ? $link : "{$line} | {$link}";
			}
		}
		$lines[] = "   {$line}";
		return $lines;
	}

	public static function pinned(string $text, string $version, string $file): string {
		$new = preg_replace('/^(\s*git checkout )v\d+\.\d+\.\d+$/m', "\${1}v{$version}", $text, -1, $count);
		if ($new === null || $count === 0) {
			throw new Refused("{$file} has no git checkout vX.Y.Z.");
		}
		return $new;
	}

	/**
	 * The files as the release has them
	 * @return array<string, string> path => text
	 */
	public static function edits(string $dir, string $version, string $date): array {
		$edits = [
			self::APP_CONFIG => self::appConfig(self::read($dir, self::APP_CONFIG), $version),
			self::CHANGELOG => self::changelog(self::read($dir, self::CHANGELOG), $version, $date),
			// the upgrade by hand checks out the release too
			self::NOTES => self::pinned(self::upgradeNotes(self::read($dir, self::NOTES), $version, $date), $version, self::NOTES),
		];
		foreach (self::PINNED as $file) {
			$edits[$file] = self::pinned(self::read($dir, $file), $version, $file);
		}
		return $edits;
	}

	/**
	 * Runs the release edits; the exit status: 0 done, 1 refused, 2 wrong usage.
	 * @param list<string> $argv as the script got it, its name first
	 * @param resource $out
	 */
	public static function main(array $argv, string $dir, $out, string $date): int {
		$args = array_slice($argv, 1);
		if ($args === ['-h'] || $args === ['--help']) {
			fwrite($out, self::USAGE);
			return 0;
		}
		if (count($args) !== 1) {
			fwrite($out, self::USAGE);
			return 2;
		}
		try {
			$version = self::version($args[0]);
			if (self::git($dir, ['status', '--porcelain', '--untracked-files=no']) !== '') {
				throw new Refused('The checkout has local changes: commit or stash them first.');
			}
			$highest = self::highest(explode("\n", self::git($dir, ['tag', '-l', 'v*'])));
			if ($highest !== null && version_compare($version, $highest, '<=')) {
				throw new Refused("v{$highest} is tagged already: give a version higher than it.");
			}
			$edits = self::edits($dir, $version, $date);
		} catch (Refused $e) {
			fwrite($out, 'Refused: ' . $e->getMessage() . "\n");
			return 1;
		}
		foreach ($edits as $file => $text) {
			if (file_put_contents("{$dir}/{$file}", $text) === false) {
				fwrite($out, "Error: cannot write {$file}\n");
				return 1;
			}
		}
		fwrite($out, "Edited for v{$version}:\n  " . implode("\n  ", array_keys($edits)) . "\n");
		$notes = "docs/releases/RELEASE_NOTES-v{$version}.md";
		if (!is_file("{$dir}/{$notes}")) {
			fwrite($out, "\nWarning: there is no {$notes}.\n");
		}
		fwrite($out, "\nCheck them, then:\n"
			. "  git add " . implode(" \\\n\t", array_keys($edits)) . "\n"
			. "  git commit -m \"Bump up version to {$version}\"\n"
			. "  git tag -a v{$version} -m \"tag v{$version}\"\n");
		return 0;
	}

	/**
	 * The highest release X.Y.Z of the tags, null without one
	 * @param list<string> $tags
	 */
	private static function highest(array $tags): ?string {
		$highest = null;
		foreach ($tags as $tag) {
			if (preg_match('/^v(\d+\.\d+\.\d+)$/D', $tag, $match) === 1
				&& ($highest === null || version_compare($match[1], $highest, '>'))) {
				$highest = $match[1];
			}
		}
		return $highest;
	}

	private static function read(string $dir, string $file): string {
		$text = is_file("{$dir}/{$file}") ? file_get_contents("{$dir}/{$file}") : false;
		if ($text === false) {
			throw new Refused("There is no {$file}: run it from the Rqwatch directory.");
		}
		return $text;
	}

	/**
	 * A git command's output, without a shell
	 * @param list<string> $args
	 */
	private static function git(string $dir, array $args): string {
		$pipes = [];
		// nosemgrep: semgrep-rules.php.lang.security.exec-use -- argument list, no shell; fixed git arguments
		$process = proc_open(['git', ...$args], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $dir);
		$output = $process === false || !isset($pipes[1]) ? false : stream_get_contents($pipes[1]);
		if (isset($pipes[1])) {
			fclose($pipes[1]);
		}
		$status = $process === false ? 127 : proc_close($process);
		if ($output === false || $status !== 0) {
			throw new Refused('git ' . implode(' ', $args) . ' failed: run it from the Rqwatch checkout.');
		}
		return trim($output);
	}
}

// Run only as a script, not when a test loads the class
$script = $_SERVER['SCRIPT_FILENAME'] ?? null;
if (PHP_SAPI === 'cli' && is_string($script) && realpath($script) === __FILE__) {
	/** @var mixed $given */
	$given = $_SERVER['argv'] ?? null;
	$argv = is_array($given) ? array_values(array_filter($given, 'is_string')) : [];
	$cwd = getcwd();
	exit(Release::main($argv, $cwd === false ? '.' : $cwd, STDOUT, date('Y-m-d')));
}
