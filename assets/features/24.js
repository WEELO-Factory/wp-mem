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

	function parseExcludeIds( params ) {
		var rawValues = params.getAll( 'exclude' ).concat( params.getAll( 'exclude[]' ) );
		var ids = [];
		var seen = {};
		for ( var i = 0; i < rawValues.length; i += 1 ) {
			var parts = String( rawValues[ i ] || '' ).split( ',' );
			for ( var j = 0; j < parts.length; j += 1 ) {
				var num = Number( parts[ j ].trim() );
				if ( Number.isInteger( num ) && num > 0 && ! seen[ num ] ) {
					seen[ num ] = true;
					ids.push( num );
				}
			}
		}
		return ids;
	}

	function parsePostSearchRequest( options ) {
		if ( ! options || typeof options !== 'object' ) {
			return null;
		}
		if ( options.parse === false ) {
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

		return {
			search: params.get( 'search' ) || '',
			perPage: Number.isFinite( perPageRaw ) && perPageRaw > 0 ? Math.min( 50, Math.floor( perPageRaw ) ) : 20,
			page: Number.isFinite( pageRaw ) && pageRaw > 0 ? Math.floor( pageRaw ) : 1,
			excludeIds: parseExcludeIds( params ),
			pagesOnly: pagesOnly,
		};
	}

	function isAbortError( error, signal ) {
		if ( signal && signal.aborted ) {
			return true;
		}
		if ( ! error || typeof error !== 'object' ) {
			return false;
		}
		return error.name === 'AbortError' || error.code === 'abort_error';
	}

	function isDenialError( error ) {
		if ( ! error || typeof error !== 'object' ) {
			return false;
		}
		var status = Number( ( error.data && error.data.status ) || error.status || 0 );
		if ( status === 401 || status === 403 ) {
			return true;
		}
		return error.code === 'wp_mem_link_targets_unauthorized' || error.code === 'rest_forbidden';
	}

	function buildExcludeLookup( excludeIds ) {
		var map = {};
		if ( Array.isArray( excludeIds ) ) {
			for ( var i = 0; i < excludeIds.length; i += 1 ) {
				map[ String( excludeIds[ i ] ) ] = true;
			}
		}
		return map;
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

	function filterValidCoreItems( items, excludeMap, keepPages ) {
		var list = Array.isArray( items ) ? items : [];
		var out = [];
		var seen = {};
		for ( var i = 0; i < list.length; i += 1 ) {
			var entry = list[ i ];
			if ( ! entry || typeof entry !== 'object' ) {
				continue;
			}
			var idKey = String( entry.id || '' );
			if ( idKey && excludeMap[ idKey ] ) {
				continue;
			}
			if ( ! keepPages && entry.subtype === 'page' ) {
				continue;
			}
			var dedupKey = String( entry.subtype || entry.type || 'post' ) + ':' + idKey;
			if ( ! seen[ dedupKey ] ) {
				seen[ dedupKey ] = true;
				out.push( entry );
			}
		}
		return out;
	}

	function mergeBalancedResults( pages, nonPages, perPage ) {
		var limit = Math.max( 0, perPage );
		if ( limit === 0 ) {
			return [];
		}
		if ( pages.length === 0 ) {
			return nonPages.slice( 0, limit );
		}
		if ( nonPages.length === 0 ) {
			return pages.slice( 0, limit );
		}

		// Interleave workspace pages and non-page core results so neither group
		// crowds out the other within perPage.
		var merged = [];
		var pageIdx = 0;
		var nonPageIdx = 0;
		while ( merged.length < limit && ( pageIdx < pages.length || nonPageIdx < nonPages.length ) ) {
			if ( pageIdx < pages.length && merged.length < limit ) {
				merged.push( pages[ pageIdx ] );
				pageIdx += 1;
			}
			if ( nonPageIdx < nonPages.length && merged.length < limit ) {
				merged.push( nonPages[ nonPageIdx ] );
				nonPageIdx += 1;
			}
		}
		return merged;
	}

	function combineMixedResults( workspaceOutcome, coreItems, perPage, excludeIds ) {
		var excludeMap = buildExcludeLookup( excludeIds );

		// When the workspace lookup failed (e.g. 5xx or network error), preserve core's
		// safe public results (including public pages) rather than dropping them.
		if ( workspaceOutcome.status === 'failed' ) {
			return filterValidCoreItems( coreItems, excludeMap, true ).slice( 0, perPage );
		}

		// When the workspace lookup succeeded (authoritative, including empty results due to
		// password locks or permissions) or explicitly denied access (401/403), workspace
		// read checks remain authoritative for pages while non-page items stay intact.
		var pages = [];
		var seenPages = {};
		if ( workspaceOutcome.status === 'ok' && Array.isArray( workspaceOutcome.items ) ) {
			for ( var i = 0; i < workspaceOutcome.items.length; i += 1 ) {
				var item = workspaceOutcome.items[ i ];
				var key = String( item && item.id ? item.id : '' );
				if ( ! key || excludeMap[ key ] || seenPages[ key ] ) {
					continue;
				}
				seenPages[ key ] = true;
				pages.push( item );
			}
		}

		var nonPages = filterValidCoreItems( coreItems, excludeMap, false );
		return mergeBalancedResults( pages, nonPages, perPage );
	}

	apiFetch.use( function ( options, next ) {
		var parsed = parsePostSearchRequest( options );
		if ( ! parsed ) {
			return next( options );
		}

		var signal = options.signal;
		var queryArgs = {
			search: parsed.search,
			per_page: parsed.perPage,
			page: parsed.page,
		};
		if ( parsed.excludeIds.length > 0 ) {
			queryArgs.exclude = parsed.excludeIds.join( ',' );
		}
		var sourceId = getCurrentSourcePostId();
		if ( sourceId > 0 ) {
			queryArgs.source_id = sourceId;
		}

		var workspaceOptions = {
			path: addQueryArgs( '/wp-mem/v1/link-targets', queryArgs ),
			method: 'GET',
		};
		if ( signal ) {
			workspaceOptions.signal = signal;
		}

		var workspaceRequest = Promise.resolve()
			.then( function () {
				return next( workspaceOptions );
			} )
			.then( function ( response ) {
				if ( ! response || typeof response !== 'object' || ! Array.isArray( response.pages ) ) {
					return {
						status: 'failed',
						items: [],
					};
				}
				return {
					status: 'ok',
					items: mapWorkspacePages( response ),
				};
			} )
			.catch( function ( error ) {
				if ( isAbortError( error, signal ) ) {
					throw error;
				}
				if ( isDenialError( error ) ) {
					return {
						status: 'denied',
						items: [],
					};
				}
				return {
					status: 'failed',
					items: [],
				};
			} );

		if ( parsed.pagesOnly ) {
			return workspaceRequest.then( function ( outcome ) {
				var excludeMap = buildExcludeLookup( parsed.excludeIds );
				if ( outcome.status === 'ok' ) {
					return outcome.items
						.filter( function ( item ) {
							return ! excludeMap[ String( item.id ) ];
						} )
						.slice( 0, parsed.perPage );
				}
				if ( outcome.status === 'denied' ) {
					return [];
				}
				// Transport/server failure: preserve safe core public page results.
				return Promise.resolve()
					.then( function () {
						return next( options );
					} )
					.then( function ( coreItems ) {
						return filterValidCoreItems( coreItems, excludeMap, true ).slice( 0, parsed.perPage );
					} )
					.catch( function ( error ) {
						if ( isAbortError( error, signal ) ) {
							throw error;
						}
						return [];
					} );
			} );
		}

		var coreRequest = Promise.resolve()
			.then( function () {
				return next( options );
			} )
			.catch( function ( error ) {
				if ( isAbortError( error, signal ) ) {
					throw error;
				}
				return [];
			} );

		return Promise.all( [ workspaceRequest, coreRequest ] ).then( function ( results ) {
			return combineMixedResults( results[ 0 ], results[ 1 ], parsed.perPage, parsed.excludeIds );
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
