<?php

declare(strict_types=1);

namespace OCA\NgBackup\Tests\Unit\Repository;

use OCA\NgBackup\Backend\LocalBackend;
use OCA\NgBackup\Crypto\KeyRing;
use OCA\NgBackup\Job\BackupRun;
use OCA\NgBackup\Repository\Repository;
use OCA\NgBackup\Service\StrayFiles;
use OCA\NgBackup\Tests\Unit\TempDirTrait;
use PHPUnit\Framework\TestCase;

/**
 * An in-place full restore: what was made since the snapshot is found and moved aside, and a file
 * that kept its size and time but not its content is restored when content is compared.
 */
class InPlaceRestoreTest extends TestCase {
	use TempDirTrait;

	private LocalBackend $backend;
	private KeyRing $keys;
	private string $data;

	protected function setUp(): void {
		$this->backend = new LocalBackend($this->tempDir());
		$this->keys = KeyRing::generate();
		Repository::initWithKey($this->backend, $this->keys, $this->keys->wrap('pw'));
		$this->data = $this->tempDir() . '/data';
		mkdir("$this->data/alice/files/Docs", 0700, true);
		mkdir("$this->data/alice/files/Empty", 0700, true);
		mkdir("$this->data/bob/files", 0700, true);
		file_put_contents("$this->data/alice/files/Docs/a.txt", 'aaa');
		file_put_contents("$this->data/alice/files/Docs/b.txt", 'bbb');
		file_put_contents("$this->data/bob/files/c.txt", 'ccc');
		file_put_contents("$this->data/.ocdata", '');
	}

	private function repo(): Repository {
		return Repository::openWithKey($this->backend, $this->keys);
	}

	/** @param list<string> $exclude */
	private function backup(array $exclude = []): string {
		$state = BackupRun::start(['data' => $this->data], null, '', $exclude);
		for ($i = 0; $i < 500 && $state['phase'] !== 'commit'; $i++) {
			$state = json_decode(json_encode(BackupRun::step($this->repo(), $state, microtime(true) + 30)), true);
		}
		$this->assertSame('commit', $state['phase']);
		$this->repo()->recordSnapshot($state['snapshot']);
		return $state['snapshot'];
	}

	/** @return list<string> */
	private function folders(string $snapshot): array {
		$repo = $this->repo();
		return array_merge(array_column($repo->folderTimes($snapshot), 0), array_column($repo->emptyDirs($snapshot), 0));
	}

	/** @return list<string> */
	private function find(string $snapshot, bool $shuffled = false): array {
		$repo = $this->repo();
		$entries = function () use ($repo, $snapshot, $shuffled): iterable {
			$all = iterator_to_array($repo->entries($snapshot), false);
			if ($shuffled) {
				$all = array_reverse($all);
			}
			return $all;
		};
		return StrayFiles::find($this->data, $entries, $this->folders($snapshot), ['data/*/cache']);
	}

	private function changeSince(): void {
		file_put_contents("$this->data/alice/files/Docs/new.txt", 'new');           // new file, known folder
		mkdir("$this->data/alice/files/Fresh/Deeper", 0700, true);                  // new folder with content
		file_put_contents("$this->data/alice/files/Fresh/Deeper/x.txt", 'x');
		mkdir("$this->data/alice/files/Hollow", 0700);                              // new empty folder
		mkdir("$this->data/carol/files", 0700, true);                               // a user made since
		file_put_contents("$this->data/carol/files/d.txt", 'd');
		mkdir("$this->data/alice/cache", 0700);                                     // left out by a backup
		file_put_contents("$this->data/alice/cache/tmp", 't');
		file_put_contents("$this->data/alice/files/Docs/a.txt", 'changed');         // changed, not new
		unlink("$this->data/bob/files/c.txt");                                      // deleted, not new
	}

	public function testWhatWasMadeSinceIsFoundAndMovedAside(): void {
		$snapshot = $this->backup(['data/*/cache']);
		$this->changeSince();

		$stray = $this->find($snapshot);
		sort($stray);
		$this->assertSame(['alice/files/Docs/new.txt', 'alice/files/Fresh', 'alice/files/Hollow', 'carol/files'], $stray, 'carol could hold a cache (left alone): gone through');

		$counts = StrayFiles::move($this->data, $stray, 'ngb-moved-test');
		$this->assertSame(['files' => 1, 'folders' => 3], $counts);
		$this->assertFileDoesNotExist("$this->data/alice/files/Docs/new.txt");
		$this->assertSame('new', file_get_contents("$this->data/ngb-moved-test/alice/files/Docs/new.txt"));
		$this->assertSame('x', file_get_contents("$this->data/ngb-moved-test/alice/files/Fresh/Deeper/x.txt"));
		$this->assertSame('d', file_get_contents("$this->data/ngb-moved-test/carol/files/d.txt"));
		$this->assertDirectoryExists("$this->data/ngb-moved-test/alice/files/Hollow");
		$this->assertSame('t', file_get_contents("$this->data/alice/cache/tmp"), 'what a backup leaves out stays');
		$this->assertSame('changed', file_get_contents("$this->data/alice/files/Docs/a.txt"), 'a changed file is the restore\'s, not moved');
		$this->assertDirectoryExists("$this->data/alice/files/Empty");

		// The folder of moved files is not found again (it is left alone by the caller's excludes)
		$this->assertSame([], StrayFiles::find($this->data, fn () => $this->repo()->entries($snapshot), $this->folders($snapshot), ['data/*/cache', 'data/ngb-moved-*']));
	}

