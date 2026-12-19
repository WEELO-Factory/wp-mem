import { useEffect, useState } from '@wordpress/element';
import {
    Button,
    Card,
    CardBody,
    CardHeader,
    Flex,
    FlexItem,
    Notice,
    PanelBody,
    SearchControl,
    SelectControl,
} from '@wordpress/components';
import { Loading, post, useResource, useSubmit, useWorkspace } from './ui.jsx';
import { canSubmitRoleChange, capabilityGroups, editableRoleOptions, filterMembers, roleLabels } from './roles.mjs';

const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

function CapabilityList({ capabilities, catalog }) {
    const groups = capabilityGroups(capabilities, catalog);
    return (
        <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={3}>
            {[
                ['Workspace administration', groups.administration],
                ['Workspace content', groups.content],
            ].map(([heading, items]) => (
                <div key={heading}>
                    <strong>{heading}</strong>
                    <ul>
                        {items.map((item) => (
                            <li key={item.key}>
                                <strong>{item.allowed ? 'Allowed' : 'Not allowed'}</strong> — {item.label}:{' '}
                                {item.description}
                            </li>
                        ))}
                    </ul>
                </div>
            ))}
        </Flex>
    );
}

function MemberRow({ member, editableRoles, canManageRoles, catalog, onSaved }) {
    const { app } = useWorkspace();
    const { run, busy, error } = useSubmit();
    const [selectedRole, setSelectedRole] = useState(member.primaryRole || '');

    useEffect(() => {
        setSelectedRole(member.primaryRole || '');
    }, [member.primaryRole, member.id]);

    const options = editableRoleOptions(editableRoles, member);
    const showControls = canManageRoles && member.canChangeRole && options.length > 0;
    const submitEnabled = canSubmitRoleChange(member, selectedRole, busy);

    const save = () =>
        run(async () => {
            const result = await post(app, '/roles/members/' + member.id, { role: selectedRole });
            const nextRole = roleLabels(result.member);
            app.notice(
                `Updated ${member.displayName} to ${nextRole} (${result.member.tierLabel}). Individual page grants remain unchanged.`,
                'success'
            );
            onSaved();
        });

    return (
        <Card data-wm-member-id={member.id} data-wm-member-tier={member.tier}>
            <CardHeader>
                <Flex justify="space-between" align="center" wrap>
                    <FlexItem>
                        <strong>{member.displayName}</strong>{' '}
                        <span>
                            ({member.login}) · {member.tierLabel} · {roleLabels(member)}
                        </span>
                    </FlexItem>
                    {member.isCurrentUser && <span>You</span>}
                </Flex>
            </CardHeader>
            <CardBody>
                <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={3}>
                    {member.isLastOwner && (
                        <Notice status="warning" isDismissible={false}>
                            Last workspace owner — promote another member to an owner role before demoting this account.
                        </Notice>
                    )}
                    {member.hasMultipleRoles && (
                        <p>
                            This account holds multiple WordPress roles ({roleLabels(member)}). Effective capabilities
                            combine all assigned roles; saving a new role replaces them with the selected site role.
                        </p>
                    )}
                    {showControls && (
                        <Flex align="flex-end" justify="flex-start" wrap gap={3}>
                            <FlexItem>
                                <SelectControl
                                    {...sizes}
                                    label={'Role for ' + member.displayName}
                                    value={selectedRole}
                                    options={options}
                                    disabled={busy}
                                    onChange={setSelectedRole}
                                />
                            </FlexItem>
                            <Button
                                variant="primary"
                                disabled={!submitEnabled}
                                isBusy={busy}
                                onClick={save}
                            >
                                Save role
                            </Button>
                        </Flex>
                    )}
                    {error && (
                        <Notice status="error" isDismissible={false}>
                            {error}
                        </Notice>
                    )}
                    <PanelBody title={'Effective capabilities for ' + member.displayName} initialOpen={false}>
                        <CapabilityList capabilities={member.capabilities} catalog={catalog} />
                    </PanelBody>
                </Flex>
            </CardBody>
        </Card>
    );
}

export function Roles() {
    const [serial, setSerial] = useState(0);
    const [search, setSearch] = useState('');
    const me = useResource('/roles/me', serial);
    const canReview = Boolean(me.data?.permissions?.canReviewMembers);
    const members = useResource(canReview ? '/roles/members' : null, serial);

    if (!me.data) {
        return (
            <div className="wm-screen">
                <Loading resource={me} />
            </div>
        );
    }

    const { user, roleDefinitions, capabilityCatalog, pageGrantsNote } = me.data;
    const visibleMembers = filterMembers(members.data?.members || [], search);
    const reloadAll = () => setSerial((n) => n + 1);

    return (
        <Flex
            direction="column"
            expanded={false}
            justify="flex-start"
            gap={6}
            align="stretch"
            className="wm-screen"
        >
            <div>
                <h1>Roles &amp; access</h1>
                <p>{pageGrantsNote}</p>
            </div>

            <Card data-wm-section="my-role" data-wm-tier={user.tier}>
                <CardHeader>
                    <strong>
                        Your access · {user.tierLabel} ({roleLabels(user)})
                    </strong>
                </CardHeader>
                <CardBody>
                    <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={3}>
                        <p>
                            Signed in as <strong>{user.displayName}</strong>. Workspace ownership is determined by
                            effective WordPress capabilities (<code>manage_options</code> and{' '}
                            <code>promote_users</code>), not by role names alone.
                        </p>
                        <CapabilityList capabilities={user.capabilities} catalog={capabilityCatalog} />
                    </Flex>
                </CardBody>
            </Card>

            {canReview && (
                <section aria-label="Workspace members" data-wm-section="member-roles">
                    <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={4}>
                        <div>
                            <h2>Member roles</h2>
                            {members.data && (
                                <p>
                                    Workspace owners on this site: <strong>{members.data.ownerCount}</strong>. At least
                                    one owner must remain on this site.
                                </p>
                            )}
                        </div>
                        {!members.data ? (
                            <Loading resource={members} />
                        ) : (
                            <>
                                <SearchControl
                                    {...sizes}
                                    label="Filter members"
                                    value={search}
                                    onChange={setSearch}
                                />
                                {visibleMembers.length === 0 ? (
                                    <p>No site members match this filter.</p>
                                ) : (
                                    visibleMembers.map((member) => (
                                        <MemberRow
                                            key={member.id}
                                            member={member}
                                            editableRoles={members.data.editableRoles}
                                            canManageRoles={members.data.canManageRoles}
                                            catalog={capabilityCatalog}
                                            onSaved={reloadAll}
                                        />
                                    ))
                                )}
                            </>
                        )}
                    </Flex>
                </section>
            )}

            <section aria-label="Site role definitions" data-wm-section="role-definitions">
                <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={3}>
                    <h2>What each site role allows</h2>
                    {roleDefinitions.map((role) => (
                        <PanelBody
                            key={role.slug}
                            title={`${role.name} (${role.slug}) — ${role.tierLabel}`}
                            initialOpen={false}
                        >
                            <CapabilityList capabilities={role.capabilities} catalog={capabilityCatalog} />
                        </PanelBody>
                    ))}
                </Flex>
            </section>
        </Flex>
    );
}
