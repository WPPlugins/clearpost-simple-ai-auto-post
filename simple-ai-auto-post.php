<?php
/*
Plugin Name: ClearPost Simple AI Auto Post | Create Content with AI
Description: Your AI Agent for SEO, in WordPress. An AI content marketer that knows your site, then schedules and generates posts every day.
Plugin URI: https://clearpostplugin.com/
Version: 1.2.22
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Author: purposego
Text Domain: clearpost-simple-ai-auto-post
Domain Path: /languages
*/

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

// Define plugin version
define( 'SAIAP_VERSION', '1.2.22' );

// Optionally enable Demo Mode (for internal testing only)
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Variable is scoped to this file only
$saiap_demo_enabled = ( defined( 'SAIAP_DEMO_MODE' ) && SAIAP_DEMO_MODE );

if ( $saiap_demo_enabled ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Variable is scoped to this file only
	$saiap_demo_bootstrap = plugin_dir_path( __FILE__ ) . 'dev/demo-mode/bootstrap.php';
	if ( ! file_exists( $saiap_demo_bootstrap ) ) {
		add_action( 'admin_notices', function() use ( $saiap_demo_bootstrap ) {
			echo '<div class="notice notice-warning"><p><strong>Simple AI Auto Post:</strong> Demo Mode is enabled but demo files were not found at <code>' . esc_html( $saiap_demo_bootstrap ) . '</code>. Make sure you installed the plugin from the Git repo (release ZIPs exclude dev/).</p></div>';
		} );
	} else {
		// Optional: debug console log to confirm load path (kept silent in UI)
		add_action( 'admin_footer', function() use ( $saiap_demo_bootstrap ) {
			echo '<script>console.log("[SAIAP Demo] main plugin requiring bootstrap: ' . esc_js( $saiap_demo_bootstrap ) . '");</script>';
		} );
		require_once $saiap_demo_bootstrap;
	}
}

/**
 * Plugin activation
 */
function saiap_activate() {
	saiap_create_prompt_tables();

	// Set a flag to show the consent notice
	if ( ! get_option( 'saiap_tracking_notice_shown' ) ) {
		set_transient( 'saiap_show_tracking_notice', true, WEEK_IN_SECONDS ); // Show for 1 week
		update_option( 'saiap_tracking_notice_shown', true );
	}

	// Store activation data for later tracking (if user consents)
	if ( ! get_option( 'saiap_activation_data' ) ) {
		update_option(
			'saiap_activation_data',
			array(
				'version' => SAIAP_VERSION,
				'time'    => current_time( 'timestamp' ),
				'is_new'  => get_option( 'saiap_db_version' ) ? 'no' : 'yes',
			)
		);
	}

	// Schedule daily models registry refresh with a small random offset to avoid thundering herd
	if ( ! wp_next_scheduled( 'saiap_refresh_models_registry_event' ) ) {
		$offset = wp_rand( 0, HOUR_IN_SECONDS );
		wp_schedule_event( time() + $offset, 'daily', 'saiap_refresh_models_registry_event' );
	}
}
register_activation_hook( __FILE__, 'saiap_activate' );

/**
 * Plugin deactivation
 */
function saiap_deactivate() {
	// Clear the scheduled cron job
	wp_clear_scheduled_hook( 'saiap_generate_scheduled_post' );
	wp_clear_scheduled_hook( 'saiap_refresh_models_registry_event' );
}
register_deactivation_hook( __FILE__, 'saiap_deactivate' );


/**
 * Check for database updates when plugin loads
 */
function saiap_check_for_db_updates() {
	$current_db_version = get_option( 'saiap_db_version', '0' );

	if ( version_compare( $current_db_version, '1.0', '<' ) ) {
		saiap_create_prompt_tables();
		update_option( 'saiap_db_version', '1.0' );
	}
}
add_action( 'plugins_loaded', 'saiap_check_for_db_updates' );

// Make sure this file is being included by a parent file.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Helper function to safely get the server host
 *
 * @return string The server host
 */
