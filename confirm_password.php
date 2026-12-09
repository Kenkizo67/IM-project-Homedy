<?php
require_once __DIR__ . '/includes/init.php';

// Opened from the email link. The secret token in the link is the proof; no login needed.
$token = (string) ($_GET['token'] ?? $_POST['token'] ?? '');
$pdo = db();
$pending = null;

if (preg_match('/^[0-9a-f]{64}$/', $token)) {
    $q = $pdo->prepare(
        'SELECT pc.change_id, pc.user_id, pc.new_hash, u.email, u.first_name
         FROM password_changes pc JOIN users u ON u.user_id = pc.user_id
         WHERE pc.token_hash = ? AND pc.expires_at > ?'
    );
    $q->execute([hash('sha256', $token), date('Y-m-d H:i:s')]);
    $pending = $q->fetch() ?: null;
}

$done = false;
// Applying needs a POST (a button press), so email scanners that just open links can't confirm it.
if ($pending && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo->beginTransaction();
    $pdo->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?')->execute([$pending['new_hash'], (int) $pending['user_id']]);
    $pdo->prepare('DELETE FROM password_changes WHERE user_id = ?')->execute([(int) $pending['user_id']]);
    $pdo->commit();
    notify_user((int) $pending['user_id'], 'Your password was changed.', 'profile.php');
    send_password_changed_notice($pending['email'], $pending['first_name']);
    if (is_logged_in() && (int) $_SESSION['user_id'] === (int) $pending['user_id']) {
        session_regenerate_id(true);
    }
    $done = true;
}

$pageTitle = 'Confirm password change';
$bodyClass = 'page-auth';
include __DIR__ . '/includes/header.php';
?>
<main class="auth-wrap">
  <div class="auth-card">
    <?php if ($done): ?>
      <h1>Password changed</h1>
      <p class="muted">Your password has been updated. We also sent you an email to let you know.</p>
      <a class="btn btn-primary btn-block" href="<?= e(url('login.php')) ?>">Log in</a>
    <?php elseif ($pending): ?>
      <h1>Confirm password change</h1>
      <p class="muted">Press the button to finish changing the password for <?= e($pending['email']) ?>.</p>
      <form method="post">
        <input type="hidden" name="token" value="<?= e($token) ?>">
        <button type="submit" class="btn btn-primary btn-block">Yes, change my password</button>
      </form>
    <?php else: ?>
      <h1>Link not valid</h1>
      <p class="muted">This confirmation link is invalid, already used, or expired. Request a new one from your profile page.</p>
      <a class="btn btn-outline btn-block" href="<?= e(url('profile.php')) ?>">Go to profile</a>
    <?php endif; ?>
  </div>
</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
