import { useState } from '@wordpress/element';
import {
    Button,
    Card,
    CardBody,
    CardHeader,
    CheckboxControl,
    Flex,
    FormFileUpload,
    Modal,
    Notice,
    SelectControl,
    Spinner,
    TextControl,
} from '@wordpress/components';
import { Loading, post, useResource, useSubmit, useWorkspace } from './ui.jsx';
import { triggerBinaryDownload } from './download.mjs';
import {
    DUPLICATE_STRATEGIES,
    formatSnapshotBytes,
    formatSnapshotCounts,
    isRestoreConfirmationReady,
    validateSnapshotFileSelection,
} from './backup.mjs';

const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

function BackupNotices({ items = [], status = 'warning' }) {
    if (!items.length) return null;
    return items.map((item, idx) => (
        <Notice key={idx} status={status} isDismissible={false}>
            {item.phase ? `${item.phase} (#${item.sourceId}) · ` : ''}
            {item.message || String(item)}
        </Notice>
    ));
}

export function Backup() {
    const { app, dialog, close } = useWorkspace();
    if (dialog !== 'backup' || !app.config.canManageBackups) return null;
    return <BackupDialog close={close} />;
}

function BackupDialog({ close }) {
    const { app } = useWorkspace();
    const [serial, setSerial] = useState(0);
    const status = useResource('/backup/status', serial);
    const createOp = useSubmit();
    const validateOp = useSubmit();
    const restoreOp = useSubmit();

    const [label, setLabel] = useState('');
    const [lastCreated, setLastCreated] = useState(null);
    const [duplicateHandling, setDuplicateHandling] = useState('skip');
    const [source, setSource] = useState(null); // { kind: 'file', file } | { kind: 'snapshot', snapshotId, filename }
    const [preview, setPreview] = useState(null);
    const [acknowledged, setAcknowledged] = useState(false);
    const [typedPhrase, setTypedPhrase] = useState('');
    const [restoreResult, setRestoreResult] = useState(null);

    const refreshStatus = () => setSerial((n) => n + 1);

    const createAndDownload = () =>
        createOp.run(async () => {
            const created = await post(app, '/backup/create', {
                label: label.trim(),
                storePrivate: true,
                includeArchiveBase64: true,
            });
            setLastCreated(created);
            setLabel('');
            if (created.archiveBase64) {
                triggerBinaryDownload(created.filename, created.mimeType || 'application/zip', created.archiveBase64);
            }
            refreshStatus();
            app.notice('Workspace snapshot created and downloaded.', 'success');
        });

    const downloadStored = (snapshotId) =>
        createOp.run(async () => {
            const payload = await app.api('/backup/snapshots/' + encodeURIComponent(snapshotId) + '/download');
            if (!payload.archiveBase64) throw new Error('Snapshot download was empty.');
            triggerBinaryDownload(payload.filename, payload.mimeType || 'application/zip', payload.archiveBase64);
        });

    const deleteStored = (snapshotId) =>
        createOp.run(async () => {
            await app.api('/backup/snapshots/' + encodeURIComponent(snapshotId), { method: 'DELETE' });
            if (source?.kind === 'snapshot' && source.snapshotId === snapshotId) {
                setSource(null);
                setPreview(null);
            }
            refreshStatus();
            app.notice('Private snapshot deleted.', 'success');
        });

    const resetConfirmation = () => {
        setAcknowledged(false);
        setTypedPhrase('');
        setRestoreResult(null);
    };

    const runValidation = (nextSource, strategy) =>
        validateOp.run(async () => {
            setPreview(null);
            resetConfirmation();
            if (!nextSource) return;
            let data;
            if (nextSource.kind === 'file') {
                const check = validateSnapshotFileSelection(nextSource.file, status.data?.limits);
                if (!check.ok) throw new Error(check.error);
                const body = new FormData();
                body.append('file', nextSource.file, nextSource.file.name);
                body.append('duplicateHandling', strategy);
                data = await app.api('/backup/validate', { method: 'POST', body });
            } else {
                data = await post(app, '/backup/validate', {
                    snapshotId: nextSource.snapshotId,
                    duplicateHandling: strategy,
                });
            }
            setSource(nextSource);
            setPreview(data);
        });

    const onDuplicateChange = (nextStrategy) => {
        setDuplicateHandling(nextStrategy);
        if (source) {
            runValidation(source, nextStrategy);
        }
    };

    const executeRestore = () =>
        restoreOp.run(async () => {
            if (!source || !preview || !isRestoreConfirmationReady(preview, acknowledged, typedPhrase)) {
                throw new Error('Validate the snapshot and complete explicit confirmation before restoring.');
            }
            let result;
            if (source.kind === 'file') {
                const body = new FormData();
                body.append('file', source.file, source.file.name);
                body.append('duplicateHandling', duplicateHandling);
                body.append('confirm', 'true');
                body.append('confirmationToken', preview.confirmationToken);
                result = await app.api('/backup/restore', { method: 'POST', body });
            } else {
                result = await post(app, '/backup/restore', {
                    snapshotId: source.snapshotId,
                    duplicateHandling,
                    confirm: true,
                    confirmationToken: preview.confirmationToken,
                });
            }
            setRestoreResult(result);
            setPreview(null);
            setAcknowledged(false);
            setTypedPhrase('');
            refreshStatus();
            app.emit('pages-changed');
            app.notice(
                result.status === 'completed'
                    ? 'Workspace snapshot restored.'
                    : 'Workspace restore finished with partial failures.',
                result.status === 'completed' ? 'success' : 'warning'
            );
        });

    const canRestore = isRestoreConfirmationReady(preview, acknowledged, typedPhrase) && !restoreOp.busy && !validateOp.busy;

    return (
        <Modal
            title="Backup & restore"
            onRequestClose={() => !createOp.busy && !restoreOp.busy && close()}
            isDismissible={!createOp.busy && !restoreOp.busy}
            shouldCloseOnClickOutside={false}
            size="large"
        >
            {!status.data ? (
                <Loading resource={status} />
            ) : (
                <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                    <Notice status="info" isDismissible={false}>
                        Recoverable workspace snapshot (schema v{status.data.schemaVersion}). Includes pages, hierarchy,
                        databases, views, records, relations, media bytes, comments, access rules and supported settings.
                        Authentication secrets, share/invite tokens and host files are excluded.
                    </Notice>

                    <Card>
                        <CardHeader>
                            <strong>Create recoverable snapshot</strong>
                        </CardHeader>
                        <CardBody>
                            <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                                <p>Current workspace: {formatSnapshotCounts(status.data.currentCounts)}</p>
                                <TextControl
                                    {...sizes}
                                    label="Snapshot label (optional)"
                                    value={label}
                                    onChange={setLabel}
                                    placeholder="Before upgrade"
                                    disabled={createOp.busy}
                                />
                                <Flex justify="flex-start" wrap>
                                    <Button
                                        variant="primary"
                                        isBusy={createOp.busy}
                                        disabled={createOp.busy}
                                        onClick={createAndDownload}
                                    >
                                        Create & download snapshot
                                    </Button>
                                </Flex>
                                {createOp.error && (
                                    <Notice status="error" isDismissible={false}>
                                        {createOp.error}
                                    </Notice>
                                )}
                                {lastCreated && (
                                    <Notice status="success" isDismissible={false}>
                                        Snapshot {lastCreated.snapshotId} created ({formatSnapshotBytes(lastCreated.bytes)} · SHA-256{' '}
                                        {lastCreated.entriesDigest.slice(0, 12)}…). Stored privately outside the public webroot.
                                    </Notice>
                                )}
                                {lastCreated?.warnings?.length > 0 && <BackupNotices items={lastCreated.warnings} />}
                            </Flex>
                        </CardBody>
                    </Card>

                    {status.data.snapshots?.length > 0 && (
                        <Card>
                            <CardHeader>
                                <strong>Private snapshots on this site</strong>
                            </CardHeader>
                            <CardBody>
                                <Flex direction="column" expanded={false} justify="flex-start" gap={2} align="stretch">
                                    {status.data.snapshots.map((snap) => (
                                        <Flex
                                            key={snap.snapshotId}
                                            justify="space-between"
                                            align="center"
                                            wrap
                                            gap={2}
                                            className="wm-member-row"
                                        >
                                            <span>
                                                <strong>{snap.label || snap.filename}</strong> · {formatSnapshotBytes(snap.bytes)} ·{' '}
                                                {formatSnapshotCounts(snap.counts)}
                                            </span>
                                            <Flex expanded={false} gap={2} wrap>
                                                <Button
                                                    variant="secondary"
                                                    size="small"
                                                    disabled={createOp.busy || !snap.available}
                                                    onClick={() => downloadStored(snap.snapshotId)}
                                                >
                                                    Download
                                                </Button>
                                                <Button
                                                    variant="secondary"
                                                    size="small"
                                                    disabled={validateOp.busy || !snap.available}
                                                    onClick={() =>
                                                        runValidation(
                                                            { kind: 'snapshot', snapshotId: snap.snapshotId, filename: snap.filename },
                                                            duplicateHandling
                                                        )
                                                    }
                                                >
                                                    Validate for restore
                                                </Button>
                                                <Button
                                                    variant="tertiary"
                                                    isDestructive
                                                    size="small"
                                                    disabled={createOp.busy}
                                                    onClick={() => deleteStored(snap.snapshotId)}
                                                >
                                                    Delete
                                                </Button>
                                            </Flex>
                                        </Flex>
                                    ))}
                                </Flex>
                            </CardBody>
                        </Card>
                    )}

                    <Card>
                        <CardHeader>
                            <strong>Validate & restore snapshot</strong>
                        </CardHeader>
                        <CardBody>
                            <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                                <SelectControl
                                    {...sizes}
                                    label="Duplicate handling"
                                    value={duplicateHandling}
                                    options={DUPLICATE_STRATEGIES}
                                    disabled={validateOp.busy || restoreOp.busy}
                                    onChange={onDuplicateChange}
                                />
                                <FormFileUpload
                                    variant="secondary"
                                    accept=".zip"
                                    disabled={validateOp.busy || restoreOp.busy}
                                    onChange={(event) => {
                                        const file = event.target.files?.[0];
                                        if (file) runValidation({ kind: 'file', file }, duplicateHandling);
                                    }}
                                >
                                    Choose snapshot archive (.zip)
                                </FormFileUpload>

                                {(validateOp.busy || restoreOp.busy) && <Spinner />}

                                {validateOp.error && (
                                    <Notice status="error" isDismissible={false}>
                                        {validateOp.error}
                                    </Notice>
                                )}

                                {preview && (
                                    <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                                        <Notice status="success" isDismissible={false}>
                                            Integrity verified (schema v{preview.schemaVersion} · digest{' '}
                                            {preview.entriesDigest.slice(0, 12)}… · {formatSnapshotBytes(preview.archiveBytes)}).
                                            No data has been written yet.
                                        </Notice>
                                        <p>Snapshot contents: {formatSnapshotCounts(preview.counts)}</p>
                                        <p>
                                            Estimated impact ({preview.impact.duplicateHandling}): {preview.impact.wouldCreate}{' '}
                                            to create · {preview.impact.wouldUpdate} to update · {preview.impact.wouldSkip} to skip
                                        </p>
                                        {preview.omittedState && (
                                            <Notice status="info" isDismissible={false}>
                                                Intentionally omitted state: authentication secrets, share links
                                                {preview.omittedState.excludedShareLinks > 0
                                                    ? ` (${preview.omittedState.excludedShareLinks})`
                                                    : ''}
                                                , pending invitations
                                                {preview.omittedState.excludedShareInvites > 0
                                                    ? ` (${preview.omittedState.excludedShareInvites})`
                                                    : ''}
                                                , post passwords
                                                {preview.omittedState.downgradedPostPasswords > 0
                                                    ? ` (${preview.omittedState.downgradedPostPasswords} downgraded to private)`
                                                    : ''}
                                                , host files and WordPress user accounts.
                                                {(preview.omittedState.grantsForUnresolvedUsers > 0 ||
                                                    preview.omittedState.privateViewsForUnresolvedUsers > 0 ||
                                                    preview.omittedState.personFieldsForUnresolvedUsers > 0) &&
                                                    ` Missing users will omit ${preview.omittedState.grantsForUnresolvedUsers || 0} grant(s), ${preview.omittedState.privateViewsForUnresolvedUsers || 0} private view(s) and ${preview.omittedState.personFieldsForUnresolvedUsers || 0} person field value(s).`}
                                            </Notice>
                                        )}
                                        {preview.unresolvedIdentities?.length > 0 && (
                                            <Notice status="warning" isDismissible={false}>
                                                Unresolved users ({preview.unresolvedIdentities.length}):{' '}
                                                {preview.unresolvedIdentities.map((u) => u.login || u.displayName || '#' + u.sourceId).join(', ')}.
                                                Grants and person values for missing accounts will be omitted (fail-closed).
                                            </Notice>
                                        )}
                                        <BackupNotices items={preview.warnings} />
                                        <CheckboxControl
                                            __nextHasNoMarginBottom
                                            label="I reviewed the impact preview and confirm writing restored workspace data to this site."
                                            checked={acknowledged}
                                            onChange={setAcknowledged}
                                            disabled={restoreOp.busy}
                                        />
                                        <TextControl
                                            {...sizes}
                                            label={`Type ${preview.confirmationPhrase} to confirm restore`}
                                            value={typedPhrase}
                                            onChange={setTypedPhrase}
                                            placeholder={preview.confirmationPhrase}
                                            disabled={restoreOp.busy}
                                        />
                                        {restoreOp.error && (
                                            <Notice status="error" isDismissible={false}>
                                                {restoreOp.error}
                                            </Notice>
                                        )}
                                        <Flex justify="flex-end" wrap gap={2}>
                                            <Button
                                                variant="primary"
                                                isDestructive
                                                disabled={!canRestore}
                                                isBusy={restoreOp.busy}
                                                onClick={executeRestore}
                                            >
                                                Restore workspace
                                            </Button>
                                        </Flex>
                                    </Flex>
                                )}

                                {restoreResult && (
                                    <Flex direction="column" expanded={false} justify="flex-start" gap={2} align="stretch">
                                        <Notice
                                            status={restoreResult.status === 'completed' ? 'success' : 'warning'}
                                            isDismissible={false}
                                        >
                                            Restore {restoreResult.status}: {formatSnapshotCounts(restoreResult.restored)}.
                                            Media verified: {restoreResult.verification.attachmentsVerified}/
                                            {restoreResult.verification.attachmentsExpected}.
                                        </Notice>
                                        <BackupNotices items={restoreResult.partialFailures} status="error" />
                                        <BackupNotices items={restoreResult.warnings} status="warning" />
                                        <p>
                                            <strong>Retry / rollback:</strong> {restoreResult.rollbackGuidance.safeRetry}
                                        </p>
                                    </Flex>
                                )}
                            </Flex>
                        </CardBody>
                    </Card>
                </Flex>
            )}
        </Modal>
    );
}
