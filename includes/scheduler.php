<?php
/**
 * Post Scheduler Functionality
 *
 * This file contains all functions related to the post scheduling feature.
 *
 * @package Simple_Ai_Auto_Post
 * @since 1.2.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Render the Post Scheduler tab.
 */
function saiap_render_scheduler_tab() {
    ?>
    <div class="saiap-scheduler-page">
        <div class="scheduler-grid">
            <?php for ( $i = 0; $i < 7; $i++ ) : ?>
                <?php
                $date = new DateTime( "+$i days", new DateTimeZone( 'UTC' ) );
                // Adjust to site's timezone for display
                $site_date = new DateTime( $date->format( 'Y-m-d' ), new DateTimeZone( wp_timezone_string() ) );
                ?>
                <div class="day-column">
                    <div class="day-header">
                        <div class="day-name"><?php echo esc_html( $site_date->format( 'l' ) ); ?></div>
                        <div class="day-date"><?php echo esc_html( $site_date->format( 'F j' ) ); ?></div>
                    </div>
                    <div class="prompt-card-wrapper" data-date="<?php echo esc_attr( $site_date->format( 'Y-m-d' ) ); ?>">
                        <!-- Prompts will be loaded here via JavaScript -->
                        <div class="prompt-card empty">
                            <div class="prompt-content">
                                <p><?php esc_html_e( 'No prompt scheduled.', 'clearpost-simple-ai-auto-post' ); ?></p>
                            </div>
                            <div class="prompt-actions">
                                <button class="button-secondary edit-prompt"><?php esc_html_e( 'Add', 'clearpost-simple-ai-auto-post' ); ?></button>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endfor; ?>
        </div>

        <!-- Modal for editing/adding prompts -->
        <div id="saiap-scheduler-modal" class="saiap-modal" style="display: none;">
            <div class="saiap-modal-content">
                <h2 id="saiap-modal-title"><?php esc_html_e( 'Edit Prompt', 'clearpost-simple-ai-auto-post' ); ?></h2>
                <form id="saiap-scheduler-form">
                    <input type="hidden" id="saiap-modal-prompt-id" value="">
                    <input type="hidden" id="saiap-modal-date" value="">
                    <textarea id="saiap-modal-prompt-text" rows="5" placeholder="<?php esc_attr_e( 'Enter your post prompt here...', 'clearpost-simple-ai-auto-post' ); ?>"></textarea>
                    <div class="saiap-modal-actions">
                        <button type="button" class="button-secondary" id="saiap-modal-cancel"><?php esc_html_e( 'Cancel', 'clearpost-simple-ai-auto-post' ); ?></button>
                        <button type="submit" class="button-primary" id="saiap-modal-save"><?php esc_html_e( 'Save Prompt', 'clearpost-simple-ai-auto-post' ); ?></button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <div class="saiap-research-agent-card">
        <h3><?php esc_html_e( 'Research Agent', 'clearpost-simple-ai-auto-post' ); ?></h3>
        <p><?php esc_html_e( 'Let our AI research agent fill your content calendar with relevant post ideas.', 'clearpost-simple-ai-auto-post' ); ?></p>
        <textarea id="saiap-research-prompt" rows="3" placeholder="<?php esc_attr_e( 'e.g., "Find trending topics about AI in marketing"', 'clearpost-simple-ai-auto-post' ); ?>"></textarea>
        <div id="saiap-research-recos" class="saiap-research-recos" style="margin: 8px 0 12px; display: flex; gap: 8px; flex-wrap: wrap;"></div>
        <button id="saiap-fill-calendar-btn" class="button-primary"><?php esc_html_e( 'Fill Calendar', 'clearpost-simple-ai-auto-post' ); ?></button>
    </div>
    <div id="saiap-research-results" class="saiap-research-results-panel">
        <!-- Research results will be displayed here -->
    </div>
    <?php
}

