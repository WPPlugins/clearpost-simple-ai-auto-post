<?php
/**
 * Post Generation
 *
 * This file contains all post generation functionality.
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
 * Get custom fields for a specific post type
 *
 * @param string $post_type The post type to get custom fields for
 * @return array Array of custom fields with keys and labels
 */
function saiap_get_custom_fields_for_post_type( $post_type ) {
	$custom_fields = array();

	// Check if ACF is active
	if ( function_exists( 'acf_get_field_groups' ) ) {
		// Get all field groups
		$field_groups = acf_get_field_groups( array( 'post_type' => $post_type ) );

		// Loop through each field group
		foreach ( $field_groups as $field_group ) {
			// Get fields for this group
			$fields = acf_get_fields( $field_group );

			// Loop through each field
			foreach ( $fields as $field ) {
				$field_info = array(
					'key'       => $field['name'],
					'label'     => $field['label'],
					'type'      => $field['type'],
					'subfields' => array(),
				);

				// Handle repeater fields
				if ( $field['type'] == 'repeater' && isset( $field['sub_fields'] ) ) {
					foreach ( $field['sub_fields'] as $sub_field ) {
						$field_info['subfields'][ $sub_field['name'] ] = array(
							'label' => $sub_field['label'],
							'type'  => $sub_field['type'],
						);
					}
				}

				$custom_fields[ $field['name'] ] = $field_info;
			}
		}
	}

	// Allow other plugins to add their custom fields
	return apply_filters( 'saiap_custom_fields', $custom_fields, $post_type );
}

/**
 * Orchestrates the entire post creation process from prompt to published draft.
 *
 * @param array $args Array of arguments for post creation.
 * @return array|WP_Error The created post data including the edit link, or WP_Error on failure.
 */
function saiap_orchestrate_post_creation( $args ) {
	// 1. Generate content
	try {
		$generated = saiap_generate_post_content(
			$args['prompt'],
			$args['model'],
			$args['provider'],
			isset( $args['type_key'] ) ? $args['type_key'] : '',
			isset( $args['content_brief'] ) ? $args['content_brief'] : '',
			! empty( $args['respond'] ) ? array( 'respond' => $args['respond'] ) : array()
		);
	} catch ( Exception $e ) {
		// Usage is full (mock ch. 8): the backend's upgrade button goes with the message.
		return new WP_Error( 'content_generation_failed', $e->getMessage(), $e instanceof SAIAP_Usage_Exhausted ? array( 'upgrade' => $e->upgrade ) : null );
	}

	// N29: the backend answered with a job (it writes the post, then checks every claim, before the post exists).
	// The page polls saiap_generate_post_status, which finishes the post once the job completes. An older backend
	// answers with the post itself, and the post is created right here as before.
	if ( ! empty( $generated['job_id'] ) && empty( $generated['content'] ) ) {
		$job_id = sanitize_text_field( (string) $generated['job_id'] );
		set_transient( saiap_write_job_key( $job_id ), $args, 2 * HOUR_IN_SECONDS );
		return array(
			'job_id' => $job_id,
			'state'  => 'queued',
		);
	}

	return saiap_finish_post_creation( $args, $generated );
}

/**
 * May a post ClearPost writes go live on this site by itself? (N40, Christian's publishing rule.)
 *
 * On a site the agent runs (an active trial or a paid license), only when "Publish a post on its date"
 * (generate_post) is on Always allow in Settings: GET /api/site-agent/permissions. The old "review before publish"
 * setting no longer decides there, since 3.0 has no form that sets it. A read that fails is a no. Otherwise (her own
 * AI keys, including an expired trial that kept its key): null, with no request, and the old setting decides as before.
 *
 * @return bool|null
 */
function saiap_agent_may_publish() {
	// A trial that ended and was then paid on the same key reads as expired until the next license sync. Checkout opened
	// from this site (any upgrade click, paid or not) means she may have paid: sync the license now, at most once every
	// 5 minutes, then decide on what it says. Its own throttle: on an admin-ajax request admin_init has already set the
	// cron sync's (saiap_maybe_schedule_conversion_sync), which would skip this one every time.
	if ( 'expired_trial' === saiap_get_user_scenario() && get_transient( 'saiap_checkout_opened' ) && ! get_transient( 'saiap_publish_sync_tried' ) ) {
		set_transient( 'saiap_publish_sync_tried', 1, 5 * MINUTE_IN_SECONDS );
		saiap_validate_premium_access();
	}
	if ( ! saiap_has_premium_access() ) {
		return null;
	}
	$read = function_exists( 'saiap_agent_permissions_request' ) ? saiap_agent_permissions_request() : array( 'ok' => false );
	if ( empty( $read['ok'] ) ) {
		return false;
	}
	foreach ( $read['body']['permissions'] as $row ) {
		if ( is_array( $row ) && isset( $row['action_type'] ) && 'generate_post' === $row['action_type'] ) {
			return ! empty( $row['always_since'] );
		}
	}
	return false;
}

/**
 * The status a post written now is saved with, and the note to show when it was kept as a draft (N40).
 *
 * @param string $wanted 'publish' or 'draft', as the caller asked.
 * @return array{0:string,1:string} The status, and '' or the customer's note.
 */
function saiap_agent_post_status( $wanted ) {
	if ( 'publish' !== $wanted ) {
		return array( $wanted, '' );
	}
	$may_publish = saiap_agent_may_publish();
	if ( null === $may_publish ) {
		// Her own AI keys: the old "review before publish" setting, which can only turn publish into draft.
		return array( get_option( 'saiap_review_before_publish', false ) ? 'draft' : 'publish', '' );
	}
	if ( $may_publish ) {
		return array( 'publish', '' );
	}
	return array(
		'draft',
		__( 'Saved as a draft, not published. On a site ClearPost runs, a post goes live by itself only when "Publish a post on its date" is set to Always allow in Settings. Publish it from the editor when you are ready.', 'clearpost-simple-ai-auto-post' ),
	);
}

/**
 * The transient holding a Write a post job's arguments until the job completes (N29).
 *
 * @param string $job_id The backend's job id.
 * @return string
 */
function saiap_write_job_key( $job_id ) {
	return 'saiap_write_job_' . md5( (string) $job_id );
}

