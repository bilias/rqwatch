<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2025 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Inventory;

use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;

use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

use App\Forms\MapWithTwoFieldsForm;
use App\Forms\MapMailFromRcptToForm;
use App\Forms\MapMimeFromRcptToForm;
use App\Forms\MapMailFromRcptToUserForm;
use App\Forms\MapMimeFromRcptToUserForm;
use App\Forms\MapMailFromForm;
use App\Forms\MapMimeFromForm;
use App\Forms\MapIpForm;
//use App\Forms\MapUrlForm;
//use App\Forms\MapEmailForm;
use App\Forms\MapWithCustomFieldForm;
use App\Forms\MapWithOneFieldForm;

use App\Configuration\AppConfig;
use App\Core\App;
use App\Models\CustomMapConfig;
use App\Utils\Helper;

use Illuminate\Database\Eloquent\Collection;

use Exception;
use RuntimeException;
use Symfony\Component\Form\FormTypeInterface;

/**
 * @phpstan-type MapForm class-string<MapWithOneFieldForm>|class-string<MapWithTwoFieldsForm>|class-string<MapWithCustomFieldForm>
 * @phpstan-type MapConfig array{model: 'MapCombined'|'MapCustom', description: string, fields: non-empty-list<non-empty-string>, map_form: MapForm, access: list<string>}
 * @phpstan-type FieldDefinition array{description: string, type: class-string<FormTypeInterface<mixed>>, field_options: array<string, mixed>}
 */
final class MapInventory
{
	private const array USER_FORM_OVERRIDES = [
		MapMailFromRcptToForm::class => MapMailFromRcptToUserForm::class,
		MapMimeFromRcptToForm::class => MapMimeFromRcptToUserForm::class,
	];

	/**
	 * @param class-string<MapWithTwoFieldsForm> $adminFormClass
	 * @return class-string<MapWithTwoFieldsForm>
	 */
	private static function getUserOverrideFormClass(string $adminFormClass): string {
		return self::USER_FORM_OVERRIDES[$adminFormClass] ?? $adminFormClass;
	}

	/**
	 * Every map config, built-in or custom from the DB, as callers rely on
	 * it: a known model, a description, a non-empty list of field names, one
	 * of the map form classes and a list of roles. Returns what it checked.
	 * @param array<string, array<string, mixed>> $configs
	 * @return array<string, MapConfig>
	 */
	private static function checkMapConfigs(array $configs): array {
		$checked = [];
		foreach ($configs as $key => $config) {
			/** @var mixed $model */
			$model = self::required($config, 'model', $key);
			if ($model !== 'MapCombined' && $model !== 'MapCustom') {
				throw new RuntimeException("Unknown model in map config '$key'");
			}

			/** @var mixed $description */
			$description = self::required($config, 'description', $key);
			if (!is_string($description)) {
				throw new RuntimeException("Map config '$key' needs a text description");
			}

			/** @var mixed $fields */
			$fields = self::required($config, 'fields', $key);
			if (!is_array($fields) || $fields === [] || !array_is_list($fields)) {
				throw new RuntimeException("Map config '$key' needs a non-empty list of fields");
			}
			$names = [];
			/** @var mixed $name */
			foreach ($fields as $name) {
				if (!is_string($name) || $name === '') {
					throw new RuntimeException("Map config '$key' has an invalid field name");
				}
				$names[] = $name;
			}

			/** @var mixed $form */
			$form = self::required($config, 'map_form', $key);
			if (!is_string($form) || !(is_a($form, MapWithOneFieldForm::class, true)
				|| is_a($form, MapWithTwoFieldsForm::class, true)
				|| is_a($form, MapWithCustomFieldForm::class, true))) {
				throw new RuntimeException("Map config '$key' has an unknown map_form");
			}

			/** @var mixed $access */
			$access = self::required($config, 'access', $key);
			if (!is_array($access) || !array_is_list($access)) {
				throw new RuntimeException("Map config '$key' needs a list of roles");
			}
			$roles = [];
			/** @var mixed $role */
			foreach ($access as $role) {
				if (!is_string($role)) {
					throw new RuntimeException("Map config '$key' has an invalid role");
				}
				$roles[] = $role;
			}

			$checked[$key] = [
				'model' => $model,
				'description' => $description,
				'fields' => $names,
				'map_form' => $form,
				'access' => $roles,
			];
		}
		return $checked;
	}

