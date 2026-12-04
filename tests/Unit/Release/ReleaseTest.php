<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 qa/release.php, the release commit's edits: VERSION, the CHANGELOG heading,
 the upgrade notes' block (Development renamed, or "Nothing to change.") and
 their index made again from the blocks, and the release the docs check out.
 A version already there, a missing heading and a checkout with changes to
 its files or a tag as high are refused, and then nothing is written.
*/

namespace Tests\Unit\Release;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RqwatchRelease\Refused;
use RqwatchRelease\Release;

require_once __DIR__ . '/../../../qa/release.php';

final class ReleaseTest extends TestCase
{
	private const string NOTES = <<<'MD'
		# Upgrade notes

		## How to upgrade

		### With the upgrade tool (from 2.x)
		```
		php bin/upgrade.php
		```

		### By hand:

		1. Find the version you run now.
		2. **Before upgrading**: do the Before upgrading steps of every version below that is newer
		   than yours, oldest first, up to the one you are installing:\
		   [Development](#development) | [v2.2.1](#v221) | [Older versions](#older-versions)
		3. **Upgrade**:
		   ```
		   git checkout v2.2.1
		   ```

		## Version

		---

		### Development

		#### Before upgrading
		1. A step.

		---

		### [v2.2.1](https://github.com/bilias/rqwatch/releases/tag/v2.2.1)
		Released 2026-11-30

		---

		### Older versions

		Upgrade to 2.x is supported from 1.8.4 only.

		MD;

	private string $root = '';

	#[\Override]
	protected function setUp(): void {
		$root = tempnam(sys_get_temp_dir(), 'rqwatch-release-test-');
		self::assertNotFalse($root);
		unlink($root);
		mkdir($root);
		$this->root = $root;
	}

	#[\Override]
	protected function tearDown(): void {
		$this->remove($this->root);
	}

	/** @return array<string, array{string, string|null}> */
	public static function versions(): array {
		return [
			'plain' => ['2.2.2', '2.2.2'],
			'with v' => ['v2.10.0', '2.10.0'],
			'two parts' => ['2.2', null],
			'a suffix' => ['2.2.2-dev', null],
			'a final line feed' => ["2.2.2\n", null],
		];
	}

	#[DataProvider('versions')]
	public function testAVersionIsXYZWithOrWithoutV(string $given, ?string $version): void {
		if ($version === null) {
			$this->expectException(Refused::class);
		}
		self::assertSame($version, Release::version($given));
	}

	public function testAppConfigGetsTheVersion(): void {
		$text = "final class AppConfig\n{\n\tpublic const string VERSION = '2.2.2-dev';\n}\n";
		self::assertSame("final class AppConfig\n{\n\tpublic const string VERSION = '2.2.2';\n}\n", Release::appConfig($text, '2.2.2'));

		$this->expectException(Refused::class);
		Release::appConfig("final class AppConfig\n{\n}\n", '2.2.2');
	}

	public function testTheChangelogGetsTheReleaseHeadingUnderTheDevBranch(): void {
		$text = "# CHANGELOG\n\n## Master Dev Branch\n\n### 2026-12-03\n- A change\n";

		self::assertSame("# CHANGELOG\n\n## Master Dev Branch\n\n## Version v2.2.2 - Released: 2026-12-04\n\n### 2026-12-03\n- A change\n",
			Release::changelog($text, '2.2.2', '2026-12-04'));
	}

	public function testAChangelogThatHasTheVersionIsRefused(): void {
		$this->expectException(Refused::class);
		$this->expectExceptionMessage('CHANGELOG.md already has v2.2.2.');
		Release::changelog("## Master Dev Branch\n\n## Version v2.2.2 - Released: 2026-12-04\n\n", '2.2.2', '2026-12-04');
	}

	public function testAChangelogWithoutTheDevBranchIsRefused(): void {
		$this->expectException(Refused::class);
		$this->expectExceptionMessage('has no "## Master Dev Branch" heading');
		Release::changelog("# CHANGELOG\n\n## Version v2.2.1 - Released: 2026-11-30\n", '2.2.2', '2026-12-04');
	}

	public function testDevelopmentBecomesTheVersionAndTheIndexFollows(): void {
		$notes = Release::upgradeNotes(self::NOTES, '2.2.2', '2026-12-04');

		self::assertStringNotContainsString('Development', $notes);
		self::assertStringContainsString("---\n\n### [v2.2.2](https://github.com/bilias/rqwatch/releases/tag/v2.2.2)\nReleased 2026-12-04\n\n"
			. "#### Before upgrading\n1. A step.\n", $notes);
		self::assertStringContainsString("up to the one you are installing:\\\n"
			. "   [v2.2.2](#v222) | [v2.2.1](#v221) | [Older versions](#older-versions)\n3. ", $notes);
	}

	public function testWithoutDevelopmentTheVersionSaysNothingToChange(): void {
		$released = Release::upgradeNotes(self::NOTES, '2.2.2', '2026-12-04');

		$notes = Release::upgradeNotes($released, '2.2.3', '2026-12-20');

		self::assertStringContainsString("---\n\n### [v2.2.3](https://github.com/bilias/rqwatch/releases/tag/v2.2.3)\nReleased 2026-12-20\n\n"
			. "Nothing to change.\n\n---\n\n### [v2.2.2](", $notes);
		self::assertStringContainsString("   [v2.2.3](#v223) | [v2.2.2](#v222) | [v2.2.1](#v221) | [Older versions](#older-versions)\n", $notes);
	}

	/** @return array<string, array{string, string}> */
	public static function badNotes(): array {
		$released = str_replace('### Development', '### [v2.2.2](https://github.com/bilias/rqwatch/releases/tag/v2.2.2)', self::NOTES);
		return [
			'the version is there' => [$released, 'already has v2.2.2'],
			'two Development' => [self::NOTES . "### Development\n", 'more than one Development block'],
			'no version block' => ["# Upgrade notes\n\n### Older versions\n", 'has no version block'],
			'no index' => [str_replace('up to the one you are installing:\\', 'up to yours:', self::NOTES), 'has no version index'],
		];
	}

	#[DataProvider('badNotes')]
	public function testUpgradeNotesThatCannotTakeTheVersionAreRefused(string $notes, string $message): void {
		$this->expectException(Refused::class);
		$this->expectExceptionMessage($message);
		Release::upgradeNotes($notes, '2.2.2', '2026-12-04');
	}

	public function testTheIndexListsOnlyTheVersionBlocks(): void {
		self::assertSame(['Development', 'v2.2.1', 'Older versions'], Release::blocks(self::NOTES));
	}

	public function testTheIndexWrapsAsTheNotesHaveIt(): void {
		$blocks = ['Development', 'v2.2.1', 'v2.2.0', 'v2.1.2', 'v2.1.1', 'v2.1.0', 'v1.8.4', 'Older versions'];

		self::assertSame([
			'   [Development](#development) | [v2.2.1](#v221) | [v2.2.0](#v220) | [v2.1.2](#v212) |',
			'   [v2.1.1](#v211) | [v2.1.0](#v210) | [v1.8.4](#v184) | [Older versions](#older-versions)',
		], Release::index($blocks));
	}

	public function testTheDocsCheckOutTheNewRelease(): void {
		$text = "git fetch --tags origin\ngit checkout v2.2.1\n  git checkout v2.2.1\ngit checkout origin/master -- bin/upgrade.php\n";

		self::assertSame("git fetch --tags origin\ngit checkout v2.2.2\n  git checkout v2.2.2\ngit checkout origin/master -- bin/upgrade.php\n",
			Release::pinned($text, '2.2.2', 'docs/INSTALL.md'));
	}

	public function testADocWithoutACheckoutOfAReleaseIsRefused(): void {
		$this->expectException(Refused::class);
		$this->expectExceptionMessage('docs/INSTALL.md has no git checkout vX.Y.Z.');
		Release::pinned("git checkout origin/master -- bin/upgrade.php\n", '2.2.2', 'docs/INSTALL.md');
	}

	public function testTheReleaseEditsTheFilesAndPrintsTheCommitAndTag(): void {
		$this->checkout();

		self::assertSame(0, $this->main(['2.2.2'], $output));

		self::assertStringContainsString("VERSION = '2.2.2';", $this->file(Release::APP_CONFIG));
		self::assertStringContainsString('## Version v2.2.2 - Released: 2026-12-04', $this->file(Release::CHANGELOG));
		self::assertStringContainsString('### [v2.2.2](', $this->file(Release::NOTES));
		self::assertStringContainsString("   git checkout v2.2.2\n", $this->file(Release::NOTES));
		foreach (Release::PINNED as $file) {
			self::assertSame("git checkout v2.2.2\n", $this->file($file));
		}
		self::assertStringContainsString("  git commit -m \"Bump up version to 2.2.2\"\n  git tag -a v2.2.2 -m \"tag v2.2.2\"\n", $output);
		self::assertStringContainsString('Warning: there is no docs/releases/RELEASE_NOTES-v2.2.2.md.', $output);
	}

	public function testWithItsReleaseNotesThereIsNoWarning(): void {
		$this->checkout(['docs/releases/RELEASE_NOTES-v2.2.2.md' => "# v2.2.2\n"]);

		self::assertSame(0, $this->main(['v2.2.2'], $output));

		self::assertStringNotContainsString('Warning', $output);
	}

	public function testAVersionNotAboveTheTagsIsRefusedAndNothingChanges(): void {
		$this->checkout();

		self::assertSame(1, $this->main(['2.2.1'], $output));

		self::assertSame("Refused: v2.2.1 is tagged already: give a version higher than it.\n", $output);
		self::assertSame('', $this->git(['status', '--porcelain']));
	}

	public function testACheckoutWithChangesIsRefused(): void {
		$this->checkout();
		file_put_contents("{$this->root}/CHANGELOG.md", "changed\n");

		self::assertSame(1, $this->main(['2.2.2'], $output));

		self::assertStringContainsString('The checkout has local changes', $output);
	}

	public function testAnUntrackedFileIsNoChange(): void {
		$this->checkout();
		file_put_contents("{$this->root}/notes.txt", "mine\n");

		self::assertSame(0, $this->main(['2.2.2'], $output));
	}

	public function testOneFileThatCannotTakeTheVersionChangesNone(): void {
		$this->checkout(['docs/INSTALL.md' => "no checkout here\n"]);

		self::assertSame(1, $this->main(['2.2.2'], $output));

		self::assertSame("Refused: docs/INSTALL.md has no git checkout vX.Y.Z.\n", $output);
		self::assertSame('', $this->git(['status', '--porcelain']));
	}

	public function testUsage(): void {
		self::assertSame(0, $this->main(['--help'], $output));
		self::assertStringStartsWith('Usage: composer release -- X.Y.Z', $output);
		self::assertSame(2, $this->main([], $output));
		self::assertSame(2, $this->main(['2.2.2', '2.2.3'], $output));
	}

	/**
	 * @param list<string> $args
	 * @param-out string $output
	 */
	private function main(array $args, ?string &$output = null): int {
		$out = fopen('php://memory', 'w+');
		self::assertNotFalse($out);
		$status = Release::main(['release.php', ...$args], $this->root, $out, '2026-12-04');
		rewind($out);
		$output = (string) stream_get_contents($out);
		fclose($out);
		return $status;
	}

	/**
	 * A checkout tagged v2.2.1 with the files the release edits
	 * @param array<string, string> $files more files, or other text for one
	 */
	private function checkout(array $files = []): void {
		$files += [
			Release::APP_CONFIG => "\tpublic const string VERSION = '2.2.2-dev';\n",
			Release::CHANGELOG => "# CHANGELOG\n\n## Master Dev Branch\n\n### 2026-12-03\n- A change\n",
			Release::NOTES => self::NOTES,
		];
		foreach (Release::PINNED as $file) {
			$files += [$file => "git checkout v2.2.1\n"];
		}
		foreach ($files as $file => $text) {
			if (!is_dir(dirname("{$this->root}/{$file}"))) {
				mkdir(dirname("{$this->root}/{$file}"), 0777, true);
			}
			file_put_contents("{$this->root}/{$file}", $text);
		}
		$this->git(['init', '-q', '-b', 'master']);
		$this->git(['add', '-A']);
		$this->git(['-c', 'user.name=t', '-c', 'user.email=t@example.com', 'commit', '-q', '-m', 'v2.2.1']);
		$this->git(['tag', 'v2.2.1']);
	}

	private function file(string $file): string {
		return (string) file_get_contents("{$this->root}/{$file}");
	}

	/** @param list<string> $args */
	private function git(array $args): string {
		$pipes = [];
		$process = proc_open(['git', ...$args], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
		self::assertNotFalse($process);
		$output = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		self::assertSame(0, proc_close($process), 'git ' . implode(' ', $args));
		return trim($output);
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
		foreach ($entries === false ? [] : array_diff($entries, ['.', '..']) as $entry) {
			$this->remove("{$path}/{$entry}");
		}
		rmdir($path);
	}
}
