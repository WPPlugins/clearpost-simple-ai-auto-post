<?php
/**
 * Onboarding Checklist Feature
 *
 * Provides a horizontal progress bar onboarding checklist that appears at the top
 * of plugin admin pages when setup is incomplete.
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Initialize onboarding hooks
 */
function saiap_onboarding_init() {
	// Only show on plugin admin pages
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( is_admin() && isset( $_GET['page'] ) && sanitize_text_field( wp_unslash( $_GET['page'] ) ) === 'saiap' ) {
		// Do not show onboarding for premium users (license key present)
		$license_key = get_option( 'saiap_license_key', '' );
		if ( empty( $license_key ) ) {
			add_action( 'admin_notices', 'saiap_render_onboarding_checklist' );
		}
	}

	// Register AJAX handlers
	add_action( 'wp_ajax_saiap_dismiss_onboarding', 'saiap_ajax_dismiss_onboarding' );
}
add_action( 'admin_init', 'saiap_onboarding_init' );

/**
 * Check if Step 1 is complete: Save at least one AI provider API key (or have premium license)
 */
function saiap_onboarding_step1_complete() {

	// Check if any API key is saved
	$openai_key    = get_option( 'saiap_openai_api_key', '' );
	$anthropic_key = get_option( 'saiap_anthropic_api_key', '' );
	$gemini_key    = get_option( 'saiap_gemini_api_key', '' );

	return ! empty( $openai_key ) || ! empty( $anthropic_key ) || ! empty( $gemini_key );
}

/**
 * Check if Step 2 is complete: Generate first post (detected via prompt history)
 */
function saiap_onboarding_step2_complete() {
	global $wpdb;

	$table_name = $wpdb->prefix . 'saiap_prompts';
	// Using direct query with sanitized table name (WordPress core table prefix + hardcoded suffix)
	$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name}" );

	return $count > 0;
}

/**
 * Check if Step 3 is complete: Publish first generated post (detected via prompt-post relationship and post status)
 */
function saiap_onboarding_step3_complete() {
	global $wpdb;

	$prompt_posts_table = $wpdb->prefix . 'saiap_prompt_posts';

	// Get all post IDs that were generated from prompts
	// Using direct query with sanitized table name (WordPress core table prefix + hardcoded suffix)
	$post_ids = $wpdb->get_col( "SELECT post_id FROM {$prompt_posts_table}" );

	if ( empty( $post_ids ) ) {
		return false;
	}

	// Check if any of these posts are published
	$post_ids        = array_map( 'intval', $post_ids ); // Ensure all are integers
	$placeholders    = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
	$published_count = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID IN ({$placeholders}) AND post_status = %s",
			array_merge( $post_ids, array( 'publish' ) )
		)
	);

	return $published_count > 0;
}

/**
 * Check if onboarding is complete
 */
function saiap_onboarding_is_complete() {
	return saiap_onboarding_step1_complete() &&
			saiap_onboarding_step2_complete() &&
			saiap_onboarding_step3_complete();
}

/**
 * Check if onboarding has been dismissed
 */
function saiap_onboarding_is_dismissed() {
	return get_option( 'saiap_onboarding_dismissed', false );
}

/**
 * Render the onboarding checklist
 */
