<?php
/**
 * Trial State Detection and Management
 *
 * This file contains all functions related to trial state management.
 * The architecture follows a client-optimistic, server-authoritative pattern:
 * - Local state (wp_options) is used for fast UI rendering
 * - Server validates on actual feature use
 * - Server responses sync back to local state
 *
 * @package Simple_AI_Auto_Post
 * @since 2.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Get the current trial status from local state.
 *
 * @return string One of: 'none', 'active', 'expired'
 */
function saiap_get_trial_status() {
	return get_option( 'saiap_trial_status', 'none' );
}

/**
 * Check if the trial is currently active (within the 7-day window).
 *
 * Note: This reads local state only. Call saiap_maybe_expire_trial() once
 * per request before using this function to ensure status is current.
 *
 * @return bool True if trial is active and within the 7-day window.
 */
function saiap_is_trial_active() {
	$trial_status = get_option( 'saiap_trial_status', 'none' );
	if ( 'active' !== $trial_status ) {
		return false;
	}

	// Use server-provided expires_at if available.
	$trial_expires = get_option( 'saiap_trial_expires_at', '' );
	if ( ! empty( $trial_expires ) ) {
		return time() < strtotime( $trial_expires );
	}

	// Fallback: the end of day 7 in the site's time zone (backwards compatibility).
	$trial_started = get_option( 'saiap_trial_started_at', 0 );
	if ( empty( $trial_started ) ) {
		return false;
	}

	return time() < saiap_trial_fallback_end( $trial_started );
}

/**
 * When a trial with no server expires_at ends: 23:59:59 on day 7 in the
 * site's time zone, day 1 being the day it started. The backend computes
 * expires_at the same way.
 *
 * @param string $trial_started The trial's started_at.
 * @return int Unix timestamp.
 */
function saiap_trial_fallback_end( $trial_started ) {
	return ( new DateTimeImmutable( '@' . strtotime( $trial_started ) ) )
		->setTimezone( wp_timezone() )
		->modify( '+6 days' )
		->setTime( 23, 59, 59 )
		->getTimestamp();
}

/**
 * Whether ClearPost has yet to deliver a single post to this site.
 *
 * The very first post is always saved as a draft, even for Auto-publish
 * users. The publishing choice is made in the wizard before the customer has
 * seen a line of our output, so honouring it literally would put unreviewed
 * AI content live sight unseen. Publishing a good draft is one click;
 * un-publishing after Google has crawled it is not. Every post after the
 * first honours the setting as chosen.
 *
 * Reads post meta rather than an option, so the answer stays right if
 * options are reset or the plugin is reinstalled over existing posts.
 *
 * Checks BOTH delivery markers, and must keep doing so. The push paths write
 * `_saiap_generated`, the pull fallback writes only
 * `_clearpost_calendar_item_id`. Checking one would leave a site whose posts
 * all arrive by pull "still on its first post" for ever, drafting every one:
 * the silent-drafting defect fixed on 2026-08-24.
 *
 * @return bool True when no ClearPost-delivered post exists yet.
 */
function saiap_is_first_generated_post() {
	$query = new WP_Query(
		array(
			'post_type'        => 'any',
			'post_status'      => 'any',
			'posts_per_page'   => 1,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'       => array(
				'relation' => 'OR',
				array(
					'key'     => '_saiap_generated',
					'compare' => 'EXISTS',
				),
				array(
					'key'     => '_clearpost_calendar_item_id',
					'compare' => 'EXISTS',
				),
			),
		)
	);

	return empty( $query->posts );
}

/**
 * Get the number of days remaining in the trial.
 *
 * Uses server-provided expires_at if available, otherwise falls back
 * to the end of day 7 in the site's time zone for backwards compatibility.
 *
 * @return int Days remaining. Returns 0 if no active trial.
 */
function saiap_get_trial_days_remaining() {
	// Use server-provided expires_at if available.
	$trial_expires = get_option( 'saiap_trial_expires_at', '' );
	if ( ! empty( $trial_expires ) ) {
		$remaining = strtotime( $trial_expires ) - time();
		return (int) max( 0, ceil( $remaining / DAY_IN_SECONDS ) );
	}

	// Fallback: the end of day 7 in the site's time zone (backwards compatibility).
	$trial_started = get_option( 'saiap_trial_started_at', '' );
	if ( empty( $trial_started ) ) {
		return 0;
	}

	$remaining = saiap_trial_fallback_end( $trial_started ) - time();
	return (int) max( 0, ceil( $remaining / DAY_IN_SECONDS ) );
}

/**
 * Get the total number of days in the trial period.
 *
 * Calculates from started_at to expires_at. Returns 7 if dates not available.
 *
 * ROUND, NOT CEIL. The two timestamps are written by two different clocks: the
 * backend computes expires_at in Node before the insert, and started_at is the
 * database's own now(). A seven day trial therefore arrives as seven days plus
 * or minus a few seconds, and ceil() turned any positive drift into an eighth
 * day. That is what produced "Trial: Day 2 of 8" on a trial five minutes old.
 * round() absorbs drift up to twelve hours in either direction and still
 * reports a genuinely longer trial (an extension) at its real length.
 *
 * A trial that ends at 23:59:59 in the site's time zone (the end of day 7)
 * counts the calendar days it spans instead: started at 3 PM, its window is
 * six and a half days, which round() would call six.
 *
 * @return int Total trial days.
 */
function saiap_get_trial_total_days() {
	$trial_started = get_option( 'saiap_trial_started_at', '' );
	$trial_expires = get_option( 'saiap_trial_expires_at', '' );

	if ( ! empty( $trial_started ) && ! empty( $trial_expires ) ) {
		$end = ( new DateTimeImmutable( '@' . strtotime( $trial_expires ) ) )->setTimezone( wp_timezone() );
		if ( '23:59:59' === $end->format( 'H:i:s' ) ) {
			$first = ( new DateTimeImmutable( '@' . strtotime( $trial_started ) ) )->setTimezone( wp_timezone() );
			return (int) max( 1, $first->setTime( 0, 0 )->diff( $end->setTime( 0, 0 ) )->days + 1 );
		}

		$total = strtotime( $trial_expires ) - strtotime( $trial_started );
		return (int) max( 1, round( $total / DAY_IN_SECONDS ) );
	}

	// Default to 7 days if we can't calculate.
	return 7;
}

/**
 * Which day of the trial the customer is on, counting from 1.
 *
 * The first day is day 1, and the last day is the total, never one past it.
 * Three surfaces print this number (the badge on every tab, the global banner,
 * and the Premium tab) and each used to derive it inline, so an off-by-one had
 * to be fixed in three places.
 *
 * @return int Current day, between 1 and the trial total.
 */
function saiap_get_trial_current_day() {
	$total     = saiap_get_trial_total_days();
	$remaining = saiap_get_trial_days_remaining();

	return (int) min( $total, max( 1, $total - $remaining + 1 ) );
}

/**
 * True during an active trial, and for a paid licence while its trial's seven days are still running (she paid
 * before the trial ended: the head still names the trial's day, mock 5.4).
 *
 * @return bool
 */
function saiap_trial_window_open() {
	$scenario = saiap_get_user_scenario();
	if ( 'active_trial' === $scenario ) {
		return true;
	}
	$expires = saiap_get_trial_expires_at();
	return 'paid' === $scenario && $expires && strtotime( $expires ) > time();
}

/**
 * "$99", "$99.50", or "99.00 EUR": a Stripe amount, as the backend writes it (subscribed.ts money).
 *
 * @param int    $cents    Amount in the currency's minor unit.
 * @param string $currency Stripe currency code.
 * @return string
 */
function saiap_format_money( $cents, $currency ) {
	$cents = (int) $cents;
	$fixed = number_format( $cents / 100, 2, '.', '' );
	if ( 'usd' === strtolower( (string) $currency ) ) {
		return '$' . ( 0 === $cents % 100 ? (string) intdiv( $cents, 100 ) : $fixed );
	}
	return $fixed . ' ' . strtoupper( (string) $currency );
}

/**
 * The monthly price of the plan a trial would buy ("$99"). After a trial starts, the real price as Stripe has it, kept
 * from /api/trial/validate (`plan_price`). Before a trial, the built-in default of $99: the free plugin asks the
 * ClearPost backend for nothing, the price included (Christian, 2026-11-19: "Just don't fetch the plan price either
 * from the free plugin.").
 *
 * @return string
 */
function saiap_plan_price_label() {
	$p = get_option( 'saiap_plan_price', null );
	if ( is_array( $p ) && isset( $p['amount_cents'], $p['currency'] ) && is_numeric( $p['amount_cents'] ) ) {
		return saiap_format_money( (int) $p['amount_cents'], (string) $p['currency'] );
	}
	return saiap_format_money( 9900, 'usd' );
}

/**
 * Keep the plan price from a backend response that carries `plan_price` (an object, or null when Stripe could not be
 * read, which leaves the last known price in place).
 *
 * @param mixed $body Decoded response body.
 */
function saiap_store_plan_price( $body ) {
	if ( ! is_array( $body ) || ! isset( $body['plan_price'] ) || ! is_array( $body['plan_price'] ) ) {
		return;
	}
	$p = $body['plan_price'];
	if ( isset( $p['amount_cents'], $p['currency'] ) && is_numeric( $p['amount_cents'] ) && preg_match( '/^[a-z]{3}$/i', (string) $p['currency'] ) ) {
		update_option(
			'saiap_plan_price',
			array(
				'amount_cents' => (int) $p['amount_cents'],
				'currency'     => strtolower( (string) $p['currency'] ),
			),
			false
		);
	}
}

/**
 * A paying site's own price, from its subscription ("$199 a month"), or '' when Stripe gave none.
 *
 * @return string
 */
function saiap_paid_price_label() {
	$sub = get_option( 'saiap_subscription', null );
	if ( ! is_array( $sub ) || ! isset( $sub['amount'], $sub['currency'] ) || ! is_numeric( $sub['amount'] ) ) {
		return '';
	}
	$price = saiap_format_money( (int) $sub['amount'], (string) $sub['currency'] );
	$interval = $sub['interval'] ?? 'month';
	if ( 'year' === $interval ) {
		/* translators: %s: a price, such as $990. */
		return sprintf( __( '%s a year', 'clearpost-simple-ai-auto-post' ), $price );
	}
	if ( 'month' === $interval ) {
		/* translators: %s: a price, such as $199. */
		return sprintf( __( '%s a month', 'clearpost-simple-ai-auto-post' ), $price );
	}
	return '';
}

