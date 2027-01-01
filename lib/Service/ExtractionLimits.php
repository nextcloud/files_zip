<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Happyfeet01
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesZip\Service;

use OCP\IConfig;

final class ExtractionLimits {
	public readonly int $archiveBytes;
	public readonly int $maxEntries;
	public readonly int $maxUncompressedBytes;
	public readonly int $maxCompressionRatio;

	public function __construct(IConfig $config) {
		$this->archiveBytes = (int)$config->getAppValue('files_zip', 'max_extract_archive_size', '5368709120');
		$this->maxEntries = (int)$config->getAppValue('files_zip', 'max_extract_entries', '10000');
		$this->maxUncompressedBytes = (int)$config->getAppValue('files_zip', 'max_extract_size', '10737418240');
		$this->maxCompressionRatio = (int)$config->getAppValue('files_zip', 'max_extract_ratio', '1000');
	}
}
