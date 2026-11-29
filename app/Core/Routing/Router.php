<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2025 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/
namespace App\Core\Routing;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;

use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;

use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

use App\Configuration\AppConfig;

use App\Core\App;

use App\Utils\Helper;

use App\Core\SessionManager;
use App\Core\Middleware\AuthMiddleware;
use App\Core\Middleware\Authorization;

use App\Controllers\Controller;

use RuntimeException;
use Throwable;

// https://symfony.com/doc/current/create_framework/http_kernel_controller_resolver.html

final class Router
{

	/** @param list<class-string> $defaultMiddlewareClasses */
	public function dispatch(
			RouteCollection $routes,
			// array $middlewareMap,
			array $defaultMiddlewareClasses,
	): Response {

		$webHost   = Helper::env_required('WEB_HOST');
		$webScheme = Helper::env_required('WEB_SCHEME');
		$webBase   = Helper::env_required('WEB_BASE');

		// Request initialization
		$request = Request::createFromGlobals();

		$context = new RequestContext();
		$context->fromRequest($request);
		$matcher = new UrlMatcher($routes, $context);

		// support subfolder
		$context->setHost($webHost);
		$context->setScheme($webScheme);
		$context->setBaseUrl($webBase);

		$urlGenerator = new UrlGenerator($routes, $context);
		$loginUrl = $urlGenerator->generate(RouteName::LOGIN->value);

		$fileLogger = App::fileLogger();

		try {
			/** @var mixed $value */
			foreach ($matcher->match($request->getPathInfo()) as $name => $value) {
				$request->attributes->set((string) $name, $value);
			}

			$controllerResolver = new ControllerResolver();
			/** @var callable $controller every route in Routes::load() sets _controller, so never false */
			$controller = $controllerResolver->getController($request);

			$argumentResolver = new ArgumentResolver();
			$arguments = $argumentResolver->getArguments($request, $controller);

			// Inject request and session into controllers:
			if (is_array($controller) && is_object($controller[0])) {
				if ($controller[0] instanceof Controller) {
					// Session initialization
					// $session = SessionManager::getSession();
					$request->setSession(SessionManager::getSession());

					// $request->attributes->set('request_id', spl_object_id($request));

					// inject request and session
					$controller[0]->setRequest($request);
					// inject urlGenerator
					$controller[0]->setUrlGenerator($urlGenerator);
				}
			} else {
				return new Response("What?", 404);
			}

			/** @var mixed $route */
			$route = $request->attributes->get('_route');
			// not text: matches no PUBLIC_ROUTES entry below
			$request_route = is_string($route) ? $route : '';

			/** @var mixed $declared */
			$declared = $request->attributes->get('_middleware');

			// moved middleware inside routes->add
			/*
			if (array_key_exists($request_route, $middlewareMap)) {
				$middlewareClasses = $middlewareMap[$request->attributes->get('_route')];
			}
			*/

			// play safe incase route is missing from $middlewareMap
			if ($declared === null || $declared === []) {
				$fileLogger->warning("$request_route does not have a _middleware. Using defaultMiddlewareClasses");
				$middlewareClasses = $defaultMiddlewareClasses;
			} else {
				$middlewareClasses = self::classList($declared);
				if ($middlewareClasses === null) {
					$fileLogger->critical(
						"Route '{$request_route}' declares a _middleware that is not a list of class names; refusing to dispatch"
					);
					return new Response('Internal Server Error', 500);
				}
			}

			// Final callable that runs the controller
			$controllerHandler = function (Request $request)
				use ($controller, $arguments): Response
			{
				return self::controllerResponse(call_user_func_array($controller, $arguments));
				//return $controller(...$arguments);
			};

			if ($middlewareClasses[0] !== 'NO_MIDDLEWARE') {
				// Wrap controller with middleware layers (from last to first)
				$middlewareChain = $controllerHandler;

				foreach (array_reverse($middlewareClasses) as $middlewareClass) {
					$next = $middlewareChain;
					$middlewareChain = function (Request $request) use (
						$middlewareClass,
						$next,
						$urlGenerator
					): Response {
						//$middleware = new $middlewareClass($urlGenerator);
						// add logger in middleware
						$middleware = $this->resolveMiddleware($middlewareClass, $urlGenerator);
						return $middleware->handle($request, $next);
					};
				}
				// Run the full middleware + controller chain
				$response = $middlewareChain($request);
			} else  {
				// NO_MIDDLEWARE is only permitted for explicitly public routes.
				// Anything else is a routing misconfiguration, not an auth problem:
				// Fail with a server error rather than pretending the user must log in.
				if (!in_array($request_route, AppConfig::PUBLIC_ROUTES, true)) {
					$fileLogger->critical(
						"Route '{$request_route}' declares NO_MIDDLEWARE but is not in "
						. "AppConfig::PUBLIC_ROUTES; refusing to dispatch"
					);
					$response = new Response('Internal Server Error', 500);
				} else {
					// NO_MIDDLEWARE: response without Middleware, and invoke controller
					$response = $controllerHandler($request);
				}
			}

		} catch (MethodNotAllowedException $e) {
			$response = new Response('Route Not Allowed', 405);
		} catch (BadRequestException | SuspiciousOperationException $e) {
			// the client's fault, so a 400, not a 500: malformed input (?page=abc,
			// ?page[]=1) makes InputBag::getInt() and the other typed getters throw
			// BadRequestException; an invalid Host header makes getHost() (OIDC
			// login) throw SuspiciousOperationException
			$fileLogger->warning("Bad request for '" . $request->getPathInfo() . "' from "
				. ($request->getClientIp() ?? 'UNKNOWN') . ": " . $e->getMessage());
			$response = new Response('Bad Request', Response::HTTP_BAD_REQUEST);
		} catch (ResourceNotFoundException $e) {
			// invalid route
			// Session initialization
			$session = SessionManager::getSession();
			$request->setSession($session);
			if ($request->hasSession() && $session->has('username')) {
				// user is already authenticated
				// redirect to homepage
				$session->getFlashBag()->add('error', "Unknown URL");
				if (SessionManager::getBool($session, 'is_admin') === true) {
					return new RedirectResponse($urlGenerator->generate(RouteName::ADMIN_HOMEPAGE->value));
				} else {
					return new RedirectResponse($urlGenerator->generate(RouteName::HOMEPAGE->value));
				}
			} else {
				// user is NOT authenticated
				// redirect to login page
				return new RedirectResponse($loginUrl);
				//$response = new Response('Route Not Found', 404);
			}
		}

		return $response;
	}

