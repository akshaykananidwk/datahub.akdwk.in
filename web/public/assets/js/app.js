/* AK DataHub front-end (no inline scripts: CSP script-src 'self') */
(function () {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
  const base = document.documentElement.dataset.base || '';
  const csrf = () => ($('meta[name="csrf-token"]') || {}).content || '';
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  // ---------- theme ----------
  const applyTheme = (t) => {
    const dark = t === 'dark' || (t === 'auto' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.setAttribute('data-bs-theme', dark ? 'dark' : 'light');
    $$('[data-theme-icon]').forEach((i) => { i.className = dark ? 'bi bi-sun' : 'bi bi-moon-stars'; });
  };
  let theme = 'auto';
  try { theme = localStorage.getItem('akdh-theme') || document.documentElement.dataset.userTheme || 'auto'; } catch (e) { /* storage blocked */ }
  applyTheme(theme);
  document.addEventListener('click', (e) => {
    const t = e.target.closest('[data-toggle-theme]');
    if (!t) return;
    const dark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
    theme = dark ? 'light' : 'dark';
    try { localStorage.setItem('akdh-theme', theme); } catch (err) { /* ignore */ }
    applyTheme(theme);
    document.dispatchEvent(new Event('akdh:theme'));
  });

  // ---------- sidebar ----------
  document.addEventListener('click', (e) => {
    if (e.target.closest('[data-toggle-sidebar]')) $('.sidebar')?.classList.toggle('open');
    if (e.target.classList.contains('sidebar-backdrop')) $('.sidebar')?.classList.remove('open');
  });

  // ---------- toasts ----------
  const toast = (message, type = 'info', html = false) => {
    let c = $('.toast-container');
    if (!c) { c = document.createElement('div'); c.className = 'toast-container position-fixed top-0 end-0 p-3'; document.body.appendChild(c); }
    const icon = { success: 'check-circle-fill', danger: 'exclamation-octagon-fill', warning: 'exclamation-triangle-fill', info: 'info-circle-fill' }[type] || 'info-circle-fill';
    const el = document.createElement('div');
    el.className = `toast align-items-center border-0 text-bg-${type === 'danger' ? 'danger' : type === 'success' ? 'success' : type === 'warning' ? 'warning' : 'primary'} fade-in`;
    el.setAttribute('role', 'alert');
    el.innerHTML = `<div class="d-flex"><div class="toast-body"><i class="bi bi-${icon} me-2"></i>${html ? message : esc(message)}</div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button></div>`;
    c.appendChild(el);
    const t = new bootstrap.Toast(el, { delay: type === 'danger' ? 9000 : 5000 });
    t.show();
    el.addEventListener('hidden.bs.toast', () => el.remove());
  };
  window.akdhToast = toast;
  const flashEl = $('#flash-data');
  if (flashEl) {
    try { JSON.parse(flashEl.textContent).forEach((f) => toast(f.message, f.type, !!f.html)); } catch (e) { /* ignore */ }
  }

  // ---------- API helper ----------
  const api = async (path, opts = {}) => {
    const res = await fetch(base + path, {
      method: opts.method || 'GET', credentials: 'same-origin',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': csrf(), 'X-Requested-With': 'XMLHttpRequest' },
      body: opts.body ? JSON.stringify(opts.body) : undefined,
    });
    const json = await res.json().catch(() => ({ success: false, error: { message: 'Unexpected server response' } }));
    if (!res.ok || !json.success) throw new Error((json.error && json.error.message) || `Request failed (${res.status})`);
    return json.data;
  };
  window.akdhApi = api;

  // ---------- forms: confirm, loading, bulk ----------
  document.addEventListener('submit', (e) => {
    const f = e.target;
    if (f.dataset.confirm && !window.confirm(f.dataset.confirm)) { e.preventDefault(); return; }
    if (f.dataset.bulk) {
      const ids = $$('.row-check:checked').map((c) => c.value);
      if (!ids.length && f.dataset.bulk === 'required') { e.preventDefault(); toast('Select at least one record first.', 'warning'); return; }
      $$('input[name="ids[]"]', f).forEach((i) => i.remove());
      ids.forEach((id) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = 'ids[]'; i.value = id; f.appendChild(i); });
    }
    const btn = f.querySelector('[type="submit"][data-loading]') || (e.submitter && e.submitter.dataset.loading !== undefined ? e.submitter : null);
    if (btn) { btn.disabled = true; btn.innerHTML = `<span class="spinner-border spinner-border-sm me-2"></span>${esc(btn.dataset.loading || 'Working…')}`; }
  });
  const updateBulk = () => {
    const n = $$('.row-check:checked').length;
    $$('[data-selected-count]').forEach((el) => { el.textContent = n; });
    $$('[data-requires-selection]').forEach((el) => { el.disabled = n === 0; });
  };
  document.addEventListener('change', (e) => {
    if (e.target.matches('[data-check-all]')) { $$('.row-check').forEach((c) => { c.checked = e.target.checked; }); }
    if (e.target.matches('.row-check, [data-check-all]')) updateBulk();
    if (e.target.matches('[data-autosubmit]')) e.target.form.submit();
  });
  updateBulk();

  // ---------- copy ----------
  document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-copy]');
    if (!b) return;
    navigator.clipboard?.writeText(b.dataset.copy).then(() => toast('Copied to clipboard', 'success'));
  });

  // ---------- countdown ----------
  $$('[data-countdown]').forEach((el) => {
    const end = Date.parse(el.dataset.countdown.replace(' ', 'T'));
    const tick = () => {
      const s = Math.max(0, Math.round((end - Date.now()) / 1000));
      el.textContent = s > 0 ? `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}` : 'expired';
      if (s > 0) setTimeout(tick, 1000); else el.classList.add('text-danger');
    };
    tick();
  });

  // ---------- auto refresh (progress dashboard: 120 s) ----------
  const ar = $('[data-autorefresh]');
  if (ar) {
    const secs = parseInt(ar.dataset.autorefresh, 10) || 120;
    let left = secs;
    const lbl = $('[data-refresh-countdown]');
    setInterval(() => { left -= 1; if (lbl) lbl.textContent = left; if (left <= 0) window.location.reload(); }, 1000);
  }

  // ---------- notifications ----------
  const notifMenu = $('#notif-menu');
  if (notifMenu) {
    $('#notif-toggle')?.addEventListener('show.bs.dropdown', async () => {
      notifMenu.innerHTML = '<div class="p-3"><div class="skeleton mb-2" style="height:14px"></div><div class="skeleton" style="height:14px;width:70%"></div></div>';
      try {
        const d = await api('/api/v1/notifications');
        notifMenu.innerHTML = d.items.length ? d.items.map((n) => `<a class="dropdown-item py-2 ${n.is_read ? '' : 'fw-semibold'}" href="${esc(n.link ? base + n.link : base + '/notifications')}"><div class="small text-${n.type === 'error' ? 'danger' : n.type}">${esc(n.title)}</div><div class="small text-muted text-wrap">${esc(n.message || '')}</div></a>`).join('') : '<div class="p-3 text-muted small">No notifications</div>';
        notifMenu.insertAdjacentHTML('beforeend', `<div class="dropdown-divider"></div><a class="dropdown-item small text-center" href="${base}/notifications">View all</a>`);
      } catch (err) { notifMenu.innerHTML = `<div class="p-3 small text-danger">${esc(err.message)}</div>`; }
    });
  }

  // ---------- live job progress (SSE with polling fallback) ----------
  const jobEls = $$('[data-job-uuid]');
  const renderJob = (j) => {
    $$(`[data-job-uuid="${j.uuid}"]`).forEach((root) => {
      const set = (k, v) => $$(`[data-f="${k}"]`, root).forEach((el) => { el.textContent = v; });
      set('processed', j.processed_records); set('total', j.total_records); set('failed', j.failed_records);
      set('duplicates', j.duplicate_records ?? 0); set('progress', `${j.progress}%`);
      $$('[data-f="bar"]', root).forEach((b) => { b.style.width = `${j.progress}%`; });
      $$('[data-f="status"]', root).forEach((s) => {
        if (s.dataset.status !== j.status) {
          s.dataset.status = j.status;
          const map = { queued: 'secondary', running: 'primary', paused: 'warning', completed: 'success', failed: 'danger', cancelled: 'dark' };
          s.innerHTML = `<span class="badge rounded-pill text-bg-${map[j.status] || 'secondary'} badge-status">${esc(j.status)}</span>`;
          if (root.dataset.reloadOnFinish && ['completed', 'failed', 'cancelled'].includes(j.status)) setTimeout(() => window.location.reload(), 1200);
        }
      });
    });
  };
  if (jobEls.length) {
    const ids = [...new Set(jobEls.map((e) => e.dataset.jobUuid))].join(',');
    let polling = null;
    const poll = () => { polling = setInterval(async () => { try { (await api(`/api/v1/jobs?ids=${ids}&per_page=50`)).items.forEach(renderJob); } catch (e) { /* keep trying */ } }, 3000); };
    if (window.EventSource) {
      const es = new EventSource(`${base}/api/v1/stream/jobs?ids=${ids}`, { withCredentials: true });
      let gotData = false;
      es.addEventListener('jobs', (ev) => { gotData = true; JSON.parse(ev.data).forEach(renderJob); });
      es.onerror = () => { if (!gotData) { es.close(); if (!polling) poll(); } };
    } else { poll(); }
  }

  // ---------- charts ----------
  const palette = ['#1d4ed8', '#06b6d4', '#22c55e', '#f59e0b', '#ef4444', '#8b5cf6', '#0ea5e9', '#14b8a6', '#f97316', '#64748b'];
  const charts = [];
  const chartColors = () => {
    const dark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
    return { grid: dark ? 'rgba(148,163,184,.12)' : 'rgba(15,23,42,.06)', text: dark ? '#94a3b8' : '#64748b' };
  };
  const buildChart = (canvas, data) => {
    if (!window.Chart) return;
    const kind = canvas.dataset.chart;
    const c = chartColors();
    Chart.defaults.color = c.text;
    Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
    let cfg;
    const empty = (d) => !d || !d.labels || !d.labels.length || (d.values && d.values.every((v) => !v));
    const box = canvas.closest('.chart-box');
    $$('.skeleton', box).forEach((s) => s.remove());
    if (kind === 'daily') {
      cfg = { type: 'bar', data: { labels: data.labels, datasets: [{ label: 'Completed', data: data.completed, backgroundColor: '#1d4ed8', borderRadius: 6, stack: 's' }, { label: 'Failed', data: data.failed, backgroundColor: '#ef4444', borderRadius: 6, stack: 's' }, { label: 'Other', data: data.total.map((t, i) => Math.max(0, t - data.completed[i] - data.failed[i])), backgroundColor: '#93c5fd', borderRadius: 6, stack: 's' }] }, options: { scales: { x: { stacked: true, grid: { display: false } }, y: { stacked: true, beginAtZero: true, ticks: { precision: 0 }, grid: { color: c.grid } } } } };
    } else if (kind === 'doughnut' || kind === 'success') {
      if (empty(data)) { box.innerHTML = '<div class="empty-state"><i class="bi bi-pie-chart"></i>No data yet</div>'; return; }
      cfg = { type: 'doughnut', data: { labels: data.labels, datasets: [{ data: data.values, backgroundColor: kind === 'success' ? ['#22c55e', '#ef4444', '#94a3b8'] : palette, borderWidth: 0 }] }, options: { cutout: '68%', plugins: { legend: { position: 'right' } } } };
    } else if (kind === 'bar') {
      if (empty(data)) { box.innerHTML = '<div class="empty-state"><i class="bi bi-bar-chart"></i>No data yet</div>'; return; }
      cfg = { type: 'bar', data: { labels: data.labels, datasets: [{ label: canvas.dataset.label || 'Records', data: data.values, backgroundColor: '#2563eb', borderRadius: 6 }] }, options: { indexAxis: canvas.dataset.horizontal ? 'y' : 'x', plugins: { legend: { display: false } }, scales: { x: { grid: { color: c.grid } }, y: { beginAtZero: true, grid: { color: c.grid } } } } };
    } else if (kind === 'devices') {
      cfg = { type: 'line', data: { labels: data.labels, datasets: [{ label: 'Active devices', data: data.devices, borderColor: '#1d4ed8', backgroundColor: 'rgba(29,78,216,.12)', fill: true, tension: .35, yAxisID: 'y' }, { label: 'Avg CPU %', data: data.cpu, borderColor: '#06b6d4', borderDash: [4, 4], tension: .35, yAxisID: 'y1', spanGaps: true }] }, options: { scales: { y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: c.grid } }, y1: { position: 'right', min: 0, max: 100, grid: { display: false } }, x: { grid: { display: false } } } } };
    }
    if (!cfg) return;
    cfg.options = Object.assign({ responsive: true, maintainAspectRatio: false, animation: { duration: 600 } }, cfg.options);
    charts.push(new Chart(canvas, cfg));
  };
  const chartEls = $$('canvas[data-chart]');
  const loadCharts = async () => {
    if (!chartEls.length) return;
    try {
      const d = await api('/api/v1/dashboard/stats');
      charts.splice(0).forEach((ch) => ch.destroy());
      chartEls.forEach((cv) => buildChart(cv, d[cv.dataset.key]));
      $$('[data-card]').forEach((el) => { if (d.cards[el.dataset.card] !== undefined) el.textContent = Number(d.cards[el.dataset.card]).toLocaleString(); });
      const ts = $('[data-stats-updated]');
      if (ts) ts.textContent = new Date(d.generated_at).toLocaleTimeString();
      const rate = $('[data-success-rate]');
      if (rate) rate.textContent = d.success.job_rate === null ? '—' : `${d.success.job_rate}%`;
      const rrate = $('[data-record-rate]');
      if (rrate) rrate.textContent = d.success.record_rate === null ? '—' : `${d.success.record_rate}%`;
    } catch (e) { toast(`Could not load statistics: ${e.message}`, 'danger'); }
  };
  if (chartEls.length) { loadCharts(); setInterval(loadCharts, 30000); document.addEventListener('akdh:theme', loadCharts); }

  // ---------- extraction form ----------
  const xf = $('#extraction-form');
  if (xf) {
    const sync = () => {
      const target = $('input[name="execution_target"]:checked', xf)?.value;
      $('#device-select-wrap')?.classList.toggle('d-none', target !== 'agent');
      const geo = $('#use-geo')?.checked;
      $$('.geo-field', xf).forEach((f) => f.classList.toggle('d-none', !geo));
      const cat = $('select[name="category_id"]', xf)?.value;
      $$('select[name="subcategory"] option[data-cat]', xf).forEach((o) => { o.hidden = cat && o.dataset.cat !== cat; });
    };
    xf.addEventListener('change', sync);
    sync();
    $('#quick-location')?.addEventListener('change', (e) => {
      const o = e.target.selectedOptions[0];
      if (!o || !o.value) return;
      ['city', 'district', 'state', 'country', 'postal_code', 'latitude', 'longitude'].forEach((k) => { const i = $(`[name="${k}"]`, xf); if (i && o.dataset[k] !== undefined) i.value = o.dataset[k]; });
    });
    $$('[data-preset]').forEach((b) => b.addEventListener('click', () => {
      const p = JSON.parse(b.dataset.preset);
      Object.entries(p).forEach(([k, v]) => { const i = $(`[name="${k}"]`, xf); if (i) i.value = v; });
      sync();
      toast(`Preset loaded: ${b.textContent.trim()}`, 'info');
    }));
  }

  // ---------- record count summary on data page ----------
  $$('[data-href]').forEach((tr) => tr.addEventListener('click', (e) => { if (!e.target.closest('a,button,input,label')) window.location = tr.dataset.href; }));
})();
