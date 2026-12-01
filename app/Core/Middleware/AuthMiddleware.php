<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2025 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Core\Middleware;

use App\Core\App;
use App\Core\SessionManager;
use App\Core\Auth\AuthManager;
use App\Core\Routing\RouteName;
use App\Models\User;

use App\Utils\Helper;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

use Psr\Log\LoggerInterface;

use Throwable;

final class AuthMiddleware
{
	private UrlGeneratorInterface $urlGenerator;
	private LoggerInterface $logger;

	public function __construct(UrlGeneratorInterface $urlGenerator, LoggerInterface $logger) {
		$this->urlGenerator = $urlGenerator;
		$this->logger = $logger;
	}

	/** @param callable(Request): Response $next */
	public function handle(Request $request, callable $next): Response {

		// already authed
		if ($request->hasSession() && $request->getSession()->has('username') && !empty($request->getSession()->get('username'))) {
			$session = $request->getSession();
			if (!$this->sessionStillValid($session)) {
				$this->logger->info("Session of '" . (SessionManager::getString($session, 'username') ?? '') . "' ended: account changed");
				$session->invalidate();
				if ($session instanceof FlashBagAwareSessionInterface) {
					$session->getFlashBag()->add('error', 'Your account was changed, please log in again');
				}
				return new RedirectResponse($this->urlGenerator->generate(RouteName::LOGIN->value));
			}

			// user is already authenticated
			return $next($request);
		}

		$requestPath = $request->getPathInfo();
		$loginUrl = $this->urlGenerator->generate(RouteName::LOGIN->value);
		$homeUrl = $this->urlGenerator->generate(RouteName::HOMEPAGE->value);

		// never return to logout after login, nor to a POST: the redirect
		// after login is a GET, which a POST-only route refuses (405)
		if ($request->isMethod('GET') &&
			$requestPath !== $loginUrl && $requestPath !== $homeUrl &&
			$request->attributes->get('_route') !== RouteName::LOGOUT->value) {
			$request->getSession()->set('login_redirect', $request->getRequestUri());
		}

		// redirect to login page
		return new RedirectResponse($loginUrl);
	}

	// false once an LDAP/OIDC user's admin status no longer matches *_ADMINS,
	// users.session_version was bumped by an account change, or the user is gone
	private function sessionStillValid(SessionInterface $session): bool {
		$external_admin = AuthManager::isExternalAdmin(
			SessionManager::getString($session, 'auth_provider') ?? '',
			SessionManager::getString($session, 'username') ?? ''
		);
		if ($external_admin !== null && $external_admin !== (SessionManager::getBool($session, 'is_admin') ?? false)) {
			return false;
		}

		if (!App::migrationStatus()->sessionVersionCompleted()) {
			return true;
		}

		try {
			/** @var int|null $current the user's session_version, null if the user is gone */
			$current = User::whereKey(SessionManager::getInt($session, 'user_id') ?? 0)->value('session_version');
		} catch (Throwable $e) {
			$this->logger->error("[AuthMiddleware] session check failed: " . $e->getMessage());
			Helper::failRequest('Service temporarily unavailable', Response::HTTP_SERVICE_UNAVAILABLE);
		}

		if ($current === null) {
			return false;
		}

		// sessions from before 2.1.2 carry no version: log in again
		if (!$session->has('session_version')) {
			return false;
		}

		return SessionManager::getInt($session, 'session_version') === $current;
	}

}
