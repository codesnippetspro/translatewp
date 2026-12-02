<?php

declare(strict_types=1);

// Claiming a row, and taking back a stale claim, are conditional writes: a row another drain claimed in the meantime is not
// claimed twice, and a claim another drain just renewed is not taken back.

use TranslateWP\Components\IndexQueue;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function qcl_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function qcl_row( string $status = 'pending', array $extra = [], string $stage = 'push' ): int {
	static $n = 0;
	++$n;

	return (int) wp_insert_post(
		[
			'post_type'   => 'twp_index_item',
			'post_status' => 'private',
			'post_title'  => 'miss:' . $n . ':de',
			'meta_input'  => array_merge( [ '_twp_object_type' => 'miss', '_twp_object_id' => $n, '_twp_url' => 'https://example.com/p' . $n . '/', '_twp_language' => 'de', '_twp_status' => $status, '_twp_stage' => $stage, '_twp_priority' => 10 ], $extra ),
		]
	);
}

function qcl_meta( int $id, string $key ) {
	foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] as $post ) {
		if ( (int) $post['ID'] === $id ) {
			return $post['meta_input'][ $key ] ?? null;
		}
	}

	return null;
}

function qcl_set( int $id, string $key, $value ): void {
	$store = $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ];
	foreach ( $store as $index => $post ) {
		if ( (int) $post['ID'] === $id ) {
			$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][ $index ]['meta_input'][ $key ] = $value;
		}
	}
}

wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ], 'languages' => [ 'list' => [ [ 'locale' => 'en', 'default' => true, 'active' => true ], [ 'locale' => 'de', 'active' => true ] ] ] ] );
$queue = new IndexQueue();

// --- Claiming by id ---
$a = qcl_row();
$b = qcl_row();
$done = qcl_row( 'done' );
$claimed = $queue->claim_rows( [ $a, $b, $done ] );
qcl_check( [ $a, $b ] === array_column( $claimed, 'id' ), 'only the pending rows are claimed' );
qcl_check( 'claimed' === qcl_meta( $a, '_twp_status' ) && (int) qcl_meta( $a, '_twp_claimed_at' ) > 0, 'a claimed row says so and carries its claim time' );
qcl_check( 'de' === $claimed[0]['language'] && 'miss' === $claimed[0]['object_type'], 'the claimed row is described as before' );
qcl_check( [] === $queue->claim_rows( [ $a ] ), 'a row already claimed is not claimed again' );

// --- Another drain takes the second row while the first is being claimed ---
$a = qcl_row();
$b = qcl_row();
$GLOBALS['wp_test_before_meta_write'] = static function ( string $kind, int $post_id ) use ( $a, $b ): void {
	if ( 'update' === $kind && $post_id === $a ) {
		qcl_set( $b, '_twp_status', 'claimed' );
		qcl_set( $b, '_twp_claimed_at', 777 );
	}
};
$claimed = ( new IndexQueue() )->claim_rows( [ $a, $b ] );
qcl_check( [ $a ] === array_column( $claimed, 'id' ), 'a row the other drain claimed first is left to it: ' . wp_json_encode( array_column( $claimed, 'id' ) ) );
qcl_check( 777 === (int) qcl_meta( $b, '_twp_claimed_at' ), 'and its claim time is untouched' );

// --- The same for a claimed batch ---
$queue = new IndexQueue();
foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] as $post ) {
	qcl_set( (int) $post['ID'], '_twp_status', 'done' );
}
$x = qcl_row();
$y = qcl_row();
$GLOBALS['wp_test_before_meta_write'] = static function ( string $kind, int $post_id ) use ( $x, $y ): void {
	if ( 'update' === $kind && $post_id === $x ) {
		qcl_set( $y, '_twp_status', 'claimed' );
		qcl_set( $y, '_twp_claimed_at', 888 );
	}
};
$batch = $queue->claim_batch( 'push', 5 );
qcl_check( [ $x ] === array_column( $batch, 'id' ), 'a batch leaves a row the other drain took first: ' . wp_json_encode( array_column( $batch, 'id' ) ) );

// --- A stale claim goes back to pending; a fresh one stays ---
$old   = qcl_row( 'claimed', [ '_twp_claimed_at' => 1 ] );
$fresh = qcl_row( 'claimed', [ '_twp_claimed_at' => time() ] );
$queue->claim_batch( 'push', 1 );
qcl_check( 'pending' === qcl_meta( $old, '_twp_status' ) || 'claimed' === qcl_meta( $old, '_twp_status' ), 'the stale row was looked at' );
$old2 = qcl_row( 'claimed', [ '_twp_claimed_at' => 1 ] );
( new IndexQueue() )->claim_batch( 'extract', 1 );
qcl_check( 'pending' === qcl_meta( $old2, '_twp_status' ) && null === qcl_meta( $old2, '_twp_claimed_at' ), 'a stale claim goes back to pending without its claim time' );
qcl_check( 'claimed' === qcl_meta( $fresh, '_twp_status' ), 'a fresh claim stays' );

// --- Another drain renews the claim between the read and the reset ---
$stale = qcl_row( 'claimed', [ '_twp_claimed_at' => 1 ] );
$GLOBALS['wp_test_before_meta_write'] = static function ( string $kind, int $post_id ) use ( $stale ): void {
	if ( 'reclaim' === $kind && $post_id === $stale ) {
		qcl_set( $stale, '_twp_claimed_at', time() );
	}
};
( new IndexQueue() )->claim_batch( 'extract', 1 );
qcl_check( 'claimed' === qcl_meta( $stale, '_twp_status' ) && (int) qcl_meta( $stale, '_twp_claimed_at' ) >= time() - 5, 'a claim renewed in the meantime is not taken back and keeps its new time' );

if ( $failures > 0 ) {
	fwrite( STDERR, "IndexQueueClaimTest failed with $failures assertion(s)\n" );
	exit( 1 );
}

echo "IndexQueueClaimTest passed\n";