	/**
	 * A required key of map config $key: missing or null is an error
	 * @param array<string, mixed> $config
	 */
	private static function required(array $config, string $field, string $key): mixed {
		if (!array_key_exists($field, $config) || $config[$field] === null) {
			throw new RuntimeException("Missing or null required field '$field' in map config '$key'");
		}
		return $config[$field];
	}

	/** @return Collection<int, CustomMapConfig> */
	public static function getCustomMapConfigs(): Collection {
		$query = CustomMapConfig::select(CustomMapConfig::SELECT_FIELDS)
								  ->orderBy('map_name', 'ASC')
								  ->orderBy('updated_at', 'DESC');

		try {
			$maps = $query
				->get();
		} catch (Exception $e) {
			App::fileLogger()->error("Query error: " . $e->getMessage() . PHP_EOL);
			Helper::failRequest("Query error");
		}

		return $maps;
	}

	// also need to create child form class in app/Forms
	// and add the Form use at top
	// $withCustom = false: the built-in maps only, without a query
	/** @return ($map is null ? array<string, MapConfig> : MapConfig|null) all configs by map name, or one map's config */
	public static function getMapConfigs(?string $map = null, bool $withCustom = true): ?array {
		$configs = [
			'mail_from_rcpt_to_whitelist' => [
				'model' => 'MapCombined',
				'description' => 'Mail From/RCPT_TO Whitelist',
				'fields' => ['mail_from', 'rcpt_to'],
				'map_form' => MapMailFromRcptToForm::class,
				//'api_handler' => \handleMailFromRcptToWhitelist::class,
				'access' => ['admin', 'user'],
			],
			'mail_from_rcpt_to_blacklist' => [
				'model' => 'MapCombined',
				'description' => 'Mail From/RCPT_TO Blacklist',
				'fields' => ['mail_from', 'rcpt_to'],
				'map_form' => MapMailFromRcptToForm::class,
				'access' => ['admin', 'user'],
			],
			'mime_from_rcpt_to_whitelist' => [
				'model' => 'MapCombined',
				'description' => 'MIME From/RCPT_TO Whitelist',
				'fields' => ['mime_from', 'rcpt_to'],
				'map_form' => MapMimeFromRcptToForm::class,
				'access' => ['admin', 'user'],
			],
			'mime_from_rcpt_to_blacklist' => [
				'model' => 'MapCombined',
				'description' => 'MIME From/RCPT_TO Blacklist',
				'fields' => ['mime_from', 'rcpt_to'],
				'map_form' => MapMimeFromRcptToForm::class,
				'access' => ['admin', 'user'],
			],
			'mail_from_whitelist' => [
				'model' => 'MapCombined',
				'description' => 'Mail From Whitelist',
				'fields' => ['mail_from'],
				'map_form' => MapMailFromForm::class,
				//'api_handler' => \handleMailFromWhitelist::class,
				'access' => ['admin'],
			],
			'mail_from_blacklist' => [
				'model' => 'MapCombined',
				'description' => 'Mail From Blacklist',
				'fields' => ['mail_from'],
				'map_form' => MapMailFromForm::class,
				'access' => ['admin'],
			],
			'mime_from_whitelist' => [
				'model' => 'MapCombined',
				'description' => 'MIME From Whitelist',
				'fields' => ['mime_from'],
				'map_form' => MapMimeFromForm::class,
				'access' => ['admin'],
			],
			'mime_from_blacklist' => [
				'model' => 'MapCombined',
				'description' => 'MIME From Blacklist',
				'fields' => ['mime_from'],
				'map_form' => MapMimeFromForm::class,
				'access' => ['admin'],
			],
			/* deprecated, moved to custom maps
			'from_whitelist' => [
				'model' => 'MapCombined',
				'description' => 'Mail/MIME From Whitelist',
				'fields' => ['mail_from'],
				'map_form' => MapMailFromForm::class,
				//'api_handler' => \handleMailFromWhitelist::class,
				'access' => ['admin'],
			],
			'from_blacklist' => [
				'model' => 'MapCombined',
				'description' => 'Mail/MIME From Blacklist',
				'fields' => ['mail_from'],
				'map_form' => MapMailFromForm::class,
				'access' => ['admin'],
			],
			*/
			'ip_whitelist' => [
				'model' => 'MapCombined',
				'description' => 'IP Whitelist',
				'fields' => ['ip'],
				'map_form' => MapIpForm::class,
				'access' => ['admin'],
			],
			'ip_blacklist' => [
				'model' => 'MapCombined',
				'description' => 'IP Blacklist',
				'fields' => ['ip'],
				'map_form' => MapIpForm::class,
				'access' => ['admin'],
			],
			// Add more local maps here...
		];

		// add custom map configs from db in config
		$custom_map_configs = $withCustom ? self::getCustomMapConfigs() : null;

		// we have custom maps
		if ($custom_map_configs !== null && $custom_map_configs->count() > 0) {
			$custom_configs = array();
			foreach ($custom_map_configs as $cmf) {
				// PHP keys a name of digits only by an int, which array_merge() renumbers
				if (ctype_digit($cmf->map_name)) {
					throw new RuntimeException("Custom map '{$cmf->map_name}' has a name of digits only, which cannot be used: rename it in "
						. AppConfig::CUSTOM_MAP_CONFIG_TABLE);
				}
				$custom_configs[$cmf->map_name]['model'] = 'MapCustom';
				$custom_configs[$cmf->map_name]['description'] = $cmf->map_description;
				$custom_configs[$cmf->map_name]['fields'] = [$cmf->field_name];
				$custom_configs[$cmf->map_name]['map_form'] = MapWithCustomFieldForm::class;
				$custom_configs[$cmf->map_name]['access'] = ['admin'];
			}
			$configs = array_merge($configs, $custom_configs);
		}

		$configs = self::checkMapConfigs($configs);

		if ($map !== null) {
			if (array_key_exists($map, $configs)) {
				return $configs[$map];
			} else {
				return null;
			}
		}
		// no map given, return all map configs
		return $configs;
	}

