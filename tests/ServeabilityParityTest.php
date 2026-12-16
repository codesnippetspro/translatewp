<?php
/**
 * A page's stored profile gives the same counts, and the same rule, as translating the page.
 *
 * @package TranslateWP
 */

declare(strict_types=1);

use TranslateWP\Components\PageTextTranslator;
use TranslateWP\Functionality\CrawlerResponse;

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

function sp_text( int $n, int $length ): string {
	return substr( str_pad( 'T' . $n . 'x', $length, 'abcdefghij' ), 0, $length );
}

function sp_page( int $covered, int $length, array $missing_lengths, bool $heading_translated = true ): array {
	$pairs = $heading_translated ? [ 'Contact' => 'Kontakt' ] : [];
	$body  = '<h1>' . ( $heading_translated ? 'Contact' : 'Untranslated heading' ) . '</h1>';
	for ( $n = 0; $n < $covered; $n++ ) {
		$pairs[ sp_text( $n, $length ) ] = 'DE ' . sp_text( $n, $length );
		$body                           .= '<p>' . sp_text( $n, $length ) . '</p>';
	}
	foreach ( $missing_lengths as $n => $missing_length ) {
		$body .= '<p>' . sp_text( 1000 + $n, $missing_length ) . '</p>';
	}

	return [ '<html><head><title>Contact</title></head><body>' . $body . '</body></html>', $pairs ];
}

$GLOBALS['wp_test_options']['blogname'] = 'Example Shop';
$cases = [
	'a few small gaps'        => sp_page( 40, 60, [ 10, 12, 8 ] ),
	'eight gaps'              => sp_page( 40, 60, array_fill( 0, 8, 5 ) ),
	'nine gaps'               => sp_page( 40, 60, array_fill( 0, 9, 5 ) ),
	'just under 5%'           => sp_page( 19, 50, [ 50 ] ),
	'just over 5%'            => sp_page( 19, 50, [ 51 ] ),
	'heading missing'         => sp_page( 40, 60, [ 10 ], false ),
	'one long gap'            => sp_page( 40, 60, [ 400 ] ),
	'nine gaps on a long page' => sp_page( 80, 60, array_fill( 0, 9, 4 ) ),
	'complete'                => sp_page( 5, 30, [] ),
	'nothing translated'      => [ '<h1>Only</h1><p>Nothing here</p>', [] ],
	'title only'              => [ '<title>Contact - Example Shop</title><p>Untranslated body</p>', [ 'Contact' => 'Kontakt', 'Example Shop' => 'Beispielladen' ] ],
	'title whole'             => [ '<title>Contact us</title><h1>Contact us</h1>', [ 'Contact us' => 'Kontaktieren Sie uns' ] ],
	'hidden text'             => [ '<h1>Contact</h1><div hidden><p>Hidden gap</p></div><p style="display:none">Gone</p><p aria-hidden="true">Quiet</p><p>Shown</p>', [ 'Contact' => 'Kontakt', 'Shown' => 'Gezeigt' ] ],
	'opted out and skipped'   => [ '<h1>Contact</h1><p translate="no">Brand</p><p class="translatewp-no-translate">Name</p><script>var a = "x";</script><code>x = 1</code><p>Shown</p>', [ 'Contact' => 'Kontakt' ] ],
	'same source and target'  => [ '<h1>Contact</h1><p>Hotel</p><p>Menu</p>', [ 'Contact' => 'Kontakt', 'Hotel' => 'Hotel', 'Menu' => 'Menü' ] ],
	'entities and spaces'     => [ "<h1>Caf&eacute;  &amp;  Bar</h1><p>  Fish\n  &amp; chips </p><p>Tom&#39;s</p>", [ 'Café & Bar' => 'Café & Bar DE', 'Fish & chips' => 'Fisch und Pommes' ] ],
	'addresses'               => [ '<h1>Write</h1><p>info@example.com</p><p>https://example.com/x</p><p>Hello</p>', [ 'Write' => 'Schreiben' ] ],
	'nested heading'          => [ '<h1><span>Not translated</span></h1><h2>Other</h2>', [] ],
];

foreach ( $cases as $name => [ $html, $map ] ) {
	$translated = PageTextTranslator::translate( $html, $map );
	$profile    = PageTextTranslator::profile( $html );
	$stored     = PageTextTranslator::coverage( $profile, $map );
	$counts     = static fn ( array $result ): array => array_diff_key( $result, [ 'html' => true, 'missing_texts' => true ] );
	sp_check( $counts( $translated ) === $counts( $stored ), "$name: the profile counts as the page does: " . wp_json_encode( [ $counts( $translated ), $counts( $stored ) ] ) );
	sp_check( CrawlerResponse::coverage_rule( $translated ) === CrawlerResponse::coverage_rule( $stored ), "$name: and gives the same rule: " . CrawlerResponse::coverage_rule( $translated ) . ' / ' . CrawlerResponse::coverage_rule( $stored ) );
	foreach ( array_merge( array_keys( $map ), [ 'Untranslated heading', 'Nothing here', 'Hidden gap', 'Untranslated body' ] ) as $text ) {
		if ( false === strpos( (string) $text, 'Contact' ) && '' !== (string) $text ) {
			sp_check( false === strpos( (string) wp_json_encode( array_map( static fn ( array $entry ): array => array_diff_key( $entry, [ 't' => true ] ), $profile ) ), (string) $text ), "$name: the profile keeps no page text outside the title: $text" );
		}
	}
}

sp_check( [ '' ] === array_unique( array_map( static fn ( array $entry ): string => isset( $entry['x'] ) ? 'x' : '', PageTextTranslator::profile( '<p>Hello</p><p>World</p>' ) ) ), 'a stored profile carries no text of its own' );
$cases_rules = array_map( static fn ( array $case ): string => CrawlerResponse::coverage_rule( PageTextTranslator::coverage( PageTextTranslator::profile( $case[0] ), $case[1] ) ), $cases );
sp_check( [ 'tolerated', 'tolerated', 'nodes', 'tolerated', 'share', 'heading', 'share', 'nodes', 'complete', '' ] === array_slice( array_values( $cases_rules ), 0, 10 ), 'the stored rules are the crawler limits: ' . wp_json_encode( $cases_rules ) );

if ( $failures > 0 ) {
	fwrite( STDERR, "ServeabilityParityTest failed with $failures assertion(s)\n" );
	exit( 1 );
}
echo "ServeabilityParityTest passed\n";
