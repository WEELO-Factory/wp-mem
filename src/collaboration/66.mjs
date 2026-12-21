const ISO_DATE_PATTERN = /^(\d{4})-(\d{2})-(\d{2})$/;

const WEEKDAY_NAMES = Object.freeze({
    sunday: 0,
    monday: 1,
    tuesday: 2,
    wednesday: 3,
    thursday: 4,
    friday: 5,
    saturday: 6,
});

const SUPPORTED_SPACED_DATE_PHRASES = Object.freeze([
    'next week',
    'last week',
    'next monday',
    'next tuesday',
    'next wednesday',
    'next thursday',
    'next friday',
    'next saturday',
    'next sunday',
]);

const RELATIVE_DATE_PHRASES = Object.freeze([
    { phrase: 'today', hint: 'Today' },
    { phrase: 'tomorrow', hint: 'Tomorrow' },
    { phrase: 'yesterday', hint: 'Yesterday' },
    { phrase: 'next week', hint: 'Next week' },
    { phrase: 'last week', hint: 'Last week' },
    { phrase: 'next monday', hint: 'Next Monday' },
    { phrase: 'next tuesday', hint: 'Next Tuesday' },
    { phrase: 'next wednesday', hint: 'Next Wednesday' },
    { phrase: 'next thursday', hint: 'Next Thursday' },
    { phrase: 'next friday', hint: 'Next Friday' },
    { phrase: 'next saturday', hint: 'Next Saturday' },
    { phrase: 'next sunday', hint: 'Next Sunday' },
]);

function parseIsoDateParts(isoDate) {
    if (typeof isoDate !== 'string') {
        return null;
    }

    const match = ISO_DATE_PATTERN.exec(isoDate.trim());
    if (!match) {
        return null;
    }

    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);

    const utc = new Date(Date.UTC(year, month - 1, day));
    if (
        Number.isNaN(utc.getTime()) ||
        utc.getUTCFullYear() !== year ||
        utc.getUTCMonth() !== month - 1 ||
        utc.getUTCDate() !== day
    ) {
        return null;
    }

    return { year, month, day, utc };
}

