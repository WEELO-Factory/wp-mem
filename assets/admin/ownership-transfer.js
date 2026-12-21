/* Hooked workspace and Users-admin UI for ownership transfer (#359 / Notion 072). */
(function (wp) {
    'use strict';

    if (!wp || !wp.element || !wp.components || !wp.apiFetch) {
        return;
    }

    const config = window.wpMemOwnershipConfig || {};
    const { createElement: el, createRoot, useCallback, useEffect, useState } = wp.element;
    const {
        Button,
        Card,
        CardBody,
        CardHeader,
        CheckboxControl,
        Flex,
        Modal,
        Notice,
        SelectControl,
        Spinner,
    } = wp.components;
    const __ = wp.i18n && wp.i18n.__ ? wp.i18n.__ : function (text) { return text; };
    const apiFetch = wp.apiFetch;
    const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

    function request(path, options) {
        return apiFetch(Object.assign({ path: '/wp-mem/v1' + path }, options || {}));
    }

    function formatCategorySummary(counts) {
        const c = counts || {};
        return [
            (c.documents || 0) + ' ' + __('documents', 'wp-mem'),
            (c.databases || 0) + ' ' + __('databases', 'wp-mem'),
            (c.records || 0) + ' ' + __('records', 'wp-mem'),
            (c.media || 0) + ' ' + __('associated media', 'wp-mem'),
        ].join(' · ');
    }

    function formatExcludedSummary(excluded) {
        if (!excluded || !excluded.total) {
            return '';
        }
        const parts = [];
        if (excluded.unrelatedTypes) {
            parts.push(excluded.unrelatedTypes + ' ' + __('unrelated post types', 'wp-mem'));
        }
        if (excluded.unassociatedMedia) {
            parts.push(excluded.unassociatedMedia + ' ' + __('unassociated media', 'wp-mem'));
        }
        if (excluded.unauthorizedObjects) {
            parts.push(excluded.unauthorizedObjects + ' ' + __('inaccessible items', 'wp-mem'));
        }
        if (excluded.internal) {
            parts.push(excluded.internal + ' ' + __('revisions or auto-drafts', 'wp-mem'));
        }
        return parts.join(', ');
    }

    function formatBlockerReason(reason) {
        if (reason === 'unassociated') {
            return __('unassociated media', 'wp-mem');
        }
        if (reason === 'unrelated_parent') {
            return __('attached to unrelated content', 'wp-mem');
        }
        if (reason === 'unrelated_type') {
            return __('unrelated post type', 'wp-mem');
        }
        if (reason === 'unauthorized') {
            return __('inaccessible item', 'wp-mem');
        }
        if (reason === 'workspace_content') {
            return __('workspace item', 'wp-mem');
        }
        return reason || __('remaining item', 'wp-mem');
    }

    function renderRemovalBlockers(blockers) {
        if (!blockers || !blockers.total) {
            return null;
        }
        const items = Array.isArray(blockers.items) ? blockers.items : [];
        return el(
            Notice,
            {
                status: 'warning',
                isDismissible: false,
                className: 'wm-ownership-blockers',
            },
            el('p', null, blockers.guidance),
            items.length > 0 && el(
                'ul',
                { className: 'wm-ownership-blocker-items' },
                items.map(function (item) {
                    return el(
                        'li',
                        { key: item.id },
                        item.title + ' — ' + item.postType + ' (' + formatBlockerReason(item.reason) + ')'
                    );
                })
            ),
            blockers.coreReassignmentUrl && el(
                'p',
                null,
                el(
                    'a',
                    { href: blockers.coreReassignmentUrl },
                    __('Reassign remaining items in WordPress Users', 'wp-mem')
                )
            )
        );
    }

    function OwnershipTransferFlow(props) {
        const onClose = props.onClose || null;
        const [membersData, setMembersData] = useState(null);
        const [loadingMembers, setLoadingMembers] = useState(true);
        const [membersError, setMembersError] = useState('');
        const [fromUserId, setFromUserId] = useState(config.initialFromId ? String(config.initialFromId) : '');
        const [toUserId, setToUserId] = useState('');
        const [preview, setPreview] = useState(null);
        const [confirmedCheck, setConfirmedCheck] = useState(false);
        const [result, setResult] = useState(null);
        const [busy, setBusy] = useState(false);
        const [notice, setNotice] = useState(null);

        const loadMembers = useCallback(function () {
            setLoadingMembers(true);
            setMembersError('');
            request('/ownership-transfer/members')
                .then(function (data) {
                    setMembersData(data);
                })
                .catch(function (err) {
                    setMembersError((err && err.message) || __('Could not load workspace members.', 'wp-mem'));
                })
                .finally(function () {
                    setLoadingMembers(false);
                });
        }, []);

        useEffect(function () {
            loadMembers();
        }, [loadMembers]);

        const resetSelectionState = function () {
            setPreview(null);
            setResult(null);
            setConfirmedCheck(false);
            setNotice(null);
        };

        const runPreview = useCallback(function (fromId, toId) {
            if (!fromId || !toId) {
                return;
            }
            setBusy(true);
            setNotice(null);
            setResult(null);
            setConfirmedCheck(false);
            const params = new URLSearchParams({
                fromUserId: String(fromId),
                toUserId: String(toId),
            });
            request('/ownership-transfer/preview?' + params.toString())
                .then(function (data) {
                    setPreview(data);
                })
                .catch(function (err) {
                    setPreview(null);
                    setNotice({
                        status: 'error',
                        message: (err && err.message) || __('Could not preview the ownership transfer.', 'wp-mem'),
                    });
                })
                .finally(function () {
                    setBusy(false);
                });
        }, []);

        const runConfirm = useCallback(function (token) {
            if (!fromUserId || !toUserId || !token) {
                return;
            }
            setBusy(true);
            setNotice(null);
            request('/ownership-transfer/confirm', {
                method: 'POST',
                data: {
                    fromUserId: Number(fromUserId),
                    toUserId: Number(toUserId),
                    previewToken: token,
                    confirm: true,
                },
            })
                .then(function (data) {
                    setResult(data);
                    if (data.completed) {
                        setPreview(null);
                        setConfirmedCheck(false);
                        loadMembers();
                    }
                })
                .catch(function (err) {
                    if (err && err.code === 'wp_mem_ownership_preview_changed') {
                        setConfirmedCheck(false);
                        setNotice({
                            status: 'warning',
                            message: err.message || __('Workspace content changed since the preview. Review the updated preview before confirming.', 'wp-mem'),
                        });
                        if (err.data && err.data.preview) {
                            setPreview(err.data.preview);
                        } else {
                            runPreview(fromUserId, toUserId);
                        }
                        return;
                    }
                    setNotice({
                        status: 'error',
                        message: (err && err.message) || __('Ownership transfer could not be completed.', 'wp-mem'),
                    });
                })
                .finally(function () {
                    setBusy(false);
                });
        }, [fromUserId, toUserId, loadMembers, runPreview]);

        const handleCancel = function () {
            resetSelectionState();
            if (onClose) {
                onClose();
            }
        };

        if (loadingMembers && !membersData) {
            return el(Spinner, null);
        }

        if (membersError && !membersData) {
            return el(
                Notice,
                {
                    status: 'error',
                    isDismissible: false,
                    actions: [{ label: __('Retry', 'wp-mem'), onClick: loadMembers }],
                },
                membersError
            );
        }

        const members = (membersData && membersData.members) || [];
        const successors = (membersData && membersData.successors) || [];

        const fromOptions = [
            { value: '', label: __('Choose departing member', 'wp-mem') },
        ].concat(
            members
                .filter(function (member) { return member.canTransferFrom; })
                .map(function (member) {
                    return {
                        value: String(member.id),
                        label: member.displayName + ' (@' + member.login + ' · ' + ((member.counts && member.counts.total) || 0) + ' ' + __('items', 'wp-mem') + ')',
                    };
                })
        );

        const toOptions = [
            { value: '', label: __('Choose eligible successor', 'wp-mem') },
        ].concat(
            successors
                .filter(function (member) { return String(member.id) !== String(fromUserId); })
                .map(function (member) {
                    return {
                        value: String(member.id),
                        label: member.displayName + ' (@' + member.login + ')',
                    };
                })
        );

        const canPreview = Boolean(fromUserId && toUserId && fromUserId !== toUserId && !busy);
        const excludedText = preview ? formatExcludedSummary(preview.excluded) : '';
        const coreRemoval = (result && result.coreRemoval) || (preview && preview.coreRemoval) || (membersData && membersData.coreRemoval) || null;

        return el(
            Flex,
            {
                direction: 'column',
                expanded: false,
                justify: 'flex-start',
                gap: 4,
                align: 'stretch',
                className: 'wm-ownership-transfer',
            },
            notice && el(
                Notice,
                {
                    status: notice.status || 'info',
                    isDismissible: false,
                },
                notice.message
            ),
            el(SelectControl, Object.assign({}, sizes, {
                label: __('Departing member', 'wp-mem'),
                value: fromUserId,
                options: fromOptions,
                disabled: busy,
                onChange: function (value) {
                    setFromUserId(value);
                    if (value === toUserId) {
                        setToUserId('');
                    }
                    resetSelectionState();
                },
            })),
            el(SelectControl, Object.assign({}, sizes, {
                label: __('New owner (successor)', 'wp-mem'),
                value: toUserId,
                options: toOptions,
                disabled: busy,
                help: __('Only members of this site who can manage workspace pages and posts are eligible.', 'wp-mem'),
                onChange: function (value) {
                    setToUserId(value);
                    resetSelectionState();
                },
            })),
            el(
                Flex,
                { justify: 'flex-start', gap: 2, wrap: true },
                el(
                    Button,
                    {
                        variant: 'secondary',
                        disabled: !canPreview,
                        isBusy: busy && !preview && !result,
                        onClick: function () { runPreview(fromUserId, toUserId); },
                    },
                    __('Preview transfer', 'wp-mem')
                ),
                onClose && !preview && !result && el(
                    Button,
                    {
                        variant: 'tertiary',
                        disabled: busy,
                        onClick: handleCancel,
                    },
                    __('Cancel', 'wp-mem')
                )
            ),
            preview && el(
                Card,
                { className: 'wm-ownership-preview' },
                el(
                    CardHeader,
                    null,
                    el(
                        'strong',
                        null,
                        __('Transfer preview', 'wp-mem') + ': ' + preview.fromUser.displayName + ' → ' + preview.toUser.displayName
                    )
                ),
                el(
                    CardBody,
                    null,
                    el(
                        Flex,
                        { direction: 'column', expanded: false, gap: 3, align: 'stretch' },
                        el(
                            'p',
                            null,
                            preview.total + ' ' + __('workspace items will move', 'wp-mem') + ' (' + formatCategorySummary(preview.counts) + ').'
                        ),
                        preview.items && preview.items.length > 0
                            ? el(
                                'ul',
                                { className: 'wm-ownership-items' },
                                preview.items.map(function (item) {
                                    return el(
                                        'li',
                                        { key: item.id },
                                        item.title + ' — ' + item.category + ' (' + item.postType + ', ' + item.status + ')'
                                    );
                                })
                            )
                            : el(
                                Notice,
                                { status: 'info', isDismissible: false },
                                __('This member has no workspace content to transfer on this site.', 'wp-mem')
                            ),
                        excludedText && el(
                            Notice,
                            { status: 'info', isDismissible: false },
                            __('Excluded and left untouched: ', 'wp-mem') + excludedText + '.'
                        ),
                        renderRemovalBlockers(preview.removalBlockers),
                        coreRemoval && el(
                            'p',
                            null,
                            coreRemoval.explanation
                        ),
                        preview.canConfirm && el(CheckboxControl, {
                            __nextHasNoMarginBottom: true,
                            label: __('Confirm reassigning these items on this site without deleting any accounts.', 'wp-mem'),
                            checked: confirmedCheck,
                            disabled: busy,
                            onChange: setConfirmedCheck,
                        }),
                        el(
                            Flex,
                            { justify: 'flex-end', gap: 2 },
                            el(
                                Button,
                                {
                                    variant: 'tertiary',
                                    disabled: busy,
                                    onClick: handleCancel,
                                },
                                __('Cancel', 'wp-mem')
                            ),
                            preview.canConfirm && el(
                                Button,
                                {
                                    variant: 'primary',
                                    isDestructive: true,
                                    disabled: busy || !confirmedCheck,
                                    isBusy: busy,
                                    onClick: function () { runConfirm(preview.previewToken); },
                                },
                                __('Confirm transfer', 'wp-mem')
                            )
                        )
                    )
                )
            ),
            result && el(
                Card,
                { className: 'wm-ownership-result' },
                el(
                    CardHeader,
                    null,
                    el(
                        'strong',
                        null,
                        result.completed
                            ? __('Ownership transfer complete', 'wp-mem')
                            : __('Ownership transfer incomplete', 'wp-mem')
                    )
                ),
                el(
                    CardBody,
                    null,
                    el(
                        Flex,
                        { direction: 'column', expanded: false, gap: 3, align: 'stretch' },
                        el(
                            Notice,
                            {
                                status: result.completed ? 'success' : 'error',
                                isDismissible: false,
                            },
                            result.completed
                                ? result.transferredCount + ' ' + __('items transferred to', 'wp-mem') + ' ' + result.toUser.displayName + ' (' + formatCategorySummary(result.counts) + ').'
                                : result.transferredCount + ' ' + __('transferred', 'wp-mem') + ', ' + result.failedCount + ' ' + __('failed', 'wp-mem') + '. ' + __('Review the errors below and retry the remaining items.', 'wp-mem')
                        ),
                        result.failed && result.failed.length > 0 && el(
                            'ul',
                            { className: 'wm-ownership-failed' },
                            result.failed.map(function (entry) {
                                return el(
                                    'li',
                                    { key: entry.id },
                                    entry.title + ': ' + entry.message
                                );
                            })
                        ),
                        renderRemovalBlockers(result.removalBlockers),
                        coreRemoval && el(
                            'p',
                            null,
                            coreRemoval.explanation + ' ',
                            el(
                                'a',
                                { href: coreRemoval.userRemoveUrl || coreRemoval.usersAdminUrl },
                                __('Open WordPress Users', 'wp-mem')
                            )
                        ),
                        el(
                            Flex,
                            { justify: 'flex-end', gap: 2 },
                            !result.completed && result.retryPreviewToken && el(
                                Button,
                                {
                                    variant: 'primary',
                                    disabled: busy,
                                    isBusy: busy,
                                    onClick: function () { runConfirm(result.retryPreviewToken); },
                                },
                                __('Retry remaining items', 'wp-mem')
                            ),
                            !result.completed && el(
                                Button,
                                {
                                    variant: 'secondary',
                                    disabled: busy,
                                    onClick: function () { runPreview(fromUserId, toUserId); },
                                },
                                __('Refresh preview', 'wp-mem')
                            ),
                            onClose && el(
                                Button,
                                {
                                    variant: result.completed ? 'primary' : 'tertiary',
                                    disabled: busy,
                                    onClick: handleCancel,
                                },
                                __('Done', 'wp-mem')
                            )
                        )
                    )
                )
            ),
            !preview && !result && coreRemoval && el(
                'p',
                null,
                coreRemoval.explanation + ' ',
                el(
                    'a',
                    { href: coreRemoval.usersAdminUrl },
                    __('WordPress Users', 'wp-mem')
                )
            )
        );
    }

    function WorkspaceLauncher() {
        const [open, setOpen] = useState(false);
        return el(
            wp.element.Fragment,
            null,
            el(
                Button,
                {
                    variant: 'secondary',
                    'data-wm-action': 'ownership-transfer',
                    onClick: function () { setOpen(true); },
                },
                __('Transfer ownership', 'wp-mem')
            ),
            open && el(
                Modal,
                {
                    title: __('Transfer workspace ownership', 'wp-mem'),
                    size: 'medium',
                    shouldCloseOnClickOutside: false,
                    onRequestClose: function () { setOpen(false); },
                },
                el(OwnershipTransferFlow, { onClose: function () { setOpen(false); } })
            )
        );
    }

    function mountAdmin() {
        const container = document.getElementById('wp-mem-ownership-transfer-root');
        if (!container) {
            return;
        }
        createRoot(container).render(
            el(
                Card,
                null,
                el(
                    CardBody,
                    null,
                    el(OwnershipTransferFlow, null)
                )
            )
        );
    }

    function mountWorkspace() {
        let mountedHost = null;
        let activeRoot = null;

        const attach = function () {
            let host = document.getElementById('wp-mem-ownership-trigger');
            if (!host) {
                const target = document.getElementById('wm-admin');
                if (!target) {
                    return;
                }
                host = document.createElement('div');
                host.id = 'wp-mem-ownership-trigger';
                host.style.marginTop = '8px';
                target.append(host);
            }
            if (mountedHost === host) {
                return;
            }
            if (activeRoot) {
                try { activeRoot.unmount(); } catch (_err) {}
                activeRoot = null;
            }
            mountedHost = host;
            activeRoot = createRoot(host);
            activeRoot.render(el(WorkspaceLauncher, null));
        };

        attach();
        const observer = new MutationObserver(attach);
        observer.observe(document.body, { childList: true, subtree: true });
    }

    const start = function () {
        if (config.surface === 'admin') {
            mountAdmin();
        } else {
            mountWorkspace();
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})(window.wp);
