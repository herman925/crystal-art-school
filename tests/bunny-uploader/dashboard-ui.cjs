// Offline DOM unit tests for assets/dashboard.js:
// - Filter tabs, instant search, column chooser persistence, GUID copy fallback
// - Spotlight signed preview modal (expiry warning, focus trap, iframe cleanup)
// - Accessible Change Association modal:
//   opening (Assign vs Change), mode switching, Lesson/Highlights dropdowns & optgroups,
//   live overwrite & move warnings, public-playback checkbox gating, Disassociate flow,
//   401/403 session-expired reload prompt, 409 conflict Refresh list flow,
//   Escape / Tab focus trap / focus restoration, Heartbeat nonce update, and post-save refresh.
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('wp-content/plugins/cas-bunny-uploader/assets/dashboard.js', 'utf8');

class FakeEl {
  constructor(tag, attrs = {}) {
    this.tagName = tag.toUpperCase();
    this.attrs = Object.assign({}, attrs);
    this.children = [];
    this.listeners = {};
    this.hidden = !!attrs.hidden;
    this.checked = !!attrs.checked;
    this.disabled = !!attrs.disabled;
    this.value = attrs.value != null ? String(attrs.value) : '';
    this.textContent = '';
    this.style = {};
    this.focused = false;
    this._innerHTML = '';
    this.classList = {
      _set: new Set((attrs.class || '').split(/\s+/).filter(Boolean)),
      toggle(c, on) { if (on) this._set.add(c); else this._set.delete(c); },
      contains(c) { return this._set.has(c); },
    };
  }
  get innerHTML() { return this._innerHTML; }
  set innerHTML(v) { this._innerHTML = String(v); if (v === '') this.children = []; }
  appendChild(child) { child.parentNode = this; this.children.push(child); return child; }
  removeChild(child) {
    const idx = this.children.indexOf(child);
    if (idx >= 0) this.children.splice(idx, 1);
    child.parentNode = null;
    return child;
  }
  getAttribute(k) { return Object.prototype.hasOwnProperty.call(this.attrs, k) ? String(this.attrs[k]) : null; }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  addEventListener(ev, fn) { (this.listeners[ev] = this.listeners[ev] || []).push(fn); }
  dispatch(ev, payload = {}) {
    const evt = Object.assign({ target: this, stopPropagation() {} }, payload);
    for (const fn of this.listeners[ev] || []) fn(evt);
  }
  focus() { this.focused = true; if (this._doc) this._doc.activeElement = this; }
  select() {}
  contains(node) { return node === this || this.children.some(c => c.contains && c.contains(node)); }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
  querySelectorAll(sel) {
    const out = [];
    const matchCompound = (el, part) => {
      part = part.trim();
      if (part === '#cas-bd-tbody tr.cas-bd-row') return el.tagName === 'TR' && el.classList.contains('cas-bd-row');
      // Handle multiple bracket attrs like [data-cas-assoc-trigger][data-guid="..."]
      const multi = part.match(/^(\[[^\]]+\]){2,}$/);
      if (multi) {
        const brackets = part.match(/\[[^\]]+\]/g) || [];
        return brackets.every(b => matchCompound(el, b));
      }
      if (part.startsWith('#')) return el.attrs.id === part.slice(1);
      if (part.startsWith('.')) return el.classList.contains(part.slice(1));
      if (part === 'iframe') return el.tagName === 'IFRAME';
      if (part === 'button') return el.tagName === 'BUTTON';
      if (part === 'a[href]') return el.tagName === 'A' && el.getAttribute('href') !== null;
      if (part === 'input') return el.tagName === 'INPUT';
      if (part === 'select') return el.tagName === 'SELECT';
      if (part === 'textarea') return el.tagName === 'TEXTAREA';
      if (part === 'option') return el.tagName === 'OPTION';
      if (part === 'optgroup') return el.tagName === 'OPTGROUP';
      const attrEq = part.match(/^\[([a-z0-9-]+)="([^"]*)"\]$/i);
      if (attrEq) return el.getAttribute(attrEq[1]) === attrEq[2];
      const attrAny = part.match(/^\[([a-z0-9-]+)\]$/i);
      if (attrAny) return el.getAttribute(attrAny[1]) !== null;
      return false;
    };
    const parts = sel.split(',');
    const match = (el) => parts.some(p => matchCompound(el, p));
    const walk = (n) => {
      for (const c of n.children) {
        if (match(c)) out.push(c);
        walk(c);
      }
    };
    walk(this);
    return out;
  }
}

const GUID_LINKED = '50a79b27-a32b-4a0f-9d53-81bbc065c7c3';
const GUID_UNLINKED = '9846596e-5f9c-47cc-8f4a-acd37762e75e';
const GUID_OTHER = '22222222-2222-4222-8222-222222222222';

