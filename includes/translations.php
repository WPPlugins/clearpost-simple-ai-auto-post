<?php
/**
 * A "Both" version and its first post, marked for Google as translations of each other (hreflang).
 *
 * The backend sends `translation` {lang, of_post_id, of_lang} with a version post (bothVersions.ts).
 *  - Polylang, through its public functions, only when it is safe: the first post already has the first language (or
 *    none yet and is not published), and the new language has no post in its group. The new post joins her group; no
 *    existing link is undone, and no live post's language (and so its address) changes. Polylang then prints hreflang.
 *  - Any other multilingual plugin (WPML, Weglot, TranslatePress), or Polylang when it isn't safe: nothing is linked
 *    and nothing printed, so Google never gets two conflicting signals.
 *  - No multilingual plugin: the pair is kept in post meta on both posts, and two `<link rel="alternate">` tags are
 *    printed in the head of those two posts only, while both are published and both are their own pages: nothing
 *    set on either post (WordPress's own canonical, or a custom canonical or a noindex in Yoast's or Rank Math's
 *    post fields) says a page is elsewhere or out of the index. Sitewide defaults are not read.
 *
 * A pair the plugin itself wrote (its head meta) can be corrected by a later request: the new pair is linked and the
 * partner left out is unlinked, so no post keeps a one-way link to a post that no longer points back. The same two
 * posts re-declared with drifted languages is a correction too: the pair is rewritten and announced as a relink,
 * with nothing to unpair. A link she made (a Polylang group, or pair meta written by hand) is never unlinked and
 * never modified.
 *
 * @package ClearPost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * True when a multilingual plugin other than this one owns languages on the site.
 *
 * @return bool
 */
function saiap_multilingual_plugin_active() {
	return function_exists( 'pll_set_post_language' ) || defined( 'POLYLANG_VERSION' ) || defined( 'ICL_SITEPRESS_VERSION' ) || defined( 'WEGLOT_VERSION' ) || defined( 'TRP_PLUGIN_VERSION' ) || class_exists( 'TRP_Translate_Press' );
}

/**
 * Link a new post to the post it translates. Returns how: 'polylang', 'head', 'relinked' when a pair the plugin
 * itself wrote earlier was corrected (its old partner unlinked, or the same two posts re-declared with drifted
 * languages), 'noop' when the exact same pair is already written, 'hers' when a link she made (a Polylang group,
 * pair meta written by hand, or another multilingual plugin) owns the pairing, or '' when nothing was linked.
 *
 * @param int   $post_id     The version just written.
 * @param mixed $translation The request's `translation` value.
 * @return string
 */
