#!/bin/bash
# In-place full restore: occ backup:restore:full --in-place on the SAME running instance that was
# backed up, after changes since the restore point (a new user, files added, changed, deleted and
# one tampered with while keeping its size and time). Then undo it with the safety backup.
# Usage: inplace-restore.sh <nextcloud-image-tag> [sqlite|pgsql|mysql]
#   e.g. inplace-restore.sh 35-apache pgsql
set -euo pipefail
IMAGE="nextcloud:${1:-35-apache}"
DB="${2:-sqlite}"
APP=$(cd "$(dirname "$0")/../.." && pwd)
NET=ngb-ipr-net
NC=ngb-ipr-nc
fail() { echo "FAIL: $*"; exit 1; }
ok() { echo "ok   $*"; }

cleanup() {
	docker rm -fv "$NC" ngb-ipr-db >/dev/null 2>&1 || true
	docker network rm "$NET" >/dev/null 2>&1 || true
	return 0
}
trap cleanup EXIT

occ() { docker exec -u www-data "$NC" php occ "$@"; }
in_nc() { docker exec -u www-data "$NC" sh -c "$1"; }
D=/var/www/html/data
F=$D/ipt/files

docker network create "$NET" >/dev/null
if [ "$DB" = pgsql ]; then
	docker run -d --name ngb-ipr-db --network "$NET" -e POSTGRES_DB=nextcloud -e POSTGRES_USER=nextcloud \
		-e POSTGRES_PASSWORD=nextcloud postgres:16-alpine >/dev/null
	for i in $(seq 1 30); do docker exec ngb-ipr-db pg_isready -q 2>/dev/null && break; sleep 2; done
	DB_ENV="-e POSTGRES_HOST=ngb-ipr-db -e POSTGRES_DB=nextcloud -e POSTGRES_USER=nextcloud -e POSTGRES_PASSWORD=nextcloud"
elif [ "$DB" = mysql ]; then
	docker run -d --name ngb-ipr-db --network "$NET" -e MARIADB_DATABASE=nextcloud -e MARIADB_USER=nextcloud \
		-e MARIADB_PASSWORD=nextcloud -e MARIADB_ROOT_PASSWORD=nextcloud mariadb:11 >/dev/null
	for i in $(seq 1 60); do docker exec ngb-ipr-db mariadb-admin ping -unextcloud -pnextcloud --silent >/dev/null 2>&1 && break; sleep 2; done
	DB_ENV="-e MYSQL_HOST=ngb-ipr-db -e MYSQL_DATABASE=nextcloud -e MYSQL_USER=nextcloud -e MYSQL_PASSWORD=nextcloud"
else
	DB_ENV="-e SQLITE_DATABASE=nextcloud"
fi
ADMIN_PASS=$(openssl rand -hex 16)
# shellcheck disable=SC2086
docker run -d --name "$NC" --network "$NET" $DB_ENV \
	-e NEXTCLOUD_ADMIN_USER=admin -e NEXTCLOUD_ADMIN_PASSWORD="$ADMIN_PASS" \
	-v "$APP:/var/www/html/custom_apps/ng_backup:ro" "$IMAGE" >/dev/null
for i in $(seq 1 90); do occ status 2>/dev/null | grep -q "installed: true" && break; sleep 3; done
for i in $(seq 1 90); do docker exec "$NC" cat /proc/1/cmdline 2>/dev/null | tr '\0' ' ' | grep -q '^apache2' && break; sleep 2; done
docker exec "$NC" sh -c 'chown www-data:www-data /var/www/html/custom_apps && mkdir -p /srv/ngbt && chown www-data:www-data /srv/ngbt'
occ app:enable ng_backup >/dev/null
in_nc "printf 'in place restore passphrase 2026\n' > /tmp/pass"
occ backup:key:init --passphrase-file=/tmp/pass --label=CI >/dev/null || fail "key init"
CODE=$(occ backup:key:kit | php -r 'echo json_decode(stream_get_contents(STDIN), true)["confirmation_code"];')
occ backup:key:confirm -u admin --code="$CODE" --confirm="Yes, I confirm" >/dev/null || fail "confirm"
occ backup:target:add t local -a null::null -o datadir=/srv/ngbt --path=repo >/dev/null || fail "target add"
ok "instance up ($DB), key and location"

USER_PASS=$(openssl rand -hex 16)
docker exec -u www-data -e OC_PASS="$USER_PASS" "$NC" php occ user:add --password-from-env ipt >/dev/null
in_nc "mkdir -p $F/Docs $F/Empty && echo keep > $F/Docs/keep.txt && echo original > $F/Docs/edit.txt && echo gone > $F/Docs/del.txt && head -c 300000 /dev/urandom > $F/Docs/tamper.bin"
occ files:scan ipt >/dev/null
TAMPER_SUM=$(in_nc "sha256sum $F/Docs/tamper.bin" | cut -d' ' -f1)
occ backup:run t -l point >/dev/null || fail "backup"
SNAP=$(occ backup:list t | awk -F'|' '!f && / point /{gsub(/ /,"",$3); print $3; f=1}')
[ -n "$SNAP" ] || fail "no restore point"
ok "restore point $SNAP"

