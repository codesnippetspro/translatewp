<?php

declare(strict_types=1);

use TranslateWP\Components\CrawlerDetection;
use TranslateWP\Components\LanguageUrl;
use TranslateWP\Components\PageExclusion;
use TranslateWP\Components\TranslationStore;
use TranslateWP\Entities\Scripts\TranslateWP;
use TranslateWP\Functionality\CrawlerResponse;
use TranslateWP\Functionality\SEO;
use TranslateWP\Functionality\SignedInResponse;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.0.0' );
}

$failures = 0;

function assert_true( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		$failures++;
	}
}

function WC() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
	return (object) [ 'cart' => new class() {
		public function is_empty(): bool {
			return 0 === (int) ( $GLOBALS['si_cart_items'] ?? 0 );
		}
	} ];
}
function is_checkout(): bool {
	return 'checkout' === ( $GLOBALS['si_screen'] ?? '' );
}
function is_account_page(): bool {
	return 'account' === ( $GLOBALS['si_screen'] ?? '' );
}
function is_cart(): bool {
	return 'cart' === ( $GLOBALS['si_screen'] ?? '' );
}
foreach ( [ 'is_feed', 'is_robots', 'is_favicon', 'is_trackback', 'is_embed', 'wp_is_json_request', 'is_customize_preview' ] as $kind ) {
	// phpcs:ignore Squiz.PHP.Eval.Discouraged -- declares one switchable stub per WordPress conditional.
	eval( "function {$kind}(): bool { return '{$kind}' === ( \$GLOBALS['si_kind'] ?? '' ); }" );
}

const FIREFOX   = 'Mozilla/5.0 (X11; Linux x86_64; rv:130.0) Gecko/20100101 Firefox/130.0';
const GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

const PAGE = '<html lang="de"><head><title>Contact</title></head><body>'
	. '<div id="wpadminbar" class="nojq"><a href="/wp-admin/">Contact</a></div>'
	. '<header><p>Hello Ana</p></header><h1>Contact</h1><p>Call us today.</p><p>A line never translated.</p></body></html>';

const PAIRS = [ 'Contact' => 'Kontakt', 'Call us today.' => 'Rufen Sie uns heute an.' ];

const AUDIENCES = [
	'anonymous visitor'                                => [ '', FIREFOX ],
	'signed-in admin'                                  => [ 'administrator', FIREFOX ],
	'signed-in customer'                               => [ 'customer', FIREFOX ],
	'search engine'                                    => [ '', GOOGLEBOT ],
	'signed-in customer with a crawler user agent'     => [ 'customer', GOOGLEBOT ],
	'signed-in customer a filter classes as a crawler' => [ 'customer', 'filter' ],
];

