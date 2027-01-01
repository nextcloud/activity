<?php

declare(strict_types=1);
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

namespace OCA\Activity;

use OC\Files\Config\CachedMountFileInfo;
use OC\TagManager;
use OC\Tags;
use OCA\Activity\Extension\Files;
use OCA\Activity\Extension\Files_Sharing;
use OCA\Activity\Tests\TestCase;
use OCA\Files_Sharing\SharedMount;
use OCP\Activity\IEvent;
use OCP\Activity\IManager;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\Config\IMountProviderCollection;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Notification\IManager as NotificationManager;
use OCP\Server;
use OCP\Share\IManager as ShareIManager;
use OCP\Share\IShare;
use OCP\Share\IShareHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * Class FilesHooksTest
 * Testing the public methods with internals being mocked out
 * @package OCA\Activity
 */
#[Group('DB')]
class FilesHooksTest extends TestCase {
	protected FilesHooks $filesHooks;
	protected IManager&MockObject $activityManager;
	protected Data&MockObject $data;
	protected UserSettings&MockObject $settings;
	protected IGroupManager&MockObject $groupManager;
	protected IRootFolder&MockObject $rootFolder;
	protected IShareHelper&MockObject $shareHelper;
	protected IURLGenerator&MockObject $urlGenerator;
	protected IUserMountCache&MockObject $userMountCache;
	protected IConfig&MockObject $config;
	protected NotificationGenerator&MockObject $notificationGenerator;
	protected NotificationManager&MockObject $notificationManager;
	protected TagManager&MockObject $tagManager;
	protected Tags&MockObject $tags;
	protected (OCA\Circles\CirclesManager&MockObject)|null $teamManager = null;
	private IFileAccess&MockObject $fileAccess;
	private IMountProviderCollection&MockObject $mountProviderCollection;

