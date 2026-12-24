#!/usr/bin/env bash
# The one command for the server. See docs/deployment.md.
#   init HOST        first time: writes deploy/.env with new random secrets and a certificate for HOST (a name or an IP)
#   update           backs up, builds the current code, migrates, restarts and checks. The first run installs.
#   admin EMAIL NAME creates the first developer account (asks for the password)
#   certificate      a new certificate for HRMS_HOST from the same authority
#   licence [TEXT]   this server's code and licence, or installs the licence the vendor sent for that code
#   backup | check FILE | restore FILE | status | logs [SERVICE] | stop | start
set -euo pipefail
umask 077
cd "$(dirname "$0")"
# A Mac (trial runs) has no machine id; its database's own number still tells it from another server.
[ -f /etc/machine-id ] || export HRMS_MACHINE_ID=/dev/null
die() { echo "ERROR: $*" >&2; exit 1; }
step() { echo; echo "==> $*"; }
dc() { docker compose -f compose.yml "$@"; }
ready() { [ -f .env ] || die "run first: deploy/hrms.sh init HOST"; }
value() { grep -E "^$1=" .env | tail -1 | cut -d= -f2-; }
image() { docker image inspect -f '{{.Id}}' "$1" 2>/dev/null || true; }
licence() { dc exec -T app php artisan licence:check "$@"; }
healthy() {
  local port; port=$(value HTTPS_PORT); port=${port:-443}
  for _ in $(seq 60); do curl -fsSk -o /dev/null "https://127.0.0.1:$port/api/v1/health" 2>/dev/null && return; sleep 2; done
  return 1
}

certificate() { # a private authority for this company, and a certificate for HOST signed by it
  local host=$1 san="DNS:$1"
  [[ $host =~ ^[0-9]+(\.[0-9]+){3}$ ]] && san="IP:$host"
  mkdir -p certs
  if [ ! -f certs/ca.key ]; then
    printf '[req]\ndistinguished_name=d\nx509_extensions=v\nprompt=no\n[d]\nCN=Smart Technology HRMS CA\n[v]\nbasicConstraints=critical,CA:true,pathlen:0\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\n' >certs/ca.cnf
    openssl req -x509 -newkey rsa:3072 -nodes -sha256 -days 3650 -config certs/ca.cnf -keyout certs/ca.key -out certs/ca.crt 2>/dev/null
  fi
  openssl req -newkey rsa:2048 -nodes -sha256 -subj "/CN=$host" -keyout certs/server.key -out certs/server.csr 2>/dev/null
  printf 'basicConstraints=CA:false\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\nsubjectAltName=%s\n' "$san" >certs/server.ext
  # 820 days: iPhones refuse a longer one.
  openssl x509 -req -sha256 -days 820 -in certs/server.csr -CA certs/ca.crt -CAkey certs/ca.key -CAcreateserial -extfile certs/server.ext -out certs/server.crt 2>/dev/null
  cat certs/ca.crt >>certs/server.crt
  echo "Certificate for $host written. Install deploy/certs/ca.crt on every phone and computer that opens the system."
}