function formatUtcDate(date) {
    const year = String(date.getUTCFullYear()).padStart(4, '0');
    const month = String(date.getUTCMonth() + 1).padStart(2, '0');
    const day = String(date.getUTCDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

function addDaysUtc(baseDate, days) {
    const next = new Date(baseDate.getTime());
    next.setUTCDate(next.getUTCDate() + days);
    return formatUtcDate(next);
}

/**
 * Convert an unambiguous relative or explicit ISO date query into a canonical YYYY-MM-DD date.
 */
export function parseMentionDateQuery(query, today) {
    if (typeof query !== 'string') {
        return null;
    }

    const normalized = query.trim().replace(/^@+/, '').toLowerCase();
    if (normalized === '') {
        return null;
    }

    const explicit = parseIsoDateParts(normalized);
    if (explicit) {
        return formatUtcDate(explicit.utc);
    }

    const base = parseIsoDateParts(today);
    if (!base) {
        return null;
    }

    if (normalized === 'today') {
        return addDaysUtc(base.utc, 0);
    }
    if (normalized === 'tomorrow') {
        return addDaysUtc(base.utc, 1);
    }
    if (normalized === 'yesterday') {
        return addDaysUtc(base.utc, -1);
    }
    if (normalized === 'next week') {
        return addDaysUtc(base.utc, 7);
    }
    if (normalized === 'last week') {
        return addDaysUtc(base.utc, -7);
    }

    const inDaysMatch = /^in\s+(\d{1,3})\s+days?$/.exec(normalized);
    if (inDaysMatch) {
        return addDaysUtc(base.utc, Number(inDaysMatch[1]));
    }

    const nextWeekdayMatch = /^next\s+(sunday|monday|tuesday|wednesday|thursday|friday|saturday)$/.exec(normalized);
    if (nextWeekdayMatch) {
        const targetDay = WEEKDAY_NAMES[nextWeekdayMatch[1]];
        const currentDay = base.utc.getUTCDay();
        const delta = ((targetDay - currentDay + 7) % 7) || 7;
        return addDaysUtc(base.utc, delta);
    }

    return null;
}

/**
 * Determine whether a spaced query matches a supported multiword relative date
 * phrase or an in-progress typed prefix of one.
 */
export function isSupportedSpacedDateQuery(query) {
    const lower = String(query || '').toLowerCase();
    if (!lower.includes(' ') || /[\r\n]/.test(lower) || /\s{2,}/.test(lower)) {
        return false;
    }
    if (SUPPORTED_SPACED_DATE_PHRASES.some((phrase) => phrase.startsWith(lower))) {
        return true;
    }
    return /^in (?:(\d{1,3})(?: (d(?:a(?:y(?:s)?)?)?)?)?)?$/.test(lower);
}

/**
 * Extract an active inline `@query` mention trigger preceding the caret,
 * keeping supported spaced relative date queries open while closing on prose spaces.
 */
export function extractInlineMentionTrigger(beforeCaret) {
    const text = String(beforeCaret || '');
    const single = /(?:^|[\s(\[])@([^\s@]{1,40})$/.exec(text);
    if (single) {
        const query = single[1];
        return { query, start: text.length - (query.length + 1), end: text.length };
    }
    const spaced = /(?:^|[\s(\[])@([a-zA-Z0-9 ]{2,24})$/.exec(text);
    if (spaced && isSupportedSpacedDateQuery(spaced[1])) {
        const query = spaced[1];
        return { query, start: text.length - (query.length + 1), end: text.length };
    }
    return null;
}

/**
 * Suggest canonical ISO calendar dates for an exact or partial relative date query.
 */
export function suggestMentionDates(query, today) {
    if (query && typeof query === 'object' && !Array.isArray(query)) {
        today = query.today;
        query = query.query;
    }
    const raw = typeof query === 'string' ? query.replace(/^@+/, '').toLowerCase() : '';
    const trimmed = raw.trim();
    if (trimmed === '') {
        return [];
    }

    const suggestions = [];
    const seen = new Set();
    const pushDate = (iso, hint) => {
        const key = `${iso}:${hint}`;
        if (!iso || seen.has(key)) {
            return;
        }
        seen.add(key);
        suggestions.push({ kind: 'date', id: iso, label: iso, value: iso, hint });
    };

    const exact = parseMentionDateQuery(trimmed, today);
    if (exact !== null) {
        const match = RELATIVE_DATE_PHRASES.find((item) => item.phrase === trimmed);
        pushDate(exact, match ? match.hint : 'Date');
    }

    if (raw.length >= 2) {
        for (const item of RELATIVE_DATE_PHRASES) {
            if (item.phrase.startsWith(raw) && item.phrase !== trimmed) {
                const iso = parseMentionDateQuery(item.phrase, today);
                if (iso !== null) {
                    pushDate(iso, item.hint);
                }
            }
        }
    }

    return suggestions;
}

function canViewerAccessPage(page, viewerId) {
    if (!page || typeof page !== 'object') {
        return false;
    }
    if (Array.isArray(page.grantedUserIds) && viewerId != null && page.grantedUserIds.includes(viewerId)) {
        return true;
    }
    if (Array.isArray(page.allowedUserIds)) {
        return viewerId != null && page.allowedUserIds.includes(viewerId);
    }
    return page.visibility === 'public';
}

function canViewerSeePerson(person, viewerId, scope = 'body') {
    if (!person || typeof person !== 'object') {
        return false;
    }
    if (scope === 'note') {
        if (typeof person.canEdit === 'boolean') {
            return person.canEdit;
        }
        if (typeof person.role === 'string') {
            const role = person.role.trim().toLowerCase();
            return role === 'editor' || role === 'administrator' || role === 'admin';
        }
    }
    if (scope === 'comment' || scope === 'body') {
        if (typeof person.canRead === 'boolean' && !person.canRead) {
            return false;
        }
    }
    if (Array.isArray(person.allowedUserIds)) {
        return viewerId != null && person.allowedUserIds.includes(viewerId);
    }
    return true;
}

/**
 * Suggest people, accessible pages, and canonical calendar dates for an inline mention query.
 */
export function suggestInlineMentions(input) {
    if (!input || typeof input !== 'object') {
        return [];
    }

    const { viewerId = null, today = '', query = '', scope = 'body', people = [], pages = [] } = input;
    const normalizedQuery = typeof query === 'string' ? query.trim().replace(/^@+/, '').toLowerCase() : '';
    const suggestions = [];

    if (Array.isArray(people)) {
        for (const person of people) {
            if (!canViewerSeePerson(person, viewerId, scope)) {
                continue;
            }
            const name = typeof person.name === 'string' ? person.name : '';
            const handle = typeof person.handle === 'string' ? person.handle : '';
            if (name === '' && handle === '') {
                continue;
            }
            if (
                normalizedQuery === '' ||
                name.toLowerCase().includes(normalizedQuery) ||
                handle.toLowerCase().includes(normalizedQuery)
            ) {
                suggestions.push({
                    kind: 'person',
                    id: person.id,
                    label: name || handle,
                    value: `@${handle}`,
                });
            }
        }
    }

    if (Array.isArray(pages)) {
        for (const page of pages) {
            if (!canViewerAccessPage(page, viewerId)) {
                continue;
            }
            const title = typeof page.title === 'string' ? page.title : '';
            const slug = typeof page.slug === 'string' ? page.slug : '';
            if (
                normalizedQuery === '' ||
                title.toLowerCase().includes(normalizedQuery) ||
                slug.toLowerCase().includes(normalizedQuery)
            ) {
                suggestions.push({
                    kind: 'page',
                    id: page.id,
                    label: title,
                    value: `/pages/${slug}`,
                });
            }
        }
    }

    const resolvedDate = parseMentionDateQuery(normalizedQuery, today);
    if (resolvedDate !== null) {
        suggestions.push({
            kind: 'date',
            id: resolvedDate,
            label: resolvedDate,
            value: resolvedDate,
        });
    }

    return suggestions;
}

/**
 * Resolve stored inline mentions for a specific viewer, masking inaccessible page titles and links.
 */
export function resolveInlineMentions(input) {
    if (!input || typeof input !== 'object') {
        return [];
    }

    const { viewerId = null, mentions = [], people = [], pages = [] } = input;
    if (!Array.isArray(mentions)) {
        return [];
    }

    const peopleById = new Map();
    if (Array.isArray(people)) {
        for (const person of people) {
            if (person && person.id != null) {
                peopleById.set(person.id, person);
            }
        }
    }

    const pagesById = new Map();
    if (Array.isArray(pages)) {
        for (const page of pages) {
            if (page && page.id != null) {
                pagesById.set(page.id, page);
            }
        }
    }

    const resolved = [];
    for (const mention of mentions) {
        if (!mention || typeof mention !== 'object') {
            continue;
        }

        if (mention.kind === 'person') {
            const person = peopleById.get(mention.id);
            if (person && canViewerSeePerson(person, viewerId)) {
                resolved.push({
                    kind: 'person',
                    id: person.id,
                    accessible: true,
                    label: person.name,
                    href: `/users/${person.handle}`,
                });
            } else {
                resolved.push({
                    kind: 'person',
                    id: mention.id ?? null,
                    accessible: false,
                    label: 'Unknown person',
                    href: null,
                });
            }
            continue;
        }

        if (mention.kind === 'page') {
            const page = pagesById.get(mention.id);
            if (page && canViewerAccessPage(page, viewerId)) {
                resolved.push({
                    kind: 'page',
                    id: page.id,
                    accessible: true,
                    label: page.title,
                    href: `/pages/${page.slug}`,
                });
            } else {
                resolved.push({
                    kind: 'page',
                    id: mention.id ?? null,
                    accessible: false,
                    label: 'Restricted page',
                    href: null,
                });
            }
            continue;
        }

        if (mention.kind === 'date') {
            const rawDate = mention.isoDate ?? mention.id;
            const parsed = parseIsoDateParts(rawDate);
            if (parsed) {
                const iso = formatUtcDate(parsed.utc);
                resolved.push({
                    kind: 'date',
                    id: iso,
                    accessible: true,
                    label: iso,
                    href: null,
                });
            } else {
                resolved.push({
                    kind: 'date',
                    id: rawDate != null ? String(rawDate) : null,
                    accessible: false,
                    label: 'Invalid date',
                    href: null,
                });
            }
        }
    }

    return resolved;
}

/**
 * Determine which newly mentioned users in a saved page body should receive
 * notifications while enforcing read eligibility, self-exclusion, and
 * duplicate-save suppression.
 */
export function planBodyMentionNotifications(input) {
    if (!input || typeof input !== 'object') {
        return { notifyUserIds: [], nextNotifiedIds: [] };
    }

    const actorId = Number(input.actorId || 0);
    const current = Array.from(
        new Set(
            (Array.isArray(input.currentMentionIds) ? input.currentMentionIds : [])
                .map((id) => Number(id))
                .filter((id) => Number.isInteger(id) && id > 0)
        )
    );
    const previous = Array.from(
        new Set(
            (Array.isArray(input.previouslyNotifiedIds) ? input.previouslyNotifiedIds : [])
                .map((id) => Number(id))
                .filter((id) => Number.isInteger(id) && id > 0)
        )
    );
    const eligible = new Set(
        (Array.isArray(input.eligibleReaderIds) ? input.eligibleReaderIds : [])
            .map((id) => Number(id))
            .filter((id) => Number.isInteger(id) && id > 0)
    );

    const currentSet = new Set(current);
    const retained = previous.filter((id) => currentSet.has(id));
    const retainedSet = new Set(retained);

    const notifyUserIds = current.filter((id) => id !== actorId && !retainedSet.has(id) && eligible.has(id));
    const nextNotifiedIds = Array.from(new Set([...retained, ...notifyUserIds]));

    return {
        notifyUserIds,
        nextNotifiedIds,
    };
}
