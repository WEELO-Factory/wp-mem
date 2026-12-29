import { useState } from '@wordpress/element';
import { Button, Card, CardBody, Flex, FlexItem, Icon, Modal, Notice } from '@wordpress/components';
import { desktop, globe, mobile, tablet, update } from '@wordpress/icons';
import { Loading, post, useResource, useWorkspace } from './ui.jsx';
import { applyRevokeResult, normalizeSessionList, sessionMetadataSummary } from './sessions.mjs';

function deviceIcon(deviceType) {
    if (deviceType === 'mobile') return mobile;
    if (deviceType === 'tablet') return tablet;
    if (deviceType === 'desktop') return desktop;
    return globe;
}

function SessionsModal() {
    const { app, close } = useWorkspace();
    const [serial, setSerial] = useState(0);
    const [busyId, setBusyId] = useState(null);
    const [feedback, setFeedback] = useState(null);
    const [signedOut, setSignedOut] = useState(false);
    const resource = useResource('/sessions', serial);

    const state = resource.data ? normalizeSessionList(resource.data) : null;
    const isBusy = busyId !== null;

    const handleRevoke = async (session) => {
        if (isBusy) return;
        setBusyId(session.id);
        setFeedback(null);
        try {
            const response = await post(app, '/sessions/revoke', { sessionId: session.id });
            const outcome = applyRevokeResult(response);
            resource.update(() => response);
            setFeedback({ status: outcome.noticeStatus, message: outcome.noticeMessage });
            app.notice(outcome.noticeMessage, outcome.noticeStatus);
            if (outcome.currentSessionEnded) {
                setSignedOut(true);
            }
        } catch (error) {
            const message = error?.message || 'Could not end that session.';
            setFeedback({ status: 'error', message });
            app.notice(message, 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleRevokeOthers = async () => {
        if (isBusy || !state?.canRevokeOthers) return;
        setBusyId('others');
        setFeedback(null);
        try {
            const response = await post(app, '/sessions/revoke-others', {});
            const outcome = applyRevokeResult(response);
            resource.update(() => response);
            setFeedback({ status: outcome.noticeStatus, message: outcome.noticeMessage });
            app.notice(outcome.noticeMessage, outcome.noticeStatus);
        } catch (error) {
            const message = error?.message || 'Could not end your other sessions.';
            setFeedback({ status: 'error', message });
            app.notice(message, 'error');
        } finally {
            setBusyId(null);
        }
    };

    return (
        <Modal
            title="Devices & sessions"
            size="medium"
            onRequestClose={() => !isBusy && close()}
            isDismissible={!isBusy}
        >
            <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                <p>
                    Review active browser sessions for your account and end any device you no longer recognize or use.
                </p>

                {feedback && (
                    <Notice status={feedback.status} isDismissible={false}>
                        {feedback.message}
                    </Notice>
                )}

                {signedOut && (
                    <Flex justify="flex-start">
                        <Button
                            variant="primary"
                            onClick={() => {
                                window.location.reload();
                            }}
                        >
                            Sign in again
                        </Button>
                    </Flex>
                )}

                {!state ? (
                    <Loading resource={resource} />
                ) : (
                    <>
                        {state.callerContext === 'non-browser' && !signedOut && (
                            <Notice status="info" isDismissible={false}>
                                {state.message ||
                                    'No current browser session cookie was detected for this request. You can still end individual active sessions below.'}
                            </Notice>
                        )}

                        <Flex justify="space-between" align="center" wrap gap={2}>
                            <strong>
                                {state.totalCount === 1
                                    ? '1 active session'
                                    : state.totalCount + ' active sessions'}
                            </strong>
                            <Flex expanded={false} gap={2} wrap>
                                <Button
                                    variant="tertiary"
                                    icon={update}
                                    disabled={isBusy}
                                    onClick={() => {
                                        setFeedback(null);
                                        setSerial((n) => n + 1);
                                    }}
                                >
                                    Refresh
                                </Button>
                                <Button
                                    variant="secondary"
                                    isDestructive
                                    disabled={isBusy || !state.canRevokeOthers}
                                    isBusy={busyId === 'others'}
                                    onClick={handleRevokeOthers}
                                >
                                    Log out everywhere else
                                </Button>
                            </Flex>
                        </Flex>

                        {state.hasCurrentSession && state.otherCount === 0 && !feedback && (
                            <p>You are only signed in on this browser.</p>
                        )}

                        {state.sessions.length === 0 ? (
                            <p>No active browser sessions for this account.</p>
                        ) : (
                            <Flex direction="column" expanded={false} justify="flex-start" gap={2} align="stretch">
                                {state.sessions.map((session) => {
                                    const meta = sessionMetadataSummary(session);
                                    return (
                                        <Card key={session.id} size="small" data-wm-session={session.id}>
                                            <CardBody>
                                                <Flex justify="space-between" align="center" gap={3} wrap>
                                                    <FlexItem style={{ minWidth: 0, maxWidth: '100%', overflowWrap: 'anywhere' }}>
                                                        <Flex justify="flex-start" align="center" gap={2}>
                                                            <Icon icon={deviceIcon(session.deviceType)} />
                                                            <div>
                                                                <div>
                                                                    <strong>{session.deviceLabel}</strong>
                                                                    {session.isCurrent && ' · This browser'}
                                                                </div>
                                                                {meta && <div>{meta}</div>}
                                                            </div>
                                                        </Flex>
                                                    </FlexItem>
                                                    <Button
                                                        variant={session.isCurrent ? 'tertiary' : 'secondary'}
                                                        isDestructive
                                                        size="small"
                                                        disabled={isBusy}
                                                        isBusy={busyId === session.id}
                                                        aria-label={
                                                            (session.isCurrent
                                                                ? 'End this session for '
                                                                : 'End session for ') + session.deviceLabel
                                                        }
                                                        onClick={() => handleRevoke(session)}
                                                    >
                                                        {session.isCurrent ? 'End this session' : 'End session'}
                                                    </Button>
                                                </Flex>
                                            </CardBody>
                                        </Card>
                                    );
                                })}
                            </Flex>
                        )}
                    </>
                )}
            </Flex>
        </Modal>
    );
}

export function SessionsDialog() {
    const { dialog } = useWorkspace();
    if (dialog !== 'sessions') return null;
    return <SessionsModal />;
}
