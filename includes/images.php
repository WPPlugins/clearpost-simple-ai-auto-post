<?php
/**
 * Image search and selection REST endpoints
 *
 * @package Simple_Ai_Auto_Post
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register REST API routes for image search and selection
 */
function saiap_register_image_routes() {
	register_rest_route(
		'simple-ai-auto-post/v1',
		'/image-search',
		array(
			'methods'             => 'GET',
			'callback'            => 'saiap_handle_image_search',
			'permission_callback' => function () {
				return current_user_can( 'edit_posts' );
			},
			'args'                => array(
				'q'   => array(
					'required' => true,
					'type'     => 'string',
				),
				'num' => array(
					'required' => false,
					'type'     => 'integer',
					'default'  => 3,
				),
			),
		)
	);

	register_rest_route(
		'simple-ai-auto-post/v1',
		'/image-select',
		array(
			'methods'             => 'POST',
			'callback'            => 'saiap_handle_image_select',
			'permission_callback' => function () {
				return current_user_can( 'edit_posts' );
			},
			'args'                => array(
				'postId'            => array(
					'required' => true,
					'type'     => 'integer',
				),
				'imageUrl'          => array(
					'required' => true,
					'type'     => 'string',
				),
				'alt'               => array(
					'required' => false,
					'type'     => 'string',
					'default'  => '',
				),
				'sourceAttribution' => array(
					'required' => false,
					'type'     => 'object',
					'default'  => array(),
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'saiap_register_image_routes' );

/**
 * Build premium image search URL
 *
 * @param string $q   Query
 * @param int    $num Number of results (max 5 on premium)
 * @return string URL
 */
function saiap_build_premium_image_search_url( $q, $num = 3 ) {
	$license_key = get_option( 'saiap_license_key' );
	$domain      = function_exists( 'saiap_get_server_host' ) ? saiap_get_server_host() : wp_parse_url( home_url(), PHP_URL_HOST );

	$args = array(
		'q'           => (string) $q,
		'num'         => min( absint( $num ) ?: 3, 5 ),
		'license_key' => (string) $license_key,
		'domain'      => (string) $domain,
	);

	return add_query_arg( $args, 'https://saiap.gopurposego.com/api/images/search' );
}

/**
 * Programmatic image search helper (premium service)
 *
 * @param string $query
 * @param int    $num
 * @return array|WP_Error Normalized results or error
 */
function saiap_image_search( $query, $num = 3 ) {
	$q = sanitize_text_field( (string) $query );
	if ( $q === '' ) {
		return new WP_Error( 'invalid_query', __( 'Missing query', 'clearpost-simple-ai-auto-post' ) );
	}

	$url = saiap_build_premium_image_search_url( $q, $num );
	$response = wp_remote_get( $url, array( 'timeout' => 15 ) );
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'remote_error', $response->get_error_message() );
	}

	$code = wp_remote_retrieve_response_code( $response );
	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( 200 !== $code || ! isset( $body['results'] ) || ! is_array( $body['results'] ) ) {
		$message = isset( $body['error'] ) ? $body['error'] : __( 'Image search failed', 'clearpost-simple-ai-auto-post' );
		return new WP_Error( 'bad_response', $message );
	}

	$sanitized = array();
	foreach ( array_slice( $body['results'], 0, min( absint( $num ) ?: 3, 3 ) ) as $item ) {
		$sanitized[] = array(
			'thumbnailUrl'  => esc_url_raw( $item['thumbnailUrl'] ?? '' ),
			'fullImageUrl'  => esc_url_raw( $item['fullImageUrl'] ?? '' ),
			'title'         => sanitize_text_field( $item['title'] ?? '' ),
			'sourcePageUrl' => esc_url_raw( $item['sourcePageUrl'] ?? '' ),
		);
	}

	return $sanitized;
}

/**
 * Download image and set as featured image for a post (helper)
 *
 * @param int    $post_id
 * @param string $image_url
 * @param string $alt
 * @param array  $attrib { sourcePageUrl?: string, title?: string }
 * @return int|WP_Error Attachment ID or error
 */
function saiap_set_featured_image_from_url( $post_id, $image_url, $alt = '', $attrib = array() ) {
	$post_id  = absint( $post_id );
	$imageUrl = esc_url_raw( (string) $image_url );
	$alt      = sanitize_text_field( (string) $alt );
	$attrib   = is_array( $attrib ) ? $attrib : array();

	if ( ! $post_id || ! get_post( $post_id ) ) {
		return new WP_Error( 'invalid_post', __( 'Invalid post', 'clearpost-simple-ai-auto-post' ) );
	}
	if ( empty( $imageUrl ) ) {
		return new WP_Error( 'invalid_url', __( 'Invalid image URL', 'clearpost-simple-ai-auto-post' ) );
	}

	// Sideload
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$tmp = download_url( $imageUrl );
	if ( is_wp_error( $tmp ) ) {
		return new WP_Error( 'download_failed', $tmp->get_error_message() );
	}

	$file_array = array(
		'name'     => basename( wp_parse_url( $imageUrl, PHP_URL_PATH ) ) ?: 'image.jpg',
		'tmp_name' => $tmp,
	);

	$overrides = array( 'test_form' => false );
    $results   = wp_handle_sideload( $file_array, $overrides );
    if ( isset( $results['error'] ) ) {
        wp_delete_file( $tmp );
        return new WP_Error( 'sideload_failed', $results['error'] );
    }

	$filename    = $results['file'];
	$wp_filetype = wp_check_filetype( $filename, null );
	$attachment  = array(
		'post_mime_type' => $wp_filetype['type'],
		'post_title'     => sanitize_file_name( wp_basename( $filename ) ),
		'post_content'   => '',
		'post_status'    => 'inherit',
	);
	$attach_id = wp_insert_attachment( $attachment, $filename, $post_id );
	if ( is_wp_error( $attach_id ) ) {
		return new WP_Error( 'attachment_failed', $attach_id->get_error_message() );
	}

	$attach_data = wp_generate_attachment_metadata( $attach_id, $filename );
	wp_update_attachment_metadata( $attach_id, $attach_data );

	if ( ! empty( $alt ) ) {
		update_post_meta( $attach_id, '_wp_attachment_image_alt', $alt );
	}
	if ( is_array( $attrib ) ) {
		$source_url   = isset( $attrib['sourcePageUrl'] ) ? esc_url_raw( $attrib['sourcePageUrl'] ) : '';
		$source_title = isset( $attrib['title'] ) ? sanitize_text_field( $attrib['title'] ) : '';
		if ( $source_url ) {
			update_post_meta( $attach_id, '_saiap_image_source_url', $source_url );
		}
		if ( $source_title ) {
			update_post_meta( $attach_id, '_saiap_image_source_title', $source_title );
		}
	}

	set_post_thumbnail( $post_id, $attach_id );

	return $attach_id;
}

/**
 * Attach first image result from a query
 *
 * @param int    $post_id
 * @param string $query
 * @return int|WP_Error Attachment ID or error
 */
function saiap_attach_first_image_result( $post_id, $query ) {
	$results = saiap_image_search( $query, 3 );
	if ( is_wp_error( $results ) ) {
		return $results;
	}
	foreach ( (array) $results as $item ) {
		if ( ! empty( $item['fullImageUrl'] ) ) {
			return saiap_set_featured_image_from_url(
				$post_id,
				$item['fullImageUrl'],
				isset( $item['title'] ) ? $item['title'] : '',
				array(
					'sourcePageUrl' => isset( $item['sourcePageUrl'] ) ? $item['sourcePageUrl'] : '',
					'title'         => isset( $item['title'] ) ? $item['title'] : '',
				)
			);
		}
	}
	return new WP_Error( 'no_image_found', __( 'No valid images found', 'clearpost-simple-ai-auto-post' ) );
}

/**
 * Image search
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function saiap_handle_image_search( WP_REST_Request $request ) {
	$q   = sanitize_text_field( $request->get_param( 'q' ) );
	$num = absint( $request->get_param( 'num' ) ) ?: 3;
	if ( empty( $q ) ) {
		return new WP_Error( 'invalid_query', __( 'Missing query', 'clearpost-simple-ai-auto-post' ), array( 'status' => 400 ) );
	}

	$results = saiap_image_search( $q, $num );
	if ( is_wp_error( $results ) ) {
		return new WP_Error( $results->get_error_code(), $results->get_error_message(), array( 'status' => 502 ) );
	}
	return rest_ensure_response( array( 'results' => $results ) );
}

/**
 * Download image and set as featured image for a post
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function saiap_handle_image_select( WP_REST_Request $request ) {
	$post_id  = absint( $request->get_param( 'postId' ) );
	$imageUrl = esc_url_raw( $request->get_param( 'imageUrl' ) );
	$alt      = sanitize_text_field( $request->get_param( 'alt' ) );
	$attrib   = $request->get_param( 'sourceAttribution' );

	if ( ! $post_id || ! get_post( $post_id ) ) {
		return new WP_Error( 'invalid_post', __( 'Invalid post', 'clearpost-simple-ai-auto-post' ), array( 'status' => 400 ) );
	}
	if ( empty( $imageUrl ) ) {
		return new WP_Error( 'invalid_url', __( 'Invalid image URL', 'clearpost-simple-ai-auto-post' ), array( 'status' => 400 ) );
	}

	$attach_id = saiap_set_featured_image_from_url( $post_id, $imageUrl, $alt, is_array( $attrib ) ? $attrib : array() );
	if ( is_wp_error( $attach_id ) ) {
		return new WP_Error( $attach_id->get_error_code(), $attach_id->get_error_message(), array( 'status' => 500 ) );
	}
	return rest_ensure_response( array( 'attachmentId' => $attach_id ) );
}


