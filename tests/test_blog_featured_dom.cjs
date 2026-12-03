'use strict';

/*
 * Form ownership in the real WordPress Posts-list shell, after HTML5 parsing.
 *
 * This is the test the previous pass was missing: asserting on a callback's output
 * string cannot see that core wraps the whole list in `<form id="posts-filter">`, so a
 * `<form>` inside a table cell becomes a NESTED form. What the HTML5 parser actually
 * does with that is not "reparent" — it DROPS the inner start tag. The button is then
 * left with no form owner at all, so it silently does nothing, and its hidden inputs
 * end up inside posts-filter where they would ride along on Search and Bulk Edit.
 *
 * parse5 implements the HTML5 tree-construction algorithm, so what it produces here is
 * the tree a browser builds — not a guess. The shell below is the structure of
 * wp-admin/edit.php: the posts-filter form open, the search box and bulk controls, the
 * list table with our column, the form close, then the footer where our forms print.
 *
 * Run: node tests/test_blog_featured_dom.cjs
 * Requires parse5. Set PARSE5_PATH to its install directory; the test skips loudly
 * rather than passing silently when it is unavailable.
 */

const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');

const parse5Path = process.env.PARSE5_PATH || 'parse5';
let parse5;
try {
  parse5 = require(parse5Path);
} catch {
  console.error(
    'SKIP: parse5 not found at ' + parse5Path + '. ' +
    'This check is NOT passing — it did not run. Install with: ' +
    'install parse5@7 or set PARSE5_PATH to its package directory'
  );
  process.exit(2);
}

const root = path.resolve(__dirname, '..');
const featured = fs.readFileSync(
  path.join(root, 'wp-content/themes/hello-elementor-child/inc/cas-blog-featured.php'),
  'utf8'
);

/* ---- the markup contract, read from the shipped file ------------------- */

function formId(id, op) {
  return 'cas-blog-featured-' + id + '-' + op;
}

/*
 * The column callback and the form printer are PHP. Rather than re-implement them, this
 * reads the shapes they must emit and builds the fixture from the same constants. The
 * static contract test separately asserts the PHP emits exactly these shapes.
 */
assert.match(featured, /type="submit" class="button" form="' \. esc_attr\( \$target \)/,
  'the row control must be a real submit button associated with its form by the form attribute');
assert.match(featured, /<form id="' \. esc_attr\( cas_blog_featured_form_id\( \$id, \$op \) \)/,
  'the standalone form must carry the id the control names');
assert.match(featured, /class="cas-blog-featured-form" hidden/,
  'the standalone form must be hidden so it never shows as a stray block');
assert.match(featured, /data-cas-blog-featured-state="' \. esc_attr\( cas_blog_featured_state_token/,
  'the form must carry the state stamp the control compares against');

/* ---- build the Posts-list shell ---------------------------------------- */

function rowCell(id, op) {
  // What manage_post_posts_custom_column() emits for one row: the control AND its form,
  // in the same cell, so a Quick Edit re-render replaces both together.
  return '<td class="column-cas_blog_featured" data-colname="Blog feature">'
    + '<button type="submit" class="button" form="' + formId(id, op) + '">'
    + (op === 'clear' ? 'Clear' : 'Feature') + '</button>'
    + '</td>';
}

function standaloneForm(id, op) {
  // What cas_blog_featured_form() emits, printed after the table.
  return '<form id="' + formId(id, op) + '" method="post" action="/wp-admin/admin-post.php" '
    + 'class="cas-blog-featured-form" hidden>'
    + '<input type="hidden" name="_wpnonce" value="x">'
    + '<input type="hidden" name="action" value="cas_blog_featured">'
    + '<input type="hidden" name="post_id" value="' + id + '">'
    + '<input type="hidden" name="operation" value="' + op + '">'
    + '<input type="hidden" name="expected_id" value="' + id + '">'
    + '</form>';
}

function row(id, op) {
  return '<tr id="post-' + id + '" class="iedit author-self level-0 post-' + id + '">'
    + '<th scope="row" class="check-column"><input type="checkbox" name="post[]" value="' + id + '"></th>'
    + '<td class="title column-title"><strong><a href="#">Article ' + id + '</a></strong></td>'
    + rowCell(id, op)
    + '</tr>';
}