/**
 * Get the trial expiration date.
 *
 * @return string|null ISO 8601 formatted expiration date, or null if no trial.
 */
function saiap_get_trial_expires_at() {
	// Use server-provided expires_at if available.
	$trial_expires = get_option( 'saiap_trial_expires_at', '' );
	if ( ! empty( $trial_expires ) ) {
		return $trial_expires;
	}

	// Fallback: the end of day 7 in the site's time zone (backwards compatibility).
	$trial_started = get_option( 'saiap_trial_started_at', '' );
	if ( empty( $trial_started ) ) {
		return null;
	}

	return gmdate( 'c', saiap_trial_fallback_end( $trial_started ) );
}

/**
 * Check if the user is eligible to start a trial.
 *
 * A user can start a trial if:
 * - Their ended trial's comeback is open (saiap_comeback_offer_open), whatever the key, or
 * - They don't have a license key (not paid), and
 * - They haven't already started or completed a trial
 *
 * @return bool True if eligible to start trial.
 */
function saiap_can_start_trial() {
	// An ended trial whose comeback is open: Start goes by domain, so its old key does not matter.
	if ( saiap_comeback_offer_open() ) {
		return true;
	}

	// Already has a license key - no need for trial.
	$license_key = get_option( 'saiap_license_key', '' );
	if ( ! empty( $license_key ) ) {
		return false;
	}

	// Check if trial has ever been started.
	$trial_status = get_option( 'saiap_trial_status', 'none' );
	return 'none' === $trial_status;
}

/**
 * Whether this ended trial may take its fresh 7-day trial from here (Christian 2026-11-25: "Do this"). A site that
 * updated ClearPost in place keeps its ended trial's key, so it only ever saw Subscribe. ClearPost's validate answer
 * says when the comeback is open (`comeback_offer.ends_at`, stored by saiap_validate_premium_access). Start still decides.
 *
 * @return bool
 */
function saiap_comeback_offer_open() {
	return 'expired' === get_option( 'saiap_trial_status', 'none' ) && (int) get_option( 'saiap_comeback_offer_until', 0 ) > time();
}

/**
 * The last day the comeback trial can be started, such as "December 31". ClearPost's `ends_at` is the moment the
 * offer stops (noon UTC on January 1), so the last full day is the UTC day before it.
 *
 * @return string
 */
function saiap_comeback_last_day() {
	return wp_date( 'F j', (int) get_option( 'saiap_comeback_offer_until', 0 ) - DAY_IN_SECONDS, new DateTimeZone( 'UTC' ) );
}

/**
 * Forget what the ended trial left on this install, just before a comeback trial's state is stored. Nothing of the new
 * trial exists yet, so all of it goes. Kept, the old setup marks stop the new setup from starting
 * (saiap_start_agent_setup), Home replays the old chat, and the first post's guard hands back the old post. Two callers:
 * Start's success (saiap_start_trial; saiap_ajax_start_trial then stores the new prefill), and the first sync that finds
 * the comeback trial already running (saiap_validate_premium_access: a 409, or Start's answer lost). That path has no
 * prefill, so setup starts without one.
 */
function saiap_forget_earlier_trial_setup() {
	$options = array(
		'saiap_setup_triggered_at',
		'saiap_setup_completed_at',
		'saiap_setup_refused_at',
		'saiap_setup_refusal_reason',
		'saiap_first_post_created',
		'saiap_first_post_confirmed',
		'saiap_onboarding_wizard_data',
		'saiap_wizard_prefill_data',
		'saiap_agent_saved_copy',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}
	delete_transient( 'saiap_premium_plan_lead' );
}

/**
 * Check if trial needs to be marked as expired and update if so.
 *
 * This is the ONLY function that modifies trial state based on time.
 * It performs "self-healing" by checking the time and updating status.
 *
 * Should be called once per request (e.g., on admin_init) before reading scenario.
 *
 * @return bool True if trial was expired during this call, false otherwise.
 */
function saiap_maybe_expire_trial() {
	$trial_status = get_option( 'saiap_trial_status', 'none' );

	if ( 'active' === $trial_status && ! saiap_is_trial_active() ) {
		// Trial period has passed - update status.
		update_option( 'saiap_trial_status', 'expired' );
		return true;
	}

	return false;
}

/**
 * Sync trial state from server if needed (throttled).
 *
 * Called on Dashboard tab load to keep trial expiration date fresh.
 * Syncs for active trial users and expired trial users with a license key
 * (who may have upgraded). Throttled to once per hour.
 *
 * Use ?refresh_trial=1 query param to force a sync (bypasses throttle).
 */
function saiap_maybe_sync_trial_state() {
	$trial_status = get_option( 'saiap_trial_status', 'none' );
	$license_key  = get_option( 'saiap_license_key', '' );

	// Sync for active trial users OR expired trial users with a license key
	// (they may have upgraded and need to sync their paid status).
	// A paid licence syncs too (hourly), for the plan pill's next charge and a failed payment.
	$should_sync = 'active' === $trial_status
		|| ( 'expired' === $trial_status && ! empty( $license_key ) )
		|| ( 'none' === $trial_status && ! empty( $license_key ) );

	if ( ! $should_sync ) {
		return;
	}

	// Check for force refresh parameter.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$force_refresh = isset( $_GET['refresh_trial'] ) && '1' === $_GET['refresh_trial'];

	// Checkout was opened: she may have just paid. Sync immediately.
	$is_possible_conversion = (bool) get_transient( 'saiap_checkout_opened' );

	// J24. An expired trial that holds a key may also have paid, but it used to
	// run the 30-second validate on EVERY ClearPost page load, so a slow backend
	// stalled every page for the people we most want to convert. Now it runs in
	// WP-Cron, at most once every 5 minutes, and no page waits on it. Checkout's
	// return still syncs before the page draws (saiap_checkout_on_return).
	if ( ! $force_refresh && ! $is_possible_conversion && 'expired' === $trial_status && ! empty( $license_key ) ) {
		saiap_maybe_schedule_conversion_sync();
		return;
	}

	// Throttle to once per hour (unless forced or possible conversion).
	if ( ! $force_refresh && ! $is_possible_conversion ) {
		$last_sync = get_transient( 'saiap_trial_last_sync' );
		if ( $last_sync ) {
			return;
		}
	}

	// Mark sync time (1 hour TTL).
	set_transient( 'saiap_trial_last_sync', time(), HOUR_IN_SECONDS );

	// Fire-and-forget validation to sync trial state.
	saiap_validate_premium_access();
}

/**
 * Hand an expired trial that holds a key to the WP-Cron sync (J24), at most once every 5 minutes. No page waits on it.
 *
 * Z5. Also runs on admin_init, so a customer who paid after the trial ended stops seeing the expired banner, the
 * Dashboard widget and the editor's expired state on every admin page, not only after she next opens ClearPost.
 */
function saiap_maybe_schedule_conversion_sync() {
	if ( 'expired' !== get_option( 'saiap_trial_status', 'none' ) || '' === (string) get_option( 'saiap_license_key', '' ) ) {
		return;
	}
	if ( get_transient( 'saiap_conversion_sync_tried' ) ) {
		return;
	}
	set_transient( 'saiap_conversion_sync_tried', 1, 5 * MINUTE_IN_SECONDS );
	wp_schedule_single_event( time(), 'saiap_conversion_sync' );
}
add_action( 'admin_init', 'saiap_maybe_schedule_conversion_sync', 20 );

/** WP-Cron half of the expired-trial sync (J24). Takes no arguments, so it does not hand the hook's '' to validate. */
function saiap_conversion_sync() {
	saiap_validate_premium_access();
}
add_action( 'saiap_conversion_sync', 'saiap_conversion_sync' );

/**
 * Back from Stripe Checkout (`status=success` on a ClearPost page; checkout sends her to Home, mock 5.4): read her
 * license status afresh before the page draws, so the header pill and the chat show she paid without waiting for the
 * hourly sync. Checkout reuses her trial key, so the key she has is the one that syncs.
 */
function saiap_checkout_on_return() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: it only refreshes her status from our server.
	if ( ! isset( $_GET['page'], $_GET['status'] ) || 'saiap' !== $_GET['page'] || 'success' !== $_GET['status'] ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	// Counts as this hour's sync, so the page's own throttled sync does not call again.
	set_transient( 'saiap_trial_last_sync', time(), HOUR_IN_SECONDS );
	saiap_validate_premium_access();
}
add_action( 'admin_init', 'saiap_checkout_on_return' );

/** The confirmation over Home after checkout: paid already, or Stripe still confirming. Once, on that page. */
function saiap_checkout_return_notice() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
	if ( ! isset( $_GET['page'], $_GET['status'] ) || 'saiap' !== $_GET['page'] || 'success' !== $_GET['status'] ) {
		return;
	}
	$paid = 'paid' === saiap_get_user_scenario();
	?>
	<div class="notice notice-success is-dismissible" data-cp="notice.checkout">
		<p>
			<?php
			echo esc_html(
				$paid
					? __( "You're subscribed. Thank you. ClearPost picks up from here, and the chat below says what comes next and when.", 'clearpost-simple-ai-auto-post' )
					: __( 'Thank you. Stripe is confirming your payment, which usually takes under a minute. Reload this page and the chat below picks up from there.', 'clearpost-simple-ai-auto-post' )
			);
			?>
		</p>
	</div>
	<?php
}
add_action( 'admin_notices', 'saiap_checkout_return_notice' );

/**
 * Determine the current user scenario based on LOCAL STATE ONLY.
 *
 * IMPORTANT: This is a PURE GETTER - it makes no database writes and no API calls.
 * Call saiap_maybe_expire_trial() once per request before using this function
 * to ensure trial status is current.
 *
 * Scenarios:
 * - 'paid': User has a license key (optimistic assumption it's valid)
 * - 'active_trial': User has an active trial within 7-day window
 * - 'expired_trial': User had a trial that has expired
 * - 'no_trial_has_keys': No trial, but user has set up their own API keys
 * - 'no_trial_no_keys': No trial, no API keys (new user or never configured)
 *
 * @return string One of: 'paid', 'active_trial', 'expired_trial', 'no_trial_has_keys', 'no_trial_no_keys'
 */
