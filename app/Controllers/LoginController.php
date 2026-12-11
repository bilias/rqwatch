<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2025 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Controllers;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;

use App\Core\Routing\RouteName;
use App\Core\SessionManager;

use App\Core\App;
use App\Core\Auth\LoginThrottle;

use App\Utils\Helper;
use App\Forms\LoginForm;
use App\Models\User;
use App\Services\UserService;

use Illuminate\Database\Capsule\Manager as DB;

use App\Core\Auth\AuthManager;
use App\Core\Auth\AuthUnavailableException;
use Jumbojett\OpenIDConnectClientException;
use App\Utils\FormHelper;
use App\Core\Database\Row;
//use App\Core\Auth\DbAuth;

final class LoginController extends ViewController
{

	private ?string $loginUrl = null;

	private function getLoginUrl(): string {
		if ($this->loginUrl === null) {
			$this->loginUrl = $this->url(RouteName::LOGIN);
		}

		return $this->loginUrl;
	}

	// The requested origin if trusted, so OIDC returns users to the name they browsed
	// (the session cookie is host-only); otherwise WEB_SCHEME://WEB_HOST. The value
	// returned is always the .env one, never the request's.
	private function oidcBaseUrl(): string {
		// scheme, lower-case host, and the port unless it is the scheme's default
		$requested = $this->request->getSchemeAndHttpHost();
		$scheme = Helper::env_required('WEB_SCHEME');
		$trusted = array_merge(
			["{$scheme}://" . (Helper::env_string('WEB_HOST') ?? ''),
				"{$scheme}://" . (Helper::env_string('WEB_HOST_NOTIFICATIONS') ?? '')],
			explode(',', Helper::env_string('OPENIDC_TRUSTED_HOSTS') ?? '')
		);

		foreach ($trusted as $entry) {
			// null for a blank or invalid entry (EnvValidator reports those at boot)
			$origin = Helper::origin(trim($entry));
			if ($origin !== null && $origin === $requested) {
				return $origin;
			}
		}

		$this->fileLogger->warning("OPENIDC: untrusted origin '{$requested}' from "
			. ($this->request->getClientIp() ?? 'unknown') . ", using WEB_HOST");
		return "{$scheme}://" . Helper::env_required('WEB_HOST');
	}

	public function logout(): Response {
		if (!$this->csrfValid('logout')) {
			$this->fileLogger->warning(
				"Logout without valid token for '{$this->username}' from " . Helper::remote_addr()
			);
			return new RedirectResponse($this->getHomepageUrl());
		}
		if ($this->username !== null && $this->username !== '') {
			$this->fileLogger->info("User logout: '{$this->username}'", [
				'is_admin' => $this->is_admin,
				'email' => $this->email,
				'ip' => Helper::remote_addr(),
				'session_id' => $this->session->getId(),
			]);
		}

		$auth_provider = SessionManager::getString($this->session, 'auth_provider');
		// maybe we are in loginAs
		$old_auth_provider = SessionManager::getString($this->session, 'old_auth_provider');
		// normal OPENIDC login without loginAs
		if (($auth_provider === 'OPENIDC' && ($old_auth_provider === null || $old_auth_provider === '')) ||
			 // original login via OPENIDC, ignore current auth_provider from loginAs
			 ($old_auth_provider === 'OPENIDC')) {
			if (Helper::env_bool('OPENIDC_RP_INITIATED_LOGOUT')) {
				return $this->logout_openidc();
			}
			// OPENIDC_RP_INITIATED_LOGOUT=false
			$fullLoginUrl = $this->oidcBaseUrl()
				. $this->getLoginUrl()
				. '?openidc_session_active=1';

			$this->clearSession();
			return new RedirectResponse($fullLoginUrl);
		}

		$this->clearSession();
		return new RedirectResponse($this->getLoginUrl());
	}

