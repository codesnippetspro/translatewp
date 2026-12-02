<?php
/**
 * With the rollout off the signed engine endpoint does nothing at all.
 */

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

use TranslateWP\Components\DemandReads;
use TranslateWP\Components\EngineLock;
use TranslateWP\Components\EngineStep;

wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't' ] ] );
EngineLock::$clock = static fn(): int => 1790000000;

$calls  = 0;
$before = serialize( $GLOBALS['wp_test_options_store'] );
$answer = EngineStep::run(
	[ 'pages' => [ [ 'url' => 'https://example.com/p7/', 'html' => '<p>x</p>' ] ] ],
	null,
	static function () use ( &$calls ): array {
		++$calls;
		return [ 1, 1 ];
	}
);

if ( DemandReads::enabled() || 0 !== $calls || 'done' !== $answer['state'] || serialize( $GLOBALS['wp_test_options_store'] ) !== $before ) {
	fwrite( STDERR, "FAIL: rollout off still acted\n" );
	exit( 1 );
}
echo "EngineDemandOffTest: all assertions passed\n";
