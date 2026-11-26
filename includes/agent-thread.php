<?php
/**
 * The agent's conversation and side panel, proxied from the Site Agent backend.
 *
 * GET  /api/site-agent/thread  the conversation after setup (and what the
 *                              customer said during it), oldest first
 * POST /api/site-agent/thread  the customer speaks, or answers a question
 * GET  /api/site-agent/panel   the side panel's sections
 *
 * Shapes: test-harness/parity/CONTRACT-BACKEND.md. The browser never holds the
 * licence key: these go through admin-ajax with the Work tab's nonce.
 *
 * @package Simple_Ai_Auto_Post
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Call a Site Agent route with this site's licence key.
 *
 * @param string     $method GET or POST.
 * @param string     $route  For example 'thread'.
 * @param array      $query  Query args (GET).
 * @param array|null $body   JSON body (POST).
 * @param array      $headers Extra request headers.
 * @param int        $timeout Seconds to wait (the usage read waits 3, so no page is held up).
 * @return array{status:int,body:array|null}
 */
function saiap_agent_api( $method, $route, $query = array(), $body = null, $headers = array(), $timeout = 15 ) {
	$license_key = saiap_work_feed_get_license_key();
	$domain      = saiap_get_server_host();
	if ( empty( $license_key ) || empty( $domain ) ) {
		return array( 'status' => 400, 'body' => null );
	}
	$url  = SAIAP_PREMIUM_API_URL . '/api/site-agent/' . $route;
	$args = array(
		'timeout' => $timeout,
		'headers' => array_merge(
			(array) $headers,
			array(
				'Content-Type'  => 'application/json',
				'X-License-Key' => $license_key,
			)
		),
	);
	if ( 'POST' === $method ) {
		$args['body'] = wp_json_encode( array_merge( array( 'domain' => $domain ), (array) $body ) );
		$response     = wp_remote_post( $url, $args );
	} else {
		$response = wp_remote_get( add_query_arg( array_merge( array( 'domain' => $domain ), $query ), $url ), $args );
	}
	if ( is_wp_error( $response ) ) {
		return array( 'status' => 503, 'body' => null );
	}
	$parsed = json_decode( wp_remote_retrieve_body( $response ), true );
	$status = (int) wp_remote_retrieve_response_code( $response );
	if ( function_exists( 'saiap_agent_note_standing' ) ) {
		saiap_agent_note_standing( $status, $parsed );
	}
	return array(
		'status' => $status,
		'body'   => is_array( $parsed ) ? $parsed : null,
	);
}

/**
 * Answer the browser with what the backend said: its body on a 200, its
 * status and error code otherwise (the chat words the refusal itself).
 *
 * @param array $result From saiap_agent_api().
 */
function saiap_agent_api_reply( $result ) {
	if ( 200 === $result['status'] && is_array( $result['body'] ) ) {
		wp_send_json_success( $result['body'] );
	}
	$error = is_array( $result['body'] ) && isset( $result['body']['error'] ) ? (string) $result['body']['error'] : '';
	wp_send_json_error(
		array(
			'status' => $result['status'],
			'error'  => $error,
		),
		$result['status'] >= 400 ? $result['status'] : 502
	);
}

/**
 * Keyed hashes of this site's admin addresses: the site's own (Settings >
 * General) and the signed-in administrator's, each an HMAC-SHA256 keyed with
 * the license key, so a list of known addresses cannot be matched against
 * them. Never the addresses themselves, and sent in a header, never the URL.
 * The backend sends one-click approve links only to an address that matches
 * one of these, so an address nobody has shown to be this site's admin gets
 * the Dashboard link instead (#104, pre-launch review 2026-10-30). Called
 * only behind the chat's manage_options check.
 *
 * @return string[]
 */
