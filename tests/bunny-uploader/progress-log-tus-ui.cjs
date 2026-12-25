// Offline component regression tests for live upload progress bar, debug log,
// secret redaction, TUS error surfacing, and proactive signature refresh.
// Synthetic REST/TUS responses only; no provider, WordPress, or browser access.
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('wp-content/plugins/cas-bunny-uploader/assets/editor.js', 'utf8');
const css = fs.readFileSync('wp-content/plugins/cas-bunny-uploader/assets/editor.css', 'utf8');
const includes = fs.readFileSync('wp-content/plugins/cas-bunny-uploader/includes.php', 'utf8');
const pluginHeader = fs.readFileSync('wp-content/plugins/cas-bunny-uploader/cas-bunny-uploader.php', 'utf8');

const SESSION_PROMPT = 'Your session expired or changed. Copy any unsaved changes, reload this page, and try again.';
const settle = () => new Promise(r => setImmediate(r));
const jsonReply = (status, body) => ({
  ok: status >= 200 && status < 300,
  status,
  json: async () => body,
});

function createReqSpy() {
  const headers = new Map();
  const headerCalls = [];
  return {
    headers,
    headerCalls,
    setHeader(name, value) {
      headerCalls.push([name, value]);
      headers.set(name, headers.has(name) ? headers.get(name) + ', ' + value : value);
    },
    getHeader(name) {
      return headers.get(name);
    },
  };
}

