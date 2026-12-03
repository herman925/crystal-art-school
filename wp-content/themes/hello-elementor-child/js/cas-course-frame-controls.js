/* Keep Tutor's React-owned pickers and source select intact. Only bridge the registered crop value. */
(() => {
  'use strict';
  const root = document.getElementById('tutor-course-builder');
  if (!root || !window.casOpenImageFrame) return;
  const fields = window.casCoursePhotoFields || [];
  const gallery = fields.filter(field => field.name.startsWith('_cas_course_photo_'));
  const custom = fields.find(field => field.name === '_cas_home_course_image');
  const sourceField = fields.find(field => field.name === '_cas_home_course_source');
  if (!sourceField || !custom) return;
  const placementFields = [sourceField, ...gallery];
  let input, previous = new Map(), queued = false;

  function read() {
    try { return JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(input.value), c => c.charCodeAt(0)))) || {}; } catch (_) { return {}; }
  }
  function write(value) {
    const encoded = btoa(String.fromCharCode(...new TextEncoder().encode(JSON.stringify(value))));
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, encoded);
    input.dispatchEvent(new Event('input', {bubbles: true}));
    input.dispatchEvent(new Event('change', {bubbles: true}));
  }
  function galleryRatio() {
    // Mirror the course page frame at this window size (scaled to fit the dialog).
    const w = window.innerWidth, content = Math.min(w, 1440) - (w <= 560 ? 32 : 48);
    const width = w <= 900 ? content : Math.max(300, Math.min(content * 0.31, 446));
    return `${width} / ${Math.min(width / 1.5, 272, window.innerHeight * 0.31)}`;
  }
  function refresh() {
    const nextInput = root.querySelector('input[name="_cas_course_frames_form"]');
    if (nextInput !== input) { input = nextInput; previous = new Map(); }
    if (!input) return;
    const wrappers = new Map();
    for (const wrapper of root.querySelectorAll('[data-cy="form-field-wrapper"]')) {
      const label = wrapper.querySelector('label')?.textContent.trim();
      if (label) wrappers.set(label, wrapper);
    }
    // Wait for Tutor to mount every native field before interpreting an empty selection.
    if (![sourceField, custom, ...gallery].every(field => wrappers.has(field.label))) return;
    const media = field => wrappers.get(field.label)?.querySelector('[data-cy="media-preview"] img')?.getAttribute('src') || '';
    const select = wrappers.get(sourceField.label).querySelector('input[data-select]');
    const selected = sourceField.options.find(option => option.label === select?.value)?.value;
    const homeSource = selected === 'custom' && !media(custom) ? 'gallery_1' : selected;
    const homeImage = homeSource === 'custom' ? media(custom) : media(gallery[Number(homeSource?.slice(-1)) - 1] || {});
    const data = read();
    let changed = false;
    for (const field of placementFields) {
      const home = field === sourceField;
      const slot = home ? 'home' : field.name;
      const source = home ? homeSource : '';
      const url = home ? homeImage : media(field);
      const identity = JSON.stringify([url, source, home ? selected : '']);
      // Clear the staged value on an actual change, including switching away and back before saving.
      // Native save/reload may replace the picker URL with its saved large derivative.
      // Keep the newly hydrated frame if it already belongs to the newly displayed image.
      const stored = data[slot];
      if ((!home || selected) && previous.has(slot) && previous.get(slot) !== identity && stored
        && (stored.url !== url || stored.source !== source || (home && selected !== source))) {
        delete data[slot]; changed = true;
      }
      if (!home || selected) previous.set(slot, identity);
      const wrapper = wrappers.get(field.label);
      let button = wrapper.querySelector('.cas-course-reposition');
      if (!button) {
        button = document.createElement('button');
        button.type = 'button'; button.className = 'button cas-course-reposition';
        button.textContent = 'Reposition';
        button.setAttribute('aria-label', home ? 'Reposition lower homepage photo' : `Reposition ${field.label}`);
        wrapper.append(button);
      }
      button.disabled = !url;
      button.onclick = () => {
        const stored = read()[slot];
        const crop = stored?.url === url && stored.source === source ? stored.crop : null;
        const [x, y, zoom] = crop ? crop.split(',').map(Number) : [50, 50, 1];
        const nativeInput = input;
        window.casOpenImageFrame({url, shape: home ? 'course-home' : 'course-gallery', ratio: home ? null : galleryRatio(), frame: {x, y, zoom}, reset: true,
          help: (home ? 'Preview: lower homepage photo (16:9).' : 'Preview: large course gallery photo at this window size. The crop can be wider on other screens.') + ' Drag or use the sliders. Save the course to apply your crop.',
          commit: frame => {
            if (!nativeInput.isConnected || input !== nativeInput || previous.get(slot) !== identity) return;
            const next = read(), values = [frame.x, frame.y, frame.zoom].map(value => +value.toFixed(2));
            if (values.join(',') === '50,50,1') delete next[slot];
            else next[slot] = {url, source, crop: values.join(',')};
            write(next);
          }});
      };
    }
    if (changed) write(data);
  }
  function schedule() {
    if (!queued) { queued = true; queueMicrotask(() => { queued = false; refresh(); }); }
  }
  const observer = new MutationObserver(schedule);
  function start() {
    observer.observe(root, {childList: true, subtree: true, attributes: true, attributeFilter: ['src', 'value']});
    refresh();
  }
  window.addEventListener('pagehide', () => observer.disconnect());
  window.addEventListener('pageshow', start);
  start();
})();
