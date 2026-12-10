<?php
// PLACE THIS FILE IN: customer/  (customer/workers.php)
require_once __DIR__ . '/../includes/init.php';
require_role('customer');

$pdo = db();
$categories = $pdo->query('SELECT category_id, category_name FROM service_categories ORDER BY category_name')->fetchAll();
$validIds = array_map('intval', array_column($categories, 'category_id'));

$cat    = (int) ($_GET['category'] ?? 0);
$cat    = in_array($cat, $validIds, true) ? $cat : 0;
$minR   = (int) ($_GET['min_rating'] ?? 0);
$minR   = ($minR >= 1 && $minR <= 5) ? $minR : 0;
$q      = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 50);
$sorts  = ['rating' => 'Highest rated', 'jobs' => 'Most jobs done', 'name' => 'Name A–Z'];
$sort   = array_key_exists($_GET['sort'] ?? '', $sorts) ? $_GET['sort'] : 'rating';
$page   = max(1, (int) ($_GET['page'] ?? 1));
$perPage = per_page(10);

$where  = ['t.is_verified = 1'];
$params = [];
if ($cat) {
    $where[]  = 'EXISTS (SELECT 1 FROM worker_skills ws WHERE ws.worker_id = t.worker_id AND ws.category_id = ?)';
    $params[] = $cat;
}
if ($minR) {
    $where[]  = 't.review_count > 0 AND t.avg_rating >= ' . $minR;   // $minR is a validated 1-5 integer
}
if ($q !== '') {
    $where[]  = "(t.first_name LIKE ? OR t.last_name LIKE ? OR CONCAT_WS(' ', t.first_name, t.last_name) LIKE ?)";
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    array_push($params, $like, $like, $like);
}
$order = match ($sort) {
    'jobs'  => 't.done_jobs DESC, t.avg_rating DESC, t.first_name',
    'name'  => 't.first_name, t.last_name',
    default => 't.review_count = 0, t.avg_rating DESC, t.review_count DESC, t.first_name',
};

$base = "FROM (
    SELECT w.worker_id, w.is_verified, u.user_id, u.photo, u.first_name, u.last_name,
           (SELECT AVG(rv.rating) FROM reviews rv WHERE rv.worker_id = w.worker_id) AS avg_rating,
           (SELECT COUNT(*) FROM reviews rv WHERE rv.worker_id = w.worker_id) AS review_count,
           (SELECT COUNT(*) FROM request_workers rw WHERE rw.worker_id = w.worker_id AND rw.status = 'done') AS done_jobs,
           (SELECT AVG(rv.quality_rating) FROM reviews rv WHERE rv.worker_id = w.worker_id) AS quality_rating,
           (SELECT AVG(rv.punctuality_rating) FROM reviews rv WHERE rv.worker_id = w.worker_id) AS punctuality_rating,
           (SELECT AVG(rv.professionalism_rating) FROM reviews rv WHERE rv.worker_id = w.worker_id) AS professionalism_rating,
           (SELECT AVG(rv.efficiency_rating) FROM reviews rv WHERE rv.worker_id = w.worker_id) AS efficiency_rating
    FROM workers w JOIN users u ON u.user_id = w.user_id
) t WHERE " . implode(' AND ', $where);

$cnt = $pdo->prepare('SELECT COUNT(*) ' . $base);
$cnt->execute($params);
$total = (int) $cnt->fetchColumn();
$pages = max(1, (int) ceil($total / $perPage));
$page  = min($page, $pages);
$offset = ($page - 1) * $perPage;

$stmt = $pdo->prepare('SELECT t.* ' . $base . ' ORDER BY ' . $order . ' LIMIT ' . $perPage . ' OFFSET ' . $offset);
$stmt->execute($params);
$workers = $stmt->fetchAll();

