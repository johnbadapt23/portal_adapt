<?php
/**
 * Report Files (temporary tool).
 *
 * Swaps each report's file for the correctly named copy from the R&A Platform
 * Reports folder (SharePoint), matched by content only:
 * - PDF: the whole file must be identical.
 * - PPTX: the slides must be identical (SharePoint adds its own document
 *   properties to Office files, so the whole file never matches).
 *
 * The new files are uploaded by hand, outside the web root, to
 *   <app folder>/rap-incoming/advantage/ and <app folder>/rap-incoming/transformation-services/
 * and copied into uploads/protected-reports/advantage/ or
 * uploads/protected-reports/transformation-services/, so they stay behind the
 * download gate and each audience keeps its own copy under the same name. When
 * the same report is in both folders, the copy is chosen by the article's
 * membership (Transformation Services articles get that copy, others Advantage).
 *
 * Covers both ways an article holds its file:
 * - address fields (download_link, share, dataset_share): the address is updated;
 * - media library attachments (preview_module, slide_preview_module): a media
 *   item is created for the new file and the field points at it.
 * Every change keeps the previous value in _adapt_reportfile_backup, and old
 * files and media items are left in place, so it can be reversed.
 *
 * Remove this tool and rap-incoming once the swap is finished on both sites.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ADAPT_RF_AUDIENCES = [ 'advantage', 'transformation-services' ];

add_action( 'admin_menu', function () {
	add_management_page( 'Report Files (temp)', 'Report Files (temp)', 'manage_options', 'adapt-report-files', 'adapt_report_files_page' );
} );

function adapt_rf_incoming_dir() {
	return trailingslashit( dirname( untrailingslashit( ABSPATH ) ) ) . 'rap-incoming';
}

/**
 * Content fingerprint: md5 of the whole file for PDF, md5 of the slide XML
 * (ppt/slides/slideN.xml, sorted by name) for PPTX. Cached by path, size and
 * modified time.
 */
function adapt_rf_fingerprint( $path, &$cache ) {
	if ( ! is_file( $path ) ) {
		return '';
	}
	$size = filesize( $path );
	$time = filemtime( $path );
	if ( isset( $cache[ $path ] ) && $cache[ $path ][0] === $size && $cache[ $path ][1] === $time ) {
		return $cache[ $path ][2];
	}
	$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
	$fp  = '';
	if ( 'pdf' === $ext ) {
		$fp = (string) md5_file( $path );
	} elseif ( 'pptx' === $ext && class_exists( 'ZipArchive' ) ) {
		$zip = new ZipArchive();
		if ( true === $zip->open( $path ) ) {
			$names = [];
			for ( $i = 0; $i < $zip->numFiles; $i++ ) {
				$name = $zip->getNameIndex( $i );
				if ( 0 === strpos( $name, 'ppt/slides/slide' ) && '.xml' === substr( $name, -4 ) ) {
					$names[] = $name;
				}
			}
			sort( $names, SORT_STRING );
			$ctx = hash_init( 'md5' );
			foreach ( $names as $name ) {
				hash_update( $ctx, (string) $zip->getFromName( $name ) );
			}
			$zip->close();
			$fp = $names ? 'slides:' . hash_final( $ctx ) : '';
		}
	}
	$cache[ $path ] = [ $size, $time, $fp ];
	return $fp;
}

/**
 * Fingerprint => [ audience => file name ] for the uploaded files.
 */
function adapt_rf_incoming_index( &$cache ) {
	$index = [];
	foreach ( ADAPT_RF_AUDIENCES as $aud ) {
		$dir = adapt_rf_incoming_dir() . '/' . $aud;
		if ( ! is_dir( $dir ) ) {
			continue;
		}
		foreach ( (array) scandir( $dir ) as $name ) {
			if ( ! preg_match( '/\.(pdf|pptx)$/i', $name ) ) {
				continue;
			}
			$fp = adapt_rf_fingerprint( $dir . '/' . $name, $cache );
			if ( $fp && ! isset( $index[ $fp ][ $aud ] ) ) {
				$index[ $fp ][ $aud ] = $name;
			}
		}
	}
	return $index;
}

/**
 * Every report file field on this site, with what would happen to it.
 */