/**
 * AJAX handler to fetch the scheduled prompts from the premium API.
 */
function saiap_ajax_get_schedule() {
    check_ajax_referer( 'saiap_scheduler_nonce', 'nonce' );

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( 'Unauthorized' );
    }

    $license_key = get_option( 'saiap_license_key' );
    $domain = saiap_get_server_host();

    if ( empty( $license_key ) ) {
        wp_send_json_error( 'Missing license key.' );
    }

    $url = add_query_arg(
        array(
            'license_key' => $license_key,
            'domain'      => $domain,
        ),
        'https://saiap.gopurposego.com/api/prompts/list'
    );

    $response = wp_remote_get( $url, array( 'timeout' => 15 ) );

    if ( is_wp_error( $response ) ) {
        wp_send_json_error( $response->get_error_message() );
    }

    $body = wp_remote_retrieve_body( $response );
    $data = json_decode( $body, true );

    if ( wp_remote_retrieve_response_code( $response ) !== 200 ) {
        wp_send_json_error( $data );
    }

    wp_send_json_success( $data['prompts'] );
}
add_action( 'wp_ajax_saiap_get_schedule', 'saiap_ajax_get_schedule' );

/**
 * AJAX handler to update a scheduled prompt.
 */
function saiap_ajax_update_prompt() {
    check_ajax_referer( 'saiap_scheduler_nonce', 'nonce' );

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( 'Unauthorized' );
    }

    $prompt_id = isset( $_POST['prompt_id'] ) ? sanitize_text_field( wp_unslash( $_POST['prompt_id'] ) ) : '';
    $prompt_text = isset( $_POST['prompt_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['prompt_text'] ) ) : '';

    if ( empty( $prompt_id ) || empty( $prompt_text ) ) {
        wp_send_json_error( 'Missing prompt ID or text.' );
    }

    $license_key = get_option( 'saiap_license_key' );
    $domain = saiap_get_server_host();

    $url = 'https://saiap.gopurposego.com/api/prompts/update/' . $prompt_id;
    $response = wp_remote_request( $url, array(
        'method'  => 'PUT',
        'headers' => array( 'Content-Type' => 'application/json' ),
        'body'    => wp_json_encode( array(
            'license_key' => $license_key,
            'domain'      => $domain,
            'prompt'      => $prompt_text,
        ) ),
        'timeout' => 15,
    ) );

    if ( is_wp_error( $response ) ) {
        wp_send_json_error( $response->get_error_message() );
    }

    $body = wp_remote_retrieve_body( $response );
    $data = json_decode( $body, true );

    if ( wp_remote_retrieve_response_code( $response ) !== 200 ) {
        wp_send_json_error( $data );
    }

    wp_send_json_success( $data['prompt'] );
}
add_action( 'wp_ajax_saiap_update_prompt', 'saiap_ajax_update_prompt' );

/**
 * AJAX handler to regenerate a scheduled prompt.
 */
function saiap_ajax_regenerate_prompt() {
    check_ajax_referer( 'saiap_scheduler_nonce', 'nonce' );

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( 'Unauthorized' );
    }

    $prompt_id = isset( $_POST['prompt_id'] ) ? sanitize_text_field( wp_unslash( $_POST['prompt_id'] ) ) : '';

    if ( empty( $prompt_id ) ) {
        wp_send_json_error( 'Missing prompt ID.' );
    }

    $license_key = get_option( 'saiap_license_key' );
    $domain = saiap_get_server_host();

    $url = 'https://saiap.gopurposego.com/api/prompts/regenerate/' . $prompt_id;
    $response = wp_remote_post( $url, array(
        'headers' => array( 'Content-Type' => 'application/json' ),
        'body'    => wp_json_encode( array(
            'license_key' => $license_key,
            'domain'      => $domain,
        ) ),
        'timeout' => 30, // Regeneration can take longer
    ) );

    if ( is_wp_error( $response ) ) {
        wp_send_json_error( $response->get_error_message() );
    }

    $body = wp_remote_retrieve_body( $response );
    $data = json_decode( $body, true );

    if ( wp_remote_retrieve_response_code( $response ) !== 200 ) {
        wp_send_json_error( $data );
    }

    wp_send_json_success( $data['prompt'] );
}
add_action( 'wp_ajax_saiap_regenerate_prompt', 'saiap_ajax_regenerate_prompt' );

