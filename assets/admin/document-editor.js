/**
 * wp-mem embedded WordPress page editor bridge.
 *
 * Loaded only on wp_mem_embed=1 page editor screens. Relays dirty state,
 * saved titles, post IDs, and save completion to the same-origin workspace parent.
 */
(function () {
	'use strict';

	if (!window.parent || window.parent === window) {
		return;
	}

	var origin = window.location.origin;
	var config = window.wpMemEmbedConfig || {};
	var allowUnload = false;
	var appliedInitialParent = false;
	var initialPrivate = false;
	var shortcutBodies = new WeakSet();
	var observedFrames = new WeakSet();

	function isVisibleElement(el) {
		if (!el) {
			return false;
		}
		if (el.hidden || el.getAttribute('aria-hidden') === 'true') {
			return false;
		}
		if (typeof el.closest === 'function' && el.closest('#wpadminbar')) {
			return false;
		}
		var view = el.ownerDocument && el.ownerDocument.defaultView;
		if (!view || typeof view.getComputedStyle !== 'function') {
			return true;
		}
		var style = view.getComputedStyle(el);
		if (style.display === 'none' || style.visibility === 'hidden') {
			return false;
		}
		if (typeof el.getBoundingClientRect === 'function') {
			var rect = el.getBoundingClientRect();
			return rect.width > 0 && rect.height > 0;
		}
		return true;
	}

	function hasOpenInteractiveOverlay(doc) {
		if (!doc || typeof doc.querySelectorAll !== 'function') {
			return false;
		}
		var selector = [
			'.components-modal__frame',
			'.block-editor-inserter__menu',
			'.block-editor-link-control',
			'.components-autocomplete__results',
			'.components-dropdown-menu__menu',
			'.components-popover .components-dropdown__content',
			'.components-popover [role="menu"]',
			'.components-popover [role="listbox"]',
			'.components-popover [role="dialog"]',
		].join(', ');
		var nodes = doc.querySelectorAll(selector);
		for (var i = 0; i < nodes.length; i += 1) {
			if (isVisibleElement(nodes[i])) {
				return true;
			}
		}
		return false;
	}

	function isFormInputTarget(target) {
		if (!target || typeof target !== 'object') {
			return false;
		}
		var tag = typeof target.tagName === 'string' ? target.tagName.toUpperCase() : '';
		if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') {
			return true;
		}
		if (typeof target.getAttribute === 'function') {
			var role = target.getAttribute('role');
			if (role && ['combobox', 'searchbox', 'spinbutton'].indexOf(role.toLowerCase()) !== -1) {
				return true;
			}
		}
		if (typeof target.closest === 'function') {
			return Boolean(
				target.closest('input, textarea, select, [role="combobox"], [role="searchbox"], [role="spinbutton"]')
			);
		}
		return false;
	}

	function handleSidebarShortcut(event) {
		if (
			event.defaultPrevented ||
			event.isComposing ||
			event.key === 'Process' ||
			event.keyCode === 229 ||
			event.altKey ||
			event.shiftKey ||
			!(event.metaKey || event.ctrlKey)
		) {
			return;
		}
		if (event.key !== '\\' && event.code !== 'Backslash') {
			return;
		}
		if (isFormInputTarget(event.target)) {
			return;
		}
		var targetDoc = (event.target && event.target.ownerDocument) || document;
		if (
			hasOpenInteractiveOverlay(document) ||
			(targetDoc !== document && hasOpenInteractiveOverlay(targetDoc))
		) {
			return;
		}
		event.preventDefault();
		event.stopPropagation();
		postToParent('command', { command: 'toggle-sidebar' });
	}

	function attachSidebarShortcutBridge(targetDoc) {
		if (!targetDoc) {
			return;
		}
		var body = targetDoc.body;
		if (body && shortcutBodies.has(body)) {
			return;
		}
		var targetWin = targetDoc.defaultView;
		if (targetWin && typeof targetWin.addEventListener === 'function') {
			targetWin.addEventListener('keydown', handleSidebarShortcut, true);
		} else {
			targetDoc.addEventListener('keydown', handleSidebarShortcut, true);
		}
		if (body) {
			shortcutBodies.add(body);
		}
	}

	function scanShortcutFrames() {
		attachSidebarShortcutBridge(document);
		var iframes = document.querySelectorAll('iframe[name="editor-canvas"]');
		for (var i = 0; i < iframes.length; i += 1) {
			var frame = iframes[i];
			if (!observedFrames.has(frame)) {
				observedFrames.add(frame);
				frame.addEventListener('load', function (ev) {
					try {
						attachSidebarShortcutBridge(ev.currentTarget.contentDocument);
					} catch (_err) {
						// Ignore cross-origin iframes.
					}
				});
			}
			try {
				if (frame.contentDocument) {
					attachSidebarShortcutBridge(frame.contentDocument);
				}
			} catch (_err) {
				// Ignore cross-origin iframes.
			}
		}
	}

	function postToParent(eventName, payload) {
		try {
			window.parent.postMessage(
				Object.assign(
					{
						type: 'wp-mem:editor',
						event: eventName,
					},
					payload || {}
				),
				origin
			);
		} catch (_err) {
			// Ignore cross-origin or detached parent errors.
		}
	}

	// Suppress duplicate native browser beforeunload prompt once workspace confirmed discard.
	window.addEventListener(
		'beforeunload',
		function (event) {
			if (allowUnload) {
				event.stopImmediatePropagation();
				window.onbeforeunload = null;
			}
		},
		true
	);

	function readBlockEditorState() {
		if (!window.wp || !window.wp.data || typeof window.wp.data.select !== 'function') {
			return null;
		}
		var editor = window.wp.data.select('core/editor');
		if (!editor || typeof editor.getCurrentPostId !== 'function') {
			return null;
		}

		var postId = Number(editor.getCurrentPostId() || config.postId || 0);
		var currentPost = typeof editor.getCurrentPost === 'function' ? editor.getCurrentPost() : null;
		var editedTitle =
			typeof editor.getEditedPostAttribute === 'function'
				? String(editor.getEditedPostAttribute('title') || '')
				: '';
		var savedTitle =
			currentPost && typeof currentPost.title === 'string'
				? currentPost.title
				: editedTitle;
		var status =
			typeof editor.getEditedPostAttribute === 'function'
				? String(editor.getEditedPostAttribute('status') || '')
				: '';
		var savedStatus =
			currentPost && typeof currentPost.status === 'string'
				? currentPost.status
				: status;
		var isDirty =
			typeof editor.isEditedPostDirty === 'function' ? Boolean(editor.isEditedPostDirty()) : false;
		var isSaving =
			typeof editor.isSavingPost === 'function' ? Boolean(editor.isSavingPost()) : false;
		var isAutosaving =
			typeof editor.isAutosavingPost === 'function' ? Boolean(editor.isAutosavingPost()) : false;
		var didSaveFail =
			typeof editor.didPostSaveRequestFail === 'function'
				? Boolean(editor.didPostSaveRequestFail())
				: false;
		var isNew =
			typeof editor.isCleanNewPost === 'function'
				? Boolean(editor.isCleanNewPost())
				: savedStatus === 'auto-draft';
		var parent =
			typeof editor.getEditedPostAttribute === 'function'
				? Number(editor.getEditedPostAttribute('parent') || 0)
				: 0;

		return {
			postId: Number.isFinite(postId) && postId > 0 ? postId : 0,
			parent: Number.isFinite(parent) && parent > 0 ? parent : 0,
			title: editedTitle,
			savedTitle: savedTitle,
			status: status || savedStatus,
			savedStatus: savedStatus || status,
			isDirty: isDirty,
			isSaving: isSaving,
			isAutosaving: isAutosaving,
			didSaveFail: didSaveFail,
			isNew: isNew,
		};
	}

	function syncInitialPrivateMeta(value) {
		initialPrivate = Boolean(value);
		if (window.wp && window.wp.data && typeof window.wp.data.dispatch === 'function') {
			try {
				var selectEditor = window.wp.data.select('core/editor');
				var dispatchEditor = window.wp.data.dispatch('core/editor');
				if (selectEditor && dispatchEditor && typeof dispatchEditor.editPost === 'function') {
					var currentMeta =
						typeof selectEditor.getEditedPostAttribute === 'function'
							? selectEditor.getEditedPostAttribute('meta')
							: null;
					var currentFlag = Boolean(
						currentMeta &&
							typeof currentMeta === 'object' &&
							currentMeta._wp_mem_initial_access_private
					);
					if (currentFlag === initialPrivate) {
						return;
					}
					var nextMeta = Object.assign(
						{},
						currentMeta && typeof currentMeta === 'object' ? currentMeta : {},
						{ _wp_mem_initial_access_private: initialPrivate }
					);
					dispatchEditor.editPost({ meta: nextMeta }, { undoIgnore: true });
				}
			} catch (_err) {
				// Ignore if block editor meta is not yet ready.
			}
		}
	}

	function setupBlockEditorBridge() {
		var initial = readBlockEditorState();
		if (!initial) {
			return false;
		}

		function ensureInitialAttributes(state) {
			if (!state || !state.postId) {
				return;
			}
			if (
				!appliedInitialParent &&
				config.isNew &&
				Number(config.parentId) > 0 &&
				window.wp.data.dispatch
			) {
				appliedInitialParent = true;
				try {
					var dispatchEditor = window.wp.data.dispatch('core/editor');
					if (dispatchEditor && typeof dispatchEditor.editPost === 'function') {
						dispatchEditor.editPost({ parent: Number(config.parentId) }, { undoIgnore: true });
					}
				} catch (_err) {
					// Ignore if parent cannot be pre-populated.
				}
			}
			if (initialPrivate && config.isNew) {
				syncInitialPrivateMeta(true);
			}
		}

		ensureInitialAttributes(initial);

		var prev = Object.assign({}, initial);
		var lastSavedPostId = initial.savedStatus && initial.savedStatus !== 'auto-draft' ? initial.postId : 0;

		postToParent('ready', {
			postId: initial.postId,
			parent: Number(config.parentId || initial.parent || 0),
			title: initial.title,
			savedTitle: initial.savedTitle,
			status: initial.status,
			isDirty: initial.isDirty,
			isSaving: initial.isSaving,
			isNew: Boolean(config.isNew || initial.isNew),
		});

		window.wp.data.subscribe(function () {
			var next = readBlockEditorState();
			if (!next) {
				return;
			}
			ensureInitialAttributes(next);

			var finishedManualSave =
				prev.isSaving && !next.isSaving && !prev.isAutosaving && !next.didSaveFail;
			var becamePersisted =
				next.postId > 0 &&
				next.savedStatus &&
				next.savedStatus !== 'auto-draft' &&
				next.postId !== lastSavedPostId;

			if (finishedManualSave) {
				allowUnload = false;
				if (next.postId > 0) {
					lastSavedPostId = next.postId;
				}
				postToParent('saved', {
					postId: next.postId,
					title: next.savedTitle || next.title,
					status: next.savedStatus || next.status,
					isDirty: next.isDirty,
					isSaving: false,
				});
			} else if (becamePersisted) {
				lastSavedPostId = next.postId;
				postToParent('id-change', {
					postId: next.postId,
					title: next.savedTitle || next.title,
					status: next.savedStatus || next.status,
					isDirty: next.isDirty,
					isSaving: next.isSaving,
				});
			} else if (
				next.isDirty !== prev.isDirty ||
				next.isSaving !== prev.isSaving ||
				next.title !== prev.title ||
				next.status !== prev.status ||
				next.postId !== prev.postId ||
				next.parent !== prev.parent
			) {
				var reportedParent =
					!appliedInitialParent && config.isNew && Number(config.parentId) > 0
						? Number(config.parentId)
						: next.parent;
				postToParent('state', {
					postId: next.postId,
					parent: reportedParent,
					title: next.title,
					savedTitle: next.savedTitle,
					status: next.status,
					isDirty: next.isDirty,
					isSaving: next.isSaving,
				});
			}

			prev = next;
		});

		return true;
	}

	function setupClassicEditorBridge() {
		var form = document.getElementById('post');
		if (!form) {
			return false;
		}

		// Preserve wp_mem_embed=1 across classic form submissions.
		if (!form.querySelector('input[name="wp_mem_embed"]')) {
			var hidden = document.createElement('input');
			hidden.type = 'hidden';
			hidden.name = 'wp_mem_embed';
			hidden.value = '1';
			form.appendChild(hidden);
		}

		var titleInput = document.getElementById('title');
		var contentInput = document.getElementById('content');
		var postIdInput = document.getElementById('post_ID');
		var dirty = false;

		function currentPostId() {
			var raw = postIdInput ? Number(postIdInput.value) : Number(config.postId || 0);
			return Number.isFinite(raw) && raw > 0 ? raw : 0;
		}

		function currentTitle() {
			return titleInput ? String(titleInput.value || '') : '';
		}

		function emitState() {
			postToParent('state', {
				postId: currentPostId(),
				title: currentTitle(),
				status: '',
				isDirty: dirty,
				isSaving: false,
			});
		}

		function markDirty() {
			if (!dirty) {
				dirty = true;
			}
			emitState();
		}

		if (titleInput) {
			titleInput.addEventListener('input', markDirty);
		}
		if (contentInput) {
			contentInput.addEventListener('input', markDirty);
		}

		form.addEventListener('submit', function () {
			dirty = false;
			allowUnload = true;
			postToParent('state', {
				postId: currentPostId(),
				title: currentTitle(),
				status: '',
				isDirty: false,
				isSaving: true,
			});
		});

		postToParent('ready', {
			postId: currentPostId(),
			title: currentTitle(),
			status: '',
			isDirty: false,
			isSaving: false,
			isNew: Boolean(config.isNew),
		});

		// Detect classic save redirect (?message=1, 4, 6, 7, 8, 10).
		var params = new URLSearchParams(window.location.search);
		if (params.has('message') && currentPostId() > 0) {
			postToParent('saved', {
				postId: currentPostId(),
				title: currentTitle(),
				status: '',
				isDirty: false,
				isSaving: false,
			});
		}

		return true;
	}

	window.addEventListener('message', function (event) {
		if (event.origin !== origin || event.source !== window.parent) {
			return;
		}
		var data = event.data;
		if (!data || data.type !== 'wp-mem:workspace') {
			return;
		}

		if (data.command === 'allow-unload') {
			allowUnload = true;
			window.onbeforeunload = null;
			return;
		}

		if (data.command === 'set-initial-private') {
			syncInitialPrivateMeta(Boolean(data.value));
			return;
		}

		if (data.command === 'save') {
			if (window.wp && window.wp.data && typeof window.wp.data.dispatch === 'function') {
				try {
					if (config.isNew && initialPrivate) {
						syncInitialPrivateMeta(true);
					}
					var editor = window.wp.data.dispatch('core/editor');
					if (editor && typeof editor.savePost === 'function') {
						editor.savePost();
						return;
					}
				} catch (_err) {
					// Fall through to classic button click.
				}
			}
			var submitBtn =
				document.getElementById('publish') || document.getElementById('save-post');
			if (submitBtn && typeof submitBtn.click === 'function') {
				submitBtn.click();
			}
			return;
		}

		if (data.command === 'request-state') {
			var state = readBlockEditorState();
			if (state) {
				postToParent('state', {
					postId: state.postId,
					title: state.title,
					savedTitle: state.savedTitle,
					status: state.status,
					isDirty: state.isDirty,
					isSaving: state.isSaving,
				});
			}
		}
	});

	function boot() {
		scanShortcutFrames();
		if (typeof MutationObserver === 'function' && document.documentElement) {
			var shortcutObserver = new MutationObserver(scanShortcutFrames);
			shortcutObserver.observe(document.documentElement, { childList: true, subtree: true });
		}
		window.addEventListener('load', scanShortcutFrames);

		if (setupBlockEditorBridge()) {
			return;
		}

		var attempts = 0;
		var timer = window.setInterval(function () {
			attempts += 1;
			if (setupBlockEditorBridge()) {
				window.clearInterval(timer);
				return;
			}
			if (attempts >= 30) {
				window.clearInterval(timer);
				setupClassicEditorBridge();
			}
		}, 150);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
