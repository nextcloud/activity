<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Activity;

use OCA\Activity\Filter\AllFilter;
use OCP\Activity\Exceptions\FilterNotFoundException;
use OCP\Activity\IEvent;
use OCP\Activity\IExtension;
use OCP\Activity\IFilter;
use OCP\Activity\IManager;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Teams\ITeamManager;
use Psr\Log\LoggerInterface;

/**
 * @brief Class for managing the data in the activities
 */
class Data {
	/**
	 * Runaway guard for {@see self::getDailyCounts()}.
	 *
	 * A histogram window is already bounded to one user and a date range, so this
	 * is not expected to bind; it exists so an extreme account cannot turn one
	 * chart into an unbounded fetch. Reaching it is reported rather than hidden.
	 */
	public const MAX_HISTOGRAM_ROWS = 100000;

	/**
	 * `activity_resource.resource_type` of the team owning the activity object
	 */
	public const RESOURCE_TYPE_OWNER = 'owner';

	/**
	 * Maximum number of resource ids bound into a single `IN ()` list, which
	 * Oracle caps at 1000 entries
	 */
	public const RESOURCE_ID_CHUNK_SIZE = 1000;

	private const ACTIVITY_COLUMNS = ['app', 'subject', 'subjectparams', 'message', 'messageparams', 'file', 'link', 'user', 'affecteduser', 'timestamp', 'priority', 'type', 'object_type', 'object_id'];
	private const MAIL_COLUMNS = ['amq_appid', 'amq_subject', 'amq_subjectparams', 'amq_affecteduser', 'amq_timestamp', 'amq_type', 'amq_latest_send', 'object_type', 'object_id'];
	private const RESOURCE_COLUMNS = ['activity_id', 'resource_type', 'resource_id'];

	protected ?IQueryBuilder $insertActivity = null;
	protected ?IQueryBuilder $insertMail = null;
	protected ?IQueryBuilder $insertResource = null;

	public function __construct(
		protected IManager $activityManager,
		protected IDBConnection $connection,
		protected LoggerInterface $logger,
		protected IConfig $config,
		protected IRootFolder $rootFolder,
		protected ITeamManager $teamManager,
	) {
	}

	/**
	 * Check if the event should be processed (not excluded and has valid target)
	 */
	private function shouldSend(IEvent $event): bool {
		return $event->getAffectedUser() !== '' && !$this->isExcludedAuthor($event);
	}

	/**
	 * Check if the event's author is excluded from activity logging
	 */
	private function isExcludedAuthor(IEvent $event): bool {
		$excludedUsers = $this->config->getSystemValue('activity_log_exclude_users', []);
		if (empty($excludedUsers)) {
			return false;
		}
		$author = $event->getAuthor();
		if ($author === '' || !isset($excludedUsers[$author])) {
			return false;
		}
		$rule = $excludedUsers[$author];
		if (is_array($rule)) {
			return in_array($event->getType(), $rule, true);
		} else {
			$this->logger->warning(
				'activity_log_exclude_users rule for user "{user}" is not an array, skipping!',
				['app' => 'activity', 'user' => $author]
			);
		}
		return false;
	}

	/**
	 * Send an event into the activity stream
	 */
	public function send(IEvent $event): int {
		if (!$this->shouldSend($event)) {
			return 0;
		}

		$insert = $this->getActivityInsert();
		$this->executeInsert($insert, self::ACTIVITY_COLUMNS, $this->getActivityRow($event, $event->getAffectedUser()));
		$activityId = $insert->getLastInsertId();

		$owningTeamId = $this->getOwningTeamId($event);
		if ($activityId > 0 && $owningTeamId !== null) {
			$this->insertOwnerResource($activityId, $owningTeamId);
		}

		return $activityId;
	}

	/**
	 * Bulk sends an event into the activity stream
	 * for a batch of users that are affected by the same event
	 * (ex. Call Started, Call ended)
	 *
	 * @return array<int, string>
	 * @throws Exception
	 */
	public function bulkSend(IEvent $event, array $affectedUsers): array {
		if ($this->isExcludedAuthor($event)) {
			return [];
		}

		$this->connection->beginTransaction();

		$activityIds = [];
		try {
			$insert = $this->getActivityInsert();
			foreach ($affectedUsers as $affectedUser) {
				$this->executeInsert($insert, self::ACTIVITY_COLUMNS, $this->getActivityRow($event, (string)$affectedUser));
				$activityIds[$insert->getLastInsertId()] = (string)$affectedUser;
			}

			$owningTeamId = $this->getOwningTeamId($event);
			if ($owningTeamId !== null) {
				foreach (array_keys($activityIds) as $activityId) {
					$this->insertOwnerResource($activityId, $owningTeamId);
				}
			}

			$this->connection->commit();
		} catch (Exception $e) {
			// Make sure to always roll back, otherwise the outer code runs in a failed transaction
			$this->logger->error('Could not create bulk activities', ['exception' => $e]);
			$this->connection->rollBack();
			return [];
		}

		return $activityIds;
	}

