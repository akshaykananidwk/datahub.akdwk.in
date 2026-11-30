<?php $avail = $info && !empty($info['update_available']); ?>
<?php if (!empty($pendingMigrations)): ?>
<div class="alert alert-warning d-flex flex-wrap align-items-center gap-3">
  <div class="flex-grow-1"><strong><i class="bi bi-database-exclamation me-1"></i>Database update required.</strong> The application files (v<?= e($installed) ?>) are newer than the database. Pending: <span class="mono"><?= e(implode(', ', array_map(fn($m) => $m['version'] . '_' . $m['name'], $pendingMigrations))) ?></span>. An encrypted database backup is taken automatically first; if a migration fails the database is restored.</div>
  <form method="post" action="<?= url('/updates/migrate') ?>" data-confirm="Run the pending database migrations now?"><?= csrf_field() ?><button class="btn btn-warning" data-loading="Migrating…"><i class="bi bi-play-fill me-1"></i>Run database migrations</button></form>
</div>
<?php endif; ?>
<div class="row g-3 mb-3">
  <div class="col-md-4"><div class="card stat-card"><div class="stat-icon tone-blue"><i class="bi bi-box-seam"></i></div><div><div class="stat-value"><?= e($installed) ?></div><div class="stat-label">Installed version · schema <?= e($migration) ?></div></div></div></div>
  <div class="col-md-4"><div class="card stat-card"><div class="stat-icon tone-<?= $avail ? 'green' : 'slate' ?>"><i class="bi bi-cloud-arrow-down"></i></div><div><div class="stat-value"><?= e($cfg['latest_version'] ?? '—') ?></div><div class="stat-label">Latest release <?= $cfg['last_checked_at'] ? '· checked ' . e(time_ago($cfg['last_checked_at'])) : '' ?></div></div></div></div>
  <div class="col-md-4"><div class="card stat-card"><div class="stat-icon tone-<?= $cfg['public_key'] ? 'green' : 'red' ?>"><i class="bi bi-patch-check"></i></div><div><div class="stat-value fs-6"><?= $cfg['public_key'] ? 'Signature key set' : 'No signing key' ?></div><div class="stat-label">Unsigned releases are always refused</div></div></div></div>
