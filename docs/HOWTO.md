# NG Backup how-to

Step by step: from first install to a tested restore. All commands run as the web user
(`sudo -u www-data php occ ...`, or `docker exec -u www-data <container> php occ ...` in
All-in-One and Docker setups). Replace names in `<angle brackets>` with your own.

## 1. Create the key and the recovery kit

```
occ backup:key:init --label="Main" --delete-delay-days=7
occ backup:key:kit --output=/var/tmp/ng_backup-kit.json
occ backup:key:confirm -u <your-admin-uid> --code=<code shown> --confirm="Yes, I confirm"
```

- The passphrase protects the backup: the location stores the key encrypted with it, so whoever
  can read the location can try to guess it. Use at least 16 characters (five or more random
  words work well) and keep it somewhere other than this server.
- Optional: extra passphrases for other people with `occ backup:key:slot:add --label="..."`.
  Any one passphrase is enough to restore. Removing a slot later does not revoke access for someone
  who kept an old kit and that passphrase (see "Known limitations" in the README). When someone
  who had a passphrase leaves, also change the password or keys of each location and enter them
  with `occ backup:target:edit <location> -o password=...`: an old kit is of no use without access
  to the location (but a copy of the location that person already made stays readable with it).
  Revoking a holder without changing the key for all data is planned for 2.0.0.
- The recovery kit (`/var/tmp/ng_backup-kit.json` above) is also required for disaster recovery. The web
  user writes it there; then move it off the server as root, next to the passphrase, and delete the
  copy in `/var/tmp`. The location holds the same encrypted key, but keep the kit anyway: if
  someone damages or deletes the key on the location, the kit is the only way back in.

## 2. Add a backup location

NG Backup uses Nextcloud's External storage backends. Check what your server supports first:

```
occ backup:target:backends
```

Examples:

```
occ backup:target:add offsite amazons3 -a amazons3::accesskey -o bucket=<bucket> -o key=<key> -o secret=<secret>
occ backup:target:add nas sftp -a password::password -o host=<host> -o user=<user> -o password=<pw> -o root=home
occ backup:target:add local local -a null::null -o datadir=/mnt/backup
```

- **SFTP on a Hetzner Storage Box sub-account:** use `-o root=home`, not `/` (see README).
- **FTP:** use a server that accepts absolute paths (for example `pure-ftpd`).
- **SMB:** requires the native `smbclient` PHP extension. The CLI binary alone is not enough (see README).
  `backup:target:add` refuses SMB when the extension is missing.
- **NFS:** not a backend of its own. Mount the export on the server and use the `local` backend
  with the mount point as `datadir`.
- **Uploads at once (S3):** a backup to S3 has 2 uploads in flight by default, which helps over a
  long line or a slow connection. Set 1 to 4 (each upload holds a pack of 32 MB in memory) in the
  web interface (**Edit** next to the location) or with `occ backup:target:uploads offsite 4`.
  Other types of location upload one at a time.

Verify the location before relying on it:

```
occ backup:target:list
occ backup:status
```

A backup that hangs or takes far too long can be stopped. `backup:status` shows the run number;
the command waits until the step in progress is finished, then the process working on the run
stops, and the next cleanup removes what it stored:

```
occ backup:cancel 7
```

Changed password, new host name, or moved the repository? Edit the location instead of adding a
new one, so its history stays (in the web interface: **Edit** next to the location). The new
settings must lead to the same repository; options you do not pass keep their value:

```
occ backup:target:edit nas -o password=<new pw>
```

## 3. Run the first backup

```
occ backup:run offsite -l first
occ backup:list
```

Later runs upload only changed data. An unchanged run uploads (almost) nothing; the output shows
the number of uploaded bytes, so check that value when you test incremental behaviour.

Set when each location is backed up in the Administration settings, or with
`occ backup:target:schedule offsite 02:00` (once a day), `02:00/6` (every 6 hours from 02:00) or `off`.
Locations are backed up one after the other.

## 4. Check the backup regularly

