<?php
/**
 * ClearPost MCP server registration.
 *
 * Boots the bundled WordPress/mcp-adapter (lib/mcp/) and registers a custom
 * MCP server at /wp-json/clearpost/mcp exposing the ClearPost abilities as
 * first-class named tools.
 *
 * This file must stay parseable on PHP 7.2 (plugin minimum). The adapter
 * itself requires PHP 7.4+, so its autoloader is only required behind a
 * runtime version guard.
 *
 * @package simple-ai-auto-post
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Load the bundled WordPress Abilities API if it isn't already provided.
 *
 * The Abilities API ships in WP core starting 6.9. Until then, our bundled
 * copy (lib/abilities-api/, vendored from wordpress/abilities-api ^0.5.0)
 * supplies wp_register_ability() so the MCP server can boot on the WP
 * versions our customers run today.
 */
function saiap_load_bundled_abilities_api() {
	if ( function_exists( 'wp_register_ability' ) ) {
		return; // Provided by WP core or another plugin, don't double-load.
	}
	// The bundled copy needs PHP 7.4+. On older PHP the MCP server stays off
	// (saiap_mcp_server_supported), so there is nothing to load it for.
	if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
		return;
	}
	$autoload = plugin_dir_path( __FILE__ ) . '../lib/abilities-api/autoload.php';
	if ( file_exists( $autoload ) ) {
		require_once $autoload;
	}
}
// Plugin load order: must run before saiap_mcp_server_boot so the
// function_exists check inside it passes.
add_action( 'plugins_loaded', 'saiap_load_bundled_abilities_api', 1 );

/**
 * Whether the MCP server can run in this environment.
 *
 * @return bool
 */
function saiap_mcp_server_supported() {
	// Adapter requires PHP 7.4+.
	if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
		return false;
	}
	// Bundled lib/abilities-api/ loads at plugins_loaded:1, so by the time
	// saiap_mcp_server_boot() (plugins_loaded:10 default) runs this should
	// always be true. The check remains as a safety net in case the bundle
	// is missing on disk (e.g. a malformed release zip).
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return false;
	}
	return true;
}

/**
 * Load the bundled mcp-adapter and boot the adapter singleton.
 */
