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

// keeps the commands the upgrade would run, and fails the one asked to
final class RecordingRunner implements Runner
{
	/** @var list<list<string>> */
	public array $ran = [];

	/** @param int|null $failAt the index of the command that fails, null for none */
	public function __construct(
		private readonly bool $works = true,
		private readonly ?int $failAt = null,
	) {
	}

	#[\Override]
	public function run(array $command): int {
		$this->ran[] = $command;
		return count($this->ran) - 1 === $this->failAt ? 1 : 0;
	}

	#[\Override]
	public function works(array $command): bool {
		return $this->works;
	}
}
