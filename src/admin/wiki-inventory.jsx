import { createContext, useContext, useMemo, useState } from '@wordpress/element';
import {
    Button,
    Card,
    CardBody,
    Flex,
    FlexItem,
    Notice,
    SearchControl,
    SelectControl,
} from '@wordpress/components';
import { page as pageIcon } from '@wordpress/icons';
import { wikiStatusLabel } from './wiki.mjs';
import {
    WIKI_DEFAULT_FIELDS,
    WIKI_REVIEW_STATUS_OPTIONS,
    nextWikiInventoryState,
    reconcileWikiPagination,
    wikiInventoryViewFromState,
    wikiOwnerChoices,
    wikiOwnerLabel,
    wikiPathLabel,
    wikiReviewedDateLabel,
    wikiReviewerLabel,
    wikiSectionChoices,
} from './wiki-inventory.mjs';

const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
const INVENTORY_LAYOUTS = { table: {}, list: {} };
const InventoryRenderContext = createContext(null);

function WikiInventoryTitleCell({ item }) {
    const ctx = useContext(InventoryRenderContext);
    return (
        <Button
            variant="link"
            icon={pageIcon}
            data-wp-mem-wiki-open={String(item.id)}
            onClick={() => ctx?.onOpen(item.id)}
        >
            {item.title || '(Untitled)'}
        </Button>
    );
}

function WikiInventoryPathCell({ item }) {
    return <span data-wp-mem-wiki-cell="path">{wikiPathLabel(item)}</span>;
}

function WikiInventoryOwnerCell({ item }) {
    return <span data-wp-mem-wiki-cell="owner">{wikiOwnerLabel(item)}</span>;
}

function WikiInventorySectionCell({ item }) {
    return <span data-wp-mem-wiki-cell="section">{item.sectionLabel || 'Uncategorized'}</span>;
}

function WikiInventoryStatusCell({ item }) {
    return <strong data-wp-mem-wiki-status-badge="">{wikiStatusLabel(item.reviewStatus)}</strong>;
}

function WikiInventoryReviewerCell({ item }) {
    return <span data-wp-mem-wiki-cell="reviewer">{wikiReviewerLabel(item)}</span>;
}

function WikiInventoryReviewedAtCell({ item }) {
    return (
        <span data-wp-mem-wiki-cell="reviewedAt" title={item.reviewedAt || undefined}>
            {wikiReviewedDateLabel(item)}
        </span>
    );
}