/** A GET for the contact page in $locale as $audience, with every remote request recorded. */
function seed_request( string $locale, string $audience ): SignedInResponse {
	[ $role, $agent ] = AUDIENCES[ $audience ];
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ],
			'setup'     => [ 'ended' => true ],
			'languages' => [
				'list' => [
					'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
					'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
				],
			],
		]
	);
	$page_id = (int) wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'Contact', 'post_status' => 'publish' ] );
	$GLOBALS['wp_test_permalinks'][ $page_id ]                        = 'https://example.com/contact/';
	$GLOBALS['wp_test_url_to_postid']['https://example.com/contact/'] = $page_id;
	$GLOBALS['wp_test_queried_object_id']                             = $page_id;
	$GLOBALS['wp_test_is_singular']                                   = true;
	$GLOBALS['wp_test_logged_in']                                     = '' !== $role;
	$GLOBALS['wp_test_current_user']                                  = '' !== $role ? 7 : 0;
	$GLOBALS['wp_test_current_user_id']                               = '' !== $role ? 7 : 0;
	$GLOBALS['wp_test_current_user_roles']                            = '' !== $role ? [ $role ] : [];
	$GLOBALS['wp_test_caps']                                          = 'administrator' === $role ? [ 'manage_options' ] : [];
	$GLOBALS['wp_test_is_admin']                                      = false;
	$GLOBALS['wp_test_doing_ajax']                                    = false;
	$GLOBALS['wp_test_doing_cron']                                    = false;
	$GLOBALS['si_screen']                                             = '';
	$GLOBALS['si_cart_items']                                         = 0;
	$GLOBALS['si_kind']                                               = '';
	$GLOBALS['si_requests']                                           = [];
	$GLOBALS['wp_test_after_request']                                 = static function ( string $url ): void {
		$GLOBALS['si_requests'][] = $url;
	};
	$_SERVER['HTTP_USER_AGENT'] = 'filter' === $agent ? FIREFOX : $agent;
	$_SERVER['REQUEST_METHOD']  = 'GET';
	if ( 'filter' === $agent ) {
		wp_test_set_filter( 'translatewp_is_crawler', static fn (): bool => true );
	}
	unset( $_GET[ SignedInResponse::EDIT_MODE_PARAM ] );
	LanguageUrl::set_requested_locale( $locale );
	SignedInResponse::reset();
	SignedInResponse::$headers = static fn (): array => [];
	CrawlerResponse::reset();
	TranslationStore::flush_read_cache();

	return new SignedInResponse( 'translatewp', TRANSLATEWP_VERSION );
}

function shop_screen( string $screen ): void {
	$GLOBALS['si_screen']     = 'cart with an item' === $screen ? 'cart' : ( 'empty cart' === $screen ? 'cart' : $screen );
	$GLOBALS['si_cart_items'] = 'cart with an item' === $screen ? 1 : 0;
	SignedInResponse::reset();
	CrawlerResponse::reset();
}

/** Stores answered translations for the contact page in German, and optionally segments still pending. */
function store_translation( array $pairs, array $pending = [] ): void {
	$segments = [];
	$answers  = [];
	$index    = 0;
	foreach ( $pairs as $source => $translated ) {
		$hash             = 'h' . ( ++$index );
		$segments[]       = [ 'hash' => $hash, 'markerPayload' => '⟪item_0001⟫' . $source ];
		$answers[ $hash ] = '⟪item_0001⟫' . $translated;
	}
	TranslationStore::record_pending( 'https://example.com/contact/', 0, 'de', 'en', $segments );
	TranslationStore::resolve_pending(
		'https://example.com/contact/',
		0,
		'de',
		static fn( string $locale, array $hashes ): array => array_intersect_key( $answers, array_flip( $hashes ) )
	);
	if ( $pending ) {
		$waiting = [];
		foreach ( $pending as $source ) {
			$waiting[] = [ 'hash' => 'p' . ( ++$index ), 'markerPayload' => '⟪item_0001⟫' . $source ];
		}
		TranslationStore::record_pending( 'https://example.com/contact/', 0, 'de', 'en', $waiting );
	}
	TranslationStore::flush_read_cache();
	$GLOBALS['si_requests']             = [];
	$GLOBALS['wp_test_remote_get_urls'] = [];
}

function nothing_sent( string $who ): void {
	assert_true( [] === $GLOBALS['si_requests'] && [] === $GLOBALS['wp_test_remote_get_urls'], "{$who}: nothing may leave the site, sent " . wp_json_encode( array_merge( $GLOBALS['si_requests'], $GLOBALS['wp_test_remote_get_urls'] ) ) );
}

function script_context(): array {
	$script = ( new TranslateWP( 'translatewp', TRANSLATEWP_VERSION ) )->frontend_data();
	preg_match( '/window\.TranslateWP = (\{.*\});/s', (string) $script, $match );

	return (array) ( json_decode( $match[1] ?? '{}', true )['context'] ?? [] );
}

/** How many output buffers $start opens; they are closed again. */
function buffers_opened( callable $start ): int {
	$level = ob_get_level();
	$start();
	$opened = ob_get_level() - $level;
	while ( ob_get_level() > $level ) {
		ob_end_clean();
	}

	return $opened;
}

