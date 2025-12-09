<?php
// If uninstall not called from WordPress, exit
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Delete plugin options
delete_option( 'saiap_openai_api_key' );
delete_option( 'saiap_ai_prompt' );
delete_option( 'saiap_openai_model' );
delete_option( 'saiap_post_type' );
delete_option( 'saiap_link_field_name' );
delete_option( 'saiap_license_key' );
delete_option( 'saiap_anthropic_api_key' );
delete_option( 'saiap_default_provider' );
delete_option( 'saiap_anthropic_model' );
delete_option( 'saiap_gemini_api_key' );
delete_option( 'saiap_gemini_model' );
delete_option( 'saiap_tracking_notice_shown' );
delete_option( 'saiap_activation_data' );
delete_option( 'saiap_db_version' );
delete_option( 'saiap_enable_prompt_history' );
delete_option( 'saiap_context_post_limit' );
delete_option( 'saiap_context_post_age' );
delete_option( 'saiap_tracking_consent' );
delete_option( 'saiap_site_context' );
delete_option( 'saiap_context_last_updated' );
delete_option( 'saiap_context_cache' );
delete_option( 'saiap_custom_site_context' );

// Delete transients
delete_transient( 'saiap_show_tracking_notice' );
delete_transient( 'saiap_license_last_check' );
delete_transient( 'saiap_site_context_data' );

// Drop custom database tables
global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}saiap_prompts" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}saiap_prompt_posts" );
