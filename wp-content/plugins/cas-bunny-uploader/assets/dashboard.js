/* Bunny Video Dashboard interactions: filters, search, column chooser, GUID copy,
 * Spotlight signed preview modal, Heartbeat nonce refresh, and accessible Change Association modal. */
(function () {
  'use strict';

  var STORAGE_KEY = 'cas_bunny_dashboard_cols_v1';
  var PREVIEW_EXPIRY_WARN_MS = 55 * 60 * 1000;
  var SESSION_EXPIRED_MSG = 'Your session expired or changed. Reload this page to continue.';
  var BUILDER_REFRESH_NOTE = 'If Course Builder is open in another tab, refresh it to see the updated video.';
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
    return status === 401 || status === 403 || code === 'rest_cookie_invalid_nonce' || code === 'cas_bunny_unauthorized';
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

    var state = {
      catalog: { courses: [] },
      videos: {}
    };

    // Parse bootstrap JSON embedded in page markup (works in both WP and isolated renders).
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

    var noticeEl = root.querySelector('#cas-bd-notice');
    var noticeTitleEl = root.querySelector('#cas-bd-notice-title');
    var noticeNoteEl = root.querySelector('#cas-bd-notice-note');
    var noticeDismissBtn = root.querySelector('#cas-bd-notice-dismiss');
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

    // Notice banner helpers.
    function showNotice(title, note) {
      if (!noticeEl) return;
      if (noticeTitleEl) noticeTitleEl.textContent = title || '';
      if (noticeNoteEl) noticeNoteEl.textContent = note || '';
      noticeEl.hidden = false;
    }

    function hideNotice() {
      if (noticeEl) noticeEl.hidden = true;
    }

    if (noticeDismissBtn) {
      noticeDismissBtn.addEventListener('click', hideNotice);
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

    function bindCopyButtons(scope) {
      Array.prototype.forEach.call((scope || root).querySelectorAll('[data-copy-guid]'), function (btn) {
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
    }
    bindCopyButtons(root);

    // Shared modal accessibility helpers (focus trap & hidden-ancestor check).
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

    function populateLessonCourses(preferredCourseId) {
      if (!selectCourse) return 0;
      clearSelect(selectCourse);
      var courses = getCourses();
      if (!courses.length) {
        selectCourse.appendChild(makeOption('', 'No editable courses available', true));
        selectCourse.value = '';
        return 0;
      }
      var chosenId = 0;
      for (var i = 0; i < courses.length; i++) {
        if (Number(courses[i].id) === Number(preferredCourseId)) {
          chosenId = Number(courses[i].id);
          break;
        }
      }
      if (!chosenId) {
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
        selectCourse.appendChild(makeOption(c.id, label, Number(c.id) === chosenId));
      });
      selectCourse.value = String(chosenId);
      return chosenId;
    }

    function populateLessonsForCourse(courseId, preferredLessonId) {
      if (!selectLesson) return 0;
      clearSelect(selectLesson);
      var course = findCourseById(courseId);
      var video = getVideoByGuid(currentAssocGuid);
      if (!course || !Array.isArray(course.topics) || !course.topics.length) {
        selectLesson.appendChild(makeOption('', 'No lessons in this course', true));
        selectLesson.value = '';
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
            if (video && l.video_guid === video.guid) {
              tags.push('current');
            } else {
              tags.push('has video' + (l.video_title ? ': ' + l.video_title : ''));
            }
          }
          var text = l.title + (tags.length ? ' [' + tags.join(' · ') + ']' : '');
          grp.appendChild(makeOption(l.id, text, Number(l.id) === chosenLessonId));
        });
        selectLesson.appendChild(grp);
      });
      selectLesson.value = chosenLessonId ? String(chosenLessonId) : '';
      return chosenLessonId;
    }

    function populateHighlightsCourses(preferredCourseId) {
      if (!selectHighlightsCourse) return 0;
      clearSelect(selectHighlightsCourse);
      var courses = getCourses();
      var video = getVideoByGuid(currentAssocGuid);
      if (!courses.length) {
        selectHighlightsCourse.appendChild(makeOption('', 'No editable courses available', true));
        selectHighlightsCourse.value = '';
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
          if (video && c.highlights_guid === video.guid) {
            tags.push('current Highlights');
          } else {
            tags.push('has Highlights' + (c.highlights_title ? ': ' + c.highlights_title : ''));
          }
        }
        var label = c.title + (tags.length ? ' [' + tags.join(' · ') + ']' : '');
        selectHighlightsCourse.appendChild(makeOption(c.id, label, Number(c.id) === chosenId));
      });
      selectHighlightsCourse.value = String(chosenId);
      return chosenId;
    }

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
          // Warn about displaced video on destination lesson.
          var existingGuid = targetInfo.lesson.video_guid || '';
          if (existingGuid && existingGuid !== video.guid) {
            var existingName = targetInfo.lesson.video_title || (existingGuid === 'non_bunny' ? 'existing embedded video' : existingGuid.slice(0, 8));
            warnings.push(
              'Overwrite warning: ' + targetInfo.course.title + ' — ' + targetInfo.lesson.title +
              ' currently uses “' + existingName + '”. Saving will replace it and start its 7-day auto-purge timer if unused elsewhere.'
            );
          }
          // Warn about vacated source slot(s).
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
      var selectedCourse = populateLessonCourses(initialCourseId);
      populateLessonsForCourse(selectedCourse, initialLessonId);
      populateHighlightsCourses(initialCourseId);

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
        populateLessonsForCourse(Number(selectCourse.value) || 0, 0);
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

    // Re-render dashboard table & KPI counters in-place from fresh inventory + catalog.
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
          '<td class="cas-bd-cell-action">' + actionCell + '</td>' +
          '<td data-cas-col="storage" class="cas-bd-num"' + (colPrefs.storage ? '' : ' hidden') + '>' + escapeHtml(v.storage_formatted || '') + '</td>' +
          '<td data-cas-col="resolution"' + (colPrefs.resolution ? '' : ' hidden') + '>' + escapeHtml(v.resolution_label || '—') + '</td>' +
          '<td data-cas-col="format"' + (colPrefs.format ? '' : ' hidden') + '>' + escapeHtml(v.format_label || '') + '</td>' +
          '<td data-cas-col="guid"' + (colPrefs.guid ? '' : ' hidden') + '><div class="cas-bd-guid-wrap"><code class="cas-bd-guid">' + escapeHtml(v.guid) + '</code>' +
            '<button type="button" class="cas-bd-copy-guid" data-copy-guid="' + escapeHtml(v.guid) + '">Copy</button></div></td>' +
          '<td data-cas-col="views" class="cas-bd-num"' + (colPrefs.views ? '' : ' hidden') + '>' + escapeHtml(Number(v.views || 0).toLocaleString()) + '</td>' +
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
          showNotice('Video list refreshed.', 'Latest course and lesson associations loaded.');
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
            if (isSessionError(resp.status, code)) {
              showAssocError(SESSION_EXPIRED_MSG, { showReload: true });
            } else if (resp.status === 409 && (code === 'cas_bunny_conflict' || errData.refresh_required)) {
              showAssocError((data && data.message) || 'This association changed in another tab. Refresh the list and try again.', { showRefresh: true });
            } else {
              showAssocError((data && data.message) || 'The association could not be saved. Please try again.');
            }
            updateAssocWarningsAndButton();
            return;
          }

          var savedGuid = video.guid;
          if (data.inventory) {
            renderTableFromInventory(data.inventory, data.catalog);
          }
          // Restore focus to the refreshed row's action button when available.
          var refreshedTrigger = root.querySelector('[data-cas-assoc-trigger][data-guid="' + savedGuid + '"]');
          if (refreshedTrigger) {
            lastAssocFocused = refreshedTrigger;
          }
          closeAssocModal();
          showNotice(data.message || 'Video association updated.', BUILDER_REFRESH_NOTE);
        });
      }).catch(function () {
        assocSaving = false;
        showAssocError('Could not reach the server. Check your connection and try again.');
        updateAssocWarningsAndButton();
      });
    }

    if (assocSaveBtn) {
      assocSaveBtn.addEventListener('click', submitAssociation);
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
          }
        });
      } catch (e) {}
    }

    // Global keyboard navigation: Escape closes open modal/popover; Tab traps focus inside open modal.
    document.addEventListener('keydown', function (e) {
      var activeModal = null;
      if (assocModal && !assocModal.hidden) activeModal = assocModal;
      else if (spotlightModal && !spotlightModal.hidden) activeModal = spotlightModal;

      if (e.key === 'Escape') {
        if (activeModal === assocModal) {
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
