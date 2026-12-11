<?php

declare(strict_types=1);

define( 'TRANSLATEWP_DEMAND_READS', true );

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

use TranslateWP\Components\EngineLock;
use TranslateWP\Components\LexiconRefresh;
use TranslateWP\Components\Options;
use TranslateWP\Entities\CPTs\Lexicon;
use TranslateWP\Functionality\LexiconRefreshTrigger;

$failures = 0;
function lt_check( bool $ok, string $message ): void {
	global $failures;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: $message\n" );
		++$failures;
	}
}

function lt_site(): void {
	wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't', 'connection_status' => 'connected' ] ] );
	$list = [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ] ];
	foreach ( [ 'de', 'fr', 'it' ] as $language ) {
		$list[ $language ] = [ 'locale' => $language, 'slug' => $language, 'active' => true, 'default' => false ];
	}
	Options::update( 'languages.list', $list );
	EngineLock::$clock = static fn (): int => 1790000000;
}

function lt_term( string $title, array $languages ): int {
	$id = (int) wp_insert_post( [ 'post_type' => Lexicon::POST_TYPE, 'post_status' => 'publish', 'post_title' => $title ] );
	update_post_meta( $id, Lexicon::LANGUAGES_META_KEY, $languages );

	return $id;
}

function lt_plan(): array {
	$plan = LexiconRefresh::plan();

	return null === $plan ? [] : [ $plan['terms'], $plan['languages'] ];
}

// A new term: only its own languages.
lt_site();
$id = lt_term( 'plugin', [ 'de' ] );
LexiconRefreshTrigger::on_inserted( $id, get_post( $id ), false );
LexiconRefreshTrigger::on_languages_changing( 1, $id, Lexicon::LANGUAGES_META_KEY );
lt_check( [] === lt_plan(), 'nothing is proposed before the request ends' );
LexiconRefreshTrigger::flush();
lt_check( [ [ 'plugin' ], [ 'de' ] ] === lt_plan(), 'a new term proposes its text in its languages: ' . wp_json_encode( lt_plan() ) );
lt_check( [] === $GLOBALS['wp_test_remote_posts'], 'and nothing is sent' );

// A renamed term moved to other languages: both texts, both language sets.
lt_site();
$id     = lt_term( 'plugin', [ 'de' ] );
$before = get_post( $id );
LexiconRefreshTrigger::on_languages_changing( 1, $id, Lexicon::LANGUAGES_META_KEY );
update_post_meta( $id, Lexicon::LANGUAGES_META_KEY, [ 'fr' ] );
$after             = clone $before;
$after->post_title = 'add-on';
LexiconRefreshTrigger::on_updated( $id, $after, $before );
LexiconRefreshTrigger::flush();
lt_check( [ [ 'plugin', 'add-on' ], [ 'de', 'fr' ] ] === lt_plan(), 'a rename that moves languages proposes both texts in both: ' . wp_json_encode( lt_plan() ) );

// A term for every language, deleted: every language.
lt_site();
$id = lt_term( 'plugin', [] );
LexiconRefreshTrigger::on_deleting( $id );
wp_delete_post( $id, true );
LexiconRefreshTrigger::flush();
lt_check( [ [ 'plugin' ], [ 'de', 'fr', 'it' ] ] === lt_plan(), 'deleting a term for every language proposes every language: ' . wp_json_encode( lt_plan() ) );

// Only the description changed: the term's own text, its languages.
lt_site();
$id                  = lt_term( 'plugin', [ 'it' ] );
$before              = get_post( $id );
$after               = clone $before;
$after->post_content = 'Keep it in English.';
LexiconRefreshTrigger::on_updated( $id, $after, $before );
LexiconRefreshTrigger::flush();
lt_check( [ [ 'plugin' ], [ 'it' ] ] === lt_plan(), 'a new description proposes the term in its languages: ' . wp_json_encode( lt_plan() ) );

// An unchanged save and a post of another type propose nothing.
lt_site();
$id = lt_term( 'plugin', [ 'it' ] );
LexiconRefreshTrigger::on_updated( $id, get_post( $id ), get_post( $id ) );
$page = (int) wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'plugin' ] );
LexiconRefreshTrigger::on_inserted( $page, get_post( $page ), false );
LexiconRefreshTrigger::on_languages_changing( 1, $id, '_something_else' );
LexiconRefreshTrigger::flush();
lt_check( [] === lt_plan(), 'an unchanged term, a page and another field propose nothing' );

if ( $failures > 0 ) {
	fwrite( STDERR, "LexiconRefreshTriggerTest: {$failures} failure(s)\n" );
	exit( 1 );
}
echo "LexiconRefreshTriggerTest: all assertions passed\n";
