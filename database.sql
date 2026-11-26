-- MASSIFY complete installation schema. Import only into a NEW database.
-- For existing misa_proof databases, run `php migrate.php` instead.
CREATE DATABASE IF NOT EXISTS misa_proof CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE misa_proof;

CREATE TABLE IF NOT EXISTS users (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 full_name VARCHAR(120) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE,
 school_id VARCHAR(40) UNIQUE DEFAULT NULL, password_hash VARCHAR(255) NOT NULL,
 role ENUM('student','verifier','admin') NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS student_profiles (
 user_id INT UNSIGNED PRIMARY KEY,course VARCHAR(80) NOT NULL DEFAULT 'BSIT',
 year_level VARCHAR(25) NOT NULL DEFAULT '1',section VARCHAR(40) NOT NULL DEFAULT '',
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS event_categories (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(100) NOT NULL UNIQUE,active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mass_sessions (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 title VARCHAR(160) NOT NULL,venue VARCHAR(140) NOT NULL,
 starts_at DATETIME NOT NULL,ends_at DATETIME NOT NULL,
 status ENUM('scheduled','closed') NOT NULL DEFAULT 'scheduled',
 created_by INT UNSIGNED NOT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 kind ENUM('legacy','sunday','special') NOT NULL DEFAULT 'legacy',
 description TEXT DEFAULT NULL,category_id INT UNSIGNED DEFAULT NULL,
 church_name VARCHAR(160) DEFAULT NULL,organizer VARCHAR(160) DEFAULT NULL,
 instructions TEXT DEFAULT NULL,attendance_required TINYINT(1) NOT NULL DEFAULT 1,
 credit_value INT NOT NULL DEFAULT 1,
 completion_status ENUM('scheduled','ongoing','completed','cancelled') NOT NULL DEFAULT 'scheduled',
 completed_by INT UNSIGNED DEFAULT NULL,completed_at DATETIME DEFAULT NULL,
 verification_open TINYINT(1) NOT NULL DEFAULT 0,
 scan_start DATETIME DEFAULT NULL,scan_end DATETIME DEFAULT NULL,
 service_date DATE DEFAULT NULL,mass_order TINYINT UNSIGNED DEFAULT NULL,
 deleted_at DATETIME DEFAULT NULL,
 UNIQUE KEY uq_sunday_slot(service_date,mass_order),
 INDEX idx_mass_time(starts_at,ends_at),INDEX idx_mass_kind(kind),
 FOREIGN KEY(created_by) REFERENCES users(id),
 FOREIGN KEY(category_id) REFERENCES event_categories(id),
 FOREIGN KEY(completed_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS verifier_assignments (
 session_id INT UNSIGNED NOT NULL,verifier_id INT UNSIGNED NOT NULL,
 PRIMARY KEY(session_id,verifier_id),
 FOREIGN KEY(session_id) REFERENCES mass_sessions(id) ON DELETE CASCADE,
 FOREIGN KEY(verifier_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS student_qr_identifiers (
 student_id INT UNSIGNED PRIMARY KEY,qr_identifier VARCHAR(70) NOT NULL UNIQUE,
 revoked_at DATETIME DEFAULT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(student_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS attendance (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 student_id INT UNSIGNED NOT NULL,session_id INT UNSIGNED NOT NULL,
 entry_at DATETIME DEFAULT NULL,exit_at DATETIME DEFAULT NULL,
 entry_verifier_id INT UNSIGNED DEFAULT NULL,exit_verifier_id INT UNSIGNED DEFAULT NULL,
 entry_verification_type ENUM('qr','manual') DEFAULT NULL,
 exit_verification_type ENUM('qr','manual') DEFAULT NULL,
 status ENUM('pending','verified','revoked') NOT NULL DEFAULT 'pending',
 manual_override TINYINT(1) NOT NULL DEFAULT 0,override_note VARCHAR(500) DEFAULT NULL,
 verification_mode ENUM('two_step','post_event') NOT NULL DEFAULT 'two_step',
 verified_at DATETIME DEFAULT NULL,verifier_id INT UNSIGNED DEFAULT NULL,
 attendance_credit INT NOT NULL DEFAULT 1,
 verification_method ENUM('qr','manual') DEFAULT NULL,
 offline_scan_id CHAR(36) DEFAULT NULL,
 sunday_date DATE DEFAULT NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_attendance_person_session(student_id,session_id),
 UNIQUE KEY uq_attendance_offline_scan(offline_scan_id),
 UNIQUE KEY uq_student_sunday(student_id,sunday_date),
 INDEX idx_attendance_status(status),
 FOREIGN KEY(student_id) REFERENCES users(id), FOREIGN KEY(session_id) REFERENCES mass_sessions(id),
 FOREIGN KEY(entry_verifier_id) REFERENCES users(id),FOREIGN KEY(exit_verifier_id) REFERENCES users(id),
 FOREIGN KEY(verifier_id) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS qr_tokens (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 token_hash CHAR(64) NOT NULL UNIQUE,student_id INT UNSIGNED NOT NULL,
 session_id INT UNSIGNED NOT NULL,stage ENUM('entry','exit') NOT NULL,
 expires_at DATETIME NOT NULL,used_at DATETIME DEFAULT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_token_student_stage(student_id,session_id,stage),
 FOREIGN KEY(student_id) REFERENCES users(id) ON DELETE CASCADE,
 FOREIGN KEY(session_id) REFERENCES mass_sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS scan_logs (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 verifier_id INT UNSIGNED NOT NULL,student_id INT UNSIGNED DEFAULT NULL,
 session_id INT UNSIGNED DEFAULT NULL,stage VARCHAR(15) DEFAULT NULL,
 token_prefix CHAR(10) DEFAULT NULL,
 outcome ENUM('preview','accepted','rejected') NOT NULL, reason VARCHAR(255) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 scanned_at DATETIME DEFAULT NULL,
 INDEX idx_scans_time(created_at),
 FOREIGN KEY(verifier_id) REFERENCES users(id),FOREIGN KEY(student_id) REFERENCES users(id),
 FOREIGN KEY(session_id) REFERENCES mass_sessions(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS disputes (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 student_id INT UNSIGNED NOT NULL,session_id INT UNSIGNED NOT NULL,
 reason TEXT NOT NULL,status ENUM('open','approved','rejected') NOT NULL DEFAULT 'open',
 admin_note TEXT DEFAULT NULL,reviewed_by INT UNSIGNED DEFAULT NULL,reviewed_at DATETIME DEFAULT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,INDEX idx_disputes_status(status),
 FOREIGN KEY(student_id) REFERENCES users(id),FOREIGN KEY(session_id) REFERENCES mass_sessions(id),
 FOREIGN KEY(reviewed_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS audit_logs (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 actor_id INT UNSIGNED NOT NULL,action VARCHAR(100) NOT NULL,details TEXT NOT NULL,
 entity_id BIGINT UNSIGNED DEFAULT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,INDEX idx_audit_time(created_at),
 FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS settings (
 setting_key VARCHAR(80) NOT NULL PRIMARY KEY,setting_value VARCHAR(255) NOT NULL
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS academic_terms (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(80) NOT NULL,academic_year VARCHAR(20) NOT NULL,
 starts_on DATE NOT NULL,ends_on DATE NOT NULL,
 created_by INT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_academic_term_name_year(academic_year,name),
 INDEX idx_academic_term_dates(starts_on,ends_on),
 FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
INSERT INTO settings(setting_key,setting_value) VALUES ('required_masses','12') ON DUPLICATE KEY UPDATE setting_value=setting_value;
INSERT INTO event_categories(name) VALUES ('Holy Mass'),('Feast Day'),('Novena'),('Retreat'),('Parish Activity'),('Campus Ministry Event') ON DUPLICATE KEY UPDATE name=VALUES(name);
