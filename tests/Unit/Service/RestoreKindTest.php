<?php

declare(strict_types=1);

namespace OCA\NgBackup\Tests\Unit\Service;

use OCA\NgBackup\Service\RestoreService;
use OCA\NgBackup\Service\TeamFolders;
use PHPUnit\Framework\TestCase;

class RestoreKindTest extends TestCase {
	private function service(): RestoreService {
		// Team folders 3 (on the root storage) and 7 (separate storage) exist here, 9 and 30 do not
		$teams = (new \ReflectionClass(TeamFolders::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(TeamFolders::class, 'known'))->setValue($teams, [
			3 => ['mountPoint' => 'Team A', 'rootId' => 30, 'separate' => false],
			7 => ['mountPoint' => 'Team B', 'rootId' => 70, 'separate' => true],
			9 => null,
			30 => null,
		]);
		$s = (new \ReflectionClass(RestoreService::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(RestoreService::class, 'teamFolders'))->setValue($s, $teams);
		return $s;
	}

	public function testKinds(): void {
		$s = $this->service();
		$this->assertSame('files', $s->restoreKind('data/alice/files'));
		$this->assertSame('files', $s->restoreKind('data/alice/files/Docs/a.txt'));
		$this->assertSame('trash', $s->restoreKind('data/alice/files_trashbin/files'));
		$this->assertSame('trash', $s->restoreKind('data/alice/files_trashbin/files/a.txt.d1700000000'));
		$this->assertNull($s->restoreKind('data/alice/files_trashbin/versions'));
		$this->assertSame('versions', $s->restoreKind('data/alice/files_versions/Docs/a.txt.v1700000000'));
		$this->assertNull($s->restoreKind('data/alice'));
		$this->assertNull($s->restoreKind('data/alice/cache'));
		$this->assertNull($s->restoreKind('data/alice/files/../../config'));
		$this->assertSame('team', $s->restoreKind('data/__groupfolders/3'));
		$this->assertSame('team', $s->restoreKind('data/__groupfolders/3/files/x'));
		$this->assertNull($s->restoreKind('data/__groupfolders/7'), 'with separate storage only its files folder');
		$this->assertNull($s->restoreKind('data/__groupfolders/7/other'));
		$this->assertSame('team', $s->restoreKind('data/__groupfolders/7/files'));
		$this->assertNull($s->restoreKind('data/__groupfolders/9/x'), 'a Team folder that is not here');
		$this->assertSame('team-trash', $s->restoreKind('data/__groupfolders/trash/3'));
		$this->assertNull($s->restoreKind('data/__groupfolders/30/x'));
		// The trash and versions of a Team folder: next to its files with separate storage (7), else in trash/<id> (3)
		$this->assertSame('team-trash', $s->restoreKind('data/__groupfolders/7/trash'));
		$this->assertSame('team-trash', $s->restoreKind('data/__groupfolders/7/trash/a.txt.d1700000000'));
		$this->assertSame('team-versions', $s->restoreKind('data/__groupfolders/7/versions/83/1700000000'));
		$this->assertSame('team-trash', $s->restoreKind('data/__groupfolders/trash/3/a.txt.d1700000000'));
		$this->assertSame('team-versions', $s->restoreKind('data/__groupfolders/versions/3'));
		$this->assertSame('team', $s->restoreKind('data/__groupfolders/3/trash/x'), 'a folder "trash" in the files');
		$this->assertNull($s->restoreKind('data/__groupfolders/trash/7'), 'with separate storage not here');
		$this->assertNull($s->restoreKind('data/__groupfolders/9/trash'), 'a Team folder that is not here');
		$this->assertNull($s->restoreKind('data/__groupfolders/versions/9'));
		$this->assertTrue(RestoreService::isHistory('team-versions'));
		$this->assertFalse(RestoreService::isHistory('team'));
	}

	public function testSelections(): void {
		$s = $this->service();
		$this->assertSame('files', $s->selectionKind(['data/alice/files/Docs/a.txt', 'data/alice/files/Docs/Sub']));
		$this->assertSame('files', $s->selectionKind(['data/alice/files/a.txt', 'data/alice/files/b.txt']), 'in the root of the files');
		$this->assertSame('trash', $s->selectionKind(['data/alice/files_trashbin/files/a.d1700000000', 'data/alice/files_trashbin/files/b.d1700000000']));
		$this->assertSame('team', $s->selectionKind(['data/__groupfolders/3/a', 'data/__groupfolders/3/b']));
		$this->assertSame('files', $s->selectionKind(['data/alice/files']), 'one path: as restoreKind()');
		$this->assertNull($s->selectionKind([]));
		$this->assertNull($s->selectionKind(['data/alice/files/a', 'data/alice/files/a']), 'twice the same');
		$this->assertNull($s->selectionKind(['data/alice/files/a', 'data/alice/files/Docs/b']), 'two folders');
		$this->assertNull($s->selectionKind(['data/alice/files', 'data/alice/files_versions']), 'of two kinds, in a folder that is none');
		$this->assertNull($s->selectionKind(['data/alice/files', 'data/bob/files']), 'two users');
		$this->assertNull($s->selectionKind(['data/alice/files/a', 'data/alice/files/../b']), 'not a safe path');
		$this->assertNull($s->selectionKind(['data/__groupfolders/3', 'data/__groupfolders/7/files']), 'two Team folders');
		$this->assertSame('team-versions', $s->selectionKind(['data/__groupfolders/7/versions/83', 'data/__groupfolders/7/versions/84']));
	}

	public function testDeletedAndVersionNames(): void {
		$t = 1700000000;
		$d = date('Y-m-d H.i.s', $t);
		$this->assertSame("report (deleted $d).odt", RestoreService::deletedName("report.odt.d$t"));
		$this->assertSame("Folder (deleted $d)/sub/a.txt", RestoreService::deletedName("Folder.d$t/sub/a.txt"));
		$this->assertSame("v1.2 (deleted $d)/a.txt", RestoreService::deletedName("v1.2.d$t/a.txt"));
		$this->assertSame("v1.2 (deleted $d)", RestoreService::deletedName("v1.2.d$t", true), 'an empty folder');
		$this->assertSame("noext (deleted $d)", RestoreService::deletedName("noext.d$t"));
		$this->assertSame("Docs/report (version $d).odt", RestoreService::versionName("Docs/report.odt.v$t"));
		$this->assertSame('Docs/plain.txt', RestoreService::versionName('Docs/plain.txt'));
		$this->assertSame(".hidden (version $d)", RestoreService::versionName(".hidden.v$t"));
	}

	public function testVersionLabelsOnlyForTheVersionFolderOfATeamFolderHere(): void {
		$s = $this->service();
		$items = [['name' => '83', 'type' => 'dir', 'size' => 1, 'mtime' => null, 'files' => 1]];
		$target = new \OCA\NgBackup\Db\Target();
		// Returned as they are without reading anything (the service has no location or cache here)
		foreach (['data/alice/files_versions', 'data/__groupfolders/7/versions/83', 'data/__groupfolders/versions/7',
			'data/__groupfolders/9/versions', 'data/__groupfolders/3/versions', 'data/__groupfolders/7/files'] as $path) {
			$this->assertSame([$items, null], $s->versionLabels($target, 'snap', $path, $items), $path);
		}
		$this->assertSame([[['name' => 'a.txt', 'type' => 'file', 'size' => 1, 'mtime' => 1, 'files' => 1]], null],
			$s->versionLabels($target, 'snap', 'data/__groupfolders/7/versions', [['name' => 'a.txt', 'type' => 'file', 'size' => 1, 'mtime' => 1, 'files' => 1]]),
			'no numbered folders');
	}
}