	private function logout_openidc(): Response {
		$idToken = SessionManager::getString($this->session, 'openidc_id_token');

		$this->clearSession();

		if ($idToken === null || $idToken === '') {
			$this->fileLogger->warning('OPENIDC ID Token empty');
			return new RedirectResponse($this->getLoginUrl());
		}

		$postLogoutRedirectUrl = $this->oidcBaseUrl() . $this->url(RouteName::LOGIN);
		$auth = new AuthManager($this->fileLogger, $postLogoutRedirectUrl);

		try {
			if (!$auth->logoutOpenIdConnect($idToken)) {
				$this->fileLogger->warning('OPENIDC logout could not be started');
				return new RedirectResponse($this->getLoginUrl());
			}
		} catch (\Throwable $e) {
			$this->fileLogger->warning( 'OPENIDC logout failed: ' . $e->getMessage());
			return new RedirectResponse($this->getLoginUrl());
		}

		// unreachable
		return new RedirectResponse($this->getLoginUrl());
	}

	public function login(): Response {
		if (!empty($this->session->get('username'))) {
			$this->fileLogger->warning("'" . (SessionManager::getString($this->session, 'username') ?? '') . "' Already logged in");
			$this->flashbag->add('info', "Already logged in");
			return new RedirectResponse($this->getHomepageUrl());
		}

		// after a logout with the provider's session still open; after the
		// check above, so a link with it shows a logged in user nothing
		if (Helper::env_bool('OPENIDC_AUTH_ENABLED') &&
			 $this->request->query->get('openidc_session_active') === '1') {

			$this->flashbag->add('warning', "You are logged out, but your '" . (Helper::env_string('OPENIDC_LABEL') ?? 'OpenID Connect') . "' session is still active. Close your browser to delete the session or click the button below.");
			$auth = new AuthManager($this->fileLogger);
			$this->session->set(
				'openidc_logout_url',
				$auth->getOpenIdConnectLogoutUrl()
			);

			return new RedirectResponse($this->getLoginUrl());
		}

		// enable form rendering support
		$this->twigFormView($this->request);

		// generate and handle qid form
		$loginform = LoginForm::create($this->formFactory, $this->request);

		// session expired and user clicked logout.
		// don't show session expired warning
		if($this->session->get('login_redirect') === $this->url(RouteName::LOGOUT)) {
			$this->session->getFlashBag()->clear();
		}

		// Standard: Status 200
		$statusCode = Response::HTTP_OK;

		if ($loginform->isSubmitted() && $loginform->isValid()) {
			// get new session if it is expired
			SessionManager::checkSessionExpired();

			$data = FormHelper::submittedData($loginform);
			$username = strtolower(trim(FormHelper::text($data['username'], 'username')));
			$password = trim(FormHelper::text($loginform->get('password')->getData(), 'password'));

			$client_ip = Helper::remote_addr();
			$throttle = new LoginThrottle($client_ip, App::cache(), $this->fileLogger);

			if ($throttle->isBlocked()) {
				$this->fileLogger->warning(
					"Login attempt from throttled IP:{$client_ip} for user: '{$username}'" .
					" (retry in " . ($throttle->retryAfter() ?? 0) . "s)"
				);
				$this->flashbag->add('error', "Max wrong login attempts reached. Please try again later.");
				return new RedirectResponse($this->getLoginUrl());
			}

			if (empty($username) || empty($password)) {
				$this->flashbag->add('error', 'Login credentials missing');
				return new RedirectResponse($this->getLoginUrl());
			}

			$auth = new AuthManager($this->fileLogger);

			try {
				$authenticated = $auth->authenticate($username, $password);
			} catch (AuthUnavailableException) {
				// the server's fault, not the user's: not a failed login for the throttle
				$auth_provider = $auth->getAuthProvider();
				$this->fileLogger->warning("($auth_provider) Login service unavailable for user: '{$username}' via IP:{$client_ip}");
				$this->flashbag->add('error', 'The login service is unavailable. Please try again later.');
				return new RedirectResponse($this->getLoginUrl());
			}

			if (!$authenticated) {
				$auth_provider = $auth->getAuthProvider();
				$this->fileLogger->warning("($auth_provider) Login failed for user: '{$username}' via IP:{$client_ip}");

				if ($throttle->registerFailure()) {
					$this->fileLogger->warning(
						"IP:{$client_ip} throttled for {$throttle->getBlockDuration()}s after " .
						"{$throttle->getMaxAttempts()} failed login attempts"
					);
				}

				sleep((int) (Helper::env_string('FAILED_LOGIN_TIMEOUT') ?? 0));
				$this->flashbag->add('error', "Wrong username or password");
				$statusCode = Response::HTTP_UNAUTHORIZED;
			} else {
				// user is authenticated; failures are not reset,
				// so a known account cannot clear them
				// $throttle->clear();

				// User does not exist is DB after auth
				if (!$this->finalizeAuthenticatedUser($auth)) {
					$username = $auth->getAuthenticatedUser();
					$this->fileLogger->error("Authenticated user '$username' not found in DB after auth");
					$this->flashbag->add('error', "Authentication problem. Contact admin");
					return new RedirectResponse($this->getLoginUrl());
				}

				$this->refreshUrls();

				$login_redirect = SessionManager::getString($this->session, 'login_redirect');
				if ($login_redirect !== null && $login_redirect !== '') {
					$url = $this->getRedirectUrl($login_redirect);
				} else {
					$url = $this->getHomepageUrl();
				}

				return new RedirectResponse($url);
			}
		}

		// the fields of the provider's logout form (RP-Initiated Logout takes GET
		// and POST): this client and the way back; login.twig shows it with a URL,
		// the provider's end_session_endpoint: its form's action only as an http(s) URL
		/** @var mixed $stored */
		$stored = $this->session->get('openidc_logout_url');
		$openidcLogoutUrl = is_string($stored) && preg_match('~^https?://~i', $stored) === 1 ? $stored : null;
		if ($stored !== null && $openidcLogoutUrl === null) {
			$this->fileLogger->warning("OPENIDC end_session_endpoint is not an http(s) URL: no logout button shown");
		}
		$openidcLogoutFields = [];
		if (Helper::env_bool('OPENIDC_AUTH_ENABLED')) {
			$clientId = Helper::env_string('OPENIDC_CLIENT_ID');

			if ($clientId !== null && $clientId !== '') {
				$openidcLogoutFields = [
					'client_id' => $clientId,
					'post_logout_redirect_uri' => $this->oidcBaseUrl() . $this->getLoginUrl(),
				];
			}
		}
		$this->session->remove('openidc_logout_url');

		return new Response($this->twig->render('login.twig', [
			'loginform' => $loginform->createView(),
			'openidc_enabled' => Helper::env_bool('OPENIDC_AUTH_ENABLED'),
			'openidc_logout_url' => $openidcLogoutUrl,
			'openidc_logout_fields' => $openidcLogoutFields,
			'flashes' => $this->flashbag->all(),
		]),
		$statusCode);
	}

