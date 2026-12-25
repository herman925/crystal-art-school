/* Project-owned Add Medium control (item 41, e1445).
   Places one control beside the native Medium field, suppresses the stock Add once this one is
   usable, posts one course-scoped request, and then tells the person how to find the new value
   in the picker's own inline search. It never drives that search synthetically, never selects a
   Medium, and never touches unsaved course edits. */
(function () {
  'use strict';
  const root = document.getElementById('cas-medium-add');
  if (!root) return;
  const form = root.querySelector('.cas-medium-add-form');
  const input = root.querySelector('#cas-medium-add-name');
  const status = root.querySelector('.cas-medium-add-status');
  const button = form && form.querySelector('button[type="submit"]');
  if (!form || !input || !status || !button) return;

  const STOCK_HIDE = 'cas-medium-stock-add-hidden';
  const STOCK_HINT = 'cas-medium-stock-add-hint';
  const SESSION_EXPIRED = 'Your session or security check expired. Copy any unsaved changes, reload this page, and try again.';

  if (typeof window !== 'undefined' && window.jQuery) {
    window.jQuery(document).on('heartbeat-tick.cas-medium-add', function (_event, data) {
      const nonces = data && data.cas_auth_nonces;
      if (nonces && typeof nonces.medium_add_nonce === 'string' && nonces.medium_add_nonce) {
        root.dataset.nonce = nonces.medium_add_nonce;
      }
    });
  }
  if (typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'visible' && typeof window !== 'undefined' && window.wp && window.wp.heartbeat && typeof window.wp.heartbeat.connectNow === 'function') {
        window.wp.heartbeat.connectNow();
      }
    });
  }

  function say(message, ok) {
    status.textContent = message;
    status.classList.toggle('is-error', !ok);
  }

  /* ---- Finding the native Medium field ---------------------------------------------
     Tutor 4.1.3 renders the Categories picker through FormFieldWrapper, which puts
     data-cy="form-field-wrapper" on its container, a <label> carrying the (relabelled)
     "Medium" text, and spread field props on the trigger input. The label text is the
     unambiguous anchor: the field name is a React form name, not a reliable DOM contract,
     and the popover lives in a portal on document.body so it must never be searched from
     inside the wrapper. */
  function mediumWrapper() {
    const scope = document.getElementById('tutor-course-builder') || document;
    const labels = scope.querySelectorAll('[data-cy="form-field-wrapper"] label');
    for (let i = 0; i < labels.length; i++) {
      const label = labels[i];
      if (!label || label.textContent.trim() !== 'Medium') continue;
      // Never match our own control's label.
      if (root.contains(label)) continue;
      const wrapper = label.closest('[data-cy="form-field-wrapper"]');
      if (wrapper && !root.contains(wrapper)) return wrapper;
    }
    return null;
  }

  /* ---- Placement -------------------------------------------------------------------
     Idempotent: safe on first mount, after a React remount, and on repeated calls. Only
     sibling order changes, so Tutor's nodes, listeners and React parent stay intact. */
  function place() {
    const wrapper = mediumWrapper();
    if (!wrapper || !wrapper.parentElement) return false;
    if (root.dataset.placed === '1' && wrapper.nextElementSibling === root) {
      handleStockAdd(wrapper);
      return true;
    }
    if (wrapper.nextElementSibling !== root) {
      wrapper.parentElement.insertBefore(root, wrapper.nextSibling);
    }
    root.dataset.placed = '1';
    handleStockAdd(wrapper);
    return true;
  }

  /* ---- The stock Add button ---------------------------------------------------------
     Tutor keeps posting to core's /wp/v2/course-category, which refuses this role, and its
     form discards the typed name in the same tick. Leave the code alone; suppress the
     affordance and say what to use instead. Runs after placement, so this control is
     already usable when the stock one disappears. */
  function handleStockAdd(wrapper) {
    if (!root.isConnected && !root.parentElement) return;
    const buttons = wrapper.querySelectorAll('button');
    for (let i = 0; i < buttons.length; i++) {
      const node = buttons[i];
      if (node.type === 'submit' || node.closest('.cas-medium-add')) continue;
      if (node.getAttribute('aria-label') === 'Toggle options') continue;
      if (node.textContent.trim() !== 'Add') continue;
      node.classList.add(STOCK_HIDE);
      node.setAttribute('aria-disabled', 'true');
      node.setAttribute('tabindex', '-1');
      node.setAttribute('title', 'Use “Add a Medium” below instead.');
    }
    if (buttons.length && !wrapper.querySelector('.' + STOCK_HINT)) {
      const hint = document.createElement('p');
      hint.className = STOCK_HINT;
      hint.textContent = 'Use “Add a Medium” below to create a new Medium.';
      wrapper.appendChild(hint);
    }
  }

  /* ---- Truthful guidance afterwards -------------------------------------------------
     Tutor 4.1.3 renders the Medium list inline inside FormCategoriesInput: there is no
     named categories input and no list toggle to inspect, so no "is the list empty"
     detector here would be reliable. The inline Search appears when the control is enabled
     and there are either results or a typed search — so after typing a name it stays
     visible even with zero results.

     One conditional instruction covers both create and duplicate, because the state that
     matters is what the person can actually see: if Search is visible, refine it and pick
     the term; if it is not, or the term never appears, save and reopen. Nothing here reads
     or resets the cache, and nothing claims a refresh happened. */
  function addedGuidance(name) {
    return 'Added “' + name + '”. To use it: if the Medium list shows a Search box, clear or ' +
      'change any earlier search for this exact name, wait for the results to update, then ' +
      'search for the name again and select it. If Search is not there, or the name still ' +
      'does not appear, save your edits, reopen this course, and select it then. Nothing has ' +
      'been saved or selected for you.';
  }

  /* ---- The request ----------------------------------------------------------------- */
  function fail(message) {
    input.setAttribute('aria-invalid', 'true');
    say(message, false);
    input.focus();
  }

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    const name = input.value.trim();
    if (!name) {
      fail('Type a Medium name first.');
      return;
    }
    input.removeAttribute('aria-invalid');
    button.disabled = true;
    say('Adding…', true);
    const body = new URLSearchParams({
      action: 'cas_medium_add',
      _wpnonce: root.dataset.nonce,
      course_id: root.dataset.course,
      name: name
    });
    fetch(root.dataset.endpoint, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString()
    })
      .then(function (response) {
        const status = typeof response.status === 'number' ? response.status : 200;
        const authFailure = status === 400 || status === 401 || status === 403;
        if (typeof response.text === 'function') {
          return response.text().then(function (raw) {
            const trimmed = (raw || '').trim();
            if (authFailure && (trimmed === '0' || trimmed === '-1' || trimmed === '')) {
              return { success: false, data: { message: SESSION_EXPIRED } };
            }
            try {
              const parsed = JSON.parse(raw);
              if (parsed && typeof parsed === 'object') return parsed;
            } catch (_) {}
            if (authFailure) {
              return { success: false, data: { message: SESSION_EXPIRED } };
            }
            return { success: false, data: {} };
          });
        }
        return response.json().catch(function () {
          return authFailure
            ? { success: false, data: { message: SESSION_EXPIRED } }
            : { success: false, data: {} };
        });
      })
      .then(function (payload) {
        const data = payload && payload.data ? payload.data : {};
        if (payload && payload.success) {
          input.value = '';
          say(addedGuidance(data.name), true);
          place();
          return;
        }
        const existing = data.existing
          ? ' “' + data.existing + '” is already in the list. If the Medium list shows a Search ' +
            'box, clear or change any earlier search for this exact name, wait for the results ' +
            'to update, then search for the name again and select it. If Search is not there, ' +
            'or the name still does not appear, save your edits, reopen this course, and ' +
            'select it then.'
          : '';
        fail((data.message || 'The Medium could not be added. Nothing has been saved.') + existing);
      })
      .catch(function () {
        fail('The Medium could not be added. Check your connection, then try again.');
      })
      .finally(function () { button.disabled = false; });
  });

  /* Clear the error as soon as the person starts correcting it. */
  input.addEventListener('input', function () {
    if (!input.getAttribute('aria-invalid')) return;
    input.removeAttribute('aria-invalid');
    say('', true);
  });

  /* Tutor mounts the sidebar after this script and may remount it; keep placement correct
     without ever duplicating the control. */
  if (!place()) {
    let tries = 0;
    const timer = setInterval(function () {
      if (place() || ++tries > 100) clearInterval(timer);
    }, 100);
  }

  const builder = document.getElementById('tutor-course-builder');
  if (builder && typeof MutationObserver === 'function') {
    let scheduled = false;
    const observer = new MutationObserver(function () {
      if (scheduled) return;
      scheduled = true;
      setTimeout(function () { scheduled = false; place(); }, 0);
    });
    observer.observe(builder, { childList: true, subtree: true });
    window.addEventListener('pagehide', function () { observer.disconnect(); });
  }
}());
