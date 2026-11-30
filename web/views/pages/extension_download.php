<?php $v = $version; ?>
<div class="row g-3">
  <div class="col-xl-7">
    <div class="card mb-3"><div class="card-body d-flex flex-wrap align-items-center gap-3">
      <div class="brand-logo" style="width:56px;height:56px;font-size:1.2rem;background:#1d4ed8;color:#fff">AK</div>
      <div class="flex-grow-1"><h2 class="h5 fw-bold mb-1">AK DataHub Chrome Extension</h2><div class="text-muted small">Create extraction jobs from your Google Maps searches. Results appear here in Data Management.</div></div>
      <?php if ($pkg): ?><a class="btn btn-primary" href="<?= url('/extension/download') ?>"><i class="bi bi-download me-1"></i>Download v<?= e($pkg['version']) ?> (<?= human_bytes($pkg['size']) ?>)</a><?php else: ?><span class="badge text-bg-warning">Package not built on this server</span><?php endif; ?>
    </div>
    <?php if ($pkg): ?><div class="card-body border-top small"><span class="text-muted">SHA-256:</span> <span class="mono"><?= e($pkg['sha256']) ?></span></div><?php endif; ?></div>
    <div class="card mb-3"><div class="card-header">Install (custom installation)</div><div class="card-body">
      <ol class="mb-2">
        <li>Download the extension ZIP above.</li>
        <li>Extract the ZIP into a folder you will keep (for example <code>Documents\AKDataHub-Extension</code>).</li>
        <li>Open <code>chrome://extensions</code> in Google Chrome.</li>
        <li>Turn on <strong>Developer mode</strong> (top-right).</li>
        <li>Click <strong>Load unpacked</strong> and select the extracted folder (the one containing <code>manifest.json</code>).</li>
        <li>Pin <strong>AK DataHub</strong> from the puzzle-piece menu, click it and sign in with your AK DataHub account.</li>
      </ol>
      <p class="small text-muted mb-0">Chrome only installs extensions with your explicit action — a website cannot install or update an extension silently. A Chrome Web Store listing can be published later for one-click install and automatic updates.</p>
    </div></div>
    <div class="card mb-3"><div class="card-header">Update</div><div class="card-body small">
      <p>The extension checks for new versions and shows <strong>Update available</strong> with release notes. For a custom installation:</p>
      <ol class="mb-2"><li>Download the new ZIP from this page.</li><li>Replace the contents of your extension folder with the new files.</li><li>Open <code>chrome://extensions</code> and click the <strong>reload</strong> icon on AK DataHub.</li></ol>
      <p class="mb-0">Your sign-in is kept. If the administrator raises the minimum supported version, older installations must update before they can continue. Chrome Web Store installations update automatically through Chrome.</p>
    </div></div>
    <div class="card"><div class="card-header">Uninstall</div><div class="card-body small">Open <code>chrome://extensions</code> → AK DataHub → <strong>Remove</strong>. Chrome deletes the extension's local data (including its sign-in). To also end the session on the server, sign out in the extension first, or ask an administrator to revoke the installation.</div></div>
  </div>
  <div class="col-xl-5">
    <div class="card mb-3"><div class="card-header">Version</div><div class="card-body"><dl class="kv row mb-0">
      <dt class="col-5">Latest</dt><dd class="col-7"><?= e($v['latest']) ?></dd>
      <dt class="col-5">Minimum supported</dt><dd class="col-7"><?= e($v['min_supported']) ?></dd>
      <dt class="col-5">Released</dt><dd class="col-7"><?= e($v['released_at'] ?? '—') ?></dd>
      <dt class="col-5">Release notes</dt><dd class="col-7"><?= nl2br(e($v['release_notes'] ?? '—')) ?></dd>
    </dl></div></div>
    <div class="card mb-3"><div class="card-header">What the extension can access</div><div class="card-body small">
      <ul class="mb-2"><li><strong>Storage</strong> — your sign-in session and settings, on this computer only.</li><li><strong>Active tab (on click)</strong> — the address of the tab you are on when you open the extension, to suggest a keyword and location from a Google Maps search.</li><li><strong>Alarms</strong> — refreshes job progress once a minute.</li><li><strong>datahub.akdwk.in</strong> — talks only to your AK DataHub server.</li></ul>
      <p class="mb-0 text-muted">It does not read Google Maps page content, does not scrape, and does not send business data. Business records are produced by AK DataHub on the server: simulated <span class="badge badge-demo">DEMO</span> data in Testing Mode, or the official Google Places API in Live Mode.</p>
    </div></div>
    <div class="card"><div class="card-header">My browsers</div>
      <?php if (!$mine): ?><div class="card-body small text-muted">No extension signed in with your account yet.</div><?php else: ?>
      <ul class="list-group list-group-flush"><?php foreach ($mine as $m): ?><li class="list-group-item small"><div class="d-flex justify-content-between"><strong><?= e($m['name']) ?></strong><?= status_badge($m['status']) ?></div><div class="text-muted"><?= e(trim($m['browser'] . ' ' . $m['browser_version'])) ?> · <?= e($m['os']) ?> · v<?= e($m['extension_version']) ?> · last seen <?= e(time_ago($m['last_seen_at'])) ?></div></li><?php endforeach; ?></ul><?php endif; ?>
    </div>
  </div>
</div>
