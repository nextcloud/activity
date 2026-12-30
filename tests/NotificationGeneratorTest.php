<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Activity\Tests;

use OCA\Activity\Data;
use OCA\Activity\NotificationGenerator;
use OCA\Activity\UserSettings;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IManager as ActivityManager;
use OCP\Activity\IProvider;
use OCP\IL10N;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\IManager as NotificationManager;
use OCP\Notification\INotification;
use OCP\Notification\InvalidValueException;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

class NotificationGeneratorTest extends TestCase {
	protected Data&MockObject $data;
	protected ActivityManager&MockObject $activityManager;
	protected LoggerInterface&MockObject $logger;
	protected NotificationManager&MockObject $notificationManager;
	protected NotificationGenerator $generator;

	protected function setUp(): void {
		parent::setUp();

		$this->data = $this->createMock(Data::class);
		$this->activityManager = $this->createMock(ActivityManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->notificationManager = $this->createMock(NotificationManager::class);

		$this->generator = new NotificationGenerator(
			$this->data,
			$this->activityManager,
			$this->notificationManager,
			$this->createMock(UserSettings::class),
			$this->createMock(IL10N::class),
			$this->logger,
		);
	}

	public function testCurrentUserIsResetWhenAProviderThrows(): void {
		$notification = $this->createMock(INotification::class);
		$notification->method('getObjectType')->willReturn('activity_notification');
		$notification->method('getObjectId')->willReturn('42');
		$notification->method('getUser')->willReturn('affected');

		$event = $this->createMock(IEvent::class);
		$event->method('getAffectedUser')->willReturn('affected');
		$this->data->method('getById')->willReturn($event);

		$provider = $this->createMock(IProvider::class);
		$provider->method('parse')
			->willThrowException(new \RuntimeException('provider exploded'));
		$this->activityManager->method('getProviders')
			->willReturn([$provider]);

		$seenUsers = [];
		$this->activityManager->method('setCurrentUserId')
			->willReturnCallback(static function (?string $uid) use (&$seenUsers): void {
				$seenUsers[] = $uid;
			});

		try {
			$this->generator->prepare($notification, 'en');
			$this->fail('Expected the provider exception to propagate');
		} catch (\RuntimeException) {
		}

		// The identity must not survive an exploding provider
		$this->assertSame(['affected', null], $seenUsers);
	}

	private function prepareWithProvider(IEvent&MockObject $event, IProvider&MockObject $provider): INotification {
		$notification = $this->createMock(INotification::class);
		$notification->method('getObjectType')->willReturn('activity_notification');
		$notification->method('getObjectId')->willReturn('42');
		$notification->method('getUser')->willReturn('affected');

		$event->method('getAffectedUser')->willReturn('affected');
		$this->data->method('getById')->willReturn($event);
		$this->activityManager->method('getProviders')->willReturn([$provider]);

		return $this->generator->prepare($notification, 'en');
	}

	public function testUnformattedEventIsDroppedWithoutError(): void {
		$event = $this->createMock(IEvent::class);
		$event->method('getParsedSubject')->willReturn('');
		$event->method('getRichSubject')->willReturn('');

		// e.g. Deck when the user can no longer see the card
		$provider = $this->createMock(IProvider::class);
		$provider->expects($this->once())->method('parse')
			->willThrowException(new UnknownActivityException());

		$this->logger->expects($this->never())->method('error');
		$this->logger->expects($this->once())->method('debug');
		$this->notificationManager->expects($this->never())->method('createNotification');

		$this->expectException(AlreadyProcessedException::class);
		$this->prepareWithProvider($event, $provider);
	}

	public function testFormattedEventIsDisplayed(): void {
		$event = $this->createMock(IEvent::class);
		$event->method('getRichSubject')->willReturn('{user} did it');
		$event->method('getRichSubjectParameters')->willReturn(['user' => ['type' => 'user', 'id' => 'a', 'name' => 'A']]);
		$event->method('getParsedSubject')->willReturn('A did it');
		$event->method('getRichMessage')->willReturn('{file}');
		$event->method('getRichMessageParameters')->willReturn(['file' => ['type' => 'file', 'id' => '1', 'name' => 'f']]);

		$provider = $this->createMock(IProvider::class);
		$provider->method('parse')->willReturnArgument(1);

		$display = $this->createMock(INotification::class);
		$display->expects($this->once())->method('setRichSubject')
			->with('{user} did it', ['user' => ['type' => 'user', 'id' => 'a', 'name' => 'A']]);
		$display->expects($this->once())->method('setRichMessage')
			->with('{file}', ['file' => ['type' => 'file', 'id' => '1', 'name' => 'f']]);
		$display->expects($this->once())->method('setParsedSubject')->with('A did it');
		$this->notificationManager->method('createNotification')->willReturn($display);

		$this->assertSame($display, $this->prepareWithProvider($event, $provider));
	}

	public function testEventWithParsedSubjectOnlyIsDisplayed(): void {
		$event = $this->createMock(IEvent::class);
		$event->method('getParsedSubject')->willReturn('Parsed subject');
		$event->method('getRichSubject')->willReturn('');

		$provider = $this->createMock(IProvider::class);
		$provider->method('parse')->willReturnArgument(1);

		$display = $this->createMock(INotification::class);
		$display->expects($this->never())->method('setRichSubject');
		$display->expects($this->once())->method('setParsedSubject')->with('Parsed subject');
		$this->notificationManager->method('createNotification')->willReturn($display);

		$this->logger->expects($this->never())->method('debug');
		$this->logger->expects($this->never())->method('error');

		$this->assertSame($display, $this->prepareWithProvider($event, $provider));
	}

	public function testInvalidRichSubjectIsLoggedAsError(): void {
		// Event::setRichSubject() stores the subject, then fails to parse it
		$event = $this->createMock(IEvent::class);
		$event->method('getParsedSubject')->willReturn('');
		$event->method('getRichSubject')->willReturn('{file}');
		$event->method('getRichSubjectParameters')->willReturn(['file' => ['type' => 'file', 'id' => '1']]);

		$provider = $this->createMock(IProvider::class);
		$provider->method('parse')->willReturnArgument(1);

		$display = $this->createMock(INotification::class);
		$display->method('setRichSubject')
			->willThrowException(new InvalidValueException('richSubjectParameters'));
		$this->notificationManager->method('createNotification')->willReturn($display);

		$this->logger->expects($this->once())->method('error');

		$this->expectException(AlreadyProcessedException::class);
		$this->prepareWithProvider($event, $provider);
	}
}
