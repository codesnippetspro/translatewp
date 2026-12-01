<?php

declare(strict_types=1);

// Recording a visitor page's readiness merges the groups of the other rows of
// the same page and language, found without walking the whole queue.

use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\TranslationReadiness;
use TranslateWP\Components\TranslationUrl;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

$failures = 0;

function rbu_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function rbu_item( string $group, string $hash, string $text ): array {
	return [ 'groupId' => $group, 'cache' => [ 'hash' => str_repeat( $hash, 64 ) ], 'markerPayload' => $text ];
}

function rbu_row( IndexQueue $queue, string $type, int $object_id, string $url, string $language, string $title = '' ): int {
	$queue->enqueue( [ [ 'object_type' => $type, 'object_id' => $object_id, 'url' => $url, 'page_title' => $title, 'language' => $language, 'priority' => 10 ] ] );
	foreach ( $queue->list_rows() as $row ) {
		if ( $type === $row['object_type'] && $object_id === $row['object_id'] && $language === $row['language'] ) {
			return (int) $row['id'];
		}
	}
	throw new RuntimeException( 'row not queued' );
}

/** The rows the previous whole-queue walk selected for one page and language. */
function rbu_walked_ids( IndexQueue $queue, string $language, string $url ): array {
	$ids = [];
	foreach ( $queue->list_rows() as $row ) {
		if ( $row['language'] === $language && '' !== $url && TranslationUrl::canonicalize( $row['url'] ) === $url ) {
			$ids[] = (int) $row['id'];
		}
	}
	return $ids;
}

function rbu_manifest( int $id ): array {
	return (array) get_post_meta( $id, '_twp_delivery_manifest', true );
}

function rbu_reset(): IndexQueue {
	wp_test_reset( [ 'site' => [ 'id' => 'site', 'token' => 'secret' ] ] );
	$GLOBALS['wp_test_meta_reads'] = [];
	return new IndexQueue();
}

$home  = home_url();
$host  = (string) wp_parse_url( $home, PHP_URL_HOST );
$shop  = home_url( '/shop/' );
$mine  = [ rbu_item( 'body', 'a', '⟪item_0001⟫New' ) ];

// No earlier row for the page: nothing to merge, so a miss subset is not a full page.
$queue = rbu_reset();
$visit = rbu_row( $queue, 'miss', 1, $shop, 'it' );
rbu_row( $queue, 'miss', 2, home_url( '/other/' ), 'it' );
TranslationReadiness::record( $visit, 'it', $mine, false );
rbu_check( [] === rbu_manifest( $visit )['groups'], 'A lone visitor row records no groups' );
rbu_check( false === rbu_manifest( $visit )['title'], 'A lone visitor row records no title' );

// One earlier row with groups, written under another spelling of the address.
$queue   = rbu_reset();
$visit   = rbu_row( $queue, 'miss', 1, $shop, 'it' );
$earlier = rbu_row( $queue, 'page', 7, untrailingslashit( $shop ), 'it', 'Shop' );
TranslationReadiness::record( $earlier, 'it', [ rbu_item( 'seo:seo:title', 'b', '⟪item_0001⟫Shop' ), rbu_item( 'body', 'c', '⟪item_0001⟫Body⟪item_0002⟫Two' ) ], true );
TranslationReadiness::record( $visit, 'it', $mine, false );
$manifest = rbu_manifest( $visit );
rbu_check( [ str_repeat( 'a', 64 ), str_repeat( 'b', 64 ), str_repeat( 'c', 64 ) ] === array_keys( $manifest['groups'] ), 'The visitor row carries its own group first, then the earlier row\'s: ' . wp_json_encode( array_keys( $manifest['groups'] ) ) );
rbu_check( [ 'item_0001', 'item_0002' ] === $manifest['groups'][ str_repeat( 'c', 64 ) ], 'The earlier row\'s markers are kept' );
rbu_check( true === $manifest['title'], 'The earlier row\'s title is carried over' );

// The row's own earlier manifest is merged too, and an earlier row without groups adds nothing.
$queue = rbu_reset();
$visit = rbu_row( $queue, 'miss', 1, $shop, 'it' );
rbu_row( $queue, 'miss', 3, $shop . '?lang=it', 'it' );
TranslationReadiness::record( $visit, 'it', [ rbu_item( 'footer', 'd', '⟪item_0001⟫Footer' ) ], true );
TranslationReadiness::record( $visit, 'it', $mine, false );
rbu_check( [ str_repeat( 'a', 64 ), str_repeat( 'd', 64 ) ] === array_keys( rbu_manifest( $visit )['groups'] ), 'The row\'s own earlier groups are merged' );