/**
 * Create the WordPress post from generated (and, on the premium backend, checked) content.
 *
 * @param array $args      The orchestrator's arguments.
 * @param array $generated title, content, link, linkTitle and optional session_id.
 * @return array The created post data including the edit link.
 */
function saiap_finish_post_creation( $args, $generated ) {
	// 2. Prepare content (for logging and post data)
	$prepared_content = saiap_prepare_post_content( $generated['content'] );

	// 3. Create post
	// An explicit $args['status'] may ask for draft or publish. saiap_agent_post_status() can only ever turn publish
	// into draft, never the reverse: on a site the agent runs, publishing needs her permission (N40, she is told when
	// it was kept as a draft); on her own AI keys, the old "review before publish" setting decides.
	$requested = isset( $args['status'] ) ? (string) $args['status'] : '';
	if ( ! in_array( $requested, array( 'draft', 'publish' ), true ) ) {
		$requested = 'publish';
	}
	list( $post_status, $held_note ) = saiap_agent_post_status( $requested );

	$post_data = array(
		'post_title'   => ! empty( $args['title'] ) ? $args['title'] : $generated['title'],
		'post_content' => $prepared_content,
		'post_status'  => $post_status,
		'post_type'    => $args['post_type'],
		'post_author'  => get_option( 'saiap_post_author', get_current_user_id() ),
	);

	$post_id = wp_insert_post( $post_data );

	if ( is_wp_error( $post_id ) ) {
		return $post_id; // Return the WP_Error object instead of throwing
	}

	// Mark post as generated by ClearPost for dashboard metrics.
	update_post_meta( $post_id, '_saiap_generated', true );
	update_post_meta( $post_id, '_saiap_generated_at', current_time( 'mysql' ) );

	// 3. Track post generation
	saiap_track_post_generation( $args['provider'], $args['model'], $args['post_type'], $args['custom_fields'] );

	// 4. Save the prompt to history
	saiap_save_prompt( $args['prompt'], saiap_get_system_prompt(), $args['model'], $post_id );

	// 5. Handle custom fields
	if ( ! empty( $generated['link'] ) && function_exists( 'update_field' ) ) {
		// Get the selected link field
		$link_field_name_from_options = get_option( 'saiap_link_field_name', '' );

		if ( ! empty( $link_field_name_from_options ) ) {
			// For repeater fields
			if ( strpos( $link_field_name_from_options, '|' ) !== false ) {
				list($repeater_name, $subfield_name) = explode( '|', $link_field_name_from_options );

				// Get current repeater rows
				$rows = get_field( $repeater_name, $post_id ) ?: array();

				// Add new row with the generated link, formatted for ACF Link field type
				$rows[] = array(
					$subfield_name => array(
						'title'  => $generated['linkTitle'],
						'url'    => $generated['link'],
						'target' => '', // Default to no target
					),
				);

				update_field( $repeater_name, $rows, $post_id );
			} else {
				// For regular fields
				update_field( $link_field_name_from_options, $generated['link'], $post_id );
			}
		}
	}

	// 6. Apply automatic taxonomy if taxonomy settings exist
	saiap_edit_post_taxonomy( $post_id );

	// Ensure manually generated posts also get a short per-post SEO title
	// instead of inheriting long site-name title templates from SEO plugins.
	if ( function_exists( 'saiap_apply_seo_meta' ) ) {
		saiap_apply_seo_meta( $post_id, '', '', null, '' );
	}

	// 7. Image handling: use agentic pipeline if session_id available
	$session_id = isset( $generated['session_id'] ) ? $generated['session_id'] : null;
	$image_agent_status = 'none';

	if ( $session_id && function_exists( 'saiap_trigger_image_agent' ) ) {
		// Agentic image pipeline - call image agent with session continuation
		update_post_meta( $post_id, '_saiap_image_agent_status', 'queued' );
		$image_agent_status = 'queued';
		saiap_trigger_image_agent( $post_id, $session_id );
	} else {
		// No session: try auto-attach feature image as fallback
		try {
			$has_thumbnail = has_post_thumbnail( $post_id );

			if ( ! $has_thumbnail && function_exists( 'saiap_attach_first_image_result' ) ) {
				$search_query = get_the_title( $post_id );
				$attach_res   = saiap_attach_first_image_result( $post_id, $search_query );

				if ( is_int( $attach_res ) && $attach_res > 0 ) {
					do_action( 'saiap_auto_image_attached', $post_id, $attach_res );
					$image_agent_status = 'auto_attached';
				} elseif ( is_wp_error( $attach_res ) ) {
					do_action( 'saiap_auto_image_failed', $post_id, $attach_res );
				}
			}
		} catch ( Exception $e ) {
			do_action( 'saiap_auto_image_failed', $post_id, new WP_Error( 'auto_image_exception', $e->getMessage() ) );
		}
	}

	// Return success data
	return array(
		'message'              => '' !== $held_note ? $held_note : 'Post generated successfully!',
		'post_id'              => $post_id,
		'post_status'          => $post_status,
		'edit_url'             => get_edit_post_link( $post_id, '' ),
		'inline_images_status' => $image_agent_status,
	);
}

/**
 * Strip images from AI-generated content.
 *
 * Removes <img> tags and wp:image blocks that the AI may have included.
 * Images should be added via the controlled inline images feature, not by the AI.
 *
 * @param string $content The content to process.
 * @return string Content with images removed.
 */
function saiap_strip_ai_images( $content ) {
	if ( ! is_string( $content ) || empty( $content ) ) {
		return $content;
	}

	$original_len = strlen( $content );

	// Remove standalone <img> tags (not inside figure or other wrappers).
	$content = preg_replace( '/<img\s+[^>]*>/i', '', $content );

	// Remove wp:image blocks (including the figure wrapper).
	// Pattern: <!-- wp:image ... --> ... <!-- /wp:image -->
	$content = preg_replace(
		'/<!--\s*wp:image[^>]*-->.*?<!--\s*\/wp:image\s*-->/is',
		'',
		$content
	);

	// Remove any orphaned <figure> tags that contained images.
	$content = preg_replace(
		'/<figure\s+[^>]*class\s*=\s*["\'][^"\']*wp-block-image[^"\']*["\'][^>]*>.*?<\/figure>/is',
		'',
		$content
	);

	// Clean up any resulting empty paragraphs or double line breaks.
	$content = preg_replace( '/<p>\s*<\/p>/i', '', $content );
	$content = preg_replace( '/\n{3,}/', "\n\n", $content );

	return $content;
}

