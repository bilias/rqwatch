#!/usr/bin/env php
<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 The upgrade tool. It stands alone: nothing from vendor/ or app/, so the
 newest copy runs on any installed version. Run it as the owner of the
 Rqwatch directory (root too, where root owns it), from that directory:

	php bin/upgrade.php --check

 It first fetches from the remote, then runs only as the remote master's
 copy of itself: an older or changed copy takes that copy and runs it, with
 the same arguments. A version without this file gets it once by hand:

	git fetch --tags origin
	git checkout origin/master -- bin/upgrade.php

 The checkout then has master's copy of this file as a local change. That
 one change is allowed, while it is master's copy; the upgrade puts the
 file back as the current version has it before switching the code.

 It tells two kinds of install apart by what is checked out: a release tag
 (release install), which goes to the highest release tag, and the master
 branch (master install), which goes to the remote's master. --to=master
 moves a release install onto the master branch, and it is then a master
 install. It never moves
 to code that does not contain the current commit, so it cannot downgrade.
 The steps for the admin come from docs/UPGRADE_NOTES.md of the remote's
 master, for the versions newer than the current one. Upgrades from 1.x,
 and any version whose notes have their own Upgrade step, are refused: they
 follow the manual guides.

 One copy, master's, upgrades every install to every release, so it keeps
 two rules. Every command it runs works on every target it accepts: a step
 a later version brings runs only for targets that have it. And it stays
 PHP the oldest supported PHP can parse, since it runs before the PHP
 check. What a version needs from the admin goes in that version's block of
 the upgrade notes, not in this tool; a version these steps cannot upgrade
 gets its own Upgrade step there, and the tool then refuses it.

 With --check it only reports. Without it, it shows the Before upgrading
 steps and asks whether they are done (only when there are any), runs the
 commands and stops at the first that fails, then shows the After upgrading
 steps and links to the Optional ones.
*/

namespace RqwatchUpgrade;

use RuntimeException;

// An upgrade the tool will not do, with the reason for the admin
final class Refused extends RuntimeException
{
}

// Nothing to do: not an error
final class UpToDate extends RuntimeException
{
}

final class GitResult
{
	public function __construct(
		public readonly int $status,
		public readonly string $out,
		public readonly string $err,
	) {
	}
}

// git in one directory, without a shell and without a terminal to prompt on
final class Git
{
	public function __construct(private readonly string $dir) {
	}

	/** @param list<string> $args */
	public function run(array $args): GitResult {
		$pipes = [];
		// nosemgrep: semgrep-rules.php.lang.security.exec-use -- argument list, no shell; --to and --remote are checked before use
		$process = proc_open(
			['git', ...$args],
			[0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			$this->dir
		);
		if ($process === false) {
			throw new RuntimeException('git could not be started');
		}
		$out = self::read($pipes[1] ?? null);
		$err = self::read($pipes[2] ?? null);
		return new GitResult(proc_close($process), $out, $err);
	}

	// All of a pipe; git's output is small, so stdout is read whole before stderr
	private static function read(mixed $pipe): string {
		if (!is_resource($pipe)) {
			throw new RuntimeException('git gave no output pipe');
		}
		$text = stream_get_contents($pipe);
		fclose($pipe);
		if ($text === false) {
			throw new RuntimeException('git output could not be read');
		}
		return $text;
	}

	/**
	 * The output of a git command that must succeed, without its final line feed.
	 * @param list<string> $args
	 */
	public function out(array $args): string {
		$result = $this->run($args);
		if ($result->status !== 0) {
			throw new RuntimeException('git ' . implode(' ', $args) . ' failed: ' . trim($result->err));
		}
		return rtrim($result->out, "\n");
	}

	/**
	 * The lines of a git command's output, empty ones left out.
	 * @param list<string> $args
	 * @return list<string>
	 */
	public function lines(array $args): array {
		$out = $this->out($args);
		return $out === '' ? [] : array_values(array_filter(explode("\n", $out), static fn(string $line): bool => $line !== ''));
	}
}

// Release tags: vMAJOR.MINOR.PATCH, nothing more
final class Versions
{
	/** @return list{int, int, int}|null */
	public static function parse(string $tag): ?array {
		if (preg_match('/^v(\d+)\.(\d+)\.(\d+)$/D', $tag, $match) !== 1) {
			return null;
		}
		return [(int) $match[1], (int) $match[2], (int) $match[3]];
	}

	public static function isRelease(string $tag): bool {
		return self::parse($tag) !== null;
	}

	// <0, 0 or >0 as $a is lower than, the same as or higher than $b; both are release tags
	public static function compare(string $a, string $b): int {
		$left = self::parse($a);
		$right = self::parse($b);
		if ($left === null || $right === null) {
			throw new RuntimeException("not a release tag: {$a} or {$b}");
		}
		return $left <=> $right;
	}

	/**
	 * The release tags among $tags, lowest first.
	 * @param list<string> $tags
	 * @return list<string>
	 */
	public static function releases(array $tags): array {
		$releases = array_values(array_filter($tags, self::isRelease(...)));
		usort($releases, self::compare(...));
		return $releases;
	}

	/** @param list<string> $tags */
	public static function highest(array $tags): ?string {
		$releases = self::releases($tags);
		return $releases === [] ? null : $releases[count($releases) - 1];
	}

	public static function major(string $tag): int {
		$version = self::parse($tag);
		if ($version === null) {
			throw new RuntimeException("not a release tag: {$tag}");
		}
		return $version[0];
	}
}

/*
 docs/UPGRADE_NOTES.md read as blocks: each ### heading is a block, named by
 its version tag ("### [v2.2.1](...)" is v2.2.1) or by its text ("Development",
 "Older versions"), and each #### heading in it is a step list ("Before
 upgrading", "After upgrading", "Optional", "Upgrade") with its text.
*/
final class UpgradeNotes
{
	/** @param array<string, array<string, string>> $blocks */
	private function __construct(private readonly array $blocks) {
	}