/**
 * AJAX handler to create a new scheduled prompt.
 */
function saiap_ajax_create_prompt() {
    check_ajax_referer( 'saiap_scheduler_nonce', 'nonce' );

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( 'Unauthorized' );
    }

    $prompt_text = isset( $_POST['prompt_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['prompt_text'] ) ) : '';
    $scheduled_date = isset( $_POST['scheduled_date'] ) ? sanitize_text_field( wp_unslash( $_POST['scheduled_date'] ) ) : '';

    if ( empty( $prompt_text ) || empty( $scheduled_date ) ) {
        wp_send_json_error( 'Missing prompt text or scheduled date.' );
    }

    $license_key = get_option( 'saiap_license_key' );
    $domain = saiap_get_server_host();

    // The API expects a full ISO 8601 timestamp. We'll append a time.
    // We'll use the site's timezone to interpret the date. If the chosen time for today
    // has already passed, schedule a few minutes in the future so it appears in the list window.
    $site_tz = new DateTimeZone( wp_timezone_string() );
    $scheduled_at_datetime = new DateTime( $scheduled_date . ' 10:00:00', $site_tz );
    $now_site = new DateTime( 'now', $site_tz );
    if ( $scheduled_at_datetime <= $now_site ) {
        $scheduled_at_datetime = ( clone $now_site )->modify( '+5 minutes' );
    }
    
    $url = 'https://saiap.gopurposego.com/api/prompts/generate';
    $response = wp_remote_post( $url, array(
        'headers' => array( 'Content-Type' => 'application/json' ),
        'body'    => wp_json_encode( array(
            'license_key'  => $license_key,
            'domain'       => $domain,
            'prompt'       => $prompt_text,
            'scheduled_at' => $scheduled_at_datetime->format( DateTime::ATOM ), // ISO8601 format
        ) ),
        'timeout' => 15,
    ) );

    if ( is_wp_error( $response ) ) {
        wp_send_json_error( $response->get_error_message() );
    }

    $body = wp_remote_retrieve_body( $response );
    $data = json_decode( $body, true );

    if ( ! in_array( wp_remote_retrieve_response_code( $response ), array( 200, 201 ), true ) ) {
        wp_send_json_error( $data );
    }

    wp_send_json_success( $data['prompt'] );
}
add_action( 'wp_ajax_saiap_create_prompt', 'saiap_ajax_create_prompt' );

/**
 * AJAX handler to generate research ideas.
 */
function saiap_ajax_generate_research() {
    check_ajax_referer( 'saiap_scheduler_nonce', 'nonce' );

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( 'Unauthorized' );
    }

    $prompt = isset( $_POST['prompt'] ) ? sanitize_textarea_field( wp_unslash( $_POST['prompt'] ) ) : '';

    if ( empty( $prompt ) ) {
        wp_send_json_error( 'Missing research prompt.' );
    }

    $license_key = get_option( 'saiap_license_key' );
    $domain = saiap_get_server_host();
    $site_context_data = get_option( 'saiap_site_context_data' );

    $site_context_string = '';
    if ( is_array( $site_context_data ) && ! empty( $site_context_data ) ) {
        $context_parts = array();
        if ( ! empty( $site_context_data['summary'] ) ) {
            $context_parts[] = 'Summary: ' . $site_context_data['summary'];
        }
        if ( ! empty( $site_context_data['topics'] ) && is_array( $site_context_data['topics'] ) ) {
            $context_parts[] = 'Topics: ' . implode( ', ', $site_context_data['topics'] );
        }
        $site_context_string = implode( "\n", $context_parts );
    }

    $token_url = 'https://saiap.gopurposego.com/api/research/token';
    $token_resp = wp_remote_post( $token_url, array(
        'headers' => array( 'Content-Type' => 'application/json' ),
        'body'    => wp_json_encode( array(
            'license_key' => $license_key,
            'domain'      => $domain,
        ) ),
        'timeout' => 15,
    ) );

    if ( is_wp_error( $token_resp ) ) {
        wp_send_json_error( $token_resp->get_error_message() );
    }
    $token_body = json_decode( wp_remote_retrieve_body( $token_resp ), true );
    if ( wp_remote_retrieve_response_code( $token_resp ) !== 200 || empty( $token_body['token'] ) ) {
        wp_send_json_error( $token_body );
    }

    // Fallback path: use non-streaming one-shot call when streaming is unavailable or fails
    $url = 'https://saiap.gopurposego.com/api/research/generate';
    $response = wp_remote_post( $url, array(
        'headers' => array( 'Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $token_body['token'] ),
        'body'    => wp_json_encode( array(
            'license_key'  => $license_key,
            'domain'       => $domain,
            'prompt'       => $prompt,
            'siteContext'  => $site_context_string,
        ) ),
        'timeout' => 90, // Temporary bump
    ) );

    if ( is_wp_error( $response ) ) {
        wp_send_json_error( $response->get_error_message() );
    }

    $body = wp_remote_retrieve_body( $response );
    $data = json_decode( $body, true );

    if ( ! in_array( wp_remote_retrieve_response_code( $response ), array( 200, 201 ), true ) ) {
        wp_send_json_error( $data );
    }

    wp_send_json_success( $data['data'] );
}
add_action( 'wp_ajax_saiap_generate_research', 'saiap_ajax_generate_research' );

/**
 * AJAX handler to fetch research topic recommendations (3 max).
 * Tries premium ideas endpoint; falls back to local site context topics.
 */
function saiap_get_research_recommendations() {
    check_ajax_referer( 'saiap_scheduler_nonce', 'nonce' );

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( 'Unauthorized' );
    }

    $license_key = get_option( 'saiap_license_key' );
    $domain      = saiap_get_server_host();

    $topics = array();

    if ( ! empty( $license_key ) ) {
        $url      = 'https://saiap.gopurposego.com/api/ideas/generate';
        $response = wp_remote_post( $url, array(
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body'    => wp_json_encode( array(
                'license_key' => $license_key,
                'domain'      => $domain,
            ) ),
            'timeout' => 20,
        ) );

        if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
            $body = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( isset( $body['ideas'] ) && is_array( $body['ideas'] ) ) {
                foreach ( $body['ideas'] as $idea ) {
                    if ( isset( $idea['title'] ) && $idea['title'] ) {
                        $topics[] = sanitize_text_field( $idea['title'] );
                    }
                    if ( count( $topics ) >= 3 ) {
                        break;
                    }
                }
            }
        }
    }

    if ( empty( $topics ) ) {
        $site_context_data = get_option( 'saiap_site_context_data' );
        if ( is_array( $site_context_data ) && ! empty( $site_context_data['topics'] ) && is_array( $site_context_data['topics'] ) ) {
            $topics = array_slice( array_map( 'sanitize_text_field', $site_context_data['topics'] ), 0, 3 );
        }
    }

    if ( empty( $topics ) ) {
        wp_send_json_error( 'No recommendations available.' );
    }

    wp_send_json_success( array( 'topics' => array_values( $topics ) ) );
}
add_action( 'wp_ajax_saiap_get_research_recommendations', 'saiap_get_research_recommendations' );

