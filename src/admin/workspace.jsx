import { createWorkspace } from './boot.mjs';
import { Component, createRoot, useEffect, useLayoutEffect, useRef, useState } from '@wordpress/element';
import {
    Button,
    Card,
    CardBody,
    CardHeader,
    Dropdown,
    DropdownMenu,
    Flex,
    FlexItem,
    MenuGroup,
    MenuItem,
    Modal,
    NavigableMenu,
    PanelBody,
    SnackbarList,
    __experimentalTruncate as Truncate,
} from '@wordpress/components';
import {
    backup,
    chevronDown,
    chevronRight,
    cog,
    commentAuthorAvatar,
    database,
    desktop,
    download,
    drawerLeft,
    help,
    home,
    inbox,
    info,
    moreVertical,
    page,
    pencil,
    people,
    postContent,
    plus,
    search,
    starEmpty,
    starFilled,
    trash,
    upload,
} from '@wordpress/icons';
import { accountIdentity, creationActions, frameState, isWorkspaceEmpty } from './frame.mjs';
import { databaseAccessGuidance, sharedPageGuidance, shouldRouteSidebarToggle } from './commands.mjs';
import {
    disclosureKeyAction,
    favoriteRows,
    pageRowParts,
    partitionPages,
    personalSectionNote,
    sidebarRows,
    titleOf,
} from './tree.mjs';
import { COMPACT_BREAKPOINT, drawerState, preferenceKey } from './responsive.mjs';
import { Workspace, useWorkspace, useResource, Loading, post } from './ui.jsx';
import { Commands, Inbox, CoreCommands } from './commands.jsx';
import { Document } from './document.jsx';
import { Database, Directory, DatabaseDialogs } from './databases.jsx';
import { Sharing, SharingActions, redeem } from './sharing.jsx';
import { SessionsDialog } from './sessions.jsx';
import { Guests } from './guests.jsx';
import { Transfer, TransferActions } from './transfer.jsx';
import { WorkspaceAdmin } from './workspace-admin.jsx';
import { adminCapabilities } from './workspace-admin.mjs';
import { Roles } from './roles.jsx';
import { WorkspaceExport } from './workspace-export.jsx';
import { Backup } from './backup.jsx';
import { Wiki } from './wiki.jsx';

const destinations = {
    home: Home,
    inbox: Inbox,
    wiki: Wiki,
    guests: Guests,
    read: Document,
    edit: Document,
    new: Document,
    'new-post': Document,
    databases: Directory,
    database: Database,
    admin: WorkspaceAdmin,
    roles: Roles,
};

function PageRowLabel({ item, recent }) {
    const { title, suffix } = pageRowParts(item, { recent });
    return (
        <>
            <Truncate title={title}>{title}</Truncate>
            {suffix && <span style={{ whiteSpace: 'pre' }}>{suffix}</span>}
        </>
    );
}

function PageTree({ pages, tree, current }) {
    const { app, collapsedBranches, toggleBranch, setPin, treeBusy } = useWorkspace();
    const { expanded = [], pins = [] } = tree.data;
    const parents = new Set(pages.map((item) => item.parent ?? item.parentId));
    const byId = new Map(pages.map((item) => [item.id, item]));
    return sidebarRows({ pages, expanded, current, collapsed: collapsedBranches }).map(
        ({ id, depth, active, expanded: open }) => {
            const title = titleOf(byId.get(id));
            const pinned = pins.includes(id);
            const hasChildren = parents.has(id);
            const toggle = () => toggleBranch(id, !open);
            return (
                <Flex key={id} gap={0} style={{ paddingInlineStart: Math.min(depth, 5) * 12 }}>
                    {hasChildren && (
                        <Button
                            icon={open ? chevronDown : chevronRight}
                            size="small"
                            data-wm-action="tree-toggle"
                            data-wm-branch-id={id}
                            data-wm-branch-open={open ? 'true' : 'false'}
                            label={(open ? 'Collapse ' : 'Expand ') + title}
                            aria-expanded={open}
                            disabled={treeBusy}
                            onClick={toggle}
                        />
                    )}
                    <Button
                        className="wm-page-name"
                        icon={hasChildren ? undefined : byId.get(id).postType === 'post' ? postContent : page}
                        data-wm-action="tree-open"
                        data-id={id}
                        data-wm-branch-id={hasChildren ? id : undefined}
                        data-wm-branch-open={hasChildren ? (open ? 'true' : 'false') : undefined}
                        title={title}
                        isPressed={active}
                        onClick={() => app.go('read', id)}
                    >
                        <span>{title}</span>
                    </Button>
                    <Button
                        icon={pinned ? starFilled : starEmpty}
                        size="small"
                        disabled={treeBusy}
                        label={(pinned ? 'Remove from favorites' : 'Add to favorites') + ' — ' + title}
                        onClick={() => setPin(id, !pinned)}
                    />
                </Flex>
            );
        }
    );
}

