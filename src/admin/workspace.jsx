import { createWorkspace } from './boot.mjs';
import { Component, createRef, createRoot, useEffect, useLayoutEffect, useReducer, useRef, useState } from '@wordpress/element';
import { SVG } from '@wordpress/primitives';
import {
    Button,
    Card,
    CardBody,
    CardHeader,
    Dashicon,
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
    check,
    chevronDown,
    chevronRight,
    commentAuthorAvatar,
    desktop,
    download,
    drawerLeft,
    help,
    inbox,
    info,
    moreVertical,
    pencil,
    starEmpty,
    starFilled,
    styles,
    upload,
    wordpress,
} from '@wordpress/icons';
import { accountIdentity, creationActions, frameState, isWorkspaceEmpty, itemIconName, nextWorkspaceRoute } from './frame.mjs';
import { databaseAccessGuidance, searchLabels, sharedPageGuidance, shouldRouteSidebarToggle } from './commands.mjs';
import {
    databaseNavigation,
    disclosureKeyAction,
    favoriteRows,
    pageRowParts,
    partitionPages,
    personalSectionNote,
    reduceSidebarTree,
    sidebarRows,
    titleOf,
    treeAccessDenied,
} from './tree.mjs';
import {
    COMPACT_BREAKPOINT,
    SIDEBAR_DRAWER_MEDIA_QUERY,
    compactActionLabel,
    computeSafeAreaTrim,
    drawerState,
    preferenceKey,
    shouldCloseCompactOptions,
} from './responsive.mjs';
import { Workspace, useWorkspace, useResource, Loading, post } from './ui.jsx';
import { Commands, Inbox, CoreCommands } from './commands.jsx';
import { Document } from './document.jsx';
import { Database, Directory, DatabaseDialogs, HomeAssignments } from './databases.jsx';
import { assignmentDatabases } from './databases.mjs';
import { DragHandle, ReorderHint, useSectionReorder } from './reorder.jsx';
import {
    HOME_SECTION_DEFAULTS,
    SIDEBAR_SECTION_DEFAULTS,
    areTreeSectionsContiguous,
    normalizeSectionOrder,
    orderSections,
} from './section-order.mjs';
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
import { visibleWikiShortcuts, wikiShortcutFocusTarget } from './wiki.mjs';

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

/**
 * @param {{ item: any, recent?: any, emptyDraft?: any }} props
 */
function PageRowLabel({ item, recent, emptyDraft }) {
    const { title, suffix } = pageRowParts(item, { recent, emptyDraft });
    return (
        <>
            {item.sourceIcon && <span aria-hidden="true">{item.sourceIcon}</span>}
            <Truncate className="wm-item-title" title={title}>{title}</Truncate>
            {suffix && <span style={{ whiteSpace: 'pre', flexShrink: 0 }}>{suffix}</span>}
        </>
    );
}

function adminIcon(name) {
    const id = 'wp-mem-icon-' + name;
    if (!document.getElementById(id)) return <Dashicon icon={name} aria-hidden="true" />;
    return <SVG viewBox="0 0 24 24"><use href={'#' + id} /></SVG>;
}

function itemIcon(postType) {
    return adminIcon(itemIconName(postType));
}

/**
 * @param {{ item: any, postType?: any, recent?: any, [key: string]: any }} props
 */
function SidebarItem({ item, postType = item.postType, recent, ...props }) {
    // Through WordPress 7.1, Button treats a single element as an icon-only button.
    return (
        <Button className="wm-page-name has-text" icon={itemIcon(postType)} title={titleOf(item)} {...props}>
            <PageRowLabel item={item} recent={recent} />
        </Button>
    );
}

function PageTree({ pages, tree, current }) {
    const { app, collapsedBranches, toggleBranch, setPin, treeBusy } = useWorkspace();
    const { expanded = [], pins = [] } = tree.data;
    const parents = new Set(pages.map((item) => item.parent ?? item.parentId));
    const byId = new Map(pages.map((item) => [item.id, item]));
    return sidebarRows({ pages, expanded, current, collapsed: collapsedBranches }).map(
        ({ id, depth, active, expanded: open }) => {
            const item = byId.get(id);
            const title = titleOf(item);
            const pinned = pins.includes(id);
            const hasChildren = parents.has(id);
            const toggle = () => toggleBranch(id, !open);
            return (
                <Flex key={id} expanded={false} gap={0} style={{ paddingInlineStart: Math.min(depth, 5) * 12 }}>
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
                    <SidebarItem
                        item={item}
                        data-wm-action="tree-open"
                        data-id={id}
                        data-wm-branch-id={hasChildren ? id : undefined}
                        data-wm-branch-open={hasChildren ? (open ? 'true' : 'false') : undefined}
                        isPressed={active}
                        onClick={() => app.go('read', id)}
                    />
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
            popoverProps={{ placement: 'top-start', offset: 4, flip: true, resize: false, shift: true, inline: !!dismiss }}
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
                        {canAdmin && action('admin', 'Administration', adminIcon('admin-settings'), true)}
                        {action('roles', 'Roles & access', adminIcon('admin-users'), true)}
                        {config.canManageGuests && action('guests', 'Guests', adminIcon('admin-users'), true)}
                        {link('ownership-transfer', window.wpMemOwnershipConfig?.Dialog)}
                        {link('logout')}
                    </MenuGroup>
                );
            }}
        </DropdownMenu>
    );
}

