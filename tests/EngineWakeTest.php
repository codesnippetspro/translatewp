<?php

declare(strict_types=1);

use TranslateWP\Components\EngineSwitch;
use TranslateWP\Components\EngineWake;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\KeepWarm;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function ew_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		$failures++;
	}
}

function ew_site( bool $connected = true ): void {
	wp_test_reset(
		[
			'site'      => $connected ? [ 'id' => '00000000-0000-4000-8000-0000000000aa', 'token' => 'secret-site-token' ] : [],
			'languages' => [
				'list' => [
					'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
					'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
				],
			],
		]
	);
	$GLOBALS['wp_test_wakes']         = [];
	$GLOBALS['wp_test_doing_cron']    = true;
	$GLOBALS['wp_test_caps']          = [];
	$GLOBALS['wp_test_after_request'] = static function ( string $url, array $args ): void {
		if ( '/v1/background/wake' === parse_url( $url, PHP_URL_PATH ) ) {
			$GLOBALS['wp_test_wakes'][] = $args['headers']['Authorization'] ?? '';
		}
	};
	EngineWake::register();
}

function ew_wakes(): int {
	return count( $GLOBALS['wp_test_wakes'] );
}

// A scheduled task that queued work wakes the engine once, signed with the site token; more work within the minute adds no wake.
ew_site();
EngineWake::request();
EngineWake::request();
ew_check( 1 === ew_wakes() && 'Bearer secret-site-token' === $GLOBALS['wp_test_wakes'][0], 'one signed wake for work queued twice within a minute' );
update_option( EngineWake::SENT_AT_OPTION, time() - EngineWake::EVERY_SECONDS - 1 );
EngineWake::request();
ew_check( 2 === ew_wakes(), 'work queued a minute later wakes the engine again' );

// A failed wake (the service answers an error) is forgotten: no second try, no event left behind.
ew_site();
EngineWake::request();
EngineWake::request();
ew_check( 1 === ew_wakes() && false === wp_next_scheduled( EngineWake::HOOK ), 'a failed wake is not tried again within the minute' );

// No wake with the engine off, without a connection, or from a visitor's request.
ew_site();
update_option( EngineSwitch::OPTION, true );
EngineWake::request();
ew_check( 0 === ew_wakes(), 'no wake while background work is paused' );

ew_site( false );
EngineWake::request();
ew_check( 0 === ew_wakes(), 'no wake for a site that is not connected' );

ew_site();
$GLOBALS['wp_test_doing_cron'] = false;
EngineWake::request();
ew_check( 0 === ew_wakes() && false === wp_next_scheduled( EngineWake::HOOK ), "a visitor's request neither wakes nor schedules a wake" );

// An admin's action schedules the wake; the scheduled event sends it.
$GLOBALS['wp_test_caps'] = [ 'manage_options' ];
EngineWake::request();
ew_check( 0 === ew_wakes() && false !== wp_next_scheduled( EngineWake::HOOK ), "an admin's action schedules the wake instead of waiting on it" );
$GLOBALS['wp_test_doing_cron'] = true;
do_action( EngineWake::HOOK );
ew_check( 1 === ew_wakes(), 'the scheduled event sends the wake' );

