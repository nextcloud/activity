<?php

/**
 * @copyright Copyright (c) 2016, ownCloud, Inc.
 *
 * @author Joas Schilling <coding@schilljs.com>
 * @author Thomas Citharel <nextcloud@tcit.fr>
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

use OC\Files\Storage\Temporary;
use OCA\Activity\AppInfo\Application;
use OCA\Activity\Data;
use OCA\Activity\GroupHelper;
use OCA\Activity\UserSettings;
use OCP\Activity\ActivityResourceQuery;
use OCP\Activity\Exceptions\ActivityResourceTypeNotFoundException;
use OCP\Activity\Exceptions\FilterNotFoundException;
use OCP\Activity\IActivityResourceType;
use OCP\Activity\IManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\Server;
use OCP\Util;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;

/**
 * Class DataTest
 * @package OCA\Activity\Tests
 */
#[Group('DB')]
class DataTest extends TestCase {
	protected Data $data;
	protected IL10N $activityLanguage;
	protected IDBConnection $dbConnection;
	protected IManager $realActivityManager;
	protected NullLogger $logger;
	protected IConfig&MockObject $config;
	protected IRootFolder&MockObject $rootFolder;
	/** @var list<Temporary> */
	private array $storages = [];

	protected function tearDown(): void {
		foreach ($this->storages as $storage) {
			$storage->getCache()->clear();
		}
		$this->storages = [];
		parent::tearDown();
	}

	protected function setUp(): void {
		parent::setUp();

		$this->activityLanguage = Util::getL10N(Application::APP_ID, 'en');
		$this->dbConnection = Server::get(IDBConnection::class);
		$this->realActivityManager = Server::get(IManager::class);
		$this->logger = Server::get(NullLogger::class);

		$activityManager = $this->createMock(IManager::class);
		$this->config = $this->createMock(IConfig::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);

		$this->data = new Data(
			$activityManager,
			$this->dbConnection,
			$this->logger,
			$this->config,
			$this->rootFolder,
		);
	}

	public static function dataSend(): array {
		return [
			// Default case
			['author', 'affectedUser', 'author', 'affectedUser', true],
			// Public page / Incognito mode
			['', 'affectedUser', '', 'affectedUser', true],
			// No affected user => no activity
			['author', '', 'author', '', false],
			// No affected user and no author => no activity
			['', '', '', '', false],
		];
	}

	#[DataProvider('dataSend')]
	public function testSend(string $actionUser, string $affectedUser, string $expectedAuthor, string $expectedAffected, bool $expectedActivity): void {
		$this->deleteTestActivities();

		$event = $this->realActivityManager->generateEvent();
		$event->setApp('test')
			->setType('type')
			->setSubject('subject');

		if ($affectedUser !== '') {
			$event->setAffectedUser($affectedUser);
		}

		if ($actionUser !== '') {
			$event->setAuthor($actionUser);
		}

		$this->assertSame($expectedActivity, $this->data->send($event) !== 0);

		$qb = $this->dbConnection->getQueryBuilder();
		$query = $qb->select('user', 'affecteduser')
			->from('activity')
			->where($qb->expr()->eq('app', $qb->createNamedParameter('test')))
			->orderBy('activity_id', 'DESC');
		$result = $query->executeQuery();
		$row = $result->fetch();

		if ($expectedActivity) {
			$this->assertEquals(['user' => $expectedAuthor, 'affecteduser' => $expectedAffected], $row);
		} else {
			$this->assertFalse($row);
		}

		$this->deleteTestActivities();
	}

