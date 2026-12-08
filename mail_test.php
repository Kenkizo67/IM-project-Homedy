<?php
// Email checkup. Run in the project folder:   php83 mail_test.php you@gmail.com
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/includes/mail.php';

function ok(string $m) { echo "  OK    $m\n"; }
function bad(string $m) { echo "  FAIL  $m\n"; }

echo "1. Settings\n";
is_file(__DIR__ . '/config.mail.php') ? ok('config.mail.php found') : bad('config.mail.php is missing (copy config.mail.example.php to config.mail.php and fill it in)');
MAIL_ENABLED ? ok('MAIL_ENABLED is true') : bad('MAIL_ENABLED is false');
MAIL_HOST !== '' ? ok('host ' . MAIL_HOST . ':' . MAIL_PORT . ' (' . (MAIL_SECURE ?: 'no encryption') . ')') : bad('MAIL_HOST is empty');
MAIL_USER !== '' ? ok('user ' . MAIL_USER) : bad('MAIL_USER is empty');
$pw = preg_replace('/\s+/', '', MAIL_PASS);
if (MAIL_PASS === '' || MAIL_PASS === 'your-16-letter-app-password') { bad('MAIL_PASS is not filled in'); }
elseif (strlen($pw) !== 16 && str_contains(MAIL_HOST, 'gmail')) { bad('MAIL_PASS is ' . strlen($pw) . ' characters; a Gmail App password is exactly 16 letters (your normal password will not work)'); }
else { ok('password filled in'); }

echo "2. PHP\n";
extension_loaded('openssl') ? ok('openssl extension loaded') : bad('openssl extension missing. Run: apk add php83-openssl ca-certificates');

echo "3. Connection\n";
$fp = @stream_socket_client('tcp://' . MAIL_HOST . ':' . MAIL_PORT, $en, $es, 6);
if (!$fp) { bad("cannot reach " . MAIL_HOST . ":" . MAIL_PORT . " ($es). No internet, or the port is blocked."); exit(1); }
fclose($fp); ok('server reachable');

echo "4. Sending a test email to " . ($argv[1] ?? '(no address given)') . "\n";
$to = $argv[1] ?? '';
if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { bad('give an address: php83 mail_test.php you@gmail.com'); exit(1); }
try {
    smtp_send($to, 'HomeDy email test', "It works! Your HomeDy email settings are correct.\n");
    ok('sent. Check the inbox (and Spam) of ' . $to);
} catch (Throwable $e) {
    bad($e->getMessage());
    exit(1);
}
