<?php

/**
 * @copyright Copyright (c) 2016, ownCloud, Inc.
 *
 * @author Joas Schilling <coding@schilljs.com>
 *
 * @license AGPL-3.0
 *
 * This code is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License, version 3,
 * as published by the Free Software Foundation.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License, version 3,
 * along with this program.  If not, see <http://www.gnu.org/licenses/>
 *
 */

namespace OCA\Activity\Tests;

use OCA\Activity\UserSettings;
use OCP\Activity\ActivitySettings;
use OCP\Activity\Exceptions\SettingNotFoundException;
use OCP\Activity\IManager;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

class UserSettingsTest extends TestCase {
	protected UserSettings $userSettings;
	protected IManager&MockObject $activityManager;
	protected IAppConfig&MockObject $appConfig;
	protected IUserConfig&MockObject $userConfig;

	protected function setUp(): void {
		parent::setUp();
		$this->activityManager = $this->createMock(IManager::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->userSettings = new UserSettings($this->activityManager, $this->appConfig, $this->userConfig);
	}

	public static function getDefaultSettingData(): array {
		return [
			['email', 'type1', false],
			['setting', 'batchtime', 3600],
			['setting', 'not-exists', false],
		];
	}

	#[DataProvider('getDefaultSettingData')]
	public function testGetDefaultSetting(string $method, string $type, $expected): void {
		if ($method !== 'setting') {
			if ($type === 'not-exists') {
				$this->activityManager->expects($this->once())
					->method('getSettingById')
					->with($type)
					->willThrowException(new SettingNotFoundException($type));
			} else {
				$s = $this->createMock(ActivitySettings::class);
				$s->expects($method === 'email' ? $this->once() : $this->never())
					->method('isDefaultEnabledMail')
					->willReturn($expected);
				$this->activityManager->expects($this->once())
					->method('getSettingById')
					->with($type)
					->willReturn($s);
			}
		}
		$this->assertEquals($expected, self::invokePrivate($this->userSettings, 'getDefaultSetting', [$method, $type]));
	}

	private function mockConfigValues(array $appValues, array $userValues): void {
		$this->appConfig->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default = '') use ($appValues): string {
				return $appValues[$key] ?? $default;
			});
		$this->userConfig->method('getValuesByUsers')
			->willReturnCallback(static function (string $app, string $key, $typedAs = null, ?array $userIds = null) use ($userValues): array {
				$values = $userValues[$key] ?? [];
				if ($userIds === null) {
					return $values;
				}
				return array_intersect_key($values, array_flip($userIds));
			});
	}

	private function mockActivityType(bool $defaultEnabledMail): void {
		$setting = $this->createMock(ActivitySettings::class);
		$setting->method('isDefaultEnabledMail')->willReturn($defaultEnabledMail);
		$this->activityManager->method('getSettingById')
			->with('type1')
			->willReturn($setting);
	}

	public static function filterUsersByAdminDefaultData(): array {
		return [
			'admin enables a type disabled by default' => [true, false, ['user1' => 86400, 'user2' => 86400]],
			'admin disables a type enabled by default' => [false, true, []],
		];
	}

	#[DataProvider('filterUsersByAdminDefaultData')]
	public function testFilterUsersBySettingUsesAdminDefaults(bool $adminEnabled, bool $defaultEnabled, array $expected): void {
		$this->mockActivityType($defaultEnabled);
		$this->mockConfigValues([
			'notify_email_type1' => (string)(int)$adminEnabled,
			'notify_setting_batchtime' => '86400',
		], []);

		$this->assertSame($expected, $this->userSettings->filterUsersBySetting(['user1', 'user2'], 'email', 'type1'));
	}

	public function testFilterUsersBySettingFallsBackToAdminBatchTime(): void {
		$this->mockActivityType(false);
		$this->mockConfigValues([
			'notify_setting_batchtime' => '86400',
		], [
			'notify_email_type1' => [
				'user1' => '1',
				'user2' => '1',
				'user3' => '0',
			],
			'notify_setting_batchtime' => [
				'user2' => 0,
			],
		]);

		$this->assertSame([
			'user1' => 86400,
			'user2' => 0,
		], $this->userSettings->filterUsersBySetting(['user1', 'user2', 'user3'], 'email', 'type1'));
	}

	public function testFilterUsersBySettingUsesStoredBatchTimeForDefaultEnabledUsers(): void {
		$this->mockActivityType(false);
		$this->mockConfigValues([
			'notify_email_type1' => '1',
			'notify_setting_batchtime' => '86400',
		], [
			'notify_setting_batchtime' => [
				'user1' => 0,
			],
		]);

		$this->assertSame([
			'user1' => 0,
			'user2' => 86400,
		], $this->userSettings->filterUsersBySetting(['user1', 'user2'], 'email', 'type1'));
	}
}