/**
 * Normalize generated content for WordPress/Gutenberg display.
 * - If content already contains blocks or <p> tags, return as-is.
 * - Otherwise, convert plaintext newlines to paragraphs using wpautop and sanitize.
 *
 * @param string $raw Raw generated content
 * @return string Normalized HTML content
 */
function saiap_prepare_post_content( $raw ) {
	// First, strip any AI-inserted images. Images will be added via inline images feature.
	$raw = saiap_strip_ai_images( $raw );

	// Normalize any Markdown-style inline links to HTML anchors, e.g. [Label](https://example.com)
	// so they render correctly in WordPress content.
	if ( is_string( $raw ) && $raw !== '' ) {
		$raw = preg_replace_callback(
			'/\[(.+?)\]\((https?:\/\/[^\s)]+)\)/',
			function ( $matches ) {
				$text = $matches[1];
				$url  = $matches[2];

				// Keep this as raw HTML; WordPress will apply appropriate sanitization via kses.
				return '<a href="' . $url . '">' . $text . '</a>';
			},
			$raw
		);
	}

	if ( ! is_string( $raw ) || $raw === '' ) {
		return '';
	}
	// If the content already contains block delimiters or existing paragraph tags, keep it
	if ( ( function_exists( 'has_blocks' ) && has_blocks( $raw ) ) ||
		 strpos( $raw, '<!-- wp:' ) !== false ||
		 strpos( $raw, '<p' ) !== false ) {
		return $raw;
	}

	// Normalize line endings and convert to paragraphs
	$normalized = str_replace( array( "\r\n", "\r" ), "\n", $raw );
	$html       = wpautop( $normalized );

	// Sanitize to allowed post HTML
	$out = wp_kses_post( $html );

	return $out;
}

/**
 * AJAX handler for getting custom fields for a post type
 */
function saiap_ajax_get_custom_fields() {
	// Check nonce
	if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'saiap_get_custom_fields' ) ) {
		wp_send_json_error( 'Invalid nonce' );
	}

	// Get post type
	$post_type = isset( $_POST['post_type'] ) ? sanitize_text_field( wp_unslash( $_POST['post_type'] ) ) : 'post';

	// Get custom fields
	$custom_fields = saiap_get_custom_fields_for_post_type( $post_type );

	// Get current link field
	$current_link_field = get_option( 'saiap_link_field_name', '' );

	// Build options HTML
	$options_html = '<option value="">' . esc_html__( 'Select a field', 'clearpost-simple-ai-auto-post' ) . '</option>';

	foreach ( $custom_fields as $field_name => $field ) {
		// Only include text, textarea, and wysiwyg fields in the dropdown
		if ( in_array( $field['type'], array( 'text', 'textarea', 'wysiwyg' ) ) ) {
			$options_html .= '<option value="' . esc_attr( $field_name ) . '"' . selected( $current_link_field, $field_name, false ) . '>' . esc_html( $field['label'] ) . '</option>';
		}

		// Include repeater subfields
		if ( $field['type'] == 'repeater' && ! empty( $field['subfields'] ) ) {
			foreach ( $field['subfields'] as $subfield_name => $subfield ) {
				if ( in_array( $subfield['type'], array( 'text', 'textarea', 'wysiwyg', 'link' ) ) ) {
					$field_key     = $field_name . '|' . $subfield_name;
					$options_html .= '<option value="' . esc_attr( $field_key ) . '"' . selected( $current_link_field, $field_key, false ) . '>' .
						esc_html( $field['label'] . ' - ' . $subfield['label'] ) . '</option>';
				}
			}
		}
	}

	// Send response
	wp_send_json_success( $options_html );
}
add_action( 'wp_ajax_saiap_get_custom_fields', 'saiap_ajax_get_custom_fields' );

/**
 * AJAX handler for getting custom fields HTML for a post type
 */
function saiap_ajax_get_custom_fields_html() {
	// Check nonce
	if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'saiap_get_custom_fields' ) ) {
		wp_send_json_error( 'Invalid nonce' );
	}

	// Get post type
	$post_type = isset( $_POST['post_type'] ) ? sanitize_text_field( wp_unslash( $_POST['post_type'] ) ) : 'post';

	// Get custom fields
	$custom_fields = saiap_get_custom_fields_for_post_type( $post_type );

	// Build HTML
	ob_start();

	if ( ! empty( $custom_fields ) ) {
		?>
		<h3 class="spacing-8"><?php esc_html_e( 'Custom Fields', 'clearpost-simple-ai-auto-post' ); ?></h3>
		<?php
		foreach ( $custom_fields as $field_name => $field ) {
			// Only show text, textarea, and wysiwyg fields
			if ( in_array( $field['type'], array( 'text', 'textarea', 'wysiwyg' ) ) ) {
				?>
				<div class="spacing-8">
					<label for="saiap-cf-<?php echo esc_attr( $field_name ); ?>" class="body-text"><?php echo esc_html( $field['label'] ); ?>:</label>
					<input type="checkbox" name="custom_fields[<?php echo esc_attr( $field_name ); ?>]" id="saiap-cf-<?php echo esc_attr( $field_name ); ?>" value="1">
					<span class="small-text"><?php esc_html_e( 'Generate content for this field', 'clearpost-simple-ai-auto-post' ); ?></span>
				</div>
				<?php
			}

			// Handle repeater fields
			if ( $field['type'] == 'repeater' && ! empty( $field['subfields'] ) ) {
				?>
				<div class="spacing-8">
					<label class="body-text"><?php echo esc_html( $field['label'] ); ?> (<?php esc_html_e( 'Repeater', 'clearpost-simple-ai-auto-post' ); ?>):</label>
					<div class="spacing-8" style="margin-left: 20px;">
						<?php
						foreach ( $field['subfields'] as $subfield_name => $subfield ) {
							// Only show text, textarea, and wysiwyg subfields
							if ( in_array( $subfield['type'], array( 'text', 'textarea', 'wysiwyg' ) ) ) {
								?>
								<div class="spacing-8">
									<label for="saiap-cf-<?php echo esc_attr( $field_name . '_' . $subfield_name ); ?>" class="body-text"><?php echo esc_html( $subfield['label'] ); ?>:</label>
									<input type="checkbox" name="custom_fields[<?php echo esc_attr( $field_name . '|' . $subfield_name ); ?>]" id="saiap-cf-<?php echo esc_attr( $field_name . '_' . $subfield_name ); ?>" value="1">
									<span class="small-text"><?php esc_html_e( 'Generate content for this subfield', 'clearpost-simple-ai-auto-post' ); ?></span>
								</div>
								<?php
							}
						}
						?>
					</div>
				</div>
				<?php
			}
		}
	} else {
		?>
		<p class="small-text"><?php esc_html_e( 'No custom fields found for this post type.', 'clearpost-simple-ai-auto-post' ); ?></p>
		<?php
	}

	$html = ob_get_clean();

	// Send response
	wp_send_json_success( $html );
}
add_action( 'wp_ajax_saiap_get_custom_fields_html', 'saiap_ajax_get_custom_fields_html' );