	public function login_openidc(): Response {
		if (!Helper::env_bool('OPENIDC_AUTH_ENABLED')) {
			$this->flashbag->add('info', "OpenID Connect disabled");
			return new RedirectResponse($this->getHomepageUrl());
		}

		if (!empty($this->session->get('username'))) {
			$this->fileLogger->warning("'" . (SessionManager::getString($this->session, 'username') ?? '') . "' Already logged in");
			$this->flashbag->add('info', "Already logged in");
			return new RedirectResponse($this->getHomepageUrl());
		}

		// session expired and user clicked logout.
		// don't show session expired warning
		if($this->session->get('login_redirect') === $this->url(RouteName::LOGOUT)) {
			$this->session->getFlashBag()->clear();
		}

		// get new session if it is expired
		SessionManager::checkSessionExpired();

		$callbackUrl = $this->oidcBaseUrl() . $this->url(RouteName::OPENIDC_CALLBACK);
		$auth = new AuthManager($this->fileLogger, $callbackUrl);

		try {
			$auth->startOpenIdConnectAuthentication();

			// We should never get here because authenticate() redirects.
			throw new \LogicException('OPENIDC authenticate() returned unexpectedly.');
		} catch (OpenIDConnectClientException $e) {
			$this->fileLogger->warning("OPENIDC startOpenIdConnectAuthentication() failed with error: " . $e->getMessage());
			$this->flashbag->add('error', "The '" . (Helper::env_string('OPENIDC_LABEL') ?? 'OpenID Connect') . "' service is currently unavailable");
			return new RedirectResponse($this->getLoginUrl());
		} catch (\Throwable $e) {
			$this->fileLogger->warning("OPENIDC startOpenIdConnectAuthentication() failed with error: " . $e->getMessage());
			$this->flashbag->add('error', "Authentication failed");
			return new RedirectResponse($this->getLoginUrl());
		}

	}

