<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

// Config of composer-dependency-analyser (qa/deps.sh, composer deps):
// composer.json must list every package and PHP extension the code uses, and
// none it does not. The autoload paths of composer.json (app/, tests/,
// qa/PsalmPlugin, qa/PHPStan) are scanned without being listed here; the
// fuzz targets are not (PhpFuzzer is not in vendor/). Every exception below
// says why it is one, and one that no longer matches anything is reported.

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

$root = dirname(__DIR__);

$config = (new Configuration())
	// production code outside the autoload paths
	->addPathToScan($root . '/bin', false)
	->addPathToScan($root . '/web', false)
	->addPathToScan($root . '/config', false)
	// Console's LockableTrait needs it at run time; only the tests name its classes
	->ignoreErrorsOnPackage('symfony/lock', [ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV])
	// XliffFileLoader (ViewController) throws without it
	->ignoreErrorsOnPackage('symfony/config', [ErrorType::UNUSED_DEPENDENCY])
	// getallheaders() is PHP's own under PHP-FPM, where the importer runs; the
	// CLI has none, and there a stand-in from this package answers (in vendor/
	// through a dev tool)
	->ignoreErrorsOnPackage('ralouphie/getallheaders', [ErrorType::SHADOW_DEPENDENCY])
	// rlanvin/php-ip computes with it
	->ignoreErrorsOnExtension('ext-gmp', [ErrorType::UNUSED_DEPENDENCY])
	// the driver under pdo_mysql: it has no symbols of its own
	->ignoreErrorsOnExtension('ext-mysqlnd', [ErrorType::UNUSED_DEPENDENCY])
	// bin/upgrade.php and qa/release.php stand alone, outside the autoloader: their tests load them
	->ignoreUnknownClassesRegex('~^RqwatchUpgrade\\\\~')
	->ignoreUnknownClassesRegex('~^RqwatchRelease\\\\~')
	// bin/upgrade.php checks the user only where posix is there, and it runs
	// before composer install, so no extension can be required for it
	->ignoreErrorsOnExtensionAndPath('ext-posix', $root . '/bin/upgrade.php', [ErrorType::DEV_DEPENDENCY_IN_PROD]);

// Before PHP 8.4 Pdo\Mysql is symfony/polyfill-php84's class and no symbol of
// ext-pdo_mysql is used: Database::boot() takes PDO::MYSQL_ATTR_INIT_COMMAND
// there and never loads Pdo\Mysql
if (version_compare(PHP_VERSION, '8.4', '<')) {
	$config
		->ignoreErrorsOnPackage('symfony/polyfill-php84', [ErrorType::SHADOW_DEPENDENCY])
		->ignoreErrorsOnExtension('ext-pdo_mysql', [ErrorType::UNUSED_DEPENDENCY]);
}

return $config;
