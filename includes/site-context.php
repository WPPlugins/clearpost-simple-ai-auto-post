<?php
/**
 * Site Context
 *
 * This file contains all site context management, including content strategy AI agent functionality.
 *
 * @package Simple_Ai_Auto_Post
 * @since 1.0.0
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
 * Render the Context tab
 */
function saiap_render_site_context_tab() {
	// Get site context
	$site_context = get_option( 'saiap_site_context', array() );
	$last_updated = get_option( 'saiap_context_last_updated', 0 );

	// Get cached context data
	$cached_context = get_option( 'saiap_context_cache', null );

	// Format the last updated date
	$last_updated_formatted = $last_updated ? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last_updated ) : __( 'Never', 'clearpost-simple-ai-auto-post' );

	?>
	<div class="container">
		<div class="row">
			<div class="col col-12">
				<div class="card spacing-24">
					<h2 class="spacing-16-row"><?php esc_html_e( 'Context + SEO AI Agent', 'clearpost-simple-ai-auto-post' ); ?></h2>
					
					<div class="spacing-16">
						<p class="body-text">
							<?php esc_html_e( 'The Context + SEO AI Agent autonomously learns your site, runs SEO analysis, finds the best keywords in your niche, and maintains a context architecture to create 10x more relevant content that naturally ranks.', 'clearpost-simple-ai-auto-post' ); ?>
						</p>
						
						<p class="small-text spacing-8">
							<?php esc_html_e( 'Last updated:', 'clearpost-simple-ai-auto-post' ); ?> <strong><span class="saiap-last-updated-time"><?php echo esc_html( $last_updated_formatted ); ?></span></strong>
						</p>
						
						<div class="spacing-16">
							<button id="saiap-update-context" class="primary-button">
								<?php esc_html_e( 'Update Context Now', 'clearpost-simple-ai-auto-post' ); ?>
							</button>
							
						<button id="saiap-toggle-context" class="secondary-button" style="float: right;">
							<span class="saiap-toggle-text"><?php esc_html_e( 'Hide Details', 'clearpost-simple-ai-auto-post' ); ?></span>
							<span class="saiap-toggle-icon">▲</span>
						</button>
						</div>
					</div>
					
					<!-- Error message -->
					<div id="saiap-context-error" class="spacing-16" style="display: none;">
						<p class="body-text" style="color: var(--warning-color);">
							<?php esc_html_e( 'Error loading context data. Please try again.', 'clearpost-simple-ai-auto-post' ); ?>
						</p>
					</div>
				
					<div id="saiap-context-display" class="saiap-context-drawer" style="display: block; margin-top: 16px; border-top: 1px solid #ddd; padding-top: 16px;">
						<!-- Content will be loaded here by site-context.js -->
					</div>
				</div>
			</div>
		</div>
	</div>
	<?php
}

/**
 * AJAX handler for fetching site context
 */