/**
 * AJAX handler to save post authoring defaults.
 */
function saiap_save_defaults_callback() {
	check_ajax_referer( 'saiap_form_action', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Unauthorized' ) );
	}

	$post_type   = isset( $_POST['post_type'] ) ? sanitize_text_field( wp_unslash( $_POST['post_type'] ) ) : 'post';
	$post_author = isset( $_POST['post_author'] ) ? absint( $_POST['post_author'] ) : get_current_user_id();
	$link_field  = isset( $_POST['link_field_name'] ) ? sanitize_text_field( wp_unslash( $_POST['link_field_name'] ) ) : '';

	update_option( 'saiap_post_type', $post_type );
	update_option( 'saiap_post_author', $post_author );
	update_option( 'saiap_link_field_name', $link_field );

	wp_send_json_success( array( 'message' => __( 'Defaults saved', 'clearpost-simple-ai-auto-post' ) ) );
}
add_action( 'wp_ajax_saiap_save_defaults', 'saiap_save_defaults_callback' );

/**
 * Render the Generate tab
 */
function saiap_render_generate_tab( $post_types, $models, $current_post_type, $custom_fields, $license_key ) {
	// Get current settings
	$current_provider        = get_option( 'saiap_default_provider', 'openai' );
	$current_openai_model    = get_option( 'saiap_openai_model', saiap_default_model_for_provider( 'openai' ) );
	$current_anthropic_model = get_option( 'saiap_anthropic_model', saiap_default_model_for_provider( 'anthropic' ) );
	$current_gemini_model    = get_option( 'saiap_gemini_model', saiap_default_model_for_provider( 'gemini' ) );

	// CAN THIS PRESS DO ANYTHING? Generation runs either on the premium backend
	// (licence or live trial) or directly against the customer's own provider
	// key. With neither, saiap_make_ai_request() throws "API key is required"
	// (ai-requests.php:405) AFTER the customer has written a prompt and pressed
	// the button. The state is told before the press instead.
	//
	// The scenario, not the licence key: an expired trial still holds a trial
	// key, and that key buys nothing.
	$openai_key    = get_option( 'saiap_openai_api_key', '' );
	$anthropic_key = get_option( 'saiap_anthropic_api_key', '' );
	$gemini_key    = get_option( 'saiap_gemini_api_key', '' );
	$has_own_key   = ! empty( $openai_key ) || ! empty( $anthropic_key ) || ! empty( $gemini_key );
	$can_generate  = saiap_has_premium_access() || $has_own_key;

	// N41: on the Settings column and cards (cp-worktab, cp-set, cp-grp, cp-rule), History in the side column where
	// Settings keeps "Changed recently". The mock draws no Write a post screen; this borrows its components only.
	// Which model writes is shown only to someone on their own AI key (mock T542): on a trial or a subscription
	// ClearPost chooses, so the picker stays in the form (the request still carries it) but is not drawn.
	$show_models = ! saiap_has_premium_access() && $has_own_key;
	?>
	<div class="cp-worktab saiap-write" style="grid-template-columns:1fr 300px">
		<div class="cp-set">
			<?php if ( ! $can_generate ) : ?>
				<div class="cp-grp" data-cp="group">
					<div class="cp-grp__h" data-cp="group.h">
						<h3><?php esc_html_e( 'Generate cannot run yet.', 'clearpost-simple-ai-auto-post' ); ?></h3>
						<p><?php esc_html_e( 'Writing a post needs either a ClearPost subscription or your own AI provider API key. This site has neither, so the button below is switched off.', 'clearpost-simple-ai-auto-post' ); ?></p>
					</div>
					<div class="saiap-write__foot">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=saiap&tab=premium' ) ); ?>" class="cp-btn cp-btn--primary" data-cp="btn" data-cp-state="primary">
							<?php esc_html_e( 'See ClearPost Premium', 'clearpost-simple-ai-auto-post' ); ?>
						</a>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=saiap&tab=ai-settings' ) ); ?>" class="cp-btn" data-cp="btn">
							<?php esc_html_e( 'Add my own API key', 'clearpost-simple-ai-auto-post' ); ?>
						</a>
					</div>
				</div>
			<?php endif; ?>

			<?php
			// Show Post Map CTA for licensed users with no post maps
			if ( function_exists( 'saiap_render_post_map_cta' ) ) {
				saiap_render_post_map_cta( 'generate' );
			}
			?>

			<form id="saiap-generate-form" class="cp-grp" method="post" data-cp="group">
				<?php saiap_render_nonce_field(); ?>
				<div class="cp-grp__h" data-cp="group.h">
					<h3><?php esc_html_e( 'Write a post', 'clearpost-simple-ai-auto-post' ); ?></h3>
					<p>
						<?php esc_html_e( 'Describe what you want the AI to write about.', 'clearpost-simple-ai-auto-post' ); ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=saiap&tab=calendar' ) ); ?>" class="cp-btn cp-btn--link" data-cp="btn" data-cp-state="link" style="font-size:12.5px">
							<?php esc_html_e( 'View your SEO content calendar on the Calendar tab', 'clearpost-simple-ai-auto-post' ); ?>
						</a>
					</p>
				</div>
				<div class="saiap-write__prompt">
					<textarea name="saiap_ai_prompt" id="saiap-prompt" rows="5" aria-label="<?php esc_attr_e( 'Prompt', 'clearpost-simple-ai-auto-post' ); ?>" placeholder="<?php echo esc_attr( saiap_prompt_placeholder() ); ?>"><?php echo esc_textarea( saiap_saved_prompt() ); ?></textarea>
				</div>

				<div class="cp-rule" data-cp="rule"<?php echo $show_models ? '' : ' hidden'; ?>>
					<div class="cp-rule__t" data-cp="rule.t"><label for="saiap-provider"><?php esc_html_e( 'Which model writes', 'clearpost-simple-ai-auto-post' ); ?></label></div>
					<div class="saiap-write__models">
						<select name="saiap_default_provider" id="saiap-provider" aria-label="<?php esc_attr_e( 'AI provider', 'clearpost-simple-ai-auto-post' ); ?>">
							<option value="openai" <?php selected( $current_provider, 'openai' ); ?>><?php esc_html_e( 'OpenAI', 'clearpost-simple-ai-auto-post' ); ?></option>
							<option value="anthropic" <?php selected( $current_provider, 'anthropic' ); ?>><?php esc_html_e( 'Anthropic', 'clearpost-simple-ai-auto-post' ); ?></option>
							<option value="gemini" <?php selected( $current_provider, 'gemini' ); ?>><?php esc_html_e( 'Gemini', 'clearpost-simple-ai-auto-post' ); ?></option>
						</select>
						<div>
								<div class="openai-settings" <?php echo ( $current_provider !== 'openai' ) ? 'style="display:none;"' : ''; ?>>
									<label for="saiap-model" class="screen-reader-text"><?php esc_html_e( 'OpenAI Model:', 'clearpost-simple-ai-auto-post' ); ?></label>
									<select name="saiap_openai_model" id="saiap-model" class="regular-text">
										<?php
										if ( ! array_key_exists( $current_openai_model, $models['openai'] ) ) {
											$current_openai_model = saiap_first_model_in_list( $models['openai'] );
										}
										foreach ( $models['openai'] as $model_id => $model_name ) :
											?>
											<option 
												value="<?php echo esc_attr( $model_id ); ?>" 
												<?php selected( $current_openai_model, $model_id ); ?>
											>
												<?php echo esc_html( $model_name ); ?>
											</option>
										<?php endforeach; ?>
									</select>
								</div>
								<div class="anthropic-settings" <?php echo ( $current_provider !== 'anthropic' ) ? 'style="display:none;"' : ''; ?>>
									<label for="saiap-anthropic-model" class="screen-reader-text"><?php esc_html_e( 'Anthropic Model:', 'clearpost-simple-ai-auto-post' ); ?></label>
									<select name="saiap_anthropic_model" id="saiap-anthropic-model" class="regular-text">
										<?php
										if ( ! array_key_exists( $current_anthropic_model, $models['anthropic'] ) ) {
											$current_anthropic_model = saiap_first_model_in_list( $models['anthropic'] );
										}
										foreach ( $models['anthropic'] as $model_id => $model_name ) :
											?>
											<option 
												value="<?php echo esc_attr( $model_id ); ?>" 
												<?php selected( $current_anthropic_model, $model_id ); ?>
											>
												<?php echo esc_html( $model_name ); ?>
											</option>
										<?php endforeach; ?>
									</select>
								</div>
								<div class="gemini-settings" <?php echo ( $current_provider !== 'gemini' ) ? 'style="display:none;"' : ''; ?>>
									<label for="saiap-gemini-model" class="screen-reader-text"><?php esc_html_e( 'Gemini Model:', 'clearpost-simple-ai-auto-post' ); ?></label>
									<select name="saiap_gemini_model" id="saiap-gemini-model" class="regular-text">
										<?php
										$current_gemini_model = get_option( 'saiap_gemini_model', saiap_default_model_for_provider( 'gemini' ) );
										if ( ! array_key_exists( $current_gemini_model, $models['gemini'] ) ) {
											$current_gemini_model = saiap_first_model_in_list( $models['gemini'] );
										}
										foreach ( $models['gemini'] as $model_id => $model_name ) :
											?>
											<option 
												value="<?php echo esc_attr( $model_id ); ?>" 
												<?php selected( $current_gemini_model, $model_id ); ?>
											>
												<?php echo esc_html( $model_name ); ?>
											</option>
										<?php endforeach; ?>
									</select>
								</div>
						</div>
					</div>
				</div>

				<div class="cp-rule" data-cp="rule">
					<div class="cp-rule__t" data-cp="rule.t">
						<label for="saiap-type-key"><?php esc_html_e( 'Post type example', 'clearpost-simple-ai-auto-post' ); ?></label>
						<small><?php esc_html_e( 'Choose a post type map to guide structure and style, or leave as Auto-infer.', 'clearpost-simple-ai-auto-post' ); ?></small>
					</div>
					<select name="type_key" id="saiap-type-key">
						<option value=""><?php esc_html_e( 'Auto-infer', 'clearpost-simple-ai-auto-post' ); ?></option>
					</select>
				</div>

				<div class="cp-rule" data-cp="rule">
					<div class="cp-rule__t" data-cp="rule.t"><label for="saiap-post-type"><?php esc_html_e( 'Post type', 'clearpost-simple-ai-auto-post' ); ?></label></div>
					<select name="post_type" id="saiap-post-type">
									<?php foreach ( $post_types as $post_type ) : ?>
										<option value="<?php echo esc_attr( $post_type->name ); ?>" <?php selected( $current_post_type, $post_type->name ); ?>>
											<?php echo esc_html( $post_type->labels->singular_name ); ?>
										</option>
									<?php endforeach; ?>
					</select>
				</div>

				<div class="cp-rule" data-cp="rule">
					<div class="cp-rule__t" data-cp="rule.t"><label for="saiap-post-author"><?php esc_html_e( 'Author', 'clearpost-simple-ai-auto-post' ); ?></label></div>
					<select name="post_author" id="saiap-post-author">
									<?php
									$authors        = get_users( array( 'capability' => 'publish_posts' ) );
									$current_author = get_option( 'saiap_post_author', get_current_user_id() );
									foreach ( $authors as $author ) :
										?>
										<option value="<?php echo esc_attr( $author->ID ); ?>" <?php selected( $current_author, $author->ID ); ?>>
											<?php echo esc_html( $author->display_name ); ?>
										</option>
									<?php endforeach; ?>
					</select>
				</div>

				<div class="cp-rule" data-cp="rule">
					<div class="cp-rule__t" data-cp="rule.t">
						<label for="saiap_link_field_name"><?php esc_html_e( 'Link field', 'clearpost-simple-ai-auto-post' ); ?></label>
						<small><?php esc_html_e( 'Select which field to put the AI-selected link into.', 'clearpost-simple-ai-auto-post' ); ?></small>
					</div>
					<select name="saiap_link_field_name" id="saiap_link_field_name">
									<option value=""><?php esc_html_e( 'Select a field', 'clearpost-simple-ai-auto-post' ); ?></option>
									<?php
									$current_link_field = get_option( 'saiap_link_field_name', '' );
									foreach ( $custom_fields as $field_name => $field ) {
										if ( in_array( $field['type'], array( 'text', 'textarea', 'wysiwyg' ) ) ) {
											?>
											<option value="<?php echo esc_attr( $field_name ); ?>" <?php selected( $current_link_field, $field_name ); ?>>
												<?php echo esc_html( $field['label'] ); ?>
											</option>
											<?php
										}
										if ( $field['type'] == 'repeater' && ! empty( $field['subfields'] ) ) {
											foreach ( $field['subfields'] as $subfield_name => $subfield ) {
												if ( in_array( $subfield['type'], array( 'text', 'textarea', 'wysiwyg', 'link' ) ) ) {
													$field_key = $field_name . '|' . $subfield_name;
													?>
													<option value="<?php echo esc_attr( $field_key ); ?>" <?php selected( $current_link_field, $field_key ); ?>>
														<?php echo esc_html( $field['label'] . ' - ' . $subfield['label'] ); ?>
													</option>
													<?php
												}
											}
										}
									}
									?>
					</select>
				</div>

				<div class="saiap-write__foot">
					<button type="submit" id="saiap-generate-button" class="cp-btn cp-btn--primary" data-cp="btn" data-cp-state="primary" <?php disabled( ! $can_generate ); ?>>
						<?php esc_html_e( 'Generate Post', 'clearpost-simple-ai-auto-post' ); ?>
					</button>
					<button type="button" id="saiap-save-defaults" class="cp-btn" data-cp="btn">
						<?php esc_html_e( 'Save as defaults', 'clearpost-simple-ai-auto-post' ); ?>
					</button>
				</div>

				<!-- Loader: what the writer is doing now, and for how long (N29). -->
				<div id="saiap-loader" class="saiap-write__loader" role="status" aria-live="polite">
					<span class="cp-spin"></span>
					<div class="loader-content">
						<p class="saiap-write__phase"><?php esc_html_e( 'Generating content...', 'clearpost-simple-ai-auto-post' ); ?></p>
						<p class="saiap-write__sub"><?php esc_html_e( 'This may take a minute or two depending on the complexity of your prompt.', 'clearpost-simple-ai-auto-post' ); ?></p>
					</div>
				</div>
			</form>

			<?php
				// Show a small Premium CTA when no license and no API keys are configured
				$openai_key    = get_option( 'saiap_openai_api_key', '' );
				$anthropic_key = get_option( 'saiap_anthropic_api_key', '' );
				$gemini_key    = get_option( 'saiap_gemini_api_key', '' );
				if ( empty( $license_key ) && empty( $openai_key ) && empty( $anthropic_key ) && empty( $gemini_key ) ) :
			?>
			<div id="saiap-generate-cta" class="cp-grp" style="display: none;">
				<div class="cp-conn" style="border-top:0">
					<span>
						<?php esc_html_e( 'Grow organic traffic on autopilot while you sleep - with ClearPost Premium.', 'clearpost-simple-ai-auto-post' ); ?>
						<a href="https://clearpostplugin.com/" target="_blank"><?php esc_html_e( 'Generate traffic on autopilot', 'clearpost-simple-ai-auto-post' ); ?></a>
					</span>
					<button type="button" class="cp-btn" id="saiap-generate-cta-dismiss"><?php esc_html_e( 'Dismiss', 'clearpost-simple-ai-auto-post' ); ?></button>
				</div>
			</div>
			<?php endif; ?>
		</div>

		<div class="cp-grp saiap-write__side" data-cp="group">
			<div class="cp-grp__h" data-cp="group.h"><h3><?php esc_html_e( 'History', 'clearpost-simple-ai-auto-post' ); ?></h3></div>
			<div class="saiap-write__history"><?php saiap_render_prompt_history(); ?></div>
		</div>
	</div>
	<?php
}

