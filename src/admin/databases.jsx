import { createPortal, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from '@wordpress/element';
import {
    Button,
    Card,
    CardBody,
    CardHeader,
    CheckboxControl,
    Dropdown,
    DropdownMenu,
    Flex,
    FormTokenField,
    MenuItem,
    Notice,
    Panel,
    PanelBody,
    SearchControl,
    SelectControl,
    TextControl,
    TextareaControl,
    __experimentalTruncate as Truncate,
} from '@wordpress/components';
import { check, chevronLeft, chevronRight, database, moreVertical, pencil, plus, trash } from '@wordpress/icons';
import { databaseAccessGuidance, searchLabels } from './commands.mjs';
import {
    assignmentDatabases,
    assignmentPage,
    buildCalendarMonth,
    buildQueryString,
    canModifyPreset,
    canMoveBoardCard,
    chooseLayout,
    compatiblePresetFilters,
    createRecordSaver,
    FIELD_TYPES,
    formatFilterSummary,
    getOperatorsForType,
    groupRecordsForBoard,
    isUnavailableViewError,
    mergePrimarySort,
    monthKeyToDate,
    normalizeFilterRule,
    OPERATOR_LABELS,
    parseEmbedDataset,
    presetVisibilityOptions,
    quickFilterChoices,
    recordReference,
    resolveRecordReturnRoute,
    shouldSubmitTextCell,
    updateSortRule,
    viewVisibilityOptions,
} from './databases.mjs';
import {
    formatPropertyLabel,
    normalizeBooleanOperand,
    normalizeClearedPropertyValue,
    validateRecordValues,
} from '../../scripts/dataviews/fields.mjs';
import { ValidatedTagsField } from './tags-field.jsx';
import { FormDialog, Loading, post, useEvent, useResource, useSubmit, useWorkspace } from './ui.jsx';

const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
const layouts = { table: 'Table', list: 'List', grid: 'Gallery', board: 'Board', calendar: 'Calendar' };
const options = (rows) => rows.map((item) => ({ label: item.name || item.title, value: item.id }));
const choices = (values) => values.map((value) => ({ label: value, value }));
const emptyOption = { label: 'None', value: '' };
const endpoint = (db) => '/databases/' + db.id;
const monthOf = (date) => date.getFullYear() + '-' + String(date.getMonth() + 1).padStart(2, '0');
const recordHref = (app, id) => (app.config.workspaceUrl || location.href).split('#')[0] + '#/read/' + id;
const safeFields = (obj) => (obj && typeof obj === 'object' && !Array.isArray(obj) ? obj : {});
const pickSchemaFields = (obj, schema = []) => {
    const raw = safeFields(obj);
    const ids = new Set(schema.map((field) => field.id));
    return Object.fromEntries(Object.entries(raw).filter(([key]) => ids.has(key)));
};

function RelationLinks({ items }) {
    const { app } = useWorkspace();
    if (!items?.length) return null;
    return (
        <span className="wm-relation-links">
            {items.map((rel) => (
                <Button
                    key={rel.id}
                    variant="link"
                    size="small"
                    href={recordHref(app, rel.id)}
                    aria-label={'Open ' + rel.title}
                    onClick={(event) => {
                        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0)
                            return;
                        event.preventDefault();
                        app.go('read', rel.id);
                    }}
                >
                    {rel.title}
                </Button>
            ))}
        </span>
    );
}

function valueLabel(record, field, people) {
    return formatPropertyLabel(record, field, people);
}

function PropertyInput({ field, people, value, onChange, multiline = true }) {
    const relation = useResource(
        field.type === 'relation' ? '/databases/' + field.targetDb + '/relation-options' : null
    );
    const props = { label: field.name, value: value ?? '', onChange };
    if (field.type === 'boolean')
        return (
            <CheckboxControl
                label={field.name}
                __nextHasNoMarginBottom
                checked={normalizeBooleanOperand(value)}
                onChange={onChange}
            />
        );
    if (field.type === 'relation')
        return relation.data ? (
            <SelectControl
                {...sizes}
                {...props}
                multiple
                value={(value || []).map(String)}
                options={options(relation.data.options)}
            />
        ) : (
            <Loading resource={relation} />
        );
    if (field.type === 'person' || field.type === 'status')
        return (
            <SelectControl
                {...sizes}
                {...props}
                options={[emptyOption, ...(field.type === 'person' ? options(people) : choices(field.options))]}
            />
        );
    if (field.type === 'tags')
        return (
            <ValidatedTagsField
                label={field.name}
                options={field.options}
                value={value || []}
                onChange={onChange}
            />
        );
    if (field.type === 'text' && multiline) {
        return <TextareaControl __nextHasNoMarginBottom rows={2} {...props} />;
    }
    return (
        <TextControl {...sizes} {...props} type={field.type} step={field.type === 'number' ? 'any' : undefined} />
    );
}

const savers = new WeakMap();
function getRecordSaver(app) {
    let saver = savers.get(app);
    if (!saver) {
        saver = createRecordSaver();
        savers.set(app, saver);
    }
    return saver;
}

function Properties({ db, schema = db.fields, people, record, changed }) {
    const { app } = useWorkspace();
    const loadOptions = useCallback((id) => app.api('/databases/' + id + '/relation-options'), [app]);
    const [values, set] = useState(record.fields);
    const Form = window.wpMemDataViews?.RecordForm;
    if (Form)
        return <Form schema={schema} record={record} people={people} loadOptions={loadOptions} changed={changed} />;
    // WordPress versions without DataForm still supply all the input controls.
    return schema.map((field) => (
        <PropertyInput
            key={field.id}
            field={field}
            people={people}
            value={values[field.id] ?? field.default}
            onChange={(value) => {
                const normalized = normalizeClearedPropertyValue(field, value);
                set({ ...values, [field.id]: normalized });
                changed({ [field.id]: normalized });
            }}
        />
    ));
}

async function savePatch(app, db, record, changes) {
    const saver = getRecordSaver(app);
    return saver.save(
        { dbId: db.id, recordId: record.id, baseRevision: record.revision },
        (revision) =>
            app.api(endpoint(db) + '/records/' + record.id, {
                method: 'PATCH',
                data: { ...changes, revision },
            }),
        {
            onSaved(savedRecord) {
                app.emit('record-saved', { dbId: db.id, record: savedRecord });
                app.emit('pages-changed');
            },
            onConflict(serverRecord) {
                if (serverRecord) {
                    app.emit('record-saved', { dbId: db.id, record: serverRecord });
                }
                app.emit('pages-changed');
            },
        }
    );
}

function EditProperty({ db, field, record, people, onClose }) {
    const { app } = useWorkspace();
    const { busy, run, error } = useSubmit();
    const [patch, change] = useState(null);
    const mounted = useRef(true);
    useEffect(
        () => () => {
            mounted.current = false;
        },
        []
    );
    const schema = useMemo(() => [field], [field]);
    const mergedFields = patch ? { ...record.fields, ...patch } : record.fields;
    const { valid } = validateRecordValues(schema, mergedFields);
    const commit = () => {
        if (busy || !patch || !valid) return;
        run(async () => {
            try {
                await savePatch(app, db, record, { fields: patch });
                if (mounted.current) onClose();
            } catch (err) {
                if (!mounted.current) {
                    const fieldErrors =
                        err?.data?.errors && typeof err.data.errors === 'object'
                            ? Object.values(err.data.errors).filter(Boolean).join(' ')
                            : '';
                    app.notice(fieldErrors || err?.message || 'The change could not be saved.', 'error');
                }
                throw err;
            }
        });
    };
    return (
        <form
            className="wm-property"
            onKeyDown={(event) => {
                if (field.type !== 'text' || !shouldSubmitTextCell(event)) return;
                event.preventDefault();
                event.currentTarget.requestSubmit();
            }}
            onSubmit={(event) => {
                event.preventDefault();
                commit();
            }}
        >
            <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                <Properties {...{ db, schema, people, record }} changed={change} />
                {field.type === 'text' && <small>Enter saves. Shift+Enter adds a line break.</small>}
                {error && (
                    <Notice status="error" isDismissible={false}>
                        {error}
                    </Notice>
                )}
                <Flex justify="flex-end">
                    <Button
                        type="button"
                        variant="tertiary"
                        onMouseDown={(event) => event.preventDefault()}
                        onClick={onClose}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        variant="primary"
                        isBusy={busy}
                        disabled={busy || !patch || !valid}
                        accessibleWhenDisabled={busy}
                    >
                        Save
                    </Button>
                </Flex>
            </Flex>
        </form>
    );
}

function Cell({ db, field, record, people, editable }) {
    const popoverProps = { placement: 'bottom-start', flip: true, resize: false, shift: true };
    if (field.type === 'relation') {
        const items = record.resolvedRelations?.[field.id] || [];
        const canInlineEdit = Boolean(editable && record.canEdit);
        if (!items.length) {
            if (!canInlineEdit) return '—';
            return (
                <Dropdown
                    popoverProps={popoverProps}
                    renderToggle={({ isOpen, onToggle }) => (
                        <Button
                            className="wm-cell-edit"
                            size="small"
                            aria-label={'Edit ' + field.name + ' for ' + record.title}
                            aria-expanded={isOpen}
                            onClick={onToggle}
                        >
                            —
                        </Button>
                    )}
                    renderContent={({ onClose }) => <EditProperty {...{ db, field, record, people, onClose }} />}
                />
            );
        }
        return (
            <span className="wm-relation-cell">
                <RelationLinks items={items} />
                {canInlineEdit && (
                    <Dropdown
                        popoverProps={popoverProps}
                        renderToggle={({ isOpen, onToggle }) => (
                            <Button
                                className="wm-cell-edit"
                                size="small"
                                icon={pencil}
                                label={'Edit ' + field.name + ' for ' + record.title}
                                aria-expanded={isOpen}
                                onClick={onToggle}
                            />
                        )}
                        renderContent={({ onClose }) => <EditProperty {...{ db, field, record, people, onClose }} />}
                    />
                )}
            </span>
        );
    }
    const label = valueLabel(record, field, people) || '—';
    if (!editable || !record.canEdit) return label;
    return (
        <Dropdown
            popoverProps={popoverProps}
            renderToggle={({ isOpen, onToggle }) => (
                <Button
                    className="wm-cell-edit"
                    size="small"
                    aria-label={'Edit ' + field.name + ' for ' + record.title}
                    aria-expanded={isOpen}
                    onClick={onToggle}
                >
                    {label}
                </Button>
            )}
            renderContent={({ onClose }) => <EditProperty {...{ db, field, record, people, onClose }} />}
        />
    );
}

