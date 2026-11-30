<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace Tests\Unit;

use Exception;

// Helper::failRequest()'s message and status, thrown by the test seam in place of sending them and exiting
final class RequestRefused extends Exception
{
	public function __construct(public readonly string $said, public readonly int $status) {
		parent::__construct("Request refused: {$status} {$said}");
	}
}
