/* Non-browser contract test for Tutor Lesson modal Add Media hiding in cas-builder-layout.css. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const cssPath = path.resolve(__dirname, '../wp-content/themes/hello-elementor-child/css/cas-builder-layout.css');
const css = fs.readFileSync(cssPath, 'utf8');
const withoutComments = css.replace(/\/\*[\s\S]*?\*\//g, '');

function splitTopLevel(text) {
  const parts = [];
  let start = 0;
  let parenDepth = 0;
  let bracketDepth = 0;
  let quote = '';
  for (let i = 0; i < text.length; i++) {
    const ch = text[i];
    if (quote) {
      if (ch === '\\') { i++; continue; }
      if (ch === quote) quote = '';
      continue;
    }
    if (ch === '"' || ch === "'") quote = ch;
    else if (ch === '(') parenDepth++;
    else if (ch === ')') parenDepth--;
    else if (ch === '[') bracketDepth++;
    else if (ch === ']') bracketDepth--;
    else if (ch === ',' && parenDepth === 0 && bracketDepth === 0) {
      const part = text.slice(start, i).trim();
      if (part) parts.push(part);
      start = i + 1;
    }
  }
  const tail = text.slice(start).trim();
  if (tail) parts.push(tail);
  return parts;
}

// Find every rule mentioning .wp-media-buttons and verify strict Tutor Course Builder scoping.
const rules = [];
const rulePattern = /([^{}]+)\{([^{}]*)\}/g;
let match;
while ((match = rulePattern.exec(withoutComments)) !== null) {
  const selectors = splitTopLevel(match[1]);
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
assert.match(
  lessonSelector.selector,
  /^body:has\(#tutor-course-builder\)\s+\[data-cy="tutor-modal"\]:has\(([^)]+)\)\s+\.wp-media-buttons$/,
  'Lesson modal hiding must be scoped to body:has(#tutor-course-builder) [data-cy="tutor-modal"]:has(...) .wp-media-buttons'
);

const hasMatch = lessonSelector.selector.match(/\[data-cy="tutor-modal"\]:has\(([^)]+)\)/);
const lessonMarkers = splitTopLevel(hasMatch[1]);
assert.deepEqual(
  lessonMarkers,
  [
    'input[name="_cas_lesson_span"]',
    'input[name="_cas_bunny_edit"]',
    'input[name="lesson_preview"]',
    '[data-cy="save-lesson"]',
  ],
  'Lesson modal selector must match both clean (unedited) and dirty Lesson modals'
);

for (const forbidden of ['save-assignment', 'total_mark', 'pass_mark', 'save-quiz', 'quiz-next', 'save-quiz-title']) {
  assert.ok(!lessonSelector.selector.includes(forbidden), `Non-lesson modal marker must not be hidden: ${forbidden}`);
}
assert.ok(!withoutComments.includes('#postdivrich'), 'Ordinary WordPress editors must not be targeted');

// Confirm cas-builder-layout.css is only enqueued inside tutor_course_builder_footer with filemtime cache-busting.
const courseSingle = fs.readFileSync(
  path.resolve(__dirname, '../wp-content/themes/hello-elementor-child/inc/cas-course-single.php'),
  'utf8'
);
const footerStart = courseSingle.indexOf("add_action( 'tutor_course_builder_footer'");
const enqueueMatches = courseSingle.match(/wp_enqueue_style\(\s*'cas-builder-layout'/g) || [];
assert.equal(enqueueMatches.length, 1, 'cas-builder-layout.css must be enqueued in exactly one place');
const enqueuePos = courseSingle.indexOf("wp_enqueue_style( 'cas-builder-layout'");
assert.ok(footerStart > 0 && enqueuePos > footerStart, 'cas-builder-layout.css must only enqueue on tutor_course_builder_footer');
assert.match(
  courseSingle,
  /wp_enqueue_style\(\s*'cas-builder-layout'[^\n;]*filemtime\(\s*\$dir\s*\.\s*'\/css\/cas-builder-layout\.css'\s*\)/,
  'cas-builder-layout.css must use filemtime cache-busting'
);

// Confirm cas-image-help.js also uses filemtime cache-busting.
const imageHelpPhp = fs.readFileSync(
  path.resolve(__dirname, '../wp-content/themes/hello-elementor-child/inc/cas-image-help.php'),
  'utf8'
);
assert.match(
  imageHelpPhp,
  /wp_enqueue_script\(\s*'cas-image-help'[^\n;]*filemtime\(\s*\$dir\s*\.\s*'\/js\/cas-image-help\.js'\s*\)/,
  'cas-image-help.js must use filemtime cache-busting'
);

console.log('PASS: cas-builder-layout.css hides .wp-media-buttons only in Course Description and clean/dirty Tutor Lesson modals');