/**
 * AJAX handler to fetch a short-lived research stream token for the browser.
 */
function saiap_ajax_get_stream_token() {
    check_ajax_referer( 'saiap_scheduler_nonce', 'nonce' );

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( 'Unauthorized' );
    }

    $license_key = get_option( 'saiap_license_key' );
    $domain      = saiap_get_server_host();

    if ( empty( $license_key ) ) {
        wp_send_json_error( 'Missing license key.' );
    }

    $token_url = 'https://saiap.gopurposego.com/api/research/token';
    $token_resp = wp_remote_post( $token_url, array(
        'headers' => array( 'Content-Type' => 'application/json' ),
        'body'    => wp_json_encode( array(
            'license_key' => $license_key,
            'domain'      => $domain,
        ) ),
        'timeout' => 15,
    ) );

    if ( is_wp_error( $token_resp ) ) {
        wp_send_json_error( $token_resp->get_error_message() );
    }

    $code = wp_remote_retrieve_response_code( $token_resp );
    $body = json_decode( wp_remote_retrieve_body( $token_resp ), true );

    if ( 200 !== $code || empty( $body['token'] ) ) {
        wp_send_json_error( $body );
    }

    wp_send_json_success( array(
        'token'    => $body['token'],
        'domain'   => $domain,
        'base_url' => 'https://saiap.gopurposego.com',
    ) );
}
add_action( 'wp_ajax_saiap_get_stream_token', 'saiap_ajax_get_stream_token' );