	/**
	 * Send an event as email
	 *
	 * @param int $latestSendTime Activity $timestamp + batch setting of $affectedUser
	 */
	public function storeMail(IEvent $event, int $latestSendTime): bool {
		if (!$this->shouldSend($event)) {
			return false;
		}

		if ($this->insertMail === null) {
			$this->insertMail = $this->createInsert('activity_mq', self::MAIL_COLUMNS);
		}

		$this->executeInsert($this->insertMail, self::MAIL_COLUMNS, [
			'amq_appid' => $event->getApp(),
			'amq_subject' => $event->getSubject(),
			'amq_subjectparams' => json_encode($event->getSubjectParameters()),
			'amq_affecteduser' => $event->getAffectedUser(),
			'amq_timestamp' => $event->getTimestamp(),
			'amq_type' => $event->getType(),
			'amq_latest_send' => $latestSendTime,
			'object_type' => $event->getObjectType(),
			'object_id' => $event->getObjectId(),
		]);

		return true;
	}

	private function getActivityInsert(): IQueryBuilder {
		if ($this->insertActivity === null) {
			$this->insertActivity = $this->createInsert('activity', self::ACTIVITY_COLUMNS);
		}
		return $this->insertActivity;
	}

	private function getOwningTeamId(IEvent $event): ?string {
		$objectType = $event->getObjectType();
		$objectId = (string)$event->getObjectId();
		if ($objectType === '' || $objectId === '' || $objectId === '0') {
			return null;
		}

		$teamId = $this->teamManager->getOwningTeamId($objectType, $objectId);
		return ($teamId === null || $teamId === '') ? null : $teamId;
	}

