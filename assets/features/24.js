/**
 * Issue #24 / #491: Connect Gutenberg's `[[` link shortcut and LinkControl picker
 * to wp-mem's authenticated, workspace-permission-checked page lookup without
 * broadening public `/wp/v2/search`.
 */
( function ( wp ) {
	if ( ! wp || ! wp.apiFetch || ! wp.hooks || ! wp.element || ! wp.url ) {
		return;
	}

	var apiFetch = wp.apiFetch;
	var addFilter = wp.hooks.addFilter;
	var createElement = wp.element.createElement;
	var addQueryArgs = wp.url.addQueryArgs;

	function getCurrentSourcePostId() {
		try {
			if ( wp.data && typeof wp.data.select === 'function' ) {
				var editor = wp.data.select( 'core/editor' );
				if ( editor && typeof editor.getCurrentPostId === 'function' ) {
					var id = Number( editor.getCurrentPostId() || 0 );
					if ( Number.isInteger( id ) && id > 0 ) {
						return id;
					}
				}
			}
		} catch ( _err ) {
			// Ignore if core/editor store is not initialized.
		}
		return 0;
	}

	function parsePostSearchRequest( options ) {
		if ( ! options || typeof options !== 'object' ) {
			return null;
		}
		var method = String( options.method || 'GET' ).toUpperCase();
		if ( method !== 'GET' ) {
			return null;
		}
		var rawPath = typeof options.path === 'string' ? options.path : '';
		if ( ! rawPath ) {
			return null;
		}

		var normalized = rawPath.charAt( 0 ) === '/' ? rawPath : '/' + rawPath;
		var qIndex = normalized.indexOf( '?' );
		var route = qIndex === -1 ? normalized : normalized.slice( 0, qIndex );
		if ( route !== '/wp/v2/search' && route !== '/wp/v2/search/' ) {
			return null;
		}

		var params = new URLSearchParams( qIndex === -1 ? '' : normalized.slice( qIndex + 1 ) );
		var type = params.get( 'type' ) || 'post';
		if ( type !== 'post' ) {
			return null;
		}

		var rawSubtypes = params.getAll( 'subtype' ).concat( params.getAll( 'subtype[]' ) );
		var subtypes = [];
		for ( var i = 0; i < rawSubtypes.length; i += 1 ) {
			var parts = String( rawSubtypes[ i ] || '' ).split( ',' );
			for ( var j = 0; j < parts.length; j += 1 ) {
				var token = parts[ j ].trim();
				if ( token ) {
					subtypes.push( token );
				}
			}
		}

		var includesPages = subtypes.length === 0 || subtypes.indexOf( 'any' ) !== -1 || subtypes.indexOf( 'page' ) !== -1;
		if ( ! includesPages ) {
			return null;
		}

		var pagesOnly = subtypes.length > 0 && subtypes.every( function ( s ) {
			return s === 'page';
		} );

		var perPageRaw = Number( params.get( 'per_page' ) || 20 );
		var pageRaw = Number( params.get( 'page' ) || 1 );
		var excludeRaw = Number( params.get( 'exclude' ) || 0 );

		return {
			search: params.get( 'search' ) || '',
			perPage: Number.isFinite( perPageRaw ) && perPageRaw > 0 ? Math.min( 50, Math.floor( perPageRaw ) ) : 20,
			page: Number.isFinite( pageRaw ) && pageRaw > 0 ? Math.floor( pageRaw ) : 1,
			exclude: Number.isFinite( excludeRaw ) && excludeRaw > 0 ? Math.floor( excludeRaw ) : 0,
			pagesOnly: pagesOnly,
		};
	}

	function mapWorkspacePages( response ) {
		var pages = response && Array.isArray( response.pages ) ? response.pages : [];
		return pages.map( function ( item ) {
			return {
				id: Number( item.id ),
				title: String( item.title || '' ),
				url: String( item.url || '' ),
				type: 'post',
				subtype: 'page',
				wpMemCompletionLabel: String( item.completionLabel || item.title || '' ),
				wpMemStatus: String( item.status || '' ),
				wpMemVisibility: String( item.visibility || '' ),
			};
		} );
	}

	function mergeSearchResults( workspacePages, coreItems, perPage ) {
		var merged = [];
		var seen = {};

		for ( var i = 0; i < workspacePages.length; i += 1 ) {
			var pageItem = workspacePages[ i ];
			var pageKey = 'page:' + String( pageItem.id );
			if ( ! seen[ pageKey ] ) {
				seen[ pageKey ] = true;
				merged.push( pageItem );
			}
		}

		var extras = Array.isArray( coreItems ) ? coreItems : [];
		for ( var j = 0; j < extras.length; j += 1 ) {
			var entry = extras[ j ];
			if ( ! entry || typeof entry !== 'object' ) {
				continue;
			}
			// Workspace read checks are the single source of truth for all ordinary pages.
			if ( entry.subtype === 'page' ) {
				continue;
			}
			var key = String( entry.subtype || entry.type || 'post' ) + ':' + String( entry.id || '' );
			if ( ! seen[ key ] ) {
				seen[ key ] = true;
				merged.push( entry );
			}
		}

		return merged.slice( 0, perPage );
	}

	apiFetch.use( function ( options, next ) {
		var parsed = parsePostSearchRequest( options );
		if ( ! parsed ) {
			return next( options );
		}

		var queryArgs = {
			search: parsed.search,
			per_page: parsed.perPage,
			page: parsed.page,
		};
		if ( parsed.exclude > 0 ) {
			queryArgs.exclude = parsed.exclude;
		}
		var sourceId = getCurrentSourcePostId();
		if ( sourceId > 0 ) {
			queryArgs.source_id = sourceId;
		}

		var workspaceRequest = next( {
			path: addQueryArgs( '/wp-mem/v1/link-targets', queryArgs ),
			method: 'GET',
		} )
			.then( mapWorkspacePages )
			.catch( function () {
				return [];
			} );

		if ( parsed.pagesOnly ) {
			return workspaceRequest;
		}

		var coreRequest = next( options ).catch( function () {
			return [];
		} );

		return Promise.all( [ workspaceRequest, coreRequest ] ).then( function ( results ) {
			return mergeSearchResults( results[ 0 ], results[ 1 ], parsed.perPage );
		} );
	} );

	addFilter(
		'editor.Autocomplete.completers',
		'wp-mem/feature-24-link-completer',
		function ( completers ) {
			if ( ! Array.isArray( completers ) ) {
				return completers;
			}

			return completers.map( function ( completer ) {
				if ( ! completer || completer.name !== 'links' || completer.triggerPrefix !== '[[' ) {
					return completer;
				}

				var originalCompletion = completer.getOptionCompletion;
				var originalKeywords = completer.getOptionKeywords;

				return Object.assign( {}, completer, {
					getOptionKeywords: function ( item ) {
						var base = typeof originalKeywords === 'function' ? originalKeywords( item ) : [];
						var title = item && typeof item.title === 'string' ? item.title.trim() : '';
						if ( title && base.indexOf( title ) === -1 ) {
							return [ title ].concat( base );
						}
						return base;
					},
					getOptionCompletion: function ( item ) {
						if ( item && item.subtype === 'page' && item.id ) {
							var label = item.wpMemCompletionLabel || item.title || '';
							return createElement(
								'a',
								{
									href: item.url,
									'data-type': 'page',
									'data-id': String( item.id ),
								},
								label
							);
						}
						return typeof originalCompletion === 'function'
							? originalCompletion( item )
							: createElement( 'a', { href: item.url }, item.title );
					},
				} );
			} );
		},
		20
	);
} )( window.wp );
