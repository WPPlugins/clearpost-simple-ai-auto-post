<?php
/**
 * Site chrome tools — navigation menus and site identity.
 *
 * The MCP surface covers posts and pages but had no route for site chrome, so
 * an agent could publish a page and then not link to it from anywhere. These
 * handlers close that gap for the two things that actually come up: menus and
 * the site title/tagline/footer line.
 *
 * Deliberately narrow. Theme mods are written through a whitelist
 * (saiap_site_identity_allowed_mods) rather than accepting arbitrary keys, and
 * nothing here touches templates, CSS, or plugin options. A general "edit the
 * theme" tool eventually white-screens somebody's site.
 *
 * Exposed via clearpost/get-menus, clearpost/update-menu,
 * clearpost/get-site-identity and clearpost/update-site-identity.
 *
 * @package Simple_Ai_Auto_Post
 * @since 2.0.71
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Theme mods this plugin is willing to write.
 *
 * Themes name their footer setting inconsistently, so several common keys are
 * accepted. Anything not listed here is rejected rather than written blind.
 *
 * @return string[]
 */
function saiap_site_identity_allowed_mods() {
	return apply_filters(
		'saiap_site_identity_allowed_mods',
		array(
			'footer_text',
			'footer_credit',
			'copyright_text',
			'footer_copyright',
		)
	);
}

/**
 * Shape a menu item for output.
 *
 * wp_get_nav_menu_items() returns WP_Post objects decorated by
 * wp_setup_nav_menu_item() with title/url/type/object/object_id/menu_item_parent.
 * Those fields are real at runtime but absent from PHPStan's WP_Post stub, so
 * they are ignored in phpstan.neon rather than guarded here.
 *
 * @param WP_Post $item Decorated nav menu item.
 * @return array<string,mixed>
 */
function saiap_menu_item_to_array( $item ) {
	return array(
		'id'        => (int) $item->ID,
		'title'     => (string) $item->title,
		'url'       => (string) $item->url,
		'parent'    => (int) $item->menu_item_parent,
		'order'     => (int) $item->menu_order,
		'object'    => (string) $item->object,
		'object_id' => (int) $item->object_id,
		'type'      => (string) $item->type,
	);
}

/**
 * MCP handler: clearpost/get-menus
 *
 * Lists navigation menus, which theme locations they are assigned to, and the
 * items in each.
 *
 * @param array<string,mixed> $input Unused.
 * @return array<string,mixed>
 */
function saiap_mcp_get_menus( $input = array() ) {
	unset( $input );

	$menus     = wp_get_nav_menus();
	$locations = get_nav_menu_locations();
	$registered = get_registered_nav_menus();

	$out = array();
	foreach ( $menus as $menu ) {
		$assigned = array();
		foreach ( $locations as $location => $menu_id ) {
			if ( (int) $menu_id === (int) $menu->term_id ) {
				$assigned[] = $location;
			}
		}

		$items = wp_get_nav_menu_items( $menu->term_id );
		$out[] = array(
			'menu_id'   => (int) $menu->term_id,
			'name'      => (string) $menu->name,
			'slug'      => (string) $menu->slug,
			'locations' => $assigned,
			'items'     => is_array( $items ) ? array_map( 'saiap_menu_item_to_array', $items ) : array(),
		);
	}

	return array(
		'menus'                => $out,
		'registered_locations' => $registered,
	);
}

/**
 * MCP handler: clearpost/update-menu
 *
 * Adds, removes or reorders items in a navigation menu. Returns the resulting
 * menu so the caller can verify rather than trusting the response.
 *
 * @param array<string,mixed> $input Tool input.
 * @return array<string,mixed>|WP_Error
 */
