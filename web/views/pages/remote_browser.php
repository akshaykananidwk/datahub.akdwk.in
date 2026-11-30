<?php use App\Core\View;
/** @var array $servers @var array $workflows @var array $jobs @var array $domains */
$old = $_SESSION['_old'] ?? [];
?>
<div class="row g-3 mb-3">
  <div class="col-xl-5"><div class="card h-100"><div class="card-header">New browser job</div><div class="card-body">
    <?php if (!$servers): ?>
      <?= View::partial('partials/empty', ['icon' => 'hdd-network', 'title' => 'No VPS connected', 'text' => 'Connect a VPS in VPS Browser Manager first.']) ?>
    <?php elseif (!can('vps.manage')): ?><p class="small text-muted">You can view browser jobs. Running jobs requires the “Run browser jobs” permission.</p>
    <?php else: ?>
    <form method="post" action="<?= url('/remote-browser') ?>" class="vstack gap-2"><?= csrf_field() ?>
      <div><label class="form-label small fw-semibold">VPS browser</label><select class="form-select" name="device_id" required>
        <?php foreach ($servers as $s): ?><option value="<?= e($s['uuid']) ?>"<?= ($old['device_id'] ?? '') === $s['uuid'] ? ' selected' : '' ?>><?= e($s['name']) ?> — <?= e($s['status'] === 'online' ? 'online' : 'OFFLINE (job waits)') ?></option><?php endforeach; ?></select></div>
      <div><label class="form-label small fw-semibold">Workflow</label><select class="form-select" name="workflow">
        <?php foreach ($workflows as $k => $w): ?><option value="<?= e($k) ?>"<?= ($old['workflow'] ?? '') === $k ? ' selected' : '' ?>><?= e($w['label']) ?> (<?= e(implode(' → ', $w['steps'])) ?>)</option><?php endforeach; ?></select></div>
      <div><label class="form-label small fw-semibold">Search command or URL</label><input class="form-control" name="command" maxlength="500" required placeholder="hotels in dwarka   or   https://www.google.com/maps/search/…" value="<?= e($old['command'] ?? '') ?>">
        <div class="form-text">For “Open Google Maps search”, type a search; the server builds the Google Maps URL. Other workflows need a full URL on an allowed domain.</div></div>
      <button class="btn btn-primary" data-loading="Queuing…"><i class="bi bi-play-fill me-1"></i>Start</button>
    </form><?php endif; ?>
  </div></div></div>
  <div class="col-xl-7"><div class="card h-100"><div class="card-header">How it works</div><div class="card-body small">
    <ol class="ps-3 mb-2"><li>The job is queued for the selected VPS. Only that VPS can claim it, and only one worker runs it at a time.</li>
      <li>The VPS opens Google Chrome, navigates to the URL, waits for the page to load and takes a screenshot. Each step is reported back, so the progress bar shows real execution.</li>
      <li>The result has the final URL, HTTP status, page title, load time, the screenshots and the search context parsed from the URL.</li></ol>
    <p class="mb-2"><i class="bi bi-shield-check text-success me-1"></i>No APIs, scraping or CAPTCHA bypass. The worker never reads business listings from Google Maps pages, and it never creates business records.</p>
    <p class="mb-0">Allowed domains: <?php foreach ($domains as $d): ?><span class="badge text-bg-light border me-1 mono"><?= e($d) ?></span><?php endforeach; ?></p>
  </div></div></div>
</div>
<?= View::partial('pages/_browser_jobs', ['jobs' => $jobs, 'title' => 'Browser jobs']) ?>