In the web interface: **Verify** next to a backup checks that all its data is on the location;
**Verify deep** also downloads and decrypts all of it, which can take hours and may cost traffic. The
check runs in the background and waits while a backup runs. The weekly cleanup of that location waits
for the check; other locations are cleaned up as usual. The result is in the list of runs; administrators get a notification when there are problems.

NG Backup can also do the quick check of the newest restore point every week. This is off by default.
Turn it on in the form when you add a location. For a location you already have, also one from before
version 1.3.0, choose **Edit** next to the location and turn it on there.

With occ, in one go and with progress on the screen:

```
occ backup:verify offsite <snapshot>          # shallow: all blocks are present
occ backup:verify offsite <snapshot> --deep   # also downloads and decrypts every block
```

Run the deep check at least once after setting up a location, and after changing it.

### Monitoring

A monitoring tool can read whether the backups are in order. Under **Settings**, **Monitoring**, create
a key; it is shown once. The tool sends it in a header:

```
curl -H "NGB-Token: <key>" "https://cloud.example.com/ocs/v2.php/apps/ng_backup/api/v1/status?format=json"
```

```
{"ocs": {"meta": {...}, "data": {"status": "ok", "locations": [{"name": "offsite",
  "lastSuccessfulBackup": "2026-12-08T01:12:40Z", "size": 1099511627776, "lastBackupSuccessful": true}]}}}
```

- `status` is `nok` when the last backup to a location failed, when a location has had no successful
  backup since the scheduled moment before the last one (with a daily schedule: after about two days),
  or when there is no location. A location without a schedule is only `nok` after a failed backup.
- `size` is the size in bytes of the files in that backup. `lastBackupSuccessful` is `null` before the
  first backup.
- Without the right key the answer is 401, also when monitoring is off. Nextcloud slows down an address
  that keeps trying wrong keys.

The details of a failure are only in the administration settings. Revoke or replace the key there too.

## 5. Restore files and folders

In the web interface, or with occ:

```
occ backup:browse offsite <snapshot>
occ backup:restore offsite <snapshot> data/<uid>/files/Docs --mode=new-folder
occ backup:restore offsite <snapshot> data/<uid>/files/Docs --mode=merge
occ backup:restore offsite <snapshot> data/<uid>/files/Docs --mode=replace
occ backup:restore offsite <snapshot> data/<uid>/files/Docs/plan.odt data/<uid>/files/Docs/Photos
occ backup:restore offsite <snapshot> data/<uid>/files_trashbin/files
occ backup:restore offsite <snapshot> data/<uid>/files_versions/Docs
occ backup:restore offsite <snapshot> data/__groupfolders/<id>/files/Plans --mode=merge
occ backup:restore offsite <snapshot> data/__groupfolders/<id>/trash
occ backup:restore offsite <snapshot> config --to-directory=/var/tmp/restore-config
```

- `new-folder` (default): puts the files in "Restored <date>" in the user's files (or in the Team
  folder). Nothing existing is changed. Safest choice.
- `merge`: into the original place. Files that are there are overwritten and keep their old
  content as a version; other files stay.
- `replace`: like `merge`, and files that are not in the restore point go to the trash.
- Deleted files (`files_trashbin/files`) and older versions (`files_versions`) of a user go into a
  new folder only: "Restored <date> (deleted files)" or "Restored <date> (versions)", with the time
  they were deleted or saved in their names, such as `report (version 2026-11-30 14.05.12).odt`.
- Team folders: `data/__groupfolders/<id>/files/...` (or `data/__groupfolders/<id>/...` for a Team
  folder without separate storage), in all three modes. NG Backup writes through the files of a
  member who can change files in it, so versions and the trash work as for user files.
