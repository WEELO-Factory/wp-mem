import { useRef, useState } from '@wordpress/element';
import { Button, CheckboxControl, Flex, Modal, Notice, Spinner } from '@wordpress/components';
import { post, useSubmit, useWorkspace } from './ui.jsx';
import { triggerBinaryDownload } from './download.mjs';
import { summarizeExportResult } from './workspace-export.mjs';

export function WorkspaceExport() {
	const { app, dialog, close } = useWorkspace();
	if (dialog !== 'workspace-export' || !app.config.canExportWorkspace) return null;
	return <WorkspaceExportModal app={app} close={close} />;
}

function WorkspaceExportModal({ app, close }) {
	const { run, busy, error } = useSubmit();
	const [includeDrafts, setIncludeDrafts] = useState(true);
	const [includePrivate, setIncludePrivate] = useState(true);
	const [result, setResult] = useState(null);
	const [downloaded, setDownloaded] = useState(false);
	const [downloading, setDownloading] = useState(false);
	const [downloadError, setDownloadError] = useState(null);
	const stagedIdRef = useRef(null);

	const cleanupStaged = (id) => {
		if (!id) return;
		stagedIdRef.current = null;
		app.api('/workspace-export/' + id, { method: 'DELETE' }).catch(() => {});
	};

	const handleClose = () => {
		if (busy || downloading) return;
		if (stagedIdRef.current) {
			cleanupStaged(stagedIdRef.current);
		}
		close();
	};

	const generate = () =>
		run(async () => {
			if (stagedIdRef.current) {
				cleanupStaged(stagedIdRef.current);
			}
			setDownloaded(false);
			setDownloadError(null);
			const data = await post(app, '/workspace-export', {
				includeDrafts,
				includePrivate,
			});
			stagedIdRef.current = data?.exportId || null;
			setResult(data);
		});

	const downloadArchive = async () => {
		if (!result?.exportId || downloading) return;
		setDownloading(true);
		setDownloadError(null);
		try {
			const response = await app.api(
				'/workspace-export/' + result.exportId + '/download?consume=1',
				{ parse: false }
			);
			if (!response.ok) {
				let message = 'Could not download the workspace archive.';
				try {
					const errJson = await response.json();
					if (errJson?.message) message = errJson.message;
				} catch {}
				throw new Error(message);
			}
			const blob = await response.blob();
			triggerBinaryDownload(result.filename, blob);
			stagedIdRef.current = null;
			setDownloaded(true);
			app.notice(
				result.complete
					? 'Workspace archive downloaded.'
					: 'Incomplete workspace archive downloaded. Review warnings in manifest.json.',
				result.complete ? 'success' : 'warning'
			);
		} catch (e) {
			setDownloadError(e.message || 'Could not download the workspace archive.');
		} finally {
			setDownloading(false);
		}
	};

	const summary = summarizeExportResult(result);

	return (
		<Modal
			title="Export workspace"
			onRequestClose={handleClose}
			isDismissible={!busy && !downloading}
			shouldCloseOnClickOutside={false}
			size="medium"
		>
			<Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
				<p>
					Download a portable offline ZIP archive (<code>wp-mem-workspace-export</code>) of your readable
					pages, hierarchy, database schemas, views, typed CSV and JSON records, relations, original
					attachments, and manifest. Site credentials, tokens, and unrelated site settings are excluded.
					This offline export format is distinct from Notion archives and from recoverable snapshots in
					Backup &amp; restore.
				</p>

				<CheckboxControl
					__nextHasNoMarginBottom
					label="Include private pages, databases, and records I can access"
					checked={includePrivate}
					disabled={busy || downloading}
					onChange={setIncludePrivate}
				/>
				<CheckboxControl
					__nextHasNoMarginBottom
					label="Include drafts and scheduled items I can access"
					checked={includeDrafts}
					disabled={busy || downloading}
					onChange={setIncludeDrafts}
				/>

				{(error || downloadError) && (
					<Notice status="error" isDismissible={false}>
						{error || downloadError}
					</Notice>
				)}

				{busy && (
					<Flex justify="flex-start" gap={2}>
						<Spinner />
						<span>Packaging workspace pages, databases, and attachments…</span>
					</Flex>
				)}

				{summary && !busy && (
					<>
						{summary.complete ? (
							<Notice status="success" isDismissible={false}>
								Complete portable workspace archive ready ({summary.sizeLabel}).
							</Notice>
						) : (
							<Notice status="warning" isDismissible={false}>
								<strong>Incomplete archive — do not treat as a complete export.</strong>{' '}
								{summary.missingFiles.length > 0 &&
									`${summary.missingFiles.length} attachment file(s) could not be packaged. `}
								{summary.limitsReached.length > 0 &&
									`Limits reached: ${summary.limitsReached.join(', ')}.`}
							</Notice>
						)}

						<p data-wm-export-summary={summary.status}>
							{summary.summaryLine} · {summary.sizeLabel}
						</p>

						{summary.missingFiles.length > 0 && (
							<div>
								<strong>Missing or omitted files</strong>
								<ul>
									{summary.missingFiles.map((item, idx) => (
										<li key={item.attachmentId || idx}>
											{item.filename}: {item.reason}
										</li>
									))}
								</ul>
							</div>
						)}

						{summary.warnings.length > 0 && (
							<div>
								<strong>Warnings</strong>
								<ul>
									{summary.warnings.map((w, idx) => (
										<li key={idx}>{w.message}</li>
									))}
								</ul>
							</div>
						)}

						{downloaded && (
							<Notice status="info" isDismissible={false}>
								Temporary server archive files were removed after download. Generate a new export to
								download again.
							</Notice>
						)}
					</>
				)}

				<Flex justify="flex-end" wrap gap={2}>
					<Button variant="tertiary" onClick={handleClose} disabled={busy || downloading}>
						Close
					</Button>
					{summary && !downloaded ? (
						<>
							<Button variant="secondary" onClick={generate} disabled={busy || downloading}>
								Regenerate
							</Button>
							<Button
								variant="primary"
								onClick={downloadArchive}
								disabled={busy || downloading}
								isBusy={downloading}
							>
								{summary.complete ? 'Download archive' : 'Download incomplete archive'}
							</Button>
						</>
					) : (
						<Button variant="primary" onClick={generate} disabled={busy || downloading} isBusy={busy}>
							{downloaded ? 'Generate new export' : 'Generate export'}
						</Button>
					)}
				</Flex>
			</Flex>
		</Modal>
	);
}
