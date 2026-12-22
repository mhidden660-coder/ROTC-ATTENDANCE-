-- ADSSU ROTC ATTENDANCE & CADET MANAGEMENT SYSTEM | V2.1 FRESH-INSTALL SCHEMA
-- IMPORTANT: FRESH INSTALL ONLY. This script DROPS and recreates application
-- tables and inserts fictional sample records. It will DELETE existing records.
-- Do not import this file over an existing/live database.
--
-- For an existing V1.1 installation, use migrations/upgrade_v1_1_to_v2_1.sql
-- after a complete database and cadet-photo backup. That migration is additive,
-- preserves existing records, and is designed to be run once only.
--
-- Import this file only into a NEW, EMPTY rotc_attendance database.
-- The application uses exactly two roles: 'admin' (displayed as Admin / S1 Personnel)
-- and 'cadet'. Admin and S1 are the SAME role; there is no separate S1 role.
CREATE DATABASE IF NOT EXISTS rotc_attendance CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE rotc_attendance;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS audit_logs;
DROP TABLE IF EXISTS login_attempts;
DROP TABLE IF EXISTS attendance_logs;
DROP TABLE IF EXISTS attendance;
DROP TABLE IF EXISTS training_schedules;
DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS cadets;
DROP TABLE IF EXISTS platoons;
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE platoons (
  platoon_id   INT AUTO_INCREMENT PRIMARY KEY,
  platoon_name VARCHAR(50) NOT NULL UNIQUE,
  description  VARCHAR(150) NULL
) ENGINE=InnoDB;