- The deleted files and older versions of a Team folder: `data/__groupfolders/<id>/trash` and
  `data/__groupfolders/<id>/versions` (without separate storage: `data/__groupfolders/trash/<id>` and
  `data/__groupfolders/versions/<id>`). They go into a new folder in the Team folder, as for a user.
  The Team folder keeps older versions in a folder per file, named with a number. The Restore page
  and `occ backup:browse` show the path of the file next to that number (the page also shows each
  version by its date); the first time you open that folder of a restore point, this is read from the database in
  it, which can take a while on a large server. Choose one, or all versions. In the new folder each version is under the path of its file. NG Backup reads that path
  from the database in the restore point. A version of a file that was already deleted at the time of
  the backup gets the name `file <number> (version <date>)`.
- Several files and folders: on the Restore page, tick them in the open folder (or tick
  **Select all**), or give several paths to `occ backup:restore`. They must be in the same folder.
  They are restored in one go, with one mode. With `new-folder` they all go into the same new
  folder; with `replace` only the content of the selected folders is replaced, and what is next to
  them in the folder stays. Opening another folder clears the selection.
- `--to-directory`: writes raw files to a local directory (for example `config/`).

## 6. Only the database

`occ backup:restore:db` takes rows from the database in a restore point and either writes them to
files for you to read, or puts them back into the running Nextcloud. Use it for a repair where a
full restore would undo far too much:

- an update that failed halfway and switched apps off, so you no longer know which ones were on;
- the settings of one app, or of one user, that were changed or lost by mistake;
- looking up how something was at an earlier moment (an old setting, an old share), without
  changing anything.

Not for: files (section 5), a whole user (section 7), a server that is lost (section 8), or the
whole running server back to a restore point (section 9).

### How it works

- **Look** (`-d`/`--to-directory`): the chosen rows go to CSV files, one per table. The database
  is not touched. Always safe.
- **Put back** (without `-d`): the rows in this Nextcloud that match your selection are deleted,
  and the rows of the backup that match it are inserted. Rows outside your selection stay exactly
  as they are. A matching row that was added after the backup is removed; a matching row that was
  deleted after the backup comes back.
- You select with `-t`/`--tables` (one or more tables, with or without the prefix: `appconfig` or
  `oc_appconfig`) and `-w`/`--where column=value`. `--where` given more than once: all must match.
  Without `--where`, the whole table becomes as in the backup.
- `--where` compares exactly, as text: no wildcards, no "or", and it never matches an empty
  (NULL) value. For two apps, run the command twice.
- Everything happens in one transaction: if anything goes wrong, nothing has changed.
- Nextcloud is in maintenance mode while the rows are put back (usually a few seconds). The command
  first waits until other work on the database has finished, up to 2 minutes; if something is
  still busy then, it stops without changing anything. Run it again a little later.
- NG Backup's own tables and settings are never put back: they describe the backups this restore
  reads. Ids (counters) never go back, so nothing new gets an id that is already in use.
- A restore point made with an older Nextcloud version works, as long as this installation has
  the columns of the backup's tables. That is what makes it useful right after a failed update.

### Step by step

**1. Make a backup of how things are now.** This is your way back if the result is not what you
wanted: the same command can put the rows back from that backup.

```
occ backup:status
occ backup:run offsite -l before-db-repair
```

Is a backup to this location already running? Let it finish first, and then run the command: it
would otherwise continue that backup, whose copy of the database can be hours old. Check that the
newest restore point in `occ backup:list offsite` has your label, and note its id. Another label
there means that a scheduled backup was continued after all: run the command again.

**2. Choose the restore point** from before the problem (the date and time are in the list):

```
occ backup:list offsite
```

**3. Find the table.** Without options the command lists the tables in the restore point, with
their number of rows:

```
occ backup:restore:db offsite <snapshot>
```

**4. Look before you change anything.** Write exactly the selection you want to put back to a
file and read it. Choose a new or empty directory; the command never overwrites a file.

```
occ backup:restore:db offsite <snapshot> -t appconfig -w configkey=enabled -d /var/tmp/ngb-db
less /var/tmp/ngb-db/oc_appconfig.csv
```

