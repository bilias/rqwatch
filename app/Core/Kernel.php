<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2025 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Core;

use App\Configuration\AppConfig;
use App\Configuration\Config;
use App\Configuration\ConfigValidator;
use App\Configuration\EnvValidator;

use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;

use Illuminate\Database\Capsule\Manager as Capsule;
use App\Core\Database\Database;
use App\Core\Database\MigrationStatus;
use App\Core\Cache\RedisCache;

use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\HttpFoundation\Response;

use App\Core\Logging\LoggerFactory;
use App\Core\Logging\LoggerService;
use App\Core\Logging\SecretRedactor;
use Psr\Log\LoggerInterface;

use App\Utils\Helper;

use RuntimeException;
use Throwable;

final class Kernel
{
	private float $startTime;
	private int $startMemory;
	private LoggerInterface $fileLogger;
	private LoggerInterface $syslogLogger;
	private ?Capsule $capsule = null;
	/** @psalm-suppress PropertyNotSetInConstructor set by createMigrationStatus() in boot(), once the database is up */
	private MigrationStatus $migrationStatus;
	private bool $dbAvailable = false;
	private ?RedisCache $cache = null;

	// every entry point boots right after: (new Kernel())->boot()
	public function __construct() {
		$this->errorsToLog();

		$this->startTime = microtime(true);
		$this->startMemory = memory_get_usage();

		require_once __DIR__ . '/../Configuration/AppConfig.php';

		if (!defined('RQWATCH_ROOT')) {
			throw new RuntimeException("RQWATCH_ROOT is not defined. Check AppConfig.");
		}

		require_once __DIR__ . '/../../vendor/autoload.php';

		// create fileLogger and syslogLogger
		$this->createLoggers();
	}

	public function boot(): void {
		// load .env
		$this->loadDotenv();

		// Redis caching
		$this->createRedisCache();

		$extra_cached_data = [
			'startTime' => $this->startTime,
			'startMemory' => $this->startMemory,
		];
		// load config
		$this->bootConfig($extra_cached_data);
		$this->checkConfig();
		// the loggers were made before the config was read: from here on they write as it says
		$this->applyLogConfig();

		// connect to db
		$this->bootDatabase();

		// create migrationStatus object
		$this->createMigrationStatus();

		if ($this->dbAvailable) {
			// check db schema validity
			$this->verifyDatabaseSchema();

			// find out about migrations and cache results
			$this->warmMigrationStatusCache();
		} elseif (!$this->degradedDbAllowed()) {
			/*
			 Unreachable today: bootDatabase() only leaves dbAvailable
			 false through the branch that already checked this. Kept so
			 that a future path which skips the database cannot inherit
			 degraded mode without opting in.
			*/
			$this->fileLogger->critical(
				"Degraded boot reached without ALLOW_DEGRADED_DB"
			);

			$this->bootFailure("Database connection problem!");
		} elseif (!$this->migrationStatus->loadPersistedState()) {
			/*
			 Degraded boot with no usable migration status in Redis. Refuse
			 rather than guess: a fresh install has no copy, and letting it
			 spool payloads it can never import would be worse than the
			 503. verifyRequiredMigrations() below still runs, so an
			 incomplete copy is refused too.
			*/
			$this->fileLogger->critical(
				"No usable migration status in Redis; refusing degraded boot"
			);

			$this->bootFailure("Database connection problem!");
		}

		// migrations are mandatory, except for the CLI commands that run them
		if (!$this->migrationCommandRequested()) {
			$this->verifyRequiredMigrations();
		}

		// last: create App registry
		$this->initApp();
	}

	private function createLoggers(): void {
		// configure loggers
		$loggerService = new LoggerService();
		$this->fileLogger = $loggerService->getFileLogger();
		$this->syslogLogger = $loggerService->getSyslogLogger();
	}

