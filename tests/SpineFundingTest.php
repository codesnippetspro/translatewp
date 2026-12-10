<?php

declare(strict_types=1);

// The first translation of a spine page is not counted against the allowance. The service decides that; the site's part is
// to send its spine catalog with its languages, to tell the service when it holds a pushed spine page's translation
// unchanged (whatever kind of job carried it), and to keep spine work that the service hands back waiting on its own.

use TranslateWP\Components\DemandReads;
use TranslateWP\Components\EngineLock;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\Options;
use TranslateWP\Components\ReadinessBudget;
use TranslateWP\Components\SiteConnection;
use TranslateWP\Components\SiteLanguageSync;
use TranslateWP\Components\SpinePublication;
use TranslateWP\Components\TranslationFingerprint;
use TranslateWP\Components\TranslationStore;
use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\TranslationStoreSync;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! function_exists( 'get_post_modified_time' ) ) {
	function get_post_modified_time( $format = 'U', $gmt = false, $post = null ) {
		return $GLOBALS['wp_test_post_modified'][ (int) $post ] ?? 0;
	}
}

const SF_SITE    = '00000000-0000-4000-8000-000000000001';
const SF_JOB     = '00000000-0000-4000-8000-000000000099';
const SF_RECEIPT = '_twp_spine_receipt';
const SF_PAGE_URL = 'https://example.com/p7/';

/** The queue with a clock the test can move ahead, to let a hold run out. */
class SfQueue extends IndexQueue {
	public static int $ahead = 0;

	protected function now(): int {
		return time() + self::$ahead;
	}
}

$failures = 0;

