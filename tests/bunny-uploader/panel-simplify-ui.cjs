// Offline component regression tests for simplified video panel controls:
// primary Upload video vs quiet secondary Choose existing, 0-match auto-start,
// contextual Resume upload visibility, Clear / Cancel change (no "Keep saved video"),
// and clarified top-right Update hints.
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

async function mount(fetchImpl, options = {}) {
  let slots = [], cursor = 0, lesson, highlight, tree, interval, timers = [];
  const tusInstances = [];
  const input = { value: options.initialInput || '', dispatchEvent() {} };
  const store = new Map(Object.entries(options.store || {}));
  class Input {}
  Object.defineProperty(Input.prototype, 'value', { set(v) { input.value = v; } });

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
    useEffect(fn) {
      if (!interval) fn();
    },
  };

  const calls = [];
  const env = {
    wp: { element: hooks },
    window: { casBunnyEditor: { root: '/wp-json/cas-video/v1/', course: 10, user: 2, nonce: 'nonce-12345678' } },
    document: { querySelector(q) { return q.includes('title') ? { value: options.title || 'Lesson One' } : input; } },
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
    clearInterval() {},
    console,
    fetch: async (url, opt) => {
      const method = (opt && opt.method) || 'GET';
      calls.push({ url, method, body: opt && opt.body ? JSON.parse(opt.body) : undefined });
      return fetchImpl(url, opt);
    },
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

  function render() {
    cursor = 0;
    tree = (options.highlight ? highlight : lesson)({ courseMode: !!options.highlight });
    return tree;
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
  function statusText() {
    const node = all(tree).find(x => x.props && x.props.role === 'status');
    return node ? node.children.filter(c => typeof c === 'string').join('') : '';
  }
  function allText() {
    return all(tree).flatMap(x => x.children || []).filter(c => typeof c === 'string').join(' ');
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
    button,
    buttonMatching,
    statusText,
    allText,
    chooseFile,
    flush,
    calls,
    input,
    tusInstances,
    watch: () => interval && interval(),
  };
}

const CTX_1 = 'a'.repeat(32);
const CTX_2 = 'b'.repeat(32);
const JOB_1 = 'c'.repeat(32);
const JOB_2 = 'd'.repeat(32);
const SIG = '9'.repeat(64);
const NOW_SEC = Math.floor(Date.now() / 1000);

(async () => {
  // 1. Source/CSS invariants: no "Keep saved video", primary & quiet link styles, asset version 1.2.2
  assert.doesNotMatch(source, /Keep saved video/i, '"Keep saved video" wording must be removed from editor.js');
  assert.match(css, /\.cas-bunny-uploader button\.cas-bunny-btn-primary\b/);
  assert.match(css, /\.cas-bunny-uploader button\.cas-bunny-btn-link\b/);
  assert.match(css, /background:transparent/);
  assert.match(includes, /wp_enqueue_script\('cas-bunny-editor',plugins_url\('assets\/editor\.js',__FILE__\),array\('cas-bunny-tus','wp-element','tutor-course-builder'\),'1\.2\.2',true\);/);
  assert.match(includes, /wp_enqueue_style\('cas-bunny-editor',plugins_url\('assets\/editor\.css',__FILE__\),array\(\),'1\.2\.2'\);/);
  assert.match(pluginHeader, /Version:\s*1\.1\.2/);

  // 2. Idle lesson: Upload video is primary, Choose existing is quiet secondary link, Resume upload is hidden
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts/' + CTX_1)) {
        return jsonReply(200, { id: CTX_1, revision: 0, lesson: 12, current: { has_video: false }, pending: null, recoverable: null });
      }
      if (url.includes('library?')) {
        return jsonReply(200, [{ id: JOB_1, title: 'Existing Film', duration: 95 }]);
      }
      if (url.endsWith('/selection')) {
        return jsonReply(200, { revision: 1 });
      }
      throw new Error('Unexpected fetch: ' + url);
    }, { initialInput: CTX_1 + ':0' });

    assert.equal(ui.button('Upload video').props.className, 'cas-bunny-btn-primary');
    assert.equal(ui.button('Choose existing').props.className, 'cas-bunny-btn-link');
    assert.equal(ui.button('Resume upload'), undefined, 'Resume upload must be hidden when idle');

    ui.watch();
    await ui.flush();
    assert.equal(ui.button('Resume upload'), undefined, 'Resume upload stays hidden when server has no pending upload');

    // Choose existing still works and stages Clear (not Cancel change, not Keep saved video) when no saved video exists
    ui.button('Choose existing').props.onClick();
    await ui.flush();
    ui.buttonMatching('Existing Film').props.onClick();
    await ui.flush();

    assert.equal(ui.statusText(), 'Ready — click Update (top right) to save this video to the lesson.');
    assert.ok(ui.button('Clear'), 'Clear button shown when staging a video on a lesson with no saved video');
    assert.equal(ui.button('Cancel change'), undefined);
    assert.equal(ui.button('Keep saved video'), undefined);

    ui.button('Clear').props.onClick();
    await ui.flush();
    assert.equal(ui.button('Clear'), undefined);
    assert.equal(ui.statusText(), 'Selection cleared. Choose a film for this lesson.');
  }

  // 3. Lesson with an existing saved video: staging a replacement shows Cancel change (not Clear, not Keep saved video)
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts/' + CTX_1)) {
        return jsonReply(200, { id: CTX_1, revision: 0, lesson: 12, current: { has_video: true, duration: 60 }, pending: null, recoverable: null });
      }
      if (url.includes('library?')) {
        return jsonReply(200, [{ id: JOB_1, title: 'Replacement Film', duration: 120 }]);
      }
      if (url.endsWith('/selection')) {
        return jsonReply(200, { revision: 1 });
      }
      throw new Error('Unexpected fetch: ' + url);
    }, { initialInput: CTX_1 + ':0' });

    ui.watch();
    await ui.flush();
    assert.equal(ui.button('Resume upload'), undefined);

    ui.button('Choose existing').props.onClick();
    await ui.flush();
    ui.buttonMatching('Replacement Film').props.onClick();
    await ui.flush();

    assert.equal(ui.statusText(), 'Ready — click Update (top right) to save this video to the lesson.');
    assert.ok(ui.button('Cancel change'), 'Cancel change shown when replacing a saved video');
    assert.equal(ui.button('Clear'), undefined);
    assert.equal(ui.button('Keep saved video'), undefined);

    ui.button('Cancel change').props.onClick();
    await ui.flush();
    assert.equal(ui.button('Cancel change'), undefined);
    assert.equal(ui.statusText(), 'Change cancelled. The saved film is unchanged.');
  }

  // 4. Course Highlights mode: quiet Choose existing, hidden Resume upload, highlights ready prompt, Clear vs Cancel change
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) {
        return jsonReply(200, { id: CTX_1, revision: 0, current: { has_video: false } });
      }
      if (url.includes('library?')) {
        return jsonReply(200, [{ id: JOB_1, title: 'Public Highlight', duration: 45 }]);
      }
      if (url.endsWith('/selection')) {
        return jsonReply(200, { revision: 1 });
      }
      throw new Error('Unexpected fetch: ' + url);
    }, { highlight: true });

    assert.equal(ui.button('Upload video').props.className, 'cas-bunny-btn-primary');
    assert.equal(ui.button('Choose existing').props.className, 'cas-bunny-btn-link');
    assert.equal(ui.button('Resume upload'), undefined);

    ui.button('Choose existing').props.onClick();
    await ui.flush();
    ui.buttonMatching('Public Highlight').props.onClick();
    await ui.flush();

    assert.equal(ui.statusText(), 'Ready — click Update (top right) to save this highlights video.');
    assert.ok(ui.button('Clear'));
    assert.equal(ui.button('Keep saved video'), undefined);
  }

  // 5. Resume upload lifecycle: hidden while idle & uploading -> shown on TUS error -> hidden after cancel
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return jsonReply(200, { id: CTX_1, revision: 0, current: { has_video: false } });
      if (url.includes('library?')) return jsonReply(200, []);
      if (url.endsWith('/uploads')) return jsonReply(200, { id: JOB_1, state: 'uploading', expires: NOW_SEC + 3600 });
      if (url.endsWith('/authorisation')) {
        return jsonReply(200, { endpoint: 'https://video.bunnycdn.com/tusupload', video: '12345678-1234-4123-8123-abcdef987654', library: '1', expires: NOW_SEC + 3600, signature: SIG });
      }
      if (url.endsWith('/cancel')) return jsonReply(200, { id: JOB_1, state: 'cancelled' });
      throw new Error('Unexpected fetch: ' + url);
    });

    assert.equal(ui.button('Resume upload'), undefined, 'hidden before upload');
    ui.chooseFile(false);
    await ui.flush();

    assert.equal(ui.tusInstances.length, 1, '0 matches started TUS upload directly');
    assert.equal(ui.button('Upload as new'), undefined, 'no Upload as new pause on 0 matches');
    assert.equal(ui.button('Cancel check'), undefined, 'Cancel check cleared once upload starts');
    assert.equal(ui.button('Resume upload'), undefined, 'hidden while transfer is actively uploading');

    // Simulate network drop
    ui.tusInstances[0].options.onError(new Error('Network down'));
    ui.render();
    assert.ok(ui.button('Resume upload'), 'Resume upload appears when transfer is interrupted');

    // Cancel clears the interrupted upload and hides Resume upload again
    ui.button('Cancel upload').props.onClick();
    await ui.flush();
    assert.equal(ui.button('Resume upload'), undefined, 'Resume upload hidden again after cancelling upload');
  }

  // 6. Reopened lesson with pending upload shows Resume upload; switching to a clean lesson hides it
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts/' + CTX_1)) {
        return jsonReply(200, { id: CTX_1, revision: 0, lesson: 12, current: { has_video: false }, pending: { id: JOB_1, state: 'uploading' }, recoverable: null });
      }
      if (url.endsWith('/contexts/' + CTX_2)) {
        return jsonReply(200, { id: CTX_2, revision: 0, lesson: 13, current: { has_video: false }, pending: null, recoverable: null });
      }
      throw new Error('Unexpected fetch: ' + url);
    }, { initialInput: CTX_1 + ':0' });

    ui.watch();
    await ui.flush();
    assert.ok(ui.button('Resume upload'), 'reopened pending uploading job shows Resume upload');
    assert.ok(ui.button('Check status'), 'reopened pending job shows Check status');

    // Switch to another lesson with no pending upload
    ui.input.value = CTX_2 + ':0';
    ui.watch();
    await ui.flush();
    assert.equal(ui.button('Resume upload'), undefined, 'clean lesson hides Resume upload');
    assert.equal(ui.button('Check status'), undefined, 'clean lesson hides Check status');
  }

  // 7. Reopened lesson with durable receipt processing hides Resume upload; localStorage pending on new lesson shows it
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts/' + CTX_1)) {
        return jsonReply(200, { id: CTX_1, revision: 0, lesson: 12, current: { has_video: false }, pending: { id: JOB_1, state: 'processing', received: NOW_SEC }, recoverable: null });
      }
      throw new Error('Unexpected fetch: ' + url);
    }, { initialInput: CTX_1 + ':0' });

    ui.watch();
    await ui.flush();
    assert.equal(ui.button('Resume upload'), undefined, 'durable received processing job does not show Resume upload');

    const storedUi = await mount(async () => {
      throw new Error('Unexpected fetch');
    }, { store: { 'cas-bunny-pending:2:10:0': JSON.stringify({ id: JOB_2, name: 'clip.mp4', size: 4096, modified: 123 }) } });
    assert.ok(storedUi.button('Resume upload'), 'unbound new lesson with stored browser transfer shows Resume upload');
  }

  console.log('PASS: simplified video panel controls, 0-match auto-start, contextual Resume upload, Clear/Cancel change, and Update hints');
})().catch(e => {
  console.error(e);
  process.exitCode = 1;
});
