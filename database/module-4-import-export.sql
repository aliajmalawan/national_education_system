-- Module 4: bulk import / export (parents, import history)
-- OPTIONAL: the site creates these tables by itself the first time AdminCP > Import / Export is opened
-- (see includes/import_helper.php). Run this file only if the database user is not allowed to create tables.
-- Needs Module 3.2 (students and staff tables) to be in place already.

CREATE TABLE IF NOT EXISTS parents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    campus_id INT NOT NULL,
    name VARCHAR(100) NOT NULL,
    relation ENUM('father','mother','guardian','other') NOT NULL DEFAULT 'father',
    cnic VARCHAR(15) NULL,
    phone VARCHAR(20) NOT NULL,
    email VARCHAR(100) NULL,
    occupation VARCHAR(100) NULL,
    address TEXT NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_by VARCHAR(100) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_parent_cnic (cnic),
    KEY idx_parent_campus (campus_id, status),
    KEY idx_parent_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS parent_students (
    parent_id INT NOT NULL,
    student_id INT NOT NULL,
    PRIMARY KEY (parent_id, student_id),
    KEY idx_ps_student (student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS import_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    action ENUM('import','export','rejected') NOT NULL,
    entity VARCHAR(20) NOT NULL,
    format VARCHAR(8) NOT NULL,
    file_name VARCHAR(200) NULL,
    campus_id INT NULL,
    campus_label VARCHAR(150) NULL,
    admin_id INT NULL,
    admin_username VARCHAR(100) NULL,
    admin_role VARCHAR(20) NULL,
    duplicate_mode VARCHAR(10) NULL,
    total_rows INT NOT NULL DEFAULT 0,
    imported INT NOT NULL DEFAULT 0,
    updated INT NOT NULL DEFAULT 0,
    duplicates INT NOT NULL DEFAULT 0,
    errors INT NOT NULL DEFAULT 0,
    status VARCHAR(30) NOT NULL,
    notes VARCHAR(255) NULL,
    report_json MEDIUMTEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_hist_campus (campus_id, created_at),
    KEY idx_hist_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (setting_key, setting_value) VALUES ('import_schema_v1', '1')
    ON DUPLICATE KEY UPDATE setting_value = '1';
