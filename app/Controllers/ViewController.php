<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2025 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Controllers;

use Symfony\Component\HttpFoundation\Request;

use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Translation\Translator;

use Symfony\Bridge\Twig\Extension\FormExtension;
use Symfony\Bridge\Twig\Form\TwigRendererEngine;
use Symfony\Bridge\Twig\AppVariable;
use Symfony\Component\Form\FormRenderer;

use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\RuntimeLoader\FactoryRuntimeLoader;

use Symfony\Component\Form\FormFactoryInterface;
use App\Core\Form\FormFactoryProvider;

use App\Twig\ViewEnvironment;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use App\Configuration\AppConfig;
use App\Configuration\Config;

use ReflectionClass;

use RuntimeException;

class ViewController extends Controller
{
	/** @psalm-suppress PropertyNotSetInConstructor built on first use by twigView() */
	protected Environment $twig;
	/** @psalm-suppress PropertyNotSetInConstructor built on first use by twigFormView() */
	protected FormFactoryInterface $formFactory;

	protected int $refresh_rate;
	protected int $items_per_page;
	protected int $max_items;

	public function __construct() {
		parent::__construct();

		$this->refresh_rate   = Config::getInt('refresh_rate') ?? 0;
		$this->items_per_page = Config::getIntOr('items_per_page', 50);
		$this->max_items      = Config::getIntOr('max_items', 10000);
	}

	final public function twigView(): Environment {
		/** @psalm-suppress RedundantPropertyInitializationCheck $twig is built lazily here, not in the constructor */
		if (!isset($this->twig)) {
			// functions and filters; they read the URL generator and the CSRF
			// manager only when called (a cron renders mails without them)
			$this->twig = ViewEnvironment::create(
				fn(): UrlGeneratorInterface => $this->urlGenerator,
				$this->csrfManager(...),
			);
		}

		ViewEnvironment::addGlobals($this->twig);

		return $this->twig;
	}

	public function twigFormView(Request $request): Environment {
		/** @psalm-suppress RedundantPropertyInitializationCheck $twig is built lazily here, not in the constructor */
		if (!isset($this->twig)) {
			$this->twigView();
		}

		$vendorDirectory = AppConfig::VENDOR_PATH;
		$vendorFormDirectory = $vendorDirectory.'/symfony/form';
		$vendorValidatorDirectory = $vendorDirectory.'/symfony/validator';

		$translator = new Translator('en');
		// somehow load some translations into it
		$translator->addLoader('xlf', new XliffFileLoader());

		// there are built-in translations for the core error messages
		$translator->addResource(
			'xlf',
			$vendorFormDirectory.'/Resources/translations/validators.en.xlf',
			'en',
			'validators'
		);
		$translator->addResource(
			'xlf',
			$vendorValidatorDirectory.'/Resources/translations/validators.en.xlf',
			'en',
			'validators'
		);

		$csrfManager = $this->csrfManager();

		// the Twig file that holds all the default markup for rendering forms
		// this file comes with TwigBridge
		$defaultFormTheme = 'form_div_layout.html.twig';

		// the path to TwigBridge library so Twig can locate the
		// form_div_layout.html.twig file
		$appVariableReflection = new ReflectionClass(AppVariable::class);
		$vendorTwigBridgeDirectory = dirname($appVariableReflection->getFileName()); // @phpstan-ignore argument.type (AppVariable is a userland class, so getFileName() is a path)

		$loader = $this->twig->getLoader();
		if (!$loader instanceof FilesystemLoader) {
			throw new RuntimeException('Twig loader is not a FilesystemLoader');
		}
		$loader->addPath($vendorTwigBridgeDirectory . '/Resources/views/Form');

		$formEngine = new TwigRendererEngine([$defaultFormTheme], $this->twig);

		$this->twig->addRuntimeLoader(new FactoryRuntimeLoader([
			FormRenderer::class => function () use ($formEngine, $csrfManager): FormRenderer {
				return new FormRenderer($formEngine, $csrfManager);
			},
		]));

		// adds the FormExtension to Twig
		$this->twig
			->addExtension(new FormExtension());

		// and TranslationExtension (it gives us trans filter)
		$this->twig
			->addExtension(new TranslationExtension($translator));

		$this->formFactory = FormFactoryProvider::getFactory($request);

		return $this->twig;
	}
}