function saiap_get_user_scenario() {
	$trial_status = get_option( 'saiap_trial_status', 'none' );
	$license_key  = get_option( 'saiap_license_key', '' );

	// Check trial status FIRST - trial users have license keys for API auth.
	if ( 'active' === $trial_status ) {
		return 'active_trial';
	}

	if ( 'expired' === $trial_status ) {
		return 'expired_trial';
	}

	// No active/expired trial - license key means paid.
	if ( ! empty( $license_key ) ) {
		return 'paid';
	}

	// No trial, no license - check for BYOK API keys.
	$has_api_keys = ! empty( get_option( 'saiap_openai_api_key', '' ) )
				|| ! empty( get_option( 'saiap_anthropic_api_key', '' ) )
				|| ! empty( get_option( 'saiap_gemini_api_key', '' ) );

	return $has_api_keys ? 'no_trial_has_keys' : 'no_trial_no_keys';
}

/**
 * Check if the user has premium access (either paid license or active trial).
 *
 * This is a convenience function for feature gating.
 *
 * @return bool True if user has premium access.
 */
function saiap_has_premium_access() {
	$scenario = saiap_get_user_scenario();
	return in_array( $scenario, array( 'paid', 'active_trial' ), true );
}

/**
 * The free path: no license key stored and no active trial, so posts are written with the site's own AI key.
 * Nothing on this path calls the ClearPost backend (Christian, 2026-11-19: "free path generation should not call our
 * backend at all"). Same test generation uses to choose its own-key branch (saiap_generate_post_content()).
 *
 * @return bool
 */
function saiap_is_free_path() {
	return '' === (string) get_option( 'saiap_license_key', '' ) && ! ( function_exists( 'saiap_has_active_trial' ) && saiap_has_active_trial() );
}

/**
 * Handle premium API responses and sync local state with server truth.
 *
 * Call this after every premium API call (generate, context update, etc.)
 * to ensure local state stays in sync with server state.
 *
 * @param array|WP_Error $response The response from a premium API call.
 * @return array|WP_Error The original response (unchanged).
 */
function saiap_handle_premium_response( $response ) {
	// Don't process WP_Error.
	if ( is_wp_error( $response ) ) {
		return $response;
	}

	// Handle error responses.
	if ( isset( $response['error_code'] ) ) {
		switch ( $response['error_code'] ) {
			case 'trial_expired':
				update_option( 'saiap_trial_status', 'expired' );
				break;

			case 'license_invalid':
				update_option( 'saiap_license_invalid', true );
				break;

			case 'trial_not_found':
			case 'no_access':
				// Server doesn't recognize this trial - reset local state.
				update_option( 'saiap_trial_status', 'none' );
				delete_option( 'saiap_trial_started_at' );
				break;
		}
	}

	// On success responses, sync trial status and clear error flags.
	if ( isset( $response['isValid'] ) && $response['isValid'] ) {
		delete_option( 'saiap_license_invalid' );

		// If accessType is 'license', user has paid - clear trial status.
		if ( isset( $response['accessType'] ) && 'license' === $response['accessType'] ) {
			$current_trial_status = get_option( 'saiap_trial_status', 'none' );
			if ( 'none' !== $current_trial_status ) {
				update_option( 'saiap_trial_status', 'none' );
			}
			delete_transient( 'saiap_checkout_opened' );
			// The plan pill's words (round 3a `subscription`): absent for an unrecognised licence.
			if ( isset( $response['subscription'] ) && is_array( $response['subscription'] ) ) {
				update_option( 'saiap_subscription', $response['subscription'], false );
			} else {
				delete_option( 'saiap_subscription' );
			}
		}

		// Sync trial generation cap from server response.
		if ( isset( $response['post_cap'] ) ) {
			update_option( 'saiap_trial_post_cap', absint( $response['post_cap'] ) );
			update_option( 'saiap_trial_posts_generated', absint( $response['posts_generated'] ) );
			update_option( 'saiap_trial_posts_remaining', absint( $response['posts_remaining'] ) );
		}

		// Sync trial data from server response.
		if ( isset( $response['trial'] ) ) {
			$trial = $response['trial'];

			// Sync status.
			if ( isset( $trial['status'] ) ) {
				$server_status = $trial['status'];
				if ( 'active' === $server_status ) {
					update_option( 'saiap_trial_status', 'active' );
				} elseif ( 'expired' === $server_status ) {
					update_option( 'saiap_trial_status', 'expired' );
				} elseif ( 'converted' === $server_status ) {
					// Converted trial = paid user, clear trial status.
					update_option( 'saiap_trial_status', 'none' );
				}
			}

			// Sync expires_at (server is source of truth for trial end date).
			if ( isset( $trial['expires_at'] ) ) {
				update_option( 'saiap_trial_expires_at', $trial['expires_at'] );
			}
		}
	}

	return $response;
}

/**
 * Collect WordPress site content for wizard prefill.
 *
 * Gathers site name, tagline, recent posts, categories, and pages
 * to send to the backend for LLM-based prefill of wizard fields.
 *
 * @return array Site content for backend analysis.
 */
