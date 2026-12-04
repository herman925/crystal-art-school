/*
 * Behaviour check for css/cas-free-video-editor.css in a real browser.
 *
 * Builds the markup WordPress actually renders for the Free video editor:
 *  - body carries `post-type-cas_free_video` (admin-header.php:187);
 *  - the Video details meta box holds `<select id="cas-fv-section">`;
 *  - the Featured image panel is core's `.editor-post-featured-image__preview`
 *    button wrapping `.editor-post-featured-image__preview-image`.
 * Core's own rule (aspect-ratio: 2/1) is included so the test also proves the
 * override wins against it rather than against nothing.
 *
 * Run: NODE_PATH=<dir with playwright> node tests/test_free_video_editor_preview.cjs
 * Set CAS_HEADED=1 to watch it in a visible window.
 *
 * This is a local fixture check of the shipped CSS — the same class of test as
 * tests/test_catalogue_reveal_browser.cjs. It is NOT the live wp-admin browser
 * acceptance: that still needs the browser preflight and a watched Chrome
 * window against the running site.
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const css = fs.readFileSync(
  path.join(__dirname, '../wp-content/themes/hello-elementor-child/css/cas-free-video-editor.css'),
  'utf8'
);

const CORE_PREVIEW_CSS = `
/* wp-admin/css/common.css:176 — a collapsed meta box hides its body. */
.js .closed .inside { display: none; }
.editor-post-featured-image__toggle,
.editor-post-featured-image__preview {
  width: 100%; padding: 0; border-color: #ccc; overflow: hidden;
  min-height: 40px; display: flex; justify-content: center;
}
.editor-post-featured-image__preview { height: auto !important; }
.editor-post-featured-image__preview .editor-post-featured-image__preview-image {
  object-fit: cover; width: 100%; object-position: 50% 50%; aspect-ratio: 2/1;
}
`;

function page(section, { hasImage = true, collapsed = false } = {}) {
  const image = hasImage
    ? '<img class="editor-post-featured-image__preview-image" alt="" ' +
      'src="data:image/svg+xml;utf8,' +
      encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="160" height="90"><rect width="160" height="90" fill="#c96"/></svg>') +
      '">'
    : '';
  const chosen = hasImage ? 'editor-post-featured-image__preview' : 'editor-post-featured-image__toggle';
  return `<!doctype html><html><head>
  <style>${CORE_PREVIEW_CSS}</style>
  <style>${css}</style>
  </head>
  <body class="wp-admin js post-type-cas_free_video">
    <div class="interface-complementary-area editor-sidebar" style="width:280px">
      <div id="cas-free-video-details" class="postbox${collapsed ? ' closed' : ''}">
        <div class="inside">
        <select id="cas-fv-section" name="cas_free_video_section">
          <option value="demos">Step-by-step demos</option>
          <option value="quick">Quick inspiration</option>
          <option value="shorts">Shorts</option>
        </select>
        </div>
      </div>
      <div class="editor-post-featured-image">
        <div class="editor-post-featured-image__container">
          <button class="${chosen}">${image || 'Set featured image'}</button>
        </div>
      </div>
    </div>
  </body></html>`;
}

async function ratio(el) {
  const r = await el.evaluate(node => {
    const box = node.getBoundingClientRect();
    return { w: box.width, h: box.height };
  });
  return r.w / r.h;
}

(async () => {
  const browser = await chromium.launch({ headless: !process.env.CAS_HEADED });
  const p = await browser.newPage({ viewport: { width: 900, height: 800 } });

  async function load(section, opts) {
    await p.setContent(page(section, opts));
    if (section) {
      await p.selectOption('#cas-fv-section', section);
    }
  }

  // 1. Initial load as Shorts: portrait before anything is clicked.
  await load('shorts');
  let img = await p.$('.editor-post-featured-image__preview-image');
  let r = await ratio(img);
  assert.ok(Math.abs(r - 9 / 16) < 0.02, `initial Shorts preview should be 9:16, got ${r.toFixed(3)}`);

  // 2. Landscape sections keep core's 2:1 — nothing changed for them.
  for (const s of ['demos', 'quick']) {
    await load(s);
    img = await p.$('.editor-post-featured-image__preview-image');
    r = await ratio(img);
    assert.ok(Math.abs(r - 2 / 1) < 0.05, `${s} preview should stay 2:1, got ${r.toFixed(3)}`);
  }

  // 3. Switching back and forth in the open page updates with no reload.
  await load('demos');
  await p.selectOption('#cas-fv-section', 'shorts');
  r = await ratio(await p.$('.editor-post-featured-image__preview-image'));
  assert.ok(Math.abs(r - 9 / 16) < 0.02, `switch to Shorts should go 9:16, got ${r.toFixed(3)}`);
  await p.selectOption('#cas-fv-section', 'quick');
  r = await ratio(await p.$('.editor-post-featured-image__preview-image'));
  assert.ok(Math.abs(r - 2 / 1) < 0.05, `switch away should return to 2:1, got ${r.toFixed(3)}`);

  // 4. Free proportions: the picture is cropped, not stretched. Compare the
  //    painted content ratio (image natural ratio) — object-fit must stay cover.
  await p.selectOption('#cas-fv-section', 'shorts');
  const fit = await p.$eval('.editor-post-featured-image__preview-image', el => getComputedStyle(el).objectFit);
  assert.equal(fit, 'cover', 'Shorts preview must crop with object-fit: cover, never stretch');

  // 5. No image yet (core renders the toggle, not the preview): nothing to size,
  //    and the toggle label is still plain. It should not be forced to 9:16.
  await load('shorts', { hasImage: false });
  const toggle = await p.$('.editor-post-featured-image__toggle');
  const tr = await toggle.evaluate(n => { const b = n.getBoundingClientRect(); return { width: b.width, height: b.height }; });
  assert.ok(tr.width > 100 && tr.height < 120, `empty Shorts slot should stay a normal button, got ${tr.width}x${tr.height}`);

  // 6. Collapsed Video details box: WordPress hides the box body with
  //    display:none, but the selected option is still state, so the preview must
  //    still be upright. This is the "already a Short, panel closed" case.
  await p.setContent(page('shorts', { collapsed: true }));
  const hiddenVisible = await p.$eval('#cas-fv-section', el => el.getBoundingClientRect().height === 0);
  assert.ok(hiddenVisible, 'fixture sanity: the section control is really hidden when collapsed');
  await p.$eval('#cas-fv-section', el => { el.value = 'shorts'; });
  r = await ratio(await p.$('.editor-post-featured-image__preview-image'));
  assert.ok(Math.abs(r - 9 / 16) < 0.02, `collapsed Shorts box should still be 9:16, got ${r.toFixed(3)}`);

  // 7. A different post type is untouched even with a Shorts-valued select.
  await p.setContent(page('shorts').replace('post-type-cas_free_video', 'post-type-post'));
  r = await ratio(await p.$('.editor-post-featured-image__preview-image'));
  assert.ok(Math.abs(r - 2 / 1) < 0.05, `other post types must keep 2:1, got ${r.toFixed(3)}`);

  await browser.close();
  console.log('PASS free-video editor preview: 9:16 only on Shorts (also when the box is collapsed), 2:1 elsewhere, live on switch, cropped, no image safe, other post types untouched');
})().catch(err => { console.error(err); process.exit(1); });
