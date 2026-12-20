import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import {
    Button,
    Card,
    CardBody,
    Flex,
    MenuItem,
    Modal,
    NavigableMenu,
    PanelBody,
    RadioControl,
    SearchControl,
    SelectControl,
    TextControl,
    TextareaControl,
} from '@wordpress/components';
import {
    buildHelpTopics,
    canSaveCapture,
    filterCommands,
    inboxTarget,
    isEditableTarget,
    normalizeSearchFilters,
    noteGuidance,
    searchResultNavigation,
    sharedPageGuidance,
    shortcut,
    taskGuidance,
} from './commands.mjs';

function openSearchResult(app, item) {
    const target = searchResultNavigation(item);
    if (!target) return;
    if (target.options) app.go(target.view, target.id, target.options);
    else app.go(target.view, target.id);
}
import { FormDialog, Loading, post, query, useRequest, useResource, useWorkspace } from './ui.jsx';
import { adminCapabilities } from './workspace-admin.mjs';
import { NotificationSettings } from './notifications.jsx';

const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
const freshDraft = () => ({
    title: '',
    text: '',
    kind: 'note',
    databaseId: 0,
    dueDate: '',
    clientRequestId: globalThis.crypto?.randomUUID?.() || Date.now() + '-' + Math.random(),
});

// Let WordPress own the global shortcut, result navigation and suggestions.
// Only scoped, permission-checked results are added to its palette.
export function CoreCommands() {
    const { app, open } = useWorkspace();
    const commands = useMemo(
        () =>
            [
                ['home', 'Home'],
                ['inbox', 'Inbox'],
                ['notification-settings', 'Notification settings'],
                ['databases', 'Databases'],
                ['search', 'Search workspace with filters'],
                ['sessions', 'Devices & sessions'],
                ['help', 'Workspace help'],
                ...(adminCapabilities(app.config).canAccess ? [['admin', 'Workspace administration']] : []),
                ...(app.config.canCreatePost ? [['new-post', 'New post']] : []),
                ...(app.config.canCreate
                    ? [
                          ['new', 'New page'],
                          ['capture', 'Quick capture'],
                      ]
                    : []),
            ].map(([name, label]) => ({
                name: 'wp-mem/' + name,
                label: 'wp-mem · ' + label,
                callback({ close }) {
                    close();
                    if (['search', 'help', 'capture', 'sessions', 'notification-settings'].includes(name)) open(name);
                    else app.go(name);
                },
            })),
        [app, open]
    );
    window.wp.commands.useCommands(commands);
    window.wp.commands.useCommandLoader({
        name: 'wp-mem/search',
        hook({ search }) {
            const term = search?.trim();
            const request = useRequest(app, term && query('/search', { q: term }), 0, 180);
            return useMemo(
                () => ({
                    isLoading: !!term && request.pending,
                    commands: (request.data?.results || []).map((result) => ({
                        name: 'wp-mem/' + result.id,
                        label: result.title + ' · ' + result.type,
                        keywords: [term],
                        category: 'view',
                        callback({ close }) {
                            close();
                            openSearchResult(app, result);
                        },
                    })),
                }),
                [term, request.pending, request.data]
            );
        },
    });
    return null;
}

export function Commands() {
    const { app, dialog, open } = useWorkspace();
    const [draft, setDraft] = useState(freshDraft);
    useEffect(() => {
        const handle = (event) => {
            if (
                event.defaultPrevented ||
                isEditableTarget(event.target) ||
                document.querySelector('[role="dialog"]')
            )
                return;
            const action = shortcut(event);
            if (action === 'search' && window.wp?.commands?.useCommands) return;
            if (!action || (action === 'capture' && !app.config.canCreate)) return;
            event.preventDefault();
            if (action === 'inbox') app.go(action);
            else open(action);
        };
        document.addEventListener('keydown', handle);
        return () => document.removeEventListener('keydown', handle);
    }, [app, open]);
    if (dialog === 'help') return <Help />;
    if (dialog === 'search') return <Search />;
    if (dialog === 'notification-settings') return <NotificationSettings />;
    if (dialog !== 'capture') return null;
    return <Capture draft={draft} setDraft={setDraft} />;
}

