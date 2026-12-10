/* BankSim client behaviour. Progressive enhancement only: every form still works without JS,
   and the server re-validates and re-authorises everything. */
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  if (typeof HTMLDialogElement === 'function') document.documentElement.classList.add('has-dialog');
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  /* ---------- mobile sidebar ---------- */
  var toggle = $('#menu-toggle'), scrim = $('#scrim'), shell = $('#shell');
  function setNav(open) {
    if (!shell) return;
    shell.classList.toggle('nav-open', open);
    if (scrim) scrim.hidden = !open;
    if (toggle) toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
  }
  if (toggle) toggle.addEventListener('click', function () { setNav(!shell.classList.contains('nav-open')); });
  if (scrim) scrim.addEventListener('click', function () { setNav(false); });

  /* ---------- popovers (notifications, profile) ---------- */
  $$('[data-pop]').forEach(function (btn) {
    var panel = document.getElementById(btn.getAttribute('data-pop'));
    btn.addEventListener('click', function (e) {
      e.stopPropagation();
      var open = panel.hidden;
      $$('.pop-panel').forEach(function (p) { p.hidden = true; });
      $$('[data-pop]').forEach(function (b) { b.setAttribute('aria-expanded', 'false'); });
      panel.hidden = !open;
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  });
  document.addEventListener('click', function (e) {
    if (!e.target.closest('.pop')) $$('.pop-panel').forEach(function (p) { p.hidden = true; });
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { $$('.pop-panel').forEach(function (p) { p.hidden = true; }); setNav(false); }
  });

  /* ---------- validation + loading state ---------- */
  $$('form').forEach(function (form) {
    form.addEventListener('submit', function (ev) {
      if (form.classList.contains('needs-validation')) {
        $$('[data-match]', form).forEach(function (el) {
          var other = $(el.getAttribute('data-match'), form);
          el.setCustomValidity(other && other.value !== el.value ? 'Values do not match' : '');
        });
        $$('[data-amount]', form).forEach(function (el) {
          var v = el.value.replace(/,/g, '');
          el.setCustomValidity(/^\d{1,13}(\.\d{1,2})?$/.test(v) && Number(v) > 0 ? '' : 'Enter a positive amount with up to 2 decimals');
        });
        if (!form.checkValidity()) { ev.preventDefault(); ev.stopPropagation(); form.classList.add('was-validated'); return; }
        form.classList.add('was-validated');
      }
      var btn = ev.submitter || $('button[type="submit"]', form);
      if (btn && btn.querySelector('.spin')) {
        // keep the clicked button's name/value in the request, then show progress
        if (btn.name) { var h = document.createElement('input'); h.type = 'hidden'; h.name = btn.name; h.value = btn.value; form.appendChild(h); }
        btn.classList.add('is-loading');
        setTimeout(function () { btn.disabled = true; }, 0);
      }
    });
  });

  /* ---------- dialogs ---------- */
  function makeDialog(opts) {
    var d = document.createElement('dialog');
    d.className = 'modal-x';
    d.setAttribute('aria-labelledby', 'mx-title');
    d.innerHTML = '<form method="dialog"><div class="mx-head"><span class="mx-ico"></span><h2 id="mx-title"></h2></div>' +
      '<div class="mx-body"></div><div class="mx-foot"><button class="btn btn-secondary" value="cancel">Cancel</button>' +
      '<button class="btn" value="ok" data-ok></button></div></form>';
    document.body.appendChild(d);
    $('.mx-ico', d).className = 'mx-ico ' + (opts.tone || '');
    $('.mx-ico', d).innerHTML = opts.icon || '';
    $('h2', d).textContent = opts.title;
    var body = $('.mx-body', d);
    if (opts.node) body.appendChild(opts.node); else body.textContent = opts.text || '';
    var ok = $('[data-ok]', d);
    ok.textContent = opts.okLabel || 'Confirm';
    ok.className = 'btn ' + (opts.okClass || 'btn-primary');
    d.addEventListener('close', function () {
      var val = d.returnValue;
      setTimeout(function () { d.remove(); }, 0);
      if (val === 'ok' && opts.onOk) opts.onOk(d);
    });
    if (opts.validate) ok.addEventListener('click', function (e) { if (!opts.validate(d)) e.preventDefault(); });
    d.showModal();
    var focus = $('textarea, input', body) || ok;
    focus.focus();
    return d;
  }
  var icoAlert = '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3 2 20h20z"/><path d="M12 10v4"/><path d="M12 17h0"/></svg>';
  var icoCheck = '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>';
  var icoX = '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="m9 9 6 6M15 9l-6 6"/></svg>';

  // Generic confirmation for important actions.
  $$('[data-confirm]').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      if (btn.dataset.confirmed === '1') return;
      if (btn.form && btn.form.classList.contains('needs-validation') && !btn.form.checkValidity()) return; // show field errors first
      e.preventDefault();
      if (typeof HTMLDialogElement !== 'function') { if (window.confirm(btn.getAttribute('data-confirm'))) { btn.dataset.confirmed = '1'; btn.click(); } return; }
      var danger = btn.className.indexOf('danger') !== -1, node = null;
      if (btn.hasAttribute('data-confirm-amount') && btn.form) {
        // Echo what will be submitted so the person confirms the actual figures.
        var amt = $('[name="amount"]', btn.form), acct = $('select[name="account"]', btn.form);
        node = document.createElement('div');
        var sum = document.createElement('div'); sum.className = 'confirm-sum';
        var lab = document.createElement('div'); lab.className = 'small'; lab.textContent = acct ? 'Account ' + acct.options[acct.selectedIndex].text.split(' ')[0] : '';
        var big = document.createElement('div'); big.className = 'confirm-amount fig'; big.textContent = money(amt.value.replace(/,/g, ''));
        sum.appendChild(lab); sum.appendChild(big);
        var p = document.createElement('p'); p.className = 'mb-0'; p.textContent = btn.getAttribute('data-confirm');
        node.appendChild(sum); node.appendChild(p);
      }
      makeDialog({
        title: btn.getAttribute('data-confirm-title') || 'Please confirm',
        node: node,
        text: btn.getAttribute('data-confirm'),
        icon: icoAlert, tone: danger ? 'bad' : '',
        okLabel: btn.getAttribute('data-confirm-ok') || btn.textContent.trim(),
        okClass: danger ? 'btn-danger' : 'btn-primary',
        onOk: function () { btn.dataset.confirmed = '1'; if (btn.form && btn.form.requestSubmit) btn.form.requestSubmit(btn); else btn.click(); }
      });
    });
  });

  // Approval center: show the full transaction before approving or rejecting.
  $$('[data-approval]').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      if (typeof HTMLDialogElement !== 'function') return; // falls back to direct submit
      e.preventDefault();
      var form = btn.form, card = btn.closest('.review');
      var reject = btn.getAttribute('data-approval') === 'reject';
      var node = document.createElement('div');
      var tpl = $('template.review-detail', card);
      if (tpl) node.appendChild(tpl.content.cloneNode(true));
      var lbl = document.createElement('label');
      lbl.className = 'form-label mt-3'; lbl.htmlFor = 'mx-remarks';
      lbl.textContent = reject ? 'Reason for rejection (sent to the customer)' : 'Remarks (optional)';
      var ta = document.createElement('textarea');
      ta.className = 'form-control'; ta.id = 'mx-remarks'; ta.rows = 3; ta.maxLength = 255;
      ta.value = ($('input[name="remarks"]', form) || {}).value || '';
      var err = document.createElement('div'); err.className = 'invalid-feedback'; err.textContent = 'A rejection reason is required.';
      node.appendChild(lbl); node.appendChild(ta); node.appendChild(err);
      makeDialog({
        title: reject ? 'Reject this transaction?' : 'Approve and process?',
        node: node, icon: reject ? icoX : icoCheck, tone: reject ? 'bad' : 'ok',
        okLabel: reject ? 'Reject transaction' : 'Approve and process',
        okClass: reject ? 'btn-danger' : 'btn-success',
        validate: function () {
          var okv = !reject || ta.value.trim() !== '';
          ta.classList.toggle('is-invalid', !okv); err.style.display = okv ? 'none' : 'block';
          return okv;
        },
        onOk: function () {
          $('input[name="remarks"]', form).value = ta.value.trim();
          btn.dataset.confirmed = '1';
          form.requestSubmit ? form.requestSubmit(btn) : btn.click();
        }
      });
    });
  });

  /* ---------- show / hide password ---------- */
  $$('[data-reveal]').forEach(function (b) {
    var input = document.getElementById(b.getAttribute('data-reveal'));
    b.addEventListener('click', function () {
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      b.setAttribute('aria-pressed', show ? 'true' : 'false');
      b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      $$('.when-hidden', b).forEach(function (s) { s.hidden = show; });
      $$('.when-shown', b).forEach(function (s) { s.hidden = !show; });
    });
  });

  /* ---------- OTP countdown ---------- */
  $$('[data-expires-in]').forEach(function (el) {
    var left = parseInt(el.getAttribute('data-expires-in'), 10);
    var out = $('.t', el);
    function tick() {
      if (left <= 0) { el.classList.add('expired'); out.textContent = 'Code expired. Generate a new code below.'; return; }
      var m = Math.floor(left / 60), s = left % 60;
      out.textContent = 'Code expires in ' + m + ':' + (s < 10 ? '0' : '') + s;
      left--; setTimeout(tick, 1000);
    }
    tick();
  });

  /* ---------- print ---------- */
  $$('[data-print]').forEach(function (el) { el.addEventListener('click', function () { window.print(); }); });

  /* ---------- legend swatches (colors come from data, set via CSSOM for CSP) ---------- */
  $$('.legend-sw').forEach(function (s) { s.style.background = s.getAttribute('data-color'); });

  /* ---------- charts: line, bar, donut with tooltips ---------- */
  function money(v) { return 'PHP ' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function compact(v) {
    var a = Math.abs(v);
    if (a >= 1e6) return (v / 1e6).toFixed(a >= 1e7 ? 0 : 1) + 'M';
    if (a >= 1e3) return (v / 1e3).toFixed(a >= 1e4 ? 0 : 1) + 'k';
    return Number.isInteger(v) ? String(v) : v.toFixed(a < 10 ? 2 : 0);
  }
  function niceMax(v) {
    if (v <= 0) return 1;
    var p = Math.pow(10, Math.floor(Math.log10(v))), n = v / p;
    return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 2.5 ? 2.5 : n <= 5 ? 5 : 10) * p;
  }
  function setup(canvas) {
    var r = window.devicePixelRatio || 1, w = canvas.clientWidth, h = canvas.clientHeight;
    canvas.width = w * r; canvas.height = h * r;
    var ctx = canvas.getContext('2d'); ctx.setTransform(r, 0, 0, r, 0, 0); ctx.clearRect(0, 0, w, h);
    ctx.font = '11px "Segoe UI Variable Text","Segoe UI",system-ui,sans-serif';
    return { ctx: ctx, w: w, h: h };
  }
  var GRID = 'rgba(178,181,202,.10)', AXIS = '#646BA2';

  function drawXY(canvas, d, hover) {
    var s = setup(canvas), ctx = s.ctx;
    var pad = { l: 48, r: 12, t: 12, b: 26 }, pw = s.w - pad.l - pad.r, ph = s.h - pad.t - pad.b;
    var n = d.labels.length, max = 0, min = 0;
    d.series.forEach(function (se) { se.values.forEach(function (v) { v = Number(v); if (v > max) max = v; if (v < min) min = v; }); });
    if (max === 0 && min === 0) max = d.unit === 'count' ? 4 : 1000; // empty series: keep a readable axis
    max = niceMax(max); min = min < 0 ? -niceMax(-min) : 0;
    var y = function (v) { return pad.t + ph - (ph * (Number(v) - min) / (max - min)); };
    ctx.strokeStyle = GRID; ctx.fillStyle = AXIS; ctx.lineWidth = 1; ctx.textAlign = 'right';
    for (var g = 0; g <= 4; g++) {
      var val = min + (max - min) * g / 4, yy = Math.round(y(val)) + .5;
      ctx.beginPath(); ctx.moveTo(pad.l, yy); ctx.lineTo(s.w - pad.r, yy); ctx.stroke();
      ctx.fillText(compact(val), pad.l - 8, yy + 4);
    }
    var every = Math.max(1, Math.ceil(n / 8)), step = pw / n;
    ctx.textAlign = 'center';
    d.labels.forEach(function (l, i) {
      var tick = i === n - 1 || (i % every === 0 && n - 1 - i >= every * 0.75);
      if (tick) ctx.fillText(l, pad.l + step * i + step / 2, s.h - 8);
    });
    if (hover != null) { ctx.fillStyle = 'rgba(124,134,255,.08)'; ctx.fillRect(pad.l + step * hover, pad.t, step, ph); }
    if (d.type === 'bar') {
      var k = d.series.length, bw = Math.max(2, Math.min(18, (step - 6) / k));
      d.series.forEach(function (se, si) {
        ctx.fillStyle = se.color;
        se.values.forEach(function (v, i) {
          var x = pad.l + step * i + (step - bw * k) / 2 + si * bw, top = y(Math.max(0, v)), base = y(0);
          var bh = Math.max(Number(v) > 0 ? 1 : 0, base - top);
          ctx.beginPath();
          if (ctx.roundRect) ctx.roundRect(x, base - bh, bw - 2, bh, [3, 3, 0, 0]); else ctx.rect(x, base - bh, bw - 2, bh);
          ctx.fill();
        });
      });
    } else {
      d.series.forEach(function (se, si) {
        var pts = se.values.map(function (v, i) { return [pad.l + step * i + step / 2, y(v)]; });
        if (si === 0) {
          var grad = ctx.createLinearGradient(0, pad.t, 0, pad.t + ph);
          grad.addColorStop(0, 'rgba(13,23,231,.38)'); grad.addColorStop(1, 'rgba(13,23,231,0)');
          ctx.beginPath(); ctx.moveTo(pts[0][0], y(Math.max(min, 0)));
          pts.forEach(function (p) { ctx.lineTo(p[0], p[1]); });
          ctx.lineTo(pts[pts.length - 1][0], y(Math.max(min, 0))); ctx.closePath(); ctx.fillStyle = grad; ctx.fill();
        }
        ctx.beginPath(); ctx.lineWidth = 2; ctx.strokeStyle = se.color; ctx.lineJoin = 'round';
        pts.forEach(function (p, i) { if (i) ctx.lineTo(p[0], p[1]); else ctx.moveTo(p[0], p[1]); });
        ctx.stroke();
        if (hover != null) {
          ctx.beginPath(); ctx.fillStyle = se.color; ctx.arc(pts[hover][0], pts[hover][1], 4, 0, Math.PI * 2); ctx.fill();
          ctx.strokeStyle = '#050610'; ctx.lineWidth = 2; ctx.stroke();
        }
      });
    }
    return { index: function (mx) { var i = Math.floor((mx - pad.l) / step); return i >= 0 && i < n ? i : null; }, step: step, pad: pad };
  }

  function drawDonut(canvas, d, hover) {
    var s = setup(canvas), ctx = s.ctx, cx = s.w / 2, cy = s.h / 2, R = Math.min(s.w, s.h) / 2 - 4, r = R * .64;
    var total = d.items.reduce(function (a, it) { return a + Number(it.value); }, 0);
    var arcs = [], a0 = -Math.PI / 2;
    if (total <= 0) {
      ctx.beginPath(); ctx.arc(cx, cy, R, 0, Math.PI * 2); ctx.arc(cx, cy, r, 0, Math.PI * 2, true); ctx.fillStyle = GRID; ctx.fill();
    }
    d.items.forEach(function (it, i) {
      var a1 = a0 + (total ? Number(it.value) / total : 0) * Math.PI * 2;
      if (a1 > a0) {
        ctx.beginPath(); ctx.arc(cx, cy, hover === i ? R + 3 : R, a0 + .015, a1 - .015); ctx.arc(cx, cy, r, a1 - .015, a0 + .015, true); ctx.closePath();
        ctx.fillStyle = it.color; ctx.fill();
      }
      arcs.push([a0, a1]); a0 = a1;
    });
    ctx.fillStyle = '#fff'; ctx.textAlign = 'center'; ctx.font = '600 20px Bahnschrift,"Segoe UI",sans-serif';
    ctx.fillText(d.unit === 'money' ? compact(total) : String(total), cx, cy + 4);
    ctx.font = '11px "Segoe UI",sans-serif'; ctx.fillStyle = AXIS; ctx.fillText(d.centerLabel || 'total', cx, cy + 20);
    return {
      hit: function (mx, my) {
        var dx = mx - cx, dy = my - cy, dist = Math.sqrt(dx * dx + dy * dy);
        if (dist < r || dist > R + 4) return null;
        var ang = Math.atan2(dy, dx); if (ang < -Math.PI / 2) ang += Math.PI * 2;
        for (var i = 0; i < arcs.length; i++) if (ang >= arcs[i][0] && ang < arcs[i][1]) return i;
        return null;
      }
    };
  }

  $$('canvas[data-chart]').forEach(function (canvas) {
    var src = document.getElementById(canvas.getAttribute('data-chart'));
    if (!src) return;
    var d; try { d = JSON.parse(src.textContent); } catch (e) { return; }
    var tip = canvas.parentNode.querySelector('.chart-tip');
    var geo, hover = null;
    function render() { geo = d.type === 'donut' ? drawDonut(canvas, d, hover) : drawXY(canvas, d, hover); }
    function fmt(v) { return d.unit === 'count' ? String(v) : money(v); }
    canvas.addEventListener('mousemove', function (e) {
      var b = canvas.getBoundingClientRect(), mx = e.clientX - b.left, my = e.clientY - b.top, i;
      if (d.type === 'donut') {
        i = geo.hit(mx, my);
        if (i !== hover) { hover = i; render(); }
        if (i == null) { tip.hidden = true; return; }
        tip.innerHTML = ''; var row = document.createElement('div'); row.className = 'r';
        row.textContent = d.items[i].name + ': ' + fmt(d.items[i].value); tip.appendChild(row);
      } else {
        i = geo.index(mx);
        if (i !== hover) { hover = i; render(); }
        if (i == null) { tip.hidden = true; return; }
        tip.innerHTML = ''; var head = document.createElement('div'); head.textContent = d.labels[i]; head.style.fontWeight = '600'; tip.appendChild(head);
        d.series.forEach(function (se) {
          var row = document.createElement('div'); row.className = 'r';
          var sw = document.createElement('span'); sw.className = 'sw'; sw.style.cssText = 'width:8px;height:8px;border-radius:2px;display:inline-block;background:' + se.color;
          row.appendChild(sw); row.appendChild(document.createTextNode(se.name + ': ' + fmt(se.values[i]))); tip.appendChild(row);
        });
      }
      tip.hidden = false;
      var tx = Math.min(mx + 14, canvas.clientWidth - tip.offsetWidth - 4), ty = Math.max(4, my - tip.offsetHeight - 10);
      tip.style.left = Math.max(4, tx) + 'px'; tip.style.top = ty + 'px';
    });
    canvas.addEventListener('mouseleave', function () { hover = null; tip.hidden = true; render(); });
    render();
    var t; window.addEventListener('resize', function () { clearTimeout(t); t = setTimeout(render, 120); });
  });
})();
