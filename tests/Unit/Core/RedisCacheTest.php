<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 RedisCache::ttl() for every reply phpredis can give: a TTL, -2 (no key),
 -1 (no expiry), false, the client itself (MULTI or pipeline mode) and an
 exception, RedisCache::get() for a value, a missing key and MULTI mode,
 and RedisCache::incr() for a count, MULTI mode and an exception. set()
 with and without a TTL, has(), delete() and expire(); the prefix scans
 follow SCAN's cursor, and their errors are logged and thrown. A Redis
 error drops the client, so the next call connects again; other errors
 and successful commands keep it. A READONLY error on a single command
 is sent once more on a new connection; the prefix scans do not retry. A stub client replaces the lazy
 connection; the connection itself is built by the closure given, or
 lazily from REDIS_DSN, which must give a phpredis Redis client.
*/

namespace Tests\Unit\Core;

use App\Core\Cache\RedisCache;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use Redis;
use RuntimeException;
use RedisException;
use ReflectionProperty;
use Tests\Unit\UnitTestCase;
use Throwable;

final class RedisCacheTest extends UnitTestCase
{
	/** @var list<array{string, mixed, mixed}> key, value, options of each SET */
	private array $setCalls = [];

	/** @return array<string, array{int|false, ?int, ?string}> reply, result, log line */
	public static function replyCases(): array {
		return [
			'a TTL' => [300, 300, null],
			'zero' => [0, 0, null],
			'no key' => [-2, null, "debug RedisCache ttl got -2 (expired/not found) for key 'k'"],
			'no expiry' => [-1, null, "warning RedisCache ttl got -1 for key 'k'"],
			'false' => [false, null, "warning RedisCache ttl got bool for key 'k'"],
		];
	}

