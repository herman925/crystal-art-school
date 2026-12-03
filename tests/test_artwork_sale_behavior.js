/* Ordinary Node check of the editor filter and the existing Gallery quick view. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const vm = require('node:vm');
const script = name => fs.readFileSync(path.join(__dirname, '../wp-content/themes/hello-elementor-child/js', name), 'utf8');
const edits = { status: 'publish' };
function input(value) {
  return { value, defaultValue: value, validity: { badInput: false }, attrs: {}, focused: false,
    setAttribute(key, next) { this.attrs[key] = next; }, removeAttribute(key) { delete this.attrs[key]; },
    getClientRects: () => [1], focus() { this.focused = true; }
  };
}
const regular = input('120.00');
const sale = input('');
const toggle = { checked: true };
const feedback = { textContent: '', dataset: { regularError: 'Enter a valid regular price.', error: 'Enter a valid discount.' } };
const fields = { 'cas-artwork-price': regular, 'cas-artwork-sale-price': sale,
  'cas-artwork-on-sale': toggle, 'cas-artwork-sale-error': feedback };
const filters = {};
let onInput, panel;
const notices = new Map();
let savedStatus = 'draft';
let editorState = { status: 'draft', date: '2099-01-01T00:00:00', title: 'Unsaved title' };
const saves = [];
const wp = {
  hooks: { addFilter(name, namespace, fn) { filters[name] = fn; },
    applyFilters(name, value, ...args) { return filters[name] ? filters[name](value, ...args) : value; }
  },
  editor: { PluginPrePublishPanel: 'prepublish', PluginPostStatusInfo: 'notice' },
  element: { createElement: (tag, attrs, ...children) => ({ tag, attrs, children }), Fragment: 'fragment' },
  plugins: { registerPlugin(name, spec) { assert.equal(name, 'cas-artwork-publishing'); panel = spec.render().children[1].tag; } },
  data: {
    select: () => ({ getCurrentPostType: () => 'cas_artwork', getEditedPostAttribute: name => editorState[name] }),
    dispatch: store => store === 'core/notices' ? {
      createErrorNotice: (message, { id }) => notices.set(id, message), removeNotice: id => notices.delete(id)
    } : {
      editPost: next => Object.assign(editorState, next),
      savePost() {
        wp.hooks.applyFilters('editor.preSavePost', { ...editorState }, {});
        savedStatus = editorState.status;
        saves.push({ status: savedStatus, sale: sale.value });
      }
    }
  }
};
const context = { wp, window: { wp }, document: { getElementById: id => fields[id], addEventListener(event, fn) { onInput = fn; } } };
vm.runInNewContext(script('cas-artwork-sale.js'), context);
vm.runInNewContext(script('cas-artwork-publishing.js'), context);
const preSave = filters['editor.preSavePost'];
assert.equal(preSave(edits, { isAutosave: true }), edits);
assert.equal(feedback.textContent, '');
for (const invalid of ['', '0', '-1', '1e2', '8.123', '120', '140', '1000000']) {
  sale.value = invalid;
  assert.throws(() => preSave(edits), /Enter a valid discount/);
  assert.equal(sale.attrs['aria-invalid'], 'true');
  assert.equal(sale.focused, true);
}
sale.value = '85.50';
for (const invalid of ['1000000', '18446744073709551616', '100.001', '-10']) {
  regular.value = invalid;
  assert.throws(() => preSave(edits), /Enter a valid regular price/);
  assert.equal(regular.attrs['aria-invalid'], 'true');
  assert.equal(regular.focused, true);
}
regular.value = '120.00';
onInput({ target: { id: 'cas-artwork-sale-price' } });
assert.equal(feedback.textContent, '');
assert.equal(sale.attrs['aria-invalid'], undefined);

// Invoke the actual item 37 slot handler. No editor/WordPress database is running.
const publishNow = () => {
  const button = panel().children[1];
  assert.equal(button.children[0], 'Publish now');
  button.attrs.onClick();
};
// Browser preflight and PHP save receive the same strings (U+00A0 stays UTF-8 C2 A0).
function phpPriceSave() {
  const input = { cas_artwork_price: regular.value, cas_artwork_sale_price: sale.value,
    cas_artwork_on_sale: toggle.checked ? '1' : '0' };
  return JSON.parse(execFileSync('php', [path.join(__dirname, 'test_artwork_sale.php'), '--price-whitespace'],
    { input: JSON.stringify(input), encoding: 'utf8' }));
}
sale.value = '\u00a085.50\u00a0';
assert.deepEqual(phpPriceSave(), { accepted: false, regular: '120.00', effective: ['120.00', false] });
const before = { ...editorState };
publishNow();
assert.deepEqual(editorState, before);
assert.equal(sale.value, '\u00a085.50\u00a0');
assert.equal(savedStatus, 'draft');
assert.deepEqual(saves, []);
assert.equal(notices.get('cas-artwork-publish-now'), 'Enter a valid discount.');
sale.value = ' \t85.50 ';
assert.deepEqual(phpPriceSave(), { accepted: true, regular: '120.00', effective: ['85.5', true] });
publishNow();
assert.equal(savedStatus, 'publish');
assert.equal(editorState.title, before.title);
assert.equal(editorState.date, before.date);
assert.equal(notices.size, 0);
assert.deepEqual(saves, [{ status: 'publish', sale: ' \t85.50 ' }]);

// Sale-only saves use the ordinary pre-save hook without changing the save status.
for (const status of ['draft', 'publish']) {
  editorState = { status, title: 'Existing title' };
  for (const pasted of ['\u00a085.50\u00a0', '85\u00a0.50', '85.50\u202f', '\u00a0']) {
    sale.value = pasted;
    assert.equal(phpPriceSave().accepted, false);
    assert.throws(() => wp.data.dispatch('core/editor').savePost(), /Enter a valid discount/);
  }
  sale.value = status === 'draft' ? ' \f80 ' : '79';
  assert.deepEqual(phpPriceSave(), { accepted: true, regular: '120.00', effective: [status === 'draft' ? '80' : '79', true] });
  wp.data.dispatch('core/editor').savePost();
  assert.deepEqual(saves.at(-1), { status, sale: sale.value });
  assert.deepEqual(editorState, { status, title: 'Existing title' });
}
assert.equal(preSave(edits), edits);
toggle.checked = false;
regular.value = '120.00\u00a0';
assert.equal(phpPriceSave().accepted, false);
assert.throws(() => preSave(edits), /Enter a valid regular price/);
regular.value = '120.00';
assert.equal(preSave(edits), edits);
assert.equal(sale.value, '79');
sale.value = '';
assert.equal(preSave(edits), edits);
delete fields['cas-artwork-sale-price'];
assert.equal(preSave(edits), edits);
// Without the sale feature the reviewed scheduling handler keeps its original behavior.
delete filters['cas.artworkPublishNowError'];
delete filters['editor.preSavePost'];
editorState = { status: 'draft', date: before.date, title: 'Another unsaved title' };
publishNow();
assert.deepEqual(editorState, { status: 'publish', date: before.date, title: 'Another unsaved title' });
assert.equal(savedStatus, 'publish');

const tags = {}, detailSale = { hidden: true }, price = { style: {} }, buy = { style: {}, setAttribute() {}, removeAttribute() {} };
const modal = { querySelector: selector => selector === '.am-frame' ? { classList: { toggle() {} } } : null,
  querySelectorAll: () => [], addEventListener() {}, classList: { add() {} }, setAttribute() {} };
const modalFields = { 'art-modal': modal, 'am-title': {}, 'am-tags': tags, 'am-sale': detailSale, 'am-desc': {}, 'am-price': price, 'am-buy': buy };
let click;
vm.runInNewContext(script('cas-gallery.js'), { document: { getElementById: id => modalFields[id],
  addEventListener(event, fn) { if (event === 'click') click = fn; }
} });
function open(amount, badges, onSale = false) {
  const matching = { '.art-price': amount && { textContent: amount }, '.art-tagrow': badges && { innerHTML: badges },
    '.art-frame-wrap .sale-ribbon': onSale ? { textContent: 'SALE' } : null };
  const card = { querySelector: selector => matching[selector] };
  const button = { closest: () => card };
  click({ target: { closest: () => button } });
}
open('£85.5', '<span class="art-tagchip">Oil on canvas</span>', true);
assert.equal(price.textContent, '£85.5');
assert.equal(detailSale.hidden, false);
assert.match(tags.innerHTML, />Oil on canvas</);
assert.doesNotMatch(tags.innerHTML, />SALE</);
open('£120.00', '');
assert.equal(price.textContent, '£120.00');
assert.equal(tags.innerHTML, '');
assert.equal(detailSale.hidden, true);
open('£85.5', '<span class="art-tagchip">Sold</span>', true);
assert.equal(detailSale.hidden, false);
assert.match(tags.innerHTML, />Sold</);
open('', '');
assert.equal(price.textContent, '');
assert.equal(price.style.display, 'none');
assert.equal(detailSale.hidden, true);
console.log('PASS: synthetic Publish now recovery, normal sale-only saves and Gallery detail parity');
