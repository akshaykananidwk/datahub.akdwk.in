<?php use App\Core\View;
/** @var array $servers @var array $jobs @var array $config @var ?array $newCode @var string $siteUrl @var array $codes @var int $retention */
$online = count(array_filter($servers, fn($s) => $s['status'] === 'online'));
?>
<div class="alert alert-info small d-flex gap-2"><i class="bi bi-shield-lock"></i><div>The VPS worker connects <strong>outward</strong> to this website over HTTPS with signed requests. Nothing is exposed on the VPS: no SSH credentials, no remote desktop, no shell. Workers only run allowlisted operations and browser workflows on the allowed domains below.</div></div>
<div class="row g-3 mb-3">
  <div class="col-md-3"><?= View::partial('partials/stat', ['tone' => 'primary', 'icon' => 'hdd-network', 'label' => 'VPS browsers', 'value' => count($servers)]) ?></div>
  <div class="col-md-3"><?= View::partial('partials/stat', ['tone' => 'success', 'icon' => 'wifi', 'label' => 'Online', 'value' => $online]) ?></div>
  <div class="col-md-3"><?= View::partial('partials/stat', ['tone' => 'info', 'icon' => 'window-sidebar', 'label' => 'Browser jobs (recent)', 'value' => count($jobs)]) ?></div>
  <div class="col-md-3"><?= View::partial('partials/stat', ['tone' => 'warning', 'icon' => 'eye', 'label' => 'Browser mode', 'value' => $config['headless'] ? 'Headless' : 'Headed (Xvfb)']) ?></div>
</div>
<div class="row g-3 mb-3">
  <div class="col-xl-5"><div class="card h-100"><div class="card-header">Connect a VPS</div><div class="card-body">
    <?php if ($newCode): ?>
      <div class="text-center p-3 rounded-3 mb-3" style="background:var(--akdh-primary-50)">
        <div class="small text-muted mb-1">One-time VPS pairing code</div>
        <div class="pair-code" data-vps-code><?= e($newCode['code']) ?></div>
        <div class="small mt-1">Expires in <strong data-countdown="<?= e($newCode['expires_at']) ?>">10:00</strong> · shown only once</div>
      </div>
      <?php $cmd = 'sudo bash vps/scripts/install-vps.sh --server ' . $siteUrl . ' --code ' . $newCode['code']; ?>
      <div class="small fw-semibold mb-1">Run on the VPS (Ubuntu 22.04/24.04), inside the cloned repository:</div>
      <pre class="small bg-body-tertiary p-2 rounded mb-1" style="white-space:pre-wrap">git clone https://github.com/akshaykananidwk/datahub.akdwk.in.git akdh &amp;&amp; cd akdh