The first line has the column names. An empty field is NULL; binary columns are in base64. The
files open in a spreadsheet too; text that a spreadsheet would run as a formula (it starts with
`=`, `+`, `-` or `@`) has a `'` in front that is not in the database. Check that the rows are the ones you expect, and that there are
not more of them than you meant.

**5. Put back that same selection.** Use the same `-t` and `-w` as in step 4, without `-d`. The
command shows what it is about to replace and asks for confirmation:

```
occ backup:restore:db offsite <snapshot> -t appconfig -w configkey=enabled
```

It reports per table how many rows it removed and how many it put back from the backup.

**6. Check the result** in Nextcloud (for the example: `occ app:list`). If the web interface
still shows the old state, restart the web server or PHP-FPM, which clears memory caches.
Then remove the CSV files from step 4; they can contain personal data.

Not what you wanted? Put the rows back from the backup of step 1, with the same `-t` and `-w`.

### Examples

Which apps were enabled before a failed update, and switch them back on:

```
occ backup:restore:db offsite <snapshot> -t appconfig -w configkey=enabled -d /var/tmp/ngb-apps
occ backup:restore:db offsite <snapshot> -t appconfig -w configkey=enabled
```

The settings of one app (the app id is in `occ app:list`):

```
occ backup:restore:db offsite <snapshot> -t appconfig -w appid=richdocuments -d /var/tmp/ngb-office
occ backup:restore:db offsite <snapshot> -t appconfig -w appid=richdocuments
```

One setting of one app:

```
occ backup:restore:db offsite <snapshot> -t appconfig -w appid=core -w configkey=backgroundjobs_mode
```

The personal settings of one user:

```
occ backup:restore:db offsite <snapshot> -t preferences -w userid=alice
```

Only look, nothing changes: which shares a user had.

```
occ backup:restore:db offsite <snapshot> -t share -w uid_owner=alice -d /var/tmp/ngb-shares
```

In a script, add `--force`: without it, the command refuses to change anything when it cannot
ask.

### Be careful with

- **Settings tables** (`appconfig`, `preferences`) are the safe ones: their rows stand on their
  own.
- **Most other tables refer to each other and to the files on disk.** `filecache`, `storages`
  and `mounts` describe the files in the data directory; shares, activities, comments, tags and
  versions point at file ids; calendars and contacts have their objects in other tables. Putting
  one of those back on its own can leave Nextcloud with rows that point at nothing, or files it
  no longer knows. For those, look with `-d` and fix by hand. If much is wrong, a full restore
  of a copy on a test server (section 8) is the safer way.
- **Never put back `users` or `accounts` on their own:** for one user, use section 7.
- **A whole table without `--where`** also removes every row added since the backup. Narrow it
  down whenever you can.
- **"Nothing was changed"** after an error about a duplicate key: a row in the backup has the same
  id as a row that was added since. Narrow `--where` so that row is not in the selection, or
  fix it by hand from the CSV file.
- A table that does not exist here (an app that is not installed) is not put back: install the app
  first.

## 7. Back up and restore one user

Needs the `user_migration` app. NG Backup asks before installing it:

```
occ backup:user:backup offsite <uid>
occ backup:user:list offsite [<uid>]                                  # the exports and their manifest
occ backup:user:restore offsite users/<uid>/<exportId>               # replace (default)
occ backup:user:restore offsite users/<uid>/<exportId> --mode=as-backup
```

- `backup:user:restore` needs the manifest path that `backup:user:backup` prints at the end
  (`users/<uid>/<exportId>`); `backup:user:list` shows it again. A user id alone also works when
  that user has exactly one export on the location. With more (a `replace` restore adds a safety
  export), the command lists them and you pass one.

- If `user_migration` is missing, the command asks to install and enable it. For non-interactive
  use, add `--install-user-migration` to approve that explicitly. The command stops after the
  installation; run it once more.
- `replace` first makes a safety export of the current account, then recreates the user under the
  same id. When the account exists, the command asks first; in scripts, add `--force`. Shares to
  others and data of apps without a user_migration migrator are not restored, so prefer
  `as-backup` when in doubt: it restores into `<uid>-bak` and leaves the original untouched.
