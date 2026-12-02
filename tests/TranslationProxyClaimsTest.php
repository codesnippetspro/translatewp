<?php

declare(strict_types=1);

// Segment dedupe claims are one option per site and language, bounded and never autoloaded: the options table does not
// grow with the segments pushed (a row, two with the timeout, for each segment filled it with 18,230 rows for 25 pages).

use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\Options;
use TranslateWP\Components\TranslationProxyDedupe;
use TranslateWP\Components\TranslationProxyStorage;
use TranslateWP\Functionality\Indexer;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

$failures = 0;

function pc_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function pc_rows(): int {
	return count( array_filter( array_keys( $GLOBALS['wp_test_raw_options'] ?? [] ), static fn( string $name ): bool => 0 === strpos( $name, 'twp_px_' ) ) )
		+ count( array_filter( array_keys( $GLOBALS['wp_test_transients'] ?? [] ), static fn( string $name ): bool => 0 === strpos( $name, 'twp_px_seg_' ) ) );
}

/** The claims of one site and language as the options table holds them: [ hash => time the claim ends ]. */
function pc_claims( string $site, string $language ): array {
	$stored = get_option( TranslationProxyStorage::claims_key( $site, $language ), '' );

	return is_string( $stored ) && '' !== $stored ? (array) json_decode( $stored, true ) : [];
}

function pc_hashes( int $count, string $salt = 'a' ): array {
	$hashes = [];
	for ( $i = 0; $i < $count; $i++ ) {
		$hashes[] = hash( 'sha256', $salt . $i );
	}

	return $hashes;
}

$site = '00000000-0000-4000-8000-000000000001';

// --- Thousands of segments claimed: one row ---
wp_test_reset( [] );
$hashes = pc_hashes( 2000 );
$owned  = TranslationProxyStorage::claim_segments( $site, 'fr', $hashes );
pc_check( $owned === $hashes, 'every free segment is owned, in order' );
pc_check( 1 === pc_rows(), 'two thousand segments are one option row, got ' . pc_rows() );
pc_check( false === ( $GLOBALS['wp_test_option_autoload'][ TranslationProxyStorage::claims_key( $site, 'fr' ) ] ?? null ), 'and it is not autoloaded' );
pc_check( [] === TranslationProxyStorage::claim_segments( $site, 'fr', $hashes ), 'a second claim of the same segments owns none of them' );
pc_check( 1 === pc_rows(), 'still one row' );

// --- Eleven languages, a whole drive's worth: eleven rows ---
wp_test_reset( [] );
foreach ( [ 'ae', 'alt', 'arp', 'ca', 'de-at', 'en-us', 'es-419', 'it', 'nap', 'pt-br', 'xno' ] as $language ) {
	TranslationProxyStorage::claim_segments( $site, $language, pc_hashes( 850, $language ) );
}
pc_check( 11 === pc_rows(), 'eleven languages are eleven rows, got ' . pc_rows() );

// --- Isolation, order, repeats inside one call ---
wp_test_reset( [] );
$h = pc_hashes( 3 );
pc_check( [ $h[0], $h[1] ] === TranslationProxyStorage::claim_segments( $site, 'fr', [ $h[0], $h[1], $h[0] ] ), 'a segment repeated inside one call is owned once' );
pc_check( [ $h[0] ] === TranslationProxyStorage::claim_segments( '00000000-0000-4000-8000-000000000002', 'fr', [ $h[0] ] ), 'another site claims independently' );
pc_check( [ $h[0] ] === TranslationProxyStorage::claim_segments( $site, 'de', [ $h[0] ] ), 'another language claims independently' );
pc_check( TranslationProxyDedupe::claim_segments( $site, 'fr', [ $h[2] ] ) === [ $h[2] ], 'the dedupe class passes the batch claim through' );

// --- Expired claims are gone at the next write; the option holds only live ones ---
wp_test_reset( [] );
$key = TranslationProxyStorage::claims_key( $site, 'fr' );
update_option( $key, (string) wp_json_encode( array_fill_keys( pc_hashes( 500, 'old' ), time() - 1 ) ), false );
TranslationProxyStorage::claim_segments( $site, 'fr', [ pc_hashes( 1, 'new' )[0] ] );
pc_check( 1 === count( pc_claims( $site, 'fr' ) ), 'the 500 ended claims were dropped, one live claim is kept, got ' . count( pc_claims( $site, 'fr' ) ) );
pc_check( [ pc_hashes( 1, 'old' )[0] ] === TranslationProxyStorage::claim_segments( $site, 'fr', [ pc_hashes( 1, 'old' )[0] ] ), 'an ended claim can be claimed again' );