export function RecordProperties({ page }) {
    const { app, route, revision, open } = useWorkspace();
    const context = useResource('/records/' + page.id + '/context', revision);
    useEvent('record-saved', ({ record: savedRecord }) => {
        if (!savedRecord || Number(savedRecord.id) !== Number(page.id)) return;
        context.update((current) => {
            if (!current?.isRecord) return current;
            if ((Number(savedRecord.revision) || 0) < (Number(current.record?.revision) || 0)) return current;
            return { ...current, record: savedRecord };
        });
    });
    if (context.pending && !context.data) return <p role="status">Loading record properties…</p>;
    if (context.error) return <Loading resource={context} />;
    if (!context.data?.isRecord) return <p>Record properties are unavailable.</p>;
    const { database: db, people } = context.data;
    const record = getRecordSaver(app).reconcileSingle(db.id, context.data.record);
    const back = resolveRecordReturnRoute(route.origin, db);
    return (
        <Card className="wm-record-properties">
            <CardHeader wrap gap={2}>
                <Button
                    icon={database}
                    variant="link"
                    onClick={() =>
                        app.go(
                            'database',
                            back.dbId,
                            back.savedView || back.month
                                ? { savedView: back.savedView, month: back.month }
                                : undefined
                        )
                    }
                >
                    {db.title}
                </Button>
                <Flex expanded={false} wrap gap={2}>
                    {record.canEdit && (
                        <Button variant="secondary" onClick={() => open({ type: 'record', db, people, record })}>
                            Edit properties
                        </Button>
                    )}
                    {db.canCreateRecord && (
                        <Button
                            variant="secondary"
                            icon={plus}
                            onClick={() => open({ type: 'record', db, people, sourceId: record.id })}
                        >
                            New record
                        </Button>
                    )}
                </Flex>
            </CardHeader>
            <CardBody>
                {db.fields.map((field) => (
                    <Flex key={field.id} className="wm-record-prop-row" wrap gap={2} align="center" justify="space-between">
                        <span className="wm-record-prop-label">{field.name}</span>
                        <Cell {...{ db, record, people, field }} editable />
                    </Flex>
                ))}
                <p className="wm-record-meta">
                    Created by {record.creator?.name} · Last edited by {record.lastEditor?.name}
                </p>
            </CardBody>
        </Card>
    );
}

export function Directory() {
    const { app, collections, open } = useWorkspace();
    if (collections.pending || !collections.data) return <Loading resource={collections} />;
    const { databases, canCreate } = collections.data;
    return (
        <Flex
            direction="column"
            expanded={false}
            justify="flex-start"
            gap={4}
            align="stretch"
            className="wm-screen"
        >
            <Flex wrap gap={2}>
                <h1>Databases</h1>
                {canCreate && (
                    <Button variant="primary" icon={plus} onClick={() => open('new-database')}>
                        New database
                    </Button>
                )}
            </Flex>
            {!databases.length && <p>No databases to show. {databaseAccessGuidance}</p>}
            {databases.map((db) => (
                <Card key={db.id}>
                    <CardBody>
                        <MenuItem
                            icon={database}
                            info={db.description}
                            shortcut={String(db.recordCount ?? '')}
                            onClick={() => app.go('database', db.id)}
                        >
                            {db.title}
                        </MenuItem>
                    </CardBody>
                </Card>
            ))}
        </Flex>
    );
}

function UnavailableEmbed({ dbId, previousViewId, occurrence = 0, pageId = 0, canEditPage = false, onReplaced }) {
    const { app, collections } = useWorkspace();
    const { busy, run, error } = useSubmit();
    const db = useMemo(
        () => collections.data?.databases?.find((item) => Number(item.id) === Number(dbId)) || null,
        [collections.data, dbId]
    );
    const [replacement, setReplacement] = useState('');
    useEffect(() => {
        if (db?.views?.length && !replacement) {
            setReplacement(db.views[0].id);
        }
    }, [db, replacement]);
    const canReplace = Boolean(canEditPage && pageId > 0 && dbId > 0 && db);
    return (
        <Card className="wm-embedded wm-embedded-unavailable">
            <CardBody>
                <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                    <Notice status="warning" isDismissible={false}>
                        This linked saved view is unavailable. Its filters could not be loaded, so no records are
                        shown.
                    </Notice>
                    {canEditPage && pageId > 0 && dbId > 0 && !collections.data && <Loading resource={collections} />}
                    {canReplace && (
                        <>
                            <Flex wrap align="flex-end" justify="flex-start">
                                <SelectControl
                                    {...sizes}
                                    label="Replacement saved view"
                                    value={replacement}
                                    onChange={setReplacement}
                                    options={[{ label: 'Default saved view', value: '' }, ...options(db.views || [])]}
                                />
                                <Button
                                    variant="primary"
                                    isBusy={busy}
                                    disabled={busy}
                                    onClick={() =>
                                        run(async () => {
                                            await app.api('/documents/' + pageId + '/embed', {
                                                method: 'PATCH',
                                                data: {
                                                    databaseId: db.id,
                                                    previousViewId,
                                                    occurrence,
                                                    viewId: replacement,
                                                },
                                            });
                                            onReplaced?.(replacement);
                                            app.emit('pages-changed');
                                        })
                                    }
                                >
                                    Update linked view
                                </Button>
                            </Flex>
                            {error && (
                                <Notice status="error" isDismissible={false}>
                                    {error}
                                </Notice>
                            )}
                        </>
                    )}
                </Flex>
            </CardBody>
        </Card>
    );
}

export function EmbeddedDatabases({ elements, pageId = 0, canEditPage = false }) {
    const seen = new Map();
    return elements.map((target, i) => {
        const parsed = parseEmbedDataset(target.dataset);
        const matchKey = `${parsed.dbId}:${parsed.viewId}`;
        const occurrence = seen.get(matchKey) || 0;
        seen.set(matchKey, occurrence + 1);
        if (parsed.unavailable || parsed.dbId > 0) {
            return createPortal(
                <Database
                    embedded
                    id={parsed.dbId}
                    initialView={parsed.viewId}
                    initialLayout={parsed.layout}
                    initialPerPage={parsed.perPage}
                    initialUnavailable={parsed.unavailable}
                    embedKey={`${pageId || 0}-${i}`}
                    pageId={pageId}
                    canEditPage={Boolean(canEditPage && (parsed.canEditPage || !parsed.unavailable))}
                    occurrence={occurrence}
                />,
                target,
                String(i)
            );
        }
        return null;
    });
}

export function HomeAssignments({ databases }) {
    const { collections } = useWorkspace();
    const refreshing = !databases && collections.pending;
    const eligible = assignmentDatabases(refreshing ? collections.data?.databases : databases);
    if (!eligible.length) return null;
    return (
        <Panel className="wm-assignments">
            {eligible.map((db) => (
                <PanelBody key={db.id} title={refreshing ? 'My open assignments' : 'My open assignments in ' + db.title} initialOpen={false}>
                    <AssignmentList db={db} refreshing={refreshing} />
                </PanelBody>
            ))}
        </Panel>
    );
}

function AssignmentList({ db, refreshing }) {
    const { app, revision } = useWorkspace();
    const [page, setPage] = useState(1);
    const [last, remember] = useState(null);
    const list = useRef(/** @type {HTMLDivElement | null} */ (null));
    const focused = useRef(/** @type {HTMLElement | null} */ (null));
    const query = buildQueryString({
        layout: 'table',
        replaceFilters: true,
        filters: [
            { field: 'owner', op: 'is_me' },
            { field: 'status', op: 'neq', value: 'Done' },
        ],
        page,
        perPage: 6,
    });
    const resource = useResource(refreshing ? null : endpoint(db) + query, revision);
    const { busy, rewind, visible, pagination } = assignmentPage(page, resource, last, revision);
    useEffect(() => {
        if (rewind) setPage(1);
        else if (!busy && resource.data) remember({ revision, data: resource.data });
        else if (!busy && !visible) remember(null);
    }, [rewind, busy, revision, resource.data, visible]);
    useLayoutEffect(() => {
        const target = focused.current;
        if (busy || !target || target.isConnected || document.activeElement !== document.body) return;
        (list.current?.querySelector('button') ?? list.current)?.focus();
    }, [busy, visible, resource.error]);
    return (
        <div
            ref={list}
            tabIndex={-1}
            aria-busy={busy}
            onFocusCapture={(event) => { focused.current = event.target; }}
            onBlurCapture={(event) => { if (event.relatedTarget) focused.current = null; }}
        >
            {visible?.records.map((record) => (
                <MenuItem
                    key={record.id}
                    role="button"
                    className="wm-home-item"
                    title={record.title}
                    suffix={<Truncate className="wm-assignment-status">{record.fields.status}</Truncate>}
                    onClick={() => app.go('read', record.id)}
                >
                    <Truncate className="wm-item-title">{record.title}</Truncate>
                </MenuItem>
            ))}
            {!busy && !resource.error && !visible?.records.length && <p>No open assignments.</p>}
            <Pager
                info={pagination}
                busy={busy}
                keepFocus
                change={(next) => next === page ? resource.retry() : setPage(next)}
            />
            {(busy || resource.error) && <Loading resource={resource} />}
        </div>
    );
}

