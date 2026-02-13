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
		'/inline-images/process',
		array(
			'methods'             => 'POST',
			'callback'            => 'saiap_handle_inline_images_process',
			// Authentication is handled via an HMAC token in the request.
			'permission_callback' => '__return_true',
			'args'                => array(
				'post_id' => array(
					'required' => true,
					'type'     => 'integer',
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
 * Build image search URL
 *
 * @param string $q   Query
 * @param int    $num Number of results (max 5 on premium)
 * @param array  $exclude_urls URLs to exclude from search results.
 * @return string URL
 */
function saiap_build_premium_image_search_url( $q, $num = 3, $exclude_urls = array() ) {
	$license_key = get_option( 'saiap_license_key' );
	$domain      = function_exists( 'saiap_get_server_host' ) ? saiap_get_server_host() : wp_parse_url( home_url(), PHP_URL_HOST );

	$exclude = array();
	if ( ! empty( $exclude_urls ) && is_array( $exclude_urls ) ) {
		$exclude = array_slice(
			array_values(
				array_unique(
					array_filter(
						array_map(
							static function ( $url ) {
								return sanitize_text_field( (string) $url );
							},
							$exclude_urls
						)
					)
				)
			),
			0,
			15 // cap to keep query size manageable.
		);
	}

	$args = array(
		'q'           => (string) $q,
		'num'         => min( absint( $num ) ?: 3, 5 ),
		'license_key' => (string) $license_key,
		'domain'      => (string) $domain,
	);

	if ( ! empty( $exclude ) ) {
		$args['exclude'] = $exclude;
	}

	return add_query_arg( $args, 'https://saiap.gopurposego.com/api/images/search' );
}

/**
 * Programmatic image search helper
 *
 * @param string $query
 * @param int    $num
 * @param array  $exclude_urls URLs to exclude (already used images).
 * @return array|WP_Error Normalized results or error
 */
function saiap_image_search( $query, $num = 3, $exclude_urls = array() ) {
	$q = sanitize_text_field( (string) $query );
	if ( $q === '' ) {
		return new WP_Error( 'invalid_query', __( 'Missing query', 'clearpost-simple-ai-auto-post' ) );
	}

	$url = saiap_build_premium_image_search_url( $q, $num, $exclude_urls );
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
 * Generate a SHA256 hash for a file path.
 *
 * @param string $file_path
 * @return string|null
 */
function saiap_generate_file_hash( $file_path ) {
	$file_path = (string) $file_path;
	if ( '' === $file_path || ! file_exists( $file_path ) ) {
		return null;
	}

	$hash = hash_file( 'sha256', $file_path );
	return $hash ? $hash : null;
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

	$hash = saiap_generate_file_hash( $filename );
	if ( $hash ) {
		update_post_meta( $attach_id, '_saiap_image_hash', $hash );
	}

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
 * Download image and create attachment for inline use (does NOT set featured image)
 *
 * @param int    $post_id
 * @param string $image_url
 * @param string $alt
 * @param array  $attrib { sourcePageUrl?: string, title?: string }
 * @return int|WP_Error Attachment ID or error
 */
function saiap_create_image_attachment_from_url( $post_id, $image_url, $alt = '', $attrib = array() ) {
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
		'post_parent'    => $post_id,
	);
	$attach_id = wp_insert_attachment( $attachment, $filename, $post_id );
	if ( is_wp_error( $attach_id ) ) {
		return new WP_Error( 'attachment_failed', $attach_id->get_error_message() );
	}

	$attach_data = wp_generate_attachment_metadata( $attach_id, $filename );
	wp_update_attachment_metadata( $attach_id, $attach_data );

	$hash = saiap_generate_file_hash( $filename );
	if ( $hash ) {
		update_post_meta( $attach_id, '_saiap_image_hash', $hash );
	}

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

/**
 * Build a core/image block HTML string for a given attachment.
 *
 * @param int    $attachment_id Attachment ID.
 * @param string $alt           Alt text override (optional).
 * @param string $size_slug     Image size slug.
 * @return string
 */
function saiap_build_core_image_block_html( $attachment_id, $alt = '', $size_slug = 'large' ) {
	$attachment_id = absint( $attachment_id );
	if ( ! $attachment_id ) {
		return '';
	}

	if ( $alt !== '' ) {
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
	}

	$image_src = wp_get_attachment_image_url( $attachment_id, $size_slug );
	if ( ! $image_src ) {
		return '';
	}

	$alt_text = $alt !== '' ? $alt : get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );

	$img_html = sprintf(
		'<img src="%s" alt="%s" class="wp-image-%d" />',
		esc_url( $image_src ),
		esc_attr( $alt_text ),
		$attachment_id
	);

	// Wrap image in canonical Gutenberg figure markup for core/image blocks.
	$figure_classes = array( 'wp-block-image' );
	if ( is_string( $size_slug ) && '' !== $size_slug ) {
		$figure_classes[] = 'size-' . sanitize_html_class( $size_slug );
	}
	$figure_html = '<figure class="' . esc_attr( implode( ' ', $figure_classes ) ) . '">' . $img_html . '</figure>';

	$attrs = array(
		'id'            => $attachment_id,
		'sizeSlug'      => $size_slug,
		'linkDestination' => 'none',
	);

	$block_open = '<!-- wp:image ' . wp_json_encode( $attrs ) . ' -->';
	$block_close = '<!-- /wp:image -->';

	return $block_open . $figure_html . $block_close;
}

/**
 * Insert a block into content based on a structured selector.
 *
 * @param string $content
 * @param array  $selector
 * @param string $position
 * @param string $block_html
 * @param int    $paragraph_occurrence
 * @return string|WP_Error
 */
function saiap_insert_block_by_selector( $content, $selector, $position, $block_html, $paragraph_occurrence = 1 ) {
	if ( ! is_string( $content ) || '' === $content ) {
		return $content;
	}
	$blocks = parse_blocks( $content );
	if ( ! is_array( $blocks ) ) {
		return $content;
	}

	$insertion_index = saiap_resolve_block_insertion_index( $blocks, $selector, $position, $paragraph_occurrence );
	if ( null === $insertion_index ) {
		return $content;
	}

	$new_blocks = parse_blocks( $block_html );
	if ( empty( $new_blocks ) ) {
		return $content;
	}

	array_splice( $blocks, $insertion_index, 0, $new_blocks );

	return serialize_blocks( $blocks );
}

/**
 * Resolve a selector + position to a concrete block insertion index.
 *
 * @param array $blocks Parsed blocks.
 * @param array $selector
 * @param string $position
 * @param int    $paragraph_occurrence
 * @return int|null
 */
function saiap_resolve_block_insertion_index( $blocks, $selector, $position, $paragraph_occurrence = 1 ) {
	if ( ! is_array( $blocks ) ) {
		return null;
	}

	if ( ! isset( $selector['level'], $selector['occurrence'] ) ) {
		return null;
	}

	$level      = (int) $selector['level'];
	$occurrence = max( 1, (int) $selector['occurrence'] );
	$current    = 0;
	$target_idx = null;

	foreach ( $blocks as $idx => $block ) {
		$name = isset( $block['blockName'] ) ? $block['blockName'] : '';
		if ( 'core/heading' === $name ) {
			$attrs_level = isset( $block['attrs']['level'] ) ? (int) $block['attrs']['level'] : 2;
			if ( $attrs_level === $level ) {
				$current++;
				if ( $current === $occurrence ) {
					$target_idx = $idx;
					break;
				}
			}
		}
	}

	if ( null === $target_idx ) {
		return null;
	}

	if ( 'after_heading' === $position ) {
		return $target_idx + 1;
	}

	// Determine section range: from heading to just before next heading of same or higher level.
	$end_idx = count( $blocks );
	for ( $i = $target_idx + 1; $i < count( $blocks ); $i++ ) {
		$name = isset( $blocks[ $i ]['blockName'] ) ? $blocks[ $i ]['blockName'] : '';
		if ( 'core/heading' === $name ) {
			$attrs_level = isset( $blocks[ $i ]['attrs']['level'] ) ? (int) $blocks[ $i ]['attrs']['level'] : 2;
			if ( $attrs_level <= $level ) {
				$end_idx = $i;
				break;
			}
		}
	}

	if ( 'end_of_section' === $position ) {
		return $end_idx;
	}

	// after_first_paragraph_in_section
	$para_target = max( 1, (int) $paragraph_occurrence );
	$para_seen   = 0;
	for ( $i = $target_idx + 1; $i < $end_idx; $i++ ) {
		$name = isset( $blocks[ $i ]['blockName'] ) ? $blocks[ $i ]['blockName'] : '';
		if ( 'core/paragraph' === $name ) {
			$para_seen++;
			if ( $para_seen === $para_target ) {
				return $i + 1;
			}
		}
	}

	// Fallback: after heading.
	return $target_idx + 1;
}

/**
 * AJAX handler that reports inline image processing status for a post.
 *
 * @return void
 */
function saiap_ajax_inline_images_status() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error(
			array(
				'error' => 'forbidden',
			),
			403
		);
	}

	$nonce_valid = check_ajax_referer( 'saiap_inline_images_status', 'nonce', false );
	if ( false === $nonce_valid ) {
		wp_send_json_error(
			array(
				'error' => 'invalid_nonce',
			),
			403
		);
	}

	$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
	if ( ! $post_id || ! get_post( $post_id ) ) {
		wp_send_json_error(
			array(
				'error' => 'invalid_post',
			),
			400
		);
	}

	$status = get_post_meta( $post_id, '_saiap_inline_images_status', true );
	if ( empty( $status ) ) {
		$status = 'none';
	}

	$inserted_ids = get_post_meta( $post_id, '_saiap_inline_images_inserted_ids', true );
	if ( ! is_array( $inserted_ids ) ) {
		$inserted_ids = array();
	}

	$sanitized_ids  = array_filter( array_map( 'absint', $inserted_ids ) );
	$inserted_count = count( $sanitized_ids );
	$last_error     = (string) get_post_meta( $post_id, '_saiap_inline_images_last_error', true );

	wp_send_json_success(
		array(
			'status'        => $status,
			'insertedCount' => $inserted_count,
			'lastError'     => $last_error,
		)
	);
}
add_action( 'wp_ajax_saiap_inline_images_status', 'saiap_ajax_inline_images_status' );

/**
 * Process inline image tasks for a post: search, sideload, and insert blocks.
 *
 * @param int $post_id
 * @return void
 */
function saiap_inline_images_process_post( $post_id, $source = 'rest' ) {
	$post_id = absint( $post_id );
	if ( ! $post_id || ! get_post( $post_id ) ) {
		return;
	}

	$lock_value = get_post_meta( $post_id, '_saiap_inline_images_lock', true );
	$now        = time();
	if ( $lock_value && ( $now - (int) $lock_value ) < 600 ) {
		// Another process is running or lock is fresh.
		return;
	}
	update_post_meta( $post_id, '_saiap_inline_images_lock', $now );

	$raw_tasks = get_post_meta( $post_id, '_saiap_inline_images_tasks_v1', true );
	if ( is_string( $raw_tasks ) ) {
		$tasks = json_decode( $raw_tasks, true );
	} else {
		$tasks = $raw_tasks;
	}

	if ( ! is_array( $tasks ) || empty( $tasks ) ) {
		update_post_meta( $post_id, '_saiap_inline_images_status', 'done' );
		delete_post_meta( $post_id, '_saiap_inline_images_lock' );
		return;
	}

	// Safety: cap max images per post.
	$tasks = array_slice( $tasks, 0, 5 );
	$tasks_received = count( $tasks );
	$start_time     = microtime( true );

	if ( function_exists( 'saiap_track_event' ) ) {
		saiap_track_event(
			'inline_images_process_started',
			array(
				'post_id'    => $post_id,
				'source'     => $source,
				'task_count' => count( $tasks ),
			)
		);
	}

	$content = get_post_field( 'post_content', $post_id );
	if ( ! is_string( $content ) ) {
		$content = '';
	}

	$updated_content = $content;
	$inserted_urls   = array();
	$inserted_hashes = get_post_meta( $post_id, '_saiap_inline_images_hashes', true );
	if ( ! is_array( $inserted_hashes ) ) {
		$inserted_hashes = array();
	}
	$inserted_ids = array();
	$errors       = array();

	// Seed duplicate detection with featured image source (if any) so we don't
	// insert the same image inline that is already used as the featured image.
	$featured_id = get_post_thumbnail_id( $post_id );
	if ( $featured_id ) {
		$featured_source = get_post_meta( $featured_id, '_saiap_image_source_url', true );
		if ( $featured_source ) {
			$inserted_urls[] = (string) $featured_source;
		}
		$featured_url = wp_get_attachment_url( $featured_id );
		if ( $featured_url ) {
			$inserted_urls[] = (string) $featured_url;
		}
		$featured_hash = get_post_meta( $featured_id, '_saiap_image_hash', true );
		if ( $featured_hash ) {
			$inserted_hashes[] = (string) $featured_hash;
		}
	}

	$task_index = 0;
	foreach ( $tasks as $task ) {
		$task_index++;

		if ( ! is_array( $task ) ) {
			continue;
		}
		$query    = isset( $task['query'] ) ? (string) $task['query'] : '';
		$alt      = isset( $task['alt'] ) ? (string) $task['alt'] : '';
		$position = isset( $task['position'] ) ? (string) $task['position'] : 'after_heading';
		$selector = isset( $task['selector'] ) && is_array( $task['selector'] ) ? $task['selector'] : array();
		$para_occ = isset( $task['paragraphOccurrence'] ) ? (int) $task['paragraphOccurrence'] : 1;

		if ( '' === trim( $query ) || empty( $selector ) ) {
			continue;
		}

		// Search for image candidates.
		$results = saiap_image_search( $query, 10, $inserted_urls );
		if ( is_wp_error( $results ) || empty( $results ) ) {
			$errors[] = $results instanceof WP_Error ? $results->get_error_message() : 'No results';
			continue;
		}

		$item = isset( $results[0] ) ? $results[0] : null;
		if ( ! $item || empty( $item['fullImageUrl'] ) ) {
			$errors[] = 'No fullImageUrl in result';
			continue;
		}

		$url         = (string) $item['fullImageUrl'];
		$source_page = isset( $item['sourcePageUrl'] ) ? (string) $item['sourcePageUrl'] : '';

		// Skip if we've already used this source page or image URL
		// (including the featured image source, which was seeded above).
		if ( in_array( $source_page, $inserted_urls, true ) || in_array( $url, $inserted_urls, true ) ) {
			continue;
		}

		$attach_id = saiap_create_image_attachment_from_url(
			$post_id,
			$url,
			$alt,
			array(
				'sourcePageUrl' => isset( $item['sourcePageUrl'] ) ? $item['sourcePageUrl'] : '',
				'title'         => isset( $item['title'] ) ? $item['title'] : '',
			)
		);

		if ( is_wp_error( $attach_id ) ) {
			$errors[] = $attach_id->get_error_message();
			continue;
		}

		$attach_hash = get_post_meta( $attach_id, '_saiap_image_hash', true );
		if ( $attach_hash && in_array( (string) $attach_hash, $inserted_hashes, true ) ) {
			wp_delete_attachment( $attach_id, true );
			$errors[] = 'Duplicate image detected';
			continue;
		}

		$block_html = saiap_build_core_image_block_html( $attach_id, $alt, 'large' );
		if ( '' === $block_html ) {
			wp_delete_attachment( $attach_id, true );
			continue;
		}

		$new_content = saiap_insert_block_by_selector( $updated_content, $selector, $position, $block_html, $para_occ );
		if ( is_wp_error( $new_content ) ) {
			$errors[] = $new_content->get_error_message();
			continue;
		}

		$updated_content = $new_content;
		// Track both the image URL and source page so we skip future duplicates.
		if ( $url ) {
			$inserted_urls[] = $url;
		}
		if ( $source_page ) {
			$inserted_urls[] = $source_page;
		}
		if ( $attach_hash ) {
			$inserted_hashes[] = (string) $attach_hash;
		}
		$inserted_ids[] = (int) $attach_id;

		/**
		 * Fires when an inline image has been inserted for a post.
		 *
		 * @param int   $post_id      Post ID.
		 * @param int   $attachment_id Attachment ID.
		 * @param array $task         Original task payload.
		 */
		do_action( 'saiap_inline_image_inserted', $post_id, $attach_id, $task );
	}

	if ( $updated_content !== $content ) {
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => $updated_content,
			)
		);
	}

	if ( ! empty( $inserted_ids ) ) {
		update_post_meta( $post_id, '_saiap_inline_images_inserted_ids', array_map( 'absint', $inserted_ids ) );
		update_post_meta( $post_id, '_saiap_inline_images_hashes', array_values( array_unique( array_filter( $inserted_hashes ) ) ) );
		update_post_meta( $post_id, '_saiap_inline_images_status', 'done' );
	} else {
		update_post_meta( $post_id, '_saiap_inline_images_status', 'error' );
	}

	if ( ! empty( $errors ) ) {
		update_post_meta( $post_id, '_saiap_inline_images_last_error', implode( '; ', array_unique( $errors ) ) );

		/**
		 * Fires when inline image insertion fails for a post.
		 *
		 * @param int   $post_id Post ID.
		 * @param array $errors  Array of error messages.
		 */
		do_action( 'saiap_inline_image_failed', $post_id, $errors );
	}

	if ( function_exists( 'saiap_track_event' ) ) {
		saiap_track_event(
			'inline_images_process_completed',
			array(
				'post_id'        => $post_id,
				'source'         => $source,
				'inserted_count' => count( $inserted_ids ),
				'error_count'    => count( $errors ),
			)
		);
	}

	// Report results to premium backend for observability.
	saiap_report_inline_images_result(
		$post_id,
		$tasks_received,
		count( $inserted_ids ),
		$errors,
		$start_time,
		$source
	);

	delete_post_meta( $post_id, '_saiap_inline_images_lock' );
}

