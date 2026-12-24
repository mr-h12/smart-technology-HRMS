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

- A Linux virtual machine: 4 cores, 8 GB of memory, 80 GB of disk. Tried on Ubuntu Server 24.04, which has git, curl and openssl already.
- On Hyper-V: a generation 2 machine with the UEFI CA Secure Boot template, then in PowerShell `Set-VM -Name NAME -StaticMemory -AutomaticStartAction Start -AutomaticStopAction ShutDown`.
- A fixed address or name on the company network. The certificate is made for it, so choose it first.
- Ports 80 and 443 free on that machine. Do not forward them from the internet.
- Internet access while installing and updating (about 1 GB the first time).

Then prepare the machine:

1. Install Docker from its own repository: <https://docs.docker.com/engine/install/ubuntu/>, "Install using the apt repository". It starts with the machine by itself.
2. `sudo usermod -aG docker $USER`, then sign out and in. From here on use `deploy/hrms.sh` **without** `sudo`. Whoever is in this group has full rights on the machine.
3. Mount the backup disk. For a new, **empty** second disk (`lsblk` shows its name; formatting erases whatever is on it):
   ```
   sudo mkfs.ext4 -L hrms-backup /dev/sdX
   sudo mkdir /mnt/hrms-backup
   echo 'LABEL=hrms-backup /mnt/hrms-backup ext4 defaults,nofail 0 2' | sudo tee -a /etc/fstab
   sudo systemctl daemon-reload && sudo mount -a
   ```
   `nofail` lets the machine start even when that disk is dead.
4. The firewall `ufw` may be on (`sudo ufw allow OpenSSH` first), but it does not close 80 and 443: Docker opens them past it.

## Install

1. Get the code: `git clone` the repository, then `cd` into it. For a private repository, make a key on the server (`ssh-keygen -t ed25519`) and add its public half in GitHub under Settings → Deploy keys, without write access.
2. `deploy/hrms.sh init 192.168.1.50` (your address or name). It writes `deploy/.env` with new random secrets, and a certificate.
3. Open `deploy/.env` and set `BACKUP_DIR` to a folder on **another disk or computer**, mounted on this machine: `/mnt/hrms-backup` above.
4. **Copy `deploy/.env` and `deploy/certs/` to a safe place off the server.** Without `BACKUP_PASSPHRASE` no backup opens, and without `APP_KEY` the fingerprint device's key cannot be read. Nobody can recover them.
5. `deploy/hrms.sh update`, 10 to 20 minutes the first time. It builds, creates the tables and starts everything. Until the first account exists it also adds the usual day types (Friday, official holiday, sick, rest, absent) and residences.
6. `deploy/hrms.sh admin you@example.com "Your name"` creates the first developer account and asks for its password.
7. `deploy/hrms.sh licence` shows this server's code. Send it to the vendor and install the licence that comes back: `deploy/hrms.sh licence TEXT`. Without it the system locks after 14 days (see Licence).
8. Put `deploy/certs/ca.crt` (never `ca.key`) on each computer and phone as a trusted root certificate:
   - Windows: open the file → Install → Local Machine → Trusted Root Certification Authorities.
   - iPhone: open the file, install the profile, then Settings → General → About → Certificate Trust Settings → turn it on.
   - Android: Settings → Security → Install a certificate → CA certificate.
   - Mac: Keychain Access → System → add it → Always Trust.

9. `deploy/hrms.sh backup`, then `deploy/hrms.sh status`: it must show no WARNING. Restart the machine once and see that the system comes back by itself.

To move existing data to the new server, copy a backup into `BACKUP_DIR` (`sudo cp`) and use `restore`. The new `deploy/.env` needs the old server's `BACKUP_PASSPHRASE` and `APP_KEY`. The licence does not move: the new server has its own code and needs its own licence.

## Every day

| Command | What it does |
|---|---|
| `deploy/hrms.sh status` | services, last backups, certificate date, licence, free disk |
| `deploy/hrms.sh logs app` | the last lines of a service, live |
| `deploy/hrms.sh stop` / `start` | stop or start everything; no data is lost |