	#[DataProvider('dataSend')]
	public function testStoreMail(string $actionUser, string $affectedUser, string $expectedAuthor, string $expectedAffected, bool $expectedActivity): void {
		$this->deleteTestMails();

		$time = time();

		$event = $this->realActivityManager->generateEvent();
		$event->setApp('test')
			->setType('type')
			->setSubject('subject')
			->setTimestamp($time);

		if ($affectedUser !== '') {
			$event->setAffectedUser($affectedUser);
		}

		$this->assertSame($expectedActivity, $this->data->storeMail($event, $time + 10));

		$qb = $this->dbConnection->getQueryBuilder();
		$query = $qb->select('amq_latest_send', 'amq_affecteduser')
			->from('activity_mq')
			->where($qb->expr()->eq('amq_appid', $qb->createNamedParameter('test')))
			->orderBy('mail_id', 'DESC');
		$result = $query->executeQuery();
		$row = $result->fetch();

		if ($expectedActivity) {
			$this->assertEquals(['amq_latest_send' => $time + 10, 'amq_affecteduser' => $expectedAffected], $row);
		} else {
			$this->assertFalse($row);
		}

		$this->deleteTestMails();
	}

	public function testBulkSend(): void {
		$this->deleteTestActivities();

		$event = $this->realActivityManager->generateEvent();
		$event->setApp('test')
			->setType('type')
			->setAuthor('author')
			->setTimestamp(time())
			->setSubject('subject', ['param1'])
			->setMessage('message', ['msgParam1'])
			->setObject('files', 42, 'file.txt')
			->setLink('https://example.com');

		$affectedUsers = ['user1', 'user2', 'user3'];
		$activityIds = $this->data->bulkSend($event, $affectedUsers);

		$this->assertCount(3, $activityIds);
		// Values should be the affected user strings
		$this->assertEqualsCanonicalizing($affectedUsers, array_values($activityIds));
		// Keys should be positive integer IDs
		foreach (array_keys($activityIds) as $id) {
			$this->assertGreaterThan(0, $id);
		}

		// Verify rows in DB
		$qb = $this->dbConnection->getQueryBuilder();
		$query = $qb->select('user', 'affecteduser', 'app', 'subject', 'object_type', 'object_id')
			->from('activity')
			->where($qb->expr()->eq('app', $qb->createNamedParameter('test')))
			->orderBy('activity_id', 'ASC');
		$result = $query->executeQuery();
		$rows = $result->fetchAll();

		$this->assertCount(3, $rows);
		foreach ($rows as $i => $row) {
			$this->assertSame('author', $row['user']);
			$this->assertSame($affectedUsers[$i], $row['affecteduser']);
			$this->assertSame('test', $row['app']);
			$this->assertSame('subject', $row['subject']);
			$this->assertSame('files', $row['object_type']);
			$this->assertEquals(42, $row['object_id']);
		}

		$this->deleteTestActivities();
	}

	public function testBulkSendEmptyUsers(): void {
		$this->deleteTestActivities();

		$event = $this->realActivityManager->generateEvent();
		$event->setApp('test')
			->setType('type')
			->setAuthor('author')
			->setTimestamp(time())
			->setSubject('subject');

		$activityIds = $this->data->bulkSend($event, []);
		$this->assertEmpty($activityIds);

		$this->deleteTestActivities();
	}

