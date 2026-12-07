/* Check Tutor extension registration and the public cover reveal without Chrome. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const courseFields = new Map(), lessonFields = new Map();
const editor = (fields) => ({registerField(slot, field) { fields.set(field.name, {slot, ...field}); }, registerContent() {}});
const Tutor = {CourseBuilder: {Basic: editor(courseFields), Curriculum: {Lesson: editor(lessonFields)}}};
vm.runInNewContext(fs.readFileSync('wp-content/plugins/cas-bunny-uploader/assets/editor.js', 'utf8'), {
  window: {Tutor, casBunnyEditor: {coverHelp: "Highlights cover guidance"}}, Tutor, wp: {element: {createElement() {}}},
});
const cover = courseFields.get('_cas_bunny_course_cover');
assert.equal(cover.slot, 'after_settings');
assert.equal(cover.type, 'image');
assert.equal(cover.defaultValue, null);
assert.equal(cover.helpText, "Highlights cover guidance");
assert.equal(courseFields.get('_cas_bunny_course_edit').type, 'text');
assert.deepEqual([...lessonFields.keys()], ['_cas_bunny_edit']);

const publicScript = fs.readFileSync('wp-content/themes/hello-elementor-child/js/cas-courses.js', 'utf8');
for (const gateShown of [true, false]) {
  let clicked, focused;
  const reveal = {hidden: true, addEventListener(name, fn) { assert.equal(name, 'click'); clicked = fn; }};
  const player = {focus() { focused = 'player'; }};
  const gate = {focus() { focused = 'privacy'; }};
  const classes = new Set();
  const highlight = {
    classList: {add(name) { classes.add(name); }, remove(name) { classes.delete(name); }},
    querySelector(selector) {
      if (selector === '.co-hl-reveal') return reveal;
      if (selector === '.cas-media-choice button') return gateShown ? gate : null;
      if (selector === 'iframe, video') return player;
      throw Error('Unexpected query: ' + selector);
    },
  };
  vm.runInNewContext(publicScript, {window: {casCourses: {}}, document: {getElementById(id) { return id === 'co-highlight' ? highlight : null; }, querySelector() { return null; }, addEventListener() {}}});
  assert.equal(reveal.hidden, false);
  assert(classes.has('cover-ready'));
  clicked();
  assert.equal(reveal.hidden, true);
  assert(!classes.has('cover-ready'));
  assert.equal(focused, gateShown ? 'privacy' : 'player');
}
console.log('PASS: Tutor course-only image field and cover reveal with and without video consent');
