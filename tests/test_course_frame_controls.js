/* Synthetic Tutor field DOM and course thumbnail swap; no browser or services. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const theme = 'wp-content/themes/hello-elementor-child/js/';
const mount = (file, context) => vm.runInNewContext(fs.readFileSync(theme + file, 'utf8'), context);
class TextInput {
  get value() { return this.text; }
  set value(value) { this.text = value; }
  dispatchEvent() { this.events++; }
}
const input = new TextInput();
input.value = btoa('{}'); input.isConnected = true; input.events = 0;
const fields = [
  {name: '_cas_home_course_source', label: 'Lower Image Source', options: [{label: 'Photo 1', value: 'gallery_1'}, {label: 'Photo 2', value: 'gallery_2'}, {label: 'Custom Image', value: 'custom'}]},
  {name: '_cas_home_course_image', label: 'Custom'},
  {name: '_cas_course_photo_large', label: 'Gallery 1'},
  {name: '_cas_course_photo_1', label: 'Gallery 2'},
];
const wrappers = fields.map(({label}) => ({
  src: '', button: null,
  querySelector(selector) {
    return {'label': {textContent: label}, 'input[data-select]': this.select,
      '[data-cy="media-preview"] img': this.src ? {getAttribute: () => this.src} : null,
      '.cas-course-reposition': this.button}[selector];
  },
  append(button) { this.button = button; },
}));
const [home, custom, one, two] = wrappers;
home.select = {value: 'Photo 1'};
one.src = two.src = '/image/10.jpg'; custom.src = '/image/20.jpg';
const root = {querySelector: () => input, querySelectorAll: () => wrappers};
let pending, modal;
mount('cas-course-frame-controls.js', {
  document: {getElementById: () => root, createElement: () => ({setAttribute() {}})},
  window: {casCoursePhotoFields: fields, addEventListener() {}, casOpenImageFrame(options) { modal = options; }, innerWidth: 390, innerHeight: 844},
  HTMLInputElement: TextInput, TextEncoder, TextDecoder, atob, btoa, Event: class {}, MutationObserver: class {constructor(callback) { pending = callback; } observe() {}},
  queueMicrotask(callback) { callback(); },
});
const state = () => JSON.parse(atob(input.value));
one.button.onclick();
assert.equal(modal.shape, 'course-gallery');
assert.equal(modal.ratio, '358 / 238.66666666666666');
assert.deepEqual(state(), {}); // dismissal does not call commit
modal.commit({x: 22, y: 33, zoom: 1.5});
home.button.onclick();
assert.equal(modal.shape, 'course-home');
assert.equal(modal.frame.x, 50);
modal.commit({x: 87, y: 23, zoom: 2});
assert.equal(state().home.source, 'gallery_1');
assert.equal(state()._cas_course_photo_large.crop, '22,33,1.5');
home.select.value = 'Photo 2'; pending();
assert.equal(state().home, undefined); // same file, different placement source
assert.ok(state()._cas_course_photo_large);
home.select.value = 'Custom Image'; pending(); home.button.onclick();
assert.equal(modal.url, '/image/20.jpg');
modal.commit({x: 14, y: 77, zoom: 1.2});
home.button.onclick(); modal.commit({x: 50, y: 50, zoom: 1});
assert.equal(state().home, undefined); // staged Reset + Use This Crop
one.src = ''; pending();
assert.equal(state()._cas_course_photo_large, undefined);
assert.equal(one.button.disabled, true);
assert.ok(input.events > 0);
// Tutor may hydrate saved details with its large derivative rather than the picker URL.
two.src = '/original/10.jpg'; pending(); two.button.onclick();
modal.commit({x: 55, y: 40, zoom: 1.1});
const hydrated = state(); hydrated._cas_course_photo_1.url = '/image/10.jpg';
input.value = btoa(JSON.stringify(hydrated)); two.src = '/image/10.jpg'; pending();
assert.equal(state()._cas_course_photo_1.crop, '55,40,1.1');
two.button.onclick(); assert.equal(modal.frame.x, 55);

const image = {attrs: {}, setAttribute(k, v) { this.attrs[k] = v; }, removeAttribute(k) { delete this.attrs[k]; }};
function thumb(frame, src, active = false) {
  const attrs = {'data-frame': frame, 'data-full': src, 'data-srcset': `${src} 800w`, 'aria-pressed': String(active)};
  return {getAttribute: k => attrs[k], setAttribute(k, v) { attrs[k] = v; }, classList: {toggle() {}}};
}
const thumbs = [thumb('', 'one.jpg', true), thumb('scale:2;', 'two.jpg')];
let click;
const strip = {addEventListener(_, cb) { click = cb; }, querySelectorAll() { return thumbs; }};
mount('cas-course-photos.js', {document: {getElementById: id => ({'co-thumbs': strip, 'co-cover': image}[id])}, window: {}});
click({target: {closest: () => thumbs[1]}});
assert.equal(image.attrs.style, 'scale:2;');
assert.equal(image.attrs.srcset, 'two.jpg 800w');
click({target: {closest: () => thumbs[0]}});
assert.equal(image.attrs.style, undefined);
assert.equal(image.attrs.src, 'one.jpg');
console.log('PASS Tutor crop staging, independent placements, reset/removal and responsive gallery swapping');
