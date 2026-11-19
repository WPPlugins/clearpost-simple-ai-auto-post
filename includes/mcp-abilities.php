<?php
/**
 * MCP Abilities: registers ClearPost capabilities via the WordPress Abilities API.
 *
 * Hooks into wp_abilities_api_init and exposes ClearPost-specific read/write
 * abilities to any MCP client connected via the official WordPress/mcp-adapter
 * plugin. Falls back gracefully (no-op) when the Abilities API is not installed.
 *
 * Abilities registered (14 total):
 *   - clearpost/list-posts            (read, supports post_type: post/page/any)
 *   - clearpost/get-post              (read)
 *   - clearpost/update-post           (write)
 *   - clearpost/bulk-find-replace     (write, dry-run by default)
 *   - clearpost/get-post-performance  (read, premium: GSC data per post)
 *   - clearpost/get-content-calendar  (read, premium: planned content calendar)
 *   - clearpost/get-keywords          (read, premium: keyword research/tracking)
 *   - clearpost/get-site-metrics      (read, premium: site-wide GSC metrics)
 *   - clearpost/get-strategy-context  (read, premium: site context & strategy)
 *   - clearpost/generate-post         (write, premium: AI generation, supports post_type)
 *   - clearpost/add-to-calendar       (write, premium: add a calendar item)
 *   - clearpost/set-keyword-tracking  (write, premium: track/untrack keywords)
 *   - clearpost/set-head-code         (write: <meta>, <link>, JSON-LD into wp_head)
 *   - clearpost/get-head-code         (read: current custom head code)
 *   - clearpost/get-menus            (read: nav menus, locations, items)
 *   - clearpost/update-menu          (write: add/remove/reorder menu items)
 *   - clearpost/get-site-identity    (read: title, tagline, writable theme mods)
 *   - clearpost/update-site-identity (write: title, tagline, whitelisted theme mods)
 *
 * @package Simple_Ai_Auto_Post
 * @since 2.0.49
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register the ClearPost ability category.
 *
 * The Abilities API requires categories to be registered (on their own hook)
 * before any ability can reference them.
 */
function saiap_register_mcp_ability_category() {
	if ( ! function_exists( 'wp_register_ability_category' ) ) {
		return;
	}

	wp_register_ability_category(
		'clearpost',
		array(
			'label'       => __( 'ClearPost', 'clearpost-simple-ai-auto-post' ),
			'description' => __( 'Abilities for managing and measuring ClearPost SEO content.', 'clearpost-simple-ai-auto-post' ),
		)
	);
}
add_action( 'wp_abilities_api_categories_init', 'saiap_register_mcp_ability_category' );

/**
 * Register all ClearPost MCP abilities when the Abilities API is initialized.
 */
