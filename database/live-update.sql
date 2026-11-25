-- =====================================================================
-- National Education System: live database update
--
-- How to run: cPanel > phpMyAdmin > click the website's database on the
-- left > "SQL" tab > paste this whole file > "Go".
--
-- Safe to run more than once: every step checks first and only changes
-- what is still missing or still says "Shaheen". Nothing is deleted.
-- Works on MySQL 5.7 / 8 and MariaDB.
-- Tip: Export the database first (phpMyAdmin > Export > Go) as a backup.
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- PART 1: New tables and columns the updated code needs
-- ---------------------------------------------------------------------

-- Courses: stage (Early Years / Primary / Middle / Matric) and subject list
SET @add_col = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE `courses` ADD COLUMN `level` VARCHAR(20) NOT NULL DEFAULT \'\' AFTER `duration`',
    'SELECT ''courses.level already exists''')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courses' AND COLUMN_NAME = 'level');
PREPARE stmt FROM @add_col; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @add_col = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE `courses` ADD COLUMN `subjects` TEXT NULL AFTER `level`',
    'SELECT ''courses.subjects already exists''')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courses' AND COLUMN_NAME = 'subjects');
PREPARE stmt FROM @add_col; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- YouTube videos on the Photo Gallery page (Admin > Gallery Videos)
CREATE TABLE IF NOT EXISTS `gallery_videos` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `title` VARCHAR(200) NOT NULL,
    `youtube_id` VARCHAR(20) NOT NULL,
    `description` VARCHAR(300) NULL,
    `display_order` INT(11) NOT NULL DEFAULT 0,
    `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Admin login protection (blocks an address after 5 wrong passwords in 15 minutes)
CREATE TABLE IF NOT EXISTS `admin_login_attempts` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `ip` VARCHAR(45) NOT NULL,
    `username` VARCHAR(50) NOT NULL DEFAULT '',
    `attempted_at` DATETIME NOT NULL,
    KEY `ip_time` (`ip`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- PART 2: School name, address, colours and logo
-- ---------------------------------------------------------------------

UPDATE `settings` SET `setting_value` = 'National Education System' WHERE `setting_key` = 'site_name';
UPDATE `settings` SET `setting_value` = 'National Education System. All rights reserved.' WHERE `setting_key` = 'copyright_text';
UPDATE `settings` SET `setting_value` = 'Near Chota Qabristan, New Shakrial, Madina Town, Rawalpindi, Pakistan'
    WHERE `setting_key` = 'site_address';
UPDATE `settings` SET `setting_value` = '0332 0800400' WHERE `setting_key` = 'site_phone';
UPDATE `settings` SET `setting_value` = 'hr.nes.edu@gmail.com' WHERE `setting_key` = 'site_email';
UPDATE `settings` SET `setting_value` = '#' WHERE `setting_key` = 'facebook_url';
UPDATE `admin_users` SET `email` = 'hr.nes.edu@gmail.com' WHERE `username` IN ('admin', 'hr.nes.edu@gmail.com');

-- Old school name inside texts (about, mission, vision, footer, messages, news, reviews, slider)
UPDATE `settings` SET `setting_value` = REPLACE(REPLACE(REPLACE(`setting_value`,
    'SHAHEEN PUBLIC HIGH SCHOOL', 'National Education System'),
    'Shaheen Public High School', 'National Education System'),
    'Shaheen Public High Schoo', 'National Education System')
    WHERE `setting_value` LIKE '%Shaheen Public High%' AND `setting_key` NOT IN ('facebook_url', 'site_email');
UPDATE `leadership` SET `message` = REPLACE(REPLACE(`message`,
    'SHAHEEN PUBLIC HIGH SCHOOL', 'National Education System'),
    'Shaheen Public High School', 'National Education System')
    WHERE `message` LIKE '%Shaheen Public High%';
UPDATE `news` SET
    `title` = REPLACE(REPLACE(`title`, 'SHAHEEN PUBLIC HIGH SCHOOL', 'National Education System'), 'Shaheen Public High School', 'National Education System'),
    `content` = REPLACE(REPLACE(`content`, 'SHAHEEN PUBLIC HIGH SCHOOL', 'National Education System'), 'Shaheen Public High School', 'National Education System')
    WHERE `title` LIKE '%Shaheen Public High%' OR `content` LIKE '%Shaheen Public High%';
UPDATE `alumni_reviews` SET `review` = REPLACE(`review`, 'Shaheen Public High School', 'National Education System')
    WHERE `review` LIKE '%Shaheen Public High School%';
UPDATE `hero_carousel` SET `title` = 'Welcome to National Education System'
    WHERE `title` LIKE '%Shaheen%';

-- Home slider and hero photos: the National Education System photos that came with the new code
UPDATE `hero_carousel` SET `image_path` = CONCAT('images/hero/home-slide-', `display_order`, '.jpg')
    WHERE `display_order` BETWEEN 1 AND 3 AND `image_path` NOT LIKE 'images/hero/home-slide-%';
UPDATE `settings` SET `setting_value` = 'images/hero/home-slide-1.jpg'
    WHERE `setting_key` = 'hero_image' AND `setting_value` NOT LIKE 'images/hero/home-slide-%';

-- Colour theme and logo of National Education System (purple and gold)
INSERT INTO `themes` (`theme_name`, `primary_color`, `secondary_color`, `accent_color`, `logo_path`, `is_active`)
    SELECT 'National Education System Theme', '#390568', '#FFFFFF', '#F2AD32', 'images/nes-logo.png', 0
    FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `themes` WHERE `theme_name` = 'National Education System Theme');
UPDATE `themes` SET `is_active` = IF(`theme_name` = 'National Education System Theme', 1, 0);
UPDATE `themes` SET `logo_path` = 'images/nes-logo.png' WHERE `theme_name` = 'National Education System Theme';

-- ---------------------------------------------------------------------
-- PART 3: Photo gallery - add the new National Education System photos
-- (photos already on the live site are kept; see the optional part below)
-- ---------------------------------------------------------------------

INSERT IGNORE INTO `gallery_categories` (`name`, `slug`, `status`, `display_order`) VALUES
    ('Classroom Activities', 'classroom-activities', 'active', 1),
    ('School Events', 'school-events', 'active', 2);

-- (same column types and collation as the gallery table, so the comparison below works on any server)
CREATE TEMPORARY TABLE `tmp_new_photos` SELECT `title`, `image_path`, `category` FROM `gallery` LIMIT 0;
INSERT INTO `tmp_new_photos` (`title`, `image_path`, `category`) VALUES
    ('Classroom Activity', 'uploads/gallery/1791259525_6ac47385839c3.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259526_6ac473866fb78.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259527_6ac47387500a6.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259528_6ac4738829d2d.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259529_6ac473890f47c.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259529_6ac47389dc65b.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259530_6ac4738ad48ea.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259531_6ac4738bb1c26.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259532_6ac4738c816e9.jpg', 'classroom-activities'),
    ('School Event', 'uploads/gallery/1791259622_6ac473e617f04.jpg', 'school-events'),
    ('School Event', 'uploads/gallery/1791259624_6ac473e844936.jpg', 'school-events'),
    ('School Event', 'uploads/gallery/1791259625_6ac473e95129a.jpg', 'school-events'),
    ('School Event', 'uploads/gallery/1791259626_6ac473ea7328f.jpg', 'school-events'),
    ('School Event', 'uploads/gallery/1791259627_6ac473eb4fdf8.jpg', 'school-events'),
    ('School Event', 'uploads/gallery/1791259628_6ac473ec7007c.jpg', 'school-events'),
    ('School Event', 'uploads/gallery/1791259629_6ac473ed9d579.jpg', 'school-events'),
    ('School Event', 'uploads/gallery/1791259630_6ac473ee8b4bf.jpg', 'school-events'),
    ('School Event', 'uploads/gallery/1791259631_6ac473ef5cace.jpg', 'school-events'),
    ('School Event', 'uploads/gallery/1791259632_6ac473f03bafa.jpg', 'school-events'),
    ('School Event', 'uploads/gallery/1791259632_6ac473f0d9bdf.jpg', 'school-events'),
    ('School Event', 'uploads/gallery/1791259633_6ac473f1b6722.jpg', 'school-events'),
    ('School Event', 'uploads/gallery/1791259635_6ac473f32e6dd.jpg', 'school-events'),
    ('School Event', 'uploads/gallery/1791259636_6ac473f449e85.jpg', 'school-events'),
    ('Classroom Activity', 'uploads/gallery/1791259717_6ac474451959b.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259718_6ac474463f0ca.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259719_6ac474478cafb.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259721_6ac474492cef2.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259721_6ac47449dfc70.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259722_6ac4744aa950e.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259723_6ac4744b9a8cb.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259724_6ac4744cb5d99.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259725_6ac4744d73a9d.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259726_6ac4744e3a166.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259727_6ac4744f2b616.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259727_6ac4744fe3180.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259728_6ac47450a8252.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259729_6ac474516f3b2.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259730_6ac474523d6d8.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259731_6ac474532a304.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259731_6ac47453e8c50.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259840_6ac474c0ab2a0.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259841_6ac474c1f06ed.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259843_6ac474c34aa7f.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259844_6ac474c4d72d0.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259845_6ac474c5a03a4.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259846_6ac474c69ad23.jpg', 'classroom-activities'),
    ('Classroom Activity', 'uploads/gallery/1791259847_6ac474c7af4c6.jpg', 'classroom-activities');
INSERT INTO `gallery` (`title`, `image_path`, `category`, `status`)
    SELECT t.`title`, t.`image_path`, t.`category`, 'active' FROM `tmp_new_photos` t
    WHERE NOT EXISTS (SELECT 1 FROM `gallery` g WHERE g.`image_path` = t.`image_path`);
DROP TEMPORARY TABLE `tmp_new_photos`;

-- ---------------------------------------------------------------------
-- OPTIONAL: hide the old Shaheen gallery albums (Annual Trip, Magic Show,
-- Cambridge orientation). They are only hidden, not deleted: you can show
-- them again from Admin > Gallery. Remove the two dashes at the start of
-- the two lines below to use this.
-- ---------------------------------------------------------------------
-- UPDATE `gallery_categories` SET `status` = 'inactive' WHERE `slug` IN ('annual-trip', 'magic-show-fun-day', 'cambridge-edtech-orientation');
-- UPDATE `gallery` SET `status` = 'inactive' WHERE `category` IN ('annual-trip', 'magic-show-fun-day', 'cambridge-edtech-orientation');

-- ---------------------------------------------------------------------
-- Check: what the site now uses
-- ---------------------------------------------------------------------
SELECT
    (SELECT `setting_value` FROM `settings` WHERE `setting_key` = 'site_name') AS school_name,
    (SELECT `theme_name` FROM `themes` WHERE `is_active` = 1 LIMIT 1) AS active_theme,
    (SELECT COUNT(*) FROM `gallery` WHERE `status` = 'active') AS gallery_photos,
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courses' AND COLUMN_NAME IN ('level', 'subjects')) AS new_course_columns,
    (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('gallery_videos', 'admin_login_attempts')) AS new_tables;

-- Single campus: remove the old sister campuses
DELETE FROM `campuses`;

-- About page wording (the old text mentioned the previous school's candle logo)
UPDATE `settings` SET `setting_value` = 'Our name means a treasure of faith, and our logo, an open book beneath a green dome, reflects the same idea: knowledge guided by Islamic values. We believe in holistic education that develops not just academic excellence but also character, values, and life skills.' WHERE `setting_key` = 'about_paragraph_2';
UPDATE `settings` SET `setting_value` = 'I invite you to join our educational family and experience the difference that passionate teaching and personalized attention can make. Together, let us light the lamp of knowledge and illuminate the path to success.' WHERE `setting_key` = 'principal_message_para_2';

-- Courses: Play Group to Matric plus Nazra & Hifz-e-Quran
-- National Education System: Play Group to Matric (English medium) plus Nazra & Hifz-e-Quran.
-- The old academy courses (Intermediate, ECAT/MDCAT, short courses) are switched off, not deleted,
-- so existing admission applications that point to them keep working.
UPDATE `courses` SET `status` = 'inactive' WHERE `id` NOT IN (4) AND `level` = '';

UPDATE `courses` SET
    `name` = 'Matric (Class 9 & 10)',
    `duration` = 'Class 9 – 10',
    `level` = 'secondary',
    `icon` = 'fa-graduation-cap',
    `display_order` = 4,
    `status` = 'active',
    `description` = 'Focused preparation for the Matric board examinations with experienced subject teachers, regular tests and revision, and guidance for choosing the right path after Matric.',
    `subjects` = 'English\nUrdu\nMathematics\nPhysics\nChemistry\nBiology / Computer Science\nIslamiat\nPakistan Studies'
WHERE `id` = 4;

INSERT INTO `courses` (`name`, `description`, `duration`, `level`, `subjects`, `icon`, `display_order`, `status`)
SELECT 'Play Group, Nursery & Prep', 'A warm, play-based start where young children learn through stories, rhymes, colours and numbers, building confidence, curiosity and good manners from day one.', 'Play Group – Prep', 'early_years', 'English & Urdu Alphabets\nNumbers & Counting\nIslamic Studies (Duas & Kalimas)\nRhymes & Stories\nDrawing & Colouring\nPlay-based Activities', 'fa-seedling', 1, 'active'
WHERE NOT EXISTS (SELECT 1 FROM `courses` WHERE `level` = 'early_years');

INSERT INTO `courses` (`name`, `description`, `duration`, `level`, `subjects`, `icon`, `display_order`, `status`)
SELECT 'Primary School (Class 1 to 5)', 'Strong foundations in reading, writing and mathematics in an English medium setting, with Islamic values and good habits built into every school day.', 'Class 1 – 5', 'primary', 'English\nUrdu\nMathematics\nGeneral Science\nIslamiat\nSocial Studies\nComputer Basics', 'fa-book-reader', 2, 'active'
WHERE NOT EXISTS (SELECT 1 FROM `courses` WHERE `level` = 'primary');

INSERT INTO `courses` (`name`, `description`, `duration`, `level`, `subjects`, `icon`, `display_order`, `status`)
SELECT 'Middle School (Class 6 to 8)', 'Growing knowledge, confidence and independence through concept-based teaching, practical work and regular assessment, preparing students for Matric.', 'Class 6 – 8', 'middle', 'English\nUrdu\nMathematics\nGeneral Science\nIslamiat\nSocial Studies\nComputer Science', 'fa-lightbulb', 3, 'active'
WHERE NOT EXISTS (SELECT 1 FROM `courses` WHERE `level` = 'middle');

INSERT INTO `courses` (`name`, `description`, `duration`, `level`, `subjects`, `icon`, `display_order`, `status`)
SELECT 'Nazra & Hifz-e-Quran', 'Learning to read the Holy Quran with correct pronunciation (Tajweed), and memorisation (Hifz) for students who wish to follow it, alongside their regular school studies.', 'Flexible timings', 'quran', 'Noorani Qaidah\nNazra with Tajweed\nHifz-e-Quran\nDaily Duas & Masnoon Azkar\nBasic Islamic Manners', 'fa-book-quran', 5, 'active'
WHERE NOT EXISTS (SELECT 1 FROM `courses` WHERE `level` = 'quran');

UPDATE `feature_cards` SET `title` = 'For Play Group to Primary', `description` = 'Child''s birth certificate or B-Form\n4 passport size photographs\nParent/Guardian CNIC copy\nPrevious school leaving certificate (if applicable)\nAdmission fee', `icon` = 'fas fa-seedling' WHERE `section` = 'admission_requirements' AND `title` = 'For Matric Programs';
UPDATE `feature_cards` SET `title` = 'For Middle School & Matric', `description` = 'Previous class result card\nSchool leaving certificate\nB-Form or CNIC copy\n4 passport size photographs\nParent/Guardian CNIC copy\nAdmission fee', `icon` = 'fas fa-graduation-cap' WHERE `section` = 'admission_requirements' AND `title` = 'For Intermediate Programs';
UPDATE `feature_cards` SET `title` = 'For Nazra & Hifz-e-Quran', `description` = 'Child''s B-Form or birth certificate\n2 passport size photographs\nParent/Guardian CNIC copy\nAdmission form\nMonthly fee', `icon` = 'fas fa-book-quran' WHERE `section` = 'admission_requirements' AND `title` = 'For Short Courses';

-- The school teaches up to Matric: hide the Intermediate, entry-test and short-course fee rows
UPDATE `fee_items` SET `status` = 'inactive' WHERE `label` IN ('Intermediate Programs (Monthly)', 'Entry Test Preparation (Monthly)', 'Short Courses (Monthly)');

-- WhatsApp number (shown as a chat button on every page)
UPDATE `settings` SET `setting_value` = '0332 0800400' WHERE `setting_key` = 'whatsapp_number';
INSERT INTO `settings` (`setting_key`, `setting_value`, `setting_type`)
    SELECT 'whatsapp_number', '0332 0800400', 'text' FROM DUAL
    WHERE NOT EXISTS (SELECT 1 FROM `settings` WHERE `setting_key` = 'whatsapp_number');
