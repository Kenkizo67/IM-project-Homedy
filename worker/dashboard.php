<?php
require_once __DIR__ . '/../includes/init.php';
require_role('worker');

$wid = (int) $_SESSION['profile_id'];
$pdo = db();

$s = $pdo->prepare('SELECT is_verified, rejection_reason, rejected_at FROM workers WHERE worker_id = ?');
$s->execute([$wid]);
$me = $s->fetch() ?: [];
$verified = !empty($me['is_verified']);
$rejection = (!$verified && !empty($me['rejected_at'])) ? (string) $me['rejection_reason'] : null;

// My skills
$s = $pdo->prepare(
    'SELECT c.category_name FROM worker_skills ws
     JOIN service_categories c ON c.category_id = ws.category_id
     WHERE ws.worker_id = ? ORDER BY c.category_name'
);
$s->execute([$wid]);
$skills = $s->fetchAll(PDO::FETCH_COLUMN);

// Job counts (my own place on each request)
$s = $pdo->prepare(
    "SELECT
        COALESCE(SUM(CASE WHEN rw.status = 'selected' AND r.status = 'accepted' THEN 1 ELSE 0 END), 0) AS active,
        COALESCE(SUM(CASE WHEN rw.status = 'done' THEN 1 ELSE 0 END), 0) AS completed,
        COALESCE(SUM(CASE WHEN rw.status = 'applied' AND r.status IN ('pending', 'accepted') THEN 1 ELSE 0 END), 0) AS waiting
     FROM request_workers rw JOIN job_requests r ON r.request_id = rw.request_id
     WHERE rw.worker_id = ?"
);
$s->execute([$wid]);
$jobs = $s->fetch();

// Earnings: each worker is paid the request's price once the customer has paid
$s = $pdo->prepare(
    "SELECT
        COALESCE(SUM(CASE WHEN p.payment_status = 'paid'   THEN r.price ELSE 0 END), 0) AS paid,
        COALESCE(SUM(CASE WHEN p.payment_status = 'unpaid' THEN r.price ELSE 0 END), 0) AS unpaid
     FROM request_workers rw
     JOIN job_requests r ON r.request_id = rw.request_id
     JOIN payments p ON p.request_id = r.request_id
     WHERE rw.worker_id = ? AND rw.status = 'done'"
);
$s->execute([$wid]);
$earn = $s->fetch();

// Ratings from customers
$s = $pdo->prepare(
    'SELECT COUNT(*) AS n, AVG(rating) AS avg_rating,
            AVG(quality_rating) AS quality_rating, AVG(punctuality_rating) AS punctuality_rating,
            AVG(professionalism_rating) AS professionalism_rating, AVG(efficiency_rating) AS efficiency_rating
     FROM reviews WHERE worker_id = ?'
);
$s->execute([$wid]);
$rate = $s->fetch();
$reviewCount = (int) $rate['n'];
$avgRating = $reviewCount > 0 ? (float) $rate['avg_rating'] : null;

// Open jobs matching my skills, plus customers who picked me
$openCount = 0;
if ($verified) {
    $slot = "(SELECT COUNT(*) FROM request_workers x WHERE x.request_id = r.request_id AND x.status IN ('selected', 'done'))";
    $s = $pdo->prepare(
        "SELECT COUNT(*) FROM job_requests r
         WHERE r.status IN ('pending', 'accepted') AND r.open_to_all = 1
           AND r.category_id IN (SELECT category_id FROM worker_skills WHERE worker_id = ?)
           AND NOT EXISTS (SELECT 1 FROM request_workers rw WHERE rw.request_id = r.request_id AND rw.worker_id = ?)
           AND $slot < r.workers_needed"
    );
    $s->execute([$wid, $wid]);
    $openCount = (int) $s->fetchColumn();

    $s = $pdo->prepare(
        "SELECT COUNT(*) FROM request_workers rw JOIN job_requests r ON r.request_id = rw.request_id
         WHERE rw.worker_id = ? AND rw.status = 'invited' AND r.status IN ('pending', 'accepted')"
    );
    $s->execute([$wid]);
    $inviteCount = (int) $s->fetchColumn();
}
$inviteCount = $inviteCount ?? 0;

// Active jobs
$s = $pdo->prepare(
    "SELECT r.request_id, r.description, r.price, r.date_accepted, c.category_name,
            u.first_name, u.last_name
     FROM job_requests r
     JOIN service_categories c ON c.category_id = r.category_id
     JOIN customers cu ON cu.customer_id = r.customer_id
     JOIN users u ON u.user_id = cu.user_id
     WHERE r.request_id IN (SELECT request_id FROM request_workers WHERE worker_id = ? AND status = 'selected')
       AND r.status = 'accepted'
     ORDER BY r.request_id DESC LIMIT 5"
);
$s->execute([$wid]);
$active = $s->fetchAll();