function AccountMenu({ dismiss, canAdmin }) {
    const { app, displayName, open } = useWorkspace();
    const { config, accountLinks } = app;
    const identity = accountIdentity(displayName, config.userLogin);
    return (
        <DropdownMenu
            label="Account menu"
            icon={commentAuthorAvatar}
            toggleProps={{ id: 'wp-mem-account-control' }}
            popoverProps={{ placement: 'top-end', offset: 4, inline: !!dismiss }}
        >
            {({ onClose }) => {
                const action = (id, label, icon, navigate = false) => (
                    <MenuItem
                        data-wm-action={id}
                        icon={icon}
                        onClick={() => {
                            // Core returns focus to the element active when the dialog mounts.
                            // Neither the menu item nor the compact drawer will still exist.
                            document.getElementById(dismiss ? 'wm-toggle' : 'wp-mem-account-control')?.focus();
                            onClose();
                            dismiss?.();
                            if (navigate) app.go(id);
                            else open(id);
                        }}
                    >
                        {label}
                    </MenuItem>
                );
                const link = (id, dialog) => {
                    const item = accountLinks[id];
                    if (!item) return null;
                    if (dialog) return action(id, item.label);
                    return (
                        <MenuItem
                            data-wm-action={id}
                            data-wm-two-factor-status={item.status}
                            href={item.href}
                            disabled={!item.href}
                            onClick={onClose}
                        >
                            {item.label}
                        </MenuItem>
                    );
                };
                return (
                    <MenuGroup label={<span className="wm-identity">{identity}</span>}>
                        {link('account', window.wpMemAccountConfig?.Dialog)}
                        {action('sessions', 'Devices & sessions', desktop)}
                        {link('two-factor')}
                        {link('password')}
                        {config.canCreate && action('import', 'Import', upload)}
                        {config.canExportWorkspace && action('workspace-export', 'Export workspace', download)}
                        {config.canManageBackups && action('backup', 'Backup & restore', backup)}
                        {canAdmin && action('admin', 'Administration', cog, true)}
                        {action('roles', 'Roles & access', people, true)}
                        {config.canManageGuests && action('guests', 'Guests', people, true)}
                        {link('ownership-transfer', window.wpMemOwnershipConfig?.Dialog)}
                        {link('logout')}
                    </MenuGroup>
                );
            }}
        </DropdownMenu>
    );
}

function PersonalInfo({ note, inline }) {
    return (
        <Dropdown
            className="wm-personal-info"
            focusOnMount
            popoverProps={{ placement: 'top-start', shift: true, offset: 4, inline, constrainTabbing: false }}
            renderToggle={({ isOpen, onToggle }) => (
                <Button
                    icon={info}
                    size="small"
                    aria-label="Who can access Personal items?"
                    label={note}
                    showTooltip={!isOpen}
                    tooltipPosition="top right"
                    aria-expanded={isOpen}
                    onClick={onToggle}
                />
            )}
            renderContent={() => <div className="wm-personal-note">{note}</div>}
        />
    );
}

