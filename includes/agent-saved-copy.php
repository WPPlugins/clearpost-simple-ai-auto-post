<?php
/**
 * The saved copy of the Dashboard (mock 6.3, 6.4).
 *
 * Every time the Dashboard chat, its side panel, the calendar and the feed load
 * from ClearPost, the answer is kept here, in this WordPress. When ClearPost
 * cannot be reached, or cannot confirm the subscription on this copy of the
 * site, the proxies answer the browser with that copy (a 200 carrying a
 * `saved` block) instead of an error, so the customer keeps the chat, the plan
 * and the calendar in front of them and the browser logs no failed request.
 *
 * Option `saiap_agent_saved_copy` (not autoloaded):
 *   saved_at  int    epoch seconds of the last good load
 *   thread    array  GET /api/site-agent/thread, entries merged across reads
 *   panel     array  GET /api/site-agent/panel
 *   feed      array  GET /api/site-agent/feed (as the feed proxy answers it)
 *   calendar  array  GET /api/seo/calendar (as the calendar proxy answers it)
 *   setup     array  the setup session's replayed events [{type, id, ts, data}]
 *
 * Option `saiap_agent_site_copy`: {subscription: active|trial, since: int},
 * present while ClearPost answers this site's key with `site_copy`.
 *
 * Option `saiap_agent_outbox`: messages written while ClearPost was
 * unreachable, [{text, at}], sent on the next read that gets through.
 *
 * @package Simple_Ai_Auto_Post
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The saved copy, or an empty array.
 *
 * @return array
 */
function saiap_agent_saved_get() {
	$copy = get_option( 'saiap_agent_saved_copy', array() );
	return is_array( $copy ) ? $copy : array();
}

/**
 * Keep one part of a good load. The time is refreshed at most every five
 * minutes when nothing changed, so a poll does not rewrite the option.
 *
 * @param string $part  thread, panel, feed, calendar or setup.
 * @param array  $value What loaded.
 */
function saiap_agent_saved_put( $part, $value ) {
	$copy = saiap_agent_saved_get();
	$now  = time();
	if ( isset( $copy[ $part ] ) && $copy[ $part ] === $value && isset( $copy['saved_at'] ) && $now - (int) $copy['saved_at'] < 5 * MINUTE_IN_SECONDS ) {
		return;
	}
	$copy[ $part ]    = $value;
	$copy['saved_at'] = $now;
	update_option( 'saiap_agent_saved_copy', $copy, false );
}

/**
 * Keep a thread read. A read of what is newer (`after`) adds to the saved
 * entries; a whole read replaces them.
 *
 * @param array $body        The thread as the backend sent it.
 * @param bool  $incremental True for a read with `after`.
 */
function saiap_agent_saved_put_thread( $body, $incremental ) {
	$copy = saiap_agent_saved_get();
	if ( $incremental && isset( $copy['thread']['entries'] ) && is_array( $copy['thread']['entries'] ) ) {
		$entries = $copy['thread']['entries'];
		$seen    = array();
		foreach ( $entries as $e ) {
			if ( isset( $e['id'] ) ) {
				$seen[ (string) $e['id'] ] = true;
			}
		}
		foreach ( (array) ( $body['entries'] ?? array() ) as $e ) {
			if ( is_array( $e ) && isset( $e['id'] ) && ! isset( $seen[ (string) $e['id'] ] ) ) {
				$entries[] = $e;
			}
		}
		$body = array_merge( $copy['thread'], $body, array( 'entries' => $entries ) );
	}
	saiap_agent_saved_put( 'thread', $body );
}

/**
 * Note what ClearPost said about this site's key: `site_copy` on a 401 marks
 * the site as a copy; any good answer clears it.
 *
 * @param int        $status HTTP status.
 * @param array|null $body   Parsed body.
 */
