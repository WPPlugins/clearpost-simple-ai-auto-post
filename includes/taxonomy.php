<?php
/**
 * Taxonomy Management
 *
 * This file contains all taxonomy-related functionality for automated post categorization.
 *
 * @package Simple_Ai_Auto_Post
 * @since 1.1.4
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

// Make sure this file is being included by a parent file.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Apply categories and tags to a WordPress post
 *
 * @param int $post_id The post ID to apply taxonomy to
 * @param array $categories Array of category names
 * @param array $tags Array of tag names
 * @return bool|WP_Error True on success, WP_Error on failure
 */
function saiap_apply_post_taxonomy( $post_id, $categories = array(), $tags = array() ) {
	if ( ! $post_id || ! is_numeric( $post_id ) ) {
		return new WP_Error( 'invalid_post_id', 'Invalid post ID provided' );
	}

	$post = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error( 'post_not_found', 'Post not found' );
	}

	$errors = array();
	$success_count = 0;

	// Handle categories
	if ( ! empty( $categories ) && is_array( $categories ) ) {
		$category_ids = array();
		
		foreach ( $categories as $category_name ) {
			$category_name = trim( $category_name );
			if ( empty( $category_name ) ) {
				continue;
			}

			// Check if category exists
			$category = get_term_by( 'name', $category_name, 'category' );
			
			if ( ! $category ) {
				// Create category if it doesn't exist
				$category_result = wp_insert_term( $category_name, 'category' );
				
				if ( is_wp_error( $category_result ) ) {
					$errors[] = 'Failed to create category: ' . $category_name . ' - ' . $category_result->get_error_message();
					continue;
				}
				
				$category_ids[] = $category_result['term_id'];
			} else {
				$category_ids[] = $category->term_id;
			}
		}

		// Apply categories to post
		if ( ! empty( $category_ids ) ) {
			$result = wp_set_post_terms( $post_id, $category_ids, 'category' );
			if ( is_wp_error( $result ) ) {
				$errors[] = 'Failed to apply categories: ' . $result->get_error_message();
			} else {
				$success_count += count( $category_ids );
			}
		}
	}

	// Handle tags
	if ( ! empty( $tags ) && is_array( $tags ) ) {
		$tag_ids = array();
		
		foreach ( $tags as $tag_name ) {
			$tag_name = trim( $tag_name );
			if ( empty( $tag_name ) ) {
				continue;
			}

			// Check if tag exists
			$tag = get_term_by( 'name', $tag_name, 'post_tag' );
			
			if ( ! $tag ) {
				// Create tag if it doesn't exist
				$tag_result = wp_insert_term( $tag_name, 'post_tag' );
				
				if ( is_wp_error( $tag_result ) ) {
					$errors[] = 'Failed to create tag: ' . $tag_name . ' - ' . $tag_result->get_error_message();
					continue;
				}
				
				$tag_ids[] = $tag_result['term_id'];
			} else {
				$tag_ids[] = $tag->term_id;
			}
		}

		// Apply tags to post
		if ( ! empty( $tag_ids ) ) {
			$result = wp_set_post_terms( $post_id, $tag_ids, 'post_tag' );
			if ( is_wp_error( $result ) ) {
				$errors[] = 'Failed to apply tags: ' . $result->get_error_message();
			} else {
				$success_count += count( $tag_ids );
			}
		}
	}

	// Return results
	if ( ! empty( $errors ) ) {
		return new WP_Error( 'taxonomy_application_error', implode( '; ', $errors ) );
	}

	if ( $success_count === 0 ) {
		return new WP_Error( 'no_taxonomy_applied', 'No categories or tags were applied' );
	}

	return true;
}

/**
 * Orchestrate post taxonomy editing using AI analysis
 *
 * @param int $post_id The post ID to edit taxonomy for
 * @return bool|WP_Error True on success, WP_Error on failure
 */
