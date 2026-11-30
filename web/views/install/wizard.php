<?php $st = $state; $db = $st['db'] ?? []; $app = $st['app'] ?? []; ?><!doctype html>
<html lang="en" data-bs-theme="light"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>Install · AK DataHub</title>
<link rel="icon" href="<?= asset('img/favicon.svg') ?>" type="image/svg+xml"><link rel="stylesheet" href="<?= asset('vendor/bootstrap/bootstrap.min.css') ?>"><link rel="stylesheet" href="<?= asset('vendor/bootstrap-icons/bootstrap-icons.min.css') ?>"><link rel="stylesheet" href="<?= asset('css/app.css') ?>"></head>
<body><div class="container py-5" style="max-width:860px">
<div class="d-flex align-items-center gap-2 mb-4"><span class="brand-logo" style="background:#1d4ed8;color:#fff">AK</span><div><h1 class="h4 fw-bold mb-0">AK DataHub Installer</h1><div class="small text-muted">One-click setup · v<?= e(app_version()) ?></div></div></div>
<div class="wizard-steps mb-4"><?php foreach ($steps as $n => $label): ?><div class="ws <?= $n === $step ? 'active' : ($n < $step ? 'done' : '') ?>"><?= $n < $step ? '<i class="bi bi-check2"></i>' : $n ?>. <?= e($label) ?></div><?php endforeach; ?></div>
<?php if ($error): ?><div class="alert alert-danger"><i class="bi bi-exclamation-octagon me-2"></i><?= e($error) ?></div><?php endif; ?>
<div class="card"><div class="card-body p-4">
<form method="post" action="<?= url('/install', ['step' => $step]) ?>"><?= csrf_field() ?>
<?php if ($step === 1): ?>
  <h2 class="h5 fw-bold">Server requirement check</h2>
  <table class="table table-sm"><tbody><?php foreach ($checks as [$name, $ok, $detail, $req]): ?><tr><td><?= e($name) ?><?= $req ? '' : ' <span class="badge text-bg-light">recommended</span>' ?></td><td class="small text-muted"><?= e($detail) ?></td><td class="text-end"><?= $ok ? '<i class="bi bi-check-circle-fill text-success"></i>' : ($req ? '<i class="bi bi-x-circle-fill text-danger"></i>' : '<i class="bi bi-exclamation-triangle-fill text-warning"></i>') ?></td></tr><?php endforeach; ?></tbody></table>
  <button class="btn btn-primary">Continue</button>
<?php elseif ($step === 2): ?>
  <h2 class="h5 fw-bold">Database configuration</h2><p class="text-muted small">Create an empty MySQL 8 / MariaDB 10.6+ database and user in your hosting panel, then enter the details. Tables are created automatically — no manual SQL import.</p>
  <div class="row g-3"><div class="col-md-8"><label class="form-label">Host</label><input class="form-control" name="db_host" value="<?= e($db['host'] ?? 'localhost') ?>" required></div><div class="col-md-4"><label class="form-label">Port</label><input class="form-control" name="db_port" value="<?= e($db['port'] ?? 3306) ?>"></div>
  <div class="col-md-4"><label class="form-label">Database name</label><input class="form-control" name="db_name" value="<?= e($db['name'] ?? '') ?>" required></div><div class="col-md-4"><label class="form-label">Username</label><input class="form-control" name="db_user" value="<?= e($db['user'] ?? '') ?>" required autocomplete="off"></div><div class="col-md-4"><label class="form-label">Password</label><input class="form-control" type="password" name="db_pass" autocomplete="new-password"></div>
  <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="allow_existing" id="ae"><label class="form-check-label small" for="ae">The database already has tables — install into it anyway</label></div></div></div>
  <button class="btn btn-primary mt-3">Test connection &amp; continue</button>
<?php elseif ($step === 3): ?>
  <h2 class="h5 fw-bold">Administrator account</h2>
  <div class="row g-3"><div class="col-md-6"><label class="form-label">Full name</label><input class="form-control" name="admin_name" required></div><div class="col-md-6"><label class="form-label">Email</label><input class="form-control" type="email" name="admin_email" required></div>
  <div class="col-md-6"><label class="form-label">Password</label><input class="form-control" type="password" name="admin_password" minlength="10" required autocomplete="new-password"></div><div class="col-md-6"><label class="form-label">Confirm password</label><input class="form-control" type="password" name="admin_password_confirmation" required autocomplete="new-password"></div></div>
  <p class="small text-muted mt-2">At least 10 characters with letters and numbers.</p><button class="btn btn-primary">Continue</button>
<?php elseif ($step === 4): ?>
  <h2 class="h5 fw-bold">Application configuration</h2>
  <?php $guess = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'datahub.akdwk.in') . rtrim((string)App\Core\Config::get('app.base_path', ''), '/'); ?>
  <div class="row g-3"><div class="col-md-8"><label class="form-label">Site URL</label><input class="form-control" name="app_url" value="<?= e($app['url'] ?? $guess) ?>" required></div><div class="col-md-4"><label class="form-label">Timezone</label><input class="form-control" name="timezone" value="<?= e($app['timezone'] ?? 'Asia/Kolkata') ?>"></div>
  <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="force_https" id="fh" <?= str_starts_with($guess, 'https') ? 'checked' : '' ?>><label class="form-check-label" for="fh">Force HTTPS</label></div></div>
  <div class="col-md-8"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="generate_demo" id="gd" checked><label class="form-check-label" for="gd">Generate a demo dataset for Testing Mode (Mock Data Engine)</label></div></div><div class="col-md-4"><input class="form-control" type="number" name="demo_count" min="500" max="5000" value="2500"></div></div>
  <button class="btn btn-primary mt-3">Continue</button>
<?php elseif ($step === 5): ?>
  <h2 class="h5 fw-bold">Ready to install</h2>
  <ul class="small"><li>Database: <strong><?= e(($db['name'] ?? '') . ' @ ' . ($db['host'] ?? '')) ?></strong> (<?= e($st['db_version'] ?? '') ?>)</li><li>Administrator: <strong><?= e($st['admin']['email'] ?? '') ?></strong></li><li>Site URL: <strong><?= e($app['url'] ?? '') ?></strong></li><li>Demo dataset: <strong><?= !empty($app['demo']) ? (int)$app['demo_count'] . ' records' : 'no' ?></strong></li></ul>
  <p class="small text-muted">The installer will run database migrations, create default roles, categories and locations, generate security keys, verify the installation and then lock itself permanently.</p>
  <button class="btn btn-success" type="submit"><i class="bi bi-rocket-takeoff me-1"></i>Install AK DataHub</button>
<?php else: ?>
  <h2 class="h5 fw-bold text-success"><i class="bi bi-check-circle-fill me-2"></i>Installation complete</h2>
  <ul class="small"><?php foreach ($summary as $s): ?><li><?= e($s) ?></li><?php endforeach; ?></ul>
  <div class="alert alert-warning small">Next: configure the background worker cron (<code>* * * * * php <?= e(AKDH_ROOT) ?>/bin/worker.php --once --max-time=55 --quiet</code>) and back up <code>config/config.php</code> securely — it contains your encryption key.</div>
  <a class="btn btn-primary" href="<?= url('/login') ?>">Go to login</a>
<?php endif; ?>
</form></div></div></div></body></html>
