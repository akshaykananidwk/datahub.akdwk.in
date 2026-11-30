<?php $s = $summary; $pending = 100 - $s['percent']; ?>
<div data-autorefresh="120"></div>
<div class="alert alert-info d-flex align-items-center gap-2"><i class="bi bi-arrow-clockwise"></i><div>Live development progress, generated from the tracked task list (<code>dev_tasks</code>). Auto-refresh in <strong data-refresh-countdown>120</strong>s. A task counts as <em>tested</em> only with recorded verification evidence.</div></div>
<div class="row g-3 mb-3">
  <div class="col-md-6 col-xl-3"><div class="card stat-card"><div class="stat-icon tone-blue"><i class="bi bi-pie-chart"></i></div><div><div class="stat-value"><?= e($s['percent']) ?>%</div><div class="stat-label">Overall completion</div></div></div></div>
  <div class="col-md-6 col-xl-3"><div class="card stat-card"><div class="stat-icon tone-amber"><i class="bi bi-hourglass-split"></i></div><div><div class="stat-value"><?= e(round($pending, 1)) ?>%</div><div class="stat-label">Pending</div></div></div></div>
  <div class="col-md-6 col-xl-3"><div class="card stat-card"><div class="stat-icon tone-green"><i class="bi bi-check2-all"></i></div><div><div class="stat-value"><?= (int)$s['completed'] ?>/<?= (int)$s['total'] ?></div><div class="stat-label">Tasks completed (<?= (int)$s['tested'] ?> tested)</div></div></div></div>
  <div class="col-md-6 col-xl-3"><div class="card stat-card"><div class="stat-icon tone-violet"><i class="bi bi-calendar-check"></i></div><div><div class="stat-value fs-5"><?= e($s['remaining_hours']) ?> h</div><div class="stat-label">Remaining · est. <?= e($s['estimated_completion']) ?></div></div></div></div>
</div>
<div class="card mb-3"><div class="card-body"><div class="d-flex justify-content-between small mb-1"><span class="fw-semibold">Overall</span><span><?= e($s['percent']) ?>%</span></div><div class="progress lg"><div class="progress-bar" style="width:<?= e($s['percent']) ?>%"></div></div>
<?php if ($s['current']): ?><div class="mt-3"><span class="badge text-bg-primary me-2">Currently working on</span><strong><?= e($s['current']['title']) ?></strong> <span class="text-muted">· <?= e($s['current']['module']) ?> (Phase <?= (int)$s['current']['phase_no'] ?>)</span></div><?php endif; ?>
<?php if ($s['blocked']): ?><div class="mt-2 small text-warning"><i class="bi bi-exclamation-triangle me-1"></i>Blocked: <?= e(implode('; ', array_map(fn($t) => $t['title'], $s['blocked']))) ?></div><?php endif; ?>
</div></div>
<?php if (!$s['phases']): ?><div class="card"><div class="empty-state"><i class="bi bi-kanban"></i>No tasks tracked yet.</div></div><?php endif; ?>
<div class="row g-3">
<?php foreach ($s['phases'] as $ph): $pp = $ph['total'] ? round($ph['done'] / $ph['total'] * 100) : 0; ?>
  <div class="col-lg-6"><div class="card h-100"><div class="card-header"><span>Phase <?= (int)$ph['no'] ?> — <?= e($ph['name']) ?></span><span class="badge text-bg-<?= $pp === 100 ? 'success' : ($pp ? 'primary' : 'secondary') ?>"><?= $ph['done'] ?>/<?= $ph['total'] ?></span></div>
  <ul class="list-group list-group-flush">
    <?php foreach ($ph['tasks'] as $t): ?>
    <li class="list-group-item"><div class="d-flex justify-content-between gap-2"><span><?= e($t['title']) ?></span><?= status_badge($t['status']) ?></div>
      <?php if ($t['evidence']): ?><div class="small text-muted mt-1"><i class="bi bi-patch-check me-1"></i><?= e($t['evidence']) ?></div><?php endif; ?>
      <?php if (can('settings.manage')): ?><form class="d-flex gap-1 mt-2" method="post" action="<?= url('/progress/' . $t['id']) ?>"><?= csrf_field() ?><select class="form-select form-select-sm w-auto" name="status"><?php foreach (['pending', 'in_progress', 'done', 'tested', 'blocked'] as $o): ?><option <?= $o === $t['status'] ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select><input class="form-control form-control-sm" name="evidence" placeholder="Evidence (test run, PR, …)" value="<?= e($t['evidence']) ?>"><button class="btn btn-sm btn-outline-primary">Save</button></form><?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ul></div></div>
<?php endforeach; ?>
</div>