</div>
<div class="row g-3">
  <div class="col-xl-7">
    <div class="card mb-3"><div class="card-header">Release information <div class="d-flex gap-2"><form method="post" action="<?= url('/updates/check') ?>"><?= csrf_field() ?><button class="btn btn-sm btn-outline-primary" data-loading="Checking…"><i class="bi bi-arrow-repeat me-1"></i>Check for update</button></form>
      <?php if ($avail): ?><form method="post" action="<?= url('/updates/apply') ?>" data-confirm="Apply update <?= e($info['version']) ?> now? A full backup is taken first and the site enters maintenance mode."><?= csrf_field() ?><button class="btn btn-sm btn-success" data-loading="Updating…"><i class="bi bi-download me-1"></i>Update now</button></form><?php endif; ?></div></div>
      <div class="card-body"><?php if (!$info): ?><div class="text-muted small">Configure the repository and click “Check for update”.</div><?php else: ?>
        <dl class="kv row mb-2"><?php foreach (['Installed version' => $info['installed_version'] ?? $installed, 'Latest version' => $info['version'] ?? 'none', 'Update availability' => $avail ? 'Available' : 'Up to date / no signed release', 'Commit' => isset($info['commit_sha']) ? substr((string)$info['commit_sha'], 0, 12) : '—', 'Commit message' => $info['commit_message'] ?? '—', 'Commit date' => $info['commit_date'] ?? '—'] as $k => $v): ?><dt class="col-sm-4"><?= e($k) ?></dt><dd class="col-sm-8"><?= e((string)$v) ?></dd><?php endforeach; ?></dl>
        <?php if (!empty($info['release_notes'])): ?><h6 class="fw-bold">Release notes</h6><pre class="small bg-body-tertiary p-3 rounded" style="white-space:pre-wrap"><?= e($info['release_notes']) ?></pre><?php endif; ?>
        <?php if (!empty($info['changed_files'])): ?><h6 class="fw-bold">Changed files (<?= count($info['changed_files']) ?>)</h6><div style="max-height:220px;overflow:auto"><ul class="small mono mb-0"><?php foreach ($info['changed_files'] as $f): ?><li><?= e($f['status']) ?> — <?= e($f['file']) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
      <?php endif; ?></div></div>
    <div class="card"><div class="card-header">Update history</div><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Date</th><th>From → To</th><th>Status</th><th>Backup</th><th>Migrations</th><th>Health</th><th></th></tr></thead><tbody>
      <?php foreach ($history as $h): $hc = $h['health_check'] ? json_decode($h['health_check'], true) : []; ?>
        <tr><td class="small text-nowrap"><?= e($h['started_at']) ?><div class="text-muted"><?= e($h['user_name']) ?></div></td><td class="mono"><?= e($h['from_version']) ?> → <?= e($h['to_version'] ?? '?') ?></td><td><?= status_badge($h['status']) ?></td><td class="small mono"><?= e($h['backup_uuid'] ? substr($h['backup_uuid'], 0, 8) : '—') ?></td><td class="small"><?= e(implode(', ', json_decode((string)$h['migrations_applied'], true) ?: []) ?: '—') ?></td>
        <td class="small"><?= $hc ? (in_array(false, $hc, true) ? '<span class="text-danger">failed</span>' : '<span class="text-success">passed</span>') : '—' ?></td>
        <td><details><summary class="small">Details</summary><ul class="small mb-0"><?php foreach (json_decode((string)$h['steps'], true) ?: [] as $s): ?><li class="<?= $s['status'] === 'error' ? 'text-danger' : '' ?>"><?= e($s['at'] . ' ' . $s['step'] . ($s['detail'] ? ' — ' . $s['detail'] : '')) ?></li><?php endforeach; ?></ul><?php if ($h['error_log']): ?><div class="small text-danger"><?= e($h['error_log']) ?></div><?php endif; ?><?php if ($h['rollback_details']): ?><div class="small mono"><?= e($h['rollback_details']) ?></div><?php endif; ?></details></td></tr>
      <?php endforeach; ?><?php if (!$history): ?><tr><td colspan="7" class="text-muted small p-3">No updates applied yet.</td></tr><?php endif; ?></tbody></table></div></div>
  </div>
  <div class="col-xl-5">
    <div class="card mb-3"><div class="card-header">GitHub repository</div><div class="card-body">
      <form method="post" action="<?= url('/updates/config') ?>"><?= csrf_field() ?>
        <div class="mb-2"><label class="form-label">Repository URL</label><input class="form-control" name="repo_url" value="<?= e($cfg['repo_url']) ?>"></div>
        <div class="row g-2 mb-2"><div class="col"><label class="form-label">Owner</label><input class="form-control" name="repo_owner" value="<?= e($cfg['repo_owner']) ?>"></div><div class="col"><label class="form-label">Name</label><input class="form-control" name="repo_name" value="<?= e($cfg['repo_name']) ?>"></div><div class="col-4"><label class="form-label">Branch</label><input class="form-control" name="branch" value="<?= e($cfg['branch']) ?>"></div></div>
        <div class="mb-2"><label class="form-label">GitHub token</label><input class="form-control mono" type="password" name="github_token" autocomplete="off" placeholder="<?= $cfg['token_set'] ? '•••••••• stored (encrypted) — leave blank to keep' : 'Fine-grained token with read access (private repos)' ?>"><?php if ($cfg['token_set']): ?><div class="form-check small mt-1"><input class="form-check-input" type="checkbox" name="clear_token" id="clear-token"><label class="form-check-label" for="clear-token">Remove stored token</label></div><?php endif; ?></div>
        <div class="mb-3"><label class="form-label">Release signing public key (Ed25519, base64)</label><input class="form-control mono" name="public_key" value="<?= e($cfg['public_key']) ?>" placeholder="Output of: php bin/make-release.php --keygen"></div>
        <button class="btn btn-primary">Save settings</button>
      </form></div></div>
    <div class="card mb-3"><div class="card-header">Manual signed package</div><div class="card-body">
      <form method="post" action="<?= url('/updates/upload') ?>" enctype="multipart/form-data" data-confirm="Apply the uploaded release? A full backup is taken first."><?= csrf_field() ?>
        <div class="mb-2"><label class="form-label">akdatahub-web-x.y.z.zip</label><input class="form-control form-control-sm" type="file" name="package" accept=".zip" required></div>
        <div class="mb-2"><label class="form-label">SHA256SUMS</label><input class="form-control form-control-sm" type="file" name="sums" required></div>
        <div class="mb-3"><label class="form-label">SHA256SUMS.sig</label><input class="form-control form-control-sm" type="file" name="sig" required></div>
        <button class="btn btn-outline-primary btn-sm" data-loading="Applying…">Verify &amp; apply</button>
      </form></div></div>
    <div class="card"><div class="card-header">Protected during updates</div><div class="card-body small"><p class="mb-1 fw-semibold">Never overwritten:</p><p class="mono"><?= e(implode('  ', App\Services\UpdateService::PROTECTED)) ?></p><p class="mb-1 fw-semibold">Release allowlist:</p><p class="mono mb-0"><?= e(implode('  ', App\Services\UpdateService::ALLOWLIST)) ?></p></div></div>
  </div>
</div>
