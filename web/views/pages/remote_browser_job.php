<?php
/** @var array $j @var array $logs @var array $shots */
$b = $j['browser']; $active = in_array($j['status'], ['queued', 'running', 'paused'], true);
$steps = $b['steps'] ?? []; $done = (int)$j['processed_records']; $r = $b['result'] ?? null;
?>
<div data-job-uuid="<?= e($j['uuid']) ?>"<?= $active ? ' data-autorefresh="5"' : '' ?>>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
  <div><h2 class="h5 fw-bold mb-0"><?= e($j['name']) ?></h2>
    <div class="small text-muted">Job #<?= (int)$j['id'] ?> · <span class="mono"><?= e($j['uuid']) ?></span> · source <span class="badge text-bg-dark">VPS_BROWSER</span></div></div>
  <div class="d-flex gap-2 align-items-center"><span data-f="status" data-status="<?= e($j['status']) ?>"><?= status_badge($j['status']) ?></span>
  <?php if (can('vps.manage')): foreach (['pause' => [['queued', 'running'], 'pause', 'Pause'], 'resume' => [['paused'], 'play', 'Resume'], 'cancel' => [['queued', 'running', 'paused'], 'x-circle', 'Cancel'], 'retry' => [['failed', 'cancelled', 'completed'], 'arrow-repeat', 'Retry']] as $a => [$from, $i, $l]): if (in_array($j['status'], $from, true)): ?>
    <form method="post" action="<?= url('/remote-browser/jobs/' . $j['uuid'] . '/' . $a) ?>"><?= csrf_field() ?><button class="btn btn-sm btn-outline-<?= $a === 'cancel' ? 'danger' : 'primary' ?>"><i class="bi bi-<?= $i ?> me-1"></i><?= $l ?></button></form>
  <?php endif; endforeach; endif; ?></div>
</div>
<?php if ($active): ?><div class="small text-muted mb-2"><i class="bi bi-arrow-repeat me-1"></i>Live: refreshing in <span data-refresh-countdown>5</span> s<?= ($b['vps_status'] ?? '') !== 'online' ? ' · <span class="text-warning">VPS is offline — the job waits and is never marked complete while it is offline</span>' : '' ?></div><?php endif; ?>
<?php if ($j['error_message']): ?><div class="alert alert-danger small"><i class="bi bi-exclamation-octagon me-1"></i><?= e($j['error_message']) ?></div><?php endif; ?>
<div class="card mb-3"><div class="card-body">
  <div class="d-flex justify-content-between small mb-1"><span>Step <span data-f="processed"><?= $done ?></span> of <span data-f="total"><?= (int)$j['total_records'] ?></span></span><span data-f="progress"><?= e((string)$j['progress']) ?>%</span></div>
  <div class="progress mb-3" style="height:10px"><div class="progress-bar" data-f="bar" style="width:<?= e((string)$j['progress']) ?>%"></div></div>
  <div class="d-flex flex-wrap gap-2">
    <?php foreach ($steps as $i => $s): $state = $j['status'] === 'completed' || $i < $done ? 'success' : (($b['current_step'] ?? '') === $s && $active ? 'primary' : 'light'); ?>
      <span class="badge text-bg-<?= $state ?> border"><?= $i + 1 ?>. <?= e($s) ?></span>
    <?php endforeach; ?>
  </div>
</div></div>
<div class="row g-3">
  <div class="col-lg-5"><div class="card mb-3"><div class="card-header">Job</div><div class="card-body"><dl class="kv row mb-0">
    <?php foreach ([
      'Job ID' => '#' . $j['id'], 'VPS' => ($b['vps_name'] ?? '—') . ' (' . ($b['vps_status'] ?? '?') . ')', 'Browser session' => $b['browser_session_id'] ?? '—',
      'Workflow' => str_replace('_', ' ', (string)($b['workflow'] ?? '')), 'Search command' => $b['command'] ?? '', 'Start URL' => $b['start_url'] ?? '',
      'Current step' => $b['current_step'] ?? '—', 'Current URL' => $b['current_url'] ?? '—', 'HTTP status' => $b['http_status'] ?? '—',
      'Attempt' => (int)$j['attempts'] . ' of ' . (int)$j['max_attempts'], 'Timeout' => ($b['timeout_seconds'] ?? '?') . ' s',
      'Created' => $j['created_at'] . ' by ' . ($j['created_by_name'] ?? '—'), 'Started' => $j['started_at'] ?? '—', 'Completed' => $j['completed_at'] ?? '—'] as $k => $v): ?>
      <dt class="col-5"><?= e($k) ?></dt><dd class="col-7 text-break small"><?= e((string)$v) ?></dd>
    <?php endforeach; ?></dl></div></div>
    <?php if ($r): ?><div class="card mb-3"><div class="card-header">Result</div><div class="card-body"><dl class="kv row mb-0">
      <?php foreach (['Final URL' => $r['final_url'] ?? '', 'HTTP status' => $r['http_status'] ?? '—', 'Page title' => $r['title'] ?? '—', 'Load time' => isset($r['load_ms']) ? $r['load_ms'] . ' ms' : '—', 'Total duration' => isset($r['duration_ms']) ? $r['duration_ms'] . ' ms' : '—',
        'Search query' => $r['search_context']['query'] ?? '—', 'Keyword' => $r['search_context']['keyword'] ?? '—', 'Location' => $r['search_context']['location'] ?? '—',
        'Coordinates' => isset($r['search_context']['latitude']) ? $r['search_context']['latitude'] . ', ' . $r['search_context']['longitude'] : '—'] as $k => $v): ?>
        <dt class="col-5"><?= e($k) ?></dt><dd class="col-7 text-break small"><?= e((string)$v) ?></dd>
      <?php endforeach; ?></dl><div class="small text-muted mt-2">Search context is parsed from the URL only. No business listings are read from the page.</div></div></div><?php endif; ?>
  </div>
  <div class="col-lg-7">
    <div class="card mb-3"><div class="card-header">Screenshots <span class="badge text-bg-primary"><?= count($shots) ?></span></div><div class="card-body">
      <?php if (!$shots): ?><p class="small text-muted mb-0">No screenshots yet.</p><?php endif; ?>
      <div class="row g-2"><?php foreach ($shots as $s): ?><div class="col-md-6"><a href="<?= url('/remote-browser/screenshots/' . $s['uuid']) ?>" target="_blank" rel="noopener"><img class="img-fluid rounded border" loading="lazy" alt="Screenshot <?= e($s['step']) ?>" src="<?= url('/remote-browser/screenshots/' . $s['uuid']) ?>"></a>
        <div class="small text-muted mt-1"><?= e($s['step']) ?> · <?= (int)$s['width'] ?>×<?= (int)$s['height'] ?> · <?= number_format($s['size_bytes'] / 1024) ?> KB · <?= e($s['created_at']) ?> · <a href="<?= url('/remote-browser/screenshots/' . $s['uuid'] . '?download=1') ?>">download</a></div></div><?php endforeach; ?></div>
    </div></div>
    <div class="card"><div class="card-header">Execution log</div><div class="table-responsive" style="max-height:420px"><table class="table table-sm mb-0"><tbody>
      <?php foreach ($logs as $l): ?><tr><td class="small text-nowrap text-muted"><?= e($l['created_at']) ?></td><td><span class="badge text-bg-<?= ['error' => 'danger', 'warning' => 'warning', 'debug' => 'light'][$l['level']] ?? 'secondary' ?>"><?= e($l['level']) ?></span></td><td class="small text-break"><?= e($l['message']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div></div>
  </div>
</div>
</div>