	private function insertOwnerResource(int $activityId, string $teamId): void {
		if ($this->insertResource === null) {
			$this->insertResource = $this->createInsert('activity_resource', self::RESOURCE_COLUMNS);
		}
		$this->executeInsert($this->insertResource, self::RESOURCE_COLUMNS, [
			'activity_id' => $activityId,
			'resource_type' => self::RESOURCE_TYPE_OWNER,
			'resource_id' => $teamId,
		]);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function getActivityRow(IEvent $event, string $affectedUser): array {
		return [
			'app' => $event->getApp(),
			'subject' => $event->getSubject(),
			'subjectparams' => json_encode($event->getSubjectParameters()),
			'message' => $event->getMessage(),
			'messageparams' => json_encode($event->getMessageParameters()),
			'file' => $event->getObjectName(),
			'link' => $event->getLink(),
			'user' => $event->getAuthor(),
			'affecteduser' => $affectedUser,
			'timestamp' => $event->getTimestamp(),
			'priority' => IExtension::PRIORITY_MEDIUM,
			'type' => $event->getType(),
			'object_type' => $event->getObjectType(),
			'object_id' => $event->getObjectId(),
		];
	}

	/**
	 * Build an insert that is executed many times per request
	 *
	 * Positional parameters are used, as named ones make the database layer
	 * parse the statement again on every execution.
	 *
	 * @param list<string> $columns
	 */
	private function createInsert(string $table, array $columns): IQueryBuilder {
		$query = $this->connection->getQueryBuilder();
		$values = [];
		foreach ($columns as $column) {
			$values[$column] = $query->createPositionalParameter(null);
		}
		$query->insert($table)->values($values);
		return $query;
	}

	/**
	 * @param list<string> $columns
	 * @param array<string, mixed> $row
	 */
	private function executeInsert(IQueryBuilder $query, array $columns, array $row): void {
		$query->setParameters(array_map(static fn (string $column): mixed => $row[$column], $columns));
		$query->executeStatement();
	}

	/**
	 * Read a list of events from the activity stream
	 *
	 * @param GroupHelper $groupHelper Allows activities to be grouped
	 * @param UserSettings $userSettings Gets the settings of the user
	 * @param string $user User for whom we display the stream
	 *
	 * @param int $since The integer ID of the last activity that has been seen.
	 * @param int $limit How many activities should be returned
	 * @param string $sort Should activities be given ascending or descending
	 *
	 * @param string $filter Filter the activities
	 * @param string $objectType Allows to filter the activities to a given object. May only appear together with $objectId
	 * @param int $objectId Allows to filter the activities to a given object. May only appear together with $objectType
	 *
	 * @param bool $returnEvents return only the events
	 * @param SearchCriteria|null $search Additional search term and date range restrictions
	 * @param list<string>|null $ownerIds Only return activities owned by one of these teams.
	 *                                    null applies no restriction, an empty list matches nothing.
	 *
	 */
	public function get(GroupHelper $groupHelper, UserSettings $userSettings, string $user, int $since, int $limit, string $sort, string $filter, string $objectType = '', int $objectId = 0, bool $returnEvents = false, ?SearchCriteria $search = null, ?array $ownerIds = null): array {
		// get current user
		if ($user === '') {
			throw new \OutOfBoundsException('Invalid user', 1);
		}

		if ($ownerIds === []) {
			// The user is in no team, so no team stream can contain anything
			return $returnEvents ? [] : ['data' => [], 'has_more' => false, 'headers' => []];
		}

		$limit = min(200, $limit);

		$activeFilter = null;
		try {
			$activeFilter = $this->activityManager->getFilterById($filter);
		} catch (FilterNotFoundException) {
			// Unknown filter => ignore and show all activities
		}

		$generator = $this->getActivityRows($userSettings, $user, $filter, $activeFilter, $objectType, $objectId, $search, $limit, $sort, $since, $ownerIds);

		foreach ($generator as $row) {
			$groupHelper->addActivity($row);
		}
		$hasMore = $generator->getReturn();
		$groupHelper->sortEvents();

		if (!$since) {
			$headers = $this->getFirstKnownActivityHeader($user, $sort);
		} else {
			$headers = [];
		}
		$headers['X-Activity-Last-Given'] = $groupHelper->getLastId();

		if ($returnEvents) {
			return $groupHelper->getEvents();
		} else {
			return ['data' => $groupHelper->getActivities(), 'has_more' => $hasMore, 'headers' => $headers];
		}
	}

	/**
	 * Query the activities a user may see under a given filter.
	 *
	 * @param ?IFilter $activeFilter The applied filter, or null when unknown
	 * @param int $since an activity id
	 * @param list<string>|null $ownerIds Restrict to activities owned by one of these teams
	 * @return \Generator<array> activity rows from DB
	 */
	private function getActivityRows(
		UserSettings $userSettings,
		string $user,
		string $filter,
		?IFilter $activeFilter,
		string $objectType,
		int $objectId,
		?SearchCriteria $search,
		int $limit,
		string $sort,
		int $since,
		?array $ownerIds = null,
	): \Generator {
		if ($filter === 'focused') {
			$hasMore = false;
			foreach (['files','sharing','account'] as $subquery) {
				$generator = $this->getActivityRows(
					$userSettings,
					$user,
					$filter . '-' . $subquery,
					$activeFilter,
					$objectType,
					$objectId,
					$search,
					$limit,
					$sort,
					$since,
					$ownerIds,
				);
				yield from $generator;
				$hasMore = $hasMore || $generator->getReturn();
			}
			return $hasMore;
		}

		if ($ownerIds === null) {
			return yield from $this->queryActivityRows($userSettings, $user, $filter, $activeFilter, $objectType, $objectId, $search, $limit, $sort, $since, null);
		}

		$ownerIdChunks = array_chunk(array_values(array_unique($ownerIds)), self::RESOURCE_ID_CHUNK_SIZE);
		if ($ownerIdChunks === []) {
			return false;
		}
		if (count($ownerIdChunks) === 1) {
			return yield from $this->queryActivityRows($userSettings, $user, $filter, $activeFilter, $objectType, $objectId, $search, $limit, $sort, $since, $ownerIdChunks[0]);
		}

		// Every activity has at most one owner, so the chunks are disjoint and
		// their pages can be merged into one page without de-duplication
		$rows = [];
		$hasMore = false;
		foreach ($ownerIdChunks as $ownerIdChunk) {
			$generator = $this->queryActivityRows($userSettings, $user, $filter, $activeFilter, $objectType, $objectId, $search, $limit, $sort, $since, $ownerIdChunk);
			foreach ($generator as $row) {
				$rows[] = $row;
			}
			$hasMore = $hasMore || $generator->getReturn();
		}

		$direction = ($sort === 'asc') ? 1 : -1;
		usort($rows, static fn (array $a, array $b): int => $direction * (
			[(int)$a['timestamp'], (int)$a['activity_id']] <=> [(int)$b['timestamp'], (int)$b['activity_id']]
		));

		if (count($rows) > $limit) {
			$hasMore = true;
			$rows = array_slice($rows, 0, $limit);
		}
		yield from $rows;

		return $hasMore;
	}

	/**
	 * Run a single stream query
	 *
	 * @param list<string>|null $ownerIds At most {@see self::RESOURCE_ID_CHUNK_SIZE} team ids, or null for no restriction
	 * @return \Generator<array> activity rows from DB
	 */
	private function queryActivityRows(
		UserSettings $userSettings,
		string $user,
		string $filter,
		?IFilter $activeFilter,
		string $objectType,
		int $objectId,
		?SearchCriteria $search,
		int $limit,
		string $sort,
		int $since,
		?array $ownerIds,
	): \Generator {
		$query = $this->connection->getQueryBuilder();
		$query->select('*')
			->from('activity', 'a');

		$this->applyStreamConditions($query, $userSettings, $user, $filter, $activeFilter, $objectType, $objectId, $search);

		if ($ownerIds !== null) {
			$resources = $this->connection->getQueryBuilder();
			$resources->select('r.activity_id')
				->from('activity_resource', 'r')
				->where($resources->expr()->eq('r.resource_type', $query->createNamedParameter(self::RESOURCE_TYPE_OWNER)))
				->andWhere($resources->expr()->in('r.resource_id', $query->createNamedParameter($ownerIds, IQueryBuilder::PARAM_STR_ARRAY)));
			$query->andWhere($query->expr()->in('a.activity_id', $query->createFunction($resources->getSQL())));
		}

		if ($since) {
			if ($sort === 'asc') {
				$query->andWhere($query->expr()->gt('activity_id', $query->createNamedParameter($since)));
			} else {
				$query->andWhere($query->expr()->lt('activity_id', $query->createNamedParameter($since)));
			}
		}

		/**
		 * Order and specify the offset
		 */
		$sqlSort = ($sort === 'asc') ? 'ASC' : 'DESC';
		$query->orderBy('timestamp', $sqlSort)
			->addOrderBy('activity_id', $sqlSort);

		$query->setMaxResults($limit + 1);

		$result = $query->executeQuery();
		$hasMore = false;
		while ($row = $result->fetch()) {
			if ($limit === 0) {
				$hasMore = true;
				break;
			}
			yield $row;
			$limit--;
		}
		$result->closeCursor();

		return $hasMore;
	}

	/**
	 * Restrict a query to the activities a user may see under a given filter.
	 *
	 * Shared by the stream itself and by {@see self::getDailyCounts()} so the two
	 * can never disagree about what the stream contains: a histogram whose bars
	 * count rows the feed below it does not list is worse than no histogram.
	 *
	 * @param IFilter|null $activeFilter The resolved filter, or null when unknown
	 */
	private function applyStreamConditions(
		IQueryBuilder $query,
		UserSettings $userSettings,
		string $user,
		string $filter,
		?IFilter $activeFilter,
		string $objectType,
		int $objectId,
		?SearchCriteria $search,
	): void {
		$query->where($query->expr()->eq('affecteduser', $query->createNamedParameter($user)));

		if ($activeFilter instanceof IFilter && !($activeFilter instanceof AllFilter)) {
			$notificationTypes = $userSettings->getNotificationTypes();
			$notificationTypes = $activeFilter->filterTypes($notificationTypes);
			$notificationTypes = array_unique($notificationTypes);

			$query->andWhere($query->expr()->in('type', $query->createNamedParameter($notificationTypes, IQueryBuilder::PARAM_STR_ARRAY)));
		}

		if ($filter === 'self') {
			$query->andWhere($query->expr()->eq('user', $query->createNamedParameter($user)));
		} elseif ($filter === 'by') {
			$query->andWhere($query->expr()->neq('user', $query->createNamedParameter($user)));
		} elseif ($filter === 'filter') {
			$query->andWhere($query->expr()->eq('object_type', $query->createNamedParameter($objectType)));
			$query->andWhere($query->expr()->eq('object_id', $query->createNamedParameter($objectId)));
		} elseif ($filter === 'focused-files') {
			// Get home storage id
			$storageId = $this->rootFolder->getUserFolder($user)->getMountPoint()->getNumericStorageId();
			// Only activity related to files owned by the user
			$query->leftJoin('a', 'filecache', 'f',
				$query->expr()->andX(
					$query->expr()->eq('a.object_type', $query->createNamedParameter('files')),
					$query->expr()->eq('a.object_id', 'f.fileid'),
				));
			// Filter out our own activity
			$query->andWhere($query->expr()->neq('user', $query->createNamedParameter($user)));
			// Affected object is one of our files
			$query->andWhere(
				$query->expr()->eq('f.storage', $query->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)),
			);
		} elseif ($filter === 'focused-sharing') {
			// Filter out our own activity
			$query->andWhere($query->expr()->neq('user', $query->createNamedParameter($user)));
			// Show all sharing related events
			$query->andWhere(
				$query->expr()->eq('app', $query->createNamedParameter('files_sharing')),
			);
		} elseif ($filter === 'focused-account') {
			// Filter out our own activity
			$query->andWhere($query->expr()->neq('user', $query->createNamedParameter($user)));
			// There is no affected object, so the activity affects our user directly
			$query->andWhere(
				$query->expr()->eq('object_type', $query->createNamedParameter('')),
			);
		}

		if ($activeFilter instanceof IFilter) {
			$apps = $activeFilter->allowedApps();
			if (!empty($apps)) {
				$query->andWhere($query->expr()->in('app', $query->createNamedParameter($apps, IQueryBuilder::PARAM_STR_ARRAY)));
			}
		}

		if (
			$filter === 'files_favorites'
			|| (in_array($filter, ['all', 'by', 'self']) && $userSettings->getUserSetting($user, 'stream', 'files_favorites'))
		) {
			try {
				$favoriteFilter = $this->activityManager->getFilterById('files_favorites');
				/** @var \OCA\Files\Activity\Filter\Favorites $favoriteFilter */
				$favoriteFilter->filterFavorites($query);
			} catch (FilterNotFoundException) {
			}
		}

		$this->applySearchCriteria($query, $search ?? SearchCriteria::empty());
	}

