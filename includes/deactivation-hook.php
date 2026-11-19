<?php
/**
 * Plugin deactivation reporter.
 *
 * The Deactivate link on the Plugins screen opens a small form with one
 * checkbox, "Send this to ClearPost", unchecked. Only when she checks it does
 * the link carry `saiap_send_report=1`, and only then is one best-effort report
 * posted. Nothing is sent otherwise: not from bulk actions, WP-CLI or a fatal.
 *
 * The report is fire-and-forget: short timeout, non-blocking, swallow all
 * errors. Plugin deactivation must never be slowed or blocked by us.
 *
 * See workplans/active/RESEARCH-EarlyPluginDeactivation.md step #3.
 *
 * @package ClearPost
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Report deactivation to the backend, only with her check on the form.
 */
function saiap_report_deactivation_to_backend() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WordPress checked the deactivate link's nonce; this only says yes to a report.
	if ( ! isset( $_GET['saiap_send_report'] ) || '1' !== $_GET['saiap_send_report'] || ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	if ( ! defined( 'SAIAP_PREMIUM_API_URL' ) || ! SAIAP_PREMIUM_API_URL ) {
		return;
	}

	$domain = wp_parse_url( home_url(), PHP_URL_HOST );
	if ( empty( $domain ) ) {
		return;
	}

	$license_key = get_option( 'saiap_license_key', '' );

	// Active plugins (excluding ourselves). Helps test the H2 plugin-conflict
	// hypothesis: if we see the same sibling repeatedly in deactivation
	// reports, that's the lead.
	$active_plugins = array();
	if ( function_exists( 'get_option' ) ) {
		$raw = get_option( 'active_plugins', array() );
		if ( is_array( $raw ) ) {
			$self = plugin_basename( SAIAP_PLUGIN_FILE );
			foreach ( $raw as $slug ) {
				if ( is_string( $slug ) && $slug !== $self ) {
					$active_plugins[] = $slug;
				}
			}
		}
	}

	$body = array(
		'domain'               => $domain,
		'license_key'          => $license_key,
		'plugin_version'       => defined( 'SAIAP_VERSION' ) ? SAIAP_VERSION : null,
		'wp_version'           => function_exists( 'get_bloginfo' ) ? get_bloginfo( 'version' ) : null,
		'php_version'          => PHP_VERSION,
		'active_plugins'       => $active_plugins,
	);

	$url = trailingslashit( SAIAP_PREMIUM_API_URL ) . 'api/trial/plugin-deactivated';

	// Synchronous request with a short timeout. We use sync (not
	// `blocking => false`) because non-blocking on plugin deactivation can
	// silently drop the request as PHP tears the worker down. 3 seconds is
	// the same budget the dashboard uses for other backend pings.
	wp_remote_post(
		$url,
		array(
			'timeout'  => 3,
			'blocking' => true,
			'headers'  => array( 'Content-Type' => 'application/json' ),
			'body'     => wp_json_encode( $body ),
		)
	);

	// Intentionally do nothing with the response. Errors are swallowed; this
	// is best-effort instrumentation, not a contract.
}

/**
 * The form, on the Plugins screen only.
 *
 * @param string $hook Admin page.
 */
function saiap_deactivation_form_assets( $hook ) {
	if ( 'plugins.php' !== $hook ) {
		return;
	}
	wp_enqueue_script( 'saiap-deactivate-form', plugins_url( 'assets/js/deactivate-form.js', SAIAP_PLUGIN_FILE ), array(), SAIAP_VERSION, true );
	wp_localize_script(
		'saiap-deactivate-form',
		'saiapDeactivateForm',
		array(
			'plugin'     => plugin_basename( SAIAP_PLUGIN_FILE ),
			'title'      => __( 'Deactivate ClearPost', 'clearpost-simple-ai-auto-post' ),
			'what'       => __( 'A short report helps us find plugin conflicts: your site\'s domain, its license key if it has one, the plugin, WordPress and PHP versions, and the list of other active plugins.', 'clearpost-simple-ai-auto-post' ),
			'send'       => __( 'Send this to ClearPost', 'clearpost-simple-ai-auto-post' ),
			'deactivate' => __( 'Deactivate', 'clearpost-simple-ai-auto-post' ),
			'cancel'     => __( 'Cancel', 'clearpost-simple-ai-auto-post' ),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'saiap_deactivation_form_assets' );

/**
 * Register the deactivation hook. It fires on a deactivation from wp-admin → Plugins, and the report goes only if she
 * checked the box, so a missing report says nothing: most often she left it unchecked. WP's fatal-error auto-deactivate
 * doesn't fire it at all.
 */
register_deactivation_hook( SAIAP_PLUGIN_FILE, 'saiap_report_deactivation_to_backend' );