// The work that wakes the engine: a post edited after its reading, and "Retry failed".
ew_site();
$GLOBALS['wp_test_post_type_map'] = [ 7 => 'post' ];
$GLOBALS['wp_test_inserted_posts'] = [ [ 'ID' => 7, 'post_type' => 'post', 'post_title' => 'Tomatoes', 'post_status' => 'publish', 'post_modified_gmt' => '2026-12-14 15:01:00' ] ];
$queue = new IndexQueue();
$queue->enqueue_read( [ [ 'object_type' => 'post', 'object_id' => 7, 'url' => 'https://example.com/?p=7', 'page_title' => 'Tomatoes', 'priority' => Indexer::PRIORITY_DEFAULT ] ] );
foreach ( $GLOBALS['wp_test_inserted_posts'] as $post ) {
	if ( 'twp_index_item' === ( $post['post_type'] ?? '' ) ) {
		update_post_meta( (int) $post['ID'], '_twp_stage', IndexQueue::STAGE_READ );
		update_post_meta( (int) $post['ID'], '_twp_status', IndexQueue::STATUS_DONE );
		update_post_meta( (int) $post['ID'], '_twp_updated_at', strtotime( '2026-12-14 14:00:00 UTC' ) );
	}
}
$keepwarm = new KeepWarm( 'translatewp', TRANSLATEWP_VERSION );
$keepwarm->rewarm_saved_object( 7, 'post' );
ew_check( 1 === ew_wakes(), 'an edited post queued for reading wakes the engine' );
foreach ( $GLOBALS['wp_test_inserted_posts'] as $post ) {
	if ( 'twp_index_item' === ( $post['post_type'] ?? '' ) ) {
		update_post_meta( (int) $post['ID'], '_twp_stage', IndexQueue::STAGE_READ );
		update_post_meta( (int) $post['ID'], '_twp_status', IndexQueue::STATUS_DONE );
		update_post_meta( (int) $post['ID'], '_twp_updated_at', strtotime( '2026-12-14 15:05:00 UTC' ) );
	}
}
update_option( EngineWake::SENT_AT_OPTION, 0 );
$keepwarm->rewarm_saved_object( 7, 'post' );
ew_check( 1 === ew_wakes(), 'a save already read sends no wake' );

ew_site();
$queue = new IndexQueue();
$queue->enqueue( [ [ 'object_type' => 'post', 'object_id' => 7, 'url' => 'https://example.com/?p=7', 'language' => 'de', 'priority' => Indexer::PRIORITY_DEFAULT ] ] );
foreach ( $GLOBALS['wp_test_inserted_posts'] as $post ) {
	if ( 'twp_index_item' === ( $post['post_type'] ?? '' ) ) {
		update_post_meta( (int) $post['ID'], '_twp_status', IndexQueue::STATUS_DEAD );
	}
}
$GLOBALS['wp_test_doing_cron'] = false;
$GLOBALS['wp_test_caps']       = [ 'manage_options' ];
( new Indexer( 'translatewp', TRANSLATEWP_VERSION, $queue ) )->retry_failed();
ew_check( false !== wp_next_scheduled( EngineWake::HOOK ), '"Retry failed" schedules a wake' );

// Fill switched on by the service wakes the engine once; settings that only change while it stays on do not.
ew_site();
\TranslateWP\Components\FillCursor::observe( [ 'noindex' => [ 'perPost' => true ] ] );
ew_check( 1 === ew_wakes(), 'fill switched on wakes the engine' );
update_option( EngineWake::SENT_AT_OPTION, 0 );
\TranslateWP\Components\FillCursor::observe( [ 'noindex' => [ 'perPost' => false ] ] );
ew_check( 1 === ew_wakes(), 'a change of settings while fill stays on sends no wake' );

// A language added with read pages queues their translation and wakes the engine.
ew_site();
$queue = new IndexQueue();
$queue->enqueue_read( [ [ 'object_type' => 'post', 'object_id' => 7, 'url' => 'https://example.com/?p=7', 'page_title' => 'Tomatoes', 'priority' => Indexer::PRIORITY_DEFAULT ] ] );
$read = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 10 );
$indexer = new Indexer( 'translatewp', TRANSLATEWP_VERSION, $queue );
$indexer->submit_extraction( (int) $read[0]['id'], [ [ 'groupId' => 'g1', 'markerPayload' => '⟪item_0001⟫Tomatoes keep.', 'contextKey' => 'main > p', 'contextKind' => 'text-flow' ] ], true );
$GLOBALS['wp_test_wakes'] = [];
update_option( EngineWake::SENT_AT_OPTION, 0 );
$indexer->on_languages_saved( [ 'de' ] );
ew_check( 1 === ew_wakes(), 'a language added with read pages wakes the engine' );
$indexer->on_languages_saved( [ 'de' ] );
ew_check( 1 === ew_wakes(), 'saving the same language again within the minute adds no wake' );

if ( $failures > 0 ) {
	fwrite( STDERR, "EngineWakeTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "EngineWakeTest passed\n";
