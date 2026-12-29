import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from '@wordpress/element';
import { Button, Card, CardBody, CardHeader, Flex, Notice, SelectControl } from '@wordpress/components';
import { page as pageIcon } from '@wordpress/icons';
import { FormDialog, Loading, post, query, useResource, useWorkspace } from './ui.jsx';
import {
    canConfigureWikiRoot,
    resolveWikiSections,
    wikiEmptyNotice,
    wikiReviewedSummary,
    wikiStatusLabel,
} from './wiki.mjs';
import {
    DEFAULT_WIKI_STATE,
    WIKI_REVIEW_STATUS_OPTIONS,
    WIKI_TABS,
    nextWikiTabForKey,
    normalizeWikiState,
    reconcileWikiPagination,
    wikiHomeChoices,
    wikiInventoryQueryParams,
    wikiOwnerLabel,
    wikiPageOrigin,
} from './wiki-inventory.mjs';
import { WikiSectionFilter, WikiSectionPicker, WikiSectionsManager } from './wiki-sections.jsx';
import { wikiRootOption } from './tree.mjs';
import { WikiInventory } from './wiki-inventory.jsx';
import { filterWikiItemsByStatus, wikiExpirySummary, wikiReviewPayload } from './wiki-expiry.mjs';
import { WikiReviewFields } from './wiki-review.jsx';

/**
 * @param {object} props
 * @param {any} props.item
 * @param {any} props.busy
 * @param {any} props.draft
 * @param {any} props.sections
 * @param {any} props.onDraftChange
 * @param {any} props.onSectionChange
 * @param {any} props.onReview
 * @param {any} props.onOpen
 */
function WikiRow({ item, busy, draft, sections, onDraftChange, onSectionChange, onReview, onOpen }) {
    const expirySummary = wikiExpirySummary(item);
    return (
        <div className="wm-member-row" data-wp-mem-wiki-row={String(item.id)}>
            <Flex direction="column" expanded={false} gap={2} align="stretch">
                <Flex justify="space-between" wrap gap={2}>
                    <Flex justify="flex-start" wrap gap={2} style={{ minWidth: 0, maxWidth: '100%' }}>
                        <Button variant="link" className="wm-wrap-link" icon={pageIcon} onClick={() => onOpen(item.id)}>
                            {item.title || '(Untitled)'}
                        </Button>
                        <strong data-wp-mem-wiki-status-badge="">{wikiStatusLabel(item.reviewStatus)}</strong>
                        {expirySummary && <span data-wp-mem-wiki-expiry="">{expirySummary}</span>}
                    </Flex>
                    <span className="wm-wiki-path">{Array.isArray(item.path) ? item.path.join(' / ') : ''}</span>
                </Flex>
                <p>
                    <span>
                        <strong>Owner:</strong> {wikiOwnerLabel(item)}
                    </span>
                    {' · '}
                    {wikiReviewedSummary(item)}
                    {item.reviewNote ? ` · ${item.reviewNote}` : ''}
                </p>
                {item.canReview ? (
                    <Flex justify="flex-start" align="flex-end" wrap gap={2}>
                        {item.canAssignSection !== false && (
                            <WikiSectionPicker
                                pageId={item.id}
                                title={item.title}
                                value={item.section || ''}
                                sections={sections}
                                busy={busy}
                                onChange={(nextSection) => onSectionChange(item.id, nextSection)}
                            />
                        )}
                        <WikiReviewFields item={item} draft={draft} onChange={onDraftChange} busy={busy} />
                        <Button
                            variant="secondary"
                            disabled={busy}
                            data-wp-mem-wiki-action="verified"
                            data-page-id={String(item.id)}
                            onClick={() => onReview(item, 'verified', draft)}
                        >
                            Mark verified
                        </Button>
                        <Button
                            variant="tertiary"
                            disabled={busy}
                            data-wp-mem-wiki-action="needs_review"
                            data-page-id={String(item.id)}
                            onClick={() => onReview(item, 'needs_review', draft)}
                        >
                            Needs review
                        </Button>
                    </Flex>
                ) : (
                    <span>Read only</span>
                )}
            </Flex>
        </div>
    );
}

