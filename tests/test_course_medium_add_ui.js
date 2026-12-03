/* Item 41 (e1445): placement, stock Add suppression, truthful guidance, unsaved-edit safety.
   Vendor-shaped local regressions against the real js/cas-medium-add.js.

   Shapes modelled on Tutor 4.1.3 markup, verified in source:
     - the Medium field is  [data-cy="form-field-wrapper"] > label("Medium") + input.tutor-input-field
     - the picker's list is a portal on document.body, so there is NO list node inside the wrapper
     - the stock Add button is a plain <button type="button"> with the text "Add"
     - FormCategoriesInput renders the list INLINE: no named categories input, no list
       toggle; only the unnamed inline Search, shown when enabled and results or a typed
       search exist; zero results show "No categories found."; a loading placeholder exists
   No browser, no network. */
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');

const SOURCE = fs.readFileSync(__dirname + '/../wp-content/themes/hello-elementor-child/js/cas-medium-add.js', 'utf8');

/* ---- A very small but faithful DOM ---------------------------------------------------- */

function node(tag, props = {}) {
  const n = {
    tagName: tag.toUpperCase(), children: [], parentElement: null, dataset: {}, attributes: {},
    classList: {
      list: [],
      add(c) { if (!this.list.includes(c)) this.list.push(c); },
      toggle(c, on) { on ? this.add(c) : (this.list = this.list.filter(x => x !== c)); },
      contains(c) { return this.list.includes(c); }
    },
    listeners: {},
    textContent: props.textContent || '',
    type: props.type || '', name: props.name || '', id: props.id || '',
    appendChild(c) { c.parentElement = n; n.children.push(c); return c; },
    insertBefore(c, ref) {
      // Real DOM moves an already-attached node rather than duplicating it.
      if (c.parentElement) {
        c.parentElement.children = c.parentElement.children.filter(x => x !== c);
      }
      c.parentElement = n;
      const i = ref ? n.children.indexOf(ref) : -1;
      i < 0 ? n.children.push(c) : n.children.splice(i, 0, c);
      return c;
    },
    contains(o) { let cur = o; while (cur) { if (cur === n) return true; cur = cur.parentElement; } return false; },
    setAttribute(k, v) { n.attributes[k] = v; },
    removeAttribute(k) { delete n.attributes[k]; },
    getAttribute(k) { return n.attributes[k] === undefined ? null : n.attributes[k]; },
    addEventListener(t, fn) { (n.listeners[t] = n.listeners[t] || []).push(fn); },
    dispatchEvent(e) { (n.listeners[e.type] || []).forEach(fn => fn(e)); return true; },
    click() { n.clicked = (n.clicked || 0) + 1; },
    focus() { n.focused = true; },
    closest(sel) { let cur = n; while (cur) { if (matchesSelf(cur, sel)) return cur; cur = cur.parentElement; } return null; },
    querySelector(sel) { return findAll(n, sel)[0] || null; },
    querySelectorAll(sel) { const r = findAll(n, sel); return r; },
    matches(sel) { return matchesSelf(n, sel); },
    get isConnected() { let cur = n; while (cur) { if (cur.isRoot) return true; cur = cur.parentElement; } return false; }
  };
  Object.defineProperty(n, 'value', {
    get() { return n._value === undefined ? '' : n._value; },
    set(v) { n._value = v === undefined ? '' : v; }
  });
  Object.defineProperty(n, 'nextSibling', {
    get() {
      if (!n.parentElement) return null;
      const sib = n.parentElement.children, i = sib.indexOf(n);
      return i >= 0 && i + 1 < sib.length ? sib[i + 1] : null;
    }
  });
  Object.defineProperty(n, 'nextElementSibling', { get() { return n.nextSibling; } });
  return n;
}

function matchesSelf(n, sel) {
  const attr = sel.match(/^\[([a-z-]+)="([^"]*)"\]$/);
  if (attr) return n.attributes[attr[1]] === attr[2];
  if (sel === 'label') return n.tagName === 'LABEL';
  if (sel === 'button') return n.tagName === 'BUTTON';
  if (sel === 'p') return n.tagName === 'P';
  if (sel === 'input') return n.tagName === 'INPUT';
  if (sel === 'button[type="submit"]') return n.tagName === 'BUTTON' && n.type === 'submit';
  if (sel === 'input[name="course_categories"]') return n.tagName === 'INPUT' && n.name === 'course_categories';
  if (sel.startsWith('.')) return n.classList.contains(sel.slice(1));
  if (sel.startsWith('#')) return n.id === sel.slice(1);
  return false;
}
function findAll(root, sel) {
  const out = [];
  const parts = sel.trim().split(/\s+/);
  const target = parts[parts.length - 1];
  const ancestors = parts.slice(0, -1);
  (function walk(n) {
    n.children.forEach(c => {
      if (matchesSelf(c, target) && ancestors.every(a => c.closest(a) && c.closest(a) !== c)) out.push(c);
      walk(c);
    });
  })(root);
  return out;
}

