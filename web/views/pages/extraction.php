<?php use App\Core\View; ?>
<div class="row g-3">
  <div class="col-xl-8">
    <div class="card">
      <div class="card-header"><span><i class="bi bi-rocket-takeoff me-2 text-primary"></i>New extraction job</span><span class="small text-muted fw-normal"><?= number_format($mockCount) ?> simulated source records available</span></div>
      <div class="card-body">
        <?php if (!$mockCount): ?><div class="alert alert-warning">The Mock Data Engine has no source records yet. <a class="alert-link" href="<?= url('/mock-data') ?>">Generate a demo dataset</a> first.</div><?php endif; ?>
        <div class="mb-3 d-flex flex-wrap gap-2 small"><span class="text-muted me-1 align-self-center">Quick presets:</span>
          <?php foreach ([['Hotels in Dwarka', 'Hotels', 'Dwarka', 'Gujarat'], ['Restaurants in Ahmedabad', 'Restaurants', 'Ahmedabad', 'Gujarat'], ['Computer Shops in Rajkot', 'Computer Shops', 'Rajkot', 'Gujarat'], ['Hospitals in Surat', 'Hospitals', 'Surat', 'Gujarat'], ['CCTV Dealers in Gujarat', 'CCTV Dealers', '', 'Gujarat'], ['Mobile Shops in Jamnagar', 'Mobile Shops', 'Jamnagar', 'Gujarat'], ['Schools in Mumbai', 'Schools', 'Mumbai', 'Maharashtra'], ['Real Estate in Delhi', 'Real Estate', 'Delhi', 'Delhi']] as [$lbl, $cat, $city, $state]):
            $cid = ''; foreach ($categories as $c) { if ($c['name'] === $cat) { $cid = (string)$c['id']; } } ?>
            <button type="button" class="btn btn-sm btn-outline-primary rounded-pill" data-preset="<?= e(json_encode(['category_id' => $cid, 'city' => $city, 'state' => $state, 'name' => $lbl, 'keyword' => '', 'locations' => ''])) ?>"><?= e($lbl) ?></button>
          <?php endforeach; ?>
        </div>
        <form id="extraction-form" method="post" action="<?= url('/extraction') ?>">
          <?= csrf_field() ?>
          <div class="row g-3">
            <div class="col-12"><label class="form-label">Data mode</label>
              <div class="d-flex flex-wrap gap-2">
                <input type="radio" class="btn-check" name="mode" id="mode-demo" value="demo" checked><label class="btn btn-outline-primary" for="mode-demo"><i class="bi bi-eyedropper me-1"></i>Testing Mode (Mock Data Engine)</label>
                <input type="radio" class="btn-check" name="mode" id="mode-live" value="live" <?= $liveAvailable ? '' : 'disabled' ?>><label class="btn btn-outline-success" for="mode-live" title="<?= $liveAvailable ? '' : 'Configure a Google Places API key in API Settings' ?>"><i class="bi bi-broadcast me-1"></i>Live Mode (Google Places)<?= $liveAvailable ? '' : ' — not configured' ?></label>
              </div>
            </div>
            <div class="col-md-6"><label class="form-label">Job name <span class="text-lowercase fw-normal">(optional)</span></label><input class="form-control" name="name" maxlength="200" placeholder="Auto-generated from filters" value="<?= e(old('name')) ?>"></div>
            <div class="col-md-6"><label class="form-label">Business category</label><select class="form-select" name="category_id"><option value="">All categories</option><?php foreach ($categories as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (string)old('category_id') === (string)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
            <?php if ($subcategories): ?><div class="col-md-6"><label class="form-label">Subcategory</label><select class="form-select" name="subcategory"><option value="">Any</option><?php foreach ($subcategories as $s): ?><option data-cat="<?= (int)$s['category_id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
            <div class="col-md-6"><label class="form-label">Keyword</label><input class="form-control" name="keyword" maxlength="200" placeholder="e.g. hotel, dental, laptop" value="<?= e(old('keyword')) ?>"></div>
            <div class="col-md-6"><label class="form-label">Business name</label><input class="form-control" name="business_name" maxlength="200" placeholder="Contains…" value="<?= e(old('business_name')) ?>"></div>
            <div class="col-12"><hr class="my-1"><label class="form-label mt-2">Location</label>
              <select class="form-select mb-2" id="quick-location"><option value="">Pick a saved location to fill the fields…</option><?php foreach ($locations as $l): ?><option value="1" <?php foreach (['city', 'district', 'state', 'country', 'postal_code', 'latitude', 'longitude'] as $k): ?>data-<?= $k === 'postal_code' ? 'postal_code' : $k ?>="<?= e($l[$k]) ?>" <?php endforeach; ?>><?= e($l['city'] . ', ' . $l['state']) ?></option><?php endforeach; ?></select>
            </div>
            <div class="col-md-3"><label class="form-label">Country</label><input class="form-control" name="country" maxlength="80" value="<?= e(old('country')) ?>" placeholder="India"></div>
            <div class="col-md-3"><label class="form-label">State</label><input class="form-control" name="state" maxlength="80" value="<?= e(old('state')) ?>"></div>
            <div class="col-md-3"><label class="form-label">District</label><input class="form-control" name="district" maxlength="80" value="<?= e(old('district')) ?>"></div>
            <div class="col-md-3"><label class="form-label">City</label><input class="form-control" name="city" maxlength="80" value="<?= e(old('city')) ?>"></div>
            <div class="col-md-3"><label class="form-label">Postal code</label><input class="form-control" name="postal_code" maxlength="12" value="<?= e(old('postal_code')) ?>"></div>
            <div class="col-md-9"><label class="form-label">Multiple search locations</label><input class="form-control" name="locations" maxlength="2000" placeholder="Separate with ; e.g. Rajkot; Jamnagar; Junagadh" value="<?= e(old('locations')) ?>"></div>
            <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="use-geo"><label class="form-check-label" for="use-geo">Search by coordinates &amp; radius</label></div></div>
            <div class="col-md-4 geo-field d-none"><label class="form-label">Latitude</label><input class="form-control" name="latitude" inputmode="decimal" value="<?= e(old('latitude')) ?>"></div>
            <div class="col-md-4 geo-field d-none"><label class="form-label">Longitude</label><input class="form-control" name="longitude" inputmode="decimal" value="<?= e(old('longitude')) ?>"></div>
            <div class="col-md-4 geo-field d-none"><label class="form-label">Radius (km)</label><input class="form-control" type="number" min="0.1" max="500" step="0.1" name="radius_km" value="<?= e(old('radius_km', '10')) ?>"></div>
            <div class="col-12"><hr class="my-1"></div>
            <div class="col-md-4"><label class="form-label">Record count</label><select class="form-select" name="limit"><?php foreach ([25, 50, 100, 250, 500, 1000, 2500, 5000] as $n): ?><option <?= (int)old('limit', 100) === $n ? 'selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select></div>
            <div class="col-md-4"><label class="form-label">Minimum rating</label><select class="form-select" name="min_rating"><option value="">Any</option><?php foreach ([3, 3.5, 4, 4.5] as $r): ?><option value="<?= $r ?>"><?= $r ?>+</option><?php endforeach; ?></select></div>
            <div class="col-md-4"><label class="form-label">Processed by</label>
              <div class="d-flex gap-3 pt-1">
                <div class="form-check"><input class="form-check-input" type="radio" name="execution_target" id="t-agent" value="agent" checked><label class="form-check-label" for="t-agent">Desktop agent</label></div>
                <div class="form-check"><input class="form-check-input" type="radio" name="execution_target" id="t-server" value="server"><label class="form-check-label" for="t-server">Server worker</label></div>
              </div>
            </div>
            <div class="col-md-6" id="device-select-wrap"><label class="form-label">Assign to device</label><select class="form-select" name="device_id"><option value="">Any available agent</option><?php foreach ($devices as $d): ?><option value="<?= e($d['uuid']) ?>"><?= e($d['name']) ?> — <?= e($d['status']) ?></option><?php endforeach; ?></select><?php if (!$devices): ?><div class="form-text">No agents paired yet — the job waits until one connects, or choose "Server worker".</div><?php endif; ?></div>
          </div>
          <div class="d-flex justify-content-end gap-2 mt-4"><button type="reset" class="btn btn-light">Reset</button><button class="btn btn-primary px-4" type="submit" data-loading="Creating job…" <?= can('extraction.create') ? '' : 'disabled' ?>><i class="bi bi-play-fill me-1"></i>Start Extraction</button></div>
        </form>
      </div>
    </div>
  </div>
  <div class="col-xl-4">
    <div class="card mb-3"><div class="card-header">How a job runs</div><div class="card-body small">
      <ol class="mb-0 ps-3"><li>Matching source records are staged in MySQL.</li><li>A connected desktop agent (or the server worker) claims the job.</li><li>Records are leased in batches, normalised and validated.</li><li>Results are re-validated server-side, de-duplicated and saved.</li><li>Progress below updates live from actual processing.</li></ol>
    </div></div>
    <div class="card"><div class="card-header">Active &amp; recent jobs <a class="small" href="<?= url('/jobs') ?>">History</a></div>
      <?php if (!$activeJobs): ?><?= View::partial('partials/empty', ['icon' => 'hourglass', 'title' => 'No active jobs', 'text' => 'Jobs you start appear here with live progress.']) ?><?php endif; ?>
      <div class="list-group list-group-flush">
      <?php foreach ($activeJobs as $j): ?>
        <a class="list-group-item list-group-item-action" href="<?= url('/jobs/' . $j['uuid']) ?>" data-job-uuid="<?= e($j['uuid']) ?>">
          <div class="d-flex justify-content-between gap-2"><span class="fw-semibold small text-truncate"><?= e($j['name']) ?></span><span data-f="status" data-status="<?= e($j['status']) ?>"><?= status_badge($j['status']) ?></span></div>
          <div class="progress my-2"><div class="progress-bar" data-f="bar" style="width:<?= $j['total_records'] ? round($j['processed_records'] / $j['total_records'] * 100, 1) : 0 ?>%"></div></div>
          <div class="small text-muted"><span data-f="processed"><?= (int)$j['processed_records'] ?></span>/<span data-f="total"><?= (int)$j['total_records'] ?></span> · failed <span data-f="failed"><?= (int)$j['failed_records'] ?></span> · <?= e($j['execution_target'] === 'server' ? 'server' : ($j['device_name'] ?: 'waiting for agent')) ?></div>
        </a>
      <?php endforeach; ?></div>
    </div>
  </div>
</div>
