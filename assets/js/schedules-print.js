// Schedules page: print sheet (CSP-safe, delegated). PDF sheet opens in new tab when configured.
(function () {
  'use strict';
  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-print-schedule]');
    if (!btn) { return; }
    var pdf = btn.dataset.printSchedule;
    if (pdf) { window.open(pdf, '_blank'); return; }
    var orig = document.title;
    var d = new Date();
    var p = function (n) { return String(n).padStart(2, '0'); };
    document.title = 'Classroom-Schedules-' + d.getFullYear() + p(d.getMonth() + 1) + p(d.getDate());
    window.addEventListener('afterprint', function () { document.title = orig; }, { once: true });
    window.print();
  });
})();