	public static function parse(string $markdown): self {
		$blocks = [];
		$block = null;
		$step = null;
		$fence = false;
		$lines = preg_split('/\r\n|\n|\r/', $markdown);
		foreach ($lines === false ? [] : $lines as $line) {
			if (preg_match('/^\s*```/', $line) === 1) {
				$fence = !$fence;
			}
			if (!$fence && str_starts_with($line, '#### ') && $block !== null) {
				$step = trim(substr($line, 5));
				$blocks[$block][$step] = '';
				continue;
			}
			if (!$fence && str_starts_with($line, '### ')) {
				$block = self::blockName(trim(substr($line, 4)));
				$blocks[$block] = [];
				$step = null;
				continue;
			}
			if (!$fence && (str_starts_with($line, '## ') || str_starts_with($line, '# '))) {
				$block = null;
				$step = null;
				continue;
			}
			if ($block !== null && $step !== null) {
				$blocks[$block][$step] = ($blocks[$block][$step] ?? '') . $line . "\n";
			}
		}
		foreach ($blocks as $name => $steps) {
			foreach ($steps as $title => $text) {
				// the block's separator is not part of its last step
				$blocks[$name][$title] = trim(preg_replace('/\n---\s*$/D', '', rtrim($text)) ?? $text);
			}
		}
		return new self($blocks);
	}

	private static function blockName(string $heading): string {
		if (preg_match('/^\[(v\d+\.\d+\.\d+)\]\(/', $heading, $match) === 1) {
			return $match[1];
		}
		return $heading;
	}

	public function has(string $block): bool {
		return isset($this->blocks[$block]);
	}

	// Whether any block is a release: without one, the notes were not read as version blocks
	public function hasReleases(): bool {
		foreach (array_keys($this->blocks) as $name) {
			if (Versions::isRelease($name)) {
				return true;
			}
		}
		return false;
	}

	// A step list's text, empty when the block does not have it
	public function step(string $block, string $step): string {
		return $this->blocks[$block][$step] ?? '';
	}

	/**
	 * The release blocks newer than $from and up to $to (all newer ones when
	 * $to is null), lowest first.
	 * @return list<string>
	 */
	public function between(string $from, ?string $to): array {
		$versions = [];
		foreach (array_keys($this->blocks) as $name) {
			if (!Versions::isRelease($name) || Versions::compare($name, $from) <= 0) {
				continue;
			}
			if ($to !== null && Versions::compare($name, $to) > 0) {
				continue;
			}
			$versions[] = $name;
		}
		usort($versions, Versions::compare(...));
		return $versions;
	}
}

// Colors for a terminal; a pipe or a log gets the text alone
final class Paint
{
	public const string TITLE = '30;42';
	public const string GREEN = '92';
	public const string YELLOW = '93';
	public const string RED = '91';
	public const string CYAN = '96';
	// 256-color orange
	public const string QUESTION = '38;5;208';

	public function __construct(public readonly bool $on) {
	}

	/** @param resource $out */
	public static function for($out): self {
		return new self(stream_isatty($out));
	}

	// The text in a color; its final line feeds stay outside the color
	public function __invoke(string $text, string $color): string {
		if (!$this->on) {
			return $text;
		}
		$body = rtrim($text, "\n");
		return "\e[{$color}m{$body}\e[0m" . substr($text, strlen($body));
	}
}

// A command the upgrade runs, and how the admin reads it
final class Step
{
	/** @param list<string> $command */
	public function __construct(
		public readonly array $command,
		public readonly string $shown,
		public readonly bool $switches = false,
		// a git ref: the command runs in a directory of its own with that ref's composer.json and composer.lock
		public readonly ?string $from = null,
		// it puts master's copy of the tool back, before the code switches
		public readonly bool $restores = false,
		// its output is shown without -v too: what it did is worth reading
		public readonly bool $shows = false,
	) {
	}
}

interface Runner
{
	/**
	 * Runs a command with its output on the admin's terminal; its exit status.
	 * @param list<string> $command
	 */
	public function run(array $command): int;

	/**
	 * Hands the admin's terminal over to a command, which reads the answers
	 * too; its exit status.
	 * @param list<string> $command
	 */
	public function handOver(array $command): int;

	/**
	 * Runs a command with its output kept, not shown: its exit status, and
	 * its output and errors in the order they came.
	 * @param list<string> $command
	 * @return array{int, string}
	 */
	public function capture(array $command): array;

	/**
	 * Whether a command runs and succeeds, its output dropped.
	 * @param list<string> $command
	 */
	public function works(array $command): bool;
}

// Commands in the Rqwatch directory, without a shell
final class ProcessRunner implements Runner
{
	public function __construct(private readonly string $dir) {
	}

	#[\Override]
	public function run(array $command): int {
		return $this->exec($command, [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR]);
	}

	#[\Override]
	public function handOver(array $command): int {
		return $this->exec($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR]);
	}

	#[\Override]
	public function capture(array $command): array {
		// output and errors into one file, so they keep their order
		$file = tmpfile();
		if ($file === false) {
			throw new RuntimeException('cannot make a temporary file in ' . sys_get_temp_dir());
		}
		try {
			$status = $this->exec($command, [0 => ['file', '/dev/null', 'r'], 1 => $file, 2 => $file]);
			rewind($file);
			$output = stream_get_contents($file);
			return [$status, $output === false ? '' : $output];
		} finally {
			fclose($file);
		}
	}

	#[\Override]
	public function works(array $command): bool {
		return $this->exec($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']]) === 0;
	}

	/**
	 * @param list<string> $command
	 * @param array<int, list<string>|resource> $descriptors
	 */
	private function exec(array $command, array $descriptors): int {
		$pipes = [];
		// nosemgrep: semgrep-rules.php.lang.security.exec-use -- argument list, no shell; callers build it from constants and checked options
		$process = proc_open($command, $descriptors, $pipes, $this->dir);
		return $process === false ? 127 : proc_close($process);
	}
}

// Where an upgrade that has switched the code started, kept until it finishes
final class Unfinished
{
	public const string FILE = 'tmp/upgrade-from';

	public function __construct(
		// the release the upgrade notes start after
		public readonly string $base,
		// the version as the admin read it
		public readonly string $from,
		// the command back to it
		public readonly string $back,
		// its commit
		public readonly string $head,
		// whether vendor/ gets the dev packages; null in a record written before the tool knew it
		public readonly ?bool $dev = null,
	) {
	}

	public static function read(string $dir): ?self {
		$path = "{$dir}/" . self::FILE;
		if (!is_file($path)) {
			return null;
		}
		$text = file_get_contents($path);
		/** @var mixed $data */
		$data = $text === false ? null : json_decode($text, true);
		if (!is_array($data)) {
			throw new Refused(self::FILE . ' cannot be read. Remove it if no upgrade is unfinished.');
		}
		$fields = [];
		foreach (['base', 'from', 'back', 'head'] as $key) {
			$value = $data[$key] ?? null;
			if (!is_string($value) || $value === '') {
				throw new Refused(self::FILE . " has no {$key}. Remove it if no upgrade is unfinished.");
			}
			$fields[$key] = $value;
		}
		if (!Versions::isRelease($fields['base'])) {
			throw new Refused(self::FILE . " names no release. Remove it if no upgrade is unfinished.");
		}
		$dev = $data['dev'] ?? null;
		if ($dev !== null && !is_bool($dev)) {
			throw new Refused(self::FILE . " has a dev that is not true or false. Remove it if no upgrade is unfinished.");
		}
		return new self($fields['base'], $fields['from'], $fields['back'], $fields['head'], $dev);
	}

