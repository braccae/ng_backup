<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Service;

use OCP\Files\Config\IUserMountCache;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;

/**
 * Team folders (the groupfolders app, formerly Group folders), for restoring into
 * them through the Files API (#32).
 *
 * The app has no public API, and mounts a Team folder only inside the files of its members. So:
 * the folder's mount point and root come from its table (group_folders, the same columns in
 * Nextcloud 32 to 35), and the restore writes through the files of a member who can write in it,
 * found through Nextcloud's mount cache. Versions and trash then work as for user files.
 *
 * On disk a Team folder is data/__groupfolders/<id>, or data/__groupfolders/<id>/files with the
 * option "separate storage" (its trash and versions are then next to "files"; without it they are
 * in data/__groupfolders/trash/<id> and data/__groupfolders/versions/<id>). The app has made every
 * new Team folder with separate storage since version 20.1.
 *
 * @psalm-suppress MissingDependency IRootFolder extends a private interface (as in RestoreService)
 */
final class TeamFolders {
	/** @var array<int, array{mountPoint:string, rootId:int, separate:bool}|null> */
	private array $known = [];

	public function __construct(
		private IDBConnection $db,
		private IUserMountCache $mounts,
		private IRootFolder $root,
	) {
	}

	/** @return array{mountPoint:string, rootId:int, separate:bool}|null null: no such Team folder here */
	public function find(int $id): ?array {
		if (array_key_exists($id, $this->known)) {
			return $this->known[$id];
		}
		$found = null;
		try {
			if ($this->db->tableExists('group_folders')) {
				$qb = $this->db->getQueryBuilder();
				// '*': the options column (separate storage) is missing in older versions of the app
				$qb->select('*')->from('group_folders')
					->where($qb->expr()->eq('folder_id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
				$result = $qb->executeQuery();
				$row = $result->fetch();
				$result->closeCursor();
				if (is_array($row) && ($row['root_id'] ?? null) !== null) {
					$options = json_decode((string)($row['options'] ?? ''), true);
					$found = ['mountPoint' => (string)$row['mount_point'], 'rootId' => (int)$row['root_id'],
						'separate' => is_array($options) && ($options['separate-storage'] ?? false) === true];
				}
			}
		} catch (\Throwable) {
			$found = null; // an older or newer app with other columns: not offered
		}
		return $this->known[$id] = $found;
	}

	/** Where the files of Team folder $id are in a restore point ("data/__groupfolders/<id>[/files]"), or null. */
	public function sourceRoot(int $id): ?string {
		$folder = $this->find($id);
		return $folder === null ? null : 'data/__groupfolders/' . $id . ($folder['separate'] ? '/files' : '');
	}

	/**
	 * Where the deleted files ("trash") or older versions ("versions") of Team folder $id are in a
	 * restore point: next to its files with separate storage, else in data/__groupfolders/<part>/<id>.
	 *
	 * @param 'trash'|'versions' $part
	 */
	public function historyRoot(int $id, string $part): ?string {
		$folder = $this->find($id);
		if ($folder === null) {
			return null;
		}
		return $folder['separate'] ? "data/__groupfolders/$id/$part" : "data/__groupfolders/$part/$id";
	}

	/**
	 * The Team folder, seen through the files of a member who may create, change and delete files in it:
	 * $preferUid first (the administrator who started the restore), then the others.
	 *
	 * @return array{0: Folder, 1: string} the folder and the member's user id
	 */
	public function writableFolder(int $id, ?string $preferUid): array {
		$folder = $this->find($id) ?? throw new \RuntimeException("There is no Team folder $id on this server (any more): restore it into a directory with occ backup:restore --to-directory");
		$uids = [];
		foreach ($this->mounts->getMountsForRootId($folder['rootId']) as $mount) {
			$uids[$mount->getUser()->getUID()] = true;
		}
		$uids = array_map('strval', array_keys($uids)); // a user id like "1001" is an integer key
		usort($uids, static fn (string $a, string $b): int => ($b === $preferUid) <=> ($a === $preferUid));
		foreach ($uids as $uid) {
			try {
				foreach ($this->root->getUserFolder($uid)->getById($folder['rootId']) as $node) {
					// Delete too: a restore removes its temporary files, and replace the extra ones. Asked
					// from the storage, as the mount point itself can never be deleted.
					if ($node instanceof Folder && $node->isCreatable() && $node->isUpdateable()
						&& $node->getStorage()->isDeletable($node->getInternalPath())) {
						return [$node, $uid];
					}
				}
			} catch (\Throwable) {
				// a user that cannot be set up (disabled, removed): the next one
			}
		}
		throw new \RuntimeException(sprintf('NG Backup writes into Team folder "%s" through the files of a member who can change and delete files in it, and found none who has used Nextcloud since. Ask a member with write and delete access to log in once and restore again, or restore it into a directory with occ backup:restore --to-directory.', $folder['mountPoint']));
	}
}
