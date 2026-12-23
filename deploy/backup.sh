#!/usr/bin/env bash
# Runs inside the backup and restore containers. One backup = one encrypted file: the database, the uploaded files and a manifest.
#   backup.sh once | daily | check FILE | restore FILE
set -euo pipefail
umask 077
cd /backups
say() { echo "$(date '+%F %T') $*"; }
crypt() { gpg --batch --quiet --yes --pinentry-mode loopback --passphrase-fd 3 "$@" 3<<<"$BACKUP_PASSPHRASE"; }
# Every table with its row count, in the order of its name.
counts() { psql -XAtq -d "$1" -c "select format('%I %s', table_name, (xpath('/row/c/text()', query_to_xml(format('select count(*) c from public.%I', table_name), false, true, '')))[1]) from information_schema.tables where table_schema='public' and table_type='BASE TABLE' order by table_name collate \"C\""; }
work=
cleanup() { [ -z "$work" ] || rm -rf -- "$work"; }
trap cleanup EXIT

unpack() { # FILE → $work/{db.dump,files.tar,tables.txt}, checked
  crypt --decrypt "$1" | tar -x -C "$work"
  (cd "$work" && sha256sum --quiet -c SHA256SUMS)
  pg_restore --list "$work/db.dump" >/dev/null
}

once() {
  export GNUPGHOME; work=$(mktemp -d); GNUPGHOME="$work/.gnupg"; mkdir "$GNUPGHOME"
  local file="hrms-$(date +%Y%m%d-%H%M%S).backup"
  pg_dump --format=custom --file="$work/db.dump"
  # The counts come from the dump's own copy of the data, so a write during the dump cannot make them differ.
  pg_restore --file=- --data-only "$work/db.dump" | awk '/^COPY public\./{t=$2; sub(/^public\./,"",t); n=0; c=1; next} c&&/^\\\.$/{print t, n; c=0; next} c{n++}' | LC_ALL=C sort >"$work/tables.txt"
  tar -cf "$work/files.tar" -C /storage app
  (cd "$work" && sha256sum db.dump files.tar tables.txt >SHA256SUMS)
  tar -c -C "$work" db.dump files.tar tables.txt SHA256SUMS | crypt --symmetric --cipher-algo AES256 --compress-algo none --output "$file.part"
  # Read it back before calling it good.
  mkdir "$work/check"; local dir=$work; work="$dir/check"; unpack "$file.part"; work=$dir
  mv "$file.part" "$file"
  touch .last-good
  # Keep the last BACKUP_KEEP_DAYS days, and the first backup of every month for good.
  local old month
  for old in hrms-[0-9]*.backup; do
    month=$(ls hrms-"${old:5:6}"*.backup | head -1)
    if [ "$old" != "$month" ] && [ -n "$(find "$old" -mtime +"$BACKUP_KEEP_DAYS")" ]; then rm -- "$old"; say "removed $old (older than $BACKUP_KEEP_DAYS days)"; fi
  done
  cleanup; work=
  say "backup ready: $file ($(du -h "$file" | cut -f1), $(wc -l <<<"$(ls hrms-*.backup)") kept)"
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
  daily)
    while :; do
      next=$(date -d "today $BACKUP_AT" +%s); now=$(date +%s)
      [ "$next" -gt "$now" ] || next=$(date -d "tomorrow $BACKUP_AT" +%s)
      say "next backup: $(date -d "@$next" '+%F %H:%M')"
      sleep $((next - now)) & wait $!
      # A failed run is retried after 15 minutes, three times; the container turns unhealthy at 26 hours without a good one.
      for try in 1 2 3; do bash "$0" once && break; say "BACKUP FAILED (try $try)"; sleep 900 & wait $!; done
    done ;;
  *) echo "usage: backup.sh once | daily | check FILE | restore FILE" >&2; exit 2 ;;
esac
