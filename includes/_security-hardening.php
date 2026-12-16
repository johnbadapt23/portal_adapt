<?php
/**
 * Small hardening measures that do not change how the site behaves for
 * members or editors.
 */

/**
 * XML-RPC: keep it available (integrations may still use it) but remove the
 * methods attackers abuse. system.multicall lets one request try hundreds of
 * passwords; pingback.ping lets the site be used to send requests to other
 * sites.
 */
add_filter( 'xmlrpc_methods', function ( $methods ) {
	unset( $methods['pingback.ping'], $methods['pingback.extensions.getPingbacks'] );
	return $methods;
} );

// system.multicall is added by the XML-RPC server class itself, after the
// xmlrpc_methods filter, so it has to be refused before the request is parsed.
add_action( 'init', function () {
	if ( ! defined( 'XMLRPC_REQUEST' ) || ! XMLRPC_REQUEST ) {
		return;
	}
	$body = file_get_contents( 'php://input' );
	if ( is_string( $body ) && false !== stripos( $body, 'system.multicall' ) ) {
		status_header( 403 );
		header( 'Content-Type: text/xml; charset=UTF-8' );
		echo '<?xml version="1.0"?><methodResponse><fault><value><struct><member><name>faultCode</name><value><int>403</int></value></member><member><name>faultString</name><value><string>system.multicall is disabled on this site.</string></value></member></struct></value></fault></methodResponse>';
		exit;
	}
}, 0 );

/**
 * Members-only archives (Announcements, Interactive Dashboards) used to send
 * logged-out visitors to a hardcoded production login URL from inside the
 * template, after page output had started. Redirect before any output, to
 * this site's own login page.
 */
add_action( 'template_redirect', 'adapt_redirect_logged_out_archives' );
function adapt_redirect_logged_out_archives() {
	if ( ! is_user_logged_in() && is_post_type_archive( [ 'announcement', 'dashboard' ] ) ) {
		wp_safe_redirect( home_url( '/login/' ) );
		exit;
	}
}

/**
 * SVG uploads are allowed (cc_mime_types() in functions.php), but an SVG can
 * carry JavaScript that runs on this site's own domain when the file is
 * opened. Refuse any SVG upload that contains scripts, event handlers,
 * javascript: links or embedded HTML.
 */
add_filter( 'wp_handle_upload_prefilter', 'adapt_refuse_unsafe_svg' );
add_filter( 'wp_handle_sideload_prefilter', 'adapt_refuse_unsafe_svg' );
function adapt_refuse_unsafe_svg( $file ) {
	$name = isset( $file['name'] ) ? strtolower( (string) $file['name'] ) : '';
	if ( '.svg' !== substr( $name, -4 ) && '.svgz' !== substr( $name, -5 ) ) {
		return $file;
	}
	$content = ( ! empty( $file['tmp_name'] ) && is_readable( $file['tmp_name'] ) ) ? (string) file_get_contents( $file['tmp_name'] ) : '';
	if ( '.svgz' === substr( $name, -5 ) ) {
		$decoded = function_exists( 'gzdecode' ) ? @gzdecode( $content ) : false;
		$content = false === $decoded ? '' : $decoded;
	}
	$unsafe = '' === $content
		|| preg_match( '/<\s*script\b|<\s*foreignObject\b|<\s*iframe\b|<\s*embed\b|<\s*object\b|\bon[a-z]+\s*=|javascript\s*:|data\s*:\s*text\/html|<!ENTITY/i', $content );
	if ( $unsafe ) {
		$file['error'] = 'This SVG contains scripts or embedded content and was not uploaded. Please export a plain SVG (no scripts) and try again.';
	}
	return $file;
}

// Stop advertising the pingback endpoint in page headers.
add_filter( 'wp_headers', function ( $headers ) {
	unset( $headers['X-Pingback'] );
	return $headers;
} );
