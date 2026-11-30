<?php $online = $d['status'] === 'online'; ?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
  <div><h2 class="h4 fw-bold mb-0"><span class="status-dot <?= e($d['status']) ?>"></span><?= e($d['name']) ?></h2><div class="small text-muted mono"><?= e($d['uuid']) ?></div></div>
  <?php if (can('devices.manage') && $d['status'] !== 'revoked'): ?><div class="d-flex flex-wrap gap-2">
    <?php foreach (['restart_worker' => ['arrow-clockwise', 'Restart worker'], 'pause_worker' => ['pause', 'Pause worker'], 'resume_worker' => ['play', 'Resume worker'], 'check_update' => ['cloud-check', 'Check update'], 'disconnect' => ['plug', 'Disconnect']] as $a => [$i, $l]): ?>
      <form method="post" action="<?= url('/devices/' . $d['uuid'] . '/' . $a) ?>"><?= csrf_field() ?><button class="btn btn-sm btn-outline-primary"><i class="bi bi-<?= $i ?> me-1"></i><?= $l ?></button></form>
    <?php endforeach; ?>
    <form method="post" action="<?= url('/devices/' . $d['uuid'] . '/revoke') ?>" data-confirm="Revoke access for this device? It must be paired again."><?= csrf_field() ?><button class="btn btn-sm btn-danger"><i class="bi bi-shield-x me-1"></i>Revoke access</button></form>
  </div><?php endif; ?>
</div>
<div class="row g-3">
  <div class="col-lg-5"><div class="card mb-3"><div class="card-header">Device</div><div class="card-body"><dl class="kv row mb-0">
    <?php foreach (['Status' => $online ? 'Connected' : ucfirst($d['status']), 'Worker status' => $d['worker_status'] ?? '—', 'Agent version' => $d['agent_version'], 'Hostname' => $d['hostname'], 'Operating system' => $d['os'], 'CPU usage' => $online ? $d['cpu_percent'] . '%' : '—', 'RAM usage' => $online ? $d['ram_percent'] . '% (' . $d['ram_used_mb'] . ' MB)' : '—', 'Uptime' => $d['uptime_seconds'] ? gmdate('H\h i\m', (int)$d['uptime_seconds']) : '—', 'Last heartbeat' => ($d['last_heartbeat_at'] ?? 'never') . ' (' . time_ago($d['last_heartbeat_at']) . ')', 'Last IP' => $d['last_ip'], 'Paired' => $d['paired_at'], 'Revoked' => $d['revoked_at'] ?? '—', 'Records processed' => number_format($processed)] as $k => $v): ?>
      <dt class="col-5"><?= e($k) ?></dt><dd class="col-7"><?= e((string)$v) ?></dd>
    <?php endforeach; ?></dl>
    <?php if ($d['last_error']): ?><div class="alert alert-danger small mb-0 mt-2"><i class="bi bi-exclamation-octagon me-1"></i><?= e($d['last_error']) ?></div><?php endif; ?>
  </div></div>
  <?php if (can('devices.manage')): ?><div class="card"><div class="card-header">Manage</div><div class="card-body">
    <form class="input-group mb-3" method="post" action="<?= url('/devices/' . $d['uuid'] . '/rename') ?>"><?= csrf_field() ?><input class="form-control" name="name" value="<?= e($d['name']) ?>" maxlength="120"><button class="btn btn-outline-primary">Rename</button></form>
    <form method="post" action="<?= url('/devices/' . $d['uuid'] . '/remove') ?>" data-confirm="Remove this device registration permanently?"><?= csrf_field() ?><button class="btn btn-outline-danger btn-sm"><i class="bi bi-trash me-1"></i>Remove device registration</button></form>
  </div></div><?php endif; ?></div>
  <div class="col-lg-7">
    <div class="card mb-3"><div class="card-header">Assigned jobs</div><div class="table-responsive"><table class="table table-sm table-hover mb-0"><thead><tr><th>Job</th><th>Status</th><th>Progress</th><th>Created</th></tr></thead><tbody>
      <?php foreach ($jobs as $j): ?><tr><td><a href="<?= url('/jobs/' . $j['uuid']) ?>"><?= e($j['name']) ?></a></td><td><?= status_badge($j['status']) ?></td><td><?= (int)$j['processed_records'] ?>/<?= (int)$j['total_records'] ?></td><td class="small"><?= e($j['created_at']) ?></td></tr><?php endforeach; ?>
      <?php if (!$jobs): ?><tr><td colspan="4" class="text-muted small p-3">No jobs yet.</td></tr><?php endif; ?></tbody></table></div></div>
    <div class="card mb-3"><div class="card-header">Commands</div><div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Command</th><th>Status</th><th>By</th><th>Created</th><th>Acked</th></tr></thead><tbody>
      <?php foreach ($commands as $c): ?><tr><td><?= e(str_replace('_', ' ', $c['type'])) ?></td><td><?= status_badge($c['status']) ?><?= $c['message'] ? '<div class="small text-muted">' . e($c['message']) . '</div>' : '' ?></td><td class="small"><?= e($c['user_name']) ?></td><td class="small"><?= e($c['created_at']) ?></td><td class="small"><?= e($c['acked_at'] ?? '—') ?></td></tr><?php endforeach; ?>
      <?php if (!$commands): ?><tr><td colspan="5" class="text-muted small p-3">No commands sent.</td></tr><?php endif; ?></tbody></table></div></div>
    <div class="card"><div class="card-header">Heartbeats <span class="small text-muted fw-normal">latest 60</span></div><div class="table-responsive" style="max-height:300px"><table class="table table-sm mb-0"><thead><tr><th>Time</th><th>Worker</th><th>CPU</th><th>RAM</th><th>Version</th></tr></thead><tbody>
      <?php foreach ($beats as $b): ?><tr><td class="small"><?= e($b['created_at']) ?></td><td><?= e($b['worker_status']) ?></td><td><?= e($b['cpu_percent']) ?>%</td><td><?= e($b['ram_percent']) ?>%</td><td class="mono small"><?= e($b['agent_version']) ?></td></tr><?php endforeach; ?></tbody></table></div></div>
  </div>
</div>
