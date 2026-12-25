// Offline component test verifying direct upload-only workflow:
// no Choose existing picker, no duplicate-title check pause, immediate upload start
// for both Lessons and Course Highlights, plus resume and queued-poll race safety.
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('wp-content/plugins/cas-bunny-uploader/assets/editor.js', 'utf8');
const settle = () => new Promise(r => setImmediate(r));

async function scenario(options = {}) {
  let slots = [], cursor = 0, lesson, highlight, tree, creates = 0, selections = 0, resolveStatus, interval, timers = [];
  const input = { value: '', dispatchEvent() {} };
  const file = { name: 'different.mp4', size: 100, lastModified: 1, type: 'video/mp4' };
  const store = new Map(Object.entries(options.store || {}));
  class Input {}
  Object.defineProperty(Input.prototype, 'value', { set(v) { input.value = v; } });
  const hooks = {
    createElement(type, props, ...children) { return { type, props: props || {}, children: children.flat() }; },
    useRef(v) { const i = cursor++; return slots[i] || (slots[i] = { current: v }); },
    useState(v) { const i = cursor++; if (!(i in slots)) slots[i] = v; return [slots[i], next => { slots[i] = typeof next === 'function' ? next(slots[i]) : next; }]; },
    useEffect(fn) { if (!interval) fn(); },
  };
  const calls = [];
  const env = {
    wp: { element: hooks },
    window: { casBunnyEditor: { root: '/', course: 1, user: 1, nonce: 'x' } },
    document: { querySelector(q) { return q.includes('title') ? { value: options.title !== undefined ? options.title : 'Lesson A' } : input; } },
    HTMLInputElement: Input,
    Event: class {},
    crypto: { getRandomValues(a) { a.fill(1); } },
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
      calls.push({ url, body: opt && opt.body && JSON.parse(opt.body) });
      if (url.includes('library')) throw new Error('Choose existing /library must never be requested');
      if (url.endsWith('/contexts/' + 'a'.repeat(32))) {
        return {
          ok: true,
          json: async () => ({
            revision: 0,
            current: { has_video: true },
            pending: options.pending ? { id: 'b'.repeat(32), state: 'processing' } : null,
            recoverable: options.recoverable ? { id: 'c'.repeat(32), state: 'ready', duration: 20 } : null,
          }),
        };
      }
      if (url.endsWith('/contexts')) return { ok: true, json: async () => ({ id: 'a'.repeat(32), revision: 0, current: { has_video: true } }) };
      if (url.endsWith('/selection')) { selections++; return { ok: true, json: async () => ({ revision: 1 }) }; }
      if (url.endsWith('/uploads')) { creates++; return { ok: true, json: async () => ({ id: 'b'.repeat(32), state: 'uploading', expires: Math.floor(Date.now() / 1000) + 3600 }) }; }
      if (url.endsWith('/authorisation')) return { ok: true, json: async () => ({ endpoint: '/tus', video: '12345678-1234-4123-8123-abcdef987654', library: '1', expires: Math.floor(Date.now() / 1000) + 3600, signature: '1'.repeat(64) }) };
      if (url.includes('/uploads/')) {
        if (options.delayStatus) return new Promise(r => { resolveStatus = r; });
        return { ok: true, json: async () => ({ id: 'b'.repeat(32), state: 'failed' }) };
      }
      throw new Error('unexpected ' + url);
    },
    tus: {
      Upload: class {
        async findPreviousUploads() { return []; }
        resumeFromPreviousUpload() {}
        start() {}
        async abort() {}
      },
    },
    Tutor: {
      CourseBuilder: {
        Curriculum: { Lesson: { registerField() {}, registerContent(_slot, o) { lesson = o.component.type; } } },
        Basic: { registerField() {}, registerContent(_slot, o) { highlight = o.component.type; } },
      },
    },
  };
  env.window.Tutor = env.Tutor;
  vm.runInNewContext(source, env);

  function render() { cursor = 0; tree = (options.highlight ? highlight : lesson)({ courseMode: !!options.highlight }); return tree; }
  function all(node) { if (Array.isArray(node)) return node.flatMap(all); if (!node || typeof node !== 'object') return []; return [node, ...(node.children || []).flatMap(all)]; }
  function button(text) { return all(tree).find(x => x.type === 'button' && x.children.some(c => typeof c === 'string' && c.includes(text))); }
  function text() { return all(tree).flatMap(x => x.children || []).filter(c => typeof c === 'string').join(' '); }
  function choose(resume = false) { all(tree).find(x => x.type === 'input' && x.props.type === 'file').props.onChange({ target: { files: [file], dataset: { resume: resume ? 'yes' : '' }, value: 'x' } }); }
  async function tick() { for (let i = 0; i < 6; i++) await settle(); render(); }

  render();
  if (options.pending || options.recoverable) {
    input.value = 'a'.repeat(32) + ':0';
    interval();
    await tick();
    if (options.pending && button('Check status')) button('Check status').props.onClick();
  }
  if (options.highlight) {
    const checkbox = all(tree).find(x => x.type === 'input' && x.props.type === 'checkbox');
    checkbox.props.onChange({ target: { checked: true } });
    render();
  }
  if (!options.noChoose) choose(!!options.resume);
  await tick();

  return {
    render,
    button,
    text,
    tick,
    calls,
    input,
    resolveStatus: () => resolveStatus && resolveStatus({ ok: true, json: async () => ({ id: 'b'.repeat(32), state: 'ready' }) }),
    get creates() { return creates; },
    get selections() { return selections; },
  };
}

(async () => {
  // 1. Lesson file pick starts upload immediately with zero /library calls and no duplicate prompt
  const a = await scenario();
  assert.equal(a.creates, 1, 'Lesson upload starts immediately');
  assert.equal(a.button('Choose existing'), undefined);
  assert.equal(a.button('Upload as new'), undefined);
  assert.equal(a.button('Use existing'), undefined);
  assert.equal(a.calls.some(x => x.url.includes('library')), false);

  // 2. Missing lesson title blocks upload cleanly without creating a job
  const noTitle = await scenario({ title: '' });
  assert.equal(noTitle.creates, 0);
  assert.match(noTitle.text(), /Enter a lesson name first/);

  // 3. Resume upload hits /uploads/<id> directly with zero /library calls and zero new jobs
  const stored = JSON.stringify({ id: 'b'.repeat(32), name: 'different.mp4', size: 100, modified: 1 });
  const k = await scenario({ resume: true, store: { 'cas-bunny-pending:1:1:0': stored } });
  assert(k.calls.some(x => x.url.endsWith('/uploads/' + 'b'.repeat(32))));
  assert(!k.calls.some(x => x.url.includes('library')));
  assert.equal(k.creates, 0);

  // 4. Course Highlights upload starts immediately with zero /library calls
  const l = await scenario({ highlight: true });
  assert(!l.calls.some(x => x.url.includes('library')));
  assert.equal(l.creates, 1);

  // 5. A queued status response must not overwrite a deliberate Remove choice
  const m = await scenario({ pending: true, delayStatus: true, noChoose: true });
  m.button('Remove from lesson').props.onClick();
  await m.tick();
  assert.equal(m.selections, 1);
  m.resolveStatus();
  await m.tick();
  assert.equal(m.selections, 1, 'queued status must not select again after deliberate removal');

  console.log('PASS: direct upload-only checks (no Choose existing, immediate start, resume, highlights, poll race safety)');
})().catch(e => {
  console.error(e);
  process.exitCode = 1;
});
