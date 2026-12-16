<?php

declare(strict_types=1);

use TranslateWP\Components\TranslationStore;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\TranslationUrl;
use TranslateWP\Functionality\CronFallback;
use TranslateWP\Functionality\Endpoints\TranslationJobs;
use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\ReadinessReconcile;
use TranslateWP\Functionality\TranslationStoreSync;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '0.9.0' );
}

/** The literal key CronFallback throttles with; the test elapses a minute by clearing it. */
const CRON_FALLBACK_KICK_TRANSIENT = 'translatewp_cron_fallback_kick';

$failures = 0;

function assert_true( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		$failures++;
	}
}

function connected_options(): array {
	return [
		'site'      => [
			'id'    => '00000000-0000-4000-8000-000000000001',
			'token' => 'secret-site-token',
		],
		'languages' => [
			'list' => [
				'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
				'es' => [ 'locale' => 'es', 'slug' => 'es', 'active' => true, 'default' => false ],
			],
		],
	];
}

function miss_request( array $params ): WP_REST_Request {
	return new WP_REST_Request( 'POST', '/translatewp/v1/translation/miss', $params, [], '' );
}

/** Queue a miss carrying $payload for $url and return its server-recomputed hash. */
function queue_miss_hash( TranslationJobs $jobs, string $url, string $group_id, string $payload ): string {
	$accepted = $jobs->report_misses(
		miss_request(
			[
				'language' => 'es',
				'url'      => $url,
				'items'    => [
					[
						'groupId'       => $group_id,
						'markerPayload' => $payload,
						'contextKey'    => 'div:nth-of-type(1) > p:nth-of-type(1)',
						'contextKind'   => 'text-flow',
					],
				],
			]
		)
	);
	assert_true( ! is_wp_error( $accepted ) && 1 === ( $accepted['accepted'] ?? 0 ), 'The miss must be accepted, got ' . wp_json_encode( $accepted ) );
	// A visitor waiting on a page makes no further request, so the report
	// itself must start the work even while a scheduled run holds cron.
	assert_true(
		[] !== array_filter( $GLOBALS['wp_test_actions_fired'] ?? [], static fn( $event ) => 'translatewp_loopback_kick' === ( $event['tag'] ?? '' ) ),
		'A miss on a host without the inline path must ask the site to drain now, not only spawn cron'
	);

	// One page and language own exactly one push row: a later miss on the same
	// page lands in that row instead of adding another.
	$rows = array_values( $GLOBALS['wp_test_inserted_posts'] ?? [] );
	assert_true( 1 === count( $rows ), 'The page must own exactly one push row, got ' . count( $rows ) );
	$decoded = json_decode( IndexQueue::decode_payload( (string) ( $rows[0]['post_content'] ?? '' ) ), true );
	$hash    = '';
	foreach ( is_array( $decoded ) ? $decoded : [] as $item ) {
		if ( ( $item['groupId'] ?? '' ) === $group_id ) {
			$hash = (string) ( $item['cache']['hash'] ?? '' );
		}
	}
	assert_true( '' !== $hash, 'The row payload must carry the missed group ' . $group_id );

	return $hash;
}

$page_url  = 'https://example.com/collection/?lang=es';
$canonical = TranslationUrl::canonicalize( $page_url );

// ---------------------------------------------------------------------------
// A front-end request on a site whose WP-Cron never fires drains one batch and
// back-fills the store, so the server-rendered title stops missing. This is the
// exact live sequence: a miss is recorded pending, cron never resolves it, and
// the title stays in the source language until a request kicks the pipeline.
// ---------------------------------------------------------------------------
wp_test_reset( connected_options() );

$sync    = new TranslationStoreSync( 'translatewp', TRANSLATEWP_VERSION );
$indexer = new Indexer( 'translatewp', TRANSLATEWP_VERSION );
$jobs    = new TranslationJobs( 'translatewp', TRANSLATEWP_VERSION );
// A server that can send the response before the work runs (PHP-FPM, LiteSpeed).
$cron    = new CronFallback( 'translatewp', TRANSLATEWP_VERSION, static function ( callable $work ): void { $work(); } );

$hash = queue_miss_hash( $jobs, $page_url, 'group-1', '⟪item_0001⟫Shop the collection' );
assert_true( '' !== $hash, 'The queued miss must carry a server-recomputed hash' );
$GLOBALS['wp_test_cache_lookup_items'][ $hash ] = '⟪item_0001⟫Compra la colección';

