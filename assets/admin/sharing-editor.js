/**
 * wp-mem embedded editor bridge (loaded ONLY on post.php/post-new.php?wp_mem_embed=1).
 *
 * Reports live block cursor position, selected quote for anchored editorial notes,
 * dirty-draft state (so stale server revisions never overwrite local edits), and
 * native WordPress core collaborative editing availability to the same-origin
 * parent wp-mem workspace frame.
 */
( function () {
	'use strict';

	if ( typeof window === 'undefined' || ! window.parent || window.parent === window ) {
		return;
	}

	const ORIGIN = window.location.origin;
	let lastSignature = '';
	let throttleTimer = null;
	let pendingPayload = null;

	function emitSharingEvent( type, data ) {
		const helpers = window.wpMemHelpers;
		if ( helpers && typeof helpers.postToParent === 'function' ) {
			helpers.postToParent(
				{
					source: 'wp-mem-sharing-editor',
					type: type,
					data: data || {},
				},
				ORIGIN
			);
		}
	}

	function detectNativeCollab( editorSelect ) {
		const hasWpSync = Boolean( window.wp && window.wp.sync );
		const hasLegacySelector = Boolean(
			editorSelect && typeof editorSelect.isCollaborativeEditingEnabled === 'function'
		);
		const hasPostSelector = Boolean(
			editorSelect && typeof editorSelect.isCollaborationEnabledForCurrentPost === 'function'
		);
		const hasExperimentalFlag = Boolean( window.__experimentalEnableRealTimeCollaboration );
		let active = false;
		if ( hasLegacySelector ) {
			try {
				active = Boolean( editorSelect.isCollaborativeEditingEnabled() );
			} catch ( _err ) {
				active = false;
			}
		} else if ( hasPostSelector ) {
			try {
				active = Boolean( editorSelect.isCollaborationEnabledForCurrentPost() );
			} catch ( _err ) {
				active = false;
			}
		} else if ( hasExperimentalFlag ) {
			active = true;
		}
		return {
			supported: hasWpSync || hasLegacySelector || hasPostSelector || hasExperimentalFlag,
			active: active,
		};
	}

	function formatBlockLabel( block, index ) {
		if ( ! block ) {
			return '';
		}
		const rawName = String( block.name || 'core/paragraph' ).replace( /^core\//, '' );
		const pretty = rawName.charAt( 0 ).toUpperCase() + rawName.slice( 1 ).replace( /-/g, ' ' );
		return index >= 0 ? 'Block ' + ( index + 1 ) + ' · ' + pretty : pretty;
	}

	function getEditorCanvasDocument() {
		try {
			const frame = document.querySelector( 'iframe[name="editor-canvas"]' );
			return frame && frame.contentDocument ? frame.contentDocument : null;
		} catch ( _err ) {
			return null;
		}
	}

	function readCurrentSelectionContext() {
		try {
			const canvasDoc = getEditorCanvasDocument();
			const windows = [ canvasDoc && canvasDoc.defaultView, window ].filter( Boolean );
			for ( let i = 0; i < windows.length; i++ ) {
				const win = windows[ i ];
				const sel = win.getSelection ? win.getSelection() : null;
				if ( ! sel || sel.isCollapsed || ! sel.rangeCount ) {
					continue;
				}
				const text = String( sel.toString() || '' ).replace( /[\s\u00A0]+/g, ' ' ).trim();
				if ( ! text ) {
					continue;
				}
				const quote = text.length > 240 ? text.slice( 0, 240 ) : text;
				let prefix = '';
				let suffix = '';
				try {
					const range = sel.getRangeAt( 0 );
					const el =
						range.startContainer.nodeType === 3
							? range.startContainer.parentElement
							: range.startContainer;
					const block = el && el.closest ? el.closest( '[data-block]' ) : null;
					if ( block ) {
						const doc = block.ownerDocument;
						const preRange = doc.createRange();
						preRange.selectNodeContents( block );
						preRange.setEnd( range.startContainer, range.startOffset );
						const rawPre = preRange.toString().replace( /[\s\u00A0]+/g, ' ' ).replace( /^ +/, '' );
						prefix = rawPre.length > 64 ? rawPre.slice( rawPre.length - 64 ) : rawPre;

						const postRange = doc.createRange();
						postRange.selectNodeContents( block );
						postRange.setStart( range.endContainer, range.endOffset );
						const rawPost = postRange.toString().replace( /[\s\u00A0]+/g, ' ' ).replace( / +$/, '' );
						suffix = rawPost.length > 64 ? rawPost.slice( 0, 64 ) : rawPost;
					}
				} catch ( _ctxErr ) {
					prefix = '';
					suffix = '';
				}
				return { quote: quote, prefix: prefix, suffix: suffix };
			}
		} catch ( _err ) {
			return { quote: '', prefix: '', suffix: '' };
		}
		return { quote: '', prefix: '', suffix: '' };
	}

	function collectState() {
		const wpData = window.wp && window.wp.data;
		if ( ! wpData || typeof wpData.select !== 'function' ) {
			return null;
		}

		const editorSelect = wpData.select( 'core/editor' );
		const blockSelect = wpData.select( 'core/block-editor' );
		if ( ! editorSelect ) {
			return null;
		}

		const postId = typeof editorSelect.getCurrentPostId === 'function' ? Number( editorSelect.getCurrentPostId() || 0 ) : 0;
		const isDirty = typeof editorSelect.isEditedPostDirty === 'function' ? Boolean( editorSelect.isEditedPostDirty() ) : false;
		const isSaving = typeof editorSelect.isSavingPost === 'function' ? Boolean( editorSelect.isSavingPost() ) : false;
		const isAutosaving = typeof editorSelect.isAutosavingPost === 'function' ? Boolean( editorSelect.isAutosavingPost() ) : false;

		let blockId = '';
		let blockLabel = '';
		let selection = null;

		if ( blockSelect ) {
			if ( typeof blockSelect.getSelectedBlockClientId === 'function' ) {
				blockId = String( blockSelect.getSelectedBlockClientId() || '' );
			}
			if ( blockId && typeof blockSelect.getBlock === 'function' ) {
				const block = blockSelect.getBlock( blockId );
				const index = typeof blockSelect.getBlockIndex === 'function' ? blockSelect.getBlockIndex( blockId ) : -1;
				blockLabel = formatBlockLabel( block, index );
			}
			if ( typeof blockSelect.getSelectionStart === 'function' && typeof blockSelect.getSelectionEnd === 'function' ) {
				const start = blockSelect.getSelectionStart();
				const end = blockSelect.getSelectionEnd();
				if ( start && end && typeof start.offset === 'number' && typeof end.offset === 'number' ) {
					selection = {
						start: Math.min( start.offset, end.offset ),
						end: Math.max( start.offset, end.offset ),
					};
				}
			}
		}

		const selCtx = readCurrentSelectionContext();

		return {
			postId: postId,
			isDirty: isDirty,
			isSaving: isSaving && ! isAutosaving,
			blockId: blockId,
			blockLabel: blockLabel,
			selection: selection,
			selectedQuote: selCtx.quote,
			selectedPrefix: selCtx.prefix,
			selectedSuffix: selCtx.suffix,
			nativeCollab: detectNativeCollab( editorSelect ),
		};
	}

	function flushState() {
		throttleTimer = null;
		if ( ! pendingPayload ) {
			return;
		}
		const payload = pendingPayload;
		pendingPayload = null;
		emitSharingEvent( 'editor-state', payload );
	}

	function onEditorChange() {
		const state = collectState();
		if ( ! state || ! state.postId ) {
			return;
		}
		const sig = JSON.stringify( [
			state.postId,
			state.isDirty,
			state.isSaving,
			state.blockId,
			state.blockLabel,
			state.selection ? [ state.selection.start, state.selection.end ] : null,
			state.selectedQuote,
			state.selectedPrefix,
			state.selectedSuffix,
			state.nativeCollab.active,
		] );
		if ( sig === lastSignature ) {
			return;
		}
		lastSignature = sig;
		pendingPayload = state;
		if ( ! throttleTimer ) {
			throttleTimer = window.setTimeout( flushState, 250 );
		}
	}

	window.addEventListener( 'message', function ( event ) {
		if ( event.origin !== ORIGIN ) {
			return;
		}
		const msg = event.data;
		if ( ! msg || msg.source !== 'wp-mem-sharing-workspace' ) {
			return;
		}

		const wpData = window.wp && window.wp.data;
		if ( msg.type === 'focus-block' && msg.data ) {
			let blockId = String( msg.data.blockId || '' );
			if ( blockId && wpData && typeof wpData.dispatch === 'function' ) {
				const blockSelect = wpData.select( 'core/block-editor' );
				if ( 0 === blockId.indexOf( 'core-block:' ) && blockSelect && typeof blockSelect.getBlocks === 'function' ) {
					const pathParts = blockId.slice( 11 ).split( '.' ).map( Number );
					let list = blockSelect.getBlocks();
					let found = null;
					for ( let p = 0; p < pathParts.length; p++ ) {
						found = Array.isArray( list ) ? list[ pathParts[ p ] ] : null;
						if ( ! found ) break;
						list = found.innerBlocks || [];
					}
					if ( found && found.clientId ) {
						blockId = found.clientId;
					}
				}
				const blockDispatch = wpData.dispatch( 'core/block-editor' );
				if ( blockDispatch && typeof blockDispatch.selectBlock === 'function' ) {
					blockDispatch.selectBlock( blockId );
				}
				const safeId = blockId.replace( /[^a-zA-Z0-9_-]/g, '' );
				const canvasDoc = getEditorCanvasDocument();
				const el =
					document.querySelector( '[data-block="' + safeId + '"]' ) ||
					( canvasDoc && canvasDoc.querySelector( '[data-block="' + safeId + '"]' ) );
				if ( el && typeof el.scrollIntoView === 'function' ) {
					el.scrollIntoView( { behavior: 'smooth', block: 'center' } );
				}
			}
			return;
		}

		if ( msg.type === 'request-draft-snapshot' && wpData && typeof wpData.select === 'function' ) {
			const editorSelect = wpData.select( 'core/editor' );
			if ( editorSelect ) {
				const title = typeof editorSelect.getEditedPostAttribute === 'function'
					? String( editorSelect.getEditedPostAttribute( 'title' ) || '' )
					: '';
				const content = typeof editorSelect.getEditedPostContent === 'function'
					? String( editorSelect.getEditedPostContent() || '' )
					: '';
				const isDirty = typeof editorSelect.isEditedPostDirty === 'function'
					? Boolean( editorSelect.isEditedPostDirty() )
					: false;
				emitSharingEvent( 'draft-snapshot', {
					postId: typeof editorSelect.getCurrentPostId === 'function' ? Number( editorSelect.getCurrentPostId() || 0 ) : 0,
					title: title,
					content: content,
					isDirty: isDirty,
				} );
			}
			return;
		}

		if ( msg.type === 'apply-server-revision' && msg.data ) {
			if ( msg.data.reload ) {
				window.location.reload();
				return;
			}
			if ( wpData && typeof wpData.dispatch === 'function' ) {
				const editorDispatch = wpData.dispatch( 'core/editor' );
				if ( editorDispatch && typeof editorDispatch.editPost === 'function' ) {
					const edits = {};
					if ( typeof msg.data.title === 'string' ) {
						edits.title = msg.data.title;
					}
					if ( typeof msg.data.content === 'string' ) {
						edits.content = msg.data.content;
					}
					editorDispatch.editPost( edits );
				}
			}
		}
	} );

	document.addEventListener( 'selectionchange', function () {
		onEditorChange();
	} );

	function attachSubscriber() {
		if ( window.wp && window.wp.data && typeof window.wp.data.subscribe === 'function' ) {
			window.wp.data.subscribe( onEditorChange );
			onEditorChange();
			return true;
		}
		return false;
	}

	if ( ! attachSubscriber() ) {
		window.addEventListener( 'load', function () {
			attachSubscriber();
		} );
	}
} )();