function saiap_agent_admin_email_hashes() {
	$key = saiap_work_feed_get_license_key();
	if ( empty( $key ) ) {
		return array();
	}
	$emails = array( (string) get_option( 'admin_email', '' ), (string) wp_get_current_user()->user_email );
	$out    = array();
	foreach ( $emails as $email ) {
		$email = strtolower( trim( $email ) );
		if ( is_email( $email ) ) {
			$out[] = hash_hmac( 'sha256', $email, $key );
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * The conversation, newer than `after` when given.
 */
function saiap_ajax_agent_thread() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'error' => 'unauthorized' ), 403 );
	}
	$query = array();
	if ( isset( $_POST['after'] ) && '' !== $_POST['after'] ) {
		$query['after'] = absint( wp_unslash( $_POST['after'] ) );
	} elseif ( isset( $_POST['seen'] ) && '' !== $_POST['seen'] ) {
		// Her last visit (unix seconds), on the first read: the agent writes what it did since (#104 round 29).
		$query['seen'] = absint( wp_unslash( $_POST['seen'] ) );
	}
	if ( ! isset( $query['after'] ) ) {
		// The site's own time zone (Settings > General), so her morning is her site's morning (#104 round 31).
		// add_query_arg does not encode: "+02:00" would arrive as " 02:00".
		$query['tz'] = rawurlencode( wp_timezone_string() );
	}
	$headers = array();
	if ( ! isset( $query['after'] ) ) {
		$admins = saiap_agent_admin_email_hashes();
		if ( $admins ) {
			$headers['X-ClearPost-Admins'] = implode( ',', $admins );
		}
	}
	// The Dashboard chat asks for the saved copy (agent-saved-copy.php): words
	// kept while ClearPost was away go first, then a good read is kept, and a
	// failed one is answered from the copy.
	$saved = ! empty( $_POST['saved'] );
	if ( $saved ) {
		saiap_agent_outbox_flush();
	}
	$result = saiap_agent_api( 'GET', 'thread', $query, null, $headers );
	if ( $saved ) {
		if ( 200 === $result['status'] && is_array( $result['body'] ) ) {
			saiap_agent_saved_put_thread( $result['body'], isset( $query['after'] ) );
		} else {
			saiap_agent_saved_reply( 'thread', $result['status'] );
		}
	}
	saiap_agent_api_reply( $result );
}
add_action( 'wp_ajax_saiap_agent_thread', 'saiap_ajax_agent_thread' );

/**
 * The customer speaks: words in the reply box, or an answer to a question.
 */
function saiap_ajax_agent_thread_send() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'error' => 'unauthorized' ), 403 );
	}
	$text = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '';
	$body = array( 'text' => $text );
	if ( ! empty( $_POST['question_id'] ) ) {
		$body['question_id'] = sanitize_text_field( wp_unslash( $_POST['question_id'] ) );
		$body['key']         = isset( $_POST['key'] ) && '' !== $_POST['key'] ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : null;
		// An answer from an email link carries the link's signature (the backend refuses it without).
		if ( isset( $_POST['via'] ) && 'email' === $_POST['via'] ) {
			$body['via'] = 'email';
			$body['exp'] = isset( $_POST['exp'] ) ? absint( wp_unslash( $_POST['exp'] ) ) : 0;
			$body['sig'] = isset( $_POST['sig'] ) ? sanitize_text_field( wp_unslash( $_POST['sig'] ) ) : '';
		}
	}
	// Asked from an item's drawer: what it is about, shown with the words.
	if ( empty( $body['question_id'] ) && ! empty( $_POST['about_label'] ) ) {
		$body['about'] = array(
			'calendar_item_id' => isset( $_POST['about_calendar_item_id'] ) ? sanitize_text_field( wp_unslash( $_POST['about_calendar_item_id'] ) ) : '',
			'action_id'        => isset( $_POST['about_action_id'] ) ? sanitize_text_field( wp_unslash( $_POST['about_action_id'] ) ) : '',
			'label'            => sanitize_text_field( wp_unslash( $_POST['about_label'] ) ),
		);
	}
	// "Ask me to track another search" on Results: the backend reads the search from her words and tracks it.
	if ( empty( $body['question_id'] ) && isset( $_POST['topic'] ) && 'rank_tracking' === $_POST['topic'] ) {
		$body['topic'] = 'rank_tracking';
	}
	if ( '' === trim( $text ) && empty( $body['question_id'] ) ) {
		wp_send_json_error( array( 'error' => 'empty' ), 400 );
	}
	$result = saiap_agent_api( 'POST', 'thread', array(), $body );
	// ClearPost is unreachable: words in the reply box are kept here and sent
	// on the next read that gets through (mock 6.3, "Write here. It sends as
	// soon as ClearPost is back.").
	if ( ! empty( $_POST['saved'] ) && empty( $body['question_id'] ) && empty( $body['about'] ) && 'down' === saiap_agent_saved_state( $result['status'] ) ) {
		$box   = get_option( 'saiap_agent_outbox', array() );
		$box   = is_array( $box ) ? $box : array();
		$at    = gmdate( 'Y-m-d\TH:i:s\Z' );
		$box[] = array(
			'text' => $text,
			'at'   => $at,
		);
		update_option( 'saiap_agent_outbox', $box, false );
		wp_send_json_success(
			array(
				'queued'  => true,
				'entries' => array(
					array(
						'kind'   => 'customer',
						'id'     => 'queued-' . count( $box ) . '-' . time(),
						'at'     => $at,
						'text'   => $text,
						'label'  => null,
						'via'    => 'chat',
						'queued' => true,
					),
				),
			)
		);
	}
	saiap_agent_api_reply( $result );
}
add_action( 'wp_ajax_saiap_agent_thread_send', 'saiap_ajax_agent_thread_send' );