$pageTitle = 'Worker dashboard';
$activeNav = 'dashboard';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/subnav.php';
?>
<main class="container panel-page">
  <div class="page-head">
    <h1>Hello, <?= e($_SESSION['first_name']) ?> 👋</h1>
    <?= $verified ? '<span class="chip chip-accepted">Verified</span>' : '<span class="chip chip-pending">Pending verification</span>' ?>
  </div>

  <?php if ($rejection !== null): ?>
    <div class="alert alert-error">
      <strong>Your documents were rejected.</strong> Reason: <?= e($rejection) ?>
      <a href="<?= e(url('profile.php')) ?>">Upload a new document</a>
    </div>
  <?php elseif (!$verified): ?>
    <div class="alert alert-error">
      An admin needs to verify your profile before you can see and accept jobs. Please check back soon.
    </div>
  <?php endif; ?>

  <?php if ($inviteCount > 0): ?>
    <div class="alert alert-error">
      <strong><?= $inviteCount ?></strong> customer<?= $inviteCount > 1 ? 's' : '' ?> picked you for a job.
      <a href="<?= e(url('worker/open_jobs.php')) ?>">See invitations</a>
    </div>
  <?php endif; ?>

  <div class="stats">
    <div class="stat"><div class="stat-num"><?= $openCount ?></div><div class="stat-label">Open jobs for you</div></div>
    <div class="stat"><div class="stat-num"><?= (int) $jobs['active'] ?></div><div class="stat-label">Active jobs</div></div>
    <div class="stat"><div class="stat-num"><?= (int) $jobs['waiting'] ?></div><div class="stat-label">Waiting for customer</div></div>
    <div class="stat"><div class="stat-num"><?= (int) $jobs['completed'] ?></div><div class="stat-label">Completed jobs</div></div>
    <div class="stat">
      <div class="stat-num"><?= $avgRating !== null ? e(number_format($avgRating, 1)) . ' ★' : '—' ?></div>
      <div class="stat-label">Average rating (<?= $reviewCount ?> review<?= $reviewCount === 1 ? '' : 's' ?>)</div>
    </div>
    <div class="stat"><div class="stat-num"><?= e(money($earn['paid'])) ?></div><div class="stat-label">Paid to you</div></div>
    <div class="stat"><div class="stat-num"><?= e(money($earn['unpaid'])) ?></div><div class="stat-label">Awaiting payment</div></div>
  </div>

  <?php if ($reviewCount > 0): ?>
    <div class="card" style="margin-bottom:20px">
      <strong>Your ratings</strong>
      <ul class="dims">
        <li><span>Overall Satisfaction</span><span><?= stars($avgRating) ?> <?= e(number_format($avgRating, 1)) ?></span></li>
      </ul>
      <?= dimension_averages($rate) ?>
      <p class="note">Based on <?= $reviewCount ?> customer review<?= $reviewCount === 1 ? '' : 's' ?>. Overall Satisfaction is the score shown on your public profile.</p>
    </div>
  <?php endif; ?>

  <p class="muted">Your skills:
    <?= $skills ? e(implode(', ', $skills)) : 'none yet' ?>
  </p>

  <div class="page-head">
    <h2 class="section-title" style="margin:0">Active jobs</h2>
    <?php if ($verified): ?>
      <a class="btn btn-primary btn-sm" href="<?= e(url('worker/open_jobs.php')) ?>">Find jobs</a>
    <?php endif; ?>
  </div>
  <?php if (!$active): ?>
    <div class="empty">No active jobs right now.</div>
  <?php else: ?>
    <div class="req-list">
      <?php foreach ($active as $r): ?>
        <div class="req">
          <div class="req-head">
            <span class="req-title"><?= e($r['category_name']) ?><small>#<?= (int) $r['request_id'] ?></small></span>
            <?= status_chip('accepted') ?>
          </div>
          <p class="req-desc"><?= e($r['description']) ?></p>
          <div class="req-meta">
            <span>Your pay: <span class="price-tag"><?= e(money($r['price'])) ?></span></span>
            <span>Customer: <strong><?= e($r['first_name'] . ' ' . $r['last_name']) ?></strong></span>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <p><a href="<?= e(url('worker/my_jobs.php')) ?>">Manage my jobs →</a></p>
  <?php endif; ?>
</main>
<?php include __DIR__ . '/../includes/footer.php'; ?>
