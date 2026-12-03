<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2025 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Core\Logging;

use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogHandler;

use App\Configuration\AppConfig;
use App\Configuration\Config;
use RuntimeException;
use Monolog\Level;

/*
Method               Level     Severity (Monolog constant)
$logger->emergency() Emergency Logger::EMERGENCY (600)
$logger->alert()     Alert     Logger::ALERT (550)
$logger->critical()  Critical  Logger::CRITICAL (500)
$logger->error()     Error     Logger::ERROR (400)
$logger->warning()   Warning   Logger::WARNING (300)
$logger->notice()    Notice    Logger::NOTICE (250)
$logger->info()      Info      Logger::INFO (200)
$logger->debug()     Debug     Logger::DEBUG (100)
*/

final class LoggerFactory
{
	public static function createFileLogger(): LoggerInterface {
		$logger = new Logger('file_logger');
		$logger->pushHandler(self::fileHandler(self::logFile()));
		$logger->pushProcessor(new ImpersonationProcessor());
		return $logger;
	}

	/*
	 The Kernel makes its two loggers before it reads the config, which needs
	 .env and Redis first, so they start with the defaults. Once the config
	 is read, this makes them write as it says: LOG_FILE and LOG_FILE_LEVEL,
	 LOG_SYSLOG_FACILITY, LOG_SYSLOG_PREFIX and LOG_SYSLOG_LEVEL. They stay
	 the same objects, so all that already holds them follows. Both handlers
	 are made before either is set: a setting that fails changes neither. A
	 LOG_FILE that cannot be written fails here, not at its first line. A
	 logger that is not Monolog's (a test's) is left as it is.
	*/
	public static function applyConfig(LoggerInterface $fileLogger, LoggerInterface $syslogLogger): void {
		$logFile = self::logFile();
		self::checkWritable($logFile);
		$file = self::fileHandler($logFile);
		$syslog = self::syslogHandler();
		if ($fileLogger instanceof Logger) {
			$fileLogger->setHandlers([$file]);
		}
		if ($syslogLogger instanceof Logger) {
			$syslogLogger->setHandlers([$syslog]);
		}
	}

	private static function logFile(): string {
		return Config::getString('LOG_FILE') ?? AppConfig::LOG_FILE;
	}

	// The file itself, or the nearest directory of its path that exists, can be written
	private static function checkWritable(string $logFile): void {
		$existing = dirname($logFile);
		while (!file_exists($existing) && dirname($existing) !== $existing) {
			$existing = dirname($existing);
		}
		$writable = is_file($logFile) ? is_writable($logFile) : is_dir($existing) && is_writable($existing);
		if (!$writable) {
			throw new RuntimeException("LOG_FILE '{$logFile}' cannot be written");
		}
	}

	private static function fileHandler(string $logFile): StreamHandler {
		if (!file_exists(dirname($logFile))) {
			mkdir(dirname($logFile), 0750, true);
		}

		// Set custom formatter
		$dateFormat = 'd-M-Y H:i:s e';
		// %channel% removed
		$output = "[%datetime%] %level_name%: %message% %context%\n";

		$formatter = new SafeLineFormatter($output, $dateFormat, false, true);
		$log_file_level = self::level('LOG_FILE_LEVEL', Config::getString('LOG_FILE_LEVEL') ?? AppConfig::LOG_FILE_LEVEL);

		$handler = new StreamHandler($logFile, $log_file_level);
		$handler->setFormatter($formatter);
		return $handler;
	}

	// a log level by name (DEBUG, INFO, ...), any case; an unknown name is a config error naming $setting
	public static function level(string $setting, string $name): Level {
		foreach (Level::cases() as $level) {
			if (strcasecmp($level->name, $name) === 0) {
				return $level;
			}
		}
		throw new RuntimeException("{$setting} '{$name}' is not a log level (DEBUG, INFO, NOTICE, WARNING, ERROR, CRITICAL, ALERT, EMERGENCY)");
	}

	// the syslog facility LOG_SYSLOG_FACILITY names; any other name is a config error, not LOG_MAIL
	public static function syslogFacility(string $name): int {
		$facilities = [
			'LOG_AUTH', 'LOG_AUTHPRIV', 'LOG_CRON', 'LOG_DAEMON', 'LOG_KERN', 'LOG_LPR', 'LOG_MAIL', 'LOG_NEWS',
			'LOG_SYSLOG', 'LOG_USER', 'LOG_UUCP', 'LOG_LOCAL0', 'LOG_LOCAL1', 'LOG_LOCAL2', 'LOG_LOCAL3',
			'LOG_LOCAL4', 'LOG_LOCAL5', 'LOG_LOCAL6', 'LOG_LOCAL7',
		];
		/** @var mixed $value */
		$value = in_array($name, $facilities, true) && defined($name) ? constant($name) : null;
		return is_int($value) ? $value : throw new RuntimeException("LOG_SYSLOG_FACILITY '{$name}' is not a syslog facility (LOG_MAIL, LOG_LOCAL0 ... LOG_LOCAL7, ...)");
	}

	public static function createSyslogLogger(): LoggerInterface {
		$logger = new Logger('syslog_logger');
		$logger->pushHandler(self::syslogHandler());
		$logger->pushProcessor(new ImpersonationProcessor());

		return $logger;
	}

	private static function syslogHandler(): SyslogHandler {
		$facility = self::syslogFacility(Config::getString('LOG_SYSLOG_FACILITY') ?? AppConfig::LOG_SYSLOG_FACILITY);
		$log_syslog_prefix = Config::getString('LOG_SYSLOG_PREFIX') ?? AppConfig::LOG_SYSLOG_PREFIX;
		$log_syslog_level = self::level('LOG_SYSLOG_LEVEL', Config::getString('LOG_SYSLOG_LEVEL') ?? AppConfig::LOG_SYSLOG_LEVEL);

		$handler = new SyslogHandler($log_syslog_prefix, $facility, $log_syslog_level);

		$output = "%level_name%: %message% %context%";
		$formatter = new SafeLineFormatter($output, null, false, true);
		$handler->setFormatter($formatter);
		return $handler;
	}
}