function saiap_agent_note_standing( $status, $body ) {
	if ( 401 === (int) $status && is_array( $body ) && isset( $body['error'] ) && 'site_copy' === $body['error'] ) {
		$sub = isset( $body['subscription'] ) && 'trial' === $body['subscription'] ? 'trial' : 'active';
		$was = get_option( 'saiap_agent_site_copy', null );
		if ( ! is_array( $was ) || ( $was['subscription'] ?? '' ) !== $sub ) {
			update_option(
				'saiap_agent_site_copy',
				array(
					'subscription' => $sub,
					'since'        => time(),
				),
				false
			);
		}
	} elseif ( 200 === (int) $status && false !== get_option( 'saiap_agent_site_copy', false ) ) {
		delete_option( 'saiap_agent_site_copy' );
	}
}

/**
 * Which saved state a failed call means: `down` (unreachable, or a 5xx),
 * `site_copy` (the key does not open this copy of a live site), or '' (serve
 * no saved copy: the existing error says it).
 *
 * @param int  $status HTTP status (503 for a transport error).
 * @param bool $probe  On a refusal from a route that does not say why (the
 *                     calendar, the setup token), ask a Site Agent route once.
 * @return string
 */
function saiap_agent_saved_state( $status, $probe = false ) {
	$status = (int) $status;
	if ( 0 === $status || $status >= 500 ) {
		return 'down';
	}
	if ( $status >= 401 && $status <= 404 ) {
		if ( ! is_array( get_option( 'saiap_agent_site_copy', null ) ) && $probe && function_exists( 'saiap_agent_api' ) ) {
			saiap_agent_api( 'POST', 'stream/token' );
		}
		if ( is_array( get_option( 'saiap_agent_site_copy', null ) ) ) {
			return 'site_copy';
		}
	}
	return '';
}

/**
 * "8:50 this morning", or "Sep 26, 9:24 PM" for an earlier day: when the copy was saved, on the site's clock.
 *
 * @param int $at Epoch seconds.
 * @return string
 */
function saiap_agent_saved_when( $at ) {
	if ( ! $at ) {
		return '';
	}
	if ( wp_date( 'Y-m-d', $at ) !== wp_date( 'Y-m-d' ) ) {
		return wp_date( 'M j, g:i A', $at );
	}
	$hour = (int) wp_date( 'G', $at );
	$time = wp_date( 'g:i', $at );
	if ( $hour < 12 ) {
		/* translators: %s: a time, such as 8:50. */
		return sprintf( __( '%s this morning', 'clearpost-simple-ai-auto-post' ), $time );
	}
	if ( $hour < 17 ) {
		/* translators: %s: a time, such as 2:10. */
		return sprintf( __( '%s this afternoon', 'clearpost-simple-ai-auto-post' ), $time );
	}
	/* translators: %s: a time, such as 7:40. */
	return sprintf( __( '%s this evening', 'clearpost-simple-ai-auto-post' ), $time );
}

/**
 * The next two planned things after today, from the saved calendar: posts not
 * yet out and page fixes not yet live. `asks` is whether that kind of work
 * waits for her OK (no "always allow" in the saved feed), null when unknown.
 *
 * @param array $copy The saved copy.
 * @return array<int,array>
 */
