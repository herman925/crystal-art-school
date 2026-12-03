/* Exercise the list and crop handlers with a small synthetic DOM. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function element(properties = {}) {
  const handlers = new Map();
  return {
    dataset: {}, style: {},
    addEventListener(type, handler) { handlers.set(type, handler); },
    fire(type, event = {}) { handlers.get(type)(event); },
    setAttribute(name, value) { this[name] = value; },
    ...properties,
  };
}

function row(attachment) {
  const field = { value: '' };
  const img = element();
  const remove = { checked: false };
  const button = element({ dataset: { cropSource: 'photo-' + attachment + '.jpg' } });
  const selectors = new Map([['[data-cas-crop-value]', field], ['img', img], ['.cas-photo-remove input', remove]]);
  const entry = { dataset: { attachment }, querySelector: selector => selectors.get(selector) };
  button.closest = () => entry;
  return { entry, field, img, remove, button };
}

const [first, second, ...remaining] = Array.from({ length: 7 }, (_, i) => row(i + 1));
const photos = [first, second, ...remaining];
const capacity = element({ dataset: { casActiveLimit: '6' }, focus() { this.focused = true; } });
const image = element({ complete: true, naturalWidth: 500, naturalHeight: 1000 });
const viewport = element({
  clientWidth: 343, clientHeight: 242,
  querySelector: () => image,
  setPointerCapture(id) { this.captured = id; },
});
const axes = Array.from({ length: 3 }, () => element({ nextElementSibling: {} }));
const use = element();
const reset = element();
const device = element({ value: 'desktop' });
const dialogSelectors = new Map([
  ['.cas-crop-viewport', viewport], ['select', device], ['[data-crop-use]', use],
  ['[data-crop-status]', element()], ['[data-crop-default]', reset],
]);
const dialog = element({
  querySelector: selector => dialogSelectors.get(selector),
  querySelectorAll: () => axes,
  showModal() { this.open = true; },
  close() { this.open = false; this.fire('close'); },
});
const form = element({
  querySelector: () => capacity,
  querySelectorAll: selector => selector === '.cas-photo-reposition'
    ? photos.map(photo => photo.button) : photos.map(photo => photo.entry),
});
const document = element({
  querySelector: selector => ({ '.cas-photos-form': form, '.cas-about-crop': dialog })[selector],
  getElementById: () => null,
});
const script = fs.readFileSync(path.join(__dirname, '../wp-content/themes/hello-elementor-child/js/cas-about-photos.js'), 'utf8');
vm.runInNewContext(script, { document, window: {} });

assert.match(capacity.textContent, /^7 of 6/);
let prevented = false;
form.fire('submit', { preventDefault() { prevented = true; } });
assert.equal(prevented, true);
assert.equal(capacity.focused, true);
first.remove.checked = true;
form.fire('submit', { preventDefault() { assert.fail('Six active photos should be submittable'); } });
assert.match(capacity.textContent, /^6 of 6/);

function open(photo) {
  form.fire('click', { target: { closest: () => photo.button } });
  assert.equal(dialog.open, true);
}

open(first);
assert.deepEqual(axes.map(control => control.value), [50, 75, 1]);
device.value = 'phone';
device.fire('change');
assert.equal(viewport.dataset.device, 'phone');
axes[2].value = '2';
axes[2].fire('input');
viewport.fire('pointerdown', { button: 0, isPrimary: true, pointerId: 3, clientX: 0, clientY: 0 });
viewport.fire('pointermove', { pointerId: 3, clientX: 34.3, clientY: 0 });
assert.equal(viewport.captured, 3);
assert.equal(image.style.objectPosition, '40% 75%');
dialog.close(); // Native Cancel/Esc closes without applying.
assert.equal(first.field.value, '');

open(first);
assert.deepEqual(axes.map(control => control.value), [50, 75, 1]);
axes[0].value = '20';
axes[0].fire('input');
use.fire('click');
assert.equal(first.field.value, '20,75,1');
assert.equal(first.img.style.objectPosition, '20% 75%');
assert.equal(second.field.value, '');

open(first);
assert.equal(axes[0].value, 20);
reset.fire('click');
assert.deepEqual(axes.map(control => control.value), [50, 75, 1]);
use.fire('click');
assert.equal(first.field.value, '');
assert.equal(first.img.style.objectPosition, '50% 75%');
