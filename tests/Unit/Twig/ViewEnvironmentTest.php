<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 ViewEnvironment::withoutRequest(), the views of a mail sent outside a
 page: built anew on each call, with rqwatch's functions and the globals,
 uncached on a command line. A template that asks for a route or a CSRF
 token fails, saying which of the two there is none of. Each in a process
 of its own, as a command line (without CLI_MODE the cache directory would
 be made in the checkout).
*/

namespace Tests\Unit\Twig;

use App\Configuration\AppConfig;
use App\Twig\RqwatchExtension;
use App\Twig\ViewEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RuntimeException;
use Tests\Unit\UnitTestCase;
use Twig\Error\RuntimeError;

final class ViewEnvironmentTest extends UnitTestCase
{
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testWithoutRequest(): void {
		define('CLI_MODE', true);
		$twig = ViewEnvironment::withoutRequest();
		$this->assertNotSame($twig, ViewEnvironment::withoutRequest());
		$this->assertSame([false, true], [$twig->getCache(), $twig->hasExtension(RqwatchExtension::class)]);
		$this->assertSame(AppConfig::APP_NAME, $twig->getGlobals()['APP_NAME'] ?? null);
		$this->assertSame('delivered', $twig->createTemplate("{{ getDelivery('no action') }}")->render());
	}

	/** @return array<string, array{string, string}> template => what the views have none of */
	public static function requestBound(): array {
		return [
			'a route by name' => ["{{ get_route('login') }}", 'Views without a request have no URL generator'],
			'a route' => ["{{ route('LOGIN') }}", 'Views without a request have no URL generator'],
			'the logout token' => ['{{ logout_token() }}', 'Views without a request have no CSRF manager'],
		];
	}

	#[DataProvider('requestBound')]
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testNeedsARequest(string $template, string $message): void {
		define('CLI_MODE', true);
		$twig = ViewEnvironment::withoutRequest();
		try {
			$twig->createTemplate($template)->render();
			$this->fail('rendered');
		} catch (RuntimeError $e) {
			$previous = $e->getPrevious();
			$this->assertInstanceOf(RuntimeException::class, $previous);
			$this->assertSame($message, $previous->getMessage());
		}
	}
}