/** Runs $body inside the response's buffer, inside a capturing buffer, and returns what reached the visitor. */
function through_buffer( SignedInResponse $response, callable $body ): string {
	ob_start();
	$level = ob_get_level();
	$response->start();
	$body();
	while ( ob_get_level() > $level ) {
		ob_end_flush();
	}

	return (string) ob_get_clean();
}

/** Everything the site keeps: options, posts with their meta (the translation stores and pending lists), transients. */
function site_state(): string {
	return serialize(
		[
			$GLOBALS['wp_test_options_store'] ?? [],
			$GLOBALS['wp_test_raw_options'] ?? [],
			$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] ?? [],
			$GLOBALS['wp_test_transients'] ?? [],
		]
	);
}

// A constant can be defined once per process, so each one is checked in a process of its own.
$constant = (string) getenv( 'TWP_SIGNED_IN_CONSTANT' );
if ( '' !== $constant ) {
	seed_request( 'de', 'signed-in admin' );
	if ( 'none' !== $constant ) {
		define( $constant, true );
	}
	exit( SignedInResponse::is_active() ? 10 : 20 );
}

// --- What each audience gets: an ordinary page and the shop personal screens, in a translation language ---
// [ site translates, crawler response, runtime sent, runtime personal, runtime told the site translates ]
$ordinary = [
	'anonymous visitor'                                => [ false, false, true, false, false ],
	'signed-in admin'                                  => [ true, false, true, true, true ],
	'signed-in customer'                               => [ true, false, true, true, true ],
	'search engine'                                    => [ false, true, false, null, null ],
	'signed-in customer with a crawler user agent'     => [ true, false, true, true, true ],
	'signed-in customer a filter classes as a crawler' => [ true, false, true, true, true ],
];
$personal = [
	'anonymous visitor'                                => [ false, false, true, true, false ],
	'signed-in admin'                                  => [ false, false, true, true, false ],
	'signed-in customer'                               => [ false, false, true, true, false ],
	'search engine'                                    => [ false, true, false, null, null ],
	'signed-in customer with a crawler user agent'     => [ false, false, true, true, false ],
	'signed-in customer a filter classes as a crawler' => [ false, false, true, true, false ],
];
foreach ( [ 'ordinary page' => $ordinary, 'empty cart' => $ordinary, 'checkout' => $personal, 'account' => $personal, 'cart with an item' => $personal ] as $screen => $rows ) {
	foreach ( $rows as $audience => [ $site, $crawler, $runtime, $is_personal, $told ] ) {
		$response = seed_request( 'de', $audience );
		store_translation( PAIRS, [ 'A line never translated.' ] );
		if ( 'ordinary page' !== $screen ) {
			shop_screen( $screen );
		}
		$who = "{$audience}, {$screen}";
		assert_true( $site === SignedInResponse::is_active(), "{$who}: the site " . ( $site ? 'translates the page' : 'leaves the page to the existing path' ) );
		assert_true( $crawler === CrawlerResponse::is_active(), "{$who}: the crawler response is " . ( $crawler ? 'kept' : 'not used' ) );
		assert_true( ( $site ? 1 : 0 ) === buffers_opened( [ $response, 'start' ] ), "{$who}: the signed-in buffer is " . ( $site ? 'opened' : 'not opened' ) );
		assert_true( ( $crawler ? 1 : 0 ) === buffers_opened( [ new CrawlerResponse( 'translatewp', TRANSLATEWP_VERSION ), 'start' ] ), "{$who}: the crawler buffer is " . ( $crawler ? 'opened' : 'not opened' ) );
		assert_true( $runtime === ( new TranslateWP( 'translatewp', TRANSLATEWP_VERSION ) )->conditions(), "{$who}: the browser runtime is " . ( $runtime ? 'sent' : 'not sent' ) );
		if ( $runtime ) {
			$context = script_context();
			assert_true( $is_personal === ( $context['personal'] ?? null ), "{$who}: the runtime is " . ( $is_personal ? 'local-only' : 'the visitor runtime' ) );
			assert_true( $told === ( $context['server_translates'] ?? null ), "{$who}: the runtime is " . ( $told ? 'told the site translates' : 'not told the site translates' ) );
		}
		if ( $site ) {
			$html = $response->render( PAGE );
			assert_true( false !== strpos( $html, '<h1>Kontakt</h1><p>Rufen Sie uns heute an.</p>' ), "{$who}: the stored translations are shown, got " . $html );
		}
		if ( 0 === strpos( $audience, 'signed-in' ) ) {
			nothing_sent( $who );
		}
	}
}