function sf_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function sf_site( bool $lane = true ): IndexQueue {
	wp_test_reset( [ 'site' => [ 'id' => SF_SITE, 'token' => 'test-only', 'connection_status' => 'connected' ] ] );
	Options::update( 'languages.list', [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ], 'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ] ] );
	add_filter( 'translatewp_demand_reads', static fn(): bool => $lane );
	EngineLock::$clock                       = static fn(): int => time();
	$queue                                   = new SfQueue();
	DemandReads::$queue                      = $queue;
	$GLOBALS['wp_test_remote_posts']         = [];
	$GLOBALS['wp_test_remote_puts']          = [];
	$GLOBALS['wp_test_post_modified']        = [];
	$GLOBALS['wp_test_spine_catalog_refused'] = false;
	$GLOBALS['wp_test_spine_settled']        = true;
	$GLOBALS['wp_test_spine_outage']         = '';
	unset( $GLOBALS['wp_test_spine_response'] );

	return $queue;
}

/** A published page the store can keep translations under. */
function sf_page(): int {
	return (int) wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Seven' ] );
}

/** A catalog page pushed as ordinary warm-up whose translation is stored, so its receipt is ready to send: [ row id, page id ]. */
function sf_stored_catalog_page( IndexQueue $queue ): array {
	$page = sf_catalog_page();
	$id   = (int) $queue->enqueue_push( sf_row( $page, '', 'page', SF_PAGE_URL ) );
	sf_drain( $queue );
	TranslationStore::resolve_pending( SF_PAGE_URL, $page, 'fr', sf_lookup() );

	return [ $id, $page ];
}

/** A published page that is in the spine catalog the service holds. */
function sf_catalog_page(): int {
	$page = sf_page();
	SpinePublication::remember_catalog( [ [ 'key' => 'post:page:' . $page, 'pageUrl' => SF_PAGE_URL ] ] );

	return $page;
}

function sf_row( int $id, string $purpose = '', string $type = 'page', string $url = '' ): array {
	return [ 'object_type' => $type, 'object_id' => $id, 'url' => '' !== $url ? $url : 'https://example.com/p' . $id . '/', 'page_title' => 'Page ' . $id, 'language' => 'fr', 'priority' => 'spine' === $purpose ? -10000 : 100, 'purpose' => $purpose, 'payload' => wp_json_encode( [ [ 'groupId' => 'g' . $id, 'markerPayload' => '⟪item_0001⟫Distinct public text ' . $id, 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ] ) ];
}

/** Spine push rows for pages the site has read, so a page handed back can be queued again from its reading: page id => row id. */
function sf_spine_rows( IndexQueue $queue, array $pages ): array {
	$rows = [];
	foreach ( $pages as $page ) {
		$queue->enqueue_read( [ [ 'object_type' => 'post', 'object_id' => $page, 'url' => 'https://example.com/p' . $page . '/', 'page_title' => 'Page ' . $page, 'priority' => 1 ] ] );
		$claimed = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 1 );
		$queue->append_extraction( (int) $claimed[0]['id'], json_decode( sf_row( $page )['payload'], true ), true );
		$rows[ $page ] = (int) $queue->enqueue_push( array_merge( sf_row( $page, 'spine', 'post' ), [ 'priority' => -9041 + $page ] ) );
	}

	return $rows;
}

function sf_posts( string $path ): array {
	return array_values( array_filter( $GLOBALS['wp_test_remote_posts'], static fn( array $r ): bool => $path === $r['path'] ) );
}

function sf_waiting( IndexQueue $queue ): int {
	return (int) array_sum( array_column( $queue->counts(), 'waiting_push' ) );
}

function sf_drain( IndexQueue $queue ): array {
	return ( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
}

/** The translations the service would hold for everything pushed so far: each pushed payload, marked as translated. */
function sf_lookup(): callable {
	$translated = [];
	foreach ( $GLOBALS['wp_test_remote_posts'] as $request ) {
		foreach ( $request['body']['items'] ?? [] as $item ) {
			$translated[ (string) ( $item['cache']['hash'] ?? '' ) ] = $item['markerPayload'] . ' (fr)';
		}
	}

	return static fn( string $locale, array $hashes ): array => array_intersect_key( $translated, array_flip( $hashes ) );
}

function sf_pause(): array {
	return [ 'response' => [ 'code' => 429 ], 'body' => wp_json_encode( [ 'error' => 'Background translation is paused by TranslateWP.', 'code' => 'background_deferred', 'cause' => 'operator_pause', 'retryAfterSeconds' => 900 ] ) ];
}

// --- A spine job the service will not take now waits on its own: background and ordinary work go on, and the reason is kept ---
$queue = sf_site();
$spine = [ (int) $queue->enqueue_push( sf_row( 1, 'spine' ) ), (int) $queue->enqueue_push( sf_row( 2, 'spine' ) ) ];
$other = [ (int) $queue->enqueue_push( sf_row( 3, 'background_refresh' ) ), (int) $queue->enqueue_push( sf_row( 4 ) ) ];
$GLOBALS['wp_test_translation_job_responses'] = [ sf_pause() ];
$result = sf_drain( $queue );
$hold   = $queue->spine_hold();
sf_check( 2 === $result['deferred'] && 2 === $result['processed'] && 0 === $result['failed'], 'the two spine rows are handed back and the other two are pushed: ' . wp_json_encode( $result ) );
sf_check( $hold['until'] > time() + 800 && 'operator_pause' === $hold['reason'], 'spine work is held for the time and the reason the service gave, got ' . wp_json_encode( $hold ) );
sf_check( ! $queue->background_held(), 'background work is not held by a hold on spine work' );
sf_check( 2 === sf_waiting( $queue ) && 'pending' === get_post_meta( $spine[0], '_twp_status', true ) && 0 === (int) get_post_meta( $spine[0], '_twp_attempts', true ), 'the spine rows wait, uncharged' );
sf_check( 'done' === get_post_meta( $other[0], '_twp_status', true ) && 'done' === get_post_meta( $other[1], '_twp_status', true ), 'the background and the ordinary row are done' );
$GLOBALS['wp_test_remote_posts'] = [];
sf_drain( $queue );
sf_check( [] === $GLOBALS['wp_test_remote_posts'], 'while spine work is held a drain asks the service nothing' );
update_option( IndexQueue::SPINE_HOLD_OPTION, [ 'until' => time() - 5, 'reason' => 'operator_pause' ], false );
$result = sf_drain( $queue );
$jobs   = sf_posts( '/v1/translation/jobs' );
sf_check( 2 === $result['processed'] && 1 === count( $jobs ) && 'spine' === ( $jobs[0]['body']['purpose'] ?? '' ), 'when the hold is over the spine rows go, as spine work: ' . wp_json_encode( $result ) );
sf_check( 0 === $queue->spine_hold()['until'] && '' === $queue->spine_hold()['reason'], 'and nothing is held any more' );

// --- The spine hold is a due time: the engine names its end and the drain is planned for it ---
$queue = sf_site();
$id    = (int) $queue->enqueue_push( sf_row( 6, 'spine' ) );
$GLOBALS['wp_test_translation_job_responses'] = [ [ 'response' => [ 'code' => 429 ], 'body' => wp_json_encode( [ 'error' => 'Held', 'code' => 'background_deferred', 'cause' => 'operator_pause', 'retryAfterSeconds' => 900 ] ) ] ];
$GLOBALS['wp_test_scheduled']                 = [];
sf_drain( $queue );
$until = $queue->spine_hold()['until'];
sf_check( $until > time() + 800 && 'pending' === get_post_meta( $id, '_twp_status', true ), 'the refused spine row waits under the spine hold' );
sf_check( $until === $queue->next_push_due() && $until >= (int) wp_next_scheduled( Indexer::DRAIN_HOOK ), 'the end of the spine hold is when the waiting spine work is due, and a drain is planned for it at the latest' );
$step = \TranslateWP\Components\EngineStep::run();
sf_check( 'more' === $step['state'] && $until === ( $step['nextDue'] ?? 0 ), 'the step does not say done while spine work waits, got ' . wp_json_encode( $step ) );

// --- A spine hold the service sets in the middle of a drain stops that drain's other spine groups ---
$queue = sf_site();
Options::update( 'languages.list', Options::get( 'languages.list' ) + [ 'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ] ] );
$rows = [ (int) $queue->enqueue_push( sf_row( 8, 'spine' ) ), (int) $queue->enqueue_push( array_merge( sf_row( 8, 'spine' ), [ 'language' => 'de' ] ) ) ];
$GLOBALS['wp_test_translation_job_responses'] = [ [ 'response' => [ 'code' => 429 ], 'body' => wp_json_encode( [ 'error' => 'Held', 'code' => 'background_deferred', 'cause' => 'operator_pause', 'retryAfterSeconds' => 900 ] ) ] ];
$result = sf_drain( $queue );
sf_check( 1 === count( sf_posts( '/v1/translation/jobs' ) ) && 2 === $result['deferred'] && 'pending' === get_post_meta( $rows[1], '_twp_status', true ) && '0' === (string) get_post_meta( $rows[1], '_twp_attempts', true ), 'after the first spine job is refused, the second language is not asked for: ' . wp_json_encode( $result ) );

// --- A visitor who takes over a row that waits after a failed push does not cut its wait short ---
$queue = sf_site( false );
$row   = sf_row( 9, 'background_refresh' );
$id    = (int) $queue->enqueue_push( $row );
$GLOBALS['wp_test_translation_job_responses'] = [ [ 'response' => [ 'code' => 500 ], 'body' => wp_json_encode( [ 'error' => 'Internal' ] ) ] ];
sf_drain( $queue );
$wait = $queue->row_hold( $id );
$queue->enqueue_miss_page( array_merge( $row, [ 'purpose' => '' ] ), json_decode( $row['payload'], true ) );
sf_check( IndexQueue::RETRY_REASON === $wait['reason'] && '' === get_post_meta( $id, '_twp_purpose', true ) && $wait === $queue->row_hold( $id ), 'the row is the visitor\'s now and still waits out its retry' );

// --- A hold on background work does not hold spine work ---
$queue = sf_site();
$queue->hold_background( time() + 3600 );
$id = (int) $queue->enqueue_push( sf_row( 5, 'spine' ) );
sf_check( 1 === sf_drain( $queue )['processed'] && 'done' === get_post_meta( $id, '_twp_status', true ), 'a spine row is pushed while background work is held' );

// --- Where the service runs no spine lane for the site, the spine pages go as ordinary jobs ---
foreach ( [ [ 403, 'background_not_enabled' ], [ 400, 'validation_error' ] ] as [ $status, $code ] ) {
	$queue = sf_site();
	$id    = (int) $queue->enqueue_push( sf_row( 6, 'spine' ) );
	$GLOBALS['wp_test_translation_job_responses'] = [ [ 'response' => [ 'code' => $status ], 'body' => wp_json_encode( [ 'error' => 'refused', 'code' => $code ] ) ] ];
	$result = sf_drain( $queue );
	$jobs   = sf_posts( '/v1/translation/jobs' );
	sf_check( 2 === count( $jobs ) && 'spine' === ( $jobs[0]['body']['purpose'] ?? '' ) && ! isset( $jobs[1]['body']['purpose'] ), "after a $status the job is opened again without the spine label" );
	sf_check( 1 === $result['processed'] && 0 === $result['failed'] && 'done' === get_post_meta( $id, '_twp_status', true ), "and the page is pushed, not failed ($status): " . wp_json_encode( $result ) );
	sf_check( 0 === $queue->spine_hold()['until'], "nothing is held ($status)" );
}

// --- A finished job that handed spine pages back for a reason of the whole lane: they stay spine work and the lane waits ---
$queue   = sf_site();
$id      = (int) $queue->enqueue_push( sf_row( 7, 'spine' ) );
$indexer = new Indexer( '', '', $queue, null, false );
$indexer->drain_tick( 8.0 );
$GLOBALS['wp_test_job_states'][ SF_JOB ]   = 'done';
$GLOBALS['wp_test_job_failures'][ SF_JOB ] = [ 'code' => 'background_deferred', 'reason' => 'spine_ledger_unavailable', 'retryAfterSeconds' => 300, 'pages' => [ [ 'pageUrl' => 'https://example.com/p7', 'reason' => 'spine_ledger_unavailable', 'retryAfterSeconds' => 300 ] ] ];
$indexer->poll_remembered_jobs( new ReadinessBudget() );
$hold = $queue->spine_hold();
sf_check( 'pending' === get_post_meta( $id, '_twp_status', true ) && 'spine' === get_post_meta( $id, '_twp_purpose', true ), 'the handed-back page is pending again and is still spine work' );
sf_check( $hold['until'] > time() + 200 && $hold['until'] <= time() + 300 && 'spine_ledger_unavailable' === $hold['reason'], 'spine work waits for the time and the reason the job reported, got ' . wp_json_encode( $hold ) );
sf_check( ! $queue->background_held() && 0 === $queue->row_hold( $id )['until'], 'background work is not held for it, and the row needs no hold of its own' );

// --- A wait that belongs to one page holds that page alone: the job's translated page stays done, other spine work goes on ---
$queue = sf_site();
$rows  = sf_spine_rows( $queue, [ 41, 42, 43 ] );
$indexer = new Indexer( '', '', $queue, null, false );
$result  = $indexer->drain_tick( 8.0 );
sf_check( 3 === $result['processed'], 'the three spine pages are pushed in one job: ' . wp_json_encode( $result ) );
$GLOBALS['wp_test_job_states'][ SF_JOB ]   = 'done';
$GLOBALS['wp_test_job_failures'][ SF_JOB ] = [
	'code'              => 'background_deferred',
	'reason'            => 'allowance_hold',
	'retryAfterSeconds' => 10800,
	'pages'             => [
		[ 'pageUrl' => 'https://example.com/p42', 'reason' => 'allowance_hold', 'retryAfterSeconds' => 10800 ],
		[ 'pageUrl' => 'https://example.com/p43', 'reason' => 'spine_claim_busy', 'retryAfterSeconds' => 300 ],
	],
];
$GLOBALS['wp_test_scheduled'] = [];
$indexer->poll_remembered_jobs( new ReadinessBudget() );
$allowance = $queue->row_hold( $rows[42] );
$busy      = $queue->row_hold( $rows[43] );
sf_check( $busy['until'] === wp_next_scheduled( Indexer::DRAIN_HOOK ), 'a drain is planned for the end of the shortest page wait' );
sf_check( 'done' === get_post_meta( $rows[41], '_twp_status', true ), 'the page the job translated stays done' );
sf_check( 'pending' === get_post_meta( $rows[42], '_twp_status', true ) && 'allowance_hold' === $allowance['reason'] && $allowance['until'] > time() + 10700, 'the page that waits for the allowance is held for it until the time named, got ' . wp_json_encode( $allowance ) );
sf_check( 'spine_claim_busy' === $busy['reason'] && $busy['until'] > time() + 200 && $busy['until'] <= time() + 300, 'the page another site works on has its own reason and time, got ' . wp_json_encode( $busy ) );
sf_check( -8999 === (int) get_post_meta( $rows[42], '_twp_priority', true ) && -8998 === (int) get_post_meta( $rows[43], '_twp_priority', true ), 'a held page keeps its place in the line and does not move to the front' );
sf_check( 0 === $queue->spine_hold()['until'] && ! $queue->background_held(), 'neither the spine lane nor background work is held for one page' );
sf_check( 2 === sf_waiting( $queue ) && ! $queue->has_pending_spine(), 'the two pages count as waiting and do not call for another drain' );

$other                           = sf_spine_rows( $queue, [ 44 ] );
$GLOBALS['wp_test_remote_posts'] = [];
$result                          = $indexer->drain_tick( 8.0 );
sf_check( 1 === $result['processed'] && 'done' === get_post_meta( $other[44], '_twp_status', true ), 'another spine page is pushed while those two wait: ' . wp_json_encode( $result ) );
sf_check( 'pending' === get_post_meta( $rows[42], '_twp_status', true ) && 'pending' === get_post_meta( $rows[43], '_twp_status', true ), 'and the held pages are not sent with it' );
sf_check( [] === $queue->claim_rows( [ $rows[42] ] ), 'a held page cannot be claimed by name either' );

SfQueue::$ahead = 301;
$result         = $indexer->drain_tick( 8.0 );
sf_check( 1 === $result['processed'] && 'done' === get_post_meta( $rows[43], '_twp_status', true ) && 'pending' === get_post_meta( $rows[42], '_twp_status', true ), 'when its time comes the page is pushed again by the next drain, nothing else needed; the longer wait still holds: ' . wp_json_encode( $result ) );
SfQueue::$ahead = 10801;
sf_check( 0 === sf_waiting( $queue ), 'a page whose time has come counts as work to do, so a drain is planned for it' );
$result = $indexer->drain_tick( 8.0 );
sf_check( 1 === $result['processed'] && 'done' === get_post_meta( $rows[42], '_twp_status', true ) && '' === get_post_meta( $rows[42], '_twp_held_until', true ), 'and the last page follows when the allowance wait is over' );
SfQueue::$ahead = 0;

// --- A service that names the reason but not the pages: the job's pages wait one by one, the lane does not ---
$queue   = sf_site();
$rows    = sf_spine_rows( $queue, [ 51 ] );
$indexer = new Indexer( '', '', $queue, null, false );
$indexer->drain_tick( 8.0 );
$GLOBALS['wp_test_job_states'][ SF_JOB ]   = 'done';
$GLOBALS['wp_test_job_failures'][ SF_JOB ] = [ 'code' => 'background_deferred', 'reason' => 'allowance_hold', 'retryAfterSeconds' => 10800 ];
$indexer->poll_remembered_jobs( new ReadinessBudget() );
$other  = sf_spine_rows( $queue, [ 52 ] );
$result = $indexer->drain_tick( 8.0 );
sf_check( 0 === $queue->spine_hold()['until'] && 'allowance_hold' === $queue->row_hold( $rows[51] )['reason'], 'the page waits on its own' );
sf_check( 1 === $result['processed'] && 'done' === get_post_meta( $other[52], '_twp_status', true ), 'and a page that is still free to go is pushed: ' . wp_json_encode( $result ) );

// --- The catalog goes with the languages and is kept only when the service took it ---
sf_site();
SiteLanguageSync::sync_active_languages();
$put = $GLOBALS['wp_test_remote_puts'][0]['body'] ?? [];
sf_check( 1 === count( $GLOBALS['wp_test_remote_puts'] ) && [ 'en', 'fr' ] === ( $put['languages'] ?? null ) && is_array( $put['spineSources'] ?? null ) && [] !== $put['spineSources'], 'the languages are sent with the spine catalog: ' . wp_json_encode( $put ) );
$home = $put['spineSources'][0] ?? [];
sf_check( 'route:' . hash( 'sha256', '/' ) === ( $home['key'] ?? '' ) && 'https://example.com/' === ( $home['pageUrl'] ?? '' ), 'a site with no static front page lists its home page first: ' . wp_json_encode( $home ) );
sf_check( $home['key'] === SpinePublication::source_key( 'https://example.com/?lang=fr' ) && '' === SpinePublication::source_key( 'https://example.com/deep/' ), 'the kept catalog names the source of a page by its address, in any language' );

sf_site();
SpinePublication::remember_catalog( [ [ 'key' => 'post:page:7', 'pageUrl' => SF_PAGE_URL ] ] );
$GLOBALS['wp_test_spine_catalog_refused'] = true;
sf_check( SiteLanguageSync::sync_active_languages(), 'a service that takes no catalog still gets the languages' );
$puts = $GLOBALS['wp_test_remote_puts'];
sf_check( 2 === count( $puts ) && isset( $puts[0]['body']['spineSources'] ) && [ 'languages' => [ 'en', 'fr' ] ] === $puts[1]['body'], 'the languages are sent again, alone: ' . wp_json_encode( array_column( $puts, 'body' ) ) );
sf_check( '' === SpinePublication::source_key( 'https://example.com/p7/' ), 'and no catalog is kept, so no receipt is sent for one the service never stored' );

// --- The receipt: any job on the service's own model that pushed a catalog page gets one; it is sent only once the page is stored ---
$queue = sf_site( false );
new TranslationStoreSync( 'translatewp', '1.0' );
$page       = sf_catalog_page();
$in_catalog = (int) $queue->enqueue_push( sf_row( $page, '', 'page', SF_PAGE_URL ) );
$outside    = (int) $queue->enqueue_push( sf_row( sf_page() ) );
sf_drain( $queue );
$receipt = get_post_meta( $in_catalog, SF_RECEIPT, true );
sf_check( is_array( $receipt ) && SF_JOB === $receipt['job_id'] && 'post:page:' . $page === $receipt['key'] && 'fr' === $receipt['locale'] && [] !== $receipt['hashes'], 'an ordinary warm-up push of a catalog page keeps a receipt: ' . wp_json_encode( $receipt ) );
sf_check( '' === get_post_meta( $outside, SF_RECEIPT, true ), 'a page outside the catalog keeps none' );
sf_check( SpinePublication::report() > 0 && [] === sf_posts( '/v1/site/spine-publication' ) && is_array( get_post_meta( $in_catalog, SF_RECEIPT, true ) ), 'nothing is reported while the translation is not stored here, and the receipt waits' );
TranslationStore::resolve_pending( SF_PAGE_URL, $page, 'fr', sf_lookup() );
SpinePublication::report();
$sent = sf_posts( '/v1/site/spine-publication' );
sf_check( 1 === count( $sent ) && [ 'jobId' => SF_JOB, 'sourceKey' => 'post:page:' . $page, 'language' => 'fr' ] === $sent[0]['body'], 'once every pushed segment is stored the receipt is sent: ' . wp_json_encode( $sent ) );
sf_check( '' === get_post_meta( $in_catalog, SF_RECEIPT, true ) && 0 === SpinePublication::report(), 'a settled receipt is forgotten' );

// --- A visitor's page gets its receipt by its address ---
$queue = sf_site( false );
new TranslationStoreSync( 'translatewp', '1.0' );
$page = sf_catalog_page();
$miss = sf_row( 123456789, '', 'miss' );
$miss['url'] = 'https://example.com/p7';
$items       = json_decode( $miss['payload'], true );
$items[0]['cache'] = [ 'siteId' => SF_SITE, 'hash' => str_repeat( 'a', 64 ) ];
$miss_id     = (int) $queue->enqueue_miss_page( $miss, $items );
sf_drain( $queue );
$receipt = get_post_meta( $miss_id, SF_RECEIPT, true );
sf_check( is_array( $receipt ) && 'post:page:' . $page === $receipt['key'] && 0 === $receipt['store_id'], 'a visitor row for a catalog page keeps a receipt for that page: ' . wp_json_encode( $receipt ) );
TranslationStore::resolve_pending( 'https://example.com/p7', 0, 'fr', sf_lookup() );
SpinePublication::report();
sf_check( 1 === count( sf_posts( '/v1/site/spine-publication' ) ), 'and it is sent when the visitor\'s segments are stored' );

// --- No receipt for work on the site's own key or for a forced retranslation ---
$queue = sf_site( false );
new TranslationStoreSync( 'translatewp', '1.0' );
$page    = sf_catalog_page();
$own_key = static fn( array $body ): array => $body + [ 'byok' => [ [ 'provider' => 'openai', 'modelId' => 'gpt-5-mini', 'apiKey' => 'sk-test' ] ] ];
add_filter( 'translatewp_translation_batch_request_body', $own_key );
$id = (int) $queue->enqueue_push( sf_row( $page, '', 'page', SF_PAGE_URL ) );
sf_drain( $queue );
sf_check( 'done' === get_post_meta( $id, '_twp_status', true ) && '' === get_post_meta( $id, SF_RECEIPT, true ), 'a push on the site\'s own key keeps no receipt' );
remove_filter( 'translatewp_translation_batch_request_body', $own_key );

// --- A receipt is dropped, unsent, when the page changed or the language is gone ---
foreach ( [ 'edited', 'language removed' ] as $case ) {
	$queue = sf_site( false );
	new TranslationStoreSync( 'translatewp', '1.0' );
	$page = sf_catalog_page();
	$id   = (int) $queue->enqueue_push( sf_row( $page, '', 'page', SF_PAGE_URL ) );
	sf_drain( $queue );
	TranslationStore::resolve_pending( SF_PAGE_URL, $page, 'fr', sf_lookup() );
	if ( 'edited' === $case ) {
		$GLOBALS['wp_test_post_modified'][ $page ] = time() + 60;
	} else {
		Options::update( 'languages.list', [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ] ] );
	}
	sf_check( is_array( get_post_meta( $id, SF_RECEIPT, true ) ), "a receipt was kept ($case)" );
	SpinePublication::report();
	sf_check( [] === sf_posts( '/v1/site/spine-publication' ) && '' === get_post_meta( $id, SF_RECEIPT, true ), "the receipt is dropped without being sent ($case)" );
}

// --- Only an answer ends a receipt: a refusal ends it, a request that fails or a ledger that cannot be read does not ---
$queue = sf_site( false );
new TranslationStoreSync( 'translatewp', '1.0' );
[ $id ] = sf_stored_catalog_page( $queue );
$GLOBALS['wp_test_spine_settled'] = false;
SpinePublication::report();
SpinePublication::report();
sf_check( 1 === count( sf_posts( '/v1/site/spine-publication' ) ) && '' === get_post_meta( $id, SF_RECEIPT, true ), 'a receipt the service refuses is answered and is not sent again' );

$queue = sf_site( false );
new TranslationStoreSync( 'translatewp', '1.0' );
[ $id ] = sf_stored_catalog_page( $queue );
$GLOBALS['wp_test_spine_outage'] = 'unreadable';
SpinePublication::report();
SpinePublication::report();
sf_check( 1 === count( sf_posts( '/v1/site/spine-publication' ) ) && '' === get_post_meta( $id, SF_RECEIPT, true ), 'nor is a receipt the service says it cannot read' );

foreach ( [ 'transport', 'ledger' ] as $outage ) {
	$queue = sf_site( false );
	new TranslationStoreSync( 'translatewp', '1.0' );
	[ $id, $page ]                    = sf_stored_catalog_page( $queue );
	$GLOBALS['wp_test_spine_outage'] = $outage;
	for ( $look = 0; $look < 5; $look++ ) {
		SpinePublication::report();
	}
	sf_check( 5 === count( sf_posts( '/v1/site/spine-publication' ) ) && is_array( get_post_meta( $id, SF_RECEIPT, true ) ), "five failed requests do not lose the receipt ($outage)" );
	for ( $look = 0; $look < 20; $look++ ) {
		$next = SpinePublication::report();
	}
	$due = (int) get_post_meta( $id, '_twp_spine_receipt_due', true );
	sf_check( 6 === count( sf_posts( '/v1/site/spine-publication' ) ) && is_array( get_post_meta( $id, SF_RECEIPT, true ) ), "after the first looks it is still kept, and is no longer sent on every pass ($outage): " . count( sf_posts( '/v1/site/spine-publication' ) ) );
	sf_check( $due >= time() + 290 && $due <= time() + 300 && $next >= 290 && $next <= 300, "its next look is five minutes away and the next pass is planned for then ($outage), got " . ( $due - time() ) . ' and ' . $next );
	update_post_meta( $id, '_twp_spine_receipt_due', time() - 1 );
	SpinePublication::report();
	$due = (int) get_post_meta( $id, '_twp_spine_receipt_due', true );
	sf_check( 7 === count( sf_posts( '/v1/site/spine-publication' ) ) && $due >= time() + 590 && $due <= time() + 600, "each failed look doubles the wait ($outage), got " . ( $due - time() ) );
	update_post_meta( $id, '_twp_spine_receipt', array_replace( get_post_meta( $id, SF_RECEIPT, true ), [ 'attempts' => 400 ] ) );
	update_post_meta( $id, '_twp_spine_receipt_due', time() - 1 );
	SpinePublication::report();
	$due = (int) get_post_meta( $id, '_twp_spine_receipt_due', true );
	sf_check( is_array( get_post_meta( $id, SF_RECEIPT, true ) ) && $due > time() + 21000 && $due <= time() + 21600, "however often it failed it is kept, and looked at every six hours at the least ($outage)" );
	$GLOBALS['wp_test_spine_outage'] = '';
	update_post_meta( $id, '_twp_spine_receipt_due', time() - 1 );
	$next = SpinePublication::report();
	$sent = sf_posts( '/v1/site/spine-publication' );
	sf_check( 9 === count( $sent ) && [ 'jobId' => SF_JOB, 'sourceKey' => 'post:page:' . $page, 'language' => 'fr' ] === end( $sent )['body'] && '' === get_post_meta( $id, SF_RECEIPT, true ) && 0 === $next, "when the service answers again the receipt is sent and settled ($outage)" );
}

// --- An answer that does not say settled or refused in the service's own terms is no answer: the receipt stays owed ---
$not_answers = [
	'an empty success'                     => [ 200, '{}' ],
	'a page that is not the service'       => [ 200, '<html>Temporary service interruption</html>' ],
	'a success with a settled that is not yes or no' => [ 200, '{"settled":"true"}' ],
	'a success with no settled at all'     => [ 200, '{"ok":true}' ],
	'a refusal that is not the service\'s' => [ 400, '<html>Bad Request</html>' ],
	'a refusal with another code'          => [ 400, '{"error":"Bad","code":"something_else"}' ],
	'a server error'                       => [ 500, '{"error":"Internal"}' ],
];
foreach ( $not_answers as $what => $response ) {
	$queue = sf_site( false );
	new TranslationStoreSync( 'translatewp', '1.0' );
	[ $id, $page ]                     = sf_stored_catalog_page( $queue );
	$GLOBALS['wp_test_spine_response'] = $response;
	SpinePublication::report();
	sf_check( is_array( get_post_meta( $id, SF_RECEIPT, true ) ) && 1 === ( get_post_meta( $id, SF_RECEIPT, true )['attempts'] ?? 0 ), "the receipt is kept after $what" );
	unset( $GLOBALS['wp_test_spine_response'] );
	SpinePublication::report();
	$sent = sf_posts( '/v1/site/spine-publication' );
	sf_check( 2 === count( $sent ) && '' === get_post_meta( $id, SF_RECEIPT, true ), "and is sent again and settled when the service answers ($what)" );
}

// --- A receipt whose translation can no longer arrive is not kept for ever ---
$queue = sf_site( false );
new TranslationStoreSync( 'translatewp', '1.0' );
$page = sf_catalog_page();
$id   = (int) $queue->enqueue_push( sf_row( $page, '', 'page', SF_PAGE_URL ) );
sf_drain( $queue );
TranslationStore::drop_pending( SF_PAGE_URL, $page, 'fr' );
SpinePublication::report();
sf_check( [] === sf_posts( '/v1/site/spine-publication' ) && '' === get_post_meta( $id, SF_RECEIPT, true ) && '' === get_post_meta( $id, '_twp_spine_receipt_due', true ), 'when the pushed segments are given up the receipt goes with them, unsent' );

// --- Two jobs that pushed the same page can each prove what they pushed; a pair changed since proves nothing ---
sf_site( false );
$url   = 'https://example.com/p9/';
$by_address = 0;
$one   = [ 'hash' => str_repeat( '1', 64 ), 'markerPayload' => '⟪item_0001⟫First paragraph', 'kind' => 'text-flow' ];
$two   = [ 'hash' => str_repeat( '2', 64 ), 'markerPayload' => '⟪item_0001⟫Second paragraph', 'kind' => 'text-flow' ];
$known = [ $one['hash'] => '⟪item_0001⟫Premier paragraphe', $two['hash'] => '⟪item_0001⟫Deuxième paragraphe' ];
$state = static fn( string $job, array $segments ): string => TranslationStore::spine_state( $url, $by_address, 'fr', $job, array_column( $segments, 'hash' ) );
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $one ], 'job-visitor' );
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $one, $two ], 'job-spine' );
sf_check( 'waiting' === $state( 'job-spine', [ $one, $two ] ), 'nothing is proven before the translations are stored' );
TranslationStore::resolve_pending( $url, $by_address, 'fr', static fn( string $locale, array $hashes ): array => array_intersect_key( $known, array_flip( $hashes ) ) );
sf_check( 'applied' === $state( 'job-visitor', [ $one ] ), 'the first job proves its segment' );
sf_check( 'applied' === $state( 'job-spine', [ $one, $two ] ), 'the second job proves both of its segments' );
sf_check( 'gone' === $state( 'job-visitor', [ $one, $two ] ) && 'gone' === $state( 'job-other', [ $one ] ), 'a job proves only what it pushed' );
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $two ], 'job-spine' );
sf_check( 'waiting' === $state( 'job-spine', [ $one, $two ] ), 'a job that pushes again keeps what it already proved and waits for the rest' );
TranslationStore::resolve_pending( $url, $by_address, 'fr', static fn(): array => [ $two['hash'] => $known[ $two['hash'] ] ] );
sf_check( 'applied' === $state( 'job-spine', [ $one, $two ] ), 'and proves it all when that arrives' );
TranslationStore::forget_spine( $url, $by_address, 'fr', 'job-visitor' );
sf_check( 'gone' === $state( 'job-visitor', [ $one ] ) && 'applied' === $state( 'job-spine', [ $one, $two ] ), 'forgetting one job leaves the other\'s proof' );
$same_text = [ 'hash' => str_repeat( '3', 64 ), 'markerPayload' => $one['markerPayload'], 'kind' => 'attribute' ];
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $same_text ] );
TranslationStore::resolve_pending( $url, $by_address, 'fr', static fn(): array => [ $same_text['hash'] => '⟪item_0001⟫Autre texte' ] );
sf_check( 'gone' === $state( 'job-spine', [ $one, $two ] ), 'when the stored translation of a pushed text is replaced by other work, the push is no longer proven' );

