(function (wp) {
    'use strict';

    if (!wp || !wp.richText || !wp.element || !wp.components || !wp.blockEditor) {
        return;
    }

    const { registerFormatType, insert, create, applyFormat, slice, getTextContent } = wp.richText;
    const { createElement: el, Fragment, useState, useEffect, useRef, useCallback } = wp.element;
    const { Popover, MenuItem, SearchControl, Spinner } = wp.components;
    const { RichTextToolbarButton } = wp.blockEditor;
    const apiFetch = wp.apiFetch;
    const __ = wp.i18n && wp.i18n.__ ? wp.i18n.__ : function (text) { return text; };

    const FORMAT_PERSON = 'wp-mem/mention-person';
    const FORMAT_PAGE = 'wp-mem/mention-page';
    const FORMAT_DATE = 'wp-mem/mention-date';

    const ISO_DATE_RE = /^(\d{4})-(\d{2})-(\d{2})$/;
    const WEEKDAYS = {
        sunday: 0,
        monday: 1,
        tuesday: 2,
        wednesday: 3,
        thursday: 4,
        friday: 5,
        saturday: 6,
    };

    const SPACED_DATE_PHRASES = [
        'next week',
        'last week',
        'next monday',
        'next tuesday',
        'next wednesday',
        'next thursday',
        'next friday',
        'next saturday',
        'next sunday',
    ];

    const RELATIVE_DATE_HINTS = [
        { phrase: 'today', hint: __('Today', 'wp-mem') },
        { phrase: 'tomorrow', hint: __('Tomorrow', 'wp-mem') },
        { phrase: 'yesterday', hint: __('Yesterday', 'wp-mem') },
        { phrase: 'next week', hint: __('Next week', 'wp-mem') },
        { phrase: 'last week', hint: __('Last week', 'wp-mem') },
        { phrase: 'next monday', hint: __('Next Monday', 'wp-mem') },
        { phrase: 'next tuesday', hint: __('Next Tuesday', 'wp-mem') },
        { phrase: 'next wednesday', hint: __('Next Wednesday', 'wp-mem') },
        { phrase: 'next thursday', hint: __('Next Thursday', 'wp-mem') },
        { phrase: 'next friday', hint: __('Next Friday', 'wp-mem') },
        { phrase: 'next saturday', hint: __('Next Saturday', 'wp-mem') },
        { phrase: 'next sunday', hint: __('Next Sunday', 'wp-mem') },
    ];

    function getConfig() {
        const cfg = window.wpMemMentionsConfig || {};
        return {
            restPath: typeof cfg.restPath === 'string' ? cfg.restPath : '/wp-mem/v1/mentions/suggest',
            today: typeof cfg.today === 'string' && ISO_DATE_RE.test(cfg.today)
                ? cfg.today
                : new Date().toISOString().slice(0, 10),
        };
    }

    function parseIsoDate(iso) {
        if (typeof iso !== 'string') {
            return null;
        }
        const match = ISO_DATE_RE.exec(iso.trim());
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
        return utc;
    }

    function formatUtcDate(date) {
        const y = String(date.getUTCFullYear()).padStart(4, '0');
        const m = String(date.getUTCMonth() + 1).padStart(2, '0');
        const d = String(date.getUTCDate()).padStart(2, '0');
        return y + '-' + m + '-' + d;
    }

    function addDays(baseUtc, days) {
        const next = new Date(baseUtc.getTime());
        next.setUTCDate(next.getUTCDate() + days);
        return formatUtcDate(next);
    }

    function resolveDatePhrase(normalized, today) {
        if (!normalized) {
            return null;
        }

        const explicit = parseIsoDate(normalized);
        if (explicit) {
            return formatUtcDate(explicit);
        }

        const base = parseIsoDate(today);
        if (!base) {
            return null;
        }

        if (normalized === 'today') {
            return addDays(base, 0);
        }
        if (normalized === 'tomorrow') {
            return addDays(base, 1);
        }
        if (normalized === 'yesterday') {
            return addDays(base, -1);
        }
        if (normalized === 'next week') {
            return addDays(base, 7);
        }
        if (normalized === 'last week') {
            return addDays(base, -7);
        }
        const inDays = /^in\s+(\d{1,3})\s+days?$/.exec(normalized);
        if (inDays) {
            return addDays(base, Number(inDays[1]));
        }
        const nextWeekday = /^next\s+(sunday|monday|tuesday|wednesday|thursday|friday|saturday)$/.exec(normalized);
        if (nextWeekday) {
            const target = WEEKDAYS[nextWeekday[1]];
            const current = base.getUTCDay();
            const delta = ((target - current + 7) % 7) || 7;
            return addDays(base, delta);
        }
        return null;
    }

    function resolveLocalDateSuggestions(query, today) {
        const raw = String(query || '').replace(/^@+/, '').toLowerCase();
        const trimmed = raw.trim();
        if (!trimmed) {
            return [];
        }

        const out = [];
        const seen = new Set();
        function push(iso, hint) {
            if (!iso) return;
            const key = iso + ':' + (hint || '');
            if (seen.has(key)) return;
            seen.add(key);
            out.push({ kind: 'date', id: iso, label: iso, value: iso, hint: hint || '', href: null });
        }

        const exactIso = resolveDatePhrase(trimmed, today);
        if (exactIso) {
            const exactMeta = RELATIVE_DATE_HINTS.find(function (entry) { return entry.phrase === trimmed; });
            push(exactIso, exactMeta ? exactMeta.hint : '');
        }

        if (raw.length >= 2) {
            RELATIVE_DATE_HINTS.forEach(function (entry) {
                if (entry.phrase.indexOf(raw) === 0 && entry.phrase !== trimmed) {
                    push(resolveDatePhrase(entry.phrase, today), entry.hint);
                }
            });
        }

        return out;
    }

    function isSupportedSpacedDateQuery(query) {
        const lower = String(query || '').toLowerCase();
        if (lower.indexOf(' ') === -1 || /[\r\n]/.test(lower) || /\s{2,}/.test(lower)) {
            return false;
        }
        if (SPACED_DATE_PHRASES.some(function (phrase) { return phrase.indexOf(lower) === 0; })) {
            return true;
        }
        return /^in (?:(\d{1,3})(?: (d(?:a(?:y(?:s)?)?)?)?)?)?$/.test(lower);
    }

    function detectInlineTrigger(value) {
        if (!value || typeof value.start !== 'number' || value.start !== value.end) {
            return null;
        }
        const beforeCaret = getTextContent(slice(value, 0, value.start));
        const match = /(?:^|[\s(\[])@([^\s@]{1,40})$/.exec(beforeCaret);
        if (match) {
            const query = match[1];
            const triggerLength = query.length + 1;
            return {
                query: query,
                start: value.start - triggerLength,
                end: value.start,
            };
        }

        const spaced = /(?:^|[\s(\[])@([a-zA-Z0-9 ]{2,24})$/.exec(beforeCaret);
        if (spaced && isSupportedSpacedDateQuery(spaced[1])) {
            const query = spaced[1];
            const triggerLength = query.length + 1;
            return {
                query: query,
                start: value.start - triggerLength,
                end: value.start,
            };
        }

        return null;
    }

    function getCurrentEditorPostId() {
        try {
            if (wp.data && typeof wp.data.select === 'function') {
                const editor = wp.data.select('core/editor');
                if (editor && typeof editor.getCurrentPostId === 'function') {
                    return Number(editor.getCurrentPostId() || 0);
                }
            }
        } catch (_err) {
            return 0;
        }
        return 0;
    }

    function formatForSuggestion(suggestion) {
        if (suggestion.kind === 'person') {
            return {
                formatType: FORMAT_PERSON,
                displayText: '@' + suggestion.label,
                attributes: {
                    'data-wp-mem-mention-kind': 'person',
                    'data-wp-mem-mention-id': String(suggestion.id),
                },
            };
        }
        if (suggestion.kind === 'page') {
            return {
                formatType: FORMAT_PAGE,
                displayText: suggestion.label,
                attributes: {
                    'data-wp-mem-mention-kind': 'page',
                    'data-wp-mem-mention-id': String(suggestion.id),
                },
            };
        }
        return {
            formatType: FORMAT_DATE,
            displayText: suggestion.label,
            attributes: {
                'data-wp-mem-mention-kind': 'date',
                'data-wp-mem-mention-id': String(suggestion.id),
                datetime: String(suggestion.id),
            },
        };
    }

    function insertMentionIntoValue(value, suggestion, replaceRange) {
        const spec = formatForSuggestion(suggestion);
        let mentionValue = create({ text: spec.displayText });
        mentionValue = applyFormat(
            mentionValue,
            { type: spec.formatType, attributes: spec.attributes },
            0,
            spec.displayText.length
        );

        const startIndex = replaceRange ? replaceRange.start : value.start;
        const endIndex = replaceRange ? replaceRange.end : value.end;

        let nextValue = insert(value, mentionValue, startIndex, endIndex);
        nextValue = insert(nextValue, create({ text: ' ' }), nextValue.end, nextValue.end);
        return nextValue;
    }

    function kindLabel(kind) {
        if (kind === 'person') {
            return __('Person', 'wp-mem');
        }
        if (kind === 'page') {
            return __('Page', 'wp-mem');
        }
        return __('Date', 'wp-mem');
    }

    function MentionPickerEdit(props) {
        const { value, onChange, isActive, contentRef } = props;
        const [toolbarOpen, setToolbarOpen] = useState(false);
        const [manualQuery, setManualQuery] = useState('');
        const [dismissedTriggerKey, setDismissedTriggerKey] = useState(null);
        const [suggestions, setSuggestions] = useState([]);
        const [loading, setLoading] = useState(false);
        const [activeIndex, setActiveIndex] = useState(0);
        const requestSeq = useRef(0);

        const trigger = toolbarOpen ? null : detectInlineTrigger(value);
        const triggerKey = trigger ? trigger.start + ':' + trigger.query : null;
        const isTriggerOpen = Boolean(trigger && triggerKey !== dismissedTriggerKey);
        const isOpen = toolbarOpen || isTriggerOpen;
        const activeQuery = toolbarOpen ? manualQuery : (trigger ? trigger.query : '');

        useEffect(function () {
            if (!trigger) {
                setDismissedTriggerKey(null);
            }
        }, [triggerKey]);

        useEffect(function () {
            if (!isOpen) {
                return;
            }

            const config = getConfig();
            const seq = ++requestSeq.current;
            const localDates = resolveLocalDateSuggestions(activeQuery, config.today);

            if (!apiFetch) {
                setSuggestions(localDates);
                setActiveIndex(0);
                setLoading(false);
                return;
            }

            setLoading(true);
            const timer = window.setTimeout(function () {
                const params = new URLSearchParams();
                params.set('q', activeQuery);
                params.set('today', config.today);
                const postId = getCurrentEditorPostId();
                if (postId > 0) {
                    params.set('page_id', String(postId));
                }

                apiFetch({ path: config.restPath + '?' + params.toString() })
                    .then(function (response) {
                        if (seq !== requestSeq.current) {
                            return;
                        }
                        const items = response && Array.isArray(response.suggestions)
                            ? response.suggestions.slice()
                            : [];
                        localDates.forEach(function (localDate) {
                            if (!items.some(function (item) {
                                return item.kind === 'date' && item.id === localDate.id && (!localDate.hint || (item.hint || '') === localDate.hint);
                            })) {
                                items.push(localDate);
                            }
                        });
                        setSuggestions(items);
                        setActiveIndex(0);
                        setLoading(false);
                    })
                    .catch(function () {
                        if (seq !== requestSeq.current) {
                            return;
                        }
                        setSuggestions(localDates);
                        setActiveIndex(0);
                        setLoading(false);
                    });
            }, 120);

            return function () {
                window.clearTimeout(timer);
            };
        }, [isOpen, activeQuery]);

        const closePicker = useCallback(function () {
            setToolbarOpen(false);
            setManualQuery('');
            if (triggerKey) {
                setDismissedTriggerKey(triggerKey);
            }
        }, [triggerKey]);

        const selectSuggestion = useCallback(function (suggestion) {
            if (!suggestion) {
                return;
            }
            const nextValue = insertMentionIntoValue(value, suggestion, isTriggerOpen ? trigger : null);
            onChange(nextValue);
            setToolbarOpen(false);
            setManualQuery('');
            setDismissedTriggerKey(null);
        }, [value, onChange, isTriggerOpen, trigger]);

        const handleKeyDown = useCallback(function (event) {
            if (!isOpen) {
                return;
            }

            if (event.key === 'ArrowDown') {
                if (suggestions.length > 0) {
                    event.preventDefault();
                    setActiveIndex(function (idx) {
                        return (idx + 1) % suggestions.length;
                    });
                }
            } else if (event.key === 'ArrowUp') {
                if (suggestions.length > 0) {
                    event.preventDefault();
                    setActiveIndex(function (idx) {
                        return (idx - 1 + suggestions.length) % suggestions.length;
                    });
                }
            } else if (event.key === 'Enter') {
                if (suggestions.length > 0) {
                    event.preventDefault();
                    selectSuggestion(suggestions[activeIndex] || suggestions[0]);
                }
            } else if (event.key === 'Escape') {
                event.preventDefault();
                closePicker();
            }
        }, [isOpen, suggestions, activeIndex, selectSuggestion, closePicker]);

        useEffect(function () {
            if (!isTriggerOpen || !contentRef || !contentRef.current) {
                return;
            }
            const node = contentRef.current;
            node.addEventListener('keydown', handleKeyDown, true);
            return function () {
                node.removeEventListener('keydown', handleKeyDown, true);
            };
        }, [isTriggerOpen, contentRef, handleKeyDown]);

        return el(
            Fragment,
            null,
            el(RichTextToolbarButton, {
                icon: 'admin-users',
                title: __('Mention person, page or date', 'wp-mem'),
                isActive: Boolean(isActive || toolbarOpen),
                onClick: function () {
                    setToolbarOpen(function (prev) { return !prev; });
                },
            }),
            isOpen && el(
                Popover,
                {
                    position: 'bottom right',
                    focusOnMount: toolbarOpen ? 'firstElement' : false,
                    onClose: closePicker,
                    anchor: contentRef && contentRef.current ? contentRef.current : undefined,
                },
                el(
                    'div',
                    {
                        className: 'wp-mem-mention-popover__content',
                        onKeyDown: toolbarOpen ? handleKeyDown : undefined,
                    },
                    toolbarOpen && el(SearchControl, {
                        __nextHasNoMarginBottom: true,
                        __next40pxDefaultSize: true,
                        value: manualQuery,
                        placeholder: __('Search person, page, or date (e.g. tomorrow)…', 'wp-mem'),
                        label: __('Search person, page, or date', 'wp-mem'),
                        onChange: setManualQuery,
                    }),
                    loading && suggestions.length === 0
                        ? el(Spinner)
                        : suggestions.length === 0
                            ? el('p', null, __('No matching mentions.', 'wp-mem'))
                            : el(
                                'ul',
                                {
                                    className: 'wp-mem-mention-popover__list',
                                    role: 'listbox',
                                    'aria-label': __('Inline mention suggestions', 'wp-mem'),
                                },
                                suggestions.map(function (item, idx) {
                                    const selected = idx === activeIndex;
                                    const shortcut = item.kind === 'date' && item.hint
                                        ? item.hint + ' · ' + kindLabel(item.kind)
                                        : kindLabel(item.kind);
                                    return el(
                                        'li',
                                        { key: item.kind + ':' + String(item.id) + ':' + String(item.hint || ''), role: 'presentation' },
                                        el(
                                            MenuItem,
                                            {
                                                shortcut: shortcut,
                                                isPressed: selected,
                                                role: 'option',
                                                'aria-selected': selected ? 'true' : 'false',
                                                onMouseDown: function (event) {
                                                    event.preventDefault();
                                                },
                                                onClick: function () {
                                                    selectSuggestion(item);
                                                },
                                            },
                                            item.label
                                        )
                                    );
                                })
                            )
                )
            )
        );
    }

    registerFormatType(FORMAT_PERSON, {
        title: __('Person mention', 'wp-mem'),
        tagName: 'span',
        className: 'wp-mem-mention--person',
        attributes: {
            'data-wp-mem-mention-kind': 'data-wp-mem-mention-kind',
            'data-wp-mem-mention-id': 'data-wp-mem-mention-id',
        },
        edit: MentionPickerEdit,
    });

    registerFormatType(FORMAT_PAGE, {
        title: __('Page mention', 'wp-mem'),
        tagName: 'span',
        className: 'wp-mem-mention--page',
        attributes: {
            'data-wp-mem-mention-kind': 'data-wp-mem-mention-kind',
            'data-wp-mem-mention-id': 'data-wp-mem-mention-id',
        },
        edit: function () {
            return null;
        },
    });

    registerFormatType(FORMAT_DATE, {
        title: __('Date mention', 'wp-mem'),
        tagName: 'time',
        className: 'wp-mem-mention--date',
        attributes: {
            'data-wp-mem-mention-kind': 'data-wp-mem-mention-kind',
            'data-wp-mem-mention-id': 'data-wp-mem-mention-id',
            datetime: 'datetime',
        },
        edit: function () {
            return null;
        },
    });
})(window.wp);
