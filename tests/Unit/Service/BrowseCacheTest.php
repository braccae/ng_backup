<?php

declare(strict_types=1);

namespace OCA\NgBackup\Tests\Unit\Service;

use OCA\NgBackup\Db\Target;
use OCA\NgBackup\Service\BrowseCache;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use PHPUnit\Framework\TestCase;

class BrowseCacheTest extends TestCase {
	/** @var array<string, array{0:string, 1:int}> name => content, mtime */
	private array $files = [];
	private int $clock = 1000;
	private int $reads = 0;

	private function cache(): BrowseCache {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('fileExists')->willReturnCallback(fn (string $n) => isset($this->files[$n]));
		$folder->method('getFile')->willReturnCallback(fn (string $n) => $this->file($n));
		$folder->method('newFile')->willReturnCallback(function (string $n, $content) {
			$this->files[$n] = [(string)$content, $this->clock++];
			return $this->file($n);
		});
		$folder->method('getDirectoryListing')->willReturnCallback(fn () => array_map(fn ($n) => $this->file((string)$n), array_keys($this->files)));
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturn($folder);
		return new BrowseCache($appData);
	}

	private function file(string $name): ISimpleFile {
		if (!isset($this->files[$name])) {
			throw new NotFoundException($name);
		}
		$f = $this->createMock(ISimpleFile::class);
		$f->method('getName')->willReturn($name);
		$f->method('getMTime')->willReturnCallback(fn () => $this->files[$name][1]);
		$f->method('read')->willReturnCallback(function () use ($name) {
			$fh = fopen('php://memory', 'w+b');
			fwrite($fh, $this->files[$name][0]);
			rewind($fh);
			return $fh;
		});
		$f->method('getContent')->willReturnCallback(fn () => $this->files[$name][0]);
		$f->method('putContent')->willReturnCallback(function ($content) use ($name) {
			$this->files[$name] = [(string)$content, $this->clock++];
		});
		$f->method('delete')->willReturnCallback(function () use ($name) {
			unset($this->files[$name]);
		});
		return $f;
	}

	private function target(int $id): Target {
		$t = new Target();
		$t->setId($id);
		return $t;
	}

	private function entries(): callable {
		return function (): iterable {
			$this->reads++;
			yield ['p' => 'data/alice/files/a.txt', 's' => 10, 'm' => 111];
			yield ['p' => 'data/alice/files/Docs/b.txt', 's' => 20, 'm' => 222];
			yield ['p' => 'data/alice/files/Docs/c 😀.txt', 's' => 5, 'm' => 333];
			yield ['p' => 'config/config.php', 's' => 1, 'm' => 1];
		};
	}

	private static function emptyDirs(): callable {
		return static fn (): iterable => [['data/alice/files/Empty/Nested', 5]];
	}

	public function testListsChildrenWithTotalsAndReadsTheLocationOnce(): void {
		$cache = $this->cache();
		$files = $cache->children($this->target(1), 'snap', 'data/alice/files', $this->entries(), self::emptyDirs());
		$this->assertSame([
			['name' => 'Docs', 'type' => 'dir', 'size' => 25, 'mtime' => null, 'files' => 2],
			['name' => 'Empty', 'type' => 'dir', 'size' => 0, 'mtime' => null, 'files' => 0],
			['name' => 'a.txt', 'type' => 'file', 'size' => 10, 'mtime' => 111, 'files' => 1],
		], $files);
		$this->assertSame([['name' => 'config', 'type' => 'dir', 'size' => 1, 'mtime' => null, 'files' => 1],
			['name' => 'data', 'type' => 'dir', 'size' => 35, 'mtime' => null, 'files' => 3]],
			$cache->children($this->target(1), 'snap', '', $this->entries(), self::emptyDirs()));
		$this->assertSame([['name' => 'b.txt', 'type' => 'file', 'size' => 20, 'mtime' => 222, 'files' => 1], ['name' => 'c 😀.txt', 'type' => 'file', 'size' => 5, 'mtime' => 333, 'files' => 1]],
			$cache->children($this->target(1), 'snap', 'data/alice/files/Docs', $this->entries(), self::emptyDirs()));
		$this->assertSame([['name' => 'Nested', 'type' => 'dir', 'size' => 0, 'mtime' => null, 'files' => 0]],
			$cache->children($this->target(1), 'snap', 'data/alice/files/Empty', $this->entries(), self::emptyDirs()));
		$this->assertSame([], $cache->children($this->target(1), 'snap', 'data/nobody', $this->entries(), self::emptyDirs()));
		$this->assertSame(1, $this->reads, 'the location is read once per restore point');
	}

