// Offline component regression tests for unsaved-video amber warning banner,
// beforeunload tab-leave protection lifecycle, and asset version 1.2.2 bump.
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('wp-content/plugins/cas-bunny-uploader/assets/editor.js', 'utf8');
const css = fs.readFileSync('wp-content/plugins/cas-bunny-uploader/assets/editor.css', 'utf8');
const includes = fs.readFileSync('wp-content/plugins/cas-bunny-uploader/includes.php', 'utf8');
const pluginHeader = fs.readFileSync('wp-content/plugins/cas-bunny-uploader/cas-bunny-uploader.php', 'utf8');

const settle = () => new Promise(r => setImmediate(r));
const jsonReply = (status, body) => ({
  ok: status >= 200 && status < 300,
  status,
  json: async () => body,
});

function depsChanged(prev, next) {
  if (!prev || !next) return true;
  if (prev.length !== next.length) return true;
  for (let i = 0; i < prev.length; i++) {
    if (!Object.is(prev[i], next[i])) return true;
  }
  return false;
}

async function mount(fetchImpl, options = {}) {
  let slots = [], effectSlots = [], cursor = 0, effectCursor = 0;
  let lesson, highlight, tree, interval, timers = [];
  const tusInstances = [];
  const beforeUnloadListeners = new Set();
  const docClickCapture = new Set();
  const docKeydownCapture = new Set();
  let confirmCalls = [];
  let confirmReturn = options.confirmReturn !== undefined ? options.confirmReturn : false;
  let modalPresent = options.modalPresent !== undefined ? options.modalPresent : true;
  const input = { value: options.initialInput || '', dispatchEvent() {} };
  const store = new Map(Object.entries(options.store || {}));
  class Input {}
  Object.defineProperty(Input.prototype, 'value', { set(v) { input.value = v; } });

  const pendingEffects = [];
  const hooks = {
    createElement(type, props, ...children) {
      return { type, props: props || {}, children: children.flat() };
    },
    useRef(v) {
      const i = cursor++;
      return slots[i] || (slots[i] = { current: v });
    },
    useState(v) {
      const i = cursor++;
      if (!(i in slots)) slots[i] = v;
      return [slots[i], next => { slots[i] = typeof next === 'function' ? next(slots[i]) : next; }];
    },
    useEffect(fn, deps) {
      const i = effectCursor++;
      pendingEffects.push({ i, fn, deps });
    },
  };

  const modalEl = {
    contains() { return true; },
    matches(sel) { return sel.includes('tutor-modal'); },
    closest(sel) { return sel === '[data-cy="tutor-modal"]' ? modalEl : null; },
  };
  const env = {
    wp: { element: hooks },
    window: {
      casBunnyEditor: { root: '/wp-json/cas-video/v1/', course: 10, user: 2, nonce: 'nonce-12345678' },
      confirm(msg) { confirmCalls.push(msg); return confirmReturn; },
      addEventListener(type, fn) {
        if (type === 'beforeunload') beforeUnloadListeners.add(fn);
      },
      removeEventListener(type, fn) {
        if (type === 'beforeunload') beforeUnloadListeners.delete(fn);
      },
    },
    document: {
      querySelector(q) {
        if (q === '[data-cy="tutor-modal"]') return modalPresent ? modalEl : null;
        return q.includes('title') ? { value: options.title || 'Lesson One' } : input;
      },
      addEventListener(type, fn, capture) {
        if (type === 'click' && capture) docClickCapture.add(fn);
        if (type === 'keydown' && capture) docKeydownCapture.add(fn);
      },
      removeEventListener(type, fn, capture) {
        if (type === 'click' && capture) docClickCapture.delete(fn);
        if (type === 'keydown' && capture) docKeydownCapture.delete(fn);
      },
    },
    HTMLInputElement: Input,
    Event: class {},
    crypto: { getRandomValues(a) { a.fill(5); } },
    Uint8Array,
    Date,
    localStorage: {
      get length() { return store.size; },
      key(i) { return [...store.keys()][i]; },
      getItem(k) { return store.get(k) || null; },
      setItem(k, v) { store.set(k, v); },
      removeItem(k) { store.delete(k); },
    },
    setTimeout(fn) { timers.push(fn); return timers.length; },
    clearTimeout() {},
    setInterval(fn) { interval = fn; return 1; },
    clearInterval() { interval = null; },
    console,
    fetch: async (url, opt) => fetchImpl(url, opt),
    tus: {
      Upload: class {
        constructor(file, opt) {
          this.file = file;
          this.options = opt;
          this.started = false;
          tusInstances.push(this);
        }
        async findPreviousUploads() { return []; }
        resumeFromPreviousUpload() {}
        start() { this.started = true; }
        async abort() {}
      },
    },
    Tutor: {
      CourseBuilder: {
        Curriculum: { Lesson: { registerField() {}, registerContent(_s, o) { lesson = o.component.type; } } },
        Basic: { registerField() {}, registerContent(_s, o) { highlight = o.component.type; } },
      },
    },
  };
  env.window.Tutor = env.Tutor;
  vm.runInNewContext(source, env);

  function flushEffects() {
    while (pendingEffects.length) {
      const { i, fn, deps } = pendingEffects.shift();
      const prev = effectSlots[i];
      if (!prev || depsChanged(prev.deps, deps)) {
        if (prev && typeof prev.cleanup === 'function') prev.cleanup();
        const cleanup = fn();
        effectSlots[i] = { deps, cleanup };
      }
    }
  }

  function render() {
    cursor = 0;
    effectCursor = 0;
    pendingEffects.length = 0;
    tree = (options.highlight ? highlight : lesson)({ courseMode: !!options.highlight });
    flushEffects();
    return tree;
  }

  function unmount() {
    for (const slot of effectSlots) {
      if (slot && typeof slot.cleanup === 'function') slot.cleanup();
    }
    effectSlots = [];
  }

  function all(node) {
    if (Array.isArray(node)) return node.flatMap(all);
    if (!node || typeof node !== 'object') return [];
    return [node, ...(node.children || []).flatMap(all)];
  }
  function button(label) {
    return all(tree).find(x => x.type === 'button' && x.children.some(c => typeof c === 'string' && c === label));
  }
  function buttonMatching(label) {
    return all(tree).find(x => x.type === 'button' && x.children.some(c => typeof c === 'string' && c.includes(label)));
  }
  function unsavedBanner() {
    return all(tree).find(x => x.props && typeof x.props.className === 'string' && x.props.className.includes('cas-bunny-unsaved-banner'));
  }
  function unsavedBannerText() {
    const node = unsavedBanner();
    return node ? node.children.filter(c => typeof c === 'string').join('') : '';
  }
  function dispatchBeforeUnload() {
    const evt = {
      defaultPrevented: false,
      returnValue: undefined,
      preventDefault() { this.defaultPrevented = true; },
    };
    for (const fn of [...beforeUnloadListeners]) fn(evt);
    return evt;
  }
  function makeModalButton({ dataCy = '', ariaLabel = '', text = '', type = 'button', inUploader = false } = {}) {
    const btn = {
      type,
      textContent: text,
      getAttribute(k) {
        if (k === 'data-cy') return dataCy;
        if (k === 'aria-label') return ariaLabel;
        return null;
      },
      matches() { return false; },
      closest(sel) {
        if (sel === '.cas-bunny-uploader') return inUploader ? {} : null;
        if (sel === '[data-cy="tutor-modal"]') return modalEl;
        if (sel === 'button, [role="button"]') return btn;
        return null;
      },
    };
    return btn;
  }
  function dispatchDocClick(target) {
    const evt = {
      target,
      defaultPrevented: false,
      stopped: false,
      preventDefault() { this.defaultPrevented = true; },
      stopPropagation() { this.stopped = true; },
      stopImmediatePropagation() { this.stopped = true; },
    };
    for (const fn of [...docClickCapture]) fn(evt);
    return evt;
  }
  function dispatchDocKeydown(key) {
    const evt = {
      key,
      defaultPrevented: false,
      stopped: false,
      preventDefault() { this.defaultPrevented = true; },
      stopPropagation() { this.stopped = true; },
      stopImmediatePropagation() { this.stopped = true; },
    };
    for (const fn of [...docKeydownCapture]) fn(evt);
    return evt;
  }
  function chooseFile(resume = false) {
    const file = { name: 'clip.mp4', size: 4096, lastModified: 123, type: 'video/mp4' };
    all(tree).find(x => x.type === 'input' && x.props.type === 'file').props.onChange({
      target: { files: [file], dataset: { resume: resume ? 'yes' : '' }, value: 'x' },
    });
  }
  async function flush() {
    for (let i = 0; i < 8; i++) await settle();
    render();
  }

  render();
  if (options.highlight) {
    all(tree).find(x => x.type === 'input' && x.props.type === 'checkbox').props.onChange({ target: { checked: true } });
    render();
  }

  return {
    render,
    unmount,
    button,
    buttonMatching,
    unsavedBanner,
    unsavedBannerText,
    beforeUnloadCount: () => beforeUnloadListeners.size,
    dispatchBeforeUnload,
    modalEl,
    makeModalButton,
    dispatchDocClick,
    dispatchDocKeydown,
    confirmCalls,
    setConfirmReturn(v) { confirmReturn = v; },
    docGuardCount: () => docClickCapture.size + docKeydownCapture.size,
    chooseFile,
    flush,
    input,
    tusInstances,
    watch: () => interval && interval(),
  };
}

