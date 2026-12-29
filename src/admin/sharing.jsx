import { createContext, useContext, useEffect, useRef, useState } from '@wordpress/element';
import {
    Button,
    CheckboxControl,
    Flex,
    MenuItem,
    Modal,
    NavigableMenu,
    Notice,
    SelectControl,
    TabPanel,
    TextControl,
    TextareaControl,
    ToggleControl,
    Tooltip,
} from '@wordpress/components';
import { comment, people, share } from '@wordpress/icons';
import { FormDialog, Loading, post, query, useResource, useSubmit, useWorkspace } from './ui.jsx';
import {
    pageControls,
    acceptRevision,
    randomSessionId,
    HEARTBEAT_INTERVAL_MS,
    ROSTER_POLL_INTERVAL_MS,
    PRESENCE_TTL_SECONDS,
    MAX_BACKOFF_MS,
    presenceMode,
    buildPresencePayload,
    activePresenceRoster,
    formatPresenceParticipant,
    extractMentionQuery,
    encodePageMentions,
    commentAvailability,
    canOpenDiscussionTarget,
    discussionItemKey,
    focusDiscussionItem,
    resolveDiscussionTarget,
} from './sharing.mjs';
import {
    chooseLiveEditingMode,
    formatLiveBlockHelp,
    formatLiveBlockLabel,
    openLiveSession,
} from './sharing-live.mjs';
import { describeAnchorAction, resolveQuoteAnchor } from '../collaboration/64.mjs';
import { captureDomSelectionAnchor, collectDocumentText, selectAnchorInElement } from './sharing-anchor.mjs';
import {
    clampGrantLevel,
    closedCommentsShareNotice,
    formatShareItemSummary,
    grantOptionsForShare,
    shareItemActions,
} from './resharing.mjs';
import { DelegateShareNotice, ResharingPolicyPanel } from './resharing.jsx';
import { ParentInitialAccessPanel } from './initial-access.jsx';

/** @type {import('react').Context<Record<string, any> | null>} */
const Collaboration = createContext(null);
const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

export function useResharingSummary() {
    const ctx = useContext(Collaboration);
    return ctx?.details?.data?.resharing || null;
}

export function usePageAccess() {
    const ctx = useContext(Collaboration);
    return {
        hasPage: Boolean(ctx?.id),
        isDatabase: Boolean(ctx?.isDatabase),
        isRecord: Boolean(ctx?.isRecord),
        loaded: Boolean(ctx?.details?.data?.access),
        controls: ctx?.controls || null,
    };
}
import { accessLevelLabel, effectiveAccessLevel } from './permissions.mjs';


export async function redeem(app) {
    const url = new URL(location.href);
    const params = url.searchParams;
    const invite = params.get('wp_mem_invite');
    const token = invite || params.get('wp_mem_share');
    if (!token) return;
    const page_id = Number(params.get('wp_mem_page'));
    for (const key of ['wp_mem_page', 'wp_mem_share', 'wp_mem_invite']) params.delete(key);
    history.replaceState(null, '', url.href);
    try {
        const result = await post(app, '/sharing/redeem', { page_id, type: invite ? 'invite' : 'link', token });
        app.emit('pages-changed');
        app.go(result.postType === 'wp_mem_db' ? 'database' : 'read', result.pageId);
    } catch (e) {
        app.notice(e.message, 'error');
    }
}

function editor() {
    const frame = /** @type {HTMLIFrameElement | null} */ (document.querySelector('#wm-content iframe.wm-editor'));
    return frame?.contentWindow;
}
function send(type, data) {
    editor()?.postMessage({ source: 'wp-mem-sharing-workspace', type, data }, location.origin);
}

