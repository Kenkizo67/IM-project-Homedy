<?php
require_once __DIR__ . '/../includes/init.php';
require_role('admin');

$pdo = db();

// ---- The period ------------------------------------------------------------
function parse_day(?string $s): ?DateTimeImmutable
{
    if ($s === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
        return null;
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $d : null;
}

const MAX_REPORT_MONTHS = 60;
$today = new DateTimeImmutable('today');
$range = (string) ($_GET['range'] ?? '');
$note  = '';

if ($range === 'year') {
    $from = $today->setDate((int) $today->format('Y'), 1, 1);
    $to   = $today;
} elseif ($range === 'all') {
    $min  = $pdo->query('SELECT MIN(date_request) FROM job_requests')->fetchColumn();
    $from = $min ? new DateTimeImmutable(substr((string) $min, 0, 10)) : $today;
    $to   = $today;
} elseif (isset($_GET['from']) || isset($_GET['to'])) {
    $from = parse_day($_GET['from'] ?? null);
    $to   = parse_day($_GET['to'] ?? null);
    if (!$from || !$to) {
        $note = 'Please enter both dates. Showing the last 12 months instead.';
        $from = $to = null;
    } elseif ($from > $to) {
        $note = 'The start date is after the end date. Showing the last 12 months instead.';
        $from = $to = null;
    }
} else {
    $from = $to = null;
}
if (!isset($from) || $from === null) {   // default: last 12 months
    $to   = $today;
    $from = $today->modify('first day of this month')->modify('-11 months');
}
// Keep the monthly tables a sensible size.
$earliestAllowed = $to->modify('first day of this month')->modify('-' . (MAX_REPORT_MONTHS - 1) . ' months');
if ($from < $earliestAllowed) {
    $from = $earliestAllowed;
    $note = 'Reports cover at most ' . MAX_REPORT_MONTHS . ' months. The start date was moved to ' . $from->format('M j, Y') . '.';
}

$lo = $from->format('Y-m-d') . ' 00:00:00';
$hi = $to->modify('+1 day')->format('Y-m-d') . ' 00:00:00';   // exclusive
$periodLabel = $from->format('M j, Y') . ' – ' . $to->format('M j, Y');

// Every month in the period (so quiet months show as zero)
$months = [];
for ($m = $from->modify('first day of this month'); $m <= $to; $m = $m->modify('+1 month')) {
    $months[$m->format('Y-m')] = $m->format('M Y');
}

// ---- Summary ---------------------------------------------------------------
$s = $pdo->prepare(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END), 0) AS completed,
            COALESCE(SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END), 0) AS cancelled
     FROM job_requests WHERE date_request >= ? AND date_request < ?"
);
$s->execute([$lo, $hi]);
$sum = $s->fetch();

$s = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_status = 'paid' AND payment_date >= ? AND payment_date < ?");
$s->execute([$lo, $hi]);
$collected = (float) $s->fetchColumn();
$unpaidNow = (float) $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_status = 'unpaid'")->fetchColumn();

// ---- Requests per month ----------------------------------------------------
$s = $pdo->prepare(
    "SELECT SUBSTR(date_request, 1, 7) AS ym, COUNT(*) AS posted,
            SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed,
            SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled
     FROM job_requests WHERE date_request >= ? AND date_request < ?
     GROUP BY SUBSTR(date_request, 1, 7)"
);
$s->execute([$lo, $hi]);
$perMonth = [];
foreach ($s->fetchAll() as $r) {
    $perMonth[$r['ym']] = $r;
}
$monthly = [];
foreach ($months as $ym => $label) {
    $r = $perMonth[$ym] ?? null;
    $monthly[] = [
        'label' => $label,
        'posted' => (int) ($r['posted'] ?? 0), 'completed' => (int) ($r['completed'] ?? 0), 'cancelled' => (int) ($r['cancelled'] ?? 0),
    ];
}

