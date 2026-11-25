-- Module 1.3: online admission inquiries (MariaDB 10.3+).
-- NOT required: the website adds all of this automatically the first time the admission form or
-- AdminCP > Admission Inquiries is opened (see includes/admission_helper.php). Run it only if you prefer to do it by hand.
ALTER TABLE `admissions`
    ADD COLUMN IF NOT EXISTS `reference_no` VARCHAR(24) NULL,
    ADD COLUMN IF NOT EXISTS `dob` DATE NULL,
    ADD COLUMN IF NOT EXISTS `gender` VARCHAR(10) NULL,
    ADD COLUMN IF NOT EXISTS `campus_id` INT NULL,
    ADD COLUMN IF NOT EXISTS `class_applying` VARCHAR(60) NULL,
    ADD COLUMN IF NOT EXISTS `previous_school` VARCHAR(200) NULL,
    ADD COLUMN IF NOT EXISTS `ip_hash` CHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS `public_note` TEXT NULL,
    ADD COLUMN IF NOT EXISTS `status_updated_at` DATETIME NULL;

ALTER TABLE `admissions` MODIFY `status`
    ENUM('pending','contacted','visit_scheduled','under_review','approved','rejected','withdrawn') NOT NULL DEFAULT 'pending';

UPDATE `admissions` SET `reference_no` = CONCAT('NES-', YEAR(`created_at`), '-', LPAD(`id`, 5, '0')) WHERE `reference_no` IS NULL OR `reference_no` = '';

ALTER TABLE `admissions`
    ADD UNIQUE KEY `uq_admission_reference` (`reference_no`),
    ADD KEY `idx_admission_campus` (`campus_id`),
    ADD KEY `idx_admission_status` (`status`),
    ADD KEY `idx_admission_iphash` (`ip_hash`);

CREATE TABLE IF NOT EXISTS `admission_status_log` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `admission_id` INT NOT NULL,
    `old_status` VARCHAR(20) NULL,
    `new_status` VARCHAR(20) NOT NULL,
    `note` TEXT NULL,
    `changed_by` VARCHAR(100) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_log_admission` (`admission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
