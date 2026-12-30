{
	const wp = window.wp;
	if ( wp && wp.plugins && wp.element && wp.data && wp.apiFetch ) {

	let registerPlugin = wp.plugins.registerPlugin;
	let createElement = wp.element.createElement;
	let useState = wp.element.useState;
	let useEffect = wp.element.useEffect;
	let useSelect = wp.data.useSelect;
	let apiFetch = wp.apiFetch;
	let Spinner = wp.components && wp.components.Spinner;
	let __ = wp.i18n ? wp.i18n.__ : function ( text ) {
		return text;
	};
	let PluginDocumentSettingPanel =
		( wp.editor && wp.editor.PluginDocumentSettingPanel ) ||
		( wp.editPost && wp.editPost.PluginDocumentSettingPanel );

	if ( PluginDocumentSettingPanel ) {

	const BacklinksPanel = function BacklinksPanel() {
		var itemsState = useState( [] );
		var backlinks = itemsState[ 0 ];
		var setBacklinks = itemsState[ 1 ];

		var loadingState = useState( false );
		var isLoading = loadingState[ 0 ];
		var setIsLoading = loadingState[ 1 ];

		var pageMeta = useSelect( function ( select ) {
			var editor = select( 'core/editor' );
			if ( ! editor ) {
				return null;
			}
			return {
				postId: editor.getCurrentPostId(),
				postType: editor.getCurrentPostType(),
				isSaving: editor.isSavingPost(),
				status: editor.getCurrentPostAttribute( 'status' ),
			};
		}, [] );

		var postId = pageMeta ? pageMeta.postId : 0;
		var postType = pageMeta ? pageMeta.postType : '';
		var isSaving = pageMeta ? pageMeta.isSaving : false;
		var status = pageMeta ? pageMeta.status : '';

		useEffect(
			function () {
				if ( ( postType !== 'page' && postType !== 'post' ) || ! postId || status === 'auto-draft' || isSaving ) {
					return undefined;
				}

				var cancelled = false;
				setIsLoading( true );

				apiFetch( {
					path: '/wp-mem/v1/pages/' + postId + '/backlinks',
				} )
					.then( function ( response ) {
						if ( cancelled ) {
							return;
						}
						setBacklinks( Array.isArray( response && response.backlinks ) ? response.backlinks : [] );
						setIsLoading( false );
					} )
					.catch( function () {
						if ( cancelled ) {
							return;
						}
						setBacklinks( [] );
						setIsLoading( false );
					} );

				return function () {
					cancelled = true;
				};
			},
			[ postId, postType, isSaving, status ]
		);

		if ( ( postType !== 'page' && postType !== 'post' ) || ! postId || status === 'auto-draft' ) {
			return null;
		}

		var body;
		if ( isLoading ) {
			body = Spinner ? createElement( Spinner, null ) : createElement( 'p', null, __( 'Loading backlinks…', 'wp-mem' ) );
		} else if ( backlinks.length === 0 ) {
			body = createElement( 'p', null, __( 'No visible pages link to this page yet.', 'wp-mem' ) );
		} else {
			body = createElement(
				'ul',
				{ className: 'wp-mem-backlinks-editor-list' },
				backlinks.map( function ( item ) {
					return createElement(
						'li',
						{ key: item.id },
						createElement(
							'a',
							{
								href: item.url,
								target: '_blank',
								rel: 'noopener noreferrer',
							},
							item.title
						)
					);
				} )
			);
		}

		return createElement(
			PluginDocumentSettingPanel,
			{
				name: 'wp-mem-backlinks-panel',
				title: __( 'Backlinks', 'wp-mem' ) + ( backlinks.length > 0 ? ' (' + backlinks.length + ')' : '' ),
			},
			body
		);
	};

	registerPlugin( 'wp-mem-page-backlinks', {
		render: BacklinksPanel,
	} );
	}
	}
}
