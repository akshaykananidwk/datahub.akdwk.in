<?php use App\Core\View;
$sortLink = function (string $col, string $label) use ($f) { $q = $_GET; $dir = (($f['sort'] ?? 'id') === $col && ($f['dir'] ?? 'desc') === 'asc') ? 'desc' : 'asc'; $q['sort'] = $col; $q['dir'] = $dir; unset($q['page']); $act = ($f['sort'] ?? '') === $col; return '<a class="sort' . ($act ? ' active' : '') . '" href="?' . e(http_build_query($q)) . '">' . e($label) . ($act ? ' <i class="bi bi-caret-' . (($f['dir'] ?? 'desc') === 'asc' ? 'up' : 'down') . '-fill"></i>' : '') . '</a>'; };
$type = $f['data_type']; ?>
<ul class="nav nav-pills mb-3">
  <li class="nav-item"><a class="nav-link <?= $type === 'DEMO' ? 'active' : '' ?>" href="<?= url('/data', ['data_type' => 'DEMO']) ?>"><i class="bi bi-eyedropper me-1"></i>DEMO dataset <span class="badge text-bg-light ms-1"><?= number_format((int)$counts['demo']) ?></span></a></li>
  <li class="nav-item"><a class="nav-link <?= $type === 'LIVE' ? 'active' : '' ?>" href="<?= url('/data', ['data_type' => 'LIVE']) ?>"><i class="bi bi-broadcast me-1"></i>LIVE dataset <span class="badge text-bg-light ms-1"><?= number_format((int)$counts['live']) ?></span></a></li>
