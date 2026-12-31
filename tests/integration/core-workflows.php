<?php
$root = getenv( 'WP_MEM_E2E_ROOT' );
if ( 'cli' !== PHP_SAPI || ! $root || getcwd() !== realpath( $root ) ) {
    exit( 1 );
}
$_SERVER['HTTP_HOST']       = '127.0.0.1';
$_SERVER['SERVER_PORT']     = 80;
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require $root . '/wordpress/wp-load.php';

function workflow_request( string $method, string $route, array $params = array() ): WP_REST_Response {
    $request = new WP_REST_Request( $method, '/wp/v2/' . $route );
    $request->set_body_params( $params );
    return rest_do_request( $request );
}

function workflow_page( string $title, string $content, string $status = 'draft' ): int {
    $data = compact( 'title', 'content', 'status' );
    if ( 'publish' === $status ) {
        $data['meta'] = array( '_wp_mem_explicit_public' => true );
    }
    $result = workflow_request( 'POST', 'pages', $data );
    if ( 201 !== $result->get_status() ) {
        throw new RuntimeException( 'Cannot create workflow fixture ' . $title );
    }
    return $result->get_data()['id'];
}

wp_set_current_user( 1 );
$observations = array();
$fragments = array(
    'colors'  => '<p class="has-base-color has-accent-3-background-color">Chosen</p><p>Default</p>',
    'columns' => '<div class="wp-block-columns"><div class="wp-block-column"><ul><li>Left</li></ul></div><div class="wp-block-column">Right</div></div>',
    'cover'   => '<div class="wp-block-cover"><img src="/cover.png" alt="Workshop"><h2>Title</h2></div><p>Next</p>',
    'crop'    => '<figure class="wp-block-image aligncenter"><img src="/photo.png" style="aspect-ratio:1;object-fit:cover"><figcaption>Legend</figcaption></figure>',
    'math'    => '<p>Left</p><math><mfrac><mi>a</mi><mi>b</mi></mfrac></math><p>Right</p>',
    'details' => '<details><summary>More</summary>Optional</details>',
    'tabs'    => '<button role="tab">Time</button><section role="tabpanel">Friday</section>',
    'embed'   => '<iframe src="https://player.vimeo.com/video/76979871"></iframe><a href="https://vimeo.com/76979871">Source</a>',
    'buttons' => '<a class="wp-block-button__link" href="/?page_id=5">Page</a><a href="https://example.test/form">Form</a><a href="https://wordpress.org/">Site</a>',
);
foreach ( $fragments as $key => $html ) {
    $observations[ $key ] = wp_mem_document_sanitize_html( $html );
}

$source = '<!-- wp:paragraph --><p>Report</p><!-- /wp:paragraph -->';
$first  = workflow_page( 'Report', $source );
$other  = workflow_page( 'Other', $source );
$GLOBALS['post'] = get_post( $first );
setup_postdata( $GLOBALS['post'] );
foreach ( array(
    'wide'  => array( 'align' => 'full', 'layout' => array( 'type' => 'default' ) ),
    'face'  => array( 'fontFamily' => 'besley' ),
    'small' => array( 'fontSize' => 'small' ),
) as $key => $attrs ) {
    $observations[ $key ] = do_blocks( '<!-- wp:post-content ' . wp_json_encode( $attrs ) . ' /-->' );
}
wp_reset_postdata();
update_post_meta( $first, '_wp_page_template', 'single-report' );
$observations['assigned'] = array( get_page_template_slug( $first ), get_page_template_slug( $other ) );
update_post_meta( $first, '_wp_page_template', 'default' );
$observations['reset'] = array( get_page_template_slug( $first ), get_post_field( 'post_content', $first, 'raw' ) );

$ref = wp_insert_post( array(
    'post_type' => 'wp_block', 'post_status' => 'publish',
    'post_title' => 'Checklist', 'post_content' => '<p>Chairs</p>',
) );
$linked = workflow_page( 'Linked', '<!-- wp:block {"ref":' . $ref . '} /-->' );
$local  = workflow_page( 'Detached', '<p>Local</p>' );
$observations['linked'] = wp_mem_document_render_content( get_post( $linked ) );
wp_update_post( array( 'ID' => $ref, 'post_content' => '<p>Books</p>' ) );
$observations['updated']  = wp_mem_document_render_content( get_post( $linked ) );
$observations['detached'] = wp_mem_document_render_content( get_post( $local ) );

$front = workflow_page( 'Front', $source, 'publish' );
$staff = workflow_page( 'Staff', 'Private', 'private' );
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', $front );
$observations['home'] = (int) get_option( 'page_on_front' ) === $front && home_url( '/' ) === get_permalink( $front );
$observations['pattern'] = WP_Block_Patterns_Registry::get_instance()->get_registered( 'ipsum/page-bio' )['content'] ?? '';
$observations['connectors'] = array_keys( wp_get_connectors() );
$observations['manage'] = array( current_user_can( 'manage_options' ), current_user_can( 'install_plugins' ) );

$route = 'pages/' . $first;
$rename = workflow_request( 'POST', $route, array( 'title' => 'Renamed' ) )->get_data();
$observations['renamed'] = array( $rename['id'] === $first, $rename['title']['raw'], $rename['content']['raw'] );

wp_set_current_user( 0 );
$observations['public'] = array( is_post_publicly_viewable( $front ), is_post_publicly_viewable( $staff ) );
$observations['menu'] = wp_list_pages( array( 'title_li' => '', 'echo' => false, 'include' => array( $front, $staff ) ) );
$observations['draft'] = workflow_request( 'GET', $route )->get_status();
wp_set_current_user( (int) get_user_by( 'login', 'reader' )->ID );
$observations['denied'] = workflow_request( 'POST', $route, array( 'title' => 'Denied' ) )->get_status();
$observations['title'] = get_post_field( 'post_title', $first, 'raw' );
$observations['restricted'] = array( current_user_can( 'manage_options' ), current_user_can( 'install_plugins' ) );

wp_set_current_user( 1 );
workflow_request( 'POST', 'pages/' . $front, array( 'status' => 'draft' ) );
$observations['withdrawn'] = is_post_publicly_viewable( $front );
echo wp_json_encode( $observations );
