// Reports page: print current report with dated title (CSP-safe, delegated).
(function () {
  'use strict';
  document.addEventListener('click', function (ev) {
    if (!ev.target.closest('[data-print-report]')) { return; }
    var orig = document.title;
    var d = new Date();
    var p = function (n) { return String(n).padStart(2, '0'); };
    document.title = 'Classroom-Utilization-Report-' + d.getFullYear() + p(d.getMonth() + 1) + p(d.getDate());
    window.addEventListener('afterprint', function () { document.title = orig; }, { once: true });
    window.print();
  });
})();