	/**
	 * Count the activities per calendar day within a window.
	 *
	 * Days are resolved in the given timezone rather than in UTC, because a
	 * histogram is read against the reader's own calendar: an activity at 01:00
	 * local time belongs to that day for them regardless of where the day
	 * boundary falls in UTC. Passing a real DateTimeZone rather than a fixed
	 * offset is what keeps this correct across a DST transition inside the
	 * window.
	 *
	 * Bucketing happens in PHP on purpose. Grouping by day in SQL needs either
	 * integer division or a modulo, and neither is expressible through
	 * IQueryBuilder — a raw expression would have to be written differently for
	 * MySQL, PostgreSQL, Oracle and SQLite, which this app supports all four of.
	 * The query itself stays cheap: it selects one column, restricted to a single
	 * `affecteduser` and a timestamp range, which is exactly the
	 * `activity_user_time` index.
	 *
	 * `counts` is keyed by `Y-m-d` and omits days with no activity, so its size
	 * tracks real activity rather than the length of the window. `partialBefore`
	 * is the date from which counts are known to be incomplete, or null.
	 *
	 * @param int $from Start of the window as a Unix timestamp, inclusive
	 * @param int $to End of the window as a Unix timestamp, inclusive
	 *
	 * @return array{counts: array<string, int>, partialBefore: ?string}
	 */
	public function getDailyCounts(
		UserSettings $userSettings,
		string $user,
		string $filter,
		int $from,
		int $to,
		\DateTimeZone $timezone,
		string $objectType = '',
		int $objectId = 0,
		?SearchCriteria $search = null,
	): array {
		if ($user === '') {
			throw new \OutOfBoundsException('Invalid user', 1);
		}

		$activeFilter = null;
		try {
			$activeFilter = $this->activityManager->getFilterById($filter);
		} catch (FilterNotFoundException) {
			// Unknown filter => count everything, as the stream would show it
		}

		$query = $this->connection->getQueryBuilder();
		$query->select('timestamp')
			->from('activity');

		$this->applyStreamConditions($query, $userSettings, $user, $filter, $activeFilter, $objectType, $objectId, $search);

		$query->andWhere($query->expr()->gte('timestamp', $query->createNamedParameter($from, IQueryBuilder::PARAM_INT)));
		$query->andWhere($query->expr()->lte('timestamp', $query->createNamedParameter($to, IQueryBuilder::PARAM_INT)));

		// Newest first, so that hitting the guard below costs the oldest days
		// rather than the recent ones a reader is actually looking at
		$query->orderBy('timestamp', 'DESC');
		$query->setMaxResults(self::MAX_HISTOGRAM_ROWS + 1);

		$result = $query->executeQuery();
		$counts = [];
		$rows = 0;
		$oldestCounted = null;
		while ($row = $result->fetch()) {
			$rows++;
			if ($rows > self::MAX_HISTOGRAM_ROWS) {
				break;
			}
			$timestamp = (int)$row['timestamp'];
			$day = (new \DateTimeImmutable('@' . $timestamp))->setTimezone($timezone)->format('Y-m-d');
			$counts[$day] = ($counts[$day] ?? 0) + 1;
			$oldestCounted = $day;
		}
		$result->closeCursor();

		$partialBefore = null;
		if ($rows > self::MAX_HISTOGRAM_ROWS && $oldestCounted !== null) {
			// The day the guard cut off is only partly counted, so drop it and
			// tell the client where the data stops being trustworthy instead of
			// drawing a bar that understates the day
			unset($counts[$oldestCounted]);
			$partialBefore = $oldestCounted;
			$this->logger->debug('Activity histogram truncated at ' . self::MAX_HISTOGRAM_ROWS . ' rows', ['app' => 'activity']);
		}

		return ['counts' => $counts, 'partialBefore' => $partialBefore];
	}