	public function testDamagedCacheIsBuiltAgain(): void {
		$cache = $this->cache();
		$cache->children($this->target(1), 'snap', 'data', $this->entries(), self::emptyDirs());
		foreach ($this->files as $n => $f) {
			$this->files[$n][0] = substr($f[0], 0, 20);
		}
		$this->assertCount(1, $cache->children($this->target(1), 'snap', 'data', $this->entries(), self::emptyDirs()));
		$this->assertSame(2, $this->reads);
	}

	/**
	 * Too many folders for the memory limit: the file list is read once for each large folder that
	 * is opened, and a part of the tree that fits is kept for the folders below it.
	 */
	public function testTooBigForTheMemoryLimitKeepsTheOpenedParts(): void {
		$cache = $this->cache();
		$many = function (): iterable {
			$this->reads++;
			for ($i = 0; $i < 200000; $i++) {
				yield ['p' => 'data/alice/files/g' . ($i % 50) . "/d$i/f.txt", 's' => 1, 'm' => $i];
			}
			yield ['p' => 'data/bob/files/x.txt', 's' => 7, 'm' => 9];
			yield ['p' => 'data/bob/files/Sub/y.txt', 's' => 3, 'm' => 8];
		};
		$empty = static fn (): iterable => [['data/carol/files', 5]];
		$t = $this->target(1);
		$data = [['name' => 'alice', 'type' => 'dir', 'size' => 200000, 'mtime' => null, 'files' => 200000],
			['name' => 'bob', 'type' => 'dir', 'size' => 10, 'mtime' => null, 'files' => 2],
			['name' => 'carol', 'type' => 'dir', 'size' => 0, 'mtime' => null, 'files' => 0]];
		$this->files[sha1('1/big') . '.gz'] = ['damaged', 1]; // must not shadow what replaces it
		$old = ini_set('memory_limit', (string)(memory_get_usage() + (40 << 20)));
		try {
			$this->assertSame($data, $cache->children($t, 'big', 'data', $many, $empty));
			$this->assertSame(1, $this->reads, 'too big, still read once');
			$this->assertSame($data, $cache->children($t, 'big', 'data', $many, $empty));
			$this->assertSame(1, $this->reads, 'the children of a large folder are kept');

			$this->assertSame([['name' => 'files', 'type' => 'dir', 'size' => 10, 'mtime' => null, 'files' => 2]],
				$cache->children($t, 'big', 'data/bob', $many, $empty));
			$this->assertSame(2, $this->reads);
			$this->assertSame([['name' => 'Sub', 'type' => 'dir', 'size' => 3, 'mtime' => null, 'files' => 1],
				['name' => 'x.txt', 'type' => 'file', 'size' => 7, 'mtime' => 9, 'files' => 1]],
				$cache->children($t, 'big', 'data/bob/files', $many, $empty));
			$this->assertSame([['name' => 'y.txt', 'type' => 'file', 'size' => 3, 'mtime' => 8, 'files' => 1]],
				$cache->children($t, 'big', 'data/bob/files/Sub', $many, $empty));
			$this->assertSame([], $cache->children($t, 'big', 'data/bob/nothing', $many, $empty));
			$this->assertSame(2, $this->reads, 'the folders below bob come from its part of the tree');

			$this->assertSame([['name' => 'files', 'type' => 'dir', 'size' => 200000, 'mtime' => null, 'files' => 200000]],
				$cache->children($t, 'big', 'data/alice', $many, $empty));
			$this->assertSame(3, $this->reads, 'alice is too big as well');
			$this->assertCount(50, $cache->children($t, 'big', 'data/alice/files', $many, $empty));
			$this->assertSame(4, $this->reads, 'and her files');
			$this->assertCount(4000, $cache->children($t, 'big', 'data/alice/files/g7', $many, $empty));
			$this->assertSame(5, $this->reads, 'one group fits');
			$this->assertSame([['name' => 'f.txt', 'type' => 'file', 'size' => 1, 'mtime' => 7, 'files' => 1]],
				$cache->children($t, 'big', 'data/alice/files/g7/d7', $many, $empty));
			$this->assertCount(50, $cache->children($t, 'big', 'data/alice/files', $many, $empty));
			$this->assertSame(5, $this->reads);

			$this->assertSame([], $cache->children($t, 'big', 'data/carol/files', $many, $empty));
			$this->assertSame([], $cache->children($t, 'big', 'data/carol/files', $many, $empty));
			$this->assertSame(6, $this->reads, 'an empty folder is kept as well');
		} finally {
			ini_set('memory_limit', (string)$old);
		}
		$base = sha1('1/big');
		$names = array_keys($this->files);
		sort($names);
		$expected = [$base . '-' . sha1('data') . '.gz.big', $base . '-' . sha1('data/alice') . '.gz.big',
			$base . '-' . sha1('data/alice/files') . '.gz.big', $base . '-' . sha1('data/alice/files/g7') . '.gz',
			$base . '-' . sha1('data/bob') . '.gz', $base . '-' . sha1('data/carol/files') . '.gz', $base . '.gz.big'];
		sort($expected);
		$this->assertSame($expected, $names);
	}