export function Sharing({ children }) {
    const { app, header, dialog, open, close, route } = useWorkspace();
    const isDatabase = Boolean(!header.page && header.database);
    const isRecord = Boolean(!isDatabase && (header.page?.isRecord || header.page?.postType === 'wp_mem_record'));
    const id = header.page?.id || header.database?.id;
    const kind = isDatabase ? 'database' : header.page?.postType === 'post' ? 'post' : 'page';
    const path = id ? '/sharing/pages/' + id : null;
    const details = useResource(path, header.page || header.database);
    const access = details.data?.access;
    const level = details.data?.level || effectiveAccessLevel(access);
    const baseControls = pageControls(access);
    const controls = isDatabase
        ? { discuss: false, edit: baseControls.edit, share: baseControls.share, presence: false }
        : baseControls;
    const [session_id] = useState(() => randomSessionId(app.config.userId));
    const [state, update] = useState(/** @type {Record<string, any>} */ ({}));
    const [anchor, select] = useState(/** @type {Record<string, any> | null} */ (null));
    const [discussionTarget, setDiscussionTarget] = useState(/** @type {Record<string, any> | null} */ (null));
    const consumedDiscussion = useRef(0);
    const cursor = useRef(/** @type {Record<string, any>} */ ({}));
    const draft = useRef(/** @type {Record<string, any> | null} */ (null));
    const base = useRef(0);
    const mode = presenceMode({ routeView: route.view, dialog });
    const routeViewRef = useRef(route.view);
    const dialogRef = useRef(dialog);
    const syncRef = useRef(null);
    const scheduleCursorSyncRef = useRef(null);
    routeViewRef.current = route.view;
    dialogRef.current = dialog;
    const pendingLocate = useRef(null);

    useEffect(() => {
        pendingLocate.current = null;
    }, [id, route.view]);

    useEffect(() => {
        if (dialog !== null || !pendingLocate.current || route.view !== 'read') return;
        const target = pendingLocate.current;
        pendingLocate.current = null;
        const result = selectAnchorInElement(document.querySelector('.wm-doc-body'), target);
        if (result.status === 'orphaned') {
            app.notice('The quoted text could not be found on this page.', 'warning');
        } else if (result.status === 'ambiguous') {
            app.notice('Multiple matches were found for this quote.', 'warning');
        }
    }, [dialog, route.view, id, app]);

    useEffect(() => {
        if (dialog !== 'discuss') setDiscussionTarget(null);
    }, [dialog, route.generation]);

    // Single-use read-route consumer: waits for header and fresh permissions to resolve before opening Discuss.
    useEffect(() => {
        const target = route.view === 'read' ? route.discussion : null;
        if (!target || consumedDiscussion.current === route.generation) return;
        if (isDatabase || !header.page || Number(header.page.id) !== Number(route.id)) return;
        if (details.pending) return;
        consumedDiscussion.current = route.generation;
        if (dialog || details.error) return;
        if (Number(details.data?.page?.id) !== Number(route.id)) return;
        if (!canOpenDiscussionTarget(access, target, isDatabase)) return;
        select(null);
        setDiscussionTarget(target);
        open('discuss');
    }, [
        route.view,
        route.id,
        route.generation,
        route.discussion,
        header.page,
        isDatabase,
        details.pending,
        details.error,
        details.data,
        access,
        dialog,
        open,
    ]);

    useEffect(() => {
        if (!controls.presence) {
            cursor.current = {};
            draft.current = null;
            base.current = 0;
            syncRef.current = null;
            scheduleCursorSyncRef.current = null;
            update({});
            return;
        }
        let active = true;
        let revoked = false;
        let timer = null;
        let cursorTimer = null;
        let delay = 3000;
        let inFlight = null;
        let controller = null;
        let queued = false;
        base.current = Number(details.data?.page?.revision || 0);
        cursor.current = {};
        draft.current = null;
        // The initial roster also needs to expire if the very first heartbeat stalls.
        const initialTime = Date.now();
        update({
            participants: details.data?.presence ?? [],
            serverTime: details.data?.serverTime,
            requestedAtMs: initialTime,
            checkedAtMs: initialTime,
        });
        const sendLeave = () => {
            if (revoked) return;
            post(app, path + '/presence/leave', { session_id }).catch(() => {});
        };
        const nextInterval = () =>
            dialogRef.current === 'presence' ? ROSTER_POLL_INTERVAL_MS : HEARTBEAT_INTERVAL_MS;
        const scheduleCursorSync = () => {
            if (!active || cursorTimer) return;
            cursorTimer = setTimeout(() => {
                cursorTimer = null;
                if (active) heartbeat();
            }, 400);
        };
        const receive = (event) => {
            if (event.origin !== location.origin || !editor() || event.source !== editor()) return;
            const msg = event.data;
            if (msg?.source !== 'wp-mem-sharing-editor') return;
            if (msg.type === 'editor-state' && Number(msg.data?.postId) === id) {
                const prev = cursor.current || {};
                const next = msg.data;
                const blockChanged =
                    (prev.blockId || '') !== (next.blockId || '') ||
                    (prev.blockLabel || '') !== (next.blockLabel || '');
                const selChanged =
                    (prev.selection?.start ?? null) !== (next.selection?.start ?? null) ||
                    (prev.selection?.end ?? null) !== (next.selection?.end ?? null);
                cursor.current = next;
                if (blockChanged) {
                    heartbeat();
                } else if (selChanged) {
                    scheduleCursorSync();
                }
            }
            if (msg.type === 'draft-snapshot') {
                draft.current = msg.data;
                update((previous) => ({ ...previous, local: msg.data }));
            }
        };
        const heartbeat = async () => {
            if (!active) return;
            if (inFlight) {
                queued = true;
                return;
            }
            clearTimeout(timer);
            timer = null;
            clearTimeout(cursorTimer);
            cursorTimer = null;
            queued = false;
            controller = new AbortController();
            const payload = buildPresencePayload({
                routeView: routeViewRef.current,
                dialog: dialogRef.current,
                sessionId: session_id,
                cursor: cursor.current,
            });
            const requestedAtMs = Date.now();
            const request = app.api(path + '/presence', {
                method: 'POST',
                data: payload,
                signal: controller.signal,
            });
            inFlight = request;
            let runAgain = false;
            try {
                const result = await request;
                if (!active) return;
                const remoteRevision = Number(result.revision);
                const nativeActive = Boolean(result.nativeCollab?.active && cursor.current?.nativeCollab?.active);
                if (
                    nativeActive ||
                    acceptRevision({
                        draftDirty: cursor.current.isDirty,
                        localRevision: base.current,
                        remoteRevision,
                    })
                ) {
                    base.current = Math.max(base.current, remoteRevision);
                }
                const receivedAtMs = Date.now();
                const serverTime =
                    result.serverTime !== null &&
                    result.serverTime !== undefined &&
                    Number.isFinite(Number(result.serverTime))
                        ? Number(result.serverTime)
                        : Math.floor(requestedAtMs / 1000);
                update((previous) => ({
                    ...result,
                    serverTime,
                    requestedAtMs,
                    checkedAtMs: receivedAtMs,
                    local: previous.local,
                    conflict: !nativeActive && remoteRevision > base.current,
                    offline: false,
                }));
                delay = 3000;
                if (queued) {
                    runAgain = true;
                    queued = false;
                } else {
                    timer = setTimeout(heartbeat, nextInterval());
                }
            } catch (e) {
                if (!active || e?.name === 'AbortError') return;
                if ([401, 403, 404].includes(e.data?.status || e.status)) {
                    revoked = true;
                    active = false;
                    cursor.current = {};
                    draft.current = null;
                    update({});
                    details.update(() => ({ access: {}, presence: [] }));
                    close();
                    app.emit('pages-changed');
                    app.emit('document-changed');
                    app.notice('Your access to this ' + kind + ' has changed.', 'error');
                    return;
                }
                update((previous) => ({ ...previous, offline: true, checkedAtMs: Date.now() }));
                timer = setTimeout(heartbeat, delay);
                delay = Math.min(delay * 2, MAX_BACKOFF_MS);
            } finally {
                if (inFlight === request) {
                    inFlight = null;
                    controller = null;
                }
            }
            if (active && runAgain) {
                heartbeat();
            }
        };
        const onPageHide = () => {
            active = false;
            clearTimeout(timer);
            clearTimeout(cursorTimer);
            controller?.abort();
            sendLeave();
        };
        syncRef.current = () => {
            if (active) heartbeat();
        };
        scheduleCursorSyncRef.current = scheduleCursorSync;
        window.addEventListener('message', receive);
        window.addEventListener('pagehide', onPageHide);
        heartbeat();
        return () => {
            active = false;
            syncRef.current = null;
            scheduleCursorSyncRef.current = null;
            clearTimeout(timer);
            clearTimeout(cursorTimer);
            const pending = inFlight;
            controller?.abort();
            window.removeEventListener('pagehide', onPageHide);
            window.removeEventListener('message', receive);
            if (!revoked) {
                if (pending) {
                    pending.catch(() => {}).finally(sendLeave);
                } else {
                    sendLeave();
                }
            }
        };
    }, [id, kind, controls.presence]);

    useEffect(() => {
        const nextRev = Number(details.data?.page?.revision || 0);
        if (!nextRev) return;
        if (
            !base.current ||
            acceptRevision({
                draftDirty: cursor.current.isDirty,
                localRevision: base.current,
                remoteRevision: nextRev,
            })
        ) {
            base.current = nextRev;
        }
    }, [id, details.data?.page?.revision]);

    const previousMode = useRef(mode);
    const previousDialog = useRef(dialog);
    useEffect(() => {
        const modeChanged = previousMode.current !== mode;
        const openedRoster = previousDialog.current !== 'presence' && dialog === 'presence';
        previousMode.current = mode;
        previousDialog.current = dialog;
        if (!controls.presence) return;
        if (modeChanged) {
            if (mode === 'viewing') {
                cursor.current = {};
                draft.current = null;
            }
            syncRef.current?.();
        } else if (openedRoster) {
            syncRef.current?.();
        }
    }, [controls.presence, mode, dialog]);

    useEffect(() => {
        if (!controls.presence || !state.participants?.length || !Number.isFinite(state.requestedAtMs)) return;
        const serverTime = Number(state.serverTime);
        if (!Number.isFinite(serverTime)) return;
        // Schedule from the last rendered state. If the tab slept before this effect ran,
        // process an overdue expiry immediately instead of skipping that participant.
        const effectiveNow = serverTime + Math.max(0, (state.checkedAtMs - state.requestedAtMs) / 1000);
        let earliestRemainingMs = Infinity;
        for (const entry of state.participants) {
            const lastSeen = Number(entry?.lastSeen || 0);
            if (!Number.isFinite(lastSeen) || lastSeen <= 0) continue;
            const remainingMs = (lastSeen + PRESENCE_TTL_SECONDS - effectiveNow) * 1000;
            if (remainingMs >= 0 && remainingMs < earliestRemainingMs) {
                earliestRemainingMs = remainingMs;
            }
        }
        if (!Number.isFinite(earliestRemainingMs)) return;
        const elapsedMs = Math.max(0, Date.now() - state.checkedAtMs);
        const expiryTimer = setTimeout(() => {
            update((previous) => ({ ...previous, checkedAtMs: Date.now() }));
        }, Math.max(0, Math.ceil(earliestRemainingMs) + 50 - elapsedMs));
        return () => clearTimeout(expiryTimer);
    }, [controls.presence, state.participants, state.serverTime, state.requestedAtMs, state.checkedAtMs]);

    const reportCursor = (next, { immediate = false } = {}) => {
        const prev = cursor.current || {};
        const merged = { ...next };
        const blockChanged =
            (prev.blockId || '') !== (merged.blockId || '') ||
            (prev.blockLabel || '') !== (merged.blockLabel || '');
        const selChanged =
            (prev.selection?.start ?? null) !== (merged.selection?.start ?? null) ||
            (prev.selection?.end ?? null) !== (merged.selection?.end ?? null);
        cursor.current = merged;
        if (immediate || blockChanged) {
            syncRef.current?.();
        } else if (selChanged) {
            scheduleCursorSyncRef.current?.();
        }
    };

    const participants = activePresenceRoster({
        participants: state.participants ?? details.data?.presence ?? [],
        serverTime: state.participants ? state.serverTime : details.data?.serverTime,
        requestedAtMs: state.requestedAtMs,
        nowMs: state.checkedAtMs ?? Date.now(),
    });

    const discuss = () => {
        const c = cursor.current;
        let nextAnchor = null;
        if (route.view === 'edit' && c.selectedQuote) {
            nextAnchor = {
                quote: c.selectedQuote,
                blockId: c.blockId || '',
                ...(c.selectedPrefix ? { prefix: c.selectedPrefix } : {}),
                ...(c.selectedSuffix ? { suffix: c.selectedSuffix } : {}),
            };
        } else {
            nextAnchor = captureDomSelectionAnchor(document.querySelector('.wm-doc-body'), window.getSelection());
        }
        select(nextAnchor);
        setDiscussionTarget(null);
        open('discuss');
    };
    const locateInReader = (targetAnchor) => {
        pendingLocate.current = targetAnchor;
        close();
    };
    const canShowDiscuss = controls.discuss || canOpenDiscussionTarget(access, discussionTarget, isDatabase);
    const context = {
        id,
        kind,
        isDatabase,
        isRecord,
        path,
        details,
        level,
        controls,
        state,
        participants,
        discuss,
        locateInReader,
        anchor,
        base,
        session_id,
    };
    return (
        <Collaboration.Provider value={context}>
            {children}
            {controls.share && dialog === 'share' && <Share />}
            {canShowDiscuss && dialog === 'discuss' && <Discuss target={discussionTarget} />}
            {controls.edit && dialog === 'live' && <Live cursor={cursor} reportCursor={reportCursor} />}
            {controls.presence && dialog === 'conflict' && <Conflict />}
            {controls.presence && dialog === 'presence' && (
                <Modal title="Active collaborators" onRequestClose={close}>
                    {state.lock?.locked && (
                        <p>
                            {state.lock.userName} is editing this {kind}.
                        </p>
                    )}
                    {!participants.length && !state.lock?.locked && <p>No active collaborators.</p>}
                    {participants.map((user) => (
                        <p key={user.sessionId}>{formatPresenceParticipant(user)}</p>
                    ))}
                </Modal>
            )}
        </Collaboration.Provider>
    );
}