function saiap_collect_site_content_for_prefill() {
	$content = array(
		'site_name'        => get_bloginfo( 'name' ),
		'tagline'          => get_bloginfo( 'description' ),
		'description'      => get_bloginfo( 'description' ),
		'homepage_content' => '',
		'recent_posts'     => array(),
		'categories'       => array(),
		'pages'            => array(),
		// N31: the site's language, so the backend prefill (sitePrefillService site_locale) need not guess it from
		// the text. The admin's own locale only when it differs, the same field setup reads (admin_locale).
		'site_locale'      => get_locale(),
	);
	if ( get_user_locale() !== $content['site_locale'] ) {
		$content['admin_locale'] = get_user_locale();
	}

	// Get homepage content if a static front page is set.
	$front_page_id = get_option( 'page_on_front' );
	if ( $front_page_id ) {
		$front_page = get_post( $front_page_id );
		if ( $front_page && 'publish' === $front_page->post_status ) {
			$content['homepage_content'] = wp_strip_all_tags( $front_page->post_content );
		}
	}

	// Get recent posts (up to 10).
	$recent_posts = get_posts(
		array(
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'numberposts'    => 10,
			'orderby'        => 'date',
			'order'          => 'DESC',
		)
	);

	foreach ( $recent_posts as $post ) {
		// Skip default "Hello world!" post.
		if ( 'Hello world!' === $post->post_title ) {
			continue;
		}
		$content['recent_posts'][] = array(
			'title'   => $post->post_title,
			'content' => wp_strip_all_tags( $post->post_content ),
		);
	}

	// Get categories.
	$categories = get_categories(
		array(
			'hide_empty' => false,
			'exclude'    => array( 1 ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Exclude "Uncategorized": a get_categories() term id, not a post query.
		)
	);

	foreach ( $categories as $category ) {
		$content['categories'][] = $category->name;
	}

	// Get pages (up to 5, excluding homepage if already fetched).
	$exclude_ids = $front_page_id ? array( $front_page_id ) : array();
	$pages       = get_posts(
		array(
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'numberposts'    => 5,
			'orderby'        => 'menu_order',
			'order'          => 'ASC',
			'exclude'        => $exclude_ids, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- at most one id (the front page, already read) in a query of five pages.
		)
	);

	foreach ( $pages as $page ) {
		// Skip default "Sample Page".
		if ( 'Sample Page' === $page->post_title ) {
			continue;
		}
		$content['pages'][] = array(
			'title'   => $page->post_title,
			'content' => wp_strip_all_tags( $page->post_content ),
		);
	}

	return $content;
}

/**
 * Start a free trial by calling the premium service.
 *
 * This is called when user clicks "Start Free Trial" CTA.
 * On success, updates local state with trial information.
 *
 * @param string $email Optional email for follow-up communications.
 * @return array|WP_Error Response from server or error.
 */
function saiap_start_trial( $email = '' ) {
	// Check eligibility first.
	if ( ! saiap_can_start_trial() ) {
		return new WP_Error(
			'trial_ineligible',
			__( 'You are not eligible to start a trial.', 'clearpost-simple-ai-auto-post' )
		);
	}
	$comeback = saiap_comeback_offer_open();

	$domain = wp_parse_url( home_url(), PHP_URL_HOST );

	// Collect site content for wizard prefill.
	$site_content = saiap_collect_site_content_for_prefill();

	// If we have a stored PromoteKit referral code (e.g. from a previous
	// web-source trial that was claimed by this site), pass it through so
	// the backend can stamp it on this trial for affiliate attribution.
	// The version goes with the trial: ClearPost then knows from the first second that this plugin starts its own setup,
	// so its backstop never runs the old setup for it.
	$body_payload = array(
		'domain'         => $domain,
		'email'          => $email,
		'source'         => 'plugin',
		'site_content'   => $site_content,
		'plugin_version' => SAIAP_VERSION,
	);
	$stored_referral = get_option( 'saiap_promotekit_referral', '' );
	if ( ! empty( $stored_referral ) ) {
		$body_payload['promotekit_referral'] = $stored_referral;
	}
	// The trial ends at the end of day 7 in this zone. Only an IANA name: an
	// offset such as "+02:00" has no daylight saving rules, so it is left out.
	$timezone = wp_timezone_string();
	if ( false !== strpos( $timezone, '/' ) || 'UTC' === $timezone ) {
		$body_payload['timezone'] = $timezone;
	}
	// The site check: a site whose trial ended can take a fresh one without opening our email. A one-time
	// secret goes with Start, and only its SHA-256 stays here, on the start-proof route, for ClearPost to read
	// back while it answers. Only this site can show the hash of the secret it just sent. The path WordPress
	// lives at tells ClearPost where to read it ('' at the root).
	try {
		$start_proof = bin2hex( random_bytes( 20 ) );
	} catch ( Exception $e ) {
		// No secure random source on this server: WordPress's own generator, so Start never fails here.
		$start_proof = wp_generate_password( 40, false );
	}
	set_transient( 'saiap_start_proof', hash( 'sha256', $start_proof ), 2 * MINUTE_IN_SECONDS );
	$body_payload['start_proof'] = $start_proof;
	$body_payload['wp_path']     = (string) wp_parse_url( home_url(), PHP_URL_PATH );
	// A site that updated in place still holds its ended trial's key. ClearPost keeps that key for the comeback trial
	// when it is sent and is the trial's own, so a lost answer or a 409 leaves this site with a key that still works.
	$held_key = (string) get_option( 'saiap_license_key', '' );
	if ( $comeback && '' !== $held_key ) {
		$body_payload['license_key'] = $held_key;
	}

	$response = wp_remote_post(
		SAIAP_PREMIUM_API_URL . '/api/trial/start',
		array(
			'timeout' => 60, // Longer timeout for LLM prefill.
			'body'    => wp_json_encode( $body_payload ),
			'headers' => array(
				'Content-Type' => 'application/json',
			),
		)
	);
	// ClearPost has read the site, or never will: the secret is done, whatever the answer.
	delete_transient( 'saiap_start_proof' );

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	$code = wp_remote_retrieve_response_code( $response );

	// 409 means trial already exists for this domain - treat as success and sync state.
	if ( 409 === $code ) {
		// Trial exists - validate to sync local state with server.
		$validation = saiap_validate_premium_access();
		if ( ! is_wp_error( $validation ) && isset( $validation['isValid'] ) && $validation['isValid'] ) {
			// Update local trial status to match server.
			if ( isset( $validation['trial'] ) ) {
				update_option( 'saiap_trial_status', 'active' );
				update_option( 'saiap_trial_started_at', $validation['trial']['started_at'] );
				if ( isset( $validation['trial']['expires_at'] ) ) {
					update_option( 'saiap_trial_expires_at', $validation['trial']['expires_at'] );
				}
			}
			return array(
				'success' => true,
				'message' => __( 'Trial already active for this site.', 'clearpost-simple-ai-auto-post' ),
				'trial'   => isset( $validation['trial'] ) ? $validation['trial'] : null,
			);
		}
		// If validation fails, return a user-friendly message.
		return new WP_Error(
			'trial_exists',
			__( 'A trial already exists for this site. Please refresh the page.', 'clearpost-simple-ai-auto-post' )
		);
	}

	if ( 200 !== $code && 201 !== $code ) {
		$error_message = isset( $body['error'] ) ? $body['error'] : __( 'Failed to start trial.', 'clearpost-simple-ai-auto-post' );
		$error_code    = isset( $body['error_code'] ) ? $body['error_code'] : 'trial_start_failed';
		return new WP_Error( $error_code, $error_message );
	}

	// Success! Update local state.
	if ( isset( $body['trial'] ) ) {
		if ( $comeback ) {
			saiap_forget_earlier_trial_setup();
			delete_option( 'saiap_comeback_offer_until' );
		}
		update_option( 'saiap_trial_status', 'active' );
		update_option( 'saiap_trial_started_at', $body['trial']['started_at'] );
		if ( isset( $body['trial']['expires_at'] ) ) {
			update_option( 'saiap_trial_expires_at', $body['trial']['expires_at'] );
		}
		// Cache PromoteKit referral locally as a backup source for the
		// checkout redirect. Backend remains authoritative, but this lets
		// the upgrade flow work even if backend storage gets wiped/rotated.
		if ( ! empty( $body['trial']['promotekit_referral'] ) ) {
			update_option( 'saiap_promotekit_referral', sanitize_text_field( $body['trial']['promotekit_referral'] ) );
		}
	}

	// Store the license key if returned by the server.
	if ( isset( $body['license_key'] ) ) {
		update_option( 'saiap_license_key', $body['license_key'] );
	}

	// The address the trial is on record with: ClearPost's sign-in links go
	// there, so a copy of the site can name it (mock 6.4).
	if ( $email && is_email( $email ) ) {
		update_option( 'saiap_trial_email', $email, false );
	}

	return $body;
}

/**
 * Register the start-proof route the site check reads (see saiap_start_trial).
 */
function saiap_register_start_proof_route() {
	register_rest_route(
		'simple-ai-auto-post/v1',
		'/start-proof',
		array(
			'methods'             => 'GET',
			'callback'            => 'saiap_handle_start_proof',
			// Public on purpose: ClearPost reads it with no key. It shows only a hash, while Start waits (2 minutes at most).
			'permission_callback' => '__return_true',
		)
	);
}
add_action( 'rest_api_init', 'saiap_register_start_proof_route' );

/**
 * The hash of the secret the last Start sent, or null when there is none. Never cached.
 *
 * @return WP_REST_Response { proof_hash: string|null }.
 */
function saiap_handle_start_proof() {
	// No page cache may keep this answer: the next Start's hash differs.
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page caches' shared constant (WP Super Cache, W3 Total Cache, LiteSpeed Cache).
	}
	do_action( 'litespeed_control_set_nocache', 'start-proof' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own no-cache action.
	$hash     = get_transient( 'saiap_start_proof' );
	$response = new WP_REST_Response( array( 'proof_hash' => is_string( $hash ) && '' !== $hash ? $hash : null ) );
	$response->set_headers(
		array(
			'Cache-Control' => 'no-cache, no-store, must-revalidate, max-age=0, private',
			'Expires'       => 'Wed, 11 Jan 1984 05:00:00 GMT',
		)
	);
	return $response;
}

/**
 * Validate premium access with the server.
 *
 * This is a validation-only call that checks current access status.
 * Should be called sparingly (not on every page load).
 *
 * On successful validation, stores:
 * - saiap_trial_source: 'plugin' or 'website' (how the trial was started)
 * - saiap_web_wizard_data: wizard data if trial was started via website
 *
 * @return array|WP_Error Response with access status or error.
 */
function saiap_validate_premium_access() {
	$domain      = wp_parse_url( home_url(), PHP_URL_HOST );
	$license_key = get_option( 'saiap_license_key', '' );

	$response = wp_remote_post(
		SAIAP_PREMIUM_API_URL . '/api/trial/validate',
		array(
			'timeout' => 30,
			'body'    => wp_json_encode(
				array(
					'domain'              => $domain,
					'license_key'         => $license_key,
					'plugin_version'      => defined( 'SAIAP_VERSION' ) ? SAIAP_VERSION : null,
					// The insert-post route schedules on publish_at (WordPress future), so the
					// backend may write a post two days early. The backend gates on this, never the version.
					'supports_publish_at' => true,
				) + ( function_exists( 'saiap_publish_report' ) ? saiap_publish_report() : array() )
			),
			'headers' => array(
				'Content-Type' => 'application/json',
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$body = json_decode( wp_remote_retrieve_body( $response ), true );

	// The comeback trial already runs on ClearPost (a 409 on Start, or Start's answer lost and this is the WP-Cron sync).
	// A new start date tells it from the ended trial (an extension keeps the date). Adopt it before its status turns
	// active: forget the ended trial's setup and take the new start. The key stays: Start sent it, and ClearPost kept it
	// for the comeback trial. Not saiap_comeback_offer_open(): a trial started just before the offer lapsed is still adopted.
	$server_trial = isset( $body['trial'] ) && is_array( $body['trial'] ) ? $body['trial'] : array();
	if ( ! empty( $body['isValid'] ) && 'active' === ( $server_trial['status'] ?? '' ) && ! empty( $server_trial['started_at'] )
		&& 'expired' === get_option( 'saiap_trial_status', 'none' ) && get_option( 'saiap_comeback_offer_until', 0 )
		&& strtotime( $server_trial['started_at'] ) !== strtotime( (string) get_option( 'saiap_trial_started_at', '' ) ) ) {
		saiap_forget_earlier_trial_setup();
		update_option( 'saiap_trial_started_at', $server_trial['started_at'] );
	}

	// An ended trial's comeback, while ClearPost says it is open (saiap_comeback_offer_open). Only a real answer changes it.
	if ( is_array( $body ) && array_key_exists( 'isValid', $body ) ) {
		$until = isset( $body['comeback_offer']['ends_at'] ) && is_string( $body['comeback_offer']['ends_at'] ) ? strtotime( $body['comeback_offer']['ends_at'] ) : false;
		if ( $until ) {
			update_option( 'saiap_comeback_offer_until', $until, false );
		} else {
			delete_option( 'saiap_comeback_offer_until' );
		}
	}

	// Store source and wizard_data from trial response if present.
	if ( isset( $body['trial'] ) ) {
		if ( isset( $body['trial']['source'] ) ) {
			update_option( 'saiap_trial_source', $body['trial']['source'] );
		}
		if ( isset( $body['trial']['wizard_data'] ) && ! empty( $body['trial']['wizard_data'] ) ) {
			update_option( 'saiap_web_wizard_data', $body['trial']['wizard_data'] );
		}
	}

	// A trial's (and an ended trial's) plan price, for the Settings plan row and the invite.
	saiap_store_plan_price( $body );

	// Sync local state with server response.
	return saiap_handle_premium_response( $body );
}

/**
 * Get the domain for API calls.
 *
 * @return string The site domain.
 */
function saiap_get_domain() {
	return wp_parse_url( home_url(), PHP_URL_HOST );
}

/**
 * Check and potentially show the "trial available after update" notice.
 *
 * Called on admin_init to detect plugin version changes.
 */
function saiap_check_version_update_notice() {
	$current_version = defined( 'SAIAP_VERSION' ) ? SAIAP_VERSION : '0.0.0';
	$last_version    = get_option( 'saiap_last_version_seen', '' );

	if ( $current_version !== $last_version ) {
		// Version changed - update stored version.
		update_option( 'saiap_last_version_seen', $current_version );

		// If user has API keys but no trial (existing user updating), show notice.
		$scenario = saiap_get_user_scenario();
		if ( 'no_trial_has_keys' === $scenario && ! empty( $last_version ) ) {
			set_transient( 'saiap_show_trial_update_notice', true, 7 * DAY_IN_SECONDS );
		}
	}
}

/**
 * Check if the trial update notice should be shown.
 *
 * @return bool True if notice should be displayed.
 */
function saiap_should_show_trial_update_notice() {
	return (bool) get_transient( 'saiap_show_trial_update_notice' );
}

/**
 * Dismiss the trial update notice.
 *
 * Called via AJAX when user dismisses the notice.
 */
function saiap_dismiss_trial_update_notice() {
	delete_transient( 'saiap_show_trial_update_notice' );
}

/**
 * The wizard data a setup request carries: what an older plugin's form stored, else what the service read off the
 * site at trial start (saiap_wizard_prefill_data), else none. None is fine: setup then reads the site itself and the
 * agent asks what it needs in the chat.
 *
 * @return array|null
 */
function saiap_setup_wizard_data() {
	foreach ( array( 'saiap_onboarding_wizard_data', 'saiap_wizard_prefill_data' ) as $option ) {
		$data = get_option( $option, null );
		if ( ! empty( $data ) && is_array( $data ) ) {
			return $data;
		}
	}
	return null;
}

/**
 * The chat-driven start (N2, Christian 2026-11-12: "No, no old form"). Starts setup right after the trial starts,
 * whatever the site read gave back, even nothing: no description, niche or seed topics are required, and nothing
 * about publishing is chosen here (every permission starts on ask, N27). A refusal is recorded for the Home notice;
 * a transport failure records nothing, so the dashboard's safety net and the check-in's nudge try again.
 *
 * @return bool True when setup started (or had already started).
 */
function saiap_start_agent_setup() {
	if ( get_option( 'saiap_setup_triggered_at', 0 ) ) {
		return true;
	}
	$result = saiap_trigger_automated_setup( saiap_setup_wizard_data() );
	if ( saiap_setup_trigger_ok( $result ) ) {
		saiap_setup_trigger_mark_started();
		return true;
	}
	saiap_setup_trigger_refusal_reason( $result );
	return false;
}

/**
 * AJAX handler for starting a trial.
 *
 * Starts the trial, then setup straight away (saiap_start_agent_setup): the
 * agent asks what it still needs in the chat. There is no form to confirm.
 */
function saiap_ajax_start_trial() {
	check_ajax_referer( 'saiap_trial_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'Permission denied.', 'clearpost-simple-ai-auto-post' ) ) );
	}

	$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
	if ( empty( $email ) ) {
		// Fall back to WordPress admin email if JS didn't provide one.
		$email = get_option( 'admin_email', '' );
	}
	$result = saiap_start_trial( $email );

	if ( is_wp_error( $result ) ) {
		wp_send_json_error(
			array(
				'message'    => $result->get_error_message(),
				'error_code' => $result->get_error_code(),
			)
		);
	}

	// The language of the admin who started the trial, for a setup request the check-in's nudge sends from WP-cron,
	// where no one is signed in (saiap_setup_admin_locale).
	update_option( 'saiap_setup_admin_locale', get_user_locale(), false );

	// What the service read off the site at trial start, if anything: it goes with the setup request.
	if ( isset( $result['prefill_data'] ) && is_array( $result['prefill_data'] ) ) {
		update_option( 'saiap_wizard_prefill_data', $result['prefill_data'] );
	}

	wp_send_json_success(
		array(
			'started'        => saiap_start_agent_setup(),
			'message'        => __( 'Trial started.', 'clearpost-simple-ai-auto-post' ),
			'trial'          => isset( $result['trial'] ) ? $result['trial'] : null,
			'days_remaining' => saiap_get_trial_days_remaining(),
		)
	);
}
add_action( 'wp_ajax_saiap_start_trial', 'saiap_ajax_start_trial' );

/**
 * AJAX handler for dismissing the trial update notice.
 */
function saiap_ajax_dismiss_trial_update_notice() {
	check_ajax_referer( 'saiap_trial_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'Permission denied.', 'clearpost-simple-ai-auto-post' ) ) );
	}

	saiap_dismiss_trial_update_notice();
	wp_send_json_success();
}
add_action( 'wp_ajax_saiap_dismiss_trial_update_notice', 'saiap_ajax_dismiss_trial_update_notice' );

/**
 * AJAX handler for triggering automated setup on demand.
 *
 * Called when the owner comes back from connecting Google Search Console and setup has not started yet.
 */
function saiap_ajax_trigger_setup() {
	check_ajax_referer( 'saiap_trigger_setup_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'Permission denied.', 'clearpost-simple-ai-auto-post' ) ) );
	}

	// Don't re-trigger if already running.
	$setup_triggered_at = get_option( 'saiap_setup_triggered_at', 0 );
	if ( $setup_triggered_at ) {
		wp_send_json_success( array( 'message' => __( 'Setup already in progress.', 'clearpost-simple-ai-auto-post' ) ) );
		return;
	}

	// Get wizard data saved during wizard submit.
	$wizard_data = get_option( 'saiap_onboarding_wizard_data', null );

	// Trigger automated setup, and say what actually happened: a started
	// setup is marked and said so; a refusal is the service's own reason,
	// and nothing is marked as started.
	$result = saiap_trigger_automated_setup( $wizard_data );
	if ( saiap_setup_trigger_ok( $result ) ) {
		saiap_setup_trigger_mark_started();
		wp_send_json_success(
			array(
				'message' => __( 'Setup started! Creating your personalized content strategy...', 'clearpost-simple-ai-auto-post' ),
			)
		);
	}

	wp_send_json_error(
		array(
			'message' => saiap_setup_trigger_refusal_reason( $result ),
		)
	);
}
add_action( 'wp_ajax_saiap_trigger_setup', 'saiap_ajax_trigger_setup' );

/**
 * AJAX handler: Create first post draft from pre-generated content.
 *
 * This is called after automated setup completes to create a WordPress draft
 * from the pre-generated first post content.
 */
function saiap_ajax_create_first_post_draft() {
	// Verify nonce.
	if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'saiap_form_action' ) ) {
		wp_send_json_error( array( 'message' => __( 'Security check failed.', 'clearpost-simple-ai-auto-post' ) ) );
	}

	// Idempotency guard: if we already created a first post on this site, return its ID
	// instead of creating a duplicate. The `saiap_first_post_created` option is written at
	// the bottom of this handler on success, so repeated polls/refreshes reuse the existing
	// draft rather than spawning fresh drafts on every call.
	$existing_id = (int) get_option( 'saiap_first_post_created', 0 );
	if ( $existing_id > 0 && get_post( $existing_id ) ) {
		wp_send_json_success(
			array(
				'message'  => __( 'First post already created.', 'clearpost-simple-ai-auto-post' ),
				'post_id'  => $existing_id,
				'edit_url' => get_edit_post_link( $existing_id, '' ),
				'title'    => get_the_title( $existing_id ),
			)
		);
	}

	$domain      = saiap_get_server_host();
	$license_key = get_option( 'saiap_license_key', '' );

	// Fetch first post data from backend.
	$response = wp_remote_post(
		SAIAP_PREMIUM_API_URL . '/api/trial/first-post',
		array(
			'timeout' => 30,
			'body'    => wp_json_encode(
				array(
					'domain'      => $domain,
					'license_key' => $license_key,
				)
			),
			'headers' => array(
				'Content-Type' => 'application/json',
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		wp_send_json_error(
			array(
				'message' => __( 'Failed to fetch first post data.', 'clearpost-simple-ai-auto-post' ),
				'error'   => $response->get_error_message(),
			)
		);
	}

	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	$code = wp_remote_retrieve_response_code( $response );

	if ( 200 !== $code || ! is_array( $body ) ) {
		wp_send_json_error(
			array(
				'message'   => __( 'First post not available yet.', 'clearpost-simple-ai-auto-post' ),
				'available' => false,
			)
		);
	}

	// State 1: backend already pushed the post to WordPress. Surface the existing post ID
	// instead of creating a duplicate via wp_insert_post. This is the happy path for new trials.
	if ( ! empty( $body['alreadyCreated'] ) && ! empty( $body['wpPostId'] ) ) {
		$wp_post_id = absint( $body['wpPostId'] );

		// Remember so subsequent polls/refreshes can short-circuit via the idempotency guard at the top.
		update_option( 'saiap_first_post_created', $wp_post_id );
		update_option( 'saiap_first_post_confirmed', 0 );

		wp_send_json_success(
			array(
				'message'          => __( 'Your first post is ready to review!', 'clearpost-simple-ai-auto-post' ),
				'post_id'          => $wp_post_id,
				'edit_url'         => get_edit_post_link( $wp_post_id, '' ),
				'title'            => isset( $body['title'] ) ? sanitize_text_field( $body['title'] ) : '',
				'calendar_item_id' => isset( $body['calendarItemId'] ) ? sanitize_text_field( $body['calendarItemId'] ) : null,
			)
		);
	}

	// State 3: not ready yet (no wp_post_id, no fallback content).
	if ( empty( $body['available'] ) ) {
		wp_send_json_error(
			array(
				'message'   => __( 'First post not available yet.', 'clearpost-simple-ai-auto-post' ),
				'available' => false,
			)
		);
	}

	// Create WordPress draft from the generated content.
	$title   = isset( $body['title'] ) ? sanitize_text_field( $body['title'] ) : __( 'Your First ClearPost Article', 'clearpost-simple-ai-auto-post' );
	$content = isset( $body['content'] ) ? wp_kses_post( $body['content'] ) : '';

	if ( empty( $content ) ) {
		wp_send_json_error(
			array(
				'message' => __( 'First post has no content.', 'clearpost-simple-ai-auto-post' ),
			)
		);
	}

	$post_id = wp_insert_post(
		array(
			'post_title'   => $title,
			'post_content' => $content,
			'post_status'  => 'draft', // Always draft - first post needs human review.
			'post_type'    => 'post',
		)
	);

	if ( is_wp_error( $post_id ) ) {
		wp_send_json_error(
			array(
				'message' => __( 'Failed to create draft post.', 'clearpost-simple-ai-auto-post' ),
				'error'   => $post_id->get_error_message(),
			)
		);
	}

	// Mark as generated by ClearPost.
	update_post_meta( $post_id, '_saiap_generated', true );
	update_post_meta( $post_id, '_saiap_generated_at', current_time( 'mysql' ) );
	update_post_meta( $post_id, '_saiap_first_post', true );

	// Store calendar item ID for reference.
	$calendar_item_id = null;
	if ( ! empty( $body['calendarItemId'] ) ) {
		$calendar_item_id = sanitize_text_field( $body['calendarItemId'] );
		update_post_meta( $post_id, '_saiap_calendar_item_id', $calendar_item_id );
	}

	// Sync wp_post_id back to the backend calendar item.
	if ( $calendar_item_id ) {
		wp_remote_request(
			SAIAP_PREMIUM_API_URL . '/api/prompts/update/' . $calendar_item_id . '/status',
			array(
				'method'  => 'PUT',
				'timeout' => 10,
				'body'    => wp_json_encode(
					array(
						'domain'      => $domain,
						'license_key' => $license_key,
						'status'      => 'pending_review',
						'wp_post_id'  => $post_id,
					)
				),
				'headers' => array(
					'Content-Type' => 'application/json',
				),
			)
		);
	}

	// Remember that we created the first post (don't create duplicates on refresh).
	update_option( 'saiap_first_post_created', $post_id );
	update_option( 'saiap_first_post_confirmed', 0 );

	wp_send_json_success(
		array(
			'message'          => __( 'Your first post is ready to review!', 'clearpost-simple-ai-auto-post' ),
			'post_id'          => $post_id,
			'edit_url'         => get_edit_post_link( $post_id, '' ),
			'title'            => $title,
			'calendar_item_id' => isset( $body['calendarItemId'] ) ? sanitize_text_field( $body['calendarItemId'] ) : null,
		)
	);
}
add_action( 'wp_ajax_saiap_create_first_post_draft', 'saiap_ajax_create_first_post_draft' );

/**
 * AJAX handler to retry automated setup.
 *
 * Clears the previous setup flag and re-triggers automated setup.
 */
function saiap_ajax_retry_setup() {
	check_ajax_referer( 'saiap_trial_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions' ) );
		return;
	}

	// Clear the setup triggered flag so we can re-trigger.
	delete_option( 'saiap_setup_triggered_at' );

	// Get wizard data if available.
	$source             = get_option( 'saiap_trial_source', 'plugin' );
	$web_wizard_data    = get_option( 'saiap_web_wizard_data', null );
	$plugin_wizard_data = get_option( 'saiap_onboarding_wizard_data', null );

	// Determine which wizard data to use.
	$wizard_data = null;
	if ( 'website' === $source && ! empty( $web_wizard_data ) ) {
		$wizard_data = $web_wizard_data;
	} elseif ( ! empty( $plugin_wizard_data ) ) {
		$wizard_data = $plugin_wizard_data;
	}

	// Re-trigger automated setup.
	$result = saiap_trigger_automated_setup( $wizard_data );

	// Track retry event.
	saiap_track_event(
		'setup_retried',
		array(
			'source'          => $source,
			'has_wizard_data' => ! empty( $wizard_data ) ? 'yes' : 'no',
		)
	);

	// A refused setup must never be reported as a success: read the status code and the body,
	// and show the service's own refusal reason (an invalid or missing key, a trial that ended,
	// whatever it said) instead of "Setup re-triggered successfully."
	if ( ! saiap_setup_trigger_ok( $result ) ) {
		$payload = array(
			'message' => saiap_setup_trigger_refusal_reason( $result ),
		);
		if ( ! is_wp_error( $result ) ) {
			$body = json_decode( wp_remote_retrieve_body( $result ), true );
			if ( is_array( $body ) && ! empty( $body['error_code'] ) ) {
				$payload['error_code'] = sanitize_text_field( $body['error_code'] );
			}
		}
		wp_send_json_error( $payload );
		return;
	}

	// Set the setup flag.
	saiap_setup_trigger_mark_started();

	wp_send_json_success(
		array(
			'message' => 'Setup re-triggered successfully.',
		)
	);
}
add_action( 'wp_ajax_saiap_retry_setup', 'saiap_ajax_retry_setup' );

/**
 * AJAX handler to track setup-related events.
 */
function saiap_ajax_track_setup_event() {
	check_ajax_referer( 'saiap_trial_nonce', 'nonce' );

	$event_name   = isset( $_POST['event_name'] ) ? sanitize_text_field( wp_unslash( $_POST['event_name'] ) ) : '';
	$event_params = isset( $_POST['event_params'] ) ? json_decode( wp_unslash( $_POST['event_params'] ), true ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

	if ( empty( $event_name ) ) {
		wp_send_json_error( array( 'message' => 'Event name is required' ) );
		return;
	}

	// Add trial source to params.
	$event_params['trial_source'] = get_option( 'saiap_trial_source', 'plugin' );

	saiap_track_event( $event_name, $event_params );

	wp_send_json_success( array( 'tracked' => true ) );
}
add_action( 'wp_ajax_saiap_track_setup_event', 'saiap_ajax_track_setup_event' );

/**
 * Check if the trial welcome hero should be displayed.
 *
 * @deprecated 2.6.0 Use Dashboard tab instead - trial CTA is now shown on Dashboard for fresh users.
 *
 * @return bool Always returns false - legacy function kept for backward compatibility.
 */
function saiap_should_show_trial_welcome() {
	// Deprecated: Trial welcome is now handled by the Dashboard tab.
	return false;
}

/**
 * Render the trial welcome hero component.
 *
 * @deprecated 2.6.0 Use saiap_render_dashboard_trial_cta() instead - now part of Dashboard.
 *
 * This function is kept for backward compatibility but is no longer called.
 * The trial welcome hero is now rendered as part of the Dashboard tab for
 * users in the 'locked' state (no_trial_no_keys, no_trial_has_keys).
 */
function saiap_render_trial_welcome_hero() {
	// Deprecated: This is now handled by saiap_render_dashboard_trial_cta() in dashboard.php.
	return;
}

/**
 * Render the trial upgrade banner (for users with API keys but no trial).
 *
 * Less intrusive than the welcome hero.
 */
function saiap_render_trial_upgrade_banner() {
	$scenario = saiap_get_user_scenario();

	// Only show for users with API keys but no trial.
	if ( 'no_trial_has_keys' !== $scenario ) {
		return;
	}

	?>
	<div class="saiap-trial-upgrade-banner">
		<div class="saiap-trial-upgrade-banner__content">
			<span class="dashicons dashicons-update-alt saiap-trial-upgrade-banner__icon"></span>
			<div class="saiap-trial-upgrade-banner__text">
				<strong><?php esc_html_e( 'You\'re set up for manual generation.', 'clearpost-simple-ai-auto-post' ); ?></strong>
				<span><?php esc_html_e( 'Try automated SEO-driven publishing free for 7 days.', 'clearpost-simple-ai-auto-post' ); ?></span>
			</div>
			<button type="button" class="button button-primary saiap-start-trial-btn">
				<?php esc_html_e( 'Start Free Trial', 'clearpost-simple-ai-auto-post' ); ?>
			</button>
		</div>
	</div>
	<?php
}

/**
 * Render the trial status badge (for active trial users).
 *
 * Shows "Day X of Y" with a progress indicator.
 */
function saiap_render_trial_status_badge() {
	$scenario = saiap_get_user_scenario();

	if ( 'active_trial' !== $scenario ) {
		return;
	}

	// Hide on premium tab (it has its own trial banner).
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$current_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : '';
	if ( 'premium' === $current_tab ) {
		return;
	}

	$total_days  = saiap_get_trial_total_days();
	$current_day = saiap_get_trial_current_day();
	$progress    = ( $current_day / $total_days ) * 100;

	$upgrade_url = saiap_get_checkout_url();
	?>
	<div class="saiap-trial-status-badge" data-cp="trial" data-cp-state="trial">
		<span class="saiap-trial-status-badge__dot"></span>
		<span class="saiap-trial-status-badge__text">
			<?php
			printf(
				/* translators: %1$d: current day, %2$d: total days */
				esc_html__( 'Trial: Day %1$d of %2$d', 'clearpost-simple-ai-auto-post' ),
				absint( $current_day ),
				absint( $total_days )
			);
			?>
		</span>
		<div class="saiap-trial-status-badge__progress">
			<div class="saiap-trial-status-badge__progress-fill" style="width: <?php echo esc_attr( $progress ); ?>%"></div>
		</div>
		<span class="saiap-trial-status-badge__separator">|</span>
		<a href="<?php echo esc_url( $upgrade_url ); ?>" class="saiap-trial-status-badge__upgrade" target="_blank" data-cp="btn" data-saiap-upgrade="trial_pill">
			<?php esc_html_e( 'Upgrade Now', 'clearpost-simple-ai-auto-post' ); ?>
		</a>
	</div>
	<?php
}

/**
 * The header pill, on every tab: the trial day and what follows it, or the plan.
 *
 * States (test-harness/parity/CONTRACT.md `trial`): pre, trial, expired, paid,
 * nokey, retrying. A paid pill reads the plan, the next charge and a failed
 * payment from the `subscription` /api/trial/validate sends (round 3a). No
 * price in the pill, in any state (Christian, 2026-10-28): the price shows
 * where she decides to pay (checkout, the Settings plan row, the trial-ending
 * card and email).
 */
function saiap_render_header_pill() {
	$scenario = saiap_get_user_scenario();
	$checkout = saiap_get_checkout_url();

	if ( 'active_trial' === $scenario ) {
		$total_days  = saiap_get_trial_total_days();
		$current_day = saiap_get_trial_current_day();
		$width       = round( $current_day / max( 1, $total_days ) * 100 );
		?>
		<span class="cp-trial" data-cp="trial" data-cp-state="trial">
			<span class="cp-trial__long">
				<?php
				/* translators: %1$d: current day, %2$d: total days */
				echo esc_html( sprintf( __( 'Trial: day %1$d of %2$d', 'clearpost-simple-ai-auto-post' ), $current_day, $total_days ) );
				?>
			</span>
			<span class="cp-trial__short">
				<?php
				/* translators: %1$d: current day, %2$d: total days. The phone version of the pill. */
				echo esc_html( sprintf( __( 'Day %1$d of %2$d', 'clearpost-simple-ai-auto-post' ), $current_day, $total_days ) );
				?>
			</span>
			<span class="cp-trial__bar" aria-hidden="true"><i style="width:<?php echo esc_attr( $width ); ?>%"></i></span>
			<a class="cp-btn" href="<?php echo esc_url( $checkout ); ?>" target="_blank" rel="noopener" data-cp="btn" data-saiap-upgrade="trial_pill"><?php esc_html_e( 'Subscribe', 'clearpost-simple-ai-auto-post' ); ?></a>
		</span>
		<?php
		return;
	}

	if ( 'expired_trial' === $scenario ) {
		$expires  = saiap_get_trial_expires_at();
		$ended    = $expires ? wp_date( 'M j', strtotime( $expires ) ) : '';
		// While the comeback is open, Start on Home is the one primary button; Subscribe steps back.
		$subscribe = saiap_comeback_offer_open() ? 'class="cp-btn"' : 'class="cp-btn cp-btn--primary" data-cp-state="primary"';
		?>
		<span class="cp-trial" data-cp="trial" data-cp-state="expired">
			<?php
			echo esc_html(
				$ended
					/* translators: %s: the day the trial ended, e.g. Oct 1 */
					? sprintf( __( 'Trial ended %s', 'clearpost-simple-ai-auto-post' ), $ended )
					: __( 'Trial ended', 'clearpost-simple-ai-auto-post' )
			);
			?>
			<a <?php echo $subscribe; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- one of two fixed strings above. ?> href="<?php echo esc_url( $checkout ); ?>" target="_blank" rel="noopener" data-cp="btn" data-saiap-upgrade="trial_pill_expired"><?php esc_html_e( 'Subscribe', 'clearpost-simple-ai-auto-post' ); ?></a>
		</span>
		<?php
		return;
	}

	if ( 'paid' === $scenario ) {
		// A copy of the site whose subscription ClearPost cannot confirm here (agent-saved-copy.php) reads the same.
		$invalid   = (bool) get_option( 'saiap_license_invalid', false ) || is_array( get_option( 'saiap_agent_site_copy', null ) );
		$sub       = get_option( 'saiap_subscription', null );
		$retrying  = is_array( $sub ) && ( ! empty( $sub['retrying'] ) || 'past_due' === ( $sub['status'] ?? '' ) ) && ! empty( $sub['payment_failed_at'] );
		$plan_line = '';
		if ( is_array( $sub ) && $retrying ) {
			/* translators: %s: the date a payment failed, such as Oct 29. */
			$plan_line = sprintf( __( "%s payment didn't go through", 'clearpost-simple-ai-auto-post' ), wp_date( 'M j', strtotime( $sub['payment_failed_at'] ) ) );
		} elseif ( is_array( $sub ) && ! empty( $sub['next_charge_at'] ) && strtotime( $sub['next_charge_at'] ) ) {
			/* translators: %s: a date, such as Oct 29. */
			$plan_line = sprintf( __( 'next charge %s', 'clearpost-simple-ai-auto-post' ), wp_date( 'M j', strtotime( $sub['next_charge_at'] ) ) );
		}
		$state = $invalid ? 'nokey' : ( $retrying ? 'retrying' : 'paid' );
		?>
		<span class="cp-trial" style="padding-right:12px" data-cp="trial" data-cp-state="<?php echo esc_attr( $state ); ?>">
			<?php echo esc_html( saiap_plan_name() ); ?>
			<?php if ( $invalid || '' !== $plan_line ) : ?>
			<span class="cp-trial__price"<?php echo ( $invalid || $retrying ) ? ' style="color:var(--cp-warning-text)"' : ''; ?> data-cp="trial.price">
				<?php echo esc_html( $invalid ? __( 'Subscription active · sign-in needed', 'clearpost-simple-ai-auto-post' ) : $plan_line ); ?>
			</span>
			<?php endif; ?>
		</span>
		<?php
		return;
	}

	?>
	<span class="cp-trial" style="padding-right:12px" data-cp="trial" data-cp-state="pre"><?php esc_html_e( '7-day free trial available', 'clearpost-simple-ai-auto-post' ); ?></span>
	<?php
}

/**
 * Render the expired trial paywall notice.
 */
function saiap_render_expired_trial_paywall() {
	$scenario = saiap_get_user_scenario();

	if ( 'expired_trial' !== $scenario ) {
		return;
	}

	$pricing_url  = saiap_get_checkout_url();
	$has_api_keys = ! empty( get_option( 'saiap_openai_api_key', '' ) )
				|| ! empty( get_option( 'saiap_anthropic_api_key', '' ) )
				|| ! empty( get_option( 'saiap_gemini_api_key', '' ) );

	?>
	<div class="saiap-expired-trial-paywall">
		<div class="saiap-expired-trial-paywall__icon">
			<span class="dashicons dashicons-clock"></span>
		</div>
		<div class="saiap-expired-trial-paywall__content" data-cp="end">
			<h3 data-cp="end.title"><?php esc_html_e( 'Your free automation period has ended', 'clearpost-simple-ai-auto-post' ); ?></h3>
			<p data-cp="end.row"><?php esc_html_e( 'ClearPost has paused automated publishing. Subscribe to continue with SEO-driven content generation.', 'clearpost-simple-ai-auto-post' ); ?></p>
			<div class="saiap-expired-trial-paywall__actions">
				<a href="<?php echo esc_url( $pricing_url ); ?>" class="button button-primary button-hero" target="_blank" data-cp="btn" data-cp-state="primary" data-saiap-upgrade="expired_paywall">
					<?php esc_html_e( 'Continue Publishing', 'clearpost-simple-ai-auto-post' ); ?>
				</a>
				<?php if ( $has_api_keys ) : ?>
					<p class="saiap-expired-trial-paywall__secondary" data-cp="end.fine">
						<?php esc_html_e( 'Or continue generating manually with your API keys', 'clearpost-simple-ai-auto-post' ); ?>
					</p>
				<?php else : ?>
					<p class="saiap-expired-trial-paywall__secondary" data-cp="end.fine">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=saiap&tab=ai-settings' ) ); ?>">
							<?php esc_html_e( 'Or add your own API keys to generate manually', 'clearpost-simple-ai-auto-post' ); ?>
						</a>
					</p>
				<?php endif; ?>
			</div>
		</div>
	</div>
	<?php
}

/**
 * The shop's average order over the last 90 days, so setup can ask what a customer is worth with a real number.
 * Totals only (no customer data), completed and processing orders, at most 1,000 of them. Null when WooCommerce is
 * not active, there are no such orders, or anything goes wrong.
 *
 * @return array{currency:string,average_order:float,order_count:int,window_days:int}|null
 */
function saiap_store_order_summary() {
	if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'get_woocommerce_currency' ) ) {
		return null;
	}
	try {
		$orders = wc_get_orders(
			array(
				'status'       => array( 'completed', 'processing' ),
				'date_created' => '>' . ( time() - 90 * DAY_IN_SECONDS ),
				'limit'        => 1000,
				'type'         => 'shop_order',
			)
		);
		if ( ! is_array( $orders ) || ! $orders ) {
			return null;
		}
		$total = 0.0;
		foreach ( $orders as $order ) {
			$total += (float) $order->get_total();
		}
		return array(
			'currency'      => (string) get_woocommerce_currency(),
			'average_order' => round( $total / count( $orders ), 2 ),
			'order_count'   => count( $orders ),
			'window_days'   => 90,
		);
	} catch ( \Throwable $e ) {
		return null;
	}
}

/**
 * Whether the premium service accepted an automated-setup trigger: the request
 * arrived and the service answered 2xx. Anything else (a refusal with the
 * service's own reason, a transport error, a server error) is not a start.
 *
 * @param array|WP_Error $response The return of saiap_trigger_automated_setup().
 * @return bool True iff the service accepted the trigger.
 */
function saiap_setup_trigger_ok( $response ) {
	if ( is_wp_error( $response ) ) {
		return false;
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	return $code >= 200 && $code < 300;
}

/**
 * The reason a setup trigger did not start: the service's own words when it
 * refused (an invalid key, a trial that ended, whatever it said), the transport
 * error when the request never arrived, and a plain fallback when the answer
 * carried nothing readable. Every caller that reports to a customer goes
 * through here, so no caller can invent its own "Setup started!" on a refusal.
 *
 * A definitive refusal (the service answered 4xx) is recorded, so the
 * dashboard's safety net does not re-fire the same setup on every page load;
 * the chat's Retry button is the path that tries again, and a start clears the
 * record. A 5xx is the service having a moment, not this site's answer, and a
 * transport failure never arrived at all, so neither disarms the safety net.
 * A 408 (request timeout) and a 429 (rate limit) are 4xx in shape only: the
 * service never assessed the request, so they are transient, treated like a
 * transport failure, and disarm nothing.
 *
 * @param array|WP_Error $response The return of saiap_trigger_automated_setup().
 * @return string The refusal reason, safe for customer-facing output.
 */
function saiap_setup_trigger_refusal_reason( $response ) {
	if ( is_wp_error( $response ) ) {
		return $response->get_error_message();
	}
	$body   = json_decode( wp_remote_retrieve_body( $response ), true );
	// The service's reason can arrive entity-encoded ("Trial &amp; ended"), and
	// sanitize_text_field keeps entities as they are, so it would reach the
	// customer as the literal "&amp;". Decode first, then sanitize, so the chat
	// note and the notices read "Trial & ended".
	$reason = ( is_array( $body ) && ! empty( $body['error'] ) ) ? sanitize_text_field( html_entity_decode( $body['error'], ENT_QUOTES, 'UTF-8' ) ) : '';
	if ( '' === $reason ) {
		$reason = __( 'Setup could not be started. Please try again in a minute.', 'clearpost-simple-ai-auto-post' );
	}
	// Record only a definitive refusal. The transient 408 (request timeout)
	// and 429 (rate limit) carry a 4xx shape but no verdict on this site: the
	// service was busy, so they are treated like a transport failure and the
	// safety net stays armed to try again on a later load.
	$status   = (int) wp_remote_retrieve_response_code( $response );
	$transient = in_array( $status, array( 408, 429 ), true );
	if ( $status >= 400 && $status < 500 && ! $transient ) {
		update_option( 'saiap_setup_refused_at', time() );
		update_option( 'saiap_setup_refusal_reason', $reason );
	}
	return $reason;
}

/**
 * Mark setup as started: a 2xx answer from the service, so the flag it sets
 * (the "setup is running" mark the dashboard and the stream read) never
 * claims a run that did not happen, and an earlier recorded refusal is
 * superseded by the start.
 */
function saiap_setup_trigger_mark_started() {
	update_option( 'saiap_setup_triggered_at', time() );
	delete_option( 'saiap_setup_refused_at' );
	delete_option( 'saiap_setup_refusal_reason' );
}

/**
 * The plugin's own setup window: the first 10 minutes from trial start. Start trial sends setup itself, at once, in
 * its own request (saiap_start_agent_setup); there is no Search Console page before setup any more (N6, Search
 * Console is offered once, in the chat). The dashboard's safety net and the check-in's nudge both wait the window out,
 * so neither sends a second request while that first one may still be on its way.
 *
 * @return bool True while the window is open. False with no trial start recorded.
 */
function saiap_setup_window_open() {
	$trial_started_at = get_option( 'saiap_trial_started_at', '' );
	if ( empty( $trial_started_at ) ) {
		return false;
	}
	return ( time() - strtotime( $trial_started_at ) ) < 10 * MINUTE_IN_SECONDS;
}

/**
 * The admin's WordPress language for the setup request: the signed-in admin's, or, from WP-cron where no one is
 * signed in, the language of the admin who started the trial (stored by saiap_ajax_start_trial), else the site's.
 *
 * @return string A locale such as pt_BR.
 */
function saiap_setup_admin_locale() {
	if ( get_current_user_id() ) {
		return get_user_locale();
	}
	$stored = (string) get_option( 'saiap_setup_admin_locale', '' );
	return '' !== $stored ? $stored : get_locale();
}

/**
 * ClearPost's nudge (N24, Christian 2026-11-12: "Do B"). The service never starts setup for a trial that came from this
 * plugin: only this plugin's own setup request carries the posts, the language, the store and the new setup story. So
 * while setup has not started, the check-in answer says `start_setup`, and this sends that same request from the
 * check-in's background job. That is how a trial starts when the owner never comes back to the dashboard.
 *
 * One mark decides, the same one every other trigger here sets and checks (saiap_setup_triggered_at): once any path
 * has started setup, this does nothing. A recorded refusal stands it down as it stands the safety net down. While the
 * plugin's own window is open (saiap_setup_window_open), Start trial's own request may still be on its way, so this
 * waits. After the window, it sends whatever wizard data the plugin holds (saiap_setup_wizard_data;
 * none is fine: setup then asks in the chat). Should two triggers ever send at the same moment, the
 * service claims setup once and answers the second "already in progress", so one run happens, and it is this plugin's.
 *
 * @return bool True when this started setup.
 */
function saiap_setup_nudged() {
	if ( get_option( 'saiap_setup_triggered_at', 0 ) || get_option( 'saiap_setup_refused_at', 0 ) ) {
		return false;
	}
	if ( empty( get_option( 'saiap_license_key', '' ) ) || saiap_setup_window_open() ) {
		return false;
	}
	$result = saiap_trigger_automated_setup( saiap_setup_wizard_data() );
	if ( saiap_setup_trigger_ok( $result ) ) {
		saiap_setup_trigger_mark_started();
		return true;
	}
	saiap_setup_trigger_refusal_reason( $result );
	return false;
}

/** The most posts (types other than pages and products) setup and the daily context sync read (N44). */
if ( ! defined( 'SAIAP_SETUP_MAX_POSTS' ) ) {
	define( 'SAIAP_SETUP_MAX_POSTS', 500 );
}
/** The size the posts list is kept under, below the backend's 10 MB body limit (N44). */
if ( ! defined( 'SAIAP_SETUP_MAX_BYTES' ) ) {
	define( 'SAIAP_SETUP_MAX_BYTES', 9000000 );
}
/** The types read whole, never cut to SAIAP_SETUP_MAX_POSTS. */
if ( ! defined( 'SAIAP_WHOLE_ITEM_TYPES' ) ) {
	define( 'SAIAP_WHOLE_ITEM_TYPES', array( 'page', 'product' ) );
}

/**
 * The live items ClearPost reads, for setup and the daily context sync alike: every published page and product (setup
 * reports "Read 14 pages" and "Read 42 products in your shop", so a cut would make those numbers wrong), and every
 * published item of the other public types up to the SAIAP_SETUP_MAX_POSTS newest (N44: it was 50). The page and
 * product reads stop at 1,000 each so a very large shop cannot stall the request.
 *
 * @return array[] WP_Query args, newest first: one per whole type, then one for the other public types.
 */
function saiap_live_item_queries() {
	$public_post_types = get_post_types( array( 'public' => true ), 'names' );
	unset( $public_post_types['attachment'] );
	$whole_types = array_values( array_intersect( SAIAP_WHOLE_ITEM_TYPES, $public_post_types ) );
	$other_types = array_values( array_diff( $public_post_types, $whole_types ) );

	$queries = array();
	foreach ( $whole_types as $whole_type ) {
		$queries[] = array(
			'post_type'      => $whole_type,
			'posts_per_page' => 1000,
			'post_status'    => 'publish',
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
	}
	if ( $other_types ) {
		$queries[] = array(
			'post_type'      => $other_types,
			'posts_per_page' => SAIAP_SETUP_MAX_POSTS,
			'post_status'    => 'publish',
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
	}
	return $queries;
}

/**
 * Trigger automated setup after trial start.
 *
 * This function collects site data and posts, then sends them to the premium
 * service to kick off the automated setup process (site context, keyword
 * research, calendar generation). It's fire-and-forget with a short timeout.
 *
 * @param array|null $wizard_data Optional wizard data for empty sites.
 * @return array|WP_Error The HTTP response, status code and body included, or a WP_Error if the request never reached the service.
 */
function saiap_trigger_automated_setup( $wizard_data = null ) {
	$domain = wp_parse_url( home_url(), PHP_URL_HOST );

	// Collect site data (reusing logic from saiap_get_site_context).
	$homepage_id = get_option( 'page_on_front' );
	if ( ! $homepage_id ) {
		$homepage_id = get_option( 'page_for_posts' );
	}

	$homepage_content = '';
	if ( $homepage_id ) {
		$homepage = get_post( $homepage_id );
		if ( $homepage ) {
			$homepage_content = wp_strip_all_tags( $homepage->post_content );
		}
	}

	$site_description = get_bloginfo( 'description' );

	$site_data = array(
		'domain'           => $domain,
		'homepage_content' => $homepage_content,
		'site_description' => $site_description,
		// The site's language and the language this admin's WordPress speaks, so setup can ask when they differ.
		'site_locale'      => get_locale(),
		'admin_locale'     => saiap_setup_admin_locale(),
		// This build draws setup's story: its folding rows, the found card, and the addresses its page fixes need.
		'draws_setup_story' => true,
	);
	$store = saiap_store_order_summary();
	if ( $store ) {
		$site_data['store'] = $store;
	}

	$posts = array();
	foreach ( saiap_live_item_queries() as $query_args ) {
		$query = new WP_Query( $query_args );
		if ( ! $query->have_posts() ) {
			continue;
		}
		while ( $query->have_posts() ) {
			$query->the_post();
			$post          = get_post();
			$post_date     = get_post_time( 'c', true, $post );
			$post_modified = get_post_modified_time( 'c', true, $post );
			$post_type     = get_post_type( $post );

			// Get taxonomy data for this post.
			$all_taxonomies = get_object_taxonomies( $post_type, 'objects' );
			$taxonomy_data  = array();

			foreach ( $all_taxonomies as $tax_slug => $taxonomy ) {
				$terms = wp_get_post_terms( $post->ID, $tax_slug, array( 'fields' => 'all' ) );
				if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
					$raw_term_data = array();
					foreach ( $terms as $term ) {
						$raw_term_data[] = array(
							'term_id'     => $term->term_id,
							'name'        => $term->name,
							'slug'        => $term->slug,
							'parent'      => $term->parent,
							'description' => $term->description,
						);
					}
					$taxonomy_data[ $tax_slug ] = array(
						'terms'        => $raw_term_data,
						'hierarchical' => $taxonomy->hierarchical,
					);
				}
			}

			$posts[] = array(
				'ID'            => $post->ID,
				'title'         => $post->post_title,
				'content'       => wp_strip_all_tags( $post->post_content ),
				'published_at'  => $post_date,
				'modified_at'   => $post_modified,
				'post_type'     => $post_type,
				// Setup's page fixes find a page by its address (the first check-in comes too late for them).
				'permalink'     => get_permalink( $post ),
				'taxonomy_data' => $taxonomy_data,
			);
		}
		wp_reset_postdata();
	}

	// The backend refuses a body over 10 MB. Posts are listed pages and products first, then newest first, so if
	// the content is that large the oldest posts are left out until it fits (pages and products always go).
	$whole_count = 0;
	foreach ( $posts as $item ) {
		$whole_count += in_array( $item['post_type'], SAIAP_WHOLE_ITEM_TYPES, true ) ? 1 : 0;
	}
	while ( count( $posts ) > $whole_count && strlen( (string) wp_json_encode( $posts ) ) > SAIAP_SETUP_MAX_BYTES ) {
		array_pop( $posts );
	}

	// Build request body.
	$request_body = array(
		'domain'    => $domain,
		'site_data' => $site_data,
		'posts'     => $posts,
	);

	// The site's own key, so a converted site (trial became a subscription) can start setup too.
	// Same helper and same field the setup stream's token call sends.
	$license_key = saiap_setup_stream_get_license_key();
	if ( ! empty( $license_key ) ) {
		$request_body['license_key'] = $license_key;
	}

	// Include wizard data if provided (for empty sites).
	if ( ! empty( $wizard_data ) ) {
		$request_body['wizard_data'] = $wizard_data;
	}

	// Send to premium service (fire-and-forget with short timeout).
	$response = wp_remote_post(
		SAIAP_PREMIUM_API_URL . '/api/trial/setup',
		array(
			'timeout' => 15, // Short timeout - we don't wait for completion.
			'body'    => wp_json_encode( $request_body ),
			'headers' => array(
				'Content-Type' => 'application/json',
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	// The whole response, not just its body: a caller reading the status code can tell a refused
	// setup from a started one (the old body-only return hid a refusal behind a success shape).
	return $response;
}

/**
 * Render a generic trial CTA card for use on various tabs.
 *
 * @param string $context The context where this CTA is shown (e.g., 'generate', 'context').
 * @param bool   $compact Whether to show a compact version.
 */
function saiap_render_trial_cta_card( $context = 'default', $compact = false ) {
	$scenario = saiap_get_user_scenario();

	// Don't show for users with access.
	if ( in_array( $scenario, array( 'active_trial', 'paid' ), true ) ) {
		return;
	}

	// For expired trial, show paywall instead.
	if ( 'expired_trial' === $scenario ) {
		saiap_render_expired_trial_paywall();
		return;
	}

	$class = $compact ? 'saiap-trial-cta-card saiap-trial-cta-card--compact' : 'saiap-trial-cta-card';

	// Customize messaging based on context.
	$headline    = __( 'Unlock Automated Publishing', 'clearpost-simple-ai-auto-post' );
	$description = __( 'Start your free trial to get SEO-driven content on autopilot.', 'clearpost-simple-ai-auto-post' );

	switch ( $context ) {
		case 'generate':
			$headline    = __( 'Generate Smarter with Trial', 'clearpost-simple-ai-auto-post' );
			$description = __( 'Let AI research keywords and generate posts that rank.', 'clearpost-simple-ai-auto-post' );
			break;

		case 'context':
			$headline    = __( 'Start Trial to Unlock Site Context', 'clearpost-simple-ai-auto-post' );
			$description = __( 'Let ClearPost learn your site\'s style, keywords, and audience.', 'clearpost-simple-ai-auto-post' );
			break;

		case 'dashboard':
			$headline    = __( 'Start Trial to Unlock Your Content Command Center', 'clearpost-simple-ai-auto-post' );
			$description = __( 'See your 30-day content calendar, SEO keywords, and autopilot controls.', 'clearpost-simple-ai-auto-post' );
			break;

		case 'editor':
			$headline    = __( 'Unlock AI Editing', 'clearpost-simple-ai-auto-post' );
			$description = __( 'Get intelligent editing suggestions powered by your site context.', 'clearpost-simple-ai-auto-post' );
			break;
	}

	?>
	<div class="<?php echo esc_attr( $class ); ?>">
		<?php if ( ! $compact ) : ?>
			<span class="dashicons dashicons-superhero-alt saiap-trial-cta-card__icon"></span>
		<?php endif; ?>
		<div class="saiap-trial-cta-card__content">
			<h4 class="saiap-trial-cta-card__headline"><?php echo esc_html( $headline ); ?></h4>
			<p class="saiap-trial-cta-card__description"><?php echo esc_html( $description ); ?></p>
		</div>
		<button type="button" class="button button-primary saiap-start-trial-btn">
			<?php esc_html_e( 'Start Free Trial', 'clearpost-simple-ai-auto-post' ); ?>
		</button>
	</div>
	<?php
}