	protected function setUp(): void {
		parent::setUp();

		$this->activityManager = $this->createMock(IManager::class);
		$this->data = $this->createMock(Data::class);
		$this->settings = $this->createMock(UserSettings::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->shareHelper = $this->createMock(IShareHelper::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->userMountCache = $this->createMock(IUserMountCache::class);
		$this->config = $this->createMock(IConfig::class);
		$this->notificationGenerator = $this->createMock(NotificationGenerator::class);
		$this->notificationManager = $this->createMock(NotificationManager::class);
		$this->tags = $this->createMock(Tags::class);
		$this->teamManager = null;
		$this->tagManager = $this->createMock(TagManager::class);
		$this->tagManager->method('getUsersFavoritingObject')
			->willReturn([]);
		$this->tagManager->method('load')
			->willReturn($this->tags);
		$this->fileAccess = $this->createMock(IFileAccess::class);
		$this->mountProviderCollection = $this->createMock(IMountProviderCollection::class);

		$this->filesHooks = $this->getFilesHooks();
	}

	protected function getFilesHooks(array $mockedMethods = [], ?string $user = 'user'): FilesHooks {
		$currentUser = $this->createMock(CurrentUser::class);
		$currentUser
			->method('getUID')
			->willReturn($user);
		$currentUser
			->method('getUserIdentifier')
			->willReturn($user ?? '');
		/** @var LoggerInterface $logger */
		$logger = $this->createMock(LoggerInterface::class);

		if (!empty($mockedMethods)) {
			return $this->getMockBuilder(FilesHooks::class)
				->setConstructorArgs([
					$this->activityManager,
					$this->data,
					$this->settings,
					$this->groupManager,
					$this->rootFolder,
					$this->shareHelper,
					Server::get(IDBConnection::class),
					$this->urlGenerator,
					$logger,
					$currentUser,
					$this->userMountCache,
					$this->config,
					$this->notificationGenerator,
					$this->notificationManager,
					$this->tagManager,
					$this->teamManager,
					$this->fileAccess,
					$this->mountProviderCollection,
				])
				->onlyMethods($mockedMethods)
				->getMock();
		}

		return new FilesHooks(
			$this->activityManager,
			$this->data,
			$this->settings,
			$this->groupManager,
			$this->rootFolder,
			$this->shareHelper,
			Server::get(IDBConnection::class),
			$this->urlGenerator,
			$logger,
			$currentUser,
			$this->userMountCache,
			$this->config,
			$this->notificationGenerator,
			$this->notificationManager,
			$this->tagManager,
			$this->teamManager,
			$this->fileAccess,
			$this->mountProviderCollection,
		);
	}

	protected function getUserMock(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user
			->method('getUID')
			->willReturn($uid);
		return $user;
	}

	protected function getCachedMountFileInfo(string $uid): CachedMountFileInfo {
		return new CachedMountFileInfo(
			$this->getUserMock($uid),
			1,
			1,
			'/' . $uid . '/files',
			null,
			'',
			'path',
			'files/path'
		);
	}

	public static function dataFileCreate(): array {
		return [
			['user', false, 'created_self', 'created_by', Files::TYPE_SHARE_CREATED],
			['', true, '', 'created_public', Files_Sharing::TYPE_PUBLIC_UPLOAD],
			['', false, 'created_self', 'created_by', Files::TYPE_SHARE_CREATED],
			// logged-in user uploading to a public share link → treated as regular upload
			['user', true, 'created_self', 'created_by', Files::TYPE_SHARE_CREATED],
		];
	}

	#[DataProvider('dataFileCreate')]
	public function testFileCreate(string $currentUser, bool $isPublicShare, string $selfSubject, string $othersSubject, string $type): void {
		$currentUserMock = $this->createMock(CurrentUser::class);
		$currentUserMock->method('getUID')->willReturn($currentUser);
		$currentUserMock->method('getUserIdentifier')->willReturn($currentUser);
		$currentUserMock->method('isPublicShareToken')->willReturn($isPublicShare);

		$logger = $this->createMock(LoggerInterface::class);

		$filesHooks = $this->getMockBuilder(FilesHooks::class)
			->setConstructorArgs([
				$this->activityManager,
				$this->data,
				$this->settings,
				$this->groupManager,
				$this->rootFolder,
				$this->shareHelper,
				Server::get(IDBConnection::class),
				$this->urlGenerator,
				$logger,
				$currentUserMock,
				$this->userMountCache,
				$this->config,
				$this->notificationGenerator,
				$this->notificationManager,
				$this->tagManager,
				$this->teamManager,
				$this->fileAccess,
				$this->mountProviderCollection,
			])
			->onlyMethods(['addNotificationsForFileAction'])
			->getMock();

		$node = $this->getNodeMock(42, '/user/files/path');
		$filesHooks->expects($this->once())
			->method('addNotificationsForFileAction')
			->with($node, $type, $selfSubject, $othersSubject);

		$filesHooks->fileCreate($node);
	}

	public static function dataFileCreateUser(): array {
		return [
			['user'],
			[''],
		];
	}

	#[DataProvider('dataFileCreateUser')]
	public function testFileCreateRoot(string $currentUser): void {
		$filesHooks = $this->getFilesHooks([
			'addNotificationsForFileAction',
		], $currentUser);

		$filesHooks->expects($this->never())
			->method('addNotificationsForFileAction');

		$filesHooks->fileCreate($this->getNodeMock(42, '/user/files', false));
	}

	public function testFileUpdate(): void {
		$filesHooks = $this->getFilesHooks([
			'addNotificationsForFileAction',
		]);

		$node = $this->getNodeMock(42, '/user/files/path');
		$filesHooks->expects($this->once())
			->method('addNotificationsForFileAction')
			->with($node, Files::TYPE_FILE_CHANGED, 'changed_self', 'changed_by');

		$filesHooks->fileUpdate($node);
	}

	public function testFileDelete(): void {
		$filesHooks = $this->getFilesHooks([
			'addNotificationsForFileAction',
		]);

		$node = $this->getNodeMock(42, '/user/files/path');
		$filesHooks->expects($this->once())
			->method('addNotificationsForFileAction')
			->with($node, Files::TYPE_SHARE_DELETED, 'deleted_self', 'deleted_by');

		$filesHooks->fileDelete($node);
	}

	public function testFileRestore(): void {
		$filesHooks = $this->getFilesHooks([
			'addNotificationsForFileAction',
		]);

		$node = $this->getNodeMock(42, '/user/files/folder/file.txt');
		$filesHooks->expects($this->once())
			->method('addNotificationsForFileAction')
			->with($node, Files::TYPE_SHARE_RESTORED, 'restored_self', 'restored_by');

		$filesHooks->fileRestore($node);
	}

	public function testAddNotificationsForFileActionPartFile(): void {
		$filesHooks = $this->getFilesHooks([
			'getSourcePathAndOwner',
		]);

		$filesHooks->expects($this->never())
			->method('getSourcePathAndOwner');

		self::invokePrivate($filesHooks, 'addNotificationsForFileAction', [$this->getNodeMock(42, '/user/files/test.txt.part'), '', '', '']);
	}

	public static function dataAddNotificationsForFileAction(): array {
		return [
			[
				[
					'email' => ['user' => 42],
					'notification' => ['user' => true],
				],
				'mountCacheUsed' => false,
				'isFavorite' => true,
				'addNotifications' => [
					'user' => [
						'subject' => 'restored_self',
						'subject_params' => [[1337 => '/user/files/path']],
						'path' => '/user/files/path',
						'notification' => true,
						'email' => 42,
					],
					'user1' => [
						'subject' => 'restored_by',
						'subject_params' => [[1337 => '/user1/files/path'], 'user'],
						'path' => '/user1/files/path',
						'notification' => false,
						'email' => 0,
					],
				],
			],
			[
				[
					'email' => [],
					'notification' => ['user1' => false],
				],
				'mountCacheUsed' => false,
				'isFavorite' => true,
				'addNotifications' => [
					'user' => [
						'subject' => 'restored_self',
						'subject_params' => [[1337 => '/user/files/path']],
						'path' => '/user/files/path',
						'notification' => false,
						'email' => 0,
					],
					'user1' => [
						'subject' => 'restored_by',
						'subject_params' => [[1337 => '/user1/files/path'], 'user'],
						'path' => '/user1/files/path',
						'notification' => false,
						'email' => 0,
					],
				],
			],
			[
				[
					'email' => ['user' => 42],
					'notification' => ['user' => false],
				],
				'mountCacheUsed' => true,
				'isFavorite' => true,
				'addNotifications' => [
					'user' => [
						'subject' => 'restored_self',
						'subject_params' => [[1337 => '/path']],
						'path' => '/path',
						'notification' => false,
						'email' => 42,
					],
					'user1' => [
						'subject' => 'restored_by',
						'subject_params' => [[1337 => '/path'], 'user'],
						'path' => '/path',
						'notification' => false,
						'email' => 0,
					],
				],
			],
			[
				[
					'email' => [],
					'notification' => ['user1' => true],
				],
				'mountCacheUsed' => true,
				'isFavorite' => true,
				'addNotifications' => [
					'user' => [
						'subject' => 'restored_self',
						'subject_params' => [[1337 => '/path']],
						'path' => '/path',
						'notification' => false,
						'email' => 0,
					],
					'user1' => [
						'subject' => 'restored_by',
						'subject_params' => [[1337 => '/path'], 'user'],
						'path' => '/path',
						'notification' => true,
						'email' => 0,
					],
				],
			],
		];
	}

	#[DataProvider('dataAddNotificationsForFileAction')]
	public function testAddNotificationsForFileAction(array $filterUsers, bool $mountCacheUsed, bool $isFavorite, array $addNotifications): void {
		$filesHooks = $this->getFilesHooks([
			'getSourcePathAndOwner',
			'getUserPathsFromPath',
			'addNotificationsForUser',
		]);

		if ($isFavorite) {
			$this->tagManager->method('getUsersFavoritingObject')
				->willReturn(['user', 'user1', 'user2']);
		}

		$node = $this->getNodeMock(1337, '/user/files/path');
		$filesHooks->expects($this->once())
			->method('getSourcePathAndOwner')
			->with($node)
			->willReturn(['/owner/path', 'owner', 1337]);
		$filesHooks->expects($this->once())
			->method('getUserPathsFromPath')
			->with('/owner/path', 'owner')
			->willReturn([
				'ownerPath' => '/owner/path',
				'users' => [
					'user' => '/user/files/path',
					'user1' => '/user1/files/path',
					'user2' => '/user2/files/path',
				],
				'remotes' => [],
			]);

		$this->config->expects($this->once())
			->method('getSystemValueBool')
			->with('activity_use_cached_mountpoints', false)
			->willReturn($mountCacheUsed);

		if ($mountCacheUsed) {
			$this->userMountCache->expects($this->once())
				->method('getMountsForFileId')
				->willReturn([
					new CachedMountFileInfo(
						$this->getUserMock('user'),
						1,
						1,
						'/user/files',
						null,
						'',
						'path',
						'files/path'
					),
					new CachedMountFileInfo(
						$this->getUserMock('user1'),
						1,
						1,
						'/user1/files',
						null,
						'',
						'path',
						'files/path'
					),
					new CachedMountFileInfo(
						$this->getUserMock('user2'),
						1,
						1,
						'/user2/files',
						null,
						'',
						'path',
						'files/path'
					)
				]);
		} else {
			$this->userMountCache->expects($this->never())
				->method('getMountsForFileId');
		}

		$this->settings->expects($this->exactly(2))
			->method('filterUsersBySetting')
			->willReturnCallback(fn ($users, $method) => $filterUsers[$method]);

		$addCalls = [];
		foreach ($addNotifications as $user => $arguments) {
			$addCalls[] = [
				$user,
				$arguments['subject'],
				$arguments['subject_params'],
				1337,
				$arguments['path'],
				true,
				$arguments['email'],
				$arguments['notification'],
				Files::TYPE_SHARE_RESTORED,
			];
		}
		$receivedActivities = [];
		$filesHooks
			->method('addNotificationsForUser')
			->willReturnCallback(function (...$params) use (&$receivedActivities): void {
				$receivedActivities[] = $params;
			});

		self::invokePrivate($filesHooks, 'addNotificationsForFileAction', [$node, Files::TYPE_SHARE_RESTORED, 'restored_self', 'restored_by']);

		$this->assertEquals($addCalls, array_slice($receivedActivities, 0, count($addCalls)));
	}

	public static function dataAddNotificationsForFileActionNumericUserIds(): array {
		return [
			'access list only' => [
				false,
				[
					['56', 'created_self', false, false],
					['55', 'created_by', 20, true],
				],
			],
			'access list and cached mounts' => [
				true,
				[
					['56', 'created_self', false, false],
					['55', 'created_by', 20, true],
					['232', 'created_by', 30, true],
				],
			],
		];
	}

	/**
	 * Numeric user IDs become integer array keys, they must not be renumbered
	 * when the recipient lists and the notification settings are merged.
	 */
	#[DataProvider('dataAddNotificationsForFileActionNumericUserIds')]
	public function testAddNotificationsForFileActionNumericUserIds(bool $mountCacheUsed, array $expected): void {
		// User 55 favorited the file, so their settings are merged from two lookups
		$this->tagManager = $this->createMock(TagManager::class);
		$this->tagManager->method('getUsersFavoritingObject')
			->willReturn(['55']);
		$filesHooks = $this->getFilesHooks([
			'getSourcePathAndOwner',
			'getUserPathsFromPath',
			'addNotificationsForUser',
		], '56');

		$filesHooks->method('getSourcePathAndOwner')
			->willReturn(['/path', '56', 1337]);
		$filesHooks->method('getUserPathsFromPath')
			->willReturn([
				'ownerPath' => '/path',
				'users' => ['56' => '/path', '55' => '/path'],
				'remotes' => [],
			]);

		$this->config->expects($this->once())
			->method('getSystemValueBool')
			->with('activity_use_cached_mountpoints', false)
			->willReturn($mountCacheUsed);
		$this->userMountCache->method('getMountsForFileId')
			->willReturn([
				$this->getCachedMountFileInfo('56'),
				$this->getCachedMountFileInfo('232'),
			]);

		$settings = [
			'email' => ['55' => 20, '232' => 30],
			'notification' => ['232' => true],
		];
		$favoriteSettings = [
			'email' => [],
			'notification' => ['55' => true],
		];
		$this->settings->method('filterUsersBySetting')
			->willReturnCallback(fn (array $users, string $method, string $type): array => array_intersect_key(
				$type === Files::TYPE_FAVORITE_CHANGED ? $favoriteSettings[$method] : $settings[$method],
				array_flip($users),
			));

		$received = [];
		$filesHooks->method('addNotificationsForUser')
			->willReturnCallback(function ($user, $subject, $subjectParams, $fileId, $path, $isFile, $email, $notification) use (&$received): void {
				$received[] = [$user, $subject, $email, $notification];
			});

		self::invokePrivate($filesHooks, 'addNotificationsForFileAction', [$this->getNodeMock(1337, '/56/files/path'), Files::TYPE_SHARE_CREATED, 'created_self', 'created_by']);

		$this->assertSame($expected, $received);
	}

	public function testFileRenamingNumericUserIdsWithMountCache(): void {
		$filesHooks = $this->getFilesHooks([
			'getSourcePathAndOwner',
			'getUserPathsFromPath',
			'addNotificationsForUser',
		], '56');

		$filesHooks->method('getSourcePathAndOwner')
			->willReturn(['/folder', '56', 42]);
		$filesHooks->method('getUserPathsFromPath')
			->willReturn([
				'users' => ['56' => '/folder', '55' => '/folder'],
				'remotes' => [],
			]);

		$this->config->expects($this->once())
			->method('getSystemValueBool')
			->with('activity_use_cached_mountpoints', false)
			->willReturn(true);
		$this->userMountCache->method('getMountsForFileId')
			->willReturn([
				$this->getCachedMountFileInfo('56'),
				$this->getCachedMountFileInfo('232'),
			]);
		$this->settings->method('filterUsersBySetting')
			->willReturn([]);

		$received = [];
		$filesHooks->method('addNotificationsForUser')
			->willReturnCallback(function ($user, $subject) use (&$received): void {
				$received[] = [$user, $subject];
			});

		$target = $this->getNodeMock(42, '/56/files/folder/new.txt');
		$target->method('getParent')
			->willReturn($this->getNodeMock(23, '/56/files/folder', false));

		self::invokePrivate($filesHooks, 'fileRenaming', [$this->getNodeMock(42, '/56/files/folder/old.txt'), $target]);

		$this->assertSame([
			['56', 'renamed_self'],
			['55', 'renamed_by'],
			['232', 'renamed_by'],
		], $received);
	}

	public function testFileMoveNumericUserIdsWithMountCache(): void {
		$filesHooks = $this->getFilesHooks([
			'getSourcePathAndOwner',
			'getUserPathsFromPath',
			'addNotificationsForUser',
		], '56');

		$sourceParent = $this->getNodeMock(10, '/56/files/a', false);
		$targetParent = $this->getNodeMock(11, '/56/files/b', false);
		$source = $this->getNodeMock(42, '/56/files/a/file.txt');
		$source->method('getParent')
			->willReturn($sourceParent);
		$target = $this->getNodeMock(42, '/56/files/b/file.txt');
		$target->method('getParent')
			->willReturn($targetParent);

		$filesHooks->method('getSourcePathAndOwner')
			->willReturnCallback(fn (Node $node): array => match ($node) {
				$sourceParent => ['/a', '56', 10],
				$targetParent => ['/b', '56', 11],
				$source => ['/a/file.txt', '56', 42],
				$target => ['/b/file.txt', '56', 42],
			});
		$filesHooks->method('getUserPathsFromPath')
			->willReturnCallback(fn (string $path): array => [
				'users' => $path === '/a' ? ['56' => '/a', '55' => '/a'] : ['56' => '/b'],
				'remotes' => [],
			]);

		$this->config->method('getSystemValueBool')
			->with('activity_use_cached_mountpoints', false)
			->willReturn(true);
		$this->userMountCache->expects($this->exactly(2))
			->method('getMountsForFileId')
			->with(42)
			->willReturnOnConsecutiveCalls(
				[$this->getCachedMountFileInfo('232')],
				[$this->getCachedMountFileInfo('77')],
			);
		$this->settings->method('filterUsersBySetting')
			->willReturn([]);

		$received = [];
		$filesHooks->method('addNotificationsForUser')
			->willReturnCallback(function ($user, $subject) use (&$received): void {
				$received[] = [$user, $subject];
			});

		$filesHooks->fileMove($source, $target);
		$filesHooks->fileMovePost($source, $target);

		$this->assertSame([
			['55', 'deleted_by'],
			['232', 'deleted_by'],
			['77', 'created_by'],
			['56', 'moved_self'],
		], $received);
	}

	public function testFileMoveCollectsOldAccessList(): void {
		$filesHooks = $this->getFilesHooks([
			'getSourcePathAndOwner',
			'getUserPathsFromPath',
		]);

		$parent = $this->getNodeMock(23, '/user/files/folder', false);
		$source = $this->getNodeMock(42, '/user/files/folder/file.txt');
		$source->method('getParent')
			->willReturn($parent);
		$filesHooks->expects($this->once())
			->method('getSourcePathAndOwner')
			->with($parent)
			->willReturn(['/folder', 'owner', 23]);
		$filesHooks->expects($this->once())
			->method('getUserPathsFromPath')
			->with('/folder', 'owner')
			->willReturn(['users' => ['user' => '/folder'], 'remotes' => []]);

		$filesHooks->fileMove($source, $this->getNodeMock(42, '/user/files/target/file.txt'));

		$this->assertSame('moveCross', self::invokePrivate($filesHooks, 'moveCase'));
		$this->assertSame(['users' => ['user' => '/folder'], 'remotes' => []], self::invokePrivate($filesHooks, 'oldAccessList'));
	}

	public function testFileMoveOldPathNotResolvable(): void {
		$filesHooks = $this->getFilesHooks([
			'getSourcePathAndOwner',
			'getUserPathsFromPath',
			'fileRenaming',
			'fileMoving',
		]);

		$source = $this->getNodeMock(42, '/user/files/folder/file.txt');
		$source->method('getParent')
			->willThrowException(new NotFoundException('File with id "1337" has not been found.'));
		$filesHooks->expects($this->never())
			->method('getSourcePathAndOwner');
		$filesHooks->expects($this->never())
			->method('getUserPathsFromPath');
		$filesHooks->expects($this->never())
			->method('fileRenaming');
		$filesHooks->expects($this->never())
			->method('fileMoving');

		$filesHooks->fileMove($source, $this->getNodeMock(42, '/user/files/target/file.txt'));

		$this->assertFalse(self::invokePrivate($filesHooks, 'moveCase'));

		// the post hook must be a no-op instead of failing on the missing state
		$filesHooks->fileMovePost($this->getNodeMock(42, '/user/files/folder/file.txt'), $this->getNodeMock(42, '/user/files/target/file.txt'));
	}

	public function testFileMovePostRename(): void {
		$filesHooks = $this->getFilesHooks([
			'fileRenaming',
			'fileMoving',
		]);

		$source = $this->getNodeMock(42, '/user/files/folder/old.txt');
		$target = $this->getNodeMock(42, '/user/files/folder/new.txt');
		$filesHooks->expects($this->once())
			->method('fileRenaming')
			->with($source, $target);
		$filesHooks->expects($this->never())
			->method('fileMoving');

		$filesHooks->fileMove($source, $target);
		$filesHooks->fileMovePost($source, $target);

		$this->assertFalse(self::invokePrivate($filesHooks, 'moveCase'));
	}

	public function testFileMovingWithoutOldAccessList(): void {
		$filesHooks = $this->getFilesHooks([
			'getSourcePathAndOwner',
		]);

		$filesHooks->expects($this->never())
			->method('getSourcePathAndOwner');

		self::invokePrivate($filesHooks, 'fileMoving', [$this->getNodeMock(42, '/user/files/folder/file.txt'), $this->getNodeMock(42, '/user/files/target/file.txt')]);
	}

	private function getNodeMock(int $fileId = 1337, string $path = 'path', bool $isFile = true): Node&MockObject {
		if ($isFile) {
			$node = $this->createMock(File::class);
		} else {
			$node = $this->createMock(Folder::class);
		}
		$node->method('getId')
			->willReturn($fileId);
		$node->method('getPath')
			->willReturn($path);
		$node->method('getName')
			->willReturn(basename($path));
		return $node;
	}

	public static function dataGetSourcePathAndOwner(): array {
		return [
			'own file' => ['user', 'user', false, 'user'],
			'file shared by another user' => ['user', 'owner', false, 'owner'],
			'node without owner' => ['user', null, false, 'user'],
			'federated share' => ['user', 'owner', true, 'user'],
			'no current user' => [null, null, false, 'pathuser'],
		];
	}

	#[DataProvider('dataGetSourcePathAndOwner')]
	public function testGetSourcePathAndOwner(?string $currentUser, ?string $owner, bool $isExternalStorage, string $expectedOwner): void {
		$filesHooks = $this->getFilesHooks(['getOwnerPathById'], $currentUser);

		$node = $this->getNodeMock(42, '/pathuser/files/folder/file.txt');
		$ownerUser = null;
		if ($owner !== null) {
			$ownerUser = $this->createMock(IUser::class);
			$ownerUser->method('getUID')
				->willReturn($owner);
		}
		$node->method('getOwner')
			->willReturn($ownerUser);
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')
			->with(\OCA\Files_Sharing\External\Storage::class)
			->willReturn($isExternalStorage);
		$node->method('getStorage')
			->willReturn($storage);

		$filesHooks->expects($this->once())
			->method('getOwnerPathById')
			->with($expectedOwner, 42)
			->willReturn('/owner/path');

		$this->assertSame(['/owner/path', $expectedOwner, 42], self::invokePrivate($filesHooks, 'getSourcePathAndOwner', [$node]));
	}

	public function testGetSourcePathAndOwnerNodeNotFound(): void {
		$filesHooks = $this->getFilesHooks(['getOwnerPathById']);

		$node = $this->createMock(File::class);
		$node->method('getPath')
			->willReturn('/user/files/folder/file.txt');
		$node->method('getOwner')
			->willThrowException(new NotFoundException());
		$node->method('getId')
			->willThrowException(new NotFoundException());
		$node->method('getStorage')
			->willReturn($this->createMock(IStorage::class));

		$filesHooks->expects($this->never())
			->method('getOwnerPathById');

		$this->assertSame(['/folder/file.txt', 'user', 0], self::invokePrivate($filesHooks, 'getSourcePathAndOwner', [$node]));
	}

	public static function dataGetOwnerPathById(): array {
		return [
			['/owner/files/folder/file.txt', '/folder/file.txt'],
			['/owner/files', '/'],
		];
	}

	#[DataProvider('dataGetOwnerPathById')]
	public function testGetOwnerPathById(string $absolutePath, string $expected): void {
		$node = $this->getNodeMock(42, $absolutePath);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')
			->with(42)
			->willReturn($node);
		$userFolder->method('getRelativePath')
			->with($absolutePath)
			->willReturn($expected);
		$this->rootFolder->method('getUserFolder')
			->with('owner')
			->willReturn($userFolder);

		$this->assertSame($expected, self::invokePrivate($this->filesHooks, 'getOwnerPathById', ['owner', 42]));
	}

	public function testGetOwnerPathByIdNotFound(): void {
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')
			->with(42)
			->willReturn(null);
		$this->rootFolder->method('getUserFolder')
			->with('owner')
			->willReturn($userFolder);

		$this->expectException(NotFoundException::class);
		self::invokePrivate($this->filesHooks, 'getOwnerPathById', ['owner', 42]);
	}

	public function testGetOwnerPathByIdOutsideUserFolder(): void {
		$node = $this->getNodeMock(42, '/other/files/file.txt');
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')
			->with(42)
			->willReturn($node);
		$userFolder->method('getRelativePath')
			->willReturn(null);
		$this->rootFolder->method('getUserFolder')
			->with('owner')
			->willReturn($userFolder);

		$this->expectException(NotFoundException::class);
		self::invokePrivate($this->filesHooks, 'getOwnerPathById', ['owner', 42]);
	}

	public function testHookShareWithUser(): void {
		$filesHooks = $this->getFilesHooks([
			'shareWithUser',
		]);

		$node = $this->getNodeMock();

		$filesHooks->expects($this->once())
			->method('shareWithUser')
			->with('u1', $node, 'path');

		/** @var ShareIManager $manager */
		$manager = Server::get(ShareIManager::class);
		$share = $manager->newShare();
		$share->setSharedWith('u1');
		$share->setShareType(IShare::TYPE_USER);
		$share->setTarget('path');
		$share->setNode($node);

		$filesHooks->share($share);
	}

	public function testHookShareWithGroup(): void {
		$filesHooks = $this->getFilesHooks([
			'shareWithGroup',
		]);

		$node = $this->getNodeMock();

		$filesHooks->expects($this->once())
			->method('shareWithGroup')
			->with('g1', $node, 'path', 42);

		/** @var ShareIManager $manager */
		$manager = Server::get(ShareIManager::class);
		$share = $manager->newShare();
		$share->setId('42');
		$share->setSharedWith('g1');
		$share->setShareType(IShare::TYPE_GROUP);
		$share->setTarget('path');
		$share->setNode($node);

		$filesHooks->share($share);
	}

	public function testShareViaPublicLink(): void {
		$filesHooks = $this->getFilesHooks([
			'shareByLink',
		]);

		$node = $this->getNodeMock(1337, 'thepath');

		$filesHooks->expects($this->once())
			->method('shareByLink')
			->with($node, 'admin');

		/** @var ShareIManager $manager */
		$manager = Server::get(ShareIManager::class);
		$share = $manager->newShare();
		$share->setShareType(IShare::TYPE_LINK);
		$share->setNodeType('file');
		$share->setNode($node);
		$share->setSharedBy('admin');

		$filesHooks->share($share);
	}

	public static function dataShareWithUser(): array {
		return [
			['file', '/path.txt'],
			['folder', '/path.txt'],
		];
	}

	#[DataProvider('dataShareWithUser')]
	public function testShareWithUser(string $itemType, string $fileTarget): void {
		$isFile = $itemType === 'file';
		$filesHooks = $this->getFilesHooks([
			'shareNotificationForSharer',
			'addNotificationsForUser',
			'shareNotificationForOriginalOwners',
		]);

		$this->settings->expects($this->exactly(3))
			->method('getUserSetting')
			->willReturnMap(
				[
					['recipient', 'notification', Files_Sharing::TYPE_SHARED, true],
					['recipient', 'email', Files_Sharing::TYPE_SHARED, true],
					['recipient', 'setting', 'batchtime', 42],
				]
			);

		$node = $this->getNodeMock(1337, 'path.txt', $isFile);
		$filesHooks->expects($this->once())
			->method('shareNotificationForSharer')
			->with('shared_user_self', 'recipient', $node);
		$filesHooks->expects($this->once())
			->method('addNotificationsForUser')
			->with(
				'recipient',
				'shared_with_by',
				[[1337 => $fileTarget], 'user'],
				1337,
				$fileTarget,
				$isFile,
				42,
				true
			);

		self::invokePrivate($filesHooks, 'shareWithUser', [
			'recipient', $node, $fileTarget, true
		]);
	}

	public function testShareWithGroupNonExisting(): void {
		$filesHooks = $this->getFilesHooks([
			'shareNotificationForSharer'
		]);

		$this->groupManager->expects($this->once())
			->method('get')
			->with('no-group')
			->willReturn(null);

		$filesHooks->expects($this->never())
			->method('shareNotificationForSharer');

		self::invokePrivate($filesHooks, 'shareWithGroup', [
			'no-group', $this->getNodeMock(), '', 0, true
		]);
	}

	public static function dataShareWithGroup(): array {
		return [
			[
				[
					[],
				], 0, 0, [], [], []
			],
			[
				[
					['user1'],
					[],
				], 2, 1, [], [], []
			],
			[
				[
					['user1'],
					[],
				],
				2, 1,
				['user1'],
				[
					[['user1'], 'notification', Files_Sharing::TYPE_SHARED, ['user1' => true]],
					[['user1'], 'email', Files_Sharing::TYPE_SHARED, []],
				],
				[
					'user1' => [
						'subject' => 'shared_with_by',
						'subject_params' => [[42 => '/file'], 'user'],
						'path' => '/file',
						'notification' => true,
						'email' => 0,
					],
				],
			],
			[
				[
					['user1'],
					[],
				],
				2, 1,
				['user1'],
				[
					[['user1'], 'notification', Files_Sharing::TYPE_SHARED, ['user1' => false]],
					[['user1'], 'email', Files_Sharing::TYPE_SHARED, ['user1' => false]],
				],
				[],
			],
			[
				[
					['user'],
					[],
				],
				0, 0,
				['user1'],
				[],
				[],
			],
		];
	}

	#[DataProvider('dataShareWithGroup')]
	public function testShareWithGroup(array $usersInGroup, int $settingCalls, int $fixCalls, array $settingUsers, array $settingsReturn, array $addNotifications): void {
		foreach ($usersInGroup as &$users) {
			$users = array_map($this->getUserMock(...), $users);
		}

		$node = $this->getNodeMock(42);

		$filesHooks = $this->getFilesHooks([
			'shareNotificationForSharer',
			'addNotificationsForUser',
			'fixPathsForShareExceptions',
			'shareNotificationForOriginalOwners',
		]);

		$group = $this->createMock(IGroup::class);
		$group
			->method('searchUsers')
			->with('')
			->willReturnOnConsecutiveCalls(...$usersInGroup);

		$this->groupManager->expects($this->once())
			->method('get')
			->with('group1')
			->willReturn($group);

		$this->settings->expects($this->exactly($settingCalls))
			->method('filterUsersBySetting')
			->willReturnCallback(function ($users, $method, $type) use ($settingsReturn): array {
				foreach ($settingsReturn as [$u, $m, $t, $v]) {
					if ($u === $users && $m === $method && $t === $type) {
						return $v;
					}
				}
				return [];
			});

		$filesHooks->expects($this->once())
			->method('shareNotificationForSharer')
			->with('shared_group_self', 'group1', $node);
		$filesHooks->expects($this->exactly($fixCalls))
			->method('fixPathsForShareExceptions')
			->with($this->anything(), 1337)
			->willReturnArgument(0);
		$filesHooks->expects($this->once())
			->method('shareNotificationForOriginalOwners')
			->with('user', 'reshared_group_by', 'group1', $node)
			->willReturnArgument(0);

		$addCalls = [];
		foreach ($addNotifications as $user => $arguments) {
			$addCalls[] = [
				$user,
				$arguments['subject'],
				$arguments['subject_params'],
				42,
				$arguments['path'],
				true,
				$arguments['email'],
				$arguments['notification'],
				Files_Sharing::TYPE_SHARED,
			];
		}
		$receivedActivities = [];
		$filesHooks
			->method('addNotificationsForUser')
			->willReturnCallback(function (...$params) use (&$receivedActivities): void {
				$receivedActivities[] = $params;
			});

		self::invokePrivate($filesHooks, 'shareWithGroup', [
			'group1', $node, '/file', 1337
		]);
		$this->assertEquals($addCalls, $receivedActivities);
	}

	public function testReshareNotificationForSharer(): void {
		$filesHooks = $this->getFilesHooks([
			'addNotificationsForUser',
		]);

		$this->settings->expects($this->exactly(3))
			->method('getUserSetting')
			->willReturnMap([
				['owner', 'notification', Files_Sharing::TYPE_SHARED, true],
				['owner', 'email', Files_Sharing::TYPE_SHARED, true],
				['owner', 'setting', 'batchtime', 21],
			]);

		$filesHooks->expects($this->once())
			->method('addNotificationsForUser')
			->with(
				'owner',
				'reshared_link_by',
				[[42 => '/path'], 'user', ''],
				42,
				'/path',
				true,
				true,
				21
			);

		self::invokePrivate($filesHooks, 'reshareNotificationForSharer', ['owner', 'reshared_link_by', '', 42, '/path', true]);
	}

	public function testShare(): void {
		$filesHooks = $this->getFilesHooks([
			'addNotificationsForUser',
			'shareNotificationForOriginalOwners',
		]);

		$node = $this->getNodeMock(42, '/user/files/path');

		$this->settings->expects($this->exactly(3))
			->method('getUserSetting')
			->willReturnMap([
				['user', 'notification', Files_Sharing::TYPE_SHARED, true],
				['user', 'email', Files_Sharing::TYPE_SHARED, true],
				['user', 'setting', 'batchtime', 21],
			]);

		$filesHooks->expects($this->once())
			->method('addNotificationsForUser')
			->with(
				'user',
				'shared_link_self',
				[[42 => '/path']],
				42,
				'/path',
				true,
				true,
				21
			);
		$filesHooks->expects($this->once())
			->method('shareNotificationForOriginalOwners')
			->with('user', 'reshared_link_by', '', $node);

		self::invokePrivate($filesHooks, 'shareByLink', [$node, 'user']);
	}

	public static function dataShareNotificationForOriginalOwners(): array {
		return [
			[true, 'owner', '', 1],
			[true, 'owner', 'owner', 1],
			[true, 'owner', 'sharee', 2],
			[true, 'current', 'sharee', 1],
			[true, 'owner', 'current', 1],
			[true, 'current', 'current', 0],
			[false, 'owner', '', 0],
		];
	}

	#[DataProvider('dataShareNotificationForOriginalOwners')]
	public function testShareNotificationForOriginalOwners(bool $nodeFound, string $pathOwner, string $shareeUser, int $numReshareNotification): void {
		$filesHooks = $this->getFilesHooks([
			'reshareNotificationForSharer',
		]);

		$node = $this->getNodeMock(42, '/path');
		$mount = $this->createMock(SharedMount::class);
		$node->method('getMountPoint')
			->willReturn($mount);
		$sourceShare = $this->createMock(IShare::class);
		$sourceShare->method('getShareOwner')
			->willReturn($pathOwner);
		$sourceShare->method('getSharedBy')
			->willReturn($shareeUser);
		$sourceShare->method('getTarget')
			->willReturn('/source-path');
		$mount->method('getShare')
			->willReturn($sourceShare);

		$filesHooks->expects($this->exactly($numReshareNotification))
			->method('reshareNotificationForSharer')
			->with($this->anything(), 'subject', 'with', 42, '/source-path', true);

		// Mock rootFolder->getUserFolder()->getById() for each relevant user
		if ($nodeFound) {
			$this->rootFolder->method('getUserFolder')
				->willReturnCallback(function (string $userId) {
					$userFolder = $this->createMock(IUserFolder::class);
					$resolvedNode = $this->getNodeMock(42, "/$userId/files/source-path");
					$userFolder->method('getById')
						->with(42)
						->willReturn([$resolvedNode]);
					$userFolder->method('getFirstNodeById')
						->with(42)
						->willReturn($resolvedNode);
					return $userFolder;
				});
		} else {
			$this->rootFolder->method('getUserFolder')
				->willThrowException(new \OCP\Files\NotFoundException());
		}

		self::invokePrivate($filesHooks, 'shareNotificationForOriginalOwners', ['current', 'subject', 'with', $node]);
	}

	/**
	 * Test that resharing a subfolder notifies the owner about the subfolder,
	 * not the parent folder (issue #2277).
	 */
	public function testShareNotificationForOriginalOwnersUsesActualFileNotShareRoot(): void {
		$filesHooks = $this->getFilesHooks([
			'reshareNotificationForSharer',
		]);

		// The actual subfolder being reshared (file ID 99, inside a shared parent)
		$subfolder = $this->getNodeMock(99, '/userA/files/ParentFolder/Subfolder', false);
		$mount = $this->createMock(SharedMount::class);
		$subfolder->method('getMountPoint')
			->willReturn($mount);

		// The original share is for the parent folder (file ID 50)
		$sourceShare = $this->createMock(IShare::class);
		$sourceShare->method('getShareOwner')
			->willReturn('admin');
		$sourceShare->method('getSharedBy')
			->willReturn('');
		$mount->method('getShare')
			->willReturn($sourceShare);

		// The owner's view of the subfolder (resolved by file ID 99)
		$ownerSubfolder = $this->getNodeMock(99, '/admin/files/ParentFolder/Subfolder', false);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getById')
			->with(99)
			->willReturn([$ownerSubfolder]);
		$userFolder->method('getFirstNodeById')
			->with(99)
			->willReturn($ownerSubfolder);
		$this->rootFolder->method('getUserFolder')
			->with('admin')
			->willReturn($userFolder);

		// The notification must reference file ID 99 and /ParentFolder/Subfolder, NOT the parent
		$filesHooks->expects($this->once())
			->method('reshareNotificationForSharer')
			->with('admin', 'reshared_user_by', 'userB', 99, '/ParentFolder/Subfolder', false);

		self::invokePrivate($filesHooks, 'shareNotificationForOriginalOwners', ['userA', 'reshared_user_by', 'userB', $subfolder]);
	}

	public function testShareNotificationForSharer(): void {
		$filesHooks = $this->getFilesHooks(['addNotificationsForUser']);

		$node = $this->getNodeMock(42, '/user/files/path');

		$this->settings->expects($this->exactly(3))
			->method('getUserSetting')
			->willReturnMap([
				['user', 'notification', Files_Sharing::TYPE_SHARED, true],
				['user', 'email', Files_Sharing::TYPE_SHARED, true],
				['user', 'setting', 'batchtime', 21],
			]);

		$filesHooks->expects($this->once())
			->method('addNotificationsForUser')
			->with(
				'user',
				'subject',
				[[42 => '/path'], 'target'],
				42,
				'/path',
				true,
				true,
				21
			);

		self::invokePrivate($filesHooks, 'shareNotificationForSharer', ['subject', 'target', $node]);
	}

	public static function dataAddNotificationsForUser(): array {
		return [
			['user', 'subject', ['parameter'], 42, 'path/subpath', 'path', true, true, false, Files_Sharing::TYPE_SHARED, 'files_sharing', false],
			['user', 'subject', ['parameter'], 42, 'path/subpath', 'path', true, true, false, Files_Sharing::TYPE_SHARED, 'files_sharing', false],
			['notAuthor', 'subject', ['parameter'], 42, 'path/subpath', 'path', true, true, false, Files::TYPE_SHARE_CREATED, 'files', false],
			['notAuthor', 'subject', ['parameter'], 0, 'path/subpath', 'path', true, true, false, Files::TYPE_SHARE_CREATED, 'files', false],

			['user', 'subject', ['parameter'], 42, 'path/subpath', 'path', true, false, true, Files_Sharing::TYPE_SHARED, 'files_sharing', false],
			['notAuthor', 'subject', ['parameter'], 42, 'path/subpath', 'path', true, false, true, Files::TYPE_SHARE_CREATED, 'files', true],
			['notAuthor', 'subject', ['parameter'], 0, 'path/subpath', 'path', true, false, true, Files::TYPE_SHARE_CREATED, 'files', true],
			['notAuthor', 'subject', ['parameter'], 0, 'path/subpath', 'path/subpath', false, false, true, Files::TYPE_SHARE_CREATED, 'files', true],
		];
	}

	public function testAddNotificationsForUserSkipsInvalidEvent(): void {
		$this->urlGenerator->method('linkToRouteAbsolute')
			->willReturn('routeToFilesIndex');

		$event = $this->createMock(IEvent::class);
		$event->method('setApp')->willReturnSelf();
		$event->method('setType')->willReturnSelf();
		$event->method('setAffectedUser')->willReturnSelf();
		$event->method('setTimestamp')->willReturnSelf();
		$event->method('setSubject')
			->willThrowException(new \InvalidArgumentException('invalid subject'));

		$this->activityManager->expects($this->once())
			->method('generateEvent')
			->willReturn($event);

		// A half-built event must never reach the stream or the mail queue
		$this->data->expects($this->never())
			->method('send');
		$this->data->expects($this->never())
			->method('storeMail');

		self::invokePrivate($this->filesHooks, 'addNotificationsForUser', ['user1', 'subject', [], 42, '/file.txt', true, 3600, true, 'shared']);
	}

	#[DataProvider('dataAddNotificationsForUser')]
	public function testAddNotificationsForUser(string $user, string $subject, array $parameter, int $fileId, string $path, string $urlPath, bool $isFile, bool $notification, bool $email, string $type, string $app, bool $sentEmail): void {
		$this->urlGenerator->expects($this->once())
			->method('linkToRouteAbsolute')
			->with('files.view.index', ['dir' => $urlPath])
			->willReturn('routeToFilesIndex');

		$event = $this->createMock(IEvent::class);
		$event->expects($this->once())
			->method('setApp')
			->with($app)
			->willReturnSelf();
		$event->expects($this->once())
			->method('setType')
			->with($type)
			->willReturnSelf();
		$event->expects($this->once())
			->method('setAffectedUser')
			->with($user)
			->willReturnSelf();
		$event->expects($this->once())
			->method('setAuthor')
			->with('user')
			->willReturnSelf();
		$event->expects($this->once())
			->method('setTimestamp')
			->willReturnSelf();
		$event->expects($this->once())
			->method('setSubject')
			->with($subject, $parameter)
			->willReturnSelf();
		$event->expects($this->once())
			->method('setLink')
			->with('routeToFilesIndex')
			->willReturnSelf();

		if ($fileId) {
			$event->expects($this->once())
				->method('setObject')
				->with('files', $fileId, $path)
				->willReturnSelf();
		} else {
			$event->expects($this->once())
				->method('setObject')
				->with('', $fileId, $path)
				->willReturnSelf();
		}

		$this->activityManager->expects($this->once())
			->method('generateEvent')
			->willReturn($event);

		$this->data->expects($this->once())
			->method('send')
			->with($event);
		$this->data->expects($sentEmail ? $this->once() : $this->never())
			->method('storeMail')
			->with($event, $this->anything());

		self::invokePrivate($this->filesHooks, 'addNotificationsForUser', [$user, $subject, $parameter, $fileId, $path, $isFile, $email, $notification, $type]);
	}

	public function testLeaveShare(): void {
		$filesHooks = $this->getFilesHooks([
			'addNotificationsForUser',
			'shareNotificationForOriginalOwners',
		], 'with');

		$node = $this->getNodeMock(42, '/user/files/path');
		$share = $this->createMock(IShare::class);
		$share->method('getNode')
			->willReturn($node);
		$share->method('getTarget')
			->willReturn('/target');
		$share->method('getNodeType')
			->willReturn('file');
		$share->method('getSharedWith')
			->willReturn('with');
		$share->method('getShareType')
			->willReturn(IShare::TYPE_USER);

		$this->settings->expects($this->exactly(3))
			->method('getUserSetting')
			->willReturnMap([
				['with', 'notification', Files_Sharing::TYPE_SHARED, true],
				['with', 'email', Files_Sharing::TYPE_SHARED, true],
				['with', 'setting', 'batchtime', 21],
			]);

		$filesHooks->expects($this->once())
			->method('addNotificationsForUser')
			->with(
				'with',
				'self_unshared',
				[[42 => '/target'], 'with'],
				42,
				'/target',
				true,
				true,
				21
			);
		$filesHooks->expects($this->once())
			->method('shareNotificationForOriginalOwners')
			->with('with', 'self_unshared_by', 'with', $node);

		self::invokePrivate($filesHooks, 'unShareSelf', [$share]);
	}

	public function testGetUserPathsFromPathFileNotFound(): void {
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('get')
			->with('/test/path')
			->willThrowException(new NotFoundException());

		$this->rootFolder->method('getUserFolder')
			->with('owner')
			->willReturn($userFolder);

		$result = self::invokePrivate($this->filesHooks, 'getUserPathsFromPath', ['/test/path', 'owner']);

		$this->assertSame([], $result['users']);
		$this->assertSame([], $result['remotes']);
	}

	public function testGetUserPathsFromPathNotANode(): void {
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('get')
			->with('/test/path')
			->willReturn(null);

		$this->rootFolder->method('getUserFolder')
			->with('owner')
			->willReturn($userFolder);

		$result = self::invokePrivate($this->filesHooks, 'getUserPathsFromPath', ['/test/path', 'owner']);

		$this->assertSame([], $result['users']);
		$this->assertSame([], $result['remotes']);
	}

	public function testGetUserPathsFromPathSuccess(): void {
		$node = $this->createMock(File::class);
		$node->method('getPath')
			->willReturn('/owner/files/test/path');

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('get')
			->with('/test/path')
			->willReturn($node);

		$this->rootFolder->method('getUserFolder')
			->with('owner')
			->willReturn($userFolder);

		$this->shareHelper->method('getPathsForAccessList')
			->with($node)
			->willReturn([
				'users' => ['user1' => '/path1'],
				'remotes' => ['remote1' => ['token' => 'abc']],
			]);

		$result = self::invokePrivate($this->filesHooks, 'getUserPathsFromPath', ['/test/path', 'owner']);

		$this->assertSame(['user1' => '/path1'], $result['users']);
		$this->assertSame(['remote1' => ['token' => 'abc']], $result['remotes']);
		$this->assertSame('/test/path', $result['ownerPath']);
	}

	private function getShareMock(string $nodeType, int $shareType, string $owner = 'owner', int $nodeId = 42): IShare&MockObject {
		$share = $this->createMock(IShare::class);
		$share->method('getNodeType')->willReturn($nodeType);
		$share->method('getShareType')->willReturn($shareType);
		$share->method('getShareOwner')->willReturn($owner);
		$share->method('getNodeId')->willReturn($nodeId);
		return $share;
	}

	private function mockNodeNotDeleted(string $owner, int $nodeId): void {
		$node = $this->createMock(File::class);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')->with($nodeId)->willReturn($node);
		$this->rootFolder->method('getUserFolder')->with($owner)->willReturn($userFolder);
	}

	private function mockNodeDeleted(string $owner): void {
		$this->rootFolder->method('getUserFolder')
			->with($owner)
			->willThrowException(new NotFoundException());
	}

	public function testUnShareIgnoresNonFileOrFolder(): void {
		$filesHooks = $this->getFilesHooks(['unshareFromUser', 'unshareFromGroup', 'unshareLink']);
		$share = $this->getShareMock('other', IShare::TYPE_USER);

		$filesHooks->expects($this->never())->method('unshareFromUser');
		$filesHooks->expects($this->never())->method('unshareFromGroup');
		$filesHooks->expects($this->never())->method('unshareLink');

		$filesHooks->unShare($share);
	}

	public function testUnShareIgnoresDeletedNode(): void {
		$filesHooks = $this->getFilesHooks(['unshareFromUser', 'unshareFromGroup', 'unshareLink']);
		$share = $this->getShareMock('file', IShare::TYPE_USER);
		$this->mockNodeDeleted('owner');

		$filesHooks->expects($this->never())->method('unshareFromUser');
		$filesHooks->expects($this->never())->method('unshareFromGroup');
		$filesHooks->expects($this->never())->method('unshareLink');

		$filesHooks->unShare($share);
	}

	public function testUnShareUser(): void {
		$filesHooks = $this->getFilesHooks(['unshareFromUser', 'unshareFromGroup', 'unshareLink']);
		$share = $this->getShareMock('file', IShare::TYPE_USER);
		$this->mockNodeNotDeleted('owner', 42);

		$filesHooks->expects($this->once())->method('unshareFromUser')->with($share);
		$filesHooks->expects($this->never())->method('unshareFromGroup');
		$filesHooks->expects($this->never())->method('unshareLink');

		$filesHooks->unShare($share);
	}

	public function testUnShareGroup(): void {
		$filesHooks = $this->getFilesHooks(['unshareFromUser', 'unshareFromGroup', 'unshareLink']);
		$share = $this->getShareMock('folder', IShare::TYPE_GROUP);
		$this->mockNodeNotDeleted('owner', 42);

		$filesHooks->expects($this->never())->method('unshareFromUser');
		$filesHooks->expects($this->once())->method('unshareFromGroup')->with($share);
		$filesHooks->expects($this->never())->method('unshareLink');

		$filesHooks->unShare($share);
	}

	public function testUnShareLink(): void {
		$filesHooks = $this->getFilesHooks(['unshareFromUser', 'unshareFromGroup', 'unshareLink']);
		$share = $this->getShareMock('file', IShare::TYPE_LINK);
		$this->mockNodeNotDeleted('owner', 42);

		$filesHooks->expects($this->never())->method('unshareFromUser');
		$filesHooks->expects($this->never())->method('unshareFromGroup');
		$filesHooks->expects($this->once())->method('unshareLink')->with($share);

		$filesHooks->unShare($share);
	}

	// -----------------------------------------------------------------------
	// fileMove / fileMovePost
	// -----------------------------------------------------------------------

	public function testFileMoveIgnoresPartFiles(): void {
		$filesHooks = $this->getFilesHooks(['getSourcePathAndOwner']);
		$filesHooks->expects($this->never())->method('getSourcePathAndOwner');

		$filesHooks->fileMove($this->getNodeMock(42, '/user/files/foo/bar.part'), $this->getNodeMock(42, '/user/files/foo/bar.txt'));
		$this->assertSame(false, self::invokePrivate($filesHooks, 'moveCase'));

		$filesHooks->fileMove($this->getNodeMock(42, '/user/files/foo/bar.txt'), $this->getNodeMock(42, '/user/files/foo/bar.part'));
		$this->assertSame(false, self::invokePrivate($filesHooks, 'moveCase'));
	}

	public function testFileMoveSetsCaseRename(): void {
		// Same dir → rename; no file lookups needed
		$filesHooks = $this->getFilesHooks(['getSourcePathAndOwner']);
		$filesHooks->expects($this->never())->method('getSourcePathAndOwner');

		$filesHooks->fileMove($this->getNodeMock(42, '/user/files/a/b'), $this->getNodeMock(42, '/user/files/a/c'));
		$this->assertSame('rename', self::invokePrivate($filesHooks, 'moveCase'));
	}

	public function testFileMoveSetsCaseMoveUp(): void {
		$filesHooks = $this->getFilesHooks(['getSourcePathAndOwner', 'getUserPathsFromPath', 'getAffectedUsersFromCachedMounts']);
		$filesHooks->method('getSourcePathAndOwner')->willReturn(['/a', 'owner', 1]);
		$filesHooks->method('getUserPathsFromPath')->willReturn(['users' => ['user' => '/a'], 'remotes' => []]);

		$filesHooks->fileMove($this->getMovedNodeMock('/user/files/a/b/c'), $this->getNodeMock(42, '/user/files/a/c'));
		$this->assertSame('moveUp', self::invokePrivate($filesHooks, 'moveCase'));
	}

	public function testFileMoveSetsCaseMoveDown(): void {
		$filesHooks = $this->getFilesHooks(['getSourcePathAndOwner', 'getUserPathsFromPath', 'getAffectedUsersFromCachedMounts']);
		$filesHooks->method('getSourcePathAndOwner')->willReturn(['/a', 'owner', 1]);
		$filesHooks->method('getUserPathsFromPath')->willReturn(['users' => ['user' => '/a'], 'remotes' => []]);

		$filesHooks->fileMove($this->getMovedNodeMock('/user/files/a/b'), $this->getNodeMock(42, '/user/files/a/c/b'));
		$this->assertSame('moveDown', self::invokePrivate($filesHooks, 'moveCase'));
	}

	public function testFileMoveAbortsWhenParentNotFound(): void {
		$filesHooks = $this->getFilesHooks(['getSourcePathAndOwner', 'getUserPathsFromPath']);
		$filesHooks->method('getSourcePathAndOwner')->willReturn(['/a', 'owner', 0]);
		$filesHooks->expects($this->never())->method('getUserPathsFromPath');

		$filesHooks->fileMove($this->getMovedNodeMock('/user/files/a/b/c'), $this->getNodeMock(42, '/user/files/a/d/c'));
		$this->assertSame(false, self::invokePrivate($filesHooks, 'moveCase'));
	}

	public function testFileMovePostDoesNothingWhenMoveCaseFalse(): void {
		$filesHooks = $this->getFilesHooks(['fileRenaming', 'fileMoving']);
		self::invokePrivate($filesHooks, 'moveCase', [false]);

		$filesHooks->expects($this->never())->method('fileRenaming');
		$filesHooks->expects($this->never())->method('fileMoving');

		$filesHooks->fileMovePost($this->getNodeMock(42, '/user/files/old'), $this->getNodeMock(42, '/user/files/new'));
		$this->assertSame(false, self::invokePrivate($filesHooks, 'moveCase'));
	}

	public static function dataFileMovePostMoveCases(): array {
		return [
			['moveUp'],
			['moveDown'],
			['moveCross'],
		];
	}

	#[DataProvider('dataFileMovePostMoveCases')]
	public function testFileMovePostDispatchesMoving(string $case): void {
		$filesHooks = $this->getFilesHooks(['fileRenaming', 'fileMoving']);
		self::invokePrivate($filesHooks, 'moveCase', [$case]);

		$source = $this->getNodeMock(42, '/user/files/old/path');
		$target = $this->getNodeMock(42, '/user/files/new/path');
		$filesHooks->expects($this->never())->method('fileRenaming');
		$filesHooks->expects($this->once())->method('fileMoving')->with($source, $target);

		$filesHooks->fileMovePost($source, $target);
		$this->assertSame(false, self::invokePrivate($filesHooks, 'moveCase'));
	}

	// -----------------------------------------------------------------------
	// generateDeleteActivities / generateAddActivities / generateMoveActivities
	// -----------------------------------------------------------------------

	public function testGenerateDeleteActivitiesNoOp(): void {
		$filesHooks = $this->getFilesHooks(['addNotificationsForUser']);
		$filesHooks->expects($this->never())->method('addNotificationsForUser');

		self::invokePrivate($filesHooks, 'generateDeleteActivities', [[], [], 1, 'old.txt', [], []]);
	}

	public function testGenerateDeleteActivitiesCurrentUserGetsSelfSubject(): void {
		$filesHooks = $this->getFilesHooks(['addNotificationsForUser', 'startActivityTransaction', 'commitActivityTransaction']);
		$filesHooks->method('startActivityTransaction')->willReturn(false);

		$filesHooks->expects($this->once())
			->method('addNotificationsForUser')
			->with('user', 'deleted_self', $this->anything(), 1, '/home/old.txt', true, false, true, Files::TYPE_SHARE_DELETED);

		self::invokePrivate($filesHooks, 'generateDeleteActivities', [['user'], ['user' => '/home'], 1, 'old.txt', ['user' => false], ['user' => true]]);
	}

	public function testGenerateDeleteActivitiesOtherUserGetsBySubject(): void {
		$filesHooks = $this->getFilesHooks(['addNotificationsForUser', 'startActivityTransaction', 'commitActivityTransaction']);
		$filesHooks->method('startActivityTransaction')->willReturn(false);

		$filesHooks->expects($this->once())
			->method('addNotificationsForUser')
			->with('other', 'deleted_by', $this->anything(), 1, '/home/old.txt', true, false, true, Files::TYPE_SHARE_DELETED);

		self::invokePrivate($filesHooks, 'generateDeleteActivities', [['other'], ['other' => '/home'], 1, 'old.txt', ['other' => false], ['other' => true]]);
	}

	public function testGenerateAddActivitiesNoOp(): void {
		$filesHooks = $this->getFilesHooks(['addNotificationsForUser']);
		$filesHooks->expects($this->never())->method('addNotificationsForUser');

		self::invokePrivate($filesHooks, 'generateAddActivities', [[], [], 1, 'new.txt', [], []]);
	}

	public function testGenerateAddActivitiesCurrentUserGetsSelfSubject(): void {
		$filesHooks = $this->getFilesHooks(['addNotificationsForUser', 'startActivityTransaction', 'commitActivityTransaction']);
		$filesHooks->method('startActivityTransaction')->willReturn(false);

		$filesHooks->expects($this->once())
			->method('addNotificationsForUser')
			->with('user', 'created_self', $this->anything(), 1, '/home/new.txt', true, false, true, Files::TYPE_FILE_CHANGED);

		self::invokePrivate($filesHooks, 'generateAddActivities', [['user'], ['user' => '/home'], 1, 'new.txt', ['user' => false], ['user' => true]]);
	}

	public function testGenerateAddActivitiesOtherUserGetsBySubject(): void {
		$filesHooks = $this->getFilesHooks(['addNotificationsForUser', 'startActivityTransaction', 'commitActivityTransaction']);
		$filesHooks->method('startActivityTransaction')->willReturn(false);

		$filesHooks->expects($this->once())
			->method('addNotificationsForUser')
			->with('other', 'created_by', $this->anything(), 1, '/home/new.txt', true, false, true, Files::TYPE_FILE_CHANGED);

		self::invokePrivate($filesHooks, 'generateAddActivities', [['other'], ['other' => '/home'], 1, 'new.txt', ['other' => false], ['other' => true]]);
	}

	public function testGenerateMoveActivitiesNoOp(): void {
		$filesHooks = $this->getFilesHooks(['addNotificationsForUser']);
		$filesHooks->expects($this->never())->method('addNotificationsForUser');

		self::invokePrivate($filesHooks, 'generateMoveActivities', [[], [], [], 1, 'old.txt', 2, 'new.txt', [], []]);
	}

	public function testGenerateMoveActivitiesCurrentUserGetsSelfSubject(): void {
		$filesHooks = $this->getFilesHooks(['addNotificationsForUser', 'startActivityTransaction', 'commitActivityTransaction']);
		$filesHooks->method('startActivityTransaction')->willReturn(false);

		$filesHooks->expects($this->once())
			->method('addNotificationsForUser')
			->with('user', 'moved_self', $this->anything(), 1, '/new/new.txt', true, false, true, Files::TYPE_FILE_CHANGED);

		self::invokePrivate($filesHooks, 'generateMoveActivities', [['user'], ['user' => '/old'], ['user' => '/new'], 1, 'old.txt', 2, 'new.txt', ['user' => false], ['user' => true]]);
	}

	public function testGenerateMoveActivitiesOtherUserGetsBySubject(): void {
		$filesHooks = $this->getFilesHooks(['addNotificationsForUser', 'startActivityTransaction', 'commitActivityTransaction']);
		$filesHooks->method('startActivityTransaction')->willReturn(false);

		$filesHooks->expects($this->once())
			->method('addNotificationsForUser')
			->with('other', 'moved_by', $this->anything(), 1, '/new/new.txt', true, false, true, Files::TYPE_FILE_CHANGED);

		self::invokePrivate($filesHooks, 'generateMoveActivities', [['other'], ['other' => '/old'], ['other' => '/new'], 1, 'old.txt', 2, 'new.txt', ['other' => false], ['other' => true]]);
	}

	public function testGenerateMoveActivitiesUsesParentIdWhenNamesMatch(): void {
		$filesHooks = $this->getFilesHooks(['addNotificationsForUser', 'startActivityTransaction', 'commitActivityTransaction']);
		$filesHooks->method('startActivityTransaction')->willReturn(false);

		// When old and new filename are the same, the first path param uses parentId, not fileId
		$filesHooks->expects($this->once())
			->method('addNotificationsForUser')
			->with('user', 'moved_self', [[2 => '/new/'], [1 => '/old/same.txt']], 1, '/new/same.txt', true, false, true, Files::TYPE_FILE_CHANGED);

		self::invokePrivate($filesHooks, 'generateMoveActivities', [['user'], ['user' => '/old'], ['user' => '/new'], 1, 'same.txt', 2, 'same.txt', ['user' => false], ['user' => true]]);
	}

	private function getMovedNodeMock(string $path): Node&MockObject {
		$node = $this->getNodeMock(42, $path);
		$node->method('getParent')
			->willReturn($this->getNodeMock(23, dirname($path), false));
		return $node;
	}
}
