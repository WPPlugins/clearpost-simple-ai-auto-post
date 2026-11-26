<?php
// If uninstall not called from WordPress, exit
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Delete plugin options - AI providers
delete_option( 'saiap_openai_api_key' );
delete_option( 'saiap_openai_model' );
delete_option( 'saiap_anthropic_api_key' );
delete_option( 'saiap_anthropic_model' );
delete_option( 'saiap_gemini_api_key' );
delete_option( 'saiap_gemini_model' );
delete_option( 'saiap_default_provider' );
delete_option( 'saiap_model' );

// Delete plugin options - content settings
delete_option( 'saiap_ai_prompt' );
delete_option( 'saiap_post_type' );
delete_option( 'saiap_link_field_name' );
delete_option( 'saiap_enable_prompt_history' );
delete_option( 'saiap_posts_per_week' );
delete_option( 'saiap_review_before_publish' );
delete_option( 'saiap_autopilot_enabled' );

// Delete plugin options - site context
delete_option( 'saiap_site_context' );
delete_option( 'saiap_custom_site_context' );
delete_option( 'saiap_context_cache' );
delete_option( 'saiap_context_last_updated' );
delete_option( 'saiap_context_post_limit' );
delete_option( 'saiap_context_post_age' );
delete_option( 'saiap_context_auto_loaded' );

// Delete plugin options - notifications
delete_option( 'saiap_notify_on_schedule' );
delete_option( 'saiap_notify_recipients' );

// Delete plugin options - tracking/analytics
delete_option( 'saiap_tracking_consent' );
delete_option( 'saiap_tracking_notice_shown' );
delete_option( 'saiap_tracking_prompt_shown' );

// Delete plugin options - licensing
delete_option( 'saiap_license_key' );
delete_option( 'saiap_trial_email' );
delete_option( 'saiap_license_invalid' );
delete_option( 'saiap_subscription' );
delete_option( 'saiap_plan_price' );
delete_option( 'saiap_activation_data' );

// Delete plugin options - versioning
delete_option( 'saiap_db_version' );
delete_option( 'saiap_last_version_seen' );

// Delete trial/onboarding options
delete_option( 'saiap_trial_status' );
delete_option( 'saiap_comeback_offer_until' );
delete_option( 'saiap_trial_started_at' );
delete_option( 'saiap_trial_expires_at' );
delete_option( 'saiap_trial_license_key' );
delete_option( 'saiap_trial_source' );
delete_option( 'saiap_trial_onboarding_dismissed' );
delete_option( 'saiap_onboarding_wizard_data' );
delete_option( 'saiap_onboarding_dismissed' );
delete_option( 'saiap_premium_onboarding_dismissed' );
// Every older plugin's premium checklist option (2.x left saiap_premium_onboarding_step2_done behind, N10).
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall: finds every option with this prefix so each can be deleted; no core API lists options by prefix.
foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'saiap_premium_onboarding_' ) . '%' ) ) as $saiap_option ) {
	delete_option( $saiap_option );
}
delete_option( 'saiap_setup_triggered_at' );
// The review asks' period anchor (review-prompt.php): a reinstall starts like a new site.
delete_option( 'saiap_review_period_start' );
delete_option( 'saiap_review_lapsed_at' );
delete_option( 'saiap_setup_refused_at' );
delete_option( 'saiap_setup_refusal_reason' );
delete_option( 'saiap_setup_complete' );
delete_option( 'saiap_first_post_created' );
delete_option( 'saiap_first_post_confirmed' );
delete_option( 'saiap_setup_completed_at' );
delete_option( 'saiap_web_wizard_data' );
delete_option( 'saiap_wizard_prefill_data' );

// Delete plugin options - AEO/head code
delete_option( 'saiap_custom_head_code' );

// Delete plugin options - the site agent's Settings
delete_option( 'saiap_agent_taken_back' );
delete_option( 'saiap_agent_previewed' );

// Delete what the 3.0 site agent stores
// What the agent showed on pages with no SEO plugin: nothing comes back on reinstall.
delete_post_meta_by_key( '_clearpost_seo_render_title' );
delete_post_meta_by_key( '_clearpost_seo_render_description' );
// The hreflang pairs of "Both" versions (translations.php).
delete_post_meta_by_key( '_clearpost_hreflang' );
delete_post_meta_by_key( '_clearpost_hreflang_via' );
// Per-post JSON-LD and "allowed to publish" marks (mcp-abilities.php).
delete_post_meta_by_key( '_clearpost_schema' );
delete_post_meta_by_key( '_saiap_allowed_publish' );
// Her site collects (site-collect.php).
foreach ( array( 'saiap_collect_done', 'saiap_collect_lock', 'saiap_collect_pending', 'saiap_collect_snapshot_at', 'saiap_collect_full_at' ) as $saiap_collect_option ) {
	delete_option( $saiap_collect_option );
}
wp_clear_scheduled_hook( 'saiap_collect_check_in' );
// The chat's saved copy, its unsent outbox and the reconnect secret (agent-saved-copy.php), the MCP address's last use,
// the admin's language for setup, and the version marks behind the "tabs moved" note.
foreach ( array( 'saiap_agent_saved_copy', 'saiap_agent_site_copy', 'saiap_agent_outbox', 'saiap_reconnect_claim', 'saiap_mcp_last_used', 'saiap_setup_admin_locale', 'saiap_tabs_changed_note', 'saiap_last_version' ) as $saiap_agent_option ) {
	delete_option( $saiap_agent_option );
}
// Each user's chat and dashboard visit marks.
foreach ( array( 'saiap_chat_last_seen', 'saiap_chat_visit_from', 'saiap_dashboard_visit_day' ) as $saiap_user_key ) {
	delete_metadata( 'user', 0, $saiap_user_key, '', true );
}
// Redirects the agent set (mcp-abilities.php).
delete_option( 'saiap_redirects_db_version' );
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall: drops the plugin's own redirects table.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}clearpost_redirects" );
foreach ( array( 'saiap_collect_unsupported', 'saiap_collect_recent', 'saiap_google_orders', 'saiap_google_orders_tried', 'saiap_checkout_opened', 'saiap_conversion_sync_tried', 'saiap_publish_sync_tried', 'saiap_mcp_expired_recheck', 'saiap_plan_price_tried', 'saiap_premium_plan_lead', 'saiap_usage', 'saiap_usage_back', 'saiap_start_proof' ) as $saiap_transient ) {
	delete_transient( $saiap_transient );
}
wp_clear_scheduled_hook( 'saiap_conversion_sync' );
wp_clear_scheduled_hook( 'saiap_mcp_expired_recheck' );
wp_clear_scheduled_hook( 'saiap_refresh_plan_price' );

// Delete transients
delete_transient( 'saiap_show_tracking_notice' );
delete_transient( 'saiap_license_last_check' );
delete_transient( 'saiap_site_context_data' );
delete_transient( 'saiap_activation_redirect' );
delete_transient( 'saiap_models_registry_v1' );
delete_transient( 'saiap_show_trial_update_notice' );
delete_transient( 'saiap_calendar_items_count' );

// Drop custom database tables
global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}saiap_prompts" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall: drops the plugin's own prompt history table.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}saiap_prompt_posts" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall: drops the plugin's own prompt history table.
