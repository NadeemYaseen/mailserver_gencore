/* Email Panel 2.0 front end: theme, global search, in-page confirmations, small conveniences. No libraries. */
// Clean address bar: always show just /admin. The real page is kept in history.state so back/forward/reload still work.
(function () {
  var path = location.pathname, real = path + location.search;
  if (path === '/admin') {
    var st = history.state, nav = '';
    try { nav = (performance.getEntriesByType('navigation')[0] || {}).type || ''; } catch (e) {}
    // only a refresh or back/forward returns to the hidden page; a click on /admin always opens the dashboard
    if ((nav === 'reload' || nav === 'back_forward') && st && st.u && st.u.indexOf('/admin/') === 0 && st.u.indexOf('/admin/login.php') !== 0) { location.replace(st.u); return; }
    if (location.search || st) history.replaceState(null, '', '/admin');
    return;
  }
  if (path.indexOf('/admin/') !== 0) return;
  // forms without an explicit action would otherwise submit to the displayed /admin
  Array.prototype.forEach.call(document.forms, function (f) {
    var a = f.getAttribute('action');
    if (a === null || a === '') f.setAttribute('action', (f.getAttribute('method') || 'get').toLowerCase() === 'post' ? real : path);
  });
  history.replaceState({u: real}, '', '/admin' + location.hash);   // keep #section so links to a section still scroll there
})();

