<?php
/**
 * Feature #18: Extend high-contrast support across workspace reading and embedded block editing.
 *
 * Scoped strictly to embedded workspace editing (?wp_mem_embed=1) and workspace reading views.
 * Appearance preferences are stored per-site per-user via user options and never modify saved content.
 * Admin chrome is handled separately by #84.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'wp_mem_feature_18_get_tokens' ) ) {
	/**
	 * Return the shared WCAG AAA (>= 7:1) high-contrast token palette.
	 *
	 * @return array<string, mixed>
	 */
	function wp_mem_feature_18_get_tokens() {
		return array(
			'text'                => '#000000',
			'background'          => '#ffffff',
			'link'                => '#0000cc',
			'linkUnderline'       => true,
			'selectionText'       => '#ffffff',
			'selectionBackground' => '#000000',
			'focusOutline'        => '3px solid #000000',
			'menuBorder'          => '2px solid #000000',
			'controlBorder'       => '2px solid #000000',
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_18_is_embed_editor' ) ) {
	/**
	 * Determine whether the current request is the native block editor embedded in the workspace.
	 *
	 * @return bool
	 */
	function wp_mem_feature_18_is_embed_editor() {
		if ( ! is_admin() ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only presentation scope flag.
		$embed = isset( $_GET['wp_mem_embed'] ) ? sanitize_text_field( wp_unslash( $_GET['wp_mem_embed'] ) ) : '';
		if ( '1' !== $embed ) {
			return false;
		}

		global $pagenow;
		$is_editor_screen = empty( $pagenow ) || in_array( $pagenow, array( 'post.php', 'post-new.php' ), true );

		/**
		 * Filter whether the current request is treated as an embedded workspace editor.
		 *
		 * @param bool $is_embed Whether ?wp_mem_embed=1 is active on an editor screen.
		 */
		return (bool) apply_filters( 'wp_mem_feature_18_is_embed_editor', $is_editor_screen );
	}
}

if ( ! function_exists( 'wp_mem_feature_18_is_workspace_reading' ) ) {
	/**
	 * Determine whether the current request renders a workspace reading view.
	 *
	 * @param string $hook_suffix Optional admin hook suffix.
	 * @return bool
	 */
	function wp_mem_feature_18_is_workspace_reading( $hook_suffix = '' ) {
		$is_reading = function_exists( 'wp_mem_is_workspace_request' ) && wp_mem_is_workspace_request();

		/**
		 * Filter whether the current request is a wp-mem workspace reading view.
		 *
		 * @param bool   $is_reading  Whether workspace reading styles should be loaded.
		 * @param string $hook_suffix Current admin hook suffix, if any.
		 */
		return (bool) apply_filters( 'wp_mem_is_workspace_reading', $is_reading, $hook_suffix );
	}
}

if ( ! function_exists( 'wp_mem_feature_18_is_high_contrast_enabled' ) ) {
	/**
	 * Check whether high-contrast mode is explicitly enabled for the user on this site.
	 *
	 * @param int $user_id Optional user ID. Defaults to current user.
	 * @return bool
	 */
	function wp_mem_feature_18_is_high_contrast_enabled( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		$enabled = false;

		if ( $user_id > 0 ) {
			$stored  = get_user_option( 'wp_mem_high_contrast', $user_id );
			$enabled = ( '1' === (string) $stored || true === $stored );
		}

		// Allow explicit per-request preview override without mutating saved content or user options.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view override.
		if ( isset( $_GET['wp_mem_contrast'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view override.
			$requested = sanitize_key( wp_unslash( $_GET['wp_mem_contrast'] ) );
			if ( 'high' === $requested ) {
				$enabled = true;
			} elseif ( 'standard' === $requested ) {
				$enabled = false;
			}
		}

		/**
		 * Filter whether explicit high-contrast mode is active for workspace reading and editing.
		 *
		 * @param bool $enabled Whether high-contrast mode is enabled.
		 * @param int  $user_id User ID.
		 */
		return (bool) apply_filters( 'wp_mem_high_contrast_enabled', $enabled, $user_id );
	}
}

if ( ! function_exists( 'wp_mem_feature_18_set_high_contrast_enabled' ) ) {
	/**
	 * Persist the user's high-contrast preference as a per-site user option.
	 *
	 * @param bool $enabled Whether to enable high-contrast mode.
	 * @param int  $user_id Optional user ID. Defaults to current user.
	 * @return bool
	 */
	function wp_mem_feature_18_set_high_contrast_enabled( $enabled, $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( $user_id <= 0 ) {
			return false;
		}

		return (bool) update_user_option( $user_id, 'wp_mem_high_contrast', $enabled ? '1' : '0', false );
	}
}

if ( ! function_exists( 'wp_mem_feature_18_asset_info' ) ) {
	/**
	 * Build the URL and version for assets/features/18.css.
	 *
	 * @return array{url: string, version: string}
	 */
	function wp_mem_feature_18_asset_info() {
		$base_url = defined( 'WP_MEM_URL' )
			? WP_MEM_URL
			: plugin_dir_url( dirname( __DIR__ ) . '/wp-mem.php' );
		$base_dir = defined( 'WP_MEM_DIR' )
			? WP_MEM_DIR
			: plugin_dir_path( dirname( __DIR__ ) . '/wp-mem.php' );

		$css_path = $base_dir . 'assets/features/18.css';
		$version  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : wp_mem_version();

		return array(
			'url'     => $base_url . 'assets/features/18.css',
			'version' => $version,
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_18_enqueue_stylesheet' ) ) {
	/**
	 * Enqueue the shared high-contrast stylesheet and, when explicit high contrast is enabled,
	 * emit iframe-safe high-contrast rules for the Gutenberg editor canvas.
	 *
	 * @param bool $for_editor_iframe Whether this enqueue targets the block editor canvas.
	 * @return void
	 */
	function wp_mem_feature_18_enqueue_stylesheet( $for_editor_iframe = false ) {
		$asset = wp_mem_feature_18_asset_info();

		wp_enqueue_style(
			'wp-mem-feature-18',
			$asset['url'],
			array(),
			$asset['version']
		);

		if ( $for_editor_iframe && wp_mem_feature_18_is_high_contrast_enabled() ) {
			$tokens = wp_mem_feature_18_get_tokens();
			$scope  = 'html:not([data-wp-mem-contrast="standard"]) .editor-styles-wrapper';
			$inline = sprintf(
				'%9$s {'
				. '--wp-mem-hc-text: %1$s;'
				. '--wp-mem-hc-bg: %2$s;'
				. '--wp-mem-hc-link: %3$s;'
				. '--wp-mem-hc-selection-text: %4$s;'
				. '--wp-mem-hc-selection-bg: %5$s;'
				. '--wp-mem-hc-focus-outline: %6$s;'
				. '--wp-mem-hc-menu-border: %7$s;'
				. '--wp-mem-hc-control-border: %8$s;'
				. 'color: %1$s; background-color: %2$s;'
				. '}'
				. '%9$s :is(p, h1, h2, h3, h4, h5, h6, li, blockquote, figcaption, caption, .editor-post-title__input, .wp-block) { color: %1$s; }'
				. '%9$s a { color: %3$s; text-decoration: underline; text-decoration-thickness: 2px; text-underline-offset: 2px; }'
				. '%9$s ::selection { color: %4$s; background-color: %5$s; }'
				. '%9$s :is(pre, .wp-block-code, code, table, th, td, .wp-block-file__button, .wp-block-button__link) { color: %1$s; background-color: %2$s; border: %8$s; }'
				. '%9$s :is(a:focus-visible, button:focus-visible, [tabindex]:focus-visible, [contenteditable="true"]:focus-visible, .wp-block.is-selected, .wp-block.is-multi-selected) { outline: %6$s; outline-offset: 2px; }'
				. '%9$s .wp-block.is-multi-selected { color: %4$s; background-color: %5$s; }'
				. '%9$s .block-editor-block-list__block.is-multi-selected:not(.is-partially-selected)::after { animation: none; content: none; display: none; background: transparent; opacity: 0; }'
				. '%9$s .wp-block.is-multi-selected :is(p, h1, h2, h3, h4, h5, h6, ul, ol, li, blockquote, cite, figcaption, caption, dt, dd, span, strong, em, small, code, pre, mark, a, a:visited, a:hover, a:focus, .wp-block, .wp-element-caption, .block-editor-rich-text__editable) { color: %4$s; background-color: transparent; }'
				. '%9$s .wp-block.is-multi-selected :is(blockquote, .wp-block-quote) { border-left-color: %4$s; }'
				. '%9$s .wp-block.is-multi-selected :is(pre, .wp-block-code, code, table, th, td) { color: %4$s; background-color: %5$s; border-color: %4$s; }'
				. '%9$s .wp-block.is-multi-selected a { color: %4$s; text-decoration: underline; text-decoration-thickness: 2px; text-underline-offset: 2px; }',
				$tokens['text'],
				$tokens['background'],
				$tokens['link'],
				$tokens['selectionText'],
				$tokens['selectionBackground'],
				$tokens['focusOutline'],
				$tokens['menuBorder'],
				$tokens['controlBorder'],
				$scope
			);
			wp_add_inline_style( 'wp-mem-feature-18', $inline );
		}
	}
}

if ( ! function_exists( 'wp_mem_feature_18_admin_enqueue_scripts' ) ) {
	/**
	 * Enqueue high-contrast styles on embedded workspace editor and workspace reading screens.
	 *
	 * @param string $hook_suffix Current admin screen hook suffix.
	 * @return void
	 */
	function wp_mem_feature_18_admin_enqueue_scripts( $hook_suffix ) {
		$is_embed   = wp_mem_feature_18_is_embed_editor();
		$is_reading = wp_mem_feature_18_is_workspace_reading( $hook_suffix );

		if ( ! $is_embed && ! $is_reading ) {
			return;
		}

		wp_mem_feature_18_enqueue_stylesheet( $is_embed );
	}
}

if ( ! function_exists( 'wp_mem_feature_18_enqueue_block_assets' ) ) {
	/**
	 * Inject high-contrast content styles into the iframed native block editor canvas
	 * strictly when loaded inside the workspace (?wp_mem_embed=1).
	 *
	 * @return void
	 */
	function wp_mem_feature_18_enqueue_block_assets() {
		if ( ! wp_mem_feature_18_is_embed_editor() ) {
			return;
		}

		wp_mem_feature_18_enqueue_stylesheet( true );
	}
}

if ( ! function_exists( 'wp_mem_feature_18_wp_enqueue_scripts' ) ) {
	/**
	 * Enqueue high-contrast styles on front-end workspace reading requests.
	 *
	 * @return void
	 */
	function wp_mem_feature_18_wp_enqueue_scripts() {
		if ( ! wp_mem_feature_18_is_workspace_reading() ) {
			return;
		}

		wp_mem_feature_18_enqueue_stylesheet( false );
	}
}

if ( ! function_exists( 'wp_mem_feature_18_admin_body_class' ) ) {
	/**
	 * Add scoped workspace editing/reading and high-contrast classes to admin body.
	 *
	 * @param string $classes Space-separated body classes.
	 * @return string
	 */
	function wp_mem_feature_18_admin_body_class( $classes ) {
		$is_embed   = wp_mem_feature_18_is_embed_editor();
		$is_reading = wp_mem_feature_18_is_workspace_reading();

		if ( ! $is_embed && ! $is_reading ) {
			return $classes;
		}

		if ( $is_embed ) {
			$classes .= ' wp-mem-embed-editor';
		}

		if ( $is_reading ) {
			$classes .= ' wp-mem-workspace-reading';
		}

		if ( wp_mem_feature_18_is_high_contrast_enabled() ) {
			$classes .= ' wp-mem-high-contrast';
		}

		return $classes;
	}
}

if ( ! function_exists( 'wp_mem_feature_18_body_class' ) ) {
	/**
	 * Add scoped workspace reading and high-contrast classes on front-end reading views.
	 *
	 * @param string[] $classes Existing body classes.
	 * @return string[]
	 */
	function wp_mem_feature_18_body_class( $classes ) {
		if ( ! wp_mem_feature_18_is_workspace_reading() ) {
			return $classes;
		}

		$classes[] = 'wp-mem-workspace-reading';
		if ( wp_mem_feature_18_is_high_contrast_enabled() ) {
			$classes[] = 'wp-mem-high-contrast';
		}

		return $classes;
	}
}

if ( ! function_exists( 'wp_mem_feature_18_sync_editor_iframe_script' ) ) {
	/**
	 * Mirror explicit high-contrast state between the workspace frame, embedded editor shell,
	 * and the Gutenberg editor canvas iframe so toggling high contrast updates live without reload.
	 *
	 * @return void
	 */
	function wp_mem_feature_18_sync_editor_iframe_script() {
		if ( ! wp_mem_feature_18_is_embed_editor() ) {
			return;
		}
		?>
		<script id="wp-mem-feature-18-contrast-sync">
		(function () {
			function isHighContrastActive(doc) {
				if (!doc) {
					return false;
				}
				var root = doc.documentElement;
				var body = doc.body;
				return Boolean(
					(root && (root.getAttribute('data-wp-mem-contrast') === 'high' || root.classList.contains('wp-mem-high-contrast'))) ||
					(body && (body.getAttribute('data-wp-mem-contrast') === 'high' || body.classList.contains('wp-mem-high-contrast')))
				);
			}

			function applyContrastToDocument(doc, enabled) {
				if (!doc || !doc.documentElement) {
					return;
				}
				if (enabled) {
					doc.documentElement.setAttribute('data-wp-mem-contrast', 'high');
					doc.documentElement.classList.add('wp-mem-high-contrast');
					if (doc.body) {
						doc.body.classList.add('wp-mem-high-contrast');
					}
				} else {
					doc.documentElement.setAttribute('data-wp-mem-contrast', 'standard');
					doc.documentElement.classList.remove('wp-mem-high-contrast');
					if (doc.body) {
						doc.body.classList.remove('wp-mem-high-contrast');
					}
				}
			}

			function resolveActiveState() {
				try {
					if (window.parent && window.parent !== window && window.parent.document) {
						var parentRoot = window.parent.document.documentElement;
						if (parentRoot && parentRoot.getAttribute('data-wp-mem-contrast') === 'standard') {
							return false;
						}
						if (isHighContrastActive(window.parent.document)) {
							return true;
						}
					}
				} catch (err) {
					// Ignore cross-origin parent frames.
				}
				return isHighContrastActive(document);
			}

			function syncAll() {
				var active = resolveActiveState();
				// Cross-origin parents have no accessible frameElement. Only mirror
				// the workspace's resolved scheme into these embedded documents.
				var parentRoot = window.frameElement && window.frameElement.ownerDocument.documentElement;
				var scheme = !active && parentRoot && parentRoot.dataset.wpMemScheme === 'dark' ? 'dark' : 'light';
				if (document.documentElement.dataset.wpMemScheme !== scheme) {
					document.documentElement.dataset.wpMemScheme = scheme;
				}
				var iframes = document.querySelectorAll('iframe[name="editor-canvas"]');
				for (var i = 0; i < iframes.length; i += 1) {
					var frame = iframes[i];
					if (!frame._wpMemContrastBound) {
						frame._wpMemContrastBound = true;
						frame.addEventListener('load', syncAll);
					}
					try {
						var frameDoc = frame.contentDocument;
						if (frameDoc && frameDoc.documentElement) {
							if (frameDoc.documentElement.dataset.wpMemScheme !== scheme) {
								frameDoc.documentElement.dataset.wpMemScheme = scheme;
							}
							applyContrastToDocument(frameDoc, active);
						}
					} catch (err) {
						// Ignore cross-origin iframes.
					}
				}
			}

			var observer = new MutationObserver(syncAll);
			observer.observe(document.documentElement, {
				attributes: true,
				attributeFilter: ['class', 'data-wp-mem-contrast'],
				childList: true,
				subtree: true
			});

			try {
				if (window.parent && window.parent !== window && window.parent.document) {
					var parentObserver = new MutationObserver(function () {
						var parentActive = isHighContrastActive(window.parent.document);
						applyContrastToDocument(document, parentActive);
						syncAll();
					});
					parentObserver.observe(window.parent.document.documentElement, {
						attributes: true,
						attributeFilter: ['class', 'data-wp-mem-contrast', 'data-wp-mem-scheme']
					});
					if (window.parent.document.body) {
						parentObserver.observe(window.parent.document.body, {
							attributes: true,
							attributeFilter: ['class', 'data-wp-mem-contrast']
						});
					}
				}
			} catch (err) {
				// Ignore cross-origin parent frames.
			}

			window.addEventListener('load', syncAll);
			syncAll();
		})();
		</script>
		<?php
	}
}

if ( ! function_exists( 'wp_mem_feature_18_sanitize_return_hash' ) ) {
	/**
	 * Validate a workspace route or document anchor hash returned across a contrast toggle POST.
	 *
	 * Mirrors the routes emitted by src/admin/boot.mjs, allowing an optional valid
	 * YYYY-MM calendar month query strictly on local database views.
	 *
	 * @param mixed $raw_hash Candidate hash fragment (e.g. #/read/42, #/database/4/view_calendar?month=2027-01, #section-1).
	 * @return string Safe fragment including leading '#', or empty string if invalid.
	 */
	function wp_mem_feature_18_sanitize_return_hash( $raw_hash ) {
		if ( ! is_string( $raw_hash ) || preg_match( '/[\x00-\x1F\x7F]/', $raw_hash ) ) {
			return '';
		}
		$hash = trim( $raw_hash );
		if ( '' === $hash || '#' !== $hash[0] ) {
			return '';
		}
		if ( preg_match( '/[\x00-\x20\x7F<>"\'\\\\]/', $hash ) ) {
			return '';
		}
		if ( preg_match( '/^#\/(?:database\/[1-9]\d*(?:\/[a-zA-Z0-9_-]{1,64})?(?:\?month=(?!0000)\d{4}-(?:0[1-9]|1[0-2]))?|[a-z][a-z-]*(?:\/[1-9]\d*)?)$/D', $hash ) ) {
			return $hash;
		}
		if ( preg_match( '/^#[A-Za-z0-9._:%-]{1,128}$/D', $hash ) ) {
			return $hash;
		}
		return '';
	}
}

if ( ! function_exists( 'wp_mem_feature_18_is_same_origin_url' ) ) {
	/**
	 * Keep route fragments on the workspace origin even when core allows additional redirect hosts.
	 *
	 * @param string $candidate Candidate referer URL.
	 * @param string $fallback  Local fallback URL defining the expected origin.
	 * @return bool
	 */
	function wp_mem_feature_18_is_same_origin_url( $candidate, $fallback ) {
		if ( ! is_string( $candidate ) || '' === $candidate ) {
			return false;
		}
		if ( preg_match( '/[\x00-\x20\x7F\\\\]/', $candidate ) || str_starts_with( $candidate, '//' ) ) {
			return false;
		}

		$parse  = static fn( $url ) => function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url );
		$parsed = $parse( $candidate );
		if ( ! is_array( $parsed ) || isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
			return false;
		}

		if ( ! isset( $parsed['scheme'] ) && ! isset( $parsed['host'] ) ) {
			return str_starts_with( $candidate, '/' );
		}

		$scheme = isset( $parsed['scheme'] ) ? strtolower( (string) $parsed['scheme'] ) : '';
		$host   = isset( $parsed['host'] ) ? strtolower( (string) $parsed['host'] ) : '';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
			return false;
		}

		$fallback_parts = $parse( $fallback );
		if ( ! is_array( $fallback_parts ) || empty( $fallback_parts['scheme'] ) || empty( $fallback_parts['host'] ) ) {
			return false;
		}

		$fallback_scheme = strtolower( (string) $fallback_parts['scheme'] );
		$fallback_host   = strtolower( (string) $fallback_parts['host'] );
		$default_port    = static fn( $proto ) => 'https' === $proto ? 443 : 80;
		$candidate_port  = isset( $parsed['port'] ) ? (int) $parsed['port'] : $default_port( $scheme );
		$fallback_port   = isset( $fallback_parts['port'] ) ? (int) $fallback_parts['port'] : $default_port( $fallback_scheme );

		return $scheme === $fallback_scheme && $host === $fallback_host && $candidate_port === $fallback_port;
	}
}

if ( ! function_exists( 'wp_mem_feature_18_resolve_redirect' ) ) {
	/**
	 * Resolve a safe same-origin redirect destination after saving the high-contrast preference,
	 * preserving the active workspace document, database calendar or editor route fragment.
	 *
	 * @param string $referer     HTTP referer URL from wp_get_referer().
	 * @param string $return_hash Optional workspace route hash posted from the toggle form.
	 * @param string $fallback    Default workspace URL fallback.
	 * @return string Safe redirect URL.
	 */
	function wp_mem_feature_18_resolve_redirect( $referer, $return_hash = '', $fallback = '' ) {
		$fallback = is_string( $fallback ) && '' !== $fallback
			? $fallback
			: ( function_exists( 'wp_mem_entry_workspace_url' ) ? wp_mem_entry_workspace_url() : '/' );

		$fallback_hash = strpos( $fallback, '#' );
		if ( false !== $fallback_hash ) {
			$fallback = substr( $fallback, 0, $fallback_hash );
		}

		$base = is_string( $referer ) ? trim( $referer ) : '';
		if ( '' === $base ) {
			$base = $fallback;
		} elseif ( ! wp_mem_feature_18_is_same_origin_url( $base, $fallback ) ) {
			return $fallback;
		} elseif ( function_exists( 'wp_validate_redirect' ) ) {
			$base = wp_validate_redirect( $base, '' );
			if ( '' === $base ) {
				return $fallback;
			}
		}

		// Strip any stale fragment before appending the validated return hash.
		$hash_pos = strpos( $base, '#' );
		if ( false !== $hash_pos ) {
			$base = substr( $base, 0, $hash_pos );
		}

		$safe_hash = wp_mem_feature_18_sanitize_return_hash( $return_hash );
		return '' !== $safe_hash ? $base . $safe_hash : $base;
	}
}

if ( ! function_exists( 'wp_mem_feature_18_handle_contrast_post' ) ) {
	/**
	 * Handle signed POST preference changes for per-site high-contrast mode.
	 *
	 * @return void
	 */
	function wp_mem_feature_18_handle_contrast_post() {
		if ( ! is_user_logged_in() || ( function_exists( 'current_user_can' ) && ! current_user_can( 'read' ) ) ) {
			wp_die( esc_html__( 'You must be signed in to update display preferences.', 'wp-mem' ), 403 );
		}

		check_admin_referer( 'wp_mem_set_high_contrast' );

		$mode        = isset( $_POST['wp_mem_contrast'] ) ? sanitize_key( wp_unslash( $_POST['wp_mem_contrast'] ) ) : 'standard';
		$enabled     = ( 'high' === $mode || '1' === $mode );
		$return_hash = isset( $_POST['wp_mem_return_hash'] ) && is_string( $_POST['wp_mem_return_hash'] )
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by wp_mem_feature_18_sanitize_return_hash(), which preserves percent-encoded anchors stripped by sanitize_text_field().
			? wp_mem_feature_18_sanitize_return_hash( wp_unslash( $_POST['wp_mem_return_hash'] ) )
			: '';

		wp_mem_feature_18_set_high_contrast_enabled( $enabled );

		$redirect = wp_mem_feature_18_resolve_redirect(
			(string) wp_get_referer(),
			$return_hash,
			wp_mem_entry_workspace_url()
		);

		wp_safe_redirect( $redirect );
		exit;
	}
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'admin_enqueue_scripts', 'wp_mem_feature_18_admin_enqueue_scripts', 20 );
	add_action( 'enqueue_block_assets', 'wp_mem_feature_18_enqueue_block_assets', 20 );
	add_action( 'wp_enqueue_scripts', 'wp_mem_feature_18_wp_enqueue_scripts', 20 );
	add_filter( 'admin_body_class', 'wp_mem_feature_18_admin_body_class', 20 );
	add_filter( 'body_class', 'wp_mem_feature_18_body_class', 20 );
	add_action( 'admin_head', 'wp_mem_feature_18_sync_editor_iframe_script', 20 );
	add_action( 'admin_post_wp_mem_set_high_contrast', 'wp_mem_feature_18_handle_contrast_post' );
}

/** Provide a signed preference control even when JavaScript is unavailable. */
function wp_mem_feature_18_control() {
	$active = wp_mem_feature_18_is_high_contrast_enabled();
	?>
	<form id="wp-mem-contrast-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<input type="hidden" name="action" value="wp_mem_set_high_contrast">
		<input type="hidden" name="wp_mem_contrast" value="<?php echo $active ? 'standard' : 'high'; ?>">
		<input type="hidden" name="wp_mem_return_hash" value="">
		<?php wp_nonce_field( 'wp_mem_set_high_contrast' ); ?>
		<button class="button button-secondary" type="submit" aria-pressed="<?php echo $active ? 'true' : 'false'; ?>"><?php esc_html_e( 'High contrast', 'wp-mem' ); ?></button>
	</form>
	<?php
}
if ( function_exists( 'add_action' ) ) {
	add_action( 'wp_mem_entry_switch_controls', 'wp_mem_feature_18_control', 20 );
}