function saiap_ajax_fetch_context() {
	check_ajax_referer( 'saiap_update_context', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( __( 'You do not have sufficient permissions to perform this action.', 'clearpost-simple-ai-auto-post' ) );
		return;
	}

	$license_key = get_option( 'saiap_license_key' );
	if ( empty( $license_key ) ) {
		wp_send_json_error( array( 'error' => 'License key not found' ) );
		return;
	}

	// Get last updated timestamp
	$last_updated           = get_option( 'saiap_context_last_updated', 0 );
	$last_updated_formatted = $last_updated ? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last_updated ) : __( 'Never', 'clearpost-simple-ai-auto-post' );

	// Check if we have cached data
	$cached_context = get_transient( 'saiap_site_context_data' );
	if ( $cached_context ) {
		wp_send_json_success(
			array(
				'context'      => $cached_context,
				'fromCache'    => true,
				'last_updated' => $last_updated_formatted,
			)
		);
		return;
	}

	// No cache, fetch from API
	$license_key = get_option( 'saiap_license_key' );
	$domain      = saiap_get_server_host();

	$response = wp_remote_post(
		'https://saiap.gopurposego.com/api/context',
		array(
			'headers' => array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'    => wp_json_encode(
				array(
					'license_key' => $license_key,
					'domain'      => $domain,
				)
			),
			'timeout' => 30,
		)
	);

	if ( is_wp_error( $response ) ) {
		wp_send_json_error(
			array(
				/* translators: %s: Error message from server */
				'message' => sprintf( __( 'Error retrieving site context: %s', 'clearpost-simple-ai-auto-post' ), $response->get_error_message() ),
			)
		);
		return;
	}

	$status_code = wp_remote_retrieve_response_code( $response );
	$body        = wp_remote_retrieve_body( $response );
	$data        = json_decode( $body, true );

    if ( $status_code !== 200 || ! isset( $data['context'] ) ) {
        // If premium indicates no context exists yet, map to a friendly first-time response
        if ( $status_code === 404 && isset( $data['code'] ) && $data['code'] === 'NO_CONTEXT' ) {
            wp_send_json_success(
                array(
                    'context'         => null,
                    'fromCache'       => false,
                    'last_updated'    => $last_updated_formatted,
                    'no_context_yet'  => true,
                    'message'         => __( 'No site context yet. Click "Update Context Now" to generate your site summary and taxonomy rules.', 'clearpost-simple-ai-auto-post' ),
                )
            );
            return;
        }

        wp_send_json_error(
            array(
                'message' => __( 'Failed to retrieve site context. Please try updating the context.', 'clearpost-simple-ai-auto-post' ),
            )
        );
        return;
    }

	// Cache the context data for 24 hours
	set_transient( 'saiap_site_context_data', $data['context'], 24 * HOUR_IN_SECONDS );

	wp_send_json_success(
		array(
			'context'      => $data['context'],
			'fromCache'    => false,
			'last_updated' => $last_updated_formatted,
		)
	);
}
add_action( 'wp_ajax_saiap_fetch_context', 'saiap_ajax_fetch_context' );

/**
 * AJAX handler for clearing the context cache
 */
function saiap_ajax_clear_context_cache() {
	check_ajax_referer( 'saiap_update_context', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( __( 'You do not have sufficient permissions to perform this action.', 'clearpost-simple-ai-auto-post' ) );
		return;
	}

	// Clear the context cache
	delete_transient( 'saiap_site_context_data' );

	wp_send_json_success();
}
add_action( 'wp_ajax_saiap_clear_context_cache', 'saiap_ajax_clear_context_cache' );

/**
 * AJAX handler for updating context fields when the user manually updates the context
 */