	public function write(string $dir): void {
		$path = "{$dir}/" . self::FILE;
		if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0750, true)) {
			throw new RuntimeException('cannot make ' . dirname($path));
		}
		$json = json_encode(['base' => $this->base, 'from' => $this->from, 'back' => $this->back, 'head' => $this->head, 'dev' => $this->dev]);
		if ($json === false || file_put_contents($path, $json . "\n") === false) {
			throw new RuntimeException("cannot write {$path}");
		}
	}

	public static function forget(string $dir): void {
		$path = "{$dir}/" . self::FILE;
		if (is_file($path) && !unlink($path)) {
			throw new RuntimeException("cannot remove {$path}");
		}
	}
}

final class Plan
{
	/**
	 * @param list<string> $versions the notes' blocks to follow, lowest first ("Development" last)
	 * @param list<Step> $commands what the upgrade runs, in order
	 * @param list<string> $warnings what the admin should know before going on
	 * @param list<string> $again how to run the tool again, to finish
	 */
	public function __construct(
		public readonly string $install,
		public readonly string $current,
		public readonly string $target,
		public readonly string $targetNote,
		public readonly UpgradeNotes $notes,
		public readonly array $versions,
		public readonly array $commands,
		public readonly string $back,
		public readonly array $warnings,
		// where the upgrade started: now, or an unfinished one's start
		public readonly Unfinished $start,
		// an unfinished upgrade goes on from where it stopped
		public readonly bool $resumed,
		// the code is at the target already: only the steps after the switch are left
		public readonly bool $atTarget,
		public readonly array $again,
		// vendor/ with the dev packages
		public readonly bool $dev,
	) {
	}

	/** @return list<string> the commands as the admin reads them */
	public function shown(): array {
		return array_map(static fn(Step $step): string => $step->shown, $this->commands);
	}

	/** @return list<string> the commands that put the tool back */
	public function restore(): array {
		$restore = [];
		foreach ($this->commands as $step) {
			if ($step->restores) {
				$restore[] = $step->shown;
			}
		}
		return $restore;
	}

	// Whether any of the versions has this step list
	public function has(string $step): bool {
		foreach ($this->versions as $version) {
			if ($this->notes->step($version, $step) !== '') {
				return true;
			}
		}
		return false;
	}
}

// Runs a plan's commands in order and stops at the first that fails
final class Upgrader
{
	/** @param list<string> $composer the command that runs composer */
	public function __construct(
		private readonly Runner $runner,
		private readonly string $dir,
		private readonly array $composer = ['composer'],
		// every command's output shown as it runs, not only a failed one's
		private readonly bool $verbose = false,
		// none shown but a failed one's, db:migrate's included
		private readonly bool $quiet = false,
	) {
	}

	/**
	 * The start is kept before the code switches and forgotten once all ran,
	 * so a run after a failure finishes the upgrade.
	 * @param resource $out
	 */
	public function run(Plan $plan, $out, Paint $paint): bool {
		$switched = $plan->atTarget;
		foreach ($plan->commands as $index => $step) {
			if ($step->switches) {
				$plan->start->write($this->dir);
			}
			fwrite($out, "\n" . $paint("==> {$step->shown}\n", Paint::CYAN));
			$command = $this->command($step->command);
			$shown = !$this->quiet && ($this->verbose || $step->shows);
			[$status, $output] = $step->from === null ? $this->exec($command, $shown) : $this->runFrom($step->from, $command, $shown);
			if ($status !== 0) {
				// the kept output of the failed command says why
				fwrite($out, $output === '' || str_ends_with($output, "\n") ? $output : "{$output}\n");
				// only the mark in red, as a refusal has it
				$mark = $paint->on ? $paint("\u{2718} Failed", Paint::RED) : 'Failed';
				fwrite($out, "\n{$mark}" . self::failed($plan, $index, $status, $switched));
				return false;
			}
			$switched = $switched || $step->switches;
		}
		Unfinished::forget($this->dir);
		return true;
	}

	/**
	 * A command run in a directory of its own that has $ref's composer.json
	 * and composer.lock, so it reads them before the code changes
	 * @param list<string> $command
	 * @return array{int, string}
	 */
	private function runFrom(string $ref, array $command, bool $shown): array {
		$files = ['composer.json', 'composer.lock'];
		$path = tempnam(sys_get_temp_dir(), 'rqwatch-upgrade-');
		if ($path === false || !unlink($path) || !mkdir($path, 0700)) {
			throw new RuntimeException('cannot make a temporary directory in ' . sys_get_temp_dir());
		}
		try {
			$git = new Git($this->dir);
			foreach ($files as $file) {
				$text = $git->run(['show', "{$ref}:{$file}"]);
				if ($text->status !== 0) {
					throw new RuntimeException("{$ref} has no {$file}");
				}
				if (file_put_contents("{$path}/{$file}", $text->out) === false) {
					throw new RuntimeException("cannot write {$path}/{$file}");
				}
			}
			return $this->exec([...$command, "--working-dir={$path}"], $shown);
		} finally {
			foreach ($files as $file) {
				if (is_file("{$path}/{$file}")) {
					unlink("{$path}/{$file}");
				}
			}
			rmdir($path);
		}
	}

	/**
	 * A command with its output shown as it runs, or kept: its exit status,
	 * and the kept output, empty when shown
	 * @param list<string> $command
	 * @return array{int, string}
	 */
	private function exec(array $command, bool $shown): array {
		return $shown ? [$this->runner->run($command), ''] : $this->runner->capture($command);
	}

	/**
	 * A step's command, composer run as the tool's composer command
	 * @param list<string> $command
	 * @return list<string>
	 */
	private function command(array $command): array {
		return ($command[0] ?? '') === 'composer' ? [...$this->composer, ...array_slice($command, 1)] : $command;
	}

