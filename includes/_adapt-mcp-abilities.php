<?php
/**
 * ADAPT read-only abilities for AI assistants (WordPress Abilities API + MCP Adapter).
 *
 * Registers a small set of READ-ONLY abilities under the adapt/ namespace so an
 * MCP client (for example a Claude connector through the WordPress MCP Adapter
 * plugin) can look things up on the portal without exporting data by hand:
 * search content, read a post with its tags and fields, read ACF Options, list
 * a taxonomy, read a member's MemberPress transactions and corporate accounts,
 * and follow a URL's redirects.
 *
 * Safety:
 * - Abilities 1 to 6 are read-only. Ability 7 (adapt/update-option-link) can
 *   change ACF Options menu and footer links; it is registered on staging only
 *   (filter adapt_mcp_write_enabled), needs manage_options, previews by
 *   default and keeps a backup of every change.
 * - Each ability needs the adapt_mcp_read capability. It is given to the
 *   "ADAPT MCP Reader" role (created below) and to administrators. Use a
 *   dedicated user with the MCP Reader role and an application password for
 *   the connector, never a personal admin login.
 * - Other plugins on this site register abilities that can WRITE (WP Rocket
 *   settings, Imagify, WPForms, ACF field groups, WP Crontrol). The filter at
 *   the bottom hides every ability outside adapt/ (except core site info)
 *   from MCP, so the connector only ever sees this read-only set.
 * - Abilities 1 to 6 are registered on staging and production. To switch them
 *   off on a site, define ADAPT_MCP_DISABLED as true in wp-config.php or return
 *   false from the adapt_mcp_abilities_enabled filter. Ability 7 stays staging
 *   only, so production is read-only.
 * - Nothing is reachable unless the MCP Adapter plugin is active and the user
 *   signs in; logged-out requests get 401.
 *
 * Requires WordPress 6.9+ (Abilities API). The MCP endpoint itself comes from
 * the MCP Adapter plugin (github.com/WordPress/mcp-adapter).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function adapt_mcp_abilities_enabled() {
	// Read-only abilities run on staging and production. Kill switch: define
	// ADAPT_MCP_DISABLED as true in wp-config.php (or use the filter).
	$enabled = ! ( defined( 'ADAPT_MCP_DISABLED' ) && ADAPT_MCP_DISABLED );
	return (bool) apply_filters( 'adapt_mcp_abilities_enabled', $enabled );
}

/**
 * Role and capability. add_role() only writes once; the cap is also given to
 * administrators so the abilities can be tested from an admin session.
 */
add_action( 'init', function () {
	if ( ! adapt_mcp_abilities_enabled() ) {
		return;
	}
	if ( ! get_role( 'adapt_mcp_reader' ) ) {
		add_role( 'adapt_mcp_reader', 'ADAPT MCP Reader (read-only)', [ 'read' => true, 'adapt_mcp_read' => true ] );
	}
	$admin = get_role( 'administrator' );
	if ( $admin && ! $admin->has_cap( 'adapt_mcp_read' ) ) {
		$admin->add_cap( 'adapt_mcp_read' );
	}
} );

function adapt_mcp_can_read() {
	return current_user_can( 'adapt_mcp_read' ) || current_user_can( 'manage_options' );
}

/**
 * Trim long strings and big nested values so a response stays readable.
 */
function adapt_mcp_trim( $value, $max = 2000, $depth = 0 ) {
	if ( is_string( $value ) ) {
		return strlen( $value ) > $max ? substr( $value, 0, $max ) . ' …[truncated ' . strlen( $value ) . ' chars]' : $value;
	}
	if ( is_object( $value ) ) {
		$value = get_object_vars( $value );
	}
	if ( is_array( $value ) ) {
		if ( $depth > 6 ) {
			return '[nested too deep]';
		}
		$out = [];
		foreach ( $value as $k => $v ) {
			$out[ $k ] = adapt_mcp_trim( $v, $max, $depth + 1 );
		}
		return $out;
	}
	return $value;
}