	/**
	 * Narrow a stream query down to a date range, a file path search term,
	 * the account that authored the activity and/or a linked resource.
	 */
	private function applySearchCriteria(IQueryBuilder $query, SearchCriteria $criteria): void {
		if ($criteria->from !== null) {
			$query->andWhere($query->expr()->gte('timestamp', $query->createNamedParameter($criteria->from, IQueryBuilder::PARAM_INT)));
		}

		if ($criteria->to !== null) {
			$query->andWhere($query->expr()->lte('timestamp', $query->createNamedParameter($criteria->to, IQueryBuilder::PARAM_INT)));
		}

		if ($criteria->term !== null) {
			// escapeLikeParameter() keeps % and _ in the user's input literal
			$pattern = '%' . $this->connection->escapeLikeParameter($criteria->term) . '%';
			$query->andWhere($query->expr()->iLike('file', $query->createNamedParameter($pattern)));
		}

		if ($criteria->actor !== null) {
			$query->andWhere($query->expr()->eq('user', $query->createNamedParameter($criteria->actor)));
		}

		if ($criteria->resourceType !== null) {
			// A subquery rather than a join, as an activity may be linked to
			// several resources and must still only show up once
			$resources = $this->connection->getQueryBuilder();
			$resources->select('rs.activity_id')
				->from('activity_resource', 'rs')
				->where($resources->expr()->eq('rs.resource_type', $query->createNamedParameter($criteria->resourceType)));
			if ($criteria->resourceId !== null) {
				$resources->andWhere($resources->expr()->eq('rs.resource_id', $query->createNamedParameter($criteria->resourceId)));
			}
			$query->andWhere($query->expr()->in('activity_id', $query->createFunction($resources->getSQL())));
		}
	}

