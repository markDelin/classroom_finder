// Settings autosave: blur (focusout) per-field save via /api/settings_save.php. CSP-safe delegated handler.
(function () {
  'use strict';
  var form = document.getElementById('settingsForm');
  if (!form) { return; }

  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

  function setStatus(el, state, msg) {
    var wrap = el.closest('label') || el.parentElement;
    if (!wrap) { return; }
    var hint = wrap.querySelector('[data-autosave-status]');
    if (!hint) {
      hint = document.createElement('small');
      hint.setAttribute('data-autosave-status', '');
      hint.className = 'muted small';
      wrap.appendChild(hint);
    }
    hint.textContent = msg || (state === 'saved' ? 'Saved ✓' : state === 'saving' ? 'Saving…' : '');
    hint.style.color = state === 'error' ? '#b91c1c' : state === 'saved' ? '#15803d' : '';
    if (state === 'saved') {
      setTimeout(function () { if (hint.textContent === 'Saved ✓') { hint.textContent = ''; } }, 2500);
    }
  }

  var lastValues = new Map();
  form.querySelectorAll('input[name], select[name]').forEach(function (el) {
    lastValues.set(el, el.value);
  });

  form.addEventListener('focusout', function (ev) {
    var el = ev.target;
    if (!(el instanceof HTMLInputElement) && !(el instanceof HTMLSelectElement)) { return; }
    if (!el.name) { return; }
    // No-op if unchanged since focus/last save.
    if (lastValues.get(el) === el.value) { return; }

    var payload = {};
    // Scan window fields are saved as a pair.
    if (el.name === 'scan_day_start' || el.name === 'scan_day_end') {
      payload.scan_day_start = form.elements.scan_day_start ? form.elements.scan_day_start.value : '';
      payload.scan_day_end = form.elements.scan_day_end ? form.elements.scan_day_end.value : '';
    } else {
      payload[el.name] = el.value;
    }

    setStatus(el, 'saving');
    fetch('../api/settings_save.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify(payload),
      credentials: 'same-origin'
    }).then(function (resp) {
      return resp.json().then(function (data) { return { status: resp.status, data: data }; });
    }).then(function (r) {
      if (r.data && r.data.ok) {
        lastValues.set(el, el.value);
        if (el.name === 'scan_day_start' || el.name === 'scan_day_end') {
          if (form.elements.scan_day_start) { lastValues.set(form.elements.scan_day_start, form.elements.scan_day_start.value); }
          if (form.elements.scan_day_end) { lastValues.set(form.elements.scan_day_end, form.elements.scan_day_end.value); }
        }
        setStatus(el, 'saved');
      } else {
        var msg = (r.data && r.data.errors && r.data.errors[0]) || (r.data && r.data.error) || 'Save failed.';
        setStatus(el, 'error', msg);
        if (window.cfToast) { cfToast('error', msg); }
      }
    }).catch(function () {
      setStatus(el, 'error', 'Network error — change not saved.');
      if (window.cfToast) { cfToast('error', 'Network error — change not saved.'); }
    });
  });

  // Prevent accidental full-form submit on Enter in text fields; Enter blurs instead.
  form.addEventListener('submit', function (ev) { ev.preventDefault(); });
  form.addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter' && ev.target instanceof HTMLInputElement) {
      ev.preventDefault();
      ev.target.blur();
    }
  });
})();
