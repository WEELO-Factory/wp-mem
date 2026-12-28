(function () {
    'use strict';

    var CALLOUT_TONES = {
        info: { label: 'Info', defaultIcon: 'info' },
        warning: { label: 'Warning', defaultIcon: 'alert' },
        success: { label: 'Success', defaultIcon: 'check' },
        danger: { label: 'Danger', defaultIcon: 'alert' },
        neutral: { label: 'Neutral', defaultIcon: 'note' },
    };

    var CALLOUT_ICONS = [
        { label: 'Info', value: 'info' },
        { label: 'Alert', value: 'alert' },
        { label: 'Check', value: 'check' },
        { label: 'Note', value: 'note' },
    ];

    var MAX_CHECKLIST_DEPTH = 5;
    var SELECTION_MARKER = '\u0086';

    var ALLOWED_INLINE_TAGS = {
        A: true,
        B: true,
        BR: true,
        CITE: true,
        CODE: true,
        DEL: true,
        EM: true,
        I: true,
        MARK: true,
        S: true,
        SPAN: true,
        STRONG: true,
        U: true,
    };

    var REMOVED_UNSAFE_TAGS = {
        APPLET: true,
        AREA: true,
        AUDIO: true,
        BASE: true,
        BUTTON: true,
        CANVAS: true,
        EMBED: true,
        FIELDSET: true,
        FORM: true,
        FRAME: true,
        FRAMESET: true,
        HEAD: true,
        IFRAME: true,
        IMG: true,
        INPUT: true,
        LABEL: true,
        LEGEND: true,
        LINK: true,
        MAP: true,
        MATH: true,
        META: true,
        NOSCRIPT: true,
        OBJECT: true,
        OPTGROUP: true,
        OPTION: true,
        PICTURE: true,
        SCRIPT: true,
        SELECT: true,
        SOURCE: true,
        STYLE: true,
        SVG: true,
        TEMPLATE: true,
        TEXTAREA: true,
        TITLE: true,
        TRACK: true,
        VIDEO: true,
    };

    var ALLOWED_LINK_TARGETS = {
        _blank: true,
        _self: true,
        _parent: true,
        _top: true,
    };

    var SAFE_COLOR_KEYWORDS = (function () {
        var names = (
            'transparent currentcolor aliceblue antiquewhite aqua aquamarine azure beige bisque black blanchedalmond ' +
            'blue blueviolet brown burlywood cadetblue chartreuse chocolate coral cornflowerblue cornsilk crimson cyan ' +
            'darkblue darkcyan darkgoldenrod darkgray darkgreen darkgrey darkkhaki darkmagenta darkolivegreen darkorange ' +
            'darkorchid darkred darksalmon darkseagreen darkslateblue darkslategray darkslategrey darkturquoise darkviolet ' +
            'deeppink deepskyblue dimgray dimgrey dodgerblue firebrick floralwhite forestgreen fuchsia gainsboro ghostwhite ' +
            'gold goldenrod gray green greenyellow grey honeydew hotpink indianred indigo ivory khaki lavender lavenderblush ' +
            'lawngreen lemonchiffon lightblue lightcoral lightcyan lightgoldenrodyellow lightgray lightgreen lightgrey ' +
            'lightpink lightsalmon lightseagreen lightskyblue lightslategray lightslategrey lightsteelblue lightyellow lime ' +
            'limegreen linen magenta maroon mediumaquamarine mediumblue mediumorchid mediumpurple mediumseagreen ' +
            'mediumslateblue mediumspringgreen mediumturquoise mediumvioletred midnightblue mintcream mistyrose moccasin ' +
            'navajowhite navy oldlace olive olivedrab orange orangered orchid palegoldenrod palegreen paleturquoise ' +
            'palevioletred papayawhip peachpuff peru pink plum powderblue purple rebeccapurple red rosybrown royalblue ' +
            'saddlebrown salmon sandybrown seagreen seashell sienna silver skyblue slateblue slategray slategrey snow ' +
            'springgreen steelblue tan teal thistle tomato turquoise violet wheat white whitesmoke yellow yellowgreen'
        ).split(' ');
        var map = {};
        for (var i = 0; i < names.length; i += 1) {
            map[names[i]] = true;
        }
        return map;
    })();

    function createInertHtmlDocument() {
        if (
            typeof document !== 'undefined' &&
            document &&
            document.implementation &&
            typeof document.implementation.createHTMLDocument === 'function'
        ) {
            return document.implementation.createHTMLDocument('');
        }
        return null;
    }

    function runWpSafeHtml(html) {
        var value = String(html || '');
        if (
            typeof window !== 'undefined' &&
            window &&
            window.wp &&
            window.wp.dom &&
            typeof window.wp.dom.safeHTML === 'function'
        ) {
            return window.wp.dom.safeHTML(value);
        }
        return value;
    }

    function parseInertHtml(html) {
        var doc = createInertHtmlDocument();
        if (!doc || !doc.body) {
            return null;
        }
        doc.body.innerHTML = String(html || '');
        return doc;
    }

    function isValidRgbChannel(token) {
        if (/^(?:\d+(?:\.\d+)?|\.\d+)%$/.test(token)) {
            var pct = parseFloat(token.slice(0, -1));
            return pct >= 0 && pct <= 100;
        }
        if (/^(?:\d+(?:\.\d+)?|\.\d+)$/.test(token)) {
            var num = parseFloat(token);
            return num >= 0 && num <= 255;
        }
        return false;
    }

    function isValidAlphaChannel(token) {
        if (/^(?:\d+(?:\.\d+)?|\.\d+)%$/.test(token)) {
            var pct = parseFloat(token.slice(0, -1));
            return pct >= 0 && pct <= 100;
        }
        if (/^(?:\d+(?:\.\d+)?|\.\d+)$/.test(token)) {
            var num = parseFloat(token);
            return num >= 0 && num <= 1;
        }
        return false;
    }

    function isSafeColorValue(rawValue) {
        var value = String(rawValue || '').trim();
        if (!value || value.length > 80) {
            return false;
        }
        if (/[\u0000-\u001F\u007F;\\!{}'"<>]|\/\*|\*\//.test(value)) {
            return false;
        }
        if (/^#(?:[0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/i.test(value)) {
            return true;
        }
        if (/^var\(\s*--wp--preset--color--[a-z0-9-]+\s*\)$/i.test(value)) {
            return true;
        }
        var rgbMatch = value.match(/^rgba?\(\s*([^()]+?)\s*\)$/i);
        if (rgbMatch) {
            var rgbInner = rgbMatch[1].trim();
            if (rgbInner.indexOf(',') !== -1) {
                var rgbParts = rgbInner.split(',').map(function (p) {
                    return p.trim();
                });
                if (rgbParts.length !== 3 && rgbParts.length !== 4) {
                    return false;
                }
                if (
                    !isValidRgbChannel(rgbParts[0]) ||
                    !isValidRgbChannel(rgbParts[1]) ||
                    !isValidRgbChannel(rgbParts[2])
                ) {
                    return false;
                }
                return rgbParts.length === 3 || isValidAlphaChannel(rgbParts[3]);
            }
            var rgbSpace = rgbInner.match(/^([^\s/]+)\s+([^\s/]+)\s+([^\s/]+)(?:\s*\/\s*([^\s/]+))?$/);
            if (!rgbSpace) {
                return false;
            }
            if (
                !isValidRgbChannel(rgbSpace[1]) ||
                !isValidRgbChannel(rgbSpace[2]) ||
                !isValidRgbChannel(rgbSpace[3])
            ) {
                return false;
            }
            return !rgbSpace[4] || isValidAlphaChannel(rgbSpace[4]);
        }
        var hslMatch = value.match(/^hsla?\(\s*([^()]+?)\s*\)$/i);
        if (hslMatch) {
            var hslInner = hslMatch[1].trim();
            var h = '';
            var s = '';
            var l = '';
            var a = '';
            if (hslInner.indexOf(',') !== -1) {
                var hslParts = hslInner.split(',').map(function (p) {
                    return p.trim();
                });
                if (hslParts.length !== 3 && hslParts.length !== 4) {
                    return false;
                }
                h = hslParts[0];
                s = hslParts[1];
                l = hslParts[2];
                a = hslParts.length === 4 ? hslParts[3] : '';
            } else {
                var hslSpace = hslInner.match(/^([^\s/]+)\s+([^\s/]+)\s+([^\s/]+)(?:\s*\/\s*([^\s/]+))?$/);
                if (!hslSpace) {
                    return false;
                }
                h = hslSpace[1];
                s = hslSpace[2];
                l = hslSpace[3];
                a = hslSpace[4] || '';
            }
            if (!/^(?:\d+(?:\.\d+)?|\.\d+)(?:deg)?$/i.test(h)) {
                return false;
            }
            var hue = parseFloat(h.replace(/deg$/i, ''));
            if (hue < 0 || hue > 360) {
                return false;
            }
            var pcts = [s, l];
            for (var i = 0; i < pcts.length; i += 1) {
                if (!/^(?:\d+(?:\.\d+)?|\.\d+)%$/.test(pcts[i])) {
                    return false;
                }
                var num = parseFloat(pcts[i].slice(0, -1));
                if (num < 0 || num > 100) {
                    return false;
                }
            }
            return !a || isValidAlphaChannel(a);
        }
        var lower = value.toLowerCase();
        return /^[a-z]+$/.test(lower) && Boolean(SAFE_COLOR_KEYWORDS[lower]);
    }

    function sanitizeSafeColorStyle(rawStyle) {
        var input = String(rawStyle || '').trim();
        if (!input) {
            return '';
        }
        var kept = {};
        var order = [];
        var parts = input.split(';');
        for (var i = 0; i < parts.length; i += 1) {
            var decl = parts[i].trim();
            if (!decl) {
                continue;
            }
            var colon = decl.indexOf(':');
            if (colon === -1) {
                continue;
            }
            var prop = decl.slice(0, colon).trim().toLowerCase();
            var val = decl.slice(colon + 1).trim();
            if (prop !== 'color' && prop !== 'background-color') {
                continue;
            }
            if (!isSafeColorValue(val)) {
                continue;
            }
            if (!Object.prototype.hasOwnProperty.call(kept, prop)) {
                order.push(prop);
            }
            kept[prop] = prop + ':' + val;
        }
        var result = [];
        for (var j = 0; j < order.length; j += 1) {
            result.push(kept[order[j]]);
        }
        return result.join(';');
    }

    function sanitizeClassList(rawClass) {
        var tokens = String(rawClass || '')
            .trim()
            .split(/\s+/);
        var kept = [];
        for (var i = 0; i < tokens.length; i += 1) {
            if (/^[a-zA-Z_-][a-zA-Z0-9_-]*$/.test(tokens[i])) {
                kept.push(tokens[i]);
            }
        }
        return kept.join(' ');
    }

    function isSafeLinkUrl(rawValue) {
        var value = String(rawValue || '').trim();
        if (!value) {
            return false;
        }
        if (/[\u0000-\u001F\u007F]/.test(value)) {
            return false;
        }
        if (
            value.indexOf('//') === 0 ||
            value.indexOf('/\\') === 0 ||
            value.charAt(0) === '\\'
        ) {
            return false;
        }
        if (
            value.charAt(0) === '#' ||
            value.charAt(0) === '?' ||
            value.charAt(0) === '/' ||
            value.indexOf('./') === 0 ||
            value.indexOf('../') === 0
        ) {
            return true;
        }
        var normalized = value.replace(/[\u0000-\u0020]+/g, '').toLowerCase();
        var colon = normalized.indexOf(':');
        var firstSep = normalized.search(/[/?#]/);
        if (colon === -1 || (firstSep !== -1 && colon > firstSep)) {
            return true;
        }
        return (
            normalized.indexOf('http:') === 0 ||
            normalized.indexOf('https:') === 0 ||
            normalized.indexOf('mailto:') === 0 ||
            normalized.indexOf('tel:') === 0
        );
    }

    function unwrapInertElement(node) {
        var parent = node.parentNode;
        if (!parent) {
            return;
        }
        while (node.firstChild) {
            parent.insertBefore(node.firstChild, node);
        }
        parent.removeChild(node);
    }

    function sanitizeInertNodeChildren(root) {
        var children = Array.prototype.slice.call(root.childNodes || []);
        for (var i = 0; i < children.length; i += 1) {
            var node = children[i];
            if (node.nodeType === 3) {
                continue;
            }
            if (node.nodeType !== 1) {
                if (node.parentNode) {
                    node.parentNode.removeChild(node);
                }
                continue;
            }
            var tag = String(node.tagName || '').toUpperCase();
            if (REMOVED_UNSAFE_TAGS[tag]) {
                if (node.parentNode) {
                    node.parentNode.removeChild(node);
                }
                continue;
            }
            if (!ALLOWED_INLINE_TAGS[tag]) {
                sanitizeInertNodeChildren(node);
                unwrapInertElement(node);
                continue;
            }
            sanitizeInertNodeChildren(node);
            var attrs = Array.prototype.slice.call(node.attributes || []);
            var hasValidHref = false;
            var linkTarget = '';
            var hasRel = false;
            for (var j = 0; j < attrs.length; j += 1) {
                var attrName = String(attrs[j].name || '').toLowerCase();
                var attrVal = String(attrs[j].value || '');
                if (tag === 'A') {
                    if (attrName === 'href') {
                        if (isSafeLinkUrl(attrVal)) {
                            hasValidHref = true;
                            node.setAttribute('href', attrVal.trim());
                        } else {
                            node.removeAttribute(attrs[j].name);
                        }
                        continue;
                    }
                    if (attrName === 'title' || attrName === 'rel') {
                        if (attrName === 'rel' && attrVal.trim()) {
                            hasRel = true;
                        }
                        continue;
                    }
                    if (attrName === 'target' && ALLOWED_LINK_TARGETS[attrVal.trim()]) {
                        linkTarget = attrVal.trim();
                        node.setAttribute('target', linkTarget);
                        continue;
                    }
                    if (attrName === 'data-type' && /^[a-zA-Z0-9_-]{1,64}$/.test(attrVal.trim())) {
                        continue;
                    }
                    if (attrName === 'data-id' && (/^\d+$/.test(attrVal.trim()) || isSafeLinkUrl(attrVal))) {
                        continue;
                    }
                    if (attrName === 'class') {
                        var safeLinkClass = sanitizeClassList(attrVal);
                        if (safeLinkClass) {
                            node.setAttribute('class', safeLinkClass);
                        } else {
                            node.removeAttribute(attrs[j].name);
                        }
                        continue;
                    }
                } else if (tag === 'MARK' || tag === 'SPAN') {
                    if (attrName === 'style') {
                        var safeCss = sanitizeSafeColorStyle(attrVal);
                        if (safeCss) {
                            node.setAttribute('style', safeCss);
                        } else {
                            node.removeAttribute(attrs[j].name);
                        }
                        continue;
                    }
                    if (attrName === 'class') {
                        var safeClass = sanitizeClassList(attrVal);
                        if (safeClass) {
                            node.setAttribute('class', safeClass);
                        } else {
                            node.removeAttribute(attrs[j].name);
                        }
                        continue;
                    }
                    if (tag === 'MARK' && attrName === 'data-color' && isSafeColorValue(attrVal)) {
                        continue;
                    }
                }
                node.removeAttribute(attrs[j].name);
            }
            if (tag === 'A') {
                if (!hasValidHref) {
                    unwrapInertElement(node);
                } else if (linkTarget === '_blank' && !hasRel) {
                    node.setAttribute('rel', 'noopener noreferrer');
                }
            }
        }
    }

    function sanitizeChecklistInlineHtml(html) {
        var raw = String(html || '');
        if (!raw || raw.indexOf('<') === -1) {
            return raw;
        }
        var safeInput = runWpSafeHtml(raw);
        var doc = parseInertHtml(safeInput);
        if (!doc || !doc.body) {
            return raw.replace(/<[^>]*>/g, '');
        }
        sanitizeInertNodeChildren(doc.body);
        return doc.body.innerHTML;
    }

    function stripSelectionMarker(html) {
        return String(html || '').split(SELECTION_MARKER).join('');
    }

    function nextStableItemId(items) {
        var existing = {};
        var maxNum = 0;
        for (var i = 0; i < items.length; i += 1) {
            var id = items[i] && items[i].id ? String(items[i].id) : '';
            existing[id] = true;
            var match = id.match(/^t(\d+)$/);
            if (match) {
                var num = parseInt(match[1], 10);
                if (num > maxNum) {
                    maxNum = num;
                }
            }
        }
        var candidate = 't' + (maxNum + 1);
        while (existing[candidate]) {
            maxNum += 1;
            candidate = 't' + (maxNum + 1);
        }
        return candidate;
    }

    function richTextToHtml(value) {
        if (typeof value === 'string') {
            return value;
        }
        if (value && typeof value.toHTMLString === 'function') {
            return value.toHTMLString();
        }
        if (
            value &&
            typeof value === 'object' &&
            typeof value.text === 'string' &&
            window.wp &&
            window.wp.richText &&
            typeof window.wp.richText.toHTMLString === 'function'
        ) {
            return window.wp.richText.toHTMLString({ value: value });
        }
        if (value && typeof value.toString === 'function' && value.toString !== Object.prototype.toString) {
            return value.toString();
        }
        return '';
    }

    function makeChecklistItem(id, text, checked, depth, listOrdered) {
        var entry = {
            id: id,
            text: sanitizeChecklistInlineHtml(text),
            checked: Boolean(checked),
        };
        if (depth > 0) {
            entry.depth = depth;
            if (listOrdered) {
                entry.listOrdered = true;
            }
        }
        return entry;
    }

    function collectListBlockItems(blocks, entries, depth, parentOrdered) {
        if (!Array.isArray(blocks)) {
            return;
        }
        var level = typeof depth === 'number' && depth > 0 ? Math.min(MAX_CHECKLIST_DEPTH, depth) : 0;
        for (var i = 0; i < blocks.length; i += 1) {
            var block = blocks[i];
            if (!block) {
                continue;
            }
            if (block.name === 'core/list-item') {
                entries.push(
                    makeChecklistItem(
                        't' + (entries.length + 1),
                        richTextToHtml(block.attributes ? block.attributes.content : ''),
                        false,
                        level,
                        Boolean(parentOrdered),
                    ),
                );
                if (Array.isArray(block.innerBlocks) && block.innerBlocks.length > 0) {
                    collectListBlockItems(block.innerBlocks, entries, level + 1, Boolean(parentOrdered));
                }
            } else if (block.name === 'core/list') {
                var childOrdered = Boolean(block.attributes && block.attributes.ordered);
                if (Array.isArray(block.innerBlocks) && block.innerBlocks.length > 0) {
                    collectListBlockItems(block.innerBlocks, entries, level, childOrdered);
                } else if (block.attributes && block.attributes.values) {
                    collectListHtmlItems(
                        richTextToHtml(block.attributes.values),
                        entries,
                        level,
                        childOrdered,
                    );
                }
            } else if (block.attributes && block.attributes.content !== undefined) {
                entries.push(
                    makeChecklistItem(
                        't' + (entries.length + 1),
                        richTextToHtml(block.attributes.content),
                        false,
                        level,
                        Boolean(parentOrdered),
                    ),
                );
                if (Array.isArray(block.innerBlocks) && block.innerBlocks.length > 0) {
                    collectListBlockItems(block.innerBlocks, entries, level + 1, Boolean(parentOrdered));
                }
            }
        }
    }

    function collectListElementItems(listEl, entries, depth, ordered) {
        var level = Math.min(MAX_CHECKLIST_DEPTH, Math.max(0, depth || 0));
        var children = listEl.children || [];
        for (var i = 0; i < children.length; i += 1) {
            var child = children[i];
            if (!child || child.tagName !== 'LI') {
                continue;
            }
            var clone = child.cloneNode(true);
            var nestedLists = [];
            var subNodes = Array.from(clone.children || []);
            for (var j = 0; j < subNodes.length; j += 1) {
                if (subNodes[j].tagName === 'UL' || subNodes[j].tagName === 'OL') {
                    nestedLists.push(subNodes[j]);
                    subNodes[j].remove();
                }
            }
            entries.push(
                makeChecklistItem(
                    't' + (entries.length + 1),
                    clone.innerHTML.trim(),
                    false,
                    level,
                    Boolean(ordered),
                ),
            );
            for (var k = 0; k < nestedLists.length; k += 1) {
                collectListElementItems(
                    nestedLists[k],
                    entries,
                    level + 1,
                    nestedLists[k].tagName === 'OL',
                );
            }
        }
    }

    function collectListHtmlItems(listValuesHtml, entries, depth, ordered) {
        var raw = String(listValuesHtml || '');
        if (!raw) {
            return;
        }
        var doc = createInertHtmlDocument();
        if (!doc) {
            return;
        }
        var container = doc.createElement(ordered ? 'ol' : 'ul');
        container.innerHTML = runWpSafeHtml(raw);
        collectListElementItems(container, entries, depth || 0, Boolean(ordered));
    }

    function extractLegacyParagraphHtmls(html) {
        var raw = richTextToHtml(html).trim();
        if (!raw) {
            return [];
        }
        var doc = parseInertHtml(runWpSafeHtml(raw));
        if (!doc || !doc.body) {
            var fallback = sanitizeChecklistInlineHtml(raw).trim();
            return fallback ? [fallback] : [];
        }
        var paragraphs = doc.body.querySelectorAll('p');
        if (paragraphs.length > 0) {
            var parts = [];
            for (var i = 0; i < paragraphs.length; i += 1) {
                var part = sanitizeChecklistInlineHtml(paragraphs[i].innerHTML).trim();
                if (part) {
                    parts.push(part);
                }
            }
            return parts;
        }
        var cleaned = sanitizeChecklistInlineHtml(raw).trim();
        return cleaned ? [cleaned] : [];
    }

    function normalizeChecklistItems(rawItems) {
        if (!Array.isArray(rawItems) || rawItems.length === 0) {
            return [{ id: 't1', text: '', checked: false }];
        }
        var normalized = [];
        var prevDepth = 0;
        for (var i = 0; i < rawItems.length; i += 1) {
            var item = rawItems[i] || {};
            var id = item.id ? String(item.id) : nextStableItemId(normalized);
            var rawDepth = typeof item.depth === 'number' && isFinite(item.depth) ? Math.floor(item.depth) : 0;
            var depth = Math.max(0, Math.min(MAX_CHECKLIST_DEPTH, rawDepth));
            if (normalized.length === 0) {
                depth = 0;
            } else if (depth > prevDepth + 1) {
                depth = prevDepth + 1;
            }
            prevDepth = depth;
            normalized.push(
                makeChecklistItem(
                    id,
                    richTextToHtml(item.text),
                    Boolean(item.checked),
                    depth,
                    Boolean(item.listOrdered),
                ),
            );
        }
        return normalized;
    }

    function buildChecklistTree(items) {
        var roots = [];
        var stack = [];
        for (var i = 0; i < items.length; i += 1) {
            var item = items[i];
            var depth = item.depth || 0;
            var node = { item: item, index: i, depth: depth, children: [] };
            while (stack.length > depth) {
                stack.pop();
            }
            if (stack.length === 0) {
                roots.push(node);
            } else {
                stack[stack.length - 1].children.push(node);
            }
            stack.push(node);
        }
        return roots;
    }

    function buildListBlocksFromChecklist(items, rootOrdered, createBlock) {
        var tree = buildChecklistTree(items);
        function buildNodes(nodes) {
            return nodes.map(function (node) {
                var innerBlocks = [];
                if (node.children.length > 0) {
                    var childOrdered = Boolean(node.children[0].item.listOrdered);
                    innerBlocks.push(
                        createBlock(
                            'core/list',
                            { ordered: childOrdered },
                            buildNodes(node.children),
                        ),
                    );
                }
                return createBlock('core/list-item', { content: node.item.text }, innerBlocks);
            });
        }
        return createBlock('core/list', { ordered: Boolean(rootOrdered) }, buildNodes(tree));
    }

    function extractPlainText(html) {
        var sanitized = sanitizeChecklistInlineHtml(html);
        if (!sanitized) {
            return '';
        }
        if (sanitized.indexOf('<') === -1 && sanitized.indexOf('&') === -1) {
            return sanitized.trim();
        }
        var doc = parseInertHtml(sanitized);
        if (!doc || !doc.body) {
            return sanitized.replace(/<[^>]*>/g, '').trim();
        }
        return (doc.body.textContent || '').trim();
    }

    function focusEditableAt(editable, position) {
        if (!editable || typeof editable.focus !== 'function') {
            return;
        }
        editable.focus();
        var doc = editable.ownerDocument;
        var win = doc && doc.defaultView;
        if (!doc || !win || typeof win.getSelection !== 'function' || typeof doc.createRange !== 'function') {
            return;
        }
        try {
            var range = doc.createRange();
            range.selectNodeContents(editable);
            range.collapse(position !== 'end');
            var selection = win.getSelection();
            if (selection) {
                selection.removeAllRanges();
                selection.addRange(range);
            }
        } catch (_err) {
            // Leave browser default caret position if selection cannot be updated.
        }
    }

    function splitRichTextAtSelection(editableEl, fallbackHtml) {
        var rt = window.wp && window.wp.richText;
        var doc = editableEl && editableEl.ownerDocument;
        var win = doc && doc.defaultView;
        if (
            !rt ||
            typeof rt.create !== 'function' ||
            typeof rt.split !== 'function' ||
            typeof rt.toHTMLString !== 'function' ||
            !win ||
            typeof win.getSelection !== 'function'
        ) {
            return { before: fallbackHtml, after: '' };
        }
        var selection = win.getSelection();
        if (!selection || !selection.rangeCount) {
            return { before: fallbackHtml, after: '' };
        }
        var range = selection.getRangeAt(0);
        if (!editableEl.contains(range.startContainer) || !editableEl.contains(range.endContainer)) {
            return { before: fallbackHtml, after: '' };
        }
        try {
            var value = rt.create({
                element: editableEl,
                range: range,
                __unstableIsEditableTree: true,
            });
            if (!value || value.start === undefined || value.end === undefined) {
                return { before: fallbackHtml, after: '' };
            }
            var pieces = rt.split(value);
            if (!Array.isArray(pieces) || pieces.length < 2) {
                return { before: fallbackHtml, after: '' };
            }
            return {
                before: rt.toHTMLString({ value: pieces[0] }),
                after: rt.toHTMLString({ value: pieces[1] }),
            };
        } catch (_err) {
            return { before: fallbackHtml, after: '' };
        }
    }

    function registerEditorBlocks() {
        var wp = window.wp;
        if (!wp || !wp.blocks || !wp.element || !wp.blockEditor || !wp.components || !wp.i18n) {
            return;
        }

        var registerBlockType = wp.blocks.registerBlockType;
        var createBlock = wp.blocks.createBlock;
        var cloneBlock = wp.blocks.cloneBlock;
        var getDefaultBlockName = wp.blocks.getDefaultBlockName;
        var el = wp.element.createElement;
        var Fragment = wp.element.Fragment;
        var useEffect = wp.element.useEffect;
        var useLayoutEffect = wp.element.useLayoutEffect || useEffect;
        var useRef = wp.element.useRef;
        var useBlockProps = wp.blockEditor.useBlockProps;
        var useInnerBlocksProps = wp.blockEditor.useInnerBlocksProps;
        var InnerBlocks = wp.blockEditor.InnerBlocks;
        var RichText = wp.blockEditor.RichText;
        var InspectorControls = wp.blockEditor.InspectorControls;
        var BlockControls = wp.blockEditor.BlockControls;
        var PanelBody = wp.components.PanelBody;
        var SelectControl = wp.components.SelectControl;
        var Button = wp.components.Button;
        var Fill = wp.components.Fill;
        var ToolbarGroup = wp.components.ToolbarGroup;
        var ToolbarDropdownMenu = wp.components.ToolbarDropdownMenu;
        var __ = wp.i18n.__;
        var sprintf = wp.i18n.sprintf;

        function cloneBlockList(blocks) {
            if (!Array.isArray(blocks) || blocks.length === 0) {
                return [];
            }
            return blocks.map(function (b) {
                return typeof cloneBlock === 'function'
                    ? cloneBlock(b)
                    : createBlock(b.name, b.attributes, cloneBlockList(b.innerBlocks));
            });
        }

        function renderCalloutIcon(icon) {
            var svgProps = {
                className: 'wp-mem-callout__svg',
                xmlns: 'http://www.w3.org/2000/svg',
                viewBox: '0 0 24 24',
                width: 20,
                height: 20,
                fill: 'none',
                stroke: 'currentColor',
                strokeWidth: 1.5,
                strokeLinejoin: 'round',
                'aria-hidden': 'true',
                focusable: 'false',
            };

            if (icon === 'alert') {
                return el(
                    'svg',
                    svgProps,
                    el('path', {
                        d: 'M12 8L12 13M12 14.5L12 16M4.75 12C4.75 7.99593 7.99594 4.75 12 4.75C16.0041 4.75 19.25 7.99594 19.25 12C19.25 16.0041 16.0041 19.25 12 19.25C7.99594 19.25 4.75 16.0041 4.75 12Z',
                    }),
                );
            }
            if (icon === 'check') {
                return el(
                    'svg',
                    svgProps,
                    el('path', { d: 'M7 12L10 15L17 8' }),
                );
            }
            if (icon === 'note') {
                return el(
                    'svg',
                    svgProps,
                    el('path', {
                        d: 'M8.5 8.25H15.5M8.5 11.75H15.5M8.5 15.25H15.5M18.25 18V6C18.25 5.30964 17.6904 4.75 17 4.75H7C6.30964 4.75 5.75 5.30964 5.75 6L5.75 18C5.75 18.6904 6.30964 19.25 7 19.25H17C17.6904 19.25 18.25 18.6904 18.25 18Z',
                    }),
                );
            }
            return el(
                'svg',
                svgProps,
                el('path', {
                    d: 'M12 16V11M12 9.5V8M19.25 12C19.25 16.0041 16.0041 19.25 12 19.25C7.99594 19.25 4.75 16.0041 4.75 12C4.75 7.99594 7.99594 4.75 12 4.75C16.0041 4.75 19.25 7.99594 19.25 12Z',
                }),
            );
        }

        var checklistPrefixTransforms = [
            { prefix: '[]', checked: false },
            { prefix: '[ ]', checked: false },
            { prefix: '[x]', checked: true },
            { prefix: '[X]', checked: true },
        ].map(function (def) {
            return {
                type: 'prefix',
                prefix: def.prefix,
                transform: function (content) {
                    return createBlock('wp-mem/checklist', {
                        items: [
                            makeChecklistItem(
                                't1',
                                stripSelectionMarker(richTextToHtml(content)),
                                def.checked,
                                0,
                                false,
                            ),
                        ],
                    });
                },
            };
        });

        registerBlockType('wp-mem/checklist', {
            apiVersion: 3,
            title: __('Checklist', 'wp-mem'),
            description: __(
                'Track action items with accessible interactive checkboxes that persist across reloads.',
                'wp-mem',
            ),
            category: 'text',
            icon: 'yes-alt',
            keywords: [
                __('checklist', 'wp-mem'),
                __('tasks', 'wp-mem'),
                __('todo', 'wp-mem'),
                __('checkbox', 'wp-mem'),
            ],
            attributes: {
                items: {
                    type: 'array',
                    default: [{ id: 't1', text: '', checked: false }],
                },
                ordered: {
                    type: 'boolean',
                    default: false,
                },
            },
            supports: {
                html: false,
                anchor: true,
                spacing: {
                    margin: true,
                    padding: true,
                },
            },
            transforms: {
                from: [
                    {
                        type: 'block',
                        blocks: ['core/list'],
                        transform: function (attributes, innerBlocks) {
                            var entries = [];
                            var rootOrdered = Boolean(attributes && attributes.ordered);
                            if (Array.isArray(innerBlocks) && innerBlocks.length > 0) {
                                collectListBlockItems(innerBlocks, entries, 0, rootOrdered);
                            } else if (attributes && attributes.values) {
                                collectListHtmlItems(
                                    richTextToHtml(attributes.values),
                                    entries,
                                    0,
                                    rootOrdered,
                                );
                            }
                            if (entries.length === 0) {
                                entries.push({ id: 't1', text: '', checked: false });
                            }
                            var nextAttrs = { items: entries };
                            if (rootOrdered) {
                                nextAttrs.ordered = true;
                            }
                            return createBlock('wp-mem/checklist', nextAttrs);
                        },
                    },
                    {
                        type: 'block',
                        blocks: ['core/paragraph'],
                        transform: function (attributes) {
                            return createBlock('wp-mem/checklist', {
                                items: [
                                    makeChecklistItem(
                                        't1',
                                        richTextToHtml(attributes && attributes.content),
                                        false,
                                        0,
                                        false,
                                    ),
                                ],
                            });
                        },
                    },
                ].concat(checklistPrefixTransforms),
                to: [
                    {
                        type: 'block',
                        blocks: ['core/list'],
                        transform: function (attributes) {
                            var items = normalizeChecklistItems(attributes && attributes.items);
                            var rootOrdered = Boolean(attributes && attributes.ordered);
                            return buildListBlocksFromChecklist(items, rootOrdered, createBlock);
                        },
                    },
                ],
            },
            edit: function ChecklistEdit(props) {
                var attributes = props.attributes;
                var setAttributes = props.setAttributes;
                var isSelected = props.isSelected;
                var clientId = props.clientId;
                var onReplace = props.onReplace;
                var rawItems = attributes.items;
                var items = normalizeChecklistItems(rawItems);
                var listRef = useRef(null);
                var pendingFocusRef = useRef(null);
                var didInitialFocusRef = useRef(false);

                useEffect(
                    function () {
                        var needsBackfill =
                            !Array.isArray(rawItems) ||
                            rawItems.length === 0 ||
                            rawItems.some(function (entry) {
                                return !entry || !entry.id || typeof entry.text !== 'string';
                            });
                        if (needsBackfill) {
                            setAttributes({ items: items });
                        }
                    },
                    [rawItems],
                );

                // Focus the first task item immediately when newly inserted or created via a prefix shortcut (#8).
                useLayoutEffect(function () {
                    if (didInitialFocusRef.current || !isSelected || !listRef.current) {
                        return;
                    }
                    didInitialFocusRef.current = true;
                    var doc = listRef.current.ownerDocument;
                    if (doc && listRef.current.contains(doc.activeElement)) {
                        return;
                    }
                    var firstEditable = listRef.current.querySelector('.wp-mem-checklist__text');
                    if (firstEditable) {
                        focusEditableAt(firstEditable, 'start');
                    }
                }, [isSelected]);

                useLayoutEffect(function () {
                    var target = pendingFocusRef.current;
                    if (!target || !listRef.current) {
                        return;
                    }
                    pendingFocusRef.current = null;
                    var rows = listRef.current.querySelectorAll('.wp-mem-checklist__item');
                    for (var i = 0; i < rows.length; i += 1) {
                        if (rows[i].getAttribute('data-item-id') === target.id) {
                            var editable = rows[i].querySelector(
                                ':scope > .wp-mem-checklist__row > .wp-mem-checklist__text',
                            ) || rows[i].querySelector('.wp-mem-checklist__text');
                            if (editable) {
                                focusEditableAt(editable, target.position || 'start');
                            }
                            break;
                        }
                    }
                });

                function updateItem(itemId, patch) {
                    setAttributes({
                        items: items.map(function (item) {
                            if (item.id !== itemId) {
                                return item;
                            }
                            return makeChecklistItem(
                                item.id,
                                patch.text !== undefined ? patch.text : item.text,
                                patch.checked !== undefined ? patch.checked : item.checked,
                                patch.depth !== undefined ? patch.depth : item.depth || 0,
                                patch.listOrdered !== undefined
                                    ? patch.listOrdered
                                    : Boolean(item.listOrdered),
                            );
                        }),
                    });
                }

                function toggleItem(itemId) {
                    var target = items.find(function (item) {
                        return item.id === itemId;
                    });
                    if (!target) {
                        return;
                    }
                    updateItem(itemId, { checked: !target.checked });
                }

                function updateItemText(itemId, nextText) {
                    updateItem(itemId, { text: nextText });
                }

                function insertItemAfter(index, initialText) {
                    var current = items[index] || {};
                    var newId = nextStableItemId(items);
                    var nextItems = items.slice();
                    nextItems.splice(
                        index + 1,
                        0,
                        makeChecklistItem(
                            newId,
                            initialText || '',
                            false,
                            current.depth || 0,
                            Boolean(current.listOrdered),
                        ),
                    );
                    pendingFocusRef.current = { id: newId, position: 'start' };
                    setAttributes({ items: nextItems });
                }

                function splitItemAtCaret(index, editableEl) {
                    var current = items[index];
                    if (!current) {
                        return;
                    }
                    var split = splitRichTextAtSelection(editableEl, current.text);
                    var newId = nextStableItemId(items);
                    var nextItems = items.slice();
                    nextItems[index] = makeChecklistItem(
                        current.id,
                        split.before,
                        current.checked,
                        current.depth || 0,
                        Boolean(current.listOrdered),
                    );
                    nextItems.splice(
                        index + 1,
                        0,
                        makeChecklistItem(
                            newId,
                            split.after,
                            false,
                            current.depth || 0,
                            Boolean(current.listOrdered),
                        ),
                    );
                    pendingFocusRef.current = { id: newId, position: 'start' };
                    setAttributes({ items: nextItems });
                }

                function outdentItemAt(index) {
                    var current = items[index];
                    if (!current || !(current.depth > 0)) {
                        return;
                    }
                    var nextItems = items.slice();
                    var targetDepth = current.depth - 1;
                    nextItems[index] = makeChecklistItem(
                        current.id,
                        current.text,
                        current.checked,
                        targetDepth,
                        targetDepth > 0 ? Boolean(current.listOrdered) : false,
                    );
                    pendingFocusRef.current = { id: current.id, position: 'start' };
                    setAttributes({ items: normalizeChecklistItems(nextItems) });
                }

                function exitChecklistAtEmptyRow(index) {
                    var defaultName =
                        typeof getDefaultBlockName === 'function'
                            ? getDefaultBlockName()
                            : 'core/paragraph';
                    var paragraphBlock = createBlock(defaultName || 'core/paragraph');
                    var data = window.wp && window.wp.data;
                    var blockSelect = data && data.select && data.select('core/block-editor');
                    var blockDispatch = data && data.dispatch && data.dispatch('core/block-editor');

                    if (items.length <= 1) {
                        if (blockDispatch && typeof blockDispatch.replaceBlocks === 'function' && clientId) {
                            blockDispatch.replaceBlocks(clientId, paragraphBlock);
                            if (typeof blockDispatch.selectionChange === 'function') {
                                blockDispatch.selectionChange(paragraphBlock.clientId, 'content', 0, 0);
                            }
                            return;
                        }
                        if (typeof onReplace === 'function') {
                            onReplace([paragraphBlock]);
                            return;
                        }
                    }

                    if (index === items.length - 1) {
                        var headItems = items.slice(0, index);
                        if (
                            blockSelect &&
                            blockDispatch &&
                            clientId &&
                            typeof blockSelect.getBlockRootClientId === 'function' &&
                            typeof blockSelect.getBlockIndex === 'function' &&
                            typeof blockDispatch.insertBlock === 'function'
                        ) {
                            var rootClientId = blockSelect.getBlockRootClientId(clientId);
                            var blockIndex = blockSelect.getBlockIndex(clientId);
                            var commitExit = function () {
                                setAttributes({ items: headItems });
                                blockDispatch.insertBlock(paragraphBlock, blockIndex + 1, rootClientId, true);
                                if (typeof blockDispatch.selectionChange === 'function') {
                                    blockDispatch.selectionChange(paragraphBlock.clientId, 'content', 0, 0);
                                }
                            };
                            if (typeof data.batch === 'function') {
                                data.batch(commitExit);
                            } else {
                                commitExit();
                            }
                            return;
                        }
                        if (typeof onReplace === 'function') {
                            var preservedHead = createBlock('wp-mem/checklist', Object.assign({}, attributes, { items: headItems }));
                            onReplace([preservedHead, paragraphBlock]);
                            return;
                        }
                    }

                    var beforeItems = items.slice(0, index);
                    var afterItems = normalizeChecklistItems(items.slice(index + 1));
                    var replacement = [];
                    var selectIndex = 0;
                    if (beforeItems.length > 0) {
                        replacement.push(
                            createBlock('wp-mem/checklist', Object.assign({}, attributes, { items: beforeItems })),
                        );
                        selectIndex = 1;
                    }
                    replacement.push(paragraphBlock);
                    if (afterItems.length > 0) {
                        replacement.push(
                            createBlock('wp-mem/checklist', Object.assign({}, attributes, { items: afterItems })),
                        );
                    }
                    if (blockDispatch && typeof blockDispatch.replaceBlocks === 'function' && clientId) {
                        blockDispatch.replaceBlocks(clientId, replacement, selectIndex);
                        if (typeof blockDispatch.selectionChange === 'function') {
                            blockDispatch.selectionChange(paragraphBlock.clientId, 'content', 0, 0);
                        }
                        return;
                    }
                    if (typeof onReplace === 'function') {
                        onReplace(replacement);
                    }
                }

                function removeItemAt(index) {
                    if (items.length <= 1) {
                        setAttributes({
                            items: [{ id: items[0].id, text: '', checked: false }],
                        });
                        return;
                    }
                    var fallbackIndex = index > 0 ? index - 1 : 1;
                    pendingFocusRef.current = {
                        id: items[fallbackIndex].id,
                        position: index > 0 ? 'end' : 'start',
                    };
                    var nextItems = items.slice();
                    nextItems.splice(index, 1);
                    setAttributes({ items: normalizeChecklistItems(nextItems) });
                }

                function moveItem(index, delta) {
                    var target = index + delta;
                    if (target < 0 || target >= items.length) {
                        return;
                    }
                    var nextItems = items.slice();
                    var moved = nextItems.splice(index, 1)[0];
                    nextItems.splice(target, 0, moved);
                    setAttributes({ items: normalizeChecklistItems(nextItems) });
                }

                var blockProps = useBlockProps({
                    className: 'wp-mem-checklist is-editor',
                });

                var tree = buildChecklistTree(items);

                function renderTreeNodes(nodes) {
                    return nodes.map(function (node) {
                        var item = node.item;
                        var index = node.index;
                        var plainLabel =
                            extractPlainText(item.text) ||
                            sprintf(__('Task %d', 'wp-mem'), index + 1);

                        return el(
                            'li',
                            {
                                key: item.id,
                                className:
                                    'wp-mem-checklist__item' + (item.checked ? ' is-checked' : ''),
                                'data-item-id': item.id,
                                'data-depth': String(node.depth),
                            },
                            el(
                                'div',
                                { className: 'wp-mem-checklist__row' },
                                el(wp.components.CheckboxControl, {
                                    __nextHasNoMarginBottom: true,
                                    checked: item.checked,
                                    'aria-label': sprintf(
                                        __('Toggle completion for %s', 'wp-mem'),
                                        plainLabel,
                                    ),
                                    onChange: function () {
                                        toggleItem(item.id);
                                    },
                                }),
                                el(RichText, {
                                    tagName: 'span',
                                    className: 'wp-mem-checklist__text',
                                    value: item.text,
                                    placeholder: __('Add a task…', 'wp-mem'),
                                    allowedFormats: [
                                        'core/bold',
                                        'core/italic',
                                        'core/link',
                                        'core/code',
                                        'core/strikethrough',
                                        'core/text-color',
                                    ],
                                    onChange: function (value) {
                                        updateItemText(item.id, value);
                                    },
                                    onKeyDown: function (event) {
                                        if (event.isComposing || event.keyCode === 229) {
                                            return;
                                        }
                                        if (event.key === 'Enter' && !event.shiftKey) {
                                            event.preventDefault();
                                            if (extractPlainText(item.text) === '') {
                                                if (item.depth > 0) {
                                                    outdentItemAt(index);
                                                } else {
                                                    exitChecklistAtEmptyRow(index);
                                                }
                                            } else {
                                                splitItemAtCaret(index, event.currentTarget);
                                            }
                                        } else if (
                                            event.key === 'Backspace' &&
                                            extractPlainText(item.text) === ''
                                        ) {
                                            if (item.depth > 0) {
                                                event.preventDefault();
                                                outdentItemAt(index);
                                            } else if (items.length > 1) {
                                                event.preventDefault();
                                                removeItemAt(index);
                                            }
                                        }
                                    },
                                }),
                                isSelected
                                    ? el(
                                          'span',
                                          { className: 'wp-mem-checklist__controls' },
                                          el(
                                              Button,
                                              {
                                                  size: 'small',
                                                  variant: 'tertiary',
                                                  disabled: index === 0,
                                                  label: sprintf(__('Move %s up', 'wp-mem'), plainLabel),
                                                  onClick: function () {
                                                      moveItem(index, -1);
                                                  },
                                              },
                                              '↑',
                                          ),
                                          el(
                                              Button,
                                              {
                                                  size: 'small',
                                                  variant: 'tertiary',
                                                  disabled: index === items.length - 1,
                                                  label: sprintf(__('Move %s down', 'wp-mem'), plainLabel),
                                                  onClick: function () {
                                                      moveItem(index, 1);
                                                  },
                                              },
                                              '↓',
                                          ),
                                          el(
                                              Button,
                                              {
                                                  size: 'small',
                                                  variant: 'tertiary',
                                                  isDestructive: true,
                                                  label: sprintf(__('Remove %s', 'wp-mem'), plainLabel),
                                                  onClick: function () {
                                                      removeItemAt(index);
                                                  },
                                              },
                                              '×',
                                          ),
                                      )
                                    : null,
                            ),
                            node.children.length > 0
                                ? el(
                                      'ul',
                                      {
                                          className: 'wp-mem-checklist__list wp-mem-checklist__sublist',
                                          role: 'list',
                                      },
                                      renderTreeNodes(node.children),
                                  )
                                : null,
                        );
                    });
                }

                return el(
                    'div',
                    blockProps,
                    el(
                        'ul',
                        { ref: listRef, className: 'wp-mem-checklist__list', role: 'list' },
                        renderTreeNodes(tree),
                    ),
                    isSelected
                        ? el(
                              'div',
                              { className: 'wp-mem-checklist__footer' },
                              el(
                                  Button,
                                  {
                                      variant: 'secondary',
                                      size: 'small',
                                      onClick: function () {
                                          insertItemAfter(items.length - 1, '');
                                      },
                                  },
                                  __('Add task', 'wp-mem'),
                              ),
                          )
                        : null,
                );
            },
            save: function () {
                return null;
            },
        });

        var calloutSupports = {
            html: false,
            anchor: true,
            color: {
                background: true,
                text: true,
            },
            spacing: {
                margin: true,
                padding: true,
            },
        };

        var calloutDeprecated = [
            {
                attributes: {
                    tone: { type: 'string', default: 'info' },
                    icon: { type: 'string', default: 'info' },
                    text: {
                        type: 'string',
                        source: 'html',
                        selector: 'p',
                        default: '',
                    },
                },
                supports: calloutSupports,
                isEligible: function (attributes, innerBlocks) {
                    return !Array.isArray(innerBlocks) || innerBlocks.length === 0;
                },
                migrate: function (attributes) {
                    var nextAttrs = Object.assign({}, attributes);
                    var legacyHtml = richTextToHtml(nextAttrs.text);
                    delete nextAttrs.text;
                    return [
                        nextAttrs,
                        [createBlock('core/paragraph', { content: legacyHtml })],
                    ];
                },
                save: function LegacyCalloutSave(props) {
                    return el(RichText.Content, {
                        tagName: 'p',
                        value: props.attributes.text,
                    });
                },
            },
        ];

        registerBlockType('wp-mem/callout', {
            apiVersion: 3,
            title: __('Callout', 'wp-mem'),
            description: __(
                'Highlight key notes, tips, or warnings with consistent styling in editing and reading views.',
                'wp-mem',
            ),
            category: 'design',
            icon: 'info-outline',
            keywords: [
                __('callout', 'wp-mem'),
                __('notice', 'wp-mem'),
                __('alert', 'wp-mem'),
                __('warning', 'wp-mem'),
                __('info', 'wp-mem'),
            ],
            attributes: {
                tone: {
                    type: 'string',
                    default: 'info',
                },
                icon: {
                    type: 'string',
                    default: 'info',
                },
                text: {
                    type: 'string',
                    default: '',
                },
                citation: {
                    type: 'string',
                    default: '',
                },
            },
            supports: calloutSupports,
            deprecated: calloutDeprecated,
            transforms: {
                from: [
                    {
                        type: 'block',
                        blocks: ['core/paragraph'],
                        transform: function (attributes) {
                            return createBlock(
                                'wp-mem/callout',
                                {
                                    tone: 'info',
                                    icon: 'info',
                                },
                                [
                                    createBlock('core/paragraph', {
                                        content: richTextToHtml(attributes && attributes.content),
                                    }),
                                ],
                            );
                        },
                    },
                    {
                        type: 'block',
                        blocks: ['core/quote'],
                        transform: function (attributes, innerBlocks) {
                            var children = [];
                            if (Array.isArray(innerBlocks) && innerBlocks.length > 0) {
                                children = cloneBlockList(innerBlocks);
                            } else if (attributes && attributes.value) {
                                var legacyParas = extractLegacyParagraphHtmls(attributes.value);
                                children = legacyParas.map(function (paraHtml) {
                                    return createBlock('core/paragraph', { content: paraHtml });
                                });
                            }
                            if (children.length === 0) {
                                children = [createBlock('core/paragraph', { content: '' })];
                            }
                            var nextAttrs = {
                                tone: 'neutral',
                                icon: 'note',
                            };
                            var citationHtml = richTextToHtml(attributes && attributes.citation).trim();
                            if (citationHtml) {
                                nextAttrs.citation = citationHtml;
                            }
                            if (attributes && attributes.anchor) {
                                nextAttrs.anchor = attributes.anchor;
                            }
                            if (attributes && attributes.backgroundColor) {
                                nextAttrs.backgroundColor = attributes.backgroundColor;
                            }
                            if (attributes && attributes.textColor) {
                                nextAttrs.textColor = attributes.textColor;
                            }
                            if (attributes && attributes.style && attributes.style.color) {
                                nextAttrs.style = { color: attributes.style.color };
                            }
                            return createBlock('wp-mem/callout', nextAttrs, children);
                        },
                    },
                    {
                        type: 'raw',
                        selector: 'aside.wp-mem-callout',
                        schema: function () {
                            return {
                                aside: {
                                    classes: ['wp-mem-callout'],
                                    attributes: ['data-tone', 'data-icon'],
                                    children: '*',
                                },
                            };
                        },
                        transform: function (node, handler) {
                            var rawTone = node.getAttribute('data-tone') || 'info';
                            var tone = CALLOUT_TONES[rawTone] ? rawTone : 'info';
                            var rawIcon = node.getAttribute('data-icon') || CALLOUT_TONES[tone].defaultIcon;
                            var contentEl = node.querySelector('.wp-mem-callout__content') || node;
                            var clone = contentEl.cloneNode(true);
                            var citeNode = clone.querySelector('.wp-mem-callout__citation, cite');
                            var citationHtml = '';
                            if (citeNode) {
                                citationHtml = citeNode.innerHTML.trim();
                                citeNode.remove();
                            }
                            var innerBlocks =
                                typeof handler === 'function'
                                    ? handler({ HTML: clone.innerHTML, mode: 'BLOCKS' })
                                    : [];
                            if (!Array.isArray(innerBlocks) || innerBlocks.length === 0) {
                                innerBlocks = [
                                    createBlock('core/paragraph', {
                                        content: clone.innerHTML.trim(),
                                    }),
                                ];
                            }
                            var nextAttrs = { tone: tone, icon: rawIcon };
                            if (citationHtml) {
                                nextAttrs.citation = citationHtml;
                            }
                            return createBlock('wp-mem/callout', nextAttrs, innerBlocks);
                        },
                    },
                ],
                to: [
                    {
                        type: 'block',
                        blocks: ['core/paragraph'],
                        isMatch: function (attributes, block) {
                            var children = (block && block.innerBlocks) || [];
                            if (children.length === 0) {
                                return true;
                            }
                            return children.every(function (child) {
                                return child && child.name === 'core/paragraph';
                            });
                        },
                        transform: function (attributes, innerBlocks) {
                            var result = [];
                            if (Array.isArray(innerBlocks) && innerBlocks.length > 0) {
                                for (var i = 0; i < innerBlocks.length; i += 1) {
                                    var child = innerBlocks[i];
                                    if (child && child.name === 'core/paragraph') {
                                        result.push(
                                            createBlock('core/paragraph', {
                                                content: richTextToHtml(
                                                    child.attributes && child.attributes.content,
                                                ),
                                            }),
                                        );
                                    }
                                }
                            } else if (attributes && attributes.text) {
                                result.push(
                                    createBlock('core/paragraph', {
                                        content: richTextToHtml(attributes.text),
                                    }),
                                );
                            }
                            var citationHtml = richTextToHtml(attributes && attributes.citation).trim();
                            if (citationHtml) {
                                result.push(createBlock('core/paragraph', { content: citationHtml }));
                            }
                            if (result.length === 0) {
                                result.push(createBlock('core/paragraph', { content: '' }));
                            }
                            return result;
                        },
                    },
                    {
                        type: 'block',
                        blocks: ['core/quote'],
                        transform: function (attributes, innerBlocks) {
                            var children = [];
                            if (Array.isArray(innerBlocks) && innerBlocks.length > 0) {
                                children = cloneBlockList(innerBlocks);
                            } else {
                                children = [
                                    createBlock('core/paragraph', {
                                        content: richTextToHtml(attributes && attributes.text),
                                    }),
                                ];
                            }
                            var quoteAttrs = {};
                            var citationHtml = richTextToHtml(attributes && attributes.citation).trim();
                            if (citationHtml) {
                                quoteAttrs.citation = citationHtml;
                            }
                            if (attributes && attributes.anchor) {
                                quoteAttrs.anchor = attributes.anchor;
                            }
                            return createBlock('core/quote', quoteAttrs, children);
                        },
                    },
                    {
                        type: 'block',
                        blocks: ['core/group'],
                        transform: function (attributes, innerBlocks) {
                            var children =
                                Array.isArray(innerBlocks) && innerBlocks.length > 0
                                    ? cloneBlockList(innerBlocks)
                                    : [
                                          createBlock('core/paragraph', {
                                              content: richTextToHtml(attributes && attributes.text),
                                          }),
                                      ];
                            var citationHtml = richTextToHtml(attributes && attributes.citation).trim();
                            if (citationHtml) {
                                children.push(createBlock('core/paragraph', { content: citationHtml }));
                            }
                            return createBlock('core/group', {}, children);
                        },
                    },
                ],
            },
            edit: function CalloutEdit(props) {
                var attributes = props.attributes;
                var setAttributes = props.setAttributes;
                var isSelected = props.isSelected;
                var clientId = props.clientId;
                var tone = CALLOUT_TONES[attributes.tone] ? attributes.tone : 'info';
                var icon = attributes.icon || CALLOUT_TONES[tone].defaultIcon;
                var citation = richTextToHtml(attributes.citation);

                var useSelect = wp.data && wp.data.useSelect;
                var selectionInfo =
                    typeof useSelect === 'function'
                        ? useSelect(
                              function (select) {
                                  var store = select('core/block-editor');
                                  return {
                                      hasInnerBlocks: store ? store.getBlockCount(clientId) > 0 : false,
                                      hasSelectedInnerBlock: store
                                          ? store.hasSelectedInnerBlock(clientId, true)
                                          : false,
                                  };
                              },
                              [clientId],
                          )
                        : { hasInnerBlocks: false, hasSelectedInnerBlock: false };

                // Migrate legacy self-closing {"text":"..."} callouts into InnerBlocks on load.
                useEffect(
                    function () {
                        if (!attributes.text || selectionInfo.hasInnerBlocks || !clientId) {
                            return;
                        }
                        var dispatch = wp.data && wp.data.dispatch && wp.data.dispatch('core/block-editor');
                        if (!dispatch || typeof dispatch.replaceInnerBlocks !== 'function') {
                            return;
                        }
                        var legacyText = richTextToHtml(attributes.text);
                        var migrate = function () {
                            setAttributes({ text: '' });
                            dispatch.replaceInnerBlocks(
                                clientId,
                                [createBlock('core/paragraph', { content: legacyText })],
                                false,
                            );
                        };
                        if (wp.data && typeof wp.data.batch === 'function') {
                            wp.data.batch(migrate);
                        } else {
                            migrate();
                        }
                    },
                    [attributes.text, selectionInfo.hasInnerBlocks, clientId],
                );

                function handleToneChange(nextTone) {
                    var currentDefault = CALLOUT_TONES[tone].defaultIcon;
                    var nextDefault = CALLOUT_TONES[nextTone]
                        ? CALLOUT_TONES[nextTone].defaultIcon
                        : 'info';
                    var nextAttributes = { tone: nextTone };
                    if (!attributes.icon || attributes.icon === currentDefault) {
                        nextAttributes.icon = nextDefault;
                    }
                    setAttributes(nextAttributes);
                }

                var toneOptions = Object.keys(CALLOUT_TONES).map(function (key) {
                    return { label: CALLOUT_TONES[key].label, value: key };
                });

                var toolbarControls = Object.keys(CALLOUT_TONES).map(function (key) {
                    return {
                        title: CALLOUT_TONES[key].label,
                        isActive: tone === key,
                        onClick: function () {
                            handleToneChange(key);
                        },
                    };
                });

                var settingsPanel = el(
                    PanelBody,
                    { title: __('Callout settings', 'wp-mem'), initialOpen: true },
                    el(SelectControl, {
                        label: __('Tone', 'wp-mem'),
                        value: tone,
                        options: toneOptions,
                        onChange: handleToneChange,
                    }),
                    el(SelectControl, {
                        label: __('Icon', 'wp-mem'),
                        value: icon,
                        options: CALLOUT_ICONS,
                        onChange: function (nextIcon) {
                            setAttributes({ icon: nextIcon });
                        },
                    }),
                );

                var blockProps = useBlockProps({
                    className: 'wp-mem-callout wp-mem-callout--' + tone,
                    role: 'note',
                    'aria-label': sprintf(__('%s callout', 'wp-mem'), CALLOUT_TONES[tone].label),
                    'data-tone': tone,
                    'data-icon': icon,
                });

                var innerBlocksProps = useInnerBlocksProps(
                    { className: 'wp-mem-callout__inner' },
                    {
                        template: [
                            [
                                'core/paragraph',
                                { placeholder: __('Write a callout note…', 'wp-mem') },
                            ],
                        ],
                        templateLock: false,
                        renderAppender: selectionInfo.hasInnerBlocks ? false : undefined,
                    },
                );

                return el(
                    Fragment,
                    null,
                    el(
                        BlockControls,
                        null,
                        el(
                            ToolbarGroup,
                            null,
                            el(ToolbarDropdownMenu, {
                                icon: 'info-outline',
                                label: __('Change callout tone', 'wp-mem'),
                                controls: toolbarControls,
                            }),
                        ),
                    ),
                    el(InspectorControls, null, settingsPanel),
                    !isSelected && selectionInfo.hasSelectedInnerBlock && Fill
                        ? el(Fill, { name: 'InspectorControls' }, settingsPanel)
                        : null,
                    el(
                        'aside',
                        blockProps,
                        el(
                            'span',
                            { className: 'wp-mem-callout__icon', 'aria-hidden': 'true' },
                            renderCalloutIcon(icon),
                        ),
                        el(
                            'div',
                            { className: 'wp-mem-callout__content' },
                            el('div', innerBlocksProps),
                            citation
                                ? el(RichText, {
                                      tagName: 'cite',
                                      className: 'wp-mem-callout__citation',
                                      value: citation,
                                      placeholder: __('Add citation…', 'wp-mem'),
                                      onChange: function (value) {
                                          setAttributes({ citation: value });
                                      },
                                  })
                                : null,
                        ),
                    ),
                );
            },
            save: function CalloutSave() {
                return el(InnerBlocks.Content, null);
            },
        });
    }

    function initFrontendChecklists() {
        var containers = document.querySelectorAll(
            '[data-wp-mem-checklist="true"][data-editable="true"]',
        );
        if (!containers.length) {
            return;
        }

        var config = window.wpMemFeature5 || {};
        var i18n = config.i18n || {};

        for (var i = 0; i < containers.length; i += 1) {
            (function (container) {
                if (container.getAttribute('data-wp-mem-bound') === 'true') {
                    return;
                }
                container.setAttribute('data-wp-mem-bound', 'true');

                var statusNode = container.querySelector('[data-wp-mem-status]');
                var postId = parseInt(container.getAttribute('data-post-id') || '0', 10);
                var blockIndex = parseInt(container.getAttribute('data-block-index') || '0', 10);

                function announce(message) {
                    if (statusNode && message) {
                        statusNode.textContent = message;
                    }
                }

                container.addEventListener('change', function (event) {
                    var input = event.target;
                    if (!input || !input.classList.contains('wp-mem-checklist__checkbox')) {
                        return;
                    }

                    var itemEl = input.closest('.wp-mem-checklist__item');
                    if (!itemEl) {
                        return;
                    }

                    var itemId = itemEl.getAttribute('data-item-id') || '';
                    var nextChecked = Boolean(input.checked);
                    itemEl.classList.toggle('is-checked', nextChecked);
                    announce(
                        nextChecked
                            ? i18n.checked || 'Marked task as complete.'
                            : i18n.unchecked || 'Marked task as incomplete.',
                    );

                    if (!config.restUrl || !postId || !itemId) {
                        return;
                    }

                    input.setAttribute('aria-busy', 'true');
                    input.disabled = true;
                    window
                        .fetch(config.restUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-WP-Nonce': config.nonce || '',
                            },
                            body: JSON.stringify({
                                post_id: postId,
                                block_index: blockIndex,
                                item_id: itemId,
                                checked: nextChecked,
                            }),
                        })
                        .then(function (response) {
                            if (!response.ok) {
                                throw new Error('HTTP ' + response.status);
                            }
                            return response.json();
                        })
                        .catch(function () {
                            input.checked = !nextChecked;
                            itemEl.classList.toggle('is-checked', !nextChecked);
                            announce(
                                i18n.saveError ||
                                    'Could not save task state. Change reverted.',
                            );
                        })
                        .finally(function () {
                            input.disabled = false;
                            input.removeAttribute('aria-busy');
                        });
                });
            })(containers[i]);
        }
    }

    document.addEventListener('wp-mem:document-rendered', initFrontendChecklists);
    registerEditorBlocks();

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initFrontendChecklists);
    } else {
        initFrontendChecklists();
    }
})();
