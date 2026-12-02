<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Twig;

use App\Configuration\AppConfig;
use App\Configuration\Config;

use App\Core\App;

use App\Services\FuzzyService;

use App\Utils\Helper;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

use Twig\Environment;
use Twig\Loader\FilesystemLoader;

use Closure;
use RuntimeException;

/*
 The Twig environment of the views (app/Views), which the pages and the
 mails are rendered with: create() builds it, with rqwatch's functions and
 filters; addGlobals() sets the names, links and settings every view may
 show. ViewController::twigView() keeps one for a request;
 withoutRequest() is for a mail sent outside a page: a cron's, the API's, a
 notification link's.
*/
final class ViewEnvironment
{
	// The Twig cache directory, made when it is missing; false, logged, when
	// it cannot be made or written to: the views then run uncached
	private static function twigCacheDir(string $cache): string|false {
		if (!is_dir($cache) && !@mkdir($cache, 0750, true)) {
			App::fileLogger()->warning("Twig cache dir not creatable: {$cache}; running uncached");
			return false;
		}
		if (!is_writable($cache)) {
			App::fileLogger()->warning("Twig cache dir not writable: {$cache}; running uncached");
			return false;
		}
		return $cache;
	}

	/**
	 * The two are called only when a template needs them (RqwatchExtension)
	 *
	 * @param Closure(): UrlGeneratorInterface $urlGenerator
	 * @param Closure(): CsrfTokenManagerInterface $csrfManager
	 */
	public static function create(Closure $urlGenerator, Closure $csrfManager): Environment {
		/** @psalm-suppress RedundantCondition CLI_MODE is defined per entry point */
		if (defined('CLI_MODE') && CLI_MODE) {
			// the CLI may be run as another user (root, by hand): never create its dirs in the shared web cache
			$cache = false;
		} else {
			$cache = self::twigCacheDir(AppConfig::TWIG_CACHE_PATH);
		}

		$loader = new FilesystemLoader(AppConfig::VIEWS_PATH);
		$twig = new Environment($loader,
			[
				'cache' => $cache,
				'debug' => false,
				'auto_reload' => true,
				// HTML-escape all output (Twig's default, made explicit)
				'autoescape' => 'html',
			]
		);

		$twig->addExtension(new RqwatchExtension($urlGenerator, $csrfManager));

		return $twig;
	}

	// Views with no request behind them: a template that asks for a route or
	// a CSRF token is an error saying so. The mail templates ask for neither.
	public static function withoutRequest(): Environment {
		$twig = self::create(
			static fn (): never => throw new RuntimeException('Views without a request have no URL generator'),
			static fn (): never => throw new RuntimeException('Views without a request have no CSRF manager'),
		);
		self::addGlobals($twig);

		return $twig;
	}

	// the views' globals; ViewController::twigView() sets them again on every call
	public static function addGlobals(Environment $twig): void {
		$twig->addGlobal('APP_NAME', Config::getString('APP_NAME') ?? AppConfig::APP_NAME);
		$twig->addGlobal('APP_INFO', Config::getString('APP_INFO') ?? AppConfig::APP_INFO);
		$twig->addGlobal('APP_LOGO_PATH', Config::getString('APP_LOGO_PATH') ?? AppConfig::APP_LOGO_PATH);
		$twig->addGlobal('APP_LOGO_ALT', Config::getString('APP_LOGO_ALT') ?? AppConfig::APP_LOGO_ALT);
		$twig->addGlobal('FOOTER_NAME', Config::getString('FOOTER_NAME') ?? AppConfig::APP_NAME);
		$twig->addGlobal('FOOTER_URL', Config::getString('FOOTER_URL') ?? AppConfig::GITHUB);
		$twig->addGlobal('FOOTER_VERSION', Config::getString('FOOTER_VERSION') ?? AppConfig::APP_NAME);
		$twig->addGlobal('WEB_BASE', Helper::env_string('WEB_BASE') ?? '');
		$twig->addGlobal('NOTIFICATION_SCORE', Config::getFloat('notification_score') ?? 1000);
		$twig->addGlobal('OPENIDC_LABEL', Helper::env_string('OPENIDC_LABEL') ?? 'OpenID Connect');
		$twig->addGlobal('LOGIN_THROTTLE_ENABLED',
			Helper::env_bool('REDIS_ENABLE', false) &&
			Helper::env_bool('LOGIN_THROTTLE_ENABLE', false)
		);
		$twig->addGlobal('FUZZY_LEARN_ENABLED', FuzzyService::isEnabled());

		// a changed style.css or rqwatch.js gets a new URL, so browsers don't keep the old one
		/** @psalm-suppress RiskyTruthyFalsyComparison an unreadable file (false) and a 0 mtime both give no version */
		$twig->addGlobal('STYLE_VERSION', (string) (@filemtime(AppConfig::STYLE_CSS_PATH) ?: ''));
		/** @psalm-suppress RiskyTruthyFalsyComparison an unreadable file (false) and a 0 mtime both give no version */
		$twig->addGlobal('SCRIPT_VERSION', (string) (@filemtime(AppConfig::SCRIPT_JS_PATH) ?: ''));
	}
}
