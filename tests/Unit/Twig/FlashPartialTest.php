<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 partials/flash.html.twig: a flash message is escaped text, each line
 ending in <br />. A URL in it, from a map entry, a mail or our own help
 text, is shown as text, never as a link. In a process of its own, as a
 command line (without CLI_MODE the cache directory would be made in the
 checkout).
*/

namespace Tests\Unit\Twig;

use App\Twig\ViewEnvironment;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Unit\UnitTestCase;

final class FlashPartialTest extends UnitTestCase
{
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testMessagesAreTextWithoutLinks(): void {
		define('CLI_MODE', true);
		$html = ViewEnvironment::withoutRequest()->render('partials/flash.html.twig', ['flashes' => [
			'error' => ["Entry 'URL (full): https://share.google/1BHPHpTAQ4tPpAK8A' already exists in Map 'Body URL (full)'"],
			'warning' => ["Database migration: 'X' is pending.\nhttps://github.com/bilias/rqwatch/blob/master/docs/DB_MIGRATION.md"],
			'info' => ['<b>bold</b> & "quoted"'],
		]]);

		$this->assertStringNotContainsString('<a', $html);
		$this->assertStringContainsString('<div class="flash-error">', $html);
		$this->assertStringContainsString("Entry &#039;URL (full): https://share.google/1BHPHpTAQ4tPpAK8A&#039; already exists in Map &#039;Body URL (full)&#039;", $html);
		$this->assertStringContainsString("is pending.<br />\nhttps://github.com/bilias/rqwatch/blob/master/docs/DB_MIGRATION.md", $html);
		$this->assertStringContainsString('&lt;b&gt;bold&lt;/b&gt; &amp; &quot;quoted&quot;', $html);
	}
}
