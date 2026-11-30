<div class="row g-3">
  <div class="col-xl-4"><div class="card"><div class="card-header"><?= $edit ? 'Edit category' : 'New category' ?><?php if ($edit): ?><a class="small" href="<?= url('/categories') ?>">Cancel</a><?php endif; ?></div><div class="card-body">
    <form method="post" action="<?= url('/categories') ?>"><?= csrf_field() ?><input type="hidden" name="uuid" value="<?= e($edit['uuid'] ?? '') ?>">
      <div class="mb-3"><label class="form-label">Name</label><input class="form-control" name="name" required maxlength="120" value="<?= e($edit['name'] ?? old('name')) ?>"></div>
      <div class="mb-3"><label class="form-label">Description</label><textarea class="form-control" name="description" rows="2" maxlength="500"><?= e($edit['description'] ?? '') ?></textarea></div>
      <div class="row g-2 mb-3"><div class="col"><label class="form-label">Icon</label><input class="form-control" name="icon" placeholder="bootstrap icon e.g. shop" value="<?= e($edit['icon'] ?? '') ?>"></div><div class="col"><label class="form-label">Sort</label><input class="form-control" type="number" name="sort_order" value="<?= e($edit['sort_order'] ?? 100) ?>"></div></div>
      <div class="mb-3"><label class="form-label">Search keywords</label><input class="form-control" name="search_keywords" maxlength="500" value="<?= e($edit['search_keywords'] ?? '') ?>"></div>
      <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" name="is_active" id="cat-active" <?= ($edit['is_active'] ?? 1) ? 'checked' : '' ?>><label class="form-check-label" for="cat-active">Active</label></div>
      <button class="btn btn-primary w-100"><?= $edit ? 'Save changes' : 'Create category' ?></button>
    </form></div></div></div>
  <div class="col-xl-8"><div class="card"><div class="card-header">Categories <span class="badge text-bg-primary"><?= count($cats) ?></span></div>
    <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Category</th><th>Subcategories</th><th>Records</th><th>Mock pool</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($cats as $c): $mine = array_filter($subs, fn($s) => (int)$s['category_id'] === (int)$c['id']); ?>
      <tr><td><i class="bi bi-<?= e($c['icon'] ?: 'tag') ?> text-primary me-2"></i><span class="fw-semibold"><?= e($c['name']) ?></span><?= $c['is_default'] ? ' <span class="badge text-bg-light">default</span>' : '' ?></td>
      <td><?php foreach ($mine as $s): ?><form class="d-inline" method="post" action="<?= url('/subcategories/' . $s['uuid'] . '/delete') ?>"><?= csrf_field() ?><span class="badge text-bg-light border me-1"><?= e($s['name']) ?> <button class="btn btn-link p-0 text-danger small" title="Remove"><i class="bi bi-x"></i></button></span></form><?php endforeach; ?>
        <form class="d-inline-flex mt-1" method="post" action="<?= url('/categories/' . $c['uuid'] . '/subcategories') ?>"><?= csrf_field() ?><input class="form-control form-control-sm" style="width:130px" name="name" placeholder="+ subcategory" required><button class="btn btn-sm btn-light ms-1"><i class="bi bi-plus"></i></button></form></td>
      <td><?= (int)$c['records'] ?></td><td><?= (int)$c['mock_records'] ?></td><td><?= status_badge($c['is_active'] ? 'active' : 'disabled') ?></td>
      <td class="text-end text-nowrap"><a class="btn btn-sm btn-light" href="<?= url('/categories', ['edit' => $c['uuid']]) ?>"><i class="bi bi-pencil"></i></a>
        <form class="d-inline" method="post" action="<?= url('/categories/' . $c['uuid'] . '/delete') ?>" data-confirm="Delete category <?= e($c['name']) ?>?"><?= csrf_field() ?><button class="btn btn-sm btn-light text-danger"><i class="bi bi-trash"></i></button></form></td></tr>
    <?php endforeach; ?></tbody></table></div></div></div>
</div>
