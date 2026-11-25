-- Module 3.2: Campus management (campus administrators, student records, staff records)
-- OPTIONAL: the site creates all of this by itself the first time it is needed (see includes/operations_helper.php).
-- Run this file only if the database user used by the website is not allowed to ALTER / CREATE tables.
-- Safe to run once on a database that already has the earlier modules. Do NOT run it twice:
-- the first ALTER fails with "Duplicate column name 'campus_id'" if the column already exists (that is harmless).

ALTER TABLE admin_users ADD COLUMN `campus_id` INT NULL;
ALTER TABLE admin_users ADD KEY idx_admin_campus (campus_id);
ALTER TABLE admin_users MODIFY `role` ENUM('super_admin','admin','campus_admin','moderator') NOT NULL DEFAULT 'admin';

CREATE TABLE IF NOT EXISTS students (
    id INT AUTO_INCREMENT PRIMARY KEY,
    admission_no VARCHAR(24) NULL,
    campus_id INT NOT NULL,
    inquiry_id INT NULL,
    name VARCHAR(100) NOT NULL,
    father_name VARCHAR(100) NOT NULL,
    dob DATE NULL,
    gender VARCHAR(10) NULL,
    class_name VARCHAR(60) NOT NULL,
    section VARCHAR(20) NULL,
    phone VARCHAR(20) NULL,
    email VARCHAR(100) NULL,
    address TEXT NULL,
    enrolled_on DATE NOT NULL,
    status ENUM('active','transferred','left','graduated') NOT NULL DEFAULT 'active',
    notes TEXT NULL,
    created_by VARCHAR(100) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_student_admission (admission_no),
    UNIQUE KEY uq_student_inquiry (inquiry_id),
    KEY idx_student_campus (campus_id, status),
    KEY idx_student_class (class_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff (
    id INT AUTO_INCREMENT PRIMARY KEY,
    employee_no VARCHAR(24) NULL,
    campus_id INT NOT NULL,
    name VARCHAR(100) NOT NULL,
    designation VARCHAR(100) NOT NULL,
    staff_type ENUM('teaching','non_teaching') NOT NULL DEFAULT 'teaching',
    phone VARCHAR(20) NULL,
    email VARCHAR(100) NULL,
    joined_on DATE NULL,
    status ENUM('active','on_leave','left') NOT NULL DEFAULT 'active',
    notes TEXT NULL,
    created_by VARCHAR(100) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_staff_employee (employee_no),
    KEY idx_staff_campus (campus_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (setting_key, setting_value) VALUES ('operations_schema_v1', '1')
    ON DUPLICATE KEY UPDATE setting_value = '1';