export function SharingActions() {
    const { app, open, route, header, compact } = useWorkspace();
    const { controls, state, participants, discuss, details, level, isDatabase } = useContext(Collaboration);
    const data = details.data;
    const count = (data?.counts?.comments || 0) + (data?.counts?.openNotes || 0);
    const liveMode = chooseLiveEditingMode({
        nativeCollab: data?.nativeCollab,
        canNativeEdit: Boolean(header.page?.canNativeEdit),
        liveEditing: Boolean(data?.page?.liveEditing),
        hasEditAccess: Boolean(!isDatabase && controls.edit),
    });
    const startCoediting = () => {
        if (liveMode === 'native' && header.page?.id) {
            app.go('edit', header.page.id);
            return;
        }
        open('live');
    };
    return (
        <>
            {level && level !== 'none' && (
                <span className="wm-access-level" data-access-level={level}>
                    {accessLevelLabel(level)}
                </span>
            )}
            {level === 'read' && !isDatabase && data?.page?.status === 'draft' && data.page.commentsOpen === false && (
                <Tooltip text={commentAvailability({ postStatus: 'draft', commentsOpen: false }).reason}>
                    <span tabIndex={0}>Comments off</span>
                </Tooltip>
            )}
            {controls.presence && (
                <Button
                    icon={people}
                    label="Active collaborators"
                    showTooltip={compact ? false : undefined}
                    onClick={() => open(state.conflict ? 'conflict' : 'presence')}
                >
                    {state.conflict
                        ? 'Review conflict'
                        : state.offline
                          ? 'Reconnecting…'
                          : compact
                            ? `Active collaborators (${participants.length || 1})`
                            : participants.length || 1}
                </Button>
            )}
            {!isDatabase && controls.edit && route.view === 'read' && liveMode !== 'none' && (
                <Button onClick={startCoediting}>Edit together</Button>
            )}
            {controls.discuss && (
                <Button icon={comment} onClick={discuss}>
                    Discuss{count ? ' (' + count + ')' : ''}
                </Button>
            )}
            {controls.share && (
                <Button icon={share} variant="secondary" onClick={() => open('share')}>
                    Share
                </Button>
            )}
        </>
    );
}

