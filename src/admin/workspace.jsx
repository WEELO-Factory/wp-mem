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
    MenuItem,
    Modal,
    NavigableMenu,
    PanelBody,
    SnackbarList,
} from '@wordpress/components';
import {
    backup,
    chevronDown,
    chevronRight,
    cog,
    database,
    desktop,
    download,
    drawerLeft,
    help,
    home,
    inbox,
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
import { frameState, isWorkspaceEmpty } from './frame.mjs';
import { databaseAccessGuidance, sharedPageGuidance } from './commands.mjs';
import { partitionPages, sidebarRows, toggleExpandedList } from './tree.mjs';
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

const destinations = {
    home: Home,
    inbox: Inbox,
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

function titleOf(item) {
    return item.title || '(Untitled)';
}

function PageTree({ pages, tree, current }) {
    const { app, route } = useWorkspace();
    const { expanded = [], pins = [] } = tree.data;
    const parents = new Set(pages.map((item) => item.parent ?? item.parentId));
    const byId = new Map(pages.map((item) => [item.id, item]));
    const [saving, setSaving] = useState(false);
    const save = async (path, data) => {
        setSaving(true);
        try {
            const response = await post(app, '/tree/' + path, data);
            tree.update((previous) => ({ ...previous, ...response }));
        } catch (error) {
            app.notice(error.message, 'error');
        } finally {
            setSaving(false);
        }
    };
    return sidebarRows({ pages, expanded, current }).map(({ id, depth, expanded: open }) => {
        const title = titleOf(byId.get(id));
        const pinned = pins.includes(id);
        const toggle = () => save('expanded', { expanded: toggleExpandedList(expanded, id) });
        return (
            <Flex key={id} gap={0} style={{ paddingInlineStart: Math.min(depth, 5) * 12 }}>
                {parents.has(id) && (
                    <Button
                        icon={open ? chevronDown : chevronRight}
                        size="small"
                        label={(open ? 'Collapse ' : 'Expand ') + title}
                        aria-expanded={open}
                        disabled={saving}
                        onClick={toggle}
                    />
                )}
                <Button
                    className="wm-page-name"
                    icon={parents.has(id) ? undefined : byId.get(id).postType === 'post' ? postContent : page}
                    data-wm-action="tree-open"
                    data-id={id}
                    title={title}
                    isPressed={route.id === id && !!current}
                    onClick={() => app.go('read', id)}
                    onKeyDown={(event) => {
                        if (parents.has(id) && event.key === (open ? 'ArrowLeft' : 'ArrowRight')) toggle();
                    }}
                >
                    <span>{title}</span>
                </Button>
                <Button
                    icon={pinned ? starFilled : starEmpty}
                    size="small"
                    disabled={saving}
                    label={(pinned ? 'Remove from favorites' : 'Add to favorites') + ' — ' + title}
                    onClick={() => save('pin', { pageId: id, pinned: !pinned })}
                />
            </Flex>
        );
    });
}

function Navigation({ dismiss }) {
    const { app, route, tree, collections, unread, open, current } = useWorkspace();
    const admin = adminCapabilities(app.config);
    const { active, showNew } = frameState({
        active: route.view,
        canCreate: app.config.canCreate,
        canCreatePost: app.config.canCreatePost,
        canAdmin: admin.canAccess,
    });
    const native = useRef();
    const touch = useRef();
    useLayoutEffect(() => {
        const node = document.getElementById('wp-mem-switch');
        if (!node) return;
        native.current.append(node);
        return () => {
            app.root.after(node);
        };
    }, [app]);
    const pages = tree.data?.pages || [];
    const sections = partitionPages(pages);
    const row = (name, label, icon, handle, key = name) => (
        <Button
            key={key}
            icon={icon}
            isPressed={active === name}
            data-wm-action={name}
            onClick={() => {
                dismiss?.();
                handle ? handle() : app.go(name);
            }}
        >
            {label}
        </Button>
    );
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
            <NavigableMenu role="presentation" orientation="vertical" className="wm-destinations">
                <Flex
                    direction="column"
                    expanded={false}
                    justify="flex-start"
                    gap={1}
                    align="stretch"
                    className="wm-nav"
                >
                    <strong>{app.config.siteName}</strong>
                    {row('search', 'Search', search, () => open('search'))}
                    {row('home', 'Home', home)}
                    {row('inbox', unread ? 'Inbox (' + unread + ')' : 'Inbox', inbox)}
                    {showNew && row('new', 'New page', plus)}
                    {app.config.canCreatePost && row('new-post', 'New post', postContent)}
                    {showNew && row('capture', 'Quick capture', pencil, () => open('capture'))}
                </Flex>
                {!tree.data && <Loading resource={tree} />}
                {[
                    ['Favorites', tree.data?.pinItems],
                    ['Recent', tree.data?.recents],
                ].map(
                    ([label, items]) =>
                        items?.length > 0 && (
                            <PanelBody key={label} title={label}>
                                <Flex
                                    direction="column"
                                    expanded={false}
                                    justify="flex-start"
                                    align="stretch"
                                    gap={0}
                                >
                                    {items.map((item) =>
                                        row('read-' + item.id, titleOf(item), page, () => app.go('read', item.id))
                                    )}
                                </Flex>
                            </PanelBody>
                        )
                )}
                <div id="wm-tree">
                    {['personal', 'shared'].map(
                        (name) =>
                            sections[name].length > 0 && (
                                <PanelBody key={name} title={name === 'personal' ? 'Personal' : 'Shared'}>
                                    <PageTree pages={sections[name]} tree={tree} current={current} />
                                </PanelBody>
                            )
                    )}
                </div>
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
                                        controls={db.views.map((view) => ({
                                            title: view.name,
                                            onClick: () => app.go('database', db.id, view.id),
                                        }))}
                                    />
                                )}
                            </Flex>
                        ))}
                        {collections.data?.canCreate &&
                            row('new-database', 'New database', plus, () => open('new-database'))}
                    </Flex>
                </PanelBody>
                <Flex
                    direction="column"
                    expanded={false}
                    justify="flex-start"
                    gap={1}
                    align="stretch"
                    className="wm-nav"
                >
                    {admin.canAccess && row('admin', 'Administration', cog)}
                    {app.config.canManageGuests && row('guests', 'Guests', people)}
                    {showNew && row('import', 'Import', upload, () => open('import'))}
                    {app.config.canExportWorkspace &&
                        row('workspace-export', 'Export workspace', download, () => open('workspace-export'))}
                    {app.config.canManageBackups && row('backup', 'Backup & restore', backup, () => open('backup'))}
                    {row('trash', 'Trash', trash, () => open('trash'))}
                    {row('sessions', 'Devices & sessions', desktop, () => open('sessions'))}
                    {row('roles', 'Roles & access', people)}
                    {row('help', 'Help', help, () => open('help'))}
                </Flex>
            </NavigableMenu>
            <div id="wm-admin" ref={native} />
        </nav>
    );
}

