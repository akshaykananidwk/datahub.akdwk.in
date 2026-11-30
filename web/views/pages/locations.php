<div class="row g-3">
  <div class="col-xl-4"><div class="card"><div class="card-header"><?= $edit ? 'Edit location' : 'Add location' ?><?php if ($edit): ?><a class="small" href="<?= url('/locations') ?>">Cancel</a><?php endif; ?></div><div class="card-body">
    <form method="post" action="<?= url('/locations') ?>"><?= csrf_field() ?><input type="hidden" name="uuid" value="<?= e($edit['uuid'] ?? '') ?>">
      <div class="row g-2">
        <div class="col-6"><label class="form-label">Country</label><input class="form-control" name="country" required value="<?= e($edit['country'] ?? 'India') ?>"></div>
        <div class="col-6"><label class="form-label">State</label><input class="form-control" name="state" required value="<?= e($edit['state'] ?? old('state')) ?>"></div>
        <div class="col-6"><label class="form-label">District</label><input class="form-control" name="district" value="<?= e($edit['district'] ?? '') ?>"></div>
        <div class="col-6"><label class="form-label">City</label><input class="form-control" name="city" required value="<?= e($edit['city'] ?? old('city')) ?>"></div>
        <div class="col-4"><label class="form-label">Postal code</label><input class="form-control" name="postal_code" value="<?= e($edit['postal_code'] ?? '') ?>"></div>
        <div class="col-4"><label class="form-label">Latitude</label><input class="form-control" name="latitude" value="<?= e($edit['latitude'] ?? '') ?>"></div>
        <div class="col-4"><label class="form-label">Longitude</label><input class="form-control" name="longitude" value="<?= e($edit['longitude'] ?? '') ?>"></div>
      </div>
      <div class="form-check form-switch my-3"><input class="form-check-input" type="checkbox" name="is_active" id="loc-active" <?= ($edit['is_active'] ?? 1) ? 'checked' : '' ?>><label class="form-check-label" for="loc-active">Active</label></div>
      <button class="btn btn-primary w-100">Save location</button>
    </form></div></div></div>
  <div class="col-xl-8"><div class="card"><div class="card-header"><span>Locations <span class="badge text-bg-primary"><?= count($rows) ?></span></span><form method="get"><input class="form-control form-control-sm" name="q" value="<?= e($q) ?>" placeholder="Search…"></form></div>
    <div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>City</th><th>District</th><th>State</th><th>Country</th><th>PIN</th><th>Coordinates</th><th>Mock pool</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $l): ?><tr><td class="fw-semibold"><?= e($l['city']) ?><?= $l['is_active'] ? '' : ' <span class="badge text-bg-secondary">inactive</span>' ?></td><td><?= e($l['district']) ?></td><td><?= e($l['state']) ?></td><td><?= e($l['country']) ?></td><td><?= e($l['postal_code']) ?></td><td class="mono small"><?= $l['latitude'] !== null ? e($l['latitude'] . ', ' . $l['longitude']) : '—' ?></td><td><?= (int)$l['mock_records'] ?></td>
      <td class="text-end text-nowrap"><a class="btn btn-sm btn-light" href="<?= url('/locations', ['edit' => $l['uuid']]) ?>"><i class="bi bi-pencil"></i></a><form class="d-inline" method="post" action="<?= url('/locations/' . $l['uuid'] . '/delete') ?>" data-confirm="Remove <?= e($l['city']) ?>?"><?= csrf_field() ?><button class="btn btn-sm btn-light text-danger"><i class="bi bi-trash"></i></button></form></td></tr><?php endforeach; ?>
    </tbody></table></div></div></div>
</div>