/* ---- The builder, as Tutor renders it ------------------------------------------------ */

function buildBuilder(opts = {}) {
  const builder = node('div', { id: 'tutor-course-builder' }); builder.isRoot = true;

  // Title field: an unrelated field that must never be touched.
  const titleWrap = node('div'); titleWrap.setAttribute('data-cy', 'form-field-wrapper');
  const titleInput = node('input', { name: 'post_title' }); titleInput.value = 'Half typed title';
  titleInput.classList.add('tutor-input-field');
  const titleLabel = node('label', { textContent: 'Title' });
  titleWrap.appendChild(titleLabel); titleWrap.appendChild(titleInput);
  builder.appendChild(titleWrap);

  // The real Medium field, exactly as Tutor 4.1.3 FormCategoriesInput renders it:
  // an inline list with NO named categories input and NO list toggle. The only input it
  // renders is the unnamed inline Search, and only when the control is enabled and there
  // are results or a typed search.
  const mediumWrap = node('div'); mediumWrap.setAttribute('data-cy', 'form-field-wrapper');
  const mediumLabel = node('label', { textContent: 'Medium' });
  const list = node('div'); list.classList.add('cas-fixture-list');
  // opts.search: 'visible' (results exist) | 'typed' (zero results, search typed) | 'absent'
  if (opts.search !== 'absent') {
    const search = node('input', { placeholder: 'Search' });
    search.type = 'text';
    search.setAttribute('placeholder', 'Search');
    search.setAttribute('readonly', '');
    list.appendChild(search);
  }
  if (opts.zeroResults) {
    const none = node('span', { textContent: 'No categories found.' });
    list.appendChild(none);
  }
  if (opts.loading) {
    const loading = node('div'); loading.classList.add('cas-fixture-loading');
    list.appendChild(loading);
  }
  mediumWrap.appendChild(mediumLabel); mediumWrap.appendChild(list);
  if (opts.stockAdd !== false) {
    const stockAdd = node('button', { textContent: 'Add' });
    stockAdd.type = 'button';
    mediumWrap.appendChild(stockAdd);
    mediumWrap._stockAdd = stockAdd;
  }
  builder.appendChild(mediumWrap);

  // A field after Medium, to prove placement is directly beneath.
  const tagsWrap = node('div'); tagsWrap.setAttribute('data-cy', 'form-field-wrapper');
  tagsWrap.appendChild(node('label', { textContent: 'Tags' }));
  builder.appendChild(tagsWrap);

  const sidebar = builder.parentElement = node('div');
  const body = node('div', { id: 'body-root' }); body.isRoot = true;
  body.appendChild(sidebar); sidebar.appendChild(builder);

  // The control markup, exactly as the PHP renders it.
  const root = node('section'); root.id = 'cas-medium-add';
  root.classList.add('cas-medium-add');
  const heading = node('h2', { textContent: 'Add a Medium' });
  const form = node('form'); form.classList.add('cas-medium-add-form');
  const label = node('label', { textContent: 'New Medium name' });
  const input = node('input'); input.id = 'cas-medium-add-name';
  const submit = node('button', { textContent: 'Add Medium' }); submit.type = 'submit';
  const status = node('p'); status.classList.add('cas-medium-add-status');
  form.appendChild(label); form.appendChild(input); form.appendChild(submit);
  root.appendChild(heading); root.appendChild(form); root.appendChild(status);
  root.dataset.nonce = 'n'; root.dataset.course = '34'; root.dataset.endpoint = '/ajax';
  body.appendChild(root);

  return { body, builder, titleWrap, titleInput, mediumWrap, mediumLabel, list, tagsWrap, root, form, input, submit, status };
}

