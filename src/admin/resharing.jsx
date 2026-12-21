import { useEffect, useState } from '@wordpress/element';
import { Button, Flex, Notice, SelectControl } from '@wordpress/components';
import { useWorkspace } from './ui.jsx';
import {
    ALL_GRANT_LEVELS,
    RESHARING_MODES,
    delegateLimitNotice,
    grantLevelLabel,
    resharingStatusText,
} from './resharing.mjs';

const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
const allLevelOptions = ALL_GRANT_LEVELS.map((value) => ({ value, label: grantLevelLabel(value) }));

export function ResharingStatus({ resharing }) {
    const text = resharingStatusText(resharing);
    if (!text) return null;
    return <p className="wm-resharing-status">{text}</p>;
}

export function DelegateShareNotice({ resharing }) {
    const text = delegateLimitNotice(resharing);
    if (!text) return null;
    return (
        <Notice status="info" isDismissible={false}>
            {text}
        </Notice>
    );
}

export function ResharingPolicyPanel({ details, path, busy, run }) {
    const { app } = useWorkspace();
    const resharing = details.data?.resharing;
    const [mode, setMode] = useState(resharing?.mode || 'owner_only');
    const [editorMaxLevel, setEditorMaxLevel] = useState(resharing?.editorMaxLevel || 'view');
    const [delegateUserId, setDelegateUserId] = useState('');
    const [delegateMaxLevel, setDelegateMaxLevel] = useState('view');

    const delegates = Array.isArray(resharing?.delegates) ? resharing.delegates : [];
    const eligible = Array.isArray(resharing?.eligibleCollaborators) ? resharing.eligibleCollaborators : [];

    useEffect(() => {
        if (!resharing) return;
        setMode(resharing.mode || 'owner_only');
        setEditorMaxLevel(resharing.editorMaxLevel || 'view');
    }, [resharing?.mode, resharing?.editorMaxLevel]);

    useEffect(() => {
        if (!eligible.length) {
            setDelegateUserId('');
            return;
        }
        const ids = eligible.map((item) => String(item.userId));
        if (!ids.includes(delegateUserId)) {
            setDelegateUserId(ids[0]);
        }
    }, [eligible, delegateUserId]);

    if (!resharing?.canManagePolicy) {
        return null;
    }

    const savePolicy = (payload) =>
        run(async () => {
            const result = await app.api(path + '/resharing-policy', {
                method: 'POST',
                data: payload,
            });
            details.update((previous) => ({ ...previous, resharing: result }));
            app.notice('Resharing policy updated.');
        });

    const addDelegate = () => {
        const uid = Number(delegateUserId);
        if (!uid) return;
        const next = [
            ...delegates
                .filter((item) => Number(item.userId) !== uid)
                .map((item) => ({ userId: Number(item.userId), maxLevel: item.maxLevel })),
            { userId: uid, maxLevel: delegateMaxLevel },
        ];
        return savePolicy({ mode: 'delegates', editorMaxLevel, delegates: next });
    };

    const removeDelegate = (uid) => {
        const next = delegates
            .filter((item) => Number(item.userId) !== Number(uid))
            .map((item) => ({ userId: Number(item.userId), maxLevel: item.maxLevel }));
        return savePolicy({ mode: 'delegates', editorMaxLevel, delegates: next });
    };

    return (
        <section aria-label="Resharing policy">
            <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                <h2>Who can reshare</h2>
                <SelectControl
                    {...sizes}
                    label="Who can reshare"
                    value={mode}
                    options={RESHARING_MODES}
                    disabled={busy}
                    onChange={setMode}
                />
                {mode === 'editors' && (
                    <SelectControl
                        {...sizes}
                        label="Maximum access editors can grant"
                        value={editorMaxLevel}
                        options={allLevelOptions}
                        disabled={busy}
                        onChange={setEditorMaxLevel}
                    />
                )}
                {mode !== 'delegates' && (
                    <Button
                        variant="secondary"
                        disabled={busy}
                        onClick={() =>
                            savePolicy(
                                mode === 'editors'
                                    ? { mode: 'editors', editorMaxLevel }
                                    : { mode: 'owner_only' }
                            )
                        }
                    >
                        Save resharing policy
                    </Button>
                )}
                {mode === 'delegates' && (
                    <>
                        {eligible.length > 0 ? (
                            <>
                                <SelectControl
                                    {...sizes}
                                    label="Eligible editor"
                                    value={delegateUserId}
                                    options={eligible.map((item) => ({
                                        value: String(item.userId),
                                        label: item.name + (item.email ? ' (' + item.email + ')' : ''),
                                    }))}
                                    disabled={busy}
                                    onChange={setDelegateUserId}
                                />
                                <SelectControl
                                    {...sizes}
                                    label="Maximum access delegate can grant"
                                    value={delegateMaxLevel}
                                    options={allLevelOptions}
                                    disabled={busy}
                                    onChange={setDelegateMaxLevel}
                                />
                                <Button
                                    variant="secondary"
                                    disabled={busy || !delegateUserId}
                                    onClick={addDelegate}
                                >
                                    Allow resharing
                                </Button>
                            </>
                        ) : (
                            <p>No eligible editors on this page yet. Grant edit access to a collaborator first.</p>
                        )}
                        {delegates.map((item) => (
                            <Flex key={item.userId} wrap>
                                <span>
                                    {item.name || item.email} · up to {grantLevelLabel(item.maxLevel)}
                                    {item.eligible === false ? ' (no longer eligible)' : ''}
                                </span>
                                <Button
                                    disabled={busy}
                                    isDestructive
                                    onClick={() => removeDelegate(item.userId)}
                                >
                                    Remove delegate
                                </Button>
                            </Flex>
                        ))}
                    </>
                )}
                <p>
                    Changes apply immediately. Existing links, invitations and grants remain active until you revoke
                    them. Delegates can only change or revoke items they created within their current access limit;
                    owners and administrators can manage all existing access.
                </p>
            </Flex>
        </section>
    );
}
