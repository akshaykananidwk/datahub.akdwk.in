<div class="alert alert-<?= $mode === 'testing' ? 'warning' : 'success' ?>"><i class="bi bi-<?= $mode === 'testing' ? 'eyedropper' : 'broadcast' ?> me-2"></i>Platform mode: <strong><?= $mode === 'testing' ? 'Testing Mode' : 'Live Mode' ?></strong>. Testing Mode uses the internal Mock Data Engine and requires no API keys. Live Mode jobs become available once a provider below is configured and enabled.</div>
<div class="row g-3">
<?php foreach ($cfgs as $c): $isMock = $c['provider'] === 'mock'; ?>
  <div class="col-lg-6"><div class="card h-100"><div class="card-header"><span><i class="bi bi-<?= $isMock ? 'database-gear' : 'geo' ?> me-2 text-primary"></i><?= e($c['name']) ?></span><?= status_badge($c['is_enabled'] ? 'active' : 'disabled') ?></div><div class="card-body">
    <form method="post" action="<?= url('/api-settings') ?>"><?= csrf_field() ?><input type="hidden" name="provider" value="<?= e($c['provider']) ?>">
      <?php if ($isMock): ?>
        <p class="small text-muted">Internal provider — no credentials needed. Produces <span class="badge badge-demo">DEMO</span> records only.</p>
        <label class="form-label">Platform mode</label><select class="form-select mb-3" name="app_mode"><option value="testing" <?= $mode === 'testing' ? 'selected' : '' ?>>Testing Mode</option><option value="live" <?= $mode === 'live' ? 'selected' : '' ?>>Live Mode</option></select>
      <?php else: ?>
        <p class="small text-muted">Google Places API (New) Text Search. Produces <span class="badge badge-live">LIVE</span> records. The key is encrypted at rest (XSalsa20-Poly1305) and never displayed again.</p>
        <label class="form-label">API key</label><input class="form-control mono mb-1" name="api_key" type="password" autocomplete="off" placeholder="<?= $c['key_masked'] ? e($c['key_masked']) . ' (stored)' : 'Paste API key' ?>">
        <?php if ($c['key_masked']): ?><div class="form-check small mb-2"><input class="form-check-input" type="checkbox" name="clear_key" id="clr-<?= e($c['provider']) ?>"><label class="form-check-label" for="clr-<?= e($c['provider']) ?>">Remove stored key</label></div><?php endif; ?>
        <label class="form-label mt-2">Daily request quota (optional)</label><input class="form-control mb-3" type="number" min="0" name="daily_quota" value="<?= e($c['daily_quota']) ?>">
        <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" name="is_enabled" id="en-<?= e($c['provider']) ?>" <?= $c['is_enabled'] ? 'checked' : '' ?>><label class="form-check-label" for="en-<?= e($c['provider']) ?>">Enable provider</label></div>
      <?php endif; ?>
      <button class="btn btn-primary">Save</button>
    </form></div></div></div>
<?php endforeach; ?>
  <div class="col-12"><div class="card"><div class="card-header">API usage (last 30 days)</div><?php if (!$usage): ?><div class="empty-state"><i class="bi bi-activity"></i>No external API calls have been made. Testing Mode uses no paid APIs.</div><?php else: ?><div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Date</th><th>Provider</th><th>Calls</th><th>Units</th></tr></thead><tbody><?php foreach ($usage as $u): ?><tr><td><?= e($u['d']) ?></td><td><?= e($u['provider']) ?></td><td><?= (int)$u['calls'] ?></td><td><?= (int)$u['units'] ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>
</div>
