-- ADSSU ROTC V2.1 additive migration
-- Source: V1.1 database.sql / V1.1 MySQL or MariaDB schema
-- Target: MySQL 8.0+ or MariaDB 10.5+
-- IMPORTANT:
--   1. Export a full database backup and back up rotc/uploads/cadet-photos first.
--   2. Select the existing rotc_attendance database in phpMyAdmin before import.
--   3. Run this migration ONCE only. It does not DROP, DELETE, or recreate existing records.
--   4. DDL statements auto-commit in MySQL/MariaDB; restore from the backup if an import is interrupted.
--   5. Existing V1.1 schedules are rostered using the cadets' current platoon assignments.
--      Past platoon assignments cannot be reconstructed if they were not previously logged.

USE rotc_attendance;
SET time_zone = '+08:00';

CREATE TABLE IF NOT EXISTS schema_migrations (
  migration_id VARCHAR(120) PRIMARY KEY,
  applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Cadet lifecycle: archive records rather than deleting them and their attendance history.
ALTER TABLE cadets
  ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0 AFTER photo_path,
  ADD COLUMN archived_at DATETIME NULL AFTER is_archived,
  ADD COLUMN archive_reason VARCHAR(255) NULL AFTER archived_at;

-- Account controls: disable logins without deleting the linked user or cadet.
ALTER TABLE users
  ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER must_change_password,
  ADD COLUMN locked_until DATETIME NULL AFTER is_active;

ALTER TABLE platoons
  ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER description;

-- Session controls are configured independently for each training activity.
ALTER TABLE training_schedules
  ADD COLUMN activity_type VARCHAR(40) NOT NULL DEFAULT 'Regular ROTC Training' AFTER activity_name,
  ADD COLUMN attendance_open_time TIME NULL AFTER start_time,
  ADD COLUMN grace_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 15 AFTER attendance_open_time,
  ADD COLUMN attendance_close_time TIME NULL AFTER end_time,
  ADD COLUMN session_status ENUM('Scheduled','Open','Closed','Cancelled') NOT NULL DEFAULT 'Scheduled' AFTER attendance_close_time,
  ADD COLUMN roster_is_complete TINYINT(1) NOT NULL DEFAULT 0 AFTER session_status,
  ADD COLUMN created_by INT NULL AFTER platoon_id,
  ADD COLUMN updated_at DATETIME NULL AFTER created_by,
  ADD KEY idx_schedule_status_date (session_status, training_date);

-- Session outcomes include approved excused absences.
ALTER TABLE attendance
  MODIFY COLUMN status ENUM('Present','Late','Absent','Excused') NOT NULL,
  ADD COLUMN first_in_at DATETIME NULL AFTER time_recorded,
  ADD COLUMN last_out_at DATETIME NULL AFTER first_in_at,
  ADD COLUMN correction_reason VARCHAR(500) NULL AFTER last_out_at,
  ADD COLUMN corrected_by INT NULL AFTER correction_reason,
  ADD COLUMN corrected_at DATETIME NULL AFTER corrected_by,
  ADD KEY idx_attendance_status_schedule (schedule_id, status);

-- Multiple selected platoons per session; an empty mapping with legacy platoon_id NULL means all active cadets.
CREATE TABLE IF NOT EXISTS schedule_platoons (
  schedule_id INT NOT NULL,
  platoon_id INT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (schedule_id, platoon_id),
  KEY idx_schedule_platoons_platoon (platoon_id, schedule_id),
  CONSTRAINT fk_schedule_platoons_schedule FOREIGN KEY (schedule_id) REFERENCES training_schedules(schedule_id) ON DELETE RESTRICT,
  CONSTRAINT fk_schedule_platoons_platoon FOREIGN KEY (platoon_id) REFERENCES platoons(platoon_id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Snapshot the expected roster for each session so future platoon transfers do not rewrite history.
CREATE TABLE IF NOT EXISTS session_roster (
  schedule_id INT NOT NULL,
  cadet_id INT NOT NULL,
  platoon_id_at_session INT NULL,
  added_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (schedule_id, cadet_id),
  KEY idx_session_roster_cadet (cadet_id, schedule_id),
  KEY idx_session_roster_platoon (schedule_id, platoon_id_at_session),
  CONSTRAINT fk_session_roster_schedule FOREIGN KEY (schedule_id) REFERENCES training_schedules(schedule_id) ON DELETE RESTRICT,
  CONSTRAINT fk_session_roster_cadet FOREIGN KEY (cadet_id) REFERENCES cadets(cadet_id) ON DELETE RESTRICT,
  CONSTRAINT fk_session_roster_platoon FOREIGN KEY (platoon_id_at_session) REFERENCES platoons(platoon_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Preserve current single-platoon schedule behavior as explicit mappings.
INSERT IGNORE INTO schedule_platoons (schedule_id, platoon_id)
SELECT schedule_id, platoon_id FROM training_schedules WHERE platoon_id IS NOT NULL;

-- V1.1 did not retain a session roster. Future/current sessions can be snapshotted from the current active cadet list;
-- older sessions are populated only with cadets proven by an attendance summary or scan log, to avoid inventing absences.
UPDATE training_schedules SET roster_is_complete=1 WHERE training_date >= CURDATE();
INSERT IGNORE INTO session_roster (schedule_id, cadet_id, platoon_id_at_session)
SELECT s.schedule_id, c.cadet_id, c.platoon_id
FROM training_schedules s
JOIN cadets c ON (s.platoon_id IS NULL OR c.platoon_id = s.platoon_id)
WHERE c.is_archived = 0 AND s.training_date >= CURDATE();
INSERT IGNORE INTO session_roster (schedule_id, cadet_id, platoon_id_at_session)
SELECT a.schedule_id, a.cadet_id, c.platoon_id
FROM attendance a JOIN training_schedules s ON s.schedule_id=a.schedule_id
JOIN cadets c ON c.cadet_id=a.cadet_id
WHERE s.training_date < CURDATE()
UNION
SELECT l.schedule_id, l.cadet_id, c.platoon_id
FROM attendance_logs l JOIN training_schedules s ON s.schedule_id=l.schedule_id
JOIN cadets c ON c.cadet_id=l.cadet_id
WHERE s.training_date < CURDATE();

-- Backfill historical IN / OUT timestamps from the append-only event log where available.
UPDATE attendance a
LEFT JOIN (
  SELECT schedule_id, cadet_id,
         MIN(CASE WHEN event_type = 'IN' THEN recorded_at END) AS first_in,
         MAX(CASE WHEN event_type = 'OUT' THEN recorded_at END) AS last_out
  FROM attendance_logs
  GROUP BY schedule_id, cadet_id
) l ON l.schedule_id = a.schedule_id AND l.cadet_id = a.cadet_id
SET a.first_in_at = COALESCE(a.first_in_at, l.first_in),
    a.last_out_at = COALESCE(a.last_out_at, l.last_out);

-- Treat already completed V1.1 training dates as closed. Future dates stay scheduled until Admin opens them.
UPDATE training_schedules
SET session_status = 'Closed'
WHERE training_date < CURDATE() AND session_status = 'Scheduled';

-- Cadet platoon transfer history. Existing history starts at the migration date; prior transfers are unknown.
CREATE TABLE IF NOT EXISTS cadet_platoon_history (
  history_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cadet_id INT NOT NULL,
  from_platoon_id INT NULL,
  to_platoon_id INT NULL,
  changed_by INT NULL,
  reason VARCHAR(255) NULL,
  changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_cadet_platoon_history (cadet_id, changed_at),
  CONSTRAINT fk_cadet_history_cadet FOREIGN KEY (cadet_id) REFERENCES cadets(cadet_id) ON DELETE RESTRICT,
  CONSTRAINT fk_cadet_history_from FOREIGN KEY (from_platoon_id) REFERENCES platoons(platoon_id) ON DELETE SET NULL,
  CONSTRAINT fk_cadet_history_to FOREIGN KEY (to_platoon_id) REFERENCES platoons(platoon_id) ON DELETE SET NULL,
  CONSTRAINT fk_cadet_history_user FOREIGN KEY (changed_by) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Announcement delivery supports all cadets, one/multiple platoons, or selected individuals.
CREATE TABLE IF NOT EXISTS announcements (
  announcement_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(160) NOT NULL,
  message TEXT NOT NULL,
  priority ENUM('Normal','Important','Urgent') NOT NULL DEFAULT 'Normal',
  audience_type ENUM('all','platoons','cadets') NOT NULL DEFAULT 'all',
  status ENUM('Draft','Scheduled','Published','Archived') NOT NULL DEFAULT 'Draft',
  publish_at DATETIME NULL,
  expires_at DATETIME NULL,
  created_by INT NULL,
  updated_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL,
  KEY idx_announcements_visibility (status, publish_at, expires_at),
  KEY idx_announcements_author (created_by, created_at),
  CONSTRAINT fk_announcement_creator FOREIGN KEY (created_by) REFERENCES users(user_id) ON DELETE SET NULL,
  CONSTRAINT fk_announcement_updater FOREIGN KEY (updated_by) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS announcement_platoons (
  announcement_id BIGINT UNSIGNED NOT NULL,
  platoon_id INT NOT NULL,
  PRIMARY KEY (announcement_id, platoon_id),
  CONSTRAINT fk_announcement_platoon_announcement FOREIGN KEY (announcement_id) REFERENCES announcements(announcement_id) ON DELETE CASCADE,
  CONSTRAINT fk_announcement_platoon_platoon FOREIGN KEY (platoon_id) REFERENCES platoons(platoon_id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS announcement_cadets (
  announcement_id BIGINT UNSIGNED NOT NULL,
  cadet_id INT NOT NULL,
  PRIMARY KEY (announcement_id, cadet_id),
  CONSTRAINT fk_announcement_cadet_announcement FOREIGN KEY (announcement_id) REFERENCES announcements(announcement_id) ON DELETE CASCADE,
  CONSTRAINT fk_announcement_cadet_cadet FOREIGN KEY (cadet_id) REFERENCES cadets(cadet_id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS announcement_reads (
  announcement_id BIGINT UNSIGNED NOT NULL,
  cadet_id INT NOT NULL,
  read_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (announcement_id, cadet_id),
  KEY idx_announcement_reads_cadet (cadet_id, read_at),
  CONSTRAINT fk_announcement_read_announcement FOREIGN KEY (announcement_id) REFERENCES announcements(announcement_id) ON DELETE CASCADE,
  CONSTRAINT fk_announcement_read_cadet FOREIGN KEY (cadet_id) REFERENCES cadets(cadet_id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- A cadet reports a wrong/missing attendance record; only Admin can approve and apply the change.
CREATE TABLE IF NOT EXISTS attendance_correction_requests (
  request_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  schedule_id INT NOT NULL,
  cadet_id INT NOT NULL,
  attendance_id INT NULL,
  original_status ENUM('Present','Late','Absent','Excused') NULL,
  requested_status ENUM('Present','Late','Absent','Excused') NOT NULL,
  reason VARCHAR(1000) NOT NULL,
  status ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  admin_note VARCHAR(1000) NULL,
  reviewed_by INT NULL,
  reviewed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL,
  KEY idx_correction_status_created (status, created_at),
  KEY idx_correction_cadet (cadet_id, created_at),
  CONSTRAINT fk_correction_schedule FOREIGN KEY (schedule_id) REFERENCES training_schedules(schedule_id) ON DELETE RESTRICT,
  CONSTRAINT fk_correction_cadet FOREIGN KEY (cadet_id) REFERENCES cadets(cadet_id) ON DELETE RESTRICT,
  CONSTRAINT fk_correction_attendance FOREIGN KEY (attendance_id) REFERENCES attendance(attendance_id) ON DELETE SET NULL,
  CONSTRAINT fk_correction_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Track successful administrator backup exports without storing backup files in the public web root.
CREATE TABLE IF NOT EXISTS backup_events (
  backup_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  created_by INT NULL,
  backup_type ENUM('SQL') NOT NULL DEFAULT 'SQL',
  file_name VARCHAR(180) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_backup_created (created_at),
  CONSTRAINT fk_backup_creator FOREIGN KEY (created_by) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Keep a small version ledger. This file is designed to be run once on V1.1.
INSERT IGNORE INTO schema_migrations (migration_id) VALUES ('20261222_v1_1_to_v2_1');

-- End of additive V1.1 -> V2.1 migration.