(function () {
  'use strict';
  var root = document.documentElement;

  // theme toggle (per-browser preference)
  var tb = document.getElementById('themeBtn');
  if (tb) tb.addEventListener('click', function () {
    var next = root.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
    root.setAttribute('data-bs-theme', next);
    try { localStorage.setItem('ep-theme', next); } catch (e) {}
    charts.forEach(function (c) { c.redraw(); });
  });

  // interactive charts: <div data-chart="flow|failed|mbox" data-u=".."> made by p2_chart() in layout.php
  var charts = [];
  var COLORS = {in: '#066fd1', out: '#0ca678', rej: '#d63939', bnc: '#f59f00', imap: '#d63939', pop3: '#f76707', smtp: '#ae3ec9', other: '#868e96', sto: '#066fd1'};
  function cssVar(n) { return getComputedStyle(root).getPropertyValue(n).trim(); }
  function fmtN(n) { return Number(n).toLocaleString('en-US'); }
  function fmtB(n) { n = Number(n) || 0; var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0, neg = n < 0; n = Math.abs(n); while (n >= 1024 && i < 4) { n /= 1024; i++; } return (neg ? '-' : '') + (i ? n.toFixed(n < 10 ? 1 : 0) : n) + ' ' + u[i]; }
  function setupChart(card) {
    var box = card.querySelector('.chart-box'), tot = card.querySelector('.chart-totals'), btns = card.querySelectorAll('[data-range]');
    var kind = card.dataset.chart, key = 'ep-range-' + kind, range = card.dataset.default || '24h', chart = null, last = null, seq = 0;
    try { var saved = localStorage.getItem(key); if (saved && card.querySelector('[data-range="' + saved + '"]')) range = saved; } catch (e) {}
    function options(d) {
      var dark = root.getAttribute('data-bs-theme') === 'dark', daily = d.bucket >= 86400;
      var types = d.series.map(function (s) { return s.type; }), fmt = d.unit === 'bytes' ? fmtB : fmtN;
      return {
        chart: {type: kind === 'failed' || kind === 'dmarc' ? 'bar' : 'line', height: parseInt(box.style.minHeight, 10) || 260, stacked: kind === 'failed' || kind === 'dmarc', fontFamily: 'inherit',
                background: 'transparent', toolbar: {show: false}, zoom: {enabled: false}, animations: {enabled: false}, parentHeightOffset: 0},
        theme: {mode: dark ? 'dark' : 'light'},
        series: d.series.map(function (s) { return {name: s.name, type: s.type, data: d.x.map(function (t, i) { return [t, s.data[i]]; })}; }),
        colors: d.series.map(function (s) { return COLORS[s.key] || '#868e96'; }),
        stroke: {width: types.map(function (t) { return t === 'bar' ? 0 : 2; }), curve: 'smooth', dashArray: d.series.map(function (s) { return s.key === 'bnc' ? 4 : 0; })},
        fill: {type: types.map(function (t) { return t === 'area' ? 'gradient' : 'solid'; }), gradient: {shadeIntensity: 0, opacityFrom: .28, opacityTo: .02, stops: [0, 100]}},
        markers: {size: d.unit === 'bytes' ? 3 : 0, hover: {size: 4}},
        dataLabels: {enabled: false},
        plotOptions: {bar: {columnWidth: d.x.length > 60 ? '80%' : '55%', borderRadius: 2}},
        xaxis: {type: 'datetime', labels: {datetimeUTC: false, style: {colors: cssVar('--tblr-secondary')}}, axisBorder: {show: false}, axisTicks: {show: false},
                tooltip: {enabled: false}},
        yaxis: {min: d.unit === 'bytes' ? undefined : 0, forceNiceScale: true, labels: {formatter: function (v) { return fmt(Math.round(v)); }, style: {colors: cssVar('--tblr-secondary')}}},
        grid: {borderColor: cssVar('--tblr-border-color'), strokeDashArray: 4, padding: {left: 4, right: 8, top: -10}},
        legend: {show: false},
        tooltip: {shared: true, intersect: false, theme: dark ? 'dark' : 'light',
                  x: {format: daily ? 'ddd dd MMM yyyy' : (d.bucket > 3600 ? 'ddd dd MMM, HH:mm' : 'ddd dd MMM, HH:00')},
                  y: {formatter: function (v) { return v == null ? '' : fmt(v); }}}
      };
    }
    function totals(d) {
      tot.innerHTML = d.series.map(function (s, i) {
        var f = d.unit === 'bytes' ? fmtB : fmtN, chg = s.change == null ? '' : ' <span class="muted">(' + (s.change >= 0 ? '+' : '') + f(s.change) + ' in this period)</span>';
        return '<button type="button" class="ct" data-i="' + i + '"><i style="background:' + (COLORS[s.key] || '#868e96') + '"></i>' + s.name.replace(/[&<>]/g, '') + ' <b>' + f(s.total) + '</b>' + chg + '</button>';
      }).join('') + (d.note ? '<span class="note w-100">' + String(d.note).replace(/[&<>]/g, '') + '</span>' : '');
      Array.prototype.forEach.call(tot.querySelectorAll('.ct'), function (b) {
        b.addEventListener('click', function () { if (!chart) return; chart.toggleSeries(d.series[+b.dataset.i].name); b.classList.toggle('off'); });
      });
    }
    function draw(d) {
      last = d; box.innerHTML = '';
      if (chart) { chart.destroy(); chart = null; }
      chart = new ApexCharts(box, options(d)); chart.render(); totals(d);
    }
    function load(r) {
      range = r; var my = ++seq;
      Array.prototype.forEach.call(btns, function (b) { b.classList.toggle('on', b.dataset.range === r); b.setAttribute('aria-pressed', b.dataset.range === r ? 'true' : 'false'); });
      try { localStorage.setItem(key, r); } catch (e) {}
      card.classList.add('loading');
      fetch('api.php?a=series&c=' + encodeURIComponent(kind) + '&r=' + encodeURIComponent(r) + (card.dataset.u ? '&u=' + encodeURIComponent(card.dataset.u) : '') + (card.dataset.d ? '&d=' + encodeURIComponent(card.dataset.d) : ''), {credentials: 'same-origin'})
        .then(function (x) { if (!x.ok) throw new Error('HTTP ' + x.status); return x.json(); })
        .then(function (d) { if (my === seq) draw(d); })
        .catch(function (e) { if (my === seq) box.innerHTML = '<div class="chart-wait">Chart could not load (' + String(e.message).replace(/[<>&]/g, '') + '). Refresh the page to try again.</div>'; })
        .then(function () { card.classList.remove('loading'); });
    }
    Array.prototype.forEach.call(btns, function (b) { b.addEventListener('click', function () { if (b.dataset.range !== range || !last) load(b.dataset.range); }); });
    load(range);
    return {redraw: function () { if (last) draw(last); }};
  }
  if (window.ApexCharts) Array.prototype.forEach.call(document.querySelectorAll('[data-chart]'), function (c) { charts.push(setupChart(c)); });

  // global search
  var q = document.getElementById('gq'), res = document.getElementById('gres'), timer = null, items = [], idx = -1;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  // command palette (M-16): every sidebar page and a few actions match as you type, before the server search
  var ACTIONS = [['New domain', 'domain-admin.php'], ['Back up now', 'backup.php'], ['Add to a block list', 'lists.php'],
    ['Held spam (quarantine)', 'quarantine.php'], ['DNS and deliverability check', 'setup.php?s=dns'], ['Rotate a DKIM key', 'dkim.php']];
  function pages() {
    var seen = {}, out = [];
    Array.prototype.forEach.call(document.querySelectorAll('aside a[href]'), function (a) {
      var t = (a.textContent || '').replace(/\s+/g, ' ').trim(), href = a.getAttribute('href');
      if (t && href && href.charAt(0) !== '#' && !seen[href]) { seen[href] = 1; out.push([t, href]); }
    });
    ACTIONS.forEach(function (x) { out.push(x); });
    return out;
  }
  function pageHits(v) {
    v = v.toLowerCase();
    return pages().filter(function (p) { return p[0].toLowerCase().indexOf(v) >= 0; }).slice(0, 6);
  }
  function show(data) {
    var h = '', ph = pageHits(q.value.trim());
    if (ph.length) h += '<div class="rh">Go to</div>' + ph.map(function (p) { return '<a href="' + esc(p[1]) + '"><b>' + esc(p[0]) + '</b></a>'; }).join('');
    if (data.mailboxes && data.mailboxes.length) {
      h += '<div class="rh">Mailboxes</div>' + data.mailboxes.map(function (m) {
        return '<a href="mailbox.php?u=' + encodeURIComponent(m.u) + '"><span style="flex:1;min-width:0"><b>' + esc(m.u) + '</b><div class="note">' + esc(m.n || '') + '</div></span><span class="pill ' + esc(m.c) + '">' + esc(m.s) + '</span></a>';
      }).join('');
    }
    if (data.domains && data.domains.length) {
      h += '<div class="rh">Domains</div>' + data.domains.map(function (d) { return '<a href="domain.php?d=' + encodeURIComponent(d) + '"><b>' + esc(d) + '</b></a>'; }).join('');
    }
    h += '<div class="rh">Mail Log</div><a href="maillog.php?q=' + encodeURIComponent(q.value.trim()) + '&days=7"><span class="muted">Search mail for “' + esc(q.value.trim()) + '” →</span></a>';
    res.innerHTML = h; res.hidden = false; items = Array.prototype.slice.call(res.querySelectorAll('a')); idx = -1;
  }
  if (q) {
    q.addEventListener('input', function () {
      clearTimeout(timer);
      var v = q.value.trim();
      if (!v) { res.hidden = true; return; }
      if (v.length < 2) { show({}); return; }
      timer = setTimeout(function () {
        fetch('api.php?a=search&q=' + encodeURIComponent(v), {credentials: 'same-origin'})
          .then(function (r) { return r.ok ? r.json() : {}; }).then(show).catch(function () { show({}); });
      }, 150);
    });
    q.addEventListener('keydown', function (e) {
      if (res.hidden || !items.length) { if (e.key === 'Enter' && q.value.trim()) location.href = 'maillog.php?q=' + encodeURIComponent(q.value.trim()) + '&days=7'; return; }
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault(); idx = (idx + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
        items.forEach(function (a, i) { a.classList.toggle('sel', i === idx); });
      } else if (e.key === 'Enter') { e.preventDefault(); location.href = (items[idx >= 0 ? idx : 0]).href; }
      else if (e.key === 'Escape') { res.hidden = true; }
    });
    q.addEventListener('blur', function () { setTimeout(function () { res.hidden = true; }, 180); });
    document.addEventListener('keydown', function (e) {
      var tag = (document.activeElement && document.activeElement.tagName) || '';
      if (e.key === '/' && !/INPUT|TEXTAREA|SELECT/.test(tag)) { e.preventDefault(); q.focus(); }
      if ((e.ctrlKey || e.metaKey) && (e.key === 'k' || e.key === 'K')) { e.preventDefault(); q.focus(); q.select(); }
    });
  }

  // in-page confirmation for [data-confirm] (optionally [data-confirm-type] = word to type)
  var modal = document.getElementById('p2c'), pending = null;
  function closeModal() { modal.classList.remove('open'); modal.setAttribute('aria-hidden', 'true'); pending = null; }
  if (modal) {
    var ok = document.getElementById('p2c-ok'), ti = document.getElementById('p2c-type'), tw = document.getElementById('p2c-typewrap');
    document.addEventListener('click', function (e) {
      var el = e.target.closest('[data-confirm]');
      if (!el) { if (e.target.closest('[data-close]')) closeModal(); return; }
      if (el.dataset.confirmed === '1') { el.dataset.confirmed = ''; return; }
      e.preventDefault();
      pending = el;
      document.getElementById('p2c-m').textContent = el.dataset.confirm;
      var word = el.dataset.confirmType || '';
      tw.hidden = !word; ti.value = ''; document.getElementById('p2c-word').textContent = word;
      ok.disabled = !!word; ok.textContent = el.dataset.confirmLabel || 'Confirm';
      ok.classList.toggle('dfill', !!el.dataset.danger || !!word);
      modal.classList.add('open'); modal.setAttribute('aria-hidden', 'false');
      setTimeout(function () { (word ? ti : ok).focus(); }, 30);
    }, true);
    ti.addEventListener('input', function () { ok.disabled = ti.value.trim().toLowerCase() !== (pending && (pending.dataset.confirmType || '').toLowerCase()); });
    ok.addEventListener('click', function () {
      var el = pending; closeModal(); if (!el) return;
      if (el.tagName === 'A') { location.href = el.href; return; }
      var f = el.form || el.closest('form');
      if (f) {
        if (el.name) { var hid = document.createElement('input'); hid.type = 'hidden'; hid.name = el.name; hid.value = el.value; f.appendChild(hid); }
        f.submit();
      }
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && modal.classList.contains('open')) closeModal(); });
  }

  // fade out toasts
  Array.prototype.forEach.call(document.querySelectorAll('.toast-msg'), function (el) {
    setTimeout(function () { el.style.transition = 'opacity .4s'; el.style.opacity = '0'; setTimeout(function () { el.remove(); }, 450); }, 6000);
  });

  // clickable table rows
  document.addEventListener('click', function (e) {
    var tr = e.target.closest('tr[data-href]');
    if (tr && !e.target.closest('a,button,input,label,summary,details')) location.href = tr.dataset.href;
  });

  // password generator buttons
  Array.prototype.forEach.call(document.querySelectorAll('[data-genpw]'), function (b) {
    b.addEventListener('click', function () {
      // length and a symbol from the password policy (data-pwlen / data-pwsym on <body>), always all of a-z, A-Z, 2-9
      var n = Math.max(14, +(document.body.dataset.pwlen || 0)), sym = document.body.dataset.pwsym === '1';
      var a = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789', out, r = new Uint32Array(n + 1);
      do {
        crypto.getRandomValues(r); out = '';
        for (var i = 0; i < n; i++) out += a[r[i] % a.length];
        if (sym) { var k = 1 + r[n] % (n - 2); out = out.slice(0, k) + '-._!'[r[n] % 4] + out.slice(k + 1); }
      } while (!/[a-z]/.test(out) || !/[A-Z]/.test(out) || !/[2-9]/.test(out));
      var t = document.getElementById(b.dataset.genpw); t.value = out; t.type = 'text';
    });
  });
})();

