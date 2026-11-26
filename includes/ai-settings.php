<?php
/**
 * AI Settings
 *
 * This file contains all AI settings functionality.
 *
 * @package Simple_Ai_Auto_Post
 * @since 1.0.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

// Make sure this file is being included by a parent file.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enqueue the script for the AI settings
 */
function saiap_enqueue_ai_settings_script() {
	wp_enqueue_script( 'saiap-admin-js', plugin_dir_url( dirname( __FILE__ ) ) . 'assets/js/admin.js', array( 'jquery' ), '1.0.0', true );
}

/**
 * AJAX callback for saving API keys
 */
function saiap_save_api_keys_callback() {
	// Check if the AJAX request is properly formed
	if ( empty( $_POST ) ) {
		wp_send_json_error( 'No data received. Please try again.' );
		return;
	}

	// Check nonce for security
	if ( ! isset( $_POST['saiap_api_keys_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['saiap_api_keys_nonce'] ) ), 'saiap_save_api_keys_action' ) ) {
		wp_send_json_error( 'Security check failed' );
		return;
	}

	// Get the values from the form
	$openai_api_key    = isset( $_POST['saiap_openai_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['saiap_openai_api_key'] ) ) : '';
	$anthropic_api_key = isset( $_POST['saiap_anthropic_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['saiap_anthropic_api_key'] ) ) : '';
	$gemini_api_key    = isset( $_POST['saiap_gemini_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['saiap_gemini_api_key'] ) ) : '';
	$default_provider  = isset( $_POST['saiap_default_provider'] ) ? sanitize_text_field( wp_unslash( $_POST['saiap_default_provider'] ) ) : (string) get_option( 'saiap_default_provider', 'openai' );
	// "Which model writes" under Settings, More (D3, own key only): "provider:model_id".
	$model_choice = isset( $_POST['saiap_model'] ) ? sanitize_text_field( wp_unslash( $_POST['saiap_model'] ) ) : '';
	if ( false !== strpos( $model_choice, ':' ) ) {
		list( $choice_provider, $choice_model ) = explode( ':', $model_choice, 2 );
		if ( in_array( $choice_provider, array( 'openai', 'anthropic', 'gemini' ), true ) ) {
			$default_provider                       = $choice_provider;
			$_POST[ "saiap_{$choice_provider}_model" ] = $choice_model;
		}
	}
	if ( ! in_array( $default_provider, array( 'openai', 'anthropic', 'gemini' ), true ) ) {
		$default_provider = 'openai';
	}

	// Check if this is the first time saving any API key (for tracking consent prompt).
	$had_keys_before = ! empty( get_option( 'saiap_openai_api_key', '' ) ) ||
	                   ! empty( get_option( 'saiap_anthropic_api_key', '' ) ) ||
	                   ! empty( get_option( 'saiap_gemini_api_key', '' ) );

	// Save the API keys
	$result_openai = update_option( 'saiap_openai_api_key', $openai_api_key );

	$result_anthropic = update_option( 'saiap_anthropic_api_key', $anthropic_api_key );

	$result_gemini = update_option( 'saiap_gemini_api_key', $gemini_api_key );

	$result_provider = update_option( 'saiap_default_provider', $default_provider );

	// Check if this is the first time saving keys and user hasn't made a tracking consent choice.
	$has_keys_now           = ! empty( $openai_api_key ) || ! empty( $anthropic_api_key ) || ! empty( $gemini_api_key );
	$first_key_saved        = ! $had_keys_before && $has_keys_now;
	$needs_tracking_consent = $first_key_saved && get_option( 'saiap_tracking_consent', null ) === null;

	// Save model based on provider
	if ( $default_provider === 'anthropic' ) {
		$model = isset( $_POST['saiap_anthropic_model'] ) ? sanitize_text_field( wp_unslash( $_POST['saiap_anthropic_model'] ) ) : saiap_default_model_for_provider( 'anthropic' );
		update_option( 'saiap_anthropic_model', $model );
	} elseif ( $default_provider === 'gemini' ) {
		$model = isset( $_POST['saiap_gemini_model'] ) ? sanitize_text_field( wp_unslash( $_POST['saiap_gemini_model'] ) ) : saiap_default_model_for_provider( 'gemini' );
		update_option( 'saiap_gemini_model', $model );
	} else {
		$model = isset( $_POST['saiap_openai_model'] ) ? sanitize_text_field( wp_unslash( $_POST['saiap_openai_model'] ) ) : saiap_default_model_for_provider( 'openai' );
		update_option( 'saiap_openai_model', $model );
	}

	// Verify values were saved correctly
	$saved_openai_key    = get_option( 'saiap_openai_api_key', '' );
	$saved_anthropic_key = get_option( 'saiap_anthropic_api_key', '' );
	$saved_gemini_key    = get_option( 'saiap_gemini_api_key', '' );
	$saved_provider      = get_option( 'saiap_default_provider', '' );

	// Return success
	$response_data = array(
		'message'               => __( 'API settings saved successfully!', 'clearpost-simple-ai-auto-post' ),
		'provider'              => $default_provider,
		'saved_keys'            => array(
			'openai'    => ! empty( $openai_api_key ),
			'anthropic' => ! empty( $anthropic_api_key ),
			'gemini'    => ! empty( $gemini_api_key ),
		),
		'show_tracking_consent' => $needs_tracking_consent,
	);
	wp_send_json_success( $response_data );
}

add_action( 'wp_ajax_saiap_save_api_keys', 'saiap_save_api_keys_callback' );

/**
 * AJAX callback for saving notification settings
 */
function saiap_save_notifications_callback() {
    // Check nonce for security
    if ( ! isset( $_POST['saiap_notifications_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['saiap_notifications_nonce'] ) ), 'saiap_save_notifications_action' ) ) {
        wp_send_json_error( __( 'Security check failed', 'clearpost-simple-ai-auto-post' ) );
    }

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( __( 'Unauthorized', 'clearpost-simple-ai-auto-post' ) );
    }

    $enabled    = isset( $_POST['saiap_notify_on_schedule'] ) ? sanitize_text_field( wp_unslash( $_POST['saiap_notify_on_schedule'] ) ) : 'no';
    $recipients = isset( $_POST['saiap_notify_recipients'] ) ? sanitize_text_field( wp_unslash( $_POST['saiap_notify_recipients'] ) ) : '';

    update_option( 'saiap_notify_on_schedule', $enabled === 'yes' ? 'yes' : 'no' );
    update_option( 'saiap_notify_recipients', $recipients );

    wp_send_json_success( array( 'message' => __( 'Notification settings saved!', 'clearpost-simple-ai-auto-post' ) ) );
}

add_action( 'wp_ajax_saiap_save_notifications', 'saiap_save_notifications_callback' );

/**
 * AJAX callback for saving the AI-can-create-terms taxonomy setting.
 */
function saiap_save_taxonomy_settings_callback() {
	if ( ! isset( $_POST['saiap_taxonomy_settings_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['saiap_taxonomy_settings_nonce'] ) ), 'saiap_save_taxonomy_settings_action' ) ) {
		wp_send_json_error( __( 'Security check failed', 'clearpost-simple-ai-auto-post' ) );
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( __( 'Unauthorized', 'clearpost-simple-ai-auto-post' ) );
	}

	$allow_create = isset( $_POST['saiap_allow_ai_create_terms'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['saiap_allow_ai_create_terms'] ) );
	update_option( 'saiap_allow_ai_create_terms', $allow_create );

	wp_send_json_success( array( 'message' => __( 'Taxonomy settings saved!', 'clearpost-simple-ai-auto-post' ) ) );
}

add_action( 'wp_ajax_saiap_save_taxonomy_settings', 'saiap_save_taxonomy_settings_callback' );

/**
 * Render the Settings tab
 */
function saiap_render_ai_settings_tab( $models = array() ) {
	$scenario = saiap_get_user_scenario();

	// Note: Tracking consent prompt is now shown immediately via JavaScript after
	// first API key save, rather than on the next page load.

	// Render trial CTA banner for non-trial users.
	if ( in_array( $scenario, array( 'no_trial_no_keys', 'no_trial_has_keys' ), true ) ) {
		?>
		<div class="saiap-settings-trial-banner">
			<div class="saiap-settings-trial-banner__content">
				<span class="dashicons dashicons-superhero-alt saiap-settings-trial-banner__icon"></span>
				<div class="saiap-settings-trial-banner__text" data-cp="event">
					<strong><?php esc_html_e( 'Skip the API key setup', 'clearpost-simple-ai-auto-post' ); ?></strong>
					<span><?php esc_html_e( 'Start your free trial to get SEO-driven content with zero configuration.', 'clearpost-simple-ai-auto-post' ); ?></span>
				</div>
				<button type="button" class="button button-primary saiap-start-trial-btn" data-cp="btn" data-cp-state="primary">
					<?php esc_html_e( 'Start Free Trial', 'clearpost-simple-ai-auto-post' ); ?>
				</button>
			</div>
		</div>
		<?php
	}
	$hide_api_keys = ( 'paid' === $scenario );
	$has_key       = '' !== (string) get_option( 'saiap_license_key', '' );
	$host          = saiap_get_server_host();
	?>
	<div class="cp-worktab saiap-settings" style="grid-template-columns:1fr 300px" data-nonce="<?php echo esc_attr( wp_create_nonce( 'saiap_work_feed' ) ); ?>" data-ajaxurl="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
		<div class="cp-set">
			<div class="cp-set__intro" data-cp="settings.intro">
				<?php saiap_render_agent_mark(); ?>
				<p>
					<b>
						<?php
						/* translators: %s: the site's domain */
						echo esc_html( sprintf( __( 'These are the rules I work by on %s.', 'clearpost-simple-ai-auto-post' ), $host ) );
						?>
					</b>
					<?php esc_html_e( 'Change any of them here.', 'clearpost-simple-ai-auto-post' ); ?>
				</p>
			</div>

			<?php
			if ( function_exists( 'saiap_render_agent_permissions_card' ) ) {
				saiap_render_agent_permissions_card();
			}
			?>

			<?php
			$agent_settings = null;
			if ( $has_key && function_exists( 'saiap_agent_api' ) ) {
				$panel = saiap_agent_api( 'GET', 'panel' );
				$panel = ( 200 === $panel['status'] && is_array( $panel['body'] ) ) ? $panel['body'] : null;
				saiap_render_settings_customer_value( $panel );
				$read           = saiap_agent_api( 'GET', 'settings' );
				$agent_settings = ( 200 === $read['status'] && is_array( $read['body'] ) ) ? $read['body'] : null;
				saiap_render_settings_email( $agent_settings );
				saiap_render_settings_publish_time( $agent_settings );
				saiap_render_settings_pause( $agent_settings, $panel );
			}
			?>

			<div class="cp-grp">
				<div class="cp-grp__h" data-cp="group.h"><h3><?php esc_html_e( 'Connections', 'clearpost-simple-ai-auto-post' ); ?></h3></div>
				<?php
				if ( $has_key ) {
					saiap_render_gsc_settings();
				}
				$create_terms = (bool) get_option( 'saiap_allow_ai_create_terms', false );
				?>
				<form class="cp-conn" id="saiap-taxonomy-settings-form" data-cp="conn"<?php echo $has_key ? '' : ' style="border-top:0"'; ?>>
					<?php wp_nonce_field( 'saiap_save_taxonomy_settings_action', 'saiap_taxonomy_settings_nonce' ); ?>
					<input type="hidden" name="saiap_allow_ai_create_terms" value="<?php echo $create_terms ? '' : '1'; ?>" />
					<?php saiap_render_settings_icon( 'pen' ); ?>
					<span>
						<?php esc_html_e( 'Categories and tags', 'clearpost-simple-ai-auto-post' ); ?>
						<small>&middot; <?php echo esc_html( $create_terms ? __( 'I may create new ones', 'clearpost-simple-ai-auto-post' ) : __( 'only the ones you already have', 'clearpost-simple-ai-auto-post' ) ); ?></small>
					</span>
					<button type="submit" class="cp-btn" data-cp="btn"><?php echo esc_html( $create_terms ? __( 'Only use the ones I have', 'clearpost-simple-ai-auto-post' ) : __( 'Let me create new ones', 'clearpost-simple-ai-auto-post' ) ); ?></button>
				</form>
				<script>
				( function () {
					var form = document.getElementById( 'saiap-taxonomy-settings-form' );
					form.addEventListener( 'submit', function ( e ) {
						e.preventDefault();
						var btn = form.querySelector( 'button' );
						btn.disabled = true;
						var body = new FormData( form );
						if ( ! body.get( 'saiap_allow_ai_create_terms' ) ) {
							body.delete( 'saiap_allow_ai_create_terms' );
						}
						body.append( 'action', 'saiap_save_taxonomy_settings' );
						fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
							.then( function ( r ) { return r.json(); } )
							.then( function ( res ) {
								if ( res && res.success ) {
									window.location.reload();
									return;
								}
								btn.disabled = false;
							} )
							.catch( function () { btn.disabled = false; } );
					} );
				} )();
				</script>
			</div>

			<?php if ( $has_key ) : ?>
				<?php saiap_render_settings_profile( isset( $panel ) ? $panel : null ); ?>
			<?php endif; ?>

			<?php if ( function_exists( 'saiap_render_mcp_card' ) ) : ?>
			<div class="cp-grp">
				<div class="cp-grp__h" data-cp="group.h">
					<h3><?php esc_html_e( 'Use ClearPost from Claude or ChatGPT', 'clearpost-simple-ai-auto-post' ); ?></h3>
					<p><?php esc_html_e( 'Ask about your posts, results and plan from the assistant you already use.', 'clearpost-simple-ai-auto-post' ); ?></p>
				</div>
				<div class="cp-conn" style="border-top:0" data-cp="conn">
					<?php saiap_render_settings_icon( 'link' ); ?>
					<?php $mcp_used = (int) get_option( 'saiap_mcp_last_used', 0 ); ?>
					<span>
						<?php
						echo esc_html(
							$mcp_used
								/* translators: %s: a date, such as Sep 26 */
								? sprintf( __( 'Connected · last used %s', 'clearpost-simple-ai-auto-post' ), wp_date( 'M j', $mcp_used ) )
								: __( 'Not connected', 'clearpost-simple-ai-auto-post' )
						);
						?>
					</span>
					<button type="button" class="cp-btn saiap-settings-assistant-open" data-cp="btn" aria-expanded="false" aria-controls="saiap-settings-assistant-body"><?php esc_html_e( 'Connect an assistant', 'clearpost-simple-ai-auto-post' ); ?></button>
				</div>
				<div class="saiap-settings-assistant__body" id="saiap-settings-assistant-body" hidden><?php saiap_render_mcp_card(); ?></div>
			</div>
			<?php endif; ?>

			<?php saiap_render_settings_plan_group( $scenario ); ?>

			<details class="cp-grp saiap-settings-more">
				<summary class="cp-adv" data-cp="settings.more"><?php saiap_render_settings_icon( 'chev' ); ?><?php esc_html_e( 'More: email notifications, usage data, your own AI keys', 'clearpost-simple-ai-auto-post' ); ?></summary>
				<div class="saiap-settings-more__body">
			<?php if ( ! $hide_api_keys ) : ?>
			<div class="col col-12">
				<div class="card">
					<h2 class="spacing-16-row" data-cp="group.h"><?php esc_html_e( 'API Settings', 'clearpost-simple-ai-auto-post' ); ?></h2>
					<p class="spacing-16-row" data-cp="settings.more"><?php esc_html_e( 'Enter your API keys for any LLM providers you wish to use.', 'clearpost-simple-ai-auto-post' ); ?></p>
					<p class="spacing-16-row" data-cp="settings.more"><?php esc_html_e( 'Note: You don\'t have to do this if you\'re using ClearPost Premium (no API keys needed).', 'clearpost-simple-ai-auto-post' ); ?></p>
					<div class="spacing-8-row">
						<a href="https://clearpostplugin.com/" target="_blank" class="secondary-button" data-cp="btn" data-cp-state="link"><?php esc_html_e( 'Grow organic traffic on autopilot (no API keys needed)', 'clearpost-simple-ai-auto-post' ); ?></a>
					</div>
					
					<form id="saiap-api-settings-form" method="post">
						<?php wp_nonce_field( 'saiap_save_api_keys_action', 'saiap_api_keys_nonce' ); ?>
						
						<div class="row">
							<div class="col col-6 openai-api-settings">
								<div class="spacing-16-row">
									<label for="saiap_openai_api_key" class="body-text" data-cp="rule.t"><?php esc_html_e( 'OpenAI API Key:', 'clearpost-simple-ai-auto-post' ); ?></label>
									<input type="password" id="saiap_openai_api_key" name="saiap_openai_api_key" class="large-text" value="<?php echo esc_attr( get_option( 'saiap_openai_api_key' ) ); ?>" />
									<p class="small-text" data-cp="tip"><?php esc_html_e( 'Your OpenAI API key is required to use this plugin. Get one from openai.com', 'clearpost-simple-ai-auto-post' ); ?></p>
								</div>
							</div>
							
							<div class="col col-6 anthropic-api-settings">
								<div class="spacing-16-row">
									<label for="saiap_anthropic_api_key" class="body-text" data-cp="rule.t"><?php esc_html_e( 'Anthropic API Key:', 'clearpost-simple-ai-auto-post' ); ?></label>
									<input type="password" id="saiap_anthropic_api_key" name="saiap_anthropic_api_key" class="large-text" value="<?php echo esc_attr( get_option( 'saiap_anthropic_api_key' ) ); ?>" />
									<p class="small-text" data-cp="tip"><?php esc_html_e( 'Your Anthropic API key is required to use Claude. Get one from console.anthropic.com', 'clearpost-simple-ai-auto-post' ); ?></p>
								</div>
							</div>
							
							<div class="col col-6 gemini-api-settings">
								<div class="spacing-16-row">
									<label for="saiap_gemini_api_key" class="body-text" data-cp="rule.t"><?php esc_html_e( 'Gemini API Key:', 'clearpost-simple-ai-auto-post' ); ?></label>
									<input type="password" id="saiap_gemini_api_key" name="saiap_gemini_api_key" class="large-text" value="<?php echo esc_attr( get_option( 'saiap_gemini_api_key' ) ); ?>" />
									<p class="small-text" data-cp="tip"><?php esc_html_e( 'Your Google API key is required to use Gemini. Get one from ai.google.dev', 'clearpost-simple-ai-auto-post' ); ?></p>
								</div>
							</div>
						</div>
						
						<?php
						// "Which model writes" (D3, Christian 2026-10-14): only for someone on their own AI key.
						$own_keys = array_filter(
							array( 'openai', 'anthropic', 'gemini' ),
							function ( $prov ) {
								return '' !== (string) get_option( "saiap_{$prov}_api_key", '' );
							}
						);
						if ( $own_keys && is_array( $models ) ) :
							$cur_provider = (string) get_option( 'saiap_default_provider', 'openai' );
							$cur_model    = (string) get_option( "saiap_{$cur_provider}_model", '' );
							$names        = array( 'openai' => 'OpenAI', 'anthropic' => 'Anthropic', 'gemini' => 'Gemini' );
							?>
							<div class="spacing-16-row">
								<label for="saiap_model" class="body-text" data-cp="rule.t"><?php esc_html_e( 'Which model writes', 'clearpost-simple-ai-auto-post' ); ?></label>
								<select id="saiap_model" name="saiap_model" class="regular-text">
									<?php foreach ( $own_keys as $prov ) : ?>
										<?php if ( empty( $models[ $prov ] ) || ! is_array( $models[ $prov ] ) ) { continue; } ?>
										<optgroup label="<?php echo esc_attr( $names[ $prov ] ); ?>">
											<?php foreach ( $models[ $prov ] as $model_id => $model_label ) : ?>
												<option value="<?php echo esc_attr( $prov . ':' . $model_id ); ?>" <?php selected( $prov === $cur_provider && $model_id === $cur_model ); ?>><?php echo esc_html( $model_label ); ?></option>
											<?php endforeach; ?>
										</optgroup>
									<?php endforeach; ?>
								</select>
							</div>
						<?php endif; ?>

						<div class="spacing-24 text-align-center">
							<button type="button" id="saiap-save-api-keys" class="primary-button" data-cp="btn" data-cp-state="primary" onclick="saveApiKeys()">
								<?php esc_html_e( 'Save API Settings', 'clearpost-simple-ai-auto-post' ); ?>
							</button>
						</div>
						
						<div id="api-settings-message" class="spacing-16" style="display: none;"></div>
					</form>
				</div>
			</div>
			<?php endif; ?>

			<div class="col col-12">
				<div class="card">
					<h2 class="spacing-16-row" data-cp="group.h"><?php esc_html_e( 'Notifications', 'clearpost-simple-ai-auto-post' ); ?></h2>
					<p class="spacing-16-row" data-cp="settings.more"><?php esc_html_e( 'Get an email when the scheduler creates a new draft.', 'clearpost-simple-ai-auto-post' ); ?></p>

					<form id="saiap-notifications-form" method="post">
						<?php wp_nonce_field( 'saiap_save_notifications_action', 'saiap_notifications_nonce' ); ?>

						<div class="spacing-16-row">
							<label for="saiap_notify_on_schedule" class="body-text" data-cp="rule.t"><?php esc_html_e( 'Enable email notifications', 'clearpost-simple-ai-auto-post' ); ?></label>
							<select id="saiap_notify_on_schedule" name="saiap_notify_on_schedule" class="regular-text">
								<option value="no" <?php selected( get_option( 'saiap_notify_on_schedule', 'yes' ), 'no' ); ?>><?php esc_html_e( 'No', 'clearpost-simple-ai-auto-post' ); ?></option>
								<option value="yes" <?php selected( get_option( 'saiap_notify_on_schedule', 'yes' ), 'yes' ); ?>><?php esc_html_e( 'Yes', 'clearpost-simple-ai-auto-post' ); ?></option>
							</select>
						</div>

						<div class="spacing-16-row">
							<label for="saiap_notify_recipients" class="body-text" data-cp="rule.t"><?php esc_html_e( 'Recipients (comma-separated emails)', 'clearpost-simple-ai-auto-post' ); ?></label>
							<input type="text" id="saiap_notify_recipients" name="saiap_notify_recipients" class="large-text" value="<?php echo esc_attr( get_option( 'saiap_notify_recipients', get_option( 'admin_email', '' ) ) ); ?>" />
							<p class="small-text" data-cp="tip"><?php esc_html_e( 'Defaults to the site admin email.', 'clearpost-simple-ai-auto-post' ); ?></p>
						</div>

						<div class="spacing-24 text-align-center">
							<button type="button" id="saiap-save-notifications" class="primary-button" data-cp="btn" data-cp-state="primary" onclick="saveNotificationSettings()">
								<?php esc_html_e( 'Save Notification Settings', 'clearpost-simple-ai-auto-post' ); ?>
							</button>
						</div>

						<div id="notifications-settings-message" class="spacing-16" style="display: none;"></div>
					</form>
				</div>
			</div>

			<?php saiap_render_privacy_settings(); ?>
				</div>
			</details>
		</div>
		<?php saiap_render_settings_changed_recently(); ?>
	</div>
	<?php
	saiap_enqueue_ai_settings_script();
}

/**
 * A source note, escaped, with a published source's name drawn as a link when we have its page.
 *
 * @param string     $note The words.
 * @param array|null $link `text` and `url`, or null.
 * @return string HTML.
 */
function saiap_settings_source_note( $note, $link ) {
	$url  = is_array( $link ) && ! empty( $link['url'] ) ? esc_url( (string) $link['url'], array( 'http', 'https' ) ) : '';
	$text = is_array( $link ) && ! empty( $link['text'] ) ? (string) $link['text'] : '';
	$at   = $url && '' !== $text ? strpos( $note, $text ) : false;
	if ( false === $at ) {
		return esc_html( $note );
	}
	$anchor = '<a class="cp-plink" data-cp="plink" href="' . $url . '" target="_blank" rel="noopener noreferrer">' . esc_html( $text ) . '</a>';
	return esc_html( substr( $note, 0, $at ) ) . $anchor . esc_html( substr( $note, $at + strlen( $text ) ) );
}

/**
 * "What a customer is worth" with no estimate yet: always there, with a line that says how to fill it (mock 7.8e).
 */
function saiap_render_settings_customer_value_empty() {
	$fields = array(
		array( 'average_order', __( 'Average order', 'clearpost-simple-ai-auto-post' ), '$', '', '1' ),
		array( 'orders_per_customer', __( 'Orders per customer', 'clearpost-simple-ai-auto-post' ), '', __( 'orders', 'clearpost-simple-ai-auto-post' ), '0.1' ),
		array( 'buy_rate', __( 'Visitors from Google who buy', 'clearpost-simple-ai-auto-post' ), '', __( 'in 100 buy', 'clearpost-simple-ai-auto-post' ), '0.1' ),
	);
	?>
	<div class="cp-grp" data-cp-state="empty">
		<div class="cp-grp__h" data-cp="group.h">
			<h3><?php esc_html_e( 'What a customer is worth', 'clearpost-simple-ai-auto-post' ); ?></h3>
			<p><?php esc_html_e( 'No estimate yet. Type in what you know, starting with the average order, and your projections show dollars.', 'clearpost-simple-ai-auto-post' ); ?></p>
		</div>
		<?php foreach ( $fields as $i => $f ) : ?>
			<div class="cp-conn"<?php echo 0 === $i ? ' style="border-top:0"' : ''; ?> data-cp="conn">
				<?php saiap_render_settings_icon( 'chart' ); ?>
				<span><?php echo esc_html( $f[1] ); ?></span>
				<form class="saiap-settings-edit" data-field="<?php echo esc_attr( $f[0] ); ?>" data-first="<?php echo 0 === $i ? '1' : '0'; ?>">
					<?php echo esc_html( $f[2] ); ?>
					<input type="number" min="0" step="<?php echo esc_attr( $f[4] ); ?>" required aria-label="<?php echo esc_attr( $f[1] ); ?>" />
					<?php echo esc_html( $f[3] ); ?>
					<button type="submit" class="cp-btn" data-cp="btn"><?php esc_html_e( 'Save', 'clearpost-simple-ai-auto-post' ); ?></button>
					<span class="saiap-settings-edit__note" role="alert"></span>
				</form>
			</div>
		<?php endforeach; ?>
	</div>
	<?php
}

/**
 * "What a customer is worth": the numbers projections turn clicks into
 * customers and dollars with, and where each came from. From the panel.
 */
function saiap_render_settings_customer_value( $panel ) {
	// The panel didn't load: nothing can be said about what it holds.
	if ( ! is_array( $panel ) ) {
		return;
	}
	$value = ! empty( $panel['customer_value'] ) ? $panel['customer_value'] : null;
	if ( ! is_array( $value ) ) {
		saiap_render_settings_customer_value_empty();
		return;
	}
	$result = array( 'body' => $panel );
	$dollars = isset( $result['body']['dollars'] ) && is_array( $result['body']['dollars'] ) ? $result['body']['dollars'] : null;
	// How to say it for this business, from the research pass. Absent: a shop's words.
	$words = isset( $panel['value_words'] ) && is_array( $panel['value_words'] ) ? $panel['value_words'] : null;
	// "Your own orders replace my guess": only for a shop, and only where WooCommerce can tell us an order came from Google.
	$orders_promise = saiap_orders_can_replace() && ( ! $words || ! empty( $words['shop'] ) );
	$noun  = $words && ! empty( $words['noun'] ) ? (string) $words['noun'] : 'customer';
	$rows  = array();

	$order = isset( $value['average_order'] ) ? $value['average_order'] : null;
	if ( is_array( $order ) && isset( $order['value'] ) ) {
		$where = array();
		$link  = null;
		if ( 'woocommerce' === ( $order['source'] ?? '' ) ) {
			$where[] = ! empty( $order['window_days'] )
				/* translators: %d: days */
				? sprintf( __( 'from WooCommerce, last %d days', 'clearpost-simple-ai-auto-post' ), (int) $order['window_days'] )
				: __( 'from WooCommerce', 'clearpost-simple-ai-auto-post' );
		} elseif ( 'customer' === ( $order['source'] ?? '' ) ) {
			$where[] = __( 'you told me', 'clearpost-simple-ai-auto-post' );
		} elseif ( $words && ! empty( $words['sale']['from'] ) ) {
			$where[] = (string) $words['sale']['from'];
			$link    = isset( $words['sale']['link'] ) ? $words['sale']['link'] : null;
			if ( ! empty( $words['sale']['basis'] ) ) {
				$where[] = (string) $words['sale']['basis'];
			}
		} else {
			$where[] = __( 'my assumption', 'clearpost-simple-ai-auto-post' );
		}
		if ( ! empty( $order['confirmed'] ) ) {
			$where[] = __( 'you confirmed it', 'clearpost-simple-ai-auto-post' );
		}
		$sale_label = $words && ! empty( $words['sale_label'] ) ? (string) $words['sale_label'] : __( 'Average order', 'clearpost-simple-ai-auto-post' );
		$rows[] = array( $sale_label . ': $' . number_format_i18n( (float) $order['value'] ), implode( ', ', $where ), 'average_order', (float) $order['value'], $link );
	}

	$orders = isset( $value['orders_per_customer'] ) ? $value['orders_per_customer'] : null;
	if ( is_array( $orders ) && isset( $orders['value'] ) ) {
		$source = $orders['source'] ?? '';
		$note   = ! empty( $orders['said'] )
			/* translators: %s: the customer's words, e.g. 2 or 3 times */
			? sprintf( __( 'you said %s', 'clearpost-simple-ai-auto-post' ), $orders['said'] )
			: ( 'assumption' === $source ? __( 'my assumption', 'clearpost-simple-ai-auto-post' ) : ( 'waiting' === $source ? __( 'waiting for you', 'clearpost-simple-ai-auto-post' ) : ( 'customer' === $source ? __( 'you told me', 'clearpost-simple-ai-auto-post' ) : __( 'from your orders', 'clearpost-simple-ai-auto-post' ) ) ) );
		if ( 'assumption' === $source && ! empty( $orders['basis'] ) ) {
			$note .= ', ' . (string) $orders['basis'];
		}
		if ( $dollars && ! empty( $dollars['customer_worth'] ) ) {
			/* translators: 1: what the business calls a customer, 2: dollar amount without the symbol, e.g. 160 */
			$note .= sprintf( __( ', so a %1$s is worth about $%2$s', 'clearpost-simple-ai-auto-post' ), $noun, number_format_i18n( (float) $dollars['customer_worth'] ) );
		}
		$repeat_label = $words && ! empty( $words['repeat_label'] ) ? (string) $words['repeat_label'] : __( 'Orders per customer', 'clearpost-simple-ai-auto-post' );
		/* translators: 1: what is counted, e.g. Orders per customer, 2: a number such as 2.5 */
		$rows[] = array( sprintf( __( '%1$s: about %2$s', 'clearpost-simple-ai-auto-post' ), $repeat_label, number_format_i18n( (float) $orders['value'], floor( (float) $orders['value'] ) == (float) $orders['value'] ? 0 : 1 ) ), $note, 'orders_per_customer', (float) $orders['value'], null );
	}

	$rate = isset( $value['buy_rate'] ) ? $value['buy_rate'] : null;
	if ( is_array( $rate ) && isset( $rate['value'] ) ) {
		$raw_per100 = (float) $rate['value'] * 100;
		// Small rates keep their digits: 0.4 in 100, 0.05 in 100, never 0.
		$places = $raw_per100 >= 10 ? 0 : ( $raw_per100 >= 0.1 ? 1 : 2 );
		// Never rounds a real rate to 0 in 100: the form takes the stored rate back as it is.
		$per100 = max( round( $raw_per100, $places ), 0.01 );
		$link   = null;
		$kind   = $words && ! empty( $words['rate']['kind'] ) ? $words['rate']['kind'] : '';
		if ( 'researched' === $kind || 'worked_out' === $kind ) {
			$rate_note = (string) $words['rate']['from'];
			$link      = isset( $words['rate']['link'] ) ? $words['rate']['link'] : null;
			if ( ! empty( $words['rate']['basis'] ) && 'researched' === $kind ) {
				$rate_note .= ', ' . (string) $words['rate']['basis'];
			}
		} elseif ( 'assumption' === ( $rate['source'] ?? '' ) ) {
			$rate_note = $orders_promise ? __( 'my assumption until your own orders come in', 'clearpost-simple-ai-auto-post' ) : __( 'my assumption', 'clearpost-simple-ai-auto-post' );
			if ( $words && ! empty( $words['rate']['basis'] ) ) {
				$rate_note .= ', ' . (string) $words['rate']['basis'];
			}
		} elseif ( 'own_orders' === ( $rate['source'] ?? '' ) && $words && ! empty( $words['rate']['from'] ) ) {
			$rate_note = (string) $words['rate']['from'];
		} else {
			$rate_note = 'customer' === ( $rate['source'] ?? '' ) ? __( 'you told me', 'clearpost-simple-ai-auto-post' ) : __( 'from your own orders', 'clearpost-simple-ai-auto-post' );
		}
		$rate_label = $words && ! empty( $words['rate_label'] ) ? (string) $words['rate_label'] : __( 'Visitors from Google who buy', 'clearpost-simple-ai-auto-post' );
		$rows[] = array(
			/* translators: 1: who is counted, e.g. Visitors from Google who buy, 2: a number of visitors in every 100 */
			sprintf( __( '%1$s: about %2$s in 100', 'clearpost-simple-ai-auto-post' ), $rate_label, number_format_i18n( $per100, $places > 0 && floor( $per100 ) != $per100 ? ( round( $per100, 1 ) == $per100 ? 1 : 2 ) : 0 ) ),
			$rate_note,
			'buy_rate',
			round( $raw_per100, 4 ),
			$link,
		);
	}
	if ( ! $rows ) {
		saiap_render_settings_customer_value_empty();
		return;
	}
	?>
	<div class="cp-grp">
		<div class="cp-grp__h" data-cp="group.h">
			<h3><?php esc_html_e( 'What a customer is worth', 'clearpost-simple-ai-auto-post' ); ?></h3>
			<p>
				<?php
				if ( $orders_promise ) {
					esc_html_e( 'How I turn clicks into customers and dollars. Projections use these; your own orders replace my guess as they come in.', 'clearpost-simple-ai-auto-post' );
				} elseif ( $words && empty( $words['shop'] ) ) {
					/* translators: %s: what the business calls its customers, e.g. patients */
					echo esc_html( sprintf( __( 'How I turn clicks into %s and dollars. Projections use these, and a number you change here replaces mine.', 'clearpost-simple-ai-auto-post' ), ! empty( $words['nouns'] ) ? (string) $words['nouns'] : 'customers' ) );
				} else {
					esc_html_e( 'How I turn clicks into customers and dollars. Projections use these, and a number you change here replaces mine.', 'clearpost-simple-ai-auto-post' );
				}
				?>
			</p>
		</div>
		<?php
		$units = array(
			'average_order'       => array( '$', '', '1' ),
			'orders_per_customer' => array( '', $words && ! empty( $words['repeat_unit'] ) ? (string) $words['repeat_unit'] : __( 'orders', 'clearpost-simple-ai-auto-post' ), '0.1' ),
			'buy_rate'            => array( '', $words && ! empty( $words['buy'] ) ? sprintf( /* translators: %s: buy, or become patients */ __( 'in 100 %s', 'clearpost-simple-ai-auto-post' ), (string) $words['buy'] ) : __( 'in 100 buy', 'clearpost-simple-ai-auto-post' ), 'any' ),
		);
		foreach ( $rows as $i => $row ) :
			$unit = $units[ $row[2] ];
			?>
			<div class="cp-conn"<?php echo 0 === $i ? ' style="border-top:0"' : ''; ?> data-cp="conn">
				<?php saiap_render_settings_icon( 'chart' ); ?>
				<span><?php echo esc_html( $row[0] ); ?> <small>&middot; <?php echo saiap_settings_source_note( $row[1], isset( $row[4] ) ? $row[4] : null ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside. ?></small></span>
				<button type="button" class="cp-btn saiap-settings-open" data-cp="btn" aria-expanded="false"><?php esc_html_e( 'Edit', 'clearpost-simple-ai-auto-post' ); ?></button>
			</div>
			<form class="saiap-settings-edit" data-field="<?php echo esc_attr( $row[2] ); ?>" hidden>
				<?php echo esc_html( $unit[0] ); ?>
				<input type="number" min="0" step="<?php echo esc_attr( $unit[2] ); ?>" value="<?php echo esc_attr( (string) $row[3] ); ?>" aria-label="<?php echo esc_attr( $row[0] ); ?>" />
				<?php echo esc_html( $unit[1] ); ?>
				<button type="submit" class="cp-btn cp-btn--primary"><?php esc_html_e( 'Save', 'clearpost-simple-ai-auto-post' ); ?></button>
				<button type="button" class="cp-btn cp-btn--link saiap-settings-cancel"><?php esc_html_e( 'Cancel', 'clearpost-simple-ai-auto-post' ); ?></button>
				<span class="saiap-settings-edit__note" role="alert"></span>
			</form>
		<?php endforeach; ?>
	</div>
	<?php
}

/**
 * "How often I email you" (mock 7.8): the agent's email cadence and address,
 * read from and saved to GET/POST /api/site-agent/settings. The update email
 * follows the cadence (#104 agentUpdateMailer.ts); questions always go out.
 *
 * @param array|null $settings The settings response, or null when it did not load.
 */
function saiap_render_settings_email( $settings ) {
	if ( ! is_array( $settings ) || empty( $settings['email'] ) ) {
		return;
	}
	$email   = $settings['email'];
	$cadence = isset( $email['cadence'] ) ? $email['cadence'] : 'daily';
	$choices = array(
		'daily'     => array( __( 'When I finish something or need you, at most one a day', 'clearpost-simple-ai-auto-post' ), __( 'A question that is holding up work goes out straight away.', 'clearpost-simple-ai-auto-post' ), true ),
		'weekly'    => array( __( 'One summary a week, on Monday morning', 'clearpost-simple-ai-auto-post' ), __( 'Questions still go out straight away.', 'clearpost-simple-ai-auto-post' ), false ),
		'questions' => array( __( 'Only when I need an answer from you', 'clearpost-simple-ai-auto-post' ), __( 'Everything else waits in the chat.', 'clearpost-simple-ai-auto-post' ), false ),
	);
	?>
	<div class="cp-grp saiap-settings-email">
		<div class="cp-grp__h" data-cp="group.h">
			<h3><?php esc_html_e( 'How often I email you', 'clearpost-simple-ai-auto-post' ); ?></h3>
			<p>
				<?php esc_html_e( 'Every email links straight to the conversation.', 'clearpost-simple-ai-auto-post' ); ?>
				<?php if ( ! empty( $email['to'] ) ) : ?>
					<?php
					/* translators: %s: an email address */
					echo esc_html( sprintf( __( 'Sent to %s', 'clearpost-simple-ai-auto-post' ), $email['to'] ) );
					?>
					&middot;
				<?php else : ?>
					<?php
					// No address on file: say so, so no one wonders where the emails went (pilot defect 10).
					esc_html_e( 'I have no email address for you yet, so none go out.', 'clearpost-simple-ai-auto-post' );
					?>
				<?php endif; ?>
				<button type="button" class="cp-btn cp-btn--link saiap-settings-open" data-cp="btn" data-cp-state="link" aria-expanded="false" style="font-size:12.5px"><?php echo empty( $email['to'] ) ? esc_html__( 'Add one', 'clearpost-simple-ai-auto-post' ) : esc_html__( 'Change', 'clearpost-simple-ai-auto-post' ); ?></button>
			</p>
		</div>
		<form class="saiap-settings-edit" data-field="email_to" hidden>
			<input type="email" value="<?php echo esc_attr( isset( $email['to'] ) ? $email['to'] : '' ); ?>" aria-label="<?php esc_attr_e( 'Where I send my emails', 'clearpost-simple-ai-auto-post' ); ?>" style="width:260px" />
			<button type="submit" class="cp-btn cp-btn--primary"><?php esc_html_e( 'Save', 'clearpost-simple-ai-auto-post' ); ?></button>
			<button type="button" class="cp-btn cp-btn--link saiap-settings-cancel"><?php esc_html_e( 'Cancel', 'clearpost-simple-ai-auto-post' ); ?></button>
			<span class="saiap-settings-edit__note" role="alert"></span>
		</form>
		<div class="cp-radio saiap-settings-cadence" role="radiogroup" aria-label="<?php esc_attr_e( 'How often I email you', 'clearpost-simple-ai-auto-post' ); ?>">
			<?php foreach ( $choices as $key => $c ) : ?>
				<?php $on = $key === $cadence; ?>
				<label class="<?php echo $on ? 'is-on' : ''; ?>" data-cp="radio.opt" data-cp-state="<?php echo $on ? 'on' : ''; ?>">
					<input type="radio" name="saiap_email_cadence" value="<?php echo esc_attr( $key ); ?>"<?php checked( $on ); ?> /><i></i>
					<span><?php echo esc_html( $c[0] ); ?><small><?php echo esc_html( $c[1] ); ?></small></span>
					<?php if ( $c[2] ) : ?>
						<span class="cp-deflt" data-cp="pill"><?php esc_html_e( 'Default', 'clearpost-simple-ai-auto-post' ); ?></span>
					<?php else : ?>
						<span></span>
					<?php endif; ?>
				</label>
			<?php endforeach; ?>
		</div>
		<p class="saiap-settings-edit__note saiap-settings-cadence__note" role="alert" hidden></p>
	</div>
	<?php
}

/**
 * "Publish time" (mock 7.8): when WordPress publishes a post on its date, in
 * the site's zone, and the day's second slot for a post allowed after it.
 * Read from and saved to /api/site-agent/settings (`publish`); the push cron
 * hands WordPress the date at this time (#104 publishSchedule.ts).
 *
 * @param array|null $settings The settings response, or null when it did not load.
 */
function saiap_render_settings_publish_time( $settings ) {
	if ( ! is_array( $settings ) || empty( $settings['publish']['time'] ) ) {
		return;
	}
	$time   = $settings['publish']['time'];
	$second = isset( $settings['publish']['second'] ) ? $settings['publish']['second'] : $time;
	$hm     = function ( $t, $format ) {
		$ts = strtotime( '2000-01-01 ' . $t . ':00 UTC' );
		return false === $ts ? $t : gmdate( $format, $ts );
	};
	// "Eastern" for America/New_York; otherwise the zone's city, or its offset.
	$tz    = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC';
	$names = array(
		'America/New_York'    => __( 'Eastern', 'clearpost-simple-ai-auto-post' ),
		'America/Detroit'     => __( 'Eastern', 'clearpost-simple-ai-auto-post' ),
		'America/Chicago'     => __( 'Central', 'clearpost-simple-ai-auto-post' ),
		'America/Denver'      => __( 'Mountain', 'clearpost-simple-ai-auto-post' ),
		'America/Phoenix'     => __( 'Mountain', 'clearpost-simple-ai-auto-post' ),
		'America/Los_Angeles' => __( 'Pacific', 'clearpost-simple-ai-auto-post' ),
	);
	if ( isset( $names[ $tz ] ) ) {
		$zone = $names[ $tz ];
	} elseif ( false !== strpos( $tz, '/' ) ) {
		$zone = str_replace( '_', ' ', substr( $tz, strrpos( $tz, '/' ) + 1 ) );
	} else {
		$zone = $tz;
	}
	$choices = array( '07:00', '09:00', '12:00', '18:00' );
	// D3 (Christian, 2026-10-14): the agent chooses the pace inside the plan's cap; her own lower limit is optional.
	$pace = isset( $settings['pace']['cap'] ) ? $settings['pace'] : null;
	?>
	<div class="cp-grp saiap-settings-publish">
		<div class="cp-grp__h" data-cp="group.h">
			<?php if ( $pace ) : ?>
				<h3><?php esc_html_e( 'How often I publish', 'clearpost-simple-ai-auto-post' ); ?></h3>
				<p>
					<?php
					/* translators: %d: the plan's most posts a week, such as 7 */
					echo esc_html( sprintf( __( 'I choose the pace for each post, up to %d a week on your plan. A lower limit is yours to set; changing it rebuilds the calendar and updates your projection in the chat, so you see what it costs first.', 'clearpost-simple-ai-auto-post' ), (int) $pace['cap'] ) );
					?>
				</p>
			<?php else : ?>
				<h3><?php esc_html_e( 'When I publish', 'clearpost-simple-ai-auto-post' ); ?></h3>
				<p><?php esc_html_e( 'A post is written two days before its date, and WordPress publishes it on the date at this time.', 'clearpost-simple-ai-auto-post' ); ?></p>
			<?php endif; ?>
		</div>
		<?php if ( $pace ) : ?>
			<?php
			$cap    = (int) $pace['cap'];
			$limit  = isset( $pace['limit'] ) ? (int) $pace['limit'] : 0;
			$lowers = array_slice( array_values( array_filter( array( 14, 10, 7, 5, 3, 2 ), function ( $n ) use ( $cap ) { return $n < $cap; } ) ), 0, 3 );
			if ( $limit && ! in_array( $limit, $lowers, true ) ) {
				$lowers[] = $limit;
				rsort( $lowers );
			}
			$options = array( '' => sprintf( /* translators: %d: the plan's cap */ __( 'Up to %d', 'clearpost-simple-ai-auto-post' ), $cap ) );
			foreach ( $lowers as $n ) {
				$options[ (string) $n ] = (string) $n;
			}
			?>
			<div class="cp-rule" data-cp="rule">
				<div class="cp-rule__t" data-cp="rule.t">
					<?php esc_html_e( 'Posts a week, at most', 'clearpost-simple-ai-auto-post' ); ?>
					<small>
						<?php
						echo esc_html(
							$limit
								/* translators: 1: her limit, 2: the plan's cap */
								? sprintf( __( 'Your limit: %1$d a week. Your plan allows %2$d.', 'clearpost-simple-ai-auto-post' ), $limit, $cap )
								/* translators: %d: the plan's cap */
								: sprintf( __( "None of your own, so up to your plan's %d.", 'clearpost-simple-ai-auto-post' ), $cap )
						);
						?>
					</small>
					<small class="saiap-settings-edit__note saiap-settings-publish__note" role="alert" hidden></small>
				</div>
				<div class="cp-seg saiap-settings-publish__choice" data-field="posts_limit" role="group" aria-label="<?php esc_attr_e( 'Posts a week, at most', 'clearpost-simple-ai-auto-post' ); ?>">
					<?php foreach ( $options as $value => $label ) : ?>
						<?php $on = ( '' === $value && ! $limit ) || ( '' !== $value && (int) $value === $limit ); ?>
						<button type="button" class="<?php echo $on ? 'is-on' : ''; ?>" data-value="<?php echo esc_attr( $value ); ?>" aria-pressed="<?php echo $on ? 'true' : 'false'; ?>" data-cp="seg.opt" data-cp-state="<?php echo $on ? 'on' : ''; ?>"><?php echo esc_html( $label ); ?></button>
					<?php endforeach; ?>
				</div>
			</div>
		<?php endif; ?>
		<div class="cp-rule" data-cp="rule"<?php echo $pace ? ' style="border-top:1px solid var(--cp-border-subtle)"' : ''; ?>>
			<div class="cp-rule__t" data-cp="rule.t">
				<?php esc_html_e( 'Publish time', 'clearpost-simple-ai-auto-post' ); ?>
				<small>
					<?php
					/* translators: 1: a time such as 9:00 am, 2: a time zone such as Eastern, 3: the same time without am/pm, 4: the second slot such as 2:00 pm */
					echo esc_html( sprintf( __( "%1\$s, your site's time zone (%2\$s). A post you allow after %3\$s goes out at %4\$s the same day.", 'clearpost-simple-ai-auto-post' ), $hm( $time, 'g:i a' ), $zone, $hm( $time, 'g:i' ), $hm( $second, 'g:i a' ) ) );
					?>
				</small>
				<small class="saiap-settings-edit__note saiap-settings-publish__note" role="alert" hidden></small>
			</div>
			<div class="cp-seg saiap-settings-publish__choice" data-field="publish_time" role="group" aria-label="<?php esc_attr_e( 'Publish time', 'clearpost-simple-ai-auto-post' ); ?>">
				<?php foreach ( $choices as $c ) : ?>
					<?php $on = $c === $time; ?>
					<button type="button" class="<?php echo $on ? 'is-on' : ''; ?>" data-value="<?php echo esc_attr( $c ); ?>" aria-pressed="<?php echo $on ? 'true' : 'false'; ?>" data-cp="seg.opt" data-cp-state="<?php echo $on ? 'on' : ''; ?>"><?php echo esc_html( $hm( $c, 'g:i a' ) ); ?></button>
				<?php endforeach; ?>
			</div>
		</div>
	</div>
	<?php
}

/**
 * "Pause the agent" (D3, Christian 2026-10-14; mock 7.8): the old Autopilot
 * on and off. Saved as `paused` to /api/site-agent/settings; paused, the
 * backend's tick skips the site and the push cron publishes nothing.
 *
 * @param array|null $settings The settings response, or null.
 * @param array|null $panel    The panel response, for what is next up.
 */
function saiap_render_settings_pause( $settings, $panel ) {
	if ( ! is_array( $settings ) || ! array_key_exists( 'paused', $settings ) ) {
		return;
	}
	$paused = ! empty( $settings['paused'] );
	// `next_up` is on every state (the rail shows Next up only on some); `sections` for a backend without it.
	$next = ( is_array( $panel ) && ! empty( $panel['next_up']['text'] ) ) ? $panel['next_up'] : null;
	foreach ( ( ! $next && is_array( $panel ) && isset( $panel['sections'] ) ? $panel['sections'] : array() ) as $sec ) {
		if ( isset( $sec['id'] ) && 'next' === $sec['id'] && ! empty( $sec['list'][0]['text'] ) ) {
			$next = $sec['list'][0];
		}
	}
	?>
	<div class="cp-grp saiap-settings-pause">
		<div class="cp-grp__h" data-cp="group.h">
			<h3><?php esc_html_e( 'Pause the agent', 'clearpost-simple-ai-auto-post' ); ?></h3>
			<p>
				<?php
				esc_html_e( "While I'm paused I write nothing, publish nothing, change no page and send no email. What's live stays live, and your plan waits where it is.", 'clearpost-simple-ai-auto-post' );
				// Only a trial has days that run; on a paid plan the line was untrue (pilot defect 8).
				if ( function_exists( 'saiap_get_dashboard_content_variant' ) && 'trial_active' === saiap_get_dashboard_content_variant() ) {
					echo ' ' . esc_html__( 'Your trial days keep running.', 'clearpost-simple-ai-auto-post' );
				}
				?>
			</p>
		</div>
		<div class="cp-conn" style="border-top:0" data-cp="conn">
			<?php saiap_render_settings_icon( 'clock' ); ?>
			<span>
				<?php
				if ( $paused ) {
					esc_html_e( 'Paused', 'clearpost-simple-ai-auto-post' );
				} else {
					esc_html_e( 'Working', 'clearpost-simple-ai-auto-post' );
					if ( $next ) {
						$what = $next['text'] . ( empty( $next['when'] ) ? '' : ', ' . $next['when'] );
						/* translators: %s: the next item and its date, such as "Gongfu Tea Sets page, Sep 28" */
						echo ' <small>&middot; ' . esc_html( sprintf( __( 'next up: %s', 'clearpost-simple-ai-auto-post' ), $what ) ) . '</small>';
					}
				}
				?>
				<small class="saiap-settings-edit__note saiap-settings-pause__note" role="alert" hidden></small>
			</span>
			<button type="button" class="cp-btn saiap-settings-pause__btn" data-value="<?php echo $paused ? '0' : '1'; ?>" data-cp="btn"><?php echo esc_html( $paused ? __( 'Turn me back on', 'clearpost-simple-ai-auto-post' ) : __( 'Pause the agent', 'clearpost-simple-ai-auto-post' ) ); ?></button>
		</div>
	</div>
	<?php
}

/**
 * "Your site profile": what the agent understands about the business (the
 * side panel's card, counted, with her corrections) and how she writes.
 *
 * @param array|null $panel The panel response, or null.
 */
function saiap_render_settings_profile( $panel ) {
	$fields = array();
	// `understanding` is on every state (the rail shows the card only on some); `sections` for a backend without it.
	$sections = ( is_array( $panel ) && ! empty( $panel['sections'] ) ) ? $panel['sections'] : array();
	if ( is_array( $panel ) && ! empty( $panel['understanding'] ) ) {
		$sections[] = $panel['understanding'];
	}
	foreach ( $sections as $section ) {
		if ( isset( $section['id'] ) && 'understanding' === $section['id'] && ! empty( $section['fields'] ) ) {
			$fields = $section['fields'];
		}
	}
	$corrected = count(
		array_filter(
			$fields,
			function ( $f ) {
				return isset( $f['state'] ) && 'edited' === $f['state'];
			}
		)
	);
	$voice = null;
	foreach ( $fields as $f ) {
		if ( isset( $f['label'] ) && 'How you write' === $f['label'] ) {
			$voice = $f;
		}
	}
	$name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	?>
	<div class="cp-grp">
		<div class="cp-grp__h" data-cp="group.h">
			<h3><?php esc_html_e( 'Your site profile', 'clearpost-simple-ai-auto-post' ); ?></h3>
			<p>
				<?php
				printf(
					/* translators: %s: the side panel card's title, in bold */
					esc_html__( 'The short version is %s on Home. This is everything behind it.', 'clearpost-simple-ai-auto-post' ),
					'<b>' . esc_html__( 'What I understand about you', 'clearpost-simple-ai-auto-post' ) . '</b>'
				);
				?>
			</p>
		</div>
		<div class="cp-conn" style="border-top:0" data-cp="conn">
			<?php saiap_render_settings_icon( 'doc' ); ?>
			<span>
				<?php
				/* translators: %s: site name */
				echo esc_html( sprintf( __( 'What I know about %s', 'clearpost-simple-ai-auto-post' ), $name ) );
				if ( $fields ) {
					echo ' <small>&middot; ';
					echo esc_html(
						$corrected
							/* translators: 1: number of things, 2: how many she corrected */
							? sprintf( _n( '%1$d thing, %2$d of them corrected by you', '%1$d things, %2$d of them corrected by you', count( $fields ), 'clearpost-simple-ai-auto-post' ), count( $fields ), $corrected )
							/* translators: %d: number of things */
							: sprintf( _n( '%d thing', '%d things', count( $fields ), 'clearpost-simple-ai-auto-post' ), count( $fields ) )
					);
					echo '</small>';
				}
				?>
			</span>
			<a class="cp-btn" data-cp="btn" href="<?php echo esc_url( admin_url( 'admin.php?page=saiap&tab=site-context' ) ); ?>"><?php esc_html_e( 'See full profile', 'clearpost-simple-ai-auto-post' ); ?></a>
		</div>
		<?php if ( $voice ) : ?>
			<?php $posts = preg_match( '/^Your (\d+) posts?$/', isset( $voice['source'] ) ? (string) $voice['source'] : '', $m ) ? (int) $m[1] : 0; ?>
			<div class="cp-conn" data-cp="conn">
				<?php saiap_render_settings_icon( 'pen' ); ?>
				<span>
					<?php esc_html_e( 'How you write', 'clearpost-simple-ai-auto-post' ); ?>
					<?php if ( $posts ) : ?>
						<small>&middot;
						<?php
						/* translators: %d: number of posts */
						echo esc_html( sprintf( _n( 'learned from your %d post', 'learned from your %d posts', $posts, 'clearpost-simple-ai-auto-post' ), $posts ) );
						?>
						</small>
					<?php endif; ?>
				</span>
				<a class="cp-btn" data-cp="btn" href="<?php echo esc_url( admin_url( 'admin.php?page=saiap&tab=site-context' ) ); ?>"><?php esc_html_e( 'Edit', 'clearpost-simple-ai-auto-post' ); ?></a>
			</div>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * "Changed recently" beside the rules (mock 7.8): the kinds she chose Always
 * allow for in the last two weeks, by day, with the time of each choice.
 * From the same permissions read as the card.
 */
function saiap_render_settings_changed_recently() {
	$result = isset( $GLOBALS['saiap_settings_permissions'] ) ? $GLOBALS['saiap_settings_permissions'] : null;
	if ( ! is_array( $result ) || empty( $result['ok'] ) ) {
		return;
	}
	$names = array(
		'update_post'       => __( "rewriting a page's text", 'clearpost-simple-ai-auto-post' ),
		'rewrite_meta'      => __( "changing a page's title and Google description", 'clearpost-simple-ai-auto-post' ),
		'add_inbound_links' => __( 'links between your pages', 'clearpost-simple-ai-auto-post' ),
		'describe_photos'   => __( 'photo descriptions', 'clearpost-simple-ai-auto-post' ),
		'generate_post'     => __( 'publishing', 'clearpost-simple-ai-auto-post' ),
		'trash_draft'       => __( "removing drafts I think you won't use", 'clearpost-simple-ai-auto-post' ),
		'change_plan'       => __( 'changing the plan', 'clearpost-simple-ai-auto-post' ),
		'revert_own_change' => __( 'putting back my own change', 'clearpost-simple-ai-auto-post' ),
	);
	$days = array();
	foreach ( $result['body']['permissions'] as $row ) {
		$ts = ! empty( $row['always_since'] ) ? strtotime( $row['always_since'] ) : false;
		if ( ! $ts || time() - $ts > 14 * DAY_IN_SECONDS || ! isset( $names[ $row['action_type'] ] ) ) {
			continue;
		}
		$day  = wp_date( 'Y-m-d', $ts );
		$time = wp_date( 'g:i A', $ts );
		$days[ $day ][ $ts . '|' . $time ][] = $names[ $row['action_type'] ];
	}
	if ( ! $days ) {
		return;
	}
	krsort( $days );
	?>
	<div class="cp-side" style="padding-top:62px">
		<h4 data-cp="side.h"><?php esc_html_e( 'Changed recently', 'clearpost-simple-ai-auto-post' ); ?></h4>
		<div class="cp-card" data-cp="card">
			<div class="cp-how" data-cp="how">
				<?php foreach ( $days as $day => $times ) : ?>
					<?php
					ksort( $times );
					$parts = array();
					foreach ( $times as $key => $kinds ) {
						$last    = array_pop( $kinds );
						$list    = $kinds ? implode( ', ', $kinds ) . ' ' . __( 'and', 'clearpost-simple-ai-auto-post' ) . ' ' . $last : $last;
						$parts[] = $list . ' (' . substr( $key, strpos( $key, '|' ) + 1 ) . ')';
					}
					?>
					<p><b><?php echo esc_html( wp_date( 'D M j', strtotime( $day . ' 12:00:00' ) ) . '.' ); ?></b> <?php echo esc_html( __( 'Always allow', 'clearpost-simple-ai-auto-post' ) . ' ' . implode( ', ', $parts ) . '.' ); ?></p>
				<?php endforeach; ?>
			</div>
		</div>
	</div>
	<?php
}

/**
 * Save one Settings change: POST /api/site-agent/settings.
 */
function saiap_ajax_agent_settings_save() {
	check_ajax_referer( 'saiap_work_feed', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
	}
	$field = isset( $_POST['field'] ) ? sanitize_key( wp_unslash( $_POST['field'] ) ) : '';
	$value = isset( $_POST['value'] ) ? sanitize_text_field( wp_unslash( $_POST['value'] ) ) : '';
	if ( 'email_cadence' === $field ) {
		$body = array( 'email_cadence' => $value );
	} elseif ( 'email_to' === $field ) {
		$body = array( 'email_to' => sanitize_email( $value ) );
	} elseif ( 'publish_time' === $field && in_array( $value, array( '07:00', '09:00', '12:00', '18:00' ), true ) ) {
		$body = array( 'publish_time' => $value );
	} elseif ( 'paused' === $field && in_array( $value, array( '0', '1' ), true ) ) {
		$body = array( 'paused' => '1' === $value );
	} elseif ( 'posts_limit' === $field && ( '' === $value || ctype_digit( $value ) ) ) {
		$body = array( 'posts_limit' => '' === $value ? null : (int) $value );
	} elseif ( in_array( $field, array( 'average_order', 'orders_per_customer', 'buy_rate' ), true ) ) {
		$n = (float) $value;
		// The buy rate is typed as "N in 100".
		$body = array( 'customer_value' => array( $field => 'buy_rate' === $field ? $n / 100 : $n ) );
	} else {
		wp_send_json_error( array( 'message' => 'Unknown setting' ), 400 );
	}
	$result = saiap_agent_api( 'POST', 'settings', array(), $body );
	if ( 200 !== $result['status'] ) {
		wp_send_json_error( array( 'message' => __( 'That did not go through, so nothing changed. Check the value and try again.', 'clearpost-simple-ai-auto-post' ) ), $result['status'] ? $result['status'] : 500 );
	}
	wp_send_json_success( $result['body'] );
}
add_action( 'wp_ajax_saiap_agent_settings_save', 'saiap_ajax_agent_settings_save' );

/**
 * The ClearPost sun on its indigo badge, as on the agent panel.
 */
function saiap_render_agent_mark() {
	?>
	<span class="cp-mark" aria-hidden="true"><svg viewBox="0 0 461 279" fill="#fff" aria-hidden="true"><rect x="17" y="236" width="426" height="43" rx="21.5"/><rect x="13.3154" y="142" width="65" height="43" rx="21.5" transform="rotate(18.0386 13.3154 142)"/><rect x="108.858" y="32.6328" width="65" height="43" rx="21.5" transform="rotate(52.5368 108.858 32.6328)"/><rect x="251.577" y="0.382324" width="65" height="43" rx="21.5" transform="rotate(90.5097 251.577 0.382324)"/><rect x="384.875" y="56.9009" width="65" height="43" rx="21.5" transform="rotate(123.768 384.875 56.9009)"/><rect x="460.145" y="182.293" width="65" height="43" rx="21.5" transform="rotate(160.788 460.145 182.293)"/><path d="M230.5 108C295.393 108 348 160.83 348 226C348 245.06 343.498 263.064 335.507 279H125.493C117.502 263.064 113 245.06 113 226C113 160.83 165.607 108 230.5 108Z"/></svg></span>
	<?php
}

/**
 * A small line icon for a Settings row (decorative).
 *
 * @param string $name chart, pen, check, doc, link, shield or chev.
 */
function saiap_render_settings_icon( $name ) {
	$paths = array(
		'chart'  => '<path d="M2 13.5h12"/><path d="M3.5 11l3-3.5 2.5 2 4-5"/>',
		'pen'    => '<path d="M10.5 2.5l3 3L6 13H3v-3z"/>',
		'check'  => '<path d="M3.5 8.5l3 3 6-7"/>',
		'doc'    => '<path d="M4 1.8h5.2L12.5 5v9.2H4z"/><path d="M9 1.8V5h3.5M6 8h4.5M6 10.5h4.5"/>',
		'link'   => '<path d="M6.5 9.5l3-3"/><path d="M7.5 4.5l1-1a2.5 2.5 0 0 1 3.5 3.5l-1 1M8.5 11.5l-1 1A2.5 2.5 0 0 1 4 9l1-1"/>',
		'shield' => '<path d="M8 1.8l5 2v4c0 3-2.2 5.3-5 6.4C5.2 13.1 3 10.8 3 7.8v-4z"/><path d="M8 5.5v3M8 10.6v.1"/>',
		'chev'   => '<path d="M4 6l4 4 4-4"/>',
		'clock'  => '<circle cx="8" cy="8" r="6"/><path d="M8 4.8V8l2.2 1.6"/>',
	);
	if ( ! isset( $paths[ $name ] ) ) {
		return;
	}
	// The markup is a fixed string from the table above.
	echo '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths[ $name ] . '</svg>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}

/**
 * Plan and billing: the trial or plan in one line, and what to do next.
 *
 * @param string $scenario saiap_get_user_scenario().
 */
function saiap_render_settings_plan_group( $scenario ) {
	$checkout = saiap_get_checkout_url();
	// "Buy more usage" opens Settings here (#cp-usage): the group's head, the plan line, then the meter (mock 8.4).
	?>
	<div class="cp-grp" id="cp-usage">
		<div class="cp-grp__h" data-cp="group.h"><h3><?php esc_html_e( 'Plan and billing', 'clearpost-simple-ai-auto-post' ); ?></h3></div>
		<div class="cp-conn" style="border-top:0" data-cp="conn">
			<?php saiap_render_settings_icon( 'shield' ); ?>
			<?php if ( 'active_trial' === $scenario ) : ?>
				<span>
					<?php
					/* translators: %1$d: current day, %2$d: total days */
					echo esc_html( sprintf( __( 'Free trial, day %1$d of %2$d', 'clearpost-simple-ai-auto-post' ), saiap_get_trial_current_day(), saiap_get_trial_total_days() ) );
					?>
					<small>&middot;
					<?php
					$price = saiap_plan_price_label();
					echo esc_html(
						'' !== $price
							/* translators: %s: the plan's monthly price, such as $99 */
							? sprintf( __( 'then %s a month, cancel any time', 'clearpost-simple-ai-auto-post' ), $price )
							: __( 'cancel any time', 'clearpost-simple-ai-auto-post' )
					);
					?>
					</small>
				</span>
				<a class="cp-btn cp-btn--primary" data-cp="btn" data-cp-state="primary" href="<?php echo esc_url( $checkout ); ?>" target="_blank" rel="noopener" data-saiap-upgrade="settings_plan"><?php esc_html_e( 'Subscribe', 'clearpost-simple-ai-auto-post' ); ?></a>
			<?php elseif ( 'expired_trial' === $scenario ) : ?>
				<?php $expires = saiap_get_trial_expires_at(); ?>
				<span>
					<?php
					echo esc_html(
						$expires
							/* translators: %s: the day the trial ended, e.g. Oct 1 */
							? sprintf( __( 'Free trial ended %s', 'clearpost-simple-ai-auto-post' ), wp_date( 'M j', strtotime( $expires ) ) )
							: __( 'Free trial ended', 'clearpost-simple-ai-auto-post' )
					);
					?>
					<small>&middot;
					<?php
					$price = saiap_plan_price_label();
					echo esc_html(
						'' !== $price
							/* translators: %s: the plan's monthly price, such as $99 */
							? sprintf( __( '%s a month to continue, cancel any time', 'clearpost-simple-ai-auto-post' ), $price )
							: __( 'subscribe to continue, cancel any time', 'clearpost-simple-ai-auto-post' )
					);
					?>
					</small>
				</span>
				<a class="cp-btn cp-btn--primary" data-cp="btn" data-cp-state="primary" href="<?php echo esc_url( $checkout ); ?>" target="_blank" rel="noopener" data-saiap-upgrade="settings_plan_expired"><?php esc_html_e( 'Subscribe', 'clearpost-simple-ai-auto-post' ); ?></a>
			<?php elseif ( 'paid' === $scenario ) : ?>
				<?php $price = saiap_paid_price_label(); ?>
				<span><?php echo esc_html( saiap_plan_name() ); ?><?php if ( '' !== $price ) : ?> <small>&middot; <?php echo esc_html( $price ); ?></small><?php endif; ?></span>
				<a class="cp-btn" data-cp="btn" href="<?php echo esc_url( admin_url( 'admin.php?page=saiap&tab=premium' ) ); ?>"><?php esc_html_e( 'Your license key', 'clearpost-simple-ai-auto-post' ); ?></a>
			<?php else : ?>
				<span><?php esc_html_e( 'No plan yet', 'clearpost-simple-ai-auto-post' ); ?> <small>&middot; <?php esc_html_e( '7-day free trial available', 'clearpost-simple-ai-auto-post' ); ?></small></span>
				<a class="cp-btn cp-btn--primary" data-cp="btn" data-cp-state="primary" href="<?php echo esc_url( admin_url( 'admin.php?page=saiap&tab=premium' ) ); ?>"><?php esc_html_e( 'Start free trial', 'clearpost-simple-ai-auto-post' ); ?></a>
			<?php endif; ?>
		</div>
		<?php saiap_render_usage_meter(); ?>
		<?php if ( 'paid' === $scenario ) : ?>
			<div class="cp-conn" data-cp="conn">
				<?php saiap_render_settings_icon( 'doc' ); ?>
				<span><?php esc_html_e( 'Cancel any time', 'clearpost-simple-ai-auto-post' ); ?> <small>&middot; <?php esc_html_e( "on Stripe's billing page, where you can also update your card. Everything published stays on your site.", 'clearpost-simple-ai-auto-post' ); ?></small></span>
				<a class="cp-btn" data-cp="btn" href="<?php echo esc_url( saiap_billing_portal_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Cancel subscription', 'clearpost-simple-ai-auto-post' ); ?></a>
			</div>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * The link to Stripe's billing page for this site's own subscription (D43): Settings' "Cancel subscription" and the
 * failed-renewal note's "Update your card". It goes through admin-post.php, which asks ClearPost for the page.
 *
 * @return string
 */
function saiap_billing_portal_url() {
	return add_query_arg(
		array(
			'action'   => 'saiap_billing_portal',
			'_wpnonce' => wp_create_nonce( 'saiap_billing_portal' ),
		),
		admin_url( 'admin-post.php' )
	);
}

/**
 * Open Stripe's billing page: POST /api/site-agent/billing-portal with this site's key, then redirect to the page it
 * returns (a one-time session for this customer, or Stripe's sign-in page). Stripe sends her back to Settings.
 */
function saiap_billing_portal() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sign in as an administrator of this site to manage billing.', 'clearpost-simple-ai-auto-post' ), 403 );
	}
	check_admin_referer( 'saiap_billing_portal' );
	$result = saiap_agent_api( 'POST', 'billing-portal', array(), array( 'return_url' => admin_url( 'admin.php?page=saiap&tab=ai-settings' ) ) );
	$url    = ( 200 === $result['status'] && is_array( $result['body'] ) && isset( $result['body']['url'] ) ) ? (string) $result['body']['url'] : '';
	// Only ever to Stripe's billing host, whatever the answer says.
	if ( 0 === strpos( $url, 'https://' ) && 'billing.stripe.com' === wp_parse_url( $url, PHP_URL_HOST ) ) {
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}
	wp_die(
		wp_kses_post(
			sprintf(
				/* translators: %s: support email address link */
				__( "We couldn't open Stripe's billing page just now. Your subscription and your site are unchanged. Try again in a minute, or write to %s and we'll handle it for you.", 'clearpost-simple-ai-auto-post' ),
				'<a href="mailto:support@clearpostplugin.com">support@clearpostplugin.com</a>'
			)
		),
		esc_html__( 'Billing', 'clearpost-simple-ai-auto-post' ),
		array( 'back_link' => true )
	);
}
add_action( 'admin_post_saiap_billing_portal', 'saiap_billing_portal' );

/**
 * The one Search Console connection start (Settings, the Results tab's Connect): the backend's OAuth start, a top-level
 * navigation, so it stays pointed at the backend directly. `$return_url`: where she lands after Google (Christian,
 * 2026-11-09: a Connect button where she is, with no trip to Settings).
 */
function saiap_gsc_connect_url( $return_url ) {
	$premium_api_url = str_replace( 'host.docker.internal', 'localhost', SAIAP_PREMIUM_API_URL );
	return $premium_api_url . '/api/gsc/oauth/start?' . http_build_query(
		array(
			'domain'     => saiap_get_server_host(),
			'return_url' => $return_url,
		)
	);
}

/**
 * Render the Google Search Console integration settings card.
 * Only shown for premium/trial users.
 */
function saiap_render_gsc_settings() {
	$license_key = get_option( 'saiap_license_key', '' );
	if ( empty( $license_key ) ) {
		return;
	}

	$gsc_nonce       = wp_create_nonce( 'saiap_gsc_nonce' );
	// Redirect to dashboard after OAuth so the auto-review can trigger.
	$connect_url     = saiap_gsc_connect_url( admin_url( 'admin.php?page=saiap&tab=home' ) );
	// Status and disconnect are XHR calls: proxied through admin-ajax to avoid CORS.
	$status_url      = admin_url( 'admin-ajax.php?action=saiap_gsc_status&_wpnonce=' . $gsc_nonce );
	$disconnect_url  = admin_url( 'admin-ajax.php?action=saiap_gsc_disconnect&_wpnonce=' . $gsc_nonce );

	// Check for return from OAuth flow.
	$gsc_error     = isset( $_GET['gsc_error'] ) ? sanitize_text_field( wp_unslash( $_GET['gsc_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	?>
	<?php if ( $gsc_error ) : ?>
		<div class="notice notice-error inline" style="margin: 0 18px 10px;">
			<p data-cp="event">
			<?php
			switch ( $gsc_error ) {
				case 'denied':
					esc_html_e( 'Google Search Console access was denied. Please try again.', 'clearpost-simple-ai-auto-post' );
					break;
				case 'no_properties':
					esc_html_e( 'No Search Console properties found. Make sure your site is added to Google Search Console first.', 'clearpost-simple-ai-auto-post' );
					break;
				case 'no_match':
					esc_html_e( 'Could not match a Search Console property to this site\'s domain. Check your GSC properties.', 'clearpost-simple-ai-auto-post' );
					break;
				default:
					esc_html_e( 'Failed to connect Google Search Console. Please try again.', 'clearpost-simple-ai-auto-post' );
			}
			?>
			</p>
		</div>
	<?php endif; ?>
	<div class="cp-conn" style="border-top:0" id="saiap-gsc-card" data-cp="conn">
		<?php saiap_render_settings_icon( 'chart' ); ?>
		<span><?php esc_html_e( 'Google Search Console', 'clearpost-simple-ai-auto-post' ); ?> <small id="saiap-gsc-detail"></small></span>
		<button type="button" class="cp-btn" id="saiap-gsc-disconnect" data-cp="btn" hidden><?php esc_html_e( 'Disconnect', 'clearpost-simple-ai-auto-post' ); ?></button>
		<a href="<?php echo esc_url( $connect_url ); ?>" class="cp-btn cp-btn--primary" id="saiap-gsc-connect" data-cp="btn" data-cp-state="primary" hidden><?php esc_html_e( 'Connect', 'clearpost-simple-ai-auto-post' ); ?></a>
	</div>

	<script>
	(function() {
		var statusUrl = <?php echo wp_json_encode( $status_url ); ?>;
		var disconnectUrl = <?php echo wp_json_encode( $disconnect_url ); ?>;
		var detail = document.getElementById('saiap-gsc-detail');
		var disconnectBtn = document.getElementById('saiap-gsc-disconnect');
		var connectBtn = document.getElementById('saiap-gsc-connect');
		var notConnected = <?php echo wp_json_encode( '· ' . __( 'not connected', 'clearpost-simple-ai-auto-post' ) ); ?>;
		function show(connected, property, since) {
			var when = since ? new Date(since) : null;
			var on = when && !isNaN(when) ? ', connected ' + when.toLocaleDateString('en-US', { month: 'short', day: 'numeric' }) : '';
			detail.textContent = connected ? '· ' + String(property || '').replace(/^sc-domain:/, '').replace(/^https?:\/\//, '').replace(/\/$/, '') + on : notConnected;
			disconnectBtn.hidden = !connected;
			connectBtn.hidden = connected;
		}
		fetch(statusUrl)
			.then(function(r) { return r.json(); })
			.then(function(data) { show(!!data.connected, data.property_url, data.connected_at); })
			.catch(function() { show(false); });

		disconnectBtn.addEventListener('click', function() {
			if (!confirm(<?php echo wp_json_encode( __( 'Disconnect Google Search Console?', 'clearpost-simple-ai-auto-post' ) ); ?>)) {
				return;
			}
			// J23: change the screen only when the disconnect really happened.
			var failed = function() {
				detail.textContent = <?php echo wp_json_encode( '· ' . __( 'still connected. We could not disconnect it just now, so nothing changed. Please try again in a moment.', 'clearpost-simple-ai-auto-post' ) ); ?>;
			};
			fetch(disconnectUrl)
				.then(function(r) { return r.json(); })
				.then(function(data) { if (data && data.success) { show(false); } else { failed(); } })
				.catch(failed);
		});
	})();
	</script>
	<?php
}