// --- A page with more segments than the store keeps waiting for is still stored and proven whole; older waiting segments give way ---
sf_site( false );
$earlier = [ 'hash' => str_repeat( 'e', 64 ), 'markerPayload' => '⟪item_0001⟫An earlier page text', 'kind' => 'text-flow' ];
$large   = [];
$answers = [];
for ( $index = 0; $index < 130; $index++ ) {
	$hash             = hash( 'sha256', 'large-' . $index );
	$large[]          = [ 'hash' => $hash, 'markerPayload' => '⟪item_0001⟫Paragraph number ' . $index, 'kind' => 'text-flow' ];
	$answers[ $hash ] = '⟪item_0001⟫Paragraphe ' . $index;
}
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $earlier ], 'job-earlier' );
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', $large, 'job-large' );
sf_check( 'gone' === $state( 'job-earlier', [ $earlier ] ) && 'waiting' === $state( 'job-large', $large ), 'the earlier push gives way and the large page waits for all of its own segments' );
TranslationStore::resolve_pending( $url, $by_address, 'fr', static fn( string $locale, array $hashes ): array => array_intersect_key( $answers, array_flip( $hashes ) ) );
sf_check( 'applied' === $state( 'job-large', $large ) && 130 === count( TranslationStore::for_url( $url, 'fr' ) ), 'and proves them all once they are stored' );