	private static function failed(Plan $plan, int $index, int $status, bool $switched): string {
		$step = $plan->commands[$index];
		// Rqwatch's own commands also log why, in the Rqwatch directory
		$why = str_starts_with($step->shown, './bin/cli.php')
			? "Why: see the output of the command above, and logs/rqwatch.log in the Rqwatch directory.\n"
			: "Why: see the output of the command above.\n";
		$again = '  ' . implode("\n  ", $plan->again) . "\n";
		if (!$switched) {
			return " (exit {$status}):\n  {$step->shown}\nThe code was not changed.\n\n{$why}\n"
				. "Fix the cause, then run the upgrade again:\n{$again}\n";
		}
		return " (exit {$status}):\n  {$step->shown}\nThe code is now at {$plan->target}.\n\n{$why}\n"
			. "Fix the cause, then run the upgrade again, to finish it:\n{$again}"
			. "Or go back to the code you ran before: {$plan->back}\n"
			. "The database is not rolled back.\n\n";
	}
}

final class Upgrade
{
	public const string NOTES = 'docs/UPGRADE_NOTES.md';

	public const string TOOL = 'bin/upgrade.php';

	public const string DOCS = 'https://github.com/bilias/rqwatch/blob/master/docs/UPGRADE_NOTES.md';

	// the block of the steps on master since the last release: a master install follows it too
	public const string DEVELOPMENT = 'Development';

	// --to's name for the remote's master
	public const string MASTER = 'master';

	public function __construct(
		private readonly Git $git,
		private readonly string $remote,
	) {
	}

	/**
	 * What an upgrade would do. $to is a release tag to stop at, null for the
	 * highest release (release install) or the remote's master (master install).
	 * @throws Refused
	 */
	public function plan(?string $to, ?bool $dev = null): Plan {
		$restore = $this->checkClean();
		$head = $this->git->out(['rev-parse', 'HEAD']);
		$top = $this->git->out(['rev-parse', '--show-toplevel']);
		// an upgrade that switched the code and did not finish; back at its start, it is over
		$unfinished = Unfinished::read($top);
		if ($unfinished !== null && $unfinished->head === $head) {
			$unfinished = null;
		}
		// a failed upgrade leaves the code at or after its start; elsewhere the record is stale
		if ($unfinished !== null && $this->git->run(['merge-base', '--is-ancestor', $unfinished->head, 'HEAD'])->status !== 0) {
			$now = $this->git->out(['describe', '--tags', '--always', '--match', 'v[0-9]*']);
			throw new Refused(Unfinished::FILE . " is from an upgrade that started at {$unfinished->from},"
				. " but the code you run now ({$now}) does not come after it. Remove it if no upgrade is unfinished.");
		}
		// vendor/ stays the kind it is: as asked, as the unfinished upgrade had it, or as installed
		$dev ??= $unfinished->dev ?? self::installedDev($top);

		$branch = $this->git->run(['symbolic-ref', '-q', '--short', 'HEAD']);
		if ($branch->status === 0) {
			$name = trim($branch->out);
			if ($name !== 'master') {
				throw new Refused("The branch '{$name}' is checked out. Only a release tag or master can be upgraded.");
			}
			$install = 'master';
			$base = $this->lastRelease();
			$current = $this->git->out(['describe', '--tags', '--match', 'v[0-9]*']);
		} else {
			$current = Versions::highest($this->git->lines(['tag', '--points-at', 'HEAD'])) ?? '';
			if ($current === '') {
				throw new Refused('The checkout is not a release tag or master. Check out the release you run, or master, first.');
			}
			$install = 'release';
			$base = $current;
		}
		// the notes start where the unfinished upgrade started
		$base = $unfinished === null ? $base : $unfinished->base;
		if (Versions::major($base) < 2) {
			// 1.8.x goes on with v2.1.0's own upgrade steps; older ones go to 1.8.4 first
			$next = Versions::compare($base, 'v1.8.0') >= 0 ? '#v210' : '#older-versions';
			throw new Refused("Upgrades from {$base} are not done by this tool: follow " . self::DOCS . $next);
		}

		$tags = $this->git->lines(['tag', '-l', 'v*']);
		// a master install goes on with master, and --to=master moves a release install onto it
		$toMaster = $to === self::MASTER;
		$followsMaster = $toMaster || ($install === 'master' && $to === null);
		if ($to !== null && !$toMaster) {
			$target = $this->releaseTag($tags, $to);
			$ref = $target;
			$targetNote = 'asked for';
		} elseif (!$followsMaster) {
			$target = Versions::highest($tags) ?? $current;
			$ref = $target;
			$targetNote = 'highest release';
		} else {
			$ref = "{$this->remote}/master";
			if ($this->git->run(['rev-parse', '-q', '--verify', "refs/remotes/{$ref}"])->status !== 0) {
				throw new Refused("There is no {$ref}: run git fetch --tags {$this->remote} first.");
			}
			$target = $ref;
			$targetNote = $this->git->out(['describe', '--tags', '--match', 'v[0-9]*', $ref]);
		}

		$atTarget = $head === $this->git->out(['rev-parse', "{$ref}^{commit}"]);
		if ($atTarget && $unfinished === null) {
			throw new UpToDate("Already at {$target}: nothing to upgrade.");
		}
		if (!$atTarget && $this->git->run(['merge-base', '--is-ancestor', 'HEAD', $ref])->status !== 0) {
			if ($install === 'master' && $followsMaster) {
				// ahead of the remote's master, as a checkout with commits not pushed or fetched yet is
				if ($unfinished === null && $this->git->run(['merge-base', '--is-ancestor', $ref, 'HEAD'])->status === 0) {
					throw new UpToDate("The code you run now ({$current}) already has all of {$ref}: nothing to upgrade.\n"
						. "If master has moved on, run git fetch --tags {$this->remote} first.");
				}
				throw new Refused("{$ref} does not contain the code you run now ({$current}): master was rewritten,"
					. " or the checkout has commits of its own.\n\nIf {$ref} is what you want, run:\n"
					. "  git fetch --tags {$this->remote}\n"
					. "  git reset --hard $(git merge-base HEAD {$ref})\n"
					. "  git checkout {$ref} -- " . self::TOOL . "\n"
					. '  php ' . self::TOOL);
			}
			throw new Refused("{$target} does not contain the code you run now ({$current}). The tool never downgrades.");
		}

		$notes = $this->notes();
		$targetRelease = Versions::isRelease($target) ? $target : null;
		$versions = $notes->between($base, $targetRelease);
		if ($targetRelease === null && $notes->has(self::DEVELOPMENT)) {
			$versions[] = self::DEVELOPMENT;
		}
		foreach ($versions as $version) {
			if ($notes->step($version, 'Upgrade') !== '') {
				throw new Refused("{$version} has its own upgrade steps: follow " . self::DOCS);
			}
		}
		$warnings = [];
		if ($targetRelease !== null && !$notes->has($targetRelease)) {
			$warnings[] = "The upgrade notes have no section for {$targetRelease}: check " . self::DOCS;
		}
		if ($install === 'release' && $toMaster) {
			// the switch moves the local master branch to the remote's: none of its own commits may be lost
			if ($this->git->run(['rev-parse', '-q', '--verify', 'refs/heads/master'])->status === 0
				&& $this->git->run(['merge-base', '--is-ancestor', 'refs/heads/master', $ref])->status !== 0) {
				throw new Refused("The local master branch has commits that {$ref} does not have. Move them elsewhere first.");
			}
			$warnings[] = "From now on this install follows master: later upgrades go to {$ref}.";
		}

		if ($install === 'master' && $followsMaster) {
			$switch = new Step(['git', 'merge', '--ff-only', $ref], "git merge --ff-only {$ref}", true);
		} elseif ($toMaster) {
			$switch = new Step(['git', 'checkout', '-B', 'master', $ref], "git checkout -B master {$ref}", true);
		} else {
			$switch = new Step(['git', '-c', 'advice.detachedHead=false', 'checkout', $target], "git checkout {$target}", true);
		}
		$noDev = $dev ? [] : ['--no-dev'];
		$platform = ['composer', 'check-platform-reqs', ...$noDev, '--lock'];
		$commands = [
			// the new version's PHP requirements, from its own lock file, before anything changes
			new Step($platform, implode(' ', $platform) . " (for {$target})", from: $ref),
			...$restore,
			...($atTarget ? [] : [$switch]),
			new Step(['composer', 'install', ...$noDev, '--no-interaction', '--optimize-autoloader'],
				implode(' ', ['composer', 'install', ...$noDev, '--optimize-autoloader'])),
			// with the PHP that runs this tool; it lists the migrations it applied
			new Step([PHP_BINARY, 'bin/cli.php', 'db:migrate'], './bin/cli.php db:migrate', shows: true),
		];
		$start = $unfinished ?? new Unfinished(
			$base,
			$current,
			$install === 'master' ? "git checkout --detach {$head}" : "git checkout {$current}",
			$head,
			$dev,
		);
		$again = ["git checkout {$this->remote}/master -- " . self::TOOL, 'php ' . self::TOOL];

		return new Plan($install, $current, $target, $targetNote, $notes, $versions, $commands, $start->back, $warnings,
			$start, $unfinished !== null, $atTarget, $again, $dev);
	}

