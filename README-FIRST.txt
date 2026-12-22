ADSSU ROTC ATTENDANCE & CADET MANAGEMENT SYSTEM V2.1 — QUICK START

This is the main project folder. It contains package.json, source-react, rotc, database.sql, and migrations\upgrade_v1_1_to_v2_1.sql.

IMPORTANT — DATABASE UPGRADE
- Existing V1.1 database: BACK UP FIRST, then import ONLY migrations\upgrade_v1_1_to_v2_1.sql into the existing rotc_attendance database. Run once only.
- New installation: import root database.sql into a NEW, EMPTY rotc_attendance database.
- NEVER import database.sql over an existing database with cadet, user, schedule, or attendance records.

EXISTING V1.1 UPGRADE
1. Export the database in phpMyAdmin and back up C:\xampp\htdocs\rotc (especially uploads\cadet-photos).
2. Extract V2.1 into a separate folder.
3. Select existing rotc_attendance in phpMyAdmin and import migrations\upgrade_v1_1_to_v2_1.sql.
4. From this project root, run npm.cmd install then npm.cmd run build, or use INSTALL-TO-XAMPP.bat.
5. Start Apache and MySQL, then open http://localhost/rotc/.
6. Sign in with existing accounts. Existing password hashes are preserved.

NEW INSTALLATION
1. Start XAMPP Apache and MySQL.
2. Create a NEW, EMPTY rotc_attendance database in phpMyAdmin.
3. Import root database.sql.
4. Run INSTALL-TO-XAMPP.bat.
5. Open http://localhost/rotc/.

REACT DEVELOPMENT MODE
1. Start Apache and MySQL in XAMPP.
2. From this folder (the one containing package.json), run npm.cmd install.
3. Run npm.cmd run dev.
4. Open http://localhost:5173 and keep PowerShell open.

ROLES
- Admin / S1 Personnel: stored as admin; one role, full system access.
- Cadet / User: stored as cadet; personal profile, QR ID, attendance, training, announcements, correction requests.

V2.1 HIGHLIGHTS
- Session-based attendance and configurable opening/cutoff/grace/closing rules.
- Multi-platoon session assignments and historical roster snapshots.
- QR IN/OUT, duplicate protection, Excused status, and reasoned corrections.
- Cadet archive/restore, bulk CSV registration, login controls, and platoon transfer history.
- Announcements to all cadets, multiple platoons, or selected cadets with read receipts.
- Cadet attendance correction requests and Admin review.
- Reports, CSV/print-to-PDF, audit history, and SQL backup download.
- Responsive Admin and Cadet portals; Philippine Standard Time dashboard clock.

Node.js 24 or newer is required for frontend development/build. The backend uses PHP and MySQL/MariaDB; there is no native Node SQLite database addon.

Read README.md and docs/V2.1-UPGRADE.md before migration or deployment.
