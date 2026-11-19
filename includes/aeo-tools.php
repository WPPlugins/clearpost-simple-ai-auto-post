<?php
/**
 * AEO Tools: custom head code.
 *
 * Stores head markup (JSON-LD schema, meta tags, link tags) in a WP option and outputs it in
 * wp_head. The clearpost/set-head-code ability that writes it is registered but not offered on the MCP address or to
 * collected changes (mcp-server.php). What is stored, including code saved by 2.x, prints only through
 * saiap_head_code_filter(): a short list of <meta>, <link> and <script type="application/ld+json">.
 *
 * @package Simple_Ai_Auto_Post
 * @since 1.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure. Keep only the head markup a remote caller may set, rebuilt from its parts: <meta> and <link> as
 * saiap_head_code_tag() allows them, and JSON-LD whose body is decoded and encoded again. Anything else is left out
 * and listed, including a script of any other type, an event handler, a meta refresh or robots tag, a stylesheet and
 * a canonical.
 *
 * @param string $code Head markup as given.
 * @return array{clean:string,refused:string[]} The markup to store and print, and each piece left out.
 */
function saiap_head_code_filter( $code ) {
	$clean   = array();
	$refused = array();
	$code    = (string) $code;
	$at      = 0;
	preg_match_all( '#<script\b([^>]*)>(.*?)</script\s*>|<(meta|link)\b([^>]*?)/?>#is', $code, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	foreach ( $tags as $tag ) {
		$between = trim( substr( $code, $at, $tag[0][1] - $at ) );
		if ( '' !== $between ) {
			$refused[] = $between;
		}
		$at = $tag[0][1] + strlen( $tag[0][0] );

		if ( empty( $tag[3][0] ) ) {
			// A script: JSON-LD only, printed as JSON this function encoded, so nothing in it can close the tag.
			$type = '';
			foreach ( wp_kses_hair( $tag[1][0], array() ) as $attr ) {
				if ( 'type' === strtolower( $attr['name'] ) ) {
					$type = strtolower( trim( html_entity_decode( $attr['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
				}
			}
			// Decoded to objects, so {} and {"0":"a"} come back as written, not as [] and ["a"].
			$data = 'application/ld+json' === $type ? json_decode( trim( $tag[2][0] ) ) : null;
			if ( ! is_array( $data ) && ! is_object( $data ) ) {
				$refused[] = $tag[0][0];
				continue;
			}
			$clean[] = '<script type="application/ld+json">' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ) . '</script>';
			continue;
		}

		// Each href as written: wp_kses_hair() strips a scheme it does not allow, so "javascript:http://x" would come
		// back as "http://x". A link is judged on what it said, not on what is left.
		if ( preg_match_all( '/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag[4][0], $hrefs, PREG_SET_ORDER ) ) {
			foreach ( $hrefs as $href ) {
				if ( ! preg_match( '#^(?:https?://|/)#i', trim( html_entity_decode( end( $href ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) ) {
					$refused[] = $tag[0][0];
					continue 2;
				}
			}
		}
		$attrs = array();
		foreach ( wp_kses_hair( $tag[4][0], wp_allowed_protocols() ) as $attr ) {
			$attrs[ $attr['name'] ] = $attr['value'];
		}
		$rebuilt = saiap_head_code_tag( strtolower( $tag[3][0] ), $attrs );
		if ( null === $rebuilt ) {
			$refused[] = $tag[0][0];
			continue;
		}
		$clean[] = $rebuilt;
	}
	$rest = trim( substr( $code, $at ) );
	if ( '' !== $rest ) {
		$refused[] = $rest;
	}
	return array(
		'clean'   => implode( "\n", $clean ),
		'refused' => $refused,
	);
}

/**
 * Pure. One <meta> or <link> rebuilt from its attributes, or null when it is not allowed.
 *
 * Each value is decoded once, checked, and printed exactly as checked: escaped with double encoding on, so no entity
 * survives to be decoded again ("ro&amp;#98;ots" is checked as "ro&#98;ots", refused, and could never print as
 * robots). Before WordPress 7.0, wp_kses_hair() returns values still entity-encoded; the single decode covers both.
 *
 * A <meta> is content plus a verification name (google-site-verification and the like, msvalidate.01,
 * p:domain_verify), a twitter: name, description, google-adsense-account or theme-color, or an og:, fb:, article: or
 * product: property. Never http-equiv or charset. No name on that list is read as robots by any crawler.
 *
 * A <link> takes only rel values that change nothing on the page (not a stylesheet, canonical, manifest or module).
 * Its href is what esc_url() will print, and only if esc_url() changed nothing but the escaping (it strips tabs,
 * quotes and "<", which could turn "/&#9;/evil.com/" into "//evil.com/"). That printed value must be http(s),
 * protocol-relative or a path, and an alternate must stay on this site's own host.
 *
 * @param string $name  'meta' or 'link'.
 * @param array  $attrs Attribute name => value, as wp_kses_hair() gives them (encoded or not).
 * @return string|null
 */
function saiap_head_code_tag( $name, $attrs ) {
	$values = array();
	foreach ( (array) $attrs as $attr_name => $value ) {
		$values[ strtolower( (string) $attr_name ) ] = html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
	if ( 'meta' === $name ) {
		$key = array_values( array_diff( array_keys( $values ), array( 'content' ) ) );
		$ok  = 2 === count( $values ) && isset( $values['content'] ) && 1 === count( $key ) && (
			( 'name' === $key[0] && preg_match( '/^(?:[a-z0-9._-]+-verification|msvalidate\.01|p:domain_verify|twitter:[a-z0-9:_-]+|description|google-adsense-account|theme-color)$/i', $values['name'] ) )
			|| ( 'property' === $key[0] && preg_match( '/^(?:og|fb|article|product):[a-z0-9:_-]+$/i', $values['property'] ) )
		);
		$href = '';
	} elseif ( 'link' === $name ) {
		$rels = isset( $values['rel'] ) ? preg_split( '/\s+/', strtolower( trim( $values['rel'] ) ), -1, PREG_SPLIT_NO_EMPTY ) : array();
		$href = isset( $values['href'] ) ? esc_url( $values['href'] ) : '';
		$seen = html_entity_decode( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$ok   = ! empty( $rels ) && '' !== $href && $seen === $values['href'] && preg_match( '#^(?:https?://|/)#i', $seen )
			&& ! array_diff( $rels, array( 'alternate', 'author', 'me', 'icon', 'shortcut', 'apple-touch-icon', 'apple-touch-icon-precomposed', 'preconnect', 'dns-prefetch' ) )
			&& ! array_diff( array_keys( $values ), array( 'rel', 'href', 'hreflang', 'type', 'sizes', 'media', 'title', 'crossorigin' ) );
		if ( $ok && in_array( 'alternate', $rels, true ) && ! preg_match( '#^/(?![/\\\\])#', $seen ) ) {
			$ok = strtolower( (string) wp_parse_url( $seen, PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		}
	} else {
		$ok = false;
	}
	if ( ! $ok ) {
		return null;
	}
	$parts = array();
	foreach ( $values as $attr_name => $value ) {
		$parts[] = $attr_name . '="' . ( 'href' === $attr_name ? $href : htmlspecialchars( $value, ENT_QUOTES, 'UTF-8', true ) ) . '"';
	}
	return '<' . $name . ' ' . implode( ' ', $parts ) . ' />';
}

/**
 * Output custom head code stored by the set-head-code ability.
 */
function saiap_output_custom_head_code() {
	$code = get_option( 'saiap_custom_head_code', '' );
	if ( empty( $code ) ) {
		return;
	}
	// Filtered again here, so a value stored before the write was filtered can print nothing but <meta>, <link> and
	// JSON-LD. Each is rebuilt by saiap_head_code_filter() from escaped attributes or wp_json_encode() output.
	$clean = saiap_head_code_filter( $code )['clean'];
	if ( '' !== $clean ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rebuilt by saiap_head_code_filter(): esc_url() hrefs, other values through htmlspecialchars() with double encoding, and JSON_HEX_TAG JSON.
		echo "\n" . $clean . "\n";
	}
}
add_action( 'wp_head', 'saiap_output_custom_head_code', 1 );

/**
 * MCP handler: clearpost/set-head-code
 *
 * Stores <meta>, <link> and JSON-LD to be output in wp_head. Supports append/replace modes. Anything else in the
 * code refuses the whole write, so a caller never believes markup was saved that will not print.
 */
function saiap_mcp_set_head_code( $input = array() ) {
	$code = isset( $input['code'] ) ? (string) $input['code'] : '';
	$mode = isset( $input['mode'] ) ? (string) $input['mode'] : 'replace';

	if ( 'clear' === $mode ) {
		update_option( 'saiap_custom_head_code', '' );
		return array(
			'message' => __( 'Custom head code cleared.', 'clearpost-simple-ai-auto-post' ),
			'code'    => '',
		);
	}

	if ( '' === $code ) {
		return new WP_Error( 'missing_code', __( 'code is required when mode is not "clear".', 'clearpost-simple-ai-auto-post' ) );
	}

	$filtered = saiap_head_code_filter( $code );
	if ( ! empty( $filtered['refused'] ) ) {
		return new WP_Error(
			'head_code_refused',
			sprintf(
				/* translators: %s: the first piece of markup that was refused */
				__( 'Nothing was saved. Head code may hold only <meta> tags with content and a verification name, a twitter: name, description, google-adsense-account or theme-color, or an og:, fb:, article: or product: property (never http-equiv or charset); <link> tags whose rel is alternate (this site\'s own addresses only), author, me, icon, shortcut, apple-touch-icon, preconnect or dns-prefetch, with an http, https or relative href; and <script type="application/ld+json"> blocks with valid JSON. Not allowed: %s', 'clearpost-simple-ai-auto-post' ),
				mb_substr( $filtered['refused'][0], 0, 200 )
			)
		);
	}
	$code = $filtered['clean'];

	if ( 'append' === $mode ) {
		$existing = saiap_head_code_filter( get_option( 'saiap_custom_head_code', '' ) )['clean'];
		$code     = '' === $existing ? $code : $existing . "\n" . $code;
	}

	update_option( 'saiap_custom_head_code', $code );

	return array(
		'message' => __( 'Custom head code saved. It will appear in the <head> of every page.', 'clearpost-simple-ai-auto-post' ),
		'code'    => $code,
	);
}

/**
 * MCP handler: clearpost/get-head-code
 *
 * Returns the custom head code as it prints, and what it holds that does not print (`refused`): code stored by an
 * older version may hold tags 3.0 no longer prints, and the caller should see them rather than lose them unseen.
 */
function saiap_mcp_get_head_code( $input = array() ) {
	$filtered = saiap_head_code_filter( get_option( 'saiap_custom_head_code', '' ) );
	return array(
		'code'    => $filtered['clean'],
		'refused' => $filtered['refused'],
	);
}
