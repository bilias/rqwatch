<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace Tests\Unit\Services;

use App\Services\ReleaseResult;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\UnitTestCase;

final class ReleaseResultTest extends UnitTestCase
{
	/** @return array<string, array{list<string>, list<string>, bool, bool}> sent, failed, complete, partial */
	public static function results(): array {
		return [
			'every address' => [['alice@example.org', 'bob@example.org'], [], true, false],
			'some' => [['alice@example.org'], ['bob@example.org'], false, true],
			'none' => [[], ['alice@example.org', 'bob@example.org'], false, false],
			'refused before sending' => [[], [], false, false],
		];
	}

	/**
	 * @param list<string> $sent
	 * @param list<string> $failed
	 */
	#[DataProvider('results')]
	public function testKinds(array $sent, array $failed, bool $complete, bool $partial): void {
		$result = new ReleaseResult($sent, $failed);
		$this->assertSame([$sent, $failed, $complete, $partial], [$result->sent, $result->failed, $result->complete(), $result->partial()]);
	}

	public function testNothingByDefault(): void {
		$result = new ReleaseResult();
		$this->assertSame([[], [], false, false], [$result->sent, $result->failed, $result->complete(), $result->partial()]);
	}
}
