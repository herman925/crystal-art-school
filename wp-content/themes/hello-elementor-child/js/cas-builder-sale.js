/* Register a native form field; place its switch beside Tutor's own price inputs. */
(function () {
  'use strict';
  let control, timer, attempts = 0, registered = false;
  const name = '_cas_builder_sale';
  // An old PHP saver must ask for a reload before accepting this widget's snapshot.
  const wirePrefix = 'input:';
  function wireVersion(state) {
    const signed = state.version.startsWith(wirePrefix) ? state.version.slice(wirePrefix.length) : state.version;
    return Number(state.amount) === 0 ? wirePrefix + signed : signed;
  }
  function field() { return document.querySelector('input[name="' + name + '"]'); }
  function value() {
    try {
      const state = JSON.parse(field().value);
      return state && typeof state.version === 'string' ? state : null;
    } catch (_) { return null; }
  }
  function bridge(on, explicitAmount, entered) {
    const input = field(), state = value();
    if (!input || !state) return;
    state.on = on ? '1' : '0';
    // Tutor can render numeric zero as an empty input; keep the explicit input event's value.
    if (explicitAmount !== undefined) {
      state.amount = explicitAmount;
      const zero = explicitAmount.trim() !== '' && Number(explicitAmount) === 0;
      state.zeroEntered = zero && (entered === true || state.zeroEntered === true);
    }
    state.version = wireVersion(state);
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, JSON.stringify(state));
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
  }
  document.addEventListener('input', function (event) {
    if (event.target.matches('input[name="course_sale_price"]')) {
      const state = value(); if (state) bridge(state.on === '1', event.target.value, true);
    }
  }, true);
  function paint() {
    const sale = document.querySelector('input[name="course_sale_price"]');
    const regular = document.querySelector('input[name="course_price"]');
    const state = value();
    if (!sale || !regular || !state) { if (control) control.remove(); return; }
    if (state.version !== wireVersion(state)) bridge(state.on === '1');
    if (sale.value !== '' && state.amount !== sale.value && !(state.amount === '' && Number(sale.value) === 0)) bridge(state.on === '1', sale.value);
    const paid = document.querySelector('input[name="course_price_type"][value="paid"]');
    const free = document.querySelector('input[name="course_price_type"][value="free"]');
    let row = paid && paid.parentElement;
    while (row && !row.contains(free)) row = row.parentElement;
    if (!row || row === document.body) return;
    row.classList.add('cas-builder-pricing-choice-row');
    if (!control) {
      control = document.createElement('label');
      control.className = 'cas-builder-sale-control';
      const toggle = document.createElement('input');
      toggle.type = 'checkbox'; toggle.setAttribute('role', 'switch');
      toggle.setAttribute('aria-label', 'On sale');
      toggle.addEventListener('change', function () { bridge(toggle.checked); });
      const text = document.createElement('span'); text.textContent = 'On sale';
      control.append(toggle, text);
      control.title = 'Use Save as Draft, Update or Publish to apply this setting.';
    }
    if (control.parentElement !== row) row.appendChild(control);
    control.querySelector('input').checked = state.on === '1';
  }
  function register() {
    const basic = window.Tutor && window.Tutor.CourseBuilder && window.Tutor.CourseBuilder.Basic;
    if (!basic) { if (++attempts < 100) setTimeout(register, 100); return; }
    const initial = JSON.parse(window.casBuilderSale.value);
    initial.version = wireVersion(initial);
    basic.registerField('after_settings', { name, type: 'text', defaultValue: JSON.stringify(initial) });
    registered = true;
    clearInterval(timer); timer = setInterval(paint, 150); paint();
  }
  window.addEventListener('pagehide', function () { clearInterval(timer); if (control) control.remove(); });
  window.addEventListener('pageshow', function () { if (registered) { clearInterval(timer); timer = setInterval(paint, 150); paint(); } });
  register();
})();
