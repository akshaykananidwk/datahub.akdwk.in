<?php $s = $stats; ?>
<div class="alert alert-warning"><i class="bi bi-eyedropper me-2"></i>The <strong>Mock Data Engine</strong> holds a <strong>simulated</strong> business dataset for Testing Mode. Names and addresses are synthetic, phone numbers use the unallocated <code>555xx</code> prefix and websites use the reserved <code>example.com</code> domain. Every record extracted from it is stored and exported as <span class="badge badge-demo">DEMO</span> — never as a verified real business.</div>
<div class="row g-3 mb-3">
  <div class="col-md-4"><div class="card stat-card"><div class="stat-icon tone-violet"><i class="bi bi-database-gear"></i></div><div><div class="stat-value"><?= number_format($s['total']) ?></div><div class="stat-label">Simulated source records</div></div></div></div>
  <div class="col-md-4"><div class="card stat-card"><div class="stat-icon tone-blue"><i class="bi bi-tags"></i></div><div><div class="stat-value"><?= (int)$s['categories'] ?></div><div class="stat-label">Categories covered</div></div></div></div>
  <div class="col-md-4"><div class="card stat-card"><div class="stat-icon tone-cyan"><i class="bi bi-geo-alt"></i></div><div><div class="stat-value"><?= (int)$s['cities'] ?></div><div class="stat-label">Cities covered</div></div></div></div>
</div>
<div class="row g-3 mb-3">
  <div class="col-lg-4"><div class="card h-100"><div class="card-header">Generate demo dataset</div><div class="card-body">
    <form method="post" action="<?= url('/mock-data/generate') ?>"><?= csrf_field() ?>
      <div class="mb-3"><label class="form-label">Number of records</label><input class="form-control" type="number" name="count" min="1" max="20000" value="1000"></div>
      <div class="mb-3"><label class="form-label">Limit to categories (optional)</label><select class="form-select" name="category_ids[]" multiple size="6"><?php foreach ($categories as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
      <div class="mb-3"><label class="form-label">Random seed (optional, reproducible)</label><input class="form-control" type="number" name="seed" placeholder="e.g. 42"></div>
      <button class="btn btn-primary w-100" data-loading="Generating…"><i class="bi bi-magic me-1"></i>Generate Demo Dataset</button>
    </form></div></div></div>
  <div class="col-lg-4"><div class="card h-100"><div class="card-header">Import CSV / JSON dataset</div><div class="card-body">
    <form method="post" action="<?= url('/mock-data/import') ?>" enctype="multipart/form-data"><?= csrf_field() ?>
      <div class="mb-3"><input class="form-control" type="file" name="dataset" accept=".csv,.json" required></div>
      <p class="small text-muted">Columns/keys: <code>name</code> (required), <code>category</code>, <code>address</code>, <code>phone</code>, <code>website</code>, <code>rating</code>, <code>review_count</code>, <code>city</code>, <code>district</code>, <code>state</code>, <code>country</code>, <code>postal_code</code>, <code>latitude</code>, <code>longitude</code>, <code>business_status</code>, <code>keywords</code>. Max 20 MB / 20,000 rows. Imported rows are treated as DEMO test data.</p>
      <button class="btn btn-outline-primary w-100" data-loading="Importing…"><i class="bi bi-upload me-1"></i>Import dataset</button>
    </form></div></div></div>
  <div class="col-lg-4"><div class="card h-100"><div class="card-header">Batches</div><div class="card-body p-0" style="max-height:300px;overflow:auto"><table class="table table-sm mb-0"><thead><tr><th>Batch</th><th>Origin</th><th>Rows</th></tr></thead><tbody><?php foreach ($s['batches'] as $b): ?><tr><td class="mono small"><?= e($b['import_batch']) ?></td><td><?= e($b['origin']) ?></td><td><?= (int)$b['c'] ?></td></tr><?php endforeach; ?></tbody></table></div>
    <div class="card-body border-top"><form method="post" action="<?= url('/mock-data/purge') ?>" data-confirm="Delete ALL simulated source records?"><?= csrf_field() ?><div class="input-group input-group-sm"><input class="form-control" name="confirm" placeholder="Type PURGE"><button class="btn btn-outline-danger">Purge source data</button></div></form></div></div></div>
</div>
<div class="row g-3">
  <div class="col-lg-4"><div class="card"><div class="card-header">By category</div><div class="card-body p-0" style="max-height:360px;overflow:auto"><table class="table table-sm mb-0"><tbody><?php foreach ($byCategory as $r): ?><tr><td><?= e($r['category_name']) ?></td><td class="text-end"><?= (int)$r['c'] ?></td></tr><?php endforeach; ?></tbody></table></div></div></div>
  <div class="col-lg-3"><div class="card"><div class="card-header">By city</div><div class="card-body p-0" style="max-height:360px;overflow:auto"><table class="table table-sm mb-0"><tbody><?php foreach ($byCity as $r): ?><tr><td><?= e($r['city']) ?></td><td class="text-end"><?= (int)$r['c'] ?></td></tr><?php endforeach; ?></tbody></table></div></div></div>
  <div class="col-lg-5"><div class="card"><div class="card-header">Raw sample <span class="small text-muted fw-normal">unprocessed source rows</span></div><div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Ref</th><th>Name (raw)</th><th>City</th><th>Phone</th></tr></thead><tbody><?php foreach ($sample as $r): ?><tr><td class="mono small"><?= e($r['source_ref']) ?></td><td><code><?= e($r['name']) ?></code></td><td><?= e($r['city']) ?></td><td class="mono small"><?= e($r['phone']) ?></td></tr><?php endforeach; ?></tbody></table></div></div></div>
</div>