function Navigation({ dismiss }) {
    const { app, route, tree, collections, unread, open, current, toggleBranch, setPin, treeBusy } = useWorkspace();
    const admin = adminCapabilities(app.config);
    const { active } = frameState({
        active: route.view,
        canCreate: app.config.canCreate,
        canCreatePost: app.config.canCreatePost,
        canAdmin: admin.canAccess,
    });
    const touch = useRef();
    const disclosureRef = useRef(null);
    disclosureRef.current = (event) => {
        if (treeBusy) return;
        const trigger = event.target?.closest?.('[data-wm-action="tree-open"], [data-wm-action="tree-toggle"]');
        const branchId = Number(trigger?.dataset?.wmBranchId || 0);
        if (!branchId) return;
        const isOpen = trigger.dataset.wmBranchOpen === 'true';
        const action = disclosureKeyAction({
            key: event.key,
            hasChildren: true,
            expanded: isOpen,
            dir: document.dir,
            altKey: event.altKey,
            ctrlKey: event.ctrlKey,
            metaKey: event.metaKey,
            shiftKey: event.shiftKey,
        });
        if (!action) return;
        event.preventDefault();
        toggleBranch(branchId, action === 'expand');
    };
    const handleNavKeyDown = useRef((event) => disclosureRef.current?.(event)).current;
    const pages = tree.data?.pages || [];
    const sections = partitionPages(pages);
    const favorites = favoriteRows({ pinItems: tree.data?.pinItems, current });
    const recents = tree.data?.recents || [];
    const row = (name, label, icon, handle, key = name, pressed = active === name) => (
        <Button
            key={key}
            icon={icon}
            isPressed={pressed}
            data-wm-action={name}
            onClick={() => {
                dismiss?.();
                handle ? handle() : app.go(name);
            }}
        >
            {label}
        </Button>
    );
    const create = creationActions(app.config, collections.data?.canCreate).map((id) => {
        switch (id) {
            case 'new': return row(id, 'New page', plus);
            case 'new-post': return row(id, 'New post', postContent);
            case 'new-database': return row(id, 'New database', plus, () => open(id));
            case 'capture': return row(id, 'Quick capture', pencil, () => open(id));
        }
    });
    return (
        <nav
            id="wm-sidebar"
            aria-label="Workspace"
            onTouchStart={(e) => {
                touch.current = e.touches[0];
            }}
            onTouchEnd={(e) => {
                const start = touch.current,
                    end = e.changedTouches[0];
                if (
                    start &&
                    end &&
                    Math.abs(start.clientY - end.clientY) < 60 &&
                    (start.clientX - end.clientX) * (document.dir === 'rtl' ? -1 : 1) > 80
                )
                    dismiss?.();
            }}
        >
            <NavigableMenu
                role="presentation"
                orientation="vertical"
                className="wm-destinations"
                onKeyDown={handleNavKeyDown}
            >
                <Flex
                    direction="column"
                    expanded={false}
                    justify="flex-start"
                    gap={1}
                    align="stretch"
                    className="wm-nav"
                >
                    <strong>{app.config.siteName}</strong>
                    {row('home', 'Home', home)}
                    {row('search', 'Search', search, () => open('search'))}
                    {row('inbox', unread ? 'Inbox (' + unread + ')' : 'Inbox', inbox)}
                    {create.length === 1 && create[0]}
                </Flex>
                {create.length > 1 && (
                    <PanelBody title="Create">
                        <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={0}>
                            {create}
                        </Flex>
                    </PanelBody>
                )}
                {!tree.data && <Loading resource={tree} />}
                {favorites.length > 0 && (
                    <PanelBody key="Favorites" title="Favorites">
                        <Flex
                            direction="column"
                            expanded={false}
                            justify="flex-start"
                            align="stretch"
                            gap={0}
                        >
                            {favorites.map((item) => (
                                <Flex key={item.id} gap={0}>
                                    <Button
                                        className="wm-page-name"
                                        icon={item.postType === 'post' ? postContent : page}
                                        isPressed={item.active}
                                        data-wm-action={'read-' + item.id}
                                        data-id={item.id}
                                        title={titleOf(item)}
                                        onClick={() => {
                                            dismiss?.();
                                            app.go('read', item.id);
                                        }}
                                    >
                                        <span>{titleOf(item)}</span>
                                    </Button>
                                    <Button
                                        icon={starFilled}
                                        size="small"
                                        disabled={treeBusy}
                                        label={'Unpin ' + titleOf(item)}
                                        onClick={() => setPin(item.id, false)}
                                    />
                                </Flex>
                            ))}
                        </Flex>
                    </PanelBody>
                )}
                {recents.length > 0 && (
                    <PanelBody key="Recent" title="Recent" initialOpen={false}>
                        <Flex
                            direction="column"
                            expanded={false}
                            justify="flex-start"
                            align="stretch"
                            gap={0}
                        >
                            {recents.map((item) =>
                                row(
                                    'read-' + item.id,
                                    <PageRowLabel item={item} recent />,
                                    item.postType === 'post' ? postContent : page,
                                    () => app.go('read', item.id),
                                    'read-' + item.id,
                                    Boolean(current) && current === item.id
                                )
                            )}
                        </Flex>
                    </PanelBody>
                )}
                <div id="wm-tree">
                    {sections.personal.length > 0 && (
                        <PanelBody className="wm-personal" title={<span className="wm-personal-label">Personal</span>}>
                            {({ opened }) => (
                                <>
                                    <PersonalInfo
                                        note={tree.data.sectionNotes?.personal || personalSectionNote}
                                        inline={!!dismiss}
                                    />
                                    {opened && <PageTree pages={sections.personal} tree={tree} current={current} />}
                                </>
                            )}
                        </PanelBody>
                    )}
                    {sections.shared.length > 0 && (
                        <PanelBody title="Shared">
                            <PageTree pages={sections.shared} tree={tree} current={current} />
                        </PanelBody>
                    )}
                </div>
                <div className="wm-nav">{row('wiki', 'Team Wiki', page)}</div>
                <PanelBody title="Databases">
                    <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={0}>
                        {row('databases', 'All databases', database)}
                        {!collections.data && <Loading resource={collections} />}
                        {collections.data?.databases.map((db) => (
                            <Flex key={db.id} gap={0}>
                                <Button
                                    icon={database}
                                    className="wm-page-name"
                                    title={titleOf(db)}
                                    isPressed={active === 'database' && db.id === route.id}
                                    onClick={() => app.go('database', db.id)}
                                >
                                    <span>{titleOf(db)}</span>
                                </Button>
                                {!!db.views?.length && (
                                    <DropdownMenu
                                        icon={moreVertical}
                                        label={'Views for ' + titleOf(db)}
                                        popoverProps={{ inline: !!dismiss }}
                                        controls={db.views.map((view) => ({
                                            title: view.name,
                                            onClick: () => app.go('database', db.id, view.id),
                                        }))}
                                    />
                                )}
                            </Flex>
                        ))}
                    </Flex>
                </PanelBody>
                <div className="wm-nav">{row('trash', 'Trash', trash, () => open('trash'))}</div>
            </NavigableMenu>
            <Flex id="wm-admin" expanded={false} align="center" justify="space-between" gap={1}>
                <Button
                    icon={help}
                    label="Help"
                    data-wm-action="help"
                    onClick={() => {
                        dismiss?.();
                        open('help');
                    }}
                />
                {app.nativeForm ? (
                    <Button type="submit" form={app.nativeForm} data-wm-switch="native">
                        wp-admin
                    </Button>
                ) : (
                    <Button href={app.config.nativeUrl}>wp-admin</Button>
                )}
                <AccountMenu dismiss={dismiss} canAdmin={admin.canAccess} />
            </Flex>
        </nav>
    );
}