/**
 * Get the system prompt for content generation
 *
 * @return string The system prompt
 */
function saiap_get_system_prompt() {
	$prompt = 'Provide your response in EXACTLY this format. Do not include any extra sections or commentary.
Title: [Your generated title here]

Content: [Your generated content here, which MUST be serialized as valid Gutenberg blocks. For paragraphs, you MUST wrap text with both block comments and a <p> tag, like this:
<!-- wp:paragraph --><p>Your first paragraph text here.</p><!-- /wp:paragraph -->
<!-- wp:paragraph --><p>Your second paragraph text here.</p><!-- /wp:paragraph -->

For headings, use:
<!-- wp:heading {"level":2} --><h2>Your H2 here</h2><!-- /wp:heading -->
<!-- wp:heading {"level":3} --><h3>Your H3 here</h3><!-- /wp:heading -->

For tables, you MUST serialize as a Gutenberg core/table block (do NOT output a bare <table>). Use exactly this shape:
<!-- wp:table -->
<figure class="wp-block-table">
  <table>
    <thead><tr><th>Header 1</th><th>Header 2</th></tr></thead>
    <tbody><tr><td>Cell 1</td><td>Cell 2</td></tr></tbody>
  </table>
</figure>
<!-- /wp:table -->
If you set {"hasFixedLayout":true}, you MUST mirror it with <table class="has-fixed-layout"> and with the attribute in the opening block comment, e.g.:
<!-- wp:table {"hasFixedLayout":true} -->
<figure class="wp-block-table">
  <table class="has-fixed-layout">
    <thead>...</thead><tbody>...</tbody>
  </table>
</figure>
<!-- /wp:table -->

Claims and Sourcing Policy (STRICT):
- Only include specific factual claims (numbers, dates, named entities, rankings, prices, availability, capacities, addresses, certifications, “best/most” style claims) if they are clearly supported by the provided Site Context or your verified knowledge from a source on the web. Do NOT invent or guess.
- If you cannot confidently support a specific claim:
  - Omit the unsupported subsection/row entirely, OR
  - In tables, use N/A or “Contact for current details” instead of a fabricated value.
- Do NOT add citations in the output unless explicitly requested. Verify silently; the rendered content must remain professional and self-contained.
- Never fabricate content to satisfy a structural slot; structure is secondary to accuracy.

Opening quality rules:
- Never start the first paragraph with the phrase "At ClearPost, we".
- Do not use formulaic brand-first openers such as "At ClearPost" or "Here at ClearPost". Start with the reader\'s problem, a concrete benefit, or the topic itself.

Rules:
- Do NOT use Markdown (no **bold**, *italics*, backticks, or lists).
- For ALL inline links inside the Content section, you MUST use standard HTML anchor tags only, e.g. <a href="https://example.com">Descriptive text</a>. Never use Markdown link syntax like [label](https://example.com) anywhere in the response.
- Do NOT output any blocks without html tags like <p>…</p> inside.
- Do NOT output any text outside the Title/Content/Link/Link Title sections.
]

Link: [Your generated link here. MUST be a valid URL, structured as a URL with protocol (e.g. https://www.google.com) and NOT in markdown format]
Link Title: [Your generated link title here, MUST be different from the title of the post]';

	// Allow plugins to modify the system prompt
	return apply_filters( 'saiap_system_prompt', $prompt );
}

/**
 * N54: the topic every install used to ship as its prompt. A saved copy of it is not the owner's prompt.
 */
const SAIAP_OLD_DEFAULT_PROMPT = 'Generate a new blog post about the benefits of using AI in daily life.';

/**
 * The owner's saved prompt for Write a post; empty when none, or when it is the old shipped default.
 *
 * @return string
 */
function saiap_saved_prompt() {
	$prompt = (string) get_option( 'saiap_ai_prompt', '' );
	return SAIAP_OLD_DEFAULT_PROMPT === trim( $prompt ) ? '' : $prompt;
}

/**
 * The Write a post box's placeholder: a topic from the site's own profile when the plugin has one, else a plain question.
 *
 * @return string
 */
function saiap_prompt_placeholder() {
	$context = get_option( 'saiap_context_cache', null );
	$topics  = is_array( $context ) && isset( $context['topics'] ) ? $context['topics'] : array();
	if ( is_string( $topics ) ) {
		$topics = explode( "\n", $topics );
	}
	foreach ( (array) $topics as $topic ) {
		$topic = is_scalar( $topic ) ? trim( wp_strip_all_tags( (string) $topic ) ) : '';
		if ( '' !== $topic ) {
			/* translators: %s: a topic from the site's own profile. */
			return sprintf( __( 'What should this post be about? For example: %s', 'clearpost-simple-ai-auto-post' ), $topic );
		}
	}
	return __( 'What should this post be about?', 'clearpost-simple-ai-auto-post' );
}

/**
 * Save settings and generate a new post
 */
function saiap_save_settings_and_generate_post() {
	try {
		// Verify nonce
		if ( ! isset( $_POST['saiap_form_nonce'] ) && ! isset( $_POST['nonce'] ) ) {
			throw new Exception( __( 'Invalid nonce verification', 'clearpost-simple-ai-auto-post' ) );
		}

		$nonce = isset( $_POST['saiap_form_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['saiap_form_nonce'] ) ) : sanitize_text_field( wp_unslash( $_POST['nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'saiap_form_action' ) ) {
			throw new Exception( __( 'Invalid nonce verification', 'clearpost-simple-ai-auto-post' ) );
		}

		// J29: with no model posted, the provider's default from the central list.
		$fallback_model = saiap_default_model_for_provider( isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : 'openai' );

		// Get and sanitize form data for settings updates
		update_option( 'saiap_ai_prompt', isset( $_POST['prompt'] ) ? sanitize_textarea_field( wp_unslash( $_POST['prompt'] ) ) : '' );
		update_option( 'saiap_model', isset( $_POST['model'] ) ? sanitize_text_field( wp_unslash( $_POST['model'] ) ) : $fallback_model );
		update_option( 'saiap_default_provider', isset( $_POST['saiap_default_provider'] ) ? sanitize_text_field( wp_unslash( $_POST['saiap_default_provider'] ) ) : 'openai' );
		update_option( 'saiap_post_type', isset( $_POST['post_type'] ) ? sanitize_text_field( wp_unslash( $_POST['post_type'] ) ) : 'post' );
		if ( isset( $_POST['saiap_link_field_name'] ) ) {
			update_option( 'saiap_link_field_name', sanitize_text_field( wp_unslash( $_POST['saiap_link_field_name'] ) ) );
		}

		// Prepare args for the orchestrator
		$prompt = isset( $_POST['prompt'] ) ? sanitize_textarea_field( wp_unslash( $_POST['prompt'] ) ) : '';
		if ( empty( $prompt ) ) {
			throw new Exception( __( 'Please enter a prompt', 'clearpost-simple-ai-auto-post' ) );
		}
        
		$provider = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : get_option('saiap_default_provider', 'openai');
		
		$model = isset( $_POST['model'] ) ? sanitize_text_field( wp_unslash( $_POST['model'] ) ) : $fallback_model;

		$custom_fields = array();
		if ( isset( $_POST['custom_fields'] ) && is_array( $_POST['custom_fields'] ) ) {
			$custom_fields = array_map( 'sanitize_text_field', wp_unslash( $_POST['custom_fields'] ) );
		}

		$type_key = '';
		if ( isset( $_POST['type_key'] ) ) {
			$type_key = sanitize_text_field( wp_unslash( $_POST['type_key'] ) );
		}

		$args = array(
			'prompt'        => $prompt,
			'provider'      => $provider,
			'model'         => $model,
			'post_type'     => get_option('saiap_post_type'),
			'title'         => isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '',
			'custom_fields' => $custom_fields,
			'type_key'      => $type_key,
			// N29: a backend that supports it answers with a job to poll, never a request held open for minutes.
			'respond'       => 'job',
		);

		// Call the orchestrator
		$result = saiap_orchestrate_post_creation( $args );

		// Check if the result is a WP_Error
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			wp_send_json_error(
				array(
					'message' => $result->get_error_message(),
					'upgrade' => is_array( $data ) && isset( $data['upgrade'] ) ? $data['upgrade'] : null,
				)
			);
		}

		// Return success response
		wp_send_json_success( $result );

	} catch ( Exception $e ) {
		wp_send_json_error( array( 'message' => $e->getMessage() ) );
	}
}
add_action( 'wp_ajax_saiap_generate_post', 'saiap_save_settings_and_generate_post' );

/**
 * Where a Write a post job stands (N29). While it runs: `job_id` and `state` (the page words it). Once the backend's
 * job completed, which it does only after every claim was checked: the post is created here and the same payload as
 * the old synchronous answer is returned. A held post or a failure: the backend's own calm words, and no post.
 */
function saiap_ajax_generate_post_status() {
	check_ajax_referer( 'saiap_form_action', 'nonce' );
	if ( ! current_user_can( 'edit_posts' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have sufficient permissions to perform this action.', 'clearpost-simple-ai-auto-post' ) ) );
	}
	$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
	$key    = saiap_write_job_key( $job_id );
	$args   = '' === $job_id ? false : get_transient( $key );
	$lost   = __( 'ClearPost lost track of this post while it was being written, so nothing was added to your site. Please generate it again.', 'clearpost-simple-ai-auto-post' );
	if ( '' === $job_id ) {
		wp_send_json_error( array( 'message' => $lost ) );
	}
	if ( ! is_array( $args ) ) {
		// The job's record is gone: another tab following it took it. That tab's post is shown here too, or its failure.
		// Otherwise this tab keeps asking, and the page's 20-minute limit ends a job that was truly lost, so no read
		// order can say "lost" while the post is being made.
		$done = get_transient( $key . '_done' );
		if ( is_array( $done ) ) {
			wp_send_json_success( $done );
		}
		if ( is_string( $done ) && '' !== $done ) {
			wp_send_json_error( array( 'message' => $done ) );
		}
		wp_send_json_success( array( 'job_id' => $job_id, 'state' => 'unreachable' ) );
	}

	$response = wp_remote_get( SAIAP_PREMIUM_API_URL . '/api/generate/job/' . rawurlencode( $job_id ), array( 'timeout' => 15 ) );
	if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) >= 500 ) {
		// A blip on the way to ClearPost: the job carries on there, so the page asks again.
		wp_send_json_success( array( 'job_id' => $job_id, 'state' => 'unreachable' ) );
	}
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	// A job that ended without a post: its words go in _done before the record goes, so another tab on the same job
	// (or this one, if this answer is lost) says the same at once instead of waiting out the page's 20-minute limit.
	$failed = __( 'The post could not be written. Nothing was added to your site. Please try again.', 'clearpost-simple-ai-auto-post' );
	if ( 404 === (int) wp_remote_retrieve_response_code( $response ) || ! is_array( $data ) ) {
		set_transient( $key . '_done', $lost, 20 * MINUTE_IN_SECONDS );
		delete_transient( $key );
		wp_send_json_error( array( 'message' => $lost ) );
	}

	$state = isset( $data['state'] ) ? (string) $data['state'] : '';
	if ( 'error' === $state ) {
		$message = ! empty( $data['error'] ) ? (string) $data['error'] : $failed;
		set_transient( $key . '_done', $message, 20 * MINUTE_IN_SECONDS );
		delete_transient( $key );
		wp_send_json_error( array( 'message' => $message ) );
	}
	if ( 'completed' === $state && ! empty( $data['result']['content'] ) ) {
		// Two tabs can follow the same job and both get here. Deleting the job's record is the claim: the database
		// (or object cache) removes it for one request only, so only that request creates the post. The other keeps
		// asking and is answered from the _done record, which only the claiming request writes.
		if ( ! delete_transient( $key ) ) {
			wp_send_json_success( array( 'job_id' => $job_id, 'state' => 'unreachable' ) );
		}
		$created = saiap_finish_post_creation( $args, $data['result'] );
		set_transient( $key . '_done', is_array( $created ) ? $created : $failed, 20 * MINUTE_IN_SECONDS );
		wp_send_json_success( $created );
	}

	wp_send_json_success( array( 'job_id' => $job_id, 'state' => $state ) );
}
add_action( 'wp_ajax_saiap_generate_post_status', 'saiap_ajax_generate_post_status' );

/**
 * Extracts the title from the AI response.
 *
 * @param string $response The full AI response.
 * @return string The extracted title.
 */
function saiap_extract_title( $response ) {
	$title_match = array();
	if ( preg_match( '/Title:\s*(.*?)\s*$/', $response, $title_match ) ) {
		return trim( $title_match[1] );
	}
	return '';
}

/**
 * Extracts the content from the AI response.
 *
 * @param string $response The full AI response.
 * @return string The extracted content.
 */
function saiap_extract_content( $response ) {
	$content_match = array();
	if ( preg_match( '/Content:\s*(.*?)\s*$/', $response, $content_match ) ) {
		return trim( $content_match[1] );
	}
	return '';
}

/**
 * Extracts the link from the AI response.
 *
 * @param string $response The full AI response.
 * @return string The extracted link.
 */
function saiap_extract_link( $response ) {
	$link_match = array();
	if ( preg_match( '/Link:\s*(.*?)\s*$/', $response, $link_match ) ) {
		return trim( $link_match[1] );
	}
	return '';
}

/**
 * Extracts the link title from the AI response.
 *
 * @param string $response The full AI response.
 * @return string The extracted link title.
 */
function saiap_extract_link_title( $response ) {
	$link_title_match = array();
	if ( preg_match( '/Link Title:\s*(.*?)\s*$/', $response, $link_title_match ) ) {
		return trim( $link_title_match[1] );
	}
	return '';
}