// The drain event was scheduled but WP-Cron never ran it: it is now overdue.
$GLOBALS['wp_test_scheduled'][ Indexer::DRAIN_HOOK ] = time() - 120;

assert_true( [] === TranslationStore::for_url( $canonical, 'es' ), 'Nothing is stored before any request runs' );
assert_true( true === $cron->is_behind(), 'An overdue drain with a broken cron must read as behind' );

// One ordinary front-end request.
$cron->maybe_run_on_front_end();

assert_true(
	'Compra la colección' === ( TranslationStore::for_url( $canonical, 'es' )['Shop the collection'] ?? '' ),
	'A front-end request must drain and back-fill so the title resolves, got ' . wp_json_encode( TranslationStore::for_url( $canonical, 'es' ) )
);
assert_true( 0 === TranslationStore::pending_count( $canonical, 'es' ), 'The back-fill must clear the pending title' );
assert_true( false !== get_transient( CRON_FALLBACK_KICK_TRANSIENT ), 'The request must arm the once-per-minute throttle' );

// ---------------------------------------------------------------------------
// At most one batch per minute: a second string missed and made ready is NOT
// drained by another request inside the same throttle window; the next request
// after the window drains it.
// ---------------------------------------------------------------------------
$hash2 = queue_miss_hash( $jobs, $page_url, 'group-2', '⟪item_0001⟫Read more' );
assert_true( '' !== $hash2 && $hash2 !== $hash, 'The second miss must queue a distinct hash' );
$GLOBALS['wp_test_cache_lookup_items'][ $hash2 ] = '⟪item_0001⟫Leer más';
$GLOBALS['wp_test_scheduled'][ Indexer::DRAIN_HOOK ] = time() - 120;

// Second request, still inside the minute: throttled, so the second string stays missing.
$GLOBALS['wp_test_post_reads'] = [];
$cron->maybe_run_on_front_end();
assert_true(
	0 === (int) ( $GLOBALS['wp_test_post_reads'][ \TranslateWP\Components\IndexQueue::POST_TYPE ] ?? 0 ),
	'A throttled request must not walk the queue to decide it has nothing to do'
);
$cron->maybe_run_in_admin();
assert_true(
	0 === (int) ( $GLOBALS['wp_test_post_reads'][ \TranslateWP\Components\IndexQueue::POST_TYPE ] ?? 0 ),
	'A throttled admin request must not walk the queue either'
);
assert_true(
	! isset( TranslationStore::for_url( $canonical, 'es' )['Read more'] ),
	'A second front-end request within the minute must not drain another batch'
);

// The minute elapses (the throttle transient expires); the next request drains again.
delete_transient( CRON_FALLBACK_KICK_TRANSIENT );
$cron->maybe_run_on_front_end();
assert_true(
	'Leer más' === ( TranslationStore::for_url( $canonical, 'es' )['Read more'] ?? '' ),
	'After the throttle window the next request drains and back-fills the second batch, got ' . wp_json_encode( TranslationStore::for_url( $canonical, 'es' ) )
);

// ---------------------------------------------------------------------------
// In wp-admin the same late-cron backlog drains on an ordinary page load, and
// the Indexing notice explains that scheduled tasks are late.
// ---------------------------------------------------------------------------
wp_test_reset( connected_options() );

$sync    = new TranslationStoreSync( 'translatewp', TRANSLATEWP_VERSION );
$indexer = new Indexer( 'translatewp', TRANSLATEWP_VERSION );
$jobs    = new TranslationJobs( 'translatewp', TRANSLATEWP_VERSION );
$cron    = new CronFallback( 'translatewp', TRANSLATEWP_VERSION );

$admin_hash = queue_miss_hash( $jobs, $page_url, 'group-3', '⟪item_0001⟫Buy now' );
$GLOBALS['wp_test_cache_lookup_items'][ $admin_hash ]  = '⟪item_0001⟫Compra ahora';
$GLOBALS['wp_test_scheduled'][ Indexer::DRAIN_HOOK ]    = time() - 120;

// On a server that cannot send the response first, a visitor's page view does
// not run the queue and leaves the once-a-minute slot to the admin page load.
$cron->maybe_run_on_front_end();
assert_true(
	! isset( TranslationStore::for_url( $canonical, 'es' )['Buy now'] ),
	'A page view must not run the queue while the visitor is still waiting for the response'
);
assert_true( false === get_transient( CRON_FALLBACK_KICK_TRANSIENT ), 'A page view that ran nothing must not use up the once-a-minute slot' );

