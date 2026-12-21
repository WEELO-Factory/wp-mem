/**
 * WordPress 7.2 Entity Action script module for one-action page duplication (#23).
 *
 * Registers "Duplicate page" in the native Page Actions menu while preserving
 * embedded workspace editor routing and independent copy metadata.
 */
function isEmbeddedEditor() {
	try {
		if ( window.wpMemEmbedConfig ) {
			return true;
		}
		return new URLSearchParams( window.location.search ).get( 'wp_mem_embed' ) === '1';
	} catch ( _err ) {
		return false;
	}
}

async function runDuplicate( postId ) {
	if ( typeof window.wpMemDuplicatePage === 'function' ) {
		return window.wpMemDuplicatePage( postId );
	}

	const wp = window.wp;
	if ( ! wp || ! wp.apiFetch ) {
		return null;
	}

	const __ = wp.i18n ? wp.i18n.__ : ( text ) => text;
	try {
		const response = await wp.apiFetch( {
			path: '/wp-mem/v1/pages/' + Number( postId ) + '/duplicate',
			method: 'POST',
		} );

		const copyId = response && Number( response.id );
		const embedded = isEmbeddedEditor();

		if ( embedded && copyId > 0 && window.parent && window.parent !== window ) {
			window.parent.postMessage(
				{
					type: 'wp-mem:editor',
					event: 'duplicated',
					postId: copyId,
					sourceId: Number( postId || 0 ),
					title: response.title || '',
					editUrl: response.embedEditUrl || response.editUrl || '',
					workspaceEditUrl: response.workspaceEditUrl || '',
				},
				window.location.origin
			);
			return response;
		}

		const destination = embedded
			? ( response && ( response.embedEditUrl || response.editUrl ) )
			: ( response && response.editUrl );

		if ( destination ) {
			window.location.assign( destination );
		}
		return response;
	} catch ( _err ) {
		const notices = wp.data && wp.data.dispatch ? wp.data.dispatch( 'core/notices' ) : null;
		if ( notices && typeof notices.createErrorNotice === 'function' ) {
			notices.createErrorNotice( __( 'Unable to duplicate this page.', 'wp-mem' ), {
				type: 'snackbar',
			} );
		}
		return null;
	}
}

const duplicatePageAction = {
	isEligible( post ) {
		return Boolean(
			post &&
			Number( post.id ) > 0 &&
			( ! post.type || post.type === 'page' ) &&
			post.status !== 'auto-draft' &&
			post.status !== 'trash'
		);
	},
	async callback( items ) {
		const item = Array.isArray( items ) ? items[ 0 ] : null;
		if ( ! item || ! item.id ) {
			return;
		}
		await runDuplicate( item.id );
	},
};

export default {
	'wp-mem-duplicate-page': duplicatePageAction,
};
