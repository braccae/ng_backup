<?php

declare(strict_types=1);

namespace OCA\NgBackup\Tests\Unit\Repository;

use OCA\NgBackup\Backend\BackendException;
use OCA\NgBackup\Backend\IBackend;
use OCA\NgBackup\Backend\LocalBackend;
use OCA\NgBackup\Crypto\KeyRing;
use OCA\NgBackup\Repository\Repository;
use OCA\NgBackup\Tests\Unit\TempDirTrait;
use PHPUnit\Framework\TestCase;

/** Checks in steps (Repository::verifyStep()), each step with a repository opened afresh, as cron does. */
class VerifyStepTest extends TestCase {
	use TempDirTrait;

	private string $root;
	private LocalBackend $backend;
	private KeyRing $keys;
	private ArrayIndexCache $cache;
	private string $snapshot;

	protected function setUp(): void {
		$this->root = $this->tempDir();
		$this->backend = new LocalBackend($this->root);
		$this->keys = KeyRing::generate();
		$this->cache = new ArrayIndexCache();
		Repository::initWithKey($this->backend, $this->keys, $this->keys->wrap('pw'));
		$src = $this->tempDir();
		// A pack per backup; the last snapshot needs them all.
		for ($i = 0; $i < 6; $i++) {
			file_put_contents("$src/f$i", random_bytes(50000));
			$this->snapshot = $this->open()->backupDirectory($src)['snapshot'];
		}
		copy("$src/f0", "$src/same"); // the same blob in two files
		$this->snapshot = $this->open()->backupDirectory($src)['snapshot'];
	}

	private function open(?IBackend $backend = null): Repository {
		return Repository::openWithKey($backend ?? $this->backend, $this->keys, $this->cache, null);
	}

	/** @return array{0: array, 1: list<string>} the final state, and the phase after each step */
	private function check(bool $deep, float $seconds = -1.0, bool $list = false, ?IBackend $backend = null): array {
		$state = Repository::startVerify();
		$phases = [];
		while ($state['phase'] !== 'done') {
			$this->assertLessThan(50, count($phases), 'the check does not get on');
			$repo = $this->open($backend);
			$repo->listPacksAbove = $list ? 0 : 256;
			$state = json_decode(json_encode($repo->verifyStep($this->snapshot, $deep, $state, microtime(true) + $seconds)), true);
			$phases[] = $state['phase'];
		}
		return [$state, $phases];
	}

	private function pack(int $n): string {
		$packs = $this->backend->list('packs');
		sort($packs);
		return $packs[$n];
	}

	public function testInOneStepOrInMany(): void {
		[$once, $phases] = $this->check(true, 60.0);
		$this->assertSame(['done'], $phases);
		[$steps, $phases] = $this->check(true);
		$this->assertGreaterThan(5, count(array_keys($phases, 'data')));
		$this->assertSame($once['stats'], $steps['stats']);
		$this->assertSame(['files' => 7, 'blobs' => 6, 'bytes' => 300000, 'missing' => 0, 'failed' => 0, 'unreadable' => 0], $steps['stats']);
		$this->assertSame([], $steps['examples']);
	}

	public function testTheQuickCheckReadsNoContent(): void {
		[$state, $phases] = $this->check(false);
		$this->assertNotContains('data', $phases);
		$this->assertSame(0, $state['stats']['bytes']);
		$this->assertSame(6, $state['stats']['blobs']);
	}

	public function testAMissingPackIsFoundOnceAndItsFilesNamed(): void {
		$this->backend->delete($this->pack(2));
		foreach ([false, true] as $list) {
			foreach ([false, true] as $deep) {
				[$state] = $this->check($deep, list: $list);
				$this->assertSame(1, $state['stats']['missing']);
				$this->assertSame(0, $state['stats']['unreadable'], 'reported once, not also as unreadable');
				$this->assertSame(5, $state['stats']['blobs']);
				$this->assertNotSame([], $state['examples']);
			}
		}
	}