// ---- Revenue per month (money actually paid) --------------------------------
$s = $pdo->prepare(
    "SELECT SUBSTR(payment_date, 1, 7) AS ym, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total
     FROM payments WHERE payment_status = 'paid' AND payment_date >= ? AND payment_date < ?
     GROUP BY SUBSTR(payment_date, 1, 7)"
);
$s->execute([$lo, $hi]);
$perPaid = [];
foreach ($s->fetchAll() as $r) {
    $perPaid[$r['ym']] = $r;
}
$revenue = [];
foreach ($months as $ym => $label) {
    $revenue[] = ['label' => $label, 'payments' => (int) ($perPaid[$ym]['n'] ?? 0), 'total' => (float) ($perPaid[$ym]['total'] ?? 0)];
}

// ---- Most requested services ------------------------------------------------
$s = $pdo->prepare(
    "SELECT c.category_name, COUNT(*) AS requests,
            SUM(CASE WHEN r.status = 'completed' THEN 1 ELSE 0 END) AS completed,
            AVG(r.price) AS avg_price
     FROM job_requests r JOIN service_categories c ON c.category_id = r.category_id
     WHERE r.date_request >= ? AND r.date_request < ?
     GROUP BY c.category_id, c.category_name
     ORDER BY requests DESC, c.category_name"
);
$s->execute([$lo, $hi]);
$services = $s->fetchAll();

// ---- Top-rated workers (reviews written in the period) ------------------------
$s = $pdo->prepare(
    "SELECT u.first_name, u.last_name, AVG(rv.rating) AS avg_rating, COUNT(*) AS reviews,
            (SELECT COUNT(*) FROM request_workers x JOIN job_requests r ON r.request_id = x.request_id
             WHERE x.worker_id = w.worker_id AND x.status = 'done' AND r.date_completed >= ? AND r.date_completed < ?) AS jobs_done
     FROM reviews rv
     JOIN workers w ON w.worker_id = rv.worker_id
     JOIN users u ON u.user_id = w.user_id
     WHERE rv.date_created >= ? AND rv.date_created < ?
     GROUP BY w.worker_id, u.first_name, u.last_name
     ORDER BY avg_rating DESC, reviews DESC, u.first_name
     LIMIT 10"
);
$s->execute([$lo, $hi, $lo, $hi]);
$topWorkers = $s->fetchAll();

// ---- CSV download ------------------------------------------------------------
/** A spreadsheet would run text that starts with = + - or @ as a formula, so those get a leading quote. */
function csv_text(string $v): string
{
    return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
}

$export = (string) ($_GET['export'] ?? '');
if ($export !== '') {
    $sets = [
        'monthly'  => [['Month', 'Requests posted', 'Completed', 'Cancelled'],
                       array_map(fn($m) => [$m['label'], $m['posted'], $m['completed'], $m['cancelled']], $monthly)],
        'revenue'  => [['Month', 'Payments received', 'Amount collected (PHP)'],
                       array_map(fn($m) => [$m['label'], $m['payments'], number_format($m['total'], 2, '.', '')], $revenue)],
        'services' => [['Service', 'Requests', 'Completed', 'Average price per worker (PHP)'],
                       array_map(fn($x) => [$x['category_name'], (int) $x['requests'], (int) $x['completed'], number_format((float) $x['avg_price'], 2, '.', '')], $services)],
        'workers'  => [['Rank', 'Worker', 'Average rating', 'Reviews', 'Jobs completed'],
                       array_map(fn($x, $i) => [$i + 1, $x['first_name'] . ' ' . $x['last_name'], number_format((float) $x['avg_rating'], 2, '.', ''), (int) $x['reviews'], (int) $x['jobs_done']],
                                 $topWorkers, array_keys($topWorkers))],
    ];
    if (!isset($sets[$export])) {
        http_response_code(404);
        exit('Unknown report.');
    }
    [$head, $rows] = $sets[$export];
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="homedy-' . $export . '-' . $from->format('Y-m-d') . '_to_' . $to->format('Y-m-d') . '.csv"');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // so Excel reads the peso text and names correctly
    fputcsv($out, $head);
    foreach ($rows as $row) {
        fputcsv($out, array_map(fn($v) => is_string($v) ? csv_text($v) : $v, $row));
    }
    fclose($out);
    exit;
}