function Capture({ draft, setDraft }) {
    const { app, close } = useWorkspace();
    const destinations = useResource('/capture/destinations');
    const change = (field) => (value) => setDraft((prev) => ({ ...prev, [field]: value }));
    const task = draft.kind === 'task';
    const save = async () => {
        const result = await post(app, '/capture', {
            ...draft,
            databaseId: task ? Number(draft.databaseId) : 0,
            dueDate: task ? draft.dueDate : '',
        });
        setDraft(freshDraft());
        close();
        app.emit('pages-changed');
        app.notice('Saved “' + result.title + '”.', 'success', [
            { label: 'Open', onClick: () => app.go('read', result.id) },
            ...(result.databaseId
                ? [{ label: 'View database', onClick: () => app.go('database', result.databaseId) }]
                : []),
        ]);
    };
    return (
        <FormDialog
            title="Quick capture"
            size="medium"
            close={close}
            submit="Save"
            save={save}
            disabled={!canSaveCapture(draft, destinations.data)}
        >
            <RadioControl
                label="Type"
                selected={draft.kind}
                onChange={change('kind')}
                options={[
                    { label: 'Note', value: 'note' },
                    { label: 'Task', value: 'task' },
                ]}
            />
            <CaptureDestination draft={draft} change={change} destinations={destinations} />
            <TextControl {...sizes} label="Title" value={draft.title} onChange={change('title')} />
            <TextareaControl __nextHasNoMarginBottom label="Details" value={draft.text} onChange={change('text')} />
        </FormDialog>
    );
}

function CaptureDestination({ draft, change, destinations }) {
    const { data } = destinations;
    if (data?.canCreate === false) return <p role="status">Quick capture requires page creation permissions.</p>;
    if (draft.kind === 'note') return <p role="status">{noteGuidance}</p>;
    if (!data) return <Loading resource={destinations} />;
    if (!data.databases.length) {
        return <p role="status">{taskGuidance} Switch to Note to save a draft instead.</p>;
    }
    return (
        <>
            <SelectControl
                {...sizes}
                label="Database"
                required
                value={draft.databaseId || ''}
                onChange={change('databaseId')}
                options={[
                    { label: 'Choose a database', value: '' },
                    ...data.databases.map((db) => ({ label: db.title, value: db.id })),
                ]}
            />
            <TextControl
                {...sizes}
                label="Due date (optional)"
                type="date"
                value={draft.dueDate}
                onChange={change('dueDate')}
            />
        </>
    );
}

function Search() {
    const { app, close, open, workspaceEmpty } = useWorkspace();
    const [q, search] = useState('');
    const [filters, set] = useState({});
    const change = (key) => (value) => set((previous) => ({ ...previous, [key]: value }));
    const params = normalizeSearchFilters({ q, ...filters });
    const path = query('/search', {
        ...params,
        type: params.type === 'all' ? '' : params.type,
        author: params.author || '',
    });
    const results = useResource(path, 0, 200);
    const list = useRef();
    const [authors, setAuthors] = useState([]);
    useEffect(() => {
        if (results.data?.authors && !params.author) setAuthors(results.data.authors);
    }, [results.data, params.author]);
    const commands = filterCommands(
        [
            { id: 'home', title: 'Home' },
            { id: 'inbox', title: 'Inbox' },
            {
                id: 'notification-settings',
                title: 'Notification settings',
                keywords: ['notifications', 'email', 'inbox', 'mentions', 'replies', 'alerts', 'preferences'],
            },
            { id: 'databases', title: 'Databases' },
            { id: 'help', title: 'Help' },
            ...(app.config.canCreatePost ? [{ id: 'new-post', title: 'New post' }] : []),
            ...(app.config.canCreate
                ? [
                      { id: 'new', title: 'New page' },
                      { id: 'capture', title: 'Quick capture' },
                  ]
                : []),
        ],
        q
    );
    const run = (name) => (['capture', 'help', 'notification-settings'].includes(name) ? open(name) : app.go(name));
    return (
        <Modal title="Search workspace" focusOnMount="firstContentElement" onRequestClose={close} size="medium">
            <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                <div
                    onKeyDown={(event) => {
                        if (event.isComposing || event.target.tagName !== 'INPUT') return;
                        const buttons = list.current.querySelectorAll('button');
                        if (!buttons.length) return;
                        if (event.key === 'Enter') buttons[0].click();
                        else if (event.key === 'ArrowDown') buttons[0].focus();
                        else if (event.key === 'ArrowUp') buttons[buttons.length - 1].focus();
                        else return;
                        event.preventDefault();
                    }}
                >
                    <SearchControl {...sizes} label="Search" value={q} onChange={search} />
                </div>
                <PanelBody title="Filters" initialOpen={false}>
                    <Flex wrap>
                        <SelectControl
                            {...sizes}
                            label="Content"
                            value={params.type}
                            onChange={change('type')}
                            options={['all', 'page', 'post', 'comment', 'record'].map((value) => ({
                                value,
                                label: value[0].toUpperCase() + value.slice(1),
                            }))}
                        />
                        <SelectControl
                            {...sizes}
                            label="Author"
                            value={params.author}
                            onChange={change('author')}
                            options={[
                                { value: 0, label: 'All authors' },
                                ...authors.map((a) => ({ value: a.id, label: a.name })),
                            ]}
                        />
                        {['from', 'to'].map((key) => (
                            <TextControl
                                key={key}
                                {...sizes}
                                type="date"
                                label={key === 'from' ? 'From' : 'To'}
                                value={params[key]}
                                onChange={change(key)}
                            />
                        ))}
                        <Button variant="tertiary" onClick={() => set({})}>
                            Clear filters
                        </Button>
                    </Flex>
                </PanelBody>
                <div ref={list}>
                    <NavigableMenu orientation="vertical" aria-label="Results and actions">
                        {!results.data && <Loading resource={results} />}
                        {results.data?.results.map((item) => (
                            <MenuItem
                                key={item.type + '-' + item.id}
                                info={item.snippet}
                                onClick={() => openSearchResult(app, item)}
                            >
                                {item.title}
                            </MenuItem>
                        ))}
                        {results.data?.results.length === 0 && (
                            <p role="status">No matching results. {workspaceEmpty && sharedPageGuidance}</p>
                        )}
                        {commands.map((command) => (
                            <MenuItem key={command.id} onClick={() => run(command.id)}>
                                {command.title}
                            </MenuItem>
                        ))}
                    </NavigableMenu>
                </div>
            </Flex>
        </Modal>
    );
}