	public function testWhatToLeaveAloneInANewFolderStaysAndTheRestOfItMoves(): void {
		$snapshot = $this->backup(['data/*/cache']);
		mkdir("$this->data/dave/cache", 0700, true);           // a new user, with a cache a backup leaves out
		file_put_contents("$this->data/dave/cache/c", 'c');
		mkdir("$this->data/dave/files", 0700);
		file_put_contents("$this->data/dave/files/f.txt", 'f');
		mkdir("$this->data/alice/files/Locked", 0700);        // the backup could not read it
		file_put_contents("$this->data/alice/files/Locked/l.txt", 'l');
		file_put_contents("$this->data/alice/files/Docs/odd\\name.txt", 'o'); // a name a snapshot cannot hold

		$repo = $this->repo();
		$stray = StrayFiles::find($this->data, fn () => $repo->entries($snapshot), $this->folders($snapshot), ['data/*/cache'],
			null, ['data/alice/files/Locked']);
		sort($stray);
		$this->assertSame(['dave/files'], $stray);
	}

	public function testWithoutAListOfFoldersOnlyFilesAreMoved(): void {
		$snapshot = $this->backup();
		mkdir("$this->data/alice/files/Fresh/Empty", 0700, true);
		file_put_contents("$this->data/alice/files/Fresh/x.txt", 'x');
		$repo = $this->repo();
		$stray = StrayFiles::find($this->data, fn () => $repo->entries($snapshot), [], [], null, [], false);
		$this->assertSame(['alice/files/Fresh/x.txt'], $stray, 'the empty folders of the snapshot (Empty, alice/files/Empty) stay');
	}

	public function testASnapshotInAnotherOrderGivesTheSameResult(): void {
		$snapshot = $this->backup(['data/*/cache']);
		$this->changeSince();
		$inOrder = $this->find($snapshot);
		$other = $this->find($snapshot, true);
		sort($inOrder);
		sort($other);
		$this->assertSame($inOrder, $other);
	}

	public function testNothingNewMeansNothingToMove(): void {
		$snapshot = $this->backup();
		$this->assertSame([], $this->find($snapshot));
		$this->assertSame(['files' => 0, 'folders' => 0], StrayFiles::move($this->data, [], 'ngb-moved-none'));
	}

	public function testAFileThatKeptItsSizeAndTimeIsRestoredWhenContentIsCompared(): void {
		$big = random_bytes(Repository::BLOB_SIZE + 1000); // two blobs: the change is in the second
		file_put_contents("$this->data/alice/files/Docs/big.bin", $big);
		$snapshot = $this->backup();
		$path = "$this->data/alice/files/Docs/big.bin";
		$small = "$this->data/alice/files/Docs/b.txt";
		$times = [filemtime($path), filemtime($small)];
		$tampered = substr($big, 0, -10) . str_repeat("\0", 10);
		file_put_contents($path, $tampered);
		file_put_contents($small, 'BBB');
		touch($path, $times[0]);
		touch($small, $times[1]);

		$this->repo()->restore($snapshot, $this->data, 'data/', true, null, $null, true);
		$this->assertSame($tampered, file_get_contents($path), 'by size and time alone it looks unchanged');
		$this->assertSame('BBB', file_get_contents($small));

		$restored = $this->repo()->restore($snapshot, $this->data, 'data/', true, null, $null, true, true);
		$this->assertSame($big, file_get_contents($path));
		$this->assertSame('bbb', file_get_contents($small));
		$this->assertSame(5, $restored, 'every file of the snapshot is counted, restored or left');
	}