/**
 * Report inline image processing results to premium backend.
 *
 * Fire-and-forget POST to premium for observability.
 *
 * @param int    $post_id         Post ID.
 * @param int    $tasks_received  Number of tasks received.
 * @param int    $images_inserted Number of images successfully inserted.
 * @param array  $errors          Array of error messages.
 * @param float  $start_time      Microtime when processing started.
 * @param string $source          Processing source (rest or cron).
 * @return void
 */
function saiap_report_inline_images_result( $post_id, $tasks_received, $images_inserted, $errors, $start_time, $source ) {
	$domain      = function_exists( 'saiap_get_server_host' ) ? saiap_get_server_host() : wp_parse_url( home_url(), PHP_URL_HOST );
	$duration_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );

	$url = defined( 'SAIAP_PREMIUM_API_URL' ) ? SAIAP_PREMIUM_API_URL : 'https://saiap.gopurposego.com';
	$url = trailingslashit( $url ) . 'api/inline-images/report';

	$body = array(
		'domain'          => $domain,
		'post_id'         => $post_id,
		'tasks_received'  => $tasks_received,
		'tasks_processed' => $tasks_received, // All tasks are attempted.
		'images_inserted' => $images_inserted,
		'errors'          => array_slice( (array) $errors, 0, 10 ), // Cap errors sent.
		'duration_ms'     => $duration_ms,
		'source'          => $source,
	);

	// Fire-and-forget POST.
	wp_remote_post(
		$url,
		array(
			'blocking' => false,
			'timeout'  => 1,
			'body'     => wp_json_encode( $body ),
			'headers'  => array(
				'Content-Type' => 'application/json',
			),
		)
	);
}

