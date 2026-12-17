( function () {
	var DEFAULT_LINKABLE_BLOCKS = [
		'core/paragraph',
		'core/heading',
		'core/list',
		'core/quote',
		'core/code',
		'core/preformatted',
		'core/pullquote',
		'core/table',
		'core/image',
		'core/group',
		'core/details',
	];

	function getLinkableBlocks() {
		if (
			window.wpMemBlockAnchors &&
			Array.isArray( window.wpMemBlockAnchors.linkableBlocks ) &&
			window.wpMemBlockAnchors.linkableBlocks.length > 0
		) {
			return window.wpMemBlockAnchors.linkableBlocks;
		}
		return DEFAULT_LINKABLE_BLOCKS;
	}

	function generateBlockId() {
		if ( window.crypto && typeof window.crypto.getRandomValues === 'function' ) {
			var bytes = new Uint8Array( 5 );
			window.crypto.getRandomValues( bytes );
			var hex = Array.from( bytes, function ( b ) {
				return b.toString( 16 ).padStart( 2, '0' );
			} ).join( '' );
			return 'b-' + hex;
		}
		return 'b-' + Math.random().toString( 36 ).slice( 2, 12 );
	}

	function resolveAnchor( attributes ) {
		if ( attributes && typeof attributes.anchor === 'string' && attributes.anchor.trim() !== '' ) {
			return attributes.anchor.trim();
		}
		if ( attributes && typeof attributes.wpMemBlockId === 'string' && attributes.wpMemBlockId.trim() !== '' ) {
			return 'block-' + attributes.wpMemBlockId.trim();
		}
		return '';
	}

	function copyTextToClipboard( text ) {
		if ( navigator.clipboard && typeof navigator.clipboard.writeText === 'function' ) {
			return navigator.clipboard.writeText( text );
		}

		return new Promise( function ( resolve, reject ) {
			try {
				var textarea = document.createElement( 'textarea' );
				textarea.value = text;
				textarea.setAttribute( 'readonly', '' );
				textarea.style.position = 'fixed';
				textarea.style.opacity = '0';
				document.body.appendChild( textarea );
				textarea.select();
				var ok = document.execCommand( 'copy' );
				document.body.removeChild( textarea );
				if ( ok ) {
					resolve();
				} else {
					reject( new Error( 'copy_failed' ) );
				}
			} catch ( err ) {
				reject( err );
			}
		} );
	}

	// Frontend: resolve URL hash fragment after rendering and scroll to the target block.
	function scrollToHashTarget() {
		var rawHash = window.location.hash;
		if ( ! rawHash || rawHash.length < 2 ) {
			return;
		}

		var fragment = rawHash.slice( 1 );
		try {
			fragment = decodeURIComponent( fragment );
		} catch ( e ) {
			// Keep raw fragment if malformed.
		}

		var target = document.getElementById( fragment );
		if ( ! target ) {
			return;
		}

		var prefersReducedMotion =
			window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

		if ( typeof target.scrollIntoView === 'function' ) {
			target.scrollIntoView( {
				behavior: prefersReducedMotion ? 'auto' : 'smooth',
				block: 'start',
			} );
		}

		target.classList.add( 'wp-mem-block-target' );
		window.setTimeout( function () {
			target.classList.remove( 'wp-mem-block-target' );
		}, 2400 );
	}

	if ( typeof document !== 'undefined' ) {
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', scrollToHashTarget );
		} else {
			scrollToHashTarget();
		}
		window.addEventListener( 'hashchange', scrollToHashTarget );
	}

	// Block editor integration: persistent wpMemBlockId + "Copy link" block menu action.
	var wp = window.wp;
	if ( ! wp || ! wp.hooks || ! wp.compose || ! wp.element || ! wp.blockEditor || ! wp.data ) {
		return;
	}

	var addFilter = wp.hooks.addFilter;
	var createHigherOrderComponent = wp.compose.createHigherOrderComponent;
	var createElement = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useEffect = wp.element.useEffect;
	var BlockSettingsMenuControls = wp.blockEditor.BlockSettingsMenuControls;
	var MenuItem = wp.components && wp.components.MenuItem;
	var select = wp.data.select;
	var dispatch = wp.data.dispatch;
	var __ = wp.i18n ? wp.i18n.__ : function ( text ) {
		return text;
	};

	function hasEarlierBlockWithId( blocks, targetId, currentClientId, state ) {
		var tracker = state || { foundCurrent: false };
		for ( var i = 0; i < blocks.length; i++ ) {
			var block = blocks[ i ];
			if ( ! block ) {
				continue;
			}
			if ( block.clientId === currentClientId ) {
				tracker.foundCurrent = true;
				return false;
			}
			if ( block.attributes && block.attributes.wpMemBlockId === targetId ) {
				return true;
			}
			if ( Array.isArray( block.innerBlocks ) && block.innerBlocks.length > 0 ) {
				if ( hasEarlierBlockWithId( block.innerBlocks, targetId, currentClientId, tracker ) ) {
					return true;
				}
				if ( tracker.foundCurrent ) {
					return false;
				}
			}
		}
		return false;
	}

	function isLinkableBlock( name ) {
		return getLinkableBlocks().indexOf( name ) !== -1;
	}

	addFilter(
		'blocks.registerBlockType',
		'wp-mem/block-anchors/attributes',
		function ( settings, name ) {
			if ( ! isLinkableBlock( name ) ) {
				return settings;
			}

			var attributes = Object.assign( {}, settings.attributes, {
				wpMemBlockId: {
					type: 'string',
					default: '',
				},
			} );

			return Object.assign( {}, settings, { attributes: attributes } );
		}
	);

	var withCopyBlockLink = createHigherOrderComponent( function ( BlockEdit ) {
		return function ( props ) {
			if ( ! isLinkableBlock( props.name ) ) {
				return createElement( BlockEdit, props );
			}

			var currentBlockId = props.attributes ? props.attributes.wpMemBlockId : '';

			// Deduplicate copied wpMemBlockId values without mutating multi-selections
			// or inserting persistent undo steps during editing/input rules.
			// New blocks without an ID receive one on save (PHP) or on demand in Copy link.
			useEffect(
				function () {
					if ( ! currentBlockId ) {
						return;
					}
					var blockEditorStore = select( 'core/block-editor' );
					var allBlocks = blockEditorStore ? blockEditorStore.getBlocks() : [];
					if (
						allBlocks.length > 0 &&
						hasEarlierBlockWithId( allBlocks, currentBlockId, props.clientId )
					) {
						var blockEditorDispatch = dispatch( 'core/block-editor' );
						if ( blockEditorDispatch && typeof blockEditorDispatch.updateBlockAttributes === 'function' ) {
							if ( typeof blockEditorDispatch.__unstableMarkNextChangeAsNotPersistent === 'function' ) {
								blockEditorDispatch.__unstableMarkNextChangeAsNotPersistent();
							}
							blockEditorDispatch.updateBlockAttributes( props.clientId, {
								wpMemBlockId: generateBlockId(),
							} );
						}
					}
				},
				[ props.clientId, currentBlockId ]
			);

			function handleCopyLink() {
				var blockId = currentBlockId;
				var blockEditorStore = select( 'core/block-editor' );
				var allBlocks = blockEditorStore ? blockEditorStore.getBlocks() : [];
				var isDuplicate =
					Boolean( blockId ) &&
					allBlocks.length > 0 &&
					hasEarlierBlockWithId( allBlocks, blockId, props.clientId );
				if ( ! blockId || isDuplicate ) {
					blockId = generateBlockId();
					var blockEditorDispatch = dispatch( 'core/block-editor' );
					if ( blockEditorDispatch && typeof blockEditorDispatch.updateBlockAttributes === 'function' ) {
						blockEditorDispatch.updateBlockAttributes( props.clientId, {
							wpMemBlockId: blockId,
						} );
					} else {
						props.setAttributes( { wpMemBlockId: blockId } );
					}
				}

				var anchor = resolveAnchor(
					Object.assign( {}, props.attributes, { wpMemBlockId: blockId } )
				);

				var editorStore = select( 'core/editor' );
				var permalink = editorStore && typeof editorStore.getPermalink === 'function'
					? editorStore.getPermalink()
					: window.location.href.split( '#' )[ 0 ];

				var deepLink = ( permalink || '' ).split( '#' )[ 0 ] + '#' + anchor;
				var notices = dispatch( 'core/notices' );

				copyTextToClipboard( deepLink )
					.then( function () {
						if ( notices && notices.createInfoNotice ) {
							notices.createInfoNotice(
								__( 'Block link copied to clipboard.', 'wp-mem' ),
								{ type: 'snackbar', isDismissible: true }
							);
						}
					} )
					.catch( function () {
						if ( notices && notices.createErrorNotice ) {
							notices.createErrorNotice(
								__( 'Unable to copy block link.', 'wp-mem' ),
								{ type: 'snackbar', isDismissible: true }
							);
						}
					} );
			}

			return createElement(
				Fragment,
				null,
				createElement( BlockEdit, props ),
				BlockSettingsMenuControls && MenuItem
					? createElement(
							BlockSettingsMenuControls,
							null,
							function ( menuProps ) {
								var selectedIds = menuProps && menuProps.selectedClientIds;
								if (
									Array.isArray( selectedIds ) &&
									( selectedIds.length !== 1 || selectedIds[ 0 ] !== props.clientId )
								) {
									return null;
								}
								return createElement(
									MenuItem,
									{
										onClick: function () {
											handleCopyLink();
											if ( menuProps && typeof menuProps.onClose === 'function' ) {
												menuProps.onClose();
											}
										},
									},
									__( 'Copy link', 'wp-mem' )
								);
							}
					  )
					: null
			);
		};
	}, 'withCopyBlockLink' );

	addFilter( 'editor.BlockEdit', 'wp-mem/block-anchors/copy-link', withCopyBlockLink );

	var withEditorBlockAnchor = createHigherOrderComponent( function ( BlockListBlock ) {
		return function ( props ) {
			if ( ! isLinkableBlock( props.name ) ) {
				return createElement( BlockListBlock, props );
			}

			var anchor = resolveAnchor( props.attributes );
			if ( ! anchor ) {
				return createElement( BlockListBlock, props );
			}

			var wrapperProps = Object.assign( {}, props.wrapperProps, {
				'data-wp-mem-anchor': anchor,
			} );

			if ( ! wrapperProps.id ) {
				wrapperProps.id = anchor;
			}

			return createElement(
				BlockListBlock,
				Object.assign( {}, props, { wrapperProps: wrapperProps } )
			);
		};
	}, 'withEditorBlockAnchor' );

	addFilter( 'editor.BlockListBlock', 'wp-mem/block-anchors/editor-target', withEditorBlockAnchor );
} )();