function saiap_ajax_update_context_fields() {
	// Check nonce
	if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'saiap_update_context' ) ) {
		wp_send_json_error( 'Invalid nonce' );
		return;
	}

	// Check permissions
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Insufficient permissions' );
		return;
	}

	// Get license key
	$license_key = get_option( 'saiap_license_key' );
	if ( empty( $license_key ) ) {
		wp_send_json_error( 'License key not found' );
		return;
	}

	// Get and sanitize context fields from POST data
	$context_fields = null;
	if ( isset( $_POST['context_fields'] ) && is_array( $_POST['context_fields'] ) ) {
		// Sanitize the context fields recursively
		$raw_context_fields = map_deep( wp_unslash( $_POST['context_fields'] ), 'sanitize_text_field' );
		$context_fields     = $raw_context_fields;
	} elseif ( isset( $_POST['context_fields'] ) ) {
		// Handle non-array context fields
		$context_fields = sanitize_text_field( wp_unslash( $_POST['context_fields'] ) );
	}

	if ( empty( $context_fields ) ) {
		wp_send_json_error( 'No context fields provided' );
		return;
	}

	// Ensure context_fields is properly formatted
	if ( is_array( $context_fields ) ) {
		// Format topics and future_ideas if they're strings
		if ( isset( $context_fields['topics'] ) && ! is_array( $context_fields['topics'] ) ) {
			$context_fields['topics'] = array_filter( array_map( 'trim', explode( "\n", $context_fields['topics'] ) ) );
		}
		if ( isset( $context_fields['future_ideas'] ) && ! is_array( $context_fields['future_ideas'] ) ) {
			$context_fields['future_ideas'] = array_filter( array_map( 'trim', explode( "\n", $context_fields['future_ideas'] ) ) );
		}
	} else {
		wp_send_json_error( 'Invalid context fields format' );
		return;
	}

	// Prepare the request to the premium server
	$args = array(
		'body'    => wp_json_encode(
			array(
				'license_key'    => $license_key,
				'domain'         => saiap_get_server_host(),
				'context_fields' => $context_fields,
			)
		),
		'headers' => array(
			'Content-Type' => 'application/json',
		),
		'timeout' => 60,
	);

	// Make the request to the premium server
	$response = wp_remote_post( 'https://saiap.gopurposego.com/api/context/update-fields', $args );

	// Check for errors
	if ( is_wp_error( $response ) ) {
		wp_send_json_error( 'Error communicating with the server: ' . $response->get_error_message() );
		return;
	}

	// Get response body
	$body = wp_remote_retrieve_body( $response );
	$data = json_decode( $body, true );

	// Check response status
	$status_code = wp_remote_retrieve_response_code( $response );
	if ( $status_code !== 200 ) {
		wp_send_json_error( 'Error from server: ' . ( $data['error'] ?? 'Unknown error' ) );
		return;
	}

	// If the request was successful and custom context data was provided, store it locally as well
	if ( $status_code === 200 && isset( $context_fields['custom_context']['content'] ) ) {
		update_option( 'saiap_custom_site_context', wp_kses_post( $context_fields['custom_context']['content'] ) );
	}

	// Return success response
	wp_send_json_success( $data );
}
add_action( 'wp_ajax_saiap_update_context_fields', 'saiap_ajax_update_context_fields' );

/**
 * Get the site context for content generation
 *
 * @return array The site context
 */
