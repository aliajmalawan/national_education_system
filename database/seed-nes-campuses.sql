-- The four National Education System campuses (Main Campus + three branch campuses) (names, heads and addresses as supplied by the school).
-- For the LIVE database. Open AdminCP > Campuses once first (that adds the extra campus columns automatically),
-- then run this file in phpMyAdmin. It skips any campus that already exists, so it is safe to run twice.
-- Phone numbers, emails, photos, logos and Google Maps links can be added afterwards in AdminCP > Campuses.

INSERT INTO `campuses` (`name`, `slug`, `city`, `address`, `principal_name`, `principal_title`, `display_order`, `status`)
SELECT v.`name`, v.`slug`, v.`city`, v.`address`, v.`principal_name`, IF(v.`slug` = 'main-campus', 'Managing Director', 'Campus Head'), v.`display_order`, 'active' FROM (
    SELECT 'Main Campus' AS `name`, 'main-campus' AS `slug`, 'Rawalpindi' AS `city`, 'Near Chota Qabristan, New Shakrial, Madina Town, Rawalpindi' AS `address`, 'Muhammad Faheem Khan' AS `principal_name`, 0 AS `display_order`
    UNION ALL SELECT 'Azeem Campus', 'azeem-campus', 'Rawalpindi', 'Madni Masjid Road, Rawalpindi', 'Shabana Bibi', 1
    UNION ALL SELECT 'Nawab Campus', 'nawab-campus', 'Muzaffargarh', 'Wisnday Wali, Muzaffargarh', 'Sonia Saeed', 2
    UNION ALL SELECT 'Said Gul Campus', 'said-gul-campus', 'Rawalpindi', 'Said Gul Bazar, Rawalpindi', 'Nazma Khurram', 3
) v
WHERE NOT EXISTS (SELECT 1 FROM `campuses` c WHERE c.`slug` = v.`slug`);
