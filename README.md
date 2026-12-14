# NG Backup

Encrypted, incremental backups of Nextcloud (database, configuration and data) with restore
from the web interface. Works without shell access: no external programs, no extra PHP
extensions beyond sodium for ng_backup itself. Runs on Nextcloud All-in-One, regular
installations and hosted Nextcloud. (Choosing SMB as a storage backend is the one exception:
see "Storage backend experiences" below — that requirement comes from files_external, not from
ng_backup, and applies to any Nextcloud app that writes to an SMB share.)

**Status: 1.3.0, stable.** Disaster recovery has been tested on real installations (see "Tested
disaster recoveries" below). See "Known limitations" below and
`docs/HOWTO.md` for a step-by-step guide from setup to a tested restore. Server lost? See
`docs/DISASTER-RECOVERY.md`.

If you like NG Backup, don't forget to give the app a star in the
[app store](https://apps.nextcloud.com/apps/ng_backup) and this repository a star on GitHub!

License: AGPL-3.0-or-later. Developed and sponsored by [Ensembia](https://www.ensembia.com).
NG Backup stays free and open source, with no paid-only features: everyone has the same app. Support is
optional. Ensembia offers support contracts and
paid help without a contract, for example to restore a backup after a crash:
[support plans and prices](https://www.ensembia.com/en/ng-backup/).

## How it works

- Backups go to a **location**: S3 (and S3-compatible storage), SFTP, WebDAV, FTP, Swift or a
  local path. NG Backup uses the connection code of Nextcloud's External storage app, but never
  mounts the location: it is only connected while a backup or restore runs, and it never
  appears in Files, for anyone.
- Data is cut into blocks, deduplicated, compressed and encrypted (XChaCha20-Poly1305) before it
  leaves the server, and streamed straight to the location: no local copy, no double disk space.
  Unchanged files are not read again; only new data is uploaded.
- The database is dumped through Nextcloud's own connection, inside one consistent transaction.
- A backup runs in short steps from Nextcloud's background jobs, and every step saves where it
  got to. A restart of the server or the containers does not lose the run: it continues at the
  next background job run. Tested on a production Nextcloud AIO instance: a 1 TB full backup over
  SMB carried on through the nightly AIO update, which restarts every container.
- Restores go through Nextcloud, so overwritten files keep their old content as a version and
  removed files go to the trash.
- A restore point can be checked from the web interface: **Verify** (is all its data on the
  location) and **Verify deep** (also download and decrypt all of it), and once a week per location
  if you turn it on. Monitoring tools can read the state of the backups from a read-only address
  with a key of its own, off until you create the key.

## Requirements

- **Background jobs on system cron.** NG Backup runs backups in steps from Nextcloud's
  background job, so a backup only moves forward when that job runs. Choosing "Cron" under
  **Administration settings → Basic settings → Background jobs** is not enough on its own: it
  tells Nextcloud that the system will call it, so you also need a cron line that does. Without
  it scheduled backups do not run; the admin page and `occ backup:status` warn about it, and a
  backup started with "Back up now" only moves on while the NG Backup page stays open.
  `occ backup:run` in a terminal works without cron (it runs in the foreground).
  - Regular server: `crontab -u www-data -e` and add
    `*/5 * * * * php -f /var/www/nextcloud/cron.php` (your Nextcloud path).
  - Docker (the official `nextcloud` image): on the host, `crontab -e` as root and add
    `*/5 * * * * docker exec -u www-data <container> php -f /var/www/html/cron.php`, or add a
    service with the same image and `entrypoint: /cron.sh` to your `docker-compose.yml`.
  - Nextcloud All-in-One already runs cron.

  After a few minutes, the Background jobs section shows that the last job ran just now. See the
  [Nextcloud documentation on background jobs](https://docs.nextcloud.com/server/latest/admin_manual/configuration_server/background_jobs_configuration.html).
- A storage location: S3 or compatible, SFTP, WebDAV, SMB (needs the PHP `smbclient` extension,
  see below), FTP or a local path.

## Recommended settings

- **Keep file versions long enough.** NG Backup backs up the older versions of files
  (`files_versions`) as Nextcloud keeps them, so a restore point holds no versions that Nextcloud
  had already removed. With `versions_retention_obligation` set to `auto, 30`, for example, every
  version older than 30 days is gone. We recommend `auto, 90`: recent
  versions are thinned out as usual (one per hour, then one per day, then one per week) and
  versions are removed after 90 days. There is no setting for this in the web interface; set it
  with
  `occ config:system:set versions_retention_obligation --value="auto, 90"`.
  `90, 90` keeps every version for 90 days without thinning, at the cost of more space. In every
  mode Nextcloud removes versions earlier when a user runs out of space. See the
  [Nextcloud documentation on file versioning](https://docs.nextcloud.com/server/latest/admin_manual/configuration_files/file_versioning.html).

## Quick start

```
occ backup:key:init --label="Safe"                 # first passphrase, deletion delay (default 7 days)
occ backup:key:slot:add --label="CTO"              # optional second and third passphrase
occ backup:key:slot:add --label="Head of IT"
occ backup:key:kit --output=/var/tmp/ng_backup-kit.json
occ backup:key:confirm
occ backup:target:add offsite amazons3 -a amazons3::accesskey -o bucket=... -o key=... -o secret=...
occ backup:run
```

Or use **Administration settings → NG Backup**.

## The backup key, passphrases and the recovery kit

All backups of an installation are encrypted with one master key.

- The **server** keeps the master key, encrypted with the instance secret, so scheduled backups
  and restores work without anyone typing a passphrase. Any administrator can restore from the
  web interface. Consequence: whoever fully controls the server can read the backups; whoever
  only gets hold of the backup location cannot, as long as the passphrases are strong (see below).
- The **location holds the key too**, by design (like restic and Borg in repokey mode): its
  `config` file contains the master key, encrypted separately with each passphrase (Argon2id),
  the same as in the recovery kit. Without a passphrase it is of no use, but whoever can read the
  location can try passphrases offline. **Your passphrase is therefore the actual key**: it must
  be at least 16 characters; five or more random words are a good choice.
- The **recovery kit** is your own copy of that encrypted key. Still keep it off the server and
  off the location: an attacker who gets write access to the location can damage or delete its
  `config` file on purpose, and without the kit that makes every backup there unreadable.
- For a **restore on a new server** (disaster recovery) **one passphrase** is enough: the new
  server takes the key from the location. With the **recovery kit** you can restore even when the
  location's `config` file is damaged or gone.
- Planned: an option to not store the key on the location at all. Then the kit is the only copy,
  and losing it means losing every backup; that option will come with an explicit warning.
- Up to **three passphrases** ("slots") can open the key, so one person leaving or dying does not
  lock the company out. A suggested setup:

  | Slot | Kept by |
  |---|---|
  | 1 | in the safe (sealed envelope) |
  | 2 | the CTO |
  | 3 | the head of IT |

  Every holder keeps a copy of the same recovery kit and only knows their own passphrase. Using
  a single slot is possible, but then that one passphrase is a single point of failure.
- When a holder leaves, give their slot a new passphrase (`occ backup:key:slot:replace`), download
  the new kit and confirm it. Note: an old kit together with the old passphrase still opens the
  same master key; to revoke it completely, start new locations with a new key. Until revoking
  a holder is there (planned for 2.0.0), also change the password or keys of each location (and
  enter them with `occ backup:target:edit`): an old kit is of no use without access to the
  location (but a copy of the location that person already made stays readable with it).
- Downloading the kit, and every change to the slots, requires the administrator's password, is
  written to the audit log and is announced to all administrators.

## Protection against ransomware and a compromised server

A backup is only useful if an attacker cannot destroy it. An attacker with administrator access
to Nextcloud could try to remove old restore points so that only infected data remains.
NG Backup makes this hard and visible, but **software alone can never guarantee it**: the
location must refuse deletions itself.

What NG Backup does:

- **Deletion delay.** Removed restore points first go to a trash on the location and are only
  deleted after the delay chosen at installation (default 7 days, cannot be changed afterwards).
  Within that time any administrator can bring them back (`occ backup:trash:restore`, or in the
  web interface).
- **Notifications to all administrators** when restore points are removed, the retention is
  changed, append-only is turned off, a location is removed or the recovery kit is downloaded,
  and an entry in the audit log (admin_audit).
- **Append-only locations** (`occ backup:target:append-only NAME on`): NG Backup never deletes
  anything there; old data is cleaned up by the location's own lifecycle rules.
- Removing a location in NG Backup only removes the connection. The backups on the location are
  not touched and nothing keeps cleaning up in the background.

What you should do on the location (strongly recommended):

- **S3: enable Object Lock** on the bucket, in **compliance mode**, with a default retention of
  for example **90 days**, plus versioning. Then nobody, not even with the server's credentials,
  can delete or overwrite backups younger than 90 days. Combine with an append-only location in
  NG Backup and a lifecycle rule that removes old versions after the lock expires.
  With Object Lock, a deletion by NG Backup (or by an attacker through it) only adds a *delete
  marker*: the locked data stays and can be brought back from the bucket's object versions until
  the lock expires. Tested with an S3-compatible server; still to be verified on AWS itself, which
  requires a checksum on uploads to locked buckets.
- Use **credentials without delete rights** for the backup location where the storage supports it.
- **SFTP / storage boxes:** enable the provider's own snapshots (e.g. daily, kept 30-90 days) and
  give the backup user access to its own folder only, without a shell.
- **SFTP: pin the server's host key.** See below.
- Keep at least one location **off-site**, on a different network than the Nextcloud server.

### SFTP host keys

Nextcloud's SFTP connection (the External storage app) only checks a server's host key against
a list in the logged-in user's own folder, which it never creates. Scheduled backups, `occ` and
cron run without a logged-in user, so they accept **any** server that answers under the host name
(nextcloud/server#14108). With key authentication a server in the middle gets no usable secret;
with password authentication it gets the password. The repository is encrypted and authenticated
either way, but such a server can still accept or withhold backups.

NG Backup closes this gap from 1.1.1 on: an SFTP location can hold the SHA-256 fingerprints of its
server's host keys.

- **Pinned:** the key is checked in every context (web, `occ`, cron) **before** the password is sent
  or the key signs in. Another key stops the backup with an error that names the expected and the
  received fingerprint, and the administrators get the usual failed-backup notification.
- **Not pinned:** nothing changes; the location shows "host key not pinned" on the admin page and
  in `occ backup:status`. Nothing is pinned automatically.
- **Pinning:** when you add an SFTP location, NG Backup shows the server's host keys and asks
  whether to pin them; **compare them with what your provider publishes**. Later: test the location
  on the admin page, or
  `occ backup:target:host-key <location> --pin`. On the command line also
  `occ backup:target:add ... --host-key-fingerprint=SHA256:...`, repeatable; `ssh-keyscan` output
  works too.
- **All** of the server's keys are pinned, not only the one the current connection uses: which key
  type a connection gets depends on the Nextcloud version (Nextcloud 32 to 34 use the RSA key,
  Nextcloud 35 the Ed25519 key of the same Storage Box), so one key alone would break the location
  at the next upgrade.
- **Changing or removing pinned keys** (a provider that really changed its keys, or to let a backup
  through for now) notifies all administrators, so someone can check that it was expected.
  Pinning keys on a location without them only goes to the audit log.

## Restore

- **Files and folders** of a user: in the web interface or `occ backup:restore`, into a new folder
  ("Restored <date>"), merged into the original place, or replacing it. Several files and folders
  of one folder can be ticked and restored in one go. With server-side
  encryption (master key, the default) the files come back readable from 1.1.1 on; see Known
  limitations for per-user keys.
- **Deleted files and older versions** of a user: in the web interface or `occ backup:restore`, into
  a new folder in the user's files.
- **Team folders**: their files, in the web interface or `occ backup:restore`, in the same three
  modes. Their deleted files and older versions into a new folder in the Team folder.
- **Raw restore** of any path (for example `config/`) to a local directory: `occ backup:restore ... --to-directory=DIR`.
- **Whole server** (disaster recovery onto a fresh installation): `occ backup:restore:full`, see
  [docs/DISASTER-RECOVERY.md](docs/DISASTER-RECOVERY.md). It runs in maintenance mode, so that
  nobody and no background job writes into the instance while it is being replaced.
- **The running server back to a restore point** (after a failed upgrade, ransomware or a large
  mistake): `occ backup:restore:full --in-place`. First a pinned safety backup, so it can be undone;
  files that are already right are not downloaded again; files made since are moved aside, not
  deleted (changed files are overwritten: their newer content is in the safety backup). See the
  how-to, section 9.
- **Only the database**, or some rows of some tables (for example after an update that failed):
  `occ backup:restore:db`, to CSV files or back into the running instance. See the how-to.
- **One user** (account, settings, files, calendars, contacts via user_migration): `occ backup:user:backup` and
  `occ backup:user:restore`, replacing the account or restoring it as `<uid>-bak`. See the how-to.

**Without shell access** (a hosted Nextcloud where you cannot run `occ`): files and folders can be
restored in the web interface. Restoring a whole user or the whole server needs `occ`, so on such
hosting it is something your provider (or whoever has shell access) runs. Restoring the whole server
from the web interface is on the roadmap.

## Tested disaster recoveries

Full restores onto a fresh server, following only [the guide](docs/DISASTER-RECOVERY.md):

| Backup | Location | Database | Result |
|---|---|---|---|
| Production, about 1 TB, 150,000 files (Nextcloud All-in-One) | Hetzner Storage Box (SFTP), Germany → Canada | PostgreSQL → PostgreSQL | 150,622 files restored in about 25 h (13-14 MiB/s), sample identical |
| The same, 1.0.2 | Hetzner Storage Box (SMB), Germany → Canada | PostgreSQL → PostgreSQL | 150,755 files restored in about 29 h (7-13 MiB/s), going on after a lost connection; sample identical, empty folders not restored ([#27](https://github.com/dillardblom/ng_backup/issues/27)) |
| 1.0.3, small simulations of 2 GB: as planned, with the restore killed halfway, and with a disk that runs full | Local SFTP server | PostgreSQL → PostgreSQL and MariaDB | all 3,101 user files and all empty folders identical; users, a share and a calendar back |
| 1.1.0, the same three simulations | Local SFTP server | PostgreSQL → PostgreSQL and MariaDB | all 3,101 user files identical in content, size and time, all empty folders back; users, a share and a calendar back |
| 138 GB simulation: 20 users, calendars, contacts, mail, shares, team folders with an ACL, versions, trash | OVH S3, Warsaw → Canada | MariaDB → PostgreSQL | all 15,772 files and every database count identical |
| The same | OVH S3 | MariaDB → MariaDB | all 15,772 files and every database count identical |
| The same | Hetzner Storage Box (SMB), Germany → Canada | MariaDB → SQLite | all 15,772 files and every database count identical (27.6 h, about 1.5 MB/s) |
| 51 GB test instance | OVH S3 | PostgreSQL → PostgreSQL | 23,519/23,519 checksums identical |

The integration tests restore across every pair of PostgreSQL, MariaDB and SQLite.

## Storage backend experiences

Notes from actually running a backend, beyond what's in files_external's own documentation.
Contributions welcome via PR — add what you ran into with your own provider.

- **Hetzner Storage Box, sub-account:** the SFTP backend's `root` option must be `home`, not `/`.
  A sub-account's SFTP login lands in `/home` (confirmed via `pwd()` after login); writing to the
  literal chroot root (`/`) fails with a generic `NET_SFTP_STATUS_FAILURE` from the SFTP server,
  while the same write under `home` (or a path below it) succeeds. This affects any backend option
  form that lets you set a path relative to the account's root, not just ng_backup. Not yet
  verified whether this also applies to a Hetzner Storage Box **main** account (only tested with a
  sub-account so far) — if you've tried a main account, please say so in a PR.

- **Hetzner Storage Box over WebDAV and SMB (sub-accounts, 2026-10-07):** both work end to end
  (backup, incremental run, restore of a folder, verify), tested from outside the Hetzner network
  with about 66 MiB of data. In the Hetzner Console, enable WebDAV or SMB support for the
  sub-account, and "External reachability" when your server is not in the Hetzner network.
  WebDAV: host `https://uXXXXX-subN.your-storagebox.de`, and the `root`
  must be a folder that already exists (or empty): WebDAV does not create missing parent folders,
  so a root that doesn't exist yet fails `backup:target:add` with `Sabre\HTTP\ClientHttpException:
  Conflict`. SMB: share = the sub-account name, port 445 must be reachable from your server (it was
  from a home connection here, but some providers block it), and the `smbclient` PECL extension is
  required (see the SMB entry below). Both have a noticeable fixed cost per run: an incremental run
  that uploads nothing took about 20 s over WebDAV and 50 s over SMB. Over WebDAV, Nextcloud gives
  every request at most 30 s by default, also an upload of a whole 32 MiB pack: on an upload
  slower than about 9 Mbit/s a backup fails with `cURL error 28: Operation timed out`. Raise the
  limit with `occ config:system:set davstorage.request_timeout --value=600 --type=integer`.

- **FTP, server-dependent absolute-path handling:** files_external's FTP backend always builds
  absolute paths (e.g. `MKD /repo`) for the configured root, never relative ones. `atmoz/sftp`-style
  `vsftpd` test servers (chrooted) can reject that with a generic "create directory operation
  failed", even though a plain `ftp_mkdir()` with a *relative* path on the same server succeeds;
  `pure-ftpd` accepts the absolute form fine. If a working FTP server rejects ng_backup's writes,
  try a different FTP server implementation before assuming the backend itself is broken.

- **SMB/CIFS *lists* as available with just the `smbclient` CLI binary, but does not actually
  work for ng_backup without the `smbclient` PECL extension too.** files_external falls back to a
  shell-wrapped `smbclient` process when the native extension is missing, which registers the
  backend in `occ backup:target:backends` fine, but that fallback's stream cannot seek. ng_backup
  reads blobs back by byte range while backing up, so even the very first (small) backup fails
  with `Seek failed in packs/...`. Install the extension (`libsmbclient-dev` + `pecl install
  smbclient` + `docker-php-ext-enable smbclient` on Debian-based images), not just the CLI tool —
  the backend being listed is not proof it will work here. Once the extension is present it works
  the same as any other backend; no ng_backup-specific config beyond host/share/user/password.

- **Backups over a long distance (high latency):** on Linux, the default TCP congestion control
  (cubic) slows a single connection down a lot on a long line with some packet loss. From Canada to
  an S3 bucket in Warsaw (114 ms), one upload went from 2.4 to 7.5 MiB/s after switching the
  server (or the VM/container host where TCP ends) to BBR:
  `sysctl -w net.core.default_qdisc=fq net.ipv4.tcp_congestion_control=bbr`
  (`modprobe tcp_bbr` first; make it permanent in `/etc/sysctl.d/`).
  A full restore over SFTP reads the packs ahead on a second connection, with many requests in
  flight. A server that handles parallel reads well (not a Hetzner Storage Box, which gets slower)
  can be read on more connections: `occ config:app:set ng_backup restore_sftp_connections
  --value=4` (at most 8; the server must allow that many plus one at once for the user).

- **OVH Object Storage (S3, Warsaw, 2026-10):** works with the `amazons3` backend (path style,
  region `waw`). A full backup of 1 TB from Germany ran at about 7 MiB/s, from Canada about
  6 MiB/s with BBR; a check of a 1 TB backup took 3.5 minutes (index files are fetched 16 at a
  time); a restore of 138 GB from Warsaw to Canada took about 6 hours. Turn on versioning and
  Object Lock on the bucket (see above); OVH charges no egress.

- **Hetzner Storage Box over SFTP, full restore:** about 13-14 MiB/s from Germany to Canada
  (122 ms) with the read-ahead of 1.0.0-rc.4; without it about 2.8 MiB/s. A Storage Box gets
  slower with several connections reading at once (4-6 MiB/s for 2-4 connections, it reads from
  disks), so one extra connection is the default. A Storage Box drops an SFTP connection that
  stayed quiet for a while without telling the client; NG Backup checks and replaces it.

- **SMB speed:** on a local network (Samba, no delay) a backup ran at about 25 MB/s and a
  restore at about 28 MiB/s. Over a long line SMB waits for an answer to each request: from
  Canada to a Storage Box in Germany (130 ms) about 2.6 MiB/s for a backup and 1.6 MiB/s for a
  restore, and connecting a location with an existing backup reads its index at about one file a
  second (measured 2026-10-21, with 1.0.0). Since then reads go 8 MiB at a time (1.0.2: a full
  restore from that Storage Box ran at 7-13 MiB/s), index files are read in fewer round trips, and
  since 1.3.0 a backup writes 8 MiB at a time: with a 130 ms delay a test backup of 256 MiB took 66 s
  instead of 120 s. SMB is still meant for a local network; for a location far away, SFTP or S3 is
  faster, as they can have several requests in flight at once. When
  `pecl install smbclient` fails (pecl.php.net was unreachable for hours on 2026-10-21), the
  extension builds from its source: `libsmbclient-php` on GitHub, `phpize && ./configure && make
  && make install`, then `docker-php-ext-enable smbclient`.

- **NFS is not a files_external backend at all.** Mount the NFS export on the server yourself
  (e.g. via `/etc/fstab` or a systemd `.mount` unit) and point ng_backup's `local` backend at the
  mount point; ng_backup never mounts or unmounts anything on its own, so an NFS mount dropping
  mid-run behaves like any other local-path failure (the run resumes). PHP has no NFS client of
  its own, so NFS can't be driven from PHP directly.

## Roadmap

What is planned, without dates. Ideas and votes are welcome in the
[issues](https://github.com/dillardblom/ng_backup/issues); if something you need is listed here,
a 👍 on its issue helps decide what comes first.

**1.4.0**
- Users restoring their own files from the Files app, if the administrator turns it on (off by
  default). Users can only read the backups, never change or remove them.
- Folders mounted through the External storage app (SFTP, SMB, WebDAV, S3, local or NFS), optional
  per mount, and primary object storage (see Known limitations).
- Faster backups and restores over a long line, and faster restores from SFTP: several requests or
  connections at a time, reading and uploading at the same time.

**1.5.0**
- The running server back to a restore point from the web interface, in a restore mode of its own
  instead of maintenance mode (for hosted Nextcloud without shell access).
- Folders of your own to leave out of the backup (for example a temporary work folder in the data
  directory), next to the ones NG Backup always leaves out.
- Exporting each user automatically on the regular schedule, next to the export on request.

**2.0.0**
- **Revoking a holder who leaves**, without a new key for all data:
  - A choice per installation: one passphrase opens the backups, as now (fits a small installation
    with one administrator), or the recovery key is split in parts and two or more of them are
    needed (safer, but a disaster recovery then needs two people). When a holder leaves, new parts
    are handed out for the same key and the old part no longer works.
  - Re-encrypting the backups in the background, for when someone has seen the key itself (after a
    disaster recovery, or with root access to the server).

  Until then, an old recovery kit with the old passphrase still opens the backups, also after
  `occ backup:key:slot:replace`; also change the location's password or keys (see "The backup key,
  passphrases and the recovery kit").
- An option not to keep the backup key on the location (the recovery kit is then the only copy).

**Later**
- Less memory on very large instances (well over 1 TB, millions of files).
- Location passwords from a file or an environment variable instead of the command line.
- Detecting a location that was rolled back to an older state, also on a fresh server.
- Stopping two servers from writing to the same location, instead of only warning against it.
- Smaller items: removing packs without an index, temporary restore files no longer in the user's
  trash, and apps from outside the app store (`custom_apps`) in the backup.

## Known limitations

On the backlog; know them before you rely on NG Backup:

- **Empty folders only come back from backups made with 1.0.3 or newer.** Older restore points do
  not contain them.
- **Folders with files in them only get their original modification time back from backups made with
  1.1.0 or newer.** From older restore points they show the time of the restore; the files keep theirs.
  A restore through Nextcloud into a folder that is already there leaves that folder's time alone.
- **Only the data directory is backed up.** Object storage as primary storage (`objectstore` in
  `config.php`) is not supported: a backup refuses to start there. Folders mounted through the
  External storage app are not in the data directory and are **not included**, without a warning.
  Back them up separately. On the roadmap: reading files through Nextcloud's storage layer, which
  covers both, with external mounts optional per mount.
- **Very large instances** (well over 1 TB, millions of files): the blob index, the list of
  blobs in use during a cleanup, and per-user export manifests are held in memory, so memory use
  grows with the number of stored blocks (a backup with 400,000 blocks fits in 160 MB). Reports from
  such instances are very welcome. Browsing a very large restore point in the web interface reads
  the whole file list again for each large folder that is opened for the first time.
- **One location, one server.** Never let two Nextcloud servers write to the same location (for
  example a disaster recovery test server pointed at the production location): they can break each
  other's catalog, and the location is then refused as possibly tampered with. Test a disaster
  recovery against a copy of the location, or only read from it.
- **Removing a passphrase slot does not revoke access.** The master key stays the same, so someone
  with an old recovery kit and that slot's passphrase can still decrypt the location if they can
  read it. Key rotation is not available yet.
- **Rollback before a disaster recovery is not detected.** A fresh server has no record of the
  newest catalog generation, so a location rolled back to an older state looks valid there.
- Location passwords passed with `-o password=...` are visible in the process list and shell
  history while the command runs.
- **SFTP private keys:** the External storage app only accepts RSA private keys, and none with a
  passphrase (it loads the key with Nextcloud's own secret or none). For an unattended backup the
  passphrase would have to be on the same server anyway. This is about the key NG Backup signs in
  with, not about the server's host keys, which can be of any type.
- **Server-side encryption with per-user keys** (no master key): single files and folders cannot
  be restored into a running instance, because those keys only open in the user's own session.
  The restore stops with a message; restore the whole server, or the files raw with
  `occ backup:restore ... -d` and put them back by hand. Even with master key encryption (the
  default), encrypted files only go back into the user's own files, not into a share or another
  storage.
- **SFTP host keys are only checked when pinned** (see "SFTP host keys"). Changing the host of a
  pinned location means removing the pins first, or the new server is refused.
- Temporary files of a restore into a user's files end up in that user's trash.
- **Restoring a whole user or the whole server needs `occ`** (shell access); see "Without shell
  access" above.
- **`--install-apps` depends on the app store.** Nextcloud downloads the whole app list (about
  38 MB) and gives up after 120 seconds; on a slow day apps are not installed. The restore then
  lists them: install them afterwards with `occ app:install`, their data is restored already.
- A pack whose index upload failed stays on the location until removed by hand.

## Commands

| Command | Purpose |
|---|---|
| `backup:key:init`, `backup:key:kit`, `backup:key:confirm` | create the key, recovery kit, confirmation |
| `backup:key:slots`, `backup:key:slot:add/replace/remove` | passphrase slots |
| `backup:target:backends/add/edit/list/remove/append-only` | backup locations |
| `backup:target:host-key` | SFTP: show, pin, change or remove the server's host keys |
| `backup:target:schedule` | when a location is backed up: off, daily, or every N hours |
| `backup:run`, `backup:status`, `backup:list` | back up, status (runs of the last 7 days; `--all` for all), restore points |
| `backup:cancel <run>` | stop a running backup |
| `backup:browse`, `backup:restore` | browse and restore |
| `backup:retention`, `backup:prune`, `backup:trash`, `backup:trash:restore` | retention, cleanup, trash |
| `backup:pin`, `backup:note` | keep a restore point, a note you can change later |
| `backup:pause-jobs` | whether heavy background jobs of other apps pause during a backup |
| `backup:verify` | checksum audit of a restore point (`--deep` downloads and decrypts everything) |
| `backup:restore:full` | whole-server restore onto a fresh installation (after `backup:key:import`), or with `--in-place` this running installation back to a restore point |
| `backup:restore:db` | only the database: list its tables, write them to CSV, or put rows of some tables back |
| `backup:key:import` | import a recovery kit on a fresh installation |
| `backup:user:backup`, `backup:user:list`, `backup:user:restore` | one user via user_migration (asks before installing it); list the exports |