	/** Readable, but cut off: a folder that is not found may be in the missing part. */
	public function testCutOffListingIsBuiltAgain(): void {
		$cache = $this->cache();
		$cache->children($this->target(1), 'snap', 'data', $this->entries(), self::emptyDirs());
		$name = sha1('1/snap') . '.gz';
		$lines = explode("\n", (string)gzdecode($this->files[$name][0]));
		$this->files[$name][0] = (string)gzencode(implode("\n", array_slice($lines, 0, 2)) . "\n");
		$this->assertCount(3, $cache->children($this->target(1), 'snap', 'data/alice/files', $this->entries(), self::emptyDirs()));
		$this->assertSame(2, $this->reads);
	}

	/** Hardly any files, very many empty folders: the memory limit holds for those too. */
	public function testManyEmptyFoldersStayWithinTheMemoryLimit(): void {
		$cache = $this->cache();
		$empty = static function (): iterable {
			for ($i = 0; $i < 200000; $i++) {
				yield ['data/alice/files/g' . ($i % 50) . "/d$i", 5];
			}
		};
		$old = ini_set('memory_limit', (string)(memory_get_usage() + (40 << 20)));
		try {
			// alice's own file tree is there already; Docs and a.txt come from entries()
			$this->assertCount(52, $cache->children($this->target(1), 'dirs', 'data/alice/files', $this->entries(), $empty));
		} finally {
			ini_set('memory_limit', (string)$old);
		}
		$this->assertArrayHasKey(sha1('1/dirs') . '.gz.big', $this->files);
	}

	/** No app data (no room, no access): browsing works without the cache. */
	public function testWithoutAppDataListsWithoutTheCache(): void {
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willThrowException(new \RuntimeException('no app data'));
		$this->assertCount(3, (new BrowseCache($appData))->children($this->target(1), 'snap', 'data/alice/files', $this->entries(), self::emptyDirs()));
	}

	public function testKeepsTheLastFiveRestorePoints(): void {
		$cache = $this->cache();
		for ($i = 1; $i <= 7; $i++) {
			$cache->children($this->target(1), "snap$i", 'data', $this->entries(), self::emptyDirs());
		}
		$this->assertCount(5, $this->files);
		$this->assertArrayHasKey(sha1('1/snap7') . '.gz', $this->files);
		$this->assertArrayNotHasKey(sha1('1/snap1') . '.gz', $this->files);
		$this->assertArrayNotHasKey(sha1('1/snap2') . '.gz', $this->files);
	}

	public function testNamesAreReadOnceAndKeptWithTheRestorePoint(): void {
		$loads = 0;
		$load = function () use (&$loads): array {
			$loads++;
			return [0 => 'zero.txt', 83 => 'Hist/tv.txt', 104 => 'ü ö/é.txt'];
		};
		$names = $this->cache()->names($this->target(1), 'snap', 'data/__groupfolders/7/versions', $load);
		$this->assertSame([0 => 'zero.txt', 83 => 'Hist/tv.txt', 104 => 'ü ö/é.txt'], $names);
		$again = $this->cache()->names($this->target(1), 'snap', 'data/__groupfolders/7/versions', $load);
		$this->assertSame($names, $again);
		$this->assertSame(1, $loads, 'the second time from the cache');
		$file = sha1('1/snap') . '-names-' . sha1('data/__groupfolders/7/versions') . '.gz';
		$this->assertArrayHasKey($file, $this->files, 'starts with the restore point, so it is removed with its listings');

		$this->cache()->names($this->target(1), 'snap', 'data/__groupfolders/9/versions', $load);
		$this->assertSame(2, $loads, 'another key is read of its own');

		$this->files[$file][0] = 'damaged';
		$this->assertSame($names, $this->cache()->names($this->target(1), 'snap', 'data/__groupfolders/7/versions', $load));
		$this->assertSame(3, $loads, 'a damaged file is read again');

		$this->assertSame([], $this->cache()->names($this->target(2), 'snap', 'x', fn (): array => []), 'none found');
		$this->assertSame([], $this->cache()->names($this->target(2), 'snap', 'x', fn (): array => [5 => 'not read again']));
	}

	public function testNamesWithoutAppDataAreReadEachTime(): void {
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willThrowException(new \RuntimeException('no app data'));
		$appData->method('newFolder')->willThrowException(new \RuntimeException('no app data'));
		$this->assertSame([3 => 'a.txt'], (new BrowseCache($appData))->names($this->target(1), 'snap', 'k', fn (): array => [3 => 'a.txt']));
	}
}