function Home() {
    const { app, tree, collections, open, workspaceEmpty, displayName } = useWorkspace();
    const hour = new Date().getHours();
    const greeting =
        hour >= 5 && hour < 12 ? 'Good morning' : hour >= 12 && hour < 18 ? 'Good afternoon' : 'Good evening';
    const name = displayName?.trim().split(/\s+/)[0];
    const groups = [
        ['Recently visited', tree.data?.recents, true],
        ['Favorites', tree.data?.pinItems],
        ['Pages', tree.data?.pages?.filter((item) => item.postType !== 'post')],
        ['Posts', tree.data?.pages?.filter((item) => item.postType === 'post')],
        ['Databases', collections.data?.databases],
    ];
    return (
        <Flex
            direction="column"
            expanded={false}
            justify="flex-start"
            gap={6}
            align="stretch"
            className="wm-screen"
        >
            <h1>
                {greeting}
                {name ? ', ' + name : ''}
            </h1>
            <Flex justify="flex-start" wrap>
                {app.config.canCreate && (
                    <Button variant="primary" icon={plus} onClick={() => app.go('new')}>
                        New page
                    </Button>
                )}
                {app.config.canCreatePost && (
                    <Button
                        variant={app.config.canCreate ? 'secondary' : 'primary'}
                        icon={postContent}
                        onClick={() => app.go('new-post')}
                    >
                        New post
                    </Button>
                )}
                <Button variant="secondary" icon={search} onClick={() => open('search')}>
                    Search workspace
                </Button>
            </Flex>
            {workspaceEmpty && (
                <Card>
                    <CardHeader>
                        <strong>Looking for shared work?</strong>
                    </CardHeader>
                    <CardBody>
                        <p>{sharedPageGuidance}</p>
                        <p>
                            Check{' '}
                            <Button variant="link" onClick={() => app.go('databases')}>
                                All databases
                            </Button>
                            . {databaseAccessGuidance}
                        </p>
                    </CardBody>
                </Card>
            )}
            {groups.map(([label, items, recent]) => {
                const db = label === 'Databases';
                if (!items?.length) return null;
                return (
                    <Card key={label}>
                        <CardHeader>
                            <strong>{label}</strong>
                            {db && (
                                <Button variant="link" onClick={() => app.go('databases')}>
                                    View all
                                </Button>
                            )}
                        </CardHeader>
                        <CardBody>
                            {items.slice(0, 6).map((item) => (
                                <MenuItem
                                    key={item.id}
                                    icon={db ? database : page}
                                    data-id={item.id}
                                    onClick={() => app.go(db ? 'database' : 'read', item.id)}
                                >
                                    <PageRowLabel item={item} recent={recent} />
                                </MenuItem>
                            ))}
                        </CardBody>
                    </Card>
                );
            })}
        </Flex>
    );
}