	private function loadDotenv(): void {
		// load config from .env
		if (!file_exists(AppConfig::ENV_PATH)) {
			$this->fileLogger->critical("Missing required environment file: " .
				AppConfig::ENV_PATH);

			$this->bootFailure("Application configuration error");
		}

		try {
			// the file checked above, named once
			Dotenv::createImmutable(dirname(AppConfig::ENV_PATH), basename(AppConfig::ENV_PATH))->load();
		} catch (InvalidFileException $e) {
			// not the message: it quotes the text of .env it stopped at, which may be a secret
			$content = @file_get_contents(AppConfig::ENV_PATH);
			$this->fileLogger->critical("Error loading .env: " . EnvValidator::parseError($e->getMessage(), $content === false ? '' : $content));
			$this->bootFailure("Application configuration error");
		} catch (Throwable $e) {
			$this->fileLogger->critical("Error loading .env: " . $e->getMessage());
			$this->bootFailure("Application configuration error");
		}

		// from here on the secrets of .env are redacted in every log line
		SecretRedactor::loadEnv($_ENV);

		$this->checkDotenv();
	}

	private function checkDotenv(): void {
		/** @psalm-suppress RedundantCondition WEB_MODE is defined per entry point */
		$this->refuseOnErrors('.env', EnvValidator::errors($_ENV, defined('WEB_MODE') && WEB_MODE));
	}

	private function checkConfig(): void {
		$this->refuseOnErrors('config', ConfigValidator::errors(Config::getAll()));
	}

	/**
	 * A failing setting stops every entry point but the metadata importer,
	 * which logs and carries on: rspamd posts once, so a refusal would lose
	 * the mail's metadata, and the importer has its own fallbacks.
	 * @param list<string> $errors
	 */
	private function refuseOnErrors(string $source, array $errors): void {
		if ($errors === []) {
			return;
		}

		$detail = "{$source}: " . implode('; ', $errors);
		$this->fileLogger->critical($detail);

		/** @psalm-suppress RedundantCondition ALLOW_DEGRADED_DB is defined per entry point */
		if (defined('ALLOW_DEGRADED_DB') && ALLOW_DEGRADED_DB) {
			return;
		}

		$this->bootFailure("Application configuration error", cliMessage: $detail);
	}

	// a log setting that fails is refused as any config error is
	private function applyLogConfig(): void {
		try {
			LoggerFactory::applyConfig($this->fileLogger, $this->syslogLogger);
		} catch (RuntimeException $e) {
			$this->refuseOnErrors('config', ['logging: ' . $e->getMessage()]);
		}
	}

	/** @param array<string, mixed> $extra_cached_data */
	private function bootConfig(array $extra_cached_data): void {
		// load (and cache) configuration
		Config::loadConfig(
			fileLogger: $this->fileLogger,
			cache: $this->cache,
			defaultConfigPath: AppConfig::CONFIG_DEFAULT_PATH,
			localConfigPath: AppConfig::CONFIG_LOCAL_PATH,
			extras: $extra_cached_data,
			redisKey: Config::redisConfigKey(),
			ttlSeconds: Config::redisConfigTtl(),
		);
	}

	private function bootDatabase(): void {
		try {
			// setup DB connection
			$this->capsule = Database::boot();
			// test DB connection
			$this->capsule->getConnection()->getPdo();

			$this->dbAvailable = true;
		} catch (Throwable $e) {
			$this->fileLogger->critical("Database connection problem: " . $e->getMessage());

			// the metadata importer opts in to running without a database
			// so it can still spool to Redis; everything else must fail
			if ($this->degradedDbAllowed()) {
				$this->capsule = null;

				return;
			}

			$this->bootFailure("Database connection problem!");
		}
	}

	/*
	 Only the entry point that declares ALLOW_DEGRADED_DB may boot without
	 a database, and only with Redis available - spooling to Redis is the
	 entire purpose of the mode, so no cache means no degraded boot.
	*/
	private function degradedDbAllowed(): bool {
		/** @psalm-suppress RedundantCondition ALLOW_DEGRADED_DB is defined per entry point */
		return defined('ALLOW_DEGRADED_DB')
			&& ALLOW_DEGRADED_DB
			&& $this->cache !== null
			&& Config::importSpoolEnabled($this->fileLogger, 'boot');
	}

	private function verifyDatabaseSchema(): void {
		try {
			// Unreachable: this is only called inside the dbAvailable
			// branch, which implies the capsule is set.
			// Only present because verifySchema() does not take nulls
			// and fails static analysis
			if ($this->capsule === null) {
				throw new RuntimeException(
					"Schema verification reached without a database connection"
				);
			}

			Database::verifySchema($this->capsule, $this->migrationStatus);
		} catch (Throwable $e) {
			$this->fileLogger->critical(
				"Database schema verification failed: " .
				$e->getMessage()
			);

			$this->bootFailure("Database schema problem!");
		}
	}