// The notice renders while the site is behind, on a TranslateWP screen for a manager.
$GLOBALS['wp_test_caps'] = [ 'manage_options' ];
$_GET                    = [ 'page' => 'translatewp' ];
ob_start();
$cron->render_cron_late_notice();
$notice = (string) ob_get_clean();
assert_true(
	false !== strpos( $notice, 'ask your web host' ),
	'The notice must say what the owner can do, got ' . $notice
);

// An admin page load drains and back-fills a batch.
$cron->maybe_run_in_admin();
assert_true(
	'Compra ahora' === ( TranslationStore::for_url( $canonical, 'es' )['Buy now'] ?? '' ),
	'An admin page load must drain and back-fill a batch, got ' . wp_json_encode( TranslationStore::for_url( $canonical, 'es' ) )
);

// The notice still renders after the same request drained the backlog away.
ob_start();
$cron->render_cron_late_notice();
$notice_after = (string) ob_get_clean();
assert_true(
	false !== strpos( $notice_after, 'ask your web host' ),
	'The notice must still explain the late cron after the admin request drains the backlog'
);

// ---------------------------------------------------------------------------
// An overdue drain event with nothing left to push is not behind: the stale
// event is cleared and no notice renders.
// ---------------------------------------------------------------------------
wp_test_reset( connected_options() );
$sync = new TranslationStoreSync( 'translatewp', TRANSLATEWP_VERSION );
$cron = new CronFallback( 'translatewp', TRANSLATEWP_VERSION );
$GLOBALS['wp_test_scheduled'][ Indexer::DRAIN_HOOK ] = time() - 120;
assert_true( false === $cron->is_behind(), 'An overdue drain with an empty queue is not behind' );
assert_true( false === wp_next_scheduled( Indexer::DRAIN_HOOK ), 'The stale drain event is cleared' );
ob_start();
$cron->render_cron_late_notice();
assert_true( '' === (string) ob_get_clean(), 'No late notice renders when nothing waits' );

// ---------------------------------------------------------------------------
// A healthy site (events scheduled for the near future) is never kicked.
// ---------------------------------------------------------------------------
wp_test_reset( connected_options() );
$sync = new TranslationStoreSync( 'translatewp', TRANSLATEWP_VERSION );
$cron = new CronFallback( 'translatewp', TRANSLATEWP_VERSION );
$GLOBALS['wp_test_scheduled'][ Indexer::DRAIN_HOOK ] = time() + 45;
assert_true( false === $cron->is_behind(), 'A drain scheduled in the near future is not behind' );

// ---------------------------------------------------------------------------
// WP-Cron takes the back-fill event off the schedule while it runs it, so a
// back-fill running right now is not "no back-fill scheduled": the site is not
// reported late while the doing_cron lock is fresh, and is once it is not.
// ---------------------------------------------------------------------------
wp_test_reset( connected_options() );
$sync = new TranslationStoreSync( 'translatewp', TRANSLATEWP_VERSION );
$cron = new CronFallback( 'translatewp', TRANSLATEWP_VERSION );
TranslationStore::record_pending( $page_url, 0, 'es', 'en', [ [ 'hash' => str_repeat( 'c', 64 ), 'markerPayload' => '⟪item_0001⟫Opening hours' ] ] );
unset( $GLOBALS['wp_test_scheduled'][ Indexer::DRAIN_HOOK ], $GLOBALS['wp_test_scheduled'][ TranslationStoreSync::BACKFILL_HOOK ] );
assert_true( TranslationStore::has_pending_work(), 'The running-back-fill case needs segments waiting' );
assert_true( true === $cron->is_behind(), 'Segments waiting with no back-fill scheduled and no cron running read as late' );

set_transient( 'doing_cron', microtime( true ) );
assert_true( false === $cron->is_behind(), 'A back-fill that WP-Cron is running this moment is not late' );

set_transient( 'doing_cron', microtime( true ) - 61 );
assert_true( true === $cron->is_behind(), 'A cron lock older than the lock timeout no longer excuses the missing back-fill' );

delete_transient( 'doing_cron' );
assert_true( true === $cron->is_behind(), 'Once the cron run has ended and left nothing scheduled, the site reads as late again' );

