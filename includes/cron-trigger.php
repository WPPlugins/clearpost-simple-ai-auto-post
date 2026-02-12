<?php
/**
 * Remote cron trigger REST endpoint
 *
 * Allows the premium backend to trigger WordPress cron on sites with DISABLE_WP_CRON.
 * Authenticated via X-License-Key header matching the stored license key.
 *
 * @package Simple_Ai_Auto_Post
 * @since 1.0.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register REST API route for remote cron triggering.
 */
function saiap_register_cron_trigger_route() {
	register_rest_route(
		'simple-ai-auto-post/v1',
		'/trigger-cron',
		array(
			'methods'             => 'POST',
			'callback'            => 'saiap_handle_trigger_cron',
			'permission_callback' => 'saiap_verify_cron_trigger_permission',
		)
	);
}
add_action( 'rest_api_init', 'saiap_register_cron_trigger_route' );

/**
 * Verify that the request has a valid license key.
 *
 * @param WP_REST_Request $request The REST request.
 * @return bool|WP_Error True if valid, WP_Error otherwise.
 */
function saiap_verify_cron_trigger_permission( $request ) {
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
 * Handle the cron trigger request.
 *
 * Runs WordPress cron directly and returns information about what was processed.
 *
 * @param WP_REST_Request $request The REST request.
 * @return WP_REST_Response The response.
 */
function saiap_handle_trigger_cron( $request ) {
	// Get scheduled events before running cron.
	$crons_before = _get_cron_array();
	$due_before   = 0;
	$now          = time();

	if ( is_array( $crons_before ) ) {
		foreach ( $crons_before as $timestamp => $hooks ) {
			if ( $timestamp <= $now ) {
				$due_before += count( $hooks );
			}
		}
	}

	// Run cron - this executes due events directly.
	$result = wp_cron();

	// Get scheduled events after running cron.
	$crons_after = _get_cron_array();
	$due_after   = 0;

	if ( is_array( $crons_after ) ) {
		foreach ( $crons_after as $timestamp => $hooks ) {
			if ( $timestamp <= $now ) {
				$due_after += count( $hooks );
			}
		}
	}

	$events_processed = max( 0, $due_before - $due_after );

	return rest_ensure_response(
		array(
			'success'          => true,
			'events_due'       => $due_before,
			'events_processed' => $events_processed,
			'events_remaining' => $due_after,
			'timestamp'        => $now,
		)
	);
}
