/* Use an existing jsdom installation, with no browser, WordPress, or vendor JS execution. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {JSDOM} = require(process.env.CAS_TEST_JSDOM || 'jsdom');
const source = fs.readFileSync('wp-content/themes/hello-elementor-child/js/cas-image-help.js', 'utf8');
const settle = (window) => new Promise(resolve => window.setTimeout(resolve, 0));
const tip = '.cas-image-help';
const field = (name, id, extra = '') => `<div data-cy="form-field-wrapper"><div><div><label for="${id}">${name}</label>${extra}</div><div><div><button data-cy="upload-media">Upload Image</button></div></div></div></div>`;
const icon = '<div class="vendor"><svg role="presentation"><path d="M2.917 10A7.09 7.09"/></svg></div>';
const editor = id => `<div id="wp-${id}-wrap" class="wp-editor-wrap"><div class="wp-editor-tools"><div class="wp-media-buttons"><button class="insert-media">Add Media</button></div></div><div class="wp-editor-container"><textarea id="${id}" data-cy="tutor-tinymce"></textarea></div></div>`;
const legacy = (id, type, label) => `<div class="elementor-control-${id} elementor-control-type-${type}"><div class="elementor-control-content"><div class="elementor-control-field"><span class="elementor-control-title">${label}</span>${type === 'media' ? '<div class="elementor-control-media-upload-button"></div><div class="elementor-control-media__replace" data-media-type="image"></div>' : '<button class="elementor-control-gallery-add">Add</button>'}</div></div></div>`;

(async () => {
  const {window} = new JSDOM(`<body class="wp-admin"><div id="tutor-course-builder">${field('Gallery One','a',icon)}${editor('course')}</div><div data-cy="tutor-modal"><button data-cy="save-lesson"></button>${field('Featured Image','b')}${editor('lesson')}</div><aside id="elementor-panel"></aside></body>`, {runScripts:'outside-only'});
  const doc = window.document;
  const $ = selector => doc.querySelector(selector);
  const text = selector => $(`${selector} ${tip} > span`)?.textContent;
  window.casCoursePhotoFields = [{name:'g1',type:'image',label:'Gallery One',helpText:'First photo'}, {name:'g2',type:'image',label:'Gallery Two',helpText:'Second photo'}];
  window.casTutorImageHelp = {inline:'Inline guidance',lesson:'Lesson cover','course-card':'Course card'};
  window.casElementorImageHelp = {fields:{image:'Inline image',wp_gallery:'Gallery shapes',background_image:'Background crop'}, selectImage:'Select image',upload:'Upload',insertUrl:'Insert from URL',atomic:'Atomic image'};
  Object.assign(window.casTutorImageHelp, {attachmentButton:'Upload Attachment',attachmentsLabel:'Attachments',exerciseFilesLabel:'Exercise Files','lesson-files':'Lesson reference','assignment-files':'Teacher references','course-files':'Course download','quiz-answer':'Quiz answer','quiz-base':'Quiz base','quiz-puzzle':'Puzzle source'});
  window.casStudentAssignmentImageHelp = {text:'Learner submission'};
  Object.assign(window.casElementorImageHelp, {backgroundOverlayLabel:'Background Overlay',background:'Responsive overlay',videoPlaylist:{thumbnail:'Playlist thumbnail'}});
  const emptyFiles = '<button type="button">Upload Attachment</button>';
  const populatedFiles = '<div><div><button type="button">Remove</button></div><div><button type="button" data-cy="upload-media">Upload Attachment</button></div></div>';
  const attachment = (name, id) => `<div data-cy="form-field-wrapper"><div>${name ? `<div><label for="${id}">${name}</label></div>` : ''}<div class="files">${emptyFiles}</div></div></div>`;
  $('#tutor-course-builder').insertAdjacentHTML('beforeend', `<div id="course-step1-cover">${field('Course Card Cover','course-card-cover')}</div><div id="additional"><div>Attachments</div>${attachment('', '')}</div><div id="other"><div>Other files</div>${attachment('', '')}</div>`);
  $('[data-cy="tutor-modal"]').insertAdjacentHTML('beforeend', `<div id="exercise">${attachment('Exercise Files','exercise-files')}</div><div id="other-lesson">${attachment('Attachments','unrelated-files')}</div>`);
  doc.body.insertAdjacentHTML('beforeend', `<div id="dirty-lesson-renamed" data-cy="tutor-modal"><button data-cy="save-lesson"></button><div id="dirty-lesson-cover-renamed">${field('Course Card Cover','dirty-lesson-cover-id')}</div></div><div id="assignment" data-cy="tutor-modal"><button data-cy="save-assignment"></button><div id="assignment-cover">${field('Course Card Cover','assignment-cover-id')}</div><div id="assignment-files">${attachment('Attachments','teacher-files')}</div>${editor('assignment-body')}</div><div id="clean-lesson" data-cy="tutor-modal"><input type="number" name="_cas_lesson_span" value="1"><div id="clean-lesson-cover">${field('Featured Image','clean-lesson-b')}</div><div id="clean-lesson-cover-renamed">${field('Course Card Cover','clean-lesson-cover-id')}</div><div id="clean-exercise">${attachment('Exercise Files','clean-exercise-files')}</div><div id="clean-other-lesson">${attachment('Attachments','clean-unrelated-files')}</div>${editor('clean-lesson-body')}</div><div id="clean-assignment" data-cy="tutor-modal"><input type="number" name="total_mark" value="10"><div id="clean-assignment-files">${attachment('Attachments','clean-teacher-files')}</div>${editor('clean-assignment-body')}</div><form id="tutor-assignment-submit-form"><div class="tutor-assignment-file-uploader"><input type="file" name="attached_assignment_files" id="attached_assignment_files" class="tutor-file-uploader-input"></div></form>`);
  window.eval(source);
  assert.equal(text('#wp-course-wrap'), 'Inline guidance');
  assert.equal(text('#wp-lesson-wrap'), undefined, 'hidden dirty Lesson modal Add Media must not receive Insert media help');
  assert.equal(text('#wp-clean-lesson-body-wrap'), undefined, 'hidden clean Lesson modal Add Media must not receive Insert media help');
  assert.equal(text('#wp-assignment-body-wrap'), 'Inline guidance', 'dirty Assignment modal Add Media keeps Insert media help');
  assert.equal(text('#wp-clean-assignment-body-wrap'), 'Inline guidance', 'clean Assignment modal Add Media keeps Insert media help');
  assert.equal(text('#course-step1-cover'), 'Course card', 'Course Step 1 Course Card Cover keeps course-card guidance');
  assert.equal(doc.querySelectorAll(`#course-step1-cover ${tip}`).length, 1);
  assert.equal(text('[data-cy="tutor-modal"] [data-cy="form-field-wrapper"]'), 'Lesson cover');
  assert.equal(text('#dirty-lesson-cover-renamed'), 'Lesson cover', 'dirty Lesson modal Course Card Cover receives lesson guidance');
  assert.equal(doc.querySelectorAll(`#dirty-lesson-cover-renamed ${tip}`).length, 1);
  assert.equal(text('#clean-lesson-cover'), 'Lesson cover', 'clean Lesson modal Featured Image receives help immediately');
  assert.equal(text('#clean-lesson-cover-renamed'), 'Lesson cover', 'clean Lesson modal Course Card Cover receives lesson guidance immediately');
  assert.equal(doc.querySelectorAll(`#clean-lesson-cover-renamed ${tip}`).length, 1);
  assert.equal(text('#assignment-cover'), undefined, 'Assignment modal must not receive lesson or course-card cover help');
  assert($('.vendor').classList.contains('cas-image-help-replaced'));
  const attachmentTips = [
    ['#exercise','Lesson reference'],
    ['#clean-exercise','Lesson reference'],
    ['#additional','Course download'],
    ['#assignment-files','Teacher references'],
    ['#clean-assignment-files','Teacher references'],
  ];
  for (const [selector, guidance] of attachmentTips) assert.equal(text(selector), guidance, 'initial empty: ' + selector);
  const heldTips = attachmentTips.map(([selector]) => $(`${selector} ${tip}`));
  for (const markup of [populatedFiles, emptyFiles]) {
    for (const [selector] of attachmentTips) $(`${selector} .files`).innerHTML = markup;
    await settle(window);
    attachmentTips.forEach(([selector, guidance], index) => {
      assert.equal(text(selector), guidance);
      assert.equal(doc.querySelectorAll(`${selector} ${tip}`).length, 1);
      assert.equal($(`${selector} ${tip}`), heldTips[index]);
      assert.equal($(`${selector} .files`).innerHTML, markup, 'native state and buttons untouched');
    });
  }
  assert.equal(text('#other'), undefined);
  assert.equal(text('#other-lesson'), undefined);
  assert.equal(text('#clean-other-lesson'), undefined);
  // Verify the other clean Lesson markers (_cas_bunny_edit, lesson_preview) and clean Assignment marker (pass_mark).
  for (const marker of ['<input type="hidden" name="_cas_bunny_edit" value="1">', '<input type="checkbox" name="lesson_preview">']) {
    $('#clean-lesson').querySelector('input').outerHTML = marker;
    await settle(window);
    assert.equal(text('#wp-clean-lesson-body-wrap'), undefined, 'clean Lesson modal marker suppresses Insert media help: ' + marker);
    assert.equal(text('#clean-lesson-cover'), 'Lesson cover', 'clean Lesson modal marker enables Featured Image help: ' + marker);
    assert.equal(text('#clean-lesson-cover-renamed'), 'Lesson cover', 'clean Lesson modal marker enables Course Card Cover help: ' + marker);
    assert.equal(doc.querySelectorAll(`#clean-lesson-cover-renamed ${tip}`).length, 1);
    assert.equal(text('#clean-exercise'), 'Lesson reference', 'clean Lesson modal marker enables Exercise Files help: ' + marker);
  }
  $('#clean-assignment').querySelector('input').outerHTML = '<input type="number" name="pass_mark" value="5">';
  await settle(window);
  assert.equal(text('#wp-clean-assignment-body-wrap'), 'Inline guidance', 'clean Assignment pass_mark keeps Insert media help');
  assert.equal(text('#clean-assignment-files'), 'Teacher references', 'clean Assignment pass_mark enables Attachments help');
  assert.equal(text('#tutor-assignment-submit-form'), 'Learner submission');
  const replace = '<div data-cy="media-preview"><img src="sample.jpg"><div><button data-cy="replace-media">Replace Image</button></div></div>';
  doc.body.insertAdjacentHTML('beforeend', `<div id="quiz" data-cy="tutor-modal"><header><button data-cy="quiz-next"></button></header><div id="answer">${replace}<div><input placeholder="Input answer here"></div></div><div id="generic">${replace}</div><div><div><div id="base">${replace}</div></div><div><div class="tutor-draw-image-wrapper"><img src="sample.jpg" alt="Background image for pin area"></div></div></div></div>`);
  await settle(window);
  assert.equal(text('#answer'), 'Quiz answer');
  assert.equal(text('#base'), 'Quiz base');
  assert.equal(text('#generic'), undefined);
  $('#quiz header').innerHTML = '<button data-cy="save-quiz">Save</button>';
  await settle(window);
  assert.equal(text('#answer'), 'Quiz answer');
  $('#quiz').insertAdjacentHTML('beforeend', '<div><div><div id="puzzle"><div><button data-cy="upload-media">Upload Puzzle Image</button><p>Upload the source image that will be split into puzzle pieces.</p></div></div></div></div>');
  await settle(window);
  assert.equal(text('#puzzle'), 'Puzzle source');
  $('#puzzle').innerHTML = replace;
  $('#puzzle').parentElement.insertAdjacentHTML('afterend', '<div><div data-cy="form-field-wrapper"><div><div><label>Difficulty Level</label></div></div></div><div data-cy="form-field-wrapper"><div><div><label>Show Reference Image to Learners</label></div></div></div></div>');
  await settle(window);
  assert.equal(text('#puzzle'), 'Puzzle source');
  assert.equal(text('#generic'), undefined);

  const label = $('#tutor-course-builder label');
  label.firstChild.data = 'Gallery Two';
  label.setAttribute('for','next-id');
  $('.vendor').outerHTML = `<div class="unrelated"><svg><path d="M0"/></svg></div>${icon}`;
  // The exact vendor icon must be adjacent; a different SVG must not be suppressed.
  await settle(window);
  assert.equal(text('#tutor-course-builder [data-cy="form-field-wrapper"]'), 'Second photo');
  assert(!$('.unrelated').classList.contains('cas-image-help-replaced'));
  $('.unrelated').remove();
  await settle(window);
  assert($('.vendor').classList.contains('cas-image-help-replaced'));
  label.firstChild.data = 'Not an image field';
  await settle(window);
  assert.equal($('#tutor-course-builder > [data-cy="form-field-wrapper"]').querySelector(tip), null);
  assert.equal(text('#course-step1-cover'), 'Course card');
  assert(!$('.vendor').classList.contains('cas-image-help-replaced'));
  for (const id of ['course','lesson','clean-lesson-body','assignment-body','clean-assignment-body']) {
    $(`#wp-${id}-wrap`).outerHTML = `<textarea id="${id}" data-cy="tutor-tinymce"></textarea>`;
    await settle(window);
    assert.equal($(`#${id}`).parentElement.querySelector('.wp-media-buttons'), null);
    $(`#${id}`).outerHTML = editor(id);
    await settle(window);
    if (id === 'lesson' || id === 'clean-lesson-body') {
      assert.equal(text(`#wp-${id}-wrap`), undefined);
      assert.equal(doc.querySelectorAll(`#wp-${id}-wrap ${tip}`).length, 0);
    } else {
      assert.equal(text(`#wp-${id}-wrap`), 'Inline guidance');
      assert.equal(doc.querySelectorAll(`#wp-${id}-wrap ${tip}`).length, 1);
    }
  }
  const modal = $('[data-cy="tutor-modal"]');
  const native = doc.createElement('div');
  native.dataset.cy = 'media-preview';
  native.innerHTML = '<div><div><button data-cy="upload-media">Upload Thumbnail</button><p>Upload a thumbnail image for your video</p></div></div>';
  window.casTutorImageHelp['video-poster'] = 'Native poster guidance';
  modal.append(native);
  await settle(window);
  assert.equal(native.querySelector(`${tip} > span`).textContent, 'Native poster guidance');
  native.firstElementChild.firstElementChild.innerHTML = '<button data-cy="upload-media" disabled>Upload Thumbnail</button><p>Upload a thumbnail image for your video</p>';
  await settle(window);
  assert.equal(native.querySelector(tip), null);
  const panel = $('#elementor-panel');
  panel.innerHTML = legacy('image','media','Choose Image');
  await settle(window);
  assert.equal(text('#elementor-panel'), 'Inline image');
  panel.innerHTML = legacy('image','media','Choose Image');
  await settle(window);
  assert.equal(panel.querySelectorAll(tip).length, 1);
  panel.innerHTML = legacy('wp_gallery','gallery','Add Images');
  await settle(window);
  assert.equal(text('#elementor-panel'), 'Gallery shapes');
  panel.innerHTML = legacy('background_image','media','Image');
  await settle(window);
  assert.equal(text('#elementor-panel'), 'Background crop');
  panel.innerHTML = '<div><div class="MuiCard-root"><div><div><button>Select image</button><button>Upload</button><button>Insert from URL</button></div></div></div></div>';
  await settle(window);
  assert.equal(text('#elementor-panel'), 'Atomic image');

  const atomicCard = panel.innerHTML;
  panel.innerHTML = `<div><div><div class="MuiTabs-root"><div class="MuiTabs-scroller"><div role="tablist" aria-label="Background Overlay"><button role="tab" id="tab-7-image">Image</button></div></div></div></div><div role="tabpanel" aria-labelledby="tab-7-image">${atomicCard}</div></div>`;
  await settle(window);
  assert.equal(text('#elementor-panel'), 'Responsive overlay');
  let widget = 'image';
  window.elementor = {getPanelView: () => ({getCurrentPageView: () => ({getOption: () => ({getEditModel: () => ({get: () => widget})})})})};
  panel.innerHTML = `<div id="elementor-panel-page-editor">${legacy('thumbnail','media','Thumbnail')}</div>`;
  await settle(window);
  assert.equal(text('#elementor-panel'), undefined);
  widget = 'video-playlist';
  panel.firstChild.innerHTML = legacy('thumbnail','media','Thumbnail');
  await settle(window);
  assert.equal(text('#elementor-panel'), 'Playlist thumbnail');

  const button = $('#wp-course-wrap .cas-image-help-trigger'), note = button.nextElementSibling;
  const viewport = new window.EventTarget();
  Object.assign(viewport,{offsetLeft:40,offsetTop:30,width:200,height:120});
  Object.defineProperty(window,'visualViewport',{value:viewport});
  button.getBoundingClientRect = () => ({left:190,right:214,top:105,bottom:129});
  for (const [name,value] of Object.entries({offsetWidth:184,offsetHeight:71,scrollHeight:200,clientHeight:71})) Object.defineProperty(note,name,{value});
  assert.equal(button.getAttribute('aria-describedby'),note.id);
  button.focus();
  assert.equal(note.hidden,false);
  button.click();
  assert.equal(note.style.width,'184px');
  assert.equal(note.style.maxHeight,'71px');
  assert.equal(note.style.top,'34px');
  assert.equal(note.style.left,'48px');
  note.dispatchEvent(new window.Event('scroll'));
  assert.equal(note.hidden,false);
  note.focus();
  note.dispatchEvent(new window.KeyboardEvent('keydown',{key:'Escape',bubbles:true,cancelable:true}));
  assert.equal(note.hidden,true);
  assert.equal(doc.activeElement,button);
  button.blur();
  const enter = type => Object.assign(new window.Event('pointerenter'),{pointerType:type});
  button.parentElement.dispatchEvent(enter('touch'));
  assert.equal(note.hidden,true);
  button.parentElement.dispatchEvent(enter('mouse'));
  assert.equal(note.hidden,false);
  button.parentElement.dispatchEvent(new window.Event('pointerleave'));
  assert.equal(note.hidden,true);
  button.click();
  panel.dispatchEvent(new window.Event('pointerdown',{bubbles:true}));
  assert.equal(note.hidden,true);
  await settle(window);

  // Verify Blog block-editor inline image help covers core/image, core/gallery, and core/cover (M3).
  const blockFilters = [];
  const {window: editorWin} = new JSDOM(`<body class="wp-admin"></body>`, {runScripts:'outside-only'});
  editorWin.casEditorImageHelp = {featured:'Featured guidance', media:'Blog inline guidance'};
  editorWin.wp = {
    element: {
      Fragment: Symbol('Fragment'),
      createElement(type, props, ...children) {
        return {type, props: props || {}, children};
      }
    },
    hooks: {
      addFilter(hook, ns, fn) { if (hook === 'editor.BlockEdit') blockFilters.push(fn); }
    }
  };
  editorWin.eval(source);
  assert.equal(blockFilters.length, 1);
  const Wrapped = blockFilters[0](() => null);
  function renderTip(name, isSelected) {
    const out = Wrapped({name, isSelected});
    const tipEl = out.children[1];
    if (!tipEl) return null;
    const host = editorWin.document.createElement('div');
    editorWin.document.body.append(host);
    const rendered = tipEl.type(tipEl.props);
    rendered.props.ref(host);
    return host.querySelector('.cas-image-help');
  }
  for (const name of ['core/image', 'core/gallery', 'core/cover']) {
    const renderedTip = renderTip(name, true);
    assert.ok(renderedTip, `${name} must render ! help when selected`);
    assert.equal(renderedTip.querySelector('.cas-image-help-note').textContent, 'Blog inline guidance');
    assert.equal(renderTip(name, false), null, `${name} must not render ! help when unselected`);
  }
  assert.equal(renderTip('core/paragraph', true), null, 'non-image block must not render ! help');

  console.log('PASS: DOM reconciliation, Tutor toolbar recreation, Elementor lazy/refresh/switch, Blog core/cover help, and accessible help interaction');
})().catch(e => {console.error(e); process.exitCode=1;});
