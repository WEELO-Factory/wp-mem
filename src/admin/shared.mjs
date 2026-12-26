/**
 * Shared declarative definitions loaded from includes/workspace-manifest.json (#471).
 *
 * Bundled into assets/admin/workspace.js by esbuild and imported directly under Node
 * so PHP and JS evaluate the exact same platform modifiers, route patterns, layout
 * selection rules, and workspace help topics.
 */

import manifest from '../../includes/workspace-manifest.json' with { type: 'json' };

export const WORKSPACE_MANIFEST = manifest;
export const HELP_GUIDANCE = Object.freeze({ ...manifest.help.guidance });

const routePatternCache = new Map();
const routeRegexCache = new Map();

/**
 * Return platform modifier prefixes from the shared manifest.
 *
 * @param {'mac'|'standard'|boolean} [platform='standard'] Platform name or isMac flag.
 * @returns {{ mod: string, shiftMod: string }}
 */
export function platformMods(platform = 'standard') {
    const key = platform === 'mac' || platform === true ? 'mac' : 'standard';
    const entry = manifest.platformMods[key] ?? manifest.platformMods.standard;
    return {
        mod: String(entry.mod ?? 'Ctrl+'),
        shiftMod: String(entry.shiftMod ?? 'Ctrl+Shift+'),
    };
}

/**
 * Resolve a named route regex pattern string from the shared manifest.
 *
 * @param {string} name Pattern key in routes.patterns.
 * @returns {string}
 */
export function routePattern(name) {
    if (routePatternCache.has(name)) {
        return routePatternCache.get(name);
    }
    const template = manifest.routes?.patterns?.[name];
    if (typeof template !== 'string' || !template) {
        return '';
    }
    const tokens = manifest.routes?.tokens || {};
    const resolved = template.replace(/\{([a-zA-Z0-9_]+)\}/g, (match, token) =>
        Object.hasOwn(tokens, token) ? String(tokens[token]) : match
    );
    routePatternCache.set(name, resolved);
    return resolved;
}

/**
 * Compile and cache a named RegExp from the shared route patterns.
 *
 * @param {string} name Pattern key in routes.patterns.
 * @returns {RegExp}
 */
export function routeRegex(name) {
    if (routeRegexCache.has(name)) {
        return routeRegexCache.get(name);
    }
    const compiled = new RegExp(routePattern(name));
    routeRegexCache.set(name, compiled);
    return compiled;
}

/**
 * @typedef {'table' | 'list' | 'grid' | 'board' | 'calendar'} WorkspaceLayout
 */

/**
 * Normalize a raw layout identifier against the shared layout rules, returning '' when unsupported.
 *
 * @param {unknown} layout
 * @returns {'' | WorkspaceLayout}
 */
export function normalizeLayout(layout) {
    if (typeof layout !== 'string') {
        return '';
    }
    const rules = manifest.layouts;
    const aliases = rules.aliases;
    const supported = rules.supported;
    let normalized = layout.trim().toLowerCase();
    if (Object.hasOwn(aliases, normalized)) {
        normalized = String(aliases[normalized]);
    }
    return supported.includes(normalized) ? /** @type {WorkspaceLayout} */ (normalized) : '';
}

/**
 * Resolve an effective database layout against available schema field types using shared rules.
 *
 * @param {unknown} layout Requested layout.
 * @param {unknown[]} [types=[]] List of schema field type strings.
 * @returns {WorkspaceLayout}
 */
export function resolveLayout(layout, types = []) {
    const rules = manifest.layouts;
    const fallback = /** @type {WorkspaceLayout} */ (rules.default || 'table');
    const requires = rules.requiresFieldType;
    const normalized = normalizeLayout(layout);
    if (!normalized) {
        return fallback;
    }
    if (Object.hasOwn(requires, normalized)) {
        const requiredType = String(requires[normalized]).trim().toLowerCase();
        const typeSet = new Set(
            Array.isArray(types)
                ? types.filter((item) => typeof item === 'string').map((item) => item.trim().toLowerCase())
                : []
        );
        if (!typeSet.has(requiredType)) {
            return fallback;
        }
    }
    return normalized;
}

function matchesCondition(when, flags) {
    if (when === undefined || when === null || when === '') {
        return true;
    }
    const conditions = Array.isArray(when) ? when : [when];
    for (const condition of conditions) {
        if (typeof condition !== 'string' || !condition) {
            continue;
        }
        const negated = condition[0] === '!';
        const key = negated ? condition.slice(1) : condition;
        const value = Boolean(flags[key]);
        if (negated ? value : !value) {
            return false;
        }
    }
    return true;
}

function interpolate(text, replacements) {
    return String(text).replace(/\{([a-zA-Z0-9_]+)\}/g, (match, key) =>
        Object.hasOwn(replacements, key) ? replacements[key] : match
    );
}

function resolveString(spec, flags, replacements) {
    if (typeof spec === 'string') {
        return interpolate(spec, replacements);
    }
    if (spec && typeof spec === 'object' && Array.isArray(spec.choose)) {
        for (const branch of spec.choose) {
            if (branch && typeof branch === 'object' && matchesCondition(branch.when, flags)) {
                return interpolate(branch.value ?? '', replacements);
            }
        }
    }
    return '';
}

