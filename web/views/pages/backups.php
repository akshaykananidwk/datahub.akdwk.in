<?php use App\Core\View; ?>
<div class="row g-3">
  <div class="col-xl-4"><div class="card mb-3"><div class="card-header">Create backup</div><div class="card-body">
    <form method="post" action="<?= url('/backups') ?>"><?= csrf_field() ?>
      <div class="mb-3"><label class="form-label">Type</label><select class="form-select" name="type"><option value="full">Full (files + database)</option><option value="database">Database only</option><option value="files">Application files only</option></select></div>
      <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="background" value="1" id="bg"><label class="form-check-label" for="bg">Run in background worker</label></div>
      <button class="btn btn-primary w-100" data-loading="Creating backup…"><i class="bi bi-shield-check me-1"></i>Create backup</button>
    </form></div></div>
    <div class="card"><div class="card-body small">
      <p><i class="bi bi-lock me-1 text-primary"></i>Backups are <?= $settings['encrypt'] ? '<strong>encrypted</strong> (XChaCha20-Poly1305, key derived from this installation\'s app key)' : '<strong class="text-danger">not encrypted</strong>' ?>. Keep a secure copy of <code>config/config.php</code> — restoring on another server requires the same key.</p>
      <p>Retention: newest <?= (int)$settings['retention'] ?> manual/scheduled backups plus the latest 3 pre-update backups. Scheduled daily backup: <strong><?= $settings['scheduled'] ? 'enabled' : 'disabled' ?></strong> (System Settings).</p>
      <p class="mb-0">Exports, temporary files and existing backups are excluded from file backups.</p>
    </div></div></div>
  <div class="col-xl-8"><div class="card"><div class="card-header">Backups</div>
    <?php if (!$rows): ?><?= View::partial('partials/empty', ['icon' => 'shield-check', 'title' => 'No backups yet']) ?><?php else: ?>
    <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Created</th><th>Type</th><th>Reason</th><th>Version</th><th>Size</th><th>Status</th><th>Download</th><th>Restore</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $b): ?><tr><td class="small text-nowrap"><?= e($b['created_at']) ?><div class="text-muted"><?= e($b['user_name'] ?? 'system') ?></div></td><td><?= e($b['type']) ?><?= $b['encrypted'] ? ' <i class="bi bi-lock-fill text-success" title="encrypted"></i>' : '' ?></td><td><?= e(str_replace('_', ' ', $b['reason'])) ?></td><td class="mono"><?= e($b['app_version']) ?></td><td><?= human_bytes((int)$b['size_bytes']) ?></td><td><?= status_badge($b['status']) ?><?= $b['restored_at'] ? '<div class="small text-muted">restored ' . e($b['restored_at']) . '</div>' : '' ?></td>
      <td class="text-nowrap"><?php if ($b['status'] === 'completed'): ?><?php if ($b['files_path']): ?><a class="btn btn-sm btn-light" href="<?= url('/backups/' . $b['uuid'] . '/download/files') ?>" title="Files"><i class="bi bi-file-zip"></i></a><?php endif; ?><?php if ($b['db_path']): ?><a class="btn btn-sm btn-light" href="<?= url('/backups/' . $b['uuid'] . '/download/database') ?>" title="Database"><i class="bi bi-database"></i></a><?php endif; ?><?php endif; ?></td>
      <td><?php if ($b['status'] === 'completed'): ?><details><summary class="small">Restore…</summary><form class="mt-2" method="post" action="<?= url('/backups/' . $b['uuid'] . '/restore') ?>" data-confirm="Restore this backup? Current data will be overwritten."><?= csrf_field() ?>
        <?php if ($b['files_path']): ?><div class="form-check small"><input class="form-check-input" type="checkbox" name="files" value="1" id="rf<?= (int)$b['id'] ?>"><label class="form-check-label" for="rf<?= (int)$b['id'] ?>">Files</label></div><?php endif; ?>
        <?php if ($b['db_path']): ?><div class="form-check small"><input class="form-check-input" type="checkbox" name="database" value="1" id="rd<?= (int)$b['id'] ?>"><label class="form-check-label" for="rd<?= (int)$b['id'] ?>">Database</label></div><?php endif; ?>
        <div class="input-group input-group-sm mt-1"><input class="form-control" name="confirm" placeholder="Type RESTORE"><button class="btn btn-warning">Restore</button></div></form></details><?php endif; ?></td>
      <td><form method="post" action="<?= url('/backups/' . $b['uuid'] . '/delete') ?>" data-confirm="Delete this backup permanently?"><?= csrf_field() ?><button class="btn btn-sm btn-light text-danger"><i class="bi bi-trash"></i></button></form></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>
</div>
