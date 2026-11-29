<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Core\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Override;

/*
 While an admin is logged in as a user ("Login as"), every log line of the
 request names the admin too: the session holds the user's name and address,
 so a release or a map entry made then would read as the user's own.

 The base Controller says who the admin is for each request, from the
 session; both loggers add it to a line's context as impersonated_by.
*/
final class ImpersonationProcessor implements ProcessorInterface
{
	// the admin logged in as the user of this request; null when the user is themself
	private static ?string $admin = null;

	public static function actingAdmin(?string $username): void {
		self::$admin = $username;
	}

	#[Override]
	public function __invoke(LogRecord $record): LogRecord {
		if (self::$admin === null) {
			return $record;
		}

		// last in the line, and not a caller's to set
		return $record->with(context: array_merge($record->context, ['impersonated_by' => self::$admin]));
	}
}
