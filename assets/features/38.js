(function () {
    'use strict';

    const config = window.wpMemWikiConfig;
    if (!config || !config.restBase || !config.nonce) {
        return;
    }

    const i18n = config.i18n || {};

    function formatStatusLabel(status) {
        if (status === 'verified') {
            return i18n.verified || 'Verified';
        }
        if (status === 'needs_review') {
            return i18n.needsReview || 'Needs review';
        }
        return i18n.unreviewed || 'Unreviewed';
    }

    function formatExpirySummary(item) {
        if (!item) {
            return '';
        }
        if (item.reviewStatusReason === 'content_changed') {
            return i18n.contentChanged || 'Page changed since verification.';
        }
        const local = item.reviewExpiresAtLocal || item.reviewExpiresAt || '';
        if (item.reviewExpired && local) {
            return (i18n.expiredOn || 'Verification expired %s').replace('%s', local);
        }
        if (item.reviewStatus === 'verified') {
            return local ? (i18n.expiresOn || 'Expires %s').replace('%s', local) : i18n.noExpiry || 'No expiry';
        }
        return '';
    }

    function setExpiryInput(input, item) {
        input.defaultValue = item.reviewExpired ? '' : item.reviewExpiresAtInput || '';
        input.value = input.defaultValue;
        input.setAttribute('data-wp-mem-wiki-expiry-input', item.reviewExpiresAt || '');
    }

    function expiryValue(input) {
        // The minute shown by datetime-local can refer to two different UTC instants.
        if (input.value && input.value === input.defaultValue) {
            return input.getAttribute('data-wp-mem-wiki-expiry-input') || input.value;
        }
        return input.value;
    }

    function setFeedback(container, message) {
        if (!container) {
            return;
        }
        const feedback = container.querySelector('[data-wp-mem-wiki-feedback]');
        if (feedback) {
            feedback.textContent = message;
        }
    }

    async function postJson(url, payload) {
        const response = await window.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': config.nonce,
            },
            body: JSON.stringify(payload),
        });

        let data = null;
        try {
            data = await response.json();
        } catch (_err) {
            data = null;
        }

        if (!response.ok) {
            const error = new Error(
                (data && data.message) || (response.status === 403 ? i18n.forbidden : i18n.error) || 'Request failed',
            );
            Object.assign(error, { status: response.status });
            throw error;
        }

        return data;
    }

    function buildActionCell(item, sectionDefinitions) {
        const td = document.createElement('td');
        if (!item.canReview) {
            const span = document.createElement('span');
            span.textContent = i18n.readOnly || 'Read only';
            td.appendChild(span);
            return td;
        }

        const wrapper = document.createElement('div');
        wrapper.style.display = 'inline-flex';
        wrapper.style.gap = '6px';
        wrapper.style.alignItems = 'center';
        wrapper.style.flexWrap = 'wrap';

        const noteId = 'wp-mem-wiki-note-' + String(item.id);
        const noteLabel = document.createElement('label');
        noteLabel.htmlFor = noteId;
        noteLabel.appendChild(document.createTextNode(i18n.reviewNote || 'Review note'));
        const srContext = document.createElement('span');
        srContext.className = 'screen-reader-text';
        srContext.textContent = ' ' + (i18n.reviewNoteFor || 'for %s').replace('%s', item.title || '');
        noteLabel.appendChild(srContext);
        wrapper.appendChild(noteLabel);

        const noteInput = document.createElement('input');
        noteInput.id = noteId;
        noteInput.type = 'text';
        noteInput.name = 'note';
        noteInput.value = item.reviewNote || '';
        noteInput.placeholder = i18n.optionalNote || 'Optional note';
        noteInput.className = 'regular-text';
        noteInput.style.maxWidth = '160px';
        wrapper.appendChild(noteInput);

        const expiryId = 'wp-mem-wiki-expiry-' + String(item.id);
        const expiryLabel = document.createElement('label');
        expiryLabel.htmlFor = expiryId;
        expiryLabel.appendChild(document.createTextNode(i18n.expiryLabel || 'Expiry'));
        const expirySr = document.createElement('span');
        expirySr.className = 'screen-reader-text';
        expirySr.textContent =
            ' ' +
            (i18n.expiryFor || 'for %1$s (%2$s)')
                .replace('%1$s', item.title || '')
                .replace('%2$s', item.siteTimezone || 'UTC');
        expiryLabel.appendChild(expirySr);
        wrapper.appendChild(expiryLabel);

        const expiryInput = document.createElement('input');
        expiryInput.id = expiryId;
        expiryInput.type = 'datetime-local';
        expiryInput.name = 'expires_at';
        setExpiryInput(expiryInput, item);
        expiryInput.style.maxWidth = '190px';
        wrapper.appendChild(expiryInput);

        const verifyBtn = document.createElement('button');
        verifyBtn.type = 'button';
        verifyBtn.className = 'button button-small';
        verifyBtn.setAttribute('data-wp-mem-wiki-action', 'verified');
        verifyBtn.setAttribute('data-page-id', String(item.id));
        verifyBtn.textContent = i18n.markVerified || 'Mark verified';
        wrapper.appendChild(verifyBtn);

        const needsBtn = document.createElement('button');
        needsBtn.type = 'button';
        needsBtn.className = 'button button-small';
        needsBtn.setAttribute('data-wp-mem-wiki-action', 'needs_review');
        needsBtn.setAttribute('data-page-id', String(item.id));
        needsBtn.textContent = i18n.markNeedsReview || 'Needs review';
        wrapper.appendChild(needsBtn);

        if (item.canAssignSection !== false && Array.isArray(sectionDefinitions) && sectionDefinitions.length > 0) {
            const secId = 'wp-mem-wiki-section-' + String(item.id);
            const secLabel = document.createElement('label');
            secLabel.className = 'screen-reader-text';
            secLabel.htmlFor = secId;
            secLabel.textContent = (i18n.sectionFor || 'Section for %s').replace('%s', item.title || '');
            wrapper.appendChild(secLabel);

            const secSelect = document.createElement('select');
            secSelect.id = secId;
            secSelect.setAttribute('data-wp-mem-wiki-section-select', '');
            secSelect.setAttribute('data-page-id', String(item.id));
            secSelect.dataset.savedSection = item.section || '';

            const uncatOpt = document.createElement('option');
            uncatOpt.value = '';
            uncatOpt.textContent = i18n.uncategorized || 'Uncategorized';
            secSelect.appendChild(uncatOpt);

            sectionDefinitions.forEach(function (def) {
                const opt = document.createElement('option');
                opt.value = String(def.key || '');
                opt.textContent = String(def.label || def.key || '');
                if ((item.section || '') === opt.value) {
                    opt.selected = true;
                }
                secSelect.appendChild(opt);
            });
            wrapper.appendChild(secSelect);
        }

        td.appendChild(wrapper);
        return td;
    }

    function renderSectionItems(sectionEl, label, items, sectionDefinitions) {
        sectionEl.textContent = '';
        const heading = document.createElement('h2');
        heading.textContent = label;
        sectionEl.appendChild(heading);

        if (!Array.isArray(items) || items.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'description';
            empty.setAttribute('data-wp-mem-wiki-empty', '');
            empty.textContent = i18n.emptySection || 'No accessible pages in this section.';
            sectionEl.appendChild(empty);
            return;
        }

        const table = document.createElement('table');
        table.className = 'widefat striped';

        const thead = document.createElement('thead');
        const headRow = document.createElement('tr');
        ['Page', 'Path', 'Review status', 'Last reviewed', 'Actions'].forEach(function (colLabel) {
            const th = document.createElement('th');
            th.textContent = colLabel;
            headRow.appendChild(th);
        });
        thead.appendChild(headRow);
        table.appendChild(thead);

        const tbody = document.createElement('tbody');
        items.forEach(function (item) {
            const tr = document.createElement('tr');
            tr.setAttribute('data-wp-mem-wiki-row', String(item.id));

            const titleCell = document.createElement('td');
            const link = document.createElement('a');
            link.href = item.url || '#';
            const strong = document.createElement('strong');
            strong.textContent = item.title || '';
            link.appendChild(strong);
            titleCell.appendChild(link);

            if (item.editUrl) {
                const sep = document.createElement('span');
                sep.textContent = ' · ';
                const editLink = document.createElement('a');
                editLink.href = item.editUrl;
                editLink.textContent = i18n.edit || 'Edit';
                sep.appendChild(editLink);
                titleCell.appendChild(sep);
            }

            if (item.reviewNote) {
                const noteDiv = document.createElement('div');
                noteDiv.className = 'description';
                noteDiv.textContent = item.reviewNote;
                titleCell.appendChild(noteDiv);
            }
            tr.appendChild(titleCell);

            const pathCell = document.createElement('td');
            pathCell.textContent = Array.isArray(item.path) ? item.path.join(' / ') : '';
            tr.appendChild(pathCell);

            const statusCell = document.createElement('td');
            const badge = document.createElement('span');
            badge.setAttribute('data-wp-mem-wiki-status-badge', '');
            badge.textContent = formatStatusLabel(item.reviewStatus);
            statusCell.appendChild(badge);
            const expiryText = formatExpirySummary(item);
            if (expiryText) {
                const expiryDiv = document.createElement('div');
                expiryDiv.className = 'description';
                expiryDiv.setAttribute('data-wp-mem-wiki-expiry', '');
                expiryDiv.textContent = expiryText;
                statusCell.appendChild(expiryDiv);
            }
            tr.appendChild(statusCell);

            const reviewedCell = document.createElement('td');
            reviewedCell.textContent =
                item.reviewedByName && item.reviewedAt ? item.reviewedByName + ' · ' + item.reviewedAt : '—';
            tr.appendChild(reviewedCell);

            tr.appendChild(buildActionCell(item, sectionDefinitions));
            tbody.appendChild(tr);
        });

        table.appendChild(tbody);
        sectionEl.appendChild(table);
    }

    function resolveSectionsList(indexData) {
        const defs = Array.isArray(indexData.sectionDefinitions) ? indexData.sectionDefinitions : [];
        let list = [];
        if (defs.length > 0 || Number(indexData.rootPageId || 0) > 0) {
            list = defs.map(function (def) {
                return { key: String(def.key), label: String(def.label) };
            });
        } else {
            list = [
                { key: 'guides', label: 'Guides' },
                { key: 'policies', label: 'Policies' },
                { key: 'decisions', label: 'Decisions' },
            ];
        }
        const uncat = indexData.sections && indexData.sections.uncategorized;
        if (indexData.includeUncategorized || (Array.isArray(uncat) && uncat.length > 0)) {
            list.push({ key: 'uncategorized', label: i18n.uncategorized || 'Uncategorized' });
        }
        return list;
    }

    function updateIndexView(indexRoot, indexData) {
        if (!indexRoot || !indexData) {
            return;
        }

        const totalEl = indexRoot.querySelector('[data-wp-mem-wiki-total]');
        const verifiedEl = indexRoot.querySelector('[data-wp-mem-wiki-verified]');
        const needsEl = indexRoot.querySelector('[data-wp-mem-wiki-needs-review]');

        if (totalEl) {
            totalEl.textContent = String(indexData.totalPages || 0);
        }
        if (verifiedEl) {
            verifiedEl.textContent = String((indexData.countsByStatus && indexData.countsByStatus.verified) || 0);
        }
        if (needsEl) {
            needsEl.textContent = String((indexData.countsByStatus && indexData.countsByStatus.needs_review) || 0);
        }

        const nestedSection = indexRoot.querySelector('[data-wp-mem-wiki-nested-homes]');
        if (nestedSection) {
            const homes = indexData.nestedHomes || [];
            const list = nestedSection.querySelector('ul');
            list.replaceChildren();
            for (const home of homes) {
                const item = document.createElement('li');
                item.setAttribute('data-wp-mem-wiki-nested-home', String(home.id));
                const link = document.createElement('a');
                link.href = home.url || '#';
                const title = document.createElement('strong');
                title.textContent = home.title;
                link.appendChild(title);
                item.appendChild(link);
                list.appendChild(item);
            }
            nestedSection.hidden = homes.length === 0;
        }

        const container = indexRoot.querySelector('[data-wp-mem-wiki-sections-container]');
        const sectionsList = resolveSectionsList(indexData);
        const defs = Array.isArray(indexData.sectionDefinitions) ? indexData.sectionDefinitions : [];

        if (container) {
            container.textContent = '';
            sectionsList.forEach(function (sec) {
                const sectionEl = document.createElement('section');
                sectionEl.className = 'wp-mem-wiki-section';
                sectionEl.setAttribute('data-wp-mem-wiki-section', sec.key);
                sectionEl.style.marginBottom = '24px';
                const items = (indexData.sections && indexData.sections[sec.key]) || [];
                renderSectionItems(sectionEl, sec.label, items, defs);
                container.appendChild(sectionEl);
            });
        } else {
            sectionsList.forEach(function (sec) {
                const sectionEl = indexRoot.querySelector('[data-wp-mem-wiki-section="' + sec.key + '"]');
                if (sectionEl && indexData.sections) {
                    renderSectionItems(sectionEl, sec.label, indexData.sections[sec.key] || [], defs);
                }
            });
        }

        if (typeof indexData.rootPageId === 'number') {
            indexRoot.setAttribute('data-root-page-id', String(indexData.rootPageId));
        }
    }

    function updateMetaBoxView(metaBox, pageData) {
        if (!metaBox || !pageData) {
            return;
        }

        const categoryField = metaBox.querySelector('#wp-mem-wiki-category');
        const originalCategory = metaBox.querySelector('[name="wp_mem_wiki_original_category"]');
        if (categoryField && originalCategory) {
            categoryField.value = pageData.wikiCategory || '';
            originalCategory.value = categoryField.value;
        }
        const badge = metaBox.querySelector('[data-wp-mem-wiki-status-badge]');
        if (badge) {
            badge.textContent = formatStatusLabel(pageData.reviewStatus);
        }

        const statusSelect = metaBox.querySelector('#wp-mem-wiki-review-status');
        if (statusSelect) {
            const expiredOption = statusSelect.querySelector('option[value="expired"]');
            if (expiredOption && !pageData.reviewExpired) {
                expiredOption.remove();
            }
            if (pageData.reviewStatus) {
                statusSelect.value = pageData.reviewExpired ? 'expired' : pageData.reviewStatus;
            }
        }

        const metaEl = metaBox.querySelector('[data-wp-mem-wiki-review-meta]');
        if (metaEl) {
            if (pageData.reviewedByName && pageData.reviewedAt) {
                metaEl.textContent = (i18n.reviewedMeta || 'Last reviewed by %1$s on %2$s')
                    .replace('%1$s', pageData.reviewedByName)
                    .replace('%2$s', pageData.reviewedAt);
            } else {
                metaEl.textContent = i18n.notReviewed || 'Not yet reviewed.';
            }
        }

        const expiryEl = metaBox.querySelector('[data-wp-mem-wiki-expiry]');
        if (expiryEl) {
            expiryEl.textContent = formatExpirySummary(pageData);
        }

        const expiryInput = metaBox.querySelector('#wp-mem-wiki-review-expires-at');
        if (expiryInput) {
            setExpiryInput(expiryInput, pageData);
        }

        const initialStatus = metaBox.querySelector('input[name="wp_mem_wiki_initial_status"]');
        if (initialStatus) {
            initialStatus.value = pageData.reviewExpired ? 'expired' : pageData.reviewStatus || '';
        }
        const initialNote = metaBox.querySelector('input[name="wp_mem_wiki_initial_note"]');
        if (initialNote) {
            initialNote.value = pageData.reviewNote || '';
        }
        const initialExpiry = metaBox.querySelector('input[name="wp_mem_wiki_initial_expires_at"]');
        if (initialExpiry && expiryInput) {
            initialExpiry.value = expiryInput.defaultValue;
        }
    }

    // Gutenberg saves the page and its legacy metaboxes separately. Wait for
    // both writes before refreshing a previously verified page's review.
    if (window.wp?.data?.subscribe && window.wp.apiFetch && document.querySelector('[data-wp-mem-wiki-metabox]')) {
        let saving = false;
        window.wp.data.subscribe(() => {
            const editor = window.wp.data.select('core/editor');
            if (!editor) return;
            if (editor.isSavingPost() || window.wp.data.select('core/edit-post')?.isSavingMetaBoxes?.()) {
                saving = true;
                return;
            }
            if (!saving) return;
            saving = false;
            const box = /** @type {HTMLElement | null} */ (document.querySelector('[data-wp-mem-wiki-metabox]'));
            const initial = /** @type {HTMLInputElement | null} */ (box?.querySelector('[name="wp_mem_wiki_initial_status"]'));
            if (initial?.value !== 'verified' || !editor.didPostSaveRequestSucceed()) return;
            window.wp.apiFetch({ path: '/wp-mem/v1/document/' + box.dataset.pageId + '?_fields=wiki' }).then(({ wiki }) => {
                if (wiki?.reviewStatusReason === 'content_changed' && initial.value === 'verified') {
                    updateMetaBoxView(box, { ...wiki, wikiCategory: wiki.category });
                }
            }).catch(() => setFeedback(box, i18n.error));
        });
    }

    document.addEventListener('change', async function (event) {
        const select = /** @type {HTMLSelectElement | null} */ (event.target && /** @type {Element} */ (event.target).closest('[data-wp-mem-wiki-section-select]'));
        if (!select) {
            return;
        }

        const pageId = Number(select.getAttribute('data-page-id'));
        if (!pageId) {
            return;
        }

        const indexRoot = select.closest('[data-wp-mem-wiki-index]');
        const rootId = indexRoot ? Number(indexRoot.getAttribute('data-root-page-id') || 0) : 0;
        const payload = { section: select.value || '' };
        if (rootId > 0) {
            payload.root_page_id = rootId;
        }

        select.disabled = true;
        try {
            const result = await postJson(config.restBase + '/pages/' + pageId + '/section', payload);
            if (!result || !result.index) {
                throw new Error(i18n.sectionError || 'Could not update page section.');
            }
            if (indexRoot) {
                updateIndexView(indexRoot, result.index);
                const nextSelect = /** @type {HTMLElement | null} */ (indexRoot.querySelector(
                    '[data-wp-mem-wiki-row="' + pageId + '"] [data-wp-mem-wiki-section-select]'
                ));
                if (nextSelect && typeof nextSelect.focus === 'function') {
                    nextSelect.focus();
                }
            }
            setFeedback(indexRoot, i18n.sectionUpdated || 'Page section updated.');
        } catch (err) {
            select.value = select.dataset.savedSection || '';
            setFeedback(indexRoot, err.message || i18n.sectionError || 'Could not update page section.');
        } finally {
            if (select.isConnected) {
                select.disabled = false;
                if (document.activeElement === document.body && typeof select.focus === 'function') {
                    select.focus();
                }
            }
        }
    });

    document.addEventListener('click', async function (event) {
        const homeButton = /** @type {HTMLButtonElement | null} */ (event.target && /** @type {Element} */ (event.target).closest('[data-wp-mem-wiki-home-action]'));
        if (homeButton) {
            const action = homeButton.getAttribute('data-wp-mem-wiki-home-action');
            const pageId = Number(homeButton.getAttribute('data-page-id'));
            if (!pageId || (action !== 'enable' && action !== 'disable')) {
                return;
            }

            event.preventDefault();
            const metaBox = homeButton.closest('[data-wp-mem-wiki-metabox]');
            const enable = action === 'enable';
            homeButton.disabled = true;
            try {
                const result = await postJson(config.restBase + '/pages/' + pageId + '/home', { enabled: enable });
                const isHome = Boolean(result && result.isHome);
                homeButton.setAttribute('data-wp-mem-wiki-home-action', isHome ? 'disable' : 'enable');
                homeButton.textContent = isHome
                    ? i18n.undoWiki || 'Undo wiki'
                    : i18n.turnIntoWiki || 'Turn into wiki';
                const checkbox = /** @type {HTMLInputElement | null} */ (metaBox ? metaBox.querySelector('#wp-mem-wiki-home') : null);
                if (checkbox) {
                    checkbox.checked = isHome;
                }
                setFeedback(
                    metaBox,
                    isHome
                        ? i18n.homeEnabled || 'Turned into a wiki.'
                        : i18n.homeDisabled || 'Wiki mode removed.',
                );
            } catch (err) {
                setFeedback(metaBox, err.message || i18n.error || 'Could not update wiki mode.');
            } finally {
                homeButton.disabled = false;
                if (homeButton.isConnected && typeof homeButton.focus === 'function') {
                    homeButton.focus();
                }
            }
            return;
        }

        const button = /** @type {HTMLButtonElement | null} */ (event.target && /** @type {Element} */ (event.target).closest('[data-wp-mem-wiki-action]'));
        if (!button) {
            return;
        }

        const status = button.getAttribute('data-wp-mem-wiki-action');
        const pageId = Number(button.getAttribute('data-page-id'));
        if (!pageId || (status !== 'verified' && status !== 'needs_review')) {
            return;
        }

        event.preventDefault();

        const indexRoot = button.closest('[data-wp-mem-wiki-index]');
        const metaBox = button.closest('[data-wp-mem-wiki-metabox]');
        const container = indexRoot || metaBox;

        const payload = { status: status };

        if (metaBox) {
            const noteField = /** @type {HTMLInputElement | HTMLTextAreaElement | null} */ (metaBox.querySelector('#wp-mem-wiki-review-note'));
            const categoryField = /** @type {HTMLInputElement | HTMLSelectElement | null} */ (metaBox.querySelector('#wp-mem-wiki-category'));
            const originalCategory = /** @type {HTMLInputElement | null} */ (metaBox.querySelector('[name="wp_mem_wiki_original_category"]'));
            const expiryField = /** @type {HTMLInputElement | null} */ (metaBox.querySelector('#wp-mem-wiki-review-expires-at'));
            payload.note = noteField ? noteField.value : '';
            if (categoryField && originalCategory && categoryField.value !== originalCategory.value) {
                payload.category = categoryField.value;
            }
            if (status === 'verified' && expiryField) {
                payload.expires_at = expiryValue(expiryField);
            }
        } else {
            const row = button.closest('[data-wp-mem-wiki-row]');
            const noteInput = /** @type {HTMLInputElement | null} */ (row ? row.querySelector('input[name="note"]') : null);
            const expiryInput = /** @type {HTMLInputElement | null} */ (row ? row.querySelector('input[name="expires_at"]') : null);
            payload.note = noteInput ? noteInput.value : '';
            if (status === 'verified' && expiryInput) {
                payload.expires_at = expiryValue(expiryInput);
            }
            if (indexRoot) {
                const rootId = Number(indexRoot.getAttribute('data-root-page-id') || 0);
                if (rootId > 0) {
                    payload.root_page_id = rootId;
                }
            }
        }

        button.disabled = true;
        let restoredFocus = false;
        try {
            const result = await postJson(config.restBase + '/pages/' + pageId + '/review', payload);
            if (metaBox && result && result.page) {
                updateMetaBoxView(metaBox, result.page);
            }
            if (indexRoot && result && result.index) {
                updateIndexView(indexRoot, result.index);
                const nextButton = /** @type {HTMLElement | null} */ (
                    indexRoot.querySelector(
                        '[data-wp-mem-wiki-row="' + pageId + '"] [data-wp-mem-wiki-action="' + status + '"]'
                    ) ||
                    indexRoot.querySelector('[data-wp-mem-wiki-row="' + pageId + '"] button, [data-wp-mem-wiki-row="' + pageId + '"] a')
                );
                if (nextButton && typeof nextButton.focus === 'function') {
                    nextButton.focus();
                    restoredFocus = true;
                }
            }
            setFeedback(container, i18n.updated || 'Review status updated.');
        } catch (err) {
            setFeedback(container, err.message || i18n.error || 'Could not update wiki review status.');
        } finally {
            button.disabled = false;
            if (!restoredFocus && button.isConnected && typeof button.focus === 'function') {
                button.focus();
            }
        }
    });

    const rootForm = document.querySelector('[data-wp-mem-wiki-root-form]');
    if (rootForm) {
        rootForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            const indexRoot = rootForm.closest('[data-wp-mem-wiki-index]');
            const select = /** @type {HTMLSelectElement | null} */ (rootForm.querySelector('#wp-mem-wiki-root-select'));
            const rootPageId = select ? Number(select.value || 0) : 0;

            try {
                const result = await postJson(config.restBase + '/root', { root_page_id: rootPageId });
                if (indexRoot && result && result.index) {
                    updateIndexView(indexRoot, result.index);
                }
                setFeedback(indexRoot, i18n.rootUpdated || 'Wiki root updated.');
            } catch (err) {
                setFeedback(indexRoot, err.message || i18n.error || 'Could not update wiki root.');
            }
        });
    }
})();