<?= e($cmd) ?></pre>
      <button class="btn btn-sm btn-outline-primary mb-2" data-copy="<?= e($cmd) ?>"><i class="bi bi-clipboard me-1"></i>Copy install command</button>
    <?php endif; ?>
    <ol class="small ps-3"><li>Generate a pairing code (valid 10 minutes, single use).</li><li>On the VPS run the install command as an admin (sudo). It creates the dedicated non-root user <code>akdhvps</code>, installs Google Chrome Stable + Python Playwright in a virtualenv, registers with this website and starts the worker service.</li><li>The VPS appears below as <span class="status-dot online"></span>Online within one heartbeat.</li></ol>
    <?php if (can('vps.manage')): ?><form method="post" action="<?= url('/vps/pairing-code') ?>"><?= csrf_field() ?><button class="btn btn-primary w-100"><i class="bi bi-key me-1"></i>Generate VPS pairing code</button></form><?php endif; ?>
    <?php if ($codes): ?><div class="small text-muted mt-3">Recent codes: <?php foreach ($codes as $c): ?><span class="badge text-bg-light border me-1">…<?= e($c['code_hint']) ?> · <?= $c['used_at'] ? 'used' : (strtotime($c['expires_at']) < time() ? 'expired' : 'active') ?></span><?php endforeach; ?></div><?php endif; ?>
  </div></div></div>
  <div class="col-xl-7"><div class="card h-100"><div class="card-header">Browser settings <span class="small text-muted fw-normal">applied by every VPS on its next heartbeat</span></div><div class="card-body">
    <form method="post" action="<?= url('/vps/settings') ?>" class="row g-2"><?= csrf_field() ?>
      <?php $dis = can('vps.manage') ? '' : ' disabled'; ?>
      <div class="col-sm-4"><label class="form-label small">Browser timeout (s)</label><input class="form-control form-control-sm" type="number" name="browser_timeout" min="10" max="600" value="<?= (int)$config['browser_timeout_seconds'] ?>"<?= $dis ?>></div>
      <div class="col-sm-4"><label class="form-label small">Max concurrent jobs</label><input class="form-control form-control-sm" type="number" name="max_concurrent_jobs" min="1" max="5" value="<?= (int)$config['max_concurrent_jobs'] ?>"<?= $dis ?>></div>
      <div class="col-sm-4"><label class="form-label small">Heartbeat interval (s)</label><input class="form-control form-control-sm" type="number" name="heartbeat_interval" min="10" max="300" value="<?= (int)$config['heartbeat_interval'] ?>"<?= $dis ?>></div>
      <div class="col-sm-4"><label class="form-label small">Retry count</label><input class="form-control form-control-sm" type="number" name="retry_count" min="0" max="5" value="<?= (int)$config['retry_count'] ?>"<?= $dis ?>></div>
      <div class="col-sm-4"><label class="form-label small">Screenshot JPEG quality</label><input class="form-control form-control-sm" type="number" name="screenshot_quality" min="30" max="100" value="<?= (int)$config['screenshot_quality'] ?>"<?= $dis ?>></div>
      <div class="col-sm-4"><label class="form-label small">Keep screenshots (days)</label><input class="form-control form-control-sm" type="number" name="screenshot_retention_days" min="1" max="365" value="<?= (int)$retention ?>"<?= $dis ?>></div>
      <div class="col-12 d-flex flex-wrap gap-3 small my-1">
        <?php foreach (['headless' => 'Headless mode', 'screenshot_full_page' => 'Full-page screenshots', 'session_cleanup' => 'Clean up browser session after each job', 'auto_restart' => 'Auto-restart crashed browser', 'auto_update_browser' => 'Auto-update Chrome'] as $k => $l): ?>
          <label class="form-check"><input class="form-check-input" type="checkbox" name="<?= $k ?>" value="1"<?= !empty($config[$k]) ? ' checked' : '' ?><?= $dis ?>> <?= e($l) ?></label>
        <?php endforeach; ?>
      </div>
      <div class="col-12"><label class="form-label small">Allowed domains <span class="text-muted">(one per line; subdomains included; browser jobs can only open these)</span></label><textarea class="form-control form-control-sm mono" name="allowed_domains" rows="4"<?= $dis ?>><?= e(implode("\n", $config['allowed_domains'])) ?></textarea></div>
      <?php if (can('vps.manage')): ?><div class="col-12"><button class="btn btn-sm btn-primary"><i class="bi bi-save me-1"></i>Save settings</button></div><?php endif; ?>
    </form>
  </div></div></div>
