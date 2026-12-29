import { useState } from '@wordpress/element';
import {
    Button,
    Card,
    CardBody,
    CardHeader,
    Flex,
    FlexItem,
    Modal,
    Notice,
    SearchControl,
    SelectControl,
} from '@wordpress/components';
import { database as databaseIcon, page as pageIcon, postContent } from '@wordpress/icons';
import { Loading, post, query, useResource, useSubmit, useWorkspace } from './ui.jsx';
import {
    accountScopeLabel,
    groupInventoryItems,
    guestSummaryLine,
    itemRoute,
    levelLabel,
    objectTypeLabel,
    revokeActionLabel,
    revokeAllNotice,
    sourceLabel,
    stateLabel,
} from './guests.mjs';

const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

export function Guests() {
    const { app } = useWorkspace();
    const [stateFilter, setStateFilter] = useState('all');
    const [search, setSearch] = useState('');
    const [pageNum, setPageNum] = useState(1);
    const [refreshKey, setRefreshKey] = useState(0);
    const [confirmGuest, setConfirmGuest] = useState(null);
    const { run, busy, error } = useSubmit();

    const path = query('/guests', {
        state: stateFilter,
        guest: search.trim(),
        page: pageNum,
        per_page: 25,
    });
    const inventory = useResource(path, refreshKey, search ? 200 : 0);

    const reload = () => {
        setRefreshKey((n) => n + 1);
        app.emit('pages-changed');
    };

    const revokeSingle = (item) =>
        run(async () => {
            const result = await post(app, '/guests/revoke', {
                page_id: item.pageId,
                record_kind: item.recordKind,
                record_id: item.recordId,
            });
            if (result.alreadyEnded) {
                app.notice('That access had already ended.');
            } else if (item.recordKind === 'invite') {
                app.notice(`Invitation cancelled for ${item.guestEmail || item.guestName}.`);
            } else {
                app.notice(`Revoked ${item.guestName}'s access to ${item.pageTitle}.`);
            }
            reload();
        });

    const revokeAll = (guest) =>
        run(async () => {
            const payload = { guest_key: guest.guestKey };
            if (guest.userId > 0) payload.user_id = guest.userId;
            if (guest.email) payload.email = guest.email;
            try {
                const result = await post(app, '/guests/revoke-all', payload);
                setConfirmGuest(null);
                const notice = revokeAllNotice(guest, result);
                app.notice(notice.message, notice.type === 'error' ? 'error' : undefined);
                reload();
            } catch (err) {
                setConfirmGuest(null);
                reload();
                throw err;
            }
        });

    const data = inventory.data;
    const counts = data?.counts || { total: 0, active: 0, pending: 0, ended: 0, guests: 0 };
    const pagination = data?.pagination || { page: 1, totalPages: 1, totalItems: 0, hasMore: false };
    const groups = groupInventoryItems(data);

    const stateOptions = [
        { value: 'all', label: `All (${counts.total})` },
        { value: 'open', label: `Active & pending (${counts.active + counts.pending})` },
        { value: 'active', label: `Active (${counts.active})` },
        { value: 'pending', label: `Pending (${counts.pending})` },
        { value: 'ended', label: `Ended (${counts.ended})` },
    ];

    return (
        <Flex
            direction="column"
            expanded={false}
            justify="flex-start"
            gap={5}
            align="stretch"
            className="wm-screen"
            data-wm-view="guests"
        >
            <div>
                <h1>Guest access</h1>
                <p>
                    Review pending invitations, active grants, and ended access across pages, posts, records, and
                    databases you manage. Revoking access updates permissions immediately without deleting the
                    guest&rsquo;s WordPress account.
                </p>
            </div>

            {error && (
                <Notice status="error" isDismissible={false}>
                    {error}
                </Notice>
            )}

            <Flex wrap gap={3} align="flex-end" justify="flex-start">
                <FlexItem>
                    <SelectControl
                        {...sizes}
                        label="State"
                        value={stateFilter}
                        options={stateOptions}
                        onChange={(next) => {
                            setStateFilter(next);
                            setPageNum(1);
                        }}
                    />
                </FlexItem>
                <FlexItem isBlock style={{ minWidth: 'min(260px, 100%)' }}>
                    <SearchControl
                        __nextHasNoMarginBottom
                        label="Filter guests"
                        placeholder="Filter by guest name or email"
                        value={search}
                        onChange={(next) => {
                            setSearch(next);
                            setPageNum(1);
                        }}
                    />
                </FlexItem>
            </Flex>

            {!data ? (
                <Loading resource={inventory} />
            ) : groups.length === 0 ? (
                <Card>
                    <CardBody>
                        <p>
                            {search.trim() || stateFilter !== 'all'
                                ? 'No guest access records match the current filters.'
                                : 'No guests have been invited or granted access to pages you manage.'}
                        </p>
                    </CardBody>
                </Card>
            ) : (
                <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                    {groups.map(({ guest, items }) => (
                        <Card key={guest.guestKey} data-guest-key={guest.guestKey}>
                            <CardHeader>
                                <Flex wrap gap={3} align="center" justify="space-between" style={{ width: '100%' }}>
                                    <div style={{ minWidth: 0, maxWidth: '100%', overflowWrap: 'anywhere' }}>
                                        <strong>{guest.name}</strong>
                                        {accountScopeLabel(guest) && (
                                            <small> · {accountScopeLabel(guest)}</small>
                                        )}
                                        {guest.email && guest.email !== guest.name && (
                                            <div>
                                                <small>{guest.email}</small>
                                            </div>
                                        )}
                                        <div>
                                            <small>{guestSummaryLine(guest)}</small>
                                        </div>
                                    </div>
                                    {guest.revocableCount > 0 && (
                                        <Button
                                            variant="secondary"
                                            isDestructive
                                            disabled={busy}
                                            onClick={() => setConfirmGuest(guest)}
                                        >
                                            Remove all access
                                        </Button>
                                    )}
                                </Flex>
                            </CardHeader>
                            <CardBody>
                                <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                                    {items.map((item) => (
                                        <Flex
                                            key={item.entryId}
                                            wrap
                                            gap={3}
                                            align="center"
                                            justify="space-between"
                                            data-entry-id={item.entryId}
                                            data-state={item.state}
                                        >
                                            <FlexItem style={{ minWidth: 0, maxWidth: '100%' }}>
                                                <Flex gap={2} align="center" justify="flex-start" wrap>
                                                    <Button
                                                        variant="link"
                                                        className="wm-wrap-link"
                                                        icon={
                                                            item.pageType === 'wp_mem_db'
                                                                ? databaseIcon
                                                                : item.pageType === 'post'
                                                                  ? postContent
                                                                  : pageIcon
                                                        }
                                                        onClick={() => app.go(itemRoute(item), item.pageId)}
                                                    >
                                                        {item.pageTitle}
                                                    </Button>
                                                    <span>
                                                        {[
                                                            objectTypeLabel(item.pageType),
                                                            levelLabel(item.level),
                                                            sourceLabel(item.source),
                                                            stateLabel(item.state, item.stateReason),
                                                        ]
                                                            .filter(Boolean)
                                                            .join(' · ')}
                                                    </span>
                                                </Flex>
                                            </FlexItem>
                                            {item.revocable && (
                                                <Button
                                                    variant="tertiary"
                                                    isDestructive
                                                    disabled={busy}
                                                    aria-label={`${revokeActionLabel(item.recordKind)} ${item.pageTitle} for ${guest.name}`}
                                                    onClick={() => revokeSingle(item)}
                                                >
                                                    {revokeActionLabel(item.recordKind)}
                                                </Button>
                                            )}
                                        </Flex>
                                    ))}
                                </Flex>
                            </CardBody>
                        </Card>
                    ))}
                </Flex>
            )}

            {data && pagination.totalPages > 1 && (
                <Flex justify="space-between" align="center" wrap gap={2}>
                    <Button
                        variant="secondary"
                        disabled={busy || pagination.page <= 1}
                        onClick={() => setPageNum((p) => Math.max(1, p - 1))}
                    >
                        Previous
                    </Button>
                    <span>
                        Page {pagination.page} of {pagination.totalPages}
                    </span>
                    <Button
                        variant="secondary"
                        disabled={busy || !pagination.hasMore}
                        onClick={() => setPageNum((p) => p + 1)}
                    >
                        Next
                    </Button>
                </Flex>
            )}

            {confirmGuest && (
                <Modal
                    title={`Remove all access for ${confirmGuest.name}?`}
                    onRequestClose={() => !busy && setConfirmGuest(null)}
                    isDismissible={!busy}
                >
                    <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                        <p>
                            This immediately revokes all remaining pending invitations ({confirmGuest.pendingCount}) and
                            active grants ({confirmGuest.activeCount}) for{' '}
                            <strong>{confirmGuest.email || confirmGuest.name}</strong> across pages, posts, records, and
                            databases you manage. Their WordPress account and other guests&rsquo; access will not be
                            affected.
                        </p>
                        <Flex justify="flex-end" wrap gap={2}>
                            <Button variant="tertiary" disabled={busy} onClick={() => setConfirmGuest(null)}>
                                Cancel
                            </Button>
                            <Button
                                variant="primary"
                                isDestructive
                                disabled={busy}
                                isBusy={busy}
                                onClick={() => revokeAll(confirmGuest)}
                            >
                                Confirm removal
                            </Button>
                        </Flex>
                    </Flex>
                </Modal>
            )}
        </Flex>
    );
}
