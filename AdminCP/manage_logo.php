<?php
// The logo and favicon now live in AdminCP > Page Content > Logo & Favicon.
require_once '../includes/config.php';
require_once __DIR__ . '/includes/admin_guard.php';
header('Location: manage_content.php?tab=logo' . (isset($_GET['favicon']) ? '#favicon' : ''));
exit;
