/* Scoped editorial toggletips. The adjacent note is readable if JS is unavailable. */
(function () {
	'use strict';
	let active, serial = 0;
	const wired = new WeakSet();
	function close() {
		if (!active) return;
		const { button, note } = active;
		active = null;
		if (note.hidePopover && note.isConnected) note.hidePopover();
		note.hidden = true;
		note.removeAttribute('tabindex');
		button.setAttribute('aria-expanded', 'false');
	}
	function position() {
		if (!active) return;
		const { button, note } = active;
		const view = button.ownerDocument.defaultView;
		const viewport = view.visualViewport;
		const x = viewport?.offsetLeft ?? 0, y = viewport?.offsetTop ?? 0;
		const w = viewport?.width ?? button.ownerDocument.documentElement.clientWidth;
		const h = viewport?.height ?? view.innerHeight;
		const rect = button.getBoundingClientRect();
		if (rect.bottom < y || rect.top > y + h || rect.right < x || rect.left > x + w) { close(); return; }
		const above = Math.max(0, rect.top - y), below = Math.max(0, y + h - rect.bottom);
		note.style.width = Math.min(280, Math.max(0, w - 16)) + 'px';
		note.style.maxHeight = Math.max(0, Math.max(above, below) - 4) + 'px';
		const top = note.scrollHeight + 4 > below && above > below;
		// Touching edges give a continuous pointer path even when the panel flips.
		note.style.left = Math.max(x + 8, Math.min(rect.left, x + w - note.offsetWidth - 8)) + 'px';
		note.style.top = (top ? rect.top - note.offsetHeight : rect.bottom) + 'px';
		if (active.pinned && note.scrollHeight > note.clientHeight) note.tabIndex = 0;
		else note.removeAttribute('tabindex');
	}
	function open(button, note) {
		if (active?.button === button) return;
		close();
		active = { button, note, pinned: false };
		note.hidden = false;
		if (note.showPopover) note.showPopover();
		button.setAttribute('aria-expanded', 'true');
		position();
	}
	function enhance(node) {
		if (node.classList.contains('cas-image-help-ready')) return;
		const [button, note] = node.children;
		wire(node.ownerDocument);
		note.setAttribute('role', 'region');
		note.setAttribute('aria-label', button.getAttribute('aria-label'));
		note.id = 'cas-image-help-note-' + (++serial);
		note.hidden = true;
		if (note.showPopover) note.setAttribute('popover', 'manual');
		button.setAttribute('aria-describedby', note.id);
		button.setAttribute('aria-controls', note.id);
		button.setAttribute('aria-expanded', 'false');
		node.classList.add('cas-image-help-ready');
		button.addEventListener('focus', () => open(button, note));
		let hovering = false;
		function maybeClose(next) {
			if (active?.button === button && !node.contains(next) && !hovering && !active.pinned) close();
		}
		node.addEventListener('focusout', ({ relatedTarget }) => {
			if (active?.button === button && !node.contains(relatedTarget)) active.pinned = false;
			maybeClose(relatedTarget);
		});
		button.addEventListener('click', () => {
			if (active?.button === button && active.pinned) { close(); return; }
			open(button, note);
			if (active?.button === button) { active.pinned = true; position(); }
		});
		node.addEventListener('pointerenter', ({ pointerType }) => {
			if (pointerType !== 'touch') { hovering = true; open(button, note); }
		});
		node.addEventListener('pointerleave', () => {
			hovering = false;
			maybeClose(node.ownerDocument.activeElement);
		});
	}
	function make(label, text, doc = document) {
		const node = doc.createElement('span');
		const button = doc.createElement('button');
		const note = doc.createElement('span');
		node.className = 'cas-image-help';
		button.className = 'cas-image-help-trigger'; button.type = 'button'; button.textContent = '!';
		button.setAttribute('aria-label', label + ' image guidance');
		note.className = 'cas-image-help-note'; note.textContent = text;
		node.append(button, note);
		return node;
	}
	function enhanceAll(root) { root.querySelectorAll('.cas-image-help').forEach(enhance); }
	function wire(doc) {
		if (wired.has(doc)) return;
		wired.add(doc);
		doc.addEventListener('keydown', (event) => {
			if (event.key === 'Escape' && active) {
				event.stopImmediatePropagation(); event.preventDefault();
				const { button, note } = active;
				if (doc.activeElement === note) button.focus({ preventScroll: true });
				close();
			}
		}, true);
		doc.addEventListener('pointerdown', (event) => {
			if (active && !active.button.parentNode.contains(event.target)) close();
		});
		const view = doc.defaultView;
		view.addEventListener('resize', position);
		view.addEventListener('scroll', (event) => { if (event.target !== active?.note) position(); }, true);
		view.visualViewport?.addEventListener('resize', position);
		view.visualViewport?.addEventListener('scroll', position);
	}
	wire(document);

	// Reconcile only our own tips. A reused host can acquire a different field or label.
	function reconcile(kind, slots) {
		for (const tip of document.querySelectorAll(`[data-cas-image-adapter="${kind}"]`)) {
			if (slots.get(tip.parentElement)?.key === tip.dataset.casImageSlot) continue;
			if (active?.button === tip.firstElementChild) close();
			tip.remove();
		}
		for (const [host, { key, label, text }] of slots) {
			let tip = host.querySelector(`:scope > [data-cas-image-adapter="${kind}"]`);
			if (!tip) {
				tip = make(label, text);
				tip.dataset.casImageAdapter = kind;
				tip.dataset.casImageSlot = key;
				host.append(tip);
				enhance(tip);
			} else {
				const name = label + ' image guidance';
				if (tip.firstElementChild.getAttribute('aria-label') !== name) {
					tip.firstElementChild.setAttribute('aria-label', name);
					tip.lastElementChild.setAttribute('aria-label', name);
				}
				if (tip.lastElementChild.textContent !== text) {
					tip.lastElementChild.textContent = text;
					if (active?.button === tip.firstElementChild) position();
				}
			}
		}
	}
	function tutorHelp() {
		const config = window.casTutorImageHelp;
		const slots = new Map(), originalHelp = new Set();
		const root = document.getElementById('tutor-course-builder');
		if (!root) return;
		const modalSelector = '[data-cy="tutor-modal"]';
		const lessonModalSelector = 'input[name="_cas_lesson_span"], input[name="_cas_bunny_edit"], input[name="lesson_preview"], [data-cy="save-lesson"]';
		const assignmentModalSelector = 'input[name="total_mark"], input[name="pass_mark"], [data-cy="save-assignment"]';
		const media = '[data-cy="upload-media"], [data-cy="replace-media"], [data-cy="media-preview"]';
		function add(host, key, label, text) { if (host && text) slots.set(host, { key, label, text }); }

		for (const target of document.querySelectorAll('#tutor-course-builder textarea[data-cy="tutor-tinymce"], [data-cy="tutor-modal"] textarea[data-cy="tutor-tinymce"]')) {
			if (target.closest(modalSelector)?.querySelector(lessonModalSelector)) continue;
			const wrap = target.closest('.wp-editor-wrap');
			if (!target.id || wrap?.id !== `wp-${target.id}-wrap`) continue;
			const toolbar = wrap.querySelector(':scope > .wp-editor-tools > .wp-media-buttons');
			if (toolbar?.querySelector(':scope > button.insert-media')) add(toolbar, target.id, 'Insert media', config.inline);
		}

		// Tutor 4.2.4 FormFileUploader omits data-cy when its value is null (including after removing the last file).
		// Only inspect that exact button inside a known attachment field's own input wrapper.
		function hasAttachments(field) {
			return Array.from(field.querySelectorAll(':scope > div > div:last-child > button, :scope > div > div:last-child > div > div > button[data-cy="upload-media"]'))
				.some((button) => button.textContent.trim() === config.attachmentButton);
		}

		for (const field of document.querySelectorAll('#tutor-course-builder [data-cy="form-field-wrapper"], [data-cy="tutor-modal"] [data-cy="form-field-wrapper"]')) {
			const label = field.querySelector(':scope > div > div > label');
			const name = label?.textContent.trim();
			const modal = field.closest(modalSelector);
			const inLesson = modal?.querySelector(lessonModalSelector);
			const inAssignment = modal?.querySelector(assignmentModalSelector);
			const custom = !modal && (window.casCoursePhotoFields || []).find((item) => item.type === 'image' && item.label === name);
			const highlights = !modal && name === 'Course Highlights Video Cover' && window.casBunnyEditor?.coverHelp;
			let key, text;
			if (!modal && !label) {
				const group = field.parentElement;
				const heading = group?.firstElementChild;
				if (root.contains(group) && heading !== field && heading?.matches('div') &&
					heading.textContent.trim() === config.attachmentsLabel && hasAttachments(field)) {
					add(group, 'course-files', 'Course attachments', config['course-files']);
				}
				continue;
			}
			if (!label?.htmlFor) continue;
			if (inLesson && name === config.exerciseFilesLabel) key = 'lesson-files';
			else if (inAssignment && name === config.attachmentsLabel) key = 'assignment-files';
			if (key ? !hasAttachments(field) : !field.querySelector(media)) continue;
			if (custom) { key = custom.name; text = custom.helpText; }
			else if (highlights) { key = 'highlights'; text = highlights; }
			else if (inLesson && (name === 'Featured Image' || name === 'Course Card Cover')) key = 'lesson';
			else if (!modal && (name === 'Course Card Cover' || name === 'Featured Image')) key = 'course-card';
			else if (!modal && name === 'Coming Soon Thumbnail') key = 'coming-soon';
			text ||= config[key];
			if (!text) continue;
			add(label.parentElement, `${key}:${label.htmlFor}`, name, text);
			// Exact 4.2.4 FormFieldWrapper help: Tooltip div containing only the SVG info asset.
			const original = label.nextElementSibling;
			if ((custom || highlights) && original?.matches('div') && original.children.length === 1 &&
				original.querySelector(':scope > svg[role="presentation"] > path[d^="M2.917 10A7.09 7.09"]')) originalHelp.add(original);
		}
		for (const hint of document.querySelectorAll('.cas-image-help-replaced')) {
			if (!originalHelp.has(hint)) hint.classList.remove('cas-image-help-replaced');
		}
		for (const hint of originalHelp) {
			if (!hint.classList.contains('cas-image-help-replaced')) hint.classList.add('cas-image-help-replaced');
		}

		for (const button of document.querySelectorAll('[data-cy="upload-media"], [data-cy="replace-media"]')) {
			const modal = button.closest(modalSelector);
			if ((!modal && !root.contains(button)) || button.disabled) continue;
			const caption = button.textContent.trim();
			const base = (caption === 'Replace Thumbnail' || caption === 'Replace Image') ? button.closest('[data-cy="media-preview"]') : button.parentElement;
			if (!base) continue;
			const outerPreview = base.parentElement.closest('[data-cy="media-preview"]');
			if (['Upload Thumbnail', 'Replace Thumbnail'].includes(caption) && outerPreview &&
				(caption === 'Replace Thumbnail' || base.querySelector(':scope > p')?.textContent.trim() === 'Upload a thumbnail image for your video')) {
				add(base.parentElement, 'video-poster', 'Native video poster', config['video-poster']);
			}
			if (!['Upload Image', 'Replace Image', 'Upload Puzzle Image'].includes(caption) || !modal?.querySelector('[data-cy="save-quiz"], [data-cy="quiz-next"], [data-cy="save-quiz-title"]')) continue;
			if (caption === 'Replace Image') {
				const row = base.parentElement;
				// The populated choice retains its own answer input, not the native size paragraph.
				if ((row.querySelector(':scope > div > input[placeholder="Input answer here"], :scope > textarea[placeholder="Write option..."]') || row.querySelector(':scope > input[placeholder="Matched option.."]'))) {
					add(row, 'quiz-answer', 'Quiz answer image', config['quiz-answer']);
				}
				// Drawing/pinning has a matching source preview in the immediate next marking card.
				const mark = row.parentElement.nextElementSibling?.querySelector('.tutor-draw-image-wrapper > img[alt="Background image for marking correct area"], .tutor-draw-image-wrapper > img[alt="Background image for pin area"]');
				if (mark && base.querySelector(':scope > img')?.src === mark.src) add(row, 'quiz-base', 'Quiz base image', config['quiz-base']);
				const settings = row.parentElement.nextElementSibling;
				const labels = Array.from(settings?.querySelectorAll('label') || [], label => label.textContent.trim());
				if (labels.includes('Difficulty Level') && labels.includes('Show Reference Image to Learners')) add(row, 'quiz-puzzle', 'Puzzle source image', config['quiz-puzzle']);
				continue;
			}
			const text = base.querySelector(':scope > p')?.textContent.trim();
			if (caption === 'Upload Puzzle Image' && text === 'Upload the source image that will be split into puzzle pieces.') add(base.parentElement, 'quiz-puzzle', 'Puzzle source image', config['quiz-puzzle']);
			if (['Standard Size: 700x430 pixels', 'Size: 700x430 pixels'].includes(text)) add(base.parentElement, 'quiz-answer', 'Quiz answer image', config['quiz-answer']);
			if (['Upload the base image students will draw on.', 'Upload the base image students will pin on.'].includes(text)) add(base.parentElement, 'quiz-base', 'Quiz base image', config['quiz-base']);
		}
		reconcile('tutor', slots);
	}

	function elementorHelp() {
		const config = window.casElementorImageHelp;
		const slots = new Map();
		// The same control IDs and types are emitted by initial, lazy and refreshed Backbone stacks.
		for (const field of document.querySelectorAll('#elementor-panel .elementor-control-type-media, #elementor-panel .elementor-control-type-gallery')) {
			const host = field.querySelector(':scope > .elementor-control-content > .elementor-control-field, :scope > .elementor-control-field');
			if (!host || field.closest('[hidden]')) continue;
			const upload = host.querySelector('.elementor-control-media-upload-button, .elementor-control-gallery-add');
			if (!upload || upload.matches('[data-media-type]:not([data-media-type="image"])')) continue;
			const page = field.closest('#elementor-panel-page-editor');
			const panelPage = page && window.elementor?.getPanelView?.()?.getCurrentPageView?.();
			const widget = panelPage?.getOption?.('editedElementView')?.getEditModel?.()?.get('widgetType');
			const fields = widget === 'video-playlist' ? { ...config.fields, ...config.videoPlaylist } : config.fields;
			const key = Object.keys(fields).find((id) => field.classList.contains('elementor-control-' + id));
			if (!key || (field.classList.contains('elementor-control-type-media') && !host.querySelector('.elementor-control-media__replace[data-media-type="image"]'))) continue;
			const label = host.querySelector('.elementor-control-title')?.textContent.trim() || 'Gallery';
			slots.set(host, { key, label, text: fields[key] });
		}
		// Atomic Image's image source uses an image-only three-action CardOverlay, not a legacy control.
		for (const button of document.querySelectorAll('#elementor-panel button')) {
			if (button.textContent.trim() !== config.selectImage) continue;
			const controls = button.parentElement;
			const labels = Array.from(controls.querySelectorAll(':scope > button'), (item) => item.textContent.trim());
			if (labels.includes(config.upload) && labels.includes(config.insertUrl)) {
				const card = controls.closest('.MuiCard-root');
				if (!card?.parentElement || card.closest('[hidden]')) continue;
				const panel = card.closest('[role="tabpanel"]');
				const tabs = panel?.previousElementSibling?.querySelector(':scope > .MuiTabs-root > .MuiTabs-scroller > [role="tablist"]');
				const tab = panel?.getAttribute('aria-labelledby');
				const background = tabs?.getAttribute('aria-label') === config.backgroundOverlayLabel && tab && Array.from(tabs.querySelectorAll('[role="tab"]')).some(button => button.id === tab);
				slots.set(card.parentElement, { key: background ? 'atomic-overlay' : 'atomic-image', label: background ? 'Background overlay' : 'Image', text: background ? config.background : config.atomic });
			}
		}
		reconcile('elementor', slots);
	}

	if (window.casEditorImageHelp) {
		const el = wp.element.createElement;
		function Tip({ label, text }) {
			return el('span', { ref: (host) => {
				if (!host && active && !active.button.isConnected) close();
				if (host && !host.firstChild) {
					const tip = make(label, text, host.ownerDocument);
					host.append(tip); enhance(tip);
				}
			} });
		}
		wp.hooks.addFilter('editor.PostFeaturedImage', 'cas/image-help', (FeaturedImage) => function (props) {
			return el(wp.element.Fragment, null, el(FeaturedImage, props), el(Tip, { label: 'Featured image', text: casEditorImageHelp.featured }));
		});
		wp.hooks.addFilter('editor.BlockEdit', 'cas/inline-image-help', (BlockEdit) => function (props) {
			return el(wp.element.Fragment, null, el(BlockEdit, props),
				props.isSelected && ['core/image', 'core/gallery', 'core/cover'].includes(props.name)
					? el(Tip, { label: 'core/cover' === props.name ? 'Cover background image' : 'Inline image', text: casEditorImageHelp.media }) : null);
		});
	}

	const siteIcon = document.querySelector('.site-icon-section td');
	if (siteIcon && window.casSiteIconHelp) siteIcon.append(make('Site icon', casSiteIconHelp.text));

	enhanceAll(document);
	function studentAssignmentHelp() {
		const slots = new Map();
		for (const field of document.querySelectorAll('input#tutor-assignment-file-upload[name="attached_assignment_files[]"], #tutor-assignment-submit-form input#attached_assignment_files.tutor-file-uploader-input[name="attached_assignment_files"][type="file"]')) {
			const host = field.closest('.tutor-assignment-upload-btn, .tutor-assignment-file-uploader');
			if (host) slots.set(host, { key: field.id, label: 'Assignment files', text: window.casStudentAssignmentImageHelp.text });
		}
		reconcile('assignment', slots);
	}

	const adapters = [window.casTutorImageHelp && tutorHelp, window.casElementorImageHelp && elementorHelp, window.casStudentAssignmentImageHelp && studentAssignmentHelp].filter(Boolean);
	adapters.forEach((adapt) => adapt());
	if (document.body.matches('.wp-admin, .wp-customizer') || adapters.length) {
		let scheduled = false;
		const external = (record) => !(record.target.parentElement?.closest('.cas-image-help') || record.target.closest?.('.cas-image-help')) &&
			!(record.type === 'childList' && [...record.addedNodes, ...record.removedNodes].every((node) => node.matches?.('.cas-image-help')));
		new MutationObserver((records) => {
			for (const record of records) for (const node of record.addedNodes) {
				if (node.nodeType !== 1) continue;
				if (node.matches('.cas-image-help')) enhance(node);
				enhanceAll(node);
			}
			if (active && !active.button.isConnected) close();
			if (!scheduled && adapters.length && records.some(external)) {
				scheduled = true;
				queueMicrotask(() => { scheduled = false; adapters.forEach((adapt) => adapt()); });
			}
		}).observe(document.body, { childList: true, subtree: true, characterData: true,
			attributes: true, attributeFilter: ['id', 'for', 'class', 'data-cy', 'disabled', 'data-media-type', 'name', 'hidden', 'placeholder', 'src', 'alt', 'aria-label'] });
	}
}());
