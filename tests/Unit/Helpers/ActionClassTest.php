<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 What a mail's action and symbols show: getDelivery()'s delivery text, the
 symbols sorted by score toward the mail's score, and the fuzzy hits with
 their labels. The CSS classes are in Tests\Unit\Twig\MailClassesTest.
*/

namespace Tests\Unit\Helpers;

use App\Utils\Helper;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\UnitTestCase;

final class ActionClassTest extends UnitTestCase
{
	/** @return array<string, array{string|null, string|null}> */
	public static function deliveryCases(): array {
		return [
			'no action' => ['no action', 'delivered'],
			'add header' => ['add header', 'delivered'],
			'rewrite subject' => ['rewrite subject', 'delivered'],
			'greylist' => ['greylist', 'greylisted'],
			'soft reject' => ['soft reject', 'temporarily rejected (greylisted or rate-limited)'],
			'reject' => ['reject', 'rejected and notified sender'],
			'discard' => ['discard', 'discarded without notifying sender'],
			'unknown action' => ['some new action', 'delivered'],
			'null' => [null, null],
			'empty' => ['', null],
			'zero' => ['0', null],
		];
	}

	#[DataProvider('deliveryCases')]
	public function testGetDelivery(?string $action, ?string $expected): void {
		$this->assertSame($expected, Helper::getDelivery($action));
	}

	// the symbols that pushed the mail toward its score come first
	public function testGetScores(): void {
		$symbols = [
			['name' => 'A', 'score' => 1.0],
			['name' => 'B', 'score' => 5.0],
			['name' => 'C', 'score' => -2.0],
		];
		$this->assertSame(['B', 'A', 'C'], array_column(Helper::get_scores($symbols, 10.0), 'name'));
		$this->assertSame(['C', 'A', 'B'], array_column(Helper::get_scores($symbols, -3.0), 'name'));
		$this->assertSame(['C', 'A', 'B'], array_column(Helper::get_scores($symbols, 0.0), 'name'));
		$this->assertSame([], Helper::get_scores([], 1.0));
	}

	public function testGetFuzzyHits(): void {
		$symbols = [
			['name' => 'RQWATCH_FUZZY_DENIED'],
			['name' => 'BAYES_SPAM'],
			['name' => 'rqwatch_fuzzy_white'],
		];
		// labels are keyed by the upper-case name; an unlabelled hit shows its name
		$this->assertSame([
			['label' => 'RQWATCH_FUZZY_DENIED', 'class' => 'rqwatch_fuzzy'],
			['label' => 'Not spam', 'class' => 'rqwatch_fuzzy_white'],
		], Helper::getFuzzyHits($symbols, ['RQWATCH_FUZZY_WHITE' => 'Not spam']));
		$this->assertSame([], Helper::getFuzzyHits([], []));
	}

}