function saiap_agent_saved_upcoming( $copy ) {
	$cal   = isset( $copy['calendar'] ) && is_array( $copy['calendar'] ) ? $copy['calendar'] : array();
	$today = wp_date( 'Y-m-d' );
	$perms = array();
	foreach ( (array) ( $copy['feed']['permissions'] ?? array() ) as $p ) {
		if ( is_array( $p ) && ! empty( $p['action_type'] ) ) {
			$perms[ $p['action_type'] ] = empty( $p['always_since'] );
		}
	}
	// Posts already written into this WordPress (a draft, or set to publish on their date), by calendar row: "a draft for
	// you" in the copy (mock 6.3), whatever the saved row's own status says.
	$written = array();
	$ids     = array_filter( array_map( 'strval', wp_list_pluck( (array) ( $cal['items'] ?? array() ), 'id' ) ) );
	if ( $ids ) {
		$found = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => array( 'draft', 'pending', 'future' ),
				'posts_per_page' => 100,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one read, only for the saved copy.
					array(
						'key'     => '_saiap_calendar_item_id',
						'value'   => array_values( $ids ),
						'compare' => 'IN',
					),
				),
			)
		);
		foreach ( $found as $post_id ) {
			$written[ (string) get_post_meta( $post_id, '_saiap_calendar_item_id', true ) ] = true;
		}
	}
	$next = array();
	foreach ( (array) ( $cal['items'] ?? array() ) as $item ) {
		$day = isset( $item['scheduled_for'] ) ? substr( (string) $item['scheduled_for'], 0, 10 ) : '';
		if ( $day > $today && ! in_array( $item['status'] ?? '', array( 'published', 'completed', 'skipped', 'failed' ), true ) ) {
			$next[] = array(
				'date'  => $day,
				'kind'  => 'post',
				'title' => (string) ( $item['title'] ?? '' ),
				'asks'  => $perms['generate_post'] ?? null,
				// Already written and waiting for her (mock 6.3: "How to Choose a Chawan, a draft for you").
				'draft' => 'pending_review' === ( $item['status'] ?? '' ) || isset( $written[ (string) ( $item['id'] ?? '' ) ] ),
			);
		}
	}
	foreach ( (array) ( $cal['page_fixes'] ?? array() ) as $fix ) {
		$day = isset( $fix['scheduled_for'] ) ? substr( (string) $fix['scheduled_for'], 0, 10 ) : '';
		if ( $day > $today && ! in_array( $fix['state'] ?? '', array( 'executed', 'reverted', 'skipped', 'failed' ), true ) ) {
			$next[] = array(
				'date'  => $day,
				'kind'  => 'fix',
				'title' => (string) ( $fix['title'] ?? '' ),
				'asks'  => isset( $fix['action_type'] ) ? ( $perms[ $fix['action_type'] ] ?? null ) : null,
			);
		}
	}
	usort(
		$next,
		function ( $a, $b ) {
			return strcmp( $a['date'], $b['date'] );
		}
	);
	$next     = array_slice( $next, 0, 2 );
	$next_day = date_create_immutable( $today, wp_timezone() );
	$tomorrow = $next_day ? $next_day->modify( '+1 day' )->format( 'Y-m-d' ) : '';
	foreach ( $next as &$n ) {
		$d             = date_create_immutable( $n['date'], wp_timezone() );
		$n['day']      = $d ? $d->format( 'D M j' ) : $n['date'];
		$n['tomorrow'] = $n['date'] === $tomorrow;
	}
	unset( $n );
	return $next;
}

/**
 * The `saved` block the browser reads: which state, when the copy was saved,
 * and what the words on screen need from the copy.
 *
 * @param string $state down or site_copy.
 * @return array
 */
function saiap_agent_saved_meta( $state ) {
	$copy = saiap_agent_saved_get();
	$at   = (int) ( $copy['saved_at'] ?? 0 );
	$meta = array(
		'state'        => $state,
		'at'           => $at,
		'when'         => saiap_agent_saved_when( $at ),
		'today'        => wp_date( 'Y-m-d' ),
		'domain'       => saiap_get_server_host(),
		'upcoming'     => saiap_agent_saved_upcoming( $copy ),
	);
	if ( 'site_copy' === $state ) {
		$site_copy            = get_option( 'saiap_agent_site_copy', array() );
		$meta['subscription'] = is_array( $site_copy ) && 'trial' === ( $site_copy['subscription'] ?? '' ) ? 'trial' : 'active';
		$sub                  = get_option( 'saiap_subscription', null );
		if ( is_array( $sub ) && ! empty( $sub['next_charge_at'] ) && strtotime( $sub['next_charge_at'] ) ) {
			$meta['next_charge'] = wp_date( 'M j', strtotime( $sub['next_charge_at'] ) );
		}
	}
	return $meta;
}

/**
 * Answer a failed read with the saved copy of that part, when there is one and
 * the failure is one the copy stands in for. Returns only when it does not.
 *
 * @param string $part   thread, panel, feed or calendar.
 * @param int    $status The failed call's status (503 for a transport error).
 * @param bool   $probe  See saiap_agent_saved_state().
 */
