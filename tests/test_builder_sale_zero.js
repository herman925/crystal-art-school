const fs = require('node:fs'), vm = require('node:vm'), assert = require('node:assert/strict');
class Input {
  constructor() { this.listeners = {}; this.checked = false; }
  get value() { return this._value || ''; }
  set value(v) { this._value = v; }
  dispatchEvent() {}
  setAttribute() {}
  addEventListener(type, fn) { this.listeners[type] = fn; }
}
const field = new Input(), sale = new Input(), regular = new Input();
const paid = new Input(), free = new Input();
const sample = process.argv[2] === '--transition' ? JSON.parse(fs.readFileSync(0, 'utf8')) : null;
field.value = JSON.stringify(sample ? sample.form : { on: '0', amount: '', version: 'current' });
sale.matches = () => true;
let control, tick, inputEvent;
const row = { classList: { add() {} }, contains: node => node === free || node === paid, appendChild: node => { control = node; node.parentElement = row; } };
sale.parentElement = row;
paid.parentElement = row; free.parentElement = row;
const document = {
  body: {},
  querySelector: selector => selector.includes('_cas_builder_sale') ? field : selector.includes('course_sale_price') ? sale : selector.includes('value="paid"') ? paid : selector.includes('value="free"') ? free : regular,
  addEventListener: (type, fn) => { if (type === 'input') inputEvent = fn; },
  createElement: tag => tag === 'input' ? new Input() : {
    append(...nodes) { this.children = nodes; },
    querySelector() { return this.children[0]; },
    remove() { this.previousElementSibling = null; }
  }
};
const window = { casBuilderSale: { value: field.value }, Tutor: { CourseBuilder: { Basic: { registerField() {} } } }, addEventListener() {} };
vm.runInNewContext(sample ? sample.script : fs.readFileSync(require('node:path').join(__dirname, '../wp-content/themes/hello-elementor-child/js/cas-builder-sale.js'), 'utf8'), {
  window, document, HTMLInputElement: Input, Event: class {}, setInterval: fn => { tick = fn; return 1; }, clearInterval() {}, setTimeout() {}
});
sale.value = '0'; tick(); // Tutor normalizes an absent native price to numeric zero.
const blankSwitch = control.querySelector('input');
if (sample) {
  if (sample.entered) {
    sale.value = sample.amount;
    inputEvent({ target: sale });
  }
  blankSwitch.checked = sample.on; blankSwitch.listeners.change();
  process.stdout.write(field.value);
  return;
}
blankSwitch.checked = true; blankSwitch.listeners.change();
assert.equal(JSON.parse(field.value).amount, '', 'Turning On sale on must wait for an explicit amount.');
sale.value = ''; blankSwitch.listeners.change();
assert.equal(JSON.parse(field.value).amount, '');
sale.value = '0'; inputEvent({ target: sale });
sale.value = '0.00'; tick(); // A controlled numeric reformat retains the user's input intent.
assert.equal(JSON.parse(field.value).zeroEntered, true);
sale.value = ''; tick(); // Tutor's controlled input renders zero as empty.
const toggle = control.querySelector('input'); toggle.checked = true; toggle.listeners.change();
assert.equal(Number(JSON.parse(field.value).amount), 0);
assert.equal(JSON.parse(field.value).on, '1');
assert.equal(JSON.parse(field.value).zeroEntered, true);
assert.equal(JSON.parse(field.value).version, 'input:current');
field.value = JSON.stringify({ on: '1', amount: '0.00', version: 'saved' }); tick();
assert.equal(JSON.parse(field.value).amount, '0.00');
sale.value = ''; inputEvent({ target: sale });
assert.equal(JSON.parse(field.value).amount, '', 'An explicit clear must remain blank.');
assert.equal(JSON.parse(field.value).zeroEntered, false);
sale.value = '1.25'; inputEvent({ target: sale });
assert.equal(JSON.parse(field.value).amount, '1.25');
console.log('Builder zero input: explicit zero survives controlled rendering and toggling; blank/positive input remains distinct.');
