import { useEffect, useMemo, useState } from '@wordpress/element';
import {
    Button,
    Card,
    CardBody,
    CardHeader,
    CheckboxControl,
    Flex,
    FlexItem,
    Notice,
    SearchControl,
    SelectControl,
    TextControl,
    ToggleControl,
} from '@wordpress/components';
import { plus, trash } from '@wordpress/icons';
import { FormDialog, Loading, post, query, useResource, useSubmit, useWorkspace } from './ui.jsx';
import {
    adminCapabilities,
    adminPanels,
    settingsChanges,
    settingsDraftFromData,
    validateMemberDraft,
} from './workspace-admin.mjs';

const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
const freshMember = () => ({ login: '', email: '', displayName: '', sendNotification: true });

function SiteDefaultsCard() {
    const { app } = useWorkspace();
    const settings = useResource('/admin/settings');
    const [draft, setDraft] = useState(null);
    const { run, busy, error } = useSubmit();

    const baseline = useMemo(
        () => (settings.data ? settingsDraftFromData(settings.data) : null),
        [settings.data]
    );

    useEffect(() => {
        if (baseline) setDraft(baseline);
    }, [baseline]);

    if (!settings.data) {
        return (
            <Card>
                <CardHeader>
                    <strong>Site defaults</strong>
                </CardHeader>
                <CardBody>
                    <Loading resource={settings} />
                </CardBody>
            </Card>
        );
    }

    const current = draft || baseline;
    const changes = settingsChanges(baseline, current, settings.data.isMultisite);
    const hasChanges = Object.keys(changes).length > 0;
    const roleOptions = (settings.data.editableRoles || []).map((role) => ({
        label: role.name,
        value: role.slug,
    }));
    if (current.defaultRole && !roleOptions.some((option) => option.value === current.defaultRole)) {
        roleOptions.unshift({ label: current.defaultRole, value: current.defaultRole });
    }

    const save = (event) => {
        event.preventDefault();
        if (!hasChanges || !current.siteTitle.trim()) return;
        run(async () => {
            const updated = await post(app, '/admin/settings', changes);
            settings.update(() => updated);
            app.notice('Saved workspace defaults.', 'success');
        });
    };

    return (
        <Card>
            <CardHeader>
                <Flex justify="space-between" align="center" wrap gap={2} style={{ width: '100%' }}>
                    <strong>Site defaults</strong>
                    <Flex gap={3} expanded={false} wrap>
                        <Button variant="link" href={settings.data.urls.generalSettings}>
                            Settings → General
                        </Button>
                        {settings.data.urls.discussionSettings && (
                            <Button variant="link" href={settings.data.urls.discussionSettings}>
                                Settings → Discussion
                            </Button>
                        )}
                        <Button variant="link" href={settings.data.urls.wpMemSettings}>
                            Settings → wp-mem
                        </Button>
                    </Flex>
                </Flex>
            </CardHeader>
            <CardBody>
                <form onSubmit={save}>
                    <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                        <ToggleControl
                            label="Open wp-mem after login"
                            help="Choose the default destination for sign-ins without a return link on this site. Existing personal preferences remain unchanged."
                            checked={current.defaultMode === 'workspace'}
                            onChange={(checked) =>
                                setDraft((prev) => ({
                                    ...(prev || baseline),
                                    defaultMode: checked ? 'workspace' : 'native',
                                }))
                            }
                            __nextHasNoMarginBottom
                        />
                        <TextControl
                            label="Verification change threshold (%)"
                            help="Request review when the title or content changes by more than this percentage since verification. Use 0 for any change."
                            type="number"
                            min={0}
                            max={100}
                            step={1}
                            value={current.verificationChangeThreshold}
                            onChange={(verificationChangeThreshold) =>
                                setDraft((prev) => ({ ...(prev || baseline), verificationChangeThreshold }))
                            }
                            required
                            {...sizes}
                        />
                        <TextControl
                            label="Site title"
                            value={current.siteTitle}
                            onChange={(siteTitle) =>
                                setDraft((prev) => ({ ...(prev || baseline), siteTitle }))
                            }
                            required
                            {...sizes}
                        />
                        <TextControl
                            label="Tagline"
                            value={current.siteTagline}
                            onChange={(siteTagline) =>
                                setDraft((prev) => ({ ...(prev || baseline), siteTagline }))
                            }
                            {...sizes}
                        />
                        <SelectControl
                            label="Default role for new members"
                            value={current.defaultRole}
                            options={roleOptions}
                            help="Applied when adding a member or when open registration is enabled. Detailed role changes stay in WordPress Users."
                            onChange={(defaultRole) =>
                                setDraft((prev) => ({ ...(prev || baseline), defaultRole }))
                            }
                            {...sizes}
                        />
                        <ToggleControl
                            label="Allow anyone to register"
                            help={
                                settings.data.isMultisite
                                    ? 'Registration is managed at the network level on multisite installs.'
                                    : 'Matches WordPress Settings → General membership for this site.'
                            }
                            checked={current.membershipOpen}
                            disabled={settings.data.isMultisite}
                            onChange={(membershipOpen) =>
                                setDraft((prev) => ({ ...(prev || baseline), membershipOpen }))
                            }
                            __nextHasNoMarginBottom
                        />
                        <ToggleControl
                            label="Send workspace discussion and invitation emails"
                            help="Independent workspace switch controlling outbound discussion alerts and page invitations."
                            checked={current.workspaceEmailsEnabled}
                            onChange={(workspaceEmailsEnabled) =>
                                setDraft((prev) => ({ ...(prev || baseline), workspaceEmailsEnabled }))
                            }
                            __nextHasNoMarginBottom
                        />
                        <ToggleControl
                            label="Send email alerts for discussion replies"
                            help="Allow email delivery for replies in workspace comment and private note threads."
                            checked={current.workspaceReplyEmailsEnabled}
                            onChange={(workspaceReplyEmailsEnabled) =>
                                setDraft((prev) => ({ ...(prev || baseline), workspaceReplyEmailsEnabled }))
                            }
                            __nextHasNoMarginBottom
                        />
                        <ToggleControl
                            label="Email when anyone posts a comment"
                            help="Matches WordPress Settings → Discussion (comments_notify) for comment email alerts."
                            checked={current.commentsNotify}
                            onChange={(commentsNotify) =>
                                setDraft((prev) => ({ ...(prev || baseline), commentsNotify }))
                            }
                            __nextHasNoMarginBottom
                        />
                        <ToggleControl
                            label="Email when anyone posts a note"
                            help="Matches WordPress Settings → Discussion (wp_notes_notify) for editorial note email alerts."
                            checked={current.notesNotify}
                            onChange={(notesNotify) =>
                                setDraft((prev) => ({ ...(prev || baseline), notesNotify }))
                            }
                            __nextHasNoMarginBottom
                        />
                        {error && (
                            <Notice status="error" isDismissible={false}>
                                {error}
                            </Notice>
                        )}
                        <Flex justify="flex-start">
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={busy || !hasChanges || !current.siteTitle.trim()}
                                isBusy={busy}
                            >
                                Save defaults
                            </Button>
                        </Flex>
                    </Flex>
                </form>
            </CardBody>
        </Card>
    );
}