	#[DataProvider('replyCases')]
	public function testReply(int|false $reply, ?int $result, ?string $line): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('ttl')->willReturn($reply);
		$this->assertSame($result, $this->cache($redis)->ttl('k'));
		$this->assertSame($line === null ? [] : [$line], $this->log->lines);
	}

	// in MULTI mode phpredis queues the command and returns the client
	public function testMultiMode(): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('ttl')->willReturnSelf();
		$this->assertNull($this->cache($redis)->ttl('k'));
		// the stub's class name, a Redis subclass
		$this->assertSame(["warning RedisCache ttl got " . get_debug_type($redis) . " for key 'k'"], $this->log->lines);
	}

	public function testException(): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('ttl')->willThrowException(new RedisException('Connection lost'));
		$this->assertNull($this->cache($redis)->ttl('k'));
		$this->assertSame(['error RedisCache ttl: Connection lost'], $this->log->lines);
	}

	// get(): the value, or false for a missing key and anything that is not a string
	public function testGetString(): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('get')->willReturn('v');
		$cache = $this->cache($redis);
		$this->assertSame('v', $cache->get('k'));
		$this->assertSame($redis, $this->client($cache), 'kept');
	}

	public function testGetMissing(): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('get')->willReturn(false);
		$this->assertFalse($this->cache($redis)->get('k'));
		$this->assertSame([], $this->log->lines);
	}

	// in MULTI mode phpredis returns the client
	public function testGetMultiMode(): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('get')->willReturnSelf();
		$this->assertFalse($this->cache($redis)->get('k'));
		// a miss, but not a silent one
		$this->assertSame(["warning RedisCache get got " . get_debug_type($redis) . " for key 'k'"], $this->log->lines);
	}

	// incr(): the new count; 0 for a reply that is not one, null when Redis fails
	public function testIncr(): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('incr')->willReturn(5);
		$this->assertSame(5, $this->cache($redis)->incr('k'));
	}

	public function testIncrMultiMode(): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('incr')->willReturnSelf();
		$this->assertSame(0, $this->cache($redis)->incr('k'));
	}

	public function testIncrFails(): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('incr')->willThrowException(new RedisException('Connection lost'));
		$this->assertNull($this->cache($redis)->incr('k'));
		$this->assertSame(['error RedisCache incr: Connection lost'], $this->log->lines);
	}

	public function testSet(): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('set')->willReturnCallback(function (string $key, mixed $value, mixed $option = null): bool {
			$this->setCalls[] = [$key, $value, $option];
			return true;
		});
		$cache = $this->cache($redis);
		$this->assertTrue($cache->set('k', 'v', 60));
		$this->assertTrue($cache->set('k', 'v'));
		$this->assertSame([['k', 'v', ['ex' => 60]], ['k', 'v', null]], $this->setCalls);
	}

	public function testSetRefused(): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('set')->willReturn(false);
		$this->assertFalse($this->cache($redis)->set('k', 'v', 60));
		$this->assertFalse($this->cache($redis)->set('k', 'v'));
	}

	/** @return array<string, array{int|false, bool}> */
	public static function counts(): array {
		return ['none' => [0, false], 'one' => [1, true], 'two' => [2, true], 'false' => [false, false]];
	}

	#[DataProvider('counts')]
	public function testHasAndDelete(int|false $reply, bool $result): void {
		$redis = $this->createMock(Redis::class);
		$redis->expects($this->once())->method('exists')->with('k')->willReturn($reply);
		$redis->expects($this->once())->method('del')->with('k')->willReturn($reply);
		$cache = $this->cache($redis);
		$this->assertSame($result, $cache->has('k'));
		$this->assertSame($result, $cache->delete('k'));
	}

	public function testExpire(): void {
		$redis = $this->createMock(Redis::class);
		$redis->expects($this->once())->method('expire')->with('k', 60)->willReturn(true);
		$this->assertTrue($this->cache($redis)->expire('k', 60));
	}

	public function testExpireFails(): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('expire')->willThrowException(new RedisException('Connection lost'));
		$this->assertFalse($this->cache($redis)->expire('k', 60));
		$this->assertSame(['error RedisCache expire: Connection lost'], $this->log->lines);
	}

	/** @return array<string, array{string, Closure(RedisCache): mixed, bool}> phpredis method, the call, whether the error reaches the caller */
	public static function commands(): array {
		return [
			'get' => ['get', fn (RedisCache $cache): mixed => $cache->get('k'), true],
			'set' => ['set', fn (RedisCache $cache): bool => $cache->set('k', 'v'), true],
			'set with a TTL' => ['set', fn (RedisCache $cache): bool => $cache->set('k', 'v', 60), true],
			'has' => ['exists', fn (RedisCache $cache): bool => $cache->has('k'), true],
			'delete' => ['del', fn (RedisCache $cache): bool => $cache->delete('k'), true],
			'ttl' => ['ttl', fn (RedisCache $cache): ?int => $cache->ttl('k'), false],
			'incr' => ['incr', fn (RedisCache $cache): ?int => $cache->incr('k'), false],
			'expire' => ['expire', fn (RedisCache $cache): bool => $cache->expire('k', 60), false],
		];
	}

	/**
	 * the client may be bound to a node that is gone or now a replica:
	 * it is dropped, so the next call connects again
	 * @param Closure(RedisCache): mixed $call
	 */
	#[DataProvider('commands')]
	public function testRedisErrorDropsTheClient(string $method, Closure $call, bool $throws): void {
		$redis = $this->createStub(Redis::class);
		$redis->method($method)->willThrowException(new RedisException('Connection lost'));
		$next = $this->createStub(Redis::class);
		$cache = new RedisCache($this->log, fn (): Redis => $next);
		(new ReflectionProperty(RedisCache::class, 'client'))->setValue($cache, $redis);
		try {
			$call($cache);
			$this->assertFalse($throws, 'no exception');
		} catch (RedisException $e) {
			$this->assertTrue($throws, 'exception: ' . $e->getMessage());
		}
		$this->assertNull($this->client($cache));
		$this->assertSame($next, $cache->getConnection(), 'connects again');
	}

	private const string READONLY = "READONLY You can't write against a read only replica.";

	// the node was demoted: the write is sent once more, to the new master
	public function testReadOnlyRetriesOnce(): void {
		$old = $this->createStub(Redis::class);
		$old->method('set')->willThrowException(new RedisException(self::READONLY));
		$new = $this->createMock(Redis::class);
		$new->expects($this->once())->method('set')->with('k', 'v')->willReturn(true);
		$this->assertTrue($this->reconnecting($old, [$new])->set('k', 'v'));
		$this->assertSame([
			'warning [RedisCache] ' . self::READONLY . '; connecting again, one retry',
			'debug [RedisCache] Redis connection established',
		], $this->log->lines);
	}

	// one retry only: the second READONLY reaches the caller
	public function testReadOnlyTwice(): void {
		$old = $this->createStub(Redis::class);
		$old->method('set')->willThrowException(new RedisException(self::READONLY));
		$cache = $this->reconnecting($old, [$old]);
		try {
			$cache->set('k', 'v');
			$this->fail('no exception');
		} catch (RedisException $e) {
			$this->assertSame(self::READONLY, $e->getMessage());
		}
		$this->assertNull($this->client($cache));
		$this->assertSame([
			'warning [RedisCache] ' . self::READONLY . '; connecting again, one retry',
			'debug [RedisCache] Redis connection established',
		], $this->log->lines);
	}

	/** @return array<string, array{Throwable}> */
	public static function notReadOnly(): array {
		return [
			'another Redis error' => [new RedisException('Connection lost')],
			'READONLY not from Redis' => [new RuntimeException(self::READONLY)],
		];
	}

	#[DataProvider('notReadOnly')]
	public function testNoRetry(Throwable $thrown): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('set')->willThrowException($thrown);
		try {
			$this->reconnecting($redis, [])->set('k', 'v');
			$this->fail('no exception');
		} catch (Throwable $e) {
			$this->assertSame($thrown, $e);
		}
		$this->assertSame([], $this->log->lines);
	}

	public function testCountByPrefix(): void {
		$redis = $this->createMock(Redis::class);
		$redis->expects($this->exactly(3))->method('scan')->with($this->anything(), 'p:*', 100)
			->willReturnCallback(self::scanReplies([[['p:a', 'p:b'], 7], [false, 9], [['p:c'], 0]]));
		$this->assertSame(3, $this->cache($redis)->countByPrefix('p:'));
	}

	public function testDeleteByPrefix(): void {
		$redis = $this->createMock(Redis::class);
		$redis->expects($this->exactly(5))->method('scan')->with($this->anything(), 'p:*', 100)
			->willReturnCallback(self::scanReplies([[['p:a', 'p:b'], 7], [[], 8], [false, 9], [['p:c'], 10], [['p:d'], 0]]));
		$redis->expects($this->exactly(3))->method('del')->willReturnCallback(
			fn (mixed $keys): mixed => match ($keys) {
				['p:a', 'p:b'] => 2,
				['p:c'] => $redis,
				['p:d'] => 1,
				default => throw new RuntimeException('unexpected DEL'),
			}
		);
		// the client itself (MULTI mode) deletes nothing countable; the rest add up
		$this->assertSame(3, $this->cache($redis)->deleteByPrefix('p:'));
	}

	public function testScanFails(): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('scan')->willThrowException(new RedisException('Connection lost'));
		$scans = [
			'countByPrefix' => fn (RedisCache $cache): int => $cache->countByPrefix('p:'),
			'deleteByPrefix' => fn (RedisCache $cache): int => $cache->deleteByPrefix('p:'),
			'listByPrefix' => fn (RedisCache $cache): array => $cache->listByPrefix('p:'),
		];
		foreach ($scans as $method => $scan) {
			$cache = $this->cache($redis);
			try {
				$scan($cache);
				$this->fail("{$method}: no exception");
			} catch (RedisException $e) {
				$this->assertSame('Connection lost', $e->getMessage());
			}
			$this->assertNull($this->client($cache), "{$method}: dropped");
		}
		$this->assertSame([
			'error RedisCache countByPrefix: Connection lost',
			'error RedisCache deleteByPrefix: Connection lost',
			'error RedisCache listByPrefix: Connection lost',
		], $this->log->lines);
	}

	// the client's cursor: a failed first SCAN leaves it null and ends the scan;
	// past PHP_INT_MAX it is text, still followed
	public function testScanCursorNullOrText(): void {
		$scans = [
			'countByPrefix' => [fn (RedisCache $cache): int => $cache->countByPrefix('p:'), 0, 1],
			'deleteByPrefix' => [fn (RedisCache $cache): int => $cache->deleteByPrefix('p:'), 0, 0],
			'listByPrefix' => [fn (RedisCache $cache): array => $cache->listByPrefix('p:'), [], ['p:a' => 60]],
		];
		foreach ($scans as $method => [$scan, $none, $found]) {
			$redis = $this->createStub(Redis::class);
			$redis->method('scan')->willReturnCallback(self::scanReplies([[false, null]]));
			$this->assertSame($none, $scan($this->cache($redis)), "{$method}: null cursor");

			$redis = $this->createStub(Redis::class);
			$redis->method('scan')->willReturnCallback(self::scanReplies([[[], '18446744073709551615'], [['p:a'], 0]]));
			$redis->method('del')->willReturn(false);
			$redis->method('ttl')->willReturn(60);
			$this->assertSame($found, $scan($this->cache($redis)), "{$method}: text cursor");
		}
	}

	// key names stay out of the message: the login throttle's are client IPs
	public function testListByPrefixKeyNotText(): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('scan')->willReturnCallback(self::scanReplies([[[7], 0]]));
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage("SCAN for 'p:' returned a key that is not text: int");
		$this->cache($redis)->listByPrefix('p:');
	}

	// lazy: built, not connected
	public function testConnection(): void {
		$this->setEnv('REDIS_DSN', 'redis://127.0.0.1:6399?lazy=1');
		$cache = new RedisCache($this->log);
		$client = $cache->getConnection();
		$this->assertSame($client, $cache->getConnection(), 'built once');
		$this->assertSame(['debug [RedisCache] Redis connection established'], $this->log->lines);
	}

	// the closure given builds the client, once
	public function testConnect(): void {
		$redis = $this->createStub(Redis::class);
		$built = 0;
		$cache = new RedisCache($this->log, function () use ($redis, &$built): Redis {
			$built++;
			return $redis;
		});
		$this->assertSame($redis, $cache->getConnection());
		$this->assertSame($redis, $cache->getConnection());
		$this->assertSame(1, $built);
		$this->assertSame(['debug [RedisCache] Redis connection established'], $this->log->lines);
	}

	public function testConnectionNotRedis(): void {
		$this->setEnv('REDIS_DSN', 'redis://127.0.0.1:6399?lazy=1&redis_cluster=1');
		$cache = new RedisCache($this->log);
		try {
			$cache->getConnection();
			$this->fail('no exception');
		} catch (RuntimeException $e) {
			// Symfony's lazy cluster proxy, named by the phpredis major version
			$this->assertMatchesRegularExpression('/^REDIS_DSN must give a phpredis Redis connection, got Symfony\\\\Component\\\\Cache\\\\Traits\\\\RedisCluster\\d*Proxy$/', $e->getMessage());
		}
		$this->assertCount(1, $this->log->lines);
		$this->assertStringStartsWith('error [RedisCache]: REDIS_DSN must give a phpredis Redis connection, got ', $this->log->lines[0] ?? '');
	}

	public function testConnectionNoDsn(): void {
		$this->setEnv('REDIS_DSN', null);
		$this->expectExceptionMessage('REDIS_DSN is not set in .env');
		(new RedisCache($this->log))->getConnection();
	}

	// a key gone between SCAN and TTL (-2) is not listed; no expiry (-1) is
	public function testListByPrefix(): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('scan')->willReturnCallback(self::scanReplies([[['p:a', 'p:gone', 'p:forever'], 0]]));
		$redis->method('ttl')->willReturnMap([['p:a', 300], ['p:gone', -2], ['p:forever', -1]]);
		$this->assertSame(['p:a' => 300, 'p:forever' => -1], $this->cache($redis)->listByPrefix('p:'));
	}

	// SCAN answers in batches: the cursor is followed until Redis returns 0
	public function testListByPrefixFollowsTheCursor(): void {
		$redis = $this->createMock(Redis::class);
		$redis->expects($this->exactly(2))->method('scan')->with($this->anything(), 'p:*', 100)
			->willReturnCallback(self::scanReplies([[['p:a'], 7], [['p:b'], 0]]));
		$redis->method('ttl')->willReturn(60);
		$this->assertSame(['p:a' => 60, 'p:b' => 60], $this->cache($redis)->listByPrefix('p:'));
	}

	// a failed TTL is an error, not "0 seconds left"
	public function testListByPrefixTtlFails(): void {
		$redis = $this->createStub(Redis::class);
		$redis->method('scan')->willReturnCallback(self::scanReplies([[['p:a'], 0]]));
		$redis->method('ttl')->willReturn(false);
		$cache = $this->cache($redis);
		try {
			$cache->listByPrefix('p:');
			$this->fail('no exception');
		} catch (RuntimeException $e) {
			$this->assertSame("TTL of a key under 'p:' failed: bool", $e->getMessage());
		}
		// not a Redis error: the client stays
		$this->assertSame($redis, $this->client($cache));
		$this->assertSame(["error RedisCache listByPrefix: TTL of a key under 'p:' failed: bool"], $this->log->lines);
	}

	/**
	 * SCAN's replies in turn, each with the cursor it leaves; a call after
	 * the last is an error, so a loop that does not stop at cursor 0 fails
	 * at once instead of running until the time limit
	 * @param list<array{list<mixed>|false, int|string|null}> $batches
	 */
	private static function scanReplies(array $batches): Closure {
		return function (mixed &$iterator) use (&$batches): array|bool {
			$batch = array_shift($batches);
			if ($batch === null) {
				throw new RuntimeException('SCAN called again after cursor 0');
			}
			[$keys, $iterator] = $batch;
			return $keys;
		};
	}

	/**
	 * $first as the client, and each of $next in turn when it connects
	 * again; one connection more is an error
	 * @param list<Redis> $next
	 */
	private function reconnecting(Redis $first, array $next): RedisCache {
		$cache = new RedisCache($this->log, function () use (&$next): Redis {
			return array_shift($next) ?? throw new RuntimeException('connected once too often');
		});
		(new ReflectionProperty(RedisCache::class, 'client'))->setValue($cache, $first);
		return $cache;
	}

	private function client(RedisCache $cache): mixed {
		return (new ReflectionProperty(RedisCache::class, 'client'))->getValue($cache);
	}

	private function cache(Redis $redis): RedisCache {
		$cache = new RedisCache($this->log);
		(new ReflectionProperty(RedisCache::class, 'client'))->setValue($cache, $redis);
		return $cache;
	}
}