function saiap_agent_saved_reply( $part, $status, $probe = false ) {
	$copy = saiap_agent_saved_get();
	if ( empty( $copy[ $part ] ) || ! is_array( $copy[ $part ] ) ) {
		return;
	}
	$state = saiap_agent_saved_state( $status, $probe );
	if ( '' === $state ) {
		return;
	}
	$out          = $copy[ $part ];
	$out['saved'] = saiap_agent_saved_meta( $state );
	wp_send_json_success( $out );
}

/**
 * Keep the setup session's replay, which the browser reads from the stream
 * itself (an EventSource the proxy cannot make). Only the event types the chat
 * draws are kept.
 */
function saiap_ajax_agent_save_setup() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'error' => 'unauthorized' ), 403 );
	}
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, decoded and checked field by field below.
	$events = isset( $_POST['events'] ) ? json_decode( wp_unslash( $_POST['events'] ), true ) : null;
	if ( ! is_array( $events ) || count( $events ) > 2000 ) {
		wp_send_json_error( array( 'error' => 'events' ) );
	}
	$keep = array( 'turn_start', 'assistant_text', 'tool_call', 'tool_result', 'turn_complete', 'ask_user_question', 'question_answered', 'session_complete', 'session_error', 'supersede' );
	$out  = array();
	foreach ( $events as $e ) {
		if ( is_array( $e ) && isset( $e['type'] ) && in_array( $e['type'], $keep, true ) ) {
			$out[] = array(
				'type' => $e['type'],
				'id'   => isset( $e['id'] ) ? sanitize_text_field( (string) $e['id'] ) : null,
				'ts'   => isset( $e['ts'] ) && is_numeric( $e['ts'] ) ? (float) $e['ts'] : null,
				'data' => isset( $e['data'] ) && is_array( $e['data'] ) ? $e['data'] : array(),
			);
		}
	}
	if ( $out ) {
		saiap_agent_saved_put( 'setup', $out );
	}
	wp_send_json_success( array( 'kept' => count( $out ) ) );
}
add_action( 'wp_ajax_saiap_agent_save_setup', 'saiap_ajax_agent_save_setup' );

/**
 * Send what she wrote while ClearPost was unreachable, oldest first. Stops at
 * the first message that does not go, so the order holds.
 */
function saiap_agent_outbox_flush() {
	$box = get_option( 'saiap_agent_outbox', array() );
	if ( ! is_array( $box ) || ! $box ) {
		return;
	}
	while ( $box ) {
		$sent = saiap_agent_api( 'POST', 'thread', array(), array( 'text' => $box[0]['text'] ) );
		if ( 200 !== $sent['status'] ) {
			break;
		}
		array_shift( $box );
	}
	if ( $box ) {
		update_option( 'saiap_agent_outbox', $box, false );
	} else {
		delete_option( 'saiap_agent_outbox' );
	}
}

/**
 * This WordPress's reconnect claim: a random secret kept only here. The
 * backend gets its SHA-256 and signs the sign-in link over it, and trading the
 * link needs the claim itself, so a forwarded email opens nothing. Kept until
 * a link is used, so every email sent meanwhile works here.
 *
 * @return string
 */
function saiap_reconnect_claim() {
	$claim = (string) get_option( 'saiap_reconnect_claim', '' );
	if ( strlen( $claim ) < 32 ) {
		$claim = wp_generate_password( 48, false, false );
		update_option( 'saiap_reconnect_claim', $claim, false );
	}
	return $claim;
}

/**
 * "Email me a sign-in link" (mock 6.4): POST /api/site-agent/reconnect. The
 * browser gets a 200 either way; `sent_to` is the masked address on success.
 */
function saiap_ajax_agent_reconnect() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'error' => 'unauthorized' ), 403 );
	}
	$result = saiap_agent_api( 'POST', 'reconnect', array(), array( 'claim_hash' => hash( 'sha256', saiap_reconnect_claim() ) ) );
	if ( 200 === $result['status'] && ! empty( $result['body']['sent'] ) ) {
		wp_send_json_success( array( 'sent_to' => isset( $result['body']['sent_to'] ) ? (string) $result['body']['sent_to'] : '' ) );
	}
	wp_send_json_error(
		array(
			'status' => $result['status'],
			'error'  => is_array( $result['body'] ) && isset( $result['body']['error'] ) ? (string) $result['body']['error'] : '',
		)
	);
}
add_action( 'wp_ajax_saiap_agent_reconnect', 'saiap_ajax_agent_reconnect' );

