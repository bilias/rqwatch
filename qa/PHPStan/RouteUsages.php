<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 The routes, for the dead-code detector (shipmonk/dead-code-detector, in
 qa/phpstan.neon): Routes::load() names each action as a string,
 'App\Controllers\X::method', and Symfony's ControllerResolver creates the
 controller and calls the method, which the detector cannot see. Without
 this every routed action and controller constructor reads as unused; with
 it an action that loses its route is reported.
*/

namespace Qa\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use ShipMonk\PHPStan\DeadCode\Graph\ClassMethodRef;
use ShipMonk\PHPStan\DeadCode\Graph\ClassMethodUsage;
use ShipMonk\PHPStan\DeadCode\Graph\UsageOrigin;
use ShipMonk\PHPStan\DeadCode\Provider\MemberUsageProvider;

final class RouteUsages implements MemberUsageProvider
{
	#[\Override]
	public function getUsages(Node $node, Scope $scope): array {
		if (!$node instanceof String_ || !str_ends_with($scope->getFile(), '/app/Core/Routing/Routes.php')) {
			return [];
		}
		if (preg_match('~^(App\\\\Controllers\\\\\w+)::(\w+)$~D', $node->value, $m) !== 1) {
			return [];
		}

		$origin = UsageOrigin::createRegular($node, $scope);
		return [
			new ClassMethodUsage($origin, new ClassMethodRef($m[1], $m[2], false)),
			new ClassMethodUsage($origin, new ClassMethodRef($m[1], '__construct', false)),
		];
	}
}
