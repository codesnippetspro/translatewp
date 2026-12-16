<?php

declare(strict_types=1);

// A crawler is served the translation when only a few texts of the page have
// none: at most 5% of the text, at most 8 texts, the main heading translated.
// Anything more and it gets the original page with a Retry-After.

use TranslateWP\Components\CrawlerOutcomes;
use TranslateWP\Components\LanguageUrl;
use TranslateWP\Components\PageTextTranslator;
use TranslateWP\Components\TranslationStore;
use TranslateWP\Functionality\CrawlerResponse;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function cc_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

/** A text of exactly $length characters, made of letters, unique per $n. */
function cc_text( int $n, int $length ): string {
	return substr( str_pad( 'T' . $n . 'x', $length, 'abcdefghij' ), 0, $length );
}

/**
 * A page with a heading, $covered paragraphs of $length characters that have a translation
 * and the given missing paragraphs; returns [ html, store pairs ].
 */
function cc_page( int $covered, int $length, array $missing_lengths, bool $heading_translated = true ): array {
	$pairs = [];
	$body  = '<h1>' . ( $heading_translated ? 'Contact' : 'Untranslated heading' ) . '</h1>';
	if ( $heading_translated ) {
		$pairs['Contact'] = 'Kontakt';
	}
	for ( $n = 0; $n < $covered; $n++ ) {
		$text           = cc_text( $n, $length );
		$pairs[ $text ] = 'DE ' . $text;
		$body          .= '<p>' . $text . '</p>';
	}
	foreach ( $missing_lengths as $n => $missing_length ) {
		$body .= '<p>' . cc_text( 1000 + $n, $missing_length ) . '</p>';
	}

	return [ '<html lang="de"><head><title>Contact</title><link rel="canonical" href="https://example.com/de/contact/" /></head><body>' . $body . '</body></html>', $pairs ];
}

function cc_render( string $html, array $pairs ): string {
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ],
			'setup'     => [ 'ended' => true ],
			'languages' => [ 'list' => [
				'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
				'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
			] ],
		]
	);
	$page = (int) wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'Contact', 'post_status' => 'publish' ] );
	$GLOBALS['wp_test_permalinks'][ $page ]                           = 'https://example.com/contact/';
	$GLOBALS['wp_test_url_to_postid']['https://example.com/contact/'] = $page;
	$GLOBALS['wp_test_queried_object_id']                             = $page;
	$GLOBALS['wp_test_is_singular']                                   = true;
	$_SERVER['HTTP_USER_AGENT']                                       = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
	$_SERVER['REQUEST_METHOD']                                        = 'GET';
	LanguageUrl::set_requested_locale( 'de' );
	CrawlerResponse::reset();
	TranslationStore::flush_read_cache();
	$segments = [];
	$answers  = [];
	$index    = 0;
	foreach ( $pairs as $source => $translated ) {
		$hash             = 'h' . ( ++$index );
		$segments[]       = [ 'hash' => $hash, 'markerPayload' => '⟪item_0001⟫' . $source ];
		$answers[ $hash ] = '⟪item_0001⟫' . $translated;
	}
	TranslationStore::record_pending( 'https://example.com/contact/', 0, 'de', 'en', $segments );
	TranslationStore::resolve_pending( 'https://example.com/contact/', 0, 'de', static fn ( string $locale, array $hashes ): array => array_intersect_key( $answers, array_flip( $hashes ) ) );

	return ( new CrawlerResponse( 'translatewp', TRANSLATEWP_VERSION ) )->render( $html );
}

function cc_served( string $out ): bool {
	return false !== strpos( $out, '<html lang="de">' ) && ! isset( CrawlerResponse::sent_headers()['Retry-After'] );
}

