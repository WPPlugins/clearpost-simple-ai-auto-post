<?php
/**
 * Onboarding state.
 *
 * WHAT USED TO BE HERE: a 969-line onboarding checklist feature, in five
 * renderers plus their predicates, their dismiss AJAX handler and their asset
 * enqueue. Every route into it was gone. saiap_onboarding_init() had a branch
 * per user scenario and every branch was a comment; the only add_action left
 * pointed at a renderer that was commented out too. Nothing in the plugin, the
 * theme or the premium backend called any renderer, and no markup anywhere else
 * carried #saiap-onboarding-checklist, .saiap-step or .saiap-progress-fill, so
 * assets/js/onboarding.js and assets/css/onboarding.css were being enqueued on
 * every plugin admin page to animate elements that were never drawn. Removed on
 * 2026-09-24. Nothing in it was dangerous if revived: every renderer escaped its
 * output and the dismiss handler was nonce-checked and manage_options-gated.
 *
 * Both asset files are left on disk, unreferenced. assets/css/** is another
 * agent's file this session.
 *
 * WHAT IS LEFT is the two functions the rest of the plugin actually calls.
 * saiap_premium_onboarding_mark_step_complete() went on 2026-11-13 (J28): it
 * only wrote options nothing read; uninstall.php still deletes them.
 * The register said all 969 lines were dead; deleting the file on that reading
 * would have fataled the dashboard, which calls
 * saiap_trial_onboarding_step_complete() twice per render.
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Check if a trial onboarding step is complete.
 *
 * For trial users, the premium backend handles site analysis and strategy creation
 * via the automated setup process. Since there's no callback from the backend,
 * we infer completion of earlier steps from calendar items existing (the final output).
 *
 * @param string $step Step key: 'site_analyzed', 'strategy_created', 'first_post_generated'.
 * @return bool
 */
function saiap_trial_onboarding_step_complete( $step ) {
	switch ( $step ) {
		case 'site_analyzed':
			// For paid users: check if site context has been updated locally.
			$context_last_updated = (int) get_option( 'saiap_context_last_updated', 0 );
			if ( $context_last_updated > 0 ) {
				return true;
			}

			// For trial users: if calendar items exist, the backend completed
			// the entire setup (including site analysis).
			if ( function_exists( 'saiap_calendar_items_exist' ) && saiap_calendar_items_exist() ) {
				return true;
			}

			return false;

		case 'strategy_created':
			// For paid users: check context timestamp with 60+ seconds elapsed.
			$context_updated = (int) get_option( 'saiap_context_last_updated', 0 );
			if ( $context_updated > 0 && ( time() - $context_updated ) > 60 ) {
				return true;
			}

			// For trial users: if calendar items exist, the backend completed
			// the entire setup (including strategy/keyword research).
			if ( function_exists( 'saiap_calendar_items_exist' ) && saiap_calendar_items_exist() ) {
				return true;
			}

			return false;

		case 'first_post_generated':
			// Check if any post has been generated during the trial.
			$trial_started = get_option( 'saiap_trial_started_at', '' );
			if ( empty( $trial_started ) ) {
				return false;
			}
			$count = saiap_get_generated_posts_count( $trial_started );
			return $count > 0;

		default:
			return false;
	}
}

/**
 * Check if user has an active trial.
 *
 * @return bool
 */
function saiap_has_active_trial() {
	if ( ! function_exists( 'saiap_get_user_scenario' ) ) {
		return false;
	}
	return 'active_trial' === saiap_get_user_scenario();
}
