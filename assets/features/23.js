{
	const wp = window.wp;
	if ( wp && wp.plugins && wp.element && wp.data && wp.apiFetch ) {

	let registerPlugin = wp.plugins.registerPlugin;
	let createElement = wp.element.createElement;
	let Fragment = wp.element.Fragment;
	let useState = wp.element.useState;
	let useSelect = wp.data.useSelect;
	let useDispatch = wp.data.useDispatch;
	let apiFetch = wp.apiFetch;
	let __ = wp.i18n ? wp.i18n.__ : function ( text ) {
		return text;
	};
	let Button = wp.components && wp.components.Button;
	let PluginMoreMenuItem =
		( wp.editor && wp.editor.PluginMoreMenuItem ) ||
		( wp.editPost && wp.editPost.PluginMoreMenuItem );
	let PluginPostStatusInfo =
		( wp.editor && wp.editor.PluginPostStatusInfo ) ||
		( wp.editPost && wp.editPost.PluginPostStatusInfo );
	let useCommand = wp.commands && wp.commands.useCommand;

	const checkEmbeddedEditor = function checkEmbeddedEditor() {
		var helpers = window.wpMemHelpers;
		return Boolean( helpers && typeof helpers.isEmbeddedEditor === 'function' && helpers.isEmbeddedEditor( window ) );
	};

	const openDuplicatedCopy = function openDuplicatedCopy( response, sourceId ) {
		var helpers;
		var copyId = response && Number( response.id );
		var embedded = checkEmbeddedEditor();

		if ( embedded && copyId > 0 && window.parent && window.parent !== window ) {
			helpers = window.wpMemHelpers;
			if ( helpers && typeof helpers.postToParent === 'function' ) {
				helpers.postToParent(
					{
						type: 'wp-mem:editor',
						event: 'duplicated',
						postId: copyId,
						sourceId: Number( sourceId || 0 ),
						title: response.title || '',
						editUrl: response.embedEditUrl || response.editUrl || '',
						workspaceEditUrl: response.workspaceEditUrl || '',
					},
					window.location.origin
				);
			}
			return true;
		}

		var destination = embedded
			? ( response && ( response.embedEditUrl || response.editUrl ) )
			: ( response && response.editUrl );

		if ( destination ) {
			window.location.assign( destination );
			return true;
		}

		return false;
	};

	const duplicatePageById = function duplicatePageById( postId, callbacks ) {
		var id = Number( postId );
		if ( ! id || id <= 0 ) {
			return Promise.resolve( null );
		}

		return apiFetch( {
			path: '/wp-mem/v1/pages/' + id + '/duplicate',
			method: 'POST',
		} )
			.then( function ( response ) {
				openDuplicatedCopy( response, id );
				if ( callbacks && typeof callbacks.onDone === 'function' ) {
					callbacks.onDone( response );
				}
				return response;
			} )
			.catch( function ( err ) {
				var notices;
				if ( callbacks && typeof callbacks.onError === 'function' ) {
					callbacks.onError( err );
				} else {
					notices = wp.data && wp.data.dispatch ? wp.data.dispatch( 'core/notices' ) : null;
					if ( notices && typeof notices.createErrorNotice === 'function' ) {
						notices.createErrorNotice(
							__( 'Unable to duplicate this page.', 'wp-mem' ),
							{ type: 'snackbar' }
						);
					}
				}
				return null;
			} );
	};

	// Shared entry point used by both the editor plugin slots and the WP 7.2 Page Actions module.
	window.wpMemDuplicatePage = duplicatePageById;

	const DuplicatePageCommand = function DuplicatePageCommand( props ) {
		useCommand( {
			name: 'wp-mem/duplicate-page',
			label: __( 'Duplicate page', 'wp-mem' ),
			callback: function ( ctx ) {
				if ( ctx && typeof ctx.close === 'function' ) {
					ctx.close();
				}
				props.onDuplicate();
			},
		} );
		return null;
	};

	const DuplicatePageAction = function DuplicatePageAction() {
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

			duplicatePageById( postInfo.postId, {
				onDone: function () {
					if ( checkEmbeddedEditor() ) {
						setIsDuplicating( false );
					}
				},
				onError: function () {
					setIsDuplicating( false );
					if ( noticesDispatch && noticesDispatch.createErrorNotice ) {
						noticesDispatch.createErrorNotice(
							__( 'Unable to duplicate this page.', 'wp-mem' ),
							{ type: 'snackbar' }
						);
					}
				},
			} );
		}

		var label = isDuplicating
			? __( 'Duplicating page…', 'wp-mem' )
			: __( 'Duplicate page', 'wp-mem' );

		var children = [];

		if ( typeof useCommand === 'function' ) {
			children.push(
				createElement( DuplicatePageCommand, {
					key: 'command',
					onDuplicate: handleDuplicate,
				} )
			);
		}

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
	};

	registerPlugin( 'wp-mem-duplicate-page', {
		render: DuplicatePageAction,
	} );
	}
}
