/* Companion guard on profile.php for Two-Factor recovery-code revalidation and error feedback (#349). */
( function ( $ ) {
	'use strict';

	var config = window.wpMemTwoFactorProfile || {};
	if ( ! $ || ! config.generatePath ) {
		return;
	}

	function decodeUrl( raw ) {
		var value = String( raw || '' );
		try {
			return decodeURIComponent( value );
		} catch ( _err ) {
			return value;
		}
	}

	function matchesEndpoint( settings, endpoint, method ) {
		if ( ! settings || ! settings.url ) {
			return false;
		}
		var reqMethod = String( settings.type || settings.method || 'GET' ).toUpperCase();
		if ( method && reqMethod !== method ) {
			return false;
		}
		return decodeUrl( settings.url ).indexOf( endpoint ) !== -1;
	}

	function mapGenerationError( jqXHR ) {
		var status = jqXHR && typeof jqXHR.status === 'number' ? jqXHR.status : 0;
		var json = jqXHR && jqXHR.responseJSON && typeof jqXHR.responseJSON === 'object' ? jqXHR.responseJSON : {};
		var code = typeof json.code === 'string' ? json.code.toLowerCase().trim() : '';
		var rawMessage = typeof json.message === 'string' ? json.message : '';
		var errors = config.errors || {};

		if (
			code === 'revalidation_required' ||
			( status === 403 && rawMessage.toLowerCase().indexOf( 'revalidat' ) !== -1 )
		) {
			return (
				errors.revalidationRequired || {
					code: 'revalidation_required',
					requiresRevalidation: true,
					message: 'Revalidate your session with a fresh second-factor verification code before generating recovery codes.',
					actionLabel: config.revalidateBackupCodesUrl ? 'Revalidate now' : '',
					actionUrl: config.revalidateBackupCodesUrl || '',
				}
			);
		}

		if ( code === 'rest_cookie_invalid_nonce' || status === 401 ) {
			return (
				errors.sessionExpired || {
					code: 'session_expired',
					requiresRevalidation: false,
					message: 'Your WordPress session or security token expired. Reload this page and sign in again before generating recovery codes.',
					actionLabel: '',
					actionUrl: '',
				}
			);
		}

		if ( status === 403 || code === 'rest_forbidden' ) {
			return (
				errors.forbidden || {
					code: 'forbidden',
					requiresRevalidation: false,
					message: 'You do not have permission to generate recovery codes for this account.',
					actionLabel: '',
					actionUrl: '',
				}
			);
		}

		if ( status === 0 ) {
			return (
				errors.networkError || {
					code: 'network_error',
					requiresRevalidation: false,
					message: 'Could not reach WordPress to generate recovery codes. Check your connection and try again.',
					actionLabel: '',
					actionUrl: '',
				}
			);
		}

		return (
			errors.generic || {
				code: code || 'generation_failed',
				requiresRevalidation: false,
				message: 'Could not generate recovery codes right now. Reload the page and try again.',
				actionLabel: '',
				actionUrl: '',
			}
		);
	}

	function renderNotice( container, id, levelClass, roleAttr, message, actionLabel, actionUrl ) {
		if ( ! container || ! container.length ) {
			return;
		}
		$( '#' + id ).remove();

		var $notice = $( '<div></div>' )
			.attr( 'id', id )
			.attr( 'role', roleAttr )
			.addClass( 'notice inline ' + levelClass );
		var $p = $( '<p></p>' ).text( message );

		if ( actionLabel && actionUrl ) {
			$p.append( ' ' );
			$( '<a></a>' )
				.addClass( 'button button-secondary' )
				.attr( 'href', actionUrl )
				.text( actionLabel )
				.appendTo( $p );
		}

		$notice.append( $p );
		container.append( $notice );
	}

	function showPostVerifyGuidance() {
		var hint = config.postVerifyNotice;
		if ( config.sessionVerified || ! hint || ! hint.message ) {
			return;
		}
		var $backup = $( '#two-factor-backup-codes' );
		var $totp = $( '#two-factor-totp-options' );
		if ( $totp.length ) {
			renderNotice(
				$totp,
				'wp-mem-totp-revalidation-hint',
				'notice-warning',
				'status',
				hint.message,
				hint.actionLabel,
				hint.actionUrl
			);
		}
		if ( $backup.length ) {
			renderNotice(
				$backup,
				'wp-mem-backup-codes-revalidation-hint',
				'notice-warning',
				'status',
				hint.message,
				hint.actionLabel,
				hint.actionUrl
			);
		}
	}

	$( document ).ajaxSuccess( function ( _event, _jqXHR, settings ) {
		if ( config.totpPath && matchesEndpoint( settings, config.totpPath, 'POST' ) ) {
			// Run right after totp-admin.js replaces #two-factor-totp-options HTML.
			window.setTimeout( showPostVerifyGuidance, 0 );
			return;
		}

		if ( matchesEndpoint( settings, config.generatePath, 'POST' ) ) {
			$( '#wp-mem-backup-codes-error' ).remove();
			$( '#wp-mem-backup-codes-revalidation-hint' ).remove();
			$( '#wp-mem-totp-revalidation-hint' ).remove();
		}
	} );

	$( document ).ajaxError( function ( _event, jqXHR, settings ) {
		if ( ! matchesEndpoint( settings, config.generatePath, 'POST' ) ) {
			return;
		}
		var mapped = mapGenerationError( jqXHR );
		var $backup = $( '#two-factor-backup-codes' );
		if ( $backup.length ) {
			renderNotice(
				$backup,
				'wp-mem-backup-codes-error',
				'notice-error',
				'alert',
				mapped.message,
				mapped.actionLabel,
				mapped.actionUrl
			);
		}
	} );
}( window.jQuery ) );