// The measure: characters of the text nodes it handles, what part has no translation, whether the heading is among it.
$measured = PageTextTranslator::translate( '<title>Skipped</title><h1>Contact</h1><p>' . cc_text( 1, 40 ) . '</p><p>Nothing known here</p><script>var x = "skipped";</script>', [ 'Contact' => 'Kontakt' ] );
cc_check( 2 === $measured['missing'] && 7 + 40 + 18 === $measured['characters'] && 40 + 18 === $measured['missing_characters'] && false === $measured['heading_missing'], 'The page text is measured in characters, got ' . wp_json_encode( [ $measured['characters'], $measured['missing_characters'], $measured['missing'] ] ) );
$measured = PageTextTranslator::translate( '<h1>Not translated</h1><p>Contact</p>', [ 'Contact' => 'Kontakt' ] );
cc_check( true === $measured['heading_missing'], 'A missing text inside the main heading is flagged' );
$measured = PageTextTranslator::translate( '<h1><span>Not translated</span></h1><h2>Other</h2>', [] );
cc_check( true === $measured['heading_missing'], 'a nested text inside the heading is flagged too' );
$measured = PageTextTranslator::translate( '<h2>Not translated</h2><p>Contact</p>', [ 'Contact' => 'Kontakt' ] );
cc_check( false === $measured['heading_missing'], 'a missing text in another heading is not the main heading' );

// Served translated: a few small gaps, heading translated.
[ $html, $pairs ] = cc_page( 40, 60, [ 10, 12, 8 ] );
$out = cc_render( $html, $pairs );
cc_check( cc_served( $out ), 'A page with 3 small gaps (about 1%) is served translated, got ' . substr( $out, 0, 200 ) );
cc_check( false !== strpos( $out, '<h1>Kontakt</h1>' ) && false !== strpos( $out, 'DE ' . cc_text( 3, 60 ) ), 'its text is translated' );
cc_check( false !== strpos( $out, '<p>' . cc_text( 1000, 10 ) . '</p>' ) && false !== strpos( $out, '<p>' . cc_text( 1001, 12 ) . '</p>' ), 'and the texts without a translation stay as written, not blanked' );
cc_check( false !== strpos( $out, '<link rel="canonical" href="https://example.com/de/contact/" />' ) && 1 === substr_count( $out, 'rel="canonical"' ), 'and its canonical stays the one of its own language address' );
$summary = CrawlerOutcomes::summary();
cc_check( 1 === $summary['tolerated'] && 0 === $summary['original'] && 0 === $summary['translated'], 'it is recorded as served with texts missing, got ' . wp_json_encode( $summary ) );
cc_check( true === ( $summary['recent'][0]['served'] ?? null ) && 'tolerated' === ( $summary['recent'][0]['rule'] ?? '' ) && 3 === ( $summary['recent'][0]['missing'] ?? 0 ), 'with the rule and the count, got ' . wp_json_encode( $summary['recent'] ) );

// The limits themselves: 8 nodes and 5% are served, 9 nodes and a hair over 5% are not.
[ $html, $pairs ] = cc_page( 40, 60, array_fill( 0, 8, 5 ) );
cc_check( cc_served( cc_render( $html, $pairs ) ), 'Eight small gaps are served translated' );
[ $html, $pairs ] = cc_page( 40, 60, array_fill( 0, 9, 5 ) );
$out = cc_render( $html, $pairs );
cc_check( ! cc_served( $out ) && isset( CrawlerResponse::sent_headers()['Retry-After'] ), 'Nine small gaps fall back to the original with a Retry-After' );
cc_check( 'nodes' === ( CrawlerOutcomes::summary()['recent'][0]['rule'] ?? '' ), 'and the rule that decided is the number of texts' );

// Either side of 5%: the heading is 7 characters, 19 covered texts of 50 make 957; a gap of 50 is 4.96%, a gap of 51 is 5.06%.
[ $html, $pairs ] = cc_page( 19, 50, [ 50 ] );
cc_check( cc_served( cc_render( $html, $pairs ) ), 'A page just under 5% missing is served translated' );
[ $html, $pairs ] = cc_page( 19, 50, [ 51 ] );
cc_check( ! cc_served( cc_render( $html, $pairs ) ) && 'share' === ( CrawlerOutcomes::summary()['recent'][0]['rule'] ?? '' ), 'A page just over 5% missing falls back, with the rule share' );