	private function getFirstKnownActivityHeader(string $user, string $sort): array {
		$fetchQuery = $this->connection->getQueryBuilder();
		$fetchQuery->select('activity_id')
			->from('activity')
			->where($fetchQuery->expr()->eq('affecteduser', $fetchQuery->createNamedParameter($user)))
			->orderBy('timestamp', ($sort === 'asc' ? 'ASC' : 'DESC'))
			->setMaxResults(1);
		$result = $fetchQuery->executeQuery();
		$activity = $result->fetch();
		$result->closeCursor();

		if ($activity !== false) {
			return ['X-Activity-First-Known' => (int)$activity['activity_id']];
		}
		return [];
	}

	/**
	 * Count the number of download activities for a given file
	 *
	 * @param string $user The affected user (file owner)
	 * @param int $objectId The file ID
	 * @param int|null $since Optional Unix timestamp; only count activities at or after this time
	 */
	public function countDownloads(string $user, int $objectId, ?int $since = null): int {
		$query = $this->connection->getQueryBuilder();
		$query->select($query->func()->count('activity_id', 'count'))
			->from('activity')
			->where($query->expr()->eq('affecteduser', $query->createNamedParameter($user)))
			->andWhere($query->expr()->eq('app', $query->createNamedParameter('files_sharing')))
			->andWhere($query->expr()->eq('type', $query->createNamedParameter('public_links')))
			->andWhere($query->expr()->eq('object_type', $query->createNamedParameter('files')))
			->andWhere($query->expr()->eq('object_id', $query->createNamedParameter($objectId, IQueryBuilder::PARAM_INT)));

		if ($since !== null) {
			$query->andWhere($query->expr()->gte('timestamp', $query->createNamedParameter($since, IQueryBuilder::PARAM_INT)));
		}

		$result = $query->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();

		return (int)($row['count'] ?? 0);
	}

