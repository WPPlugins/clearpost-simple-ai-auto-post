<?php
/**
 * Trial Setup Stream
 *
 * During automated setup (5–10 min Opus strategy session), replace the static
 * spinner with a live narration view driven by an SSE stream from the
 * premium backend. The model's tokens stream in, tool calls render as cards,
 * and the user confirms the plan before the first post is generated.
 *
 * Part of FEAT-ChatDrivenSetup.
 *
 * @package Simple_Ai_Auto_Post
 * @since 2.8.0
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Return the license or trial key for this install, mirroring the SEO agent
 * chat helper so both modules stay aligned.
 */
function saiap_setup_stream_get_license_key() {
	$key = get_option( 'saiap_license_key', '' );
	if ( empty( $key ) ) {
		$key = get_option( 'saiap_trial_license_key', '' );
	}
	return $key;
}

/**
 * Whether the Dashboard shows the chat: setup is over and this site has a
 * live trial, a paid licence, or a trial that ended. The chat is the setup
 * stream, still mounted, replaying what ClearPost did. After the trial it is
 * read-only (see saiap_dashboard_chat_read_only()). A locked install has no
 * history to ask the backend for.
 *
 * @return bool
 */
function saiap_dashboard_chat_enabled() {
	if ( ! function_exists( 'saiap_get_dashboard_content_variant' ) ) {
		return false;
	}
	return in_array( saiap_get_dashboard_content_variant(), array( 'trial_active', 'paid', 'trial_expired' ), true );
}

/**
 * The trial ended: the chat stays readable, with no buttons (mock T307).
 *
 * @return bool
 */
function saiap_dashboard_chat_read_only() {
	return function_exists( 'saiap_get_dashboard_content_variant' )
		&& 'trial_expired' === saiap_get_dashboard_content_variant();
}

/**
 * Enqueue setup stream assets on the ClearPost dashboard page.
 *
 * Enqueues when a trial/license is present AND either setup is in progress
 * (the live narration) or setup is over (the same view, as the Dashboard chat).
 *
 * @param string $hook The current admin page hook.
 */
