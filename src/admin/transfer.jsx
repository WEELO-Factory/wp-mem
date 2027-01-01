import { useLayoutEffect, useRef, useState } from '@wordpress/element';
import {
    Button,
    CheckboxControl,
    TextareaControl,
    DropdownMenu,
    Flex,
    FormFileUpload,
    Modal,
    Notice,
    SelectControl,
    Spinner,
    TextControl,
} from '@wordpress/components';
import { moreVertical } from '@wordpress/icons';
import { FormDialog, Loading, post, query, useResource, useSubmit, useWorkspace } from './ui.jsx';
import {
    CSV_FIELD_TYPES,
    MAX_TEXT_BYTES,
    MAX_ZIP_BYTES,
    collectCsvPreservationWarnings,
    formatByteSize,
    importKind,
    parseCsvPreview,
    sanitizePreviewFragment,
    triggerFileDownload,
    validateCsvCells,
} from './transfer.mjs';
import { canConfigureWikiRoot } from './wiki.mjs';
import { compactActionLabel } from './responsive.mjs';

const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
const PREVIEW_MESSAGE_LIMIT = 10;
/**
 * @param {{ onAction?: () => void }} [props]
 */
export function TransferActions({ onAction } = {}) {
    const {
        app,
        compact,
        header: { page, database },
        open,
    } = useWorkspace();
    const download = async (path) => {
        try {
            const result = await app.api('/transfer/export/' + path);
            if (!result.filename || typeof result.content !== 'string') throw new Error('Empty download.');
            triggerFileDownload(result.filename, result.mimeType, result.content);
        } catch (e) {
            app.notice(e.message, 'error');
        }
    };
    const run = (action) => () => {
        if (onAction) {
            document.getElementById('wm-page-options')?.focus();
            onAction();
        }
        action();
    };
    const label = database ? 'Export' : 'Export and history';
    const controls = database
        ? [
              { title: 'Export database CSV', onClick: run(() => download('database/' + database.id)) },
              {
                  title: 'Export filtered CSV',
                  onClick: run(() =>
                      download(query('database/' + database.id, { query: JSON.stringify(database.query) }))
                  ),
              },
          ]
        : [
              { title: 'Export Markdown', onClick: run(() => download('page/' + page.id + '?format=markdown')) },
              { title: 'Export HTML', onClick: run(() => download('page/' + page.id + '?format=html')) },
              ...(page.postType === 'page' && !page.isRecord && canConfigureWikiRoot(app.config) && page.canEdit
                  ? [{ title: 'Wiki setup', onClick: run(() => app.go('wiki')) }]
                  : []),
              ...(page.canNativeEdit ? [{ title: 'Version history', onClick: run(() => open('history')) }] : []),
              ...(page.canDelete ? [{ title: 'Move to trash', onClick: run(() => open('trash-page')) }] : []),
          ];
    return (
        <DropdownMenu
            icon={moreVertical}
            label={label}
            text={compactActionLabel(compact, label)}
            toggleProps={compact ? { showTooltip: false } : undefined}
            popoverProps={compact ? { placement: 'bottom-end', shift: true } : undefined}
            controls={controls}
        />
    );
}

export function Transfer() {
    const {
        app,
        dialog,
        header: { page },
        close,
    } = useWorkspace();
    if (dialog === 'import') return <Import />;
    if (dialog === 'trash') return <Trash />;
    if (!page) return null;
    if (dialog === 'history') return <History page={page} />;
    if (dialog === 'trash-page')
        return (
            <FormDialog
                title="Move to trash?"
                close={close}
                submit="Move to trash"
                destructive
                save={async () => {
                    if (!(await app.go('home'))) return;
                    try {
                        await post(app, '/transfer/trash/' + page.id);
                        app.emit('pages-changed');
                        app.notice('Moved to trash.', 'success');
                    } catch (e) {
                        app.notice(e.message, 'error');
                    }
                }}
            >
                Move “{page.title}” to the WordPress trash?
            </FormDialog>
        );
    return null;
}

