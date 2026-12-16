<?php

declare(strict_types=1);

use TranslateWP\Functionality\Indexer;
use TranslateWP\Includes\Lyfecycle;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/uninstall-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

function wp_next_scheduled( $hook, $args = [] ) {
	foreach ( $GLOBALS['uninstall_test_cron'][ get_current_blog_id() ] ?? [] as $event ) {
		if ( $event['hook'] === $hook && $event['args'] === $args ) {
			return 1000;
		}
	}

	return false;
}

function wp_unschedule_event( $timestamp, $hook, $args = [] ): bool {
	unset( $timestamp );
	$blog_id = get_current_blog_id();
	foreach ( $GLOBALS['uninstall_test_cron'][ $blog_id ] ?? [] as $index => $event ) {
		if ( $event['hook'] === $hook && $event['args'] === $args ) {
			unset( $GLOBALS['uninstall_test_cron'][ $blog_id ][ $index ] );
			$GLOBALS['uninstall_test_cron'][ $blog_id ] = array_values( $GLOBALS['uninstall_test_cron'][ $blog_id ] );

			return true;
		}
	}

	return false;
}

function wp_schedule_single_event( $timestamp, $hook, $args = [] ): bool {
	unset( $timestamp );
	uninstall_test_schedule( $hook, $args );

	return true;
}

$failures = 0;

function rf_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function rf_reads( int $blog_id ): int {
	return count( array_keys( uninstall_test_scheduled( $blog_id ), Indexer::FRONT_PAGE_READ_HOOK, true ) );
}

function rf_site( int $blog_id, bool $read_due ): void {
	switch_to_blog( $blog_id );
	update_option( 'translatewp_version', TRANSLATEWP_VERSION );
	update_option( 'translatewp_addresses_db', '2' );
	if ( $read_due ) {
		Indexer::schedule_front_page_read();
	}
	restore_current_blog();
}

// A single site: the update's read had not run when the plugin was deactivated.
rf_site( 1, true );
rf_check( 1 === rf_reads( 1 ), 'the update schedules one front page read' );
Lyfecycle::deactivate( false );
rf_check( 0 === rf_reads( 1 ), 'deactivation drops it' );
Lyfecycle::activate( false );
rf_check( 1 === rf_reads( 1 ), 'activation schedules the read that had not run, once: ' . rf_reads( 1 ) );
Lyfecycle::activate( false );
rf_check( 1 === rf_reads( 1 ), 'a second activation still leaves one read: ' . rf_reads( 1 ) );

// The read ran before the deactivation: nothing is scheduled again.
delete_option( Indexer::FRONT_PAGE_READ_PENDING_OPTION );
Lyfecycle::deactivate( false );
Lyfecycle::activate( false );
rf_check( 0 === rf_reads( 1 ), 'activation schedules nothing once the read has run: ' . rf_reads( 1 ) );

// A network: each site whose read had not run gets it back, the others nothing.
$GLOBALS['uninstall_test_multisite'] = true;
$GLOBALS['uninstall_test_sites']     = [ 1, 2, 3 ];
$GLOBALS['uninstall_test_cron']      = [];
rf_site( 1, false );
rf_site( 2, true );
rf_site( 3, true );
switch_to_blog( 3 );
delete_option( Indexer::FRONT_PAGE_READ_PENDING_OPTION );
restore_current_blog();
Lyfecycle::deactivate( true );
rf_check( 0 === rf_reads( 1 ) + rf_reads( 2 ) + rf_reads( 3 ), 'network deactivation drops every site\'s read' );
Lyfecycle::activate( true );
rf_check( [ 0, 1, 0 ] === [ rf_reads( 1 ), rf_reads( 2 ), rf_reads( 3 ) ], 'network activation schedules the read only where it had not run: ' . wp_json_encode( [ rf_reads( 1 ), rf_reads( 2 ), rf_reads( 3 ) ] ) );

if ( $failures > 0 ) {
	fwrite( STDERR, "ReactivationFrontPageReadTest failed with $failures assertion(s)\n" );
	exit( 1 );
}

echo "ReactivationFrontPageReadTest passed\n";