function saiap_link_translation( $post_id, $translation ) {
	if ( ! is_array( $translation ) ) {
		return '';
	}
	$lang    = isset( $translation['lang'] ) ? strtolower( (string) $translation['lang'] ) : '';
	$of_lang = isset( $translation['of_lang'] ) ? strtolower( (string) $translation['of_lang'] ) : '';
	$of_id   = isset( $translation['of_post_id'] ) ? absint( $translation['of_post_id'] ) : 0;
	$post_id = absint( $post_id );
	if ( ! $post_id || ! $of_id || $of_id === $post_id || ! preg_match( '/^[a-z]{2}$/', $lang ) || ! preg_match( '/^[a-z]{2}$/', $of_lang ) || $lang === $of_lang ) {
		return '';
	}
	$first = get_post( $of_id );
	if ( ! $first || 'post' !== $first->post_type ) {
		return '';
	}

	if ( function_exists( 'pll_set_post_language' ) ) {
		return saiap_link_translation_polylang( $post_id, $lang, $of_id, $of_lang, $first );
	}
	if ( saiap_multilingual_plugin_active() ) {
		// Another multilingual plugin owns the site's languages: the pairing is hers, not ours to make.
		return 'hers';
	}

	$pair = array(
		array( 'lang' => $of_lang, 'post_id' => $of_id ),
		array( 'lang' => $lang, 'post_id' => $post_id ),
	);

	// What each side of the would-be pair already carries: a pair ours (this plugin's head meta), a link hers (made
	// through Polylang, which lives in her Polylang group data, or written by hand: never unlinked, never modified),
	// or nothing yet. A pair ours that names another partner is relinked below, so a pair the plugin made earlier can
	// be corrected instead of freezing a dead pairing, and the partner left out is unlinked, so it never keeps
	// pointing at a post that no longer points back. A pair ours with the same two posts but drifted languages is
	// that correction with nothing to unpair: each side counts, and both together are announced as a relink.
	$hers      = false;
	$orphans   = array();
	$settled   = 0;
	$corrected = 0;
	$pair_ids   = array( $of_id, $post_id );
	sort( $pair_ids );
	foreach ( array( $of_id, $post_id ) as $side ) {
		$via  = (string) get_post_meta( $side, '_clearpost_hreflang_via', true );
		$raw  = get_post_meta( $side, '_clearpost_hreflang', true );
		$held = $raw ? json_decode( $raw, true ) : null;
		$ids  = ( is_array( $held ) && $held ) ? array_map( 'absint', wp_list_pluck( $held, 'post_id' ) ) : array();

		if ( 'polylang' === $via || ( $ids && 'head' !== $via ) ) {
			// An earlier link made through Polylang, or a pair she wrote by hand: hers, untouched.
			$hers = true;
			break;
		}
		if ( ! $ids ) {
			continue;
		}
		if ( $held === $pair ) {
			$settled++;
			continue;
		}
		$side_ids = $ids;
		sort( $side_ids );
		if ( $side_ids === $pair_ids ) {
			// The pairing is ours and its posts are these two; only the languages it names drifted.
			$corrected++;
			continue;
		}
		foreach ( $ids as $old ) {
			if ( $old && $old !== $of_id && $old !== $post_id ) {
				$orphans[] = $old;
			}
		}
	}
	if ( $hers ) {
		return 'hers';
	}
	if ( 2 === $settled ) {
		// The same pair declared again (a retried request, say): nothing is written and nothing is logged.
		return 'noop';
	}
	if ( $orphans ) {
		foreach ( array_unique( $orphans ) as $orphan ) {
			delete_post_meta( $orphan, '_clearpost_hreflang' );
			delete_post_meta( $orphan, '_clearpost_hreflang_via' );
			clean_post_cache( $orphan );
			// A page cache would keep the orphan's old head until it is purged.
			do_action( 'saiap_hreflang_purge', $orphan );
		}
	}

	foreach ( array( $post_id, $of_id ) as $id ) {
		update_post_meta( $id, '_clearpost_hreflang', wp_json_encode( $pair ) );
		update_post_meta( $id, '_clearpost_hreflang_via', 'head' );
		clean_post_cache( $id );
	}
	if ( $orphans ) {
		$old_ids = implode( ', ', array_map( 'absint', array_unique( $orphans ) ) );
		error_log( '[ClearPost] hreflang relink: posts ' . absint( $post_id ) . ' and ' . absint( $of_id ) . ' paired; post(s) ' . $old_ids . ' unpaired.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- records a change to the site's translation pairs in the host's PHP error log for diagnosis; nothing is printed.
		do_action( 'saiap_hreflang_relinked', $post_id, $of_id );
		return 'relinked';
	}
	if ( 2 === $corrected ) {
		// The same two posts with drifted languages: the pairing is corrected, and no post left any pair.
		error_log( '[ClearPost] hreflang relink: posts ' . absint( $post_id ) . ' and ' . absint( $of_id ) . ' paired; their languages corrected.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- records a change to the site's translation pairs in the host's PHP error log for diagnosis; nothing is printed.
		do_action( 'saiap_hreflang_relinked', $post_id, $of_id );
		return 'relinked';
	}
	// A page cache would keep the old head until it is purged.
	do_action( 'saiap_hreflang_linked', $post_id, $of_id );
	return 'head';
}

/**
 * The Polylang path, only when it changes nothing she set up.
 *
 * @param int     $post_id The new version.
 * @param string  $lang    Its language.
 * @param int     $of_id   The first post.
 * @param string  $of_lang The first post's language.
 * @param WP_Post $first   The first post.
 * @return string 'polylang' when linked, 'hers' when a link of hers owns the pairing (her group holds another post
 *                in the new language, or the first post's live language is not the one the request names), or ''
 *                when nothing was linked.
 */
function saiap_link_translation_polylang( $post_id, $lang, $of_id, $of_lang, $first ) {
	if ( ! function_exists( 'pll_save_post_translations' ) || ! function_exists( 'pll_languages_list' ) || ! function_exists( 'pll_get_post_language' ) || ! function_exists( 'pll_get_post_translations' ) ) {
		return '';
	}
	$known = (array) pll_languages_list( array( 'fields' => 'slug' ) );
	if ( ! in_array( $lang, $known, true ) || ! in_array( $of_lang, $known, true ) ) {
		return '';
	}
	$current = pll_get_post_language( $of_id, 'slug' );
	// A live post's language decides its address under Polylang: never changed. One with another language: not ours to pair.
	if ( $current && $current !== $of_lang ) {
		return 'hers';
	}
	if ( ! $current && 'publish' === $first->post_status ) {
		return '';
	}
	$group = (array) pll_get_post_translations( $of_id );
	if ( isset( $group[ $lang ] ) && absint( $group[ $lang ] ) !== $post_id ) {
		// Her group already holds a post in the new language: her link, ours never to undo (even one we made through
		// Polylang lives in her group data now).
		return 'hers';
	}
	if ( ! $current ) {
		pll_set_post_language( $of_id, $of_lang );
	}
	pll_set_post_language( $post_id, $lang );
	// Her group, with the new post added: every link she made stays.
	$group[ $of_lang ] = $of_id;
	$group[ $lang ]    = $post_id;
	pll_save_post_translations( array_map( 'absint', $group ) );
	update_post_meta( $post_id, '_clearpost_hreflang_via', 'polylang' );
	return 'polylang';
}

/**
 * True when a post of a pair is not a page to point at: a custom canonical or a noindex set on the post itself in
 * Yoast or Rank Math. Sitewide defaults are not read, and AIOSEO's fields are not.
 *
 * @param int $post_id A post of the pair.
 * @return bool
 */
function saiap_hreflang_post_sent_elsewhere( $post_id ) {
	$permalink = (string) get_permalink( $post_id );
	foreach ( array( '_yoast_wpseo_canonical', 'rank_math_canonical_url' ) as $key ) {
		$custom = (string) get_post_meta( $post_id, $key, true );
		if ( $custom && untrailingslashit( $custom ) !== untrailingslashit( $permalink ) ) {
			return true;
		}
	}
	if ( '1' === (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true ) ) {
		return true;
	}
	$robots = get_post_meta( $post_id, 'rank_math_robots', true );
	if ( is_array( $robots ) && in_array( 'noindex', $robots, true ) ) {
		return true;
	}
	return false;
}

/**
 * The two alternate links, in the head of either post of a pair, while both are published and both are their own
 * pages: no multilingual plugin is active, WordPress's own canonical for the page is its address, and neither post
 * carries a custom canonical or a noindex set on it in Yoast or Rank Math.
 */
function saiap_output_hreflang() {
	if ( ! is_singular( 'post' ) || saiap_multilingual_plugin_active() ) {
		return;
	}
	$id  = get_queried_object_id();
	$raw = $id ? get_post_meta( $id, '_clearpost_hreflang', true ) : '';
	if ( ! $raw || 'head' !== get_post_meta( $id, '_clearpost_hreflang_via', true ) ) {
		return;
	}
	// WordPress's own canonical for the page points elsewhere: not the page to point at.
	$canonical = (string) wp_get_canonical_url( $id );
	if ( $canonical && untrailingslashit( $canonical ) !== untrailingslashit( (string) get_permalink( $id ) ) ) {
		return;
	}
	$pair = json_decode( $raw, true );
	if ( ! is_array( $pair ) || 2 !== count( $pair ) ) {
		return;
	}
	$links = array();
	foreach ( $pair as $p ) {
		$pid  = isset( $p['post_id'] ) ? absint( $p['post_id'] ) : 0;
		$lang = isset( $p['lang'] ) ? (string) $p['lang'] : '';
		if ( ! $pid || ! preg_match( '/^[a-z]{2}$/', $lang ) || 'publish' !== get_post_status( $pid ) ) {
			return;
		}
		if ( saiap_hreflang_post_sent_elsewhere( $pid ) ) {
			return;
		}
		$links[ $lang ] = get_permalink( $pid );
	}
	foreach ( $links as $lang => $url ) {
		echo '<link rel="alternate" hreflang="' . esc_attr( $lang ) . '" href="' . esc_url( $url ) . '" />' . "\n";
	}
}
add_action( 'wp_head', 'saiap_output_hreflang', 2 );

/**
 * A post of a pair changed status (published, trashed): both pages' cached heads are stale.
 *
 * @param string  $new_status New status.
 * @param string  $old_status Old status.
 * @param WP_Post $post       The post.
 */
function saiap_hreflang_status_changed( $new_status, $old_status, $post ) {
	if ( $new_status === $old_status || ! $post || 'post' !== $post->post_type ) {
		return;
	}
	$raw = get_post_meta( $post->ID, '_clearpost_hreflang', true );
	$pair = $raw ? json_decode( $raw, true ) : null;
	if ( ! is_array( $pair ) ) {
		return;
	}
	foreach ( $pair as $p ) {
		$pid = isset( $p['post_id'] ) ? absint( $p['post_id'] ) : 0;
		if ( $pid ) {
			clean_post_cache( $pid );
			do_action( 'saiap_hreflang_purge', $pid );
		}
	}
}
add_action( 'transition_post_status', 'saiap_hreflang_status_changed', 10, 3 );