add_action( 'wp_abilities_api_categories_init', function () {
	if ( ! adapt_mcp_abilities_enabled() || ! function_exists( 'wp_register_ability_category' ) ) {
		return;
	}
	wp_register_ability_category( 'adapt-portal', [
		'label'       => 'ADAPT portal (read-only)',
		'description' => 'Read-only lookups on the ADAPT research portal: content, tags, fields, options, memberships and redirects.',
	] );
} );

add_action( 'wp_abilities_api_init', function () {
	if ( ! adapt_mcp_abilities_enabled() || ! function_exists( 'wp_register_ability' ) ) {
		return;
	}

	$meta = [
		'annotations'  => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
		'show_in_rest' => true,
		'mcp'          => [ 'public' => true ],
	];
	$any = [ 'type' => 'object', 'additionalProperties' => true ];

	// 1. Search content and custom fields.
	wp_register_ability( 'adapt/search-content', [
		'label'               => 'Search portal content',
		'description'         => 'Find items whose title, body or custom fields (ACF) contain some text, for example an old link. Returns the item, its address and which fields matched. Published items only unless status is given.',
		'category'            => 'adapt-portal',
		'input_schema'        => [
			'type'       => 'object',
			'properties' => [
				'text'       => [ 'type' => 'string', 'description' => 'Text to look for (case-insensitive). At least 3 characters.' ],
				'post_types' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Limit to these post types. Default: all public types.' ],
				'status'     => [ 'type' => 'string', 'description' => 'Post status. Default publish. Use any for all.' ],
				'limit'      => [ 'type' => 'integer', 'description' => 'Max items, 1 to 100. Default 50.' ],
			],
			'required'   => [ 'text' ],
		],
		'output_schema'       => $any,
		'permission_callback' => 'adapt_mcp_can_read',
		'execute_callback'    => function ( $input ) {
			global $wpdb;
			$text = trim( (string) ( $input['text'] ?? '' ) );
			if ( strlen( $text ) < 3 ) {
				return new WP_Error( 'adapt_mcp_short', 'Give at least 3 characters to search for.' );
			}
			$limit  = max( 1, min( 100, (int) ( $input['limit'] ?? 50 ) ) );
			$types  = ! empty( $input['post_types'] ) ? array_map( 'sanitize_key', (array) $input['post_types'] ) : array_values( get_post_types( [ 'public' => true ] ) );
			$status = sanitize_key( $input['status'] ?? 'publish' );
			$like   = '%' . $wpdb->esc_like( $text ) . '%';
			$tin    = implode( ',', array_map( function ( $t ) use ( $wpdb ) {
				return $wpdb->prepare( '%s', $t );
			}, $types ) );
			$swhere = 'any' === $status ? "p.post_status NOT IN ('auto-draft','inherit','trash')" : $wpdb->prepare( 'p.post_status = %s', $status );
			$hits   = [];
			$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type IN ($tin) AND $swhere AND ( p.post_title LIKE %s OR p.post_content LIKE %s ) LIMIT %d", $like, $like, $limit ) );
			foreach ( $rows as $r ) {
				$hits[ (int) $r->ID ][] = 'post_content/title';
			}
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT pm.post_id, pm.meta_key FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type IN ($tin) AND $swhere AND pm.meta_key NOT LIKE %s AND pm.meta_value LIKE %s LIMIT %d", $wpdb->esc_like( '_' ) . '%', $like, $limit * 5 ) );
			foreach ( $rows as $r ) {
				$hits[ (int) $r->post_id ][] = $r->meta_key;
			}
			$items = [];
			foreach ( array_slice( $hits, 0, $limit, true ) as $id => $fields ) {
				$items[] = [
					'id'     => $id,
					'type'   => get_post_type( $id ),
					'status' => get_post_status( $id ),
					'title'  => get_the_title( $id ),
					'link'   => get_permalink( $id ),
					'fields' => array_values( array_unique( $fields ) ),
				];
			}
			return [ 'count' => count( $items ), 'truncated' => count( $hits ) > $limit, 'items' => $items ];
		},
		'meta'                => $meta,
	] );

	// 2. One post with its terms and fields.
	wp_register_ability( 'adapt/get-post', [
		'label'               => 'Get a post with tags and fields',
		'description'         => 'Read one item by ID or address: title, status, dates, author, address (and its Permalinks Customizer value), every taxonomy term, and its custom fields (raw values, long ones shortened).',
		'category'            => 'adapt-portal',
		'input_schema'        => [
			'type'       => 'object',
			'properties' => [
				'id'          => [ 'type' => 'integer', 'description' => 'Post ID.' ],
				'url'         => [ 'type' => 'string', 'description' => 'Full or relative address, used when id is not given.' ],
				'include_meta' => [ 'type' => 'boolean', 'description' => 'Include custom fields. Default true.' ],
			],
		],
		'output_schema'       => $any,
		'permission_callback' => 'adapt_mcp_can_read',
		'execute_callback'    => function ( $input ) {
			global $wpdb;
			$id = (int) ( $input['id'] ?? 0 );
			if ( ! $id && ! empty( $input['url'] ) ) {
				$path = trim( (string) wp_parse_url( $input['url'], PHP_URL_PATH ), '/' );
				$id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT pm.post_id FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = 'permalink_customizer' AND TRIM(BOTH '/' FROM pm.meta_value) = %s AND p.post_status = 'publish' LIMIT 1", $path ) );
				if ( ! $id ) {
					$id = (int) url_to_postid( home_url( '/' . $path ) );
				}
			}
			$post = $id ? get_post( $id ) : null;
			if ( ! $post ) {
				return new WP_Error( 'adapt_mcp_not_found', 'No item found for that ID or address.' );
			}
			$terms = [];
			foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
				$t = wp_get_object_terms( $post->ID, $tax, [ 'fields' => 'slugs' ] );
				if ( ! is_wp_error( $t ) && $t ) {
					$terms[ $tax ] = $t;
				}
			}
			$out = [
				'id'                   => $post->ID,
				'type'                 => $post->post_type,
				'status'               => $post->post_status,
				'title'                => get_the_title( $post ),
				'slug'                 => $post->post_name,
				'link'                 => get_permalink( $post ),
				'permalink_customizer' => get_post_meta( $post->ID, 'permalink_customizer', true ),
				'date'                 => $post->post_date,
				'modified'             => $post->post_modified,
				'author'               => get_the_author_meta( 'display_name', $post->post_author ),
				'last_edited_by'       => ( $e = get_post_meta( $post->ID, '_edit_last', true ) ) ? get_the_author_meta( 'display_name', $e ) : '',
				'terms'                => $terms,
				'excerpt'              => adapt_mcp_trim( $post->post_excerpt, 500 ),
				'content'              => adapt_mcp_trim( $post->post_content, 3000 ),
			];
			if ( $input['include_meta'] ?? true ) {
				$meta = [];
				foreach ( get_post_meta( $post->ID ) as $k => $vals ) {
					if ( '_' === $k[0] ) {
						continue;
					}
					$meta[ $k ] = adapt_mcp_trim( maybe_unserialize( $vals[0] ), 1500 );
				}
				ksort( $meta );
				$out['meta'] = $meta;
			}
			return $out;
		},
		'meta'                => $meta,
	] );

	// 3. ACF Options.
	wp_register_ability( 'adapt/get-acf-options', [
		'label'               => 'Read ACF Options (Global Elements)',
		'description'         => 'Read the site-wide ACF Options: header and mega menus, footer, popups, membership IDs and so on. Give a field name to read just that field (for example events_menu or column_three), or leave it out to list the field names.',
		'category'            => 'adapt-portal',
		'input_schema'        => [
			'type'       => 'object',
			'properties' => [
				'field' => [ 'type' => 'string', 'description' => 'ACF field name. Leave out to list all top-level field names.' ],
			],
		],
		'output_schema'       => $any,
		'permission_callback' => 'adapt_mcp_can_read',
		'execute_callback'    => function ( $input ) {
			if ( ! function_exists( 'get_fields' ) ) {
				return new WP_Error( 'adapt_mcp_no_acf', 'ACF is not active.' );
			}
			$field = sanitize_key( $input['field'] ?? '' );
			if ( '' === $field ) {
				$all = get_fields( 'option', false ) ?: [];
				return [ 'fields' => array_keys( $all ) ];
			}
			return [ 'field' => $field, 'value' => adapt_mcp_trim( get_field( $field, 'option', false ), 1500 ) ];
		},
		'meta'                => $meta,
	] );

	// 4. Taxonomy terms.
	wp_register_ability( 'adapt/list-terms', [
		'label'               => 'List a taxonomy',
		'description'         => 'List every term in a taxonomy (topic, url-topic, filter-types, subscription, article-type, persona-mapping, sector-analysis, trending-themes, insights-event, article-duration) with its slug, name, count and description.',
		'category'            => 'adapt-portal',
		'input_schema'        => [
			'type'       => 'object',
			'properties' => [ 'taxonomy' => [ 'type' => 'string' ] ],
			'required'   => [ 'taxonomy' ],
		],
		'output_schema'       => $any,
		'permission_callback' => 'adapt_mcp_can_read',
		'execute_callback'    => function ( $input ) {
			$tax = sanitize_key( $input['taxonomy'] ?? '' );
			if ( ! taxonomy_exists( $tax ) ) {
				return new WP_Error( 'adapt_mcp_no_tax', 'No taxonomy called ' . $tax . '.' );
			}
			$terms = get_terms( [ 'taxonomy' => $tax, 'hide_empty' => false ] );
			return [
				'taxonomy' => $tax,
				'terms'    => array_map( function ( $t ) {
					return [ 'id' => $t->term_id, 'slug' => $t->slug, 'name' => html_entity_decode( $t->name ), 'count' => $t->count, 'parent' => $t->parent, 'description' => adapt_mcp_trim( $t->description, 300 ) ];
				}, is_wp_error( $terms ) ? [] : $terms ),
			];
		},
		'meta'                => $meta,
	] );

	// 5. MemberPress transactions and corporate accounts for a user.
	wp_register_ability( 'adapt/get-member', [
		'label'               => 'Get a member\'s memberships',
		'description'         => 'For one user (ID, email or login): their MemberPress transactions (membership, status, created and expiry dates, gateway) and any corporate accounts they own (membership, status, sub-account usage, invite code).',
		'category'            => 'adapt-portal',
		'input_schema'        => [
			'type'       => 'object',
			'properties' => [ 'user' => [ 'type' => 'string', 'description' => 'User ID, email or login.' ] ],
			'required'   => [ 'user' ],
		],
		'output_schema'       => $any,
		'permission_callback' => 'adapt_mcp_can_read',
		'execute_callback'    => function ( $input ) {
			global $wpdb;
			$u    = trim( (string) ( $input['user'] ?? '' ) );
			$user = ctype_digit( $u ) ? get_user_by( 'id', (int) $u ) : ( get_user_by( 'email', $u ) ?: get_user_by( 'login', $u ) );
			if ( ! $user ) {
				return new WP_Error( 'adapt_mcp_no_user', 'No user found.' );
			}
			$out = [ 'id' => $user->ID, 'login' => $user->user_login, 'name' => $user->display_name, 'roles' => $user->roles, 'transactions' => [], 'corporate_accounts' => [] ];
			$t   = $wpdb->prefix . 'mepr_transactions';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t ) {
				foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE user_id = %d ORDER BY id DESC LIMIT 50", $user->ID ), ARRAY_A ) as $row ) {
					$out['transactions'][] = [
						'id'           => (int) $row['id'],
						'membership'   => get_the_title( (int) $row['product_id'] ) . ' (' . (int) $row['product_id'] . ')',
						'status'       => $row['status'],
						'type'         => $row['txn_type'] ?? '',
						'gateway'      => $row['gateway'],
						'total'        => $row['total'],
						'trans_num'    => $row['trans_num'],
						'subscription' => $row['subscription_id'],
						'created_at'   => $row['created_at'],
						'expires_at'   => $row['expires_at'],
						'corporate_account_id' => $row['corporate_account_id'] ?? null,
					];
				}
			}
			$c = $wpdb->prefix . 'mepr_corporate_accounts';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $c ) ) === $c ) {
				foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $c WHERE user_id = %d ORDER BY id DESC", $user->ID ), ARRAY_A ) as $row ) {
					$out['corporate_accounts'][] = $row;
				}
			}
			return $out;
		},
		'meta'                => $meta,
	] );

	// 6. Follow redirects for an address on this site.
	wp_register_ability( 'adapt/check-url', [
		'label'               => 'Check an address on this site',
		'description'         => 'Request an address on this site and report each redirect hop and the final status, so broken or redirected links can be checked. By default it asks as a logged-out visitor; set as_member to ask as the signed-in connector user, so members-only pages are not mistaken for 404s. Only addresses on this site are allowed.',
		'category'            => 'adapt-portal',
		'input_schema'        => [
			'type'       => 'object',
			'properties' => [
				'url'       => [ 'type' => 'string', 'description' => 'Relative path like /topic/ai-innovation/ or a full address on this site.' ],
				'as_member' => [ 'type' => 'boolean', 'description' => 'Ask as the signed-in connector user instead of a logged-out visitor. Default false.' ],
			],
			'required'   => [ 'url' ],
		],
		'output_schema'       => $any,
		'permission_callback' => 'adapt_mcp_can_read',
		'execute_callback'    => function ( $input ) {
			$url  = (string) ( $input['url'] ?? '' );
			$home = wp_parse_url( home_url(), PHP_URL_HOST );
			if ( '/' === substr( $url, 0, 1 ) ) {
				$url = home_url( $url );
			}
			if ( wp_parse_url( $url, PHP_URL_HOST ) !== $home ) {
				return new WP_Error( 'adapt_mcp_offsite', 'Only addresses on ' . $home . ' can be checked.' );
			}
			$hops    = [];
			$headers = [];
			$session = null;
			if ( ! empty( $input['as_member'] ) && get_current_user_id() ) {
				// A short-lived login session for the connector user, removed again below.
				$uid     = get_current_user_id();
				$expires = time() + 300;
				$manager = WP_Session_Tokens::get_instance( $uid );
				$session = $manager->create( $expires );
				$headers['Cookie'] = LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $uid, $expires, 'logged_in', $session ) );
			}
			for ( $i = 0; $i < 6; $i++ ) {
				$r = wp_remote_head( $url, [ 'redirection' => 0, 'timeout' => 15, 'sslverify' => false, 'headers' => $headers ] );
				if ( is_wp_error( $r ) ) {
					$hops[] = [ 'url' => $url, 'error' => $r->get_error_message() ];
					break;
				}
				$code   = wp_remote_retrieve_response_code( $r );
				$loc    = wp_remote_retrieve_header( $r, 'location' );
				$hops[] = [ 'url' => $url, 'status' => $code, 'location' => $loc, 'redirect_by' => wp_remote_retrieve_header( $r, 'x-redirect-by' ) ];
				if ( $code < 300 || $code >= 400 || ! $loc ) {
					break;
				}
				$url = 0 === strpos( $loc, '/' ) ? home_url( $loc ) : $loc;
				if ( wp_parse_url( $url, PHP_URL_HOST ) !== $home ) {
					$hops[] = [ 'url' => $url, 'note' => 'Leaves this site, not followed.' ];
					break;
				}
			}
			if ( $session ) {
				WP_Session_Tokens::get_instance( get_current_user_id() )->destroy( $session );
			}
			return [ 'as' => $session ? 'signed-in connector user' : 'logged-out visitor', 'hops' => $hops ];
		},
		'meta'                => $meta,
	] );

	// 7. STAGING ONLY: change or remove a link in an ACF Options menu or footer.
	if ( adapt_mcp_write_enabled() ) {
		wp_register_ability( 'adapt/update-option-link', [
			'label'               => 'Change a menu or footer link (staging only)',
			'description'         => 'Change or remove one link row in an ACF Options repeater such as the footer columns (column_one, column_two, column_two_it, column_three) or the menus (events_menu, events_menu_it, menu_links_top, menu_links_bottom). Find the row by its current link or label. Without apply it only previews the change. With apply it saves, keeping the previous value in the adapt_mcp_option_backups option. Staging only.',
			'category'            => 'adapt-portal',
			'input_schema'        => [
				'type'       => 'object',
				'properties' => [
					'field'     => [ 'type' => 'string', 'description' => 'Top-level ACF Options field name, for example column_three.' ],
					'find'      => [ 'type' => 'string', 'description' => 'The row\'s current link (for example /filter-types/customer-interviews) or its exact label.' ],
					'action'    => [ 'type' => 'string', 'enum' => [ 'replace', 'remove_row' ], 'description' => 'replace (default) or remove_row.' ],
					'new_link'  => [ 'type' => 'string', 'description' => 'New link, for replace.' ],
					'new_label' => [ 'type' => 'string', 'description' => 'New label, for replace. Optional.' ],
					'apply'     => [ 'type' => 'boolean', 'description' => 'Save the change. Default false (preview only).' ],
				],
				'required'   => [ 'field', 'find' ],
			],
			'output_schema'       => $any,
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'execute_callback'    => 'adapt_mcp_update_option_link',
			'meta'                => [
				'annotations'  => [ 'readonly' => false, 'destructive' => true, 'idempotent' => true ],
				'show_in_rest' => true,
				'mcp'          => [ 'public' => true ],
			],
		] );
	}
} );

