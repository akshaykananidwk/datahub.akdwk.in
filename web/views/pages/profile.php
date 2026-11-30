<div class="row g-3"><div class="col-lg-6"><div class="card"><div class="card-header">My profile</div><div class="card-body">
<form method="post" action="<?= url('/profile') ?>"><?= csrf_field() ?>
  <div class="mb-2"><label class="form-label">Name</label><input class="form-control" name="name" required value="<?= e($user['name']) ?>"></div>
  <div class="mb-2"><label class="form-label">Email</label><input class="form-control" value="<?= e($user['email']) ?>" disabled></div>
  <div class="mb-3"><label class="form-label">Theme</label><select class="form-select" name="theme"><?php foreach (['auto', 'light', 'dark'] as $t): ?><option <?= $user['theme'] === $t ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></div>
  <hr><div class="mb-2"><label class="form-label">Current password</label><input class="form-control" type="password" name="current_password" autocomplete="current-password"></div>
  <div class="row g-2 mb-3"><div class="col"><label class="form-label">New password</label><input class="form-control" type="password" name="password" autocomplete="new-password"></div><div class="col"><label class="form-label">Confirm</label><input class="form-control" type="password" name="password_confirmation" autocomplete="new-password"></div></div>
  <button class="btn btn-primary">Save</button>
</form></div></div></div>
<div class="col-lg-6"><div class="card"><div class="card-header">Access</div><div class="card-body"><p>Roles: <?php foreach ($roles as $r): ?><span class="badge text-bg-primary me-1"><?= e($r) ?></span><?php endforeach; ?></p><p class="small text-muted mb-0">Last login: <?= e($user['last_login_at'] ?? '—') ?> from <?= e($user['last_login_ip'] ?? '—') ?>. Changing your password signs out other sessions and revokes API tokens.</p></div></div></div></div>
