<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 web/css/style.css and the templates agree on class names, both ways:
 - every class a rule of style.css names is used: by a template, or named in
	app/ PHP (form attributes, get_row_class()) or web/js/rqwatch.js
 - every class a template puts on an element has a rule: a class that
	styles nothing does nothing (the JS finds its elements by data-
	attributes), so a typo in one (class='maildetial') fails here instead
	of losing its look without a word.
 A template's classes are those of its class="..." attributes: the words
 outside Twig, and the quoted words inside it ({{ x ? 'disabled' }}). A word
 joined to Twig (flash-{{ type }}) is a prefix the rest is chosen for at run
 time: a rule whose class starts with it is used.
*/

namespace Tests\Unit\Twig;

use App\Configuration\AppConfig;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Unit\UnitTestCase;

final class StyleSheetTest extends UnitTestCase
{
	private const string CLASS_NAME = '-?[A-Za-z_][\w-]*';

	/** @return list<string> the classes the rules of style.css name, sorted */
	private static function cssClasses(): array {
		$css = (string) file_get_contents(AppConfig::STYLE_CSS_PATH);
		$css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
		// the declarations out, the selectors (and @media wrappers) kept
		$selectors = (string) preg_replace('~\{[^{}]*\}~', '{}', $css);
		preg_match_all('~\.(' . self::CLASS_NAME . ')~', $selectors, $m);
		$classes = array_values(array_unique($m[1]));
		sort($classes);
		return $classes;
	}

	/** @return array<string, string> every template's text, by its name under app/Views */
	private static function templates(): array {
		$templates = [];
		/** @var SplFileInfo $file */
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(AppConfig::VIEWS_PATH, FilesystemIterator::SKIP_DOTS)) as $file) {
			if ($file->getExtension() === 'twig') {
				$templates[substr($file->getPathname(), strlen(AppConfig::VIEWS_PATH) + 1)] = (string) file_get_contents($file->getPathname());
			}
		}
		ksort($templates);
		return $templates;
	}

	/**
	 * The values of the class attributes in $text, read past the quotes
	 * inside {{ }} and {% %}
	 * @return list<string>
	 */
	private static function classValues(string $text): array {
		$values = [];
		preg_match_all('~\bclass\s*=\s*(["\'])~', $text, $m, PREG_OFFSET_CAPTURE);
		foreach ($m[1] as [$quote, $at]) {
			$start = $at + 1;
			$end = null;
			for ($i = $start; $i < strlen($text); $i++) {
				if ($end !== null) {
					if (substr($text, $i, 2) === $end) {
						$end = null;
						$i++;
					}
				} elseif (substr($text, $i, 2) === '{{' || substr($text, $i, 2) === '{%') {
					$end = $text[$i + 1] === '{' ? '}}' : '%}';
					$i++;
				} elseif ($text[$i] === $quote) {
					break;
				}
			}
			$values[] = substr($text, $start, $i - $start);
		}
		return $values;
	}

	/**
	 * The classes of a class attribute's value, and the prefixes of those
	 * chosen at run time
	 * @return array{list<string>, list<string>}
	 */
	private static function classesOf(string $value): array {
		$classes = [];
		$prefixes = [];
		preg_match_all('~\{\{.*?\}\}|\{%.*?%\}~s', $value, $twig);
		foreach ($twig[0] as $block) {
			preg_match_all('~(["\'])(.*?)\1~', $block, $literals);
			foreach ($literals[2] as $literal) {
				preg_match_all('~\S+~', $literal, $words);
				foreach ($words[0] as $word) {
					if (preg_match('~^' . self::CLASS_NAME . '$~D', $word) === 1) {
						$classes[] = $word;
					}
				}
			}
		}
		// Twig marked, so a word joined to it shows
		$static = (string) preg_replace('~\{\{.*?\}\}|\{%.*?%\}~s', "\0", $value);
		preg_match_all('~\S+~', $static, $words);
		foreach ($words[0] as $word) {
			if (str_contains($word, "\0")) {
				$head = strstr($word, "\0", true);
				if ($head !== false && $head !== '') {
					$prefixes[] = $head;
				}
			} elseif (preg_match('~^' . self::CLASS_NAME . '$~D', $word) === 1) {
				$classes[] = $word;
			}
		}
		return [$classes, $prefixes];
	}

	/** @return array<string, array{string, list<string>, list<string>}> a class attribute, its classes, its prefixes */
	public static function attributes(): array {
		return [
			'plain' => ["<div class='maildetail form'>", ['maildetail', 'form'], []],
			'Twig with quotes inside' => ["<td class='center {{ entry.disabled ? 'disabled' }}'>", ['disabled', 'center'], []],
			'a choice of two' => ['<li class="{{ active ? "active" : "" }}">', ['active'], []],
			'a prefix' => ['<div class="flash-{{ type }}">', [], ['flash-']],
			'a variable, no class' => ["<li class='{{ users }}'>", [], []],
		];
	}

	/**
	 * @param list<string> $classes
	 * @param list<string> $prefixes
	 */
	#[DataProvider('attributes')]
	public function testClassesOfAnAttribute(string $html, array $classes, array $prefixes): void {
		$values = self::classValues($html);
		$this->assertCount(1, $values);
		$this->assertSame([$classes, $prefixes], self::classesOf($values[0]));
	}

	public function testEveryRuleIsUsed(): void {
		$classes = [];
		$prefixes = [];
		foreach (self::templates() as $text) {
			foreach (self::classValues($text) as $value) {
				[$found, $starts] = self::classesOf($value);
				array_push($classes, ...$found);
				array_push($prefixes, ...$starts);
			}
		}
		$code = (string) file_get_contents(AppConfig::SCRIPT_JS_PATH);
		/** @var SplFileInfo $file */
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(AppConfig::VIEWS_PATH), FilesystemIterator::SKIP_DOTS)) as $file) {
			if ($file->getExtension() === 'php') {
				$code .= (string) file_get_contents($file->getPathname());
			}
		}

		$unused = [];
		foreach (self::cssClasses() as $class) {
			if (in_array($class, $classes, true)
				|| preg_match('~(?<![\w-])' . preg_quote($class, '~') . '(?![\w-])~', $code) === 1) {
				continue;
			}
			foreach ($prefixes as $prefix) {
				if (str_starts_with($class, $prefix)) {
					continue 2;
				}
			}
			$unused[] = $class;
		}
		$this->assertSame([], $unused, 'style.css rules for classes nothing uses');
	}

	public function testEveryTemplateClassHasARule(): void {
		$rules = self::cssClasses();
		$this->assertNotSame([], $rules, 'no class found in ' . AppConfig::STYLE_CSS_PATH);
		$missing = [];
		foreach (self::templates() as $name => $text) {
			foreach (self::classValues($text) as $value) {
				foreach (self::classesOf($value)[0] as $class) {
					if (!in_array($class, $rules, true)) {
						$missing[] = "{$name}: {$class}";
					}
				}
			}
		}
		$this->assertSame([], array_values(array_unique($missing)), 'template classes no rule in style.css styles');
	}
}
