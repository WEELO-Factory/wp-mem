import { useEffect, useLayoutEffect, useRef, useState } from '@wordpress/element';
import { Button, Flex, MenuItem, Notice, SearchControl, TextControl, TextareaControl } from '@wordpress/components';
import { chevronDown, chevronUp, closeSmall, external, page as pageIcon, search } from '@wordpress/icons';
import { useWorkspace, useResource, useEvent, Loading, FormDialog, post } from './ui.jsx';
import {
    documentRoute,
    sanitizeHtmlToFragment,
    stepMatchIndex,
    isSafeSameOriginUrl,
    highlightMatches,
    clearHighlights,
    captureFindContext,
    restoreFindContext,
    parseDocumentAnchor,
    findAnchorTarget,
} from './document.mjs';
import { EmbeddedDatabases, RecordProperties } from './databases.jsx';
import { useResharingSummary } from './sharing.jsx';
import { ResharingStatus } from './resharing.jsx';
import { NewPageAudienceBar } from './initial-access.jsx';

function Find({ target, inputRef, contentVersion, close }) {
    const [q, set] = useState('');
    const [matches, show] = useState([]);
    const [current, select] = useState(null);
    const field = useRef();
    useLayoutEffect(() => {
        const input = inputRef?.current || field.current?.querySelector('input');
        input?.focus({ preventScroll: true });
    }, [inputRef]);
    useLayoutEffect(() => {
        const marks = highlightMatches(target.current, q);
        show(marks);
        select(marks.length ? 0 : null);
        return () => clearHighlights(marks);
    }, [q, target, contentVersion]);
    useLayoutEffect(() => {
        const mark = matches[current];
        if (!mark) return;
        mark.setAttribute('aria-current', 'true');
        mark.scrollIntoView({ block: 'center' });
        return () => mark.removeAttribute('aria-current');
    }, [matches, current]);
    const step = (direction) => select(stepMatchIndex(matches.length, current, direction));
    const countLabel = `${current === null ? 0 : current + 1} / ${matches.length}`;
    const noMatches = Boolean(q) && matches.length === 0;
    return (
        <Flex
            ref={field}
            className="wm-find"
            role="search"
            aria-label="Find in page"
            onKeyDown={(e) => {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();
                    close();
                    return;
                }
                if (e.key === 'Enter' && !e.isComposing && e.target?.tagName === 'INPUT') {
                    e.preventDefault();
                    step(e.shiftKey ? 'previous' : 'next');
                }
            }}
        >
            <SearchControl ref={inputRef} label="Find in page" value={q} onChange={set} __nextHasNoMarginBottom />
            <span role="status" aria-label={noMatches ? `No matches (${countLabel})` : undefined}>
                {countLabel}
            </span>
            <Button label="Previous match" icon={chevronUp} onClick={() => step('previous')} />
            <Button label="Next match" icon={chevronDown} onClick={() => step('next')} />
            <Button label="Close find" icon={closeSmall} onClick={close} />
        </Flex>
    );
}