/**
 * REST handler for inline image processing.
 *
 * @param WP_REST_Request $request
 * @return WP_REST_Response
 */
function saiap_handle_inline_images_process( WP_REST_Request $request ) {
	$post_id   = absint( $request->get_param( 'post_id' ) );
	$timestamp = (int) $request->get_param( 'timestamp' );
	$token     = (string) $request->get_param( 'token' );

	if ( ! $post_id || ! get_post( $post_id ) ) {
		return new WP_REST_Response(
			array(
				'success' => false,
				'error'   => 'invalid_post',
			),
			400
		);
	}

	// Basic replay protection: require recent timestamp (5 minute window).
	$now = time();
	if ( ! $timestamp || abs( $now - $timestamp ) > 5 * MINUTE_IN_SECONDS ) {
		return new WP_REST_Response(
			array(
				'success' => false,
				'error'   => 'invalid_timestamp',
			),
			403
		);
	}

	// Validate HMAC token.
	$secret    = saiap_inline_images_hmac_secret();
	$expected  = hash_hmac( 'sha256', $post_id . '|' . $timestamp, $secret );
	$is_valid  = hash_equals( $expected, $token );

	if ( ! $is_valid ) {
		return new WP_REST_Response(
			array(
				'success' => false,
				'error'   => 'invalid_token',
			),
			403
		);
	}

	saiap_inline_images_process_post( $post_id, 'rest' );

	return new WP_REST_Response(
		array(
			'success' => true,
		),
		200
	);
}

