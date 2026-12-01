<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Core\Database\Migrations;

use App\Inventory\Migrations;

use Symfony\Component\Console\Output\OutputInterface;

/*
 Superseded (Migrations::SUPERSEDED): id_action_index was measured dead and is
 dropped by DropMailLogIndexes, so this migration only records COMPLETED and
 db:migrate does not create an index the next migration removes. $force is
 ignored on purpose: a forced run would rebuild it under TOI every time.
*/
final class IdActionIndex extends AbstractMigration {

	protected const string MIGRATION_NAME = Migrations::ID_ACTION_INDEX;

	#[\Override]
	public function run(int $batch, int $sleep, bool $force, OutputInterface $output): bool {
		$this->ensureMigrationsTable();

		$details = "'{$this->getDescr()}' ({$this->getName()})";

		// completed and verified
		if ($this->isApplied()) {
			$output->writeln("<comment>Migration $details is already recorded\n</comment>");
			return true;
		}

		$this->recordMigrationStatus(Migrations::STATUS_COMPLETED);

		$superseded_by = Migrations::SUPERSEDED[self::MIGRATION_NAME];
		$output->writeln(
			"<comment>Migration $details is superseded by "
			. Migrations::MIGRATION_DESCR[$superseded_by]
			. " ($superseded_by), skipped\n</comment>"
		);

		return true;
	}

	// the migration creates nothing, so there is nothing to verify
	#[\Override]
	protected function verifySchema(): bool {
		return true;
	}

}