function saiap_get_site_context() {

	// Get homepage content
	$homepage_id = get_option( 'page_on_front' );
	if ( ! $homepage_id ) {
		// If no static homepage is set, get the blog posts page
		$homepage_id = get_option( 'page_for_posts' );
	}

	$homepage_content = '';
	if ( $homepage_id ) {
		$homepage = get_post( $homepage_id );
		if ( $homepage ) {
			$homepage_content = wp_strip_all_tags( $homepage->post_content );
		}
	}

	// Get site description
	$site_description = get_bloginfo( 'description' );

	// Get post limits from settings
	$post_limit = absint( get_option( 'saiap_context_post_limit', 50 ) );
	$post_age   = absint( get_option( 'saiap_context_post_age', 365 ) );

	// Get all public post types instead of just the configured one
	$public_post_types = get_post_types( array( 'public' => true ), 'names' );
	// Exclude attachments as they're not typically useful for content analysis
	if ( isset( $public_post_types['attachment'] ) ) {
		unset( $public_post_types['attachment'] );
	}

	// Get recent posts from all public post types
	$args = array(
		'post_type'        => array_values( $public_post_types ),  // Use all public post types
		'posts_per_page'   => $post_limit,
		'post_status'      => 'publish',
		'orderby'          => 'date',
		'order'            => 'DESC',
		'date_query'       => array(
			array(
				'after'     => $post_age . ' days ago',
				'inclusive' => true,
			),
		),
		'suppress_filters' => false,
	);

	$query = new WP_Query( $args );

	$formatted_posts = array();
	if ( $query->have_posts() ) {
		while ( $query->have_posts() ) {
			$query->the_post();
			$post              = get_post();
			$post_date         = get_post_time( 'c', true, $post );
			$post_modified     = get_post_modified_time( 'c', true, $post );
			$post_type         = get_post_type( $post );
			
			// Dynamically get all taxonomies for the current post type
			$all_taxonomies = get_object_taxonomies( $post_type, 'objects' );
			$taxonomy_data = array();

            

			foreach ( $all_taxonomies as $tax_slug => $taxonomy ) {
                
				
				$terms = wp_get_post_terms( $post->ID, $tax_slug, array( 'fields' => 'all' ) );

                

				if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
					// Pass raw term data
					$raw_term_data = array();
					foreach ( $terms as $term ) {
						$raw_term_data[] = array(
							'term_id' => $term->term_id,
							'name' => $term->name,
							'slug' => $term->slug,
							'parent' => $term->parent,
							'description' => $term->description
						);
					}

					$taxonomy_data[ $tax_slug ] = array(
						'terms'        => $raw_term_data,
						'hierarchical' => $taxonomy->hierarchical,
					);
					
                    
				} else {
                    
				}
			}

            
			
			$formatted_posts[] = array(
				'ID'           => $post->ID,
				'title'        => $post->post_title,
				'content'      => wp_strip_all_tags( $post->post_content ),
				'published_at' => $post_date,
				'modified_at'  => $post_modified,
				'post_type'    => $post_type,
				'taxonomy_data' => $taxonomy_data,
			);
		}
		wp_reset_postdata();
	}

	// Aggregate post type details for quick reference
	$post_types_overview = array();
	foreach ( $public_post_types as $pt_slug ) {
		$obj                             = get_post_type_object( $pt_slug );
		$count_obj                       = wp_count_posts( $pt_slug );
		$post_types_overview[ $pt_slug ] = array(
			'label' => $obj && isset( $obj->labels->name ) ? $obj->labels->name : ucfirst( $pt_slug ),
			'count' => isset( $count_obj->publish ) ? (int) $count_obj->publish : 0,
		);
	}

	// Aggregate taxonomy details
	$public_taxonomies   = get_taxonomies( array( 'public' => true ), 'objects' );
	$taxonomies_overview = array();
	foreach ( $public_taxonomies as $tax_slug => $tax_obj ) {
		$terms = get_terms(
			array(
				'taxonomy'   => $tax_slug,
				'hide_empty' => false,
				'fields'     => 'names',
			)
		);
		if ( is_wp_error( $terms ) ) {
			$terms = array();
		}
		$taxonomies_overview[ $tax_slug ] = array(
			'label' => $tax_obj->label,
			'count' => count( $terms ),
			'terms' => $terms,
		);
	}

	$context = array(
		'site_data'  => array(
			'domain'           => saiap_get_server_host(),
			'homepage_content' => $homepage_content,
			'site_description' => $site_description,
		),
		'posts'      => $formatted_posts,
		'postTypes'  => $post_types_overview,
		'taxonomies' => $taxonomies_overview,
	);

	// Include any manually stored custom context (editable by the admin)
	$stored_custom_context = get_option( 'saiap_custom_site_context', '' );
	if ( ! empty( $stored_custom_context ) ) {
		$context['customContext'] = $stored_custom_context;
	}

	return $context;
}

/**
 * Update the site context for content generation
 *
 * This function updates the site context for content generation by collecting the latest posts and site data.
 * It then sends the context to the premium API for storage and retrieval.
 *
 * @return void
 */
