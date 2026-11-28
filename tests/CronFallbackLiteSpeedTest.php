<?php

declare(strict_types=1);

// On LiteSpeed a page view sends the response first and runs the queue batch
// afterwards, as on PHP-FPM.

use TranslateWP\Functionality\CronFallback;
use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\ReadinessReconcile;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.1.3' );
}

$GLOBALS['cfl_order'] = [];

function litespeed_finish_request(): bool {
	$GLOBALS['cfl_order'][] = 'response sent';
	return true;
}

function cfl_fail( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	$GLOBALS['cfl_failures'] = (int) ( $GLOBALS['cfl_failures'] ?? 0 ) + 1;
}

wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'secret-site-token' ] ] );
add_action(
	Indexer::DRAIN_HOOK,
	static function (): void {
		$GLOBALS['cfl_order'][] = 'batch ran';
	}
);
$GLOBALS['wp_test_scheduled'][ ReadinessReconcile::HOOK ] = time() - 120;

$cron = new CronFallback( 'translatewp', TRANSLATEWP_VERSION );
if ( true !== $cron->is_behind() ) {
	cfl_fail( 'An overdue readiness event must read as behind' );
}

$cron->maybe_run_on_front_end();

if ( [] !== $GLOBALS['cfl_order'] ) {
	cfl_fail( 'Nothing may run while the page is still being built, got ' . wp_json_encode( $GLOBALS['cfl_order'] ) );
}
if ( false === get_transient( 'translatewp_cron_fallback_kick' ) ) {
	cfl_fail( 'The page view must arm the once-a-minute throttle' );
}

// Registered after the plugin's own shutdown function, so it runs after it.
register_shutdown_function(
	static function (): void {
		if ( [ 'response sent', 'batch ran' ] !== $GLOBALS['cfl_order'] ) {
			cfl_fail( 'At the end of the request the response is sent first and the batch runs after it, got ' . wp_json_encode( $GLOBALS['cfl_order'] ) );
		}
		if ( (int) ( $GLOBALS['cfl_failures'] ?? 0 ) > 0 ) {
			exit( 1 );
		}
		echo "CronFallbackLiteSpeedTest: all assertions passed\n";
	}
);
