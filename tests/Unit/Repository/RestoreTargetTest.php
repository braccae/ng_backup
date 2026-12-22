<?php

declare(strict_types=1);

namespace OCA\NgBackup\Tests\Unit\Repository;

use OCA\NgBackup\Backend\LocalBackend;
use OCA\NgBackup\Command\Restore;
use OCA\NgBackup\Crypto\KeyRing;
use OCA\NgBackup\Repository\Repository;
use OCA\NgBackup\Repository\RestoreTargetException;
use OCA\NgBackup\Tests\Unit\TempDirTrait;
use PHPUnit\Framework\TestCase;

/** A stream that takes at most 3 bytes per write. */
class PartialWriteStream {
	public static string $written = '';
	/** @var resource|null set by PHP */
	public $context;

	public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool {
		self::$written = '';
		return true;
	}

	public function stream_write(string $data): int {
		$part = substr($data, 0, 3);
		self::$written .= $part;
		return strlen($part);
	}
}

/**
 * What goes wrong where a restore writes to is not damage in the backup: it stops the restore, also
 * with --salvage, and the message does not point at --salvage.
 */
class RestoreTargetTest extends TestCase {
	use TempDirTrait;

	private LocalBackend $backend;
	private KeyRing $keys;
	private string $snapshot;

	protected function setUp(): void {
		$this->backend = new LocalBackend($this->tempDir());
		$this->keys = KeyRing::generate();
		$src = $this->tempDir();
		mkdir("$src/dir");
		file_put_contents("$src/dir/a.bin", random_bytes(6 * 1048576));
		file_put_contents("$src/dir/b.bin", random_bytes(6 * 1048576));
		file_put_contents("$src/dir/c.txt", 'small');
		$this->snapshot = Repository::initWithKey($this->backend, $this->keys, $this->keys->wrap('pw'))->backupDirectory($src)['snapshot'];
	}

	private function repo(): Repository {
		return Repository::openWithKey($this->backend, $this->keys);
	}

	public function testAShortWriteIsATargetError(): void {
		if (!is_writable('/dev/full')) {
			$this->markTestSkipped('needs /dev/full');
		}
		$out = fopen('/dev/full', 'wb');
		stream_set_write_buffer($out, 0);
		$this->expectException(RestoreTargetException::class);
		Repository::writeAll($out, 'data', 'dir/a.bin');
	}

	public function testAWriteThatTakesPartOfTheDataGoesOn(): void {
		stream_wrapper_register('ngbpartial', PartialWriteStream::class);
		try {
			$out = fopen('ngbpartial://x', 'wb');
			Repository::writeAll($out, 'abcdefgh', 'dir/a.bin');
			fclose($out);
			$this->assertSame('abcdefgh', PartialWriteStream::$written);
		} finally {
			stream_wrapper_unregister('ngbpartial');
		}
	}

	public function testATargetErrorDoesNotLookLikeDamage(): void {
		$this->assertFalse(Restore::backupLooksDamaged(new RestoreTargetException('Cannot write')));
	}

	/**
	 * A real full disk: run with NGB_TEST_SMALL_DISK set to an empty, writable tmpfs of a few MiB
	 * (docker run --tmpfs /small:size=8m,uid=...), with and without --salvage.
	 *
	 * @dataProvider salvageOrNot
	 */
	public function testAFullDiskStopsTheRestoreAndLeavesNoTemporary(bool $salvage): void {
		$disk = getenv('NGB_TEST_SMALL_DISK');
		if ($disk === false || $disk === '') {
			$this->markTestSkipped('needs NGB_TEST_SMALL_DISK');
		}
		$target = $disk . '/' . bin2hex(random_bytes(4));
		$skipped = $salvage ? [] : null;
		try {
			$this->repo()->restore($this->snapshot, $target, skipped: $skipped);
			$this->fail('12 MiB fitted on the small disk');
		} catch (RestoreTargetException $e) {
			$this->assertStringContainsString('disk full', $e->getMessage());
		} finally {
			$left = self::restoreTemporaries("$target/dir");
			// scandir(), not glob(): the temporaries start with a dot, and glob() would leave them
			// behind on the small disk.
			foreach (is_dir("$target/dir") ? (scandir("$target/dir") ?: []) : [] as $name) {
				if ($name !== '.' && $name !== '..') {
					unlink("$target/dir/$name");
				}
			}
			@rmdir("$target/dir");
			@rmdir($target);
		}
		$this->assertSame([], $left);
		if ($salvage) {
			$this->assertSame([], $skipped, 'nothing is listed as damaged');
		}
	}

	/** @return array<string, array{bool}> */
	public static function salvageOrNot(): array {
		return ['without --salvage' => [false], 'with --salvage' => [true]];
	}

	public function testResumeChecksTheFolderBeforeSkipping(): void {
		$target = $this->tempDir();
		$this->repo()->restore($this->snapshot, $target);
		$outside = $this->tempDir();
		rename("$target/dir", "$outside/dir");
		symlink("$outside/dir", "$target/dir");
		$this->expectException(RestoreTargetException::class);
		$this->repo()->restore($this->snapshot, $target, keepUnchanged: true);
	}