</ul>
<?php if ($type === 'DEMO'): ?><div class="alert alert-warning py-2 small"><i class="bi bi-info-circle me-1"></i>DEMO records are simulated by the Mock Data Engine. Phone numbers and websites are fictional and must not be used for outreach.</div><?php endif; ?>
<?php if ($job): ?><div class="alert alert-info py-2 small">Showing results of job <a class="alert-link" href="<?= url('/jobs/' . $job['uuid']) ?>"><?= e($job['name']) ?></a> · <a href="<?= url('/data', ['data_type' => $type]) ?>">clear</a></div><?php endif; ?>
<div class="card">
  <div class="card-header flex-wrap">
    <form class="d-flex flex-wrap gap-2 align-items-center" method="get">
      <input type="hidden" name="data_type" value="<?= e($type) ?>"><?php if ($job): ?><input type="hidden" name="job" value="<?= e($job['uuid']) ?>"><?php endif; ?>
      <input class="form-control form-control-sm" style="width:210px" type="search" name="q" value="<?= e($f['q'] ?? '') ?>" placeholder="Search name, address, phone…">
      <select class="form-select form-select-sm w-auto" name="source" data-autosubmit aria-label="Source"><option value="">All sources</option><?php foreach (['WEB' => 'Website', 'DESKTOP' => 'Desktop Agent', 'CHROME_EXTENSION' => 'Chrome Extension'] as $k => $lbl): ?><option value="<?= $k ?>" <?= ($f['source'] ?? '') === $k ? 'selected' : '' ?>><?= $lbl ?></option><?php endforeach; ?></select>
      <select class="form-select form-select-sm w-auto" name="category_id" data-autosubmit><option value="">All categories</option><?php foreach ($categories as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (string)($f['category_id'] ?? '') === (string)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select>
      <select class="form-select form-select-sm w-auto" name="city" data-autosubmit><option value="">All cities</option><?php foreach ($cities as $c): ?><option <?= ($f['city'] ?? '') === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?></select>
      <select class="form-select form-select-sm w-auto" name="min_rating" data-autosubmit><option value="">Any rating</option><?php foreach ([3, 3.5, 4, 4.5] as $r): ?><option value="<?= $r ?>" <?= (string)($f['min_rating'] ?? '') === (string)$r ? 'selected' : '' ?>><?= $r ?>+ ★</option><?php endforeach; ?></select>
      <select class="form-select form-select-sm w-auto" name="duplicates" data-autosubmit><option value="all">All records</option><option value="hide" <?= ($f['duplicates'] ?? '') === 'hide' ? 'selected' : '' ?>>Hide duplicates</option><option value="only" <?= ($f['duplicates'] ?? '') === 'only' ? 'selected' : '' ?>>Duplicates only</option></select>
      <select class="form-select form-select-sm w-auto" name="per" data-autosubmit><?php foreach ([10, 25, 50, 100] as $n): ?><option <?= $pg['per'] === $n ? 'selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select>
      <button class="btn btn-sm btn-primary"><i class="bi bi-funnel"></i> Filter</button>
    </form>
    <div class="d-flex flex-wrap gap-2 align-items-center">
      <span class="small text-muted"><span data-selected-count>0</span> selected</span>
      <?php if (can('data.export')): ?>
      <form method="post" action="<?= url('/exports') ?>" data-bulk="required" class="d-flex gap-1"><?= csrf_field() ?><input type="hidden" name="scope" value="selected"><input type="hidden" name="data_type" value="<?= e($type) ?>">
        <select class="form-select form-select-sm w-auto" name="format"><option value="csv">CSV</option><option value="xlsx">Excel</option><option value="json">JSON</option></select>
        <button class="btn btn-sm btn-outline-primary" data-requires-selection title="Export selected records"><i class="bi bi-download me-1"></i>Export selected</button></form>
      <form method="post" action="<?= url('/exports') ?>" class="d-flex gap-1"><?= csrf_field() ?><input type="hidden" name="scope" value="search"><?php foreach ($f as $k => $v): if (in_array($k, ['sort', 'dir'], true)) continue; ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?>
        <select class="form-select form-select-sm w-auto" name="format"><option value="csv">CSV</option><option value="xlsx">Excel</option><option value="json">JSON</option></select>
        <button class="btn btn-sm btn-primary" title="Export current search"><i class="bi bi-cloud-arrow-down me-1"></i>Export search</button></form>
      <?php endif; ?>
      <?php if (can('data.delete')): ?><form method="post" action="<?= url('/data/delete') ?>" data-bulk="required" data-confirm="Delete the selected records?"><?= csrf_field() ?><button class="btn btn-sm btn-outline-danger" data-requires-selection title="Delete selected"><i class="bi bi-trash"></i></button></form><?php endif; ?>
    </div>
  </div>
  <?php if (!$rows): ?><?= View::partial('partials/empty', ['icon' => 'table', 'title' => 'No records found', 'text' => 'Run an extraction job or adjust the filters.', 'action' => can('extraction.create') ? ['/extraction', 'Start an extraction'] : null]) ?>
  <?php else: ?>
  <div class="table-responsive"><table class="table table-hover align-middle">
    <thead><tr><th><input class="form-check-input" type="checkbox" data-check-all aria-label="Select all"></th><th>Sr. No.</th><th><?= $sortLink('name', 'Business Name') ?></th><th><?= $sortLink('category_name', 'Category') ?></th><th>Address</th><th>Phone</th><th>Website</th><th><?= $sortLink('rating', 'Rating') ?></th><th><?= $sortLink('review_count', 'Reviews') ?></th><th><?= $sortLink('city', 'City') ?></th><th><?= $sortLink('state', 'State') ?></th><th>Source</th><th>Data Type</th><th><?= $sortLink('extracted_at', 'Extraction Date') ?></th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $i => $r): ?>
      <tr>
        <td><input class="form-check-input row-check" type="checkbox" value="<?= e($r['uuid']) ?>" aria-label="Select"></td>
        <td class="text-muted"><?= ($pg['page'] - 1) * $pg['per'] + $i + 1 ?></td>
        <td class="fw-semibold"><a href="<?= url('/data/' . $r['uuid']) ?>"><?= e($r['name']) ?></a><?= $r['is_duplicate'] ? ' <span class="badge text-bg-warning" title="Duplicate of an earlier record">dup</span>' : '' ?></td>
        <td><?= e($r['category_name']) ?></td><td class="truncate" title="<?= e($r['address']) ?>"><?= e($r['address']) ?></td>
        <td class="mono text-nowrap"><?= e($r['phone'] ?? '—') ?></td>
        <td class="truncate"><?php if ($r['website']): ?><a href="<?= e($r['website']) ?>" target="_blank" rel="noopener nofollow"><?= e(preg_replace('#^https?://#', '', (string)$r['website'])) ?></a><?php else: ?>—<?php endif; ?></td>
        <td class="text-nowrap"><?= $r['rating'] !== null ? '<i class="bi bi-star-fill text-warning"></i> ' . e($r['rating']) : '—' ?></td><td><?= e($r['review_count'] ?? '—') ?></td>
        <td><?= e($r['city']) ?></td><td><?= e($r['state']) ?></td><td class="small"><?= e($r['source'] === 'mock' ? 'Mock Engine' : 'Google Places') ?><div class="text-muted"><?= e(['WEB' => 'Website', 'DESKTOP' => 'Desktop Agent', 'CHROME_EXTENSION' => 'Chrome Extension'][$r['source_type'] ?? 'WEB'] ?? '') ?></div></td>
        <td><span class="badge <?= $r['data_type'] === 'LIVE' ? 'badge-live' : 'badge-demo' ?>"><?= e($r['data_type']) ?></span></td>
        <td class="small text-nowrap"><?= e(date('d M Y H:i', strtotime((string)$r['extracted_at']))) ?></td>
        <td><a class="btn btn-sm btn-light" href="<?= url('/data/' . $r['uuid']) ?>" title="Details"><i class="bi bi-eye"></i></a></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <div class="card-body border-top"><?= View::partial('partials/pagination', ['pg' => $pg]) ?></div>
  <?php endif; ?>
</div>