function AddMemberDialog({ close, onAdded }) {
    const { app } = useWorkspace();
    const [draft, setDraft] = useState(freshMember);
    const checked = validateMemberDraft(draft);

    const save = async () => {
        const result = await post(app, '/admin/members', {
            login: checked.login,
            email: checked.email,
            ...(checked.displayName ? { displayName: checked.displayName } : {}),
            sendNotification: checked.sendNotification,
        });
        app.notice('Added member “' + (result.member?.displayName || checked.login) + '”.', 'success');
        onAdded();
        close();
    };

    return (
        <FormDialog
            title="Add member"
            size="medium"
            submit="Add member"
            close={close}
            save={save}
            disabled={!checked.valid}
        >
            <TextControl
                label="Username"
                value={draft.login}
                onChange={(login) => setDraft((prev) => ({ ...prev, login }))}
                autoComplete="off"
                required
                {...sizes}
            />
            <TextControl
                label="Email"
                type="email"
                value={draft.email}
                onChange={(email) => setDraft((prev) => ({ ...prev, email }))}
                autoComplete="off"
                required
                {...sizes}
            />
            <TextControl
                label="Display name (optional)"
                value={draft.displayName}
                onChange={(displayName) => setDraft((prev) => ({ ...prev, displayName }))}
                {...sizes}
            />
            <CheckboxControl
                label="Send welcome email with password setup link"
                help="New members receive the site’s current default role. WordPress generates their password securely."
                checked={draft.sendNotification}
                onChange={(sendNotification) => setDraft((prev) => ({ ...prev, sendNotification }))}
                __nextHasNoMarginBottom
            />
        </FormDialog>
    );
}