const appearances = { light: 'Light', dark: 'Dark', system: 'System' };

function AppearanceMenu({ dismiss }) {
    const { appearance, appearanceBusy, selectAppearance } = useWorkspace();
    if (!appearance) return null;
    return (
        <DropdownMenu
            label={`Appearance: ${appearances[appearance]}`}
            icon={styles}
            toggleProps={{
                id: 'wp-mem-appearance-control',
                'data-wm-action': 'appearance',
                disabled: appearanceBusy,
                accessibleWhenDisabled: true,
            }}
            menuProps={{ 'aria-label': 'Appearance' }}
            popoverProps={{ placement: 'top', flip: true, resize: false, shift: true, offset: 4, inline: !!dismiss }}
        >
            {({ onClose }) => (
                <MenuGroup label="Appearance">
                    {Object.entries(appearances).map(([value, label]) => (
                        <MenuItem
                            key={value}
                            role="menuitemradio"
                            isSelected={appearance === value}
                            icon={appearance === value ? check : null}
                            data-wm-appearance-option={value}
                            onClick={() => {
                                onClose();
                                selectAppearance(value);
                            }}
                        >
                            {label}
                        </MenuItem>
                    ))}
                </MenuGroup>
            )}
        </DropdownMenu>
    );
}

function PersonalInfo({ note, inline }) {
    return (
        <Dropdown
            className="wm-personal-info"
            focusOnMount
            popoverProps={{ placement: 'top-start', flip: true, resize: false, shift: true, offset: 4, inline, constrainTabbing: false }}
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

// Moving shortcuts between the main list and the Wikis panel remounts their
// buttons. Capture the key before React mutates the DOM and focus can be lost.
/**
 * @extends {Component<Record<string, any>>}
 */
class WorkspaceSidebar extends Component {
    nav = createRef();

    getSnapshotBeforeUpdate() {
        const nav = this.nav.current;
        const focused = nav.ownerDocument.activeElement;
        return nav.contains(focused) ? focused.getAttribute('data-wm-wiki-key') : null;
    }

    componentDidUpdate(_prevProps, _prevState, key) {
        /** @type {HTMLElement | null} */ (wikiShortcutFocusTarget(this.nav.current, key))?.focus({ preventScroll: true });
    }

    render() {
        return <nav {...this.props} ref={this.nav} />;
    }
}

function WikiShortcut({ item, dismiss }) {
    const { app } = useWorkspace();
    return (
        <Button
            className={item.kind === 'home' ? 'wm-page-name has-text' : undefined}
            icon={itemIcon('page')}
            isPressed={item.active}
            data-wm-action={item.action}
            data-wm-wiki-key={item.key}
            data-wiki-home-id={item.kind === 'home' ? String(item.id) : undefined}
            title={item.label}
            onClick={() => {
                dismiss?.();
                if (item.kind === 'home') app.go('read', item.id);
                else app.go('wiki');
            }}
        >
            {item.kind === 'home' ? (
                <Truncate className="wm-item-title" title={item.label}>
                    {item.label}
                </Truncate>
            ) : (
                item.label
            )}
        </Button>
    );
}

/**
 * @param {{ dismiss?: any }} [props]
 */
function Navigation({ dismiss } = {}) {
    const {
        app,
        route,
        tree,
        collections,
        databaseLinks,
        unread,
        open,
        current,
        toggleBranch,
        setPin,
        treeBusy,
        sectionOrder,
        reorderSections,
    } = useWorkspace();
    const admin = adminCapabilities(app.config);
    const { active, showNew } = frameState({
        active: route.view,
        canCreate: app.config.canCreate,
        canCreatePost: app.config.canCreatePost,
        canAdmin: admin.canAccess,
    });
    const touch = useRef(/** @type {Touch | undefined} */ (undefined));
    const sectionsRef = useRef(/** @type {HTMLDivElement | null} */ (null));
    const [panelOpen, setPanelOpen] = useState(/** @type {Record<string, boolean>} */ ({ recents: false }));
    const isPanelOpen = (id) => (Object.hasOwn(panelOpen, id) ? panelOpen[id] : true);
    const togglePanel = (id) => setPanelOpen((prev) => ({ ...prev, [id]: !(Object.hasOwn(prev, id) ? prev[id] : true) }));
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
    const wikiShortcuts = visibleWikiShortcuts({
        wikiHomes: tree.data?.wikiHomes,
        pins: tree.data?.pins,
        current,
        active,
    });
    const renderWikiShortcut = (item) => <WikiShortcut key={item.key} item={item} dismiss={dismiss} />;
    const adminSwitch = app.nativeForm
        ? { type: 'submit', form: app.nativeForm, 'data-wm-switch': 'native' }
        : { href: app.config.nativeUrl };
    const showDialog = (name) => {
        dismiss?.();
        open(name);
    };
    const readItem = (item, { recent = false } = {}) => (
        <SidebarItem
            item={item}
            recent={recent}
            isPressed={recent ? current === item.id : item.active}
            data-wm-action={'read-' + item.id}
            data-id={item.id}
            onClick={() => {
                dismiss?.();
                app.go('read', item.id);
            }}
        />
    );
    const row = (name, label, icon, handle) => (
        <Button
            key={name}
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
    const create = creationActions(app.config, collections.data?.canCreate).map((id) => {
        switch (id) {
            case 'new': return row(id, 'New page', itemIcon('page'));
            case 'new-post': return row(id, 'New post', itemIcon('post'));
            case 'new-database': return row(id, 'New database', itemIcon('wp_mem_db'), () => open(id));
            default: return null;
        }
    });
    const sidebarCandidates = [];
    if (wikiShortcuts.length > 1) {
        sidebarCandidates.push({
            id: 'wikis',
            label: 'Wikis',
            render: () => (
                <PanelBody title="Wikis" opened={isPanelOpen('wikis')} onToggle={() => togglePanel('wikis')}>
                    <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={0}>
                        {wikiShortcuts.map(renderWikiShortcut)}
                    </Flex>
                </PanelBody>
            ),
        });
    }
    if (create.length > 1) {
        sidebarCandidates.push({
            id: 'create',
            label: 'Create',
            render: () => (
                <PanelBody title="Create" opened={isPanelOpen('create')} onToggle={() => togglePanel('create')}>
                    <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={0}>
                        {create}
                    </Flex>
                </PanelBody>
            ),
        });
    }
    if (favorites.length > 0) {
        sidebarCandidates.push({
            id: 'favorites',
            label: 'Favorites',
            render: () => (
                <PanelBody title="Favorites" opened={isPanelOpen('favorites')} onToggle={() => togglePanel('favorites')}>
                    <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={0}>
                        {favorites.map((item) => (
                            <Flex key={item.id} gap={0}>
                                {readItem(item)}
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
            ),
        });
    }
    if (recents.length > 0) {
        sidebarCandidates.push({
            id: 'recents',
            label: 'Recent',
            render: () => (
                <PanelBody title="Recent" opened={isPanelOpen('recents')} onToggle={() => togglePanel('recents')}>
                    {recents.map((item) => (
                        <Flex key={item.id} gap={0}>
                            {readItem(item, { recent: true })}
                        </Flex>
                    ))}
                </PanelBody>
            ),
        });
    }
    if (sections.personal.length > 0) {
        sidebarCandidates.push({
            id: 'personal',
            label: 'Personal',
            isTree: true,
            render: () => (
                <PanelBody
                    className="wm-personal"
                    title={<span className="wm-personal-label">Personal</span>}
                    opened={isPanelOpen('personal')}
                    onToggle={() => togglePanel('personal')}
                >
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
            ),
        });
    }
    if (sections.shared.length > 0) {
        sidebarCandidates.push({
            id: 'shared',
            label: 'Shared',
            isTree: true,
            render: () => (
                <PanelBody title="Shared" opened={isPanelOpen('shared')} onToggle={() => togglePanel('shared')}>
                    <PageTree pages={sections.shared} tree={tree} current={current} />
                </PanelBody>
            ),
        });
    }
    sidebarCandidates.push({
        id: 'databases',
        label: 'Databases',
        render: () => (
            <PanelBody title="Databases" opened={isPanelOpen('databases')} onToggle={() => togglePanel('databases')}>
                <Flex direction="column" expanded={false} justify="flex-start" align="stretch" gap={0}>
                    {row('databases', 'All databases', itemIcon('wp_mem_db'))}
                    {!databaseLinks && <Loading resource={collections} />}
                    {databaseLinks?.databases.map((db) => (
                        <Flex key={db.id} gap={0}>
                            <SidebarItem
                                item={db}
                                postType="wp_mem_db"
                                isPressed={active === 'database' && db.id === route.id}
                                onClick={() => app.go('database', db.id)}
                            />
                            {!!db.views?.length && (
                                <DropdownMenu
                                    icon={moreVertical}
                                    label={'Views for ' + titleOf(db)}
                                    popoverProps={{ flip: true, resize: false, shift: true, inline: !!dismiss }}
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
        ),
    });

    const savedSidebarOrder = sectionOrder?.sidebar || SIDEBAR_SECTION_DEFAULTS;
    const baseVisibleIds = orderSections(sidebarCandidates, savedSidebarOrder).map((item) => item.id);
    const sidebarReorder = useSectionReorder({
        surface: 'sidebar',
        order: savedSidebarOrder,
        visibleIds: baseVisibleIds,
        onCommit: (next) => reorderSections('sidebar', next),
        containerRef: sectionsRef,
        scrollContainerSelector: '.wm-destinations',
    });
    const orderedSidebar = orderSections(sidebarCandidates, sidebarReorder.activeOrder);
    const visibleSidebarIds = orderedSidebar.map((item) => item.id);
    const canReorderSidebar = visibleSidebarIds.length > 1;
    const treeContiguous = areTreeSectionsContiguous(visibleSidebarIds);

    const renderSidebarSection = (section) => {
        const classes = ['wm-reorder-section', 'wm-sidebar-section'];
        if (sidebarReorder.draggingId === section.id) classes.push('wm-is-dragging');
        if (sidebarReorder.dropTarget?.targetId === section.id) {
            classes.push(sidebarReorder.dropTarget.position === 'before' ? 'wm-drop-before' : 'wm-drop-after');
        }
        return (
            <div
                key={section.id}
                className={classes.join(' ')}
                data-wm-section={section.id}
                onPointerDown={(event) => sidebarReorder.onSectionPointerDown(section.id, section.label, event)}
            >
                {canReorderSidebar && (
                    <DragHandle
                        sectionId={section.id}
                        label={section.label}
                        className="wm-sidebar-drag-handle"
                        reorder={sidebarReorder}
                    />
                )}
                {section.render()}
            </div>
        );
    };

    const renderedSidebarNodes = [];
    if (treeContiguous) {
        let index = 0;
        let placedTree = false;
        while (index < orderedSidebar.length) {
            if (orderedSidebar[index].isTree) {
                const treeGroup = [];
                while (index < orderedSidebar.length && orderedSidebar[index].isTree) {
                    treeGroup.push(renderSidebarSection(orderedSidebar[index]));
                    index += 1;
                }
                placedTree = true;
                renderedSidebarNodes.push(
                    <div id="wm-tree" key="wm-tree">
                        {treeGroup}
                    </div>
                );
            } else {
                renderedSidebarNodes.push(renderSidebarSection(orderedSidebar[index]));
                index += 1;
            }
        }
        if (!placedTree) {
            renderedSidebarNodes.push(<div id="wm-tree" key="wm-tree" />);
        }
    } else {
        for (const section of orderedSidebar) {
            renderedSidebarNodes.push(renderSidebarSection(section));
        }
    }

    return (
        <WorkspaceSidebar
            id="wm-sidebar"
            aria-label="Workspace"
            onTouchStart={(e) => {
                touch.current = e.touches[0];
            }}
            onTouchEnd={(e) => {
                if (sidebarReorder.wasRecentlyDragging() || e.defaultPrevented) {
                    touch.current = undefined;
                    return;
                }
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
            <div className="wm-site">
                <strong title={app.config.siteName}>{app.config.siteName}</strong>
            </div>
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
                    {row('home', 'Home', adminIcon('admin-home'))}
                    {showNew && row('capture', 'Quick capture', pencil, () => open('capture'))}
                    {row('inbox', unread ? 'Inbox (' + unread + ')' : 'Inbox', inbox)}
                    {row('search', searchLabels.workspace, adminIcon('search'), () => open('search'))}
                    {wikiShortcuts.length === 1 && renderWikiShortcut(wikiShortcuts[0])}
                    {create.length === 1 && create[0]}
                </Flex>
                {!tree.data && <Loading resource={tree} />}
                <div
                    ref={sectionsRef}
                    id={treeContiguous ? undefined : 'wm-tree'}
                    className={
                        sidebarReorder.isReordering
                            ? 'wm-sidebar-sections wm-is-reordering'
                            : 'wm-sidebar-sections'
                    }
                    data-wm-reorder-list="sidebar"
                >
                    {canReorderSidebar && <ReorderHint id={sidebarReorder.hintId} />}
                    {renderedSidebarNodes}
                </div>
            </NavigableMenu>
            <Flex id="wm-admin" expanded={false} align="center" justify="space-between" gap={1}>
                <Flex expanded={false} gap={1}>
                    <AccountMenu dismiss={dismiss} canAdmin={admin.canAccess} />
                    <Button icon={wordpress} iconSize={18} label="wp-admin" {...adminSwitch} />
                </Flex>
                <AppearanceMenu dismiss={dismiss} />
                <Flex expanded={false} gap={1}>
                    <Button icon={help} label="Help" data-wm-action="help" onClick={() => showDialog('help')} />
                    <Button icon={adminIcon('trash')} label="Trash" data-wm-action="trash" onClick={() => showDialog('trash')} />
                </Flex>
            </Flex>
        </WorkspaceSidebar>
    );
}

function Home() {
    const {
        app,
        tree,
        collections,
        databaseLinks,
        open,
        workspaceEmpty,
        displayName,
        sectionOrder,
        reorderSections,
    } = useWorkspace();
    const sectionsRef = useRef(/** @type {HTMLDivElement | null} */ (null));
    const hour = new Date().getHours();
    const greeting =
        hour >= 5 && hour < 12 ? 'Good morning' : hour >= 12 && hour < 18 ? 'Good afternoon' : 'Good evening';
    const name = displayName?.trim().split(/\s+/)[0];
    const refreshingAssignments = !databaseLinks?.databases && collections.pending;
    const hasAssignments =
        assignmentDatabases(refreshingAssignments ? collections.data?.databases : databaseLinks?.databases).length > 0;
    const groups = [
        ['recents', 'Recently visited', tree.data?.recents, { recent: true, emptyDraft: true }],
        ['favorites', 'Favorites', tree.data?.pinItems],
        ['pages', 'Pages', tree.data?.pages?.filter((item) => item.postType !== 'post'), { emptyDraft: true }],
        ['posts', 'Posts', tree.data?.pages?.filter((item) => item.postType === 'post'), { emptyDraft: true }],
        ['databases', 'Databases', databaseLinks?.databases],
    ];
    const homeCandidates = [];
    if (hasAssignments) {
        homeCandidates.push({
            id: 'assignments',
            label: 'My open assignments',
            kind: 'assignments',
        });
    }
    for (const [id, label, items, options] of groups) {
        if (!items?.length) continue;
        homeCandidates.push({
            id,
            label,
            kind: 'card',
            items,
            options,
            db: id === 'databases',
        });
    }
    const savedHomeOrder = sectionOrder?.home || HOME_SECTION_DEFAULTS;
    const baseVisibleHomeIds = orderSections(homeCandidates, savedHomeOrder).map((item) => item.id);
    const homeReorder = useSectionReorder({
        surface: 'home',
        order: savedHomeOrder,
        visibleIds: baseVisibleHomeIds,
        onCommit: (next) => reorderSections('home', next),
        containerRef: sectionsRef,
        scrollContainerSelector: '#wm-content',
    });
    const orderedHome = orderSections(homeCandidates, homeReorder.activeOrder);
    const canReorderHome = orderedHome.length > 1;
    const [searchShort, searchSuffix] = searchLabels.workspace.startsWith('Search ')
        ? ['Search', searchLabels.workspace.slice('Search'.length)]
        : [searchLabels.workspace, ''];
    return (
        <Flex
            direction="column"
            expanded={false}
            justify="flex-start"
            gap={6}
            align="stretch"
            className="wm-screen wm-home-screen"
        >
            <h1>
                {greeting}
                {name ? ', ' + name : ''}
            </h1>
            <Flex className="wm-home-actions" justify="flex-start" wrap>
                {app.config.canCreate && (
                    <Button variant="primary" icon={itemIcon('page')} onClick={() => app.go('new')}>
                        New page
                    </Button>
                )}
                {app.config.canCreatePost && (
                    <Button
                        variant={app.config.canCreate ? 'secondary' : 'primary'}
                        icon={itemIcon('post')}
                        onClick={() => app.go('new-post')}
                    >
                        New post
                    </Button>
                )}
                <Button
                    className="has-text wm-home-search-action"
                    variant="secondary"
                    icon={adminIcon('search')}
                    aria-label={searchLabels.workspace}
                    onClick={() => open('search')}
                >
                    <span>
                        {searchShort}
                        {searchSuffix && <span className="wm-home-action-suffix">{searchSuffix}</span>}
                    </span>
                </Button>
            </Flex>
            {workspaceEmpty && (
                <Card>
                    <CardHeader>
                        <strong>Looking for shared work?</strong>
                    </CardHeader>
                    <CardBody>
                        <p>{sharedPageGuidance}</p>
                        <p>{databaseAccessGuidance}</p>
                    </CardBody>
                </Card>
            )}
            {orderedHome.length > 0 && (
                <div
                    ref={sectionsRef}
                    className={
                        homeReorder.isReordering
                            ? 'wm-home-sections wm-is-reordering'
                            : 'wm-home-sections'
                    }
                    data-wm-reorder-list="home"
                >
                    {canReorderHome && <ReorderHint id={homeReorder.hintId} />}
                    {orderedHome.map((section) => {
                        const classes = ['wm-reorder-section', 'wm-home-section'];
                        if (homeReorder.draggingId === section.id) classes.push('wm-is-dragging');
                        if (homeReorder.dropTarget?.targetId === section.id) {
                            classes.push(
                                homeReorder.dropTarget.position === 'before' ? 'wm-drop-before' : 'wm-drop-after'
                            );
                        }
                        if (section.kind === 'assignments') {
                            return (
                                <div
                                    key={section.id}
                                    className={classes.join(' ')}
                                    data-wm-section={section.id}
                                    onPointerDown={(event) =>
                                        homeReorder.onSectionPointerDown(section.id, section.label, event)
                                    }
                                >
                                    {canReorderHome && (
                                        <DragHandle
                                            sectionId={section.id}
                                            label={section.label}
                                            className="wm-assignments-drag-handle"
                                            reorder={homeReorder}
                                        />
                                    )}
                                    <HomeAssignments databases={databaseLinks?.databases} />
                                </div>
                            );
                        }
                        return (
                            <div
                                key={section.id}
                                className={classes.join(' ')}
                                data-wm-section={section.id}
                                onPointerDown={(event) =>
                                    homeReorder.onSectionPointerDown(section.id, section.label, event)
                                }
                            >
                                <Card>
                                    <CardHeader className="wm-home-section-header">
                                        <Flex
                                            className="wm-home-section-heading"
                                            align="center"
                                            gap={1}
                                            expanded={false}
                                        >
                                            {canReorderHome && (
                                                <DragHandle
                                                    sectionId={section.id}
                                                    label={section.label}
                                                    reorder={homeReorder}
                                                />
                                            )}
                                            <strong>{section.label}</strong>
                                        </Flex>
                                        {section.db && (
                                            <Button variant="link" onClick={() => app.go('databases')}>
                                                View all
                                            </Button>
                                        )}
                                    </CardHeader>
                                    <CardBody>
                                        {section.items.slice(0, 6).map((item) => (
                                            <MenuItem
                                                key={item.id}
                                                className="wm-home-item"
                                                title={titleOf(item)}
                                                icon={itemIcon(section.db ? 'wp_mem_db' : item.postType)}
                                                data-id={item.id}
                                                onClick={() => app.go(section.db ? 'database' : 'read', item.id)}
                                            >
                                                <PageRowLabel item={item} {...section.options} />
                                            </MenuItem>
                                        ))}
                                    </CardBody>
                                </Card>
                            </div>
                        );
                    })}
                </div>
            )}
        </Flex>
    );
}

function Toolbar() {
    const { app, header, compact, drawerMode, toggle, route, drawer, tree, setPin, treeBusy, dialog } = useWorkspace();
    const { title, ancestors, actions, page, database } = header;
    const closeOptionsRef = useRef(null);
    const pinsReady = Array.isArray(tree.data?.pins);
    const isPinned = Boolean(page?.id && pinsReady && tree.data.pins.includes(page.id));
    const pinLabel = isPinned ? 'Unpin from favorites' : 'Pin to favorites';
    const pinText = compactActionLabel(compact, pinLabel);

    useEffect(() => {
        if (dialog) closeOptionsRef.current?.();
    }, [dialog]);

    useEffect(() => {
        closeOptionsRef.current?.();
    }, [route.generation]);

    useEffect(() => {
        if (!compact) closeOptionsRef.current = null;
    }, [compact]);

    const renderControls = (onAction) => (
        <>
            {page?.id && pinsReady && (
                <Button
                    icon={isPinned ? starFilled : starEmpty}
                    isPressed={isPinned}
                    disabled={treeBusy}
                    label={pinLabel}
                    showTooltip={compact ? false : undefined}
                    onClick={() => setPin(page.id, !isPinned)}
                >
                    {pinText}
                </Button>
            )}
            {actions}
            {(page || database) && <SharingActions />}
            {(page || database) && <TransferActions onAction={onAction} />}
        </>
    );
    return (
        <Flex className="wm-toolbar" as="header">
            <Button
                icon={drawerLeft}
                label="Toggle sidebar"
                id="wm-toggle"
                aria-expanded={drawerMode ? drawer.open : !drawer.collapsed}
                onClick={() => toggle('toggle')}
            />
            <Flex
                id="wm-breadcrumbs"
                className={compact ? 'wm-breadcrumbs--compact' : undefined}
                justify="flex-start"
                wrap={!compact}
                gap={compact ? 1 : undefined}
            >
                {ancestors?.map((a) => (
                    <Button variant="link" key={a.id} title={titleOf(a)} onClick={() => app.go('read', a.id)}>
                        {titleOf(a)}
                    </Button>
                ))}
                <span title={title || route.view}>{title || route.view}</span>
            </Flex>
            {compact && !actions && !page && !database ? null : compact ? (
                <Dropdown
                    contentClassName="wm-page-options-popover"
                    popoverProps={{ placement: 'bottom-end', shift: true }}
                    onClose={() => {
                        closeOptionsRef.current = null;
                    }}
                    renderToggle={({ isOpen, onToggle }) => (
                        <Button
                            id="wm-page-options"
                            icon={moreVertical}
                            label="Page options"
                            onClick={onToggle}
                            aria-expanded={isOpen}
                        />
                    )}
                    renderContent={({ onClose }) => {
                        closeOptionsRef.current = onClose;
                        return (
                            <Flex
                                direction="column"
                                expanded={false}
                                justify="flex-start"
                                align="stretch"
                                gap={1}
                                id="wm-page-actions"
                                className="wm-page-actions--compact"
                                onClick={(event) => {
                                    if (shouldCloseCompactOptions(event.target)) onClose();
                                }}
                            >
                                {renderControls(onClose)}
                            </Flex>
                        );
                    }}
                />
            ) : (
                <FlexItem>
                    <Flex id="wm-page-actions" wrap justify="flex-end">
                        {renderControls()}
                    </Flex>
                </FlexItem>
            )}
        </Flex>
    );
}

function useSidebarTree(app, revision, route) {
    const [tree, dispatch] = useReducer(reduceSidebarTree, { epoch: 0, retryId: 0 });
    const { epoch } = tree;
    const snapshot = tree.data ?? tree.pendingFields;
    const read = () => {
        const controller = new AbortController();
        const { signal } = controller;
        app.api('/tree', { signal }).then(
            (data) => {
                if (!signal.aborted) dispatch({ type: 'loaded', epoch, revision, snapshot, data });
            },
            (error) => {
                if (signal.aborted) return;
                dispatch({ type: 'failed', epoch, revision, error });
                if (tree.data && !treeAccessDenied(error)) {
                    app.notice(error?.message || 'Could not refresh the sidebar.', 'error');
                }
            }
        );
        return () => controller.abort();
    };

    // Load on startup, page changes, retries and permission rechecks. A wiki visit also
    // rechecks grants if a full read isn't already underway for this revision.
    useEffect(read, [app, revision, tree.retryId]);
    useEffect(() => {
        if (route.view === 'wiki' && tree.data && tree.revision === revision) return read();
    }, [app, route.view, route.generation, revision, tree.retryId]);

    return {
        data: tree.data,
        error: tree.error,
        retry: () => dispatch({ type: 'retry' }),
        patch: (fields) => dispatch({ type: 'patch', epoch, snapshot, fields }),
    };
}

function useDatabaseNavigation(directory, revision) {
    const [saved, setSaved] = useState(null);
    const data = databaseNavigation(directory, saved, revision);
    useEffect(() => {
        setSaved(data?.databases?.length ? { revision, data } : null);
    }, [data, revision]);
    return data;
}

function Shell({ app, ready }) {
    const [route, setRoute] = useState(
        /** @type {{ view: string, id: number, generation: number, directoryRevision: number, [key: string]: unknown }} */
        ({ view: 'home', id: 0, generation: 0, directoryRevision: 0 })
    );
    const [header, setHeader] = useState(/** @type {Record<string, any>} */ ({}));
    const [dialog, open] = useState(null);
    const [displayName, setDisplayName] = useState(app.config.userName);
    const AccountDialog = window.wpMemAccountConfig?.Dialog;
    const OwnershipDialog = window.wpMemOwnershipConfig?.Dialog;
    const [notices, setNotices] = useState([]);
    const [revision, refresh] = useState(0);
    const [collapsedBranches, setCollapsedBranches] = useState([]);
    const [treeBusy, setTreeBusy] = useState(false);
    const [appearance, setAppearance] = useState(() => app.root.ownerDocument.documentElement.dataset.wpMemAppearance);
    const [appearanceBusy, setAppearanceBusy] = useState(false);
    const [sectionOrder, setSectionOrder] = useState(() => ({
        home: normalizeSectionOrder(app.config.homeSectionOrder, HOME_SECTION_DEFAULTS),
        sidebar: normalizeSectionOrder(app.config.sidebarSectionOrder, SIDEBAR_SECTION_DEFAULTS),
    }));
    const confirmedSectionOrderRef = useRef(sectionOrder);
    const latestSectionOrderRef = useRef(sectionOrder);
    const sectionOrderQueueRef = useRef(
        /** @type {{
         *   home: { inFlight: boolean, pending: string[] | null },
         *   sidebar: { inFlight: boolean, pending: string[] | null }
         * }} */ ({
            home: { inFlight: false, pending: null },
            sidebar: { inFlight: false, pending: null },
        })
    );
    const [mq] = useState(() => matchMedia('(max-width: ' + COMPACT_BREAKPOINT + 'px)'));
    const [drawerMq] = useState(() => matchMedia(SIDEBAR_DRAWER_MEDIA_QUERY));
    const [compact, setCompact] = useState(mq.matches);
    const [drawerMode, setDrawerMode] = useState(drawerMq.matches);
    const [drawer, setDrawer] = useState(() => {
        let collapsed = false;
        try {
            collapsed = localStorage.getItem(preferenceKey(app.config)) === '1';
        } catch {}
        return { collapsed, open: false };
    });
    const toggle = (event) => setDrawer((previous) => drawerState({ ...previous, event, compact: drawerMq.matches }));
    const current = header.page?.id || (['read', 'edit'].includes(route.view) ? route.id : 0);
    const tree = useSidebarTree(app, revision, route);
    const collections = useResource('/databases', revision + route.directoryRevision);
    const databaseLinks = useDatabaseNavigation(collections, revision);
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
            tree.patch(response);
        } catch (error) {
            app.notice(error.message, 'error');
        } finally {
            setTreeBusy(false);
        }
    };

    // Section and root changes can make the curated index appear or disappear.
    // Apply just the new destinations so an open document keeps its review draft.
    const syncWikiShortcuts = (index) => {
        if (Array.isArray(index?.wikiHomes)) {
            tree.patch({ wikiHomes: index.wikiHomes });
        }
    };

    const setPin = async (pageId, pinned) => {
        setTreeBusy(true);
        try {
            const response = await post(app, '/tree/pin', { pageId, pinned });
            tree.patch(response);
        } catch (error) {
            app.notice(error.message, 'error');
        } finally {
            setTreeBusy(false);
        }
    };

    // Keep the preference live when the compact drawer or desktop sidebar unmounts.
    useLayoutEffect(() => {
        if (appearance) app.root.ownerDocument.documentElement.dataset.wpMemAppearance = appearance;
    }, [app, appearance]);

    const selectAppearance = async (next) => {
        if (appearanceBusy || next === appearance) return;
        setAppearanceBusy(true);
        setAppearance(next);
        try {
            const saved = await post(app, '/account', { appearance: next });
            if (saved?.appearance !== next) throw new Error('Could not save appearance.');
        } catch (error) {
            setAppearance(appearance);
            app.notice(error?.message || 'Could not save appearance.', 'error');
        } finally {
            setAppearanceBusy(false);
        }
    };

    const flushSectionOrder = async (surface) => {
        const queue = sectionOrderQueueRef.current[surface];
        if (queue.inFlight) return;
        const defaults = surface === 'home' ? HOME_SECTION_DEFAULTS : SIDEBAR_SECTION_DEFAULTS;
        queue.inFlight = true;
        try {
            while (queue.pending) {
                const next = queue.pending;
                queue.pending = null;
                try {
                    const saved = await post(app, '/section-order', { [surface]: next });
                    const confirmed = saved?.[surface];
                    if (!Array.isArray(confirmed)) throw new Error('Could not save section order.');
                    const clean = normalizeSectionOrder(confirmed, defaults);
                    confirmedSectionOrderRef.current = { ...confirmedSectionOrderRef.current, [surface]: clean };
                    if (!queue.pending) {
                        latestSectionOrderRef.current = { ...latestSectionOrderRef.current, [surface]: clean };
                        setSectionOrder((prev) => ({ ...prev, [surface]: clean }));
                    }
                } catch (error) {
                    if (!queue.pending) {
                        const rollback = confirmedSectionOrderRef.current[surface];
                        latestSectionOrderRef.current = { ...latestSectionOrderRef.current, [surface]: rollback };
                        setSectionOrder((prev) => ({ ...prev, [surface]: rollback }));
                        app.notice(error?.message || 'Could not save section order.', 'error');
                    }
                }
            }
        } finally {
            queue.inFlight = false;
            if (queue.pending) flushSectionOrder(surface);
        }
    };

    const reorderSections = (surface, nextOrder) => {
        const defaults = surface === 'home' ? HOME_SECTION_DEFAULTS : SIDEBAR_SECTION_DEFAULTS;
        const normalized = normalizeSectionOrder(nextOrder, defaults);
        const current = latestSectionOrderRef.current[surface];
        if (current.length === normalized.length && current.every((id, idx) => id === normalized[idx])) {
            return;
        }
        latestSectionOrderRef.current = { ...latestSectionOrderRef.current, [surface]: normalized };
        setSectionOrder((prev) => ({ ...prev, [surface]: normalized }));
        sectionOrderQueueRef.current[surface].pending = normalized;
        flushSectionOrder(surface);
    };

    useEffect(() => {
        setCollapsedBranches([]);
    }, [route.generation, current]);

    useLayoutEffect(() => {
        for (const name of Object.keys(destinations))
            app.register(name, (next) => {
                // A grant may have been revoked since the previous visit in this tab.
                if (name === 'inbox') tree.retry();
                setRoute((previous) => nextWorkspaceRoute(previous, next));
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
            setDrawerMode(drawerMq.matches);
            toggle('resize');
        };
        mq.addEventListener('change', resize);
        if (drawerMq !== mq) drawerMq.addEventListener('change', resize);
        document.body.classList.add('wp-mem-ready');
        const doc = app.root.ownerDocument;
        const win = doc.defaultView;
        const rootEl = doc.documentElement;
        const probe = doc.createElement('div');
        probe.setAttribute('aria-hidden', 'true');
        probe.style.cssText =
            'position:fixed;top:0;left:0;width:100vw;height:0;visibility:hidden;pointer-events:none;' +
            'padding-left:env(safe-area-inset-left, 0px);padding-right:env(safe-area-inset-right, 0px);box-sizing:border-box;';
        doc.body.appendChild(probe);
        const syncSafeAreas = () => {
            if (!win) return;
            const vwWidth = probe.getBoundingClientRect().width;
            const rootRect = app.root.getBoundingClientRect();
            const probeStyle = win.getComputedStyle(probe);
            const rawLeft = Number.parseFloat(probeStyle.paddingLeft) || 0;
            const rawRight = Number.parseFloat(probeStyle.paddingRight) || 0;
            const trim = computeSafeAreaTrim({
                vwWidth,
                rootLeft: rootRect.left,
                rootWidth: rootRect.width,
                rawLeft,
                rawRight,
            });
            if (trim.left > 0) rootEl.style.setProperty('--wm-safe-trim-left', trim.left + 'px');
            else rootEl.style.removeProperty('--wm-safe-trim-left');
            if (trim.right > 0) rootEl.style.setProperty('--wm-safe-trim-right', trim.right + 'px');
            else rootEl.style.removeProperty('--wm-safe-trim-right');
        };
        syncSafeAreas();
        const observer = typeof win?.ResizeObserver === 'function' ? new win.ResizeObserver(syncSafeAreas) : null;
        observer?.observe(app.root);
        win?.addEventListener('resize', syncSafeAreas);
        win?.addEventListener('orientationchange', syncSafeAreas);
        win?.visualViewport?.addEventListener('resize', syncSafeAreas);
        ready();
        redeem(app);
        return () => {
            off();
            saved();
            changed();
            mq.removeEventListener('change', resize);
            if (drawerMq !== mq) drawerMq.removeEventListener('change', resize);
            observer?.disconnect();
            win?.removeEventListener('resize', syncSafeAreas);
            win?.removeEventListener('orientationchange', syncSafeAreas);
            win?.visualViewport?.removeEventListener('resize', syncSafeAreas);
            probe.remove();
            rootEl.style.removeProperty('--wm-safe-trim-left');
            rootEl.style.removeProperty('--wm-safe-trim-right');
        };
    }, [app]);
    useEffect(() => {
        app.root.classList.toggle('wm-collapsed', !drawerMode && drawer.collapsed);
        app.root.classList.toggle('wm-drawer-open', drawerMode && drawer.open);
        try {
            localStorage.setItem(preferenceKey(app.config), drawer.collapsed ? '1' : '0');
        } catch {}
    }, [drawerMode, drawer]);
    useEffect(() => {
        if (!current || !header.page) return;
        if (header.page.postType === 'wp_mem_record' || header.page.isRecord) return;
        let active = true;
        post(app, '/tree/visit', { pageId: current })
            .then((result) => {
                if (active) tree.patch(result);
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
        syncWikiShortcuts,
        treeBusy,
        appearance,
        appearanceBusy,
        selectAppearance,
        sectionOrder,
        reorderSections,
        collections,
        databaseLinks,
        displayName,
        workspaceEmpty: isWorkspaceEmpty(tree.data, collections.data),
        inbox,
        unread,
        compact,
        drawerMode,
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
            {drawerMode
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
        /** @type {{ fail: (reason?: unknown) => void }} */ (this.props).fail(error);
    }
    render() {
        const { children } = /** @type {{ children?: import('react').ReactNode }} */ (this.props);
        return this.state.failed ? (
            <p>The workspace could not load. You can still open WordPress admin.</p>
        ) : (
            children
        );
    }
}

export async function boot(root, config, apiFetch) {
    const app = createWorkspace(root, config, apiFetch);
    const switchEl = document.getElementById('wp-mem-switch');
    // Keep signed forms and the no-script fallback in place. Use only the links
    // WordPress rendered for this account, including a non-clickable 2FA status.
    app.nativeForm = switchEl?.querySelector('#wp-mem-native-form')?.id;
    app.accountLinks = Object.fromEntries(
        Array.from(switchEl?.querySelectorAll('[data-wm-account-link]') || [], (item) => {
            const link = /** @type {HTMLAnchorElement} */ (item);
            return [
                link.dataset.wmAccountLink,
                { label: link.textContent, href: link.href, status: link.dataset.wmTwoFactorStatus },
            ];
        })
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
