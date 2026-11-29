<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 ImpersonationProcessor: while an admin is logged in as a user, each log
 line's context ends with impersonated_by, the admin's username, whatever the
 caller put there; otherwise a line is as it was logged.
*/

namespace Tests\Unit\Core;

use App\Core\Logging\ImpersonationProcessor;
use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\Unit\UnitTestCase;

final class ImpersonationProcessorTest extends UnitTestCase
{
	/**
	 * @param array<string, mixed> $context
	 * @return array<array-key, mixed> the context after the processor
	 */
	private static function context(array $context): array {
		$record = new LogRecord(new DateTimeImmutable(), 'file_logger', Level::Info, 'Mail released', $context);
		$processed = (new ImpersonationProcessor())($record);
		self::assertSame('Mail released', $processed->message);
		return $processed->context;
	}

	public function testNobodyImpersonated(): void {
		$this->assertSame([], self::context([]));
		$this->assertSame(['qid' => 'Q1'], self::context(['qid' => 'Q1']));
	}

	public function testAdminNamed(): void {
		ImpersonationProcessor::actingAdmin('root');
		$this->assertSame(['impersonated_by' => 'root'], self::context([]));
		$this->assertSame(['qid' => 'Q1', 'email' => 'bob@example.org', 'impersonated_by' => 'root'], self::context(['qid' => 'Q1', 'email' => 'bob@example.org']));
	}

	// not a caller's to set
	public function testCallersValueReplaced(): void {
		ImpersonationProcessor::actingAdmin('root');
		$this->assertSame(['impersonated_by' => 'root', 'qid' => 'Q1'], self::context(['impersonated_by' => 'nobody', 'qid' => 'Q1']));
	}

	// the next request is the user's own again
	public function testEnds(): void {
		ImpersonationProcessor::actingAdmin('root');
		ImpersonationProcessor::actingAdmin(null);
		$this->assertSame(['qid' => 'Q1'], self::context(['qid' => 'Q1']));
	}

	// a test's admin does not reach the next test (UnitTestCase::tearDown())
	public function testTearDownEndsIt(): void {
		ImpersonationProcessor::actingAdmin('root');
		$this->tearDown();
		$this->setUp();
		$this->assertSame([], self::context([]));
	}
}
