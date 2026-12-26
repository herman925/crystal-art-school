// Offline DOM unit tests for assets/dashboard.js (Item 381 + Item 387):
// - Filter tabs, instant search, column chooser persistence (keeping Action rightmost), GUID copy fallback
// - Spotlight signed preview modal (expiry warning, focus trap, iframe cleanup)
// - Accessible Change Association modal -> Activity drawer cards (Assign/Move/Replace/Disassociate/Error)
// - Direct + Upload Video setup modal (dropzone, 0-byte & non-video rejection, empty-MIME valid video ext,
//   title stem auto-fill, 3 destination modes, Lesson overwrite warning, Highlights consent gating)
// - Unified Bottom-Right Activity & Uploads Drawer:
//   sequential queue (active + queued), live telemetry (%, transferred/total, smoothed speed, ETA),
//   Pause/Resume/Cancel with confirm, collapsible secret-free Upload Log (auto-expand on warn/retry/error),
//   Copy log (with clipboard fallback), beforeunload guard, auto-associate 200 & 409 fail-safe (Assign now),
//   401/403 Reload page prompt, Clear completed preserving active uploads, individual Dismiss,
//   Minimize/Expand compact live bar, Close button guard, and safe sessionStorage persistence (cap 20, zero secrets).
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
    this.files = [];
    this.clickedCount = 0;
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
  click() { this.clickedCount++; this.dispatch('click'); }
  getAttribute(k) { return Object.prototype.hasOwnProperty.call(this.attrs, k) ? String(this.attrs[k]) : null; }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  addEventListener(ev, fn) { (this.listeners[ev] = this.listeners[ev] || []).push(fn); }
  dispatch(ev, payload = {}) {
    const evt = Object.assign({ target: this, stopPropagation() {}, preventDefault() {} }, payload);
    for (const fn of this.listeners[ev] || []) fn(evt);
  }
  focus() { this.focused = true; if (this._doc) this._doc.activeElement = this; }
  select() {}
  contains(node) { return node === this || this.children.some(c => c.contains && c.contains(node)); }
  getAllText() {
    let txt = this.textContent || '';
    for (const c of this.children) {
      if (c && typeof c.getAllText === 'function') txt += ' ' + c.getAllText();
    }
    return txt;
  }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
  querySelectorAll(sel) {
    const out = [];
    const matchCompound = (el, part) => {
      part = part.trim();
      if (part === '#cas-bd-tbody tr.cas-bd-row') return el.tagName === 'TR' && el.classList.contains('cas-bd-row');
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
const GUID_UPLOADED_1 = 'cccccccc-cccc-4ccc-8ccc-ccccccccccc1';
const GUID_UPLOADED_2 = 'cccccccc-cccc-4ccc-8ccc-ccccccccccc2';
const FAKE_SECRET_SIG = 'a'.repeat(64);
const FAKE_NONCE = 'initial-nonce-123456';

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

function flush() {
  return new Promise(r => setImmediate(r)).then(() => new Promise(r => setImmediate(r)));
}

function buildDom(initialStore = {}, options = {}) {
  const store = new Map(Object.entries(initialStore));
  const sessionMap = new Map(Object.entries(options.sessionStore || {}));
  let fakeNow = options.now || 1766656800000;
  let execCopies = [];
  let clipboardCopies = [];
  let bodyChildren = [];
  let reloaded = false;
  let confirmResult = options.confirmResult !== undefined ? options.confirmResult : true;
  const confirmCalls = [];
  const fetchCalls = [];
  const docListeners = {};
  const winListeners = {};
  const jqHandlers = {};
  const tusInstances = [];
  const scheduledTimers = [];

  class FakeTusUpload {
    constructor(file, opts) {
      this.file = file;
      this.opts = opts;
      this.started = false;
      this.aborted = false;
      this.resumed = false;
      tusInstances.push(this);
    }
    findPreviousUploads() {
      return Promise.resolve(this.aborted ? [{ urlStorageKey: 'prev-key' }] : []);
    }
    resumeFromPreviousUpload() {
      this.resumed = true;
    }
    start() {
      this.started = true;
      this.aborted = false;
    }
    abort() {
      this.aborted = true;
    }
  }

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

  const uploadOpenBtn = mk('button', { id: 'cas-bd-upload-open', class: 'button button-primary cas-bd-upload-btn' });
  uploadOpenBtn.textContent = '+ Upload Video';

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

  const headerRow = mk('tr');
  const colCells = {};
  for (const col of ['status', 'duration', 'storage', 'resolution', 'format', 'guid', 'views']) {
    const th = mk('th', { 'data-cas-col': col, hidden: !(col === 'status' || col === 'duration') });
    colCells[col] = th;
    headerRow.appendChild(th);
  }
  const actionHeaderTh = mk('th', { class: 'cas-bd-col-action' });
  headerRow.appendChild(actionHeaderTh);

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

  // Upload Setup modal
  const uploadModal = mk('div', { id: 'cas-bd-upload-modal', hidden: true });
  const uploadBackdrop = mk('div', { class: 'cas-bd-modal-backdrop', 'data-cas-upload-close': '' });
  const uploadCloseBtn = mk('button', { class: 'cas-bd-assoc-close cas-bd-upload-close', 'data-cas-upload-close': '' });
  const uploadFileInput = mk('input', { id: 'cas-bd-upload-file', type: 'file', hidden: true });
  const uploadDropzone = mk('div', { id: 'cas-bd-upload-dropzone', tabindex: '0', role: 'button' });
  const uploadDropEmpty = mk('div', { id: 'cas-bd-upload-dropzone-empty' });
  const uploadDropSelected = mk('div', { id: 'cas-bd-upload-dropzone-selected', hidden: true });
  const uploadFileNameEl = mk('strong', { id: 'cas-bd-upload-file-name' });
  const uploadFileMetaEl = mk('span', { id: 'cas-bd-upload-file-meta' });
  const uploadFileChangeBtn = mk('button', { id: 'cas-bd-upload-file-change' });
  uploadDropSelected.appendChild(uploadFileNameEl);
  uploadDropSelected.appendChild(uploadFileMetaEl);
  uploadDropSelected.appendChild(uploadFileChangeBtn);
  uploadDropzone.appendChild(uploadDropEmpty);
  uploadDropzone.appendChild(uploadDropSelected);

  const uploadTitleInput = mk('input', { id: 'cas-bd-upload-title-input', type: 'text' });
  const upDestLibWrap = mk('label', { 'data-cas-upload-dest-wrap': 'library' });
  const upDestLibRadio = mk('input', { id: 'cas-bd-upload-dest-library', type: 'radio', value: 'library', checked: true });
  upDestLibWrap.appendChild(upDestLibRadio);
  const upDestLessonWrap = mk('label', { 'data-cas-upload-dest-wrap': 'lesson' });
  const upDestLessonRadio = mk('input', { id: 'cas-bd-upload-dest-lesson', type: 'radio', value: 'lesson' });
  upDestLessonWrap.appendChild(upDestLessonRadio);
  const upDestHlWrap = mk('label', { 'data-cas-upload-dest-wrap': 'highlights' });
  const upDestHlRadio = mk('input', { id: 'cas-bd-upload-dest-highlights', type: 'radio', value: 'highlights' });
  upDestHlWrap.appendChild(upDestHlRadio);

  const upPanelLib = mk('div', { id: 'cas-bd-upload-panel-library' });
  const upPanelLesson = mk('div', { id: 'cas-bd-upload-panel-lesson', hidden: true });
  const upCourseSel = mk('select', { id: 'cas-bd-upload-course' });
  const upLessonSel = mk('select', { id: 'cas-bd-upload-lesson' });
  upPanelLesson.appendChild(upCourseSel);
  upPanelLesson.appendChild(upLessonSel);

  const upPanelHl = mk('div', { id: 'cas-bd-upload-panel-highlights', hidden: true });
  const upHlCourseSel = mk('select', { id: 'cas-bd-upload-highlights-course' });
  const upConsentCb = mk('input', { id: 'cas-bd-upload-public-consent', type: 'checkbox' });
  upPanelHl.appendChild(upHlCourseSel);
  upPanelHl.appendChild(upConsentCb);

  const upWarningEl = mk('div', { id: 'cas-bd-upload-warning', hidden: true });
  const upErrorEl = mk('div', { id: 'cas-bd-upload-error', hidden: true });
  const upErrorTextEl = mk('p', { id: 'cas-bd-upload-error-text' });
  upErrorEl.appendChild(upErrorTextEl);
  const upCancelBtn = mk('button', { id: 'cas-bd-upload-cancel', 'data-cas-upload-close': '' });
  const upSubmitBtn = mk('button', { id: 'cas-bd-upload-submit', disabled: true });

  for (const n of [
    uploadBackdrop, uploadCloseBtn, uploadFileInput, uploadDropzone, uploadTitleInput,
    upDestLibWrap, upDestLessonWrap, upDestHlWrap, upPanelLib, upPanelLesson, upPanelHl,
    upWarningEl, upErrorEl, upCancelBtn, upSubmitBtn,
  ]) {
    uploadModal.appendChild(n);
  }

  // Activity Drawer
  const drawerEl = mk('aside', { id: 'cas-bd-activity-drawer', hidden: true });
  const drawerDotEl = mk('span', { id: 'cas-bd-drawer-dot' });
  const drawerSummaryEl = mk('span', { id: 'cas-bd-drawer-summary' });
  const drawerClearBtn = mk('button', { id: 'cas-bd-drawer-clear', hidden: true });
  const drawerToggleBtn = mk('button', { id: 'cas-bd-drawer-toggle' });
  const drawerCloseBtn = mk('button', { id: 'cas-bd-drawer-close' });
  const drawerBodyEl = mk('div', { id: 'cas-bd-drawer-body' });
  const drawerListEl = mk('div', { id: 'cas-bd-drawer-list' });
  drawerBodyEl.appendChild(drawerListEl);
  for (const n of [drawerDotEl, drawerSummaryEl, drawerClearBtn, drawerToggleBtn, drawerCloseBtn, drawerBodyEl]) {
    drawerEl.appendChild(n);
  }

  for (const n of [
    bootScript, uploadOpenBtn, kpiTotal, kpiInUse, kpiUnassoc, tabCountAll, tabCountInUse, tabCountUnassoc, tabCountProc,
    tabAll, tabInUse, tabUnassoc, tabProc, search, emptyFilter, colToggleBtn, colPopover, headerRow, copyBtn,
    tbody, previewAssoc, previewUnassoc, modal, assocModal, uploadModal, drawerEl,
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
      nonce: FAKE_NONCE,
      refreshUrl: 'https://crystalau.com/wp-admin/admin.php?page=cas-bunny-dashboard&refresh=1&_wpnonce=abc',
    },
    tus: options.noTus ? undefined : { Upload: FakeTusUpload },
    jQuery: fakeJQuery,
    location: { reload() { reloaded = true; }, assign() {} },
    confirm: (msg) => { confirmCalls.push(msg); return confirmResult; },
    addEventListener: (ev, fn) => { (winListeners[ev] = winListeners[ev] || []).push(fn); },
    removeEventListener: (ev, fn) => { winListeners[ev] = (winListeners[ev] || []).filter(f => f !== fn); },
    localStorage: {
      getItem: (k) => (store.has(k) ? store.get(k) : null),
      setItem: (k, v) => store.set(k, String(v)),
    },
    sessionStorage: {
      getItem: (k) => (sessionMap.has(k) ? sessionMap.get(k) : null),
      setItem: (k, v) => sessionMap.set(k, String(v)),
      removeItem: (k) => sessionMap.delete(k),
    },
  };
  const nav = { onLine: true };
  if (options.clipboardReject) {
    nav.clipboard = { writeText: () => Promise.reject(new Error('Clipboard denied')) };
  } else if (options.clipboardAccept) {
    nav.clipboard = { writeText: (t) => { clipboardCopies.push(t); return Promise.resolve(); } };
  }

  const fakeSetTimeout = (fn, ms) => {
    const id = scheduledTimers.length + 1;
    scheduledTimers.push({ id, fn, ms, cleared: false });
    return id;
  };
  const fakeClearTimeout = (id) => {
    const t = scheduledTimers.find(x => x.id === id);
    if (t) t.cleared = true;
  };

  vm.runInNewContext(source, {
    document: doc,
    window: win,
    navigator: nav,
    Date: FakeDate,
    fetch: fakeFetch,
    setTimeout: options.fakeTimers ? fakeSetTimeout : setTimeout,
    clearTimeout: options.fakeTimers ? fakeClearTimeout : clearTimeout,
    console,
  });

  return {
    uploadOpenBtn, tabAll, tabInUse, tabUnassoc, tabProc, search, emptyFilter,
    colToggleBtn, colPopover, colCbs, colCells, headerRow, actionHeaderTh, copyBtn,
    tbody, row1, row2, row3, changeBtn, assignBtn, previewAssoc, previewUnassoc,
    kpiTotal, kpiInUse, kpiUnassoc,
    modal, modalTitle, modalPlayer, modalLoading, modalExpiry, modalRefreshLink, modalCloseBtn, modalBackdrop, metaEls, purgeRow,
    assocModal, assocBackdrop, assocCloseBtn, assocTitleEl, assocVideoTitleEl, assocVideoMetaEl,
    modeLessonRadio, modeHighlightsRadio, modeDisassocRadio, modeDisassocWrap,
    panelLesson, panelHighlights, panelDisassoc,
    selectCourse, selectLesson, selectHighlightsCourse, publicConsentCb,
    assocWarningEl, assocErrorEl, assocErrorTextEl, assocRefreshBtn, assocReloadBtn, assocCancelBtn, assocSaveBtn,
    uploadModal, uploadCloseBtn, uploadFileInput, uploadDropzone, uploadDropEmpty, uploadDropSelected,
    uploadFileNameEl, uploadFileMetaEl, uploadTitleInput,
    upDestLibRadio, upDestLessonRadio, upDestHlRadio,
    upPanelLib, upPanelLesson, upPanelHl, upCourseSel, upLessonSel, upHlCourseSel, upConsentCb,
    upWarningEl, upErrorEl, upErrorTextEl, upCancelBtn, upSubmitBtn,
    drawerEl, drawerDotEl, drawerSummaryEl, drawerClearBtn, drawerToggleBtn, drawerCloseBtn, drawerBodyEl, drawerListEl,
    doc, store, sessionMap, execCopies, clipboardCopies, fetchCalls, jqHandlers, tusInstances, confirmCalls, scheduledTimers,
    hasBeforeUnload() { return (winListeners.beforeunload || []).length > 0; },
    fireBeforeUnload() {
      let prevented = false;
      const e = { returnValue: null, preventDefault() { prevented = true; } };
      for (const fn of winListeners.beforeunload || []) fn(e);
      return { prevented, returnValue: e.returnValue };
    },
    setConfirmResult(v) { confirmResult = v; },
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

// 2. Columns chooser toggles, localStorage persistence, AND Action stays rightmost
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

  // Action column remains the last child of headerRow!
  assert.equal(ui.headerRow.children[ui.headerRow.children.length - 1], ui.actionHeaderTh, 'Action header stays rightmost when optional columns toggled on');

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

// 4. Async UI tests (Association -> Activity drawer + Direct Upload Modal + TUS Queue + Telemetry + Log + sessionStorage)
(async () => {
  // 4a. Spotlight expiry + clipboard fallback + focus trap
  {
    const baseMs = 1766656800000;
    const ui = buildDom({}, { now: baseMs, clipboardReject: true });
    ui.copyBtn.dispatch('click');
    await flush();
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

  // 4b. Change Association modal flows + Disassociate -> Activity drawer + re-rendered column order (Action rightmost!)
  {
    const ui = buildDom({}, {
      fetchHandler: (url, init) => {
        const body = JSON.parse(init.body);
        assert.equal(body.mode, 'disassociate');
        assert.equal(init.headers['X-WP-Nonce'], 'refreshed-hb-nonce-999');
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

    const sendData = {};
    (ui.jqHandlers['heartbeat-send'] || []).forEach(fn => fn({}, sendData));
    assert.equal(sendData.cas_bunny_dashboard, 1);
    (ui.jqHandlers['heartbeat-tick'] || []).forEach(fn => fn({}, { cas_bunny_rest_nonce: 'refreshed-hb-nonce-999' }));

    ui.changeBtn.dispatch('click');
    ui.modeDisassocRadio.checked = true;
    ui.modeDisassocRadio.dispatch('change');
    ui.assocSaveBtn.dispatch('click');
    await flush();

    assert.equal(ui.assocModal.hidden, true);
    assert.equal(ui.drawerEl.hidden, false, 'Activity drawer opens after Disassociate');
    const drawerText = ui.drawerListEl.getAllText();
    assert.match(drawerText, /Unlinked/, 'Drawer shows Unlinked badge');
    assert.match(drawerText, /Intro Sketching/, 'Drawer shows video title');
    assert.match(drawerText, /7-day auto-purge timer started/, 'Drawer shows 7-day purge subline');
    // Verify re-rendered row keeps Action rightmost (after optional views/storage/guid cells)!
    const idxStorage = ui.tbody.innerHTML.indexOf('data-cas-col="storage"');
    const idxViews = ui.tbody.innerHTML.indexOf('data-cas-col="views"');
    const idxAction = ui.tbody.innerHTML.indexOf('class="cas-bd-cell-action"');
    assert.ok(idxStorage > 0 && idxViews > idxStorage && idxAction > idxViews, 'JS table re-render keeps all optional columns BEFORE Action');
  }

  // 4c. Change Association 403 session expired + 409 conflict Refresh list -> Activity drawer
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
    await flush();
    assert.equal(ui.assocReloadBtn.hidden, false);
    assert.equal(ui.drawerEl.hidden, false, 'Error card queued into Activity drawer');
    assert.match(ui.drawerListEl.getAllText(), /Error.*session expired/i);
    ui.assocReloadBtn.dispatch('click');
    assert.equal(ui.wasReloaded(), true);
  }

  {
    let step = 0;
    const ui = buildDom({}, {
      fetchHandler: (url) => {
        step++;
        if (step === 1) {
          return Promise.resolve({
            ok: false,
            status: 409,
            json: () => Promise.resolve({ code: 'cas_bunny_conflict', message: 'Slot changed.', data: { status: 409, refresh_required: true } }),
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
    await flush();
    assert.equal(ui.assocRefreshBtn.hidden, false);
    ui.assocRefreshBtn.dispatch('click');
    await flush();
    assert.equal(ui.assocModal.hidden, true);
    assert.match(ui.drawerListEl.getAllText(), /Refreshed/);
  }

  // 4d. Upload Video Setup Modal validation (0-byte, non-video, empty-MIME valid video ext, stem auto-fill,
  //     3 destination modes, Lesson overwrite warning, Highlights consent gating)
  {
    const ui = buildDom();
    ui.uploadOpenBtn.dispatch('click');
    assert.equal(ui.uploadModal.hidden, false, 'Upload setup modal opens');
    assert.equal(ui.doc.activeElement, ui.uploadCloseBtn, 'Focus moves to Upload modal close button');
    assert.equal(ui.upSubmitBtn.disabled, true, 'Start Upload disabled before valid file chosen');

    // Reject 0-byte file with zero server requests
    ui.uploadDropzone.dispatch('drop', { dataTransfer: { files: [{ name: 'empty.mp4', size: 0, type: 'video/mp4' }] } });
    assert.equal(ui.upErrorEl.hidden, false, '0-byte file shows inline error');
    assert.match(ui.upErrorTextEl.textContent, /empty \(0 bytes\)/i);
    assert.equal(ui.upSubmitBtn.disabled, true);
    assert.equal(ui.fetchCalls.length, 0, '0-byte file consumes zero Bunny quota');

    // Reject non-video file (PDF) with zero server requests
    ui.uploadFileInput.files = [{ name: 'syllabus.pdf', size: 20480, type: 'application/pdf' }];
    ui.uploadFileInput.dispatch('change');
    assert.equal(ui.upErrorEl.hidden, false, 'Non-video MIME rejected');
    assert.match(ui.upErrorTextEl.textContent, /supported video file/i);
    assert.equal(ui.upSubmitBtn.disabled, true);
    assert.equal(ui.fetchCalls.length, 0, 'Non-video file consumes zero Bunny quota');

    // Reject empty MIME with non-video extension
    ui.uploadFileInput.files = [{ name: 'readme.txt', size: 1024, type: '' }];
    ui.uploadFileInput.dispatch('change');
    assert.equal(ui.upErrorEl.hidden, false, 'Empty-MIME .txt rejected');
    assert.equal(ui.upSubmitBtn.disabled, true);

    // Accept valid video extension (.mov) even when browser reports empty MIME!
    ui.uploadDropzone.dispatch('drop', { dataTransfer: { files: [{ name: 'Sky_Washes_Demo.mov', size: 500 * 1024 * 1024, type: '' }] } });
    assert.equal(ui.upErrorEl.hidden, true, 'Valid .mov with empty MIME accepted');
    assert.equal(ui.uploadTitleInput.value, 'Sky_Washes_Demo', 'Video title auto-populated from filename stem');
    assert.equal(ui.upSubmitBtn.disabled, false, 'Start Upload enabled for library destination');
    assert.equal(ui.upSubmitBtn.textContent, 'Start Upload');

    // Switch to Lesson destination -> choose occupied Lesson 102 -> live overwrite warning
    ui.upDestLessonRadio.checked = true;
    ui.upDestLessonRadio.dispatch('change');
    assert.equal(ui.upPanelLesson.hidden, false);
    assert.equal(ui.upPanelLib.hidden, true);
    ui.upLessonSel.value = '102';
    ui.upLessonSel.dispatch('change');
    assert.equal(ui.upWarningEl.hidden, false, 'Occupied lesson shows live overwrite warning');
    assert.match(ui.upWarningEl.textContent, /Old Brush Demo/, 'Overwrite warning names displaced video');
    assert.match(ui.upWarningEl.textContent, /7-day auto-purge/, 'Overwrite warning notes 7-day auto-purge timer');

    // Switch to Highlights destination -> public consent gates Start Upload!
    ui.upDestHlRadio.checked = true;
    ui.upDestHlRadio.dispatch('change');
    assert.equal(ui.upPanelHl.hidden, false);
    assert.equal(ui.upSubmitBtn.disabled, true, 'Highlights mode disables Start Upload until consent checkbox ticked');
    ui.upHlCourseSel.value = '35';
    ui.upHlCourseSel.dispatch('change');
    assert.match(ui.upWarningEl.textContent, /Old Autumn Trailer/, 'Highlights overwrite warning names displaced video');
    ui.upConsentCb.checked = true;
    ui.upConsentCb.dispatch('change');
    assert.equal(ui.upSubmitBtn.disabled, false, 'Start Upload enabled once Highlights consent checked');

    // Escape closes Upload modal & restores focus to + Upload Video
    ui.doc.dispatchDoc('keydown', { key: 'Escape' });
    assert.equal(ui.uploadModal.hidden, true);
    assert.equal(ui.doc.activeElement, ui.uploadOpenBtn);
  }

  // 4e. Full sequential upload queue + live telemetry (%, transferred/total, speed, ETA) +
  //     Pause/Resume + TUS 401 retry + collapsible secret-free Log (auto-expand on warn + Copy log fallback) +
  //     beforeunload + Minimize/Expand + Clear completed preserving active + Auto-associate 200 & 409 fail-safe + sessionStorage
  {
    let uploadCreateCount = 0;
    let pollState = 'processing';
    let pollProgress = 64;
    let assocModeOutcome = 200;
    const baseMs = 1766656800000;

    const ui = buildDom({}, {
      now: baseMs,
      clipboardReject: true,
      fakeTimers: true,
      fetchHandler: (url, init) => {
        if (url.endsWith('/uploads') && init.method === 'POST') {
          uploadCreateCount++;
          const id = (uploadCreateCount === 1 ? 'a' : 'b').repeat(32);
          const guid = uploadCreateCount === 1 ? GUID_UPLOADED_1 : GUID_UPLOADED_2;
          return Promise.resolve({
            ok: true, status: 200,
            json: () => Promise.resolve({ id, guid, state: 'uploading', expires: Math.floor(baseMs / 1000) + 86400 }),
          });
        }
        if (url.includes('/authorisation')) {
          return Promise.resolve({
            ok: true, status: 200,
            json: () => Promise.resolve({
              endpoint: 'https://video.bunnycdn.com/tusupload',
              library: '734616',
              video: uploadCreateCount === 1 ? GUID_UPLOADED_1 : GUID_UPLOADED_2,
              now: Math.floor(baseMs / 1000),
              expires: Math.floor(baseMs / 1000) + 7200,
              signature: FAKE_SECRET_SIG,
            }),
          });
        }
        if (url.includes('/received')) {
          return Promise.resolve({
            ok: true, status: 200,
            json: () => Promise.resolve({ id: 'a'.repeat(32), state: 'processing', received: Math.floor(baseMs / 1000) }),
          });
        }
        if (url.includes('/cancel')) {
          return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ state: 'cancelled' }) });
        }
        if (url.match(/\/uploads\/[a-f0-9]{32}$/) && init.method === 'GET') {
          return Promise.resolve({
            ok: true, status: 200,
            json: () => Promise.resolve({
              id: url.slice(-32),
              guid: uploadCreateCount === 1 ? GUID_UPLOADED_1 : GUID_UPLOADED_2,
              state: pollState,
              progress: pollProgress,
              received: Math.floor(baseMs / 1000),
              duration: 185,
            }),
          });
        }
        if (url.endsWith('/associate')) {
          if (assocModeOutcome === 409) {
            return Promise.resolve({
              ok: false, status: 409,
              json: () => Promise.resolve({ code: 'cas_bunny_conflict', message: 'Destination slot changed while uploading.' }),
            });
          }
          return Promise.resolve({
            ok: true, status: 200,
            json: () => Promise.resolve({
              ok: true,
              action: 'assign',
              message: 'Video assigned successfully.',
              inventory: {
                summary: { total_count: 3, in_use_count: 2, unassociated_count: 1, processing_failed_count: 0, total_storage_formatted: '2.00 GB', generated_uk: '26 Dec 2026, 12:10 GMT', generated_hk: '26 Dec 2026, 20:10 HKT' },
                videos: [
                  {
                    guid: GUID_UPLOADED_1, title: 'Lesson 1 Washes', status_key: 'ready', status_label: 'Ready', duration_formatted: '3:05',
                    storage_formatted: '100.0 MB', resolution_label: '1080p', format_label: 'HLS Stream', views: 0,
                    uploaded_uk: '26 Dec 2026, 12:10 GMT', uploaded_hk: '26 Dec 2026, 20:10 HKT',
                    protected: true, in_trash: false, role_type: 'lesson', role_label: 'Lesson', course_id: 35, course_title: 'Autumn Landscapes',
                    lesson_id: 103, lesson_title: 'Sky Washes', action_state: 'change', tutor_slots: [{ key: 'lesson:103', post_type: 'lesson', post_id: 103, role: 'lesson', course_id: 35, course_title: 'Autumn Landscapes', lesson_title: 'Sky Washes' }],
                  },
                ],
              },
              catalog: defaultBootstrap().catalog,
            }),
          });
        }
        if (url.endsWith('/inventory')) {
          return Promise.resolve({
            ok: true, status: 200,
            json: () => Promise.resolve({
              ok: true,
              inventory: {
                summary: { total_count: 3, in_use_count: 1, unassociated_count: 2, processing_failed_count: 0, total_storage_formatted: '2.00 GB', generated_uk: '26 Dec 2026, 12:10 GMT', generated_hk: '26 Dec 2026, 20:10 HKT' },
                videos: [
                  {
                    guid: GUID_UPLOADED_2, title: 'Second Conflict Clip', status_key: 'ready', status_label: 'Ready', duration_formatted: '3:05',
                    storage_formatted: '100.0 MB', resolution_label: '1080p', format_label: 'HLS Stream', views: 0,
                    uploaded_uk: '26 Dec 2026, 12:10 GMT', uploaded_hk: '26 Dec 2026, 20:10 HKT',
                    protected: false, in_trash: false, role_type: 'unassociated', role_label: '', action_state: 'assign', tutor_slots: [],
                  },
                ],
              },
              catalog: defaultBootstrap().catalog,
            }),
          });
        }
        return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ ok: true }) });
      },
    });

    // Queue Upload #1 (Lesson 103 in Course 35)
    ui.uploadOpenBtn.dispatch('click');
    ui.uploadFileInput.files = [{ name: 'Lesson 1 Washes.mp4', size: 100 * 1024 * 1024, type: 'video/mp4', lastModified: 111 }];
    ui.uploadFileInput.dispatch('change');
    ui.upDestLessonRadio.checked = true;
    ui.upDestLessonRadio.dispatch('change');
    ui.upCourseSel.value = '35';
    ui.upCourseSel.dispatch('change');
    ui.upLessonSel.value = '103';
    ui.upLessonSel.dispatch('change');
    ui.upSubmitBtn.dispatch('click');
    await flush();

    assert.equal(ui.uploadModal.hidden, true, 'Modal closes immediately after starting upload');
    assert.equal(ui.drawerEl.hidden, false, 'Bottom-right Activity drawer opens');
    assert.equal(ui.drawerCloseBtn.disabled, true, 'Drawer Close button disabled while active upload running');
    assert.equal(ui.tusInstances.length, 1, 'TUS transfer started immediately for 1st upload');
    assert.equal(ui.hasBeforeUnload(), true, 'beforeunload warning active while uploading');
    assert.equal(ui.fireBeforeUnload().prevented, true, 'beforeunload prevents silent navigation');

    // Queue Upload #2 while Upload #1 is active -> stays Queued sequentially!
    ui.uploadOpenBtn.dispatch('click');
    ui.uploadFileInput.files = [{ name: 'Second Conflict Clip.mp4', size: 50 * 1024 * 1024, type: 'video/mp4', lastModified: 222 }];
    ui.uploadFileInput.dispatch('change');
    assert.equal(ui.upSubmitBtn.textContent, 'Add to Queue', 'Button label switches to Add to Queue while upload active');
    ui.upDestLessonRadio.checked = true;
    ui.upDestLessonRadio.dispatch('change');
    ui.upCourseSel.value = '35';
    ui.upCourseSel.dispatch('change');
    ui.upLessonSel.value = '103';
    ui.upLessonSel.dispatch('change');
    ui.upSubmitBtn.dispatch('click');
    await flush();

    assert.equal(ui.tusInstances.length, 1, '2nd upload waits in queue (still only 1 active TUS instance)');
    assert.match(ui.drawerSummaryEl.textContent, /1 uploading, 1 queued/, 'Drawer header summarizes 1 uploading, 1 queued');

    // Simulate chunk progress on Upload #1 -> live %, transferred/total, smoothed speed MB/s, ETA
    const tus1 = ui.tusInstances[0];
    ui.setNow(baseMs + 2000);
    tus1.opts.onProgress(20 * 1024 * 1024, 100 * 1024 * 1024); // 20 MB in 2s = 10.0 MB/s -> ~8s left
    const card1 = ui.drawerListEl.querySelectorAll('[data-cas-upload-stage="uploading"]')[0];
    assert.ok(card1);
    const telem1 = card1.querySelector('[data-cas-up-telemetry]').textContent;
    assert.match(telem1, /20\.0 MB \/ 100\.0 MB/, 'Telemetry shows transferred / total');
    assert.match(telem1, /10\.0 MB\/s/, 'Telemetry shows live upload speed in MB/s');
    assert.match(telem1, /~8s left/, 'Telemetry shows live ETA');
    assert.equal(card1.querySelector('[data-cas-up-pct]').textContent, '20%');

    // Minimize drawer -> compact live bar shows percentage and speed!
    ui.drawerToggleBtn.dispatch('click');
    assert.equal(ui.drawerBodyEl.hidden, true, 'Minimizing hides drawer body');
    assert.match(ui.drawerSummaryEl.textContent, /Uploading · 20% · 10\.0 MB\/s/, 'Minimized drawer shows compact live bar');
    ui.drawerToggleBtn.dispatch('click');
    assert.equal(ui.drawerBodyEl.hidden, false, 'Expanding restores drawer body');

    // Upload Log is collapsed by default during smooth upload
    const logBox1 = card1.querySelector('[data-cas-up-log]');
    assert.equal(logBox1.hidden, true, 'Upload log starts collapsed during smooth upload');

    // Pause -> Resume (real TUS abort + restart)
    card1.querySelector('[data-cas-up-action="pause"]').dispatch('click');
    assert.equal(tus1.aborted, true, 'Pause aborts active TUS upload cleanly');
    const pausedCard = ui.drawerListEl.querySelectorAll('[data-cas-upload-stage="paused"]')[0];
    assert.ok(pausedCard, 'Stage transitions to Paused');
    pausedCard.querySelector('[data-cas-up-action="resume"]').dispatch('click');
    await flush();
    assert.equal(ui.tusInstances.length, 2, 'Resume launches fresh TUS transfer');
    const tus1Resumed = ui.tusInstances[1];

    // Simulate TUS 401 -> onShouldRetry returns true (retry #1) AND auto-expands Upload Log!
    const retryAllowed = tus1Resumed.opts.onShouldRetry({
      originalResponse: { getStatus: () => 401, getBody: () => 'AuthorizationSignature=' + FAKE_SECRET_SIG + ' expired' },
    }, 0, {});
    assert.equal(retryAllowed, true, '401 TUS response triggers 1x signature refresh retry');
    // Also simulate a transient 503 whose body echoes secrets/nonces -> must be redacted to [REDACTED]!
    const retry503 = tus1Resumed.opts.onShouldRetry({
      originalResponse: { getStatus: () => 503, getBody: () => 'Upstream error AuthorizationSignature=' + FAKE_SECRET_SIG + ' nonce=' + FAKE_NONCE },
    }, 1, {});
    assert.equal(retry503, true, '503 TUS response is retryable');
    const retryingCard = ui.drawerListEl.querySelectorAll('[data-cas-upload-stage="retrying"]')[0];
    assert.ok(retryingCard, 'Stage transitions to Retrying…');
    assert.equal(retryingCard.querySelector('[data-cas-up-log]').hidden, false, 'Upload Log auto-expands on warning/retry');

    // Copy log -> uses clipboard fallback AND contains ZERO secrets/signatures/nonces!
    retryingCard.querySelector('[data-cas-up-log-copy]').dispatch('click');
    await flush();
    assert.equal(ui.execCopies.length, 1, 'Copy log falls back to textarea copy');
    const copiedLog = ui.execCopies[0];
    assert.match(copiedLog, /CAS Bunny Video Dashboard Upload Log/);
    assert.ok(!copiedLog.includes(FAKE_SECRET_SIG), 'Copied upload log must NEVER contain TUS signature');
    assert.ok(!copiedLog.includes(FAKE_NONCE), 'Copied upload log must NEVER contain WP REST nonce');
    assert.match(copiedLog, /\[REDACTED\]/, 'Secrets redacted in upload log');

    // Complete Upload #1 transfer -> received -> encoding (64%) -> Upload #2 automatically starts!
    tus1Resumed.opts.onSuccess();
    await flush();
    assert.equal(ui.tusInstances.length, 3, 'Upload #2 automatically dequeues and starts once Upload #1 finishes transfer');
    const encCard = ui.drawerListEl.querySelectorAll('[data-cas-upload-stage="encoding"]')[0];
    assert.ok(encCard, 'Upload #1 transitions to Encoding on Bunny');
    assert.match(encCard.querySelector('[data-cas-up-stage]').textContent, /Encoding on Bunny \(64%\)/);

    // Finish encoding on Upload #1 -> Auto-associate 200 -> Ready!
    pollState = 'ready';
    pollProgress = 100;
    encCard.querySelector('[data-cas-up-action="check"]').dispatch('click');
    await flush();
    const readyCard = ui.drawerListEl.querySelectorAll('[data-cas-upload-stage="ready"]')[0];
    assert.ok(readyCard, 'Upload #1 auto-associated and reached Ready');
    assert.match(readyCard.getAllText(), /Course duration updated/);

    // Clear completed removes Upload #1 (settled) while leaving Upload #2 (uploading) UNTOUCHED!
    assert.equal(ui.drawerClearBtn.hidden, false, 'Clear completed button visible when settled item exists');
    ui.drawerClearBtn.dispatch('click');
    assert.equal(ui.drawerListEl.querySelectorAll('[data-cas-upload-stage="ready"]').length, 0, 'Clear completed removes settled Upload #1');
    assert.equal(ui.drawerListEl.querySelectorAll('[data-cas-upload-stage="uploading"]').length, 1, 'Clear completed preserves active Upload #2');

    // Finish Upload #2 with 409 conflict fail-safe -> Ready (Action needed) + Assign now button opens Assign modal!
    assocModeOutcome = 409;
    const tus2 = ui.tusInstances[2];
    tus2.opts.onSuccess();
    await flush();
    const actionNeededCard = ui.drawerListEl.querySelectorAll('[data-cas-upload-stage="action_needed"]')[0];
    assert.ok(actionNeededCard, '409 auto-assign conflict enters Ready (Action needed) fail-safe');
    assert.match(actionNeededCard.querySelector('[data-cas-up-stage]').textContent, /Ready \(Action needed\)/);
    assert.equal(ui.hasBeforeUnload(), false, 'beforeunload detached once all uploads settled');
    assert.equal(ui.drawerCloseBtn.disabled, false, 'Close button enabled once zero active uploads remain');

    const assignNowBtn = actionNeededCard.querySelector('[data-cas-up-action="assign-now"]');
    assert.ok(assignNowBtn, 'Assign now button shown on 409 fail-safe');
    assignNowBtn.dispatch('click');
    assert.equal(ui.assocModal.hidden, false, 'Assign now opens Assign modal for the Ready video');
    assert.equal(ui.assocVideoTitleEl.textContent, 'Second Conflict Clip');
    ui.assocCancelBtn.dispatch('click');

    // Verify safe sessionStorage persistence (zero secrets!) across page reload
    const persistedRaw = ui.sessionMap.get('cas_bunny_dashboard_activity_v1');
    assert.ok(persistedRaw, 'Settled activity persisted in sessionStorage');
    assert.ok(!persistedRaw.includes(FAKE_SECRET_SIG) && !persistedRaw.includes(FAKE_NONCE), 'sessionStorage contains zero secrets or nonces');

    const uiReloaded = buildDom({}, { sessionStore: { cas_bunny_dashboard_activity_v1: persistedRaw } });
    assert.equal(uiReloaded.drawerEl.hidden, false, 'Drawer restores persisted settled items after Refresh List');
    assert.match(uiReloaded.drawerListEl.getAllText(), /Second Conflict Clip/);

    // Individual × Dismiss removes item and hides drawer when empty
    uiReloaded.drawerListEl.querySelector('[data-cas-drawer-dismiss]').dispatch('click');
    assert.equal(uiReloaded.drawerEl.hidden, true, 'Dismissing last item hides drawer');
  }

  // 4f. Cancel upload with confirm (cancel denied keeps uploading; cancel confirmed cancels job) +
  //     sessionStorage 20-entry cap + 401 session expiry Reload page prompt on upload
  {
    let cancelCalled = false;
    const ui = buildDom({}, {
      confirmResult: false,
      fetchHandler: (url, init) => {
        if (url.endsWith('/uploads')) {
          return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ id: 'c'.repeat(32), guid: GUID_UPLOADED_1, state: 'uploading', expires: 9999999999 }) });
        }
        if (url.includes('/authorisation')) {
          return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ endpoint: 'https://video.bunnycdn.com/tusupload', library: '734616', video: GUID_UPLOADED_1, now: 1766656800, expires: 1766664000, signature: FAKE_SECRET_SIG }) });
        }
        if (url.includes('/cancel')) {
          cancelCalled = true;
          return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ state: 'cancelled' }) });
        }
        return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ ok: true }) });
      },
    });
    ui.uploadOpenBtn.dispatch('click');
    ui.uploadFileInput.files = [{ name: 'Cancel Test.mp4', size: 1024 * 1024, type: 'video/mp4' }];
    ui.uploadFileInput.dispatch('change');
    ui.upSubmitBtn.dispatch('click');
    await flush();

    // First click Cancel when confirm returns false -> remains uploading
    ui.drawerListEl.querySelector('[data-cas-up-action="cancel"]').dispatch('click');
    assert.equal(ui.confirmCalls.length, 1, 'Cancel prompts window.confirm');
    assert.equal(cancelCalled, false, 'Declining confirm does not cancel upload');
    assert.equal(ui.drawerListEl.querySelectorAll('[data-cas-upload-stage="uploading"]').length, 1);

    // Confirm cancel -> aborts TUS & calls POST /cancel
    ui.setConfirmResult(true);
    ui.drawerListEl.querySelector('[data-cas-up-action="cancel"]').dispatch('click');
    await flush();
    assert.equal(cancelCalled, true, 'Confirming cancel invokes /cancel endpoint');
    assert.equal(ui.drawerListEl.querySelectorAll('[data-cas-upload-stage="cancelled"]').length, 1);
  }

  // 4g. Upload start 401/403 session expiry -> Reload page button in drawer
  {
    const ui = buildDom({}, {
      fetchHandler: () => Promise.resolve({
        ok: false, status: 401,
        json: () => Promise.resolve({ code: 'cas_bunny_unauthorized', message: 'Sign in required' }),
      }),
    });
    ui.uploadOpenBtn.dispatch('click');
    ui.uploadFileInput.files = [{ name: 'Auth Fail.mp4', size: 1024 * 1024, type: 'video/mp4' }];
    ui.uploadFileInput.dispatch('change');
    ui.upSubmitBtn.dispatch('click');
    await flush();

    const failCard = ui.drawerListEl.querySelectorAll('[data-cas-upload-stage="failed"]')[0];
    assert.ok(failCard, '401 upload start fails cleanly');
    const reloadBtn = failCard.querySelector('[data-cas-up-action="reload"]');
    assert.ok(reloadBtn, 'Reload page button shown on 401 session expiry');
    reloadBtn.dispatch('click');
    assert.equal(ui.wasReloaded(), true, 'Clicking Reload page in drawer reloads page');
  }

  // 4h. sessionStorage cap at 20 entries
  {
    const many = Array.from({ length: 25 }, (_, i) => ({
      id: 'old-' + i, kind: 'activity', tone: 'success', badge: 'Assigned', title: 'Clip ' + i, dest: '', note: '', time: '12:00',
    }));
    const ui = buildDom({}, { sessionStore: { cas_bunny_dashboard_activity_v1: JSON.stringify(many) } });
    assert.equal(ui.drawerListEl.querySelectorAll('[data-cas-drawer-item]').length, 20, 'sessionStorage load capped at 20 items');
  }

  console.log('PASS: Bunny Video Dashboard UI (columns before Action, Spotlight, Change Association, Upload Setup modal, sequential TUS queue, live telemetry speed/ETA, Pause/Resume/Cancel, secret-free collapsible Log + Copy, beforeunload, 200/409/401 flows, Clear completed, Dismiss, Minimize/Expand, sessionStorage cap)');
})().catch(e => {
  console.error(e);
  process.exitCode = 1;
});
