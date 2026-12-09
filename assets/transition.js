(function () {
  var main = document.querySelector('main');
  if (!main || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  window.addEventListener('pageshow', function () { main.classList.remove('page-leaving'); });
  document.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    var a = e.target.closest && e.target.closest('a[href]');
    if (!a || a.target === '_blank' || a.hasAttribute('download')) return;
    var u = new URL(a.href, location.href);
    if (u.origin !== location.origin || u.protocol.indexOf('http') !== 0) return;
    if (u.pathname === location.pathname && u.search === location.search) return; // same page / #anchor
    e.preventDefault();
    main.classList.add('page-leaving');
    setTimeout(function () { location.href = a.href; }, 160);
  });
})();