function adapt_mcp_write_enabled() {
	$enabled = function_exists( 'adapt_is_staging' ) ? adapt_is_staging() : false;
	return (bool) apply_filters( 'adapt_mcp_write_enabled', $enabled );
}

/**
 * Names of the sub fields in a raw ACF row (field key => field name).
 */
function adapt_mcp_row_names( $row ) {
	$names = [];
	foreach ( array_keys( $row ) as $key ) {
		$f              = function_exists( 'acf_get_field' ) ? acf_get_field( $key ) : null;
		$names[ $key ] = $f ? $f['name'] : $key;
	}
	return $names;
}

function adapt_mcp_update_option_link( $input ) {
	if ( ! adapt_mcp_write_enabled() ) {
		return new WP_Error( 'adapt_mcp_write_off', 'Changes through the connector are only allowed on staging.' );
	}
	$field  = sanitize_key( $input['field'] ?? '' );
	$find   = trim( (string) ( $input['find'] ?? '' ) );
	$action = ( $input['action'] ?? 'replace' ) === 'remove_row' ? 'remove_row' : 'replace';
	$link   = isset( $input['new_link'] ) ? trim( (string) $input['new_link'] ) : null;
	$label  = isset( $input['new_label'] ) ? trim( (string) $input['new_label'] ) : null;
	$apply  = ! empty( $input['apply'] );
	if ( '' === $field || '' === $find ) {
		return new WP_Error( 'adapt_mcp_args', 'field and find are required.' );
	}
	if ( 'replace' === $action && null === $link && null === $label ) {
		return new WP_Error( 'adapt_mcp_args', 'Give new_link and/or new_label for replace.' );
	}
	$before = get_field( $field, 'option', false );
	if ( ! is_array( $before ) ) {
		return new WP_Error( 'adapt_mcp_no_field', 'No ACF Options repeater called ' . $field . '.' );
	}
	$norm    = function ( $v ) {
		return untrailingslashit( strtolower( html_entity_decode( trim( (string) $v ) ) ) );
	};
	$target  = $norm( $find );
	$changes = [];
	$walk    = function ( $value ) use ( &$walk, $norm, $target, $action, $link, $label, &$changes ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( $is_list ) {
			$out = [];
			foreach ( $value as $row ) {
				if ( is_array( $row ) && ! ( array_keys( $row ) === range( 0, count( $row ) - 1 ) ) ) {
					$names   = adapt_mcp_row_names( $row );
					$matched = false;
					foreach ( $row as $k => $v ) {
						if ( is_string( $v ) && $norm( $v ) === $target ) {
							$matched = true;
						}
					}
					if ( $matched ) {
						$old = [];
						foreach ( $row as $k => $v ) {
							if ( is_string( $v ) ) {
								$old[ $names[ $k ] ] = $v;
							}
						}
						if ( 'remove_row' === $action ) {
							$changes[] = [ 'removed_row' => $old ];
							continue;
						}
						$new = $row;
						foreach ( $row as $k => $v ) {
							if ( ! is_string( $v ) ) {
								continue;
							}
							$n       = $names[ $k ];
							$is_link = preg_match( '#^(/|https?://|\#)#', trim( $v ) );
							if ( null !== $link && ( $is_link || ( '' === trim( $v ) && in_array( $n, [ 'link', 'url', 'other_link' ], true ) ) ) && ( $norm( $v ) === $target || in_array( $n, [ 'link', 'url', 'other_link' ], true ) ) ) {
								$new[ $k ] = $link;
							}
							if ( null !== $label && ! $is_link && in_array( $n, [ 'text', 'title', 'label', 'link_text', 'name' ], true ) ) {
								$new[ $k ] = $label;
							}
						}
						$after = [];
						foreach ( $new as $k => $v ) {
							if ( is_string( $v ) ) {
								$after[ $names[ $k ] ] = $v;
							}
						}
						$changes[] = [ 'before' => $old, 'after' => $after ];
						$out[]     = $walk( $new );
						continue;
					}
				}
				$out[] = $walk( $row );
			}
			return $out;
		}
		foreach ( $value as $k => $v ) {
			$value[ $k ] = $walk( $v );
		}
		return $value;
	};
	$after = $walk( $before );
	if ( ! $changes ) {
		return [ 'field' => $field, 'applied' => false, 'changes' => [], 'note' => 'No row matched ' . $find . '.' ];
	}
	if ( $apply ) {
		$backups   = get_option( 'adapt_mcp_option_backups', [] );
		$backups   = is_array( $backups ) ? array_slice( $backups, -49 ) : [];
		$backups[] = [ 'time' => current_time( 'mysql' ), 'user' => get_current_user_id(), 'field' => $field, 'value' => $before, 'changes' => $changes ];
		update_option( 'adapt_mcp_option_backups', $backups, false );
		update_field( $field, $after, 'option' );
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
	}
	return [ 'field' => $field, 'applied' => $apply, 'changes' => $changes, 'note' => $apply ? 'Saved. The previous value is in the adapt_mcp_option_backups option.' : 'Preview only. Run again with apply true to save.' ];
}

/**
 * Hide every other plugin's abilities from MCP, so the connector sees only the
 * read-only adapt/ set (and core site info). Several plugins here register
 * abilities that change settings or content.
 */
add_filter( 'wp_register_ability_args', function ( $args, $name ) {
	if ( ! adapt_mcp_abilities_enabled() ) {
		return $args;
	}
	if ( 0 === strpos( $name, 'adapt/' ) || 'core/get-site-info' === $name ) {
		return $args;
	}
	$args['meta']           = isset( $args['meta'] ) && is_array( $args['meta'] ) ? $args['meta'] : [];
	$args['meta']['mcp'] = [ 'public' => false ];
	return $args;
}, 99, 2 );
