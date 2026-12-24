# Running the system on the company server

Everything is in `deploy/`; one command, `deploy/hrms.sh`, does the work. `docker-compose.yml` in the root stays for development only.

## What runs

| Service | Work |
|---|---|
| `web` | nginx: HTTPS, the built frontend, and the only open ports (80 redirects to 443) |
| `app` | the API, without root rights; the year report has its own two processes so it cannot block the screens |
| `worker`, `worker-pdf`, `scheduler` | alerts and emails, PDFs, daily jobs |
| `postgres`, `redis` | data; reachable only from the other services |
| `backup` | one encrypted backup a day |

The code is inside the images: editing a file on the server changes nothing until `hrms.sh update`.

## Before you start

- A Linux virtual machine: 4 cores, 8 GB of memory, 80 GB of disk, Docker with the compose and buildx plugins, git, curl, openssl.
- A fixed address or name on the company network. The certificate is made for it, so choose it first.
- Ports 80 and 443 free on that machine. Do not forward them from the internet.
- Internet access while installing and updating.

## Install

1. Get the code: `git clone` the repository, then `cd` into it.
2. `deploy/hrms.sh init 192.168.1.50` (your address or name). It writes `deploy/.env` with new random secrets, and a certificate.
3. Open `deploy/.env` and set `BACKUP_DIR` to a folder on **another disk or computer**, mounted on this machine.
4. **Copy `deploy/.env` and `deploy/certs/` to a safe place off the server.** Without `BACKUP_PASSPHRASE` no backup opens, and without `APP_KEY` the fingerprint device's key cannot be read. Nobody can recover them.
5. `deploy/hrms.sh update`. It builds, creates the tables and starts everything. Until the first account exists it also adds the usual day types (Friday, official holiday, sick, rest, absent) and residences.
6. `deploy/hrms.sh admin you@example.com "Your name"` creates the first developer account and asks for its password.
7. Put `deploy/certs/ca.crt` (never `ca.key`) on each computer and phone as a trusted root certificate:
   - Windows: open the file → Install → Local Machine → Trusted Root Certification Authorities.
   - iPhone: open the file, install the profile, then Settings → General → About → Certificate Trust Settings → turn it on.
   - Android: Settings → Security → Install a certificate → CA certificate.
   - Mac: Keychain Access → System → add it → Always Trust.

To move existing data to the new server, copy a backup into `BACKUP_DIR` and use `restore`. The new `deploy/.env` needs the old server's `BACKUP_PASSPHRASE` and `APP_KEY`.

## Every day

| Command | What it does |
|---|---|
| `deploy/hrms.sh status` | services, last backups, certificate date, free disk |
| `deploy/hrms.sh logs app` | the last lines of a service, live |
| `deploy/hrms.sh stop` / `start` | stop or start everything; no data is lost |

A service that crashes restarts by itself, and everything starts with the machine as long as Docker does (`systemctl enable docker`).

## Backups

- Every day at `BACKUP_AT` (02:30 Cairo) one file, `hrms-DATE-TIME.backup`, holds the database and the uploaded files, encrypted with AES-256. Each file is opened and checked before it counts as good.
- Kept: the last `BACKUP_KEEP_DAYS` days (30), and the first backup of every month for good. Older daily files are deleted.
- A failed backup is tried again up to three times, 15 minutes apart. `status` shows `backup` as `unhealthy` when the last good one is older than 26 hours. **Nobody is messaged**, so look at `status` once a week.
- `deploy/hrms.sh backup` takes one now; `check FILE` opens one and lists its row counts.

**Restore:** `deploy/hrms.sh restore FILE`. It asks you to type RESTORE, backs up the current data, restores into a new database, compares the row count of every table, and only then switches over. The old data is kept on the server as `hrms_before_…` and `app-before-…`. People cannot use the system meanwhile.

Try a restore on another machine every three months. A backup nobody has restored is only a hope.

## Update

1. `git pull` on the approved branch, then `deploy/hrms.sh update`. It takes a backup first. Expect a short interruption at the end.
2. If the new version is bad and it had **no** new migrations, go back to the previous images:
   `docker tag hrms-app:previous hrms-app; docker tag hrms-web:previous hrms-web; deploy/hrms.sh start`
3. If it had migrations, also `restore` the backup that step 1 made.

## Certificate

It lasts 820 days. `deploy/hrms.sh certificate` makes a new one from the same authority, so the phones need nothing new. Run it also after changing `HRMS_HOST`.

## What this does not cover

- The disk itself is not encrypted: do that when installing the machine (LUKS).
- Whoever has administrator rights on the machine can read the data and copy the system. Keep that list short, with a named account for each person.
- Payslip emails stay in the log until the `MAIL_…` settings are filled in `deploy/.env`.
