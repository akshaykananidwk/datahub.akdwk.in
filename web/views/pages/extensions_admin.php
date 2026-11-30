<?php use App\Core\View; $s = $stats; ?>
<div class="row row-cols-2 row-cols-md-4 row-cols-xl-7 g-3 mb-3">
  <?php foreach ([['installed', 'Installed', 'puzzle', 'blue'], ['active', 'Active (10 min)', 'broadcast', 'green'], ['disconnected', 'Disconnected', 'plug', 'slate'], ['revoked', 'Revoked', 'shield-x', 'red'], ['users', 'Registered users', 'people', 'violet'], ['jobs', 'Extraction jobs', 'rocket-takeoff', 'cyan'], ['records', 'Records', 'table', 'amber']] as [$k, $l, $i, $t]): ?>
  <div class="col"><?= View::partial('partials/stat', ['label' => $l, 'icon' => $i, 'tone' => $t, 'value' => $s[$k]]) ?></div>
  <?php endforeach; ?>
</div>
<div class="row g-3 mb-3">
  <div class="col-xl-8"><div class="card h-100"><div class="card-header">Installations</div>
    <?php if (!$devices): ?><?= View::partial('partials/empty', ['icon' => 'puzzle', 'title' => 'No extension installations yet', 'text' => 'They appear here after a user signs in from the AK DataHub Chrome extension.', 'action' => ['/extension', 'Download & install guide']]) ?><?php else: ?>
    <div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Installation</th><th>User</th><th>Browser / OS</th><th>Version</th><th>Status</th><th>Last connected</th><th>Jobs</th><th></th></tr></thead><tbody>
    <?php foreach ($devices as $d): $old = $d['extension_version'] && version_compare($d['extension_version'], $minVersion, '<'); ?>
      <tr><td class="fw-semibold"><?= e($d['name']) ?><div class="small text-muted mono"><?= e(substr($d['uuid'], 0, 8)) ?></div></td><td class="small"><?= e($d['user_name']) ?><div class="text-muted"><?= e($d['user_email']) ?></div></td>
      <td class="small"><?= e(trim($d['browser'] . ' ' . $d['browser_version'])) ?><div class="text-muted"><?= e($d['os']) ?></div></td>
      <td class="mono"><?= e($d['extension_version']) ?><?= $old ? ' <span class="badge text-bg-warning">below minimum</span>' : '' ?></td>
      <td><?= $d['status'] === 'revoked' ? status_badge('revoked') : ($d['online'] ? '<span class="status-dot online"></span>Active' : '<span class="status-dot"></span>Disconnected') ?></td>
      <td class="small"><?= e(time_ago($d['last_seen_at'])) ?></td><td><?= (int)$d['jobs'] ?></td>
      <td class="text-end text-nowrap"><?php if ($d['status'] === 'revoked'): ?><form class="d-inline" method="post" action="<?= url('/extensions/' . $d['uuid'] . '/restore') ?>"><?= csrf_field() ?><button class="btn btn-sm btn-outline-primary">Restore</button></form><?php else: ?><form class="d-inline" method="post" action="<?= url('/extensions/' . $d['uuid'] . '/revoke') ?>" data-confirm="Revoke access for this browser? It is signed out immediately."><?= csrf_field() ?><button class="btn btn-sm btn-outline-danger">Revoke</button></form><?php endif; ?>
        <form class="d-inline" method="post" action="<?= url('/extensions/' . $d['uuid'] . '/remove') ?>" data-confirm="Remove this installation?"><?= csrf_field() ?><button class="btn btn-sm btn-light text-danger" title="Remove"><i class="bi bi-trash"></i></button></form></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
  </div></div>
  <div class="col-xl-4">
    <div class="card mb-3"><div class="card-header">Minimum supported version</div><div class="card-body">
      <form class="input-group" method="post" action="<?= url('/extensions/versions') ?>"><?= csrf_field() ?><input type="hidden" name="action" value="min"><input class="form-control mono" name="min_version" value="<?= e($minVersion) ?>" pattern="\d+\.\d+\.\d+" required><button class="btn btn-primary">Save</button></form>
      <p class="small text-muted mt-2 mb-0">Older installations receive <code>426 upgrade_required</code> and are asked to update.</p>
    </div></div>
    <div class="card"><div class="card-header">Publish version</div><div class="card-body">
      <form method="post" action="<?= url('/extensions/versions') ?>"><?= csrf_field() ?>
        <div class="row g-2"><div class="col-5"><input class="form-control form-control-sm mono" name="version" placeholder="1.1.0" pattern="\d+\.\d+\.\d+" required></div><div class="col-7"><input class="form-control form-control-sm" name="download_url" placeholder="/extension or https://…"></div>
        <div class="col-12"><input class="form-control form-control-sm mono" name="sha256" placeholder="ZIP sha256 (optional)" value="<?= e($pkg['sha256'] ?? '') ?>"></div>
        <div class="col-12"><textarea class="form-control form-control-sm" name="release_notes" rows="3" placeholder="Release notes shown in the extension"></textarea></div>
        <div class="col-12"><button class="btn btn-sm btn-primary">Publish</button></div></div>
      </form>
      <table class="table table-sm mt-3 mb-0"><thead><tr><th>Version</th><th>Released</th></tr></thead><tbody><?php foreach ($versions as $v): ?><tr><td class="mono"><?= e($v['version']) ?></td><td class="small"><?= e($v['released_at']) ?></td></tr><?php endforeach; ?></tbody></table>
    </div></div>
  </div>
</div>
<div class="row g-3">
  <div class="col-xl-6"><div class="card"><div class="card-header">Extraction jobs from the extension</div><div class="table-responsive"><table class="table table-sm table-hover mb-0"><thead><tr><th>Job</th><th>Status</th><th>Progress</th><th>Browser</th><th>Created</th></tr></thead><tbody>
    <?php foreach ($jobs as $j): ?><tr><td><a href="<?= url('/jobs/' . $j['uuid']) ?>"><?= e($j['name']) ?></a><div class="small text-muted"><?= e($j['user_name']) ?></div></td><td><?= status_badge($j['status']) ?></td><td><?= (int)$j['processed_records'] ?>/<?= (int)$j['total_records'] ?></td><td class="small"><?= e($j['device_name']) ?></td><td class="small"><?= e($j['created_at']) ?></td></tr><?php endforeach; ?>
    <?php if (!$jobs): ?><tr><td colspan="5" class="small text-muted p-3">No jobs yet.</td></tr><?php endif; ?></tbody></table></div></div></div>
  <div class="col-xl-6"><div class="card"><div class="card-header">Extension logs <span class="small text-muted fw-normal">latest 100</span></div><div class="table-responsive" style="max-height:420px"><table class="table table-sm mb-0"><thead><tr><th>Time</th><th>Level</th><th>Event</th><th>Browser</th><th>Message</th></tr></thead><tbody>
    <?php foreach ($logs as $l): ?><tr><td class="small text-nowrap"><?= e($l['created_at']) ?></td><td><span class="badge text-bg-<?= ['error' => 'danger', 'warning' => 'warning'][$l['level']] ?? 'info' ?>"><?= e($l['level']) ?></span></td><td class="mono small"><?= e($l['event']) ?></td><td class="small"><?= e($l['device_name']) ?></td><td class="small truncate" title="<?= e($l['message']) ?>"><?= e($l['message']) ?></td></tr><?php endforeach; ?>
    <?php if (!$logs): ?><tr><td colspan="5" class="small text-muted p-3">No log entries.</td></tr><?php endif; ?></tbody></table></div></div></div>
</div>