async function mount(fetchImpl, options = {}) {
  let slots = [], cursor = 0, lesson, highlight, tree, interval, timers = [];
  let copiedTexts = [], execCopyCalls = 0, fakeNow = options.now || 1766590000000;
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

  class FakeDate extends Date {
    constructor(...args) {
      super(...(args.length ? args : [fakeNow]));
    }
    static now() { return fakeNow; }
  }

  let fallbackTextarea = null;
  const docBody = {
    appendChild(el) { fallbackTextarea = el; },
    removeChild(el) { if (fallbackTextarea === el) fallbackTextarea = null; },
  };
  const doc = {
    body: docBody,
    querySelector(q) {
      if (q.includes('title')) return { value: options.title || 'Lesson A' };
      return input;
    },
    createElement(tag) {
      return {
        tag,
        value: '',
        style: {},
        attrs: {},
        setAttribute(k, v) { this.attrs[k] = v; },
        select() {},
      };
    },
    execCommand(cmd) {
      if (cmd === 'copy' && fallbackTextarea) {
        execCopyCalls++;
        copiedTexts.push(fallbackTextarea.value);
        return true;
      }
      return false;
    },
  };

  const nav = {
    userAgent: options.userAgent || 'SyntheticBrowser/1.0',
    onLine: options.onLine !== undefined ? options.onLine : true,
  };
  if (options.clipboard !== false) {
    nav.clipboard = {
      async writeText(text) {
        if (options.clipboardReject) throw new Error('clipboard denied');
        copiedTexts.push(text);
      },
    };
  }

  const calls = [];
  const env = {
    wp: { element: hooks },
    window: {
      casBunnyEditor: {
        root: '/wp-json/cas-video/v1/',
        course: options.course || 42,
        user: 7,
        nonce: options.nonce || 'wpnonce_9876543210',
      },
    },
    document: doc,
    navigator: nav,
    HTMLInputElement: Input,
    Event: class {},
    crypto: { getRandomValues(a) { a.fill(3); } },
    Uint8Array,
    Date: FakeDate,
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
          this.aborted = false;
          this.resumedFrom = null;
          tusInstances.push(this);
        }
        async findPreviousUploads() {
          return options.previousUploads || [];
        }
        resumeFromPreviousUpload(prev) {
          this.resumedFrom = prev;
        }
        start() {
          this.started = true;
        }
        async abort() {
          this.aborted = true;
        }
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
  function nodeText(node) {
    return all(node).flatMap(x => x.children || []).filter(c => typeof c === 'string').join(' ');
  }
  function button(label) {
    return all(tree).find(x => x.type === 'button' && x.children.some(c => typeof c === 'string' && c.includes(label)));
  }
  function progressbar() {
    return all(tree).find(x => x.props && x.props.role === 'progressbar');
  }
  function progressWrap() {
    return all(tree).find(x => x.props && typeof x.props.className === 'string' && x.props.className.includes('cas-bunny-progress '));
  }
  function logBox() {
    return all(tree).find(x => x.props && x.props.role === 'log');
  }
  function logLines() {
    const box = logBox();
    if (!box) return [];
    return all(box)
      .filter(x => x.props && typeof x.props.className === 'string' && x.props.className.includes('cas-bunny-log-line'))
      .map(x => x.children.filter(c => typeof c === 'string').join(''));
  }
  function alertText() {
    const node = all(tree).find(x => x.props && x.props.role === 'alert');
    return node ? node.children.filter(c => typeof c === 'string').join('') : '';
  }
  function statusText() {
    const node = all(tree).find(x => x.props && x.props.role === 'status');
    return node ? node.children.filter(c => typeof c === 'string').join('') : '';
  }
  function chooseFile(file, resume = false) {
    const f = Object.assign({ name: 'lesson-demo.mp4', size: 1331439861, lastModified: 1700000000000, type: 'video/mp4' }, file || {});
    all(tree).find(x => x.type === 'input' && x.props.type === 'file').props.onChange({
      target: { files: [f], dataset: { resume: resume ? 'yes' : '' }, value: 'x' },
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
    all: () => all(tree),
    nodeText,
    allText: () => nodeText(tree),
    button,
    progressbar,
    progressWrap,
    logBox,
    logLines,
    alertText,
    statusText,
    chooseFile,
    flush,
    calls,
    input,
    watch: () => interval && interval(),
    tusInstances,
    copiedTexts,
    get execCopyCalls() { return execCopyCalls; },
    setNow(ms) { fakeNow = ms; },
    runNextTimer() { const fn = timers.shift(); if (fn) fn(); },
  };
}

const SIG_1 = '1'.repeat(64);
const SIG_2 = '2'.repeat(64);
const API_KEY_SECRET = 'bunny-api-key-99887766-aaaa-bbbb';
const NONCE_SECRET = 'wpnonce_secret_987654';
const VIDEO_GUID = '12345678-1234-4123-8123-abcdef987654';

(async () => {
  // 1. Full upload lifecycle: progress bar stages, bytes/percentage formatting,
  //    milestone logging, Bunny processing & ready, toggle + Copy log + secret redaction.
  {
    const baseSec = 1766590000;
    let pollStep = 0;
    const ui = await mount(async (url, opt) => {
      if (url.endsWith('/contexts')) return jsonReply(200, { id: 'a'.repeat(32), revision: 0, current: { has_video: false } });
      if (url.endsWith('/uploads')) return jsonReply(200, { id: 'b'.repeat(32), state: 'uploading', expires: baseSec + 86400 });
      if (url.endsWith('/authorisation')) {
        return jsonReply(200, {
          endpoint: 'https://video.bunnycdn.com/tusupload',
          video: VIDEO_GUID,
          library: '99999',
          expires: baseSec + 7200,
          signature: SIG_1,
        });
      }
      if (url.endsWith('/received')) return jsonReply(200, { id: 'b'.repeat(32), state: 'processing', received: baseSec + 120 });
      if (url.endsWith('/uploads/' + 'b'.repeat(32))) {
        pollStep++;
        if (pollStep === 1) return jsonReply(200, { id: 'b'.repeat(32), state: 'processing', progress: 42, received: baseSec + 120 });
        return jsonReply(200, { id: 'b'.repeat(32), state: 'ready', progress: 100, duration: 194, preview: 'https://iframe.mediadelivery.net/embed/99999/' + VIDEO_GUID });
      }
      if (url.endsWith('/selection')) return jsonReply(200, { revision: 1 });
      throw new Error('Unexpected fetch: ' + url + ' ' + JSON.stringify(opt));
    }, { now: baseSec * 1000, nonce: NONCE_SECRET, course: 88, title: 'Watercolour Trees' });

    // Idle state: no progress bar, log collapsed
    assert.equal(ui.progressbar(), undefined, 'no progress bar while idle');
    assert.equal(ui.logBox(), undefined, 'upload log collapsed initially');

    // Choose 1.24 GB file -> 0-match duplicate check auto-starts upload immediately
    ui.chooseFile({ name: 'trees-lesson.mp4', size: 1331439861, type: 'video/mp4' });
    await ui.flush();
    assert.equal(ui.button('Upload as new'), undefined, '0-match duplicate check must not stop for Upload as new');

    assert.equal(ui.tusInstances.length, 1, 'TUS upload created');
    const tusInst = ui.tusInstances[0];
    assert.equal(tusInst.started, true);
    // Static headers must NOT include AuthorizationSignature/AuthorizationExpire so XHR never duplicates them
    assert.equal(tusInst.options.headers.AuthorizationSignature, undefined);
    assert.equal(tusInst.options.headers.AuthorizationExpire, undefined);
    assert.equal(tusInst.options.headers.LibraryId, '99999');
    assert.equal(tusInst.options.headers.VideoId, VIDEO_GUID);

    // Emit live TUS progress updates (including noisy sub-1% ticks to verify milestone throttling)
    for (let i = 1; i <= 51; i++) {
      tusInst.options.onProgress(Math.ceil(1331439861 * (i * 0.002)), 1331439861);
    }
    tusInst.options.onProgress(149422080, 1331439861); // 142.5 MB / 1.24 GB (11%)
    ui.render();

    const pb = ui.progressbar();
    assert.ok(pb, 'progress bar rendered during upload');
    assert.equal(pb.props['aria-valuemin'], 0);
    assert.equal(pb.props['aria-valuemax'], 100);
    assert.equal(pb.props['aria-valuenow'], 11);
    const wrapTxt = ui.nodeText(ui.progressWrap());
    assert.match(wrapTxt, /Uploading to Bunny…/);
    assert.match(wrapTxt, /142\.5 MB \/ 1\.24 GB \(11%\)/);

    // Simulate a retryable 503 via onShouldRetry
    const shouldRetry = tusInst.options.onShouldRetry({
      message: 'tus: unexpected response',
      originalResponse: { getStatus: () => 503, getBody: () => 'Service Unavailable AccessKey: ' + API_KEY_SECRET },
    }, 0, tusInst.options);
    assert.equal(shouldRetry, true, 'HTTP 503 should be retried');

    // Complete transfer -> receipt -> processing (42%) -> ready (100%)
    tusInst.options.onProgress(1331439861, 1331439861);
    tusInst.options.onSuccess();
    await ui.flush();

    const procBar = ui.progressbar();
    assert.ok(procBar);
    assert.equal(procBar.props['aria-valuenow'], 42);
    assert.match(ui.nodeText(ui.progressWrap()), /Processing in Bunny…/);
    assert.match(ui.nodeText(ui.progressWrap()), /42%/);

    // Next poll -> ready
    ui.runNextTimer();
    await ui.flush();
    const readyBar = ui.progressbar();
    assert.equal(readyBar.props['aria-valuenow'], 100);
    assert.match(ui.nodeText(ui.progressWrap()), /Ready/);

    // Expand log and verify diagnostic events & throttling & zero secret leakage
    ui.button('Show upload log').props.onClick();
    ui.render();
    const lines = ui.logLines();
    assert.ok(lines.length >= 8 && lines.length < 30, `expected concise milestone log, got ${lines.length} lines`);
    assert.ok(lines.every(l => /^\[\d{2}:\d{2}:\d{2}\] /.test(l)), 'every log line has [HH:MM:SS] timestamp');
    const joined = lines.join('\n');
    assert.match(joined, /File selected: "trees-lesson\.mp4" \(1\.24 GB, 1331439861 bytes, video\/mp4\)/);
    assert.equal(ui.calls.some(c => c.url.includes('library')), false, 'must never call /library');
    assert.match(joined, /Upload job initialized \(job bbbbbbbb/);
    assert.match(joined, /Authorisation ready \(video …ef987654, chunk 8 MB/);
    assert.match(joined, /TUS upload started \(1\.24 GB\)/);
    assert.match(joined, /Upload progress: 10%/);
    assert.match(joined, /TUS retry #1 in 0ms \(HTTP 503/);
    assert.match(joined, /TUS upload complete \(1\.24 GB\)/);
    assert.match(joined, /Server confirmed Bunny received file/);
    assert.match(joined, /Bunny status: processing \(encode 42%\)/);
    assert.match(joined, /Bunny status: ready \(duration 3:14\)/);

    // Copy log via navigator.clipboard
    ui.button('Copy log').props.onClick();
    await ui.flush();
    assert.equal(ui.copiedTexts.length, 1);
    const copied = ui.copiedTexts[0];
    assert.match(copied, /Target: lesson/);
    assert.match(copied, /Course ID: 88/);
    assert.match(copied, /File: trees-lesson\.mp4 \(1\.24 GB, 1331439861 bytes, video\/mp4\)/);
    assert.match(copied, /User-Agent: SyntheticBrowser\/1\.0/);
    assert.ok(ui.button('Copied'), 'Copy button shows Copied feedback');

    // STRICT security assertions: neither DOM log nor copied output contains secrets
    for (const text of [joined, copied, ui.allText()]) {
      assert.ok(!text.includes(SIG_1), 'AuthorizationSignature must never appear in log or copy output');
      assert.ok(!text.includes(NONCE_SECRET), 'X-WP-Nonce must never appear in log or copy output');
      assert.ok(!text.includes(API_KEY_SECRET), 'Bunny API key must never appear in log or copy output');
    }
  }

  // 2. Course Highlights mode progress bar + fallback clipboard copy when navigator.clipboard unavailable
  {
    const baseSec = 1766590000;
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return jsonReply(200, { id: 'a'.repeat(32), revision: 0, current: { has_video: false } });
      if (url.endsWith('/uploads')) return jsonReply(200, { id: 'd'.repeat(32), state: 'uploading', expires: baseSec + 86400 });
      if (url.endsWith('/authorisation')) {
        return jsonReply(200, { endpoint: 'https://video.bunnycdn.com/tusupload', video: VIDEO_GUID, library: '99999', expires: baseSec + 7200, signature: SIG_1 });
      }
      throw new Error('Unexpected fetch: ' + url);
    }, { highlight: true, clipboard: false, now: baseSec * 1000, course: 55, title: 'Course Trailer' });

    ui.chooseFile({ name: 'trailer.mp4', size: 10485760, type: 'video/mp4' });
    await ui.flush();
    assert.equal(ui.tusInstances.length, 1);
    ui.tusInstances[0].options.onProgress(5242880, 10485760);
    ui.render();

    assert.equal(ui.progressbar().props['aria-valuenow'], 50);
    assert.match(ui.nodeText(ui.progressWrap()), /5\.0 MB \/ 10\.0 MB \(50%\)/);

    ui.button('Copy log').props.onClick();
    await ui.flush();
    assert.equal(ui.execCopyCalls, 1, 'fallback textarea execCommand copy used');
    assert.match(ui.copiedTexts[0], /Target: course/);
    assert.match(ui.copiedTexts[0], /Course ID: 55/);
    assert.ok(ui.button('Copied'));
  }

  // 3. TUS onError surfacing: HTTP 401/403 signature rejection vs HTTP 502 vs network drop + auto-open log + secret scrubbing
  {
    const baseSec = 1766590000;
    const startUpload = async () => {
      const ui = await mount(async url => {
        if (url.endsWith('/contexts')) return jsonReply(200, { id: 'a'.repeat(32), revision: 0, current: { has_video: false } });
        if (url.endsWith('/uploads')) return jsonReply(200, { id: 'e'.repeat(32), state: 'uploading', expires: baseSec + 86400 });
        if (url.endsWith('/authorisation')) {
          return jsonReply(200, { endpoint: 'https://video.bunnycdn.com/tusupload', video: VIDEO_GUID, library: '99999', expires: baseSec + 7200, signature: SIG_1 });
        }
        throw new Error('Unexpected fetch: ' + url);
      }, { highlight: true, now: baseSec * 1000, nonce: NONCE_SECRET });
      ui.chooseFile({ name: 'demo.mp4', size: 20 * 1024 * 1024, type: 'video/mp4' });
      await ui.flush();
      ui.tusInstances[0].options.onProgress(10 * 1024 * 1024, 20 * 1024 * 1024);
      ui.render();
      return ui;
    };

    // 3a. TUS 401/403 -> distinct auth/signature expiry message, auto-opens log, scrubs secrets from error body
    for (const code of [401, 403]) {
      const ui = await startUpload();
      assert.equal(ui.logBox(), undefined, 'log collapsed before error');
      const leakyBody = `Unauthorized {"AuthorizationSignature":"${SIG_1}","AccessKey":"${API_KEY_SECRET}"} X-WP-Nonce: ${NONCE_SECRET} Cookie: wordpress_logged_in_abc=secretcookie123 ?token=tok999`;
      ui.tusInstances[0].options.onError({
        message: 'tus: unexpected response',
        originalResponse: { getStatus: () => code, getBody: () => leakyBody },
      });
      ui.render();

      assert.ok(ui.logBox(), `HTTP ${code} error auto-opens upload log`);
      assert.match(ui.statusText(), new RegExp(`authorisation expired or was rejected \\(HTTP ${code}\\)`, 'i'));
      assert.match(ui.alertText(), new RegExp(`Bunny rejected the upload signature \\(HTTP ${code}\\)`));
      assert.match(ui.nodeText(ui.progressWrap()), /Error/);
      const allOut = ui.allText();
      assert.match(allOut, new RegExp(`TUS error \\(HTTP ${code}\\)`));
      assert.ok(!allOut.includes(SIG_1));
      assert.ok(!allOut.includes(API_KEY_SECRET));
      assert.ok(!allOut.includes(NONCE_SECRET));
      assert.ok(!allOut.includes('secretcookie123'));
      assert.ok(!allOut.includes('tok999'));
    }

    // 3b. TUS 502 -> surfaces real HTTP 502 status & detail, preserves Resume guidance
    {
      const ui = await startUpload();
      ui.tusInstances[0].options.onError({
        message: 'tus: unexpected response',
        originalResponse: { getStatus: () => 502, getBody: () => 'Bad Gateway from Bunny edge' },
      });
      ui.render();
      assert.ok(ui.logBox(), 'HTTP 502 auto-opens upload log');
      assert.match(ui.statusText(), /Upload failed \(HTTP 502\)/);
      assert.match(ui.alertText(), /The transfer stopped \(HTTP 502: Bad Gateway from Bunny edge\)/);
      assert.match(ui.alertText(), /Resume upload/);
    }

    // 3c. Generic network drop (status 0) -> preserves Connection interrupted / Resume upload UX
    {
      const ui = await startUpload();
      ui.tusInstances[0].options.onError(new Error('Failed to fetch'));
      ui.render();
      assert.ok(ui.logBox(), 'network drop auto-opens upload log');
      assert.equal(ui.statusText(), 'Connection interrupted.');
      assert.equal(ui.alertText(), 'The transfer stopped. Choose the same file with Resume upload, or check status. The saved video is unchanged.');
      assert.match(ui.nodeText(ui.progressWrap()), /Interrupted/);
      assert.equal(ui.progressbar().props['aria-valuenow'], 50, 'preserves achieved percent on interruption');
    }
  }

  // 4. Proactive TUS signature refresh via onBeforeRequest
  {
    const baseSec = 1766590000;
    let authCalls = 0;
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return jsonReply(200, { id: 'a'.repeat(32), revision: 0, current: { has_video: false } });
      if (url.endsWith('/uploads')) return jsonReply(200, { id: 'f'.repeat(32), state: 'uploading', expires: baseSec + 86400 });
      if (url.endsWith('/authorisation')) {
        authCalls++;
        if (authCalls === 1) {
          return jsonReply(200, { endpoint: 'https://video.bunnycdn.com/tusupload', video: VIDEO_GUID, library: '99999', expires: baseSec + 7200, signature: SIG_1 });
        }
        return jsonReply(200, { endpoint: 'https://video.bunnycdn.com/tusupload', video: VIDEO_GUID, library: '99999', expires: baseSec + 13600, signature: SIG_2 });
      }
      throw new Error('Unexpected fetch: ' + url);
    }, { highlight: true, now: baseSec * 1000, nonce: NONCE_SECRET });

    ui.chooseFile({ name: 'long-course.mp4', size: 2 * 1024 * 1024 * 1024, type: 'video/mp4' });
    await ui.flush();
    const tusInst = ui.tusInstances[0];
    assert.equal(authCalls, 1);

    // Chunk 1 at t+60s (119m left > 15m buffer): uses SIG_1 without calling /authorisation
    ui.setNow((baseSec + 60) * 1000);
    const req1 = createReqSpy();
    await tusInst.options.onBeforeRequest(req1);
    assert.equal(authCalls, 1, 'no refresh needed when > 15m remaining');
    assert.equal(req1.getHeader('AuthorizationSignature'), SIG_1);
    assert.equal(req1.getHeader('AuthorizationExpire'), String(baseSec + 7200));

    // Chunk 2 at t+6400s (~13m20s left < 15m buffer): triggers proactive refresh to SIG_2
    ui.setNow((baseSec + 6400) * 1000);
    const req2 = createReqSpy();
    await tusInst.options.onBeforeRequest(req2);
    ui.render();
    assert.equal(authCalls, 2, 'proactive refresh calls /authorisation when < 15m remaining');
    assert.equal(req2.getHeader('AuthorizationSignature'), SIG_2, 'outgoing TUS request gets refreshed signature');
    assert.equal(req2.getHeader('AuthorizationExpire'), String(baseSec + 13600), 'outgoing TUS request gets refreshed expiry');
    assert.equal(req2.headerCalls.filter(([k]) => k === 'AuthorizationSignature').length, 1, 'AuthorizationSignature header set exactly once');

    // Verify log mentions refresh without exposing either signature
    ui.button('Show upload log').props.onClick();
    ui.render();
    const logText = ui.logLines().join('\n');
    assert.match(logText, /Refreshed Bunny upload signature/);
    assert.ok(!logText.includes(SIG_1));
    assert.ok(!logText.includes(SIG_2));
  }

  // 5. Proactive signature refresh hitting WP session expiry (403 rest_cookie_invalid_nonce)
  {
    const baseSec = 1766590000;
    let authCalls = 0;
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return jsonReply(200, { id: 'a'.repeat(32), revision: 0, current: { has_video: false } });
      if (url.endsWith('/uploads')) return jsonReply(200, { id: '9'.repeat(32), state: 'uploading', expires: baseSec + 86400 });
      if (url.endsWith('/authorisation')) {
        authCalls++;
        if (authCalls === 1) {
          return jsonReply(200, { endpoint: 'https://video.bunnycdn.com/tusupload', video: VIDEO_GUID, library: '99999', expires: baseSec + 600, signature: SIG_1 });
        }
        return jsonReply(403, { code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed', data: { status: 403 } });
      }
      throw new Error('Unexpected fetch: ' + url);
    }, { highlight: true, now: baseSec * 1000, nonce: NONCE_SECRET });

    ui.chooseFile({ name: 'session-test.mp4', size: 500 * 1024 * 1024, type: 'video/mp4' });
    await ui.flush();
    const tusInst = ui.tusInstances[0];
    const req = createReqSpy();

    let caught = null;
    try {
      await tusInst.options.onBeforeRequest(req);
    } catch (e) {
      caught = e;
    }
    ui.render();

    assert.ok(caught, 'onBeforeRequest rejects on session expiry to stop outgoing TUS request');
    assert.equal(req.getHeader('AuthorizationSignature'), undefined, 'aborted request does not apply stale signature');
    assert.equal(tusInst.aborted, true, 'TUS upload aborted cleanly on session expiry');
    assert.equal(tusInst.options.onShouldRetry({ causingError: caught }, 0, tusInst.options), false, 'session expiry must not be retried by TUS');
    assert.equal(ui.alertText(), SESSION_PROMPT);
    assert.ok(ui.logBox(), 'log auto-opened on session expiry during refresh');
    assert.doesNotMatch(ui.allText(), /Cookie check failed/i);
    assert.match(ui.logLines().join('\n'), /HTTP 403 \(rest_cookie_invalid_nonce\)/);
  }

  // 6. Ring buffer cap (150 lines max)
  {
    const baseSec = 1766590000;
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return jsonReply(200, { id: 'a'.repeat(32), revision: 0, current: { has_video: false } });
      if (url.endsWith('/uploads')) return jsonReply(200, { id: '8'.repeat(32), state: 'uploading', expires: baseSec + 86400 });
      if (url.endsWith('/authorisation')) {
        return jsonReply(200, { endpoint: 'https://video.bunnycdn.com/tusupload', video: VIDEO_GUID, library: '99999', expires: baseSec + 7200, signature: SIG_1 });
      }
      throw new Error('Unexpected fetch: ' + url);
    }, { highlight: true, now: baseSec * 1000 });

    ui.chooseFile({ name: 'many-retries.mp4', size: 100 * 1024 * 1024, type: 'video/mp4' });
    await ui.flush();
    const tusInst = ui.tusInstances[0];
    for (let i = 0; i < 180; i++) {
      tusInst.options.onShouldRetry({
        message: 'retry-' + i,
        originalResponse: { getStatus: () => 503, getBody: () => 'busy-' + i },
      }, 0, tusInst.options);
    }
    ui.render();
    ui.button('Show upload log').props.onClick();
    ui.render();
    const lines = ui.logLines();
    assert.equal(lines.length, 150, 'log ring buffer capped at 150 entries');
    assert.match(lines[lines.length - 1], /busy-179/, 'ring buffer retains newest entries');
  }

  // 7. Asset cache-busting versions & CSS classes
  {
    assert.match(includes, /wp_enqueue_script\('cas-bunny-editor',plugins_url\('assets\/editor\.js',__FILE__\),array\('cas-bunny-tus','wp-element','tutor-course-builder'\),'1\.3\.2',true\);/);
    assert.match(includes, /wp_enqueue_style\('cas-bunny-editor',plugins_url\('assets\/editor\.css',__FILE__\),array\(\),'1\.3\.2'\);/);
    assert.match(pluginHeader, /Version:\s*1\.1\.2/);
    assert.match(css, /\.cas-bunny-progress\b/);
    assert.match(css, /\.cas-bunny-log-entries\b/);
  }

  // 8. U3: Pre-flight validation rejects 0-byte files & non-video MIME/extensions without calling /uploads
  {
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return jsonReply(200, { id: 'a'.repeat(32), revision: 0, current: { has_video: false } });
      if (url.endsWith('/uploads')) return jsonReply(200, { id: '1'.repeat(32), state: 'uploading', expires: 1766650000 });
      if (url.endsWith('/authorisation')) return jsonReply(200, { endpoint: 'https://video.bunnycdn.com/tusupload', video: VIDEO_GUID, library: '99999', now: 1766590000, expires: 1766597200, signature: SIG_1 });
      throw new Error('Unexpected fetch: ' + url);
    });

    // 0-byte video rejected before any API call
    ui.chooseFile({ name: 'empty.mp4', size: 0, type: 'video/mp4' });
    await ui.flush();
    assert.equal(ui.calls.length, 0, 'U3: 0-byte file must not call /contexts or /uploads');
    assert.match(ui.alertText(), /empty \(0 bytes\)/i);

    // Non-video MIME rejected before any API call
    ui.chooseFile({ name: 'photo.png', size: 5000, type: 'image/png' });
    await ui.flush();
    assert.equal(ui.calls.length, 0, 'U3: image/png file must not call /contexts or /uploads');
    assert.match(ui.alertText(), /not appear to be a supported video file/i);

    // Empty MIME with non-video extension rejected
    ui.chooseFile({ name: 'notes.pdf', size: 5000, type: '' });
    await ui.flush();
    assert.equal(ui.calls.length, 0, 'U3: .pdf with empty MIME must be rejected');
    assert.match(ui.alertText(), /not appear to be a supported video file/i);

    // Empty MIME with valid video extension (.mov) accepted!
    ui.chooseFile({ name: 'studio-clip.mov', size: 10240, type: '' });
    await ui.flush();
    assert.equal(ui.tusInstances.length, 1, 'U3: .mov with empty browser MIME should proceed to upload');
  }

  // 9. U4: Context switch aborts active upload and clears error, recoverable, and received
  {
    const CTX_A = '1'.repeat(32);
    const CTX_B = '2'.repeat(32);
    const ui = await mount(async url => {
      if (url.endsWith('/contexts/' + CTX_A)) {
        return jsonReply(200, { id: CTX_A, revision: 0, lesson: 10, current: { has_video: false }, pending: null, recoverable: { id: '3'.repeat(32), state: 'ready', duration: 30 } });
      }
      if (url.endsWith('/uploads')) return jsonReply(200, { id: '4'.repeat(32), state: 'uploading', expires: 1766650000 });
      if (url.endsWith('/authorisation')) return jsonReply(200, { endpoint: 'https://video.bunnycdn.com/tusupload', video: VIDEO_GUID, library: '99999', now: 1766590000, expires: 1766597200, signature: SIG_1 });
      if (url.endsWith('/contexts/' + CTX_B)) {
        return jsonReply(200, { id: CTX_B, revision: 0, lesson: 11, current: { has_video: false }, pending: null, recoverable: null });
      }
      throw new Error('Unexpected fetch: ' + url);
    }, { initialInput: CTX_A + ':0' });

    ui.watch();
    await ui.flush();
    assert.ok(ui.button('Use this upload'), 'Context A shows recoverable');

    // Start upload on Context A, then trigger a non-video error banner
    ui.chooseFile({ name: 'ok.mp4', size: 4096, type: 'video/mp4' });
    await ui.flush();
    assert.equal(ui.tusInstances.length, 1);
    const uploadA = ui.tusInstances[0];
    assert.equal(uploadA.aborted, false);

    // Simulate an error on Context A before switching to Context B
    uploadA.options.onError(new Error('Network drop'));
    ui.render();
    assert.ok(ui.alertText().length > 0, 'Error banner present on Context A');

    // Switch context ID to Context B without unmounting
    ui.input.value = CTX_B + ':0';
    ui.watch();
    ui.render();
    assert.equal(uploadA.aborted, true, 'U4: Context switch must abort active upload');
    assert.equal(ui.alertText(), '', 'U4: Context switch must clear stale error immediately');
    assert.equal(ui.button('Use this upload'), undefined, 'U4: Context switch must clear stale recoverable immediately');
    await ui.flush();
    assert.equal(ui.alertText(), '', 'U4: Error remains cleared after Context B loads');
  }

  // 10. U5: Stale closure in onSuccess when error banner was previously shown + receipt fails -> Check status must NOT stay disabled!
  {
    const baseSec = 1766590000;
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return jsonReply(200, { id: 'a'.repeat(32), revision: 0, lesson: 20, current: { has_video: false } });
      if (url.endsWith('/uploads')) return jsonReply(200, { id: '5'.repeat(32), state: 'uploading', expires: baseSec + 86400 });
      if (url.endsWith('/authorisation')) return jsonReply(200, { endpoint: 'https://video.bunnycdn.com/tusupload', video: VIDEO_GUID, library: '99999', now: baseSec, expires: baseSec + 7200, signature: SIG_1 });
      if (url.endsWith('/received')) return jsonReply(503, { message: 'Temporary receipt hiccup' });
      if (url.endsWith('/uploads/' + '5'.repeat(32))) return jsonReply(200, { id: '5'.repeat(32), state: 'processing', progress: 25, received: 0 });
      throw new Error('Unexpected fetch: ' + url);
    }, { now: baseSec * 1000 });

    // Trigger an error BEFORE starting upload so s.error is truthy inside start()'s closure!
    ui.chooseFile({ name: 'bad.txt', size: 100, type: 'text/plain' });
    await ui.flush();
    assert.ok(ui.alertText().length > 0, 'Error banner present prior to upload start');

    // Start valid upload -> onSuccess -> /received fails -> poll returns processing
    ui.chooseFile({ name: 'good.mp4', size: 4096, type: 'video/mp4' });
    await ui.flush();
    ui.tusInstances[0].options.onSuccess();
    await ui.flush();

    const checkBtn = ui.button('Check status');
    assert.ok(checkBtn, 'Check status button present');
    assert.equal(checkBtn.props.disabled, false, 'U5: Check status must NOT be stuck disabled after receipt failure with prior error closure');
  }

  // 11. U6: Clock-skew immunity (using auth.now) & 1x TUS 401/403 retry with forced signature refresh
  {
    const serverBase = 1766590000;
    // Client clock is 2 HOURS BEHIND the server!
    const skewedClientBase = serverBase - 7200;
    let authCalls = 0;
    const ui = await mount(async url => {
      if (url.endsWith('/contexts')) return jsonReply(200, { id: 'a'.repeat(32), revision: 0, current: { has_video: false } });
      if (url.endsWith('/uploads')) return jsonReply(200, { id: '6'.repeat(32), state: 'uploading', expires: serverBase + 86400 });
      if (url.endsWith('/authorisation')) {
        authCalls++;
        if (authCalls === 1) {
          return jsonReply(200, { endpoint: 'https://video.bunnycdn.com/tusupload', video: VIDEO_GUID, library: '99999', now: serverBase, expires: serverBase + 7200, signature: SIG_1 });
        }
        return jsonReply(200, { endpoint: 'https://video.bunnycdn.com/tusupload', video: VIDEO_GUID, library: '99999', now: serverBase + 6400, expires: serverBase + 13600, signature: SIG_2 });
      }
      throw new Error('Unexpected fetch: ' + url);
    }, { highlight: true, now: skewedClientBase * 1000 });

    ui.chooseFile({ name: 'skew-test.mp4', size: 100 * 1024 * 1024, type: 'video/mp4' });
    await ui.flush();
    const tusInst = ui.tusInstances[0];
    assert.equal(authCalls, 1);

    // Advance real time by 6400s (server has 800s left < 15m, even though client clock is still behind serverBase!)
    ui.setNow((skewedClientBase + 6400) * 1000);
    const req1 = createReqSpy();
    await tusInst.options.onBeforeRequest(req1);
    assert.equal(authCalls, 2, 'U6: Clock-offset refresh triggers on time even when client clock is 2h behind server');
    assert.equal(req1.getHeader('AuthorizationSignature'), SIG_2);

    // Simulate laptop sleep: Bunny returns HTTP 401 on wake -> 1st retry allowed & forces signature refresh!
    const retry1 = tusInst.options.onShouldRetry({
      message: 'tus: unexpected response',
      originalResponse: { getStatus: () => 401, getBody: () => 'Expired signature' },
    }, 0, tusInst.options);
    assert.equal(retry1, true, 'U6: First 401 after sleep must be retried once');

    // On retry, onBeforeRequest forces /authorisation refresh even if remaining > 15m
    const reqRetry = createReqSpy();
    await tusInst.options.onBeforeRequest(reqRetry);
    assert.equal(authCalls, 3, 'U6: Forced signature refresh invoked before retrying 401');

    // Second consecutive 403 on the same chunk must NOT retry again!
    const retry2 = tusInst.options.onShouldRetry({
      message: 'tus: unexpected response',
      originalResponse: { getStatus: () => 403, getBody: () => 'Still forbidden' },
    }, 1, tusInst.options);
    assert.equal(retry2, false, 'U6: Consecutive 401/403 must NOT retry more than once');
  }

  console.log('PASS: live progress bar, upload log, secret redaction, TUS error surfacing, proactive signature refresh, and U3/U4/U5/U6 hardening checks');
})().catch(e => {
  console.error(e);
  process.exitCode = 1;
});