// --- What a signed-in ordinary page shows ---
$response = seed_request( 'de', 'signed-in customer' );
store_translation( PAIRS );
$html = $response->render( PAGE );
assert_true( false !== strpos( $html, '<p>A line never translated.</p>' ), 'A text the site has no translation for stays as written' );
assert_true( false !== strpos( $html, '<p>Hello Ana</p>' ), "A person's own greeting stays as written" );
assert_true( false !== strpos( $html, '<div id="wpadminbar" translate="no" class="nojq"><a href="/wp-admin/">Contact</a></div>' ), 'The admin bar is left as WordPress drew it, got ' . $html );
nothing_sent( 'A signed-in ordinary page' );

$response = seed_request( 'de', 'signed-in customer' );
$page_id  = (int) $GLOBALS['wp_test_queried_object_id'];
$cached   = 'twp_crawler_lookup_' . md5( $page_id . '|de|' . TranslationStore::cache_generation_for( 'de' ) );
set_transient( $cached, [ 'map' => [ 'Call us today.' => 'Rufen Sie uns heute an.' ], 'complete' => false ], 600 );
$GLOBALS['si_requests'] = [];
$html                   = $response->render( PAGE );
assert_true( false !== strpos( $html, '<p>Rufen Sie uns heute an.</p>' ) && false !== strpos( $html, '<h1>Contact</h1>' ), 'A page map looked up earlier is applied as far as it goes, got ' . $html );
nothing_sent( 'A signed-in page with only a cached map' );

$response = seed_request( 'de', 'signed-in customer' );
set_transient( 'twp_crawler_shared_' . md5( 'de|' . TranslationStore::cache_generation_for( 'de' ) ), [ 'map' => [ 'Call us today.' => 'Rufen Sie uns heute an.' ], 'built' => time() ], 600 );
$html = $response->render( PAGE );
assert_true( false !== strpos( $html, '<p>Rufen Sie uns heute an.</p>' ), 'The texts the site shares between its pages are applied, got ' . $html );
nothing_sent( 'A signed-in page with only shared texts' );

$response = seed_request( 'de', 'signed-in customer' );
assert_true( PAGE === $response->render( PAGE ), 'With nothing stored, the page is served as written' );
nothing_sent( 'A signed-in page with nothing stored' );

$response = seed_request( 'de', 'signed-in customer' );
$GLOBALS['wp_test_is_archive']  = true;
$GLOBALS['wp_test_is_singular'] = false;
set_transient( 'twp_crawler_lookup_' . md5( '0|de|' . TranslationStore::cache_generation_for( 'de' ) ), [ 'map' => [ 'Contact' => 'Not this page' ], 'complete' => true ], 600 );
assert_true( PAGE === $response->render( PAGE ), 'A listing has no page map of its own, whatever is cached under no post' );
set_transient( 'twp_crawler_shared_' . md5( 'de|' . TranslationStore::cache_generation_for( 'de' ) ), [ 'map' => [ 'Call us today.' => 'Rufen Sie uns heute an.' ], 'built' => time() ], 600 );
$html = $response->render( PAGE );
assert_true( false !== strpos( $html, '<p>Rufen Sie uns heute an.</p>' ) && false !== strpos( $html, '<h1>Contact</h1>' ), 'A listing gets the texts the site shares between its pages, got ' . $html );
nothing_sent( 'A signed-in listing' );

