/**
 * Issue #65: WordPress 7.2 core Notes inline anchor preservation across resolve & reopen.
 *
 * Watches native `core/note` (`<mark class="wp-note" data-id="N">`) highlights in the
 * block editor. Persists a minimal quote + bounded surrounding context before core strips
 * the marker on resolve, and safely restores the native `<mark class="wp-note" data-id="N">`
 * highlight when a note is reopened ONLY if the quote uniquely resolves inside the owning
 * block. Never reattaches to unrelated or ambiguous words.
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.data || ! wp.richText ) {
		return;
	}

	const NOTE_FORMAT = 'core/note';
	const CONTEXT_LIMIT = 64;
	const WORD_CHAR_RE = /[\p{L}\p{N}_]/u;

	const knownAnchors = new Map();
	const persistedSignatures = new Map();
	const pendingTimers = new Map();
	const prevStatuses = new Map();
	const attemptedRestore = new Set();

	function normalizeSpaces( value ) {
		return String( value || '' ).replace( /[\s\u00A0]+/g, ' ' ).trim();
	}

	function normalizeContext( value, side ) {
		const collapsed = String( value || '' ).replace( /[\s\u00A0]+/g, ' ' );
		if ( side === 'prefix' ) {
			const trimmed = collapsed.replace( /^ +/, '' );
			return trimmed.length > CONTEXT_LIMIT ? trimmed.slice( trimmed.length - CONTEXT_LIMIT ) : trimmed;
		}
		const trimmed = collapsed.replace( / +$/, '' );
		return trimmed.length > CONTEXT_LIMIT ? trimmed.slice( 0, CONTEXT_LIMIT ) : trimmed;
	}

	function normalizeTypo( ch ) {
		if ( ch === '\u2018' || ch === '\u2019' ) return "'";
		if ( ch === '\u201C' || ch === '\u201D' ) return '"';
		return ch;
	}

	function findExactMatches( text, quote ) {
		const matches = [];
		let offset = 0;
		while ( offset <= text.length - quote.length ) {
			const idx = text.indexOf( quote, offset );
			if ( idx === -1 ) break;
			matches.push( { start: idx, end: idx + quote.length } );
			offset = idx + 1;
		}
		return matches;
	}

	function findNormalizedMatches( text, quote ) {
		const normQuote = normalizeSpaces( quote )
			.replace( /[\u2018\u2019]/g, "'" )
			.replace( /[\u201C\u201D]/g, '"' );
		if ( ! normQuote ) return [];

		let norm = '';
		const mapStart = [];
		const mapEnd = [];
		let i = 0;
		while ( i < text.length ) {
			if ( /[\s\u00A0]/.test( text[ i ] ) ) {
				const start = i;
				while ( i < text.length && /[\s\u00A0]/.test( text[ i ] ) ) i += 1;
				norm += ' ';
				mapStart.push( start );
				mapEnd.push( i );
				continue;
			}
			norm += normalizeTypo( text[ i ] );
			mapStart.push( i );
			mapEnd.push( i + 1 );
			i += 1;
		}

		const matches = [];
		let offset = 0;
		while ( offset <= norm.length - normQuote.length ) {
			const idx = norm.indexOf( normQuote, offset );
			if ( idx === -1 ) break;
			matches.push( {
				start: mapStart[ idx ],
				end: mapEnd[ idx + normQuote.length - 1 ],
			} );
			offset = idx + 1;
		}
		return matches;
	}

	function suffixScore( candidate, anchorPrefix ) {
		const maxLen = Math.min( candidate.length, anchorPrefix.length );
		let len = 0;
		while ( len < maxLen && candidate[ candidate.length - 1 - len ] === anchorPrefix[ anchorPrefix.length - 1 - len ] ) {
			len += 1;
		}
		if ( len === 0 ) return 0;
		let common = anchorPrefix.slice( anchorPrefix.length - len );
		const cHasWordBefore = candidate.length - len > 0 && WORD_CHAR_RE.test( candidate[ candidate.length - len - 1 ] );
		const aHasWordBefore = anchorPrefix.length - len > 0 && WORD_CHAR_RE.test( anchorPrefix[ anchorPrefix.length - len - 1 ] );
		if ( WORD_CHAR_RE.test( common[ 0 ] ) && cHasWordBefore && ( aHasWordBefore || len < CONTEXT_LIMIT ) ) {
			common = common.replace( /^[\p{L}\p{N}_]+/u, '' );
		}
		return /\S/.test( common ) ? common.length : 0;
	}

	function prefixScore( candidate, anchorSuffix ) {
		const maxLen = Math.min( candidate.length, anchorSuffix.length );
		let len = 0;
		while ( len < maxLen && candidate[ len ] === anchorSuffix[ len ] ) {
			len += 1;
		}
		if ( len === 0 ) return 0;
		let common = anchorSuffix.slice( 0, len );
		const cHasWordAfter = candidate.length > len && WORD_CHAR_RE.test( candidate[ len ] );
		const aHasWordAfter = anchorSuffix.length > len && WORD_CHAR_RE.test( anchorSuffix[ len ] );
		if ( WORD_CHAR_RE.test( common[ common.length - 1 ] ) && cHasWordAfter && ( aHasWordAfter || len < CONTEXT_LIMIT ) ) {
			common = common.replace( /[\p{L}\p{N}_]+$/u, '' );
		}
		return /\S/.test( common ) ? common.length : 0;
	}

	function resolveQuoteInText( text, anchor ) {
		const quote = normalizeSpaces( anchor && anchor.quote );
		if ( ! text || ! quote ) {
			return { status: 'orphaned', start: null, end: null };
		}
		let matches = findExactMatches( text, quote );
		if ( ! matches.length ) {
			matches = findNormalizedMatches( text, quote );
		}
		if ( ! matches.length ) {
			return { status: 'orphaned', start: null, end: null };
		}
		if ( matches.length === 1 ) {
			return { status: 'anchored', start: matches[ 0 ].start, end: matches[ 0 ].end };
		}

		const normPrefix = normalizeContext( anchor.prefix || '', 'prefix' )
			.replace( /[\u2018\u2019]/g, "'" )
			.replace( /[\u201C\u201D]/g, '"' );
		const normSuffix = normalizeContext( anchor.suffix || '', 'suffix' )
			.replace( /[\u2018\u2019]/g, "'" )
			.replace( /[\u201C\u201D]/g, '"' );

		let bestScore = 0;
		let best = [];
		for ( const cand of matches ) {
			let pScore = 0;
			if ( normPrefix ) {
				const before = text.slice( Math.max( 0, cand.start - CONTEXT_LIMIT * 2 ), cand.start );
				const normBefore = normalizeContext( before, 'prefix' )
					.replace( /[\u2018\u2019]/g, "'" )
					.replace( /[\u201C\u201D]/g, '"' );
				pScore = suffixScore( normBefore, normPrefix );
			}
			let sScore = 0;
			if ( normSuffix ) {
				const after = text.slice( cand.end, Math.min( text.length, cand.end + CONTEXT_LIMIT * 2 ) );
				const normAfter = normalizeContext( after, 'suffix' )
					.replace( /[\u2018\u2019]/g, "'" )
					.replace( /[\u201C\u201D]/g, '"' );
				sScore = prefixScore( normAfter, normSuffix );
			}
			const total = pScore + sScore;
			if ( total > bestScore ) {
				bestScore = total;
				best = [ cand ];
			} else if ( total === bestScore && total > 0 ) {
				best.push( cand );
			}
		}

		if ( bestScore > 0 && best.length === 1 ) {
			return { status: 'anchored', start: best[ 0 ].start, end: best[ 0 ].end };
		}
		return { status: 'ambiguous', start: null, end: null };
	}

	function flattenBlocks( blocks, parentPath ) {
		const out = [];
		if ( ! Array.isArray( blocks ) ) return out;
		for ( let i = 0; i < blocks.length; i++ ) {
			const block = blocks[ i ];
			if ( ! block ) continue;
			const path = parentPath ? parentPath + '.' + i : String( i );
			out.push( { block, index: i, path } );
			if ( Array.isArray( block.innerBlocks ) && block.innerBlocks.length ) {
				out.push( ...flattenBlocks( block.innerBlocks, path ) );
			}
		}
		return out;
	}

	function getRichTextValue( attrVal ) {
		if ( attrVal && typeof wp.richText.RichTextData === 'function' && attrVal instanceof wp.richText.RichTextData ) {
			return {
				isRichTextData: true,
				record: wp.richText.create( { html: attrVal } ),
			};
		}
		if ( typeof attrVal === 'string' ) {
			return {
				isRichTextData: false,
				record: wp.richText.create( { html: attrVal } ),
			};
		}
		return null;
	}

	function findNoteRangesInRecord( record ) {
		const ranges = new Map();
		const formats = record && Array.isArray( record.formats ) ? record.formats : [];
		for ( let i = 0; i < formats.length; i++ ) {
			const stack = formats[ i ];
			if ( ! Array.isArray( stack ) ) continue;
			for ( let j = 0; j < stack.length; j++ ) {
				const fmt = stack[ j ];
				if ( ! fmt || fmt.type !== NOTE_FORMAT || ! fmt.attributes ) continue;
				const rawId = String( fmt.attributes[ 'data-id' ] || '' );
				if ( ! /^[1-9]\d*$/.test( rawId ) ) continue;
				const id = Number( rawId );
				const existing = ranges.get( id );
				if ( ! existing ) {
					ranges.set( id, { start: i, end: i + 1 } );
				} else {
					existing.end = i + 1;
				}
			}
		}
		return ranges;
	}

	function blockHasNoteId( block, noteId ) {
		const raw = block && block.attributes && block.attributes.metadata && block.attributes.metadata.noteId;
		if ( raw === undefined || raw === null ) return false;
		if ( Array.isArray( raw ) ) {
			return raw.some( ( item ) => Number( item ) === Number( noteId ) );
		}
		return Number( raw ) === Number( noteId );
	}

	function persistAnchor( postId, noteId, anchor, immediate ) {
		if ( ! wp.apiFetch || ! postId || ! noteId || ! anchor || ! anchor.quote ) {
			return;
		}
		const sig = JSON.stringify( [
			anchor.quote,
			anchor.prefix || '',
			anchor.suffix || '',
			anchor.blockPath || '',
			anchor.attributeKey || 'content',
		] );
		if ( ! immediate && persistedSignatures.get( noteId ) === sig ) {
			return;
		}
		persistedSignatures.set( noteId, sig );
		if ( pendingTimers.has( noteId ) ) {
			window.clearTimeout( pendingTimers.get( noteId ) );
			pendingTimers.delete( noteId );
		}
		const sendNow = function () {
			pendingTimers.delete( noteId );
			wp.apiFetch( {
				path: '/wp-mem/v1/sharing/pages/' + postId + '/notes/note_core_' + noteId + '/anchor',
				method: 'POST',
				data: {
					quote: anchor.quote,
					prefix: anchor.prefix || '',
					suffix: anchor.suffix || '',
					blockPath: anchor.blockPath || '',
					blockIndex: Number( anchor.blockIndex || 0 ),
					blockName: anchor.blockName || '',
					attributeKey: anchor.attributeKey || 'content',
				},
			} ).catch( function () {
				// Best-effort snapshot; server save_post also captures live markers.
			} );
		};
		if ( immediate ) {
			sendNow();
		} else {
			pendingTimers.set( noteId, window.setTimeout( sendNow, 150 ) );
		}
	}

	function scanLiveBlockMarkers( postId, flatBlocks ) {
		for ( const entry of flatBlocks ) {
			const attrs = entry.block.attributes || {};
			for ( const key of Object.keys( attrs ) ) {
				const rawVal = attrs[ key ];
				if ( typeof rawVal === 'string' && rawVal.indexOf( 'wp-note' ) === -1 ) {
					continue;
				}
				const parsed = getRichTextValue( rawVal );
				if ( ! parsed ) continue;
				const ranges = findNoteRangesInRecord( parsed.record );
				for ( const [ noteId, range ] of ranges.entries() ) {
					const quote = normalizeSpaces( parsed.record.text.slice( range.start, range.end ) );
					if ( ! quote ) continue;
					const anchor = {
						quote: quote,
						prefix: normalizeContext( parsed.record.text.slice( Math.max( 0, range.start - CONTEXT_LIMIT * 2 ), range.start ), 'prefix' ),
						suffix: normalizeContext( parsed.record.text.slice( range.end, Math.min( parsed.record.text.length, range.end + CONTEXT_LIMIT * 2 ) ), 'suffix' ),
						blockPath: entry.path,
						blockIndex: entry.index,
						blockName: entry.block.name || '',
						attributeKey: key,
					};
					knownAnchors.set( noteId, anchor );
					persistAnchor( postId, noteId, anchor );
				}
			}
		}
	}

	function restoreNoteMarkerIfSafe( postId, noteId, fallbackAnchor ) {
		const blockSelect = wp.data.select( 'core/block-editor' );
		const blockDispatch = wp.data.dispatch( 'core/block-editor' );
		if ( ! blockSelect || ! blockDispatch || typeof blockDispatch.updateBlockAttributes !== 'function' ) {
			return;
		}

		const flatBlocks = flattenBlocks( blockSelect.getBlocks(), '' );
		const targetEntry = flatBlocks.find( ( entry ) => blockHasNoteId( entry.block, noteId ) );
		if ( ! targetEntry ) {
			return;
		}

		const anchor = knownAnchors.get( noteId ) || fallbackAnchor;
		if ( ! anchor || ! anchor.quote ) {
			return;
		}

		const attrs = targetEntry.block.attributes || {};
		const candidateKeys = [];
		if ( anchor.attributeKey && Object.prototype.hasOwnProperty.call( attrs, anchor.attributeKey ) ) {
			candidateKeys.push( anchor.attributeKey );
		}
		if ( Object.prototype.hasOwnProperty.call( attrs, 'content' ) && ! candidateKeys.includes( 'content' ) ) {
			candidateKeys.push( 'content' );
		}
		for ( const key of Object.keys( attrs ) ) {
			if ( ! candidateKeys.includes( key ) && key !== 'metadata' ) {
				candidateKeys.push( key );
			}
		}

		// Prefer existing live core marker whenever it already survives.
		for ( const key of candidateKeys ) {
			const parsed = getRichTextValue( attrs[ key ] );
			if ( parsed && findNoteRangesInRecord( parsed.record ).has( noteId ) ) {
				return;
			}
		}

		for ( const key of candidateKeys ) {
			const parsed = getRichTextValue( attrs[ key ] );
			if ( ! parsed || ! parsed.record.text ) continue;
			const resolved = resolveQuoteInText( parsed.record.text, anchor );
			if ( resolved.status !== 'anchored' ) {
				// Never reattach to unrelated or ambiguous words.
				continue;
			}

			const formatted = wp.richText.applyFormat(
				parsed.record,
				{ type: NOTE_FORMAT, attributes: { 'data-id': String( noteId ) } },
				resolved.start,
				resolved.end
			);
			const nextValue = parsed.isRichTextData
				? new wp.richText.RichTextData( formatted )
				: wp.richText.toHTMLString( { value: formatted } );

			blockDispatch.updateBlockAttributes( targetEntry.block.clientId, {
				[ key ]: nextValue,
			} );
			persistAnchor( postId, noteId, {
				...anchor,
				blockPath: targetEntry.path,
				blockIndex: targetEntry.index,
				blockName: targetEntry.block.name || '',
				attributeKey: key,
			} );
			return;
		}
	}

	function tick() {
		const editorSelect = wp.data.select( 'core/editor' );
		const blockSelect = wp.data.select( 'core/block-editor' );
		const coreSelect = wp.data.select( 'core' );
		if ( ! editorSelect || ! blockSelect ) {
			return;
		}

		const postId = typeof editorSelect.getCurrentPostId === 'function' ? Number( editorSelect.getCurrentPostId() || 0 ) : 0;
		if ( ! postId ) {
			return;
		}

		const flatBlocks = flattenBlocks( blockSelect.getBlocks(), '' );
		scanLiveBlockMarkers( postId, flatBlocks );

		if ( ! coreSelect || typeof coreSelect.getEntityRecords !== 'function' ) {
			return;
		}

		const notes = coreSelect.getEntityRecords( 'root', 'comment', {
			post: postId,
			type: 'note',
			status: 'all',
			per_page: -1,
		} );
		if ( ! Array.isArray( notes ) ) {
			return;
		}

		for ( const note of notes ) {
			if ( ! note || Number( note.parent || 0 ) !== 0 || ! note.id ) {
				continue;
			}
			const noteId = Number( note.id );
			const serverAnchor = note.wp_mem_note_anchor && note.wp_mem_note_anchor.quote ? note.wp_mem_note_anchor : null;
			if ( serverAnchor && ! knownAnchors.has( noteId ) ) {
				knownAnchors.set( noteId, serverAnchor );
			}

			const prev = prevStatuses.get( noteId );
			const curr = String( note.status || '' );
			prevStatuses.set( noteId, curr );

			if ( prev === 'hold' && curr === 'approved' && knownAnchors.has( noteId ) ) {
				persistAnchor( postId, noteId, knownAnchors.get( noteId ), true );
			}

			const reopenedLive = prev === 'approved' && curr === 'hold';
			const reopenedBeforeLoad =
				prev === undefined &&
				curr === 'hold' &&
				Boolean( serverAnchor && serverAnchor.reopenedWithoutMarker ) &&
				! attemptedRestore.has( noteId );

			if ( reopenedLive || reopenedBeforeLoad ) {
				attemptedRestore.add( noteId );
				window.setTimeout( function () {
					restoreNoteMarkerIfSafe( postId, noteId, serverAnchor );
				}, 0 );
			}
		}
	}

	wp.data.subscribe( tick );
	tick();
} )( window.wp );
