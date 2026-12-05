<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace Tests\Unit\Upgrade;

use RqwatchUpgrade\Runner;

require_once __DIR__ . '/../../../bin/upgrade.php';

// keeps the commands the upgrade would run, and fails the one asked to; a
// kept command's output is "output of" and the command
final class RecordingRunner implements Runner
{
	/** @var list<list<string>> a --working-dir given as --working-dir=TMP */
	public array $ran = [];

	/** @var list<string> each --working-dir */
	public array $workDirs = [];

	/** @var list<array{string, string}> composer.json and composer.lock in each --working-dir */
	public array $composerFiles = [];

	/** @var list<bool> for each command, whether its output was shown as it ran, or kept */
	public array $shown = [];

	/** @var list<list<string>> the commands the terminal was handed over to */
	public array $handedOver = [];

	// the exit status of a command handed the terminal
	public int $handOverStatus = 0;

	/** @param int|null $failAt the index of the command that fails, null for none */
	public function __construct(
		private readonly bool $works = true,
		private readonly ?int $failAt = null,
	) {
	}

	#[\Override]
	public function run(array $command): int {
		$this->shown[] = true;
		return $this->record($command);
	}

	#[\Override]
	public function handOver(array $command): int {
		$this->handedOver[] = $command;
		return $this->handOverStatus;
	}

	#[\Override]
	public function capture(array $command): array {
		$this->shown[] = false;
		$status = $this->record($command);
		return [$status, 'output of ' . implode(' ', $command)];
	}

	#[\Override]
	public function works(array $command): bool {
		return $this->works;
	}

	/** @param list<string> $command */
	private function record(array $command): int {
		$ran = [];
		foreach ($command as $arg) {
			if (str_starts_with($arg, '--working-dir=')) {
				$dir = substr($arg, strlen('--working-dir='));
				$this->workDirs[] = $dir;
				$this->composerFiles[] = [(string) file_get_contents("{$dir}/composer.json"), (string) file_get_contents("{$dir}/composer.lock")];
				$arg = '--working-dir=TMP';
			}
			$ran[] = $arg;
		}
		$this->ran[] = $ran;
		return count($this->ran) - 1 === $this->failAt ? 1 : 0;
	}
}
