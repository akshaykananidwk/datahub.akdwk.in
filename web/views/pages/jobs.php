<?php use App\Core\View; ?>
<div class="card">
  <div class="card-header flex-wrap">
    <form class="d-flex flex-wrap gap-2" method="get">
      <input class="form-control form-control-sm" style="width:220px" name="q" value="<?= e($filters['q']) ?>" placeholder="Search name, keyword, location">
      <select class="form-select form-select-sm w-auto" name="status" data-autosubmit><option value="">All statuses</option><?php foreach (['queued', 'running', 'paused', 'completed', 'failed', 'cancelled'] as $s): ?><option <?= $filters['status'] === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select>
      <select class="form-select form-select-sm w-auto" name="source" data-autosubmit aria-label="Source"><option value="">All sources</option><?php foreach (['WEB' => 'Website', 'DESKTOP' => 'Desktop Agent', 'CHROME_EXTENSION' => 'Chrome Extension'] as $k => $lbl): ?><option value="<?= $k ?>" <?= ($filters['source'] ?? '') === $k ? 'selected' : '' ?>><?= $lbl ?></option><?php endforeach; ?></select>
      <select class="form-select form-select-sm w-auto" name="mode" data-autosubmit><option value="">All modes</option><option value="demo" <?= $filters['mode'] === 'demo' ? 'selected' : '' ?>>Demo</option><option value="live" <?= $filters['mode'] === 'live' ? 'selected' : '' ?>>Live</option></select>
      <button class="btn btn-sm btn-primary"><i class="bi bi-search"></i></button>
    </form>
    <?php if (can('extraction.create')): ?><a class="btn btn-sm btn-primary" href="<?= url('/extraction') ?>"><i class="bi bi-plus-lg me-1"></i>New job</a><?php endif; ?>
  </div>
  <?php if (!$jobs): ?><?= View::partial('partials/empty', ['icon' => 'clock-history', 'title' => 'No jobs found', 'text' => 'Adjust filters or start a new extraction.']) ?><?php else: ?>
  <div class="table-responsive"><table class="table table-hover align-middle">
    <thead><tr><th>Job ID</th><th>Job name</th><th>Source</th><th>Category</th><th>Location</th><th>Keyword</th><th>Progress</th><th>Processed</th><th>Failed</th><th>Status</th><th>Device</th><th>Started</th><th>Completed</th></tr></thead>
    <tbody>
    <?php foreach ($jobs as $j): $p = $j['total_records'] ? round($j['processed_records'] / $j['total_records'] * 100, 1) : ($j['status'] === 'completed' ? 100 : 0); ?>
      <tr data-job-uuid="<?= e($j['uuid']) ?>" data-href="<?= url('/jobs/' . $j['uuid']) ?>" style="cursor:pointer">
        <td class="mono">#<?= (int)$j['id'] ?></td>
        <td><a class="fw-semibold" href="<?= url('/jobs/' . $j['uuid']) ?>"><?= e($j['name']) ?></a> <span class="badge <?= $j['mode'] === 'live' ? 'badge-live' : 'badge-demo' ?>"><?= strtoupper(e($j['mode'])) ?></span></td>
        <td class="small"><?= e(['WEB' => 'Website', 'DESKTOP' => 'Desktop Agent', 'CHROME_EXTENSION' => 'Chrome Extension'][$j['source_type'] ?? 'WEB'] ?? '') ?></td>
        <td><?= e($j['category_name'] ?? 'All') ?></td><td class="truncate"><?= e($j['location_text'] ?: '—') ?></td><td><?= e($j['keyword'] ?: '—') ?></td>
        <td style="min-width:120px"><div class="progress"><div class="progress-bar" data-f="bar" style="width:<?= $p ?>%"></div></div><span class="small text-muted" data-f="progress"><?= $p ?>%</span></td>
        <td><span data-f="processed"><?= (int)$j['processed_records'] ?></span>/<span data-f="total"><?= (int)$j['total_records'] ?></span></td>
        <td data-f="failed"><?= (int)$j['failed_records'] ?></td>
        <td data-f="status" data-status="<?= e($j['status']) ?>"><?= status_badge($j['status']) ?></td>
        <td class="small"><?= e($j['execution_target'] === 'server' ? 'Server worker' : ($j['device_name'] ?? '—')) ?></td>
        <td class="small text-nowrap"><?= e($j['started_at'] ?? '—') ?></td><td class="small text-nowrap"><?= e($j['completed_at'] ?? '—') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <div class="card-body border-top"><?= View::partial('partials/pagination', ['pg' => $pg]) ?></div>
  <?php endif; ?>
</div>