function Messages({ messages = [], limit = 0, label = 'conversion warnings', status = 'warning' }) {
    const [expanded, setExpanded] = useState(false);
    if (!messages.length) return null;
    const total = messages.length;
    const capped = limit > 0 && !expanded && total > limit;
    const visible = capped ? messages.slice(0, limit) : messages;
    const omitted = total - visible.length;
    return (
        <>
            {limit > 0 && (
                <Flex justify="space-between" align="center" wrap>
                    <p>
                        {total} {total === 1 ? label.replace(/s$/, '') : label}
                        {omitted > 0 ? ` (showing first ${visible.length}; ${omitted} more omitted)` : ''}
                    </p>
                    {total > limit && (
                        <Button variant="link" onClick={() => setExpanded((prev) => !prev)}>
                            {expanded ? `Show first ${limit}` : `Show all ${total}`}
                        </Button>
                    )}
                </Flex>
            )}
            {visible.map((message, i) => (
                <Notice key={i} status={status} isDismissible={false}>
                    {message.row && 'Row ' + message.row + ' · '}
                    {message.path && <strong>{message.path} </strong>}
                    {message.column && message.column + ' '}
                    {message.message || String(message)}
                    {message.count && <small> ({message.code} × {message.count})</small>}
                </Notice>
            ))}
        </>
    );
}

function ArchiveSummary({ data }) {
    const { totals, report } = data;
    if (!totals || !report) return null;
    const groups = [
        ['Page', data.pages.map(item => item.path)],
        ['Database', data.databases.map(item => item.path)],
        ['Record', report.records],
        ['Attachment', data.assets.map(item => item.path)],
    ];
    return (
        <>
            <p>
                {totals.pages} pages · {totals.databases} databases · {totals.attachments} attachments ·{' '}
                {totals.records} records · {totals.rejected} rejected rows
            </p>
            <ul>
                {groups.flatMap(([kind, paths]) => paths.map((path) => (
                    <li key={kind + path}>{kind} · <span>{path}</span></li>
                )))}
            </ul>
        </>
    );
}

function ArchiveSettings({ preview, config, update, refresh, dirty, busy }) {
    const { roots, audience, access, notice, coverage } = preview.report;
    const settings = config.value;
    const editingJson = config.manual;
    const included = settings.roots || roots.filter(root => root.available).map(root => root.path);
    const change = (patch) => update({ ...settings, ...patch });
    return (
        <fieldset disabled={busy}>
            <legend>Review this archive</legend>
            <p>{notice}</p>
            <fieldset disabled={editingJson}>
                {roots.map(({ path, available, kind }) => (
                    <CheckboxControl
                        key={path}
                        label={'Include ' + path + (kind === 'expected' ? '' : ' (' + kind + ')')}
                        checked={available && included.includes(path)}
                        disabled={!available}
                        onChange={(checked) => change({ roots: checked ? [...included, path] : included.filter(p => p !== path) })}
                    />
                ))}
                {Object.entries(coverage).map(([id, state]) => <p key={id}>{id} · {String(state)}</p>)}
                <SelectControl
                    {...sizes}
                    label="Destination"
                    value={settings.audience || 'standard'}
                    options={[
                        { label: 'Use WordPress defaults', value: 'standard' },
                        { label: 'Save everything as drafts', value: 'draft' },
                    ]}
                    onChange={(audience) => change({ audience })}
                />
                <p>Pages · {audience.pages} / Database definitions · {audience.databases} / Records · {audience.records}</p>
                <p>{access}</p>
                {preview.databases.map(db => {
                    const current = settings.databases?.[db.path] || {};
                    const fields = current.fields || {};
                    const setField = (name, value) => {
                        const next = { ...fields };
                        if (value) next[name] = value;
                        else delete next[name];
                        change({ databases: { ...settings.databases, [db.path]: { ...current, fields: next } } });
                    };
                    return (
                        <details key={db.path}>
                            <summary>Map {db.title} · {db.rowCount} records</summary>
                            <p>{db.path}</p>
                            <p>{db.view.origin === 'generated' ? 'Generated view in CSV order' : 'Imported view'} · {db.view.name}</p>
                            {db.sourceSettings && <pre>{db.sourceSettings}</pre>}
                            {db.columns.map((name, index) => {
                                const field = db.fields[name];
                                const value = fields[name]?.type || fields[name] || '';
                                const choices = index ? [...CSV_FIELD_TYPES, 'status', 'tags'] : CSV_FIELD_TYPES;
                                return (
                                    <SelectControl
                                        key={name}
                                        {...sizes}
                                        label={name + (field.format ? ' · ' + field.format : '')}
                                        value={value}
                                        options={[{ value: '', label: 'Automatic (' + field.type + ')' }, ...choices.map(type => ({ value: type, label: type }))]}
                                        onChange={(type) => setField(name, type)}
                                    />
                                );
                            })}
                        </details>
                    );
                })}
            </fieldset>
            {editingJson && <p>Update the preview to use your JSON settings with the controls above.</p>}
            <details>
                <summary>Source metadata and advanced mappings</summary>
                <TextareaControl
                    label="Notion settings (JSON)"
                    help={'Use metadata and inventory keyed by Notion ID. For comma-separated tags, confirm each split with a mapping such as {"type":"tags","values":{"A, B":["A","B"]}}.'}
                    rows={9}
                    value={config.text}
                    onChange={text => update(null, text)}
                />
            </details>
            {dirty && <Button variant="secondary" disabled={busy} onClick={refresh}>Update preview</Button>}
        </fieldset>
    );
}