function Toolbar() {
    const { app, header, compact, toggle, route, drawer, tree, setPin, treeBusy } = useWorkspace();
    const { title, ancestors, actions, page, database } = header;
    const pinsReady = Array.isArray(tree.data?.pins);
    const isPinned = Boolean(page?.id && pinsReady && tree.data.pins.includes(page.id));
    const controls = (
        <>
            {page?.id && pinsReady && (
                <Button
                    icon={isPinned ? starFilled : starEmpty}
                    isPressed={isPinned}
                    disabled={treeBusy}
                    label={isPinned ? 'Unpin from favorites' : 'Pin to favorites'}
                    onClick={() => setPin(page.id, !isPinned)}
                />
            )}
            {actions}
            {(page || database) && <SharingActions />}
            {(page || database) && <TransferActions />}
        </>
    );
    return (
        <Flex className="wm-toolbar" as="header">
            <Button
                icon={drawerLeft}
                label="Toggle sidebar"
                id="wm-toggle"
                aria-expanded={compact ? drawer.open : !drawer.collapsed}
                onClick={() => toggle('toggle')}
            />
            <Flex id="wm-breadcrumbs" justify="flex-start" wrap>
                {ancestors?.map((a) => (
                    <Button variant="link" key={a.id} onClick={() => app.go('read', a.id)}>
                        {titleOf(a)}
                    </Button>
                ))}
                <span>{title || route.view}</span>
            </Flex>
            {compact && !actions && !page && !database ? null : compact ? (
                <Dropdown
                    renderToggle={({ isOpen, onToggle }) => (
                        <Button
                            id="wm-page-options"
                            icon={moreVertical}
                            label="Page options"
                            onClick={onToggle}
                            aria-expanded={isOpen}
                        />
                    )}
                    renderContent={({ onClose }) => (
                        <Flex
                            direction="column"
                            expanded={false}
                            justify="flex-start"
                            align="stretch"
                            id="wm-page-actions"
                            onClick={(event) => {
                                const button = event.target.closest('button');
                                if (button && !button.hasAttribute('aria-haspopup')) onClose();
                            }}
                        >
                            {controls}
                        </Flex>
                    )}
                />
            ) : (
                <FlexItem>
                    <Flex id="wm-page-actions" wrap justify="flex-end">
                        {controls}
                    </Flex>
                </FlexItem>
            )}
        </Flex>
    );
}

