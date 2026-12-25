(() => {
  const SESSION_EXPIRED = 'Your session or security check expired. Copy any unsaved changes, reload this page, and try again.';
  const form = document.getElementById('cas-builder-add-course');
  if (!form) return;
  const message = form.querySelector('.cas-builder-feedback');
  const button = form.querySelector('button');

  if (typeof window !== 'undefined' && window.jQuery) {
    window.jQuery(document).on('heartbeat-tick.cas-builder-add', (_event, data) => {
      const nonces = data && data.cas_auth_nonces;
      if (!nonces || typeof nonces.tutor_nonce !== 'string') return;
      const key = typeof nonces.tutor_nonce_key === 'string' && nonces.tutor_nonce_key ? nonces.tutor_nonce_key : '_tutor_nonce';
      const nonceInput = form.querySelector('input[name="' + key + '"]');
      if (nonceInput) nonceInput.value = nonces.tutor_nonce;
    });
  }

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && window.wp && window.wp.heartbeat && typeof window.wp.heartbeat.connectNow === 'function') {
      window.wp.heartbeat.connectNow();
    }
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    button.disabled = true;
    message.textContent = 'Creating your course draft…';
    try {
      const response = await fetch(form.getAttribute('action'), { method: 'POST', body: new FormData(form), credentials: 'same-origin' });
      const raw = await response.text();
      const trimmed = raw.trim();
      const authFailure = response.status === 400 || response.status === 401 || response.status === 403;
      let result = null;
      try {
        result = JSON.parse(raw);
      } catch (_) {
        result = null;
      }
      if (!result || typeof result !== 'object') {
        if (authFailure || trimmed === '0' || trimmed === '-1') {
          throw new Error(SESSION_EXPIRED);
        }
        throw new Error('The course draft could not be created. Please reload this page and try again.');
      }
      if (!response.ok || result.status_code !== 201 || typeof result.data !== 'string') {
        const serverMessage = result.message || (result.data && result.data.message) || '';
        if (authFailure && !serverMessage) {
          throw new Error(SESSION_EXPIRED);
        }
        throw new Error(serverMessage || 'The course draft could not be created. Please contact Herman.');
      }
      const destination = new URL(result.data, window.location.href);
      if (destination.origin !== window.location.origin || destination.searchParams.get('page') !== 'create-course'
        || !/^\d+$/.test(destination.searchParams.get('course_id') || '')) {
        throw new Error('The builder returned an unexpected destination. Please contact Herman.');
      }
      window.location.assign(destination.href);
    } catch (error) {
      message.textContent = error.message;
      button.disabled = false;
    }
  });
})();