# What happens after the restore point
docker exec -u www-data -e OC_PASS="$USER_PASS" "$NC" php occ user:add --password-from-env later >/dev/null
in_nc "echo new > $F/Docs/new.txt && mkdir -p $F/New/Inner && echo inner > $F/New/Inner/x.txt && echo edited > $F/Docs/edit.txt && rm $F/Docs/del.txt"
in_nc "touch -r $F/Docs/tamper.bin /tmp/t-ref && dd if=/dev/zero of=$F/Docs/tamper.bin bs=1000 count=1 conv=notrunc 2>/dev/null && touch -r /tmp/t-ref $F/Docs/tamper.bin"
in_nc "mkdir -p $D/ipt/cache && echo c > $D/ipt/cache/c.tmp"
occ files:scan --all >/dev/null
[ "$(in_nc "sha256sum $F/Docs/tamper.bin" | cut -d' ' -f1)" != "$TAMPER_SUM" ] || fail "the tampering did not change the file"
ok "changes since: a user, new files and a folder, an edit, a deletion, a file tampered with in place"

# Without --in-place, a running installation is refused
OUT=$(occ backup:restore:full t "$SNAP" --no-interaction 2>&1) && fail "a restore over a running installation ran without --in-place"
printf '%s\n' "$OUT" | grep -q -- "--in-place" || fail "the refusal does not point at --in-place: $OUT"

OUT=$(occ backup:restore:full t "$SNAP" --in-place --no-interaction 2>&1) || { printf '%s\n' "$OUT"; fail "in-place restore"; }
printf '%s\n' "$OUT" | grep -q "Safety backup done" || fail "no safety backup: $OUT"
SAFETY=$(printf '%s\n' "$OUT" | sed -n 's/^Safety backup done: \([0-9a-f]*\),.*/\1/p')
[ -n "$SAFETY" ] || fail "no safety restore point id"
occ status 2>&1 | grep -q "maintenance: false" || fail "maintenance mode stayed on"
[ "$(in_nc "cat $F/Docs/edit.txt")" = original ] || fail "the edit was not undone"
[ "$(in_nc "cat $F/Docs/del.txt")" = gone ] || fail "the deleted file did not come back"
[ "$(in_nc "cat $F/Docs/keep.txt")" = keep ] || fail "an unchanged file changed"
in_nc "test ! -e $F/Docs/new.txt && test ! -e $F/New" || fail "files made since are still in place"
MOVED=$(in_nc "ls -d $D/ngb-moved-*" | head -1)
[ -n "$MOVED" ] || fail "no folder with the moved files"
[ "$(in_nc "cat $MOVED/ipt/files/Docs/new.txt")" = new ] || fail "a new file is not in $MOVED"
[ "$(in_nc "cat $MOVED/ipt/files/New/Inner/x.txt")" = inner ] || fail "a new folder is not in $MOVED"
# The new user's folder: moved, or (when it holds only what a backup leaves out, such as a cache) left
in_nc "test -d $MOVED/later || test -z \"\$(ls -A $D/later 2>/dev/null | grep -v -x -e cache -e uploads)\"" || fail "the new user's files are neither in $MOVED nor left out by a backup: $(in_nc "ls -la $D/later")"
occ user:info later >/dev/null 2>&1 && fail "the user made since the restore point still exists"
occ user:info ipt >/dev/null || fail "the user of the restore point is gone"
[ "$(in_nc "cat $D/ipt/cache/c.tmp")" = c ] || fail "what a backup leaves out was touched"
[ "$(in_nc "sha256sum $F/Docs/tamper.bin" | cut -d' ' -f1)" != "$TAMPER_SUM" ] || fail "the tampered file came back without --compare-content (expected only with it)"
occ backup:list t | grep "$SAFETY" | grep -q "| yes *| Before restoring" || fail "the safety restore point is not listed as pinned: $(occ backup:list t)"
ok "in place: edits undone, deleted back, new moved to $(basename "$MOVED"), user gone, excluded left, safety backup $SAFETY"


# Ransomware that keeps size and time: only --compare-content finds it
OUT=$(occ backup:restore:full t "$SNAP" --in-place --no-safety-backup --compare-content --no-interaction 2>&1) || { printf '%s\n' "$OUT"; fail "restore with --compare-content"; }
printf '%s\n' "$OUT" | grep -q "Safety backup" && fail "a safety backup ran with --no-safety-backup"
[ "$(in_nc "sha256sum $F/Docs/tamper.bin" | cut -d' ' -f1)" = "$TAMPER_SUM" ] || fail "--compare-content did not restore the tampered file"
ok "--compare-content restores a file that kept its size and time"

# Undo: back to the safety restore point
OUT=$(occ backup:restore:full t "$SAFETY" --in-place --no-safety-backup --no-interaction 2>&1) || { printf '%s\n' "$OUT"; fail "undo"; }
[ "$(in_nc "cat $F/Docs/edit.txt")" = edited ] || fail "undo: the edit is not back"
[ "$(in_nc "cat $F/Docs/new.txt")" = new ] || fail "undo: the new file is not back"
in_nc "test ! -e $F/Docs/del.txt" || fail "undo: the deleted file is there again"
occ user:info later >/dev/null 2>&1 || fail "undo: the user made since is not back"
occ status 2>&1 | grep -q "maintenance: false" || fail "maintenance mode stayed on after the undo"
ok "undone with the safety restore point"

echo "IN-PLACE RESTORE PASS ($DB)"
