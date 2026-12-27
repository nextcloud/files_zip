<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Happyfeet01
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesZip\Service;

use OCA\Files_Sharing\SharedStorage;
use OCA\FilesZip\BackgroundJob\ExtractJob;
use OCA\FilesZip\Exceptions\ArchiveLimitExceededException;
use OCA\FilesZip\Exceptions\TargetAlreadyExists;
use OCA\FilesZip\Exceptions\UnsupportedArchiveFormatException;
use OCA\FilesZip\Model\ArchiveEntry;
use OCP\BackgroundJob\IJobList;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\ITempManager;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\IAttributes;
use OCP\Share\IShare;
use RuntimeException;
use Throwable;
use ZipArchive;

final class ArchiveExtractionService {
	private const TEMP_DISK_RESERVE_BYTES = 268435456;

	public function __construct(
		private IRootFolder $rootFolder,
		private IUserSession $userSession,
		private IUserManager $userManager,
		private ITempManager $tempManager,
		private ExtractionLimits $limits,
		private IJobList $jobList,
		private ArchivePathValidator $pathValidator,
		private ExtractionWriter $writer,
		private ZipInspector $zipInspector,
	) {
	}

	public function createExtractJob(int $fileId, string $target): void {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new RuntimeException('No user session available');
		}

		$userFolder = $this->rootFolder->getUserFolder($user->getUID());
		$this->getReadableArchive($userFolder, $fileId);
		$this->resolveTarget($userFolder, $target);