function QuickFilters({ presets, value, onChange }) {
    const { shortcuts, more } = quickFilterChoices(presets);
    const extra = more.some((preset) => preset.id === value);
    return (
        <Flex
            role="group"
            aria-label="Quick filters"
            className="wm-quick-filters"
            expanded={false}
            wrap
            gap={2}
            justify="flex-start"
        >
            {shortcuts.map((preset) => {
                const active = value === preset.id;
                return (
                    <Button
                        key={preset.id}
                        variant="secondary"
                        isPressed={active}
                        icon={active ? check : undefined}
                        onClick={() => onChange(active ? '' : preset.id)}
                    >
                        {preset.name}
                    </Button>
                );
            })}
            {more.length > 0 && (
                <SelectControl
                    {...sizes}
                    label="More quick filters"
                    hideLabelFromVision
                    value={extra ? value : ''}
                    onChange={onChange}
                    options={[{ label: extra ? 'Clear quick filter' : 'More quick filters…', value: '' }, ...options(more)]}
                />
            )}
        </Flex>
    );
}

export function Database({
    embedded = false,
    id,
    initialView = '',
    initialLayout = '',
    initialPerPage = null,
    initialUnavailable = false,
    embedKey = '',
    pageId = 0,
    canEditPage = false,
    occurrence = 0,
}) {
    const { app, route } = useWorkspace();
    const [embeddedView, setEmbeddedView] = useState(initialView);
    const [embeddedLayout, setEmbeddedLayout] = useState(initialLayout);
    const [unavailable, setUnavailable] = useState(initialUnavailable);
    const [storedViewId, setStoredViewId] = useState(initialView);
    const dbId = id || route.id;
    const view = embedded ? embeddedView : route.savedView || '';
    const layoutOverride = embedded ? embeddedLayout : '';
    const selectView = useCallback(
        (/** @type {string} */ nextView, options) => {
            if (embedded) {
                setUnavailable(false);
                setEmbeddedView(nextView);
                setEmbeddedLayout('');
            } else {
                app.go('database', dbId, nextView, options);
            }
        },
        [app, dbId, embedded]
    );
    const replaceUnavailable = useCallback((/** @type {string} */ nextView) => {
        setUnavailable(false);
        setStoredViewId(nextView);
        setEmbeddedView(nextView);
    }, []);
    if (embedded && unavailable) {
        return (
            <UnavailableEmbed
                dbId={dbId}
                previousViewId={storedViewId}
                occurrence={occurrence}
                pageId={pageId}
                canEditPage={canEditPage}
                onReplaced={replaceUnavailable}
            />
        );
    }
    return (
        <RecordsPane
            key={`${dbId}:${view}:${layoutOverride}:${initialPerPage || ''}`}
            {...{
                embedded,
                view,
                setView: selectView,
                layoutOverride,
                initialPerPage,
                embedKey,
                pageId,
                canEditPage,
                previousViewId: storedViewId,
                occurrence,
                onUnavailableReplace: replaceUnavailable,
            }}
            id={dbId}
        />
    );
}

function RelationFilterSummaryItem({ rule, field, records, schema, people }) {
    const fromRecords = useMemo(() => {
        const tid = Number(rule.value);
        for (const rec of records || []) {
            const match = (rec.resolvedRelations?.[field.id] || []).find((item) => Number(item.id) === tid);
            if (match?.title) return match.title;
        }
        return '';
    }, [field.id, records, rule.value]);
    const resource = useResource(
        !fromRecords && field.targetDb && !['is_empty', 'is_not_empty'].includes(rule.op)
            ? '/databases/' + field.targetDb + '/relation-options'
            : null
    );
    const label = useMemo(() => {
        if (fromRecords) return fromRecords;
        if (!resource.data) return '';
        const match = resource.data.options.find((item) => Number(item.id) === Number(rule.value));
        return match ? match.title : 'Unavailable record';
    }, [fromRecords, resource.data, rule.value]);
    const labels = label ? { [String(rule.value ?? '')]: label } : {};
    return formatFilterSummary(rule, schema, people, labels);
}

function SavedFilterSummary({ db, saved, people, records, canModify, onEdit }) {
    const activeRules = (saved.filters || []).filter((rule) => db.fields.some((field) => field.id === rule.field));
    if (!activeRules.length) return null;
    return (
        <Flex
            className="wm-saved-filters"
            role="status"
            aria-label="Saved view filters"
            justify="flex-start"
            align="center"
            wrap
            gap={2}
        >
            <strong>Saved filters ({activeRules.length}):</strong>
            {activeRules.map((rule, index) => {
                const field = db.fields.find((item) => item.id === rule.field);
                const text =
                    field?.type === 'relation' && !['is_empty', 'is_not_empty'].includes(rule.op) ? (
                        <RelationFilterSummaryItem
                            rule={rule}
                            field={field}
                            records={records}
                            schema={db.fields}
                            people={people}
                        />
                    ) : (
                        formatFilterSummary(rule, db.fields, people)
                    );
                return (
                    <span key={index} className="wm-saved-filter-chip">
                        {index > 0 ? ' · ' : ''}
                        {text}
                    </span>
                );
            })}
            {canModify && (
                <Button variant="link" onClick={onEdit}>
                    Edit saved filters
                </Button>
            )}
        </Flex>
    );
}