	// Whether the installed vendor/ has the dev packages, as Composer 2 records it; none yet is production
	private static function installedDev(string $top): bool {
		$path = "{$top}/vendor/composer/installed.json";
		if (!is_file($path)) {
			return false;
		}
		$text = file_get_contents($path);
		/** @var mixed $data */
		$data = $text === false ? null : json_decode($text, true);
		$dev = is_array($data) ? ($data['dev'] ?? null) : null;
		if (!is_bool($dev)) {
			throw new Refused('vendor/composer/installed.json does not say whether the dev packages are installed. Give --dev or --no-dev.');
		}
		return $dev;
	}

	// The notes of the remote's master: they hold every version, the newest included
	public function notes(): UpgradeNotes {
		$result = $this->git->run(['show', "{$this->remote}/master:" . self::NOTES]);
		if ($result->status !== 0) {
			throw new Refused("Cannot read the upgrade notes from {$this->remote}/master: run git fetch --tags {$this->remote} first.");
		}
		$notes = UpgradeNotes::parse($result->out);
		// with headings at another level no version is found, and no step would be shown or asked
		if (!$notes->hasReleases()) {
			throw new Refused("The upgrade notes on {$this->remote}/master could not be read: they have no version sections,"
				. ' so their steps cannot be shown. Nothing was changed.');
		}
		return $notes;
	}

	/**
	 * No local changes but master's copy of this tool; the commands that put
	 * the tool back as the current version has it, before the code is switched.
	 * @return list<Step>
	 */
	private function checkClean(): array {
		$changed = $this->git->lines(['diff', '--name-only', 'HEAD', '--']);
		$restore = [];
		if (in_array(self::TOOL, $changed, true) && $this->isRemoteTool()) {
			$changed = array_values(array_diff($changed, [self::TOOL]));
			$restore = $this->git->run(['cat-file', '-e', 'HEAD:' . self::TOOL])->status === 0
				? [new Step(['git', 'checkout', 'HEAD', '--', self::TOOL], 'git checkout HEAD -- ' . self::TOOL, restores: true)]
				: [
					new Step(['git', 'rm', '-q', '--cached', self::TOOL], 'git rm -q --cached ' . self::TOOL, restores: true),
					new Step(['rm', '-f', self::TOOL], 'rm ' . self::TOOL, restores: true),
				];
		}
		if ($changed !== []) {
			// git's own words, with its hints; untracked files are left out, they do not block the upgrade
			$status = $this->git->out(['status', '--untracked-files=no']);
			$allowed = $restore === [] ? '' : "\n\n" . self::TOOL . " is master's copy of the upgrade tool: that change is allowed.";
			throw new Refused("The checkout has local changes. Commit, stash or undo them first.\n\n{$status}{$allowed}");
		}
		return $restore;
	}

	// The tool in the checkout is the remote master's copy, as fetched
	private function isRemoteTool(): bool {
		$fetched = $this->git->run(['rev-parse', '-q', '--verify', "{$this->remote}/master:" . self::TOOL]);
		$local = $this->git->run(['hash-object', self::TOOL]);
		return $fetched->status === 0 && $local->status === 0 && trim($fetched->out) === trim($local->out);
	}

	// The highest release tag the checked-out code contains
	private function lastRelease(): string {
		$tag = Versions::highest($this->git->lines(['tag', '--merged', 'HEAD', '-l', 'v*']));
		if ($tag === null) {
			throw new Refused('The checkout contains no release tag. Run git fetch --tags ' . $this->remote . ' first.');
		}
		return $tag;
	}

	/**
	 * The tag of $tags that $wanted names; the tag's own text is used from here on.
	 * @param list<string> $tags
	 */
	private function releaseTag(array $tags, string $wanted): string {
		foreach (Versions::releases($tags) as $tag) {
			if ($tag === $wanted) {
				return $tag;
			}
		}
		// the example is the highest release there is, so it never goes stale
		$like = Versions::highest($tags) ?? 'vX.Y.Z';
		throw new Refused("There is no release {$wanted}. Run git fetch --tags {$this->remote}, or give a tag like {$like}.");
	}
}

