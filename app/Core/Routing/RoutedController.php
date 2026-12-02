<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Core\Routing;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/*
 A controller the router hands the request, its session attached, and the
 URL generator before calling the route's method; any other callable gets
 neither. App\Controllers\Controller is the one implementation.
*/
interface RoutedController
{
	public function setRequest(Request $request): void;

	public function setUrlGenerator(UrlGeneratorInterface $urlGenerator): void;
}
