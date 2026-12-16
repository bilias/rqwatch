<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2025 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Core\Auth;

use Psr\Log\LoggerInterface;

//use Jumbojett\OpenIDConnectClient;

use App\Core\Auth\OIDC\OidcClient;
use App\Core\Auth\OIDC\RqwatchOpenIDConnectClient;

use App\Utils\Helper;

use RuntimeException;
use Throwable;

final class OpenIDConnectAuth implements AuthInterface {
	private LoggerInterface $logger;

	private bool $is_admin = false;
	private ?string $email = null;
	/** @var list<string> */
	private array $mail_aliases = [];
	private ?string $authenticatedUser = null;
	private ?string $firstname = null;
	private ?string $lastname = null;
	private ?string $callbackUrl = null;
	private ?string $postLogoutRedirectUrl = null;
	private ?string $idToken = null;

	/*
	 The client: the jumbojett one, for the provider at OPENIDC_URL; through
	 $client instead when a unit test has set one, so a login runs without
	 an identity provider.
	*/
	/** @var (\Closure(string, string, string): OidcClient)|null OPENIDC_URL, client id and secret => the client */
	private static ?\Closure $client = null; // @phpstan-ignore property.unusedType (the unit tests set it, through reflection)

	public function __construct(LoggerInterface $logger) {
		$this->logger = $logger;
	}

	public function __debugInfo(): array {
		return [
			'is_admin' => $this->is_admin,
			'email' => $this->email,
			'mail_aliases' => $this->mail_aliases,
			'firstname' => $this->firstname,
			'lastname' => $this->lastname,
			'authenticatedUser' => $this->authenticatedUser,
			'callbackUrl' => $this->callbackUrl,
			'postLogoutRedirectUrl' => $this->postLogoutRedirectUrl,
		];
	}

	#[\Override]
	public function authenticate(): bool {
		if (!Helper::env_bool('OPENIDC_AUTH_ENABLED')) {
			$this->logger->error("OpenID Connect disabled");
			return false;
		}

		$oidc = $this->createClient();
		$oidc->setRedirectURL($this->getCallbackUrl());

		$oidc->authenticate();

		// We should never reach here
		throw new \LogicException('Unexpected return from authenticate().');
	}

	public function finishAuthentication(): bool {
		if (!Helper::env_bool('OPENIDC_AUTH_ENABLED')) {
			$this->logger->error("OpenID Connect disabled");
			return false;
		}

		$oidc = $this->createClient();

		$oidc->authenticate();

		$this->idToken = $oidc->getIdToken();

		$usernameAttr = trim(Helper::env_string('OPENIDC_PREFERRED_USERNAME_ATTR') ?? '') ?: 'preferred_username';

		return $this->applyUserInfo($oidc->requestUserInfo(), $usernameAttr);
	}

	/**
	 * The identity provider's userinfo: the login it allows, with this
	 * user's name and e-mail. It comes from outside: a claim of the wrong
	 * type denies the login when it is the username or e-mail, and is left
	 * out (logged by name, not value) when it is a display name.
	 */
	private function applyUserInfo(mixed $userInfo, string $usernameAttr): bool {
		if (!is_object($userInfo)) {
			$this->logger->error('OIDC userinfo is ' . get_debug_type($userInfo) . ', not an object');
			return false;
		}

		if (Helper::env_bool('OPENIDC_DEBUG_CLAIMS', false)) {
			$this->logger->info('OIDC claims', [
				'all_claims'         => array_keys((array) $userInfo),
				'sub'                => $userInfo->sub ?? null,
				'username_attr'      => $usernameAttr,
				'username_value'     => $userInfo->{$usernameAttr} ?? null,
				'email'              => $userInfo->email ?? null,
				'email_verified'     => $userInfo->email_verified ?? null,
			]);
		}

		/** @var mixed $username */
		$username = $userInfo->{$usernameAttr} ?? null;
		// trimmed before the check: a claim of blanks is no username
		if (is_string($username)) {
			$username = trim($username);
		}
		if (empty($username)) {
			$this->logger->error("Empty userinfo or {$usernameAttr} from OIDC. Check OPENIDC_PREFERRED_USERNAME_ATTR in .env");
			return false;
		}

		// a number is a username some providers use; true would read as "1"
		if (!is_string($username) && !is_int($username)) {
			$this->logger->error("OIDC claim '{$usernameAttr}' is " . get_debug_type($username) . ", not text. Check OPENIDC_PREFERRED_USERNAME_ATTR in .env");
			return false;
		}

		$this->authenticatedUser = strtolower((string) $username);

		$emailVerified = filter_var(
			$userInfo->email_verified ?? null,
			FILTER_VALIDATE_BOOLEAN,
			FILTER_NULL_ON_FAILURE
		);

		/** @var mixed $email */
		$email = $userInfo->email ?? null;
		// trimmed before the check: a claim of blanks is no address
		if (is_string($email)) {
			$email = trim($email);
		}
		if (empty($email)) {
			$this->logger->error("OIDC user '{$this->authenticatedUser}' has no email claim; login denied");
			return false;
		}

		if (!is_string($email)) {
			$this->logger->error("OIDC claim 'email' for user '{$this->authenticatedUser}' is " . get_debug_type($email) . ", not text; login denied");
			return false;
		}

		if ($emailVerified !== true) {
			if (Helper::env_bool('OPENIDC_REQUIRE_VERIFIED_EMAIL', true)) {
				$this->logger->warning(
					"OIDC user '{$this->authenticatedUser}' email not verified (claim: " .
					var_export($userInfo->email_verified ?? null, true) .
					"); login denied. Set OPENIDC_REQUIRE_VERIFIED_EMAIL=false to allow."
				);
				return false;
			}
			$this->logger->warning(
				"OIDC user '{$this->authenticatedUser}' email not verified; allowed by OPENIDC_REQUIRE_VERIFIED_EMAIL=false"
			);
		}

		$this->email = strtolower($email);

		$this->lastname = $this->nameClaim($userInfo, 'family_name');
		$this->firstname = $this->nameClaim($userInfo, 'given_name');

		$this->is_admin = AuthManager::isExternalAdmin('OPENIDC', $this->authenticatedUser) === true;

		return true;
	}

