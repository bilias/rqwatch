<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2025 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Services;

use App\Configuration\Config;

use App\Core\App;
use App\Core\Database\Row;

use App\Utils\Helper;

use App\Models\User;
use App\Models\MailAlias;
use App\Models\MapCombined;

use App\Inventory\MapInventory;
use App\Inventory\Migrations;

use Psr\Log\LoggerInterface;

use App\Core\Cache\RedisCache;
use App\Core\Auth\LoginThrottle;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

use Exception;

final class UserService
{
	private LoggerInterface $logger;

	private int $items_per_page;

	/*
	 * Memo for notificationsDisabledFor(), keyed by normalised email.
	 * filterDisabledRecipients() asks per recipient per log, so the same
	 * address recurs ~13x across a notification run (6,508 lookups over
	 * 494 distinct addresses). Instance-scoped, so it dies with the
	 * service and cannot go stale between runs.
	 */
	/** @var array<string, bool> lowercased email => disabled */
	private array $notificationsDisabledCache = [];

	// memo for userNotificationsDefault()
	private ?bool $userNotificationsDefault = null;

	public function __construct() {
		$this->logger = App::fileLogger();

		$this->items_per_page = Config::getIntOr('items_per_page', 50);
	}

	/**
	 * @template TModel of \Illuminate\Database\Eloquent\Model
	 * @param Builder<TModel> $query
	 */
	public static function getSqlFromQuery(Builder $query): string {
		return Helper::sqlWithBindings($query->toSql(), $query->getBindings());
	}

	/**
	 * @param list<string> $fields
	 * @return Builder<User>
	 */
	public function getSearchQuery(array $fields, ?int $limit = null): Builder {
		if ($limit !== null && $limit > 0) {
			$query = User::select($fields)
				->orderBy('last_login', 'DESC')
				->limit($limit);
		} else {
			$query = User::select($fields)
				->orderBy('last_login', 'DESC');
		}

		return $query;
	}

	public function getUser(int $id): ?User {
		$query = User::where('id', $id);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		return $query->first();
	}

	public function getUserByUsername(string $username): ?User {
		$query = User::where('username', $username);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		return $query->first();
	}

	public function profile(string $username): ?User {
		$fields = [
			'id',
			'username',
			'email',
			'firstname',
			'lastname',
			'last_login',
			'auth_provider',
			'disable_notifications',
			'is_admin',
			'created_at',
			'updated_at',
		];

		$query = User::select($fields)
			// show profile only for DB Users
			//->where('auth_provider', 0)
			->where('username', $username);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		return $query->first();
	}

	/** @return LengthAwarePaginator<int, User> */
	public function getPaginatedAll(string $url, int $page = 1): LengthAwarePaginator {
		$fields = User::SELECT_FIELDS;

		$query = self::getSearchQuery($fields);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		try {
			$logs = $query
				->paginate($this->items_per_page, $fields, 'page', $page)
				->withPath($url);
		} catch (Exception $e) {
			$this->logger->error("Query error: " . $e->getMessage() . PHP_EOL);
			Helper::failRequest("Query error");
		}

		return $logs;
	}

	/** @return LengthAwarePaginator<int, User> */
	public function searchPaginatedAll(int $page, string $url, string $search): LengthAwarePaginator {
		$fields = User::SELECT_FIELDS;

		$query = self::getSearchQuery($fields);
		$query = $query->where('username', 'LIKE', "%{$search}%")
		               ->orWhere('email', 'LIKE', "%{$search}%")
		               ->orWhere('firstname', 'LIKE', "%{$search}%")
		               ->orWhere('lastname', 'LIKE', "%{$search}%");

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		try {
			$logs = $query
				->paginate($this->items_per_page, $fields, 'page', $page)
				->withPath($url)
				->appends(['q' => $search]);
		} catch (Exception $e) {
			$this->logger->error("Query error: " . $e->getMessage() . PHP_EOL);
			Helper::failRequest("Query error");
		}

		return $logs;
	}

