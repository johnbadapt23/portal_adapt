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
 * content type first, then membership (Transformation Services or Advantage).
 *
 * When the same report is in both folders under different names (for example the
 * Data & Insights and Market Narratives versions), each article gets the copy for
 * its own content type; "better copy" rows switch already swapped fields to it.
 *
 * Covers both ways an article holds its file:
 * - address fields (download_link, share, dataset_share): the address is updated;
 * - media library attachments (preview_module, slide_preview_module): a media
 *   item is created for the new file and the field points at it.
 * Every change keeps the previous value in _adapt_reportfile_backup, and old
 * files and media items are left in place, so it can be reversed. Afterwards the
 * tool can write a script (outside the web root, run with sudo) that moves the old
 * files no article uses any more to /home/devjohn/rap-old/<audience>/<type>/.
 *
 * Undo: the "Undo the swap" button puts every changed field back to its original
 * value. If the old files were moved out with the move script, run the matching
 * rap-restore-old-files.sh first (the page says so).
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
 * Whole-presentation fingerprint for PPTX: every part of the file (slides, charts
 * and their data, images, layouts, notes) except the document property parts that
 * SharePoint adds or rewrites (docProps/, customXml/, [Content_Types].xml and the
 * relationship entries pointing at them) and Office's [trash]/ leftovers, which
 * are never shown. Used as a second check, so a PowerPoint
 * is only swapped when the whole presentation is identical, not just the slides.
 */
function adapt_rf_full_fingerprint( $path, &$cache ) {
	$key = 'full2:' . $path; // bump the prefix whenever the rule below changes, so cached values are recalculated
	if ( ! is_file( $path ) ) {
		return '';
	}
	$size = filesize( $path );
	$time = filemtime( $path );
	if ( isset( $cache[ $key ] ) && $cache[ $key ][0] === $size && $cache[ $key ][1] === $time ) {
		return $cache[ $key ][2];
	}
	$fp  = '';
	$zip = new ZipArchive();
	if ( class_exists( 'ZipArchive' ) && true === $zip->open( $path ) ) {
		$names = [];
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( '/' === substr( $name, -1 ) || 0 === strpos( $name, 'docProps/' ) || 0 === strpos( $name, 'customXml/' ) || 0 === strpos( $name, '[trash]/' ) || '[Content_Types].xml' === $name ) {
				continue;
			}
			$names[] = $name;
		}
		sort( $names, SORT_STRING );
		$ctx = hash_init( 'md5' );
		foreach ( $names as $name ) {
			$data = (string) $zip->getFromName( $name );
			if ( '.rels' === substr( $name, -5 ) ) {
				$data = preg_replace( '#<Relationship\b[^>]*Target="[^"]*(customXml|docProps)[^"]*"[^>]*/>#i', '', $data );
			}
			hash_update( $ctx, $name . "\0" . $data . "\0" );
		}
		$zip->close();
		$fp = $names ? 'full:' . hash_final( $ctx ) : '';
	}
	$cache[ $key ] = [ $size, $time, $fp ];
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
		$swapped = (bool) preg_match( '#^protected-reports/(' . implode( '|', ADAPT_RF_AUDIENCES ) . ')/#', $rel );
		if ( ! $path || ! is_file( $path ) ) {
			$item['status'] = 'current file missing';
		} else {
			$fp = adapt_rf_fingerprint( $path, $cache );
			if ( ! $fp || empty( $index[ $fp ] ) ) {
				$item['status'] = $swapped ? 'done' : 'no match';
			} else {
				$target = 'protected-reports/' . adapt_rf_pick_copy( $index[ $fp ], $item['post_id'] );
				$item['status'] = $rel === $target ? 'done' : ( $swapped ? 'better copy' : 'ready' );
				$item['new']    = $rel === $target ? '' : $target;
				// PowerPoint: the whole presentation must be identical, not just the slides.
				if ( '' !== $item['new'] && 'pptx' === strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) {
					$src = adapt_rf_incoming_dir() . '/' . substr( $target, strlen( 'protected-reports/' ) );
					if ( adapt_rf_full_fingerprint( $path, $cache ) !== adapt_rf_full_fingerprint( $src, $cache ) ) {
						$item['status'] = 'check (slides match, other content differs)';
					}
				}
			}
		}
		$plan[] = $item;
	}
	update_option( 'adapt_rf_fp_cache', $cache, false );
	return $plan;
}

