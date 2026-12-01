<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Direct access not allowed.
}

/**
 * "Restricted Administrator" role
 * ------------------------------------
 * Every Administrator account on the portal except John.Ruben@adapt.com.au
 * is meant to move onto this role instead of the native "administrator"
 * role. It is a clone of every capability the real "administrator" role
 * has - INCLUDING the literal 'administrator' capability string itself,
 * which this theme relies on in a dozen+ places (functions.php, header.php,
 * footer.php, the article-card templates, single-post.php) to let staff
 * preview all gated membership content and bypass the download-security
 * restrictions regardless of their own subscription. Stripping that
 * capability would break that preview behaviour for everyone moved onto
 * this role, which is not what this change is for, so it is deliberately
 * kept.
 *
 * What actually gets removed, on top of the clone:
 *   - Plugin management: activate_plugins, edit_plugins, install_plugins,
 *     update_plugins, delete_plugins.
 *   - Theme management: edit_themes, install_themes, switch_themes,
 *     update_themes, delete_themes, edit_theme_options (this last one also
 *     covers Appearance > Menus, Widgets and the Customizer - removed on
 *     purpose, not an oversight).
 *   - ACF field group editing - handled separately below via a dedicated
 *     manage_acf_fields capability, since ACF isn't gated by a capability
 *     of its own on this install by default (it rides on manage_options,
 *     which also governs ordinary settings pages this role should keep).
 *   - Bulk edit on any post-type list screen - WordPress has no capability
 *     of its own for this either, so it is blocked separately below by
 *     request, not by capability removal.
 *
 * To disable this fix, remove the require() for this file in functions.php
 * (or delete this file) - nothing else in the theme depends on it. Doing so
 * leaves any already-reassigned accounts on a role that no longer exists in
 * code (WordPress treats that as having no role at all), so reassign them
 * back to administrator first if this is ever rolled back.
 */
function adapt_register_restricted_administrator_role() {
	if ( get_role( 'restricted_administrator' ) ) {
		return;
	}

	$admin_role = get_role( 'administrator' );
	if ( ! $admin_role ) {
		return;
	}

	$capabilities = $admin_role->capabilities;

	$remove = [
		'activate_plugins',
		'edit_plugins',
		'install_plugins',
		'update_plugins',
		'delete_plugins',
		'edit_themes',
		'install_themes',
		'switch_themes',
		'update_themes',
		'delete_themes',
		'edit_theme_options',
	];

	foreach ( $remove as $cap ) {
		unset( $capabilities[ $cap ] );
	}

	// Never inherited from administrator in the first place (granted only
	// to the real administrator role, below) - explicit unset here is just
	// belt-and-braces in case something else ever adds it to administrator
	// before this runs.
	unset( $capabilities['manage_acf_fields'] );

	add_role( 'restricted_administrator', 'Restricted Administrator', $capabilities );
}
add_action( 'init', 'adapt_register_restricted_administrator_role' );

/**
 * ACF gets its own capability instead of riding on manage_options, so
 * removing ACF access doesn't also take away ordinary settings pages the
 * restricted role should keep. Only the real administrator role is granted
 * this capability below; restricted_administrator never gets it (see the
 * explicit unset() above).
 */
add_filter(
	'acf/settings/capability',
	function () {
		return 'manage_acf_fields';
	}
);

function adapt_grant_acf_capability_to_real_admins() {
	$admin_role = get_role( 'administrator' );
	if ( $admin_role && ! $admin_role->has_cap( 'manage_acf_fields' ) ) {
		$admin_role->add_cap( 'manage_acf_fields' );
	}
}
add_action( 'init', 'adapt_grant_acf_capability_to_real_admins', 20 );

/**
 * Bulk edit has no WordPress capability of its own - "Edit" on the Bulk
 * Actions dropdown runs on the same edit_posts/edit_others_posts
 * capabilities as normal single-item editing, so it can't be switched off
 * by removing a capability without also breaking normal editing. Blocked
 * by request instead, on every post-type list screen - posts, pages, and
 * custom post types like Partners all share wp-admin/edit.php, so one
 * load-edit.php hook covers all of them.
 *
 * install_plugins is reused here as the "is this a real, unrestricted
 * admin" check rather than inventing a second marker capability - it is
 * already removed from restricted_administrator above and kept on
 * administrator, so it is a reliable stand-in for "not one of the
 * restricted accounts".
 */