</div>
<div class="card mb-3"><div class="card-header">VPS browsers <span class="badge text-bg-primary"><?= count($servers) ?></span></div>
  <?php if (!$servers): ?><?= View::partial('partials/empty', ['icon' => 'hdd-network', 'title' => 'No VPS connected yet', 'text' => 'Generate a VPS pairing code and run the install command on your VPS.']) ?><?php else: ?>
  <div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th>VPS</th><th>Status</th><th>Worker</th><th>Browser</th><th>CPU / RAM / Disk</th><th>Chrome</th><th>Current job</th><th>Last heartbeat</th><th></th></tr></thead><tbody>
  <?php foreach ($servers as $d): $m = $d['meta']; $on = $d['status'] === 'online'; ?>
    <tr><td><a class="fw-semibold" href="<?= url('/vps/' . $d['uuid']) ?>"><?= e($d['name']) ?></a><div class="small text-muted"><?= e($d['hostname']) ?> · <?= e($m['public_ip'] ?? $d['last_ip']) ?></div></td>
    <td><span class="status-dot <?= e($d['status']) ?>"></span><?= e($on ? 'Online' : ucfirst($d['status'])) ?></td>
    <td><?= $on && $d['worker_status'] ? status_badge($d['worker_status']) : '—' ?></td>
    <td><?= $on && !empty($m['browser_status']) ? status_badge($m['browser_status'] === 'running' ? 'active' : $m['browser_status']) . '<span class="small ms-1">' . e($m['browser_status']) . '</span>' : '—' ?></td>
    <td class="small"><?= $on ? e($d['cpu_percent']) . '% / ' . e($d['ram_percent']) . '% / ' . e($d['disk_percent'] ?? '—') . '%' : '—' ?></td>
    <td class="small mono"><?= e($m['chrome_version'] ?? '—') ?></td>
    <td class="small"><?= $d['current_job_uuid'] ? '<a href="' . url('/remote-browser/jobs/' . $d['current_job_uuid']) . '">' . e($d['current_job_name']) . '</a>' : '—' ?></td>
    <td class="small"><?= e(time_ago($d['last_heartbeat_at'])) ?></td>
    <td><a class="btn btn-sm btn-light" href="<?= url('/vps/' . $d['uuid']) ?>"><i class="bi bi-chevron-right"></i></a></td></tr>
  <?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
<?php if (can('updates.manage')): ?><div class="card mb-3"><div class="card-header">VPS worker release <span class="small text-muted fw-normal">signed automatic update channel</span></div><div class="card-body">
  <?php if ($release): ?><p class="small mb-2">Published: <strong><?= e($release['version']) ?></strong> · <span class="mono"><?= e(substr($release['sha256'], 0, 16)) ?>…</span> · <?= e($release['published_at'] ?? '') ?>. Workers with an older version install it when idle<?= $config['auto_update_worker'] ? '' : ' (automatic update is OFF — use “Update worker” on a VPS)' ?>.</p>
  <?php else: ?><p class="small text-muted mb-2">No worker release published. Releases are Ed25519-signed (<code>php bin/make-vps-worker-release.php</code>); the website and each VPS verify the signature before anything is installed.</p><?php endif; ?>
  <details><summary class="small fw-semibold">Publish a worker release</summary><form class="row g-2 mt-1" method="post" action="<?= url('/vps/worker-release') ?>"><?= csrf_field() ?>
    <div class="col-sm-3"><input class="form-control form-control-sm" name="version" placeholder="1.0.1" required></div><div class="col-sm-9"><input class="form-control form-control-sm" name="download_url" placeholder="https://github.com/…/akdh-vps-worker-1.0.1.zip" required></div>
    <div class="col-12"><input class="form-control form-control-sm mono" name="sha256" placeholder="sha256 (hex)" required></div><div class="col-12"><input class="form-control form-control-sm mono" name="signature" placeholder="Ed25519 signature (base64)" required></div>
    <div class="col-12"><label class="form-check small"><input class="form-check-input" type="checkbox" name="auto_update_worker" value="1"<?= $config['auto_update_worker'] ? ' checked' : '' ?>> Install automatically on idle workers</label></div>
    <div class="col-12"><button class="btn btn-sm btn-primary">Verify &amp; publish</button></div></form></details>
</div></div><?php endif; ?>
<?= View::partial('pages/_browser_jobs', ['jobs' => $jobs, 'title' => 'Recent browser jobs']) ?>
