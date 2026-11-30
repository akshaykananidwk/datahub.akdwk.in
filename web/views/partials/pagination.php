<?php /** @var array $pg */ if ($pg['pages'] <= 1) { echo '<div class="small text-muted">' . number_format($pg['total']) . ' result(s)</div>'; return; }
$q = $_GET; $link = function (int $p) use ($q) { $q['page'] = $p; return '?' . http_build_query($q); };
$start = max(1, $pg['page'] - 2); $end = min($pg['pages'], $pg['page'] + 2); ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
  <div class="small text-muted">Showing <?= number_format(($pg['page'] - 1) * $pg['per'] + 1) ?>–<?= number_format(min($pg['total'], $pg['page'] * $pg['per'])) ?> of <?= number_format($pg['total']) ?></div>
  <nav aria-label="Pagination"><ul class="pagination pagination-sm mb-0">
    <li class="page-item <?= $pg['page'] <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= e($link(1)) ?>">«</a></li>
    <li class="page-item <?= $pg['page'] <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= e($link(max(1, $pg['page'] - 1))) ?>">‹</a></li>
    <?php for ($i = $start; $i <= $end; $i++): ?><li class="page-item <?= $i === $pg['page'] ? 'active' : '' ?>"><a class="page-link" href="<?= e($link($i)) ?>"><?= $i ?></a></li><?php endfor; ?>
    <li class="page-item <?= $pg['page'] >= $pg['pages'] ? 'disabled' : '' ?>"><a class="page-link" href="<?= e($link(min($pg['pages'], $pg['page'] + 1))) ?>">›</a></li>
    <li class="page-item <?= $pg['page'] >= $pg['pages'] ? 'disabled' : '' ?>"><a class="page-link" href="<?= e($link($pg['pages'])) ?>">»</a></li>
  </ul></nav>
</div>