// --- A result that arrives after the same text was asked for again does not replace what the later request stores ---
sf_site( false );
$old   = [ 'hash' => str_repeat( '4', 64 ), 'markerPayload' => '⟪item_0001⟫Opening hours⟪item_0002⟫Closed on Monday', 'kind' => 'text-flow' ];
$fresh = [ 'hash' => str_repeat( '5', 64 ), 'markerPayload' => '⟪item_0001⟫Opening hours', 'kind' => 'text-flow' ];
$late  = static fn(): array => [ $old['hash'] => '⟪item_0001⟫Horaires (ancien)⟪item_0002⟫Fermé le lundi' ];
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ [ 'hash' => str_repeat( '6', 64 ), 'markerPayload' => '⟪item_0001⟫Opening hours' ] ] );
TranslationStore::resolve_pending( $url, $by_address, 'fr', static fn(): array => [ str_repeat( '6', 64 ) => '⟪item_0001⟫Horaires' ] );
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $old ], 'job-old' );
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $fresh ], 'job-fresh' );
TranslationStore::resolve_pending( $url, $by_address, 'fr', $late );
$map = TranslationStore::for_url( $url, 'fr' );
sf_check( 'Horaires' === ( $map['Opening hours'] ?? '' ), 'the late result does not replace the last good translation while the later request is still out, got ' . wp_json_encode( $map ) );
sf_check( 'Fermé le lundi' === ( $map['Closed on Monday'] ?? '' ), 'the text nobody asked for again is still stored from it' );
sf_check( 'gone' === $state( 'job-old', [ $old ] ), 'and the old job cannot prove a page it did not bring in full' );
TranslationStore::resolve_pending( $url, $by_address, 'fr', static fn(): array => [ $fresh['hash'] => '⟪item_0001⟫Horaires d\'ouverture' ] );
sf_check( 'Horaires d\'ouverture' === ( TranslationStore::for_url( $url, 'fr' )['Opening hours'] ?? '' ) && 'applied' === $state( 'job-fresh', [ $fresh ] ), 'the later request stores its translation and proves it' );