// Negative checks of the brief.
[ $html, $pairs ] = cc_page( 40, 60, [ 10 ], false );
$out = cc_render( $html, $pairs );
cc_check( ! cc_served( $out ) && 'heading' === ( CrawlerOutcomes::summary()['recent'][0]['rule'] ?? '' ), 'A missing main heading text falls back even when 99% is translated' );
[ $html, $pairs ] = cc_page( 40, 60, [ 400 ] );
cc_check( ! cc_served( cc_render( $html, $pairs ) ), 'One missing long paragraph (more than 5%) falls back' );
[ $html, $pairs ] = cc_page( 80, 60, array_fill( 0, 9, 4 ) );
cc_check( ! cc_served( cc_render( $html, $pairs ) ), 'Nine small missing nodes fall back even on a long page' );

// Text hidden in the markup itself is not part of the page a reader sees: it is left out of the measure, translated or not.
$hidden_padding = '';
$hidden_pairs   = [];
for ( $n = 0; $n < 14; $n++ ) {
	$text                  = cc_text( 5000 + $n, 40 );
	$hidden_pairs[ $text ] = 'DE ' . $text;
	$hidden_padding       .= '<p>' . $text . '</p>';
}
$visible = [ 'Title' => 'Titel', 'Body' => 'Inhalt' ];
$page    = static fn ( string $hidden ): string => '<html lang="de"><head><title>T</title><link rel="canonical" href="https://example.com/de/contact/" /></head><body><h1>Title</h1><p>Body</p><p>Untranslated footer label</p>' . $hidden . '</body></html>';
$measure = static fn ( string $hidden ): array => PageTextTranslator::translate( $page( $hidden ), $visible + $hidden_pairs );
$bare    = $measure( '' );
cc_check( 34 === $bare['characters'] && 25 === $bare['missing_characters'] && 'share' === CrawlerResponse::coverage_rule( $bare ), 'The visible page alone: 34 characters, 25 missing, falls back on the share, got ' . wp_json_encode( [ $bare['characters'], $bare['missing_characters'], CrawlerResponse::coverage_rule( $bare ) ] ) );
foreach ( [
	'the hidden attribute'      => '<div hidden>' . $hidden_padding . '</div>',
	'an inline display:none'    => '<div style="color:red; display:none">' . $hidden_padding . '</div>',
	'display: none !important'  => '<div STYLE=\'display : none !important\'>' . $hidden_padding . '</div>',
	'display:none!important'    => '<div style="margin:0;display:none!important;color:red">' . $hidden_padding . '</div>',
	'aria-hidden true'          => '<div aria-hidden="true">' . $hidden_padding . '</div>',
	'a template'                => '<template>' . $hidden_padding . '</template>',
	'hidden many levels up'     => '<section hidden><div><ul><li>' . $hidden_padding . '</li></ul></div></section>',
] as $what => $hidden ) {
	$with = $measure( $hidden );
	cc_check( $bare['characters'] === $with['characters'] && $bare['missing_characters'] === $with['missing_characters'] && $bare['missing'] === $with['missing'] && $bare['translated'] === $with['translated'], "Hidden padding ($what) changes nothing in the measure, got " . wp_json_encode( [ $with['characters'], $with['missing_characters'], $with['missing'], $with['translated'] ] ) );
	cc_check( 'share' === CrawlerResponse::coverage_rule( $with ), "so a mostly untranslated page stays a fallback ($what)" );
	$out = cc_render( $page( $hidden ), $visible + $hidden_pairs );
	cc_check( ! cc_served( $out ) && isset( CrawlerResponse::sent_headers()['Retry-After'] ), "and the response is the original page with a Retry-After ($what)" );
}
// Hidden text that has a translation is still translated, just not counted.
$with = PageTextTranslator::translate( $page( '<div hidden><p>' . cc_text( 5000, 40 ) . '</p></div>' ), $visible + $hidden_pairs );
cc_check( false !== strpos( $with['html'], 'DE ' . cc_text( 5000, 40 ) ), 'Hidden text with a known translation is translated in the markup' );