function RecordsPane({
    id,
    view,
    embedded,
    setView,
    layoutOverride = '',
    initialPerPage = null,
    embedKey = '',
    pageId = 0,
    canEditPage = false,
    previousViewId = '',
    occurrence = 0,
    onUnavailableReplace,
}) {
    const { app, route, open, revision, setHeader } = useWorkspace();
    const [month, setMonth] = useState(() => (!embedded && route.month ? monthKeyToDate(route.month) : new Date()));
    const [params, set] = useState(/** @type {Record<string, any>} */ (() => ({
        page: 1,
        filters: [],
        search: '',
        presetId: '',
        ...(initialPerPage ? { perPage: initialPerPage } : {}),
        ...(layoutOverride ? { layout: layoutOverride } : {}),
    })));
    const [extra, setExtra] = useState([]);
    const [hasPersonalOverrides, setHasPersonalOverrides] = useState(false);
    const [clearFiltersToken, setClearFiltersToken] = useState(0);
    useEffect(() => {
        if (!embedded && route.month) {
            setMonth(monthKeyToDate(route.month));
        }
    }, [embedded, route.month]);
    const query = {
        ...params,
        viewId: view,
        ...(layoutOverride ? { layout: layoutOverride } : {}),
        month: monthOf(month),
        filters: [...extra, ...params.filters],
    };
    const resource = useResource('/databases/' + id + buildQueryString(query), revision, 120, true);
    const result = resource.data;
    const db = result?.database;
    const saved = result?.activeView;
    const saver = getRecordSaver(app);
    // A user can open New record before the refresh finishes. Apply the server's
    // template list immediately to every visible instance of this database.
    useEvent('templates-changed', ({ dbId, templates }) => {
        if (db?.id !== dbId) return;
        resource.update((current) =>
            current ? { ...current, database: { ...current.database, templates } } : current
        );
    });
    // Apply server-acknowledged record saves immediately so consecutive edits
    // never race against debounced GET refreshes (#45).
    useEvent('record-saved', ({ dbId, record: savedRecord }) => {
        if (Number(id) !== Number(dbId) || !savedRecord) return;
        resource.update((current) => {
            if (!current?.records) return current;
            let changedAny = false;
            const nextRecords = current.records.map((item) => {
                if (Number(item.id) !== Number(savedRecord.id)) return item;
                if ((Number(savedRecord.revision) || 0) < (Number(item.revision) || 0)) return item;
                changedAny = true;
                return savedRecord;
            });
            return changedAny ? { ...current, records: nextRecords } : current;
        });
    });
    useLayoutEffect(() => {
        if (embedded) return;
        if (!db) {
            setHeader({ title: 'Database' });
            return;
        }
        setHeader({
            title: db.title,
            database: { ...db, viewTitle: saved.name, query: { ...query, viewId: saved.id } },
        });
    }, [db, saved]);
    useEffect(() => {
        if (embedded || !view) return;
        if ((saved && saved.id !== view) || resource.error?.code === 'wp_mem_view_not_found') {
            app.notice('That saved view is unavailable. Showing the default view.');
            setView('', { replace: true });
        }
    }, [app, embedded, resource.error?.code, saved, setView, view]);
    if (embedded && isUnavailableViewError(resource.error)) {
        return (
            <UnavailableEmbed
                dbId={id}
                previousViewId={previousViewId || view}
                occurrence={occurrence}
                pageId={pageId}
                canEditPage={canEditPage}
                onReplaced={(nextView) => (onUnavailableReplace ? onUnavailableReplace(nextView) : setView(nextView))}
            />
        );
    }
    if (!result) {
        if (!embedded && view && resource.error?.code === 'wp_mem_view_forbidden') {
            return (
                <Notice
                    status="error"
                    isDismissible={false}
                    actions={[{ label: 'Open default view', onClick: () => setView('', { replace: true }) }]}
                >
                    {resource.error.message || 'This saved view is unavailable.'}
                </Notice>
            );
        }
        return <Loading resource={resource} />;
    }
    const { people, pagination } = result;
    const records = saver.reconcile(db.id, result.records);
    const layout = chooseLayout({ layout: layoutOverride || saved.layout, types: db.fields.map((f) => f.type) });
    const canModify =
        saved.visibility === 'private' ? Number(saved.ownerId) === Number(app.config.userId) : db.canEdit;
    const canDeleteView =
        canModify && (saved.visibility === 'private' || db.views.filter((v) => v.visibility !== 'private').length > 1);
    const currentFilters = compatiblePresetFilters(extra, params.filters, db.fields);
    const selectedPreset = db.presets?.find((preset) => preset.id === params.presetId) || null;
    const canEditSelectedPreset = canModifyPreset(selectedPreset, db.canEdit, app.config.userId);
    const edit = (type, options = {}) =>
        open({
            type,
            db,
            people,
            saved,
            params,
            extra,
            setExtra,
            set,
            setView,
            embedded,
            hasPersonalOverrides,
            clearBarFilters: () => setClearFiltersToken((n) => n + 1),
            ...options,
        });
    const changed = (patch) => set((previous) => ({ ...previous, page: 1, lanePages: {}, ...patch }));
    const openRecord = (record) => {
        const activeMonth = layout === 'calendar' ? monthOf(month) : '';
        const useSavedView =
            !embedded && (route.savedView || saved.id !== db.defaultViewId || layout === 'calendar')
                ? saved.id
                : embedded && saved?.id
                  ? saved.id
                  : '';
        const origin =
            useSavedView || activeMonth
                ? {
                      dbId: db.id,
                      ...(useSavedView ? { savedView: useSavedView } : {}),
                      ...(activeMonth ? { month: activeMonth } : {}),
                  }
                : null;
        app.go('read', record.id, origin ? { origin } : undefined);
    };
    const callbacks = {
        query(next) {
            const savedSort = saved.sort || [];
            if (JSON.stringify(savedSort.slice(0, 1)) === JSON.stringify(next.sort)) {
                if (
                    !params.sort &&
                    next.search === params.search &&
                    next.page === params.page &&
                    next.perPage === pagination.perPage &&
                    JSON.stringify(next.filters) === JSON.stringify(params.filters)
                )
                    return;
                next = { ...next, sort: undefined };
            } else {
                const sort = params.sort || savedSort;
                if (JSON.stringify(sort.slice(0, 1)) === JSON.stringify(next.sort)) {
                    if (
                        next.search === params.search &&
                        next.page === params.page &&
                        next.perPage === pagination.perPage &&
                        JSON.stringify(next.filters) === JSON.stringify(params.filters)
                    )
                        return;
                    delete next.sort;
                } else if (next.sort?.length) {
                    next = { ...next, sort: mergePrimarySort(sort, next.sort) };
                }
            }
            changed(next);
        },
        onModified: setHasPersonalOverrides,
        open: openRecord,
        edit: (record) => edit('record', { record }),
        async copy(items) {
            try {
                const base = (app.config.workspaceUrl || location.href).split('#')[0];
                await navigator.clipboard.writeText(items.map((item) => base + '#/read/' + item.id).join('\n'));
                app.notice('Record links copied.');
            } catch {
                app.notice('Clipboard access is unavailable.', 'error');
            }
        },
        cell: (record, field, editable) => <Cell {...{ db, people, record, field, editable }} />,
        layout: (fields) => (
            <CustomLayout
                {...{
                    db,
                    saved,
                    fields,
                    records,
                    people,
                    pagination,
                    layout,
                    edit,
                    changed,
                    month,
                    setMonth,
                    params,
                    embedded,
                    view,
                    openRecord,
                }}
            />
        ),
    };
    const Records = window.wpMemDataViews?.Records;
    const fields = db.fields.filter((field) => !saved.visibleFields || saved.visibleFields.includes(field.id));
    const effectivePerPage = embedded ? initialPerPage || saved.pageSize || 25 : saved.pageSize || 25;
    const scope = embedded
        ? ['embed', app.config.siteId, embedKey, db.id, db.schemaVersion, saved.id, layout, effectivePerPage].join('-')
        : [app.config.siteId, db.id, db.schemaVersion, saved.id, layout].join('-');
    const copyLink = async () => {
        try {
            const base = (app.config.workspaceUrl || location.href).split('#')[0];
            const href = base + '#/database/' + db.id + (view && saved?.id ? '/' + saved.id : '');
            await navigator.clipboard.writeText(href);
            app.notice('Link copied.');
        } catch {
            app.notice('Clipboard access is unavailable.', 'error');
        }
    };
    const controls = [
        ...(!embedded ? [{ title: 'Copy link', onClick: copyLink }] : []),
        { title: 'New view', onClick: () => edit('add-view') },
        ...(canModify ? [{ title: 'Edit view', onClick: () => edit('edit-view') }] : []),
        ...(canDeleteView ? [{ title: 'Delete view', onClick: () => edit('remove-view') }] : []),
        { title: 'New quick filter', onClick: () => edit('add-preset', { initialFilters: currentFilters }) },
        ...(canEditSelectedPreset
            ? [
                  { title: 'Edit quick filter', onClick: () => edit('edit-preset', { preset: selectedPreset }) },
                  { title: 'Delete quick filter', onClick: () => edit('remove-preset', { preset: selectedPreset }) },
              ]
            : []),
        ...(db.canEdit
            ? [
                  { title: 'Database settings', onClick: () => edit('schema') },
                  { title: 'Templates', onClick: () => edit('templates') },
              ]
            : []),
    ];
    return (
        <Flex
            className={embedded ? 'wm-embedded' : 'wm-database'}
            direction="column"
            expanded={false}
            justify="flex-start"
            align="stretch"
            gap={3}
        >
            <Flex className="wm-db-header" wrap align="center">
                {embedded ? (
                    <Button variant="link" onClick={() => app.go('database', db.id)}>
                        {db.title}
                    </Button>
                ) : (
                    <h1>{db.title}</h1>
                )}
                <Flex expanded={false} wrap justify="flex-end">
                    {db.canCreateRecord && (
                        <Button variant="primary" icon={plus} onClick={() => edit('record')}>
                            New record
                        </Button>
                    )}
                    <DropdownMenu icon={moreVertical} label="Database options" controls={controls} />
                </Flex>
            </Flex>
            {db.description && !embedded && <p className="wm-db-description">{db.description}</p>}
            <Flex className="wm-db-controls" justify="flex-start" align="flex-end" wrap gap={3}>
                <SelectControl
                    {...sizes}
                    label="Saved view"
                    value={saved.id}
                    onChange={(nextView) => setView(nextView)}
                    options={options(db.views)}
                />
                {db.presets?.length > 0 && (
                    <QuickFilters
                        presets={db.presets}
                        value={params.presetId}
                        onChange={(presetId) => changed({ presetId })}
                    />
                )}
                {canEditSelectedPreset && (
                    <>
                        <Button
                            variant="tertiary"
                            onClick={() => edit('edit-preset', { preset: selectedPreset })}
                        >
                            Edit quick filter
                        </Button>
                        <Button
                            variant="tertiary"
                            isDestructive
                            onClick={() => edit('remove-preset', { preset: selectedPreset })}
                        >
                            Delete quick filter
                        </Button>
                    </>
                )}
                <Button variant="tertiary" onClick={() => edit('filters')}>
                    Advanced filters{extra.length ? ' (' + extra.length + ')' : ''}
                </Button>
                {currentFilters.length > 0 && (
                    <Button
                        variant="tertiary"
                        onClick={() => edit('add-preset', { initialFilters: currentFilters })}
                    >
                        Save quick filter
                    </Button>
                )}
            </Flex>
            <SavedFilterSummary
                db={db}
                saved={saved}
                people={people}
                records={records}
                canModify={canModify}
                onEdit={() => edit('edit-view')}
            />
            <div aria-busy={resource.pending}>
                {Records ? (
                    <Records
                        {...{
                            db,
                            saved,
                            layout,
                            perPage: effectivePerPage,
                            people,
                            records,
                            pagination,
                            callbacks,
                            scope,
                            search: params.search,
                            searchLabel: searchLabels.records,
                            clearFiltersToken,
                        }}
                    />
                ) : (
                    <>
                        <SearchControl
                            {...sizes}
                            label={searchLabels.records}
                            placeholder={searchLabels.records}
                            value={params.search}
                            onChange={(search) => changed({ search })}
                        />
                        {['calendar', 'board'].includes(layout) ? (
                            callbacks.layout(fields)
                        ) : (
                            <ClassicRecords {...{ db, records, fields, layout, callbacks, pagination, changed }} />
                        )}
                    </>
                )}
            </div>
        </Flex>
    );
}