	public function testCountDownloads(): void {
		$this->deleteTestActivities();
		$user = self::getUniqueID('testing');
		$objectId = 12345;
		$now = time();

		$insertRow = function (string $affectedUser, int $objectId, int $timestamp): void {
			$query = $this->dbConnection->getQueryBuilder();
			$query->insert('activity')
				->values([
					'app' => $query->createNamedParameter('files_sharing'),
					'type' => $query->createNamedParameter('public_links'),
					'affecteduser' => $query->createNamedParameter($affectedUser),
					'user' => $query->createNamedParameter(''),
					'timestamp' => $query->createNamedParameter($timestamp, IQueryBuilder::PARAM_INT),
					'subject' => $query->createNamedParameter('public_shared_file_downloaded'),
					'subjectparams' => $query->createNamedParameter('[]'),
					'message' => $query->createNamedParameter(''),
					'messageparams' => $query->createNamedParameter('[]'),
					'priority' => $query->createNamedParameter(30, IQueryBuilder::PARAM_INT),
					'object_type' => $query->createNamedParameter('files'),
					'object_id' => $query->createNamedParameter($objectId, IQueryBuilder::PARAM_INT),
				])
				->executeStatement();
		};

		// 3 downloads: 2 recent (within 30 days), 1 old
		$insertRow($user, $objectId, $now - 5 * 24 * 3600);
		$insertRow($user, $objectId, $now - 15 * 24 * 3600);
		$insertRow($user, $objectId, $now - 60 * 24 * 3600);
		// Download for a different file — should not be counted
		$insertRow($user, 99999, $now);
		// Download for a different user — should not be counted
		$insertRow('other_user', $objectId, $now);

		$this->assertSame(3, $this->data->countDownloads($user, $objectId));
		$this->assertSame(2, $this->data->countDownloads($user, $objectId, $now - 30 * 24 * 3600));
		$this->assertSame(0, $this->data->countDownloads($user, $objectId, $now + 1));

		$this->deleteTestActivities();
	}

	public function testDeleteAffectedUserActivities(): void {
		$this->deleteTestActivities();
		$user1 = self::getUniqueID('testing');
		$user2 = self::getUniqueID('testing');
		$this->insertActivityForAffectedUser($user1);
		$this->insertActivityForAffectedUser($user2);

		$this->assertEquals(1, $this->countActivitiesForAffectedUser($user1));
		$this->assertEquals(1, $this->countActivitiesForAffectedUser($user2));
		$this->data->deleteActivities([['affecteduser', $user1]]);
		$this->assertEquals(0, $this->countActivitiesForAffectedUser($user1));
		$this->assertEquals(1, $this->countActivitiesForAffectedUser($user2));
		$this->deleteTestActivities();
	}

	public static function dataExcludedAuthor(): array {
		return [
			// author+type match → blocked
			['alice', 'target', 'file_created', ['alice' => ['file_created']], false],
			// type mismatch → allowed
			['alice', 'target', 'file_created', ['alice' => ['file_deleted']], true],
			// different user → allowed
			['bob', 'target', 'file_created', ['alice' => ['file_created']], true],
			// empty config → allowed
			['alice', 'target', 'file_created', [], true],
			// non-array rule → allowed
			['alice', 'target', 'file_created', ['alice' => 'file_created'], true],
		];
	}

	#[DataProvider('dataExcludedAuthor')]
	public function testSendWithExcludedAuthor(string $author, string $affectedUser, string $type, array $excludedUsers, bool $expectedInsert): void {
		$this->deleteTestActivities();

		$this->config->method('getSystemValue')
			->with('activity_log_exclude_users', [])
			->willReturn($excludedUsers);

		$event = $this->realActivityManager->generateEvent();
		$event->setApp('test')
			->setType($type)
			->setAuthor($author)
			->setAffectedUser($affectedUser)
			->setSubject('subject');

		$result = $this->data->send($event);
		$this->assertSame($expectedInsert, $result !== 0);

		$qb = $this->dbConnection->getQueryBuilder();
		$row = $qb->select('user', 'affecteduser')
			->from('activity')
			->where($qb->expr()->eq('app', $qb->createNamedParameter('test')))
			->orderBy('activity_id', 'DESC')
			->executeQuery()
			->fetch();

		if ($expectedInsert) {
			$this->assertEquals(['user' => $author, 'affecteduser' => $affectedUser], $row);
		} else {
			$this->assertFalse($row);
		}

		$this->deleteTestActivities();
	}