// The inverse: hidden untranslated text does not force a fallback, nor does a hidden untranslated heading text.
$complete = [ 'Title' => 'Titel', 'Body' => 'Inhalt', 'Untranslated footer label' => 'Fusszeile' ];
$long_hidden = '<div hidden><h1>A hidden heading</h1><p>' . str_repeat( 'Untranslated hidden words. ', 40 ) . '</p></div><nav aria-hidden="true"><a>Hidden menu one</a><a>Hidden menu two</a></nav>';
$out = cc_render( $page( $long_hidden ), $complete );
cc_check( cc_served( $out ) && 'complete' === CrawlerResponse::coverage_rule( PageTextTranslator::translate( $page( $long_hidden ), $complete ) ), 'A fully translated visible page is served although hidden text has no translation' );
cc_check( 1 === CrawlerOutcomes::summary()['translated'] && 0 === CrawlerOutcomes::summary()['tolerated'], 'and it is counted as complete' );
$hidden_nine = '<div hidden>' . str_repeat( '<p>Hidden gap</p>', 9 ) . '</div>';
cc_check( cc_served( cc_render( $page( $hidden_nine ), $complete ) ), 'nine hidden untranslated texts are not nine missing nodes' );
$heading_hidden = PageTextTranslator::translate( '<h1>Title</h1><h1 hidden>Hidden untranslated heading</h1><h1><span style="display:none">Also hidden</span>Title</h1>', [ 'Title' => 'Titel' ] );
cc_check( false === $heading_hidden['heading_missing'] && 0 === $heading_hidden['missing'], 'a hidden heading text without a translation is not a missing heading' );

// What is only hidden by a CSS class cannot be seen in the markup and counts as shown.
$class_hidden = PageTextTranslator::translate( $page( '<div class="hidden mobile-only">' . $hidden_padding . '</div>' ), $visible + $hidden_pairs );
cc_check( 34 + 14 * 40 === $class_hidden['characters'], 'Hiding by a class is not recognised: the text counts, got ' . $class_hidden['characters'] );

// An inline style with more than one display declaration, or one that is not plainly display:none, counts as shown.
$override = '<div style="display:none;display:block"><h1>Visible heading missing</h1><p>Visible paragraph missing</p></div>';
$shown    = PageTextTranslator::translate( '<h1>Title</h1><p>Body</p>' . $override, $visible );
cc_check( true === $shown['heading_missing'] && 2 === $shown['missing'], 'display:none overridden by display:block shows its text, got ' . wp_json_encode( [ $shown['heading_missing'], $shown['missing'] ] ) );
cc_check( ! cc_served( cc_render( $page( $override ), $visible ) ), 'and the page with that visible untranslated heading falls back' );
cc_check( 2 === PageTextTranslator::translate( '<div style="display:none!important;display:block"><p>One</p><p>Two</p></div>', [] )['missing'], 'two display declarations are never trusted to hide, important or not' );
cc_check( 1 === PageTextTranslator::translate( '<div style="display:none foo"><p>Unclear</p></div>', [] )['missing'], 'an unclassifiable display value counts as shown' );

// Words that only look like the attribute do not hide anything.
foreach ( [ '<div data-hidden="1">', '<div title="a hidden thing">', '<div class="hidden">', '<div aria-hidden="false">', '<div style="display:block" data-style="display:none">' ] as $open ) {
	$visible_text = PageTextTranslator::translate( $open . '<p>Visible words</p></div>', [] );
	cc_check( 1 === $visible_text['missing'], "$open does not hide its text" );
}

// Nothing translated at all, and a complete page, as before.
cc_check( ! cc_served( cc_render( '<html lang="de"><body><h1>Contact</h1><p>Hello there.</p></body></html>', [ 'Unrelated' => 'X' ] ) ), 'A page with nothing translated falls back' );
[ $html, $pairs ] = cc_page( 10, 60, [] );
cc_check( cc_served( cc_render( $html, $pairs ) ) && 1 === CrawlerOutcomes::summary()['translated'] && 0 === CrawlerOutcomes::summary()['tolerated'], 'A complete page is served and counted as translated' );

cc_check( 0.05 === CrawlerResponse::MAX_MISSING_SHARE && 8 === CrawlerResponse::MAX_MISSING_NODES, 'The limits are the named constants 5% and 8 texts' );

if ( $failures > 0 ) {
	fwrite( STDERR, "CrawlerCoverageTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "CrawlerCoverageTest passed\n";
