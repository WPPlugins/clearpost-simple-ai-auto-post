<?php
/**
 * Results (the old Work tab)
 *
 * The whole site over time against the target, the pages then and now, the
 * searches tracked, then everything the agent did (mock 7.3, 7.3b). No change
 * gets a verdict here (Christian, 2026-10-07). The browser draws it from
 * `GET /api/site-agent/results`, read through saiap_results_load below.
 *
 * The feed read (saiap_work_feed_load) and the decision write
 * (saiap_work_feed_decide) also live here; the Dashboard chat uses both.
 *
 * The licence key is read here and never reaches the browser. Every AJAX
 * handler checks the nonce first, then the capability.
 *
 * @package Simple_Ai_Auto_Post
 * @since 2.0.76
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Return the license or trial key for this install, mirroring the setup stream
 * helper so both modules stay aligned.
 *
 * @return string
 */
function saiap_work_feed_get_license_key() {
	$key = get_option( 'saiap_license_key', '' );
	if ( empty( $key ) ) {
		$key = get_option( 'saiap_trial_license_key', '' );
	}
	return $key;
}

/**
 * The one error shape this tab sends the browser.
 *
 * WHAT WENT WRONG, THEN WHAT TO DO, THEN THE PLUMBING, AND IN THAT ORDER.
 * `$response->get_error_message()` used to go straight to the customer, so a
 * dropped connection read "cURL error 52: Empty reply from server" and a 401
 * read the backend's own two words, "invalid license". Neither says whether
 * the site is damaged, neither says what to do next, and the one failure on
 * this tab the customer can actually fix did not say where the fix lives.
 *
 * `detail` is kept, because support needs the cURL code and the HTTP status.
 * It is behind a control in the browser rather than in front of the sentence.
 *
 * `message` stays the headline, so anything that reads only `message` (the
 * shape every other AJAX handler in this plugin sends) still reads something
 * true.
 *
 * @param string      $kind    'licence', 'unreachable' or 'backend'. The browser
 *                             draws the Premium tab link on 'licence' alone.
 * @param string      $message The headline, in the customer's terms.
 * @param string      $next    What they can do, and what is safe meanwhile.
 * @param string|null $detail  The transport or backend string, for support.
 * @param int         $status  HTTP status for the AJAX response.
 */
function saiap_work_feed_send_error( $kind, $message, $next, $detail, $status ) {
	wp_send_json_error(
		array(
			'kind'    => $kind,
			'message' => $message,
			'next'    => $next,
			'detail'  => $detail,
		),
		$status
	);
}

/**
 * Enqueue work feed assets on the ClearPost page.
 *
 * Every asset enqueue on this plugin keys off the single toplevel_page_saiap
 * hook, so the feed is a tab rather than a submenu page.
 *
 * @param string $hook The current admin page hook.
 */