function Shell({ app, ready }) {
    const [route, setRoute] = useState({ view: 'home', id: 0 });
    const [header, setHeader] = useState({});
    const [dialog, open] = useState(null);
    const [displayName, setDisplayName] = useState(app.config.userName);
    const AccountDialog = window.wpMemAccountConfig?.Dialog;
    const OwnershipDialog = window.wpMemOwnershipConfig?.Dialog;
    const [notices, setNotices] = useState([]);
    const [revision, refresh] = useState(0);
    const [collapsedBranches, setCollapsedBranches] = useState([]);
    const [treeBusy, setTreeBusy] = useState(false);
    const [mq] = useState(() => matchMedia('(max-width: ' + COMPACT_BREAKPOINT + 'px)'));
    const [compact, setCompact] = useState(mq.matches);
    const [drawer, setDrawer] = useState(() => {
        let collapsed = false;
        try {
            collapsed = localStorage.getItem(preferenceKey(app.config)) === '1';
        } catch {}
        return { collapsed, open: false };
    });
    const toggle = (event) => setDrawer((previous) => drawerState({ ...previous, event, compact: mq.matches }));
    const current = header.page?.id || (['read', 'edit'].includes(route.view) ? route.id : 0);
    const tree = useResource('/tree', revision);
    const collections = useResource('/databases', revision);
    const inbox = useResource(route.view === 'inbox' ? '/inbox' : '/inbox?summary=1', revision);
    const unread = inbox.data?.unread || 0;
    const View = destinations[route.view] || Home;

    const toggleBranch = async (pageId, nextOpen) => {
        setTreeBusy(true);
        try {
            const response = await post(app, '/tree/expanded', { pageId, expanded: nextOpen });
            setCollapsedBranches((previous) =>
                nextOpen
                    ? previous.filter((item) => item !== pageId)
                    : previous.includes(pageId)
                      ? previous
                      : [...previous, pageId]
            );
            tree.update((previous) => ({ ...previous, ...response }));
        } catch (error) {
            app.notice(error.message, 'error');
        } finally {
            setTreeBusy(false);
        }
    };

    const setPin = async (pageId, pinned) => {
        setTreeBusy(true);
        try {
            const response = await post(app, '/tree/pin', { pageId, pinned });
            tree.update((previous) => ({ ...previous, ...response }));
        } catch (error) {
            app.notice(error.message, 'error');
        } finally {
            setTreeBusy(false);
        }
    };

    useEffect(() => {
        setCollapsedBranches([]);
    }, [route.generation, current]);

    useLayoutEffect(() => {
        for (const name of Object.keys(destinations))
            app.register(name, (next) => {
                // A grant may have been revoked since the previous visit in this tab.
                if (name === 'inbox') tree.retry();
                setRoute((previous) => ({ ...next, generation: (previous.generation || 0) + 1 }));
                setHeader({
                    title: {
                        home: 'Home',
                        inbox: 'Inbox',
                        wiki: 'Team Wiki',
                        guests: 'Guests',
                        new: 'New page',
                        'new-post': 'New post',
                        databases: 'Databases',
                        admin: 'Workspace administration',
                        roles: 'Roles & access',
                    }[name],
                });
                open(null);
                toggle('navigate');
            });
        let id = 0;
        const off = app.on('notice', ({ message, actions, type }) => {
            const item = { id: String(++id), content: message, actions, status: type };
            setNotices((items) => [...items.slice(-2), item]);
        });
        const saved = app.on('saved', (next) => {
            setRoute((previous) =>
                previous.view === next.view && previous.id === next.id ? previous : { ...previous, ...next }
            );
        });
        const changed = app.on('pages-changed', () => refresh((n) => n + 1));
        const resize = () => {
            setCompact(mq.matches);
            toggle('resize');
        };
        mq.addEventListener('change', resize);
        document.body.classList.add('wp-mem-ready');
        ready();
        redeem(app);
        return () => {
            off();
            saved();
            changed();
            mq.removeEventListener('change', resize);
        };
    }, [app]);
    useEffect(() => {
        app.root.classList.toggle('wm-collapsed', !compact && drawer.collapsed);
        app.root.classList.toggle('wm-drawer-open', compact && drawer.open);
        try {
            localStorage.setItem(preferenceKey(app.config), drawer.collapsed ? '1' : '0');
        } catch {}
    }, [compact, drawer]);
    useEffect(() => {
        if (!current || !header.page) return;
        let active = true;
        post(app, '/tree/visit', { pageId: current })
            .then((result) => {
                if (active) tree.update((t) => ({ ...t, recents: result.recents }));
            })
            .catch((e) => app.notice(e.message, 'error'));
        return () => {
            active = false;
        };
    }, [header.page?.id, current]);
    useEffect(() => {
        const keydown = (event) => {
            if (
                shouldRouteSidebarToggle({
                    defaultPrevented: event.defaultPrevented,
                    isComposing: event.isComposing,
                    key: event.key,
                    code: event.code,
                    keyCode: event.keyCode,
                    metaKey: event.metaKey,
                    ctrlKey: event.ctrlKey,
                    altKey: event.altKey,
                    shiftKey: event.shiftKey,
                    target: event.target,
                    hasOpenOverlay: Boolean(
                        document.querySelector('[role="dialog"]:not(.wm-sidebar-modal), [role="menu"]')
                    ),
                })
            ) {
                event.preventDefault();
                toggle('toggle');
            }
        };
        document.addEventListener('keydown', keydown);
        return () => document.removeEventListener('keydown', keydown);
    }, []);

    const context = {
        app,
        route,
        header,
        setHeader,
        current,
        tree,
        collapsedBranches,
        toggleBranch,
        setPin,
        treeBusy,
        collections,
        displayName,
        workspaceEmpty: isWorkspaceEmpty(tree.data, collections.data),
        inbox,
        unread,
        compact,
        toggle,
        drawer,
        open,
        dialog,
        close: () => open(null),
        revision,
    };
    const remove = (id) => setNotices((items) => items.filter((n) => n.id !== id));
    return (
        <Workspace.Provider value={context}>
            {compact
                ? drawer.open && (
                      <Modal className="wm-sidebar-modal" title="Workspace" size="small" onRequestClose={() => toggle('close')}>
                          <Navigation dismiss={() => toggle('close')} />
                      </Modal>
                  )
                : !drawer.collapsed && <Navigation />}
            <Sharing>
                <main id="wm-main">
                    <Toolbar />
                    <div id="wm-content" key={route.generation}>
                        <View />
                    </div>
                    <div className="wm-notifications">
                        <SnackbarList notices={notices} onRemove={remove} />
                    </div>
                </main>
                {window.wp?.commands?.CommandMenu &&
                    window.wp.commands.useCommands &&
                    window.wp.commands.useCommandLoader && (
                        <>
                            <window.wp.commands.CommandMenu />
                            <CoreCommands />
                        </>
                    )}
                <Commands />
                <DatabaseDialogs />
            </Sharing>
            <Transfer />
            {dialog === 'account' && AccountDialog && (
                <AccountDialog onClose={context.close} onNameChange={setDisplayName} />
            )}
            {dialog === 'ownership-transfer' && OwnershipDialog && <OwnershipDialog onClose={context.close} />}
            <SessionsDialog />
            <WorkspaceExport />
            <Backup />
        </Workspace.Provider>
    );
}