// An earlier row in another language, with another query, or on a longer path of the same name is not the same page.
$queue = rbu_reset();
$visit = rbu_row( $queue, 'miss', 1, $shop, 'it' );
foreach ( [
	[ 'de', $shop ],
	[ 'it', $shop . '?page=2' ],
	[ 'it', home_url( '/shop-sale/' ) ],
	[ 'it', home_url( '/archive/shop/' ) ],
] as $n => [ $language, $url ] ) {
	$other = rbu_row( $queue, 'miss', 10 + $n, $url, $language );
	TranslationReadiness::record( $other, $language, [ rbu_item( 'body', (string) $n, '⟪item_0001⟫Other' ) ], true );
}
TranslationReadiness::record( $visit, 'it', $mine, false );
rbu_check( [] === rbu_manifest( $visit )['groups'], 'Rows of another language, query or path are not merged: ' . wp_json_encode( rbu_manifest( $visit )['groups'] ) );

// The lookup finds exactly the rows the whole-queue walk found, whatever the spelling of the address.
$queue    = rbu_reset();
$spelling = [
	$shop,
	untrailingslashit( $shop ),
	'http://' . strtoupper( $host ) . '/shop/#reviews',
	$shop . '?lang=it',
	$shop . '?lang=it&x=1',
	$shop . '?x=1',
	home_url( '/shop-sale/' ),
	home_url( '/' ),
	$home,
];
foreach ( $spelling as $n => $url ) {
	rbu_row( $queue, 'miss', 100 + $n, $url, 0 === $n % 2 ? 'it' : 'de' );
}
$queue->enqueue( [ [ 'object_type' => 'page', 'object_id' => 200, 'url' => $shop, 'page_title' => '', 'language' => IndexQueue::READ_LANGUAGE, 'priority' => 10 ] ] );
foreach ( [ 'it', 'de', 'fr', '' ] as $language ) {
	foreach ( [ $shop, $shop . '?x=1', home_url( '/' ), home_url( '/shop-sale/' ), 'not a url', '' ] as $url ) {
		$canonical = TranslationUrl::canonicalize( $url );
		rbu_check( rbu_walked_ids( $queue, $language, $canonical ) === $queue->page_row_ids( $language, $canonical ), "The lookup matches the walk for '{$language}' {$url}: " . wp_json_encode( [ rbu_walked_ids( $queue, $language, $canonical ), $queue->page_row_ids( $language, $canonical ) ] ) );
	}
}

// Recording one visitor row does not read the other rows of the queue.
$queue = rbu_reset();
$visit = rbu_row( $queue, 'miss', 1, $shop, 'it' );
$earlier = rbu_row( $queue, 'page', 7, $shop, 'it', 'Shop' );
TranslationReadiness::record( $earlier, 'it', [ rbu_item( 'seo:seo:title', 'b', '⟪item_0001⟫Shop' ) ], true );
$unrelated = [];
for ( $n = 0; $n < 300; $n++ ) {
	$unrelated[] = rbu_row( $queue, 'miss', 1000 + $n, home_url( '/product/item-' . $n . '/' ), 0 === $n % 2 ? 'it' : 'de' );
}
$GLOBALS['wp_test_meta_reads'] = [];
TranslationReadiness::record( $visit, 'it', $mine, false );
$read_unrelated = array_sum( array_map( static fn( int $id ): int => (int) ( $GLOBALS['wp_test_meta_reads'][ $id ] ?? 0 ), $unrelated ) );
rbu_check( 0 === $read_unrelated, "Recording read the meta of {$read_unrelated} unrelated rows" );
rbu_check( array_sum( $GLOBALS['wp_test_meta_reads'] ) < 40, 'Recording read ' . array_sum( $GLOBALS['wp_test_meta_reads'] ) . ' meta values' );
rbu_check( true === rbu_manifest( $visit )['title'] && 2 === count( rbu_manifest( $visit )['groups'] ), 'The page still merges the earlier row after the lookup narrowed' );

if ( $failures > 0 ) {
	fwrite( STDERR, "ReadinessRecordByUrlTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "ReadinessRecordByUrlTest passed\n";
