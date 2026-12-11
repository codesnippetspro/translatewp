<?php

declare(strict_types=1);

// A host that can only flush through litespeed_finish_request still gets the
// inline drain after the response, the way the cron fallback already does.

use TranslateWP\Components\AfterResponse;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Functionality\CronFallback;
use TranslateWP\Functionality\Indexer;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.1.3' );
}

$failures = 0;

function arr_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

$GLOBALS['arr_events'] = [];

if ( function_exists( 'fastcgi_finish_request' ) ) {
	fwrite( STDERR, "This test needs a PHP without fastcgi_finish_request\n" );
	exit( 1 );
}

arr_check( null === AfterResponse::runner(), 'Without a way to flush first there is no runner' );
arr_check( 'cron' === Indexer::schedule_inline_drain( [ 1 ] ), 'and the inline drain leaves the work to cron' );

// Declared here, not above: a top-level function is defined before any code runs.
if ( ! function_exists( 'litespeed_finish_request' ) ) {
	function litespeed_finish_request(): void {
		$GLOBALS['arr_events'][] = 'flushed';
	}
}

function arr_site(): void {
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'secret-site-token' ],
			'languages' => [
				'list' => [
					'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
					'it' => [ 'locale' => 'it', 'slug' => 'it', 'active' => true, 'default' => false ],
				],
			],
		]
	);
}

function arr_push_row(): int {
	$queue = new IndexQueue();
	$queue->enqueue( [ [ 'object_type' => 'page', 'object_id' => 7, 'url' => home_url( '/page-7/' ), 'page_title' => '', 'language' => 'it', 'priority' => Indexer::PRIORITY_DEFAULT ] ] );
	$rows = $queue->list_rows();
	$row  = $rows[ count( $rows ) - 1 ];
	$queue->claim_batch( IndexQueue::STAGE_EXTRACT, 20 );
	$queue->store_payload( (int) $row['id'], wp_json_encode( [ [ 'groupId' => 'body', 'markerPayload' => '⟪item_0001⟫Body', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ] ) );

	return (int) $row['id'];
}

function arr_jobs(): int {
	return count( array_filter( $GLOBALS['wp_test_remote_posts'] ?? [], static fn ( array $r ): bool => '/v1/translation/jobs' === $r['path'] ) );
}

arr_check( null !== AfterResponse::runner(), 'LiteSpeed is a host that can flush first' );

$cron = new CronFallback();
$prop = new ReflectionProperty( CronFallback::class, 'after_response' );
$prop->setAccessible( true );
arr_check( null !== $prop->getValue( $cron ), 'The cron fallback runs after the response there too' );

// The work, on whatever runner the server gives: it takes a slot, drains the row, gives the slot back.
arr_site();
$id        = arr_push_row();
$during    = null;
$runner    = static function ( callable $work ) use ( &$during ): void {
	$during = get_transient( Indexer::INLINE_SLOT_TRANSIENT );
	$work();
};
$mode      = Indexer::schedule_inline_drain( [ $id ], $runner );
arr_check( 'inline' === $mode, 'With a runner the drain is inline, got ' . $mode );
arr_check( 1 === (int) $during, 'A slot is held while the drain waits to run' );
arr_check( false === get_transient( Indexer::INLINE_SLOT_TRANSIENT ), 'and given back once it has run' );
arr_check( 1 === arr_jobs(), 'and the row was pushed, got ' . arr_jobs() . ' jobs' );

arr_site();
$id = arr_push_row();
set_transient( Indexer::INLINE_SLOT_TRANSIENT, Indexer::INLINE_MAX_CONCURRENT, 30 );
$ran = false;
arr_check( 'capped' === Indexer::schedule_inline_drain( [ $id ], static function ( callable $work ) use ( &$ran ): void { $ran = true; } ), 'At the cap nothing is scheduled' );
arr_check( ! $ran, 'and nothing is handed to the runner' );

// Through the server's own runner (LiteSpeed here): flushed first, drained after the script ends.
arr_site();
$id = arr_push_row();
arr_check( 'inline' === Indexer::schedule_inline_drain( [ $id ] ), 'With litespeed_finish_request the inline drain is chosen without an injected runner' );
arr_check( [] === $GLOBALS['arr_events'] && 0 === arr_jobs(), 'Nothing runs before the response is over' );

register_shutdown_function(
	static function () use ( &$failures ): void {
		arr_check( [ 'flushed' ] === $GLOBALS['arr_events'], 'The response is flushed once, before the work, got ' . wp_json_encode( $GLOBALS['arr_events'] ) );
		arr_check( 1 === arr_jobs(), 'The row is drained after the flush, got ' . arr_jobs() . ' jobs' );
		arr_check( false === get_transient( Indexer::INLINE_SLOT_TRANSIENT ), 'and the slot is given back' );
		if ( $failures > 0 ) {
			fwrite( STDERR, "AfterResponseTest: {$failures} assertion(s) failed\n" );
			exit( 1 );
		}
		echo "AfterResponseTest: all assertions passed\n";
	}
);