/**
 * Which copy of a report an article gets, as "<audience>/<file name>":
 * 1. the copy whose content type (second part of the file name) matches the
 *    article's content type, so Data & Insights and Market Narratives twins of
 *    the same report each keep their own file name; if the article is tagged with
 *    both, the content type in its address decides;
 * 2. then the copy for the article's membership (Transformation Services or Advantage);
 * 3. otherwise the first copy.
 */
function adapt_rf_pick_copy( $copies, $post_id ) {
	$type_map = [ 'buyer-persona-profiles' => 'cxo-buyer-persona-profiles', 'state-of-the-nation' => 'state-nation' ];
	$types    = wp_get_post_terms( $post_id, 'filter-types', [ 'fields' => 'slugs' ] );
	$types    = is_wp_error( $types ) ? [] : $types;
	$by_type  = [];
	foreach ( $copies as $aud => $name ) {
		$parts = explode( '_', $name );
		$t     = $parts[1] ?? '';
		$t     = $type_map[ $t ] ?? $t;
		if ( in_array( $t, $types, true ) ) {
			$by_type[ $aud ] = $name;
		}
	}
	if ( count( $by_type ) > 1 ) {
		// Tagged with more than one content type: use the one in the article's address
		// (for example /security-risk/data-insights/...).
		$path    = '/' . trim( (string) wp_parse_url( get_permalink( $post_id ), PHP_URL_PATH ), '/' ) . '/';
		$in_path = [];
		foreach ( $by_type as $aud => $name ) {
			$parts = explode( '_', $name );
			$t     = $type_map[ $parts[1] ?? '' ] ?? ( $parts[1] ?? '' );
			if ( false !== strpos( $path, '/' . $t . '/' ) ) {
				$in_path[ $aud ] = $name;
			}
		}
		if ( $in_path ) {
			$by_type = $in_path;
		}
	}
	$pool = $by_type ? $by_type : $copies;
	$pref = has_term( 'ra-portal-transformation-services', 'subscription', $post_id ) ? 'transformation-services' : 'advantage';
	$aud  = isset( $pool[ $pref ] ) ? $pref : key( $pool );
	return $aud . '/' . $pool[ $aud ];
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

/**
 * Old files that the swap replaced and that nothing on this site uses any more,
 * with the folder they belong in (same layout as the R&A Platform Reports folder).
 */
function adapt_rf_unused_old_files() {
	global $wpdb;
	$uploads = wp_upload_dir();
	$base    = $uploads['basedir'];
	$aud_dir = [ 'advantage' => 'Advantage Research Reports', 'transformation-services' => 'Transformation Services Research Reports' ];
	$types   = [ 'case-studies' => 'Case Studies', 'community-intelligence-reports' => 'Community Intelligence Reports', 'buyer-persona-profiles' => 'CxO Buyer Persona Profiles', 'data-insights' => 'Data & Insights', 'edge-presentations' => 'Edge Presentations', 'market-narratives' => 'Market Narratives', 'market-trend-reports' => 'Market Trend Reports', 'sector-outlooks' => 'Sector Outlooks', 'state-of-the-nation' => 'State of the Nation', 'voice-of-customer' => 'Voice of Customer', 'community-interviews' => 'Community Interviews' ];
	$old     = [];
	foreach ( $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_adapt_reportfile_backup'" ) as $raw ) {
		$b = maybe_unserialize( $raw );
		if ( ! is_array( $b ) || empty( $b['before'] ) ) {
			continue;
		}
		if ( 'attachment' === ( $b['kind'] ?? '' ) ) {
			$path = get_attached_file( (int) $b['before'] );
			$new  = get_attached_file( (int) $b['after'] );
		} else {
			$path = adapt_resolve_upload_path_from_url( $b['before'], $uploads );
			$new  = adapt_resolve_upload_path_from_url( $b['after'], $uploads );
		}
		if ( ! $path || ! is_file( $path ) || false === strpos( $path, '/protected-reports/' ) || preg_match( '#/protected-reports/(advantage|transformation-services)/#', $path ) ) {
			continue;
		}
		if ( ! isset( $old[ $path ] ) ) {
			$old[ $path ] = (string) $new;
		}
	}
	// Everything that can still point at an old file, fetched once.
	$addr_values = $wpdb->get_col(
		"SELECT pm.meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		 WHERE p.post_type <> 'revision' AND pm.meta_key NOT LIKE '\\_%' AND pm.meta_value LIKE '%/protected-reports/%'"
	);
	$used_names = [];
	foreach ( $addr_values as $v ) {
		if ( preg_match_all( '#/protected-reports/([^"\'\s<>?\#]+)#', $v, $m ) ) {
			foreach ( $m[1] as $n ) {
				$used_names[ rawurldecode( $n ) ] = true;
			}
		}
	}
	$used_att_files = array_flip( (array) $wpdb->get_col(
		"SELECT af.meta_value FROM {$wpdb->postmeta} pm
		 JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		 JOIN {$wpdb->postmeta} af ON af.post_id = pm.meta_value AND af.meta_key = '_wp_attached_file'
		 WHERE p.post_type NOT IN ('revision','attachment') AND pm.meta_key NOT LIKE '\\_%' AND af.meta_value LIKE '%protected-reports/%'"
	) );
	$list = [];
	foreach ( $old as $path => $new ) {
		$rel  = ltrim( str_replace( $base, '', $path ), '/' );
		$name = ltrim( substr( $rel, strlen( 'protected-reports' ) ), '/' );
		if ( isset( $used_names[ $name ] ) || isset( $used_att_files[ $rel ] ) ) {
			continue;
		}
		$parts  = explode( '_', basename( (string) $new ) );
		$aud    = basename( dirname( (string) $new ) );
		$folder = ( $aud_dir[ $aud ] ?? 'Other' ) . '/' . ( $types[ $parts[1] ?? '' ] ?? 'Other' );
		$list[] = [ 'path' => $path, 'folder' => $folder ];
	}
	return $list;
}

/**
 * Write a script (outside the web root) that moves the unused old files to
 * /home/devjohn/rap-old/<audience>/<type>/. It has to be run with sudo.
 */
function adapt_rf_write_move_script( $list ) {
	$dest = '/home/devjohn/rap-old';
	$out  = [ '#!/bin/bash', '# Moves old report files that no article uses any more out of the site.', '# Generated ' . current_time( 'mysql' ) . ' from ' . home_url() . '. Run with: sudo bash <this file>', 'moved=0; missing=0' ];
	foreach ( $list as $f ) {
		$dir   = $dest . '/' . $f['folder'];
		$out[] = 'mkdir -p ' . escapeshellarg( $dir ) . ' && if [ -f ' . escapeshellarg( $f['path'] ) . ' ]; then mv -n ' . escapeshellarg( $f['path'] ) . ' ' . escapeshellarg( $dir . '/' ) . ' && moved=$((moved+1)); else missing=$((missing+1)); fi';
	}
	$out[] = 'chown -R devjohn:devjohn ' . escapeshellarg( $dest );
	$out[] = 'echo "Moved $moved file(s); $missing already gone. Destination: ' . $dest . '"';
	$app   = trailingslashit( dirname( untrailingslashit( ABSPATH ) ) );
	$file  = $app . 'rap-move-old-files.sh';
	return false !== file_put_contents( $file, implode( "\n", $out ) . "\n" ) ? $file : '';
}

/**
 * Write a script (outside the web root, run with sudo) that moves the given old
 * files back from /home/devjohn/rap-old to their original place on the site. Each
 * file is found by name, so it works however the files were moved out.
 */
function adapt_rf_write_restore_script( $paths ) {
	$src = '/home/devjohn/rap-old';
	$out = [ '#!/bin/bash', '# Moves old report files back from ' . $src . ' to where they were on the site.', '# Generated ' . current_time( 'mysql' ) . ' from ' . home_url() . '. Run with: sudo bash <this file>', 'back=0; missing=0' ];
	foreach ( array_unique( $paths ) as $path ) {
		$out[] = 'f=$(find ' . escapeshellarg( $src ) . ' -type f -name ' . escapeshellarg( basename( $path ) ) . ' | head -n 1); if [ -n "$f" ] && [ ! -e ' . escapeshellarg( $path ) . ' ]; then mkdir -p ' . escapeshellarg( dirname( $path ) ) . ' && mv -n "$f" ' . escapeshellarg( $path ) . ' && chown serverpilot:serverpilot ' . escapeshellarg( $path ) . ' && back=$((back+1)); else missing=$((missing+1)); fi';
	}
	$out[] = 'echo "Moved back $back file(s); $missing not found or already in place."';
	$file  = trailingslashit( dirname( untrailingslashit( ABSPATH ) ) ) . 'rap-restore-old-files.sh';
	return false !== file_put_contents( $file, implode( "\n", $out ) . "\n" ) ? $file : '';
}

/**
 * Original value of every field the tool changed (the oldest backup per item and
 * field), with whether the original file is on the site.
 */
function adapt_rf_undo_plan() {
	global $wpdb;
	$uploads = wp_upload_dir();
	$rows    = $wpdb->get_results( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_adapt_reportfile_backup' ORDER BY meta_id ASC" );
	$plan    = [];
	foreach ( $rows as $r ) {
		$b = maybe_unserialize( $r->meta_value );
		if ( ! is_array( $b ) || empty( $b['key'] ) ) {
			continue;
		}
		$k = $r->post_id . '|' . $b['key'];
		if ( ! isset( $plan[ $k ] ) ) {
			$path        = 'attachment' === ( $b['kind'] ?? '' ) ? get_attached_file( (int) $b['before'] ) : adapt_resolve_upload_path_from_url( $b['before'], $uploads );
			$plan[ $k ] = [ 'post_id' => (int) $r->post_id, 'key' => $b['key'], 'before' => $b['before'], 'path' => (string) $path, 'file_ok' => $path && is_file( $path ), 'meta_ids' => [] ];
		}
		$plan[ $k ]['meta_ids'][] = (int) $r->meta_id;
	}
	return $plan;
}

/**
 * Put every changed field back to its original value and clear the backups.
 */
function adapt_rf_undo() {
	global $wpdb;
	$posts = [];
	$n     = 0;
	foreach ( adapt_rf_undo_plan() as $u ) {
		update_post_meta( $u['post_id'], $u['key'], wp_slash( $u['before'] ) );
		foreach ( $u['meta_ids'] as $mid ) {
			$wpdb->delete( $wpdb->postmeta, [ 'meta_id' => $mid ] );
		}
		$posts[ $u['post_id'] ] = true;
		$n++;
	}
	foreach ( array_keys( $posts ) as $pid ) {
		clean_post_cache( $pid );
		wp_cache_delete( $pid, 'post_meta' );
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $pid );
		}
	}
	return [ $n, count( $posts ) ];
}

