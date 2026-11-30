<div class="row g-3">
  <div class="col-lg-8"><div class="card"><div class="card-header"><span><?= e($r['name']) ?></span><span><span class="badge <?= $r['data_type'] === 'LIVE' ? 'badge-live' : 'badge-demo' ?>"><?= e($r['data_type']) ?></span><?= $r['is_duplicate'] ? ' <span class="badge text-bg-warning">Duplicate</span>' : '' ?></span></div><div class="card-body">
    <?php if ($r['data_type'] === 'DEMO'): ?><div class="alert alert-warning small py-2">Simulated record from the Mock Data Engine — not a real business. Contact details are fictional.</div><?php endif; ?>
    <dl class="kv row mb-0">
      <?php foreach (['Category' => $r['category_name'], 'Address' => $r['address'], 'Phone' => $r['phone'], 'Website' => $r['website'], 'Rating' => $r['rating'], 'Review count' => $r['review_count'], 'City' => $r['city'], 'State' => $r['state'], 'Country' => $r['country'], 'Postal code' => $r['postal_code'], 'Coordinates' => $r['latitude'] !== null ? $r['latitude'] . ', ' . $r['longitude'] : null, 'Business status' => $r['business_status'], 'Source' => $r['source'] . ($r['source_ref'] ? ' · ' . $r['source_ref'] : ''), 'Extracted' => $r['extracted_at'], 'Processed by' => $r['device_name'] ?? 'Server worker', 'Record ID' => $r['uuid']] as $k => $v): ?>
        <dt class="col-sm-4"><?= e($k) ?></dt><dd class="col-sm-8"><?= $k === 'Website' && $v ? '<a href="' . e($v) . '" target="_blank" rel="noopener nofollow">' . e($v) . '</a>' : e($v ?? '—') ?></dd>
      <?php endforeach; ?>
      <?php if ($r['job_uuid']): ?><dt class="col-sm-4">Job</dt><dd class="col-sm-8"><a href="<?= url('/jobs/' . $r['job_uuid']) ?>"><?= e($r['job_name']) ?></a></dd><?php endif; ?>
    </dl>
  </div></div></div>
  <div class="col-lg-4"><div class="card"><div class="card-header">Duplicate detection</div><div class="card-body">
    <p class="small text-muted">Records sharing the same normalised name, phone and city.</p>
    <?php if (!$dups): ?><div class="small text-success"><i class="bi bi-check2-circle me-1"></i>No duplicates found.</div><?php else: ?><ul class="list-unstyled small mb-0"><?php foreach ($dups as $d): ?><li class="mb-2"><a href="<?= url('/data/' . $d['uuid']) ?>"><?= e($d['name']) ?></a> <span class="text-muted"><?= e($d['extracted_at']) ?></span><?= $d['is_duplicate'] ? '' : ' <span class="badge text-bg-success">original</span>' ?></li><?php endforeach; ?></ul><?php endif; ?>
    <?php if (can('data.delete')): ?><form class="mt-3" method="post" action="<?= url('/data/delete') ?>" data-confirm="Delete this record?"><?= csrf_field() ?><input type="hidden" name="ids[]" value="<?= e($r['uuid']) ?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i>Delete record</button></form><?php endif; ?>
  </div></div></div>
</div>
