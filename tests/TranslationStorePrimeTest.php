<?php

declare(strict_types=1);

// Visitor addresses are resolved to posts together: an address is resolved at once only when exactly one published post has that
// permalink, every other address goes through url_to_postid() as before, and both ways give the same ids.

use TranslateWP\Components\TranslationStore;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function sp_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ] ] );

$home = 'https://example.com';
// Posts: 10 and 11 are unique; 20 and 21 share a permalink; 30 is a child page.
$permalinks = [
	10 => $home . '/about/',
	11 => $home . '/blog/hello-world/',
	20 => $home . '/same/',
	21 => $home . '/same/',
	30 => $home . '/company/team/',
];
TranslationStore::$permalink_lookup = static function ( array $slugs ) use ( $permalinks ): array {
	$GLOBALS['sp_lookups'][] = $slugs;

	return array_filter( $permalinks, static fn ( string $link ): bool => in_array( basename( rtrim( $link, '/' ) ), $slugs, true ) );
};
// What url_to_postid() answers for each address.
$GLOBALS['wp_test_url_to_postid'] = [
	$home . '/about/'             => 10,
	$home . '/blog/hello-world/'  => 11,
	$home . '/same/'              => 20,
	$home . '/company/team/'      => 30,
	$home . '/about/?page=2'      => 10,
	$home . '/unknown/'           => 0,
];
$urls = [
	$home . '/about/',
	$home . '/blog/hello-world/',
	$home . '/same/',
	$home . '/company/team/',
	$home . '/about/?page=2',
	$home . '/unknown/',
	'https://other.example.org/about/',
	$home . '/',
];

$plain = [];
$GLOBALS['wp_test_url_to_postid_calls'] = [];
TranslationStore::with_cached_reads(
	static function () use ( $urls, &$plain ): void {
		foreach ( $urls as $url ) {
			$plain[ $url ] = TranslationStore::resolve_post_id( $url );
		}
	}
);
$plain_calls = count( $GLOBALS['wp_test_url_to_postid_calls'] );

$primed = [];
$GLOBALS['wp_test_url_to_postid_calls'] = [];
$GLOBALS['sp_lookups']                  = [];
TranslationStore::with_cached_reads(
	static function () use ( $urls, &$primed ): void {
		TranslationStore::prime_post_ids( $urls );
		foreach ( $urls as $url ) {
			$primed[ $url ] = TranslationStore::resolve_post_id( $url );
		}
	}
);
$primed_calls = $GLOBALS['wp_test_url_to_postid_calls'];

sp_check( $plain === $primed, 'priming gives the same ids as resolving one by one: ' . wp_json_encode( $plain ) . ' vs ' . wp_json_encode( $primed ) );
sp_check( count( $primed_calls ) < $plain_calls, 'priming saves url_to_postid calls: ' . $plain_calls . ' vs ' . count( $primed_calls ) );
sp_check( ! in_array( $home . '/about/', $primed_calls, true ) && ! in_array( $home . '/blog/hello-world/', $primed_calls, true ) && ! in_array( $home . '/company/team/', $primed_calls, true ), 'an address with exactly one post at its permalink is not looked up again' );
sp_check( in_array( $home . '/same/', $primed_calls, true ), 'two posts with one permalink are left to url_to_postid' );
sp_check( in_array( $home . '/about/?page=2', $primed_calls, true ) && in_array( $home . '/unknown/', $primed_calls, true ) && in_array( 'https://other.example.org/about/', $primed_calls, true ), 'an address with a query, an unknown address and another host are left to url_to_postid' );
sp_check( 1 === count( $GLOBALS['sp_lookups'] ), 'the posts are looked for in one go' );

// Outside a cached read, or with a url_to_postid filter, nothing is primed.
$GLOBALS['sp_lookups'] = [];
TranslationStore::prime_post_ids( $urls );
sp_check( [] === $GLOBALS['sp_lookups'], 'outside a cached read nothing is looked up' );
add_filter( 'url_to_postid', static fn ( $url ) => $url );
TranslationStore::with_cached_reads( static fn () => TranslationStore::prime_post_ids( $urls ) );
sp_check( [] === $GLOBALS['sp_lookups'], 'with a url_to_postid filter nothing is primed' );

TranslationStore::$permalink_lookup = null;

if ( $failures > 0 ) {
	fwrite( STDERR, "TranslationStorePrimeTest failed with $failures assertion(s)\n" );
	exit( 1 );
}

echo "TranslationStorePrimeTest passed\n";