/** @returns {import('./wiki-inventory.mjs').WikiViewState} */
function initialStateFromRoute(route) {
    if (route?.wikiState) {
        return normalizeWikiState(route.wikiState);
    }
    const routeRoot = Number(route?.id || 0);
    return normalizeWikiState({
        ...DEFAULT_WIKI_STATE,
        ...(routeRoot > 0 ? { rootPageId: routeRoot } : {}),
    });
}

export function Wiki() {
    const { app, route, tree, revision, open, compact, syncWikiShortcuts } = useWorkspace();
    const [wikiState, setWikiState] = useState(() => initialStateFromRoute(route));
    const [localRefresh, setLocalRefresh] = useState(0);
    const [drafts, setDrafts] = useState(/** @type {Record<string, any>} */ ({}));
    const [verification, setVerification] = useState(/** @type {{ id: number } | null} */ (null));
    const [statusFilter, setStatusFilter] = useState('all');
    const [rootDraft, setRootDraft] = useState(null);
    const [sectionFilter, setSectionFilter] = useState('all');
    const [busyKey, setBusyKey] = useState('');
    const [feedback, setFeedback] = useState('');
    const containerRef = useRef(/** @type {HTMLDivElement | null} */ (null));
    const tabRefs = useRef(/** @type {Record<string, HTMLElement | null>} */ ({}));
    const pendingFocusRef = useRef(null);

    useEffect(() => {
        setWikiState(initialStateFromRoute(route));
        setLocalRefresh((n) => n + 1);
    }, [route.generation]);

    const indexPath = useMemo(() => {
        if (wikiState.tab === 'home') {
            return wikiState.rootPageId > 0
                ? query('/wiki/index', { root_page_id: wikiState.rootPageId })
                : '/wiki/index';
        }
        return query('/wiki/index', wikiInventoryQueryParams(wikiState));
    }, [wikiState]);

    const index = useResource(indexPath, revision + localRefresh, 0, true);
    const data = index.data;
    const canConfigureRoot = canConfigureWikiRoot(app.config);

    const updateWikiState = useCallback(
        (nextRaw) => {
            const normalized = normalizeWikiState(nextRaw);
            setWikiState(normalized);
            app.syncWikiState?.(normalized);
        },
        [app]
    );

    // Reconcile server-clamped pagination back into React state and persisted browser history.
    useEffect(() => {
        if (index.pending || !data || wikiState.tab === 'home') return;
        const reconciled = reconcileWikiPagination(wikiState, data);
        if (reconciled !== wikiState) {
            updateWikiState(reconciled);
        }
    }, [index.pending, data, wikiState, updateWikiState]);

    useEffect(() => {
        if (!data) return;
        const availableKeys = new Set(resolveWikiSections(data).map((sec) => sec.key));
        if (sectionFilter !== 'all' && !availableKeys.has(sectionFilter)) {
            setSectionFilter('all');
        }
    }, [data, sectionFilter]);

    useLayoutEffect(() => {
        const target = pendingFocusRef.current;
        if (!target || busyKey || !containerRef.current) return;
        pendingFocusRef.current = null;
        let selector = '[data-wp-mem-wiki-root-submit]';
        if (target.kind === 'review') {
            selector = `[data-wp-mem-wiki-row="${target.pageId}"] [data-wp-mem-wiki-action="${target.status}"]`;
        } else if (target.kind === 'section') {
            selector = `[data-wp-mem-wiki-row="${target.pageId}"] [data-wp-mem-wiki-section-select]`;
        }
        const el =
            containerRef.current.querySelector(selector) ||
            (target.kind === 'review' || target.kind === 'section'
                ? containerRef.current.querySelector(`[data-wp-mem-wiki-row="${target.pageId}"] button`)
                : null);
        if (el && typeof (/** @type {HTMLElement} */ (el).focus) === 'function') {
            /** @type {HTMLElement} */ (el).focus({ preventScroll: true });
        }
    }, [data, busyKey]);

    const openWikiPage = useCallback(
        (pageId) => {
            // DataViews debounces onChangeView. A visible row can open before it reports the last keystrokes.
            const search = /** @type {HTMLInputElement | null} */ (
                containerRef.current?.querySelector(
                    '[data-wp-mem-wiki-dataviews] .dataviews-search input[type="search"]'
                )
            )?.value;
            const effectiveOrigin = wikiPageOrigin(wikiState, data, search);
            app.syncWikiState?.(effectiveOrigin);
            app.go('read', pageId, { wikiOrigin: effectiveOrigin });
        },
        [app, wikiState, data]
    );

    const saveReview = useCallback(
        async (
            /** @type {{ id: number, reviewNote?: string, reviewExpired?: boolean, reviewExpiresAt?: string, reviewExpiresAtInput?: string }} */ item,
            /** @type {string} */ status,
            draft
        ) => {
            const pageId = item.id;
            setBusyKey(`${pageId}:${status}`);
            setFeedback('');
            pendingFocusRef.current = { kind: 'review', pageId, status };
            try {
                const result = await post(app, `/wiki/pages/${pageId}/review`, {
                    ...wikiReviewPayload(item, status, draft),
                    root_page_id: Number(data?.rootPageId || wikiState.rootPageId || 0),
                });
                if (wikiState.tab === 'home' && result?.index) {
                    index.update(() => result.index);
                    setDrafts((prev) => {
                        const next = { ...prev };
                        delete next[pageId];
                        return next;
                    });
                } else {
                    setLocalRefresh((n) => n + 1);
                }
                setFeedback('Review status updated.');
            } finally {
                setBusyKey('');
            }
        },
        [app, data?.rootPageId, index, wikiState.rootPageId, wikiState.tab]
    );

    const submitReview = useCallback(
        (
            /** @type {{ id: number, reviewNote?: string, reviewExpired?: boolean, reviewExpiresAt?: string, reviewExpiresAtInput?: string }} */ item,
            /** @type {string} */ status,
            draft
        ) => {
            if (wikiState.tab !== 'home' && status === 'verified') {
                setVerification({ id: item.id });
                return;
            }
            saveReview(item, status, draft).catch((error) =>
                setFeedback(error.message || 'Could not update wiki review status.')
            );
        },
        [saveReview, wikiState.tab]
    );

    if (!data) {
        return <Loading resource={index} />;
    }

    const empty =
        wikiState.tab === 'home'
            ? wikiEmptyNotice(data, open, {
                  go: (view, id) => (view === 'read' ? openWikiPage(id) : app.go(view, id)),
                  canConfigure: canConfigureRoot,
              })
            : null;
    const pages = (tree.data?.pages || []).filter((item) => item.postType !== 'post');
    const rootOptions = [
        { label: '— Select root page —', value: '0' },
        ...pages.map(wikiRootOption),
    ];

    const verifyingItem = verification && data.items?.find((item) => item.id === verification.id && item.canReview);
    const readableHomes = wikiHomeChoices(data);
    const nestedHomes = Array.isArray(data.nestedHomes) ? data.nestedHomes : [];
    const sectionsList = resolveWikiSections(data);
    const visibleSections =
        sectionFilter === 'all' ? sectionsList : sectionsList.filter((sec) => sec.key === sectionFilter);
    const definitions = Array.isArray(data.sectionDefinitions) ? data.sectionDefinitions : [];
    const activeRootId = Number(data.rootPageId || 0);
    const selectedRoot = rootDraft ?? String(data.configuredRootPageId || 0);
    const showHomeSwitcher = readableHomes.length > 1 || (activeRootId === 0 && readableHomes.length > 0);
    const homeSwitcherOptions = [
        ...(activeRootId === 0 ? [{ label: '— Choose a wiki —', value: '0' }] : []),
        ...readableHomes.map((home) => ({
            label: home.title,
            value: String(home.id),
        })),
    ];

    const saveRoot = async () => {
        setBusyKey('root');
        setFeedback('');
        pendingFocusRef.current = { kind: 'root' };
        try {
            const nextRootId = Number(selectedRoot || 0);
            const result = await post(app, '/wiki/root', { root_page_id: nextRootId });
            setRootDraft(null);
            setSectionFilter('all');
            setStatusFilter('all');
            if (wikiState.tab === 'home' && result?.index) {
                index.update(() => result.index);
            } else {
                setLocalRefresh((n) => n + 1);
            }
            updateWikiState({
                ...wikiState,
                rootPageId: 0,
                owner: 0,
                section: '',
                page: 1,
            });
            syncWikiShortcuts(result?.index);
            setFeedback('Wiki root updated.');
        } catch (error) {
            setFeedback(error.message || 'Could not update wiki root.');
        } finally {
            setBusyKey('');
        }
    };

    const submitSection = async (pageId, nextSection) => {
        setBusyKey(`${pageId}:section`);
        setFeedback('');
        pendingFocusRef.current = { kind: 'section', pageId };
        try {
            const result = await post(app, `/wiki/pages/${pageId}/section`, {
                section: nextSection,
                root_page_id: Number(data.rootPageId || 0),
            });
            if (result?.index) {
                index.update(() => result.index);
            }
            syncWikiShortcuts(result?.index);
            setFeedback('Page section updated.');
        } catch (error) {
            setFeedback(error.message || 'Could not update page section.');
        } finally {
            setBusyKey('');
        }
    };

    const selectTab = (nextTab) => {
        updateWikiState({
            ...wikiState,
            tab: nextTab,
            owner: nextTab === 'owned' ? 0 : wikiState.owner,
            page: 1,
        });
    };

    const handleTabKeyDown = (event, currentTab) => {
        const nextTab = nextWikiTabForKey(currentTab, event.key, document.dir || 'ltr');
        if (!nextTab) return;
        event.preventDefault();
        selectTab(nextTab);
        tabRefs.current[nextTab]?.focus?.();
    };

    return (
        <div
            ref={containerRef}
            className="wm-screen"
            data-wp-mem-wiki-index=""
            data-root-page-id={String(activeRootId)}
            data-wiki-tab={wikiState.tab}
        >
            <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                <Flex justify="space-between" align="center" wrap gap={2} data-wp-mem-wiki-home-switcher={showHomeSwitcher ? '' : undefined}>
                    <h1>{data.rootTitle && readableHomes.length > 1 ? data.rootTitle : 'Team Wiki'}</h1>
                    {showHomeSwitcher && (
                        <SelectControl
                            label="Wiki home"
                            data-wp-mem-wiki-home-select=""
                            value={String(activeRootId)}
                            options={homeSwitcherOptions}
                            onChange={(value) => {
                                setSectionFilter('all');
                                setStatusFilter('all');
                                setFeedback('');
                                updateWikiState({
                                    ...wikiState,
                                    rootPageId: Number(value || 0),
                                    owner: 0,
                                    section: '',
                                    page: 1,
                                });
                            }}
                            __next40pxDefaultSize
                            __nextHasNoMarginBottom
                        />
                    )}
                </Flex>

                <Flex
                    role="tablist"
                    aria-label="Wiki views"
                    justify="flex-start"
                    wrap
                    gap={2}
                    data-wp-mem-wiki-tabs=""
                >
                    {WIKI_TABS.map((tab) => {
                        const selected = wikiState.tab === tab.id;
                        return (
                            <Button
                                key={tab.id}
                                ref={(el) => {
                                    tabRefs.current[tab.id] = el;
                                }}
                                role="tab"
                                id={`wp-mem-wiki-tab-${tab.id}`}
                                aria-selected={selected}
                                aria-controls={`wp-mem-wiki-panel-${tab.id}`}
                                tabIndex={selected ? 0 : -1}
                                variant={selected ? 'primary' : 'secondary'}
                                data-wp-mem-wiki-tab={tab.id}
                                onKeyDown={(event) => handleTabKeyDown(event, tab.id)}
                                onClick={() => selectTab(tab.id)}
                            >
                                {tab.label}
                            </Button>
                        );
                    })}
                </Flex>

                <p role="status" aria-live="polite" data-wp-mem-wiki-feedback="">
                    {feedback}
                </p>

                <Flex justify="flex-start" wrap gap={4} className="wp-mem-wiki-summary">
                    <span>
                        <strong>Total:</strong>{' '}
                        <span data-wp-mem-wiki-total="">{String(data.totalPages || 0)}</span>
                    </span>
                    <span>
                        <strong>Verified:</strong>{' '}
                        <span data-wp-mem-wiki-verified="">{String(data.countsByStatus?.verified || 0)}</span>
                    </span>
                    <span>
                        <strong>Needs review:</strong>{' '}
                        <span data-wp-mem-wiki-needs-review="">
                            {String(data.countsByStatus?.needs_review || 0)}
                        </span>
                    </span>
                </Flex>

                {wikiState.tab === 'home' ? (
                    <div
                        role="tabpanel"
                        id="wp-mem-wiki-panel-home"
                        aria-labelledby="wp-mem-wiki-tab-home"
                    >
                        <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                            {canConfigureRoot && (
                                <Flex
                                    justify="flex-start"
                                    align="flex-end"
                                    wrap
                                    gap={2}
                                    data-wp-mem-wiki-root-form=""
                                >
                                    <SelectControl
                                        label="Wiki root page"
                                        value={selectedRoot}
                                        options={rootOptions}
                                        onChange={setRootDraft}
                                        disabled={busyKey === 'root'}
                                        __next40pxDefaultSize
                                        __nextHasNoMarginBottom
                                    />
                                    <Button
                                        variant="secondary"
                                        disabled={busyKey === 'root'}
                                        isBusy={busyKey === 'root'}
                                        data-wp-mem-wiki-root-submit=""
                                        onClick={saveRoot}
                                    >
                                        Save wiki root
                                    </Button>
                                </Flex>
                            )}

                            {activeRootId > 0 && data.rootTitle && (
                                <Card data-wp-mem-wiki-home-card="">
                                    <CardHeader>
                                        <Flex justify="space-between" align="center" wrap gap={2} style={{ width: '100%' }}>
                                            <strong>{data.rootTitle}</strong>
                                            <Button
                                                variant="link"
                                                icon={pageIcon}
                                                onClick={() => openWikiPage(activeRootId)}
                                            >
                                                Open wiki home page
                                            </Button>
                                        </Flex>
                                    </CardHeader>
                                </Card>
                            )}

                            <Flex justify="flex-start" align="flex-end" wrap gap={2} expanded={false}>
                                {activeRootId > 0 && (
                                    <SelectControl
                                        label="Filter by status"
                                        value={statusFilter}
                                        options={[{ label: 'All statuses', value: 'all' }, ...WIKI_REVIEW_STATUS_OPTIONS]}
                                        onChange={setStatusFilter}
                                        data-wp-mem-wiki-status-filter=""
                                        __next40pxDefaultSize
                                        __nextHasNoMarginBottom
                                    />
                                )}
                                {Number(data.rootPageId || 0) > 0 && sectionsList.length > 0 && (
                                    <WikiSectionFilter index={data} value={sectionFilter} onChange={setSectionFilter} />
                                )}
                                <WikiSectionsManager
                                    app={app}
                                    index={data}
                                    onUpdated={(nextIndex) => {
                                        index.update(() => nextIndex);
                                        syncWikiShortcuts(nextIndex);
                                    }}
                                    onFeedback={setFeedback}
                                />
                            </Flex>

                            {empty && (
                                <Notice status="info" isDismissible={false} actions={empty.actions}>
                                    {empty.message}
                                </Notice>
                            )}

                            {nestedHomes.length > 0 && (
                                <Card data-wp-mem-wiki-nested-homes="">
                                    <CardHeader>
                                        <h2>Nested wikis</h2>
                                    </CardHeader>
                                    <CardBody>
                                        <Flex direction="column" expanded={false} gap={2} align="stretch">
                                            {nestedHomes.map((nested) => (
                                                <div key={nested.id} data-wp-mem-wiki-nested-home={String(nested.id)}>
                                                    <Button
                                                        variant="link"
                                                        icon={pageIcon}
                                                        onClick={() => openWikiPage(nested.id)}
                                                    >
                                                        {nested.title || '(Untitled)'}
                                                    </Button>
                                                </div>
                                            ))}
                                        </Flex>
                                    </CardBody>
                                </Card>
                            )}

                            {visibleSections.map(({ key, label }) => {
                                const items = filterWikiItemsByStatus(data.sections?.[key], statusFilter);
                                return (
                                    <Card key={key} data-wp-mem-wiki-section={key}>
                                        <CardHeader>
                                            <h2>{label}</h2>
                                        </CardHeader>
                                        <CardBody>
                                            {items.length === 0 ? (
                                                <p data-wp-mem-wiki-empty="">
                                                    {statusFilter === 'all'
                                                        ? 'No accessible pages in this section.'
                                                        : 'No pages match this status.'}
                                                </p>
                                            ) : (
                                                items.map((item) => (
                                                    <WikiRow
                                                        key={item.id}
                                                        item={item}
                                                        busy={busyKey.startsWith(`${item.id}:`)}
                                                        draft={drafts[item.id] || {}}
                                                        sections={definitions}
                                                        onDraftChange={(draft) =>
                                                            setDrafts((prev) => ({ ...prev, [item.id]: draft }))
                                                        }
                                                        onSectionChange={submitSection}
                                                        onReview={submitReview}
                                                        onOpen={openWikiPage}
                                                    />
                                                ))
                                            )}
                                        </CardBody>
                                    </Card>
                                );
                            })}
                        </Flex>
                    </div>
                ) : (
                    <div
                        role="tabpanel"
                        id={`wp-mem-wiki-panel-${wikiState.tab}`}
                        aria-labelledby={`wp-mem-wiki-tab-${wikiState.tab}`}
                    >
                        {activeRootId === 0 ? (
                            <Notice
                                status="info"
                                isDismissible={false}
                                actions={[
                                    ...(readableHomes.length > 0
                                        ? [
                                              {
                                                  label: `Open ${readableHomes[0].title}`,
                                                  onClick: () =>
                                                      updateWikiState({
                                                          ...wikiState,
                                                          rootPageId: readableHomes[0].id,
                                                          owner: 0,
                                                          section: '',
                                                          page: 1,
                                                      }),
                                              },
                                          ]
                                        : []),
                                    { label: 'Search workspace', onClick: () => open('search') },
                                ]}
                            >
                                No accessible wiki root page is configured.
                            </Notice>
                        ) : (
                            <WikiInventory
                                state={wikiState}
                                resource={index}
                                compact={compact}
                                busyKey={busyKey}
                                onStateChange={updateWikiState}
                                onOpen={openWikiPage}
                                onReview={submitReview}
                            />
                        )}
                    </div>
                )}
                {verifyingItem && (
                    <FormDialog
                        title="Verify page"
                        submit="Mark verified"
                        close={() => setVerification(null)}
                        save={async () => {
                            await saveReview(verifyingItem, 'verified', verification);
                            setVerification(null);
                        }}
                    >
                        <WikiReviewFields
                            item={verifyingItem}
                            draft={verification}
                            onChange={setVerification}
                            busy={Boolean(busyKey)}
                        />
                        <p>Leave the deadline blank to verify indefinitely.</p>
                    </FormDialog>
                )}
            </Flex>
        </div>
    );
}