function Share() {
    const { app, close } = useWorkspace();
    const { details, path, kind, level: effectiveLevel, isDatabase } = useContext(Collaboration);
    const resharing = details.data?.resharing;
    const commentsOpen = details.data?.page?.commentsOpen !== false;
    const grantOptions = grantOptionsForShare({ resharing, isDatabase, commentsOpen });
    const closedNotice = closedCommentsShareNotice({ resharing, isDatabase, commentsOpen });
    const canEnableComments =
        !isDatabase && !commentsOpen && Boolean(resharing?.canEnableComments ?? resharing?.canManagePolicy);
    const [url, show] = useState('');
    const [name, rename] = useState('');
    const [email, address] = useState('');
    const [level, choose] = useState(() => clampGrantLevel('view', resharing, { isDatabase, commentsOpen }));
    const { run, busy, error } = useSubmit();
    useEffect(() => {
        if (!path) return;
        let active = true;
        app.api(path).then(
            (fresh) => {
                if (!active) return;
                details.update(() => fresh);
                if (!fresh?.access?.share && !fresh?.access?.manage) {
                    close();
                    app.notice('Your sharing permissions for this ' + kind + ' have changed.', 'error');
                }
            },
            () => {}
        );
        return () => {
            active = false;
        };
    }, [app, path, kind, close]);
    useEffect(() => {
        choose((current) => clampGrantLevel(current, resharing, { isDatabase, commentsOpen }));
    }, [resharing?.maxGrantLevel, isDatabase, commentsOpen]);
    const change = (route, method, data) =>
        run(async () => {
            try {
                const result = await app.api(path + '/' + route, { method, data });
                details.update((previous) => ({ ...previous, ...result }));
                show(result.url || '');
                app.emit('pages-changed');
            } catch (err) {
                const status = err?.data?.status || err?.status;
                if (status === 403 || status === 409) {
                    app.api(path)
                        .then((fresh) => {
                            if (fresh?.access?.share || fresh?.access?.manage) {
                                details.update(() => fresh);
                            }
                        })
                        .catch(() => {});
                }
                throw err;
            }
        });
    const enableComments = (nextOpen) => {
        if (!nextOpen) return;
        run(async () => {
            await post(app, path + '/discussion-settings', { commentsOpen: true });
            const refreshed = await app.api(path);
            details.update(() => refreshed);
            app.emit('pages-changed');
            app.notice('Comments enabled on this page.');
        });
    };
    const postType = details.data?.page?.postType;
    const title =
        postType === 'wp_mem_db' ? 'Share database' : postType === 'post' ? 'Share post' : 'Share page';
    return (
        <Modal title={title} onRequestClose={close} size="medium" className="wm-share-modal">
            <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                <DelegateShareNotice resharing={resharing} />
                {closedNotice && (
                    <Notice status="warning" isDismissible={false}>
                        {closedNotice}
                    </Notice>
                )}
                {canEnableComments && (
                    <ToggleControl
                        __nextHasNoMarginBottom
                        label="Allow comments on this page"
                        help="Enable WordPress comments on this page so you can issue comment links, invitations, or grants."
                        checked={false}
                        disabled={busy}
                        onChange={enableComments}
                    />
                )}
                <SelectControl {...sizes} label="Access" value={level} onChange={choose} options={grantOptions} />
                <TextControl
                    {...sizes}
                    label="Email address"
                    type="email"
                    value={email}
                    onChange={address}
                    help={
                        isDatabase
                            ? 'New email recipients can set up a guest account scoped to this database from their invitation link.'
                            : 'New email recipients can set up a guest account scoped to this page from their invitation link.'
                    }
                />
                <p>
                    Your access: <strong>{accessLevelLabel(effectiveLevel)}</strong>.{' '}
                    {isDatabase
                        ? 'Named grants give view or edit access without access management.'
                        : commentsOpen
                          ? 'Named grants give view, comment, or edit access without access management.'
                          : 'Named grants give view or edit access without access management while comments are closed.'}
                </p>
                <Flex justify="flex-start" wrap>
                    <Button
                        variant="primary"
                        disabled={!email.trim() || busy}
                        onClick={() => change('invites', 'POST', { email, level, expires_in_days: 7 })}
                    >
                        Invite
                    </Button>
                    <Button
                        variant="secondary"
                        disabled={!email.trim() || busy}
                        onClick={() => change('grants', 'POST', { email, level })}
                    >
                        Grant access
                    </Button>
                </Flex>
                <TextControl {...sizes} label="Link label (optional)" value={name} onChange={rename} />
                <Button
                    variant="secondary"
                    disabled={busy}
                    onClick={() => change('links', 'POST', { label: name, level })}
                >
                    Create link
                </Button>
                {url && (
                    <>
                        <TextControl {...sizes} label="Copy this link before closing" value={url} readOnly />
                        <Button
                            variant="secondary"
                            onClick={() =>
                                run(async () => {
                                    await navigator.clipboard.writeText(url);
                                    app.notice('Link copied.');
                                })
                            }
                        >
                            Copy link
                        </Button>
                    </>
                )}
                {error && (
                    <Notice status="error" isDismissible={false}>
                        {error}
                    </Notice>
                )}
                <ResharingPolicyPanel details={details} path={path} busy={busy} run={run} />
                {['grants', 'invites', 'links'].map((group) =>
                    details.data[group]?.map((item) => {
                        const rowActions = shareItemActions(item, {
                            group,
                            resharing,
                            isDatabase,
                            commentsOpen,
                        });
                        return (
                            <Flex
                                key={item.id}
                                data-share-item={item.id}
                                direction="column"
                                expanded={false}
                                gap={1}
                                align="stretch"
                                className="wm-member-row"
                            >
                                <Flex wrap justify="space-between" align="center" gap={2}>
                                    <span className="wm-share-item-summary">{formatShareItemSummary(item)}</span>
                                    {group === 'grants' && rowActions.showLevelSelect && (
                                        <SelectControl
                                            {...sizes}
                                            label={'Access for ' + item.name}
                                            options={rowActions.selectOptions}
                                            value={item.level}
                                            disabled={busy}
                                            onChange={(nextLevel) =>
                                                change(group + '/' + item.id, 'PATCH', { level: nextLevel })
                                            }
                                        />
                                    )}
                                    {rowActions.canRevoke && (
                                        <Button
                                            disabled={busy}
                                            isDestructive
                                            onClick={() => change(group + '/' + item.id, 'DELETE')}
                                        >
                                            Revoke
                                        </Button>
                                    )}
                                </Flex>
                                {rowActions.reason && (
                                    <p className="wm-share-item-note">{rowActions.reason}</p>
                                )}
                            </Flex>
                        );
                    })
                )}
                {details.data.page.postType === 'page' && <ParentInitialAccessPanel pageId={details.data.page.id} />}
            </Flex>
        </Modal>
    );
}

