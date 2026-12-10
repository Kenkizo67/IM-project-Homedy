<?php
// PLACE THIS FILE IN: includes/  (includes/photos.php)
declare(strict_types=1);

/*
 * Profile pictures.
 * Files live in storage/profile_photos under a random 32-character name (no extension). Nobody opens them by
 * URL: photo.php checks the login first. When the GD extension exists the picture is re-drawn as a square
 * JPEG, which also removes anything hidden inside the file.
 */

if (!defined('PHOTO_DIR'))       { define('PHOTO_DIR', dirname(__DIR__) . '/storage/profile_photos'); }
if (!defined('MAX_PHOTO_BYTES')) { define('MAX_PHOTO_BYTES', 3 * 1024 * 1024); }

function ensure_photo_dir(): void
{
    if (!is_dir(PHOTO_DIR) && !mkdir(PHOTO_DIR, 0755, true) && !is_dir(PHOTO_DIR)) {
        throw new RuntimeException('Could not create the photos folder.');
    }
    if (!is_file(PHOTO_DIR . '/.htaccess')) {
        @file_put_contents(PHOTO_DIR . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
    }
    if (!is_file(PHOTO_DIR . '/index.html')) {
        @file_put_contents(PHOTO_DIR . '/index.html', "<!doctype html><title>Forbidden</title>\n");
    }
}

/** The uploaded "photo" field, or null when nothing was chosen. */
function uploaded_photo(string $field = 'photo'): ?array
{
    $f = $_FILES[$field] ?? null;
    if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    return $f;
}

/**
 * Checks and saves a picture.
 * @return array{0: ?string, 1: ?string} [stored name, error message]
 */
function save_profile_photo(array $f): array
{
    if (($f['error'] ?? 0) !== UPLOAD_ERR_OK) {
        return [null, in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'That picture is too large.' : 'The picture could not be uploaded. Please try again.'];
    }
    if ((int) $f['size'] > MAX_PHOTO_BYTES) {
        return [null, 'The picture must be ' . format_bytes(MAX_PHOTO_BYTES) . ' or smaller.'];
    }
    $tmp  = (string) $f['tmp_name'];
    $info = @getimagesize($tmp);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        return [null, 'Please choose a JPG, PNG or WebP picture.'];
    }
    if ($info[0] * $info[1] > 40_000_000) {
        return [null, 'That picture has too many pixels. Please choose a smaller one.'];
    }
    ensure_photo_dir();
    $name = bin2hex(random_bytes(16));
    $dest = PHOTO_DIR . '/' . $name;

    if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
        $src = @imagecreatefromstring((string) file_get_contents($tmp));
        if ($src === false) {
            return [null, 'That picture could not be read.'];
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $side = min($w, $h);
        $dst = imagecreatetruecolor(400, 400);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));   // transparent PNGs get a white background
        imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), 400, 400, $side, $side);
        $ok = imagejpeg($dst, $dest, 85);
        imagedestroy($src);
        imagedestroy($dst);
    } else {
        $ok = is_uploaded_file($tmp) ? move_uploaded_file($tmp, $dest) : @copy($tmp, $dest);
    }
    if (!$ok) {
        return [null, 'Could not save the picture. Please try again.'];
    }
    @chmod($dest, 0644);
    return [$name, null];
}

function delete_profile_photo(?string $name): void
{
    if ($name !== null && preg_match('/^[a-f0-9]{32}$/', $name) && is_file(PHOTO_DIR . '/' . $name)) {
        @unlink(PHOTO_DIR . '/' . $name);
    }
}

/** A round picture, or the person's initials when there is none. */
function avatar_html(int $userId, ?string $photo, string $initials, string $extraClass = ''): string
{
    $cls = trim('avatar ' . $extraClass);
    if ($photo !== null && preg_match('/^[a-f0-9]{32}$/', $photo)) {
        return '<img class="' . e($cls) . '" src="' . e(url('photo.php?u=' . $userId . '&v=' . $photo)) . '" alt="">';
    }
    return '<div class="' . e($cls) . '" aria-hidden="true">' . e($initials) . '</div>';
}
