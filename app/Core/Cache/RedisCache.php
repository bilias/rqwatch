<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Core\Cache;

use App\Utils\Helper;

use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\RedisAdapter;

use Redis;
use RedisException;

use Closure;
use RuntimeException;
use Throwable;

final class RedisCache implements CacheInterface
{
	private ?Redis $client = null;

	/** @param (Closure(): Redis)|null $connect builds the client; null: from REDIS_DSN */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly ?Closure $connect = null,
	) { }

	/**
	 * One command on the client; a READONLY error sends it once more,
	 * on a new connection
	 * @template T
	 * @param Closure(Redis): T $command
	 * @return T
	 */
	private function run(Closure $command): mixed {
		try {
			return $this->send($command);
		} catch (RedisException $e) {
			// the node is a replica now: the command was refused, so it is safe to send again
			if (!str_starts_with($e->getMessage(), 'READONLY')) {
				throw $e;
			}
			$this->logger->warning('[RedisCache] ' . $e->getMessage() . '; connecting again, one retry');
		}
		return $this->send($command);
	}

	/**
	 * One command on the client; a Redis error drops the client first
	 * @template T
	 * @param Closure(Redis): T $command
	 * @return T
	 */
	private function send(Closure $command): mixed {
		try {
			return $command($this->getConnection());
		} catch (Throwable $e) {
			$this->dropClientOn($e);
			throw $e;
		}
	}

	// the client may be bound to a node that is gone or now a replica:
	// the next call connects again and asks Sentinel for the master
	private function dropClientOn(Throwable $e): void {
		if ($e instanceof RedisException) {
			$this->client = null;
		}
	}

	/** @return string|false */
	#[\Override]
	public function get(string $key): mixed {
		$value = $this->run(fn (Redis $redis) => $redis->get($key));
		if (is_string($value) || $value === false) {
			return $value;
		}
		// the client itself in MULTI or pipeline mode: never for our keys
		$this->logger->warning('RedisCache get got ' . get_debug_type($value) . " for key '{$key}'");
		return false;
	}

	#[\Override]
	public function set(string $key, string $value, ?int $ttl = null): bool {
		if ($ttl !== null) {
			return (bool) $this->run(fn (Redis $redis) => $redis->set(
				$key,
				$value,
				['ex' => $ttl]
			));
		}

		return (bool) $this->run(fn (Redis $redis) => $redis->set($key, $value));
	}

	#[\Override]
	public function has(string $key): bool {
		return $this->run(fn (Redis $redis) => $redis->exists($key)) > 0;
	}

	#[\Override]
	public function delete(string $key): bool {
		return $this->run(fn (Redis $redis) => $redis->del($key)) > 0;
	}

	#[\Override]
	public function ttl(string $key): ?int {
		try {
			$ttl = $this->run(fn (Redis $redis) => $redis->ttl($key));

			if (is_int($ttl) && $ttl >= 0) {
				return $ttl;
			}

			// -2: key gone (expired, possibly mid-request) - normal
			// -1: key exists without expiry - unexpected for our keys
			if ($ttl === -2) {
				$this->logger->debug("RedisCache ttl got -2 (expired/not found) for key '{$key}'");
			} else {
				$this->logger->warning("RedisCache ttl got " . (is_int($ttl) ? $ttl : get_debug_type($ttl)) . " for key '{$key}'");
			}

			return null;
		} catch (Throwable $e) {
			$this->logger->error("RedisCache ttl: " . $e->getMessage());

			return null;
		}
	}

	#[\Override]
	public function incr(string $key): ?int {
		try {
			$value = $this->run(fn (Redis $redis) => $redis->incr($key));
			return is_int($value) ? $value : 0;
		} catch (Throwable $e) {
			$this->logger->error("RedisCache incr: " . $e->getMessage());
			return null;
		}
	}

	#[\Override]
	public function expire(string $key, int $ttl): bool {
		try {
			return (bool) $this->run(fn (Redis $redis) => $redis->expire($key, $ttl));
		} catch (Throwable $e) {
			$this->logger->error("RedisCache expire: " . $e->getMessage());
			return false;
		}
	}

	#[\Override]
	public function countByPrefix(string $prefix): int {
		$count = 0;
		try {
			$connection = $this->getConnection();
			$cursor = null;
			do {
				$keys = $connection->scan($cursor, $prefix . '*', 100);
				if ($keys !== false) {
					$count += count($keys);
				}
			} while ($cursor !== null && $cursor !== 0);
		} catch (Throwable $e) {
			$this->dropClientOn($e);
			$this->logger->error("RedisCache countByPrefix: " . $e->getMessage());
			throw $e;
		}
		return $count;
	}

	#[\Override]
	public function deleteByPrefix(string $prefix): int {
		$deleted = 0;
		try {
			$connection = $this->getConnection();
			$cursor = null;
			do {
				$keys = $connection->scan($cursor, $prefix . '*', 100);
				if ($keys !== false && !empty($keys)) {
					$n = $connection->del($keys);
					if (is_int($n)) {
						$deleted += $n;
					}
				}
			} while ($cursor !== null && $cursor !== 0);
		} catch (Throwable $e) {
			$this->dropClientOn($e);
			$this->logger->error("RedisCache deleteByPrefix: " . $e->getMessage());
			throw $e;
		}
		return $deleted;
	}

	/**
	 * Return all keys matching a prefix with their remaining TTL.
	 * Uses SCAN, not KEYS, so it does not block the Redis instance. A key
	 * that expires between SCAN and TTL (Redis answers -2) is not listed; a
	 * TTL that fails is an error, not "0 seconds left".
	 *
	 * @return array<string,int> key => seconds remaining (-1 = no expiry)
	 */
	public function listByPrefix(string $prefix): array {
		$found = [];
		try {
			$connection = $this->getConnection();
			$cursor = null;
			do {
				$keys = $connection->scan($cursor, $prefix . '*', 100);
				/** @var mixed $key */
				foreach ($keys === false ? [] : $keys as $key) {
					// key names stay out of the messages: the login throttle's hold client IPs
					if (!is_string($key)) {
						throw new RuntimeException("SCAN for '{$prefix}' returned a key that is not text: " . get_debug_type($key));
					}
					$ttl = $connection->ttl($key);
					if ($ttl === -2) {
						continue;
					}
					if (!is_int($ttl)) {
						throw new RuntimeException("TTL of a key under '{$prefix}' failed: " . get_debug_type($ttl));
					}
					$found[$key] = $ttl;
				}
			} while ($cursor !== null && $cursor !== 0);
		} catch (Throwable $e) {
			$this->dropClientOn($e);
			$this->logger->error("RedisCache listByPrefix: " . $e->getMessage());
			throw $e;
		}
		return $found;
	}

	public function getConnection(): Redis {
		if ($this->client === null) {
		// Redis Sentinel connection via phpredis or predis
			try {
				$client = $this->connect !== null
					? ($this->connect)()
					: RedisAdapter::createConnection(
						Helper::env_required('REDIS_DSN')
					);
				if (!$client instanceof Redis) {
					throw new RuntimeException('REDIS_DSN must give a phpredis Redis connection, got ' . get_debug_type($client));
				}
				$this->client = $client;
				$this->logger->debug('[RedisCache] Redis connection established');
			} catch (Throwable $e) {
				$this->logger->error('[RedisCache]: ' . $e->getMessage());
				throw $e;
			}
		}

		return $this->client;
	}

}