// What the admin asked for on the command line
final class Options
{
	public function __construct(
		public readonly bool $check = false,
		public readonly bool $fetch = true,
		public readonly ?string $to = null,
		public readonly string $remote = 'origin',
		public readonly ?bool $dev = null,
		public readonly bool $verbose = false,
		public readonly bool $yes = false,
		// nothing printed unless the run fails, then all of it
		public readonly bool $quiet = false,
	) {
	}
}

final class Cli
{
	public const string USAGE = <<<'TXT'
		Usage: php bin/upgrade.php [--check] [--to=vX.Y.Z|master] [--remote=NAME] [--no-fetch] [-y] [-v|-q]

		Run it from the Rqwatch directory, as the owner of its files. It fetches
		from the remote first, and runs only as the remote master's copy of
		itself: it takes that copy when this one differs. On 2.2.1 and older,
		take it once by hand:

		  git fetch --tags origin
		  git checkout origin/master -- bin/upgrade.php

		It upgrades to the latest release (or master, on a master install).
		It asks first when there are steps to do before upgrading. Composer and
		the database migrations run with the PHP that runs it: with several PHP
		versions, run it as e.g. php84 bin/upgrade.php.

		  --check         only show the upgrade: versions, steps and commands
		  --to=vX.Y.Z     stop at this release instead of the latest
		  --to=master     go to the remote's master: the install then follows master
		  --remote=NAME   the git remote of Rqwatch (default: origin)
		  --no-fetch      use what was fetched before, and run this copy of the tool
		  --dev           install the dev packages too
		  --no-dev        leave the dev packages out (default, unless they are installed)
		  -y, --yes       answer yes to the Before upgrading question
		  -v, --verbose   show the output of every command
		                  (default: only db:migrate's, and a failed command's)
		  -q, --quiet     print nothing unless it fails, then all of it (for cron)
		  -h, --help      this text

		TXT;

	/**
	 * Runs the tool; the exit status: 0 done or nothing to do, 1 refused,
	 * stopped or failed, 2 wrong usage.
	 * @param array<array-key, mixed> $argv as the script got it, its name first
	 * @param resource $in the admin's answers
	 * @param resource $out
	 * @param string|null $tool this tool's file, compared with the remote master's
	 * @param list<string>|null $composer the command that runs composer; null finds it in the PATH
	 */
	public static function main(array $argv, string $dir, $in, $out, Runner $runner, ?string $tool = null, ?array $composer = null): int {
		$check = false;
		$fetch = true;
		$to = null;
		$remote = 'origin';
		$dev = null;
		$verbose = false;
		$yes = false;
		$quiet = false;
		foreach (array_slice($argv, 1) as $arg) {
			if (!is_string($arg)) {
				fwrite($out, "An argument is not text.\n\n" . self::USAGE);
				return 2;
			}
			if ($arg === '-h' || $arg === '--help') {
				fwrite($out, self::USAGE);
				return 0;
			} elseif ($arg === '--check') {
				$check = true;
			} elseif ($arg === '--no-fetch') {
				$fetch = false;
			} elseif ($arg === '-y' || $arg === '--yes') {
				$yes = true;
			} elseif ($arg === '-v' || $arg === '--verbose') {
				$verbose = true;
			} elseif ($arg === '-q' || $arg === '--quiet') {
				$quiet = true;
			} elseif (str_starts_with($arg, '--to=')) {
				$to = substr($arg, 5);
			} elseif (str_starts_with($arg, '--remote=')) {
				$remote = substr($arg, 9);
			} elseif ($arg === '--dev' || $arg === '--no-dev') {
				$wanted = $arg === '--dev';
				if ($dev !== null && $dev !== $wanted) {
					fwrite($out, "Give --dev or --no-dev, not both.\n\n" . self::USAGE);
					return 2;
				}
				$dev = $wanted;
			} else {
				fwrite($out, "Unknown argument: {$arg}\n\n" . self::USAGE);
				return 2;
			}
		}
		if ($quiet && $verbose) {
			fwrite($out, "Give -q or -v, not both.\n\n" . self::USAGE);
			return 2;
		}
		$options = new Options($check, $fetch, $to, $remote, $dev, $verbose, $yes, $quiet);
		if (!$quiet) {
			return self::run($argv, $dir, $in, $out, $runner, $tool, $composer, $options);
		}
		// for cron: a run that ends well prints nothing, one that does not prints all it would have
		$buffer = fopen('php://memory', 'w+');
		if ($buffer === false) {
			fwrite($out, "Error: no memory stream for -q\n");
			return 1;
		}
		$status = self::run($argv, $dir, $in, $buffer, $runner, $tool, $composer, $options);
		if ($status !== 0) {
			rewind($buffer);
			stream_copy_to_stream($buffer, $out);
		}
		fclose($buffer);
		return $status;
	}

	/**
	 * The run itself, after the options; its exit status
	 * @param array<array-key, mixed> $argv as the script got it, its name first
	 * @param resource $in
	 * @param resource $out
	 * @param list<string>|null $composer
	 */
	private static function run(array $argv, string $dir, $in, $out, Runner $runner, ?string $tool, ?array $composer, Options $options): int {
		$remote = $options->remote;
		try {
			// the user first: git refuses a checkout another user owns, which reads as the wrong place
			self::checkUser($dir);
			$git = new Git($dir);
			self::checkPlace($git, $dir);
			$remote = self::remote($git, $remote);
			if ($options->fetch) {
				self::fetch($git, $remote);
				if (!self::isMastersTool($git, $remote, $tool ?? __FILE__)) {
					return self::takeMastersTool($git, $remote, $argv, $out, $runner, $options->quiet);
				}
			}
			$plan = (new Upgrade($git, $remote))->plan($options->to, $options->dev);
		} catch (UpToDate $e) {
			fwrite($out, $e->getMessage() . "\n");
			return 0;
		} catch (Refused $e) {
			self::refused($out, $e->getMessage());
			return 1;
		} catch (RuntimeException $e) {
			fwrite($out, 'Error: ' . $e->getMessage() . "\n");
			return 1;
		}

		if ($options->check) {
			fwrite($out, self::report($plan, $dir, Paint::for($out)));
			return 0;
		}
		return self::upgrade($plan, $dir, $in, $out, $runner, $composer, $options);
	}

