<?php
// PLACE THIS FILE IN: includes/  (includes/subnav.php)
// Expects: $activeNav (string key). Uses the logged-in role.
if ($_SESSION['role'] === 'admin') {
    $navLinks = [
        'dashboard' => ['Overview',  'admin/dashboard.php'],
        'workers'   => ['Workers',   'admin/workers.php'],
        'customers' => ['Customers', 'admin/customers.php'],
        'reports'   => ['Reports',   'admin/reports.php'],
        'profile'   => ['Profile',   'profile.php'],
    ];
    if (is_superadmin()) {
        $navLinks = array_slice($navLinks, 0, 4, true) + ['admins' => ['Admins', 'admin/admins.php']] + array_slice($navLinks, 4, null, true);
    }
} elseif ($_SESSION['role'] === 'worker') {
    $navLinks = [
        'dashboard' => ['Overview',  'worker/dashboard.php'],
        'open'      => ['Open jobs', 'worker/open_jobs.php'],
        'jobs'      => ['My jobs',   'worker/my_jobs.php'],
        'profile'   => ['Profile',   'profile.php'],
    ];
} else {
    $navLinks = [
        'dashboard' => ['Overview',    'customer/dashboard.php'],
        'workers'   => ['Find workers', 'customer/workers.php'],
        'new'       => ['New request', 'customer/new_request.php'],
        'requests'  => ['My requests', 'customer/requests.php'],
        'profile'   => ['Profile',     'profile.php'],
    ];
}
?>
<nav class="subnav" aria-label="Dashboard">
  <a class="subnav-mark" href="<?= e(url(dashboard_path($_SESSION['role']))) ?>" aria-label="HomeDy">H</a>
  <div class="subnav-inner">
    <?php $icons = ['dashboard' => '▦', 'workers' => '👷', 'customers' => '👥', 'reports' => '📊', 'profile' => '👤', 'admins' => '🛡️',
                    'open' => '🔎', 'jobs' => '📋', 'new' => '➕', 'requests' => '📋']; ?>
    <?php foreach ($navLinks as $key => [$label, $path]): ?>
      <a href="<?= e(url($path)) ?>" class="item <?= ($activeNav ?? '') === $key ? 'active' : '' ?>"<?= ($activeNav ?? '') === $key ? ' aria-current="page"' : '' ?>>
        <span class="ic" aria-hidden="true"><?= $icons[$key] ?? '•' ?></span><span><?= e($label) ?></span>
      </a>
    <?php endforeach; ?>
  </div>
</nav>