const CTX_1 = 'a'.repeat(32);
const CTX_2 = 'b'.repeat(32);
const JOB_1 = 'c'.repeat(32);
const SIG = '9'.repeat(64);
const NOW_SEC = Math.floor(Date.now() / 1000);

(async () => {
  // 1. Source, CSS, and asset version invariants
  assert.match(css, /\.cas-bunny-unsaved-banner\b/);
  assert.match(css, /#fff8e5/);
  assert.match(css, /#b26200/);
  assert.match(includes, /wp_enqueue_script\('cas-bunny-editor',plugins_url\('assets\/editor\.js',__FILE__\),array\('cas-bunny-tus','wp-element','tutor-course-builder'\),'1\.3\.2',true\);/);
  assert.match(includes, /wp_enqueue_style\('cas-bunny-editor',plugins_url\('assets\/editor\.css',__FILE__\),array\(\),'1\.3\.2'\);/);
  assert.match(pluginHeader, /Version:\s*1\.1\.2/);

  // 2. Lesson upload -> uploading triggers beforeunload (no amber banner yet) ->
  //    processing after receipt clears beforeunload -> ready auto-selects and shows amber banner + beforeunload ->
  //    Clear removes both banner and beforeunload
  {
    let pollStep = 0;
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return jsonReply(200, { id: CTX_1, revision: 0, current: { has_video: false } });
      if (url.endsWith('/uploads')) return jsonReply(200, { id: JOB_1, state: 'uploading', expires: NOW_SEC + 3600 });
      if (url.endsWith('/authorisation')) {
        return jsonReply(200, { endpoint: 'https://video.bunnycdn.com/tusupload', video: '12345678-1234-4123-8123-abcdef987654', library: '1', expires: NOW_SEC + 3600, signature: SIG });
      }
      if (url.endsWith('/received')) return jsonReply(200, { id: JOB_1, state: 'processing', received: NOW_SEC });
      if (url.endsWith('/uploads/' + JOB_1)) {
        pollStep++;
        if (pollStep === 1) return jsonReply(200, { id: JOB_1, state: 'processing', progress: 50, received: NOW_SEC });
        return jsonReply(200, { id: JOB_1, state: 'ready', progress: 100, duration: 90, preview: 'https://iframe.mediadelivery.net/embed/1/12345678-1234-4123-8123-abcdef987654' });
      }
      if (url.endsWith('/selection')) return jsonReply(200, { revision: pollStep === 2 ? 1 : 2 });
      throw new Error('Unexpected fetch: ' + url);
    });

    // Clean initial state: no amber banner, no beforeunload
    assert.equal(ui.unsavedBanner(), undefined);
    assert.equal(ui.beforeUnloadCount(), 0);
    assert.equal(ui.dispatchBeforeUnload().defaultPrevented, false);

    // Start upload -> active transferring triggers beforeunload, not amber banner
    ui.chooseFile(false);
    await ui.flush();
    assert.equal(ui.unsavedBanner(), undefined, 'no unsaved banner while transfer is still uploading');
    assert.equal(ui.beforeUnloadCount(), 1, 'beforeunload registered while uploading');
    assert.equal(ui.dispatchBeforeUnload().defaultPrevented, true);

    // Upload transfer finishes -> Bunny confirms receipt (processing) -> beforeunload released
    ui.tusInstances[0].options.onSuccess();
    await ui.flush();
    assert.equal(ui.unsavedBanner(), undefined);
    assert.equal(ui.beforeUnloadCount(), 0, 'beforeunload cleared while Bunny processes confirmed upload');

    // Manual Check status returns ready -> auto-selects -> amber banner + beforeunload active
    ui.button('Check status').props.onClick();
    await ui.flush();
    const banner = ui.unsavedBanner();
    assert.ok(banner, 'amber banner shown when ready upload is staged but unsaved');
    assert.equal(banner.props.role, 'status');
    assert.equal(banner.props['aria-live'], 'polite');
    assert.equal(ui.unsavedBannerText(), 'Not saved yet — click Update (top right) to save this video.');
    assert.equal(ui.beforeUnloadCount(), 1, 'beforeunload registered when staged video awaits Update');
    const evt = ui.dispatchBeforeUnload();
    assert.equal(evt.defaultPrevented, true);
    assert.equal(evt.returnValue, '');

    // Clicking Clear removes amber banner and unregisters beforeunload
    ui.button('Clear').props.onClick();
    await ui.flush();
    assert.equal(ui.unsavedBanner(), undefined, 'amber banner removed after Clear');
    assert.equal(ui.beforeUnloadCount(), 0, 'beforeunload removed after Clear');
  }

  // 3. Same-lesson recovery & pending removal on lesson with saved video + Cancel change + unmount cleanup
  {
    let rev = 0;
    const ui = await mount(async url => {
      if (url.endsWith('/contexts/' + CTX_1)) {
        return jsonReply(200, { id: CTX_1, revision: 0, lesson: 12, current: { has_video: true, duration: 60 }, pending: null, recoverable: { id: JOB_1, state: 'ready', duration: 75 } });
      }
      if (url.endsWith('/selection')) return jsonReply(200, { revision: ++rev });
      throw new Error('Unexpected fetch: ' + url);
    }, { initialInput: CTX_1 + ':0' });

    ui.watch();
    await ui.flush();
    assert.equal(ui.unsavedBanner(), undefined, 'no banner on clean reopened lesson');
    assert.equal(ui.beforeUnloadCount(), 0, 'no beforeunload on clean reopened lesson');

    // Use this upload -> amber banner + beforeunload
    ui.button('Use this upload').props.onClick();
    await ui.flush();
    assert.equal(ui.unsavedBannerText(), 'Not saved yet — click Update (top right) to save this video.');
    assert.equal(ui.beforeUnloadCount(), 1);

    // Cancel change -> clears both
    ui.button('Cancel change').props.onClick();
    await ui.flush();
    assert.equal(ui.unsavedBanner(), undefined);
    assert.equal(ui.beforeUnloadCount(), 0);

    // Remove from lesson -> pending removal shows amber banner + beforeunload + Cancel change
    ui.button('Remove from lesson').props.onClick();
    await ui.flush();
    assert.equal(ui.unsavedBannerText(), 'Not saved yet — click Update (top right) to remove this video.');
    assert.equal(ui.beforeUnloadCount(), 1);
    assert.ok(ui.button('Cancel change'), 'Cancel change offered for pending removal');

    // Unmount (e.g. Lesson modal saved & closed) removes beforeunload cleanly
    ui.unmount();
    assert.equal(ui.beforeUnloadCount(), 0, 'unmount removes beforeunload listener');
  }

  // 4. Course Highlights mode: exact highlights banner copy + cleared when Tutor reloads fresh context after Update
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts/' + CTX_1)) {
        return jsonReply(200, { id: CTX_1, revision: 0, current: { has_video: false }, pending: null, recoverable: { id: JOB_1, state: 'ready', duration: 45 } });
      }
      if (url.endsWith('/contexts/' + CTX_2)) {
        return jsonReply(200, { id: CTX_2, revision: 0, current: { has_video: true, duration: 45 }, pending: null, recoverable: null });
      }
      if (url.endsWith('/selection')) return jsonReply(200, { revision: 1 });
      throw new Error('Unexpected fetch: ' + url);
    }, { highlight: true, initialInput: CTX_1 + ':0' });

    ui.watch();
    await ui.flush();
    assert.equal(ui.unsavedBanner(), undefined);
    assert.equal(ui.beforeUnloadCount(), 0);

    ui.button('Use this upload').props.onClick();
    await ui.flush();
    assert.equal(ui.unsavedBannerText(), 'Not saved yet — click Update (top right) to save this highlights video.');
    assert.equal(ui.beforeUnloadCount(), 1);

    // Simulate Tutor course Update succeeding and returning a fresh context token CTX_2:0
    ui.input.value = CTX_2 + ':0';
    ui.watch();
    await ui.flush();
    assert.equal(ui.unsavedBanner(), undefined, 'banner disappears once course save loads fresh context');
    assert.equal(ui.beforeUnloadCount(), 0, 'beforeunload cleared once course save loads fresh context');
  }

  // 5. Interrupted upload clears beforeunload; cancelling upload also keeps beforeunload clean
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return jsonReply(200, { id: CTX_1, revision: 0, current: { has_video: false } });
      if (url.endsWith('/uploads')) return jsonReply(200, { id: JOB_1, state: 'uploading', expires: NOW_SEC + 3600 });
      if (url.endsWith('/authorisation')) {
        return jsonReply(200, { endpoint: 'https://video.bunnycdn.com/tusupload', video: '12345678-1234-4123-8123-abcdef987654', library: '1', expires: NOW_SEC + 3600, signature: SIG });
      }
      if (url.endsWith('/cancel')) return jsonReply(200, { id: JOB_1, state: 'cancelled' });
      throw new Error('Unexpected fetch: ' + url);
    });

    ui.chooseFile(false);
    await ui.flush();
    assert.equal(ui.beforeUnloadCount(), 1, 'beforeunload active while uploading');

    ui.tusInstances[0].options.onError(new Error('Network down'));
    ui.render();
    assert.equal(ui.beforeUnloadCount(), 0, 'beforeunload cleared when transfer is interrupted');

    ui.button('Cancel upload').props.onClick();
    await ui.flush();
    assert.equal(ui.beforeUnloadCount(), 0);
    assert.equal(ui.unsavedBanner(), undefined);
  }

  // 6. U1: preparing phase & unconfirmed processing trigger beforeunload; Tutor modal close/Cancel/backdrop/Escape guarded with confirm(), Update button never blocked
  {
    let resolveUploadCreate;
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return jsonReply(200, { id: CTX_1, revision: 0, lesson: 12, current: { has_video: false } });
      if (url.endsWith('/uploads')) return new Promise(r => { resolveUploadCreate = r; });
      if (url.endsWith('/authorisation')) {
        return jsonReply(200, { endpoint: 'https://video.bunnycdn.com/tusupload', video: '12345678-1234-4123-8123-abcdef987654', library: '1', now: NOW_SEC, expires: NOW_SEC + 3600, signature: SIG });
      }
      if (url.endsWith('/received')) return jsonReply(503, { message: 'Temporary receipt failure' });
      if (url.endsWith('/uploads/' + JOB_1)) return jsonReply(200, { id: JOB_1, state: 'processing', progress: 15, received: 0 });
      throw new Error('Unexpected fetch: ' + url);
    }, { confirmReturn: false });

    assert.equal(ui.docGuardCount(), 0, 'U1: no modal guard while idle');

    // Start upload -> stays in preparing phase while POST /uploads is pending
    ui.chooseFile(false);
    await ui.flush();
    assert.equal(ui.beforeUnloadCount(), 1, 'U1: beforeunload active during preparing phase');
    assert.equal(ui.docGuardCount(), 2, 'U1: click + keydown modal guards active during preparing phase');

    // Finish creating upload -> uploading phase
    resolveUploadCreate(jsonReply(200, { id: JOB_1, state: 'uploading', expires: NOW_SEC + 3600 }));
    await ui.flush();
    assert.equal(ui.beforeUnloadCount(), 1);

    // Close X button blocked when confirm returns false
    const closeBtn = ui.makeModalButton({ ariaLabel: 'Close', text: '×' });
    const evClose = ui.dispatchDocClick(closeBtn);
    assert.equal(evClose.defaultPrevented, true, 'U1: Modal Close X blocked when user cancels confirm');
    assert.equal(evClose.stopped, true);

    // Cancel button blocked when confirm returns false
    const cancelBtn = ui.makeModalButton({ text: 'Cancel' });
    const evCancel = ui.dispatchDocClick(cancelBtn);
    assert.equal(evCancel.defaultPrevented, true, 'U1: Modal Cancel button blocked when user cancels confirm');

    // Backdrop click blocked when confirm returns false
    const evBackdrop = ui.dispatchDocClick(ui.modalEl);
    assert.equal(evBackdrop.defaultPrevented, true, 'U1: Modal backdrop click blocked when user cancels confirm');

    // Escape key blocked when confirm returns false
    const evEsc = ui.dispatchDocKeydown('Escape');
    assert.equal(evEsc.defaultPrevented, true, 'U1: Escape key blocked when user cancels confirm');
    assert.equal(evEsc.stopped, true);

    // Update / Save button is NEVER intercepted or blocked!
    const beforeConfirms = ui.confirmCalls.length;
    const updateBtn = ui.makeModalButton({ dataCy: 'save-lesson', text: 'Update', type: 'submit' });
    const evUpdate = ui.dispatchDocClick(updateBtn);
    assert.equal(evUpdate.defaultPrevented, false, 'U1: Update button must NEVER be blocked');
    assert.equal(ui.confirmCalls.length, beforeConfirms, 'U1: Update button must NEVER prompt confirm()');

    // Uploader's own Cancel upload button inside .cas-bunny-uploader is NEVER intercepted!
    const uploaderCancel = ui.makeModalButton({ text: 'Cancel upload', inUploader: true });
    const evUploader = ui.dispatchDocClick(uploaderCancel);
    assert.equal(evUploader.defaultPrevented, false, 'U1: Uploader internal buttons must not trigger modal guard');
    assert.equal(ui.confirmCalls.length, beforeConfirms);

    // When confirm returns true, closing is allowed
    ui.setConfirmReturn(true);
    const evAllow = ui.dispatchDocKeydown('Escape');
    assert.equal(evAllow.defaultPrevented, false, 'U1: Escape allowed when user confirms');

    // Transfer finishes but /received fails -> unconfirmed processing keeps beforeunload & modal guard active!
    ui.setConfirmReturn(false);
    ui.tusInstances[0].options.onSuccess();
    await ui.flush();
    assert.equal(ui.beforeUnloadCount(), 1, 'U1: unconfirmed processing keeps beforeunload active');
    assert.equal(ui.docGuardCount(), 2, 'U1: unconfirmed processing keeps modal guard active');
    assert.equal(ui.dispatchDocClick(closeBtn).defaultPrevented, true, 'U1: unconfirmed processing blocks modal close');
  }

  console.log('PASS: unsaved-video amber banner, U1 modal close/beforeunload guards, and asset version 1.3.2');
})().catch(e => {
  console.error(e);
  process.exitCode = 1;
});