function run(dom, fetchImpl, opts = {}) {
  const timers = [];
  let observed = null;
  const ctx = {
    document: {
      getElementById: id => {
        if (id === dom.root.id) return dom.root;          // the PHP section
        if (id === dom.input.id) return dom.input;
        if (id === 'tutor-course-builder') return opts.noBuilder ? null : dom.builder;
        return null;
      },
      querySelector: sel => findAll(dom.body, sel)[0] || null,
      querySelectorAll: sel => findAll(dom.body, sel),
      createElement: tag => node(tag),
      body: dom.body
    },
    window: { addEventListener() {} },
    console, URLSearchParams, Object, Array, fetch: fetchImpl,
    Event: class { constructor(t) { this.type = t; } },
    HTMLInputElement: { prototype: Object.defineProperty({}, 'value', {
      get() { return this._value === undefined ? '' : this._value; },
      set(v) { this._value = v === undefined ? '' : v; }
    }) },
    MutationObserver: opts.noObserver ? undefined : class { constructor(fn) { observed = fn; } observe() {} disconnect() {} },
    setTimeout: (fn) => { timers.push(fn); return timers.length; },
    setInterval: (fn) => { timers.push(fn); return 1; },
    clearInterval: () => {}, clearTimeout: () => {}
  };
  ctx.globalThis = ctx;
  vm.createContext(ctx);
  try { vm.runInContext(SOURCE, ctx); } catch (e) { console.log('SCRIPT ERROR:', e.message); }
  return { ctx, flush: () => timers.splice(0).forEach(fn => fn()), observer: () => observed };
}

const okFetch = payload => () => Promise.resolve({ json: () => Promise.resolve(payload) });

const tests = [];
const test = (name, fn) => tests.push([name, fn]);

/* ---- Tests --------------------------------------------------------------------------- */

test('control sits directly beneath the real Medium field', () => {
  const d = buildBuilder();
  run(d, okFetch({ success: true, data: {} }));
  const sib = d.mediumWrap.nextElementSibling;
  assert.equal(sib, d.root, 'the control must be the next sibling of the Medium wrapper');
  assert.notEqual(d.tagsWrap.nextElementSibling, d.root, 'it must not drift past the next field');
});

test('the anchor is the label text, not the form input name', () => {
  const d = buildBuilder();
  // Rename the input to something unrelated: the field is still Medium.
  d.mediumLabel.textContent = 'Medium';   // the label is the anchor, not any input
  assert.equal(findAll(d.mediumWrap, 'input[name="course_categories"]').length, 0,
    'the real markup has no named categories input');
  run(d, okFetch({ success: true, data: {} }));
  assert.equal(d.mediumWrap.nextElementSibling, d.root, 'placement must not depend on the input name');
});

test('placement is idempotent across repeated calls and remounts', () => {
  const d = buildBuilder();
  const r = run(d, okFetch({ success: true, data: {} }));
  r.flush(); r.flush();
  assert.equal(findAll(d.builder, '.cas-medium-add').length, 1, 'exactly one control beside the field');
  // Simulate a React remount: the old wrapper leaves the DOM and a new one appears.
  d.builder.children = d.builder.children.filter(c => c !== d.mediumWrap);
  d.mediumWrap.parentElement = null;
  const fresh = node('div'); fresh.setAttribute('data-cy', 'form-field-wrapper');
  fresh.id = 'fresh-medium';
  fresh.appendChild(node('label', { textContent: 'Medium' }));
  // React re-mounts the field in the sidebar, before the control's current position.
  d.builder.insertBefore(fresh, d.builder.children[0]);
  // A real mutation fires the observer; invoke it as the browser would.
  const fn = r.observer();
  if (fn) fn([], {});
  r.flush(); r.flush();
  assert.equal(fresh.nextElementSibling, d.root, 'a remount must re-place the same control');
  assert.equal(findAll(d.builder, '.cas-medium-add').length, 1, 'still exactly one control in the builder');
});

test('placement survives a late mount', () => {
  const d = buildBuilder();
  // No Medium field yet.
  d.builder.children = d.builder.children.filter(c => c !== d.mediumWrap);
  const r = run(d, okFetch({ success: true, data: {} }));
  assert.notEqual(d.mediumWrap.nextElementSibling, d.root, 'nothing to attach to yet');
  // Tutor mounts the field afterwards.
  d.builder.appendChild(d.mediumWrap);
  r.flush();
  assert.equal(d.mediumWrap.nextElementSibling, d.root, 'the control must appear once the field mounts');
});