/**
 * The customer changes an answer they already gave (the Change link on a
 * collapsed question): POST /api/site-agent/thread/answer.
 */
function saiap_ajax_agent_thread_change() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'error' => 'unauthorized' ), 403 );
	}
	$question_id = isset( $_POST['question_id'] ) ? sanitize_text_field( wp_unslash( $_POST['question_id'] ) ) : '';
	if ( '' === $question_id ) {
		wp_send_json_error( array( 'error' => 'question_id' ), 400 );
	}
	$body = array( 'question_id' => $question_id );
	if ( isset( $_POST['key'] ) && '' !== $_POST['key'] ) {
		$body['key'] = sanitize_text_field( wp_unslash( $_POST['key'] ) );
	}
	$text = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '';
	if ( '' !== $text ) {
		$body['text'] = $text;
	}
	saiap_agent_api_reply( saiap_agent_api( 'POST', 'thread/answer', array(), $body ) );
}
add_action( 'wp_ajax_saiap_agent_thread_change', 'saiap_ajax_agent_thread_change' );

/**
 * A card's button the agent acts on (Show me the full math, Set this as our target, Why this?, Change it, ...):
 * POST /api/site-agent/thread/press with the projection entry's id or the waiting change's action id.
 */
function saiap_ajax_agent_thread_press() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'error' => 'unauthorized' ), 403 );
	}
	$does = isset( $_POST['does'] ) ? sanitize_key( wp_unslash( $_POST['does'] ) ) : '';
	if ( '' === $does ) {
		wp_send_json_error( array( 'error' => 'does' ), 400 );
	}
	$body = array( 'does' => $does );
	if ( isset( $_POST['entry_id'] ) && '' !== $_POST['entry_id'] ) {
		$body['entry_id'] = absint( wp_unslash( $_POST['entry_id'] ) );
	}
	if ( isset( $_POST['action_id'] ) && '' !== $_POST['action_id'] ) {
		$body['action_id'] = sanitize_text_field( wp_unslash( $_POST['action_id'] ) );
	}
	saiap_agent_api_reply( saiap_agent_api( 'POST', 'thread/press', array(), $body ) );
}
add_action( 'wp_ajax_saiap_agent_thread_press', 'saiap_ajax_agent_thread_press' );

/**
 * The post a calendar item became on this site, or 0. Trashed ones too: she trashed it, and that is the answer.
 *
 * @param string $item The calendar item id.
 * @return int
 */
function saiap_publish_here_post( $item ) {
	$posts = get_posts(
		array(
			'post_type'      => 'any',
			'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
			'meta_key'       => '_clearpost_calendar_item_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => $item, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'posts_per_page' => 1,
			'fields'         => 'ids',
		)
	);
	return $posts ? (int) $posts[0] : 0;
}

/**
 * She said now: a scheduled post goes live with today's date, never a date still ahead. Only `future`: a post she has
 * not allowed arrives as a draft, and stays one.
 *
 * @param int $post_id The post.
 * @return string|null The status it holds now, or null when there is no post.
 */
function saiap_publish_here_now( $post_id ) {
	if ( ! $post_id ) {
		return null;
	}
	if ( 'future' === get_post_status( $post_id ) ) {
		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_status'   => 'publish',
				'post_date'     => current_time( 'mysql' ),
				'post_date_gmt' => current_time( 'mysql', true ),
				'edit_date'     => true,
			)
		);
	}
	return get_post_status( $post_id );
}

/**
 * "Publish it now, from here" (mock 6.5b): runs inside her WordPress, so her site's security never sees it. Pulls the
 * post if it is not here yet (the pull applies her publishing permission: a post she has not allowed arrives as a
 * draft) and publishes it first, so a host's time limit cannot cost her that. Then one short check-in for a change
 * waiting on this site, with no whole snapshot, and it tells ClearPost the status the post holds now.
 */