$response = seed_request( 'de', 'signed-in customer' );
store_translation( PAIRS );
wp_test_set_filter(
	'translatewp_pro_addon_active',
	static function (): bool {
		throw new RuntimeException( 'another plugin failed' );
	}
);
assert_true( PAGE === $response->render( PAGE ), 'A failure while translating leaves the page exactly as written' );

// --- A signed-in page view records nothing: the store, the pending list, options and transients stay as they were ---
foreach ( [ 'signed-in admin', 'signed-in customer', 'signed-in customer with a crawler user agent' ] as $audience ) {
	foreach ( [ 'page view', 'editor page view' ] as $view ) {
		$response = seed_request( 'de', $audience );
		store_translation( PAIRS, [ 'A line never translated.' ] );
		if ( 'editor page view' === $view ) {
			$_GET[ SignedInResponse::EDIT_MODE_PARAM ] = '1';
			SignedInResponse::reset();
		}
		$before = site_state();
		( new CrawlerResponse( 'translatewp', TRANSLATEWP_VERSION ) )->start();
		$out = through_buffer( $response, static function (): void {
			echo PAGE;
		} );
		( new TranslateWP( 'translatewp', TRANSLATEWP_VERSION ) )->frontend_data();
		$who = "{$audience}, {$view}";
		assert_true( false !== strpos( $out, 'Hello Ana' ), "{$who}: the page with the greeting was served" );
		assert_true( $before === site_state(), "{$who}: nothing is recorded on the site" );
		assert_true( false === strpos( site_state(), 'Hello Ana' ), "{$who}: the greeting is not kept anywhere on the site" );
		assert_true( 1 === TranslationStore::pending_count( 'https://example.com/contact/', 'de' ), "{$who}: the pending list is as it was" );
		assert_true( PAIRS == TranslationStore::for_url( 'https://example.com/contact/', 'de' ), "{$who}: the translation store is as it was" );
		nothing_sent( $who );
		unset( $_GET[ SignedInResponse::EDIT_MODE_PARAM ] );
	}
}

// --- Finding: the switch from a source-language page loads the translated address ---
foreach ( [ 'signed-in admin', 'signed-in customer' ] as $audience ) {
	seed_request( '', $audience );
	assert_true( ! SignedInResponse::is_active() && true === ( script_context()['server_translates'] ?? null ), "{$audience}, source language: not translated, and the runtime is told to load a translated address" );
	shop_screen( 'checkout' );
	assert_true( false === ( script_context()['server_translates'] ?? null ), "{$audience}, source-language checkout: the runtime switches in place as before" );
}
seed_request( '', 'anonymous visitor' );
assert_true( false === ( script_context()['server_translates'] ?? null ), 'An anonymous source page switches in place as before' );

// --- Finding: the buffer, through PHP's own output buffering ---
$response = seed_request( 'de', 'signed-in customer' );
store_translation( PAIRS );
$translated = '<h1>Kontakt</h1><p>Rufen Sie uns heute an.</p>';

$out = through_buffer( $response, static function (): void {
	echo PAGE;
} );
assert_true( false !== strpos( $out, $translated ), 'A whole page that reaches the end of the buffer is translated, got ' . $out );

$out = through_buffer( $response, static function (): void {
	echo 'Discarded by another plugin';
	ob_clean();
	echo PAGE;
} );
assert_true( false === strpos( $out, 'Discarded' ) && false !== strpos( $out, $translated ), 'Output another plugin cleaned away never comes back, and the page after it is translated, got ' . $out );

$out = through_buffer( $response, static function (): void {
	echo '<!-- sent early -->';
	ob_flush();
	echo PAGE;
} );
assert_true( '<!-- sent early -->' . PAGE === $out, 'Output flushed early is passed on at once and the rest follows as written, got ' . $out );

