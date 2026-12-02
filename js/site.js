/* The Santana Team: site behaviour and motion. Works without the motion libraries; enhances when they load. */
(function () {
  'use strict';
  var $ = function (s, c) { return (c || document).querySelector(s); };
  var $$ = function (s, c) { return Array.prototype.slice.call((c || document).querySelectorAll(s)); };
  var rm = matchMedia('(prefers-reduced-motion: reduce)').matches;
  var home = document.body.classList.contains('home');
  document.documentElement.classList.add('js');

  /* ---------- menu ---------- */
  var mm = $('#mmenu'), bg = $('#burger');
  function menu(open) { if (!mm) return; mm.classList.toggle('open', open); mm.setAttribute('aria-hidden', String(!open)); if (bg) bg.setAttribute('aria-expanded', String(open)); document.documentElement.style.overflow = open ? 'hidden' : ''; }
  if (bg) bg.addEventListener('click', function () { menu(true); });
  if ($('#mx')) $('#mx').addEventListener('click', function () { menu(false); });
  if (mm) mm.addEventListener('click', function (e) { if (e.target.closest('a')) menu(false); });
  addEventListener('keydown', function (e) { if (e.key === 'Escape') menu(false); });

  /* ---------- nav state ---------- */
  var nav = $('#top-nav'), lastY = 0;
  function navState() { var y = scrollY; if (!nav) return; nav.classList.toggle('scrolled', y > 30); nav.classList.toggle('hide', y > lastY && y > 600 && !(mm && mm.classList.contains('open'))); lastY = y; }
  addEventListener('scroll', navState, { passive: true }); navState();

  /* ---------- forms -> PHP backend ---------- */
  $$('form[data-form]').forEach(function (f) {
    var ts = $('[name=ts]', f); if (ts) ts.value = Date.now();
    f.addEventListener('submit', function (e) {
      e.preventDefault();
      var ok = $('.ok', f), btn = $('button[type=submit]', f), es = document.documentElement.lang === 'es';
      var data = new FormData(f); data.append('page', location.pathname.split('/').pop() || 'index.html');
      var label = btn.innerHTML; btn.disabled = true; btn.textContent = es ? 'Enviando…' : 'Sending…';
      var done = function (res) {
        btn.disabled = false; btn.innerHTML = label;
        if (res && res.ok) { ok.textContent = es ? '¡Gracias! Le responderemos dentro de un día hábil.' : 'Thank you. We will reply within one business day.'; f.reset(); if (ts) ts.value = Date.now(); }
        else if (res && res.error) ok.textContent = res.error;
        else ok.textContent = es ? 'Su mensaje no pudo enviarse en este momento. Por favor llame al (626) 274-6590 o escriba a stusantana@gmail.com.' : 'Your message could not be sent right now. Please call (626) 274-6590 or email stusantana@gmail.com.';
        ok.classList.add('show');
      };
      fetch(f.getAttribute('action'), { method: 'POST', body: data, headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(done).catch(function () { done(null); });
    });
  });
  // contact tabs (selling / buying / investing)
  $$('.tabs2').forEach(function (tb) {
    var f = tb.closest('form'), btns = $$('button', tb);
    btns.forEach(function (b) { b.addEventListener('click', function () {
      btns.forEach(function (x) { x.classList.toggle('on', x === b); });
      $('[name=request_type]', f).value = b.dataset.kind; var ml = $('#c-ml'); if (ml) ml.textContent = b.dataset.msg;
    }); });
  });

  /* ---------- listings: load the CRMLS frame on click, or when scrolled into view by a real visitor ---------- */
  var idxs = $$('.idx[data-src]'), engaged = false;
  function loadIdx(el) {
    if (el.classList.contains('loaded')) return;
    var f = document.createElement('iframe'); f.src = el.dataset.src; f.title = el.dataset.title; f.loading = 'lazy'; f.referrerPolicy = 'no-referrer-when-downgrade';
    el.insertBefore(f, el.firstChild); el.classList.add('loaded');
  }
  idxs.forEach(function (el) { $('.idx-load', el).addEventListener('click', function () { loadIdx(el); }); });
  if (idxs.length && 'IntersectionObserver' in window) {
    var seen = [];
    var io = new IntersectionObserver(function (es) { es.forEach(function (e) { if (e.isIntersecting) { if (engaged) loadIdx(e.target); else seen.push(e.target); } }); }, { rootMargin: '200px' });
    idxs.forEach(function (el) { io.observe(el); });
    var engage = function () { if (engaged) return; engaged = true; seen.forEach(function (el) { if (el.getBoundingClientRect().top < innerHeight + 200) loadIdx(el); }); ['scroll', 'pointerdown', 'keydown', 'touchstart', 'wheel'].forEach(function (t) { removeEventListener(t, engage); }); };
    ['scroll', 'pointerdown', 'keydown', 'touchstart', 'wheel'].forEach(function (t) { addEventListener(t, engage, { passive: true }); });
  }
  // switching listings tabs shows that tab's frame
  $$('.tabs [role=tab]').forEach(function (t) { t.addEventListener('click', function () { var el = $('#' + t.dataset.tab + ' .idx'); if (el) loadIdx(el); }); });

  /* ---------- listings tabs ---------- */
  var tabs = $$('.tabs [role=tab]');
  function showTab(id) { tabs.forEach(function (t) { var on = t.dataset.tab === id; t.setAttribute('aria-selected', on); document.getElementById(t.dataset.tab).hidden = !on; }); }
  tabs.forEach(function (t) { t.addEventListener('click', function () { showTab(t.dataset.tab); try { history.replaceState(null, '', '#' + t.dataset.tab); } catch (_) {} }); });
  if (tabs.length && location.hash === '#search') showTab('search');

  /* ---------- service-area map ---------- */
  var m = $('#map3d');
  if (m) {
    var p = $('.plane', m), tip = $('.maptip', m);
    if (!rm) m.addEventListener('mousemove', function (e) { var r = m.getBoundingClientRect(), x = (e.clientX - r.left) / r.width - 0.5, y = (e.clientY - r.top) / r.height - 0.5; p.style.transform = 'rotateX(' + (34 - y * 12) + 'deg) rotateZ(' + (-8 + x * 8) + 'deg)'; });
    m.addEventListener('mouseleave', function () { p.style.transform = ''; tip.classList.remove('on'); });
    $$('.pin', m).forEach(function (a) {
      var show = function () { var r = m.getBoundingClientRect(), c = $('circle', a).getBoundingClientRect(), d = +a.dataset.d;
        tip.textContent = a.dataset.n + (d < 2 ? ' · our office' : ' · about ' + d + ' miles from our office');
        tip.style.left = Math.min(c.left - r.left + 14, r.width - 240) + 'px'; tip.style.top = (c.top - r.top - 44) + 'px'; tip.classList.add('on'); };
      a.addEventListener('mouseenter', show); a.addEventListener('focus', show); a.addEventListener('blur', function () { tip.classList.remove('on'); });
    });
  }

  /* ---------- topographic lines on area cards ---------- */
  $$('.area-card.more').forEach(function (a, idx) {
    var ns = 'http://www.w3.org/2000/svg', s = document.createElementNS(ns, 'svg'); s.setAttribute('class', 'topo'); s.setAttribute('viewBox', '0 0 400 500'); s.setAttribute('preserveAspectRatio', 'xMidYMid slice'); s.setAttribute('aria-hidden', 'true');
    var cx = 120 + ((idx * 97) % 180), cy = 160 + ((idx * 61) % 200), stroke = '#ffffff';
    for (var r = 1; r < 16; r++) { var d = ''; for (var k = 0; k <= 64; k++) { var th = k / 64 * Math.PI * 2, rr = r * 22 + Math.sin(th * 3 + idx + r * 0.3) * 8 + Math.cos(th * 5 - idx) * 5; d += (k ? 'L' : 'M') + (cx + Math.cos(th) * rr).toFixed(1) + ' ' + (cy + Math.sin(th) * rr * 1.1).toFixed(1); }
      var path = document.createElementNS(ns, 'path'); path.setAttribute('d', d + 'Z'); path.setAttribute('fill', 'none'); path.setAttribute('stroke', stroke); path.setAttribute('stroke-width', '.7'); s.appendChild(path); }
    a.insertBefore(s, a.firstChild);
  });

  /* ---------- mortgage calculator ---------- */
  var price = $('#price');
  if (price) {
    var fmt = function (n) { return '$' + Math.round(n).toLocaleString('en-US'); };
    var calc = function () {
      var pr = +price.value, dn = +$('#down').value, rt = +$('#rate').value, tm = +$('#term').value;
      $$('input[type=range]').forEach(function (r) { r.style.setProperty('--p', ((r.value - r.min) / (r.max - r.min) * 100) + '%'); });
      $('#vPrice').textContent = fmt(pr); $('#vDown').textContent = dn + '% · ' + fmt(pr * dn / 100); $('#vRate').textContent = rt.toFixed(2) + '%'; $('#vTerm').textContent = tm + ' years';
      var Ln = pr * (1 - dn / 100), r = rt / 100 / 12, n = tm * 12, pi = r ? Ln * r / (1 - Math.pow(1 + r, -n)) : Ln / n, tax = pr * 0.012 / 12, ins = 150, tot = pi + tax + ins;
      $('#sPI').style.flexGrow = pi; $('#sTax').style.flexGrow = tax; $('#sIns').style.flexGrow = ins;
      $('#lPI').textContent = fmt(pi); $('#lTax').textContent = fmt(tax); $('#lIns').textContent = fmt(ins);
      var el = $('#monthly'), from = +(el.dataset.v || 0); el.dataset.v = tot;
      var t0 = performance.now(); (function anim(t) { var k = rm ? 1 : Math.min(1, ((t || t0) - t0) / 600), v = from + (tot - from) * (1 - Math.pow(1 - k, 3)); el.innerHTML = fmt(v) + '<sub> /MO</sub>'; if (k < 1) requestAnimationFrame(anim); })(t0);
    };
    $$('#calculator input[type=range]').forEach(function (r) { r.addEventListener('input', calc); }); calc();
  }

  /* ---------- reviews carousel ---------- */
  var qs = $$('.qt');
  if (qs.length) {
    var qi = 0, qt;
    var showQ = function (i) {
      qi = (i + qs.length) % qs.length; qs.forEach(function (q, k) { q.classList.toggle('on', k === qi); });
      $('#qnum').textContent = '0' + (qi + 1) + ' / 0' + qs.length;
      var b = $('#qbar'); b.style.transition = 'none'; b.style.transform = 'scaleX(0)';
      requestAnimationFrame(function () { requestAnimationFrame(function () { b.style.transition = 'transform 7s linear'; b.style.transform = 'scaleX(1)'; }); });
      clearTimeout(qt); if (!rm) qt = setTimeout(function () { showQ(qi + 1); }, 7000);
    };
    $('#qn').addEventListener('click', function () { showQ(qi + 1); }); $('#qp').addEventListener('click', function () { showQ(qi - 1); }); showQ(0);
  }

  /* ---------- FAQ accordion ---------- */
  $$('.fi').forEach(function (it) {
    var a = $('.fa', it), q = $('.fq', it);
    q.addEventListener('click', function () {
      var open = it.classList.contains('open');
      $$('.fi.open').forEach(function (x) { x.classList.remove('open'); $('.fa', x).style.height = '0px'; $('.fq', x).setAttribute('aria-expanded', 'false'); });
      if (!open) { it.classList.add('open'); a.style.height = a.scrollHeight + 'px'; q.setAttribute('aria-expanded', 'true'); }
    });
  });

  /* ---------- motion, part 1: light reveals with IntersectionObserver (no library needed) ---------- */
  var stepEls = $$('.step'), bars = $$('#pbar b'), cur = -1;
  function steps(p) {
    if (!stepEls.length) return;
    var n = stepEls.length, i = Math.min(n - 1, Math.floor(p * n));
    bars.forEach(function (b, k) { b.style.transform = 'scaleX(' + Math.max(0, Math.min(1, p * n - k)) + ')'; });
    if (i !== cur) { cur = i; stepEls.forEach(function (s, k) { s.classList.toggle('on', k === i); }); $('#pnum').textContent = '0' + (i + 1); }
  }
  var idle = window.requestIdleCallback || function (f) { return setTimeout(f, 120); };
  function reveals() {
    if (rm || !('IntersectionObserver' in window)) { $$('[data-count]').forEach(function (n) { n.textContent = n.dataset.count; }); return; }
    var below = function (el) { return el.getBoundingClientRect().top > innerHeight * 0.92; };
    var io = new IntersectionObserver(function (es) { es.forEach(function (e) { if (!e.isIntersecting) return; var el = e.target; io.unobserve(el); el.classList.add('in');
      if (el.dataset.count) countUp(el); }); }, { rootMargin: '0px 0px -8% 0px' });
    // headings: split into words shortly before they scroll into view, then slide the words up
    var prep = new IntersectionObserver(function (es) { es.forEach(function (e) { if (!e.isIntersecting) return; prep.unobserve(e.target); splitWords(e.target); io.observe(e.target); }); }, { rootMargin: '0px 0px 40% 0px' });
    $$('h2.split, .cta h2, .shead + h2, section > .wrap > h2, .tm-head h2').forEach(function (h) {
      if (h.closest('.form') || h.dataset.split || !below(h)) return; h.dataset.split = '1'; h.classList.add('wsplit'); prep.observe(h);
    });
    function splitWords(h) {
      var k = 0, walk = function (n) { Array.prototype.slice.call(n.childNodes).forEach(function (c) {
        if (c.nodeType === 3) { var f = document.createDocumentFragment(); c.textContent.split(/(\s+)/).forEach(function (w) { if (!w) return; if (/^\s+$/.test(w)) { f.appendChild(document.createTextNode(w)); return; }
          var o = document.createElement('span'); o.className = 'lm'; var i = document.createElement('span'); i.textContent = w; i.style.setProperty('--d', (k++ * 0.045) + 's'); o.appendChild(i); f.appendChild(o); }); c.parentNode.replaceChild(f, c); }
        else if (c.nodeType === 1 && c.tagName !== 'BR') walk(c); }); };
      walk(h);
    }
    // blocks: fade up, staggered within their group
    $$('.svc-row, .svc, .ledger .sale, .areas a, .reviews figure, .fi, .faq details, ol.steps li, .rgroup, .facts2 .fact, .cl, .ticks li, .calc, .form, .idx, .map3d, .lux, .stats > div, .sig, .about2 .lead, .tst .qwrap, .qnav, .lead-agent .la-body > *, .tm, .agent-chip').forEach(function (el) {
      if (!below(el)) return; var i = Array.prototype.indexOf.call(el.parentNode.children, el) % 6;
      el.style.setProperty('--d', (i * 0.07) + 's'); el.classList.add('rv'); io.observe(el); });
    $$('div.split > img, .portrait, .la-frame').forEach(function (el) { if (!below(el)) return; el.classList.add('clip'); io.observe(el); });
    $$('[data-count]').forEach(function (n) { if (below(n)) io.observe(n); });
  }
  function countUp(n) { var to = parseFloat(n.dataset.count), dec = +n.dataset.dec || 0, t0 = performance.now();
    var step = function (t) { var k = Math.min(1, (t - t0) / 1700), v = to * (1 - Math.pow(1 - k, 3)); n.textContent = v.toFixed(dec); if (k < 1) requestAnimationFrame(step); };
    n.textContent = (0).toFixed(dec); requestAnimationFrame(step); }

  /* ---------- motion, part 2: scroll-linked scenes on native scrolling ----------
     One passive scroll listener feeds one requestAnimationFrame. Element positions are measured up front
     (and again only when the page size changes), so scrolling never forces layout and nothing is inserted
     into the page mid-scroll. The areas strip reserves its full height before the visitor starts scrolling. */
  function motion() {
    var hero = $('#hero'), pr = $('#process'), ar = $('#areas'), tr = $('#atrack'), h3w = $('.h3d .wrap'), heroImg = $('.hero .ph img'),
        port = $('#portrait img'), cta = $('.cta'), fbig = $('.fbig'), foot = $('footer.site');
    var M = {}, vh = innerHeight, strip = false, ticking = false;
    var clamp = function (v) { return v < 0 ? 0 : v > 1 ? 1 : v; };
    var top = function (el) { return el.getBoundingClientRect().top + scrollY; };
    function measure() {
      vh = innerHeight;
      if (tr) {
        // the strip slides sideways as the visitor scrolls down, on every screen; only very short screens or reduced motion get a plain row
        var want = !rm && vh >= 480;
        ar.classList.toggle('static-x', !want);
        if (want) { tr.style.transform = 'translate3d(0,0,0)'; M.dist = Math.max(0, tr.scrollWidth - innerWidth); ar.style.height = (vh + M.dist) + 'px'; }
        else { ar.style.height = ''; tr.style.transform = ''; M.dist = 0; }
        strip = want; M.ar = top(ar);
      }
      if (hero) { M.hT = top(hero); M.hH = hero.offsetHeight; }
      if (pr) { M.pT = top(pr); M.pH = pr.offsetHeight; }
      if (port) { var f = port.parentNode; M.oT = top(f); M.oH = f.offsetHeight; }
      if (cta) { M.cT = top(cta); M.cH = cta.offsetHeight; }
      if (foot) M.fT = top(foot);
      M.max = document.documentElement.scrollHeight - vh;
    }
    function frame() {
      ticking = false;
      var y = scrollY, S = window.__scene3d || (window.__scene3d = {});
      if (hero) {
        var hp = clamp((y - M.hT) / M.hH); S.heroP = hp;
        if (h3w) { h3w.style.transform = hp ? 'translate3d(0,' + (-120 * hp).toFixed(1) + 'px,0)' : ''; h3w.style.opacity = hp ? (1 - hp).toFixed(3) : ''; }
        if (heroImg) heroImg.style.transform = hp ? 'translate3d(0,' + (8 * hp).toFixed(2) + '%,0)' : '';
      }
      if (pr) {
        var pp = clamp((y - M.pT) / Math.max(1, M.pH - vh)); S.procP = pp; steps(pp);
        S.mode = hero && y < M.hT + M.hH ? 'hero' : (y + vh > M.pT && y < M.pT + M.pH ? 'proc' : 'off');
      }
      if (strip) { var ap = clamp((y - M.ar) / Math.max(1, M.dist)); tr.style.transform = 'translate3d(' + (-ap * M.dist).toFixed(1) + 'px,0,0)'; }
      if (port) { var op = clamp((y + vh - M.oT) / (vh + M.oH)); port.style.transform = 'translate3d(0,' + (-6 + 6 * op).toFixed(2) + '%,0) scale(' + (1.2 - 0.16 * op).toFixed(3) + ')'; }
      if (cta) { var cp = clamp((y + vh - M.cT) / (vh + M.cH)); cta.style.backgroundPosition = 'center ' + (30 + 40 * cp).toFixed(1) + '%'; }
      if (fbig && foot) { var fp = clamp((y + vh - M.fT) / (vh * 0.65)); fbig.style.transform = 'translate3d(0,' + (40 * (1 - fp)).toFixed(1) + '%,0)'; fbig.style.opacity = fp.toFixed(3); }
    }
    var req = function () { if (!ticking) { ticking = true; requestAnimationFrame(frame); } };
    var remeasure = function () { measure(); frame(); };
    measure(); frame();
    addEventListener('scroll', req, { passive: true });
    var rT; addEventListener('resize', function () { clearTimeout(rT); rT = setTimeout(remeasure, 120); });
    addEventListener('load', remeasure);
    if (window.ResizeObserver) { var lastH = 0; new ResizeObserver(function () { var h = document.body.offsetHeight; if (Math.abs(h - lastH) > 2) { lastH = h; remeasure(); } }).observe(document.body); }
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(remeasure);
    window.__remeasure = remeasure;
  }
  // in-page links: close the menu and glide to the target (native smooth scrolling)
  $$('a[href^="#"]').forEach(function (a) { a.addEventListener('click', function (e) { var id = a.getAttribute('href'), t = id.length > 1 && $(id); if (!t) return; e.preventDefault(); menu(false); t.scrollIntoView({ behavior: rm ? 'auto' : 'smooth' }); }); });

  idle(reveals, { timeout: 600 });
  motion();
})();
