#!/usr/bin/env bash
# Runs inside the backup and restore containers. One backup = one encrypted file: the database, the uploaded files and a manifest.
#   backup.sh once | daily | health | disk | check FILE | restore FILE
set -euo pipefail
umask 077
cd /backups
say() { echo "$(date '+%F %T') $*"; }
crypt() { gpg --batch --quiet --yes --pinentry-mode loopback --passphrase-fd 3 "$@" 3<<<"$BACKUP_PASSPHRASE"; }
# Every table with its row count, in the order of its name.
counts() { psql -XAtq -d "$1" -c "select format('%I %s', table_name, (xpath('/row/c/text()', query_to_xml(format('select count(*) c from public.%I', table_name), false, true, '')))[1]) from information_schema.tables where table_schema='public' and table_type='BASE TABLE' order by table_name collate \"C\""; }
work= part=
cleanup() { [ -z "$part" ] || rm -f -- "$part"; [ -z "$work" ] || rm -rf -- "$work"; }
trap cleanup EXIT
# The uploads are on the system's disk. BACKUP_DIR on the same one: no other disk was chosen, or it is not mounted and this is the empty folder under it.
disk() { [ "$(stat -c %d /backups)" != "$(stat -c %d /storage)" ] || { echo "WARNING: the backups are on the system's own disk. If it dies, both are lost. Is the backup disk mounted?"; return 1; }; }
# The last backup hour that has passed.
due() { local at; at=$(date -d "today $BACKUP_AT" +%s); [ "$at" -le "$(date +%s)" ] || at=$(date -d "yesterday $BACKUP_AT" +%s); echo "$at"; }

unpack() { # FILE → $work/{db.dump,files.tar,tables.txt}, checked
  crypt --decrypt "$1" | tar -x -C "$work"
  (cd "$work" && sha256sum --quiet -c SHA256SUMS)
  pg_restore --list "$work/db.dump" >/dev/null
}

once() {
  export GNUPGHOME; work=$(mktemp -d); GNUPGHOME="$work/.gnupg"; mkdir "$GNUPGHOME"
  local file="hrms-$(date +%Y%m%d-%H%M%S).backup"
  # What a power cut left half written.
  find . -maxdepth 1 -name 'hrms-*.backup.part' -mmin +120 -delete
  pg_dump --format=custom --file="$work/db.dump"
  # The counts come from the dump's own copy of the data, so a write during the dump cannot make them differ.
  pg_restore --file=- --data-only "$work/db.dump" | awk '/^COPY public\./{t=$2; sub(/^public\./,"",t); n=0; c=1; next} c&&/^\\\.$/{print t, n; c=0; next} c{n++}' | LC_ALL=C sort >"$work/tables.txt"
  tar -cf "$work/files.tar" -C /storage app
  (cd "$work" && sha256sum db.dump files.tar tables.txt >SHA256SUMS)
  part="$file.part"
  tar -c -C "$work" db.dump files.tar tables.txt SHA256SUMS | crypt --symmetric --cipher-algo AES256 --compress-algo none --output "$part"
  # Read it back before calling it good.
  mkdir "$work/check"; local dir=$work; work="$dir/check"; unpack "$part"; work=$dir
  mv "$part" "$file"; part=
  touch .last-good
  # Keep the last BACKUP_KEEP_DAYS days, and the first backup of every month for good.
  local old month
  for old in hrms-[0-9]*.backup; do
    month=$(ls hrms-"${old:5:6}"*.backup | head -1)
    if [ "$old" != "$month" ] && [ -n "$(find "$old" -mtime +"$BACKUP_KEEP_DAYS")" ]; then rm -- "$old"; say "removed $old (older than $BACKUP_KEEP_DAYS days)"; fi
  done
  cleanup; work=
  say "backup ready: $file ($(du -h "$file" | cut -f1), $(wc -l <<<"$(ls hrms-*.backup)") kept)"
  disk || true
}

restore() {
  local file=$1 stamp; stamp=$(date +%Y%m%d%H%M%S)
  [ -f "$file" ] || { say "no such backup: $file"; exit 1; }
  export GNUPGHOME; work=$(mktemp -d); GNUPGHOME="$work/.gnupg"; mkdir "$GNUPGHOME"
  unpack "$file"
  createdb "hrms_restore_$stamp"
  pg_restore --exit-on-error --no-owner --dbname="hrms_restore_$stamp" "$work/db.dump"
  if ! diff <(counts "hrms_restore_$stamp") "$work/tables.txt"; then say "row counts differ: the running system was not touched"; exit 1; fi
  # Nothing is deleted: the database and the files in use are renamed and stay on the server.
  psql -Xq -v ON_ERROR_STOP=1 -d postgres -c "alter database hrms rename to hrms_before_$stamp" -c "alter database hrms_restore_$stamp rename to hrms"
  mkdir "$work/files"; tar -x -C "$work/files" -f "$work/files.tar"
  mv /storage/app "/storage/app-before-$stamp"
  cp -a "$work/files/app" /storage/app
  say "restored $file. The previous data is kept: database hrms_before_$stamp, files app-before-$stamp"
}

case "${1:-}" in
  once) once ;;
  check) export GNUPGHOME; work=$(mktemp -d); GNUPGHOME="$work/.gnupg"; mkdir "$GNUPGHOME"; unpack "$2"; say "good: $2"; sed 's/^/  /' "$work/tables.txt" ;;
  restore) restore "$2" ;;
  disk) disk ;;
  health) # what is wrong, in words
    bad=0; disk || bad=1
    [ -n "$(find .last-good -mmin -1560 2>/dev/null)" ] || { echo "WARNING: no good backup in the last 26 hours. Take one now: deploy/hrms.sh backup"; bad=1; }
    exit "$bad" ;;
  daily)
    date -d "today $BACKUP_AT" >/dev/null || { say "BACKUP_AT is not an hour: $BACKUP_AT"; exit 1; }
    say "one backup a day at $BACKUP_AT"
    # It looks every minute instead of sleeping until the hour. So the one missed while the machine was off, or while its disk was away, is taken as soon as it can be.
    # The full path: a disk mounted since then lies over the folder this process started in.
    while :; do
      sleep 60 & wait $!
      if [ "$(stat -c %Y /backups/.last-good 2>/dev/null || echo 0)" -lt "$(due)" ]; then
        bash "$0" once || { say "BACKUP FAILED, trying again in 15 minutes"; sleep 840 & wait $!; }
      fi
    done ;;
  *) echo "usage: backup.sh once | daily | health | disk | check FILE | restore FILE" >&2; exit 2 ;;
esac