function Live({ cursor, reportCursor }) {
    const { id, details } = useContext(Collaboration);
    const { app, close, header } = useWorkspace();
    const [state, render] = useState({
        status: 'Connecting…',
        loaded: false,
        blocks: [],
        unsupportedBlocks: [],
        revision: 0,
        lock: null,
        nativeCollab: null,
    });
    const [confirm, ask] = useState(false);
    const session = useRef(/** @type {{ dirty: () => boolean, compose: (value: unknown) => void, edit: (id: unknown, text: unknown) => void, close: () => void } | undefined} */ (undefined));
    const pending = useRef(/** @type {((leave: boolean) => void) | undefined} */ (undefined));
    useEffect(() => {
        const editing = openLiveSession(app, id, render, {
            onRevoked: () => {
                details.retry();
                close();
                app.emit('pages-changed');
                app.emit('document-changed');
                app.notice('You no longer have permission to edit this page.', 'error');
            },
        });
        session.current = editing;
        const unguard = app.guard(() => {
            if (!editing.dirty()) return true;
            pending.current?.(false);
            ask(true);
            return new Promise((resolve) => {
                pending.current = resolve;
            });
        });
        const unload = (event) => {
            if (editing.dirty()) {
                event.preventDefault();
                event.returnValue = '';
            }
        };
        window.addEventListener('beforeunload', unload);
        return () => {
            editing.close();
            unguard();
            cursor.current = {};
            window.removeEventListener('beforeunload', unload);
        };
    }, [app, id]);
    useEffect(() => {
        const current = cursor.current;
        if (!current?.blockLabel || !state.blocks.length) return;
        const match = /^Block (\d+)\b/.exec(current.blockLabel);
        if (!match) return;
        const block = state.blocks[Number(match[1]) - 1];
        if (block && block.id !== current.blockId) {
            reportCursor({ ...current, blockId: block.id }, { immediate: false });
        }
    }, [state.blocks]);
    const updateLiveCursor = (block, index, target, immediate = false) => {
        const start = Number.isInteger(target?.selectionStart) ? target.selectionStart : null;
        const end = Number.isInteger(target?.selectionEnd) ? target.selectionEnd : null;
        const selection =
            start !== null && end !== null ? { start: Math.min(start, end), end: Math.max(start, end) } : null;
        reportCursor(
            {
                blockId: block.id,
                blockLabel: formatLiveBlockLabel(block, index),
                selection,
            },
            { immediate }
        );
    };
    const finish = (leave) => {
        ask(false);
        if (pending.current) {
            pending.current(leave);
            pending.current = null;
        } else if (leave) {
            close();
            app.emit('document-changed');
        }
    };
    if (confirm)
        return (
            <FormDialog
                title="Discard unsaved text?"
                destructive
                close={() => finish(false)}
                submit="Discard"
                save={() => finish(true)}
            >
                Your unsaved changes will be lost.
            </FormDialog>
        );
    const done = () => (session.current.dirty() ? ask(true) : finish(true));
    const unsupported = state.unsupportedBlocks || [];
    return (
        <Modal title="Edit together" onRequestClose={done} size="medium">
            <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                <p>
                    Changes save automatically. Inline formatting is preserved while you edit text in paragraphs,
                    headings, lists, checklists, quotes, callouts, toggles, and code blocks.
                </p>
                <p role="status">{state.status}</p>
                {state.lock?.locked && (
                    <Notice status="warning" isDismissible={false}>
                        {state.lock.userName} currently has the block editor open. Edit together saves without taking
                        over their post lock.
                    </Notice>
                )}
                {state.loaded && !state.blocks.length && !unsupported.length && (
                    <p>Add a paragraph, heading, or list in the block editor to get started.</p>
                )}
                {state.loaded && !state.blocks.length && unsupported.length > 0 && (
                    <p>
                        This page has no editable text blocks for Edit together. Open the block editor to edit the
                        blocks listed below.
                    </p>
                )}
                {state.blocks.map((block, index) => (
                    <TextareaControl
                        key={block.id}
                        label={formatLiveBlockLabel(block, index)}
                        help={formatLiveBlockHelp(block)}
                        rows={Math.min(12, Math.max(2, Math.ceil((block.text?.length || 0) / 65)))}
                        value={block.text ?? ''}
                        onChange={(value) => {
                            session.current.edit(block.id, value);
                            const activeEl =
                                document.activeElement?.tagName === 'TEXTAREA' ? document.activeElement : null;
                            updateLiveCursor(block, index, activeEl, false);
                        }}
                        onCompositionStart={() => session.current.compose(true)}
                        onCompositionEnd={() => session.current.compose(false)}
                        onFocus={(event) => updateLiveCursor(block, index, event.target, true)}
                        onSelect={(event) => updateLiveCursor(block, index, event.target, false)}
                        onKeyUp={(event) => updateLiveCursor(block, index, event.target, false)}
                        onClick={(event) => updateLiveCursor(block, index, event.target, false)}
                        __nextHasNoMarginBottom
                    />
                ))}
                {unsupported.length > 0 && (
                    <Notice status="info" isDismissible={false}>
                        <p>
                            {unsupported.length === 1
                                ? '1 block cannot be edited here and stays unchanged:'
                                : `${unsupported.length} blocks cannot be edited here and stay unchanged:`}
                        </p>
                        <ul>
                            {unsupported.map((item, idx) => (
                                <li key={`${item.index}-${item.blockName}-${idx}`}>
                                    <strong>{item.label}</strong> — {item.reason}
                                </li>
                            ))}
                        </ul>
                    </Notice>
                )}
                <Flex justify="flex-end" wrap gap={2}>
                    {unsupported.length > 0 && header.page?.canNativeEdit && (
                        <Button
                            variant="secondary"
                            onClick={() => {
                                if (session.current.dirty()) {
                                    ask(true);
                                    return;
                                }
                                close();
                                app.go('edit', id);
                            }}
                        >
                            Open block editor
                        </Button>
                    )}
                    <Button variant="primary" onClick={done}>
                        Done
                    </Button>
                </Flex>
            </Flex>
        </Modal>
    );
}

