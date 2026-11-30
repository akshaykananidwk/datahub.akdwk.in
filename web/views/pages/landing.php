<div class="hero">
  <nav class="landing-nav"><div class="container d-flex align-items-center">
    <a class="d-flex align-items-center gap-2 text-white fw-bold fs-5" href="<?= url('/') ?>"><span class="brand-logo">AK</span>AK DataHub</a>
    <div class="ms-auto d-flex gap-2">
      <a class="btn btn-outline-light btn-sm d-none d-sm-inline-block" href="#features">Features</a>
      <a class="btn btn-light btn-sm fw-semibold" href="<?= url($loggedIn ? '/dashboard' : '/login') ?>"><?= $loggedIn ? 'Open Dashboard' : 'Sign in' ?> <i class="bi bi-arrow-right"></i></a>
    </div>
  </div></nav>
  <div class="container pt-5">
    <div class="row align-items-center g-5 pt-4">
      <div class="col-lg-6 fade-in">
        <span class="badge rounded-pill bg-white text-primary mb-3 px-3 py-2"><i class="bi bi-stars me-1"></i>Business data extraction platform</span>
        <h1 class="mb-3">Extract. Organize.<br>Analyze.</h1>
        <p class="lead mb-4">Run business data extraction from a central web dashboard, distribute the work to Windows desktop agents, and get clean, de-duplicated results back in real time — ready to filter and export.</p>
        <div class="d-flex flex-wrap gap-2">
          <a class="btn btn-light btn-lg fw-semibold" href="<?= url($loggedIn ? '/extraction' : '/login') ?>"><i class="bi bi-rocket-takeoff me-1"></i>Start extracting</a>
          <a class="btn btn-outline-light btn-lg" href="#how">How it works</a>
        </div>
        <div class="d-flex gap-4 mt-4 small text-white-50">
          <span><i class="bi bi-tags me-1"></i><?= (int)$stats['categories'] ?> categories</span>
          <span><i class="bi bi-geo-alt me-1"></i><?= (int)$stats['locations'] ?> locations</span>
          <span><i class="bi bi-windows me-1"></i>Windows agent</span>
        </div>
      </div>
      <div class="col-lg-6">
        <div class="mock-window">
          <div class="d-flex gap-1 mb-3"><span class="status-dot" style="background:#f87171"></span><span class="status-dot" style="background:#fbbf24"></span><span class="status-dot online"></span><span class="ms-auto small text-white-50">Hotels in Dwarka · 84%</span></div>
          <div class="progress mb-3" style="background:rgba(255,255,255,.15)"><div class="progress-bar" style="width:84%"></div></div>
          <?php foreach ([['Hotel Sea View Residency', 'Dwarka', '4.5'], ['Royal Palace Inn', 'Dwarka', '4.2'], ['Comfort Suites', 'Dwarka', '4.7'], ['Grand Stay Retreat', 'Dwarka', '3.9']] as [$n, $c, $r]): ?>
          <div class="mock-row"><i class="bi bi-building"></i><span class="fw-semibold"><?= e($n) ?></span><span class="text-white-50"><?= e($c) ?></span><span class="ms-auto"><i class="bi bi-star-fill text-warning"></i> <?= e($r) ?></span><span class="badge badge-demo">DEMO</span></div>
          <?php endforeach; ?>
          <div class="small text-white-50 mt-2"><i class="bi bi-info-circle me-1"></i>Illustration using simulated sample data.</div>
        </div>
      </div>
    </div>
  </div>
</div>
<section id="features" class="py-5" style="margin-top:-4rem">
  <div class="container">
    <div class="row g-4">
      <?php foreach ([
        ['rocket-takeoff', 'blue', 'Extraction Center', 'Search by category, keyword, business name, city, state, district, postal code, coordinates and radius — across multiple locations.'],
        ['pc-display-horizontal', 'cyan', 'Desktop Agents', 'Install the Windows agent on any number of PCs, pair with a one-time code, and let them process jobs with signed, replay-protected requests.'],
        ['broadcast', 'green', 'Real-time results', 'Live progress straight from actual processing. Records land in MySQL and appear on the website instantly — never stored on the desktop.'],
        ['funnel', 'violet', 'Data management', 'Search, sort, filter, de-duplicate and bulk-manage records. DEMO and LIVE datasets are always kept separate.'],
        ['cloud-arrow-down', 'amber', 'Exports', 'CSV, Excel (XLSX) and JSON exports of a selection, search, category, job or everything — with expiring secure downloads.'],
        ['shield-check', 'red', 'Secure & maintainable', 'RBAC, CSRF/XSS protection, encrypted secrets, audit logs, encrypted backups and signed GitHub auto-updates with rollback.'],
      ] as [$i, $t, $h, $p]): ?>
      <div class="col-md-6 col-lg-4"><div class="card feature-card"><div class="stat-icon tone-<?= $t ?>"><i class="bi bi-<?= $i ?>"></i></div><h3 class="h5 fw-bold"><?= e($h) ?></h3><p class="text-muted mb-0"><?= e($p) ?></p></div></div>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<section id="how" class="py-5">
  <div class="container">
    <h2 class="fw-bold text-center mb-5">How it works</h2>
    <div class="row g-4">
      <?php foreach (['Install the AK DataHub Desktop Agent on your Windows 10/11 PCs.', 'Generate a one-time pairing code on the website and enter it in the agent.', 'Create an extraction job — pick category, location, keywords and record count.', 'Agents receive the job, process records and stream results back.', 'Filter, de-duplicate and export results from the website.'] as $i => $s): ?>
      <div class="col-md"><div class="d-flex gap-3"><span class="step-num"><?= $i + 1 ?></span><p class="mb-0"><?= e($s) ?></p></div></div>
      <?php endforeach; ?>
    </div>
    <div class="alert alert-warning mt-5 mb-0"><i class="bi bi-eyedropper me-2"></i><strong>Testing Mode:</strong> the platform runs fully without any third-party API key using the built-in Mock Data Engine. Simulated records are always labelled <span class="badge badge-demo">DEMO</span> and are never presented as real businesses.</div>
  </div>
</section>
<footer class="py-4 border-top"><div class="container d-flex flex-wrap justify-content-between small text-muted"><span>© <?= date('Y') ?> AK DataHub · datahub.akdwk.in</span><span>Powered by <a href="https://akdwk.in">akdwk.in</a></span></div></footer>
