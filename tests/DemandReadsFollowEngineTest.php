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

/** Post 7 as it was read once, before any edit. */
function df_read_page( IndexQueue $queue ): int {
	$queue->enqueue_read( [ [ 'object_type' => 'post', 'object_id' => 7, 'url' => 'https://example.com/p7/', 'page_title' => 'Page 7', 'priority' => 1 ] ] );
	$claimed = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 10 );
	$queue->append_extraction( (int) $claimed[0]['id'], [ [ 'groupId' => 'g7', 'markerPayload' => '⟪item_0001⟫First reading.', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ], true );

	return (int) $claimed[0]['id'];
}

// --- A save on a site the engine works: the engine's call after the save delay runs the rewarm and asks for the page ---
$queue = df_site();
$now   = time();
df_engine_calls();
df_read_page( $queue );
$keepwarm          = new KeepWarm( 'translatewp', '1.0' );
$post              = new WP_Post();
$post->ID          = 7;
$post->post_type   = 'post';
$post->post_status = 'publish';
$keepwarm->on_save_post( 7, $post );
$rewarm_at = wp_next_scheduled( KeepWarm::REWARM_DEBOUNCE_HOOK );
df_check( is_int( $rewarm_at ) && $rewarm_at > $now, 'precondition: the save waits for its delay' );
$now  = $rewarm_at - 1;
$step = df_engine_calls();
df_check( [] === ( $step['want'] ?? [] ) && $rewarm_at === ( $step['nextDue'] ?? null ), 'a call before the delay is over names when the saved page is due, got ' . wp_json_encode( $step ) );
$now  = $rewarm_at;
$step = df_engine_calls();
df_check( false === wp_next_scheduled( KeepWarm::REWARM_DEBOUNCE_HOOK ), 'the call after the delay runs the rewarm itself' );
df_check( 'more' === $step['state'] && [ [ 'url' => 'https://example.com/p7/' ] ] === ( $step['want'] ?? [] ), 'and asks for the saved page in the same call, got ' . wp_json_encode( $step ) );

// --- A re-read queued before the engine ever called is taken over once nobody has read it for a while ---
foreach ( [ 'long enough' => IndexQueue::STALE_CLAIM_SECONDS, 'too recently' => IndexQueue::STALE_CLAIM_SECONDS - 1 ] as $label => $waited ) {
	$queue = df_site();
	$read  = df_read_page( $queue );
	( new KeepWarm( 'translatewp', '1.0' ) )->rewarm_saved_object( 7, 'post' );
	wp_update_post(
		[
			'ID'                => $read,
			'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', $now ),
		]
	);
	df_check( 'pending' === $queue->read_state( 'post', 7 ) && '1' === (string) get_post_meta( $read, '_twp_translate_on_read', true ), "$label: precondition: the re-read was queued without a purpose" );
	$now += $waited;
	$step = df_engine_calls();
	if ( IndexQueue::STALE_CLAIM_SECONDS === $waited ) {
		df_check( Indexer::BACKGROUND_PURPOSE === (string) get_post_meta( $read, '_twp_translate_on_read', true ), 'a re-read nobody read for five minutes is taken over by the engine' );
		df_check( [ [ 'url' => 'https://example.com/p7/' ] ] === ( $step['want'] ?? [] ), 'and asked for in the same call, got ' . wp_json_encode( $step ) );
	} else {
		df_check( '1' === (string) get_post_meta( $read, '_twp_translate_on_read', true ) && [] === ( $step['want'] ?? [] ), 'a re-read queued moments ago is left to whoever asked for it, got ' . wp_json_encode( $step ) );
	}
}

if ( $failures > 0 ) {
	fwrite( STDERR, "DemandReadsFollowEngineTest: {$failures} failure(s)\n" );
	exit( 1 );
}
echo "DemandReadsFollowEngineTest: all assertions passed\n";
