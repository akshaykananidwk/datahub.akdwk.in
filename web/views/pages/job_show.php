<?php $j = $job; $active = in_array($j['status'], ['queued', 'running', 'paused'], true); ?>
<div data-job-uuid="<?= e($j['uuid']) ?>" <?= $active ? 'data-reload-on-finish="1"' : '' ?>>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-3">
  <div><div class="d-flex align-items-center gap-2"><h2 class="h4 fw-bold mb-0"><?= e($j['name']) ?></h2><span data-f="status" data-status="<?= e($j['status']) ?>"><?= status_badge($j['status']) ?></span><span class="badge <?= $j['mode'] === 'live' ? 'badge-live' : 'badge-demo' ?>"><?= $j['mode'] === 'live' ? 'LIVE' : 'DEMO' ?></span></div>
  <div class="small text-muted mt-1">Job #<?= (int)$j['id'] ?> · <span class="mono"><?= e($j['uuid']) ?></span> · created <?= e($j['created_at']) ?> by <?= e($j['created_by_name'] ?? 'API') ?></div></div>
  <?php if (can('extraction.manage')): ?><div class="d-flex flex-wrap gap-2">
    <?php foreach ([['pause', 'pause-fill', 'warning', in_array($j['status'], ['queued', 'running'], true)], ['resume', 'play-fill', 'primary', $j['status'] === 'paused'], ['cancel', 'x-lg', 'danger', $active], ['retry', 'arrow-clockwise', 'primary', in_array($j['status'], ['failed', 'cancelled'], true) || ($j['status'] === 'completed' && $j['failed_records'] > 0)], ['delete', 'trash', 'outline-danger', !$active]] as [$a, $i, $c, $show]): if (!$show) continue; ?>
      <form method="post" action="<?= url('/jobs/' . $j['uuid'] . '/' . $a) ?>" <?= in_array($a, ['cancel', 'delete'], true) ? 'data-confirm="' . ucfirst($a) . ' this job?"' : '' ?>><?= csrf_field() ?><button class="btn btn-sm btn-<?= $c ?>"><i class="bi bi-<?= $i ?> me-1"></i><?= ucfirst($a) ?></button></form>
    <?php endforeach; ?>
    <?php if ($j['processed_records'] > 0): ?><a class="btn btn-sm btn-outline-primary" href="<?= url('/data', ['job' => $j['uuid'], 'data_type' => $j['mode'] === 'live' ? 'LIVE' : 'DEMO']) ?>"><i class="bi bi-table me-1"></i>View results</a><?php endif; ?>
  </div><?php endif; ?>
</div>
<div class="card mb-3"><div class="card-body">
  <div class="d-flex justify-content-between mb-1"><span class="fw-semibold">Progress</span><span class="fw-bold" data-f="progress"><?= e($j['progress']) ?>%</span></div>
  <div class="progress lg mb-3"><div class="progress-bar" data-f="bar" style="width:<?= e($j['progress']) ?>%"></div></div>
  <div class="row text-center g-3">
    <div class="col-6 col-md-3"><div class="stat-value" data-f="total"><?= (int)$j['total_records'] ?></div><div class="stat-label">Total records</div></div>
    <div class="col-6 col-md-3"><div class="stat-value text-primary" data-f="processed"><?= (int)$j['processed_records'] ?></div><div class="stat-label">Processed</div></div>
    <div class="col-6 col-md-3"><div class="stat-value text-danger" data-f="failed"><?= (int)$j['failed_records'] ?></div><div class="stat-label">Failed</div></div>
    <div class="col-6 col-md-3"><div class="stat-value text-warning" data-f="duplicates"><?= (int)$j['duplicate_records'] ?></div><div class="stat-label">Duplicates</div></div>
  </div>
  <?php if ($j['error_message']): ?><div class="alert alert-<?= $j['status'] === 'failed' ? 'danger' : 'warning' ?> mt-3 mb-0"><?= e($j['error_message']) ?></div><?php endif; ?>