function saiap_enqueue_setup_stream( $hook ) {
	if ( 'toplevel_page_saiap' !== $hook ) {
		return;
	}

	if ( ! saiap_is_setup_in_progress() && ! saiap_dashboard_chat_enabled() ) {
		return;
	}

	$license_key = saiap_setup_stream_get_license_key();
	if ( empty( $license_key ) ) {
		return;
	}

	$plugin_dir = plugin_dir_path( dirname( __FILE__ ) );
	$plugin_url = plugin_dir_url( dirname( __FILE__ ) );

	$bundle_path = $plugin_dir . 'assets/js/dist/setup-stream.bundle.js';
	$css_path    = $plugin_dir . 'assets/css/setup-stream.css';

	if ( file_exists( $css_path ) ) {
		wp_enqueue_style(
			'saiap-setup-stream',
			$plugin_url . 'assets/css/setup-stream.css',
			array( 'saiap-design-system' ),
			filemtime( $css_path )
		);
	}

	if ( ! file_exists( $bundle_path ) ) {
		return;
	}

	wp_enqueue_script(
		'saiap-setup-stream',
		$plugin_url . 'assets/js/dist/setup-stream.bundle.js',
		array( 'wp-element', 'jquery' ),
		filemtime( $bundle_path ),
		true
	);

	// Browser-facing URLs need localhost, not host.docker.internal (which only resolves inside Docker).
	$browser_api_base = defined( 'SAIAP_PREMIUM_API_URL' )
		? str_replace( 'host.docker.internal', 'localhost', SAIAP_PREMIUM_API_URL )
		: '';

	wp_localize_script(
		'saiap-setup-stream',
		'saiapSetupStream',
		array(
			'ajaxurl'     => admin_url( 'admin-ajax.php' ),
			'nonce'       => wp_create_nonce( 'saiap_setup_stream' ),
			'apiBase'     => $browser_api_base,
			'domain'      => saiap_get_server_host(),
			// The site's front end, for links to a post the agent made (View).
			'homeUrl'     => home_url( '/' ),
			// Connecting Search Console from the chat (the estimate card's "Connect, 30 seconds", mock 2.7): the same
			// OAuth start as Settings, back to the Dashboard.
			'gscConnectUrl' => $browser_api_base ? $browser_api_base . '/api/gsc/oauth/start?' . http_build_query(
				array(
					'domain'     => saiap_get_server_host(),
					'return_url' => admin_url( 'admin.php?page=saiap&tab=home' ),
				)
			) : '',
			// The silent-stream timeout counts from here: ten minutes from the
			// moment setup was triggered.
			'setupTriggeredAt'    => (int) get_option( 'saiap_setup_triggered_at', 0 ),
			'setupTimeoutMinutes' => 10,
			// The Dashboard chat. When this user last opened it (0 = never), so
			// the chat can mark what is new since. The Site Agent's stored work
			// is read through the Work tab's own proxy, with its nonce.
			'lastSeen'    => saiap_chat_visit_last_seen(),
			// The tabs changed with this update: the chat says what moved where, this visit only (mock 7.7).
			// `all` (an update from before 2.0.94) or `home` (only Home and Calendar are news); an older `1` is `all`.
			'tabsChanged' => (string) get_option( 'saiap_tabs_changed_note', '' ),
			'feedNonce'   => wp_create_nonce( 'saiap_work_feed' ),
			// "Try again now" on the agent's card when setup stopped (#104 round 30, mock 6.1) starts setup again.
			'trialNonce'  => wp_create_nonce( 'saiap_trial_nonce' ),
			// "Update your card" on the failed-renewal note opens the same billing page as Settings (D43).
			'billingPortalUrl' => saiap_billing_portal_url(),
			// Usage (mock ch. 8): "Move to Pro" asks ClearPost for Stripe's plan switch; "Buy more usage" opens Settings at the meter.
			// A trial has no plan to switch: its Move to button is the checkout.
			'usageUpgradeUrl'  => 'active_trial' === saiap_get_user_scenario() ? saiap_get_checkout_url() : saiap_usage_action_url( 'upgrade' ),
			'usageSettingsUrl' => saiap_usage_settings_url(),
			// Usage is used up: the head says until when ("Dec 1", mock 8.3). Empty while there is room.
			'usageStoppedUntil' => saiap_usage_stopped_until(),
			// A trial's usage ends with the trial and never resets: the head says until she subscribes.
			'usageStoppedTrial' => saiap_usage_stopped_trial(),
			// The trial ended: history only, no buttons.
			'readOnly'    => saiap_dashboard_chat_read_only(),
			// The trial's day, for the head while the end offer is the day's subject ("day 5 of 7"), also on the day she
			// pays inside the trial's window (mock 5.4); 0 outside it.
			'trialDay'    => saiap_trial_window_open() ? (int) saiap_get_trial_current_day() : 0,
			'trialDays'   => saiap_trial_window_open() ? (int) saiap_get_trial_total_days() : 0,
			// The first post is on its way but not in WordPress yet, so the chat
			// says it is being written instead of "nothing to show".
			'firstPostInFlight' => function_exists( 'saiap_first_post_in_flight' ) && saiap_first_post_in_flight(),
			// The address the trial started with, where sign-in links go (6.4).
			'trialEmail'  => (string) get_option( 'saiap_trial_email', '' ),
			// An answer from an email link, for the chat to send (agent-thread.php).
			'emailAnswer' => function_exists( 'saiap_agent_email_answer' ) ? saiap_agent_email_answer() : null,
			// How long this site's Trash keeps a draft, for the waiting trash_draft card (0: unknown, no number shown).
			'trashDays'   => saiap_trash_days(),
			// Times in the chat are the site's own clock.
			'timezone'    => wp_timezone_string(),
			// When the trial ended (epoch seconds), for the paused head.
			'trialEndedAt' => saiap_dashboard_chat_read_only() && saiap_get_trial_expires_at() ? (int) strtotime( saiap_get_trial_expires_at() ) : 0,
			// The chat's own words below; the agent surface's (saiap_agent_surface_i18n) joined to them, no key in both.
			'i18n'        => saiap_agent_surface_i18n() + array(
				'preparing'    => __( 'Getting started...', 'clearpost-simple-ai-auto-post' ),
				'connecting'   => __( 'Tuning in...', 'clearpost-simple-ai-auto-post' ),
				'disconnected' => __( 'Lost the connection. Reconnecting...', 'clearpost-simple-ai-auto-post' ),
				'connFailed'   => __( 'Lost the connection to ClearPost and could not get it back. Your pages are untouched. Press Retry to reconnect and pick the run back up.', 'clearpost-simple-ai-auto-post' ),
				'failed'       => __( 'Setup stopped before it finished.', 'clearpost-simple-ai-auto-post' ),
				'failedNext'   => __( 'Nothing has been published to your site. Email support@clearpostplugin.com and we will restart it from our side.', 'clearpost-simple-ai-auto-post' ),
				'tokenFailed'  => __( 'ClearPost could not open the setup session for this site.', 'clearpost-simple-ai-auto-post' ),
				'tokenNext'    => __( 'Your pages are untouched and nothing has been published. Press Retry to try again, and email support@clearpostplugin.com if it comes back the same.', 'clearpost-simple-ai-auto-post' ),
				// The first seconds after Start, a work row until the first step (Christian, 2026-11-19).
				/* translators: %s: the site's domain, such as example.com. */
				'gettingStartedOn' => __( 'Getting started on %s', 'clearpost-simple-ai-auto-post' ),
				'safeWhileReading' => __( 'Nothing changes on your site while I read it.', 'clearpost-simple-ai-auto-post' ),
				'stillConnecting'  => __( 'Still connecting. Some hosts take a little longer.', 'clearpost-simple-ai-auto-post' ),
				/* translators: %s: seconds, such as 4. How long a step has been running: "4s". */
				'ranSec'       => __( '%ss', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: minutes. 2: seconds, two digits. How long a step has been running: "1m 04s". */
				'ranMinSec'    => __( '%1$sm %2$ss', 'clearpost-simple-ai-auto-post' ),
				/* translators: %s: elapsed time, as minutes:seconds. */
				'elapsed'      => __( '%s since setup started', 'clearpost-simple-ai-auto-post' ),
				/* translators: %d: minutes since setup started. */
				'stallTitle'   => __( 'No progress from setup in %d minutes.', 'clearpost-simple-ai-auto-post' ),
				'stallBody'    => __( 'The connection to ClearPost is open, but no step has come through. Nothing has been written to your site.', 'clearpost-simple-ai-auto-post' ),
				/* translators: %d: minutes since the last step arrived. */
				'stallTitleMid' => __( 'No new step from setup in %d minutes.', 'clearpost-simple-ai-auto-post' ),
				'stallBodyMid' => __( 'The connection to ClearPost is open, but nothing new has come through since the last step above.', 'clearpost-simple-ai-auto-post' ),
				/* translators: %s: elapsed time, as minutes:seconds. */
				'sinceLastStep' => __( '%s since the last step', 'clearpost-simple-ai-auto-post' ),
				'stallNext'    => __( 'Press Retry to connect again. If nothing changes, email support@clearpostplugin.com and we will restart setup from our side.', 'clearpost-simple-ai-auto-post' ),
				'retry'        => __( 'Retry', 'clearpost-simple-ai-auto-post' ),
				// The note under the chat's Retry when the answer carried no words of its own
				// (the request died before the service answered). A refusal with a reason
				// shows that reason instead, straight from the service.
				'retryFailed'   => __( 'That did not go through, so setup did not start. Nothing was written to your site. Try again in a minute.', 'clearpost-simple-ai-auto-post' ),
				'toolStopped'  => __( 'Stopped', 'clearpost-simple-ai-auto-post' ),
				'toolWaiting'  => __( 'Waiting', 'clearpost-simple-ai-auto-post' ),
				'answerDeadlinePassed' => __( "I haven't heard from you, so I'm going ahead with this plan and keeping the first post as a draft.", 'clearpost-simple-ai-auto-post' ),
				'timerPaused'          => __( 'Timer paused while you type.', 'clearpost-simple-ai-auto-post' ),
				'done'         => __( 'All set. Opening your dashboard...', 'clearpost-simple-ai-auto-post' ),
				'answerSent'   => __( "Got it! Writing your first post right now...", 'clearpost-simple-ai-auto-post' ),
				'answerFailed' => __( "Couldn't send your answer. Please try again.", 'clearpost-simple-ai-auto-post' ),
				/* translators: %s: day and time of the last visit. */
				'sinceDivider' => __( 'Since you were last here, %s', 'clearpost-simple-ai-auto-post' ),
				/* translators: %s: day and time of the last visit. */
				'nothingNew'   => __( 'Nothing new since your last visit, %s. What comes next is in This week, just below.', 'clearpost-simple-ai-auto-post' ),
				'chatEmpty'    => __( 'Nothing to show here yet. When ClearPost writes a post or changes a page on your site, it appears here.', 'clearpost-simple-ai-auto-post' ),
				'historyFailed' => __( 'Some of your history with ClearPost did not load.', 'clearpost-simple-ai-auto-post' ),
				'historyNext'  => __( 'Your site and your plan are untouched, and your calendar works as usual. Press Retry to load it again.', 'clearpost-simple-ai-auto-post' ),
				/* translators: %s: time setup finished. */
				'setupFinished' => __( 'Setup finished · %s', 'clearpost-simple-ai-auto-post' ),
				'postLive'     => __( 'It is live on your site.', 'clearpost-simple-ai-auto-post' ),
				'postDraft'    => __( 'It is a draft in your Posts, waiting for you to read it.', 'clearpost-simple-ai-auto-post' ),
				/* translators: %s: publish date. */
				'postScheduled' => __( 'It is scheduled to publish on %s.', 'clearpost-simple-ai-auto-post' ),
				'seeLive'      => __( 'See it live', 'clearpost-simple-ai-auto-post' ),
				'openDraft'    => __( 'Open the draft', 'clearpost-simple-ai-auto-post' ),
				'waitingYou'   => __( 'Waiting for your go-ahead.', 'clearpost-simple-ai-auto-post' ),
				'makeChange'   => __( 'Make this change', 'clearpost-simple-ai-auto-post' ),
				'leaveIt'      => __( 'Leave it as it is', 'clearpost-simple-ai-auto-post' ),
				'changeQueued' => __( 'You said yes. I\'ll make this change next, and it shows here as done once it\'s on your page.', 'clearpost-simple-ai-auto-post' ),
				'statusSiteWaits' => __( 'Waiting for your site', 'clearpost-simple-ai-auto-post' ),
				'collectWait'  => __( 'Waiting for your site to pick this up', 'clearpost-simple-ai-auto-post' ),
				'collectUndo'  => __( 'Your undo is waiting for your site to pick it up.', 'clearpost-simple-ai-auto-post' ),
				'changeLeft'   => __( 'Skipped. I left the page as it is and won\'t make this change. I may suggest this page again if its Search Console numbers change.', 'clearpost-simple-ai-auto-post' ),
				'decideFailed' => __( 'That did not go through, so nothing on the page changed. Try again in a minute.', 'clearpost-simple-ai-auto-post' ),
				'writingFirst' => __( 'It appears here, and in your Posts as a draft, when it is ready.', 'clearpost-simple-ai-auto-post' ),
				'why'          => __( 'Why:', 'clearpost-simple-ai-auto-post' ),
				'askQuestion'  => __( 'May I make this change?', 'clearpost-simple-ai-auto-post' ),
				'allowOnce'    => __( 'Allow once', 'clearpost-simple-ai-auto-post' ),
				'alwaysAllow'  => __( 'Always allow', 'clearpost-simple-ai-auto-post' ),
				/* translators: %s: a kind of change, such as "adding links between your pages". */
				'alwaysNoteMine' => __( 'means I stop asking before %s. You can change it any time in Settings.', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the fix's name, 2: a time. */
				'fixUpdatedAt' => __( '%1$s. Updated at %2$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: %s: a version number. */
				'replacedByVersion' => __( 'Replaced by version %s below', 'clearpost-simple-ai-auto-post' ),
				'replacedBelow' => __( 'Replaced by the change below', 'clearpost-simple-ai-auto-post' ),
				'statusTryingAgain' => __( 'Trying again within the hour', 'clearpost-simple-ai-auto-post' ),
				'allowedOnce'  => __( 'You allowed this once. I\'ll make this change next, and it shows here as done once it\'s on your page.', 'clearpost-simple-ai-auto-post' ),
				/* translators: %s: when the change goes live, such as "on Tuesday, November 17, the day it is planned for on your calendar" (N38) */
				'allowedOnceOn'  => __( 'You allowed this once. I\'ll make this change %s, and it shows here as done once it\'s on your page.', 'clearpost-simple-ai-auto-post' ),
				/* translators: %s: when the change goes live, such as "on Tuesday, November 17, the day it is planned for on your calendar" (N38) */
				'changeQueuedOn' => __( 'You said yes. I\'ll make this change %s, and it shows here as done once it\'s on your page.', 'clearpost-simple-ai-auto-post' ),
				/* translators: %s: a kind of change. */
				'allowedAlways' => __( 'I\'ll make changes like this without asking from now on (%s), starting with this one. It shows here as done once it\'s on your page.', 'clearpost-simple-ai-auto-post' ),
				/* translators: %s: a kind of change. */
				'alwaysLabel'  => __( 'You always allow %s', 'clearpost-simple-ai-auto-post' ),
				'undo'         => __( 'Undo', 'clearpost-simple-ai-auto-post' ),
				'revert'       => __( 'Revert', 'clearpost-simple-ai-auto-post' ),
				'undoFailed'   => __( 'The undo did not go through, so the page still has this change. Try again in a minute.', 'clearpost-simple-ai-auto-post' ),
				'pausedLine'   => __( 'Paused since your trial ended. Everything here stays readable, and nothing you wrote is lost.', 'clearpost-simple-ai-auto-post' ),
				'pausedWaiting' => __( 'This was waiting for your go-ahead when your trial ended. Nothing on the page changed.', 'clearpost-simple-ai-auto-post' ),
				// The chat's shared modules read these through the same localize, because
				// their code ships inside this bundle only: agent-ui.js (the projection's
				// first-month line) and item-drawer.js (the live card's Monday check-in
				// note). Each English string stays as the JS fallback. The line's leading
				// space lives at the render sites, not in these strings, so a translator
				// cannot trim the chat's spacing away.
				/* translators: %s: the month the target lands on, such as March. */
				'firstMonthPlan'        => __( 'This is your first month\'s plan. The target is where it takes you by %s, because pages take two to four months to climb.', 'clearpost-simple-ai-auto-post' ),
				/* translators: %s: a weekday, such as Tuesday. */
				'liveEarlyReading'      => __( '%s\'s early reading is in, and you\'ll see the settled numbers, with your whole site, at every Monday check-in.', 'clearpost-simple-ai-auto-post' ),
				'liveNumbers'           => __( 'You\'ll see its numbers, with your whole site, at every Monday check-in.', 'clearpost-simple-ai-auto-post' ),
				/* translators: %s: a weekday, such as Tuesday. */
				'liveNumbersSinceStart' => __( 'Position numbers since the fix start %s, and you\'ll see them, with your whole site, at every Monday check-in.', 'clearpost-simple-ai-auto-post' ),
			),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'saiap_enqueue_setup_stream' );

/**
 * The plural rule of the site's language, for trPlural in agent-ui.js: which form each count from 0 to 199 takes. A
 * count of 200 or more takes the form of 100 + n % 100 (gettext plural rules read n % 10, n % 100 and comparisons with
 * numbers under 100, so the forms repeat from 100 on). With no translation loaded, English: n != 1.
 *
 * @return int[]
 */
function saiap_plural_index() {
	static $cache = array();
	$translations = get_translations_for_domain( 'clearpost-simple-ai-auto-post' );
	$headers      = is_object( $translations ) ? $translations->headers : array();
	$header       = is_array( $headers ) && ! empty( $headers['Plural-Forms'] ) ? (string) $headers['Plural-Forms'] : '';
	if ( isset( $cache[ $header ] ) ) {
		return $cache[ $header ];
	}
	$rule = new Gettext_Translations();
	if ( '' !== $header ) {
		$rule->set_header( 'Plural-Forms', $header );
	}
	$index = array();
	for ( $n = 0; $n < 200; $n++ ) {
		$index[] = (int) $rule->gettext_select_plural_form( $n );
	}
	$cache[ $header ] = $index;
	return $index;
}

/**
 * A string that counts something, as its translated forms in the order the language's plural rule numbers them
 * (saiap_plural_index), for trPlural in agent-ui.js. Each form is what _n() gives for the first count that takes it.
 *
 * Null when the loaded translation lacks the string (as a pack does for new strings until it catches up): WordPress
 * then answers with the English pair by the English rule, so sampling it by the language's rule would show "1 days"
 * in French or Japanese. With no forms, trPlural uses its own English one and many by the English rule.
 *
 * @param array $nooped From _n_noop().
 * @return string[]|null
 */
function saiap_js_plural( $nooped ) {
	$domain = 'clearpost-simple-ai-auto-post';
	if ( translate_nooped_plural( $nooped, 1, $domain ) === $nooped['singular'] && translate_nooped_plural( $nooped, 2, $domain ) === $nooped['plural'] ) {
		return null;
	}
	$found = array();
	foreach ( saiap_plural_index() as $n => $form ) {
		if ( ! isset( $found[ $form ] ) ) {
			$found[ $form ] = translate_nooped_plural( $nooped, $n, 'clearpost-simple-ai-auto-post' );
		}
	}
	$forms = array();
	for ( $i = 0, $last = max( array_keys( $found ) ); $i <= $last; $i++ ) {
		$forms[] = isset( $found[ $i ] ) ? $found[ $i ] : $nooped['plural'];
	}
	return $forms;
}

/**
 * The agent surface's own words (setup-stream.js, agent-ui.js, item-drawer.js), so every string the chat, the side
 * panel and the item drawer print is in the translation template and a translation reaches the screen without a
 * rebuild. The JS keeps each English string as its fallback, under the same key (scripts/test-agent-surface.js
 * checks that the two agree). Merged into the chat's i18n by saiap_enqueue_setup_stream().
 *
 * @return array
 */
function saiap_agent_surface_i18n() {
	return array(
		// The language's plural rule for the strings below that count something (saiap_js_plural).
		'pluralIndex'           => saiap_plural_index(),
		/* translators: 1: minutes. 2: seconds. A countdown, such as "9 min 48 s". */
		'countdownMinSec'       => __( '%1$s min %2$s s', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: seconds left, such as 48. */
		'countdownSec'          => __( '%s s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: the time now, or when the work was ready ("Ready at 10:11 AM"). 2: the time setup started, such as 10:02 AM. */
		'startedAt'             => __( '%1$s · started %2$s', 'clearpost-simple-ai-auto-post' ),
		'askAboutThis'          => __( 'Ask about this', 'clearpost-simple-ai-auto-post' ),
		'composerPlaceholder'   => __( 'Reply, correct me, or ask anything', 'clearpost-simple-ai-auto-post' ),
		'remove'                => __( 'Remove', 'clearpost-simple-ai-auto-post' ),
		'send'                  => __( 'Send', 'clearpost-simple-ai-auto-post' ),
		'showLess'              => __( 'Show less', 'clearpost-simple-ai-auto-post' ),
		'showMore'              => __( 'Show more', 'clearpost-simple-ai-auto-post' ),
		'seeThePage'            => __( 'See the page', 'clearpost-simple-ai-auto-post' ),
		'chartEarlyWord'        => __( 'Early, may still change', 'clearpost-simple-ai-auto-post' ),
		'chartAria'             => __( 'Chart. Use the arrow keys to read each day.', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: when the fix went live, such as "Tue 9:10 AM". */
		'sigFixLive'            => __( 'Fix live, %s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a position on Google, such as 14. 2: the average position, such as 13.8. */
		'sigBeforeSteady'       => __( 'Before the fix: about #%1$s, every day (average %2$s)', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a position on Google, such as 14. 2: the average position, such as 13.8. */
		'sigBefore'             => __( 'Before the fix: about #%1$s (average %2$s)', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a weekday, such as Sat. */
		'dayEarly'              => __( '%s, early', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a short weekday, such as Tue. 2: days since the fix. */
		'sigDaysN'              => saiap_js_plural( _n_noop( '%1$s, %2$s day', '%1$s, %2$s days', 'clearpost-simple-ai-auto-post' ) ),
		/* translators: %s: a position on Google, such as 12.3. */
		'positionLower'         => __( 'Position %s, lower is better', 'clearpost-simple-ai-auto-post' ),
		'positionChartAria'     => __( "The page's position day by day. Use the arrow keys to read each day.", 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a number of clicks. */
		'hoverClicks'           => __( '%1$s clicks, last 28 days', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a number of impressions. */
		'impressions'           => __( '%1$s impressions', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: the low end of the target band. 2: the high end. */
		'hoverTarget'           => __( 'Target, a projection: %1$s to %2$s', 'clearpost-simple-ai-auto-post' ),
		'targetChartAria'       => __( 'Clicks against your target. Use the arrow keys to read each day.', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a time, such as 10:09 AM. */
		'youChangedThis'        => __( 'You changed this, %s', 'clearpost-simple-ai-auto-post' ),
		'show'                  => __( 'Show', 'clearpost-simple-ai-auto-post' ),
		'legendMeasured'        => __( 'Clicks, measured', 'clearpost-simple-ai-auto-post' ),
		'projection'            => __( 'Projection', 'clearpost-simple-ai-auto-post' ),
		'legendImpressions'     => __( 'Impressions, right scale', 'clearpost-simple-ai-auto-post' ),
		'legendEarly'           => __( 'Early', 'clearpost-simple-ai-auto-post' ),
		'seeEverythingResults'  => __( 'See everything in Results', 'clearpost-simple-ai-auto-post' ),
		'changedJustNow'        => __( 'Changed just now', 'clearpost-simple-ai-auto-post' ),
		'seeFullCalendar'       => __( 'See the full calendar', 'clearpost-simple-ai-auto-post' ),
		'today'                 => __( 'Today', 'clearpost-simple-ai-auto-post' ),
		'estimatedToday'        => __( 'Estimated today', 'clearpost-simple-ai-auto-post' ),
		'notMeasuredFrom0'      => __( 'Not measured yet, from 0', 'clearpost-simple-ai-auto-post' ),
		'estimateIfWorks'       => __( 'Estimate, if the plan works', 'clearpost-simple-ai-auto-post' ),
		'projectionIfWorks'     => __( 'Projection, if the plan works', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a number of dollars, such as 2,500. */
		'dollarsUpTo'           => __( 'up to $%s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: the low number of dollars. 2: the high number. */
		'dollarsRange'          => __( '$%1$s to $%2$s', 'clearpost-simple-ai-auto-post' ),
		'youToldMe'             => __( 'you told me', 'clearpost-simple-ai-auto-post' ),
		'fromYourOrders'        => __( 'from your own orders', 'clearpost-simple-ai-auto-post' ),
		'myAssumptionOrders'    => __( 'my assumption until your own orders show it', 'clearpost-simple-ai-auto-post' ),
		'myAssumption'          => __( 'my assumption', 'clearpost-simple-ai-auto-post' ),
		'worthNoun'             => __( 'customer', 'clearpost-simple-ai-auto-post' ),
		'worthNouns'            => __( 'customers', 'clearpost-simple-ai-auto-post' ),
		'estimate'              => __( 'Estimate', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: the word for one customer, such as patient. */
		'worthUnderOne'         => __( 'Under 1 new %s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a number of customers. 2: the word for them, such as patients. */
		'worthUpTo'             => __( 'Up to %1$s new %2$s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a number of customers. 2: the word for them, such as patients. */
		'worthNew'              => __( '%1$s new %2$s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a low number of customers. 2: a high number. 3: the word for them, such as patients. */
		'worthNewRange'         => __( '%1$s to %2$s new %3$s', 'clearpost-simple-ai-auto-post' ),
		'worthComeBack'         => __( 'counting the orders they come back for', 'clearpost-simple-ai-auto-post' ),
		'worthEach'             => __( 'an order', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a number of orders, such as 2.5. */
		'worthOrdersPer'        => __( 'about %s orders per customer', 'clearpost-simple-ai-auto-post' ),
		'worthBuy'              => __( 'buy', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a rate, such as 0.4. 2: what a visitor does, such as buy or "become patients". 3: where the rate came from, researched, such as "worked out from First Page Sage". */
		'worthHowComma'         => __( 'If about %1$s in 100 visitors from Google %2$s, %3$s.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a rate, such as 0.4. 2: what a visitor does, such as buy or "become patients". 3: where the rate came from, researched, such as "worked out from First Page Sage". 4: an order's value with what it is the price of, such as "$64 an order". */
		'worthHowCommaAt'       => __( 'If about %1$s in 100 visitors from Google %2$s, %3$s, at %4$s.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a rate, such as 0.4. 2: what a visitor does, such as buy or "become patients". 3: where the rate came from, researched, such as "worked out from First Page Sage". 4: how often a customer comes back, such as "about 2.5 orders per customer", maybe with where that came from. */
		'worthHowCommaAnd'      => __( 'If about %1$s in 100 visitors from Google %2$s, %3$s and %4$s.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a rate, such as 0.4. 2: what a visitor does, such as buy or "become patients". 3: where the rate came from, researched, such as "worked out from First Page Sage". 4: an order's value with what it is the price of, such as "$64 an order". 5: how often a customer comes back, such as "about 2.5 orders per customer", maybe with where that came from. */
		'worthHowCommaAtAnd'    => __( 'If about %1$s in 100 visitors from Google %2$s, %3$s, at %4$s and %5$s.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a rate, such as 0.4. 2: what a visitor does, such as buy or "become patients". 3: where the rate came from, such as "my assumption" or "you told me". */
		'worthHowBracket'       => __( 'If about %1$s in 100 visitors from Google %2$s (%3$s).', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a rate, such as 0.4. 2: what a visitor does, such as buy or "become patients". 3: where the rate came from, such as "my assumption" or "you told me". 4: an order's value with what it is the price of, such as "$64 an order". */
		'worthHowBracketAt'     => __( 'If about %1$s in 100 visitors from Google %2$s (%3$s), at %4$s.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a rate, such as 0.4. 2: what a visitor does, such as buy or "become patients". 3: where the rate came from, such as "my assumption" or "you told me". 4: how often a customer comes back, such as "about 2.5 orders per customer", maybe with where that came from. */
		'worthHowBracketAnd'    => __( 'If about %1$s in 100 visitors from Google %2$s (%3$s) and %4$s.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a rate, such as 0.4. 2: what a visitor does, such as buy or "become patients". 3: where the rate came from, such as "my assumption" or "you told me". 4: an order's value with what it is the price of, such as "$64 an order". 5: how often a customer comes back, such as "about 2.5 orders per customer", maybe with where that came from. */
		'worthHowBracketAtAnd'  => __( 'If about %1$s in 100 visitors from Google %2$s (%3$s), at %4$s and %5$s.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a number of dollars. 2: what it is the price of, such as "an order" or "a patient". */
		'worthPrice'            => __( '$%1$s %2$s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a number of dollars. 2: what it is the price of, such as "an order" or "a patient". */
		'worthPriceAbout'       => __( 'about $%1$s %2$s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a number of dollars. 2: what it is the price of, such as "a patient". 3: where the number came from, such as "my estimate from MGMA". */
		'worthPriceFrom'        => __( '$%1$s %2$s (%3$s)', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a number of dollars. 2: what it is the price of, such as "a patient". 3: where the number came from, such as "my estimate from MGMA". */
		'worthPriceAboutFrom'   => __( 'about $%1$s %2$s (%3$s)', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: how often a customer comes back, such as "about 2.5 orders per customer". 2: "you told me" or "my assumption". */
		'worthRepeatTold'       => __( '%1$s (%2$s)', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a number of customers. 2: the word for them, such as patient or patients, in English as ClearPost's server sends it. */
		'worthUpToN'            => saiap_js_plural( _n_noop( 'Up to %1$s new %2$s', 'Up to %1$s new %2$s', 'clearpost-simple-ai-auto-post' ) ),
		/* translators: 1: a number of customers. 2: the word for them, such as patient or patients, in English as ClearPost's server sends it. */
		'worthNewN'             => saiap_js_plural( _n_noop( '%1$s new %2$s', '%1$s new %2$s', 'clearpost-simple-ai-auto-post' ) ),
		/* translators: 1: a low number of customers. 2: a high number. 3: the word for them, such as patients, in English as ClearPost's server sends it. */
		'worthNewRangeN'        => saiap_js_plural( _n_noop( '%1$s to %2$s new %3$s', '%1$s to %2$s new %3$s', 'clearpost-simple-ai-auto-post' ) ),
		'worthRough'            => __( 'Built on the visit estimate above, so it is just as rough.', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: the place, such as "your shop" or "your business". */
		'worthFor'              => __( 'What that could mean for %s', 'clearpost-simple-ai-auto-post' ),
		'worthYourShop'         => __( 'your shop', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: the number of new customers, such as "9 to 21 new customers". 2: a month, such as December. */
		'worthByMonth'          => __( '%1$s a month by %2$s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a range of dollars. 2: what the money is, such as "in first orders". */
		'worthMoney'            => __( '%1$s a month %2$s', 'clearpost-simple-ai-auto-post' ),
		'worthFirstOrders'      => __( 'in first orders', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a range of dollars. 2: what the money is, such as "in first orders". */
		'worthMoneyAbout'       => __( 'about %1$s a month %2$s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a range of dollars, such as "$580 to $1,340". 2: what it is, such as "in first orders". 3: a second range. 4: what that is, such as "counting the orders they come back for". */
		'worthMoneyAgain'       => __( '%1$s a month %2$s, or %3$s a month %4$s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a range of dollars, such as "$580 to $1,340". 2: what it is, such as "in first orders". 3: a second range. 4: what that is, such as "counting the orders they come back for". */
		'worthMoneyAboutAgain'  => __( 'about %1$s a month %2$s, or %3$s a month %4$s', 'clearpost-simple-ai-auto-post' ),
		'srcVolumes'            => __( "Source: search volumes of your plan's keywords", 'clearpost-simple-ai-auto-post' ),
		'srcEstimates'          => __( 'Source: search volume estimates and public rankings', 'clearpost-simple-ai-auto-post' ),
		'srcYourData'           => __( 'Your data: Search Console', 'clearpost-simple-ai-auto-post' ),
		'projUpdated'           => __( 'Projection updated', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a month, such as December. */
		'endOfMonth'            => __( 'End of %s, if the plan works', 'clearpost-simple-ai-auto-post' ),
		'clicksAMonth'          => __( 'clicks a month', 'clearpost-simple-ai-auto-post' ),
		'beforeThisChange'      => __( 'Before this change', 'clearpost-simple-ai-auto-post' ),
		'projTitle'             => __( 'If this plan works: clicks from Google, per month', 'clearpost-simple-ai-auto-post' ),
		'todayLast28'           => __( 'Today, last 28 days', 'clearpost-simple-ai-auto-post' ),
		'notMeasuredYet'        => __( 'Not measured yet', 'clearpost-simple-ai-auto-post' ),
		'startFrom0'            => __( 'so I start from 0', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a number of clicks. */
		'aboutN'                => __( 'about %s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: the low number of clicks. 2: the high number. */
		'clicksLikely'          => __( 'clicks, likely %1$s to %2$s', 'clearpost-simple-ai-auto-post' ),
		'clicks'                => __( 'clicks', 'clearpost-simple-ai-auto-post' ),
		'bannerZero'            => __( "I haven't measured your traffic yet, so this starts from 0 and estimates only what the plan's posts could add, from how often people search their keywords. Connect Search Console and I'll replace it with your real numbers.", 'clearpost-simple-ai-auto-post' ),
		'bannerEstimate'        => __( "These are outside estimates and can be off by a third either way. Connect Search Console and I'll replace every number here with your real ones.", 'clearpost-simple-ai-auto-post' ),
		'connect30'             => __( 'Connect, 30 seconds', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a month, such as December. */
		'whyMonth'              => __( 'Why %s?', 'clearpost-simple-ai-auto-post' ),
		'howIGotThis'           => __( 'How I got this.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a number of pages. 2: a month. 3: the low number of clicks. 4: the high number. 5: the next month. */
		'howZeroFixes'          => __( 'Your traffic isn\'t measured yet, so I start from 0. If your %1$s pages on page two move up to positions 5 to 9 and about 3 in 10 new posts reach page one by %2$s, their share of the monthly searches for the keywords they target comes to roughly %3$s to %4$s clicks a month. That\'s an estimate from search volumes, not a measurement of your site. New posts usually take 2 to 4 months to rank, so %5$s will look flat.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a month. 2: the low number of clicks. 3: the high number. 4: the next month. */
		'howZero'               => __( 'Your traffic isn\'t measured yet, so I start from 0. If about 3 in 10 new posts reach page one by %1$s, their share of the monthly searches for the keywords they target comes to roughly %2$s to %3$s clicks a month. That\'s an estimate from search volumes, not a measurement of your site. New posts usually take 2 to 4 months to rank, so %4$s will look flat.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a number of pages. 2: the low number of clicks. 3: the high number. 4: a month. */
		'howEstimate'           => __( 'Public ranking data suggests %1$s of your pages sit on page two. If they move up to positions 5 to 9 and about 3 in 10 new posts reach page one, you gain roughly %2$s to %3$s clicks a month by %4$s.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a number of pages. 2, 3: the clicks the fixes add, low and high. 4: a month. 5, 6: the clicks the posts add, low and high. 7: the next month. */
		'howMeasured'           => __( 'Your %1$s pages on page two move up to positions 5 to 9 (+%2$s to +%3$s clicks), and about 3 in 10 new posts reach page one by %4$s (+%5$s to +%6$s). New posts usually take 2 to 4 months to rank, so %7$s will look flat. That\'s normal, and I\'ll tell you when it\'s happening.', 'clearpost-simple-ai-auto-post' ),
		'clearpostWriting'      => __( 'ClearPost is writing', 'clearpost-simple-ai-auto-post' ),
		'daysShort'             => array(
			__( 'Sun', 'clearpost-simple-ai-auto-post' ),
			__( 'Mon', 'clearpost-simple-ai-auto-post' ),
			__( 'Tue', 'clearpost-simple-ai-auto-post' ),
			__( 'Wed', 'clearpost-simple-ai-auto-post' ),
			__( 'Thu', 'clearpost-simple-ai-auto-post' ),
			__( 'Fri', 'clearpost-simple-ai-auto-post' ),
			__( 'Sat', 'clearpost-simple-ai-auto-post' ),
		),
		'months'                => array(
			__( 'Jan', 'clearpost-simple-ai-auto-post' ),
			__( 'Feb', 'clearpost-simple-ai-auto-post' ),
			__( 'Mar', 'clearpost-simple-ai-auto-post' ),
			__( 'Apr', 'clearpost-simple-ai-auto-post' ),
			__( 'May', 'clearpost-simple-ai-auto-post' ),
			__( 'Jun', 'clearpost-simple-ai-auto-post' ),
			__( 'Jul', 'clearpost-simple-ai-auto-post' ),
			__( 'Aug', 'clearpost-simple-ai-auto-post' ),
			__( 'Sep', 'clearpost-simple-ai-auto-post' ),
			__( 'Oct', 'clearpost-simple-ai-auto-post' ),
			__( 'Nov', 'clearpost-simple-ai-auto-post' ),
			__( 'Dec', 'clearpost-simple-ai-auto-post' ),
		),
		'monthsLong'            => array(
			__( 'January', 'clearpost-simple-ai-auto-post' ),
			__( 'February', 'clearpost-simple-ai-auto-post' ),
			__( 'March', 'clearpost-simple-ai-auto-post' ),
			__( 'April', 'clearpost-simple-ai-auto-post' ),
			__( 'May', 'clearpost-simple-ai-auto-post' ),
			__( 'June', 'clearpost-simple-ai-auto-post' ),
			__( 'July', 'clearpost-simple-ai-auto-post' ),
			__( 'August', 'clearpost-simple-ai-auto-post' ),
			__( 'September', 'clearpost-simple-ai-auto-post' ),
			__( 'October', 'clearpost-simple-ai-auto-post' ),
			__( 'November', 'clearpost-simple-ai-auto-post' ),
			__( 'December', 'clearpost-simple-ai-auto-post' ),
		),
		'stepPlanned'           => __( 'Planned', 'clearpost-simple-ai-auto-post' ),
		'stepApproved'          => __( 'Approved', 'clearpost-simple-ai-auto-post' ),
		'stepLive'              => __( 'Live', 'clearpost-simple-ai-auto-post' ),
		'stepReread'            => __( 'Re-read', 'clearpost-simple-ai-auto-post' ),
		'stepCheckIns'          => __( 'Check-ins', 'clearpost-simple-ai-auto-post' ),
		'stepPutBack'           => __( 'Put back', 'clearpost-simple-ai-auto-post' ),
		'stepLeftAsItWas'       => __( 'Left as it was', 'clearpost-simple-ai-auto-post' ),
		'stepDidNotGoOut'       => __( 'Did not go out', 'clearpost-simple-ai-auto-post' ),
		'stepWritten'           => __( 'Written', 'clearpost-simple-ai-auto-post' ),
		'stepYourLook'          => __( 'Your look', 'clearpost-simple-ai-auto-post' ),
		'stepPublished'         => __( 'Published', 'clearpost-simple-ai-auto-post' ),
		'stepInGoogle'          => __( 'In Google', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a day, such as Tue or Sep 29. */
		'stepPublishes'         => __( 'Publishes %s', 'clearpost-simple-ai-auto-post' ),
		'stepSkipped'           => __( 'Skipped', 'clearpost-simple-ai-auto-post' ),
		'drWaitingGoAhead'      => __( 'Waiting for your go-ahead.', 'clearpost-simple-ai-auto-post' ),
		'drNothingUntilAllow'   => __( 'Nothing on the page changes until you allow it.', 'clearpost-simple-ai-auto-post' ),
		'drAllowed'             => __( 'Allowed.', 'clearpost-simple-ai-auto-post' ),
		'drGoesLiveNext'        => __( 'It goes live next.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: what changed first, in the backend's words. 2: a number of hours. */
		'drFirstSign'           => __( 'First sign in: %1$s %2$s hours after it went live.', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a day, such as Tuesday or "Tue Sep 29". */
		'drLiveSince'           => __( 'Live since %s.', 'clearpost-simple-ai-auto-post' ),
		'drNumbersOnResults'    => __( 'Its numbers are on Results, with your whole site.', 'clearpost-simple-ai-auto-post' ),
		'drPutBack'             => __( 'Put back.', 'clearpost-simple-ai-auto-post' ),
		'drOldPageLive'         => __( 'Your old page is live again.', 'clearpost-simple-ai-auto-post' ),
		'drNothingChanged'      => __( 'Nothing changed on the page.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a day, such as Saturday or Sep 26. 2: a time, such as 4:10 pm. */
		'drDraftReadySince'     => __( 'The draft has been ready since %1$s, %2$s, so you can read it, change it or hold it first.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a day, such as Tuesday. 2: a time, such as 9:00 AM. */
		'drPublishesAt'         => __( 'Publishes %1$s at %2$s.', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a day, such as Tuesday or "Tue Sep 29". */
		'drPublishes'           => __( 'Publishes %s.', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a day, such as Saturday or Sep 26. */
		'drAlwaysPublish'       => __( 'You always allow publishing (since %s).', 'clearpost-simple-ai-auto-post' ),
		'drDraftReady'          => __( 'The draft is ready.', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a day, such as Tuesday or "Tue Sep 29". */
		'drWaitsBeforePublish'  => __( 'It waits for your go-ahead before it publishes on %s.', 'clearpost-simple-ai-auto-post' ),
		'drWritingNow'          => __( 'Writing it now.', 'clearpost-simple-ai-auto-post' ),
		'drEmailWhenReady'      => __( "You'll get an email when the draft is ready.", 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a day, such as Tuesday or "Tue Sep 29". */
		'drPublishedOn'         => __( 'Published %s.', 'clearpost-simple-ai-auto-post' ),
		'drWatchGoogle'         => __( 'I watch how it does in Google from here.', 'clearpost-simple-ai-auto-post' ),
		'drSkipped'             => __( 'Skipped.', 'clearpost-simple-ai-auto-post' ),
		'drNothingThisDay'      => __( 'Nothing goes out on this day.', 'clearpost-simple-ai-auto-post' ),
		'drDidNotGoOut'         => __( 'This did not go out.', 'clearpost-simple-ai-auto-post' ),
		'drNothingPublished'    => __( 'Nothing was published.', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a day, such as Tuesday. The sentence goes on: "two days ahead, and ...". */
		'drPlannedWriteOn'      => __( 'Planned. I write it on %s,', 'clearpost-simple-ai-auto-post' ),
		'drPlanned'             => __( 'Planned.', 'clearpost-simple-ai-auto-post' ),
		'drTwoDaysAhead'        => __( "two days ahead, and you'll get an email when the draft is ready.", 'clearpost-simple-ai-auto-post' ),
		'drViewLivePost'        => __( 'View the live post', 'clearpost-simple-ai-auto-post' ),
		'drOpenDraftWp'         => __( 'Open the draft in WordPress', 'clearpost-simple-ai-auto-post' ),
		'drSeeLivePage'         => __( 'See the live page', 'clearpost-simple-ai-auto-post' ),
		'drTargetSearch'        => __( 'Target search', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a number of searches. */
		'drCloseVariants'       => __( 'and %s close variants', 'clearpost-simple-ai-auto-post' ),
		'drSearchesMonth'       => __( 'Searches a month', 'clearpost-simple-ai-auto-post' ),
		'drWhere'               => __( 'Where', 'clearpost-simple-ai-auto-post' ),
		'drWhoRanks'            => __( 'Who ranks now', 'clearpost-simple-ai-auto-post' ),
		'drSiteWord'            => __( 'site', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a number of words. */
		'drWordsN'              => saiap_js_plural( _n_noop( '%s word', '%s words', 'clearpost-simple-ai-auto-post' ) ),
		/* translators: 1: a number of links. 2: the word for the site, such as site or shop. */
		'drLinksTo'             => saiap_js_plural( _n_noop( '%1$s link to your %2$s', '%1$s links to your %2$s', 'clearpost-simple-ai-auto-post' ) ),
		/* translators: %s: a number of photos. */
		'drPhotosFrom'          => saiap_js_plural( _n_noop( '%s photo from your Media Library', '%s photos from your Media Library', 'clearpost-simple-ai-auto-post' ) ),
		'drThePost'             => __( 'The post', 'clearpost-simple-ai-auto-post' ),
		'drTheDraft'            => __( 'The draft', 'clearpost-simple-ai-auto-post' ),
		'drOpenPostWp'          => __( 'Open the post in WordPress', 'clearpost-simple-ai-auto-post' ),
		'drOnceFive'            => __( 'once it reaches positions 5 to 9.', 'clearpost-simple-ai-auto-post' ),
		'drOncePageOne'         => __( 'once it reaches page one, which for a post like this usually takes 2 to 4 months.', 'clearpost-simple-ai-auto-post' ),
		'drIfItWorks'           => __( 'If it works', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: the low number of clicks. 2: the high number. */
		'drClicksRange'         => __( '%1$s to %2$s clicks a month', 'clearpost-simple-ai-auto-post' ),
		'drWhatIChanged'        => __( 'What I changed', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a date, such as Sep 24. */
		'drBeforeOn'            => __( 'Before, %s', 'clearpost-simple-ai-auto-post' ),
		'drBefore'              => __( 'Before', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a date, such as Sep 24. */
		'drNowLiveSince'        => __( 'Now, live since %s', 'clearpost-simple-ai-auto-post' ),
		'drNow'                 => __( 'Now', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: the best position, such as 5. 2: the worst, such as 9. */
		'drExpectLand'          => __( 'Where I expect it to land, a projection: #%1$s to #%2$s', 'clearpost-simple-ai-auto-post' ),
		'drExpectLandLabel'     => __( 'Where I expect it to land (projection)', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a date, such as Sep 24. */
		'drLiveOn'              => __( 'Live %s', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a short weekday, such as Sat. */
		'drEarlyMayChange'      => __( '%s, early, may still change', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a weekday, such as Thursday. */
		'drNoReadingYet'        => __( 'No reading since the fix yet. First numbers %s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: what changed first, in the backend's words. 2: a weekday. 3: a time. */
		'drFirstSignOn'         => __( '%1$s on %2$s at %3$s.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a weekday. 2: a position on Google, such as 10.6. */
		'drFirstDaySince'       => __( '%1$s is the first day since the fix: %2$s, an early reading that may still change, because Google settles a day two to three days later.', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a weekday, such as Thursday. */
		'drFirstReadingOn'      => __( "The first reading since the fix comes on %s, as an early one, and I'll show you each one.", 'clearpost-simple-ai-auto-post' ),
		'drPositionsBounce'     => __( 'Positions bounce for a week or two after a rewrite, so I watch the trend.', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a search term. */
		'drPositionFor'         => __( 'Position for %s, lower is better', 'clearpost-simple-ai-auto-post' ),
		'drPositionGoogle'      => __( 'Position in Google, lower is better', 'clearpost-simple-ai-auto-post' ),
		'drClicksThenNow'       => __( 'Clicks and impressions, then and now', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a date, such as Sep 24. */
		'dr28Before'            => __( '28 days before %s', 'clearpost-simple-ai-auto-post' ),
		'drSinceLive'           => __( 'Since it went live', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a weekday, such as Thursday. */
		'drFirstNumbers'        => __( 'First numbers %s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a low number. 2: a high number. */
		'rangeTo'               => __( '%1$s to %2$s', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: the title of a post or page. */
		'drAbout'               => __( 'About: %s', 'clearpost-simple-ai-auto-post' ),
		'drSentAnswerInChat'    => __( "Sent. I'll answer in your chat.", 'clearpost-simple-ai-auto-post' ),
		'drDidNotSend'          => __( "That didn't send. Nothing changed; try again in a minute.", 'clearpost-simple-ai-auto-post' ),
		'drAskMe'               => __( 'Ask me about this', 'clearpost-simple-ai-auto-post' ),
		'drTakingLonger'        => __( 'This is taking longer than usual. My answer will be in your chat.', 'clearpost-simple-ai-auto-post' ),
		'drAlsoInChat'          => __( 'Also in your chat', 'clearpost-simple-ai-auto-post' ),
		'drDidNotGoThrough'     => __( "That didn't go through, so nothing changed. Try again in a minute.", 'clearpost-simple-ai-auto-post' ),
		'drMoveDate'            => __( 'Move date', 'clearpost-simple-ai-auto-post' ),
		'drSkipPost'            => __( 'Skip this post', 'clearpost-simple-ai-auto-post' ),
		'drNewDate'             => __( 'New date', 'clearpost-simple-ai-auto-post' ),
		'save'                  => __( 'Save', 'clearpost-simple-ai-auto-post' ),
		'cancel'                => __( 'Cancel', 'clearpost-simple-ai-auto-post' ),
		'drRevertOld'           => __( 'Revert to the old page', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a number of words, such as 640. */
		'drRevertWords'         => __( 'Reverting puts back the %s-word page.', 'clearpost-simple-ai-auto-post' ),
		'drRevertPage'          => __( 'Reverting puts back your old page.', 'clearpost-simple-ai-auto-post' ),
		'drSeeInChat'           => __( 'See it in the chat', 'clearpost-simple-ai-auto-post' ),
		'changeIt'              => __( 'Change it', 'clearpost-simple-ai-auto-post' ),
		'drHoldIt'              => __( 'Hold it for me', 'clearpost-simple-ai-auto-post' ),
		'drSwapTopic'           => __( 'Swap for another topic', 'clearpost-simple-ai-auto-post' ),
		'drCouldNotOpen'        => __( "I couldn't open this just now. Nothing about it has changed. Try again in a minute.", 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a day, such as "Tuesday, September 29". */
		'drLiveSinceLower'      => __( 'live since %s', 'clearpost-simple-ai-auto-post' ),
		'drItem'                => __( 'Item', 'clearpost-simple-ai-auto-post' ),
		'drPageFix'             => __( 'Page fix', 'clearpost-simple-ai-auto-post' ),
		'drNewPost'             => __( 'New post', 'clearpost-simple-ai-auto-post' ),
		'drShowInCalendar'      => __( 'Show in calendar', 'clearpost-simple-ai-auto-post' ),
		'drPrevItem'            => __( 'Previous item', 'clearpost-simple-ai-auto-post' ),
		'drNextItem'            => __( 'Next item', 'clearpost-simple-ai-auto-post' ),
		'close'                 => __( 'Close', 'clearpost-simple-ai-auto-post' ),
		'drWhyInPlan'           => __( "Why it's in the plan", 'clearpost-simple-ai-auto-post' ),
		'drWhatCover'           => __( "What I'll cover", 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a weekday, such as Tuesday. */
		'drWantInOut'           => __( 'Want something in or out? Tell me before %s and it goes into the draft.', 'clearpost-simple-ai-auto-post' ),
		'daysLong'              => array(
			__( 'Sunday', 'clearpost-simple-ai-auto-post' ),
			__( 'Monday', 'clearpost-simple-ai-auto-post' ),
			__( 'Tuesday', 'clearpost-simple-ai-auto-post' ),
			__( 'Wednesday', 'clearpost-simple-ai-auto-post' ),
			__( 'Thursday', 'clearpost-simple-ai-auto-post' ),
			__( 'Friday', 'clearpost-simple-ai-auto-post' ),
			__( 'Saturday', 'clearpost-simple-ai-auto-post' ),
		),
		'toolListPosts'         => __( 'Reading through your posts', 'clearpost-simple-ai-auto-post' ),
		'toolSearchPosts'       => __( 'Searching your existing posts', 'clearpost-simple-ai-auto-post' ),
		'toolPostContent'       => __( 'Studying a post in detail', 'clearpost-simple-ai-auto-post' ),
		'toolKeywords'          => __( 'Sorting keyword candidates', 'clearpost-simple-ai-auto-post' ),
		'toolGsc'               => __( 'Pulling your Search Console data', 'clearpost-simple-ai-auto-post' ),
		'toolSeeds'             => __( 'Locking in topics and seed keywords', 'clearpost-simple-ai-auto-post' ),
		'toolCalendar'          => __( 'Building your 30-day calendar', 'clearpost-simple-ai-auto-post' ),
		'toolPost'              => __( 'Finalizing your post', 'clearpost-simple-ai-auto-post' ),
		'toolWeb'               => __( 'Researching the web', 'clearpost-simple-ai-auto-post' ),
		'toolAsk'               => __( 'Checking in with you', 'clearpost-simple-ai-auto-post' ),
		'statusWorking'         => __( 'Working', 'clearpost-simple-ai-auto-post' ),
		'answerSubmitFailed'    => __( 'Answer submit failed', 'clearpost-simple-ai-auto-post' ),
		'turnReading'           => __( 'Reading your site', 'clearpost-simple-ai-auto-post' ),
		'turnResearching'       => __( 'Researching your market', 'clearpost-simple-ai-auto-post' ),
		'turnPlanning'          => __( 'Planning', 'clearpost-simple-ai-auto-post' ),
		'turnFirstPiece'        => __( 'First piece of work', 'clearpost-simple-ai-auto-post' ),
		'statusBuilding'        => __( 'Building your plan', 'clearpost-simple-ai-auto-post' ),
		'turnWorkingFirst'      => __( 'Working on your first piece', 'clearpost-simple-ai-auto-post' ),
		'turnFinishedReading'   => __( 'Finished reading', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a question number. 2: how many questions there are. */
		'nOfM'                  => __( '%1$s of %2$s', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a question number. */
		'questionN'             => __( 'Question %s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a question number. 2: how many questions there are. */
		'questionNOfM'          => __( 'Question %1$s of %2$s', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a step number. */
		'stepN'                 => __( 'Step %s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a number of minutes. 2: the answer chosen. */
		'noAnswerChose'         => saiap_js_plural( _n_noop( 'No answer after %1$s minute, so I chose %2$s', 'No answer after %1$s minutes, so I chose %2$s', 'clearpost-simple-ai-auto-post' ) ),
		'yourAnswer'            => __( 'Your answer', 'clearpost-simple-ai-auto-post' ),
		'somethingElse'         => __( 'Something else', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: the first answer key, such as A. 2: the last, such as D. */
		'keysWork'              => __( 'Keys %1$s to %2$s work too.', 'clearpost-simple-ai-auto-post' ),
		'waitForThis'           => __( "I'll wait for this one.", 'clearpost-simple-ai-auto-post' ),
		'noRush'                => __( 'No rush.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: an action, such as Connecting. 2: a countdown, such as "9 min 48 s". 3: the action as a verb, such as connect. */
		'needsYouTimed'         => __( '%1$s needs you, so if you\'re away I\'ll carry on without it in %2$s. You can %3$s later.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: an answer key, such as B. 2: a countdown, such as "9 min 48 s". */
		'noPickTimed'           => __( 'No pick from me on this one: you know your customers and I don\'t. If you\'re busy, I\'ll go with %1$s in %2$s.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: an answer key, such as B. 2: a countdown, such as "9 min 48 s". */
		'rushPickTimed'         => __( 'No rush. If you\'re busy, I\'ll go with %1$s in %2$s and you can change it later.', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a countdown, such as "9 min 48 s". */
		'rushTimed'             => __( 'No rush. If you\'re busy, I\'ll go ahead on my own in %s.', 'clearpost-simple-ai-auto-post' ),
		'myPick'                => __( 'My pick', 'clearpost-simple-ai-auto-post' ),
		'enterToSend'           => __( 'Enter to send. Shift and Enter for a new line.', 'clearpost-simple-ai-auto-post' ),
		'ownWordsHint'          => __( 'Tell me in your own words.', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: the answer she gave. */
		'answeredFromEmail'     => __( '%s, answered from the email', 'clearpost-simple-ai-auto-post' ),
		'ownAnswer'             => __( 'You wrote your own answer', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: an email address */
		'sentTo'                => __( 'Sent to %s', 'clearpost-simple-ai-auto-post' ),
		'sent'                  => __( 'Sent', 'clearpost-simple-ai-auto-post' ),
		'publishFailed'         => __( "That didn't finish, and your post is safe. Reload this page to see where it stands, or try again in a minute.", 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: the offer's title. 2: what she chose, such as "keep going, $99 a month". */
		'youChoseTo'            => __( '%1$s: You chose to %2$s', 'clearpost-simple-ai-auto-post' ),
		'repliedByEmail'        => __( 'Replied by email', 'clearpost-simple-ai-auto-post' ),
		'requestFailed'         => __( 'Request failed', 'clearpost-simple-ai-auto-post' ),
		'actMetaPending'        => __( 'Change the title and Google description of', 'clearpost-simple-ai-auto-post' ),
		'actMetaDone'           => __( 'Changed the title and Google description of', 'clearpost-simple-ai-auto-post' ),
		'actMetaKind'           => __( "changing a page's title and Google description", 'clearpost-simple-ai-auto-post' ),
		'actLinksPending'       => __( 'Link your older posts to', 'clearpost-simple-ai-auto-post' ),
		'actLinksDone'          => __( 'Linked older posts to', 'clearpost-simple-ai-auto-post' ),
		'actLinksKind'          => __( 'adding links between your pages', 'clearpost-simple-ai-auto-post' ),
		'actUpdatePending'      => __( 'Update', 'clearpost-simple-ai-auto-post' ),
		'actUpdateDone'         => __( 'Updated', 'clearpost-simple-ai-auto-post' ),
		'actUpdateKind'         => __( "rewriting a page's text", 'clearpost-simple-ai-auto-post' ),
		'actPostPending'        => __( 'Write a new post:', 'clearpost-simple-ai-auto-post' ),
		'actPostDone'           => __( 'Wrote a new post:', 'clearpost-simple-ai-auto-post' ),
		'actPostKind'           => __( 'publishing a post on its date', 'clearpost-simple-ai-auto-post' ),
		'actTrashPending'       => __( 'Move to the Trash:', 'clearpost-simple-ai-auto-post' ),
		'actTrashDone'          => __( 'Moved to the Trash:', 'clearpost-simple-ai-auto-post' ),
		'actTrashKind'          => __( "moving drafts I think you won't use to the Trash", 'clearpost-simple-ai-auto-post' ),
		'actPhotosPending'      => __( 'Describe photos that have none on', 'clearpost-simple-ai-auto-post' ),
		'actPhotosDone'         => __( 'Described photos on', 'clearpost-simple-ai-auto-post' ),
		'actPhotosKind'         => __( 'describing photos that have none', 'clearpost-simple-ai-auto-post' ),
		'actPlanPending'        => __( 'Change the plan:', 'clearpost-simple-ai-auto-post' ),
		'actPlanDone'           => __( 'Changed the plan:', 'clearpost-simple-ai-auto-post' ),
		'actPlanKind'           => __( 'changing the plan', 'clearpost-simple-ai-auto-post' ),
		'actRevertOwn'          => __( 'Put back my change to', 'clearpost-simple-ai-auto-post' ),
		'actRevertOwnKind'      => __( 'putting back my own change', 'clearpost-simple-ai-auto-post' ),
		'actOtherKind'          => __( 'changes of this kind', 'clearpost-simple-ai-auto-post' ),
		'noteReverted'          => __( 'You undid this. It is off the page now.', 'clearpost-simple-ai-auto-post' ),
		'noteFailed'            => __( 'This did not run. Nothing on the page changed.', 'clearpost-simple-ai-auto-post' ),
		'trashOff'              => __( "Your site has the WordPress Trash turned off, so I won't move it: nothing would be kept.", 'clearpost-simple-ai-auto-post' ),
		'trashKeepWhile'        => __( 'It stays in your WordPress Trash for a while, and Undo puts it back as a draft.', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a number of days. */
		'trashKeepFor'          => saiap_js_plural( _n_noop( 'It stays in your WordPress Trash for %s day, and Undo puts it back as a draft.', 'It stays in your WordPress Trash for %s days, and Undo puts it back as a draft.', 'clearpost-simple-ai-auto-post' ) ),
		'askUpdatePage'         => __( 'May I update this page?', 'clearpost-simple-ai-auto-post' ),
		'keepPage'              => __( 'Nothing changes on your site until you allow it. Your current page is kept, so you can put it back in one click.', 'clearpost-simple-ai-auto-post' ),
		'keepPageShort'         => __( 'Nothing changes until you allow it. Your current page is kept, one click to put back.', 'clearpost-simple-ai-auto-post' ),
		'askPublishPost'        => __( 'May I publish this post?', 'clearpost-simple-ai-auto-post' ),
		'keepDraft'             => __( "It's already in WordPress under Posts, as a draft. Edit it there if you like; I'll pick up your changes.", 'clearpost-simple-ai-auto-post' ),
		'pillDraftWp'           => __( 'Draft in WordPress', 'clearpost-simple-ai-auto-post' ),
		'srcNotPublished'       => __( 'Not published', 'clearpost-simple-ai-auto-post' ),
		'askTrashDraft'         => __( 'May I move this draft to the Trash?', 'clearpost-simple-ai-auto-post' ),
		'srcDraftNever'         => __( 'A draft, never published', 'clearpost-simple-ai-auto-post' ),
		'askAddLinks'           => __( 'May I add links between your pages?', 'clearpost-simple-ai-auto-post' ),
		'askDescribePhotos'     => __( 'May I describe photos that have none?', 'clearpost-simple-ai-auto-post' ),
		'askPutTitleBack'       => __( 'May I put your title back?', 'clearpost-simple-ai-auto-post' ),
		'askWritePost'          => __( 'May I write this post?', 'clearpost-simple-ai-auto-post' ),
		'keepUnwritten'         => __( "I haven't written it yet, so there is no draft to read. Allow it and I put it on today's plan and write it.", 'clearpost-simple-ai-auto-post' ),
		'pillNotWritten'        => __( 'Not written yet', 'clearpost-simple-ai-auto-post' ),
		'srcNotOnCalendar'      => __( 'Not on your calendar yet', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a time, such as 9:00 AM. 2: the same time without AM or PM. 3: the second time slot. */
		'slotKeep'              => __( 'It\'s a draft in your Posts. Posts go out at %1$s; allow it after %2$s and it goes out in the %3$s slot today.', 'clearpost-simple-ai-auto-post' ),
		'myRewrite'             => __( 'My rewrite', 'clearpost-simple-ai-auto-post' ),
		'myChange'              => __( 'My change', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: "My rewrite" or "My change". 2: a date, such as Oct 3. */
		'mineLiveSince'         => __( '%1$s, live since %2$s', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: "My rewrite" or "My change". */
		'mineLive'              => __( '%s, live', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a date, such as October 3. */
		'followsKeepOn'         => __( 'Nothing changes until you choose. Revert puts back your page from before %s, exactly as it was.', 'clearpost-simple-ai-auto-post' ),
		'followsKeep'           => __( 'Nothing changes until you choose. Revert puts back your page from before my change, exactly as it was.', 'clearpost-simple-ai-auto-post' ),
		'howInGoogle'           => __( 'How it looks in Google', 'clearpost-simple-ai-auto-post' ),
		'onThePage'             => __( 'On the page', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a version number. */
		'showVersion'           => __( 'Show version %s', 'clearpost-simple-ai-auto-post' ),
		'previewWholePage'      => __( 'Preview the whole page', 'clearpost-simple-ai-auto-post' ),
		'openInEditor'          => __( 'Open in the WordPress editor', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a number of photos. */
		'seeAllN'               => __( 'See all %s', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a number of links. */
		'showLinksN'            => saiap_js_plural( _n_noop( 'Show me the %s link', 'Show me the %s links', 'clearpost-simple-ai-auto-post' ) ),
		/* translators: %s: the words of a link. */
		'linksWithQuoted'       => __( 'links with “%s”', 'clearpost-simple-ai-auto-post' ),
		'kindWritePublish'      => __( 'writing and publishing a post', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: the title of a draft. */
		'moveToTrashLabel'      => __( 'Move to the Trash: %s', 'clearpost-simple-ai-auto-post' ),
		'kindPageFix'           => __( 'page fix', 'clearpost-simple-ai-auto-post' ),
		'kindPost'              => __( 'post', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: "page fix" or "post". 2: its short title. */
		'savedTomorrowAsks'     => __( 'Tomorrow\'s %1$s (%2$s) waits until then, and I\'ll show it to you for your OK when I\'m back. It isn\'t lost.', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: "page fix" or "post". 2: its short title. */
		'savedTomorrow'         => __( 'Tomorrow\'s %1$s (%2$s) waits until then. It isn\'t lost.', 'clearpost-simple-ai-auto-post' ),
		'savedNothingLost'      => __( 'Nothing planned is lost.', 'clearpost-simple-ai-auto-post' ),
		'savedLastReading'      => __( 'Last reading', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: a number of clicks. 2: a date, such as Sep 25. */
		'savedClicksLoaded'     => __( '%1$s clicks, last 28 days, loaded %2$s', 'clearpost-simple-ai-auto-post' ),
		'savedLatest'           => __( 'Latest', 'clearpost-simple-ai-auto-post' ),
		'savedCantLoad'         => __( "Can't load right now", 'clearpost-simple-ai-auto-post' ),
		'yourTarget'            => __( 'Your target', 'clearpost-simple-ai-auto-post' ),
		'savedCopy'             => __( 'Saved copy', 'clearpost-simple-ai-auto-post' ),
		'comingUp'              => __( 'Coming up', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a day, such as "Thu, Oct 1". */
		'tomorrowDay'           => __( 'Tomorrow, %s', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: the title of a page. */
		'pageFixTitle'          => __( 'Page fix: %s', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: the short title of a post. */
		'draftForYou'           => __( '%s, a draft for you', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: the title of a post. */
		'newPostTitle'          => __( 'New post: %s', 'clearpost-simple-ai-auto-post' ),
		'cantReach'             => __( "Can't reach ClearPost", 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: when the copy was saved. */
		'savedCopyFrom'         => __( 'Saved copy from %s', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: when the copy was saved. */
		'cantReachServersAt'    => __( "Can't reach ClearPost's servers. This is the copy of your chat saved in your WordPress at %s.", 'clearpost-simple-ai-auto-post' ),
		'cantReachServers'      => __( "Can't reach ClearPost's servers. This is the copy of your chat saved in your WordPress.", 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a countdown, as minutes:seconds. */
		'tryingAgainIn'         => __( 'Trying again in %s', 'clearpost-simple-ai-auto-post' ),
		'tryNow'                => __( 'Try now', 'clearpost-simple-ai-auto-post' ),
		'calmUnavailable'       => __( 'Unavailable', 'clearpost-simple-ai-auto-post' ),
		'savedUnavailable'      => __( "Sending me messages, today's live status, and your latest Search Console numbers.", 'clearpost-simple-ai-auto-post' ),
		'calmSafe'              => __( "What's safe", 'clearpost-simple-ai-auto-post' ),
		'savedSafeLead'         => __( 'Your site, and everything on it.', 'clearpost-simple-ai-auto-post' ),
		'savedSafeRest'         => __( "What's live stays live, and nothing on your site changes while ClearPost is unreachable.", 'clearpost-simple-ai-auto-post' ),
		'calmWhatNext'          => __( 'What happens next', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a sentence about what waits, such as "Nothing planned is lost." */
		'savedReconnects'       => __( 'It reconnects by itself every 30 seconds. %s', 'clearpost-simple-ai-auto-post' ),
		'savedPlaceholder'      => __( 'Write here. It sends as soon as ClearPost is back.', 'clearpost-simple-ai-auto-post' ),
		'savedHint'             => __( 'Messages you write now are kept in your WordPress and sent on reconnect.', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: an email address. */
		'fixEmailTo'            => __( "Reconnect by signing in. I'll email a link to %s, the address you subscribed with. One click and I carry on.", 'clearpost-simple-ai-auto-post' ),
		'fixEmail'              => __( "Reconnect by signing in. I'll email a link to the address you subscribed with. One click and I carry on.", 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: an email address. */
		'fixEmailedTo'          => __( 'Reconnect by signing in. I emailed a link to %s, the address you subscribed with. One click and I carry on.', 'clearpost-simple-ai-auto-post' ),
		'fixEmailed'            => __( 'Reconnect by signing in. I emailed a link to the address you subscribed with. One click and I carry on.', 'clearpost-simple-ai-auto-post' ),
		'fixEmailFailed'        => __( "Reconnect by signing in. The email didn't go out just now. Press the button again, or write to support@clearpostplugin.com.", 'clearpost-simple-ai-auto-post' ),
		'waitingReconnect'      => __( 'Waiting for you to reconnect', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: the site's domain. */
		'trialFineOn'           => __( "Your trial is fine. I can't work on %s right now, because I can't confirm it from this WordPress. That usually happens after a site is restored from a backup or moved, and it's quick to fix.", 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: the site's domain. */
		'subFineOn'             => __( "Your subscription is fine. I can't work on %s right now, because I can't confirm it from this WordPress. That usually happens after a site is restored from a backup or moved, and it's quick to fix.", 'clearpost-simple-ai-auto-post' ),
		'copySafeLead'          => __( 'Everything on your site.', 'clearpost-simple-ai-auto-post' ),
		'copySafeRest'          => __( 'Nothing was changed or removed. Your plan, target and history are all here.', 'clearpost-simple-ai-auto-post' ),
		'calmWaiting'           => __( "What's waiting", 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: "page fix" or "post". 2: its short title. */
		'copyTomorrowWaits'     => __( 'Tomorrow\'s %1$s, %2$s, waits until you reconnect. Nothing is skipped.', 'clearpost-simple-ai-auto-post' ),
		'copyPlanWaits'         => __( 'Your plan waits until you reconnect. Nothing is skipped.', 'clearpost-simple-ai-auto-post' ),
		'calmHowFix'            => __( 'How to fix it', 'clearpost-simple-ai-auto-post' ),
		'emailSignIn'           => __( 'Email me a sign-in link', 'clearpost-simple-ai-auto-post' ),
		'stillStuck'            => __( 'Still stuck?', 'clearpost-simple-ai-auto-post' ),
		'yourSubscription'      => __( 'Your subscription', 'clearpost-simple-ai-auto-post' ),
		'signInNeeded'          => __( 'Sign-in needed', 'clearpost-simple-ai-auto-post' ),
		'subscription'          => __( 'Subscription', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: the site's domain. */
		'trialActiveFor'        => __( 'Trial active for %s', 'clearpost-simple-ai-auto-post' ),
		/* translators: 1: the site's domain. 2: the date of the next charge. */
		'activeForNext'         => __( 'Active for %1$s, next charge %2$s', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: the site's domain. */
		'activeFor'             => __( 'Active for %s', 'clearpost-simple-ai-auto-post' ),
		'thisWordPress'         => __( 'This WordPress', 'clearpost-simple-ai-auto-post' ),
		'needsSignIn'           => __( 'Needs a sign-in', 'clearpost-simple-ai-auto-post' ),
		'work'                  => __( 'Work', 'clearpost-simple-ai-auto-post' ),
		'waitingUntilReconnect' => __( 'Waiting until you reconnect', 'clearpost-simple-ai-auto-post' ),
		'nextCheckIn'           => __( 'Next check-in', 'clearpost-simple-ai-auto-post' ),
		/* translators: Words between ** and ** are the tab names, shown in bold. Keep the ** marks around each translated name. */
		'tabsChanged'           => __( 'The tabs changed. **Dashboard** is now **Home**, and your calendar has its own tab, **Calendar**.', 'clearpost-simple-ai-auto-post' ),
		/* translators: Words between ** and ** are the tab names, shown in bold. Keep the ** marks around each translated name. */
		'tabsChangedMore'       => __( '**Work** is now **Results**, and **Generate** is now **Write a post**. What I know about you is in **What I understand about you**, on the right. Your plan, billing and AI assistants are in **Settings**.', 'clearpost-simple-ai-auto-post' ),
		'projectionLabel'       => __( 'Your projection', 'clearpost-simple-ai-auto-post' ),
		'notStarted'            => __( 'Not started', 'clearpost-simple-ai-auto-post' ),
		'oneQuestion'           => __( 'One question', 'clearpost-simple-ai-auto-post' ),
		'skip'                  => __( 'Skip', 'clearpost-simple-ai-auto-post' ),
		'skipAnswer'            => __( "I'd rather skip this one. Go with your best guess.", 'clearpost-simple-ai-auto-post' ),
		'change'                => __( 'Change', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a day and time, such as "Sunday, 8:20 AM". */
		'sentAt'                => __( 'Sent %s', 'clearpost-simple-ai-auto-post' ),
		'allowedOnceLabel'      => __( 'You allowed this once', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a weekday, such as Thursday. */
		'openUntil'             => __( 'Open until the end of %s', 'clearpost-simple-ai-auto-post' ),
		'stillOpen'             => __( 'Still open', 'clearpost-simple-ai-auto-post' ),
		'projReplaced'          => __( 'Replaced by the change below', 'clearpost-simple-ai-auto-post' ),
		'projTargetSet'         => __( 'Target set. Your plan is under way.', 'clearpost-simple-ai-auto-post' ),
		'projWaitBelow'         => __( 'Waiting for your go-ahead below', 'clearpost-simple-ai-auto-post' ),
		'changedAfterPick'      => __( 'Changed answer, after my pick', 'clearpost-simple-ai-auto-post' ),
		'changedAnswer'         => __( 'Changed answer', 'clearpost-simple-ai-auto-post' ),
		'answerFromEmail'       => __( 'Your answer, from the email', 'clearpost-simple-ai-auto-post' ),
		'queuedNote'            => __( 'Kept in your WordPress. It sends when ClearPost is back.', 'clearpost-simple-ai-auto-post' ),
		'readNext'              => __( "I'll read this as soon as this step finishes", 'clearpost-simple-ai-auto-post' ),
		'linkExpired'           => __( 'That link in the email has expired, so nothing was sent. Answer here instead.', 'clearpost-simple-ai-auto-post' ),
		'linkRefused'           => __( "That link in the email didn't work for this site, so nothing was sent. Answer here instead.", 'clearpost-simple-ai-auto-post' ),
		'calOverSilent'         => __( 'Your plan fills in here once I start reading your site.', 'clearpost-simple-ai-auto-post' ),
		'calOverReading'        => __( 'Your plan fills in here, day by day, once I have asked my questions and done the research. About 10 minutes.', 'clearpost-simple-ai-auto-post' ),
		'calOverResearch'       => __( 'Your plan lands here in a few minutes, as soon as the research is done.', 'clearpost-simple-ai-auto-post' ),
		'statusReadingWp'       => __( 'Reading your site from WordPress', 'clearpost-simple-ai-auto-post' ),
		'statusRebuilding'      => __( 'Rebuilding your plan', 'clearpost-simple-ai-auto-post' ),
		'statusStopped'         => __( 'Stopped', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a time, such as 4:10. */
		'retryingAt'            => __( 'Trying again by myself at %s', 'clearpost-simple-ai-auto-post' ),
		'statusWaiting'         => __( 'Waiting for you', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a countdown, such as "9 min 48 s". */
		'continueWithout'       => __( "I'll continue without it in %s", 'clearpost-simple-ai-auto-post' ),
		'statusGoAhead'         => __( 'Waiting for your go-ahead', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a time, such as 10:11 AM. */
		'readyAt'               => __( 'Ready at %s', 'clearpost-simple-ai-auto-post' ),
		'statusFirstLive'       => __( 'Your first fix is live', 'clearpost-simple-ai-auto-post' ),
		'statusFinished'        => __( 'Setup finished', 'clearpost-simple-ai-auto-post' ),
		'statusGettingStarted'  => __( 'Getting started', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: the time setup started, such as 10:02 AM. */
		'startedOnly'           => __( 'started %s', 'clearpost-simple-ai-auto-post' ),
		'calmWhat'              => __( 'What happened', 'clearpost-simple-ai-auto-post' ),
		'silentWhat'            => __( "I haven't sent a single step in over a minute. Usually the connection between your WordPress and ClearPost dropped without saying so.", 'clearpost-simple-ai-auto-post' ),
		'silentSafe'            => __( "Nothing has been read or written yet. If the hold-up is on our side, we add the time back to your trial, so your 7 days don't run down while you wait. To have a person look at it with you, write to support@clearpostplugin.com.", 'clearpost-simple-ai-auto-post' ),
		'calmDo'                => __( 'What to do', 'clearpost-simple-ai-auto-post' ),
		'silentDo'              => __( "Reconnect. It picks up from the start and takes a few seconds. If it comes back the same, write to support; I'll have logged where it stopped.", 'clearpost-simple-ai-auto-post' ),
		'reconnect'             => __( 'Reconnect', 'clearpost-simple-ai-auto-post' ),
		'typeWhileWorking'      => __( "You can type while I work. I'll read it at my next step.", 'clearpost-simple-ai-auto-post' ),
		'published'             => __( 'Published', 'clearpost-simple-ai-auto-post' ),
		'wrote'                 => __( 'Wrote', 'clearpost-simple-ai-auto-post' ),
		'pageStays'             => __( 'Your intro and products stay as they are. Then:', 'clearpost-simple-ai-auto-post' ),
		'revertInstead'         => __( 'Revert instead', 'clearpost-simple-ai-auto-post' ),
		'whyThis'               => __( 'Why this?', 'clearpost-simple-ai-auto-post' ),
		'preview'               => __( 'Preview', 'clearpost-simple-ai-auto-post' ),
		'previewNow'            => __( 'Now', 'clearpost-simple-ai-auto-post' ),
		'previewAfter'          => __( 'After this fix', 'clearpost-simple-ai-auto-post' ),
		'builtOn'               => __( 'Built on what you told me', 'clearpost-simple-ai-auto-post' ),
		'waitingPill'           => __( 'Waiting for you', 'clearpost-simple-ai-auto-post' ),
		'forYouPill'            => __( 'For you', 'clearpost-simple-ai-auto-post' ),
		'notLiveYet'            => __( 'Not live yet', 'clearpost-simple-ai-auto-post' ),
		'previewNowH'           => __( 'Now on your site', 'clearpost-simple-ai-auto-post' ),
		'previewAfterH'         => __( 'After this fix', 'clearpost-simple-ai-auto-post' ),
		'view'                  => __( 'View', 'clearpost-simple-ai-auto-post' ),
		'askedChange'           => __( 'You asked for a change', 'clearpost-simple-ai-auto-post' ),
		'pillNotConfirmed'      => __( 'Subscription active · sign-in needed', 'clearpost-simple-ai-auto-post' ),
		'statusPaused'          => __( 'Paused', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a date, such as "Saturday, September 26". */
		'trialEndedOn'          => __( 'Trial ended %s', 'clearpost-simple-ai-auto-post' ),
		'statusStoppedTrial'    => __( 'Stopped until you subscribe', 'clearpost-simple-ai-auto-post' ),
		/* translators: %s: a date, such as Dec 1. */
		'statusStoppedUntil'    => __( 'Stopped until %s', 'clearpost-simple-ai-auto-post' ),
		'statusWriting'         => __( 'Writing your first post', 'clearpost-simple-ai-auto-post' ),
		'statusSubscribed'      => __( 'Subscribed', 'clearpost-simple-ai-auto-post' ),
		'statusReplied'         => __( 'Replied just now', 'clearpost-simple-ai-auto-post' ),
		'statusQuiet'           => __( 'Nothing needs you right now', 'clearpost-simple-ai-auto-post' ),
		'statusQuietShort'      => __( 'Nothing needs you', 'clearpost-simple-ai-auto-post' ),
		'chatLoading'           => __( 'Loading what ClearPost has done on your site...', 'clearpost-simple-ai-auto-post' ),
		'writingFirstRow'       => __( 'Writing your first post', 'clearpost-simple-ai-auto-post' ),
	);
}

/**
 * Render the mount point for the streaming narration UI.
 *
 * Called by dashboard.php in place of the calendar grid while setup runs
 * (`setup`), and above the calendar once setup is over (`dashboard`), where
 * the same view is the always-on chat.
 *
 * @param string $mode `setup` or `dashboard`.
 */
function saiap_render_setup_stream_mount( $mode = 'setup' ) {
	$license_key = saiap_setup_stream_get_license_key();
	if ( empty( $license_key ) ) {
		return;
	}
	$mode = 'dashboard' === $mode ? 'dashboard' : 'setup';
	$text = 'dashboard' === $mode
		? __( 'Loading what ClearPost has done on your site...', 'clearpost-simple-ai-auto-post' )
		: __( 'Setting up your account...', 'clearpost-simple-ai-auto-post' );
	// The skeleton inside the root is replaced by ReactDOM.render() once the
	// bundle loads. Without it the page is blank in that gap, which is the
	// moment right after the Search Console hand-off, and customers refreshed.
	echo '<div id="saiap-setup-stream-root" class="saiap-setup-stream-root saiap-setup-stream-root--' . esc_attr( $mode ) . '" data-mode="' . esc_attr( $mode ) . '">'
		. '<div class="saiap-stream-boot-loader">'
		. '<div class="saiap-stream-boot-spinner"></div>'
		. '<p class="saiap-stream-boot-text" data-cp="event">' . esc_html( $text ) . '</p>'
		. '</div>'
		. '</div>';
}

/**
 * The posts ClearPost wrote on this site, newest first, for the Dashboard chat.
 *
 * Read from WordPress itself, so it is true whatever the backend says. Every
 * post ClearPost delivers carries `_clearpost_calendar_item_id` (N30): the
 * push sends it with the post's meta and the pull sets it. It never carries
 * `_saiap_generated_at`, which only Write a post and the old first-post draft
 * set, so asking for that key alone left the first post out of the chat.
 * `at` is when ClearPost wrote it, in epoch milliseconds.
 *
 * @return array[]
 */
function saiap_chat_recent_posts() {
	$posts = get_posts(
		array(
			'post_type'      => 'post',
			'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'posts_per_page' => 30,
			// Newest written first: a delivered post's date can be the day it is scheduled for.
			'orderby'        => 'ID',
			'order'          => 'DESC',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'OR',
				array(
					'key'     => '_clearpost_calendar_item_id',
					'compare' => 'EXISTS',
				),
				array(
					'key'     => '_saiap_generated_at',
					'compare' => 'EXISTS',
				),
			),
		)
	);

	$out = array();
	foreach ( $posts as $post ) {
		// Stored with current_time( 'mysql' ), which is the site's local time. A pulled post says when it was pulled.
		$local = get_post_meta( $post->ID, '_saiap_generated_at', true );
		if ( ! $local ) {
			$local = get_post_meta( $post->ID, '_clearpost_pulled_at', true );
		}
		$at    = $local ? strtotime( get_gmt_from_date( $local ) . ' UTC' ) : strtotime( $post->post_date_gmt . ' UTC' );
		$out[] = array(
			'id'          => (int) $post->ID,
			'title'       => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
			'status'      => $post->post_status,
			'at'          => $at ? $at * 1000 : null,
			'publishAt'   => strtotime( $post->post_date_gmt . ' UTC' ) * 1000,
			'url'         => 'publish' === $post->post_status ? get_permalink( $post ) : get_edit_post_link( $post->ID, 'raw' ),
		);
	}
	return $out;
}

/**
 * AJAX: the posts ClearPost wrote, for the Dashboard chat (on load and on
 * each poll).
 */
function saiap_ajax_chat_posts() {
	check_ajax_referer( 'saiap_setup_stream', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
	}

	wp_send_json_success( array( 'posts' => saiap_chat_recent_posts() ) );
}
add_action( 'wp_ajax_saiap_chat_posts', 'saiap_ajax_chat_posts' );

/**
 * When this user's visit before this one ended: the start of "since you were last here". A page loaded within 30
 * minutes of the chat last showing them their history is the same visit (a reload, a payment's return), so it keeps
 * the visit's own starting point instead of starting again from a minute ago.
 *
 * @return int Unix time, 0 when they have never opened the chat.
 */
function saiap_chat_visit_last_seen() {
	$user = get_current_user_id();
	$last = (int) get_user_meta( $user, 'saiap_chat_last_seen', true );
	if ( $last && time() - $last < 30 * MINUTE_IN_SECONDS ) {
		return (int) get_user_meta( $user, 'saiap_chat_visit_from', true );
	}
	update_user_meta( $user, 'saiap_chat_visit_from', $last );
	return $last;
}

/**
 * AJAX: the Dashboard chat has shown this user their history, so the next
 * visit's "since you were last here" starts from now. Called only after the
 * history loaded, so a failed load does not swallow what was new.
 */
function saiap_ajax_chat_seen() {
	check_ajax_referer( 'saiap_setup_stream', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
	}

	update_user_meta( get_current_user_id(), 'saiap_chat_last_seen', time() );
	// She has seen the line about the tabs (mock 7.7): once is enough.
	delete_option( 'saiap_tabs_changed_note' );

	wp_send_json_success();
}
add_action( 'wp_ajax_saiap_chat_seen', 'saiap_ajax_chat_seen' );

/**
 * AJAX: Issue a stream token so the browser can open the SSE connection
 * and call the answer endpoint. Short-lived (5 min) per /api/trial/setup/token.
 */
function saiap_ajax_setup_stream_token() {
	check_ajax_referer( 'saiap_setup_stream', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
	}

	$license_key = saiap_setup_stream_get_license_key();
	$domain      = saiap_get_server_host();

	if ( empty( $license_key ) || empty( $domain ) ) {
		wp_send_json_error( array( 'message' => 'Missing license or domain' ), 400 );
	}

	$response = wp_remote_post(
		SAIAP_PREMIUM_API_URL . '/api/trial/setup/token',
		array(
			'timeout' => 10,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode(
				array(
					'license_key' => $license_key,
					'domain'      => $domain,
				)
			),
		)
	);

	// The Dashboard chat asks for the saved copy (agent-saved-copy.php): with
	// no token, the setup session it last replayed is drawn from WordPress.
	$saved      = ! empty( $_POST['saved'] );
	$saved_copy = $saved ? saiap_agent_saved_get() : array();
	$status     = is_wp_error( $response ) ? 503 : (int) wp_remote_retrieve_response_code( $response );
	$body       = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
	if ( $saved && ! empty( $saved_copy['setup'] ) && empty( $body['token'] ) ) {
		$state = saiap_agent_saved_state( $status, true );
		if ( '' !== $state ) {
			wp_send_json_success(
				array(
					'saved'  => saiap_agent_saved_meta( $state ),
					'events' => $saved_copy['setup'],
				)
			);
		}
	}

	if ( is_wp_error( $response ) ) {
		wp_send_json_error( array( 'message' => 'Token issue failed: ' . $response->get_error_message() ) );
	}

	if ( empty( $body['token'] ) ) {
		$error_msg = ! empty( $body['error'] ) ? $body['error'] : 'Token issue failed';
		wp_send_json_error( array( 'message' => $error_msg ), wp_remote_retrieve_response_code( $response ) );
	}

	wp_send_json_success(
		array(
			'token'     => $body['token'],
			'expiresIn' => isset( $body['expiresIn'] ) ? (int) $body['expiresIn'] : 300,
			'apiBase'   => str_replace( 'host.docker.internal', 'localhost', SAIAP_PREMIUM_API_URL ),
			'domain'    => $domain,
		)
	);
}
add_action( 'wp_ajax_saiap_setup_stream_token', 'saiap_ajax_setup_stream_token' );

/**
 * AJAX: Submit the user's answer to the pending confirmation question.
 * Proxies to POST /api/trial/setup/answer on the backend.
 */
function saiap_ajax_setup_stream_answer() {
	check_ajax_referer( 'saiap_setup_stream', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
	}

	$token  = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
	$answer = isset( $_POST['answer'] ) ? sanitize_textarea_field( wp_unslash( $_POST['answer'] ) ) : '';
	$domain = saiap_get_server_host();

	if ( empty( $token ) || '' === $answer ) {
		wp_send_json_error( array( 'message' => 'Missing token or answer' ), 400 );
	}

	$response = wp_remote_post(
		SAIAP_PREMIUM_API_URL . '/api/trial/setup/answer',
		array(
			'timeout' => 10,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode(
				array(
					'domain' => $domain,
					'token'  => $token,
					'answer' => $answer,
				)
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		wp_send_json_error( array( 'message' => 'Answer submit failed: ' . $response->get_error_message() ) );
	}

	$status = wp_remote_retrieve_response_code( $response );
	$body   = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( 200 !== $status ) {
		$error_msg = ! empty( $body['error'] ) ? $body['error'] : 'Answer submit failed';
		wp_send_json_error( array( 'message' => $error_msg ), $status );
	}

	// The customer confirmed. The dashboard reads this to show "1 Post
	// Generating" instead of "0 Posts Generated" while the backend writes the
	// post. Cleared when the first post lands (trial.php).
	update_option( 'saiap_first_post_confirmed', 1 );

	wp_send_json_success( $body );
}
add_action( 'wp_ajax_saiap_setup_stream_answer', 'saiap_ajax_setup_stream_answer' );

/**
 * AJAX: hold or release the open setup question's timer while the customer types her own answer.
 * Proxies to POST /api/trial/setup/typing on the backend (a 60-second hold, renewed while she types).
 */
function saiap_ajax_setup_stream_typing() {
	check_ajax_referer( 'saiap_setup_stream', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
	}

	$token       = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
	$tool_use_id = isset( $_POST['tool_use_id'] ) ? sanitize_text_field( wp_unslash( $_POST['tool_use_id'] ) ) : '';
	$typing      = isset( $_POST['typing'] ) && '1' === $_POST['typing'];

	if ( empty( $token ) || '' === $tool_use_id ) {
		wp_send_json_error( array( 'message' => 'Missing token or question' ), 400 );
	}

	$response = wp_remote_post(
		SAIAP_PREMIUM_API_URL . '/api/trial/setup/typing',
		array(
			'timeout' => 10,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode(
				array(
					'domain'      => saiap_get_server_host(),
					'token'       => $token,
					'tool_use_id' => $tool_use_id,
					'typing'      => $typing,
				)
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		wp_send_json_error( array( 'message' => 'Typing update failed: ' . $response->get_error_message() ) );
	}

	$status = wp_remote_retrieve_response_code( $response );
	$body   = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( 200 !== $status ) {
		// The question was answered or timed out meanwhile: nothing to hold, and nothing for her to fix.
		wp_send_json_success( array( 'paused' => false ) );
	}

	wp_send_json_success( $body );
}
add_action( 'wp_ajax_saiap_setup_stream_typing', 'saiap_ajax_setup_stream_typing' );
