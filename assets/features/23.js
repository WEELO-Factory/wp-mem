( function ( wp ) {
	if ( ! wp || ! wp.plugins || ! wp.element || ! wp.data || ! wp.apiFetch ) {
		return;
	}

	var registerPlugin = wp.plugins.registerPlugin;
	var createElement = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var useSelect = wp.data.useSelect;
	var useDispatch = wp.data.useDispatch;
	var apiFetch = wp.apiFetch;
	var __ = wp.i18n ? wp.i18n.__ : function ( text ) {
		return text;
	};
	var Button = wp.components && wp.components.Button;
	var PluginMoreMenuItem =
		( wp.editor && wp.editor.PluginMoreMenuItem ) ||
		( wp.editPost && wp.editPost.PluginMoreMenuItem );
	var PluginPostStatusInfo =
		( wp.editor && wp.editor.PluginPostStatusInfo ) ||
		( wp.editPost && wp.editPost.PluginPostStatusInfo );

	function DuplicatePageAction() {
		var state = useState( false );
		var isDuplicating = state[ 0 ];
		var setIsDuplicating = state[ 1 ];

		var postInfo = useSelect( function ( select ) {
			var editor = select( 'core/editor' );
			if ( ! editor ) {
				return null;
			}
			return {
				postId: editor.getCurrentPostId(),
				postType: editor.getCurrentPostType(),
				status: editor.getCurrentPostAttribute( 'status' ),
			};
		}, [] );

		var noticesDispatch = useDispatch( 'core/notices' );

		if (
			! postInfo ||
			postInfo.postType !== 'page' ||
			! postInfo.postId ||
			postInfo.status === 'auto-draft' ||
			postInfo.status === 'trash'
		) {
			return null;
		}

		function handleDuplicate() {
			if ( isDuplicating ) {
				return;
			}

			setIsDuplicating( true );

			apiFetch( {
				path: '/wp-mem/v1/pages/' + postInfo.postId + '/duplicate',
				method: 'POST',
			} )
				.then( function ( response ) {
					if ( response && response.editUrl ) {
						window.location.assign( response.editUrl );
						return;
					}
					setIsDuplicating( false );
				} )
				.catch( function () {
					setIsDuplicating( false );
					if ( noticesDispatch && noticesDispatch.createErrorNotice ) {
						noticesDispatch.createErrorNotice(
							__( 'Unable to duplicate this page.', 'wp-mem' ),
							{ type: 'snackbar' }
						);
					}
				} );
		}

		var label = isDuplicating
			? __( 'Duplicating page…', 'wp-mem' )
			: __( 'Duplicate page', 'wp-mem' );

		var children = [];

		if ( PluginMoreMenuItem ) {
			children.push(
				createElement(
					PluginMoreMenuItem,
					{
						key: 'menu-item',
						onClick: handleDuplicate,
						disabled: isDuplicating,
					},
					label
				)
			);
		}

		if ( PluginPostStatusInfo && Button ) {
			children.push(
				createElement(
					PluginPostStatusInfo,
					{ key: 'status-info' },
					createElement(
						Button,
						{
							variant: 'secondary',
							onClick: handleDuplicate,
							disabled: isDuplicating,
							isBusy: isDuplicating,
						},
						label
					)
				)
			);
		}

		return createElement( Fragment, null, children );
	}

	registerPlugin( 'wp-mem-duplicate-page', {
		render: DuplicatePageAction,
	} );
} )( window.wp );