function saiap_mcp_server_boot() {
	if ( ! saiap_mcp_server_supported() ) {
		return;
	}

	try {
		// If another plugin already loaded the adapter, reuse it instead of
		// loading our bundled copy (avoids duplicate-class conflicts).
		if ( ! class_exists( 'WP\\MCP\\Core\\McpAdapter' ) ) {
			$autoload = plugin_dir_path( __FILE__ ) . '../lib/mcp/autoload.php';
			if ( ! file_exists( $autoload ) ) {
				return;
			}
			require_once $autoload;
		}

		if ( ! class_exists( 'WP\\MCP\\Core\\McpAdapter' ) ) {
			return;
		}

		call_user_func( array( 'WP\\MCP\\Core\\McpAdapter', 'instance' ) );

		add_action( 'mcp_adapter_init', 'saiap_mcp_register_server' );
	} catch ( \Throwable $e ) {
		error_log( 'ClearPost MCP boot failed: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
add_action( 'plugins_loaded', 'saiap_mcp_server_boot' );

/**
 * The abilities the MCP address offers, and the only ones a change this site collects may run (site-collect.php).
 *
 * @return string[]
 */
function saiap_mcp_server_abilities() {
	return array(
		'clearpost/list-posts',
		'clearpost/get-post',
		'clearpost/update-post',
		'clearpost/bulk-find-replace',
		'clearpost/get-post-performance',
		'clearpost/get-content-calendar',
		'clearpost/get-keywords',
		'clearpost/get-site-metrics',
		'clearpost/get-strategy-context',
		'clearpost/generate-post',
		'clearpost/add-to-calendar',
		'clearpost/set-keyword-tracking',
		'clearpost/get-seo-meta',
		'clearpost/update-seo-meta',
		'clearpost/get-menus',
		'clearpost/update-menu',
		'clearpost/get-site-identity',
		'clearpost/update-site-identity',
		'clearpost/get-head-code',

		// An ability absent from THIS array is registered and never appears in
		// tools/list, so it can never be called, here or in a collected change.
		//
		// set-head-code is left out on purpose (MCPAbilityExposureTest lists it).
		// The license key is a bearer token, and what it writes prints in the
		// <head> of every page, so three review rounds kept finding ways to
		// deindex or hijack a site through it. Our server never sends it.
		// get-head-code stays: it reads what prints, and what no longer does.

		'clearpost/audit-taxonomy',
		'clearpost/manage-term',
		'clearpost/merge-terms',
		'clearpost/set-redirect',
		'clearpost/list-redirects',
		'clearpost/set-post-schema',
		'clearpost/resolve-url',
		'clearpost/upload-media',
		'clearpost/set-featured-image',
		'clearpost/set-alt-text',
		'clearpost/insert-image',
		'clearpost/trash-draft',
		'clearpost/untrash-post',
	);
}

/**
 * Register the ClearPost MCP server with the adapter.
 *
 * @param object $adapter WP\MCP\Core\McpAdapter instance.
 */
function saiap_mcp_register_server( $adapter ) {
	$result = $adapter->create_server(
		'clearpost',
		'clearpost',
		'mcp',
		'ClearPost MCP',
		'ClearPost SEO content tools: list, read, update, and generate posts, bulk find-replace, content calendar, keyword tracking, site strategy context, navigation menus, site identity, and Google Search Console performance.',
		defined( 'SAIAP_VERSION' ) ? SAIAP_VERSION : '1.0.0',
		array( 'WP\\MCP\\Transport\\HttpTransport' ),
		'WP\\MCP\\Infrastructure\\ErrorHandling\\ErrorLogMcpErrorHandler',
		null,
		saiap_mcp_server_abilities(),
		array(),
		array(),
		'saiap_mcp_transport_permission'
	);

	if ( is_wp_error( $result ) ) {
		error_log( 'ClearPost MCP server registration failed: ' . $result->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}

/**
 * Transport-level permission gate for the ClearPost MCP endpoint.
 *
 * Accepts either a logged-in user with edit_posts, or a Bearer token
 * matching the site's license key (saiap_license_key option).
 *
 * @return bool
 */
function saiap_mcp_transport_permission() {
	return current_user_can( 'edit_posts' ) || saiap_mcp_bearer_authenticated();
}

/**
 * Whether the MCP endpoint is live on this site (for the dashboard card).
 *
 * @return bool
 */
function saiap_mcp_server_active() {
	return saiap_mcp_server_supported() && class_exists( 'WP\\MCP\\Core\\McpAdapter' );
}

/**
 * Render the "AI Assistants (MCP)" dashboard card.
 */
function saiap_render_mcp_card() {
	if ( ! current_user_can( 'edit_posts' ) ) {
		return;
	}

	$active = saiap_mcp_server_active();

	// AN MCP CLIENT AUTHENTICATES WITH THE LICENCE KEY AND NOTHING ELSE.
	// saiap_mcp_bearer_authenticated() (mcp-abilities.php:708-719) returns false
	// the moment saiap_license_key is empty, so with no key the setup block below
	// is a copy-paste command ending in "Authorization: Bearer " with nothing
	// after it, under a card badged Enabled and a line claiming the key is shown
	// above. The connection details are only drawn when there is a key to put in
	// them.
	$license_key = (string) get_option( 'saiap_license_key', '' );
	$connectable = $active && '' !== $license_key;
	?>
	<div class="saiap-mcp-card" style="background: #fff; border: 1px solid #e2e4e7; border-radius: 8px; padding: 20px 24px; margin-top: 24px;">
		<h3 style="margin: 0 0 4px;">
			<?php esc_html_e( 'AI Assistants (MCP)', 'clearpost-simple-ai-auto-post' ); ?>
			<?php if ( $connectable ) : ?>
				<span style="display: inline-block; margin-left: 8px; padding: 2px 10px; font-size: 12px; font-weight: 600; color: #00663d; background: #e5f5ec; border-radius: 10px; vertical-align: middle;"><?php esc_html_e( 'Enabled', 'clearpost-simple-ai-auto-post' ); ?></span>
			<?php endif; ?>
		</h3>
		<?php if ( ! $active ) : ?>
			<p style="margin: 8px 0 0; color: #646970;">
				<?php esc_html_e( 'Connect Claude, Cursor, or any MCP client to manage your ClearPost content. Requires PHP 7.4 or newer.', 'clearpost-simple-ai-auto-post' ); ?>
			</p>
		<?php elseif ( ! $connectable ) : ?>
			<p style="margin: 8px 0 12px; color: #646970;">
				<?php esc_html_e( 'Connect Claude, Cursor, or any MCP client to list, update, and measure your ClearPost posts, and ask it how a post is doing in Google.', 'clearpost-simple-ai-auto-post' ); ?>
			</p>
			<p style="margin: 0 0 12px; color: #1d2327;">
				<?php esc_html_e( 'An AI client signs in with your license key, and this site does not have one yet. The setup details appear here once it does.', 'clearpost-simple-ai-auto-post' ); ?>
			</p>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=saiap&tab=premium' ) ); ?>" class="button button-primary">
				<?php esc_html_e( 'Get a license key', 'clearpost-simple-ai-auto-post' ); ?>
			</a>
		<?php else : ?>
			<?php
			$endpoint = rest_url( 'clearpost/mcp' );
			?>
			<p style="margin: 8px 0 12px; color: #646970;">
				<?php esc_html_e( 'Connect Claude, Cursor, or any MCP client to list, update, and measure your ClearPost posts. Ask your assistant "how is my latest post doing in Google?" and get real Search Console numbers.', 'clearpost-simple-ai-auto-post' ); ?>
			</p>
			<p style="margin: 0 0 12px; color: #1d2327;">
				<?php esc_html_e( 'Add the server to your AI client using the endpoint and license key below:', 'clearpost-simple-ai-auto-post' ); ?>
			</p>
			<p style="margin: 0 0 4px; font-weight: 600;"><?php esc_html_e( 'Endpoint', 'clearpost-simple-ai-auto-post' ); ?></p>
			<code style="display: block; padding: 8px 12px; background: #f6f7f7; border-radius: 4px; margin-bottom: 12px; user-select: all;"><?php echo esc_html( $endpoint ); ?></code>
			<p style="margin: 0 0 4px; font-weight: 600;"><?php esc_html_e( 'Claude Code', 'clearpost-simple-ai-auto-post' ); ?></p>
			<code style="display: block; padding: 8px 12px; background: #f6f7f7; border-radius: 4px; margin-bottom: 12px; user-select: all; white-space: pre-wrap; word-break: break-all;">claude mcp add --transport http clearpost <?php echo esc_html( $endpoint ); ?> --header "Authorization: Bearer <?php echo esc_html( $license_key ); ?>"</code>
			<p style="margin: 0 0 4px; font-weight: 600;"><?php esc_html_e( 'Claude Desktop / Cursor (JSON config)', 'clearpost-simple-ai-auto-post' ); ?></p>
			<code style="display: block; padding: 8px 12px; background: #f6f7f7; border-radius: 4px; margin-bottom: 12px; user-select: all; white-space: pre-wrap; word-break: break-all;">{
  "mcpServers": {
    "clearpost": {
      "command": "npx",
      "args": ["-y", "mcp-remote", "<?php echo esc_html( $endpoint ); ?>", "--header", "Authorization: Bearer <?php echo esc_html( $license_key ); ?>"]
    }
  }
}</code>
			<p style="margin: 0 0 4px; font-weight: 600;"><?php esc_html_e( 'ChatGPT (Pro / Plus with Developer Mode)', 'clearpost-simple-ai-auto-post' ); ?></p>
			<div style="display: block; padding: 12px 16px; background: #f6f7f7; border-radius: 4px; margin-bottom: 4px; color: #1d2327; font-size: 13px; line-height: 1.6;">
				<ol style="margin: 0; padding-left: 20px;">
					<li><?php esc_html_e( 'In ChatGPT, open Settings → Connectors → Create.', 'clearpost-simple-ai-auto-post' ); ?></li>
					<li><?php
						printf(
							/* translators: %s: URL endpoint */
							esc_html__( 'Paste the endpoint URL: %s', 'clearpost-simple-ai-auto-post' ),
							'<code style="background:#fff;padding:1px 4px;border-radius:3px;">' . esc_html( $endpoint ) . '</code>'
						);
					?></li>
					<li><?php esc_html_e( 'Choose Bearer authentication and paste the license key shown above.', 'clearpost-simple-ai-auto-post' ); ?></li>
				</ol>
				<p style="margin: 8px 0 0; color: #646970; font-size: 12px;">
					<?php esc_html_e( 'Developer Mode is in beta and only available on ChatGPT Pro and Plus. The free tier and Enterprise standard tier do not yet support arbitrary custom MCP tools, only the built-in search/fetch tools. If your connector setup rejects the Bearer header, OpenAI is still expanding auth support; check their connector docs for the current state.', 'clearpost-simple-ai-auto-post' ); ?>
				</p>
			</div>
			<details style="margin: 16px 0 0;">
				<?php $saiap_tools = saiap_mcp_server_abilities(); ?>
				<summary style="cursor: pointer; font-weight: 600; color: #1d2327;">
					<?php
					/* translators: %d: how many tools the AI assistant can use on this site */
					printf( esc_html__( 'Available tools (%d)', 'clearpost-simple-ai-auto-post' ), count( $saiap_tools ) );
					?>
				</summary>
				<ul style="margin: 8px 0 0 20px; color: #1d2327; font-size: 13px; line-height: 1.8;">
					<?php foreach ( $saiap_tools as $saiap_tool ) : ?>
						<?php $saiap_ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $saiap_tool ) : null; ?>
						<li><strong><?php echo esc_html( str_replace( 'clearpost/', '', $saiap_tool ) ); ?></strong><?php echo $saiap_ability ? ': ' . esc_html( $saiap_ability->get_label() ) : ''; ?></li>
					<?php endforeach; ?>
				</ul>
			</details>
			<p style="margin: 12px 0 0; color: #646970; font-size: 12px;">
				<?php esc_html_e( 'Your license key is shown above so you can paste it into your AI client. Tools respect your WordPress permissions; Search Console data additionally requires an administrator account.', 'clearpost-simple-ai-auto-post' ); ?>
			</p>
		<?php endif; ?>
	</div>
	<?php
}