function saiap_update_site_context() {
	$license_key = get_option( 'saiap_license_key' );

	$context = saiap_get_site_context();

	// Prepare posts for API and collect present IDs
	$posts_for_api = array_map(
		function ( $post ) {
			return array(
				'ID'           => $post['ID'],
				'title'        => $post['title'],
				'content'      => $post['content'],
				'published_at' => $post['published_at'],
				'modified_at'  => $post['modified_at'],
				'post_type'    => $post['post_type'],
				'taxonomy_data' => isset( $post['taxonomy_data'] ) ? $post['taxonomy_data'] : null,
			);
		},
		$context['posts']
	);
	$present_post_ids = array_map(
		function( $p ) { return $p['ID']; },
		$posts_for_api
	);

	// Chunk posts to keep request size low
	$chunk_size = 20; // heuristic; adjust as needed
	$chunks = array_chunk( $posts_for_api, $chunk_size );

    // Send partial chunks (aggregate errors, don't early return)
    $partial_errors    = array();
    $successful_chunks = 0;
    $total_chunks      = count( $chunks );
    foreach ( $chunks as $chunk_index => $chunk_posts ) {
		$partial_body = wp_json_encode(
			array(
				'license_key' => $license_key,
				'domain'      => $context['site_data']['domain'],
				'site_data'   => array(
					'homepage_content' => $context['site_data']['homepage_content'],
					'site_description' => $context['site_data']['site_description'],
				),
				'posts'       => $chunk_posts,
				'is_partial'  => true,
				// Include aggregated metadata for richer context on the premium side
				'post_types'  => $context['postTypes'],
				'taxonomies'  => $context['taxonomies'],
				'customContext' => isset( $context['customContext'] ) ? $context['customContext'] : null,
			)
		);

		$response = wp_remote_post(
			'https://saiap.gopurposego.com/api/context/update',
			array(
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'    => $partial_body,
				'timeout' => 60,
			)
		);

        if ( is_wp_error( $response ) ) {
            $partial_errors[] = array(
                'chunk'   => $chunk_index + 1,
                'total'   => $total_chunks,
                'message' => $response->get_error_message(),
                'status'  => null,
            );
            continue;
        }

        $status_code = wp_remote_retrieve_response_code( $response );
        if ( $status_code !== 200 ) {
            $body_err     = wp_remote_retrieve_body( $response );
            $data_err     = json_decode( $body_err, true );
            $error_detail = ( $data_err && isset( $data_err['error'] ) ) ? $data_err['error'] : 'Server returned status code: ' . $status_code;
            $partial_errors[] = array(
                'chunk'   => $chunk_index + 1,
                'total'   => $total_chunks,
                'message' => $error_detail,
                'status'  => $status_code,
            );
            continue;
        }

        $successful_chunks++;
	}

	// Final prune request with IDs only
	$prune_body = wp_json_encode(
		array(
			'license_key'       => $license_key,
			'domain'            => $context['site_data']['domain'],
			'present_post_ids'  => $present_post_ids,
		)
	);

	$response = wp_remote_post(
		'https://saiap.gopurposego.com/api/context/update',
		array(
			'headers' => array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'    => $prune_body,
			'timeout' => 60,
		)
	);

    if ( is_wp_error( $response ) ) {
        $aggregate_note = '';
        if ( ! empty( $partial_errors ) ) {
            $aggregate_note = ' Partial errors: ' . wp_json_encode( $partial_errors );
        }
        return new WP_Error( 'api_error', 'Failed to finalize context update: ' . $response->get_error_message() . $aggregate_note );
    }

	$status_code = wp_remote_retrieve_response_code( $response );
	$body        = wp_remote_retrieve_body( $response );
	$data        = json_decode( $body, true );

    if ( $status_code !== 200 ) {
        $error_message = 'Failed to finalize context update. ';
        if ( $data && isset( $data['error'] ) ) {
            $error_message .= $data['error'];
        } else {
            $error_message .= 'Server returned status code: ' . $status_code;
        }
        if ( ! empty( $partial_errors ) ) {
            $error_message .= ' Partial errors: ' . wp_json_encode( $partial_errors );
        }
        return new WP_Error( 'api_error', $error_message );
    }

    // If all chunks failed but prune succeeded, surface aggregated error
    if ( $successful_chunks === 0 && $total_chunks > 0 ) {
        return new WP_Error( 'api_error', 'Failed to update context: all ' . $total_chunks . ' chunk(s) failed. Details: ' . wp_json_encode( $partial_errors ) );
    }

	// Store the last update timestamp
	$timestamp = time();
	update_option( 'saiap_context_last_updated', $timestamp );

	$has_failures = false;
	$has_changes  = true; // Default to true for backward compatibility

	// Check if the response includes information about changes
	if ( isset( $data['syncResult'] ) && isset( $data['syncResult']['hasChanges'] ) ) {
		$has_changes = $data['syncResult']['hasChanges'];
	}

	// Set appropriate message based on changes and failures
    if ( ! $has_changes ) {
		$message = 'No changes detected. Site context remains the same.';
	} else {
        $message = 'Site context updated successfully.';

        if ( isset( $data['syncResult'] ) && isset( $data['syncResult']['failedCount'] ) && $data['syncResult']['failedCount'] > 0 ) {
			$has_failures = true;
			$message     .= ' However, ' . $data['syncResult']['failedCount'] . ' posts failed to sync.';
		}
	}

    // Reflect any transport-level chunk failures in the flags/message
    if ( ! empty( $partial_errors ) ) {
        $has_failures = true;
        $message     .= ' Some chunks failed during upload.';
    }

	// Update cache if context is in the response
	if ( isset( $data['context'] ) ) {
		update_option( 'saiap_context_cache', $data['context'] );
	}

    return array(
		'message'      => $message,
		'has_failures' => $has_failures,
		'has_changes'  => $has_changes,
		'sync_result'  => isset( $data['syncResult'] ) ? $data['syncResult'] : null,
		'timestamp'    => $timestamp,
        'partial_errors' => ! empty( $partial_errors ) ? $partial_errors : null,
	);
}