	// Reusable field definitions
	// one field's definition; an unknown field is a bug in the map or form config
	/** @return FieldDefinition */
	public static function fieldDefinition(string $field): array {
		return self::getFieldDefinitions()[$field] ?? throw new RuntimeException("Unknown map field '{$field}'");
	}

	/** @return array<string, FieldDefinition> all definitions by field */
	public static function getFieldDefinitions(): array {
		$definitions = [
			'mail_from' => [
				'description' => 'Mail From',
				'type' => EmailType::class,
				'field_options' => [
					'label' => 'Mail From:',
					'required' => true,
					'attr' => ['class' => 'uniform-input'],
					'constraints' => [
						new NotBlank(),
						new Email(),
					],
				],
			],
			'mime_from' => [
				'description' => 'MIME From',
				'type' => EmailType::class,
				'field_options' => [
					'label' => 'MIME From:',
					'required' => true,
					'attr' => ['class' => 'uniform-input'],
					'constraints' => [
						new NotBlank(),
						new Email(),
					],
				],
			],
			'rcpt_to' => [
				'description' => 'RCPT To',
				'type' => EmailType::class,
				'field_options' => [
					'label' => 'RCPT To:',
					'required' => true,
					'attr' => ['class' => 'uniform-input'],
					'constraints' => [
						new NotBlank(),
						new Email(),
					],
				],
			],
			'ip' => [
				'description' => 'IP Address',
				'type' => TextType::class,
				'field_options' => [
					'label' => 'IP Address:',
					'required' => true,
					'attr' => ['class' => 'uniform-input'],
					'constraints' => [
						new NotBlank(),
						new Callback([self::class, 'validateIpOrCidr']),
					],
				],
			],
			'url' => [
				'description' => 'URL',
				'type' => TextType::class,
				'field_options' => [
					'label' => 'URL:',
					'required' => true,
					'attr' => ['class' => 'uniform-input'],
					'constraints' => [
						new NotBlank(),
					],
				],
			],
			'email' => [
				'description' => 'Email',
				'type' => TextType::class,
				'field_options' => [
					'label' => 'Email:',
					'required' => true,
					'attr' => ['class' => 'uniform-input'],
					'constraints' => [
						new NotBlank(),
						new Email(),
					],
				],
			],
			'custom' => [
				'description' => 'Custom Field', // overridden in custom_map_config/MapWithCustomFieldForm
				'type' => TextareaType::class,
				'field_options' => [
					'label' => 'Custom Field:',   // overridden in custom_map_config/MapWithCustomFieldForm
					'required' => true,
					'attr' => [
						'class' => 'uniform-input map-entries-input',
						'rows' => 5,
					],
					'constraints' => [
						new NotBlank(),
					],
					'help' => "One entry per line\nLines starting with # are inserted as disabled entries",
				],
			],
			// Add more fields here...
		];

		return $definitions;
	}

