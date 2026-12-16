<?php

declare(strict_types=1);

// The PHP page extractor must give the groups, payloads and fingerprints the
// browser extractor gives for the same page, or a page read by the service would be
// keyed differently from a page read in the admin tab. The fixtures are real
// server HTML of a test site (home, a menu page, a post, a listing, a long page)
// and the output of the admin tab's extractor run in Chromium on the same HTML
// (tests/fixtures/extractor-parity/tools).

use TranslateWP\Components\RenderedPageExtraction;
use TranslateWP\Components\TranslationFingerprint;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

$failures = 0;
function check( bool $ok, string $message ): void {
	global $failures;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: $message\n" );
		$failures++;
	}
}

$settings = [
	'context'                => 'A dance studio',
	'writing_style'          => 'neutral',
	'tone'                   => 'friendly',
	'formality'              => 5,
	'creativity'             => 5,
	'preserve_branded_terms' => true,
];
$dir     = __DIR__ . '/fixtures/extractor-parity/';
$pages   = glob( $dir . '*.html' );
$total   = 0;
$matched = 0;
$keys    = 0;
check( count( $pages ) >= 5, 'the five page fixtures are there' );
foreach ( $pages as $file ) {
	$name    = basename( $file, '.html' );
	$browser = json_decode( (string) file_get_contents( $dir . $name . '.browser.json' ), true );
	$php     = RenderedPageExtraction::extract( (string) file_get_contents( $file ) );
	check( count( $php ) === count( $browser ), "$name: same number of groups (php " . count( $php ) . ', browser ' . count( $browser ) . ')' );
	foreach ( $browser as $index => $expected ) {
		$total++;
		$actual = $php[ $index ] ?? null;
		if ( null === $actual ) {
			check( false, "$name: group $index missing" );
			continue;
		}
		$hash = TranslationFingerprint::compute_hash( $actual['markerPayload'], 'lv', 'it', $actual['contextKind'], $settings );
		$same = $actual['groupId'] === $expected['groupId']
			&& $actual['markerPayload'] === $expected['markerPayload']
			&& $actual['contextKind'] === $expected['contextKind']
			&& $hash === $expected['hash'];
		if ( $same ) {
			$matched++;
		}
		check( $same, "$name: group $index differs: " . substr( json_encode( [ $actual['markerPayload'], $expected['markerPayload'] ], JSON_UNESCAPED_UNICODE ), 0, 300 ) );
		$keys += $actual['contextKey'] === $expected['contextKey'] ? 1 : 0;
	}
}
echo "groups $total, same id/payload/kind/hash $matched, same context hint $keys\n";

// The browser's line-break and stray </br> handling, and template content, on their own.
$groups = RenderedPageExtraction::extract( "<html><body><p>One line</br>Two lines\r\n\r\nThree</p><template><div aria-label=\"Hidden label\">x</div></template></body></html>" );
$payloads = array_column( $groups, 'markerPayload' );
check( [] === array_filter( $payloads, static fn( string $payload ): bool => false !== strpos( $payload, 'One lineTwo lines' ) ) && [] !== array_filter( $payloads, static fn( string $payload ): bool => false !== strpos( $payload, 'One line' ) ), 'a stray </br> splits the text like a browser does' );
check( [] === array_filter( $groups, static fn( array $group ): bool => false !== strpos( $group['markerPayload'], 'Hidden label' ) ), 'an attribute inside a template is not read' );

if ( $failures > 0 ) {
	fwrite( STDERR, "ExtractorParityTest: {$failures} failure(s)\n" );
	exit( 1 );
}
echo "ExtractorParityTest: all assertions passed\n";