	private function verifyRequiredMigrations(): void {
		try {
			$this->migrationStatus->verifyRequiredMigrations();
		} catch (Throwable $e) {
			$this->fileLogger->critical(
				"Required database migration missing: " . $e->getMessage()
			);

			$this->bootFailure("Database migration pending. See logs.");
		}
	}

	/*
	 The migration commands boot the same Kernel, so an unconditional
	 verifyRequiredMigrations() would make db:migrate impossible to run on an
	 unmigrated install. Every migration command is named 'db:migrate*'.
	 The exempt list keeps the command list and help reachable: '' is the
	 no-argument case, where Symfony prints the list.
	*/
	private function migrationCommandRequested(): bool {
		/** @psalm-suppress TypeDoesNotContainType CLI_MODE is defined per entry point */
		if (!defined('CLI_MODE') || !CLI_MODE) {
			return false;
		}

		// whitelisted cli command that can run under ALLOW_DEGRADED_DB mode
		$migrationPrefix = 'db:migrate';
		$exemptCommands = ['', 'help', 'list', 'db'];

		$command = $this->cliCommandName();

		if (in_array($command, $exemptCommands, true)) {
			return true;
		}

		return str_starts_with($command, $migrationPrefix);
	}

	// the command name as Symfony resolves it: its own parser on the same
	// argv, so the two cannot disagree ('' when there is none: the list)
	private function cliCommandName(): string {
		return (new ArgvInput())->getFirstArgument() ?? '';
	}

	private function createMigrationStatus(): void {
		$this->migrationStatus = new MigrationStatus(
			$this->capsule,
			$this->fileLogger,
			$this->cache
		);
	}

	private function warmMigrationStatusCache(): void {
		$this->migrationStatus->warmCache();
	}

	private function createRedisCache(): void {
		if (!Helper::env_bool('REDIS_ENABLE')) {
			$this->fileLogger->debug('Redis cache disabled');
			return;
		}

		try {
			$this->cache = new RedisCache($this->fileLogger);
		} catch (Throwable $e) {
			$this->fileLogger->error(
				"Cache initialization error: " . $e->getMessage()
			);

			$this->cache = null;
		}
	}

	/*
	 Abort the boot with a real status code. Every caller runs after the
	 vendor autoload, so HttpFoundation is available. The client message
	 stays generic on purpose: the API is reached by rspamd and by anything
	 that can hit the endpoint, not by an operator, so the remedy belongs in
	 the log and nowhere else. The CLI prints $cliMessage when given: there
	 the reader is the operator.
	*/
	private function bootFailure(
		string $message,
		int $status = Response::HTTP_SERVICE_UNAVAILABLE,
		?string $cliMessage = null
	): never {
		/** @psalm-suppress RedundantCondition CLI_MODE is defined per entry point */
		if (defined('CLI_MODE') && CLI_MODE) {
			fwrite(STDERR, ($cliMessage ?? $message) . PHP_EOL);
			exit(1);
		}

		Helper::plainTextResponse($message, $status)->send();

		exit(1);
	}

	private function initApp(): void {
		App::init(
			new AppContainer(
				startTime: $this->startTime,
				startMemory: $this->startMemory,
				fileLogger: $this->fileLogger,
				syslogLogger: $this->syslogLogger,
				capsule: $this->capsule,
				migrationStatus: $this->migrationStatus,
				cache: $this->cache,
				dbAvailable: $this->dbAvailable
			)
		);
	}

	/*
	 A PHP error is logged, never shown: on a php.ini that displays errors (PHP's
	 own default) a page or an API answer would carry paths and query text to
	 whoever caused the error. The command line keeps php.ini's settings: there
	 the reader is the operator. An error before this runs (one in the entry
	 script) is covered only by display_errors in the PHP-FPM pool, see INSTALL.
	*/
	private function errorsToLog(): void {
		/** @psalm-suppress RedundantCondition CLI_MODE is defined per entry point */
		if (defined('CLI_MODE') && CLI_MODE) {
			return;
		}

		ini_set('display_errors', '0');
		ini_set('log_errors', '1');
	}

}