	/*
	 Notifications for users who have not chosen. Honoured only once the
	 user_notifications_default migration is completed; until then every
	 stored 0 still means "on", so the default is forced on.
	*/
	public function userNotificationsDefault(): bool {
		if ($this->userNotificationsDefault !== null) {
			return $this->userNotificationsDefault;
		}

		$default = Config::getBool('user_notifications_default') ?? true;

		if (!$default && !App::migrationStatus()->userNotificationsDefaultCompleted()) {
			$this->logger->warning(
				"user_notifications_default is off but migration "
				. Migrations::USER_NOTIFICATIONS_DEFAULT . " is not completed, notifying by default"
			);
			$default = true;
		}

		return $this->userNotificationsDefault = $default;
	}

	// true when none of $emails would be notified
	/** @param array<array-key, string> $emails recipient addresses */
	public function notificationsDisabledForAll(array $emails): bool {
		$emails = array_filter(array_map(fn (string $e) => trim($e), $emails));

		if (empty($emails)) {
			return false;
		}

		foreach ($emails as $email) {
			if (!$this->notificationsDisabledFor($email)) {
				return false;
			}
		}

		return true;
	}

	/*
	 Is $email (lower case) in one of the domains of notification_domains.
	 Every address is when the list is empty or not set. A notification lets
	 its recipient read and release the mail, so where Rspamd also scans
	 outgoing mail the list keeps them from the recipients outside.
	*/
	private static function inNotificationDomains(string $email): bool {
		$domains = Config::getArray('notification_domains') ?? [];

		if ($domains === []) {
			return true;
		}

		/** @var mixed $domain */
		foreach ($domains as $domain) {
			if (is_string($domain) && str_ends_with($email, '@' . strtolower(trim($domain)))) {
				return true;
			}
		}

		return false;
	}

	public function notificationsDisabledFor(string $email): bool {
		$email = strtolower(trim($email));

		if (isset($this->notificationsDisabledCache[$email])) {
			return $this->notificationsDisabledCache[$email];
		}

		// outside notification_domains: not notified, whatever its user chose
		if (!self::inNotificationDomains($email)) {
			return true;
		}

		// every user holding this address, by primary email or by alias
		$holders = User::where('email', $email)
			->orWhereIn('id', MailAlias::where('alias', $email)->select('user_id'))
			->get(['id', 'disable_notifications']);

		/*
		 An alias can serve several users, so no single opt-out decides for
		 the address: the mail arrives in one mailbox either way. Silence it
		 only when every holder is effectively off. NULL, and an address with
		 no account, follow userNotificationsDefault().
		*/
		$default_off = !$this->userNotificationsDefault();

		$disabled = $holders->isEmpty()
			? $default_off
			: $holders->every(fn ($u) => $u->disable_notifications === null
				? $default_off
				: $u->disable_notifications);

		return $this->notificationsDisabledCache[$email] = $disabled;
	}

	public function userExists(string $user): bool {
		if (empty($user)) {
			return false;
		}

		return User::where('username', strtolower(trim($user)))->exists();
	}

	// end the user's open sessions (AuthMiddleware compares users.session_version);
	// throws, so call it inside the transaction that makes the account change
	public static function endSessions(int $userId): void {
		if (!App::migrationStatus()->sessionVersionCompleted()) {
			return;
		}

		// keep updated_at: this is not an edit of the account itself
		User::whereKey($userId)->toBase()->increment('session_version', 1, [
			'updated_at' => App::capsule()->getConnection()->raw('`updated_at`'),
		]);
	}

	/**
	 * A username that is empty once trimmed, or '0', is refused quietly, as
	 * before; a username or password that is not text, or an empty
	 * password (neither a hash nor EXTERNAL_AUTH), is refused and logged.
	 * @param array<string, mixed> $data the user form's data
	 */
	public function userAdd(array $data): bool {
		/** @var mixed $username */
		$username = $data['username'] ?? null;
		/** @var mixed $password */
		$password = $data['password'] ?? null;
		if ($username !== null && !is_string($username)) {
			$this->logger->error('userAdd: username is ' . get_debug_type($username) . ', not text');
			return false;
		}
		$username = trim($username ?? '');
		if ($username === '' || $username === '0') {
			return false;
		}
		$username = strtolower($username);
		if (!is_string($password) || $password === '') {
			$this->logger->error("userAdd: no usable password for '{$username}'");
			return false;
		}

		try {
			$user = new User;
			$data['username'] = $username;
			$user->fill($data);
			$user->password = $password;
			$saved = $user->save();

			if ($saved === true) {
				return true;
			}

			return false;
		} catch (Exception $e) {
			$this->logger->error("userAdd error: " . $e->getMessage() . PHP_EOL);
			return false;
		}
	}

