<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Activity\Tests\Controller;

use OCA\Activity\Controller\SettingsController;
use OCA\Activity\CurrentUser;
use OCA\Activity\Tests\TestCase;
use OCA\Activity\UserSettings;
use OCP\Activity\IManager;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;

class SettingsControllerTest extends TestCase {
	private IAppConfig&MockObject $appConfig;
	private IEventDispatcher&MockObject $eventDispatcher;
	private SettingsController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$manager = $this->createMock(IManager::class);
		$manager->method('getSettings')->willReturn([]);
		$currentUser = $this->createMock(CurrentUser::class);
		$currentUser->method('getUID')->willReturn('admin');

		$this->controller = new SettingsController(
			'activity',
			$this->createMock(IRequest::class),
			$this->createMock(ISecureRandom::class),
			$this->createMock(IURLGenerator::class),
			$manager,
			$this->createMock(UserSettings::class),
			$this->createMock(IL10N::class),
			$currentUser,
			$this->appConfig,
			$this->createMock(IUserConfig::class),
			$this->eventDispatcher,
		);
	}

	public function testAdminDispatchesAuditEvent(): void {
		$this->appConfig->expects($this->exactly(3))
			->method('setValueString');
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(function (CriticalActionPerformedEvent $event): bool {
				$this->assertSame('Default activity settings were updated by %s, email batch time: %s seconds', $event->getLogMessage());
				$this->assertSame(['user' => 'admin', 'batchTime' => 86400], $event->getParameters());
				$this->assertSame('activity.admin_settings.updated', $event->getOperation());
				return true;
			}));

		$this->controller->admin(UserSettings::EMAIL_SEND_DAILY);
	}
}
