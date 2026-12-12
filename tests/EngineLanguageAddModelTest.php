<?php

declare(strict_types=1);

use TranslateWP\Components\IndexQueue;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;
function g1_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $message\n" );
		++$failures;
	}
}

function g1_languages( int $count ): array {
	$list = [ [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ] ];
	for ( $i = 1; $i <= $count; $i++ ) {
		$code   = sprintf( 'l%02d', $i );
		$list[] = [ 'locale' => $code, 'slug' => $code, 'active' => true, 'default' => false ];
	}
	return $list;
}

function g1_rows( int $count ): array {
	$rows = [];
	for ( $i = 1; $i <= $count; $i++ ) {
		$rows[] = [
			'object_type' => 'post',
			'object_id'   => 1,
			'url'         => 'https://example.com/page/',
			'page_title'  => 'Page',
			'language'    => sprintf( 'l%02d', $i ),
			'priority'    => 10,
		];
	}
	return $rows;
}

function g1_meta( int $id, string $key ) {
	foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] as $post ) {
		if ( (int) $post['ID'] === $id ) {
			return $post['meta_input'][ $key ] ?? null;
	}
	}
	return null;
}

function g1_queue_rows(): array {
	$rows = [];
	foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] as $post ) {
		if ( ( $post['post_type'] ?? '' ) === 'twp_index_item' ) {
			$rows[ (int) $post['ID'] ] = [
				'language' => (string) ( $post['meta_input']['_twp_language'] ?? '' ),
				'status'   => (string) ( $post['meta_input']['_twp_status'] ?? '' ),
			];
		}
	}
	return $rows;
}

wp_test_reset( [
	'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ],
	'languages' => [ 'list' => g1_languages( 29 ) ],
] );

$queue = new IndexQueue();

g1_check( 29 === $queue->enqueue( g1_rows( 29 ) ), '29 rows enqueued, one per language' );
$in_flight = [];
for ( $i = 0; $i < 29; $i++ ) {
	foreach ( $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 3 ) as $row ) {
		$in_flight[ $row['id'] ] = $row['language'];
	}
}
g1_check( 29 === count( $in_flight ), '29 rows claimed (in flight), got ' . count( $in_flight ) );
$claim_times = [];
foreach ( array_keys( $in_flight ) as $id ) {
	$claim_times[ $id ] = g1_meta( $id, '_twp_claimed_at' );
	g1_check( 'claimed' === g1_meta( $id, '_twp_status' ), "row $id is claimed before the language add" );
}

update_option( 'translatewp_settings', array_merge( get_option( 'translatewp_settings', [] ), [ 'languages' => [ 'list' => g1_languages( 30 ) ] ] ) );
$inserted = $queue->enqueue( g1_rows( 30 ) );
g1_check( 1 === $inserted, "adding the 30th language inserts exactly one row (got $inserted)" );
foreach ( $in_flight as $id => $language ) {
	g1_check( 'claimed' === g1_meta( $id, '_twp_status' ), "in-flight $language row survives the language add" );
	g1_check( g1_meta( $id, '_twp_claimed_at' ) === $claim_times[ $id ], "in-flight $language claim time untouched" );
}
$rows = g1_queue_rows();
g1_check( 30 === count( $rows ), 'exactly 30 rows after the add (got ' . count( $rows ) . ')' );
g1_check( 30 === count( array_unique( array_column( $rows, 'language' ) ) ), 'one row per language, no duplicates' );

$steps = 0;
for ( $i = 0; $i < 200; $i++ ) {
	$open = array_filter( g1_queue_rows(), static fn ( array $r ): bool => 'done' !== $r['status'] );
	if ( ! $open ) {
		break;
	}
	++$steps;
	$claimed_now = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 3 );
	foreach ( $claimed_now as $row ) {
		g1_check( $queue->complete( (int) $row['id'] ), 'a newly claimed row completes' );
	}
	foreach ( array_keys( $in_flight ) as $id ) {
		if ( 'claimed' === g1_meta( $id, '_twp_status' ) ) {
			g1_check( $queue->complete( $id ), "in-flight row $id completes" );
			break;
		}
	}
}
$rows = g1_queue_rows();
g1_check( 30 === count( $rows ), 'still exactly 30 rows at the end' );
g1_check( [] === array_filter( $rows, static fn ( array $r ): bool => 'done' !== $r['status'] ), "every page-language is done within 200 steps (took $steps)" );
g1_check( 30 === count( array_unique( array_column( $rows, 'language' ) ) ), 'no language double-counted' );

$before = serialize( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] );
for ( $i = 0; $i < 200; $i++ ) {
	g1_check( [] === $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 3 ), 'a finished queue hands out nothing' );
}
g1_check( serialize( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] ) === $before, '200 steps at the fixed point wrote nothing' );

if ( $failures > 0 ) {
	fwrite( STDERR, "EngineLanguageAddModelTest: $failures failure(s)\n" );
	exit( 1 );
}
echo "EngineLanguageAddModelTest: all assertions passed\n";