	/**
	 * Verify that the filter is valid
	 */
	public function validateFilter(string $filterValue): string {
		switch ($filterValue) {
			case 'filter':
				return $filterValue;
			default:
				try {
					$this->activityManager->getFilterById($filterValue);
					return $filterValue;
				} catch (FilterNotFoundException) {
					return 'all';
				}
		}
	}

	/**
	 * Delete old events
	 *
	 * @param int $expireDays Minimum 1 day
	 */
	public function expire($expireDays = 365): void {
		$ttl = (60 * 60 * 24 * max(1, $expireDays));
		$timelimit = time() - $ttl;
		$conditions = [
			['timestamp', $timelimit, '<'],
		];

		$excludedUsers = $this->config->getSystemValue('activity_expire_exclude_users', []);
		if (is_array($excludedUsers)) {
			foreach ($excludedUsers as $user) {
				$conditions[] = ['affecteduser', $user, '!='];
			}
		}

		$this->deleteActivities($conditions);
	}

	/**
	 * Delete activities that match certain conditions
	 *
	 * @param array $conditions List of conditions that all have to be met (combined with AND).
	 *                          Each condition is a [column, value, operator] tuple, where the
	 *                          operator is optional and defaults to '=':
	 *                          ['field', 'value']        => `field` = 'value'
	 *                          ['field', 'value', '!=']  => `field` != 'value'
	 * @psalm-param list<array{0: string, 1: mixed, 2?: string}> $conditions
	 */
	public function deleteActivities(array $conditions): void {
		if ($this->connection->getDatabaseProvider() === IDBConnection::PLATFORM_MYSQL) {
			$this->logger->debug('Choosing chunked activity delete for MySQL/MariaDB', ['app' => 'activity']);
			$this->deleteActivitiesForMySQL($conditions);
			return;
		}
		$this->logger->debug('Choosing regular activity delete', ['app' => 'activity']);

		$this->connection->beginTransaction();
		try {
			// Remove the resources first, as they are found through their activity
			$activityQuery = $this->connection->getQueryBuilder();
			$activityQuery->select('activity_id')
				->from('activity');
			$resourceDeleteQuery = $this->connection->getQueryBuilder();
			$this->applyConditions($activityQuery, $conditions, $resourceDeleteQuery);
			$resourceDeleteQuery->delete('activity_resource')
				->where($resourceDeleteQuery->expr()->in('activity_id', $resourceDeleteQuery->createFunction($activityQuery->getSQL())));
			$resourceDeleteQuery->executeStatement();

			$deleteQuery = $this->connection->getQueryBuilder();
			$deleteQuery->delete('activity');
			$this->applyConditions($deleteQuery, $conditions);
			// Dont use chunked delete - let the DB handle the large row count natively
			$deleteQuery->executeStatement();

			$this->connection->commit();
		} catch (\Throwable $e) {
			$this->connection->rollBack();
			throw $e;
		}
	}

	/**
	 * Apply a list of conditions to a query, combined with AND.
	 *
	 * Using andWhere() for every condition is required: where() would replace any
	 * previously set restriction, silently dropping all but the last condition.
	 *
	 * @param array $conditions List of [column, value, operator] tuples; operator defaults to '='
	 * @psalm-param list<array{0: string, 1: mixed, 2?: string}> $conditions
	 * @param IQueryBuilder|null $parameterQuery Query to bind the values to, when $query is embedded into it as a subquery
	 */
	private function applyConditions(IQueryBuilder $query, array $conditions, ?IQueryBuilder $parameterQuery = null): void {
		$parameterQuery ??= $query;
		foreach ($conditions as $condition) {
			$column = $condition[0];
			$value = $condition[1];
			$operation = $condition[2] ?? '=';
			$query->andWhere($query->expr()->comparison($column, $operation, $parameterQuery->createNamedParameter($value)));
		}
	}