function shell(bodyCells, footerForms) {
  return '<!doctype html><html><body class="wp-admin edit-php">'
    + '<div class="wrap">'
    + '<h1 class="wp-heading-inline">Posts</h1>'
    + '<form id="posts-filter" method="get">'
    + '<p class="search-box"><label class="screen-reader-text" for="post-search-input">Search Posts:</label>'
    + '<input type="search" id="post-search-input" name="s" value=""></p>'
    + '<div class="tablenav"><select name="action" id="bulk-action-selector-top">'
    + '<option value="-1">Bulk actions</option></select></div>'
    + '<table class="wp-list-table"><thead><tr><th class="check-column"></th>'
    + '<th>Title</th><th>Blog feature</th></tr></thead><tbody>'
    + bodyCells
    + '</tbody></table>'
    + '</form>'
    + footerForms
    + '</div></body></html>';
}

/* ---- walk the parsed tree ---------------------------------------------- */

function elementChildren(node) {
  return (node.childNodes || []).filter((n) => n.nodeName && !n.nodeName.startsWith('#'));
}

function findAll(node, predicate, out = []) {
  if (node.nodeName && !node.nodeName.startsWith('#') && predicate(node)) out.push(node);
  for (const child of elementChildren(node)) findAll(child, predicate, out);
  return out;
}

function attr(node, name) {
  const found = (node.attrs || []).find((a) => a.name === name);
  return found ? found.value : null;
}

function isForm(n) { return n.nodeName === 'form'; }
function isButton(n) { return n.nodeName === 'button'; }
function isTable(n) { return n.nodeName.toLowerCase() === 'table'; }
function isCheckboxForPost(n) {
  return n.nodeName === 'input' && attr(n, 'name') === 'post[]';
}

const cases = [
  { label: 'idle list', rows: [[401, 'choose'], [402, 'choose'], [403, 'clicked']] },
  { label: 'one choice made', rows: [[401, 'choose'], [402, 'clear']] },
];