	/** @return ($map is null ? array<string, MapConfig> : MapConfig|null) the role's configs by map name, or one map's config (null if not available) */
	public static function getAvailableMapConfigs(
		string $role = 'admin',
		?string $map = null
	): ?array {

		// local map configs
		$configs = self::getMapConfigs();

		// map exists in config
		if ($map !== null) {
			if (!array_key_exists($map, $configs)) {
				return null;
			}

			// check role 'access' in map config
			$config = $configs[$map];
			$isUser = $role === 'user';
			if (in_array($role, $config['access'], true)) {

				// check for override form class for user forms
				if (
					$isUser &&
					in_array('user', $config['access'], true) &&
					is_a($config['map_form'], MapWithTwoFieldsForm::class, true) &&
					isset($config['fields'][1]) &&
					$config['fields'][1] === 'rcpt_to'
					) {
						// override the form class and apply user form
						$config['map_form'] = self::getUserOverrideFormClass($config['map_form']);
					}

				return $config;
			}

			return null; // Not accessible for this role
		}

		// No specific map requested — filter all
		return array_filter($configs, function ($config) use ($role) {
			return in_array($role, $config['access'], true);
		});
	}

	/**
	 * @param array<string, MapConfig> $configs
	 * @return list<string> map names
	 */
	public static function getMapsByModel(string $model, array $configs): array {
		if (!$model) {
			return [];
		}

		$maps = [];
		foreach ($configs as $key => $config) {
			if ($config['model'] === $model) {
				$maps[] = $key;
			}
		}
		return $maps;
	}

	// map names of one model that the given role may manage
	/** @return list<string> map names */
	public static function getRoleMapsByModel(string $model, string $role): array {
		return self::getMapsByModel($model, self::getAvailableMapConfigs($role));
	}

	// canonical text form of an IP or CIDR network; anything unparseable is returned unchanged
	public static function canonicalIpOrCidr(string $value): string {
		/**
		 * explode() returns at least one string; only the second element is padding
		 * @var string $ip
		 * @var string|null $prefix
		 */
		[$ip, $prefix] = array_pad(explode('/', $value, 2), 2, null);
		if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
			return $value;
		}