function defaultBootstrap() {
  return {
    refreshUrl: 'https://crystalau.com/wp-admin/admin.php?page=cas-bunny-dashboard&refresh=1&_wpnonce=abc',
    catalog: {
      courses: [
        {
          id: 34,
          title: 'Watercolour Trees',
          status: 'publish',
          status_short: '',
          highlights_guid: '',
          highlights_title: '',
          topics: [
            {
              id: 201,
              title: 'Phase 1: Foundations',
              lessons: [
                { id: 101, title: 'Intro Sketching', status: 'publish', status_short: '', video_guid: GUID_LINKED, video_title: 'Intro Sketching' },
                { id: 102, title: 'Brush Control', status: 'publish', status_short: '', video_guid: GUID_OTHER, video_title: 'Old Brush Demo' },
              ],
            },
          ],
        },
        {
          id: 35,
          title: 'Autumn Landscapes',
          status: 'draft',
          status_short: 'Draft',
          highlights_guid: GUID_OTHER,
          highlights_title: 'Old Autumn Trailer',
          topics: [
            {
              id: 202,
              title: 'Skies',
              lessons: [
                { id: 103, title: 'Sky Washes', status: 'draft', status_short: 'Draft', video_guid: '', video_title: '' },
              ],
            },
          ],
        },
      ],
    },
    videos: {
      [GUID_LINKED]: {
        guid: GUID_LINKED,
        title: 'Intro Sketching',
        status_key: 'ready',
        status_label: 'Ready',
        duration_formatted: '2:46',
        course_id: 34,
        course_title: 'Watercolour Trees',
        role_type: 'lesson',
        role_label: 'Lesson',
        lesson_id: 101,
        lesson_title: 'Intro Sketching',
        action_state: 'change',
        tutor_slots: [{ key: 'lesson:101', post_type: 'lesson', post_id: 101, role: 'lesson', course_id: 34, course_title: 'Watercolour Trees', lesson_title: 'Intro Sketching' }],
      },
      [GUID_UNLINKED]: {
        guid: GUID_UNLINKED,
        title: 'Unused Orphan',
        status_key: 'ready',
        status_label: 'Ready',
        duration_formatted: '15:59',
        course_id: 0,
        course_title: '',
        role_type: 'unassociated',
        role_label: '',
        lesson_id: 0,
        lesson_title: '',
        action_state: 'assign',
        tutor_slots: [],
      },
    },
  };
}

