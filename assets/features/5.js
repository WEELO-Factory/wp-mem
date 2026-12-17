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

    function collectListBlockItems(blocks, entries) {
        if (!Array.isArray(blocks)) {
            return;
        }
        for (var i = 0; i < blocks.length; i += 1) {
            var block = blocks[i];
            if (!block) {
                continue;
            }
            if (block.name === 'core/list-item' || (block.attributes && block.attributes.content !== undefined)) {
                entries.push({
                    id: 't' + (entries.length + 1),
                    text: richTextToHtml(block.attributes ? block.attributes.content : ''),
                    checked: false,
                });
            }
            if (Array.isArray(block.innerBlocks) && block.innerBlocks.length > 0) {
                collectListBlockItems(block.innerBlocks, entries);
            }
        }
    }

    function extractLegacyQuoteHtml(html) {
        var raw = richTextToHtml(html).trim();
        if (!raw) {
            return '';
        }
        var container = document.createElement('div');
        container.innerHTML = raw;
        var paragraphs = container.querySelectorAll('p');
        if (paragraphs.length > 0) {
            var parts = [];
            for (var i = 0; i < paragraphs.length; i += 1) {
                var part = paragraphs[i].innerHTML.trim();
                if (part) {
                    parts.push(part);
                }
            }
            return parts.join('<br>');
        }
        return raw;
    }

    function collectBlockHtmlParts(blocks, parts) {
        if (!Array.isArray(blocks)) {
            return;
        }
        for (var i = 0; i < blocks.length; i += 1) {
            var block = blocks[i];
            if (!block) {
                continue;
            }
            var attrs = block.attributes || {};
            if (attrs.content !== undefined && attrs.content !== null) {
                var contentHtml = richTextToHtml(attrs.content).trim();
                if (contentHtml) {
                    parts.push(contentHtml);
                }
            } else if (attrs.value !== undefined && attrs.value !== null) {
                var valueHtml = extractLegacyQuoteHtml(attrs.value);
                if (valueHtml) {
                    parts.push(valueHtml);
                }
            }
            if (Array.isArray(block.innerBlocks) && block.innerBlocks.length > 0) {
                collectBlockHtmlParts(block.innerBlocks, parts);
            }
        }
    }

    function normalizeChecklistItems(rawItems) {
        if (!Array.isArray(rawItems) || rawItems.length === 0) {
            return [{ id: 't1', text: '', checked: false }];
        }
        var normalized = [];
        for (var i = 0; i < rawItems.length; i += 1) {
            var item = rawItems[i] || {};
            var id = item.id ? String(item.id) : nextStableItemId(normalized);
            normalized.push({
                id: id,
                text: richTextToHtml(item.text),
                checked: Boolean(item.checked),
            });
        }
        return normalized;
    }

    function extractPlainText(html) {
        var div = document.createElement('div');
        div.innerHTML = html || '';
        return (div.textContent || div.innerText || '').trim();
    }

    function extractListHtmlItems(listValuesHtml) {
        var container = document.createElement('ul');
        container.innerHTML = listValuesHtml || '';
        var liNodes = container.querySelectorAll('li');
        var results = [];
        for (var i = 0; i < liNodes.length; i += 1) {
            results.push(liNodes[i].innerHTML);
        }
        return results;
    }

    function registerEditorBlocks() {
        var wp = window.wp;
        if (!wp || !wp.blocks || !wp.element || !wp.blockEditor || !wp.components || !wp.i18n) {
            return;
        }

        var registerBlockType = wp.blocks.registerBlockType;
        var createBlock = wp.blocks.createBlock;
        var el = wp.element.createElement;
        var Fragment = wp.element.Fragment;
        var useEffect = wp.element.useEffect;
        var useRef = wp.element.useRef;
        var useBlockProps = wp.blockEditor.useBlockProps;
        var RichText = wp.blockEditor.RichText;
        var InspectorControls = wp.blockEditor.InspectorControls;
        var BlockControls = wp.blockEditor.BlockControls;
        var PanelBody = wp.components.PanelBody;
        var SelectControl = wp.components.SelectControl;
        var Button = wp.components.Button;
        var ToolbarGroup = wp.components.ToolbarGroup;
        var ToolbarDropdownMenu = wp.components.ToolbarDropdownMenu;
        var __ = wp.i18n.__;
        var sprintf = wp.i18n.sprintf;

        function renderCalloutIcon(icon) {
            var svgProps = {
                className: 'wp-mem-callout__svg',
                viewBox: '0 0 24 24',
                width: 20,
                height: 20,
                fill: 'none',
                stroke: 'currentColor',
                strokeWidth: 2,
                strokeLinecap: 'round',
                strokeLinejoin: 'round',
                'aria-hidden': 'true',
                focusable: 'false',
            };

            if (icon === 'alert') {
                return el(
                    'svg',
                    svgProps,
                    el('path', {
                        d: 'M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z',
                    }),
                    el('line', { x1: 12, y1: 9, x2: 12, y2: 13 }),
                    el('line', { x1: 12, y1: 17, x2: 12.01, y2: 17 }),
                );
            }
            if (icon === 'check') {
                return el(
                    'svg',
                    svgProps,
                    el('circle', { cx: 12, cy: 12, r: 10 }),
                    el('path', { d: 'm9 12 2 2 4-4' }),
                );
            }
            if (icon === 'note') {
                return el(
                    'svg',
                    svgProps,
                    el('path', {
                        d: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z',
                    }),
                    el('polyline', { points: '14 2 14 8 20 8' }),
                    el('line', { x1: 16, y1: 13, x2: 8, y2: 13 }),
                    el('line', { x1: 16, y1: 17, x2: 8, y2: 17 }),
                );
            }
            return el(
                'svg',
                svgProps,
                el('circle', { cx: 12, cy: 12, r: 10 }),
                el('line', { x1: 12, y1: 16, x2: 12, y2: 12 }),
                el('line', { x1: 12, y1: 8, x2: 12.01, y2: 8 }),
            );
        }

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
                            if (Array.isArray(innerBlocks) && innerBlocks.length > 0) {
                                collectListBlockItems(innerBlocks, entries);
                            } else if (attributes && attributes.values) {
                                var htmlItems = extractListHtmlItems(richTextToHtml(attributes.values));
                                for (var j = 0; j < htmlItems.length; j += 1) {
                                    entries.push({
                                        id: 't' + (j + 1),
                                        text: htmlItems[j],
                                        checked: false,
                                    });
                                }
                            }
                            if (entries.length === 0) {
                                entries.push({ id: 't1', text: '', checked: false });
                            }
                            return createBlock('wp-mem/checklist', { items: entries });
                        },
                    },
                    {
                        type: 'block',
                        blocks: ['core/paragraph'],
                        transform: function (attributes) {
                            return createBlock('wp-mem/checklist', {
                                items: [
                                    {
                                        id: 't1',
                                        text: richTextToHtml(attributes && attributes.content),
                                        checked: false,
                                    },
                                ],
                            });
                        },
                    },
                ],
                to: [
                    {
                        type: 'block',
                        blocks: ['core/list'],
                        transform: function (attributes) {
                            var items = normalizeChecklistItems(attributes && attributes.items);
                            var listItemBlocks = items.map(function (item) {
                                return createBlock('core/list-item', { content: item.text });
                            });
                            return createBlock('core/list', { ordered: false }, listItemBlocks);
                        },
                    },
                ],
            },
            edit: function ChecklistEdit(props) {
                var attributes = props.attributes;
                var setAttributes = props.setAttributes;
                var isSelected = props.isSelected;
                var rawItems = attributes.items;
                var items = normalizeChecklistItems(rawItems);
                var listRef = useRef(null);
                var pendingFocusIdRef = useRef(null);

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

                useEffect(function () {
                    var targetId = pendingFocusIdRef.current;
                    if (!targetId || !listRef.current) {
                        return;
                    }
                    pendingFocusIdRef.current = null;
                    var rows = listRef.current.querySelectorAll('.wp-mem-checklist__item');
                    for (var i = 0; i < rows.length; i += 1) {
                        if (rows[i].getAttribute('data-item-id') === targetId) {
                            var editable = rows[i].querySelector('.wp-mem-checklist__text');
                            if (editable && typeof editable.focus === 'function') {
                                editable.focus();
                            }
                            break;
                        }
                    }
                });

                function toggleItem(itemId) {
                    setAttributes({
                        items: items.map(function (item) {
                            if (item.id !== itemId) {
                                return item;
                            }
                            return {
                                id: item.id,
                                text: item.text,
                                checked: !item.checked,
                            };
                        }),
                    });
                }

                function updateItemText(itemId, nextText) {
                    setAttributes({
                        items: items.map(function (item) {
                            if (item.id !== itemId) {
                                return item;
                            }
                            return {
                                id: item.id,
                                text: nextText,
                                checked: item.checked,
                            };
                        }),
                    });
                }

                function insertItemAfter(index, initialText) {
                    var newId = nextStableItemId(items);
                    var nextItems = items.slice();
                    nextItems.splice(index + 1, 0, {
                        id: newId,
                        text: initialText || '',
                        checked: false,
                    });
                    pendingFocusIdRef.current = newId;
                    setAttributes({ items: nextItems });
                }

                function removeItemAt(index) {
                    if (items.length <= 1) {
                        setAttributes({
                            items: [{ id: items[0].id, text: '', checked: false }],
                        });
                        return;
                    }
                    var fallbackIndex = index > 0 ? index - 1 : 1;
                    pendingFocusIdRef.current = items[fallbackIndex].id;
                    var nextItems = items.slice();
                    nextItems.splice(index, 1);
                    setAttributes({ items: nextItems });
                }

                function moveItem(index, delta) {
                    var target = index + delta;
                    if (target < 0 || target >= items.length) {
                        return;
                    }
                    var nextItems = items.slice();
                    var moved = nextItems.splice(index, 1)[0];
                    nextItems.splice(target, 0, moved);
                    setAttributes({ items: nextItems });
                }

                var blockProps = useBlockProps({
                    className: 'wp-mem-checklist is-editor',
                });

                var listRows = items.map(function (item, index) {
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
                        },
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
                                if (event.key === 'Enter' && !event.shiftKey) {
                                    event.preventDefault();
                                    insertItemAfter(index, '');
                                } else if (
                                    event.key === 'Backspace' &&
                                    extractPlainText(item.text) === '' &&
                                    items.length > 1
                                ) {
                                    event.preventDefault();
                                    removeItemAt(index);
                                }
                            },
                        }),
                        isSelected
                            ? el(
                                  'span',
                                  { className: 'wp-mem-checklist__controls' },
                                  el(Button, {
                                      size: 'small',
                                      variant: 'tertiary',
                                      disabled: index === 0,
                                      label: sprintf(__('Move %s up', 'wp-mem'), plainLabel),
                                      onClick: function () {
                                          moveItem(index, -1);
                                      },
                                  }, '↑'),
                                  el(Button, {
                                      size: 'small',
                                      variant: 'tertiary',
                                      disabled: index === items.length - 1,
                                      label: sprintf(__('Move %s down', 'wp-mem'), plainLabel),
                                      onClick: function () {
                                          moveItem(index, 1);
                                      },
                                  }, '↓'),
                                  el(Button, {
                                      size: 'small',
                                      variant: 'tertiary',
                                      isDestructive: true,
                                      label: sprintf(__('Remove %s', 'wp-mem'), plainLabel),
                                      onClick: function () {
                                          removeItemAt(index);
                                      },
                                  }, '×'),
                              )
                            : null,
                    );
                });

                return el(
                    'div',
                    blockProps,
                    el('ul', { ref: listRef, className: 'wp-mem-checklist__list', role: 'list' }, listRows),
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
                    source: 'html',
                    selector: 'p',
                    default: '',
                },
            },
            supports: {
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
            },
            transforms: {
                from: [
                    {
                        type: 'block',
                        blocks: ['core/paragraph'],
                        transform: function (attributes) {
                            return createBlock('wp-mem/callout', {
                                tone: 'info',
                                icon: 'info',
                                text: richTextToHtml(attributes && attributes.content),
                            });
                        },
                    },
                    {
                        type: 'block',
                        blocks: ['core/quote'],
                        transform: function (attributes, innerBlocks) {
                            var parts = [];
                            if (Array.isArray(innerBlocks) && innerBlocks.length > 0) {
                                collectBlockHtmlParts(innerBlocks, parts);
                            }
                            var text = parts.join('<br>');
                            if (!text && attributes && attributes.value) {
                                text = extractLegacyQuoteHtml(attributes.value);
                            }
                            return createBlock('wp-mem/callout', {
                                tone: 'neutral',
                                icon: 'note',
                                text: text,
                            });
                        },
                    },
                ],
                to: [
                    {
                        type: 'block',
                        blocks: ['core/paragraph'],
                        transform: function (attributes) {
                            return createBlock('core/paragraph', {
                                content: richTextToHtml(attributes && attributes.text),
                            });
                        },
                    },
                    {
                        type: 'block',
                        blocks: ['core/quote'],
                        transform: function (attributes) {
                            return createBlock('core/quote', {}, [
                                createBlock('core/paragraph', {
                                    content: richTextToHtml(attributes && attributes.text),
                                }),
                            ]);
                        },
                    },
                ],
            },
            edit: function CalloutEdit(props) {
                var attributes = props.attributes;
                var setAttributes = props.setAttributes;
                var tone = CALLOUT_TONES[attributes.tone] ? attributes.tone : 'info';
                var icon = attributes.icon || CALLOUT_TONES[tone].defaultIcon;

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

                var blockProps = useBlockProps({
                    className: 'wp-mem-callout wp-mem-callout--' + tone,
                    role: 'note',
                    'aria-label': sprintf(__('%s callout', 'wp-mem'), CALLOUT_TONES[tone].label),
                    'data-tone': tone,
                    'data-icon': icon,
                });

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
                    el(
                        InspectorControls,
                        null,
                        el(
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
                        ),
                    ),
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
                            el(RichText, {
                                tagName: 'p',
                                value: attributes.text,
                                placeholder: __('Write a callout note…', 'wp-mem'),
                                onChange: function (value) {
                                    setAttributes({ text: value });
                                },
                            }),
                        ),
                    ),
                );
            },
            save: function CalloutSave(props) {
                return el(RichText.Content, {
                    tagName: 'p',
                    value: props.attributes.text,
                });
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
