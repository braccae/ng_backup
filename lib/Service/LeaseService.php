<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Service;

use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Shared/exclusive leases with an expiry, stored in ngb_leases.
 *
 * Nextcloud's locks live up to an hour; a PHP process killed while holding one (web cron time
 * limit, OOM, kill -9) would block a location that long. A lease expires on its own unless its
 * holder keeps refreshing it. Nextcloud's lock is only held for the few milliseconds in which a
 * lease is checked and written.
 */
final class LeaseService {
	public const SHARED = 's';
	public const EXCLUSIVE = 'x';

	public function __construct(
		private IDBConnection $db,
		private ILockingProvider $locking,
	) {
	}

	/** An id for acquire() or with(), for a caller that must know it before the lease exists. */
	public static function newId(): string {
		return bin2hex(random_bytes(16));
	}

	/** @return string lease id; throws LockedException when it conflicts with a live lease */
	public function acquire(string $name, string $mode, int $ttl, ?string $id = null): string {
		$guard = 'ng_backup/lease/' . $name;
		$this->locking->acquireLock($guard, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			$now = time();
			$qb = $this->db->getQueryBuilder();
			$qb->delete('ngb_leases')
				->where($qb->expr()->eq('name', $qb->createNamedParameter($name)))
				->andWhere($qb->expr()->lt('expires_at', $qb->createNamedParameter($now)));
			$qb->executeStatement();

			$qb = $this->db->getQueryBuilder();
			$qb->select('mode')->from('ngb_leases')->where($qb->expr()->eq('name', $qb->createNamedParameter($name)));
			$modes = $qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN);
			if ($modes !== [] && ($mode === self::EXCLUSIVE || in_array(self::EXCLUSIVE, $modes, true))) {
				throw new LockedException($name);
			}
			$id ??= self::newId();
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ngb_leases')->values([
				'id' => $qb->createNamedParameter($id),
				'name' => $qb->createNamedParameter($name),
				'mode' => $qb->createNamedParameter($mode),
				'expires_at' => $qb->createNamedParameter($now + $ttl),
			]);
			$qb->executeStatement();
			return $id;
		} finally {
			$this->locking->releaseLock($guard, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** Extend a lease while its holder is still working. */
	public function refresh(string $id, int $ttl): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ngb_leases')->set('expires_at', $qb->createNamedParameter(time() + $ttl))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		$qb->executeStatement();
	}

	public function release(string $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ngb_leases')->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		$qb->executeStatement();
	}

	/** Release a lease from a shutdown function, after an error that ended the process (memory, time limit). */
	public function releaseAfterFatalError(string $id): void {
		@ini_set('memory_limit', (string)(memory_get_usage(true) + (64 << 20)));
		while ($this->db->inTransaction()) {
			$this->db->rollBack(); // or the release would go with it
		}
		$this->release($id);
	}

	/** Remove the shared leases on $name, for a caller that knows their holders were stopped. */
	public function dropShared(string $name): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ngb_leases')
			->where($qb->expr()->eq('name', $qb->createNamedParameter($name)))
			->andWhere($qb->expr()->eq('mode', $qb->createNamedParameter(self::SHARED)));
		$qb->executeStatement();
	}

	/** Wraps $refresh so calling it often (per file, per row batch) only touches the database every $seconds. */
	public static function throttled(callable $refresh, int $seconds = 60): \Closure {
		$last = time();
		return static function () use ($refresh, $seconds, &$last): void {
			if (time() - $last >= $seconds) {
				$refresh();
				$last = time();
			}
		};
	}

	/** Run $fn($refresh) under a lease; $refresh() can be called during long work. */
	public function with(string $name, string $mode, int $ttl, callable $fn, ?string $id = null): mixed {
		$id = $this->acquire($name, $mode, $ttl, $id);
		try {
			$result = $fn(fn () => $this->refresh($id, $ttl));
		} catch (\Throwable $e) {
			try {
				$this->release($id);
			} catch (\Throwable) {
				// the error of the work itself is the one to report; the lease expires
			}
			throw $e;
		}
		$this->release($id);
		return $result;
	}
}