// C-11 live mail-flow ribbon on the dashboard: polls api.php?a=flow every 20 s; new events slide in at the left
(function () {
  var box = document.getElementById('flowribbon'); if (!box) return;
  var track = document.getElementById('flowribbon-track'), state = document.getElementById('flowribbon-state');
  var seen = {}, first = true, LABEL = {in: 'received', out: 'sent', defer: 'retrying', bounce: 'bounced', refused: 'refused', dlp: 'data protection'};
  function ago(ts, now) { var d = Math.max(0, now - ts); return d < 60 ? 'just now' : d < 3600 ? Math.floor(d / 60) + ' min ago' : Math.floor(d / 3600) + ' h ago'; }
  function el(e, now) {
    var a = document.createElement(e.q ? 'a' : 'div');
    a.className = 'fr-ev ' + e.k + (first ? '' : ' new');
    if (e.q) a.href = 'trace.php?q=' + encodeURIComponent(e.q);
    var b = document.createElement('b'); b.textContent = (e.from || '<>') + ' → ' + (e.to || '');
    var s = document.createElement('span'); s.textContent = (e.s || '(no subject)');
    var t = document.createElement('span'); t.textContent = LABEL[e.k] + ' · ' + ago(e.ts, now); t.dataset.ts = e.ts;
    a.title = LABEL[e.k] + ': ' + b.textContent;
    a.appendChild(b); a.appendChild(s); a.appendChild(t); return a;
  }
  function poll() {
    fetch('api.php?a=flow', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.events) throw new Error('no data');
      var fresh = j.events.filter(function (e) { var k = e.ts + '|' + e.k + '|' + e.from + '|' + e.to; if (seen[k]) return false; seen[k] = 1; return true; });
      for (var i = fresh.length - 1; i >= 0; i--) track.insertBefore(el(fresh[i], j.now), track.firstChild);
      while (track.children.length > 40) track.removeChild(track.lastChild);
      [].forEach.call(track.querySelectorAll('span[data-ts]'), function (t) { t.textContent = t.textContent.split(' · ')[0] + ' · ' + ago(+t.dataset.ts, j.now); });
      state.textContent = track.children.length ? 'last 24 h · updates every 20 s' : 'no mail in the last 24 h';
      if (fresh.length && !first) track.scrollLeft = 0;
      first = false;
    }).catch(function () { state.textContent = 'could not load'; });
  }
  poll(); setInterval(function () { if (!document.hidden) poll(); }, 20000);
})();
