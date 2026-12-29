<?php
if ( 'cli' !== PHP_SAPI || getcwd() !== realpath( getenv( 'WP_MEM_E2E_ROOT' ) ) ) {
	exit( 1 );
}
$_SERVER['HTTP_HOST']       = '127.0.0.1';
$_SERVER['SERVER_PORT']     = 80;
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require getcwd() . '/wordpress/wp-load.php';

function wp_mem_admin_icons_fail( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
}

function wp_mem_admin_icons_canonical( DOMNode $node ): ?array {
	if ( XML_TEXT_NODE === $node->nodeType ) {
		$text = trim( $node->textContent );
		return '' === $text ? null : array( 'text' => $text );
	}
	if ( XML_ELEMENT_NODE !== $node->nodeType ) {
		return null;
	}
	$attrs = array();
	if ( $node->hasAttributes() ) {
		foreach ( $node->attributes as $attr ) {
			$name           = 'viewbox' === strtolower( $attr->name ) ? 'viewbox' : $attr->name;
			$attrs[ $name ] = $attr->value;
		}
	}
	ksort( $attrs, SORT_STRING );
	$children = array();
	foreach ( $node->childNodes as $child ) {
		$canonical = wp_mem_admin_icons_canonical( $child );
		if ( null !== $canonical ) {
			$children[] = $canonical;
		}
	}
	return array(
		'tag'      => strtolower( $node->localName ),
		'attrs'    => $attrs,
		'children' => $children,
	);
}

function wp_mem_admin_icons_parse( string $html ): DOMDocument {
	$previous = libxml_use_internal_errors( true );
	$doc      = new DOMDocument();
	$doc->loadHTML( '<?xml encoding="utf-8"><div id="wp-mem-admin-icons-root">' . $html . '</div>' );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	return $doc;
}

ob_start();
wp_mem_entry_render_admin_icons();
$sprite_html = (string) ob_get_clean();
if ( '' === $sprite_html ) {
	wp_mem_admin_icons_fail( 'wp_mem_entry_render_admin_icons() produced no markup.' );
}

$sprite = wp_mem_admin_icons_parse( $sprite_html );
$groups = $sprite->getElementById( 'wp-mem-admin-icons' );
if ( ! $groups ) {
	wp_mem_admin_icons_fail( 'Sprite root #wp-mem-admin-icons is missing.' );
}

$registry = WP_Icons_Registry::get_instance();
$checked  = 0;
foreach ( $sprite->getElementsByTagName( 'g' ) as $group ) {
	$id = $group->getAttribute( 'id' );
	if ( ! str_starts_with( $id, 'wp-mem-icon-' ) ) {
		continue;
	}
	$slug = substr( $id, strlen( 'wp-mem-icon-' ) );
	$name = $registry->get_admin_icon_name_for_dashicon( 'dashicons-' . $slug );
	$core = $name ? wp_get_icon( $name ) : '';
	if ( '' === $core ) {
		wp_mem_admin_icons_fail( 'Core did not return SVG for dashicon ' . $slug );
	}
	$actual   = array();
	$expected = array();
	foreach ( $group->childNodes as $child ) {
		$canonical = wp_mem_admin_icons_canonical( $child );
		if ( null !== $canonical ) {
			$actual[] = $canonical;
		}
	}
	$core_doc = wp_mem_admin_icons_parse( '<svg xmlns="http://www.w3.org/2000/svg">' . $core . '</svg>' );
	$core_svg = $core_doc->getElementsByTagName( 'svg' )->item( 0 );
	if ( ! $core_svg ) {
		wp_mem_admin_icons_fail( 'Could not parse core SVG for ' . $slug );
	}
	foreach ( $core_svg->childNodes as $child ) {
		$canonical = wp_mem_admin_icons_canonical( $child );
		if ( null !== $canonical ) {
			$expected[] = $canonical;
		}
	}
	if ( $actual !== $expected ) {
		wp_mem_admin_icons_fail(
			$slug . " sprite SVG does not match wp_get_icon().\nactual=" . wp_json_encode( $actual ) . "\nexpected=" . wp_json_encode( $expected )
		);
	}
	++$checked;
}
if ( $checked < 1 ) {
	wp_mem_admin_icons_fail( 'Sprite rendered no admin icons.' );
}
echo 'Matched ' . $checked . " admin icons to wp_get_icon().\n";
