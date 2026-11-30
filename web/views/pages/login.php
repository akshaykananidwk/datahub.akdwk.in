<div class="auth-wrap">
  <div class="auth-hero">
    <a class="d-flex align-items-center gap-2 text-white fw-bold fs-5" href="<?= url('/') ?>"><span class="brand-logo">AK</span>AK DataHub</a>
    <div>
      <h2 class="display-6 fw-bold">Extract. Organize. Analyze.</h2>
      <p class="lead text-white-50">Central control for your extraction jobs, desktop agents and business datasets.</p>
      <ul class="list-unstyled mt-4 text-white-50">
        <li class="mb-2"><i class="bi bi-check2-circle text-white me-2"></i>Distributed Windows desktop agents</li>
        <li class="mb-2"><i class="bi bi-check2-circle text-white me-2"></i>Real-time job progress</li>
        <li class="mb-2"><i class="bi bi-check2-circle text-white me-2"></i>CSV · Excel · JSON exports</li>
      </ul>
    </div>
    <div class="small text-white-50">Powered by akdwk.in</div>
  </div>
  <div class="auth-form">
    <div class="inner fade-in">
      <h1 class="h3 fw-bold mb-1">Welcome back</h1>
      <p class="text-muted mb-4">Sign in to your AK DataHub account.</p>
      <?php foreach ($flashes as $f): ?><div class="alert alert-<?= e($f['type']) ?> py-2"><?= e($f['message']) ?></div><?php endforeach; ?>
      <form method="post" action="<?= url('/login') ?>" novalidate>
        <?= csrf_field() ?>
        <div class="mb-3"><label class="form-label" for="email">Email</label><input class="form-control form-control-lg" id="email" type="email" name="email" value="<?= e(old('email')) ?>" autocomplete="username" required autofocus></div>
        <div class="mb-4"><label class="form-label" for="password">Password</label><input class="form-control form-control-lg" id="password" type="password" name="password" autocomplete="current-password" required></div>
        <button class="btn btn-primary btn-lg w-100" type="submit" data-loading="Signing in…">Sign in</button>
      </form>
      <p class="small text-muted mt-4 mb-0"><i class="bi bi-shield-lock me-1"></i>Accounts lock for 15 minutes after 5 failed attempts.</p>
    </div>
  </div>
</div>