/**
 * Schedule the daily cron job for generating posts.
 */
function saiap_schedule_daily_post_generation() {
    if ( ! wp_next_scheduled( 'saiap_generate_scheduled_post' ) ) {
        // Schedule to run daily
        wp_schedule_event( strtotime( '10:00:00' ), 'daily', 'saiap_generate_scheduled_post' );
    }
}
add_action( 'init', 'saiap_schedule_daily_post_generation' );

/**
 * The main function for the daily cron job.
 *
 * This function will be responsible for fetching due prompts
 * and creating posts from them.
 */
function saiap_do_generate_scheduled_post() {
    $license_key = get_option( 'saiap_license_key' );
    $domain = saiap_get_server_host();

    // 1. Fetch today's scheduled prompts
    $url = add_query_arg(
        array(
            'license_key' => $license_key,
            'domain'      => $domain,
        ),
        'https://saiap.gopurposego.com/api/prompts/list/today'
    );

    $response = wp_remote_get( $url, array( 'timeout' => 15 ) );

    if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
        // Exit if unable to fetch scheduled prompts
        return;
    }

    $prompts = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( empty( $prompts['prompts'] ) ) {
        return;
    }

    // 2. Loop through prompts and generate posts
    foreach ( $prompts['prompts'] as $prompt ) {
        $status_to_set = 'completed';
        try {
            // Use default provider and model settings for generation
            $provider = get_option( 'saiap_default_provider', 'openai' );
            $model = get_option( "saiap_{$provider}_model" );

            $args = array(
                'prompt'        => $prompt['prompt'],
                'provider'      => $provider,
                'model'         => $model,
                'post_type'     => get_option( 'saiap_post_type', 'post' ),
                'title'         => '', // Let the orchestrator generate it
                'custom_fields' => array(), 
            );

            $result = saiap_orchestrate_post_creation( $args );
            
            if ( is_wp_error( $result ) ) {
                $status_to_set = 'failed';
            }

        } catch ( Exception $e ) {
            $status_to_set = 'failed';
        }

        // 3. Update the prompt status on the premium service
        $update_url = 'https://saiap.gopurposego.com/api/prompts/update/' . $prompt['id'] . '/status';
        wp_remote_request( $update_url, array(
            'method'  => 'PUT',
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body'    => wp_json_encode( array(
                'license_key' => $license_key,
                'domain'      => $domain,
                'status'      => $status_to_set,
            ) ),
            'timeout' => 15,
        ) );
    }
}
add_action( 'saiap_generate_scheduled_post', 'saiap_do_generate_scheduled_post' ); 