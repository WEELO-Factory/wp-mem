import { createPortal, useEffect, useLayoutEffect, useRef, useState } from '@wordpress/element';
import { Button, Flex, Icon, MenuItem, Notice, SearchControl, TextControl, TextareaControl } from '@wordpress/components';
import { caution, check, chevronDown, chevronUp, closeSmall, copy, external, info, page as pageIcon, search } from '@wordpress/icons';
import { useWorkspace, useResource, useEvent, Loading, FormDialog, post } from './ui.jsx';
import { compactActionLabel } from './responsive.mjs';
import { sharingLabel } from './tree.mjs';
import { mountReaderBlocks } from './reader.mjs';
import {
    documentRoute,
    readerContent,
    sanitizeHtmlToFragment,
    mountPdfPreviews,
    resolveCalloutIcon,
    stepMatchIndex,
    isSafeSameOriginUrl,
    highlightMatches,
    clearHighlights,
    captureFindContext,
    restoreFindContext,
    parseDocumentAnchor,
    findAnchorTarget,
    parseWorkspaceReadLink,
    formatRelatedPageInfo,
    extractCodeElementText,
    copyCodeText,
} from './document.mjs';

const CALLOUT_ICONS = {
    info,
    alert: caution,
    check,
    note: pageIcon,
};

function CalloutIcons({ items }) {
    return items.map((entry) =>
        createPortal(
            <Icon icon={CALLOUT_ICONS[entry.icon] || info} size={20} className="wp-mem-callout__svg" />,
            entry.target,
            entry.key
        )
    );
}
import { EmbeddedDatabases, RecordProperties } from './databases.jsx';
import { useResharingSummary } from './sharing.jsx';
import { ResharingStatus } from './resharing.jsx';
import { NewPageAudienceBar } from './initial-access.jsx';
import { wikiReviewedSummary, wikiStatusLabel } from './wiki.mjs';
import { shouldShowWikiStatusBar } from './wiki-home.mjs';
import { WikiHomeIndex, WikiHomeToggle } from './wiki-home.jsx';
import { WikiSectionPicker } from './wiki-sections.jsx';
import { wikiOwnerLabel, wikiReturnLabel } from './wiki-inventory.mjs';
import { wikiExpirySummary, wikiReviewPayload } from './wiki-expiry.mjs';
import { WikiReviewFields } from './wiki-review.jsx';

function Find({ target, inputRef, contentVersion, close }) {
    const [q, set] = useState('');
    const [matches, show] = useState([]);
    const [current, select] = useState(null);
    const field = useRef(/** @type {HTMLElement | undefined} */ (undefined));
    useLayoutEffect(() => {
        const input = inputRef?.current || field.current?.querySelector('input');
        input?.focus({ preventScroll: true });
    }, [inputRef]);
    useLayoutEffect(() => {
        const marks = highlightMatches(target.current, q);
        show(marks);
        select(marks.length ? 0 : null);
        return () => clearHighlights(marks);
    }, [q, target, contentVersion]);
    useLayoutEffect(() => {
        const mark = matches[current];
        if (!mark) return;
        mark.setAttribute('aria-current', 'true');
        mark.scrollIntoView({ block: 'center' });
        return () => mark.removeAttribute('aria-current');
    }, [matches, current]);
    const step = (direction) => select(stepMatchIndex(matches.length, current, direction));
    const countLabel = `${current === null ? 0 : current + 1} / ${matches.length}`;
    const noMatches = Boolean(q) && matches.length === 0;
    return (
        <Flex
            ref={field}
            className="wm-find"
            role="search"
            aria-label="Find in page"
            align="center"
            gap={2}
            onKeyDown={(e) => {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();
                    close();
                    return;
                }
                if (e.key === 'Enter' && !e.isComposing && e.target?.tagName === 'INPUT') {
                    e.preventDefault();
                    step(e.shiftKey ? 'previous' : 'next');
                }
            }}
        >
            <SearchControl ref={inputRef} label="Find in page" value={q} onChange={set} __nextHasNoMarginBottom />
            <span
                className="wm-find__count"
                role="status"
                aria-label={noMatches ? `No matches (${countLabel})` : undefined}
            >
                {countLabel}
            </span>
            <Button label="Previous match" icon={chevronUp} onClick={() => step('previous')} />
            <Button label="Next match" icon={chevronDown} onClick={() => step('next')} />
            <Button label="Close find" icon={closeSmall} onClick={close} />
        </Flex>
    );
}