// Skills of the workers on this page.
$skills = [];
if ($workers) {
    $ids = array_map(fn($w) => (int) $w['worker_id'], $workers);
    $in  = implode(',', $ids);   // integers only
    foreach ($pdo->query("SELECT ws.worker_id, c.category_id, c.category_name FROM worker_skills ws
                          JOIN service_categories c ON c.category_id = ws.category_id
                          WHERE ws.worker_id IN ($in) ORDER BY c.category_name")->fetchAll() as $r) {
        $skills[(int) $r['worker_id']][(int) $r['category_id']] = $r['category_name'];
    }
}

function wf_url(array $over = []): string
{
    global $cat, $minR, $q, $sort, $page;
    $p = array_merge(['category' => $cat ?: '', 'min_rating' => $minR ?: '', 'q' => $q, 'sort' => $sort, 'page' => $page, 'per' => $perPage], $over);
    return url('customer/workers.php?' . http_build_query(array_filter($p, fn($v) => $v !== '' && $v !== null)));
}

$pageTitle = 'Find workers';
$activeNav = 'workers';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/subnav.php';
?>
<main class="container panel-page">
  <div class="page-head"><h1>Find workers</h1><?= per_page_select(10) ?></div>
  <p class="muted">Browse verified workers by service and rating, then request the one you want. Contact details stay private until you accept them.</p>

  <form method="get" class="card form-card" style="margin-bottom:10px">
    <div class="grid-2">
      <div class="field">
        <label for="category">Service</label>
        <select id="category" name="category">
          <option value="">Any service</option>
          <?php foreach ($categories as $c): ?>
            <option value="<?= (int) $c['category_id'] ?>" <?= (int) $c['category_id'] === $cat ? 'selected' : '' ?>><?= e($c['category_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label for="min_rating">Minimum rating</label>
        <select id="min_rating" name="min_rating">
          <option value="">Any rating</option>
          <?php for ($i = 5; $i >= 1; $i--): ?>
            <option value="<?= $i ?>" <?= $minR === $i ? 'selected' : '' ?>><?= $i ?>★ and up</option>
          <?php endfor; ?>
        </select>
      </div>
    </div>
    <div class="grid-2">
      <div class="field">
        <label for="q">Name</label>
        <input id="q" name="q" maxlength="50" value="<?= e($q) ?>" placeholder="Search by name">
      </div>
      <div class="field">
        <label for="sort">Sort by</label>
        <select id="sort" name="sort">
          <?php foreach ($sorts as $k => $label): ?>
            <option value="<?= e($k) ?>" <?= $sort === $k ? 'selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <button class="btn btn-primary" type="submit">Search</button>
    <a class="btn btn-ghost" href="<?= e(url('customer/workers.php')) ?>">Reset</a>
  </form>

  <p class="muted"><?= $total ?> worker<?= $total === 1 ? '' : 's' ?> found.</p>

  <?php if (!$workers): ?>
    <div class="empty">No verified workers match. Try a different service or a lower rating.</div>
  <?php else: ?>
    <div class="req-list">
      <?php foreach ($workers as $w): $wid = (int) $w['worker_id'];
            $mySkills = $skills[$wid] ?? [];
            $reqCat = $cat && isset($mySkills[$cat]) ? $cat : (count($mySkills) === 1 ? (int) array_key_first($mySkills) : 0); ?>
        <div class="req">
          <div class="req-head">
            <span class="req-title"><?= avatar_html((int) $w['user_id'], $w['photo'], strtoupper(mb_substr($w['first_name'], 0, 1) . mb_substr($w['last_name'], 0, 1)), 'avatar-sm') ?> <?= e($w['first_name'] . ' ' . $w['last_name']) ?></span>
            <span class="chip chip-accepted">Verified</span>
          </div>
          <div class="req-meta">
            <span>Rating: <?= stars((int) $w['review_count'] > 0 ? (float) $w['avg_rating'] : null) ?>
              <?php if ((int) $w['review_count'] > 0): ?>(<?= e(number_format((float) $w['avg_rating'], 1)) ?> from <?= (int) $w['review_count'] ?> review<?= (int) $w['review_count'] === 1 ? '' : 's' ?>)<?php endif; ?></span>
            <span>Jobs done: <strong><?= (int) $w['done_jobs'] ?></strong></span>
            <?= dimension_averages($w) ?>
          </div>
          <?php if ($mySkills): ?>
            <div class="tags"><?php foreach ($mySkills as $name): ?><span class="tag"><?= e($name) ?></span><?php endforeach; ?></div>
          <?php endif; ?>
          <div class="req-actions">
            <a class="btn btn-primary btn-sm" href="<?= e(url('customer/new_request.php?worker=' . $wid . ($reqCat ? '&category=' . $reqCat : ''))) ?>">Request this worker</a>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <?php if ($pages > 1): ?>
      <div class="filters" style="margin-top:18px">
        <?php if ($page > 1): ?><a href="<?= e(wf_url(['page' => $page - 1])) ?>">← Previous</a><?php endif; ?>
        <a class="active" href="#">Page <?= $page ?> of <?= $pages ?></a>
        <?php if ($page < $pages): ?><a href="<?= e(wf_url(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</main>
<?php include __DIR__ . '/../includes/footer.php'; ?>