function Home() {
    const { app, tree, collections, open, workspaceEmpty } = useWorkspace();
    const hour = new Date().getHours();
    const greeting =
        hour >= 5 && hour < 12 ? 'Good morning' : hour >= 12 && hour < 18 ? 'Good afternoon' : 'Good evening';
    const name = app.config.userName?.trim().split(/\s+/)[0];
    const groups = [
        ['Recently visited', tree.data?.recents],
        ['Favorites', tree.data?.pinItems],
        ['Pages', tree.data?.pages.filter((item) => item.postType !== 'post')],
        ['Posts', tree.data?.pages.filter((item) => item.postType === 'post')],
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
            {groups.map(([label, items]) => {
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
                                    {titleOf(item)}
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
    const { app, header, compact, toggle, route, drawer } = useWorkspace();
    const { title, ancestors, actions, page, database } = header;
    const controls = (
        <>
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
    const [notices, setNotices] = useState([]);
    const [revision, refresh] = useState(0);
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
    const inbox = useResource('/inbox', revision);
    const unread = inbox.data?.unread || 0;
    const View = destinations[route.view] || Home;

    useLayoutEffect(() => {
        for (const name of Object.keys(destinations))
            app.register(name, (next) => {
                setRoute((previous) => ({ ...next, generation: (previous.generation || 0) + 1 }));
                setHeader({
                    title: {
                        home: 'Home',
                        inbox: 'Inbox',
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
                event.key === '\\' &&
                (event.metaKey || event.ctrlKey) &&
                !event.target.matches?.('input, textarea, [contenteditable]')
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
        collections,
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
                      <Modal title="Workspace" onRequestClose={() => toggle('close')}>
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
        if (this.props.escape) this.props.app.root.after(this.props.escape);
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
    const renderer = createRoot(root);
    await new Promise((resolve, reject) =>
        renderer.render(
            <WorkspaceBoundary app={app} escape={escape} fail={reject}>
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