function ClassicRecords({ db, records, fields, layout, callbacks, pagination, changed }) {
    const visibleFields = db?.titleFieldId ? fields.filter((field) => field.id !== db.titleFieldId) : fields;
    const pager = <Pager info={pagination} change={(page) => changed({ page })} />;
    if (!records.length) return <p>No results</p>;
    if (layout === 'list' || layout === 'grid')
        return (
            <>
                {records.map((record) => (
                    <Card key={record.id}>
                        <CardBody>
                            <Flex wrap>
                                <Button variant="link" onClick={() => callbacks.open(record)}>
                                    {record.title}
                                </Button>
                                {record.canEdit && (
                                    <Button onClick={() => callbacks.edit(record)}>Edit properties</Button>
                                )}
                            </Flex>
                            {visibleFields.map((field) => (
                                <p key={field.id}>
                                    {field.name} · {callbacks.cell(record, field, false)}
                                </p>
                            ))}
                        </CardBody>
                    </Card>
                ))}
                {pager}
            </>
        );
    return (
        <>
            <div className="wm-table-wrap">
                <table className="widefat striped">
                    <thead>
                        <tr>
                            <th>{db?.titleColumn || 'Title'}</th>
                            {visibleFields.map((field) => (
                                <th key={field.id}>{field.name}</th>
                            ))}
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {records.map((record) => (
                            <tr key={record.id}>
                                <th scope="row">
                                    <Button variant="link" onClick={() => callbacks.open(record)}>
                                        {record.title}
                                    </Button>
                                </th>
                                {visibleFields.map((field) => (
                                    <td key={field.id}>{callbacks.cell(record, field, layout === 'table')}</td>
                                ))}
                                <td>
                                    {record.canEdit && (
                                        <Button onClick={() => callbacks.edit(record)}>Edit properties</Button>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {pager}
        </>
    );
}

function Pager({ info, change, busy = false, keepFocus = false }) {
    if (!info || info.totalPages < 2) return null;
    return (
        <Flex>
            <Button
                icon={chevronLeft}
                label="Previous page"
                disabled={busy || info.page <= 1}
                accessibleWhenDisabled={keepFocus}
                onClick={() => change(info.page - 1)}
            />
            <span aria-live={keepFocus ? 'polite' : undefined}>
                {info.page} / {info.totalPages}
            </span>
            <Button
                icon={chevronRight}
                label="Next page"
                disabled={busy || info.page >= info.totalPages}
                accessibleWhenDisabled={keepFocus}
                onClick={() => change(info.page + 1)}
            />
        </Flex>
    );
}

function CustomLayout({
    db,
    saved,
    fields,
    records,
    people,
    pagination,
    layout,
    edit,
    changed,
    month,
    setMonth,
    params,
    embedded = false,
    view = '',
    openRecord,
}) {
    const { app } = useWorkspace();
    const drag = useRef(null);
    const board = layout === 'board';
    const available = db.fields.filter((f) => f.type === (board ? 'status' : 'date'));
    const field = available.find((f) => f.id === (board ? saved.statusField : saved.dateField)) || available[0];
    const move = (record, value) => {
        if (!record?.canEdit || (record.fields[field.id] ?? '') === value) return;
        if (board) {
            const check = canMoveBoardCard({ record, field, targetStatus: value });
            if (!check.allowed) {
                app.notice(check.reason, 'error');
                return;
            }
            savePatch(app, db, record, { fields: { [field.id]: check.value } }).catch((e) =>
                app.notice(e.message, 'error')
            );
            return;
        }
        savePatch(app, db, record, { fields: { [field.id]: value } }).catch((e) => app.notice(e.message, 'error'));
    };
    const zone = (value) => ({
        onDragOver: (event) => {
            if (drag.current) event.preventDefault();
        },
        onDrop: (event) => {
            event.preventDefault();
            move(drag.current, value);
            drag.current = null;
        },
    });
    const add = (value) =>
        db.canCreateRecord && (
            <Button
                icon={plus}
                size="small"
                label={'New record for ' + value}
                onClick={() => edit('record', { preset: { [field.id]: value } })}
            />
        );
    const link = (record, className = 'wm-wrap-link') => (
        <Button
            className={className}
            variant="link"
            onClick={() => (openRecord ? openRecord(record) : app.go('read', record.id))}
        >
            {record.title}
        </Button>
    );
    const draggable = (record) => ({
        draggable: record.canEdit,
        onDragStart: (e) => {
            drag.current = record;
            e.dataTransfer.setData('text/plain', String(record.id));
        },
        onDragEnd: () => {
            drag.current = null;
        },
    });
    if (board) {
        const canEditBoard = db.canCreateRecord || records.some((item) => item.canEdit);
        const lanes = groupRecordsForBoard(records, field, {
            includeEmptyUnassigned: Boolean(canEditBoard && !field?.required),
        });
        return (
            <div className="wm-board">
                {lanes.map((lane) => {
                    const info = pagination.lanes?.find((item) => item.key === lane.key);
                    return (
                        <section key={lane.key} {...zone(lane.key)} aria-label={lane.label}>
                            <Flex className="wm-board-lane-header" align="center" justify="space-between" gap={2}>
                                <h2>
                                    {lane.label} ({info?.total ?? lane.records.length})
                                </h2>
                                {!lane.isUnassigned && add(lane.key)}
                            </Flex>
                            <Flex direction="column" expanded={false} justify="flex-start" gap={2} align="stretch">
                                {lane.records.map((record) => (
                                    <Card key={record.id} className="wm-board-card" {...draggable(record)}>
                                        <CardBody>
                                            <Flex direction="column" expanded={false} justify="flex-start" gap={2} align="stretch">
                                                {link(record, 'wm-wrap-link wm-board-card-title')}
                                                {fields
                                                    .filter((f) => f.id !== field.id)
                                                    .map((f) => {
                                                        if (f.type === 'relation') {
                                                            const items = record.resolvedRelations?.[f.id] || [];
                                                            return (
                                                                items.length > 0 && (
                                                                    <p key={f.id} className="wm-board-card-prop">
                                                                        <span>{f.name}</span> · <RelationLinks items={items} />
                                                                    </p>
                                                                )
                                                            );
                                                        }
                                                        const label = valueLabel(record, f, people);
                                                        return (
                                                            label && (
                                                                <p key={f.id} className="wm-board-card-prop">
                                                                    <span>{f.name}</span> · {label}
                                                                </p>
                                                            )
                                                        );
                                                    })}
                                                {record.canEdit && (
                                                    <SelectControl
                                                        {...sizes}
                                                        label={'Move ' + record.title}
                                                        hideLabelFromVision
                                                        options={
                                                            !field.required || lane.isUnassigned
                                                                ? [emptyOption, ...choices(field.options)]
                                                                : choices(field.options)
                                                        }
                                                        value={lane.key}
                                                        onChange={(value) => move(record, value)}
                                                    />
                                                )}
                                            </Flex>
                                        </CardBody>
                                    </Card>
                                ))}
                                <Pager
                                    info={info}
                                    change={(page) =>
                                        changed({ lanePages: { ...params.lanePages, [lane.key]: page } })
                                    }
                                />
                            </Flex>
                        </section>
                    );
                })}
            </div>
        );
    }

    const year = month.getFullYear(),
        index = month.getMonth();
    const matrix = buildCalendarMonth(records, field.id, year, index);
    const now = new Date();
    const todayIso = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
    const jump = (next) => {
        setMonth(next);
        if (!embedded) {
            app.syncRoute({
                savedView: view || saved.id,
                month: monthOf(next),
            });
        }
        changed({});
    };
    return (
        <>
            <Flex className="wm-calendar-bar" wrap align="flex-end" justify="space-between" gap={3}>
                <Flex className="wm-calendar-nav" expanded={false} justify="flex-start" align="center" gap={1}>
                    <Button
                        icon={chevronLeft}
                        label="Previous month"
                        onClick={() => jump(new Date(year, index - 1, 1))}
                    />
                    <h2>{month.toLocaleDateString(undefined, { month: 'long', year: 'numeric' })}</h2>
                    <Button
                        icon={chevronRight}
                        label="Next month"
                        onClick={() => jump(new Date(year, index + 1, 1))}
                    />
                    <Button variant="tertiary" onClick={() => jump(new Date())}>
                        Today
                    </Button>
                </Flex>
                <SelectControl
                    {...sizes}
                    label="Date field"
                    value={field.id}
                    options={options(available)}
                    onChange={(dateField) => changed({ dateField })}
                />
            </Flex>
            <div className="wm-calendar" aria-label="Monthly calendar">
                {matrix.days.slice(0, 7).map((day) => (
                    <strong key={day.iso}>
                        {new Date(day.iso + 'T12:00:00').toLocaleString(undefined, { weekday: 'short' })}
                    </strong>
                ))}
                {matrix.days.map((day) => (
                    <div
                        key={day.iso}
                        data-out-of-month={day.inMonth ? undefined : 'true'}
                        data-today={day.iso === todayIso ? 'true' : undefined}
                        {...zone(day.iso)}
                    >
                        <Flex className="wm-calendar-day-head" align="center" justify="space-between" gap={1}>
                            <time dateTime={day.iso}>
                                {day.inMonth
                                    ? day.day
                                    : new Date(day.iso + 'T12:00:00').toLocaleString(undefined, {
                                          day: 'numeric',
                                          month: 'short',
                                      })}
                            </time>
                            {add(day.iso)}
                        </Flex>
                        {day.records.map((record) => (
                            <div key={record.id} className="wm-calendar-event" {...draggable(record)}>
                                {link(record, 'wm-wrap-link wm-calendar-event-title')}
                                {record.canEdit && (
                                    <Button size="small" variant="tertiary" onClick={() => edit('record', { record })}>
                                        Edit
                                    </Button>
                                )}
                            </div>
                        ))}
                    </div>
                ))}
            </div>
            <PanelBody title={'Undated records (' + (pagination.lanes?.[0]?.total ?? matrix.undated.length) + ')'}>
                {matrix.undated.map((record) => (
                    <Flex
                        key={record.id}
                        className="wm-member-row wm-calendar-undated-row"
                        wrap
                        gap={2}
                        align="center"
                        justify="space-between"
                        {...draggable(record)}
                    >
                        {link(record)}
                        <Cell {...{ db, record, field, people }} editable />
                    </Flex>
                ))}
                <Pager info={pagination.lanes?.[0]} change={(page) => changed({ page })} />
            </PanelBody>
        </>
    );
}

export function DatabaseDialogs() {
    const { app, dialog, close } = useWorkspace();
    if (dialog === 'new-database') return <DatabaseForm />;
    if (!dialog?.db) return null;
    const { type, db, saved, setView } = dialog;
    if (type === 'schema') return <DatabaseForm db={db} />;
    if (type === 'record' || type === 'templates') return <RecordDialog {...dialog} />;
    if (type === 'filters') return <FiltersDialog {...dialog} />;
    if (type === 'add-preset' || type === 'edit-preset') return <PresetDialog {...dialog} />;
    if (type === 'remove-preset') {
        const { preset, params, set } = dialog;
        return (
            <FormDialog
                title="Delete quick filter?"
                destructive
                close={close}
                submit="Delete"
                save={async () => {
                    await app.api(endpoint(db) + '/presets/' + preset.id, { method: 'DELETE' });
                    if (params?.presetId === preset.id) {
                        set((previous) => ({ ...previous, presetId: '', page: 1, lanePages: {} }));
                    }
                    app.emit('pages-changed');
                    close();
                }}
            >
                Remove “{preset.name}” from {db.title}? Views and records will be kept.
            </FormDialog>
        );
    }
    if (type === 'remove-view')
        return (
            <FormDialog
                title="Delete view?"
                destructive
                close={close}
                submit="Delete"
                save={async () => {
                    await app.api(endpoint(db) + '/views/' + saved.id, { method: 'DELETE' });
                    if (!dialog.embedded) setView('', { replace: true });
                    app.emit('pages-changed');
                    close();
                }}
            >
                Remove “{saved.name}” from {db.title}? Records will be kept.
            </FormDialog>
        );
    return <ViewDialog {...dialog} />;
}

/**
 * @param {{ value: any, onChange: any, db?: any }} props
 */
function Layout({ value, onChange, db }) {
    return (
        <SelectControl
            {...sizes}
            label="Layout"
            {...{ value, onChange }}
            options={Object.entries(layouts)
                .filter(
                    ([layout]) =>
                        (layout !== 'grid' || window.wpMemDataViews) &&
                        (!db || chooseLayout({ layout, types: db.fields.map((f) => f.type) }) === layout)
                )
                .map(([value, label]) => ({ value, label }))}
        />
    );
}

function CreationVisibility({ value, onChange, record = false }) {
    const { app } = useWorkspace();
    if (!app.config.canPublishPages) {
        return <p>WordPress will save a draft because your account can’t publish pages.</p>;
    }
    const audience = record ? 'Database readers' : 'Signed-in workspace members';
    return (
        <SelectControl
            {...sizes}
            label="Visibility"
            value={value}
            onChange={onChange}
            options={[
                { label: 'Workspace', value: 'workspace' },
                { label: 'Private', value: 'private' },
            ]}
            help={
                value === 'workspace'
                    ? audience + ' can read this in wp-mem. It stays off the public site.'
                    : 'Only you and people with private page access can read this by default.'
            }
        />
    );
}

/**
 * @param {{ db?: any }} [props]
 */
function DatabaseForm({ db } = {}) {
    const { app, close, collections } = useWorkspace();
    const [title, name] = useState(db?.title || '');
    const [description, describe] = useState(db?.description || '');
    const [layout, setLayout] = useState('table');
    const [visibility, setVisibility] = useState(app.config.canPublishPages ? 'workspace' : 'private');
    const [fields, setFields] = useState(db?.fields || []);
    const [pending, setPending] = useState(/** @type {Record<string, any>} */ ({ type: 'text', options: [] }));
    const merge = (key) => (value) => setPending((previous) => ({ ...previous, [key]: value }));
    const availableDatabases = collections.data?.databases || [];
    const targetDatabase = availableDatabases.find((item) => String(item.id) === String(pending.targetDb));
    const canPairReciprocal = Boolean(targetDatabase?.canEdit);
    const id = (pending.name || '')
        .toLowerCase()
        .replace(/[^a-z0-9_-]+/g, '_')
        .replace(/^_+|_+$/g, '');
    const save = async () => {
        if (db) {
            const patch = fields !== db.fields ? { fields, schemaVersion: db.schemaVersion } : {};
            await app.api(endpoint(db), { method: 'PATCH', data: { title, description, ...patch } });
        } else {
            const created = await post(app, '/databases', { title, description, layout, visibility });
            app.go('database', created.database.id);
        }
        app.emit('pages-changed');
        close();
    };
    return (
        <FormDialog
            title={db ? 'Database settings' : 'Create database'}
            submit={db ? 'Save' : 'Create'}
            close={close}
            disabled={!title.trim() || Boolean(db && (!fields.length || pending.name?.trim()))}
            save={save}
        >
            <TextControl {...sizes} label="Name" value={title} onChange={name} required />
            <TextareaControl __nextHasNoMarginBottom label="Description" value={description} onChange={describe} />
            {!db ? (
                <>
                    <Layout value={layout} onChange={setLayout} />
                    <CreationVisibility value={visibility} onChange={setVisibility} />
                </>
            ) : (
                <>
                    <h2>Properties</h2>
                    {fields.map((field) => (
                        <Flex key={field.id} wrap gap={2} align="center" className="wm-member-row">
                            <span>
                                {field.name} · {field.type}
                                {field.required ? ' · required' : ''} {field.options?.join(', ')}
                                {field.type === 'relation' && (field.reciprocalFieldId || field.reciprocalName)
                                    ? ' (two-way)'
                                    : ''}
                            </span>
                            <Button
                                icon={trash}
                                label={'Remove ' + field.name}
                                isDestructive
                                onClick={() => setFields(fields.filter((item) => item.id !== field.id))}
                            />
                        </Flex>
                    ))}
                    <TextControl
                        {...sizes}
                        label="New property"
                        value={pending.name || ''}
                        onChange={merge('name')}
                    />
                    <SelectControl
                        {...sizes}
                        label="Type"
                        options={choices(FIELD_TYPES)}
                        value={pending.type}
                        onChange={merge('type')}
                    />
                    <CheckboxControl
                        __nextHasNoMarginBottom
                        label="Required"
                        checked={Boolean(pending.required)}
                        onChange={merge('required')}
                    />
                    {['status', 'tags'].includes(pending.type) && (
                        <FormTokenField
                            {...sizes}
                            label="Options"
                            value={pending.options}
                            onChange={merge('options')}
                        />
                    )}
                    {pending.type === 'relation' && (
                        <>
                            <SelectControl
                                {...sizes}
                                label="Related database"
                                value={pending.targetDb || ''}
                                onChange={(nextTargetDb) => {
                                    const nextTarget = availableDatabases.find(
                                        (item) => String(item.id) === String(nextTargetDb)
                                    );
                                    setPending((previous) => ({
                                        ...previous,
                                        targetDb: nextTargetDb,
                                        reciprocalName: nextTarget?.canEdit ? previous.reciprocalName || '' : '',
                                    }));
                                }}
                                options={[emptyOption, ...options(availableDatabases)]}
                            />
                            <TextControl
                                {...sizes}
                                label="Reciprocal field name (optional)"
                                value={canPairReciprocal ? pending.reciprocalName || '' : ''}
                                disabled={!canPairReciprocal}
                                help={
                                    !targetDatabase
                                        ? 'Select a related database first.'
                                        : canPairReciprocal
                                          ? 'Creates a paired relation property on ' +
                                            targetDatabase.title +
                                            ' so links stay in sync from both sides.'
                                          : 'Two-way links require edit access to ' +
                                            targetDatabase.title +
                                            '. You can still create a one-way relation.'
                                }
                                onChange={merge('reciprocalName')}
                            />
                        </>
                    )}
                    <Button
                        icon={plus}
                        variant="secondary"
                        disabled={
                            !id ||
                            fields.some((f) => f.id === id) ||
                            (pending.type === 'relation' && !pending.targetDb)
                        }
                        onClick={() => {
                            const nextField = /** @type {Record<string, any>} */ ({ ...pending, id });
                            if (pending.type === 'relation') {
                                nextField.targetDb = Number(pending.targetDb);
                                if (!canPairReciprocal || !nextField.reciprocalName?.trim()) {
                                    delete nextField.reciprocalName;
                                }
                            }
                            if (!nextField.required) delete nextField.required;
                            setFields([...fields, nextField]);
                            setPending({ type: 'text', options: [], required: false });
                        }}
                    >
                        Add property
                    </Button>
                </>
            )}
        </FormDialog>
    );
}

function SourceRecord({ databaseId, sourceId }) {
    const { revision } = useWorkspace();
    const context = useResource('/records/' + sourceId + '/context', revision);
    const source = recordReference(context.data, databaseId, sourceId);
    return (
        <section className="wm-record-source" aria-label="Source record">
            <Panel>
                <PanelBody title="Source record" initialOpen>
                    {context.pending || context.error ? (
                        <Loading resource={context} />
                    ) : source ? (
                        <dl>
                            <div className="wm-record-prop-row">
                                <dt className="wm-record-prop-label">Title</dt>
                                <dd><strong>{source.title}</strong></dd>
                            </div>
                            {source.properties.map(({ id, name, value }) => (
                                <div key={id} className="wm-record-prop-row">
                                    <dt className="wm-record-prop-label">{name}</dt>
                                    <dd>{value || '—'}</dd>
                                </div>
                            ))}
                        </dl>
                    ) : (
                        <p>Source record is unavailable.</p>
                    )}
                </PanelBody>
            </Panel>
        </section>
    );
}

function RecordDialog({ type, db, people, record, preset = {}, sourceId }) {
    const { app, close } = useWorkspace();
    const template = type === 'templates';
    const [templates, setTemplates] = useState(db.templates || []);
    const [editingTemplateId, setEditingTemplateId] = useState('');
    const [title, setTitle] = useState(record?.title || '');
    const [content, setContent] = useState('');
    const [description, describe] = useState('');
    const [templateId, chooseTemplate] = useState('');
    const [visibility, setVisibility] = useState(
        app.config.canPublishPages && db.postStatus === 'publish' ? 'workspace' : 'private'
    );
    const [fields, setFields] = useState(preset);
    const [edit, setEdit] = useState(false);
    const selected = templates?.find((t) => t.id === templateId);
    const editingTemplate = template ? templates?.find((t) => t.id === editingTemplateId) : null;
    const mergedFields = template
        ? pickSchemaFields(fields, db.fields)
        : { ...safeFields(record?.fields || selected?.fields), ...preset, ...fields };
    const { valid } = validateRecordValues(db.fields, mergedFields);
    const syncTemplates = ({ templates: nextTemplates }) => {
        setTemplates(nextTemplates);
        app.emit('templates-changed', { dbId: db.id, templates: nextTemplates });
    };
    const startEditTemplate = (item) => {
        setEditingTemplateId(item.id);
        setTitle(item.name || '');
        describe(item.description || '');
        setContent(item.content || '');
        setFields(pickSchemaFields(item.fields, db.fields));
    };
    const resetTemplateForm = () => {
        setEditingTemplateId('');
        setTitle('');
        describe('');
        setContent('');
        setFields({});
    };
    const save = async () => {
        if (!valid) return;
        if (template) {
            const payload = {
                name: title,
                fields: pickSchemaFields(fields, db.fields),
                description,
                content,
            };
            const result = editingTemplateId
                ? await app.api(endpoint(db) + '/templates/' + editingTemplateId, {
                      method: 'PATCH',
                      data: payload,
                  })
                : await post(app, endpoint(db) + '/templates', payload);
            syncTemplates(result);
        } else if (record) {
            await savePatch(app, db, record, { title, fields });
            if (app.route.view === 'read' && app.route.id === record.id) app.emit('document-changed');
        } else {
            const result = await post(app, endpoint(db) + '/records', { title, fields, templateId, visibility });
            if (edit) app.go('edit', result.record.id);
            else if (sourceId) app.go('read', result.record.id);
        }
        if (!record) app.emit('pages-changed');
        close();
    };
    const inputs = (
        <>
            {template &&
                templates.map((t) => (
                    <Flex key={t.id} wrap gap={2} align="center">
                        <span>{t.name}</span>
                        <Flex expanded={false} gap={1}>
                            <Button
                                label={'Edit ' + t.name}
                                icon={pencil}
                                isPressed={editingTemplateId === t.id}
                                onClick={() => startEditTemplate(t)}
                            />
                            <Button
                                label={'Delete ' + t.name}
                                icon={trash}
                                isDestructive
                                onClick={async () => {
                                    try {
                                        const result = await app.api(endpoint(db) + '/templates/' + t.id, {
                                            method: 'DELETE',
                                        });
                                        syncTemplates(result);
                                        if (editingTemplateId === t.id) resetTemplateForm();
                                        app.emit('pages-changed');
                                    } catch (e) {
                                        app.notice(e.message, 'error');
                                    }
                                }}
                            />
                        </Flex>
                    </Flex>
                ))}
            {template && editingTemplate && (
                <Flex wrap gap={2} align="center">
                    <strong>Editing “{editingTemplate.name}”</strong>
                    <Button variant="tertiary" size="small" onClick={resetTemplateForm}>
                        New template
                    </Button>
                </Flex>
            )}
            <TextControl
                {...sizes}
                label={template ? 'Template name' : 'Title'}
                value={title}
                onChange={setTitle}
                required
            />
            {!template && !record && (
                <>
                    <CreationVisibility value={visibility} onChange={setVisibility} record />
                    <SelectControl
                        {...sizes}
                        label="Template"
                        value={templateId}
                        onChange={(id) => {
                            chooseTemplate(id);
                            setFields(preset);
                        }}
                        options={[{ value: '', label: 'Blank page' }, ...options(templates || [])]}
                    />
                </>
            )}
            <Properties
                key={template ? 'tpl:' + (editingTemplateId || 'new') : 'rec:' + templateId}
                db={db}
                people={people}
                record={
                    record || {
                        fields: template
                            ? pickSchemaFields(editingTemplate?.fields, db.fields)
                            : { ...safeFields(selected?.fields), ...preset },
                    }
                }
                changed={(change) => setFields((old) => ({ ...old, ...change }))}
            />
            {template && (
                <>
                    <TextControl {...sizes} label="Description" value={description} onChange={describe} />
                    <TextareaControl
                        __nextHasNoMarginBottom
                        label="Page content"
                        value={content}
                        onChange={setContent}
                    />
                </>
            )}
            {!template && !record && (
                <CheckboxControl
                    __nextHasNoMarginBottom
                    label="Open editor after creating"
                    checked={edit}
                    onChange={setEdit}
                />
            )}
        </>
    );
    return (
        <FormDialog
            title={template ? 'Templates' : record ? 'Edit properties' : 'New record'}
            submit={template ? 'Save template' : record ? 'Save' : 'Create'}
            disabled={!title.trim() || !valid}
            close={close}
            save={save}
            size={sourceId ? 'large' : undefined}
        >
            {sourceId ? (
                <div className="wm-record-compose">
                    <SourceRecord databaseId={db.id} sourceId={sourceId} />
                    <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                        {inputs}
                    </Flex>
                </div>
            ) : inputs}
        </FormDialog>
    );
}

function RelationFilterInput({ field, value, onChange }) {
    const relation = useResource('/databases/' + field.targetDb + '/relation-options');
    if (!relation.data) return <Loading resource={relation} />;
    return (
        <SelectControl
            {...sizes}
            label={field.name}
            value={value == null ? '' : String(value)}
            onChange={onChange}
            options={[
                emptyOption,
                ...relation.data.options.map((item) => ({ label: item.title, value: String(item.id) })),
            ]}
        />
    );
}

function Rules({ db, people, rules, onChange }) {
    const replace = (i, next) => onChange(rules.map((old, index) => (i === index ? next : old)));
    const defaultValueFor = (field, op) => {
        if (['is_me', 'is_not_me', 'is_empty', 'is_not_empty'].includes(op)) return '';
        if (op === 'in' || op === 'not_in') return [];
        if (field.type === 'boolean') return false;
        return '';
    };
    const ruleFor = (field) => {
        const op = getOperatorsForType(field.type)[0];
        return { field: field.id, op, value: defaultValueFor(field, op) };
    };
    return (
        <>
            {rules.map((rule, i) => {
                const field = db.fields.find((f) => f.id === rule.field);
                if (!field) return null;
                const noValue = ['is_me', 'is_not_me', 'is_empty', 'is_not_empty'].includes(rule.op);
                const multiple = rule.op === 'in' || rule.op === 'not_in';
                const currentValue =
                    field.type === 'boolean' && !noValue ? normalizeBooleanOperand(rule.value) : rule.value;
                return (
                    <Flex key={i} wrap>
                        <SelectControl
                            {...sizes}
                            label="Property"
                            value={rule.field}
                            options={options(db.fields)}
                            onChange={(id) => replace(i, ruleFor(db.fields.find((f) => f.id === id)))}
                        />
                        <SelectControl
                            {...sizes}
                            label="Condition"
                            value={rule.op}
                            options={getOperatorsForType(field.type).map((value) => ({
                                value,
                                label: OPERATOR_LABELS[value],
                            }))}
                            onChange={(op) => replace(i, { ...rule, op, value: defaultValueFor(field, op) })}
                        />
                        {!noValue &&
                            (field.type === 'relation' ? (
                                <RelationFilterInput
                                    field={field}
                                    value={currentValue}
                                    onChange={(value) => replace(i, { ...rule, value })}
                                />
                            ) : (
                                <PropertyInput
                                    multiline={false}
                                    field={{
                                        ...field,
                                        type: multiple
                                            ? 'tags'
                                            : field.type === 'tags'
                                              ? 'status'
                                              : field.type,
                                    }}
                                    people={people}
                                    value={currentValue}
                                    onChange={(value) => replace(i, { ...rule, value })}
                                />
                            ))}
                        <Button
                            icon={trash}
                            label="Remove rule"
                            onClick={() => onChange(rules.filter((_, n) => n !== i))}
                        />
                    </Flex>
                );
            })}
            <Button
                variant="tertiary"
                icon={plus}
                disabled={!db.fields.length}
                onClick={() => onChange([...rules, ruleFor(db.fields[0])])}
            >
                Add filter
            </Button>
        </>
    );
}

function FiltersDialog({ db, people, extra, setExtra, set }) {
    const { app, close } = useWorkspace();
    const [rules, change] = useState(() => extra.map((rule) => normalizeFilterRule(rule, db.fields)));
    const [name, rename] = useState('');
    const save = async () => {
        const normalized = rules.map((rule) => normalizeFilterRule(rule, db.fields));
        if (name.trim()) {
            await post(app, endpoint(db) + '/presets', {
                name,
                visibility: db.canEdit ? 'shared' : 'private',
                filters: normalized,
            });
            app.emit('pages-changed');
        }
        setExtra(normalized);
        set((previous) => ({ ...previous, page: 1, lanePages: {} }));
        close();
    };
    return (
        <FormDialog title="Advanced filters" close={close} submit="Apply" save={save}>
            <Rules {...{ db, people, rules }} onChange={change} />
            {rules.length > 0 && (
                <TextControl {...sizes} label="Save as a quick filter (optional)" value={name} onChange={rename} />
            )}
        </FormDialog>
    );
}

function PresetDialog({ db, type, preset, initialFilters = [], people, set, setExtra, clearBarFilters }) {
    const { app, close } = useWorkspace();
    const creating = type === 'add-preset';
    const [name, setName] = useState(creating ? '' : preset?.name || '');
    const [visibility, setVisibility] = useState(
        creating ? (db.canEdit ? 'shared' : 'private') : preset?.visibility || 'shared'
    );
    const [rules, setRules] = useState(() =>
        (creating ? initialFilters : preset?.filters || [])
            .filter((rule) => db.fields.some((field) => field.id === rule.field))
            .map((rule) => normalizeFilterRule(rule, db.fields))
    );
    const vis = presetVisibilityOptions({
        creating,
        canEditDb: db.canEdit,
        preset,
        currentUserId: app.config.userId,
    });
    const save = async () => {
        const normalized = rules.map((rule) => normalizeFilterRule(rule, db.fields));
        const path = endpoint(db) + '/presets';
        const result = await app.api(creating ? path : path + '/' + preset.id, {
            method: creating ? 'POST' : 'PATCH',
            data: { name, visibility, filters: normalized },
        });
        if (creating && result?.preset?.id) {
            setExtra?.([]);
            clearBarFilters?.();
            set?.((previous) => ({
                ...previous,
                filters: [],
                presetId: result.preset.id,
                page: 1,
                lanePages: {},
            }));
        }
        app.emit('pages-changed');
        close();
    };
    return (
        <FormDialog
            title={creating ? 'New quick filter' : 'Edit quick filter'}
            submit="Save quick filter"
            disabled={!name.trim() || !rules.length}
            save={save}
            close={close}
        >
            <TextControl {...sizes} label="Preset name" required value={name} onChange={setName} />
            <SelectControl
                {...sizes}
                label="Visibility"
                value={visibility}
                onChange={setVisibility}
                disabled={vis.disabled}
                help={vis.help}
                options={[
                    { value: 'shared', label: 'Shared', disabled: !vis.canChooseShared },
                    { value: 'private', label: 'Private', disabled: !vis.canChoosePrivate },
                ]}
            />
            <Rules {...{ db, people, rules }} onChange={setRules} />
        </FormDialog>
    );
}

function ViewDialog({ db, type, saved, people, setView, hasPersonalOverrides = false }) {
    const { app, close } = useWorkspace();
    const creating = type === 'add-view';
    const [values, set] = useState(() =>
        creating
            ? {
                  name: '',
                  layout: 'table',
                  visibility: db.canEdit ? 'shared' : 'private',
                  visibleFields: db.fields.map((f) => f.id),
                  filters: [],
                  sort: [],
                  pageSize: 25,
              }
            : {
                  ...saved,
                  sort: (saved.sort || []).map((rule) => ({
                      field: rule.field,
                      direction: rule.direction || 'asc',
                  })),
                  filters: (saved.filters || []).map((rule) => normalizeFilterRule(rule, db.fields)),
              }
    );
    const change = (key) => (value) => set((previous) => ({ ...previous, [key]: value }));
    const save = async () => {
        const path = endpoint(db) + '/views';
        const { id: _viewId, effectiveLayout: _effectiveLayout, link: _link, ...payload } = values;
        payload.filters = (payload.filters || []).map((rule) => normalizeFilterRule(rule, db.fields));
        const result = await app.api(creating ? path : path + '/' + saved.id, {
            method: creating ? 'POST' : 'PATCH',
            data: payload,
        });
        if (creating) setView(result.view.id);
        app.emit('pages-changed');
        close();
    };
    const board = values.layout === 'board',
        calendar = values.layout === 'calendar';
    const layoutField = board ? 'statusField' : 'dateField';
    const vis = viewVisibilityOptions({
        creating,
        canEditDb: db.canEdit,
        saved,
        views: db.views,
        currentUserId: app.config.userId,
    });
    const sortRules = values.sort || [];
    const allSortOptions = [
        { value: 'title', label: 'Title' },
        ...options(db.fields),
        { value: 'createdAt', label: 'Created' },
        { value: 'modifiedAt', label: 'Last edited' },
        ...(sortRules.some((rule) => rule.field === 'id') ? [{ value: 'id', label: 'ID' }] : []),
    ];
    const sortOptionsFor = (index) => {
        const taken = new Set(sortRules.filter((_, i) => i !== index).map((rule) => rule.field));
        return [emptyOption, ...allSortOptions.filter((opt) => !taken.has(opt.value))];
    };
    const nextSortOption = allSortOptions.find((opt) => !sortRules.some((rule) => rule.field === opt.value));
    const primarySort = sortRules[0];
    return (
        <FormDialog title={creating ? 'New view' : 'Edit view'} submit="Save view" save={save} close={close}>
            {!creating && hasPersonalOverrides && (
                <Notice status="info" isDismissible={false}>
                    Personal view settings on this device take precedence over saved view changes until you select Reset
                    view.
                </Notice>
            )}
            <TextControl {...sizes} label="View name" required value={values.name} onChange={change('name')} />
            <Layout db={db} value={values.layout} onChange={change('layout')} />
            <SelectControl
                {...sizes}
                label="Visibility"
                value={values.visibility}
                onChange={change('visibility')}
                disabled={vis.disabled}
                help={vis.help}
                options={[
                    { value: 'shared', label: 'Shared', disabled: !vis.canChooseShared },
                    { value: 'private', label: 'Private', disabled: !vis.canChoosePrivate },
                ]}
            />
            {(board || calendar) && (
                <SelectControl
                    {...sizes}
                    label={board ? 'Status field' : 'Date field'}
                    help={
                        board
                            ? 'Board lanes group records by a status field. Dragging into Unassigned clears optional status fields.'
                            : 'Calendar plots records by the selected date field.'
                    }
                    value={values[layoutField] || ''}
                    onChange={change(layoutField)}
                    options={[
                        { label: 'Automatic', value: '' },
                        ...options(db.fields.filter((f) => f.type === (board ? 'status' : 'date'))),
                    ]}
                />
            )}
            <PanelBody title="Sort and group" initialOpen={false}>
                <Flex wrap align="flex-end">
                    <SelectControl
                        {...sizes}
                        label="Sort by"
                        value={primarySort?.field || ''}
                        onChange={(field) => change('sort')(updateSortRule(sortRules, 0, { field }))}
                        options={sortOptionsFor(0)}
                    />
                    {primarySort && (
                        <SelectControl
                            {...sizes}
                            label="Direction"
                            value={primarySort.direction}
                            onChange={(direction) => change('sort')(updateSortRule(sortRules, 0, { direction }))}
                            options={[
                                { value: 'asc', label: 'Ascending' },
                                { value: 'desc', label: 'Descending' },
                            ]}
                        />
                    )}
                </Flex>
                {sortRules.slice(1).map((rule, offset) => {
                    const index = offset + 1;
                    return (
                        <Flex key={index} wrap align="flex-end">
                            <SelectControl
                                {...sizes}
                                label={index === 1 ? 'Then by' : 'Then by ' + (index + 1)}
                                value={rule.field}
                                onChange={(field) => change('sort')(updateSortRule(sortRules, index, { field }))}
                                options={sortOptionsFor(index)}
                            />
                            <SelectControl
                                {...sizes}
                                label={index === 1 ? 'Then order' : 'Order ' + (index + 1)}
                                value={rule.direction}
                                onChange={(direction) =>
                                    change('sort')(updateSortRule(sortRules, index, { direction }))
                                }
                                options={[
                                    { value: 'asc', label: 'Ascending' },
                                    { value: 'desc', label: 'Descending' },
                                ]}
                            />
                            <Button
                                icon={trash}
                                label={'Remove sort rule ' + (index + 1)}
                                onClick={() => change('sort')(updateSortRule(sortRules, index, { field: '' }))}
                            />
                        </Flex>
                    );
                })}
                {primarySort && sortRules.length < 12 && nextSortOption && (
                    <Button
                        variant="tertiary"
                        icon={plus}
                        onClick={() =>
                            change('sort')([...sortRules, { field: nextSortOption.value, direction: 'asc' }])
                        }
                    >
                        Add sort
                    </Button>
                )}
                <SelectControl
                    {...sizes}
                    label="Group by"
                    value={values.groupBy || ''}
                    onChange={change('groupBy')}
                    options={[emptyOption, ...options(db.fields)]}
                />
                <TextControl
                    {...sizes}
                    type="number"
                    label="Records per page"
                    value={values.pageSize}
                    min={1}
                    max={100}
                    onChange={change('pageSize')}
                />
            </PanelBody>
            <PanelBody title="Visible properties" initialOpen={false}>
                {db.fields.map((field) => (
                    <CheckboxControl
                        key={field.id}
                        __nextHasNoMarginBottom
                        label={field.name}
                        checked={values.visibleFields.includes(field.id)}
                        onChange={(visible) =>
                            change('visibleFields')(
                                visible
                                    ? [...values.visibleFields, field.id]
                                    : values.visibleFields.filter((id) => id !== field.id)
                            )
                        }
                    />
                ))}
            </PanelBody>
            <PanelBody title="Saved filters" initialOpen={false}>
                <Rules db={db} people={people} rules={values.filters} onChange={change('filters')} />
            </PanelBody>
        </FormDialog>
    );
}
