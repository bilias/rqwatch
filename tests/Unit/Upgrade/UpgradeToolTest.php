<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 bin/upgrade.php, the upgrade tool: release tags are vX.Y.Z and sort by
 number; the upgrade notes are read as version blocks and their step lists,
 headings inside code blocks left alone. The plan, on throwaway git
 repositories (an "origin" and a clone of it): a release install goes to the
 highest release, a master install to origin/master with the Development
 notes; local changes, another branch, 1.x, a downgrade, a rewritten master
 and a version with its own Upgrade step are refused; being at the target
 is nothing to do. Master's copy of the tool, checked out to run it, is the
 one local change allowed, and the upgrade puts it back first; an edited
 copy is a local change. The upgrade asks only when there are Before steps,
 and only a terminal can answer; it runs the commands in order and stops at
 the first that fails, saying whether the code changed; without composer it
 does not start. Composer, the first in the PATH, runs with the tool's PHP,
 and one that is not a PHP script is refused. The target's PHP requirements
 are checked first, from its composer files in a directory of their own.
 A command's output is kept and shown only when it fails, but db:migrate's,
 and every command's with -v. -y answers the question, without a terminal.
 -q prints nothing for a run that ends well, and all of one that does not. An upgrade that switched the code and failed is kept in
 tmp/upgrade-from: the next run finishes it, without asking again, and with
 the notes from where it started; a record the code is not at or after is
 refused. --check only reports, and leaves that record alone. vendor/
 keeps the dev packages when it has them, as composer's installed.json
 says, unless --dev or --no-dev says otherwise;
 an unfinished upgrade keeps the kind it started with. The tool fetches
 first, and runs only as the remote master's copy of itself, unless
 --no-fetch; an older copy takes master's, and hands the terminal over to
 it with the same arguments. Colors are for a terminal only.
*/

namespace Tests\Unit\Upgrade;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RqwatchUpgrade\Cli;
use RqwatchUpgrade\Git;
use RqwatchUpgrade\Paint;
use RqwatchUpgrade\ProcessRunner;
use RqwatchUpgrade\Unfinished;
use RqwatchUpgrade\Upgrader;
use RqwatchUpgrade\Refused;
use RqwatchUpgrade\Upgrade;
use RqwatchUpgrade\UpgradeNotes;
use RqwatchUpgrade\UpToDate;
use RqwatchUpgrade\Versions;
use RuntimeException;

require_once __DIR__ . '/../../../bin/upgrade.php';

final class UpgradeToolTest extends TestCase
{
	private const string NOTES = <<<'MD'
		# Upgrade notes

		## How to upgrade

		1. Find the version you run now.

		---

		### Development

		#### After upgrading
		1. Development after.

		---

		### [v2.2.0](https://example.com/v2.2.0)
		Released 2026-11-13

		#### Before upgrading
		1. v2.2.0 before.
		   ```
		   ### not a heading
		   #### not a step
		   ```

		#### After upgrading
		1. v2.2.0 after.

		#### Optional
		- v2.2.0 optional.

		```
		# a comment
		### not a heading either
		```

		---

		### [v2.1.1](https://example.com/v2.1.1)
		Released 2026-10-05

		#### After upgrading
		1. v2.1.1 after.

		#### Optional
		- v2.1.1 optional.

		---

		### [v2.1.0](https://example.com/v2.1.0)

		#### Upgrade
		1. The 2.x guide.

		---

		### Older versions

		From 1.x, see the guides.

		MD;