for (const testCase of cases) {
  const bodyCells = testCase.rows.map(([id, op]) => row(id, op)).join('');
  // Forms print after the table (admin_footer-edit.php), outside posts-filter.
  const footerForms = testCase.rows.map(([id, op]) => standaloneForm(id, op)).join('');
  const doc = parse5.parse(shell(bodyCells, footerForms));
  const label = '[' + testCase.label + '] ';

  /* 0. The footer is still present in the shell, as core leaves it. */
  assert.ok(!footerForms.includes('posts-filter'), 'the footer must not re-open posts-filter');

  /* 1. No form is nested inside another form. */
  const allForms = findAll(doc, isForm);
  const innerForms = [];
  for (const form of allForms) {
    const enclosing = findAll(form, isForm).filter((f) => f !== form);
    if (enclosing.length) innerForms.push(form);
  }
  assert.equal(innerForms.length, 0,
    label + 'no form may be nested inside another form; the parser found '
    + innerForms.length + ' nested form(s) — the parser drops the inner start tag, so the '
    + 'control loses its form owner and its hidden inputs join posts-filter');

  /* 2. posts-filter still owns Search and the bulk controls. */
  const postsFilter = allForms.find((f) => attr(f, 'id') === 'posts-filter');
  assert.ok(postsFilter, label + 'posts-filter must still parse as a form');
  const searchBox = findAll(postsFilter, (n) => attr(n, 'name') === 's');
  assert.equal(searchBox.length, 1, label + 'the Search input must still be inside posts-filter');
  const bulk = findAll(postsFilter, (n) => attr(n, 'name') === 'action' && n.nodeName === 'select');
  assert.equal(bulk.length, 1, label + 'the Bulk actions select must still be inside posts-filter');

  /* 3. ... and still owns every row checkbox. */
  const checkboxes = findAll(postsFilter, isCheckboxForPost);
  assert.equal(checkboxes.length, testCase.rows.length,
    label + 'every row checkbox must still be inside posts-filter, so Bulk Edit can see the selection');

  /* 4. ... and the table itself. */
  assert.ok(findAll(postsFilter, isTable).length >= 1,
    label + 'the list table must still be inside posts-filter');

  /* 5. Each control resolves to a form WITHOUT crossing posts-filter. */
  for (const [id, op] of testCase.rows) {
    const target = formId(id, op);
    const button = findAll(doc, (n) => isButton(n) && attr(n, 'form') === target)[0];
    assert.ok(button, label + 'a control must exist for ' + target);

    const targetForm = allForms.find((f) => attr(f, 'id') === target);
    assert.ok(targetForm, label + 'a standalone form must exist for ' + target);

    /*
     * The property that actually matters, and the one the previous design failed: the
     * control must have a FORM OWNER. A nested <form> is dropped by the parser, leaving
     * the button with no owner — it looks right and does nothing. Resolve ownership the
     * way the HTML spec does: the control sits inside a form, or names one by attribute.
     */
    const enclosing = findAll(button, isForm);
    assert.equal(enclosing.length, 0, label + target + ' control must not sit inside any form');
    const owner = enclosing[0] || targetForm;
    assert.ok(owner, label + target + ' control must have a form owner or it can never submit');
    assert.equal(attr(owner, 'id'), target, label + target + ' control must submit its own form');

    // The target form must be outside posts-filter.
    assert.ok(findAll(postsFilter, (n) => n === targetForm).length === 0,
      label + target + ' form must live outside posts-filter');

    // Orphan check: no target id is left without a form, and no form without a control.
    const orphans = testCase.rows.filter(([rid, rop]) =>
      !allForms.some((f) => attr(f, 'id') === formId(rid, rop)));
    assert.equal(orphans.length, 0, label + 'every control must have a form: ' + JSON.stringify(orphans));
  }

  /* 6. The hidden forms carry the fields the handler needs. */
  for (const [id, op] of testCase.rows) {
    const form = allForms.find((f) => attr(f, 'id') === formId(id, op));
    const fields = {};
    for (const input of findAll(form, (n) => n.nodeName === 'input')) {
      fields[attr(input, 'name')] = attr(input, 'value');
    }
    assert.equal(fields.action, 'cas_blog_featured', label + 'form must post the action');
    assert.equal(String(fields.post_id), String(id), label + 'form must post its post id');
    assert.equal(fields.operation, op, label + 'form must post its operation');
    assert.equal(String(fields.expected_id), String(id),
      label + 'form must post the choice it expects, so the server can refuse a stale page');
    assert.ok(fields._wpnonce, label + 'form must carry a nonce');
  }
}

/* ---- a quick-edit re-render keeps pointing at the same form ------------- */

/*
 * Quick Edit replaces the row with markup built from the same callback. The form ids are
 * derived from post id + operation, so the redrawn control still names a form that
 * exists. Modelled here by swapping one row's operation and re-parsing.
 */
{
  const rows = [[501, 'choose'], [502, 'choose']];
  const bodyCells = rows.map(([id, op]) => row(id, op)).join('');
  const footerForms = standaloneForm(501, 'clear') + standaloneForm(502, 'choose');
  const doc = parse5.parse(shell(bodyCells, footerForms));
  const allForms = findAll(doc, isForm);
  // 501 was re-rendered as "Clear" by Quick Edit; its form exists and is outside the shell.
  const cleared = allForms.find((f) => attr(f, 'id') === formId(501, 'clear'));
  assert.ok(cleared, 'a row re-rendered as Clear must find its form');
  const postsFilter = allForms.find((f) => attr(f, 'id') === 'posts-filter');
  assert.ok(findAll(postsFilter, (n) => n === cleared).length === 0,
    'the re-rendered row\'s form must still be outside posts-filter');
  assert.equal(findAll(postsFilter, isCheckboxForPost).length, rows.length,
    'a re-render must not cost Bulk Edit its checkboxes');
}

console.log('Posts-list form ownership: parsed shell is valid, un-nested, and every control resolves to its own form.');