sf_site( false );
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $old ], 'job-old' );
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $fresh ], 'job-fresh' );
TranslationStore::resolve_pending( $url, $by_address, 'fr', static fn(): array => [ $fresh['hash'] => '⟪item_0001⟫Horaires d\'ouverture' ] );
TranslationStore::resolve_pending( $url, $by_address, 'fr', $late );
sf_check( 'Horaires d\'ouverture' === ( TranslationStore::for_url( $url, 'fr' )['Opening hours'] ?? '' ), 'nor does it replace the later translation once that is stored' );

sf_site( false );
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $old ] );
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $fresh ] );
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $old ] );
TranslationStore::resolve_pending( $url, $by_address, 'fr', static fn(): array => [ $fresh['hash'] => '⟪item_0001⟫Horaires d\'ouverture' ] + $late() );
sf_check( 'Horaires (ancien)' === ( TranslationStore::for_url( $url, 'fr' )['Opening hours'] ?? '' ), 'a hash asked for again while it is still awaited is the current request again: its result is stored and the one in between is not, got ' . wp_json_encode( TranslationStore::for_url( $url, 'fr' ) ) );

// --- The same text in two places of one push: one request, and the job proves the page with either translation ---
sf_site( false );
$button = [ 'hash' => str_repeat( '7', 64 ), 'markerPayload' => '⟪item_0001⟫Read more', 'kind' => 'text-flow' ];
$link   = [ 'hash' => str_repeat( '8', 64 ), 'markerPayload' => '⟪item_0001⟫Read more', 'kind' => 'attribute' ];
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $button, $link ], 'job-spine' );
TranslationStore::resolve_pending( $url, $by_address, 'fr', static fn(): array => [ $button['hash'] => '⟪item_0001⟫Lire la suite', $link['hash'] => '⟪item_0001⟫En savoir plus' ] );
sf_check( 'applied' === $state( 'job-spine', [ $button, $link ] ), 'two results for one text in one push do not undo each other\'s proof' );

