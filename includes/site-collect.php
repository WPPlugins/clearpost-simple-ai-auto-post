<?php
/**
 * Her site collects: when this site's host or security turns ClearPost's server away, the agent's changes wait on
 * the server and this site collects them itself (Christian, 2026-11-02).
 *
 * The site checks in on every site, marked or not (Christian, 2026-11-04: "keep things as is, but layer on two
 * plugin-collect mechanisms"): every hour (WP-Cron), and on admin activity, at most once a minute: any wp-admin page
 * load by a user who can manage the site, the WordPress Heartbeat while an admin page is open, and the ClearPost
 * dashboard as it opens. Admin activity also pulls pending posts (post-puller.php). Our server still calls the site
 * directly first; a change reaches this site only when that call was turned away, and the server's claim keeps it
 * from ever running twice. Each check-in:
 *
 *  1. It uploads a snapshot of its pages, posts and SEO meta (each post exactly as `clearpost/get-post` and
 *     `clearpost/get-seo-meta` return it), so the agent can read the site while our server cannot reach it.
 *  2. It takes the changes waiting for it. Each is a list of ability calls, run here, in order, with the same ability
 *     code the MCP address runs (WP_Ability::execute: the same input check, permission check and callback), as the
 *     same license-key caller, inside the change's own scope.
 *  3. It reports each call's result, and the server finishes the change exactly as if it had made the calls itself.
 *
 * Before it writes, it checks the pages still hold what the change was planned against (`expect`). When one moved on,
 * nothing runs and the change is planned again from the fresher snapshot.
 *
 * The request goes out from this server to ClearPost, so a firewall that turns our server's requests away never sees
 * it (the same reason post-puller.php exists).
 *
 * @package Simple_Ai_Auto_Post
 * @since 2.1.40
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/** Most orders from Google one check-in reads. */
const SAIAP_GOOGLE_ORDERS_MAX = 500;

/** Most bytes of post content one check-in uploads; the rest goes on the next. */
const SAIAP_COLLECT_UPLOAD_BYTES = 4000000;
/** Most posts the snapshot holds (the newest by modification). */
const SAIAP_COLLECT_MAX_POSTS = 2000;
/** A whole snapshot again at least this often, so nothing drifts. */
const SAIAP_COLLECT_FULL_EVERY = DAY_IN_SECONDS;

/**
 * Hourly check-in, scheduled on init as the post puller is. Only on a site with a key: without one the check-in has
 * nothing to do, and a key removed later takes the schedule with it.
 */
function saiap_collect_schedule() {
	if ( '' === (string) get_option( 'saiap_license_key', '' ) ) {
		saiap_collect_unschedule();
		return;
	}
	if ( ! wp_next_scheduled( 'saiap_collect_check_in' ) ) {
		wp_schedule_event( time() + 120, 'hourly', 'saiap_collect_check_in' );
	}
}
add_action( 'init', 'saiap_collect_schedule' );

/**
 * Unschedule the hourly check-in on deactivation.
 *
 * @return void
 */
function saiap_collect_unschedule() {
	$timestamp = wp_next_scheduled( 'saiap_collect_check_in' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'saiap_collect_check_in' );
	}
}
register_deactivation_hook( SAIAP_PLUGIN_FILE, 'saiap_collect_unschedule' );
/**
 * The hourly check-in, with a whole snapshot allowed. A wrapper, so nothing a caller passes can turn the snapshot off.
 *
 * @return void
 */
function saiap_collect_cron() {
	saiap_collect_run( true, 'cron' );
}
add_action( 'saiap_collect_check_in', 'saiap_collect_cron' );

/**
 * AJAX, from the dashboard as it opens: check in now, so a change waiting for this site lands while she looks.
 * Throttled to once a minute; the dashboard reads its feed again when this answers.
 */
function saiap_ajax_collect_now() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
	}
	$out = saiap_collect_admin_activity( 'dashboard' );
	wp_send_json_success( null === $out ? array( 'skipped' => 'recent' ) : $out );
}
add_action( 'wp_ajax_saiap_collect_now', 'saiap_ajax_collect_now' );

/**
 * Admin activity may check in at most about once a minute, across page loads, the Heartbeat, the dashboard and every
 * open tab. Not atomic: two requests in the same instant may both run, which is safe (the check-in lock lets one take
 * the jobs, and ClearPost's claim hands each pending post out once).
 *
 * @return bool True: this request may check in now.
 */
function saiap_collect_claim_minute() {
	if ( get_transient( 'saiap_collect_recent' ) ) {
		return false;
	}
	set_transient( 'saiap_collect_recent', 1, MINUTE_IN_SECONDS );
	return true;
}