function RemoveMemberDialog({ member, close, onRemoved }) {
    const { app } = useWorkspace();
    const [blockers, setBlockers] = useState(null);
    const save = async () => {
        setBlockers(null);
        try {
            await app.api('/admin/members/' + member.id, { method: 'DELETE' });
        } catch (err) {
            if (err?.data?.blockers) {
                setBlockers(err.data.blockers);
            }
            throw err;
        }
        app.notice('Removed member “' + member.displayName + '”.', 'success');
        onRemoved();
        close();
    };

    return (
        <FormDialog
            title="Remove member"
            submit="Remove member"
            destructive
            close={close}
            save={save}
        >
            <p>
                Remove <strong>{member.displayName}</strong> (@{member.login}) from this workspace?
            </p>
            <p>
                Accounts that own workspace pages, databases or other authored uploads must have
                their content transferred or reassigned in WordPress Users before the account can
                be deleted.
            </p>
            {blockers && (
                <div className="wm-removal-blockers" data-wm-removal-blockers="1">
                    {Array.isArray(blockers.items) && blockers.items.length > 0 && (
                        <ul>
                            {blockers.items.map((item) => (
                                <li key={item.id}>
                                    {item.title} — {item.postType} ({item.reason})
                                </li>
                            ))}
                        </ul>
                    )}
                    <Flex wrap gap={3} justify="flex-start">
                        {blockers.workspaceCount > 0 && blockers.transferUrl && (
                            <Button variant="secondary" href={blockers.transferUrl}>
                                Transfer workspace ownership
                            </Button>
                        )}
                        {blockers.coreReassignmentUrl && (
                            <Button variant="secondary" href={blockers.coreReassignmentUrl}>
                                Reassign and delete in WordPress Users
                            </Button>
                        )}
                    </Flex>
                </div>
            )}
        </FormDialog>
    );
}