function Preview({ preview, csv, types, change }) {
    const content = useRef(/** @type {HTMLDivElement | null} */ (null));
    useLayoutEffect(() => {
        if (content.current) content.current.replaceChildren(sanitizePreviewFragment(preview.previewHtml));
    }, [preview]);
    if (csv) {
        const errors = validateCsvCells(csv.headers, csv.rows, types);
        const preservationWarnings = collectCsvPreservationWarnings(csv.headers, csv.rows, types);
        return (
            <>
                <p>{preview.totalRows} rows</p>
                <div className="wm-import-preview">
                    <table className="widefat striped">
                        <thead>
                            <tr>
                                {preview.headers.map((name) => (
                                    <th key={name}>
                                        <SelectControl
                                            {...sizes}
                                            label={name}
                                            value={types[name] || 'text'}
                                            options={CSV_FIELD_TYPES.map((value) => ({ value, label: value }))}
                                            onChange={(value) => change({ ...types, [name]: value })}
                                        />
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {preview.sampleRows.map((sample, i) => (
                                <tr key={i}>
                                    {preview.headers.map((name) => (
                                        <td key={name}>{sample[name]}</td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Messages messages={errors} limit={PREVIEW_MESSAGE_LIMIT} label="conversion warnings" />
                <Messages
                    messages={preservationWarnings}
                    limit={PREVIEW_MESSAGE_LIMIT}
                    label="value preservation notes"
                    status="info"
                />
            </>
        );
    }
    if (preview.pages)
        return (
            <>
                <ArchiveSummary data={preview} />
                {preview.canUploadFiles === false && (
                    <Notice status="warning" isDismissible={false}>
                        Attachments cannot be imported with this account.
                    </Notice>
                )}
                <Messages messages={preview.warnings} limit={PREVIEW_MESSAGE_LIMIT} label="warnings" />
            </>
        );
    return (
        <>
            <div ref={content} />
            <Messages messages={preview.warnings} limit={PREVIEW_MESSAGE_LIMIT} label="conversion warnings" />
        </>
    );
}

function Import() {
    const { app, close } = useWorkspace();
    const { run, busy, error } = useSubmit();
    const [source, set] = useState(null);
    const [title, rename] = useState('');
    const [types, change] = useState(/** @type {Record<string, any>} */ ({}));
    const [result, report] = useState(null);
    const [config, configure] = useState({ value: {}, text: '{}', dirty: false, manual: false });
    const upload = (action, file, options = '{}') => {
        const body = new FormData();
        body.append('file', file, file.name);
        body.append('notionOptions', options);
        return app.api('/transfer/' + action, { method: 'POST', body });
    };
    const preview = (file) =>
        run(async () => {
            if (!file) return;
            set(null);
            configure({ value: {}, text: '{}', dirty: false, manual: false });
            const kind = importKind({ filename: file.name });
            if (!kind) throw new Error('Choose a Markdown, text, CSV or Notion ZIP file.');
            const max = kind === 'zip' ? MAX_ZIP_BYTES : MAX_TEXT_BYTES;
            if (file.size > max) throw new Error('Choose a file smaller than ' + formatByteSize(max) + '.');
            const content = kind === 'zip' ? null : await file.text();
            if (content?.includes('\0')) throw new Error('Binary content cannot be imported as text.');
            const csv = kind === 'csv' ? parseCsvPreview(content, 10) : null;
            if (csv?.error) throw new Error(csv.error);
            const data =
                kind === 'zip'
                    ? await upload('preview', file)
                    : await post(app, '/transfer/preview', { filename: file.name, content });
            set({ file, kind, content, preview: data, csv });
            rename(data.title || file.name.replace(/\.[^.]+$/, ''));
            change(data.inferredTypes || csv?.inferredTypes || {});
        });
    const update = (value, text = JSON.stringify(value, null, 2)) => {
        configure({ value: value || config.value, text, dirty: true, manual: !value });
    };
    const refresh = () => run(async () => {
        const value = JSON.parse(config.text);
        if (!value || Array.isArray(value) || typeof value !== 'object') throw new Error('Use a JSON object for Notion settings.');
        const data = await upload('preview', source.file, config.text);
        configure({ value, text: config.text, dirty: false, manual: false });
        set({ ...source, preview: data });
    });
    const save = async () => {
        if (config.dirty) throw new Error('Review your updated preview before importing.');
        const { file, kind, content } = source;
        const response =
            kind === 'zip'
                ? await upload('import', file, config.text)
                : await post(app, '/transfer/import', { filename: file.name, title, content, columnTypes: types });
        report(response);
        app.emit('pages-changed');
    };
    if (result)
        return (
            <Modal title="Import complete" onRequestClose={close}>
                <ArchiveSummary data={result} />
                {result.importedCount != null && (
                    <p>
                        {result.importedCount} imported · {result.rejectedCount} rejected
                    </p>
                )}
                {[...(result.pages || []), result.page].filter(Boolean).map((item) => (
                    <Button key={item.id} variant="link" onClick={() => app.go('read', item.id)}>
                        {item.title}
                    </Button>
                ))}
                {[...(result.databases || []), result.database].filter(Boolean).map((item) => (
                    <Button key={item.id} variant="link" onClick={() => app.go('database', item.id)}>
                        {item.title}
                    </Button>
                ))}
                <Messages messages={result.errors} limit={PREVIEW_MESSAGE_LIMIT} label="conversion warnings" />
                <Messages messages={result.warnings} limit={PREVIEW_MESSAGE_LIMIT} label="warnings" />
            </Modal>
        );
    return (
        <FormDialog
            title="Import"
            close={close}
            save={save}
            submit="Import"
            disabled={!source || busy || config.dirty}
            size="medium"
        >
            <FormFileUpload
                variant="secondary"
                accept=".zip,.txt,.csv,.md,.markdown"
                disabled={busy}
                onChange={(event) => preview(event.target.files[0])}
            >
                Choose file
            </FormFileUpload>
            {busy && <Spinner />}
            {error && (
                <Notice isDismissible={false} status="error">
                    {error}
                </Notice>
            )}
            {source && (
                <>
                    <span>
                        {source.file.name} · {formatByteSize(source.file.size)}
                    </span>
                    {source.kind !== 'zip' && (
                        <TextControl {...sizes} label="Title" value={title} onChange={rename} />
                    )}
                    {source.preview.report && (
                        <ArchiveSettings preview={source.preview} config={config} update={update} refresh={refresh} dirty={config.dirty} busy={busy} />
                    )}
                    <Preview {...source} types={types} change={change} />
                </>
            )}
        </FormDialog>
    );
}

function Trash() {
    const { app, close } = useWorkspace();
    const trash = useResource('/transfer/trash');
    const [item, select] = useState(null);
    if (item)
        return (
            <FormDialog
                title={item.postType === 'post' ? 'Restore post?' : 'Restore page?'}
                submit="Restore"
                close={() => select(null)}
                save={async () => {
                    await post(app, '/transfer/trash/' + item.id + '/restore');
                    app.emit('pages-changed');
                    close();
                    app.go('read', item.id);
                }}
            >
                Restore “{item.title}”?
            </FormDialog>
        );
    return (
        <Modal title="Trash" onRequestClose={close} size="medium">
            {!trash.data ? (
                <Loading resource={trash} />
            ) : (
                <>
                    <p>
                        {trash.data.items.length
                            ? 'Retention in days · ' + trash.data.retentionDays
                            : 'Trash is empty.'}
                    </p>
                    {trash.data.items.map((entry) => (
                        <Flex
                            key={entry.id}
                            wrap
                            gap={2}
                            align="center"
                            justify="space-between"
                            className="wm-member-row"
                        >
                            <span>{entry.title}</span>
                            <span>{entry.daysRemaining} days left</span>
                            <Button variant="secondary" disabled={!entry.canRestore} onClick={() => select(entry)}>
                                Restore
                            </Button>
                        </Flex>
                    ))}
                </>
            )}
        </Modal>
    );
}

function History({ page }) {
    const { app, close } = useWorkspace();
    const path = '/transfer/revisions/' + page.id;
    const history = useResource(path);
    const [from, select] = useState('');
    const [to, compare] = useState('current');
    const [confirm, ask] = useState(false);
    const diff = useResource(from && query(path + '/compare', { from, to }));
    const restore = async () => {
        if (!(await app.go('read', page.id))) return;
        try {
            await post(app, path + '/restore', { revisionId: Number(from) });
            app.emit('pages-changed');
            app.emit('document-changed');
            app.notice('Revision restored.', 'success');
        } catch (e) {
            app.notice(e.message, 'error');
        }
    };
    if (confirm)
        return (
            <FormDialog
                title="Restore revision?"
                destructive
                close={() => ask(false)}
                submit="Restore"
                save={restore}
            >
                The current version will remain in the version history.
            </FormDialog>
        );
    const options = history.data?.revisions.map((item) => ({
        label: [item.authorName, new Date(item.date).toLocaleString(), item.isAutosave && 'Autosave']
            .filter(Boolean)
            .join(' · '),
        value: item.id,
    }));
    return (
        <Modal title="Version history" onRequestClose={close} size="medium">
            {!options ? (
                <Loading resource={history} />
            ) : !options.length ? (
                <p>No revisions yet.</p>
            ) : (
                <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                    <SelectControl
                        {...sizes}
                        label="Revision"
                        value={from}
                        onChange={select}
                        options={[{ value: '', label: 'Choose a revision' }, ...options]}
                    />
                    <SelectControl
                        {...sizes}
                        label="Compare with"
                        value={to}
                        onChange={compare}
                        options={[{ value: 'current', label: 'Current version' }, ...options]}
                    />
                    {from &&
                        (diff.data ? (
                            <>
                                {diff.data.titleChanged && (
                                    <p>
                                        {diff.data.from.title} → {diff.data.to.title}
                                    </p>
                                )}
                                <pre className="wm-revisions">
                                    {diff.data.lines
                                        .map(
                                            (line) =>
                                                (line.type === 'added'
                                                    ? '+ '
                                                    : line.type === 'removed'
                                                      ? '- '
                                                      : '  ') + line.text
                                        )
                                        .join('\n')}
                                </pre>
                                {history.data.canRestore && (
                                    <Button variant="primary" onClick={() => ask(true)}>
                                        Restore revision
                                    </Button>
                                )}
                            </>
                        ) : (
                            <Loading resource={diff} />
                        ))}
                </Flex>
            )}
        </Modal>
    );
}