$passed = '';
ob_start(
	static function ( string $chunk ) use ( &$passed ): string {
		$passed .= $chunk;

		return '';
	},
	1
);
$response->start();
echo '<!-- sent early -->';
ob_flush();
$at_flush = $passed;
ob_end_flush();
ob_end_clean();
assert_true( '<!-- sent early -->' === $at_flush, 'A flush hands its bytes to the next buffer when it happens, not at the end, got ' . wp_json_encode( $at_flush ) );

$out = through_buffer( $response, static function (): void {
	echo substr( PAGE, 0, 60 );
	ob_flush();
	echo substr( PAGE, 60 );
} );
assert_true( PAGE === $out, 'A page streamed in parts passes as it came, got ' . $out );

$out = through_buffer( $response, static function (): void {
	echo PAGE;
	ob_end_clean();
} );
assert_true( '' === $out, 'A buffer another plugin ended clean outputs nothing, got ' . $out );

$taken = '';
$out   = through_buffer( $response, static function () use ( &$taken ): void {
	echo PAGE;
	$taken = (string) ob_get_clean();
} );
assert_true( '' === $out && PAGE === $taken, 'A plugin taking the buffer gets the page as written' );

$download = "%PDF-1.7\n<html>Contact</html>";
$out      = through_buffer( $response, static function () use ( $download ): void {
	echo $download;
} );
assert_true( $download === $out, 'Output that is not an HTML document passes as it came, got ' . $out );

$out = through_buffer( $response, static function (): void {
	echo "<!DOCTYPE html>\n" . PAGE;
} );
assert_true( 0 === strpos( $out, "<!DOCTYPE html>\n<html" ) && false !== strpos( $out, $translated ), 'A page that starts with its doctype is translated, got ' . $out );

$cut_short = substr( PAGE, 0, -strlen( '</body></html>' ) );
$out       = through_buffer( $response, static function () use ( $cut_short ): void {
	echo $cut_short;
} );
assert_true( $cut_short === $out, 'A document cut short before its end passes as it came, got ' . $out );

$fragment = '<div><h1>Contact</h1></div>';
$out      = through_buffer( $response, static function () use ( $fragment ): void {
	echo $fragment;
} );
assert_true( $fragment === $out, 'An HTML fragment passes as it came, got ' . $out );

// --- Finding: only a response that ends as an HTML page is translated; the headers are read when the buffer ends ---
$out = through_buffer( $response, static function (): void {
	echo PAGE;
	SignedInResponse::$headers = static fn (): array => [ 'Content-Type: text/html; charset=UTF-8', 'Content-Disposition: attachment; filename="report.html"' ];
} );
assert_true( PAGE === $out, 'An HTML file sent as a download, its headers set after the buffer opened, passes as it came, got ' . $out );

$out = through_buffer( $response, static function (): void {
	echo PAGE;
	SignedInResponse::$headers = static fn (): array => [ 'content-type: application/octet-stream' ];
} );
assert_true( PAGE === $out, 'A response declared as another type passes as it came, got ' . $out );

$out = through_buffer( $response, static function (): void {
	echo PAGE;
	SignedInResponse::$headers = static fn (): array => [ 'Content-Type: application/json', 'Content-Type: text/html; charset=UTF-8', 'Content-Disposition: inline' ];
} );
assert_true( false !== strpos( $out, $translated ), 'A response whose last declared type is an HTML page, shown inline, is translated, got ' . $out );
SignedInResponse::$headers = static fn (): array => [];

