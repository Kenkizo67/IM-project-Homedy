<?php
require_once __DIR__ . '/includes/init.php';

if (!is_logged_in()) {
    redirect('login.php');
}
$pdo = db();
$uid = (int) $_SESSION['user_id'];

// Small JSON answer for the bell's auto-refresh.
if (isset($_GET['count'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['unread' => unread_notifications($uid)]);
    exit;
}

// Open one notification: mark it read, then go to its page.
if (isset($_GET['go'])) {
    $s = $pdo->prepare('SELECT notification_id, link FROM notifications WHERE notification_id = ? AND user_id = ?');
    $s->execute([(int) $_GET['go'], $uid]);
    $n = $s->fetch();
    if ($n) {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ?')->execute([(int) $n['notification_id'], $uid]);
        $link = (string) ($n['link'] ?? '');
        // Only internal pages (no scheme, no leading slash).
        if ($link !== '' && preg_match('#^[A-Za-z0-9_][A-Za-z0-9_./?=&-]*$#', $link) && !str_contains($link, '..')) {
            redirect($link);
        }
    }
    redirect('notifications.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check($_POST['csrf'] ?? null)) {
        flash('error', 'Your session expired. Please try again.');
    } elseif (($_POST['action'] ?? '') === 'read_all') {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0')->execute([$uid]);
        flash('success', 'All notifications marked as read.');
    } elseif (($_POST['action'] ?? '') === 'clear') {
        $pdo->prepare('DELETE FROM notifications WHERE user_id = ? AND is_read = 1')->execute([$uid]);
        flash('success', 'Read notifications cleared.');
    }
    redirect('notifications.php');
}

$s = $pdo->prepare('SELECT notification_id, message, link, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY notification_id DESC LIMIT 50');
$s->execute([$uid]);
$items = $s->fetchAll();
$unread = unread_notifications($uid);

$pageTitle = 'Notifications';
include __DIR__ . '/includes/header.php';
?>
<main class="container panel-page">
  <div class="page-head">
    <h1>Notifications</h1>
    <span class="muted"><?= $unread ?> unread</span>
  </div>
  <?php if ($items): ?>
    <div class="req-actions" style="margin-bottom:14px">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="read_all"><button class="btn btn-outline btn-sm" type="submit">Mark all as read</button></form>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="clear"><button class="btn btn-ghost btn-sm" type="submit">Clear read ones</button></form>
    </div>
    <div class="notif-list">
      <?php foreach ($items as $n): ?>
        <a class="notif <?= $n['is_read'] ? '' : 'unread' ?>" href="<?= e(url('notifications.php?go=' . (int) $n['notification_id'])) ?>">
          <span class="notif-msg"><?= e($n['message']) ?></span>
          <small class="muted"><?= e(fmt_dt($n['created_at'])) ?></small>
        </a>
      <?php endforeach; ?>
    </div>
  <?php else: ?>
    <div class="empty">No notifications yet. You'll see updates about your requests and profile here.</div>
  <?php endif; ?>
</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
