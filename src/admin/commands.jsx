import { useEffect, useLayoutEffect, useMemo, useReducer, useRef, useState } from '@wordpress/element';
import {
    Button,
    Card,
    CardBody,
    CardHeader,
    DropdownMenu,
    Flex,
    FlexItem,
    MenuItem,
    Modal,
    NavigableMenu,
    Notice,
    PanelBody,
    RadioControl,
    SearchControl,
    SelectControl,
    Spinner,
    TextControl,
    TextareaControl,
    __experimentalTruncate as Truncate,
} from '@wordpress/components';
import { chevronDown, closeSmall } from '@wordpress/icons';
import { databaseAction } from './frame.mjs';
import { recentPageControls } from './tree.mjs';
import {
    activeSearchFilters,
    applyPendingTaskDraft,
    buildCaptureDraftPayload,
    buildHelpPageContext,
    buildHelpTopics,
    canCreateCaptureDatabase,
    canRequestCaptureAccess,
    buildSearchRecovery,
    canSaveCapture,
    captureMatchQuery,
    captureSubmitLabel,
    commandPaletteResultLabel,
    createWorkspaceSearchState,
    filterCommands,
    hasTaskDraftContent,
    databaseAccessGuidance,
    inboxNavigation,
    filterHelpTopics,
    followUpPaginationState,
    formatFollowUpMeta,
    inboxFollowUpTarget,
    isEditableTarget,
    noteGuidance,
    reduceWorkspaceSearch,
    searchResultNavigation,
    searchResultRowParts,
    searchStatusMessage,
    shortcut,
    taskGuidance,
    workspaceSearchTypes,
} from './commands.mjs';
import { usePageAccess } from './sharing.jsx';

import { FormDialog, Loading, post, query, useRequest, useResource, useWorkspace } from './ui.jsx';
import { adminCapabilities } from './workspace-admin.mjs';
import { NotificationSettings } from './notifications.jsx';
import { wikiCommandItems } from './wiki.mjs';

function openSearchResult(app, item) {
    const target = searchResultNavigation(item);
    if (!target) return;
    if (target.options) app.go(target.view, target.id, target.options);
    else app.go(target.view, target.id);
}

const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
const freshDraft = () => ({
    title: '',
    text: '',
    kind: 'note',
    databaseId: 0,
    ownerId: 0,
    dueDate: '',
    targetId: 0,
    targetTitle: '',
    targetCanEdit: false,
    baseVersion: '',
    clientRequestId: globalThis.crypto?.randomUUID?.() || Date.now() + '-' + Math.random(),
});

let wpMemSearchCommandApp = null;

function useWpMemSearchCommands(/** @type {{ search?: string }} */ { search }) {
    const app = wpMemSearchCommandApp;
    const term = search?.trim();
    const request = useRequest(app, term && query('/search', { q: term }), 0, 180);
    return useMemo(
        () => ({
            isLoading: !!term && request.pending,
            commands: (request.data?.results || []).map((result) => ({
                name: 'wp-mem/' + result.id,
                label: commandPaletteResultLabel(result),
                keywords: [term],
                category: 'view',
                callback({ close }) {
                    close();
                    openSearchResult(app, result);
                },
            })),
        }),
        [app, term, request.pending, request.data]
    );
}

