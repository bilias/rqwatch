<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 The boot-time config check: config.php and the local example pass as
 shipped, every failing setting is reported, nothing is converted (an int
 written as a string is refused), and every setting the code reads by name
 has a type.
*/

namespace Tests\Unit\Core;

use App\Configuration\Config;
use App\Configuration\ConfigValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\UnitTestCase;

final class ConfigValidatorTest extends UnitTestCase
{
	/** @return array<string, mixed> config.php with config.local-example.php over it */
	private static function shipped(): array {
		$dir = dirname(__DIR__, 3) . '/config';
		return array_merge(
			Config::loadConfigFile("{$dir}/config.php"),
			Config::loadConfigFile("{$dir}/config.local-example.php"),
		);
	}

	public function testShippedConfigPasses(): void {
		$vars = self::shipped();
		$this->assertSame([], array_values(array_diff(array_keys(ConfigValidator::TYPES), array_keys($vars))), 'typed but not shipped');
		$this->assertSame([], ConfigValidator::errors($vars));
	}

	public function testEveryFailureReported(): void {
		$vars = [
			'MAP_FILE_PERM' => '0644',
			'show_charts' => 'false',
			'items_per_page' => 50.0,
			'API_SERVERS' => 'mx1',
			'dns_resolv_redis_key' => ' ',
			'MAP_DIR' => null,
		] + self::shipped();
		$this->assertSame([
			'API_SERVERS must be an array, not string',
			'MAP_DIR is not set',
			'MAP_FILE_PERM must be an integer, not string',
			'items_per_page must be an integer, not float',
			'show_charts must be true or false, not string',
			'dns_resolv_redis_key is empty',
		], ConfigValidator::errors($vars));
	}

	// show_user_rspamd_symbols: one of its three values, and shipped as the first, the default
	public function testUserSymbols(): void {
		$this->assertSame('names', self::shipped()['show_user_rspamd_symbols'] ?? null);
		foreach (['names', 'all', 'none'] as $value) {
			$this->assertSame([], ConfigValidator::errors(['show_user_rspamd_symbols' => $value] + self::shipped()));
		}
		$this->assertSame(
			["show_user_rspamd_symbols must be 'names', 'all', 'none', not 'All'"],
			ConfigValidator::errors(['show_user_rspamd_symbols' => 'All'] + self::shipped())
		);
		$this->assertSame(
			['show_user_rspamd_symbols must be a string, not bool'],
			ConfigValidator::errors(['show_user_rspamd_symbols' => true] + self::shipped())
		);
	}

	/** @return array<string, array{mixed, list<string>}> notification_domains, the errors */
	public static function notificationDomains(): array {
		$entries = ['notification_domains must be a list of domain names'];
		return [
			'not set' => [null, []],
			'empty' => [[], []],
			'names' => [['example.org', ' example.com '], []],
			'a blank entry' => [['example.org', ' '], $entries],
			'an entry that is no string' => [[5, 'example.org'], $entries],
			'no list' => ['example.org', ['notification_domains must be an array, not string']],
		];
	}

	/** notification_domains: shipped empty (every recipient is notified); each entry a name
	 * @param list<string> $errors
	 */
	#[DataProvider('notificationDomains')]
	public function testNotificationDomains(mixed $domains, array $errors): void {
		$this->assertSame([], self::shipped()['notification_domains'] ?? null);
		$this->assertSame($errors, ConfigValidator::errors(['notification_domains' => $domains] + self::shipped()));
	}

	// a config written before the setting: nothing to report
	public function testNotificationDomainsLeftOut(): void {
		$vars = self::shipped();
		unset($vars['notification_domains']);
		$this->assertSame([], ConfigValidator::errors($vars));
	}

	// API_SERVERS entries: each failing key reported, after the top-level settings
	/** @return array<string, array{mixed, list<string>}> search_filters_max, the errors */
	public static function searchFiltersMax(): array {
		return [
			'the least' => [1, []],
			'the most the search page lists' => [100, []],
			'none' => [0, ['search_filters_max must be 1 to 100, not 0']],
			'below none' => [-1, ['search_filters_max must be 1 to 100, not -1']],
			'one more than the page lists' => [101, ['search_filters_max must be 1 to 100, not 101']],
			'no integer' => ['20', ['search_filters_max must be an integer, not string']],
		];
	}

	/**
	 * search_filters_max: shipped as 20; from 1 to as many as the search page's Remove links can number
	 * @param list<string> $errors
	 */
	#[DataProvider('searchFiltersMax')]
	public function testSearchFiltersMax(mixed $max, array $errors): void {
		$this->assertSame(20, self::shipped()['search_filters_max'] ?? null);
		$this->assertSame($errors, ConfigValidator::errors(['search_filters_max' => $max] + self::shipped()));
	}

	// left out, it is no error: the search then takes the most the page lists
	public function testSearchFiltersMaxLeftOut(): void {
		$vars = self::shipped();
		unset($vars['search_filters_max']);
		$this->assertSame([], ConfigValidator::errors($vars));
	}

	public function testApiServerEntries(): void {
		$vars = ['MAP_FILE_PERM' => '0644', 'API_SERVERS' => [
			0 => ['url' => 'https://mx5.example'],
			'mx1' => ['url' => 'https://mx1.example', 'stat_url' => null, 'options' => ['verify_peer' => false]],
			'mx2' => ['url' => ['https://mx2.example'], 'fuzzy_url' => 5],
			'mx3' => 'https://mx3.example',
			'mx4' => ['options' => ['verify_peer']],
		]] + self::shipped();
		$this->assertSame([
			'MAP_FILE_PERM must be an integer, not string',
			'API_SERVERS must be keyed by server name, not 0',
			"API_SERVERS['mx2']['url'] must be a string, not array",
			"API_SERVERS['mx2']['fuzzy_url'] must be a string, not int",
			"API_SERVERS['mx3'] must be an array, not string",
			"API_SERVERS['mx4']['options'] must be an array of HttpClient options by name",
		], ConfigValidator::errors($vars));
	}

	// a type no setting declares matches nothing
	public function testUnknownTypeMatchesNothing(): void {
		$this->assertFalse(ConfigValidator::matches('x', 'text'));
	}

	public function testAcceptedForms(): void {
		$vars = [
			'show_charts' => 1, 'dns_resolv' => 0,
			'notification_score' => 50,
			'geoip_country_db' => null,
		] + self::shipped();
		unset($vars['admin_notification_rcpt']);
		$this->assertSame([], ConfigValidator::errors($vars));
	}

	// every setting read by name through Config is typed
	public function testEveryReadSettingTyped(): void {
		$keys = [];
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/app'));
		/** @var mixed $file */
		foreach ($files as $file) {
			if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
				preg_match_all("/Config::get(?:Int|IntOr|String|RequiredString|Bool|Float|Array)?\('([A-Za-z0-9_]+)'/",
					(string) file_get_contents($file->getPathname()), $m);
				$keys = [...$keys, ...$m[1]];
			}
		}
		$this->assertNotSame([], $keys);
		$this->assertSame([], array_values(array_diff(array_unique($keys), array_keys(ConfigValidator::TYPES))));
	}
}
