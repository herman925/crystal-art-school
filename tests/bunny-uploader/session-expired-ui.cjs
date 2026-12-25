// Offline component regression tests for expired session/nonce handling in editor.js.
// Synthetic REST responses only; no provider, WordPress, or browser access.
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('wp-content/plugins/cas-bunny-uploader/assets/editor.js', 'utf8');
const SESSION_PROMPT = 'Your session expired or changed. Copy any unsaved changes, reload this page, and try again.';

const settle = () => new Promise(r => setImmediate(r));
const jsonReply = (status, body) => ({
  ok: status >= 200 && status < 300,
  status,
  json: async () => body,
});
const nonJsonReply = (status, html = '<html><body>Forbidden</body></html>') => ({
  ok: status >= 200 && status < 300,
  status,
  json: async () => {
    JSON.parse(html);
  },
});

async function mount(fetchImpl, options = {}) {
  let slots = [], cursor = 0, lesson, highlight, tree, interval, timers = [], tusStarts = 0;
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
    window: { casBunnyEditor: { root: '/wp-json/cas-video/v1/', course: 1, user: 1, nonce: 'stale-nonce' } },
    document: { querySelector(q) { return q.includes('title') ? { value: 'Lesson A' } : input; } },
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
      const method = (opt && opt.method) || 'GET';
      calls.push({ url, method, body: opt && opt.body ? JSON.parse(opt.body) : undefined });
      return fetchImpl(url, opt);
    },
    tus: {
      Upload: class {
        async findPreviousUploads() { return []; }
        resumeFromPreviousUpload() {}
        start() { tusStarts++; }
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
    return all(tree).find(x => x.type === 'button' && x.children.some(c => typeof c === 'string' && c.includes(label)));
  }
  function alertText() {
    const node = all(tree).find(x => x.props && x.props.role === 'alert');
    return node ? node.children.filter(c => typeof c === 'string').join('') : '';
  }
  function statusText() {
    const node = all(tree).find(x => x.props && x.props.role === 'status');
    return node ? node.children.filter(c => typeof c === 'string').join('') : '';
  }
  function allText() {
    return all(tree).flatMap(x => x.children || []).filter(c => typeof c === 'string').join(' ');
  }
  function chooseFile(resume = false) {
    const file = { name: 'clip.mp4', size: 100, lastModified: 1, type: 'video/mp4' };
    all(tree).find(x => x.type === 'input' && x.props.type === 'file').props.onChange({
      target: { files: [file], dataset: { resume: resume ? 'yes' : '' }, value: 'x' },
    });
  }
  async function flush() {
    for (let i = 0; i < 6; i++) await settle();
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
    alertText,
    statusText,
    allText,
    chooseFile,
    flush,
    calls,
    input,
    watch: () => interval && interval(),
    get timers() { return timers.length; },
    get tusStarts() { return tusStarts; },
  };
}

const nonce403 = () => jsonReply(403, {
  code: 'rest_cookie_invalid_nonce',
  message: 'Cookie check failed',
  data: { status: 403 },
});
const forbidden403 = () => jsonReply(403, {
  code: 'cas_video_forbidden',
  message: 'Sign in with an authorised content account.',
  data: { status: 403 },
});
const ctxOk = () => jsonReply(200, { id: 'a'.repeat(32), revision: 0, current: { has_video: true } });

