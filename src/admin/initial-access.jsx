import { useEffect, useState } from '@wordpress/element';
import { Button, CheckboxControl, Flex, Notice, SelectControl } from '@wordpress/components';
import { Loading, useResource, useSubmit, useWorkspace } from './ui.jsx';
import {
    AUDIENCE_OPTIONS,
    LEVEL_OPTIONS,
    PARENT_LEVEL_OPTIONS,
    buildPolicyPayload,
    effectiveCreationPreview,
    validatePolicyDraft,
} from './initial-access.mjs';

const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

/**
 * Parent initial-access policy manager rendered inside the Share page dialog
 * for authorized page managers (#354).
 */
export function ParentInitialAccessPanel({ pageId }) {
    const { app } = useWorkspace();
    const path = pageId ? '/initial-access/pages/' + pageId : null;
    const resource = useResource(path);
    const data = resource.data;
    const { run, busy, error } = useSubmit();

    const [audience, setAudience] = useState('private');
    const [defaultLevel, setDefaultLevel] = useState('match');
    const [grants, setGrants] = useState([]);
    const [selectedUser, setSelectedUser] = useState('');
    const [selectedLevel, setSelectedLevel] = useState('view');
    const [validationError, setValidationError] = useState('');

    useEffect(() => {
        if (!data) return;
        const policy = data.policy;
        setAudience(policy?.audience || 'private');
        setDefaultLevel(policy?.defaultLevel || 'match');
        setGrants(
            Array.isArray(policy?.grants)
                ? policy.grants.map((g) => ({
                      userId: Number(g.userId),
                      name: g.name,
                      level: g.level,
                      stale: Boolean(g.stale),
                  }))
                : []
        );
        setValidationError('');
    }, [data?.pageId, data?.configured, data?.policy?.updatedAt, data?.policy?.audience]);

    if (!data) {
        return <Loading resource={resource} />;
    }
    if (!data.canManage) {
        return null;
    }

    const candidates = Array.isArray(data.candidates) ? data.candidates : [];
    const addedIds = new Set(grants.map((g) => Number(g.userId)));
    const availableCandidates = candidates.filter((c) => !addedIds.has(Number(c.userId)));
    const candidateOptions = [
        { value: '', label: availableCandidates.length ? 'Select a workspace member…' : 'No more members available' },
        ...availableCandidates.map((c) => ({ value: String(c.userId), label: c.name })),
    ];

    const addMember = () => {
        const uid = Number(selectedUser);
        if (!uid) return;
        const match = candidates.find((c) => Number(c.userId) === uid);
        if (!match) return;
        setGrants((prev) => [...prev, { userId: uid, name: match.name, level: selectedLevel, stale: false }]);
        setSelectedUser('');
        setValidationError('');
    };

    const removeMember = (uid) => {
        setGrants((prev) => prev.filter((g) => Number(g.userId) !== Number(uid)));
        setValidationError('');
    };

    const updateMemberLevel = (uid, level) => {
        setGrants((prev) => prev.map((g) => (Number(g.userId) === Number(uid) ? { ...g, level } : g)));
    };

    const savePolicy = () => {
        const draft = { audience, defaultLevel, grants };
        const check = validatePolicyDraft(draft);
        if (!check.ok) {
            setValidationError(check.error);
            return;
        }
        setValidationError('');
        run(async () => {
            const result = await app.api(path, { method: 'POST', data: buildPolicyPayload(draft) });
            resource.update(() => result);
            app.notice('Initial access policy saved for new subpages.', 'success');
        });
    };

    const clearPolicy = () => {
        setValidationError('');
        run(async () => {
            const result = await app.api(path, { method: 'DELETE' });
            resource.update(() => result);
            app.notice('Initial access policy cleared. New subpages default to private.', 'success');
        });
    };

    return (
        <section aria-label="Initial access for new subpages">
            <hr />
            <Flex direction="column" expanded={false} justify="flex-start" gap={3} align="stretch">
                <strong>Initial access for new subpages</strong>
                <p>{data.preview?.summary}</p>
                <SelectControl
                    {...sizes}
                    label="New subpage audience"
                    value={audience}
                    disabled={busy}
                    options={AUDIENCE_OPTIONS}
                    onChange={(value) => {
                        setAudience(value);
                        setValidationError('');
                    }}
                />
                {audience === 'members' && (
                    <Flex direction="column" expanded={false} justify="flex-start" gap={2} align="stretch">
                        <Flex wrap align="flex-end" gap={2}>
                            <SelectControl
                                {...sizes}
                                label="Member"
                                value={selectedUser}
                                disabled={busy || availableCandidates.length === 0}
                                options={candidateOptions}
                                onChange={setSelectedUser}
                            />
                            <SelectControl
                                {...sizes}
                                label="Member access"
                                value={selectedLevel}
                                disabled={busy}
                                options={LEVEL_OPTIONS}
                                onChange={setSelectedLevel}
                            />
                            <Button
                                variant="secondary"
                                disabled={busy || !selectedUser}
                                onClick={addMember}
                            >
                                Add member
                            </Button>
                        </Flex>
                        {grants.map((item) => (
                            <Flex key={item.userId} wrap align="center" gap={2}>
                                <span>
                                    {item.name}
                                    {item.stale ? ' (unavailable)' : ''} · {item.level}
                                </span>
                                <SelectControl
                                    {...sizes}
                                    label={'Initial access for ' + item.name}
                                    value={item.level}
                                    disabled={busy}
                                    options={LEVEL_OPTIONS}
                                    onChange={(level) => updateMemberLevel(item.userId, level)}
                                />
                                <Button
                                    isDestructive
                                    disabled={busy}
                                    onClick={() => removeMember(item.userId)}
                                >
                                    Remove
                                </Button>
                            </Flex>
                        ))}
                    </Flex>
                )}
                {audience === 'parent_collaborators' && (
                    <>
                        <SelectControl
                            {...sizes}
                            label="Collaborator access"
                            value={defaultLevel}
                            disabled={busy}
                            options={PARENT_LEVEL_OPTIONS}
                            onChange={setDefaultLevel}
                        />
                        <p>
                            Applies active direct collaborators on this page to newly created subpages. Share links and
                            invitations are never reused, and existing subpages are unchanged.
                        </p>
                    </>
                )}
                {(validationError || error) && (
                    <Notice status="error" isDismissible={false}>
                        {validationError || error}
                    </Notice>
                )}
                <Flex justify="flex-start" gap={2} wrap>
                    <Button variant="primary" disabled={busy} isBusy={busy} onClick={savePolicy}>
                        Save policy
                    </Button>
                    {data.configured && (
                        <Button variant="secondary" isDestructive disabled={busy} onClick={clearPolicy}>
                            Clear policy
                        </Button>
                    )}
                </Flex>
            </Flex>
        </section>
    );
}

/**
 * Effective initial-access preview banner shown before creating a new page (#354).
 */
export function NewPageAudienceBar({ preview, keepPrivate, onTogglePrivate }) {
    const effective = effectiveCreationPreview(preview, keepPrivate);
    return (
        <div className="wm-initial-access-preview" role="region" aria-label="Initial access preview">
            <Notice status="info" isDismissible={false}>
                <Flex direction="column" expanded={false} justify="flex-start" gap={2} align="stretch">
                    <span>{effective.summary}</span>
                    {effective.canOverridePrivate && (
                        <CheckboxControl
                            __nextHasNoMarginBottom
                            label="Keep this page private (do not apply parent sharing)"
                            checked={Boolean(keepPrivate)}
                            onChange={(value) => onTogglePrivate?.(Boolean(value))}
                        />
                    )}
                </Flex>
            </Notice>
        </div>
    );
}
