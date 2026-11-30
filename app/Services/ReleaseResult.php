<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Services;

/*
 Whom a release reached. It sends one mail per address, so some can get it
 while the mail server refuses others. Both lists hold only addresses the
 caller asked to release to.
*/
final readonly class ReleaseResult
{
	/**
	 * @param list<string> $sent the addresses the mail was sent to
	 * @param list<string> $failed those it could not be sent to
	 */
	public function __construct(public array $sent = [], public array $failed = []) {
	}

	// every address got it
	public function complete(): bool {
		return $this->sent !== [] && $this->failed === [];
	}

	// some got it, the others did not
	public function partial(): bool {
		return $this->sent !== [] && $this->failed !== [];
	}
}