A service that crashes restarts by itself, and everything starts with the machine, after a power cut too. The exception: what you stopped with `stop` stays stopped until `start`, even over a restart of the machine.

## Backups

- Every day at `BACKUP_AT` (02:30 Cairo) one file, `hrms-DATE-TIME.backup`, holds the database and the uploaded files, encrypted with AES-256. Each file is opened and checked before it counts as good.
- Kept: the last `BACKUP_KEEP_DAYS` days (30), and the first backup of every month for good. Older daily files are deleted.
- If the machine was off at that hour, the missed backup is taken a minute after it starts. A failed one is tried again every 15 minutes until it works.
- `status` prints a WARNING when the last good backup is older than 26 hours, and when the backups are landing on the system's own disk (the backup disk is missing). They go on there meanwhile, and return to the backup disk as soon as it is mounted. **Nobody is messaged**, so look at `status` once a week.
- `deploy/hrms.sh backup` takes one now; `check FILE` opens one and lists its row counts.

**Restore:** `deploy/hrms.sh restore FILE`. It asks you to type RESTORE, backs up the current data, restores into a new database, compares the row count of every table, and only then switches over. The old data is kept on the server as `hrms_before_…` and `app-before-…`. People cannot use the system meanwhile.

Try a restore on another machine every three months. A backup nobody has restored is only a hope.

## Update

1. `git pull` on the approved branch, then `deploy/hrms.sh update`. It takes a backup first. Expect a short interruption at the end.
2. If the new version is bad and it had **no** new migrations, go back to the previous images:
   `docker tag hrms-app:previous hrms-app; docker tag hrms-web:previous hrms-web; deploy/hrms.sh start`
3. If it had migrations, also `restore` the backup that step 1 made.

## Licence

A licence is for one server (owner, 2026-12-24). The system checks it by itself; it never contacts the vendor or the internet for it.

- **No licence for this very server:** everything works for 14 days, under a notice on every page with the day it stops and the server's code. After that nobody can use the system, the sign-in included, until a licence is entered. It then works again within seconds.
- **The data is never touched.** The licence changes, hides or deletes nothing. The daily backup, `backup`, `check`, `restore`, the daily jobs and the fingerprint import go on, locked or not.
- **Installing:** `deploy/hrms.sh licence TEXT` tries the text first and changes nothing when it is not this server's licence. It writes `HRMS_LICENCE` in `deploy/.env` and restarts the app, which takes a few seconds. Copy the new `.env` to the safe place too.
- **The code stays the same** after a restart, an update, a new certificate or a `restore` on the same server. **It changes** when the system is set up on another machine, when the operating system is installed again, or when the database's volume is new (a new major version of PostgreSQL too). Ask the vendor for the new licence the same day; do not wait for the 14 days.
- **Tell the client before the handover**, in writing: what is licensed, the 14 days, and that the data stays theirs.

How it works: the code is a hash of the machine's id (`/etc/machine-id`) and the database cluster's own number. The vendor signs the client's name and that code with a private key (Ed25519) that is in no repository and on no server; the system holds the public key (`backend/config/licence.php`) and can only check. The start of the 14 days is a row in `licence_gaps`, and its beginning and end are in the audit log.

For whoever calls the API: `GET /api/v1/licence` is open like `/health` and returns `state` (`not_required`, `valid`, `grace` or `locked`), `server_code` and `locks_at` (UTC), never the client's name. While the state is `locked`, every other call answers 423 with the code `licence_required`.

## Certificate

It lasts 820 days. `deploy/hrms.sh certificate` makes a new one from the same authority, so the phones need nothing new. Run it also after changing `HRMS_HOST`.

## What this does not cover

- The disk itself is not encrypted: do that when installing the machine (LUKS).
- Whoever has administrator rights on the machine can read the data and copy the system. Keep that list short, with a named account for each person.
- The licence only tells one installation from another. What protects the data and the code is the encrypted disk and the short list of administrators above.
- Payslip emails stay in the log until the `MAIL_…` settings are filled in `deploy/.env`.
