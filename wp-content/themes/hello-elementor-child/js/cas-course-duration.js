/* Tutor mounts Curriculum dynamically and persists lesson, topic and ordering changes over AJAX. */
(() => {
  'use strict';
  const root = document.getElementById('tutor-course-builder');
  if (!root) return;
  const config = window.casCourseDuration;
  const endpoint = new URL(config.url);
  const panel = document.createElement('div');
  panel.className = 'cas-course-durations';
  let timer, request, lastMarkup;

  async function refresh() {
    if (!panel.isConnected) return;
    if (request) request.abort();
    const current = new AbortController();
    request = current;
    try {
      const response = await fetch(endpoint, {
        method: 'POST', credentials: 'same-origin', signal: current.signal,
        body: new URLSearchParams({course_id: config.id, nonce: config.nonce})
      });
      if (!response.ok) throw new Error();
      const result = await response.json();
      if (!result.success || typeof result.data !== 'string') throw new Error();
      if (!current.signal.aborted && result.data !== lastMarkup) {
        panel.innerHTML = result.data; // Same-origin markup; topic and lesson titles are escaped on the server.
        lastMarkup = result.data;
      }
    } catch {
      if (current.signal.aborted) return;
      lastMarkup = null;
      panel.textContent = 'Lesson video durations could not be loaded. ';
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