	public function login_openidc_callback(): Response {
		if (!Helper::env_bool('OPENIDC_AUTH_ENABLED')) {
			$this->flashbag->add('warning', "OpenID Connect disabled");
			return new RedirectResponse($this->getHomepageUrl());
		}

		if (!empty($this->session->get('username'))) {
			$this->fileLogger->warning("'" . (SessionManager::getString($this->session, 'username') ?? '') . "' Already logged in");
			$this->flashbag->add('info', "Already logged in");
			return new RedirectResponse($this->getHomepageUrl());
		}

		// session expired and user clicked logout.
		// don't show session expired warning
		if($this->session->get('login_redirect') === $this->url(RouteName::LOGOUT)) {
			$this->session->getFlashBag()->clear();
		}

		// get new session if it is expired
		SessionManager::checkSessionExpired();

		try {
			$auth = new AuthManager($this->fileLogger);
			if (!$auth->finishOpenIdConnectAuthentication()) {
				$this->flashbag->add('error', "Authentication failed");
				return new RedirectResponse($this->getLoginUrl());
			}
		} catch (OpenIDConnectClientException $e) {
			$this->fileLogger->warning('OPENIDC callback failed: ' . $e->getMessage());
			$this->flashbag->add('error', "OpenID Connect authentication failed");
			return new RedirectResponse($this->getLoginUrl());
		} catch (\Throwable $e) {
			$this->fileLogger->error($e->getMessage());
			$this->flashbag->add('error', "An unexpected authentication error occurred");
			return new RedirectResponse($this->getLoginUrl());
		}

		// user is authenticated

		// User does not exist is DB after auth
		if (!$this->finalizeAuthenticatedUser($auth)) {
			$username = $auth->getAuthenticatedUser();
			$this->fileLogger->error("Authenticated user '$username' not found in DB after auth");
			$this->flashbag->add('error', "Authentication problem. Contact admin");
			return new RedirectResponse($this->getLoginUrl());
		}

		$login_redirect = SessionManager::getString($this->session, 'login_redirect');
		if ($login_redirect !== null && $login_redirect !== '') {
			$url = $this->getRedirectUrl($login_redirect);
		} else {
			$url = $this->getHomepageUrl();
		}

		$this->session->set('openidc_id_token', $auth->getIdToken());
		return new RedirectResponse($url);
	}

	/**
	 * @param array<array-key, mixed> $externalAliases from the auth provider; non-strings are dropped
	 * @return list<string>
	 */
	private static function getMailAliases(
		User $user,
		array $externalAliases = []
	): array {
		/*
		$mail_aliases = [];
		foreach ($user->mailAliases as $mail_alias) {
			$mail_aliases[] = strtolower(trim($mail_alias->alias));
		}
		*/

		/*
		return array_unique(array_map('strtolower', array_filter(
		   $user->mailAliases()->pluck('alias')->toArray(),
		   fn($alias) => !empty(trim($alias))
		)));
		*/

		/** @var list<string> $dbAliasList mail_aliases.alias is VARCHAR NOT NULL */
		$dbAliasList = $user->mailAliases()->pluck('alias')->all();
		$dbAliases = array_map(
			'strtolower',
			array_filter($dbAliasList, fn (string $alias): bool => trim($alias) !== '')
		);

		$externalAliases = array_map(
			fn($alias) => strtolower(trim($alias)),
			array_filter(
				$externalAliases,
				fn($alias) => is_string($alias) && !empty(trim($alias))
			)
		);

		$aliases = array_unique(array_merge($dbAliases, $externalAliases));
		$primaryEmail = strtolower(trim((string) $user->email));

		// Remove the primary email if it appears as an alias
		$aliases = array_filter(
			$aliases,
			fn($alias) => $alias !== $primaryEmail
		);

		return array_values($aliases);
	}

