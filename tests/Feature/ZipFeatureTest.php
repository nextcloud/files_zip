<?php

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use OCA\Files_External\Service\GlobalStoragesService;
use OCA\FilesZip\Service\ZipService;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotPermittedException;
use OCP\IUserManager;
use OCP\Share\IShare;
use Test\TestCase;
use Test\Util\User\Dummy;

/**
 * @group DB
 */
class ZipFeatureTest extends TestCase {
	public const TEST_USER1 = 'test-user1';

	public const TEST_FILES = [
		'unzipped1',
		'unzipped2',
		'unzipped3',
	];

	private $rootFolder;
	private $zipService;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$backend = new Dummy();
		$backend->createUser(self::TEST_USER1, self::TEST_USER1);
		\OC::$server->get(IUserManager::class)->registerBackend($backend);
	}

	public function setUp(): void {
		parent::setUp();
		$this->rootFolder = \OC::$server->get(IRootFolder::class);
		$this->zipService = \OC::$server->get(ZipService::class);
		$folder = $this->loginAndGetUserFolder(self::TEST_USER1);
		foreach (self::TEST_FILES as $filename) {
			$folder->delete($filename);
		}
	}

	public function testZipJob() {
		$this->loginAndGetUserFolder(self::TEST_USER1)
			->delete('/pendingzipfile.zip');

		$files = [];
		foreach (self::TEST_FILES as $filename) {
			$files[] = $this->loginAndGetUserFolder(self::TEST_USER1)
				->newFile($filename, $filename);
		}

		$fileIds = array_map(function ($file) {
			return $file->getId();
		}, $files);
		$target = '/pendingzipfile.zip';
		$this->zipService->createZipJob($fileIds, $target);

		$jobList = \OCP\Server::get(\OCP\BackgroundJob\IJobList::class);
		$this->assertTrue($jobList->has(\OCA\FilesZip\BackgroundJob\ZipJob::class, [
			'uid' => self::TEST_USER1,
			'fileIds' => $fileIds,
			'target' => $target,
		]));
	}

	public function testZipJobForPath() {
		$this->loginAndGetUserFolder(self::TEST_USER1)
			->delete(self::TEST_FILES[0] . '.zip');

		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile(self::TEST_FILES[0], 'unzipped content');

		$this->zipService->createZipJobForPath(self::TEST_FILES[0]);

		$jobList = \OCP\Server::get(\OCP\BackgroundJob\IJobList::class);
		$this->assertTrue($jobList->has(\OCA\FilesZip\BackgroundJob\ZipJob::class, [
			'uid' => self::TEST_USER1,
			'fileIds' => [$file->getId()],
			'target' => '/' . self::TEST_FILES[0] . '.zip',
		]));
	}

	public function testZipJobForPathWithExistingZip() {
		$this->loginAndGetUserFolder(self::TEST_USER1)
			->delete(self::TEST_FILES[0] . '.zip');
		$this->loginAndGetUserFolder(self::TEST_USER1)
			->delete(self::TEST_FILES[0] . ' (2).zip');
		$this->loginAndGetUserFolder(self::TEST_USER1)
			->delete(self::TEST_FILES[0] . ' (3).zip');

		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile(self::TEST_FILES[0], 'unzipped content');
		$this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile(self::TEST_FILES[0] . '.zip', '(not really) zipped content');
		$this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile(self::TEST_FILES[0] . ' (2).zip', '(not really) zipped content');

		$this->zipService->createZipJobForPath(self::TEST_FILES[0]);

		$jobList = \OCP\Server::get(\OCP\BackgroundJob\IJobList::class);
		$this->assertTrue($jobList->has(\OCA\FilesZip\BackgroundJob\ZipJob::class, [
			'uid' => self::TEST_USER1,
			'fileIds' => [$file->getId()],
			'target' => '/' . self::TEST_FILES[0] . ' (3).zip',
		]));
	}

	public function testZip() {
		$target = '/zipfile.zip';

		$userFolder = $this->loginAndGetUserFolder(self::TEST_USER1);
		$userFolder->delete($target);

		$files = [];
		foreach (self::TEST_FILES as $filename) {
			$files[] = $this->loginAndGetUserFolder(self::TEST_USER1)
				->newFile($filename, $filename);
		}

		$fileIds = array_map(function ($file) {
			return $file->getId();
		}, $files);
		try {
			$this->zipService->zip(self::TEST_USER1, $fileIds, $target);
		} catch (\PHPUnit\Framework\Error\Deprecated $e) {
			$this->markTestSkipped('Test skipped due to upstream issue https://github.com/DeepDiver1975/PHPZipStreamer/pull/11');
		}
		/** @var File $node */
		$node = $userFolder->get($target);
		$this->assertTrue($userFolder->nodeExists($target));
		$this->assertEquals('application/zip', $node->getMimetype());
		$this->assertEquals(671, $node->getSize());

		$path = $node->getStorage()->getLocalFile($node->getInternalPath());
		$zip = new \OC\Archive\ZIP($path);
		self::assertEquals(self::TEST_FILES, $zip->getFiles());

		$i = 0;
		foreach (self::TEST_FILES as $filename) {
			self::assertEquals($files[$i++]->getSize(), $zip->filesize($filename));
		}
	}

	public function testZipIntoWritableFolderWhenRootIsReadOnly() {
		$appManager = \OC::$server->get(IAppManager::class);
		if (!$appManager->isInstalled('files_external')) {
			$this->markTestSkipped('files_external is not available');
		}
		$appManager->enableApp('files_external');

		$base = \OCP\Server::get(\OCP\ITempManager::class)->getTemporaryFolder();
		mkdir($base . '/ro');
		mkdir($base . '/rw');
		mkdir($base . '/rw/sub');
		file_put_contents($base . '/rw/sub/b.txt', 'content');

		$storages = \OC::$server->get(GlobalStoragesService::class);
		$rootMount = $storages->addStorage($storages->createStorage('/', 'local', 'null::null', ['datadir' => $base . '/ro'], ['readonly' => true], [self::TEST_USER1]));
		$rwMount = $storages->addStorage($storages->createStorage('/rw', 'local', 'null::null', ['datadir' => $base . '/rw'], [], [self::TEST_USER1]));

		try {
			$userFolder = $this->loginAndGetUserFolder(self::TEST_USER1);
			$this->assertFalse($userFolder->isCreatable());
			$this->assertTrue($userFolder->get('/rw/sub')->isCreatable());
			$fileId = $userFolder->get('/rw/sub/b.txt')->getId();

			$this->zipService->zip(self::TEST_USER1, [$fileId], '/rw/sub/b.txt.zip');
			$node = $userFolder->get('/rw/sub/b.txt.zip');
			$this->assertEquals('application/zip', $node->getMimetype());
			$zip = new \OC\Archive\ZIP($base . '/rw/sub/b.txt.zip');
			$this->assertEquals(['b.txt'], $zip->getFiles());

			try {
				$this->zipService->zip(self::TEST_USER1, [$fileId], '/b.txt.zip');
				$this->fail('Creating an archive in the read-only root should fail');
			} catch (NotPermittedException $e) {
				$this->assertFalse($userFolder->nodeExists('/b.txt.zip'));
			}
		} finally {
			$storages->removeStorage($rootMount->getId());
			$storages->removeStorage($rwMount->getId());
			$appManager->disableApp('files_external');
			\OCP\Server::get(\OCP\Files\ISetupManager::class)->tearDown();
		}
	}

	private function loginAndGetUserFolder(string $userId) {
		$this->loginAsUser($userId);
		return $this->rootFolder->getUserFolder($userId);
	}

	private function shareFileWithUser(File $file, $owner, $user) {
		$this->shareManager = \OC::$server->getShareManager();
		$share1 = $this->shareManager->newShare();
		$share1->setNode($file)
			->setSharedBy($owner)
			->setSharedWith($user)
			->setShareType(IShare::TYPE_USER)
			->setPermissions(19);
		$share1 = $this->shareManager->createShare($share1);
		$share1->setStatus(IShare::STATUS_ACCEPTED);
		$this->shareManager->updateShare($share1);
	}

	public function tearDown(): void {
		parent::tearDown();
		$folder = $this->rootFolder->getUserFolder(self::TEST_USER1);
		foreach (self::TEST_FILES as $filename) {
			$folder->delete($filename);
		}
	}
}
