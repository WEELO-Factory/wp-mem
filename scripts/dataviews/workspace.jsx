import { createRoot, useEffect, useLayoutEffect, useMemo, useRef, useState } from '@wordpress/element';
import { DataViews, DataForm } from '@wordpress/dataviews';
import { useView } from '@wordpress/views';
import { asItem, changedProperties, describeProperty, propertyId, viewQuery } from './fields.mjs';

const layouts = { table: {}, list: {}, grid: { mediaField: 'preview', layout: { aspectRatio: '16/9' } } };
const customLayouts = { table: {} };

// Reuse the workspace's inline editor, relation picker and keyboard-accessible
// board/calendar inside the same controlled view. React owns the wrapper only.
function WorkspaceElement({ create }) {
    const ref = useRef();
    useLayoutEffect(() => {
        const node = create();
        ref.current.replaceChildren(node);
        return () => node.remove();
    }, [create]);
    return <div ref={ref} />;
}

function Records({ db, saved, layout, people, records, pagination, callbacks, scope, search }) {
    const custom = ['board', 'calendar'].includes(layout);
    const [params, setParams] = useState({ search, page: pagination.page });
    const data = useMemo(() => records.map((r) => asItem(r, db.fields)), [records, db.fields]);
    const defaultView = useMemo(() => {
        const first = saved.sort?.[0];
        const sort = first && {
            field: db.fields.some((f) => f.id === first.field) ? propertyId(first.field) : first.field,
            direction: first.direction,
        };
        return {
            type: custom ? 'table' : layout,
            titleField: 'title',
            fields: (saved.visibleFields ?? db.fields.map((f) => f.id)).map(propertyId),
            perPage: saved.pageSize || 25,
            filters: [],
            ...(sort && { sort }),
            ...(!custom && saved.groupBy && db.fields.some((f) => f.id === saved.groupBy)
                ? { groupBy: { field: propertyId(saved.groupBy), direction: 'asc' } } : {}),
        };
    }, [db, saved, layout, custom]);
    const defaultLayouts = custom ? customLayouts : layouts;
    const { view, updateView, isModified, resetToDefault } = useView({
        kind: 'postType', name: 'wp_mem_record', slug: scope,
        defaultView, defaultLayouts, queryParams: params, onChangeQueryParams: setParams,
    });
    const query = JSON.stringify(viewQuery(view));
    // Changing visible columns is local. Only actual query changes go to REST.
    useEffect(() => {
        callbacks.query(JSON.parse(query));
    }, [query]);
    const fields = useMemo(() => [
        {
            id: 'title', label: 'Title', type: 'text', enableHiding: false,
            enableGlobalSearch: true, filterBy: false,
            render: ({ item }) => <button type="button" className="wm-db-record-link"
                onClick={() => callbacks.open(item.record)}>{item.title}</button>,
        },
        {
            id: 'preview', label: 'Page preview', type: 'media', filterBy: false,
            enableSorting: false, enableHiding: false,
            render: ({ item }) => <button type="button" className="wm-db-preview"
                aria-label={`Open ${item.title}`} onClick={() => callbacks.open(item.record)}>
                {item.record.preview || (typeof item.record.fields.notes === 'string' && item.record.fields.notes) || item.title}
            </button>,
        },
        ...db.fields.map((field) => ({
            ...describeProperty(field, people),
            render: ({ item }) => <WorkspaceElement create={() =>
                callbacks.cell(item.record, field, view.type === 'table')} />,
        })),
    ], [db, people, view.type, callbacks]);
    const actions = [
        { id: 'open', label: 'Open record', callback: ([item]) => callbacks.open(item.record) },
        { id: 'properties', label: 'Edit properties', isEligible: (item) => item.record.canEdit,
            callback: ([item]) => callbacks.edit(item.record) },
        { id: 'links', label: 'Copy record links', supportsBulk: true,
            callback: (items) => callbacks.copy(items.map((item) => item.record)) },
    ];
    const controls = isModified && <button className="wm-db-btn" type="button"
        onClick={() => { setParams({ search: '', page: 1 }); resetToDefault(); }}>Reset view</button>;
    const props = {
        data, fields, actions, view, defaultLayouts,
        config: { perPageSizes: [10, 20, 25, 50, 100] },
        getItemId: (item) => String(item.id),
        onChangeView: (next) => updateView({ ...next, perPage: Math.min(100, next.perPage || 25) }),
        paginationInfo: { totalItems: pagination.total, totalPages: pagination.totalPages },
    };
    if (!custom) return <DataViews {...props} header={controls} />;
    return <DataViews {...props}>
        <div className="wm-db-custom-controls">
            <DataViews.Search /><DataViews.FiltersToggle /><DataViews.ViewConfig />{controls}
        </div>
        <DataViews.FiltersToggled />
        <WorkspaceElement create={() => callbacks.layout((view.fields || []).map((id) =>
            db.fields.find((field) => propertyId(field.id) === id)).filter(Boolean))} />
    </DataViews>;
}