function adapt_report_files_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	@set_time_limit( 300 );
	echo '<div class="wrap"><h1>Report files (temporary)</h1>';
	echo '<p>New files are read from <code>' . esc_html( adapt_rf_incoming_dir() ) . '</code> (subfolders advantage and transformation-services). Matching is by content only: identical PDF, or identical slides for PowerPoint.</p>';

	if ( isset( $_POST['adapt_rf_undo_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['adapt_rf_undo_nonce'] ) ), 'adapt_rf_undo' ) && ! empty( $_POST['adapt_rf_undo_confirm'] ) ) {
		list( $n, $items ) = adapt_rf_undo();
		echo '<div class="notice notice-success"><p><strong>Undone.</strong> ' . (int) $n . ' field(s) in ' . (int) $items . ' item(s) are back on their original files.</p></div>';
	}

	if ( isset( $_POST['adapt_rf_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['adapt_rf_nonce'] ) ), 'adapt_rf' ) && ! empty( $_POST['adapt_rf_confirm'] ) ) {
		$uploads = wp_upload_dir();
		$start   = time();
		$done    = 0;
		$failed  = [];
		$posts   = [];
		$left    = 0;
		foreach ( adapt_rf_plan() as $item ) {
			if ( ! in_array( $item['status'], [ 'ready', 'better copy' ], true ) ) {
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
	$todo = (int) ( $counts['ready'] ?? 0 ) + (int) ( $counts['better copy'] ?? 0 );
	if ( $todo ) {
		echo '<form method="post">';
		wp_nonce_field( 'adapt_rf', 'adapt_rf_nonce' );
		echo '<p><label><input type="checkbox" name="adapt_rf_confirm" value="1"> I understand this changes ' . $todo . ' report file field(s) on THIS site. Previous values are kept so it can be reversed.</label></p>';
		submit_button( 'Update fields' );
		echo '</form>';
	}
	// Old files: list those nothing uses any more and prepare the move script.
	if ( ! empty( $counts['done'] ) ) {
		echo '<h2>Old files no longer used</h2><p>Old files replaced by the swap that no article uses any more can be moved out of the site to /home/devjohn/rap-old (same Advantage and Transformation Services folder layout). Old files that are still used stay where they are.</p>';
		if ( isset( $_POST['adapt_rf_script_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['adapt_rf_script_nonce'] ) ), 'adapt_rf_script' ) ) {
			$unused = adapt_rf_unused_old_files();
			$script = $unused ? adapt_rf_write_move_script( $unused ) : '';
			if ( ! $unused ) {
				echo '<div class="notice notice-info"><p>No old files to move.</p></div>';
			} elseif ( $script ) {
				echo '<div class="notice notice-success"><p>' . count( $unused ) . ' old file(s) listed. Move script written. Run it in the server console: <code>sudo bash ' . esc_html( $script ) . '</code></p></div>';
			} else {
				echo '<div class="notice notice-error"><p>Could not write the move script.</p></div>';
			}
		}
		echo '<form method="post">';
		wp_nonce_field( 'adapt_rf_script', 'adapt_rf_script_nonce' );
		submit_button( 'Prepare move script (to /home/devjohn/rap-old)', 'secondary' );
		echo '</form>';
	}
	// Undo: put every changed field back to its original file.
	$undo = adapt_rf_undo_plan();
	if ( $undo ) {
		$missing = count( array_filter( $undo, function ( $u ) {
			return ! $u['file_ok'];
		} ) );
		echo '<h2>Undo the swap</h2><p>' . count( $undo ) . ' field(s) can be put back to their original files.</p>';
		if ( $missing ) {
			$restore = adapt_rf_write_restore_script( wp_list_pluck( array_filter( $undo, function ( $u ) {
				return ! $u['file_ok'] && $u['path'];
			} ), 'path' ) );
			echo '<div class="notice notice-warning inline"><p>' . (int) $missing . ' original file(s) are not on the site (moved to /home/devjohn/rap-old). Move them back first in the server console: <code>sudo bash ' . esc_html( $restore ) . '</code>, then reload this page.</p></div>';
		} else {
			echo '<form method="post">';
			wp_nonce_field( 'adapt_rf_undo', 'adapt_rf_undo_nonce' );
			echo '<p><label><input type="checkbox" name="adapt_rf_undo_confirm" value="1"> I understand this puts ' . count( $undo ) . ' field(s) on THIS site back to their original files.</label></p>';
			submit_button( 'Undo the swap', 'delete' );
			echo '</form>';
		}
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