function Reader({ page }) {
    const { app, route, setHeader } = useWorkspace();
    const resharing = useResharingSummary();
    const [find, showFind] = useState(false);
    const [embeds, setEmbeds] = useState([]);
    const article = useRef();
    const body = useRef();
    const scrolled = useRef('');
    const findInput = useRef();
    const findOpenRef = useRef(false);
    const findSnapshotRef = useRef(null);
    const preCaptureRef = useRef(null);
    const pendingRestoreRef = useRef(null);
    const pageIdRef = useRef(page.id);

    const focusFindInput = () => {
        const input = findInput.current || article.current?.querySelector('.wm-find input');
        if (!input) return;
        input.focus({ preventScroll: true });
        input.select?.();
    };

    const openFind = (trigger = null, captured = null) => {
        if (findOpenRef.current) {
            focusFindInput();
            return;
        }
        findSnapshotRef.current =
            captured && captured.pageId === pageIdRef.current
                ? captured
                : captureFindContext({
                      root: body.current,
                      scope: article.current,
                      doc: document,
                      win: window,
                      pageId: pageIdRef.current,
                      trigger,
                      fallbackFocus: trigger ? document.getElementById('wm-page-options') : null,
                  });
        pendingRestoreRef.current = null;
        findOpenRef.current = true;
        showFind(true);
    };

    const closeFind = () => {
        preCaptureRef.current = null;
        pendingRestoreRef.current = findSnapshotRef.current;
        findSnapshotRef.current = null;
        findOpenRef.current = false;
        showFind(false);
    };

    useLayoutEffect(() => {
        const pageChanged = pageIdRef.current !== page.id;
        pageIdRef.current = page.id;
        if (pageChanged) {
            findSnapshotRef.current = null;
            preCaptureRef.current = null;
            pendingRestoreRef.current = null;
            if (findOpenRef.current) {
                findOpenRef.current = false;
                showFind(false);
            }
        }
        setHeader({
            ...page,
            page,
            actions: (
                <>
                    <Button
                        icon={search}
                        label="Find in page"
                        onMouseDown={(event) => {
                            if (findOpenRef.current) return;
                            preCaptureRef.current = captureFindContext({
                                root: body.current,
                                scope: article.current,
                                doc: document,
                                win: window,
                                pageId: pageIdRef.current,
                                trigger: event.currentTarget,
                                fallbackFocus: document.getElementById('wm-page-options'),
                            });
                        }}
                        onClick={(event) => {
                            const pre = preCaptureRef.current;
                            preCaptureRef.current = null;
                            openFind(event.currentTarget, event.detail > 0 ? pre : null);
                        }}
                    />
                    {app.config.canCreate && page.postType === 'page' && (
                        <Button variant="secondary" onClick={() => app.go('new', page.id)}>
                            New subpage
                        </Button>
                    )}
                    {page.canEdit && (
                        <Button variant="primary" onClick={() => app.go('edit', page.id)}>
                            Edit
                        </Button>
                    )}
                </>
            ),
        });
        const { fragment } = sanitizeHtmlToFragment(page.html, document);
        for (const task of fragment.querySelectorAll('[data-wp-mem-checklist]')) {
            if (!page.canEdit || Number(task.dataset.postId) !== Number(page.id)) {
                task.dataset.editable = 'false';
                for (const input of task.querySelectorAll('input')) input.disabled = true;
            }
        }
        body.current.replaceChildren(fragment);
        const containers = Array.from(body.current.querySelectorAll('[data-wp-mem-embed-db]'));
        for (const target of containers) target.replaceChildren();
        setEmbeds(containers);
        document.dispatchEvent(new CustomEvent('wp-mem:document-rendered'));
        const anchorKey =
            route.anchor && Number(route.id) === Number(page.id)
                ? `${route.generation || 0}:${page.id}:${route.anchor}`
                : '';
        if (anchorKey && scrolled.current !== anchorKey) {
            scrolled.current = anchorKey;
            findAnchorTarget(body.current, route.anchor)?.scrollIntoView({ block: 'start' });
        }
        const keydown = (event) => {
            if (
                (event.metaKey || event.ctrlKey) &&
                !event.altKey &&
                !event.shiftKey &&
                event.key.toLowerCase() === 'f' &&
                !document.querySelector('[role="dialog"]')
            ) {
                event.preventDefault();
                preCaptureRef.current = null;
                openFind(null, null);
            }
        };
        document.addEventListener('keydown', keydown);
        return () => document.removeEventListener('keydown', keydown);
    }, [page, route.anchor, route.generation, route.id]);
    useLayoutEffect(() => {
        if (find || !pendingRestoreRef.current) return;
        const snapshot = pendingRestoreRef.current;
        pendingRestoreRef.current = null;
        restoreFindContext(snapshot, {
            root: body.current,
            scope: article.current,
            doc: document,
            win: window,
            pageId: page.id,
        });
    }, [find, page.id]);
    useEffect(() => {
        return () => {
            findOpenRef.current = false;
            findSnapshotRef.current = null;
            preCaptureRef.current = null;
            pendingRestoreRef.current = null;
        };
    }, []);
    return (
        <article className="wm-screen" ref={article}>
            {find && <Find target={body} inputRef={findInput} contentVersion={embeds} close={closeFind} />}
            <h1>{page.title || '(Untitled)'}</h1>
            <p>
                {[page.postType === 'post' && 'Post', page.statusLabel, page.authorName, page.modifiedFormatted]
                    .filter(Boolean)
                    .join(' · ')}
            </p>
            <ResharingStatus resharing={resharing} />
            {page.postType !== 'post' && <RecordProperties page={page} />}
            <div
                className="wm-doc-body wp-mem-reading-content"
                ref={body}
                onClick={(event) => {
                    const href = event.target.closest('a')?.getAttribute('href');
                    const anchor = parseDocumentAnchor(href);
                    if (!anchor) return;
                    event.preventDefault();
                    findAnchorTarget(body.current, anchor)?.scrollIntoView({ block: 'start' });
                }}
            />
            {!page.html && <p>This {page.postType === 'post' ? 'post' : 'page'} has no content yet.</p>}
            <EmbeddedDatabases elements={embeds} />
            {page.children?.length > 0 && (
                <section>
                    <h2>Subpages</h2>
                    {page.children.map((child) => (
                        <MenuItem key={child.id} icon={pageIcon} onClick={() => app.go('read', child.id)}>
                            {child.title || '(Untitled)'}
                        </MenuItem>
                    ))}
                </section>
            )}
        </article>
    );
}

