<?php
/**
 * Staging only: adds a Server-Timing header showing where PHP time goes
 * before WordPress is ready, so slow responses can be traced to plugins,
 * the theme or init hooks. Values are milliseconds since the request began.
 * Visible in the browser's network panel or with curl -I.
 */
if ( ! function_exists( 'adapt_is_staging' ) || ! adapt_is_staging() ) {
	return;
}

$GLOBALS['adapt_timing'] = [ 'theme-start' => microtime( true ) ];
add_action( 'after_setup_theme', function () {
	$GLOBALS['adapt_timing']['theme-loaded'] = microtime( true );
}, PHP_INT_MIN + 1 );

foreach ( [ 'after_setup_theme', 'init', 'wp_loaded' ] as $adapt_timing_hook ) {
	add_action( $adapt_timing_hook, function () {
		$GLOBALS['adapt_timing'][ current_action() . '_start' ] = microtime( true );
	}, PHP_INT_MIN );
	add_action( $adapt_timing_hook, function () {
		$GLOBALS['adapt_timing'][ current_action() . '_end' ] = microtime( true );
	}, PHP_INT_MAX );
}

add_action( 'wp_loaded', function () {
	if ( headers_sent() ) {
		return;
	}
	$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : $GLOBALS['adapt_timing']['theme-start'];
	$parts = [];
	foreach ( $GLOBALS['adapt_timing'] as $name => $t ) {
		$parts[] = str_replace( '_', '-', $name ) . ';dur=' . round( ( $t - $start ) * 1000, 1 );
	}
	$parts[] = 'queries;dur=' . (int) get_num_queries();
	header( 'Server-Timing: ' . implode( ', ', $parts ) );
}, PHP_INT_MAX );
