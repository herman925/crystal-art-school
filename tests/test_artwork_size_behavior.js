// Offline test of the dimensions FormData hook used by the block editor.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const form = {};
function field(name, value) {
	return {
		name, value, form, validity: { badInput: false },
		get valueAsNumber() { return Number(this.value); },
		attrs: new Map(), listeners: {},
		setAttribute(key, value) { this.attrs.set(key, value); },
		removeAttribute(key) { this.attrs.delete(key); },
		addEventListener(name, fn) { this.listeners[name] = fn; },
	};
}
const width = field('cas_artwork_width', '60');
const height = field('cas_artwork_height', '30');
const clear = field('cas_artwork_size_clear', '');
const error = { textContent: '' };
const elements = [width, height, clear, error];
const group = { querySelector: () => elements.shift(), addEventListener() {} };
let onFormData;
const document = { getElementById: () => group, addEventListener: (name, fn) => { if (name === 'formdata') onFormData = fn; } };
vm.runInNewContext(fs.readFileSync(__dirname + '/../wp-content/themes/hello-elementor-child/js/cas-artwork-size.js', 'utf8'), { document, wp: { domReady: (fn) => fn() } });
function serialize(target = form) {
	const formData = new Map([[width.name, width.value], [height.name, height.value], [clear.name, clear.value], ['cas_artwork_stock', 'sold']]);
	onFormData({ target, formData });
	assert.equal(formData.get('cas_artwork_stock'), 'sold');
	return formData;
}
assert.equal(serialize().has(width.name), false, 'An unrelated save does not submit unedited dimensions');
height.value = '';
height.listeners.input();
assert.equal(serialize({}).get(width.name), '60', 'An unrelated form is unaffected');
assert.equal(serialize().has(width.name), false);
assert.match(error.textContent, /Size was not saved.*both width and height/);
assert.equal(height.attrs.get('aria-invalid'), 'true');
assert.match(height.attrs.get('aria-describedby'), /cas-artwork-size-error/);
height.value = '2.500';
height.listeners.input();
assert.equal(error.textContent, '');
assert.equal(height.attrs.has('aria-invalid'), false);
assert.equal(serialize().get(height.name), '2.500');
width.value = height.value = '';
width.validity.badInput = true;
width.listeners.input();
assert.equal(serialize().has(clear.name), false, 'Bad numeric text serialized as blank must never clear Size');
assert.match(error.textContent, /For width, enter a number greater than zero/);
width.validity.badInput = false;
width.listeners.input();
assert.equal(serialize().get(clear.name), '1', 'Deliberately emptying both numeric inputs can clear a cm size');
console.log('PASS: Artwork Size FormData feedback, correction, valid decimals and clear');