/**
 * The admin-activity check-in: collect waiting changes and pull pending posts. A whole snapshot is the hourly cron's
 * job: inside an admin request it could outrun PHP's time limit.
 *
 * @param string $trigger 'admin' | 'heartbeat' | 'dashboard', reported to ClearPost.
 * @return array The check-in's counts.
 */
function saiap_collect_admin_run( $trigger ) {
	$out = saiap_collect_run( false, (string) $trigger );
	if ( function_exists( 'saiap_do_pull_pending_posts' ) ) {
		saiap_do_pull_pending_posts();
	}
	return $out;
}
add_action( 'saiap_collect_admin_now', 'saiap_collect_admin_run' );

/**
 * The dashboard's own check-in (its AJAX waits for the answer, then reads the feed again).
 *
 * @param string $trigger Reported to ClearPost.
 * @return array|null The counts, or null when admin activity checked in within the last minute.
 */
function saiap_collect_admin_activity( $trigger ) {
	return saiap_collect_claim_minute() ? saiap_collect_admin_run( $trigger ) : null;
}

/**
 * The server can hand the page to the browser and keep running (PHP-FPM, LiteSpeed).
 *
 * @return bool
 */
function saiap_collect_finishes_early() {
	return (bool) apply_filters( 'saiap_collect_finishes_early', function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' ) );
}

/**
 * The trigger the shutdown check-in reports.
 *
 * @param string|null $set The trigger to keep, or null to read.
 * @return string
 */
function saiap_collect_pending_trigger( $set = null ) {
	static $trigger = 'admin';
	if ( null !== $set ) {
		$trigger = (string) $set;
	}
	return $trigger;
}

/**
 * A page load or a Heartbeat never waits for the check-in. Where the server can finish the response first, it runs at
 * shutdown, after the response; elsewhere (mod_php, CGI) it runs in a WP-Cron request of its own, started now.
 *
 * @param string $trigger 'admin' | 'heartbeat'.
 * @return bool True when a check-in was queued.
 */
function saiap_collect_queue( $trigger ) {
	// No license: nothing to check in for, so no cron spawn on every free site's wp-admin load.
	if ( '' === (string) get_option( 'saiap_license_key', '' ) ) {
		return false;
	}
	if ( ! current_user_can( 'manage_options' ) || ! saiap_collect_claim_minute() ) {
		return false;
	}
	if ( saiap_collect_finishes_early() ) {
		saiap_collect_pending_trigger( $trigger );
		add_action( 'shutdown', 'saiap_collect_after_response', PHP_INT_MAX );
		return true;
	}
	wp_schedule_single_event( time(), 'saiap_collect_admin_now', array( (string) $trigger ) );
	// ALTERNATE_WP_CRON would redirect this very request: there the next request runs the event.
	if ( function_exists( 'spawn_cron' ) && ! ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ) ) {
		spawn_cron();
	}
	return true;
}

/**
 * Any wp-admin page load by a user who can manage the site. AJAX (the Heartbeat has its own hook), cron, REST and
 * admin-post.php form posts are left alone.
 *
 * @return void
 */
function saiap_collect_on_admin_load() {
	global $pagenow;
	if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || 'admin-post.php' === $pagenow ) {
		return;
	}
	saiap_collect_queue( 'admin' );
}
add_action( 'admin_init', 'saiap_collect_on_admin_load' );

/**
 * At shutdown, after every other hook: hand the response to the browser, then check in.
 *
 * @return void
 */
function saiap_collect_after_response() {
	if ( function_exists( 'fastcgi_finish_request' ) ) {
		fastcgi_finish_request();
	} elseif ( function_exists( 'litespeed_finish_request' ) ) {
		litespeed_finish_request();
	}
	saiap_collect_admin_run( saiap_collect_pending_trigger() );
}

/**
 * The WordPress Heartbeat, while an admin page is open (every 15 to 120 seconds): a change waiting for this site lands
 * while she works. Only queued here, so the Heartbeat answers at once.
 *
 * @param array $response The Heartbeat answer, returned as it is.
 * @return array
 */
function saiap_collect_on_heartbeat( $response ) {
	saiap_collect_queue( 'heartbeat' );
	return $response;
}
add_filter( 'heartbeat_send', 'saiap_collect_on_heartbeat' );

/**
 * The scope of the collected change running now, or null when none runs. While it is set,
 * saiap_mcp_bearer_authenticated() answers as for the license-key caller and saiap_mcp_action_scope() returns it.
 * That holds for the whole of one ability call, hooks it fires included, and ends in saiap_collect_call()'s finally.
 *
 * @param int[]|null|false $set The scope to start with, null to end, false (default) to read.
 * @return int[]|null
 */
