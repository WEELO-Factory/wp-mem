import { useEffect, useMemo, useState } from '@wordpress/element';
import { Button, Flex } from '@wordpress/components';
import { DataViews, DataForm } from '@wordpress/dataviews';
import { useView } from '@wordpress/views';
import { asItem, changedProperties, describeProperty, propertyId, viewQuery } from './fields.mjs';
import { ValidatedTagsField } from '../../src/admin/tags-field.jsx';

export { DataViews };

const layouts = { table: {}, list: {}, grid: { mediaField: 'preview', layout: { aspectRatio: '16/9' } } };
const customLayouts = { table: {} };

export function Records({ db, saved, layout, people, records, pagination, callbacks, scope, search }) {
    const custom = ['board', 'calendar'].includes(layout);
    const [params, setParams] = useState({ search, page: pagination.page });
    const data = useMemo(() => records.map((r) => asItem(r, db.fields)), [records, db.fields]);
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
            perPage: saved.pageSize || 25,
            filters: [],
            ...(sort && { sort }),
            ...(!custom && saved.groupBy && db.fields.some((f) => f.id === saved.groupBy)
                ? { groupBy: { field: propertyId(saved.groupBy), direction: 'asc' } }
                : {}),
        };
    }, [db, saved, layout, custom]);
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
        callbacks.query(JSON.parse(query));
    }, [query]);
    const fields = useMemo(
        () => [
            {
                id: 'title',
                label: db.titleColumn || 'Title',
                type: 'text',
                enableHiding: false,
                enableGlobalSearch: true,
                filterBy: false,
                render: ({ item }) => (
                    <Button variant="link" onClick={() => callbacks.open(item.record)}>
                        {item.title}
                    </Button>
                ),
            },
            {
                id: 'preview',
                label: 'Page preview',
                type: 'media',
                filterBy: false,
                enableSorting: false,
                enableHiding: false,
                render: ({ item }) => (
                    <Button
                        variant="link"
                        aria-label={`Open ${item.title}`}
                        onClick={() => callbacks.open(item.record)}
                    >
                        {item.record.preview ||
                            (typeof item.record.fields.notes === 'string' && item.record.fields.notes) ||
                            item.title}
                    </Button>
                ),
            },
            ...db.fields.map((field) => ({
                ...describeProperty(field, people),
                render: ({ item }) => callbacks.cell(item.record, field, view.type === 'table'),
            })),
        ],
        [db, people, view.type, callbacks]
    );
    const actions = [
        { id: 'open', label: 'Open record', callback: ([item]) => callbacks.open(item.record) },
        {
            id: 'properties',
            label: 'Edit properties',
            isEligible: (item) => item.record.canEdit,
            callback: ([item]) => callbacks.edit(item.record),
        },
        {
            id: 'links',
            label: 'Copy record links',
            supportsBulk: true,
            callback: (items) => callbacks.copy(items.map((item) => item.record)),
        },
    ];
    const controls = isModified && (
        <Button
            variant="tertiary"
            onClick={() => {
                setParams({ search: '', page: 1 });
                resetToDefault();
            }}
        >
            Reset view
        </Button>
    );
    const props = {
        data,
        fields,
        actions,
        view,
        defaultLayouts,
        config: { perPageSizes: [10, 20, 25, 50, 100] },
        getItemId: (item) => String(item.id),
        onChangeView: (next) => updateView({ ...next, perPage: Math.min(100, next.perPage || 25) }),
        paginationInfo: { totalItems: pagination.total, totalPages: pagination.totalPages },
    };
    if (!custom) return <DataViews {...props} header={controls} />;
    return (
        <DataViews {...props}>
            <Flex wrap>
                <DataViews.Search />
                <DataViews.FiltersToggle />
                <DataViews.ViewConfig />
                {controls}
            </Flex>
            <DataViews.FiltersToggled />
            {callbacks.layout(
                (view.fields || [])
                    .map((id) => db.fields.find((field) => propertyId(field.id) === id))
                    .filter(Boolean)
            )}
        </DataViews>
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
    const fields = useMemo(
        () =>
            schema.map((property) => {
                const field = describeProperty(property, people);
                if (property.type === 'text') {
                    field.Edit = { control: 'textarea', rows: 2 };
                }
                if (property.type === 'relation') {
                    field.Edit = 'select';
                    field.getElements = async () => {
                        const { options } = await loadOptions(property.targetDb);
                        return options.map(({ id, title }) => ({ label: title, value: String(id) }));
                    };
                }
                if (property.type === 'status' || property.type === 'person') {
                    field.Edit = 'select';
                    field.elements.unshift({ label: 'Unassigned', value: '' });
                }
                if (property.type === 'tags' && property.options?.length) {
                    field.isValid = { elements: true };
                    field.Edit = TagsEdit;
                }
                return field;
            }),
        [schema, people, loadOptions]
    );
    return (
        <DataForm
            fields={fields}
            data={data}
            form={{ fields: fields.map(({ id }) => id) }}
            onChange={(patch) => {
                setData((previous) => ({ ...previous, ...patch }));
                changed(changedProperties(patch, schema));
            }}
        />
    );
}
