<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Activity\Controller;

use OCA\Activity\CurrentUser;
use OCA\Activity\UserSettings;
use OCP\Activity\IManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\ISecureRandom;

class SettingsController extends Controller {

	protected string $user;

	public function __construct(
		string $appName,
		IRequest $request,
		protected ISecureRandom $random,
		protected IURLGenerator $urlGenerator,
		protected IManager $manager,
		protected UserSettings $userSettings,
		protected IL10N $l10n,
		CurrentUser $currentUser,
		private readonly IAppConfig $appConfig,
		private readonly IUserConfig $userConfig,
		private readonly IEventDispatcher $eventDispatcher,
	) {
		parent::__construct($appName, $request);
		$this->user = (string)$currentUser->getUID();
	}

	/**
	 * @NoAdminRequired
	 *
	 * @param int $notify_setting_batchtime
	 * @param bool $notify_setting_self
	 * @param bool $notify_setting_selfemail
	 * @param bool $activity_digest
	 * @return DataResponse
	 */
	public function personal(
		$notify_setting_batchtime = UserSettings::EMAIL_SEND_HOURLY,
		$notify_setting_self = false,
		$notify_setting_selfemail = false,
		$activity_digest = false,
	) {
		$settings = $this->manager->getSettings();
		foreach ($settings as $setting) {
			$this->userConfig->setValueString(
				$this->user, 'activity',
				'notify_notification_' . $setting->getIdentifier(),
				(string)(int)$this->request->getParam($setting->getIdentifier() . '_notification', false)
			);

			if ($setting->canChangeMail()) {
				$this->userConfig->setValueString(
					$this->user, 'activity',
					'notify_email_' . $setting->getIdentifier(),
					(string)(int)$this->request->getParam($setting->getIdentifier() . '_email', false)
				);
			}
		}

		$email_batch_time = 3600;
		if ($notify_setting_batchtime === UserSettings::EMAIL_SEND_DAILY) {
			$email_batch_time = 3600 * 24;
		} elseif ($notify_setting_batchtime === UserSettings::EMAIL_SEND_WEEKLY) {
			$email_batch_time = 3600 * 24 * 7;
		} elseif ($notify_setting_batchtime === UserSettings::EMAIL_SEND_ASAP) {
			$email_batch_time = 0;
		}

		$this->userConfig->setValueString(
			$this->user, 'activity',
			'notify_setting_batchtime',
			(string)$email_batch_time
		);
		$this->userConfig->setValueString(
			$this->user, 'activity',
			'notify_setting_self',
			(string)(int)$notify_setting_self
		);
		$this->userConfig->setValueString(
			$this->user, 'activity',
			'notify_setting_selfemail',
			(string)(int)$notify_setting_selfemail
		);
		$this->userConfig->setValueString(
			$this->user, 'activity',
			'notify_setting_activity_digest',
			(string)(int)$activity_digest
		);

		return new DataResponse([
			'data' => [
				'message' => $this->l10n->t('Your settings have been updated.'),
			],
		]);
	}

	/**
	 * @param int $notify_setting_batchtime
	 * @param bool $notify_setting_self
	 * @param bool $notify_setting_selfemail
	 * @return DataResponse
	 */
	public function admin(
		$notify_setting_batchtime = UserSettings::EMAIL_SEND_HOURLY,
		$notify_setting_self = false,
		$notify_setting_selfemail = false) {
		$settings = $this->manager->getSettings();
		foreach ($settings as $setting) {
			$this->appConfig->setValueString(
				'activity',
				'notify_notification_' . $setting->getIdentifier(),
				(string)(int)$this->request->getParam($setting->getIdentifier() . '_notification', false)
			);

			if ($setting->canChangeMail()) {
				$this->appConfig->setValueString(
					'activity',
					'notify_email_' . $setting->getIdentifier(),
					(string)(int)$this->request->getParam($setting->getIdentifier() . '_email', false)
				);
			}
		}

		$email_batch_time = 3600;
		if ($notify_setting_batchtime === UserSettings::EMAIL_SEND_DAILY) {
			$email_batch_time = 3600 * 24;
		} elseif ($notify_setting_batchtime === UserSettings::EMAIL_SEND_WEEKLY) {
			$email_batch_time = 3600 * 24 * 7;
		} elseif ($notify_setting_batchtime === UserSettings::EMAIL_SEND_ASAP) {
			$email_batch_time = 0;
		}

		$this->appConfig->setValueString(
			'activity',
			'notify_setting_batchtime',
			(string)$email_batch_time
		);
		$this->appConfig->setValueString(
			'activity',
			'notify_setting_self',
			(string)(int)$notify_setting_self
		);
		$this->appConfig->setValueString(
			'activity',
			'notify_setting_selfemail',
			(string)(int)$notify_setting_selfemail
		);

		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Default activity settings were updated by %s, email batch time: %s seconds',
			[
				'user' => $this->user,
				'batchTime' => $email_batch_time,
			],
			false,
			'activity.admin_settings.updated',
		));

		return new DataResponse([
			'data' => [
				'message' => $this->l10n->t('Settings have been updated.'),
			],
		]);
	}

	/**
	 * @NoAdminRequired
	 *
	 * @param bool $enable true if the feed is enabled
	 * @return DataResponse
	 */
	public function feed(bool $enable) {
		$token = $tokenUrl = '';

		if ($enable === true) {
			$conflicts = true;

			// Check for collisions
			while (!empty($conflicts)) {
				$token = $this->random->generate(30, ISecureRandom::CHAR_UPPER . ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_DIGITS);
				$conflicts = iterator_to_array($this->userConfig->searchUsersByValueString('activity', 'rsstoken', $token));
			}

			$tokenUrl = $this->urlGenerator->linkToRouteAbsolute('activity.Feed.show', ['token' => $token]);
		}

		$this->userConfig->setValueString($this->user, 'activity', 'rsstoken', $token);

		return new DataResponse([
			'data' => [
				'message' => $this->l10n->t('Your settings have been updated.'),
				'rsslink' => trim($tokenUrl),
			],
		]);
	}
}
