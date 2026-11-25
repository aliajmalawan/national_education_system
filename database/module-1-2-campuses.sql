-- Module 1.2: multi-campus directory (MariaDB 10.3+).
-- NOT required: the website adds these columns automatically the first time a campus page or
-- AdminCP > Campuses is opened (see includes/campus_helper.php). Run this only if you prefer to do it by hand.
ALTER TABLE `campuses`
    ADD COLUMN IF NOT EXISTS `slug` VARCHAR(120) NULL,
    ADD COLUMN IF NOT EXISTS `city` VARCHAR(100) NULL,
    ADD COLUMN IF NOT EXISTS `logo_path` VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS `principal_name` VARCHAR(150) NULL,
    ADD COLUMN IF NOT EXISTS `principal_title` VARCHAR(150) NULL,
    ADD COLUMN IF NOT EXISTS `principal_photo` VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS `principal_phone` VARCHAR(50) NULL,
    ADD COLUMN IF NOT EXISTS `principal_email` VARCHAR(150) NULL,
    ADD COLUMN IF NOT EXISTS `maps_url` VARCHAR(500) NULL,
    ADD COLUMN IF NOT EXISTS `website_url` VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS `timings` VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS `programs` TEXT NULL,
    ADD COLUMN IF NOT EXISTS `highlights` TEXT NULL;
UPDATE `campuses` SET `slug` = CONCAT('campus-', `id`) WHERE `slug` IS NULL OR `slug` = '';
ALTER TABLE `campuses` ADD UNIQUE KEY `uq_campus_slug` (`slug`);

-- The first admin account becomes the Super Admin (log out and back in to apply it)
UPDATE `admin_users` SET `role` = 'super_admin' WHERE `id` = (SELECT `id` FROM (SELECT MIN(`id`) AS `id` FROM `admin_users`) t);
