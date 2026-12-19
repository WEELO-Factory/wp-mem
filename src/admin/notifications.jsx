import { useEffect, useState } from '@wordpress/element';
import { Card, CardBody, CardHeader, Flex, Notice, ToggleControl } from '@wordpress/components';
import { FormDialog, Loading, post, useResource, useWorkspace } from './ui.jsx';
import { setNotificationChannel } from './notifications.mjs';

export function NotificationSettings() {
    const { app, close } = useWorkspace();
    const resource = useResource('/notifications/preferences');
    const [draft, setDraft] = useState(null);

    useEffect(() => {
        if (resource.data?.preferences) {
            setDraft(resource.data.preferences);
        }
    }, [resource.data]);

    const toggle = (event, channel) => (value) => {
        setDraft((current) => setNotificationChannel(current, event, channel, value));
    };

    const site = resource.data?.site;
    const emailBlocked = Boolean(site && (!site.emailEnabled || site.emailSuppressed));
    const replyEmailBlocked = Boolean(site && !emailBlocked && !site.replyEmailsEnabled);

    return (
        <FormDialog
            title="Notification settings"
            size="medium"
            close={close}
            submit="Save preferences"
            disabled={!draft}
            save={async () => {
                const updated = await post(app, '/notifications/preferences', draft);
                resource.update(() => updated);
                close();
                app.notice('Notification preferences saved.', 'success');
            }}
        >
            {!draft ? (
                <Loading resource={resource} />
            ) : (
                <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                    <p>Choose which discussion alerts appear in your workspace inbox or arrive by email on this site.</p>
                    {emailBlocked && (
                        <Notice status="info" isDismissible={false}>
                            Email delivery is currently disabled for this site. Your email choices are saved for if email
                            is re-enabled.
                        </Notice>
                    )}
                    {replyEmailBlocked && (
                        <Notice status="info" isDismissible={false}>
                            Reply emails are currently disabled by site settings. Your reply email choice is saved for
                            if reply emails are re-enabled.
                        </Notice>
                    )}
                    <Card>
                        <CardHeader>
                            <strong>Mentions</strong>
                        </CardHeader>
                        <CardBody>
                            <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                                <ToggleControl
                                    __nextHasNoMarginBottom
                                    label="Mentions in inbox"
                                    help="Show an alert in your workspace inbox when someone mentions you."
                                    checked={Boolean(draft.mentions?.inbox)}
                                    onChange={toggle('mentions', 'inbox')}
                                />
                                <ToggleControl
                                    __nextHasNoMarginBottom
                                    label="Mentions by email"
                                    help="Send an email alert when someone mentions you."
                                    checked={Boolean(draft.mentions?.email)}
                                    onChange={toggle('mentions', 'email')}
                                />
                            </Flex>
                        </CardBody>
                    </Card>
                    <Card>
                        <CardHeader>
                            <strong>Replies</strong>
                        </CardHeader>
                        <CardBody>
                            <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                                <ToggleControl
                                    __nextHasNoMarginBottom
                                    label="Replies in inbox"
                                    help="Show an alert in your workspace inbox when someone replies in a discussion you participate in."
                                    checked={Boolean(draft.replies?.inbox)}
                                    onChange={toggle('replies', 'inbox')}
                                />
                                <ToggleControl
                                    __nextHasNoMarginBottom
                                    label="Replies by email"
                                    help="Send an email alert when someone replies in a discussion you participate in."
                                    checked={Boolean(draft.replies?.email)}
                                    onChange={toggle('replies', 'email')}
                                />
                            </Flex>
                        </CardBody>
                    </Card>
                    <p>Page collaboration invitations are always sent by email when site email is enabled.</p>
                </Flex>
            )}
        </FormDialog>
    );
}
