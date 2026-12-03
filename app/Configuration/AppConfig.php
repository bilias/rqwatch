<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2025 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Configuration;

use App\Core\Routing\RouteName;

use RuntimeException;

// Root path of the project (without trailing slash); realpath() fails only
// when a parent directory can't be searched, and every path below needs it
$root = realpath(__DIR__ . '/../..');

if ($root === false) {
	throw new RuntimeException('Cannot resolve the rqwatch root from ' . __DIR__);
}
define('RQWATCH_ROOT', $root);

final class AppConfig {

// Application version
public const string VERSION = '2.2.2-dev';

public const string APP_NAME = 'Rqwatch';

// Prefix to use in syslog
public const string SYSLOG_PREFIX = 'rqwatch';

// Logging defaults ($LOG_* in config/config.php)
public const string LOG_FILE = RQWATCH_ROOT . '/logs/rqwatch.log';
public const string LOG_FILE_LEVEL = 'INFO';
public const string LOG_SYSLOG_LEVEL = 'DEBUG';
public const string LOG_SYSLOG_FACILITY = 'LOG_MAIL';

public const string APP_INFO = 'Rspamd Quarantine Watch';

public const string APP_LOGO_PATH = '/images/logo.png';

public const string APP_LOGO_ALT = self::APP_NAME . ' logo';

// Paths to configuration files
public const string CONFIG_DEFAULT_PATH = RQWATCH_ROOT . '/config/config.php';
public const string CONFIG_LOCAL_PATH   = RQWATCH_ROOT . '/config/config.local.php';

// Environment file
public const string ENV_PATH = RQWATCH_ROOT . '/.env';

// Views directory
public const string VIEWS_PATH = RQWATCH_ROOT . '/app/Views';

// the asset files whose mtime versions their URLs, and Composer's vendor directory
public const string STYLE_CSS_PATH = RQWATCH_ROOT . '/web/css/style.css';
public const string SCRIPT_JS_PATH = RQWATCH_ROOT . '/web/js/rqwatch.js';
public const string VENDOR_PATH = RQWATCH_ROOT . '/vendor';

// Twig Cache directory for compiled templates
public const string TWIG_CACHE_PATH = RQWATCH_ROOT . '/tmp/cache';

// Directory for storing and serving map files

public const string MAP_DIR = RQWATCH_ROOT . '/web/maps/';

public const string GITHUB = 'https://github.com/bilias/rqwatch/';

// Default password hash for local users
// https://www.php.net/manual/en/function.password-hash.php
public const string DEFAULT_PASSWORD_HASH = PASSWORD_BCRYPT;

// Path to use for remote API mail release
public const string RELEASE_MAIL_API_PATH = '/api/release_mail.php';

// Path to use for remote API get mail
public const string GET_MAIL_API_PATH = '/api/get_mail.php';

// Path to use for remote API fuzzy learning
public const string FUZZY_MAIL_API_PATH = '/api/fuzzy_mail.php';

// default REDIS
public const string REDIS_CONFIG_KEY = 'rqwatch_config';
public const int REDIS_CONFIG_CACHE_TTL = 300;

// default TABLES
public const string MAIL_LOGS_TABLE = 'mail_logs';
public const string MAIL_LOG_DATA_TABLE = 'mail_log_data';
public const string MAIL_LOG_RECIPIENTS_TABLE = 'mail_log_recipients';
public const string MAIL_LOG_TOKENS_TABLE = 'mail_log_tokens';
public const string MAIL_LOG_FUZZY_TABLE = 'mail_log_fuzzy';
public const string MAIL_LOG_FUZZY_HITS_TABLE = 'mail_log_fuzzy_hits';
public const string SYMBOL_NAMES_TABLE = 'symbol_names';
public const string MAIL_LOG_SYMBOL_HITS_TABLE = 'mail_log_symbol_hits';
public const string MAIL_LOG_VIRUSES_TABLE = 'mail_log_viruses';
public const string MIGRATIONS_TABLE = 'migrations';
public const string USERS_TABLE = 'users';
public const string MAIL_ALIASES_TABLE = 'mail_aliases';
public const string MAPS_COMBINED_TABLE = 'maps_combined';
public const string MAPS_CUSTOM_TABLE = 'maps_custom';
public const string MAP_ACTIVITY_LOGS_TABLE = 'map_activity_logs';
public const string CUSTOM_MAP_CONFIG_TABLE = 'custom_map_config';

// Table encoding, declared on the Blueprint by
// AbstractMigration::createTable() rather than left to the connection config.
// contrib/db-init.sql declares the same pair on all four
// migration-created tables, so a migrated install and a fresh install
// produce identical tables whatever the server or database default is.
public const string DB_CHARSET = 'utf8mb4';
public const string DB_COLLATION = 'utf8mb4_general_ci';

// how many retries in deadlocks, lock waits and Galera conflicts, not duplicate keys
public const int MAX_DEADLOCK_ATTEMPTS = 3;

// Routes that may be reached without authentication. Any other route
// declaring NO_MIDDLEWARE is a routing mistake and will be denied.
public const array PUBLIC_ROUTES = [
	RouteName::LOGIN->value,
	RouteName::LOGIN_OPENIDC->value,
	RouteName::OPENIDC_CALLBACK->value,
	RouteName::TOKEN_LINK->value,
	RouteName::TOKEN_REDEEM->value,
	RouteName::TOKEN_CONFIRM->value,
	RouteName::TOKEN_VIEW->value,
	RouteName::TOKEN_RELEASE->value,
];
}