test('only the stock Add is suppressed, not the picker toggle', () => {
  const d = buildBuilder();
  run(d, okFetch({ success: true, data: {} }));
  const stock = d.mediumWrap._stockAdd;
  assert.ok(stock.classList.contains('cas-medium-stock-add-hidden'), 'stock Add must be hidden');
  assert.equal(stock.getAttribute('aria-disabled'), 'true');
  assert.equal(stock.getAttribute('tabindex'), '-1');
  const hints = findAll(d.mediumWrap, 'p').filter(p => p.textContent.includes('Add a Medium'));
  assert.ok(hints.length >= 1, 'a visible hint must explain the replacement');
});

test('administrator-shaped and unrelated fields are untouched', () => {
  const d = buildBuilder();
  run(d, okFetch({ success: true, data: {} }));
  assert.equal(d.titleInput.value, 'Half typed title', 'an unrelated field must keep its value');
  assert.equal(d.titleWrap.nextElementSibling.tagName, 'DIV', 'unrelated wrappers must not be reordered');
  assert.equal(d.titleInput.getAttribute('aria-invalid'), null);
  const search = findAll(d.mediumWrap, 'input')[0];
  assert.equal(search.getAttribute('aria-invalid'), null, 'the inline Search must not be altered');
  assert.equal(search.getAttribute('placeholder'), 'Search', 'the Search field keeps its identity');
});

test('creation posts the course-scoped action', async () => {
  const d = buildBuilder();
  let body = null;
  run(d, (u, o) => { body = o.body; return Promise.resolve({ json: () => Promise.resolve({ success: true, data: { name: 'Pencil' } }) }); });
  d.input.value = 'Pencil';
  d.form.dispatchEvent({ type: 'submit', preventDefault() {} });
  await new Promise(r => globalThis.setTimeout(r, 0));
  assert.ok(body.includes('action=cas_medium_add'));
  assert.ok(body.includes('course_id=34'));
  assert.ok(body.includes('name=Pencil'));
});

test('inline list with results: guidance covers a prior exact-name search', async () => {
  const d = buildBuilder({ search: 'visible' });
  run(d, okFetch({ success: true, data: { name: 'Pencil' } }));
  d.input.value = 'Pencil';
  d.form.dispatchEvent({ type: 'submit', preventDefault() {} });
  await new Promise(r => globalThis.setTimeout(r, 0));
  const text = d.status.textContent;
  assert.ok(/Search box/i.test(text), 'it must name the Search box');
  assert.ok(/exact name/i.test(text), 'it must name the pre-searched exact-name case');
  assert.ok(/clear or change/i.test(text), 'it must say to clear or change that search');
  assert.ok(/wait for the results to update/i.test(text), 'it must say to wait for the results');
  assert.ok(/search for the name again/i.test(text), 'it must say to search again');
  assert.ok(/select it/i.test(text), 'the person must still select it');
  assert.ok(!/is now listed|now shows|now available/i.test(text), 'must not claim it is listed');
});

test('zero results with Search typed: still offers the refine path', async () => {
  // Tutor shows Search when results exist OR a search has been typed, so zero results
  // with a typed search still has Search on screen.
  const d = buildBuilder({ search: 'typed', zeroResults: true });
  run(d, okFetch({ success: true, data: { name: 'Pencil' } }));
  d.input.value = 'Pencil';
  d.form.dispatchEvent({ type: 'submit', preventDefault() {} });
  await new Promise(r => globalThis.setTimeout(r, 0));
  assert.ok(/Search box/i.test(d.status.textContent), 'zero results with Search present still gets the refine path');
});

test('empty list, no Search yet: guidance points at save and reopen', async () => {
  const d = buildBuilder({ search: 'absent' });
  run(d, okFetch({ success: true, data: { name: 'Pencil' } }));
  d.input.value = 'Pencil';
  d.form.dispatchEvent({ type: 'submit', preventDefault() {} });
  await new Promise(r => globalThis.setTimeout(r, 0));
  const text = d.status.textContent;
  assert.ok(/If Search is not there/i.test(text), 'it must handle Search being absent');
  assert.ok(/save your edits/i.test(text), 'it must offer saving edits');
  assert.ok(/reopen this course/i.test(text), 'it must offer reopening the course');
  assert.ok(!/Lessons tab/i.test(text), 'it must not promise a tab switch refetches');
  assert.ok(!/is now listed|now shows|now available/i.test(text), 'must not claim it is listed');
});

