-- Module 1.5: contact page. Adds the campus a message is for and a hashed visitor marker (spam control).
-- NOT required: the website adds these columns automatically the first time the contact page or
-- AdminCP > Contact Messages is opened (see includes/contact_helper.php). Run it only if you prefer to do it by hand.
ALTER TABLE `contacts`
    ADD COLUMN IF NOT EXISTS `campus_id` INT NULL,
    ADD COLUMN IF NOT EXISTS `ip_hash` CHAR(64) NULL;

ALTER TABLE `contacts`
    ADD KEY `idx_contact_campus` (`campus_id`),
    ADD KEY `idx_contact_iphash` (`ip_hash`),
    ADD KEY `idx_contact_status` (`status`);