// --- A page with an address wording: the wording is kept in the address store and proven there ---
$queue = sf_site( false );
new TranslationStoreSync( 'translatewp', '1.0' );
$page    = sf_catalog_page();
$row     = sf_row( $page, '', 'page', SF_PAGE_URL );
$items   = json_decode( $row['payload'], true );
$items[] = [ 'groupId' => 'address', 'markerPayload' => '⟪item_0001⟫Seven', 'contextKey' => 'address', 'contextKind' => TranslationFingerprint::CONTEXT_KIND_ADDRESS ];
$id      = (int) $queue->enqueue_push( array_merge( $row, [ 'payload' => wp_json_encode( $items ) ] ) );
sf_drain( $queue );
$receipt = get_post_meta( $id, SF_RECEIPT, true );
TranslationStore::resolve_pending( SF_PAGE_URL, $page, 'fr', sf_lookup() );
sf_check( 'Seven (fr)' === TranslationStore::translated_address( '', 'Seven', SF_PAGE_URL, 'fr', $page ) && ! isset( TranslationStore::for_url( SF_PAGE_URL, 'fr', $page )['Seven'] ), 'the address wording is stored as an address, not as page text' );
sf_check( is_array( $receipt ) && count( $receipt['hashes'] ) >= count( $items ) && 'applied' === TranslationStore::spine_state( SF_PAGE_URL, $page, 'fr', SF_JOB, $receipt['hashes'] ), 'and the job proves every pushed segment, the address among them' );
SpinePublication::report();
sf_check( 1 === count( sf_posts( '/v1/site/spine-publication' ) ) && '' === get_post_meta( $id, SF_RECEIPT, true ), 'so the receipt of a page with an address is sent' );

