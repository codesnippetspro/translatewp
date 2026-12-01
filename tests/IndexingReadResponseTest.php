<?php

declare(strict_types=1);

use TranslateWP\Components\IndexQueue;
use TranslateWP\Functionality\Endpoints\Indexing;
use TranslateWP\Functionality\Indexer;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '0.9.0' );
}

$failures = 0;

function assert_true( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		$failures++;
	}
}

wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-0000000000ac', 'token' => 'site-token' ] ] );
$GLOBALS['wp_test_caps'] = [ 'manage_options' ];
wp_test_set_filter( 'translatewp/indexer_objects', static fn( $objects ) => [ 1 => 'page' ] );
$GLOBALS['wp_test_inserted_posts'] = [
	[
		'ID'           => 1,
		'post_type'    => 'page',
		'post_title'   => 'Front page',
		'post_excerpt' => '',
		'post_content' => 'Welcome.',
		'post_status'  => 'publish',
	],
];
$GLOBALS['wp_test_posts']['page'] = [ 1 ];

$indexing = new Indexing( 'translatewp', TRANSLATEWP_VERSION, new Indexer( 'translatewp', TRANSLATEWP_VERSION, new IndexQueue() ) );

// --- reading and starting translation answer with the queued count only; the status has its own route ---
$read = $indexing->read_site( new WP_REST_Request( 'POST', '/translatewp/v1/indexing/read-site', [], [], '' ) );
assert_true( [ 'queued' ] === array_keys( $read ), 'read-site must answer { queued } only, got ' . wp_json_encode( array_keys( $read ) ) );
assert_true( 1 === $read['queued'], 'read-site must queue the one page, got ' . wp_json_encode( $read ) );

$started = $indexing->start_translation( new WP_REST_Request( 'POST', '/translatewp/v1/indexing/start-translation', [], [], '' ) );
assert_true( is_array( $started ) && [ 'queued' ] === array_keys( $started ), 'start-translation must answer { queued } only, got ' . wp_json_encode( $started ) );

if ( $failures > 0 ) {
	fwrite( STDERR, "IndexingReadResponseTest: {$failures} assertion(s) failed\n" );
	exit( 1 );
}

echo "IndexingReadResponseTest: ok\n";
