(function () {
	const boundFrames = new WeakSet();

	function isHighContrastActive(doc) {
		if (!doc) {
			return false;
		}
		const root = doc.documentElement;
		const body = doc.body;
		return Boolean(
			(root && (root.getAttribute('data-wp-mem-contrast') === 'high' || root.classList.contains('wp-mem-high-contrast'))) ||
			(body && (body.getAttribute('data-wp-mem-contrast') === 'high' || body.classList.contains('wp-mem-high-contrast')))
		);
	}

	function applyContrastToDocument(doc, enabled) {
		if (!doc || !doc.documentElement) {
			return;
		}
		if (enabled) {
			doc.documentElement.setAttribute('data-wp-mem-contrast', 'high');
			doc.documentElement.classList.add('wp-mem-high-contrast');
			if (doc.body) {
				doc.body.classList.add('wp-mem-high-contrast');
			}
		} else {
			doc.documentElement.setAttribute('data-wp-mem-contrast', 'standard');
			doc.documentElement.classList.remove('wp-mem-high-contrast');
			if (doc.body) {
				doc.body.classList.remove('wp-mem-high-contrast');
			}
		}
	}

	function resolveActiveState() {
		try {
			if (window.parent && window.parent !== window && window.parent.document) {
				const parentRoot = window.parent.document.documentElement;
				if (parentRoot && parentRoot.getAttribute('data-wp-mem-contrast') === 'standard') {
					return false;
				}
				if (isHighContrastActive(window.parent.document)) {
					return true;
				}
			}
		} catch {
			void 0;
		}
		return isHighContrastActive(document);
	}

	function syncAll() {
		const active = resolveActiveState();
		const parentRoot = window.frameElement && window.frameElement.ownerDocument.documentElement;
		const scheme = !active && parentRoot && parentRoot.dataset.wpMemScheme === 'dark' ? 'dark' : 'light';
		if (document.documentElement.dataset.wpMemScheme !== scheme) {
			document.documentElement.dataset.wpMemScheme = scheme;
		}
		const iframes = document.querySelectorAll('iframe[name="editor-canvas"]');
		for (let i = 0; i < iframes.length; i += 1) {
			const frame = iframes[i];
			if (!(frame instanceof HTMLIFrameElement)) {
				continue;
			}
			if (!boundFrames.has(frame)) {
				boundFrames.add(frame);
				frame.addEventListener('load', syncAll);
			}
			try {
				const frameDoc = frame.contentDocument;
				if (frameDoc && frameDoc.documentElement) {
					if (frameDoc.documentElement.dataset.wpMemScheme !== scheme) {
						frameDoc.documentElement.dataset.wpMemScheme = scheme;
					}
					applyContrastToDocument(frameDoc, active);
				}
			} catch {
				void 0;
			}
		}
	}

	const observer = new MutationObserver(syncAll);
	observer.observe(document.documentElement, {
		attributes: true,
		attributeFilter: ['class', 'data-wp-mem-contrast'],
		childList: true,
		subtree: true
	});

	try {
		if (window.parent && window.parent !== window && window.parent.document) {
			const parentObserver = new MutationObserver(() => {
				const parentActive = isHighContrastActive(window.parent.document);
				applyContrastToDocument(document, parentActive);
				syncAll();
			});
			parentObserver.observe(window.parent.document.documentElement, {
				attributes: true,
				attributeFilter: ['class', 'data-wp-mem-contrast', 'data-wp-mem-scheme']
			});
			if (window.parent.document.body) {
				parentObserver.observe(window.parent.document.body, {
					attributes: true,
					attributeFilter: ['class', 'data-wp-mem-contrast']
				});
			}
		}
	} catch {
		void 0;
	}

	window.addEventListener('load', syncAll);
	syncAll();
})();
