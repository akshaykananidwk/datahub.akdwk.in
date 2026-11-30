<?php use App\Core\View; ?>
<div class="row g-3">
  <?php if (can('data.export')): ?><div class="col-xl-4"><div class="card"><div class="card-header">New export</div><div class="card-body">
    <form method="post" action="<?= url('/exports') ?>"><?= csrf_field() ?>
      <div class="mb-3"><label class="form-label">Dataset</label><select class="form-select" name="data_type"><option value="DEMO">DEMO (simulated)</option><option value="LIVE">LIVE</option></select></div>
      <div class="mb-3"><label class="form-label">Scope</label><select class="form-select" name="scope"><option value="all">All permitted records</option><option value="category">Current category</option><option value="job">Current job</option></select></div>
      <div class="mb-3"><label class="form-label">Category</label><select class="form-select" name="category_id"><option value="">—</option><?php foreach ($categories as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
      <div class="mb-3"><label class="form-label">Job</label><select class="form-select" name="job"><option value="">—</option><?php foreach ($jobs as $j): ?><option value="<?= e($j['uuid']) ?>"><?= e($j['name']) ?></option><?php endforeach; ?></select></div>
      <div class="mb-3"><label class="form-label">Format</label><div class="d-flex gap-2"><?php foreach (['csv' => 'CSV', 'xlsx' => 'Excel XLSX', 'json' => 'JSON'] as $k => $v): ?><input type="radio" class="btn-check" name="format" id="fmt-<?= $k ?>" value="<?= $k ?>" <?= $k === 'csv' ? 'checked' : '' ?>><label class="btn btn-outline-primary btn-sm" for="fmt-<?= $k ?>"><?= $v ?></label><?php endforeach; ?></div></div>
      <button class="btn btn-primary w-100" data-loading="Exporting…"><i class="bi bi-cloud-arrow-down me-1"></i>Export</button>
      <p class="small text-muted mt-2 mb-0">Selected records and current-search exports are available from Data Management. Large exports run in the background; links expire automatically.</p>
    </form></div></div></div><?php endif; ?>
  <div class="col-xl-<?= can('data.export') ? 8 : 12 ?>"><div class="card"><div class="card-header">Export history</div>
    <?php if (!$rows): ?><?= View::partial('partials/empty', ['icon' => 'cloud-arrow-down', 'title' => 'No exports yet']) ?><?php else: ?>
    <div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Created</th><th>Format</th><th>Scope</th><th>Rows</th><th>Status</th><th>File</th><th>Expires</th><th>Downloads</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $x): $expired = $x['expires_at'] && strtotime($x['expires_at']) < time(); ?>
      <tr><td class="small text-nowrap"><?= e($x['created_at']) ?><div class="text-muted"><?= e($x['user_name']) ?></div></td><td class="text-uppercase fw-semibold"><?= e($x['format']) ?></td><td><?= e($x['scope']) ?></td><td><?= number_format((int)$x['total_rows']) ?></td><td><?= status_badge($x['status']) ?><?= $x['error'] ? '<div class="small text-danger">' . e($x['error']) . '</div>' : '' ?></td>
      <td class="small"><?= e($x['filename'] ?? '—') ?><?= $x['size_bytes'] ? '<div class="text-muted">' . human_bytes((int)$x['size_bytes']) . '</div>' : '' ?></td><td class="small <?= $expired ? 'text-danger' : '' ?>"><?= e($x['expires_at'] ?? '—') ?></td><td><?= (int)$x['download_count'] ?></td>
      <td><?php if ($x['file_uuid'] && !$expired && !$x['file_deleted']): ?><form method="post" action="<?= url('/exports/link/' . $x['file_uuid']) ?>"><?= csrf_field() ?><button class="btn btn-sm btn-primary"><i class="bi bi-download"></i></button></form><?php endif; ?></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
  </div></div>
</div>