function resolveList(entries, flags, replacements) {
    const resolved = [];
    for (const entry of entries) {
        if (!entry || typeof entry !== 'object' || !matchesCondition(entry.when, flags)) {
            continue;
        }
        if (Array.isArray(entry.choose)) {
            for (const branch of entry.choose) {
                if (branch && typeof branch === 'object' && matchesCondition(branch.when, flags)) {
                    for (const item of branch.items || []) {
                        resolved.push(interpolate(item, replacements));
                    }
                    break;
                }
            }
            continue;
        }
        for (const item of entry.items || []) {
            resolved.push(interpolate(item, replacements));
        }
    }
    return resolved;
}

/**
 * @typedef {{ id: string, title: string, summary: string, keywords: string[], steps?: string[], shortcuts?: Array<{ keys: string, label: string }> }} HelpTopic
 */

/**
 * Build role- and screen-aware workspace help topics from the shared manifest (#39, #416, #471).
 *
 * @param {{ canCreate?: boolean, canCreatePost?: boolean, canEditPages?: boolean, canSetAppearance?: boolean, hasAccessibleWiki?: boolean, modules?: string[], isMac?: boolean, platform?: 'mac'|'standard', pageContext?: { objectType?: 'page'|'post'|'record'|'database', isDatabase?: boolean, isRecord?: boolean, mode?: 'read'|'edit'|'create'|'view', canEdit?: boolean, canCreateRecord?: boolean, canDiscuss?: boolean, canShare?: boolean } | null }} [options={}]
 * @returns {HelpTopic[]}
 */
export function buildSharedHelpTopics(options = {}) {
    const canCreate = Boolean(options.canCreate);
    const canCreatePost = Boolean(options.canCreatePost);
    const canEditPages = options.canEditPages !== undefined ? Boolean(options.canEditPages) : canCreate;
    const canSetAppearance = Boolean(options.canSetAppearance);
    const hasAccessibleWiki = Boolean(options.hasAccessibleWiki);
    const modules = Array.isArray(options.modules) ? options.modules : [];
    const mods = platformMods(options.platform !== undefined ? options.platform : Boolean(options.isMac));
    const pageContext = options.pageContext && typeof options.pageContext === 'object' ? options.pageContext : null;

    const hasPageContext = Boolean(pageContext);
    const isDatabase = Boolean(pageContext && (pageContext.isDatabase || pageContext.objectType === 'database'));
    const isRecord = Boolean(pageContext && !isDatabase && (pageContext.isRecord || pageContext.objectType === 'record'));
    const objectType = !hasPageContext
        ? ''
        : isDatabase
          ? 'database'
          : isRecord
            ? 'record'
            : pageContext.objectType === 'post'
              ? 'post'
              : 'page';
    const mode = !hasPageContext
        ? ''
        : pageContext.mode === 'edit' || pageContext.mode === 'create'
          ? pageContext.mode
          : isDatabase
            ? 'view'
            : 'read';

    const canEditCurrent = hasPageContext ? Boolean(pageContext.canEdit) : canEditPages;
    const canCreateRecordCurrent = isDatabase
        ? pageContext.canCreateRecord !== undefined
            ? Boolean(pageContext.canCreateRecord)
            : canEditCurrent
        : false;
    const canDiscussCurrent = hasPageContext ? !isDatabase && Boolean(pageContext.canDiscuss) : canEditPages;
    const canShareCurrent = hasPageContext ? Boolean(pageContext.canShare) : canEditPages;

    const flags = {
        canCreate,
        canCreatePost,
        canEditPages,
        canSetAppearance,
        hasAccessibleWiki,
        hasDatabases: modules.length === 0 || modules.includes('databases'),
        hasSharing: modules.length === 0 || modules.includes('sharing'),
        hasTransfer: modules.length === 0 || modules.includes('transfer'),
        hasPageContext,
        isDatabase,
        isRecord,
        isCreateMode: mode === 'create',
        isEditMode: mode === 'edit',
        canEditCurrent,
        canCreateRecordCurrent,
        canDiscussCurrent,
        canShareCurrent,
        canWorkWithPages: canCreate || canCreatePost || canEditCurrent,
        canPublish: canCreate || canCreatePost || canEditPages,
    };

    const guidance = manifest.help.guidance;
    const replacements = {
        mod: mods.mod,
        shiftMod: mods.shiftMod,
        objectType,
        createObjectType: objectType === 'post' ? 'post' : 'page',
        sharedPageGuidance: String(guidance.sharedPage ?? ''),
        databaseAccessGuidance: String(guidance.databaseAccess ?? ''),
        noteGuidance: String(guidance.note ?? ''),
        taskGuidance: String(guidance.task ?? ''),
    };

    /** @type {HelpTopic[]} */
    const topics = [];
    for (const def of manifest.help.topics) {
        if (!def || typeof def !== 'object' || !matchesCondition(def.when, flags)) {
            continue;
        }
        /** @type {HelpTopic} */
        const topic = {
            id: String(def.id || ''),
            title: resolveString(def.title ?? '', flags, replacements),
            summary: resolveString(def.summary ?? '', flags, replacements),
            keywords: resolveList(def.keywords || [], flags, replacements),
        };
        if (Array.isArray(def.steps)) {
            topic.steps = resolveList(def.steps, flags, replacements);
        }
        if (Array.isArray(def.shortcuts)) {
            topic.shortcuts = def.shortcuts
                .filter((item) => item && typeof item === 'object' && matchesCondition(item.when, flags))
                .map((item) => ({
                    keys: interpolate(item.keys ?? '', replacements),
                    label: interpolate(item.label ?? '', replacements),
                }));
        }
        topics.push(topic);
    }

    return topics;
}
