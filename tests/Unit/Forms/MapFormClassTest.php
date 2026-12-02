<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 MapForms::getFormClass(), the form a map's entries are added and edited
 with. Every built-in map's is pinned, for an admin and for a user: a
 two-field map with RCPT To as its second field gets the user's form (the
 user's own addresses only), an admin's the admin's; a one-field map has
 one form. A custom map is edited with MapWithCustomFieldForm, whatever
 its field. Fields no form is listed for are an error naming them. The
 built-in maps are read without a query.
*/

namespace Tests\Unit\Forms;

use App\Forms\MapForms;
use App\Forms\MapIpForm;
use App\Forms\MapMailFromForm;
use App\Forms\MapMailFromRcptToForm;
use App\Forms\MapMailFromRcptToUserForm;
use App\Forms\MapMimeFromForm;
use App\Forms\MapMimeFromRcptToForm;
use App\Forms\MapMimeFromRcptToUserForm;
use App\Forms\MapWithCustomFieldForm;
use App\Inventory\MapInventory;
use RuntimeException;
use Tests\Unit\UnitTestCase;

final class MapFormClassTest extends UnitTestCase
{
	// map => an admin's form, a user's
	public function testBuiltInMaps(): void {
		$forms = [];
		foreach (MapInventory::getMapConfigs(null, false) as $name => $config) {
			$forms[$name] = [MapForms::getFormClass($config, 'admin'), MapForms::getFormClass($config, 'user')];
		}
		$this->assertSame([
			'mail_from_rcpt_to_whitelist' => [MapMailFromRcptToForm::class, MapMailFromRcptToUserForm::class],
			'mail_from_rcpt_to_blacklist' => [MapMailFromRcptToForm::class, MapMailFromRcptToUserForm::class],
			'mime_from_rcpt_to_whitelist' => [MapMimeFromRcptToForm::class, MapMimeFromRcptToUserForm::class],
			'mime_from_rcpt_to_blacklist' => [MapMimeFromRcptToForm::class, MapMimeFromRcptToUserForm::class],
			'mail_from_whitelist' => [MapMailFromForm::class, MapMailFromForm::class],
			'mail_from_blacklist' => [MapMailFromForm::class, MapMailFromForm::class],
			'mime_from_whitelist' => [MapMimeFromForm::class, MapMimeFromForm::class],
			'mime_from_blacklist' => [MapMimeFromForm::class, MapMimeFromForm::class],
			'ip_whitelist' => [MapIpForm::class, MapIpForm::class],
			'ip_blacklist' => [MapIpForm::class, MapIpForm::class],
		], $forms);
	}

	// its field is the map's own, not one of the built-in ones: a built-in field's name changes nothing
	public function testCustomMap(): void {
		foreach (['url', 'ip'] as $field) {
			$config = ['model' => 'MapCustom', 'description' => 'Phishing', 'fields' => [$field], 'access' => ['admin']];
			$this->assertSame(MapWithCustomFieldForm::class, MapForms::getFormClass($config, 'admin'), $field);
			$this->assertSame(MapWithCustomFieldForm::class, MapForms::getFormClass($config, 'user'), $field);
		}
	}

	public function testFieldsWithoutAForm(): void {
		$config = ['model' => 'MapCombined', 'description' => 'New', 'fields' => ['ip', 'rcpt_to'], 'access' => ['admin']];
		$this->expectExceptionObject(new RuntimeException("No map form for the fields 'ip,rcpt_to'"));
		MapForms::getFormClass($config, 'admin');
	}
}