function buildDom(initialStore = {}, options = {}) {
  const store = new Map(Object.entries(initialStore));
  let fakeNow = options.now || 1766656800000;
  let execCopies = [];
  let bodyChildren = [];
  let reloaded = false;
  const fetchCalls = [];
  const docListeners = {};
  const jqHandlers = {};

  const doc = {
    readyState: 'complete',
    activeElement: null,
    body: {
      appendChild(el) { bodyChildren.push(el); },
      removeChild(el) { bodyChildren = bodyChildren.filter(x => x !== el); },
    },
    querySelector: (sel) => (sel === '[data-cas-bunny-dashboard]' ? root : root.querySelector(sel)),
    createElement: (tag) => { const el = new FakeEl(tag); el._doc = doc; return el; },
    execCommand: (cmd) => {
      if (cmd === 'copy' && bodyChildren.length) {
        execCopies.push(bodyChildren[bodyChildren.length - 1].value);
        return true;
      }
      return false;
    },
    addEventListener: (ev, fn) => { (docListeners[ev] = docListeners[ev] || []).push(fn); },
    dispatchDoc: (ev, payload) => { for (const fn of docListeners[ev] || []) fn(payload); },
  };
  const mk = (tag, attrs = {}) => { const el = new FakeEl(tag, attrs); el._doc = doc; return el; };
  const root = mk('div', { 'data-cas-bunny-dashboard': 'manage' });

  const bootScript = mk('script', { id: 'cas-bd-bootstrap', type: 'application/json' });
  bootScript.textContent = JSON.stringify(options.bootstrap || defaultBootstrap());

  const noticeEl = mk('div', { id: 'cas-bd-notice', hidden: true });
  const noticeTitleEl = mk('strong', { id: 'cas-bd-notice-title' });
  const noticeNoteEl = mk('span', { id: 'cas-bd-notice-note' });
  const noticeDismissBtn = mk('button', { id: 'cas-bd-notice-dismiss' });
  noticeEl.appendChild(noticeTitleEl);
  noticeEl.appendChild(noticeNoteEl);
  noticeEl.appendChild(noticeDismissBtn);

  const kpiTotal = mk('strong', { 'data-cas-kpi': 'total' });
  const kpiInUse = mk('strong', { 'data-cas-kpi': 'in_use' });
  const kpiUnassoc = mk('strong', { 'data-cas-kpi': 'unassociated' });
  const tabCountAll = mk('span', { 'data-cas-tab-count': 'all' });
  const tabCountInUse = mk('span', { 'data-cas-tab-count': 'in_use' });
  const tabCountUnassoc = mk('span', { 'data-cas-tab-count': 'unassociated' });
  const tabCountProc = mk('span', { 'data-cas-tab-count': 'processing_failed' });

  const tabAll = mk('button', { 'data-cas-filter': 'all', class: 'cas-bd-tab is-active' });
  const tabInUse = mk('button', { 'data-cas-filter': 'in_use', class: 'cas-bd-tab' });
  const tabUnassoc = mk('button', { 'data-cas-filter': 'unassociated', class: 'cas-bd-tab' });
  const tabProc = mk('button', { 'data-cas-filter': 'processing_failed', class: 'cas-bd-tab' });
  const search = mk('input', { id: 'cas-bd-search' });
  const emptyFilter = mk('p', { id: 'cas-bd-empty-filter', hidden: true });

  const colToggleBtn = mk('button', { id: 'cas-bd-col-toggle' });
  const colPopover = mk('div', { id: 'cas-bd-col-popover', hidden: true });
  const colCbs = {};
  for (const col of ['status', 'duration', 'storage', 'resolution', 'format', 'guid', 'views']) {
    const cb = mk('input', { 'data-cas-col-toggle': col, checked: col === 'status' || col === 'duration' });
    colCbs[col] = cb;
    colPopover.appendChild(cb);
  }

  const colCells = {};
  for (const col of ['status', 'duration', 'storage', 'resolution', 'format', 'guid', 'views']) {
    const cell = mk('td', { 'data-cas-col': col, hidden: !(col === 'status' || col === 'duration') });
    colCells[col] = cell;
    root.appendChild(cell);
  }

  const copyBtn = mk('button', { 'data-copy-guid': GUID_LINKED });
  copyBtn.textContent = 'Copy';

  const tbody = mk('tbody', { id: 'cas-bd-tbody' });
  const row1 = mk('tr', { class: 'cas-bd-row', 'data-cas-guid': GUID_LINKED, 'data-cas-in-use': '1', 'data-cas-status': 'ready', 'data-cas-search': 'intro sketching trees 50a79b27' });
  const row2 = mk('tr', { class: 'cas-bd-row', 'data-cas-guid': GUID_UNLINKED, 'data-cas-in-use': '0', 'data-cas-status': 'ready', 'data-cas-search': 'unused orphan 9846596e' });
  const row3 = mk('tr', { class: 'cas-bd-row', 'data-cas-guid': '77777777-7777-4777-8777-777777777777', 'data-cas-in-use': '1', 'data-cas-status': 'processing', 'data-cas-search': 'encoding clip 77777777' });

  const changeBtn = mk('button', { 'data-cas-assoc-trigger': '', 'data-guid': GUID_LINKED });
  changeBtn.textContent = 'Change';
  const assignBtn = mk('button', { 'data-cas-assoc-trigger': '', 'data-guid': GUID_UNLINKED });
  assignBtn.textContent = 'Assign';
  row1.appendChild(changeBtn);
  row2.appendChild(assignBtn);
  tbody.appendChild(row1);
  tbody.appendChild(row2);
  tbody.appendChild(row3);

  const previewAssoc = mk('button', {
    'data-cas-preview-trigger': '',
    'data-preview-url': 'https://iframe.mediadelivery.net/embed/734616/50a79b27?token=tok1',
    'data-title': 'Intro Sketching',
    'data-course': 'Watercolour Trees',
    'data-placement': 'Lesson: Intro Sketching',
    'data-status': 'Ready',
    'data-duration': '2:46',
    'data-storage': '291.8 MB',
    'data-resolution': '1080p · 1920×1080 · 25 fps',
    'data-format': 'HLS Stream',
    'data-uploaded-uk': '24 Dec 2026, 13:28 GMT',
    'data-uploaded-hk': '24 Dec 2026, 21:28 HKT',
    'data-purge-uk': '',
    'data-purge-hk': '',
    'data-purge-rel': '',
  });
  const previewUnassoc = mk('button', {
    'data-cas-preview-trigger': '',
    'data-preview-url': 'https://iframe.mediadelivery.net/embed/734616/9846596e?token=tok2',
    'data-title': 'Unused Orphan',
    'data-course': 'Not linked',
    'data-placement': 'Not linked on site',
    'data-status': 'Ready',
    'data-duration': '15:59',
    'data-storage': '1.37 GB',
    'data-resolution': '1080p · 1920×1080 · x264',
    'data-format': 'HLS / .mp4',
    'data-uploaded-uk': '24 Dec 2026, 13:28 GMT',
    'data-uploaded-hk': '24 Dec 2026, 21:28 HKT',
    'data-purge-uk': '31 Dec 2026, 10:00 GMT',
    'data-purge-hk': '31 Dec 2026, 18:00 HKT',
    'data-purge-rel': 'In 6 days',
  });

  // Spotlight modal
  const modal = mk('div', { id: 'cas-bd-spotlight', hidden: true });
  const modalTitle = mk('h2', { id: 'cas-bd-spotlight-title' });
  const modalCloseBtn = mk('button', { class: 'cas-bd-modal-close', 'data-cas-modal-close': '' });
  const modalExpiry = mk('div', { id: 'cas-bd-spotlight-expiry', hidden: true });
  const modalRefreshLink = mk('a', { class: 'cas-bd-modal-refresh-link', href: '#refresh' });
  modalExpiry.appendChild(modalRefreshLink);
  const modalPlayer = mk('div', { id: 'cas-bd-spotlight-player' });
  const modalLoading = mk('div', { id: 'cas-bd-spotlight-loading', hidden: true });
  modalPlayer.appendChild(modalLoading);
  const modalBackdrop = mk('div', { class: 'cas-bd-modal-backdrop', 'data-cas-modal-close': '' });
  const metaEls = {};
  for (const key of ['course', 'placement', 'status', 'duration', 'storage', 'resolution', 'format', 'uploaded', 'purge']) {
    metaEls[key] = mk('dd', { 'data-meta': key });
    modal.appendChild(metaEls[key]);
  }
  const purgeRow = mk('div', { 'data-meta-purge-row': '', hidden: true });
  modal.appendChild(purgeRow);
  modal.appendChild(modalTitle);
  modal.appendChild(modalCloseBtn);
  modal.appendChild(modalExpiry);
  modal.appendChild(modalPlayer);
  modal.appendChild(modalBackdrop);

  // Change Association modal
  const assocModal = mk('div', { id: 'cas-bd-assoc-modal', hidden: true });
  const assocBackdrop = mk('div', { class: 'cas-bd-modal-backdrop', 'data-cas-assoc-close': '' });
  const assocCloseBtn = mk('button', { class: 'cas-bd-assoc-close', 'data-cas-assoc-close': '' });
  const assocTitleEl = mk('h2', { id: 'cas-bd-assoc-title' });
  const assocVideoTitleEl = mk('div', { id: 'cas-bd-assoc-video-title' });
  const assocVideoMetaEl = mk('div', { id: 'cas-bd-assoc-video-meta' });
  const modeLessonWrap = mk('label', { 'data-cas-mode-wrap': 'lesson' });
  const modeLessonRadio = mk('input', { id: 'cas-bd-mode-lesson', type: 'radio', value: 'lesson' });
  modeLessonWrap.appendChild(modeLessonRadio);
  const modeHighlightsWrap = mk('label', { 'data-cas-mode-wrap': 'highlights' });
  const modeHighlightsRadio = mk('input', { id: 'cas-bd-mode-highlights', type: 'radio', value: 'highlights' });
  modeHighlightsWrap.appendChild(modeHighlightsRadio);
  const modeDisassocWrap = mk('label', { id: 'cas-bd-mode-disassociate-wrap', 'data-cas-mode-wrap': 'disassociate', hidden: true });
  const modeDisassocRadio = mk('input', { id: 'cas-bd-mode-disassociate', type: 'radio', value: 'disassociate' });
  modeDisassocWrap.appendChild(modeDisassocRadio);

  const panelLesson = mk('div', { id: 'cas-bd-panel-lesson' });
  const selectCourse = mk('select', { id: 'cas-bd-select-course' });
  const selectLesson = mk('select', { id: 'cas-bd-select-lesson' });
  panelLesson.appendChild(selectCourse);
  panelLesson.appendChild(selectLesson);

  const panelHighlights = mk('div', { id: 'cas-bd-panel-highlights', hidden: true });
  const selectHighlightsCourse = mk('select', { id: 'cas-bd-select-highlights-course' });
  const publicConsentCb = mk('input', { id: 'cas-bd-public-consent', type: 'checkbox' });
  panelHighlights.appendChild(selectHighlightsCourse);
  panelHighlights.appendChild(publicConsentCb);

  const panelDisassoc = mk('div', { id: 'cas-bd-panel-disassociate', hidden: true });
  const assocWarningEl = mk('div', { id: 'cas-bd-assoc-warning', hidden: true });
  const assocErrorEl = mk('div', { id: 'cas-bd-assoc-error', hidden: true });
  const assocErrorTextEl = mk('p', { id: 'cas-bd-assoc-error-text' });
  const assocErrorActionsEl = mk('div', { id: 'cas-bd-assoc-error-actions', hidden: true });
  const assocRefreshBtn = mk('button', { id: 'cas-bd-assoc-refresh-btn', hidden: true });
  const assocReloadBtn = mk('button', { id: 'cas-bd-assoc-reload-btn', hidden: true });
  assocErrorActionsEl.appendChild(assocRefreshBtn);
  assocErrorActionsEl.appendChild(assocReloadBtn);
  assocErrorEl.appendChild(assocErrorTextEl);
  assocErrorEl.appendChild(assocErrorActionsEl);

  const assocCancelBtn = mk('button', { id: 'cas-bd-assoc-cancel', 'data-cas-assoc-close': '' });
  const assocSaveBtn = mk('button', { id: 'cas-bd-assoc-save', disabled: true });

  for (const n of [
    assocBackdrop, assocCloseBtn, assocTitleEl, assocVideoTitleEl, assocVideoMetaEl,
    modeLessonWrap, modeHighlightsWrap, modeDisassocWrap,
    panelLesson, panelHighlights, panelDisassoc,
    assocWarningEl, assocErrorEl, assocCancelBtn, assocSaveBtn,
  ]) {
    assocModal.appendChild(n);
  }

  for (const n of [
    bootScript, noticeEl, kpiTotal, kpiInUse, kpiUnassoc, tabCountAll, tabCountInUse, tabCountUnassoc, tabCountProc,
    tabAll, tabInUse, tabUnassoc, tabProc, search, emptyFilter, colToggleBtn, colPopover, copyBtn,
    tbody, previewAssoc, previewUnassoc, modal, assocModal,
  ]) {
    root.appendChild(n);
  }

  class FakeDate extends Date {
    constructor(...args) { super(...(args.length ? args : [fakeNow])); }
    static now() { return fakeNow; }
  }

  const fakeFetch = (url, init) => {
    fetchCalls.push({ url, init });
    if (typeof options.fetchHandler === 'function') {
      return options.fetchHandler(url, init);
    }
    return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ ok: true, message: 'Saved.' }) });
  };

  const fakeJQuery = () => ({
    on(ev, fn) { (jqHandlers[ev] = jqHandlers[ev] || []).push(fn); },
  });

  const win = {
    casBunnyDashboard: {
      restRoot: 'https://crystalau.com/wp-json/cas-bunny/v1/',
      nonce: 'initial-nonce-123',
      refreshUrl: 'https://crystalau.com/wp-admin/admin.php?page=cas-bunny-dashboard&refresh=1&_wpnonce=abc',
    },
    jQuery: fakeJQuery,
    location: { reload() { reloaded = true; }, assign() {} },
    localStorage: {
      getItem: (k) => (store.has(k) ? store.get(k) : null),
      setItem: (k, v) => store.set(k, String(v)),
    },
  };
  const nav = {};
  if (options.clipboardReject) {
    nav.clipboard = { writeText: () => Promise.reject(new Error('Clipboard denied')) };
  }

  vm.runInNewContext(source, { document: doc, window: win, navigator: nav, Date: FakeDate, fetch: fakeFetch, setTimeout, console });

  return {
    tabAll, tabInUse, tabUnassoc, tabProc, search, emptyFilter,
    colToggleBtn, colPopover, colCbs, colCells, copyBtn,
    tbody, row1, row2, row3, changeBtn, assignBtn, previewAssoc, previewUnassoc,
    noticeEl, noticeTitleEl, noticeNoteEl, kpiTotal, kpiInUse, kpiUnassoc,
    modal, modalTitle, modalPlayer, modalLoading, modalExpiry, modalRefreshLink, modalCloseBtn, modalBackdrop, metaEls, purgeRow,
    assocModal, assocBackdrop, assocCloseBtn, assocTitleEl, assocVideoTitleEl, assocVideoMetaEl,
    modeLessonRadio, modeHighlightsRadio, modeDisassocRadio, modeDisassocWrap,
    panelLesson, panelHighlights, panelDisassoc,
    selectCourse, selectLesson, selectHighlightsCourse, publicConsentCb,
    assocWarningEl, assocErrorEl, assocErrorTextEl, assocRefreshBtn, assocReloadBtn, assocCancelBtn, assocSaveBtn,
    doc, store, execCopies, fetchCalls, jqHandlers,
    wasReloaded() { return reloaded; },
    setNow(ms) { fakeNow = ms; },
  };
}

