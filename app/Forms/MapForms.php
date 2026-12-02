<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Forms;

use App\Inventory\MapInventory;

use RuntimeException;

/*
 The form class a map's entries are added and edited with. A built-in
 map's follows from its fields; where there is a user's form of it (RCPT To
 only the user's own addresses), a user gets that one. Every custom map has
 MapWithCustomFieldForm.
*/
/**
 * @phpstan-import-type MapConfig from MapInventory
 * @phpstan-type MapForm class-string<MapWithOneFieldForm>|class-string<MapWithTwoFieldsForm>|class-string<MapWithCustomFieldForm>
 */
final class MapForms
{
	/** @var array<string, class-string<MapWithOneFieldForm>|class-string<MapWithTwoFieldsForm>> a built-in map's fields, comma-joined => its form */
	private const array BY_FIELDS = [
		'mail_from,rcpt_to' => MapMailFromRcptToForm::class,
		'mime_from,rcpt_to' => MapMimeFromRcptToForm::class,
		'mail_from' => MapMailFromForm::class,
		'mime_from' => MapMimeFromForm::class,
		'ip' => MapIpForm::class,
		//'url' => MapUrlForm::class,
		//'email' => MapEmailForm::class,
	];

	/** @var array<class-string, class-string<MapWithTwoFieldsForm>> a form => the user's form of it */
	private const array USER_FORMS = [
		MapMailFromRcptToForm::class => MapMailFromRcptToUserForm::class,
		MapMimeFromRcptToForm::class => MapMimeFromRcptToUserForm::class,
	];

	/**
	 * Every one has a static create(); fields without a form are a bug in
	 * the map config or in BY_FIELDS
	 * @param MapConfig $config
	 * @return MapForm
	 */
	public static function getFormClass(array $config, string $role): string {
		if ($config['model'] === 'MapCustom') {
			return MapWithCustomFieldForm::class;
		}

		$fields = implode(',', $config['fields']);
		$form = self::BY_FIELDS[$fields] ?? throw new RuntimeException("No map form for the fields '{$fields}'");

		if ($role === 'user') {
			return self::USER_FORMS[$form] ?? $form;
		}
		return $form;
	}
}
