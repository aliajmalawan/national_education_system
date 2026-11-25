-- Module 1.4: notices & circulars.
-- NOT required: the website creates these tables automatically the first time a notice page or
-- AdminCP > Notices & Circulars is opened (see includes/notice_helper.php). Run it only if you prefer to do it by hand.
--
-- Categories used by the code: general, circular, holiday, exam, datesheet, exam_schedule, admission, academic.
-- A notice is live when status = 'published', publish_at <= NOW() and (expires_at IS NULL OR expires_at > NOW()).
-- A notice with no rows in notice_campuses is for all campuses.

CREATE TABLE IF NOT EXISTS `notices` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(200) NOT NULL,
    `category` VARCHAR(20) NOT NULL DEFAULT 'general',
    `summary` VARCHAR(300) NULL,
    `body` TEXT NULL,
    `publish_at` DATETIME NOT NULL,
    `expires_at` DATETIME NULL,
    `is_pinned` TINYINT(1) NOT NULL DEFAULT 0,
    `show_in_ticker` TINYINT(1) NOT NULL DEFAULT 0,
    `status` ENUM('draft','published','archived') NOT NULL DEFAULT 'published',
    `created_by` VARCHAR(100) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_notice_status` (`status`, `publish_at`),
    KEY `idx_notice_category` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notice_campuses` (
    `notice_id` INT NOT NULL,
    `campus_id` INT NOT NULL,
    PRIMARY KEY (`notice_id`, `campus_id`),
    KEY `idx_nc_campus` (`campus_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notice_attachments` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `notice_id` INT NOT NULL,
    `file_path` VARCHAR(255) NOT NULL,
    `display_name` VARCHAR(200) NOT NULL,
    `file_size` INT NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_na_notice` (`notice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
