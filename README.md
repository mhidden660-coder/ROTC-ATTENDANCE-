# ADSSU ROTC Attendance & Cadet Management System — V2.1

V2.1 is a major upgrade to the existing ADSSU ROTC V1.1 application. It keeps the React/Vite frontend, PHP API, and MySQL/MariaDB database, while adding session-based attendance, multi-platoon training assignments, announcements, cadet correction requests, improved reporting, archival records, and safer administration. The interface retains the ADSSU institutional identity and is designed for phones, tablets, laptops, and desktop screens.

## Important: choose the correct SQL file

This release contains two different SQL scripts for two different purposes:

| File | Purpose | Existing data? |
|---|---|---|
| `migrations/upgrade_v1_1_to_v2_1.sql` | Upgrade an existing V1.1 database | **Preserves existing records. Use this for V1.1 upgrades.** |
| `database.sql` | Create a brand-new installation with demo records | **Destructive. New/empty database only.** |

**For an existing V1.1 installation, import only `migrations/upgrade_v1_1_to_v2_1.sql` into the existing `rotc_attendance` database. Never import `database.sql` over real records.** Back up the database and cadet photo folder first. The migration is designed to run once; MySQL/MariaDB DDL statements auto-commit, so do not blindly rerun it if an import is interrupted.

## Project structure

```text
ADSSU-ROTC-V2.1/
├── source-react/                         # Editable React frontend
├── rotc/                                 # PHP API and deployable app assets
│   ├── api/                              # Authentication and application endpoints
│   ├── assets/                           # Compiled frontend assets
│   └── uploads/cadet-photos/             # Cadet ID photos
├── database.sql                          # Fresh-install schema only
├── migrations/
│   └── upgrade_v1_1_to_v2_1.sql          # Additive V1.1 -> V2.1 migration
├── tests/                                # PHP and frontend tests
├── docs/V2.1-UPGRADE.md                  # Detailed upgrade guide
├── package.json                          # Single npm entry point
├── START-ROTC-DEV.bat                    # Windows React development launcher
└── INSTALL-TO-XAMPP.bat                  # Build and deploy into XAMPP htdocs
```

## Roles

There are exactly two application roles:

| Display name | Database role | Functions |
|---|---|---|
| **Admin / S1 Personnel** | `admin` | Full system management: dashboard, cadets, platoons, sessions, QR attendance, records, announcements, correction requests, reports, backup exports, audit, and settings. |
| **Cadet / User** | `cadet` | Own profile and QR ID, training schedule, attendance history, relevant announcements, correction requests, and account security. |

Admin and S1 are the same role. There is no separate S1 account role.

## V2.1 features

### Admin / S1

- Dashboard clock fixed to Philippine Standard Time (`Asia/Manila`), independent of the device time zone.
- Live database counts for active cadets and the selected training session, including Present, Late, Absent, Excused, and not-yet-recorded totals.
- Create session-based training activities with date, location, opening time, grace period, closing time, activity type, and one or multiple target platoons.
- Snapshot the expected cadet roster for each new session so a future platoon transfer does not rewrite the historical session roster.
- Open, close, and cancel eligible sessions. Closing a session finalizes rostered cadets without a valid attendance row as Absent. Sessions are not silently deleted.
- QR IN/OUT scanning, duplicate-scan protection, manual correction with a reason, and preserved event history.
- Cadet directory, profile/photo/QR/ID card, bulk CSV import, account enable/disable, one-time password reset, archive/restore, and reasoned platoon transfer.
- Platoon archive/restore rather than permanent deletion.
- Announcements for all cadets, multiple selected platoons, or selected individual cadets; Normal/Important/Urgent priority; draft, scheduled, published, and archived states; expiry; read receipts.
- Review and approve/reject cadet attendance correction requests. Absent requests are allowed only after a session is closed. Decisions are recorded and stale requests are rejected rather than overwriting newer attendance changes.
- Daily/session/platoon/cadet reports, filtered CSV and Excel export, browser Print / Save PDF, plus per-session Word and Excel formation workbooks built from the saved roster.
- Audit history and downloadable SQL backup. Backup files are downloaded to the administrator's device; restore should be performed from a protected backup through phpMyAdmin after taking another backup.

### Cadet / User

- Personal mobile-friendly dashboard, profile, and digital QR ID.
- Personal training schedule and historical attendance.
- Attendance percentage calculated only from completed sessions with a verified roster. Legacy V1.1 sessions with incomplete historical roster evidence are not used to invent past absences.
- Announcements targeted to all cadets, the cadet's current platoon, or that cadet individually; unread/read state.
- Submit an attendance correction request with the training session, requested status, and explanation. Only Admin can approve and apply it.
- Password management and account security.

## Attendance rules

Each training activity is a separate attendance session. A session can define an attendance opening time, start time, configurable grace period (default 15 minutes), closing time, assigned platoons, and status.