function adapt_rf_plan() {
	global $wpdb;
	@set_time_limit( 300 );
	$cache   = get_option( 'adapt_rf_fp_cache', [] );
	$cache   = is_array( $cache ) ? $cache : [];
	$index   = adapt_rf_incoming_index( $cache );
	$uploads = wp_upload_dir();
	$base    = $uploads['basedir'];
	$status  = "'publish','draft','private','pending','future'";

	$url_rows = $wpdb->get_results(
		"SELECT pm.meta_id, pm.post_id, pm.meta_key, pm.meta_value FROM {$wpdb->postmeta} pm
		 JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		 WHERE p.post_type NOT IN ('revision','attachment') AND p.post_status IN ($status)
		 AND ( pm.meta_key LIKE '%\\_download\\_url' ) AND pm.meta_key NOT LIKE 'kit\\_content%'
		 AND pm.meta_value LIKE '%/protected-reports/%'"
	);
	$att_rows = $wpdb->get_results(
		"SELECT pm.meta_id, pm.post_id, pm.meta_key, pm.meta_value, af.meta_value AS file FROM {$wpdb->postmeta} pm
		 JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		 JOIN {$wpdb->postmeta} af ON af.post_id = pm.meta_value AND af.meta_key = '_wp_attached_file'
		 WHERE p.post_type NOT IN ('revision','attachment') AND p.post_status IN ($status)
		 AND pm.meta_key NOT LIKE '\\_%' AND af.meta_value LIKE '%protected-reports/%'"
	);

	$plan = [];
	$rows = [];
	foreach ( $url_rows as $r ) {
		$path   = adapt_resolve_upload_path_from_url( $r->meta_value, $uploads );
		$rows[] = [ $r, 'address', $path ? $path : '' ];
	}
	foreach ( $att_rows as $r ) {
		$rows[] = [ $r, 'attachment', $base . '/' . ltrim( $r->file, '/' ) ];
	}
	foreach ( $rows as list( $r, $kind, $path ) ) {
		$rel  = ltrim( str_replace( $base, '', (string) $path ), '/' );
		$item = [
			'meta_id' => (int) $r->meta_id,
			'post_id' => (int) $r->post_id,
			'key'     => $r->meta_key,
			'kind'    => $kind,
			'value'   => $r->meta_value,
			'current' => $rel,
			'status'  => '',
			'new'     => '',
		];
		if ( preg_match( '#^protected-reports/(' . implode( '|', ADAPT_RF_AUDIENCES ) . ')/#', $rel ) ) {
			$item['status'] = 'done';
		} elseif ( ! $path || ! is_file( $path ) ) {
			$item['status'] = 'current file missing';
		} else {
			$fp = adapt_rf_fingerprint( $path, $cache );
			if ( ! $fp || empty( $index[ $fp ] ) ) {
				$item['status'] = 'no match';
			} else {
				$copies = $index[ $fp ];
				$pref   = has_term( 'ra-portal-transformation-services', 'subscription', $item['post_id'] ) ? 'transformation-services' : 'advantage';
				$aud    = isset( $copies[ $pref ] ) ? $pref : key( $copies );
				$item['status'] = 'ready';
				$item['new']    = 'protected-reports/' . $aud . '/' . $copies[ $aud ];
			}
		}
		$plan[] = $item;
	}
	update_option( 'adapt_rf_fp_cache', $cache, false );
	return $plan;
}

/**
 * Media item for a file under uploads, reusing one that already points at it.
 */
function adapt_rf_attachment_for( $rel, $post_id ) {
	global $wpdb;
	$existing = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $rel ) );
	if ( $existing ) {
		return (int) $existing;
	}
	$uploads = wp_upload_dir();
	$file    = $uploads['basedir'] . '/' . $rel;
	$type    = wp_check_filetype( $file );
	$id      = wp_insert_attachment(
		[
			'post_title'     => pathinfo( $file, PATHINFO_FILENAME ),
			'post_mime_type' => $type['type'] ? $type['type'] : 'application/octet-stream',
			'post_status'    => 'inherit',
			'post_content'   => '',
			'guid'           => $uploads['baseurl'] . '/' . $rel,
		],
		$file,
		$post_id
	);
	return is_wp_error( $id ) ? 0 : (int) $id;
}