	public function testAMissingIndexFileIsFoundAlthoughItIsCached(): void {
		$this->open();
		$this->backend->delete('index/' . basename($this->pack(1)));
		[$state] = $this->check(false);
		$this->assertSame(1, $state['stats']['missing']);
	}

	public function testADamagedIndexFileIsFoundAlthoughItIsCached(): void {
		$this->open();
		file_put_contents($this->root . '/index/' . basename($this->pack(1)), 'damaged');
		$this->expectException(\Exception::class);
		$this->check(false);
	}

	public function testOnlyTheDeepCheckFindsADamagedPack(): void {
		$path = $this->root . '/' . $this->pack(3);
		$bytes = file_get_contents($path);
		$bytes[25000] = chr(~ord($bytes[25000]) & 0xFF);
		file_put_contents($path, $bytes);
		$this->assertSame(0, $this->check(false)[0]['stats']['failed']);
		[$state] = $this->check(true);
		$this->assertSame(1, $state['stats']['failed']);
		$this->assertNotSame([], $state['examples']);
	}

	public function testAMissingDatabaseManifest(): void {
		$this->open()->writeSnapshot('snap-no-db', ['time' => gmdate('c'), 'db' => 'db/does-not-exist'], []);
		$this->snapshot = 'snap-no-db';
		[$state] = $this->check(true);
		$this->assertSame(1, $state['stats']['missing']);
		$this->assertSame(['database'], $state['examples']);
	}

	public function testReadErrorsAreUnreadableNotDamaged(): void {
		[$state] = $this->check(true, backend: new FlakyPackBackend($this->backend));
		$this->assertSame(6, $state['stats']['unreadable']);
		$this->assertSame(0, $state['stats']['failed']);
	}

	public function testALocationThatIsGoneIsNotReportedAsDamage(): void {
		$state = Repository::startVerify();
		$backend = new FlakyPackBackend($this->backend);
		$repo = $this->open($backend);
		while ($state['phase'] !== 'data') {
			$state = $repo->verifyStep($this->snapshot, true, $state, 0.0);
		}
		$backend->gone = true;
		$this->expectException(BackendException::class);
		$repo->verifyStep($this->snapshot, true, $state, microtime(true) + 60.0);
	}

	public function testAnInterruptedStepGoesOnLater(): void {
		$state = $this->open()->verifyStep($this->snapshot, true, Repository::startVerify(), microtime(true) + 60.0, static fn (): bool => true);
		$this->assertSame('packs', $state['phase']);
		$state = $this->open()->verifyStep($this->snapshot, true, $state, microtime(true) + 60.0);
		$this->assertSame('done', $state['phase']);
		$this->assertSame(300000, $state['stats']['bytes']);
	}
}

/** Delegates to a real backend, but packs cannot be read; with $gone nothing seems to be there. */
final class FlakyPackBackend implements IBackend {
	use \OCA\NgBackup\Backend\GetsOneByOne;

	public bool $gone = false;

	public function __construct(
		private IBackend $inner,
	) {
	}

	public function put(string $path, $stream): void {
		$this->inner->put($path, $stream);
	}

	public function get(string $path) {
		return str_starts_with($path, 'packs/') ? throw new BackendException('connection reset') : $this->inner->get($path);
	}

	public function getRange(string $path, int $offset, int $length): string {
		throw new BackendException('connection reset');
	}

	public function exists(string $path): bool {
		return !$this->gone && $this->inner->exists($path);
	}

	public function move(string $from, string $to): void {
		$this->inner->move($from, $to);
	}

	public function list(string $prefix): array {
		return $this->inner->list($prefix);
	}

	public function listFiles(string $dir): array {
		return $this->inner->listFiles($dir);
	}

	public function delete(string $path): void {
		$this->inner->delete($path);
	}
}
