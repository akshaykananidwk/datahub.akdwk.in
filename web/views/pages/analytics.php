<?php use App\Core\View; ?>
<div class="d-flex justify-content-between align-items-center mb-3"><div class="text-muted small">All figures computed from live database records · refreshed every 30 s · last update <span data-stats-updated>—</span></div></div>
<div class="row g-3 mb-3">
  <?php foreach ([['demo_records', 'Demo Records', 'eyedropper', 'amber'], ['live_records', 'Live Records', 'broadcast', 'green'], ['duplicate_records', 'Duplicates Detected', 'files', 'red'], ['mock_source_records', 'Mock Source Pool', 'database-gear', 'violet']] as [$k, $l, $i, $t]): ?>
  <div class="col-6 col-lg-3"><?= View::partial('partials/stat', ['key' => $k, 'label' => $l, 'icon' => $i, 'tone' => $t, 'value' => $cards[$k]]) ?></div>
  <?php endforeach; ?>
</div>
<div class="row g-3">
  <div class="col-xl-8"><div class="card"><div class="card-header">Daily jobs</div><div class="card-body"><div class="chart-box"><div class="skeleton h-100"></div><canvas data-chart="daily" data-key="daily_jobs"></canvas></div></div></div></div>
  <div class="col-xl-4"><div class="card"><div class="card-header">Job success rate <span class="badge text-bg-success" data-success-rate>—</span></div><div class="card-body"><div class="chart-box"><div class="skeleton h-100"></div><canvas data-chart="success" data-key="success"></canvas></div></div></div></div>
  <div class="col-lg-6"><div class="card"><div class="card-header">Category distribution</div><div class="card-body"><div class="chart-box"><div class="skeleton h-100"></div><canvas data-chart="doughnut" data-key="categories"></canvas></div></div></div></div>
  <div class="col-lg-6"><div class="card"><div class="card-header">City distribution</div><div class="card-body"><div class="chart-box"><div class="skeleton h-100"></div><canvas data-chart="bar" data-key="cities" data-horizontal="1"></canvas></div></div></div></div>
  <div class="col-lg-6"><div class="card"><div class="card-header">Device activity <span class="small text-muted fw-normal">last 24 h</span></div><div class="card-body"><div class="chart-box"><div class="skeleton h-100"></div><canvas data-chart="devices" data-key="devices"></canvas></div></div></div></div>
  <div class="col-lg-6"><div class="card"><div class="card-header">Processing performance <span class="small text-muted fw-normal">records / minute, recent completed jobs</span></div><div class="card-body"><div class="chart-box"><div class="skeleton h-100"></div><canvas data-chart="bar" data-key="performance" data-label="Records/min"></canvas></div></div></div></div>
</div>
