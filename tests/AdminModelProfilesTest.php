<?php

declare(strict_types=1);

// The admin's before/after check of what a settings save changes gives the
// same answer as asking for the full translation settings, without reading
// the Lexicon to get it.

use TranslateWP\Components\TranslationFingerprint;
use TranslateWP\Components\TranslationProxySettings;
use TranslateWP\Functionality\Endpoints\Admin;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.1.3' );
}

$failures = 0;

function amp_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function amp_profiles(): array {
	$method = new ReflectionMethod( Admin::class, 'model_profiles' );
	$method->setAccessible( true );

	return $method->invoke( null );
}

/** What the check gave before: the profile of the full settings, Lexicon included. */
function amp_full_profiles(): array {
	$profiles = [];
	foreach ( TranslationProxySettings::target_languages() as $language ) {
		$profiles[ $language ] = TranslationFingerprint::stable_stringify( TranslationFingerprint::model_profile( TranslationProxySettings::ai_settings( $language ) ) );
	}

	return $profiles;
}

$languages = [
	'list' => [
		'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
		'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
		'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ],
	],
];
$cases = [
	'untouched site'     => [],
	'another tone'       => [ 'style' => [ 'tone' => 'formal' ] ],
	'another style'      => [ 'style' => [ 'type' => 'casual', 'formality' => 8, 'creativity' => 2 ] ],
	'a brief'            => [ 'context' => [ 'text_context' => 'A family bakery in Riga.' ] ],
	'brands not kept'    => [ 'settings' => [ 'preserve_branded_terms' => false ] ],
	'a localizer switch' => [ 'settings' => [ 'localized_date_time_formats' => false, 'enable_units_conversion' => false ] ],
	'everything at once' => [ 'style' => [ 'tone' => 'formal', 'formality' => 9 ], 'context' => [ 'text_context' => 'Bakery' ], 'settings' => [ 'preserve_branded_terms' => false ] ],
];

foreach ( $cases as $name => $translations ) {
	foreach ( [ [], [ 11 => [ 'title' => 'Harbour', 'content' => 'The bakery name' ], 12 => [ 'title' => 'Sourdough', 'content' => 'Keep as is' ] ] ] as $terms ) {
		wp_test_reset( [ 'site' => [ 'id' => 'site', 'token' => 'secret' ], 'languages' => $languages, 'translations' => $translations ] );
		$GLOBALS['wp_test_lexicon_posts'] = $terms;

		$GLOBALS['wp_test_lexicon_reads'] = 0;
		$expected                         = amp_full_profiles();
		$full_reads                       = $GLOBALS['wp_test_lexicon_reads'];

		$GLOBALS['wp_test_lexicon_reads'] = 0;
		$actual                           = amp_profiles();
		$reads                            = $GLOBALS['wp_test_lexicon_reads'];

		$label = $name . ( $terms ? ' with Lexicon terms' : '' );
		amp_check( [ 'de', 'fr' ] === array_keys( $actual ), $label . ': one profile per translation language, got ' . implode( ',', array_keys( $actual ) ) );
		amp_check( $expected === $actual, $label . ': same profiles as from the full settings' );
		amp_check( 0 === $reads, $label . ': the Lexicon is read ' . $reads . ' times' );
		amp_check( $full_reads > 0, $label . ': control, the full settings do read the Lexicon' );
	}
}

// A change to a model setting is still seen, a Lexicon change and a localizer switch are not.
wp_test_reset( [ 'site' => [ 'id' => 'site', 'token' => 'secret' ], 'languages' => $languages ] );
$before = amp_profiles();
$GLOBALS['wp_test_lexicon_posts'] = [ 21 => [ 'title' => 'Harbour', 'content' => 'The bakery name' ] ];
amp_check( $before === amp_profiles(), 'A new Lexicon term does not change the profiles' );
$GLOBALS['wp_test_options_store']['translations']['settings']['localized_date_time_formats'] = false;
amp_check( $before === amp_profiles(), 'A localizer switch does not change the profiles' );
$GLOBALS['wp_test_options_store']['translations']['style']['tone'] = 'formal';
amp_check( [ 'de', 'fr' ] === array_keys( array_diff_assoc( amp_profiles(), $before ) ), 'A new tone changes the profile of every translation language' );

if ( $failures > 0 ) {
	fwrite( STDERR, "AdminModelProfilesTest: {$failures} assertion(s) failed\n" );
	exit( 1 );
}
echo "AdminModelProfilesTest: all assertions passed\n";