$queue = sf_site( false );
new TranslationStoreSync( 'translatewp', '1.0' );
$page = sf_catalog_page();
$id   = (int) $queue->enqueue_push( array_merge( $row, [ 'object_id' => $page, 'payload' => wp_json_encode( $items ) ] ) );
sf_drain( $queue );
$partial = sf_lookup();
TranslationStore::resolve_pending( SF_PAGE_URL, $page, 'fr', static fn( string $locale, array $hashes ): array => array_slice( $partial( $locale, $hashes ), 0, 1, true ) );
SpinePublication::report();
sf_check( [] === sf_posts( '/v1/site/spine-publication' ) && is_array( get_post_meta( $id, SF_RECEIPT, true ) ), 'a page whose address has not arrived is not reported as stored' );

// --- A copy proves where it came from with a key derived from the old credential, bound to this one exchange ---
sf_site();
SiteConnection::reconnect_as_new_site();
$exchange = new ReflectionMethod( SiteConnection::class, 'exchange_request' );
$exchange->setAccessible( true );
$exchange->invoke( null, 'code-1', 'state-1', 'copy.example', 'https://copy.example' );
$proof = $GLOBALS['wp_test_exchange_posts'][0]['body']['cloneProof'] ?? [];
sf_check( [ 'siteId' => SF_SITE, 'signature' => '89MvsJcggJzritWaQWy-rv5HerI6U4mkAqQDebIn3tY' ] === $proof, 'the exchange carries the proof the service checks: ' . wp_json_encode( $proof ) );
sf_check( false === strpos( wp_json_encode( get_option( 'translatewp_site' ) ), 'test-only' ), 'the old token itself is not kept' );

if ( $failures > 0 ) {
	fwrite( STDERR, "SpineFundingTest: $failures assertion(s) failed\n" );
	exit( 1 );
}

echo "SpineFundingTest: all assertions passed\n";
