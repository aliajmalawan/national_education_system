-- National Education System: rebrand an existing database (run once in phpMyAdmin).
-- Contact details (email, phone, address, social links) are NOT touched; set them in AdminCP > Settings.

UPDATE `settings` SET `setting_value` = REPLACE(`setting_value`, 'Kanz-ul-Iman School System', 'National Education System');
UPDATE `settings` SET `setting_value` = REPLACE(`setting_value`, 'Kanz-ul-Iman', 'National Education System');
UPDATE `settings` SET `setting_value` = REPLACE(`setting_value`, 'images/kanz-ul-iman-logo-sm.png', 'images/nes-logo-sm.png');
UPDATE `settings` SET `setting_value` = REPLACE(`setting_value`, 'images/kanz-ul-iman-logo.png', 'images/nes-logo.png');
UPDATE `settings` SET `setting_value` = REPLACE(`setting_value`, 'about-kanz-ul-iman.jpg', 'about-home.jpg');
UPDATE `settings` SET `setting_value` = REPLACE(`setting_value`, 'about-story-kanz.', 'about-story-home.');
UPDATE `settings` SET `setting_value` = 'National Education System' WHERE `setting_key` = 'site_name';

UPDATE `hero_carousel` SET `title` = REPLACE(`title`, 'Kanz-ul-Iman School System', 'National Education System');
UPDATE `news`          SET `title` = REPLACE(`title`, 'Kanz-ul-Iman School System', 'National Education System'),
                           `content` = REPLACE(`content`, 'Kanz-ul-Iman School System', 'National Education System');
UPDATE `alumni_reviews` SET `review` = REPLACE(`review`, 'Kanz-ul-Iman School System', 'National Education System');

UPDATE `themes` SET `theme_name` = 'National Education System Theme' WHERE `theme_name` = 'Kanz-ul-Iman Purple';
UPDATE `themes` SET `logo_path` = 'images/nes-logo.png' WHERE `logo_path` = 'images/kanz-ul-iman-logo.png';

-- Tagline shown under the name in the header and footer
INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES ('site_tagline', 'We are here Because we can')
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`);

-- Header button text
INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES ('apply_button_label', 'Apply Now')
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`);

-- Home hero: new headline, text, label and buttons (saved values override the defaults)
INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES
    ('hero_title', 'Building Knowledge, Inspiring Excellence'),
    ('hero_description', 'Empowering students with quality education, strong values, and the skills to succeed in a changing world.'),
    ('home_hero_eyebrow', 'Welcome to {site_name}'),
    ('home_hero_btn1_label', 'Apply Now'),
    ('home_hero_btn1_link', 'admission'),
    ('home_hero_btn2_label', 'Explore More'),
    ('home_hero_btn2_link', 'about')
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`);

-- First slide caption (the other slides keep their own captions; edit them under Home Slider in AdminCP)
UPDATE `hero_carousel` SET `title` = 'Building Knowledge, Inspiring Excellence',
    `subtitle` = 'Empowering students with quality education, strong values, and the skills to succeed in a changing world.'
WHERE `id` = (SELECT `id` FROM (SELECT `id` FROM `hero_carousel` ORDER BY `display_order`, `id` LIMIT 1) AS t);

-- Home About section: introduction, mission and vision
INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES
    ('home_about_text', 'National Education System is a modern institution built on the belief that every student deserves an excellent start. We combine a disciplined, supportive academic environment with dedicated teachers and innovative learning, so students grow in knowledge, confidence and character and are ready to lead in a changing world.'),
    ('mission_statement', 'To provide quality education that builds academic excellence, strong character and leadership, empowering every student to achieve their full potential.'),
    ('vision_statement', 'To be a leading institution of educational excellence that nurtures confident, responsible leaders and innovators for a changing world.')
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`);

-- Why Choose Us (homepage cards): six strengths, each worded from text already on the site
-- (mission, core values, faculty and learner pages). The unsupported claims (small class
-- sizes, proven results, fees) are replaced.
UPDATE `feature_cards` SET `title` = 'Quality Education', `icon` = 'fas fa-award', `display_order` = 1,
    `description` = 'Curriculum designed to meet modern educational standards and prepare students for the future.'
    WHERE `section` = 'why_choose_us' AND `title` IN ('Quality Education');
UPDATE `feature_cards` SET `title` = 'Experienced Faculty', `icon` = 'fas fa-chalkboard-teacher', `display_order` = 2,
    `description` = 'Learn from highly qualified and experienced teachers dedicated to student success.'
    WHERE `section` = 'why_choose_us' AND `title` IN ('Expert Faculty', 'Experienced Faculty');
UPDATE `feature_cards` SET `title` = 'Modern Learning Environment', `icon` = 'fas fa-laptop-code', `display_order` = 3,
    `description` = 'Classrooms and learning resources that support an enhanced educational experience.'
    WHERE `section` = 'why_choose_us' AND `title` IN ('Modern Facilities');