// 1. Filter tabs & instant search
{
  const ui = buildDom();
  assert.equal(ui.row1.hidden, false);
  assert.equal(ui.row2.hidden, false);
  assert.equal(ui.row3.hidden, false);

  ui.tabUnassoc.dispatch('click');
  assert.equal(ui.row1.hidden, true);
  assert.equal(ui.row2.hidden, false);
  assert.equal(ui.row3.hidden, true);

  ui.tabProc.dispatch('click');
  assert.equal(ui.row1.hidden, true);
  assert.equal(ui.row2.hidden, true);
  assert.equal(ui.row3.hidden, false);

  ui.tabAll.dispatch('click');
  ui.search.value = '50a79b27';
  ui.search.dispatch('input');
  assert.equal(ui.row1.hidden, false);
  assert.equal(ui.row2.hidden, true);
  assert.equal(ui.row3.hidden, true);

  ui.search.value = 'no-match-xyz';
  ui.search.dispatch('input');
  assert.equal(ui.emptyFilter.hidden, false);
}

// 2. Columns chooser toggles & localStorage persistence
{
  const ui = buildDom();
  assert.equal(ui.colCells.storage.hidden, true);
  assert.equal(ui.colCells.views.hidden, true);

  ui.colToggleBtn.dispatch('click');
  assert.equal(ui.colPopover.hidden, false);

  ui.colCbs.storage.checked = true;
  ui.colCbs.storage.dispatch('change');
  ui.colCbs.resolution.checked = true;
  ui.colCbs.resolution.dispatch('change');
  ui.colCbs.guid.checked = true;
  ui.colCbs.guid.dispatch('change');
  assert.equal(ui.colCells.storage.hidden, false);
  assert.equal(ui.colCells.resolution.hidden, false);
  assert.equal(ui.colCells.guid.hidden, false);

  const saved = JSON.parse(ui.store.get('cas_bunny_dashboard_cols_v1'));
  assert.equal(saved.storage, true);
  assert.equal(saved.resolution, true);
  assert.equal(saved.guid, true);
  assert.equal(saved.views, false);

  const ui2 = buildDom({ cas_bunny_dashboard_cols_v1: ui.store.get('cas_bunny_dashboard_cols_v1') });
  assert.equal(ui2.colCells.storage.hidden, false);
  assert.equal(ui2.colCells.resolution.hidden, false);
  assert.equal(ui2.colCells.guid.hidden, false);
  assert.equal(ui2.colCells.views.hidden, true);
}

