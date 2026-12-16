<?php
/**
 * Know Your Customer kit files: keep them behind the same membership check
 * the kit page uses.
 *
 * Each kyc post links its module files (PPTX and PDF) from the ACF field
 * kit_content > resources > resource > link. single-kyc.php only prints
 * those links when current_user_can('mepr_auth'), but the files themselves
 * sat in the public uploads folder, so anyone with an address could download
 * them without logging in (found 16 Dec 2026, staging and production).
 *
 * This does for the kit files what adapt_relocate_gated_downloads() does for
 * report downloads:
 * - adapt_protect_kyc_kit_files() moves each linked file into
 *   uploads/protected-reports/ (denied direct web access) and repoints the
 *   stored link. It runs whenever a kyc post is saved, and from the
 *   Tools > KYC Kit Files page for the existing kits.
 * - adapt_kyc_kit_file_handler() serves a protected kit file only to a
 *   logged-in user who passes the same check the kit page uses.
 * - adapt_kyc_kit_file_url() is what single-kyc.php now prints instead of the
 *   raw stored address.
 */

/**
 * File types that count as kit files. Images and anything else are left
 * where they are.
 */
function adapt_kyc_kit_file_extensions() {
	return [ 'pdf', 'ppt', 'pptx', 'doc', 'docx', 'xls', 'xlsx', 'zip' ];
}

/**
 * The stored kit resource links for one kyc post, read straight from
 * postmeta so it works even if the repeater's field keys have drifted.
 *
 * @return array meta_key => value
 */
function adapt_kyc_kit_link_meta( $post_id ) {
	global $wpdb;
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s",
			$post_id,
			$wpdb->esc_like( 'kit_content_' ) . '%' . $wpdb->esc_like( '_resources_' ) . '%' . $wpdb->esc_like( '_resource_' ) . '%' . $wpdb->esc_like( '_link' )
		)
	);
	$out = [];
	foreach ( $rows as $row ) {
		if ( preg_match( '/^kit_content_\d+_resources_\d+_resource_\d+_link$/', $row->meta_key ) ) {
			$out[ $row->meta_key ] = (string) $row->meta_value;
		}
	}
	return $out;
}

/**
 * Whether a stored link is a kit file in the public uploads folder.
 */
