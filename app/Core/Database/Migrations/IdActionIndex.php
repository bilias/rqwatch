<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Core\Database\Migrations;

use Illuminate\Database\Schema\Blueprint;

use App\Configuration\AppConfig;
use App\Inventory\Migrations;

use Symfony\Component\Console\Output\OutputInterface;

use RuntimeException;
use Throwable;

final class IdActionIndex extends AbstractMigration {

	protected const string MIGRATION_NAME = Migrations::ID_ACTION_INDEX;

	private const string INDEX_ID_ACTION = 'id_action_index';

	#[\Override]
	public function run(int $batch, int $sleep, bool $force, OutputInterface $output): bool {
		$this->ensureMigrationsTable();

		$name = $this->getName();
		$descr = $this->getDescr();
		$details = "'{$descr}' ($name)";

		// completed and verified
		if ($this->isApplied()) {
			$output->writeln("<comment>Migration $details is already recorded\n</comment>");
			return true;
		}

		/*
		 Superseded: id_action_index was measured dead and is dropped by
		 DropMailLogIndexes. Recording COMPLETED here rather than running
		 keeps db:migrate from creating an index the next migration removes.
		 Deliberately ignores $force -- a forced run would otherwise rebuild
		 it under TOI every time.
		*/
		/** @psalm-suppress RedundantCondition superseded: always set while Migrations::SUPERSEDED lists this migration */
		// @phpstan-ignore isset.offset (superseded: always set while Migrations::SUPERSEDED lists this migration)
		if (isset(Migrations::SUPERSEDED[self::MIGRATION_NAME])) {
			$superseded_by = Migrations::SUPERSEDED[self::MIGRATION_NAME];

			// @phpstan-ignore booleanNot.alwaysTrue (isApplied() already returned at the top of run())
			if (!$this->isApplied()) {
				$this->recordMigrationStatus(Migrations::STATUS_COMPLETED);
			}

			$output->writeln(
				"<comment>Migration $details is superseded by "
				. Migrations::MIGRATION_DESCR[$superseded_by]
				. " ($superseded_by), skipped\n</comment>"
			);

			return true;
		}

		// @phpstan-ignore deadCode.unreachable (superseded: run() returns above while Migrations::SUPERSEDED lists this migration)
		if ($this->verifySchema()) {
			$output->writeln("<comment>Migration $details exists, recording status\n</comment>");
			$this->recordMigrationStatus(Migrations::STATUS_COMPLETED);
			return true;
		}

		$this->fileLogger->info("Starting migration $name");
		$output->writeln("<comment>Starting migration $details</comment>");
		$output->writeln("<question>This will take some time, please be patient</question>");

		try {
			// create table if does not exist, then check and throw if not exist
			$this->recordMigrationStatus(Migrations::STATUS_RUNNING);

			$this->runMigration();
			$this->recordMigrationStatus(Migrations::STATUS_COMPLETED);
		} catch (Throwable $e) {
			$this->fileLogger->error(
				"Migration $name failed: " . $e->getMessage()
			);

			$output->writeln(
				"<error>Migration $details failed: {$e->getMessage()}</error>"
			);

			$this->recordMigrationFailed();

			return false;
		}

		$this->fileLogger->info("Migration $name completed");
		$output->writeln("<comment>Migration $details completed\n</comment>");
		return true;
	}

	// @phpstan-ignore method.unused (superseded: only called from run()'s unreachable tail)
	private function runMigration(): void {
		$this->createIdActionIndex();

		if (!$this->hasIndex(AppConfig::MAIL_LOGS_TABLE, self::INDEX_ID_ACTION)) {
			throw new RuntimeException(
				"Failed to create " . self::INDEX_ID_ACTION . " index"
			);
		}
	}

	#[\Override]
	protected function verifySchema(): bool {
		/** @psalm-suppress RedundantCondition superseded: always set while Migrations::SUPERSEDED lists this migration */
		// @phpstan-ignore isset.offset (superseded: always set while Migrations::SUPERSEDED lists this migration)
		if (isset(Migrations::SUPERSEDED[self::MIGRATION_NAME])) {
			return true;
		}

		// @phpstan-ignore deadCode.unreachable (superseded: verifySchema() returns true above)
		return $this->hasIndex(
			AppConfig::MAIL_LOGS_TABLE,
			self::INDEX_ID_ACTION
		);
	}

	private function createIdActionIndex(): void {
		$this->alterTable(
			AppConfig::MAIL_LOGS_TABLE,
			function (Blueprint $table) {
				$table->index(
					['id', 'action'],
					self::INDEX_ID_ACTION
				);
			}
		);
	}

}