// --- The option is bounded ---
wp_test_reset( [] );
$flood = pc_hashes( 5500, 'flood' );
TranslationProxyStorage::claim_segments( $site, 'fr', $flood );
$held = count( pc_claims( $site, 'fr' ) );
pc_check( $held <= 5000, "the claims option holds at most 5,000, got $held" );
pc_check( TranslationProxyStorage::segment_claimed( $site, 'fr', $flood[5499] ), 'the newest claim is kept' );

// --- Release: many at once ---
wp_test_reset( [] );
$h = pc_hashes( 5 );
TranslationProxyStorage::claim_segments( $site, 'fr', $h );
TranslationProxyStorage::release_segments( $site, 'fr', [ $h[0], $h[1], $h[2] ] );
pc_check( ! TranslationProxyStorage::segment_claimed( $site, 'fr', $h[0] ) && TranslationProxyStorage::segment_claimed( $site, 'fr', $h[4] ), 'released segments are free, the others still held' );
TranslationProxyStorage::release_segments( $site, 'fr', [ $h[3], $h[4] ] );
pc_check( [] === pc_claims( $site, 'fr' ) && 1 === pc_rows(), 'with the last claim released the one option holds no claim' );

// --- A claim that cannot be stored is reported, not owned ---
wp_test_reset( [] );
$GLOBALS['wp_test_option_update_fail'] = true;
pc_check( null === TranslationProxyStorage::claim_segments( $site, 'fr', pc_hashes( 2 ) ), 'a claim that cannot be stored is null' );
$GLOBALS['wp_test_option_update_fail'] = false;

// --- Two requests changing the map at the same time never undo each other ---
// The hook runs another request between this request's read of the map and its write.
wp_test_reset( [] );
$key = TranslationProxyStorage::claims_key( $site, 'fr' );
TranslationProxyStorage::claim_segments( $site, 'fr', [ 'seed' ] );
$b_claimed = null;
$GLOBALS['wp_test_after_option_read'][ $key ] = static function () use ( $site, &$b_claimed ): void {
	$b_claimed = TranslationProxyStorage::claim_segments( $site, 'fr', [ 'b' ] );
};
$a_claimed = TranslationProxyStorage::claim_segments( $site, 'fr', [ 'a' ] );
pc_check( [ 'a' ] === $a_claimed && [ 'b' ] === $b_claimed, 'both requests own what they asked for: ' . wp_json_encode( [ $a_claimed, $b_claimed ] ) );
pc_check( TranslationProxyStorage::segment_claimed( $site, 'fr', 'a' ) && TranslationProxyStorage::segment_claimed( $site, 'fr', 'b' ) && TranslationProxyStorage::segment_claimed( $site, 'fr', 'seed' ), 'and every claim is still held' );
pc_check( [] === TranslationProxyStorage::claim_segments( $site, 'fr', [ 'b' ] ), 'so a third request cannot take the segment the second owns' );

// A claim released after a failed push is not brought back by a request that read the map before the release.
wp_test_reset( [] );
TranslationProxyStorage::claim_segments( $site, 'fr', [ 'held' ] );
$GLOBALS['wp_test_after_option_read'][ $key ] = static function () use ( $site ): void {
	TranslationProxyStorage::release_segments( $site, 'fr', [ 'held' ] );
};
pc_check( [ 'other' ] === TranslationProxyStorage::claim_segments( $site, 'fr', [ 'other' ] ), 'the claim made during the release is owned' );
pc_check( ! TranslationProxyStorage::segment_claimed( $site, 'fr', 'held' ) && TranslationProxyStorage::segment_claimed( $site, 'fr', 'other' ), 'the released claim stays released' );
pc_check( [ 'held' ] === TranslationProxyStorage::claim_segments( $site, 'fr', [ 'held' ] ), 'and can be claimed again' );

// A release that meets another request's claim keeps it.
wp_test_reset( [] );
TranslationProxyStorage::claim_segments( $site, 'fr', [ 'x', 'y' ] );
$GLOBALS['wp_test_after_option_read'][ $key ] = static function () use ( $site ): void {
	TranslationProxyStorage::claim_segments( $site, 'fr', [ 'z' ] );
};
TranslationProxyStorage::release_segments( $site, 'fr', [ 'x' ] );
pc_check( ! TranslationProxyStorage::segment_claimed( $site, 'fr', 'x' ) && TranslationProxyStorage::segment_claimed( $site, 'fr', 'y' ) && TranslationProxyStorage::segment_claimed( $site, 'fr', 'z' ), 'a release keeps the claim another request made while it was reading' );

