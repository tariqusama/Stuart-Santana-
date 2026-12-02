(function () {
  var menu = document.querySelector('.menu');
  if (menu) menu.addEventListener('click', function () { menu.setAttribute('aria-expanded', document.body.classList.toggle('nav-open')); });
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-confirm]');
    if (b && !window.confirm(b.getAttribute('data-confirm'))) e.preventDefault();
  });
  document.querySelectorAll('[data-count]').forEach(function (el) {
    var n = +el.dataset.count, s = document.createElement('small'); s.className = 'count'; el.after(s);
    var f = function () { var l = el.value.length; s.textContent = l + ' characters' + (l > n ? ' (a bit long)' : ''); s.classList.toggle('over', l > n); };
    el.addEventListener('input', f); f();
  });
  var q = document.querySelector('[data-qr]');
  if (q && window.qrcode) { var c = qrcode(0, 'M'); c.addData(q.getAttribute('data-qr')); c.make(); q.innerHTML = c.createSvgTag({ cellSize: 5, margin: 2, scalable: true }); }
})();
