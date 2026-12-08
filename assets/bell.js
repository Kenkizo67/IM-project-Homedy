// Refreshes the notification bell's number every 30 seconds (and when the tab becomes visible again).
(function () {
  var bell = document.querySelector('.bell');
  if (!bell || !window.fetch) { return; }
  var badge = bell.querySelector('.bell-badge');
  function refresh() {
    fetch(bell.getAttribute('data-count-url'), { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d) { return; }
        badge.textContent = d.unread > 99 ? '99+' : d.unread;
        badge.hidden = !(d.unread > 0);
      })
      .catch(function () {});
  }
  setInterval(refresh, 30000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { refresh(); } });
})();