	public function testResumeRemovesTemporariesWhereEverythingIsInPlace(): void {
		$target = $this->tempDir();
		$this->repo()->restore($this->snapshot, $target);
		file_put_contents("$target/dir/a.bin.ngb-restore-0123456789ab", 'left by a stopped restore');
		$this->repo()->restore($this->snapshot, $target, keepUnchanged: true);
		$this->assertFileDoesNotExist("$target/dir/a.bin.ngb-restore-0123456789ab");
	}

	public function testHeartbeatRunsForFilesThatAreSkipped(): void {
		$target = $this->tempDir();
		$this->repo()->restore($this->snapshot, $target);
		$beats = 0;
		$this->repo()->restore($this->snapshot, $target, '', false, function () use (&$beats): void {
			$beats++;
		}, keepUnchanged: true);
		$this->assertSame(3, $beats);
	}

	public function testALongFileNameIsRestored(): void {
		$src = $this->tempDir();
		$name = str_repeat('L', 251) . '.txt'; // 255 bytes: NAME_MAX, the longest a file name can be
		file_put_contents("$src/$name", 'long name');
		$snapshot = $this->repo()->backupDirectory($src)['snapshot'];
		$target = $this->tempDir();
		$this->repo()->restore($snapshot, $target);
		$this->assertSame('long name', file_get_contents("$target/$name"));
		$this->assertSame([], self::restoreTemporaries($target));
	}

	public function testA231ByteFileNameFitsInTheTemporaryName(): void {
		$src = $this->tempDir();
		// 231 bytes: the old "<name>.ngb-restore-<12 hex>" was 256 bytes, over NAME_MAX, and
		// fopen() failed with ENAMETOOLONG (seen in production on btrfs).
		$name = str_repeat('N', 227) . '.txt';
		file_put_contents("$src/$name", 'fits');
		$snapshot = $this->repo()->backupDirectory($src)['snapshot'];
		$target = $this->tempDir();
		$seen = [];
		$this->repo()->restore($snapshot, $target, '', false, function () use ($target, &$seen): void {
			// Runs while the temporary exists, before it is renamed into place.
			foreach (self::restoreTemporaries($target) as $temporary) {
				$seen[$temporary] = true;
			}
		});
		$this->assertSame('fits', file_get_contents("$target/$name"));
		$this->assertNotSame([], $seen, 'the restore wrote through a temporary');
		foreach (array_keys($seen) as $temporary) {
			$this->assertMatchesRegularExpression('/^' . preg_quote(str_repeat('N', 64), '/') . '\.ngb-restore-[0-9a-f]{12}$/', $temporary);
			$this->assertLessThanOrEqual(90, strlen($temporary));
		}
		$this->assertSame([], self::restoreTemporaries($target), 'the temporary is renamed away');
	}

	public function testAMultibyteFileNameIsRestoredWithoutSplittingACharacter(): void {
		$src = $this->tempDir();
		// 63 ASCII bytes, then 3-byte characters: a 64-byte cut falls inside the first one.
		$name = str_repeat('a', 63) . str_repeat('€', 40) . '.txt';
		file_put_contents("$src/$name", 'multibyte');
		$snapshot = $this->repo()->backupDirectory($src)['snapshot'];
		$target = $this->tempDir();
		$this->repo()->restore($snapshot, $target);
		$this->assertSame('multibyte', file_get_contents("$target/$name"));
		$this->assertSame([], self::restoreTemporaries($target));

		$prefix = Repository::restoreTemporaryPrefix($name);
		$this->assertTrue(mb_check_encoding($prefix, 'UTF-8'));
		$this->assertSame(str_repeat('a', 63), $prefix, 'the cut stops before the character it would split');
	}

	public function testTheTemporaryPrefixIsCapped(): void {
		$prefix = Repository::restoreTemporaryPrefix(str_repeat('L', 251) . '.txt');
		$this->assertSame(64, strlen($prefix));
		// "<prefix>.ngb-restore-<12 hex>", with the leading dot in RestoreService: at most 90 bytes.
		$this->assertLessThanOrEqual(90, 1 + strlen($prefix) + strlen('.ngb-restore-') + 12);
	}

	public function testRestoreTemporariesAreRecognizedByTheirSuffix(): void {
		$prefix = Repository::restoreTemporaryPrefix(str_repeat('N', 251) . '.txt');
		$this->assertTrue(Repository::isRestoreTemporary($prefix . '.ngb-restore-0123456789ab'), 'the form a restore to a directory writes');
		$this->assertTrue(Repository::isRestoreTemporary('.' . $prefix . '.ngb-restore-0123456789ab'), 'the form a restore through Nextcloud writes');
		$this->assertTrue(Repository::isRestoreTemporary('a.bin.ngb-restore-a1b2c3'), 'the older 6 hex digits');
		$this->assertFalse(Repository::isRestoreTemporary('.ngb-restore-0123456789ab'), 'a character before the dot is required');
		$this->assertFalse(Repository::isRestoreTemporary('a.bin.txt'));
	}

	/**
	 * glob() does not see dotfiles, and a restore temporary starts with a dot: scan the directory.
	 *
	 * @return list<string>
	 */
	private static function restoreTemporaries(string $dir): array {
		$names = is_dir($dir) ? scandir($dir) : false;
		return array_values(array_filter($names === false ? [] : $names, static fn (string $name): bool => Repository::isRestoreTemporary($name)));
	}
}
