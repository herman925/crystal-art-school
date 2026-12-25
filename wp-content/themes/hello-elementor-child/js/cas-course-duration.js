/* Tutor mounts Curriculum dynamically and persists lesson, topic and ordering changes over AJAX. */
(() => {
  'use strict';
  const SESSION_EXPIRED = 'Your session or security check expired. Copy any unsaved changes, reload this page, and try again.';
  const root = document.getElementById('tutor-course-builder');
  if (!root) return;
  const config = window.casCourseDuration;
  const endpoint = new URL(config.url);
  const panel = document.createElement('div');
  panel.className = 'cas-course-durations';
  let timer, request, lastMarkup;

  function applySaleVersion(version) {
    if (typeof version !== 'string' || !version) return;
    if (window.casBuilderSale && typeof window.casBuilderSale.value === 'string') {
      try {
        const parsed = JSON.parse(window.casBuilderSale.value);
        if (parsed && typeof parsed === 'object') {
          parsed.version = version;
          window.casBuilderSale.value = JSON.stringify(parsed);
        }
      } catch (_) {}
    }
    const input = document.querySelector('input[name="_cas_builder_sale"]');
    if (!input) return;
    try {
      const state = JSON.parse(input.value);
      if (!state || typeof state !== 'object') return;
      const prefix = Number(state.amount) === 0 ? 'input:' : '';
      state.version = prefix + version;
      Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, JSON.stringify(state));
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
    } catch (_) {}
  }

  function applyHeartbeatNonces(nonces) {
    if (!nonces || typeof nonces !== 'object') return;
    if (typeof nonces.duration_nonce === 'string' && nonces.duration_nonce) {
      config.nonce = nonces.duration_nonce;
    }
    if (typeof nonces.tutor_nonce === 'string' && nonces.tutor_nonce) {
      const key = typeof nonces.tutor_nonce_key === 'string' && nonces.tutor_nonce_key ? nonces.tutor_nonce_key : '_tutor_nonce';
      if (window._tutorobject && typeof window._tutorobject === 'object') {
        window._tutorobject[key] = nonces.tutor_nonce;
        window._tutorobject._tutor_nonce = nonces.tutor_nonce;
      }
      document.querySelectorAll('input[name="' + key + '"]').forEach(el => { el.value = nonces.tutor_nonce; });
    }
    if (typeof nonces.sale_version === 'string' && nonces.sale_version) {
      applySaleVersion(nonces.sale_version);
    }
  }

  if (typeof window !== 'undefined' && window.jQuery) {
    window.jQuery(document)
      .on('heartbeat-send.cas-course-builder', (_event, data) => {
        if (!data || typeof data !== 'object') return;
        data.cas_course_id = config.id;
        if (window.casBuilderSale && typeof window.casBuilderSale.priceHash === 'string') {
          data.cas_sale_price_hash = window.casBuilderSale.priceHash;
        }
      })
      .on('heartbeat-tick.cas-course-builder', (_event, data) => {
        if (data && data.cas_auth_nonces) applyHeartbeatNonces(data.cas_auth_nonces);
      });
  }

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && window.wp && window.wp.heartbeat && typeof window.wp.heartbeat.connectNow === 'function') {
      window.wp.heartbeat.connectNow();
    }
  });

  async function refresh() {
    if (!panel.isConnected) return;
    if (request) request.abort();
    const current = new AbortController();
    request = current;
    let sessionExpired = false;
    try {
      const response = await fetch(endpoint, {
        method: 'POST', credentials: 'same-origin', signal: current.signal,
        body: new URLSearchParams({course_id: config.id, nonce: config.nonce})
      });
      const raw = await response.text();
      const trimmed = raw.trim();
      const authFailure = response.status === 400 || response.status === 401 || response.status === 403;
      if (authFailure && (trimmed === '0' || trimmed === '-1' || trimmed === '')) {
        sessionExpired = true;
        throw new Error(SESSION_EXPIRED);
      }
      let result = null;
      try {
        result = JSON.parse(raw);
      } catch (_) {
        if (authFailure) {
          sessionExpired = true;
          throw new Error(SESSION_EXPIRED);
        }
        throw new Error();
      }
      if (!response.ok) {
        if (authFailure) sessionExpired = true;
        throw new Error();
      }
      if (!result || !result.success || typeof result.data !== 'string') throw new Error();
      if (!current.signal.aborted && result.data !== lastMarkup) {
        panel.innerHTML = result.data; // Same-origin markup; topic and lesson titles are escaped on the server.
        lastMarkup = result.data;
      }
    } catch {
      if (current.signal.aborted) return;
      lastMarkup = null;
      panel.textContent = sessionExpired ? SESSION_EXPIRED + ' ' : 'Lesson video durations could not be loaded. ';
      const retry = document.createElement('button');
      retry.type = 'button';
      retry.textContent = 'Retry';
      retry.addEventListener('click', refresh);
      panel.append(retry);
    }
  }

  function mount() {
    const addTopic = root.querySelector('[data-cy="add-topic"]');
    // Both the empty state and saved-topic list share Tutor's Curriculum header and wrapper.
    const wrapper = addTopic?.closest('div:has(> div:first-child > div > button + h6)');
    if (!wrapper) {
      if (request) request.abort();
      panel.remove();
      lastMarkup = null;
    } else if (panel.parentElement !== wrapper) {
      panel.textContent = 'Loading lesson video durations…';
      lastMarkup = null;
      wrapper.append(panel);
      refresh();
    }
  }

  new MutationObserver(mount).observe(root, {childList: true, subtree: true});
  // Resource completion also covers saves that leave all visible lesson names unchanged.
  const observer = new PerformanceObserver(list => {
    if (!panel.isConnected) return;
    const changed = list.getEntries().some(entry => {
      const url = new URL(entry.name);
      return url.origin === endpoint.origin && url.pathname === endpoint.pathname &&
        url.searchParams.get('action') !== 'cas_course_video_times';
    });
    if (changed) {
      clearTimeout(timer);
      timer = setTimeout(refresh, 80);
    }
  });
  observer.observe({entryTypes: ['resource']});
  window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
  mount();
})();
