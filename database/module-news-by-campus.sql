-- News and announcements by campus. OPTIONAL: the website adds this column by itself the first time the news screen
-- or a public page that lists news is opened (see ensureNewsCampusSchema() in includes/operations_helper.php).
-- Run it only if the database user is not allowed to change tables. Existing news stays visible for the whole school.
ALTER TABLE `news` ADD COLUMN `campus_id` INT NULL, ADD KEY `idx_news_campus` (`campus_id`);
