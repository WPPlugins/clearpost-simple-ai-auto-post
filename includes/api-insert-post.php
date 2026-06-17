<?php
/**
 * Insert post REST endpoint for backend push generation
 *
 * Allows the premium backend to push generated posts directly to WordPress.
 * Authenticated via X-License-Key header matching the stored license key.
 *
 * @package Simple_Ai_Auto_Post
 * @since 2.1.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register REST API route for inserting posts.
 */
function saiap_register_insert_post_route() {
	register_rest_route(
		'clearpost/v1',
		'/insert-post',
		array(
			'methods'             => 'POST',
			'callback'            => 'saiap_handle_insert_post',
			'permission_callback' => 'saiap_verify_insert_post_permission',
			'args'                => array(
				'title'      => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'content'    => array(
					'required' => true,
					'type'     => 'string',
				),
				'status'     => array(
					'required' => false,
					'type'     => 'string',
					'default'  => 'draft',
					'enum'     => array( 'draft', 'publish', 'pending' ),
				),
				'categories' => array(
					'required' => false,
					'type'     => 'array',
					'default'  => array(),
					'items'    => array( 'type' => 'string' ),
				),
				'tags'       => array(
					'required' => false,
					'type'     => 'array',
					'default'  => array(),
					'items'    => array( 'type' => 'string' ),
				),
				'meta'       => array(
					'required' => false,
					'type'     => 'object',
					'default'  => array(),
				),
				'link'       => array(
					'required' => false,
					'type'     => 'string',
				),
				'link_title' => array(
					'required' => false,
					'type'     => 'string',
				),
				'session_id' => array(
					'required' => false,
					'type'     => 'string',
					'default'  => '',
				),
				'post_id'    => array(
					'required' => false,
					'type'     => 'integer',
				),
				'faq_schema' => array(
					'required' => false,
					'type'     => 'string',
					'default'  => '',
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'saiap_register_insert_post_route' );

/**
 * Verify that the request has a valid license key.
 *
 * Uses the same authentication pattern as cron-trigger.php.
 *
 * @param WP_REST_Request $request The REST request.
 * @return bool|WP_Error True if valid, WP_Error otherwise.
 */
function saiap_verify_insert_post_permission( $request ) {
	$license_key_header = $request->get_header( 'X-License-Key' );

	if ( empty( $license_key_header ) ) {
		return new WP_Error(
			'missing_license_key',
			'X-License-Key header is required',
			array( 'status' => 401 )
		);
	}

	$stored_license_key = get_option( 'saiap_license_key', '' );

	if ( empty( $stored_license_key ) ) {
		return new WP_Error(
			'no_license_configured',
			'No license key configured on this site',
			array( 'status' => 403 )
		);
	}

	if ( ! hash_equals( $stored_license_key, $license_key_header ) ) {
		return new WP_Error(
			'invalid_license_key',
			'Invalid license key',
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Handle the insert post request.
 *
 * Creates a WordPress post from backend-generated content.
 *
 * @param WP_REST_Request $request The REST request.
 * @return WP_REST_Response|WP_Error The response.
 */
function saiap_handle_insert_post( $request ) {
	$title      = $request->get_param( 'title' );
	$content    = $request->get_param( 'content' );
	$status     = $request->get_param( 'status' );
	$categories = $request->get_param( 'categories' );
	$tags       = $request->get_param( 'tags' );
	$meta       = $request->get_param( 'meta' );
	$link       = $request->get_param( 'link' );
	$link_title = $request->get_param( 'link_title' );
	$session_id = $request->get_param( 'session_id' );
	$faq_schema = $request->get_param( 'faq_schema' );

	// Dedup against the plugin pull path (FIX-PluginPullsContent). When backend
	// push and plugin pull race within the claim TTL window, both paths can try
	// to insert the same calendar item. The puller in includes/post-puller.php
	// stamps each pulled post with `_clearpost_calendar_item_id` post meta.
	// If we see a row with that meta already, return the existing post_id and
	// flag `already_delivered`. Backend treats it as success and adopts the
	// wp_post_id without creating a duplicate.
	$calendar_item_id = is_array( $meta ) && ! empty( $meta['_clearpost_calendar_item_id'] )
		? sanitize_text_field( $meta['_clearpost_calendar_item_id'] )
		: '';
	if ( ! empty( $calendar_item_id ) ) {
		$existing_pulled = get_posts(
			array(
				'meta_key'       => '_clearpost_calendar_item_id',
				'meta_value'     => $calendar_item_id,
				'post_type'      => 'post',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		if ( ! empty( $existing_pulled ) ) {
			$existing_id = (int) $existing_pulled[0];
			// Return image_agent_credentials even for already-delivered posts so the
			// cron can still run the image agent. Plugin pull often wins the push race
			// on active sites, and without credentials the image agent never fires.
			$already_delivered_credentials = null;
			if ( ! empty( $session_id ) && function_exists( 'saiap_generate_image_agent_hmac' ) ) {
				$hmac                          = saiap_generate_image_agent_hmac( $existing_id );
				$already_delivered_credentials = array(
					'wp_rest_url' => rest_url( 'simple-ai-auto-post/v1' ),
					'timestamp'   => $hmac['timestamp'],
					'token'       => $hmac['token'],
				);
			}
			return rest_ensure_response(
				array(
					'success'                 => true,
					'post_id'                 => $existing_id,
					'post_status'             => get_post_status( $existing_id ),
					'already_delivered'       => true,
					'edit_url'                => get_edit_post_link( $existing_id, '' ),
					'permalink'               => get_permalink( $existing_id ),
					'image_agent_credentials' => $already_delivered_credentials,
				)
			);
		}
	}

	// Respect review_before_publish setting.
	$review_first = get_option( 'saiap_review_before_publish', false );
	if ( $review_first && 'publish' === $status ) {
		$status = 'draft';
	}

	// Validate categories exist (don't auto-create).
	$category_ids = array();
	if ( ! empty( $categories ) ) {
		foreach ( $categories as $category_name ) {
			$term = get_term_by( 'name', $category_name, 'category' );
			if ( ! $term ) {
				// Try case-insensitive search.
				$term = saiap_get_term_by_name_case_insensitive( $category_name, 'category' );
			}
			if ( ! $term ) {
				return new WP_Error(
					'CATEGORY_NOT_FOUND',
					sprintf( "Category '%s' not found", $category_name ),
					array( 'status' => 400 )
				);
			}
			$category_ids[] = $term->term_id;
		}
	}

	// Validate tags exist or create them (tags are less strict).
	$tag_ids = array();
	if ( ! empty( $tags ) ) {
		foreach ( $tags as $tag_name ) {
			$term = get_term_by( 'name', $tag_name, 'post_tag' );
			if ( ! $term ) {
				// Try case-insensitive search.
				$term = saiap_get_term_by_name_case_insensitive( $tag_name, 'post_tag' );
			}
			if ( ! $term ) {
				// Create the tag if it doesn't exist.
				$result = wp_insert_term( $tag_name, 'post_tag' );
				if ( is_wp_error( $result ) ) {
					return new WP_Error(
						'TAG_CREATE_FAILED',
						sprintf( "Failed to create tag '%s': %s", $tag_name, $result->get_error_message() ),
						array( 'status' => 400 )
					);
				}
				$tag_ids[] = $result['term_id'];
			} else {
				$tag_ids[] = $term->term_id;
			}
		}
	}

	// Prepare post data.
	$post_data = array(
		'post_title'   => $title,
		'post_content' => $content,
		'post_status'  => $status,
		'post_type'    => 'post',
		'post_author'  => get_option( 'saiap_post_author', 1 ),
	);

	// Set categories if provided.
	if ( ! empty( $category_ids ) ) {
		$post_data['post_category'] = $category_ids;
	}

	// If post_id provided, update existing post instead of inserting.
	$existing_post_id = $request->get_param( 'post_id' );
	if ( $existing_post_id ) {
		$existing = get_post( $existing_post_id );
		if ( ! $existing ) {
			return new WP_Error(
				'POST_NOT_FOUND',
				'Post not found',
				array( 'status' => 404 )
			);
		}
		$post_data['ID'] = $existing_post_id;
		unset( $post_data['post_author'] );
		unset( $post_data['post_type'] );
		$post_id = wp_update_post( $post_data, true );
	} else {
		$post_id = wp_insert_post( $post_data, true );
	}

	if ( is_wp_error( $post_id ) ) {
		return new WP_Error(
			'POST_INSERT_FAILED',
			'Failed to insert/update post: ' . $post_id->get_error_message(),
			array( 'status' => 500 )
		);
	}

	// Set tags if provided.
	if ( ! empty( $tag_ids ) ) {
		wp_set_post_tags( $post_id, $tag_ids, false );
	}

	// AI-based taxonomy assignment (categories/tags based on content analysis).
	// This matches the behavior of the old WordPress-initiated flow.
	$taxonomy_result = null;
	if ( function_exists( 'saiap_edit_post_taxonomy' ) ) {
		$taxonomy_res = saiap_edit_post_taxonomy( $post_id );
		if ( is_wp_error( $taxonomy_res ) ) {
			// Log but don't fail - taxonomy is best-effort.
			error_log( '[ClearPost] AI taxonomy assignment failed: ' . $taxonomy_res->get_error_message() );
			$taxonomy_result = array(
				'success' => false,
				'error'   => $taxonomy_res->get_error_message(),
			);
		} else {
			$taxonomy_result = array(
				'success' => true,
			);
		}
	}

	// Set post meta.
	if ( ! empty( $meta ) && is_array( $meta ) ) {
		foreach ( $meta as $key => $value ) {
			update_post_meta( $post_id, $key, $value );
		}
	}

	// Mark post as AI-generated (same as old flow).
	update_post_meta( $post_id, '_saiap_generated', true );

	// Store FAQ schema for JSON-LD output.
	if ( ! empty( $faq_schema ) ) {
		update_post_meta( $post_id, '_clearpost_faq_schema', $faq_schema );
	}

	// Handle ACF link field if link provided.
	if ( ! empty( $link ) ) {
		$link_field_name = get_option( 'saiap_link_field_name', '' );
		if ( ! empty( $link_field_name ) && function_exists( 'update_field' ) ) {
			update_field( $link_field_name, $link, $post_id );
		}
		// Also store as post meta for non-ACF sites.
		update_post_meta( $post_id, '_clearpost_link', $link );
		if ( ! empty( $link_title ) ) {
			update_post_meta( $post_id, '_clearpost_link_title', $link_title );
		}
	}

	// Attach featured image.
	$image_result = null;
	if ( function_exists( 'saiap_attach_first_image_result' ) ) {
		$attach_res = saiap_attach_first_image_result( $post_id, $title );
		if ( is_int( $attach_res ) && $attach_res > 0 ) {
			do_action( 'saiap_auto_image_attached', $post_id, $attach_res );
			$image_result = array(
				'success'       => true,
				'attachment_id' => $attach_res,
			);
		} elseif ( is_wp_error( $attach_res ) ) {
			do_action( 'saiap_auto_image_failed', $post_id, $attach_res );
			$image_result = array(
				'success' => false,
				'error'   => $attach_res->get_error_message(),
			);
		}
	}

	// Return image agent credentials for cron to call directly.
	// The cron has the session in-memory, so it calls the image agent
	// directly instead of via WordPress triggering the backend.
	$image_agent_credentials = null;
	if ( ! empty( $session_id ) && function_exists( 'saiap_generate_image_agent_hmac' ) ) {
		$hmac                    = saiap_generate_image_agent_hmac( $post_id );
		$image_agent_credentials = array(
			'wp_rest_url' => rest_url( 'simple-ai-auto-post/v1' ),
			'timestamp'   => $hmac['timestamp'],
			'token'       => $hmac['token'],
		);
	}

	return rest_ensure_response(
		array(
			'success'                 => true,
			'post_id'                 => $post_id,
			'post_status'             => $status,
			'edit_url'                => get_edit_post_link( $post_id, '' ),
			'permalink'               => get_permalink( $post_id ),
			'image_result'            => $image_result,
			'taxonomy_result'         => $taxonomy_result,
			'image_agent_credentials' => $image_agent_credentials,
		)
	);
}

/**
 * Case-insensitive term search.
 *
 * @param string $name     Term name to search for.
 * @param string $taxonomy Taxonomy to search in.
 * @return WP_Term|false Term object or false if not found.
 */
function saiap_get_term_by_name_case_insensitive( $name, $taxonomy ) {
	global $wpdb;

	$term_id = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT t.term_id FROM {$wpdb->terms} t
			INNER JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id
			WHERE LOWER(t.name) = LOWER(%s) AND tt.taxonomy = %s
			LIMIT 1",
			$name,
			$taxonomy
		)
	);

	if ( $term_id ) {
		return get_term( $term_id, $taxonomy );
	}

	return false;
}

/**
 * Output FAQ schema JSON-LD in the page head for posts that have it.
 */
function saiap_output_faq_schema() {
	if ( ! is_singular( 'post' ) ) {
		return;
	}

	$faq_schema = get_post_meta( get_the_ID(), '_clearpost_faq_schema', true );
	if ( empty( $faq_schema ) ) {
		return;
	}

	// Validate it's proper JSON before outputting.
	$decoded = json_decode( $faq_schema );
	if ( json_last_error() !== JSON_ERROR_NONE ) {
		return;
	}

	echo '<script type="application/ld+json">' . wp_json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . '</script>' . "\n";
}
add_action( 'wp_head', 'saiap_output_faq_schema' );
