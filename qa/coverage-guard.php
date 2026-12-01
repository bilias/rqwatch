<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 Config of coverage-guard (qa/coverage-guard.sh, composer coverage-guard):
 every method of app/ that a change touches must have REQUIRED percent of its
 executable lines run by the unit suite. Exempt is code the unit suite cannot
 run, which the integration and e2e suites test instead.
*/

use ShipMonk\CoverageGuard\Config;
use ShipMonk\CoverageGuard\Hierarchy\CodeBlock;
use ShipMonk\CoverageGuard\Rule\CoverageError;
use ShipMonk\CoverageGuard\Rule\CoverageRule;
use ShipMonk\CoverageGuard\Rule\EnforceCoverageForMethodsRule;
use ShipMonk\CoverageGuard\Rule\InspectionContext;

$rule = new class implements CoverageRule {
	// percent of a changed method's executable lines the unit suite must run
	private const int REQUIRED = 80;

	// schema changes and their commands: they need a real database
	// (tests/Integration/Migrations)
	private const string EXEMPT_CLASSES = '~^App\\\\(?:Core\\\\Database\\\\Migrations\\\\\w+|Console\\\\Migrate\w+)$~D';

	// the boot and the request entry: every integration and e2e request runs
	// them, and bootFailure() and run() end the process
	private const array EXEMPT_METHODS = [
		'App\Core\Kernel::__construct',
		'App\Core\Kernel::boot',
		'App\Core\Kernel::loadDotenv',
		'App\Core\Kernel::verifyDatabaseSchema',
		'App\Core\Kernel::bootFailure',
		'App\Core\Routing\Router::run',
	];

	private EnforceCoverageForMethodsRule $methods;

	public function __construct() {
		$this->methods = new EnforceCoverageForMethodsRule(self::REQUIRED);
	}

	#[\Override]
	public function inspect(CodeBlock $codeBlock, InspectionContext $context): ?CoverageError {
		$class = $context->getClassName() ?? '';
		$method = $class . '::' . ($context->getMethodName() ?? '');
		if (preg_match(self::EXEMPT_CLASSES, $class) === 1 || in_array($method, self::EXEMPT_METHODS, true)) {
			return null;
		}
		return $this->methods->inspect($codeBlock, $context);
	}
};

return (new Config())->addRule($rule);
