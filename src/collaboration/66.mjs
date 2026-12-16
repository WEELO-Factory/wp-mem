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

function canViewerAccessPage(page, viewerId) {
    if (!page || typeof page !== 'object') {
        return false;
    }
    if (Array.isArray(page.allowedUserIds)) {
        return viewerId != null && page.allowedUserIds.includes(viewerId);
    }
    return page.visibility === 'public';
}

function canViewerSeePerson(person, viewerId) {
    if (!person || typeof person !== 'object') {
        return false;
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

    const { viewerId = null, today = '', query = '', people = [], pages = [] } = input;
    const normalizedQuery = typeof query === 'string' ? query.trim().replace(/^@+/, '').toLowerCase() : '';
    const suggestions = [];

    if (Array.isArray(people)) {
        for (const person of people) {
            if (!canViewerSeePerson(person, viewerId)) {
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