	/**
	 * The upgrade itself: the Before steps and the question when there are
	 * any, the commands, then the After steps and the Optional links.
	 * @param resource $in
	 * @param resource $out
	 * @param list<string>|null $composer
	 */
	private static function upgrade(Plan $plan, string $dir, $in, $out, Runner $runner, ?array $composer, Options $options): int {
		try {
			$composer ??= self::composer((string) getenv('PATH'), PHP_BINARY);
		} catch (Refused $e) {
			self::refused($out, $e->getMessage());
			return 1;
		}
		if (!$runner->works([...$composer, '--version'])) {
			self::refused($out, 'composer does not run here. Install it, or put it in the PATH, first.');
			return 1;
		}
		$paint = Paint::for($out);
		fwrite($out, self::summary("Rqwatch upgrade.\n", $plan, $dir, $paint));
		if ($plan->atTarget) {
			// the Before steps were answered when this upgrade started
			fwrite($out, "\n" . $paint("Finishing the upgrade from {$plan->start->from} to {$plan->target}.\n", Paint::GREEN));
		} elseif ($plan->has('Before upgrading')) {
			fwrite($out, self::steps('Before upgrading', $plan, true, $paint));
			if ($options->yes) {
				// the steps stay on the screen and in a log of the run
				fwrite($out, "\n" . $paint('Have you done the "Before upgrading" steps above?', Paint::QUESTION) . " yes (-y)\n");
			} elseif (!self::confirm($in, $out, stream_isatty($in))) {
				fwrite($out, $paint("Stopped: nothing was changed.\n", Paint::RED));
				return 1;
			}
		}
		try {
			if (!(new Upgrader($runner, $dir, $composer, $options->verbose, $options->quiet))->run($plan, $out, $paint)) {
				return 1;
			}
		} catch (RuntimeException $e) {
			fwrite($out, $paint('Error: ' . $e->getMessage() . "\n", Paint::RED));
			return 1;
		}
		fwrite($out, "\n" . $paint("Upgraded to {$plan->target}.\n", Paint::GREEN));
		if ($plan->has('After upgrading')) {
			fwrite($out, self::steps('After upgrading', $plan, true, $paint));
		}
		if ($plan->has('Optional')) {
			fwrite($out, self::steps('Optional', $plan, false, $paint));
		}
		fwrite($out, "\nTo go back to the code you ran before: {$plan->back}\n"
			. "The database is not rolled back.\n\n");
		return 0;
	}

	/**
	 * Whether the admin has done the Before steps: only "y" or "yes" says so,
	 * and without a terminal there is no one to ask.
	 * @param resource $in
	 * @param resource $out
	 */
	public static function confirm($in, $out, bool $terminal): bool {
		if (!$terminal) {
			self::refused($out, 'The steps above come before the upgrade, and there is no terminal to ask whether they are done.'
				. ' Run it in a terminal, or with -y once they are done.');
			return false;
		}
		$paint = Paint::for($out);
		fwrite($out, "\n" . $paint('Have you done the "Before upgrading" steps above?', Paint::QUESTION) . ' [y/N] ');
		$answer = fgets($in);
		return $answer !== false && in_array(strtolower(trim($answer)), ['y', 'yes'], true);
	}

	/** @param resource $out */
	private static function refused($out, string $message): void {
		$paint = Paint::for($out);
		$mark = $paint->on ? $paint("\u{2718} Refused:", Paint::RED) : 'Refused:';
		fwrite($out, "{$mark} {$message}\n");
	}

	public static function report(Plan $plan, string $dir, ?Paint $paint = null): string {
		$paint ??= new Paint(false);
		$text = self::summary("Rqwatch upgrade check: nothing is changed.\n", $plan, $dir, $paint);
		$text .= self::steps('Before upgrading', $plan, true, $paint);
		$text .= "\n" . $paint("=== Upgrade ===\n", Paint::YELLOW) . "These commands would run:\n  " . implode("\n  ", $plan->shown()) . "\n";
		$text .= self::steps('After upgrading', $plan, true, $paint);
		$text .= self::steps('Optional', $plan, true, $paint);
		$text .= "\nAfter the upgrade, to go back to the code you run now: {$plan->back}\n"
			. "The database is not rolled back.\n";
		$restore = $plan->restore();
		if ($restore !== []) {
			$text .= "\nTo undo the checkout of " . Upgrade::TOOL . " without upgrading:\n  " . implode("\n  ", $restore) . "\n";
		}
		return $text . "\n";
	}

	private static function summary(string $title, Plan $plan, string $dir, Paint $paint): string {
		$text = $paint($title, Paint::TITLE) . "\n"
			. $paint("Install:  {$dir} ({$plan->install}" . ($plan->dev ? ', with dev packages' : '') . ")\n"
				. "Current:  {$plan->current}" . ($plan->resumed ? " (the upgrade from {$plan->start->from} is not finished)" : '') . "\n"
				. "Target:   {$plan->target} ({$plan->targetNote})\n"
				. 'Versions: ' . ($plan->versions === [] ? 'none with notes' : implode(', ', $plan->versions)) . "\n", Paint::GREEN);
		foreach ($plan->warnings as $warning) {
			$text .= $paint("Warning:  {$warning}\n", Paint::YELLOW);
		}
		return $text;
	}

	// A step list of each version: its text, or only a link to it
	private static function steps(string $step, Plan $plan, bool $full, Paint $paint): string {
		$text = "\n" . $paint("=== {$step} ===\n", Paint::YELLOW);
		$found = false;
		foreach ($plan->versions as $version) {
			$steps = $plan->notes->step($version, $step);
			if ($steps === '') {
				continue;
			}
			$found = true;
			$title = $version === Upgrade::DEVELOPMENT ? Upgrade::DEVELOPMENT . ' (may already be done)' : $version;
			$link = Upgrade::DOCS . '#' . strtolower(str_replace('.', '', $version));
			$text .= $full ? "-- {$title} ({$link}) --\n{$steps}\n" : "{$title}: {$link}\n";
		}
		return $found ? $text : $text . "None.\n";
	}

	// What the remote has now: its releases and its master
	private static function fetch(Git $git, string $remote): void {
		$result = $git->run(['fetch', '--tags', '--quiet', $remote]);
		if ($result->status !== 0) {
			throw new Refused("git fetch --tags {$remote} failed:\n" . trim($result->err)
				. "\n\nFix that, or run it with --no-fetch to use what was fetched before.");
		}
	}