function adapt_kyc_kit_is_public_file( $url ) {
	if ( ! is_string( $url ) || '' === $url || false === strpos( $url, '/wp-content/uploads/' ) ) {
		return false;
	}
	if ( false !== strpos( $url, '/protected-reports/' ) ) {
		return false;
	}
	$ext = strtolower( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
	return in_array( $ext, adapt_kyc_kit_file_extensions(), true );
}

/**
 * Move a kyc post's public kit files into protected-reports and repoint the
 * stored links. With $dry_run it only reports what it would do.
 *
 * @return array List of [ meta_key, from, to, result ].
 */
function adapt_protect_kyc_kit_files( $post_id, $dry_run = false ) {
	$report = [];
	if ( 'kyc' !== get_post_type( $post_id ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
		return $report;
	}

	$upload_dir    = wp_get_upload_dir();
	$protected_dir = $upload_dir['basedir'] . '/protected-reports';
	$protected_url = $upload_dir['baseurl'] . '/protected-reports';
	if ( ! $dry_run && ! file_exists( $protected_dir ) ) {
		wp_mkdir_p( $protected_dir );
	}

	foreach ( adapt_kyc_kit_link_meta( $post_id ) as $meta_key => $url ) {
		if ( ! adapt_kyc_kit_is_public_file( $url ) ) {
			continue;
		}
		$src = adapt_resolve_upload_path_from_url( $url, $upload_dir );
		if ( ! $src ) {
			continue;
		}
		$basename = basename( $src );

		if ( file_exists( $src ) ) {
			$dest = $protected_dir . '/' . $basename;
			if ( file_exists( $dest ) && realpath( $dest ) !== realpath( $src ) ) {
				$dest = $protected_dir . '/' . $post_id . '_' . $basename;
			}
			$new_url = $protected_url . '/' . basename( $dest );
			if ( $dry_run ) {
				$report[] = [ $meta_key, $url, $new_url, 'will move' ];
				continue;
			}
			if ( @rename( $src, $dest ) ) {
				update_post_meta( $post_id, $meta_key, $new_url );
				$report[] = [ $meta_key, $url, $new_url, 'moved' ];
			} else {
				error_log( "adapt_protect_kyc_kit_files: failed to move {$src} to {$dest} for post {$post_id}" );
				$report[] = [ $meta_key, $url, '', 'move failed' ];
			}
		} elseif ( file_exists( $protected_dir . '/' . $basename ) ) {
			// Already moved through another link to the same file. Just repoint.
			$new_url = $protected_url . '/' . $basename;
			if ( ! $dry_run ) {
				update_post_meta( $post_id, $meta_key, $new_url );
			}
			$report[] = [ $meta_key, $url, $new_url, $dry_run ? 'will repoint' : 'repointed' ];
		} else {
			$report[] = [ $meta_key, $url, '', 'file missing' ];
		}
	}

	return $report;
}

add_action( 'acf/save_post', function ( $post_id ) {
	if ( is_numeric( $post_id ) && 'kyc' === get_post_type( $post_id ) ) {
		adapt_protect_kyc_kit_files( (int) $post_id );
	}
}, 20 );

/**
 * The address single-kyc.php prints for a kit resource link. Protected files
 * go through the gate; anything else (an external page, a public file of
 * another type) is printed as stored.
 */
function adapt_kyc_kit_file_url( $post_id, $url ) {
	if ( is_string( $url ) && false !== strpos( $url, '/protected-reports/' ) ) {
		return add_query_arg(
			[
				'adapt_kit_file' => (int) $post_id,
				'f'              => rawurlencode( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ),
			],
			home_url( '/' )
		);
	}
	return $url;
}

/**
 * Same access rule as single-kyc.php: administrators, or anyone the kit page
 * itself would show the resources to (current_user_can('mepr_auth') with
 * that kit as the current post).
 */
function adapt_kyc_user_can_access_kit( $post_id ) {
	if ( ! is_user_logged_in() ) {
		return false;
	}
	if ( current_user_can( 'administrator' ) ) {
		return true;
	}
	global $post;
	$previous = $post;
	$post     = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	setup_postdata( $post );
	$allowed = current_user_can( 'mepr_auth' );
	$post    = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	if ( $previous ) {
		setup_postdata( $previous );
	} else {
		wp_reset_postdata();
	}
	return (bool) $allowed;
}

add_action( 'init', 'adapt_kyc_kit_file_handler' );
function adapt_kyc_kit_file_handler() {
	if ( ! isset( $_GET['adapt_kit_file'] ) ) {
		return;
	}
	$post_id = absint( $_GET['adapt_kit_file'] );
	$name    = isset( $_GET['f'] ) ? basename( rawurldecode( wp_unslash( (string) $_GET['f'] ) ) ) : '';

	if ( ! $post_id || 'kyc' !== get_post_type( $post_id ) || 'publish' !== get_post_status( $post_id ) || '' === $name ) {
		status_header( 404 );
		exit;
	}

	if ( ! is_user_logged_in() || ! adapt_kyc_user_can_access_kit( $post_id ) ) {
		// Send them to the kit page, which shows the login or purchase prompt.
		wp_safe_redirect( get_permalink( $post_id ) );
		exit;
	}

	// Only serve a file this kit actually links to.
	$upload_dir = wp_get_upload_dir();
	$file_path  = false;
	foreach ( adapt_kyc_kit_link_meta( $post_id ) as $url ) {
		if ( false === strpos( $url, '/protected-reports/' ) ) {
			continue;
		}
		if ( basename( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) !== $name ) {
			continue;
		}
		$candidate = adapt_resolve_upload_path_from_url( $url, $upload_dir );
		if ( $candidate && file_exists( $candidate ) ) {
			$file_path = $candidate;
			break;
		}
	}

	if ( ! $file_path ) {
		status_header( 404 );
		exit;
	}

	$type = wp_check_filetype( $file_path );
	header( 'Content-Type: ' . ( $type['type'] ? $type['type'] : 'application/octet-stream' ) );
	header( 'Content-Disposition: attachment; filename="' . basename( $file_path ) . '"' );
	header( 'Content-Length: ' . filesize( $file_path ) );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Cache-Control: private, no-store' );
	readfile( $file_path );
	exit;
}

/**
 * Tools > KYC Kit Files: lists every kit file link and whether it is
 * protected, with a button to protect the existing kits.
 */
add_action( 'admin_menu', function () {
	add_management_page( 'KYC Kit Files', 'KYC Kit Files', 'manage_options', 'adapt-kyc-kit-files', 'adapt_kyc_kit_files_page' );
} );

function adapt_kyc_kit_files_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$ids = get_posts( [ 'post_type' => 'kyc', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ] );

	echo '<div class="wrap"><h1>Know Your Customer kit files</h1>';
	if ( isset( $_POST['adapt_kyc_protect'] ) && check_admin_referer( 'adapt_kyc_protect' ) && ! empty( $_POST['adapt_kyc_confirm'] ) ) {
		$done = 0;
		foreach ( $ids as $id ) {
			foreach ( adapt_protect_kyc_kit_files( $id ) as $r ) {
				if ( in_array( $r[3], [ 'moved', 'repointed' ], true ) ) {
					$done++;
				}
			}
		}
		echo '<div class="notice notice-success"><p>Protected ' . (int) $done . ' kit file link(s).</p></div>';
	}

	if ( ! $ids ) {
		echo '<p>No Know Your Customer kits found. Check that the kyc post type is registered.</p></div>';
		return;
	}

	$pending = 0;
	echo '<table class="widefat striped"><thead><tr><th>Kit</th><th>Field</th><th>Stored link</th><th>Status</th></tr></thead><tbody>';
	foreach ( $ids as $id ) {
		$plan = [];
		foreach ( adapt_protect_kyc_kit_files( $id, true ) as $r ) {
			$plan[ $r[0] ] = $r[3];
		}
		foreach ( adapt_kyc_kit_link_meta( $id ) as $key => $url ) {
			if ( '' === $url ) {
				continue;
			}
			if ( isset( $plan[ $key ] ) ) {
				$status = 'Public: ' . $plan[ $key ];
				if ( 'file missing' !== $plan[ $key ] ) {
					$pending++;
				}
			} elseif ( false !== strpos( $url, '/protected-reports/' ) ) {
				$status = 'Protected';
			} else {
				$status = 'Not a kit file (left as is)';
			}
			echo '<tr><td>' . esc_html( get_the_title( $id ) ) . ' (' . (int) $id . ', ' . esc_html( get_post_status( $id ) ) . ')</td><td><code>' . esc_html( $key ) . '</code></td><td>' . esc_html( $url ) . '</td><td>' . esc_html( $status ) . '</td></tr>';
		}
	}
	echo '</tbody></table>';

	echo '<p>' . (int) $pending . ' kit file link(s) still point at the public uploads folder.</p>';
	if ( $pending ) {
		echo '<form method="post">';
		wp_nonce_field( 'adapt_kyc_protect' );
		echo '<p><label><input type="checkbox" name="adapt_kyc_confirm" value="1" required> I understand this moves these files into protected-reports on THIS site and updates the kit links.</label></p>';
		submit_button( 'Protect ' . (int) $pending . ' kit file link(s)', 'primary', 'adapt_kyc_protect' );
		echo '</form>';
	}
	echo '</div>';
}