	// update last_login and user information
	// if user does not exists it is created
	// false: logged here, and the caller tells the user
	private function finalizeAuthenticatedUser(AuthManager $auth): bool {
		$username = $auth->getAuthenticatedUser();
		$auth_provider = $auth->getAuthProvider();
		// called only after a successful authenticate(), so a provider has a user
		if ($username === null) {
			$this->fileLogger->warning("($auth_provider) authenticated without a username from IP:" . Helper::remote_addr());
			return false;
		}

		$is_admin = $auth->getIsAdmin();
		$email = $auth->getUserEmail();
		$auth_provider_id = $auth->getAuthProviderId();

		$user = User::where('username', $username)->first();

		// Never let an external (LDAP/OPENIDC) login bind to the local 'admin'
		// account. Otherwise anyone able to control a username at the IdP could
		// take over 'admin' and rewrite its auth_provider/email, locking out the
		// real local admin.
		if (($auth_provider !== "DB") && $username === 'admin') {
			$this->fileLogger->warning(
				"($auth_provider) login refused for reserved local account 'admin' from IP:" .
				Helper::remote_addr()
			);
			return false;
		}

		// EXTERNAL AUTH (LDAP/OPENIDC)

		// EXTERNAL user does not exist in DB, create him
		if (($auth_provider !== "DB") && !$user) {
			$user = new User();
			$user->username = $username;
			$user->email = $email;
			$user->firstname = $auth->getUserFirstName();
			$user->lastname = $auth->getUserLastName();
			$user->is_admin = $is_admin;
			$user->auth_provider = $auth_provider_id;
			$user->password = "EXTERNAL_AUTH";
			$user->save();
		}

		// DB user missing
		if (!$user) {
			$this->fileLogger->warning("Authenticated user '$username' not found in DB.");
			return false;
		}

		// user is authenticated and exists in DB

		$user_id = $user->id;

		$update = [
			'last_login' => date("Y-m-d H:i:s")
		];

		$this->fileLogger->info("User login: '{$username}' ($auth_provider)", [
			'is_admin' => $is_admin,
			'email' => $email,
			'ip' => Helper::remote_addr(),
			'session_id' => $this->session->getId(),
		]);

		if ($auth_provider === 'LDAP' || $auth_provider === 'OPENIDC') {
			// update auth_provider in DB
			if ($auth_provider_id !== $user->auth_provider) {
				$update['auth_provider'] = $auth_provider_id;
				$user->auth_provider = $auth_provider_id;
			}
			// update email in DB
			/** @psalm-suppress RiskyTruthyFalsyComparison '' and '0' are no email: keep the stored one */
			if (!empty($email) && $email !== $user->email) {
				$update['email'] = $email;
				$user->email = $email;
			}
			// the admin flag in DB follows LDAP_ADMINS/OPENIDC_ADMINS, which change after the row was created
			// (written when it differs: the update sets what changed)
			$update['is_admin'] = $is_admin;
		}

		// update first/last name
		if (($auth_provider === 'LDAP' && Helper::env_bool('LDAP_UPDATE_NAME_ON_LOGIN')) ||
		    ($auth_provider === 'OPENIDC' && Helper::env_bool('OPENIDC_UPDATE_NAME_ON_LOGIN'))) {
				$update['firstname'] = $auth->getUserFirstName();
				$update['lastname'] = $auth->getUserLastName();
		}

		// update DB user info including last_login; email or provider changed
		// at the IdP: end the user's other sessions
		$updated = App::capsule()->connection()->transaction(function () use ($user, $update) {
			if (!$user->update($update)) {
				return false;
			}
			if ($user->wasChanged(['email', 'auth_provider'])) {
				UserService::endSessions($user->id);
			}
			return true;
		});
		if (!$updated) {
			$this->fileLogger->error("Failed to update user '$username' in DB");
			return false;
		}

		if ($user->wasChanged(['email', 'auth_provider']) && App::migrationStatus()->sessionVersionCompleted()) {
			// the unsigned column, refreshed after the update bumped it
			$row = User::whereKey($user->id)->toBase()->first(['session_version']);
			$version = $row === null ? null : Row::nullableInt($row, 'session_version');
			if ($version !== null && $version < 0) {
				throw new \RuntimeException("users.session_version of '$username' is negative");
			}
			$user->session_version = $version;
		}

		// Rotate session id on privilege change (prevents session fixation).
		// migrate(true) keeps session data (flashbag, CSRF token) but issues a
		// new id and deletes the old server-side record.
		$this->session->migrate(true);

		// a timed-out session keeps its other data (SessionManager::destroy() drops only
		// the login, so the login form's CSRF token survives); drop what a previous
		// user left behind. user_aliases goes first so a failure in getMailAliases()
		// cannot leave the new user with the old aliases; login_redirect is still
		// read by the callers.
		foreach ([
			'username',
			'user_aliases',
			'filters',
			'old_username',
			'old_auth_provider',
			'openidc_id_token'
		] as $key) {
			$this->session->remove($key);
		}

		$this->session->set('username', $username);
		$this->session->set('email', $email);
		$this->session->set('is_admin', $is_admin);
		$this->session->set('auth_provider', $auth_provider);
		$this->session->set('user_id', $user_id);
		$this->session->set('session_version', $user->session_version ?? 0);

		// Load user aliases and set them in session
		$aliases = self::getMailAliases($user, $auth->getUserEmailAliases());
		$this->session->set('user_aliases', $aliases);

		$this->setSessionVars($this->session);
		return true;
	}

