import { Button, TextControl } from '@wordpress/components';
import { wikiNoteLabel } from './wiki.mjs';
import { wikiExpiryLabel, wikiInitialExpiryInput } from './wiki-expiry.mjs';

// Only edited values belong to the draft. A refreshed page or section can
// update the saved verification without overwriting the next edit.
export function WikiReviewFields({ item, title = item.title, draft, onChange, busy }) {
    const expiresAt = draft.expiresAt ?? wikiInitialExpiryInput(item);
    return (
        <>
            <TextControl
                label={wikiNoteLabel(title)}
                value={draft.note ?? item.reviewNote ?? ''}
                onChange={(note) => onChange({ ...draft, note })}
                placeholder="Optional note"
                disabled={busy}
                __next40pxDefaultSize
                __nextHasNoMarginBottom
            />
            <TextControl
                type="datetime-local"
                label={wikiExpiryLabel(title, item.siteTimezone)}
                value={expiresAt}
                onChange={(expiresAt) => onChange({ ...draft, expiresAt })}
                disabled={busy}
                data-wp-mem-wiki-expiry-input=""
                __next40pxDefaultSize
                __nextHasNoMarginBottom
            />
            {expiresAt && (
                <Button
                    variant="link"
                    disabled={busy}
                    data-wp-mem-wiki-clear-expiry=""
                    onClick={() => onChange({ ...draft, expiresAt: '' })}
                >
                    No expiry
                </Button>
            )}
        </>
    );
}