// Let WordPress own the global shortcut, result navigation and suggestions.
// Only scoped, permission-checked results are added to its palette.
export function CoreCommands() {
    const { app, open, tree } = useWorkspace();
    const wikiHomes = tree.data?.wikiHomes;
    const commands = useMemo(
        () => [
            ...[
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
            ...wikiCommandItems(wikiHomes).map((item) => ({
                name: item.name,
                label: item.label,
                callback({ close }) {
                    close();
                    if (item.view === 'read' && item.id > 0) app.go('read', item.id);
                    else app.go('wiki');
                },
            })),
        ],
        [app, open, wikiHomes]
    );
    window.wp.commands.useCommands(commands);
    wpMemSearchCommandApp = app;
    window.wp.commands.useCommandLoader({
        name: 'wp-mem/search',
        hook: useWpMemSearchCommands,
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
    const [matchRefresh, setMatchRefresh] = useState(0);
    const hydratedDraftRef = useRef('');
    const userEditedRef = useRef(false);
    const lastSyncedRef = useRef('');
    const syncTimerRef = useRef(null);
    const syncAbortRef = useRef(null);
    const pendingDraft = destinations.data?.pendingDraft || null;
    const pendingDraftKey = pendingDraft
        ? JSON.stringify([
              pendingDraft.updatedAt || '',
              pendingDraft.title || '',
              pendingDraft.text || '',
              Number(pendingDraft.ownerId) || 0,
              pendingDraft.dueDate || '',
              Number(pendingDraft.databaseId) || 0,
          ])
        : '';

    const cancelDraftSync = () => {
        if (syncTimerRef.current) {
            clearTimeout(syncTimerRef.current);
            syncTimerRef.current = null;
        }
        if (syncAbortRef.current) {
            syncAbortRef.current.abort();
            syncAbortRef.current = null;
        }
    };

    const markDraftSynced = (saved) => {
        if (!saved) {
            hydratedDraftRef.current = '';
            lastSyncedRef.current = '';
            return;
        }
        hydratedDraftRef.current = JSON.stringify([
            saved.updatedAt || '',
            saved.title || '',
            saved.text || '',
            Number(saved.ownerId) || 0,
            saved.dueDate || '',
            Number(saved.databaseId) || 0,
        ]);
        const normalized = buildCaptureDraftPayload(saved);
        lastSyncedRef.current = normalized ? JSON.stringify(normalized) : '';
    };

    const resetDraftState = () => {
        cancelDraftSync();
        userEditedRef.current = false;
        markDraftSynced(null);
    };

    useLayoutEffect(() => {
        if (!pendingDraft || !pendingDraftKey) return;
        if (hydratedDraftRef.current === pendingDraftKey) return;
        if (userEditedRef.current || hasTaskDraftContent(draft)) {
            hydratedDraftRef.current = pendingDraftKey;
            return;
        }
        markDraftSynced(pendingDraft);
        setDraft((prev) => applyPendingTaskDraft(prev, pendingDraft));
    }, [pendingDraftKey]);

    useEffect(() => () => cancelDraftSync(), []);

    useEffect(() => {
        if (!pendingDraft || draft.kind !== 'task' || !userEditedRef.current) return;
        const payload = buildCaptureDraftPayload(draft);
        if (!payload) return;
        const serialized = JSON.stringify(payload);
        if (serialized === lastSyncedRef.current) return;
        cancelDraftSync();
        syncTimerRef.current = setTimeout(() => {
            const controller = new AbortController();
            syncAbortRef.current = controller;
            app.api('/capture/draft', { method: 'POST', data: payload, signal: controller.signal }).then(
                (result) => {
                    if (controller.signal.aborted || !result?.draft) return;
                    markDraftSynced(result.draft);
                    destinations.update((prev) => (prev ? { ...prev, pendingDraft: result.draft } : prev));
                },
                () => {}
            );
        }, 250);
        return () => cancelDraftSync();
    }, [
        app,
        Boolean(pendingDraft),
        draft.kind,
        draft.title,
        draft.text,
        draft.ownerId,
        draft.dueDate,
        draft.databaseId,
    ]);

    const findMatches = useMemo(() => {
        const data = captureMatchQuery(draft);
        return data ? (signal) => app.api('/capture/matches', { method: 'POST', data, signal }) : null;
    }, [app, draft.title, draft.text, draft.kind, draft.databaseId]);
    const matches = useResource(findMatches, matchRefresh, 180, true);
    const change = (field) => (value) => {
        if (field !== 'kind') userEditedRef.current = true;
        setDraft((prev) =>
            field === 'kind'
                ? {
                      ...prev,
                      kind: value,
                      targetId: 0,
                      targetTitle: '',
                      targetCanEdit: false,
                      baseVersion: '',
                  }
                : { ...prev, [field]: value }
        );
    };
    const selectTarget = (match) =>
        setDraft((prev) => ({
            ...prev,
            targetId: match.id,
            targetTitle: match.title,
            targetCanEdit: Boolean(match.canEdit),
            baseVersion: match.baseVersion || '',
        }));
    const clearTarget = () =>
        setDraft((prev) => ({
            ...prev,
            targetId: 0,
            targetTitle: '',
            targetCanEdit: false,
            baseVersion: '',
        }));
    const task = draft.kind === 'task';
    const updating = Number(draft.targetId) > 0;
    const save = async () => {
        cancelDraftSync();
        const payload = {
            kind: draft.kind,
            title: draft.title,
            text: draft.text,
            clientRequestId: draft.clientRequestId,
        };
        if (updating) {
            payload.targetId = Number(draft.targetId);
            if (draft.baseVersion) payload.baseVersion = draft.baseVersion;
            if (task && Number(draft.ownerId) > 0) payload.ownerId = Number(draft.ownerId);
            if (task && draft.dueDate) payload.dueDate = draft.dueDate;
        } else if (task) {
            payload.databaseId = Number(draft.databaseId);
            if (Number(draft.ownerId) > 0) payload.ownerId = Number(draft.ownerId);
            if (draft.dueDate) payload.dueDate = draft.dueDate;
        }
        try {
            const result = await post(app, '/capture', payload);
            resetDraftState();
            setDraft(freshDraft());
            close();
            app.emit('pages-changed');
            if (result.updated && app.route?.view === 'read' && Number(app.route?.id) === Number(result.id)) {
                app.emit('document-changed');
            }
            const verb = result.updated ? 'Updated' : 'Saved';
            app.notice(verb + ' “' + result.title + '”.', 'success', [
                { label: 'Open', onClick: () => app.go('read', result.id) },
                ...(result.databaseId
                    ? [{ label: 'View database', onClick: () => app.go('database', result.databaseId) }]
                    : []),
            ]);
        } catch (error) {
            if (error?.code === 'wp_mem_capture_conflict' || error?.data?.status === 409) {
                setMatchRefresh((n) => n + 1);
            } else if (error?.code === 'wp_mem_destination_forbidden' || error?.data?.status === 403) {
                destinations.retry();
            }
            throw error;
        }
    };
    return (
        <FormDialog
            title="Quick capture"
            size="medium"
            close={close}
            submit={captureSubmitLabel(draft)}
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
            <CaptureDestination
                app={app}
                draft={draft}
                setDraft={setDraft}
                change={change}
                destinations={destinations}
                updating={updating}
                cancelDraftSync={cancelDraftSync}
                markDraftSynced={markDraftSynced}
                resetDraftState={resetDraftState}
            />
            <TextControl {...sizes} label="Title" value={draft.title} onChange={change('title')} />
            <TextareaControl __nextHasNoMarginBottom label="Details" value={draft.text} onChange={change('text')} />
            <CaptureMatches
                app={app}
                draft={draft}
                matches={matches}
                selectTarget={selectTarget}
                clearTarget={clearTarget}
            />
        </FormDialog>
    );
}

function CaptureMatches({ app, draft, matches, selectTarget, clearTarget }) {
    const items = matches.data?.matches || [];
    const targetId = Number(draft.targetId) || 0;
    if (!targetId && !items.length) return null;
    return (
        <Flex direction="column" expanded={false} gap={2} align="stretch" data-wm-capture-matches="">
            {targetId > 0 && (
                <Notice status="info" isDismissible={false}>
                    <Flex direction="column" expanded={false} gap={2} align="stretch">
                        <span>
                            Updating “{draft.targetTitle}”. New details will be appended without overwriting existing
                            content.
                        </span>
                        <Flex justify="flex-start" expanded={false}>
                            <Button variant="secondary" size="small" onClick={clearTarget}>
                                Create new instead
                            </Button>
                        </Flex>
                    </Flex>
                </Notice>
            )}
            {items.length > 0 && (
                <Card size="small">
                    <CardHeader>
                        <strong>Matching existing notes</strong>
                    </CardHeader>
                    <CardBody>
                        <Flex direction="column" expanded={false} gap={3} align="stretch">
                            {items.map((item) => {
                                const selected = targetId === item.id;
                                const stale = selected && item.baseVersion && item.baseVersion !== draft.baseVersion;
                                const meta = [
                                    item.context,
                                    item.type === 'record' ? 'Record' : item.status,
                                    !item.canEdit ? 'Read-only' : '',
                                ]
                                    .filter(Boolean)
                                    .join(' · ');
                                return (
                                    <Flex
                                        key={item.id}
                                        data-wm-capture-match={item.id}
                                        justify="space-between"
                                        align="flex-start"
                                        gap={2}
                                        wrap
                                    >
                                        <FlexItem>
                                            <div>
                                                <strong>{item.title}</strong>
                                            </div>
                                            <div>
                                                <small>{meta}</small>
                                            </div>
                                            {item.snippet && <div>{item.snippet}</div>}
                                        </FlexItem>
                                        <Flex gap={1} expanded={false} wrap>
                                            {item.canEdit &&
                                                (selected && !stale ? (
                                                    <Button variant="secondary" size="small" isPressed onClick={clearTarget}>
                                                        Selected
                                                    </Button>
                                                ) : (
                                                    <Button
                                                        variant="secondary"
                                                        size="small"
                                                        onClick={() => selectTarget(item)}
                                                    >
                                                        {stale ? 'Use latest version' : 'Update this'}
                                                    </Button>
                                                ))}
                                            <Button
                                                variant="tertiary"
                                                size="small"
                                                onClick={() => app.go('read', item.id)}
                                            >
                                                Open
                                            </Button>
                                        </Flex>
                                    </Flex>
                                );
                            })}
                        </Flex>
                    </CardBody>
                </Card>
            )}
        </Flex>
    );
}

function CaptureDestination({
    app,
    draft,
    setDraft,
    change,
    destinations,
    updating,
    cancelDraftSync,
    markDraftSynced,
    resetDraftState,
}) {
    const { data } = destinations;
    const [setupMode, setSetupMode] = useState('');
    const [setupBusy, setSetupBusy] = useState(false);
    const [setupError, setSetupError] = useState('');
    const [setupNotice, setSetupNotice] = useState('');
    const [dbTitle, setDbTitle] = useState('');
    const [dbVisibility, setDbVisibility] = useState('workspace');
    const [reqDbId, setReqDbId] = useState('');
    const [reqNote, setReqNote] = useState('');

    useEffect(() => {
        const readableList = data?.readableDatabases || [];
        if (!readableList.length) {
            if (reqDbId) setReqDbId('');
            return;
        }
        if (reqDbId && readableList.some((db) => String(db.id) === String(reqDbId))) return;
        const preferred =
            Number(draft.databaseId) > 0 && readableList.some((db) => db.id === Number(draft.databaseId))
                ? String(draft.databaseId)
                : String(readableList[0].id);
        setReqDbId(preferred);
    }, [data?.readableDatabases, draft.databaseId]);

    if (data?.canCreate === false) return <p role="status">Quick capture requires page creation permissions.</p>;
    if (draft.kind === 'note') return updating ? null : <p role="status">{noteGuidance}</p>;
    if (!data) return <Loading resource={destinations} />;

    const canCreateDb = canCreateCaptureDatabase(data);
    const canRequest = canRequestCaptureAccess(data);
    const readable = data.readableDatabases || [];
    const pendingRequests = data.pendingRequests || [];
    const pendingDraft = data.pendingDraft || null;
    const selectedDatabaseValue = data.databases.some((db) => db.id === Number(draft.databaseId))
        ? draft.databaseId
        : '';

    const toggleSetup = (mode) => {
        setSetupError('');
        setSetupMode((prev) => (prev === mode ? '' : mode));
    };

    const createDatabase = async () => {
        if (!dbTitle.trim() || setupBusy) return;
        setSetupBusy(true);
        setSetupError('');
        setSetupNotice('');
        try {
            const visibility = data.canPublishPages ? dbVisibility : 'private';
            const created = await post(app, '/databases', {
                title: dbTitle.trim(),
                layout: 'table',
                visibility,
            });
            const db = created.database;
            destinations.update((prev) => {
                const next = [...(prev?.databases || []), { id: db.id, title: db.title }].sort((a, b) =>
                    a.title.localeCompare(b.title)
                );
                return { ...prev, databases: next };
            });
            setDraft((prev) => ({ ...prev, databaseId: db.id }));
            setDbTitle('');
            setSetupMode('');
            setSetupNotice('Created database “' + db.title + '” and selected it for this task.');
            app.emit('pages-changed');
        } catch (error) {
            setSetupError(error?.message || 'Could not create the database.');
        } finally {
            setSetupBusy(false);
        }
    };

    const submitAccessRequest = async () => {
        if (setupBusy) return;
        setSetupBusy(true);
        setSetupError('');
        setSetupNotice('');
        cancelDraftSync();
        try {
            let savedDraft = pendingDraft;
            const draftPayload = buildCaptureDraftPayload(draft, reqDbId ? Number(reqDbId) : 0);
            if (draftPayload) {
                const draftResult = await post(app, '/capture/draft', draftPayload);
                savedDraft = draftResult?.draft || savedDraft;
                if (savedDraft) {
                    markDraftSynced(savedDraft);
                    if (Number(savedDraft.databaseId) > 0 && Number(draft.databaseId) !== Number(savedDraft.databaseId)) {
                        setDraft((prev) => ({ ...prev, databaseId: Number(savedDraft.databaseId) }));
                    }
                }
            }
            const payload = { note: reqNote.trim() };
            if (reqDbId) payload.databaseId = Number(reqDbId);
            const result = await post(app, '/capture/access-request', payload);
            setSetupMode('');
            setReqNote('');
            setSetupNotice(
                result.duplicate
                    ? 'Access request is already pending. Your private task draft is saved for your account.'
                    : 'Access request sent. Your private task draft is saved for your account until access is granted.'
            );
            destinations.update((prev) => {
                if (!prev) return prev;
                const existing = prev.pendingRequests || [];
                const already = result.request ? existing.some((item) => item.id === result.request.id) : true;
                return {
                    ...prev,
                    pendingDraft: savedDraft,
                    pendingRequests: result.request && !already ? [result.request, ...existing] : existing,
                };
            });
        } catch (error) {
            setSetupError(error?.message || 'Could not send the access request.');
        } finally {
            setSetupBusy(false);
        }
    };

    const discardDraft = async () => {
        if (setupBusy) return;
        setSetupBusy(true);
        setSetupError('');
        setSetupNotice('');
        resetDraftState();
        try {
            await app.api('/capture/draft', { method: 'DELETE' });
            setDraft((prev) => ({ ...freshDraft(), kind: prev.kind }));
            destinations.update((prev) => (prev ? { ...prev, pendingDraft: null } : prev));
            setSetupNotice('Pending task draft discarded.');
        } catch (error) {
            setSetupError(error?.message || 'Could not discard the task draft.');
        } finally {
            setSetupBusy(false);
        }
    };

    return (
        <>
            {!updating && (
                <>
                    {!data.databases.length ? (
                        <Flex direction="column" expanded={false} gap={2} align="stretch">
                            <p role="status">{taskGuidance} Switch to Note to save a draft instead.</p>
                            <Flex gap={2} wrap justify="flex-start" expanded={false}>
                                {canCreateDb && (
                                    <Button variant="secondary" onClick={() => toggleSetup('create')}>
                                        Create database
                                    </Button>
                                )}
                                {canRequest && (
                                    <Button variant="secondary" onClick={() => toggleSetup('request')}>
                                        Request access
                                    </Button>
                                )}
                                {pendingRequests.length > 0 && (
                                    <Button variant="tertiary" onClick={() => destinations.retry()}>
                                        Check access
                                    </Button>
                                )}
                            </Flex>
                        </Flex>
                    ) : (
                        <Flex direction="column" expanded={false} gap={2} align="stretch">
                            <SelectControl
                                {...sizes}
                                label="Database"
                                required
                                value={selectedDatabaseValue}
                                onChange={change('databaseId')}
                                options={[
                                    { label: 'Choose a database', value: '' },
                                    ...data.databases.map((db) => ({ label: db.title, value: db.id })),
                                ]}
                            />
                            {(canCreateDb || (canRequest && readable.length > 0)) && (
                                <Flex gap={3} wrap justify="flex-start" expanded={false}>
                                    {canCreateDb && (
                                        <Button variant="link" onClick={() => toggleSetup('create')}>
                                            Create database
                                        </Button>
                                    )}
                                    {canRequest && readable.length > 0 && (
                                        <Button variant="link" onClick={() => toggleSetup('request')}>
                                            Request access
                                        </Button>
                                    )}
                                </Flex>
                            )}
                        </Flex>
                    )}

                    {!setupMode && setupError && (
                        <Notice status="error" isDismissible={false}>
                            {setupError}
                        </Notice>
                    )}

                    {setupNotice && (
                        <Notice status="success" isDismissible={false}>
                            <Flex direction="column" expanded={false} gap={2} align="stretch">
                                <span>{setupNotice}</span>
                                {pendingDraft && (
                                    <Flex justify="flex-start" expanded={false}>
                                        <Button
                                            variant="secondary"
                                            size="small"
                                            disabled={setupBusy}
                                            isBusy={setupBusy}
                                            onClick={discardDraft}
                                        >
                                            Discard draft
                                        </Button>
                                    </Flex>
                                )}
                            </Flex>
                        </Notice>
                    )}

                    {!setupNotice && !data.databases.length && pendingRequests.length > 0 && (
                        <Notice status="info" isDismissible={false}>
                            <Flex direction="column" expanded={false} gap={2} align="stretch">
                                <span>
                                    {pendingRequests[0].databaseTitle
                                        ? 'Access requested for “' +
                                          pendingRequests[0].databaseTitle +
                                          '”. Your private task draft is saved for your account until access is granted.'
                                        : 'Access requested for a task database. Your private task draft is saved for your account until access is granted.'}
                                </span>
                                {pendingDraft && (
                                    <Flex justify="flex-start" expanded={false}>
                                        <Button
                                            variant="secondary"
                                            size="small"
                                            disabled={setupBusy}
                                            isBusy={setupBusy}
                                            onClick={discardDraft}
                                        >
                                            Discard draft
                                        </Button>
                                    </Flex>
                                )}
                            </Flex>
                        </Notice>
                    )}

                    {!setupNotice && pendingDraft && (data.databases.length > 0 || !pendingRequests.length) && (
                        <Notice status="info" isDismissible={false}>
                            <Flex direction="column" expanded={false} gap={2} align="stretch">
                                <span>
                                    Resumed your saved private task draft. Save it or discard it when you’re done.
                                </span>
                                <Flex justify="flex-start" expanded={false}>
                                    <Button
                                        variant="secondary"
                                        size="small"
                                        disabled={setupBusy}
                                        isBusy={setupBusy}
                                        onClick={discardDraft}
                                    >
                                        Discard draft
                                    </Button>
                                </Flex>
                            </Flex>
                        </Notice>
                    )}

                    {setupMode === 'create' && canCreateDb && (
                        <Card size="small">
                            <CardHeader>
                                <strong>Create a task database</strong>
                            </CardHeader>
                            <CardBody>
                                <Flex direction="column" expanded={false} gap={3} align="stretch">
                                    <TextControl
                                        {...sizes}
                                        label="Database name"
                                        value={dbTitle}
                                        onChange={setDbTitle}
                                        onKeyDown={(event) => {
                                            if (event.key === 'Enter') {
                                                event.preventDefault();
                                                createDatabase();
                                            }
                                        }}
                                    />
                                    {data.canPublishPages ? (
                                        <SelectControl
                                            {...sizes}
                                            label="Visibility"
                                            value={dbVisibility}
                                            onChange={setDbVisibility}
                                            options={[
                                                { label: 'Workspace', value: 'workspace' },
                                                { label: 'Private', value: 'private' },
                                            ]}
                                            help={
                                                dbVisibility === 'workspace'
                                                    ? 'Signed-in workspace members can read this in wp-mem. It stays off the public site.'
                                                    : 'Only you and people with private page access can read this by default.'
                                            }
                                        />
                                    ) : (
                                        <p>WordPress will save a draft because your account can’t publish pages.</p>
                                    )}
                                    {setupError && (
                                        <Notice status="error" isDismissible={false}>
                                            {setupError}
                                        </Notice>
                                    )}
                                    <Flex justify="flex-end" wrap gap={2}>
                                        <Button
                                            variant="tertiary"
                                            disabled={setupBusy}
                                            onClick={() => setSetupMode('')}
                                        >
                                            Cancel
                                        </Button>
                                        <Button
                                            variant="primary"
                                            disabled={!dbTitle.trim() || setupBusy}
                                            isBusy={setupBusy}
                                            onClick={createDatabase}
                                        >
                                            Create and select
                                        </Button>
                                    </Flex>
                                </Flex>
                            </CardBody>
                        </Card>
                    )}

                    {setupMode === 'request' && canRequest && (
                        <Card size="small">
                            <CardHeader>
                                <strong>Request task database access</strong>
                            </CardHeader>
                            <CardBody>
                                <Flex direction="column" expanded={false} gap={3} align="stretch">
                                    {readable.length > 0 ? (
                                        <SelectControl
                                            {...sizes}
                                            label="Choose collection"
                                            value={reqDbId}
                                            onChange={setReqDbId}
                                            options={[
                                                { label: 'Ask for a new task database', value: '' },
                                                ...readable.map((db) => ({ label: db.title, value: String(db.id) })),
                                            ]}
                                        />
                                    ) : (
                                        <p>Send a request to a site administrator to set up or share a task database.</p>
                                    )}
                                    <TextareaControl
                                        __nextHasNoMarginBottom
                                        label="Request note (optional)"
                                        value={reqNote}
                                        onChange={setReqNote}
                                    />
                                    {setupError && (
                                        <Notice status="error" isDismissible={false}>
                                            {setupError}
                                        </Notice>
                                    )}
                                    <Flex justify="flex-end" wrap gap={2}>
                                        <Button
                                            variant="tertiary"
                                            disabled={setupBusy}
                                            onClick={() => setSetupMode('')}
                                        >
                                            Cancel
                                        </Button>
                                        <Button
                                            variant="primary"
                                            disabled={setupBusy}
                                            isBusy={setupBusy}
                                            onClick={submitAccessRequest}
                                        >
                                            Send request
                                        </Button>
                                    </Flex>
                                </Flex>
                            </CardBody>
                        </Card>
                    )}
                </>
            )}

            <SelectControl
                {...sizes}
                label="Owner (optional)"
                value={draft.ownerId || ''}
                onChange={change('ownerId')}
                options={[
                    { label: 'Unassigned', value: '' },
                    ...(data.people || []).map((person) => ({ label: person.name, value: person.id })),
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
    const { app, close, open, collections, tree, workspaceEmpty } = useWorkspace();
    const [state, dispatch] = useReducer(reduceWorkspaceSearch, undefined, createWorkspaceSearchState);
    const [filtersOpen, setFiltersOpen] = useState(false);
    const list = useRef(/** @type {HTMLDivElement | null} */ (null));
    const searchRef = useRef(/** @type {(HTMLElement & { focus?: () => void, querySelector?: (selector: string) => HTMLElement | null }) | undefined} */ (undefined));
    const loadMoreRef = useRef(/** @type {HTMLElement | undefined} */ (undefined));
    const pendingFocusRef = useRef('');

    const focusSearch = () => {
        const el = searchRef.current;
        const input = el && typeof el.focus === 'function' ? el : el?.querySelector?.('input');
        input?.focus?.();
    };

    useLayoutEffect(() => {
        if (!pendingFocusRef.current) return;
        const target = pendingFocusRef.current;
        pendingFocusRef.current = '';
        if (target === 'load-more' && loadMoreRef.current) {
            loadMoreRef.current.focus();
        } else {
            focusSearch();
        }
    }, [state.status, state.loadingMore, state.error]);

    // The workspace request hook owns debouncing and cancellation, including dialog dismissal.
    const { requestId, path, delay } = state;
    const { data, error, pending } = useResource(path, requestId, delay);
    useEffect(() => {
        if (pending || !path) return;
        dispatch(data ? { type: 'succeed', requestId, data } : { type: 'fail', requestId, error });
    }, [requestId, path, pending, data, error]);

    const { q, params, dateError, items, hasMore: canLoadMore, authors } = state;
    const search = (value) => dispatch({ type: 'set-query', value });
    const change = (key) => (value) => dispatch({ type: 'set-filter', key, value });
    const removeFilter = (key) => dispatch({ type: 'remove-filter', key });
    const clearFilters = () => dispatch({ type: 'clear-filters' });
    const clearAll = () => {
        pendingFocusRef.current = 'search';
        dispatch({ type: 'clear-all' });
    };
    const loadMore = () => {
        if (!state.loadingMore) dispatch({ type: 'load-more' });
    };
    const retry = () => {
        pendingFocusRef.current = state.status === 'error' ? 'search' : 'load-more';
        dispatch({ type: 'retry' });
    };

    const isBusy = state.status === 'loading' || state.loadingMore;
    const statusMessage = searchStatusMessage(state);
    const activeFilters = activeSearchFilters(params, authors);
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
    const commandIds = new Set(commands.map((command) => command.id));
    const modules = Array.isArray(app.config.modules) ? app.config.modules : [];
    const showEmpty = state.status === 'empty';
    const wikiHomes = Array.isArray(tree.data?.wikiHomes) ? tree.data.wikiHomes : [];
    const localCanBrowseWiki = Array.isArray(tree.data?.wikiHomes)
        ? wikiHomes.length > 0
        : Boolean(app.config.hasAccessibleWiki);
    const recovery = showEmpty
        ? buildSearchRecovery({
              query: params.q,
              filters: params,
              accessibleDatabases: collections.data?.databases || [],
              wikiHomes,
              canCreate: Boolean(app.config.canCreate),
              canBrowseDatabases: modules.length === 0 || modules.includes('databases'),
              canBrowseWiki:
                  app.config.canBrowseWiki !== false && (state.recovery ? true : localCanBrowseWiki),
              workspaceEmpty,
              serverRecovery: state.recovery,
              existingActionIds: commandIds,
          })
        : null;
    const recoveryActions = recovery ? recovery.actions : [];
    const run = (name) => (['capture', 'help', 'notification-settings'].includes(name) ? open(name) : app.go(name));
    return (
        <Modal title="Search workspace" focusOnMount="firstContentElement" onRequestClose={close} size="medium">
            <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                <div
                    onKeyDown={(event) => {
                        const target = /** @type {HTMLElement} */ (event.target);
                        if (event.nativeEvent.isComposing || target.tagName !== 'INPUT') return;
                        const buttons = list.current.querySelectorAll('button');
                        if (!buttons.length) return;
                        if (event.key === 'Enter') buttons[0].click();
                        else if (event.key === 'ArrowDown') buttons[0].focus();
                        else if (event.key === 'ArrowUp') buttons[buttons.length - 1].focus();
                        else return;
                        event.preventDefault();
                    }}
                >
                    <SearchControl
                        ref={searchRef}
                        {...sizes}
                        label="Search"
                        aria-describedby="wm-search-scope"
                        value={q}
                        onChange={search}
                    />
                </div>
                <span id="wm-search-scope">
                    Search covers pages, posts and comments. To find records, use the search box in a database.
                </span>
                <PanelBody title="Filters" opened={filtersOpen} onToggle={setFiltersOpen}>
                    <Flex wrap>
                        <SelectControl
                            {...sizes}
                            label="Content"
                            value={params.type}
                            onChange={change('type')}
                            options={workspaceSearchTypes.map((value) => ({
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
                        <Button variant="tertiary" onClick={clearFilters}>
                            Clear filters
                        </Button>
                    </Flex>
                </PanelBody>
                {activeFilters.length > 0 && (
                    <Flex
                        className="wm-active-filters"
                        wrap
                        justify="flex-start"
                        gap={2}
                        role="region"
                        aria-label="Active filters"
                    >
                        {activeFilters.map((chip) => (
                            <Button
                                key={chip.key}
                                variant="secondary"
                                size="small"
                                icon={closeSmall}
                                iconPosition="right"
                                onClick={() => removeFilter(chip.key)}
                            >
                                <span className="screen-reader-text">Remove </span>
                                {chip.label}
                            </Button>
                        ))}
                        {!filtersOpen && (
                            <Button variant="tertiary" size="small" onClick={clearFilters}>
                                Clear filters
                            </Button>
                        )}
                    </Flex>
                )}
                {dateError && (
                    <Notice status="error" isDismissible={false}>
                        {dateError}
                    </Notice>
                )}
                {!dateError && state.status === 'error' && (
                    <Notice status="error" isDismissible={false} actions={[{ label: 'Retry', onClick: retry }]}>
                        {state.error}
                    </Notice>
                )}
                {!dateError && statusMessage && (
                    <Flex
                        role="status"
                        aria-live="polite"
                        aria-atomic="true"
                        justify="flex-start"
                        align="center"
                        gap={2}
                    >
                        {isBusy && <Spinner aria-hidden="true" style={{ margin: 0 }} />}
                        <span>{statusMessage}</span>
                    </Flex>
                )}
                <div ref={list} aria-busy={isBusy}>
                    <NavigableMenu orientation="vertical" aria-label="Results and actions">
                        {!dateError &&
                            items.map((item) => {
                                const { title, suffix, info } = searchResultRowParts(item);
                                return (
                                    <MenuItem
                                        key={item.type + '-' + item.id}
                                        className="wm-search-item"
                                        title={title}
                                        info={info}
                                        onClick={() => openSearchResult(app, item)}
                                    >
                                        <Truncate className="wm-item-title" title={title}>
                                            {title}
                                        </Truncate>
                                        {suffix && <span style={{ whiteSpace: 'pre' }}>{suffix}</span>}
                                    </MenuItem>
                                );
                            })}
                        {showEmpty && (
                            <p role="status">
                                No matching results. {recovery.message}
                            </p>
                        )}
                        {showEmpty &&
                            recoveryActions.map((action) => (
                                <MenuItem
                                    key={'recovery-' + action.id}
                                    onClick={() => {
                                        if (action.id === 'clear-filters') clearFilters();
                                        else if (action.id === 'clear-query') clearAll();
                                        else if (action.view === 'read' && action.pageId > 0)
                                            app.go('read', action.pageId);
                                        else run(action.id);
                                    }}
                                >
                                    {action.label}
                                </MenuItem>
                            ))}
                        {showEmpty &&
                            recovery.suggestedPages.map((suggested) => (
                                <MenuItem
                                    key={'suggested-' + suggested.id}
                                    info="Accessible page"
                                    onClick={() => app.go('read', suggested.id)}
                                >
                                    {suggested.title || '(Untitled)'}
                                </MenuItem>
                            ))}
                        {commands.map((command) => (
                            <MenuItem key={command.id} onClick={() => run(command.id)}>
                                {command.title}
                            </MenuItem>
                        ))}
                    </NavigableMenu>
                    {!dateError && state.status === 'ready' && state.error && (
                        <Notice status="error" isDismissible={false} actions={[{ label: 'Retry', onClick: retry }]}>
                            {state.error}
                        </Notice>
                    )}
                    {!dateError && canLoadMore && !(state.status === 'ready' && state.error) && (
                        <Button
                            ref={loadMoreRef}
                            variant="secondary"
                            disabled={state.loadingMore}
                            accessibleWhenDisabled
                            isBusy={state.loadingMore}
                            onClick={loadMore}
                        >
                            Show more results
                        </Button>
                    )}
                </div>
            </Flex>
        </Modal>
    );
}

function Help() {
    const { app, appearance, close, header, route, tree } = useWorkspace();
    const pageAccess = usePageAccess();
    const [q, set] = useState('');
    const searchRef = useRef(/** @type {(HTMLElement & { focus?: () => void, querySelector?: (selector: string) => HTMLElement | null }) | undefined} */ (undefined));
    const hasAccessibleWiki = Array.isArray(tree.data?.wikiHomes)
        ? tree.data.wikiHomes.length > 0
        : Boolean(app.config.hasAccessibleWiki);
    const topics = buildHelpTopics({
        ...app.config,
        canSetAppearance: Boolean(appearance),
        hasAccessibleWiki,
        isMac: /Mac/.test(navigator.platform),
        pageContext: buildHelpPageContext({ route, header, pageAccess }),
    });
    const trimmed = q.trim();
    const matched = filterHelpTopics(topics, q);
    const clearSearch = () => {
        set('');
        const el = searchRef.current;
        const input = el && typeof el.focus === 'function' ? el : el?.querySelector?.('input');
        input?.focus?.();
    };
    return (
        <Modal title="Workspace help" onRequestClose={close} size="medium">
            <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                <SearchControl ref={searchRef} {...sizes} value={q} onChange={set} label="Filter help" />
                {trimmed && matched.length > 0 && (
                    <p role="status">
                        {matched.length === 1 ? '1 matching help topic.' : matched.length + ' matching help topics.'}
                    </p>
                )}
                {matched.length === 0 && (
                    <div role="status">
                        <p>
                            No help topics match “{trimmed}”. Try another term or clear the filter to browse all topics.
                        </p>
                        <Button variant="secondary" onClick={clearSearch}>
                            Clear search
                        </Button>
                    </div>
                )}
                <div>
                    {matched.map((topic) => (
                        <PanelBody
                            key={topic.id + ':' + (trimmed ? 'filtered' : 'all')}
                            title={topic.title}
                            initialOpen={Boolean(trimmed)}
                        >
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
                </div>
                {app.config.pluginVersion && (
                    <footer className="description">wp-mem {app.config.pluginVersion}</footer>
                )}
            </Flex>
        </Modal>
    );
}

function FollowUpList({ followUps, pagination, busy, error, onPageChange, app }) {
    const listRef = useRef(/** @type {HTMLDivElement | null} */ (null));
    const headingRef = useRef(/** @type {HTMLHeadingElement | null} */ (null));
    const pendingFocus = useRef(false);
    const [activeDir, setActiveDir] = useState('');

    useEffect(() => {
        if (busy) return;
        setActiveDir('');
        if (!pendingFocus.current) return;
        pendingFocus.current = false;
        if (error) return;
        const firstButton = listRef.current?.querySelector('button');
        if (firstButton) firstButton.focus();
        else headingRef.current?.focus();
    }, [busy, error, pagination.page, followUps]);

    const openFollowUp = (item) => {
        const target = inboxFollowUpTarget(item);
        if (!target) return;
        if (target.options) app.go(target.view, target.id, target.options);
        else app.go(target.view, target.id);
    };

    const goToPage = (nextPage, dir) => {
        pendingFocus.current = true;
        setActiveDir(dir);
        onPageChange(nextPage);
    };

    return (
        <section aria-label="Outstanding follow-ups">
            <Flex direction="column" expanded={false} justify="flex-start" gap={2} align="stretch">
                <Flex wrap justify="space-between" align="center">
                    <h2 ref={headingRef} tabIndex={-1}>
                        Outstanding follow-ups{pagination.total > 0 ? ` (${pagination.total})` : ''}
                    </h2>
                    <Button variant="link" onClick={() => app.go('databases')}>
                        All databases
                    </Button>
                </Flex>
                {error && (
                    <Notice status="error" isDismissible={false}>
                        {error}
                    </Notice>
                )}
                <div ref={listRef} role="list" aria-label="Unresolved work">
                    {followUps.map((item) => {
                        const meta = formatFollowUpMeta(item);
                        return (
                            <Flex
                                key={item.id}
                                role="listitem"
                                className="wm-member-row"
                                data-wm-followup-kind={item.kind}
                                data-wm-followup-id={item.id}
                                wrap
                                justify="space-between"
                                align="center"
                                gap={2}
                            >
                                <Flex direction="column" expanded={false} gap={0} align="flex-start">
                                    <Button variant="link" className="wm-wrap-link" onClick={() => openFollowUp(item)}>
                                        {item.title}
                                    </Button>
                                    {meta && <p>{meta}</p>}
                                </Flex>
                                <Flex expanded={false} gap={2} wrap>
                                    {item.databaseId > 0 && (
                                        <Button
                                            variant="tertiary"
                                            size="small"
                                            onClick={() => app.go('database', item.databaseId)}
                                        >
                                            Open database
                                        </Button>
                                    )}
                                    <Button variant="secondary" size="small" onClick={() => openFollowUp(item)}>
                                        {item.kind === 'note' ? 'Open note' : 'Review'}
                                    </Button>
                                </Flex>
                            </Flex>
                        );
                    })}
                </div>
                {pagination.totalPages > 1 && (
                    <Flex
                        as="nav"
                        aria-label="Follow-up pages"
                        wrap
                        justify="space-between"
                        align="center"
                        gap={2}
                    >
                        <span role="status">
                            Showing {pagination.start}–{pagination.end} of {pagination.total} · Page {pagination.page}{' '}
                            of {pagination.totalPages}
                        </span>
                        <Flex expanded={false} gap={2}>
                            <Button
                                variant="secondary"
                                size="small"
                                disabled={busy || !pagination.hasPrevious}
                                isBusy={busy && activeDir === 'prev'}
                                onClick={() => goToPage(pagination.page - 1, 'prev')}
                            >
                                Previous page
                            </Button>
                            <Button
                                variant="secondary"
                                size="small"
                                disabled={busy || !pagination.hasMore}
                                isBusy={busy && activeDir === 'next'}
                                onClick={() => goToPage(pagination.page + 1, 'next')}
                            >
                                Next page
                            </Button>
                        </Flex>
                    </Flex>
                )}
            </Flex>
        </section>
    );
}

export function Inbox() {
    const { app, inbox, open, tree, collections } = useWorkspace();
    const database = collections.pending ? null : databaseAction(collections.data);
    const [showFollowUps, setShowFollowUps] = useState(false);
    const [paging, setPaging] = useState(false);
    const [pageError, setPageError] = useState('');
    const pageRequest = useRef(null);
    const headingRef = useRef(null);
    const pendingEmptyFocus = useRef(false);

    useEffect(
        () => () => {
            pageRequest.current?.abort();
        },
        []
    );

    useEffect(() => {
        if (!pendingEmptyFocus.current || paging) return;
        pendingEmptyFocus.current = false;
        const items = Array.isArray(inbox.data?.followUps) ? inbox.data.followUps : [];
        if (items.length === 0) {
            headingRef.current?.focus();
        }
    }, [paging, inbox.data]);

    if (!inbox.data) return <Loading resource={inbox} />;
    const followUps = Array.isArray(inbox.data.followUps) ? inbox.data.followUps : [];
    const pagination = followUpPaginationState(inbox.data);
    const followUpCount = pagination.total;
    const isEmpty = !inbox.data.items.length;

    const loadFollowUpPage = async (nextPage) => {
        const targetPage = Math.max(1, Number(nextPage) || 1);
        pageRequest.current?.abort();
        const controller = new AbortController();
        pageRequest.current = controller;
        setPaging(true);
        setPageError('');
        pendingEmptyFocus.current = true;
        try {
            const path = targetPage > 1 ? query('/inbox', { followUpPage: targetPage }) : '/inbox';
            const response = await app.api(path, { signal: controller.signal });
            if (controller.signal.aborted) return;
            inbox.update(() => response);
        } catch (e) {
            if (controller.signal.aborted) return;
            pendingEmptyFocus.current = false;
            setPageError(e?.message || 'Could not load follow-ups.');
        } finally {
            if (pageRequest.current === controller) {
                setPaging(false);
            }
        }
    };

    const mark = async (data) => {
        try {
            const payload = pagination.page > 1 ? { ...data, followUpPage: pagination.page } : data;
            const response = await post(app, '/inbox/read', payload);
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
            <Flex wrap justify="space-between" align="center" gap={2}>
                <h1 ref={headingRef} tabIndex={-1}>
                    Inbox
                </h1>
                <Flex gap={2} justify="flex-end" expanded={false} wrap>
                    {!isEmpty && followUpCount > 0 && (
                        <Button
                            variant="tertiary"
                            aria-expanded={showFollowUps}
                            onClick={() => setShowFollowUps((value) => !value)}
                        >
                            {showFollowUps ? 'Hide follow-ups' : `Review follow-ups (${followUpCount})`}
                        </Button>
                    )}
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
            {isEmpty && (
                <Card>
                    <CardHeader>
                        <strong>No updates yet.</strong>
                    </CardHeader>
                    <CardBody>
                        <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                            <p>
                                Inbox shows mentions and replies, separate from outstanding work in your pages and
                                databases.
                            </p>
                            <Flex justify="flex-start" gap={2} wrap>
                                <DropdownMenu
                                    label="Recently visited"
                                    text="Recently visited"
                                    icon={chevronDown}
                                    toggleProps={{ variant: 'secondary', iconPosition: 'right', showTooltip: false }}
                                    controls={recentPageControls(tree.data?.recents, (id) => app.go('read', id))}
                                />
                                <Button variant="secondary" onClick={() => open('search')}>
                                    Search workspace
                                </Button>
                                {database === 'browse' && (
                                    <Button variant="secondary" onClick={() => app.go('databases')}>
                                        Browse databases
                                    </Button>
                                )}
                            </Flex>
                            {database === 'create' && (
                                <Flex justify="flex-start">
                                    <Button variant="link" onClick={() => open('new-database')}>
                                        New database
                                    </Button>
                                </Flex>
                            )}
                            {database === 'access' && <p>{databaseAccessGuidance}</p>}
                        </Flex>
                    </CardBody>
                </Card>
            )}
            {isEmpty && followUps.length > 0 && (
                <FollowUpList
                    followUps={followUps}
                    pagination={pagination}
                    busy={paging}
                    error={pageError}
                    onPageChange={loadFollowUpPage}
                    app={app}
                />
            )}
            {!isEmpty && showFollowUps && followUps.length > 0 && (
                <FollowUpList
                    followUps={followUps}
                    pagination={pagination}
                    busy={paging}
                    error={pageError}
                    onPageChange={loadFollowUpPage}
                    app={app}
                />
            )}
            {inbox.data.items.map((item) => (
                <Card key={item.id} className="wm-inbox-item">
                    <CardBody>
                        <Flex wrap justify="space-between" align="center" gap={2}>
                            <Button
                                variant="link"
                                className="wm-wrap-link"
                                onClick={() => {
                                    if (!item.read) mark({ id: item.id, read: true });
                                    const nav = inboxNavigation(item);
                                    if (!nav) return;
                                    if (nav.view === 'databases') app.go('databases');
                                    else if (nav.view === 'read' && nav.options) app.go(nav.view, nav.id, nav.options);
                                    else app.go(nav.view, nav.id);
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
