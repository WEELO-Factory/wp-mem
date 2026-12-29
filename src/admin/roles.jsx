import { useEffect, useMemo, useState } from '@wordpress/element';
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
import { Loading, post, query, useResource, useSubmit, useWorkspace } from './ui.jsx';
import {
    canSubmitRoleChange,
    capabilityGroups,
    DEFAULT_MEMBER_ROLES_VIEW,
    editableRoleOptions,
    memberRolesQueryParams,
    nextMemberRolesView,
    roleFilterFromView,
    roleLabels,
} from './roles.mjs';

const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
const listLayouts = { list: {} };

function CapabilityList({ capabilities, catalog }) {
    const groups = capabilityGroups(capabilities, catalog);
    return (
        <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={3}>
            {[
                ['Workspace administration', groups.administration],
                ['Workspace content', groups.content],
            ].map(([heading, items]) => (
                <div key={String(heading)}>
                    <strong>{heading}</strong>
                    <ul>
                        {(Array.isArray(items) ? items : []).map((item) => (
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
                    {member.isGuest && <p>{member.roleDescription}</p>}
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

function MemberRolesList({ membersResource, view, onChangeView, roleDefinitions, catalog, onSaved }) {
    const DataViews = window.wpMemDataViews?.DataViews;
    const data = membersResource.data;
    const items = data?.members || [];
    const total = Number(data?.total || 0);
    const totalPages = Number(data?.totalPages || 1);
    const roleFilter = roleFilterFromView(view);

    const fields = useMemo(
        () => [
            {
                id: 'displayName',
                label: 'Member',
                type: 'text',
                enableGlobalSearch: true,
                enableSorting: false,
                filterBy: false,
            },
            {
                id: 'role',
                label: 'Role',
                type: 'text',
                enableSorting: false,
                elements: (roleDefinitions || []).map((role) => ({
                    value: role.slug,
                    label: role.name,
                })),
                filterBy: { operators: ['is'] },
                getValue: ({ item }) => item.primaryRole || '',
            },
            {
                id: 'tier',
                label: 'Access tier',
                type: 'text',
                enableSorting: false,
                filterBy: false,
                getValue: ({ item }) => item.tierLabel || '',
            },
        ],
        [roleDefinitions]
    );

    const listBody =
        items.length === 0 ? (
            <p>No site members match this filter.</p>
        ) : (
            <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={3}>
                {items.map((member) => (
                    <MemberRow
                        key={member.id}
                        member={member}
                        editableRoles={data.editableRoles}
                        canManageRoles={data.canManageRoles}
                        catalog={catalog}
                        onSaved={onSaved}
                    />
                ))}
            </Flex>
        );

    if (DataViews) {
        return (
            <DataViews
                data={items}
                fields={fields}
                view={view}
                defaultLayouts={listLayouts}
                config={{ perPageSizes: [10, 20, 50, 100] }}
                getItemId={(item) => String(item.id)}
                isLoading={membersResource.pending}
                paginationInfo={{ totalItems: total, totalPages }}
                onChangeView={onChangeView}
            >
                <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={3}>
                    <Flex wrap justify="space-between" align="center" gap={2}>
                        <Flex expanded={false} wrap align="center" gap={2}>
                            <DataViews.Search label="Filter members" />
                            <DataViews.FiltersToggle />
                        </Flex>
                        <DataViews.ViewConfig />
                    </Flex>
                    <DataViews.FiltersToggled />
                    {membersResource.error && (
                        <Notice status="error" isDismissible={false}>
                            {membersResource.error.message || 'Could not load site members.'}
                        </Notice>
                    )}
                    {listBody}
                    <DataViews.Footer />
                </Flex>
            </DataViews>
        );
    }

    const roleOptions = [
        { label: 'All roles', value: '' },
        ...(roleDefinitions || []).map((role) => ({ label: role.name, value: role.slug })),
    ];

    return (
        <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={3}>
            <Flex wrap gap={3} align="flex-end">
                <FlexItem isBlock>
                    <SearchControl
                        {...sizes}
                        label="Filter members"
                        value={view.search || ''}
                        onChange={(search) => onChangeView({ ...view, search })}
                    />
                </FlexItem>
                <SelectControl
                    {...sizes}
                    label="Role"
                    value={roleFilter}
                    options={roleOptions}
                    onChange={(slug) =>
                        onChangeView({
                            ...view,
                            filters: slug ? [{ field: 'role', operator: 'is', value: slug }] : [],
                        })
                    }
                />
            </Flex>
            {listBody}
            <Flex justify="space-between" align="center" wrap>
                <span>
                    {total} {total === 1 ? 'member' : 'members'} · Page {view.page} of {totalPages}
                </span>
                <Flex expanded={false} gap={2}>
                    <Button
                        variant="secondary"
                        size="small"
                        disabled={view.page <= 1}
                        onClick={() => onChangeView({ ...view, page: Math.max(1, view.page - 1) })}
                    >
                        Previous
                    </Button>
                    <Button
                        variant="secondary"
                        size="small"
                        disabled={view.page >= totalPages}
                        onClick={() => onChangeView({ ...view, page: Math.min(totalPages, view.page + 1) })}
                    >
                        Next
                    </Button>
                </Flex>
            </Flex>
        </Flex>
    );
}

export function Roles() {
    const [serial, setSerial] = useState(0);
    const [view, setView] = useState(DEFAULT_MEMBER_ROLES_VIEW);
    const me = useResource('/roles/me', serial);
    const canReview = Boolean(me.data?.permissions?.canReviewMembers);
    const membersPath = canReview ? query('/roles/members', memberRolesQueryParams(/** @type {typeof DEFAULT_MEMBER_ROLES_VIEW} */ (view))) : null;
    const members = useResource(membersPath, serial, 0, true);

    if (!me.data) {
        return (
            <div className="wm-screen">
                <Loading resource={me} />
            </div>
        );
    }

    const { user, roleDefinitions, capabilityCatalog, pageGrantsNote } = me.data;
    const reloadAll = () => setSerial((n) => n + 1);
    const handleViewChange = (next) =>
        setView((current) =>
            /** @type {typeof DEFAULT_MEMBER_ROLES_VIEW} */ (
                nextMemberRolesView(/** @type {typeof DEFAULT_MEMBER_ROLES_VIEW} */ (current), next)
            )
        );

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
                            Signed in as <strong>{user.displayName}</strong>.{' '}
                            {user.isGuest ? (
                                user.roleDescription
                            ) : (
                                <>
                                    Workspace ownership is determined by effective WordPress capabilities (
                                    <code>manage_options</code> and <code>promote_users</code>), not by role names
                                    alone.
                                </>
                            )}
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
                            <MemberRolesList
                                membersResource={members}
                                view={view}
                                onChangeView={handleViewChange}
                                roleDefinitions={roleDefinitions}
                                catalog={capabilityCatalog}
                                onSaved={reloadAll}
                            />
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