/**
 * The sign-in link from the reconnect email:
 * admin-post.php?action=saiap_reconnect&cp_exp=<epoch s>&cp_t=<sent, ms>&cp_sig=<sig>.
 *
 * NO WORDPRESS NONCE: the link is made by ClearPost and sent by email, so it
 * cannot carry one. The backend's signature over (domain, exp, sent time, the
 * hash of this site's claim) is the proof, checked by POST
 * /api/site-agent/reconnect/confirm together with the claim, which only this
 * database holds; the backend accepts each link once. The action still needs
 * a signed-in admin of this site. A signed-out visitor meets the WordPress
 * login first and comes back to the same link.
 */
function saiap_reconnect() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sign in as an administrator of this site to reconnect ClearPost.', 'clearpost-simple-ai-auto-post' ), 403 );
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- An emailed link; the backend's signature is checked below.
	$exp = isset( $_GET['cp_exp'] ) ? absint( wp_unslash( $_GET['cp_exp'] ) ) : 0;
	$sig = isset( $_GET['cp_sig'] ) ? sanitize_text_field( wp_unslash( $_GET['cp_sig'] ) ) : '';
	$t   = isset( $_GET['cp_t'] ) ? preg_replace( '/[^0-9]/', '', sanitize_text_field( wp_unslash( $_GET['cp_t'] ) ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$claim = (string) get_option( 'saiap_reconnect_claim', '' );
	$ok    = false;
	if ( $exp && '' !== $sig && '' !== $t && '' !== $claim ) {
		$response = wp_remote_post(
			SAIAP_PREMIUM_API_URL . '/api/site-agent/reconnect/confirm',
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'domain' => saiap_get_server_host(),
						'exp'    => $exp,
						't'      => $t,
						'sig'    => $sig,
						'claim'  => $claim,
					)
				),
			)
		);
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			$key  = is_array( $body ) && isset( $body['license_key'] ) ? sanitize_text_field( (string) $body['license_key'] ) : '';
			if ( '' !== $key ) {
				update_option( 'saiap_license_key', $key );
				delete_option( 'saiap_license_invalid' );
				delete_option( 'saiap_agent_site_copy' );
				delete_option( 'saiap_reconnect_claim' );
				$ok = true;
			}
		}
	}
	wp_safe_redirect( admin_url( 'admin.php?page=saiap&tab=home&cp_reconnect=' . ( $ok ? 'done' : 'failed' ) ) );
	exit;
}
add_action( 'admin_post_saiap_reconnect', 'saiap_reconnect' );

/** Signed out: the WordPress login, then back to the same link. */
function saiap_reconnect_signed_out() {
	auth_redirect();
}
add_action( 'admin_post_nopriv_saiap_reconnect', 'saiap_reconnect_signed_out' );

/** What the sign-in link did, once, on the Dashboard it lands on. */
function saiap_reconnect_notice() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only.
	if ( ! isset( $_GET['page'], $_GET['cp_reconnect'] ) || 'saiap' !== $_GET['page'] ) {
		return;
	}
	$done = 'done' === $_GET['cp_reconnect'];
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	?>
	<div class="notice notice-<?php echo $done ? 'success' : 'info'; ?> is-dismissible" data-cp="notice">
		<p>
			<?php
			echo esc_html(
				$done
					? __( 'Reconnected. ClearPost is working on your site again.', 'clearpost-simple-ai-auto-post' )
					: __( "That sign-in link didn't work here. It may have run out, been used already, or been made for another site. Nothing on your site was changed. Press Email me a sign-in link in the chat for a new one, or write to support@clearpostplugin.com.", 'clearpost-simple-ai-auto-post' )
			);
			?>
		</p>
	</div>
	<?php
}
add_action( 'admin_notices', 'saiap_reconnect_notice' );
