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
 * Save license key from form submission and auto-trigger setup if needed.
 *
 * When a valid license key is entered:
 * - If trial was started via website with wizard data → auto-trigger setup with that data
 * - If trial was started via plugin → use existing plugin wizard data or prompt for it
 * - License key entry is the universal trigger for automated setup
 */
function saiap_save_license() {
	// Check user capabilities.
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Insufficient permissions' );
		return;
	}

	// Verify nonce from POST request.
	if ( ! isset( $_POST['saiap_license_form_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['saiap_license_form_nonce'] ) ), 'saiap_save_license_action' ) ) {
		wp_send_json_error( 'Invalid nonce verification' );
		return;
	}

	// Get existing license key to detect if this is a new activation.
	$previous_license_key = get_option( 'saiap_license_key', '' );

	// Sanitize and save the new license key.
	$license_key = isset( $_POST['saiap_license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['saiap_license_key'] ) ) : '';
	update_option( 'saiap_license_key', $license_key );

	// Validate using premium access validation (includes trial info with source and wizard_data).
	$validation_result = saiap_validate_premium_access();

	// Handle WP_Error.
	if ( is_wp_error( $validation_result ) ) {
		wp_send_json_error(
			array(
				'message'    => $validation_result->get_error_message(),
				'error_code' => $validation_result->get_error_code(),
			)
		);
		return;
	}

	// Check if validation was successful.
	$is_valid = isset( $validation_result['isValid'] ) && $validation_result['isValid'];

	// If valid AND this is a new license key activation, trigger automated setup.
	$is_new_activation   = empty( $previous_license_key ) && ! empty( $license_key );
	$setup_already_run   = ! empty( get_option( 'saiap_setup_triggered_at', 0 ) );
	$should_trigger_setup = $is_valid && $is_new_activation && ! $setup_already_run;

	// Track license activation with time from signup (for web-started trials).
	if ( $is_valid && $is_new_activation ) {
		$source     = get_option( 'saiap_trial_source', 'plugin' );
		$started_at = isset( $validation_result['trial']['started_at'] ) ? $validation_result['trial']['started_at'] : null;

		$time_to_activation_minutes = null;
		if ( $started_at ) {
			$signup_time    = strtotime( $started_at );
			$activation_time = time();
			if ( $signup_time > 0 ) {
				$time_to_activation_minutes = round( ( $activation_time - $signup_time ) / 60 );
			}
		}

		saiap_track_event(
			'license_activated',
			array(
				'source'                     => $source,
				'time_to_activation_minutes' => $time_to_activation_minutes,
			)
		);
	}

	$context_loaded  = false;
	$setup_triggered = false;
	$setup_refusal   = '';

	if ( $should_trigger_setup ) {
		// First, try to load pre-generated context from website checkout flow.
		$context_loaded = saiap_load_pregenerated_context();

		if ( ! $context_loaded ) {
			// No pre-generated context, fall back to triggering setup.
			$source          = get_option( 'saiap_trial_source', 'plugin' );
			$web_wizard_data = get_option( 'saiap_web_wizard_data', null );
			$plugin_wizard_data = get_option( 'saiap_onboarding_wizard_data', null );

			// The wizard data to send, if any. Without any, setup starts anyway and the
			// agent asks what it needs in the chat (N2, Christian 2026-11-12: "No, no old form").
			$trigger_wizard_data = null;
			if ( 'website' === $source && ! empty( $web_wizard_data ) ) {
				$trigger_wizard_data = $web_wizard_data;
			} elseif ( ! empty( $plugin_wizard_data ) ) {
				$trigger_wizard_data = $plugin_wizard_data;
			}

			$result = saiap_trigger_automated_setup( $trigger_wizard_data );
			if ( saiap_setup_trigger_ok( $result ) ) {
				saiap_setup_trigger_mark_started();
				$setup_triggered = true;
			} else {
				// The license saved, the service said no to setup: its own
				// reason rides back for the notice, and nothing is marked as started.
				$setup_refusal = saiap_setup_trigger_refusal_reason( $result );
			}
		} else {
			// Pre-generated context was loaded, mark setup as done: through the
			// helper, so an earlier recorded refusal is cleared with the mark.
			saiap_setup_trigger_mark_started();
		}
	}

	// The notice the license form shows when setup was refused: the service's own
	// reason inside one sentence, so the alert alone tells the whole story.
	$setup_refused_notice = $setup_refusal
		? sprintf(
			/* translators: %s: the reason the service refused to start setup, in its own words. */
			__( 'Your license key saved, but setup did not start: %s', 'clearpost-simple-ai-auto-post' ),
			$setup_refusal
		)
		: '';

	wp_send_json_success(
		array(
			'message'         => 'License key settings updated.',
			'validation'      => $validation_result,
			'context_loaded'  => $context_loaded,
			'setup_triggered' => $setup_triggered,
			'setup_refused'   => $setup_refused_notice,
		)
	);
}
add_action( 'wp_ajax_saiap_save_license', 'saiap_save_license' );

/**
 * Check for and load pre-generated site context from checkout flow
 *
 * Called after license validation to see if the user went through the website
 * checkout flow which pre-generates site context during Stripe checkout.
 *
 * @return bool True if context was loaded, false otherwise
 */
function saiap_load_pregenerated_context() {
	// Don't overwrite existing context.
	$existing_context = get_option( 'saiap_context_last_updated', 0 );
	if ( $existing_context > 0 ) {
		return false;
	}

	$domain = saiap_get_server_host();

	// Call the activation status endpoint.
	$response = wp_remote_get(
		SAIAP_PREMIUM_API_URL . '/api/activation-status/domain?' . http_build_query( array( 'domain' => $domain ) ),
		array(
			'headers' => array( 'Content-Type' => 'application/json' ),
			'timeout' => 15,
		)
	);

	if ( is_wp_error( $response ) ) {
		// Network error - silently fail, user can generate context manually.
		return false;
	}

	$status_code = wp_remote_retrieve_response_code( $response );
	if ( 404 === $status_code ) {
		// No pre-generated context exists for this domain.
		return false;
	}

	if ( 200 !== $status_code ) {
		// Other error - silently fail.
		return false;
	}

	$data = json_decode( wp_remote_retrieve_body( $response ), true );

	$status = isset( $data['status'] ) ? $data['status'] : '';
	if ( empty( $data ) || 'complete' !== $status ) {
		// Context not ready or failed.
		return false;
	}

	// Store the pre-generated site context.
	if ( ! empty( $data['siteContext'] ) ) {
		update_option( 'saiap_site_context', $data['siteContext'] );
		update_option( 'saiap_context_last_updated', time() );
		update_option( 'saiap_context_auto_loaded', true );

		// Also cache it for display.
		update_option( 'saiap_context_cache', $data['siteContext'] );

		return true;
	}

	return false;
}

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
		SAIAP_PREMIUM_API_URL . '/api/validate',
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
	// Z5. /api/validate answers true only for a live paid subscription, so a trial status left over from before she
	// paid is stale: clear it here, or every scenario-gated screen keeps offering her the trial she already bought.
	if ( is_array( $result ) && ! empty( $result['isValid'] ) && get_option( 'saiap_license_key' ) === $license_key
		&& 'none' !== get_option( 'saiap_trial_status', 'none' ) ) {
		update_option( 'saiap_trial_status', 'none' );
	}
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
 * The trial-ended offer: the chat's own invite card (cp-invite,
 * agent-surface.css), the same card the Home tab pitches the trial from — the
 * pitch column on the left, the steps panel on #FCFCFD on the right.
 *
 * This is the screen at the moment they decide whether to pay, and until the
 * 3.0 restyle it had no offer on it at all: an expired trial still holds a
 * licence key, so every branch above it was skipped and the tab rendered as
 * licence management for a subscription that never existed.
 *
 * The heading states what subscribing does, not the end of the trial: the
 * eyebrow pill says the day it ended, and a screen should say that once. What
 * subscribing does is said once too, in the steps panel's timeline — the same
 * key starts working again (nothing new to paste), new posts start landing
 * again on the next hourly cycle, the results start building again — so the
 * card under it only says what the key in the box is.
 *
 * NO PRICE IS PRINTED HERE ON PURPOSE. The amount lives in Stripe, reached
 * through saiap_get_checkout_url(), which is the same route the no-trial and
 * active-trial branches use, and the label beside the button comes from
 * saiap_plan_price_label(), the same helper the Home invite uses. A number
 * copied into PHP would drift from the one the customer is actually charged,
 * and the checkout page is one click away. The headline is different in kind:
 * it leads with the plan's own numbers — the click and revenue projections
 * the trial-ending email leads with (Christian, 2026-11-10: "keep it about
 * results") — read live from the thread, never copied into PHP.
 */
/**
 * The plan's own numbers for the trial-ended offer: the newest 'projection'
 * entry from the same thread the chat reads. Christian, 2026-11-10: the
 * offer leads with results — the click and revenue projections the plan
 * made — never with "publishing". Read live with a short timeout and
 * cached (an hour when found, five minutes when not), so a down backend
 * never holds the tab and no number is ever copied into the markup by hand.
 *
 * @return array|null The newest projection entry, or null when the thread is
 *                    unreachable or carries no projection.
 */
function saiap_premium_plan_lead() {
	$cached = get_transient( 'saiap_premium_plan_lead' );
	if ( false !== $cached ) {
		return ( is_array( $cached ) && ! empty( $cached ) ) ? $cached : null;
	}
	$entry  = null;
	$result = saiap_agent_api( 'GET', 'thread', array(), null, array(), 3 );
	if ( 200 === $result['status'] && ! empty( $result['body']['entries'] ) && is_array( $result['body']['entries'] ) ) {
		foreach ( $result['body']['entries'] as $candidate ) {
			if ( is_array( $candidate ) && isset( $candidate['kind'] ) && 'projection' === $candidate['kind'] ) {
				$entry = $candidate; // A re-plan supersedes the first: the newest wins.
			}
		}
	}
	set_transient( 'saiap_premium_plan_lead', $entry ? $entry : array(), $entry ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
	return $entry;
}

function saiap_render_premium_expired_offer() {
	$expires_at = saiap_get_trial_expires_at();
	$ended_on   = $expires_at ? date_i18n( get_option( 'date_format' ), strtotime( $expires_at ) ) : '';
	$ended_day  = $expires_at ? wp_date( 'M j', strtotime( $expires_at ) ) : '';
	$price      = saiap_plan_price_label();

	// The lead, in the trial-ending email's order: dollars first (the money
	// the projected clicks could turn into), clicks when the dollars are not
	// a whole customer, a plain results line when the thread carries no
	// numbers. The email's rules hold here too: a low under 1 reads "up to",
	// and every figure is what the plan could bring, never what she has.
	$lead    = saiap_premium_plan_lead();
	$clicks  = null;
	$dollars = null;
	$whole   = false;
	// No Search Console and no outside estimate (N11): the plan started from 0 and its figures come from the search
	// volumes of its keywords, so the fine print must not call them "your own numbers".
	$from_volumes = is_array( $lead ) && isset( $lead['estimate_from'] ) && 'volumes' === $lead['estimate_from'];
	if ( is_array( $lead ) ) {
		$added = ( isset( $lead['projection']['added'] ) && is_array( $lead['projection']['added'] ) ) ? $lead['projection']['added'] : null;
		if ( $added && isset( $added['low'], $added['high'] ) && (float) $added['high'] >= 1 ) {
			$clicks = array( (float) $added['low'], (float) $added['high'] );
		}
		$d           = ( isset( $lead['dollars'] ) && is_array( $lead['dollars'] ) ) ? $lead['dollars'] : null;
		$customers   = ( $d && isset( $d['customers'] ) && is_array( $d['customers'] ) ) ? $d['customers'] : null;
		$first_sales = ( $d && isset( $d['first_orders'] ) && is_array( $d['first_orders'] ) ) ? $d['first_orders'] : null;
		if ( $customers && $first_sales && isset( $customers['high'], $first_sales['high'] ) && (float) $customers['high'] >= 1 && (float) $first_sales['high'] >= 1 ) {
			$dollars = array( (float) $first_sales['low'], (float) $first_sales['high'] );
			$whole   = isset( $customers['low'], $first_sales['low'] ) && (float) $customers['low'] >= 1 && (float) $first_sales['low'] >= 1;
		}
	}
	?>
	<section class="cp-agent cp-agent--solo saiap-premium-invite" style="grid-template-rows:auto">
		<div class="cp-invite">
			<div class="cp-invite__pitch">
				<div class="cp-invite__eyebrow">
					<?php saiap_render_agent_mark(); ?>
					<b style="color:var(--cp-text)"><?php esc_html_e( 'ClearPost', 'clearpost-simple-ai-auto-post' ); ?></b>
					<?php if ( $ended_day ) : ?>
						<span class="cp-pill" role="status">
							<?php
							printf(
								/* translators: %s: the day the trial ended, e.g. Oct 1. */
								esc_html__( 'Trial ended %s', 'clearpost-simple-ai-auto-post' ),
								esc_html( $ended_day )
							);
							?>
						</span>
					<?php endif; ?>
				</div>
				<?php if ( $dollars ) : ?>
					<h2>
						<?php
						if ( $whole ) {
							printf(
								/* translators: 1: low end of the dollar range the plan projected, e.g. 580, 2: high end, e.g. 1,340 */
								esc_html__( '$%1$s to $%2$s a month', 'clearpost-simple-ai-auto-post' ),
								esc_html( number_format_i18n( $dollars[0] ) ),
								esc_html( number_format_i18n( $dollars[1] ) )
							);
						} else {
							printf(
								/* translators: %s: a dollar amount the plan projected, e.g. $1,340 */
								esc_html__( 'Up to $%s a month', 'clearpost-simple-ai-auto-post' ),
								esc_html( number_format_i18n( $dollars[1] ) )
							);
						}
						?>
						<br><?php esc_html_e( 'in new customers ahead.', 'clearpost-simple-ai-auto-post' ); ?>
					</h2>
				<?php elseif ( $clicks ) : ?>
					<h2>
						<?php
						if ( $clicks[0] >= 1 ) {
							printf(
								/* translators: 1: low end of the clicks range the plan projected, e.g. 456, 2: high end, e.g. 1,046 */
								esc_html__( '%1$s to %2$s more clicks a month ahead.', 'clearpost-simple-ai-auto-post' ),
								esc_html( number_format_i18n( $clicks[0] ) ),
								esc_html( number_format_i18n( $clicks[1] ) )
							);
						} else {
							printf(
								/* translators: %s: a clicks count the plan projected, e.g. 1,046 */
								esc_html__( 'Up to %s more clicks a month ahead.', 'clearpost-simple-ai-auto-post' ),
								esc_html( number_format_i18n( $clicks[1] ) )
							);
						}
						?>
					</h2>
				<?php else : ?>
					<h2><?php esc_html_e( 'Your results are paused,', 'clearpost-simple-ai-auto-post' ); ?><br><?php esc_html_e( 'not gone.', 'clearpost-simple-ai-auto-post' ); ?></h2>
				<?php endif; ?>
				<p class="cp-invite__lede">
					<?php if ( $dollars && $clicks ) : ?>
						<?php
						printf(
							/* translators: 1: low end of the clicks range the plan projected, e.g. 456, 2: high end, e.g. 1,046 */
							esc_html__( 'The plan projects %1$s to %2$s more clicks a month from Google.', 'clearpost-simple-ai-auto-post' ),
							esc_html( number_format_i18n( $clicks[0] ) ),
							esc_html( number_format_i18n( $clicks[1] ) )
						);
						?>
					<?php endif; ?>
					<?php if ( $ended_on ) : ?>
						<?php
						printf(
							/* translators: %s: the date the trial ended */
							esc_html__( 'ClearPost stopped planning and writing on %s. Everything it published before then is still on your site, and nothing was removed.', 'clearpost-simple-ai-auto-post' ),
							esc_html( $ended_on )
						);
						?>
					<?php else : ?>
						<?php esc_html_e( 'ClearPost has stopped planning and writing. Everything it published during the trial is still on your site, and nothing was removed.', 'clearpost-simple-ai-auto-post' ); ?>
					<?php endif; ?>
				</p>
				<ul class="cp-list">
					<li>
						<?php saiap_render_settings_icon( 'check' ); ?>
						<span><?php esc_html_e( 'The content calendar is planned again, and posts are written and delivered into WordPress on the schedule you set.', 'clearpost-simple-ai-auto-post' ); ?></span>
					</li>
					<li>
						<?php saiap_render_settings_icon( 'check' ); ?>
						<span><?php esc_html_e( 'Rank tracking and the Search Console report start updating again, so you can see which posts are earning clicks.', 'clearpost-simple-ai-auto-post' ); ?></span>
					</li>
					<li>
						<?php saiap_render_settings_icon( 'check' ); ?>
						<span><?php esc_html_e( 'Edit with AI, and the site context your posts are written from, come back.', 'clearpost-simple-ai-auto-post' ); ?></span>
					</li>
				</ul>
				<div class="cp-invite__cta">
					<a href="<?php echo esc_url( saiap_get_checkout_url() ); ?>" class="cp-btn cp-btn--primary cp-btn--lg" target="_blank" rel="noopener" data-saiap-upgrade="premium_tab_expired">
						<?php esc_html_e( 'Subscribe now', 'clearpost-simple-ai-auto-post' ); ?>
					</a>
					<span class="cp-invite__price">
						<b>
							<?php if ( '' !== $price ) : ?>
								<?php
								printf(
									/* translators: %s: the plan's monthly price, such as $99 */
									esc_html__( '%s a month to continue, cancel any time', 'clearpost-simple-ai-auto-post' ),
									esc_html( $price )
								);
								?>
							<?php else : ?>
								<?php esc_html_e( 'subscribe to continue, cancel any time', 'clearpost-simple-ai-auto-post' ); ?>
							<?php endif; ?>
						</b>
					</span>
				</div>
				<?php if ( ( $dollars || $clicks ) && $from_volumes ) : ?>
					<div class="cp-invite__fine"><?php esc_html_e( 'Click and dollar figures are estimates from the search volumes of the plan\'s keywords, starting from 0 because your traffic was not measured. They are what it could bring, not results, and Search Console replaces them with your real numbers once connected.', 'clearpost-simple-ai-auto-post' ); ?></div>
				<?php elseif ( $dollars || $clicks ) : ?>
					<div class="cp-invite__fine"><?php esc_html_e( 'Click and dollar figures are projections from the plan and your own numbers. They show what it could bring, not results.', 'clearpost-simple-ai-auto-post' ); ?></div>
				<?php endif; ?>
				<div class="cp-invite__fine"><?php esc_html_e( 'The plan and its monthly price are shown on the checkout page before anything is charged.', 'clearpost-simple-ai-auto-post' ); ?></div>
				<div class="cp-invite__fine"><?php esc_html_e( 'Prefer to keep generating posts by hand? Add your own API keys under Settings and use the Write a post tab.', 'clearpost-simple-ai-auto-post' ); ?></div>
			</div>
			<div class="cp-invite__steps">
				<h4><?php esc_html_e( 'When you subscribe', 'clearpost-simple-ai-auto-post' ); ?></h4>
				<ol class="cp-tl">
					<li>
						<span class="cp-tl__n" aria-hidden="true">1</span>
						<div>
							<div class="cp-tl__t"><?php esc_html_e( 'Your key starts working again', 'clearpost-simple-ai-auto-post' ); ?></div>
							<div class="cp-tl__d"><?php esc_html_e( 'There is nothing new to paste. The trial key saved on this screen starts working again when your subscription does.', 'clearpost-simple-ai-auto-post' ); ?></div>
						</div>
					</li>
					<li>
						<span class="cp-tl__n" aria-hidden="true">2</span>
						<div>
							<div class="cp-tl__t"><?php esc_html_e( 'New posts start landing again', 'clearpost-simple-ai-auto-post' ); ?></div>
							<div class="cp-tl__d"><?php esc_html_e( 'Nothing to restart: planned posts are written and delivered again on the schedule you set, starting on the next hourly cycle.', 'clearpost-simple-ai-auto-post' ); ?></div>
						</div>
					</li>
					<li>
						<span class="cp-tl__n" aria-hidden="true">3</span>
						<div>
							<div class="cp-tl__t"><?php esc_html_e( 'Your results start building again', 'clearpost-simple-ai-auto-post' ); ?></div>
							<div class="cp-tl__d"><?php esc_html_e( 'Everything already on your site stays there, and the plan that was written continues toward the clicks it projects.', 'clearpost-simple-ai-auto-post' ); ?></div>
						</div>
					</li>
				</ol>
			</div>
		</div>
	</section>
	<?php
}

/**
 * A pitch line without the leading check mark its words carry: the list draws the chat's own check icon (N41).
 *
 * @param string $line The translated line.
 * @return string
 */
function saiap_premium_pitch_line( $line ) {
	return preg_replace( '/^\x{2713}\s*/u', '', (string) $line );
}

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
			'has_license' => ! empty( $license_key ) ? 'yes' : 'no',
		)
	);

	$scenario = saiap_get_user_scenario();

	// The column is Settings' own (cp-set, 900px); the cards inside it are the
	// chat's, not the Settings groups: the offer is the chat's invite
	// (cp-invite) and licence management is the chat rail's card
	// (cp-card, cp-field), all from agent-surface.css.
	?>
	<div class="cp-set">
	<?php
	// Show trial CTA for eligible users.
	if ( in_array( $scenario, array( 'no_trial_no_keys', 'no_trial_has_keys' ), true ) ) {
		?>
		<div class="cp-grp">
			<div class="cp-grp__h">
				<h3><?php esc_html_e( 'Try ClearPost Premium Free for 7 Days', 'clearpost-simple-ai-auto-post' ); ?></h3>
				<p><?php esc_html_e( 'Experience the full power of automated SEO-driven publishing. No credit card required.', 'clearpost-simple-ai-auto-post' ); ?></p>
			</div>
			<div class="saiap-premium-cta">
				<button type="button" class="cp-btn cp-btn--primary cp-btn--lg saiap-start-trial-btn">
					<?php esc_html_e( 'Start Free Trial', 'clearpost-simple-ai-auto-post' ); ?>
				</button>
			</div>
		</div>
		<p class="saiap-premium-or"><?php esc_html_e( 'Already have a license key?', 'clearpost-simple-ai-auto-post' ); ?></p>
		<?php
	} elseif ( 'active_trial' === $scenario ) {
		$total_days  = saiap_get_trial_total_days();
		$current_day = saiap_get_trial_current_day();
		$days_left   = saiap_get_trial_days_remaining();
		$price       = saiap_plan_price_label();
		?>
		<section class="cp-agent cp-agent--solo saiap-premium-invite saiap-premium-invite--solo" style="grid-template-rows:auto">
			<div class="cp-invite">
				<div class="cp-invite__pitch">
					<div class="cp-invite__eyebrow">
						<?php saiap_render_agent_mark(); ?>
						<b style="color:var(--cp-text)"><?php esc_html_e( 'ClearPost', 'clearpost-simple-ai-auto-post' ); ?></b>
						<span class="cp-pill" role="status">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: number of days left in the trial. */
									_n( 'Trial: %d day left', 'Trial: %d days left', absint( $days_left ), 'clearpost-simple-ai-auto-post' ),
									absint( $days_left )
								)
							);
							?>
						</span>
					</div>
					<h2><?php esc_html_e( 'Enjoying ClearPost? Subscribe to continue after your trial ends.', 'clearpost-simple-ai-auto-post' ); ?></h2>
					<p class="cp-invite__lede">
						<?php
						printf(
							/* translators: %1$d: current day, %2$d: total days */
							esc_html__( 'Trial: Day %1$d of %2$d', 'clearpost-simple-ai-auto-post' ),
							absint( $current_day ),
							absint( $total_days )
						);
						?>
					</p>
					<div class="cp-invite__cta">
						<a href="<?php echo esc_url( saiap_get_checkout_url() ); ?>" class="cp-btn cp-btn--primary cp-btn--lg" target="_blank" rel="noopener" data-saiap-upgrade="premium_tab_trial">
							<?php esc_html_e( 'Subscribe now', 'clearpost-simple-ai-auto-post' ); ?>
						</a>
						<span class="cp-invite__price">
							<b>
								<?php if ( '' !== $price ) : ?>
									<?php
									printf(
										/* translators: %s: the plan's monthly price, such as $99 */
										esc_html__( '%s a month to continue, cancel any time', 'clearpost-simple-ai-auto-post' ),
										esc_html( $price )
									);
									?>
								<?php else : ?>
									<?php esc_html_e( 'subscribe to continue, cancel any time', 'clearpost-simple-ai-auto-post' ); ?>
								<?php endif; ?>
							</b>
						</span>
					</div>
				</div>
			</div>
		</section>
		<?php
	} elseif ( 'expired_trial' === $scenario ) {
		saiap_render_premium_expired_offer();
	}
	?>
	<?php if ( empty( $license_key ) ) : ?>
		<?php // N41: the chat's invite card, as the trial-ended view above uses it. The words are Christian's (J17), kept exactly. ?>
		<section class="cp-agent cp-agent--solo saiap-premium-invite saiap-premium-invite--solo" style="grid-template-rows:auto">
			<div class="cp-invite">
				<div class="cp-invite__pitch">
					<div class="cp-invite__eyebrow">
						<?php saiap_render_agent_mark(); ?>
						<b style="color:var(--cp-text)"><?php esc_html_e( 'ClearPost', 'clearpost-simple-ai-auto-post' ); ?></b>
					</div>
					<h2><?php esc_html_e( 'Grow organic traffic on autopilot', 'clearpost-simple-ai-auto-post' ); ?></h2>
					<p class="cp-invite__lede"><?php esc_html_e( 'Finally get found on Google. Get recommended by ChatGPT. Get the content engine that runs while you sleep.', 'clearpost-simple-ai-auto-post' ); ?></p>
					<ul class="cp-list">
					<li>
						<?php saiap_render_settings_icon( 'check' ); ?>
						<span><?php echo esc_html( saiap_premium_pitch_line( __( '✓ Relax while your AI content engine pumps out content that drives organic traffic to your site.', 'clearpost-simple-ai-auto-post' ) ) ); ?></span>
					</li>
					<li>
						<?php saiap_render_settings_icon( 'check' ); ?>
						<span><?php echo esc_html( saiap_premium_pitch_line( __( '✓ Every post is written in your voice for the people who buy from you, aimed at the searches they really make.', 'clearpost-simple-ai-auto-post' ) ) ); ?></span>
					</li>
					<li>
						<?php saiap_render_settings_icon( 'check' ); ?>
						<span><?php echo esc_html( saiap_premium_pitch_line( __( '✓ ClearPost autonomously schedules and generates articles every day, then pings you to review and publish.', 'clearpost-simple-ai-auto-post' ) ) ); ?></span>
					</li>
					<li>
						<?php saiap_render_settings_icon( 'check' ); ?>
						<span><?php echo esc_html( saiap_premium_pitch_line( __( '✓ AI Chat-to-Edit: Just chat with the AI and watch it edit your posts in real time.', 'clearpost-simple-ai-auto-post' ) ) ); ?></span>
					</li>
					<li>
						<?php saiap_render_settings_icon( 'check' ); ?>
						<span><?php echo esc_html( saiap_premium_pitch_line( __( '✓ Auto Google Image Search: Our AI does a Google Image search for you, and suggests images for every post.', 'clearpost-simple-ai-auto-post' ) ) ); ?></span>
					</li>
					<li>
						<?php saiap_render_settings_icon( 'check' ); ?>
						<span><?php echo esc_html( saiap_premium_pitch_line( __( '✓ AI that lives in your site: ClearPost is WordPress-native, and always learning and getting smarter - so your content gets better and better over time.', 'clearpost-simple-ai-auto-post' ) ) ); ?></span>
					</li>
					<li>
						<?php saiap_render_settings_icon( 'check' ); ?>
						<span><?php echo esc_html( saiap_premium_pitch_line( __( '✓ Premium support', 'clearpost-simple-ai-auto-post' ) ) ); ?></span>
					</li>
					</ul>
					<div class="cp-invite__cta">
						<a href="https://clearpostplugin.com/" target="_blank" rel="noopener" class="cp-btn cp-btn--primary cp-btn--lg">
							<?php esc_html_e( 'Grow organic traffic on autopilot', 'clearpost-simple-ai-auto-post' ); ?>
						</a>
					</div>
				</div>
				<div class="cp-invite__steps">
					<h4><?php esc_html_e( 'What\'s blocking you now:', 'clearpost-simple-ai-auto-post' ); ?></h4>
					<ul class="cp-list saiap-premium-pitch__plain">
					<li><span><?php esc_html_e( 'Drafts stay unfinished because you\'re running the whole site.', 'clearpost-simple-ai-auto-post' ); ?></span></li>
					<li><span><?php esc_html_e( 'A couple of posts a month can\'t outrank sites that publish daily.', 'clearpost-simple-ai-auto-post' ); ?></span></li>
					<li><span><?php esc_html_e( 'Freelancers cost more than the revenue you\'re trying to earn.', 'clearpost-simple-ai-auto-post' ); ?></span></li>
					</ul>
					<p class="saiap-premium-pitch__p"><?php esc_html_e( 'Imagine the impact on your business when you start publishing great content every single day.', 'clearpost-simple-ai-auto-post' ); ?></p>
					<h4><?php esc_html_e( 'Picture your analytics one month from now:', 'clearpost-simple-ai-auto-post' ); ?></h4>
					<ul class="cp-list saiap-premium-pitch__plain">
					<li><span><?php esc_html_e( 'A fresh article goes live every single day.', 'clearpost-simple-ai-auto-post' ); ?></span></li>
					<li><span><?php esc_html_e( 'Search impressions climb, clicks follow, conversions roll in.', 'clearpost-simple-ai-auto-post' ); ?></span></li>
					<li><span><?php esc_html_e( 'Competitors wonder how you suddenly outpace their content teams.', 'clearpost-simple-ai-auto-post' ); ?></span></li>
					</ul>
					<p class="saiap-premium-pitch__p"><b><?php esc_html_e( 'That starts now.', 'clearpost-simple-ai-auto-post' ); ?></b></p>
				</div>
			</div>
		</section>
	<?php endif; ?>
	<h3 class="saiap-license-card__title"><?php esc_html_e( 'License Management', 'clearpost-simple-ai-auto-post' ); ?></h3>
	<div class="cp-card saiap-license-card">
		<?php if ( 'paid' === $scenario ) : ?>
			<?php
			$sub       = get_option( 'saiap_subscription', null );
			$paid_price = saiap_paid_price_label();
			?>
			<div class="cp-field">
				<div class="cp-field__label"><?php esc_html_e( 'Plan', 'clearpost-simple-ai-auto-post' ); ?></div>
				<div class="cp-field__value">
					<?php echo esc_html( saiap_plan_name() ); ?>
					<?php if ( '' !== $paid_price ) : ?>
						&middot; <?php echo esc_html( $paid_price ); ?>
					<?php endif; ?>
				</div>
			</div>
			<div class="cp-field">
				<div class="cp-field__label"><?php esc_html_e( 'Status', 'clearpost-simple-ai-auto-post' ); ?></div>
				<div class="cp-field__value">
					<span class="cp-pill cp-pill--green" role="status"><?php esc_html_e( 'Active', 'clearpost-simple-ai-auto-post' ); ?></span>
				</div>
			</div>
			<?php if ( is_array( $sub ) && ! empty( $sub['next_charge_at'] ) && strtotime( (string) $sub['next_charge_at'] ) ) : ?>
				<div class="cp-field">
					<div class="cp-field__label"><?php esc_html_e( 'Renewal', 'clearpost-simple-ai-auto-post' ); ?></div>
					<div class="cp-field__value">
						<?php
						printf(
							/* translators: %s: a date, such as Oct 29. */
							esc_html__( 'next charge %s', 'clearpost-simple-ai-auto-post' ),
							esc_html( wp_date( 'M j', strtotime( (string) $sub['next_charge_at'] ) ) )
						);
						?>
					</div>
				</div>
			<?php endif; ?>
		<?php endif; ?>
		<div class="cp-field">
			<div class="cp-field__label"><?php esc_html_e( 'License key', 'clearpost-simple-ai-auto-post' ); ?></div>
			<form id="saiap-license-form" class="cp-keyfield" method="post">
				<?php saiap_render_nonce_field(); ?>
				<?php wp_nonce_field( 'saiap_save_license_action', 'saiap_license_form_nonce' ); ?>
				<input
					type="text"
					id="saiap-license-key"
					name="license_key"
					aria-label="<?php esc_attr_e( 'License key', 'clearpost-simple-ai-auto-post' ); ?>"
					value="<?php echo esc_attr( $license_key ); ?>"
					<?php
					if ( ! empty( $license_key ) ) {
						echo 'readonly';}
					?>
				/>
				<?php // Checkout reuses the trial key (licenseService.ts createLicenseFromSession): clearing it on an expired trial would leave her paid with nothing to sync, so the button is not offered. ?>
				<?php if ( 'expired_trial' === $scenario ) : ?>
				<?php elseif ( ! empty( $license_key ) ) : ?>
					<button type="submit" name="saiap_clear_license" class="cp-btn" id="saiap-clear-license">
						<?php esc_html_e( 'Clear License Key', 'clearpost-simple-ai-auto-post' ); ?>
					</button>
				<?php else : ?>
					<button type="submit" name="saiap_activate_license" class="cp-btn cp-btn--primary" id="saiap-activate-license">
						<?php esc_html_e( 'Save License Key', 'clearpost-simple-ai-auto-post' ); ?>
					</button>
				<?php endif; ?>
			</form>
		</div>
		<?php if ( 'paid' !== $scenario ) : ?>
			<?php // A DEAD TRIAL KEY IS NOT A SAVED LICENCE. It is still in the box because clearing it is the customer's choice, but it stopped working when the trial ended, and a green tick over it was the plugin telling them they were covered. ?>
			<div class="cp-field">
				<div class="cp-field__label"><?php esc_html_e( 'Status', 'clearpost-simple-ai-auto-post' ); ?></div>
				<div class="cp-field__value">
					<?php if ( 'expired_trial' === $scenario ) : ?>
						<?php esc_html_e( 'This is your trial key.', 'clearpost-simple-ai-auto-post' ); ?>
					<?php elseif ( ! empty( $license_key ) ) : ?>
						<?php esc_html_e( 'License key saved.', 'clearpost-simple-ai-auto-post' ); ?>
					<?php else : ?>
						<?php esc_html_e( 'Enter your license key to activate premium features.', 'clearpost-simple-ai-auto-post' ); ?>
					<?php endif; ?>
				</div>
			</div>
		<?php endif; ?>
		<?php // THE SCENARIO, NOT THE KEY. An expired trial still holds a key, so gating on the key alone offered a customer who has never paid us instructions for cancelling a subscription they do not have. ?>
		<?php if ( 'paid' === $scenario ) : ?>
			<?php // N41: the same cancel row as Settings' Plan and billing (mock 7.8b), not "email support". ?>
			<div class="cp-field">
				<div class="cp-field__label"><?php esc_html_e( 'Cancel any time', 'clearpost-simple-ai-auto-post' ); ?></div>
				<div class="cp-field__value">
					<?php esc_html_e( "on Stripe's billing page, where you can also update your card. Everything published stays on your site.", 'clearpost-simple-ai-auto-post' ); ?>
					<a class="cp-btn" data-cp="btn" href="<?php echo esc_url( saiap_billing_portal_url() ); ?>" target="_blank" rel="noopener" style="display:flex;width:max-content;margin-top:8px"><?php esc_html_e( 'Cancel subscription', 'clearpost-simple-ai-auto-post' ); ?></a>
				</div>
			</div>
		<?php endif; ?>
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
	$domain      = saiap_get_server_host();

	$response = wp_remote_post(
		SAIAP_PREMIUM_API_URL . '/api/generate',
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
			'timeout' => 360,
		)
	);

	if ( is_wp_error( $response ) ) {
		throw new Exception( esc_html( $response->get_error_message() ) );
	}

	$body = wp_remote_retrieve_body( $response );
	$data = json_decode( $body, true );

	$refusal = saiap_usage_refusal( $data );
	if ( $refusal ) {
		$e          = new SAIAP_Usage_Exhausted( $refusal['message'] );
		$e->upgrade = $refusal['upgrade'];
		throw $e;
	}
	if ( ! $data || isset( $data['error'] ) ) {
		throw new Exception( isset( $data['error'] ) ? esc_html( $data['error'] ) : 'Invalid response from premium API' );
	}

	return $data;
}
