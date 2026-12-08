// Landing Finder: live room grid controller handling search filtering, pagination, countdowns, and background polling.
(function () {
  'use strict';

  var results = document.getElementById('roomResults');
  var grid = document.getElementById('roomGrid');
  var form = document.getElementById('finderForm');
  if (!grid || !form) { return; }

  var searchBox   = document.getElementById('searchBox');
  var refreshSecs = parseInt(grid.dataset.refresh, 10) || 15;

  var selects     = form.querySelectorAll('select, input[type="number"]');
  var activeRequestId = 0;
  var activeBuilding = '';
  var chipsWrap = document.getElementById('buildingChips');

  function applyBuildingFilter() {
    var g = document.getElementById('roomGrid') || grid;
    if (!g) { return; }
    g.querySelectorAll('[data-building-section]').forEach(function (sec) {
      sec.hidden = activeBuilding !== '' && sec.dataset.buildingSection !== activeBuilding;
    });
    if (chipsWrap) {
      chipsWrap.querySelectorAll('.building-chip').forEach(function (chip) {
        var on = (chip.dataset.building || '') === activeBuilding;
        chip.classList.toggle('is-active', on);
        chip.setAttribute('aria-selected', on ? 'true' : 'false');
      });
    }
  }

  function params() {
    var p = new URLSearchParams();
    if (searchBox.value.trim()) { p.set('q', searchBox.value.trim()); }
    Array.prototype.forEach.call(selects, function (el) {
      if (el.name && el.value !== '' && el.type !== 'number') { p.set(el.name, el.value); }
      if (el.type === 'number' && el.value !== '')            { p.set(el.name, el.value); }
    });
    return p;
  }

  function humanRel(isoLocal) {
    if (!isoLocal) { return null; }
    var parsed = Date.parse(isoLocal);
    if (isNaN(parsed)) {
      parsed = Date.parse(isoLocal.replace(' ', 'T'));
    }
    if (isNaN(parsed)) { return null; }
    var diff = parsed - Date.now();
    var m = Math.ceil(diff / 60000);
    if (m <= 0) { return null; }
    if (m < 60) { return 'in ' + m + ' min'; }
    return 'in ' + Math.floor(m / 60) + 'h ' + (m % 60) + 'm';
  }

  function tickCountdowns() {
    var g = document.getElementById('roomGrid') || grid;
    if (!g) { return; }
    var nodes = g.querySelectorAll('[data-free-at]');
    Array.prototype.forEach.call(nodes, function (n) {
      var rel = humanRel(n.dataset.freeAt);
      if (rel) {
        var wasFree = n.textContent.indexOf('Free') === 0;
        n.textContent = (wasFree ? 'Free ' : 'Starts ') + rel;
      }
    });
  }

  // Morph new grid HTML into existing DOM: reuse card nodes by data-room-id so
  // unchanged cards never blink/replay the plate-in animation. Only changed,
  // added, or removed cards touch the DOM.
  function morphGrid(container, newHtml) {
    var tpl = document.createElement('template');
    tpl.innerHTML = newHtml;
    var newSection = tpl.content.querySelector('#roomGrid');
    if (!newSection) { return false; }

    var oldGrid = container.querySelector('#roomGrid') || grid;
    if (!oldGrid) { return false; }

    var oldById = {};
    oldGrid.querySelectorAll('[data-room-id]').forEach(function (el) {
      oldById[el.dataset.roomId] = el;
    });

    var used = {};
    var nodes = [];
    var oldHeaders = {};
    var oldSections = {};
    oldGrid.querySelectorAll('.room-group-head').forEach(function (el) {
      oldHeaders[el.dataset.building] = el;
    });
    oldGrid.querySelectorAll('[data-building-section]').forEach(function (el) {
      oldSections[el.dataset.buildingSection] = el;
    });

    var hasCards = newSection.querySelectorAll('[data-room-id]').length > 0;
    if (!hasCards) {
      // Empty-state markup: swap whole grid once (no per-card morph needed).
      if (oldGrid.innerHTML.trim() === newSection.innerHTML.trim()) { return true; }
      oldGrid.replaceChildren.apply(oldGrid, Array.prototype.slice.call(newSection.childNodes));
      return true;
    }

    function morphNode(fresh) {
      if (fresh.nodeType !== 1) { return null; }
      // Building section: reuse section shell, morph its children.
      if (fresh.hasAttribute && fresh.hasAttribute('data-building-section')) {
        var sb = fresh.dataset.buildingSection;
        var oldSec = sb ? oldSections[sb] : null;
        var target = oldSec || fresh;
        var childNodes = [];
        Array.prototype.forEach.call(fresh.childNodes, function (ch) {
          var m = morphNode(ch);
          if (m) { childNodes.push(m); }
        });
        if (oldSec) {
          // Only touch DOM if children actually changed.
          var same = oldSec.childNodes.length === childNodes.length;
          if (same) {
            for (var k = 0; k < childNodes.length; k++) {
              if (oldSec.childNodes[k] !== childNodes[k]) { same = false; break; }
            }
          }
          if (!same) { target.replaceChildren.apply(target, childNodes); }
        }
        return target;
      }
      if (fresh.classList && fresh.classList.contains('room-group-head')) {
        var b = fresh.dataset.building;
        var existingH = b ? oldHeaders[b] : null;
        if (existingH && !used['h:' + b]) {
          used['h:' + b] = true;
          return existingH.outerHTML === fresh.outerHTML ? existingH : fresh;
        }
        return fresh;
      }
      var id = fresh.dataset && fresh.dataset.roomId;
      if (!id) { return fresh.cloneNode(true); }
      var existing = oldById[id];
      if (existing && !used[id]) {
        used[id] = true;
        // Unchanged card: keep node as-is (no blink). Changed: use fresh node (single swap).
        return existing.outerHTML === fresh.outerHTML ? existing : fresh;
      }
      return fresh;
    }

    Array.prototype.forEach.call(newSection.childNodes, function (fresh) {
      var m = morphNode(fresh);
      if (m) { nodes.push(m); }
    });

    oldGrid.replaceChildren.apply(oldGrid, nodes);
    oldGrid.classList.add('room-grid--settled');
    oldGrid.dataset.page = newSection.dataset.page || oldGrid.dataset.page;
    oldGrid.dataset.refresh = newSection.dataset.refresh || oldGrid.dataset.refresh;

    // Sync pager sibling (outside grid) only when its markup changed.
    var newPager = tpl.content.querySelector('#roomPager');
    var oldPager = container.querySelector('#roomPager');
    if (newPager && oldPager && oldPager.outerHTML !== newPager.outerHTML) {
      oldPager.replaceWith(newPager.cloneNode(true));
    } else if (newPager && !oldPager && container === results) {
      container.appendChild(newPager.cloneNode(true));
    }
    return true;
  }

  function refresh(isBackgroundPoll) {
    var reqId = ++activeRequestId;
    var qs = params();
    var cleanQs = new URLSearchParams(qs);
    qs.set('with_html', '1');

    var baseEndpoint = grid.dataset.endpoint || 'api/classroom_status.php';
    var sep = baseEndpoint.indexOf('?') === -1 ? '?' : '&';
    var fetchUrl = baseEndpoint + sep + qs.toString();

    fetch(fetchUrl, {
      headers: { 'X-Requested-With': 'fetch' }
    })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (reqId !== activeRequestId) { return; }
        if (!data.ok || !data.html) { return; }

        if (window.history && window.history.replaceState) {
          var newUrl = window.location.pathname + (cleanQs.toString() ? '?' + cleanQs.toString() : '');
          window.history.replaceState(null, '', newUrl);
        }

        var morphed = false;
        if (results) {
          // Background poll: morph cards in place (no blink). Search/filter: still morphs,
          // but container swap is needed when results wrapper itself is replaced.
          morphed = morphGrid(results, data.html);
          if (!morphed) {
            results.innerHTML = data.html;
          }
          grid = document.getElementById('roomGrid') || grid;
        } else {
          grid.innerHTML = data.html;
        }
        if (data.chips_html && chipsWrap && chipsWrap.innerHTML !== data.chips_html) {
          chipsWrap.innerHTML = data.chips_html;
        }
        applyBuildingFilter();
        tickCountdowns();
      })
      .catch(function () {});
  }




  var timer = null;
  function triggerSearch() {
    clearTimeout(timer);
    timer = setTimeout(function () { refresh(false); }, 500);
  }
  searchBox.addEventListener('input', triggerSearch);
  searchBox.addEventListener('search', triggerSearch);

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    clearTimeout(timer);
    refresh(false);
    var details = form.querySelector('.finder__more');
    if (details) { details.removeAttribute('open'); }
  });

  Array.prototype.forEach.call(selects, function (el) {
    el.addEventListener('change', function () { refresh(false); });
  });

  document.getElementById('clearFilters').addEventListener('click', function () {
    window.setTimeout(function () {
      searchBox.value = '';
      Array.prototype.forEach.call(selects, function (el) { el.value = ''; });
      refresh(false);
    }, 0);
  });

  document.addEventListener('click', function (ev) {
    var chip = ev.target.closest && ev.target.closest('.building-chip');
    if (chip) {
      activeBuilding = chip.dataset.building || '';
      applyBuildingFilter();
      return;
    }
    var aboutLink = ev.target.closest('#aboutBtn');
    if (aboutLink) {
      ev.preventDefault();
      if (!window.Swal) { return; }
      window.Swal.fire({
        title: 'About the System',
        html: '<div style="text-align:left;font-size:.92rem;line-height:1.6;margin-top:.4rem;">' +
              '<p><strong>Campus Classroom Finder</strong> provides real-time room availability, schedules, and occupancy tracking.</p>' +
              '<hr style="margin:.75rem 0;border:0;border-top:1px solid var(--border,#cbd5e1);">' +
              '<p style="margin-bottom:.25rem;"><strong>Course Subjects:</strong></p>' +
              '<ul style="margin:0 0 .65rem 0;padding-left:1.25rem;">' +
              '<li>Application Development and Emerging Technology</li>' +
              '<li>Database Management</li>' +
              '</ul>' +
              '<p style="margin-bottom:.25rem;"><strong>Lecturer / Instructor:</strong></p>' +
              '<p style="margin:0 0 .65rem 0;padding-left:.25rem;"><strong>Roderick Mayo</strong></p>' +
              '<hr style="margin:.75rem 0;border:0;border-top:1px solid var(--border,#cbd5e1);">' +
              '<p style="margin-bottom:.25rem;"><strong>Developed by:</strong></p>' +
              '<ul style="margin:0;padding-left:1.25rem;">' +
              '<li><strong>Reymark F. Delin</strong></li>' +
              '<li><strong>Jaibel Rentillo</strong></li>' +
              '<li><strong>Angela Pauste</strong></li>' +
              '</ul>' +
              '</div>',
        confirmButtonText: 'Close',
        confirmButtonColor: 'var(--primary, #0F3B6E)'
      });
      return;
    }

  });

  setInterval(function () {
    if (!document.hidden && document.activeElement !== searchBox) {
      refresh(true);
    }
  }, refreshSecs * 1000);

  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) { refresh(true); }
  });

  setInterval(tickCountdowns, 30000);
  applyBuildingFilter();
})();