(async () => {
  // 1a. Lesson direct upload receiving HTTP 403 rest_cookie_invalid_nonce on /contexts
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return nonce403();
      throw Error('unexpected ' + url);
    });
    ui.chooseFile(false);
    await ui.flush();
    assert.equal(ui.alertText(), SESSION_PROMPT);
    assert.doesNotMatch(ui.allText(), /Cookie check failed/i);
    assert.equal(ui.tusStarts, 0);
  }

  // 1b. Lesson direct upload receiving HTTP 403 rest_cookie_invalid_nonce on /uploads
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return ctxOk();
      if (url.endsWith('/uploads')) return nonce403();
      throw Error('unexpected ' + url);
    });
    ui.chooseFile(false);
    await ui.flush();
    assert.equal(ui.alertText(), SESSION_PROMPT);
    assert.doesNotMatch(ui.allText(), /Cookie check failed/i);
    assert.equal(ui.tusStarts, 0);
  }

  // 2a. Lesson direct upload receiving HTTP 403 cas_video_forbidden on /uploads
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return ctxOk();
      if (url.endsWith('/uploads')) return forbidden403();
      throw Error('unexpected ' + url);
    });
    ui.chooseFile(false);
    await ui.flush();
    assert.equal(ui.alertText(), SESSION_PROMPT);
    assert.equal(ui.tusStarts, 0);
  }

  // 2b. Lesson direct upload receiving HTTP 401 unauthorized on /uploads
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return ctxOk();
      if (url.endsWith('/uploads')) return jsonReply(401, { code: 'rest_not_logged_in', message: 'Not logged in.' });
      throw Error('unexpected ' + url);
    });
    ui.chooseFile(false);
    await ui.flush();
    assert.equal(ui.alertText(), SESSION_PROMPT);
    assert.equal(ui.tusStarts, 0);
  }

  // 3. Course Highlights direct upload receiving HTTP 403 rest_cookie_invalid_nonce
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return ctxOk();
      if (url.endsWith('/uploads')) return nonce403();
      throw Error('unexpected ' + url);
    }, { highlight: true });
    ui.chooseFile(false);
    await ui.flush();
    assert.equal(ui.alertText(), SESSION_PROMPT);
    assert.doesNotMatch(ui.allText(), /Cookie check failed/i);
    assert.equal(ui.tusStarts, 0);
  }

  // 4. poll() (Check status) receiving HTTP 403 rest_cookie_invalid_nonce
  {
    const ctxId = 'a'.repeat(32);
    const jobId = 'b'.repeat(32);
    const ui = await mount(async url => {
      if (url.endsWith('/contexts/' + ctxId)) {
        return jsonReply(200, { revision: 0, current: { has_video: false }, pending: { id: jobId, state: 'processing' } });
      }
      if (url.endsWith('/uploads/' + jobId)) return nonce403();
      throw Error('unexpected ' + url);
    }, { initialInput: ctxId + ':0' });
    ui.watch();
    await ui.flush();
    ui.button('Check status').props.onClick();
    await ui.flush();
    assert.equal(ui.alertText(), SESSION_PROMPT);
    assert.doesNotMatch(ui.allText(), /Cookie check failed/i);
    assert.doesNotMatch(ui.statusText(), /Status could not be confirmed/i);
    assert.equal(ui.timers, 0, 'expired session must not schedule further polling');
  }

  // 5. select() (Use this upload recovery & Remove from lesson) receiving 403
  {
    const ctxId = 'a'.repeat(32);
    const jobId = 'c'.repeat(32);
    const ui = await mount(async url => {
      if (url.endsWith('/contexts/' + ctxId)) {
        return jsonReply(200, { revision: 0, current: { has_video: true }, pending: null, recoverable: { id: jobId, state: 'ready', duration: 30 } });
      }
      if (url.endsWith('/selection')) return nonce403();
      throw Error('unexpected ' + url);
    }, { initialInput: ctxId + ':0' });
    ui.watch();
    await ui.flush();
    ui.button('Use this upload').props.onClick();
    await ui.flush();
    assert.equal(ui.alertText(), SESSION_PROMPT);

    ui.button('Remove from lesson').props.onClick();
    await ui.flush();
    assert.equal(ui.alertText(), SESSION_PROMPT);
  }

  // 6. cancel() receiving HTTP 403 rest_cookie_invalid_nonce
  {
    const ctxId = 'a'.repeat(32);
    const jobId = 'b'.repeat(32);
    const ui = await mount(async url => {
      if (url.endsWith('/contexts/' + ctxId)) {
        return jsonReply(200, { revision: 0, current: { has_video: false }, pending: { id: jobId, state: 'processing' } });
      }
      if (url.endsWith('/uploads/' + jobId + '/cancel')) return nonce403();
      throw Error('unexpected ' + url);
    }, { initialInput: ctxId + ':0' });
    ui.watch();
    await ui.flush();
    ui.button('Cancel upload').props.onClick();
    await ui.flush();
    assert.equal(ui.alertText(), SESSION_PROMPT);
    assert.doesNotMatch(ui.allText(), /Cookie check failed/i);
  }

  // 7. initial watcher GET contexts/<id> receiving HTTP 403 rest_cookie_invalid_nonce
  {
    const ctxId = 'a'.repeat(32);
    const ui = await mount(async url => {
      if (url.endsWith('/contexts/' + ctxId)) return nonce403();
      throw Error('unexpected ' + url);
    }, { initialInput: ctxId + ':0' });
    ui.watch();
    await ui.flush();
    assert.equal(ui.alertText(), SESSION_PROMPT);
    assert.doesNotMatch(ui.allText(), /Cookie check failed/i);
  }

  // 8a. Non-JSON HTTP 403 on /uploads -> no SyntaxError, shows session prompt
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return ctxOk();
      if (url.endsWith('/uploads')) return nonJsonReply(403, '<!doctype html><title>403 Forbidden</title>');
      throw Error('unexpected ' + url);
    });
    ui.chooseFile(false);
    await ui.flush();
    assert.equal(ui.alertText(), SESSION_PROMPT);
    assert.doesNotMatch(ui.allText(), /Unexpected token|SyntaxError|JSON/i);
  }

  // 8b. Non-JSON HTTP 500 on /uploads -> clean fallback error, no SyntaxError
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return ctxOk();
      if (url.endsWith('/uploads')) return nonJsonReply(500, '<html><body>500 Internal Server Error</body></html>');
      throw Error('unexpected ' + url);
    });
    ui.chooseFile(false);
    await ui.flush();
    assert.equal(ui.alertText(), 'The video operation could not be verified.');
    assert.doesNotMatch(ui.allText(), /Unexpected token|SyntaxError|JSON/i);
  }

  // 9. Asset cache-busting version in includes.php bumped to 1.3.0 while plugin header remains 1.1.2
  {
    const includes = fs.readFileSync('wp-content/plugins/cas-bunny-uploader/includes.php', 'utf8');
    const pluginHeader = fs.readFileSync('wp-content/plugins/cas-bunny-uploader/cas-bunny-uploader.php', 'utf8');
    const m = includes.match(/wp_enqueue_script\('cas-bunny-editor',plugins_url\('assets\/editor\.js',__FILE__\),array\('cas-bunny-tus','wp-element','tutor-course-builder'\),'(\d+\.\d+\.\d+)',true\);/);
    assert.ok(m, 'cas-bunny-editor script enqueue must declare a semver cache-bust version');
    assert.equal(m[1], '1.3.0');
    assert.match(pluginHeader, /Version:\s*1\.1\.2/);
  }

  console.log('PASS: expired session/nonce UI regression checks (403/401, non-JSON, all upload-only api paths, cache-bust 1.3.0)');
})().catch(e => {
  console.error(e);
  process.exitCode = 1;
});
