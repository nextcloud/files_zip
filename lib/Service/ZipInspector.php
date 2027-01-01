<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Happyfeet01
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesZip\Service;

use OCA\FilesZip\Exceptions\ArchiveLimitExceededException;
use OCA\FilesZip\Exceptions\UnsafeArchiveEntryException;
use OCA\FilesZip\Model\ArchiveEntry;
use RuntimeException;
use ZipArchive;

final class ZipInspector {
	private const UNIX_OPSYS = 3;
	private const UNIX_TYPE_MASK = 0170000;
	private const UNIX_REGULAR = 0100000;
	private const UNIX_DIRECTORY = 0040000;

	public function __construct(
		private ArchivePathValidator $pathValidator,
		private ExtractionLimits $limits,
	) {
	}

	/** @return list<ArchiveEntry> */
	public function inspect(ZipArchive $zip, int $archiveSize): array {
		if ($zip->numFiles > $this->limits->maxEntries) {
			throw new ArchiveLimitExceededException('Archive contains too many entries');
		}

		$entries = [];
		$seenPaths = [];
		$parents = [];
		$totalSize = 0;

		for ($index = 0; $index < $zip->numFiles; $index++) {
			$stat = $zip->statIndex($index);
			if ($stat === false || !isset($stat['name'], $stat['size'])) {
				throw new UnsafeArchiveEntryException('Unable to inspect ZIP entry');
			}

			$name = (string)$stat['name'];
			$size = (int)$stat['size'];
			if (($stat['encryption_method'] ?? 0) !== 0) {
				throw new UnsafeArchiveEntryException('Encrypted ZIP entries are unsupported');
			}
			if ($size < 0) {
				throw new UnsafeArchiveEntryException('ZIP entry has an invalid size');
			}

			$directory = str_ends_with($name, '/');
			$opsys = 0;
			$attributes = 0;
			if ($zip->getExternalAttributesIndex($index, $opsys, $attributes) && $opsys === self::UNIX_OPSYS) {
				$mode = ($attributes >> 16) & 0xffff;
				$type = $mode & self::UNIX_TYPE_MASK;
				if ($type !== 0 && $type !== self::UNIX_REGULAR && $type !== self::UNIX_DIRECTORY) {
					throw new UnsafeArchiveEntryException('ZIP links and special file types are not allowed');
				}
				$directory = $directory || $type === self::UNIX_DIRECTORY;
			}

			$path = $this->pathValidator->normalize($name);
			if (isset($seenPaths[$path])) {
				throw new UnsafeArchiveEntryException('Duplicate archive entry path');
			}
			if (!$directory && isset($parents[$path])) {
				throw new UnsafeArchiveEntryException('File conflicts with a directory');
			}
			for ($parent = dirname($path); $parent !== '.'; $parent = dirname($parent)) {
				if (isset($seenPaths[$parent]) && !$seenPaths[$parent]) {
					throw new UnsafeArchiveEntryException('Entry nested below a file');
				}
				$parents[$parent] = true;
			}
			$seenPaths[$path] = $directory;

			if ($directory && $size !== 0) {
				throw new UnsafeArchiveEntryException('Directory entry contains unexpected data');
			}

			if ($size > $this->limits->maxUncompressedBytes - $totalSize) {
				throw new ArchiveLimitExceededException('Archive expands beyond the configured limit');
			}
			$totalSize += $size;
			$entries[] = new ArchiveEntry($path, $size, $directory);
		}

		if ($archiveSize <= 0) {
			throw new RuntimeException('Archive size is invalid');
		}
		if ($totalSize > 1048576) {
			$ratio = $totalSize / $archiveSize;
			if ($ratio > $this->limits->maxCompressionRatio) {
				throw new ArchiveLimitExceededException('Archive compression ratio is suspiciously high');
			}
		}

		return $entries;
	}
}
