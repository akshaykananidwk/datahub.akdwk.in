<?php
/** @var string $content */
$path = '/' . trim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/');
$base = rtrim((string)App\Core\Config::get('app.base_path', ''), '/');
if ($base !== '' && str_starts_with($path, $base)) { $path = substr($path, strlen($base)) ?: '/'; }
$nav = [
  'Overview' => [
    ['/dashboard', 'speedometer2', 'Dashboard', 'dashboard.view'],
    ['/analytics', 'graph-up-arrow', 'Analytics', 'analytics.view'],
    ['/progress', 'kanban', 'Dev Progress', 'progress.view'],
  ],
  'Extraction' => [
    ['/extraction', 'rocket-takeoff', 'Extraction Center', 'extraction.view'],
    ['/jobs', 'clock-history', 'Extraction History', 'extraction.view'],
    ['/mock-data', 'database-gear', 'Mock Data Engine', 'mock.manage'],
  ],
  'Data' => [
    ['/data', 'table', 'Data Management', 'data.view'],
    ['/exports', 'cloud-arrow-down', 'Export Center', 'exports.view'],
    ['/categories', 'tags', 'Categories', 'categories.manage'],
    ['/locations', 'geo-alt', 'Locations', 'locations.manage'],
  ],
  'Devices' => [
    ['/devices', 'pc-display-horizontal', 'Desktop Agents', 'devices.view'],
    ['/extension', 'puzzle', 'Chrome Extension', 'extraction.view'],
    ['/extensions', 'browser-chrome', 'Extension Management', 'extension.manage'],
    ['/vps', 'hdd-network', 'VPS Browser Manager', 'vps.view'],
    ['/remote-browser', 'window-sidebar', 'Remote Browser Extraction', 'vps.view'],
  ],
  'System' => [
    ['/api-settings', 'plug', 'API Settings', 'api.manage'],
    ['/updates', 'arrow-repeat', 'Update Manager', 'updates.manage'],
    ['/backups', 'shield-check', 'Backup Manager', 'backups.manage'],
    ['/logs', 'journal-text', 'System Logs', 'logs.view'],
    ['/settings', 'gear', 'System Settings', 'settings.manage'],
  ],
  'Access' => [
    ['/users', 'people', 'Users', 'users.manage'],
    ['/roles', 'person-lock', 'Roles & Permissions', 'roles.manage'],
    ['/notifications', 'bell', 'Notifications', 'notifications.view'],
    ['/docs', 'book', 'Documentation', 'docs.view'],
  ],
];
$initials = strtoupper(implode('', array_map(fn($p) => mb_substr($p, 0, 1), array_slice(preg_split('/\s+/', (string)($user['name'] ?? 'U')), 0, 2))));
?><!doctype html>
<html lang="en" data-base="<?= e($base) ?>" data-user-theme="<?= e($user['theme'] ?? 'auto') ?>" data-bs-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<meta name="robots" content="noindex">
<title><?= e($title ? $title . ' · ' : '') ?>AK DataHub</title>
<link rel="icon" href="<?= asset('img/favicon.svg') ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= asset('vendor/bootstrap/bootstrap.min.css') ?>">
<link rel="stylesheet" href="<?= asset('vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
</head>
<body>
<div class="app-shell">
  <aside class="sidebar" aria-label="Main navigation">
    <a class="brand" href="<?= url('/dashboard') ?>"><span class="brand-logo">AK</span><span>AK DataHub<small>EXTRACT · ORGANIZE · ANALYZE</small></span></a>
    <nav>
      <?php foreach ($nav as $section => $items):
        $visible = array_filter($items, fn($i) => can($i[3]));
        if (!$visible) continue; ?>
        <div class="nav-section"><?= e($section) ?></div>
        <?php foreach ($visible as [$href, $icon, $label]):
          $active = $path === $href || ($href !== '/dashboard' && str_starts_with($path, $href . '/')) || ($href === '/jobs' && str_starts_with($path, '/jobs')) || ($href === '/devices' && str_starts_with($path, '/devices')); ?>
          <a class="nav-link<?= $active ? ' active' : '' ?>" href="<?= url($href) ?>"><i class="bi bi-<?= $icon ?>"></i><?= e($label) ?></a>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </nav>
    <div class="sidebar-footer">v<?= e(app_version()) ?> · Powered by akdwk.in</div>
  </aside>
  <div class="sidebar-backdrop"></div>
  <div class="main">
    <header class="topbar">
      <button class="icon-btn d-lg-none" data-toggle-sidebar aria-label="Toggle menu"><i class="bi bi-list"></i></button>
      <h1 class="page-title text-truncate"><?= e($title) ?></h1>
      <span class="mode-pill ms-1 d-none d-sm-inline <?= $testingMode ? '' : 'live' ?>" title="<?= $testingMode ? 'Mock Data Engine — simulated DEMO data, no API keys required' : 'Live provider enabled' ?>"><i class="bi bi-<?= $testingMode ? 'eyedropper' : 'broadcast' ?> me-1"></i><?= $testingMode ? 'TESTING MODE' : 'LIVE MODE' ?></span>
      <div class="ms-auto d-flex align-items-center gap-2">
        <?php if (can('data.view')): ?>
        <form class="d-none d-md-block" action="<?= url('/data') ?>" method="get" role="search">
          <div class="input-group input-group-sm"><span class="input-group-text bg-transparent"><i class="bi bi-search"></i></span><input class="form-control" type="search" name="q" placeholder="Search records…" aria-label="Search records"></div>
        </form>
        <?php endif; ?>
        <button class="icon-btn" data-toggle-theme title="Toggle dark mode" aria-label="Toggle dark mode"><i data-theme-icon class="bi bi-moon-stars"></i></button>
        <div class="dropdown">
          <button class="icon-btn" id="notif-toggle" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Notifications"><i class="bi bi-bell"></i><?php if ($unread): ?><span class="dot"><?= $unread > 99 ? '99+' : (int)$unread ?></span><?php endif; ?></button>
          <div class="dropdown-menu dropdown-menu-end shadow" style="width:340px;max-height:420px;overflow:auto" id="notif-menu"></div>
        </div>
        <div class="dropdown">
          <button class="btn btn-link p-0 d-flex align-items-center gap-2 text-decoration-none" data-bs-toggle="dropdown" aria-label="Account menu"><span class="avatar"><?= e($initials) ?></span><span class="d-none d-md-inline text-body small fw-semibold"><?= e($user['name'] ?? '') ?></span></button>
          <ul class="dropdown-menu dropdown-menu-end shadow">
            <li><span class="dropdown-item-text small text-muted"><?= e($user['email'] ?? '') ?></span></li>
            <li><a class="dropdown-item" href="<?= url('/profile') ?>"><i class="bi bi-person me-2"></i>My profile</a></li>
            <li><hr class="dropdown-divider"></li>
            <li><form method="post" action="<?= url('/logout') ?>"><?= csrf_field() ?><button class="dropdown-item text-danger"><i class="bi bi-box-arrow-right me-2"></i>Sign out</button></form></li>
          </ul>
        </div>
      </div>
    </header>
    <main class="content fade-in">
      <?php foreach ($flashes as $f): if ($f['type'] === 'danger' || !empty($f['html'])): ?>
        <div class="alert alert-<?= e($f['type']) ?> alert-dismissible fade show" role="alert"><?= !empty($f['html']) ? $f['message'] : e($f['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
      <?php endif; endforeach; ?>
      <?php try { $workerMissing = can('extraction.manage') && !App\Services\WorkerRunner::cronAlive(); $bl = $workerMissing ? App\Services\WorkerRunner::backlog() : []; $cronCmd = $workerMissing ? App\Services\WorkerRunner::suggestedCron() : ''; } catch (\Throwable) { $workerMissing = false; } // an advisory banner must never break a page ?>
      <?php if ($workerMissing): ?>
        <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2" role="alert">
          <i class="bi bi-exclamation-triangle-fill"></i>
          <div class="flex-grow-1"><strong>Background worker is not running.</strong> Jobs processed by the server, exports and maintenance wait until it runs<?= $bl['server_jobs'] || $bl['queue'] ? ' — <strong>' . (int)$bl['server_jobs'] . '</strong> job(s) and <strong>' . (int)$bl['queue'] . '</strong> task(s) are waiting' : '' ?>.
            <?php if (can('settings.manage')): ?><div class="small mt-1">Add this <strong>cron job</strong> (every minute) in your hosting panel: <code class="user-select-all"><?= e($cronCmd) ?></code> <button type="button" class="btn btn-sm btn-link p-0 align-baseline" data-copy="<?= e($cronCmd) ?>">copy</button></div><?php endif; ?>
          </div>
          <form method="post" action="<?= url('/system/run-worker') ?>"><?= csrf_field() ?><button class="btn btn-sm btn-warning" data-loading="Processing…"><i class="bi bi-play-fill me-1"></i>Run worker now</button></form>
        </div>
      <?php endif; ?>
      <?= $content ?>
    </main>
    <footer class="footer d-flex flex-wrap justify-content-between gap-2"><span>© <?= date('Y') ?> AK DataHub · <a href="https://akdwk.in" rel="noopener">akdwk.in</a></span><span>Extract. Organize. Analyze.</span></footer>
  </div>
</div>
<script type="application/json" id="flash-data"><?= json_encode(array_values(array_filter($flashes, fn($f) => $f['type'] !== 'danger' && empty($f['html']))), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= asset('vendor/bootstrap/bootstrap.bundle.min.js') ?>"></script>
<script src="<?= asset('vendor/chartjs/chart.umd.min.js') ?>"></script>
<script src="<?= asset('js/app.js') ?>"></script>
</body>
</html>
