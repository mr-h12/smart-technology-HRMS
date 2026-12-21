# Fingerprint device link (design, draft)

Date: 2026-11-29. Status: draft; the owner's decisions are recorded below (2026-11-29), F6 and F7 wait for the client. It extends the fingerprint import
(`docs/superpowers/specs/2026-11-17-fingerprint-import-design.md`, built on `feature/fingerprint-import`) and reuses its matching,
reduction and statuses. Until now a live device connection was out of scope (`CLAUDE.md`, Working agreement); the owner added it
on 2026-11-29, which changes that line and needs the client's agreement.

## ملخص للمالك
- السيستم يسحب البصمات من جهاز ZKTeco على شبكة المكتب كل 15 دقيقة، وفيه زرار «سحب الآن» لـHR.
- اليوم الجديد أو اللي البصمة نفسها كتبته قبل كده يتحفظ لوحده. اليوم اللي HR أو مدير الموقع كتبه، أو يوم الإجازة، ما يتغيرش: يستنى في قائمة «أيام بصمة تنتظر المراجعة»، وHR يوصلها جرس.
- رفع الملف يفضل زي ما هو، احتياطي لو الجهاز أو الشبكة وقعوا.
- عنوان الجهاز وتشغيل الربط وإيقافه للـDeveloper بس؛ HR تشوف الحالة وآخر سحب.
- السيستم بيقرا من الجهاز بس: عمره ما يمسح بصمات من الجهاز ولا يغيّر فيه حاجة.

## Owner decisions (2026-11-29)
1. **Device:** ZKTeco (the export's columns match). The exact model and firmware are a client question (F6).
2. **Network:** the HRMS server runs on the company's office network and pulls from the device (the device's TCP/UDP port, 4370 by default). No push or cloud mode.
3. **Saving:** automatic for `new` and `refresh` days; `conflict` and `leave` days wait for HR, exactly as the file preview's ticks.
4. **File upload stays** beside the link.
5. **Every 15 minutes**, plus «سحب الآن» for HR.
6. **Developer only** sets the device address and turns the link on or off; HR sees the status.
7. **HR's notice:** one bell notice per pull that leaves days waiting, and the waiting list.
8. **Protocol:** a small composer package for the ZKTeco protocol. The owner sees its name, version and maintenance state before it is added (`AGENTS.md`-style rule: no major dependency without approval). Reviewed 2026-11-29 (source read, nothing run; none is an official ZKTeco SDK):
   - **Proposed: `msaied/zkteco` v0.2.2** (MIT, PHP ^8.3, only `ext-iconv`; a framework-free core, 58 Pest tests with CI, reads verified on a real MB2000/ID). Pinned to the exact version, its Laravel bridge kept out (`dont-discover`), and the adapter calls only the read methods (attendance, users, device time). Risks: TCP only (no UDP), one maintainer, no commit since 2026-06-28, one open issue «MB560-vl not connecting».
   - Fallback: `coding-libs/zkteco-php` v0.0.35 (MIT, the most used: about 16k downloads; UDP only; one test; its `Ping` helper runs a shell `ping`, which the adapter would never call).
   - Rejected: `hafizasifali/zkteco-php` (no tagged release), `0mithun/php-zkteco` and `taha-rafi/php-zkteco` (few tests, little use).
   - The device model (F6) decides: a device that answers TCP takes the proposed package, a UDP-only one the fallback. Both sit behind `PunchSourceInterface`, so switching touches one adapter.
9. **A kept day** stays kept until a new punch arrives for it.
10. **Failures:** one notice to HR and the Developer after an hour of failed pulls.
11. **Comm key:** the Developer types it; stored encrypted, never shown or logged.
12. **One device** now.

## Design
### Reading the device
- `Attendance/Domain/Contracts/PunchSourceInterface.php`: `punchesSince(?string $after): array{punches: list<Punch>, users: int}` returning the device's attendance log as `Punch` values (device user ID, the user's name stored on the device, local date and time). The ZKTeco adapter in `Attendance/Infrastructure/` wraps the package; tests use a fake.
- The device's name for a user is matched to `employees.fingerprint_name` exactly as the file's column C is (FP-2), so HR keeps one name per person for both ways in.
- Read only: no clear-log, no user or time writes to the device.
- Times are the device's local clock, taken as Africa/Cairo, as the file's are. A device clock off by minutes changes lateness; the status page shows the device's time beside the server's so HR can see drift.