// 3. Spotlight Video Player Modal
{
  const ui = buildDom();
  ui.previewAssoc.dispatch('click');
  assert.equal(ui.modal.hidden, false);
  assert.equal(ui.modalLoading.hidden, false);
  assert.equal(ui.modalTitle.textContent, 'Intro Sketching');
  assert.equal(ui.purgeRow.hidden, true);
  const iframe1 = ui.modalPlayer.querySelector('iframe');
  assert.ok(iframe1);
  assert.equal(iframe1.src, 'https://iframe.mediadelivery.net/embed/734616/50a79b27?token=tok1');
  iframe1.dispatch('load');
  assert.equal(ui.modalLoading.hidden, true);

  ui.modalCloseBtn.dispatch('click');
  assert.equal(ui.modal.hidden, true);
  assert.equal(iframe1.src, 'about:blank');
  assert.equal(ui.modalPlayer.querySelectorAll('iframe').length, 0);

  ui.previewUnassoc.dispatch('click');
  assert.equal(ui.purgeRow.hidden, false);
  assert.match(ui.metaEls.purge.textContent, /In 6 days.*31 Dec 2026, 10:00 GMT.*31 Dec 2026, 18:00 HKT/);
  ui.doc.dispatchDoc('keydown', { key: 'Escape' });
  assert.equal(ui.modal.hidden, true);
}

