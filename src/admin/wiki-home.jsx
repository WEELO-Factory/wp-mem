import { useEffect, useLayoutEffect, useRef, useState } from '@wordpress/element';
import { Button, Card, CardBody, CardHeader, Flex, Notice, TextControl } from '@wordpress/components';
import { page as pageIcon } from '@wordpress/icons';
import { Loading, post, useEvent, useResource, useWorkspace } from './ui.jsx';
import { wikiNoteLabel, wikiReviewedSummary, wikiStatusLabel } from './wiki.mjs';
import { shouldRenderWikiHomeIndex, visibleWikiSections, wikiHomeToggleSpec } from './wiki-home.mjs';

export function WikiHomeToggle({ page }) {
    const { app } = useWorkspace();
    const [busy, setBusy] = useState(false);
    const spec = wikiHomeToggleSpec(page);

    if (!spec.visible) {
        return null;
    }

    const handleToggle = async () => {
        if (busy) return;
        setBusy(true);
        try {
            const nextEnabled = !spec.enabled;
            await post(app, `/wiki/pages/${page.id}/home`, { enabled: nextEnabled });
            app.emit('document-changed');
            app.emit('pages-changed');
            app.notice(nextEnabled ? 'Turned into a wiki.' : 'Wiki mode removed.', 'success');
        } catch (error) {
            app.notice(error?.message || 'Could not update wiki mode.', 'error');
        } finally {
            setBusy(false);
        }
    };

    return (
        <Button
            variant="tertiary"
            disabled={busy}
            isBusy={busy}
            data-wp-mem-wiki-home-toggle={spec.action}
            onClick={handleToggle}
        >
            {spec.label}
        </Button>
    );
}

