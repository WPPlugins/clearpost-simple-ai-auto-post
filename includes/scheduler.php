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
    // The exact time isn't critical for the day-based scheduler, but the API needs it.
    // We'll use the site's timezone to interpret the date.
    $scheduled_at_datetime = new DateTime( $scheduled_date . ' 10:00:00', new DateTimeZone( wp_timezone_string() ) );
    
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
 * Schedule the daily cron job for generating posts.
 */
function saiap_schedule_daily_post_generation() {
    if ( ! wp_next_scheduled( 'saiap_generate_scheduled_post' ) ) {
        // Schedule to run daily at a time that's less likely to be busy.
        wp_schedule_event( strtotime( '03:00:00' ), 'daily', 'saiap_generate_scheduled_post' );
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