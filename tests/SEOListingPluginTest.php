<?php

declare(strict_types=1);

// Next to Yoast SEO or Rank Math a listing still gets the hreflang set, and the
// canonical the plugin prints for a listing moves to the requested language.

use TranslateWP\Functionality\SEO;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';
require_once __DIR__ . '/seo-test-stubs.php';

define( 'WPSEO_VERSION', '28.7' );
define( 'RANK_MATH_VERSION', '1.0.230' );

$failures = 0;

function slpp_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

wp_test_reset(
	[
		'languages' => [
			'list' => [
				'en-us' => [ 'locale' => 'en-us', 'slug' => 'en', 'active' => true, 'default' => true ],
				'es-es' => [ 'locale' => 'es-es', 'slug' => 'es', 'active' => true, 'default' => false ],
			],
			'seo'  => [ 'output_hreflang' => true, 'include_x_default' => true ],
		],
	]
);
seo_test_request_language( '' );
$GLOBALS['wp']                        = (object) [ 'request' => 'category/news/page/2', 'query_string' => '' ];
$GLOBALS['wp_test_is_archive']        = true;
$GLOBALS['wp_test_is_paged']          = true;
$GLOBALS['wp_test_queried_object_id'] = 42;
$GLOBALS['wp_test_permalinks'][42]    = 'https://example.com/an-unrelated-post/';

$seo = new SEO( 'translatewp', '1.2.0' );
$seo->register_language_tags();

$hreflang = seo_test_capture( [ $seo, 'add_hreflang_tags' ] );
slpp_check( false !== strpos( $hreflang, 'hreflang="es-ES" href="https://example.com/es/category/news/page/2/"' ), 'A listing next to an SEO plugin carries hreflang, got: ' . $hreflang );
slpp_check( 3 === substr_count( $hreflang, 'rel="alternate"' ), 'Both languages and x-default, got: ' . $hreflang );
slpp_check( '' === seo_test_capture( [ $seo, 'add_canonical_tag' ] ), 'No second canonical next to an SEO plugin' );

seo_test_request_language( 'es-es' );
foreach ( [ 'wpseo_canonical', 'rank_math/frontend/canonical' ] as $hook ) {
	$canonical = apply_filters( $hook, 'https://example.com/category/news/page/2/' );
	slpp_check( 'https://example.com/es/category/news/page/2/' === $canonical, $hook . ' moves a listing canonical to the requested language, got: ' . var_export( $canonical, true ) );
	slpp_check( '' === apply_filters( $hook, '' ), $hook . ' never turns an empty canonical into an address' );
}
seo_test_request_language( '' );
slpp_check( 'https://example.com/category/news/' === apply_filters( 'wpseo_canonical', 'https://example.com/category/news/' ), 'The default-language listing canonical stays bare' );

if ( $failures > 0 ) {
	fwrite( STDERR, "SEOListingPluginTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "SEOListingPluginTest passed\n";
