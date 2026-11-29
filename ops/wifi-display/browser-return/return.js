(function () {
  'use strict';

  if (location.hostname === '127.0.0.1' && location.port === '' && location.pathname === '/') return;

  function ensureReturnButton() {
    if (!document.body || document.getElementById('avian-display-return')) return;
    var link = document.createElement('a');
    link.id = 'avian-display-return';
    link.href = 'http://127.0.0.1/?performance=lite';
    link.target = '_self';
    link.referrerPolicy = 'no-referrer';
    link.textContent = '← Back to bird display';
    document.body.appendChild(link);
  }

  function start() {
    if (!document.documentElement) return;
    ensureReturnButton();
    new MutationObserver(ensureReturnButton).observe(document.documentElement, { childList: true, subtree: true });
  }
  if (document.documentElement) start();
  else document.addEventListener('DOMContentLoaded', start, { once: true });
})();
