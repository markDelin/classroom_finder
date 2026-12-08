// QR Codes page: selection state and batch/single print coordination (delegated, CSP-safe).
(function () {
  'use strict';
  if (!document.querySelector('.qr-poster')) { return; }

  function updateSelectedCount() {
    var checks = document.querySelectorAll('.qr-row-check');
    var count = 0;
    var allChecked = checks.length > 0;
    checks.forEach(function (c) {
      var row = c.closest('tr');
      if (c.checked) {
        count++;
        if (row) { row.classList.add('is-selected'); row.classList.remove('is-unselected'); }
      } else {
        allChecked = false;
        if (row) { row.classList.remove('is-selected'); row.classList.add('is-unselected'); }
      }
    });
    var countEl = document.getElementById('selectedCount');
    if (countEl) { countEl.textContent = count; }
    var labelEl = document.getElementById('selectedLabel');
    if (labelEl) { labelEl.textContent = count; }
    var btn = document.getElementById('btnPrintSelected');
    if (btn) { btn.disabled = count === 0; }
    var master = document.getElementById('checkAllQrs');
    if (master) {
      master.checked = allChecked;
      master.indeterminate = count > 0 && !allChecked;
    }
  }

  function toggleAllOnPage(checked) {
    document.querySelectorAll('.qr-row-check').forEach(function (c) { c.checked = checked; });
    updateSelectedCount();
  }

  function preparePrint(filterFn) {
    document.querySelectorAll('.qr-print-spacer').forEach(function (s) { s.remove(); });
    var posters = document.querySelectorAll('.qr-poster');
    var visibleIndex = 0;
    posters.forEach(function (p) {
      p.classList.remove('is-page-end');
      if (filterFn(p)) {
        p.classList.remove('is-print-hidden');
        p.style.opacity = '1';
        visibleIndex++;
        if (visibleIndex % 6 === 1) {
          var spacer = document.createElement('div');
          spacer.className = 'qr-print-spacer';
          p.parentNode.insertBefore(spacer, p);
        }
        if (visibleIndex % 6 === 0) { p.classList.add('is-page-end'); }
      } else {
        p.classList.add('is-print-hidden');
      }
    });
    return visibleIndex;
  }

  var originalTitle = document.title;

  function restorePrint() {
    document.querySelectorAll('.qr-print-spacer').forEach(function (s) { s.remove(); });
    document.querySelectorAll('.qr-poster').forEach(function (p) {
      p.classList.remove('is-print-hidden');
      p.classList.remove('is-page-end');
      p.style.opacity = '';
    });
    if (originalTitle) { document.title = originalTitle; }
  }

  function printAll() {
    originalTitle = document.title;
    document.title = 'Classroom-QR-Codes';
    preparePrint(function () { return true; });
    window.print();
  }

  function printSelected() {
    var selectedCards = {};
    var selectedRoomNumbers = [];
    document.querySelectorAll('.qr-row-check:checked').forEach(function (c) {
      selectedCards[c.value] = true;
      var row = c.closest('tr');
      if (row && row.dataset.roomNumber) { selectedRoomNumbers.push(row.dataset.roomNumber); }
    });
    if (Object.keys(selectedCards).length === 0) {
      if (window.cfToast) { cfToast('warning', 'Please select at least one QR code to print.'); }
      else { alert('Please select at least one QR code to print.'); }
      return;
    }
    originalTitle = document.title;
    document.title = selectedRoomNumbers.length === 1
      ? 'Classroom-QR-Room-' + selectedRoomNumbers[0]
      : 'Classroom-QR-Codes';
    preparePrint(function (p) { return !!selectedCards[p.dataset.roomId]; });
    window.print();
  }

  function printSingle(roomId) {
    originalTitle = document.title;
    var card = document.getElementById('qr-' + roomId);
    var roomNo = card && card.dataset.roomNumber ? card.dataset.roomNumber : roomId;
    document.title = 'Classroom-QR-Room-' + roomNo;
    preparePrint(function (p) { return String(p.dataset.roomId) === String(roomId); });
    window.print();
  }

  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (t.closest('#btnPrintAllQrs')) { printAll(); return; }
    if (t.closest('#btnPrintSelected')) { printSelected(); return; }
    if (t.closest('[data-print-select-all]')) { toggleAllOnPage(true); return; }
    if (t.closest('[data-print-select-none]')) { toggleAllOnPage(false); return; }
    var single = t.closest('[data-print-single]');
    if (single) { printSingle(single.dataset.printSingle); }
  });

  document.addEventListener('change', function (ev) {
    var t = ev.target;
    if (t.id === 'checkAllQrs') { toggleAllOnPage(t.checked); return; }
    if (t.classList && t.classList.contains('qr-row-check')) { updateSelectedCount(); }
  });

  window.addEventListener('beforeprint', function () {
    if (!document.querySelector('.qr-poster.is-print-hidden') && !document.querySelector('.qr-poster.is-page-end')) {
      originalTitle = document.title;
      document.title = 'Classroom-QR-Codes';
      preparePrint(function () { return true; });
    }
  });
  window.addEventListener('afterprint', restorePrint);

  updateSelectedCount();
})();
