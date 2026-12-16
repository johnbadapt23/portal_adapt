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

// Stop advertising the pingback endpoint in page headers.
add_filter( 'wp_headers', function ( $headers ) {
	unset( $headers['X-Pingback'] );
	return $headers;
} );