function saiap_ajax_agent_publish_here() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'error' => 'unauthorized' ), 403 );
	}
	$item  = isset( $_POST['calendar_item_id'] ) ? sanitize_text_field( wp_unslash( $_POST['calendar_item_id'] ) ) : '';
	$entry = isset( $_POST['entry_id'] ) ? absint( $_POST['entry_id'] ) : 0;
	if ( '' === $item || ! $entry ) {
		wp_send_json_error( array( 'error' => 'missing' ), 400 );
	}
	ignore_user_abort( true );
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- pulling and publishing the post must finish once started; the host's default limit can be shorter.
	}
	saiap_do_pull_pending_posts();
	$status = saiap_publish_here_now( saiap_publish_here_post( $item ) );
	if ( 'publish' !== $status ) {
		// A draft she allowed waits as a job here; the job may schedule it.
		saiap_collect_run( false, 'publish_here' );
		$status = saiap_publish_here_now( saiap_publish_here_post( $item ) );
	}
	// A draft here with nothing waiting for it: published if her permission covers it now, and ClearPost says whether it does.
	if ( 'draft' === $status ) {
		$check = saiap_agent_api( 'POST', 'thread/publish-here', array(), array( 'check' => true, 'calendar_item_id' => $item ), array(), 15 );
		if ( 200 === $check['status'] && ! empty( $check['body']['allowed'] ) ) {
			wp_update_post(
				array(
					'ID'            => saiap_publish_here_post( $item ),
					'post_status'   => 'publish',
					'post_date'     => current_time( 'mysql' ),
					'post_date_gmt' => current_time( 'mysql', true ),
					'edit_date'     => true,
				)
			);
			$status = get_post_status( saiap_publish_here_post( $item ) );
		}
	}
	$res = saiap_agent_api(
		'POST',
		'thread/publish-here',
		array(),
		array(
			'entry_id'         => $entry,
			'calendar_item_id' => $item,
			'status'           => $status,
		),
		array(),
		30
	);
	if ( 200 !== $res['status'] ) {
		wp_send_json_error( array( 'error' => 'not_reported', 'status' => $status ), 502 );
	}
	wp_send_json_success( array( 'status' => $status ) );
}
add_action( 'wp_ajax_saiap_agent_publish_here', 'saiap_ajax_agent_publish_here' );

/**
 * A correction to a line of the side panel ("Click any line to correct it"): POST /api/site-agent/panel/field.
 */
function saiap_ajax_agent_panel_field() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'error' => 'unauthorized' ), 403 );
	}
	$body = array(
		'section_id' => isset( $_POST['section_id'] ) ? sanitize_text_field( wp_unslash( $_POST['section_id'] ) ) : '',
		'label'      => isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '',
		'value'      => isset( $_POST['value'] ) ? sanitize_textarea_field( wp_unslash( $_POST['value'] ) ) : '',
	);
	if ( '' === trim( $body['value'] ) || '' === $body['label'] ) {
		wp_send_json_error( array( 'error' => 'empty' ), 400 );
	}
	saiap_agent_api_reply( saiap_agent_api( 'POST', 'panel/field', array(), $body ) );
}
add_action( 'wp_ajax_saiap_agent_panel_field', 'saiap_ajax_agent_panel_field' );

/**
 * The side panel.
 */
function saiap_ajax_agent_panel() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'error' => 'unauthorized' ), 403 );
	}
	$result = saiap_agent_api( 'GET', 'panel' );
	if ( ! empty( $_POST['saved'] ) ) {
		if ( 200 === $result['status'] && is_array( $result['body'] ) ) {
			saiap_agent_saved_put( 'panel', $result['body'] );
		} else {
			saiap_agent_saved_reply( 'panel', $result['status'] );
		}
	}
	saiap_agent_api_reply( $result );
}
add_action( 'wp_ajax_saiap_agent_panel', 'saiap_ajax_agent_panel' );

/**
 * An answer from an email link (?cp_q=<question_id>&cp_a=<key>, or &cp_else=1),
 * for the chat to send or open. Read-only here: the chat sends it.
 *
 * @return array{question_id:string,key:string,else:bool,exp:int,sig:string}|null
 */
function saiap_agent_email_answer() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only; the chat sends the answer through the nonce-checked AJAX above.
	if ( empty( $_GET['cp_q'] ) ) {
		return null;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	return array(
		'question_id' => sanitize_text_field( wp_unslash( $_GET['cp_q'] ) ),
		'key'         => isset( $_GET['cp_a'] ) ? sanitize_text_field( wp_unslash( $_GET['cp_a'] ) ) : '',
		'else'        => ! empty( $_GET['cp_else'] ),
		// The link's signature, sent back as it came: only the backend can check it.
		'exp'         => isset( $_GET['cp_exp'] ) ? absint( wp_unslash( $_GET['cp_exp'] ) ) : 0,
		'sig'         => isset( $_GET['cp_sig'] ) ? sanitize_text_field( wp_unslash( $_GET['cp_sig'] ) ) : '',
	);
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
}