	#[DataProvider('dataExcludedAuthor')]
	public function testStoreMailWithExcludedAuthor(string $author, string $affectedUser, string $type, array $excludedUsers, bool $expectedInsert): void {
		$this->deleteTestMails();

		$this->config->method('getSystemValue')
			->with('activity_log_exclude_users', [])
			->willReturn($excludedUsers);

		$time = time();
		$event = $this->realActivityManager->generateEvent();
		$event->setApp('test')
			->setType($type)
			->setAuthor($author)
			->setAffectedUser($affectedUser)
			->setSubject('subject')
			->setTimestamp($time);

		$this->assertSame($expectedInsert, $this->data->storeMail($event, $time + 10));

		$qb = $this->dbConnection->getQueryBuilder();
		$row = $qb->select('amq_latest_send', 'amq_affecteduser')
			->from('activity_mq')
			->where($qb->expr()->eq('amq_appid', $qb->createNamedParameter('test')))
			->orderBy('mail_id', 'DESC')
			->executeQuery()
			->fetch();

		if ($expectedInsert) {
			$this->assertEquals(['amq_latest_send' => $time + 10, 'amq_affecteduser' => $affectedUser], $row);
		} else {
			$this->assertFalse($row);
		}

		$this->deleteTestMails();
	}

	#[DataProvider('dataExcludedAuthor')]
	public function testBulkSendWithExcludedAuthor(string $author, string $_affectedUser, string $type, array $excludedUsers, bool $expectedInsert): void {
		$this->deleteTestActivities();

		$this->config->method('getSystemValue')
			->with('activity_log_exclude_users', [])
			->willReturn($excludedUsers);

		$event = $this->realActivityManager->generateEvent();
		$event->setApp('test')
			->setType($type)
			->setAuthor($author)
			->setSubject('subject')
			->setTimestamp(time());

		$bulkUsers = ['user1', 'user2'];
		$result = $this->data->bulkSend($event, $bulkUsers);

		if ($expectedInsert) {
			$this->assertCount(2, $result);
			$this->assertEqualsCanonicalizing($bulkUsers, array_values($result));
		} else {
			$this->assertEmpty($result);
		}

		$qb = $this->dbConnection->getQueryBuilder();
		$count = (int)$qb->select($qb->func()->count('activity_id', 'count'))
			->from('activity')
			->where($qb->expr()->eq('app', $qb->createNamedParameter('test')))
			->executeQuery()
			->fetch()['count'];

		$this->assertSame($expectedInsert ? 2 : 0, $count);

		$this->deleteTestActivities();
	}

	/**
	 * Delete all testing activities
	 */
	protected function deleteTestActivities(): void {
		$query = $this->dbConnection->getQueryBuilder();
		$query->delete('activity')
			->where($query->expr()->eq('app', $query->createNamedParameter('test')));
		$query->executeStatement();
	}

	/**
	 * Delete all testing mails
	 */
	protected function deleteTestMails(): void {
		$query = $this->dbConnection->getQueryBuilder();
		$query->delete('activity_mq')
			->where($query->expr()->eq('amq_appid', $query->createNamedParameter('test')));
		$query->executeStatement();
	}

	private function insertActivityForAffectedUser(string $user): void {
		$query = $this->dbConnection->getQueryBuilder();
		$query->insert('activity')
			->values([
				'app' => $query->createNamedParameter('test'),
				'affecteduser' => $query->createNamedParameter($user),
				'timestamp' => 123465789,
				'subject' => $query->createNamedParameter('subject'),
				'subjectparams' => $query->createNamedParameter('subjectparams'),
				'priority' => 1,
			])
			->executeStatement();
	}

	/**
	 * A Data whose filter lookup always misses, so only the user and the date
	 * window restrict the query. Keeps these tests about the day bucketing
	 * rather than about the filter plumbing, which the stream tests cover.
	 */
	private function getUnfilteredData(): Data {
		$activityManager = $this->createMock(IManager::class);
		$activityManager->method('getFilterById')
			->willThrowException(new FilterNotFoundException('all'));

		return new Data(
			$activityManager,
			$this->dbConnection,
			$this->logger,
			$this->config,
			$this->rootFolder,
		);
	}

