(function (wp) {
    'use strict';

    if (!wp || !wp.element || !wp.components || !wp.apiFetch) {
        return;
    }

    const { createElement, useEffect, useRef, useState } = wp.element;
    const { Button, Flex, Modal, Notice, RadioControl, TextControl } = wp.components;
    const apiFetch = wp.apiFetch;
    let latestAccount = window.wpMemAccountConfig && window.wpMemAccountConfig.initial;

    if (!latestAccount) {
        return;
    }

    function modeLabel(mode) {
        return mode === 'native' ? 'WordPress admin' : 'wp-mem workspace';
    }

    function AccountDialog({ onClose, onNameChange }) {
        const [account, setAccount] = useState(latestAccount);
        const [displayName, setDisplayName] = useState(latestAccount.displayName || '');
        const [openingPreference, setOpeningPreference] = useState(latestAccount.openingPreference || 'default');
        const [saving, setSaving] = useState(false);
        const [error, setError] = useState('');
        const [status, setStatus] = useState('');
        const dirtyRef = useRef(false);
        const fetchControllerRef = useRef(null);

        useEffect(() => {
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
                    onNameChange(fresh.displayName);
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
        }, [onNameChange]);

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
                    onNameChange(updated.displayName);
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
        const contrastForm = /** @type {HTMLFormElement | null} */ (document.getElementById('wp-mem-contrast-form'));
        const hasChanges = displayName !== account.displayName ||
            openingPreference !== (account.openingPreference || 'default');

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
                                    accessibleWhenDisabled: true,
                                    isBusy: saving,
                                },
                                'Save changes'
                            )
                        )
                    )
                ),
                contrastForm && createElement(
                    Button,
                    {
                        variant: 'secondary',
                        type: 'submit',
                        form: contrastForm.id,
                        'aria-pressed': document.body.classList.contains('wp-mem-high-contrast'),
                        disabled: saving || hasChanges,
                        onClick: () => { /** @type {HTMLInputElement} */ (contrastForm.elements.namedItem('wp_mem_return_hash')).value = window.location.hash; },
                    },
                    'High contrast'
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

    window.wpMemAccountConfig.Dialog = AccountDialog;
})(window.wp);
