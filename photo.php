<?php
// PLACE THIS FILE IN: project root (top folder)  (photo.php)
// Shows a profile picture to logged-in users only.
require_once __DIR__ . '/includes/init.php';

if (!is_logged_in()) {
    http_response_code(403);
    exit;
}

$stmt = db()->prepare('SELECT photo FROM users WHERE user_id = ?');
$stmt->execute([(int) ($_GET['u'] ?? 0)]);
$name = (string) $stmt->fetchColumn();
$path = PHOTO_DIR . '/' . $name;

if (!preg_match('/^[a-f0-9]{32}$/', $name) || !is_file($path)) {
    http_response_code(404);
    exit;
}

$head = (string) file_get_contents($path, false, null, 0, 12);
if (str_starts_with($head, "\xFF\xD8\xFF")) {
    $mime = 'image/jpeg';
} elseif (str_starts_with($head, "\x89PNG")) {
    $mime = 'image/png';
} elseif (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') {
    $mime = 'image/webp';
} else {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=86400');   // the URL changes (?v=) whenever the picture changes
header('Content-Length: ' . (string) filesize($path));
readfile($path);