	private function getHistogramUserSettings(): UserSettings&MockObject {
		$userSettings = $this->createMock(UserSettings::class);
		$userSettings->method('getUserSetting')->willReturn(false);
		return $userSettings;
	}

	/**
	 * Insert one activity for the given user at the given moment.
	 */
	private function insertActivityAt(string $affectedUser, int $timestamp): void {
		$query = $this->dbConnection->getQueryBuilder();
		$query->insert('activity')
			->values([
				'app' => $query->createNamedParameter('test'),
				'type' => $query->createNamedParameter('file_changed'),
				'affecteduser' => $query->createNamedParameter($affectedUser),
				'user' => $query->createNamedParameter('author'),
				'timestamp' => $query->createNamedParameter($timestamp, IQueryBuilder::PARAM_INT),
				'subject' => $query->createNamedParameter('subject'),
				'subjectparams' => $query->createNamedParameter('[]'),
				'message' => $query->createNamedParameter(''),
				'messageparams' => $query->createNamedParameter('[]'),
				'priority' => $query->createNamedParameter(30, IQueryBuilder::PARAM_INT),
				'object_type' => $query->createNamedParameter('files'),
				'object_id' => $query->createNamedParameter(1, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	public function testGetDailyCountsGroupsByDayAndSkipsEmptyDays(): void {
		$this->deleteTestActivities();
		$user = self::getUniqueID('histogram');
		$timezone = new \DateTimeZone('UTC');

		$day = static fn (string $date, string $time = '12:00:00'): int
			=> (new \DateTimeImmutable($date . ' ' . $time, new \DateTimeZone('UTC')))->getTimestamp();

		$this->insertActivityAt($user, $day('2024-03-01', '00:00:00'));
		$this->insertActivityAt($user, $day('2024-03-01', '23:59:59'));
		$this->insertActivityAt($user, $day('2024-03-03'));
		// Another account's activity must not be counted
		$this->insertActivityAt(self::getUniqueID('other'), $day('2024-03-01'));

		$result = $this->getUnfilteredData()->getDailyCounts(
			$this->getHistogramUserSettings(),
			$user,
			'all',
			$day('2024-03-01', '00:00:00'),
			$day('2024-03-05', '23:59:59'),
			$timezone,
		);

		// 2024-03-02 is absent rather than zero: the client fills the gaps, so
		// the payload stays proportional to real activity
		$counts = $result['counts'];
		ksort($counts);
		$this->assertSame(['2024-03-01' => 2, '2024-03-03' => 1], $counts);
		$this->assertNull($result['partialBefore']);

		$this->deleteTestActivities();
	}

	public function testGetDailyCountsResolvesDaysInTheGivenTimezone(): void {
		$this->deleteTestActivities();
		$user = self::getUniqueID('histogram');

		// 23:30 UTC on 1 March is already 00:30 on 2 March in Berlin (UTC+1)
		$moment = (new \DateTimeImmutable('2024-03-01 23:30:00', new \DateTimeZone('UTC')))->getTimestamp();
		$this->insertActivityAt($user, $moment);

		$from = $moment - 86400;
		$to = $moment + 86400;
		$data = $this->getUnfilteredData();

		$utc = $data->getDailyCounts($this->getHistogramUserSettings(), $user, 'all', $from, $to, new \DateTimeZone('UTC'));
		$berlin = $data->getDailyCounts($this->getHistogramUserSettings(), $user, 'all', $from, $to, new \DateTimeZone('Europe/Berlin'));

		$this->assertSame(['2024-03-01' => 1], $utc['counts']);
		$this->assertSame(['2024-03-02' => 1], $berlin['counts']);

		$this->deleteTestActivities();
	}

	public function testGetDailyCountsExcludesActivityOutsideTheWindow(): void {
		$this->deleteTestActivities();
		$user = self::getUniqueID('histogram');
		$timezone = new \DateTimeZone('UTC');

		$at = static fn (string $date): int
			=> (new \DateTimeImmutable($date . ' 12:00:00', new \DateTimeZone('UTC')))->getTimestamp();

		$this->insertActivityAt($user, $at('2024-03-10'));
		$this->insertActivityAt($user, $at('2024-03-20'));

		$result = $this->getUnfilteredData()->getDailyCounts(
			$this->getHistogramUserSettings(),
			$user,
			'all',
			$at('2024-03-15'),
			$at('2024-03-25'),
			$timezone,
		);

		$this->assertSame(['2024-03-20' => 1], $result['counts']);

		$this->deleteTestActivities();
	}

	public function testGetDailyCountsRejectsAnEmptyUser(): void {
		$this->expectException(\OutOfBoundsException::class);
		$this->getUnfilteredData()->getDailyCounts(
			$this->getHistogramUserSettings(),
			'',
			'all',
			0,
			1,
			new \DateTimeZone('UTC'),
		);
	}

	/**
	 * A storage with one file, so activities can be related to it via filecache.
	 *
	 * @return array{0: Temporary, 1: int} the storage and the file ID
	 */
	private function createStorageWithFile(): array {
		$storage = new Temporary([]);
		$storage->file_put_contents('file.txt', 'content');
		$storage->getScanner()->scan('');
		$this->storages[] = $storage;
		return [$storage, $storage->getCache()->getId('file.txt')];
	}

	private function insertObjectActivity(string $affectedUser, string $author, string $objectType, int $objectId, string $app = 'test'): int {
		$query = $this->dbConnection->getQueryBuilder();
		$query->insert('activity')
			->values([
				'app' => $query->createNamedParameter($app),
				'type' => $query->createNamedParameter('file_changed'),
				'affecteduser' => $query->createNamedParameter($affectedUser),
				'user' => $query->createNamedParameter($author),
				'timestamp' => $query->createNamedParameter(123456789, IQueryBuilder::PARAM_INT),
				'subject' => $query->createNamedParameter('subject'),
				'subjectparams' => $query->createNamedParameter('[]'),
				'message' => $query->createNamedParameter(''),
				'messageparams' => $query->createNamedParameter('[]'),
				'priority' => $query->createNamedParameter(30, IQueryBuilder::PARAM_INT),
				'object_type' => $query->createNamedParameter($objectType),
				'object_id' => $query->createNamedParameter($objectId, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
		return $query->getLastInsertId();
	}

	/**
	 * Get the activities of a user restricted to the given resources, as
	 * `object_type:object_id:author` sorted for stable comparison.
	 *
	 * @param list<ActivityResourceQuery> $resourceQueries
	 * @return list<string>
	 */
	private function getResourceActivities(string $user, array $resourceQueries): array {
		$rows = [];
		$groupHelper = $this->createMock(GroupHelper::class);
		$groupHelper->method('addActivity')
			->willReturnCallback(static function (array $row) use (&$rows): void {
				$rows[] = $row['object_type'] . ':' . $row['object_id'] . ':' . $row['user'];
			});
		$groupHelper->method('getActivities')->willReturn([]);

		$this->getResourceData()->get($groupHelper, $this->getHistogramUserSettings(), $user, 0, 200, 'desc', 'all', resourceQueries: $resourceQueries);
		sort($rows);
		return $rows;
	}

	/**
	 * A Data that knows a `files_storage` resource type with the same mapping
	 * as the files app, and a `test_author` type filtering on the author.
	 */
	private function getResourceData(): Data {
		$byStorage = $this->createMock(IActivityResourceType::class);
		$byStorage->method('getObjectType')->willReturn('files');
		$byStorage->method('getJoinTable')->willReturn('filecache');
		$byStorage->method('getJoinColumn')->willReturn('fileid');
		$byStorage->method('getFilterColumn')->willReturn('storage');

		$byAuthor = $this->createMock(IActivityResourceType::class);
		$byAuthor->method('getObjectType')->willReturn('files');
		$byAuthor->method('getJoinTable')->willReturn(null);
		$byAuthor->method('getJoinColumn')->willReturn(null);
		$byAuthor->method('getFilterColumn')->willReturn('user');

		$activityManager = $this->createMock(IManager::class);
		$activityManager->method('getFilterById')
			->willThrowException(new FilterNotFoundException('all'));
		$activityManager->method('getActivityResourceType')
			->willReturnCallback(static fn (string $id): IActivityResourceType => match ($id) {
				'files_storage' => $byStorage,
				'test_author' => $byAuthor,
				default => throw new ActivityResourceTypeNotFoundException($id),
			});
		return new Data($activityManager, $this->dbConnection, $this->logger, $this->config, $this->rootFolder);
	}

	public function testGetRestrictsToResources(): void {
		$this->deleteTestActivities();
		$user = self::getUniqueID('resources');
		[$storage1, $file1] = $this->createStorageWithFile();
		[, $file2] = $this->createStorageWithFile();
		$this->insertObjectActivity($user, 'alice', 'files', $file1);
		$this->insertObjectActivity($user, 'bob', 'files', $file2);
		// Same object ID but another object type must not match the storage
		$this->insertObjectActivity($user, 'carol', 'deck_board', $file1);
		// Activities of other users are never returned
		$this->insertObjectActivity(self::getUniqueID('other'), 'alice', 'files', $file1);
		$storageId = $storage1->getCache()->getNumericStorageId();

		$this->assertSame(["files:$file1:alice"], $this->getResourceActivities($user, [new ActivityResourceQuery('files_storage', [$storageId])]));
		$this->assertSame(["files:$file2:bob"], $this->getResourceActivities($user, [new ActivityResourceQuery('test_author', ['bob'])]));
		$this->assertSame(
			["files:$file1:alice", "files:$file2:bob"],
			$this->getResourceActivities($user, [
				new ActivityResourceQuery('files_storage', [$storageId]),
				new ActivityResourceQuery('test_author', ['bob']),
			]),
		);

		$this->deleteTestActivities();
	}

	public function testGetResourcesMatchingNothing(): void {
		$this->deleteTestActivities();
		$user = self::getUniqueID('resources');
		[, $file] = $this->createStorageWithFile();
		$this->insertObjectActivity($user, 'alice', 'files', $file);

		$this->assertSame([], $this->getResourceActivities($user, []));
		$this->assertSame([], $this->getResourceActivities($user, [new ActivityResourceQuery('unknown_type', [$file])]));
		$this->assertSame(["files:$file:alice"], $this->getResourceActivities($user, [
			new ActivityResourceQuery('unknown_type', [$file]),
			new ActivityResourceQuery('test_author', ['alice']),
		]));

		$this->deleteTestActivities();
	}

	public function testGetResourcesWithManyIds(): void {
		$this->deleteTestActivities();
		$user = self::getUniqueID('resources');
		[$storage, $file] = $this->createStorageWithFile();
		$this->insertObjectActivity($user, 'alice', 'files', $file);
		// More IDs than fit in a single IN list, with the matching one in the last chunk
		$storageIds = range(PHP_INT_MAX - 2500, PHP_INT_MAX - 1);
		$storageIds[] = $storage->getCache()->getNumericStorageId();

		$this->assertSame(["files:$file:alice"], $this->getResourceActivities($user, [new ActivityResourceQuery('files_storage', $storageIds)]));

		$this->deleteTestActivities();
	}

	private function countActivitiesForAffectedUser(string $user): int {
		$query = $this->dbConnection->getQueryBuilder();
		$query->select($query->func()->count('activity_id', 'count'))
			->from('activity')
			->where($query->expr()->eq('affecteduser', $query->createNamedParameter($user)));
		$result = $query->executeQuery();
		$row = $result->fetch();
		return $row['count'];
	}

	/**
	 * Page through the stream like the clients do and return the activity IDs of every page.
	 *
	 * @return list<list<int>>
	 */
	private function getPagedActivityIds(Data $data, string $user, string $filter, int $limit): array {
		$pages = [];
		$since = 0;
		do {
			$groupHelper = new class() extends GroupHelper {
				/** @var array<int, true> */
				private array $ids = [];
				private int $last = 0;

				public function __construct() {
				}

				public function addActivity(array $activity): void {
					$this->ids[(int)$activity['activity_id']] = true;
				}

				public function sortEvents(): void {
					krsort($this->ids);
					$this->last = array_key_last($this->ids) ?? 0;
				}

				public function getLastId(): int {
					return $this->last;
				}

				public function getActivities(): array {
					return array_keys($this->ids);
				}
			};
			$result = $data->get($groupHelper, $this->getHistogramUserSettings(), $user, $since, $limit, 'desc', $filter);
			$pages[] = $result['data'];
			$since = $result['headers']['X-Activity-Last-Given'];
		} while ($result['has_more'] && count($pages) < 10);
		return $pages;
	}

	private function deleteActivitiesForAffectedUser(string $user): void {
		$query = $this->dbConnection->getQueryBuilder();
		$query->delete('activity')
			->where($query->expr()->eq('affecteduser', $query->createNamedParameter($user)));
		$query->executeStatement();
	}

	public function testFocusedFilterPagesThroughAllSubqueries(): void {
		$user = self::getUniqueID('focused');
		[$home, $homeFile] = $this->createStorageWithFile();
		$mountPoint = $this->createMock(IMountPoint::class);
		$mountPoint->method('getNumericStorageId')->willReturn($home->getCache()->getNumericStorageId());
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getMountPoint')->willReturn($mountPoint);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		// Older sharing activities and newer file activities end up in different subqueries
		$ids = [];
		for ($i = 0; $i < 3; $i++) {
			$ids[] = $this->insertObjectActivity($user, 'alice', 'share', 1, 'files_sharing');
		}
		for ($i = 0; $i < 3; $i++) {
			$ids[] = $this->insertObjectActivity($user, 'alice', 'files', $homeFile);
		}
		rsort($ids);
		// Neither files on other storages nor own activities are focused
		[, $otherFile] = $this->createStorageWithFile();
		$this->insertObjectActivity($user, 'alice', 'files', $otherFile);
		$this->insertObjectActivity($user, $user, 'files', $homeFile);

		$pages = $this->getPagedActivityIds($this->getResourceData(), $user, 'focused', 2);

		$this->assertSame(array_chunk($ids, 2), $pages);

		$this->deleteActivitiesForAffectedUser($user);
	}

	public function testFocusedFilterHistogramCountsOnlyFocusedActivities(): void {
		$user = self::getUniqueID('focused');
		[$home, $homeFile] = $this->createStorageWithFile();
		[, $otherFile] = $this->createStorageWithFile();
		$mountPoint = $this->createMock(IMountPoint::class);
		$mountPoint->method('getNumericStorageId')->willReturn($home->getCache()->getNumericStorageId());
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getMountPoint')->willReturn($mountPoint);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$this->insertObjectActivity($user, 'alice', 'files', $homeFile);
		$this->insertObjectActivity($user, 'alice', 'share', 1, 'files_sharing');
		$this->insertObjectActivity($user, 'alice', 'files', $otherFile);
		$this->insertObjectActivity($user, $user, 'files', $homeFile);

		$result = $this->getResourceData()->getDailyCounts($this->getHistogramUserSettings(), $user, 'focused', 0, 200000000, new \DateTimeZone('UTC'));

		$this->assertSame(['1973-11-29' => 2], $result['counts']);

		$this->deleteActivitiesForAffectedUser($user);
	}
}
