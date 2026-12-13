<?php

declare(strict_types=1);

// Rows that died under 1.1.x after the warm-cache retries get one fresh try under
// the 1.2 engine, once per site, in batches; rows dead for a current reason wait
// for "Retry failed" as before.

use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\Migrations;
use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\ReadinessReconcile;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';
if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;
function cer_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

wp_test_reset( [ 'site' => [ 'id' => 'site', 'token' => 'site-token' ] ] );
$queue = new IndexQueue();
$row   = static function ( int $page, string $status, array $meta = [] ) use ( $queue ): int {
	$id = (int) $queue->enqueue_push( [ 'object_type' => 'page', 'object_id' => $page, 'url' => 'https://example.com/p' . $page . '/', 'page_title' => 'P', 'priority' => 1, 'language' => 'fr', 'payload' => wp_json_encode( [ [ 'groupId' => 'g', 'markerPayload' => '⟪item_0001⟫Hello' ] ] ) ] );
	update_post_meta( $id, '_twp_status', $status );
	foreach ( $meta as $key => $value ) {
		update_post_meta( $id, $key, $value );
	}

	return $id;
};
$legacy = [];
foreach ( [ 1, 2, 3 ] as $page ) {
	$legacy[] = $row( $page, IndexQueue::STATUS_DEAD, [ '_twp_cold_exhausted' => 1, '_twp_cold_retries' => 3, '_twp_fail_reason' => 'Translation did not reach the warm cache after automatic retries.' ] );
}
$current = $row( 4, IndexQueue::STATUS_DEAD, [ '_twp_fail_reason' => 'byok_invalid_key', '_twp_attempts' => 3 ] );
$done    = $row( 5, IndexQueue::STATUS_DONE );

cer_check( 0 === $queue->revive_cold_exhausted(), 'nothing is revived before the update schedules it' );
$mark = new ReflectionMethod( Migrations::class, 'mark_cold_exhausted_revival_once' );
$mark->setAccessible( true );
$mark->invoke( null, false );
cer_check( 'pending' === get_option( IndexQueue::REVIVE_COLD_OPTION ), 'the update schedules the fresh try' );

cer_check( 2 === $queue->revive_cold_exhausted( 2 ) && 'pending' === get_option( IndexQueue::REVIVE_COLD_OPTION ), 'a bounded batch, and more to come' );
cer_check( 1 === $queue->revive_cold_exhausted( 2 ) && 'done' === get_option( IndexQueue::REVIVE_COLD_OPTION ), 'the last batch finishes it' );
foreach ( $legacy as $id ) {
	cer_check(
		IndexQueue::STATUS_PENDING === get_post_meta( $id, '_twp_status', true ) && IndexQueue::STAGE_PUSH === get_post_meta( $id, '_twp_stage', true )
			&& 0 === (int) get_post_meta( $id, '_twp_attempts', true ) && '' === get_post_meta( $id, '_twp_cold_exhausted', true ) && '' === get_post_meta( $id, '_twp_fail_reason', true ),
		"legacy row {$id} is back in line with its text, attempts and reason reset"
	);
}
cer_check( IndexQueue::STATUS_DEAD === get_post_meta( $current, '_twp_status', true ) && 'byok_invalid_key' === get_post_meta( $current, '_twp_fail_reason', true ), 'a row dead for a current reason is left for Retry failed' );
cer_check( IndexQueue::STATUS_DONE === get_post_meta( $done, '_twp_status', true ), 'a finished row is untouched' );

// Under the engine the revived pages are background work, so the engine reads the ones that still need reading.
update_option( IndexQueue::REVIVE_COLD_OPTION, 'pending' );
$unread = $row( 6, IndexQueue::STATUS_DEAD, [ '_twp_cold_exhausted' => 1 ] );
wp_update_post( [ 'ID' => $unread, 'post_content' => '' ] );
cer_check( 1 === $queue->revive_cold_exhausted( 100, 'background_refresh' ) && IndexQueue::STAGE_EXTRACT === get_post_meta( $unread, '_twp_stage', true ), 'a page revived without its text goes back to be read' );
cer_check( 'background_refresh' === get_post_meta( $unread, '_twp_purpose', true ) && 1 === (int) $queue->engine_extracts( [ 'background_refresh', 'fill' ], IndexQueue::STATUS_PENDING, 1, [], null, true )->found_posts, 'and the engine sees it as background work, got purpose ' . wp_json_encode( get_post_meta( $unread, '_twp_purpose', true ) ) );

// The scheduled pass revives them as background work when the engine runs.
define( 'TRANSLATEWP_DEMAND_READS', true );
update_option( IndexQueue::REVIVE_COLD_OPTION, 'pending' );
$scheduled = $row( 7, IndexQueue::STATUS_DEAD, [ '_twp_cold_exhausted' => 1 ] );
wp_update_post( [ 'ID' => $scheduled, 'post_content' => '' ] );
( new ReadinessReconcile( 'translatewp', TRANSLATEWP_VERSION, new Indexer( 'translatewp', TRANSLATEWP_VERSION, $queue ), static fn ( string $language, array $hashes ): array => [], static fn (): int => time(), false ) )->run();
cer_check( IndexQueue::STATUS_PENDING === get_post_meta( $scheduled, '_twp_status', true ) && 'background_refresh' === get_post_meta( $scheduled, '_twp_purpose', true ), 'the scheduled pass revives it for the engine, got purpose ' . wp_json_encode( get_post_meta( $scheduled, '_twp_purpose', true ) ) );

// Once only: a row that dies the old way again stays dead, and a later update does not schedule another try.
$queue->charge_cold_retry( $legacy[0], 0 );
$mark->invoke( null, false );
cer_check( 'done' === get_option( IndexQueue::REVIVE_COLD_OPTION ) && 0 === $queue->revive_cold_exhausted() && IndexQueue::STATUS_DEAD === get_post_meta( $legacy[0], '_twp_status', true ), 'one fresh try per site, not two' );

// A fresh install has nothing that died under 1.1.x: nothing is scheduled, not even one empty look.
delete_option( IndexQueue::REVIVE_COLD_OPTION );
$mark->invoke( null, true );
cer_check( 'done' === get_option( IndexQueue::REVIVE_COLD_OPTION ), 'a fresh install starts with the fresh try done' );

if ( $failures > 0 ) {
	fwrite( STDERR, "ColdExhaustedRevivalTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}
echo "ColdExhaustedRevivalTest passed\n";
