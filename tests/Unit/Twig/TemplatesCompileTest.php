<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 Every template in app/Views compiles with the views' own Twig: rqwatch's
 functions and filters, the form theme and the trans filter, as
 twigFormView() builds it. A syntax error, or a function, filter, test or
 tag that does not exist, fails here, also in a template no other test
 renders. Compiling does not run the template, so it does not check what
 an include or extends names. In a process of its own, as a command line:
 the view then has no cache directory.
*/

namespace Tests\Unit\Twig;

use App\Configuration\AppConfig;
use App\Controllers\ViewController;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Tests\Unit\UnitTestCase;
use Twig\Error\Error;

final class TemplatesCompileTest extends UnitTestCase
{
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testEveryTemplateCompiles(): void {
		define('CLI_MODE', true);
		$controller = new ViewController();
		$request = new Request();
		$request->setSession(new Session(new MockArraySessionStorage()));
		$controller->setRequest($request);
		$twig = $controller->twigFormView($request);

		$names = [];
		$failed = [];
		/** @var SplFileInfo $file */
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(AppConfig::VIEWS_PATH, FilesystemIterator::SKIP_DOTS)) as $file) {
			if ($file->getExtension() !== 'twig') {
				continue;
			}
			$name = substr($file->getPathname(), strlen(AppConfig::VIEWS_PATH) + 1);
			$names[] = $name;
			try {
				$twig->compileSource($twig->getLoader()->getSourceContext($name));
			} catch (Error $e) {
				$failed[] = "{$name}: {$e->getMessage()}";
			}
		}

		$this->assertNotSame([], $names, 'no template found in ' . AppConfig::VIEWS_PATH);
		$this->assertSame([], $failed);
	}
}
