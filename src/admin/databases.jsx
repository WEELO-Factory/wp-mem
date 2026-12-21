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
    PanelBody,
    SearchControl,
    SelectControl,
    TextControl,
    TextareaControl,
} from '@wordpress/components';
import { chevronLeft, chevronRight, database, moreVertical, plus, trash } from '@wordpress/icons';
import { databaseAccessGuidance } from './commands.mjs';
import {
    buildCalendarMonth,
    buildQueryString,
    chooseLayout,
    FIELD_TYPES,
    getOperatorsForType,
    groupRecordsForBoard,
    OPERATOR_LABELS,
} from './databases.mjs';
import { validateRecordValues } from '../../scripts/dataviews/fields.mjs';
import { ValidatedTagsField } from './tags-field.jsx';
import { FormDialog, Loading, post, useEvent, useResource, useSubmit, useWorkspace } from './ui.jsx';

const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
const layouts = { table: 'Table', list: 'List', grid: 'Gallery', board: 'Board', calendar: 'Calendar' };
const options = (rows) => rows.map((item) => ({ label: item.name || item.title, value: item.id }));
const choices = (values) => values.map((value) => ({ label: value, value }));
const emptyOption = { label: 'None', value: '' };
const endpoint = (db) => '/databases/' + db.id;
const monthOf = (date) => date.getFullYear() + '-' + String(date.getMonth() + 1).padStart(2, '0');

function valueLabel(record, field, people) {
    const value = record.fields[field.id];
    if (field.type === 'relation')
        return (record.resolvedRelations?.[field.id] || []).map((r) => r.title).join(', ');
    if (field.type === 'person') return people.find((person) => person.id === Number(value))?.name;
    if (Array.isArray(value)) return value.join(', ');
    if (typeof value === 'boolean') return value ? 'Yes' : 'No';
    return value == null ? '' : String(value);
}

function PropertyInput({ field, people, value, onChange, multiline = true }) {
    const relation = useResource(
        field.type === 'relation' ? '/databases/' + field.targetDb + '/relation-options' : null
    );
    const props = { label: field.name, value: value ?? '', onChange };
    if (field.type === 'boolean')
        return <CheckboxControl label={field.name} __nextHasNoMarginBottom checked={!!value} onChange={onChange} />;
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
                set({ ...values, [field.id]: value });
                changed({ [field.id]: value });
            }}
        />
    ));
}

async function savePatch(app, db, record, changes) {
    await app.api(endpoint(db) + '/records/' + record.id, {
        method: 'PATCH',
        data: { ...changes, revision: record.revision },
    });
    app.emit('pages-changed');
}

function EditProperty({ db, field, record, people, onClose }) {
    const { app } = useWorkspace();
    const { busy, run, error } = useSubmit();
    const [patch, change] = useState(null);
    const schema = useMemo(() => [field], [field]);
    const mergedFields = patch ? { ...record.fields, ...patch } : record.fields;
    const { valid } = validateRecordValues(schema, mergedFields);
    return (
        <Flex
            direction="column"
            expanded={false}
            justify="flex-start"
            gap={3}
            align="stretch"
            className="wm-property"
        >
            <Properties {...{ db, schema, people, record }} changed={change} />
            {error && (
                <Notice status="error" isDismissible={false}>
                    {error}
                </Notice>
            )}
            <Flex justify="flex-end">
                <Button variant="tertiary" onMouseDown={(event) => event.preventDefault()} onClick={onClose}>
                    Cancel
                </Button>
                <Button
                    variant="primary"
                    isBusy={busy}
                    disabled={busy || !patch || !valid}
                    onClick={() => {
                        if (!valid) return;
                        run(async () => {
                            await savePatch(app, db, record, { fields: patch });
                            onClose();
                        });
                    }}
                >
                    Save
                </Button>
            </Flex>
        </Flex>
    );
}