		$packed = inet_pton($ip);
		$ip = $packed === false ? false : inet_ntop($packed);
		if ($ip === false) {
			return $value;
		}
		return $prefix === null ? $ip : "{$ip}/{$prefix}";
	}

	/*
	 'url' map entries with an IP host in rspamd's form, so they match what rspamd reports.
	 A host entry: canonical, no brackets ([::ffff:d93c:ed72] is ::ffff:217.60.237.114,
	 [192.0.2.1] is 192.0.2.1). A full URL (filter = "full"): rspamd rewrites an IP host in
	 the URL too, so http://[::ffff:d93c:ed72]/x is http://[::ffff:217.60.237.114]/x, an
	 IPv4 one without its brackets. Other lines unchanged.
	*/
	public static function canonicalUrlHostEntries(string $text): string {
		$lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
		return implode("\n", array_map(self::canonicalUrlHostEntry(...), $lines));
	}

	private static function canonicalUrlHostEntry(string $line): string {
		// optional '#' (disabled entry), then one bare or [bracketed] address and nothing else
		if (preg_match('/^(\s*#?\s*)(?:\[([^\[\]\s]+)\]|([^\[\]\s]+))(\s*)$/D', $line, $m) === 1) {
			$canonical = self::canonicalIp($m[2] !== '' ? $m[2] : $m[3]);
			return $canonical === null ? $line : $m[1] . $canonical . $m[4];
		}

		// a full URL whose host is a [bracketed] address: scheme://[user@][host][:port][/path...] (RFC 3986: no brackets in user)
		if (preg_match('~^(\s*#?\s*[A-Za-z][A-Za-z0-9+.\-]*://(?:[^/?#@\[\]\s]*@)?)\[([^\[\]\s/]+)\]((?::\d*)?(?:[/?#]\S*)?\s*)$~D', $line, $m) === 1) {
			$canonical = self::canonicalIp($m[2]);
			if ($canonical !== null) {
				return $m[1] . (str_contains($canonical, ':') ? "[{$canonical}]" : $canonical) . $m[3];
			}
		}

		return $line;
	}

	// an IP address as inet_ntop() writes it, as rspamd does; null for anything else
	private static function canonicalIp(string $addr): ?string {
		$packed = filter_var($addr, FILTER_VALIDATE_IP) !== false ? inet_pton($addr) : false;
		$canonical = $packed === false ? false : inet_ntop($packed);
		return $canonical === false ? null : $canonical;
	}

	// IPv4/IPv6 address or network in CIDR notation, host bits clear
	public static function validateIpOrCidr(mixed $value, ExecutionContextInterface $context): void {
		if (!is_string($value) || $value === '') {
			return;
		}

		/**
		 * explode() returns at least one string; only the second element is padding
		 * @var string $ip
		 * @var string|null $prefix
		 */
		[$ip, $prefix] = array_pad(explode('/', $value, 2), 2, null);
		$bin = filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;

		if ($bin === false
			|| ($prefix !== null
				&& (!preg_match('/^(0|[1-9]\d{0,2})$/D', $prefix) || (int) $prefix > strlen($bin) * 8))
		) {
			$context->buildViolation('Invalid IP address or CIDR network.')->addViolation();
			return;
		}

		if ($prefix === null) {
			return;
		}

		$network = '';
		for ($i = 0, $n = strlen($bin); $i < $n; $i++) {
			$keep = max(0, min(8, (int) $prefix - $i * 8));
			$network .= chr(ord($bin[$i]) & (0xFF << (8 - $keep)) & 0xFF);
		}

		if ($network !== $bin) {
			$context->buildViolation('{{ value }} is not a network address; did you mean {{ network }}?')
				->setParameter('{{ value }}', $value)
				->setParameter('{{ network }}', (string) inet_ntop($network) . '/' . (int) $prefix)
				->addViolation();
		}
	}

}