/**
 * One calendar item or change, opened in the drawer: GET /api/site-agent/item.
 * A written post also gets its draft as it is on this site (title, opening,
 * words, links to the shop, photos), which only WordPress knows.
 */
function saiap_ajax_agent_item() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'error' => 'unauthorized' ), 403 );
	}
	$query = array();
	if ( ! empty( $_POST['calendar_item_id'] ) ) {
		$query['calendar_item_id'] = sanitize_text_field( wp_unslash( $_POST['calendar_item_id'] ) );
	} elseif ( ! empty( $_POST['action_id'] ) ) {
		$query['action_id'] = sanitize_text_field( wp_unslash( $_POST['action_id'] ) );
	} else {
		wp_send_json_error( array( 'error' => 'id' ), 400 );
	}
	$result = saiap_agent_api( 'GET', 'item', $query );
	if ( 200 === $result['status'] && is_array( $result['body'] ) && 'post' === ( $result['body']['kind'] ?? '' ) ) {
		// By the post's id when the backend knows it (#104 item `wp_post_id`): a pushed post may carry no calendar meta.
		$post = saiap_agent_find_post(
			isset( $result['body']['calendar_item_id'] ) ? (string) $result['body']['calendar_item_id'] : '',
			isset( $result['body']['wp_post_id'] ) ? absint( $result['body']['wp_post_id'] ) : 0
		);
		if ( $post ) {
			$result['body']['local_draft'] = saiap_agent_draft_summary( $post );
		}
	}
	// A page fix whose title would be its path: the page's own title from this site, as the feed's cards get it.
	if ( 200 === $result['status'] && is_array( $result['body'] ) && 'fix' === ( $result['body']['kind'] ?? '' ) ) {
		$named = saiap_agent_enrich_page_title(
			array(
				'target_label' => isset( $result['body']['title'] ) ? (string) $result['body']['title'] : '',
				'target_path'  => isset( $result['body']['url'] ) ? (string) wp_parse_url( 'https://' . $result['body']['url'], PHP_URL_PATH ) : '',
			)
		);
		if ( ! empty( $named['target_label'] ) ) {
			$result['body']['title'] = $named['target_label'];
		}
	}
	saiap_agent_api_reply( $result );
}
add_action( 'wp_ajax_saiap_agent_item', 'saiap_ajax_agent_item' );

/**
 * The WordPress post a calendar row or a change is about: by id when the
 * backend knows it, else the post ClearPost wrote for that calendar row.
 *
 * @param string $calendar_item_id The calendar row.
 * @param int    $wp_post_id       The post id, when known.
 * @return WP_Post|null
 */
function saiap_agent_find_post( $calendar_item_id, $wp_post_id ) {
	if ( $wp_post_id > 0 ) {
		$post = get_post( $wp_post_id );
		if ( $post && 'trash' !== $post->post_status ) {
			return $post;
		}
	}
	if ( '' === $calendar_item_id ) {
		return null;
	}
	$found = get_posts(
		array(
			'post_type'      => 'any',
			'post_status'    => array( 'draft', 'pending', 'future', 'publish', 'private' ),
			'posts_per_page' => 1,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One row, by the meta the generator writes.
			'meta_query'     => array(
				array(
					'key'   => '_saiap_calendar_item_id',
					'value' => $calendar_item_id,
				),
			),
		)
	);
	return $found ? $found[0] : null;
}

/**
 * A post's draft, as the item drawer shows it: its opening, how long it is,
 * how many links point into the site, how many photos it carries, and where
 * to edit it.
 *
 * @param WP_Post $post The post.
 * @return array
 */
function saiap_agent_draft_summary( $post ) {
	$html  = (string) $post->post_content;
	$text  = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( strip_shortcodes( $html ) ) ) );
	$words = '' === $text ? 0 : count( preg_split( '/\s+/u', $text ) );
	$home  = wp_parse_url( home_url(), PHP_URL_HOST );
	$links = 0;
	if ( preg_match_all( '/<a\s[^>]*href=["\']([^"\']+)["\']/i', $html, $m ) ) {
		foreach ( $m[1] as $href ) {
			$host = wp_parse_url( $href, PHP_URL_HOST );
			if ( ! $host || $host === $home ) {
				++$links;
			}
		}
	}
	$photos = preg_match_all( '/<img\s/i', $html );
	// The opening: the first paragraph, as the drawer shows it (mock 7.1). A post with none: its first 320 characters.
	$opening = '';
	if ( preg_match( '/<p\b[^>]*>(.*?)<\/p>/is', $html, $first ) ) {
		$opening = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $first[1] ) ) );
	}
	return array(
		'post_id'  => (int) $post->ID,
		'title'    => (string) $post->post_title,
		'status'   => $post->post_status,
		'excerpt'  => '' !== $opening ? $opening : wp_html_excerpt( $text, 320, '' ),
		// A shop's links point at its shop ("3 links to your shop").
		'site_word' => class_exists( 'WooCommerce' ) ? 'shop' : 'site',
		'words'    => $words,
		'links'    => $links,
		'photos'   => (int) $photos,
		'edit_url' => get_edit_post_link( $post->ID, 'raw' ),
		'url'      => 'publish' === $post->post_status ? get_permalink( $post ) : '',
	);
}