	// a display-name claim: text, else left out and logged (the claim, not its value)
	private function nameClaim(object $userInfo, string $claim): ?string {
		/** @var mixed $value */
		$value = $userInfo->{$claim} ?? null;
		if ($value === null || is_string($value)) {
			return $value;
		}
		$this->logger->warning("OIDC claim '{$claim}' for user '{$this->authenticatedUser}' is " . get_debug_type($value) . ", not text; ignored");
		return null;
	}

	public function logout(#[\SensitiveParameter] ?string $idToken): bool {
		if (!Helper::env_bool('OPENIDC_AUTH_ENABLED')) {
			$this->logger->error("OpenID Connect disabled");
			return false;
		}

		/** @psalm-suppress RiskyTruthyFalsyComparison '' and '0' are no token too: fail closed */
		if (empty($idToken)) {
			$this->logger->error("Empty OpenID ID Token");
			return false;
		}

		$oidc = $this->createClient();

		$oidc->signOut($idToken, $this->postLogoutRedirectUrl);

		// unreachable
		return true;
	}

	#[\Override]
	public function getAuthenticatedUser(): string {
		/** @psalm-suppress RiskyTruthyFalsyComparison '' and '0' are no user too: fail closed */
		if (!$this->authenticatedUser) {
			throw new RuntimeException("No user authenticated. We should not call this! (" . __METHOD__ . ")");
		}
		return $this->authenticatedUser;
	}

	public function getIsAdmin(): bool {
		/** @psalm-suppress RiskyTruthyFalsyComparison '' and '0' are no user too: fail closed */
		if (!$this->authenticatedUser) {
			throw new RuntimeException("No user authenticated. We should not call this! (" . __METHOD__ . ")");
		}
		return $this->is_admin;
	}

	public function getEmail(): ?string {
		/** @psalm-suppress RiskyTruthyFalsyComparison '' and '0' are no user too: fail closed */
		if (!$this->authenticatedUser) {
			throw new RuntimeException("No user authenticated. We should not call this! (" . __METHOD__ . ")");
		}
		return $this->email;
	}

	/** @return list<string> */
	public function getEmailAliases(): array {
		/** @psalm-suppress RiskyTruthyFalsyComparison '' and '0' are no user too: fail closed */
		if (!$this->authenticatedUser) {
			throw new RuntimeException("No user authenticated. We should not call this! (" . __METHOD__ . ")");
		}
		return $this->mail_aliases;
	}

	public function getFirstName(): ?string {
		/** @psalm-suppress RiskyTruthyFalsyComparison '' and '0' are no user too: fail closed */
		if (!$this->authenticatedUser) {
			throw new RuntimeException("No user authenticated. We should not call this! (" . __METHOD__ . ")");
		}
		return $this->firstname;
	}

	public function getLastName(): ?string {
		/** @psalm-suppress RiskyTruthyFalsyComparison '' and '0' are no user too: fail closed */
		if (!$this->authenticatedUser) {
			throw new RuntimeException("No user authenticated. We should not call this! (" . __METHOD__ . ")");
		}
		return $this->lastname;
	}

	public function setCallbackUrl(string $url): void {
		$this->callbackUrl = $url;
	}

	private function getCallbackUrl(): string {
		return $this->callbackUrl ?? throw new \LogicException('OPENIDC redirect URL not set');
	}

	public function setPostLogoutRedirectUrl(string $url): void {
		$this->postLogoutRedirectUrl = $url;
	}

	public function getIdToken(): ?string {
		return $this->idToken;
	}

	private function createClient(): OidcClient {
		$openidc_url = Helper::env_required('OPENIDC_URL');
		$openidc_client_id = Helper::env_required('OPENIDC_CLIENT_ID');
		$openidc_client_secret = Helper::env_required('OPENIDC_CLIENT_SECRET');

		$oidc = self::$client !== null
			? (self::$client)($openidc_url, $openidc_client_id, $openidc_client_secret)
			: new RqwatchOpenIDConnectClient(
				$openidc_url,
				$openidc_client_id,
				$openidc_client_secret
			);

		if (Helper::env_bool('OPENIDC_REQUIRE_PKCE', true)) {
			$oidc->setCodeChallengeMethod('S256');
		}

		// $oidc->setCertPath('/path/to/my.cert');
		return $oidc;
	}

	public function getLogoutUrl(): ?string {
		if (!Helper::env_bool('OPENIDC_AUTH_ENABLED')) {
			return null;
		}

		try {
			return $this->createClient()->getEndSessionEndpoint();
		} catch (Throwable $e) {
			$this->logger->warning("OPENIDC end_session_endpoint unavailable: " . $e->getMessage());
			return null;
		}
	}

}