function saiap_enqueue_work_feed( $hook ) {
	if ( 'toplevel_page_saiap' !== $hook ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Tab navigation in admin doesn't require nonce
	$tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : '';
	if ( 'results' !== $tab ) {
		return;
	}

	$license_key = saiap_work_feed_get_license_key();
	if ( empty( $license_key ) ) {
		return;
	}

	$plugin_dir = plugin_dir_path( dirname( __FILE__ ) );
	$plugin_url = plugin_dir_url( dirname( __FILE__ ) );

	$bundle_path = $plugin_dir . 'assets/js/dist/work-feed.bundle.js';
	$css_path    = $plugin_dir . 'assets/css/work-feed.css';

	if ( file_exists( $css_path ) ) {
		wp_enqueue_style(
			'saiap-work-feed',
			$plugin_url . 'assets/css/work-feed.css',
			array( 'saiap-agent-surface-wp' ),
			filemtime( $css_path )
		);
	}

	if ( ! file_exists( $bundle_path ) ) {
		return;
	}

	wp_enqueue_script(
		'saiap-work-feed',
		$plugin_url . 'assets/js/dist/work-feed.bundle.js',
		array( 'wp-element' ),
		filemtime( $bundle_path ),
		true
	);

	// Results reads `GET /api/site-agent/results` through saiap_results_load, and
	// its Track switch goes through saiap_results_track. Dates are drawn in the
	// site's own zone.
	wp_localize_script(
		'saiap-work-feed',
		'saiapWorkFeed',
		array(
			'ajaxurl'      => admin_url( 'admin-ajax.php' ),
			'nonce'        => wp_create_nonce( 'saiap_work_feed' ),
			'trialNonce'   => wp_create_nonce( 'saiap_trial_nonce' ),
			'domain'       => saiap_get_server_host(),
			'timezone'     => wp_timezone_string(),
			// Where a licence the backend refuses gets fixed.
			'premiumUrl'   => admin_url( 'admin.php?page=saiap&tab=premium' ),
			// Where "Open on Home", "Ask about this in the chat" and a Revert go.
			'dashboardUrl' => admin_url( 'admin.php?page=saiap&tab=home' ),
			// "See all 31": the photos it described, in the Media Library.
			'mediaUrl'     => admin_url( 'upload.php?mode=list' ),
			// Connect Search Console from Results itself, the same start as Settings, back to Results (Christian, 2026-11-09).
			'gscConnectUrl' => function_exists( 'saiap_gsc_connect_url' ) ? saiap_gsc_connect_url( admin_url( 'admin.php?page=saiap&tab=results' ) ) : '',
			// The trial ended: Revert and the Track switch are off, as the backend refuses them (access_ended).
			'readOnly'     => function_exists( 'saiap_dashboard_chat_read_only' ) && saiap_dashboard_chat_read_only(),
			// Results' own words (work-feed.js), so the translation template lists them (the
			// 2.1.70 claim) and a translation reaches the screen without a rebuild. The JS
			// keeps each English string as its own fallback.
			'i18n'         => array(
				// The calendar's own names, not the browser's locale or zone.
				'months'                  => array(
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
				'daysShort'               => array(
					__( 'Sun', 'clearpost-simple-ai-auto-post' ),
					__( 'Mon', 'clearpost-simple-ai-auto-post' ),
					__( 'Tue', 'clearpost-simple-ai-auto-post' ),
					__( 'Wed', 'clearpost-simple-ai-auto-post' ),
					__( 'Thu', 'clearpost-simple-ai-auto-post' ),
					__( 'Fri', 'clearpost-simple-ai-auto-post' ),
					__( 'Sat', 'clearpost-simple-ai-auto-post' ),
				),
				'daysLong'                => array(
					__( 'Sunday', 'clearpost-simple-ai-auto-post' ),
					__( 'Monday', 'clearpost-simple-ai-auto-post' ),
					__( 'Tuesday', 'clearpost-simple-ai-auto-post' ),
					__( 'Wednesday', 'clearpost-simple-ai-auto-post' ),
					__( 'Thursday', 'clearpost-simple-ai-auto-post' ),
					__( 'Friday', 'clearpost-simple-ai-auto-post' ),
					__( 'Saturday', 'clearpost-simple-ai-auto-post' ),
				),
				'monthsLong'              => array(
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
				'requestFailed'           => __( 'Request failed', 'clearpost-simple-ai-auto-post' ),
				'chartEmptyDisconnected'  => __( "Search Console isn't connected, so I have no clicks to show. Connect it and they show here.", 'clearpost-simple-ai-auto-post' ),
				'connect'                 => __( 'Connect', 'clearpost-simple-ai-auto-post' ),
				'chartEmptyNoNumbers'     => __( 'No Search Console numbers yet. They show here once Google has a full 28 days.', 'clearpost-simple-ai-auto-post' ),
				'chartAria'               => __( 'Clicks and impressions from Google, day by day. Use the arrow keys to read each day.', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a number of clicks. */
				'hoverClicks'             => __( '%1$s clicks, last 28 days', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a number of impressions. */
				'impressions'             => __( '%1$s impressions', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the low end of the target band. 2: the high end. */
				'hoverTarget'             => __( 'Target, a projection: %1$s to %2$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a weekday, such as Thu. 2: the day’s early value. */
				'earlyLabel'              => __( '%1$s, early: %2$s', 'clearpost-simple-ai-auto-post' ),
				'worthNoun'               => __( 'customer', 'clearpost-simple-ai-auto-post' ),
				'worthNouns'              => __( 'customers', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a number of customers. 2: the word for one customer or more. */
				'worthAbout'              => __( 'About %1$s more %2$s a month', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a low number of customers. 2: one more than it. 3: the word for them. */
				'worthAboutOr'            => __( 'About %1$s or %2$s more %3$s a month', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a low number of customers. 2: a high number. 3: the word for them. */
				'worthAboutTo'            => __( 'About %1$s to %2$s more %3$s a month', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a number of dollars. */
				'worthHead'               => __( 'roughly $%1$s a month in lifetime value.', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a rate, such as 0.4. 2: what a visitor does, such as become a patient. */
				'worthLine'               => __( 'about %1$s in 100 visitors %2$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a rate sentence, such as "about 0.4 in 100 visitors become a patient". */
				'worthAssumption'         => __( 'My assumption: %1$s.', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a sentence about visitors. 2: where the rate came from. */
				'worthSaid'               => __( '%1$s, %2$s.', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a number of dollars. 2: what one sale is, such as a patient. 3: where the number came from. */
				'worthSale'               => __( '$%1$s %2$s (%3$s)', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the word for one customer. 2: a number of dollars. 3: the sale in words. 4: the repeats, if any. */
				'worthSentence'           => __( 'A %1$s is worth about $%2$s: %3$s%4$s.', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the repeats a sale brings, in words. */
				'worthRepeat'             => __( ', %1$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a rate, such as 0.4. 2: a number of dollars. */
				'worthBasis'              => __( '%1$s in 100 visitors buy, a customer is worth $%2$s.', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a sentence about the buy rate and what one customer is worth. */
				'worthAssumed'            => __( 'My assumption: %1$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a sentence about the buy rate and what one customer is worth. */
				'worthTold'               => __( 'From what you told me: %1$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the first day of a week. 2: the last. */
				'weekRangeTo'             => __( '%1$s to %2$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the first day of the 28. 2: the last. */
				'windowWords'             => __( 'last 28 days, %1$s to %2$s', 'clearpost-simple-ai-auto-post' ),
				'headChartTitle'          => __( 'CLICKS AND IMPRESSIONS FROM GOOGLE, LAST 28 DAYS', 'clearpost-simple-ai-auto-post' ),
				'legendClicks'            => __( 'Clicks, measured', 'clearpost-simple-ai-auto-post' ),
				'legendTarget'            => __( 'Your target, a projection', 'clearpost-simple-ai-auto-post' ),
				'legendImpressions'       => __( 'Impressions, right scale', 'clearpost-simple-ai-auto-post' ),
				'legendEarly'             => __( 'Early, may still change', 'clearpost-simple-ai-auto-post' ),
				'statNow'                 => __( 'Now', 'clearpost-simple-ai-auto-post' ),
				'statSourceDisconnected'  => __( 'Search Console, not connected', 'clearpost-simple-ai-auto-post' ),
				'statSource'              => __( 'Search Console', 'clearpost-simple-ai-auto-post' ),
				'click'                   => __( 'click', 'clearpost-simple-ai-auto-post' ),
				'clicks'                  => __( 'clicks', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a + or a -. 2: a number of clicks. */
				'sinceStarted'            => __( '%1$s%2$s since you started', 'clearpost-simple-ai-auto-post' ),
				'noNumbersYet'            => __( 'No numbers yet', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: down or up. 2: a number of impressions. */
				'impressionsChange'       => __( ', %1$s from %2$s', 'clearpost-simple-ai-auto-post' ),
				'impressionsDown'         => __( 'down', 'clearpost-simple-ai-auto-post' ),
				'impressionsUp'           => __( 'up', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a date, such as Oct 31. */
				'statSrc'                 => __( 'From Search Console, through %1$s.', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a date, such as Nov 2. */
				'earlyNotCounted'         => __( 'Early days to %1$s not counted yet.', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a date, such as Dec 31. */
				'targetBy'                => __( 'Target by %1$s', 'clearpost-simple-ai-auto-post' ),
				'pillProjection'          => __( 'Projection', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the low end of the target. 2: the high end. */
				'targetRange'             => __( '%1$s to %2$s', 'clearpost-simple-ai-auto-post' ),
				'targetLabel'             => __( 'Target', 'clearpost-simple-ai-auto-post' ),
				'targetNotSet'            => __( "Not set yet. Tell me in the chat how many clicks a month you want, and by when, and I'll draw the path to it on this chart and say how it's going.", 'clearpost-simple-ai-auto-post' ),
				'setTargetLink'           => __( 'Set a target in the chat', 'clearpost-simple-ai-auto-post' ),
				'aboutYourTarget'         => __( 'About: your target', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: when it was published. */
				'changeNewPost'           => __( 'New post, published %1$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a year. 2: when it was rewritten. */
				'changeRewrittenYear'     => __( 'Your %1$s post, rewritten %2$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: when it was rewritten. */
				'changeRewritten'         => __( 'Rewritten %1$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the search the change was for. */
				'forKeyword'              => __( '· for %1$s', 'clearpost-simple-ai-auto-post' ),
				'notInGoogleYet'          => __( 'Not in Google yet', 'clearpost-simple-ai-auto-post' ),
				'notShown'                => __( 'Not shown', 'clearpost-simple-ai-auto-post' ),
				'newPage'                 => __( 'New page', 'clearpost-simple-ai-auto-post' ),
				'pagesHeading'            => __( 'Your pages, then and now', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the last day, such as Oct 31. */
				'pagesWindow28'           => __( 'Search Console, settled days, last 28 days to %1$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the last day, such as Oct 31. */
				'pagesWindow'             => __( 'Search Console, settled days to %1$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a weekday, such as Thursday. */
				'pagesEarly'              => __( ', %1$s early', 'clearpost-simple-ai-auto-post' ),
				'thPage'                  => __( 'Page', 'clearpost-simple-ai-auto-post' ),
				'thClicksBefore'          => __( 'Clicks, 28 days before the change', 'clearpost-simple-ai-auto-post' ),
				'thAndImpressions'        => __( 'and impressions', 'clearpost-simple-ai-auto-post' ),
				'thClicksNow'             => __( 'Clicks, last 28 days', 'clearpost-simple-ai-auto-post' ),
				'thPositionBefore'        => __( 'Position on Google, before', 'clearpost-simple-ai-auto-post' ),
				'thPositionNow'           => __( 'Position on Google, now', 'clearpost-simple-ai-auto-post' ),
				'thRanksPositionNow'      => __( 'Position now', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a date, such as Oct 31. */
				'shownSince'              => __( 'Shown since %1$s', 'clearpost-simple-ai-auto-post' ),
				'changeSamePlace'         => __( 'Same place', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a number of places. 2: the word place or places. 3: higher or lower. */
				'changePlaces'            => __( '%1$s %2$s %3$s', 'clearpost-simple-ai-auto-post' ),
				'place'                   => __( 'place', 'clearpost-simple-ai-auto-post' ),
				'places'                  => __( 'places', 'clearpost-simple-ai-auto-post' ),
				'higher'                  => __( 'higher', 'clearpost-simple-ai-auto-post' ),
				'lower'                   => __( 'lower', 'clearpost-simple-ai-auto-post' ),
				'sourcePlan'              => __( 'In your plan', 'clearpost-simple-ai-auto-post' ),
				'sourceAsked'             => __( 'You asked', 'clearpost-simple-ai-auto-post' ),
				'sourceTracker'           => __( 'Rank tracker', 'clearpost-simple-ai-auto-post' ),
				'sourceSearchConsole'     => __( 'From Search Console', 'clearpost-simple-ai-auto-post' ),
				'ranksHeading'            => __( 'Searches I track for you', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: how many searches are tracked. */
				'ranksTrackLead'          => __( 'I track every search your plan aims at and the searches Google already shows your pages for, %1$s in all', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: how many searches she stopped tracking. */
				'ranksStopped'            => __( ', and %1$s you stopped', 'clearpost-simple-ai-auto-post' ),
				'ranksBounce'             => __( "Positions bounce from day to day; the line shows each day's reading", 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a weekday, such as Wednesday. */
				'ranksEarlyLine'          => __( '%1$s\'s positions are early and may still change; the change in places starts once a day since you started has settled.', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a weekday, such as Wednesday. */
				'ranksFirstReadings'      => __( 'The first readings since you started come with %1$s\'s check-in.', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the first day of the line. 2: the last. */
				'ranksRange'              => __( 'from %1$s to %2$s', 'clearpost-simple-ai-auto-post' ),
				'ranksChangeDates'        => __( "Your pages' change dates are in the table above.", 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the last day, such as Thu Oct 30. */
				'ranksSrc'                => __( 'Search Console, daily, to %1$s. Searches and difficulty from keyword research', 'clearpost-simple-ai-auto-post' ),
				/* translators: an early reading that may still change. */
				'earlyWord'               => __( 'early', 'clearpost-simple-ai-auto-post' ),
				'ranksNotConnected'       => __( "Search Console isn't connected. Searches from keyword research", 'clearpost-simple-ai-auto-post' ),
				'ranksNoNumbers'          => __( 'No Search Console numbers yet. Searches from keyword research', 'clearpost-simple-ai-auto-post' ),
				'thSearch'                => __( 'Search', 'clearpost-simple-ai-auto-post' ),
				'thSearchesMonth'         => __( 'Searches a month', 'clearpost-simple-ai-auto-post' ),
				'thDifficulty'            => __( 'Difficulty, 0 to 100', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a date, such as Oct 31. */
				'thPositionSince'         => __( 'Position on Google, %1$s', 'clearpost-simple-ai-auto-post' ),
				'thChange'                => __( 'Change', 'clearpost-simple-ai-auto-post' ),
				'thLast30'                => __( 'Last 30 days', 'clearpost-simple-ai-auto-post' ),
				'thTrack'                 => __( 'Track', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a date, such as Oct 31. */
				'googleCheck'             => __( 'Google check, %1$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: a date, such as Oct 31. */
				'onDay'                   => __( 'On %1$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the search to track. */
				'trackAria'               => __( 'Track %1$s', 'clearpost-simple-ai-auto-post' ),
				'noTrackedSearches'       => __( "I'm not tracking any searches for you yet.", 'clearpost-simple-ai-auto-post' ),
				'showFewer'               => __( 'Show fewer', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: how many searches. */
				'showAllSearches'         => __( 'Show all %1$s searches', 'clearpost-simple-ai-auto-post' ),
				'aboutRanks'              => __( 'About: Searches I track for you', 'clearpost-simple-ai-auto-post' ),
				'askTrackAnother'         => __( 'Ask me to track another search', 'clearpost-simple-ai-auto-post' ),
				'kindPageRewrites'        => __( 'Page rewrites', 'clearpost-simple-ai-auto-post' ),
				'kindPosts'               => __( 'Posts', 'clearpost-simple-ai-auto-post' ),
				'kindLinks'               => __( 'Links', 'clearpost-simple-ai-auto-post' ),
				'kindPhotos'              => __( 'Photos', 'clearpost-simple-ai-auto-post' ),
				'kindDrafts'              => __( 'Drafts', 'clearpost-simple-ai-auto-post' ),
				'kindPlan'                => __( 'Plan changes', 'clearpost-simple-ai-auto-post' ),
				'kindOther'               => __( 'Other', 'clearpost-simple-ai-auto-post' ),
				'postScheduled'           => __( 'Wrote a new post · ready to read', 'clearpost-simple-ai-auto-post' ),
				'postWaiting'             => __( 'Wrote a new post · waiting for you', 'clearpost-simple-ai-auto-post' ),
				'postWorking'             => __( 'Writing a new post', 'clearpost-simple-ai-auto-post' ),
				'postLive'                => __( 'Published a new post', 'clearpost-simple-ai-auto-post' ),
				'postReverted'            => __( 'Published a new post · taken down', 'clearpost-simple-ai-auto-post' ),
				'postNotOut'              => __( 'A new post that did not go out', 'clearpost-simple-ai-auto-post' ),
				'rewriteWaiting'          => __( 'Rewrite a page · waiting for you', 'clearpost-simple-ai-auto-post' ),
				'rewriteScheduled'        => __( 'Rewrite a page · set for its date', 'clearpost-simple-ai-auto-post' ),
				'rewriteWorking'          => __( 'Rewriting a page', 'clearpost-simple-ai-auto-post' ),
				'rewriteReverted'         => __( 'Rewrote a page · put back', 'clearpost-simple-ai-auto-post' ),
				'rewriteNotOut'           => __( 'A page rewrite that did not go out', 'clearpost-simple-ai-auto-post' ),
				'rewriteDone'             => __( 'Rewrote a page', 'clearpost-simple-ai-auto-post' ),
				'linksPartial'            => __( 'Added internal links · partly done', 'clearpost-simple-ai-auto-post' ),
				'linksReverted'           => __( 'Added internal links · taken out', 'clearpost-simple-ai-auto-post' ),
				'linksDoing'              => __( 'Add internal links', 'clearpost-simple-ai-auto-post' ),
				'linksDone'               => __( 'Added internal links', 'clearpost-simple-ai-auto-post' ),
				'photosDoing'             => __( 'Describe photos', 'clearpost-simple-ai-auto-post' ),
				'photosReverted'          => __( 'Described photos · taken out', 'clearpost-simple-ai-auto-post' ),
				'photosDone'              => __( 'Described photos', 'clearpost-simple-ai-auto-post' ),
				'draftsDoing'             => __( 'Move a draft to the Trash', 'clearpost-simple-ai-auto-post' ),
				'draftsReverted'          => __( 'Moved a draft to the Trash · put back', 'clearpost-simple-ai-auto-post' ),
				'draftsLeft'              => __( 'A draft I left alone', 'clearpost-simple-ai-auto-post' ),
				'draftsDone'              => __( 'Moved a draft to the Trash', 'clearpost-simple-ai-auto-post' ),
				'planChanged'             => __( 'Changed the plan', 'clearpost-simple-ai-auto-post' ),
				'kindFallback'            => __( 'A change', 'clearpost-simple-ai-auto-post' ),
				'permAlwaysPost'          => __( 'you always allow publishing', 'clearpost-simple-ai-auto-post' ),
				'permAlways'              => __( 'you always allow this', 'clearpost-simple-ai-auto-post' ),
				'permOnce'                => __( 'you allowed it once', 'clearpost-simple-ai-auto-post' ),
				'permYes'                 => __( 'you said yes', 'clearpost-simple-ai-auto-post' ),
				'permAsked'               => __( 'you asked for it', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the date it is set for. */
				'forOn'                   => __( 'for %1$s', 'clearpost-simple-ai-auto-post' ),
				'stateDraftReady'         => __( 'Draft ready', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the date it is set for. */
				'stateSetFor'             => __( 'Set for %1$s', 'clearpost-simple-ai-auto-post' ),
				'stateSetForDate'         => __( 'Set for its date', 'clearpost-simple-ai-auto-post' ),
				'stateWaiting'            => __( 'Waiting for you', 'clearpost-simple-ai-auto-post' ),
				'stateWorking'            => __( 'Working on it', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: when it went live. */
				'stateLiveSince'          => __( 'Live since %1$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: how many are done. 2: how many it set out to do. */
				'stateLiveCount'          => __( 'Live, %1$s of %2$s', 'clearpost-simple-ai-auto-post' ),
				'stateLivePartial'        => __( 'Live, partly done', 'clearpost-simple-ai-auto-post' ),
				'statePutBack'            => __( 'Put back', 'clearpost-simple-ai-auto-post' ),
				'stateLeft'               => __( 'Left as it was', 'clearpost-simple-ai-auto-post' ),
				'stateNotOut'             => __( 'Did not go out', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the title of the change. */
				'aboutPrefix'             => __( 'About: %1$s', 'clearpost-simple-ai-auto-post' ),
				'groupEarlier'            => __( 'Earlier', 'clearpost-simple-ai-auto-post' ),
				'groupToday'              => __( 'Today', 'clearpost-simple-ai-auto-post' ),
				'groupYesterday'          => __( 'Yesterday', 'clearpost-simple-ai-auto-post' ),
				'groupThisWeek'           => __( 'Earlier this week', 'clearpost-simple-ai-auto-post' ),
				'groupLastWeek'           => __( 'Last week', 'clearpost-simple-ai-auto-post' ),
				'pillStillDraft'          => __( 'Still a draft', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the day it publishes. */
				'pillPublishes'           => __( 'Publishes %1$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: how many are done. 2: how many it set out to do. */
				'pillLiveOf'              => __( 'Live · %1$s of %2$s', 'clearpost-simple-ai-auto-post' ),
				'pillLivePartial'         => __( 'Live · partly done', 'clearpost-simple-ai-auto-post' ),
				'pillTrash'               => __( 'In the Trash', 'clearpost-simple-ai-auto-post' ),
				'pillLiveNotInGoogle'     => __( 'Live · not in Google yet', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the position, such as 12.3. */
				'pillInGooglePosition'    => __( 'In Google · position %1$s', 'clearpost-simple-ai-auto-post' ),
				'pillInGoogle'            => __( 'In Google', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the weekday of the first numbers. */
				'pillLiveFirstNumbers'    => __( 'Live · first numbers %1$s', 'clearpost-simple-ai-auto-post' ),
				'pillLive'                => __( 'Live', 'clearpost-simple-ai-auto-post' ),
				/* translators: the article before a page name. */
				'pageThe'                 => __( 'the', 'clearpost-simple-ai-auto-post' ),
				/* translators: the article before a page name she named. */
				'pageYour'                => __( 'your', 'clearpost-simple-ai-auto-post' ),
				'rowDrafted'              => __( 'Drafted', 'clearpost-simple-ai-auto-post' ),
				'rowWriting'              => __( 'Writing', 'clearpost-simple-ai-auto-post' ),
				'rowPublished'            => __( 'Published', 'clearpost-simple-ai-auto-post' ),
				'rowTookDown'             => __( 'Took down', 'clearpost-simple-ai-auto-post' ),
				'rowPlanned'              => __( 'Planned', 'clearpost-simple-ai-auto-post' ),
				'rowReadyRewrite'         => __( 'Ready to rewrite', 'clearpost-simple-ai-auto-post' ),
				'rowWillRewrite'          => __( 'Will rewrite', 'clearpost-simple-ai-auto-post' ),
				'rowRewriting'            => __( 'Rewriting', 'clearpost-simple-ai-auto-post' ),
				'rowRewrote'              => __( 'Rewrote', 'clearpost-simple-ai-auto-post' ),
				'link'                    => __( 'link', 'clearpost-simple-ai-auto-post' ),
				'links'                   => __( 'links', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: how many links. 2: the page they were added to. */
				'addedTo'                 => __( 'Added %1$s to %2$s', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: how many links. 2: the word link or links. 3: the page they were added to. */
				'addedLinksTo'            => __( 'Added %1$s %2$s to %3$s', 'clearpost-simple-ai-auto-post' ),
				'post'                    => __( 'post', 'clearpost-simple-ai-auto-post' ),
				'posts'                   => __( 'posts', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: how many posts. 2: the word post or posts. */
				'fromOlderPosts'          => __( 'from %1$s older %2$s', 'clearpost-simple-ai-auto-post' ),
				'rowDescribed'            => __( 'Described', 'clearpost-simple-ai-auto-post' ),
				'rowMove'                 => __( 'Move', 'clearpost-simple-ai-auto-post' ),
				'rowToTrash'              => __( 'to the Trash', 'clearpost-simple-ai-auto-post' ),
				'rowPutBack'              => __( 'Put back', 'clearpost-simple-ai-auto-post' ),
				'rowInDrafts'             => __( 'in your drafts', 'clearpost-simple-ai-auto-post' ),
				'rowMoved'                => __( 'Moved', 'clearpost-simple-ai-auto-post' ),
				'goSeeFix'                => __( 'See my fix on Home', 'clearpost-simple-ai-auto-post' ),
				'goOpenHome'              => __( 'Open on Home', 'clearpost-simple-ai-auto-post' ),
				'goReadHome'              => __( 'Read it on Home', 'clearpost-simple-ai-auto-post' ),
				'goShowHow'               => __( 'Show me how to add it', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: the row, as a sentence. */
				'rowAria'                 => __( '%1$s. Open its details', 'clearpost-simple-ai-auto-post' ),
				'btnRevert'               => __( 'Revert', 'clearpost-simple-ai-auto-post' ),
				'btnUndo'                 => __( 'Undo', 'clearpost-simple-ai-auto-post' ),
				'btnConnectSearchConsole' => __( 'Connect Search Console', 'clearpost-simple-ai-auto-post' ),
				'btnAskAbout'             => __( 'Ask about this', 'clearpost-simple-ai-auto-post' ),
				/* translators: 1: how many more rows. */
				'showMore'                => __( 'Show %1$s more', 'clearpost-simple-ai-auto-post' ),
				'filterAll'               => __( 'All', 'clearpost-simple-ai-auto-post' ),
				'orderNewest'             => __( 'Newest first', 'clearpost-simple-ai-auto-post' ),
				'orderOldest'             => __( 'Oldest first', 'clearpost-simple-ai-auto-post' ),
				'sideHeading'             => __( 'How to read this', 'clearpost-simple-ai-auto-post' ),
				'sideSiteLead'            => __( 'Your whole site over time', 'clearpost-simple-ai-auto-post' ),
				'sideSiteRest'            => __( "is what counts. Many things move a page at once (Google, the season, your other pages), so I show each page then and now, with dates, and I don't credit any one change.", 'clearpost-simple-ai-auto-post' ),
				'side28Lead'              => __( 'Every 28-day number', 'clearpost-simple-ai-auto-post' ),
				'side28Rest'              => __( 'is exactly 28 days, ending on the latest settled day Search Console has. Newer days are early readings that may still change, so I mark them early and leave them out of the totals.', 'clearpost-simple-ai-auto-post' ),
				'sideMondayLead'          => __( 'Every Monday', 'clearpost-simple-ai-auto-post' ),
				'sideMondayRest'          => __( "I write you a check-in in the chat: what moved, and what I'm doing about it.", 'clearpost-simple-ai-auto-post' ),
				'errorDefault'            => __( 'Your results did not load.', 'clearpost-simple-ai-auto-post' ),
				'errorLicenceBtn'         => __( 'Check your license', 'clearpost-simple-ai-auto-post' ),
				'errorHideDetail'         => __( 'Hide the technical detail', 'clearpost-simple-ai-auto-post' ),
				'errorShowDetail'         => __( 'Show the technical detail', 'clearpost-simple-ai-auto-post' ),
				'errorUnknownNext'        => __( 'Nothing on your site has changed. Reload this tab in a minute.', 'clearpost-simple-ai-auto-post' ),
				'noteRevertFailed'        => __( "That didn't go through, so nothing changed. Try again in a minute.", 'clearpost-simple-ai-auto-post' ),
				'loading'                 => __( 'Reading your results...', 'clearpost-simple-ai-auto-post' ),
				'logHeading'              => __( "Everything I've done", 'clearpost-simple-ai-auto-post' ),
				'logNoneKind'             => __( 'Nothing of this kind yet.', 'clearpost-simple-ai-auto-post' ),
				'logNone'                 => __( 'Nothing done on your site yet. Everything I do lands here, newest first.', 'clearpost-simple-ai-auto-post' ),
			),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'saiap_enqueue_work_feed' );

/**
 * Render the Results tab.
 *
 * A tab beside the Dashboard, never a replacement for it.
 *
 * NO HEADING. The nav tab above says "Work" and the customer just clicked it,
 * so a second "Work" restates it and costs 68px before the first real word.
 * That was the largest piece of dead space on the page.
 */
function saiap_render_work_feed_tab() {
	$license_key = saiap_work_feed_get_license_key();

	if ( empty( $license_key ) ) {
		echo '<p data-cp="event">' . esc_html__( 'The agent works on your site once a trial or a license is active. There is nothing to show yet.', 'clearpost-simple-ai-auto-post' ) . '</p>';
		return;
	}

	saiap_work_feed_gsc_notice();
	echo '<div id="saiap-work-feed-root" class="saiap-work-feed-root"></div>';
}

/**
 * Back from Google through Results' Connect (Christian, 2026-11-09): the same success and error notices Home and
 * Settings show, so a failure is never silent and a success is confirmed.
 */
function saiap_work_feed_gsc_notice() {
	$gsc_connected = isset( $_GET['gsc_connected'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$gsc_error     = isset( $_GET['gsc_error'] ) ? sanitize_text_field( wp_unslash( $_GET['gsc_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( $gsc_connected ) {
		?>
		<div class="notice notice-success inline saiap-gsc-connected-notice" style="margin: 16px 0;" data-cp="event">
			<p>
				<strong><?php esc_html_e( 'Search Console is connected.', 'clearpost-simple-ai-auto-post' ); ?></strong>
				<?php esc_html_e( 'Your clicks and impressions from Google now show on Results. Search Console runs two to three days behind, so the newest days fill in last.', 'clearpost-simple-ai-auto-post' ); ?>
			</p>
		</div>
		<?php
	}
	if ( $gsc_error ) {
		?>
		<div class="notice notice-error inline" style="margin: 16px 0;" data-cp="event">
			<p>
			<?php
			switch ( $gsc_error ) {
				case 'denied':
					esc_html_e( 'Google Search Console access was denied. Please try again.', 'clearpost-simple-ai-auto-post' );
					break;
				case 'no_properties':
					esc_html_e( 'No Search Console properties found. Make sure your site is added to Google Search Console first.', 'clearpost-simple-ai-auto-post' );
					break;
				case 'no_match':
					esc_html_e( 'Could not match a Search Console property to this site\'s domain. Check your GSC properties.', 'clearpost-simple-ai-auto-post' );
					break;
				default:
					esc_html_e( 'Failed to connect Google Search Console. Please try again.', 'clearpost-simple-ai-auto-post' );
			}
			?>
			</p>
		</div>
		<?php
	}
}

/**
 * Proxy the read: GET /api/site-agent/feed.
 *
 * The browser never sees the licence key, so the key travels from here.
 */
function saiap_ajax_work_feed_load() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
	}

	$license_key = saiap_work_feed_get_license_key();
	$domain      = saiap_get_server_host();

	if ( empty( $license_key ) || empty( $domain ) ) {
		wp_send_json_error( array( 'message' => 'Missing license or domain' ), 400 );
	}

	// The browser sends this, so it is clamped here and never trusted. "Show
	// more" raises it by one page at a time; 500 is the ceiling because a feed
	// is read from the top and nobody scrolls past that.
	$limit = isset( $_POST['limit'] ) ? absint( wp_unslash( $_POST['limit'] ) ) : 50;
	if ( $limit < 1 ) {
		$limit = 50;
	}
	if ( $limit > 500 ) {
		$limit = 500;
	}

	$url = add_query_arg(
		array(
			'domain' => $domain,
			'limit'  => $limit,
		),
		SAIAP_PREMIUM_API_URL . '/api/site-agent/feed'
	);

	$response = wp_remote_get(
		$url,
		array(
			'timeout' => 15,
			'headers' => array( 'X-License-Key' => $license_key ),
		)
	);

	// The Dashboard chat asks for the saved copy (agent-saved-copy.php): a
	// good read is kept, and a failed one is answered from the copy.
	$saved = ! empty( $_POST['saved'] );

	if ( is_wp_error( $response ) ) {
		if ( $saved ) {
			saiap_agent_saved_reply( 'feed', 503 );
		}
		saiap_work_feed_send_error(
			'unreachable',
			__( 'Your site could not reach ClearPost.', 'clearpost-simple-ai-auto-post' ),
			__( 'Nothing on your site has changed and nothing is lost: this is the connection between your server and ours, not your pages. Reload this tab in a minute. If it keeps happening, send us the detail below and we will look at it.', 'clearpost-simple-ai-auto-post' ),
			$response->get_error_code() . ': ' . $response->get_error_message(),
			503
		);
	}

	$status = wp_remote_retrieve_response_code( $response );
	$body   = json_decode( wp_remote_retrieve_body( $response ), true );
	saiap_agent_note_standing( $status, $body );
	if ( $saved && 200 !== (int) $status ) {
		saiap_agent_saved_reply( 'feed', $status );
	}

	// A LICENCE THE BACKEND REFUSES IS THE ONE FAILURE HERE THE CUSTOMER CAN
	// FIX, and the fix is on another tab. Naming it and pointing at it is the
	// whole difference between this and the backend's bare "invalid license".
	if ( 401 === $status || 403 === $status ) {
		saiap_work_feed_send_error(
			'licence',
			__( 'ClearPost did not accept the license key on this site.', 'clearpost-simple-ai-auto-post' ),
			__( 'The agent cannot read your site or change anything until the key is accepted, and your pages are untouched in the meantime. Open the Premium tab to check the key on this site, or to start a subscription if the trial has run out.', 'clearpost-simple-ai-auto-post' ),
			( is_array( $body ) && ! empty( $body['error'] ) ) ? $body['error'] : 'HTTP ' . (int) $status,
			$status
		);
	}

	// An old plugin against a new backend, or the reverse, must degrade rather
	// than hang. A non-200 becomes an honest message, never a spinner.
	if ( 200 !== $status || ! is_array( $body ) ) {
		saiap_work_feed_send_error(
			'backend',
			__( 'ClearPost answered, but not with your agent feed.', 'clearpost-simple-ai-auto-post' ),
			__( 'Your pages are untouched and the agent keeps working whether or not this tab can read it. This is usually a version of the plugin and a version of our service that have not met yet, and it clears itself. Reload this tab in a few minutes, and send us the detail below if it does not.', 'clearpost-simple-ai-auto-post' ),
			( is_array( $body ) && ! empty( $body['error'] ) ) ? $body['error'] : 'HTTP ' . (int) $status,
			$status ? $status : 500
		);
	}

	// A post waiting for the customer's yes shows its draft (mock 3.3, 4.1b):
	// the backend sends it when the agent wrote it down, else it is read here,
	// from the draft itself, which is on this site.
	if ( isset( $body['actions'] ) && is_array( $body['actions'] ) && function_exists( 'saiap_agent_enrich_post_action' ) ) {
		foreach ( $body['actions'] as &$feed_action ) {
			$feed_action = saiap_agent_enrich_post_action( $feed_action );
		}
		unset( $feed_action );
	}

	if ( $saved ) {
		saiap_agent_saved_put( 'feed', $body );
	}

	wp_send_json_success( $body );
}
add_action( 'wp_ajax_saiap_work_feed_load', 'saiap_ajax_work_feed_load' );

/**
 * Proxy the Results read: GET /api/site-agent/results (`SiteAgentResults`).
 *
 * The whole site over time, the pages then and now, the searches tracked and
 * the work log. Same licence header and the same error shape as the feed.
 */
function saiap_ajax_results_load() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
	}

	$license_key = saiap_work_feed_get_license_key();
	$domain      = saiap_get_server_host();

	if ( empty( $license_key ) || empty( $domain ) ) {
		wp_send_json_error( array( 'message' => 'Missing license or domain' ), 400 );
	}

	$response = wp_remote_get(
		add_query_arg( array( 'domain' => $domain ), SAIAP_PREMIUM_API_URL . '/api/site-agent/results' ),
		array(
			'timeout' => 15,
			'headers' => array( 'X-License-Key' => $license_key ),
		)
	);

	if ( is_wp_error( $response ) ) {
		saiap_work_feed_send_error(
			'unreachable',
			__( 'Your site could not reach ClearPost.', 'clearpost-simple-ai-auto-post' ),
			__( 'Nothing on your site has changed and nothing is lost: this is the connection between your server and ours, not your pages. Reload this tab in a minute. If it keeps happening, send us the detail below and we will look at it.', 'clearpost-simple-ai-auto-post' ),
			$response->get_error_code() . ': ' . $response->get_error_message(),
			503
		);
	}

	$status = wp_remote_retrieve_response_code( $response );
	$body   = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( 401 === $status || 403 === $status ) {
		saiap_work_feed_send_error(
			'licence',
			__( 'ClearPost did not accept the license key on this site.', 'clearpost-simple-ai-auto-post' ),
			__( 'Your pages are untouched. Check the key on this site, or start a subscription if the trial has run out.', 'clearpost-simple-ai-auto-post' ),
			( is_array( $body ) && ! empty( $body['error'] ) ) ? $body['error'] : 'HTTP ' . (int) $status,
			$status
		);
	}

	if ( 200 !== $status || ! is_array( $body ) ) {
		saiap_work_feed_send_error(
			'backend',
			__( 'ClearPost answered, but not with your results.', 'clearpost-simple-ai-auto-post' ),
			__( 'Your pages are untouched and I keep working whether or not this tab can read it. Reload this tab in a few minutes, and send us the detail below if it does not clear.', 'clearpost-simple-ai-auto-post' ),
			( is_array( $body ) && ! empty( $body['error'] ) ) ? $body['error'] : 'HTTP ' . (int) $status,
			$status ? $status : 500
		);
	}

	wp_send_json_success( saiap_results_log_titles( $body ) );
}
/**
 * A log row named by its address ("/top-seo-monitor-tools-real-costs-real-limits") takes the page's own title from this
 * WordPress, so the list's sentence names the page, never a slug (T560, Christian 2026-10-28). The address it had stays
 * on the entry as `path_title`, so the read's page links (keyed by it) still find the row. A page not found here keeps
 * what the backend sent; "/" is her home page.
 *
 * @param array $body The results read.
 * @return array The same read.
 */
function saiap_results_log_titles( $body ) {
	if ( ! is_array( $body ) || empty( $body['log'] ) || ! is_array( $body['log'] ) || ! function_exists( 'saiap_agent_enrich_page_title' ) ) {
		return $body;
	}
	$seen = array();
	foreach ( $body['log'] as $k => $entry ) {
		$title = is_array( $entry ) && isset( $entry['title'] ) ? (string) $entry['title'] : '';
		if ( '/' !== substr( $title, 0, 1 ) ) {
			continue;
		}
		if ( ! isset( $seen[ $title ] ) ) {
			if ( '/' === $title ) {
				$seen[ $title ] = 'your home page';
			} else {
				$found          = saiap_agent_enrich_page_title( array( 'target_label' => $title, 'target_path' => $title ) );
				$seen[ $title ] = isset( $found['target_label'] ) && $found['target_label'] !== $title ? $found['target_label'] : '';
			}
		}
		if ( '' !== $seen[ $title ] ) {
			$body['log'][ $k ]['path_title'] = $title;
			$body['log'][ $k ]['title']      = $seen[ $title ];
		}
	}
	return $body;
}

add_action( 'wp_ajax_saiap_results_load', 'saiap_ajax_results_load' );

/**
 * Proxy the Track switch on "Searches I track for you":
 * POST /api/site-agent/results/track. We fill the list; the switch only stops a
 * search or starts it again, by its words (a search only Search Console knows
 * has no keyword id).
 */
function saiap_ajax_results_track() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
	}

	$keyword = isset( $_POST['keyword'] ) ? sanitize_text_field( wp_unslash( $_POST['keyword'] ) ) : '';
	$tracked = isset( $_POST['tracked'] ) && 'true' === $_POST['tracked'];

	$license_key = saiap_work_feed_get_license_key();
	$domain      = saiap_get_server_host();

	if ( '' === $keyword || empty( $license_key ) || empty( $domain ) ) {
		wp_send_json_error( array( 'message' => 'Missing search, license or domain' ), 400 );
	}

	$response = wp_remote_post(
		SAIAP_PREMIUM_API_URL . '/api/site-agent/results/track',
		array(
			'timeout' => 15,
			'headers' => array(
				'Content-Type'  => 'application/json',
				'X-License-Key' => $license_key,
			),
			'body'    => wp_json_encode(
				array(
					'domain'  => $domain,
					'keyword' => $keyword,
					'tracked' => $tracked,
				)
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		wp_send_json_error( array( 'message' => $response->get_error_message() ), 503 );
	}

	$status = wp_remote_retrieve_response_code( $response );
	$body   = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( 200 !== $status || ! is_array( $body ) ) {
		wp_send_json_error(
			array( 'message' => ( is_array( $body ) && ! empty( $body['error'] ) ) ? $body['error'] : 'HTTP ' . (int) $status ),
			$status ? $status : 500
		);
	}

	wp_send_json_success( $body );
}
add_action( 'wp_ajax_saiap_results_track', 'saiap_ajax_results_track' );

/**
 * Proxy the write: POST /api/site-agent/action.
 *
 * `approve` results in state `queued`, not `approved`, and that is the
 * backend's decision, not ours. We send the decision and show what comes back.
 */
function saiap_ajax_work_feed_decide() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
	}

	$action_id = isset( $_POST['action_id'] ) ? sanitize_text_field( wp_unslash( $_POST['action_id'] ) ) : '';
	$decision  = isset( $_POST['decision'] ) ? sanitize_text_field( wp_unslash( $_POST['decision'] ) ) : '';
	// Always allow: this change, and every later change of its kind without asking.
	$always = 'approve' === $decision && isset( $_POST['always'] ) && '1' === $_POST['always'];
	// Where she pressed it: Results names itself, so her chat can say so (mock 6.6).
	$from = 'revert' === $decision && isset( $_POST['from'] ) && 'results' === $_POST['from'] ? 'results' : '';

	if ( empty( $action_id ) || ! in_array( $decision, array( 'approve', 'skip', 'revert' ), true ) ) {
		wp_send_json_error( array( 'message' => 'Missing action_id or decision' ), 400 );
	}

	$license_key = saiap_work_feed_get_license_key();
	$domain      = saiap_get_server_host();

	if ( empty( $license_key ) || empty( $domain ) ) {
		wp_send_json_error( array( 'message' => 'Missing license or domain' ), 400 );
	}

	$response = wp_remote_post(
		SAIAP_PREMIUM_API_URL . '/api/site-agent/action',
		array(
			'timeout' => 30,
			'headers' => array(
				'Content-Type'  => 'application/json',
				'X-License-Key' => $license_key,
			),
			'body'    => wp_json_encode(
				array_merge(
					array(
						'domain'    => $domain,
						'action_id' => $action_id,
						'decision'  => $decision,
					),
					$always ? array( 'always' => true ) : array(),
					$from ? array( 'from' => $from ) : array()
				)
			),
		)
	);

	// The same raw transport string as the read path used to take, and this one
	// lands on the card as its note, an inch under the button just pressed.
	if ( is_wp_error( $response ) ) {
		wp_send_json_error(
			array(
				'kind'    => 'unreachable',
				'note'    => __( 'Your site could not reach ClearPost, so nothing was changed. The page is exactly as it was. Try again in a minute.', 'clearpost-simple-ai-auto-post' ),
				'message' => __( 'Your site could not reach ClearPost, so nothing was changed.', 'clearpost-simple-ai-auto-post' ),
				'detail'  => $response->get_error_code() . ': ' . $response->get_error_message(),
			),
			503
		);
	}

	$status = wp_remote_retrieve_response_code( $response );
	$body   = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( ! is_array( $body ) ) {
		wp_send_json_error(
			array(
				'kind'    => 'backend',
				'note'    => __( 'ClearPost did not answer, so nothing was changed. The page is exactly as it was.', 'clearpost-simple-ai-auto-post' ),
				'message' => __( 'ClearPost did not answer, so nothing was changed.', 'clearpost-simple-ai-auto-post' ),
				'detail'  => 'HTTP ' . (int) $status,
			),
			$status ? $status : 500
		);
	}

	// On a refusal the backend writes `note` for the customer. Pass it through
	// rather than inventing our own wording for a rule we do not own.
	// 202: her undo waits for her site to pick it up (site-collect.php); it is accepted, not refused.
	if ( ( 200 !== $status && 202 !== $status ) || empty( $body['ok'] ) ) {
		wp_send_json_error(
			array(
				'note'    => isset( $body['note'] ) ? $body['note'] : null,
				'error'   => isset( $body['error'] ) ? $body['error'] : null,
				'message' => isset( $body['note'] ) ? $body['note'] : 'That did not work.',
			),
			$status ? $status : 500
		);
	}

	wp_send_json_success( $body );
}
add_action( 'wp_ajax_saiap_work_feed_decide', 'saiap_ajax_work_feed_decide' );


/**
 * The kinds of change the Site Agent asks about, in the words Settings uses.
 * Keys are the backend's action types (`actionTypes.ts`), in its order.
 *
 * @return array<string,string>
 */
function saiap_agent_permission_kinds() {
	return array(
		'update_post'       => __( "Rewrite a page's text", 'clearpost-simple-ai-auto-post' ),
		'rewrite_meta'      => __( "Change a page's title and Google description", 'clearpost-simple-ai-auto-post' ),
		'add_inbound_links' => __( 'Add links between your pages', 'clearpost-simple-ai-auto-post' ),
		'describe_photos'   => __( 'Describe photos that have none', 'clearpost-simple-ai-auto-post' ),
		'generate_post'     => __( 'Publish a post on its date', 'clearpost-simple-ai-auto-post' ),
		'trash_draft'       => __( "Remove drafts I think you won't use", 'clearpost-simple-ai-auto-post' ),
		'change_plan'       => __( 'Change the plan', 'clearpost-simple-ai-auto-post' ),
		'revert_own_change' => __( 'Put back my own change', 'clearpost-simple-ai-auto-post' ),
	);
}

/**
 * A kind's line in Settings: "Always allowed since Sat Sep 26.", "You allowed it once, ...", "You took back Always
 * allow on ...", or "Not asked yet. ...".
 *
 * @param string|null $since   When she chose Always allow (ISO, from the backend), or null.
 * @param array|null  $once    The latest Allow once of this kind (`allowed_once`: at, action_id, label), or null.
 * @param string|null $type    The kind (a backend action type), or null.
 * @param int         $waiting How many questions of this kind wait for her answer.
 * @param string|null $taken   When she took back Always allow for this kind from Settings (ISO), or null.
 * @return string
 */
function saiap_agent_permission_status( $since, $once = null, $type = null, $waiting = 0, $taken = null ) {
	$ts = $since ? strtotime( $since ) : false;
	// Questions of this kind waiting for her answer (#104 permissions `waiting`): never "Not asked yet" beside them.
	$asked = '';
	if ( ! $ts && $waiting > 0 ) {
		/* translators: %d: how many questions of this kind wait for an answer. */
		$asked = sprintf( _n( '%d question waits for your answer on Home.', '%d questions wait for your answer on Home.', (int) $waiting, 'clearpost-simple-ai-auto-post' ), (int) $waiting );
	}
	if ( $ts ) {
		/* translators: %s: date, such as Sat Sep 26. */
		$always = sprintf( __( 'Always allowed since %s.', 'clearpost-simple-ai-auto-post' ), wp_date( 'D M j', $ts ) );
		// A post is written two days before its date and scheduled (#104 publishSchedule.ts, from plugin 2.0.88).
		if ( 'generate_post' === $type ) {
			$always .= ' ' . __( 'Drafted two days early, so you can still read it.', 'clearpost-simple-ai-auto-post' );
		}
		return $always;
	}
	// The latest Allow once of this kind (round 3a `allowed_once`).
	$once_ts = is_array( $once ) && ! empty( $once['at'] ) ? strtotime( $once['at'] ) : false;
	// She took back Always allow here, and has not allowed one since: she was asked, so never "Not asked yet" (D47).
	$taken_ts = $taken ? strtotime( $taken ) : false;
	if ( $taken_ts && ( ! $once_ts || $taken_ts >= $once_ts ) ) {
		/* translators: %s: date, such as Sun Sep 27. */
		$said = sprintf( __( 'You took back Always allow on %s. I ask each time.', 'clearpost-simple-ai-auto-post' ), wp_date( 'D M j', $taken_ts ) );
		return '' !== $asked ? $said . ' ' . $asked : $said;
	}
	if ( $once_ts ) {
		$what = ! empty( $once['label'] ) ? ' (' . $once['label'] . ')' : '';
		/* translators: 1: date, such as Fri Sep 25. 2: what it was, such as " (Matcha Bowls)". */
		$said = sprintf( __( 'You allowed it once, %1$s%2$s. I ask each time.', 'clearpost-simple-ai-auto-post' ), wp_date( 'D M j', $once_ts ), $what );
		return '' !== $asked ? $said . ' ' . $asked : $said;
	}
	if ( '' !== $asked ) {
		return $asked;
	}
	// A change she asks for in her own words runs without asking (#104 change_plan `from_customer`).
	if ( 'change_plan' === $type ) {
		return __( 'Not asked yet. When you tell me what to change, I just do it. When the change is my idea, I ask first.', 'clearpost-simple-ai-auto-post' );
	}
	return __( "Not asked yet. I'll ask the first time.", 'clearpost-simple-ai-auto-post' );
}

/**
 * Call GET or POST /api/site-agent/permissions.
 *
 * @param array|null $body Null for the read, or { action_type, always } to set one kind.
 * @return array{ok:bool,status:int,body:array|null}
 */
function saiap_agent_permissions_request( $body = null ) {
	$license_key = saiap_work_feed_get_license_key();
	$domain      = saiap_get_server_host();
	if ( empty( $license_key ) || empty( $domain ) ) {
		return array( 'ok' => false, 'status' => 400, 'body' => null );
	}

	$url  = SAIAP_PREMIUM_API_URL . '/api/site-agent/permissions';
	$args = array(
		'timeout' => 8,
		'headers' => array(
			'Content-Type'  => 'application/json',
			'X-License-Key' => $license_key,
		),
	);
	if ( null === $body ) {
		$response = wp_remote_get( add_query_arg( array( 'domain' => $domain ), $url ), $args );
	} else {
		$args['body'] = wp_json_encode( array_merge( array( 'domain' => $domain ), $body ) );
		$response     = wp_remote_post( $url, $args );
	}
	if ( is_wp_error( $response ) ) {
		return array( 'ok' => false, 'status' => 503, 'body' => null );
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	$parsed = json_decode( wp_remote_retrieve_body( $response ), true );
	return array(
		'ok'     => 200 === $status && is_array( $parsed ) && isset( $parsed['permissions'] ) && is_array( $parsed['permissions'] ),
		'status' => $status,
		'body'   => is_array( $parsed ) ? $parsed : null,
	);
}

/**
 * The Settings card: each kind of change, Ask each time or Always allowed
 * since a date, and a control to change it (Christian, 2026-10-01).
 */
function saiap_render_agent_permissions_card() {
	if ( ! function_exists( 'saiap_get_dashboard_content_variant' ) ) {
		return;
	}
	$variant = saiap_get_dashboard_content_variant();
	if ( ! in_array( $variant, array( 'trial_active', 'paid', 'trial_expired' ), true ) || empty( saiap_work_feed_get_license_key() ) ) {
		return;
	}

	$result = saiap_agent_permissions_request();
	$GLOBALS['saiap_settings_permissions'] = $result;
	$since   = array();
	$once    = array();
	$waiting = array();
	if ( $result['ok'] ) {
		foreach ( $result['body']['permissions'] as $row ) {
			if ( isset( $row['action_type'] ) ) {
				$since[ $row['action_type'] ]   = isset( $row['always_since'] ) ? $row['always_since'] : null;
				$once[ $row['action_type'] ]    = isset( $row['allowed_once'] ) ? $row['allowed_once'] : null;
				$waiting[ $row['action_type'] ] = isset( $row['waiting'] ) ? (int) $row['waiting'] : 0;
			}
		}
	}
	$expired = 'trial_expired' === $variant;
	$taken   = saiap_agent_taken_back();
	// A kind on Always allow again (chosen here or in the chat) has no take-back to show.
	$stale = array_intersect_key( $taken, array_filter( $since ) );
	if ( $stale ) {
		$taken = array_diff_key( $taken, $stale );
		update_option( 'saiap_agent_taken_back', $taken, false );
	}
	?>
	<div class="cp-grp saiap-permissions" data-nonce="<?php echo esc_attr( wp_create_nonce( 'saiap_work_feed' ) ); ?>" data-ajaxurl="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
		<div class="cp-grp__h" data-cp="group.h">
			<h3><?php esc_html_e( "What you've let me do", 'clearpost-simple-ai-auto-post' ); ?></h3>
			<p><?php esc_html_e( 'The first time I want to do each kind of thing, I ask. Choose Always allow and I stop asking for that kind. Everything I do is listed in Results, and my changes to your pages can be put back from there.', 'clearpost-simple-ai-auto-post' ); ?></p>
		</div>
		<?php if ( ! $result['ok'] ) : ?>
			<p class="cp-rule saiap-permissions__error" role="status" data-cp="event"><?php esc_html_e( 'Your choices did not load, so they are not shown here. Nothing has changed: I keep to what you chose. Reload this tab in a minute.', 'clearpost-simple-ai-auto-post' ); ?></p>
		<?php else : ?>
			<?php if ( $expired ) : ?>
				<p class="cp-rule saiap-permissions__paused" data-cp="event"><?php esc_html_e( 'Paused since your trial ended, so I do nothing on your site. You can still switch any kind back to Ask each time.', 'clearpost-simple-ai-auto-post' ); ?></p>
			<?php endif; ?>
			<?php
			foreach ( saiap_agent_permission_kinds() as $type => $label ) :
				// Only the kinds this backend knows: an older one lists four.
				if ( ! array_key_exists( $type, $since ) ) {
					continue;
				}
				$on = ! empty( $since[ $type ] );
				?>
				<div class="cp-rule saiap-permissions__row" data-type="<?php echo esc_attr( $type ); ?>" data-cp="rule">
					<div class="cp-rule__t saiap-permissions__text" data-cp="rule.t">
						<?php echo esc_html( $label ); ?>
						<small class="saiap-permissions__status"><?php echo esc_html( saiap_agent_permission_status( $on ? $since[ $type ] : null, isset( $once[ $type ] ) ? $once[ $type ] : null, $type, isset( $waiting[ $type ] ) ? $waiting[ $type ] : 0, $on || ! isset( $taken[ $type ] ) ? null : $taken[ $type ] ) ); ?></small>
						<small class="saiap-permissions__note" role="alert" data-cp="event" hidden></small>
					</div>
					<div class="cp-seg saiap-permissions__choice" role="group" aria-label="<?php echo esc_attr( $label ); ?>">
						<button type="button" class="saiap-permissions__btn<?php echo $on ? '' : ' is-on'; ?>" data-always="0" aria-pressed="<?php echo $on ? 'false' : 'true'; ?>" data-cp="seg.opt" data-cp-state="<?php echo $on ? '' : 'on'; ?>"><?php esc_html_e( 'Ask each time', 'clearpost-simple-ai-auto-post' ); ?></button>
						<button type="button" class="saiap-permissions__btn<?php echo $on ? ' is-on' : ''; ?>" data-always="1" aria-pressed="<?php echo $on ? 'true' : 'false'; ?>" data-cp="seg.opt" data-cp-state="<?php echo $on ? 'on' : ''; ?>"<?php echo $expired ? ' disabled data-locked' : ''; ?>><?php esc_html_e( 'Always allow', 'clearpost-simple-ai-auto-post' ); ?></button>
					</div>
				</div>
			<?php endforeach; ?>
			<div class="cp-never" data-cp="never">
				<?php esc_html_e( 'Never, whatever you allow:', 'clearpost-simple-ai-auto-post' ); ?>
				<span><?php esc_html_e( 'Delete anything for good', 'clearpost-simple-ai-auto-post' ); ?></span>
				<span><?php esc_html_e( 'Remove a published post', 'clearpost-simple-ai-auto-post' ); ?></span>
				<span><?php esc_html_e( 'Change prices or products', 'clearpost-simple-ai-auto-post' ); ?></span>
				<span><?php esc_html_e( 'Touch checkout, your theme or plugins', 'clearpost-simple-ai-auto-post' ); ?></span>
			</div>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Set one kind from Settings: POST /api/site-agent/permissions.
 */
function saiap_ajax_agent_permission_set() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
	}

	$type   = isset( $_POST['action_type'] ) ? sanitize_key( wp_unslash( $_POST['action_type'] ) ) : '';
	$always = isset( $_POST['always'] ) && '1' === $_POST['always'];
	if ( ! array_key_exists( $type, saiap_agent_permission_kinds() ) ) {
		wp_send_json_error( array( 'message' => 'Unknown kind' ), 400 );
	}

	$result = saiap_agent_permissions_request(
		array(
			'action_type' => $type,
			'always'      => $always,
		)
	);
	if ( ! $result['ok'] ) {
		$note = ( is_array( $result['body'] ) && ! empty( $result['body']['note'] ) )
			? $result['body']['note']
			: __( 'That did not go through, so nothing changed. Try again in a minute.', 'clearpost-simple-ai-auto-post' );
		wp_send_json_error( array( 'message' => $note ), $result['status'] ? $result['status'] : 500 );
	}

	$since = null;
	foreach ( $result['body']['permissions'] as $row ) {
		if ( isset( $row['action_type'] ) && $type === $row['action_type'] ) {
			$since = isset( $row['always_since'] ) ? $row['always_since'] : null;
		}
	}
	// The script sends Ask each time only from a row on Always allow, so this is her taking it back (D47). A stale tab
	// keeps the first time she did.
	$taken = saiap_agent_taken_back();
	if ( ! $always && empty( $since ) ) {
		if ( ! isset( $taken[ $type ] ) ) {
			$taken[ $type ] = gmdate( 'c' );
		}
	} else {
		unset( $taken[ $type ] );
	}
	update_option( 'saiap_agent_taken_back', $taken, false );
	// The script reloads the page, which draws the row from the backend's read.
	wp_send_json_success( array( 'always' => ! empty( $since ) ) );
}
add_action( 'wp_ajax_saiap_agent_permission_set', 'saiap_ajax_agent_permission_set' );

/**
 * When she took back Always allow for each kind from Settings, by kind (ISO times). Kept on the site: the backend
 * stores only the kinds now on Always allow.
 *
 * @return array<string,string>
 */
function saiap_agent_taken_back() {
	$taken = get_option( 'saiap_agent_taken_back', array() );
	return is_array( $taken ) ? $taken : array();
}

/**
 * The Settings card's buttons. Plain script: one listener, no build step.
 *
 * @param string $hook The current admin page hook.
 */
function saiap_enqueue_agent_permissions( $hook ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Tab navigation in admin doesn't require nonce
	$tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : '';
	if ( 'toplevel_page_saiap' !== $hook || 'ai-settings' !== $tab ) {
		return;
	}
	$path = plugin_dir_path( dirname( __FILE__ ) ) . 'assets/js/agent-permissions.js';
	wp_enqueue_script(
		'saiap-agent-permissions',
		plugin_dir_url( dirname( __FILE__ ) ) . 'assets/js/agent-permissions.js',
		array(),
		file_exists( $path ) ? filemtime( $path ) : SAIAP_VERSION,
		true
	);
}
add_action( 'admin_enqueue_scripts', 'saiap_enqueue_agent_permissions' );