	public function testASymbolicLinkOrAFolderWhereTheRestoreWritesIsRefusedBeforeAnythingChanges(): void {
		$snapshot = $this->backup();
		$repo = $this->repo();
		$entries = fn () => $repo->entries($snapshot);
		StrayFiles::checkWritable($this->data, $entries, []); // as it was: nothing in the way

		// bob's folder moved to another disk, a link left in its place
		rename("$this->data/bob", "$this->data/bob-elsewhere");
		symlink("$this->data/bob-elsewhere", "$this->data/bob");
		$this->expectExceptionOnce(fn () => StrayFiles::checkWritable($this->data, $entries, []), 'Cannot restore into bob: it is a symbolic link');
		unlink("$this->data/bob");
		rename("$this->data/bob-elsewhere", "$this->data/bob");

		// A file of the snapshot that is a link now
		unlink("$this->data/alice/files/Docs/b.txt");
		symlink("$this->data/bob/files/c.txt", "$this->data/alice/files/Docs/b.txt");
		$this->expectExceptionOnce(fn () => StrayFiles::checkWritable($this->data, $entries, []), 'b.txt');
		unlink("$this->data/alice/files/Docs/b.txt");

		// A folder where the snapshot has a file: refused, unless it is moved aside
		mkdir("$this->data/alice/files/Docs/b.txt", 0700);
		$this->expectExceptionOnce(fn () => StrayFiles::checkWritable($this->data, $entries, []), 'is a folder now');
		StrayFiles::checkWritable($this->data, $entries, ['alice/files/Docs/b.txt']);
		rmdir("$this->data/alice/files/Docs/b.txt");

		// An empty folder of the snapshot that is a link now: no file of the snapshot is in it
		rename("$this->data/alice/files/Empty", "$this->data/empty-elsewhere");
		symlink("$this->data/empty-elsewhere", "$this->data/alice/files/Empty");
		StrayFiles::checkWritable($this->data, $entries, []);
		$this->expectExceptionOnce(fn () => StrayFiles::checkWritable($this->data, $entries, [], null, $this->folders($snapshot)), 'alice/files/Empty');
	}

	public function testAFileWhereTheSnapshotHasAFolderIsRefusedUnlessItIsMoved(): void {
		$snapshot = $this->backup();
		$repo = $this->repo();
		$entries = fn () => $repo->entries($snapshot);
		// The folder Empty became a file, and is left alone (excluded): the restore could not make the folder
		rmdir("$this->data/alice/files/Empty");
		file_put_contents("$this->data/alice/files/Empty", 'e');
		$this->expectExceptionOnce(fn () => StrayFiles::checkWritable($this->data, $entries, [], null, $this->folders($snapshot)), 'alice/files/Empty: it is a file now');
		StrayFiles::checkWritable($this->data, $entries, ['alice/files/Empty'], null, $this->folders($snapshot));
		// A folder with files of the snapshot in it, a file now
		unlink("$this->data/alice/files/Empty");
		mkdir("$this->data/alice/files/Empty");
		unlink("$this->data/bob/files/c.txt");
		rmdir("$this->data/bob/files");
		file_put_contents("$this->data/bob/files", 'f');
		$this->expectExceptionOnce(fn () => StrayFiles::checkWritable($this->data, $entries, []), 'bob/files: it is a file now');
	}

	public function testAFolderThatCannotBeListedIsRefusedUnlessItMovesAsAWhole(): void {
		if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
			$this->markTestSkipped('root can list any folder');
		}
		$snapshot = $this->backup();
		$repo = $this->repo();
		chmod("$this->data/alice/files/Empty", 0300);
		try {
			$this->expectExceptionOnce(fn () => StrayFiles::find($this->data, fn () => $repo->entries($snapshot), $this->folders($snapshot), []), 'Cannot read the folder alice/files/Empty');
			mkdir("$this->data/alice/files/Fresh/Shut", 0700, true);
			chmod("$this->data/alice/files/Fresh/Shut", 0300);
			chmod("$this->data/alice/files/Empty", 0700);
			$this->assertSame(['alice/files/Fresh'], StrayFiles::find($this->data, fn () => $repo->entries($snapshot), $this->folders($snapshot), []));
		} finally {
			@chmod("$this->data/alice/files/Empty", 0700);
			@chmod("$this->data/alice/files/Fresh/Shut", 0700);
		}
	}

	public function testAnExcludedPathIsMatchedAsItIsWhenItHasNoWildcard(): void {
		$snapshot = $this->backup();
		mkdir("$this->data/alice/Logs[old]", 0700);
		file_put_contents("$this->data/alice/Logs[old]/nextcloud.log", 'l');
		file_put_contents("$this->data/alice/Logs[old]/other.txt", 'o');
		$repo = $this->repo();
		$stray = StrayFiles::find($this->data, fn () => $repo->entries($snapshot), $this->folders($snapshot), ['data/alice/Logs[old]/nextcloud.log']);
		$this->assertSame(['alice/Logs[old]/other.txt'], $stray, 'the folder holds the excluded log: only the other file moves');
	}

	public function testAMountPointIsNotMovedEvenOnTheSameDevice(): void {
		mkdir("$this->data/carol/files", 0700, true);
		$real = realpath($this->data);
		StrayFiles::checkMovable($this->data, ['carol'], null, ['/', '/proc']);
		$this->expectExceptionOnce(fn () => StrayFiles::checkMovable($this->data, ['carol'], null, ['/', "$real/carol/files"]), 'carol/files in it is a mount point');
		$this->expectExceptionOnce(fn () => StrayFiles::checkMovable($this->data, ['carol'], null, ["$real/carol"]), 'it is a mount point');
	}

	private function expectExceptionOnce(\Closure $fn, string $text): void {
		try {
			$fn();
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString($text, $e->getMessage());
			$this->assertStringContainsString('Nothing was changed', $e->getMessage());
			return;
		}
		$this->fail("expected a refusal with '$text'");
	}
}