	public function getById(int $activityId): ?IEvent {
		$query = $this->connection->getQueryBuilder();
		$query->select('*')
			->from('activity')
			->where($query->expr()->eq('activity_id', $query->createNamedParameter($activityId)));

		$result = $query->executeQuery();
		if ($row = $result->fetch()) {
			$event = $this->activityManager->generateEvent();
			$event->setApp((string)$row['app'])
				->setType((string)$row['type'])
				->setAffectedUser((string)$row['affecteduser'])
				->setAuthor((string)$row['user'])
				->setTimestamp((int)$row['timestamp'])
				->setSubject((string)$row['subject'], (array)json_decode($row['subjectparams'], true))
				->setMessage((string)$row['message'], (array)json_decode($row['messageparams'], true))
				->setObject((string)$row['object_type'], (int)$row['object_id'], (string)$row['file'])
				->setLink((string)$row['link']);

			return $event;
		}

		return null;
	}

	/**
	 * Get the id of the first activity in the stream since a specified time
	 */
	public function getFirstActivitySince(string $user, int $timestamp): int {
		$query = $this->connection->getQueryBuilder();
		$query->select('activity_id')
			->from('activity')
			->where($query->expr()->eq('affecteduser', $query->createNamedParameter($user)))
			->andWhere($query->expr()->gt('timestamp', $query->createNamedParameter($timestamp, IQueryBuilder::PARAM_INT)))
			->orderBy('timestamp', 'ASC')
			->setMaxResults(1);

		$res = $query->executeQuery()->fetch(\PDO::FETCH_COLUMN);
		return (int)$res;
	}

	/**
	 * Get the number of activity items and the latest activity id since the specified activity
	 *
	 * @return array
	 */
	public function getActivitySince(string $user, int $since, bool $byOthers) {
		$query = $this->connection->getQueryBuilder();
		$nameParam = $query->createNamedParameter($user);
		$query->select($query->func()->count('activity_id', 'count'))
			->selectAlias($query->func()->max('activity_id'), 'max')
			->from('activity')
			->where($query->expr()->eq('affecteduser', $nameParam))
			->andWhere($query->expr()->gt('activity_id', $query->createNamedParameter($since, IQueryBuilder::PARAM_INT)));

		if ($byOthers) {
			$query->andWhere($query->expr()->neq('user', $nameParam));
		}

		return $query->executeQuery()->fetch() ?: [];
	}

	/**
	 * Add galera safe delete chunking if using mysql
	 * Stops us hitting wsrep_max_ws_rows when large row counts are deleted
	 */
	private function deleteActivitiesForMySQL(array $conditions): void {
		$query = $this->connection->getQueryBuilder();
		$query->select('activity_id')
			->from('activity');

		$this->applyConditions($query, $conditions);

		$query->setMaxResults(50000);
		$result = $query->executeQuery();
		$count = $result->rowCount();
		if ($count === 0) {
			return;
		}
		$ids = array_map(static fn (array $id): int => (int)$id[0], $result->fetchAll(\PDO::FETCH_NUM));
		$result->closeCursor();

		$queryResult = 0;
		$resourceDeleteQuery = $this->connection->getQueryBuilder();
		$resourceDeleteQuery->delete('activity_resource');
		$resourceDeleteQuery->where($resourceDeleteQuery->expr()->in('activity_id', $resourceDeleteQuery->createParameter('ids'), IQueryBuilder::PARAM_INT_ARRAY));
		$deleteQuery = $this->connection->getQueryBuilder();
		$deleteQuery->delete('activity');
		$deleteQuery->where($deleteQuery->expr()->in('activity_id', $deleteQuery->createParameter('ids'), IQueryBuilder::PARAM_INT_ARRAY));
		foreach (array_chunk($ids, 1000) as $chunk) {
			// Remove the resources first, so an interrupted run leaves no orphans
			$resourceDeleteQuery->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$resourceDeleteQuery->executeStatement();
			$deleteQuery->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$queryResult += $deleteQuery->executeStatement();
		}
		if ($queryResult === 50000) {
			$this->deleteActivitiesForMySQL($conditions);
		}
	}
}
