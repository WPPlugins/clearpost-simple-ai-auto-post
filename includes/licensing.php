<?php
/**
 * Licensing and Premium Features
 *
 * This file contains all license key saving and Premium tab rendering.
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
 * Save license key from form submission
 */
function saiap_save_license() {
	// Check user capabilities
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Insufficient permissions' );
		return;
	}

	// Verify nonce from POST request
	if ( ! isset( $_POST['saiap_license_form_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['saiap_license_form_nonce'] ) ), 'saiap_save_license_action' ) ) {
		wp_send_json_error( 'Invalid nonce verification' );
		return;
	}

	// Sanitize and validate license key
	$license_key = isset( $_POST['saiap_license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['saiap_license_key'] ) ) : '';
	update_option( 'saiap_license_key', $license_key );

	// Validate the license key immediately to provide feedback to the user, doesn't store the result
	$validation_result = saiap_validate_license_key( $license_key );
	
	wp_send_json_success(
		array(
			'message' => 'License key settings updated.',
			'validation' => $validation_result,
		)
	);
}
add_action( 'wp_ajax_saiap_save_license', 'saiap_save_license' );

/**
 * Validate license key helper function
 * 
 * @param string $license_key Optional license key to validate. If not provided, uses stored key.
 * @return array Validation result with 'isValid' boolean and other data - not stored, only used for immediate feedback to the user
 */
function saiap_validate_license_key( $license_key = '' ) {
	if ( empty( $license_key ) ) {
		$license_key = get_option( 'saiap_license_key' );
	}
	
	if ( empty( $license_key ) ) {
		return array( 'isValid' => false, 'error' => 'No license key provided' );
	}

	// Make request to premium API just to validate the license key, doesn't store the result
	$response = wp_remote_post(
		'https://saiap.gopurposego.com/api/validate',
		array(
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode(
				array(
					'license_key' => $license_key,
					'domain'      => saiap_get_server_host(),
				)
			),
			'timeout' => 15,
		)
	);

	if ( is_wp_error( $response ) ) {
		return array( 'isValid' => false, 'error' => $response->get_error_message() );
	}

	$result = json_decode( wp_remote_retrieve_body( $response ), true );
	return $result ?: array( 'isValid' => false, 'error' => 'Invalid response from validation service' );
}

/**
 * AJAX endpoint for manual license validation, only used for immediate feedback to the user on license key save and not stored
 */
function saiap_ajax_validate_license() {
	check_ajax_referer( 'saiap_validate_license', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Unauthorized' );
	}

	// Check if domain is set in POST data
	if ( ! isset( $_POST['domain'] ) ) {
		wp_send_json_error( 'Domain parameter is required' );
		return;
	}

	$result = saiap_validate_license_key();
	
	if ( $result['isValid'] ) {
		wp_send_json_success( $result );
	} else {
		wp_send_json_error( $result['error'] ?? 'License validation failed' );
	}
}
add_action( 'wp_ajax_saiap_validate_license', 'saiap_ajax_validate_license' );

/**
 * Render the premium tab content
 *
 * @param string $license_key The current license key
 */
function saiap_render_premium_tab( $license_key ) {
	// Track page view
	saiap_track_event(
		'premium_page_viewed',
		array(
			'has_license' => !empty( $license_key ) ? 'yes' : 'no',
		)
	);

	?>
	<?php if ( empty( $license_key ) ) : ?>
	<div class="container">
		<div class="card">
			<h3 class="spacing-16-row"><?php esc_html_e( 'Grow organic traffic on autopilot', 'clearpost-simple-ai-auto-post' ); ?></h3>
			
			<div class="row">
				<div class="col col-6">
					<p class="body-text spacing-16-row">
					<?php
						esc_html_e( 'Finally get found on Google. Get recommended by ChatGPT. Get the content engine that runs while you sleep.', 'clearpost-simple-ai-auto-post' );
					?>
					</p>
					<ul>
						<li class="body-text spacing-8-row"><?php esc_html_e( '✓ Relax while your AI content engine pumps out content that drives organic traffic to your site.', 'clearpost-simple-ai-auto-post' ); ?></li>
						<li class="body-text spacing-8-row"><?php esc_html_e( '✓ Context + SEO AI Agent deeply analyzes your site, target audience, and objectives to produce a context architecture that ensures your new posts naturally rank and sound like you.', 'clearpost-simple-ai-auto-post' ); ?></li>
						<li class="body-text spacing-8-row"><?php esc_html_e( '✓ ClearPost autonomously schedules and generates articles every day, then pings you to review and publish.', 'clearpost-simple-ai-auto-post' ); ?></li>
						<li class="body-text spacing-8-row"><?php esc_html_e( '✓ AI Chat-to-Edit: Just chat with the AI and watch it edit your posts in real time.', 'clearpost-simple-ai-auto-post' ); ?></li>						
						<li class="body-text spacing-8-row"><?php esc_html_e( '✓ Auto Google Image Search: Our AI does a Google Image search for you, and suggests images for every post.', 'clearpost-simple-ai-auto-post' ); ?></li>
						<li class="body-text spacing-8-row"><?php esc_html_e( '✓ AI that lives in your site: ClearPost is WordPress-native, and always learning and getting smarter - so your content gets better and better over time.', 'clearpost-simple-ai-auto-post' ); ?></li>
						<li class="body-text spacing-8-row"><?php esc_html_e( '✓ Premium support', 'clearpost-simple-ai-auto-post' ); ?></li>
					</ul>
				</div>
				<div class="col col-6">
					<div style="background: var(--surface-secondary); padding: 16px; border-left: 4px solid var(--primary-color);">
						<h4><?php esc_html_e( 'What\'s blocking you now:', 'clearpost-simple-ai-auto-post' ); ?></h4>
						<ul style="margin: 8px 0 16px 20px;">
							<li class="small-text"><?php esc_html_e( 'Drafts stay unfinished because you\'re running the whole site.', 'clearpost-simple-ai-auto-post' ); ?></li>
							<li class="small-text"><?php esc_html_e( 'A couple of posts a month can\'t outrank sites that publish daily.', 'clearpost-simple-ai-auto-post' ); ?></li>
							<li class="small-text"><?php esc_html_e( 'Freelancers cost more than the revenue you\'re trying to earn.', 'clearpost-simple-ai-auto-post' ); ?></li>
						</ul>
						
						<p class="small-text" style="margin: 16px 0 8px 0;">
							<?php esc_html_e( 'Imagine the impact on your business when you start publishing great content every single day.', 'clearpost-simple-ai-auto-post' ); ?>
						</p>
						
						<h4><?php esc_html_e( 'Picture your analytics one month from now:', 'clearpost-simple-ai-auto-post' ); ?></h4>
						<ul style="margin: 8px 0 16px 20px;">
							<li class="small-text"><?php esc_html_e( 'A fresh article goes live every single day.', 'clearpost-simple-ai-auto-post' ); ?></li>
							<li class="small-text"><?php esc_html_e( 'Search impressions climb, clicks follow, conversions roll in.', 'clearpost-simple-ai-auto-post' ); ?></li>
							<li class="small-text"><?php esc_html_e( 'Competitors wonder how you suddenly outpace their content teams.', 'clearpost-simple-ai-auto-post' ); ?></li>
						</ul>
						
						<p class="small-text" style="margin: 0; font-weight: 600;">
							<?php esc_html_e( 'That starts now.', 'clearpost-simple-ai-auto-post' ); ?>
						</p>
					</div>
								
					<div class="spacing-24">
						<a href="https://clearpostplugin.com/" target="_blank" class="primary-button" style="display: inline-block; text-decoration: none;">
							<?php esc_html_e( 'Grow organic traffic on autopilot', 'clearpost-simple-ai-auto-post' ); ?>
						</a>
					</div>
				</div>
			</div>

		</div>
	</div>
	<?php endif; ?>
	<div class="container">
		<div class="card">
			<div class="col col-6">
				<h3 class="spacing-16-row"><?php esc_html_e( 'License Management', 'clearpost-simple-ai-auto-post' ); ?></h3>
				
				<form id="saiap-license-form" method="post">
					<?php saiap_render_nonce_field(); ?>
					<?php wp_nonce_field( 'saiap_save_license_action', 'saiap_license_form_nonce' ); ?>
					
					<div class="spacing-16-row">
						<label for="saiap-license-key" class="body-text"><?php esc_html_e( 'License Key:', 'clearpost-simple-ai-auto-post' ); ?></label>
						<input type="text" id="saiap-license-key" name="license_key" class="regular-text" value="<?php echo esc_attr( $license_key ); ?>" 
						<?php
						if ( !empty( $license_key ) ) {
							echo 'readonly';}
						?>
						>
					</div>
					
					<div class="spacing-16-row">
						<?php if ( !empty( $license_key ) ) : ?>
							<p class="small-text" style="color: var(--success-color);">
								<?php esc_html_e( 'License key saved.', 'clearpost-simple-ai-auto-post' ); ?>
							</p>
						<?php else : ?>
							<p class="small-text" style="color: var(--text-secondary);">
								<?php esc_html_e( 'Enter your license key to activate premium features.', 'clearpost-simple-ai-auto-post' ); ?>
							</p>
						<?php endif; ?>
					</div>
					
					<div class="spacing-24">
						<?php if ( !empty( $license_key ) ) : ?>
							<button type="submit" name="saiap_clear_license" class="secondary-button" id="saiap-clear-license">
								<?php esc_html_e( 'Clear License Key', 'clearpost-simple-ai-auto-post' ); ?>
							</button>
						<?php else : ?>
							<button type="submit" name="saiap_activate_license" class="primary-button" id="saiap-activate-license">
								<?php esc_html_e( 'Save License Key', 'clearpost-simple-ai-auto-post' ); ?>
							</button>
						<?php endif; ?>
					</div>
				</form>
				
				<?php if ( !empty( $license_key ) ) : ?>
					<div class="spacing-16" style="background: var(--surface-secondary); padding: 16px; border-left: 4px solid var(--text-secondary);">
						<p class="small-text" style="margin: 0;">
							<?php esc_html_e( 'To cancel your subscription, please email ', 'clearpost-simple-ai-auto-post' ); ?>
							<a href="mailto:support@clearpostplugin.com">support@clearpostplugin.com</a>
						</p>
					</div>
				<?php endif; ?>
			</div>
		</div>
	</div>
	<?php
}

/**
 * Generate content using premium API
 *
 * @param array  $request_data The request data including model, messages, etc.
 * @param string $provider The AI provider (openai, anthropic, or gemini)
 * @return array Generated content response from premium API
 * @throws Exception If the API request fails or returns an error
 */
function saiap_generate_premium_content( $request_data, $provider = 'openai' ) {
	$license_key = get_option( 'saiap_license_key' );
	$domain      = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';

	$response = wp_remote_post(
		'https://saiap.gopurposego.com/api/generate',
		array(
			'headers' => array(
				'Content-Type' => 'application/json',
			),
			'body'    => wp_json_encode(
				array_merge(
					$request_data,
					array(
						'license_key' => $license_key,
						'domain'      => $domain,
						'provider'    => $provider,
					)
				)
			),
			'timeout' => 120,
		)
	);

	if ( is_wp_error( $response ) ) {
		throw new Exception( esc_html( $response->get_error_message() ) );
	}

	$body = wp_remote_retrieve_body( $response );
	$data = json_decode( $body, true );

	if ( ! $data || isset( $data['error'] ) ) {
		throw new Exception( isset( $data['error'] ) ? esc_html( $data['error'] ) : 'Invalid response from premium API' );
	}

	if ( function_exists( 'saiap_premium_onboarding_mark_step_complete' ) ) {
		saiap_premium_onboarding_mark_step_complete( 2 );
	}

	return $data;
}