function saiap_render_onboarding_checklist() {
	// Do not render onboarding for premium users (license key present)
	$license_key = get_option( 'saiap_license_key', '' );
	if ( ! empty( $license_key ) ) {
		return;
	}

	// Don't show if dismissed or complete
	if ( saiap_onboarding_is_dismissed() || saiap_onboarding_is_complete() ) {
		return;
	}

	$step1_complete = saiap_onboarding_step1_complete();
	$step2_complete = saiap_onboarding_step2_complete();
	$step3_complete = saiap_onboarding_step3_complete();

	$completed_steps = 0;
	if ( $step1_complete ) {
		++$completed_steps;
	}
	if ( $step2_complete ) {
		++$completed_steps;
	}
	if ( $step3_complete ) {
		++$completed_steps;
	}

	$progress_percentage = ( $completed_steps / 3 ) * 100;

	?>
	<div id="saiap-onboarding-checklist" class="notice notice-info is-dismissible">
		<div class="saiap-onboarding-container">
			<div class="saiap-onboarding-header">
				<h3><?php esc_html_e( 'Get Started with ClearPost Simple AI Auto Post', 'clearpost-simple-ai-auto-post' ); ?></h3>
				<p><?php esc_html_e( 'Complete these steps to start generating content with AI:', 'clearpost-simple-ai-auto-post' ); ?></p>
			</div>
			
			<div class="saiap-onboarding-steps">
				<div class="saiap-step <?php echo $step1_complete ? 'completed' : 'incomplete'; ?>">
					<div class="saiap-step-indicator">
						<?php if ( $step1_complete ) : ?>
							<span class="dashicons dashicons-yes-alt"></span>
						<?php else : ?>
							<span class="saiap-step-number">1</span>
						<?php endif; ?>
					</div>
					<div class="saiap-step-content">
						<h4><?php esc_html_e( 'Add AI Provider API Key', 'clearpost-simple-ai-auto-post' ); ?></h4>
						<p><?php esc_html_e( 'Configure your OpenAI, Anthropic, or Google Gemini API key to enable AI content generation.', 'clearpost-simple-ai-auto-post' ); ?></p>
						<?php if ( ! $step1_complete ) : ?>
						<a href="?page=saiap&tab=ai-settings" class="button button-primary saiap-step-primary-action"><?php esc_html_e( 'Add API Key', 'clearpost-simple-ai-auto-post' ); ?></a>
						<?php endif; ?>
					</div>
				</div>
				
				<div class="saiap-step <?php echo $step2_complete ? 'completed' : 'incomplete'; ?>">
					<div class="saiap-step-indicator">
						<?php if ( $step2_complete ) : ?>
							<span class="dashicons dashicons-yes-alt"></span>
						<?php else : ?>
							<span class="saiap-step-number">2</span>
						<?php endif; ?>
					</div>
					<div class="saiap-step-content">
						<h4><?php esc_html_e( 'Generate Your First Post', 'clearpost-simple-ai-auto-post' ); ?></h4>
						<p><?php esc_html_e( 'Create your first AI-generated content using the Generate tab.', 'clearpost-simple-ai-auto-post' ); ?></p>
						<?php if ( ! $step2_complete && $step1_complete ) : ?>
							<a href="?page=saiap&tab=settings" class="saiap-step-link"><?php esc_html_e( 'Generate Content →', 'clearpost-simple-ai-auto-post' ); ?></a>
						<?php endif; ?>
					</div>
				</div>
				
				<div class="saiap-step <?php echo $step3_complete ? 'completed' : 'incomplete'; ?>">
					<div class="saiap-step-indicator">
						<?php if ( $step3_complete ) : ?>
							<span class="dashicons dashicons-yes-alt"></span>
						<?php else : ?>
							<span class="saiap-step-number">3</span>
						<?php endif; ?>
					</div>
					<div class="saiap-step-content">
						<h4><?php esc_html_e( 'Publish Your First Post', 'clearpost-simple-ai-auto-post' ); ?></h4>
						<p><?php esc_html_e( 'Review and publish your AI-generated content to complete the setup.', 'clearpost-simple-ai-auto-post' ); ?></p>
						<?php if ( ! $step3_complete && $step2_complete ) : ?>
							<a href="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>" class="saiap-step-link"><?php esc_html_e( 'View Posts →', 'clearpost-simple-ai-auto-post' ); ?></a>
						<?php endif; ?>
					</div>
				</div>
			</div>
			
			<div class="saiap-onboarding-help">
				<p><?php esc_html_e( 'Need help?', 'clearpost-simple-ai-auto-post' ); ?> <a href="https://clearpostplugin.com/getting-started-with-clearpost-wordpress-plugin/" class="saiap-help-link" target="_blank"><?php esc_html_e( 'View our getting started guide', 'clearpost-simple-ai-auto-post' ); ?></a></p>
				<p class="saiap-onboarding-upsell-footnote"><a href="https://clearpostplugin.com/" target="_blank" rel="noopener noreferrer" class="saiap-help-link button button-primary button-hero"><?php esc_html_e( 'Skip the setup and start generating traffic on autopilot', 'clearpost-simple-ai-auto-post' ); ?></a></p>
			</div>
		</div>
		
		<button type="button" class="notice-dismiss" onclick="saiapDismissOnboarding()">
			<span class="screen-reader-text"><?php esc_html_e( 'Dismiss this notice.', 'clearpost-simple-ai-auto-post' ); ?></span>
		</button>
	</div>
	<?php
}

/**
 * AJAX handler for dismissing onboarding
 */
function saiap_ajax_dismiss_onboarding() {
	// Verify nonce
	$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
	if ( ! wp_verify_nonce( $nonce, 'saiap_dismiss_onboarding' ) ) {
		wp_send_json_error( 'Security check failed' );
		return;
	}

	// Check user capabilities
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Insufficient permissions' );
		return;
	}

	// Dismiss onboarding
	update_option( 'saiap_onboarding_dismissed', true );

	wp_send_json_success();
}

/**
 * Enqueue onboarding assets
 */
function saiap_enqueue_onboarding_assets( $hook ) {
	// Only load on plugin settings page
	if ( $hook !== 'toplevel_page_saiap' ) {
		return;
	}

	// Do not load onboarding assets for premium users (license key present)
	$license_key = get_option( 'saiap_license_key', '' );
	if ( ! empty( $license_key ) ) {
		return;
	}

	// Don't load if dismissed or complete
	if ( saiap_onboarding_is_dismissed() || saiap_onboarding_is_complete() ) {
		return;
	}

	// Enqueue CSS
	wp_enqueue_style(
		'saiap-onboarding',
		plugin_dir_url( __DIR__ ) . 'assets/css/onboarding.css',
		array( 'saiap-design-system' ),
		SAIAP_VERSION
	);

	// Enqueue JS
	wp_enqueue_script(
		'saiap-onboarding',
		plugin_dir_url( __DIR__ ) . 'assets/js/onboarding.js',
		array( 'jquery' ),
		SAIAP_VERSION,
		true
	);

	// Localize script
	wp_localize_script(
		'saiap-onboarding',
		'saiapOnboarding',
		array(
			'ajaxurl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'saiap_dismiss_onboarding' ),
			'i18n'    => array(
				'dismissSuccess' => __( 'Onboarding dismissed successfully.', 'clearpost-simple-ai-auto-post' ),
				'dismissError'   => __( 'Failed to dismiss onboarding. Please try again.', 'clearpost-simple-ai-auto-post' ),
			),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'saiap_enqueue_onboarding_assets' );