test('loading state: guidance is unchanged and makes no claim about the list', async () => {
  const d = buildBuilder({ search: 'absent', loading: true });
  run(d, okFetch({ success: true, data: { name: 'Pencil' } }));
  d.input.value = 'Pencil';
  d.form.dispatchEvent({ type: 'submit', preventDefault() {} });
  await new Promise(r => globalThis.setTimeout(r, 0));
  const text = d.status.textContent;
  assert.ok(/If Search is not there/i.test(text), 'loading still falls to the same conditional');
  assert.ok(!/loading|please wait/i.test(text), 'it must not narrate Tutor loading state');
});

test('guidance never claims anything was saved or selected for the person', async () => {
  for (const state of ['visible', 'absent']) {
    const d = buildBuilder({ search: state });
    run(d, okFetch({ success: true, data: { name: 'Pencil' } }));
    d.input.value = 'Pencil';
    d.form.dispatchEvent({ type: 'submit', preventDefault() {} });
    await new Promise(r => globalThis.setTimeout(r, 0));
    const text = d.status.textContent;
    assert.ok(/Nothing has been saved or selected for you/i.test(text), 'must disclaim auto-save and auto-select');
    assert.ok(!/automatically saved/i.test(text));
    assert.equal(d.titleInput.value, 'Half typed title', 'unsaved edits are untouched');
  }
});

test('duplicate gets the same conditional instruction, not a dead end', async () => {
  const d = buildBuilder({ search: 'visible' });
  run(d, okFetch({ success: false, data: { message: 'That Medium already exists.', existing: 'Watercolour' } }));
  d.input.value = 'watercolour';
  d.form.dispatchEvent({ type: 'submit', preventDefault() {} });
  await new Promise(r => globalThis.setTimeout(r, 0));
  const text = d.status.textContent;
  assert.ok(text.includes('Watercolour'), 'it names the existing term');
  assert.ok(/Search box/i.test(text), 'duplicate also offers the Search refine path');
  assert.ok(/reopen this course/i.test(text), 'duplicate also offers the save-and-reopen path');
  assert.equal(d.input.getAttribute('aria-invalid'), 'true');
});

test('it never drives the picker search synthetically and never selects a value', async () => {
  const d = buildBuilder();
  run(d, okFetch({ success: true, data: { name: 'Pencil' } }));
  d.input.value = 'Pencil';
  d.form.dispatchEvent({ type: 'submit', preventDefault() {} });
  await new Promise(r => globalThis.setTimeout(r, 0));
  const search = findAll(d.mediumWrap, 'input')[0];
  assert.equal(search._value === undefined || search._value === '', true, 'the inline Search must not be typed into');
  assert.equal(d.mediumLabel.clicked, undefined, 'the list must not be opened programmatically');
});

test('a missing course context is reported, not retried', async () => {
  const d = buildBuilder();
  run(d, okFetch({ success: false, data: { message: 'This page could not tell which course you are editing, so no Medium was added.' } }));
  d.input.value = 'Pencil';
  d.form.dispatchEvent({ type: 'submit', preventDefault() {} });
  await new Promise(r => globalThis.setTimeout(r, 0));
  assert.ok(d.status.textContent.includes('which course'));
});

test('an unsaved edit survives and navigation is prevented', async () => {
  const d = buildBuilder();
  let navigated = false;
  run(d, (u, o) => {
    assert.ok(!o.body.includes('post_title'), 'other fields must never be submitted');
    return Promise.resolve({ json: () => Promise.resolve({ success: true, data: { name: 'Pencil' } }) });
  });
  d.input.value = 'Pencil';
  d.form.dispatchEvent({ type: 'submit', preventDefault() { navigated = true; } });
  await new Promise(r => globalThis.setTimeout(r, 0));
  assert.equal(d.titleInput.value, 'Half typed title');
  assert.ok(navigated, 'the submit must be intercepted, never navigated');
});

/* ---- Run ----------------------------------------------------------------------------- */

(async () => {
  let failed = 0;
  for (const [name, fn] of tests) {
    try { await fn(); console.log('  ok  ' + name); }
    catch (e) { failed++; console.log('FAIL  ' + name + ' :: ' + e.message); }
  }
  console.log(failed ? `${failed} failed` : 'Course Medium add UI checks passed.');
  process.exitCode = failed ? 1 : 0;
})();