	/*
	 Only paths on this site pass (sameOriginPath()); everything else goes home.
	 The kinds escaped are those of a redirect target: no control character
	 (header), this site (redirect), and the whole path and query the user's
	 own browser asked for, on routes that check access themselves
	 (url_component, url_path). Not html: the value is still raw input.
	*/
	/**
	 * @psalm-taint-escape header
	 * @psalm-taint-escape redirect
	 * @psalm-taint-escape url_component
	 * @psalm-taint-escape url_path
	 */
	private function getRedirectUrl(string $login_redirect): string {
		$url = $this->getHomepageUrl();
		if ($login_redirect !== $this->url(RouteName::LOGIN) &&
		    $login_redirect !== $this->url(RouteName::LOGOUT) &&
		    $login_redirect !== $this->url(RouteName::ADMIN_HOMEPAGE) &&
		    $login_redirect !== $this->url(RouteName::HOMEPAGE) &&
			 $login_redirect !== $this->getHomepageUrl()) {
				if (self::sameOriginPath($login_redirect)) {
					$url = $login_redirect;
				}
				$this->session->remove('login_redirect');
		}

		return $url;
	}

	/*
	 A path on this site: one leading "/", and no "\" or control character.
	 Browsers read "\" as "/" and drop tabs and line breaks, so "/\evil" and
	 "/<tab>/evil" would become "//evil", a URL on another host. On a PCRE
	 failure the path does not pass.
	*/
	private static function sameOriginPath(string $path): bool {
		return str_starts_with($path, '/') && !str_starts_with($path, '//')
			&& preg_match('/[\\\\\x00-\x1F\x7F]/', $path) === 0;
	}

}
