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
	unset( $methods['system.multicall'], $methods['pingback.ping'], $methods['pingback.extensions.getPingbacks'] );
	return $methods;
} );

// Stop advertising the pingback endpoint in page headers.
add_filter( 'wp_headers', function ( $headers ) {
	unset( $headers['X-Pingback'] );
	return $headers;
} );
