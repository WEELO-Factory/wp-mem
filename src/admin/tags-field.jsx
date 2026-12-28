import { useId, useLayoutEffect, useMemo, useRef } from '@wordpress/element';
import { Flex, FormTokenField, Notice } from '@wordpress/components';
import { normalizeTagTokens, tagTokens, validateTagsValue } from '../../scripts/dataviews/fields.mjs';

const sizes = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
const tokenMessages = {
    added: 'Tag added.',
    removed: 'Tag removed.',
    remove: 'Remove tag',
    __experimentalInvalid: 'Invalid tag',
};

/**
 * Validated tags editor composing WordPress FormTokenField and Notice.
 *
 * Keeps unlisted tags visible as core `is-error` tokens instead of silently
 * discarding them on Enter/Tab, attaches `aria-invalid` and `aria-describedby`
 * to the token input, and announces the allowed choices via Notice.
 */
/**
 * @param {{ label: any, value: any, options?: any, onChange: any, disabled?: boolean, placeholder?: any, help?: any }} props
 */
export function ValidatedTagsField({
    label,
    value,
    options = [],
    onChange,
    disabled = false,
    placeholder,
    help,
}) {
    const wrapperRef = useRef(null);
    const errorId = useId();
    const allowed = useMemo(
        () => (Array.isArray(options) ? options.map((option) => String(option).trim()).filter(Boolean) : []),
        [options]
    );
    const normalized = useMemo(() => normalizeTagTokens(value), [value]);
    const validation = useMemo(() => validateTagsValue(normalized, allowed), [normalized, allowed]);
    const tokens = useMemo(() => tagTokens(normalized, allowed), [normalized, allowed]);

    useLayoutEffect(() => {
        const input = wrapperRef.current?.querySelector('input[type="text"]');
        if (!input) return;
        const describedBy = (input.getAttribute('aria-describedby') || '')
            .split(/\s+/)
            .filter((id) => id && id !== errorId);
        if (!validation.valid) {
            input.setAttribute('aria-invalid', 'true');
            describedBy.push(errorId);
        } else {
            input.removeAttribute('aria-invalid');
        }
        if (describedBy.length) input.setAttribute('aria-describedby', describedBy.join(' '));
        else input.removeAttribute('aria-describedby');
    });

    return (
        <div ref={wrapperRef} className="wm-tags-field">
            <Flex direction="column" expanded={false} justify="flex-start" gap={2} align="stretch">
                <FormTokenField
                    {...sizes}
                    label={label}
                    value={tokens}
                    suggestions={allowed}
                    disabled={disabled}
                    placeholder={placeholder}
                    help={help ?? (allowed.length ? '' : undefined)}
                    messages={tokenMessages}
                    tokenizeOnBlur
                    onChange={(nextTokens) => onChange(normalizeTagTokens(nextTokens))}
                />
                {!validation.valid && (
                    <Notice status="error" isDismissible={false} spokenMessage={validation.message}>
                        <span id={errorId}>{validation.message}</span>
                    </Notice>
                )}
            </Flex>
        </div>
    );
}