function saiap_mcp_update_menu( $input = array() ) {
	$menu_id = isset( $input['menu_id'] ) ? (int) $input['menu_id'] : 0;
	$name    = isset( $input['menu_name'] ) ? trim( (string) $input['menu_name'] ) : '';

	if ( ! $menu_id && '' !== $name ) {
		$menu = wp_get_nav_menu_object( $name );
		if ( $menu ) {
			$menu_id = (int) $menu->term_id;
		}
	}

	if ( ! $menu_id ) {
		return new WP_Error(
			'menu_not_found',
			__( 'Provide a valid menu_id or menu_name. Call clearpost/get-menus to list them.', 'clearpost-simple-ai-auto-post' )
		);
	}

	if ( ! wp_get_nav_menu_object( $menu_id ) ) {
		return new WP_Error( 'menu_not_found', __( 'No menu with that id exists.', 'clearpost-simple-ai-auto-post' ) );
	}

	$action = isset( $input['action'] ) ? sanitize_key( (string) $input['action'] ) : '';
	if ( ! in_array( $action, array( 'add', 'remove', 'reorder' ), true ) ) {
		return new WP_Error( 'invalid_input', __( 'action must be one of: add, remove, reorder.', 'clearpost-simple-ai-auto-post' ) );
	}

	if ( 'add' === $action ) {
		$title = isset( $input['title'] ) ? sanitize_text_field( (string) $input['title'] ) : '';
		$url   = isset( $input['url'] ) ? esc_url_raw( (string) $input['url'] ) : '';
		$obj   = isset( $input['object_id'] ) ? (int) $input['object_id'] : 0;

		if ( '' === $title ) {
			return new WP_Error( 'invalid_input', __( 'title is required when action is "add".', 'clearpost-simple-ai-auto-post' ) );
		}
		if ( '' === $url && ! $obj ) {
			return new WP_Error( 'invalid_input', __( 'Provide either url or object_id when action is "add".', 'clearpost-simple-ai-auto-post' ) );
		}

		$item = array(
			'menu-item-title'   => $title,
			'menu-item-status'  => 'publish',
			'menu-item-parent-id' => isset( $input['parent'] ) ? (int) $input['parent'] : 0,
		);

		if ( $obj ) {
			$item['menu-item-object-id'] = $obj;
			$item['menu-item-object']    = get_post_type( $obj ) ? get_post_type( $obj ) : 'page';
			$item['menu-item-type']      = 'post_type';
		} else {
			$item['menu-item-url']  = $url;
			$item['menu-item-type'] = 'custom';
		}

		if ( isset( $input['position'] ) ) {
			$item['menu-item-position'] = (int) $input['position'];
		}

		$new_id = wp_update_nav_menu_item( $menu_id, 0, $item );
		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}
	} elseif ( 'remove' === $action ) {
		$item_id = isset( $input['item_id'] ) ? (int) $input['item_id'] : 0;
		if ( ! $item_id ) {
			return new WP_Error( 'invalid_input', __( 'item_id is required when action is "remove".', 'clearpost-simple-ai-auto-post' ) );
		}
		$deleted = is_nav_menu_item( $item_id ) ? wp_delete_post( $item_id, true ) : false;
		if ( ! $deleted ) {
			return new WP_Error( 'item_not_found', __( 'That menu item does not exist in this site.', 'clearpost-simple-ai-auto-post' ) );
		}
	} else {
		$order = isset( $input['item_order'] ) && is_array( $input['item_order'] ) ? $input['item_order'] : array();
		if ( empty( $order ) ) {
			return new WP_Error( 'invalid_input', __( 'item_order (array of menu item ids) is required when action is "reorder".', 'clearpost-simple-ai-auto-post' ) );
		}
		$position = 0;
		foreach ( $order as $item_id ) {
			$item_id = (int) $item_id;
			if ( ! is_nav_menu_item( $item_id ) ) {
				return new WP_Error(
					'item_not_found',
					/* translators: %d: menu item id */
					sprintf( __( 'Menu item %d does not exist; nothing was reordered.', 'clearpost-simple-ai-auto-post' ), $item_id )
				);
			}
			++$position;
			// Only the order changes. wp_update_nav_menu_item() fills every field
			// it is not given with a blank default, which would turn the item
			// into an empty custom link.
			$moved = wp_update_post(
				array(
					'ID'         => $item_id,
					'menu_order' => $position,
				),
				true
			);
			if ( is_wp_error( $moved ) ) {
				return $moved;
			}
		}
	}

	$items = wp_get_nav_menu_items( $menu_id );

	return array(
		'menu_id' => $menu_id,
		'action'  => $action,
		'items'   => is_array( $items ) ? array_map( 'saiap_menu_item_to_array', $items ) : array(),
	);
}

/**
 * MCP handler: clearpost/get-site-identity
 *
 * Reports site title, tagline and the writable theme mods, so a caller can see
 * what can actually be changed on this theme before trying.
 *
 * @param array<string,mixed> $input Unused.
 * @return array<string,mixed>
 */
function saiap_mcp_get_site_identity( $input = array() ) {
	unset( $input );

	$mods = array();
	foreach ( saiap_site_identity_allowed_mods() as $key ) {
		$value = get_theme_mod( $key, null );
		if ( null !== $value ) {
			$mods[ $key ] = is_scalar( $value ) ? (string) $value : '';
		}
	}

	return array(
		'site_title'        => get_bloginfo( 'name' ),
		'tagline'           => get_bloginfo( 'description' ),
		'theme'             => (string) get_stylesheet(),
		'theme_mods_set'    => $mods,
		'writable_mod_keys' => saiap_site_identity_allowed_mods(),
	);
}

/**
 * MCP handler: clearpost/update-site-identity
 *
 * Updates site title, tagline and whitelisted theme mods.
 *
 * Returns which keys were actually applied. Themes vary in whether they read a
 * given mod at all, so the response reports what was written rather than
 * implying it is rendered — verify against the page HTML.
 *
 * @param array<string,mixed> $input Tool input.
 * @return array<string,mixed>|WP_Error
 */
function saiap_mcp_update_site_identity( $input = array() ) {
	$updated  = array();
	$rejected = array();

	if ( isset( $input['site_title'] ) ) {
		update_option( 'blogname', sanitize_text_field( (string) $input['site_title'] ) );
		$updated[] = 'site_title';
	}

	if ( isset( $input['tagline'] ) ) {
		update_option( 'blogdescription', sanitize_text_field( (string) $input['tagline'] ) );
		$updated[] = 'tagline';
	}

	if ( isset( $input['theme_mods'] ) && is_array( $input['theme_mods'] ) ) {
		$allowed = saiap_site_identity_allowed_mods();
		foreach ( $input['theme_mods'] as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( ! in_array( $key, $allowed, true ) ) {
				$rejected[] = $key;
				continue;
			}
			set_theme_mod( $key, wp_kses_post( (string) $value ) );
			$updated[] = 'theme_mods.' . $key;
		}
	}

	if ( empty( $updated ) && empty( $rejected ) ) {
		return new WP_Error(
			'invalid_input',
			__( 'Nothing to update. Provide site_title, tagline, or theme_mods.', 'clearpost-simple-ai-auto-post' )
		);
	}

	return array(
		'updated'           => $updated,
		'rejected_keys'     => $rejected,
		'writable_mod_keys' => saiap_site_identity_allowed_mods(),
		'note'              => __( 'Theme mods were written, but not every theme reads every key. Verify against the rendered page.', 'clearpost-simple-ai-auto-post' ),
	);
}