		$this->jobList->add(ExtractJob::class, [
			'uid' => $user->getUID(),
			'fileId' => $fileId,
			'target' => $target,
		]);
	}

	public function extract(string $uid, int $fileId, string $target): Folder {
		$user = $this->userManager->get($uid);
		if ($user === null) {
			throw new RuntimeException('User does not exist');
		}

		$this->userSession->setVolatileActiveUser($user);
		$tempPath = null;

		try {
			$userFolder = $this->rootFolder->getUserFolder($uid);
			$archive = $this->getReadableArchive($userFolder, $fileId);
			[$parent, $rootName] = $this->resolveTarget($userFolder, $target);

			$tempPath = $this->copyArchiveToTemporaryFile($archive);
			$zip = new ZipArchive();
			if ($zip->open($tempPath, ZipArchive::RDONLY) !== true) {
				throw new RuntimeException('Unable to open ZIP archive');
			}
			try {
				$entries = $this->zipInspector->inspect($zip, (int)filesize($tempPath));
				$this->assertDestinationCapacity($parent, $entries);

				// Never recursively delete a visible folder on failure. Other users
				// may already have added files to it on a shared mount.
				$extractionRoot = $this->writer->createExtractionRoot($parent, $rootName);
				$this->extractZip($zip, $entries, $extractionRoot);
			} finally {
				$zip->close();
			}

			return $extractionRoot;
		} finally {
			if (is_string($tempPath) && is_file($tempPath)) {
				@unlink($tempPath);
			}
			$this->userSession->setVolatileActiveUser(null);
		}
	}

	private function getReadableArchive(Folder $userFolder, int $fileId): File {
		foreach ($userFolder->getById($fileId) as $node) {
			if (!$node instanceof File || !$node->isReadable()) {
				continue;
			}

			$storage = $node->getStorage();
			if ($node->isShared() && $storage->instanceOfStorage(SharedStorage::class) && method_exists(IShare::class, 'getAttributes')) {
				/** @var SharedStorage $storage */
				$share = $storage->getShare();
				$hasShareAttributes = $share && $share->getAttributes() instanceof IAttributes;
				if ($hasShareAttributes && $share->getAttributes()->getAttribute('permissions', 'download') === false) {
					continue;
				}
			}

			if (!str_ends_with(strtolower($node->getName()), '.zip') || !class_exists(ZipArchive::class)) {
				throw new UnsupportedArchiveFormatException('ZIP extraction is unavailable');
			}

			$limit = $this->limits->archiveBytes;
			if ($limit !== -1 && $node->getSize() > $limit) {
				throw new ArchiveLimitExceededException('Archive exceeds the configured extraction limit');
			}

			return $node;
		}

		throw new NotFoundException('Archive not found or not readable');
	}

	/** @return array{0: Folder, 1: string} */
	private function resolveTarget(Folder $userFolder, string $target): array {
		$target = $this->pathValidator->normalize(ltrim($target, '/'));
		$parentPath = dirname($target);
		$rootName = basename($target);
		$parent = $parentPath === '.' ? $userFolder : $userFolder->get($parentPath);
		if (!$parent instanceof Folder) {
			throw new RuntimeException('Extraction destination is not a folder');
		}
		if (!$parent->isCreatable()) {
			throw new RuntimeException('Extraction destination is not writable');
		}
		if ($parent->nodeExists($rootName)) {
			throw new TargetAlreadyExists();
		}

		return [$parent, $rootName];
	}

	private function copyArchiveToTemporaryFile(File $archive): string {
		$maxArchiveBytes = $this->limits->archiveBytes;
		$knownSize = (int)$archive->getSize();
		$tempPath = $this->tempManager->getTemporaryFile('.zip');
		if ($tempPath === false) {
			throw new RuntimeException('Unable to allocate a temporary archive file');
		}

		try {
			$diskFree = @disk_free_space(dirname($tempPath));
			$diskLimit = false;
			if ($diskFree !== false) {
				$diskLimit = max(0, (int)$diskFree - self::TEMP_DISK_RESERVE_BYTES);
				if ($knownSize >= 0 && $knownSize > $diskLimit) {
					throw new ArchiveLimitExceededException('Not enough temporary disk space to inspect the archive');
				}
			}

			$effectiveLimit = $maxArchiveBytes;
			if ($diskLimit !== false && ($effectiveLimit === -1 || $diskLimit < $effectiveLimit)) {
				$effectiveLimit = $diskLimit;
			}

			$source = $archive->fopen('rb');
			$destination = @fopen($tempPath, 'wb');
			if ($source === false || $destination === false) {
				if (is_resource($source)) {
					fclose($source);
				}
				if (is_resource($destination)) {
					fclose($destination);
				}
				throw new RuntimeException('Unable to copy archive to temporary storage');
			}

			$total = 0;
			try {
				while (!feof($source)) {
					$chunk = fread($source, 1048576);
					if ($chunk === false) {
						throw new RuntimeException('Unable to read archive');
					}
					if ($chunk === '') {
						if (feof($source)) {
							break;
						}
						throw new RuntimeException('Archive stream stalled');
					}

					$length = strlen($chunk);
					if ($effectiveLimit !== -1 && $length > $effectiveLimit - $total) {
						throw new ArchiveLimitExceededException('Archive exceeds the safe temporary copy limit');
					}
					$this->writeAll($destination, $chunk);
					$total += $length;
				}
			} finally {
				fclose($source);
				fclose($destination);
			}

			return $tempPath;
		} catch (Throwable $e) {
			if (is_file($tempPath)) {
				@unlink($tempPath);
			}
			throw $e;
		}
	}

	/** @param list<ArchiveEntry> $entries */
	private function assertDestinationCapacity(Folder $parent, array $entries): void {
		$total = 0;
		foreach ($entries as $entry) {
			if ($entry->size > PHP_INT_MAX - $total) {
				throw new ArchiveLimitExceededException('Archive size exceeds the supported integer range');
			}
			$total += $entry->size;
		}

		$freeSpace = $parent->getFreeSpace();
		if ($freeSpace >= 0 && $total > $freeSpace) {
			throw new ArchiveLimitExceededException('Archive does not fit in the destination quota');
		}
	}

	/** @param list<ArchiveEntry> $entries */
	private function extractZip(ZipArchive $zip, array $entries, Folder $root): void {
		$folders = [];
		foreach ($entries as $index => $entry) {
			if ($entry->directory) {
				$this->writer->ensureDirectory($root, $entry->path, $folders);
				continue;
			}

			$source = $zip->getStreamIndex($index);
			if ($source === false) {
				throw new RuntimeException('Unable to open ZIP entry stream');
			}
			try {
				$this->writer->writeFile($root, $entry->path, $source, $entry->size, $folders);
			} finally {
				fclose($source);
			}
		}
	}

	/** @param resource $stream */
	private function writeAll($stream, string $data): void {
		$offset = 0;
		$length = strlen($data);
		while ($offset < $length) {
			$written = fwrite($stream, substr($data, $offset));
			if ($written === false || $written === 0) {
				throw new RuntimeException('Unable to write temporary archive data');
			}
			$offset += $written;
		}
	}
}