function saiap_get_server_host() {
	if ( isset( $_SERVER['HTTP_HOST'] ) ) {
		return sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) );
	}
	return wp_parse_url( home_url(), PHP_URL_HOST );
}

// Include onboarding functionality
require_once plugin_dir_path( __FILE__ ) . 'includes/onboarding.php';

// Include post generation functionality
require_once plugin_dir_path( __FILE__ ) . 'includes/generate.php';

// Include AI requests functionality
require_once plugin_dir_path( __FILE__ ) . 'includes/ai-requests.php';

// Include prompt history functionality
require_once plugin_dir_path( __FILE__ ) . 'includes/prompt-history.php';

// Include AI settings functionality
require_once plugin_dir_path( __FILE__ ) . 'includes/ai-settings.php';

// Include licensing functionality to give access to features that require a remote server. License not required for use of the free plugin.
require_once plugin_dir_path( __FILE__ ) . 'includes/licensing.php';

// Include site context functionality
require_once plugin_dir_path( __FILE__ ) . 'includes/site-context.php';

// Include analytics functionality
require_once plugin_dir_path( __FILE__ ) . 'includes/analytics.php';

// Include editor chat functionality
require_once plugin_dir_path( __FILE__ ) . 'includes/editor-chat.php';

// Include post scheduler functionality
require_once plugin_dir_path( __FILE__ ) . 'includes/scheduler.php';

// Include automatedtaxonomy functionality
require_once plugin_dir_path( __FILE__ ) . 'includes/taxonomy.php';

// Include images functionality (image search/select)
require_once plugin_dir_path( __FILE__ ) . 'includes/images.php';

/**
 * Register settings
 */
function saiap_register_settings() {
	add_option( 'saiap_ai_prompt', 'Generate a new blog post about the benefits of using AI in daily life.' );
	add_option( 'saiap_post_type', 'post' );
	add_option( 'saiap_license_key', '' );
	add_option( 'saiap_enable_prompt_history', 'yes' );

	add_option( 'saiap_default_provider', 'openai' );

	// OpenAI settings
	add_option( 'saiap_openai_api_key', '' );
	add_option( 'saiap_openai_model', 'gpt-5.1' );

	// Anthropic settings
	add_option( 'saiap_anthropic_api_key', '' );
	add_option( 'saiap_anthropic_model', 'claude-sonnet-4-5' );

	// Gemini settings
	add_option( 'saiap_gemini_api_key', '' );
	add_option( 'saiap_gemini_model', 'gemini-3-pro-preview' );

	// Get the first ACF field as default
	$default_post_type = 'post';
	$custom_fields     = saiap_get_custom_fields_for_post_type( $default_post_type );

	// Polyfill for array_key_first for PHP < 7.3
	$default_link_field = '';
	if ( ! empty( $custom_fields ) ) {
		if ( function_exists( 'array_key_first' ) ) {
			$default_link_field = array_key_first( $custom_fields );
		} else {
			foreach ( $custom_fields as $key => $value ) {
				$default_link_field = $key;
				break;
			}
		}
	}

	add_option( 'saiap_link_field_name', $default_link_field );
	add_option( 'saiap_context_post_limit', '50' );
	add_option( 'saiap_context_post_age', '365' ); // days

	// Notifications defaults
	$admin_email_default = get_option( 'admin_email', '' );
	add_option( 'saiap_notify_on_schedule', 'no' );
	add_option( 'saiap_notify_recipients', $admin_email_default );

	register_setting(
		'saiap_options_group',
		'saiap_ai_prompt',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_textarea_field',
			'default'           => 'Generate a new blog post about the benefits of using AI in daily life.',
		)
	);
	register_setting(
		'saiap_options_group',
		'saiap_post_type',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => 'post',
		)
	);
	register_setting(
		'saiap_options_group',
		'saiap_link_field_name',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => '',
		)
	);
	// License key NOT required to use the free plugin
	register_setting(
		'saiap_options_group',
		'saiap_license_key',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => '',
		)
	);

	register_setting(
		'saiap_options_group',
		'saiap_enable_prompt_history',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => 'yes',
		)
	);
	register_setting(
		'saiap_options_group',
		'saiap_context_post_limit',
		array(
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
			'default'           => 5,
		)
	);
	register_setting(
		'saiap_options_group',
		'saiap_context_post_age',
		array(
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
			'default'           => 365,
		)
	);

	// Register notification settings
	register_setting(
		'saiap_options_group',
		'saiap_notify_on_schedule',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => 'no',
		)
	);
	register_setting(
		'saiap_options_group',
		'saiap_notify_recipients',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => $admin_email_default,
		)
	);
	// AI Provider settings
	register_setting(
		'saiap_options_group',
		'saiap_default_provider',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => 'openai',
		)
	);

	// Register OpenAI settings
	register_setting(
		'saiap_options_group',
		'saiap_openai_api_key',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => '',
		)
	);
	register_setting(
		'saiap_options_group',
		'saiap_openai_model',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => 'gpt-5.1',
		)
	);

	// Register Anthropic settings
	register_setting(
		'saiap_options_group',
		'saiap_anthropic_api_key',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => '',
		)
	);
	register_setting(
		'saiap_options_group',
		'saiap_anthropic_model',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => 'claude-sonnet-4-5',
		)
	);

	// Register Gemini settings
	register_setting(
		'saiap_options_group',
		'saiap_gemini_api_key',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => '',
		)
	);
	register_setting(
		'saiap_options_group',
		'saiap_gemini_model',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => 'gemini-3-pro-preview',
		)
	);

	// Add a nonce field for form submission
	add_settings_field(
		'saiap_form_nonce',
		'',
		'saiap_render_nonce_field',
		'saiap_options_group'
	);
}
add_action( 'admin_init', 'saiap_register_settings' );

