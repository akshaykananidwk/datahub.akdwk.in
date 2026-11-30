<?php use App\Core\View; ?>
<div class="row g-3 mb-3">
  <div class="col-xl-5"><div class="card h-100"><div class="card-header">Pair a new desktop agent</div><div class="card-body">
    <?php if ($newCode): ?>
      <div class="text-center p-3 rounded-3" style="background:var(--akdh-primary-50)">
        <div class="small text-muted mb-1">One-time pairing code</div>
        <div class="pair-code"><?= e($newCode['code']) ?></div>
        <div class="small mt-1">Expires in <strong data-countdown="<?= e($newCode['expires_at']) ?>">10:00</strong> · shown only once</div>
        <button class="btn btn-sm btn-outline-primary mt-2" data-copy="<?= e($newCode['code']) ?>"><i class="bi bi-clipboard me-1"></i>Copy</button>
      </div>
    <?php endif; ?>
    <ol class="small mt-3 ps-3"><li>Download and install <strong>AK DataHub Desktop Agent</strong> on the Windows PC.</li><li>Open the agent and click <strong>Pair device</strong>.</li><li>Enter server URL <code><?= e(App\Core\Config::get('app.url')) ?></code> and the code.</li><li>The device appears below as <span class="status-dot online"></span>Connected.</li></ol>
    <?php if (can('devices.manage')): ?><form method="post" action="<?= url('/devices/pairing-code') ?>"><?= csrf_field() ?><button class="btn btn-primary w-100"><i class="bi bi-key me-1"></i>Generate pairing code</button></form><?php endif; ?>
    <?php if ($codes): ?><div class="small text-muted mt-3">Recent codes: <?php foreach ($codes as $c): ?><span class="badge text-bg-light border me-1">…<?= e($c['code_hint']) ?> · <?= $c['used_at'] ? 'used' : (strtotime($c['expires_at']) < time() ? 'expired' : 'active') ?></span><?php endforeach; ?></div><?php endif; ?>
  </div></div></div>
  <div class="col-xl-7"><div class="card h-100"><div class="card-header">Agent releases <span class="small text-muted fw-normal">signed auto-update channel</span></div><div class="card-body">
    <?php if ($releases): ?><table class="table table-sm mb-3"><thead><tr><th>Version</th><th>SHA-256</th><th>Published</th></tr></thead><tbody><?php foreach ($releases as $r): ?><tr><td class="fw-semibold"><?= e($r['version']) ?></td><td class="mono small truncate"><?= e($r['sha256']) ?></td><td class="small"><?= e($r['created_at']) ?></td></tr><?php endforeach; ?></tbody></table><?php else: ?><p class="small text-muted">No agent release published yet. Agents check this channel and only install packages whose Ed25519 signature matches the key embedded at build time.</p><?php endif; ?>
    <?php if (can('updates.manage')): ?><details><summary class="small fw-semibold">Publish a release</summary><form class="row g-2 mt-1" method="post" action="<?= url('/agent-releases') ?>"><?= csrf_field() ?>
      <div class="col-4"><input class="form-control form-control-sm" name="version" placeholder="1.1.0" required></div><div class="col-8"><input class="form-control form-control-sm" name="download_url" placeholder="https://github.com/…/AKDataHubAgentSetup-1.1.0.exe" required></div>
      <div class="col-12"><input class="form-control form-control-sm mono" name="sha256" placeholder="sha256 (hex)" required></div><div class="col-12"><input class="form-control form-control-sm mono" name="signature" placeholder="Ed25519 signature (base64) from tools/sign_release.py" required></div>
      <div class="col-12"><textarea class="form-control form-control-sm" name="notes" rows="2" placeholder="Release notes"></textarea></div><div class="col-12"><button class="btn btn-sm btn-primary">Publish</button></div></form></details><?php endif; ?>
  </div></div></div>
</div>
<div class="card"><div class="card-header">Registered devices <span class="badge text-bg-primary"><?= count($devices) ?></span></div>
  <?php if (!$devices): ?><?= View::partial('partials/empty', ['icon' => 'pc-display-horizontal', 'title' => 'No devices paired yet', 'text' => 'Generate a pairing code and enter it in the desktop agent.']) ?><?php else: ?>
  <div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Device</th><th>Status</th><th>Worker</th><th>Version</th><th>CPU / RAM</th><th>Current job</th><th>Jobs</th><th>Last heartbeat</th><th></th></tr></thead><tbody>
  <?php foreach ($devices as $d): ?>
    <tr data-href="<?= url('/devices/' . $d['uuid']) ?>" style="cursor:pointer"><td><a class="fw-semibold" href="<?= url('/devices/' . $d['uuid']) ?>"><?= e($d['name']) ?></a><div class="small text-muted"><?= e($d['hostname']) ?> · <?= e($d['os']) ?></div></td>
    <td><span class="status-dot <?= e($d['status']) ?>"></span><?= e($d['status'] === 'online' ? 'Connected' : ucfirst($d['status'])) ?></td><td><?= $d['worker_status'] ? status_badge($d['worker_status']) : '—' ?></td><td class="mono"><?= e($d['agent_version']) ?></td>
    <td class="small"><?= $d['status'] === 'online' ? e($d['cpu_percent']) . '% / ' . e($d['ram_percent']) . '%' : '—' ?></td><td class="small"><?= $d['current_job_uuid'] ? '<a href="' . url('/jobs/' . $d['current_job_uuid']) . '">' . e($d['current_job_name']) . '</a>' : '—' ?></td><td><?= (int)$d['job_count'] ?></td><td class="small"><?= e(time_ago($d['last_heartbeat_at'])) ?></td>
    <td><a class="btn btn-sm btn-light" href="<?= url('/devices/' . $d['uuid']) ?>"><i class="bi bi-chevron-right"></i></a></td></tr>
  <?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
