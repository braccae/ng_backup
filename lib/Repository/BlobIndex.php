<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Repository;

use OCA\NgBackup\Backend\BackendException;
use OCA\NgBackup\Backend\IBackend;
use OCA\NgBackup\Crypto\StreamCipher;

/**
 * Which blob lives in which pack. Every uploaded pack gets its own small encrypted index file
 * (index/<packId>), written right after the pack, so an interrupted run leaves a consistent
 * repository and the next run can reuse what was already uploaded.
 *
 * The whole index is in memory, in a compact form. Open a repository once per process where
 * possible; for the latest catalog, Repository::reloadCatalog() is enough.
 */
final class BlobIndex {
	/**
	 * Blob id => pack number, offset, length, raw size and flags in 32 bytes (see add()): an array
	 * per blob takes about three times the memory.
	 *
	 * @var array<string, string>
	 */
	private array $blobs = [];
	/** @var list<string> pack number => pack id */
	private array $packIds = [];
	/** @var array<string, int> pack id => pack number */
	private array $packNumbers = [];
	/** @var array<string, true> blobs added in this run but whose pack is not uploaded yet */
	private array $pending = [];

	private ?IIndexCache $cache = null;
	/** @var list<\Closure():void>|null cache writes held back by holdCache(), or null when writing directly */
	private ?array $heldCacheWrites = null;
	private string $repositoryId = '';
	/** Index files read from the cache, or written to it in one transaction, at a time while loading. */
	private const CACHE_LOT = 256;
	/** Index files downloaded at a time by recheck(): few enough for a short step over a slow connection. */
	private const RECHECK_LOT = 64;
	/** @var int index files downloaded by the last load() (for tests and diagnostics) */
	public int $downloaded = 0;
	/** @var array<string, true> packs whose index file is loaded (refresh() fetches only others) */
	private array $loaded = [];

	public function __construct(
		private IBackend $backend,
		private StreamCipher $cipher,
	) {
	}

	public function setCache(IIndexCache $cache, string $repositoryId): void {
		$this->cache = $cache;
		$this->repositoryId = $repositoryId;
	}

	/**
	 * Hold back cache writes until releaseCache(). The database dump reads inside a read-only
	 * transaction on the same connection that the cache writes to: a write there fails on
	 * PostgreSQL and would be rolled back with the dump transaction elsewhere.
	 */
	public function holdCache(): void {
		$this->heldCacheWrites ??= [];
	}

	/** Write the cache changes held back since holdCache(). */
	public function releaseCache(): void {
		$writes = $this->heldCacheWrites ?? [];
		$this->heldCacheWrites = null;
		foreach ($writes as $write) {
			$write();
		}
	}

	/** @param list<array{id:string, offset:int, length:int, raw:int, flags:int}> $entries */
	private function cachePut(string $packId, array $entries): void {
		if ($this->heldCacheWrites !== null) {
			$this->heldCacheWrites[] = function () use ($packId, $entries): void {
				$this->cache?->put($this->repositoryId, $packId, $entries);
			};
			return;
		}
		$this->cache?->put($this->repositoryId, $packId, $entries);
	}

	/** @param list<string> $packIds */
	private function cacheRemove(array $packIds): void {
		if ($this->heldCacheWrites !== null) {
			$this->heldCacheWrites[] = function () use ($packIds): void {
				$this->cache?->remove($this->repositoryId, $packIds);
			};
			return;
		}
		$this->cache?->remove($this->repositoryId, $packIds);
	}

