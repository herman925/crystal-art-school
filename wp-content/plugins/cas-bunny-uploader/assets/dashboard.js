/* Read-only Bunny Video Dashboard interactions: filters, search, column chooser, GUID copy, and Spotlight preview modal. */
(function () {
  'use strict';

  var STORAGE_KEY = 'cas_bunny_dashboard_cols_v1';
  var PREVIEW_EXPIRY_WARN_MS = 55 * 60 * 1000;
  var DEFAULT_COLS = {
    status: true,
    duration: true,
    storage: false,
    resolution: false,
    format: false,
    guid: false,
    views: false
  };

  function init() {
    var root = document.querySelector('[data-cas-bunny-dashboard="readonly"]');
    if (!root) return;

    var loadedAtMs = Date.now();

    var tabs = Array.prototype.slice.call(root.querySelectorAll('[data-cas-filter]'));
    var searchInput = root.querySelector('#cas-bd-search');
    var rows = Array.prototype.slice.call(root.querySelectorAll('#cas-bd-tbody tr.cas-bd-row'));
    var emptyFilter = root.querySelector('#cas-bd-empty-filter');
    var colToggleBtn = root.querySelector('#cas-bd-col-toggle');
    var colPopover = root.querySelector('#cas-bd-col-popover');
    var colCheckboxes = Array.prototype.slice.call(root.querySelectorAll('[data-cas-col-toggle]'));

    var activeFilter = 'all';
    var searchQuery = '';

    // Graceful thumbnail fallback if a remote image fails before or after DOMContentLoaded.
    Array.prototype.forEach.call(root.querySelectorAll('.cas-bd-thumb-img'), function (img) {
      if (img.complete && img.naturalWidth === 0) {
        img.hidden = true;
      }
      img.addEventListener('error', function () {
        img.hidden = true;
      });
    });

    function applyFilterAndSearch() {
      var visibleCount = 0;
      var q = searchQuery.trim().toLowerCase();
      rows.forEach(function (row) {
        var inUse = row.getAttribute('data-cas-in-use') === '1';
        var status = row.getAttribute('data-cas-status') || '';
        var haystack = row.getAttribute('data-cas-search') || '';
        var matchesTab = true;
        if (activeFilter === 'in_use') matchesTab = inUse;
        else if (activeFilter === 'unassociated') matchesTab = !inUse;
        else if (activeFilter === 'processing_failed') matchesTab = status !== 'ready';

        var matchesSearch = !q || haystack.indexOf(q) !== -1;
        var show = matchesTab && matchesSearch;
        row.hidden = !show;
        if (show) visibleCount++;
      });
      if (emptyFilter) {
        emptyFilter.hidden = rows.length === 0 || visibleCount > 0;
      }
    }

    tabs.forEach(function (tab) {
      tab.addEventListener('click', function () {
        activeFilter = tab.getAttribute('data-cas-filter') || 'all';
        tabs.forEach(function (t) {
          var on = t === tab;
          t.classList.toggle('is-active', on);
          t.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        applyFilterAndSearch();
      });
    });

    if (searchInput) {
      searchInput.addEventListener('input', function () {
        searchQuery = searchInput.value || '';
        applyFilterAndSearch();
      });
    }

    // Column chooser persisted in localStorage.
    function loadColumnPrefs() {
      var prefs = Object.assign({}, DEFAULT_COLS);
      try {
        var raw = window.localStorage && window.localStorage.getItem(STORAGE_KEY);
        if (raw) {
          var parsed = JSON.parse(raw);
          if (parsed && typeof parsed === 'object') {
            Object.keys(DEFAULT_COLS).forEach(function (k) {
              if (typeof parsed[k] === 'boolean') prefs[k] = parsed[k];
            });
          }
        }
      } catch (e) {}
      return prefs;
    }

    function saveColumnPrefs(prefs) {
      try {
        if (window.localStorage) window.localStorage.setItem(STORAGE_KEY, JSON.stringify(prefs));
      } catch (e) {}
    }

    function applyColumnVisibility(prefs) {
      Object.keys(DEFAULT_COLS).forEach(function (colKey) {
        var visible = !!prefs[colKey];
        var cells = root.querySelectorAll('[data-cas-col="' + colKey + '"]');
        Array.prototype.forEach.call(cells, function (cell) {
          cell.hidden = !visible;
        });
      });
      colCheckboxes.forEach(function (cb) {
        var colKey = cb.getAttribute('data-cas-col-toggle');
        if (colKey && Object.prototype.hasOwnProperty.call(prefs, colKey)) {
          cb.checked = !!prefs[colKey];
        }
      });
    }

    var colPrefs = loadColumnPrefs();
    applyColumnVisibility(colPrefs);

    colCheckboxes.forEach(function (cb) {
      cb.addEventListener('change', function () {
        var colKey = cb.getAttribute('data-cas-col-toggle');
        if (!colKey) return;
        colPrefs[colKey] = !!cb.checked;
        applyColumnVisibility(colPrefs);
        saveColumnPrefs(colPrefs);
      });
    });

    function setPopoverOpen(open) {
      if (!colPopover || !colToggleBtn) return;
      colPopover.hidden = !open;
      colToggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    if (colToggleBtn && colPopover) {
      colToggleBtn.addEventListener('click', function (e) {
        e.stopPropagation();
        setPopoverOpen(colPopover.hidden);
      });
      document.addEventListener('click', function (e) {
        if (!colPopover.hidden && !colPopover.contains(e.target) && e.target !== colToggleBtn) {
          setPopoverOpen(false);
        }
      });
    }

    function fallbackCopy(text) {
      try {
        if (!document.body || typeof document.createElement !== 'function') return false;
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        if (typeof ta.select === 'function') ta.select();
        var ok = typeof document.execCommand === 'function' && document.execCommand('copy');
        document.body.removeChild(ta);
        return !!ok;
      } catch (e) {
        return false;
      }
    }

    // Copy GUID button.
    Array.prototype.forEach.call(root.querySelectorAll('[data-copy-guid]'), function (btn) {
      btn.addEventListener('click', function () {
        var guid = btn.getAttribute('data-copy-guid') || '';
        if (!guid) return;
        var done = function () {
          var prev = btn.textContent;
          btn.textContent = 'Copied';
          setTimeout(function () { btn.textContent = prev; }, 1600);
        };
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
          navigator.clipboard.writeText(guid).then(done).catch(function () {
            if (fallbackCopy(guid)) done();
          });
        } else if (fallbackCopy(guid)) {
          done();
        }
      });
    });

    // Spotlight Video Player Modal (read-only).
    var modal = root.querySelector('#cas-bd-spotlight');
    var modalTitle = root.querySelector('#cas-bd-spotlight-title');
    var modalPlayer = root.querySelector('#cas-bd-spotlight-player');
    var modalLoading = root.querySelector('#cas-bd-spotlight-loading');
    var modalExpiry = root.querySelector('#cas-bd-spotlight-expiry');
    var lastFocused = null;

    function isHiddenInTree(el, stopAt) {
      var cur = el;
      while (cur && cur !== stopAt) {
        if (cur.hidden) return true;
        cur = cur.parentNode;
      }
      return false;
    }

    function getModalFocusable() {
      if (!modal) return [];
      var seen = [];
      try {
        var combined = modal.querySelectorAll('button, a[href], input, select, textarea, [tabindex]');
        if (combined && combined.length) {
          seen = Array.prototype.slice.call(combined);
        }
      } catch (e) {}
      if (!seen.length) {
        var selectors = ['button', 'a[href]', 'input', 'select', 'textarea', '[tabindex]'];
        selectors.forEach(function (sel) {
          try {
            var list = modal.querySelectorAll(sel);
            Array.prototype.forEach.call(list, function (el) {
              if (seen.indexOf(el) === -1) seen.push(el);
            });
          } catch (e) {}
        });
      }
      return seen.filter(function (el) {
        if (!el || el.disabled || isHiddenInTree(el, modal)) return false;
        var ti = typeof el.getAttribute === 'function' ? el.getAttribute('tabindex') : null;
        if (ti === '-1') return false;
        return true;
      });
    }

    function setMeta(key, value) {
      if (!modal) return;
      var el = modal.querySelector('[data-meta="' + key + '"]');
      if (el) el.textContent = value || '—';
    }

    function openSpotlight(trigger) {
      if (!modal || !modalPlayer) return;
      var url = trigger.getAttribute('data-preview-url') || '';
      if (!url) return;
      lastFocused = trigger;

      if (modalTitle) modalTitle.textContent = trigger.getAttribute('data-title') || 'Video preview';
      setMeta('course', trigger.getAttribute('data-course') || '—');
      setMeta('placement', trigger.getAttribute('data-placement') || '—');
      setMeta('status', trigger.getAttribute('data-status') || '—');
      setMeta('duration', trigger.getAttribute('data-duration') || '—');
      setMeta('storage', trigger.getAttribute('data-storage') || '—');
      setMeta('resolution', trigger.getAttribute('data-resolution') || '—');
      setMeta('format', trigger.getAttribute('data-format') || '—');

      var upUk = trigger.getAttribute('data-uploaded-uk') || '—';
      var upHk = trigger.getAttribute('data-uploaded-hk') || '—';
      setMeta('uploaded', 'UK: ' + upUk + ' · HK: ' + upHk);

      var purgeRow = modal.querySelector('[data-meta-purge-row]');
      var purgeUk = trigger.getAttribute('data-purge-uk') || '';
      var purgeHk = trigger.getAttribute('data-purge-hk') || '';
      var purgeRel = trigger.getAttribute('data-purge-rel') || '';
      if (purgeRow) {
        if (purgeUk) {
          purgeRow.hidden = false;
          setMeta('purge', (purgeRel ? purgeRel + ' — ' : '') + 'UK: ' + purgeUk + ' · HK: ' + purgeHk);
        } else {
          purgeRow.hidden = true;
          setMeta('purge', '');
        }
      }

      if (modalExpiry) {
        modalExpiry.hidden = (Date.now() - loadedAtMs) <= PREVIEW_EXPIRY_WARN_MS;
      }

      // Mount fresh iframe only while modal is open (preserving loading overlay node if present).
      var existingIframes = modalPlayer.querySelectorAll('iframe');
      Array.prototype.forEach.call(existingIframes, function (node) {
        node.src = 'about:blank';
        if (node.parentNode) node.parentNode.removeChild(node);
      });
      if (modalLoading) modalLoading.hidden = false;
      var iframe = document.createElement('iframe');
      iframe.src = url;
      iframe.title = (trigger.getAttribute('data-title') || 'Video') + ' preview';
      iframe.allow = 'accelerometer; gyroscope; encrypted-media; picture-in-picture; fullscreen';
      iframe.allowFullscreen = true;
      iframe.loading = 'eager';
      iframe.referrerPolicy = 'strict-origin-when-cross-origin';
      iframe.addEventListener('load', function () {
        if (modalLoading) modalLoading.hidden = true;
      });
      modalPlayer.appendChild(iframe);

      modal.hidden = false;
      var closeBtn = modal.querySelector('.cas-bd-modal-close');
      if (closeBtn && typeof closeBtn.focus === 'function') closeBtn.focus();
    }

    function closeSpotlight() {
      if (!modal || modal.hidden) return;
      // Immediately clear iframe src and remove node so audio playback halts instantly.
      if (modalPlayer) {
        var iframes = modalPlayer.querySelectorAll('iframe');
        Array.prototype.forEach.call(iframes, function (iframe) {
          iframe.src = 'about:blank';
          if (iframe.parentNode) iframe.parentNode.removeChild(iframe);
        });
        if (!modalLoading) {
          modalPlayer.innerHTML = '';
        }
      }
      if (modalLoading) modalLoading.hidden = true;
      if (modalExpiry) modalExpiry.hidden = true;
      modal.hidden = true;
      if (lastFocused && typeof lastFocused.focus === 'function') {
        lastFocused.focus();
        lastFocused = null;
      }
    }

    Array.prototype.forEach.call(root.querySelectorAll('[data-cas-preview-trigger]'), function (btn) {
      btn.addEventListener('click', function () {
        openSpotlight(btn);
      });
    });

    if (modal) {
      Array.prototype.forEach.call(modal.querySelectorAll('[data-cas-modal-close]'), function (el) {
        el.addEventListener('click', closeSpotlight);
      });
    }

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        if (modal && !modal.hidden) {
          closeSpotlight();
        } else if (colPopover && !colPopover.hidden) {
          setPopoverOpen(false);
        }
        return;
      }
      if (e.key === 'Tab' && modal && !modal.hidden) {
        var focusable = getModalFocusable();
        if (!focusable.length) {
          if (typeof e.preventDefault === 'function') e.preventDefault();
          return;
        }
        var first = focusable[0];
        var last = focusable[focusable.length - 1];
        var activeEl = document.activeElement;
        if (e.shiftKey) {
          if (!activeEl || activeEl === first || !modal.contains(activeEl)) {
            if (typeof e.preventDefault === 'function') e.preventDefault();
            if (typeof last.focus === 'function') last.focus();
          }
        } else {
          if (!activeEl || activeEl === last || !modal.contains(activeEl)) {
            if (typeof e.preventDefault === 'function') e.preventDefault();
            if (typeof first.focus === 'function') first.focus();
          }
        }
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