function saiap_register_mcp_abilities() {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}

	// 1. clearpost/list-posts
	wp_register_ability(
		'clearpost/list-posts',
		array(
			'label'               => __( 'List posts', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Returns a paginated list of posts or pages on this site with their metadata.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'post_type' => array(
						'type'        => 'string',
						'enum'        => array( 'post', 'page', 'any' ),
						'default'     => 'post',
						'description' => 'Content type to list: post, page, or any',
					),
					'per_page' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 100,
						'default'     => 20,
						'description' => 'Number of posts to return',
					),
					'page'     => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'default'     => 1,
						'description' => 'Page number for pagination',
					),
					'status'   => array(
						'type'        => 'string',
						'enum'        => array( 'publish', 'draft', 'any' ),
						'default'     => 'publish',
						'description' => 'Post status to filter by',
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'Paginated list of posts with metadata',
			),
			'execute_callback'    => 'saiap_mcp_list_posts',
			'permission_callback' => 'saiap_mcp_can_read_posts',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 2. clearpost/get-post
	wp_register_ability(
		'clearpost/get-post',
		array(
			'label'               => __( 'Get a post by ID', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Returns the full content and ClearPost-specific metadata for a single post.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'post_id' => array(
						'type'        => 'integer',
						'description' => 'WordPress post ID',
					),
				),
				'required'             => array( 'post_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'Post object with content, metadata, and ClearPost flags',
			),
			'execute_callback'    => 'saiap_mcp_get_post',
			'permission_callback' => 'saiap_mcp_can_read_posts',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 3. clearpost/update-post
	$term_ref_schema = array(
		'oneOf' => array(
			array(
				'type'        => 'string',
				'description' => 'Term name. May include hierarchy as a path separated by " > " (e.g. "Direito Imobiliário > Compra e Venda > Compra Residencial") to disambiguate when multiple terms share a name.',
			),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'id' => array( 'type' => 'integer' ),
				),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'slug' => array( 'type' => 'string' ),
				),
				'required'             => array( 'slug' ),
				'additionalProperties' => false,
			),
		),
	);

	wp_register_ability(
		'clearpost/update-post',
		array(
			'label'               => __( 'Update a post', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Updates fields on an existing post: any subset of title, content, excerpt, status, categories, tags. Replace semantics: pass a value to swap, omit to leave alone, pass an empty array to clear categories/tags. Categories may be referenced by name, by hierarchical path ("Parent > Child"), by {id}, or by {slug}. Tags missing from the site are auto-created; categories must already exist. Status accepts publish/draft/pending/private/future.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'post_id'           => array(
						'type'        => 'integer',
						'description' => 'WordPress post ID to update',
					),
					'content'           => array(
						'type'        => 'string',
						'description' => 'New post content (HTML). Optional.',
					),
					'title'             => array(
						'type'        => 'string',
						'description' => 'New post title. Optional.',
					),
					'excerpt'           => array(
						'type'        => 'string',
						'description' => 'New post excerpt. Optional.',
					),
					'status'            => array(
						'type'        => 'string',
						'enum'        => array( 'publish', 'draft', 'pending', 'private', 'future' ),
						'description' => 'Set the post status. Optional. WordPress publish flow rules apply (e.g. future requires a future post_date).',
					),
					'publish_at'        => array(
						'type'        => 'string',
						'description' => 'With status publish or future: when WordPress should publish it, ISO 8601 with a zone. More than a minute ahead schedules the post (future); otherwise it is published now. Optional.',
					),
					'categories'        => array(
						'type'        => 'array',
						'items'       => $term_ref_schema,
						'description' => 'Replace the post category list. Pass [] to clear (WordPress will auto-assign the default category). Categories must already exist on the site (no auto-create).',
					),
					'tags'              => array(
						'type'        => 'array',
						'items'       => $term_ref_schema,
						'description' => 'Replace the post tag list. Pass [] to clear all tags. Tag names that do not exist are auto-created.',
					),
					'include_ancestors' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'When true, each resolved category also pulls in its parent chain so the post appears in ancestor archives too. Applies to categories only.',
					),
				),
				'required'             => array( 'post_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'Confirmation with the updated post ID and (when applied) the resolved category and tag term IDs and final status.',
			),
			'execute_callback'    => 'saiap_mcp_update_post',
			'permission_callback' => 'saiap_mcp_can_edit_posts',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 4. clearpost/bulk-find-replace
	wp_register_ability(
		'clearpost/bulk-find-replace',
		array(
			'label'               => __( 'Bulk find and replace across posts', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Finds a literal string across published posts and optionally replaces it. Defaults to dry_run mode (returns matches without changing anything). Set dry_run=false to actually update posts.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'find'      => array(
						'type'        => 'string',
						'description' => 'Literal string to find (not a regex)',
					),
					'replace'   => array(
						'type'        => 'string',
						'description' => 'Replacement string. Required if dry_run is false.',
						'default'     => '',
					),
					'dry_run'   => array(
						'type'        => 'boolean',
						'default'     => true,
						'description' => 'If true (default), report what would change without modifying any posts.',
					),
					'status'    => array(
						'type'        => 'string',
						'enum'        => array( 'publish', 'draft', 'any' ),
						'default'     => 'publish',
						'description' => 'Post status to scan',
					),
					'max_posts' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 500,
						'default'     => 200,
						'description' => 'Hard cap on number of posts to scan in one call',
					),
				),
				'required'             => array( 'find' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'Counts of matched and updated posts plus per-post detail',
			),
			'execute_callback'    => 'saiap_mcp_bulk_find_replace',
			'permission_callback' => 'saiap_mcp_can_edit_posts',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 4a. clearpost/get-seo-meta
	wp_register_ability(
		'clearpost/get-seo-meta',
		array(
			'label'               => __( 'Read SEO meta for a post', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Returns the meta description, focus keyword, excerpt, and primary category currently set on a post, plus which SEO plugin (Yoast / Rank Math / AIOSEO / none) is active. Use before suggesting changes so the user sees what is being replaced.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'post_id' => array(
						'type'        => 'integer',
						'description' => 'WordPress post ID',
					),
				),
				'required'             => array( 'post_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'Current SEO meta state for the post',
			),
			'execute_callback'    => 'saiap_mcp_get_seo_meta',
			'permission_callback' => 'saiap_mcp_can_read_posts',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 4b. clearpost/update-seo-meta
	wp_register_ability(
		'clearpost/update-seo-meta',
		array(
			'label'               => __( 'Update SEO meta on a post', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Sets one or more SEO fields (SEO title, meta description, focus keyword, excerpt, primary category) on an existing post. Only the fields you pass are changed. Writes to whichever SEO plugin is active on the site (Yoast, Rank Math, or AIOSEO). The user should confirm the change before you call this: read first, propose, then write.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'post_id'             => array(
						'type'        => 'integer',
						'description' => 'WordPress post ID',
					),
					'meta_description'    => array(
						'type'        => 'string',
						'description' => 'New meta description. Omit to leave unchanged.',
					),
					'seo_title'           => array(
						'type'        => 'string',
						'description' => 'New SEO title. Omit to leave unchanged.',
					),
					'focus_keyword'       => array(
						'type'        => 'string',
						'description' => 'New focus keyword. Omit to leave unchanged.',
					),
					'seo_render'          => array(
						'type'        => 'object',
						'description' => 'On a site with no SEO plugin: whether this plugin shows seo_title and meta_description on the page, as they were before a change being undone. Omit otherwise.',
					),
					'excerpt'             => array(
						'type'        => 'string',
						'description' => 'New excerpt. Omit to leave unchanged.',
					),
					'primary_category_id' => array(
						'type'        => 'integer',
						'description' => 'New primary category term_id. Must already be assigned to the post. Omit to leave unchanged.',
					),
				),
				'required'             => array( 'post_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'New SEO meta state for the post, plus which fields were updated.',
			),
			'execute_callback'    => 'saiap_mcp_update_seo_meta',
			'permission_callback' => 'saiap_mcp_can_edit_posts',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 5. clearpost/get-post-performance
	wp_register_ability(
		'clearpost/get-post-performance',
		array(
			'label'               => __( 'Get GSC performance for a post', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Returns Google Search Console performance for a specific post: clicks, impressions, CTR, average position, and top ranking queries over the last 28 days. Requires a connected ClearPost license with Google Search Console connected.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'post_id' => array(
						'type'        => 'integer',
						'description' => 'WordPress post ID',
					),
				),
				'required'             => array( 'post_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'GSC performance metrics for the post',
			),
			'execute_callback'    => 'saiap_mcp_get_post_performance',
			'permission_callback' => 'saiap_mcp_can_read_performance',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 6. clearpost/get-content-calendar
	wp_register_ability(
		'clearpost/get-content-calendar',
		array(
			'label'               => __( 'Get the content calendar', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Returns the AI content calendar for this site: planned posts with titles, target keywords, content briefs, scheduled dates, and statuses. Requires a connected ClearPost license.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'start_date' => array(
						'type'        => 'string',
						'description' => 'Filter items scheduled on or after this date (YYYY-MM-DD). Optional.',
					),
					'end_date'   => array(
						'type'        => 'string',
						'description' => 'Filter items scheduled on or before this date (YYYY-MM-DD). Optional.',
					),
					'status'     => array(
						'type'        => 'string',
						'description' => 'Filter by item status, e.g. planned, pending_review, published, skipped. Optional.',
					),
					'limit'      => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 100,
						'description' => 'Maximum number of items to return. Optional.',
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'Calendar items with titles, keywords, briefs, scheduled dates, and statuses',
			),
			'execute_callback'    => 'saiap_mcp_get_content_calendar',
			'permission_callback' => 'saiap_mcp_can_read_premium',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 7. clearpost/get-keywords
	wp_register_ability(
		'clearpost/get-keywords',
		array(
			'label'               => __( 'Get SEO keywords', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Returns the keywords ClearPost has researched for this site, including tracking status and scoring. Use tracked=true to see only rank-tracked keywords. Requires a connected ClearPost license.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'tracked' => array(
						'type'        => 'boolean',
						'description' => 'If true, return only rank-tracked keywords; if false, only untracked ones. Omit for all.',
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'Keyword list with tracking status and scores',
			),
			'execute_callback'    => 'saiap_mcp_get_keywords',
			'permission_callback' => 'saiap_mcp_can_read_premium',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 8. clearpost/get-site-metrics
	wp_register_ability(
		'clearpost/get-site-metrics',
		array(
			'label'               => __( 'Get site-wide search metrics', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Returns site-wide Google Search Console metrics: daily clicks and impressions over the requested period. Requires a connected ClearPost license with Google Search Console connected.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'days' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 90,
						'default'     => 28,
						'description' => 'Number of days of history to return (1-90)',
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'Daily GSC clicks/impressions, or connected=false if GSC is not connected',
			),
			'execute_callback'    => 'saiap_mcp_get_site_metrics',
			'permission_callback' => 'saiap_mcp_can_read_premium',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 9. clearpost/get-strategy-context
	wp_register_ability(
		'clearpost/get-strategy-context',
		array(
			'label'               => __( 'Get the site strategy context', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Returns the AI-generated site context ClearPost uses to ground content generation: business summary, audience, services, and taxonomy rules, plus any custom context the site owner added. Requires a connected ClearPost license.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'Site context document and custom context, or context=null if none generated yet',
			),
			'execute_callback'    => 'saiap_mcp_get_strategy_context',
			'permission_callback' => 'saiap_mcp_can_read_premium',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 10. clearpost/generate-post
	wp_register_ability(
		'clearpost/generate-post',
		array(
			'label'               => __( 'Generate a new post or page with AI', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Generates a complete new post or page using the ClearPost AI pipeline (content, taxonomy, images) and creates it on this site. Respects the site\'s "review before publish" setting: the post is created as a draft when review-first is enabled, otherwise published. Pass status="draft" to force a draft regardless of that setting. Consumes AI generation credits and can take 1-3 minutes. Requires a connected ClearPost license.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'prompt'        => array(
						'type'        => 'string',
						'description' => 'What the post should be about. Topic, target keyword, and any angle or instructions.',
					),
					'title'         => array(
						'type'        => 'string',
						'description' => 'Exact post title to use. Optional; the AI generates one if omitted.',
					),
					'content_brief' => array(
						'type'        => 'string',
						'description' => 'Structured content brief (outline, must-cover points). Optional.',
					),
					'post_type'     => array(
						'type'        => 'string',
						'enum'        => array( 'post', 'page' ),
						'default'     => 'post',
						'description' => 'Create a post or a page. Defaults to post.',
					),
					'status'        => array(
						'type'        => 'string',
						'enum'        => array( 'draft', 'publish' ),
						'description' => 'Requested post status. Omit to use the site\'s "review before publish" setting. Requesting "draft" always yields a draft. Requesting "publish" is downgraded to draft when the site has review-first enabled -- this tool never publishes against the site owner\'s setting.',
					),
				),
				'required'             => array( 'prompt' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'Created post ID, title, status, permalink, and edit URL',
			),
			'execute_callback'    => 'saiap_mcp_generate_post',
			'permission_callback' => 'saiap_mcp_can_manage_premium',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 11. clearpost/add-to-calendar
	wp_register_ability(
		'clearpost/add-to-calendar',
		array(
			'label'               => __( 'Add an item to the content calendar', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Adds a planned post to the ClearPost content calendar for a future date. The item is generated automatically by the site\'s daily schedule when its date arrives. Requires a connected ClearPost license.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'title'         => array(
						'type'        => 'string',
						'description' => 'Working title for the planned post',
					),
					'scheduled_for' => array(
						'type'        => 'string',
						'description' => 'Date to schedule the post for (YYYY-MM-DD)',
					),
					'prompt'        => array(
						'type'        => 'string',
						'description' => 'Generation prompt for the post. Optional; a sensible default is built from the title.',
					),
					'content_brief' => array(
						'type'        => 'string',
						'description' => 'Structured content brief (outline, must-cover points). Optional.',
					),
				),
				'required'             => array( 'title', 'scheduled_for' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'The created calendar item',
			),
			'execute_callback'    => 'saiap_mcp_add_to_calendar',
			'permission_callback' => 'saiap_mcp_can_manage_premium',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 12. clearpost/set-keyword-tracking
	wp_register_ability(
		'clearpost/set-keyword-tracking',
		array(
			'label'               => __( 'Track or untrack a keyword', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Adds a keyword to rank tracking or toggles tracking for an existing keyword. Pass keyword (text) to add a brand-new keyword, or keyword_id (from clearpost-get-keywords) with enabled true/false to toggle an existing one. Requires a connected ClearPost license.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'keyword'    => array(
						'type'        => 'string',
						'description' => 'New keyword text to add and start tracking. Use this OR keyword_id, not both.',
					),
					'keyword_id' => array(
						'type'        => 'string',
						'description' => 'ID of an existing keyword (from clearpost-get-keywords). Use this OR keyword, not both.',
					),
					'enabled'    => array(
						'type'        => 'boolean',
						'default'     => true,
						'description' => 'Whether tracking should be enabled. Only applies with keyword_id.',
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'The updated keyword tracking state',
			),
			'execute_callback'    => 'saiap_mcp_set_keyword_tracking',
			'permission_callback' => 'saiap_mcp_can_manage_premium',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);
	// 13. clearpost/set-head-code
	wp_register_ability(
		'clearpost/set-head-code',
		array(
			'label'               => __( 'Set custom head code', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Adds markup to the <head> of every page on this site. Not offered on the MCP address or to collected changes; it runs only from PHP on the site itself. Only these are accepted: <meta> tags with content and a verification name, a twitter: name, description, google-adsense-account or theme-color, or an og:, fb:, article: or product: property (never http-equiv or charset); <link> tags whose rel is alternate (this site\'s own addresses only), author, me, icon, shortcut, apple-touch-icon, preconnect or dns-prefetch, with an http, https or relative href; and <script type="application/ld+json"> blocks holding valid JSON. Anything else refuses the whole write. Supports replace (overwrite), append (add to existing), and clear modes.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'code' => array(
						'type'        => 'string',
						'description' => '<meta>, <link> and <script type="application/ld+json"> markup to add to <head>. Required unless mode is "clear".',
					),
					'mode' => array(
						'type'        => 'string',
						'enum'        => array( 'replace', 'append', 'clear' ),
						'default'     => 'replace',
						'description' => 'replace: overwrite all custom head code. append: add to existing code. clear: remove all custom head code.',
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'Confirmation message and the current full head code after the operation',
			),
			'execute_callback'    => 'saiap_mcp_set_head_code',
			// CP-161. Was saiap_mcp_can_edit_posts, which is `edit_posts`. This
			// ability writes markup into <head> on EVERY page (since 3.0 only a
			// short list of <meta>, <link> and JSON-LD, aeo-tools.php). `edit_posts` does not imply
			// `unfiltered_html` in WordPress, and never does on multisite, so an
			// Author or Editor could inject script site-wide and take an
			// administrator's session. Site-wide script injection is an
			// administrator action, so it takes the same gate as the other 11
			// admin abilities.
			'permission_callback' => 'saiap_mcp_can_manage_premium',
			// No 'mcp' => public meta: the adapter's default server would list and run it for any administrator. It is
			// off every MCP server (MCPAbilityExposureTest), and runs only from PHP on the site itself.
		)
	);

	// 14. clearpost/get-head-code
	wp_register_ability(
		'clearpost/get-head-code',
		array(
			'label'               => __( 'Get custom head code', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Returns the custom markup ClearPost adds to <head>, as it prints (code), and anything stored that no longer prints because it is not allowed (refused). Use to inspect what structured data, meta tags and link tags are installed before modifying.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'Current custom head code, and any stored pieces that no longer print (refused)',
			),
			'execute_callback'    => 'saiap_mcp_get_head_code',
			'permission_callback' => 'saiap_mcp_can_read_posts',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 15. clearpost/get-menus
	wp_register_ability(
		'clearpost/get-menus',
		array(
			'label'               => __( 'List navigation menus', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Returns every navigation menu on this site with its theme locations and items. Call this before update-menu to get menu and item ids.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'Menus with locations and items, plus the theme registered menu locations',
			),
			'execute_callback'    => 'saiap_mcp_get_menus',
			'permission_callback' => 'saiap_mcp_can_read_premium',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 16. clearpost/update-menu
	wp_register_ability(
		'clearpost/update-menu',
		array(
			'label'               => __( 'Update a navigation menu', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Adds, removes or reorders items in a navigation menu. Returns the resulting menu so the change can be verified. Use clearpost/get-menus first to find menu and item ids.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'menu_id'    => array(
						'type'        => 'integer',
						'description' => 'Menu to change. Either this or menu_name is required.',
					),
					'menu_name'  => array(
						'type'        => 'string',
						'description' => 'Menu name, used when menu_id is not supplied.',
					),
					'action'     => array(
						'type'        => 'string',
						'enum'        => array( 'add', 'remove', 'reorder' ),
						'description' => 'add: append an item. remove: delete an item. reorder: set the order of existing items.',
					),
					'title'      => array(
						'type'        => 'string',
						'description' => 'Link text. Required for action=add.',
					),
					'url'        => array(
						'type'        => 'string',
						'description' => 'Destination URL for a custom link. Use this or object_id for action=add.',
					),
					'object_id'  => array(
						'type'        => 'integer',
						'description' => 'Post or page id to link to, instead of a raw url.',
					),
					'parent'     => array(
						'type'        => 'integer',
						'description' => 'Parent menu item id, to nest this item. Optional.',
					),
					'position'   => array(
						'type'        => 'integer',
						'description' => 'Position within the menu. Optional; appended if omitted.',
					),
					'item_id'    => array(
						'type'        => 'integer',
						'description' => 'Menu item to delete. Required for action=remove.',
					),
					'item_order' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'integer' ),
						'description' => 'Menu item ids in the order wanted. Required for action=reorder.',
					),
				),
				'required'             => array( 'action' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'The menu id, the action applied, and the resulting items',
			),
			'execute_callback'    => 'saiap_mcp_update_menu',
			'permission_callback' => 'saiap_mcp_can_manage_premium',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 17. clearpost/get-site-identity
	wp_register_ability(
		'clearpost/get-site-identity',
		array(
			'label'               => __( 'Get site identity', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Returns the site title, tagline, active theme, and which theme mods this plugin is able to write. Call before update-site-identity to see what the active theme actually supports.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'Site title, tagline, theme, current theme mods, and writable mod keys',
			),
			'execute_callback'    => 'saiap_mcp_get_site_identity',
			'permission_callback' => 'saiap_mcp_can_read_premium',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// 18. clearpost/update-site-identity
	wp_register_ability(
		'clearpost/update-site-identity',
		array(
			'label'               => __( 'Update site identity', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Updates the site title, tagline, and a whitelist of footer-related theme mods. Keys outside the whitelist are rejected rather than written. Does not touch templates, CSS, or other plugin settings. Themes vary in which mods they read, so verify the result against the rendered page.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'site_title' => array(
						'type'        => 'string',
						'description' => 'New site title.',
					),
					'tagline'    => array(
						'type'        => 'string',
						'description' => 'New site tagline.',
					),
					'theme_mods' => array(
						'type'        => 'object',
						'description' => 'Map of theme mod key to value. Only whitelisted keys are written; call get-site-identity for the list.',
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'Which fields were updated, which keys were rejected, and the writable key list',
			),
			'execute_callback'    => 'saiap_mcp_update_site_identity',
			'permission_callback' => 'saiap_mcp_can_manage_premium',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);
}
add_action( 'wp_abilities_api_init', 'saiap_register_mcp_abilities' );

// -----------------------------------------------------------------------------
// Permission callbacks
// -----------------------------------------------------------------------------

/**
 * Is this request for the ClearPost MCP endpoint itself?
 *
 * THE LICENSE KEY OPENS ONE DOOR (pre-launch review, 2026-10-30). The key is
 * shared with the site owner's own assistants and with our backend, so it must
 * not be a WordPress admin login: before this, a Bearer request with the key
 * became an administrator on every route (wp/v2 users, plugins, settings).
 * Now the Bearer path counts only on the exact MCP address: `<home>/wp-json/clearpost/mcp`
 * (or under index.php/ for PATHINFO permalinks), or `<home>/?rest_route=/clearpost/mcp`
 * (the form plain permalinks need), where every tool is one of our abilities with
 * its own checks. A `rest_route` in the query or the body must name the MCP route
 * too. And the key logs in as a user only inside the REST server's handling of
 * that address (saiap_mcp_login_bearer_on_auth, saiap_mcp_login_bearer).
 *
 * Read off the raw request, so the permission callbacks get the same answer
 * wherever they run. The values are only compared, never stored or printed, and
 * anything unexpected (an array, an encoded variant) fails closed.
 *
 * @return bool
 */
function saiap_mcp_is_mcp_request() {
	// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Routing only, compared exactly; the license key is checked by the caller.
	$routes = array();
	foreach ( array( $_GET, $_POST ) as $source ) {
		if ( isset( $source['rest_route'] ) ) {
			if ( ! is_string( $source['rest_route'] ) ) {
				return false;
			}
			$routes[] = wp_unslash( $source['rest_route'] );
		}
	}
	$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
	// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
	// The stored home, unfiltered: a language plugin's home_url (/en/) is not where REST is served.
	$home = trailingslashit( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ) );
	if ( $routes ) {
		foreach ( $routes as $route ) {
			if ( 1 !== preg_match( '#^/?clearpost/mcp/?$#', $route ) ) {
				return false;
			}
		}
		return $path === $home || $path === $home . 'index.php';
	}
	$tail = trim( rest_get_url_prefix(), '/' ) . '/clearpost/mcp';
	// Pretty permalinks, and PATHINFO ones (/index.php/%postname%/), which serve REST under index.php.
	foreach ( array( $home . $tail, $home . 'index.php/' . $tail ) as $mcp ) {
		if ( $path === $mcp || $path === $mcp . '/' ) {
			return true;
		}
	}
	return false;
}

function saiap_mcp_bearer_authenticated() {
	// A change this site collected itself (site-collect.php) runs as the license-key caller would on the MCP address,
	// for exactly one ability call (hooks it fires included): saiap_collect_call sets the scope and clears it in finally.
	if ( function_exists( 'saiap_collect_active' ) && saiap_collect_active() ) {
		return '' !== (string) get_option( 'saiap_license_key', '' );
	}
	$key = get_option( 'saiap_license_key', '' );
	if ( ! $key ) {
		return false;
	}
	if ( ! saiap_mcp_is_mcp_request() ) {
		return false;
	}
	$header = isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) ) : '';
	if ( ! $header && function_exists( 'getallheaders' ) ) {
		$all = getallheaders();
		$header = isset( $all['Authorization'] ) ? $all['Authorization'] : '';
	}
	return preg_match( '/^Bearer\s+(.+)$/i', $header, $m ) && hash_equals( $key, $m[1] );
}

/**
 * The administrator a valid license-key request acts as, or 0.
 *
 * @return int
 */
function saiap_mcp_bearer_admin_id() {
	if ( ! saiap_mcp_bearer_authenticated() ) {
		return 0;
	}
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	return empty( $admins ) ? 0 : (int) $admins[0];
}

/**
 * Make a valid license-key request on the MCP address an administrator, once.
 *
 * Fire-and-forget heartbeat to the premium backend so we can track which sites
 * have an MCP client connected (throttled to once per 6 hours), and no caching:
 * the response is an administrator's.
 */
function saiap_mcp_bearer_log_in() {
	if ( get_current_user_id() ) {
		return;
	}
	$admin = saiap_mcp_bearer_admin_id();
	if ( $admin ) {
		saiap_mcp_maybe_send_heartbeat();
		wp_set_current_user( $admin );
		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}
}

/**
 * Log a license-key request in, as an administrator, only once the REST server
 * handles it (pre-launch review, 2026-10-30), never on determine_current_user:
 * WordPress asks for the current user during init, long before a route is
 * known, so every plugin's init and front-end code ran as an administrator.
 *
 * First on rest_authentication_errors (priority 1), so a security plugin that
 * closes the REST API to visitors still lets the agent in, as before; the
 * request is already pinned to the exact MCP address (saiap_mcp_is_mcp_request).
 * Then on rest_pre_dispatch, for the route itself.
 *
 * @param mixed $errors Authentication result so far.
 * @return mixed Unchanged.
 */
function saiap_mcp_login_bearer_on_auth( $errors ) {
	saiap_mcp_bearer_log_in();
	return $errors;
}
add_filter( 'rest_authentication_errors', 'saiap_mcp_login_bearer_on_auth', 1 );

/**
 * The second chance: the MCP route as it is dispatched.
 *
 * @param mixed           $result  Response to replace the requested version with.
 * @param WP_REST_Server  $server  Server instance.
 * @param WP_REST_Request $request The request about to be dispatched.
 * @return mixed Unchanged.
 */
function saiap_mcp_login_bearer( $result, $server, $request ) {
	if ( 1 === preg_match( '#^/clearpost/mcp/?$#', (string) $request->get_route() ) ) {
		saiap_mcp_bearer_log_in();
	}
	return $result;
}
add_filter( 'rest_pre_dispatch', 'saiap_mcp_login_bearer', 0, 3 );

/**
 * Fire-and-forget heartbeat to the premium backend on a successful MCP bearer
 * authentication. Throttled to one call per 6h via a transient. Errors are
 * swallowed, heartbeat failure must not affect the MCP request.
 */
function saiap_mcp_maybe_send_heartbeat() {
	$last = (int) get_transient( 'saiap_mcp_heartbeat_sent' );
	if ( $last && ( time() - $last ) < 6 * HOUR_IN_SECONDS ) {
		return;
	}
	set_transient( 'saiap_mcp_heartbeat_sent', time(), 6 * HOUR_IN_SECONDS );
	// Settings says an assistant is connected, and when it was last used (to within these six hours).
	update_option( 'saiap_mcp_last_used', time(), false );

	if ( ! defined( 'SAIAP_PREMIUM_API_URL' ) || ! function_exists( 'saiap_get_server_host' ) ) {
		return;
	}

	$license_key = get_option( 'saiap_license_key', '' );
	if ( empty( $license_key ) ) {
		return;
	}

	// blocking=false so this returns immediately; we don't read the response.
	wp_remote_post(
		trailingslashit( SAIAP_PREMIUM_API_URL ) . 'api/mcp/heartbeat',
		array(
			'method'   => 'POST',
			'timeout'  => 0.1,
			'blocking' => false,
			'headers'  => array( 'Content-Type' => 'application/json' ),
			'body'     => wp_json_encode(
				array(
					'license_key' => $license_key,
					'domain'      => saiap_get_server_host(),
				)
			),
		)
	);
}

/**
 * May a license-key (Bearer) request CHANGE the site?
 *
 * Only while the site has premium access: a paid license or a live trial.
 * After a trial ends the Dashboard is read-only (saiap_dashboard_chat_read_only),
 * and so is the key: every read still works, every write ability refuses here,
 * on the server, whatever the caller (pre-launch review, 2026-10-30). A signed-in
 * user is not affected: WordPress's own capabilities decide for them.
 *
 * @return bool
 */
function saiap_mcp_bearer_may_write() {
	if ( ! saiap_mcp_bearer_authenticated() ) {
		return false;
	}
	// A REST request runs no admin_init, so the trial's end is checked here too.
	if ( function_exists( 'saiap_maybe_expire_trial' ) ) {
		saiap_maybe_expire_trial();
	}
	// Ended here, but she may have paid since: ask the server, as the Dashboard does, at most every ten minutes, from
	// WP-Cron, so this request decides on what is known now and never waits on the server.
	if ( 'expired' === get_option( 'saiap_trial_status', 'none' ) && ! get_transient( 'saiap_mcp_expired_recheck' ) ) {
		set_transient( 'saiap_mcp_expired_recheck', 1, 10 * MINUTE_IN_SECONDS );
		wp_schedule_single_event( time(), 'saiap_mcp_expired_recheck' );
	}
	return ! function_exists( 'saiap_has_premium_access' ) || saiap_has_premium_access();
}

/** The scheduled re-check: one server validation, which records a payment if there was one. */
function saiap_mcp_run_expired_recheck() {
	if ( function_exists( 'saiap_validate_premium_access' ) ) {
		saiap_validate_premium_access();
	}
}
add_action( 'saiap_mcp_expired_recheck', 'saiap_mcp_run_expired_recheck' );

function saiap_mcp_can_read_posts() {
	return current_user_can( 'edit_posts' ) || saiap_mcp_bearer_authenticated();
}

/*
 * The write callbacks ask the Bearer question FIRST: saiap_mcp_login_bearer() has already made a Bearer
 * request an administrator, so a capability check first would pass and skip the trial's end.
 */
function saiap_mcp_can_edit_posts() {
	return saiap_mcp_bearer_authenticated() ? saiap_mcp_bearer_may_write() : current_user_can( 'edit_posts' );
}

function saiap_mcp_can_read_performance() {
	return current_user_can( 'manage_options' ) || saiap_mcp_bearer_authenticated();
}

/** The premium reads (get-content-calendar, get-keywords, get-menus, ...), which stay open after a trial ends. */
function saiap_mcp_can_read_premium() {
	return current_user_can( 'manage_options' ) || saiap_mcp_bearer_authenticated();
}

function saiap_mcp_can_manage_premium() {
	return saiap_mcp_bearer_authenticated() ? saiap_mcp_bearer_may_write() : current_user_can( 'manage_options' );
}

/**
 * Per-object edit gate.
 *
 * The callbacks above answer "may this caller edit posts at all". That is a
 * different question from "may this caller edit THIS post", and WordPress keeps
 * the two apart on purpose. An Author holds edit_posts and upload_files, and
 * neither of them says anything about somebody else's post. A Contributor holds
 * edit_posts and cannot edit a published post at all, not even their own.
 *
 * The Bearer path is exempt from the capability, as in the callbacks above, which
 * answer a Bearer request from the license key (and, for a write, the trial's end)
 * rather than from a capability. A Bearer request is authenticated by this site's
 * own license key, so it is us rather than a site user, and saiap_mcp_login_bearer()
 * has already made it an administrator for the MCP route only. When it carries the
 * agent's scope, the post must be in it (saiap_mcp_in_action_scope).
 *
 * @param int $post_id Post, page or attachment ID.
 * @return true|WP_Error WP_Error names the object that was refused.
 */
function saiap_mcp_require_edit_post( $post_id ) {
	$post_id = (int) $post_id;

	if ( saiap_mcp_bearer_authenticated() ) {
		return saiap_mcp_in_action_scope( $post_id );
	}

	if ( current_user_can( 'edit_post', $post_id ) ) {
		return true;
	}

	return new WP_Error(
		'cannot_edit_post',
		sprintf(
			/* translators: %d: post, page or attachment ID. */
			__( 'You are not allowed to edit post %d, so nothing was changed.', 'clearpost-simple-ai-auto-post' ),
			$post_id
		),
		array(
			'post_id' => $post_id,
			'status'  => 403,
		)
	);
}

/**
 * The posts the approved change may write, when the caller says so.
 *
 * THE AGENT'S SCOPE, CHECKED HERE TOO (pre-launch review, 2026-10-30). When
 * the ClearPost agent carries out a change she approved, the backend sends the
 * post ids that change targets in `X-ClearPost-Scope` (comma-separated), from
 * the change itself (#104 executors/types.ts scopeCaller). A write to any other
 * post is refused here, whatever the request's arguments say, so a fault on our
 * side cannot write to a post she did not approve. (It covers the post-keyed
 * writes, the only ones the agent makes.) Without the header (her own
 * assistant, connected with the license key in Settings) there is no list, and
 * the license key's own rules apply.
 *
 * @return int[]|null Null: no scope was sent.
 */
function saiap_mcp_action_scope() {
	// A collected change carries its scope with it, as the MCP address gets it in the header.
	if ( function_exists( 'saiap_collect_active' ) && saiap_collect_active() ) {
		return saiap_collect_scope();
	}
	if ( ! isset( $_SERVER['HTTP_X_CLEARPOST_SCOPE'] ) ) {
		return null;
	}
	$raw = sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_X_CLEARPOST_SCOPE'] ) );
	$ids = array();
	foreach ( explode( ',', $raw ) as $part ) {
		$id = absint( trim( $part ) );
		if ( $id > 0 ) {
			$ids[] = $id;
		}
	}
	return $ids;
}

/**
 * True when the post is inside the scope the request carries (or none is carried), else the refusal.
 *
 * @param int $post_id Post, page or attachment ID.
 * @return true|WP_Error
 */
function saiap_mcp_in_action_scope( $post_id ) {
	$scope = saiap_mcp_action_scope();
	if ( null === $scope || in_array( (int) $post_id, $scope, true ) ) {
		return true;
	}
	return new WP_Error(
		'outside_action_scope',
		sprintf(
			/* translators: %d: post, page or attachment ID. */
			__( 'Post %d is not part of the change that was approved, so nothing was changed.', 'clearpost-simple-ai-auto-post' ),
			(int) $post_id
		),
		array(
			'post_id' => (int) $post_id,
			'status'  => 403,
		)
	);
}

// -----------------------------------------------------------------------------
// Premium backend helpers
// -----------------------------------------------------------------------------

/**
 * Common preconditions for abilities that call the premium backend.
 *
 * @return array|WP_Error array( 'license_key' => ..., 'domain' => ... ) or WP_Error.
 */
function saiap_mcp_premium_context() {
	if ( ! defined( 'SAIAP_PREMIUM_API_URL' ) || ! function_exists( 'saiap_get_server_host' ) ) {
		return new WP_Error( 'plugin_not_loaded', __( 'ClearPost plugin internals not loaded yet.', 'clearpost-simple-ai-auto-post' ) );
	}

	$license_key = get_option( 'saiap_license_key', '' );
	if ( ! $license_key ) {
		return new WP_Error( 'no_license', __( 'No ClearPost license configured. Connect a ClearPost account in the plugin settings to use this ability.', 'clearpost-simple-ai-auto-post' ) );
	}

	return array(
		'license_key' => $license_key,
		'domain'      => saiap_get_server_host(),
	);
}

/**
 * Decode a premium backend response, mapping HTTP errors to WP_Error.
 *
 * @param array|WP_Error $response wp_remote_* response.
 * @param string         $label    Human label for error messages.
 * @return array|WP_Error
 */
function saiap_mcp_premium_decode( $response, $label ) {
	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$code = wp_remote_retrieve_response_code( $response );
	$body = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( $code >= 400 ) {
		$message = ( is_array( $body ) && isset( $body['error'] ) )
			? (string) $body['error']
			: sprintf( '%s backend returned HTTP %d', $label, $code );
		return new WP_Error( 'backend_error', $message );
	}

	if ( ! is_array( $body ) ) {
		return new WP_Error( 'invalid_response', __( 'Malformed backend response', 'clearpost-simple-ai-auto-post' ) );
	}

	return $body;
}

// -----------------------------------------------------------------------------
// Handlers
// -----------------------------------------------------------------------------

/**
 * Handler: clearpost/list-posts
 */
function saiap_mcp_list_posts( $input = array() ) {
	$per_page  = isset( $input['per_page'] ) ? (int) $input['per_page'] : 20;
	$page      = isset( $input['page'] ) ? (int) $input['page'] : 1;
	$status    = isset( $input['status'] ) ? (string) $input['status'] : 'publish';
	$post_type = isset( $input['post_type'] ) ? (string) $input['post_type'] : 'post';
	if ( ! in_array( $post_type, array( 'post', 'page', 'any' ), true ) ) {
		$post_type = 'post';
	}

	$query_args = array(
		'post_type'      => ( 'any' === $post_type ) ? array( 'post', 'page' ) : $post_type,
		'post_status'    => ( 'any' === $status ) ? 'any' : $status,
		'posts_per_page' => $per_page,
		'paged'          => $page,
		'orderby'        => 'date',
		'order'          => 'DESC',
		'no_found_rows'  => false,
	);

	$query = new WP_Query( $query_args );
	$out   = array();
	foreach ( $query->posts as $p ) {
		$out[] = array(
			'id'                     => $p->ID,
			'title'                  => $p->post_title,
			'slug'                   => $p->post_name,
			'status'                 => $p->post_status,
			'date'                   => $p->post_date,
			'permalink'              => get_permalink( $p->ID ),
			'is_clearpost_generated' => (bool) get_post_meta( $p->ID, '_saiap_generated', true ),
		);
	}

	return array(
		'posts'       => $out,
		'page'        => $page,
		'per_page'    => $per_page,
		'total'       => (int) $query->found_posts,
		'total_pages' => (int) $query->max_num_pages,
	);
}

/**
 * Handler: clearpost/get-post
 *
 * @param array $input               { post_id }.
 * @param bool  $with_product_images False for a product in the hourly check-in's copy (site-collect.php): up to 2,000
 *                                   products would each look up four photos. A live read always carries them.
 */
function saiap_mcp_get_post( $input = array(), $with_product_images = true ) {
	$id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
	if ( $id <= 0 ) {
		return new WP_Error( 'invalid_input', __( 'post_id is required and must be a positive integer', 'clearpost-simple-ai-auto-post' ) );
	}

	$p = get_post( $id );
	if ( ! $p ) {
		return new WP_Error( 'not_found', __( 'Post not found', 'clearpost-simple-ai-auto-post' ) );
	}

	$post = array(
		'id'                     => $p->ID,
		'title'                  => $p->post_title,
		'slug'                   => $p->post_name,
		'status'                 => $p->post_status,
		'date'                   => $p->post_date,
		'modified'               => $p->post_modified,
		'content'                => $p->post_content,
		'excerpt'                => $p->post_excerpt,
		'permalink'              => get_permalink( $p->ID ),
		'builder'                => saiap_page_built_elsewhere( $p->ID ),
		'survives_write'         => saiap_body_survives_write( $p->post_content ),
		'is_clearpost_generated' => (bool) get_post_meta( $p->ID, '_saiap_generated', true ),
		'target_keyword'         => (string) get_post_meta( $p->ID, '_saiap_target_keyword', true ),
	);
	if ( $with_product_images ) {
		$post['product_images'] = saiap_page_product_images( $p );
	}
	return $post;
}

/**
 * The photos of the products a page shows, for the product grid in a page fix's preview (mock 3.2): a product's own
 * photos (its main image, then its gallery), or each product a WooCommerce product shortcode or a block that names
 * its products lists on the page, by its main image. At most four. Empty for any other page, and for a product grid
 * this cannot read (a product collection block), so the preview never shows a picture that is not on the page.
 *
 * @param WP_Post $p The post.
 * @return array<int, array{url: string, alt: string}>
 */
function saiap_page_product_images( $p ) {
	$pairs = array();
	if ( 'product' === $p->post_type ) {
		$gallery = array_map( 'absint', explode( ',', (string) get_post_meta( $p->ID, '_product_image_gallery', true ) ) );
		foreach ( array_merge( array( (int) get_post_thumbnail_id( $p ) ), $gallery ) as $attachment_id ) {
			$pairs[] = array( $attachment_id, $p->post_title );
		}
	} else {
		foreach ( saiap_page_grid_product_ids( (string) $p->post_content ) as $product_id ) {
			$pairs[] = array( (int) get_post_thumbnail_id( $product_id ), get_post_field( 'post_title', $product_id ) );
		}
	}

	$images = array();
	$seen   = array();
	foreach ( $pairs as $pair ) {
		list( $attachment_id, $name ) = $pair;
		$url                          = $attachment_id ? wp_get_attachment_image_url( $attachment_id, 'medium' ) : false;
		if ( ! $url || isset( $seen[ $attachment_id ] ) ) {
			continue;
		}
		$seen[ $attachment_id ] = true;
		$alt                    = trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
		$images[]               = array(
			'url' => $url,
			'alt' => '' !== $alt ? $alt : (string) $name,
		);
		if ( 4 === count( $images ) ) {
			break;
		}
	}
	return $images;
}

/**
 * The first products a page's product grids show, at most four: a WooCommerce product shortcode's, read with
 * WooCommerce's own query for it, and those a shortcode or block names by id. Only published products.
 *
 * @param string $content Post content.
 * @return int[]
 */
function saiap_page_grid_product_ids( $content ) {
	$ids = array();
	foreach ( saiap_page_grid_sources( $content ) as $source ) {
		if ( isset( $source['ids'] ) ) {
			$found = $source['ids'];
		} elseif ( class_exists( 'WC_Shortcode_Products' ) && function_exists( 'WC' ) ) {
			$args                   = ( new WC_Shortcode_Products( $source['atts'], $source['type'] ) )->get_query_args();
			$args['posts_per_page'] = (int) $args['posts_per_page'] > 0 ? min( 4, (int) $args['posts_per_page'] ) : 4;
			$args['no_found_rows']  = true;
			unset( $args['paged'] );
			$found = wp_parse_id_list( ( new WP_Query( $args ) )->posts );
			// WooCommerce's ordering filters stay on until removed, as its own shortcode does after its query.
			WC()->query->remove_ordering_args();
		} else {
			continue;
		}
		foreach ( $found as $id ) {
			if ( 'product' === get_post_type( $id ) && 'publish' === get_post_status( $id ) && ! in_array( (int) $id, $ids, true ) ) {
				$ids[] = (int) $id;
			}
		}
		if ( count( $ids ) >= 4 ) {
			break;
		}
	}
	return array_slice( $ids, 0, 4 );
}

/**
 * Pure. The product grids in a page's content, its shortcodes first, then its blocks: each WooCommerce product shortcode
 * as the type and attributes WooCommerce's own shortcode passes to its query (class-wc-shortcodes.php), and each
 * shortcode or block that names its products by id. A product collection block is not read.
 *
 * @param string $content Post content.
 * @return array<int, array{type?: string, atts?: array, ids?: int[]}>
 */
function saiap_page_grid_sources( $content ) {
	// WooCommerce's defaults for each shortcode where they differ from its query class's (which products come first).
	$defaults = array(
		'products'              => array(),
		'product_category'      => array(
			'orderby' => 'menu_order title',
			'order'   => 'ASC',
		),
		'recent_products'       => array(
			'orderby' => 'date',
			'order'   => 'DESC',
		),
		'sale_products'         => array(
			'orderby' => 'title',
			'order'   => 'ASC',
		),
		'best_selling_products' => array(),
		'top_rated_products'    => array(
			'orderby' => 'title',
			'order'   => 'ASC',
		),
		'featured_products'     => array(
			'orderby' => 'date',
			'order'   => 'DESC',
		),
	);
	$sources  = array();
	if ( false !== strpos( $content, '[' ) && preg_match_all( '/' . get_shortcode_regex( array_merge( array_keys( $defaults ), array( 'product_page' ) ) ) . '/', $content, $found, PREG_SET_ORDER ) ) {
		foreach ( $found as $m ) {
			if ( '[' === $m[1] && ']' === $m[6] ) {
				continue; // [[products]] prints the shortcode as text.
			}
			$tag  = $m[2];
			$atts = shortcode_parse_atts( $m[3] );
			$atts = is_array( $atts ) ? $atts : array();
			if ( 'product_page' === $tag ) {
				$id = isset( $atts['id'] ) ? absint( $atts['id'] ) : 0;
				if ( ! $id && ! empty( $atts['sku'] ) && function_exists( 'wc_get_product_id_by_sku' ) ) {
					$id = (int) wc_get_product_id_by_sku( $atts['sku'] );
				}
				if ( $id ) {
					$sources[] = array( 'ids' => array( $id ) );
				}
				continue;
			}
			if ( 'product_category' === $tag && empty( $atts['category'] ) ) {
				continue;
			}
			$type = $tag;
			if ( 'products' === $tag ) {
				foreach ( array(
					'on_sale'      => 'sale_products',
					'best_selling' => 'best_selling_products',
					'top_rated'    => 'top_rated_products',
				) as $flag => $flag_type ) {
					if ( isset( $atts[ $flag ] ) && in_array( strtolower( (string) $atts[ $flag ] ), array( '1', 'true', 'yes' ), true ) ) {
						$type = $flag_type;
						break;
					}
				}
			}
			$atts = array_merge( $defaults[ $tag ], $atts );
			if ( 'featured_products' === $tag ) {
				$atts['visibility'] = 'featured';
			}
			$sources[] = array(
				'type' => $type,
				'atts' => $atts,
			);
		}
	}

	if ( false !== strpos( $content, '<!-- wp:woocommerce/' ) ) {
		$walk = function ( $blocks ) use ( &$walk, &$sources ) {
			foreach ( $blocks as $block ) {
				$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
				if ( 'woocommerce/handpicked-products' === $block['blockName'] && ! empty( $attrs['products'] ) && is_array( $attrs['products'] ) ) {
					$sources[] = array( 'ids' => array_map( 'absint', $attrs['products'] ) );
				} elseif ( in_array( $block['blockName'], array( 'woocommerce/single-product', 'woocommerce/featured-product' ), true ) && ! empty( $attrs['productId'] ) ) {
					$sources[] = array( 'ids' => array( absint( $attrs['productId'] ) ) );
				}
				if ( ! empty( $block['innerBlocks'] ) ) {
					$walk( $block['innerBlocks'] );
				}
			}
		};
		$walk( parse_blocks( $content ) );
	}
	return $sources;
}

/**
 * Would clearpost/update-post keep everything in this body? The write filters the WHOLE body, so an edit anywhere strips
 * what the filter doesn't allow everywhere, and Undo goes through the same filter. Tags and attribute names are compared,
 * so the filter's harmless tidying (a `<br>` closed, an `&` escaped) doesn't count against a page.
 *
 * @param string $content Post content.
 * @return bool
 */
function saiap_body_survives_write( $content ) {
	$tokens = function ( $html ) {
		preg_match_all( '#<[a-z][a-z0-9:-]*|(?<=\s)[a-z_:][a-z0-9_:.-]*(?=\s*=\s*["\'])#i', (string) $html, $m );
		$list = array_map( 'strtolower', $m[0] );
		sort( $list );
		return $list;
	};
	return $tokens( $content ) === $tokens( saiap_sanitize_content_preserving_jsonld( $content ) );
}

/**
 * Sanitize post content while preserving inline JSON-LD schema.
 *
 * wp_kses_post() removes a <script> element but KEEPS its text content. On a
 * post carrying inline FAQ/HowTo/Product schema that deletes the rich result
 * AND dumps the raw JSON onto the page as visible body text. Observed on
 * clearpostplugin.com post 1372/1595. See CP-153.
 *
 * Rules, deliberately narrow:
 *   - A <script> is preserved ONLY if type is exactly application/ld+json,
 *     it has no src attribute, and its body parses as JSON. Anything that is
 *     not provably inert data is not preserved.
 *   - Every other <script> is removed ENTIRELY, tag and contents. This is
 *     stricter than wp_kses_post, which would leave the script body behind as
 *     text. That leftover text is the visible half of this bug.
 *   - Everything else still goes through wp_kses_post unchanged.
 *
 * Placeholders are plain text, not HTML comments, because wp_kses can rewrite
 * comments and Gutenberg block delimiters are themselves comments.
 *
 * @param string $content Raw post content.
 * @return string Sanitized content with valid ld+json preserved.
 */
function saiap_sanitize_content_preserving_jsonld( $content ) {
	$content = (string) $content;
	if ( '' === $content ) {
		return '';
	}

	$preserved = array();

	$scanned = preg_replace_callback(
		'#<script\b([^>]*)>(.*?)</script\s*>#is',
		function ( $matches ) use ( &$preserved ) {
			$attrs = $matches[1];
			$body  = $matches[2];

			// Remote scripts are never data. Drop tag and contents.
			if ( preg_match( '#\bsrc\s*=#i', $attrs ) ) {
				return '';
			}

			// Require an exact ld+json type. A missing type means JavaScript.
			if ( ! preg_match( '#\btype\s*=\s*([\'"])\s*application/ld\+json\s*\1#i', $attrs ) ) {
				return '';
			}

			// Must be valid JSON. This is what proves it is data, not code.
			if ( null === json_decode( trim( $body ) ) ) {
				return '';
			}

			// Reject any "</script" in the body, even without a closing ">".
			// The outer regex only stops at "</script\s*>", but an HTML parser
			// ends script data at "</script" followed by whitespace, "/" or
			// ">". So a JSON string containing "</script " is a real breakout
			// and would still be valid JSON.
			if ( preg_match( '#</script#i', $body ) ) {
				return '';
			}

			$token               = 'CLEARPOSTLDJSONTOKEN' . count( $preserved ) . 'END';
			$preserved[ $token ] = '<script type="application/ld+json">' . $body . '</script>';
			return $token;
		},
		$content
	);

	// preg_replace_callback returns null when PCRE gives up, and the lazy
	// `.*?` above hits pcre.backtrack_limit on an UNCLOSED <script followed by
	// ~1MB of text (measured on WP 7.0.4 / PHP 8.2: 900KB passes, 1MB returns
	// null). Assigning that null straight into post_content wipes the whole
	// post body while wp_update_post still reports success, which is the exact
	// silent-destruction failure this function was written to stop.
	//
	// Degrade instead: sanitize the ORIGINAL content the plain way. That loses
	// inline JSON-LD, the old behaviour, but never destroys the body.
	if ( null === $scanned ) {
		return wp_kses_post( $content );
	}

	$content = wp_kses_post( $scanned );

	if ( ! empty( $preserved ) ) {
		$content = strtr( $content, $preserved );
	}

	return $content;
}

/**
 * Handler: clearpost/update-post
 */
function saiap_mcp_update_post( $input = array() ) {
	$id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
	if ( $id <= 0 ) {
		return new WP_Error( 'invalid_input', __( 'post_id is required and must be a positive integer', 'clearpost-simple-ai-auto-post' ) );
	}

	$p = get_post( $id );
	if ( ! $p ) {
		return new WP_Error( 'not_found', __( 'Post not found', 'clearpost-simple-ai-auto-post' ) );
	}
	// edit_posts says "some post"; this says "this post" (and, for the agent, "the post she approved").
	$allowed = saiap_mcp_require_edit_post( $id );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	// Publishing is its own capability: a Contributor may edit a draft but never publish it.
	$publishes = isset( $input['status'] ) && in_array( sanitize_key( (string) $input['status'] ), array( 'publish', 'future', 'private' ), true );
	if ( $publishes && ! saiap_mcp_bearer_authenticated() && ! current_user_can( 'publish_post', $id ) ) {
		return new WP_Error(
			'cannot_publish_post',
			__( 'You are not allowed to publish this post, so nothing was changed.', 'clearpost-simple-ai-auto-post' ),
			array(
				'post_id' => $id,
				'status'  => 403,
			)
		);
	}

	$has_categories    = array_key_exists( 'categories', $input );
	$has_tags          = array_key_exists( 'tags', $input );
	$include_ancestors = ! empty( $input['include_ancestors'] );

	$update = array( 'ID' => $id );
	if ( isset( $input['content'] ) ) {
		$update['post_content'] = saiap_sanitize_content_preserving_jsonld( (string) $input['content'] );
	}
	if ( isset( $input['title'] ) ) {
		$update['post_title'] = sanitize_text_field( (string) $input['title'] );
	}
	if ( isset( $input['excerpt'] ) ) {
		$update['post_excerpt'] = sanitize_textarea_field( (string) $input['excerpt'] );
	}
	if ( isset( $input['status'] ) ) {
		$allowed_statuses = array( 'publish', 'draft', 'pending', 'private', 'future' );
		$req_status       = sanitize_key( (string) $input['status'] );
		if ( ! in_array( $req_status, $allowed_statuses, true ) ) {
			/* translators: %s: comma-separated list of allowed post statuses */
			return new WP_Error( 'invalid_status', sprintf( __( 'status must be one of: %s', 'clearpost-simple-ai-auto-post' ), implode( ', ', $allowed_statuses ) ) );
		}
		$update['post_status'] = $req_status;
		// A post she allowed goes out at her publish time (#104 generatePost.ts publishDraft): scheduled when the time
		// is ahead, else published now. A `future` with no time ahead is published now too, never left unscheduled.
		if ( in_array( $req_status, array( 'publish', 'future' ), true ) ) {
			$schedule_gmt = function_exists( 'saiap_insert_post_schedule_gmt' ) && isset( $input['publish_at'] ) ? saiap_insert_post_schedule_gmt( $input['publish_at'] ) : null;
			if ( $schedule_gmt ) {
				$update['post_status']   = 'future';
				$update['post_date_gmt'] = $schedule_gmt;
				$update['post_date']     = get_date_from_gmt( $schedule_gmt );
				$update['edit_date']     = true;
			} elseif ( 'future' === $req_status ) {
				$update['post_status'] = 'publish';
			}
		}
	}

	if ( count( $update ) === 1 && ! $has_categories && ! $has_tags ) {
		return new WP_Error( 'no_changes', __( 'At least one of content, title, excerpt, status, categories, or tags must be provided', 'clearpost-simple-ai-auto-post' ) );
	}

	$response = array( 'id' => $id, 'updated' => false );

	if ( count( $update ) > 1 ) {
		$result = wp_update_post( $update, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response['updated'] = true;
		// Scheduled because she allowed it (publish_at): the calendar says "Allowed · 2:00 PM" (mock 4.1c).
		if ( isset( $update['post_date_gmt'] ) && 'future' === $update['post_status'] ) {
			update_post_meta( $id, '_saiap_allowed_publish', 1 );
		}
		if ( isset( $update['post_status'] ) ) {
			$response['status'] = $update['post_status'];
		}
	}

	if ( $has_categories ) {
		$refs    = is_array( $input['categories'] ) ? $input['categories'] : array();
		$cat_ids = saiap_mcp_resolve_term_refs( $refs, 'category', false );
		if ( is_wp_error( $cat_ids ) ) {
			return $cat_ids;
		}
		if ( $include_ancestors && ! empty( $cat_ids ) ) {
			$cat_ids = saiap_mcp_add_ancestors( $cat_ids, 'category' );
		}
		$set = wp_set_post_categories( $id, $cat_ids );
		if ( is_wp_error( $set ) ) {
			return $set;
		}
		$response['categories'] = array_map( 'intval', $cat_ids );
		$response['updated']    = true;
	}

	if ( $has_tags ) {
		$refs    = is_array( $input['tags'] ) ? $input['tags'] : array();
		$tag_ids = saiap_mcp_resolve_term_refs( $refs, 'post_tag', true );
		if ( is_wp_error( $tag_ids ) ) {
			return $tag_ids;
		}
		$set = wp_set_post_tags( $id, $tag_ids );
		if ( is_wp_error( $set ) ) {
			return $set;
		}
		$response['tags']    = array_map( 'intval', $tag_ids );
		$response['updated'] = true;
	}

	return $response;
}

/**
 * Resolve an array of TermRefs to term IDs in a given taxonomy.
 *
 * A TermRef is one of:
 *   - a string: term name, or hierarchical path with " > " separator
 *     (e.g. "Direito Imobiliário > Compra e Venda > Compra Residencial")
 *   - { id: int }
 *   - { slug: string }
 *
 * @param array  $refs        TermRefs to resolve.
 * @param string $taxonomy    Taxonomy slug (e.g. 'category', 'post_tag').
 * @param bool   $auto_create If true, create missing string-name terms (tag semantics).
 *                            If false, missing terms return WP_Error (category semantics).
 * @return int[]|WP_Error Array of unique term IDs, or WP_Error on first failure.
 */
function saiap_mcp_resolve_term_refs( $refs, $taxonomy, $auto_create = false ) {
	$ids = array();
	if ( empty( $refs ) ) {
		return $ids;
	}
	foreach ( $refs as $ref ) {
		$resolved = saiap_mcp_resolve_one_term_ref( $ref, $taxonomy, $auto_create );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		$ids[] = (int) $resolved;
	}
	return array_values( array_unique( $ids ) );
}

function saiap_mcp_resolve_one_term_ref( $ref, $taxonomy, $auto_create ) {
	if ( is_array( $ref ) ) {
		if ( isset( $ref['id'] ) ) {
			$id = (int) $ref['id'];
			$t  = get_term( $id, $taxonomy );
			if ( ! $t || is_wp_error( $t ) ) {
				/* translators: 1: taxonomy name, 2: term id */
				return new WP_Error( 'term_not_found', sprintf( __( 'No %1$s term with id %2$d', 'clearpost-simple-ai-auto-post' ), $taxonomy, $id ) );
			}
			return (int) $t->term_id;
		}
		if ( isset( $ref['slug'] ) && '' !== $ref['slug'] ) {
			$slug = sanitize_title( (string) $ref['slug'] );
			$t    = get_term_by( 'slug', $slug, $taxonomy );
			if ( ! $t ) {
				/* translators: 1: taxonomy name, 2: term slug */
				return new WP_Error( 'term_not_found', sprintf( __( 'No %1$s term with slug "%2$s"', 'clearpost-simple-ai-auto-post' ), $taxonomy, $slug ) );
			}
			return (int) $t->term_id;
		}
		return new WP_Error( 'invalid_term_ref', __( 'Term reference object must contain "id" or "slug"', 'clearpost-simple-ai-auto-post' ) );
	}

	if ( ! is_string( $ref ) || '' === trim( $ref ) ) {
		return new WP_Error( 'invalid_term_ref', __( 'Term reference must be a non-empty string or object', 'clearpost-simple-ai-auto-post' ) );
	}

	if ( false !== strpos( $ref, '>' ) ) {
		return saiap_mcp_resolve_term_path( $ref, $taxonomy, $auto_create );
	}
	return saiap_mcp_resolve_term_name( $ref, $taxonomy, $auto_create );
}

function saiap_mcp_resolve_term_name( $name, $taxonomy, $auto_create ) {
	$name    = trim( $name );
	$matches = get_terms(
		array(
			'taxonomy'   => $taxonomy,
			'name'       => $name,
			'hide_empty' => false,
		)
	);
	if ( is_wp_error( $matches ) ) {
		return $matches;
	}
	if ( count( $matches ) === 1 ) {
		return (int) $matches[0]->term_id;
	}
	if ( count( $matches ) > 1 ) {
		$paths = array();
		foreach ( $matches as $m ) {
			$paths[] = '"' . saiap_mcp_build_term_path( $m, $taxonomy ) . '"';
		}
		return new WP_Error(
			'ambiguous_term',
			sprintf(
				/* translators: 1: term name, 2: taxonomy name, 3: comma-separated list of candidate term paths. */
				__( 'Term "%1$s" is ambiguous in %2$s. Candidates: %3$s. Use the path syntax ("Parent > Child") or pass {id} / {slug} to disambiguate.', 'clearpost-simple-ai-auto-post' ),
				$name,
				$taxonomy,
				implode( ', ', $paths )
			)
		);
	}
	if ( ! $auto_create ) {
		/* translators: 1: taxonomy name, 2: term name */
		return new WP_Error( 'term_not_found', sprintf( __( 'No %1$s term named "%2$s". Create it in WordPress first, or reference an existing term.', 'clearpost-simple-ai-auto-post' ), $taxonomy, $name ) );
	}
	$created = wp_insert_term( $name, $taxonomy );
	if ( is_wp_error( $created ) ) {
		return $created;
	}
	return (int) $created['term_id'];
}

function saiap_mcp_resolve_term_path( $path, $taxonomy, $auto_create ) {
	$segments = array_map( 'trim', explode( '>', $path ) );
	$segments = array_values( array_filter( $segments, 'strlen' ) );
	if ( empty( $segments ) ) {
		return new WP_Error( 'invalid_term_ref', __( 'Empty path', 'clearpost-simple-ai-auto-post' ) );
	}
	$leaf_name = $segments[ count( $segments ) - 1 ];
	$candidates = get_terms(
		array(
			'taxonomy'   => $taxonomy,
			'name'       => $leaf_name,
			'hide_empty' => false,
		)
	);
	if ( is_wp_error( $candidates ) ) {
		return $candidates;
	}
	if ( empty( $candidates ) ) {
		/* translators: 1: taxonomy name, 2: term name, 3: the term path it ends */
		return new WP_Error( 'term_not_found', sprintf( __( 'No %1$s term named "%2$s" (leaf of path "%3$s")', 'clearpost-simple-ai-auto-post' ), $taxonomy, $leaf_name, $path ) );
	}
	$ancestor_segments = array_slice( $segments, 0, -1 );
	$matched = array();
	foreach ( $candidates as $cand ) {
		if ( saiap_mcp_term_path_matches( $cand, $ancestor_segments, $taxonomy ) ) {
			$matched[] = $cand;
		}
	}
	if ( count( $matched ) === 1 ) {
		return (int) $matched[0]->term_id;
	}
	if ( count( $matched ) > 1 ) {
		$paths = array();
		foreach ( $matched as $m ) {
			$paths[] = '"' . saiap_mcp_build_term_path( $m, $taxonomy ) . '"';
		}
		/* translators: 1: term path, 2: comma-separated list of the matching term paths */
		return new WP_Error( 'ambiguous_term', sprintf( __( 'Path "%1$s" still matches multiple terms: %2$s. Add more ancestor segments or pass {id}/{slug}.', 'clearpost-simple-ai-auto-post' ), $path, implode( ', ', $paths ) ) );
	}
	/* translators: 1: taxonomy name, 2: term path, 3: number of terms found, 4: term name */
	return new WP_Error( 'term_not_found', sprintf( __( 'No %1$s term matches path "%2$s". Found %3$d term(s) named "%4$s" but none has the ancestor chain you specified.', 'clearpost-simple-ai-auto-post' ), $taxonomy, $path, count( $candidates ), $leaf_name ) );
}

function saiap_mcp_term_path_matches( $term, $segments, $taxonomy ) {
	if ( empty( $segments ) ) {
		return true;
	}
	$parent_id = (int) $term->parent;
	$ancestor_names = array();
	while ( $parent_id > 0 ) {
		$pterm = get_term( $parent_id, $taxonomy );
		if ( ! $pterm || is_wp_error( $pterm ) ) {
			break;
		}
		$ancestor_names[] = $pterm->name;
		$parent_id        = (int) $pterm->parent;
	}
	$want = array_reverse( $segments );
	$i = 0;
	foreach ( $ancestor_names as $aname ) {
		if ( $i >= count( $want ) ) {
			break;
		}
		if ( 0 === strcasecmp( $aname, $want[ $i ] ) ) {
			$i++;
		}
	}
	return $i === count( $want );
}

function saiap_mcp_build_term_path( $term, $taxonomy ) {
	$names = array( $term->name );
	$parent_id = (int) $term->parent;
	while ( $parent_id > 0 ) {
		$pterm = get_term( $parent_id, $taxonomy );
		if ( ! $pterm || is_wp_error( $pterm ) ) {
			break;
		}
		array_unshift( $names, $pterm->name );
		$parent_id = (int) $pterm->parent;
	}
	return implode( ' > ', $names );
}

function saiap_mcp_add_ancestors( $term_ids, $taxonomy ) {
	$expanded = array();
	foreach ( $term_ids as $tid ) {
		$tid        = (int) $tid;
		$expanded[] = $tid;
		$ancestors  = get_ancestors( $tid, $taxonomy, 'taxonomy' );
		foreach ( $ancestors as $a ) {
			$expanded[] = (int) $a;
		}
	}
	return array_values( array_unique( $expanded ) );
}

/**
 * Handler: clearpost/get-seo-meta
 *
 * Delegates to saiap_read_seo_meta() in api-seo-meta.php so the REST endpoint
 * and this MCP ability return identical shape.
 */
function saiap_mcp_get_seo_meta( $input = array() ) {
	$id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
	if ( $id <= 0 ) {
		return new WP_Error( 'invalid_input', __( 'post_id is required and must be a positive integer', 'clearpost-simple-ai-auto-post' ) );
	}
	if ( ! get_post( $id ) ) {
		return new WP_Error( 'not_found', __( 'Post not found', 'clearpost-simple-ai-auto-post' ) );
	}
	if ( ! function_exists( 'saiap_read_seo_meta' ) ) {
		return new WP_Error( 'plugin_not_loaded', __( 'SEO meta endpoint not loaded.', 'clearpost-simple-ai-auto-post' ) );
	}
	return saiap_read_seo_meta( $id );
}

/**
 * Handler: clearpost/update-seo-meta
 *
 * Routes through the same dispatcher and read function as the REST endpoint
 * so behavior is identical across consumer surfaces. Only fields present in
 * the input are written. A field present but empty is a request to clear it,
 * which is what a revert back to an originally empty value needs.
 */
function saiap_mcp_update_seo_meta( $input = array() ) {
	$id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
	if ( $id <= 0 ) {
		return new WP_Error( 'invalid_input', __( 'post_id is required and must be a positive integer', 'clearpost-simple-ai-auto-post' ) );
	}
	if ( ! get_post( $id ) ) {
		return new WP_Error( 'not_found', __( 'Post not found', 'clearpost-simple-ai-auto-post' ) );
	}
	$allowed = saiap_mcp_require_edit_post( $id );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	if ( ! function_exists( 'saiap_apply_seo_meta' ) || ! function_exists( 'saiap_read_seo_meta' ) ) {
		return new WP_Error( 'plugin_not_loaded', __( 'SEO meta endpoint not loaded.', 'clearpost-simple-ai-auto-post' ) );
	}

	$meta_description    = isset( $input['meta_description'] ) ? sanitize_textarea_field( (string) $input['meta_description'] ) : null;
	$seo_title           = isset( $input['seo_title'] ) ? sanitize_text_field( (string) $input['seo_title'] ) : null;
	$focus_keyword       = isset( $input['focus_keyword'] ) ? sanitize_text_field( (string) $input['focus_keyword'] ) : null;
	$excerpt             = isset( $input['excerpt'] ) ? sanitize_textarea_field( (string) $input['excerpt'] ) : null;
	$primary_category_id = isset( $input['primary_category_id'] ) ? (int) $input['primary_category_id'] : null;

	$updated = array();

	if ( null !== $excerpt && '' !== $excerpt ) {
		// Z1: report the excerpt only when the update returned the post id.
		$excerpt_result = wp_update_post(
			array(
				'ID'           => $id,
				'post_excerpt' => $excerpt,
			),
			true
		);
		if ( ! is_wp_error( $excerpt_result ) && $excerpt_result > 0 ) {
			$updated[] = 'excerpt';
		}
	}

	// Verify primary_category_id is actually assigned to the post; silently
	// drop if not, the GET diff will show the mismatch.
	$primary_for_dispatcher = null;
	if ( null !== $primary_category_id ) {
		if ( $primary_category_id > 0 ) {
			$post_cats = wp_get_post_categories( $id, array( 'fields' => 'ids' ) );
			if ( is_array( $post_cats ) && in_array( $primary_category_id, array_map( 'intval', $post_cats ), true ) ) {
				$primary_for_dispatcher = $primary_category_id;
			}
		} else {
			$primary_for_dispatcher = 0;
		}
	}

	// A present-but-empty field is an explicit clear, not an omission. The
	// backend omits what it does not want changed, so the two cases are
	// distinguishable here and must stay distinguishable.
	$clear_fields = array();
	if ( '' === $meta_description ) {
		$clear_fields[] = 'meta_description';
	}
	if ( '' === $seo_title ) {
		$clear_fields[] = 'seo_title';
	}
	if ( '' === $focus_keyword ) {
		$clear_fields[] = 'focus_keyword';
	}

	// A clear-only request must not drag the primary category along with it.
	// The dispatcher auto-picks a primary category when it gets null, and this
	// call path did not run at all before, so auto-picking here would be a new
	// side effect on a revert. 0 tells the dispatcher to skip it.
	$has_value = ( ( null !== $meta_description && '' !== $meta_description ) ||
		( null !== $seo_title && '' !== $seo_title ) ||
		( null !== $focus_keyword && '' !== $focus_keyword ) );
	if ( null === $primary_for_dispatcher && ! $has_value && ! empty( $clear_fields ) ) {
		$primary_for_dispatcher = 0;
	}

	if ( null !== $meta_description ||
		null !== $seo_title ||
		null !== $focus_keyword ||
		null !== $primary_for_dispatcher ) {
		$written = saiap_apply_seo_meta(
			$id,
			(string) ( $meta_description ?? '' ),
			(string) ( $focus_keyword ?? '' ),
			$primary_for_dispatcher,
			( null !== $seo_title && '' !== $seo_title ) ? (string) $seo_title : false,
			$clear_fields
		);
		// CP-154: report what the dispatcher actually wrote, not what was asked
		// for. A write that never landed used to come back as updated.
		foreach ( array( 'meta_description', 'seo_title', 'focus_keyword' ) as $field ) {
			if ( ! empty( $written[ $field ] ) ) {
				$updated[] = $field;
			}
		}
		// Z1: the primary category only when the caller chose one and it read back.
		if ( null !== $primary_for_dispatcher && $primary_for_dispatcher > 0 && ! empty( $written['primary_category'] ) ) {
			$updated[] = 'primary_category';
		}
	}

	// On a site with no SEO plugin, this plugin shows these words itself, field by field, only those the agent wrote just
	// now (api-seo-meta.php). A word stored earlier and never shown stays unshown. Undo says what showed before.
	$render_keys = array(
		'seo_title'        => '_clearpost_seo_render_title',
		'meta_description' => '_clearpost_seo_render_description',
	);
	$asked_render = isset( $input['seo_render'] ) && is_array( $input['seo_render'] ) ? $input['seo_render'] : null;
	foreach ( $render_keys as $field => $key ) {
		if ( is_array( $asked_render ) && array_key_exists( $field, $asked_render ) ) {
			if ( $asked_render[ $field ] ) {
				update_post_meta( $id, $key, 1 );
			} else {
				delete_post_meta( $id, $key );
			}
		} elseif ( in_array( $field, $clear_fields, true ) ) {
			delete_post_meta( $id, $key );
		} elseif ( isset( $written ) && ! empty( $written[ $field ] ) ) {
			update_post_meta( $id, $key, 1 );
		}
	}
	// No save happened, so nothing told a page cache the page changed.
	if ( function_exists( 'saiap_purge_post_cache' ) ) {
		saiap_purge_post_cache( $id );
	}

	$response                   = saiap_read_seo_meta( $id );
	$response['updated_fields'] = $updated;
	return $response;
}

/**
 * Handler: clearpost/bulk-find-replace
 */
function saiap_mcp_bulk_find_replace( $input = array() ) {
	$find      = isset( $input['find'] ) ? (string) $input['find'] : '';
	$replace   = isset( $input['replace'] ) ? (string) $input['replace'] : '';
	$dry_run   = isset( $input['dry_run'] ) ? (bool) $input['dry_run'] : true;
	$status    = isset( $input['status'] ) ? (string) $input['status'] : 'publish';
	$max_posts = isset( $input['max_posts'] ) ? (int) $input['max_posts'] : 200;

	if ( '' === $find ) {
		return new WP_Error( 'invalid_input', __( 'find string is required and must be non-empty', 'clearpost-simple-ai-auto-post' ) );
	}

	$query = new WP_Query(
		array(
			'post_type'      => 'post',
			'post_status'    => ( 'any' === $status ) ? 'any' : $status,
			'posts_per_page' => $max_posts,
			'orderby'        => 'date',
			'order'          => 'DESC',
			's'              => $find,
			'no_found_rows'  => true,
		)
	);

	$matched = array();
	$updated = array();

	foreach ( $query->posts as $p ) {
		if ( false === strpos( $p->post_content, $find ) ) {
			continue; // search picked it up via title/excerpt but not in content
		}
		// Only posts this caller may edit (and, for the agent, only the approved ones).
		if ( is_wp_error( saiap_mcp_require_edit_post( $p->ID ) ) ) {
			continue;
		}

		$count     = substr_count( $p->post_content, $find );
		$matched[] = array(
			'id'      => $p->ID,
			'title'   => $p->post_title,
			'matches' => $count,
		);

		if ( ! $dry_run ) {
			$new_content = str_replace( $find, $replace, $p->post_content );
			$result      = wp_update_post(
				array(
					'ID'           => $p->ID,
					'post_content' => $new_content,
				),
				true
			);
			if ( ! is_wp_error( $result ) ) {
				$updated[] = array(
					'id'       => $p->ID,
					'title'    => $p->post_title,
					'replaced' => $count,
				);
			}
		}
	}

	return array(
		'dry_run'       => $dry_run,
		'find'          => $find,
		'replace'       => $dry_run ? null : $replace,
		'matched_count' => count( $matched ),
		'matched'       => $matched,
		'updated_count' => count( $updated ),
		'updated'       => $updated,
	);
}

/**
 * Handler: clearpost/get-post-performance
 *
 * Calls the premium backend for GSC data tied to this post's permalink path.
 */
function saiap_mcp_get_post_performance( $input = array() ) {
	$id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
	if ( $id <= 0 ) {
		return new WP_Error( 'invalid_input', __( 'post_id is required and must be a positive integer', 'clearpost-simple-ai-auto-post' ) );
	}

	$p = get_post( $id );
	if ( ! $p ) {
		return new WP_Error( 'not_found', __( 'Post not found', 'clearpost-simple-ai-auto-post' ) );
	}

	$permalink = get_permalink( $p->ID );
	$path      = wp_parse_url( $permalink, PHP_URL_PATH );
	if ( ! $path ) {
		return new WP_Error( 'invalid_permalink', __( 'Could not determine post path', 'clearpost-simple-ai-auto-post' ) );
	}

	$license_key = get_option( 'saiap_license_key', '' );
	if ( ! $license_key ) {
		return new WP_Error( 'no_license', __( 'No ClearPost license configured; GSC performance unavailable.', 'clearpost-simple-ai-auto-post' ) );
	}

	if ( ! defined( 'SAIAP_PREMIUM_API_URL' ) || ! function_exists( 'saiap_get_server_host' ) ) {
		return new WP_Error( 'plugin_not_loaded', __( 'ClearPost plugin internals not loaded yet.', 'clearpost-simple-ai-auto-post' ) );
	}

	$domain = saiap_get_server_host();
	$url    = SAIAP_PREMIUM_API_URL . '/api/gsc/post-performance?' . http_build_query(
		array(
			'domain'    => $domain,
			'page_path' => $path,
		)
	);

	$response = wp_remote_get(
		$url,
		array(
			'headers' => array(
				'X-License-Key' => $license_key,
			),
			'timeout' => 15,
		)
	);

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$code = wp_remote_retrieve_response_code( $response );
	if ( $code >= 400 ) {
		return new WP_Error( 'backend_error', sprintf( 'GSC performance backend returned HTTP %d', $code ) );
	}

	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $body ) ) {
		return new WP_Error( 'invalid_response', __( 'Malformed backend response', 'clearpost-simple-ai-auto-post' ) );
	}

	$body['post_id']   = $p->ID;
	$body['page_path'] = $path;
	return $body;
}

/**
 * Handler: clearpost/get-content-calendar
 */
function saiap_mcp_get_content_calendar( $input = array() ) {
	$ctx = saiap_mcp_premium_context();
	if ( is_wp_error( $ctx ) ) {
		return $ctx;
	}

	$query = array(
		'domain'      => $ctx['domain'],
		'license_key' => $ctx['license_key'],
	);
	foreach ( array( 'start_date', 'end_date', 'status' ) as $key ) {
		if ( ! empty( $input[ $key ] ) ) {
			$query[ $key ] = sanitize_text_field( (string) $input[ $key ] );
		}
	}
	if ( ! empty( $input['limit'] ) ) {
		$query['limit'] = max( 1, min( 100, (int) $input['limit'] ) );
	}

	$response = wp_remote_get(
		SAIAP_PREMIUM_API_URL . '/api/seo/calendar?' . http_build_query( $query ),
		array(
			'timeout' => 30,
			'headers' => array( 'Content-Type' => 'application/json' ),
		)
	);

	return saiap_mcp_premium_decode( $response, 'Content calendar' );
}

/**
 * Handler: clearpost/get-keywords
 */
function saiap_mcp_get_keywords( $input = array() ) {
	$ctx = saiap_mcp_premium_context();
	if ( is_wp_error( $ctx ) ) {
		return $ctx;
	}

	$query = array(
		'domain'      => $ctx['domain'],
		'license_key' => $ctx['license_key'],
	);
	if ( isset( $input['tracked'] ) ) {
		$query['tracked'] = $input['tracked'] ? 'true' : 'false';
	}

	$response = wp_remote_get(
		SAIAP_PREMIUM_API_URL . '/api/seo/keywords?' . http_build_query( $query ),
		array(
			'timeout' => 30,
			'headers' => array( 'Content-Type' => 'application/json' ),
		)
	);

	return saiap_mcp_premium_decode( $response, 'Keywords' );
}

/**
 * Handler: clearpost/get-site-metrics
 */
function saiap_mcp_get_site_metrics( $input = array() ) {
	$ctx = saiap_mcp_premium_context();
	if ( is_wp_error( $ctx ) ) {
		return $ctx;
	}

	$days = isset( $input['days'] ) ? max( 1, min( 90, (int) $input['days'] ) ) : 28;

	$status_response = wp_remote_get(
		SAIAP_PREMIUM_API_URL . '/api/gsc/status?' . http_build_query( array( 'domain' => $ctx['domain'] ) ),
		array(
			'timeout' => 15,
			'headers' => array( 'X-License-Key' => $ctx['license_key'] ),
		)
	);

	$status = saiap_mcp_premium_decode( $status_response, 'GSC status' );
	if ( is_wp_error( $status ) ) {
		return $status;
	}

	if ( empty( $status['connected'] ) ) {
		return array(
			'connected' => false,
			'message'   => __( 'Google Search Console is not connected for this site. Connect it from the ClearPost dashboard to see search metrics.', 'clearpost-simple-ai-auto-post' ),
		);
	}

	$chart_response = wp_remote_get(
		SAIAP_PREMIUM_API_URL . '/api/gsc/chart?' . http_build_query(
			array(
				'domain' => $ctx['domain'],
				'days'   => $days,
			)
		),
		array(
			'timeout' => 15,
			'headers' => array( 'X-License-Key' => $ctx['license_key'] ),
		)
	);

	$chart = saiap_mcp_premium_decode( $chart_response, 'GSC chart' );
	if ( is_wp_error( $chart ) ) {
		return $chart;
	}

	$chart['connected'] = true;
	$chart['days']      = $days;
	return $chart;
}

/**
 * Handler: clearpost/get-strategy-context
 */
function saiap_mcp_get_strategy_context( $input = array() ) {
	$ctx = saiap_mcp_premium_context();
	if ( is_wp_error( $ctx ) ) {
		return $ctx;
	}

	$custom_context = (string) get_option( 'saiap_custom_site_context', '' );

	$cached = get_transient( 'saiap_site_context_data' );
	if ( $cached ) {
		return array(
			'context'        => $cached,
			'custom_context' => $custom_context,
			'from_cache'     => true,
		);
	}

	$response = wp_remote_post(
		SAIAP_PREMIUM_API_URL . '/api/context',
		array(
			'timeout' => 30,
			'headers' => array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'    => wp_json_encode(
				array(
					'license_key' => $ctx['license_key'],
					'domain'      => $ctx['domain'],
				)
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$code = wp_remote_retrieve_response_code( $response );
	$body = json_decode( wp_remote_retrieve_body( $response ), true );

	// First-time sites have no context yet; that's a valid answer, not an error.
	if ( 404 === $code && is_array( $body ) && isset( $body['code'] ) && 'NO_CONTEXT' === $body['code'] ) {
		return array(
			'context'        => null,
			'custom_context' => $custom_context,
			'from_cache'     => false,
			'message'        => __( 'No site context has been generated yet. Generate it from the ClearPost Site Context tab.', 'clearpost-simple-ai-auto-post' ),
		);
	}

	if ( $code >= 400 || ! is_array( $body ) || ! isset( $body['context'] ) ) {
		return new WP_Error( 'backend_error', sprintf( 'Site context backend returned HTTP %d', $code ) );
	}

	set_transient( 'saiap_site_context_data', $body['context'], 24 * HOUR_IN_SECONDS );

	return array(
		'context'        => $body['context'],
		'custom_context' => $custom_context,
		'from_cache'     => false,
	);
}

/**
 * Handler: clearpost/generate-post
 *
 * Uses the same fully server-side pipeline as the daily scheduled generation
 * (saiap_orchestrate_post_creation), so taxonomy, images, and the
 * review-before-publish setting all behave exactly as they do for scheduled posts.
 */
function saiap_mcp_generate_post( $input = array() ) {
	$prompt = isset( $input['prompt'] ) ? trim( (string) $input['prompt'] ) : '';
	if ( '' === $prompt ) {
		return new WP_Error( 'invalid_input', __( 'prompt is required and must be non-empty', 'clearpost-simple-ai-auto-post' ) );
	}

	$ctx = saiap_mcp_premium_context();
	if ( is_wp_error( $ctx ) ) {
		return $ctx;
	}

	if ( ! function_exists( 'saiap_orchestrate_post_creation' ) ) {
		return new WP_Error( 'plugin_not_loaded', __( 'ClearPost generation pipeline not loaded.', 'clearpost-simple-ai-auto-post' ) );
	}

	$provider = get_option( 'saiap_default_provider', 'openai' );
	$model    = function_exists( 'saiap_get_model_for_provider' )
		? saiap_get_model_for_provider( $provider )
		: get_option( "saiap_{$provider}_model" );

	$post_type = isset( $input['post_type'] ) ? sanitize_key( (string) $input['post_type'] ) : '';
	if ( ! in_array( $post_type, array( 'post', 'page' ), true ) ) {
		$post_type = get_option( 'saiap_post_type', 'post' );
	}

	$status = isset( $input['status'] ) ? sanitize_key( (string) $input['status'] ) : '';
	if ( ! in_array( $status, array( 'draft', 'publish' ), true ) ) {
		$status = '';
	}

	$result = saiap_orchestrate_post_creation(
		array(
			'prompt'        => $prompt,
			'provider'      => $provider,
			'model'         => $model,
			'post_type'     => $post_type,
			'status'        => $status,
			'title'         => isset( $input['title'] ) ? sanitize_text_field( (string) $input['title'] ) : '',
			'custom_fields' => array(),
			'content_brief' => isset( $input['content_brief'] ) ? sanitize_textarea_field( (string) $input['content_brief'] ) : '',
		)
	);

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$post_id = isset( $result['post_id'] ) ? (int) $result['post_id'] : 0;

	return array(
		'post_id'     => $post_id,
		'title'       => $post_id ? get_the_title( $post_id ) : '',
		'post_status' => isset( $result['post_status'] ) ? (string) $result['post_status'] : '',
		'permalink'   => $post_id ? get_permalink( $post_id ) : '',
		'edit_url'    => $post_id ? admin_url( 'post.php?post=' . $post_id . '&action=edit' ) : '',
	);
}

/**
 * Handler: clearpost/add-to-calendar
 */
function saiap_mcp_add_to_calendar( $input = array() ) {
	$title         = isset( $input['title'] ) ? sanitize_text_field( (string) $input['title'] ) : '';
	$scheduled_for = isset( $input['scheduled_for'] ) ? sanitize_text_field( (string) $input['scheduled_for'] ) : '';

	if ( '' === $title ) {
		return new WP_Error( 'invalid_input', __( 'title is required and must be non-empty', 'clearpost-simple-ai-auto-post' ) );
	}
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $scheduled_for ) ) {
		return new WP_Error( 'invalid_input', __( 'scheduled_for is required and must be a YYYY-MM-DD date', 'clearpost-simple-ai-auto-post' ) );
	}

	$ctx = saiap_mcp_premium_context();
	if ( is_wp_error( $ctx ) ) {
		return $ctx;
	}

	$prompt = isset( $input['prompt'] ) ? trim( (string) $input['prompt'] ) : '';
	if ( '' === $prompt ) {
		/* translators: %s: post title */
		$prompt = sprintf( 'Write a comprehensive, SEO-optimized blog post titled "%s".', $title );
	}

	$response = wp_remote_post(
		SAIAP_PREMIUM_API_URL . '/api/seo/calendar',
		array(
			'timeout' => 30,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode(
				array(
					'domain'        => $ctx['domain'],
					'license_key'   => $ctx['license_key'],
					'title'         => $title,
					'prompt'        => $prompt,
					'content_brief' => isset( $input['content_brief'] ) ? sanitize_textarea_field( (string) $input['content_brief'] ) : '',
					'scheduled_for' => $scheduled_for,
				)
			),
		)
	);

	return saiap_mcp_premium_decode( $response, 'Content calendar' );
}

/**
 * Handler: clearpost/set-keyword-tracking
 */
function saiap_mcp_set_keyword_tracking( $input = array() ) {
	$keyword    = isset( $input['keyword'] ) ? trim( sanitize_text_field( (string) $input['keyword'] ) ) : '';
	$keyword_id = isset( $input['keyword_id'] ) ? trim( sanitize_text_field( (string) $input['keyword_id'] ) ) : '';
	$enabled    = isset( $input['enabled'] ) ? (bool) $input['enabled'] : true;

	if ( '' !== $keyword && '' !== $keyword_id ) {
		return new WP_Error( 'invalid_input', __( 'Provide either keyword or keyword_id, not both', 'clearpost-simple-ai-auto-post' ) );
	}
	if ( '' === $keyword && '' === $keyword_id ) {
		return new WP_Error( 'invalid_input', __( 'One of keyword or keyword_id is required', 'clearpost-simple-ai-auto-post' ) );
	}

	$ctx = saiap_mcp_premium_context();
	if ( is_wp_error( $ctx ) ) {
		return $ctx;
	}

	if ( '' !== $keyword ) {
		// Add a brand-new keyword and start tracking it.
		$response = wp_remote_post(
			SAIAP_PREMIUM_API_URL . '/api/seo/keywords/track',
			array(
				'timeout' => 30,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'domain'      => $ctx['domain'],
						'license_key' => $ctx['license_key'],
						'is_new'      => true,
						'keyword'     => $keyword,
					)
				),
			)
		);

		return saiap_mcp_premium_decode( $response, 'Keyword tracking' );
	}

	// Toggle tracking on an existing keyword.
	$response = wp_remote_request(
		SAIAP_PREMIUM_API_URL . '/api/seo/keywords/' . rawurlencode( $keyword_id ) . '/tracking',
		array(
			'method'  => 'PUT',
			'timeout' => 30,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode(
				array(
					'domain'      => $ctx['domain'],
					'license_key' => $ctx['license_key'],
					'enabled'     => $enabled,
				)
			),
		)
	);

	return saiap_mcp_premium_decode( $response, 'Keyword tracking' );
}

// -----------------------------------------------------------------------------
// Task 0: plugin version on every MCP call, and capability detection
//
// 191 of 249 installs report no plugin version. The backend cannot tell which
// abilities a site has without asking, and there is no version gate anywhere in
// the tool layer. Two mechanisms, and deliberately no third:
//
//   1. The version rides on every MCP response. tools/call results carry a
//      `_clearpost.plugin_version` key, and every response on the MCP route
//      carries an X-ClearPost-Plugin-Version header, so initialize, tools/list
//      and tools/call all answer the question without a second round trip.
//      initialize reports it a third way already: mcp-server.php passes
//      SAIAP_VERSION as the server version, which lands in serverInfo.version.
//   2. Capability detection is tools/list and nothing else. An ability the site
//      cannot perform is not in that list. Do not add a parallel registry.
// -----------------------------------------------------------------------------

/**
 * The running plugin version, or a floor when the constant is missing.
 *
 * @return string
 */
function saiap_mcp_plugin_version() {
	return defined( 'SAIAP_VERSION' ) ? (string) SAIAP_VERSION : '0.0.0';
}

/**
 * Stamp the plugin version onto every ClearPost tool result.
 *
 * Runs on the adapter's tools/call result filter, so it covers every ability in
 * this file, present and future, without each handler remembering to do it.
 *
 * Only associative arrays are stamped: a list would turn into a JSON object if
 * a string key were added to it, and a non-array result has no envelope.
 *
 * @param mixed  $result    Raw execution result.
 * @param array  $args      Tool arguments (unused).
 * @param string $tool_name Tool name the adapter derived from the ability name.
 * @return mixed
 */
function saiap_mcp_stamp_plugin_version( $result, $args = array(), $tool_name = '' ) {
	if ( is_wp_error( $result ) || ! is_array( $result ) ) {
		return $result;
	}
	if ( 0 !== strpos( (string) $tool_name, 'clearpost' ) ) {
		return $result;
	}
	// A list (sequential integer keys) must stay a JSON array.
	if ( ! empty( $result ) && array_values( $result ) === $result ) {
		return $result;
	}

	$result['_clearpost'] = array(
		'plugin_version' => saiap_mcp_plugin_version(),
		'ability'        => (string) $tool_name,
	);

	return $result;
}
add_filter( 'mcp_adapter_tool_call_result', 'saiap_mcp_stamp_plugin_version', 10, 3 );

/**
 * Put the plugin version on every HTTP response served from the MCP route.
 *
 * tools/list carries no body we own, so the header is the only place the
 * version can ride on a capability probe.
 *
 * @param WP_HTTP_Response $response Response object.
 * @param WP_REST_Server   $server   Server instance (unused).
 * @param WP_REST_Request  $request  Request object.
 * @return WP_HTTP_Response
 */
function saiap_mcp_add_version_header( $response, $server = null, $request = null ) {
	if ( ! ( $response instanceof WP_HTTP_Response ) || ! ( $request instanceof WP_REST_Request ) ) {
		return $response;
	}
	if ( 0 !== strpos( (string) $request->get_route(), '/clearpost/mcp' ) ) {
		return $response;
	}
	$response->header( 'X-ClearPost-Plugin-Version', saiap_mcp_plugin_version() );
	return $response;
}
add_filter( 'rest_post_dispatch', 'saiap_mcp_add_version_header', 10, 3 );

// -----------------------------------------------------------------------------
// URL resolution and media abilities
//
// Registered on their own hook rather than inside saiap_register_mcp_abilities()
// so the block stays self-contained.
// -----------------------------------------------------------------------------

/**
 * Permission callback for the media abilities.
 *
 * Sideloading writes to the uploads directory, so the logged-in path needs
 * upload_files rather than edit_posts. The Bearer path is the license key,
 * which already maps to an administrator.
 *
 * @return bool
 */
function saiap_mcp_can_upload_media() {
	return saiap_mcp_bearer_authenticated() ? saiap_mcp_bearer_may_write() : current_user_can( 'upload_files' );
}

/**
 * Register the URL lookup and the four media abilities.
 */
function saiap_register_mcp_media_abilities() {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}

	// clearpost/resolve-url
	wp_register_ability(
		'clearpost/resolve-url',
		array(
			'label'               => __( 'Resolve a URL or path to a post ID', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Turns a URL or a path on this site into the numeric post ID, post type, status and canonical permalink. Accepts a full URL ("https://example.com/about/"), a path ("/about/"), or a query-string permalink ("?p=123"). Resolves pages as well as posts, and works for content the site owner wrote, not only content ClearPost delivered. Returns found=false with a reason rather than guessing, because a wrong ID means editing the wrong page. Call this before any ability that takes a post_id when all you have is a URL.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'url' => array(
						'type'        => 'string',
						'description' => 'Full URL, path, or query-string permalink (e.g. "https://example.com/about/", "/about/", "?p=123"). A WordPress install in a subdirectory is handled with or without its directory prefix.',
					),
				),
				'required'             => array( 'url' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'found, and on success post_id, post_type, status, permalink, title, slug, matched_by and resolved_url. On failure, reason plus every URL tried.',
			),
			'execute_callback'    => 'saiap_mcp_resolve_url',
			'permission_callback' => 'saiap_mcp_can_read_posts',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// clearpost/upload-media
	wp_register_ability(
		'clearpost/upload-media',
		array(
			'label'               => __( 'Upload an image into the media library', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Downloads an image from a URL into this site media library and returns the attachment ID. The file is always copied to this site (sideloaded), never hotlinked, so the external URL never reaches a page. Optionally sets alt text and attaches the image to a post. Use the returned attachment_id with set-featured-image or insert-image.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'url'             => array(
						'type'        => 'string',
						'description' => 'http(s) URL of the image to copy into the media library.',
					),
					'alt_text'        => array(
						'type'        => 'string',
						'description' => 'Alt text to store on the attachment. Optional.',
					),
					'post_id'         => array(
						'type'        => 'integer',
						'description' => 'Post to attach the image to. Optional; omit for an unattached library item.',
					),
					'source_page_url' => array(
						'type'        => 'string',
						'description' => 'Page the image came from, stored for attribution. Optional.',
					),
					'source_title'    => array(
						'type'        => 'string',
						'description' => 'Title of the source, stored for attribution. Optional.',
					),
				),
				'required'             => array( 'url' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'attachment_id, attachment_url, mime_type, alt_text, post_id and verified, read back from the media library.',
			),
			'execute_callback'    => 'saiap_mcp_upload_media',
			'permission_callback' => 'saiap_mcp_can_upload_media',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// clearpost/set-featured-image
	wp_register_ability(
		'clearpost/set-featured-image',
		array(
			'label'               => __( 'Set the featured image on a post', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Sets the featured image of a post or page. Pass attachment_id for an image already in the media library, or url to copy an external image into the library first. An external URL is always sideloaded, never hotlinked. The thumbnail is read back from the post afterwards, so verified=true means the change really landed.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'post_id'       => array(
						'type'        => 'integer',
						'description' => 'Post or page to set the featured image on.',
					),
					'attachment_id' => array(
						'type'        => 'integer',
						'description' => 'Attachment already in the media library. Required unless url is given.',
					),
					'url'           => array(
						'type'        => 'string',
						'description' => 'http(s) URL of an image to sideload and then set. Required unless attachment_id is given.',
					),
					'alt_text'      => array(
						'type'        => 'string',
						'description' => 'Alt text to store on the attachment. Optional.',
					),
				),
				'required'             => array( 'post_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'post_id, attachment_id, attachment_url, alt_text, updated_fields and verified.',
			),
			'execute_callback'    => 'saiap_mcp_set_featured_image',
			'permission_callback' => 'saiap_mcp_can_upload_media',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// clearpost/set-alt-text
	wp_register_ability(
		'clearpost/set-alt-text',
		array(
			'label'               => __( 'Set alt text on an image', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Writes the alt text of a media library image, the _wp_attachment_image_alt value that WordPress and every screen reader read. Pass attachment_id, or pass post_id to target that post featured image. An empty alt_text clears it, which is the correct value for a purely decorative image. The value is read back after the write, so updated=true means it landed.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'attachment_id' => array(
						'type'        => 'integer',
						'description' => 'Attachment to set alt text on. Required unless post_id is given.',
					),
					'post_id'       => array(
						'type'        => 'integer',
						'description' => 'Set alt text on this post featured image. Ignored when attachment_id is given.',
					),
					'alt_text'      => array(
						'type'        => 'string',
						'description' => 'The alt text. An empty string clears it.',
					),
				),
				'required'             => array( 'alt_text' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'attachment_id, alt_text as stored, updated (read back) and updated_fields.',
			),
			'execute_callback'    => 'saiap_mcp_set_alt_text',
			'permission_callback' => 'saiap_mcp_can_upload_media',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	// clearpost/insert-image
	wp_register_ability(
		'clearpost/insert-image',
		array(
			'label'               => __( 'Insert an image into post content', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Places an image that is already in this site media library into a post content as a core/image block. Takes an attachment_id only, never a URL, so an externally hosted image can never reach post content: upload it with upload-media first. Position is one of top, bottom, after_heading, after_first_paragraph or end_of_section; the last three need after_heading = { level, occurrence }. The saved content is read back to confirm the block landed.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'post_id'       => array(
						'type'        => 'integer',
						'description' => 'Post or page to insert the image into.',
					),
					'attachment_id' => array(
						'type'        => 'integer',
						'description' => 'Attachment already in this site media library. Use upload-media to create one.',
					),
					'position'      => array(
						'type'        => 'string',
						'enum'        => array( 'top', 'bottom', 'after_heading', 'after_first_paragraph', 'end_of_section' ),
						'default'     => 'bottom',
						'description' => 'Where to place the block. after_heading, after_first_paragraph and end_of_section are relative to the heading named in after_heading.',
					),
					'after_heading' => array(
						'type'                 => 'object',
						'properties'           => array(
							'level'      => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'maximum'     => 6,
								'description' => 'Heading level, e.g. 2 for an H2.',
							),
							'occurrence' => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'description' => 'Which heading of that level, counting from 1.',
							),
						),
						'required'             => array( 'level', 'occurrence' ),
						'additionalProperties' => false,
						'description'          => 'Heading to position against. Required unless position is top or bottom.',
					),
					'alt_text'      => array(
						'type'        => 'string',
						'description' => 'Alt text for the image. Written to the attachment too. Optional.',
					),
					'size_slug'     => array(
						'type'        => 'string',
						'default'     => 'large',
						'description' => 'WordPress image size slug to render, e.g. large, medium, full.',
					),
				),
				'required'             => array( 'post_id', 'attachment_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'post_id, attachment_id, attachment_url, position, inserted (read back from the saved content) and updated_fields.',
			),
			'execute_callback'    => 'saiap_mcp_insert_image',
			'permission_callback' => 'saiap_mcp_can_upload_media',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);
}
add_action( 'wp_abilities_api_init', 'saiap_register_mcp_media_abilities' );

// -----------------------------------------------------------------------------
// Handler: clearpost/resolve-url
//
// The Site Agent decides on a page by its path. Every executor needs a numeric
// post_id, and the backend only holds IDs for pages it delivered itself, so
// without this the agent cannot touch a single page the customer wrote.
// -----------------------------------------------------------------------------

/**
 * Handler: clearpost/resolve-url
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function saiap_mcp_resolve_url( $input = array() ) {
	$raw = isset( $input['url'] ) ? trim( (string) $input['url'] ) : '';
	if ( '' === $raw ) {
		return new WP_Error( 'invalid_input', __( 'url is required and must be a non-empty string', 'clearpost-simple-ai-auto-post' ) );
	}

	$is_absolute = (bool) preg_match( '#^https?://#i', $raw );
	$input_kind  = $is_absolute ? 'url' : 'path';

	$base = array(
		'input'      => $raw,
		'input_kind' => $input_kind,
	);

	if ( $is_absolute ) {
		$host      = strtolower( (string) wp_parse_url( $raw, PHP_URL_HOST ) );
		$own_hosts = array(
			strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ),
		);
		if ( $host && ! in_array( $host, $own_hosts, true ) ) {
			return array_merge(
				$base,
				array(
					'found'    => false,
					'reason'   => 'foreign_host',
					'message'  => sprintf(
						/* translators: 1: host in the URL, 2: this site's host */
						__( 'That URL points at %1$s, and this site is %2$s. Nothing here can be resolved from it.', 'clearpost-simple-ai-auto-post' ),
						$host,
						$own_hosts[0]
					),
					'site_url' => home_url( '/' ),
					'tried'    => array(),
				)
			);
		}
	}

	$candidates = saiap_mcp_url_candidates( $raw );
	$ambiguous  = null;

	foreach ( $candidates as $candidate ) {
		$hit = saiap_mcp_match_url_to_post( $candidate );
		if ( is_array( $hit ) && isset( $hit['ambiguous'] ) ) {
			$ambiguous = $hit;
			continue;
		}
		if ( ! is_array( $hit ) ) {
			continue;
		}

		$post = $hit['post'];
		return array_merge(
			$base,
			array(
				'found'        => true,
				'post_id'      => (int) $post->ID,
				'post_type'    => (string) $post->post_type,
				'status'       => (string) $post->post_status,
				'title'        => (string) $post->post_title,
				'slug'         => (string) $post->post_name,
				'permalink'    => (string) get_permalink( $post->ID ),
				'matched_by'   => (string) $hit['matched_by'],
				'resolved_url' => (string) $candidate,
				'tried'        => $candidates,
			)
		);
	}

	if ( $ambiguous ) {
		return array_merge(
			$base,
			array(
				'found'      => false,
				'reason'     => 'ambiguous_slug',
				'message'    => __( 'More than one post or page has that slug, so the ID cannot be chosen without guessing. Pass a full path, or a ?p=<id> URL.', 'clearpost-simple-ai-auto-post' ),
				'candidates' => $ambiguous['candidates'],
				'tried'      => $candidates,
			)
		);
	}

	return array_merge(
		$base,
		array(
			'found'   => false,
			'reason'  => 'not_found',
			'message' => __( 'No post or page on this site resolves to that URL.', 'clearpost-simple-ai-auto-post' ),
			'tried'   => $candidates,
		)
	);
}

/**
 * Build the absolute URLs worth trying for a caller-supplied URL or path.
 *
 * Two things make this more than a concatenation:
 *
 *  - WordPress can live in a subdirectory ("/wp"). The agent may send the path
 *    with the prefix or without it, and only one of the two hits. Both are
 *    tried, and the "WordPress in its own directory" case where site_url and
 *    home_url differ is covered by stripping either prefix.
 *  - The query string has to survive, because "?p=123" is the whole address on
 *    183 of 881 delivered posts.
 *
 * @param string $raw Caller-supplied URL or path.
 * @return string[] Absolute URLs, most likely first, de-duplicated.
 */
function saiap_mcp_url_candidates( $raw ) {
	$parts = wp_parse_url( $raw );
	$parts = is_array( $parts ) ? $parts : array();
	$path  = isset( $parts['path'] ) ? (string) $parts['path'] : '';
	$query = isset( $parts['query'] ) ? (string) $parts['query'] : '';

	$path = '/' . ltrim( $path, '/' );

	$prefixes = array();
	foreach ( array( home_url(), site_url() ) as $base_url ) {
		$prefix = trim( (string) wp_parse_url( $base_url, PHP_URL_PATH ), '/' );
		if ( '' !== $prefix ) {
			$prefixes[] = '/' . $prefix;
		}
	}
	$prefixes = array_values( array_unique( $prefixes ) );

	// Paths are expressed relative to home_url(), which re-adds the install
	// prefix itself. So the job here is to strip a prefix the caller included.
	$paths = array( $path );
	foreach ( $prefixes as $prefix ) {
		if ( $path === $prefix ) {
			$paths[] = '/';
		} elseif ( 0 === strpos( $path, $prefix . '/' ) ) {
			$paths[] = '/' . ltrim( substr( $path, strlen( $prefix ) ), '/' );
		}
	}

	$urls = array();
	if ( preg_match( '#^https?://#i', $raw ) ) {
		$urls[] = $raw;
	}
	foreach ( array_unique( $paths ) as $candidate_path ) {
		$url = home_url( $candidate_path );
		if ( '' !== $query ) {
			$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . $query;
		}
		$urls[] = $url;
	}

	return array_values( array_unique( $urls ) );
}

/**
 * Try to match one absolute URL to a post.
 *
 * Order matters. The query-string form is checked first because
 * url_to_postid() handles it but a pretty-permalink site can also have a page
 * whose path collides; the explicit ID is never ambiguous. url_to_postid()
 * comes next, and the slug lookup last, because url_to_postid() fails on some
 * permalink structures and on anything that is not published.
 *
 * @param string $url Absolute URL on this site.
 * @return array|null array( 'post' => WP_Post, 'matched_by' => string ), or
 *                    array( 'ambiguous' => true, 'candidates' => array ), or null.
 */
function saiap_mcp_match_url_to_post( $url ) {
	$query_string = (string) wp_parse_url( $url, PHP_URL_QUERY );
	if ( '' !== $query_string ) {
		$args = array();
		parse_str( $query_string, $args );
		foreach ( array( 'p', 'page_id', 'attachment_id' ) as $key ) {
			if ( ! isset( $args[ $key ] ) || ! is_scalar( $args[ $key ] ) ) {
				continue;
			}
			$id = (int) $args[ $key ];
			if ( $id <= 0 ) {
				continue;
			}
			$post = get_post( $id );
			if ( $post ) {
				return array(
					'post'       => $post,
					'matched_by' => 'query_param',
				);
			}
		}
	}

	$id = url_to_postid( $url );
	if ( $id > 0 ) {
		$post = get_post( $id );
		if ( $post ) {
			return array(
				'post'       => $post,
				'matched_by' => 'url_to_postid',
			);
		}
	}

	$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
	$home = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
	if ( '' !== $home && 0 === strpos( $path, $home . '/' ) ) {
		$path = ltrim( substr( $path, strlen( $home ) ), '/' );
	} elseif ( '' !== $home && $path === $home ) {
		$path = '';
	}

	if ( '' === $path ) {
		$front = (int) get_option( 'page_on_front' );
		if ( $front > 0 ) {
			$post = get_post( $front );
			if ( $post ) {
				return array(
					'post'       => $post,
					'matched_by' => 'front_page',
				);
			}
		}
		return null;
	}

	$by_path = get_page_by_path( $path, OBJECT, array( 'page', 'post' ) );
	if ( $by_path instanceof WP_Post ) {
		return array(
			'post'       => $by_path,
			'matched_by' => 'page_by_path',
		);
	}

	// Last resort: the final segment as a slug. Covers drafts and permalink
	// structures with a date or category prefix that get_page_by_path misses.
	$segments = explode( '/', $path );
	$slug     = sanitize_title( (string) end( $segments ) );
	if ( '' === $slug ) {
		return null;
	}

	$matches = get_posts(
		array(
			'name'             => $slug,
			'post_type'        => array( 'post', 'page' ),
			'post_status'      => 'any',
			'numberposts'      => 5,
			'suppress_filters' => false,
		)
	);

	if ( 1 === count( $matches ) ) {
		return array(
			'post'       => $matches[0],
			'matched_by' => 'post_name',
		);
	}

	if ( count( $matches ) > 1 ) {
		$candidates = array();
		foreach ( $matches as $match ) {
			$candidates[] = array(
				'post_id'   => (int) $match->ID,
				'post_type' => (string) $match->post_type,
				'status'    => (string) $match->post_status,
				'title'     => (string) $match->post_title,
				'permalink' => (string) get_permalink( $match->ID ),
			);
		}
		return array(
			'ambiguous'  => true,
			'candidates' => $candidates,
		);
	}

	return null;
}

// -----------------------------------------------------------------------------
// Media handlers
//
// Every one of these sideloads. Roadmap row 27: the model once wrote a raw
// <img> with an external src and wp_kses_post() accepted it. No handler below
// ever puts a URL it was given into post content.
// -----------------------------------------------------------------------------

/**
 * Whether a URL is a plain http(s) address we are willing to sideload.
 *
 * @param string $url URL.
 * @return bool
 */
function saiap_mcp_is_sideloadable_url( $url ) {
	return (bool) preg_match( '#^https?://#i', (string) $url );
}

/**
 * Whether an HTML fragment references an image hosted somewhere other than this site.
 *
 * The last guard before content is saved. An attachment-built block can never
 * trip it; the check exists so that stays true if the block builder changes.
 *
 * @param string $html HTML fragment.
 * @return bool
 */
function saiap_mcp_html_has_external_image( $html ) {
	if ( ! is_string( $html ) || false === stripos( $html, '<img' ) ) {
		return false;
	}
	if ( ! preg_match_all( '/<img\b[^>]*?\bsrc=["\']([^"\']+)["\']/i', $html, $matches ) ) {
		return false;
	}

	$home_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	foreach ( $matches[1] as $src ) {
		if ( ! preg_match( '#^https?://#i', $src ) ) {
			continue; // Relative, so same host by definition.
		}
		$host = strtolower( (string) wp_parse_url( $src, PHP_URL_HOST ) );
		if ( $host && $host !== $home_host ) {
			return true;
		}
	}

	return false;
}

/**
 * Handler: clearpost/upload-media
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function saiap_mcp_upload_media( $input = array() ) {
	$url = isset( $input['url'] ) ? trim( (string) $input['url'] ) : '';
	if ( ! saiap_mcp_is_sideloadable_url( $url ) ) {
		return new WP_Error( 'invalid_input', __( 'url is required and must be an http or https address', 'clearpost-simple-ai-auto-post' ) );
	}

	$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
	if ( $post_id > 0 ) {
		if ( ! get_post( $post_id ) ) {
			return new WP_Error( 'not_found', __( 'Post not found', 'clearpost-simple-ai-auto-post' ) );
		}
		// The attachment is parented to this post, so the caller has to be able
		// to edit it. upload_files alone is not that permission.
		$allowed = saiap_mcp_require_edit_post( $post_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
	}

	$alt = isset( $input['alt_text'] ) ? sanitize_text_field( (string) $input['alt_text'] ) : '';

	if ( ! function_exists( 'saiap_create_image_attachment_from_url' ) ) {
		return new WP_Error( 'plugin_not_loaded', __( 'Image handling not loaded.', 'clearpost-simple-ai-auto-post' ) );
	}

	$attrib = array(
		'sourcePageUrl' => isset( $input['source_page_url'] ) ? (string) $input['source_page_url'] : '',
		'title'         => isset( $input['source_title'] ) ? (string) $input['source_title'] : '',
	);

	$attach_id = saiap_create_image_attachment_from_url( $post_id, $url, $alt, $attrib );
	if ( is_wp_error( $attach_id ) ) {
		return $attach_id;
	}

	return saiap_mcp_attachment_payload( (int) $attach_id );
}

/**
 * Read an attachment back from the media library.
 *
 * Every media handler returns through here, so the response describes what is
 * stored rather than what was asked for.
 *
 * @param int $attach_id Attachment ID.
 * @return array|WP_Error
 */
function saiap_mcp_attachment_payload( $attach_id ) {
	$attach_id  = (int) $attach_id;
	$attachment = $attach_id > 0 ? get_post( $attach_id ) : null;
	if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
		return new WP_Error( 'sideload_failed', __( 'The upload reported success but no attachment exists.', 'clearpost-simple-ai-auto-post' ) );
	}

	$attachment_url = wp_get_attachment_url( $attach_id );

	return array(
		'attachment_id'  => $attach_id,
		'attachment_url' => $attachment_url ? $attachment_url : '',
		'mime_type'      => (string) $attachment->post_mime_type,
		'alt_text'       => (string) get_post_meta( $attach_id, '_wp_attachment_image_alt', true ),
		'post_id'        => (int) $attachment->post_parent,
		'is_image'       => (bool) wp_attachment_is_image( $attach_id ),
		'verified'       => (bool) $attachment_url,
	);
}

/**
 * Handler: clearpost/set-featured-image
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function saiap_mcp_set_featured_image( $input = array() ) {
	$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
	if ( $post_id <= 0 ) {
		return new WP_Error( 'invalid_input', __( 'post_id is required and must be a positive integer', 'clearpost-simple-ai-auto-post' ) );
	}
	if ( ! get_post( $post_id ) ) {
		return new WP_Error( 'not_found', __( 'Post not found', 'clearpost-simple-ai-auto-post' ) );
	}
	// This writes the thumbnail of $post_id. upload_files says nothing about
	// whether this caller may edit that particular post.
	$allowed = saiap_mcp_require_edit_post( $post_id );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}

	$attachment_id = isset( $input['attachment_id'] ) ? (int) $input['attachment_id'] : 0;
	$url           = isset( $input['url'] ) ? trim( (string) $input['url'] ) : '';
	$alt           = isset( $input['alt_text'] ) ? sanitize_text_field( (string) $input['alt_text'] ) : null;

	if ( $attachment_id <= 0 && '' === $url ) {
		return new WP_Error( 'invalid_input', __( 'One of attachment_id or url is required', 'clearpost-simple-ai-auto-post' ) );
	}

	$updated_fields = array();

	if ( $attachment_id <= 0 ) {
		if ( ! saiap_mcp_is_sideloadable_url( $url ) ) {
			return new WP_Error( 'invalid_input', __( 'url must be an http or https address', 'clearpost-simple-ai-auto-post' ) );
		}
		if ( ! function_exists( 'saiap_set_featured_image_from_url' ) ) {
			return new WP_Error( 'plugin_not_loaded', __( 'Image handling not loaded.', 'clearpost-simple-ai-auto-post' ) );
		}
		$attachment_id = saiap_set_featured_image_from_url( $post_id, $url, null === $alt ? '' : $alt );
		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}
		$attachment_id = (int) $attachment_id;
		if ( null !== $alt && '' !== $alt && (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) === $alt ) {
			$updated_fields[] = 'alt_text';
		}
	} else {
		$attachment = get_post( $attachment_id );
		if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
			return new WP_Error( 'not_found', __( 'Attachment not found', 'clearpost-simple-ai-auto-post' ) );
		}
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return new WP_Error( 'invalid_input', __( 'That attachment is not an image', 'clearpost-simple-ai-auto-post' ) );
		}
		set_post_thumbnail( $post_id, $attachment_id );
		if ( null !== $alt ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );
			if ( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) === $alt ) {
				$updated_fields[] = 'alt_text';
			}
		}
	}

	// Read the thumbnail back off the post. set_post_thumbnail() returning
	// truthy is not the same as the post carrying the ID.
	$stored   = (int) get_post_thumbnail_id( $post_id );
	$verified = ( $stored === $attachment_id && $attachment_id > 0 );
	if ( $verified ) {
		$updated_fields[] = 'featured_image';
	}

	$payload = saiap_mcp_attachment_payload( $attachment_id );
	if ( is_wp_error( $payload ) ) {
		return $payload;
	}

	return array_merge(
		$payload,
		array(
			'post_id'        => $post_id,
			'updated_fields' => array_values( array_unique( $updated_fields ) ),
			'verified'       => $verified,
		)
	);
}

/**
 * Handler: clearpost/set-alt-text
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function saiap_mcp_set_alt_text( $input = array() ) {
	if ( ! array_key_exists( 'alt_text', $input ) ) {
		return new WP_Error( 'invalid_input', __( 'alt_text is required. Pass an empty string to clear it.', 'clearpost-simple-ai-auto-post' ) );
	}
	$alt = sanitize_text_field( (string) $input['alt_text'] );

	$attachment_id = isset( $input['attachment_id'] ) ? (int) $input['attachment_id'] : 0;
	$post_id       = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
	$via_post      = false;

	if ( $attachment_id <= 0 && $post_id > 0 ) {
		$via_post = true;
		if ( ! get_post( $post_id ) ) {
			return new WP_Error( 'not_found', __( 'Post not found', 'clearpost-simple-ai-auto-post' ) );
		}
		$allowed = saiap_mcp_require_edit_post( $post_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$attachment_id = (int) get_post_thumbnail_id( $post_id );
		if ( $attachment_id <= 0 ) {
			return new WP_Error( 'no_featured_image', __( 'That post has no featured image to set alt text on.', 'clearpost-simple-ai-auto-post' ) );
		}
	}

	if ( $attachment_id <= 0 ) {
		return new WP_Error( 'invalid_input', __( 'One of attachment_id or post_id is required', 'clearpost-simple-ai-auto-post' ) );
	}

	$attachment = get_post( $attachment_id );
	if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
		return new WP_Error( 'not_found', __( 'Attachment not found', 'clearpost-simple-ai-auto-post' ) );
	}
	// The attachment is the object this writes to, so it is the object that
	// has to be gated. An attachment is a post, and edit_post maps for it.
	// The license key reached this through the post, which passed its gate (and the agent's scope names the post, not
	// its image); a signed-in user still needs the attachment itself.
	$allowed = ( $via_post && saiap_mcp_bearer_authenticated() ) ? true : saiap_mcp_require_edit_post( $attachment_id );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}

	if ( '' === $alt ) {
		delete_post_meta( $attachment_id, '_wp_attachment_image_alt' );
	} else {
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );
	}

	// CP-154 shape: build updated_fields from a read-back, never from the
	// input. update_post_meta() returns false both for a failed write and for
	// a value that was already identical, so it cannot answer this.
	$stored  = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
	$updated = ( $stored === $alt );

	$payload = saiap_mcp_attachment_payload( $attachment_id );
	if ( is_wp_error( $payload ) ) {
		return $payload;
	}

	return array_merge(
		$payload,
		array(
			'updated'        => $updated,
			'updated_fields' => $updated ? array( 'alt_text' ) : array(),
			'verified'       => $updated,
		)
	);
}

/**
 * Handler: clearpost/insert-image
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function saiap_mcp_insert_image( $input = array() ) {
	$post_id       = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
	$attachment_id = isset( $input['attachment_id'] ) ? (int) $input['attachment_id'] : 0;

	if ( $post_id <= 0 || $attachment_id <= 0 ) {
		return new WP_Error( 'invalid_input', __( 'post_id and attachment_id are both required and must be positive integers', 'clearpost-simple-ai-auto-post' ) );
	}

	$post = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error( 'not_found', __( 'Post not found', 'clearpost-simple-ai-auto-post' ) );
	}
	// This rewrites post_content. upload_files is not permission to do that to
	// a post this caller cannot edit.
	$allowed = saiap_mcp_require_edit_post( $post_id );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}

	$attachment = get_post( $attachment_id );
	if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
		return new WP_Error( 'not_found', __( 'Attachment not found. Upload the image with clearpost/upload-media first.', 'clearpost-simple-ai-auto-post' ) );
	}
	if ( ! wp_attachment_is_image( $attachment_id ) ) {
		return new WP_Error( 'invalid_input', __( 'That attachment is not an image', 'clearpost-simple-ai-auto-post' ) );
	}

	$position   = isset( $input['position'] ) ? sanitize_key( (string) $input['position'] ) : 'bottom';
	$allowed    = array( 'top', 'bottom', 'after_heading', 'after_first_paragraph', 'end_of_section' );
	if ( ! in_array( $position, $allowed, true ) ) {
		/* translators: %s: comma-separated list of allowed positions */
		return new WP_Error( 'invalid_input', sprintf( __( 'position must be one of: %s', 'clearpost-simple-ai-auto-post' ), implode( ', ', $allowed ) ) );
	}

	$alt       = isset( $input['alt_text'] ) ? sanitize_text_field( (string) $input['alt_text'] ) : '';
	$size_slug = isset( $input['size_slug'] ) ? sanitize_key( (string) $input['size_slug'] ) : 'large';
	if ( '' === $size_slug ) {
		$size_slug = 'large';
	}

	if ( ! function_exists( 'saiap_build_core_image_block_html' ) || ! function_exists( 'saiap_insert_block_by_selector' ) ) {
		return new WP_Error( 'plugin_not_loaded', __( 'Image handling not loaded.', 'clearpost-simple-ai-auto-post' ) );
	}

	$block_html = saiap_build_core_image_block_html( $attachment_id, $alt, $size_slug );
	if ( '' === $block_html ) {
		return new WP_Error( 'block_build_failed', __( 'Could not build an image block for that attachment.', 'clearpost-simple-ai-auto-post' ) );
	}

	// Roadmap row 27. The block is built from an attachment, so its src is
	// always local; this refuses to save if that ever stops being true.
	if ( saiap_mcp_html_has_external_image( $block_html ) ) {
		return new WP_Error( 'external_image_blocked', __( 'Refusing to write an externally hosted image into post content. Sideload it with clearpost/upload-media first.', 'clearpost-simple-ai-auto-post' ) );
	}

	$current_content = (string) $post->post_content;

	if ( 'top' === $position || 'bottom' === $position ) {
		$new_content = saiap_mcp_insert_block_at_edge( $current_content, $block_html, $position );
	} else {
		$selector = isset( $input['after_heading'] ) && is_array( $input['after_heading'] ) ? $input['after_heading'] : array();
		if ( ! isset( $selector['level'], $selector['occurrence'] ) ) {
			return new WP_Error( 'invalid_input', __( 'after_heading with level and occurrence is required for that position', 'clearpost-simple-ai-auto-post' ) );
		}
		$selector          = array(
			'level'      => (int) $selector['level'],
			'occurrence' => (int) $selector['occurrence'],
		);
		$internal_position = ( 'after_first_paragraph' === $position ) ? 'after_first_paragraph_in_section' : $position;
		$new_content       = saiap_insert_block_by_selector( $current_content, $selector, $internal_position, $block_html, 1 );
	}

	if ( is_wp_error( $new_content ) ) {
		return $new_content;
	}
	if ( (string) $new_content === $current_content ) {
		return new WP_Error(
			'selector_not_found',
			__( 'Nothing changed. The heading named in after_heading is not in this post content.', 'clearpost-simple-ai-auto-post' )
		);
	}

	$result = wp_update_post(
		array(
			'ID'           => $post_id,
			'post_content' => $new_content,
		),
		true
	);
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	// Read the saved content back. wp_update_post() succeeding is not proof
	// that the block survived whatever filters the site runs on save.
	$saved    = get_post( $post_id );
	$inserted = ( $saved && false !== strpos( (string) $saved->post_content, 'wp-image-' . $attachment_id ) );

	$payload = saiap_mcp_attachment_payload( $attachment_id );
	if ( is_wp_error( $payload ) ) {
		return $payload;
	}

	return array_merge(
		$payload,
		array(
			'post_id'        => $post_id,
			'position'       => $position,
			'inserted'       => $inserted,
			'updated_fields' => $inserted ? array( 'post_content' ) : array(),
			'verified'       => $inserted,
		)
	);
}

/**
 * Put a block at the very start or the very end of block content.
 *
 * Goes through parse_blocks/serialize_blocks rather than string concatenation
 * so classic (unblocked) content round-trips instead of being corrupted.
 *
 * @param string $content    Post content.
 * @param string $block_html Serialized block to insert.
 * @param string $edge       'top' or 'bottom'.
 * @return string
 */
function saiap_mcp_insert_block_at_edge( $content, $block_html, $edge ) {
	$new_blocks = parse_blocks( $block_html );
	if ( empty( $new_blocks ) ) {
		return $content;
	}

	$blocks = parse_blocks( (string) $content );
	if ( ! is_array( $blocks ) ) {
		$blocks = array();
	}

	if ( 'top' === $edge ) {
		array_splice( $blocks, 0, 0, $new_blocks );
	} else {
		array_splice( $blocks, count( $blocks ), 0, $new_blocks );
	}

	return serialize_blocks( $blocks );
}

// =============================================================================
// Taxonomy, redirect and schema abilities.
//
// Registered on their own hook callback, not inside saiap_register_mcp_abilities(),
// so this block stays a self-contained unit at the end of the file.
//
//   - clearpost/audit-taxonomy   (read)   replaces GET  /clearpost/v1/taxonomy/audit
//   - clearpost/merge-terms      (write)  replaces POST /clearpost/v1/taxonomy/merge
//   - clearpost/manage-term      (write)  create / rename / delete one term
//   - clearpost/list-redirects   (read)   our redirects, plus any third-party host
//   - clearpost/set-redirect     (write)  our own redirect table, with a revert
//   - clearpost/set-post-schema  (write)  per-post JSON-LD, stored in post meta
//
// Term ASSIGNMENT is not here. clearpost/update-post already does it via
// saiap_mcp_resolve_term_refs().
// =============================================================================

/**
 * Register the taxonomy, redirect and schema abilities.
 */
function saiap_register_mcp_structure_abilities() {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}

	wp_register_ability(
		'clearpost/audit-taxonomy',
		array(
			'label'               => __( 'Audit taxonomy', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Lists every term in the requested taxonomies with its post count, parent and a few sample post titles. Read this before proposing a merge or a rename, so the proposal names real term IDs.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'taxonomies'         => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'maxItems'    => 10,
						'description' => 'Taxonomy slugs to audit. Defaults to ["category","post_tag"].',
					),
					'sample_post_titles' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'maximum'     => 10,
						'default'     => 3,
						'description' => 'How many sample post titles to return per term. 0 skips the sampling queries entirely and is much faster on large sites.',
					),
					'limit'              => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 2000,
						'default'     => 500,
						'description' => 'Maximum terms returned per taxonomy.',
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'taxonomies: map of taxonomy slug to term list (term_id, name, slug, parent, path, count, sample_post_titles). truncated: taxonomies where the limit was hit. skipped: requested taxonomies that are not registered on this site.',
			),
			'execute_callback'    => 'saiap_mcp_audit_taxonomy',
			'permission_callback' => 'saiap_mcp_can_read_posts',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	wp_register_ability(
		'clearpost/merge-terms',
		array(
			'label'               => __( 'Merge terms into one canonical term', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'DESTRUCTIVE AND IRREVERSIBLE. Moves every post from each source term onto one canonical term, then deletes the source terms. One canonical target per call. Every source is resolved before anything is written, so an ambiguous or missing source refuses the whole call with the site untouched. The result lists the exact post IDs that moved.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'taxonomy'         => array(
						'type'        => 'string',
						'description' => 'Taxonomy slug, e.g. "category" or "post_tag".',
					),
					'canonical'        => array(
						'description' => 'The term to keep. A term name, a "Parent > Child" path, {"id":123} or {"slug":"foo"}. A bare name matching more than one term refuses the call.',
					),
					'merge_from'       => array(
						'type'        => 'array',
						'minItems'    => 1,
						'maxItems'    => 20,
						'description' => 'Terms to empty and delete. Same reference forms as canonical.',
					),
					'create_canonical' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'If the canonical term does not exist and was given as a plain name, create it. A path ("A > B") is never auto-created.',
					),
					'canonical_slug'   => array(
						'type'        => 'string',
						'description' => 'Slug to use only when create_canonical actually creates the term.',
					),
				),
				'required'             => array( 'taxonomy', 'canonical', 'merge_from' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'canonical (term_id, name, slug, path, created), merged[] (one entry per source with posts_moved, moved_post_ids, posts_already_in_canonical, deleted), posts_moved_total, failed_posts, complete. complete is true only when every source term was verified gone and every post read back carrying the canonical term.',
			),
			'execute_callback'    => 'saiap_mcp_merge_terms',
			'permission_callback' => 'saiap_mcp_can_manage_premium',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	wp_register_ability(
		'clearpost/manage-term',
		array(
			'label'               => __( 'Create, rename or delete a term', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Creates a term, renames or re-slugs an existing term, or deletes one. Deleting a term that still holds posts, or that has child terms, is refused unless force is true. To put a post INTO a term use clearpost/update-post instead; this ability does not assign terms.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'action'      => array(
						'type'        => 'string',
						'enum'        => array( 'create', 'rename', 'delete' ),
						'description' => 'What to do.',
					),
					'taxonomy'    => array(
						'type'        => 'string',
						'description' => 'Taxonomy slug, e.g. "category" or "post_tag".',
					),
					'term'        => array(
						'description' => 'Which term to act on, for rename and delete. A name, a "Parent > Child" path, {"id":123} or {"slug":"foo"}.',
					),
					'name'        => array(
						'type'        => 'string',
						'description' => 'New term name. Required for create, optional for rename.',
					),
					'slug'        => array(
						'type'        => 'string',
						'description' => 'Term slug. Optional for create and rename.',
					),
					'parent'      => array(
						'description' => 'Parent term reference, hierarchical taxonomies only. Same reference forms as term.',
					),
					'description' => array(
						'type'        => 'string',
						'description' => 'Term description.',
					),
					'force'       => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Allow a delete that detaches posts or orphans child terms. Read the refusal message first: it says how many posts and children are involved.',
					),
				),
				'required'             => array( 'action', 'taxonomy' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'action, taxonomy, term_id, and the term as read back after the write (name, slug, parent, count, path). Rename adds a before block and a changed list. Delete adds deleted, posts_detached and children_orphaned.',
			),
			'execute_callback'    => 'saiap_mcp_manage_term',
			'permission_callback' => 'saiap_mcp_can_manage_premium',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	wp_register_ability(
		'clearpost/list-redirects',
		array(
			'label'               => __( 'List redirects', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Returns every redirect ClearPost owns on this site, AND names any third-party redirect plugin that is also active, so the whole picture comes back in one call. Read this BEFORE changing any slug or permalink, and before calling clearpost/set-redirect.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'limit' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 500,
						'default'     => 100,
						'description' => 'Maximum redirects to return, per store.',
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'redirects[] (ClearPost-owned: id, source_path, target_url, status_code, hits, last_hit_at, created_at, updated_at), total, writable, write_blocked_reason, and third_party (host, read_status, read_status_reason, redirects[], total). A third_party redirect list is trustworthy only when its read_status is "read" or "none"; "unreadable" means ClearPost could not look, not that there are none.',
			),
			'execute_callback'    => 'saiap_mcp_list_redirects',
			'permission_callback' => 'saiap_mcp_can_read_posts',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	wp_register_ability(
		'clearpost/set-redirect',
		array(
			'label'               => __( 'Set or revert a redirect', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Creates a redirect in ClearPost\'s own redirect table, or reverts one it created. Redirects only fire on a URL that would otherwise 404, so this can never take a live page off the air. Four pre-flight checks refuse the write rather than guess: a third-party redirect plugin is active (ClearPost will not compete with it), ClearPost already holds a redirect for this source (pass overwrite to replace it), the source URL still resolves to a published post (pass force if it really should be redirected), or the redirect would create a loop. A chain (A to B where B already points at C) is collapsed to A to C. Every write records a before_state, and action "revert" restores it exactly.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'source'         => array(
						'type'        => 'string',
						'description' => 'The URL or path that should redirect, e.g. "/old-post/" or the full URL on this site. Query strings and fragments are ignored.',
					),
					'target'         => array(
						'type'        => 'string',
						'description' => 'Where it should go: a path on this site, or a full URL. Required unless status_code is 410 or action is "revert".',
					),
					'status_code'    => array(
						'type'        => 'integer',
						'enum'        => array( 301, 302, 307, 410 ),
						'default'     => 301,
						'description' => '301 permanent, 302 or 307 temporary, 410 gone (no target, tells search engines the page is deliberately removed).',
					),
					'action'         => array(
						'type'        => 'string',
						'enum'        => array( 'set', 'revert' ),
						'default'     => 'set',
						'description' => 'set: create or replace. revert: undo ClearPost\'s last write for this source, restoring the previous redirect or removing the row entirely.',
					),
					'overwrite'      => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Replace a redirect ClearPost already holds for this source. Read the existing one from the refusal first: it may be one the customer set deliberately.',
					),
					'force'          => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Allow a redirect whose source URL still resolves to a published post. Only pass this when the page is genuinely being retired.',
					),
					'allow_external' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Allow a target on a different domain. Off by default, because an off-site redirect leaks traffic and is rarely what a restructure wants.',
					),
				),
				'required'             => array( 'source' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'action, id, source_path, target_url, status_code, created, overwrote, before_state (what to restore on revert), collapsed_from (set when a chain was flattened), inbound_chains (existing redirects that now point at this source), revert_hint and deactivation_warning. Every field is read back from the table after the write.',
			),
			'execute_callback'    => 'saiap_mcp_set_redirect',
			'permission_callback' => 'saiap_mcp_can_manage_premium',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);

	wp_register_ability(
		'clearpost/set-post-schema',
		array(
			'label'               => __( 'Set JSON-LD schema on a post', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Attaches JSON-LD structured data to one post or page. ClearPost stores it in post meta and prints it in wp_head as a script tag of type application/ld+json, so it never enters post_content and is never sanitized away. Do NOT paste a script tag into clearpost/update-post content: that path runs wp_kses_post(), which deletes the tag and leaves the raw JSON visible on the page. Pass the JSON-LD object itself here, with no surrounding script tag.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'post_id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => 'Post or page ID.',
					),
					'schema'  => array(
						'description' => 'The JSON-LD document: an object, an array of objects, or a JSON string of either. Every top-level node needs @context and @type (or @graph). Omit when mode is "clear".',
					),
					'mode'    => array(
						'type'        => 'string',
						'enum'        => array( 'replace', 'clear' ),
						'default'     => 'replace',
						'description' => 'replace: overwrite this post ClearPost schema. clear: remove it.',
					),
				),
				'required'             => array( 'post_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'post_id, mode, stored (verified by reading the post meta row back), schema (what is stored now), bytes, types (the @type values found) and storage ("post_meta:_clearpost_schema").',
			),
			'execute_callback'    => 'saiap_mcp_set_post_schema',
			'permission_callback' => 'saiap_mcp_can_edit_posts',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);
}
add_action( 'wp_abilities_api_init', 'saiap_register_mcp_structure_abilities' );

// -----------------------------------------------------------------------------
// Taxonomy handlers
// -----------------------------------------------------------------------------

/**
 * Clamp an integer input to a range, falling back to a default when absent.
 *
 * @param array  $input     Ability input.
 * @param string $key       Key to read.
 * @param int    $fallback  Value when the key is absent.
 * @param int    $min       Lower bound.
 * @param int    $max       Upper bound.
 * @return int
 */
function saiap_mcp_clamp_int( $input, $key, $fallback, $min, $max ) {
	$value = isset( $input[ $key ] ) ? (int) $input[ $key ] : $fallback;
	return max( $min, min( $max, $value ) );
}

/**
 * Handler: clearpost/audit-taxonomy
 *
 * Lifted from the retired GET /clearpost/v1/taxonomy/audit route.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function saiap_mcp_audit_taxonomy( $input = array() ) {
	$requested = ( isset( $input['taxonomies'] ) && is_array( $input['taxonomies'] ) && ! empty( $input['taxonomies'] ) )
		? $input['taxonomies']
		: array( 'category', 'post_tag' );

	$sample_size = saiap_mcp_clamp_int( $input, 'sample_post_titles', 3, 0, 10 );
	$limit       = saiap_mcp_clamp_int( $input, 'limit', 500, 1, 2000 );

	$result = array(
		'taxonomies' => array(),
		'truncated'  => array(),
		'skipped'    => array(),
	);

	foreach ( $requested as $raw_slug ) {
		$tax_slug = sanitize_key( (string) $raw_slug );
		if ( '' === $tax_slug || ! taxonomy_exists( $tax_slug ) ) {
			$result['skipped'][] = (string) $raw_slug;
			continue;
		}

		$terms = get_terms(
			array(
				'taxonomy'   => $tax_slug,
				'hide_empty' => false,
				'number'     => $limit,
			)
		);

		if ( is_wp_error( $terms ) ) {
			$result['skipped'][] = $tax_slug;
			continue;
		}

		if ( count( $terms ) >= $limit ) {
			$result['truncated'][] = $tax_slug;
		}

		$entries = array();
		foreach ( $terms as $term ) {
			$sample_post_titles = array();

			if ( $sample_size > 0 && $term->count > 0 ) {
				$posts = get_posts(
					array(
						'posts_per_page' => $sample_size,
						'post_status'    => 'publish',
						// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- bounded by posts_per_page and run from a license-key-authed ability, not a page-render path.
						'tax_query'      => array(
							array(
								'taxonomy' => $tax_slug,
								'field'    => 'term_id',
								'terms'    => $term->term_id,
							),
						),
					)
				);

				foreach ( $posts as $p ) {
					$sample_post_titles[] = get_the_title( $p );
				}
			}

			$entries[] = array(
				'term_id'            => (int) $term->term_id,
				'name'               => $term->name,
				'slug'               => $term->slug,
				'parent'             => (int) $term->parent,
				'path'               => saiap_mcp_build_term_path( $term, $tax_slug ),
				'count'              => (int) $term->count,
				'sample_post_titles' => $sample_post_titles,
			);
		}

		$result['taxonomies'][ $tax_slug ] = $entries;
	}

	if ( empty( $result['taxonomies'] ) ) {
		return new WP_Error(
			'no_taxonomy',
			sprintf(
				/* translators: %s: comma-separated list of taxonomy slugs. */
				__( 'None of the requested taxonomies are registered on this site: %s', 'clearpost-simple-ai-auto-post' ),
				implode( ', ', array_map( 'strval', $requested ) )
			)
		);
	}

	return $result;
}

/**
 * Build the reported shape for one term, read fresh from the database.
 *
 * @param int    $term_id  Term ID.
 * @param string $taxonomy Taxonomy slug.
 * @return array|null Null when the term no longer exists.
 */
function saiap_mcp_term_snapshot( $term_id, $taxonomy ) {
	$term = get_term( (int) $term_id, $taxonomy );
	if ( ! $term || is_wp_error( $term ) ) {
		return null;
	}
	return array(
		'term_id' => (int) $term->term_id,
		'name'    => $term->name,
		'slug'    => $term->slug,
		'parent'  => (int) $term->parent,
		'count'   => (int) $term->count,
		'path'    => saiap_mcp_build_term_path( $term, $taxonomy ),
	);
}

/**
 * Handler: clearpost/merge-terms
 *
 * Replaces the retired POST /clearpost/v1/taxonomy/merge route. Three
 * differences from that route, all deliberate:
 *
 *   1. One canonical target per call, not a batch of clusters. The batch hid
 *      per-cluster failures behind an overall 200.
 *   2. Every reference resolves BEFORE any write. An ambiguous or missing
 *      source refuses the call with the site untouched, instead of skipping
 *      that source and reporting success for the rest.
 *   3. Every claim in the result is read back from the database. posts_moved
 *      counts posts verified to carry the canonical term afterwards, and
 *      deleted comes from re-reading the source term, not from the return
 *      value of wp_delete_term().
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function saiap_mcp_merge_terms( $input = array() ) {
	$taxonomy = isset( $input['taxonomy'] ) ? sanitize_key( (string) $input['taxonomy'] ) : '';
	if ( '' === $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
		return new WP_Error( 'invalid_taxonomy', __( 'taxonomy is required and must be a taxonomy registered on this site.', 'clearpost-simple-ai-auto-post' ) );
	}

	if ( ! isset( $input['canonical'] ) || '' === $input['canonical'] ) {
		return new WP_Error( 'invalid_input', __( 'canonical is required.', 'clearpost-simple-ai-auto-post' ) );
	}

	$merge_from = ( isset( $input['merge_from'] ) && is_array( $input['merge_from'] ) ) ? array_values( $input['merge_from'] ) : array();
	if ( empty( $merge_from ) ) {
		return new WP_Error( 'invalid_input', __( 'merge_from must list at least one term.', 'clearpost-simple-ai-auto-post' ) );
	}
	if ( count( $merge_from ) > 20 ) {
		return new WP_Error(
			'too_many_sources',
			__( 'Refusing to merge more than 20 terms in one call. Split it up, and re-read the proposal: a cluster this large is usually a mistake.', 'clearpost-simple-ai-auto-post' )
		);
	}

	// --- Resolve the canonical term. Nothing is written until every reference resolves.
	$canonical_created = false;
	$canonical_id      = saiap_mcp_resolve_one_term_ref( $input['canonical'], $taxonomy, false );

	if ( is_wp_error( $canonical_id ) ) {
		$can_create = ! empty( $input['create_canonical'] )
			&& is_string( $input['canonical'] )
			&& false === strpos( $input['canonical'], '>' )
			&& 'term_not_found' === $canonical_id->get_error_code();

		if ( ! $can_create ) {
			return $canonical_id;
		}

		$args = array();
		if ( ! empty( $input['canonical_slug'] ) ) {
			$args['slug'] = sanitize_title( (string) $input['canonical_slug'] );
		}
		$created = wp_insert_term( trim( (string) $input['canonical'] ), $taxonomy, $args );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$canonical_id      = (int) $created['term_id'];
		$canonical_created = true;
	}

	$canonical_id = (int) $canonical_id;

	// --- Resolve every source. Refuse on the first ambiguity or miss.
	$source_ids = array();
	foreach ( $merge_from as $ref ) {
		$resolved = saiap_mcp_resolve_one_term_ref( $ref, $taxonomy, false );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		$resolved = (int) $resolved;
		if ( $resolved === $canonical_id ) {
			return new WP_Error(
				'canonical_in_merge_from',
				__( 'One of the merge_from terms is the canonical term itself. Nothing was changed. Remove it from merge_from and call again.', 'clearpost-simple-ai-auto-post' )
			);
		}
		if ( in_array( $resolved, $source_ids, true ) ) {
			return new WP_Error(
				'duplicate_source',
				sprintf(
					/* translators: %d: term ID. */
					__( 'Term %d appears twice in merge_from. Nothing was changed.', 'clearpost-simple-ai-auto-post' ),
					$resolved
				)
			);
		}
		$source_ids[] = $resolved;
	}

	// --- Write.
	$result = array(
		'taxonomy'          => $taxonomy,
		'canonical'         => array(),
		'merged'            => array(),
		'posts_moved_total' => 0,
		'failed_posts'      => array(),
		'complete'          => true,
	);

	foreach ( $source_ids as $source_id ) {
		$before = saiap_mcp_term_snapshot( $source_id, $taxonomy );

		$entry = array(
			'term_id'                    => $source_id,
			'name'                       => ( null === $before ) ? '' : $before['name'],
			'slug'                       => ( null === $before ) ? '' : $before['slug'],
			'posts_moved'                => 0,
			'moved_post_ids'             => array(),
			'posts_already_in_canonical' => 0,
			'deleted'                    => false,
		);

		$object_ids = get_objects_in_term( $source_id, $taxonomy );
		if ( is_wp_error( $object_ids ) ) {
			$entry['error']     = $object_ids->get_error_message();
			$result['complete'] = false;
			$result['merged'][] = $entry;
			continue;
		}

		foreach ( (array) $object_ids as $object_id ) {
			$object_id = (int) $object_id;

			$existing = wp_get_object_terms( $object_id, $taxonomy, array( 'fields' => 'ids' ) );
			$existing = is_wp_error( $existing ) ? array() : array_map( 'intval', $existing );
			$already  = in_array( $canonical_id, $existing, true );

			// Append, never replace. The object keeps its other terms, and it is
			// never left with zero terms when the source term is deleted below,
			// which is what stops WordPress reassigning it to the default category.
			wp_set_object_terms( $object_id, array( $canonical_id ), $taxonomy, true );

			$after = wp_get_object_terms( $object_id, $taxonomy, array( 'fields' => 'ids' ) );
			$after = is_wp_error( $after ) ? array() : array_map( 'intval', $after );

			if ( ! in_array( $canonical_id, $after, true ) ) {
				$result['failed_posts'][] = $object_id;
				$result['complete']       = false;
				continue;
			}

			if ( $already ) {
				$entry['posts_already_in_canonical']++;
				continue;
			}

			$entry['moved_post_ids'][] = $object_id;
			$entry['posts_moved']++;
			$result['posts_moved_total']++;
		}

		wp_delete_term( $source_id, $taxonomy );

		// The claim is the read-back, not wp_delete_term()'s return value.
		$entry['deleted'] = ( null === saiap_mcp_term_snapshot( $source_id, $taxonomy ) );
		if ( ! $entry['deleted'] ) {
			$entry['error']     = __( 'Posts were moved but the source term still exists.', 'clearpost-simple-ai-auto-post' );
			$result['complete'] = false;
		}

		$result['merged'][] = $entry;
	}

	$canonical_snapshot = saiap_mcp_term_snapshot( $canonical_id, $taxonomy );
	if ( null === $canonical_snapshot ) {
		return new WP_Error( 'write_not_verified', __( 'The canonical term could not be read back after the merge.', 'clearpost-simple-ai-auto-post' ) );
	}
	$canonical_snapshot['created'] = $canonical_created;
	$result['canonical']           = $canonical_snapshot;

	return $result;
}

/**
 * Handler: clearpost/manage-term
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function saiap_mcp_manage_term( $input = array() ) {
	$action   = isset( $input['action'] ) ? sanitize_key( (string) $input['action'] ) : '';
	$taxonomy = isset( $input['taxonomy'] ) ? sanitize_key( (string) $input['taxonomy'] ) : '';

	if ( ! in_array( $action, array( 'create', 'rename', 'delete' ), true ) ) {
		return new WP_Error( 'invalid_action', __( 'action must be one of: create, rename, delete.', 'clearpost-simple-ai-auto-post' ) );
	}
	if ( '' === $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
		return new WP_Error( 'invalid_taxonomy', __( 'taxonomy is required and must be a taxonomy registered on this site.', 'clearpost-simple-ai-auto-post' ) );
	}

	if ( 'create' === $action ) {
		return saiap_mcp_manage_term_create( $input, $taxonomy );
	}

	if ( ! isset( $input['term'] ) || '' === $input['term'] ) {
		return new WP_Error( 'invalid_input', __( 'term is required for rename and delete.', 'clearpost-simple-ai-auto-post' ) );
	}

	$term_id = saiap_mcp_resolve_one_term_ref( $input['term'], $taxonomy, false );
	if ( is_wp_error( $term_id ) ) {
		return $term_id;
	}
	$term_id = (int) $term_id;

	if ( 'rename' === $action ) {
		return saiap_mcp_manage_term_rename( $input, $taxonomy, $term_id );
	}

	return saiap_mcp_manage_term_delete( $input, $taxonomy, $term_id );
}

/**
 * clearpost/manage-term, action=create.
 *
 * @param array  $input    Ability input.
 * @param string $taxonomy Taxonomy slug.
 * @return array|WP_Error
 */
function saiap_mcp_manage_term_create( $input, $taxonomy ) {
	$name = isset( $input['name'] ) ? trim( sanitize_text_field( (string) $input['name'] ) ) : '';
	if ( '' === $name ) {
		return new WP_Error( 'invalid_input', __( 'name is required to create a term.', 'clearpost-simple-ai-auto-post' ) );
	}

	$args = array();
	if ( ! empty( $input['slug'] ) ) {
		$args['slug'] = sanitize_title( (string) $input['slug'] );
	}
	if ( isset( $input['description'] ) ) {
		$args['description'] = sanitize_textarea_field( (string) $input['description'] );
	}
	if ( isset( $input['parent'] ) && '' !== $input['parent'] ) {
		if ( ! is_taxonomy_hierarchical( $taxonomy ) ) {
			return new WP_Error(
				'not_hierarchical',
				sprintf(
					/* translators: %s: taxonomy slug. */
					__( 'Taxonomy "%s" is flat, so its terms have no parents. Drop the parent argument.', 'clearpost-simple-ai-auto-post' ),
					$taxonomy
				)
			);
		}
		$parent_id = saiap_mcp_resolve_one_term_ref( $input['parent'], $taxonomy, false );
		if ( is_wp_error( $parent_id ) ) {
			return $parent_id;
		}
		$args['parent'] = (int) $parent_id;
	}

	$created = wp_insert_term( $name, $taxonomy, $args );
	if ( is_wp_error( $created ) ) {
		// term_exists carries the existing ID. Hand it back so the caller can
		// reference the term instead of guessing why the create failed.
		$existing_id = $created->get_error_data();
		if ( 'term_exists' === $created->get_error_code() && is_numeric( $existing_id ) ) {
			return new WP_Error(
				'term_exists',
				sprintf(
					/* translators: 1: term name, 2: taxonomy slug, 3: existing term ID. */
					__( 'A "%1$s" term already exists in %2$s with id %3$d. Nothing was created.', 'clearpost-simple-ai-auto-post' ),
					$name,
					$taxonomy,
					(int) $existing_id
				),
				array( 'term_id' => (int) $existing_id )
			);
		}
		return $created;
	}

	$snapshot = saiap_mcp_term_snapshot( (int) $created['term_id'], $taxonomy );
	if ( null === $snapshot ) {
		return new WP_Error( 'write_not_verified', __( 'wp_insert_term reported success but the term could not be read back.', 'clearpost-simple-ai-auto-post' ) );
	}

	return array(
		'action'   => 'create',
		'taxonomy' => $taxonomy,
		'term_id'  => $snapshot['term_id'],
		'created'  => true,
		'term'     => $snapshot,
	);
}

/**
 * clearpost/manage-term, action=rename.
 *
 * @param array  $input    Ability input.
 * @param string $taxonomy Taxonomy slug.
 * @param int    $term_id  Resolved term ID.
 * @return array|WP_Error
 */
function saiap_mcp_manage_term_rename( $input, $taxonomy, $term_id ) {
	$before = saiap_mcp_term_snapshot( $term_id, $taxonomy );
	if ( null === $before ) {
		return new WP_Error( 'not_found', __( 'Term not found.', 'clearpost-simple-ai-auto-post' ) );
	}

	$args = array();
	if ( isset( $input['name'] ) && '' !== trim( (string) $input['name'] ) ) {
		$args['name'] = trim( sanitize_text_field( (string) $input['name'] ) );
	}
	if ( isset( $input['slug'] ) && '' !== trim( (string) $input['slug'] ) ) {
		$args['slug'] = sanitize_title( (string) $input['slug'] );
	}
	if ( isset( $input['description'] ) ) {
		$args['description'] = sanitize_textarea_field( (string) $input['description'] );
	}

	if ( empty( $args ) ) {
		return new WP_Error( 'no_changes', __( 'Provide at least one of name, slug or description to rename a term.', 'clearpost-simple-ai-auto-post' ) );
	}

	$updated = wp_update_term( $term_id, $taxonomy, $args );
	if ( is_wp_error( $updated ) ) {
		return $updated;
	}

	$after = saiap_mcp_term_snapshot( $term_id, $taxonomy );
	if ( null === $after ) {
		return new WP_Error( 'write_not_verified', __( 'wp_update_term reported success but the term could not be read back.', 'clearpost-simple-ai-auto-post' ) );
	}

	// Report the read-back, not the request. wp_update_term reports success for
	// a no-op too, and WordPress silently suffixes a colliding slug.
	$changed = array();
	foreach ( array( 'name', 'slug' ) as $field ) {
		if ( $before[ $field ] !== $after[ $field ] ) {
			$changed[] = $field;
		}
	}

	return array(
		'action'   => 'rename',
		'taxonomy' => $taxonomy,
		'term_id'  => $term_id,
		'changed'  => $changed,
		'before'   => $before,
		'term'     => $after,
	);
}

/**
 * clearpost/manage-term, action=delete.
 *
 * @param array  $input    Ability input.
 * @param string $taxonomy Taxonomy slug.
 * @param int    $term_id  Resolved term ID.
 * @return array|WP_Error
 */
function saiap_mcp_manage_term_delete( $input, $taxonomy, $term_id ) {
	$before = saiap_mcp_term_snapshot( $term_id, $taxonomy );
	if ( null === $before ) {
		return new WP_Error( 'not_found', __( 'Term not found.', 'clearpost-simple-ai-auto-post' ) );
	}

	if ( 'category' === $taxonomy && (int) get_option( 'default_category' ) === $term_id ) {
		return new WP_Error(
			'default_term',
			__( 'This is the site default category. WordPress refuses to delete it. Change the default under Settings > Writing first.', 'clearpost-simple-ai-auto-post' )
		);
	}

	$children = is_taxonomy_hierarchical( $taxonomy ) ? get_term_children( $term_id, $taxonomy ) : array();
	$children = is_wp_error( $children ) ? array() : $children;
	$force    = ! empty( $input['force'] );

	if ( ! $force && ( $before['count'] > 0 || ! empty( $children ) ) ) {
		return new WP_Error(
			'term_not_empty',
			sprintf(
				/* translators: 1: term name, 2: post count, 3: child term count. */
				__( 'Refusing to delete "%1$s": it holds %2$d post(s) and has %3$d child term(s). Move the posts with clearpost/merge-terms first, or pass force:true if you really want them detached.', 'clearpost-simple-ai-auto-post' ),
				$before['name'],
				$before['count'],
				count( $children )
			),
			array(
				'term_id'  => $term_id,
				'posts'    => $before['count'],
				'children' => count( $children ),
			)
		);
	}

	wp_delete_term( $term_id, $taxonomy );

	$deleted = ( null === saiap_mcp_term_snapshot( $term_id, $taxonomy ) );
	if ( ! $deleted ) {
		return new WP_Error( 'delete_failed', __( 'The term still exists after wp_delete_term.', 'clearpost-simple-ai-auto-post' ) );
	}

	$result = array(
		'action'            => 'delete',
		'taxonomy'          => $taxonomy,
		'term_id'           => $term_id,
		'deleted'           => true,
		'posts_detached'    => $before['count'],
		'children_orphaned' => count( $children ),
		'term'              => $before,
	);

	// "Detached" is not the whole truth for categories: WordPress gives the
	// default category to any post this left with none. Say so.
	if ( 'category' === $taxonomy && $before['count'] > 0 ) {
		$default = get_term( (int) get_option( 'default_category' ), 'category' );
		if ( $default && ! is_wp_error( $default ) ) {
			$result['note'] = sprintf(
				/* translators: %s: default category name. */
				__( 'Posts left with no category were given the site default, "%s".', 'clearpost-simple-ai-auto-post' ),
				$default->name
			);
		}
	}

	return $result;
}

// -----------------------------------------------------------------------------
// Redirects
//
// ClearPost owns its own redirect table. Three things keep that safe to own:
//
//   1. **Redirects only fire on a 404.** The rule runs on template_redirect and
//      returns immediately unless WordPress already decided the URL resolves to
//      nothing. A bad row therefore cannot take a working page off the air; the
//      worst it can do is send an already-broken URL somewhere unhelpful.
//   2. **We never compete.** If Redirection, Rank Math's redirect module or
//      Yoast Premium is active, a write refuses and names the plugin. Two
//      engines writing 301s for one path is a support incident.
//   3. **Every write records a before_state**, and action "revert" restores it.
//
// Known limitation, worth saying out loud: these redirects stop working if the
// ClearPost plugin is deactivated, because the template_redirect hook stops
// running. The abilities report this, and the row survives a reactivation.
// Uninstall does not yet drop the table (uninstall.php is a separate change).
// -----------------------------------------------------------------------------

/**
 * Table name suffix and schema version for the ClearPost redirect store.
 */
const SAIAP_REDIRECTS_TABLE = 'clearpost_redirects';
const SAIAP_REDIRECTS_DB_VERSION = '1';

/**
 * Full redirect table name.
 *
 * @return string
 */
function saiap_redirects_table() {
	global $wpdb;
	return $wpdb->prefix . SAIAP_REDIRECTS_TABLE;
}

/**
 * Create the redirect table on first use.
 *
 * Lazy rather than on activation: the table only matters once something writes
 * a redirect, and most sites never will.
 *
 * @return bool True when the table is present.
 */
function saiap_redirects_ensure_table() {
	if ( get_option( 'saiap_redirects_db_version' ) === SAIAP_REDIRECTS_DB_VERSION ) {
		return true;
	}

	global $wpdb;
	$table = saiap_redirects_table();

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$charset_collate = $wpdb->get_charset_collate();

	// dbDelta is whitespace-sensitive: two spaces after PRIMARY KEY, one field
	// per line, and the index names spelled out.
	$sql = "CREATE TABLE {$table} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		source_path varchar(191) NOT NULL,
		target_url text NOT NULL,
		status_code smallint(5) unsigned NOT NULL DEFAULT 301,
		hits bigint(20) unsigned NOT NULL DEFAULT 0,
		last_hit_at datetime DEFAULT NULL,
		before_state longtext DEFAULT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY source_path (source_path)
	) {$charset_collate};";

	dbDelta( $sql );

	$exists = ( true === saiap_mcp_table_has_columns( $table, array( 'id', 'source_path', 'target_url', 'status_code' ) ) );
	if ( $exists ) {
		update_option( 'saiap_redirects_db_version', SAIAP_REDIRECTS_DB_VERSION, false );
	}

	return $exists;
}

/**
 * Normalise a URL or path to the form stored in source_path.
 *
 * Drops the query string and fragment, requires the host to be this site, and
 * strips the trailing slash so "/a" and "/a/" are one key.
 *
 * @param string $url URL or path.
 * @return string Normalised path, or '' when the input is not on this site.
 */
function saiap_redirects_normalize_path( $url ) {
	$url = trim( (string) $url );
	if ( '' === $url ) {
		return '';
	}

	$parts = wp_parse_url( $url );
	if ( false === $parts ) {
		return '';
	}

	if ( ! empty( $parts['host'] ) ) {
		$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( strtolower( $parts['host'] ) !== strtolower( (string) $home_host ) ) {
			return '';
		}
	}

	$path = isset( $parts['path'] ) ? $parts['path'] : '';
	$path = '/' . ltrim( $path, '/' );
	$path = rtrim( $path, '/' );

	return ( '' === $path ) ? '/' : $path;
}

/**
 * Validate and normalise a redirect target.
 *
 * @param string $target         Target URL or path.
 * @param bool   $allow_external Allow a host other than this site.
 * @return string|WP_Error
 */
function saiap_redirects_validate_target( $target, $allow_external ) {
	$target = trim( (string) $target );
	if ( '' === $target ) {
		return new WP_Error( 'invalid_target', __( 'target is required unless status_code is 410.', 'clearpost-simple-ai-auto-post' ) );
	}

	$parts = wp_parse_url( $target );
	if ( false === $parts ) {
		return new WP_Error( 'invalid_target', __( 'target could not be parsed as a URL or path.', 'clearpost-simple-ai-auto-post' ) );
	}

	if ( ! empty( $parts['scheme'] ) && ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
		return new WP_Error( 'invalid_target', __( 'target must be an http or https URL, or a path on this site.', 'clearpost-simple-ai-auto-post' ) );
	}

	if ( ! empty( $parts['host'] ) ) {
		$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( strtolower( $parts['host'] ) !== strtolower( (string) $home_host ) && ! $allow_external ) {
			return new WP_Error(
				'external_target',
				sprintf(
					/* translators: %s: target host name. */
					__( 'target points at another domain (%s). Pass allow_external:true only if sending this site\'s traffic off-site is really intended.', 'clearpost-simple-ai-auto-post' ),
					$parts['host']
				)
			);
		}
	} elseif ( 0 !== strpos( $target, '/' ) ) {
		return new WP_Error( 'invalid_target', __( 'A relative target must start with "/".', 'clearpost-simple-ai-auto-post' ) );
	}

	$clean = esc_url_raw( $target );
	if ( '' === $clean ) {
		return new WP_Error( 'invalid_target', __( 'target did not survive URL sanitization.', 'clearpost-simple-ai-auto-post' ) );
	}

	return $clean;
}

/**
 * Read one ClearPost redirect row by its source path.
 *
 * @param string $source_path Normalised source path.
 * @return array|null
 */
function saiap_redirects_get( $source_path ) {
	global $wpdb;

	if ( get_option( 'saiap_redirects_db_version' ) !== SAIAP_REDIRECTS_DB_VERSION ) {
		return null;
	}

	$table = saiap_redirects_table();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table name is built from $wpdb->prefix plus a constant; the caller value is bound by prepare().
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE source_path = %s", $source_path ), ARRAY_A );

	return $row ? saiap_redirects_shape( $row ) : null;
}

/**
 * Cast a raw redirect row into the shape the abilities return.
 *
 * @param array $row Raw database row.
 * @return array
 */
function saiap_redirects_shape( $row ) {
	return array(
		'id'          => (int) $row['id'],
		'source_path' => (string) $row['source_path'],
		'target_url'  => (string) $row['target_url'],
		'status_code' => (int) $row['status_code'],
		'hits'        => (int) $row['hits'],
		'last_hit_at' => isset( $row['last_hit_at'] ) ? $row['last_hit_at'] : null,
		'created_at'  => isset( $row['created_at'] ) ? $row['created_at'] : null,
		'updated_at'  => isset( $row['updated_at'] ) ? $row['updated_at'] : null,
	);
}

/**
 * Follow the ClearPost redirect chain starting at a path.
 *
 * @param string $start_path Normalised path to start from.
 * @param int    $max_hops   Safety cap.
 * @return array array( 'final' => path, 'chain' => string[], 'loop' => bool )
 */
function saiap_redirects_follow_chain( $start_path, $max_hops = 10 ) {
	$chain   = array();
	$current = $start_path;

	for ( $i = 0; $i < $max_hops; $i++ ) {
		$row = saiap_redirects_get( $current );
		if ( ! $row || 410 === $row['status_code'] ) {
			break;
		}

		$next = saiap_redirects_normalize_path( $row['target_url'] );
		if ( '' === $next ) {
			// Off-site target: the chain ends here.
			break;
		}

		if ( $next === $current || in_array( $next, $chain, true ) || $next === $start_path ) {
			return array(
				'final' => $current,
				'chain' => $chain,
				'loop'  => true,
			);
		}

		$chain[] = $next;
		$current = $next;
	}

	return array(
		'final' => $current,
		'chain' => $chain,
		'loop'  => false,
	);
}

/**
 * Does this path still resolve to a published post or page?
 *
 * The dangerous case: redirecting a healthy URL makes a working page
 * unreachable. The runtime only fires on a 404, so this is belt and braces, but
 * it also stops the agent recording a redirect that will simply never fire.
 *
 * @param string $source_path Normalised path.
 * @return int Post ID of the live post, or 0.
 */
function saiap_redirects_live_post_id( $source_path ) {
	$post_id = url_to_postid( home_url( $source_path ) );
	if ( ! $post_id ) {
		$post_id = url_to_postid( home_url( $source_path . '/' ) );
	}
	if ( ! $post_id ) {
		return 0;
	}

	$post = get_post( $post_id );
	if ( ! $post || 'publish' !== $post->post_status ) {
		return 0;
	}

	return (int) $post_id;
}

/**
 * Serve a ClearPost redirect, but only for a URL that would otherwise 404.
 */
function saiap_redirects_maybe_serve() {
	if ( is_admin() || ! is_404() ) {
		return;
	}
	if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}
	if ( get_option( 'saiap_redirects_db_version' ) !== SAIAP_REDIRECTS_DB_VERSION ) {
		return;
	}

	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	$source_path = saiap_redirects_normalize_path( $request_uri );
	if ( '' === $source_path ) {
		return;
	}

	$row = saiap_redirects_get( $source_path );
	if ( ! $row ) {
		return;
	}

	global $wpdb;
	$table = saiap_redirects_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- hit accounting on our own table; its name is $wpdb->prefix plus a constant (saiap_redirects_table) and the values are bound by prepare().
	$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET hits = hits + 1, last_hit_at = %s WHERE id = %d", current_time( 'mysql' ), $row['id'] ) );

	if ( 410 === $row['status_code'] ) {
		status_header( 410 );
		nocache_headers();
		return;
	}

	// Runtime loop guard. Rows are written collapsed and loop-checked, but a
	// hand-edited row must not be able to bounce the browser forever.
	if ( saiap_redirects_normalize_path( $row['target_url'] ) === $source_path ) {
		return;
	}

	// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- serves a redirect rule the site set; an off-site target is allowed only when it was saved with allow_external (saiap_redirects_validate_target), and wp_safe_redirect would send those to wp-admin instead.
	wp_redirect( $row['target_url'], $row['status_code'], 'ClearPost' );
	exit;
}
add_action( 'template_redirect', 'saiap_redirects_maybe_serve', 1 );


/**
 * Detect which plugin, if any, owns redirects on this site.
 *
 * Follows the ordering rationale in saiap_detect_active_seo_plugin()
 * (api-insert-post.php): is_plugin_active() first, because it reflects the live
 * active_plugins option; version constants only as an mu-plugin fallback.
 *
 * @return string Host slug.
 */
function saiap_mcp_detect_redirect_host() {
	if ( ! function_exists( 'is_plugin_active' ) ) {
		include_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	if ( is_plugin_active( 'redirection/redirection.php' ) || defined( 'REDIRECTION_VERSION' ) ) {
		return 'redirection';
	}

	$rank_math = is_plugin_active( 'seo-by-rank-math/rank-math.php' )
		|| is_plugin_active( 'seo-by-rank-math-pro/rank-math-pro.php' )
		|| defined( 'RANK_MATH_VERSION' );

	if ( $rank_math ) {
		// Rank Math free does ship Redirections, but it is a module the site
		// owner can switch off. An active Rank Math is not proof of a host.
		$modules = get_option( 'rank_math_modules', array() );
		if ( is_array( $modules ) && in_array( 'redirections', $modules, true ) ) {
			return 'rankmath';
		}
		return 'rankmath-module-disabled';
	}

	if ( is_plugin_active( 'wordpress-seo-premium/wp-seo-premium.php' ) ) {
		return 'yoast-premium';
	}

	if (
		is_plugin_active( 'all-in-one-seo-pack-pro/all_in_one_seo_pack.php' )
		|| is_plugin_active( 'aioseo-redirects/aioseo-redirects.php' )
	) {
		return 'aioseo';
	}

	if ( is_plugin_active( 'safe-redirect-manager/redirect-manager.php' ) ) {
		return 'safe-redirect-manager';
	}

	if ( is_plugin_active( 'simple-301-redirects/wp-simple-301-redirects.php' ) ) {
		return 'simple-301-redirects';
	}

	return 'none';
}

/**
 * Confirm a table exists and carries every column we are about to select.
 *
 * The point is to never return an empty redirect list because our column names
 * were wrong. A schema we do not recognise reports "unreadable", which is a
 * claim about our query. An empty list is a claim about the site.
 *
 * @param string   $table    Full table name.
 * @param string[] $required Column names.
 * @return true|string True, or the reason it cannot be read.
 */
function saiap_mcp_table_has_columns( $table, $required ) {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema introspection of another plugin's table; there is no wpdb helper for it.
	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	if ( $found !== $table ) {
		/* translators: %s: database table name. */
		return sprintf( __( 'table %s does not exist', 'clearpost-simple-ai-auto-post' ), $table );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table name is built from $wpdb->prefix plus a literal, and was just matched against SHOW TABLES.
	$columns = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );
	if ( empty( $columns ) ) {
		/* translators: %s: database table name. */
		return sprintf( __( 'could not read the columns of %s', 'clearpost-simple-ai-auto-post' ), $table );
	}

	$missing = array_diff( $required, (array) $columns );
	if ( ! empty( $missing ) ) {
		return sprintf(
			/* translators: 1: database table name, 2: comma-separated column names. */
			__( '%1$s is missing the expected column(s): %2$s', 'clearpost-simple-ai-auto-post' ),
			$table,
			implode( ', ', $missing )
		);
	}

	return true;
}

/**
 * Which detected hosts actually own live redirects, and so must not be competed with.
 *
 * rankmath-module-disabled is deliberately absent: Rank Math is installed but
 * its Redirections module is switched off, so it writes nothing.
 *
 * @param string $host Host slug from saiap_mcp_detect_redirect_host().
 * @return bool
 */
function saiap_redirects_host_is_competing( $host ) {
	return in_array(
		$host,
		array( 'redirection', 'rankmath', 'yoast-premium', 'aioseo', 'safe-redirect-manager', 'simple-301-redirects' ),
		true
	);
}

/**
 * Handler: clearpost/set-redirect
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function saiap_mcp_set_redirect( $input = array() ) {
	global $wpdb;

	$source_path = saiap_redirects_normalize_path( isset( $input['source'] ) ? $input['source'] : '' );
	if ( '' === $source_path ) {
		return new WP_Error( 'invalid_source', __( 'source is required, and must be a path or a URL on this site.', 'clearpost-simple-ai-auto-post' ) );
	}
	if ( '/' === $source_path ) {
		return new WP_Error( 'invalid_source', __( 'Refusing to redirect the site home page.', 'clearpost-simple-ai-auto-post' ) );
	}
	if ( strlen( $source_path ) > 191 ) {
		return new WP_Error( 'invalid_source', __( 'source path is longer than 191 characters, which is the indexed column width.', 'clearpost-simple-ai-auto-post' ) );
	}

	$action = isset( $input['action'] ) ? sanitize_key( (string) $input['action'] ) : 'set';
	if ( ! in_array( $action, array( 'set', 'revert' ), true ) ) {
		return new WP_Error( 'invalid_action', __( 'action must be "set" or "revert".', 'clearpost-simple-ai-auto-post' ) );
	}

	if ( ! saiap_redirects_ensure_table() ) {
		return new WP_Error( 'no_redirect_table', __( 'The ClearPost redirect table could not be created, so nothing was written.', 'clearpost-simple-ai-auto-post' ) );
	}

	$table   = saiap_redirects_table();
	$now     = current_time( 'mysql' );
	$existing = saiap_redirects_get( $source_path );

	if ( 'revert' === $action ) {
		return saiap_mcp_revert_redirect( $source_path, $existing );
	}

	// --- Pre-flight 1: never compete with another redirect engine.
	$host = saiap_mcp_detect_redirect_host();
	if ( saiap_redirects_host_is_competing( $host ) ) {
		return new WP_Error(
			'redirect_plugin_active',
			sprintf(
				/* translators: %s: redirect plugin slug. */
				__( 'A redirect plugin is already active on this site (%s), and ClearPost will not write a competing 301 for the same path. Create the redirect there instead.', 'clearpost-simple-ai-auto-post' ),
				$host
			),
			array( 'host' => $host )
		);
	}

	// --- Pre-flight 2: do not silently replace an existing ClearPost redirect.
	if ( $existing && empty( $input['overwrite'] ) ) {
		return new WP_Error(
			'redirect_exists',
			sprintf(
				/* translators: 1: source path, 2: existing target, 3: existing status code. */
				__( 'ClearPost already redirects %1$s to %2$s (%3$d). Read it before replacing it: pass overwrite:true only if this should really change.', 'clearpost-simple-ai-auto-post' ),
				$source_path,
				$existing['target_url'],
				$existing['status_code']
			),
			array( 'existing' => $existing )
		);
	}

	// --- Pre-flight 3: the source must not still be a live page.
	$live_post_id = saiap_redirects_live_post_id( $source_path );
	if ( $live_post_id && empty( $input['force'] ) ) {
		return new WP_Error(
			'source_is_live',
			sprintf(
				/* translators: 1: source path, 2: post ID, 3: post title. */
				__( '%1$s still resolves to published post %2$d ("%3$s"). Redirecting a healthy page makes it unreachable. Unpublish or delete it first, or pass force:true if retiring it is the intent.', 'clearpost-simple-ai-auto-post' ),
				$source_path,
				$live_post_id,
				get_the_title( $live_post_id )
			),
			array( 'post_id' => $live_post_id )
		);
	}

	$status_code = isset( $input['status_code'] ) ? (int) $input['status_code'] : 301;
	if ( ! in_array( $status_code, array( 301, 302, 307, 410 ), true ) ) {
		return new WP_Error( 'invalid_status_code', __( 'status_code must be one of: 301, 302, 307, 410.', 'clearpost-simple-ai-auto-post' ) );
	}

	$target_url     = '';
	$collapsed_from = null;

	if ( 410 !== $status_code ) {
		$target_url = saiap_redirects_validate_target(
			isset( $input['target'] ) ? $input['target'] : '',
			! empty( $input['allow_external'] )
		);
		if ( is_wp_error( $target_url ) ) {
			return $target_url;
		}

		$target_path = saiap_redirects_normalize_path( $target_url );

		// --- Pre-flight 4: loops and chains, checked across the whole chain.
		if ( '' !== $target_path ) {
			if ( $target_path === $source_path ) {
				return new WP_Error( 'redirect_loop', __( 'source and target are the same path. That is an immediate loop.', 'clearpost-simple-ai-auto-post' ) );
			}

			$chain = saiap_redirects_follow_chain( $target_path );

			if ( $chain['loop'] || in_array( $source_path, $chain['chain'], true ) || $chain['final'] === $source_path ) {
				return new WP_Error(
					'redirect_loop',
					sprintf(
						/* translators: 1: source path, 2: target path. */
						__( 'Redirecting %1$s to %2$s closes a loop: following the existing redirects from the target leads back to the source. Nothing was written.', 'clearpost-simple-ai-auto-post' ),
						$source_path,
						$target_path
					),
					array( 'chain' => $chain['chain'] )
				);
			}

			// Collapse A to B to C into A to C, so no visitor takes two hops.
			if ( $chain['final'] !== $target_path ) {
				$collapsed_from = $target_url;
				$target_url     = $chain['final'];
			}
		}
	}

	// --- Write. before_state is what revert restores.
	$before_state = $existing
		? array(
			'existed'     => true,
			'target_url'  => $existing['target_url'],
			'status_code' => $existing['status_code'],
			'created_at'  => $existing['created_at'],
		)
		: array( 'existed' => false );

	$data = array(
		'source_path'  => $source_path,
		'target_url'   => $target_url,
		'status_code'  => $status_code,
		'before_state' => wp_json_encode( $before_state ),
		'updated_at'   => $now,
	);

	if ( $existing ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$wpdb->update( $table, $data, array( 'id' => $existing['id'] ), array( '%s', '%s', '%d', '%s', '%s' ), array( '%d' ) );
	} else {
		$data['created_at'] = $now;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$wpdb->insert( $table, $data, array( '%s', '%s', '%d', '%s', '%s', '%s' ) );
	}

	// The status is the read-back, never the input. $wpdb->update returns 0 for
	// an unchanged row, which is not a failure and must not be read as one.
	$written = saiap_redirects_get( $source_path );
	if ( ! $written || $written['target_url'] !== $target_url || $written['status_code'] !== $status_code ) {
		return new WP_Error(
			'write_not_verified',
			__( 'The redirect did not read back as written, so nothing is reported as saved.', 'clearpost-simple-ai-auto-post' )
		);
	}

	return array(
		'action'               => 'set',
		'id'                   => $written['id'],
		'source_path'          => $written['source_path'],
		'target_url'           => $written['target_url'],
		'status_code'          => $written['status_code'],
		'created'              => ! $existing,
		'overwrote'            => (bool) $existing,
		'before_state'         => $before_state,
		'collapsed_from'       => $collapsed_from,
		'inbound_chains'       => saiap_redirects_inbound( $source_path ),
		'forced_over_live_post' => $live_post_id ? $live_post_id : null,
		'revert_hint'          => __( 'Call clearpost/set-redirect again with action:"revert" and this source to undo exactly this write.', 'clearpost-simple-ai-auto-post' ),
		'deactivation_warning' => __( 'ClearPost redirects stop working while the plugin is deactivated. They resume on reactivation.', 'clearpost-simple-ai-auto-post' ),
	);
}

/**
 * Existing ClearPost redirects that point at a path, and so now form a chain.
 *
 * Reported, not rewritten: silently re-pointing rows the caller did not name is
 * a surprise write with its own undo problem.
 *
 * @param string $source_path Normalised path.
 * @return array
 */
function saiap_redirects_inbound( $source_path ) {
	global $wpdb;

	if ( get_option( 'saiap_redirects_db_version' ) !== SAIAP_REDIRECTS_DB_VERSION ) {
		return array();
	}

	$table = saiap_redirects_table();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named $wpdb->prefix plus a constant (saiap_redirects_table); caller value bound by prepare().
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT source_path, target_url FROM `{$table}` WHERE source_path != %s", $source_path ), ARRAY_A );

	$inbound = array();
	foreach ( (array) $rows as $row ) {
		if ( saiap_redirects_normalize_path( $row['target_url'] ) === $source_path ) {
			$inbound[] = array(
				'source_path' => (string) $row['source_path'],
				'target_url'  => (string) $row['target_url'],
			);
		}
	}

	return $inbound;
}

/**
 * clearpost/set-redirect, action=revert.
 *
 * @param string     $source_path Normalised path.
 * @param array|null $existing    Current row, if any.
 * @return array|WP_Error
 */
function saiap_mcp_revert_redirect( $source_path, $existing ) {
	global $wpdb;

	if ( ! $existing ) {
		return new WP_Error(
			'nothing_to_revert',
			sprintf(
				/* translators: %s: source path. */
				__( 'ClearPost holds no redirect for %s, so there is nothing to revert.', 'clearpost-simple-ai-auto-post' ),
				$source_path
			)
		);
	}

	$table = saiap_redirects_table();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named $wpdb->prefix plus a constant (saiap_redirects_table); caller value bound by prepare().
	$before_raw = $wpdb->get_var( $wpdb->prepare( "SELECT before_state FROM `{$table}` WHERE id = %d", $existing['id'] ) );
	$before     = json_decode( (string) $before_raw, true );
	$before     = is_array( $before ) ? $before : array( 'existed' => false );

	if ( empty( $before['existed'] ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$wpdb->delete( $table, array( 'id' => $existing['id'] ), array( '%d' ) );

		if ( null !== saiap_redirects_get( $source_path ) ) {
			return new WP_Error( 'revert_not_verified', __( 'The redirect still exists after the revert.', 'clearpost-simple-ai-auto-post' ) );
		}

		return array(
			'action'      => 'revert',
			'source_path' => $source_path,
			'restored'    => false,
			'removed'     => true,
			'redirect'    => null,
		);
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
	$wpdb->update(
		$table,
		array(
			'target_url'   => (string) $before['target_url'],
			'status_code'  => (int) $before['status_code'],
			'before_state' => wp_json_encode( array( 'existed' => false ) ),
			'updated_at'   => current_time( 'mysql' ),
		),
		array( 'id' => $existing['id'] ),
		array( '%s', '%d', '%s', '%s' ),
		array( '%d' )
	);

	$restored = saiap_redirects_get( $source_path );
	if ( ! $restored || $restored['target_url'] !== (string) $before['target_url'] || $restored['status_code'] !== (int) $before['status_code'] ) {
		return new WP_Error( 'revert_not_verified', __( 'The previous redirect did not read back after the revert.', 'clearpost-simple-ai-auto-post' ) );
	}

	return array(
		'action'      => 'revert',
		'source_path' => $source_path,
		'restored'    => true,
		'removed'     => false,
		'redirect'    => $restored,
	);
}

/**
 * Handler: clearpost/list-redirects
 *
 * @param array $input Ability input.
 * @return array
 */
function saiap_mcp_list_redirects( $input = array() ) {
	global $wpdb;

	$limit = saiap_mcp_clamp_int( $input, 'limit', 100, 1, 500 );
	$host  = saiap_mcp_detect_redirect_host();

	$ours = array();
	if ( get_option( 'saiap_redirects_db_version' ) === SAIAP_REDIRECTS_DB_VERSION ) {
		$table = saiap_redirects_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named $wpdb->prefix plus a constant (saiap_redirects_table); caller value bound by prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$ours[] = saiap_redirects_shape( $row );
		}
	}

	$competing = saiap_redirects_host_is_competing( $host );

	$result = array(
		'redirects'            => $ours,
		'total'                => count( $ours ),
		'writable'             => ! $competing,
		'write_blocked_reason' => $competing
			? sprintf(
				/* translators: %s: redirect plugin slug. */
				__( 'A redirect plugin is active on this site (%s). ClearPost will not write a competing 301; create it there instead.', 'clearpost-simple-ai-auto-post' ),
				$host
			)
			: '',
		'note'                 => __( 'ClearPost redirects only fire on a URL that already 404s, and stop working while the plugin is deactivated.', 'clearpost-simple-ai-auto-post' ),
		'third_party'          => saiap_mcp_list_third_party_redirects( $host, $limit ),
	);

	return $result;
}

/**
 * Read whatever third-party redirect store is present, honestly.
 *
 * @param string $host  Detected host slug.
 * @param int    $limit Row cap.
 * @return array
 */
function saiap_mcp_list_third_party_redirects( $host, $limit ) {
	global $wpdb;

	$result = array(
		'host'               => $host,
		'read_status'        => 'none',
		'read_status_reason' => '',
		'redirects'          => array(),
		'total'              => 0,
	);

	if ( 'redirection' === $host ) {
		$table    = $wpdb->prefix . 'redirection_items';
		$readable = saiap_mcp_table_has_columns( $table, array( 'id', 'url', 'action_data', 'action_code', 'status' ) );
		if ( true !== $readable ) {
			$result['read_status']        = 'unreadable';
			$result['read_status_reason'] = $readable;
			return $result;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table name is built from $wpdb->prefix plus a literal and was validated above; the only caller value is bound by prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, url, action_data, action_code, status FROM `{$table}` ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );

		foreach ( (array) $rows as $row ) {
			$result['redirects'][] = array(
				'id'      => (int) $row['id'],
				'from'    => (string) $row['url'],
				'to'      => (string) $row['action_data'],
				'code'    => (int) $row['action_code'],
				'enabled' => ( 'enabled' === $row['status'] ),
			);
		}

		$result['read_status'] = 'read';
		$result['total']       = count( $result['redirects'] );
		return $result;
	}

	if ( 'rankmath' === $host ) {
		$table    = $wpdb->prefix . 'rank_math_redirections';
		$readable = saiap_mcp_table_has_columns( $table, array( 'id', 'sources', 'url_to', 'header_code', 'status' ) );
		if ( true !== $readable ) {
			$result['read_status']        = 'unreadable';
			$result['read_status_reason'] = $readable;
			return $result;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table name is built from $wpdb->prefix plus a literal and was validated above; the only caller value is bound by prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, sources, url_to, header_code, status FROM `{$table}` ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );

		foreach ( (array) $rows as $row ) {
			$sources  = maybe_unserialize( $row['sources'] );
			$patterns = array();
			foreach ( (array) $sources as $source ) {
				if ( is_array( $source ) && isset( $source['pattern'] ) ) {
					$patterns[] = (string) $source['pattern'];
				} elseif ( is_string( $source ) ) {
					$patterns[] = $source;
				}
			}

			$result['redirects'][] = array(
				'id'      => (int) $row['id'],
				'from'    => implode( ', ', $patterns ),
				'to'      => (string) $row['url_to'],
				'code'    => (int) $row['header_code'],
				'enabled' => ( 'active' === $row['status'] ),
			);
		}

		$result['read_status'] = 'read';
		$result['total']       = count( $result['redirects'] );
		return $result;
	}

	if ( 'none' === $host ) {
		$result['read_status']        = 'none';
		$result['read_status_reason'] = __( 'No third-party redirect plugin is active, so ClearPost is the only redirect store on this site.', 'clearpost-simple-ai-auto-post' );
		return $result;
	}

	$result['read_status']        = 'unreadable';
	$result['read_status_reason'] = sprintf(
		/* translators: %s: redirect host slug. */
		__( 'A redirect host is present (%s) but ClearPost does not read its store. Its redirects are NOT listed here, so treat this list as unknown rather than empty.', 'clearpost-simple-ai-auto-post' ),
		$host
	);

	return $result;
}

// -----------------------------------------------------------------------------
// Schema handler
//
// The JSON-LD lives in post meta and is printed in wp_head. It never enters
// post_content, so it never reaches the wp_kses_post() call in
// saiap_mcp_update_post() that CP-153 is about. That sanitizer is untouched:
// weakening it to let a <script> through the content path would be a security
// regression, and this ability does not need it.
// -----------------------------------------------------------------------------

/**
 * Meta key holding a post's ClearPost JSON-LD.
 */
const SAIAP_POST_SCHEMA_META_KEY = '_clearpost_schema';

/**
 * Will saiap_output_faq_schema() print a FAQPage block for this request?
 *
 * Mirrors that function's own guards (api-insert-post.php:521-541): singular
 * post, non-empty _clearpost_faq_schema meta, valid JSON. Two FAQPage blocks on
 * one URL is the duplicate this answers.
 *
 * @param int $post_id Post ID.
 * @return bool
 */
function saiap_mcp_faq_schema_will_print( $post_id ) {
	if ( ! function_exists( 'saiap_output_faq_schema' ) || ! is_singular( 'post' ) ) {
		return false;
	}

	$faq = get_post_meta( (int) $post_id, '_clearpost_faq_schema', true );
	if ( empty( $faq ) || ! is_string( $faq ) ) {
		return false;
	}

	json_decode( $faq );
	return JSON_ERROR_NONE === json_last_error();
}

/**
 * Remove every top-level node of a given @type from a decoded JSON-LD document.
 *
 * @param array  $decoded Decoded JSON-LD: one node, or a list of nodes.
 * @param string $type    The @type to drop.
 * @return array|null The remaining document, or null when nothing is left.
 */
function saiap_mcp_schema_drop_type( $decoded, $type ) {
	$is_single_node = isset( $decoded['@context'] ) || isset( $decoded['@type'] ) || isset( $decoded['@graph'] );

	if ( $is_single_node ) {
		$types = isset( $decoded['@type'] ) ? (array) $decoded['@type'] : array();
		return in_array( $type, $types, true ) ? null : $decoded;
	}

	$kept = array();
	foreach ( array_values( $decoded ) as $node ) {
		$types = ( is_array( $node ) && isset( $node['@type'] ) ) ? (array) $node['@type'] : array();
		if ( ! in_array( $type, $types, true ) ) {
			$kept[] = $node;
		}
	}

	return empty( $kept ) ? null : $kept;
}

/**
 * Print a post's ClearPost JSON-LD in the head of its own page.
 *
 * Same shape as saiap_output_faq_schema() in api-insert-post.php: read the meta,
 * decode it, and print a re-encode of the DECODED value, never the stored
 * string. The two renderers cannot both emit a FAQPage for one post; the older
 * FAQ meta wins and the matching node is dropped here.
 */
function saiap_output_post_schema() {
	if ( ! is_singular() ) {
		return;
	}

	$post_id = get_queried_object_id();
	if ( ! $post_id ) {
		return;
	}

	$raw = get_post_meta( $post_id, SAIAP_POST_SCHEMA_META_KEY, true );
	if ( empty( $raw ) || ! is_string( $raw ) ) {
		return;
	}

	$decoded = json_decode( $raw, true );
	if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
		return;
	}

	if ( saiap_mcp_faq_schema_will_print( $post_id ) ) {
		$decoded = saiap_mcp_schema_drop_type( $decoded, 'FAQPage' );
		if ( null === $decoded ) {
			return;
		}
	}

	// Re-encoding is what makes this safe to print unescaped. JSON_HEX_TAG
	// rewrites every angle bracket as a unicode escape, so a closing script tag
	// sitting inside any string value cannot break out. Note also the deliberate
	// absence of JSON_UNESCAPED_SLASHES, which the FAQ schema printer in
	// api-insert-post.php does pass.
	$json = wp_json_encode( $decoded, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE );
	if ( false === $json ) {
		return;
	}

	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $json is wp_json_encode output with JSON_HEX_TAG|JSON_HEX_AMP, so it cannot contain "<", ">" or "&".
	echo "\n" . '<script type="application/ld+json">' . $json . '</script>' . "\n";
}
add_action( 'wp_head', 'saiap_output_post_schema', 2 );

/**
 * Validate a JSON-LD document and return it as a canonical JSON string.
 *
 * @param mixed $schema Object, list of objects, or a JSON string of either.
 * @return string|WP_Error
 */
function saiap_mcp_normalize_post_schema( $schema ) {
	if ( is_string( $schema ) ) {
		$trimmed = trim( $schema );
		if ( '' === $trimmed ) {
			return new WP_Error( 'invalid_schema', __( 'schema is empty.', 'clearpost-simple-ai-auto-post' ) );
		}
		if ( false !== stripos( $trimmed, '<script' ) ) {
			return new WP_Error(
				'invalid_schema',
				__( 'Pass the JSON-LD object only, with no script wrapper. ClearPost adds the script tag itself when it prints the schema.', 'clearpost-simple-ai-auto-post' )
			);
		}
		$decoded = json_decode( $trimmed, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return new WP_Error(
				'invalid_schema',
				sprintf(
					/* translators: %s: JSON parser error message. */
					__( 'schema is not valid JSON: %s', 'clearpost-simple-ai-auto-post' ),
					json_last_error_msg()
				)
			);
		}
	} else {
		$decoded = $schema;
	}

	if ( ! is_array( $decoded ) || empty( $decoded ) ) {
		return new WP_Error( 'invalid_schema', __( 'schema must be a JSON-LD object, or a non-empty array of them.', 'clearpost-simple-ai-auto-post' ) );
	}

	$nodes = ( isset( $decoded['@context'] ) || isset( $decoded['@type'] ) || isset( $decoded['@graph'] ) )
		? array( $decoded )
		: array_values( $decoded );

	foreach ( $nodes as $index => $node ) {
		if ( ! is_array( $node ) ) {
			return new WP_Error(
				'invalid_schema',
				sprintf(
					/* translators: %d: zero-based index of the offending node. */
					__( 'schema node %d is not an object.', 'clearpost-simple-ai-auto-post' ),
					$index
				)
			);
		}
		if ( empty( $node['@context'] ) ) {
			return new WP_Error(
				'invalid_schema',
				sprintf(
					/* translators: %d: zero-based index of the offending node. */
					__( 'schema node %d has no @context. Add "@context": "https://schema.org".', 'clearpost-simple-ai-auto-post' ),
					$index
				)
			);
		}
		if ( empty( $node['@type'] ) && empty( $node['@graph'] ) ) {
			return new WP_Error(
				'invalid_schema',
				sprintf(
					/* translators: %d: zero-based index of the offending node. */
					__( 'schema node %d has neither @type nor @graph.', 'clearpost-simple-ai-auto-post' ),
					$index
				)
			);
		}
	}

	$json = wp_json_encode( $decoded, JSON_UNESCAPED_UNICODE );
	if ( false === $json ) {
		return new WP_Error( 'invalid_schema', __( 'schema could not be encoded as JSON.', 'clearpost-simple-ai-auto-post' ) );
	}

	if ( strlen( $json ) > 100000 ) {
		return new WP_Error( 'schema_too_large', __( 'schema is larger than 100 KB. Trim it: a head-level JSON-LD block this size is a page-weight problem, not structured data.', 'clearpost-simple-ai-auto-post' ) );
	}

	return $json;
}

/**
 * Collect every @type value in a decoded JSON-LD document, for the result.
 *
 * @param mixed $node Decoded JSON-LD.
 * @return string[]
 */
function saiap_mcp_collect_schema_types( $node ) {
	$types = array();
	if ( ! is_array( $node ) ) {
		return $types;
	}
	foreach ( $node as $key => $value ) {
		if ( '@type' === $key ) {
			foreach ( (array) $value as $type ) {
				if ( is_string( $type ) ) {
					$types[] = $type;
				}
			}
			continue;
		}
		if ( is_array( $value ) ) {
			$types = array_merge( $types, saiap_mcp_collect_schema_types( $value ) );
		}
	}
	return array_values( array_unique( $types ) );
}

/**
 * Handler: clearpost/set-post-schema
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function saiap_mcp_set_post_schema( $input = array() ) {
	$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
	if ( $post_id <= 0 ) {
		return new WP_Error( 'invalid_input', __( 'post_id is required and must be a positive integer.', 'clearpost-simple-ai-auto-post' ) );
	}

	$post = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error( 'not_found', __( 'Post not found.', 'clearpost-simple-ai-auto-post' ) );
	}
	// What lands here is printed in the public head of this post. edit_posts is
	// held by a Contributor, who may not edit this post at all.
	$allowed = saiap_mcp_require_edit_post( $post_id );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}

	$mode = isset( $input['mode'] ) ? sanitize_key( (string) $input['mode'] ) : 'replace';
	if ( ! in_array( $mode, array( 'replace', 'clear' ), true ) ) {
		return new WP_Error( 'invalid_input', __( 'mode must be "replace" or "clear".', 'clearpost-simple-ai-auto-post' ) );
	}

	$base = array(
		'post_id' => $post_id,
		'mode'    => $mode,
		'storage' => 'post_meta:' . SAIAP_POST_SCHEMA_META_KEY,
	);

	if ( 'clear' === $mode ) {
		delete_post_meta( $post_id, SAIAP_POST_SCHEMA_META_KEY );

		// Read back. delete_post_meta returns false when there was nothing to
		// delete, which is not a failure. The absence of the row is the claim.
		$still_there = get_post_meta( $post_id, SAIAP_POST_SCHEMA_META_KEY, true );
		if ( ! empty( $still_there ) ) {
			return new WP_Error( 'write_not_verified', __( 'The schema is still attached to this post after the delete.', 'clearpost-simple-ai-auto-post' ) );
		}

		return array_merge(
			$base,
			array(
				'stored' => false,
				'schema' => null,
				'bytes'  => 0,
				'types'  => array(),
			)
		);
	}

	if ( ! isset( $input['schema'] ) ) {
		return new WP_Error( 'invalid_input', __( 'schema is required unless mode is "clear".', 'clearpost-simple-ai-auto-post' ) );
	}

	$json = saiap_mcp_normalize_post_schema( $input['schema'] );
	if ( is_wp_error( $json ) ) {
		return $json;
	}

	update_post_meta( $post_id, SAIAP_POST_SCHEMA_META_KEY, wp_slash( $json ) );

	// update_post_meta returns false both on failure and on an unchanged value,
	// so it cannot be the status. Read the row back instead. This is the CP-154
	// shape: never report a write from its input.
	$stored = get_post_meta( $post_id, SAIAP_POST_SCHEMA_META_KEY, true );
	if ( ! is_string( $stored ) || $stored !== $json ) {
		return new WP_Error(
			'write_not_verified',
			__( 'The schema did not read back as written, so nothing is reported as saved.', 'clearpost-simple-ai-auto-post' )
		);
	}

	$types = saiap_mcp_collect_schema_types( json_decode( $stored, true ) );

	$result = array_merge(
		$base,
		array(
			'stored' => true,
			'schema' => $stored,
			'bytes'  => strlen( $stored ),
			'types'  => $types,
		)
	);

	// Say so rather than let the agent believe a FAQPage will render. The older
	// _clearpost_faq_schema meta already prints one for this post, and
	// saiap_output_post_schema() drops the duplicate node instead of emitting
	// two FAQPage blocks on one URL.
	if (
		in_array( 'FAQPage', $types, true )
		&& ! empty( get_post_meta( $post_id, '_clearpost_faq_schema', true ) )
	) {
		$result['faq_schema_conflict'] = true;
		$result['note']                = __( 'This post already carries FAQ schema from _clearpost_faq_schema, which wins. The FAQPage node you just stored will not be printed. Clear the older FAQ meta first if you want to replace it.', 'clearpost-simple-ai-auto-post' );
	}

	return $result;
}

// -----------------------------------------------------------------------------
// Drafts: move one to the Trash, and put it back (the Site Agent's trash_draft)
// -----------------------------------------------------------------------------

/**
 * Per-object delete gate: the sibling of saiap_mcp_require_edit_post().
 *
 * Moving a post to the Trash is a delete in WordPress's capability map
 * (delete_post), so that is the object capability checked. The Bearer path is
 * exempt for the same reason it is there: it is this site's own licence key.
 *
 * @param int $post_id Post or page ID.
 * @return true|WP_Error
 */
function saiap_mcp_require_delete_post( $post_id ) {
	$post_id = (int) $post_id;
	if ( saiap_mcp_bearer_authenticated() ) {
		return saiap_mcp_in_action_scope( $post_id );
	}
	if ( current_user_can( 'delete_post', $post_id ) ) {
		return true;
	}
	return new WP_Error(
		'cannot_delete_post',
		sprintf(
			/* translators: %d: post or page ID. */
			__( 'You are not allowed to move post %d to the Trash, so nothing was changed.', 'clearpost-simple-ai-auto-post' ),
			$post_id
		),
		array(
			'post_id' => $post_id,
			'status'  => 403,
		)
	);
}

/** The statuses these two abilities ever touch: a draft or a post waiting for review. Never anything published. */
function saiap_mcp_draft_statuses() {
	return array( 'draft', 'pending' );
}

/**
 * Register clearpost/trash-draft and clearpost/untrash-post.
 */
function saiap_register_mcp_draft_abilities() {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}

	wp_register_ability(
		'clearpost/trash-draft',
		array(
			'label'               => __( 'Move a draft to the Trash', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Moves ONE post or page whose status is draft or pending to the WordPress Trash, where it can be restored for the days the site sets in EMPTY_TRASH_DAYS. Refuses anything else: a published, scheduled or private post is never touched. Never deletes permanently: refuses when the site has the Trash turned off. Pass not_modified_since (GMT) to refuse a draft edited after that moment. The status is read back after the move, so trashed=true means it is in the Trash.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'post_id'            => array(
						'type'        => 'integer',
						'description' => 'The draft to move to the Trash.',
					),
					'not_modified_since' => array(
						'type'        => 'string',
						'description' => 'GMT time, "Y-m-d H:i:s" or ISO 8601. Refuse when the draft was modified after it.',
					),
				),
				'required'             => array( 'post_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'post_id, title, previous_status, status (read back), trashed, modified_gmt, trash_days, edit_url and trash_url.',
			),
			'execute_callback'    => 'saiap_mcp_trash_draft',
			'permission_callback' => 'saiap_mcp_can_manage_premium',
			'meta'                => array(
				// tools/list carries the site's Trash days, so the backend can name them before anything moves (0: off).
				'mcp' => array(
					'public' => true,
					'_meta'  => array( 'clearpost/trash_days' => saiap_trash_days() ),
				),
			),
		)
	);

	wp_register_ability(
		'clearpost/untrash-post',
		array(
			'label'               => __( 'Put a draft back from the Trash', 'clearpost-simple-ai-auto-post' ),
			'description'         => __( 'Restores ONE post or page from the Trash to the status it had before, only when that status was draft or pending. A post that was published before it was trashed is refused, so this can never publish anything. The status is read back, so restored=true means it is back as it was.', 'clearpost-simple-ai-auto-post' ),
			'category'            => 'clearpost',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'post_id' => array(
						'type'        => 'integer',
						'description' => 'The trashed post to put back.',
					),
				),
				'required'             => array( 'post_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'post_id, title, status (read back), previous_status, restored and edit_url.',
			),
			'execute_callback'    => 'saiap_mcp_untrash_post',
			'permission_callback' => 'saiap_mcp_can_manage_premium',
			'meta'                => array(
				'mcp' => array( 'public' => true ),
			),
		)
	);
}
add_action( 'wp_abilities_api_init', 'saiap_register_mcp_draft_abilities' );

/**
 * A GMT time from "Y-m-d H:i:s" or ISO 8601, as a Unix timestamp, or null.
 *
 * @param mixed $value Input.
 * @return int|null
 */
function saiap_mcp_gmt_timestamp( $value ) {
	if ( ! is_string( $value ) || '' === trim( $value ) ) {
		return null;
	}
	$v = trim( $value );
	if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v ) ) {
		$v .= ' UTC';
	}
	$ts = strtotime( $v );
	return false === $ts ? null : $ts;
}

/**
 * Handler: clearpost/trash-draft
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function saiap_mcp_trash_draft( $input = array() ) {
	$id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
	if ( $id <= 0 ) {
		return new WP_Error( 'invalid_input', __( 'post_id is required and must be a positive integer', 'clearpost-simple-ai-auto-post' ) );
	}
	$p = get_post( $id );
	if ( ! $p ) {
		return new WP_Error( 'not_found', __( 'Post not found', 'clearpost-simple-ai-auto-post' ), array( 'post_id' => $id ) );
	}
	if ( ! in_array( $p->post_type, array( 'post', 'page' ), true ) ) {
		return new WP_Error( 'unsupported_type', __( 'Only a post or a page can be moved to the Trash here.', 'clearpost-simple-ai-auto-post' ), array( 'post_id' => $id, 'post_type' => $p->post_type ) );
	}
	if ( ! in_array( $p->post_status, saiap_mcp_draft_statuses(), true ) ) {
		return new WP_Error( 'not_a_draft', __( 'This is not a draft, so it was not touched.', 'clearpost-simple-ai-auto-post' ), array( 'post_id' => $id, 'status' => $p->post_status ) );
	}
	$allowed = saiap_mcp_require_delete_post( $id );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$since = isset( $input['not_modified_since'] ) ? saiap_mcp_gmt_timestamp( $input['not_modified_since'] ) : null;
	if ( isset( $input['not_modified_since'] ) && null === $since ) {
		return new WP_Error( 'invalid_input', __( 'not_modified_since is not a time', 'clearpost-simple-ai-auto-post' ) );
	}
	$modified = strtotime( $p->post_modified_gmt . ' UTC' );
	if ( null !== $since && false !== $modified && $modified > $since ) {
		return new WP_Error( 'recently_edited', __( 'This draft was edited recently, so it was not touched.', 'clearpost-simple-ai-auto-post' ), array( 'post_id' => $id, 'modified_gmt' => $p->post_modified_gmt ) );
	}
	// With the Trash off, wp_trash_post() deletes for good. That is never what this does.
	if ( ! defined( 'EMPTY_TRASH_DAYS' ) || ! EMPTY_TRASH_DAYS ) {
		return new WP_Error( 'trash_disabled', __( 'This site has the Trash turned off, so moving the draft there would delete it for good. Nothing was changed.', 'clearpost-simple-ai-auto-post' ), array( 'post_id' => $id ) );
	}

	$edit_url = (string) get_edit_post_link( $id, 'raw' );
	$previous = $p->post_status;
	wp_trash_post( $id );
	clean_post_cache( $id );
	$after = get_post( $id );
	$status = $after ? $after->post_status : '';

	return array(
		'post_id'         => $id,
		'title'           => $p->post_title,
		'previous_status' => $previous,
		'status'          => $status,
		'trashed'         => 'trash' === $status,
		'modified_gmt'    => $p->post_modified_gmt,
		'trash_days'      => (int) EMPTY_TRASH_DAYS,
		'edit_url'        => $edit_url,
		'trash_url'       => admin_url( 'edit.php?post_status=trash&post_type=' . $p->post_type ),
	);
}

/**
 * How many days this site's Trash keeps a post (EMPTY_TRASH_DAYS), or 0 when the Trash is off or unknown.
 *
 * @return int
 */
function saiap_trash_days() {
	return defined( 'EMPTY_TRASH_DAYS' ) ? max( 0, (int) EMPTY_TRASH_DAYS ) : 0;
}

/**
 * Handler: clearpost/untrash-post
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function saiap_mcp_untrash_post( $input = array() ) {
	$id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
	if ( $id <= 0 ) {
		return new WP_Error( 'invalid_input', __( 'post_id is required and must be a positive integer', 'clearpost-simple-ai-auto-post' ) );
	}
	$p = get_post( $id );
	if ( ! $p ) {
		return new WP_Error( 'not_found', __( 'Post not found', 'clearpost-simple-ai-auto-post' ), array( 'post_id' => $id ) );
	}
	if ( 'trash' !== $p->post_status ) {
		return new WP_Error( 'not_in_trash', __( 'This post is not in the Trash.', 'clearpost-simple-ai-auto-post' ), array( 'post_id' => $id, 'status' => $p->post_status ) );
	}
	$previous = (string) get_post_meta( $id, '_wp_trash_meta_status', true );
	if ( ! in_array( $previous, saiap_mcp_draft_statuses(), true ) ) {
		return new WP_Error( 'not_a_draft', __( 'This was not a draft before it went to the Trash, so it is left there.', 'clearpost-simple-ai-auto-post' ), array( 'post_id' => $id, 'previous_status' => $previous ) );
	}
	$allowed = saiap_mcp_require_delete_post( $id );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}

	$force = function () use ( $previous ) {
		return $previous;
	};
	add_filter( 'wp_untrash_post_status', $force, 99 );
	wp_untrash_post( $id );
	remove_filter( 'wp_untrash_post_status', $force, 99 );
	// WordPress restores only a non-empty desired slug. A draft never saved with one would come back named
	// "__trashed" (and later publish at /__trashed/), with a _wp_desired_post_slug row it never had. Put back
	// exactly the slug it had, empty included, straight to the row so nothing regenerates it.
	$now = get_post( $id );
	if ( $now && '__trashed' === substr( $now->post_name, -9 ) ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- written straight to the row so wp_update_post's slug logic cannot regenerate it; clean_post_cache() below clears the cache.
		$wpdb->update( $wpdb->posts, array( 'post_name' => (string) get_post_meta( $id, '_wp_desired_post_slug', true ) ), array( 'ID' => $id ) );
	}
	delete_post_meta( $id, '_wp_desired_post_slug' );
	clean_post_cache( $id );
	$after  = get_post( $id );
	$status = $after ? $after->post_status : '';

	return array(
		'post_id'         => $id,
		'title'           => $p->post_title,
		'status'          => $status,
		'previous_status' => $previous,
		'restored'        => $status === $previous,
		'edit_url'        => (string) get_edit_post_link( $id, 'raw' ),
	);
}