// A request that keeps meeting other changes gives up with a report: it neither loops for good nor claims without storing.
wp_test_reset( [] );
TranslationProxyStorage::claim_segments( $site, 'fr', [ 'seed' ] );
$rivals = 0;
$rival  = static function () use ( &$rival, &$rivals, $key ): void {
	++$rivals;
	$map                   = (array) json_decode( (string) get_option( $key, '' ), true );
	$map[ 'rival' . $rivals ] = time() + 100;
	update_option( $key, (string) wp_json_encode( $map ), false );
	$GLOBALS['wp_test_before_lock_update'] = $rival;
};
$GLOBALS['wp_test_before_lock_update'] = $rival;
$result = TranslationProxyStorage::claim_segments( $site, 'fr', [ 'late' ] );
unset( $GLOBALS['wp_test_before_lock_update'] );
pc_check( null === $result && $rivals >= 2 && $rivals <= 20, 'a request met again and again reports that it could not store its claim, after ' . $rivals . ' tries' );
pc_check( ! TranslationProxyStorage::segment_claimed( $site, 'fr', 'late' ) && TranslationProxyStorage::segment_claimed( $site, 'fr', 'seed' ), 'and nothing of it is stored while every claim already there is kept' );

// --- A persistent object cache keeps the claims out of the database altogether ---
wp_test_reset( [] );
$GLOBALS['wp_test_ext_object_cache'] = true;
$h = pc_hashes( 300 );
pc_check( $h === TranslationProxyStorage::claim_segments( $site, 'fr', $h ), 'with an object cache every free segment is owned' );
pc_check( [] === TranslationProxyStorage::claim_segments( $site, 'fr', $h ), 'and a second claim owns none' );
pc_check( 0 === pc_rows(), 'and no row is written to the options table' );
TranslationProxyStorage::release_segments( $site, 'fr', [ $h[0] ] );
pc_check( [ $h[0] ] === TranslationProxyStorage::claim_segments( $site, 'fr', [ $h[0] ] ), 'a released segment is free again' );
$GLOBALS['wp_test_ext_object_cache'] = false;

// --- A push of real size through the indexer: ten pages of eighty segments, in three languages ---
wp_test_reset( [ 'site' => [ 'id' => $site, 'token' => 'test-only', 'connection_status' => 'connected' ] ] );
Options::update( 'languages.list', [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ], 'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ], 'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ], 'it' => [ 'locale' => 'it', 'slug' => 'it', 'active' => true, 'default' => false ] ] );
$queue = new IndexQueue();
foreach ( [ 'fr', 'de', 'it' ] as $language ) {
	for ( $page = 1; $page <= 10; $page++ ) {
		$items = [];
		for ( $n = 0; $n < 80; $n++ ) {
			// Segment 0 and 1 are the menu: the same on every page.
			$text    = $n < 2 ? "Menu entry $n" : "Page $page paragraph $n";
			$items[] = [ 'groupId' => "g$n", 'markerPayload' => '⟪item_0001⟫' . $text, 'contextKey' => 'p', 'contextKind' => 'text-flow', 'cache' => [ 'siteId' => $site, 'hash' => hash( 'sha256', "$language|$text" ) ] ];
		}
		$queue->enqueue_push( [ 'object_type' => 'post', 'object_id' => $page, 'url' => "https://example.com/p$page/", 'page_title' => '', 'language' => $language, 'priority' => 100, 'payload' => wp_json_encode( $items ) ] );
	}
}
$GLOBALS['wp_test_remote_posts'] = [];
$indexer = new Indexer( '', '', $queue, null, false );
for ( $tick = 0; $tick < 5; $tick++ ) {
	$indexer->drain_tick( 8.0 );
}
$sent = 0;
foreach ( $GLOBALS['wp_test_remote_posts'] as $request ) {
	if ( false !== strpos( $request['path'], '/batches' ) ) {
		$sent += count( $request['body']['items'] ?? [] );
	}
}
pc_check( 30 === count( array_filter( $queue->list_rows(), static fn( array $r ): bool => IndexQueue::STATUS_DONE === $r['status'] ) ), 'the thirty rows are done' );
pc_check( pc_rows() <= 3, 'the push leaves at most one claims row per language, got ' . pc_rows() );
pc_check( 3 * ( 2 + 10 * 78 ) === $sent, 'the menu segments left once per language, not once per page: sent ' . $sent );

if ( $failures > 0 ) {
	fwrite( STDERR, "TranslationProxyClaimsTest: {$failures} assertion(s) failed\n" );
	exit( 1 );
}
echo "TranslationProxyClaimsTest: all assertions passed\n";
