<?php
require_once __DIR__ . '/includes/init.php';

if (!is_logged_in()) {
    redirect('login.php');
}

const PW_MAX_ATTEMPTS = 10;
const PW_LOCK_SECONDS = 15;

$pdo  = db();
$uid  = (int) $_SESSION['user_id'];
$role = $_SESSION['role'];

// ---- Change password ------------------------------------------------------
$pwErrors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'change_password') {
    $current = (string) ($_POST['current_password'] ?? '');
    $new     = (string) ($_POST['new_password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');
    $lockedUntil = (int) ($_SESSION['pw_locked_until'] ?? 0);

    if (!csrf_check($_POST['csrf'] ?? null)) {
        $pwErrors[] = 'Your session expired. Please try again.';
    } elseif ($lockedUntil > time()) {
        $pwErrors[] = 'Too many wrong attempts. Please wait ' . ($lockedUntil - time()) . ' seconds.';
    } elseif (strlen($new) < 8) {
        $pwErrors[] = 'New password must be at least 8 characters.';
    } elseif (strlen($new) > 72) {
        $pwErrors[] = 'New password must be 72 characters or fewer.';
    } elseif ($new !== $confirm) {
        $pwErrors[] = 'New passwords do not match.';
    } else {
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE user_id = ?');
        $stmt->execute([$uid]);
        $hash = (string) $stmt->fetchColumn();

        if (!password_verify($current, $hash)) {
            $_SESSION['pw_attempts'] = (int) ($_SESSION['pw_attempts'] ?? 0) + 1;
            if ($_SESSION['pw_attempts'] >= PW_MAX_ATTEMPTS) {
                $_SESSION['pw_attempts'] = 0;
                $_SESSION['pw_locked_until'] = time() + PW_LOCK_SECONDS;
            }
            $pwErrors[] = 'Your current password is incorrect.';
        } elseif (password_verify($new, $hash)) {
            $pwErrors[] = 'Your new password must be different from your current one.';
        } else {
            $_SESSION['pw_attempts'] = 0;
            // Throttle: one confirmation email per minute.
            $recent = $pdo->prepare('SELECT COUNT(*) FROM password_changes WHERE user_id = ? AND created_at > ?');
            $recent->execute([$uid, date('Y-m-d H:i:s', time() - 60)]);
            if ((int) $recent->fetchColumn() > 0) {
                $pwErrors[] = 'A confirmation email was just sent. Please wait a minute before asking for another.';
            } else {
                $mailTo = $pdo->prepare('SELECT email, first_name FROM users WHERE user_id = ?');
                $mailTo->execute([$uid]);
                $acct = $mailTo->fetch();
                // The password is NOT changed here. It is only stored (hashed) until the emailed link is confirmed.
                $token = request_password_change($pdo, $uid, $new);
                if (send_password_confirmation($acct['email'], $acct['first_name'], $token)) {
                    flash('success', 'We emailed a confirmation link to ' . $acct['email'] . '. Your password will change only after you open that link (valid for ' . PW_CHANGE_MINUTES . ' minutes).');
                    redirect('profile.php');
                }
                $pwErrors[] = 'We could not send the confirmation email, so your password was not changed. Please check the email settings and try again.';
            }
        }
    }
}

// ---- Update profile info (email is not editable) ---------------------------
$profErrors = [];
$categories = [];
if ($role === 'worker') {
    $categories = $pdo->query('SELECT category_id, category_name FROM service_categories ORDER BY category_name')->fetchAll();
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_profile') {
    $in = [];
    foreach (['first_name', 'last_name', 'username', 'address', 'contact_number'] as $f) {
        $in[$f] = trim((string) ($_POST[$f] ?? ''));
    }
    $in['skills'] = array_values(array_unique(array_map('intval', (array) ($_POST['skills'] ?? []))));

    if (!csrf_check($_POST['csrf'] ?? null)) {
        $profErrors[] = 'Your session expired. Please try again.';
    }
    if ($in['first_name'] === '' || mb_strlen($in['first_name']) > 50) {
        $profErrors[] = 'First name is required (max 50 characters).';
    }
    if ($in['last_name'] === '' || mb_strlen($in['last_name']) > 50) {
        $profErrors[] = 'Last name is required (max 50 characters).';
    }
    if (!preg_match('/^[A-Za-z0-9_]{3,50}$/', $in['username'])) {
        $profErrors[] = 'Username must be 3–50 characters: letters, numbers and underscores only.';
    }
    if (!preg_match('/^[0-9+\-\s()]{7,20}$/', $in['contact_number'])) {
        $profErrors[] = 'Please enter a valid contact number.';
    }
    if ($role !== 'admin' && ($in['address'] === '' || mb_strlen($in['address']) > 255)) {
        $profErrors[] = 'Address is required (max 255 characters).';
    }
    if ($role === 'worker') {
        $validIds = array_map('intval', array_column($categories, 'category_id'));
        if (!$in['skills']) {
            $profErrors[] = 'Please select at least one skill.';
        } elseif (array_diff($in['skills'], $validIds)) {
            $profErrors[] = 'One of the selected skills is not valid.';
        }
    }
    if (!$profErrors) {
        $dup = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ? AND user_id <> ?');
        $dup->execute([$in['username'], $uid]);
        if ((int) $dup->fetchColumn() > 0) {
            $profErrors[] = 'That username is already taken.';
        }
    }
    if (!$profErrors) {
        try {
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE users SET first_name = ?, last_name = ?, username = ? WHERE user_id = ?')
                ->execute([$in['first_name'], $in['last_name'], $in['username'], $uid]);
            if ($role === 'customer') {
                $pdo->prepare('UPDATE customers SET address = ?, contact_number = ? WHERE user_id = ?')
                    ->execute([$in['address'], $in['contact_number'], $uid]);
            } elseif ($role === 'worker') {
                $pdo->prepare('UPDATE workers SET address = ?, contact_number = ? WHERE user_id = ?')
                    ->execute([$in['address'], $in['contact_number'], $uid]);
                $w = $pdo->prepare('SELECT worker_id FROM workers WHERE user_id = ?');
                $w->execute([$uid]);
                $wid = (int) $w->fetchColumn();
                $pdo->prepare('DELETE FROM worker_skills WHERE worker_id = ?')->execute([$wid]);
                $ins = $pdo->prepare('INSERT INTO worker_skills (worker_id, category_id) VALUES (?, ?)');
                foreach ($in['skills'] as $cid) {
                    $ins->execute([$wid, $cid]);
                }
            } else {
                $pdo->prepare('INSERT INTO admins (user_id, contact_number) VALUES (?, ?) ON DUPLICATE KEY UPDATE contact_number = VALUES(contact_number)')
                    ->execute([$uid, $in['contact_number']]);
            }
            $pdo->commit();
            $_SESSION['first_name'] = $in['first_name'];
            flash('success', 'Your profile has been updated.');
            redirect('profile.php');
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            error_log('Profile update failed: ' . $ex->getMessage());
            $profErrors[] = $ex->getCode() === '23000' ? 'That username is already taken.' : 'Could not save your profile. Please try again.';
        }
    }
}

// ---- Upload more documents (workers) --------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $role === 'worker' && ($_POST['action'] ?? '') === 'upload_documents') {
    $tooBig = empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
    $wk = $pdo->prepare('SELECT worker_id FROM workers WHERE user_id = ?');
    $wk->execute([$uid]);
    $wid = (int) $wk->fetchColumn();
    if ($tooBig) {
        $docErrors[] = 'The files are too large to send together (limit ' . ini_get('post_max_size') . ').';
    } elseif (!csrf_check($_POST['csrf'] ?? null)) {
        $docErrors[] = 'Your session expired. Please try again.';
    } elseif ($wid) {
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM worker_documents WHERE worker_id = ?');
        $cnt->execute([$wid]);
        [$docErrors, $items] = validate_documents(uploaded_documents(), (array) ($_POST['doc_type'] ?? []), true, (int) $cnt->fetchColumn());
        if (!$docErrors) {
            $moved = [];
            try {
                $pdo->beginTransaction();
                $moved = store_documents($pdo, $wid, $items);
                // New documents put a rejected worker back in the admin's review queue.
                $pdo->prepare('UPDATE workers SET rejection_reason = NULL, rejected_at = NULL WHERE worker_id = ? AND is_verified = 0')->execute([$wid]);
                $pdo->commit();
                flash('success', 'Documents uploaded. An admin will review them.');
                redirect('profile.php');
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                delete_files($moved);
                error_log('Document upload failed: ' . $ex->getMessage());
                $docErrors[] = 'Could not save your documents. Please try again.';
            }
        }
    }
}

