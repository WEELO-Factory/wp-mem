/**
 * Feature #14: Scoped Tab / Shift+Tab cell traversal for core/table in the block editor.
 *
 * Moves focus between editable cells in visual section order (thead -> tbody -> tfoot).
 * Never traps keyboard focus: Shift+Tab on the first cell and Tab on the last cell
 * fall through to WordPress core navigation so users can leave the table cleanly.
 */
(function () {
	'use strict';

	var attachedBodies = new WeakSet();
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
		var selectors = [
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
		var nodes = doc.querySelectorAll(selectors);
		for (var i = 0; i < nodes.length; i += 1) {
			if (isVisibleElement(nodes[i])) {
				return true;
			}
		}
		return false;
	}

	function collectTableCellEditables(table) {
		if (!table) {
			return [];
		}
		var cells = [];
		var editableSelector = '[contenteditable="true"], [contenteditable=""], [role="textbox"]';
		var pushRows = function (rowNodes) {
			for (var r = 0; r < rowNodes.length; r += 1) {
				var row = rowNodes[r];
				var cellNodes = row.querySelectorAll('th, td');
				for (var c = 0; c < cellNodes.length; c += 1) {
					var cell = cellNodes[c];
					var editable = cell.matches(editableSelector)
						? cell
						: cell.querySelector(editableSelector);
					if (editable) {
						cells.push(editable);
					}
				}
			}
		};

		var thead = table.querySelector('thead');
		var tbody = table.querySelector('tbody');
		var tfoot = table.querySelector('tfoot');

		if (thead) {
			pushRows(thead.querySelectorAll('tr'));
		}
		if (tbody) {
			pushRows(tbody.querySelectorAll('tr'));
		} else {
			var directRows = [];
			var children = table.children;
			for (var i = 0; i < children.length; i += 1) {
				if (children[i].tagName === 'TR') {
					directRows.push(children[i]);
				}
			}
			pushRows(directRows);
		}
		if (tfoot) {
			pushRows(tfoot.querySelectorAll('tr'));
		}

		return cells;
	}

	function placeCaretAtEnd(editable) {
		var doc = editable.ownerDocument;
		var win = doc && doc.defaultView;
		if (!doc || !win || typeof doc.createRange !== 'function' || typeof win.getSelection !== 'function') {
			return;
		}
		try {
			var range = doc.createRange();
			range.selectNodeContents(editable);
			range.collapse(false);
			var selection = win.getSelection();
			if (selection) {
				selection.removeAllRanges();
				selection.addRange(range);
			}
		} catch (_err) {
			// Focus alone is sufficient if selection cannot be updated.
		}
	}

	function handleTableKeyDown(event) {
		if (
			event.defaultPrevented ||
			event.key !== 'Tab' ||
			event.isComposing ||
			event.keyCode === 229 ||
			event.ctrlKey ||
			event.metaKey ||
			event.altKey
		) {
			return;
		}

		var target = event.target;
		if (!target || typeof target.closest !== 'function') {
			return;
		}
		if (target.closest('input, textarea, select, button')) {
			return;
		}

		var cell = target.closest('figure.wp-block-table th, figure.wp-block-table td');
		if (!cell) {
			return;
		}

		var table = cell.closest('table');
		if (!table) {
			return;
		}

		var targetDoc = target.ownerDocument || document;
		if (hasOpenInteractiveOverlay(document) || (targetDoc !== document && hasOpenInteractiveOverlay(targetDoc))) {
			return;
		}

		var editables = collectTableCellEditables(table);
		if (editables.length === 0) {
			return;
		}

		var editableSelector = '[contenteditable="true"], [contenteditable=""], [role="textbox"]';
		var currentEditable = target.closest(editableSelector);
		var currentIndex = editables.indexOf(currentEditable);
		if (currentIndex === -1) {
			for (var idx = 0; idx < editables.length; idx += 1) {
				if (editables[idx] === cell || cell.contains(editables[idx]) || editables[idx].contains(target)) {
					currentIndex = idx;
					break;
				}
			}
		}
		if (currentIndex === -1) {
			return;
		}

		var nextIndex = event.shiftKey ? currentIndex - 1 : currentIndex + 1;
		if (nextIndex < 0 || nextIndex >= editables.length) {
			// Accessible boundary exit: let WordPress core handle Tab / Shift+Tab out of the table.
			return;
		}

		event.preventDefault();
		event.stopPropagation();

		var nextEditable = editables[nextIndex];
		nextEditable.focus();
		placeCaretAtEnd(nextEditable);
	}

	function attachToDocument(targetDoc) {
		if (!targetDoc) {
			return;
		}
		var body = targetDoc.body;
		if (body && attachedBodies.has(body)) {
			return;
		}
		var targetWin = targetDoc.defaultView;
		if (targetWin && typeof targetWin.addEventListener === 'function') {
			targetWin.addEventListener('keydown', handleTableKeyDown, true);
		} else {
			targetDoc.addEventListener('keydown', handleTableKeyDown, true);
		}
		if (body) {
			attachedBodies.add(body);
		}
	}

	function scanCanvasFrames() {
		attachToDocument(document);
		var iframes = document.querySelectorAll('iframe[name="editor-canvas"]');
		for (var i = 0; i < iframes.length; i += 1) {
			var frame = iframes[i];
			if (!observedFrames.has(frame)) {
				observedFrames.add(frame);
				frame.addEventListener('load', function (ev) {
					try {
						attachToDocument(ev.currentTarget.contentDocument);
					} catch (_err) {
						// Ignore cross-origin iframes.
					}
				});
			}
			try {
				if (frame.contentDocument) {
					attachToDocument(frame.contentDocument);
				}
			} catch (_err) {
				// Ignore cross-origin iframes.
			}
		}
	}

	function boot() {
		scanCanvasFrames();
		if (typeof MutationObserver === 'function' && document.documentElement) {
			var observer = new MutationObserver(scanCanvasFrames);
			observer.observe(document.documentElement, { childList: true, subtree: true });
		}
		window.addEventListener('load', scanCanvasFrames);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