// 4. Async tests: L3 Spotlight expiry/clipboard/focus-trap + Item 381 Change Association modal flows
(async () => {
  // 4a. L3 Spotlight expiry + clipboard fallback + focus trap
  {
    const baseMs = 1766656800000;
    const ui = buildDom({}, { now: baseMs, clipboardReject: true });
    ui.copyBtn.dispatch('click');
    await new Promise(r => setImmediate(r));
    assert.deepEqual(ui.execCopies, [GUID_LINKED]);
    assert.equal(ui.copyBtn.textContent, 'Copied');

    ui.setNow(baseMs + 56 * 60 * 1000);
    ui.previewAssoc.dispatch('click');
    assert.equal(ui.modalExpiry.hidden, false);
    assert.equal(ui.doc.activeElement, ui.modalCloseBtn);

    let p1 = false;
    ui.doc.dispatchDoc('keydown', { key: 'Tab', shiftKey: true, preventDefault() { p1 = true; } });
    assert.equal(p1, true);
    assert.equal(ui.doc.activeElement, ui.modalRefreshLink);
    ui.doc.dispatchDoc('keydown', { key: 'Escape' });
    assert.equal(ui.doc.activeElement, ui.previewAssoc);
  }

  // 4b. Item 381: Opening modal on Assign (unlinked) vs Change (linked), optgroups,
  //     live overwrite + move warnings, Highlights public-playback checkbox gating, focus trap & Escape restore
  {
    const ui = buildDom();

    // Open on Assign (unlinked video) -> Disassociate radio hidden
    ui.assignBtn.dispatch('click');
    assert.equal(ui.assocModal.hidden, false, 'Modal opens on Assign click');
    assert.equal(ui.assocTitleEl.textContent, 'Assign video');
    assert.equal(ui.modeDisassocWrap.hidden, true, 'Disassociate option hidden for unlinked video');
    assert.equal(ui.doc.activeElement, ui.assocCloseBtn, 'Focus moves to modal close button on open');
    assert.ok(ui.selectLesson.querySelectorAll('optgroup').length >= 1, 'Lessons grouped by topic optgroup');

    // Escape closes modal and restores focus to Assign button
    ui.doc.dispatchDoc('keydown', { key: 'Escape' });
    assert.equal(ui.assocModal.hidden, true);
    assert.equal(ui.doc.activeElement, ui.assignBtn, 'Escape restores focus to Assign button');

    // Open on Change (linked video currently on lesson 101) -> Disassociate visible
    ui.changeBtn.dispatch('click');
    assert.equal(ui.assocModal.hidden, false);
    assert.equal(ui.assocTitleEl.textContent, 'Change association');
    assert.equal(ui.modeDisassocWrap.hidden, false, 'Disassociate option shown for linked video');
    // Currently selected slot is same slot (lesson 101) -> Save disabled, no warning
    assert.equal(ui.assocSaveBtn.disabled, true, 'Save disabled when unchanged (same slot)');
    assert.equal(ui.assocWarningEl.hidden, true);

    // Choose lesson 102 (holds GUID_OTHER "Old Brush Demo") -> live warning names BOTH displaced video & vacated source slot!
    ui.selectLesson.value = '102';
    ui.selectLesson.dispatch('change');
    assert.equal(ui.assocSaveBtn.disabled, false, 'Save enabled when selecting different lesson');
    assert.equal(ui.assocWarningEl.hidden, false, 'Live warning banner shown on move + overwrite');
    assert.match(ui.assocWarningEl.textContent, /Old Brush Demo/, 'Warning names displaced video');
    assert.match(ui.assocWarningEl.textContent, /7-day auto-purge/, 'Warning notes 7-day auto-purge timer on displaced video');
    assert.match(ui.assocWarningEl.textContent, /Watercolour Trees — Intro Sketching/, 'Warning names vacated source lesson');

    // Switch to Course Highlights mode -> Save disabled until public-playback consent checkbox ticked!
    ui.modeHighlightsRadio.checked = true;
    ui.modeHighlightsRadio.dispatch('change');
    assert.equal(ui.panelHighlights.hidden, false);
    assert.equal(ui.panelLesson.hidden, true);
    assert.equal(ui.assocSaveBtn.disabled, true, 'Course Highlights Save disabled before public-playback checkbox ticked');

    // Select Course 35 (already has Highlights "Old Autumn Trailer") & check consent
    ui.selectHighlightsCourse.value = '35';
    ui.selectHighlightsCourse.dispatch('change');
    assert.match(ui.assocWarningEl.textContent, /Old Autumn Trailer/, 'Highlights overwrite warning names displaced Highlights video');
    assert.equal(ui.assocSaveBtn.disabled, true, 'Still disabled until checkbox checked');
    ui.publicConsentCb.checked = true;
    ui.publicConsentCb.dispatch('change');
    assert.equal(ui.assocSaveBtn.disabled, false, 'Save enabled once Highlights public consent checkbox is ticked');

    // Tab focus trap inside Change Association modal
    ui.assocSaveBtn.focus();
    let trapped = false;
    ui.doc.dispatchDoc('keydown', { key: 'Tab', shiftKey: false, preventDefault() { trapped = true; } });
    assert.equal(trapped, true, 'Tab at last focusable wraps inside association modal');
    assert.equal(ui.doc.activeElement, ui.assocCloseBtn);

    ui.assocCancelBtn.dispatch('click');
    assert.equal(ui.assocModal.hidden, true);
    assert.equal(ui.doc.activeElement, ui.changeBtn, 'Cancel restores focus to Change button');
  }

  // 4c. Item 381: Disassociate flow + Heartbeat nonce refresh + post-save refresh & confirmation banner
  {
    const ui = buildDom({}, {
      fetchHandler: (url, init) => {
        const body = JSON.parse(init.body);
        assert.equal(body.mode, 'disassociate');
        assert.equal(body.guid, GUID_LINKED);
        assert.deepEqual(body.expected_source_slots, ['lesson:101']);
        assert.equal(init.headers['X-WP-Nonce'], 'refreshed-hb-nonce-999', 'Uses Heartbeat-refreshed nonce');
        return Promise.resolve({
          ok: true,
          status: 200,
          json: () => Promise.resolve({
            ok: true,
            action: 'disassociate',
            message: 'Video unlinked. Its 7-day auto-purge timer has started.',
            inventory: {
              summary: { total_count: 2, in_use_count: 0, unassociated_count: 2, processing_failed_count: 0, total_storage_formatted: '1.66 GB', generated_uk: '26 Dec 2026, 12:05 GMT', generated_hk: '26 Dec 2026, 20:05 HKT' },
              videos: [
                {
                  guid: GUID_LINKED, title: 'Intro Sketching', status_key: 'ready', status_label: 'Ready', duration_formatted: '2:46',
                  storage_formatted: '291.8 MB', resolution_label: '1080p', format_label: 'HLS Stream', views: 14,
                  uploaded_uk: '24 Dec 2026, 13:28 GMT', uploaded_hk: '24 Dec 2026, 21:28 HKT',
                  protected: false, in_trash: false, role_type: 'unassociated', role_label: '', action_state: 'assign',
                  estimated_purge_at: 1767269100, estimated_purge_relative: 'In 7 days', estimated_purge_uk: '2 Jan 2027, 12:05 GMT', estimated_purge_hk: '2 Jan 2027, 20:05 HKT',
                  tutor_slots: [], preview_url: 'https://iframe.mediadelivery.net/embed/734616/50a79b27?token=newtok',
                },
              ],
            },
            catalog: defaultBootstrap().catalog,
          }),
        });
      },
    });

    // Simulate Heartbeat tick refreshing WP REST nonce.
    const sendData = {};
    (ui.jqHandlers['heartbeat-send'] || []).forEach(fn => fn({}, sendData));
    assert.equal(sendData.cas_bunny_dashboard, 1, 'Heartbeat sends cas_bunny_dashboard flag');
    (ui.jqHandlers['heartbeat-tick'] || []).forEach(fn => fn({}, { cas_bunny_rest_nonce: 'refreshed-hb-nonce-999' }));

    ui.changeBtn.dispatch('click');
    ui.modeDisassocRadio.checked = true;
    ui.modeDisassocRadio.dispatch('change');
    assert.equal(ui.panelDisassoc.hidden, false);
    assert.equal(ui.assocSaveBtn.textContent, 'Unlink video');
    assert.equal(ui.assocSaveBtn.disabled, false);

    ui.assocSaveBtn.dispatch('click');
    await new Promise(r => setImmediate(r));
    assert.equal(ui.assocModal.hidden, true, 'Modal closes after successful save');
    assert.equal(ui.noticeEl.hidden, false, 'Confirmation banner shown after save');
    assert.match(ui.noticeTitleEl.textContent, /7-day auto-purge timer/);
    assert.match(ui.noticeNoteEl.textContent, /Course Builder/, 'Confirmation banner reminds to refresh Course Builder if open');
    assert.equal(ui.kpiUnassoc.textContent, '2', 'KPI counter updated after refresh');
    assert.match(ui.tbody.innerHTML, /In 7 days/, 'Table re-rendered with refreshed unlinked row');
  }

  // 4d. Item 381: 401/403 expired session shows reload prompt + Reload button
  {
    const ui = buildDom({}, {
      fetchHandler: () => Promise.resolve({
        ok: false,
        status: 403,
        json: () => Promise.resolve({ code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed' }),
      }),
    });
    ui.assignBtn.dispatch('click');
    ui.assocSaveBtn.dispatch('click');
    await new Promise(r => setImmediate(r));
    assert.equal(ui.assocErrorEl.hidden, false);
    assert.match(ui.assocErrorTextEl.textContent, /session expired/i, '403 rest_cookie_invalid_nonce shows session expired message');
    assert.equal(ui.assocReloadBtn.hidden, false, 'Reload page button shown on 403');
    ui.assocReloadBtn.dispatch('click');
    assert.equal(ui.wasReloaded(), true, 'Clicking Reload page invokes window.location.reload()');
  }

  // 4e. Item 381: 409 Conflict shows Refresh list button and fetches fresh inventory
  {
    let step = 0;
    const ui = buildDom({}, {
      fetchHandler: (url) => {
        step++;
        if (step === 1) {
          return Promise.resolve({
            ok: false,
            status: 409,
            json: () => Promise.resolve({
              code: 'cas_bunny_conflict',
              message: 'The destination slot changed since you loaded the page. Refresh the list and try again.',
              data: { status: 409, refresh_required: true },
            }),
          });
        }
        assert.match(url, /\/inventory$/);
        return Promise.resolve({
          ok: true,
          status: 200,
          json: () => Promise.resolve({
            ok: true,
            inventory: { summary: { total_count: 1, in_use_count: 1, unassociated_count: 0, processing_failed_count: 0 }, videos: [] },
            catalog: defaultBootstrap().catalog,
          }),
        });
      },
    });
    ui.assignBtn.dispatch('click');
    ui.assocSaveBtn.dispatch('click');
    await new Promise(r => setImmediate(r));
    assert.equal(ui.assocErrorEl.hidden, false);
    assert.equal(ui.assocRefreshBtn.hidden, false, '409 conflict reveals Refresh list button');
    ui.assocRefreshBtn.dispatch('click');
    await new Promise(r => setImmediate(r));
    assert.equal(ui.assocModal.hidden, true, 'Refresh list succeeds and closes stale modal');
    assert.equal(ui.noticeEl.hidden, false);
    assert.match(ui.noticeTitleEl.textContent, /refreshed/i);
  }

  console.log('PASS: Bunny Video Dashboard UI (filters, search, columns, Spotlight, Change Association modal, warnings, Highlights consent, Disassociate, 401/403 reload, 409 conflict, Heartbeat, focus trap)');
})().catch(e => {
  console.error(e);
  process.exitCode = 1;
});