// ---- Load profile ---------------------------------------------------------
$stmt = $pdo->prepare('SELECT username, first_name, last_name, email, role FROM users WHERE user_id = ?');
$stmt->execute([$uid]);
$user = $stmt->fetch();

$contact = null;
$address = null;
$verified = null;
$rejection = null;
$skills = [];
$docs = [];
$docErrors = [];

if ($role === 'customer') {
    $s = $pdo->prepare('SELECT address, contact_number FROM customers WHERE user_id = ?');
    $s->execute([$uid]);
    $p = $s->fetch() ?: [];
    $address = $p['address'] ?? null;
    $contact = $p['contact_number'] ?? null;
} elseif ($role === 'worker') {
    $s = $pdo->prepare('SELECT worker_id, address, contact_number, is_verified, rejection_reason, rejected_at FROM workers WHERE user_id = ?');
    $s->execute([$uid]);
    $p = $s->fetch() ?: [];
    $address  = $p['address'] ?? null;
    $contact  = $p['contact_number'] ?? null;
    $verified = !empty($p['is_verified']);
    $rejection = (!$verified && !empty($p['rejected_at'])) ? (string) $p['rejection_reason'] : null;
    if (!empty($p['worker_id'])) {
        $k = $pdo->prepare(
            'SELECT c.category_name FROM worker_skills ws
             JOIN service_categories c ON c.category_id = ws.category_id
             WHERE ws.worker_id = ? ORDER BY c.category_name'
        );
        $k->execute([(int) $p['worker_id']]);
        $skills = $k->fetchAll(PDO::FETCH_COLUMN);
        $dq = $pdo->prepare('SELECT document_id, doc_type, original_name, file_size, date_uploaded FROM worker_documents WHERE worker_id = ? ORDER BY document_id');
        $dq->execute([(int) $p['worker_id']]);
        $docs = $dq->fetchAll();
    }
} else {
    $s = $pdo->prepare('SELECT contact_number FROM admins WHERE user_id = ?');
    $s->execute([$uid]);
    $contact = $s->fetchColumn() ?: null;
}