	// Whether this is the remote master's copy of the tool, which knows the newest versions and their steps
	private static function isMastersTool(Git $git, string $remote, string $tool): bool {
		$master = $git->run(['rev-parse', '-q', '--verify', "{$remote}/master:" . Upgrade::TOOL]);
		if ($master->status !== 0) {
			// a remote master without the tool has none to compare with
			return true;
		}
		$self = $git->run(['hash-object', $tool]);
		return $self->status === 0 && trim($self->out) === trim($master->out);
	}

	/**
	 * Takes the remote master's copy of the tool and hands over to it, with
	 * the same PHP and arguments and no second fetch; its exit status
	 * @param array<array-key, mixed> $argv
	 * @param resource $out
	 */
	private static function takeMastersTool(Git $git, string $remote, array $argv, $out, Runner $runner, bool $quiet): int {
		$args = self::knownOptions($argv);
		$git->out(['checkout', "{$remote}/master", '--', Upgrade::TOOL]);
		// with -q the new copy prints its own failure, and only that
		if (!$quiet) {
			fwrite($out, "Took {$remote}/master's copy of the upgrade tool; running it.\n\n");
		}
		return $runner->handOver([PHP_BINARY, Upgrade::TOOL, ...$args, '--no-fetch']);
	}

	/**
	 * The arguments handed to master's copy: each an option this tool knows,
	 * with a value of the form it takes. No shell runs them, and only the
	 * tool reads them.
	 * @param array<array-key, mixed> $argv as the script got it, its name first
	 * @return list<string>
	 * @psalm-taint-escape shell
	 */
	public static function knownOptions(array $argv): array {
		$options = [];
		foreach (array_slice($argv, 1) as $arg) {
			if (!is_string($arg) || preg_match('/^(?:--check|--no-fetch|--dev|--no-dev|-y|--yes|-v|--verbose|-q|--quiet|--to=[A-Za-z0-9.]+|--remote=[A-Za-z0-9._\/-]+)$/D', $arg) !== 1) {
				throw new Refused('Not an option to hand over: ' . (is_string($arg) ? $arg : get_debug_type($arg)));
			}
			$options[] = $arg;
		}
		return $options;
	}

	// The Rqwatch checkout itself, not a directory inside it or another repository
	private static function checkPlace(Git $git, string $dir): void {
		$top = $git->run(['rev-parse', '--show-toplevel']);
		$real = realpath($dir);
		if ($top->status !== 0 || $real === false || realpath(trim($top->out)) !== $real || !is_file("{$real}/bin/cli.php")) {
			throw new Refused('Run it from the Rqwatch directory, e.g. cd /var/www/html/rqwatch');
		}
	}

	/*
	 As the owner of the Rqwatch directory: what the upgrade writes (git,
	 vendor/, tmp/) stays the owner's. Root runs it where root owns the
	 directory, and there composer is told that root is meant.
	*/
	private static function checkUser(string $dir): void {
		if (!function_exists('posix_geteuid')) {
			return;
		}
		$uid = posix_geteuid();
		$owner = fileowner($dir);
		$refusal = self::userRefusal($uid, $owner === false ? null : $owner, $dir);
		if ($refusal !== null) {
			throw new Refused($refusal);
		}
		if ($uid === 0) {
			putenv('COMPOSER_ALLOW_SUPERUSER=1');
		}
	}

	/**
	 * The command that runs composer with this PHP, so the requirements are
	 * checked and the packages installed for the PHP that runs db:migrate:
	 * the first composer in $path, if it is a PHP script (composer.phar, or
	 * a distribution's composer).
	 * @return list<string>
	 * @throws Refused
	 */
	public static function composer(string $path, string $php): array {
		foreach (explode(PATH_SEPARATOR, $path) as $dir) {
			$file = self::composerIn($dir);
			if ($file === null || !is_file($file) || !is_executable($file)) {
				continue;
			}
			$handle = fopen($file, 'r');
			$first = $handle === false ? false : fgets($handle);
			if ($handle !== false) {
				fclose($handle);
			}
			if (is_string($first) && (str_starts_with($first, '<?php') || (str_starts_with($first, '#!') && str_contains($first, 'php')))) {
				return [$php, $file];
			}
			throw new Refused("{$file} is not a PHP script, so it cannot run with the PHP of this tool ({$php})."
				. " Put Composer's composer.phar in the PATH as composer.");
		}
		throw new Refused('composer is not in the PATH. Install it, or put it in the PATH, first.');
	}

	/**
	 * A PATH entry's composer, only in an absolute directory: a relative entry,
	 * the empty one too, is the current directory, which is not where composer
	 * is looked for. Not tainted: PATH is the admin's own environment, as the
	 * config files are, and the file found there is run as composer.
	 * @psalm-taint-escape input
	 */
	private static function composerIn(string $dir): ?string {
		return str_starts_with($dir, '/') ? "{$dir}/composer" : null;
	}

	// Why this user may not run the upgrade here, null when it may: only the directory's owner may
	public static function userRefusal(int $uid, ?int $owner, string $dir): ?string {
		if ($owner === null || $owner === $uid) {
			return null;
		}
		$user = function_exists('posix_getpwuid') ? posix_getpwuid($owner) : false;
		$name = $user === false ? (string) $owner : $user['name'];
		$why = $uid === 0 ? ': files root writes there would stay root\'s' : '';
		return "Run it as {$name}, the owner of {$dir}{$why}.";
	}

	// The remote's own name from git, so nothing typed goes into a git command
	private static function remote(Git $git, string $wanted): string {
		foreach ($git->lines(['remote']) as $remote) {
			if ($remote === $wanted) {
				return $remote;
			}
		}
		throw new Refused("There is no git remote '{$wanted}'. Give the remote of Rqwatch with --remote=NAME.");
	}
}

// Run only as a script, not when a test loads the classes
$script = $_SERVER['SCRIPT_FILENAME'] ?? null;
if (PHP_SAPI === 'cli' && is_string($script) && realpath($script) === __FILE__) {
	// mixed, as tests/Unit/Core/KernelTest.php reads it: PHPStan does not know
	// $argv in a script, and Psalm and PHPStan type $_SERVER['argv'] apart
	/** @var mixed $given */
	$given = $_SERVER['argv'] ?? null;
	$cwd = getcwd();
	$cwd = $cwd === false ? '.' : $cwd;
	exit(Cli::main(is_array($given) ? $given : [], $cwd, STDIN, STDOUT, new ProcessRunner($cwd)));
}
