<?php
// PLACE THIS FILE IN: project root (top folder)  (profile.php)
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
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?')
                ->execute([password_hash($new, PASSWORD_DEFAULT), $uid]);
            session_regenerate_id(true);
            notify_user($uid, 'Your password was changed.', 'profile.php');
            $acct = $pdo->prepare('SELECT email, first_name FROM users WHERE user_id = ?');
            $acct->execute([$uid]);
            $acct = $acct->fetch();
            send_password_changed_notice($acct['email'], $acct['first_name']);   // notice only, no link
            flash('success', 'Your password was changed.');
            redirect('profile.php');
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

    // Admins may change their email address once.
    $newEmail = null;
    $oldEmail = null;
    if ($role === 'admin') {
        $st = $pdo->prepare('SELECT u.email, a.email_changed FROM users u JOIN admins a ON a.user_id = u.user_id WHERE u.user_id = ?');
        $st->execute([$uid]);
        $cur = $st->fetch() ?: ['email' => '', 'email_changed' => 1];
        $given = trim((string) ($_POST['email'] ?? ''));
        if (!(int) $cur['email_changed'] && $given !== '' && strcasecmp($given, (string) $cur['email']) !== 0) {
            $newEmail = $given;
            $oldEmail = (string) $cur['email'];
        }
    }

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
    if ($newEmail !== null && !$profErrors) {
        if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || mb_strlen($newEmail) > 100) {
            $profErrors[] = 'Please enter a valid email address.';
        } else {
            $hs = $pdo->prepare('SELECT password_hash FROM users WHERE user_id = ?');
            $hs->execute([$uid]);
            if (!password_verify((string) ($_POST['email_password'] ?? ''), (string) $hs->fetchColumn())) {
                $profErrors[] = 'Enter your current password to change your email address.';
            } else {
                $de = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email = ? AND user_id <> ?');
                $de->execute([$newEmail, $uid]);
                if ((int) $de->fetchColumn() > 0) {
                    $profErrors[] = 'That email address is already used by another account.';
                }
            }
        }
    }
    $oldPhoto = (string) $pdo->query('SELECT photo FROM users WHERE user_id = ' . $uid)->fetchColumn() ?: null;
    $newPhoto = $oldPhoto;          // what will be stored
    $savedNow = null;               // a file written during this request (removed again if the save fails)
    if (!$profErrors) {
        if (($up = uploaded_photo()) !== null) {
            [$savedNow, $photoErr] = save_profile_photo($up);
            if ($photoErr !== null) {
                $profErrors[] = $photoErr;
            } else {
                $newPhoto = $savedNow;
            }
        } elseif (!empty($_POST['remove_photo'])) {
            $newPhoto = null;
        }
    }
    if (!$profErrors) {
        try {
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE users SET first_name = ?, last_name = ?, username = ?, photo = ? WHERE user_id = ?')
                ->execute([$in['first_name'], $in['last_name'], $in['username'], $newPhoto, $uid]);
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
                if ($newEmail !== null) {
                    $pdo->prepare('UPDATE users SET email = ? WHERE user_id = ?')->execute([$newEmail, $uid]);
                    $pdo->prepare('UPDATE admins SET email_changed = 1 WHERE user_id = ?')->execute([$uid]);
                }
            }
            $pdo->commit();
            if ($newPhoto !== $oldPhoto) {
                delete_profile_photo($oldPhoto);
            }
            $_SESSION['first_name'] = $in['first_name'];
            if ($newEmail !== null) {
                send_mail($oldEmail, APP_NAME . ': your email address was changed', "Hi {$in['first_name']},\n\nThe email address on your " . APP_NAME . " admin account was changed to $newEmail. If this was not you, contact the Superadmin right away." . mail_sign());
                send_mail($newEmail, APP_NAME . ': email address updated', "Hi {$in['first_name']},\n\nThis address is now the email on your " . APP_NAME . " admin account." . mail_sign());
            }
            flash('success', 'Your profile has been updated.');
            redirect('profile.php');
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            delete_profile_photo($savedNow);
            error_log('Profile update failed: ' . $ex->getMessage());
            $profErrors[] = $ex->getCode() === '23000' ? 'That username is already taken.' : 'Could not save your profile. Please try again.';
        }
    }
}

