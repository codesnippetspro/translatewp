<?php
/**
 * The walk is behind the engine's switch: with the rollout off nothing is
 * planned and a plan that is somehow there is not walked.
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

use TranslateWP\Components\EngineLock;
use TranslateWP\Components\EngineStep;
use TranslateWP\Components\LexiconRefresh;
use TranslateWP\Components\Options;

wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't', 'connection_status' => 'connected' ] ] );
Options::update( 'languages.list', [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ], 'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ] ] );
EngineLock::$clock = static fn (): int => 1790000000;

$failed = false;
if ( LexiconRefresh::begin( [ 'plugin' ], [ 'fr' ] ) || null !== LexiconRefresh::plan() ) {
	fwrite( STDERR, "FAIL: a plan was made with the rollout off\n" );
	$failed = true;
}

update_option( LexiconRefresh::OPTION, [ 'id' => 'x', 'at' => 1, 'terms' => [ 'plugin' ], 'languages' => [ 'fr' ], 'state' => LexiconRefresh::WALKING, 'cursor' => 0, 'pages_seen' => 0, 'texts' => 0, 'pages' => 0, 'degraded' => false ], false );
$before = serialize( $GLOBALS['wp_test_options_store'] );
$answer = EngineStep::run( [], null, static fn (): array => [ 0, 0 ] );
if ( 'done' !== $answer['state'] || 0 !== $answer['pending']['refill'] || serialize( $GLOBALS['wp_test_options_store'] ) !== $before ) {
	fwrite( STDERR, "FAIL: the engine walked a plan with the rollout off\n" );
	$failed = true;
}

if ( $failed ) {
	exit( 1 );
}
echo "LexiconRefreshOffTest: all assertions passed\n";