/**
 * Wrapper function for WP Cron to handle the site context update
 */
function saiap_cron_update_site_context() {
	$result = saiap_update_site_context();
}

// Update context daily via WP Cron
add_action( 'saiap_daily_context_update', 'saiap_cron_update_site_context' );

/**
 * Schedule daily context updates
 */
function saiap_schedule_context_updates() {
	if ( ! wp_next_scheduled( 'saiap_daily_context_update' ) ) {
		wp_schedule_event( time(), 'daily', 'saiap_daily_context_update' );
	}
}
add_action( 'wp_loaded', 'saiap_schedule_context_updates' );

/**
 * AJAX handler for updating site context automatically
 */
function saiap_ajax_update_context() {
	// Check nonce
	if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'saiap_update_context' ) ) {
		wp_send_json_error( 'Invalid security token' );
		return;
	}

	// Check if user has permission
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'You do not have permission to perform this action' );
		return;
	}

	// If no license key exists, abort early so free users don't trigger remote calls that always fail.
	$license_key = get_option( 'saiap_license_key' );
	if ( empty( $license_key ) ) {
		wp_send_json_error( 'License key not found' );
		return;
	}

	// Update site context
	$result = saiap_update_site_context();

	if ( is_wp_error( $result ) ) {
		wp_send_json_error( $result->get_error_message() );
	} else {
		// Store the context in the cache for immediate display
		if ( isset( $result['context'] ) ) {
			update_option( 'saiap_context_cache', $result['context'] );
			// Invalidate transient cache so next fetch reflects latest context
			delete_transient( 'saiap_site_context_data' );
			// Optionally set fresh transient to avoid extra network fetch
			set_transient( 'saiap_site_context_data', $result['context'], 24 * HOUR_IN_SECONDS );
		} else {
			// No context returned; ensure stale transient is cleared
			delete_transient( 'saiap_site_context_data' );
		}

		// Ensure the last updated timestamp is set for immediate UI reflection
		update_option( 'saiap_context_last_updated', time() );

		// Get formatted timestamp for response
		$last_updated           = get_option( 'saiap_context_last_updated', 0 );
		$last_updated_formatted = $last_updated ? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last_updated ) : __( 'Never', 'clearpost-simple-ai-auto-post' );

		// Add the formatted timestamp to the response
		$result['last_updated'] = $last_updated_formatted;

		wp_send_json_success( $result );
	}
}
// Add the action hook to register the AJAX handler
add_action( 'wp_ajax_saiap_update_context', 'saiap_ajax_update_context' );

/**
 * Recursively sanitize context fields array
 *
 * @param mixed $value The value to sanitize
 * @return mixed The sanitized value
 */
function saiap_sanitize_context_fields( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'saiap_sanitize_context_fields', $value );
	}
	return sanitize_text_field( $value );
}