UPDATE `feature_cards` SET `title` = 'Student Development', `icon` = 'fas fa-user-graduate', `display_order` = 4,
    `description` = 'A student-centred approach that understands individual needs and supports personal growth.'
    WHERE `section` = 'why_choose_us' AND `title` IN ('Small Class Sizes');
UPDATE `feature_cards` SET `title` = 'Character Building', `icon` = 'fas fa-hand-holding-heart', `display_order` = 5,
    `description` = 'Education that nurtures caring, principled individuals who contribute positively to society.'
    WHERE `section` = 'why_choose_us' AND `title` IN ('Proven Results');
UPDATE `feature_cards` SET `title` = 'Academic Excellence', `icon` = 'fas fa-trophy', `display_order` = 6,
    `description` = 'We strive for the highest standards in teaching, learning and all our educational programs.'
    WHERE `section` = 'why_choose_us' AND `title` IN ('Affordable Fees');

-- Closing banner headline
INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES ('home_cta_heading', 'Give Your Child the Foundation for a Successful Future')
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`);

-- Remaining text that names the old school (leadership messages, alumni reviews)
UPDATE `leadership` SET `message` = REPLACE(`message`, 'Kanz-ul-Iman School System', 'National Education System');
UPDATE `alumni` SET `review` = REPLACE(`review`, 'Kanz-ul-Iman School System', 'National Education System');

-- About page story: the paragraph that explained the old name and logo
INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES ('about_paragraph_2', 'Our logo, a torch held above an open book, reflects our belief that knowledge lights the way forward. It carries the promise behind everything we do: We are here because we can.')
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`);

-- Old-brand photos: the three Home Slider pictures (old purple artwork, one shows the Kanz-ul-Iman
-- building sign) are switched off, not deleted. Re-enable or replace them under Home Slider in AdminCP.
-- Without active slides the home hero shows the photo below with the navy overlay.
UPDATE `hero_carousel` SET `status` = 'inactive'
WHERE `image_path` IN ('images/hero/slide_1795252434_6b0160d23eedd.jpg', 'images/hero/slide_1795252778_6b01622a58c80.jpg', 'images/hero/slide_1795253080_6b01635818fdd.jpg');
INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES
    ('hero_image', 'images/site/banner-courses.jpg'),
    ('home_about_image', 'images/site/about-story.jpg'),
    ('about_story_image', 'images/site/banner-courses.jpg')
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`);

-- ---------------------------------------------------------------------------
-- Module 1 (public website)
-- ---------------------------------------------------------------------------
-- Home slider: three slides built from existing photos that carry no old branding (the navy overlay
-- is added by the site). Captions reuse the existing headlines; replace the photos any time under
-- Home Slider in AdminCP.
UPDATE `hero_carousel` SET `status` = 'active', `image_path` = 'images/site/banner-courses.jpg',
    `title` = 'Building Knowledge, Inspiring Excellence',
    `subtitle` = 'Empowering students with quality education, strong values, and the skills to succeed in a changing world.'
    WHERE `display_order` = 1;
UPDATE `hero_carousel` SET `status` = 'active', `image_path` = 'images/site/about-story.jpg',
    `title` = 'Nurturing Young Minds, Building Bright Futures',
    `subtitle` = 'A caring, joyful classroom where every child is encouraged to learn, ask questions and grow with confidence.'
    WHERE `display_order` = 2;
UPDATE `hero_carousel` SET `status` = 'active', `image_path` = 'images/site/banner-admission.jpg',
    `title` = 'Strong Character, Strong Foundations',
    `subtitle` = 'Solid academics and activities that prepare our students to lead with honesty and purpose.'
    WHERE `display_order` = 3;

-- Facilities cards for the home page and the Facilities page. These are the same six cards the
-- Facilities page already showed by default; edit or delete any that do not apply (AdminCP > Feature Cards).
INSERT INTO `feature_cards` (`section`, `icon`, `title`, `description`, `display_order`, `status`)
SELECT 'facilities', v.icon, v.title, v.description, v.display_order, 'active' FROM (
    SELECT 'fas fa-chalkboard' icon, 'Bright Classrooms' title, 'Comfortable, well-lit classrooms that keep students focused and engaged.' description, 1 display_order
    UNION ALL SELECT 'fas fa-book-open', 'Library', 'A quiet reading space with books that build a love of learning.', 2
    UNION ALL SELECT 'fas fa-computer', 'Computer Lab', 'Hands-on digital skills in a supervised, modern lab.', 3
    UNION ALL SELECT 'fas fa-flask', 'Science Learning', 'Practical experiments that bring science lessons to life.', 4
    UNION ALL SELECT 'fas fa-futbol', 'Sports and Play', 'Open spaces for exercise, teamwork and healthy play.', 5
    UNION ALL SELECT 'fas fa-shield-heart', 'Safe Environment', 'A secure, caring campus where every child is looked after.', 6
) v WHERE NOT EXISTS (SELECT 1 FROM `feature_cards` f WHERE f.`section` = 'facilities');