$docErrors = [];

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
$stmt = $pdo->prepare('SELECT username, first_name, last_name, email, role, photo FROM users WHERE user_id = ?');
$stmt->execute([$uid]);
$user = $stmt->fetch();

$contact = null;
$address = null;
$verified = null;
$rejection = null;
$skills = [];
$docs = [];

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

$editing = $profErrors || (($_GET['edit'] ?? '') === '1');

$emailLocked = true;
if ($role === 'admin') {
    $ec = $pdo->prepare('SELECT email_changed FROM admins WHERE user_id = ?');
    $ec->execute([$uid]);
    $emailLocked = (int) $ec->fetchColumn() === 1;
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
      <?= avatar_html($uid, $user['photo'], $initials, 'avatar-lg') ?>
      <div>
        <h1 style="margin:0;font-size:1.6rem"><?= e($user['first_name'] . ' ' . $user['last_name']) ?></h1>
        <span class="chip chip-accepted"><?= e(ucfirst($user['role'])) ?></span>
        <?php if ($verified !== null): ?>
          <?= $verified ? '<span class="chip chip-accepted">Verified</span>' : ($rejection !== null ? '<span class="chip chip-rejected">Documents rejected</span>' : '<span class="chip chip-pending">Pending verification</span>') ?>
        <?php endif; ?>
      </div>
    </div>

    <?php if (!$editing): ?>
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
    <div style="margin-top:18px"><a class="btn btn-primary" href="<?= e(url('profile.php?edit=1')) ?>">Edit profile</a></div>
    <?php endif; ?>
  </div>

  <?php if ($editing): ?>
  <div class="card form-card" style="margin-top:20px">
    <h2 style="font-size:1.25rem">Edit profile</h2>
    <?php if ($profErrors): ?>
      <div class="alert alert-error" role="alert"><ul><?php foreach ($profErrors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update_profile">
      <div class="field">
        <label for="photo">Profile picture</label>
        <div class="photo-edit">
          <?= avatar_html($uid, $user['photo'], $initials, 'avatar-lg') ?>
          <div>
            <input id="photo" type="file" name="photo" accept="image/jpeg,image/png,image/webp">
            <small class="muted">JPG, PNG or WebP, up to <?= e(format_bytes(MAX_PHOTO_BYTES)) ?>. It is cropped to a square.</small>
            <?php if ($user['photo']): ?>
              <label class="check"><input type="checkbox" name="remove_photo" value="1"><span>Remove my current picture</span></label>
            <?php endif; ?>
          </div>
        </div>
      </div>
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
        <?php if ($role === 'admin' && !$emailLocked): ?>
        <label for="email">Email address</label>
        <input id="email" type="email" name="email" maxlength="100" value="<?= e($_POST['email'] ?? $user['email']) ?>" autocomplete="email">
        <small class="muted">You can change your email address only once.</small>
      </div>
      <div class="field">
        <label for="email_password">Current password <small class="muted">(only needed if you change your email)</small></label>
        <input id="email_password" type="password" name="email_password" autocomplete="current-password">
        <?php else: ?>
        <label for="email_ro">Email address</label>
        <input id="email_ro" value="<?= e($user['email']) ?>" disabled>
        <small class="muted"><?= $role === 'admin' ? 'You already used your one-time email change.' : "Your email address can't be changed." ?></small>
        <?php endif; ?>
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
      <div class="cta-row">
        <button type="submit" class="btn btn-primary">Save changes</button>
        <a class="btn btn-outline" href="<?= e(url('profile.php')) ?>">Cancel</a>
      </div>
    </form>
  </div>
  <?php endif; ?>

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
    <p class="muted">Enter your current password to set a new one. We'll email you a notice when it changes. Forgot it? <a href="<?= e(url('forgot_password.php')) ?>">Reset it by email</a>.</p>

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
      <button type="submit" class="btn btn-primary">Change password</button>
    </form>
  </div>
</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
