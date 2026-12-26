import { useEffect, useLayoutEffect, useRef, useState } from '@wordpress/element';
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
import { wikiHomeOptions } from './wiki-home.mjs';
import { WikiSectionFilter, WikiSectionPicker, WikiSectionsManager } from './wiki-sections.jsx';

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
                    {wikiReviewedSummary(item)}
                    {item.reviewNote ? ` · ${item.reviewNote}` : ''}
                </p>
                {item.canReview ? (
                    <Flex justify="flex-start" align="flex-end" wrap gap={2}>
                        <WikiSectionPicker
                            pageId={item.id}
                            title={item.title}
                            value={item.section || ''}
                            sections={sections}
                            busy={busy}
                            onChange={(nextSection) => onSectionChange(item.id, nextSection)}
                        />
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

export function Wiki() {
    const { app, tree, revision, open } = useWorkspace();
    const [activeHomeId, setActiveHomeId] = useState(0);
    const indexPath = activeHomeId > 0 ? query('/wiki/index', { root_page_id: activeHomeId }) : '/wiki/index';
    const index = useResource(indexPath, revision);
    const [notes, setNotes] = useState({});
    const [rootDraft, setRootDraft] = useState(null);
    const [sectionFilter, setSectionFilter] = useState('all');
    const [busyKey, setBusyKey] = useState('');
    const [feedback, setFeedback] = useState('');
    const containerRef = useRef();
    const pendingFocusRef = useRef(null);

    const data = index.data;
    const canConfigureRoot = canConfigureWikiRoot(app.config);

    useEffect(() => {
        if (!data) return;
        setNotes((prev) => {
            const next = { ...prev };
            for (const items of Object.values(data.sections || {})) {
                if (!Array.isArray(items)) continue;
                for (const item of items) {
                    if (!(item.id in next)) {
                        next[item.id] = item.reviewNote || '';
                    }
                }
            }
            return next;
        });
    }, [data, activeHomeId]);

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

    if (!data) {
        return <Loading resource={index} />;
    }

    const empty = wikiEmptyNotice(data, open);
    const homeChoices = wikiHomeOptions(data.homes);
    const selectedRoot = rootDraft ?? String(data.configuredRootPageId || 0);
    const nestedHomes = Array.isArray(data.nestedHomes) ? data.nestedHomes : [];
    const pages = (tree.data?.pages || []).filter((item) => item.postType !== 'post');
    const rootOptions = [
        { label: '— Select root page —', value: '0' },
        ...pages.map((item) => ({
            label: item.title || '(Untitled)',
            value: String(item.id),
        })),
    ];

    const sectionsList = resolveWikiSections(data);
    const visibleSections =
        sectionFilter === 'all' ? sectionsList : sectionsList.filter((sec) => sec.key === sectionFilter);
    const definitions = Array.isArray(data.sectionDefinitions) ? data.sectionDefinitions : [];

    const saveRoot = async () => {
        setBusyKey('root');
        setFeedback('');
        pendingFocusRef.current = { kind: 'root' };
        try {
            const nextRootId = Number(selectedRoot || 0);
            const result = await post(app, '/wiki/root', { root_page_id: nextRootId });
            setRootDraft(null);
            setActiveHomeId(0);
            setSectionFilter('all');
            if (result?.index) {
                index.update(() => result.index);
            }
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
            setFeedback('Page section updated.');
        } catch (error) {
            setFeedback(error.message || 'Could not update page section.');
        } finally {
            setBusyKey('');
        }
    };

    const submitReview = async (pageId, status) => {
        setBusyKey(`${pageId}:${status}`);
        setFeedback('');
        pendingFocusRef.current = { kind: 'review', pageId, status };
        try {
            const result = await post(app, `/wiki/pages/${pageId}/review`, {
                status,
                note: notes[pageId] ?? '',
                root_page_id: Number(data.rootPageId || 0),
            });
            if (result?.index) {
                index.update(() => result.index);
                const nextNotes = { ...notes };
                for (const items of Object.values(result.index.sections || {})) {
                    if (!Array.isArray(items)) continue;
                    for (const entry of items) {
                        if (entry.id === pageId) {
                            nextNotes[pageId] = entry.reviewNote || '';
                        }
                    }
                }
                setNotes(nextNotes);
            }
            setFeedback('Review status updated.');
        } catch (error) {
            setFeedback(error.message || 'Could not update wiki review status.');
        } finally {
            setBusyKey('');
        }
    };

    return (
        <div
            ref={containerRef}
            className="wm-screen"
            data-wp-mem-wiki-index=""
            data-root-page-id={String(data.rootPageId || 0)}
        >
            <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                <h1>Team Wiki</h1>
                <p role="status" aria-live="polite" data-wp-mem-wiki-feedback="">
                    {feedback}
                </p>

                {homeChoices.length > 1 && (
                    <Flex justify="flex-start" align="flex-end" wrap gap={2} data-wp-mem-wiki-home-switcher="">
                        <SelectControl
                            label="Wiki home"
                            value={String(data.rootPageId || activeHomeId || 0)}
                            options={homeChoices}
                            onChange={(val) => {
                                setActiveHomeId(Number(val || 0));
                                setSectionFilter('all');
                                setFeedback('');
                            }}
                            data-wp-mem-wiki-home-select=""
                            __next40pxDefaultSize
                            __nextHasNoMarginBottom
                        />
                        {Number(data.rootPageId || 0) > 0 && (
                            <Button variant="link" onClick={() => app.go('read', data.rootPageId)}>
                                Open wiki home
                            </Button>
                        )}
                    </Flex>
                )}

                {canConfigureRoot && (
                    <Flex justify="flex-start" align="flex-end" wrap gap={2} data-wp-mem-wiki-root-form="">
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

                <Flex justify="space-between" align="flex-end" wrap gap={3}>
                    <Flex justify="flex-start" wrap gap={4} className="wp-mem-wiki-summary" expanded={false}>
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

                    <Flex justify="flex-end" align="flex-end" wrap gap={2} expanded={false}>
                        {Number(data.rootPageId || 0) > 0 && sectionsList.length > 0 && (
                            <WikiSectionFilter index={data} value={sectionFilter} onChange={setSectionFilter} />
                        )}
                        <WikiSectionsManager
                            app={app}
                            index={data}
                            onUpdated={(nextIndex) => index.update(() => nextIndex)}
                            onFeedback={setFeedback}
                        />
                    </Flex>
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
                                            onClick={() => app.go('read', nested.id)}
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
                                            onOpen={(id) => app.go('read', id)}
                                        />
                                    ))
                                )}
                            </CardBody>
                        </Card>
                    );
                })}
            </Flex>
        </div>
    );
}