</div></div>
</div>
<div class="row g-3">
  <div class="col-lg-5"><div class="card h-100"><div class="card-header">Job details</div><div class="card-body"><dl class="kv row mb-0">
    <?php $srcLabel = ['WEB' => 'Website', 'DESKTOP' => 'Desktop Agent', 'CHROME_EXTENSION' => 'Chrome Extension'][$j['source_type'] ?? 'WEB'] ?? 'Website'; ?>
    <dt class="col-5">Source</dt><dd class="col-7"><?= e($srcLabel) ?><?= $ext ? ' · ' . e($ext['device_name']) . ' (v' . e($ext['ext_version']) . ')' : '' ?></dd>
    <?php if ($ext && $ext['search_query']): ?><dt class="col-5">Maps search</dt><dd class="col-7"><?= e($ext['search_query']) ?></dd><?php endif; ?>
    <?php foreach (['Category' => $j['category_name'] ?? 'All', 'Keyword' => $j['keyword'] ?: '—', 'Business name' => $j['business_name'] ?: '—', 'Location' => $j['location_text'] ?: '—', 'Record limit' => $j['result_limit'], 'Provider' => $j['provider'] === 'mock' ? 'Mock Data Engine (Testing)' : 'Google Places (Live)', 'Processed by' => $j['execution_target'] === 'server' ? 'Server worker' : ($j['device_name'] ? $j['device_name'] : ($j['assigned_device_name'] ? 'Assigned: ' . $j['assigned_device_name'] : 'Any desktop agent')), 'Attempts' => $j['attempts'] + 1, 'Start time' => $j['started_at'] ?? '—', 'Completion time' => $j['completed_at'] ?? '—'] as $k => $v): ?>
      <dt class="col-5"><?= e($k) ?></dt><dd class="col-7"><?= e((string)$v) ?></dd>
    <?php endforeach; ?>
    <?php $p = $j['params']; if (!empty($p['latitude'])): ?><dt class="col-5">Coordinates</dt><dd class="col-7"><?= e($p['latitude'] . ', ' . $p['longitude'] . ' · ' . $p['radius_km'] . ' km') ?></dd><?php endif; ?>
    <?php if (!empty($p['locations'])): ?><dt class="col-5">Locations</dt><dd class="col-7"><?= e(implode(', ', $p['locations'])) ?></dd><?php endif; ?>
  </dl></div></div></div>
  <div class="col-lg-7"><div class="card h-100"><div class="card-header">Job log <span class="small text-muted fw-normal">latest 100</span></div><div class="card-body" style="max-height:420px;overflow:auto">
    <?php if (!$logs): ?><div class="text-muted small">No log entries.</div><?php else: ?><ul class="timeline"><?php foreach ($logs as $l): ?><li class="<?= e($l['level']) ?>"><div class="small"><?= e($l['message']) ?></div><div class="small text-muted"><?= e($l['created_at']) ?><?= $l['device_name'] ? ' · ' . e($l['device_name']) : '' ?></div></li><?php endforeach; ?></ul><?php endif; ?>
  </div></div></div>
  <?php if ($preview): ?><div class="col-lg-7"><div class="card"><div class="card-header">Latest results</div><div class="table-responsive"><table class="table table-sm table-hover"><thead><tr><th>Name</th><th>City</th><th>Phone</th><th>Rating</th><th></th></tr></thead><tbody>
    <?php foreach ($preview as $r): ?><tr><td><a href="<?= url('/data/' . $r['uuid']) ?>"><?= e($r['name']) ?></a></td><td><?= e($r['city']) ?></td><td class="mono"><?= e($r['phone']) ?></td><td><?= e($r['rating']) ?></td><td><?= $r['is_duplicate'] ? '<span class="badge text-bg-warning">duplicate</span>' : '' ?> <span class="badge badge-demo"><?= e($r['data_type']) ?></span></td></tr><?php endforeach; ?>
  </tbody></table></div></div></div><?php endif; ?>
  <?php if ($failedItems): ?><div class="col-lg-5"><div class="card"><div class="card-header">Failed records</div><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Source ref</th><th>Error</th></tr></thead><tbody><?php foreach ($failedItems as $f): ?><tr><td class="mono"><?= e($f['source_ref']) ?></td><td><?= e($f['error']) ?></td></tr><?php endforeach; ?></tbody></table></div></div></div><?php endif; ?>
</div>
