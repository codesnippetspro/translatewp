<?php

declare(strict_types=1);

// The first translation of a spine page is not counted against the allowance. The service decides that; the site's part is
// to send its spine catalog with its languages, to tell the service when it holds a pushed spine page's translation
// unchanged (whatever kind of job carried it), and to keep spine work that the service hands back waiting on its own.

use TranslateWP\Components\DemandReads;
use TranslateWP\Components\EngineLock;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\Options;
use TranslateWP\Components\SiteConnection;
use TranslateWP\Components\SiteLanguageSync;
use TranslateWP\Components\SpinePublication;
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
	$queue                                   = new IndexQueue();
	DemandReads::$queue                      = $queue;
	$GLOBALS['wp_test_remote_posts']         = [];
	$GLOBALS['wp_test_remote_puts']          = [];
	$GLOBALS['wp_test_post_modified']        = [];
	$GLOBALS['wp_test_spine_catalog_refused'] = false;
	$GLOBALS['wp_test_spine_settled']        = true;

	return $queue;
}

/** A published page the store can keep translations under. */
function sf_page(): int {
	return (int) wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Seven' ] );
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

// --- A finished job that handed spine pages back: they stay spine work, wait for the time named, and the reason is kept ---
$queue   = sf_site();
$id      = (int) $queue->enqueue_push( sf_row( 7, 'spine' ) );
$indexer = new Indexer( '', '', $queue, null, false );
$indexer->drain_tick( 8.0 );
$GLOBALS['wp_test_job_states'][ SF_JOB ]   = 'done';
$GLOBALS['wp_test_job_failures'][ SF_JOB ] = [ 'code' => 'background_deferred', 'reason' => 'spine_claim_busy', 'retryAfterSeconds' => 300 ];
$indexer->poll_remembered_jobs( new \TranslateWP\Components\ReadinessBudget() );
$hold = $queue->spine_hold();
sf_check( 'pending' === get_post_meta( $id, '_twp_status', true ) && 'spine' === get_post_meta( $id, '_twp_purpose', true ), 'the handed-back page is pending again and is still spine work' );
sf_check( $hold['until'] > time() + 200 && $hold['until'] <= time() + 300 && 'spine_claim_busy' === $hold['reason'], 'spine work waits for the time and the reason the job reported, got ' . wp_json_encode( $hold ) );
sf_check( ! $queue->background_held(), 'and background work is not held for it' );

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
sf_check( true === SpinePublication::report() && [] === sf_posts( '/v1/site/spine-publication' ), 'nothing is reported while the translation is not stored here' );
TranslationStore::resolve_pending( SF_PAGE_URL, $page, 'fr', sf_lookup() );
SpinePublication::report();
$sent = sf_posts( '/v1/site/spine-publication' );
sf_check( 1 === count( $sent ) && [ 'jobId' => SF_JOB, 'sourceKey' => 'post:page:' . $page, 'language' => 'fr' ] === $sent[0]['body'], 'once every pushed segment is stored the receipt is sent: ' . wp_json_encode( $sent ) );
sf_check( '' === get_post_meta( $in_catalog, SF_RECEIPT, true ) && false === SpinePublication::report(), 'a settled receipt is forgotten' );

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

// --- A receipt the service does not settle is tried a few times, then dropped ---
$queue = sf_site( false );
new TranslationStoreSync( 'translatewp', '1.0' );
$page = sf_catalog_page();
$id   = (int) $queue->enqueue_push( sf_row( $page, '', 'page', SF_PAGE_URL ) );
sf_drain( $queue );
TranslationStore::resolve_pending( SF_PAGE_URL, $page, 'fr', sf_lookup() );
$GLOBALS['wp_test_spine_settled'] = false;
for ( $attempt = 0; $attempt < 8; $attempt++ ) {
	SpinePublication::report();
}
sf_check( 5 === count( sf_posts( '/v1/site/spine-publication' ) ) && '' === get_post_meta( $id, SF_RECEIPT, true ), 'an unsettled receipt is sent five times and then given up, got ' . count( sf_posts( '/v1/site/spine-publication' ) ) );

// --- Two jobs that pushed the same page can each prove what they pushed; a pair changed since proves nothing ---
sf_site( false );
$url   = 'https://example.com/p9/';
$by_address = 0;
$one   = [ 'hash' => str_repeat( '1', 64 ), 'markerPayload' => '⟪item_0001⟫First paragraph', 'kind' => 'text-flow' ];
$two   = [ 'hash' => str_repeat( '2', 64 ), 'markerPayload' => '⟪item_0001⟫Second paragraph', 'kind' => 'text-flow' ];
$known = [ $one['hash'] => '⟪item_0001⟫Premier paragraphe', $two['hash'] => '⟪item_0001⟫Deuxième paragraphe' ];
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $one ], 'job-visitor' );
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $one, $two ], 'job-spine' );
sf_check( ! TranslationStore::spine_applied( $url, $by_address, 'fr', 'job-spine', [ $one['hash'], $two['hash'] ] ), 'nothing is proven before the translations are stored' );
TranslationStore::resolve_pending( $url, $by_address, 'fr', static fn( string $locale, array $hashes ): array => array_intersect_key( $known, array_flip( $hashes ) ) );
sf_check( TranslationStore::spine_applied( $url, $by_address, 'fr', 'job-visitor', [ $one['hash'] ] ), 'the first job proves its segment' );
sf_check( TranslationStore::spine_applied( $url, $by_address, 'fr', 'job-spine', [ $one['hash'], $two['hash'] ] ), 'the second job proves both of its segments' );
sf_check( ! TranslationStore::spine_applied( $url, $by_address, 'fr', 'job-visitor', [ $one['hash'], $two['hash'] ] ) && ! TranslationStore::spine_applied( $url, $by_address, 'fr', 'job-other', [ $one['hash'] ] ), 'a job proves only what it pushed' );
TranslationStore::forget_spine( $url, $by_address, 'fr', 'job-visitor' );
sf_check( ! TranslationStore::spine_applied( $url, $by_address, 'fr', 'job-visitor', [ $one['hash'] ] ) && TranslationStore::spine_applied( $url, $by_address, 'fr', 'job-spine', [ $one['hash'], $two['hash'] ] ), 'forgetting one job leaves the other\'s proof' );
$same_text = [ 'hash' => str_repeat( '3', 64 ), 'markerPayload' => $one['markerPayload'], 'kind' => 'attribute' ];
TranslationStore::record_pending( $url, $by_address, 'fr', 'en', [ $same_text ] );
TranslationStore::resolve_pending( $url, $by_address, 'fr', static fn(): array => [ $same_text['hash'] => '⟪item_0001⟫Autre texte' ] );
sf_check( ! TranslationStore::spine_applied( $url, $by_address, 'fr', 'job-spine', [ $one['hash'], $two['hash'] ] ), 'when the stored translation of a pushed text is replaced by other work, the push is no longer proven' );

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
