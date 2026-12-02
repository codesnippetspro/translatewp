<?php

declare(strict_types=1);

// url_to_postid() stays the only resolver; its answers are remembered per address for the Indexing page list and dropped when
// anything that can change them changes.

use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\TranslationStore;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function pc_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function pc_read( array $urls ): array {
	$ids = [];
	TranslationStore::with_cached_reads(
		static function () use ( $urls, &$ids ): void {
			foreach ( $urls as $url ) {
				$ids[ $url ] = TranslationStore::resolve_post_id( $url );
			}
		}
	);

	return $ids;
}

wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ] ] );

$home = 'https://example.com';
// Published post 12 and private page 13 share /secret: an admin resolves the page, a visitor the post (as WordPress does).
$GLOBALS['wp_test_url_to_postid'] = [ $home . '/secret/' => 13, $home . '/about/' => 10, $home . '/blog/' => 0, $home . '/category/news/' => 0 ];
$urls                              = [ $home . '/secret/', $home . '/about/', $home . '/blog/', $home . '/category/news/' ];
$GLOBALS['wp_test_caps']           = [ 'read_private_posts' ];

$GLOBALS['wp_test_url_to_postid_calls'] = [];
$first                                  = pc_read( $urls );
pc_check( [ 13, 10, 0, 0 ] === array_values( $first ), 'first read gives the resolver answers: ' . wp_json_encode( $first ) );
pc_check( 4 === count( $GLOBALS['wp_test_url_to_postid_calls'] ), 'first read asks url_to_postid for each address' );

$GLOBALS['wp_test_url_to_postid_calls'] = [];
pc_check( $first === pc_read( $urls ), 'second read gives the same ids' );
pc_check( [] === $GLOBALS['wp_test_url_to_postid_calls'], 'second read does not ask url_to_postid again' );

// A visitor does not get an administrator's answer.
$GLOBALS['wp_test_caps']                = [];
$GLOBALS['wp_test_url_to_postid']       = [ $home . '/secret/' => 12 ] + $GLOBALS['wp_test_url_to_postid'];
$GLOBALS['wp_test_url_to_postid_calls'] = [];
pc_check( 12 === pc_read( [ $home . '/secret/' ] )[ $home . '/secret/' ], 'a visitor read resolves as a visitor' );
$GLOBALS['wp_test_caps'] = [ 'read_private_posts' ];
pc_check( 13 === pc_read( [ $home . '/secret/' ] )[ $home . '/secret/' ], 'the administrator answer is still remembered apart' );

// A change drops the answers: a page now exists at /blog/.
TranslationStore::forget_post_ids( 40 );
$GLOBALS['wp_test_url_to_postid'][ $home . '/blog/' ] = 40;
pc_check( 40 === pc_read( [ $home . '/blog/' ] )[ $home . '/blog/' ], 'after a post change the address is resolved again' );

// Queue rows are saved all the time and must not drop the answers.
$GLOBALS['wp_test_post_type_map'][ 99 ]  = IndexQueue::POST_TYPE;
$GLOBALS['wp_test_url_to_postid_calls']  = [];
pc_read( [ $home . '/about/' ] );
TranslationStore::forget_post_ids( 99 );
pc_read( [ $home . '/about/' ] );
pc_check( 1 === count( $GLOBALS['wp_test_url_to_postid_calls'] ), 'saving a queue row keeps the remembered answers' );

// A changed permalink structure is not served from older answers.
$GLOBALS['wp_test_options_store']['dummy'] = 1;
update_option( 'translatewp_post_id_cache', [ 'sig' => 'other', 'private' => [ $home . '/about/' => 777 ] ] );
pc_check( 10 === pc_read( [ $home . '/about/' ] )[ $home . '/about/' ], 'answers stored under another structure are ignored' );

// A url_to_postid filter is never remembered; outside a cached read nothing is remembered.
TranslationStore::forget_post_ids( 40 );
add_filter( 'url_to_postid', static fn ( $url ) => $url );
pc_read( [ $home . '/about/' ] );
pc_check( false === get_option( TranslationStore::POST_ID_CACHE_OPTION, false ), 'with a url_to_postid filter nothing is remembered' );
$GLOBALS['wp_test_filters']['url_to_postid'] = [];

TranslationStore::resolve_post_id( $home . '/about/' );
pc_check( false === get_option( TranslationStore::POST_ID_CACHE_OPTION, false ), 'outside a cached read nothing is remembered' );

if ( $failures > 0 ) {
	fwrite( STDERR, "TranslationStorePostIdCacheTest failed with $failures assertion(s)\n" );
	exit( 1 );
}

echo "TranslationStorePostIdCacheTest passed\n";