function Conflict() {
    const { app, close } = useWorkspace();
    const { path, base, state, session_id } = useContext(Collaboration);
    const snapshot = useResource(path + '/sync');
    useEffect(() => {
        send('request-draft-snapshot', {});
    }, []);
    const load = (data) => {
        base.current = Number(data.revision);
        send('apply-server-revision', { title: data.title, content: data.content, reload: true });
        close();
    };
    return (
        <FormDialog
            title="Review conflict"
            close={close}
            submit="Save my draft over the latest version"
            destructive
            disabled={!state.local || !snapshot.data}
            save={async () => {
                const result = await post(app, path + '/sync', {
                    base_revision: base.current,
                    title: state.local.title,
                    content: state.local.content,
                    force: true,
                    session_id,
                });
                load({ ...state.local, ...result });
            }}
        >
            {!snapshot.data ? (
                <Loading resource={snapshot} />
            ) : (
                <>
                    <h2>Latest version</h2>
                    <pre className="wm-revisions">{snapshot.data.content}</pre>
                    <h2>My draft</h2>
                    <pre className="wm-revisions">{state.local?.content}</pre>
                    <Button variant="secondary" onClick={() => load(snapshot.data)}>
                        Load latest version
                    </Button>
                </>
            )}
        </FormDialog>
    );
}

function Composer({ label, submit, scope = 'comment', autoFocus = false }) {
    const { id } = useContext(Collaboration);
    const [content, set] = useState('');
    const [mentions, select] = useState([]);
    const [match, search] = useState(null);
    const field = useRef(/** @type {HTMLDivElement | null} */ (null));
    const results = useResource(match && query('/sharing/mentions', { page_id: id, scope, q: match.query }), 0, 180);
    const { run, busy, error } = useSubmit();
    useEffect(() => {
        if (autoFocus) field.current?.querySelector('textarea')?.focus();
    }, [autoFocus]);
    const options = results.data
        ? [...(results.data.people || []), ...(results.data.pages || []), ...(results.data.dates || [])]
        : [];
    const choose = (item) => {
        const token = (item.type === 'person' ? '@' : '') + item.label + ' ';
        set(content.slice(0, match.start) + token + content.slice(match.end));
        if (!mentions.some((m) => m.type === item.type && (m.id || m.value) === (item.id || item.value)))
            select([...mentions, item]);
        search(null);
        field.current.querySelector('textarea').focus();
    };
    return (
        <Flex direction="column" expanded={false} justify="flex-start" align="stretch">
            <div ref={field}>
                <TextareaControl
                    label={label}
                    __nextHasNoMarginBottom
                    value={content}
                    placeholder="Type @ to mention a person, page or date"
                    onChange={(value) => {
                        set(value);
                        search(extractMentionQuery(value, /** @type {HTMLTextAreaElement} */ (field.current.querySelector('textarea')).selectionStart));
                    }}
                    onKeyDown={(event) => {
                        if (!options.length || event.isComposing) return;
                        if (event.key === 'ArrowDown') /** @type {HTMLElement | null} */ (field.current.querySelector('[role="menu"] button'))?.focus();
                        else if (event.key === 'Enter') choose(options[0]);
                        else if (event.key === 'Escape') search(null);
                        else return;
                        event.preventDefault();
                        event.stopPropagation();
                    }}
                />
                {options.length > 0 && (
                    <NavigableMenu orientation="vertical" aria-label="Mention suggestions">
                        {options.map((item) => (
                            <MenuItem
                                key={item.type + ':' + (item.id || item.value) + ':' + (item.hint || '')}
                                shortcut={item.hint || undefined}
                                onClick={() => choose(item)}
                            >
                                {item.label}
                            </MenuItem>
                        ))}
                    </NavigableMenu>
                )}
            </div>
            {mentions.map((item) => (
                <Button
                    key={item.type + (item.id || item.value)}
                    variant="tertiary"
                    onClick={() => select(mentions.filter((m) => m !== item))}
                >
                    Remove mention · {item.label}
                </Button>
            ))}
            {error && (
                <Notice status="error" isDismissible={false}>
                    {error}
                </Notice>
            )}
            <Button
                variant="primary"
                disabled={!content.trim() || busy}
                isBusy={busy}
                onClick={() =>
                    run(async () => {
                        const encoded = encodePageMentions(content, mentions);
                        const payloadMentions = mentions.map((m) =>
                            m.type === 'page' ? { type: 'page', id: m.id } : m
                        );
                        await submit({ content: encoded, mentions: payloadMentions });
                        set('');
                        select([]);
                        search(null);
                        field.current?.querySelector('textarea')?.focus();
                    })
                }
            >
                {label}
            </Button>
        </Flex>
    );
}

