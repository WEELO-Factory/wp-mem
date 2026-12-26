import { useEffect, useLayoutEffect, useRef, useState } from '@wordpress/element';
import { Button, Card, CardBody, CardHeader, Flex, Notice, SelectControl, TextControl } from '@wordpress/components';
import { page as pageIcon } from '@wordpress/icons';
import { Loading, post, useResource, useWorkspace } from './ui.jsx';
import {
    WIKI_SECTIONS,
    canConfigureWikiRoot,
    wikiEmptyNotice,
    wikiNoteLabel,
    wikiReviewedSummary,
    wikiStatusLabel,
} from './wiki.mjs';
import {
    filterWikiItemsByStatus,
    wikiExpiryLabel,
    wikiExpirySummary,
    wikiInitialExpiryInput,
} from './wiki-expiry.mjs';

function WikiRow({ item, busy, note, expiresAt, onNoteChange, onExpiresAtChange, onReview, onOpen }) {
    const expirySummary = wikiExpirySummary(item);
    return (
        <div className="wm-member-row" data-wp-mem-wiki-row={String(item.id)}>
            <Flex direction="column" expanded={false} gap={2} align="stretch">
                <Flex justify="space-between" wrap gap={2}>
                    <Flex justify="flex-start" wrap gap={2}>
                        <Button variant="link" icon={pageIcon} onClick={() => onOpen(item.id)}>
                            {item.title || '(Untitled)'}
                        </Button>
                        <strong data-wp-mem-wiki-status-badge="">{wikiStatusLabel(item.reviewStatus)}</strong>
                        {expirySummary && <span data-wp-mem-wiki-expiry="">{expirySummary}</span>}
                    </Flex>
                    <span>{Array.isArray(item.path) ? item.path.join(' / ') : ''}</span>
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
                        <TextControl
                            type="datetime-local"
                            label={wikiExpiryLabel(item.title, item.siteTimezone)}
                            value={expiresAt}
                            onChange={onExpiresAtChange}
                            disabled={busy}
                            data-wp-mem-wiki-expiry-input=""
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
    const index = useResource('/wiki/index', revision);
    const [notes, setNotes] = useState({});
    const [expiries, setExpiries] = useState({});
    const [statusFilter, setStatusFilter] = useState('all');
    const [selectedRoot, setSelectedRoot] = useState('0');
    const [busyKey, setBusyKey] = useState('');
    const [feedback, setFeedback] = useState('');
    const containerRef = useRef();
    const pendingFocusRef = useRef(null);

    const data = index.data;
    const canConfigureRoot = canConfigureWikiRoot(app.config);

    useEffect(() => {
        if (!data) return;
        setSelectedRoot(String(data.rootPageId || 0));
        setNotes((prev) => {
            const next = { ...prev };
            for (const { key } of WIKI_SECTIONS) {
                for (const item of data.sections?.[key] || []) {
                    if (!(item.id in next)) {
                        next[item.id] = item.reviewNote || '';
                    }
                }
            }
            return next;
        });
        setExpiries((prev) => {
            const next = { ...prev };
            for (const { key } of WIKI_SECTIONS) {
                for (const item of data.sections?.[key] || []) {
                    if (
                        !(item.id in next) ||
                        (item.reviewExpired && item.reviewExpiresAtInput && next[item.id] === item.reviewExpiresAtInput)
                    ) {
                        next[item.id] = wikiInitialExpiryInput(item);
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
        const selector =
            target.kind === 'review'
                ? `[data-wp-mem-wiki-row="${target.pageId}"] [data-wp-mem-wiki-action="${target.status}"]`
                : '[data-wp-mem-wiki-root-submit]';
        const el =
            containerRef.current.querySelector(selector) ||
            (target.kind === 'review'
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
    const pages = (tree.data?.pages || []).filter((item) => item.postType !== 'post');
    const rootOptions = [
        { label: '— Select root page —', value: '0' },
        ...pages.map((item) => ({
            label: item.title || '(Untitled)',
            value: String(item.id),
        })),
    ];

    const saveRoot = async () => {
        setBusyKey('root');
        setFeedback('');
        pendingFocusRef.current = { kind: 'root' };
        try {
            const result = await post(app, '/wiki/root', { root_page_id: Number(selectedRoot || 0) });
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

    const submitReview = async (pageId, status) => {
        setBusyKey(`${pageId}:${status}`);
        setFeedback('');
        pendingFocusRef.current = { kind: 'review', pageId, status };
        try {
            const payload = {
                status,
                note: notes[pageId] ?? '',
                root_page_id: Number(data.rootPageId || 0),
            };
            if (status === 'verified') {
                payload.expires_at = expiries[pageId] ?? '';
            }
            const result = await post(app, `/wiki/pages/${pageId}/review`, payload);
            if (result?.index) {
                index.update(() => result.index);
                const nextNotes = { ...notes };
                const nextExpiries = { ...expiries };
                for (const { key } of WIKI_SECTIONS) {
                    for (const entry of result.index.sections?.[key] || []) {
                        if (entry.id === pageId) {
                            nextNotes[pageId] = entry.reviewNote || '';
                            nextExpiries[pageId] = wikiInitialExpiryInput(entry);
                        }
                    }
                }
                setNotes(nextNotes);
                setExpiries(nextExpiries);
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

                {canConfigureRoot && (
                    <Flex justify="flex-start" align="flex-end" wrap gap={2} data-wp-mem-wiki-root-form="">
                        <SelectControl
                            label="Wiki root page"
                            value={selectedRoot}
                            options={rootOptions}
                            onChange={setSelectedRoot}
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

                <Flex justify="flex-start" align="flex-end" wrap gap={4} className="wp-mem-wiki-summary">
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
                    <SelectControl
                        label="Filter by status"
                        value={statusFilter}
                        options={[
                            { label: 'All statuses', value: 'all' },
                            { label: 'Verified', value: 'verified' },
                            { label: 'Needs review', value: 'needs_review' },
                            { label: 'Unreviewed', value: 'unreviewed' },
                        ]}
                        onChange={setStatusFilter}
                        data-wp-mem-wiki-status-filter=""
                        __next40pxDefaultSize
                        __nextHasNoMarginBottom
                    />
                </Flex>

                {empty && (
                    <Notice status="info" isDismissible={false} actions={empty.actions}>
                        {empty.message}
                    </Notice>
                )}

                {WIKI_SECTIONS.map(({ key, label }) => {
                    const items = filterWikiItemsByStatus(data.sections?.[key] || [], statusFilter);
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
                                            expiresAt={expiries[item.id] ?? wikiInitialExpiryInput(item)}
                                            onNoteChange={(value) =>
                                                setNotes((prev) => ({ ...prev, [item.id]: value }))
                                            }
                                            onExpiresAtChange={(value) =>
                                                setExpiries((prev) => ({ ...prev, [item.id]: value }))
                                            }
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