function saiap_collect_scope( $set = false ) {
	static $scope = null;
	if ( false !== $set ) {
		$scope = null === $set ? null : array_values( array_map( 'intval', (array) $set ) );
	}
	return $scope;
}

/**
 * True while a collected change runs.
 *
 * @return bool
 */
function saiap_collect_active() {
	return null !== saiap_collect_scope();
}

/**
 * One check-in: upload, take the waiting changes, run them, report. Then once more when anything ran, so the pages
 * it changed reach the snapshot straight away.
 *
 * Only while the site has a trial or a license, and not again for a day after a ClearPost server that has no such
 * address (an older one) answered 404.
 *
 * @param bool   $full_allowed False from admin activity: a whole snapshot waits for the hourly cron.
 * @param string $trigger      What started it ('cron', 'admin', 'heartbeat', 'dashboard'), reported to ClearPost.
 * @return array Counts, for the log and the AJAX answer.
 */
function saiap_collect_run( $full_allowed = true, $trigger = 'cron' ) {
	$out = array(
		'jobs'  => 0,
		'ran'   => 0,
		'stale' => 0,
	);
	if ( ! defined( 'SAIAP_PREMIUM_API_URL' ) || ! function_exists( 'saiap_get_server_host' ) ) {
		return $out;
	}
	$license_key = get_option( 'saiap_license_key', '' );
	if ( empty( $license_key ) || get_transient( 'saiap_collect_unsupported' ) ) {
		return $out;
	}
	// A trial past its end is ended here first, as the MCP address's write gate does.
	if ( function_exists( 'saiap_maybe_expire_trial' ) ) {
		saiap_maybe_expire_trial();
	}
	if ( function_exists( 'saiap_has_premium_access' ) && ! saiap_has_premium_access() ) {
		return $out;
	}
	$token = saiap_collect_lock();
	if ( ! $token ) {
		return $out;
	}
	// A change, once started, finishes: the dashboard's request may be closed, and PHP's limit may be short.
	ignore_user_abort( true );
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a change, once started, must finish (see above); the host's default limit can be shorter than one change takes.
	}
	$start_setup = false;
	try {
		// The dashboard checks in once; the hourly cron a second time when anything ran, so the changed pages reach
		// the snapshot straight away.
		$rounds = $full_allowed ? 2 : 1;
		for ( $round = 0; $round < $rounds; $round++ ) {
			$answer = saiap_collect_check_in( $license_key, $full_allowed, $trigger );
			if ( ! is_array( $answer ) ) {
				break;
			}
			$start_setup = $start_setup || ! empty( $answer['start_setup'] );
			$jobs = isset( $answer['jobs'] ) && is_array( $answer['jobs'] ) ? $answer['jobs'] : array();
			$out['jobs'] += count( $jobs );
			foreach ( $jobs as $job ) {
				saiap_collect_lock( $token );
				$done = saiap_collect_do_job( $job, $license_key );
				if ( 'stale' === $done ) {
					++$out['stale'];
				} elseif ( 'ran' === $done ) {
					++$out['ran'];
				}
			}
			if ( empty( $jobs ) ) {
				break;
			}
		}
	} finally {
		saiap_collect_unlock( $token );
	}
	// ClearPost says setup has not started: this plugin sends its own setup request (saiap_setup_nudged, N24).
	if ( $start_setup && function_exists( 'saiap_setup_nudged' ) ) {
		$out['setup_started'] = saiap_setup_nudged();
	}
	if ( $out['jobs'] ) {
		error_log( sprintf( '[saiap_collect] jobs=%d ran=%d stale=%d', $out['jobs'], $out['ran'], $out['stale'] ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- records the change run's outcome in the host's PHP error log for diagnosis; nothing is printed.
	}
	return $out;
}

/**
 * The check-in lock (the hourly cron and her dashboard at once): one row taken with INSERT IGNORE, so exactly one
 * request gets it (as WP_Upgrader::create_lock does), held by a token, renewed per job, and taken over only once it
 * is ten minutes old, by a conditional update on the value seen.
 *
 * @param string|null $renew The token to renew, or null to take the lock.
 * @return string|false The token, or false when another check-in holds it.
 */
function saiap_collect_lock( $renew = null ) {
	global $wpdb;
	$token = $renew ? $renew : wp_generate_password( 20, false );
	$value = wp_json_encode(
		array(
			'token' => $token,
			'at'    => time(),
		)
	);
	if ( $renew ) {
		update_option( 'saiap_collect_lock', $value, false );
		return $token;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an atomic lock needs one statement.
	if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('saiap_collect_lock', %s, 'no')", $value ) ) ) {
		wp_cache_delete( 'saiap_collect_lock', 'options' );
		return $token;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read past the object cache.
	$seen = (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'saiap_collect_lock'" );
	$held = json_decode( $seen, true );
	if ( is_array( $held ) && isset( $held['at'] ) && time() - (int) $held['at'] < 10 * MINUTE_IN_SECONDS ) {
		return false;
	}
	// A check-in that died left its lock: take it over, only if nobody else did first.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$took = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'saiap_collect_lock' AND option_value = %s", $value, $seen ) );
	wp_cache_delete( 'saiap_collect_lock', 'options' );
	return 1 === $took ? $token : false;
}

/**
 * Let go of the lock, only when it is still ours.
 *
 * @param string $token The token saiap_collect_lock() returned.
 * @return void
 */
function saiap_collect_unlock( $token ) {
	wp_cache_delete( 'saiap_collect_lock', 'options' );
	$held = json_decode( (string) get_option( 'saiap_collect_lock', '' ), true );
	if ( is_array( $held ) && isset( $held['token'] ) && $held['token'] === $token ) {
		delete_option( 'saiap_collect_lock' );
	}
}

/**
 * A scheduled post going live does not touch its modified date, so the next snapshot would miss it: it goes on the list
 * of posts to upload, and the agent sees it live at the next check-in.
 *
 * @param string  $new_status The new status.
 * @param string  $old_status The old status.
 * @param WP_Post $post       The post.
 */
function saiap_collect_note_published( $new_status, $old_status, $post ) {
	// Only a site that checks in ever clears the list.
	if ( 'publish' !== $new_status || 'future' !== $old_status || '' === (string) get_option( 'saiap_license_key', '' ) ) {
		return;
	}
	$pending   = (array) get_option( 'saiap_collect_pending', array() );
	$pending[] = (int) $post->ID;
	$pending   = array_values( array_unique( array_map( 'intval', $pending ) ) );
	update_option( 'saiap_collect_pending', array_slice( $pending, -SAIAP_COLLECT_MAX_POSTS ), false );
}
add_action( 'transition_post_status', 'saiap_collect_note_published', 10, 3 );

/**
 * The security plugins active on this site, by name, so the agent can name one when our server is turned away. Only
 * these names leave the site, never the rest of the plugin list. A plugin being active does not say it did the refusing.
 *
 * @return string[]
 */
function saiap_collect_security_plugins() {
	$known  = array(
		'wordfence'                           => 'Wordfence',
		'sucuri-scanner'                      => 'Sucuri',
		'better-wp-security'                  => 'Solid Security',
		'ithemes-security-pro'                => 'Solid Security',
		'all-in-one-wp-security-and-firewall' => 'All In One WP Security',
		'wp-cerber'                           => 'WP Cerber',
		'ninjafirewall'                       => 'NinjaFirewall',
		'malcare-security'                    => 'MalCare',
		'defender-security'                   => 'Defender',
		'wp-defender'                         => 'Defender',
		'bulletproof-security'                => 'BulletProof Security',
		'wp-simple-firewall'                  => 'Shield Security',
		'security-malware-firewall'           => 'Security & Malware scan by CleanTalk',
		'jetpack-protect'                     => 'Jetpack Protect',
		'cloudflare'                          => 'Cloudflare',
	);
	$active = array_merge( (array) get_option( 'active_plugins', array() ), array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	$names  = array();
	foreach ( $active as $file ) {
		$slug = dirname( (string) $file );
		if ( isset( $known[ $slug ] ) ) {
			$names[ $known[ $slug ] ] = true;
		}
	}
	return array_keys( $names );
}

/**
 * POST /api/site-agent/collect/check-in: the snapshot up, the waiting changes down.
 *
 * @param string $license_key  License key.
 * @param bool   $full_allowed False: no whole snapshot this time (none is sent when one is due).
 * @param string $trigger      What started the check-in.
 * @return array|null The answer, or null when ClearPost could not be reached.
 */
function saiap_collect_check_in( $license_key, $full_allowed = true, $trigger = 'cron' ) {
	$taken_at = gmdate( 'c' );
	$snapshot = saiap_collect_snapshot( $full_allowed );
	$response = wp_remote_post(
		SAIAP_PREMIUM_API_URL . '/api/site-agent/collect/check-in',
		array(
			'timeout' => 45,
			'headers' => array(
				'Content-Type'  => 'application/json',
				'X-License-Key' => $license_key,
			),
			'body'    => wp_json_encode(
				array(
					'domain'         => saiap_get_server_host(),
					'plugin_version' => defined( 'SAIAP_VERSION' ) ? SAIAP_VERSION : null,
					'snapshot'       => $snapshot ? $snapshot['upload'] : null,
					'snapshot_at'    => $taken_at,
					'trigger'        => (string) $trigger,
				)
			),
		)
	);
	if ( is_wp_error( $response ) ) {
		error_log( '[saiap_collect] check-in failed: ' . $response->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- records the change run's outcome in the host's PHP error log for diagnosis; nothing is printed.
		return null;
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( 200 !== $code || ! is_array( $body ) ) {
		// An older ClearPost server has no such address (404): nothing to collect, and nothing is wrong here. Ask again
		// tomorrow, not every hour.
		if ( 404 === $code ) {
			set_transient( 'saiap_collect_unsupported', 1, DAY_IN_SECONDS );
		} else {
			error_log( '[saiap_collect] check-in returned ' . $code ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- records the change run's outcome in the host's PHP error log for diagnosis; nothing is printed.
		}
		return null;
	}
	if ( $snapshot ) {
		// What did not fit waits for the next upload; only now, once this one has landed.
		// A post that went live during this request joined the list after it was read, and stays on it.
		$added = array_diff( array_map( 'intval', (array) get_option( 'saiap_collect_pending', array() ) ), $snapshot['read'] );
		update_option( 'saiap_collect_pending', array_values( array_unique( array_merge( $snapshot['left'], $added ) ) ), false );
	}
	// The server now holds the snapshot as of this check-in: the next one sends what changed since. Null: send it all.
	if ( ! empty( $body['snapshot_at'] ) && is_string( $body['snapshot_at'] ) ) {
		update_option( 'saiap_collect_snapshot_at', $body['snapshot_at'], false );
	} else {
		delete_option( 'saiap_collect_snapshot_at' );
	}
	if ( $snapshot && ! empty( $snapshot['upload']['full'] ) ) {
		update_option( 'saiap_collect_full_at', time(), false );
	}
	return $body;
}

/**
 * The upload: every post id (so a deleted one leaves the snapshot), and the full item for each post changed since
 * the snapshot the server holds, or for every post when it holds none, up to the byte budget. What does not fit is
 * kept and sent first next time.
 *
 * Published, scheduled, draft and pending posts only: never a private or a password-protected one (readme.txt says so).
 *
 * @param bool $full_allowed False: when a whole snapshot is due, send none this time.
 * @return array|null { upload: what is sent, left: ids for the next upload }, or null to send no snapshot.
 */
function saiap_collect_snapshot( $full_allowed = true ) {
	global $wpdb;
	$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
	if ( empty( $types ) ) {
		$types = array( 'post', 'page' );
	}
	$statuses = array( 'publish', 'draft', 'pending', 'future' );
	$type_in  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
	$stat_in  = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_modified_gmt, post_modified FROM {$wpdb->posts} WHERE post_type IN ($type_in) AND post_status IN ($stat_in) AND post_password = '' ORDER BY post_modified_gmt DESC LIMIT %d", array_merge( $types, $statuses, array( SAIAP_COLLECT_MAX_POSTS ) ) ) );
	$ids  = array();
	$mod  = array();
	foreach ( (array) $rows as $row ) {
		$ids[]                 = (int) $row->ID;
		// A draft never saved twice has no modified date in GMT (core leaves it zero): its local one counts.
		$mod[ (int) $row->ID ] = 0 === strpos( (string) $row->post_modified_gmt, '0000-00-00' ) ? get_gmt_from_date( (string) $row->post_modified ) : (string) $row->post_modified_gmt;
	}

	$since   = (string) get_option( 'saiap_collect_snapshot_at', '' );
	$full_at = (int) get_option( 'saiap_collect_full_at', 0 );
	$full    = '' === $since || ( time() - $full_at ) > SAIAP_COLLECT_FULL_EVERY;
	if ( $full && ! $full_allowed ) {
		return null;
	}

	$pending = get_option( 'saiap_collect_pending', array() );
	$pending = is_array( $pending ) ? array_map( 'intval', $pending ) : array();
	$read    = $pending;
	if ( $full ) {
		$pending = $ids;
	} else {
		// An hour of slack: the server's time and this site's may differ a little.
		$cut = gmdate( 'Y-m-d H:i:s', strtotime( $since ) - HOUR_IN_SECONDS );
		foreach ( $mod as $id => $m ) {
			if ( $m >= $cut ) {
				$pending[] = $id;
			}
		}
	}
	$pending = array_values( array_intersect( array_unique( $pending ), $ids ) );

	$items = array();
	$bytes = 0;
	$left  = array();
	foreach ( $pending as $id ) {
		if ( $bytes > SAIAP_COLLECT_UPLOAD_BYTES ) {
			$left[] = $id;
			continue;
		}
		// A product's photos stay out of the copy: a shop can hold thousands of products, each four photo lookups. A page
		// with a product grid keeps them (a few pages), and a live read of a product carries them as always.
		$post = saiap_mcp_get_post( array( 'post_id' => $id ), 'product' !== get_post_type( $id ) );
		if ( is_wp_error( $post ) ) {
			continue;
		}
		// A draft's or pending post's text stays here: the agent needs only its title, status and date (to move a draft
		// to the Trash). A change to a draft's text is not planned from the copy: it waits until our server reaches the site.
		if ( in_array( $post['status'], array( 'draft', 'pending' ), true ) ) {
			unset( $post['content'], $post['excerpt'] );
		}
		$seo     = function_exists( 'saiap_mcp_get_seo_meta' ) ? saiap_mcp_get_seo_meta( array( 'post_id' => $id ) ) : null;
		$items[] = array(
			'post' => $post,
			'type' => get_post_type( $id ),
			'seo'  => ( is_array( $seo ) ? $seo : null ),
		);
		$bytes  += strlen( isset( $post['content'] ) ? (string) $post['content'] : '' ) + 500;
	}

	$abilities = array();
	if ( function_exists( 'wp_get_ability' ) ) {
		foreach ( saiap_mcp_server_abilities() as $name ) {
			if ( wp_get_ability( $name ) ) {
				$abilities[] = $name;
			}
		}
	}

	$google_orders = saiap_collect_google_orders();
	return array(
		'upload' => ( false === $google_orders ? array() : array( 'google_orders' => $google_orders ) ) + array(
			'full'           => $full,
			'ids'            => $ids,
			'items'          => $items,
			'abilities'      => $abilities,
			'plugin_version' => defined( 'SAIAP_VERSION' ) ? SAIAP_VERSION : null,
			'trash_days'     => defined( 'EMPTY_TRASH_DAYS' ) ? (int) EMPTY_TRASH_DAYS : 30,
			'home_url'       => home_url( '/' ),
			'security_plugins' => saiap_collect_security_plugins(),
		),
		'left'   => $left,
		'read'   => $read,
	);
}

/**
 * The last 90 days' WooCommerce orders that WooCommerce's own Order Attribution says came from Google's organic results:
 * a count and a total (less refunds, in the store's currency), no customer data, at most SAIAP_GOOGLE_ORDERS_MAX orders
 * read, once every six hours. ClearPost uses these to replace its guessed buy rate and order value once there are enough.
 * Null when WooCommerce is not active. False when the read could not run, so the check-in leaves out the key and the last
 * good report stands. `attribution` is false when no order can be counted (saiap_orders_can_replace()). `capped` is true
 * when there were more orders than were read, so the count is not the whole 90 days.
 *
 * @return array{attribution:bool,orders:int,revenue:float,currency:string,window_days:int,capped:bool}|null|false
 */
function saiap_collect_google_orders() {
	if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'get_woocommerce_currency' ) ) {
		return null;
	}
	$cached = get_transient( 'saiap_google_orders' );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	// Set before the read: a read that runs out of memory cannot be caught, and must not stop every later check-in.
	if ( get_transient( 'saiap_google_orders_tried' ) ) {
		return false;
	}
	set_transient( 'saiap_google_orders_tried', 1, HOUR_IN_SECONDS );
	$currency = (string) get_woocommerce_currency();
	$out      = array(
		'attribution' => saiap_orders_can_replace(),
		'orders'      => 0,
		'revenue'     => 0.0,
		'currency'    => $currency,
		'window_days' => 90,
		'capped'      => false,
	);
	if ( $out['attribution'] ) {
		try {
			$orders = wc_get_orders(
				array(
					'status'       => array( 'completed', 'processing' ),
					'date_created' => '>' . ( time() - 90 * DAY_IN_SECONDS ),
					'limit'        => SAIAP_GOOGLE_ORDERS_MAX,
					'type'         => 'shop_order',
					// Only the orders that count are loaded. WooCommerce reads this on HPOS and on the posts table alike.
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'meta_query'   => array(
						array(
							'key'   => '_wc_order_attribution_source_type',
							'value' => 'organic',
						),
						array(
							'key'     => '_wc_order_attribution_utm_source',
							'value'   => 'google',
							'compare' => 'LIKE',
						),
					),
				)
			);
			foreach ( is_array( $orders ) ? $orders : array() as $order ) {
				if ( $order->get_currency() !== $currency || ! saiap_order_from_google( $order->get_meta( '_wc_order_attribution_source_type' ), $order->get_meta( '_wc_order_attribution_utm_source' ) ) ) {
					continue;
				}
				++$out['orders'];
				$out['revenue'] += (float) $order->get_total() - (float) $order->get_total_refunded();
			}
			$out['revenue'] = round( $out['revenue'], 2 );
			$out['capped']  = is_array( $orders ) && count( $orders ) >= SAIAP_GOOGLE_ORDERS_MAX;
		} catch ( \Throwable $e ) {
			return false;
		}
	}
	set_transient( 'saiap_google_orders', $out, 6 * HOUR_IN_SECONDS );
	return $out;
}

/**
 * May a screen say "your own orders replace my guess"? Only where WooCommerce can tell us an order came from Google:
 * WooCommerce 8.5 or newer, with its Order Attribution on. No shop, no promise.
 *
 * @return bool
 */
function saiap_orders_can_replace() {
	$can = function_exists( 'wc_get_orders' )
		&& defined( 'WC_VERSION' )
		&& version_compare( WC_VERSION, '8.5', '>=' )
		&& 'no' !== get_option( 'woocommerce_feature_order_attribution_enabled', 'yes' )
		&& apply_filters( 'wc_order_attribution_allow_tracking', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- reads WooCommerce's own filter, so we honor the store's tracking choice.
	return (bool) apply_filters( 'saiap_orders_can_replace', $can );
}

/**
 * Pure. Did Order Attribution mark this order as coming from Google's organic results?
 *
 * @param mixed $source_type WooCommerce's source type: organic, referral, utm, typein, ...
 * @param mixed $utm_source  The source it names: google, bing, ...
 * @return bool
 */
function saiap_order_from_google( $source_type, $utm_source ) {
	return 'organic' === strtolower( (string) $source_type ) && false !== strpos( strtolower( (string) $utm_source ), 'google' );
}

/**
 * Pure. The fields that differ between what the change planned against and what the page holds now, or an empty
 * list. Compared as strings, as the server stored them.
 *
 * @param array $fields Expected field values.
 * @param mixed $now    What the read returns now.
 * @return string[]
 */
function saiap_collect_moved( $fields, $now ) {
	if ( ! is_array( $now ) ) {
		return array_keys( (array) $fields );
	}
	$moved = array();
	foreach ( (array) $fields as $key => $want ) {
		$have = isset( $now[ $key ] ) ? $now[ $key ] : '';
		if ( ! is_scalar( $want ) || ! is_scalar( $have ) || (string) $want !== (string) $have ) {
			$moved[] = $key;
		}
	}
	return $moved;
}

/**
 * Run one ability as the license-key caller would on the MCP address: only an ability that address offers
 * (saiap_mcp_server_abilities), through WP_Ability::execute, as the administrator the key acts as, inside a scope.
 *
 * @param string $name  Ability name (`clearpost/update-post`).
 * @param array  $args  Its input.
 * @param int[]  $scope The post ids the change may write. Empty: no post-keyed write may run.
 * @return array { ok: bool, result?: mixed, error?: string }
 */
function saiap_collect_call( $name, $args, $scope ) {
	$name = (string) $name;
	if ( ! in_array( $name, saiap_mcp_server_abilities(), true ) ) {
		return array(
			'ok'    => false,
			'error' => sprintf( '%s is not one of the abilities ClearPost may use on this site.', $name ),
		);
	}
	$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
	if ( ! $ability ) {
		return array(
			'ok'    => false,
			'error' => sprintf( 'This version of the plugin has no %s.', $name ),
		);
	}
	$previous = get_current_user_id();
	saiap_collect_scope( is_array( $scope ) ? $scope : array() );
	try {
		// The administrator the license key acts as on the MCP address (saiap_mcp_bearer_admin_id), so WordPress
		// filters and saves the content exactly as it does for a change our server makes.
		$admin = saiap_mcp_bearer_admin_id();
		if ( $admin ) {
			wp_set_current_user( $admin );
		}
		$result = $ability->execute( empty( $args ) ? null : $args );
	} catch ( \Throwable $e ) {
		$result = new WP_Error( 'collect_failed', $e->getMessage() );
	} finally {
		saiap_collect_scope( null );
		wp_set_current_user( $previous );
	}
	if ( is_wp_error( $result ) ) {
		return array(
			'ok'    => false,
			'error' => $result->get_error_message(),
		);
	}
	return array(
		'ok'     => true,
		'result' => $result,
	);
}

/**
 * Run one waiting change and report it. A change already run here (a report that did not land) is reported again,
 * never run twice.
 *
 * @param array  $job         { id, calls, expect }.
 * @param string $license_key License key.
 * @return string 'ran' | 'stale' | 'error' | 'skipped'
 */
function saiap_collect_do_job( $job, $license_key ) {
	$id = isset( $job['id'] ) ? sanitize_text_field( (string) $job['id'] ) : '';
	if ( '' === $id ) {
		return 'skipped';
	}
	$done = get_option( 'saiap_collect_done', array() );
	$done = is_array( $done ) ? $done : array();
	if ( isset( $done[ $id ] ) ) {
		saiap_collect_report( $id, $done[ $id ], $license_key );
		return 'skipped';
	}

	$calls  = isset( $job['calls'] ) && is_array( $job['calls'] ) ? $job['calls'] : array();
	$expect = isset( $job['expect'] ) && is_array( $job['expect'] ) ? $job['expect'] : array();

	// What the change was planned against. A page that moved on runs nothing; a check this plugin cannot make runs
	// nothing either.
	foreach ( $expect as $want ) {
		$name = isset( $want['ability'] ) ? (string) $want['ability'] : '';
		$args = isset( $want['args'] ) && is_array( $want['args'] ) ? $want['args'] : array();
		$fields = isset( $want['fields'] ) && is_array( $want['fields'] ) ? $want['fields'] : array();
		$read   = in_array( $name, array( 'clearpost/get-post', 'clearpost/get-seo-meta' ), true ) && $fields ? saiap_collect_call( $name, $args, array() ) : null;
		if ( ! $read || ! $read['ok'] ) {
			$why    = $read ? $read['error'] : sprintf( 'This plugin cannot check %s before the change.', $name );
			$report = array( 'error' => $why );
			saiap_collect_remember( $id, $report );
			saiap_collect_report( $id, $report, $license_key );
			return 'error';
		}
		if ( saiap_collect_moved( $fields, $read['result'] ) ) {
			$report = array( 'stale' => true );
			saiap_collect_remember( $id, $report );
			saiap_collect_report( $id, $report, $license_key );
			saiap_collect_touch( $args );
			return 'stale';
		}
	}

	// Started: a run that dies partway is reported as interrupted when the job comes back, never run a second time.
	saiap_collect_remember(
		$id,
		array(
			'error'       => 'The change was interrupted on this site before it finished. Some of it may have run.',
			'interrupted' => true,
		)
	);
	$results = array();
	foreach ( $calls as $call ) {
		$name      = isset( $call['ability'] ) ? (string) $call['ability'] : '';
		$args      = isset( $call['args'] ) && is_array( $call['args'] ) ? $call['args'] : array();
		$scope     = isset( $call['scope'] ) && is_array( $call['scope'] ) ? $call['scope'] : array();
		$results[] = saiap_collect_call( $name, $args, $scope );
		saiap_collect_touch( $args );
	}
	$report = array( 'results' => $results );
	saiap_collect_remember( $id, $report );
	saiap_collect_report( $id, $report, $license_key );
	return 'ran';
}

/**
 * Keep a job's report (the last 30), so a report that did not land is sent again rather than the job run twice.
 *
 * @param string $id     Job id.
 * @param array  $report What is reported for it.
 * @return void
 */
function saiap_collect_remember( $id, $report ) {
	$done        = get_option( 'saiap_collect_done', array() );
	$done        = is_array( $done ) ? $done : array();
	$done[ $id ] = $report;
	if ( count( $done ) > 30 ) {
		$done = array_slice( $done, -30, null, true );
	}
	update_option( 'saiap_collect_done', $done, false );
}

/**
 * A post a change read or wrote goes into the next upload, so the snapshot has it as it is now.
 *
 * @param array $args The call's input (its post_id, when it has one).
 * @return void
 */
function saiap_collect_touch( $args ) {
	$post_id = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;
	if ( $post_id <= 0 ) {
		return;
	}
	$pending   = get_option( 'saiap_collect_pending', array() );
	$pending   = is_array( $pending ) ? $pending : array();
	$pending[] = $post_id;
	update_option( 'saiap_collect_pending', array_values( array_unique( array_map( 'intval', $pending ) ) ), false );
}

/**
 * POST /api/site-agent/collect/report.
 *
 * @param string $id          Job id.
 * @param array  $report      { results }, { stale } or { error }.
 * @param string $license_key License key.
 * @return bool
 */
function saiap_collect_report( $id, $report, $license_key ) {
	$response = wp_remote_post(
		SAIAP_PREMIUM_API_URL . '/api/site-agent/collect/report',
		array(
			'timeout' => 60,
			'headers' => array(
				'Content-Type'  => 'application/json',
				'X-License-Key' => $license_key,
			),
			'body'    => wp_json_encode(
				array_merge(
					array(
						'domain' => saiap_get_server_host(),
						'job_id' => $id,
					),
					$report
				)
			),
		)
	);
	if ( is_wp_error( $response ) ) {
		error_log( '[saiap_collect] report failed: ' . $response->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- records the change run's outcome in the host's PHP error log for diagnosis; nothing is printed.
		return false;
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( 200 !== $code ) {
		error_log( '[saiap_collect] report returned ' . $code ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- records the change run's outcome in the host's PHP error log for diagnosis; nothing is printed.
		return false;
	}
	return true;
}
