<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Happyfeet01
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesZip\Tests\Unit;

use OCA\FilesZip\Exceptions\ArchiveLimitExceededException;
use OCA\FilesZip\Exceptions\UnsafeArchiveEntryException;
use OCA\FilesZip\Service\ArchivePathValidator;
use OCA\FilesZip\Service\ExtractionLimits;
use OCA\FilesZip\Service\ZipInspector;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class ZipInspectorTest extends TestCase {
	private ZipArchive $zip;
	private string $path;

	protected function setUp(): void {
		$this->path = tempnam(sys_get_temp_dir(), 'zip-test');
		$this->zip = new ZipArchive();
		self::assertTrue($this->zip->open($this->path, ZipArchive::OVERWRITE));
	}

	protected function tearDown(): void {
		$this->zip->close();
		if (is_file($this->path)) {
			unlink($this->path);
		}
	}

	private function inspect(array $settings = []): array {
		self::assertTrue($this->zip->close());
		self::assertTrue($this->zip->open($this->path, ZipArchive::RDONLY));
		$config = $this->createStub(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static fn ($app, $key, $default) => $settings[$key] ?? $default
		);
		$inspector = new ZipInspector(new ArchivePathValidator(), new ExtractionLimits($config));
		return $inspector->inspect($this->zip, filesize($this->path));
	}

	public function testTraversal(): void {
		$this->zip->addFromString('../outside.txt', 'data');
		$this->expectException(UnsafeArchiveEntryException::class);
		$this->inspect();
	}

	public function testUnixSymlink(): void {
		$this->zip->addFromString('link', 'file.txt');
		self::assertTrue($this->zip->setExternalAttributesName('link', ZipArchive::OPSYS_UNIX, 0120777 << 16));
		$this->expectException(UnsafeArchiveEntryException::class);
		$this->inspect();
	}

	public function testDuplicateNormalizedPaths(): void {
		$this->zip->addFromString('dir/a', 'first');
		$this->zip->addFromString('dir/./a', 'second');
		$this->expectException(UnsafeArchiveEntryException::class);
		$this->inspect();
	}

	public function testFileAsParent(): void {
		$this->zip->addFromString('dir', 'file');
		$this->zip->addFromString('dir/a', 'nested');
		$this->expectException(UnsafeArchiveEntryException::class);
		$this->inspect();
	}

	public function testImplicitFolderAsFile(): void {
		$this->zip->addFromString('dir/a', 'nested');
		$this->zip->addFromString('dir', 'file');
		$this->expectException(UnsafeArchiveEntryException::class);
		$this->inspect();
	}

	public function testCompressionRatio(): void {
		$this->zip->addFromString('data', str_repeat('a', 2 * 1024 * 1024));
		self::assertTrue($this->zip->setCompressionName('data', ZipArchive::CM_DEFLATE));
		$this->expectException(ArchiveLimitExceededException::class);
		$this->expectExceptionMessage('compression ratio');
		$this->inspect(['max_extract_ratio' => '100']);
	}

	public function testEntryLimit(): void {
		$this->zip->addEmptyDir('dir');
		$this->zip->addFromString('dir/a', 'a');
		$this->expectException(ArchiveLimitExceededException::class);
		$this->inspect(['max_extract_entries' => '1']);
	}

	public function testCombinedSizeLimit(): void {
		$this->zip->addFromString('a', 'abc');
		$this->zip->addFromString('b', 'def');
		$this->expectException(ArchiveLimitExceededException::class);
		$this->inspect(['max_extract_size' => '5']);
	}
}