function Message({ item, scope, activeKey }) {
    return (
        <>
            <strong>{item.authorName}</strong> · {new Date(item.createdAt).toLocaleString()}
            <p>{item.content}</p>
            {item.mentions?.map((m, i) => (
                <span key={i}>{m.label} </span>
            ))}
            {item.replies?.map((reply) => {
                const replyKey = discussionItemKey(scope, reply.id);
                const focused = Boolean(activeKey && replyKey === activeKey);
                return (
                    <blockquote
                        key={reply.id}
                        data-wm-discussion-item={replyKey || undefined}
                        data-wm-discussion-scope={scope}
                        data-wm-thread-id={String(reply.id)}
                        tabIndex={focused ? -1 : undefined}
                        aria-current={focused ? 'true' : undefined}
                    >
                        <Message item={reply} scope={scope} activeKey={activeKey} />
                    </blockquote>
                );
            })}
        </>
    );
}

function Discuss({ target = null }) {
    const { app, close, route } = useWorkspace();
    const { path, details, anchor, locateInReader } = useContext(Collaboration);
    const [version, reload] = useState(0);
    const discussion = useResource(path + '/discussions', version);
    const [resolved, show] = useState(false);
    const [reply, respond] = useState(null);
    const [attach, check] = useState(!!anchor);
    const [forcedTab, setForcedTab] = useState(null);
    const [focusComposer, setFocusComposer] = useState(false);
    const [moderationNotice, setModerationNotice] = useState('');
    const { run, busy, error } = useSubmit();
    const panelRef = useRef(null);
    const focusedTarget = useRef(null);
    const data = discussion.data;
    const pageStatus = data?.postStatus || details.data?.page?.status || '';
    const readingText = route.view === 'read' ? collectDocumentText(document.querySelector('.wm-doc-body')).text : '';
    const resolvedTarget = data && target ? resolveDiscussionTarget(data, target) : null;
    const activeKey = resolvedTarget?.found ? resolvedTarget.targetKey : null;
    const initialTab = resolvedTarget?.allowed ? resolvedTarget.tab : 'comments';
    const save = async (targetPath, payload) => {
        const created = await post(app, path + '/' + targetPath, payload);
        if (targetPath === 'comments' && created?.status && created.status !== 'approve') {
            setModerationNotice('Your comment was submitted and is awaiting moderation.');
        } else if (targetPath === 'comments') {
            setModerationNotice('');
        }
        reload((n) => n + 1);
        respond(null);
        app.emit('pages-changed');
        const result = await app.api(path);
        details.update(() => result);
        return created;
    };
    useEffect(() => {
        if (!resolvedTarget?.found || !resolvedTarget.targetKey) return;
        if (resolvedTarget.showResolved && !resolved) {
            show(true);
            return;
        }
        if (focusedTarget.current === resolvedTarget.targetKey) return;
        let cancelled = false;
        if (focusDiscussionItem(panelRef.current, resolvedTarget.targetKey)) {
            focusedTarget.current = resolvedTarget.targetKey;
        }
        const frame = requestAnimationFrame(() => {
            if (cancelled || !panelRef.current) return;
            if (!panelRef.current.contains(document.activeElement)) {
                if (focusDiscussionItem(panelRef.current, resolvedTarget.targetKey)) {
                    focusedTarget.current = resolvedTarget.targetKey;
                }
            }
        });
        return () => {
            cancelled = true;
            cancelAnimationFrame(frame);
        };
    }, [resolvedTarget?.found, resolvedTarget?.targetKey, resolvedTarget?.showResolved, resolved, data]);
    return (
        <Modal title="Discuss" onRequestClose={close} size="medium" className="wm-discuss-modal">
            {error && (
                <Notice status="error" isDismissible={false}>
                    {error}
                </Notice>
            )}
            {resolvedTarget?.allowed && resolvedTarget.missing && (
                <Notice status="warning" isDismissible={false}>
                    {target?.scope === 'note'
                        ? 'The selected note is no longer available.'
                        : 'The selected comment is no longer available.'}
                </Notice>
            )}
            {!data ? (
                <Loading resource={discussion} />
            ) : (
                <div ref={panelRef}>
                    <TabPanel
                        key={forcedTab ? 'tab-' + forcedTab.seq : 'tab-0'}
                        initialTabName={forcedTab ? forcedTab.name : initialTab}
                        tabs={[
                            { name: 'comments', title: 'Comments' },
                            ...(data.canEdit ? [{ name: 'notes', title: 'Private notes' }] : []),
                        ]}
                    >
                        {({ name }) => {
                            const notes = name === 'notes';
                            const scope = notes ? 'note' : 'comment';
                            const items = notes
                                ? data.notes.filter((item) => (item.status === 'resolved') === resolved)
                                : data.comments;
                            const availability = notes
                                ? { canPost: true, canEnableComments: false, canSwitchToNotes: false, reason: '' }
                                : commentAvailability({
                                      commentsOpen: data.commentsOpen,
                                      canComment: data.canComment,
                                      canEdit: data.canEdit,
                                      postStatus: pageStatus,
                                      hasComments: items.length > 0,
                                  });
                            const canPost = availability.canPost;
                            return (
                                <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                                    {notes ? (
                                        <>
                                            <ToggleControl
                                                __nextHasNoMarginBottom
                                                label="Show resolved notes"
                                                checked={resolved}
                                                onChange={show}
                                            />
                                            {anchor && (
                                                <CheckboxControl
                                                    __nextHasNoMarginBottom
                                                    label={'Attach to “' + anchor.quote + '”'}
                                                    checked={attach}
                                                    onChange={check}
                                                />
                                            )}
                                        </>
                                    ) : (
                                        data.canEdit && (
                                            <ToggleControl
                                                __nextHasNoMarginBottom
                                                label="Allow comments"
                                                checked={data.commentsOpen}
                                                disabled={busy}
                                                onChange={(commentsOpen) =>
                                                    run(async () => {
                                                        await save('discussion-settings', { commentsOpen });
                                                        if (commentsOpen) setFocusComposer(true);
                                                    })
                                                }
                                            />
                                        )
                                    )}
                                    {!notes && moderationNotice && (
                                        <Notice status="info" isDismissible={false}>
                                            {moderationNotice}
                                        </Notice>
                                    )}
                                    {!notes && !canPost && availability.reason && (
                                        <>
                                            <Notice status="info" isDismissible={false}>
                                                {availability.reason}
                                            </Notice>
                                            {availability.canEnableComments && (
                                                <Flex justify="flex-start" wrap gap={2}>
                                                    <Button
                                                        variant="primary"
                                                        disabled={busy}
                                                        isBusy={busy}
                                                        onClick={() =>
                                                            run(async () => {
                                                                await save('discussion-settings', {
                                                                    commentsOpen: true,
                                                                });
                                                                setFocusComposer(true);
                                                            })
                                                        }
                                                    >
                                                        Enable comments
                                                    </Button>
                                                    {availability.canSwitchToNotes && !items.length && (
                                                        <Button
                                                            variant="secondary"
                                                            disabled={busy}
                                                            onClick={() =>
                                                                setForcedTab((prev) => ({
                                                                    name: 'notes',
                                                                    seq: (prev?.seq || 0) + 1,
                                                                }))
                                                            }
                                                        >
                                                            Open private notes
                                                        </Button>
                                                    )}
                                                </Flex>
                                            )}
                                        </>
                                    )}
                                    {canPost && (
                                        <Composer
                                            key={name}
                                            scope={scope}
                                            autoFocus={!notes && focusComposer}
                                            label={notes ? 'Add note' : 'Post comment'}
                                            submit={(payload) =>
                                                save(name, {
                                                    ...payload,
                                                    ...(notes ? { anchor: attach ? anchor : null } : { parent_id: 0 }),
                                                })
                                            }
                                        />
                                    )}
                                    {!items.length && (notes || canPost) && <p>No {name} yet.</p>}
                                    {items.map((item) => {
                                        const liveResolution =
                                            notes && item.anchor?.quote && route.view === 'read'
                                                ? resolveQuoteAnchor({ text: readingText, anchor: item.anchor })
                                                : null;
                                        const anchorAction =
                                            notes && item.anchor?.quote
                                                ? describeAnchorAction({
                                                      view: route.view,
                                                      canEdit: data.canEdit,
                                                      anchor: item.anchor,
                                                      liveResolution,
                                                  })
                                                : null;
                                        const itemKey = discussionItemKey(scope, item.id);
                                        const focused = Boolean(activeKey && itemKey === activeKey);
                                        return (
                                            <div
                                                key={item.id}
                                                data-wm-discussion-item={itemKey || undefined}
                                                data-wm-discussion-scope={scope}
                                                data-wm-thread-id={String(item.id)}
                                                tabIndex={focused ? -1 : undefined}
                                                aria-current={focused ? 'true' : undefined}
                                            >
                                                {item.anchor?.quote && (
                                                    <blockquote>
                                                        {item.anchor.quote}
                                                        {anchorAction?.kind === 'orphaned' || anchorAction?.kind === 'ambiguous'
                                                            ? anchorAction.label
                                                            : anchorAction?.kind === 'editor' ? (
                                                                  <>
                                                                      {' '}
                                                                      <Button
                                                                          variant="link"
                                                                          onClick={() => send('focus-block', item.anchor)}
                                                                      >
                                                                          {anchorAction.label}
                                                                      </Button>
                                                                  </>
                                                              ) : (
                                                                  anchorAction?.kind === 'reader' && (
                                                                      <>
                                                                          {' '}
                                                                          <Button
                                                                              variant="link"
                                                                              aria-label={anchorAction.ariaLabel}
                                                                              onClick={() => locateInReader(item.anchor)}
                                                                          >
                                                                              {anchorAction.label}
                                                                          </Button>
                                                                      </>
                                                                  )
                                                              )}
                                                    </blockquote>
                                                )}
                                                <Message item={item} scope={scope} activeKey={activeKey} />
                                                {canPost && (
                                                    <Button
                                                        variant="tertiary"
                                                        onClick={() => respond(reply === item ? null : item)}
                                                    >
                                                        Reply
                                                    </Button>
                                                )}
                                                {notes && (
                                                    <Button
                                                        variant="tertiary"
                                                        onClick={() =>
                                                            run(() =>
                                                                save('notes/' + item.id + '/status', {
                                                                    status: resolved ? 'open' : 'resolved',
                                                                })
                                                            )
                                                        }
                                                    >
                                                        {resolved ? 'Reopen' : 'Resolve'}
                                                    </Button>
                                                )}
                                                {canPost && reply === item && (
                                                    <Composer
                                                        scope={scope}
                                                        label="Send reply"
                                                        submit={(payload) =>
                                                            notes
                                                                ? save('notes/' + item.id + '/replies', payload)
                                                                : save('comments', { ...payload, parent_id: item.id })
                                                        }
                                                    />
                                                )}
                                            </div>
                                        );
                                    })}
                                </Flex>
                            );
                        }}
                    </TabPanel>
                </div>
            )}
        </Modal>
    );
}