- A restore onto a server where the user does not exist works. Calendars and address books get an
  internal name with the prefix `migrated-` (for example `migrated-personal`). That prefix comes from
  user_migration and cannot be turned off. The user can change the display name of these calendars and
  address books in the app as usual; the internal name stays as it is.
- **Settings:** on restore, `user_migration` imports only the app settings on its own allowlist
  (for example calendar view and reminder settings). Other app settings of the user are skipped.
  NG Backup reuses `user_migration`'s importer, so this list is not extended.
- Keep the last few exports per user: `occ backup:retention --user-last=3`.

## 8. Disaster recovery: restore the whole server

Server lost? Follow the step-by-step [DISASTER-RECOVERY.md](DISASTER-RECOVERY.md).

Use a fresh Nextcloud installation of the same major version, with NG Backup installed and
the same location available. For a test, use a **copy** of the location: two servers writing to one
location break each other's catalog.

```
occ backup:key:import /path/ng_backup-kit.json --passphrase-file=/path/passphrase
occ backup:target:add offsite <backend> ...          # same details as on the original server
occ backup:list offsite                              # the snapshots must be listed
occ backup:restore:full offsite <snapshot>
```

Without the kit, leave out `backup:key:import`: `backup:target:add` finds the backups and takes
the key from the location with a passphrase (`--passphrase-file=/path/passphrase`, or it asks).
Backups then wait until a new kit is downloaded and confirmed.

The command refuses on an installation that already has more than one user, and asks before it
starts; `--force` skips both (also needed to rerun it after it stopped halfway).

Afterwards, check that users, files and the database are complete, and run a backup of the restored
server. The restored installation keeps its own app configuration and secret.