	/**
	 * A route's declared _middleware as a list of class names (or
	 * ['NO_MIDDLEWARE']); null when it is anything else.
	 * @return list<string>|null
	 */
	private static function classList(mixed $declared): ?array {
		if (!is_array($declared) || !array_is_list($declared)) {
			return null;
		}
		$list = [];
		/** @var mixed $class */
		foreach ($declared as $class) {
			if (!is_string($class)) {
				return null;
			}
			$list[] = $class;
		}
		return $list;
	}

	// defensive fallback if a controller did not return a Response
	private static function controllerResponse(mixed $result): Response {
		return $result instanceof Response
			? $result
			: new Response('Internal Server Error: Controller did not return a Response object', 500);
	}

	// Routes::load()'s middleware lists hold only these two classes
	private function resolveMiddleware(string $middlewareClass, UrlGenerator $urlGenerator): AuthMiddleware|Authorization {
		return match ($middlewareClass) {
			AuthMiddleware::class,
			Authorization::class =>
				new $middlewareClass($urlGenerator, App::fileLogger()),
			default =>
				throw new RuntimeException('Unknown middleware class in route'),
		};
	}

	/*
	 The Content-Security-Policy. script-src 'self': no inline script or
	 handler runs (web/js/rqwatch.js does that work). img-src also covers the
	 srcdoc mail previews, which inherit this policy (the iframe's csp
	 attribute is Chromium-only). $inlineStyles adds 'unsafe-inline' to
	 style-src, for the pages that preview a quarantined mail's HTML, which is
	 styled inline: inline CSS runs no code, and with every remote load
	 blocked it can't send data out.
	*/
	public static function contentSecurityPolicy(bool $inlineStyles = false): string {
		return "default-src 'self'; script-src 'self'; style-src 'self'"
			. ($inlineStyles ? " 'unsafe-inline'" : '')
			. "; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'";
	}

	private static function applySecurityHeaders(Response $response): void {
		$response->headers->set('X-Content-Type-Options', 'nosniff');
		$response->headers->set('X-Frame-Options', 'DENY');
		// default only: a controller may set a stricter policy
		if (!$response->headers->has('Referrer-Policy')) {
			$response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
		}

		// default only: the mail views set the same policy with inline styles
		if (!$response->headers->has('Content-Security-Policy')) {
			$response->headers->set('Content-Security-Policy', self::contentSecurityPolicy());
		}
		// every page holds mail data or leads to it: kept by no browser or proxy. Symfony's own
		// default, "no-cache, private", lets the browser store a page (its disk cache, and the
		// Back button showing it again after a logout)
		$response->headers->set('Cache-Control', 'no-store');
		$response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
		$response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
		$response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');

		if (Helper::env_required('WEB_SCHEME') === 'https') {
			$response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
		}
	}

	public static function run(): void {

		$fileLogger = App::fileLogger();

		// we do not need Router in our API or CLI
		if (!defined('WEB_MODE') || defined('API_MODE') || defined('CLI_MODE')) {
			$fileLogger->error("Router requested with wrong mode");
			Helper::failRequest("Router requested with wrong mode");
		}

		if (!Helper::env_bool('WEB_ENABLE')) {
			$ip = Helper::remote_addr();
			$fileLogger->warning("Client '{$ip}' requested '" . (Helper::server_string('REQUEST_URI') ?? 'UNKNOWN') . "' but Web is disabled.");
			Helper::failRequest("Web is disabled", Response::HTTP_SERVICE_UNAVAILABLE);
		}

		// Load routes and default middleware classes
		try {
			$routeConfig = Routes::load();
			$routes = $routeConfig['routes'];
			$defaultMiddlewareClasses = $routeConfig['defaultMiddlewareClasses'];
		} catch (Throwable $e) {
			$fileLogger->error("Routes loading failed: " . $e->getMessage());
			Helper::failRequest("Routes misconfigured.");
		}

		// Instantiate Router and handle the request
		$router = new self();
		$response = $router->dispatch($routes, $defaultMiddlewareClasses);
		self::applySecurityHeaders($response);
		// before send(): under PHP-FPM the client has the response before the request ends
		SessionManager::save();
		$response->send();
		exit();
	}
}