set_transient( 'doing_cron', microtime( true ) );
$GLOBALS['wp_test_scheduled'][ TranslationStoreSync::BACKFILL_HOOK ] = time() - 120;
assert_true( true === $cron->is_behind(), 'A back-fill event that is overdue still reads as late while cron holds its lock' );
$GLOBALS['wp_test_caps'] = [ 'manage_options' ];
$_GET                    = [ 'page' => 'translatewp' ];
ob_start();
$cron->render_cron_late_notice();
assert_true( '' !== (string) ob_get_clean(), 'Control: the notice renders when the lock is fresh but an event is overdue' );
unset( $GLOBALS['wp_test_scheduled'][ TranslationStoreSync::BACKFILL_HOOK ] );
ob_start();
$cron->render_cron_late_notice();
assert_true( '' === (string) ob_get_clean(), 'The notice does not render while WP-Cron is running the back-fill' );
$_GET = [];

// ---------------------------------------------------------------------------
// A page request does not run a second back-fill beside the one WP-Cron is
// running, even when something else is overdue and the site reads as late. The
// lock is checked when the work runs, which for a deferred run is after the
// request that admitted it.
// ---------------------------------------------------------------------------
function backfill_runs(): int {
	return count( array_filter( $GLOBALS['wp_test_actions_fired'] ?? [], static fn( $event ) => TranslationStoreSync::BACKFILL_HOOK === ( $event['tag'] ?? '' ) ) );
}

wp_test_reset( connected_options() );
$sync = new TranslationStoreSync( 'translatewp', TRANSLATEWP_VERSION );
TranslationStore::record_pending( $page_url, 0, 'es', 'en', [ [ 'hash' => str_repeat( 'e', 64 ), 'markerPayload' => '⟪item_0001⟫Opening hours' ] ] );
unset( $GLOBALS['wp_test_scheduled'][ TranslationStoreSync::BACKFILL_HOOK ] );
set_transient( 'doing_cron', microtime( true ) );
$GLOBALS['wp_test_scheduled'][ ReadinessReconcile::HOOK ] = time() - 120;
$cron = new CronFallback( 'translatewp', TRANSLATEWP_VERSION, static function ( callable $work ): void { $work(); } );
assert_true( true === $cron->is_behind(), 'An overdue readiness event reads as late while cron holds its lock' );
$GLOBALS['wp_test_actions_fired'] = [];
$cron->maybe_run_on_front_end();
assert_true( 0 === backfill_runs(), 'A page request does not run the back-fill while cron holds its lock, ran ' . backfill_runs() . ' times' );
assert_true( [] !== array_filter( $GLOBALS['wp_test_actions_fired'] ?? [], static fn( $event ) => ReadinessReconcile::HOOK === ( $event['tag'] ?? '' ) ), 'while the overdue event it was kicked for is still run' );

// The lock ends: the next page request runs the back-fill.
delete_transient( 'doing_cron' );
delete_transient( CRON_FALLBACK_KICK_TRANSIENT );
$GLOBALS['wp_test_actions_fired'] = [];
$cron->maybe_run_on_front_end();
assert_true( 1 === backfill_runs(), 'With no cron running a page request runs the back-fill once, ran ' . backfill_runs() . ' times' );

// A run deferred until after the response checks the lock when it runs.
$GLOBALS['wp_test_scheduled'][ ReadinessReconcile::HOOK ] = time() - 120;
delete_transient( CRON_FALLBACK_KICK_TRANSIENT );
$deferred = [];
$cron     = new CronFallback( 'translatewp', TRANSLATEWP_VERSION, static function ( callable $work ) use ( &$deferred ): void { $deferred[] = $work; } );
$cron->maybe_run_on_front_end();
assert_true( 1 === count( $deferred ), 'The late site defers its run until after the response' );
set_transient( 'doing_cron', microtime( true ) );
$GLOBALS['wp_test_actions_fired'] = [];
foreach ( $deferred as $work ) {
	$work();
}
assert_true( 0 === backfill_runs(), 'A deferred run that finds cron holding its lock leaves the back-fill alone, ran ' . backfill_runs() . ' times' );

// The admin page load takes the same care.
delete_transient( CRON_FALLBACK_KICK_TRANSIENT );
$GLOBALS['wp_test_scheduled'][ ReadinessReconcile::HOOK ] = time() - 120;
$GLOBALS['wp_test_actions_fired'] = [];
$cron->maybe_run_in_admin();
assert_true( 0 === backfill_runs(), 'The admin page load does not run the back-fill beside cron either' );
delete_transient( 'doing_cron' );

if ( $failures > 0 ) {
	fwrite( STDERR, "CronFallbackTest: {$failures} assertion(s) failed\n" );
	exit( 1 );
}

echo "CronFallbackTest: all assertions passed\n";