	/**
	 * Load the index: one listing of index/, entries from the local cache where available,
	 * and only the index files that are not cached yet are downloaded. Cached packs that no
	 * longer exist on the backend are dropped from the cache.
	 *
	 * The entries are read a lot of packs at a time and never held all at once next to the index:
	 * background jobs have 512 MB, for hundreds of thousands of blobs (#38).
	 */
	public function load(bool $verify = false, ?callable $progress = null): void {
		$cached = array_fill_keys($this->cache?->packIds($this->repositoryId) ?? [], true);
		$this->downloaded = 0;
		$paths = $this->listIndex(array_map('strval', array_keys($this->loaded + $cached)));
		// only now: an empty listing that listIndex() refused leaves the index as it was
		$this->blobs = [];
		$this->packIds = array_map('basename', $paths); // numbered in listing order, see add()
		$this->packNumbers = array_flip($this->packIds);
		$this->loaded = array_fill_keys($this->packIds, true);
		$fetch = [];
		foreach (array_chunk($paths, self::CACHE_LOT) as $lot) {
			$ids = $verify ? [] : array_values(array_filter(array_map('basename', $lot), static fn (string $id): bool => isset($cached[$id])));
			$rows = $ids === [] ? [] : ($this->cache?->get($this->repositoryId, $ids) ?? []);
			foreach ($lot as $path) {
				$packId = basename($path);
				if (isset($rows[$packId])) {
					$this->add($packId, $rows[$packId], true);
				} else {
					$fetch[] = $path;
				}
			}
		}
		unset($rows);
		// The rest is downloaded several at a time where the location allows it: on a large
		// repository these are tens of thousands of small files.
		$total = count($fetch);
		$toCache = []; // written to the cache a few hundred at a time, each lot in one transaction
		$verified = []; // pack id => its index file as JSON, much smaller than decoded
		foreach ($this->backend->getMany($fetch) as $path => $data) {
			$packId = basename($path);
			$json = $this->cipher->decryptString($data, 'index:' . $packId);
			$entries = self::decode($json);
			$this->downloaded++;
			if ($this->cache !== null && $verify) {
				$verified[$packId] = $json;
			} elseif ($this->cache !== null) {
				$toCache[$packId] = $entries;
				if (count($toCache) >= self::CACHE_LOT) {
					$this->cache->putMany($this->repositoryId, $toCache);
					$toCache = [];
				}
			}
			$this->add($packId, $entries, true);
			if ($progress !== null) {
				$progress($this->downloaded, $total);
			}
		}
		if ($verify) {
			// Refresh the cache from what was just verified, as the index files list it: a blob in
			// two packs is in both rows, so that removing one of the packs leaves the other right.
			// In one transaction: one row at a time took more than 6 minutes on a 1 TB repository
			// (27,547 packs), long enough for the location to drop the connection.
			$this->cache?->replaceAll($this->repositoryId, (static function () use ($verified): \Generator {
				foreach ($verified as $packId => $json) {
					yield $packId => self::decode($json);
				}
			})());
			return;
		}
		if ($toCache !== []) {
			$this->cache?->putMany($this->repositoryId, $toCache);
		}
		$stale = array_map('strval', array_keys(array_diff_key($cached, $this->loaded)));
		if ($stale !== []) {
			$this->cache?->remove($this->repositoryId, $stale);
		}
	}

	/**
	 * Download and authenticate the index files again, in order, going on after pack $after; the
	 * cache gets what was read. For a check in steps, where load(true) would start over each time.
	 * Does at least one lot. This index itself is not changed: load() it when finished.
	 *
	 * @param callable():bool $stop asked after each lot
	 * @return array{after:string, done:int, total:int, finished:bool}
	 */
	public function recheck(string $after, callable $stop): array {
		$ids = array_map('basename', $this->listIndex(array_map('strval', array_keys($this->loaded))));
		sort($ids, SORT_STRING);
		$todo = array_values(array_filter($ids, static fn (string $id): bool => strcmp($id, $after) > 0));
		$total = count($ids);
		$done = $total - count($todo);
		foreach (array_chunk($todo, self::RECHECK_LOT) as $lot) {
			$packs = [];
			foreach ($this->backend->getMany(array_map(static fn (string $id): string => 'index/' . $id, $lot)) as $path => $data) {
				$packId = basename($path);
				$packs[$packId] = self::decode($this->cipher->decryptString($data, 'index:' . $packId));
			}
			$this->cache?->putMany($this->repositoryId, $packs);
			$after = $lot[count($lot) - 1];
			$done += count($lot);
			if ($stop()) {
				break;
			}
		}
		return ['after' => $after, 'done' => $done, 'total' => $total, 'finished' => $done >= $total];
	}