/**
 * A page change whose heading would be its path ("/all-in-one-seo-honest-2026-review-for-wordpress"):
 * the page's own title, read from this site. The backend sends the stored title when it has one;
 * this covers the pages it never stored (pilot defect 1, 2026-10-22).
 *
 * @param array $action One feed action.
 * @return array
 */
function saiap_agent_enrich_page_title( $action ) {
	$label = isset( $action['target_label'] ) ? (string) $action['target_label'] : '';
	$path  = isset( $action['target_path'] ) ? (string) $action['target_path'] : '';
	if ( '' !== $label && $label !== $path && '/' !== substr( $label, 0, 1 ) ) {
		return $action;
	}
	$post_id = isset( $action['wp_post_id'] ) ? (int) $action['wp_post_id'] : 0;
	$post    = $post_id ? get_post( $post_id ) : null;
	if ( ! $post && '' !== $path ) {
		$found = url_to_postid( home_url( $path ) );
		if ( ! $found ) {
			$page  = get_page_by_path( trim( $path, '/' ), OBJECT, array( 'page', 'post', 'product' ) );
			$found = $page ? $page->ID : 0;
		}
		$post = $found ? get_post( $found ) : null;
	}
	if ( $post && 'trash' !== $post->post_status ) {
		$title = wp_strip_all_tags( get_the_title( $post ) );
		if ( '' !== trim( $title ) ) {
			$action['target_label'] = html_entity_decode( $title, ENT_QUOTES, 'UTF-8' );
		}
	}
	return $action;
}

/**
 * A `generate_post` change from the feed, with the post's draft read from
 * this site when the backend sent none (mock 3.3, 4.1b): the title, a byline
 * with where it will live, its opening paragraphs and list items. Also the
 * editor link for "Open in the WordPress editor".
 *
 * @param array $action One feed action.
 * @return array
 */
function saiap_agent_enrich_post_action( $action ) {
	if ( ! is_array( $action ) ) {
		return $action;
	}
	// A draft the agent would move to the Trash: its edit screen, or the Trash once it is there.
	if ( 'trash_draft' === ( $action['action_type'] ?? '' ) ) {
		$id   = isset( $action['wp_post_id'] ) ? (int) $action['wp_post_id'] : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( $post && 'trash' !== $post->post_status ) {
			$action['edit_url'] = get_edit_post_link( $post->ID, 'raw' );
		} elseif ( $post ) {
			$action['trash_url'] = admin_url( 'edit.php?post_status=trash&post_type=' . $post->post_type );
		}
		return $action;
	}
	if ( 'generate_post' !== ( $action['action_type'] ?? '' ) ) {
		return saiap_agent_enrich_page_title( $action );
	}
	$post = saiap_agent_find_post(
		isset( $action['calendar_item_id'] ) ? (string) $action['calendar_item_id'] : '',
		isset( $action['wp_post_id'] ) ? (int) $action['wp_post_id'] : 0
	);
	if ( ! $post ) {
		return $action;
	}
	$action['wp_post_id'] = (int) $post->ID;
	$action['edit_url']   = get_edit_post_link( $post->ID, 'raw' );
	if ( empty( $action['draft'] ) ) {
		$blocks = array();
		if ( preg_match_all( '/<(p|li)\b[^>]*>(.*?)<\/\1>/is', (string) $post->post_content, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $el ) {
				$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $el[2] ) ) );
				if ( '' !== $text ) {
					$blocks[] = array(
						'kind' => strtolower( $el[1] ),
						'text' => $text,
					);
				}
				if ( count( $blocks ) >= 10 ) {
					break;
				}
			}
		}
		$author = get_the_author_meta( 'display_name', (int) $post->post_author );
		$where  = preg_replace( '#^https?://#', '', (string) get_permalink( $post ) );
		$status = 'publish' === $post->post_status ? __( 'Published', 'clearpost-simple-ai-auto-post' ) : __( 'Draft', 'clearpost-simple-ai-auto-post' );
		$action['draft'] = array(
			'title'  => get_the_title( $post ),
			// The byline, so a name on the post is never a surprise (mock 4.1b, T240). "Your account" only when it is hers.
			'meta'   => array_values(
				array_filter(
					array(
						implode( ' · ', array_filter( array( $status, $where ) ) ),
						! $author ? '' : ( (int) $post->post_author === get_current_user_id()
							/* translators: %s: the post author's display name. */
							? sprintf( __( 'Author: %s, your WordPress account, since it\'s your site. You can pick another author in the WordPress editor.', 'clearpost-simple-ai-auto-post' ), $author )
							/* translators: %s: the post author's display name. */
							: sprintf( __( 'Author: %s. You can pick another author in the WordPress editor.', 'clearpost-simple-ai-auto-post' ), $author ) ),
					)
				)
			),
			'blocks' => $blocks,
		);
	}
	return $action;
}

