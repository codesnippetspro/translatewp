<?php

declare(strict_types=1);

// Demand reads follow the engine: on while the service's engine calls the site, paused or not,
// and off once it has not called for a while. An edit on a site the engine calls is read by the engine.

use TranslateWP\Components\DemandReads;
use TranslateWP\Components\EngineLock;
use TranslateWP\Components\EngineStep;
use TranslateWP\Components\EngineSwitch;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\Options;
use TranslateWP\Functionality\Endpoints\Background;
use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\KeepWarm;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

$failures = 0;
function df_check( bool $ok, string $message ): void {
	global $failures;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: $message\n" );
		$failures++;
	}
}

$now = 1790000000;
function df_site(): IndexQueue {
	global $now;
	wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'test-only', 'connection_status' => 'connected' ] ] );
	Options::update( 'languages.list', [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ], 'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ] ] );
	$GLOBALS['wp_test_permalinks'][7]    = 'https://example.com/p7/';
	$GLOBALS['wp_test_post_type_map'][7] = 'post';
	$now                                 = 1790000000;
	EngineLock::$clock                   = static function (): int {
		global $now;
		return $now;
	};
	$queue              = new IndexQueue();
	DemandReads::$queue = $queue;

	return $queue;
}

function df_engine_calls(): array {
	return ( new Background() )->step( new WP_REST_Request( 'POST', '/step', [], [], '{}' ) );
}

// --- The rule ---
df_site();
df_check( ! DemandReads::enabled() && '' === Indexer::automatic_purpose(), 'a site the engine never called has no demand reads' );
$step = df_engine_calls();
df_check( DemandReads::enabled() && Indexer::BACKGROUND_PURPOSE === Indexer::automatic_purpose(), 'a signed engine call turns them on' );
df_check( 'paused' !== $step['state'] && ! isset( $step['error'] ), 'and the call that turned them on already works, got ' . wp_json_encode( $step ) );
EngineSwitch::set_paused( true );
df_check( DemandReads::enabled(), 'a paused engine keeps them on, so edits wait for it' );
EngineSwitch::set_paused( false );
$now += EngineSwitch::CALLED_WITHIN_SECONDS - 1;
df_check( DemandReads::enabled(), 'they stay on between the engine\'s calls' );
$now += 1;
df_check( ! DemandReads::enabled(), 'two hours without a call turn them off' );
df_engine_calls();
df_check( DemandReads::enabled(), 'the next call turns them on again' );

// --- The stored time moves at most once a minute ---
df_site();
EngineSwitch::called();
$now += 59;
EngineSwitch::called();
df_check( 1790000000 === (int) get_option( EngineSwitch::CALLED_OPTION ), 'a call within the minute writes nothing' );
$now += 1;
EngineSwitch::called();
df_check( 1790000060 === (int) get_option( EngineSwitch::CALLED_OPTION ), 'a call after it moves the time' );

// --- A left-alone edit: the engine asks for the edited page with nobody on the site ---
$queue = df_site();
df_engine_calls();
$queue->enqueue_read( [ [ 'object_type' => 'post', 'object_id' => 7, 'url' => 'https://example.com/p7/', 'page_title' => 'Page 7', 'priority' => 1 ] ] );
$claimed = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 10 );
$queue->append_extraction( (int) $claimed[0]['id'], [ [ 'groupId' => 'g7', 'markerPayload' => '⟪item_0001⟫First reading.', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ], true );
$now += 3600;
( new KeepWarm( 'translatewp', '1.0' ) )->rewarm_saved_object( 7, 'post' );
df_check( 'pending' === $queue->read_state( 'post', 7 ), 'precondition: the edit queued a new reading' );
$step = df_engine_calls();
df_check( 'more' === $step['state'] && [ [ 'url' => 'https://example.com/p7/' ] ] === ( $step['want'] ?? [] ), 'the engine\'s next call asks for the edited page, got ' . wp_json_encode( $step ) );

if ( $failures > 0 ) {
	fwrite( STDERR, "DemandReadsFollowEngineTest: {$failures} failure(s)\n" );
	exit( 1 );
}
echo "DemandReadsFollowEngineTest: all assertions passed\n";
