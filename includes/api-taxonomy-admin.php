<?php
/**
 * Compatibility REST routes for taxonomy consolidation.
 *
 * GET  /clearpost/v1/taxonomy/audit
 * POST /clearpost/v1/taxonomy/merge
 *
 * Both are now thin wrappers. The implementation lives once, in
 * includes/mcp-abilities.php, as the clearpost/audit-taxonomy,
 * clearpost/merge-terms and clearpost/manage-term abilities. Nothing below
 * reads or writes a term itself; it translates arguments in and the result out.
 *
 * WHY THESE ROUTES ARE STILL HERE
 *
 * The abilities replaced them, and FEAT-MCPSurface.md says each bespoke route
 * is deleted as its ability lands. Deleting them in the same release that adds
 * the abilities inverts the order this repo works in: the backend ships first,
 * because a plugin release reaches a customer on WordPress's own auto-update
 * schedule, which we do not control. A customer whose plugin updated before the
 * backend deployed would lose taxonomy consolidation altogether. So the routes
 * stay for one release as an entry point onto the new implementation.
 *
 * WHEN TO DELETE THEM
 *
 * Not on a date, and not on a version string: 191 of 249 installs report no
 * version at all, so "everybody is past 2.0.85" is not a claim we can check.
 * Delete this file when a tools/list sweep across the fleet shows no install
 * served by this backend that lacks clearpost/audit-taxonomy and
 * clearpost/merge-terms. An install that answers tools/list with those two
 * abilities present is an install the backend can drive without these routes.
 * Until that sweep comes back clean, deleting them takes a customer's taxonomy
 * consolidation away with no warning.
 *
 * SHAPE
 *
 * The response shape here is the OLD route's shape, not the ability's, because
 * the existing backend caller (taxonomyConsolidationService.ts, AuditResponse
 * and MergeApplyResult) is what has to keep working unchanged. Extra keys the
 * abilities return are passed through where they are harmless.
 *
 * @package Simple_Ai_Auto_Post
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register the taxonomy admin REST routes.
 */
