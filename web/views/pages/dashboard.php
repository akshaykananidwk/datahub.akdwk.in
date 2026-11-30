<?php use App\Core\View; $c = $cards; ?>
<div class="d-flex flex-wrap align-items-center justify-content-between mb-3 gap-2">
  <div><h2 class="h4 fw-bold mb-0">Hello, <?= e(explode(' ', (string)$user['name'])[0]) ?> 👋</h2><div class="text-muted small">Live overview · updated <span data-stats-updated>just now</span></div></div>
  <div class="d-flex gap-2"><?php if (can('extraction.create')): ?><a class="btn btn-primary" href="<?= url('/extraction') ?>"><i class="bi bi-plus-lg me-1"></i>New extraction</a><?php endif; ?><?php if (can('devices.manage')): ?><a class="btn btn-outline-primary" href="<?= url('/devices') ?>"><i class="bi bi-link-45deg me-1"></i>Pair device</a><?php endif; ?></div>
</div>
<div class="row row-cols-2 row-cols-md-3 row-cols-xl-5 g-3 mb-3">
  <?php foreach ([
    ['total_jobs', 'Total Jobs', 'collection', 'blue'], ['completed_jobs', 'Completed Jobs', 'check2-circle', 'green'], ['running_jobs', 'Running Jobs', 'hourglass-split', 'cyan'], ['failed_jobs', 'Failed Jobs', 'x-octagon', 'red'], ['demo_records', 'Demo Records', 'eyedropper', 'amber'],
    ['live_records', 'Live Records', 'broadcast', 'green'], ['connected_devices', 'Connected Devices', 'pc-display-horizontal', 'blue'], ['disconnected_devices', 'Disconnected Devices', 'pc-display', 'slate'], ['total_categories', 'Categories', 'tags', 'violet'], ['exported_files', 'Exported Files', 'cloud-arrow-down', 'cyan'],
  ] as [$k, $l, $i, $t]): ?>
  <div class="col"><?= View::partial('partials/stat', ['key' => $k, 'label' => $l, 'icon' => $i, 'tone' => $t, 'value' => $c[$k]]) ?></div>
  <?php endforeach; ?>
</div>
<div class="row g-3 mb-3">
  <div class="col-xl-8"><div class="card h-100"><div class="card-header">Daily jobs <span class="small text-muted fw-normal">last 14 days</span></div><div class="card-body"><div class="chart-box"><div class="skeleton h-100"></div><canvas data-chart="daily" data-key="daily_jobs"></canvas></div></div></div></div>
  <div class="col-xl-4"><div class="card h-100"><div class="card-header">Job success rate <span class="badge text-bg-success" data-success-rate>—</span></div><div class="card-body"><div class="chart-box sm"><div class="skeleton h-100"></div><canvas data-chart="success" data-key="success"></canvas></div><div class="small text-muted mt-2">Record-level success: <strong data-record-rate>—</strong></div></div></div></div>
</div>
<div class="row g-3 mb-3">
  <div class="col-lg-6"><div class="card h-100"><div class="card-header">Category distribution <span class="small text-muted fw-normal">DEMO records</span></div><div class="card-body"><div class="chart-box"><div class="skeleton h-100"></div><canvas data-chart="doughnut" data-key="categories"></canvas></div></div></div></div>
  <div class="col-lg-6"><div class="card h-100"><div class="card-header">City distribution <span class="small text-muted fw-normal">top 10</span></div><div class="card-body"><div class="chart-box"><div class="skeleton h-100"></div><canvas data-chart="bar" data-key="cities" data-horizontal="1"></canvas></div></div></div></div>
</div>
<div class="row g-3">
  <div class="col-xl-5"><div class="card h-100"><div class="card-header">Recent jobs <a class="small" href="<?= url('/jobs') ?>">View all</a></div>
    <?php if (!$recentJobs): ?><?= View::partial('partials/empty', ['icon' => 'rocket-takeoff', 'title' => 'No jobs yet', 'text' => 'Create your first extraction in the Extraction Center.', 'action' => can('extraction.create') ? ['/extraction', 'Open Extraction Center'] : null]) ?>
    <?php else: ?><div class="list-group list-group-flush">
      <?php foreach ($recentJobs as $j): $p = $j['total_records'] ? round($j['processed_records'] / $j['total_records'] * 100) : 0; ?>
      <a class="list-group-item list-group-item-action py-3" href="<?= url('/jobs/' . $j['uuid']) ?>" data-job-uuid="<?= e($j['uuid']) ?>">
        <div class="d-flex justify-content-between gap-2"><span class="fw-semibold text-truncate"><?= e($j['name']) ?></span><span data-f="status" data-status="<?= e($j['status']) ?>"><?= status_badge($j['status']) ?></span></div>
        <div class="progress my-2"><div class="progress-bar" data-f="bar" style="width:<?= $p ?>%"></div></div>
        <div class="small text-muted d-flex justify-content-between"><span><span data-f="processed"><?= (int)$j['processed_records'] ?></span>/<span data-f="total"><?= (int)$j['total_records'] ?></span> records · <?= e($j['execution_target'] === 'server' ? 'Server worker' : ($j['device_name'] ?: 'Awaiting agent')) ?></span><span><?= e(time_ago($j['created_at'])) ?></span></div>
      </a>
      <?php endforeach; ?></div><?php endif; ?>
  </div></div>
  <div class="col-xl-3 col-lg-6"><div class="card h-100"><div class="card-header">Desktop agents <a class="small" href="<?= url('/devices') ?>">Manage</a></div>
    <?php if (!$devices): ?><?= View::partial('partials/empty', ['icon' => 'pc-display-horizontal', 'title' => 'No agents paired', 'text' => 'Install the desktop agent and pair it with a code.']) ?>
    <?php else: ?><ul class="list-group list-group-flush"><?php foreach ($devices as $d): ?>
      <li class="list-group-item"><div class="d-flex justify-content-between"><a class="fw-semibold" href="<?= url('/devices/' . $d['uuid']) ?>"><span class="status-dot <?= e($d['status']) ?>"></span><?= e($d['name']) ?></a><span class="small text-muted"><?= e(time_ago($d['last_heartbeat_at'])) ?></span></div><div class="small text-muted"><?= e($d['worker_status'] ?? $d['status']) ?><?php if ($d['status'] === 'online'): ?> · CPU <?= e($d['cpu_percent']) ?>% · RAM <?= e($d['ram_percent']) ?>%<?php endif; ?></div></li>
    <?php endforeach; ?></ul><?php endif; ?>
  </div></div>
  <div class="col-xl-4 col-lg-6"><div class="card h-100"><div class="card-header">Recent activity</div><div class="card-body">
    <?php if (!$activity): ?><div class="text-muted small">No activity yet.</div><?php else: ?><ul class="timeline"><?php foreach ($activity as $a): ?>
      <li class="<?= str_contains($a['action'], 'failed') || str_contains($a['action'], 'revoked') ? 'error' : '' ?>"><div class="small fw-semibold"><?= e(ucwords(str_replace(['.', '_'], ' ', $a['action']))) ?></div><div class="small text-muted"><?= e($a['user_name'] ?? $a['device_name'] ?? 'System') ?> · <?= e(time_ago($a['created_at'])) ?></div></li>
    <?php endforeach; ?></ul><?php endif; ?>
  </div></div></div>
</div>