	private string $root = '';

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->root = sys_get_temp_dir() . '/rqwatch-upgrade-' . bin2hex(random_bytes(6));
		mkdir($this->root);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->remove($this->root);
		parent::tearDown();
	}

	/** @return array<string, array{string, list{int, int, int}|null}> */
	public static function tags(): array {
		return [
			'release' => ['v2.2.1', [2, 2, 1]],
			'two digits' => ['v2.10.0', [2, 10, 0]],
			'no v' => ['2.2.1', null],
			'two parts' => ['v2.2', null],
			'pre-release' => ['v2.3.0-rc1', null],
			'final line feed' => ["v2.2.1\n", null],
		];
	}

	/** @param list{int, int, int}|null $expected */
	#[DataProvider('tags')]
	public function testReleaseTagsAreVMajorMinorPatch(string $tag, ?array $expected): void {
		self::assertSame($expected, Versions::parse($tag));
		self::assertSame($expected !== null, Versions::isRelease($tag));
	}

	public function testReleasesSortByNumberNotText(): void {
		$tags = ['v2.9.0', 'v2.10.0', 'v1.8.4', 'v2.3.0-rc1', 'v2.2.1'];
		self::assertSame(['v1.8.4', 'v2.2.1', 'v2.9.0', 'v2.10.0'], Versions::releases($tags));
		self::assertSame('v2.10.0', Versions::highest($tags));
		self::assertNull(Versions::highest(['latest', 'v2']));
		self::assertSame(2, Versions::major('v2.10.0'));
	}

	public function testComparingANonReleaseTagFails(): void {
		$this->expectException(RuntimeException::class);
		Versions::compare('v2.2.1', 'master');
	}

	public function testNotesAreReadAsVersionBlocksAndSteps(): void {
		$notes = UpgradeNotes::parse(self::NOTES);

		self::assertTrue($notes->has('Development'));
		self::assertTrue($notes->has('v2.2.0'));
		self::assertTrue($notes->has('Older versions'));
		self::assertFalse($notes->has('How to upgrade'));
		self::assertSame("1. v2.2.0 before.\n   ```\n   ### not a heading\n   #### not a step\n   ```", $notes->step('v2.2.0', 'Before upgrading'));
		self::assertSame('1. v2.2.0 after.', $notes->step('v2.2.0', 'After upgrading'));
		self::assertSame("- v2.2.0 optional.\n\n```\n# a comment\n### not a heading either\n```", $notes->step('v2.2.0', 'Optional'));
		// the block's separator does not end its last step
		self::assertSame('1. v2.1.1 after.', $notes->step('v2.1.1', 'After upgrading'));
		self::assertSame('1. The 2.x guide.', $notes->step('v2.1.0', 'Upgrade'));
		self::assertSame('', $notes->step('v2.1.1', 'Before upgrading'));
		self::assertSame('', $notes->step('v9.9.9', 'Before upgrading'));
	}

	public function testNotesBetweenTwoVersionsAreTheNewerOnesUpToTheTarget(): void {
		$notes = UpgradeNotes::parse(self::NOTES);

		self::assertSame(['v2.1.1', 'v2.2.0'], $notes->between('v2.1.0', null));
		self::assertSame(['v2.1.1'], $notes->between('v2.1.0', 'v2.1.1'));
		self::assertSame([], $notes->between('v2.2.0', null));
	}

	public function testNotesWithTheirHeadingsAtAnotherLevelHaveNoReleases(): void {
		self::assertTrue(UpgradeNotes::parse(self::NOTES)->hasReleases());
		// a level up: the versions are ## and their steps ###
		$up = (string) preg_replace('/^#(#{2,3}) /m', '$1 ', self::NOTES);
		self::assertFalse(UpgradeNotes::parse($up)->hasReleases());
		// only Development and Older versions
		self::assertFalse(UpgradeNotes::parse("### Development\n#### Before upgrading\n1. A step.\n\n### Older versions\n")->hasReleases());
	}

	public function testUnreadableNotesStopTheUpgradeBeforeAnything(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$origin = "{$this->root}/origin";
		$notes = (string) file_get_contents("{$origin}/" . Upgrade::NOTES);
		file_put_contents("{$origin}/" . Upgrade::NOTES, (string) preg_replace('/^#(#{2,3}) /m', '$1 ', $notes));
		$this->commit($origin, 'file.txt', 'notes a level up');
		$clone = $this->clone('v2.1.0');
		$runner = new RecordingRunner();

		self::assertSame(1, $this->main([], $clone, $runner, $output));

		self::assertSame([], $runner->ran);
		self::assertStringContainsString('Refused: The upgrade notes on origin/master could not be read: they have no version sections,'
			. " so their steps cannot be shown. Nothing was changed.\n", $output);
	}

	public function testAReleaseInstallGoesToTheHighestRelease(): void {
		$this->origin(['v2.1.1', 'v2.2.0']);
		$clone = $this->clone('v2.1.1');

		$plan = $this->upgrade($clone)->plan(null);

		self::assertSame('release', $plan->install);
		self::assertSame('v2.1.1', $plan->current);
		self::assertSame('v2.2.0', $plan->target);
		self::assertSame(['v2.2.0'], $plan->versions);
		// the PHP requirements of the target first, before anything changes
		self::assertSame(['composer check-platform-reqs --no-dev --lock (for v2.2.0)', 'git checkout v2.2.0'], array_slice($plan->shown(), 0, 2));
		self::assertSame('git checkout v2.1.1', $plan->back);
		self::assertSame([], $plan->warnings);
	}

	public function testATargetWithoutNotesIsAWarning(): void {
		$this->origin(['v2.1.1', 'v2.2.0', 'v2.2.5']);
		$clone = $this->clone('v2.2.0');

		$plan = $this->upgrade($clone)->plan(null);

		self::assertSame('v2.2.5', $plan->target);
		self::assertSame([], $plan->versions);
		self::assertCount(1, $plan->warnings);
		self::assertStringContainsString('no section for v2.2.5', $plan->warnings[0]);
	}

	public function testAMasterInstallGoesToTheRemoteMasterWithTheDevelopmentNotes(): void {
		$this->origin(['v2.1.1', 'v2.2.0'], 2);
		$clone = $this->clone('master');
		$this->git($clone, ['reset', '-q', '--hard', 'HEAD~1']);

		$plan = $this->upgrade($clone)->plan(null);

		self::assertSame('master', $plan->install);
		self::assertStringStartsWith('v2.2.0-', $plan->current);
		self::assertSame('origin/master', $plan->target);
		self::assertSame(['Development'], $plan->versions);
		// its steps may be done already, by an earlier upgrade on master
		self::assertStringContainsString("-- Development (may already be done) (" . Upgrade::DOCS . "#development) --\n1. Development after.\n",
			Cli::report($plan, $clone));
		self::assertSame(['composer check-platform-reqs --no-dev --lock (for origin/master)', 'git merge --ff-only origin/master'],
			array_slice($plan->shown(), 0, 2));
		self::assertStringStartsWith('git checkout --detach ', $plan->back);
	}

	public function testAMasterInstallAheadOfTheRemoteHasNothingToUpgrade(): void {
		$this->origin(['v2.1.1', 'v2.2.0'], 1);
		$clone = $this->clone('master');
		$this->commit($clone, 'own.txt', 'a commit not pushed yet');

		$this->expectException(UpToDate::class);
		$this->expectExceptionMessage('already has all of origin/master: nothing to upgrade.');
		$this->upgrade($clone)->plan(null);
	}

	public function testARewrittenMasterIsRefusedWithTheCommandsToRun(): void {
		$clone = $this->rewrittenMaster();

		$this->expectException(Refused::class);
		$this->expectExceptionMessage("commits of its own.\n\nIf origin/master is what you want, run:\n"
			. "  git fetch --tags origin\n"
			. "  git reset --hard $(git merge-base HEAD origin/master)\n"
			. "  git checkout origin/master -- bin/upgrade.php\n"
			. '  php bin/upgrade.php');
		$this->upgrade($clone)->plan(null);
	}

	public function testAfterTheRewrittenMasterResetTheUpgradeRunsInFull(): void {
		$clone = $this->rewrittenMaster();
		$base = (new Git($clone))->out(['merge-base', 'HEAD', 'origin/master']);
		$this->git($clone, ['reset', '-q', '--hard', $base]);

		$plan = $this->upgrade($clone)->plan(null);
		self::assertSame('git merge --ff-only origin/master', $plan->shown()[1]);
		self::assertContains('./bin/cli.php db:migrate', $plan->shown());
	}

	public function testADowngradeIsRefused(): void {
		$this->origin(['v2.1.1', 'v2.2.0']);
		$clone = $this->clone('v2.2.0');

		$this->expectException(Refused::class);
		$this->expectExceptionMessage('never downgrades');
		$this->upgrade($clone)->plan('v2.1.1');
	}

	public function testAnUnknownTargetIsRefused(): void {
		$this->origin(['v2.1.1', 'v2.2.0']);
		$clone = $this->clone('v2.1.1');

		$this->expectException(Refused::class);
		$this->expectExceptionMessage('no release v9.9.9');
		$this->upgrade($clone)->plan('v9.9.9');
	}

	public function testBeingAtTheTargetIsNothingToDo(): void {
		$this->origin(['v2.1.1', 'v2.2.0']);
		$clone = $this->clone('v2.2.0');

		$this->expectException(UpToDate::class);
		$this->upgrade($clone)->plan(null);
	}

	public function testLocalChangesAreRefused(): void {
		$this->origin(['v2.1.1', 'v2.2.0']);
		$clone = $this->clone('v2.1.1');
		file_put_contents("{$clone}/file.txt", "changed\n");

		try {
			$this->upgrade($clone)->plan(null);
			self::fail('local changes were not refused');
		} catch (Refused $e) {
			// git status as git says it, in the admin's language: only the file name is sure
			self::assertStringStartsWith("The checkout has local changes. Commit, stash or undo them first.\n\n", $e->getMessage());
			self::assertStringContainsString('file.txt', $e->getMessage());
			self::assertStringNotContainsString('upgrade tool', $e->getMessage());
		}
	}

	public function testMastersCopyOfTheToolIsPutBackBeforeTheSwitch(): void {
		$this->origin(['v2.1.1', 'v2.2.0'], 0, 'tool of v2.x');
		$this->commit("{$this->root}/origin", Upgrade::TOOL, 'tool of master');
		$clone = $this->clone('v2.1.1');
		$this->git($clone, ['checkout', 'origin/master', '--', Upgrade::TOOL]);

		$plan = $this->upgrade($clone)->plan('v2.2.0');

		self::assertSame(['git checkout HEAD -- bin/upgrade.php', 'git checkout v2.2.0'], array_slice($plan->shown(), 1, 2));
	}

	public function testMastersCopyOfANewToolIsRemovedBeforeTheSwitch(): void {
		$this->origin(['v2.1.1', 'v2.2.0']);
		$this->commit("{$this->root}/origin", Upgrade::TOOL, 'tool of master');
		$clone = $this->clone('v2.1.1');
		$this->git($clone, ['checkout', 'origin/master', '--', Upgrade::TOOL]);

		$plan = $this->upgrade($clone)->plan('v2.2.0');

		self::assertSame(['git rm -q --cached bin/upgrade.php', 'rm bin/upgrade.php', 'git checkout v2.2.0'], array_slice($plan->shown(), 1, 3));
		// --check says how to undo the tool's checkout, and ends with a blank line
		self::assertStringEndsWith("After the upgrade, to go back to the code you run now: git checkout v2.1.1\n"
			. "The database is not rolled back.\n\n"
			. "To undo the checkout of bin/upgrade.php without upgrading:\n  git rm -q --cached bin/upgrade.php\n  rm bin/upgrade.php\n\n",
			Cli::report($plan, $clone));
	}

	public function testAnEditedToolIsALocalChange(): void {
		$this->origin(['v2.1.1', 'v2.2.0']);
		$this->commit("{$this->root}/origin", Upgrade::TOOL, 'tool of master');
		$clone = $this->clone('v2.1.1');
		$this->git($clone, ['checkout', 'origin/master', '--', Upgrade::TOOL]);
		file_put_contents("{$clone}/" . Upgrade::TOOL, "edited\n");

		$this->expectException(Refused::class);
		$this->expectExceptionMessage('bin/upgrade.php');
		$this->upgrade($clone)->plan('v2.2.0');
	}

	public function testAnotherChangeBesideMastersCopyOfTheToolIsRefused(): void {
		$this->origin(['v2.1.1', 'v2.2.0']);
		$this->commit("{$this->root}/origin", Upgrade::TOOL, 'tool of master');
		$clone = $this->clone('v2.1.1');
		$this->git($clone, ['checkout', 'origin/master', '--', Upgrade::TOOL]);
		file_put_contents("{$clone}/file.txt", "changed\n");

		$this->expectException(Refused::class);
		$this->expectExceptionMessage("bin/upgrade.php is master's copy of the upgrade tool: that change is allowed.");
		$this->upgrade($clone)->plan('v2.2.0');
	}

	public function testAnotherBranchIsRefused(): void {
		$this->origin(['v2.1.1', 'v2.2.0']);
		$clone = $this->clone('master');
		$this->git($clone, ['checkout', '-q', '-b', 'local']);

		$this->expectException(Refused::class);
		$this->expectExceptionMessage("The branch 'local'");
		$this->upgrade($clone)->plan(null);
	}

	public function testToMasterMovesAReleaseInstallOntoMaster(): void {
		$this->origin(['v2.1.0', 'v2.1.1'], 1);
		$clone = $this->clone('v2.1.1');

		$plan = $this->upgrade($clone)->plan('master');

		self::assertSame('release', $plan->install);
		self::assertSame('origin/master', $plan->target);
		// the notes' newer versions, and master's own steps
		self::assertSame(['v2.2.0', 'Development'], $plan->versions);
		self::assertSame('git checkout -B master origin/master', $plan->shown()[1]);
		self::assertSame('git checkout v2.1.1', $plan->back);
		self::assertSame(['From now on this install follows master: later upgrades go to origin/master.'], $plan->warnings);

		// as the switch does it: the install is on master now, and follows it
		self::assertSame(['git', 'checkout', '-B', 'master', 'origin/master'], $plan->commands[1]->command);
		$this->git($clone, ['checkout', '-q', '-B', 'master', 'origin/master']);
		self::assertSame('master', (new Git($clone))->out(['symbolic-ref', '--short', 'HEAD']));
		$this->commit("{$this->root}/origin", 'file.txt', 'after 2');
		$this->git($clone, ['fetch', '-q', 'origin']);
		$plan = $this->upgrade($clone)->plan(null);
		self::assertSame('master', $plan->install);
		self::assertSame('git merge --ff-only origin/master', $plan->shown()[1]);
	}

	public function testToMasterKeepsTheCommitsOfALocalMasterBranch(): void {
		$this->origin(['v2.1.0', 'v2.1.1'], 1);
		$clone = $this->clone('v2.1.1');
		$this->git($clone, ['checkout', '-q', 'master']);
		$this->commit($clone, 'own.txt', 'a commit of its own');
		$this->git($clone, ['checkout', '-q', 'v2.1.1']);

		$this->expectException(Refused::class);
		$this->expectExceptionMessage('The local master branch has commits that origin/master does not have. Move them elsewhere first.');
		$this->upgrade($clone)->plan('master');
	}

	public function testToMasterOnAMasterInstallIsItsUsualUpgrade(): void {
		$this->origin(['v2.1.1', 'v2.2.0'], 2);
		$clone = $this->clone('master');
		$this->git($clone, ['reset', '-q', '--hard', 'HEAD~1']);

		$plan = $this->upgrade($clone)->plan('master');

		self::assertSame('git merge --ff-only origin/master', $plan->shown()[1]);
		self::assertSame([], $plan->warnings);
	}

	public function testAnUnknownReleaseIsRefusedWithTheHighestOneAsExample(): void {
		$this->origin(['v2.1.0', 'v2.1.1', 'v2.10.0', 'v2.2.0']);
		$clone = $this->clone('v2.1.0');

		$this->expectException(Refused::class);
		$this->expectExceptionMessage('There is no release 2.2.0. Run git fetch --tags origin, or give a tag like v2.10.0.');
		$this->upgrade($clone)->plan('2.2.0');
	}

	/** @return array<string, array{string, string}> */
	public static function oneX(): array {
		return [
			'1.8.x: on to v2.1.0' => ['v1.8.0', '#v210'],
			'1.7.x: to v1.8.4 first' => ['v1.7.9', '#older-versions'],
		];
	}

	#[DataProvider('oneX')]
	public function testUpgradesFrom1xAreRefusedWithTheirNextStep(string $from, string $notes): void {
		$this->origin([$from, 'v2.2.0']);
		$clone = $this->clone($from);

		$this->expectException(Refused::class);
		$this->expectExceptionMessage("Upgrades from {$from} are not done by this tool: follow " . Upgrade::DOCS . $notes);
		$this->upgrade($clone)->plan(null);
	}

	public function testAVersionWithItsOwnUpgradeStepIsRefused(): void {
		$this->origin(['v2.0.9', 'v2.1.0']);
		$clone = $this->clone('v2.0.9');

		$this->expectException(Refused::class);
		$this->expectExceptionMessage('v2.1.0 has its own upgrade steps');
		$this->upgrade($clone)->plan(null);
	}

	public function testTheReportHasTheStepsOfEachVersion(): void {
		$this->origin(['v2.1.0', 'v2.2.0']);
		$clone = $this->clone('v2.1.0');

		$report = Cli::report($this->upgrade($clone)->plan(null), $clone);

		self::assertStringContainsString("Current:  v2.1.0\nTarget:   v2.2.0 (highest release)\nVersions: v2.1.1, v2.2.0\n", $report);
		$docs = Upgrade::DOCS;
		self::assertStringContainsString("=== Before upgrading ===\n-- v2.2.0 ({$docs}#v220) --\n1. v2.2.0 before.", $report);
		self::assertStringContainsString("=== After upgrading ===\n-- v2.1.1 ({$docs}#v211) --\n1. v2.1.1 after.\n-- v2.2.0 ({$docs}#v220) --\n1. v2.2.0 after.\n", $report);
		self::assertStringContainsString("-- v2.2.0 ({$docs}#v220) --\n- v2.2.0 optional.", $report);
		self::assertStringContainsString("  git checkout v2.2.0\n", $report);
		self::assertStringEndsWith("\nThe database is not rolled back.\n\n", $report);
		self::assertStringNotContainsString('To undo the checkout', $report);
	}

	public function testColorsAreOnlyForATerminalAndLeaveTheLineFeedsOutside(): void {
		$on = new Paint(true);
		$off = new Paint(false);

		self::assertSame("\e[92mUpgraded.\e[0m\n\n", $on("Upgraded.\n\n", Paint::GREEN));
		self::assertSame("Upgraded.\n\n", $off("Upgraded.\n\n", Paint::GREEN));
	}

	public function testOnATerminalOnlyTheFailedMarkIsRed(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		$plan = $this->upgrade($clone)->plan(null);
		$out = fopen('php://memory', 'w+');
		self::assertNotFalse($out);

		self::assertFalse((new Upgrader(new RecordingRunner(true, 1), $clone))->run($plan, $out, new Paint(true)));

		rewind($out);
		$output = (string) stream_get_contents($out);
		self::assertStringContainsString("\n\e[91m\u{2718} Failed\e[0m (exit 1):\n  git checkout v2.1.1\nThe code was not changed.\n", $output);
	}

	public function testTheReportOnATerminalHasItsColors(): void {
		$this->origin(['v2.1.0', 'v2.2.0']);
		$clone = $this->clone('v2.1.0');

		$report = Cli::report($this->upgrade($clone)->plan(null), $clone, new Paint(true));

		self::assertStringStartsWith("\e[30;42mRqwatch upgrade check: nothing is changed.\e[0m\n\n\e[92mInstall:", $report);
		self::assertStringContainsString("\e[92mInstall:  {$clone} (release)\n", $report);
		self::assertStringContainsString("\nVersions: v2.1.1, v2.2.0\e[0m\n", $report);
		self::assertStringContainsString("\n\e[93m=== Before upgrading ===\e[0m\n", $report);
		self::assertStringContainsString("\n\e[93m=== Upgrade ===\e[0m\n", $report);
	}

	/** @return array<string, array{string|null, bool|null, bool}> */
	public static function vendors(): array {
		return [
			'no vendor/: production' => [null, null, false],
			'installed with dev packages' => ['{"packages": [], "dev": true}', null, true],
			'installed without' => ['{"packages": [], "dev": false}', null, false],
			'--no-dev over dev packages' => ['{"packages": [], "dev": true}', false, false],
			'--dev over none' => ['{"packages": [], "dev": false}', true, true],
		];
	}

	#[DataProvider('vendors')]
	public function testVendorKeepsItsDevPackagesUnlessAskedOtherwise(?string $installed, ?bool $asked, bool $dev): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		if ($installed !== null) {
			mkdir("{$clone}/vendor/composer", 0777, true);
			file_put_contents("{$clone}/vendor/composer/installed.json", $installed);
		}

		$plan = $this->upgrade($clone)->plan(null, $asked);

		self::assertSame($dev, $plan->dev);
		$noDev = $dev ? '' : ' --no-dev';
		self::assertSame(["composer check-platform-reqs{$noDev} --lock (for v2.1.1)", "composer install{$noDev} --optimize-autoloader"],
			[$plan->shown()[0], $plan->shown()[2]]);
		self::assertSame($dev, $plan->start->dev);
		// only dev packages are named: without them is the usual install
		self::assertStringContainsString('(release' . ($dev ? ', with dev packages' : '') . ")\n", Cli::report($plan, $clone));
	}

	public function testAnInstalledJsonWithoutTheDevFlagIsRefused(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		mkdir("{$clone}/vendor/composer", 0777, true);
		file_put_contents("{$clone}/vendor/composer/installed.json", '[]');

		$this->expectException(Refused::class);
		$this->expectExceptionMessage('Give --dev or --no-dev.');
		$this->upgrade($clone)->plan(null);
	}

	public function testFinishingKeepsTheKindOfVendorItStartedWith(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.1');
		$start = (new Git($clone))->out(['rev-parse', 'v2.1.0']);
		(new Unfinished('v2.1.0', 'v2.1.0', 'git checkout v2.1.0', $start, true))->write($clone);

		// no vendor/ now, as after a composer install that failed
		$plan = $this->upgrade($clone)->plan(null);

		self::assertTrue($plan->dev);
		self::assertSame('composer install --optimize-autoloader', $plan->shown()[1]);
		self::assertTrue(Unfinished::read($clone)?->dev);
	}

	public function testTheToolFetchesFirst(): void {
		$this->origin(['v2.1.0']);
		$clone = $this->clone('v2.1.0');
		// released after the clone was made
		$this->commit("{$this->root}/origin", 'file.txt', 'v2.1.1');
		$this->git("{$this->root}/origin", ['tag', 'v2.1.1']);

		self::assertSame(0, $this->main(['--check', '--no-fetch'], $clone, new RecordingRunner(), $output));
		self::assertStringContainsString('Already at v2.1.0: nothing to upgrade.', $output);

		self::assertSame(0, $this->main(['--check'], $clone, new RecordingRunner(), $output));
		self::assertStringContainsString("Target:   v2.1.1 (highest release)\n", $output);
	}

	public function testAFailedFetchStopsTheToolUnlessNoFetch(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		$this->git($clone, ['remote', 'set-url', 'origin', "{$this->root}/gone"]);

		self::assertSame(1, $this->main(['--check'], $clone, new RecordingRunner(), $output));
		self::assertStringContainsString("Refused: git fetch --tags origin failed:\n", $output);
		self::assertStringContainsString('run it with --no-fetch to use what was fetched before.', $output);

		self::assertSame(0, $this->main(['--check', '--no-fetch'], $clone, new RecordingRunner(), $output));
		self::assertStringContainsString("Target:   v2.1.1 (highest release)\n", $output);
	}

	public function testAnOlderToolTakesMastersCopyAndHandsOverToIt(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$this->commit("{$this->root}/origin", Upgrade::TOOL, 'tool of master');
		$clone = $this->clone('v2.1.0');
		$older = "{$this->root}/older-tool.php";
		file_put_contents($older, "an older tool\n");
		$runner = new RecordingRunner();
		$runner->handOverStatus = 3;

		// its exit status is the new copy's
		self::assertSame(3, $this->main(['--check', '--to=v2.1.1', '--remote=origin'], $clone, $runner, $output, $older));

		self::assertSame("Took origin/master's copy of the upgrade tool; running it.\n\n", $output);
		self::assertSame("tool of master\n", file_get_contents("{$clone}/" . Upgrade::TOOL));
		// the same PHP and arguments, and no second fetch
		self::assertSame([[PHP_BINARY, Upgrade::TOOL, '--check', '--to=v2.1.1', '--remote=origin', '--no-fetch']], $runner->handedOver);
		self::assertSame([], $runner->ran);

		// with -q the new copy says what it has to: no word of the hand-over
		// back to the older copy: v2.1.0 has none of its own
		$this->git($clone, ['rm', '-q', '--cached', Upgrade::TOOL]);
		unlink("{$clone}/" . Upgrade::TOOL);
		$runner = new RecordingRunner();
		$runner->handOverStatus = 1;
		self::assertSame(1, $this->main(['-q'], $clone, $runner, $output, $older));
		self::assertSame('', $output);
		self::assertSame([[PHP_BINARY, Upgrade::TOOL, '-q', '--no-fetch']], $runner->handedOver);
		$this->git($clone, ['checkout', 'origin/master', '--', Upgrade::TOOL]);

		// master's copy runs itself
		$runner = new RecordingRunner();
		self::assertSame(0, $this->main(['--check'], $clone, $runner, $output, "{$clone}/" . Upgrade::TOOL));
		self::assertSame([], $runner->handedOver);
		self::assertStringContainsString("Target:   v2.1.1 (highest release)\n", $output);

		// --no-fetch runs the copy as it is
		$this->git($clone, ['rm', '-q', '--cached', Upgrade::TOOL]);
		unlink("{$clone}/" . Upgrade::TOOL);
		self::assertSame(0, $this->main(['--check', '--no-fetch'], $clone, new RecordingRunner(), $output, $older));
	}

	public function testOnlyTheOwnerOfTheDirectoryRunsTheUpgradeRootIncluded(): void {
		// root's own install, and a user's own
		self::assertNull(Cli::userRefusal(0, 0, '/srv/rqwatch'));
		self::assertNull(Cli::userRefusal(1000, 1000, '/srv/rqwatch'));
		// someone else's: root's files there would stay root's
		self::assertSame("Run it as 99999, the owner of /srv/rqwatch: files root writes there would stay root's.",
			Cli::userRefusal(0, 99999, '/srv/rqwatch'));
		self::assertSame('Run it as 99999, the owner of /srv/rqwatch.', Cli::userRefusal(1000, 99999, '/srv/rqwatch'));
		// an owner that cannot be read is no reason to refuse
		self::assertNull(Cli::userRefusal(0, null, '/srv/rqwatch'));
	}

	public function testWrongUsageIsRefusedBeforeAnything(): void {
		$runner = new RecordingRunner();
		self::assertSame(2, $this->main(['--dev', '--no-dev'], $this->root, $runner));
		self::assertSame(2, $this->main(['--force'], $this->root, $runner));
		self::assertSame(0, $this->main(['--help'], $this->root, $runner));
		self::assertSame([], $runner->ran);
	}

	public function testComposerIsTheFirstInThePathAndRunsWithThePhpOfTheTool(): void {
		$this->executable('bin1/composer', "#!/usr/bin/env php\n", 0644);
		$this->executable('bin2/composer', "#!/usr/bin/env php\n");
		$this->executable('bin3/composer', "#!/usr/bin/php\n");

		self::assertSame(['/usr/bin/php84', "{$this->root}/bin2/composer"],
			Cli::composer("{$this->root}/none:{$this->root}/bin1:{$this->root}/bin2:{$this->root}/bin3", '/usr/bin/php84'));
		self::assertSame(['/usr/bin/php84', "{$this->root}/bin3/composer"],
			Cli::composer(":{$this->root}/bin3", '/usr/bin/php84'));
	}

	public function testComposerIsLookedForInAbsolutePathEntriesOnly(): void {
		$this->executable('bin/composer', "#!/usr/bin/env php\n");
		$cwd = getcwd();
		self::assertNotFalse($cwd);
		chdir($this->root);
		try {
			// "bin" and "" are the current directory's, and are skipped
			Cli::composer('bin::', '/usr/bin/php84');
			self::fail('a relative PATH entry was used');
		} catch (Refused $e) {
			self::assertSame('composer is not in the PATH. Install it, or put it in the PATH, first.', $e->getMessage());
		} finally {
			chdir($cwd);
		}
	}

	public function testOnlyKnownOptionsAreHandedOver(): void {
		self::assertSame(['--check', '--to=v2.2.1', '--to=master', '--remote=up-stream', '-v', '--no-dev', '-y', '--yes', '-q', '--quiet'],
			Cli::knownOptions(['upgrade.php', '--check', '--to=v2.2.1', '--to=master', '--remote=up-stream', '-v', '--no-dev', '-y', '--yes', '-q', '--quiet']));
		self::assertSame([], Cli::knownOptions(['upgrade.php']));

		$this->expectException(Refused::class);
		$this->expectExceptionMessage('Not an option to hand over: --to=v2.2.1;id');
		Cli::knownOptions(['upgrade.php', '--to=v2.2.1;id']);
	}

	public function testAComposerThatIsNotAPhpScriptIsRefused(): void {
		$this->executable('bin/composer', "#!/bin/sh\nexec /usr/bin/php83 /opt/composer.phar \"\$@\"\n");

		$this->expectException(Refused::class);
		$this->expectExceptionMessage("{$this->root}/bin/composer is not a PHP script, so it cannot run with the PHP of this tool (/usr/bin/php84).");
		Cli::composer("{$this->root}/bin", '/usr/bin/php84');
	}

	public function testComposerNotInThePathIsRefused(): void {
		$this->expectException(Refused::class);
		$this->expectExceptionMessage('composer is not in the PATH.');
		Cli::composer("{$this->root}/none", '/usr/bin/php84');
	}

	public function testTheUpgradeRunsComposerWithThePhpOfTheTool(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		$runner = new RecordingRunner();

		self::assertSame(0, $this->main([], $clone, $runner, $output, null, ['/usr/bin/php84', '/usr/bin/composer']));

		self::assertSame([
			['/usr/bin/php84', '/usr/bin/composer', 'check-platform-reqs', '--no-dev', '--lock', '--working-dir=TMP'],
			['/usr/bin/php84', '/usr/bin/composer', 'install', '--no-dev', '--no-interaction', '--optimize-autoloader'],
		], [$runner->ran[0], $runner->ran[2]]);
		// shown as the admin would type them
		self::assertStringContainsString("\n==> composer install --no-dev --optimize-autoloader\n", $output);
	}

	public function testWithoutBeforeStepsTheUpgradeRunsWithoutAskingAndShowsTheAfterSteps(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		$runner = new RecordingRunner();

		self::assertSame(0, $this->main([], $clone, $runner, $output));

		self::assertSame([
			['composer', 'check-platform-reqs', '--no-dev', '--lock', '--working-dir=TMP'],
			['git', '-c', 'advice.detachedHead=false', 'checkout', 'v2.1.1'],
			['composer', 'install', '--no-dev', '--no-interaction', '--optimize-autoloader'],
		], array_slice($runner->ran, 0, 3));
		self::assertSame(['bin/cli.php', 'db:migrate'], array_slice($runner->ran[3], 1));
		self::assertCount(4, $runner->ran);
		// the requirements are v2.1.1's, from a directory of their own that is gone after
		self::assertSame([['{"name": "v2.1.1"}', '{"lock": "v2.1.1"}']], $runner->composerFiles);
		self::assertDirectoryDoesNotExist($runner->workDirs[0]);
		self::assertStringNotContainsString('Have you done', $output);
		self::assertStringContainsString("\n==> git checkout v2.1.1\n", $output);
		self::assertStringContainsString("Upgraded to v2.1.1.\n\n=== After upgrading ===\n-- v2.1.1 (" . Upgrade::DOCS . "#v211) --\n1. v2.1.1 after.\n", $output);
		// the Optional steps only as a link
		self::assertStringContainsString("\n=== Optional ===\nv2.1.1: " . Upgrade::DOCS . "#v211\n", $output);
		self::assertStringNotContainsString('v2.1.1 optional', $output);
	}

	public function testYesAnswersTheQuestionWithoutATerminal(): void {
		$this->origin(['v2.1.1', 'v2.2.0']);
		$clone = $this->clone('v2.1.1');
		$runner = new RecordingRunner();

		// no terminal here, and v2.2.0 has Before steps
		self::assertSame(0, $this->main(['-y'], $clone, $runner, $output));

		self::assertCount(4, $runner->ran);
		// the steps are still shown, and the answer with them
		self::assertStringContainsString("=== Before upgrading ===\n-- v2.2.0 (" . Upgrade::DOCS . "#v220) --\n1. v2.2.0 before.", $output);
		self::assertStringContainsString("\nHave you done the \"Before upgrading\" steps above? yes (-y)\n", $output);
		self::assertStringNotContainsString('no terminal to ask', $output);
		self::assertStringContainsString('Upgraded to v2.2.0.', $output);

		$this->git($clone, ['checkout', '-q', 'v2.1.1']);
		self::assertSame(0, $this->main(['--yes'], $clone, new RecordingRunner(), $output));
		self::assertStringContainsString(' yes (-y)', $output);
	}

	public function testQuietPrintsNothingWhenAllGoesWell(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		$runner = new RecordingRunner();

		self::assertSame(0, $this->main(['-q'], $clone, $runner, $output));

		self::assertSame('', $output);
		self::assertCount(4, $runner->ran);
		// db:migrate's output kept too
		self::assertSame([false, false, false, false], $runner->shown);

		// nothing to do is no news either
		self::assertSame(0, $this->main(['--quiet', '--no-fetch', '--to=v2.1.0'], $clone, new RecordingRunner(), $output));
		self::assertSame('', $output);
	}

	public function testQuietPrintsAllOfAFailedRun(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');

		self::assertSame(1, $this->main(['-q'], $clone, new RecordingRunner(true, 3), $output));

		self::assertStringStartsWith("Rqwatch upgrade.\n\nInstall:  {$clone} (release)\n", $output);
		self::assertStringContainsString("\n==> ./bin/cli.php db:migrate\noutput of ", $output);
		self::assertStringContainsString("\nFailed (exit 1):\n  ./bin/cli.php db:migrate\nThe code is now at v2.1.1.\n", $output);
	}

	public function testQuietWithBeforeStepsAndNoAnswerSaysSo(): void {
		$this->origin(['v2.1.1', 'v2.2.0']);
		$clone = $this->clone('v2.1.1');
		$runner = new RecordingRunner();

		self::assertSame(1, $this->main(['-q'], $clone, $runner, $output));

		self::assertSame([], $runner->ran);
		self::assertStringContainsString("=== Before upgrading ===\n-- v2.2.0 (", $output);
		self::assertStringContainsString('Run it in a terminal, or with -y once they are done.', $output);
	}

	public function testQuietAndVerboseTogetherAreWrongUsage(): void {
		self::assertSame(2, $this->main(['-q', '-v'], $this->root, new RecordingRunner(), $output));
		self::assertStringStartsWith("Give -q or -v, not both.\n", $output);
	}

	public function testBeforeStepsWithoutATerminalStopTheUpgradeBeforeAnything(): void {
		$this->origin(['v2.1.1', 'v2.2.0']);
		$clone = $this->clone('v2.1.1');
		$runner = new RecordingRunner();

		self::assertSame(1, $this->main([], $clone, $runner, $output));

		self::assertSame([], $runner->ran);
		self::assertStringContainsString("=== Before upgrading ===\n-- v2.2.0 (", $output);
		self::assertStringContainsString('no terminal to ask', $output);
		self::assertStringContainsString("Stopped: nothing was changed.\n", $output);
	}

	public function testWithoutComposerTheUpgradeDoesNotStart(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		$runner = new RecordingRunner(false);

		self::assertSame(1, $this->main([], $clone, $runner, $output));

		self::assertSame([], $runner->ran);
		self::assertStringContainsString('composer does not run here', $output);
	}

	/** @return array<string, array{bool, string, bool}> */
	public static function answers(): array {
		return [
			'y' => [true, "y\n", true],
			'yes' => [true, "YES\n", true],
			'enter' => [true, "\n", false],
			'no' => [true, "n\n", false],
			'anything else' => [true, "sure\n", false],
			'end of input' => [true, '', false],
			'no terminal' => [false, "y\n", false],
		];
	}

	#[DataProvider('answers')]
	public function testOnlyYOrYesOnATerminalSaysTheBeforeStepsAreDone(bool $terminal, string $answer, bool $done): void {
		$in = fopen('php://memory', 'w+');
		$out = fopen('php://memory', 'w+');
		self::assertNotFalse($in);
		self::assertNotFalse($out);
		fwrite($in, $answer);
		rewind($in);

		self::assertSame($done, Cli::confirm($in, $out, $terminal));
	}

	public function testOnlyTheMigrationsShowTheirOutputAndAFailureItsOwn(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		$runner = new RecordingRunner();

		self::assertSame(0, $this->main([], $clone, $runner, $output));

		// the requirements, the switch and the install kept; db:migrate lists what it applied
		self::assertSame([false, false, false, true], $runner->shown);
		self::assertStringNotContainsString('output of', $output);

		$failing = new RecordingRunner(true, 2);
		$this->git($clone, ['checkout', '-q', 'v2.1.0']);
		Unfinished::forget($clone);
		self::assertSame(1, $this->main([], $clone, $failing, $output));
		self::assertStringContainsString("\n==> composer install --no-dev --optimize-autoloader\n"
			. "output of composer install --no-dev --no-interaction --optimize-autoloader\n\nFailed (exit 1):\n", $output);
		self::assertStringNotContainsString('output of git', $output);
	}

	public function testVerboseShowsEveryCommandsOutput(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		$runner = new RecordingRunner();

		self::assertSame(0, $this->main(['-v'], $clone, $runner));
		self::assertSame([true, true, true, true], $runner->shown);

		$runner = new RecordingRunner();
		$this->git($clone, ['checkout', '-q', 'v2.1.0']);
		self::assertSame(0, $this->main(['--verbose'], $clone, $runner));
		self::assertSame([true, true, true, true], $runner->shown);
	}

	public function testTheTerminalIsHandedOverWithItsExitStatus(): void {
		self::assertSame(4, (new ProcessRunner($this->root))->handOver(['sh', '-c', 'exit 4']));
	}

	public function testAKeptCommandHasItsOutputAndErrorsInOrderAndItsStatus(): void {
		$runner = new ProcessRunner($this->root);

		self::assertSame([3, "out\nerr\nout again\n"], $runner->capture(['sh', '-c', 'echo out; echo err >&2; echo out again; exit 3']));
		self::assertSame([0, ''], $runner->capture(['true']));
		// runs in the Rqwatch directory
		self::assertSame([0, "{$this->root}\n"], $runner->capture(['pwd']));
	}

	public function testAFailedCommandStopsTheUpgradeAndSaysHowToFinish(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		$runner = new RecordingRunner(true, 2);

		self::assertSame(1, $this->main([], $clone, $runner, $output));

		self::assertCount(3, $runner->ran);
		self::assertStringContainsString("Failed (exit 1):\n  composer install --no-dev --optimize-autoloader\nThe code is now at v2.1.1.\n\nWhy: see the output of the command above.\n\n", $output);
		// only Rqwatch's own commands write to its log
		self::assertStringNotContainsString('logs/rqwatch.log', $output);
		self::assertStringContainsString("Fix the cause, then run the upgrade again, to finish it:\n"
			. "  git checkout origin/master -- bin/upgrade.php\n  php bin/upgrade.php\n", $output);
		$start = Unfinished::read($clone);
		self::assertNotNull($start);
		self::assertSame('v2.1.0', $start->from);
		self::assertSame('git checkout v2.1.0', $start->back);
		self::assertStringContainsString('git checkout v2.1.0', $output);
		self::assertStringNotContainsString('Upgraded to', $output);
	}

	public function testAFailedMigrationPointsToTheRqwatchLog(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		$runner = new RecordingRunner(true, 3);

		self::assertSame(1, $this->main([], $clone, $runner, $output));

		self::assertStringContainsString("Failed (exit 1):\n  ./bin/cli.php db:migrate\nThe code is now at v2.1.1.\n\n"
			. "Why: see the output of the command above, and logs/rqwatch.log in the Rqwatch directory.\n\n"
			. "Fix the cause, then run the upgrade again, to finish it:\n", $output);
	}

	public function testAFailedRequirementsCheckLeavesTheCodeAsItWas(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		$runner = new RecordingRunner(true, 0);

		self::assertSame(1, $this->main([], $clone, $runner, $output));

		self::assertCount(1, $runner->ran);
		self::assertStringContainsString("Failed (exit 1):\n  composer check-platform-reqs --no-dev --lock (for v2.1.1)\nThe code was not changed.\n", $output);
		self::assertSame('v2.1.0', (new Git($clone))->out(['describe', '--tags']));
		self::assertNull(Unfinished::read($clone));
		self::assertDirectoryDoesNotExist($runner->workDirs[0]);
	}

	public function testATargetWithoutComposerFilesStopsBeforeTheSwitch(): void {
		$this->origin(['v2.1.0']);
		$this->git("{$this->root}/origin", ['rm', '-q', 'composer.lock']);
		$this->commit("{$this->root}/origin", 'file.txt', 'v2.1.1');
		$this->git("{$this->root}/origin", ['tag', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		$runner = new RecordingRunner();

		self::assertSame(1, $this->main([], $clone, $runner, $output));

		self::assertSame([], $runner->ran);
		self::assertStringContainsString('Error: v2.1.1 has no composer.lock', $output);
		self::assertSame('v2.1.0', (new Git($clone))->out(['describe', '--tags']));
	}

	public function testAFailedSwitchLeavesTheCodeAsItWas(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		$runner = new RecordingRunner(true, 1);

		self::assertSame(1, $this->main([], $clone, $runner, $output));

		self::assertCount(2, $runner->ran);
		self::assertStringContainsString("Failed (exit 1):\n  git checkout v2.1.1\nThe code was not changed.\n", $output);
		self::assertStringContainsString("Fix the cause, then run the upgrade again:\n", $output);
		self::assertStringNotContainsString('go back', $output);
	}

	public function testAFailureBeforeTheSwitchLeavesTheCodeAsItWas(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$this->commit("{$this->root}/origin", Upgrade::TOOL, 'tool of master');
		$clone = $this->clone('v2.1.0');
		$this->git($clone, ['checkout', 'origin/master', '--', Upgrade::TOOL]);
		$runner = new RecordingRunner(true, 2);

		// the copy of the tool the admin checked out and runs
		self::assertSame(1, $this->main([], $clone, $runner, $output, "{$clone}/" . Upgrade::TOOL));

		self::assertCount(3, $runner->ran);
		self::assertStringContainsString("Failed (exit 1):\n  rm bin/upgrade.php\nThe code was not changed.\n", $output);
	}

	public function testARunAfterAFailureFinishesTheUpgrade(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		self::assertSame(1, $this->main([], $clone, new RecordingRunner(true, 2)));
		// the switch the recording runner only noted
		$this->git($clone, ['checkout', '-q', 'v2.1.1']);
		$runner = new RecordingRunner();

		self::assertSame(0, $this->main([], $clone, $runner, $output));

		self::assertSame([
			['composer', 'check-platform-reqs', '--no-dev', '--lock', '--working-dir=TMP'],
			['composer', 'install', '--no-dev', '--no-interaction', '--optimize-autoloader'],
		], array_slice($runner->ran, 0, 2));
		self::assertCount(3, $runner->ran);
		self::assertStringContainsString("Current:  v2.1.1 (the upgrade from v2.1.0 is not finished)\n", $output);
		self::assertStringContainsString("Finishing the upgrade from v2.1.0 to v2.1.1.\n", $output);
		self::assertStringContainsString("Upgraded to v2.1.1.\n\n=== After upgrading ===\n-- v2.1.1 (", $output);
		self::assertStringContainsString('To go back to the code you ran before: git checkout v2.1.0', $output);
		self::assertNull(Unfinished::read($clone));
		// finished: nothing is left to do
		self::assertSame(0, $this->main([], $clone, new RecordingRunner(), $output));
		self::assertStringContainsString('Already at v2.1.1: nothing to upgrade.', $output);
	}

	public function testFinishingDoesNotAskForTheBeforeStepsAgain(): void {
		$this->origin(['v2.1.1', 'v2.2.0']);
		$clone = $this->clone('v2.2.0');
		$start = (new Git($clone))->out(['rev-parse', 'v2.1.1']);
		(new Unfinished('v2.1.1', 'v2.1.1', 'git checkout v2.1.1', $start))->write($clone);
		$runner = new RecordingRunner();

		// no terminal, and v2.2.0 has Before steps: only a new upgrade would stop here
		self::assertSame(0, $this->main([], $clone, $runner, $output));

		self::assertCount(3, $runner->ran);
		self::assertStringNotContainsString('=== Before upgrading ===', $output);
		self::assertStringContainsString("Upgraded to v2.2.0.\n\n=== After upgrading ===\n-- v2.2.0 (", $output);
	}

	public function testAFailureWhileFinishingSaysTheCodeIsAtTheTarget(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.1');
		$start = (new Git($clone))->out(['rev-parse', 'v2.1.0']);
		(new Unfinished('v2.1.0', 'v2.1.0', 'git checkout v2.1.0', $start))->write($clone);

		self::assertSame(1, $this->main([], $clone, new RecordingRunner(true, 0), $output));

		self::assertStringContainsString("Failed (exit 1):\n  composer check-platform-reqs --no-dev --lock (for v2.1.1)\nThe code is now at v2.1.1.\n", $output);
		self::assertNotNull(Unfinished::read($clone));
	}

	public function testBackAtItsStartAnUnfinishedUpgradeIsOver(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		$start = (new Git($clone))->out(['rev-parse', 'HEAD']);
		(new Unfinished('v2.1.0', 'v2.1.0', 'git checkout v2.1.0', $start))->write($clone);

		$plan = $this->upgrade($clone)->plan(null);

		self::assertFalse($plan->resumed);
		self::assertFalse($plan->atTarget);
		self::assertSame('git checkout v2.1.1', $plan->shown()[1]);
	}

	public function testCheckLeavesTheUnfinishedUpgradeAlone(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.1');
		$start = (new Git($clone))->out(['rev-parse', 'v2.1.0']);
		(new Unfinished('v2.1.0', 'v2.1.0', 'git checkout v2.1.0', $start))->write($clone);

		self::assertSame(0, $this->main(['--check'], $clone, new RecordingRunner(), $output));

		self::assertStringContainsString("Current:  v2.1.1 (the upgrade from v2.1.0 is not finished)\n", $output);
		self::assertStringContainsString("These commands would run:\n  composer check-platform-reqs --no-dev --lock (for v2.1.1)\n"
			. "  composer install --no-dev --optimize-autoloader\n  ./bin/cli.php db:migrate\n", $output);
		// with no switch, the commands are not taken for ones that undo the tool's checkout
		self::assertStringNotContainsString('To undo the checkout', $output);
		self::assertNotNull(Unfinished::read($clone));
	}

	public function testARecordOfAnUpgradeStartedAfterTheCodeIsRefused(): void {
		$this->origin(['v2.1.0', 'v2.1.1', 'v2.2.0']);
		$clone = $this->clone('v2.1.0');
		$start = (new Git($clone))->out(['rev-parse', 'v2.1.1']);
		(new Unfinished('v2.1.1', 'v2.1.1', 'git checkout v2.1.1', $start))->write($clone);

		$this->expectException(Refused::class);
		$this->expectExceptionMessage('tmp/upgrade-from is from an upgrade that started at v2.1.1,'
			. ' but the code you run now (v2.1.0) does not come after it. Remove it if no upgrade is unfinished.');
		$this->upgrade($clone)->plan(null);
	}

	public function testADamagedRecordOfAnUnfinishedUpgradeIsRefused(): void {
		$this->origin(['v2.1.0', 'v2.1.1']);
		$clone = $this->clone('v2.1.0');
		mkdir("{$clone}/tmp");
		file_put_contents("{$clone}/" . Unfinished::FILE, "{\"base\": \"v2.1.0\"}\n");

		$this->expectException(Refused::class);
		$this->expectExceptionMessage('tmp/upgrade-from has no from');
		$this->upgrade($clone)->plan(null);
	}

	/**
	 * @param list<string> $args
	 * @param-out string $output
	 * @param list<string> $composer
	 */
	private function main(array $args, string $dir, RecordingRunner $runner, ?string &$output = null, ?string $tool = null, array $composer = ['composer']): int {
		$in = fopen('php://memory', 'w+');
		$out = fopen('php://memory', 'w+');
		self::assertNotFalse($in);
		self::assertNotFalse($out);
		$status = Cli::main(['upgrade.php', ...$args], $dir, $in, $out, $runner, $tool, $composer);
		rewind($out);
		$output = (string) stream_get_contents($out);
		fclose($in);
		fclose($out);
		return $status;
	}

	private function upgrade(string $dir): Upgrade {
		return new Upgrade(new Git($dir), 'origin');
	}

	/**
	 * An "origin" repository: one commit per tag, with the notes and, when
	 * given, the tool's text, then $after more commits on master.
	 * @param list<string> $tags
	 */
	private function origin(array $tags, int $after = 0, ?string $tool = null): void {
		$dir = "{$this->root}/origin";
		mkdir($dir);
		$this->git($dir, ['init', '-q', '-b', 'master']);
		mkdir("{$dir}/docs");
		file_put_contents("{$dir}/docs/UPGRADE_NOTES.md", self::NOTES);
		// the tool runs only in a checkout that has bin/cli.php
		mkdir("{$dir}/bin");
		file_put_contents("{$dir}/bin/cli.php", "<?php\n");
		if ($tool !== null) {
			file_put_contents("{$dir}/" . Upgrade::TOOL, "{$tool}\n");
		}
		foreach ($tags as $tag) {
			// each release's own composer files, for the requirements check
			file_put_contents("{$dir}/composer.json", "{\"name\": \"{$tag}\"}");
			file_put_contents("{$dir}/composer.lock", "{\"lock\": \"{$tag}\"}");
			$this->commit($dir, 'file.txt', $tag);
			$this->git($dir, ['tag', $tag]);
		}
		for ($i = 1; $i <= $after; $i++) {
			$this->commit($dir, 'file.txt', "after {$i}");
		}
	}

	// A master clone with a commit of its own, and a remote master rewritten under it
	private function rewrittenMaster(): string {
		$this->origin(['v2.1.1', 'v2.2.0'], 1);
		$clone = $this->clone('master');
		$this->commit($clone, 'own.txt', 'a commit of its own');
		// the clone's commit is not on the remote's master, nor the remote's on the clone
		$this->git("{$this->root}/origin", ['-c', 'user.name=t', '-c', 'user.email=t@example.com', 'commit', '-q', '--amend', '-m', 'rewritten']);
		$this->git($clone, ['fetch', '-q', 'origin']);
		return $clone;
	}

	private function clone(string $checkout): string {
		$dir = "{$this->root}/clone";
		$this->git($this->root, ['clone', '-q', "{$this->root}/origin", $dir]);
		if ($checkout !== 'master') {
			$this->git($dir, ['checkout', '-q', '--detach', $checkout]);
		}
		return $dir;
	}

	private function commit(string $dir, string $file, string $text): void {
		if (!is_dir(dirname("{$dir}/{$file}"))) {
			mkdir(dirname("{$dir}/{$file}"));
		}
		file_put_contents("{$dir}/{$file}", "{$text}\n");
		$this->git($dir, ['add', '-A']);
		$this->git($dir, ['-c', 'user.name=t', '-c', 'user.email=t@example.com', 'commit', '-q', '-m', $text]);
	}

	/** @param list<string> $args */
	private function git(string $dir, array $args): void {
		(new Git($dir))->out($args);
	}

	private function executable(string $file, string $text, int $mode = 0755): void {
		$path = "{$this->root}/{$file}";
		if (!is_dir(dirname($path))) {
			mkdir(dirname($path));
		}
		file_put_contents($path, $text);
		chmod($path, $mode);
	}

	private function remove(string $path): void {
		if (is_link($path) || is_file($path)) {
			unlink($path);
			return;
		}
		if (!is_dir($path)) {
			return;
		}
		$entries = scandir($path);
		foreach ($entries === false ? [] : $entries as $entry) {
			if ($entry !== '.' && $entry !== '..') {
				$this->remove("{$path}/{$entry}");
			}
		}
		rmdir($path);
	}
}
