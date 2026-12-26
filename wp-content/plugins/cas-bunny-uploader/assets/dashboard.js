/* Bunny Video Dashboard interactions: filters, search, column chooser, GUID copy,
 * Spotlight signed preview modal, Heartbeat nonce refresh, Change Association modal,
 * direct Upload Video modal (local tus-js-client), and unified bottom-right Activity & Uploads drawer. */
(function () {
  'use strict';

  var STORAGE_KEY = 'cas_bunny_dashboard_cols_v1';
  var ACTIVITY_STORAGE_KEY = 'cas_bunny_dashboard_activity_v1';
  var MAX_PERSISTED_ACTIVITY = 20;
  var MAX_LOG_ENTRIES = 150;
  var PREVIEW_EXPIRY_WARN_MS = 55 * 60 * 1000;
  var CHUNK_SIZE = 8 * 1024 * 1024;
  var RETRY_DELAYS = [0, 1000, 3000, 5000, 10000];
  var SIGNATURE_REFRESH_BUFFER = 15 * 60;
  var POLL_INTERVAL_MS = 5000;
  var SESSION_EXPIRED_MSG = 'Your session expired or changed. Reload this page to continue.';
  var BUILDER_REFRESH_NOTE = 'Course duration updated. Refresh Course Builder if open.';
  var BUILDER_REFRESH_SIMPLE_NOTE = 'If Course Builder is open in another tab, refresh it to see the updated video.';
  var VIDEO_EXT_RE = /\.(mp4|m4v|mov|webm|mkv|avi|wmv|flv|mpg|mpeg|mpe|ogv|3gp|3g2|ts|mts|m2ts|vob|asf|rm|rmvb|divx|f4v|hevc|h264|h265)$/i;
  var DEFAULT_COLS = {
    status: true,
    duration: true,
    storage: false,
    resolution: false,
    format: false,
    guid: false,
    views: false
  };

  function escapeHtml(str) {
    return String(str == null ? '' : str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function isSessionError(status, code) {
    return status === 401 || status === 403 || code === 'rest_cookie_invalid_nonce' || code === 'cas_bunny_unauthorized' || code === 'cas_video_forbidden';
  }

  function validateVideoFile(file) {
    if (!file) return 'Choose a video file to upload.';
    var size = Number(file.size);
    if (!isFinite(size) || size <= 0) {
      return 'This file is empty (0 bytes) and cannot be uploaded. Choose a valid video file (e.g. MP4 or MOV) and try again.';
    }
    var mime = typeof file.type === 'string' ? file.type.trim().toLowerCase() : '';
    var name = typeof file.name === 'string' ? file.name.trim() : '';
    if (mime && mime.indexOf('video/') !== 0 && mime !== 'application/octet-stream') {
      return 'This file does not appear to be a supported video file (' + mime + '). Choose a valid video file and try again.';
    }
    if ((!mime || mime === 'application/octet-stream') && name.indexOf('.') >= 0 && !VIDEO_EXT_RE.test(name)) {
      return 'This file does not appear to be a supported video file. Choose a valid video file (e.g. MP4 or MOV) and try again.';
    }
    return '';
  }

  function filenameStem(name) {
    var s = String(name || '').trim();
    if (!s) return '';
    var dot = s.lastIndexOf('.');
    if (dot > 0) s = s.slice(0, dot);
    return s.trim();
  }

  function formatBytes(n) {
    if (typeof n !== 'number' || !isFinite(n) || n < 0) return '0 B';
    if (n < 1024) return Math.round(n) + ' B';
    if (n < 1024 * 1024) return (n / 1024).toFixed(1) + ' KB';
    if (n < 1024 * 1024 * 1024) return (n / (1024 * 1024)).toFixed(1) + ' MB';
    return (n / (1024 * 1024 * 1024)).toFixed(2) + ' GB';
  }

  function formatSpeed(bps) {
    if (typeof bps !== 'number' || !isFinite(bps) || bps <= 0) return '';
    if (bps < 1024) return Math.round(bps) + ' B/s';
    if (bps < 1024 * 1024) return Math.round(bps / 1024) + ' KB/s';
    return (bps / (1024 * 1024)).toFixed(1) + ' MB/s';
  }

  function formatEta(remainingBytes, bps) {
    if (typeof bps !== 'number' || !isFinite(bps) || bps <= 0) return 'Calculating…';
    if (remainingBytes <= 0) return 'Finishing…';
    var secs = Math.max(1, Math.round(remainingBytes / bps));
    if (secs < 60) return '~' + secs + 's left';
    var mins = Math.floor(secs / 60);
    var remSecs = secs % 60;
    if (mins < 60) return '~' + mins + 'm ' + (remSecs < 10 ? '0' : '') + remSecs + 's left';
    var hrs = Math.floor(mins / 60);
    var remMins = mins % 60;
    return '~' + hrs + 'h ' + (remMins < 10 ? '0' : '') + remMins + 'm left';
  }

  function formatLogTime(d) {
    var dt = d instanceof Date ? d : new Date();
    var hh = String(dt.getHours());
    var mm = String(dt.getMinutes());
    var ss = String(dt.getSeconds());
    return (hh.length < 2 ? '0' + hh : hh) + ':' + (mm.length < 2 ? '0' + mm : mm) + ':' + (ss.length < 2 ? '0' + ss : ss);
  }

  function formatShortTime(d) {
    var dt = d instanceof Date ? d : new Date();
    var hh = String(dt.getHours());
    var mm = String(dt.getMinutes());
    return (hh.length < 2 ? '0' + hh : hh) + ':' + (mm.length < 2 ? '0' + mm : mm);
  }

  function randomHex32() {
    if (typeof crypto !== 'undefined' && typeof crypto.getRandomValues === 'function') {
      var arr = new Uint8Array(16);
      crypto.getRandomValues(arr);
      var out = '';
      for (var i = 0; i < arr.length; i++) {
        var h = arr[i].toString(16);
        out += h.length < 2 ? '0' + h : h;
      }
      return out;
    }
    var fallback = '';
    for (var j = 0; j < 32; j++) {
      fallback += Math.floor(Math.random() * 16).toString(16);
    }
    return fallback;
  }

  function computeClockOffset(authObj) {
    var clientNow = Math.floor(Date.now() / 1000);
    if (authObj && typeof authObj.now === 'number' && isFinite(authObj.now) && authObj.now > 0) {
      return Math.floor(authObj.now) - clientNow;
    }
    return 0;
  }

  function sanitizeText(value, secrets, maxLen) {
    var out = String(value == null ? '' : value);
    if (secrets && secrets.length) {
      for (var i = 0; i < secrets.length; i++) {
        var sec = secrets[i];
        if (typeof sec === 'string' && sec.length >= 6) {
          out = out.split(sec).join('[REDACTED]');
        }
      }
    }
    out = out.replace(/\b(AuthorizationSignature|AccessKey|X-WP-Nonce|Authorization|Cookie|Set-Cookie|Api-?Key)\b(["']?\s*[:=]\s*)(?:"[^"]*"|'[^']*'|[^\s,;'"&})\]]+)/gi, '$1$2[REDACTED]');
    out = out.replace(/\bwordpress_(?:logged_in|sec)_[A-Za-z0-9_]+=[^\s,;'"&})\]]+/gi, '[REDACTED]');
    out = out.replace(/\bBearer\s+[A-Za-z0-9._~+/=-]+/gi, 'Bearer [REDACTED]');
    out = out.replace(/([?&](?:token|bcdn_token|access_key|apikey|api_key|signature|nonce|_wpnonce)=)[^&\s'")\]]+/gi, '$1[REDACTED]');
    out = out.replace(/\b[a-f0-9]{64}\b/gi, '[REDACTED]');
    out = out.replace(/\s+/g, ' ').trim();
    var limit = maxLen || 280;
    if (out.length > limit) out = out.slice(0, limit - 1) + '…';
    return out;
  }

  function extractTusError(err, secrets) {
    var res = err && err.originalResponse;
    var status = 0;
    var body = '';
    if (res) {
      try { status = typeof res.getStatus === 'function' ? (Number(res.getStatus()) || 0) : (Number(res.status) || 0); } catch (e) {}
      try { body = typeof res.getBody === 'function' ? String(res.getBody() || '') : String(res.body || ''); } catch (e) {}
    }
    var causing = err && err.causingError;
    var rawMsg = err && err.message ? String(err.message) : '';
    var cleanBody = sanitizeText(body, secrets, 200);
    var cleanMsg = sanitizeText(rawMsg, secrets, 200);
    var cleanCausing = causing && causing.message ? sanitizeText(causing.message, secrets, 160) : '';
    var detail = cleanBody || cleanMsg || cleanCausing || 'Transfer interrupted';
    return { status: status, body: cleanBody, message: cleanMsg, detail: detail, causing: causing };
  }

  function makeNode(tag, attrs, text) {
    var node = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (k) {
        var val = attrs[k];
        if (val === undefined || val === null || val === false) return;
        if (k === 'class') {
          if (typeof node.setAttribute === 'function') node.setAttribute('class', String(val));
          if (node.classList && typeof node.classList.toggle === 'function') {
            String(val).split(/\s+/).filter(Boolean).forEach(function (cls) {
              node.classList.toggle(cls, true);
            });
          }
        } else if (k === 'hidden') {
          node.hidden = !!val;
        } else if (k === 'disabled') {
          node.disabled = !!val;
        } else if (typeof node.setAttribute === 'function') {
          node.setAttribute(k, val === true ? '' : String(val));
        }
      });
    }
    if (text !== undefined && text !== null) {
      node.textContent = String(text);
    }
    return node;
  }

  function init() {
    var root = document.querySelector('[data-cas-bunny-dashboard]');
    if (!root) return;

    var loadedAtMs = Date.now();
    var wpCfg = (typeof window !== 'undefined' && window.casBunnyDashboard) ? window.casBunnyDashboard : {};
    var config = {
      restRoot: typeof wpCfg.restRoot === 'string' ? wpCfg.restRoot : '',
      nonce: typeof wpCfg.nonce === 'string' ? wpCfg.nonce : '',
      refreshUrl: typeof wpCfg.refreshUrl === 'string' ? wpCfg.refreshUrl : ''
    };

    var globalSecrets = [];
    function trackSecret(val) {
      if (typeof val === 'string' && val.length >= 6 && globalSecrets.indexOf(val) < 0) {
        globalSecrets.push(val);
      }
    }
    if (config.nonce) trackSecret(config.nonce);

    var state = {
      catalog: { courses: [] },
      videos: {}
    };

    var bootstrapEl = root.querySelector('#cas-bd-bootstrap');
    if (bootstrapEl && bootstrapEl.textContent) {
      try {
        var parsedBoot = JSON.parse(bootstrapEl.textContent);
        if (parsedBoot && typeof parsedBoot === 'object') {
          if (parsedBoot.catalog && Array.isArray(parsedBoot.catalog.courses)) {
            state.catalog = parsedBoot.catalog;
          }
          if (parsedBoot.videos && typeof parsedBoot.videos === 'object') {
            state.videos = parsedBoot.videos;
          }
          if (!config.refreshUrl && typeof parsedBoot.refreshUrl === 'string') {
            config.refreshUrl = parsedBoot.refreshUrl;
          }
        }
      } catch (e) {}
    }

    var tabs = Array.prototype.slice.call(root.querySelectorAll('[data-cas-filter]'));
    var searchInput = root.querySelector('#cas-bd-search');
    var tbody = root.querySelector('#cas-bd-tbody');
    var emptyFilter = root.querySelector('#cas-bd-empty-filter');
    var colToggleBtn = root.querySelector('#cas-bd-col-toggle');
    var colPopover = root.querySelector('#cas-bd-col-popover');
    var colCheckboxes = Array.prototype.slice.call(root.querySelectorAll('[data-cas-col-toggle]'));
    var refreshedEl = root.querySelector('#cas-bd-refreshed');

    var activeFilter = 'all';
    var searchQuery = '';

    function getRows() {
      return Array.prototype.slice.call(root.querySelectorAll('#cas-bd-tbody tr.cas-bd-row'));
    }

    function bindThumbFallbacks(scope) {
      Array.prototype.forEach.call((scope || root).querySelectorAll('.cas-bd-thumb-img'), function (img) {
        if (img.complete && img.naturalWidth === 0) {
          img.hidden = true;
        }
        img.addEventListener('error', function () {
          img.hidden = true;
        });
      });
    }
    bindThumbFallbacks(root);

    function applyFilterAndSearch() {
      var rows = getRows();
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

    // Clipboard helper with textarea fallback.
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

    function copyTextWithFallback(text, onDone) {
      if (typeof navigator !== 'undefined' && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        navigator.clipboard.writeText(text).then(function () {
          if (onDone) onDone(true);
        }).catch(function () {
          var ok = fallbackCopy(text);
          if (onDone) onDone(ok);
        });
      } else {
        var ok = fallbackCopy(text);
        if (onDone) onDone(ok);
      }
    }

    function bindCopyButtons(scope) {
      Array.prototype.forEach.call((scope || root).querySelectorAll('[data-copy-guid]'), function (btn) {
        btn.addEventListener('click', function () {
          var guid = btn.getAttribute('data-copy-guid') || '';
          if (!guid) return;
          copyTextWithFallback(guid, function (ok) {
            if (!ok) return;
            var prev = btn.textContent;
            btn.textContent = 'Copied';
            setTimeout(function () { btn.textContent = prev; }, 1600);
          });
        });
      });
    }
    bindCopyButtons(root);

    // Shared modal accessibility helpers.
    function isHiddenInTree(el, stopAt) {
      var cur = el;
      while (cur && cur !== stopAt) {
        if (cur.hidden) return true;
        cur = cur.parentNode;
      }
      return false;
    }

    function getModalFocusable(container) {
      if (!container) return [];
      var seen = [];
      try {
        var combined = container.querySelectorAll('button, a[href], input, select, textarea, [tabindex]');
        if (combined && combined.length) {
          seen = Array.prototype.slice.call(combined);
        }
      } catch (e) {}
      if (!seen.length) {
        var selectors = ['button', 'a[href]', 'input', 'select', 'textarea', '[tabindex]'];
        selectors.forEach(function (sel) {
          try {
            var list = container.querySelectorAll(sel);
            Array.prototype.forEach.call(list, function (el) {
              if (seen.indexOf(el) === -1) seen.push(el);
            });
          } catch (e) {}
        });
      }
      return seen.filter(function (el) {
        if (!el || el.disabled || isHiddenInTree(el, container)) return false;
        var ti = typeof el.getAttribute === 'function' ? el.getAttribute('tabindex') : null;
        if (ti === '-1') return false;
        return true;
      });
    }

    // Shared catalog & select helpers.
    function getCourses() {
      return (state.catalog && Array.isArray(state.catalog.courses)) ? state.catalog.courses : [];
    }

    function findCourseById(id) {
      var num = Number(id) || 0;
      var list = getCourses();
      for (var i = 0; i < list.length; i++) {
        if (Number(list[i].id) === num) return list[i];
      }
      return null;
    }

    function findLessonInfo(courseId, lessonId) {
      var c = findCourseById(courseId);
      if (!c || !Array.isArray(c.topics)) return null;
      var lid = Number(lessonId) || 0;
      for (var i = 0; i < c.topics.length; i++) {
        var lessons = c.topics[i].lessons || [];
        for (var j = 0; j < lessons.length; j++) {
          if (Number(lessons[j].id) === lid) {
            return { course: c, topic: c.topics[i], lesson: lessons[j] };
          }
        }
      }
      return null;
    }

    function getVideoByGuid(guid) {
      return (state.videos && state.videos[guid]) ? state.videos[guid] : null;
    }

    function formatSlotLabel(slot) {
      if (!slot) return '';
      if (slot.role === 'highlights' || slot.post_type === 'courses') {
        return (slot.course_title || ('Course #' + slot.post_id)) + ' (Course Highlights)';
      }
      var cName = slot.course_title || '';
      var lName = slot.lesson_title || ('Lesson #' + slot.post_id);
      return cName ? (cName + ' — ' + lName) : lName;
    }

    function clearSelect(sel) {
      if (!sel) return;
      while (sel.children && sel.children.length) {
        sel.removeChild(sel.children[0]);
      }
      sel.innerHTML = '';
      sel.value = '';
    }

    function makeOption(value, label, selected) {
      var opt = document.createElement('option');
      opt.value = String(value);
      opt.textContent = label;
      if (selected) {
        opt.selected = true;
        if (typeof opt.setAttribute === 'function') opt.setAttribute('selected', 'selected');
      }
      return opt;
    }

    function populateCoursesInto(selectEl, preferredCourseId, preferWithTopics) {
      if (!selectEl) return 0;
      clearSelect(selectEl);
      var courses = getCourses();
      if (!courses.length) {
        selectEl.appendChild(makeOption('', 'No editable courses available', true));
        selectEl.value = '';
        return 0;
      }
      var chosenId = 0;
      for (var i = 0; i < courses.length; i++) {
        if (Number(courses[i].id) === Number(preferredCourseId)) {
          chosenId = Number(courses[i].id);
          break;
        }
      }
      if (!chosenId && preferWithTopics) {
        for (var k = 0; k < courses.length; k++) {
          if (courses[k].topics && courses[k].topics.length) {
            chosenId = Number(courses[k].id);
            break;
          }
        }
      }
      if (!chosenId) chosenId = Number(courses[0].id);

      courses.forEach(function (c) {
        var label = c.title + (c.status_short ? ' (' + c.status_short + ')' : '');
        selectEl.appendChild(makeOption(c.id, label, Number(c.id) === chosenId));
      });
      selectEl.value = String(chosenId);
      return chosenId;
    }

    function populateLessonsInto(selectEl, courseId, preferredLessonId, currentVideoGuid) {
      if (!selectEl) return 0;
      clearSelect(selectEl);
      var course = findCourseById(courseId);
      if (!course || !Array.isArray(course.topics) || !course.topics.length) {
        selectEl.appendChild(makeOption('', 'No lessons in this course', true));
        selectEl.value = '';
        return 0;
      }
      var firstLessonId = 0;
      var chosenLessonId = 0;
      course.topics.forEach(function (t) {
        (t.lessons || []).forEach(function (l) {
          if (!firstLessonId) firstLessonId = Number(l.id);
          if (Number(l.id) === Number(preferredLessonId)) chosenLessonId = Number(l.id);
        });
      });
      if (!chosenLessonId) chosenLessonId = firstLessonId;

      course.topics.forEach(function (t) {
        var lessons = t.lessons || [];
        if (!lessons.length) return;
        var grp = document.createElement('optgroup');
        if (typeof grp.setAttribute === 'function') grp.setAttribute('label', t.title);
        grp.label = t.title;
        lessons.forEach(function (l) {
          var tags = [];
          if (l.status_short) tags.push(l.status_short);
          if (l.video_guid) {
            if (currentVideoGuid && l.video_guid === currentVideoGuid) {
              tags.push('current');
            } else {
              tags.push('has video' + (l.video_title ? ': ' + l.video_title : ''));
            }
          }
          var text = l.title + (tags.length ? ' [' + tags.join(' · ') + ']' : '');
          grp.appendChild(makeOption(l.id, text, Number(l.id) === chosenLessonId));
        });
        selectEl.appendChild(grp);
      });
      selectEl.value = chosenLessonId ? String(chosenLessonId) : '';
      return chosenLessonId;
    }

    function populateHighlightsInto(selectEl, preferredCourseId, currentVideoGuid) {
      if (!selectEl) return 0;
      clearSelect(selectEl);
      var courses = getCourses();
      if (!courses.length) {
        selectEl.appendChild(makeOption('', 'No editable courses available', true));
        selectEl.value = '';
        return 0;
      }
      var chosenId = 0;
      for (var i = 0; i < courses.length; i++) {
        if (Number(courses[i].id) === Number(preferredCourseId)) {
          chosenId = Number(courses[i].id);
          break;
        }
      }
      if (!chosenId) chosenId = Number(courses[0].id);

      courses.forEach(function (c) {
        var tags = [];
        if (c.status_short) tags.push(c.status_short);
        if (c.highlights_guid) {
          if (currentVideoGuid && c.highlights_guid === currentVideoGuid) {
            tags.push('current Highlights');
          } else {
            tags.push('has Highlights' + (c.highlights_title ? ': ' + c.highlights_title : ''));
          }
        }
        var label = c.title + (tags.length ? ' [' + tags.join(' · ') + ']' : '');
        selectEl.appendChild(makeOption(c.id, label, Number(c.id) === chosenId));
      });
      selectEl.value = String(chosenId);
      return chosenId;
    }

    // -----------------------------------------------------------------------
    // REST API Helper
    // -----------------------------------------------------------------------
    function apiRequest(path, body) {
      if (!config.restRoot || typeof fetch !== 'function') {
        var noApi = new Error('Dashboard API is unavailable on this page.');
        noApi.status = 0;
        noApi.code = 'unavailable';
        return Promise.reject(noApi);
      }
      var opts = {
        method: body === undefined ? 'GET' : 'POST',
        credentials: 'same-origin',
        headers: { 'X-WP-Nonce': config.nonce }
      };
      if (body !== undefined) {
        opts.headers['Content-Type'] = 'application/json';
        opts.body = JSON.stringify(body);
      }
      return fetch(config.restRoot + path, opts).then(function (resp) {
        return resp.json().catch(function () { return null; }).then(function (data) {
          if (!resp.ok || !data || data.ok === false) {
            var code = data && data.code ? String(data.code) : '';
            var msg = (data && data.message) || 'The server request could not be completed.';
            var err = new Error(msg);
            err.status = resp.status || 0;
            err.code = code;
            err.data = data && data.data ? data.data : {};
            throw err;
          }
          return data;
        });
      });
    }

    function formatApiErrorLog(err, secrets) {
      if (err && isSessionError(err.status, err.code)) {
        var sCode = err.status ? ('HTTP ' + err.status) : 'HTTP 403';
        var wCode = err.code ? (' (' + sanitizeText(err.code, secrets, 60) + ')') : '';
        return sCode + wCode + ': Session expired or nonce invalid — reload required';
      }
      var prefix = err && err.status ? ('HTTP ' + err.status) : 'Network error';
      var code = err && err.code ? (' (' + sanitizeText(err.code, secrets, 60) + ')') : '';
      var msg = err && err.message ? (': ' + sanitizeText(err.message, secrets, 180)) : '';
      return prefix + code + msg;
    }

    // -----------------------------------------------------------------------
    // Unified Bottom-Right Activity & Uploads Drawer + Safe sessionStorage
    // -----------------------------------------------------------------------
    var drawerEl = root.querySelector('#cas-bd-activity-drawer');
    var drawerDotEl = root.querySelector('#cas-bd-drawer-dot');
    var drawerSummaryEl = root.querySelector('#cas-bd-drawer-summary');
    var drawerClearBtn = root.querySelector('#cas-bd-drawer-clear');
    var drawerToggleBtn = root.querySelector('#cas-bd-drawer-toggle');
    var drawerCloseBtn = root.querySelector('#cas-bd-drawer-close');
    var drawerBodyEl = root.querySelector('#cas-bd-drawer-body');
    var drawerListEl = root.querySelector('#cas-bd-drawer-list');

    var drawerItems = [];
    var drawerMinimized = false;
    var drawerClosed = false;
    var itemSeq = 0;

    function isUploadActiveStage(stage) {
      return stage === 'queued' || stage === 'preparing' || stage === 'uploading' || stage === 'paused' || stage === 'retrying' || stage === 'encoding' || stage === 'linking';
    }

    function isUploadTransferring(stage) {
      return stage === 'preparing' || stage === 'uploading' || stage === 'paused' || stage === 'retrying';
    }

    function isUploadInFlight(item) {
      return item && item.kind === 'upload' && isUploadActiveStage(item.stage);
    }

    function needsBeforeUnloadWarning() {
      for (var i = 0; i < drawerItems.length; i++) {
        var it = drawerItems[i];
        if (it.kind !== 'upload') continue;
        if (isUploadTransferring(it.stage)) return true;
        if (it.stage === 'encoding' && !it.received) return true;
      }
      return false;
    }

    var beforeUnloadBound = false;
    function onBeforeUnload(e) {
      if (!needsBeforeUnloadWarning()) return;
      if (e && typeof e.preventDefault === 'function') e.preventDefault();
      if (e) e.returnValue = '';
      return '';
    }

    function syncBeforeUnload() {
      if (typeof window === 'undefined' || typeof window.addEventListener !== 'function') return;
      var shouldWarn = needsBeforeUnloadWarning();
      if (shouldWarn && !beforeUnloadBound) {
        window.addEventListener('beforeunload', onBeforeUnload);
        beforeUnloadBound = true;
      } else if (!shouldWarn && beforeUnloadBound && typeof window.removeEventListener === 'function') {
        window.removeEventListener('beforeunload', onBeforeUnload);
        beforeUnloadBound = false;
      }
    }

    function stageDisplayLabel(item) {
      switch (item.stage) {
        case 'queued': return 'Queued';
        case 'preparing': return 'Preparing…';
        case 'uploading': return 'Uploading';
        case 'paused': return 'Paused';
        case 'retrying': return 'Retrying…';
        case 'encoding':
          return item.encodeProgress > 0 && item.encodeProgress < 100
            ? 'Encoding on Bunny (' + item.encodeProgress + '%)'
            : 'Encoding on Bunny';
        case 'linking': return 'Linking…';
        case 'ready': return 'Ready';
        case 'action_needed': return 'Ready (Action needed)';
        case 'failed': return 'Failed';
        case 'cancelled': return 'Cancelled';
        default: return 'Uploading';
      }
    }

    function savePersistedActivity() {
      try {
        if (typeof window === 'undefined' || !window.sessionStorage) return;
        var settled = [];
        for (var i = 0; i < drawerItems.length; i++) {
          var it = drawerItems[i];
          if (isUploadInFlight(it)) continue;
          if (it.kind === 'activity') {
            settled.push({
              id: it.id,
              kind: 'activity',
              tone: it.tone || 'success',
              badge: sanitizeText(it.badge || 'Updated', globalSecrets, 40),
              title: sanitizeText(it.title || '', globalSecrets, 160),
              dest: sanitizeText(it.dest || '', globalSecrets, 180),
              note: sanitizeText(it.note || '', globalSecrets, 220),
              time: sanitizeText(it.time || '', globalSecrets, 16),
              guid: it.guid ? sanitizeText(it.guid, globalSecrets, 40) : ''
            });
          } else if (it.kind === 'upload') {
            var tone = it.stage === 'ready' ? 'success' : (it.stage === 'action_needed' ? 'warn' : (it.stage === 'failed' ? 'error' : 'neutral'));
            settled.push({
              id: it.id,
              kind: 'activity',
              tone: tone,
              badge: sanitizeText(stageDisplayLabel(it), globalSecrets, 40),
              title: sanitizeText(it.title || '', globalSecrets, 160),
              dest: sanitizeText(it.destSummary || '', globalSecrets, 180),
              note: sanitizeText(it.note || '', globalSecrets, 220),
              time: sanitizeText(it.time || '', globalSecrets, 16),
              guid: it.guid ? sanitizeText(it.guid, globalSecrets, 40) : '',
              actionNeeded: it.stage === 'action_needed'
            });
          }
          if (settled.length >= MAX_PERSISTED_ACTIVITY) break;
        }
        if (settled.length) {
          window.sessionStorage.setItem(ACTIVITY_STORAGE_KEY, JSON.stringify(settled));
        } else {
          window.sessionStorage.removeItem(ACTIVITY_STORAGE_KEY);
        }
      } catch (e) {}
    }

    function loadPersistedActivity() {
      try {
        if (typeof window === 'undefined' || !window.sessionStorage) return;
        var raw = window.sessionStorage.getItem(ACTIVITY_STORAGE_KEY);
        if (!raw) return;
        var parsed = JSON.parse(raw);
        if (!Array.isArray(parsed) || !parsed.length) return;
        parsed.slice(0, MAX_PERSISTED_ACTIVITY).forEach(function (rec) {
          if (!rec || typeof rec !== 'object') return;
          drawerItems.push({
            id: rec.id || ('act-' + (++itemSeq)),
            kind: 'activity',
            tone: rec.tone || 'success',
            badge: sanitizeText(rec.badge || 'Updated', globalSecrets, 40),
            title: sanitizeText(rec.title || '', globalSecrets, 160),
            dest: sanitizeText(rec.dest || '', globalSecrets, 180),
            note: sanitizeText(rec.note || '', globalSecrets, 220),
            time: sanitizeText(rec.time || '', globalSecrets, 16),
            guid: rec.guid ? sanitizeText(rec.guid, globalSecrets, 40) : '',
            actionNeeded: !!rec.actionNeeded
          });
        });
      } catch (e) {}
    }

    function countActiveUploads() {
      var uploading = 0;
      var encoding = 0;
      var queued = 0;
      var paused = 0;
      var totalActive = 0;
      var activeUploadItem = null;
      drawerItems.forEach(function (it) {
        if (it.kind !== 'upload') return;
        if (!isUploadActiveStage(it.stage)) return;
        totalActive++;
        if (it.stage === 'queued') queued++;
        else if (it.stage === 'paused') { paused++; if (!activeUploadItem) activeUploadItem = it; }
        else if (it.stage === 'encoding' || it.stage === 'linking') { encoding++; if (!activeUploadItem) activeUploadItem = it; }
        else { uploading++; activeUploadItem = it; }
      });
      return {
        uploading: uploading,
        encoding: encoding,
        queued: queued,
        paused: paused,
        totalActive: totalActive,
        activeItem: activeUploadItem
      };
    }

    function countSettledItems() {
      var n = 0;
      drawerItems.forEach(function (it) {
        if (!isUploadInFlight(it)) n++;
      });
      return n;
    }

    function updateDrawerHeader() {
      if (!drawerEl) return;
      var counts = countActiveUploads();
      var settledCount = countSettledItems();
      var hasError = drawerItems.some(function (it) { return it.tone === 'error' || it.stage === 'failed'; });
      var hasWarn = drawerItems.some(function (it) { return it.tone === 'warn' || it.stage === 'action_needed' || it.stage === 'retrying' || it.stage === 'paused'; });

      if (drawerDotEl) {
        drawerDotEl.classList.toggle('is-active', counts.totalActive > 0);
        drawerDotEl.classList.toggle('is-error', counts.totalActive === 0 && hasError);
        drawerDotEl.classList.toggle('is-warn', counts.totalActive === 0 && !hasError && hasWarn);
      }

      if (drawerSummaryEl) {
        var summaryText = 'Activity';
        if (drawerMinimized && counts.activeItem) {
          var ai = counts.activeItem;
          if (ai.stage === 'uploading' || ai.stage === 'retrying') {
            var spd = formatSpeed(ai.emaSpeedBps);
            summaryText = 'Uploading · ' + ai.percent + '%' + (spd ? ' · ' + spd : '');
          } else if (ai.stage === 'paused') {
            summaryText = 'Paused · ' + ai.percent + '%';
          } else if (ai.stage === 'encoding') {
            summaryText = 'Encoding' + (ai.encodeProgress > 0 ? ' · ' + ai.encodeProgress + '%' : '…');
          } else if (ai.stage === 'linking') {
            summaryText = 'Linking…';
          } else {
            summaryText = 'Preparing upload…';
          }
        } else if (counts.totalActive > 0) {
          var parts = [];
          if (counts.uploading > 0) parts.push(counts.uploading + ' uploading');
          if (counts.paused > 0) parts.push(counts.paused + ' paused');
          if (counts.encoding > 0) parts.push(counts.encoding + ' encoding');
          if (counts.queued > 0) parts.push(counts.queued + ' queued');
          summaryText = 'Activity · ' + parts.join(', ');
        } else if (settledCount > 0) {
          summaryText = 'Activity · ' + settledCount + (settledCount === 1 ? ' update' : ' updates');
        }
        drawerSummaryEl.textContent = summaryText;
      }

      if (drawerClearBtn) {
        drawerClearBtn.hidden = settledCount === 0;
      }
      if (drawerCloseBtn) {
        drawerCloseBtn.disabled = counts.totalActive > 0;
        drawerCloseBtn.setAttribute('title', counts.totalActive > 0 ? 'Finish or cancel active uploads before closing' : 'Close');
      }
      if (drawerToggleBtn) {
        drawerToggleBtn.setAttribute('aria-expanded', drawerMinimized ? 'false' : 'true');
        drawerToggleBtn.setAttribute('aria-label', drawerMinimized ? 'Expand activity drawer' : 'Minimize activity drawer');
        drawerToggleBtn.textContent = drawerMinimized ? '+' : '−';
      }
      drawerEl.classList.toggle('is-minimized', drawerMinimized);
      if (drawerBodyEl) {
        drawerBodyEl.hidden = drawerMinimized;
      }

      if (drawerItems.length === 0) {
        drawerEl.hidden = true;
      } else if (!drawerClosed || counts.totalActive > 0) {
        drawerClosed = false;
        drawerEl.hidden = false;
      }

      syncBeforeUnload();
    }

    function buildUploadCopyLog(item) {
      var lines = [
        '=== CAS Bunny Video Dashboard Upload Log ===',
        'Timestamp: ' + new Date().toISOString(),
        'Title: ' + item.title,
        'Destination: ' + item.destSummary
      ];
      if (item.fileMeta) {
        lines.push('File: ' + item.fileMeta.name + ' (' + formatBytes(item.fileMeta.size) + ', ' + item.fileMeta.size + ' bytes, ' + (item.fileMeta.type || 'unknown') + ')');
      }
      if (item.jobId) lines.push('Job: ' + String(item.jobId).slice(0, 8));
      if (item.guid) lines.push('Video ID: …' + String(item.guid).slice(-8));
      lines.push('---');
      (item.logs || []).forEach(function (entry) {
        lines.push('[' + entry.time + '] ' + entry.text);
      });
      return lines.map(function (l) { return sanitizeText(l, globalSecrets, 400); }).join('\n');
    }

    function addUploadLog(item, text, level) {
      var clean = sanitizeText(text, globalSecrets, 300);
      var entry = {
        time: formatLogTime(new Date()),
        text: clean,
        level: level || 'info'
      };
      item.logs = (item.logs || []).concat([entry]);
      if (item.logs.length > MAX_LOG_ENTRIES) {
        item.logs = item.logs.slice(item.logs.length - MAX_LOG_ENTRIES);
      }
      if (level === 'warn' || level === 'error') {
        item.logOpen = true;
      }
    }

    function updateUploadTelemetryDom(item) {
      var refs = item._dom;
      if (!refs) return;
      var stageText = stageDisplayLabel(item);
      if (refs.stageEl) {
        refs.stageEl.textContent = stageText;
      }
      var pctVal = item.stage === 'encoding' ? item.encodeProgress : (item.stage === 'ready' ? 100 : item.percent);
      if (refs.pctEl) {
        refs.pctEl.textContent = item.stage === 'queued' ? '' : (pctVal + '%');
      }
      if (refs.trackEl) {
        var indet = item.stage === 'preparing' || item.stage === 'linking' || (item.stage === 'encoding' && item.encodeProgress === 0);
        refs.trackEl.classList.toggle('is-indeterminate', indet);
        refs.trackEl.setAttribute('aria-valuenow', String(pctVal));
        refs.trackEl.setAttribute('aria-label', stageText);
      }
      if (refs.fillEl) {
        refs.fillEl.style.width = pctVal + '%';
      }
      if (refs.telemetryEl) {
        var total = item.fileMeta ? item.fileMeta.size : 0;
        var transferred = item.bytesUploaded || 0;
        var parts = [];
        if (item.stage === 'uploading' || item.stage === 'paused' || item.stage === 'retrying') {
          parts.push(formatBytes(transferred) + ' / ' + formatBytes(total));
          var spd = item.stage === 'paused' ? 'Paused' : formatSpeed(item.emaSpeedBps);
          if (spd) parts.push(spd);
          if (item.stage !== 'paused') {
            parts.push(formatEta(Math.max(0, total - transferred), item.emaSpeedBps));
          }
        } else if (item.stage === 'queued') {
          parts.push(formatBytes(total) + ' · Waiting for current upload');
        } else if (item.stage === 'preparing') {
          parts.push(formatBytes(total) + ' · Requesting upload session');
        } else if (item.stage === 'encoding') {
          parts.push(formatBytes(total) + ' uploaded · ' + (item.received ? 'Bunny confirmed receipt' : 'Confirming handoff…'));
        } else if (item.stage === 'linking') {
          parts.push('Attaching Ready video to destination…');
        } else if (item.stage === 'ready') {
          parts.push(formatBytes(total) + ' · Complete');
        }
        refs.telemetryEl.textContent = parts.join(' · ');
      }
      if (refs.logToggleBtn) {
        refs.logToggleBtn.textContent = 'Log (' + (item.logs ? item.logs.length : 0) + ')';
        refs.logToggleBtn.setAttribute('aria-expanded', item.logOpen ? 'true' : 'false');
      }
      if (refs.logWrap) {
        refs.logWrap.hidden = !item.logOpen;
      }
      if (refs.logEntriesEl && item.logOpen) {
        while (refs.logEntriesEl.children && refs.logEntriesEl.children.length) {
          refs.logEntriesEl.removeChild(refs.logEntriesEl.children[0]);
        }
        (item.logs || []).forEach(function (lg) {
          var cls = 'cas-bd-up-log-line' + (lg.level === 'error' ? ' is-error' : (lg.level === 'warn' ? ' is-warn' : ''));
          refs.logEntriesEl.appendChild(makeNode('div', { class: cls }, '[' + lg.time + '] ' + lg.text));
        });
      }
      updateDrawerHeader();
    }

    function removeDrawerItem(itemId) {
      drawerItems = drawerItems.filter(function (it) { return it.id !== itemId; });
      savePersistedActivity();
      renderDrawer();
    }

    function openAssignForGuid(guid, triggerBtn) {
      if (!guid) return;
      if (getVideoByGuid(guid)) {
        openAssocModal(guid, triggerBtn);
        return;
      }
      fetchFreshInventoryQuietly().then(function () {
        if (getVideoByGuid(guid)) {
          openAssocModal(guid, triggerBtn);
        }
      });
    }

    function renderUploadCard(item) {
      var settled = !isUploadInFlight(item);
      var cardTone = item.stage === 'failed' ? 'error' : ((item.stage === 'action_needed' || item.stage === 'retrying' || item.stage === 'paused') ? 'warn' : (item.stage === 'ready' ? 'success' : 'active'));
      var cardClass = 'cas-bd-drawer-item cas-bd-drawer-item--upload' + (cardTone === 'warn' ? ' cas-bd-drawer-item--warn' : (cardTone === 'error' ? ' cas-bd-drawer-item--error' : ''));
      var card = makeNode('div', { class: cardClass, role: 'listitem', 'data-cas-drawer-item': item.id, 'data-cas-upload-stage': item.stage });

      var top = makeNode('div', { class: 'cas-bd-drawer-item-top' });
      var main = makeNode('div', { class: 'cas-bd-drawer-item-main' });
      var dotCls = 'cas-bd-item-dot cas-bd-item-dot--' + (cardTone === 'active' ? 'active' : cardTone);
      main.appendChild(makeNode('span', { class: dotCls, 'aria-hidden': 'true' }));

      var titles = makeNode('div', { class: 'cas-bd-drawer-item-titles' });
      titles.appendChild(makeNode('span', { class: 'cas-bd-drawer-item-title' }, item.title));
      titles.appendChild(makeNode('span', { class: 'cas-bd-drawer-dest' }, '→ ' + item.destSummary));
      main.appendChild(titles);
      top.appendChild(main);

      var right = makeNode('div', { class: 'cas-bd-drawer-right' });
      right.appendChild(makeNode('span', { class: 'cas-bd-drawer-time' }, item.time || ''));
      if (settled) {
        var dismissBtn = makeNode('button', {
          type: 'button',
          class: 'cas-bd-drawer-dismiss',
          'data-cas-drawer-dismiss': item.id,
          'aria-label': 'Dismiss ' + item.title
        }, '×');
        dismissBtn.addEventListener('click', function () {
          removeDrawerItem(item.id);
        });
        right.appendChild(dismissBtn);
      }
      top.appendChild(right);
      card.appendChild(top);

      // Stage + % row
      var stageRow = makeNode('div', { class: 'cas-bd-up-stage-row' });
      var stageMod = item.stage === 'ready' ? 'ready' : (item.stage === 'action_needed' || item.stage === 'paused' || item.stage === 'retrying' ? 'warn' : (item.stage === 'failed' ? 'error' : (item.stage === 'cancelled' || item.stage === 'queued' ? 'muted' : '')));
      var stageEl = makeNode('span', { class: 'cas-bd-up-stage' + (stageMod ? ' cas-bd-up-stage--' + stageMod : ''), 'data-cas-up-stage': '' }, stageDisplayLabel(item));
      var pctVal = item.stage === 'encoding' ? item.encodeProgress : (item.stage === 'ready' ? 100 : item.percent);
      var pctEl = makeNode('span', { class: 'cas-bd-up-pct', 'data-cas-up-pct': '' }, item.stage === 'queued' ? '' : (pctVal + '%'));
      stageRow.appendChild(stageEl);
      stageRow.appendChild(pctEl);
      card.appendChild(stageRow);

      // Progress bar (shown unless cancelled)
      var trackEl = null;
      var fillEl = null;
      if (item.stage !== 'cancelled') {
        var indet = item.stage === 'preparing' || item.stage === 'linking' || (item.stage === 'encoding' && item.encodeProgress === 0);
        trackEl = makeNode('div', {
          class: 'cas-bd-up-track' + (indet ? ' is-indeterminate' : ''),
          role: 'progressbar',
          'aria-valuemin': '0',
          'aria-valuemax': '100',
          'aria-valuenow': String(pctVal),
          'aria-label': stageDisplayLabel(item)
        });
        var fillMod = item.stage === 'ready' ? 'ready' : (item.stage === 'action_needed' || item.stage === 'paused' || item.stage === 'retrying' ? 'warn' : (item.stage === 'failed' ? 'error' : ''));
        fillEl = makeNode('div', { class: 'cas-bd-up-fill' + (fillMod ? ' cas-bd-up-fill--' + fillMod : '') });
        fillEl.style.width = pctVal + '%';
        trackEl.appendChild(fillEl);
        card.appendChild(trackEl);
      }

      // Live telemetry strip
      var telemetryEl = makeNode('div', { class: 'cas-bd-up-telemetry', 'data-cas-up-telemetry': '' });
      card.appendChild(telemetryEl);

      // Optional outcome/error note
      if (item.note) {
        card.appendChild(makeNode('div', { class: 'cas-bd-drawer-note' + (item.stage === 'failed' ? ' cas-bd-drawer-note--error' : '') }, item.note));
      }

      // Controls row: per-item actions on left, Log (N) + Copy log on right
      var actionsRow = makeNode('div', { class: 'cas-bd-up-actions' });
      var leftBtns = makeNode('div', { class: 'cas-bd-up-btn-group' });
      var rightBtns = makeNode('div', { class: 'cas-bd-up-btn-group' });

      if (item.stage === 'queued') {
        var removeBtn = makeNode('button', { type: 'button', class: 'cas-bd-mini-btn cas-bd-mini-btn--danger', 'data-cas-up-action': 'remove' }, 'Remove');
        removeBtn.addEventListener('click', function () {
          removeDrawerItem(item.id);
        });
        leftBtns.appendChild(removeBtn);
      }
      if (item.stage === 'uploading' || item.stage === 'retrying') {
        var pauseBtn = makeNode('button', { type: 'button', class: 'cas-bd-mini-btn', 'data-cas-up-action': 'pause' }, 'Pause');
        pauseBtn.addEventListener('click', function () { pauseUploadItem(item); });
        leftBtns.appendChild(pauseBtn);
      }
      if (item.stage === 'paused') {
        var resumeBtn = makeNode('button', { type: 'button', class: 'cas-bd-mini-btn cas-bd-mini-btn--primary', 'data-cas-up-action': 'resume' }, 'Resume');
        resumeBtn.addEventListener('click', function () { resumeUploadItem(item); });
        leftBtns.appendChild(resumeBtn);
      }
      if (item.stage === 'encoding') {
        var checkBtn = makeNode('button', { type: 'button', class: 'cas-bd-mini-btn', 'data-cas-up-action': 'check' }, 'Check status');
        checkBtn.addEventListener('click', function () { pollUploadItem(item, true); });
        leftBtns.appendChild(checkBtn);
      }
      if (item.stage === 'preparing' || item.stage === 'uploading' || item.stage === 'paused' || item.stage === 'retrying' || item.stage === 'encoding') {
        var cancelBtn = makeNode('button', { type: 'button', class: 'cas-bd-mini-btn cas-bd-mini-btn--danger', 'data-cas-up-action': 'cancel' }, 'Cancel');
        cancelBtn.addEventListener('click', function () { cancelUploadItem(item); });
        leftBtns.appendChild(cancelBtn);
      }
      if (item.stage === 'action_needed' && item.guid) {
        var assignNowBtn = makeNode('button', { type: 'button', class: 'cas-bd-mini-btn cas-bd-mini-btn--primary', 'data-cas-up-action': 'assign-now', 'data-guid': item.guid }, 'Assign now');
        assignNowBtn.addEventListener('click', function () { openAssignForGuid(item.guid, assignNowBtn); });
        leftBtns.appendChild(assignNowBtn);
      }
      if (item.sessionExpired) {
        var reloadBtn = makeNode('button', { type: 'button', class: 'cas-bd-mini-btn cas-bd-mini-btn--primary', 'data-cas-up-action': 'reload' }, 'Reload page');
        reloadBtn.addEventListener('click', function () {
          if (window.location && typeof window.location.reload === 'function') window.location.reload();
        });
        leftBtns.appendChild(reloadBtn);
      }

      var logToggleBtn = makeNode('button', {
        type: 'button',
        class: 'cas-bd-mini-btn',
        'data-cas-up-log-toggle': item.id,
        'aria-expanded': item.logOpen ? 'true' : 'false'
      }, 'Log (' + (item.logs ? item.logs.length : 0) + ')');
      logToggleBtn.addEventListener('click', function () {
        item.logOpen = !item.logOpen;
        updateUploadTelemetryDom(item);
      });
      rightBtns.appendChild(logToggleBtn);

      var copyLogBtn = makeNode('button', {
        type: 'button',
        class: 'cas-bd-mini-btn',
        'data-cas-up-log-copy': item.id,
        disabled: !item.logs || item.logs.length === 0
      }, 'Copy log');
      copyLogBtn.addEventListener('click', function () {
        var txt = buildUploadCopyLog(item);
        copyTextWithFallback(txt, function (ok) {
          copyLogBtn.textContent = ok ? 'Copied' : 'Copy failed';
          setTimeout(function () { copyLogBtn.textContent = 'Copy log'; }, 1800);
        });
      });
      rightBtns.appendChild(copyLogBtn);

      actionsRow.appendChild(leftBtns);
      actionsRow.appendChild(rightBtns);
      card.appendChild(actionsRow);

      // Collapsible Log Box
      var logWrap = makeNode('div', { class: 'cas-bd-up-log', 'data-cas-up-log': item.id, hidden: !item.logOpen });
      var logEntriesEl = makeNode('div', { class: 'cas-bd-up-log-entries', role: 'log', 'aria-live': 'off' });
      logWrap.appendChild(logEntriesEl);
      card.appendChild(logWrap);

      item._dom = {
        card: card,
        stageEl: stageEl,
        pctEl: pctEl,
        trackEl: trackEl,
        fillEl: fillEl,
        telemetryEl: telemetryEl,
        logToggleBtn: logToggleBtn,
        copyLogBtn: copyLogBtn,
        logWrap: logWrap,
        logEntriesEl: logEntriesEl
      };
      updateUploadTelemetryDom(item);
      return card;
    }

    function renderActivityCard(item) {
      var tone = item.tone || 'success';
      var cardClass = 'cas-bd-drawer-item cas-bd-drawer-item--activity' + (tone === 'warn' ? ' cas-bd-drawer-item--warn' : (tone === 'error' ? ' cas-bd-drawer-item--error' : ''));
      var card = makeNode('div', { class: cardClass, role: 'listitem', 'data-cas-drawer-item': item.id, 'data-cas-activity-tone': tone });

      var top = makeNode('div', { class: 'cas-bd-drawer-item-top' });
      var main = makeNode('div', { class: 'cas-bd-drawer-item-main' });
      var dotCls = 'cas-bd-item-dot cas-bd-item-dot--' + (tone === 'error' ? 'error' : (tone === 'warn' ? 'warn' : (tone === 'neutral' ? 'active' : 'success')));
      main.appendChild(makeNode('span', { class: dotCls, 'aria-hidden': 'true' }));

      var titles = makeNode('div', { class: 'cas-bd-drawer-item-titles' });
      var heading = makeNode('div', { class: 'cas-bd-drawer-item-heading' });
      var badgeCls = 'cas-bd-drawer-badge cas-bd-drawer-badge--' + (tone === 'error' ? 'error' : (tone === 'warn' ? 'warn' : (tone === 'neutral' ? 'neutral' : 'success')));
      heading.appendChild(makeNode('span', { class: badgeCls }, item.badge || 'Updated'));
      if (item.title) {
        heading.appendChild(makeNode('span', { class: 'cas-bd-drawer-item-title' }, item.title));
      }
      titles.appendChild(heading);

      if (item.dest) {
        titles.appendChild(makeNode('span', { class: 'cas-bd-drawer-dest' }, item.dest));
      }
      if (item.note) {
        titles.appendChild(makeNode('span', { class: 'cas-bd-drawer-note' + (tone === 'error' ? ' cas-bd-drawer-note--error' : '') }, item.note));
      }
      main.appendChild(titles);
      top.appendChild(main);

      var right = makeNode('div', { class: 'cas-bd-drawer-right' });
      right.appendChild(makeNode('span', { class: 'cas-bd-drawer-time' }, item.time || ''));
      var dismissBtn = makeNode('button', {
        type: 'button',
        class: 'cas-bd-drawer-dismiss',
        'data-cas-drawer-dismiss': item.id,
        'aria-label': 'Dismiss ' + (item.title || item.badge || 'update')
      }, '×');
      dismissBtn.addEventListener('click', function () {
        removeDrawerItem(item.id);
      });
      right.appendChild(dismissBtn);
      top.appendChild(right);
      card.appendChild(top);

      if (item.actionNeeded && item.guid) {
        var footRow = makeNode('div', { class: 'cas-bd-up-actions' });
        var assignBtn = makeNode('button', { type: 'button', class: 'cas-bd-mini-btn cas-bd-mini-btn--primary', 'data-cas-up-action': 'assign-now', 'data-guid': item.guid }, 'Assign now');
        assignBtn.addEventListener('click', function () { openAssignForGuid(item.guid, assignBtn); });
        footRow.appendChild(assignBtn);
        card.appendChild(footRow);
      }

      return card;
    }

    function renderDrawer() {
      if (!drawerEl || !drawerListEl) return;
      while (drawerListEl.children && drawerListEl.children.length) {
        drawerListEl.removeChild(drawerListEl.children[0]);
      }
      drawerListEl.innerHTML = '';

      // Order: currently running/encoding uploads first, then queued uploads (FIFO), then settled uploads & activity updates.
      var runningList = [];
      var queuedList = [];
      var settledList = [];
      drawerItems.forEach(function (it) {
        if (isUploadInFlight(it)) {
          if (it.stage === 'queued') queuedList.unshift(it);
          else runningList.push(it);
        } else {
          settledList.push(it);
        }
      });

      runningList.forEach(function (it) {
        drawerListEl.appendChild(renderUploadCard(it));
      });
      queuedList.forEach(function (it) {
        drawerListEl.appendChild(renderUploadCard(it));
      });
      settledList.forEach(function (it) {
        drawerListEl.appendChild(it.kind === 'upload' ? renderUploadCard(it) : renderActivityCard(it));
      });

      updateDrawerHeader();
    }

    function addActivityItem(opts) {
      var item = {
        id: 'act-' + (++itemSeq) + '-' + Date.now(),
        kind: 'activity',
        tone: opts.tone || 'success',
        badge: opts.badge || 'Updated',
        title: opts.title || '',
        dest: opts.dest || '',
        note: opts.note || '',
        time: formatShortTime(new Date()),
        guid: opts.guid || '',
        actionNeeded: !!opts.actionNeeded
      };
      drawerItems.unshift(item);
      // Trim excess settled activity items beyond cap while keeping active uploads.
      var settledSeen = 0;
      drawerItems = drawerItems.filter(function (it) {
        if (isUploadInFlight(it)) return true;
        settledSeen++;
        return settledSeen <= MAX_PERSISTED_ACTIVITY;
      });
      drawerClosed = false;
      savePersistedActivity();
      renderDrawer();
      return item;
    }

    if (drawerClearBtn) {
      drawerClearBtn.addEventListener('click', function () {
        drawerItems = drawerItems.filter(function (it) { return isUploadInFlight(it); });
        savePersistedActivity();
        renderDrawer();
      });
    }
    if (drawerToggleBtn) {
      drawerToggleBtn.addEventListener('click', function () {
        drawerMinimized = !drawerMinimized;
        updateDrawerHeader();
      });
    }
    if (drawerCloseBtn) {
      drawerCloseBtn.addEventListener('click', function () {
        if (countActiveUploads().totalActive > 0) return;
        drawerClosed = true;
        if (drawerEl) drawerEl.hidden = true;
      });
    }

    loadPersistedActivity();
    if (drawerItems.length > 0) {
      renderDrawer();
    }

    // -----------------------------------------------------------------------
    // Spotlight Video Player Modal
    // -----------------------------------------------------------------------
    var spotlightModal = root.querySelector('#cas-bd-spotlight');
    var spotlightTitle = root.querySelector('#cas-bd-spotlight-title');
    var spotlightPlayer = root.querySelector('#cas-bd-spotlight-player');
    var spotlightLoading = root.querySelector('#cas-bd-spotlight-loading');
    var spotlightExpiry = root.querySelector('#cas-bd-spotlight-expiry');
    var lastSpotlightFocused = null;

    function setSpotlightMeta(key, value) {
      if (!spotlightModal) return;
      var el = spotlightModal.querySelector('[data-meta="' + key + '"]');
      if (el) el.textContent = value || '—';
    }

    function openSpotlight(trigger) {
      if (!spotlightModal || !spotlightPlayer) return;
      var url = trigger.getAttribute('data-preview-url') || '';
      if (!url) return;
      lastSpotlightFocused = trigger;

      if (spotlightTitle) spotlightTitle.textContent = trigger.getAttribute('data-title') || 'Video preview';
      setSpotlightMeta('course', trigger.getAttribute('data-course') || '—');
      setSpotlightMeta('placement', trigger.getAttribute('data-placement') || '—');
      setSpotlightMeta('status', trigger.getAttribute('data-status') || '—');
      setSpotlightMeta('duration', trigger.getAttribute('data-duration') || '—');
      setSpotlightMeta('storage', trigger.getAttribute('data-storage') || '—');
      setSpotlightMeta('resolution', trigger.getAttribute('data-resolution') || '—');
      setSpotlightMeta('format', trigger.getAttribute('data-format') || '—');

      var upUk = trigger.getAttribute('data-uploaded-uk') || '—';
      var upHk = trigger.getAttribute('data-uploaded-hk') || '—';
      setSpotlightMeta('uploaded', 'UK: ' + upUk + ' · HK: ' + upHk);

      var purgeRow = spotlightModal.querySelector('[data-meta-purge-row]');
      var purgeUk = trigger.getAttribute('data-purge-uk') || '';
      var purgeHk = trigger.getAttribute('data-purge-hk') || '';
      var purgeRel = trigger.getAttribute('data-purge-rel') || '';
      if (purgeRow) {
        if (purgeUk) {
          purgeRow.hidden = false;
          setSpotlightMeta('purge', (purgeRel ? purgeRel + ' — ' : '') + 'UK: ' + purgeUk + ' · HK: ' + purgeHk);
        } else {
          purgeRow.hidden = true;
          setSpotlightMeta('purge', '');
        }
      }

      if (spotlightExpiry) {
        spotlightExpiry.hidden = (Date.now() - loadedAtMs) <= PREVIEW_EXPIRY_WARN_MS;
      }

      var existingIframes = spotlightPlayer.querySelectorAll('iframe');
      Array.prototype.forEach.call(existingIframes, function (node) {
        node.src = 'about:blank';
        if (node.parentNode) node.parentNode.removeChild(node);
      });
      if (spotlightLoading) spotlightLoading.hidden = false;
      var iframe = document.createElement('iframe');
      iframe.src = url;
      iframe.title = (trigger.getAttribute('data-title') || 'Video') + ' preview';
      iframe.allow = 'accelerometer; gyroscope; encrypted-media; picture-in-picture; fullscreen';
      iframe.allowFullscreen = true;
      iframe.loading = 'eager';
      iframe.referrerPolicy = 'strict-origin-when-cross-origin';
      iframe.addEventListener('load', function () {
        if (spotlightLoading) spotlightLoading.hidden = true;
      });
      spotlightPlayer.appendChild(iframe);

      spotlightModal.hidden = false;
      var closeBtn = spotlightModal.querySelector('.cas-bd-modal-close');
      if (closeBtn && typeof closeBtn.focus === 'function') closeBtn.focus();
    }

    function closeSpotlight() {
      if (!spotlightModal || spotlightModal.hidden) return;
      if (spotlightPlayer) {
        var iframes = spotlightPlayer.querySelectorAll('iframe');
        Array.prototype.forEach.call(iframes, function (iframe) {
          iframe.src = 'about:blank';
          if (iframe.parentNode) iframe.parentNode.removeChild(iframe);
        });
        if (!spotlightLoading) {
          spotlightPlayer.innerHTML = '';
        }
      }
      if (spotlightLoading) spotlightLoading.hidden = true;
      if (spotlightExpiry) spotlightExpiry.hidden = true;
      spotlightModal.hidden = true;
      if (lastSpotlightFocused && typeof lastSpotlightFocused.focus === 'function') {
        lastSpotlightFocused.focus();
        lastSpotlightFocused = null;
      }
    }

    function bindPreviewTriggers(scope) {
      Array.prototype.forEach.call((scope || root).querySelectorAll('[data-cas-preview-trigger]'), function (btn) {
        btn.addEventListener('click', function () {
          openSpotlight(btn);
        });
      });
    }
    bindPreviewTriggers(root);

    if (spotlightModal) {
      Array.prototype.forEach.call(spotlightModal.querySelectorAll('[data-cas-modal-close]'), function (el) {
        el.addEventListener('click', closeSpotlight);
      });
    }

    // -----------------------------------------------------------------------
    // Accessible "Change Association" Modal
    // -----------------------------------------------------------------------
    var assocModal = root.querySelector('#cas-bd-assoc-modal');
    var assocTitleEl = root.querySelector('#cas-bd-assoc-title');
    var assocVideoTitleEl = root.querySelector('#cas-bd-assoc-video-title');
    var assocVideoMetaEl = root.querySelector('#cas-bd-assoc-video-meta');
    var modeLessonRadio = root.querySelector('#cas-bd-mode-lesson');
    var modeHighlightsRadio = root.querySelector('#cas-bd-mode-highlights');
    var modeDisassocRadio = root.querySelector('#cas-bd-mode-disassociate');
    var modeDisassocWrap = root.querySelector('#cas-bd-mode-disassociate-wrap');
    var panelLesson = root.querySelector('#cas-bd-panel-lesson');
    var panelHighlights = root.querySelector('#cas-bd-panel-highlights');
    var panelDisassoc = root.querySelector('#cas-bd-panel-disassociate');
    var selectCourse = root.querySelector('#cas-bd-select-course');
    var selectLesson = root.querySelector('#cas-bd-select-lesson');
    var selectHighlightsCourse = root.querySelector('#cas-bd-select-highlights-course');
    var publicConsentCb = root.querySelector('#cas-bd-public-consent');
    var assocWarningEl = root.querySelector('#cas-bd-assoc-warning');
    var assocErrorEl = root.querySelector('#cas-bd-assoc-error');
    var assocErrorTextEl = root.querySelector('#cas-bd-assoc-error-text');
    var assocErrorActionsEl = root.querySelector('#cas-bd-assoc-error-actions');
    var assocRefreshBtn = root.querySelector('#cas-bd-assoc-refresh-btn');
    var assocReloadBtn = root.querySelector('#cas-bd-assoc-reload-btn');
    var assocSaveBtn = root.querySelector('#cas-bd-assoc-save');
    var assocCloseBtn = assocModal ? assocModal.querySelector('.cas-bd-assoc-close') : null;

    var currentAssocGuid = '';
    var currentAssocMode = 'lesson';
    var assocSaving = false;
    var lastAssocFocused = null;

    function clearAssocError() {
      if (assocErrorEl) assocErrorEl.hidden = true;
      if (assocErrorTextEl) assocErrorTextEl.textContent = '';
      if (assocErrorActionsEl) assocErrorActionsEl.hidden = true;
      if (assocRefreshBtn) assocRefreshBtn.hidden = true;
      if (assocReloadBtn) assocReloadBtn.hidden = true;
    }

    function showAssocError(message, opts) {
      opts = opts || {};
      if (assocErrorTextEl) assocErrorTextEl.textContent = message || 'The association could not be updated.';
      if (assocRefreshBtn) assocRefreshBtn.hidden = !opts.showRefresh;
      if (assocReloadBtn) assocReloadBtn.hidden = !opts.showReload;
      if (assocErrorActionsEl) assocErrorActionsEl.hidden = !(opts.showRefresh || opts.showReload);
      if (assocErrorEl) assocErrorEl.hidden = false;
    }

    function setAssocMode(mode) {
      currentAssocMode = mode;
      if (modeLessonRadio) modeLessonRadio.checked = mode === 'lesson';
      if (modeHighlightsRadio) modeHighlightsRadio.checked = mode === 'highlights';
      if (modeDisassocRadio) modeDisassocRadio.checked = mode === 'disassociate';
      if (panelLesson) panelLesson.hidden = mode !== 'lesson';
      if (panelHighlights) panelHighlights.hidden = mode !== 'highlights';
      if (panelDisassoc) panelDisassoc.hidden = mode !== 'disassociate';
      if (assocModal) {
        Array.prototype.forEach.call(assocModal.querySelectorAll('[data-cas-mode-wrap]'), function (wrap) {
          wrap.classList.toggle('is-selected', wrap.getAttribute('data-cas-mode-wrap') === mode);
        });
      }
      clearAssocError();
      updateAssocWarningsAndButton();
    }

    function updateAssocWarningsAndButton() {
      var video = getVideoByGuid(currentAssocGuid);
      if (!video) return;
      var sourceSlots = Array.isArray(video.tutor_slots) ? video.tutor_slots : [];
      var warnings = [];
      var canSave = false;

      if (currentAssocMode === 'lesson') {
        var cid = selectCourse ? Number(selectCourse.value) || 0 : 0;
        var lid = selectLesson ? Number(selectLesson.value) || 0 : 0;
        var targetInfo = (cid && lid) ? findLessonInfo(cid, lid) : null;
        var targetKey = lid ? ('lesson:' + lid) : '';
        var isSameOnly = sourceSlots.length === 1 && sourceSlots[0].key === targetKey;

        if (targetInfo && !isSameOnly) {
          canSave = true;
          var existingGuid = targetInfo.lesson.video_guid || '';
          if (existingGuid && existingGuid !== video.guid) {
            var existingName = targetInfo.lesson.video_title || (existingGuid === 'non_bunny' ? 'existing embedded video' : existingGuid.slice(0, 8));
            warnings.push(
              'Overwrite warning: ' + targetInfo.course.title + ' — ' + targetInfo.lesson.title +
              ' currently uses “' + existingName + '”. Saving will replace it and start its 7-day auto-purge timer if unused elsewhere.'
            );
          }
          sourceSlots.forEach(function (slot) {
            if (slot.key !== targetKey) {
              var destKind = slot.role === 'highlights' ? 'Course Highlights slot' : 'lesson';
              warnings.push(
                'Move warning: ' + formatSlotLabel(slot) + ' will be left without a video (' + destKind + ' vacated).'
              );
            }
          });
        }
        if (assocSaveBtn) assocSaveBtn.textContent = assocSaving ? 'Saving…' : (sourceSlots.length ? 'Save changes' : 'Assign video');
      } else if (currentAssocMode === 'highlights') {
        var hCid = selectHighlightsCourse ? Number(selectHighlightsCourse.value) || 0 : 0;
        var hCourse = hCid ? findCourseById(hCid) : null;
        var hKey = hCid ? ('courses:' + hCid) : '';
        var hSameOnly = sourceSlots.length === 1 && sourceSlots[0].key === hKey;
        var approved = !!(publicConsentCb && publicConsentCb.checked);

        if (hCourse && !hSameOnly) {
          canSave = approved;
          var existingHl = hCourse.highlights_guid || '';
          if (existingHl && existingHl !== video.guid) {
            var hlName = hCourse.highlights_title || (existingHl === 'non_bunny' ? 'existing Highlights video' : existingHl.slice(0, 8));
            warnings.push(
              'Overwrite warning: ' + hCourse.title + ' Course Highlights currently uses “' + hlName +
              '”. Saving will replace it and start its 7-day auto-purge timer if unused elsewhere.'
            );
          }
          sourceSlots.forEach(function (slot) {
            if (slot.key !== hKey) {
              warnings.push(
                'Move warning: ' + formatSlotLabel(slot) + ' will be left without a video.'
              );
            }
          });
        }
        if (assocSaveBtn) assocSaveBtn.textContent = assocSaving ? 'Saving…' : (sourceSlots.length ? 'Save Highlights' : 'Assign Highlights');
      } else if (currentAssocMode === 'disassociate') {
        canSave = sourceSlots.length > 0;
        sourceSlots.forEach(function (slot) {
          warnings.push(
            'Unlink warning: ' + formatSlotLabel(slot) + ' will be left without a video, and this video’s 7-day auto-purge timer will start.'
          );
        });
        if (assocSaveBtn) assocSaveBtn.textContent = assocSaving ? 'Unlinking…' : 'Unlink video';
      }

      if (assocWarningEl) {
        if (warnings.length) {
          assocWarningEl.textContent = warnings.join(' ');
          assocWarningEl.hidden = false;
        } else {
          assocWarningEl.textContent = '';
          assocWarningEl.hidden = true;
        }
      }
      if (assocSaveBtn) {
        assocSaveBtn.disabled = assocSaving || !canSave;
      }
    }

    function openAssocModal(guid, triggerBtn) {
      if (!assocModal) return;
      var video = getVideoByGuid(guid);
      if (!video) return;

      lastAssocFocused = triggerBtn || null;
      currentAssocGuid = guid;
      assocSaving = false;
      clearAssocError();

      var sourceSlots = Array.isArray(video.tutor_slots) ? video.tutor_slots : [];
      var isLinked = sourceSlots.length > 0;

      if (assocTitleEl) {
        assocTitleEl.textContent = isLinked ? 'Change association' : 'Assign video';
      }
      if (assocVideoTitleEl) {
        assocVideoTitleEl.textContent = video.title || guid;
      }
      if (assocVideoMetaEl) {
        var currentDesc = isLinked
          ? sourceSlots.map(formatSlotLabel).join('; ')
          : 'Not linked';
        assocVideoMetaEl.textContent = (video.duration_formatted ? video.duration_formatted + ' · ' : '') + 'Currently: ' + currentDesc;
      }

      if (modeDisassocWrap) {
        modeDisassocWrap.hidden = !isLinked;
      }
      if (publicConsentCb) {
        publicConsentCb.checked = false;
      }

      var initialCourseId = video.course_id || (sourceSlots[0] ? sourceSlots[0].course_id : 0);
      var initialLessonId = video.lesson_id || (sourceSlots[0] && sourceSlots[0].post_type === 'lesson' ? sourceSlots[0].post_id : 0);
      var selectedCourse = populateCoursesInto(selectCourse, initialCourseId, true);
      populateLessonsInto(selectLesson, selectedCourse, initialLessonId, currentAssocGuid);
      populateHighlightsInto(selectHighlightsCourse, initialCourseId, currentAssocGuid);

      var defaultMode = (isLinked && video.role_type === 'highlights') ? 'highlights' : 'lesson';
      setAssocMode(defaultMode);

      assocModal.hidden = false;
      if (assocCloseBtn && typeof assocCloseBtn.focus === 'function') {
        assocCloseBtn.focus();
      }
    }

    function closeAssocModal() {
      if (!assocModal || assocModal.hidden) return;
      assocModal.hidden = true;
      assocSaving = false;
      currentAssocGuid = '';
      clearAssocError();
      if (lastAssocFocused && typeof lastAssocFocused.focus === 'function') {
        lastAssocFocused.focus();
        lastAssocFocused = null;
      }
    }

    function bindAssocTriggers(scope) {
      Array.prototype.forEach.call((scope || root).querySelectorAll('[data-cas-assoc-trigger]'), function (btn) {
        btn.addEventListener('click', function () {
          var guid = btn.getAttribute('data-guid') || '';
          if (guid) openAssocModal(guid, btn);
        });
      });
    }
    bindAssocTriggers(root);

    if (assocModal) {
      Array.prototype.forEach.call(assocModal.querySelectorAll('[data-cas-assoc-close]'), function (el) {
        el.addEventListener('click', closeAssocModal);
      });
    }
    if (modeLessonRadio) modeLessonRadio.addEventListener('change', function () { if (modeLessonRadio.checked) setAssocMode('lesson'); });
    if (modeHighlightsRadio) modeHighlightsRadio.addEventListener('change', function () { if (modeHighlightsRadio.checked) setAssocMode('highlights'); });
    if (modeDisassocRadio) modeDisassocRadio.addEventListener('change', function () { if (modeDisassocRadio.checked) setAssocMode('disassociate'); });

    if (selectCourse) {
      selectCourse.addEventListener('change', function () {
        populateLessonsInto(selectLesson, Number(selectCourse.value) || 0, 0, currentAssocGuid);
        clearAssocError();
        updateAssocWarningsAndButton();
      });
    }
    if (selectLesson) {
      selectLesson.addEventListener('change', function () {
        clearAssocError();
        updateAssocWarningsAndButton();
      });
    }
    if (selectHighlightsCourse) {
      selectHighlightsCourse.addEventListener('change', function () {
        clearAssocError();
        updateAssocWarningsAndButton();
      });
    }
    if (publicConsentCb) {
      publicConsentCb.addEventListener('change', function () {
        clearAssocError();
        updateAssocWarningsAndButton();
      });
    }

    // -----------------------------------------------------------------------
    // Table Re-Rendering (with all optional columns BEFORE Action)
    // -----------------------------------------------------------------------
    function renderTableFromInventory(inventory, catalog) {
      if (!inventory || !Array.isArray(inventory.videos)) return;
      loadedAtMs = Date.now();

      if (catalog && Array.isArray(catalog.courses)) {
        state.catalog = catalog;
      }

      var nextVideosMap = {};
      inventory.videos.forEach(function (v) {
        nextVideosMap[v.guid] = {
          guid: v.guid,
          title: v.title,
          status_key: v.status_key,
          status_label: v.status_label,
          duration_formatted: v.duration_formatted,
          course_id: Number(v.course_id) || 0,
          course_title: v.course_title || '',
          role_type: v.role_type || 'unassociated',
          role_label: v.role_label || '',
          lesson_id: Number(v.lesson_id) || 0,
          lesson_title: v.lesson_title || '',
          action_state: v.action_state || 'not_ready',
          tutor_slots: Array.isArray(v.tutor_slots) ? v.tutor_slots : []
        };
      });
      state.videos = nextVideosMap;

      var s = inventory.summary || {};
      var setText = function (sel, val) {
        var el = root.querySelector(sel);
        if (el) el.textContent = String(val);
      };
      setText('[data-cas-kpi="total"]', s.total_count != null ? s.total_count : inventory.videos.length);
      setText('[data-cas-kpi="in_use"]', s.in_use_count != null ? s.in_use_count : 0);
      setText('[data-cas-kpi="unassociated"]', s.unassociated_count != null ? s.unassociated_count : 0);
      if (s.total_storage_formatted) setText('[data-cas-kpi="storage"]', s.total_storage_formatted);
      setText('[data-cas-tab-count="all"]', s.total_count != null ? s.total_count : inventory.videos.length);
      setText('[data-cas-tab-count="in_use"]', s.in_use_count != null ? s.in_use_count : 0);
      setText('[data-cas-tab-count="unassociated"]', s.unassociated_count != null ? s.unassociated_count : 0);
      setText('[data-cas-tab-count="processing_failed"]', s.processing_failed_count != null ? s.processing_failed_count : 0);

      if (refreshedEl && s.generated_uk && s.generated_hk) {
        refreshedEl.textContent = 'Updated · UK: ' + s.generated_uk + ' / HK: ' + s.generated_hk;
      }

      if (!tbody) return;
      if (!inventory.videos.length) {
        tbody.innerHTML = '<tr class="cas-bd-empty-static"><td colspan="13">No videos found in this Bunny Stream library.</td></tr>';
        applyFilterAndSearch();
        return;
      }

      var rowsHtml = inventory.videos.map(function (v) {
        var inUse = !!v.protected;
        var inTrash = !!v.in_trash;
        var isReady = v.status_key === 'ready';
        var canPreview = isReady && !!v.preview_url;
        var roleType = v.role_type || 'unassociated';
        var roleLabel = v.role_label || '';
        var primaryCourse = v.course_title || v.external_source_label || (inUse ? 'Site Content' : 'Not linked');
        var searchBlob = [
          v.title, v.course_title, v.external_source_label, v.lesson_title,
          v.role_label, v.placement_label, v.guid, v.trash_note
        ].join(' ').toLowerCase();

        var thumbOpen = canPreview
          ? '<button type="button" class="cas-bd-thumb-btn" data-cas-preview-trigger' +
            ' aria-label="' + escapeHtml('Preview ' + v.title) + '"' +
            ' data-preview-url="' + escapeHtml(v.preview_url) + '"' +
            ' data-title="' + escapeHtml(v.title) + '"' +
            ' data-status="' + escapeHtml(v.status_label) + '"' +
            ' data-status-key="' + escapeHtml(v.status_key) + '"' +
            ' data-course="' + escapeHtml(primaryCourse) + '"' +
            ' data-placement="' + escapeHtml(v.placement_label || '') + '"' +
            ' data-duration="' + escapeHtml(v.duration_formatted || '') + '"' +
            ' data-storage="' + escapeHtml(v.storage_formatted || '') + '"' +
            ' data-resolution="' + escapeHtml(v.resolution_label || '') + '"' +
            ' data-format="' + escapeHtml(v.format_label || '') + '"' +
            ' data-uploaded-uk="' + escapeHtml(v.uploaded_uk || '') + '"' +
            ' data-uploaded-hk="' + escapeHtml(v.uploaded_hk || '') + '"' +
            ' data-purge-uk="' + escapeHtml(inUse ? '' : (v.estimated_purge_uk || '')) + '"' +
            ' data-purge-hk="' + escapeHtml(inUse ? '' : (v.estimated_purge_hk || '')) + '"' +
            ' data-purge-rel="' + escapeHtml(inUse ? '' : (v.estimated_purge_relative || '')) + '">'
          : '<div class="cas-bd-thumb-box">';
        var thumbClose = canPreview ? '</button>' : '</div>';

        var courseCell = inUse
          ? '<div class="cas-bd-course-line"><span class="cas-bd-course-name">' + escapeHtml(primaryCourse) + '</span>' +
            (v.course_status_short ? ' <span class="cas-bd-status-note">&middot; ' + escapeHtml(v.course_status_short) + '</span>' : '') +
            '</div>' +
            (roleLabel ? '<span class="cas-bd-role-badge cas-bd-role-badge--' + escapeHtml(roleType) + '">' + escapeHtml(roleLabel) + '</span>' : '')
          : '<span class="cas-bd-not-linked">Not linked</span>';

        var lessonCell = (roleType === 'lesson' && v.lesson_title)
          ? '<span class="cas-bd-lesson-title">' + escapeHtml(v.lesson_title) + '</span>' +
            (v.lesson_status_short ? ' <span class="cas-bd-status-note">&middot; ' + escapeHtml(v.lesson_status_short) + '</span>' : '') +
            (v.extra_slots_count ? ' <span class="cas-bd-status-note">(+' + escapeHtml(v.extra_slots_count) + ' more)</span>' : '')
          : '<span class="cas-bd-dash">&mdash;</span>';

        var purgeCell = (!inUse && v.estimated_purge_at)
          ? '<div class="cas-bd-purge-rel">' + escapeHtml(v.estimated_purge_relative || '') + '</div>' +
            '<div class="cas-bd-tz-line"><span class="cas-bd-tz-tag">UK</span> ' + escapeHtml(v.estimated_purge_uk || '') + '</div>' +
            '<div class="cas-bd-tz-line"><span class="cas-bd-tz-tag">HK</span> ' + escapeHtml(v.estimated_purge_hk || '') + '</div>'
          : (inTrash
            ? '<span class="cas-bd-trash-protected" title="Protected while in WordPress Trash until emptied">In Trash (protected)</span>'
            : '<span class="cas-bd-dash" title="Protected while linked on the site">&mdash;</span>');

        var actionCell = '<span class="cas-bd-action-muted">Not ready</span>';
        if (v.action_state === 'assign') {
          actionCell = '<button type="button" class="cas-bd-action-btn" data-cas-assoc-trigger data-guid="' + escapeHtml(v.guid) + '">Assign</button>';
        } else if (v.action_state === 'change') {
          actionCell = '<button type="button" class="cas-bd-action-btn" data-cas-assoc-trigger data-guid="' + escapeHtml(v.guid) + '">Change</button>';
        } else if (v.action_state === 'managed_externally') {
          actionCell = '<span class="cas-bd-action-muted">Managed on page</span>';
        } else if (v.action_state === 'trashed') {
          actionCell = '<span class="cas-bd-action-muted">In Trash</span>';
        } else if (v.action_state === 'active_job') {
          actionCell = '<span class="cas-bd-action-muted">Upload active</span>';
        }

        return '<tr class="cas-bd-row' + (inUse ? '' : ' is-unassociated') + '"' +
          ' data-cas-guid="' + escapeHtml(v.guid) + '"' +
          ' data-cas-in-use="' + (inUse ? '1' : '0') + '"' +
          ' data-cas-status="' + escapeHtml(v.status_key) + '"' +
          ' data-cas-search="' + escapeHtml(searchBlob) + '">' +
          '<td class="cas-bd-cell-video"><div class="cas-bd-video-item">' +
            thumbOpen + '<span class="cas-bd-thumb-fallback" aria-hidden="true"><span class="cas-bd-play-glyph">&#9654;</span></span>' + thumbClose +
            '<div class="cas-bd-video-meta"><span class="cas-bd-video-title">' + escapeHtml(v.title) + '</span>' +
            (canPreview ? '' : '<span class="cas-bd-no-preview">Preview unavailable</span>') +
            '</div></div></td>' +
          '<td class="cas-bd-cell-course">' + courseCell + '</td>' +
          '<td class="cas-bd-cell-lesson">' + lessonCell + '</td>' +
          '<td class="cas-bd-cell-tz"><div class="cas-bd-tz-line"><span class="cas-bd-tz-tag">UK</span> ' + escapeHtml(v.uploaded_uk || '—') + '</div>' +
            '<div class="cas-bd-tz-line"><span class="cas-bd-tz-tag">HK</span> ' + escapeHtml(v.uploaded_hk || '—') + '</div></td>' +
          '<td class="cas-bd-cell-purge">' + purgeCell + '</td>' +
          '<td data-cas-col="status" class="cas-bd-cell-status"><span class="cas-bd-status cas-bd-status--' + escapeHtml(v.status_key) + '">' +
            '<span class="cas-bd-status-dot" aria-hidden="true"></span>' + escapeHtml(v.status_label) + '</span></td>' +
          '<td data-cas-col="duration" class="cas-bd-num">' + escapeHtml(v.duration_formatted || '0:00') + '</td>' +
          '<td data-cas-col="storage" class="cas-bd-num"' + (colPrefs.storage ? '' : ' hidden') + '>' + escapeHtml(v.storage_formatted || '') + '</td>' +
          '<td data-cas-col="resolution"' + (colPrefs.resolution ? '' : ' hidden') + '>' + escapeHtml(v.resolution_label || '—') + '</td>' +
          '<td data-cas-col="format"' + (colPrefs.format ? '' : ' hidden') + '>' + escapeHtml(v.format_label || '') + '</td>' +
          '<td data-cas-col="guid"' + (colPrefs.guid ? '' : ' hidden') + '><div class="cas-bd-guid-wrap"><code class="cas-bd-guid">' + escapeHtml(v.guid) + '</code>' +
            '<button type="button" class="cas-bd-copy-guid" data-copy-guid="' + escapeHtml(v.guid) + '">Copy</button></div></td>' +
          '<td data-cas-col="views" class="cas-bd-num"' + (colPrefs.views ? '' : ' hidden') + '>' + escapeHtml(Number(v.views || 0).toLocaleString()) + '</td>' +
          '<td class="cas-bd-cell-action">' + actionCell + '</td>' +
          '</tr>';
      }).join('');

      tbody.innerHTML = rowsHtml;
      bindThumbFallbacks(tbody);
      bindPreviewTriggers(tbody);
      bindAssocTriggers(tbody);
      bindCopyButtons(tbody);
      applyColumnVisibility(colPrefs);
      applyFilterAndSearch();
    }

    function fetchFreshInventoryQuietly() {
      if (!config.restRoot || typeof fetch !== 'function') return Promise.resolve(null);
      return apiRequest('inventory').then(function (data) {
        if (data && data.inventory) {
          renderTableFromInventory(data.inventory, data.catalog);
        }
        return data;
      }).catch(function () {
        return null;
      });
    }

    function refreshInventoryFromServer() {
      if (!config.restRoot || typeof fetch !== 'function') {
        if (config.refreshUrl && window.location && typeof window.location.assign === 'function') {
          window.location.assign(config.refreshUrl);
        }
        return Promise.resolve();
      }
      return fetch(config.restRoot + 'inventory', {
        method: 'GET',
        credentials: 'same-origin',
        headers: { 'X-WP-Nonce': config.nonce }
      }).then(function (resp) {
        return resp.json().catch(function () { return null; }).then(function (data) {
          if (!resp.ok || !data || !data.inventory) {
            var code = data && data.code ? String(data.code) : '';
            if (isSessionError(resp.status, code)) {
              showAssocError(SESSION_EXPIRED_MSG, { showReload: true });
              return;
            }
            showAssocError((data && data.message) || 'Could not refresh the video list.', { showReload: true });
            return;
          }
          renderTableFromInventory(data.inventory, data.catalog);
          closeAssocModal();
          addActivityItem({
            tone: 'neutral',
            badge: 'Refreshed',
            title: 'Video list refreshed',
            note: 'Latest course and lesson associations loaded.'
          });
        });
      }).catch(function () {
        showAssocError('Network error while refreshing the video list. Please try again.', { showReload: true });
      });
    }

    if (assocRefreshBtn) {
      assocRefreshBtn.addEventListener('click', function () {
        refreshInventoryFromServer();
      });
    }
    if (assocReloadBtn) {
      assocReloadBtn.addEventListener('click', function () {
        if (window.location && typeof window.location.reload === 'function') {
          window.location.reload();
        }
      });
    }

    function submitAssociation() {
      var video = getVideoByGuid(currentAssocGuid);
      if (!video || assocSaving) return;

      var sourceSlots = Array.isArray(video.tutor_slots) ? video.tutor_slots : [];
      var expectedSourceSlots = sourceSlots.map(function (s) { return s.key; });
      var payload = {
        guid: video.guid,
        mode: currentAssocMode,
        target_post_id: 0,
        public_approved: false,
        expected_target_guid: '',
        expected_source_slots: expectedSourceSlots
      };

      var destSummary = '→ Library (Not linked)';
      if (currentAssocMode === 'lesson') {
        var cid = selectCourse ? Number(selectCourse.value) || 0 : 0;
        var lid = selectLesson ? Number(selectLesson.value) || 0 : 0;
        var info = (cid && lid) ? findLessonInfo(cid, lid) : null;
        if (!info) {
          showAssocError('Choose a course and lesson first.');
          return;
        }
        payload.target_post_id = lid;
        payload.expected_target_guid = info.lesson.video_guid || '';
        destSummary = '→ ' + info.course.title + ' — ' + info.lesson.title;
      } else if (currentAssocMode === 'highlights') {
        var hCid = selectHighlightsCourse ? Number(selectHighlightsCourse.value) || 0 : 0;
        var hCourse = hCid ? findCourseById(hCid) : null;
        if (!hCourse) {
          showAssocError('Choose a course first.');
          return;
        }
        if (!publicConsentCb || !publicConsentCb.checked) {
          showAssocError('Confirm that this video is approved for public Course Highlights playback.');
          return;
        }
        payload.target_post_id = hCid;
        payload.public_approved = true;
        payload.expected_target_guid = hCourse.highlights_guid || '';
        destSummary = '→ ' + hCourse.title + ' (Course Highlights)';
      }

      if (!config.restRoot || typeof fetch !== 'function') {
        showAssocError('Association API is unavailable on this preview page.');
        return;
      }

      assocSaving = true;
      clearAssocError();
      updateAssocWarningsAndButton();

      fetch(config.restRoot + 'associate', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-WP-Nonce': config.nonce
        },
        body: JSON.stringify(payload)
      }).then(function (resp) {
        return resp.json().catch(function () { return null; }).then(function (data) {
          assocSaving = false;
          if (!resp.ok || !data || data.ok === false) {
            var code = data && data.code ? String(data.code) : '';
            var errData = data && data.data ? data.data : {};
            var errMsg = (data && data.message) || 'The association could not be saved. Please try again.';
            if (isSessionError(resp.status, code)) {
              showAssocError(SESSION_EXPIRED_MSG, { showReload: true });
              errMsg = SESSION_EXPIRED_MSG;
            } else if (resp.status === 409 && (code === 'cas_bunny_conflict' || errData.refresh_required)) {
              showAssocError(errMsg, { showRefresh: true });
            } else {
              showAssocError(errMsg);
            }
            addActivityItem({
              tone: 'error',
              badge: 'Error',
              title: video.title || video.guid,
              dest: destSummary,
              note: errMsg,
              guid: video.guid
            });
            updateAssocWarningsAndButton();
            return;
          }

          var savedGuid = video.guid;
          var savedTitle = video.title || savedGuid;
          var action = data.action || currentAssocMode;
          if (data.inventory) {
            renderTableFromInventory(data.inventory, data.catalog);
          }
          var refreshedTrigger = root.querySelector('[data-cas-assoc-trigger][data-guid="' + savedGuid + '"]');
          if (refreshedTrigger) {
            lastAssocFocused = refreshedTrigger;
          }
          closeAssocModal();

          var badge = 'Assigned';
          var tone = 'success';
          var note = currentAssocMode === 'lesson' ? BUILDER_REFRESH_NOTE : BUILDER_REFRESH_SIMPLE_NOTE;
          if (action === 'disassociate') {
            badge = 'Unlinked';
            tone = 'warn';
            note = '7-day auto-purge timer started. Refresh Course Builder if open.';
          } else if (action === 'move') {
            badge = 'Moved';
          } else if (action === 'replace' || action === 'move_replace') {
            badge = 'Replaced';
            note = (currentAssocMode === 'lesson' ? 'Course duration updated. ' : '') + 'Replaced video’s 7-day timer started. Refresh Course Builder if open.';
          }
          addActivityItem({
            tone: tone,
            badge: badge,
            title: savedTitle,
            dest: destSummary,
            note: note,
            guid: savedGuid
          });
        });
      }).catch(function () {
        assocSaving = false;
        var netMsg = 'Could not reach the server. Check your connection and try again.';
        showAssocError(netMsg);
        addActivityItem({
          tone: 'error',
          badge: 'Error',
          title: video.title || video.guid,
          dest: destSummary,
          note: netMsg,
          guid: video.guid
        });
        updateAssocWarningsAndButton();
      });
    }

    if (assocSaveBtn) {
      assocSaveBtn.addEventListener('click', submitAssociation);
    }

    // -----------------------------------------------------------------------
    // Direct Upload Video Setup Modal & Sequential TUS Queue
    // -----------------------------------------------------------------------
    var uploadOpenBtn = root.querySelector('#cas-bd-upload-open');
    var uploadModal = root.querySelector('#cas-bd-upload-modal');
    var uploadCloseBtn = uploadModal ? uploadModal.querySelector('.cas-bd-upload-close') : null;
    var uploadFileInput = root.querySelector('#cas-bd-upload-file');
    var uploadDropzone = root.querySelector('#cas-bd-upload-dropzone');
    var uploadDropEmpty = root.querySelector('#cas-bd-upload-dropzone-empty');
    var uploadDropSelected = root.querySelector('#cas-bd-upload-dropzone-selected');
    var uploadFileNameEl = root.querySelector('#cas-bd-upload-file-name');
    var uploadFileMetaEl = root.querySelector('#cas-bd-upload-file-meta');
    var uploadFileChangeBtn = root.querySelector('#cas-bd-upload-file-change');
    var uploadTitleInput = root.querySelector('#cas-bd-upload-title-input');
    var uploadDestLibrary = root.querySelector('#cas-bd-upload-dest-library');
    var uploadDestLesson = root.querySelector('#cas-bd-upload-dest-lesson');
    var uploadDestHighlights = root.querySelector('#cas-bd-upload-dest-highlights');
    var uploadPanelLibrary = root.querySelector('#cas-bd-upload-panel-library');
    var uploadPanelLesson = root.querySelector('#cas-bd-upload-panel-lesson');
    var uploadPanelHighlights = root.querySelector('#cas-bd-upload-panel-highlights');
    var uploadCourseSel = root.querySelector('#cas-bd-upload-course');
    var uploadLessonSel = root.querySelector('#cas-bd-upload-lesson');
    var uploadHlCourseSel = root.querySelector('#cas-bd-upload-highlights-course');
    var uploadConsentCb = root.querySelector('#cas-bd-upload-public-consent');
    var uploadWarningEl = root.querySelector('#cas-bd-upload-warning');
    var uploadErrorEl = root.querySelector('#cas-bd-upload-error');
    var uploadErrorTextEl = root.querySelector('#cas-bd-upload-error-text');
    var uploadSubmitBtn = root.querySelector('#cas-bd-upload-submit');

    var selectedUploadFile = null;
    var currentUploadDest = 'library';
    var lastUploadFocused = null;

    function clearUploadError() {
      if (uploadErrorEl) uploadErrorEl.hidden = true;
      if (uploadErrorTextEl) uploadErrorTextEl.textContent = '';
    }

    function showUploadError(msg) {
      if (uploadErrorTextEl) uploadErrorTextEl.textContent = msg || '';
      if (uploadErrorEl) uploadErrorEl.hidden = !msg;
    }

    function setUploadDest(dest) {
      currentUploadDest = dest;
      if (uploadDestLibrary) uploadDestLibrary.checked = dest === 'library';
      if (uploadDestLesson) uploadDestLesson.checked = dest === 'lesson';
      if (uploadDestHighlights) uploadDestHighlights.checked = dest === 'highlights';
      if (uploadPanelLibrary) uploadPanelLibrary.hidden = dest !== 'library';
      if (uploadPanelLesson) uploadPanelLesson.hidden = dest !== 'lesson';
      if (uploadPanelHighlights) uploadPanelHighlights.hidden = dest !== 'highlights';
      if (uploadModal) {
        Array.prototype.forEach.call(uploadModal.querySelectorAll('[data-cas-upload-dest-wrap]'), function (wrap) {
          wrap.classList.toggle('is-selected', wrap.getAttribute('data-cas-upload-dest-wrap') === dest);
        });
      }
      updateUploadModalState();
    }

    function updateUploadModalState() {
      var warnings = [];
      var canStart = !!selectedUploadFile;

      if (currentUploadDest === 'lesson') {
        var cid = uploadCourseSel ? Number(uploadCourseSel.value) || 0 : 0;
        var lid = uploadLessonSel ? Number(uploadLessonSel.value) || 0 : 0;
        var info = (cid && lid) ? findLessonInfo(cid, lid) : null;
        if (!info) {
          canStart = false;
        } else if (info.lesson.video_guid) {
          var displaced = info.lesson.video_title || (info.lesson.video_guid === 'non_bunny' ? 'existing embedded video' : info.lesson.video_guid.slice(0, 8));
          warnings.push(
            'Overwrite warning: ' + info.course.title + ' — ' + info.lesson.title +
            ' currently uses “' + displaced + '”. Once this upload finishes encoding, it will replace it and start its 7-day auto-purge timer if unused elsewhere.'
          );
        }
      } else if (currentUploadDest === 'highlights') {
        var hCid = uploadHlCourseSel ? Number(uploadHlCourseSel.value) || 0 : 0;
        var hCourse = hCid ? findCourseById(hCid) : null;
        var approved = !!(uploadConsentCb && uploadConsentCb.checked);
        if (!hCourse || !approved) {
          canStart = false;
        }
        if (hCourse && hCourse.highlights_guid) {
          var hlDisp = hCourse.highlights_title || (hCourse.highlights_guid === 'non_bunny' ? 'existing Highlights video' : hCourse.highlights_guid.slice(0, 8));
          warnings.push(
            'Overwrite warning: ' + hCourse.title + ' Course Highlights currently uses “' + hlDisp +
            '”. Once this upload finishes encoding, it will replace it and start its 7-day auto-purge timer if unused elsewhere.'
          );
        }
      }

      if (uploadWarningEl) {
        if (warnings.length) {
          uploadWarningEl.textContent = warnings.join(' ');
          uploadWarningEl.hidden = false;
        } else {
          uploadWarningEl.textContent = '';
          uploadWarningEl.hidden = true;
        }
      }

      if (uploadSubmitBtn) {
        var hasActive = countActiveUploads().totalActive > 0;
        uploadSubmitBtn.textContent = hasActive ? 'Add to Queue' : 'Start Upload';
        uploadSubmitBtn.disabled = !canStart;
      }
    }

    function handleSelectedFile(file) {
      clearUploadError();
      var err = validateVideoFile(file);
      if (err) {
        selectedUploadFile = null;
        if (uploadDropEmpty) uploadDropEmpty.hidden = false;
        if (uploadDropSelected) uploadDropSelected.hidden = true;
        showUploadError(err);
        updateUploadModalState();
        return;
      }
      selectedUploadFile = file;
      if (uploadFileNameEl) uploadFileNameEl.textContent = file.name || 'Selected video';
      if (uploadFileMetaEl) {
        uploadFileMetaEl.textContent = formatBytes(Number(file.size) || 0) + (file.type ? ' · ' + file.type : '');
      }
      if (uploadDropEmpty) uploadDropEmpty.hidden = true;
      if (uploadDropSelected) uploadDropSelected.hidden = false;
      if (uploadTitleInput) {
        uploadTitleInput.value = filenameStem(file.name);
      }
      updateUploadModalState();
    }

    function openUploadModal(triggerBtn) {
      if (!uploadModal) return;
      lastUploadFocused = triggerBtn || uploadOpenBtn || null;
      selectedUploadFile = null;
      clearUploadError();
      if (uploadFileInput) uploadFileInput.value = '';
      if (uploadDropEmpty) uploadDropEmpty.hidden = false;
      if (uploadDropSelected) uploadDropSelected.hidden = true;
      if (uploadTitleInput) uploadTitleInput.value = '';
      if (uploadConsentCb) uploadConsentCb.checked = false;

      var selCourse = populateCoursesInto(uploadCourseSel, 0, true);
      populateLessonsInto(uploadLessonSel, selCourse, 0, '');
      populateHighlightsInto(uploadHlCourseSel, 0, '');
      setUploadDest('library');

      uploadModal.hidden = false;
      if (uploadCloseBtn && typeof uploadCloseBtn.focus === 'function') {
        uploadCloseBtn.focus();
      }
    }

    function closeUploadModal() {
      if (!uploadModal || uploadModal.hidden) return;
      uploadModal.hidden = true;
      if (uploadDropzone) uploadDropzone.classList.toggle('is-dragover', false);
      clearUploadError();
      if (lastUploadFocused && typeof lastUploadFocused.focus === 'function') {
        lastUploadFocused.focus();
        lastUploadFocused = null;
      }
    }

    if (uploadOpenBtn) {
      uploadOpenBtn.addEventListener('click', function () {
        openUploadModal(uploadOpenBtn);
      });
    }
    if (uploadModal) {
      Array.prototype.forEach.call(uploadModal.querySelectorAll('[data-cas-upload-close]'), function (el) {
        el.addEventListener('click', closeUploadModal);
      });
    }
    if (uploadDropzone && uploadFileInput) {
      uploadDropzone.addEventListener('click', function (e) {
        if (uploadFileChangeBtn && e && e.target === uploadFileChangeBtn) return;
        if (typeof uploadFileInput.click === 'function') uploadFileInput.click();
      });
      uploadDropzone.addEventListener('keydown', function (e) {
        if (e && (e.key === 'Enter' || e.key === ' ')) {
          if (typeof e.preventDefault === 'function') e.preventDefault();
          if (typeof uploadFileInput.click === 'function') uploadFileInput.click();
        }
      });
      uploadDropzone.addEventListener('dragenter', function (e) {
        if (e && typeof e.preventDefault === 'function') e.preventDefault();
        uploadDropzone.classList.toggle('is-dragover', true);
      });
      uploadDropzone.addEventListener('dragover', function (e) {
        if (e && typeof e.preventDefault === 'function') e.preventDefault();
        uploadDropzone.classList.toggle('is-dragover', true);
      });
      uploadDropzone.addEventListener('dragleave', function () {
        uploadDropzone.classList.toggle('is-dragover', false);
      });
      uploadDropzone.addEventListener('drop', function (e) {
        if (e && typeof e.preventDefault === 'function') e.preventDefault();
        uploadDropzone.classList.toggle('is-dragover', false);
        var files = e && e.dataTransfer && e.dataTransfer.files;
        if (files && files[0]) {
          handleSelectedFile(files[0]);
        }
      });
    }
    if (uploadFileChangeBtn && uploadFileInput) {
      uploadFileChangeBtn.addEventListener('click', function (e) {
        if (e && typeof e.stopPropagation === 'function') e.stopPropagation();
        if (typeof uploadFileInput.click === 'function') uploadFileInput.click();
      });
    }
    if (uploadFileInput) {
      uploadFileInput.addEventListener('change', function () {
        var f = uploadFileInput.files && uploadFileInput.files[0];
        if (f) handleSelectedFile(f);
      });
    }
    if (uploadDestLibrary) uploadDestLibrary.addEventListener('change', function () { if (uploadDestLibrary.checked) setUploadDest('library'); });
    if (uploadDestLesson) uploadDestLesson.addEventListener('change', function () { if (uploadDestLesson.checked) setUploadDest('lesson'); });
    if (uploadDestHighlights) uploadDestHighlights.addEventListener('change', function () { if (uploadDestHighlights.checked) setUploadDest('highlights'); });
    if (uploadCourseSel) {
      uploadCourseSel.addEventListener('change', function () {
        populateLessonsInto(uploadLessonSel, Number(uploadCourseSel.value) || 0, 0, '');
        updateUploadModalState();
      });
    }
    if (uploadLessonSel) uploadLessonSel.addEventListener('change', updateUploadModalState);
    if (uploadHlCourseSel) uploadHlCourseSel.addEventListener('change', updateUploadModalState);
    if (uploadConsentCb) uploadConsentCb.addEventListener('change', updateUploadModalState);

    // -----------------------------------------------------------------------
    // Upload Execution, TUS Resilience, Speed/ETA Telemetry, Auto-Associate
    // -----------------------------------------------------------------------
    function countTransferringUploads() {
      var n = 0;
      drawerItems.forEach(function (it) {
        if (it.kind === 'upload' && isUploadTransferring(it.stage)) n++;
      });
      return n;
    }

    function countActiveServerJobs() {
      var n = 0;
      drawerItems.forEach(function (it) {
        if (it.kind === 'upload' && (isUploadTransferring(it.stage) || it.stage === 'encoding' || it.stage === 'linking')) n++;
      });
      return n;
    }

    function processUploadQueue() {
      if (countTransferringUploads() > 0) return;
      if (countActiveServerJobs() >= 2) return;
      // Pick the oldest queued upload item.
      var nextItem = null;
      for (var i = drawerItems.length - 1; i >= 0; i--) {
        if (drawerItems[i].kind === 'upload' && drawerItems[i].stage === 'queued') {
          nextItem = drawerItems[i];
          break;
        }
      }
      if (!nextItem) return;
      startUploadItem(nextItem);
    }

    function startUploadItem(item) {
      var tusGlobal = (typeof window !== 'undefined' && window.tus) ? window.tus : (typeof tus !== 'undefined' ? tus : null);
      if (!tusGlobal || typeof tusGlobal.Upload !== 'function') {
        item.stage = 'failed';
        item.note = 'Upload client library (tus-js-client) failed to load. Reload this page and try again.';
        addUploadLog(item, 'TUS client unavailable.', 'error');
        savePersistedActivity();
        renderDrawer();
        processUploadQueue();
        return;
      }

      item.stage = 'preparing';
      item.percent = 0;
      item.bytesUploaded = 0;
      item.emaSpeedBps = 0;
      item.lastSampleTime = 0;
      item.lastSampleBytes = 0;
      item.sessionExpired = false;
      item.generation = (item.generation || 0) + 1;
      var gen = item.generation;

      addUploadLog(item, 'Requesting upload job from server…');
      renderDrawer();

      var reqKey = item.requestKey || randomHex32();
      item.requestKey = reqKey;

      apiRequest('uploads', {
        target_type: 'library',
        post_id: 0,
        title: item.title,
        request: reqKey
      }).then(function (job) {
        if (item.generation !== gen || item.stage === 'cancelled') return;
        item.jobId = job.id;
        item.guid = job.guid || '';
        item.jobExpires = Number(job.expires) || 0;
        addUploadLog(item, 'Upload job created (job ' + String(job.id).slice(0, 8) + ', video …' + String(item.guid).slice(-8) + ').');

        if (job.state === 'ready') {
          onUploadReady(item);
          return;
        }
        return apiRequest('uploads/' + job.id + '/authorisation', {});
      }).then(function (auth) {
        if (!auth || item.generation !== gen || item.stage === 'cancelled') return;
        trackSecret(auth.signature);
        item.auth = {
          endpoint: auth.endpoint,
          library: auth.library,
          video: auth.video,
          signature: auth.signature,
          expires: Number(auth.expires) || 0,
          clockOffset: computeClockOffset(auth),
          lastRefreshedAt: 0
        };
        var serverNow = function () { return Math.floor(Date.now() / 1000) + item.auth.clockOffset; };
        var initMins = item.auth.expires ? Math.max(0, Math.round((item.auth.expires - serverNow()) / 60)) : 0;
        addUploadLog(item, 'Authorisation ready (chunk ' + Math.round(CHUNK_SIZE / (1024 * 1024)) + ' MB, signature valid ~' + initMins + 'm).');
        launchTusTransfer(item, gen, false);
      }).catch(function (err) {
        if (item.generation !== gen || item.stage === 'cancelled') return;
        item.stage = 'failed';
        item.sessionExpired = isSessionError(err.status, err.code);
        item.note = item.sessionExpired ? SESSION_EXPIRED_MSG : (err.message || 'Could not start upload.');
        addUploadLog(item, 'Upload start failed: ' + formatApiErrorLog(err, globalSecrets), 'error');
        savePersistedActivity();
        renderDrawer();
        processUploadQueue();
      });
    }

    function launchTusTransfer(item, gen, isResume) {
      var tusGlobal = (typeof window !== 'undefined' && window.tus) ? window.tus : (typeof tus !== 'undefined' ? tus : null);
      var refreshInFlight = null;
      var sessionAborted = false;
      var forceRefreshNext = false;
      var authRetryUsed = false;
      var lastMilestone = item.lastMilestone != null ? item.lastMilestone : -1;

      function serverNow() {
        return Math.floor(Date.now() / 1000) + (item.auth ? item.auth.clockOffset : 0);
      }

      function ensureFreshSignature(forced) {
        if (item.generation !== gen || item.stage === 'cancelled' || item.stage === 'paused' || sessionAborted) {
          var aborted = new Error('Upload aborted.');
          aborted.casAborted = true;
          return Promise.reject(aborted);
        }
        var now = serverNow();
        var remaining = item.auth.expires - now;
        var jobHasHeadroom = !item.jobExpires || (now < item.jobExpires && item.auth.expires < item.jobExpires - 30);
        var needsRefresh = !!forced || (item.auth.expires > 0 && remaining < SIGNATURE_REFRESH_BUFFER && jobHasHeadroom && (now - item.auth.lastRefreshedAt >= 60));
        if (!needsRefresh) return Promise.resolve();
        if (!refreshInFlight) {
          addUploadLog(item, forced ? 'Refreshing upload signature after authorisation rejection…' : 'Upload signature expires in ~' + Math.max(0, remaining) + 's; refreshing…', forced ? 'warn' : 'info');
          refreshInFlight = apiRequest('uploads/' + item.jobId + '/authorisation', {}).then(function (nextAuth) {
            trackSecret(nextAuth.signature);
            item.auth.signature = nextAuth.signature;
            item.auth.expires = Number(nextAuth.expires) || item.auth.expires;
            item.auth.clockOffset = computeClockOffset(nextAuth);
            item.auth.lastRefreshedAt = serverNow();
            var nextMins = Math.max(0, Math.round((item.auth.expires - item.auth.lastRefreshedAt) / 60));
            addUploadLog(item, 'Refreshed Bunny upload signature (valid ~' + nextMins + 'm).');
          }).catch(function (e) {
            if (isSessionError(e.status, e.code)) {
              sessionAborted = true;
              item.sessionExpired = true;
              item.stage = 'failed';
              item.note = SESSION_EXPIRED_MSG;
              addUploadLog(item, 'Signature refresh blocked: ' + formatApiErrorLog(e, globalSecrets), 'error');
              if (item.tusUpload) { try { item.tusUpload.abort(false); } catch (_e) {} }
              savePersistedActivity();
              renderDrawer();
              throw e;
            }
            addUploadLog(item, 'Signature refresh failed: ' + formatApiErrorLog(e, globalSecrets), 'warn');
            if (forced || remaining <= 30) throw e;
          }).finally(function () {
            refreshInFlight = null;
          });
        }
        return refreshInFlight;
      }

      item.stage = 'uploading';
      item.lastSampleTime = Date.now();
      item.lastSampleBytes = item.bytesUploaded || 0;
      addUploadLog(item, (isResume ? 'Resuming' : 'Starting') + ' TUS transfer (' + formatBytes(item.fileMeta.size) + ').');
      renderDrawer();

      item.tusUpload = new tusGlobal.Upload(item.file, {
        endpoint: item.auth.endpoint,
        chunkSize: CHUNK_SIZE,
        retryDelays: RETRY_DELAYS,
        removeFingerprintOnSuccess: true,
        fingerprint: function () {
          return Promise.resolve('cas-bunny-dash:' + item.jobId + ':' + item.fileMeta.size + ':' + (item.file.lastModified || 0));
        },
        headers: {
          LibraryId: item.auth.library,
          VideoId: item.auth.video
        },
        metadata: {
          filetype: item.fileMeta.type || 'application/octet-stream',
          title: item.title
        },
        onBeforeRequest: function (req) {
          var forced = forceRefreshNext;
          forceRefreshNext = false;
          return ensureFreshSignature(forced).then(function () {
            if (item.generation !== gen || sessionAborted) {
              var aborted = new Error('Upload aborted.');
              aborted.casAborted = true;
              throw aborted;
            }
            if (req && typeof req.setHeader === 'function') {
              req.setHeader('AuthorizationSignature', item.auth.signature);
              req.setHeader('AuthorizationExpire', String(item.auth.expires));
            }
          });
        },
        onShouldRetry: function (err, retryAttempt, options) {
          if (item.generation !== gen || item.stage === 'paused' || item.stage === 'cancelled' || sessionAborted) return false;
          if (err && err.causingError && (isSessionError(err.causingError.status, err.causingError.code) || err.causingError.casAborted)) return false;
          var info = extractTusError(err, globalSecrets);
          var online = typeof navigator === 'undefined' || navigator.onLine !== false;
          var delays = (options && options.retryDelays) || RETRY_DELAYS;
          var delay = typeof delays[retryAttempt] === 'number' ? delays[retryAttempt] : 0;

          if ((info.status === 401 || info.status === 403) && !authRetryUsed && online) {
            authRetryUsed = true;
            forceRefreshNext = true;
            item.stage = 'retrying';
            addUploadLog(item, 'TUS HTTP ' + info.status + ' — refreshing signature and retrying once (retry #' + (retryAttempt + 1) + ' in ' + delay + 'ms).', 'warn');
            renderDrawer();
            return true;
          }
          var is4xx = info.status >= 400 && info.status < 500;
          var should = (!is4xx || info.status === 409 || info.status === 423) && online;
          if (should) {
            item.stage = 'retrying';
            addUploadLog(item, 'TUS retry #' + (retryAttempt + 1) + ' in ' + delay + 'ms (' + (info.status ? 'HTTP ' + info.status : 'network error') + ': ' + info.detail + ').', 'warn');
            renderDrawer();
          } else {
            addUploadLog(item, 'TUS error not retryable (' + (info.status ? 'HTTP ' + info.status : 'error') + ': ' + info.detail + ').', 'warn');
            updateUploadTelemetryDom(item);
          }
          return should;
        },
        onProgress: function (done, total) {
          if (item.generation !== gen || item.stage === 'paused' || item.stage === 'cancelled') return;
          if (item.stage === 'retrying') {
            item.stage = 'uploading';
            renderDrawer();
          }
          var nowMs = Date.now();
          if (done > item.bytesUploaded) {
            authRetryUsed = false;
            var dtSec = (nowMs - (item.lastSampleTime || nowMs)) / 1000;
            var dBytes = done - (item.lastSampleBytes || 0);
            if (dtSec > 0 && dBytes > 0) {
              var instantBps = dBytes / dtSec;
              item.emaSpeedBps = item.emaSpeedBps > 0 ? (0.35 * instantBps + 0.65 * item.emaSpeedBps) : instantBps;
              item.lastSampleTime = nowMs;
              item.lastSampleBytes = done;
            }
          }
          item.bytesUploaded = done;
          var pct = total > 0 ? Math.min(100, Math.floor((done / total) * 100)) : 0;
          item.percent = pct;
          var milestone = Math.floor(pct / 10) * 10;
          if (pct >= 10 && milestone > lastMilestone) {
            lastMilestone = milestone;
            item.lastMilestone = milestone;
            var spdTxt = formatSpeed(item.emaSpeedBps);
            addUploadLog(item, 'Upload progress: ' + pct + '% (' + formatBytes(done) + ' / ' + formatBytes(total) + (spdTxt ? ', ' + spdTxt : '') + ').');
          }
          updateUploadTelemetryDom(item);
        },
        onError: function (err) {
          if (item.generation !== gen || item.stage === 'paused' || item.stage === 'cancelled') return;
          if (sessionAborted || (err && err.causingError && isSessionError(err.causingError.status, err.causingError.code))) {
            item.stage = 'failed';
            item.sessionExpired = true;
            item.note = SESSION_EXPIRED_MSG;
            savePersistedActivity();
            renderDrawer();
            processUploadQueue();
            return;
          }
          var info = extractTusError(err, globalSecrets);
          item.stage = 'failed';
          item.note = info.status
            ? ('Upload failed (HTTP ' + info.status + ': ' + info.detail + ').')
            : ('Transfer interrupted: ' + info.detail);
          addUploadLog(item, 'TUS error (' + (info.status ? 'HTTP ' + info.status : 'network/transport') + '): ' + info.detail, 'error');
          savePersistedActivity();
          renderDrawer();
          processUploadQueue();
        },
        onSuccess: function () {
          if (item.generation !== gen || item.stage === 'cancelled') return;
          item.percent = 100;
          item.bytesUploaded = item.fileMeta.size;
          item.stage = 'encoding';
          item.encodeProgress = 0;
          item.tusUpload = null;
          addUploadLog(item, 'TUS upload complete (' + formatBytes(item.fileMeta.size) + '); confirming receipt with server…');
          renderDrawer();

          apiRequest('uploads/' + item.jobId + '/received', {}).then(function (j) {
            if (item.generation !== gen || item.stage === 'cancelled') return;
            item.received = !!(j && j.received);
            if (item.received) {
              addUploadLog(item, 'Server confirmed Bunny received file.');
            } else {
              addUploadLog(item, 'Receipt confirmation returned unconfirmed.', 'warn');
            }
            renderDrawer();
            processUploadQueue();
            pollUploadItem(item, false);
          }).catch(function (e) {
            if (item.generation !== gen || item.stage === 'cancelled') return;
            addUploadLog(item, 'Receipt confirmation failed: ' + formatApiErrorLog(e, globalSecrets), 'error');
            if (isSessionError(e.status, e.code)) {
              item.sessionExpired = true;
              item.note = SESSION_EXPIRED_MSG;
            }
            renderDrawer();
            pollUploadItem(item, false);
          });
        }
      });

      var startCall = function () {
        if (item.generation !== gen || item.stage !== 'uploading') return;
        item.tusUpload.start();
      };
      if (typeof item.tusUpload.findPreviousUploads === 'function') {
        item.tusUpload.findPreviousUploads().then(function (prev) {
          if (item.generation !== gen || item.stage !== 'uploading') return;
          if (prev && prev.length && typeof item.tusUpload.resumeFromPreviousUpload === 'function') {
            addUploadLog(item, 'Resuming from saved TUS upload offset.');
            item.tusUpload.resumeFromPreviousUpload(prev[0]);
          }
          startCall();
        }).catch(startCall);
      } else {
        startCall();
      }
    }

    function pauseUploadItem(item) {
      if (!item || (item.stage !== 'uploading' && item.stage !== 'retrying')) return;
      item.stage = 'paused';
      item.lastSampleTime = 0;
      item.lastSampleBytes = item.bytesUploaded || 0;
      if (item.tusUpload && typeof item.tusUpload.abort === 'function') {
        try { item.tusUpload.abort(false); } catch (e) {}
      }
      addUploadLog(item, 'Upload paused at ' + item.percent + '%.');
      renderDrawer();
    }

    function resumeUploadItem(item) {
      if (!item || item.stage !== 'paused') return;
      item.generation = (item.generation || 0) + 1;
      var gen = item.generation;
      launchTusTransfer(item, gen, true);
    }

    function cancelUploadItem(item) {
      if (!item) return;
      if (typeof window !== 'undefined' && typeof window.confirm === 'function') {
        var ok = window.confirm('Cancel uploading “' + item.title + '”? Any unfinished transfer data will not be used.');
        if (!ok) return;
      }
      item.generation = (item.generation || 0) + 1;
      if (item.pollTimer) {
        clearTimeout(item.pollTimer);
        item.pollTimer = null;
      }
      if (item.tusUpload && typeof item.tusUpload.abort === 'function') {
        try { item.tusUpload.abort(false); } catch (e) {}
      }
      item.tusUpload = null;
      item.stage = 'cancelled';
      item.note = 'Upload cancelled.';
      addUploadLog(item, 'Upload cancelled by user.');

      var finish = function () {
        savePersistedActivity();
        renderDrawer();
        processUploadQueue();
      };
      if (item.jobId) {
        apiRequest('uploads/' + item.jobId + '/cancel', {}).then(finish).catch(function (e) {
          addUploadLog(item, 'Server cancel note: ' + formatApiErrorLog(e, globalSecrets), 'warn');
          finish();
        });
      } else {
        finish();
      }
    }

    function pollUploadItem(item, manual) {
      if (!item || !item.jobId || item.stage === 'cancelled') return;
      var gen = item.generation;
      if (item.pollTimer) {
        clearTimeout(item.pollTimer);
        item.pollTimer = null;
      }
      if (manual) {
        addUploadLog(item, 'Checking Bunny encoding status…');
        updateUploadTelemetryDom(item);
      }

      apiRequest('uploads/' + item.jobId).then(function (j) {
        if (item.generation !== gen || item.stage === 'cancelled') return;
        if (j.guid) item.guid = j.guid;
        var encPct = typeof j.progress === 'number' && j.progress >= 0 && j.progress <= 100 ? Math.floor(j.progress) : 0;
        item.encodeProgress = encPct;
        item.received = item.received || !!j.received;

        if (j.state === 'ready') {
          addUploadLog(item, 'Bunny encoding complete — video is Ready.');
          onUploadReady(item);
          return;
        }
        if (j.state === 'failed' || j.state === 'cancelled') {
          item.stage = j.state === 'failed' ? 'failed' : 'cancelled';
          item.note = j.state === 'failed'
            ? 'Bunny could not process this file. Check that it is a valid video (e.g. MP4 H.264/AAC) and try again.'
            : 'Upload cancelled.';
          addUploadLog(item, 'Bunny status: ' + j.state + '.', j.state === 'failed' ? 'error' : 'warn');
          savePersistedActivity();
          renderDrawer();
          processUploadQueue();
          return;
        }

        var pollKey = j.state + ':' + encPct;
        if (manual || pollKey !== item.lastPollKey) {
          item.lastPollKey = pollKey;
          addUploadLog(item, 'Bunny status: encoding' + (encPct > 0 ? ' (' + encPct + '%)' : '…'));
        }
        updateUploadTelemetryDom(item);
        item.pollTimer = setTimeout(function () {
          if (item.generation === gen && item.stage === 'encoding') {
            pollUploadItem(item, false);
          }
        }, POLL_INTERVAL_MS);
      }).catch(function (e) {
        if (item.generation !== gen || item.stage === 'cancelled') return;
        if (isSessionError(e.status, e.code)) {
          item.stage = 'failed';
          item.sessionExpired = true;
          item.note = SESSION_EXPIRED_MSG;
          addUploadLog(item, 'Status check blocked: ' + formatApiErrorLog(e, globalSecrets), 'error');
          savePersistedActivity();
          renderDrawer();
          return;
        }
        addUploadLog(item, 'Status check failed: ' + formatApiErrorLog(e, globalSecrets), 'warn');
        updateUploadTelemetryDom(item);
        item.pollTimer = setTimeout(function () {
          if (item.generation === gen && item.stage === 'encoding') {
            pollUploadItem(item, false);
          }
        }, POLL_INTERVAL_MS);
      });
    }

    function onUploadReady(item) {
      var dest = item.dest || { mode: 'library' };
      if (dest.mode === 'library') {
        item.stage = 'ready';
        item.percent = 100;
        item.note = 'Uploaded to Bunny library. Unlinked videos stay available for 7 days.';
        addUploadLog(item, 'Video Ready in Bunny library.');
        fetchFreshInventoryQuietly().finally(function () {
          savePersistedActivity();
          renderDrawer();
          processUploadQueue();
        });
        return;
      }

      // Pre-selected Lesson or Course Highlights destination -> invoke hardened POST /cas-bunny/v1/associate!
      item.stage = 'linking';
      addUploadLog(item, 'Auto-assigning Ready video to ' + item.destSummary + '…');
      renderDrawer();

      apiRequest('associate', {
        guid: item.guid,
        mode: dest.mode,
        target_post_id: dest.targetPostId,
        public_approved: dest.mode === 'highlights' ? !!dest.publicApproved : false,
        expected_target_guid: dest.expectedTargetGuid || '',
        expected_source_slots: []
      }).then(function (data) {
        if (data && data.inventory) {
          renderTableFromInventory(data.inventory, data.catalog);
        } else {
          fetchFreshInventoryQuietly();
        }
        item.stage = 'ready';
        item.percent = 100;
        item.note = dest.mode === 'lesson' ? BUILDER_REFRESH_NOTE : ('Assigned as Course Highlights. ' + BUILDER_REFRESH_SIMPLE_NOTE);
        addUploadLog(item, 'Auto-assigned to ' + item.destSummary + '.');
        savePersistedActivity();
        renderDrawer();
        processUploadQueue();
      }).catch(function (err) {
        if (isSessionError(err.status, err.code)) {
          item.stage = 'failed';
          item.sessionExpired = true;
          item.note = SESSION_EXPIRED_MSG;
          addUploadLog(item, 'Auto-assign blocked: ' + formatApiErrorLog(err, globalSecrets), 'error');
          savePersistedActivity();
          renderDrawer();
          processUploadQueue();
          return;
        }
        // Fail-safe on 409 lock/conflict (or any other associate error): Ready video stays safely in Bunny library!
        item.stage = 'action_needed';
        item.percent = 100;
        item.note = (err.message || 'Could not auto-assign destination.') + ' Video is Ready in your library — click Assign now.';
        addUploadLog(item, 'Auto-assign requires action: ' + formatApiErrorLog(err, globalSecrets), 'warn');
        fetchFreshInventoryQuietly().finally(function () {
          savePersistedActivity();
          renderDrawer();
          processUploadQueue();
        });
      });
    }

    function submitUploadSetup() {
      if (!selectedUploadFile) {
        showUploadError('Choose a video file to upload.');
        return;
      }
      var title = uploadTitleInput && uploadTitleInput.value.trim()
        ? uploadTitleInput.value.trim()
        : (filenameStem(selectedUploadFile.name) || 'Untitled Video');

      var dest = { mode: currentUploadDest, targetPostId: 0, expectedTargetGuid: '', publicApproved: false };
      var destSummary = 'Library (assign later)';

      if (currentUploadDest === 'lesson') {
        var cid = uploadCourseSel ? Number(uploadCourseSel.value) || 0 : 0;
        var lid = uploadLessonSel ? Number(uploadLessonSel.value) || 0 : 0;
        var info = (cid && lid) ? findLessonInfo(cid, lid) : null;
        if (!info) {
          showUploadError('Choose a valid course and lesson.');
          return;
        }
        dest.targetPostId = lid;
        dest.expectedTargetGuid = info.lesson.video_guid || '';
        destSummary = info.course.title + ' — ' + info.lesson.title;
      } else if (currentUploadDest === 'highlights') {
        var hCid = uploadHlCourseSel ? Number(uploadHlCourseSel.value) || 0 : 0;
        var hCourse = hCid ? findCourseById(hCid) : null;
        if (!hCourse) {
          showUploadError('Choose a valid course.');
          return;
        }
        if (!uploadConsentCb || !uploadConsentCb.checked) {
          showUploadError('Confirm that this video is approved for public Course Highlights playback.');
          return;
        }
        dest.targetPostId = hCid;
        dest.expectedTargetGuid = hCourse.highlights_guid || '';
        dest.publicApproved = true;
        destSummary = hCourse.title + ' (Course Highlights)';
      }

      var item = {
        id: 'up-' + (++itemSeq) + '-' + Date.now(),
        kind: 'upload',
        title: title,
        file: selectedUploadFile,
        fileMeta: {
          name: selectedUploadFile.name || 'video',
          size: Number(selectedUploadFile.size) || 0,
          type: selectedUploadFile.type || ''
        },
        dest: dest,
        destSummary: destSummary,
        stage: 'queued',
        percent: 0,
        encodeProgress: 0,
        bytesUploaded: 0,
        emaSpeedBps: 0,
        lastSampleTime: 0,
        lastSampleBytes: 0,
        received: false,
        jobId: '',
        guid: '',
        note: '',
        time: formatShortTime(new Date()),
        logs: [],
        logOpen: false,
        sessionExpired: false
      };
      addUploadLog(item, 'Queued "' + item.fileMeta.name + '" (' + formatBytes(item.fileMeta.size) + ') → ' + destSummary + '.');

      drawerItems.unshift(item);
      drawerClosed = false;
      drawerMinimized = false;
      closeUploadModal();
      renderDrawer();
      processUploadQueue();
    }

    if (uploadSubmitBtn) {
      uploadSubmitBtn.addEventListener('click', submitUploadSetup);
    }

    // WordPress Heartbeat nonce refresh for long-open dashboard tabs.
    if (typeof window !== 'undefined' && window.jQuery && typeof window.jQuery === 'function') {
      try {
        window.jQuery(document).on('heartbeat-send', function (e, data) {
          if (data && typeof data === 'object') {
            data.cas_bunny_dashboard = 1;
          }
        });
        window.jQuery(document).on('heartbeat-tick', function (e, data) {
          if (data && typeof data.cas_bunny_rest_nonce === 'string' && data.cas_bunny_rest_nonce) {
            config.nonce = data.cas_bunny_rest_nonce;
            trackSecret(config.nonce);
          }
        });
      } catch (e) {}
    }

    // Global keyboard navigation: Escape closes open modal/popover; Tab traps focus inside open modal.
    document.addEventListener('keydown', function (e) {
      var activeModal = null;
      if (uploadModal && !uploadModal.hidden) activeModal = uploadModal;
      else if (assocModal && !assocModal.hidden) activeModal = assocModal;
      else if (spotlightModal && !spotlightModal.hidden) activeModal = spotlightModal;

      if (e.key === 'Escape') {
        if (activeModal === uploadModal) {
          closeUploadModal();
        } else if (activeModal === assocModal) {
          closeAssocModal();
        } else if (activeModal === spotlightModal) {
          closeSpotlight();
        } else if (colPopover && !colPopover.hidden) {
          setPopoverOpen(false);
        }
        return;
      }
      if (e.key === 'Tab' && activeModal) {
        var focusable = getModalFocusable(activeModal);
        if (!focusable.length) {
          if (typeof e.preventDefault === 'function') e.preventDefault();
          return;
        }
        var first = focusable[0];
        var last = focusable[focusable.length - 1];
        var activeEl = document.activeElement;
        if (e.shiftKey) {
          if (!activeEl || activeEl === first || !activeModal.contains(activeEl)) {
            if (typeof e.preventDefault === 'function') e.preventDefault();
            if (typeof last.focus === 'function') last.focus();
          }
        } else {
          if (!activeEl || activeEl === last || !activeModal.contains(activeEl)) {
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
