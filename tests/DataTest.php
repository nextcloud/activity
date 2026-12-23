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

use OCA\Activity\AppInfo\Application;
use OCA\Activity\Data;
use OCA\Activity\GroupHelper;
use OCA\Activity\SearchCriteria;
use OCA\Activity\UserSettings;
use OCP\Activity\Exceptions\FilterNotFoundException;
use OCP\Activity\IFilter;
use OCP\Activity\IManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\Server;
use OCP\Teams\ITeamManager;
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
	protected ITeamManager&MockObject $teamManager;
	/** @var array<string, ?string> objectType:objectId => owning team id */
	private array $owningTeams = [];
	private int $lastObjectId = 0;

	protected function setUp(): void {
		parent::setUp();

		$this->activityLanguage = Util::getL10N(Application::APP_ID, 'en');
		$this->dbConnection = Server::get(IDBConnection::class);
		$this->realActivityManager = Server::get(IManager::class);
		$this->logger = Server::get(NullLogger::class);

		$activityManager = $this->createMock(IManager::class);
		$this->config = $this->createMock(IConfig::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->teamManager = $this->createMock(ITeamManager::class);
		$this->teamManager->method('getOwningTeamId')
			->willReturnCallback(fn (string $objectType, string $objectId): ?string => $this->owningTeams[$objectType . ':' . $objectId] ?? null);

		$this->data = new Data(
			$activityManager,
			$this->dbConnection,
			$this->logger,
			$this->config,
			$this->rootFolder,
			$this->teamManager,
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
		$query->delete('activity_resource')
			->where($query->expr()->like('resource_id', $query->createNamedParameter('test-team-%')));
		$query->executeStatement();

		$query = $this->dbConnection->getQueryBuilder();
		$query->delete('activity')
			->where($query->expr()->eq('app', $query->createNamedParameter('test')));
		$query->executeStatement();
	}

	/**
	 * @return array<int, string> resource_id by activity_id
	 */
	private function getOwnerResources(array $activityIds): array {
		$query = $this->dbConnection->getQueryBuilder();
		$query->select('activity_id', 'resource_id')
			->from('activity_resource')
			->where($query->expr()->eq('resource_type', $query->createNamedParameter(Data::RESOURCE_TYPE_OWNER)))
			->andWhere($query->expr()->in('activity_id', $query->createNamedParameter($activityIds, IQueryBuilder::PARAM_INT_ARRAY)));
		$result = $query->executeQuery();
		$resources = [];
		while ($row = $result->fetch()) {
			$resources[(int)$row['activity_id']] = $row['resource_id'];
		}
		$result->closeCursor();
		return $resources;
	}

	public static function dataSendOwningTeam(): array {
		return [
			['test-team-a', true],
			[null, false],
			['', false],
		];
	}

	#[DataProvider('dataSendOwningTeam')]
	public function testSendStoresOwningTeam(?string $teamId, bool $expectResource): void {
		$this->deleteTestActivities();

		$event = $this->realActivityManager->generateEvent();
		$event->setApp('test')
			->setType('type')
			->setAuthor('author')
			->setAffectedUser('affectedUser')
			->setSubject('subject')
			->setObject('deck_board', 42, 'board');
		$this->owningTeams['deck_board:42'] = $teamId;

		$activityId = $this->data->send($event);
		$this->assertGreaterThan(0, $activityId);
		$this->assertSame($expectResource ? [$activityId => $teamId] : [], $this->getOwnerResources([$activityId]));

		$this->deleteTestActivities();
	}

	#[DataProvider('dataSendOwningTeam')]
	public function testBulkSendStoresOwningTeam(?string $teamId, bool $expectResource): void {
		$this->deleteTestActivities();

		$event = $this->realActivityManager->generateEvent();
		$event->setApp('test')
			->setType('type')
			->setAuthor('author')
			->setTimestamp(time())
			->setSubject('subject')
			->setObject('deck_board', 42, 'board');
		$this->owningTeams['deck_board:42'] = $teamId;

		$activityIds = array_keys($this->data->bulkSend($event, ['user1', 'user2', 'user3']));
		$this->assertCount(3, $activityIds);

		$expected = $expectResource ? array_fill_keys($activityIds, $teamId) : [];
		$this->assertEqualsCanonicalizing($expected, $this->getOwnerResources($activityIds));

		$this->deleteTestActivities();
	}

	public function testSendWithoutObjectDoesNotLookUpOwningTeam(): void {
		$this->teamManager->expects($this->never())
			->method('getOwningTeamId');

		$event = $this->realActivityManager->generateEvent();
		$event->setApp('test')
			->setType('type')
			->setAuthor('author')
			->setAffectedUser('affectedUser')
			->setSubject('subject');

		$activityId = $this->data->send($event);
		$this->assertGreaterThan(0, $activityId);
		$this->assertSame([], $this->getOwnerResources([$activityId]));

		$this->deleteTestActivities();
	}

	public function testDeleteActivitiesRemovesOwnerResources(): void {
		$this->deleteTestActivities();
		$user = self::getUniqueID('testing');

		$expired = $this->sendOwnedActivity($user, 'test-team-a', time() - 2 * 365 * 24 * 3600);
		$current = $this->sendOwnedActivity($user, 'test-team-a', time());

		// Same shape as expire(), scoped to the test user so other activities survive
		$this->data->deleteActivities([['timestamp', time() - 365 * 24 * 3600, '<'], ['affecteduser', $user]]);

		$this->assertSame([$current => 'test-team-a'], $this->getOwnerResources([$expired, $current]));

		$this->data->deleteActivities([['affecteduser', $user]]);
		$this->assertSame([], $this->getOwnerResources([$expired, $current]));

		$this->deleteTestActivities();
	}

	private function sendOwnedActivity(string $affectedUser, ?string $teamId, int $timestamp, string $type = 'file_changed'): int {
		$event = $this->realActivityManager->generateEvent();
		$event->setApp('test')
			->setType($type)
			->setAuthor('author')
			->setAffectedUser($affectedUser)
			->setTimestamp($timestamp)
			->setSubject('subject')
			->setObject('files', ++$this->lastObjectId, 'file.txt');
		$this->owningTeams['files:' . $this->lastObjectId] = $teamId;
		return $this->data->send($event);
	}

	/**
	 * Run the stream for a user and return the activity ids in stream order
	 *
	 * @return array{ids: list<int>, has_more: bool}
	 */
	private function getStreamIds(Data $data, UserSettings $userSettings, string $user, ?array $ownerIds, int $limit = 50, string $filter = 'all', string $sort = 'desc'): array {
		$rows = [];
		$groupHelper = $this->createMock(GroupHelper::class);
		$groupHelper->method('addActivity')
			->willReturnCallback(function (array $row) use (&$rows): void {
				$rows[] = (int)$row['activity_id'];
			});

		$response = $data->get($groupHelper, $userSettings, $user, 0, $limit, $sort, $filter, '', 0, false, null, $ownerIds);
		return ['ids' => $rows, 'has_more' => $response['has_more']];
	}

	public function testGetFilteredByOwningTeam(): void {
		$this->deleteTestActivities();
		$user = self::getUniqueID('testing');
		$now = time();

		$teamA = $this->sendOwnedActivity($user, 'test-team-a', $now - 30);
		$teamB = $this->sendOwnedActivity($user, 'test-team-b', $now - 20);
		$noTeam = $this->sendOwnedActivity($user, null, $now - 10);
		// Same team but another affected user must never leak into the stream
		$this->sendOwnedActivity(self::getUniqueID('other'), 'test-team-a', $now);

		$data = $this->getUnfilteredData();
		$userSettings = $this->getHistogramUserSettings();

		$this->assertSame([$noTeam, $teamB, $teamA], $this->getStreamIds($data, $userSettings, $user, null)['ids']);
		$this->assertSame([$teamA], $this->getStreamIds($data, $userSettings, $user, ['test-team-a'])['ids']);
		$this->assertSame([$teamB, $teamA], $this->getStreamIds($data, $userSettings, $user, ['test-team-a', 'test-team-b'])['ids']);
		$this->assertSame([], $this->getStreamIds($data, $userSettings, $user, ['test-team-unknown'])['ids']);

		$this->deleteTestActivities();
	}

	public function testGetFilteredByResourceSearchCriteria(): void {
		$this->deleteTestActivities();
		$user = self::getUniqueID('testing');
		$now = time();

		$teamA = $this->sendOwnedActivity($user, 'test-team-a', $now - 30);
		$teamB = $this->sendOwnedActivity($user, 'test-team-b', $now - 20);
		$this->sendOwnedActivity($user, null, $now - 10);

		// A second resource on the same activity must not duplicate it
		$query = $this->dbConnection->getQueryBuilder();
		$query->insert('activity_resource')
			->values([
				'activity_id' => $query->createNamedParameter($teamA, IQueryBuilder::PARAM_INT),
				'resource_type' => $query->createNamedParameter('test-other'),
				'resource_id' => $query->createNamedParameter('test-team-x'),
			])
			->executeStatement();

		$data = $this->getUnfilteredData();
		$userSettings = $this->getHistogramUserSettings();
		$ids = function (SearchCriteria $criteria) use ($data, $userSettings, $user): array {
			$rows = [];
			$groupHelper = $this->createMock(GroupHelper::class);
			$groupHelper->method('addActivity')
				->willReturnCallback(function (array $row) use (&$rows): void {
					$rows[] = (int)$row['activity_id'];
				});
			$data->get($groupHelper, $userSettings, $user, 0, 50, 'desc', 'all', '', 0, false, $criteria);
			return $rows;
		};

		$this->assertSame([$teamB, $teamA], $ids(SearchCriteria::create('', 0, 0, '', Data::RESOURCE_TYPE_OWNER)));
		$this->assertSame([$teamA], $ids(SearchCriteria::create('', 0, 0, '', Data::RESOURCE_TYPE_OWNER, 'test-team-a')));
		$this->assertSame([$teamA], $ids(SearchCriteria::create('', 0, 0, '', 'test-other')));
		$this->assertSame([], $ids(SearchCriteria::create('', 0, 0, '', 'test-other', 'test-team-a')));

		$counts = $data->getDailyCounts($userSettings, $user, 'all', $now - 3600, $now + 3600, new \DateTimeZone('UTC'), '', 0, SearchCriteria::create('', 0, 0, '', Data::RESOURCE_TYPE_OWNER, 'test-team-b'));
		$this->assertSame(1, array_sum($counts['counts']));

		$this->deleteTestActivities();
	}

	public function testGetWithNoOwningTeamsSkipsTheQuery(): void {
		$connection = $this->createMock(IDBConnection::class);
		$connection->expects($this->never())
			->method('getQueryBuilder');
		$data = new Data($this->createMock(IManager::class), $connection, $this->logger, $this->config, $this->rootFolder, $this->teamManager);

		$response = $data->get($this->createMock(GroupHelper::class), $this->getHistogramUserSettings(), 'user', 0, 50, 'desc', 'all', '', 0, false, null, []);
		$this->assertSame([], $response['data']);
		$this->assertFalse($response['has_more']);

		$this->assertSame([], $data->get($this->createMock(GroupHelper::class), $this->getHistogramUserSettings(), 'user', 0, 50, 'desc', 'all', '', 0, true, null, []));
	}

	public function testGetFilteredByOwningTeamRespectsUserSettings(): void {
		$this->deleteTestActivities();
		$user = self::getUniqueID('testing');
		$now = time();

		$allowed = $this->sendOwnedActivity($user, 'test-team-a', $now - 10, 'allowed_type');
		$this->sendOwnedActivity($user, 'test-team-a', $now, 'disabled_type');

		$filter = $this->createMock(IFilter::class);
		$filter->method('filterTypes')->willReturnArgument(0);
		$filter->method('allowedApps')->willReturn([]);
		$activityManager = $this->createMock(IManager::class);
		$activityManager->method('getFilterById')->willReturn($filter);
		$data = new Data($activityManager, $this->dbConnection, $this->logger, $this->config, $this->rootFolder, $this->teamManager);

		$userSettings = $this->getHistogramUserSettings();
		$userSettings->method('getNotificationTypes')->willReturn(['allowed_type']);

		$this->assertSame([$allowed], $this->getStreamIds($data, $userSettings, $user, ['test-team-a'], 50, 'custom')['ids']);

		$this->deleteTestActivities();
	}

	/**
	 * More team ids than fit into one IN () list are split into several
	 * queries, whose results must still form one correctly ordered page.
	 */
	public function testGetFilteredByManyOwningTeamsMergesChunks(): void {
		$this->deleteTestActivities();
		$user = self::getUniqueID('testing');
		$now = time();

		$ownerIds = [];
		for ($i = 0; $i < Data::RESOURCE_ID_CHUNK_SIZE + 500; $i++) {
			$ownerIds[] = 'test-team-' . $i;
		}

		// Alternate between a team in the first and one in the second chunk
		$first = $this->sendOwnedActivity($user, 'test-team-0', $now - 40);
		$second = $this->sendOwnedActivity($user, 'test-team-1200', $now - 30);
		$third = $this->sendOwnedActivity($user, 'test-team-1', $now - 20);
		$fourth = $this->sendOwnedActivity($user, 'test-team-1499', $now - 10);

		$data = $this->getUnfilteredData();
		$userSettings = $this->getHistogramUserSettings();

		$this->assertSame(
			['ids' => [$fourth, $third, $second], 'has_more' => true],
			$this->getStreamIds($data, $userSettings, $user, $ownerIds, 3),
		);
		$this->assertSame(
			['ids' => [$first, $second, $third, $fourth], 'has_more' => false],
			$this->getStreamIds($data, $userSettings, $user, $ownerIds, 10, 'all', 'asc'),
		);

		$this->deleteTestActivities();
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
			$this->teamManager,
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

	private function countActivitiesForAffectedUser(string $user): int {
		$query = $this->dbConnection->getQueryBuilder();
		$query->select($query->func()->count('activity_id', 'count'))
			->from('activity')
			->where($query->expr()->eq('affecteduser', $query->createNamedParameter($user)));
		$result = $query->executeQuery();
		$row = $result->fetch();
		return $row['count'];
	}
}
