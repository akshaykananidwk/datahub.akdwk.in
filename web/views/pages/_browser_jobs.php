<?php /** @var array $jobs @var string $title */ ?>
<div class="card"><div class="card-header d-flex justify-content-between"><span><?= e($title) ?></span><a class="small" href="<?= url('/remote-browser') ?>">Remote Browser Extraction →</a></div>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0"><thead><tr><th>Job</th><th>VPS</th><th>Workflow</th><th>Status</th><th>Step</th><th>Progress</th><th>Attempts</th><th>Created</th></tr></thead><tbody>
  <?php foreach ($jobs as $j): ?><tr>
    <td><a href="<?= url('/remote-browser/jobs/' . $j['uuid']) ?>"><?= e($j['name']) ?></a><?= $j['error_message'] ? '<div class="small text-danger text-truncate" style="max-width:320px">' . e($j['error_message']) . '</div>' : '' ?></td>
    <td class="small"><?= e($j['vps_name']) ?></td><td class="small"><?= e(str_replace('_', ' ', $j['workflow'])) ?></td><td><?= status_badge($j['status']) ?></td>
    <td class="small mono"><?= e($j['current_step'] ?? '—') ?></td><td class="small"><?= (int)$j['processed_records'] ?>/<?= (int)$j['total_records'] ?> steps</td><td><?= (int)$j['attempts'] ?></td><td class="small"><?= e($j['created_at']) ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$jobs): ?><tr><td colspan="8" class="text-muted small p-3">No browser jobs yet.</td></tr><?php endif; ?></tbody></table></div>
</div>