function adapt_report_files_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	@set_time_limit( 300 );
	echo '<div class="wrap"><h1>Report files (temporary)</h1>';
	echo '<p>New files are read from <code>' . esc_html( adapt_rf_incoming_dir() ) . '</code> (subfolders advantage and transformation-services). Matching is by content only: identical PDF, or identical slides for PowerPoint.</p>';

	if ( isset( $_POST['adapt_rf_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['adapt_rf_nonce'] ) ), 'adapt_rf' ) && ! empty( $_POST['adapt_rf_confirm'] ) ) {
		$uploads = wp_upload_dir();
		$start   = time();
		$done    = 0;
		$failed  = [];
		$posts   = [];
		$left    = 0;
		foreach ( adapt_rf_plan() as $item ) {
			if ( 'ready' !== $item['status'] ) {
				continue;
			}
			if ( time() - $start > 200 ) {
				$left++;
				continue;
			}
			$name = basename( $item['new'] );
			$aud  = basename( dirname( $item['new'] ) );
			$src  = adapt_rf_incoming_dir() . '/' . $aud . '/' . $name;
			$dest = $uploads['basedir'] . '/' . $item['new'];
			if ( ! file_exists( $dest ) ) {
				wp_mkdir_p( dirname( $dest ) );
				if ( ! @copy( $src, $dest ) ) {
					$failed[] = $item['post_id'] . ' ' . $item['key'] . ': copy failed';
					continue;
				}
			}
			if ( 'address' === $item['kind'] ) {
				$pos   = strpos( $item['value'], '/protected-reports/' );
				$after = substr( $item['value'], 0, $pos ) . '/protected-reports/' . $aud . '/' . rawurlencode( $name );
			} else {
				$after = (string) adapt_rf_attachment_for( $item['new'], $item['post_id'] );
				if ( '0' === $after ) {
					$failed[] = $item['post_id'] . ' ' . $item['key'] . ': media item not created';
					continue;
				}
			}
			add_post_meta( $item['post_id'], '_adapt_reportfile_backup', [ 'key' => $item['key'], 'kind' => $item['kind'], 'before' => $item['value'], 'after' => $after, 'time' => current_time( 'mysql' ) ] );
			update_post_meta( $item['post_id'], $item['key'], wp_slash( $after ) );
			$posts[ $item['post_id'] ] = true;
			$done++;
		}
		foreach ( array_keys( $posts ) as $pid ) {
			clean_post_cache( $pid );
			if ( function_exists( 'rocket_clean_post' ) ) {
				rocket_clean_post( $pid );
			}
		}
		echo '<div class="notice notice-success"><p><strong>Done.</strong> Updated ' . (int) $done . ' field(s) in ' . count( $posts ) . ' item(s). Previous values are kept in _adapt_reportfile_backup.' . ( $left ? ' ' . (int) $left . ' still to do: run it again.' : '' ) . '</p></div>';
		if ( $failed ) {
			echo '<div class="notice notice-error"><p>' . esc_html( implode( ' | ', $failed ) ) . '</p></div>';
		}
	}

	$plan   = adapt_rf_plan();
	$counts = array_count_values( wp_list_pluck( $plan, 'status' ) );
	echo '<p>' . count( $plan ) . ' report file field(s) on this site. ';
	foreach ( $counts as $k => $v ) {
		echo esc_html( ucfirst( $k ) ) . ': ' . (int) $v . '. ';
	}
	echo '</p>';
	if ( ! empty( $counts['ready'] ) ) {
		echo '<form method="post">';
		wp_nonce_field( 'adapt_rf', 'adapt_rf_nonce' );
		echo '<p><label><input type="checkbox" name="adapt_rf_confirm" value="1"> I understand this changes ' . (int) $counts['ready'] . ' report file field(s) on THIS site. Previous values are kept so it can be reversed.</label></p>';
		submit_button( 'Update fields' );
		echo '</form>';
	}
	usort( $plan, function ( $a, $b ) {
		return strcmp( $a['status'], $b['status'] ) ?: $a['post_id'] - $b['post_id'];
	} );
	echo '<table class="widefat striped"><thead><tr><th>Status</th><th>ID</th><th>Title</th><th>Post status</th><th>Field</th><th>Type</th><th>Current file</th><th>New file</th></tr></thead><tbody>';
	foreach ( $plan as $item ) {
		echo '<tr><td>' . esc_html( $item['status'] ) . '</td><td>' . (int) $item['post_id'] . '</td><td>' . esc_html( get_the_title( $item['post_id'] ) ) . '</td><td>' . esc_html( get_post_status( $item['post_id'] ) ) . '</td><td>' . esc_html( $item['key'] ) . '</td><td>' . esc_html( $item['kind'] ) . '</td><td>' . esc_html( $item['current'] ) . '</td><td>' . esc_html( $item['new'] ) . '</td></tr>';
	}
	echo '</tbody></table></div>';
}
