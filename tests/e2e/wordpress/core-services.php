<?php
$state = getenv( 'WP_MEM_E2E_STATE' );
if ( ! $state ) {
    return;
}

if ( is_file( $state . '/oembed' ) ) {
    add_filter( 'pre_http_request', static function ( $result, $args, $endpoint ) {
        $providers = array(
            'https://www.youtube.com/oembed'  => array( 'YouTube', 'https://www.youtube.com/watch?v=aqz-KE-bpKQ', 'https://www.youtube.com/embed/aqz-KE-bpKQ' ),
            'https://vimeo.com/api/oembed.json' => array( 'Vimeo', 'https://vimeo.com/76979871', 'https://player.vimeo.com/video/76979871' ),
        );
        $provider = $providers[ explode( '?', $endpoint )[0] ] ?? null;
        if ( ! $provider ) {
            return $result;
        }
        parse_str( (string) wp_parse_url( $endpoint, PHP_URL_QUERY ), $query );
        if ( ( $query['url'] ?? '' ) !== $provider[1] ) {
            return new WP_Error( 'unsupported', 'No embed available.' );
        }
        $data = array(
            'version' => '1.0', 'type' => 'video', 'provider_name' => $provider[0],
            'width' => 480, 'height' => 270,
            'html' => '<iframe width="480" height="270" src="' . $provider[2] . '"></iframe>',
        );
        return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $data ), 'headers' => array(), 'cookies' => array() );
    }, 10, 3 );
}

$archive = $state . '/' . basename( $state ) . '.zip';
if ( is_file( $archive ) ) {
    $package = 'https://downloads.wordpress.org/plugin/two-factor.0.17.0.zip';
    add_filter( 'plugins_api', static function ( $result, $action, $args ) use ( $package ) {
        $plugin = (object) array(
            'name' => 'Two Factor', 'slug' => 'two-factor', 'version' => '0.17.0',
            'author' => 'WordPress.org', 'requires' => '7.0', 'tested' => '7.1.5',
            'download_link' => $package, 'last_updated' => '2026-09-28 4:57am GMT', 'requires_php' => '7.4',
            'short_description' => 'Two-factor authentication', 'sections' => array( 'description' => 'Two-factor authentication' ),
            'icons' => array( 'default' => '/wp-includes/images/blank.gif' ),
            'rating' => 0, 'num_ratings' => 0, 'active_installs' => 0,
        );
        if ( 'query_plugins' === $action && 'two-factor' === ( $args->search ?? '' ) ) {
            return (object) array( 'plugins' => array( $plugin ), 'info' => array( 'results' => 1 ) );
        }
        if ( 'plugin_information' === $action && $plugin->slug === ( $args->slug ?? '' ) ) {
            return $plugin;
        }
        return $result;
    }, 10, 3 );
    add_filter( 'upgrader_pre_download', static function ( $result, $url ) use ( $archive, $package ) {
        return $url === $package ? $archive : $result;
    }, 10, 2 );
}
