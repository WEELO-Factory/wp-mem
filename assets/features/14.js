/**
 * Feature #14: Scoped Tab / Shift+Tab cell traversal for core/table in the block editor.
 *
 * Moves focus between editable cells in visual section order (thead -> tbody -> tfoot).
 */
(function () {
	'use strict';

	var attachedBodies = new WeakSet();
	var observedFrames = new WeakSet();

	function collectTableCellEditables(table) {
		var directRows, children, i;
		if (!table) {
			return [];
		}
		var cells = [];
		var editableSelector = '[contenteditable="true"], [contenteditable=""], [role="textbox"]';
		var pushRows = function (rowNodes) {
			var r, row, cellNodes, c, cell, editable;
			for (r = 0; r < rowNodes.length; r += 1) {
				row = rowNodes[r];
				cellNodes = row.querySelectorAll('th, td');
				for (c = 0; c < cellNodes.length; c += 1) {
					cell = cellNodes[c];
					editable = cell.matches(editableSelector)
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
			directRows = [];
			children = table.children;
			for (i = 0; i < children.length; i += 1) {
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
		var range, selection;
		var doc = editable.ownerDocument;
		var win = doc && doc.defaultView;
		if (!doc || !win || typeof doc.createRange !== 'function' || typeof win.getSelection !== 'function') {
			return;
		}
		try {
			range = doc.createRange();
			range.selectNodeContents(editable);
			range.collapse(false);
			selection = win.getSelection();
			if (selection) {
				selection.removeAllRanges();
				selection.addRange(range);
			}
		} catch (_err) {
		}
	}

	function handleTableKeyDown(event) {
		var idx;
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

		var helpers = window.wpMemHelpers || {};
		var targetDoc = target.ownerDocument || document;
		if (
			typeof helpers.hasOpenInteractiveOverlay === 'function' &&
			(helpers.hasOpenInteractiveOverlay(document) ||
				(targetDoc !== document && helpers.hasOpenInteractiveOverlay(targetDoc)))
		) {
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
			for (idx = 0; idx < editables.length; idx += 1) {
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
		var i, frame;
		attachToDocument(document);
		var iframes = document.querySelectorAll('iframe[name="editor-canvas"]');
		for (i = 0; i < iframes.length; i += 1) {
			frame = /** @type {HTMLIFrameElement} */ (iframes[i]);
			if (!observedFrames.has(frame)) {
				observedFrames.add(frame);
				frame.addEventListener('load', function (ev) {
					try {
						attachToDocument(/** @type {HTMLIFrameElement} */ (ev.currentTarget).contentDocument);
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
		var observer;
		scanCanvasFrames();
		if (typeof MutationObserver === 'function' && document.documentElement) {
			observer = new MutationObserver(scanCanvasFrames);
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