// Keep the signed admin switch available even if a component fails after boot.
class WorkspaceBoundary extends Component {
    state = { failed: false };
    static getDerivedStateFromError() {
        return { failed: true };
    }
    componentDidCatch(error) {
        document.body.classList.remove('wp-mem-ready');
        this.props.fail(error);
    }
    render() {
        return this.state.failed ? (
            <p>The workspace could not load. You can still open WordPress admin.</p>
        ) : (
            this.props.children
        );
    }
}

export async function boot(root, config, apiFetch) {
    const app = createWorkspace(root, config, apiFetch);
    const escape = document.getElementById('wp-mem-switch');
    // Keep signed forms and the no-script fallback in place. Use only the links
    // WordPress rendered for this account, including a non-clickable 2FA status.
    app.nativeForm = escape?.querySelector('#wp-mem-native-form')?.id;
    app.accountLinks = Object.fromEntries(
        Array.from(escape?.querySelectorAll('[data-wm-account-link]') || [], (item) => [
            item.dataset.wmAccountLink,
            { label: item.textContent, href: item.href, status: item.dataset.wmTwoFactorStatus },
        ])
    );
    const renderer = createRoot(root);
    await new Promise((resolve, reject) =>
        renderer.render(
            <WorkspaceBoundary fail={reject}>
                <Workspace.Provider value={{ app }}>
                    <Shell app={app} ready={resolve} />
                </Workspace.Provider>
            </WorkspaceBoundary>
        )
    );
    await app.start();
    return app;
}

if (window.wpMemConfig) {
    const root = document.getElementById('wp-mem-root');
    boot(root, window.wpMemConfig, window.wp.apiFetch).catch((error) => {
        document.body.classList.remove('wp-mem-ready');
        console.error(error);
    });
}