function WikiStatusBar({ page }) {
    const { app, route, syncWikiShortcuts } = useWorkspace();
    const [wiki, setWiki] = useState(page.wiki || {});
    const [draft, setDraft] = useState(/** @type {Record<string, any>} */ ({}));
    const [busy, setBusy] = useState('');
    const [feedback, setFeedback] = useState('');
    const barRef = useRef(/** @type {HTMLDivElement | null} */ (null));
    const pendingFocusRef = useRef('');

    useEffect(() => {
        setWiki(page.wiki || {});
        if (!page.wiki?.canReview) {
            setDraft({});
            setFeedback('');
        }
    }, [page.wiki]);

    useLayoutEffect(() => {
        if (!pendingFocusRef.current || busy || !barRef.current) return;
        const action = pendingFocusRef.current;
        pendingFocusRef.current = '';
        const selector =
            action === 'section'
                ? '[data-wp-mem-wiki-section-select]'
                : `[data-wp-mem-wiki-action="${action}"]`;
        const btn = /** @type {HTMLElement | null} */ (barRef.current.querySelector(selector));
        if (btn && typeof btn.focus === 'function') {
            btn.focus({ preventScroll: true });
        }
    }, [wiki, busy]);

    const wikiOrigin = route?.wikiOrigin || null;
    const showStatus = shouldShowWikiStatusBar(wiki, wikiOrigin);
    if (!showStatus && !wikiOrigin) {
        return null;
    }

    const showReview = showStatus && (!wiki.isRoot || wiki.category || wiki.section || wiki.reviewStatus);
    const availableSections = Array.isArray(wiki.availableSections) ? wiki.availableSections : [];
    const showSectionControl = Boolean(showReview && !wiki.isRoot && wiki.canReview && availableSections.length > 0);

    const submitSection = async (nextSection) => {
        setBusy('section');
        setFeedback('');
        pendingFocusRef.current = 'section';
        try {
            const result = await post(app, `/wiki/pages/${page.id}/section`, {
                section: nextSection,
                root_page_id: Number(wiki.rootPageId || 0),
            });
            if (result?.page) {
                setWiki((prev) => ({
                    ...prev,
                    category: result.page.wikiCategory,
                    section: result.page.section,
                    sectionLabel: result.page.sectionLabel,
                }));
            }
            syncWikiShortcuts(result?.index);
            setFeedback('Page section updated.');
        } catch (error) {
            setFeedback(error.message || 'Could not update page section.');
        } finally {
            setBusy('');
        }
    };

    const expirySummary = wikiExpirySummary(wiki);
    const submitReview = async (status) => {
        setBusy(status);
        setFeedback('');
        pendingFocusRef.current = status;
        try {
            const result = await post(app, `/wiki/pages/${page.id}/review`, {
                ...wikiReviewPayload(wiki, status, draft),
                root_page_id: Number(wiki.rootPageId || 0),
            });
            if (result?.page) {
                setWiki((prev) => ({
                    ...prev,
                    reviewStatus: result.page.reviewStatus,
                    reviewStatusLabel: wikiStatusLabel(result.page.reviewStatus),
                    reviewedBy: result.page.reviewedBy,
                    reviewedByName: result.page.reviewedByName,
                    reviewedAt: result.page.reviewedAt,
                    reviewNote: result.page.reviewNote,
                    reviewExpiresAt: result.page.reviewExpiresAt ?? null,
                    reviewExpiresAtLocal: result.page.reviewExpiresAtLocal ?? null,
                    reviewExpiresAtInput: result.page.reviewExpiresAtInput ?? null,
                    reviewExpired: Boolean(result.page.reviewExpired),
                    reviewStatusReason: result.page.reviewStatusReason ?? null,
                    siteTimezone: result.page.siteTimezone || prev.siteTimezone || 'UTC',
                }));
                setDraft({});
            }
            app.emit('pages-changed');
            setFeedback('Review status updated.');
        } catch (error) {
            setFeedback(error.message || 'Could not update wiki review status.');
        } finally {
            setBusy('');
        }
    };

    return (
        <section className="wm-wiki-bar" aria-label="Wiki review status" ref={barRef} data-wp-mem-doc-wiki="">
            <Flex direction="column" expanded={false} gap={2} align="stretch">
                <Flex justify="flex-start" wrap gap={3} align="center">
                    {showReview && (
                        <span>
                            <strong>Section:</strong>{' '}
                            <span data-wp-mem-wiki-section-badge="">{wiki.sectionLabel || 'Uncategorized'}</span>
                        </span>
                    )}
                    {showReview && (
                        <span>
                            <strong>Wiki status:</strong>{' '}
                            <span data-wp-mem-wiki-status-badge="">
                                {wiki.reviewStatusLabel || wikiStatusLabel(wiki.reviewStatus)}
                            </span>
                        </span>
                    )}
                    {showReview && (
                        <span>
                            {wikiReviewedSummary(wiki)}
                            {wiki.reviewNote ? ` · ${wiki.reviewNote}` : ''}
                        </span>
                    )}
                    {showReview && expirySummary && <span data-wp-mem-wiki-expiry="">{expirySummary}</span>}
                    {wiki.rootPageId > 0 && !wiki.isRoot && wiki.rootTitle && (
                        <Button variant="link" onClick={() => app.go('read', wiki.rootPageId)}>
                            {wiki.rootTitle}
                        </Button>
                    )}
                    {wikiOrigin && (
                        <Button
                            variant="secondary"
                            size="small"
                            data-wp-mem-wiki-return=""
                            onClick={() =>
                                app.go('wiki', wikiOrigin.rootPageId || 0, { wikiState: wikiOrigin })
                            }
                        >
                            {wikiReturnLabel(wikiOrigin)}
                        </Button>
                    )}
                    {wiki.isRoot && wiki.rootPageId > 0 && (
                        <>
                            <Button
                                variant="secondary"
                                size="small"
                                onClick={() =>
                                    app.go('wiki', wiki.rootPageId, {
                                        wikiState: { rootPageId: wiki.rootPageId, tab: 'all_pages' },
                                    })
                                }
                            >
                                All pages
                            </Button>
                            <Button
                                variant="secondary"
                                size="small"
                                onClick={() =>
                                    app.go('wiki', wiki.rootPageId, {
                                        wikiState: { rootPageId: wiki.rootPageId, tab: 'owned' },
                                    })
                                }
                            >
                                Pages I own
                            </Button>
                        </>
                    )}
                    {(wiki.rootPageId > 0 || wiki.isRoot || wiki.inWiki) && (
                        <Button variant="link" onClick={() => app.go('wiki')}>
                            Team Wiki
                        </Button>
                    )}
                </Flex>
                {showReview && wiki.canReview && (
                    <Flex justify="flex-start" align="flex-end" wrap gap={2}>
                        {showSectionControl && (
                            <WikiSectionPicker
                                pageId={page.id}
                                title={page.title}
                                value={wiki.section || ''}
                                sections={availableSections}
                                busy={Boolean(busy)}
                                onChange={submitSection}
                            />
                        )}
                        <WikiReviewFields
                            item={wiki}
                            title={page.title}
                            draft={draft}
                            onChange={setDraft}
                            busy={Boolean(busy)}
                        />
                        <Button
                            variant="secondary"
                            disabled={Boolean(busy)}
                            data-wp-mem-wiki-action="verified"
                            data-page-id={String(page.id)}
                            onClick={() => submitReview('verified')}
                        >
                            Mark verified
                        </Button>
                        <Button
                            variant="tertiary"
                            disabled={Boolean(busy)}
                            data-wp-mem-wiki-action="needs_review"
                            data-page-id={String(page.id)}
                            onClick={() => submitReview('needs_review')}
                        >
                            Needs review
                        </Button>
                    </Flex>
                )}
                {feedback && (
                    <p role="status" aria-live="polite" data-wp-mem-wiki-feedback="">
                        {feedback}
                    </p>
                )}
            </Flex>
        </section>
    );
}