Stuck? [Ensembia](https://www.ensembia.com), the developer of NG Backup, offers paid help with
restoring a backup after a crash. You keep your passphrase to yourself: it is never needed by
anyone helping you.

## 9. Put the running server back to a restore point

After a failed upgrade, ransomware, or a large mistake, the whole installation can go back to a
restore point on the server itself: the database, the files of all users and `config.php`. No new
installation is needed. Only with `occ`, on the server.

Smaller repairs have their own way, and undo far less: files and folders (section 5), the
database or part of it (section 6), one user (section 7).

### What users lose

Everything since the restore point, for everyone: new users and their files, shares, calendar
items and contacts, chat messages, changed passwords and settings, and changes to files. Files
made since are kept aside (step 4 under "What happens"), but not where users can see them. Users who logged in
since may have to log in again. Tell them before you start.

Desktop and phone apps can react in different ways. They can fetch the older versions and remove
files made since from the computers. They can also notice that the server went back in time, keep
their own newer copies and upload them again, or make conflict copies; the desktop app may ask
the user what to do. Check a few computers afterwards. The files made since are still in the
folder of step 4 under "What happens".

### Before you start

1. **Fix the cause first.** After a failed upgrade, put back the Nextcloud version the restore
   point was made with if the major version changed (Nextcloud 34 to 35, for example): the restore
   needs the same major version, and the same table prefix. It checks this, and the tables, before
   it changes anything. After ransomware: find out how it got in, close that, and make
   sure it is no longer active, on the server and on users' computers that sync. A computer that
   still has it uploads encrypted files again after the restore.
2. **Pick the restore point**: the last one before the problem.
   ```
   occ backup:list offsite
   ```
   The restore point's date is in the third column; its id in the second. Planning a risky
   change? Make a restore point with a label of your own first (`occ backup:run offsite -l
   before-upgrade`), so you can find it here. Check that the newest restore point has your label:
   if a backup was already running, the command finishes that one instead.
3. **Ask users to stop working**, from now until the end, and tell them what they lose (above).
4. **Safety backup or not.** By default a backup of the installation as it is now is made first,
   so that the restore can be undone. It usually takes as long as a normal backup. Leave it out
   (`--no-safety-backup`) only when the current state has no value:
   - **After ransomware**: every encrypted file counts as changed, so a safety backup uploads
     all of them again. That takes as long as a first backup, and needs that much space on the
     location.
   - When you know that nothing since the restore point needs to be kept.

   Without it, the restore cannot be undone. Files changed since the restore point are then
   overwritten without a copy.
5. **Room**: files that are not already as in the restore point are downloaded to the server,
   so the data directory needs room for them. Files moved aside stay on the same disk and take
   no extra room.

### Run it

```
occ backup:restore:full offsite <snapshot> --in-place
```

After ransomware, or any change you do not trust, add `--compare-content` (see step 5 under
"What happens").

The command asks for confirmation. In a script, add `--no-interaction`.

The output looks like this (shortened):

```
Safety backup of this installation as it is now, so that this restore can be undone ...
      14s  files  files 1840, uploaded 12.4 MiB
Safety backup done: 9bb788c24746fc56c0a5defe0530d3f6, pinned so that a cleanup keeps it.
  To undo this restore: occ backup:restore:full offsite 9bb788c2... --in-place --no-safety-backup --compare-content
  When it is no longer needed: occ backup:pin --unpin offsite 9bb788c2...
Nextcloud is in maintenance mode while the restore runs; it is switched off when the restore completes.
Moving 23 files and folders that are not in the restore point to /var/www/html/data/ngb-moved-20261211-005036-2680d2d2
Database restored (171 tables, 0 unchanged), config merged (38 keys), 1832 data files restored.
Made since the restore point, moved aside (not deleted): 14 files and 9 folders, in /var/www/html/data/ngb-moved-20261211-005036-2680d2d2
Next: occ maintenance:repair (and occ upgrade first if occ status says Nextcloud needs one).
```

**Write down the safety backup's id** (`Safety backup done: ...`): you need it to undo the restore.
`occ backup:list` also shows it, pinned, with the label "Before restoring ...".

### What happens

1. **Safety backup**, unless left out. A backup that is already running is finished first.
   Nextcloud is still in normal use while it runs: that is why users must stop first (step 3 under
   "Before you start"). If the safety backup cannot read some files, the restore does not start:
   fix their permissions, or restore without it.
2. **Maintenance mode** for the rest of the restore.
3. **Database** back to the restore point.
4. **Files and folders made since the restore point** are moved, not deleted, to
   `ngb-moved-<date>-<time>-<snapshot>` in the data directory. What a backup leaves out stays,
   also inside a new folder. Files with names a backup cannot store stay too, unless they are in a
   folder made since: that folder is moved as a whole, with them. What the backup
   could not read stays too, as far as the restore point lists it by name: at most 50. When it
   could not read more, the command says so, and the others may be among the moved files. With a
   restore point made before 1.1.0, new folders stay (empty) and only the new files in them are
   moved.
5. **Files**: a file with the same size and modification time as in the restore point stays and
   is not downloaded again; the others come from the location. After a failed upgrade that is a
   few minutes, not hours. With `--compare-content`, those files are also read and compared with
   the restore point, so a file that was changed but kept its size and time is restored too. That
   reads every file once, which takes longer.
6. **config.php**: the settings of the restore point are put back, except the database connection
   and the data directory. Settings added since stay.
7. **Maintenance mode off**.

Not changed: what a backup leaves out (previews, logs, caches, temporary uploads), NG Backup's own
settings, backup locations and folders (`ngb-moved-...`, `ngb-salvage-...`), and everything
outside the data directory and `config.php`, such as the Nextcloud program files and apps.

### Afterwards

1. If `occ status` says that Nextcloud needs an upgrade (the restore point is from an older minor
   version), run `occ upgrade`. Then `occ maintenance:repair`.
2. Log in and check a few users: their files, a share, the calendar.
3. Look in the `ngb-moved-...` folder. To give a user back a file from it, move it into that
   user's files and let Nextcloud see it:
   ```
   mkdir -p /var/www/html/data/alice/files/Projects
   mv -n /var/www/html/data/ngb-moved-.../alice/files/Projects/Report.docx /var/www/html/data/alice/files/Projects/
   chown -R www-data:www-data /var/www/html/data/alice/files/Projects
   occ files:scan alice
   ```
   Use your own data directory and web server user. `mkdir -p` is for a folder that was new
   and was moved as a whole; `mv -n` does not overwrite a file the restore put back. Is the file
   still in the `ngb-moved-...` folder after it? Then a file of that name is already there: move
   it under another name. Files of a
   user made since the restore point cannot go back this way: that user no longer exists. Create
   the user again first, or give the files to someone else. The folder is in later backups
   too, so remove it when nothing in it is needed any more.
4. When you are sure you will not go back, unpin the safety backup, so that the retention policy
   can remove it in time:
   ```
   occ backup:pin --unpin offsite <safety backup>
   ```

### Undo it

Run the command that the restore printed, with the safety backup:

```
occ backup:restore:full offsite <safety backup> --in-place --no-safety-backup --compare-content
```

That puts back the state of the safety backup, in the same way: changes made while it ran may
not be in it. Files made after it are moved aside again, to a new `ngb-moved-...` folder.

Like every backup, the safety backup does not read a file again when its size and modification
time are the same as in the backup before it. A file that was changed but kept both (rare: a tool
that sets the time back, or ransomware that does) is then in the safety backup with its older
content, and the undo cannot bring back the newer one. When that matters, keep a copy of such files
yourself before the restore.
The undo makes no new safety backup, so after it the way back to the first restore is the restore
point you restored then.

### If it stops

If it stops before anything changed, it says "Nothing was changed" and maintenance mode goes off
again. A safety backup that was already made stays pinned; the command says how to unpin it. It
stops like that, for example, when:
- a folder made since is on another disk, or is a mount point;
- a folder or file of the restore point is a symbolic link now, a folder where the restore point
  has a file, or a file where it has a folder: put it back or move it away first;
- a folder in the data directory cannot be read by the web server user: make it readable first;
- a cleanup of the location is running: try again when it is done;
- the restore point was made by another Nextcloud installation (a copy or test server on the same
  location): restore that onto a fresh installation instead (section 8);
- another process keeps the database busy.

If it stops halfway, maintenance mode stays on, so that nobody uses a half-restored installation.
The command prints the line to run it again. It starts with `occ maintenance:mode --off &&`, because
`occ` refuses app commands in maintenance mode: copy it as one line, so the installation is open
only for a moment. That rerun does not make a new safety backup: the one from the first run is
still there.

Without `--in-place`, `backup:restore:full` refuses on an installation that has more than one
user: it is meant for a fresh one (section 8).

## 10. Retention

```
occ backup:retention --last=3 --daily=7 --weekly=4 --monthly=12
occ backup:prune offsite --dry-run   # show first
occ backup:prune offsite             # apply the policy; forgotten snapshots go to the trash first
occ backup:trash                  # list the trash
occ backup:trash:restore offsite <id>
occ backup:pin offsite <id>          # keep this restore point; --unpin to undo
occ backup:note offsite <id> "text"  # a note you can change later; without text it is removed
```

The retention policy leaves a pinned restore point alone, and a pinned one does not take the place of
a daily, weekly or monthly one. Pin and note are stored on the location, so a new server sees them too.

Snapshots are kept according to the policy, and their data is deleted only after the deletion delay
(set with `backup:key:init --delete-delay-days`). `occ backup:prune offsite --dry-run` shows what would be
removed without changing anything.

## 11. Checklist before you rely on it

- [ ] Key created, passphrase stored off-server, recovery kit stored off-server
- [ ] Location added; `backup:status` shows it reachable
- [ ] First backup done and listed in `backup:list`
- [ ] **Verify deep** (or `backup:verify --deep`) succeeds
- [ ] One file restore tested (`new-folder`)
- [ ] Disaster recovery tested on a second, fresh installation (or in a test environment)
