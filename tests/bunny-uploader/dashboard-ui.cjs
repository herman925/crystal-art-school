// Offline DOM unit tests for assets/dashboard.js:
// filter tabs, instant search, column chooser persistence, and Spotlight preview modal open/close cleanup.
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
    this.value = attrs.value || '';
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
  focus() { this.focused = true; }
  contains(node) { return node === this || this.children.some(c => c.contains && c.contains(node)); }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
  querySelectorAll(sel) {
    const out = [];
    const match = (el) => {
      if (sel === '#cas-bd-tbody tr.cas-bd-row') return el.tagName === 'TR' && el.classList.contains('cas-bd-row');
      if (sel.startsWith('#')) return el.attrs.id === sel.slice(1);
      if (sel.startsWith('.')) return el.classList.contains(sel.slice(1));
      if (sel === 'iframe') return el.tagName === 'IFRAME';
      const attrEq = sel.match(/^\[([a-z0-9-]+)="([^"]*)"\]$/i);
      if (attrEq) return el.getAttribute(attrEq[1]) === attrEq[2];
      const attrAny = sel.match(/^\[([a-z0-9-]+)\]$/i);
      if (attrAny) return el.getAttribute(attrAny[1]) !== null;
      return false;
    };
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

function buildDom(initialStore = {}) {
  const store = new Map(Object.entries(initialStore));
  const root = new FakeEl('div', { 'data-cas-bunny-dashboard': 'readonly' });

  const tabAll = new FakeEl('button', { 'data-cas-filter': 'all', class: 'cas-bd-tab is-active' });
  const tabInUse = new FakeEl('button', { 'data-cas-filter': 'in_use', class: 'cas-bd-tab' });
  const tabUnassoc = new FakeEl('button', { 'data-cas-filter': 'unassociated', class: 'cas-bd-tab' });
  const tabProc = new FakeEl('button', { 'data-cas-filter': 'processing_failed', class: 'cas-bd-tab' });
  const search = new FakeEl('input', { id: 'cas-bd-search' });
  const emptyFilter = new FakeEl('p', { id: 'cas-bd-empty-filter', hidden: true });

  const colToggleBtn = new FakeEl('button', { id: 'cas-bd-col-toggle' });
  const colPopover = new FakeEl('div', { id: 'cas-bd-col-popover', hidden: true });
  const colCbs = {};
  for (const col of ['status', 'duration', 'storage', 'resolution', 'format', 'guid', 'views']) {
    const cb = new FakeEl('input', { 'data-cas-col-toggle': col, checked: col === 'status' || col === 'duration' });
    colCbs[col] = cb;
    colPopover.appendChild(cb);
  }

  const colCells = {};
  for (const col of ['status', 'duration', 'storage', 'resolution', 'format', 'guid', 'views']) {
    const cell = new FakeEl('td', { 'data-cas-col': col, hidden: !(col === 'status' || col === 'duration') });
    colCells[col] = cell;
    root.appendChild(cell);
  }

  const row1 = new FakeEl('tr', { class: 'cas-bd-row', 'data-cas-in-use': '1', 'data-cas-status': 'ready', 'data-cas-search': 'intro sketching trees 50a79b27' });
  const row2 = new FakeEl('tr', { class: 'cas-bd-row', 'data-cas-in-use': '0', 'data-cas-status': 'ready', 'data-cas-search': 'unused orphan 9846596e' });
  const row3 = new FakeEl('tr', { class: 'cas-bd-row', 'data-cas-in-use': '1', 'data-cas-status': 'processing', 'data-cas-search': 'encoding clip 77777777' });

  const previewAssoc = new FakeEl('button', {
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
  const previewUnassoc = new FakeEl('button', {
    'data-cas-preview-trigger': '',
    'data-preview-url': 'https://iframe.mediadelivery.net/embed/734616/9846596e?token=tok2',
    'data-title': 'Unused Orphan',
    'data-course': 'Unassociated',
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
    'data-purge-rel': 'in 6 days',
  });

  const modal = new FakeEl('div', { id: 'cas-bd-spotlight', hidden: true });
  const modalTitle = new FakeEl('h2', { id: 'cas-bd-spotlight-title' });
  const modalPlayer = new FakeEl('div', { id: 'cas-bd-spotlight-player' });
  const modalLoading = new FakeEl('div', { id: 'cas-bd-spotlight-loading', hidden: true });
  modalPlayer.appendChild(modalLoading);
  const modalCloseBtn = new FakeEl('button', { class: 'cas-bd-modal-close', 'data-cas-modal-close': '' });
  const modalBackdrop = new FakeEl('div', { class: 'cas-bd-modal-backdrop', 'data-cas-modal-close': '' });
  const metaEls = {};
  for (const key of ['course', 'placement', 'status', 'duration', 'storage', 'resolution', 'format', 'uploaded', 'purge']) {
    metaEls[key] = new FakeEl('dd', { 'data-meta': key });
    modal.appendChild(metaEls[key]);
  }
  const purgeRow = new FakeEl('div', { 'data-meta-purge-row': '', hidden: true });
  modal.appendChild(purgeRow);
  modal.appendChild(modalTitle);
  modal.appendChild(modalPlayer);
  modal.appendChild(modalCloseBtn);
  modal.appendChild(modalBackdrop);

  for (const n of [tabAll, tabInUse, tabUnassoc, tabProc, search, emptyFilter, colToggleBtn, colPopover, row1, row2, row3, previewAssoc, previewUnassoc, modal]) {
    root.appendChild(n);
  }

  const docListeners = {};
  const doc = {
    readyState: 'complete',
    querySelector: (sel) => (sel === '[data-cas-bunny-dashboard="readonly"]' ? root : root.querySelector(sel)),
    createElement: (tag) => new FakeEl(tag),
    addEventListener: (ev, fn) => { (docListeners[ev] = docListeners[ev] || []).push(fn); },
    dispatchDoc: (ev, payload) => { for (const fn of docListeners[ev] || []) fn(payload); },
  };
  const win = {
    localStorage: {
      getItem: (k) => (store.has(k) ? store.get(k) : null),
      setItem: (k, v) => store.set(k, String(v)),
    },
  };

  vm.runInNewContext(source, { document: doc, window: win, navigator: {}, setTimeout, console });

  return {
    tabAll, tabInUse, tabUnassoc, tabProc, search, emptyFilter,
    colToggleBtn, colPopover, colCbs, colCells,
    row1, row2, row3, previewAssoc, previewUnassoc,
    modal, modalTitle, modalPlayer, modalLoading, modalCloseBtn, modalBackdrop, metaEls, purgeRow,
    doc, store,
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

  // Re-initializing restores saved preferences.
  const ui2 = buildDom({ cas_bunny_dashboard_cols_v1: ui.store.get('cas_bunny_dashboard_cols_v1') });
  assert.equal(ui2.colCells.storage.hidden, false);
  assert.equal(ui2.colCells.resolution.hidden, false);
  assert.equal(ui2.colCells.guid.hidden, false);
  assert.equal(ui2.colCells.views.hidden, true);
}

// 3. Spotlight Video Player Modal: associated hides purge row, unassociated shows purge row,
//    and close via × / backdrop / Esc clears iframe.src to about:blank and removes iframe!
{
  const ui = buildDom();

  // Open associated video -> purge row hidden, referrerPolicy set, loading hides on load
  ui.previewAssoc.dispatch('click');
  assert.equal(ui.modal.hidden, false);
  assert.equal(ui.modalLoading.hidden, false);
  assert.equal(ui.modalTitle.textContent, 'Intro Sketching');
  assert.equal(ui.purgeRow.hidden, true, 'Associated video hides Estimated Purge in Spotlight modal');
  const iframe1 = ui.modalPlayer.querySelector('iframe');
  assert.ok(iframe1, 'Iframe mounted on open');
  assert.equal(iframe1.src, 'https://iframe.mediadelivery.net/embed/734616/50a79b27?token=tok1');
  assert.equal(iframe1.referrerPolicy, 'strict-origin-when-cross-origin');
  iframe1.dispatch('load');
  assert.equal(ui.modalLoading.hidden, true, 'Loading overlay hides after iframe loads');

  // Close via × -> iframe src cleared & removed
  ui.modalCloseBtn.dispatch('click');
  assert.equal(ui.modal.hidden, true);
  assert.equal(iframe1.src, 'about:blank');
  assert.equal(ui.modalPlayer.querySelectorAll('iframe').length, 0);

  // Open unassociated video -> purge row shown with UK & HK times
  ui.previewUnassoc.dispatch('click');
  assert.equal(ui.modal.hidden, false);
  assert.equal(ui.purgeRow.hidden, false, 'Unassociated video shows Estimated Purge in Spotlight modal');
  assert.match(ui.metaEls.purge.textContent, /in 6 days.*31 Dec 2026, 10:00 GMT.*31 Dec 2026, 18:00 HKT/);
  const iframe2 = ui.modalPlayer.querySelector('iframe');
  assert.ok(iframe2);

  // Close via Esc key -> iframe stopped & removed
  ui.doc.dispatchDoc('keydown', { key: 'Escape' });
  assert.equal(ui.modal.hidden, true);
  assert.equal(iframe2.src, 'about:blank');
  assert.equal(ui.modalPlayer.querySelectorAll('iframe').length, 0);

  // Open again and close via backdrop click
  ui.previewUnassoc.dispatch('click');
  assert.equal(ui.modal.hidden, false);
  ui.modalBackdrop.dispatch('click');
  assert.equal(ui.modal.hidden, true);
  assert.equal(ui.modalPlayer.querySelectorAll('iframe').length, 0);
}

console.log('PASS: Bunny Video Dashboard UI (filters, search, column chooser persistence, Spotlight preview modal)');