function WikiInventoryFallback({
    state,
    data,
    compact,
    busyKey,
    owners,
    sections,
    onStateChange,
    onOpen,
    onReview,
}) {
    const items = data?.items || [];
    const pagination = data?.pagination || {
        page: 1,
        perPage: state.perPage,
        totalItems: items.length,
        totalPages: 1,
        hasMore: false,
    };

    const ownerOptions = [
        { label: 'All owners', value: '' },
        ...owners.map((owner) => ({ label: owner.name, value: String(owner.id) })),
    ];
    const sectionOptions = [
        { label: 'All sections', value: '' },
        ...sections.map((section) => ({ label: section.label, value: section.key })),
    ];
    const statusOptions = [
        { label: 'All review statuses', value: '' },
        ...WIKI_REVIEW_STATUS_OPTIONS,
    ];
    const sortOptions = [
        { label: 'Title', value: 'title' },
        { label: 'Path', value: 'path' },
        { label: 'Owner', value: 'owner' },
        { label: 'Section', value: 'section' },
        { label: 'Review status', value: 'reviewStatus' },
        { label: 'Reviewer', value: 'reviewer' },
        { label: 'Last reviewed', value: 'reviewedAt' },
    ];
    const dirOptions = [
        { label: 'Ascending', value: 'asc' },
        { label: 'Descending', value: 'desc' },
    ];
    const perPageOptions = [
        { label: '10 per page', value: '10' },
        { label: '20 per page', value: '20' },
        { label: '50 per page', value: '50' },
    ];

    const hasAnyReviewable = items.some((item) => Boolean(item.canReview));

    return (
        <div data-wp-mem-wiki-fallback="">
            <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={3}>
                <Flex wrap gap={3} align="flex-end">
                    <FlexItem isBlock>
                        <SearchControl
                            {...sizes}
                            label="Search wiki pages"
                            value={state.search}
                            onChange={(search) => onStateChange({ ...state, search, page: 1 })}
                        />
                    </FlexItem>
                    {state.tab !== 'owned' && (
                        <SelectControl
                            {...sizes}
                            label="Owner"
                            value={state.owner ? String(state.owner) : ''}
                            options={ownerOptions}
                            onChange={(value) =>
                                onStateChange({ ...state, owner: value ? Number(value) : 0, page: 1 })
                            }
                        />
                    )}
                    <SelectControl
                        {...sizes}
                        label="Section"
                        value={state.section}
                        options={sectionOptions}
                        onChange={(section) => onStateChange({ ...state, section, page: 1 })}
                    />
                    <SelectControl
                        {...sizes}
                        label="Review status"
                        value={state.reviewStatus}
                        options={statusOptions}
                        onChange={(reviewStatus) => onStateChange({ ...state, reviewStatus, page: 1 })}
                    />
                    <SelectControl
                        {...sizes}
                        label="Sort by"
                        value={state.sortBy}
                        options={sortOptions}
                        onChange={(sortBy) => onStateChange({ ...state, sortBy, page: 1 })}
                    />
                    <SelectControl
                        {...sizes}
                        label="Sort order"
                        value={state.sortDirection}
                        options={dirOptions}
                        onChange={(sortDirection) => onStateChange({ ...state, sortDirection, page: 1 })}
                    />
                    <SelectControl
                        {...sizes}
                        label="Items per page"
                        value={String(state.perPage)}
                        options={perPageOptions}
                        onChange={(value) =>
                            onStateChange({ ...state, perPage: Number(value) || 20, page: 1 })
                        }
                    />
                </Flex>

                {items.length === 0 ? (
                    <p data-wp-mem-wiki-inventory-empty="">No readable wiki pages match the active filters.</p>
                ) : compact ? (
                    <ul className="wm-wiki-fallback-list" aria-label="Wiki pages">
                        {items.map((item) => {
                            const rowBusy = busyKey.startsWith(`${item.id}:`);
                            return (
                                <li key={item.id} data-wp-mem-wiki-row={String(item.id)}>
                                    <Card>
                                        <CardBody>
                                            <Flex direction="column" expanded={false} gap={2} align="stretch">
                                                <Flex justify="space-between" wrap gap={2}>
                                                    <Button
                                                        variant="link"
                                                        icon={pageIcon}
                                                        data-wp-mem-wiki-open={String(item.id)}
                                                        onClick={() => onOpen(item.id)}
                                                    >
                                                        {item.title || '(Untitled)'}
                                                    </Button>
                                                    <strong data-wp-mem-wiki-status-badge="">
                                                        {wikiStatusLabel(item.reviewStatus)}
                                                    </strong>
                                                </Flex>
                                                <div data-wp-mem-wiki-cell="path">{wikiPathLabel(item)}</div>
                                                <Flex wrap gap={3}>
                                                    <span>
                                                        <strong>Owner:</strong>{' '}
                                                        <span data-wp-mem-wiki-cell="owner">{wikiOwnerLabel(item)}</span>
                                                    </span>
                                                    <span>
                                                        <strong>Section:</strong>{' '}
                                                        <span data-wp-mem-wiki-cell="section">
                                                            {item.sectionLabel || 'Uncategorized'}
                                                        </span>
                                                    </span>
                                                    <span>
                                                        <strong>Reviewer:</strong>{' '}
                                                        <span data-wp-mem-wiki-cell="reviewer">
                                                            {wikiReviewerLabel(item)}
                                                        </span>
                                                    </span>
                                                    <span>
                                                        <strong>Last reviewed:</strong>{' '}
                                                        <span data-wp-mem-wiki-cell="reviewedAt">
                                                            {wikiReviewedDateLabel(item)}
                                                        </span>
                                                    </span>
                                                </Flex>
                                                {item.canReview && (
                                                    <Flex justify="flex-start" wrap gap={2}>
                                                        <Button
                                                            variant="secondary"
                                                            size="small"
                                                            disabled={rowBusy}
                                                            data-wp-mem-wiki-action="verified"
                                                            data-page-id={String(item.id)}
                                                            onClick={() => onReview(item.id, 'verified')}
                                                        >
                                                            Mark verified
                                                        </Button>
                                                        <Button
                                                            variant="tertiary"
                                                            size="small"
                                                            disabled={rowBusy}
                                                            data-wp-mem-wiki-action="needs_review"
                                                            data-page-id={String(item.id)}
                                                            onClick={() => onReview(item.id, 'needs_review')}
                                                        >
                                                            Needs review
                                                        </Button>
                                                    </Flex>
                                                )}
                                            </Flex>
                                        </CardBody>
                                    </Card>
                                </li>
                            );
                        })}
                    </ul>
                ) : (
                    <div className="wm-wiki-table-wrap">
                        <table className="widefat striped" aria-label="Wiki pages">
                            <thead>
                                <tr>
                                    <th scope="col">Page</th>
                                    <th scope="col">Path</th>
                                    <th scope="col">Owner</th>
                                    <th scope="col">Section</th>
                                    <th scope="col">Review status</th>
                                    <th scope="col">Reviewer</th>
                                    <th scope="col">Last reviewed</th>
                                    {hasAnyReviewable && <th scope="col">Actions</th>}
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((item) => {
                                    const rowBusy = busyKey.startsWith(`${item.id}:`);
                                    return (
                                        <tr key={item.id} data-wp-mem-wiki-row={String(item.id)}>
                                            <td>
                                                <Button
                                                    variant="link"
                                                    icon={pageIcon}
                                                    data-wp-mem-wiki-open={String(item.id)}
                                                    onClick={() => onOpen(item.id)}
                                                >
                                                    {item.title || '(Untitled)'}
                                                </Button>
                                            </td>
                                            <td data-wp-mem-wiki-cell="path">{wikiPathLabel(item)}</td>
                                            <td data-wp-mem-wiki-cell="owner">{wikiOwnerLabel(item)}</td>
                                            <td data-wp-mem-wiki-cell="section">
                                                {item.sectionLabel || 'Uncategorized'}
                                            </td>
                                            <td>
                                                <strong data-wp-mem-wiki-status-badge="">
                                                    {wikiStatusLabel(item.reviewStatus)}
                                                </strong>
                                            </td>
                                            <td data-wp-mem-wiki-cell="reviewer">{wikiReviewerLabel(item)}</td>
                                            <td data-wp-mem-wiki-cell="reviewedAt">
                                                {wikiReviewedDateLabel(item)}
                                            </td>
                                            {hasAnyReviewable && (
                                                <td>
                                                    {item.canReview ? (
                                                        <Flex justify="flex-start" wrap gap={1}>
                                                            <Button
                                                                variant="secondary"
                                                                size="small"
                                                                disabled={rowBusy}
                                                                data-wp-mem-wiki-action="verified"
                                                                data-page-id={String(item.id)}
                                                                onClick={() => onReview(item.id, 'verified')}
                                                            >
                                                                Mark verified
                                                            </Button>
                                                            <Button
                                                                variant="tertiary"
                                                                size="small"
                                                                disabled={rowBusy}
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
                                                </td>
                                            )}
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}

                <Flex justify="space-between" align="center" wrap gap={2}>
                    <span data-wp-mem-wiki-pagination-summary="">
                        {pagination.totalItems} {pagination.totalItems === 1 ? 'page' : 'pages'} · Page{' '}
                        {pagination.page} of {pagination.totalPages}
                    </span>
                    <Flex expanded={false} gap={2}>
                        <Button
                            variant="secondary"
                            size="small"
                            disabled={pagination.page <= 1}
                            onClick={() =>
                                onStateChange({ ...state, page: Math.max(1, pagination.page - 1) })
                            }
                        >
                            Previous
                        </Button>
                        <Button
                            variant="secondary"
                            size="small"
                            disabled={pagination.page >= pagination.totalPages}
                            onClick={() =>
                                onStateChange({
                                    ...state,
                                    page: Math.min(pagination.totalPages, pagination.page + 1),
                                })
                            }
                        >
                            Next
                        </Button>
                    </Flex>
                </Flex>
            </Flex>
        </div>
    );
}

/**
 * Separate DataViews + accessible fallback component for Wiki "All pages" and "Pages I own" (#497).
 */
export function WikiInventory({
    state,
    resource,
    compact,
    busyKey,
    onStateChange,
    onOpen,
    onReview,
}) {
    const DataViews = window.wpMemDataViews?.DataViews;
    const [visibleFields, setVisibleFields] = useState([...WIKI_DEFAULT_FIELDS]);
    const [pendingFilterFields, setPendingFilterFields] = useState([]);
    const data = resource.data;
    const effectiveState = useMemo(() => reconcileWikiPagination(state, data), [state, data]);
    const items = data?.items || [];
    const pagination = data?.pagination || {
        page: effectiveState.page,
        perPage: effectiveState.perPage,
        totalItems: items.length,
        totalPages: 1,
        hasMore: false,
    };

    const owners = useMemo(() => wikiOwnerChoices(data), [data]);
    const sections = useMemo(() => wikiSectionChoices(data), [data]);

    const view = useMemo(
        () => wikiInventoryViewFromState(effectiveState, { compact, visibleFields, pendingFilterFields }),
        [effectiveState, compact, visibleFields, pendingFilterFields]
    );

    const fields = useMemo(
        () => [
            {
                id: 'title',
                label: 'Page',
                type: 'text',
                enableHiding: false,
                enableGlobalSearch: true,
                enableSorting: true,
                filterBy: false,
                getValue: ({ item }) => item.title || '(Untitled)',
                render: WikiInventoryTitleCell,
            },
            {
                id: 'path',
                label: 'Path',
                type: 'text',
                enableSorting: true,
                filterBy: false,
                getValue: ({ item }) => wikiPathLabel(item),
                render: WikiInventoryPathCell,
            },
            {
                id: 'owner',
                label: 'Owner',
                type: 'text',
                enableSorting: true,
                elements: owners.map((owner) => ({ value: String(owner.id), label: owner.name })),
                filterBy: state.tab === 'owned' ? false : { operators: ['is'] },
                getValue: ({ item }) => (item.ownerId ? String(item.ownerId) : ''),
                render: WikiInventoryOwnerCell,
            },
            {
                id: 'section',
                label: 'Section',
                type: 'text',
                enableSorting: true,
                elements: sections.map((sec) => ({ value: sec.key, label: sec.label })),
                filterBy: { operators: ['is'] },
                getValue: ({ item }) => item.section || 'uncategorized',
                render: WikiInventorySectionCell,
            },
            {
                id: 'reviewStatus',
                label: 'Review status',
                type: 'text',
                enableSorting: true,
                elements: [...WIKI_REVIEW_STATUS_OPTIONS],
                filterBy: { operators: ['is'] },
                getValue: ({ item }) => item.reviewStatus || 'unreviewed',
                render: WikiInventoryStatusCell,
            },
            {
                id: 'reviewer',
                label: 'Reviewer',
                type: 'text',
                enableSorting: true,
                filterBy: false,
                getValue: ({ item }) => wikiReviewerLabel(item),
                render: WikiInventoryReviewerCell,
            },
            {
                id: 'reviewedAt',
                label: 'Last reviewed',
                type: 'text',
                enableSorting: true,
                filterBy: false,
                getValue: ({ item }) => wikiReviewedDateLabel(item),
                render: WikiInventoryReviewedAtCell,
            },
        ],
        [owners, sections, state.tab]
    );

    const actions = useMemo(
        () => [
            {
                id: 'open',
                label: 'Open page',
                isPrimary: true,
                callback: ([item]) => {
                    if (item?.id) onOpen(item.id);
                },
            },
            {
                id: 'mark_verified',
                label: 'Mark verified',
                isEligible: (item) => Boolean(item?.canReview),
                callback: ([item]) => {
                    if (item?.id) onReview(item.id, 'verified');
                },
            },
            {
                id: 'mark_needs_review',
                label: 'Needs review',
                isEligible: (item) => Boolean(item?.canReview),
                callback: ([item]) => {
                    if (item?.id) onReview(item.id, 'needs_review');
                },
            },
        ],
        [onOpen, onReview]
    );

    const renderContext = useMemo(() => ({ onOpen }), [onOpen]);

    const hasActiveFilters = Boolean(
        state.search || state.owner || state.section || state.reviewStatus
    );

    const handleDataViewsChange = (incoming) => {
        if (Array.isArray(incoming?.fields)) {
            setVisibleFields(incoming.fields);
        }
        if (Array.isArray(incoming?.filters)) {
            setPendingFilterFields(
                incoming.filters
                    .filter((entry) => entry && typeof entry.field === 'string' && !entry.value)
                    .map((entry) => entry.field)
            );
        }
        onStateChange(nextWikiInventoryState(effectiveState, incoming));
    };

    const toggleNeedsReview = () => {
        setPendingFilterFields((prev) => prev.filter((field) => field !== 'reviewStatus'));
        onStateChange({
            ...state,
            reviewStatus: state.reviewStatus === 'needs_review' ? '' : 'needs_review',
            page: 1,
        });
    };

    const clearFilters = () => {
        setPendingFilterFields([]);
        onStateChange({
            ...state,
            search: '',
            owner: 0,
            section: '',
            reviewStatus: '',
            page: 1,
        });
    };

    return (
        <section
            aria-label={state.tab === 'owned' ? 'Pages I own' : 'All pages'}
            data-wp-mem-wiki-inventory={state.tab}
        >
            <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={3}>
                <Flex justify="space-between" align="center" wrap gap={2}>
                    <Flex expanded={false} wrap align="center" gap={2}>
                        <Button
                            variant={state.reviewStatus === 'needs_review' ? 'primary' : 'secondary'}
                            size="small"
                            aria-pressed={state.reviewStatus === 'needs_review'}
                            data-wp-mem-wiki-quick-filter="needs_review"
                            onClick={toggleNeedsReview}
                        >
                            Needs review
                        </Button>
                        {hasActiveFilters && (
                            <Button
                                variant="tertiary"
                                size="small"
                                data-wp-mem-wiki-clear-filters=""
                                onClick={clearFilters}
                            >
                                Clear filters
                            </Button>
                        )}
                    </Flex>
                    <span data-wp-mem-wiki-inventory-count="">
                        {pagination.totalItems} {pagination.totalItems === 1 ? 'page' : 'pages'}
                    </span>
                </Flex>

                {resource.error && (
                    <Notice status="error" isDismissible={false}>
                        {resource.error.message || 'Could not load wiki pages.'}
                    </Notice>
                )}

                {DataViews ? (
                    <InventoryRenderContext.Provider value={renderContext}>
                        <div className="wm-wiki-dataviews" data-wp-mem-wiki-dataviews="">
                            <DataViews
                                data={items}
                                fields={fields}
                                actions={actions}
                                view={view}
                                defaultLayouts={INVENTORY_LAYOUTS}
                                config={{ perPageSizes: [5, 10, 20, 50, 100] }}
                                getItemId={(item) => String(item.id)}
                                isLoading={resource.pending}
                                paginationInfo={{
                                    totalItems: pagination.totalItems,
                                    totalPages: pagination.totalPages,
                                }}
                                onChangeView={handleDataViewsChange}
                            />
                        </div>
                    </InventoryRenderContext.Provider>
                ) : (
                    <WikiInventoryFallback
                        state={effectiveState}
                        data={data}
                        compact={compact}
                        busyKey={busyKey}
                        owners={owners}
                        sections={sections}
                        onStateChange={onStateChange}
                        onOpen={onOpen}
                        onReview={onReview}
                    />
                )}
            </Flex>
        </section>
    );
}
