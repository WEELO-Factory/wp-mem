(function (wp) {
    'use strict';

    if (!wp || !wp.element || !wp.components || !wp.apiFetch) {
        return;
    }

    const { createElement, createRoot, useEffect, useRef, useState } = wp.element;
    const { Button, Flex, Modal, Notice, RadioControl, TextControl } = wp.components;
    const apiFetch = wp.apiFetch;
    let latestAccount = window.wpMemAccountConfig && window.wpMemAccountConfig.initial;

    if (!latestAccount) {
        return;
    }

    function modeLabel(mode) {
        return mode === 'native' ? 'WordPress admin' : 'wp-mem workspace';
    }

    function syncWorkspaceIdentity(account) {
        if (!account || !account.displayName) {
            return;
        }

        document.querySelectorAll('[data-wp-mem-account-display-name]').forEach((node) => {
            node.textContent = account.displayName;
        });

        if (window.wpMemConfig) {
            window.wpMemConfig.userName = account.displayName;
        }

        const heading = document.querySelector('#wm-content > .wm-screen > h1');
        if (heading) {
            const match = heading.textContent.match(/^(Good (?:morning|afternoon|evening))/);
            const firstWord = account.displayName.trim().split(/\s+/)[0];
            if (match && firstWord) {
                heading.textContent = match[1] + ', ' + firstWord;
            }
        }
    }

    function AccountDialog({ open, onClose }) {
        const [account, setAccount] = useState(latestAccount);
        const [displayName, setDisplayName] = useState(latestAccount.displayName || '');
        const [openingPreference, setOpeningPreference] = useState(latestAccount.openingPreference || 'default');
        const [saving, setSaving] = useState(false);
        const [error, setError] = useState('');
        const [status, setStatus] = useState('');
        const dirtyRef = useRef(false);
        const fetchControllerRef = useRef(null);

        useEffect(() => {
            if (!open) {
                return;
            }
            dirtyRef.current = false;
            setAccount(latestAccount);
            setDisplayName(latestAccount.displayName || '');
            setOpeningPreference(latestAccount.openingPreference || 'default');
            setError('');
            setStatus('');

            const controller = new AbortController();
            fetchControllerRef.current = controller;
            let active = true;
            apiFetch({ path: '/wp-mem/v1/account', signal: controller.signal })
                .then((fresh) => {
                    if (!active || !fresh) {
                        return;
                    }
                    latestAccount = fresh;
                    setAccount(fresh);
                    syncWorkspaceIdentity(fresh);
                    if (!dirtyRef.current) {
                        setDisplayName(fresh.displayName || '');
                        setOpeningPreference(fresh.openingPreference || 'default');
                    }
                })
                .catch((err) => {
                    if (active && (!err || err.name !== 'AbortError')) {
                        setError((err && err.message) || 'Could not load account settings.');
                    }
                });
            return () => {
                active = false;
                controller.abort();
                if (fetchControllerRef.current === controller) {
                    fetchControllerRef.current = null;
                }
            };
        }, [open]);

        if (!open) {
            return null;
        }

        const updateDisplayName = (value) => {
            dirtyRef.current = true;
            if (fetchControllerRef.current) {
                fetchControllerRef.current.abort();
            }
            setDisplayName(value);
        };

        const updateOpeningPreference = (value) => {
            dirtyRef.current = true;
            if (fetchControllerRef.current) {
                fetchControllerRef.current.abort();
            }
            setOpeningPreference(value);
        };

        const handleSubmit = (event) => {
            event.preventDefault();
            if (saving) {
                return;
            }
            dirtyRef.current = true;
            if (fetchControllerRef.current) {
                fetchControllerRef.current.abort();
            }
            setSaving(true);
            setError('');
            setStatus('');

            apiFetch({
                path: '/wp-mem/v1/account',
                method: 'POST',
                data: {
                    displayName,
                    openingPreference,
                },
            })
                .then((updated) => {
                    latestAccount = updated;
                    dirtyRef.current = false;
                    setAccount(updated);
                    setDisplayName(updated.displayName || '');
                    setOpeningPreference(updated.openingPreference || 'default');
                    syncWorkspaceIdentity(updated);
                    setStatus('Account settings saved.');
                })
                .catch((err) => {
                    setError((err && err.message) || 'Account settings could not be saved.');
                })
                .finally(() => {
                    setSaving(false);
                });
        };

        const handoff = account.handoff || {};
        const siteDefaultText = modeLabel(account.siteDefaultMode);

        return createElement(
            Modal,
            {
                title: 'Account',
                onRequestClose: () => {
                    if (!saving) {
                        onClose();
                    }
                },
                isDismissible: !saving,
            },
            createElement(
                Flex,
                {
                    direction: 'column',
                    expanded: false,
                    justify: 'flex-start',
                    gap: 4,
                    align: 'stretch',
                },
                createElement(
                    'dl',
                    { className: 'wp-mem-account-identity-list' },
                    createElement('dt', null, 'Signed in as'),
                    createElement('dd', { 'data-wp-mem-account-modal-name': '' }, account.displayName || ''),
                    createElement('dt', null, 'Username'),
                    createElement('dd', { 'data-wp-mem-account-modal-username': '' }, account.username || ''),
                    createElement('dt', null, 'Email'),
                    createElement('dd', { 'data-wp-mem-account-modal-email': '' }, account.email || '')
                ),
                account.pendingEmail
                    ? createElement(
                          Notice,
                          { status: 'warning', isDismissible: false },
                          'Pending email change to ' +
                              account.pendingEmail +
                              '. Check your inbox to confirm, or cancel it in WordPress Profile.'
                      )
                    : null,
                createElement(
                    'form',
                    { onSubmit: handleSubmit, noValidate: true },
                    createElement(
                        Flex,
                        {
                            direction: 'column',
                            expanded: false,
                            justify: 'flex-start',
                            gap: 4,
                            align: 'stretch',
                        },
                        createElement(TextControl, {
                            label: 'Display name',
                            value: displayName,
                            onChange: updateDisplayName,
                            help: 'Shown in the workspace and across WordPress.',
                            __nextHasNoMarginBottom: true,
                            __next40pxDefaultSize: true,
                        }),
                        createElement(RadioControl, {
                            label: 'After sign-in',
                            selected: openingPreference,
                            onChange: updateOpeningPreference,
                            help: 'Applies only to your account on this site for standalone sign-ins.',
                            options: [
                                {
                                    label: 'Site default (' + siteDefaultText + ')',
                                    value: 'default',
                                },
                                {
                                    label: 'wp-mem workspace',
                                    value: 'workspace',
                                },
                                {
                                    label: 'WordPress admin',
                                    value: 'native',
                                },
                            ],
                        }),
                        error
                            ? createElement(Notice, { status: 'error', isDismissible: false }, error)
                            : null,
                        status
                            ? createElement(Notice, { status: 'success', isDismissible: false }, status)
                            : null,
                        createElement(
                            Flex,
                            { justify: 'flex-end', gap: 2 },
                            createElement(
                                Button,
                                {
                                    variant: 'tertiary',
                                    onClick: onClose,
                                    disabled: saving,
                                },
                                'Close'
                            ),
                            createElement(
                                Button,
                                {
                                    type: 'submit',
                                    variant: 'primary',
                                    disabled: saving,
                                    isBusy: saving,
                                },
                                'Save changes'
                            )
                        )
                    )
                ),
                createElement(
                    'section',
                    {
                        className: 'wp-mem-account-security',
                        'aria-labelledby': 'wp-mem-account-security-heading',
                    },
                    createElement('h3', { id: 'wp-mem-account-security-heading' }, 'Email and password'),
                    createElement(
                        'p',
                        null,
                        'Email changes require WordPress confirmation. Manage your email address and password in WordPress Profile.'
                    ),
                    createElement(
                        Flex,
                        { justify: 'flex-start', wrap: true, gap: 2 },
                        handoff.emailManagementUrl
                            ? createElement(
                                  Button,
                                  {
                                      variant: 'secondary',
                                      href: handoff.emailManagementUrl,
                                  },
                                  'Change email'
                              )
                            : null,
                        handoff.passwordManagementUrl
                            ? createElement(
                                  Button,
                                  {
                                      variant: 'secondary',
                                      href: handoff.passwordManagementUrl,
                                  },
                                  'Change password'
                              )
                            : null,
                        handoff.profileUrl
                            ? createElement(
                                  Button,
                                  {
                                      variant: 'tertiary',
                                      href: handoff.profileUrl,
                                  },
                                  'Open WordPress Profile'
                              )
                            : null
                    )
                )
            )
        );
    }

    let openDialog = null;

    function AccountApp() {
        const [open, setOpen] = useState(false);

        useEffect(() => {
            openDialog = () => setOpen(true);
            return () => {
                openDialog = null;
            };
        }, []);

        return createElement(AccountDialog, {
            open,
            onClose: () => setOpen(false),
        });
    }

    function upgradeTrigger() {
        const link = document.querySelector('#wp-mem-account-control [data-wp-mem-account-open]');
        if (!link || link.tagName === 'BUTTON') {
            return;
        }
        const button = document.createElement('button');
        button.type = 'button';
        button.className = link.className;
        button.textContent = link.textContent;
        button.setAttribute('data-wp-mem-account-open', '');
        button.setAttribute('data-wm-action', 'account');
        button.setAttribute('aria-haspopup', 'dialog');
        link.replaceWith(button);
    }

    function mount() {
        upgradeTrigger();
        const host = document.createElement('div');
        host.id = 'wp-mem-account-modal-root';
        document.body.appendChild(host);
        createRoot(host).render(createElement(AccountApp));

        document.addEventListener('click', (event) => {
            const trigger = event.target && event.target.closest('[data-wp-mem-account-open]');
            if (!trigger) {
                return;
            }
            event.preventDefault();
            if (typeof openDialog === 'function') {
                openDialog();
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mount, { once: true });
    } else {
        mount();
    }
})(window.wp);
