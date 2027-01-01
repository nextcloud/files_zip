<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Happyfeet01
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesZip\Service;

use OCA\FilesZip\Exceptions\UnsafeArchiveEntryException;
use OCP\Files\File;
use OCP\Files\Folder;
use RuntimeException;

final class ExtractionWriter {
	public function __construct(
		private ArchivePathValidator $pathValidator,
	) {
	}

	public function createExtractionRoot(Folder $parent, string $name): Folder {
		$name = $this->pathValidator->normalize($name);
		if (str_contains($name, '/')) {
			throw new UnsafeArchiveEntryException('Extraction root must be a direct child of the destination folder');
		}
		if (!$parent->isCreatable()) {
			throw new RuntimeException('Destination folder is not writable');
		}
		$parent->verifyPath($name);
		if ($parent->nodeExists($name)) {
			throw new RuntimeException('Extraction target already exists');
		}

		return $parent->newFolder($name);
	}

	/** @param array<string, Folder> $folders */
	public function ensureDirectory(Folder $root, string $path, array &$folders): Folder {
		$path = $this->pathValidator->normalize($path);
		$current = $root;
		$prefix = '';
		foreach (explode('/', $path) as $segment) {
			$prefix .= '/' . $segment;
			if (isset($folders[$prefix])) {
				$current = $folders[$prefix];
				continue;
			}
			$current->verifyPath($segment);
			if ($current->nodeExists($segment)) {
				throw new UnsafeArchiveEntryException('Unexpected existing extraction path');
			}
			$current = $current->newFolder($segment);
			$folders[$prefix] = $current;
		}

		return $current;
	}

	/**
	 * @param resource $source
	 * @param array<string, Folder> $folders
	 */
	public function writeFile(Folder $root, string $path, $source, int $expectedSize, array &$folders): File {
		$path = $this->pathValidator->normalize($path);
		$segments = explode('/', $path);
		$name = array_pop($segments);
		$parent = $root;
		if ($segments !== []) {
			$parent = $this->ensureDirectory($root, implode('/', $segments), $folders);
		}

		$parent->verifyPath($name);
		if ($parent->nodeExists($name)) {
			throw new UnsafeArchiveEntryException('Archive would overwrite an existing entry');
		}

		$file = $parent->newFile($name);
		$output = $file->fopen('wb');
		if ($output === false) {
			throw new RuntimeException('Unable to open extraction target for writing');
		}

		try {
			$written = stream_copy_to_stream($source, $output, $expectedSize);
			if ($written === false || $written !== $expectedSize || fread($source, 1) !== '' || !feof($source)) {
				throw new RuntimeException('Archive entry size mismatch');
			}
		} finally {
			fclose($output);
		}

		return $file;
	}
}