	/** @return list<array{id:string, offset:int, length:int, raw:int, flags:int}> */
	private static function decode(string $json): array {
		/** @var list<array{id:string, offset:int, length:int, raw:int, flags:int}> authenticated: written by NG Backup */
		return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * @param list<array{id:string, offset:int, length:int, raw:int, flags:int}> $entries
	 * @param bool $inListingOrder a blob that is also in a pack listed later stays there, in
	 *                             whatever order the packs are added; otherwise this pack takes it over
	 */
	private function add(string $packId, array $entries, bool $inListingOrder = false): void {
		$number = $this->packNumbers[$packId] ?? null;
		if ($number === null) {
			$number = count($this->packIds);
			$this->packIds[] = $packId;
			$this->packNumbers[$packId] = $number;
		}
		foreach ($entries as $e) {
			if ($inListingOrder && isset($this->blobs[$e['id']]) && self::unpack($this->blobs[$e['id']])['pack'] > $number) {
				continue;
			}
			$this->blobs[$e['id']] = pack('VPPPV', $number, $e['offset'], $e['length'], $e['raw'], $e['flags']);
		}
	}

	/** @return array{pack:int, offset:int, length:int, raw:int, flags:int} */
	private static function unpack(string $blob): array {
		/** @var array{pack:int, offset:int, length:int, raw:int, flags:int} */
		return unpack('Vpack/Poffset/Plength/Praw/Vflags', $blob);
	}

	public function has(string $id): bool {
		return isset($this->blobs[$id]) || isset($this->pending[$id]);
	}

	/** @return array{0:string, 1:int, 2:int, 3:int, 4:int} */
	public function get(string $id): array {
		$b = self::unpack($this->blobs[$id] ?? throw new RepositoryException('Blob not in index: ' . $id));
		return [$this->packIds[$b['pack']], $b['offset'], $b['length'], $b['raw'], $b['flags']];
	}

	public function addPending(string $id): void {
		$this->pending[$id] = true;
	}

	/** @param list<string> $ids */
	public function dropPending(array $ids): void {
		foreach ($ids as $id) {
			unset($this->pending[$id]);
		}
	}

	/** @param list<array{id:string, offset:int, length:int, raw:int, flags:int}> $entries */
	public function addPack(string $packId, array $entries): void {
		$stream = fopen('php://memory', 'w+b');
		fwrite($stream, $this->cipher->encryptString(json_encode($entries, JSON_THROW_ON_ERROR), 'index:' . $packId));
		rewind($stream);
		$this->backend->put('index/' . $packId, $stream);
		$this->cachePut($packId, $entries);
		$this->loaded[$packId] = true;
		$this->add($packId, $entries);
		$this->dropPending(array_column($entries, 'id'));
	}

	/**
	 * Add the index files that appeared on the location since load(), such as those of packs
	 * another server's cleanup wrote while a restore runs. Only adds and updates: a blob is
	 * never dropped, as a listing that misses files (a connection that failed) must not make a
	 * restore lose blobs it knows. A blob in a new pack takes that pack's place.
	 */
	public function refresh(): void {
		$fetch = [];
		foreach ($this->listIndex(array_map('strval', array_keys($this->loaded))) as $path) {
			if (!isset($this->loaded[basename($path)])) {
				$fetch[] = $path;
			}
		}
		$toCache = [];
		$cacheError = null;
		foreach ($this->backend->getMany($fetch) as $path => $data) {
			$packId = basename($path);
			$entries = self::decode($this->cipher->decryptString($data, 'index:' . $packId));
			$this->downloaded++;
			$this->add($packId, $entries);
			$this->loaded[$packId] = true;
			$toCache[$packId] = $entries;
			if (count($toCache) >= self::CACHE_LOT) {
				$cacheError ??= $this->tryCache($toCache);
				$toCache = [];
			}
		}
		$cacheError ??= $this->tryCache($toCache);
		if ($cacheError !== null) {
			throw $cacheError;
		}
	}

	/**
	 * For refresh(): an error is kept until all blobs are found, as the one that is needed may be in
	 * a later pack.
	 *
	 * @param array<string, list<array{id:string, offset:int, length:int, raw:int, flags:int}>> $packs
	 */
	private function tryCache(array $packs): ?\Throwable {
		try {
			if ($packs !== []) {
				$this->cache?->putMany($this->repositoryId, $packs);
			}
			return null;
		} catch (\Throwable $e) {
			return $e;
		}
	}

	/**
	 * The index files on the location. An empty listing while index files are known ($known,
	 * pack ids) is usually a connection that failed quietly; taken as is, it would empty the
	 * index and the cache, make a check report every blob missing, or make a cleanup wipe the
	 * cache. So the connection is checked (the repository's config must be there) and the folder
	 * listed once more. Empty again, three of the known index files are looked up one by one:
	 * only when they are gone too is the repository taken as empty (another server removed its
	 * last snapshot and cleaned up). Even when that is wrong, nothing on the location is lost:
	 * only this index and the cache are empty until the next load.
	 *
	 * @param list<string> $known
	 * @return list<string>
	 * @throws BackendException when the location does not answer as it should
	 */
	private function listIndex(array $known): array {
		$paths = $this->backend->listFiles('index');
		if ($paths !== [] || $known === []) {
			return $paths;
		}
		if (!$this->backend->exists('config')) {
			throw new BackendException('The location listed no index files and has no repository config: not trusting that listing');
		}
		$paths = $this->backend->listFiles('index');
		if ($paths !== []) {
			return $paths;
		}
		// spread over the list: first, middle and last (another server's cleanup removes packs
		// here and there, not in this order)
		$n = count($known);
		foreach (array_unique([$known[0], $known[intdiv($n, 2)], $known[$n - 1]]) as $packId) {
			if ($this->backend->exists('index/' . $packId)) {
				throw new BackendException('The location listed no index files, while index/' . $packId . ' is there: not trusting that listing');
			}
		}
		return [];
	}

	/**
	 * What of each pack is in use, counting the blobs currently located in it.
	 *
	 * @param array<string, true> $used blob ids
	 * @return array<string, array{total:int, unused:int, unusedBlobs:int}> packId => bytes in all, bytes and blobs not in $used
	 */
	public function usage(array $used): array {
		$packs = [];
		foreach ($this->blobs as $id => $blob) {
			$b = self::unpack($blob);
			$packId = $this->packIds[$b['pack']];
			$packs[$packId] ??= ['total' => 0, 'unused' => 0, 'unusedBlobs' => 0];
			$packs[$packId]['total'] += $b['length'];
			if (!isset($used[$id])) {
				$packs[$packId]['unused'] += $b['length'];
				$packs[$packId]['unusedBlobs']++;
			}
		}
		return $packs;
	}

	/**
	 * The blobs in $used that are currently located in the given packs.
	 *
	 * @param array<string, mixed> $packIds packs as keys
	 * @param array<string, true> $used blob ids
	 * @return array<string, list<string>> packId => blob ids
	 */
	public function usedIn(array $packIds, array $used): array {
		$found = [];
		foreach ($packIds === [] ? [] : $this->blobs as $id => $blob) {
			$packId = $this->packIds[self::unpack($blob)['pack']];
			if (isset($packIds[$packId], $used[$id])) {
				$found[$packId][] = $id;
			}
		}
		return $found;
	}

	/**
	 * The packs that hold blobs in $used, sorted.
	 *
	 * @param array<string, true> $used blob ids
	 * @return list<string>
	 */
	public function packsOf(array $used): array {
		$numbers = [];
		foreach ($used as $id => $_) {
			if (isset($this->blobs[$id])) {
				$numbers[self::unpack($this->blobs[$id])['pack']] = true;
			}
		}
		$packs = array_map(fn (int $n): string => $this->packIds[$n], array_keys($numbers));
		sort($packs, SORT_STRING);
		return $packs;
	}

	/** Forget a pack: delete its index file and cache row. Blobs that now live elsewhere are kept. */
	public function removePack(string $packId): void {
		$this->backend->delete('index/' . $packId);
		$this->cacheRemove([$packId]);
		unset($this->loaded[$packId]);
		if (!isset($this->packNumbers[$packId])) {
			return;
		}
		$number = pack('V', $this->packNumbers[$packId]); // a cleanup does this for each pack it removes
		foreach ($this->blobs as $id => $blob) {
			if (substr($blob, 0, 4) === $number) {
				unset($this->blobs[$id]);
			}
		}
	}

	/** Number of packs that hold blobs of the index. */
	public function packCount(): int {
		$packs = [];
		foreach ($this->blobs as $blob) {
			$packs[self::unpack($blob)['pack']] = true;
		}
		return count($packs);
	}

	/** Bytes of all blobs in the index (encrypted size, i.e. what is stored in packs). */
	public function storedBytes(): int {
		$total = 0;
		foreach ($this->blobs as $blob) {
			$total += self::unpack($blob)['length'];
		}
		return $total;
	}

	public function count(): int {
		return count($this->blobs);
	}
}
