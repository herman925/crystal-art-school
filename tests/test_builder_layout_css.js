/* Non-browser contract test for Tutor Lesson modal Add Media hiding in cas-builder-layout.css. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const cssPath = path.resolve(__dirname, '../wp-content/themes/hello-elementor-child/css/cas-builder-layout.css');
const css = fs.readFileSync(cssPath, 'utf8');
const withoutComments = css.replace(/\/\*[\s\S]*?\*\//g, '');

// Find every rule mentioning .wp-media-buttons and verify strict Tutor Course Builder scoping.
const rules = [];
const rulePattern = /([^{}]+)\{([^{}]*)\}/g;
let match;
while ((match = rulePattern.exec(withoutComments)) !== null) {
  const selectors = match[1].split(',').map(s => s.trim()).filter(Boolean);
  const body = match[2].trim();
  for (const selector of selectors) {
    if (selector.includes('.wp-media-buttons')) {
      rules.push({ selector, body });
    }
  }
}

assert.equal(rules.length, 2, 'Expected exactly two .wp-media-buttons hiding selectors (Course Description and Lesson modal)');
for (const { selector, body } of rules) {
  assert.match(body, /\bdisplay\s*:\s*none\b/, `Expected display:none for ${selector}`);
  assert.ok(selector.includes('#tutor-course-builder'), `Selector must be scoped to #tutor-course-builder: ${selector}`);
}

const courseSelector = rules.find(r => r.selector.includes('post_excerpt'));
assert.ok(courseSelector, 'Course Description .wp-media-buttons hiding selector must remain intact');

const lessonSelector = rules.find(r => r.selector.includes('[data-cy="tutor-modal"]'));
assert.ok(lessonSelector, 'Lesson modal .wp-media-buttons hiding selector must exist');
assert.ok(lessonSelector.selector.includes(':has([data-cy="save-lesson"])'), 'Lesson modal hiding must be scoped specifically to [data-cy="save-lesson"]');
assert.ok(!lessonSelector.selector.includes('save-assignment'), 'Assignment modal must not be hidden');
assert.ok(!withoutComments.includes('#postdivrich'), 'Ordinary WordPress editors must not be targeted');

// Also confirm cas-builder-layout.css is only enqueued inside tutor_course_builder_footer.
const courseSingle = fs.readFileSync(
  path.resolve(__dirname, '../wp-content/themes/hello-elementor-child/inc/cas-course-single.php'),
  'utf8'
);
const footerStart = courseSingle.indexOf("add_action( 'tutor_course_builder_footer'");
const enqueueMatches = courseSingle.match(/wp_enqueue_style\(\s*'cas-builder-layout'/g) || [];
assert.equal(enqueueMatches.length, 1, 'cas-builder-layout.css must be enqueued in exactly one place');
const enqueuePos = courseSingle.indexOf("wp_enqueue_style( 'cas-builder-layout'");
assert.ok(footerStart > 0 && enqueuePos > footerStart, 'cas-builder-layout.css must only enqueue on tutor_course_builder_footer');

console.log('PASS: cas-builder-layout.css hides .wp-media-buttons only in Course Description and Tutor Lesson modal');