	/*
	 Personal map entries for the user's own addresses go with them. Anything else
	 they created -- only an admin can -- moves to the admin doing the
	 delete, so shared map content survives. Addresses must be read before
	 the user row goes: mail_aliases cascades away with it. Only maps a user
	 may manage are eligible: an admin-only map is never personal, whatever
	 its rcpt_to holds.
	*/
	private function reassignMapEntries(
		User $user,
		int $actingUserId,
		string $actingUsername
	): void {
		$userMaps = MapInventory::getRoleMapsByModel('MapCombined', 'user');

		$addresses = array_values(array_unique(array_filter(array_map(
			fn (string $a) => strtolower(trim($a)),
			array_merge(
				$user->email === null ? [] : [$user->email],
				Row::stringValues($user->mailAliases->pluck('alias')->all(), 'alias')
			)
		))));

		if (!empty($addresses) && !empty($userMaps)) {
			$query = MapCombined::where('user_id', $user->id)
				->whereIn('map_name', $userMaps)
				->whereIn('rcpt_to', $addresses);

			// map names while the rows still exist
			/** @var list<string> $affected distinct map_name values */
			$affected = (clone $query)->distinct()->pluck('map_name')->all();

			// what Eloquent's delete() runs when no onDelete is set, typed
			$deleted = $query->toBase()->delete();

			if ($deleted > 0) {
				$this->logger->info(
					"userDel: deleted {$deleted} personal map entries of user"
					. " '{$user->username}' by '{$actingUsername}'"
				);

				(new MapService())->updateMapActivityLogs($affected);
			}
		}

		$moved = MapCombined::where('user_id', $user->id)
			->update(['user_id' => $actingUserId]);

		if ($moved > 0) {
			$this->logger->info(
				"userDel: moved {$moved} map entries of '{$user->username}'"
				. " to '{$actingUsername}' (id {$actingUserId})"
			);
		}
	}

	public function userDel(int $id, int $actingUserId, string $actingUsername): bool {
      $user = User::find($id);

      if (!$user) {
			$this->logger->error('userDel error: User not found');
         return false;
      }

      if ($user->username === 'admin') {
			$this->logger->error("userDel error: User 'admin' cannot be deleted");
         return false;
      }

		if ($user->id === $actingUserId) {
			$this->logger->error("userDel error: User '{$user->username}' cannot delete themselves");
         return false;
      }

		try {
			return App::capsule()->connection()->transaction(
				function () use ($user, $actingUserId, $actingUsername) {
					$this->reassignMapEntries($user, $actingUserId, $actingUsername);

					return (bool) $user->delete();
				}
			);
		} catch (Exception $e) {
			$this->logger->error(
				"userDel error: delete of '{$user->username}' by"
				. " '{$actingUsername}' failed: " . $e->getMessage()
			);
			return false;
		}
   }

	/** @return array{blocked: array<string, int>, counters: array<string, array{count: int, ttl: int}>} */
	public function getLoginThrottles(): array {
		$cache = App::cache();
		$cache = $cache instanceof RedisCache ? $cache : null;

		if ($cache === null) {
			return ['blocked' => [], 'counters' => []];
		}

		return [
			'blocked'  => LoginThrottle::listBlocked($cache),
			'counters' => LoginThrottle::listCounters($cache),
		];
	}

	public function clearLoginThrottle(string $ip): bool {
		$ip = trim($ip);

		if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
			$this->logger->warning("[clearLoginThrottle] invalid IP: '{$ip}'");
			return false;
		}

		$cache = App::cache();
		$cache = $cache instanceof RedisCache ? $cache : null;

		if ($cache === null) {
			return false;
		}

		if (!LoginThrottle::clearIp($cache, $ip)) {
			return false;
		}

		return true;
	}

	public function loginThrottleAvailable(): bool {
		return LoginThrottle::isEnabled() && App::cache() instanceof RedisCache;
	}


}
