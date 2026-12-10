<?php
// PLACE THIS FILE IN: admin/  (admin/admins.php)
// Superadmin only: see all admins and create new ones.
require_once __DIR__ . '/../includes/init.php';
require_superadmin();

$pdo = db();
$errors = [];
$old = ['first_name' => '', 'last_name' => '', 'username' => '', 'email' => '', 'contact_number' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if (!csrf_check($_POST['csrf'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } elseif ($action === 'create_admin') {
        foreach ($old as $k => $_) {
            $old[$k] = trim((string) ($_POST[$k] ?? ''));
        }
        if ($old['first_name'] === '' || mb_strlen($old['first_name']) > 50) { $errors[] = 'First name is required (max 50 characters).'; }
        if ($old['last_name'] === '' || mb_strlen($old['last_name']) > 50)   { $errors[] = 'Last name is required (max 50 characters).'; }
        if (!preg_match('/^[A-Za-z0-9_]{3,50}$/', $old['username']))         { $errors[] = 'Username must be 3–50 characters: letters, numbers and underscores only.'; }
        if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($old['email']) > 100) { $errors[] = 'Please enter a valid email address.'; }
        if (!preg_match('/^[0-9+\-\s()]{7,20}$/', $old['contact_number']))   { $errors[] = 'Please enter a valid contact number.'; }
        if (!$errors) {
            $dup = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ? OR email = ?');
            $dup->execute([$old['username'], $old['email']]);
            if ((int) $dup->fetchColumn() > 0) {
                $errors[] = 'That username or email is already used by another account.';
            }
        }
        if (!$errors) {
            $temp = random_password(12);
            try {
                $pdo->beginTransaction();
                $pdo->prepare("INSERT INTO users (username, password_hash, first_name, last_name, email, role) VALUES (?, ?, ?, ?, ?, 'admin')")
                    ->execute([$old['username'], password_hash($temp, PASSWORD_DEFAULT), $old['first_name'], $old['last_name'], $old['email']]);
                $newId = (int) $pdo->lastInsertId();
                $pdo->prepare('INSERT INTO admins (user_id, contact_number, is_super) VALUES (?, ?, 0)')->execute([$newId, $old['contact_number']]);
                $pdo->commit();
                flash('success', 'Admin created. Username: ' . $old['username'] . ' · temporary password: ' . $temp . ' — give it to them now (it is not shown again) and ask them to change it in their profile.');
                redirect('admin/admins.php');
            } catch (PDOException $ex) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                error_log('Create admin failed: ' . $ex->getMessage());
                $errors[] = $ex->getCode() === '23000' ? 'That username or email is already used by another account.' : 'Could not create the admin. Please try again.';
            }
        }
    } elseif ($action === 'reset_password') {
        $uid = (int) ($_POST['user_id'] ?? 0);
        $chk = $pdo->prepare('SELECT u.username FROM users u JOIN admins a ON a.user_id = u.user_id WHERE u.user_id = ? AND a.is_super = 0');
        $chk->execute([$uid]);
        $username = $chk->fetchColumn();
        $new = $username ? admin_reset_password($pdo, $uid, 'admin') : null;
        $new
            ? flash('success', 'New temporary password for @' . $username . ': ' . $new . ' — share it with them and ask them to change it.')
            : flash('error', 'Could not reset that password.');
        redirect('admin/admins.php');
    }
}

$admins = $pdo->query(
    'SELECT u.user_id, u.username, u.first_name, u.last_name, u.email, a.contact_number, a.is_super
     FROM admins a JOIN users u ON u.user_id = a.user_id
     ORDER BY a.is_super DESC, u.user_id'
)->fetchAll();

$pageTitle = 'Admins';
$activeNav = 'admins';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/subnav.php';
?>
<main class="container panel-page">
  <div class="page-head"><h1>Admins</h1></div>

  <div class="card form-card">
    <h2 style="font-size:1.25rem">Create a new admin</h2>
    <p class="muted">New admins can verify workers and manage requests, but they cannot create other admins.</p>
    <?php if ($errors): ?>
      <div class="alert alert-error" role="alert"><ul><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
    <form method="post" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_admin">
      <div class="grid-2">
        <div class="field"><label for="first_name">First name</label><input id="first_name" name="first_name" maxlength="50" required value="<?= e($old['first_name']) ?>"></div>
        <div class="field"><label for="last_name">Last name</label><input id="last_name" name="last_name" maxlength="50" required value="<?= e($old['last_name']) ?>"></div>
        <div class="field"><label for="username">Username</label><input id="username" name="username" maxlength="50" required value="<?= e($old['username']) ?>" autocomplete="off"></div>
        <div class="field"><label for="email">Email address</label><input id="email" type="email" name="email" maxlength="100" required value="<?= e($old['email']) ?>" autocomplete="off"></div>
        <div class="field"><label for="contact_number">Contact number</label><input id="contact_number" name="contact_number" maxlength="20" required value="<?= e($old['contact_number']) ?>" inputmode="tel"></div>
      </div>
      <small class="muted">A temporary password is generated and shown once after you create the account.</small>
      <div style="margin-top:12px"><button type="submit" class="btn btn-primary">Create admin</button></div>
    </form>
  </div>

  <h2 style="font-size:1.25rem;margin-top:28px">All admins (<?= count($admins) ?>)</h2>
  <div class="req-list">
    <?php foreach ($admins as $a): ?>
      <div class="req">
        <div class="req-head">
          <span class="req-title"><?= e($a['first_name'] . ' ' . $a['last_name']) ?><small>@<?= e($a['username']) ?></small></span>
          <?= (int) $a['is_super'] === 1 ? '<span class="chip chip-accepted">Superadmin</span>' : '<span class="chip chip-pending">Admin</span>' ?>
        </div>
        <div class="req-meta">
          <span><?= e($a['email']) ?></span>
          <span><?= e((string) $a['contact_number']) ?></span>
        </div>
        <?php if ((int) $a['is_super'] === 0): ?>
          <div class="req-actions">
            <form method="post" onsubmit="return confirm('Reset the password for @<?= e($a['username']) ?>? A new temporary password will be shown once.');">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="reset_password">
              <input type="hidden" name="user_id" value="<?= (int) $a['user_id'] ?>">
              <button class="btn btn-outline btn-sm" type="submit">Reset password</button>
            </form>
          </div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
</main>
<?php include __DIR__ . '/../includes/footer.php'; ?>
