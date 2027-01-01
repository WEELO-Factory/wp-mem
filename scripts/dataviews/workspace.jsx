import { createContext, useContext, useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { Button, Flex } from '@wordpress/components';
import { DataViews, DataForm } from '@wordpress/dataviews';
import { useView } from '@wordpress/views';
import {
    asItem,
    changedProperties,
    describeFormFields,
    describeProperty,
    formFieldsSignature,
    formatGroupLabel,
    propertyId,
    viewQuery,
} from './fields.mjs';
import { ValidatedTagsField } from '../../src/admin/tags-field.jsx';

export { DataViews };

const layouts = { table: {}, list: {}, grid: { mediaField: 'preview', layout: { aspectRatio: '16/9' } } };
const customLayouts = { table: {} };
const RenderContext = createContext(null);

// Keep cell renderers as stable module-level components so DataViews table refreshes
// update props in place instead of unmounting open inline DataForm popovers (#45).
function TitleCell({ item }) {
    const { callbacks } = useContext(RenderContext);
    return (
        <Button variant="link" onClick={() => callbacks.open(item.record)}>
            {item.title}
        </Button>
    );
}

function PreviewCell({ item }) {
    const { callbacks } = useContext(RenderContext);
    return (
        <Button
            className="wm-gallery-preview"
            variant="link"
            aria-label={`Open ${item.title}`}
            onClick={() => callbacks.open(item.record)}
        >
            {item.record.preview ||
                (typeof item.record.fields.notes === 'string' && item.record.fields.notes) ||
                item.title}
        </Button>
    );
}

function PropertyCell({ item, field }) {
    const { schemaById, viewType, callbacks } = useContext(RenderContext);
    const property = schemaById.get(field.id);
    if (!property) return null;
    return callbacks.cell(item.record, property, viewType === 'table');
}

export function Records({
    db,
    saved,
    layout,
    perPage,
    people,
    records,
    pagination,
    callbacks,
    scope,
    search,
    searchLabel,
    clearFiltersToken = 0,
}) {
    const custom = ['board', 'calendar'].includes(layout);
    const [params, setParams] = useState({ search, page: pagination.page });
    const callbacksRef = useRef(callbacks);
    callbacksRef.current = callbacks;
    const data = useMemo(() => records.map((r) => asItem(r, db.fields)), [records, db.fields]);
    const defaultPerPage = Math.min(100, Math.max(1, Number(perPage || saved.pageSize) || 25));
    const perPageSizes = useMemo(
        () => Array.from(new Set([defaultPerPage, 10, 20, 25, 50, 100])).sort((a, b) => a - b),
        [defaultPerPage]
    );
    const defaultView = useMemo(() => {
        const first = saved.sort?.[0];
        const sort = first && {
            field: db.fields.some((f) => f.id === first.field) ? propertyId(first.field) : first.field,
            direction: first.direction,
        };
        const visibleIds = (saved.visibleFields ?? db.fields.map((f) => f.id)).filter(
            (id) => !db.titleFieldId || id !== db.titleFieldId
        );
        return {
            type: custom ? 'table' : layout,
            titleField: 'title',
            fields: visibleIds.map(propertyId),
            perPage: defaultPerPage,
            filters: [],
            ...(sort && { sort }),
            ...(!custom && saved.groupBy && db.fields.some((f) => f.id === saved.groupBy)
                ? { groupBy: { field: propertyId(saved.groupBy), direction: 'asc' } }
                : {}),
        };
    }, [db, saved, layout, custom, defaultPerPage]);
    const defaultLayouts = custom ? customLayouts : layouts;
    const { view, updateView, isModified, resetToDefault } = useView({
        kind: 'postType',
        name: 'wp_mem_record',
        slug: scope,
        defaultView,
        defaultLayouts,
        queryParams: params,
        onChangeQueryParams: setParams,
    });
    const query = JSON.stringify(viewQuery(view));
    // Changing visible columns is local. Only actual query changes go to REST.
    useEffect(() => {
        callbacksRef.current.query(JSON.parse(query));
    }, [query]);
    useEffect(() => {
        callbacks.onModified?.(isModified);
    }, [isModified]);
    const lastClearToken = useRef(clearFiltersToken);
    useEffect(() => {
        if (clearFiltersToken === lastClearToken.current) return;
        lastClearToken.current = clearFiltersToken;
        if (view.filters?.length) {
            updateView({ ...view, page: 1, filters: [] });
        }
    }, [clearFiltersToken, view, updateView]);
    const schemaById = useMemo(
        () => new Map(db.fields.map((field) => [propertyId(field.id), field])),
        [db.fields]
    );
    const fields = useMemo(
        () => [
            {
                id: 'title',
                label: db.titleColumn || 'Title',
                type: 'text',
                enableHiding: false,
                enableGlobalSearch: true,
                filterBy: false,
                render: TitleCell,
            },
            {
                id: 'preview',
                label: 'Page preview',
                type: 'media',
                filterBy: false,
                enableSorting: false,
                enableHiding: false,
                render: PreviewCell,
            },
            ...db.fields.map((field) => ({
                ...describeProperty(field, people),
                getValue: ({ item }) => formatGroupLabel(item.record, field, people),
                render: PropertyCell,
            })),
        ],
        [db.fields, people]
    );
    const renderContext = useMemo(
        () => ({ schemaById, viewType: view.type, callbacks }),
        [schemaById, view.type, callbacks]
    );
    const actions = useMemo(
        () => [
            { id: 'open', label: 'Open record', callback: ([item]) => callbacksRef.current.open(item.record) },
            {
                id: 'properties',
                label: 'Edit properties',
                isEligible: (item) => item.record.canEdit,
                callback: ([item]) => callbacksRef.current.edit(item.record),
            },
            {
                id: 'links',
                label: 'Copy record links',
                supportsBulk: true,
                callback: (items) => callbacksRef.current.copy(items.map((item) => item.record)),
            },
        ],
        []
    );
    const controls = isModified && (
        <Flex expanded={false} align="center" gap={2} wrap>
            <span className="wm-view-overrides-note">Personal settings override saved view changes.</span>
            <Button
                variant="tertiary"
                onClick={() => {
                    setParams({ search: '', page: 1 });
                    resetToDefault();
                }}
            >
                Reset view
            </Button>
        </Flex>
    );
    const props = {
        data,
        fields,
        actions,
        view,
        defaultLayouts,
        config: { perPageSizes },
        getItemId: (item) => String(item.id),
        onChangeView: (next) => updateView({ ...next, perPage: Math.min(100, Math.max(1, next.perPage || defaultPerPage)) }),
        paginationInfo: { totalItems: pagination.total, totalPages: pagination.totalPages },
    };
    if (!custom) {
        return (
            <RenderContext.Provider value={renderContext}>
                <DataViews {...props} header={controls} searchLabel={searchLabel} />
            </RenderContext.Provider>
        );
    }
    return (
        <RenderContext.Provider value={renderContext}>
            <DataViews {...props}>
                <Flex className="wm-db-custom-actions" justify="flex-start" align="center" wrap gap={2}>
                    <DataViews.Search label={searchLabel} />
                    <Flex expanded={false} align="center" gap={1}>
                        <DataViews.FiltersToggle />
                        <DataViews.ViewConfig />
                    </Flex>
                    {controls}
                </Flex>
                <DataViews.FiltersToggled />
                {callbacks.layout(
                    (view.fields || [])
                        .map((id) => db.fields.find((field) => propertyId(field.id) === id))
                        .filter(Boolean)
                )}
            </DataViews>
        </RenderContext.Provider>
    );
}

function TagsEdit({ data, field, onChange, hideLabelFromVision }) {
    const value = field.getValue({ item: data });
    const disabled = field.isDisabled({ item: data, field });
    const allowed = useMemo(() => (field.elements || []).map((element) => element.value), [field.elements]);
    return (
        <ValidatedTagsField
            label={hideLabelFromVision ? undefined : field.label}
            value={value}
            options={allowed}
            disabled={disabled}
            placeholder={field.placeholder}
            help={field.description}
            onChange={(next) => onChange(field.setValue({ item: data, value: next }))}
        />
    );
}

// Describe the schema to DataForm. Even related records use its built-in
// async options and array control, so keyboard and validation behavior match core.
export function RecordForm({ schema, record, people, loadOptions, changed }) {
    const [data, setData] = useState(() => asItem(record, schema));
    const fieldsSignature = formFieldsSignature(schema, people, record);
    const fields = useMemo(
        () => describeFormFields({ schema, record, people, loadOptions, tagsEdit: TagsEdit }),
        [fieldsSignature, loadOptions]
    );
    const form = useMemo(() => ({ fields: fields.map(({ id }) => id) }), [fields]);
    return (
        <DataForm
            fields={fields}
            data={data}
            form={form}
            onChange={(patch) => {
                setData((previous) => ({ ...previous, ...patch }));
                changed(changedProperties(patch, schema));
            }}
        />
    );
}