/**
 * Trigger asynchronous inline image processing via fire-and-forget HTTP.
 *
 * @param int $post_id
 * @return void
 */
function saiap_trigger_inline_images_async( $post_id ) {
	$post_id = absint( $post_id );
	if ( ! $post_id ) {
		return;
	}

	$url = rest_url( 'simple-ai-auto-post/v1/inline-images/process' );

	$timestamp = time();
	$secret    = saiap_inline_images_hmac_secret();
	$token     = hash_hmac( 'sha256', $post_id . '|' . $timestamp, $secret );

	$args = array(
		'blocking' => false,
		'timeout'  => 1,
		'body'     => array(
			'post_id'   => $post_id,
			'timestamp' => $timestamp,
			'token'     => $token,
		),
	);

	$response = wp_remote_post( $url, $args );

	// If loopback fails, schedule a one-time cron event as backup.
	if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) >= 300 ) {
		if ( ! wp_next_scheduled( 'saiap_inline_images_cron_event', array( $post_id ) ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'saiap_inline_images_cron_event', array( $post_id ) );
		}
	}
}

/**
 * Cron handler for inline images backup processing.
 *
 * @param int $post_id
 * @return void
 */
function saiap_inline_images_cron_handler( $post_id ) {
	saiap_inline_images_process_post( $post_id, 'cron' );
}
add_action( 'saiap_inline_images_cron_event', 'saiap_inline_images_cron_handler' );


/**
 * Get secret used for inline images HMAC.
 *
 * @return string
 */
function saiap_inline_images_hmac_secret() {
	// Tie to site-specific salts.
	return wp_salt( 'saiap_inline_images' );
}