$form = [
    'first_name'     => $user['first_name'],
    'last_name'      => $user['last_name'],
    'username'       => $user['username'],
    'address'        => (string) $address,
    'contact_number' => (string) $contact,
    'skills'         => [],
];
if ($role === 'worker' && !empty($p['worker_id'])) {
    $sk = $pdo->prepare('SELECT category_id FROM worker_skills WHERE worker_id = ?');
    $sk->execute([(int) $p['worker_id']]);
    $form['skills'] = array_map('intval', $sk->fetchAll(PDO::FETCH_COLUMN));
}
if (($_POST['action'] ?? '') === 'update_profile' && $profErrors) {
    $form = array_merge($form, $_POST);   // keep what the person typed
}

$initials = strtoupper(mb_substr($user['first_name'], 0, 1) . mb_substr($user['last_name'], 0, 1));

$pageTitle = 'My profile';
$activeNav = 'profile';
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/subnav.php';
?>
<main class="container panel-page">
  <div class="card form-card">
    <div class="profile-head">
      <div class="avatar" aria-hidden="true"><?= e($initials) ?></div>
      <div>
        <h1 style="margin:0;font-size:1.6rem"><?= e($user['first_name'] . ' ' . $user['last_name']) ?></h1>
        <span class="chip chip-accepted"><?= e(ucfirst($user['role'])) ?></span>
        <?php if ($verified !== null): ?>
          <?= $verified ? '<span class="chip chip-accepted">Verified</span>' : ($rejection !== null ? '<span class="chip chip-rejected">Documents rejected</span>' : '<span class="chip chip-pending">Pending verification</span>') ?>
        <?php endif; ?>
      </div>
    </div>

    <dl class="details">
      <dt>Full name</dt><dd><?= e($user['first_name'] . ' ' . $user['last_name']) ?></dd>
      <dt>Username</dt><dd>@<?= e($user['username']) ?></dd>
      <dt>Email address</dt><dd><?= e($user['email']) ?></dd>
      <dt>Contact number</dt><dd><?= $contact ? e($contact) : '—' ?></dd>
      <dt>Address</dt><dd><?= $role === 'admin' ? '<span class="muted">Not applicable</span>' : ($address ? e($address) : '—') ?></dd>
      <?php if ($role === 'worker'): ?>
        <dt>Skills</dt>
        <dd>
          <?php if ($skills): ?>
            <span class="tags" style="margin:0"><?php foreach ($skills as $sk): ?><span class="tag"><?= e($sk) ?></span><?php endforeach; ?></span>
          <?php else: ?>—<?php endif; ?>
        </dd>
      <?php endif; ?>
    </dl>
  </div>

  <div class="card form-card" style="margin-top:20px">
    <h2 style="font-size:1.25rem">Edit profile</h2>
    <?php if ($profErrors): ?>
      <div class="alert alert-error" role="alert"><ul><?php foreach ($profErrors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
    <form method="post" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update_profile">
      <div class="field">
        <label for="first_name">First name</label>
        <input id="first_name" name="first_name" maxlength="50" required value="<?= e($form['first_name']) ?>" autocomplete="given-name">
      </div>
      <div class="field">
        <label for="last_name">Last name</label>
        <input id="last_name" name="last_name" maxlength="50" required value="<?= e($form['last_name']) ?>" autocomplete="family-name">
      </div>
      <div class="field">
        <label for="username">Username</label>
        <input id="username" name="username" maxlength="50" required value="<?= e($form['username']) ?>" autocomplete="username">
      </div>
      <div class="field">
        <label for="email_ro">Email address</label>
        <input id="email_ro" value="<?= e($user['email']) ?>" disabled>
        <small class="muted">Your email address can't be changed.</small>
      </div>
      <div class="field">
        <label for="contact_number">Contact number</label>
        <input id="contact_number" name="contact_number" maxlength="20" required value="<?= e($form['contact_number']) ?>" autocomplete="tel" inputmode="tel">
      </div>
      <?php if ($role !== 'admin'): ?>
      <div class="field">
        <label for="address">Address</label>
        <input id="address" name="address" maxlength="255" required value="<?= e($form['address']) ?>" autocomplete="street-address">
      </div>
      <?php endif; ?>
      <?php if ($role === 'worker'): ?>
      <div class="field">
        <label>Your skills <small class="muted">(select at least one)</small></label>
        <div class="check-grid">
          <?php foreach ($categories as $c): ?>
            <label class="check">
              <input type="checkbox" name="skills[]" value="<?= (int) $c['category_id'] ?>" <?= in_array((int) $c['category_id'], $form['skills'], true) ? 'checked' : '' ?>>
              <span><?= e($c['category_name']) ?></span>
            </label>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>
      <button type="submit" class="btn btn-primary">Save changes</button>
    </form>
  </div>

  <?php if ($role === 'worker'): ?>
  <div class="card form-card" style="margin-top:20px">
    <h2 style="font-size:1.25rem">My verification documents</h2>
    <?php if ($rejection !== null): ?>
      <div class="alert alert-error" role="alert">
        <strong>An admin could not verify your documents.</strong><br>
        Reason: <?= nl2br(e($rejection)) ?><br>
        Please upload a new document below. Your profile goes back to review once you do.
      </div>
    <?php endif; ?>
    <?php if ($docErrors): ?>
      <div class="alert alert-error" role="alert"><ul><?php foreach ($docErrors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
    <?php if (!$docs): ?><p class="muted">No documents yet.</p><?php endif; ?>
    <?php foreach ($docs as $doc): ?>
      <div class="doc-item">
        <div><strong><?= e($doc['doc_type']) ?></strong><br>
          <span class="muted"><?= e($doc['original_name']) ?> · <?= e(format_bytes((int) $doc['file_size'])) ?> · <?= e(fmt_dt($doc['date_uploaded'])) ?></span></div>
        <div class="doc-actions"><a class="btn btn-outline btn-sm" target="_blank" rel="noopener" href="<?= e(url('document.php?id=' . (int) $doc['document_id'])) ?>">Open</a></div>
      </div>
    <?php endforeach; ?>
    <form method="post" enctype="multipart/form-data" style="margin-top:16px" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="upload_documents">
      <div class="field"><label>Add more documents</label><?php render_document_fields(); ?></div>
      <button type="submit" class="btn btn-primary">Upload</button>
    </form>
  </div>
  <?php endif; ?>

  <div class="card form-card" style="margin-top:20px">
    <h2 style="font-size:1.25rem">Change password</h2>
    <p class="muted">For your security, we'll email you a confirmation link. Your password changes only after you open it.</p>

    <?php if ($pwErrors): ?>
      <div class="alert alert-error" role="alert">
        <ul><?php foreach ($pwErrors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul>
      </div>
    <?php endif; ?>

    <form method="post" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="change_password">
      <div class="field">
        <label for="current_password">Current password</label>
        <input id="current_password" type="password" name="current_password" required autocomplete="current-password">
      </div>
      <div class="field">
        <label for="new_password">New password</label>
        <input id="new_password" type="password" name="new_password" minlength="8" maxlength="72" required autocomplete="new-password">
        <small class="muted">At least 8 characters.</small>
      </div>
      <div class="field">
        <label for="confirm_password">Confirm new password</label>
        <input id="confirm_password" type="password" name="confirm_password" minlength="8" maxlength="72" required autocomplete="new-password">
      </div>
      <button type="submit" class="btn btn-primary">Send confirmation email</button>
    </form>
  </div>
</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