function Editor({ initial }) {
    const { app, setHeader } = useWorkspace();
    const isPost = initial.postType === 'post';
    const [page, setPage] = useState(initial);
    const [state, update] = useState({
        title: initial.title || '',
        content: initial.rawContent || '',
        dirty: false,
    });
    const [discard, confirm] = useState(false);
    const [keepPrivate, setKeepPrivate] = useState(false);
    const [previewParentId, setPreviewParentId] = useState(Number(initial.parentId || 0));
    const [audiencePreview, setAudiencePreview] = useState(initial.initialAccessPreview || null);
    const keepPrivateRef = useRef(false);
    const pending = useRef(null);
    const iframe = useRef();
    const send = (command, extra = {}) =>
        iframe.current?.contentWindow?.postMessage({ type: 'wp-mem:workspace', command, ...extra }, location.origin);
    const togglePrivate = (value) => {
        const next = Boolean(value);
        keepPrivateRef.current = next;
        setKeepPrivate(next);
        send('set-initial-private', { value: next });
    };
    const finish = (leave) => {
        if (leave) send('allow-unload');
        pending.current?.(leave);
        pending.current = null;
        confirm(false);
    };
    useEffect(() => {
        const off = app.guard(() => {
            if (!state.dirty) return true;
            pending.current?.(false);
            confirm(true);
            return new Promise((resolve) => {
                pending.current = resolve;
            });
        });
        const warn = (event) => {
            if (state.dirty) {
                event.preventDefault();
                event.returnValue = '';
            }
        };
        window.addEventListener('beforeunload', warn);
        return () => {
            off();
            window.removeEventListener('beforeunload', warn);
        };
    }, [state.dirty]);
    useEffect(() => {
        if (isPost || page.id) return;
        let active = true;
        app.api('/initial-access/preview?parentId=' + previewParentId)
            .then((result) => {
                if (active) setAudiencePreview(result);
            })
            .catch(() => {});
        return () => {
            active = false;
        };
    }, [isPost, page.id, previewParentId]);
    useEffect(() => {
        let active = true;
        let refreshId = 0;
        const receive = (event) => {
            if (
                event.origin !== location.origin ||
                !iframe.current ||
                event.source !== iframe.current.contentWindow
            )
                return;
            const msg = event.data;
            if (msg?.type !== 'wp-mem:editor') return;
            if (msg.event === 'ready' && keepPrivateRef.current) {
                send('set-initial-private', { value: true });
            }
            if (!isPost && !initial.id && typeof msg.parent === 'number' && Number.isFinite(msg.parent)) {
                setPreviewParentId(msg.parent);
            }
            update((s) => ({
                ...s,
                title: msg.title ?? s.title,
                dirty: Boolean(msg.isDirty),
                saving: Boolean(msg.isSaving),
            }));
            const id = Number(msg.postId || initial.id);
            if (msg.event === 'saved' && id > 0) {
                app.saved(id);
                app.emit('pages-changed');
                app.notice(isPost ? 'Post saved.' : 'Page saved.', 'success');
                const version = ++refreshId;
                app.api('/document/' + id)
                    .then((data) => {
                        if (active && refreshId === version) setPage(data);
                    })
                    .catch((e) => app.notice(e.message, 'error'));
            }
        };
        window.addEventListener('message', receive);
        return () => {
            active = false;
            window.removeEventListener('message', receive);
        };
    }, []);
    const save = async () => {
        if (initial.editUrl) return send('save');
        update((s) => ({ ...s, saving: true }));
        try {
            const saved = await post(app, '/document/' + page.id, { title: state.title, content: state.content });
            setPage(saved);
            update((s) => ({ ...s, dirty: false }));
            app.emit('pages-changed');
            app.notice(isPost ? 'Post saved.' : 'Page saved.', 'success');
        } catch (e) {
            app.notice(e.message, 'error');
        } finally {
            update((s) => ({ ...s, saving: false }));
        }
    };
    useLayoutEffect(() => {
        setHeader({
            title: (state.title || (isPost ? 'New post' : 'New page')) + (state.dirty ? ' *' : ''),
            ancestors: page.ancestors,
            page: page.id ? page : null,
            actions: (
                <>
                    {page.id && (
                        <Button variant="tertiary" onClick={() => app.go('read', page.id)}>
                            Read
                        </Button>
                    )}
                    {isSafeSameOriginUrl(page.nativeEditUrl, location.origin) && (
                        <Button
                            icon={external}
                            label="Open native editor"
                            target="_blank"
                            rel="noopener"
                            href={page.nativeEditUrl}
                        />
                    )}
                    <Button variant="primary" disabled={state.saving} isBusy={state.saving} onClick={save}>
                        Save
                    </Button>
                </>
            ),
        });
    }, [state, page]);
    const edit = (key) => (value) => update((s) => ({ ...s, [key]: value, dirty: true }));
    return (
        <>
            {discard && (
                <FormDialog
                    title="Discard unsaved changes?"
                    submit="Discard"
                    destructive
                    close={() => finish(false)}
                    save={() => finish(true)}
                >
                    Your unsaved changes will be lost.
                </FormDialog>
            )}
            {!isPost && !page.id && audiencePreview && (
                <NewPageAudienceBar
                    preview={audiencePreview}
                    keepPrivate={keepPrivate}
                    onTogglePrivate={togglePrivate}
                />
            )}
            {initial.editUrl ? (
                <iframe className="wm-editor" ref={iframe} title="WordPress block editor" src={initial.editUrl} />
            ) : (
                <Flex
                    direction="column"
                    expanded={false}
                    justify="flex-start"
                    align="stretch"
                    className="wm-screen"
                >
                    <TextControl
                        label="Title"
                        value={state.title}
                        onChange={edit('title')}
                        disabled={state.saving}
                        __next40pxDefaultSize
                        __nextHasNoMarginBottom
                    />
                    <TextareaControl
                        label="Content"
                        rows={20}
                        value={state.content}
                        onChange={edit('content')}
                        disabled={state.saving}
                        __nextHasNoMarginBottom
                    />
                </Flex>
            )}
        </>
    );
}

export function Document() {
    const { app, route } = useWorkspace();
    const [initialRoute] = useState(route);
    const creating = initialRoute.view === 'new' || initialRoute.view === 'new-post';
    const createQuery =
        initialRoute.view === 'new-post' ? '?postType=post' : initialRoute.id ? '?parent=' + initialRoute.id : '';
    const result = useResource('/document/' + (creating ? 'new' + createQuery : initialRoute.id));
    useEvent('document-changed', result.retry);
    const data = result.data;
    const mode = documentRoute({
        pageId: data?.id,
        canRead: Boolean(data?.id),
        canEdit: data?.canEdit,
        mode: initialRoute.view,
    });
    useEffect(() => {
        if (initialRoute.view === 'edit' && mode.view === 'read') app.go('read', initialRoute.id);
    }, [mode.view]);
    if (!data) return <Loading resource={result} />;
    if (!creating && mode.view === 'read') return <Reader page={data} />;
    if (
        (creating ? data.canCreate && data.editUrl : mode.view === 'edit') &&
        (!data.editUrl || isSafeSameOriginUrl(data.editUrl, location.origin))
    )
        return <Editor initial={data} />;
    return (
        <Notice status="error" isDismissible={false}>
            This editor is unavailable.
        </Notice>
    );
}
