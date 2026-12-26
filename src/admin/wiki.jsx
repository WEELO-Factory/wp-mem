import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from '@wordpress/element';
import { Button, Card, CardBody, CardHeader, Flex, Notice, SelectControl, TextControl } from '@wordpress/components';
import { page as pageIcon } from '@wordpress/icons';
import { Loading, post, query, useResource, useWorkspace } from './ui.jsx';
import {
    canConfigureWikiRoot,
    resolveWikiSections,
    wikiEmptyNotice,
    wikiNoteLabel,
    wikiReviewedSummary,
    wikiStatusLabel,
} from './wiki.mjs';
import {
    DEFAULT_WIKI_STATE,
    WIKI_TABS,
    nextWikiTabForKey,
    normalizeWikiState,
    reconcileWikiPagination,
    wikiHomeChoices,
    wikiInventoryQueryParams,
    wikiOwnerLabel,
} from './wiki-inventory.mjs';
import { WikiSectionFilter, WikiSectionPicker, WikiSectionsManager } from './wiki-sections.jsx';
import { WikiInventory } from './wiki-inventory.jsx';

function WikiRow({ item, busy, note, sections, onNoteChange, onSectionChange, onReview, onOpen }) {
    return (
        <div className="wm-member-row" data-wp-mem-wiki-row={String(item.id)}>
            <Flex direction="column" expanded={false} gap={2} align="stretch">
                <Flex justify="space-between" wrap gap={2}>
                    <Flex justify="flex-start" wrap gap={2}>
                        <Button variant="link" icon={pageIcon} onClick={() => onOpen(item.id)}>
                            {item.title || '(Untitled)'}
                        </Button>
                        <strong data-wp-mem-wiki-status-badge="">{wikiStatusLabel(item.reviewStatus)}</strong>
                    </Flex>
                    <span>{Array.isArray(item.path) ? item.path.join(' / ') : ''}</span>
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
                        <TextControl
                            label={wikiNoteLabel(item.title)}
                            value={note}
                            onChange={onNoteChange}
                            placeholder="Optional note"
                            disabled={busy}
                            __next40pxDefaultSize
                            __nextHasNoMarginBottom
                        />
                        <Button
                            variant="secondary"
                            disabled={busy}
                            data-wp-mem-wiki-action="verified"
                            data-page-id={String(item.id)}
                            onClick={() => onReview(item.id, 'verified')}
                        >
                            Mark verified
                        </Button>
                        <Button
                            variant="tertiary"
                            disabled={busy}
                            data-wp-mem-wiki-action="needs_review"
                            data-page-id={String(item.id)}
                            onClick={() => onReview(item.id, 'needs_review')}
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
    const [notes, setNotes] = useState({});
    const [rootDraft, setRootDraft] = useState(null);
    const [sectionFilter, setSectionFilter] = useState('all');
    const [busyKey, setBusyKey] = useState('');
    const [feedback, setFeedback] = useState('');
    const containerRef = useRef();
    const tabRefs = useRef({});
    const pendingFocusRef = useRef(null);

    // Re-hydrate view state when navigating back to Wiki or switching to a specific wiki route.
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

    useEffect(() => {
        if (!data) return;
        setNotes((prev) => {
            const next = { ...prev };
            for (const sectionEntries of Object.values(data.sections || {})) {
                for (const item of sectionEntries || []) {
                    if (!(item.id in next)) {
                        next[item.id] = item.reviewNote || '';
                    }
                }
            }
            return next;
        });
    }, [data]);

    // Reconcile server-clamped pagination back into React state and persisted browser history (#497).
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
        if (el && typeof el.focus === 'function') {
            el.focus({ preventScroll: true });
        }
    }, [data, busyKey]);

    const openWikiPage = useCallback(
        (pageId) => {
            const reconciled = reconcileWikiPagination(wikiState, data);
            const effectiveOrigin = normalizeWikiState({
                ...reconciled,
                rootPageId: reconciled.rootPageId || Number(data?.rootPageId || 0),
            });
            app.syncWikiState?.(effectiveOrigin);
            app.go('read', pageId, { wikiOrigin: effectiveOrigin });
        },
        [app, wikiState, data]
    );

    const submitReview = useCallback(
        async (pageId, status) => {
            setBusyKey(`${pageId}:${status}`);
            setFeedback('');
            pendingFocusRef.current = { kind: 'review', pageId, status };
            try {
                const result = await post(app, `/wiki/pages/${pageId}/review`, {
                    status,
                    note: notes[pageId] ?? '',
                    root_page_id: Number(data?.rootPageId || wikiState.rootPageId || 0),
                });
                if (wikiState.tab === 'home' && result?.index) {
                    index.update(() => result.index);
                    const nextNotes = { ...notes };
                    for (const sectionEntries of Object.values(result.index.sections || {})) {
                        for (const entry of sectionEntries || []) {
                            if (entry.id === pageId) {
                                nextNotes[pageId] = entry.reviewNote || '';
                            }
                        }
                    }
                    setNotes(nextNotes);
                } else {
                    setLocalRefresh((n) => n + 1);
                }
                setFeedback('Review status updated.');
            } catch (error) {
                setFeedback(error.message || 'Could not update wiki review status.');
            } finally {
                setBusyKey('');
            }
        },
        [app, data?.rootPageId, index, notes, wikiState.rootPageId, wikiState.tab]
    );

    if (!data) {
        return <Loading resource={index} />;
    }

    const empty =
        wikiState.tab === 'home'
            ? wikiEmptyNotice(data, open, {
                  go: (view, id) => (view === 'read' ? openWikiPage(id) : app.go(view, id)),
                  wikiHomes: tree.data?.wikiHomes ?? data.wikiHomes,
                  canConfigure: canConfigureRoot,
              })
            : null;
    const pages = (tree.data?.pages || []).filter((item) => item.postType !== 'post');
    const rootOptions = [
        { label: '— Select root page —', value: '0' },
        ...pages.map((item) => ({
            label: item.title || '(Untitled)',
            value: String(item.id),
        })),
    ];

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
                                        <Flex justify="space-between" align="center" wrap gap={2}>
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

                            <Flex justify="flex-end" align="flex-end" wrap gap={2} expanded={false}>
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
                                const items = data.sections?.[key] || [];
                                return (
                                    <Card key={key} data-wp-mem-wiki-section={key}>
                                        <CardHeader>
                                            <h2>{label}</h2>
                                        </CardHeader>
                                        <CardBody>
                                            {items.length === 0 ? (
                                                <p data-wp-mem-wiki-empty="">No accessible pages in this section.</p>
                                            ) : (
                                                items.map((item) => (
                                                    <WikiRow
                                                        key={item.id}
                                                        item={item}
                                                        busy={busyKey.startsWith(`${item.id}:`)}
                                                        note={notes[item.id] ?? item.reviewNote ?? ''}
                                                        sections={definitions}
                                                        onNoteChange={(value) =>
                                                            setNotes((prev) => ({ ...prev, [item.id]: value }))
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
            </Flex>
        </div>
    );
}