/**
 * "Open in the WordPress editor" for a change whose post is a draft on this
 * site: straight to its edit screen, or to Posts when it cannot be found.
 */
function saiap_open_in_editor() {
	if ( ! current_user_can( 'edit_posts' ) ) {
		wp_die( esc_html__( 'You cannot edit posts on this site.', 'clearpost-simple-ai-auto-post' ), 403 );
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- A redirect to a screen WordPress checks itself; nothing is written.
	$post = saiap_agent_find_post(
		isset( $_GET['calendar_item_id'] ) ? sanitize_text_field( wp_unslash( $_GET['calendar_item_id'] ) ) : '',
		isset( $_GET['post_id'] ) ? absint( wp_unslash( $_GET['post_id'] ) ) : 0
	);
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	wp_safe_redirect( $post ? get_edit_post_link( $post->ID, 'raw' ) : admin_url( 'edit.php?post_status=draft' ) );
	exit;
}
add_action( 'admin_post_saiap_open_in_editor', 'saiap_open_in_editor' );

/**
 * "Preview the whole page": a waiting page fix, shown as the whole page will
 * read once it is allowed. The page as it is on this site now, the section the
 * change adds below it, and the Google result above it, from the change's
 * preview. Nothing is written: the page itself is untouched until the customer
 * allows the change.
 */
function saiap_preview_change() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You cannot see this preview.', 'clearpost-simple-ai-auto-post' ), 403 );
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only.
	$action_id = isset( $_GET['action_id'] ) ? sanitize_text_field( wp_unslash( $_GET['action_id'] ) ) : '';
	$result    = saiap_agent_api( 'GET', 'feed', array( 'limit' => 200 ) );
	$change    = null;
	if ( 200 === $result['status'] && isset( $result['body']['actions'] ) && is_array( $result['body']['actions'] ) ) {
		foreach ( $result['body']['actions'] as $a ) {
			if ( isset( $a['id'] ) && (string) $a['id'] === $action_id ) {
				$change = $a;
				break;
			}
		}
	}
	if ( ! $change ) {
		wp_die( esc_html__( 'This change is not waiting any more, or ClearPost could not be reached. Nothing on your page has changed.', 'clearpost-simple-ai-auto-post' ), '', array( 'response' => 404 ) );
	}
	saiap_agent_note_preview_opened( $action_id );
	// A version after the first draws no columns on its card, and its whole page comes on its own.
	$after = isset( $change['preview']['after'] ) && is_array( $change['preview']['after'] ) ? $change['preview']['after'] : array();
	if ( ! $after && isset( $change['whole_page'] ) && is_array( $change['whole_page'] ) ) {
		$after = $change['whole_page'];
	}
	$path    = isset( $change['target_path'] ) ? (string) $change['target_path'] : '';
	$post_id = '' !== $path ? url_to_postid( home_url( $path ) ) : 0;
	if ( ! $post_id && '' !== $path ) {
		$page    = get_page_by_path( trim( $path, '/' ), OBJECT, array( 'page', 'post', 'product' ) );
		$post_id = $page ? $page->ID : 0;
	}
	$post  = $post_id ? get_post( $post_id ) : null;
	$title = ! empty( $after['page']['title'] ) ? $after['page']['title'] : ( $post ? get_the_title( $post ) : (string) ( $change['target_label'] ?? '' ) );

	nocache_headers();
	header( 'Content-Type: text/html; charset=utf-8' );
	echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html( $title ) . '</title>';
	echo '<style>body{margin:0;font:16px/1.6 -apple-system,"Segoe UI",Roboto,sans-serif;color:#1f2937;background:#f6f7f7}main{max-width:760px;margin:0 auto;padding:24px}.note{background:#eef2ff;border:1px solid #c7d2fe;border-radius:10px;padding:12px 16px;font-size:14px}.serp{background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:14px 16px;margin:16px 0}.serp .u{font-size:13px;color:#4b5563}.serp .t{font-size:19px;color:#1a0dab}.serp .d{font-size:14px;color:#4b5563}article{background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:24px 28px}.new{border-left:3px solid #4f46e5;background:#f5f7ff;padding:12px 16px;margin-top:24px}.tag{font-size:12px;font-weight:600;color:#4f46e5;text-transform:uppercase;letter-spacing:.04em}</style></head><body><main>';
	echo '<p class="note">' . esc_html__( 'A preview, not your live page. This is how the page reads once you allow the change; until then nothing on it changes.', 'clearpost-simple-ai-auto-post' ) . '</p>';
	if ( ! empty( $after['serp'] ) && is_array( $after['serp'] ) ) {
		echo '<div class="serp"><div class="u">' . esc_html( (string) ( $after['serp']['url'] ?? '' ) ) . '</div><div class="t">' . esc_html( (string) ( $after['serp']['title'] ?? '' ) ) . '</div><div class="d">' . esc_html( (string) ( $after['serp']['desc'] ?? '' ) ) . '</div></div>';
	}
	echo '<article><h1>' . esc_html( $title ) . '</h1>';
	if ( ! empty( $after['page']['html'] ) ) {
		// A rewrite: the page as the change leaves it, not as it is now.
		echo apply_filters( 'the_content', wp_kses_post( (string) $after['page']['html'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- kept to what a post may hold, through the site's own filters (the core the_content filter).
	} elseif ( $post ) {
		// The page as it is now, rendered the way WordPress renders it.
		echo apply_filters( 'the_content', $post->post_content ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the site's own content, through its own filters (the core the_content filter).
	} elseif ( ! empty( $after['page']['text'] ) ) {
		echo '<p>' . esc_html( (string) $after['page']['text'] ) . '</p>';
	}
	if ( ! empty( $after['added'] ) && is_array( $after['added'] ) ) {
		echo '<section class="new">';
		if ( ! empty( $after['added']['tag'] ) ) {
			echo '<div class="tag">' . esc_html( (string) $after['added']['tag'] ) . '</div>';
		}
		if ( ! empty( $after['added']['html'] ) ) {
			// The whole section she would get, through what WordPress allows in a post.
			echo wp_kses_post( (string) $after['added']['html'] );
		} else {
			echo '<h2>' . esc_html( (string) ( $after['added']['title'] ?? '' ) ) . '</h2>';
			foreach ( preg_split( '/\n{2,}/', (string) ( $after['added']['text'] ?? '' ) ) as $para ) {
				if ( '' !== trim( $para ) ) {
					echo '<p>' . esc_html( trim( $para ) ) . '</p>';
				}
			}
		}
		echo '</section>';
	}
	echo '</article></main></body></html>';
	exit;
}
add_action( 'admin_post_saiap_preview_change', 'saiap_preview_change' );

/**
 * She opened "Preview the whole page" from the chat: the conversation says so,
 * once per change (POST /api/site-agent/thread/preview-opened, mock 3.5). Only from the
 * chat's own link (it carries the Work tab's nonce), and only the first time:
 * the ids reported are kept, and the backend writes the line once too.
 *
 * @param string $action_id The waiting change's id.
 */
function saiap_agent_note_preview_opened( $action_id ) {
	$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
	if ( '' === $action_id || ! wp_verify_nonce( $nonce, 'saiap_work_feed' ) ) {
		return;
	}
	// After the trial the backend refuses the note (access_ended): nothing to say.
	if ( function_exists( 'saiap_dashboard_chat_read_only' ) && saiap_dashboard_chat_read_only() ) {
		return;
	}
	$reported = get_option( 'saiap_agent_previewed', array() );
	$reported = is_array( $reported ) ? $reported : array();
	if ( in_array( $action_id, $reported, true ) ) {
		return;
	}
	$result = saiap_agent_api( 'POST', 'thread/preview-opened', array(), array( 'action_id' => $action_id ) );
	// Kept only once the backend has it, so a failed report is tried again on the next open.
	if ( 200 === $result['status'] ) {
		$reported[] = $action_id;
		update_option( 'saiap_agent_previewed', array_slice( $reported, -100 ), false );
	}
}