function CodeBlockBar({ wrapper, code }) {
    const [wrapped, setWrapped] = useState(true);
    const language = code.closest('pre')?.className.match(/(?:^|\s)language-([a-z0-9_+#.-]+)/i)?.[1];
    const [status, setStatus] = useState({ state: 'idle', message: '' });
    const resetTimer = useRef(null);

    useEffect(() => {
        wrapper.classList.toggle('wm-code-block--nowrap', !wrapped);
    }, [wrapper, wrapped]);

    useEffect(() => () => {
        if (resetTimer.current) clearTimeout(resetTimer.current);
    }, []);

    const handleCopy = async () => {
        if (resetTimer.current) {
            clearTimeout(resetTimer.current);
            resetTimer.current = null;
        }
        const text = extractCodeElementText(code);
        const result = await copyCodeText({
            text,
            codeElement: code,
            nav: typeof navigator !== 'undefined' ? navigator : null,
            doc: document,
            win: window,
        });
        if (result.ok) {
            setStatus({ state: 'copied', message: 'Code copied to clipboard.' });
            resetTimer.current = setTimeout(() => {
                setStatus({ state: 'idle', message: '' });
                resetTimer.current = null;
            }, 2500);
        } else {
            setStatus({
                state: 'failed',
                message: result.fallbackSelected
                    ? 'Could not copy automatically. Code is selected — press Ctrl+C or ⌘C to copy.'
                    : 'Could not copy automatically. Select the code and press Ctrl+C or ⌘C to copy.',
            });
        }
    };

    return (
        <>
            {language && <span>{language}</span>}
            <span className="wm-code-block__status" role="status" aria-live="polite">
                {status.message}
            </span>
            <Flex className="wm-code-block__toolbar" role="group" aria-label="Code snippet actions" expanded={false} gap={1}>
                <Button
                    size="small"
                    variant="tertiary"
                    aria-pressed={wrapped}
                    onClick={() => setWrapped((prev) => !prev)}
                >
                    Wrap lines
                </Button>
                <Button
                    size="small"
                    variant="tertiary"
                    icon={status.state === 'copied' ? check : copy}
                    onClick={handleCopy}
                >
                    {status.state === 'copied' ? 'Copied' : 'Copy'}
                </Button>
            </Flex>
        </>
    );
}

function Reader({ page }) {
    const { app, route, setHeader, compact } = useWorkspace();
    const { isRecord, emptyMessage } = readerContent(page);
    const resharing = useResharingSummary();
    const [find, showFind] = useState(false);
    const [embeds, setEmbeds] = useState([]);
    const [calloutIcons, setCalloutIcons] = useState([]);
    const [codeBlocks, setCodeBlocks] = useState([]);
    const codeBlockGen = useRef(0);
    const article = useRef(/** @type {HTMLElement | undefined} */ (undefined));
    const body = useRef(/** @type {HTMLDivElement | null} */ (null));
    const scrolled = useRef('');
    const findInput = useRef(/** @type {HTMLElement | undefined} */ (undefined));
    const findOpenRef = useRef(false);
    const findSnapshotRef = useRef(null);
    const preCaptureRef = useRef(null);
    const pendingRestoreRef = useRef(null);
    const pageIdRef = useRef(page.id);

    const focusFindInput = () => {
        const input = /** @type {HTMLInputElement | null} */ (findInput.current || article.current?.querySelector('.wm-find input'));
        if (!input) return;
        input.focus({ preventScroll: true });
        input.select?.();
    };

    const openFind = (trigger = null, captured = null) => {
        if (findOpenRef.current) {
            focusFindInput();
            return;
        }
        findSnapshotRef.current =
            captured && captured.pageId === pageIdRef.current
                ? captured
                : captureFindContext({
                      root: body.current,
                      scope: article.current,
                      doc: document,
                      win: window,
                      pageId: pageIdRef.current,
                      trigger,
                      fallbackFocus: trigger ? document.getElementById('wm-page-options') : null,
                  });
        pendingRestoreRef.current = null;
        findOpenRef.current = true;
        showFind(true);
    };

    const closeFind = () => {
        preCaptureRef.current = null;
        pendingRestoreRef.current = findSnapshotRef.current;
        findSnapshotRef.current = null;
        findOpenRef.current = false;
        showFind(false);
    };

    useLayoutEffect(() => {
        setHeader({
            ...page,
            page,
            actions: (
                <>
                    <Button
                        icon={search}
                        label="Find in page"
                        showTooltip={compact ? false : undefined}
                        onMouseDown={(event) => {
                            if (findOpenRef.current) return;
                            preCaptureRef.current = captureFindContext({
                                root: body.current,
                                scope: article.current,
                                doc: document,
                                win: window,
                                pageId: pageIdRef.current,
                                trigger: event.currentTarget,
                                fallbackFocus: document.getElementById('wm-page-options'),
                            });
                        }}
                        onClick={(event) => {
                            const pre = preCaptureRef.current;
                            preCaptureRef.current = null;
                            openFind(event.currentTarget, event.detail > 0 ? pre : null);
                        }}
                    >
                        {compactActionLabel(compact, 'Find in page')}
                    </Button>
                    <WikiHomeToggle page={page} />
                    {app.config.canCreate && page.postType === 'page' && (
                        <Button variant="secondary" onClick={() => app.go('new', page.id)}>
                            New subpage
                        </Button>
                    )}
                    {page.canEdit && (
                        <Button variant="primary" onClick={() => app.go('edit', page.id)}>
                            Edit
                        </Button>
                    )}
                </>
            ),
        });
    }, [page, compact]);

    useLayoutEffect(() => {
        const pageChanged = pageIdRef.current !== page.id;
        pageIdRef.current = page.id;
        if (pageChanged) {
            findSnapshotRef.current = null;
            preCaptureRef.current = null;
            pendingRestoreRef.current = null;
            if (findOpenRef.current) {
                findOpenRef.current = false;
                showFind(false);
            }
        }
        const { fragment } = sanitizeHtmlToFragment(page.html, document);
        mountReaderBlocks(fragment, page.readerBlocks);
        for (const task of fragment.querySelectorAll('[data-wp-mem-checklist]')) {
            const checklist = /** @type {HTMLElement} */ (task);
            if (!page.canEdit || Number(checklist.dataset.postId) !== Number(page.id)) {
                checklist.dataset.editable = 'false';
                for (const input of checklist.querySelectorAll('input')) input.disabled = true;
            }
        }
        body.current.replaceChildren(fragment);
        mountPdfPreviews(body.current, page.pdfPreviews, {
            origin: location.origin,
            navigator: window.navigator,
            doc: document,
        });
        const iconSlots = [];
        let iconIdx = 0;
        for (const callout of body.current.querySelectorAll('aside.wp-mem-callout')) {
            const slot = callout.querySelector(':scope > .wp-mem-callout__icon');
            if (!slot) continue;
            slot.replaceChildren();
            const icon = resolveCalloutIcon(/** @type {HTMLElement} */ (callout).dataset.tone, /** @type {HTMLElement} */ (callout).dataset.icon);
            iconSlots.push({ target: slot, icon, key: `${page.id}:${iconIdx++}:${icon}` });
        }
        setCalloutIcons(iconSlots);
        codeBlockGen.current += 1;
        const mountedCodeBlocks = [];
        for (const [index, pre] of Array.from(body.current.querySelectorAll('pre.wp-block-code')).entries()) {
            const parent = pre.parentNode;
            if (!parent) continue;
            const wrapper = document.createElement('div');
            wrapper.className = 'wm-code-block';
            const bar = document.createElement('div');
            bar.className = 'wm-code-block__bar';
            parent.insertBefore(wrapper, pre);
            wrapper.append(bar, pre);
            mountedCodeBlocks.push({
                key: `${page.id}-${codeBlockGen.current}-${index}`,
                wrapper,
                bar,
                code: pre.querySelector('code') || pre,
            });
        }
        setCodeBlocks(mountedCodeBlocks);
        const containers = Array.from(body.current.querySelectorAll('[data-wp-mem-embed-db]'));
        for (const target of containers) target.replaceChildren();
        setEmbeds(containers);
        document.dispatchEvent(new CustomEvent('wp-mem:document-rendered'));
        const anchorKey =
            route.anchor && Number(route.id) === Number(page.id)
                ? `${route.generation || 0}:${page.id}:${route.anchor}`
                : '';
        if (anchorKey && scrolled.current !== anchorKey) {
            scrolled.current = anchorKey;
            findAnchorTarget(body.current, route.anchor)?.scrollIntoView({ block: 'start' });
        }
        const keydown = (event) => {
            if (
                (event.metaKey || event.ctrlKey) &&
                !event.altKey &&
                !event.shiftKey &&
                event.key.toLowerCase() === 'f' &&
                !document.querySelector('[role="dialog"]')
            ) {
                event.preventDefault();
                preCaptureRef.current = null;
                openFind(null, null);
            }
        };
        document.addEventListener('keydown', keydown);
        return () => document.removeEventListener('keydown', keydown);
    }, [page, route.anchor, route.generation, route.id]);
    useLayoutEffect(() => {
        if (find || !pendingRestoreRef.current) return;
        const snapshot = pendingRestoreRef.current;
        pendingRestoreRef.current = null;
        restoreFindContext(snapshot, {
            root: body.current,
            scope: article.current,
            doc: document,
            win: window,
            pageId: page.id,
        });
    }, [find, page.id]);
    useEffect(() => {
        return () => {
            findOpenRef.current = false;
            findSnapshotRef.current = null;
            preCaptureRef.current = null;
            pendingRestoreRef.current = null;
        };
    }, []);
    const layout = page.readerLayout ?? {};
    const heading = <h1>{page.sourceIcon && <span aria-hidden="true">{page.sourceIcon} </span>}{page.title || '(Untitled)'}</h1>;
    const bodyClasses = ['wm-doc-body', 'wp-mem-reading-content'];
    if (layout.fontFamily) bodyClasses.push(`has-${layout.fontFamily}-font-family`);
    if (layout.fontSize) bodyClasses.push(`has-${layout.fontSize}-font-size`);
    return (
        <article className={layout.fullWidth ? 'wm-screen wm-reader-full' : 'wm-screen'} ref={article}>
            {find && <Find target={body} inputRef={findInput} contentVersion={embeds} close={closeFind} />}
            {!layout.titleAfter && heading}
            <p>
                {[
                    page.postType === 'post' && 'Post',
                    page.statusLabel,
                    sharingLabel(page, { detail: true }),
                    page.ownerId === undefined && page.authorName,
                    page.modifiedFormatted,
                    page.sourceEditedAt && 'Edited in Notion on ' + page.sourceEditedAt,
                ]
                    .filter(Boolean)
                    .join(' · ')}
                {page.ownerId !== undefined && (
                    <span data-wp-mem-page-owner="">
                        {' · '}Owner: {wikiOwnerLabel(page)}
                        {!page.ownerId && page.canReassignOwner && page.nativeEditUrl && (
                            <> · <a href={page.nativeEditUrl}>Set Author in WordPress</a></>
                        )}
                    </span>
                )}
            </p>
            <ResharingStatus resharing={resharing} />
            <WikiStatusBar key={page.id} page={page} />
            {isRecord && <RecordProperties key={page.id} page={page} />}
            <div
                className={bodyClasses.join(' ')}
                ref={body}
                onClick={(event) => {
                    const href = /** @type {HTMLElement} */ (event.target).closest('a')?.getAttribute('href');
                    const workspacePageId = parseWorkspaceReadLink(href, location.origin);
                    if (workspacePageId) {
                        event.preventDefault();
                        app.go('read', workspacePageId);
                        return;
                    }
                    const anchor = parseDocumentAnchor(href);
                    if (!anchor) return;
                    event.preventDefault();
                    findAnchorTarget(body.current, anchor)?.scrollIntoView({ block: 'start' });
                }}
            />
            {emptyMessage && <p>{emptyMessage}</p>}
            {layout.titleAfter && heading}
            <CalloutIcons items={calloutIcons} />
            {codeBlocks.map((item) =>
                createPortal(<CodeBlockBar wrapper={item.wrapper} code={item.code} />, item.bar, item.key)
            )}
            <EmbeddedDatabases elements={embeds} pageId={page.id} canEditPage={Boolean(page.canEdit)} />
            <WikiHomeIndex page={page} />
            {!page.wiki?.isHome && page.children?.length > 0 && (
                <section>
                    <h2>Subpages</h2>
                    {page.children.map((child) => (
                        <MenuItem key={child.id} icon={pageIcon} onClick={() => app.go('read', child.id)}>
                            {child.title || '(Untitled)'}
                        </MenuItem>
                    ))}
                </section>
            )}
            {page.relatedPages?.length > 0 && (
                <section aria-label="Related pages" data-wp-mem-related-pages="">
                    <h2>Related pages</h2>
                    {page.relatedPages.map((item) => (
                        <MenuItem
                            key={item.id}
                            icon={pageIcon}
                            info={formatRelatedPageInfo(item)}
                            onClick={() => app.go('read', item.id)}
                        >
                            {item.title || '(Untitled)'}
                        </MenuItem>
                    ))}
                </section>
            )}
        </article>
    );
}

function Editor({ initial }) {
    const { app, setHeader, toggle, compact } = useWorkspace();
    const isPost = initial.postType === 'post';
    const [page, setPage] = useState(initial);
    const [state, update] = useState(/** @type {{ title: string, content: string, dirty: boolean, saving?: boolean }} */ ({
        title: initial.title || '',
        content: initial.rawContent || '',
        dirty: false,
    }));
    const [discard, confirm] = useState(false);
    const [keepPrivate, setKeepPrivate] = useState(false);
    const [previewParentId, setPreviewParentId] = useState(Number(initial.parentId || 0));
    const [audiencePreview, setAudiencePreview] = useState(initial.initialAccessPreview || null);
    const keepPrivateRef = useRef(false);
    const pending = useRef(null);
    const iframe = useRef(/** @type {HTMLIFrameElement | undefined} */ (undefined));
    const send = (command, extra = {}) =>
        iframe.current?.contentWindow?.postMessage({ type: 'wp-mem:workspace', command, ...extra }, location.origin);
    const togglePrivate = (value) => {
        const next = Boolean(value);
        keepPrivateRef.current = next;
        setKeepPrivate(next);
        send('set-initial-private', { value: next });
    };
    const finish = (leave) => {
        if (leave) send('allow-unload');
        pending.current?.(leave);
        pending.current = null;
        confirm(false);
    };
    useEffect(() => {
        const off = app.guard(() => {
            if (!state.dirty) return true;
            pending.current?.(false);
            confirm(true);
            return new Promise((resolve) => {
                pending.current = resolve;
            });
        });
        const warn = (event) => {
            if (state.dirty) {
                event.preventDefault();
                event.returnValue = '';
            }
        };
        window.addEventListener('beforeunload', warn);
        return () => {
            off();
            window.removeEventListener('beforeunload', warn);
        };
    }, [state.dirty]);
    useEffect(() => {
        if (isPost || page.id) return;
        let active = true;
        app.api('/initial-access/preview?parentId=' + previewParentId)
            .then((result) => {
                if (active) setAudiencePreview(result);
            })
            .catch(() => {});
        return () => {
            active = false;
        };
    }, [isPost, page.id, previewParentId]);
    useEffect(() => {
        let active = true;
        let refreshId = 0;
        const receive = (event) => {
            if (
                event.origin !== location.origin ||
                !iframe.current ||
                event.source !== iframe.current.contentWindow
            )
                return;
            const msg = event.data;
            if (msg?.type !== 'wp-mem:editor') return;
            if (msg.event === 'duplicated') {
                const copyId = Number(msg.postId || 0);
                if (copyId > 0) {
                    app.emit('pages-changed');
                    app.notice('Page duplicated.', 'success');
                    app.go('edit', copyId);
                }
                return;
            }
            if (msg.event === 'command' && msg.command === 'toggle-sidebar') {
                if (!document.querySelector('[role="dialog"]:not(.wm-sidebar-modal), [role="menu"]')) {
                    toggle('toggle');
                }
                return;
            }
            if (msg.event === 'ready' && keepPrivateRef.current) {
                send('set-initial-private', { value: true });
            }
            if (!isPost && !initial.id && typeof msg.parent === 'number' && Number.isFinite(msg.parent)) {
                setPreviewParentId(msg.parent);
            }
            update((s) => ({
                ...s,
                title: msg.title ?? s.title,
                dirty: Boolean(msg.isDirty),
                saving: Boolean(msg.isSaving),
            }));
            const id = Number(msg.postId || initial.id);
            if (msg.event === 'saved' && id > 0) {
                app.saved(id);
                app.emit('pages-changed');
                app.notice(isPost ? 'Post saved.' : 'Page saved.', 'success');
                const version = ++refreshId;
                app.api('/document/' + id)
                    .then((data) => {
                        if (active && refreshId === version) setPage(data);
                    })
                    .catch((e) => app.notice(e.message, 'error'));
            }
        };
        window.addEventListener('message', receive);
        return () => {
            active = false;
            window.removeEventListener('message', receive);
        };
    }, []);
    const save = async () => {
        if (initial.editUrl) return send('save');
        update((s) => ({ ...s, saving: true }));
        try {
            const saved = await post(app, '/document/' + page.id, { title: state.title, content: state.content });
            setPage(saved);
            update((s) => ({ ...s, dirty: false }));
            app.emit('pages-changed');
            app.notice(isPost ? 'Post saved.' : 'Page saved.', 'success');
        } catch (e) {
            app.notice(e.message, 'error');
        } finally {
            update((s) => ({ ...s, saving: false }));
        }
    };
    useLayoutEffect(() => {
        setHeader({
            title: (state.title || (isPost ? 'New post' : 'New page')) + (state.dirty ? ' *' : ''),
            ancestors: page.ancestors,
            page: page.id ? page : null,
            actions: (
                <>
                    {page.id && (
                        <Button variant="tertiary" onClick={() => app.go('read', page.id)}>
                            Read
                        </Button>
                    )}
                    {isSafeSameOriginUrl(page.nativeEditUrl, location.origin) && (
                        <Button
                            icon={external}
                            label="Open native editor"
                            showTooltip={compact ? false : undefined}
                            target="_blank"
                            rel="noopener"
                            href={page.nativeEditUrl}
                        >
                            {compactActionLabel(compact, 'Open native editor')}
                        </Button>
                    )}
                    <Button variant="primary" disabled={state.saving} isBusy={state.saving} onClick={save}>
                        Save
                    </Button>
                </>
            ),
        });
    }, [state, page, compact]);
    const edit = (key) => (value) => update((s) => ({ ...s, [key]: value, dirty: true }));
    return (
        <>
            {discard && (
                <FormDialog
                    title="Discard unsaved changes?"
                    submit="Discard"
                    destructive
                    close={() => finish(false)}
                    save={() => finish(true)}
                >
                    Your unsaved changes will be lost.
                </FormDialog>
            )}
            {!isPost && !page.id && audiencePreview && (
                <NewPageAudienceBar
                    preview={audiencePreview}
                    keepPrivate={keepPrivate}
                    onTogglePrivate={togglePrivate}
                />
            )}
            {initial.editUrl ? (
                <iframe className="wm-editor" ref={iframe} title="WordPress block editor" src={initial.editUrl} />
            ) : (
                <Flex
                    direction="column"
                    expanded={false}
                    justify="flex-start"
                    align="stretch"
                    className="wm-screen"
                >
                    <TextControl
                        label="Title"
                        value={state.title}
                        onChange={edit('title')}
                        disabled={state.saving}
                        __next40pxDefaultSize
                        __nextHasNoMarginBottom
                    />
                    <TextareaControl
                        label="Content"
                        rows={20}
                        value={state.content}
                        onChange={edit('content')}
                        disabled={state.saving}
                        __nextHasNoMarginBottom
                    />
                </Flex>
            )}
        </>
    );
}

export function Document() {
    const { app, route, revision } = useWorkspace();
    const [initialRoute] = useState(route);
    const creating = initialRoute.view === 'new' || initialRoute.view === 'new-post';
    const createQuery =
        initialRoute.view === 'new-post' ? '?postType=post' : initialRoute.id ? '?parent=' + initialRoute.id : '';
    const result = useResource(
        '/document/' + (creating ? 'new' + createQuery : initialRoute.id),
        initialRoute.view === 'read' ? revision : 0
    );
    useEvent('document-changed', result.retry);
    const data = result.data;
    const mode = documentRoute({
        pageId: data?.id,
        canRead: Boolean(data?.id),
        canEdit: data?.canEdit,
        mode: initialRoute.view,
    });
    useEffect(() => {
        if (initialRoute.view === 'edit' && mode.view === 'read') app.go('read', initialRoute.id);
    }, [mode.view]);
    if (!data) return <Loading resource={result} />;
    if (!creating && mode.view === 'read') return <Reader page={data} />;
    if (
        (creating ? data.canCreate && data.editUrl : mode.view === 'edit') &&
        (!data.editUrl || isSafeSameOriginUrl(data.editUrl, location.origin))
    )
        return <Editor initial={data} />;
    return (
        <Notice status="error" isDismissible={false}>
            This editor is unavailable.
        </Notice>
    );
}