// --- Finding: requests that are not a page are left alone ---
foreach ( [ 'is_feed' => 'A feed', 'is_robots' => 'robots.txt', 'is_favicon' => 'The favicon', 'is_trackback' => 'A trackback', 'is_embed' => 'An embed', 'wp_is_json_request' => 'A JSON request' ] as $kind => $name ) {
	seed_request( 'de', 'signed-in admin' );
	$GLOBALS['si_kind'] = $kind;
	assert_true( ! SignedInResponse::is_active(), "{$name} is left alone" );
}
foreach ( [ 'wp_test_doing_ajax' => 'An AJAX request', 'wp_test_doing_cron' => 'A cron run', 'wp_test_is_admin' => 'An admin screen' ] as $flag => $name ) {
	seed_request( 'de', 'signed-in admin' );
	$GLOBALS[ $flag ] = true;
	assert_true( ! SignedInResponse::is_active(), "{$name} is left alone" );
}
foreach ( [ 'none' => 10, 'REST_REQUEST' => 20, 'XMLRPC_REQUEST' => 20 ] as $name => $expected ) {
	exec( 'TWP_SIGNED_IN_CONSTANT=' . escapeshellarg( $name ) . ' ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' 2>&1', $output, $code );
	assert_true( $expected === $code, 'none' === $name ? 'The page is translated when no request constant is set' : "A {$name} request is left alone" );
}
seed_request( 'de', 'signed-in admin' );
$_SERVER['REQUEST_METHOD'] = 'POST';
assert_true( ! SignedInResponse::is_active(), 'A form post is left alone' );
seed_request( 'de', 'signed-in admin' );
$_SERVER['REQUEST_METHOD'] = 'HEAD';
assert_true( SignedInResponse::is_active(), 'A HEAD request is treated as the page' );
seed_request( 'de', 'signed-in admin' );
$GLOBALS['wp_test_is_preview'] = true;
assert_true( ! SignedInResponse::is_active(), 'A preview is left as written' );
seed_request( 'de', 'signed-in admin' );
$GLOBALS['si_kind'] = 'is_customize_preview';
assert_true( ! SignedInResponse::is_active(), 'A Customizer preview is left as written' );
seed_request( 'de', 'signed-in admin' );
update_post_meta( (int) $GLOBALS['wp_test_queried_object_id'], PageExclusion::META_KEY, '1' );
assert_true( ! SignedInResponse::is_active() && false === ( script_context()['server_translates'] ?? null ), 'A page excluded from translation is left as written' );

// --- Finding: signed in beats crawler classification; no crawler path, no remote call ---
foreach ( [ 'signed-in customer with a crawler user agent', 'signed-in customer a filter classes as a crawler' ] as $audience ) {
	$response = seed_request( 'de', $audience );
	store_translation( PAIRS, [ 'A line never translated.' ] );
	assert_true( CrawlerDetection::is_crawler( (string) $_SERVER['HTTP_USER_AGENT'] ) && ! CrawlerDetection::is_crawler_request(), "{$audience}: the browser reads as a crawler, the request does not" );
	if ( CrawlerResponse::is_active() ) {
		( new CrawlerResponse( 'translatewp', TRANSLATEWP_VERSION ) )->render( PAGE );
	}
	nothing_sent( $audience );
}
seed_request( 'de', 'search engine' );
assert_true( CrawlerDetection::is_crawler_request(), 'A search engine that is not signed in is still a crawler request' );

// --- Finding: the editor gets the page as written, with the page's stored texts for the browser to apply ---
$response = seed_request( 'de', 'signed-in admin' );
store_translation( PAIRS );
assert_true( [] === SignedInResponse::editor_texts() && [] === ( script_context()['site_texts'] ?? null ), 'Without the edit parameter no stored texts travel in the page' );
$_GET[ SignedInResponse::EDIT_MODE_PARAM ] = '1';
SignedInResponse::reset();
assert_true( ! SignedInResponse::is_active() && 0 === buffers_opened( [ $response, 'start' ] ), 'A page opened for the editor is served as written' );
$context = script_context();
assert_true( PAIRS == array_intersect_key( (array) ( $context['site_texts'] ?? [] ), PAIRS ), 'The editor\'s runtime gets the stored texts: ' . wp_json_encode( $context['site_texts'] ?? null ) );
assert_true( false === ( $context['server_translates'] ?? null ) && true === ( $context['personal'] ?? null ), 'The editor\'s runtime is local-only and enters edit mode in place' );
nothing_sent( 'The editor page' );
shop_screen( 'checkout' );
assert_true( [] === SignedInResponse::editor_texts(), 'A shop personal screen carries no stored texts' );
shop_screen( '' );
update_post_meta( (int) $GLOBALS['wp_test_queried_object_id'], PageExclusion::META_KEY, '1' );
assert_true( [] === SignedInResponse::editor_texts(), 'An excluded page carries no stored texts' );

$response = seed_request( 'de', 'signed-in customer' );
store_translation( PAIRS );
$_GET[ SignedInResponse::EDIT_MODE_PARAM ] = '1';
assert_true( ! array_key_exists( 'site_texts', script_context() ), 'A customer with the edit parameter gets no stored texts in the page' );
$response = seed_request( 'de', 'anonymous visitor' );
store_translation( PAIRS );
$_GET[ SignedInResponse::EDIT_MODE_PARAM ] = '1';
assert_true( [] === SignedInResponse::editor_texts() && ! array_key_exists( 'site_texts', script_context() ), 'A visitor with the edit parameter gets no stored texts' );
$response = seed_request( '', 'signed-in admin' );
$_GET[ SignedInResponse::EDIT_MODE_PARAM ] = '1';
assert_true( [] === SignedInResponse::editor_texts(), 'The source language has no stored texts to carry' );
unset( $_GET[ SignedInResponse::EDIT_MODE_PARAM ] );

// --- The signed-in response stays out of page caches, and its buffer opens after every other plugin's ---
assert_true( ! defined( 'DONOTCACHEPAGE' ), 'Nothing told page caches anything before a page was prepared' );
foreach ( [ 'de', '' ] as $locale ) {
	foreach ( [ 'signed-in admin', 'signed-in customer' ] as $audience ) {
		seed_request( $locale, $audience );
		$GLOBALS['wp_test_sent_headers']         = [];
		$GLOBALS['wp_test_action_registrations'] = [];
		$seo    = new SEO( 'translatewp', TRANSLATEWP_VERSION );
		$wired  = array_values( array_filter( $GLOBALS['wp_test_action_registrations'], static fn ( array $hook ): bool => 'template_redirect' === $hook['tag'] && [ $seo, 'prevent_personalized_page_caching' ] === $hook['callback'] ) );
		$where  = '' === $locale ? 'source-language page' : 'translated page';
		assert_true( 1 === count( $wired ), "{$audience}, {$where}: the cache rule runs when the page is prepared" );
		if ( $wired ) {
			call_user_func( $wired[0]['callback'] );
		}
		assert_true( [ 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' ] === array_values( array_filter( $GLOBALS['wp_test_sent_headers'], static fn ( string $header ): bool => 0 === stripos( $header, 'cache-control:' ) ) ), "{$audience}, {$where}: sent private and no-store, sent " . wp_json_encode( $GLOBALS['wp_test_sent_headers'] ) );
		assert_true( defined( 'DONOTCACHEPAGE' ) && true === DONOTCACHEPAGE, "{$audience}, {$where}: page cache plugins are told not to store it" );
	}
}
seed_request( 'de', 'signed-in admin' );
$GLOBALS['wp_test_action_registrations'] = [];
$response = new SignedInResponse( 'translatewp', TRANSLATEWP_VERSION );
$wired    = array_values( array_filter( $GLOBALS['wp_test_action_registrations'], static fn ( array $hook ): bool => 'template_redirect' === $hook['tag'] && [ $response, 'start' ] === $hook['callback'] ) );
assert_true( 1 === count( $wired ) && PHP_INT_MAX === ( $wired[0]['priority'] ?? 0 ), 'The signed-in buffer opens last when the page is prepared, after every other plugin\'s' );

LanguageUrl::set_requested_locale( '' );
unset( $_SERVER['HTTP_USER_AGENT'], $GLOBALS['wp_test_after_request'] );

if ( $failures > 0 ) {
	fwrite( STDERR, "SignedInResponseTest: {$failures} assertion(s) failed\n" );
	exit( 1 );
}

echo "SignedInResponseTest: all assertions passed\n";