function saiap_edit_post_taxonomy( $post_id ) {
	if ( ! $post_id || ! is_numeric( $post_id ) ) {
		return new WP_Error( 'invalid_post_id', 'Invalid post ID provided' );
	}

	$post = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error( 'post_not_found', 'Post not found' );
	}

	// Get post content
	$post_content = $post->post_content;
	if ( empty( $post_content ) ) {
		return new WP_Error( 'empty_post_content', 'Post content is empty' );
	}

	// Get taxonomy settings from site context
	$license_key = get_option( 'saiap_license_key' );
	$domain = saiap_get_server_host();

	// Get site context to retrieve taxonomy settings
	$context_response = wp_remote_get( 
		add_query_arg( 
			array(
				'license_key' => $license_key,
				'domain' => $domain,
			),
			'https://saiap.gopurposego.com/api/context/get'
		),
		array( 'timeout' => 30 )
	);

	if ( is_wp_error( $context_response ) ) {
		return new WP_Error( 'context_fetch_failed', 'Failed to fetch site context: ' . $context_response->get_error_message() );
	}

	$context_data = json_decode( wp_remote_retrieve_body( $context_response ), true );
	if ( empty( $context_data['taxonomy_settings'] ) ) {
		// No taxonomy settings configured, skip taxonomy application
		return new WP_Error( 'no_taxonomy_settings', 'No taxonomy settings configured' );
	}

	$taxonomy_settings = $context_data['taxonomy_settings'];

	// Get current AI model and provider settings
	$provider = get_option( 'saiap_default_provider', 'openai' );
	switch ( $provider ) {
		case 'anthropic':
			$model = get_option( 'saiap_anthropic_model', 'claude-sonnet-4-20250514' );
			break;
		case 'gemini':
			$model = get_option( 'saiap_gemini_model', 'gemini-2.5-pro' );
			break;
		case 'openai':
		default:
			$model = get_option( 'saiap_openai_model', 'gpt-4o' );
			break;
	}

	// Call premium API for taxonomy analysis
	$api_response = wp_remote_post(
		'https://saiap.gopurposego.com/api/taxonomy/analyze',
		array(
			'headers' => array(
				'Content-Type' => 'application/json',
			),
			'body' => wp_json_encode( array(
				'license_key' => $license_key,
				'domain' => $domain,
				'post_content' => $post_content,
				'taxonomy_settings' => $taxonomy_settings,
				'model' => $model,
				'provider' => $provider,
			) ),
			'timeout' => 60,
		)
	);

	if ( is_wp_error( $api_response ) ) {
		return new WP_Error( 'api_request_failed', 'Taxonomy analysis API request failed: ' . $api_response->get_error_message() );
	}

	$response_code = wp_remote_retrieve_response_code( $api_response );
	if ( $response_code !== 200 ) {
		$response_body = wp_remote_retrieve_body( $api_response );
		$error_data = json_decode( $response_body, true );
		$error_message = isset( $error_data['error'] ) ? $error_data['error'] : 'Unknown API error';
		return new WP_Error( 'api_error', 'Taxonomy analysis failed: ' . $error_message );
	}

	$response_body = wp_remote_retrieve_body( $api_response );
	$taxonomy_data = json_decode( $response_body, true );

	if ( empty( $taxonomy_data['categories'] ) && empty( $taxonomy_data['tags'] ) ) {
		return new WP_Error( 'no_taxonomy_suggestions', 'No taxonomy suggestions received from AI' );
	}

	// Apply the taxonomy to the post
	$categories = isset( $taxonomy_data['categories'] ) ? $taxonomy_data['categories'] : array();
	$tags = isset( $taxonomy_data['tags'] ) ? $taxonomy_data['tags'] : array();

	$apply_result = saiap_apply_post_taxonomy( $post_id, $categories, $tags );
	
	if ( is_wp_error( $apply_result ) ) {
		return $apply_result;
	}

	return true;
}