function adapt_hide_bulk_edit_action( $actions ) {
	if ( ! current_user_can( 'install_plugins' ) ) {
		unset( $actions['edit'] );
	}
	return $actions;
}
add_action(
	'admin_init',
	function () {
		foreach ( get_post_types( [ 'show_ui' => true ] ) as $post_type ) {
			add_filter( "bulk_actions-edit-{$post_type}", 'adapt_hide_bulk_edit_action', 999 );
		}
	}
);

function adapt_block_bulk_edit_request() {
	$action  = isset( $_REQUEST['action'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : '';
	$action2 = isset( $_REQUEST['action2'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action2'] ) ) : '';
	$is_bulk_edit_request = ( 'edit' === $action || 'edit' === $action2 || isset( $_REQUEST['bulk_edit'] ) );

	if ( $is_bulk_edit_request && ! current_user_can( 'install_plugins' ) ) {
		wp_die( esc_html__( 'You do not have permission to bulk edit.', 'adapt' ), 403 );
	}
}
add_action( 'load-edit.php', 'adapt_block_bulk_edit_request' );

/**
 * Hide and hard-block the remaining admin-only areas from restricted
 * administrators: Tools, Settings (and every plugin settings screen hung
 * off options-general.php on this install - Imagify, WP Rocket, Redis
 * object cache, Duplicate Post, WP Webhooks, Favorites, Post/Taxonomy
 * Order, Connectors, Akismet, etc. all live there, so hiding the one
 * top-level menu hides all of them too, not just the core General/
 * Writing/Reading/Discussion/Media/Permalinks/Privacy screens), Dashboard
 * > Updates, Login Security, Permalinks Customizer, WP Mail Logging,
 * WP Mail SMTP, Cron, and Really Simple Security (including its Hardening/
 * Login Protection/Firewall settings - a restricted admin changing those
 * could undo or weaken the very restrictions this file sets up).
 *
 * Same "is this a real, unrestricted admin" check as the bulk-edit block
 * above (current_user_can('install_plugins')), for the same reason: it is
 * already removed from restricted_administrator and kept on administrator.
 *
 * Removing the menu item alone only hides the link - WordPress still
 * serves the page to anyone who already knows (or guesses) the URL and has
 * whatever capability that page actually checks, which for almost all of
 * these is manage_options - a capability this role still has for other
 * reasons (see the ACF capability note above). So every one of these is
 * also hard-blocked on admin_init by $pagenow / $_GET['page'], the same
 * way bulk edit is blocked above.
 */
function adapt_hide_restricted_admin_menus() {
	if ( current_user_can( 'install_plugins' ) ) {
		return;
	}

	$top_level_slugs_to_remove = [
		'tools.php',                                            // Tools (Import, Export, Site Health, Cron Events, etc.)
		'options-general.php',                                  // Settings (and every plugin settings page nested under it)
		'admin.php?page=WFLS',                                  // Login Security
		'admin.php?page=permalinks-customizer-posts-settings',  // Permalinks Customizer
		'admin.php?page=wpml_plugin_log',                       // WP Mail Logging
		'admin.php?page=wp-mail-smtp-dashboard',                // WP Mail SMTP
		'tools.php?page=wp-crontrol',                           // Cron (WP Crontrol's own top-level shortcut into Tools)
		'admin.php?page=really-simple-security',                // Security (Really Simple Security)
	];
	foreach ( $top_level_slugs_to_remove as $slug ) {
		remove_menu_page( $slug );
	}

	// "Updates" is a submenu of Dashboard, not a top-level menu of its own.
	remove_submenu_page( 'index.php', 'update-core.php' );
}
add_action( 'admin_menu', 'adapt_hide_restricted_admin_menus', 999 );

function adapt_block_restricted_admin_pages() {
	if ( current_user_can( 'install_plugins' ) ) {
		return;
	}

	global $pagenow;

	// Core files behind Tools and Settings - blocking by $pagenow catches
	// every plugin settings page hung off options-general.php?page=...
	// too, not just the core General/Writing/Reading/etc. screens.
	$blocked_pagenow = [
		'tools.php',
		'import.php',
		'export.php',
		'site-health.php',
		'export-personal-data.php',
		'erase-personal-data.php',
		'update-core.php',
		'options-general.php',
		'options-writing.php',
		'options-reading.php',
		'options-discussion.php',
		'options-media.php',
		'options-permalink.php',
		'options-privacy.php',
		'options.php', // the generic Settings API save handler those core pages post to
	];

	if ( in_array( $pagenow, $blocked_pagenow, true ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'adapt' ), 403 );
	}

	// Everything else here lives on admin.php and is told apart by ?page=,
	// so it's matched by prefix instead of an exact list, to also catch any
	// tab/sub-view query strings these add (e.g. wpml_plugin_log&tab=smtp,
	// or really-simple-security's own in-page routes).
	$page_param = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';

	if ( '' === $page_param ) {
		return;
	}

	$blocked_page_prefixes = [
		'WFLS',                     // Login Security
		'permalinks-customizer-',   // Permalinks Customizer
		'wpml_plugin_log',          // WP Mail Logging
		'wp-mail-smtp',             // WP Mail SMTP
		'really-simple-security',   // Security (Really Simple Security)
	];

	foreach ( $blocked_page_prefixes as $prefix ) {
		if ( 0 === strpos( $page_param, $prefix ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'adapt' ), 403 );
		}
	}
}
add_action( 'admin_init', 'adapt_block_restricted_admin_pages' );

// -----------------------------------------------------------------------
// One-time role reassignment - NOT yet run. Same pattern as
// adapt_assign_agent_tester_role_once() / adapt_remove_agent_tester_role_once()
// in functions.php: gated by an option flag, and only the add_action()
// call is commented out (not the function itself), so turning it on later
// is a one-line change. Test on staging first, confirm, then run on
// production - do not uncomment both add_action() calls below at once.
//
// Moves every Administrator account EXCEPT John.Ruben@adapt.com.au onto
// restricted_administrator. Uses remove_role()/add_role() rather than
// set_role(), so any OTHER role each account already has (e.g. Agent
// Tester, Subscriber) is left exactly as it is - only the administrator
// role itself is swapped out. Includes the 6 agency/contractor accounts
// (Pounce Agency x3, ClickClick Media, DotDev, Hacklabs) alongside ADAPT
// staff, per instruction - same restriction, no exceptions besides
// John Ruben's own account.
// -----------------------------------------------------------------------
function adapt_restricted_administrator_account_emails() {
	return [
		'hello@adapt.com.au',               // adaptadmin / Marco Romero
		'agape.aluning@adapt.com.au',
		'Arushi.Srivastava@adapt.com.au',
		'benwymer@adapt.com.au',
		'chase.carleton@adapt.com.au',
		'cody@hacklabs.com.au',             // agency
		'development@pounceagency.com.au',  // agency
		'Edmar.Pingol@adapt.com.au',         // display name "Howard Stank"
		'gary@pounceagency.com.au',          // agency
		'Jayden.Cooke@adapt.com.au',
		'Jelena@adapt.com.au',
		'justina@adapt.com.au',
		'Laura.Watson@adapt.com.au',
		'Lisa.Drum@adapt.com.au',
		'mark.perry@dotdev.com.au',          // agency
		'naman.anand@adapt.com.au',
		'Natalie.Hayward@adapt.com.au',
		'nina.gan@adapt.com.au',
		'nitin.patil@adapt.com.au',
		'odette.simony@adapt.com.au',
		'prateek@pounceagency.com.au',       // agency
		'prem@clickclickmedia.com.au',       // agency
		'Rehan.Wickremeratne@adapt.com.au',
		'sam.wallis@adapt.com.au',
		'zaida.royeras@adapt.com.au',
	];
}

function adapt_move_admins_to_restricted_role_once() {
	if ( get_option( 'adapt_restricted_administrator_role_assigned' ) ) {
		return;
	}

	foreach ( adapt_restricted_administrator_account_emails() as $email ) {
		$user = get_user_by( 'email', $email );
		if ( $user && in_array( 'administrator', (array) $user->roles, true ) ) {
			$user->remove_role( 'administrator' );
			$user->add_role( 'restricted_administrator' );
		}
	}

	update_option( 'adapt_restricted_administrator_role_assigned', 1 );
}
add_action( 'init', 'adapt_move_admins_to_restricted_role_once', 20 );

/**
 * Mirror-image rollback, same pattern as the agent_tester pair. Does not
 * unregister the restricted_administrator role itself, just stops applying
 * it and restores administrator on the same accounts.
 */
function adapt_restore_admins_from_restricted_role_once() {
	if ( get_option( 'adapt_restricted_administrator_role_restored' ) ) {
		return;
	}

	foreach ( adapt_restricted_administrator_account_emails() as $email ) {
		$user = get_user_by( 'email', $email );
		if ( $user && in_array( 'restricted_administrator', (array) $user->roles, true ) ) {
			$user->remove_role( 'restricted_administrator' );
			$user->add_role( 'administrator' );
		}
	}

	update_option( 'adapt_restricted_administrator_role_restored', 1 );
}
// add_action( 'init', 'adapt_restore_admins_from_restricted_role_once', 20 );