function saiap_register_taxonomy_admin_routes() {
	register_rest_route(
		'clearpost/v1',
		'/taxonomy/audit',
		array(
			'methods'             => 'GET',
			'callback'            => 'saiap_handle_taxonomy_audit',
			'permission_callback' => 'saiap_verify_taxonomy_admin_permission',
		)
	);

	register_rest_route(
		'clearpost/v1',
		'/taxonomy/merge',
		array(
			'methods'             => 'POST',
			'callback'            => 'saiap_handle_taxonomy_merge',
			'permission_callback' => 'saiap_verify_taxonomy_admin_permission',
			'args'                => array(
				'proposal' => array(
					'required' => true,
					'type'     => 'object',
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'saiap_register_taxonomy_admin_routes' );

/**
 * License-key permission check, mirroring the insert-post pattern.
 *
 * This is the licence-key path, the same trust level as an MCP Bearer request:
 * it is us, not a site user. The abilities called below carry their own
 * permission callbacks for the logged-in path; those are not reached from here.
 *
 * @param WP_REST_Request $request The REST request.
 * @return bool|WP_Error
 */
function saiap_verify_taxonomy_admin_permission( $request ) {
	$license_key_header = $request->get_header( 'X-License-Key' );

	if ( empty( $license_key_header ) ) {
		return new WP_Error( 'missing_license_key', 'X-License-Key header is required', array( 'status' => 401 ) );
	}

	$stored_license_key = get_option( 'saiap_license_key', '' );
	if ( empty( $stored_license_key ) ) {
		if ( saiap_try_recover_license_key( $license_key_header ) ) {
			return true;
		}
		return new WP_Error( 'no_license_configured', 'No license key configured on this site', array( 'status' => 403 ) );
	}

	if ( ! hash_equals( $stored_license_key, $license_key_header ) ) {
		return new WP_Error( 'invalid_license_key', 'Invalid license key', array( 'status' => 403 ) );
	}

	return true;
}

/**
 * GET /clearpost/v1/taxonomy/audit
 *
 * Wrapper over clearpost/audit-taxonomy. Response shape:
 * {
 *   taxonomies: {
 *     category: [ { term_id, name, slug, count, sample_post_titles: string[] }, ... ],
 *     post_tag: [ ... ]
 *   }
 * }
 *
 * The ability adds parent, path, truncated and skipped. Those are passed
 * through: the backend types them loosely and ignores what it does not read.
 *
 * @return WP_REST_Response|WP_Error
 */
function saiap_handle_taxonomy_audit() {
	$result = saiap_mcp_audit_taxonomy(
		array(
			'taxonomies'         => array( 'category', 'post_tag' ),
			'sample_post_titles' => 3,
			'limit'              => 500,
		)
	);

	if ( is_wp_error( $result ) ) {
		// The old route returned 200 with an empty taxonomies map when neither
		// taxonomy was registered; the ability refuses instead. That is the one
		// case where the two disagree, and it cannot happen on a site that has
		// categories or tags at all.
		$result->add_data( array( 'status' => 500 ), $result->get_error_code() );
		return $result;
	}

	return rest_ensure_response( $result );
}

/**
 * POST /clearpost/v1/taxonomy/merge
 *
 * Wrapper over clearpost/merge-terms (one cluster per call) and
 * clearpost/manage-term (orphan deletes).
 *
 * Body:
 * {
 *   proposal: {
 *     category: [ { canonical: { name, slug }, merge_from: [ { term_id, name } ] } ],
 *     post_tag: [ ... ],
 *     delete_orphans: [ { term_id, taxonomy } ]
 *   }
 * }
 *
 * Returns the old route's shape:
 * { merged: [ { taxonomy, canonical: { term_id, name, slug }, merged_term_ids,
 *   reassigned_posts } ], deleted_orphans: [ { term_id, taxonomy } ],
 *   reassigned_posts, errors: string[] }
 *
 * CONTRACT DIFFERENCE, and how it is expressed here.
 *
 * The old route took a batch and skipped whatever it could not resolve, still
 * answering 200. clearpost/merge-terms resolves every reference before it
 * writes anything, so an ambiguous or missing source refuses the WHOLE cluster
 * with the site untouched. A refusal like that has no field of its own in the
 * old shape, so it comes back as a line in errors[] naming the cluster and the
 * reason, and that cluster contributes nothing to merged[]. The call still
 * returns 200 and the other clusters still apply, which is what the old caller
 * expects. What it cannot see any more is a cluster that half-applied, because
 * that no longer happens.
 *
 * @param WP_REST_Request $request The REST request.
 * @return WP_REST_Response|WP_Error
 */
function saiap_handle_taxonomy_merge( $request ) {
	$proposal = $request->get_param( 'proposal' );

	if ( empty( $proposal ) || ! is_array( $proposal ) ) {
		return new WP_Error( 'invalid_proposal', 'Missing or invalid proposal', array( 'status' => 400 ) );
	}

	$result = array(
		'merged'           => array(),
		'deleted_orphans'  => array(),
		'reassigned_posts' => 0,
		'errors'           => array(),
	);

	foreach ( array( 'category', 'post_tag' ) as $tax_slug ) {
		if ( empty( $proposal[ $tax_slug ] ) || ! is_array( $proposal[ $tax_slug ] ) ) {
			continue;
		}
		if ( ! taxonomy_exists( $tax_slug ) ) {
			continue;
		}

		foreach ( $proposal[ $tax_slug ] as $cluster_index => $cluster ) {
			saiap_taxonomy_merge_one_cluster( $tax_slug, (string) $cluster_index, $cluster, $result );
		}
	}

	if ( ! empty( $proposal['delete_orphans'] ) && is_array( $proposal['delete_orphans'] ) ) {
		foreach ( $proposal['delete_orphans'] as $orphan ) {
			saiap_taxonomy_delete_one_orphan( $orphan, $result );
		}
	}

	return rest_ensure_response( $result );
}

/**
 * Translate one old-shape cluster into a clearpost/merge-terms call and fold
 * the answer back into the old-shape result.
 *
 * @param string $tax_slug      Taxonomy slug.
 * @param string $cluster_index Index of the cluster in the proposal, for error text.
 * @param mixed  $cluster       Cluster from the proposal.
 * @param array  $result        Old-shape result, modified in place.
 * @return void
 */
function saiap_taxonomy_merge_one_cluster( $tax_slug, $cluster_index, $cluster, &$result ) {
	$canonical  = ( is_array( $cluster ) && isset( $cluster['canonical'] ) ) ? $cluster['canonical'] : null;
	$merge_from = ( is_array( $cluster ) && isset( $cluster['merge_from'] ) ) ? $cluster['merge_from'] : array();

	if ( ! is_array( $canonical ) || empty( $canonical['name'] ) || empty( $canonical['slug'] ) ) {
		$result['errors'][] = sprintf( '%s cluster %s: missing canonical name/slug', $tax_slug, $cluster_index );
		return;
	}

	if ( ! is_array( $merge_from ) || 0 === count( $merge_from ) ) {
		$result['errors'][] = sprintf( '%s cluster "%s": no merge_from terms', $tax_slug, $canonical['name'] );
		return;
	}

	$canonical_slug = sanitize_title( (string) $canonical['slug'] );

	// Canonical selection order, preserved from the old route: slug first
	// (stable identifier), then name, then create. merge-terms resolves a bare
	// string by name only, so an existing term found by slug is handed over by
	// id instead.
	$existing = get_term_by( 'slug', $canonical_slug, $tax_slug );
	if ( ! $existing ) {
		$existing = get_term_by( 'name', (string) $canonical['name'], $tax_slug );
	}
	$canonical_ref     = $existing ? array( 'id' => (int) $existing->term_id ) : (string) $canonical['name'];
	$canonical_term_id = $existing ? (int) $existing->term_id : 0;

	// The old route silently skipped a source that was missing an id, or that
	// was the canonical term itself, or that repeated. merge-terms refuses the
	// whole call on the last two, so they are filtered out here to keep the old
	// route's behaviour rather than turn a harmless duplicate into a refusal.
	$sources = array();
	foreach ( (array) $merge_from as $source ) {
		$source_term_id = ( is_array( $source ) && isset( $source['term_id'] ) ) ? (int) $source['term_id'] : 0;
		if ( $source_term_id <= 0 ) {
			continue;
		}
		if ( $canonical_term_id > 0 && $source_term_id === $canonical_term_id ) {
			continue;
		}
		if ( in_array( $source_term_id, $sources, true ) ) {
			continue;
		}
		$sources[] = $source_term_id;
	}

	if ( empty( $sources ) ) {
		$result['merged'][] = array(
			'taxonomy'         => $tax_slug,
			'canonical'        => array(
				'term_id' => $canonical_term_id,
				'name'    => (string) $canonical['name'],
				'slug'    => $canonical_slug,
			),
			'merged_term_ids'  => array(),
			'reassigned_posts' => 0,
		);
		return;
	}

	$merge = saiap_mcp_merge_terms(
		array(
			'taxonomy'         => $tax_slug,
			'canonical'        => $canonical_ref,
			'canonical_slug'   => $canonical_slug,
			'create_canonical' => true,
			'merge_from'       => array_map(
				function ( $id ) {
					return array( 'id' => $id );
				},
				$sources
			),
		)
	);

	if ( is_wp_error( $merge ) ) {
		// A whole-cluster refusal. The old shape has no field for it, so it is
		// reported as an error line and the cluster is absent from merged[].
		$result['errors'][] = sprintf(
			'%s cluster "%s": %s (nothing in this cluster was changed)',
			$tax_slug,
			$canonical['name'],
			$merge->get_error_message()
		);
		return;
	}

	$merged_term_ids = array();
	foreach ( $merge['merged'] as $entry ) {
		if ( ! empty( $entry['deleted'] ) ) {
			$merged_term_ids[] = (int) $entry['term_id'];
		}
		if ( ! empty( $entry['error'] ) ) {
			$result['errors'][] = sprintf( 'source term %d: %s', (int) $entry['term_id'], (string) $entry['error'] );
		}
	}

	foreach ( $merge['failed_posts'] as $failed_post_id ) {
		$result['errors'][] = sprintf(
			'post %d -> canonical %d: the canonical term did not read back on the post',
			(int) $failed_post_id,
			(int) $merge['canonical']['term_id']
		);
	}

	$result['merged'][] = array(
		'taxonomy'         => $tax_slug,
		'canonical'        => array(
			'term_id' => (int) $merge['canonical']['term_id'],
			'name'    => (string) $merge['canonical']['name'],
			'slug'    => (string) $merge['canonical']['slug'],
		),
		'merged_term_ids'  => $merged_term_ids,
		'reassigned_posts' => (int) $merge['posts_moved_total'],
	);

	$result['reassigned_posts'] += (int) $merge['posts_moved_total'];
}

/**
 * Translate one old-shape orphan entry into a clearpost/manage-term delete.
 *
 * The old route deleted an orphan unconditionally. manage-term refuses to
 * delete a term that still holds posts or children unless force is passed, and
 * that refusal is not weakened here: an orphan is by definition empty, so a
 * refusal means the proposal was wrong about it. It comes back in errors[].
 *
 * @param mixed $orphan Orphan entry from the proposal.
 * @param array $result Old-shape result, modified in place.
 * @return void
 */
function saiap_taxonomy_delete_one_orphan( $orphan, &$result ) {
	$term_id  = ( is_array( $orphan ) && isset( $orphan['term_id'] ) ) ? (int) $orphan['term_id'] : 0;
	$tax_slug = ( is_array( $orphan ) && isset( $orphan['taxonomy'] ) ) ? sanitize_key( (string) $orphan['taxonomy'] ) : '';

	if ( $term_id <= 0 || '' === $tax_slug || ! taxonomy_exists( $tax_slug ) ) {
		return;
	}

	$deleted = saiap_mcp_manage_term(
		array(
			'action'   => 'delete',
			'taxonomy' => $tax_slug,
			'term'     => array( 'id' => $term_id ),
		)
	);

	if ( is_wp_error( $deleted ) ) {
		$result['errors'][] = sprintf( 'delete orphan %d: %s', $term_id, $deleted->get_error_message() );
		return;
	}

	$result['deleted_orphans'][] = array(
		'term_id'  => $term_id,
		'taxonomy' => $tax_slug,
	);
}