cmd=${1:-}; shift || true
case "$cmd" in
  init)
    host=${1:?usage: hrms.sh init HOST}
    [ ! -f .env ] || die ".env already exists. It holds the passwords of the running system, so it is not replaced."
    {
      echo "# Secrets of this server. Keep a copy OFF the server: without BACKUP_PASSPHRASE and APP_KEY a backup cannot be used."
      echo "HRMS_HOST=$host"
      echo "APP_NAME=\"Smart Tech HRMS\""
      echo "APP_KEY=base64:$(openssl rand -base64 32)"
      echo "DB_PASSWORD=$(openssl rand -hex 24)"
      echo "REDIS_PASSWORD=$(openssl rand -hex 24)"
      echo "BACKUP_PASSPHRASE=$(openssl rand -hex 24)"
      echo "# A folder on ANOTHER disk or computer is what saves you when this disk dies."
      echo "BACKUP_DIR=./backups"
      echo "BACKUP_AT=02:30"
      echo "BACKUP_KEEP_DAYS=30"
      echo "HTTP_PORT=80"
      echo "HTTPS_PORT=443"
      echo "# The containers' own network: change it only if the company already uses these addresses."
      echo "DOCKER_SUBNET=10.87.60.0/24"
      echo "# Payslip emails stay in the log until these are set."
      echo "MAIL_MAILER=log"
      echo "# Written by: deploy/hrms.sh licence TEXT"
      echo "HRMS_LICENCE="
    } >.env
    mkdir -p backups
    certificate "$host"
    echo "deploy/.env written. Next: deploy/hrms.sh update" ;;
  certificate) ready; certificate "$(value HRMS_HOST)"; dc up -d --force-recreate --no-deps web ;;
  update)
    ready
    if [ -n "$(dc ps -q app 2>/dev/null)" ]; then step "Backup before the update"; dc run --rm --no-deps backup once; fi
    step "Build"
    docker build -q -t hrms-php ../docker/php >/dev/null
    for t in app web; do
      # Tagged before the build: an image without a tag may be gone after it.
      ! docker image inspect "hrms-$t" >/dev/null 2>&1 || docker tag "hrms-$t" "hrms-$t:old"
      docker build -q --provenance=false --target "$t" -t "hrms-$t" -f Dockerfile .. >/dev/null
      # Running update again on the same code must not lose the version to go back to.
      if [ -n "$(image "hrms-$t:old")" ] && [ "$(image "hrms-$t:old")" != "$(image "hrms-$t")" ]; then docker tag "hrms-$t:old" "hrms-$t:previous"; fi
    done
    step "Database"
    dc up -d postgres redis
    dc run --rm app php artisan migrate --force
    # A new system starts with the usual day types and residences. Once it has an account they are HR's to change, so never again.
    if [ "$(dc exec -T postgres psql -U hrms -Atc 'select exists (select from users)')" = f ]; then dc run --rm app php artisan db:seed --force; fi
    step "Start"
    dc up -d --remove-orphans
    healthy || { dc ps; die "the system did not answer. See: deploy/hrms.sh logs app"; }
    dc ps --format 'table {{.Service}}\t{{.Status}}'
    echo; licence
    echo "Ready: https://$(value HRMS_HOST)" ;;
  admin) ready; dc exec app php artisan identity:create-user "${1:?EMAIL}" --name="${2:?NAME}" --role=developer ;;
  licence)
    ready
    if [ -n "${1:-}" ]; then
      licence "$1" || die "nothing changed"
      { grep -v '^HRMS_LICENCE=' .env; echo "HRMS_LICENCE=$1"; } >.env.new && mv .env.new .env
      dc up -d
      healthy || die "the system did not answer. See: deploy/hrms.sh logs app"
    fi
    licence ;;
  backup) ready; dc run --rm --no-deps backup once ;;
  check) ready; dc run --rm --no-deps backup check "$(basename "${1:?FILE}")" ;;
  restore)
    ready; file=$(basename "${1:?FILE}")
    echo "This replaces the data now in the system with $file. The current data is backed up first and also kept aside."
    read -r -p "Type RESTORE to go on: " answer; [ "$answer" = RESTORE ] || die "stopped, nothing changed"
    step "Backup of the current data"; dc run --rm --no-deps backup once
    step "Stop the system"; dc stop web app worker worker-pdf scheduler backup
    trap 'echo; echo "==> Start again"; dc up -d' EXIT
    step "Restore"; dc run --rm --no-deps restore restore "$file"
    dc run --rm app php artisan migrate --force
    dc run --rm app php artisan cache:clear ;;
  status)
    ready; dc ps -a --format 'table {{.Service}}\t{{.Status}}'; echo
    dir=$(value BACKUP_DIR); echo "Last backups:"; ls -1t "${dir:-./backups}" | head -3
    echo "Certificate: $(openssl x509 -enddate -noout -in certs/server.crt)"
    licence || true
    df -h . | tail -1 | awk '{print "Disk: " $4 " free (" $5 " used)"}' ;;
  logs) ready; dc logs --tail=200 -f "$@" ;;
  stop) ready; dc stop ;;
  start) ready; dc up -d ;;
  *) sed -n '2,8p' "$(basename "$0")"; exit 2 ;;
esac