CREATE TABLE cadets (
  cadet_id    INT AUTO_INCREMENT PRIMARY KEY,
  student_id  VARCHAR(30)  NOT NULL UNIQUE,
  first_name  VARCHAR(60)  NOT NULL,
  last_name   VARCHAR(60)  NOT NULL,
  course      VARCHAR(60)  NOT NULL,
  year_level  TINYINT      NOT NULL,
  contact_no  VARCHAR(20)  NULL,
  address     VARCHAR(255) NULL,
  email       VARCHAR(120) NULL,
  facebook    VARCHAR(255) NULL,
  photo_path  VARCHAR(255) NULL,
  platoon_id  INT          NULL,
  qr_code     VARCHAR(60)  NOT NULL UNIQUE,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cadet_platoon FOREIGN KEY (platoon_id) REFERENCES platoons(platoon_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE users (
  user_id       INT AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(50)  NOT NULL UNIQUE,
  password_hash VARCHAR(255) NULL,
  role          ENUM('admin','cadet') NOT NULL,
  cadet_id      INT NULL UNIQUE,
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  CONSTRAINT fk_user_cadet FOREIGN KEY (cadet_id) REFERENCES cadets(cadet_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE training_schedules (
  schedule_id   INT AUTO_INCREMENT PRIMARY KEY,
  activity_name VARCHAR(100) NOT NULL,
  training_date DATE         NOT NULL,
  start_time    TIME         NOT NULL,
  end_time      TIME         NOT NULL,
  location      VARCHAR(100) NULL,
  platoon_id    INT          NULL COMMENT 'NULL means all platoons',
  KEY idx_schedule_date_time (training_date, start_time),
  KEY idx_schedule_platoon_date (platoon_id, training_date),
  CONSTRAINT fk_schedule_platoon FOREIGN KEY (platoon_id) REFERENCES platoons(platoon_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE attendance (
  attendance_id INT AUTO_INCREMENT PRIMARY KEY,
  schedule_id   INT NOT NULL,
  cadet_id      INT NOT NULL,
  status        ENUM('Present','Late','Absent') NOT NULL,
  method        ENUM('QR','Manual') NOT NULL DEFAULT 'QR',
  time_recorded DATETIME NOT NULL,
  UNIQUE KEY uq_schedule_cadet (schedule_id, cadet_id),
  KEY idx_attendance_cadet (cadet_id, schedule_id),
  CONSTRAINT fk_att_schedule FOREIGN KEY (schedule_id) REFERENCES training_schedules(schedule_id) ON DELETE CASCADE,
  CONSTRAINT fk_att_cadet    FOREIGN KEY (cadet_id)    REFERENCES cadets(cadet_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Append-only check-in/check-out history. The attendance table above remains
-- the one-row Present/Late/Absent summary for each cadet and training session.
CREATE TABLE attendance_logs (
  log_id       BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  schedule_id  INT NOT NULL,
  cadet_id     INT NOT NULL,
  event_type   ENUM('IN','OUT') NOT NULL,
  source       ENUM('QR','Manual') NOT NULL DEFAULT 'QR',
  recorded_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  recorded_by  INT NULL,
  KEY idx_attendance_logs_session_cadet (schedule_id, cadet_id, log_id),
  KEY idx_attendance_logs_recorded_at (recorded_at),
  KEY idx_attendance_logs_cadet (cadet_id, recorded_at),
  CONSTRAINT fk_attlog_schedule FOREIGN KEY (schedule_id) REFERENCES training_schedules(schedule_id) ON DELETE CASCADE,
  CONSTRAINT fk_attlog_cadet FOREIGN KEY (cadet_id) REFERENCES cadets(cadet_id) ON DELETE CASCADE,
  CONSTRAINT fk_attlog_user FOREIGN KEY (recorded_by) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE login_attempts (
  attempt_id BIGINT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(80) NOT NULL,
  ip_address VARCHAR(45) NOT NULL,
  success TINYINT(1) NOT NULL DEFAULT 0,
  attempted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_login_attempt_guard (username, ip_address, success, attempted_at)
) ENGINE=InnoDB;

CREATE TABLE audit_logs (
  audit_id BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  action VARCHAR(40) NOT NULL,
  entity_type VARCHAR(40) NOT NULL,
  entity_id INT NULL,
  details_json LONGTEXT NULL,
  ip_address VARCHAR(45) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_audit_created (created_at),
  KEY idx_audit_user (user_id, created_at),
  CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ---------- Sample data ----------

INSERT INTO platoons (platoon_name, description) VALUES
  ('Alpha','First platoon'),
  ('Bravo','Second platoon'),
  ('Charlie','Third platoon');

INSERT INTO cadets (student_id, first_name, last_name, course, year_level, contact_no, platoon_id, qr_code) VALUES
  ('2024-0001','Juan','Dela Cruz','BSIT',2,'09171234501',1,'ADSSU-ROTC-2024-0001'),
  ('2024-0002','Maria','Santos','BSIT',2,'09171234502',1,'ADSSU-ROTC-2024-0002'),
  ('2024-0003','Jose','Reyes','BSED',2,'09171234503',1,'ADSSU-ROTC-2024-0003'),
  ('2024-0004','Ana','Garcia','BSA',2,'09171234504',1,'ADSSU-ROTC-2024-0004'),
  ('2024-0005','Mark','Bautista','BSIT',1,'09171234505',2,'ADSSU-ROTC-2024-0005'),
  ('2024-0006','Grace','Mendoza','BSIT',1,'09171234506',2,'ADSSU-ROTC-2024-0006'),
  ('2024-0007','Paulo','Ramos','BSCrim',1,'09171234507',2,'ADSSU-ROTC-2024-0007'),
  ('2024-0008','Kristine','Flores','BSED',1,'09171234508',2,'ADSSU-ROTC-2024-0008'),
  ('2024-0009','Daniel','Castillo','BSA',3,'09171234509',3,'ADSSU-ROTC-2024-0009'),
  ('2024-0010','Angela','Torres','BSIT',3,'09171234510',3,'ADSSU-ROTC-2024-0010'),
  ('2024-0011','Rico','Villanueva','BSCrim',3,'09171234511',3,'ADSSU-ROTC-2024-0011'),
  ('2024-0012','Jasmine','Aquino','BSED',3,'09171234512',3,'ADSSU-ROTC-2024-0012');

-- Passwords are NULL here on purpose: first login stores a secure hash and must_change_password=1 forces a reset.
-- Default passwords: admin -> admin123 | cadets -> their own Student ID

INSERT INTO users (username, password_hash, role, cadet_id, must_change_password) VALUES
  ('admin', NULL, 'admin', NULL, 1),
  ('2024-0001', NULL, 'cadet', 1, 1),
  ('2024-0002', NULL, 'cadet', 2, 1),
  ('2024-0003', NULL, 'cadet', 3, 1),
  ('2024-0004', NULL, 'cadet', 4, 1),
  ('2024-0005', NULL, 'cadet', 5, 1),
  ('2024-0006', NULL, 'cadet', 6, 1),
  ('2024-0007', NULL, 'cadet', 7, 1),
  ('2024-0008', NULL, 'cadet', 8, 1),
  ('2024-0009', NULL, 'cadet', 9, 1),
  ('2024-0010', NULL, 'cadet', 10, 1),
  ('2024-0011', NULL, 'cadet', 11, 1),
  ('2024-0012', NULL, 'cadet', 12, 1);

INSERT INTO training_schedules (activity_name, training_date, start_time, end_time, location, platoon_id) VALUES
  ('Orientation and Formation','2026-11-14','06:00:00','09:00:00','ADSSU Oval',NULL),
  ('Drill and Ceremony','2026-11-21','06:00:00','09:00:00','ADSSU Oval',NULL),
  ('Physical Fitness Training','2026-11-28','06:00:00','09:00:00','ADSSU Gymnasium',NULL),
  ('Platoon Drill Practice','2026-12-05','06:00:00','09:00:00','ADSSU Oval',1),
  ('Drill and Ceremony','2026-12-07','06:00:00','09:00:00','ADSSU Oval',NULL),
  ('Map Reading and Land Navigation','2026-12-12','06:00:00','09:00:00','ADSSU Quadrangle',NULL),
  ('Platoon Drill Practice','2026-12-19','06:00:00','09:00:00','ADSSU Oval',2);

INSERT INTO attendance (schedule_id, cadet_id, status, method, time_recorded) VALUES
  (1,1,'Present','QR','2026-11-14 06:03:00'),
  (1,2,'Present','QR','2026-11-14 06:01:00'),
  (1,3,'Present','QR','2026-11-14 06:09:00'),
  (1,4,'Present','QR','2026-11-14 06:01:00'),
  (1,5,'Absent','Manual','2026-11-14 09:00:00'),
  (1,6,'Present','QR','2026-11-14 06:02:00'),
  (1,7,'Present','QR','2026-11-14 06:02:00'),
  (1,8,'Present','QR','2026-11-14 06:09:00'),
  (1,9,'Present','QR','2026-11-14 06:02:00'),
  (1,10,'Absent','Manual','2026-11-14 09:00:00'),
  (1,11,'Present','QR','2026-11-14 06:01:00'),
  (1,12,'Present','QR','2026-11-14 06:07:00'),
  (2,1,'Present','QR','2026-11-21 06:04:00'),
  (2,2,'Present','QR','2026-11-21 06:03:00'),
  (2,3,'Present','QR','2026-11-21 06:03:00'),
  (2,4,'Present','QR','2026-11-21 06:05:00'),
  (2,5,'Present','QR','2026-11-21 06:03:00'),
  (2,6,'Present','QR','2026-11-21 06:04:00'),
  (2,7,'Present','QR','2026-11-21 06:09:00'),
  (2,8,'Late','QR','2026-11-21 06:31:00'),
  (2,9,'Present','QR','2026-11-21 06:08:00'),
  (2,10,'Present','QR','2026-11-21 06:07:00'),
  (2,11,'Late','QR','2026-11-21 06:38:00'),
  (2,12,'Present','QR','2026-11-21 06:08:00'),
  (3,1,'Present','QR','2026-11-28 06:04:00'),
  (3,2,'Late','QR','2026-11-28 06:34:00'),
  (3,3,'Present','QR','2026-11-28 06:05:00'),
  (3,4,'Present','QR','2026-11-28 06:06:00'),
  (3,5,'Late','QR','2026-11-28 06:35:00'),
  (3,6,'Present','QR','2026-11-28 06:02:00'),
  (3,7,'Present','QR','2026-11-28 06:07:00'),
  (3,8,'Present','QR','2026-11-28 06:06:00'),
  (3,9,'Present','QR','2026-11-28 06:08:00'),
  (3,10,'Present','QR','2026-11-28 06:02:00'),
  (3,11,'Late','QR','2026-11-28 06:36:00'),
  (3,12,'Present','QR','2026-11-28 06:06:00'),
  (4,1,'Present','QR','2026-12-05 06:08:00'),
  (4,2,'Present','QR','2026-12-05 06:02:00'),
  (4,3,'Absent','Manual','2026-12-05 09:00:00'),
  (4,4,'Present','QR','2026-12-05 06:02:00');

-- ---------- V2.1 additions for a fresh installation ----------
-- The matching upgrade script is migrations/upgrade_v1_1_to_v2_1.sql.
CREATE TABLE schema_migrations (
  migration_id VARCHAR(120) PRIMARY KEY,
  applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

ALTER TABLE cadets
  ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0 AFTER photo_path,
  ADD COLUMN archived_at DATETIME NULL AFTER is_archived,
  ADD COLUMN archive_reason VARCHAR(255) NULL AFTER archived_at;

ALTER TABLE users
  ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER must_change_password,
  ADD COLUMN locked_until DATETIME NULL AFTER is_active;

ALTER TABLE platoons
  ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER description;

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

ALTER TABLE attendance
  MODIFY COLUMN status ENUM('Present','Late','Absent','Excused') NOT NULL,
  ADD COLUMN first_in_at DATETIME NULL AFTER time_recorded,
  ADD COLUMN last_out_at DATETIME NULL AFTER first_in_at,
  ADD COLUMN correction_reason VARCHAR(500) NULL AFTER last_out_at,
  ADD COLUMN corrected_by INT NULL AFTER correction_reason,
  ADD COLUMN corrected_at DATETIME NULL AFTER corrected_by,
  ADD KEY idx_attendance_status_schedule (schedule_id, status);

CREATE TABLE schedule_platoons (
  schedule_id INT NOT NULL,
  platoon_id INT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (schedule_id, platoon_id),
  KEY idx_schedule_platoons_platoon (platoon_id, schedule_id),
  CONSTRAINT fk_schedule_platoons_schedule FOREIGN KEY (schedule_id) REFERENCES training_schedules(schedule_id) ON DELETE RESTRICT,
  CONSTRAINT fk_schedule_platoons_platoon FOREIGN KEY (platoon_id) REFERENCES platoons(platoon_id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE session_roster (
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

INSERT IGNORE INTO schedule_platoons (schedule_id, platoon_id)
SELECT schedule_id, platoon_id FROM training_schedules WHERE platoon_id IS NOT NULL;

-- Old sample sessions have no original roster, so include only cadets with a known attendance record or scan.
-- New sessions created by the application save a complete roster at creation time.
INSERT IGNORE INTO session_roster (schedule_id, cadet_id, platoon_id_at_session)
SELECT a.schedule_id, a.cadet_id, c.platoon_id
FROM attendance a JOIN cadets c ON c.cadet_id=a.cadet_id
UNION
SELECT l.schedule_id, l.cadet_id, c.platoon_id
FROM attendance_logs l JOIN cadets c ON c.cadet_id=l.cadet_id;

UPDATE attendance a
LEFT JOIN (
  SELECT schedule_id, cadet_id,
         MIN(CASE WHEN event_type = 'IN' THEN recorded_at END) AS first_in,
         MAX(CASE WHEN event_type = 'OUT' THEN recorded_at END) AS last_out
  FROM attendance_logs GROUP BY schedule_id, cadet_id
) l ON l.schedule_id = a.schedule_id AND l.cadet_id = a.cadet_id
SET a.first_in_at = COALESCE(a.first_in_at, l.first_in),
    a.last_out_at = COALESCE(a.last_out_at, l.last_out);

UPDATE training_schedules SET session_status = 'Closed'
WHERE training_date < CURDATE() AND session_status = 'Scheduled';

CREATE TABLE cadet_platoon_history (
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

CREATE TABLE announcements (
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

CREATE TABLE announcement_platoons (
  announcement_id BIGINT UNSIGNED NOT NULL,
  platoon_id INT NOT NULL,
  PRIMARY KEY (announcement_id, platoon_id),
  CONSTRAINT fk_announcement_platoon_announcement FOREIGN KEY (announcement_id) REFERENCES announcements(announcement_id) ON DELETE CASCADE,
  CONSTRAINT fk_announcement_platoon_platoon FOREIGN KEY (platoon_id) REFERENCES platoons(platoon_id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE announcement_cadets (
  announcement_id BIGINT UNSIGNED NOT NULL,
  cadet_id INT NOT NULL,
  PRIMARY KEY (announcement_id, cadet_id),
  CONSTRAINT fk_announcement_cadet_announcement FOREIGN KEY (announcement_id) REFERENCES announcements(announcement_id) ON DELETE CASCADE,
  CONSTRAINT fk_announcement_cadet_cadet FOREIGN KEY (cadet_id) REFERENCES cadets(cadet_id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE announcement_reads (
  announcement_id BIGINT UNSIGNED NOT NULL,
  cadet_id INT NOT NULL,
  read_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (announcement_id, cadet_id),
  KEY idx_announcement_reads_cadet (cadet_id, read_at),
  CONSTRAINT fk_announcement_read_announcement FOREIGN KEY (announcement_id) REFERENCES announcements(announcement_id) ON DELETE CASCADE,
  CONSTRAINT fk_announcement_read_cadet FOREIGN KEY (cadet_id) REFERENCES cadets(cadet_id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE attendance_correction_requests (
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

CREATE TABLE backup_events (
  backup_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  created_by INT NULL,
  backup_type ENUM('SQL') NOT NULL DEFAULT 'SQL',
  file_name VARCHAR(180) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_backup_created (created_at),
  CONSTRAINT fk_backup_creator FOREIGN KEY (created_by) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

INSERT INTO schema_migrations (migration_id) VALUES ('20261222_v1_1_to_v2_1');