function Cell({ db, field, record, people, editable }) {
    const label = valueLabel(record, field, people) || '—';
    if (!editable || !record.canEdit) return label;
    return (
        <Dropdown
            renderToggle={({ isOpen, onToggle }) => (
                <Button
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
    const { app, revision, open } = useWorkspace();
    const context = useResource('/records/' + page.id + '/context', revision);
    if (!context.data?.isRecord) return null;
    const { database: db, people, record } = context.data;
    return (
        <Card>
            <CardHeader>
                <Button icon={database} variant="link" onClick={() => app.go('database', db.id)}>
                    {db.title}
                </Button>
                {record.canEdit && (
                    <Button variant="secondary" onClick={() => open({ type: 'record', db, people, record })}>
                        Edit properties
                    </Button>
                )}
            </CardHeader>
            <CardBody>
                {db.fields.map((field) => (
                    <Flex key={field.id}>
                        <span>{field.name}</span>
                        <Cell {...{ db, record, people, field }} editable />
                    </Flex>
                ))}
                <p>
                    Created by {record.creator?.name} · Last edited by {record.lastEditor?.name}
                </p>
            </CardBody>
        </Card>
    );
}

export function Directory() {
    const { app, collections, open } = useWorkspace();
    if (!collections.data) return <Loading resource={collections} />;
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
            <Flex>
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

export function EmbeddedDatabases({ elements }) {
    return elements.map((target, i) =>
        Number(target.dataset.dbId) > 0
            ? createPortal(
                  <Database embedded id={Number(target.dataset.dbId)} initialView={target.dataset.viewId} />,
                  target,
                  String(i)
              )
            : null
    );
}

export function Database({ embedded = false, id, initialView = '' }) {
    const { app, route } = useWorkspace();
    const [embeddedView, setEmbeddedView] = useState(initialView);
    const dbId = id || route.id;
    const view = embedded ? embeddedView : route.savedView || '';
    const selectView = useCallback(
        (nextView, options) => {
            if (embedded) setEmbeddedView(nextView);
            else app.go('database', dbId, nextView, options);
        },
        [app, dbId, embedded]
    );
    return <RecordsPane key={dbId + ':' + view} {...{ embedded, view, setView: selectView }} id={dbId} />;
}

function RecordsPane({ id, view, embedded, setView }) {
    const { app, open, revision, setHeader } = useWorkspace();
    const [month, setMonth] = useState(() => new Date());
    const [params, set] = useState({ page: 1, filters: [], search: '', presetId: '' });
    const [extra, setExtra] = useState([]);
    const query = { ...params, viewId: view, month: monthOf(month), filters: [...extra, ...params.filters] };
    const resource = useResource('/databases/' + id + buildQueryString(query), revision, 120, true);
    const result = resource.data;
    const db = result?.database;
    const saved = result?.activeView;
    // A user can open New record before the refresh finishes. Apply the server's
    // template list immediately to every visible instance of this database.
    useEvent('templates-changed', ({ dbId, templates }) => {
        if (db?.id !== dbId) return;
        resource.update((current) => ({ ...current, database: { ...current.database, templates } }));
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
        if (embedded || !view || !saved || saved.id === view) return;
        app.notice('That saved view is unavailable. Showing the default view.');
        setView('', { replace: true });
    }, [app, embedded, saved, setView, view]);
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
    const { people, records, pagination } = result;
    const layout = chooseLayout({ layout: saved.layout, types: db.fields.map((f) => f.type) });
    const canModify =
        saved.visibility === 'private' ? Number(saved.ownerId) === Number(app.config.userId) : db.canEdit;
    const edit = (type, options = {}) =>
        open({ type, db, people, saved, params, extra, setExtra, set, setView, embedded, ...options });
    const changed = (patch) => set((previous) => ({ ...previous, page: 1, lanePages: {}, ...patch }));
    const callbacks = {
        query(next) {
            const sort = params.sort || saved.sort || [];
            if (JSON.stringify(sort.slice(0, 1)) === JSON.stringify(next.sort)) {
                if (
                    next.search === params.search &&
                    next.page === params.page &&
                    next.perPage === pagination.perPage &&
                    JSON.stringify(next.filters) === JSON.stringify(params.filters)
                )
                    return;
                delete next.sort;
            }
            changed(next);
        },
        open: (record) => app.go('read', record.id),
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
                }}
            />
        ),
    };
    const Records = window.wpMemDataViews?.Records;
    const fields = db.fields.filter((field) => !saved.visibleFields || saved.visibleFields.includes(field.id));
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
        ...(canModify && db.views.length > 1 ? [{ title: 'Delete view', onClick: () => edit('remove-view') }] : []),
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
            gap={4}
        >
            <Flex wrap>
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
            {db.description && !embedded && <p>{db.description}</p>}
            <Flex justify="flex-start" wrap>
                <SelectControl
                    {...sizes}
                    label="Saved view"
                    value={saved.id}
                    onChange={(nextView) => setView(nextView)}
                    options={options(db.views)}
                />
                {db.presets?.length > 0 && (
                    <SelectControl
                        {...sizes}
                        label="Quick filter"
                        value={params.presetId}
                        onChange={(presetId) => changed({ presetId })}
                        options={[emptyOption, ...options(db.presets)]}
                    />
                )}
                <Button variant="tertiary" onClick={() => edit('filters')}>
                    Advanced filters{extra.length ? ' (' + extra.length + ')' : ''}
                </Button>
            </Flex>
            <div aria-busy={resource.pending}>
                {Records ? (
                    <Records
                        {...{ db, saved, layout, people, records, pagination, callbacks, search: params.search }}
                        scope={[app.config.siteId, db.id, db.schemaVersion, saved.id, layout].join('-')}
                    />
                ) : (
                    <>
                        <SearchControl
                            {...sizes}
                            label="Search records"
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
            {pager}
        </>
    );
}

function Pager({ info, change }) {
    if (!info || info.totalPages < 2) return null;
    return (
        <Flex>
            <Button
                icon={chevronLeft}
                label="Previous page"
                disabled={info.page <= 1}
                onClick={() => change(info.page - 1)}
            />
            <span>
                {info.page} / {info.totalPages}
            </span>
            <Button
                icon={chevronRight}
                label="Next page"
                disabled={info.page >= info.totalPages}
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
}) {
    const { app } = useWorkspace();
    const drag = useRef(null);
    const board = layout === 'board';
    const available = db.fields.filter((f) => f.type === (board ? 'status' : 'date'));
    const field = available.find((f) => f.id === (board ? saved.statusField : saved.dateField)) || available[0];
    const move = (record, value) => {
        if (!record?.canEdit || record.fields[field.id] === value) return;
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
    const link = (record) => (
        <Button variant="link" onClick={() => app.go('read', record.id)}>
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
    if (board)
        return (
            <div className="wm-board">
                {groupRecordsForBoard(records, field).map((lane) => {
                    const info = pagination.lanes?.find((item) => item.key === lane.key);
                    return (
                        <section key={lane.key} {...(!lane.isUnassigned && zone(lane.key))} aria-label={lane.label}>
                            <Flex>
                                <h2>
                                    {lane.label} ({info?.total ?? lane.records.length})
                                </h2>
                                {!lane.isUnassigned && add(lane.key)}
                            </Flex>
                            <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                                {lane.records.map((record) => (
                                    <Card key={record.id} {...draggable(record)}>
                                        <CardBody>
                                            {link(record)}
                                            {fields
                                                .filter((f) => f.id !== field.id)
                                                .map((f) => {
                                                    const label = valueLabel(record, f, people);
                                                    return (
                                                        label && (
                                                            <p key={f.id}>
                                                                {f.name} · {label}
                                                            </p>
                                                        )
                                                    );
                                                })}
                                            {record.canEdit && (
                                                <SelectControl
                                                    {...sizes}
                                                    label={'Move ' + record.title}
                                                    hideLabelFromVision
                                                    options={[emptyOption, ...choices(field.options)]}
                                                    value={lane.key}
                                                    onChange={(value) => move(record, value)}
                                                />
                                            )}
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

    const year = month.getFullYear(),
        index = month.getMonth();
    const matrix = buildCalendarMonth(records, field.id, year, index);
    const jump = (next) => {
        setMonth(next);
        changed({});
    };
    return (
        <>
            <Flex wrap>
                <Flex justify="flex-start">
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
                    <div key={day.iso} {...zone(day.iso)}>
                        <Flex>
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
                            <div key={record.id} {...draggable(record)}>
                                {link(record)}
                                {record.canEdit && (
                                    <Button size="small" onClick={() => edit('record', { record })}>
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
                    <Flex key={record.id} {...draggable(record)}>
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
    if (type === 'remove-view')
        return (
            <FormDialog
                title="Delete view?"
                destructive
                close={close}
                submit="Delete"
                save={async () => {
                    await app.api(endpoint(db) + '/views/' + saved.id, { method: 'DELETE' });
                    const next = dialog.embedded ? db.views.find((view) => view.id !== saved.id)?.id || '' : '';
                    setView(next, { replace: true });
                    app.emit('pages-changed');
                    close();
                }}
            >
                Remove “{saved.name}” from {db.title}? Records will be kept.
            </FormDialog>
        );
    return <ViewDialog {...dialog} />;
}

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

function DatabaseForm({ db }) {
    const { app, close, collections } = useWorkspace();
    const [title, name] = useState(db?.title || '');
    const [description, describe] = useState(db?.description || '');
    const [layout, setLayout] = useState('table');
    const [visibility, setVisibility] = useState(app.config.canPublishPages ? 'workspace' : 'private');
    const [fields, setFields] = useState(db?.fields || []);
    const [pending, setPending] = useState({ type: 'text', options: [] });
    const merge = (key) => (value) => setPending((previous) => ({ ...previous, [key]: value }));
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
                        <Flex key={field.id}>
                            <span>
                                {field.name} · {field.type} {field.options?.join(', ')}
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
                                onChange={merge('targetDb')}
                                options={[emptyOption, ...options(collections.data?.databases || [])]}
                            />
                            <TextControl
                                {...sizes}
                                label="Reciprocal field name (optional)"
                                value={pending.reciprocalName || ''}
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
                            setFields([...fields, { ...pending, id }]);
                            setPending({ type: 'text', options: [] });
                        }}
                    >
                        Add property
                    </Button>
                </>
            )}
        </FormDialog>
    );
}

function RecordDialog({ type, db, people, record, preset = {} }) {
    const { app, close } = useWorkspace();
    const template = type === 'templates';
    const [templates, setTemplates] = useState(db.templates);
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
    const mergedFields = { ...(record?.fields || selected?.fields), ...preset, ...fields };
    const { valid } = validateRecordValues(db.fields, mergedFields);
    const syncTemplates = ({ templates }) => {
        setTemplates(templates);
        app.emit('templates-changed', { dbId: db.id, templates });
    };
    const save = async () => {
        if (!valid) return;
        if (template) {
            syncTemplates(
                await post(app, endpoint(db) + '/templates', { name: title, fields, description, content })
            );
        } else if (record) {
            await savePatch(app, db, record, { title, fields });
            if (app.route.view === 'read' && app.route.id === record.id) app.emit('document-changed');
        } else {
            const result = await post(app, endpoint(db) + '/records', { title, fields, templateId, visibility });
            if (edit) app.go('edit', result.record.id);
        }
        if (!record) app.emit('pages-changed');
        close();
    };
    return (
        <FormDialog
            title={template ? 'Templates' : record ? 'Edit properties' : 'New record'}
            submit={template ? 'Save template' : record ? 'Save' : 'Create'}
            disabled={!title.trim() || !valid}
            close={close}
            save={save}
        >
            {template &&
                templates.map((t) => (
                    <Flex key={t.id}>
                        <span>{t.name}</span>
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
                                    app.emit('pages-changed');
                                } catch (e) {
                                    app.notice(e.message, 'error');
                                }
                            }}
                        />
                    </Flex>
                ))}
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
                key={templateId}
                db={db}
                people={people}
                record={record || { fields: { ...selected?.fields, ...preset } }}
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
        </FormDialog>
    );
}

function Rules({ db, people, rules, onChange }) {
    const replace = (i, next) => onChange(rules.map((old, index) => (i === index ? next : old)));
    const ruleFor = (field) => ({ field: field.id, op: getOperatorsForType(field.type)[0], value: '' });
    return (
        <>
            {rules.map((rule, i) => {
                const field = db.fields.find((f) => f.id === rule.field);
                if (!field) return null;
                const noValue = ['is_me', 'is_not_me', 'is_empty', 'is_not_empty'].includes(rule.op);
                const multiple = rule.op === 'in';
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
                            onChange={(op) => replace(i, { ...rule, op, value: op === 'in' ? [] : '' })}
                        />
                        {!noValue && (
                            <PropertyInput
                                multiline={false}
                                field={{
                                    ...field,
                                    type: multiple
                                        ? 'tags'
                                        : field.type === 'tags'
                                          ? 'status'
                                          : field.type === 'relation'
                                            ? 'number'
                                            : field.type,
                                }}
                                people={people}
                                value={rule.value}
                                onChange={(value) => replace(i, { ...rule, value })}
                            />
                        )}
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
    const [rules, change] = useState(extra);
    const [name, rename] = useState('');
    const save = async () => {
        if (name.trim()) {
            await post(app, endpoint(db) + '/presets', { name, filters: rules });
            app.emit('pages-changed');
        }
        setExtra(rules);
        set((previous) => ({ ...previous, page: 1, lanePages: {} }));
        close();
    };
    return (
        <FormDialog title="Advanced filters" close={close} submit="Apply" save={save}>
            <Rules {...{ db, people, rules }} onChange={change} />
            {db.canEdit && rules.length > 0 && (
                <TextControl {...sizes} label="Save as a quick filter (optional)" value={name} onChange={rename} />
            )}
        </FormDialog>
    );
}

function ViewDialog({ db, type, saved, people, setView }) {
    const { app, close } = useWorkspace();
    const creating = type === 'add-view';
    const [values, set] = useState(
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
            : saved
    );
    const change = (key) => (value) => set((previous) => ({ ...previous, [key]: value }));
    const save = async () => {
        const path = endpoint(db) + '/views';
        const { id: _viewId, effectiveLayout: _effectiveLayout, link: _link, ...payload } = values;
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
    const sort = values.sort?.[0];
    return (
        <FormDialog title={creating ? 'New view' : 'Edit view'} submit="Save view" save={save} close={close}>
            <TextControl {...sizes} label="View name" required value={values.name} onChange={change('name')} />
            <Layout db={db} value={values.layout} onChange={change('layout')} />
            <SelectControl
                {...sizes}
                label="Visibility"
                value={values.visibility}
                onChange={change('visibility')}
                disabled={!db.canEdit}
                options={[
                    { value: 'shared', label: 'Shared' },
                    { value: 'private', label: 'Private' },
                ]}
            />
            {(board || calendar) && (
                <SelectControl
                    {...sizes}
                    label={board ? 'Status field' : 'Date field'}
                    value={values[layoutField] || ''}
                    onChange={change(layoutField)}
                    options={[
                        { label: 'Automatic', value: '' },
                        ...options(db.fields.filter((f) => f.type === (board ? 'status' : 'date'))),
                    ]}
                />
            )}
            <PanelBody title="Sort and group" initialOpen={false}>
                <SelectControl
                    {...sizes}
                    label="Sort by"
                    value={sort?.field || ''}
                    onChange={(field) =>
                        change('sort')(field ? [{ field, direction: sort?.direction || 'asc' }] : [])
                    }
                    options={[emptyOption, { value: 'title', label: 'Title' }, ...options(db.fields)]}
                />
                {sort && (
                    <SelectControl
                        {...sizes}
                        label="Direction"
                        value={sort.direction}
                        onChange={(direction) => change('sort')([{ ...sort, direction }])}
                        options={[
                            { value: 'asc', label: 'Ascending' },
                            { value: 'desc', label: 'Descending' },
                        ]}
                    />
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
