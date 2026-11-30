<?php use App\Core\View;
/** @var array $d */
$m = $d['meta']; $on = $d['status'] === 'online';
$up = static function (?int $s): string { if (!$s) { return '—'; } $dd = intdiv($s, 86400); return ($dd ? $dd . 'd ' : '') . gmdate('H\h i\m', $s % 86400); };
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
  <div><h2 class="h4 fw-bold mb-0"><span class="status-dot <?= e($d['status']) ?>"></span><?= e($d['name']) ?></h2><div class="small text-muted mono"><?= e($d['uuid']) ?></div></div>
  <?php if (can('vps.manage') && $d['status'] !== 'revoked'): ?><div class="d-flex flex-wrap gap-2">
    <?php foreach (['start_worker' => ['play', 'Start worker'], 'stop_worker' => ['stop', 'Stop worker'], 'restart_worker' => ['arrow-clockwise', 'Restart worker'], 'restart_browser' => ['browser-chrome', 'Restart browser'], 'health_check' => ['heart-pulse', 'Health check'], 'update_browser' => ['cloud-arrow-down', 'Update browser'], 'update_worker' => ['box-arrow-in-down', 'Update worker'], 'disconnect' => ['plug', 'Disconnect']] as $a => [$i, $l]): ?>
      <form method="post" action="<?= url('/vps/' . $d['uuid'] . '/' . $a) ?>"<?= $a === 'disconnect' ? ' data-confirm="Disconnect this VPS? The worker stops and deletes its credentials; pair again to reconnect."' : '' ?>><?= csrf_field() ?><button class="btn btn-sm btn-outline-primary"><i class="bi bi-<?= $i ?> me-1"></i><?= $l ?></button></form>
    <?php endforeach; ?>
    <form method="post" action="<?= url('/vps/' . $d['uuid'] . '/revoke') ?>" data-confirm="Revoke access for this VPS? Its tokens stop working immediately."><?= csrf_field() ?><button class="btn btn-sm btn-danger"><i class="bi bi-shield-x me-1"></i>Revoke</button></form>
  </div><?php endif; ?>