/**
 * Render nonce field used in multiple forms
 */
function saiap_render_nonce_field() {
	wp_nonce_field( 'saiap_form_action', 'saiap_form_nonce' );
}

/**
 * Enqueue admin scripts and styles
 */
function saiap_enqueue_admin_scripts( $hook ) {
	// Plugin pages
	$plugin_pages = array( 'toplevel_page_saiap' );

	// Only load on plugin settings page
	if ( ! in_array( $hook, $plugin_pages, true ) ) {
		return;
	}

	// Enqueue design system CSS first to establish base styles
	wp_enqueue_style(
		'saiap-design-system',
		plugin_dir_url( __FILE__ ) . 'assets/css/design-system.css',
		array(),
		SAIAP_VERSION
	);

	// Enqueue admin CSS
	$admin_css_version = filemtime( plugin_dir_path( __FILE__ ) . 'assets/css/admin.css' );
	wp_enqueue_style( 'saiap-admin', plugin_dir_url( __FILE__ ) . 'assets/css/admin.css', array( 'saiap-design-system' ), $admin_css_version );

	// Enqueue admin JS
	$admin_js_version = filemtime( plugin_dir_path( __FILE__ ) . 'assets/js/admin.js' );
	wp_enqueue_script( 'saiap-admin', plugin_dir_url( __FILE__ ) . 'assets/js/admin.js', array( 'jquery' ), $admin_js_version, true );

	// Enqueue marked library for markdown parsing (bundled locally)
	wp_enqueue_script( 'marked', plugin_dir_url( __FILE__ ) . 'assets/js/vendor/marked.min.js', array(), '11.1.1', true );

	// Enqueue site context JS
	$site_context_js_version = file_exists( plugin_dir_path( __FILE__ ) . 'assets/js/site-context.js' ) ?
		filemtime( plugin_dir_path( __FILE__ ) . 'assets/js/site-context.js' ) : SAIAP_VERSION;
	wp_enqueue_script( 'saiap-site-context-js', plugin_dir_url( __FILE__ ) . 'assets/js/site-context.js', array( 'jquery', 'saiap-admin', 'marked' ), $site_context_js_version, true );

	// Enqueue prompt history assets
	$prompt_history_css_version = filemtime( plugin_dir_path( __FILE__ ) . 'assets/css/prompt-history.css' );
	$prompt_history_js_version  = filemtime( plugin_dir_path( __FILE__ ) . 'assets/js/prompt-history.js' );

	// Enqueue scheduler assets
	$scheduler_css_version = filemtime( plugin_dir_path( __FILE__ ) . 'assets/css/scheduler.css' );
	wp_enqueue_style( 'saiap-scheduler', plugin_dir_url( __FILE__ ) . 'assets/css/scheduler.css', array( 'saiap-design-system' ), $scheduler_css_version );
	$scheduler_js_version = filemtime( plugin_dir_path( __FILE__ ) . 'assets/js/scheduler.js' );
	wp_enqueue_script( 'saiap-scheduler-js', plugin_dir_url( __FILE__ ) . 'assets/js/scheduler.js', array( 'jquery' ), $scheduler_js_version, true );

	wp_enqueue_style( 'saiap-prompt-history', plugin_dir_url( __FILE__ ) . 'assets/css/prompt-history.css', array( 'saiap-design-system' ), $prompt_history_css_version );
	wp_enqueue_script( 'saiap-prompt-history-js', plugin_dir_url( __FILE__ ) . 'assets/js/prompt-history.js', array( 'jquery', 'saiap-admin', 'saiap-site-context-js' ), $prompt_history_js_version, true );

	// Enqueue form handler JS
	$form_handler_js_version = filemtime( plugin_dir_path( __FILE__ ) . 'assets/js/form-handler.js' );
	wp_enqueue_script( 'saiap-form-handler', plugin_dir_url( __FILE__ ) . 'assets/js/form-handler.js', array( 'jquery', 'saiap-admin' ), $form_handler_js_version, true );

	// Localize admin script
	wp_localize_script(
		'saiap-admin',
		'saiapAdmin',
		array(
			'ajaxurl'            => admin_url( 'admin-ajax.php' ),
	
			'restNonce'          => wp_create_nonce( 'wp_rest' ),
			'licenseKey'         => get_option( 'saiap_license_key', '' ),
			'promptHistoryNonce' => wp_create_nonce( 'saiap_get_all_prompts' ),
			'customFieldsNonce'  => wp_create_nonce( 'saiap_get_custom_fields' ),
			'contextNonce'       => wp_create_nonce( 'saiap_update_context' ),
			'licenseNonce'       => wp_create_nonce( 'saiap_validate_license' ),
			'formNonce'          => wp_create_nonce( 'saiap_form_action' ),
			'inlineImagesNonce'  => wp_create_nonce( 'saiap_inline_images_status' ),
			'schedulerNonce'     => wp_create_nonce( 'saiap_scheduler_nonce' ),
			'trackingNonce'      => wp_create_nonce( 'saiap_tracking_pref' ),
			'i18n'               => array(
				'licenseActivated'   => __( '✓ License activated successfully!', 'clearpost-simple-ai-auto-post' ),
				'licenseTimeout'     => __( 'License activation timed out. Please refresh the page or contact support.', 'clearpost-simple-ai-auto-post' ),
				'contextSuccess'     => __( 'Site context updated successfully!', 'clearpost-simple-ai-auto-post' ),
				'contextError'       => __( 'Failed to update site context. Please try again.', 'clearpost-simple-ai-auto-post' ),
				'contextUpdated'     => __( 'Site context fields updated successfully!', 'clearpost-simple-ai-auto-post' ),
				'contextUpdateError' => __( 'Failed to update site context fields. Please try again.', 'clearpost-simple-ai-auto-post' ),
				'validationError'    => __( 'Please fix the following errors:', 'clearpost-simple-ai-auto-post' ),
				'loadingContext'     => __( 'Loading site context data...', 'clearpost-simple-ai-auto-post' ),
				'saveChanges'        => __( 'Save Changes', 'clearpost-simple-ai-auto-post' ),
				'cancel'             => __( 'Cancel', 'clearpost-simple-ai-auto-post' ),
				'siteSummary'        => __( 'Site Summary', 'clearpost-simple-ai-auto-post' ),
				'keyTopics'          => __( 'Target Keywords', 'clearpost-simple-ai-auto-post' ),
				'writingStyleGuide'  => __( 'Writing Style Guide', 'clearpost-simple-ai-auto-post' ),
				'futureContentIdeas' => __( 'Future Content Ideas', 'clearpost-simple-ai-auto-post' ),
				'noTopicsFound'      => __( 'No keywords found.', 'clearpost-simple-ai-auto-post' ),
				'noIdeasFound'       => __( 'No future content ideas found.', 'clearpost-simple-ai-auto-post' ),
				'oneTopicPerLine'    => __( 'Enter one keyword per line.', 'clearpost-simple-ai-auto-post' ),
				'oneIdeaPerLine'     => __( 'Enter one idea per line.', 'clearpost-simple-ai-auto-post' ),
				'usePrompt'          => __( 'Use this prompt', 'clearpost-simple-ai-auto-post' ),
				'model'              => __( 'Model', 'clearpost-simple-ai-auto-post' ),
				'posts'              => __( 'Posts', 'clearpost-simple-ai-auto-post' ),
				'noPrompts'          => __( 'No prompts found.', 'clearpost-simple-ai-auto-post' ),
				'loadError'          => __( 'Error loading prompts.', 'clearpost-simple-ai-auto-post' ),
				'usageTracked'       => __( 'Prompt usage tracked', 'clearpost-simple-ai-auto-post' ),
				'usageTrackFailed'   => __( 'Failed to track prompt usage', 'clearpost-simple-ai-auto-post' ),
				'errorEmptyPrompt'   => __( 'Please enter a prompt.', 'clearpost-simple-ai-auto-post' ),
				'errorServer'        => __( 'Server error. Please try again.', 'clearpost-simple-ai-auto-post' ),
				'editPost'           => __( 'Edit Post', 'clearpost-simple-ai-auto-post' ),
				'inlineImagesQueued' => __( 'Inline images are being added in the background. They may take a few seconds to appear in the draft.', 'clearpost-simple-ai-auto-post' ),
				'inlineImagesComplete' => __( 'Inline images have been added to your draft.', 'clearpost-simple-ai-auto-post' ),
				'inlineImagesError'    => __( 'We could not add inline images automatically. Please open the draft to review.', 'clearpost-simple-ai-auto-post' ),
				// Scheduler strings
				'noPromptScheduled'    => __( 'No prompt scheduled.', 'clearpost-simple-ai-auto-post' ),
				'add'                  => __( 'Add', 'clearpost-simple-ai-auto-post' ),
				'edit'                 => __( 'Edit', 'clearpost-simple-ai-auto-post' ),
				'regenerate'           => __( 'Regenerate', 'clearpost-simple-ai-auto-post' ),
				'errorLoadingSchedule' => __( 'Error: Could not load schedule', 'clearpost-simple-ai-auto-post' ),
				'addPrompt'            => __( 'Add New Prompt', 'clearpost-simple-ai-auto-post' ),
				'editPrompt'           => __( 'Edit Prompt', 'clearpost-simple-ai-auto-post' ),
				'savePrompt'           => __( 'Save Prompt', 'clearpost-simple-ai-auto-post' ),
			),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'saiap_enqueue_admin_scripts' );

/**
 * Enqueue loader script and styles
 */
function saiap_enqueue_loader( $hook ) {
	// Only load on plugin settings page
	if ( $hook !== 'toplevel_page_saiap' ) {
		return;
	}

	// Enqueue loader CSS
	$loader_css_version = filemtime( plugin_dir_path( __FILE__ ) . 'assets/css/loader.css' );
	wp_enqueue_style( 'saiap-loader', plugin_dir_url( __FILE__ ) . 'assets/css/loader.css', array(), $loader_css_version );

	// Enqueue loader JS
	$loader_js_version = filemtime( plugin_dir_path( __FILE__ ) . 'assets/js/loader.js' );
	wp_enqueue_script( 'saiap-loader', plugin_dir_url( __FILE__ ) . 'assets/js/loader.js', array( 'jquery' ), $loader_js_version, true );
}
add_action( 'admin_enqueue_scripts', 'saiap_enqueue_loader' );

/**
 * Add to admin menu
 */
function saiap_register_options_page() {
	add_menu_page(
		'ClearPost Simple AI Auto Post',
		'AI Auto Post',
		'manage_options',
		'saiap',
		'saiap_options_page',
		'dashicons-edit',
		30 // position in the menu
	);
}
add_action( 'admin_menu', 'saiap_register_options_page' );

/**
 * Render the main plugin page
 */
function saiap_options_page() {
	// Check user capabilities
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'clearpost-simple-ai-auto-post' ) );
		return;
	}

	// Get the active tab
	$default_tab = 'settings';
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Tab navigation in admin doesn't require nonce
	$tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : $default_tab;

	// Get license information - not required for use of the free plugin, only used if the user wants to upgrade to access premium features that require a remote server
	$license_key = get_option( 'saiap_license_key', '' );

	// Get post types
	$post_types = get_post_types( array( 'public' => true ), 'objects' );

	// Get current post type
	$current_post_type = get_option( 'saiap_post_type', 'post' );

	// Get custom fields for the current post type
	$custom_fields = saiap_get_custom_fields_for_post_type( $current_post_type );

	// Get all AI models
	$models = saiap_get_ai_models();

	?>
	<div class="wrap saiap-admin-page">
		<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
		
		<nav class="nav-tab-wrapper">
			<a href="?page=saiap&tab=settings" class="nav-tab 
			<?php
			if ( $tab === 'settings' ) :
				?>
				nav-tab-active<?php endif; ?>">
				<?php esc_html_e( 'Generate', 'clearpost-simple-ai-auto-post' ); ?>
			</a>
			<a href="?page=saiap&tab=ai-settings" class="nav-tab 
			<?php
			if ( $tab === 'ai-settings' ) :
				?>
				nav-tab-active<?php endif; ?>">
				<?php esc_html_e( 'Settings', 'clearpost-simple-ai-auto-post' ); ?>
			</a>
			<a href="?page=saiap&tab=edit-with-ai" class="nav-tab 
			<?php
			if ( $tab === 'edit-with-ai' ) :
				?>
				nav-tab-active<?php endif; ?>">
				<?php esc_html_e( 'Edit with AI', 'clearpost-simple-ai-auto-post' ); ?>
			</a>
			<a href="?page=saiap&tab=scheduler" class="nav-tab 
			<?php
			if ( $tab === 'scheduler' ) :
				?>
				nav-tab-active<?php endif; ?>">
				<?php esc_html_e( 'Scheduler', 'clearpost-simple-ai-auto-post' ); ?>
			</a>
			<a href="?page=saiap&tab=site-context" class="nav-tab 
			<?php
			if ( $tab === 'site-context' ) :
				?>
				nav-tab-active<?php endif; ?>">
				<?php esc_html_e( 'Context', 'clearpost-simple-ai-auto-post' ); ?>
			</a>
			<a href="?page=saiap&tab=premium" class="nav-tab 
			<?php
			if ( $tab === 'premium' ) :
				?>
				nav-tab-active<?php endif; ?>">
				<?php esc_html_e( 'Premium', 'clearpost-simple-ai-auto-post' ); ?>
			</a>
		</nav>
		
		<div class="tab-content">
			<?php
			if ( $tab === 'settings' ) {
				saiap_render_generate_tab( $post_types, $models, $current_post_type, $custom_fields, $license_key );
			} elseif ( $tab === 'site-context' ) {
				saiap_render_site_context_tab();
			} elseif ( $tab === 'ai-settings' ) {
				saiap_render_ai_settings_tab( $models );
			} elseif ( $tab === 'scheduler' ) {
				saiap_render_scheduler_tab();
			} elseif ( $tab === 'edit-with-ai' ) {
				saiap_render_edit_with_ai_tab();
			} elseif ( $tab === 'premium' ) {
				saiap_render_premium_tab( $license_key );
			}
			?>
		</div>
	</div>
	<?php
}