export function mountView(container, props) {
    const root = createRoot(container);
    root.render(<Records {...props} />);
    return {
        render: (next) => root.render(<Records {...next} />),
        destroy: () => root.unmount(),
    };
}

// A date-only property must never be round-tripped through the user's timezone.
function DateOnly({ field, data, onChange }) {
    return <label className="wm-db-field-group">{field.label}
        <input type="date" className="wm-db-input" value={data[field.id] || ''}
            onChange={(event) => onChange({ [field.id]: event.target.value })} />
    </label>;
}

function Choice({ field, data, onChange }) {
    return <label className="wm-db-field-group">{field.label}
        <select className="wm-db-select" value={data[field.id] ?? ''}
            onChange={(event) => onChange({ [field.id]: event.target.value })}>
            <option value="">Unassigned</option>
            {field.elements.map(({ value, label }) => <option key={value} value={value}>{label}</option>)}
        </select>
    </label>;
}

function Multiple({ field, data, onChange }) {
    return <label className="wm-db-field-group">{field.label}
        <select multiple className="wm-db-select" value={(data[field.id] || []).map(String)}
            onChange={(event) => onChange({ [field.id]: Array.from(event.target.selectedOptions, (o) => o.value) })}>
            {(field.elements || []).map(({ value, label }) => <option key={value} value={value}>{label}</option>)}
        </select>
    </label>;
}

function Relation({ property, loadOptions, ...props }) {
    const [options, setOptions] = useState(null);
    useEffect(() => {
        let cancelled = false;
        loadOptions(property.targetDb).then(({ options }) => {
            if (!cancelled) setOptions(options.map(({ id, title }) => ({ label: title, value: id })));
        }).catch(() => { if (!cancelled) setOptions(false); });
        return () => { cancelled = true; };
    }, [property.targetDb]);
    if (!options) return <span>{property.name} {options === null ? '…' : 'unavailable'}</span>;
    return <Multiple {...props} field={{ ...props.field, elements: options }} />;
}

function RecordForm({ schema, record, people, loadOptions, changed }) {
    const [data, setData] = useState(() => asItem(record, schema));
    const fields = useMemo(() => schema.map((property) => {
        const field = describeProperty(property, people);
        if (['person', 'status'].includes(property.type)) field.Edit = Choice;
        if (property.type === 'date') field.Edit = DateOnly;
        if (property.type === 'tags') field.Edit = Multiple;
        if (property.type === 'relation') field.Edit = (props) =>
            <Relation {...props} property={property} loadOptions={loadOptions} />;
        return field;
    }), [schema, people, loadOptions]);
    return <DataForm fields={fields} data={data} form={{ fields: fields.map(({ id }) => id) }}
        onChange={(patch) => {
            setData((previous) => ({ ...previous, ...patch }));
            changed(changedProperties(patch, schema));
        }} />;
}

export function mountForm(container, props) {
    const root = createRoot(container);
    let version = 0;
    const render = (record) => root.render(<RecordForm key={++version} {...props} record={record} />);
    render(props.record);
    return { render, destroy: () => root.unmount() };
}