- **Present:** first valid IN scan is within the grace period.
- **Late:** first valid IN scan is after the grace period.
- **Absent:** no valid attendance after Admin closes the session and the roster is finalized.
- **Excused:** Admin-approved exemption.
- Duplicate IN/OUT events are blocked according to the attendance flow. All accepted IN/OUT events remain in the attendance log.
- Late counts as attended. Excused sessions are excluded from the attendance percentage denominator. The percentage is based on verified, completed session rosters only.

A session must be opened before scanning. Admin closes it to finalize absences. Do not mark absences while a session is still open.

## Windows / XAMPP installation

Requirements:

- XAMPP with Apache, PHP, and MySQL/MariaDB.
- Node.js 24 or newer for React development/build (the Node.js 26.13.0 version shown in the earlier user terminal satisfies this requirement).
- A modern browser with camera permission for QR scanning.

### Existing V1.1 installation (recommended upgrade path)

1. Stop using the app and export a full SQL backup from phpMyAdmin.
2. Back up `C:\xampp\htdocs\rotc`, especially `rotc\uploads\cadet-photos`.
3. Extract V2.1 into a separate working folder. Do not overwrite the old project folder yet.
4. In phpMyAdmin, select the existing `rotc_attendance` database and import **only** `migrations/upgrade_v1_1_to_v2_1.sql`.
5. Check the import result. The migration is a one-time script. If it stops partway through, do not rerun it blindly; restore the database backup or have the current schema reviewed before continuing.
6. In the extracted project root (the folder containing `package.json`), run `npm.cmd install` and `npm.cmd run build`, or double-click `INSTALL-TO-XAMPP.bat`.
7. The XAMPP installer copies the updated application into `C:\xampp\htdocs\rotc` and preserves additional destination files such as uploaded photos. Keep the old app-folder backup until local acceptance tests pass.
8. Start Apache and MySQL and open `http://localhost/rotc/`.
9. Sign in with your existing accounts. Existing Admin and Cadet passwords are preserved by the database migration.

The V2.1 migration does not drop or recreate existing cadet, user, training, or attendance tables. It adds columns/tables and backfills available historical details. V1.1 did not save a complete roster for past sessions, so historical rows that cannot be proven are deliberately not treated as verified absences or included in attendance percentage denominators.

### New installation only

1. Create a new empty database named `rotc_attendance` in phpMyAdmin.
2. Import root `database.sql` into that new database.
3. Run `INSTALL-TO-XAMPP.bat` from the project root.
4. Start Apache and MySQL and open `http://localhost/rotc/`.

Fresh-install demo credentials are documented in `docs/V2.1-UPGRADE.md`. Change any bootstrap passwords immediately. Never use demo credentials for a public deployment.

## React development mode

Start Apache and MySQL first. From the project root (the folder containing `package.json`):

```powershell
npm.cmd install
npm.cmd run dev
```

Open `http://localhost:5173` and keep the terminal open. Do not run npm from a parent Downloads folder or from `source-react`.

If Apache uses port 8080:

```powershell
$env:ROTC_APACHE_URL="http://localhost:8080"
npm.cmd run dev
```

## Build and deployment

From the project root:

```powershell
npm.cmd run build
```

Vite builds the React frontend into the deployable `rotc` folder. Alternatively, run `INSTALL-TO-XAMPP.bat`, which installs dependencies, builds, and copies the application. Back up the destination first. The installer does not import SQL or migrate the database.

## Security and operational cautions

- Passwords use PHP `password_hash` / `password_verify`.
- Login attempts are throttled, accounts can be disabled, and server-side role checks protect admin endpoints.
- State-changing requests use a CSRF token. Session cookies are HttpOnly and SameSite=Lax; Secure is enabled on HTTPS.
- Cadet archive disables ordinary login but retains attendance and audit history. Restore is an explicit Admin action.
- Cadet password resets generate one-time temporary credentials; the reset does not silently reactivate a disabled account.
- SQL backup downloads contain sensitive cadet and attendance data. Store them securely and do not place them in a public web directory.
- The bundled XAMPP defaults (`root` with a blank local password) are for local development only. For shared hosting, use a restricted database account, HTTPS, server hardening, and tested backups.
- QR attendance does not prove physical identity by itself. For formal use, retain appropriate staff oversight and procedures to prevent proxy scanning.

This is a user-maintained project template, not an officially authorized Philippine Army or university system. Obtain organizational approval, privacy review, and deployment authorization before using real cadet information operationally.

## Tests and validation

From the project root:

```powershell
npm.cmd test
npm.cmd run test:php
npm.cmd run build
```

Tests cover selected frontend utilities, attendance state transitions, search, and database schema/migration requirements. They do not replace live MySQL import testing, real camera testing, mobile-device acceptance testing, or restore drills.
