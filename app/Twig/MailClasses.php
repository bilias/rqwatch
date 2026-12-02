<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Twig;

use App\Services\MapService;
use App\Utils\Helper;

/*
 The CSS classes the views give a mail and its symbols: the row colour by
 action, the whitelist, blacklist or map label, and one symbol's class.
 A map label is for a symbol of one of the maps, or one matching a local
 symbol pattern; our fuzzy symbols have their own classes.
*/
/**
 * @phpstan-import-type RspamdSymbol from Helper
 * @phpstan-import-type NamedSymbol from Helper
 */
final class MailClasses
{
	// change class depending on symbol
	public static function get_symbol_class(?string $symbol = null): string {
		if ($symbol !== null && $symbol !== '') {
			if (($class = Helper::fuzzySymbolClass($symbol)) !== null) {
				return $class;
			}
			// a detail line is "NAME:score:options"
			$check = [['name' => explode(':', $symbol, 2)[0]]];
			if (Helper::checkForWhitelist($check)) {
				return 'whitelist';
			}
			if (Helper::checkForBlacklist($check)) {
				return 'blacklist';
			}
			if (self::checkForMap($check)) {
				return 'rqwatch_map';
			}
		}
		return '';
	}

	/** @param array<array-key, RspamdSymbol>|null $symbols a mail's decoded symbols */
	public static function get_action_details(?array $symbols = null): string {
		if ($symbols !== null && $symbols !== []) {
			if (Helper::checkForWhitelist($symbols)) {
				return 'whitelist';
			}
			if (Helper::checkForBlacklist($symbols)) {
				return 'blacklist';
			}
			if (self::checkForMap($symbols)) {
				return 'rqwatch_map';
			}
		}
		return '';
	}

	// change row class depending on action
	/** @param array<array-key, RspamdSymbol>|null $symbols a mail's decoded symbols */
	// a mail without an action (none in its metadata) renders as clean
	public static function get_row_class(?string $action, ?array $symbols = null): string {
		if ($symbols !== null && $symbols !== []) {
			// green only if the whitelist won; a forced reject/discard keeps its colour
			if (!in_array($action, ['reject', 'discard'], true) && Helper::checkForWhitelist($symbols)) {
				return 'whitelist';
			}
			if (Helper::checkForBlacklist($symbols)) {
				return 'blacklist';
			}
			/*
			if (self::checkForMap($symbols)) {
				return 'rqwatch_map';
			}
			*/
		}

		// what empty() meant: null, '' and '0' are no action
		if ($action !== null && $action !== '' && $action !== '0') {
			switch ($action) {
				case 'no action':
					return "clean";
				case 'add header':
					return "add_header";
				case 'rewrite subject':
					return "subject";
				case 'greylist':
				case 'soft reject':
					return "greylist";
				case 'reject':
					return "reject";
				case 'discard':
					return "discard";
				default:
					return "clean";
			}
		}
		return "clean";
	}

	/** @param array<array-key, NamedSymbol> $symbols */
	public static function checkForMap(array $symbols): bool {
		foreach ($symbols as $symbol) {
			$name = $symbol['name'];
			if (!Helper::isFuzzySymbol($name)
				&& (Helper::symbolMatches($name, 'local_symbol_patterns')
					|| isset(MapService::mappedSymbolSet()[$name]))) {
				return true;
			}
		}
		return false;
	}
}