// ---- Page --------------------------------------------------------------------
$q = fn(array $extra) => 'admin/reports.php?' . http_build_query($extra + ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')]);
$maxPosted  = max(1, ...array_column($monthly, 'posted'));
$maxRevenue = max(0.01, ...array_column($revenue, 'total'));
$maxService = $services ? max(1, ...array_map(fn($x) => (int) $x['requests'], $services)) : 1;
$rate = (int) $sum['total'] > 0 ? round((int) $sum['completed'] / (int) $sum['total'] * 100) : 0;

$pageTitle = 'Reports';
$activeNav = 'reports';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/subnav.php';
?>
<main class="container panel-page report">
  <div class="page-head">
    <div>
      <h1>Reports</h1>
      <p class="muted" style="margin:0"><?= e($periodLabel) ?></p>
    </div>
    <button type="button" class="btn btn-outline btn-sm no-print" onclick="window.print()">Print</button>
  </div>

  <form method="get" class="range-form no-print">
    <label>From <input type="date" name="from" value="<?= e($from->format('Y-m-d')) ?>" max="<?= e($today->format('Y-m-d')) ?>"></label>
    <label>To <input type="date" name="to" value="<?= e($to->format('Y-m-d')) ?>" max="<?= e($today->format('Y-m-d')) ?>"></label>
    <button class="btn btn-primary btn-sm" type="submit">Show</button>
    <span class="range-links">
      <a href="<?= e(url('admin/reports.php')) ?>">Last 12 months</a>
      <a href="<?= e(url('admin/reports.php?range=year')) ?>">This year</a>
      <a href="<?= e(url('admin/reports.php?range=all')) ?>">All time</a>
    </span>
  </form>
  <?php if ($note !== ''): ?><div class="alert alert-error"><?= e($note) ?></div><?php endif; ?>

  <div class="stats">
    <div class="stat"><div class="stat-num"><?= (int) $sum['total'] ?></div><div class="stat-label">Requests posted</div></div>
    <div class="stat"><div class="stat-num"><?= (int) $sum['completed'] ?></div><div class="stat-label">Completed (<?= $rate ?>%)</div></div>
    <div class="stat"><div class="stat-num"><?= (int) $sum['cancelled'] ?></div><div class="stat-label">Cancelled</div></div>
    <div class="stat"><div class="stat-num"><?= e(money($collected)) ?></div><div class="stat-label">Collected in this period</div></div>
    <div class="stat <?= $unpaidNow > 0 ? 'stat-warn' : '' ?>"><div class="stat-num"><?= e(money($unpaidNow)) ?></div><div class="stat-label">Unpaid right now</div></div>
  </div>

  <section class="report-section">
    <div class="page-head">
      <h2 class="section-title" style="margin:0">Requests per month</h2>
      <a class="btn btn-ghost btn-sm no-print" href="<?= e(url($q(['export' => 'monthly']))) ?>">Download CSV</a>
    </div>
    <div class="table-wrap">
      <table class="report-table">
        <thead><tr><th>Month</th><th class="num">Posted</th><th class="num">Completed</th><th class="num">Cancelled</th><th class="bar-col"><span class="sr-only">Chart</span></th></tr></thead>
        <tbody>
        <?php foreach ($monthly as $m): ?>
          <tr>
            <td><?= e($m['label']) ?></td>
            <td class="num"><?= $m['posted'] ?></td>
            <td class="num"><?= $m['completed'] ?></td>
            <td class="num"><?= $m['cancelled'] ?></td>
            <td class="bar-col"><span class="bar" aria-hidden="true"><span style="width:<?= round($m['posted'] / $maxPosted * 100) ?>%"></span></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><th>Total</th><th class="num"><?= array_sum(array_column($monthly, 'posted')) ?></th><th class="num"><?= array_sum(array_column($monthly, 'completed')) ?></th><th class="num"><?= array_sum(array_column($monthly, 'cancelled')) ?></th><th></th></tr></tfoot>
      </table>
    </div>
  </section>

  <section class="report-section">
    <div class="page-head">
      <h2 class="section-title" style="margin:0">Revenue collected per month</h2>
      <a class="btn btn-ghost btn-sm no-print" href="<?= e(url($q(['export' => 'revenue']))) ?>">Download CSV</a>
    </div>
    <p class="muted" style="margin-top:0">Counts money by the day the customer paid, not the day the job was posted.</p>
    <div class="table-wrap">
      <table class="report-table">
        <thead><tr><th>Month</th><th class="num">Payments</th><th class="num">Amount</th><th class="bar-col"><span class="sr-only">Chart</span></th></tr></thead>
        <tbody>
        <?php foreach ($revenue as $m): ?>
          <tr>
            <td><?= e($m['label']) ?></td>
            <td class="num"><?= $m['payments'] ?></td>
            <td class="num"><?= e(money($m['total'])) ?></td>
            <td class="bar-col"><span class="bar bar-terra" aria-hidden="true"><span style="width:<?= round($m['total'] / $maxRevenue * 100) ?>%"></span></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><th>Total</th><th class="num"><?= array_sum(array_column($revenue, 'payments')) ?></th><th class="num"><?= e(money($collected)) ?></th><th></th></tr></tfoot>
      </table>
    </div>
  </section>

  <section class="report-section">
    <div class="page-head">
      <h2 class="section-title" style="margin:0">Most requested services</h2>
      <a class="btn btn-ghost btn-sm no-print" href="<?= e(url($q(['export' => 'services']))) ?>">Download CSV</a>
    </div>
    <?php if (!$services): ?>
      <div class="empty">No requests were posted in this period.</div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="report-table">
          <thead><tr><th>Service</th><th class="num">Requests</th><th class="num">Completed</th><th class="num">Avg price / worker</th><th class="bar-col"><span class="sr-only">Chart</span></th></tr></thead>
          <tbody>
          <?php foreach ($services as $x): ?>
            <tr>
              <td><?= e($x['category_name']) ?></td>
              <td class="num"><?= (int) $x['requests'] ?></td>
              <td class="num"><?= (int) $x['completed'] ?></td>
              <td class="num"><?= e(money($x['avg_price'])) ?></td>
              <td class="bar-col"><span class="bar" aria-hidden="true"><span style="width:<?= round((int) $x['requests'] / $maxService * 100) ?>%"></span></span></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <section class="report-section">
    <div class="page-head">
      <h2 class="section-title" style="margin:0">Top-rated workers</h2>
      <a class="btn btn-ghost btn-sm no-print" href="<?= e(url($q(['export' => 'workers']))) ?>">Download CSV</a>
    </div>
    <p class="muted" style="margin-top:0">Average Overall Satisfaction from reviews written in this period. Ties go to the worker with more reviews.</p>
    <?php if (!$topWorkers): ?>
      <div class="empty">No reviews were written in this period.</div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="report-table">
          <thead><tr><th class="num">#</th><th>Worker</th><th>Rating</th><th class="num">Reviews</th><th class="num">Jobs done</th></tr></thead>
          <tbody>
          <?php foreach ($topWorkers as $i => $x): ?>
            <tr>
              <td class="num"><?= $i + 1 ?></td>
              <td><?= e($x['first_name'] . ' ' . $x['last_name']) ?></td>
              <td><?= stars((float) $x['avg_rating']) ?> <?= e(number_format((float) $x['avg_rating'], 1)) ?></td>
              <td class="num"><?= (int) $x['reviews'] ?></td>
              <td class="num"><?= (int) $x['jobs_done'] ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</main>
<?php include __DIR__ . '/../includes/footer.php'; ?>
