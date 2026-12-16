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
        apiVersion: 2,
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

            var viewOptions = [{ label: 'Default saved view', value: '' }].concat(
                selectedDb && Array.isArray(selectedDb.views)
                    ? selectedDb.views.map(function (v) {
                          return { label: v.name + ' (' + (v.effectiveLayout || v.layout) + ')', value: v.id };
                      })
                    : [],
            );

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
                            });
                        },
                    }),
                    selectedDb
                        ? el(SelectControl, {
                              label: 'Saved view',
                              value: attributes.viewId || '',
                              options: viewOptions,
                              onChange: function (val) {
                                  setAttributes({ viewId: val || '' });
                              },
                          })
                        : null,
                    el(RangeControl, {
                        label: 'Rows per page',
                        value: attributes.perPage || 25,
                        min: 5,
                        max: 100,
                        onChange: function (val) {
                            setAttributes({ perPage: val || 25 });
                        },
                    }),
                ),
            );

            var selectedView =
                selectedDb && Array.isArray(selectedDb.views)
                    ? selectedDb.views.find(function (v) {
                          return v.id === attributes.viewId;
                      })
                    : null;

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
                            setAttributes({ databaseId: parseInt(val, 10) || 0, viewId: '' });
                        },
                    }),
                );
            } else {
                body = el(
                    Placeholder,
                    {
                        icon: 'database',
                        label: selectedDb.title,
                        instructions:
                            'Linked view: ' +
                            (selectedView ? selectedView.name : 'Default view') +
                            ' (' +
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
