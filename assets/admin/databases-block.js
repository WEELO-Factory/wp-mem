/**
 * Gutenberg block editor script for wp-mem/database (#43, #44).
 * Allows placing an embedded database or linked saved view inside any WordPress page
 * without copying records. Pure vanilla JS (no build step required).
 */
(function (wp) {
    if (!wp || !wp.blocks || !wp.element || !wp.blockEditor || !wp.components) {
        return;
    }

    var registerBlockType = wp.blocks.registerBlockType;
    var el = wp.element.createElement;
    var useState = wp.element.useState;
    var useEffect = wp.element.useEffect;
    var useBlockProps = wp.blockEditor.useBlockProps;
    var InspectorControls = wp.blockEditor.InspectorControls;
    var PanelBody = wp.components.PanelBody;
    var SelectControl = wp.components.SelectControl;
    var RangeControl = wp.components.RangeControl;
    var Placeholder = wp.components.Placeholder;
    var Spinner = wp.components.Spinner;
    var apiFetch = wp.apiFetch;

    registerBlockType('wp-mem/database', {
        apiVersion: 3,
        title: 'Workspace Database',
        icon: 'database',
        category: 'widgets',
        description: 'Embed a live wp-mem database or linked saved view inside this page.',
        attributes: {
            databaseId: { type: 'number', default: 0 },
            viewId: { type: 'string', default: '' },
            layout: { type: 'string', default: '' },
            perPage: { type: 'number', default: 25 },
        },
        edit: function EditDatabaseBlock(props) {
            var attributes = props.attributes;
            var setAttributes = props.setAttributes;
            var blockProps = useBlockProps({ className: 'wm-db-block-editor' });

            var dbState = useState([]);
            var databases = dbState[0];
            var setDatabases = dbState[1];

            var loadingState = useState(true);
            var loading = loadingState[0];
            var setLoading = loadingState[1];

            var errorState = useState('');
            var error = errorState[0];
            var setError = errorState[1];

            useEffect(function () {
                var active = true;
                if (!apiFetch) {
                    setLoading(false);
                    return undefined;
                }
                apiFetch({ path: '/wp-mem/v1/databases' })
                    .then(function (res) {
                        if (!active) {
                            return;
                        }
                        setDatabases(Array.isArray(res && res.databases) ? res.databases : []);
                        setLoading(false);
                    })
                    .catch(function (err) {
                        if (!active) {
                            return;
                        }
                        setError((err && err.message) || 'Could not load databases.');
                        setLoading(false);
                    });
                return function () {
                    active = false;
                };
            }, []);

            var selectedDb = databases.find(function (d) {
                return Number(d.id) === Number(attributes.databaseId);
            });

            var dbOptions = [{ label: '— Choose a database —', value: '0' }].concat(
                databases.map(function (d) {
                    return { label: d.title, value: String(d.id) };
                }),
            );

            var selectedView =
                selectedDb && Array.isArray(selectedDb.views)
                    ? selectedDb.views.find(function (v) {
                          return v.id === attributes.viewId;
                      })
                    : null;
            var viewUnavailable = Boolean(selectedDb && attributes.viewId && !selectedView);

            var viewOptions = (
                viewUnavailable
                    ? [{ label: '— Saved view unavailable —', value: attributes.viewId, disabled: true }]
                    : []
            )
                .concat([{ label: 'Default saved view', value: '', disabled: false }])
                .concat(
                    selectedDb && Array.isArray(selectedDb.views)
                        ? selectedDb.views.map(function (v) {
                              return {
                                  label: v.name + ' (' + (v.effectiveLayout || v.layout) + ')',
                                  value: v.id,
                                  disabled: false,
                              };
                          })
                        : [],
                );

            var fieldTypes =
                selectedDb && Array.isArray(selectedDb.fields)
                    ? selectedDb.fields.map(function (f) {
                          return f && f.type;
                      })
                    : [];
            var layoutOptions = [
                { label: 'Use saved view layout', value: '' },
                { label: 'Table', value: 'table' },
                { label: 'List', value: 'list' },
                { label: 'Gallery', value: 'grid' },
            ];
            if (fieldTypes.indexOf('status') !== -1) {
                layoutOptions.push({ label: 'Board', value: 'board' });
            }
            if (fieldTypes.indexOf('date') !== -1) {
                layoutOptions.push({ label: 'Calendar', value: 'calendar' });
            }

            var normalizedPerPage = Math.min(100, Math.max(1, parseInt(attributes.perPage, 10) || 25));

            var inspector = el(
                InspectorControls,
                null,
                el(
                    PanelBody,
                    { title: 'Linked Database View', initialOpen: true },
                    el(SelectControl, {
                        label: 'Source database',
                        value: String(attributes.databaseId || 0),
                        options: dbOptions,
                        onChange: function (val) {
                            setAttributes({
                                databaseId: parseInt(val, 10) || 0,
                                viewId: '',
                                layout: '',
                            });
                        },
                    }),
                    selectedDb
                        ? el(SelectControl, {
                              label: 'Saved view',
                              value: attributes.viewId || '',
                              options: viewOptions,
                              help: viewUnavailable
                                  ? 'The previously linked saved view is unavailable. Choose a replacement saved view.'
                                  : undefined,
                              onChange: function (val) {
                                  setAttributes({ viewId: val || '' });
                              },
                          })
                        : null,
                    selectedDb
                        ? el(SelectControl, {
                              label: 'Layout',
                              value: attributes.layout || '',
                              options: layoutOptions,
                              onChange: function (val) {
                                  setAttributes({ layout: val || '' });
                              },
                          })
                        : null,
                    el(RangeControl, {
                        label: 'Rows per page',
                        value: normalizedPerPage,
                        min: 1,
                        max: 100,
                        onChange: function (val) {
                            var parsed = parseInt(val, 10);
                            setAttributes({
                                perPage: Number.isFinite(parsed) ? Math.min(100, Math.max(1, parsed)) : 25,
                            });
                        },
                    }),
                ),
            );

            var body;
            if (loading) {
                body = el(Placeholder, { icon: 'database', label: 'Workspace Database' }, el(Spinner));
            } else if (error) {
                body = el(Placeholder, { icon: 'database', label: 'Workspace Database', instructions: error });
            } else if (!selectedDb) {
                body = el(
                    Placeholder,
                    {
                        icon: 'database',
                        label: 'Workspace Database',
                        instructions: 'Choose an existing database to embed a live linked view without copying records.',
                    },
                    el(SelectControl, {
                        label: 'Database',
                        value: String(attributes.databaseId || 0),
                        options: dbOptions,
                        onChange: function (val) {
                            setAttributes({ databaseId: parseInt(val, 10) || 0, viewId: '', layout: '' });
                        },
                    }),
                );
            } else {
                body = el(
                    Placeholder,
                    {
                        icon: 'database',
                        label: selectedDb.title,
                        instructions: viewUnavailable
                            ? 'Saved view unavailable. Choose a replacement saved view to restore this linked embed.'
                            : 'Linked view: ' +
                              (selectedView ? selectedView.name : 'Default view') +
                              (attributes.layout ? ' · Layout: ' + attributes.layout : '') +
                              ' · ' +
                              normalizedPerPage +
                              ' per page (' +
                              (selectedDb.recordCount || 0) +
                              ' accessible records). Removing this block leaves the source database intact.',
                    },
                    el(SelectControl, {
                        label: 'Saved view',
                        value: attributes.viewId || '',
                        options: viewOptions,
                        onChange: function (val) {
                            setAttributes({ viewId: val || '' });
                        },
                    }),
                );
            }

            return el('div', blockProps, inspector, body);
        },
        save: function () {
            // Dynamic server-rendered block with permission checks per viewer.
            return null;
        },
    });
})(window.wp);