### Storing punches
- New table `fingerprint_punches`: `id` (uuid7), `device_user_id` int, `device_name` text, `date` date, `time` time, `origin` (`device` | `file`), `pulled_at` timestamptz, unique (`device_user_id`, `date`, `time`). A repeat pull inserts nothing new (`insert … on conflict do nothing`), so pulls are idempotent and the raw log is kept for review. The file upload keeps working as today and does not write this table (builder's call: no change to the built import).
- No pruning in this step (builder's call).

### Turning punches into days
- After each pull, every person-day that gained a punch is planned with the import's rules (`FingerprintImport`'s status table), from all stored punches of that person-day, and the same refresh merge (a refresh never clears a stored time).
- `new` and `refresh` are written through `AttendanceDays::writeCell()` with source `fingerprint`, HR's scope, one transaction per pull, as the file's confirm.
- `conflict` and `leave` are not written; they show in the waiting list. `locked` and `not_office` are skipped.
- **The waiting list** («أيام بصمة تنتظر المراجعة», under the attendance import's «ملف البصمة» tab, HR with `attendance.edit.all`): every person-day whose status is `conflict` or `leave` now, with the same columns and ticks as the file preview. «استبدال» writes it at the version HR saw; «إبقاء» stores HR's keep so the day stops showing until a new punch arrives for it (owner, 2026-11-29). New table `fingerprint_day_keeps` (employee, date, the stored day's version kept).

### Schedule, button and failures
- `attendance:pull-fingerprints` every 15 minutes (Africa/Cairo) on the `maintenance` queue, 3 tries with backoff 60 s / 300 s, one run at a time (a lock), skipped while the link is off.
- «سحب الآن»: `POST /api/v1/attendance/fingerprint-device/pull`, HR (`attendance.view.all` and `attendance.edit.all`), queues the same job and answers at once.
- Status: `GET /api/v1/attendance/fingerprint-device`: on or off, last successful pull time, last error code, punches stored, device time, unmatched device names (as the file preview lists them).
- A failed pull is logged (`attendance.fingerprint_pull_failed`) with no personal data. After 4 failed pulls in a row (one hour) HR and the Developer get one bell notice, then none until a pull succeeds (owner, 2026-11-29).

### Settings and permission
- Settings (Developer only, developer console): `fingerprint_device_enabled` (default off), `fingerprint_device_host`, `fingerprint_device_port` (4370), `fingerprint_device_protocol` (`tcp` | `udp`).
- The device's communication key, if the client set one: typed by the Developer in the console, stored encrypted (Laravel `encrypted` cast), never returned by the API or logged (owner, 2026-11-29).
- New permission `fingerprint_device.manage.all`, granted to the Developer only (by permission, never by role name). The two HR routes use the existing attendance permissions.

### Not in this step
- Push/ADMS or cloud mode, several devices (owner, 2026-11-29: one device now; a `device` column can come later), enrolling users on the device, setting its clock, deleting its log.

## Builder's calls while building (2026-11-29)
- The device's settings and status live in their own one-row table `fingerprint_devices`, not in `settings`, so the encrypted key can never reach the settings API or cache. Its changes write one audit row with whether a key is set, never the key.
- A pull is one try, not three: a failed pull is counted and the next 15-minute pull is the retry; the job is unique so «سحب الآن» during a pull adds nothing; the button is limited to 6 presses a minute.
- The waiting list looks back 120 days (about four office periods).
- A record whose device user ID is not a positive number is skipped and counted; a user with no name on the device is named by their ID, so they show as unmatched.

## Tests and verification
- Unit and feature tests with a fake `PunchSourceInterface`: idempotent pulls, auto-write of new and refresh, conflict and leave waiting, keep and replace, the lock, link off, failures and the notice rule, permissions.
- The adapter cannot be proven here: **verification on the real device stays pending** until it is run on the office network (E3). Before go-live: back up the database, run one pull against the device with the link on in a test copy, compare a day with the file export.

## Client questions to add (`docs/client-questions.md`)
- **F6.** Device model and firmware, its IP on the office network, and whether a communication key is set.
- **F7.** The live link changes the agreed scope (it was out of the 4 months): the client agrees, and the server will run on the office network.