function MembersCard({ caps }) {
    const { app } = useWorkspace();
    const [search, setSearch] = useState('');
    const [role, setRole] = useState('');
    const [page, setPage] = useState(1);
    const [refresh, setRefresh] = useState(0);
    const [adding, setAdding] = useState(false);
    const [removing, setRemoving] = useState(null);

    const path = caps.canListUsers
        ? query('/admin/members', { search: search.trim(), role, page, perPage: 10 })
        : '';
    const members = useResource(path, refresh, search ? 120 : 0, true);
    const reload = () => setRefresh((n) => n + 1);

    const roleOptions = [
        { label: 'All roles', value: '' },
        ...((members.data?.roles || []).map((item) => ({ label: item.name, value: item.slug }))),
    ];

    return (
        <>
            <Card>
                <CardHeader>
                    <Flex justify="space-between" align="center" wrap gap={2} style={{ width: '100%' }}>
                        <strong>Members</strong>
                        <Flex gap={3} expanded={false} align="center" wrap>
                            {members.data?.urls?.users && (
                                <Button variant="link" href={members.data.urls.users}>
                                    WordPress Users
                                </Button>
                            )}
                            {caps.canCreateUsers && (
                                <Button variant="primary" icon={plus} onClick={() => setAdding(true)}>
                                    Add member
                                </Button>
                            )}
                        </Flex>
                    </Flex>
                </CardHeader>
                <CardBody>
                    <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                        {caps.canListUsers ? (
                            <>
                                <Flex wrap gap={3} align="flex-end">
                                    <FlexItem isBlock style={{ minWidth: 'min(260px, 100%)' }}>
                                        <SearchControl
                                            label="Search members"
                                            placeholder="Search by name, username or email"
                                            value={search}
                                            onChange={(value) => {
                                                setSearch(value);
                                                setPage(1);
                                            }}
                                            __nextHasNoMarginBottom
                                        />
                                    </FlexItem>
                                    <SelectControl
                                        label="Role"
                                        value={role}
                                        options={roleOptions}
                                        onChange={(value) => {
                                            setRole(value);
                                            setPage(1);
                                        }}
                                        {...sizes}
                                    />
                                </Flex>
                                {!members.data ? (
                                    <Loading resource={members} />
                                ) : members.data.items.length === 0 ? (
                                    <p>No members match the current filter.</p>
                                ) : (
                                    <Flex
                                        direction="column"
                                        expanded={false}
                                        justify="flex-start"
                                        gap={2}
                                        align="stretch"
                                        role="list"
                                        aria-label="Workspace members"
                                    >
                                        {members.data.items.map((member) => (
                                            <Flex
                                                key={member.id}
                                                role="listitem"
                                                data-member-id={member.id}
                                                data-member-login={member.login}
                                                justify="space-between"
                                                align="center"
                                                wrap
                                                gap={2}
                                                className="wm-member-row"
                                            >
                                                <FlexItem>
                                                    <div>
                                                        <strong>{member.displayName}</strong>
                                                        {member.isCurrentUser && ' (You)'}
                                                    </div>
                                                    <div>
                                                        @{member.login} · {member.email} ·{' '}
                                                        {member.roleLabels.join(', ') || 'No role'}
                                                    </div>
                                                </FlexItem>
                                                <Flex expanded={false} gap={2} wrap>
                                                    {member.editUrl && (
                                                        <Button variant="tertiary" size="small" href={member.editUrl}>
                                                            Edit in WordPress
                                                        </Button>
                                                    )}
                                                    {member.canRemove && (
                                                        <Button
                                                            variant="tertiary"
                                                            size="small"
                                                            isDestructive
                                                            icon={trash}
                                                            onClick={() => setRemoving(member)}
                                                        >
                                                            Remove
                                                        </Button>
                                                    )}
                                                </Flex>
                                            </Flex>
                                        ))}
                                    </Flex>
                                )}
                                {members.data && (
                                    <Flex justify="space-between" align="center" wrap gap={2}>
                                        <span>
                                            {members.data.total}{' '}
                                            {members.data.total === 1 ? 'member' : 'members'} · Page{' '}
                                            {members.data.page} of {members.data.totalPages}
                                        </span>
                                        <Flex expanded={false} gap={2}>
                                            <Button
                                                variant="secondary"
                                                size="small"
                                                disabled={members.data.page <= 1}
                                                onClick={() => setPage((p) => Math.max(1, p - 1))}
                                            >
                                                Previous
                                            </Button>
                                            <Button
                                                variant="secondary"
                                                size="small"
                                                disabled={members.data.page >= members.data.totalPages}
                                                onClick={() => setPage((p) => p + 1)}
                                            >
                                                Next
                                            </Button>
                                        </Flex>
                                    </Flex>
                                )}
                            </>
                        ) : (
                            <Flex
                                direction="column"
                                expanded={false}
                                justify="flex-start"
                                gap={3}
                                align="flex-start"
                                data-wm-admin-panel={caps.canCreateUsers ? 'create-without-list' : 'remove-only-guidance'}
                            >
                                <p>
                                    {caps.canCreateUsers && caps.canRemoveUsers
                                        ? 'Your current role can add and remove workspace members, but viewing the member directory requires list_users.'
                                        : caps.canCreateUsers
                                          ? 'You can add new members to this site, but listing existing accounts requires list_users.'
                                          : 'Your current role allows removing workspace members, but browsing the member directory requires list_users, adding members requires create_users, and changing site defaults requires manage_options.'}
                                </p>
                                <p>
                                    No additional member records or site settings are exposed on this screen.
                                    {caps.canRemoveUsers &&
                                        ' Ask a site owner to grant list_users if you need to browse accounts before removing them.'}
                                </p>
                                <Button variant="secondary" onClick={() => app.go('roles')}>
                                    Review roles &amp; access
                                </Button>
                            </Flex>
                        )}
                    </Flex>
                </CardBody>
            </Card>
            {adding && <AddMemberDialog close={() => setAdding(false)} onAdded={reload} />}
            {removing && (
                <RemoveMemberDialog
                    member={removing}
                    close={() => setRemoving(null)}
                    onRemoved={reload}
                />
            )}
        </>
    );
}

export function WorkspaceAdmin() {
    const { app } = useWorkspace();
    const caps = adminCapabilities(app.config);
    const panels = adminPanels(caps);

    if (!caps.canAccess || !panels.hasPanel) {
        return (
            <div className="wm-screen">
                <h1>Workspace administration</h1>
                <Notice status="error" isDismissible={false}>
                    You do not have permission to access workspace administration.
                </Notice>
            </div>
        );
    }

    return (
        <Flex
            direction="column"
            expanded={false}
            justify="flex-start"
            gap={6}
            align="stretch"
            className="wm-screen"
        >
            <h1>Workspace administration</h1>
            {panels.showSettings && <SiteDefaultsCard />}
            {panels.showMembersCard && <MembersCard caps={caps} />}
        </Flex>
    );
}
