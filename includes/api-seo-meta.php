<?php
/**
 * REST API for reading and updating SEO meta on existing posts.
 *
 * Powers three consumer surfaces from a single write path:
 *  - The plugin's MCP abilities (`clearpost_get_seo_meta`, `clearpost_update_seo_meta`)
 *  - The backend's SEO agent tools (call these endpoints with the site's license key)
 *  - Any external agent / VPS bot via direct HTTP
 *
 * Both endpoints delegate to `saiap_apply_seo_meta()` in api-insert-post.php so
 * the same dispatcher (Yoast / Rank Math / AIOSEO / none) backs every write.
 *
 * Auth: X-License-Key header (same as /insert-post) plus an `edit_post`
 * capability check against the resolved WP user.
 *
 * @package Simple_Ai_Auto_Post
 * @since 2.0.55
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register the GET + POST routes.
 */
function saiap_register_seo_meta_routes() {
	register_rest_route(
		'clearpost/v1',
		'/seo-meta',
		array(
			array(
				'methods'             => 'GET',
				'callback'            => 'saiap_handle_get_seo_meta',
				'permission_callback' => 'saiap_verify_seo_meta_permission',
				'args'                => array(
					'post_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
				),
			),
			array(
				'methods'             => 'POST',
				'callback'            => 'saiap_handle_update_seo_meta',
				'permission_callback' => 'saiap_verify_seo_meta_permission',
				'args'                => array(
					'post_id'             => array(
						'required' => true,
						'type'     => 'integer',
					),
					'meta_description'    => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					'seo_title'           => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'focus_keyword'       => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'excerpt'             => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					'primary_category_id' => array(
						'required' => false,
						'type'     => 'integer',
					),
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'saiap_register_seo_meta_routes' );

/**
 * License-key permission check. Same shape as /insert-post.
 *
 * Per-post capability is checked inside the handler since it needs the
 * resolved post_id, which isn't available here.
 *
 * @param WP_REST_Request $request The REST request.
 * @return bool|WP_Error
 */
function saiap_verify_seo_meta_permission( $request ) {
	$license_key_header = $request->get_header( 'X-License-Key' );

	if ( empty( $license_key_header ) ) {
		return new WP_Error(
			'missing_license_key',
			'X-License-Key header is required',
			array( 'status' => 401 )
		);
	}

	$stored_license_key = get_option( 'saiap_license_key', '' );
	if ( empty( $stored_license_key ) ) {
		if ( saiap_try_recover_license_key( $license_key_header ) ) {
			return true;
		}
		return new WP_Error(
			'no_license_configured',
			'No license key configured on this site',
			array( 'status' => 403 )
		);
	}

	if ( ! hash_equals( $stored_license_key, $license_key_header ) ) {
		return new WP_Error(
			'invalid_license_key',
			'Invalid license key',
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * GET /clearpost/v1/seo-meta?post_id=<id>
 *
 * Returns the current SEO state for the post: what's actually written to
 * the active SEO plugin's keys, plus our durable backup keys, plus the
 * assigned categories so the caller can pick a primary.
 *
 * @param WP_REST_Request $request The REST request.
 * @return WP_REST_Response|WP_Error
 */
function saiap_handle_get_seo_meta( $request ) {
	$post_id = (int) $request->get_param( 'post_id' );
	$post    = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error(
			'POST_NOT_FOUND',
			'Post not found',
			array( 'status' => 404 )
		);
	}

	return rest_ensure_response( saiap_read_seo_meta( $post_id ) );
}

/**
 * POST /clearpost/v1/seo-meta
 *
 * Partial update: only fields you pass are written. Returns the resulting
 * state so the caller can show a diff.
 *
 * @param WP_REST_Request $request The REST request.
 * @return WP_REST_Response|WP_Error
 */
function saiap_handle_update_seo_meta( $request ) {
	$post_id = (int) $request->get_param( 'post_id' );
	$post    = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error(
			'POST_NOT_FOUND',
			'Post not found',
			array( 'status' => 404 )
		);
	}

	// Treat the license-key holder as the post author for cap checks. This is
	// the same assumption /insert-post makes when it creates posts. The caller
	// must already control the site's license key, which is the same surface
	// as wp-admin access from a security standpoint.
	$author_id = (int) get_option( 'saiap_post_author', 1 );
	if ( ! user_can( $author_id, 'edit_post', $post_id ) ) {
		return new WP_Error(
			'cannot_edit_post',
			'Configured post author lacks edit_post capability for this post',
			array( 'status' => 403 )
		);
	}

	$meta_description    = $request->get_param( 'meta_description' );
	$seo_title           = $request->get_param( 'seo_title' );
	$focus_keyword       = $request->get_param( 'focus_keyword' );
	$excerpt             = $request->get_param( 'excerpt' );
	$primary_category_id = $request->get_param( 'primary_category_id' );

	$updated = array();

	if ( null !== $excerpt && '' !== $excerpt ) {
		// Z1: report the excerpt only when the update returned the post id.
		$excerpt_result = wp_update_post(
			array(
				'ID'           => $post_id,
				'post_excerpt' => $excerpt,
			),
			true
		);
		if ( ! is_wp_error( $excerpt_result ) && $excerpt_result > 0 ) {
			$updated[] = 'excerpt';
		}
	}

	// If primary_category_id is provided, verify it's actually assigned to the
	// post before writing. Silently dropping invalid term IDs is safer than
	// 500ing the request: the agent should see the GET diff and notice.
	$primary_for_dispatcher = null; // null = let dispatcher auto-pick
	if ( null !== $primary_category_id ) {
		$pcid = (int) $primary_category_id;
		if ( $pcid > 0 ) {
			$post_cat_ids = wp_get_post_categories( $post_id, array( 'fields' => 'ids' ) );
			if ( is_array( $post_cat_ids ) && in_array( $pcid, array_map( 'intval', $post_cat_ids ), true ) ) {
				$primary_for_dispatcher = $pcid;
			}
		} else {
			// Explicit 0 means "skip primary category entirely on this write."
			$primary_for_dispatcher = 0;
		}
	}

	// Declared up front so the later check is a plain null comparison. Assigning
	// it only inside the branch below and then probing with isset() left the
	// type ambiguous, and PHPStan rejected the is_array() guard at the bottom
	// of this function ("with mixed will always evaluate to false"), which broke
	// the Update WordPress Plugin Files workflow from 2026-08-11.
	$write_result = null;

	if ( ( null !== $meta_description && '' !== $meta_description ) ||
		( null !== $seo_title && '' !== $seo_title ) ||
		( null !== $focus_keyword && '' !== $focus_keyword ) ||
		null !== $primary_for_dispatcher ) {
		// Dispatcher expects strings, not nulls.
		$write_result = saiap_apply_seo_meta(
			$post_id,
			(string) ( $meta_description ?? '' ),
			(string) ( $focus_keyword ?? '' ),
			$primary_for_dispatcher,
			null !== $seo_title ? (string) $seo_title : false
		);

		// CP-154. If the SEO plugin rejected or silently dropped the write, say
		// so. Previously this returned the _clearpost_* backup keys read back,
		// which are always green, so an agent doing read, write, re-read saw
		// success while the rendered page was unchanged. Pages with no existing
		// SEO record are exactly the ones worth fixing, and exactly the ones
		// that failed.
		if ( is_array( $write_result ) && empty( $write_result['ok'] ) ) {
			return new WP_Error(
				'seo_plugin_write_failed',
				sprintf(
					/* translators: 1: SEO plugin slug, 2: failure detail */
					__( 'Values were stored but the active SEO plugin (%1$s) did not accept them, so the rendered page is unchanged: %2$s', 'clearpost-simple-ai-auto-post' ),
					(string) $write_result['seo_plugin'],
					(string) $write_result['seo_plugin_write']
				),
				array(
					'status'           => 500,
					'seo_plugin'       => $write_result['seo_plugin'],
					'seo_plugin_write' => $write_result['seo_plugin_write'],
					'post_id'          => $post_id,
				)
			);
		}

		// CP-154, the REST twin of the same defect: report what the dispatcher
		// actually wrote, not what was asked for. This block used to add a
		// field name because the INPUT carried one, so a write that never
		// landed came back as updated and the caller had no way to tell.
		//
		// The dispatcher's return is a read-back and not the return of
		// update_post_meta(), which cannot answer the question: it is false
		// both when the write fails and when the stored value is already
		// identical to the one being written.
		foreach ( array( 'meta_description', 'seo_title', 'focus_keyword' ) as $field ) {
			if ( ! empty( $write_result[ $field ] ) ) {
				$updated[] = $field;
			}
		}
		// Z1: the primary category only when the caller chose one and it read back.
		if ( null !== $primary_for_dispatcher && $primary_for_dispatcher > 0 && ! empty( $write_result['primary_category'] ) ) {
			$updated[] = 'primary_category';
		}
	}

	$response                   = saiap_read_seo_meta( $post_id );
	$response['updated_fields'] = $updated;
	// Report which SEO plugin actually took the write, so a caller can tell a
	// real update from a backup-key-only one without re-reading the page.
	if ( null !== $write_result ) {
		$response['seo_plugin']       = $write_result['seo_plugin'];
		$response['seo_plugin_write'] = $write_result['seo_plugin_write'];
	}
	return rest_ensure_response( $response );
}

/**
 * Read a single postmeta value via direct DB query, bypassing the
 * get_post_metadata filter chain entirely.
 *
 * Why not get_post_meta(): Yoast and Rank Math both hook get_post_metadata
 * to serve values from their own indexable / cache layer. Right after a
 * fresh update_post_meta() write, before their indexable rebuilds, that
 * filter can return empty even though the underlying postmeta IS correct
 * (confirmed via WP REST direct read and the SEO plugin's own meta box).
 *
 * That was an "agent UX bug" during the 2026-06-25 Yoast smoke: read →
 * propose → write → re-read returned empty, so an agent following the
 * tool's documented "read, propose, then write" loop would have assumed
 * the write failed and re-issued it.
 *
 * Direct $wpdb avoids the filter, works on any WP version, and the result
 * is exactly what's in postmeta. The plugin-check noise (DirectDatabaseQuery
 * / NoCaching) is the standard pattern for filter-bypassing reads.
 *
 * @param int    $post_id Post ID.
 * @param string $key     Meta key.
 * @return string
 */
function saiap_read_postmeta_raw( $post_id, $key ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	$value = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1",
			(int) $post_id,
			(string) $key
		)
	);
	return null === $value ? '' : (string) $value;
}

/**
 * Shared read function. Used by GET and by POST's after-write diff response.
 *
 * @param int $post_id Post ID.
 * @return array
 */
function saiap_read_seo_meta( $post_id ) {
	$post       = get_post( $post_id );
	$seo_plugin = saiap_detect_active_seo_plugin();

	$meta_description = '';
	$focus_keyword    = '';
	$seo_title        = '';

	switch ( $seo_plugin ) {
		case 'yoast':
			$meta_description = saiap_read_postmeta_raw( $post_id, '_yoast_wpseo_metadesc' );
			$focus_keyword    = saiap_read_postmeta_raw( $post_id, '_yoast_wpseo_focuskw' );
			$seo_title        = saiap_read_postmeta_raw( $post_id, '_yoast_wpseo_title' );
			break;
		case 'rankmath':
			$meta_description = saiap_read_postmeta_raw( $post_id, 'rank_math_description' );
			$focus_keyword    = saiap_read_postmeta_raw( $post_id, 'rank_math_focus_keyword' );
			$seo_title        = saiap_read_postmeta_raw( $post_id, 'rank_math_title' );
			break;
		case 'aioseo':
			if ( class_exists( '\\AIOSEO\\Plugin\\Common\\Models\\Post' ) ) {
				try {
					$aioseo_post = \AIOSEO\Plugin\Common\Models\Post::getPost( $post_id );
					if ( $aioseo_post ) {
						$meta_description = isset( $aioseo_post->description ) ? (string) $aioseo_post->description : '';
						$seo_title        = isset( $aioseo_post->title ) ? (string) $aioseo_post->title : '';
						if ( ! empty( $aioseo_post->keyphrases ) ) {
							$kp = is_string( $aioseo_post->keyphrases )
								? json_decode( $aioseo_post->keyphrases )
								: $aioseo_post->keyphrases;
							if ( $kp && isset( $kp->focus ) && isset( $kp->focus->keyphrase ) ) {
								$focus_keyword = (string) $kp->focus->keyphrase;
							}
						}
					}
				} catch ( \Throwable $e ) {
					// Fall through to backup keys below.
					error_log( '[ClearPost] AIOSEO read failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- records a failure in the host's PHP error log for diagnosis; nothing is printed.
				}
			}
			break;
	}

	if ( empty( $seo_title ) ) {
		$seo_title = get_post_meta( $post_id, '_clearpost_seo_title', true );
	}
	// The same backup key the write keeps (saiap_apply_seo_meta): without it a site with no SEO plugin read every
	// description back as empty, and the agent's description change as not landed (#104 round 29).
	if ( empty( $meta_description ) ) {
		$meta_description = get_post_meta( $post_id, '_clearpost_meta_description', true );
	}

	// Find current primary category.
	$primary_category_id   = saiap_pick_primary_category_id( $post_id );
	$primary_category_name = '';
	if ( $primary_category_id > 0 ) {
		$term = get_term( $primary_category_id, 'category' );
		if ( $term && ! is_wp_error( $term ) ) {
			$primary_category_name = (string) $term->name;
		}
	}

	$category_terms = get_the_terms( $post_id, 'category' );
	$categories     = array();
	if ( is_array( $category_terms ) ) {
		foreach ( $category_terms as $term ) {
			$categories[] = array(
				'id'   => (int) $term->term_id,
				'name' => (string) $term->name,
			);
		}
	}

	return array(
		'post_id'                     => (int) $post_id,
		'post_title'                  => (string) $post->post_title,
		'post_excerpt'                => (string) $post->post_excerpt,
		'seo_plugin'                  => $seo_plugin,
		// With no SEO plugin a stored word shows only if the agent wrote it: what Google sees is not always what's stored.
		'shown'                       => 'none' === $seo_plugin && saiap_agent_prints_seo()
			? array(
				'seo_title'        => (bool) get_post_meta( $post_id, '_clearpost_seo_render_title', true ),
				'meta_description' => (bool) get_post_meta( $post_id, '_clearpost_seo_render_description', true ),
			)
			: null,
		'meta_description'            => $meta_description,
		'focus_keyword'               => $focus_keyword,
		'seo_title'                   => $seo_title,
		'primary_category_id'         => (int) $primary_category_id,
		'primary_category_name'       => $primary_category_name,
		'categories'                  => $categories,
		'_clearpost_meta_description' => (string) get_post_meta( $post_id, '_clearpost_meta_description', true ),
		'_clearpost_seo_title'        => (string) get_post_meta( $post_id, '_clearpost_seo_title', true ),
		'_clearpost_focus_keyword'    => (string) get_post_meta( $post_id, '_clearpost_focus_keyword', true ),
	);
}

/**
 * The title and description the agent set, on a site with no SEO plugin to show them. Yoast and the others render their
 * own keys; with none of them, WordPress would keep its default title and no description, and the fix would land on
 * nothing a visitor or Google can see. Field by field, only what the agent wrote (clearpost/update-seo-meta), so a word
 * stored at generation never goes live because of this, and an update to this plugin changes no page.
 *
 * @return bool True when this plugin prints these words on this site at all.
 */
function saiap_agent_prints_seo() {
	if ( 'none' !== saiap_detect_active_seo_plugin() ) {
		return false;
	}
	// SEO plugins and frameworks the detector doesn't name also print these: never a second copy.
	foreach ( array( 'SEOPRESS_VERSION', 'THE_SEO_FRAMEWORK_VERSION', 'SLIM_SEO_VER', 'SQ_VERSION', 'SMARTCRAWL_VERSION', 'SURERANK_VERSION', 'PARENT_THEME_NAME' ) as $other ) {
		if ( defined( $other ) ) {
			return false;
		}
	}
	if ( class_exists( 'Jetpack' ) && method_exists( 'Jetpack', 'is_module_active' ) && Jetpack::is_module_active( 'seo-tools' ) ) {
		return false;
	}
	/**
	 * Lets a site keep its own title and description output.
	 *
	 * @param bool $prints Whether ClearPost prints the words the agent set.
	 */
	return (bool) apply_filters( 'saiap_agent_prints_seo', true );
}

/**
 * The stored word for one field, when it shows on this request's page.
 *
 * @param string $flag Render flag key.
 * @param string $key  Stored word's key.
 * @return string The word, or ''.
 */
function saiap_agent_seo_word( $flag, $key ) {
	if ( ! is_singular() || ! saiap_agent_prints_seo() ) {
		return '';
	}
	$id = (int) get_queried_object_id();
	return $id && get_post_meta( $id, $flag, true ) ? (string) get_post_meta( $id, $key, true ) : '';
}

add_filter(
	'pre_get_document_title',
	function ( $title ) {
		$ours = saiap_agent_seo_word( '_clearpost_seo_render_title', '_clearpost_seo_title' );
		return '' !== $ours ? esc_html( $ours ) : $title;
	},
	20
);

add_action(
	'wp_head',
	function () {
		$ours = saiap_agent_seo_word( '_clearpost_seo_render_description', '_clearpost_meta_description' );
		if ( '' !== $ours ) {
			echo '<meta name="description" content="' . esc_attr( $ours ) . '" />' . "\n";
		}
	},
	1
);

/**
 * Tell page caches this page changed: a change to its meta fires no save.
 *
 * @param int $post_id Post id.
 */
function saiap_purge_post_cache( $post_id ) {
	clean_post_cache( $post_id );
	do_action( 'litespeed_purge_post', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own purge action, fired so the page shows the change.
	do_action( 'wpsc_delete_post_cache', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Super Cache's own purge action, fired so the page shows the change.
	if ( function_exists( 'rocket_clean_post' ) ) {
		rocket_clean_post( $post_id );
	}
	if ( function_exists( 'w3tc_flush_post' ) ) {
		w3tc_flush_post( $post_id );
	}
}

/**
 * Is this page laid out by a page builder that keeps its layout outside the body? Its body isn't what visitors see.
 *
 * @param int $post_id Post id.
 * @return bool
 */
function saiap_page_built_elsewhere( $post_id ) {
	if ( 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) || 'on' === get_post_meta( $post_id, '_et_pb_use_builder', true ) ) {
		return true;
	}
	foreach ( array( '_fl_builder_enabled', '_bricks_page_content_2', 'ct_builder_shortcodes', '_ct_builder_shortcodes', '_wpb_vc_js_status', 'brizy' ) as $key ) {
		if ( get_post_meta( $post_id, $key, true ) ) {
			return true;
		}
	}
	return false;
}
