import { useState } from '@wordpress/element';
import { Button, Flex, Modal, Notice, SelectControl, TextControl } from '@wordpress/components';
import { post } from './ui.jsx';
import {
    canManageWikiSections,
    wikiRemoveSectionImpact,
    wikiSectionFilterOptions,
    wikiSectionLabelForPage,
    wikiSectionSelectOptions,
} from './wiki.mjs';

export function WikiSectionFilter({ index, value, onChange }) {
    const options = wikiSectionFilterOptions(index);
    return (
        <SelectControl
            label="Filter by section"
            value={value}
            options={options}
            onChange={onChange}
            data-wp-mem-wiki-section-filter=""
            __next40pxDefaultSize
            __nextHasNoMarginBottom
        />
    );
}

export function WikiSectionPicker({ pageId, title, value, sections, busy, onChange }) {
    const options = wikiSectionSelectOptions(sections);
    return (
        <SelectControl
            label={wikiSectionLabelForPage(title)}
            value={value || ''}
            options={options}
            onChange={onChange}
            disabled={busy}
            data-wp-mem-wiki-section-select=""
            data-page-id={String(pageId)}
            __next40pxDefaultSize
            __nextHasNoMarginBottom
        />
    );
}

export function WikiSectionsManager({ app, index, onUpdated, onFeedback }) {
    const [open, setOpen] = useState(false);
    const [newLabel, setNewLabel] = useState('');
    const [editingKey, setEditingKey] = useState('');
    const [editingLabel, setEditingLabel] = useState('');
    const [removingSection, setRemovingSection] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    if (!canManageWikiSections(index)) {
        return null;
    }

    const definitions = Array.isArray(index.sectionDefinitions) ? index.sectionDefinitions : [];

    const closeModal = () => {
        if (busy) return;
        setOpen(false);
        setEditingKey('');
        setEditingLabel('');
        setRemovingSection(null);
        setError('');
    };

    const runAction = async (payload, successMessage) => {
        setBusy(true);
        setError('');
        try {
            const result = await post(app, '/wiki/sections', {
                root_page_id: Number(index.rootPageId || 0),
                ...payload,
            });
            if (result?.index) {
                onUpdated(result.index);
            }
            if (onFeedback) {
                onFeedback(successMessage);
            }
            return result;
        } catch (err) {
            setError(err.message || 'Could not update wiki sections.');
            return null;
        } finally {
            setBusy(false);
        }
    };

    const handleAdd = async (event) => {
        event.preventDefault();
        const result = await runAction({ action: 'add', label: newLabel }, 'Section added.');
        if (result) {
            setNewLabel('');
        }
    };

    const handleRename = async (event) => {
        event.preventDefault();
        if (!editingKey) return;
        const result = await runAction(
            { action: 'rename', section_key: editingKey, label: editingLabel },
            'Section renamed.'
        );
        if (result) {
            setEditingKey('');
            setEditingLabel('');
        }
    };

    const handleConfirmRemove = async () => {
        if (!removingSection) return;
        const result = await runAction(
            { action: 'remove', section_key: removingSection.key },
            `Removed section “${removingSection.label}”.`
        );
        if (result) {
            setRemovingSection(null);
        }
    };

    return (
        <>
            <Button
                variant="secondary"
                data-wp-mem-wiki-manage-sections=""
                onClick={() => {
                    setError('');
                    setEditingKey('');
                    setRemovingSection(null);
                    setOpen(true);
                }}
            >
                Manage sections
            </Button>

            {open && (
                <Modal
                    title={`Manage sections — ${index.rootTitle || 'Team Wiki'}`}
                    size="medium"
                    onRequestClose={closeModal}
                    isDismissible={!busy}
                    shouldCloseOnClickOutside={false}
                >
                    <div data-wp-mem-wiki-sections-modal="">
                        <Flex direction="column" expanded={false} gap={4} align="stretch">
                            {error && (
                                <Notice status="error" isDismissible={false}>
                                    {error}
                                </Notice>
                            )}

                            {removingSection ? (
                                <div data-wp-mem-wiki-remove-confirm="">
                                    <Flex direction="column" expanded={false} gap={3} align="stretch">
                                        <Notice status="warning" isDismissible={false}>
                                            {wikiRemoveSectionImpact(removingSection, index)}
                                        </Notice>
                                        <Flex justify="flex-end" wrap gap={2}>
                                            <Button
                                                variant="tertiary"
                                                disabled={busy}
                                                onClick={() => {
                                                    setError('');
                                                    setRemovingSection(null);
                                                }}
                                            >
                                                Cancel
                                            </Button>
                                            <Button
                                                variant="primary"
                                                isDestructive
                                                disabled={busy}
                                                isBusy={busy}
                                                data-wp-mem-wiki-confirm-remove=""
                                                onClick={handleConfirmRemove}
                                            >
                                                Remove section
                                            </Button>
                                        </Flex>
                                    </Flex>
                                </div>
                            ) : (
                                <>
                                    <form onSubmit={handleAdd} data-wp-mem-wiki-add-section-form="">
                                        <Flex justify="flex-start" align="flex-end" wrap gap={2}>
                                            <TextControl
                                                label="New section name"
                                                value={newLabel}
                                                onChange={setNewLabel}
                                                placeholder="e.g. Troubleshooting or FAQs"
                                                disabled={busy}
                                                __next40pxDefaultSize
                                                __nextHasNoMarginBottom
                                            />
                                            <Button
                                                type="submit"
                                                variant="primary"
                                                disabled={busy}
                                                isBusy={busy}
                                                data-wp-mem-wiki-add-section-submit=""
                                            >
                                                Add section
                                            </Button>
                                        </Flex>
                                    </form>

                                    {definitions.length === 0 ? (
                                        <p data-wp-mem-wiki-no-sections="">
                                            No sections configured for this handbook. Pages remain uncategorized until
                                            you add a section.
                                        </p>
                                    ) : (
                                        <Flex direction="column" expanded={false} gap={2} align="stretch">
                                            {definitions.map((sec) => {
                                                const isEditing = editingKey === sec.key;
                                                const count = Array.isArray(index.sections?.[sec.key])
                                                    ? index.sections[sec.key].length
                                                    : Number(sec.count || 0);
                                                return (
                                                    <div
                                                        key={sec.key}
                                                        className="wm-member-row"
                                                        data-wp-mem-wiki-section-item={sec.key}
                                                    >
                                                        {isEditing ? (
                                                            <form onSubmit={handleRename}>
                                                                <Flex
                                                                    justify="space-between"
                                                                    align="flex-end"
                                                                    wrap
                                                                    gap={2}
                                                                >
                                                                    <TextControl
                                                                        label={`Rename ${sec.label}`}
                                                                        value={editingLabel}
                                                                        onChange={setEditingLabel}
                                                                        disabled={busy}
                                                                        __next40pxDefaultSize
                                                                        __nextHasNoMarginBottom
                                                                    />
                                                                    <Flex justify="flex-end" wrap gap={2} expanded={false}>
                                                                        <Button
                                                                            type="submit"
                                                                            variant="primary"
                                                                            disabled={busy}
                                                                            isBusy={busy}
                                                                            data-wp-mem-wiki-save-rename=""
                                                                        >
                                                                            Save name
                                                                        </Button>
                                                                        <Button
                                                                            variant="tertiary"
                                                                            disabled={busy}
                                                                            onClick={() => {
                                                                                setEditingKey('');
                                                                                setEditingLabel('');
                                                                                setError('');
                                                                            }}
                                                                        >
                                                                            Cancel
                                                                        </Button>
                                                                    </Flex>
                                                                </Flex>
                                                            </form>
                                                        ) : (
                                                            <Flex justify="space-between" align="center" wrap gap={2}>
                                                                <span>
                                                                    <strong>{sec.label}</strong>{' '}
                                                                    <span>
                                                                        ({count} {count === 1 ? 'page' : 'pages'})
                                                                    </span>
                                                                </span>
                                                                <Flex justify="flex-end" wrap gap={2} expanded={false}>
                                                                    <Button
                                                                        variant="secondary"
                                                                        disabled={busy}
                                                                        data-wp-mem-wiki-rename-section={sec.key}
                                                                        onClick={() => {
                                                                            setError('');
                                                                            setEditingKey(sec.key);
                                                                            setEditingLabel(sec.label);
                                                                        }}
                                                                    >
                                                                        Rename
                                                                    </Button>
                                                                    <Button
                                                                        variant="tertiary"
                                                                        isDestructive
                                                                        disabled={busy}
                                                                        data-wp-mem-wiki-remove-section={sec.key}
                                                                        onClick={() => {
                                                                            setError('');
                                                                            setRemovingSection(sec);
                                                                        }}
                                                                    >
                                                                        Remove
                                                                    </Button>
                                                                </Flex>
                                                            </Flex>
                                                        )}
                                                    </div>
                                                );
                                            })}
                                        </Flex>
                                    )}

                                    <Flex justify="flex-end">
                                        <Button variant="secondary" disabled={busy} onClick={closeModal}>
                                            Done
                                        </Button>
                                    </Flex>
                                </>
                            )}
                        </Flex>
                    </div>
                </Modal>
            )}
        </>
    );
}