</div>
<?php if (!$on && $d['status'] !== 'revoked'): ?><div class="alert alert-warning small"><i class="bi bi-wifi-off me-1"></i>This VPS is offline (last heartbeat <?= e(time_ago($d['last_heartbeat_at'])) ?>). Queued jobs and commands wait until it reconnects; a job it was running is returned to the queue and is never marked completed.</div><?php endif; ?>
<div class="row g-3">
  <div class="col-lg-5"><div class="card mb-3"><div class="card-header">Server</div><div class="card-body"><dl class="kv row mb-0">
    <?php foreach ([
      'Status' => $on ? 'Online' : ucfirst($d['status']), 'Worker status' => $on ? ($d['worker_status'] ?? '—') : '—', 'Browser status' => $on ? ($m['browser_status'] ?? '—') : '—',
      'Hostname' => $d['hostname'], 'IP address' => ($m['public_ip'] ?? null) ?: $d['last_ip'], 'Operating system' => $d['os'],
      'CPU usage' => $on ? $d['cpu_percent'] . '%' . (!empty($m['cpu_count']) ? ' of ' . $m['cpu_count'] . ' cores' : '') : '—',
      'RAM usage' => $on ? $d['ram_percent'] . '% (' . $d['ram_used_mb'] . ' MB' . (!empty($m['ram_total_mb']) ? ' of ' . $m['ram_total_mb'] . ' MB' : '') . ')' : '—',
      'Disk usage' => $on && $d['disk_percent'] !== null ? $d['disk_percent'] . '%' . (!empty($m['disk_total_gb']) ? ' of ' . $m['disk_total_gb'] . ' GB' : '') : '—',
      'Internet' => isset($m['internet_ok']) ? ($m['internet_ok'] ? 'Connected' : 'No internet') : '—',
      'Chrome version' => $m['chrome_version'] ?? '—', 'Python version' => $m['python_version'] ?? '—', 'Playwright version' => $m['playwright_version'] ?? '—',
      'Worker version' => $d['agent_version'], 'Headless' => isset($m['headless']) ? ($m['headless'] ? 'Yes' : 'No') : '—', 'Current URL' => $on ? ($m['current_url'] ?? '—') : '—',
      'Uptime' => $up($d['uptime_seconds'] ? (int)$d['uptime_seconds'] : null), 'Last heartbeat' => ($d['last_heartbeat_at'] ?? 'never') . ' (' . time_ago($d['last_heartbeat_at']) . ')',
      'Paired' => $d['paired_at'], 'Revoked' => $d['revoked_at'] ?? '—'] as $k => $v): ?>
      <dt class="col-5"><?= e($k) ?></dt><dd class="col-7 text-break"><?= e((string)$v) ?></dd>
    <?php endforeach; ?></dl>
    <?php if ($d['last_error']): ?><div class="alert alert-danger small mb-0 mt-2"><i class="bi bi-exclamation-octagon me-1"></i>Last error: <?= e($d['last_error']) ?></div><?php endif; ?>
  </div></div>
  <?php if (can('vps.manage')): ?><div class="card mb-3"><div class="card-header">Manage</div><div class="card-body">
    <form class="input-group mb-3" method="post" action="<?= url('/vps/' . $d['uuid'] . '/rename') ?>"><?= csrf_field() ?><input class="form-control" name="name" value="<?= e($d['name']) ?>" maxlength="120"><button class="btn btn-outline-primary">Rename</button></form>
    <?php if ($d['status'] === 'revoked'): ?><p class="small">To reconnect, generate a new pairing code in <a href="<?= url('/vps') ?>">VPS Browser Manager</a> and run the install script again on the VPS: <code>sudo bash vps/scripts/install-vps.sh --server … --code XXXX-XXXX</code>.</p><?php endif; ?>
    <form method="post" action="<?= url('/vps/' . $d['uuid'] . '/remove') ?>" data-confirm="Remove this VPS registration permanently?"><?= csrf_field() ?><button class="btn btn-outline-danger btn-sm"><i class="bi bi-trash me-1"></i>Remove registration</button></form>
  </div></div><?php endif; ?></div>
  <div class="col-lg-7">
    <div class="mb-3"><?= View::partial('pages/_browser_jobs', ['jobs' => $jobs, 'title' => 'Browser jobs on this VPS']) ?></div>
    <div class="card mb-3"><div class="card-header">Commands</div><div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Command</th><th>Status</th><th>By</th><th>Created</th><th>Acked</th></tr></thead><tbody>
      <?php foreach ($commands as $c): ?><tr><td><?= e(str_replace('_', ' ', $c['type'])) ?></td><td><?= status_badge($c['status']) ?><?= $c['message'] ? '<div class="small text-muted text-break">' . e($c['message']) . '</div>' : '' ?></td><td class="small"><?= e($c['user_name']) ?></td><td class="small"><?= e($c['created_at']) ?></td><td class="small"><?= e($c['acked_at'] ?? '—') ?></td></tr><?php endforeach; ?>
      <?php if (!$commands): ?><tr><td colspan="5" class="text-muted small p-3">No commands sent.</td></tr><?php endif; ?></tbody></table></div></div>
    <div class="card mb-3" id="logs"><div class="card-header">Worker logs <span class="small text-muted fw-normal">latest 100 entries reported by this VPS</span></div><div class="table-responsive" style="max-height:360px"><table class="table table-sm mb-0"><thead><tr><th>Time</th><th>Level</th><th>Job</th><th>Message</th></tr></thead><tbody>
      <?php foreach ($logs as $l): ?><tr><td class="small text-nowrap"><?= e($l['created_at']) ?></td><td><?= status_badge($l['level'] === 'warning' ? 'blocked' : ($l['level'] === 'error' ? 'error' : 'idle')) ?></td><td class="small"><a href="<?= url('/remote-browser/jobs/' . $l['job_uuid']) ?>">#<?= (int)$l['job_id'] ?></a></td><td class="small text-break"><?= e($l['message']) ?></td></tr><?php endforeach; ?>
      <?php if (!$logs): ?><tr><td colspan="4" class="text-muted small p-3">No log entries yet.</td></tr><?php endif; ?></tbody></table></div></div>
    <div class="card mb-3"><div class="card-header">Heartbeats <span class="small text-muted fw-normal">latest 60</span></div><div class="table-responsive" style="max-height:260px"><table class="table table-sm mb-0"><thead><tr><th>Time</th><th>Worker</th><th>CPU</th><th>RAM</th><th>Version</th></tr></thead><tbody>
      <?php foreach ($beats as $b): ?><tr><td class="small"><?= e($b['created_at']) ?></td><td><?= e($b['worker_status']) ?></td><td><?= e($b['cpu_percent']) ?>%</td><td><?= e($b['ram_percent']) ?>%</td><td class="mono small"><?= e($b['agent_version']) ?></td></tr><?php endforeach; ?></tbody></table></div></div>
    <div class="card"><div class="card-header">Security events</div><ul class="list-group list-group-flush small">
      <?php foreach ($audit as $a): ?><li class="list-group-item d-flex justify-content-between"><span class="mono"><?= e($a['action']) ?></span><span class="text-muted"><?= e($a['created_at']) ?> · <?= e($a['ip']) ?></span></li><?php endforeach; ?>
      <?php if (!$audit): ?><li class="list-group-item text-muted">None.</li><?php endif; ?></ul></div>
  </div>
</div>