function WikiHomeEntryRow({ item, busy, note, onNoteChange, onReview, onOpen, isNestedHome }) {
    return (
        <div className="wm-member-row" data-wp-mem-wiki-row={String(item.id)}>
            <Flex direction="column" expanded={false} gap={2} align="stretch">
                <Flex justify="space-between" wrap gap={2}>
                    <Flex justify="flex-start" wrap gap={2} style={{ minWidth: 0, maxWidth: '100%' }}>
                        <Button variant="link" className="wm-wrap-link" icon={pageIcon} onClick={() => onOpen(item.id)}>
                            {item.title || '(Untitled)'}
                        </Button>
                        {isNestedHome && <span data-wp-mem-wiki-nested-badge="">Wiki home</span>}
                        <strong data-wp-mem-wiki-status-badge="">{wikiStatusLabel(item.reviewStatus)}</strong>
                    </Flex>
                    <span className="wm-wiki-path">{Array.isArray(item.path) ? item.path.join(' / ') : ''}</span>
                </Flex>
                <p>
                    {wikiReviewedSummary(item)}
                    {item.reviewNote ? ` · ${item.reviewNote}` : ''}
                </p>
                {item.canReview ? (
                    <Flex justify="flex-start" align="flex-end" wrap gap={2}>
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

export function WikiHomeIndex({ page }) {
    const { app, revision } = useWorkspace();
    const shouldShow = shouldRenderWikiHomeIndex(page);
    const index = useResource(shouldShow ? `/wiki/index?root_page_id=${page.id}` : null, revision);
    useEvent('document-changed', index.retry);
    const [notes, setNotes] = useState(/** @type {Record<string, any>} */ ({}));
    const [busyKey, setBusyKey] = useState('');
    const [feedback, setFeedback] = useState('');
    const containerRef = useRef(/** @type {HTMLElement | undefined} */ (undefined));
    const pendingFocusRef = useRef(null);

    const data = index.data;

    useEffect(() => {
        if (!data) return;
        const sections = visibleWikiSections(data);
        setNotes((prev) => {
            const next = { ...prev };
            for (const { key } of sections) {
                for (const item of data.sections?.[key] || []) {
                    if (!(item.id in next)) {
                        next[item.id] = item.reviewNote || '';
                    }
                }
            }
            return next;
        });
    }, [data]);

    useLayoutEffect(() => {
        const target = pendingFocusRef.current;
        if (!target || busyKey || !containerRef.current) return;
        pendingFocusRef.current = null;
        const selector = `[data-wp-mem-wiki-row="${target.pageId}"] [data-wp-mem-wiki-action="${target.status}"]`;
        const el =
            containerRef.current.querySelector(selector) ||
            containerRef.current.querySelector(`[data-wp-mem-wiki-row="${target.pageId}"] button`);
        if (el && typeof (/** @type {HTMLElement} */ (el).focus) === 'function') {
            /** @type {HTMLElement} */ (el).focus({ preventScroll: true });
        }
    }, [data, busyKey]);

    if (!shouldShow) {
        return null;
    }

    if (!data) {
        return <Loading resource={index} />;
    }

    const sections = visibleWikiSections(data);
    const nestedHomes = Array.isArray(data.nestedHomes) ? data.nestedHomes : [];
    const nestedHomeIds = new Set(nestedHomes.map((item) => item.id));
    const populatedSections = sections.filter(({ key }) => (data.sections?.[key] || []).length > 0);

    const submitReview = async (pageId, status) => {
        setBusyKey(`${pageId}:${status}`);
        setFeedback('');
        pendingFocusRef.current = { pageId, status };
        try {
            const result = await post(app, `/wiki/pages/${pageId}/review`, {
                status,
                note: notes[pageId] ?? '',
                root_page_id: Number(page.id),
            });
            if (result?.index) {
                index.update(() => result.index);
                const nextNotes = { ...notes };
                for (const { key } of visibleWikiSections(result.index)) {
                    for (const entry of result.index.sections?.[key] || []) {
                        if (entry.id === pageId) {
                            nextNotes[pageId] = entry.reviewNote || '';
                        }
                    }
                }
                setNotes(nextNotes);
            }
            setFeedback('Review status updated.');
        } catch (error) {
            setFeedback(error?.message || 'Could not update wiki review status.');
        } finally {
            setBusyKey('');
        }
    };

    return (
        <section
            ref={containerRef}
            aria-label="Wiki index"
            data-wp-mem-wiki-home-index=""
            data-root-page-id={String(data.rootPageId || page.id)}
        >
            <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                <h2>Wiki index</h2>
                {feedback && (
                    <p role="status" aria-live="polite" data-wp-mem-wiki-feedback="">
                        {feedback}
                    </p>
                )}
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

                {nestedHomes.length > 0 && (
                    <Card data-wp-mem-wiki-nested-homes="">
                        <CardHeader>
                            <h3>Nested wikis</h3>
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

                {Number(data.totalPages || 0) === 0 ? (
                    <Notice status="info" isDismissible={false}>
                        No accessible pages are listed in this wiki yet.
                    </Notice>
                ) : (
                    populatedSections.map(({ key, label }) => {
                        const items = data.sections?.[key] || [];
                        return (
                            <Card key={key} data-wp-mem-wiki-section={key}>
                                <CardHeader>
                                    <h3>{label}</h3>
                                </CardHeader>
                                <CardBody>
                                    {items.map((item) => (
                                        <WikiHomeEntryRow
                                            key={item.id}
                                            item={item}
                                            busy={busyKey.startsWith(`${item.id}:`)}
                                            note={notes[item.id] ?? item.reviewNote ?? ''}
                                            onNoteChange={(value) =>
                                                setNotes((prev) => ({ ...prev, [item.id]: value }))
                                            }
                                            onReview={submitReview}
                                            onOpen={(id) => app.go('read', id)}
                                            isNestedHome={nestedHomeIds.has(item.id)}
                                        />
                                    ))}
                                </CardBody>
                            </Card>
                        );
                    })
                )}
            </Flex>
        </section>
    );
}