function Help() {
    const { app, close } = useWorkspace();
    const [q, set] = useState('');
    const topics = buildHelpTopics({ ...app.config, isMac: /Mac/.test(navigator.platform) });
    return (
        <Modal title="Workspace help" onRequestClose={close} size="medium">
            <SearchControl {...sizes} value={q} onChange={set} label="Filter help" />
            {filterCommands(topics, q).map((topic) => (
                <PanelBody key={topic.id} title={topic.title} initialOpen={Boolean(q)}>
                    <p>{topic.summary}</p>
                    {topic.steps && (
                        <ol>
                            {topic.steps.map((step) => (
                                <li key={step}>{step}</li>
                            ))}
                        </ol>
                    )}
                    {topic.shortcuts?.map(({ keys, label }) => (
                        <p key={keys}>
                            <kbd>{keys}</kbd> {label}
                        </p>
                    ))}
                </PanelBody>
            ))}
        </Modal>
    );
}

export function Inbox() {
    const { app, inbox, open } = useWorkspace();
    useEffect(() => {
        inbox.retry();
    }, []);
    if (!inbox.data) return <Loading resource={inbox} />;
    const mark = async (data) => {
        try {
            const response = await post(app, '/inbox/read', data);
            inbox.update(() => response);
        } catch (e) {
            app.notice(e.message, 'error');
        }
    };
    return (
        <Flex
            className="wm-screen"
            direction="column"
            expanded={false}
            justify="flex-start"
            gap={3}
            align="stretch"
        >
            <Flex wrap>
                <h1>Inbox</h1>
                <Flex gap={2} justify="flex-end" expanded={false} wrap>
                    <Button variant="secondary" onClick={() => open('notification-settings')}>
                        Notification settings
                    </Button>
                    <Button
                        disabled={!inbox.data.unread}
                        variant="secondary"
                        onClick={() => mark({ all: true, read: true })}
                    >
                        Mark all read
                    </Button>
                </Flex>
            </Flex>
            {!inbox.data.items.length && <p>No updates yet.</p>}
            {inbox.data.items.map((item) => (
                <Card key={item.id}>
                    <CardBody>
                        <Flex wrap>
                            <Button
                                variant="link"
                                onClick={() => {
                                    if (!item.read) mark({ id: item.id, read: true });
                                    const target = inboxTarget(item);
                                    app.go('read', item.pageId, target || undefined);
                                }}
                            >
                                {item.title}
                            </Button>
                            <Button variant="tertiary" onClick={() => mark({ id: item.id, read: !item.read })}>
                                {item.read ? 'Mark unread' : 'Mark read'}
                            </Button>
                        </Flex>
                        <p>{item.message}</p>
                        {item.created && (
                            <time dateTime={item.created}>{new Date(item.created).toLocaleString()}</time>
                        )}
                    </CardBody>
                </Card>
            ))}
        </Flex>
    );
}
