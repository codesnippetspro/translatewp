<?php

declare(strict_types=1);

// The readiness check that runs on every request does no work that grows with
// the site, and counting a site's batches never reads the Lexicon.

use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\TranslationReadiness;
use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\ReadinessReconcile;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

define( 'TRANSLATEWP_VERSION', '1.1.3' );

$failures = 0;

function rrp_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function rrp_done_row( IndexQueue $queue, int $object_id, string $language ): array {
	$queue->enqueue( [ [ 'object_type' => 'page', 'object_id' => $object_id, 'url' => home_url( '/page-' . $object_id . '/' ), 'page_title' => '', 'language' => $language, 'priority' => Indexer::PRIORITY_DEFAULT ] ] );
	$rows = $queue->list_rows();
	$row  = $rows[ count( $rows ) - 1 ];
	$queue->claim_batch( IndexQueue::STAGE_EXTRACT, 20 );
	$queue->store_payload( (int) $row['id'], wp_json_encode( [ [ 'groupId' => 'body', 'markerPayload' => 'Body' ] ] ) );
	$queue->claim_batch( IndexQueue::STAGE_PUSH, 20 );
	$queue->complete( (int) $row['id'] );
	return array_values( array_filter( $queue->list_rows(), static fn ( array $item ): bool => (int) $item['id'] === (int) $row['id'] ) )[0];
}

function rrp_record( array $row, int $groups ): void {
	$items = [];
	for ( $g = 0; $g < $groups; $g++ ) {
		$items[] = [
			'groupId'       => 'g' . $g,
			'cache'         => [ 'hash' => hash( 'sha256', $row['id'] . ':' . $g ) ],
			'markerPayload' => '⟪item_0001⟫Body',
		];
	}
	TranslationReadiness::record( (int) $row['id'], (string) $row['language'], $items );
}

function rrp_ttl(): int {
	return (int) ( $GLOBALS['wp_test_transient_expirations'][ ReadinessReconcile::CHECK_TRANSIENT ] ?? 0 ) - time();
}

final class RrpCountingIndexer extends Indexer {
	public int $page_row_reads = 0;

	public function page_rows( bool $include_read = false ): array {
		++$this->page_row_reads;
		return parent::page_rows( $include_read );
	}
}

/* A large site: the request-time check neither walks the queue nor reads the Lexicon. */

wp_test_reset( [ 'site' => [ 'id' => 'site', 'token' => 'secret' ] ] );
$GLOBALS['wp_test_lexicon_posts'] = [
	11 => [ 'title' => 'Harbour', 'content' => 'The bakery name' ],
	12 => [ 'title' => 'Sourdough', 'content' => 'Keep as is' ],
];
$queue   = new IndexQueue();
$indexer = new RrpCountingIndexer( 'translate', TRANSLATEWP_VERSION, $queue );
$rows    = [];
foreach ( [ 'de', 'fr', 'lv' ] as $language ) {
	for ( $page = 1; $page <= 40; $page++ ) {
		$row = rrp_done_row( $queue, $page, $language );
		rrp_record( $row, 5 );
		$rows[] = $row;
	}
}

$GLOBALS['wp_test_lexicon_reads'] = 0;
$batches = TranslationReadiness::batch_count( $queue->list_rows() );
rrp_check( 6 === $batches, 'Six hundred segments are six batches, got ' . $batches );
rrp_check( 0 === $GLOBALS['wp_test_lexicon_reads'], 'Counting batches reads the Lexicon ' . $GLOBALS['wp_test_lexicon_reads'] . ' times; it must not read it at all' );

$scheduled_when_recorded = null;
add_filter(
	'translatewp_readiness_reconcile_interval',
	static function ( int $seconds ) use ( &$scheduled_when_recorded ): int {
		$scheduled_when_recorded ??= isset( $GLOBALS['wp_test_scheduled'][ ReadinessReconcile::HOOK ] );
		return $seconds;
	}
);
$GLOBALS['wp_test_lexicon_reads'] = 0;
$reconcile                        = new ReadinessReconcile( 'translate', TRANSLATEWP_VERSION, $indexer, static fn ( string $language, array $hashes ): array => [], static fn (): int => 1000, false );
$reconcile->maybe_schedule();
rrp_check( 0 === $indexer->page_row_reads, 'The request-time check walked the queue ' . $indexer->page_row_reads . ' times' );
rrp_check( 0 === $GLOBALS['wp_test_lexicon_reads'], 'The request-time check read the Lexicon' );
rrp_check( false === $scheduled_when_recorded, 'The check is recorded before the pass is scheduled, so requests arriving together do not repeat it' );
rrp_check( isset( $GLOBALS['wp_test_scheduled'][ ReadinessReconcile::HOOK ] ), 'The request-time check still schedules the pass' );
rrp_check( rrp_ttl() > 0 && rrp_ttl() <= 60, 'Until a pass has counted the site the next check is due within a minute, got ' . rrp_ttl() );

$scheduled_before = count( $GLOBALS['wp_test_scheduled_log'] ?? [] );
$reconcile->maybe_schedule();
rrp_check( $scheduled_before === count( $GLOBALS['wp_test_scheduled_log'] ?? [] ) && 0 === $indexer->page_row_reads, 'A second request inside the wait does nothing' );

/* The pass, not the request, decides how soon the next check is due. */

delete_transient( ReadinessReconcile::CHECK_TRANSIENT );
$reconcile->run();
rrp_check( rrp_ttl() > 30 && rrp_ttl() <= 60, 'A site larger than one pass is checked again within a minute of its pass, got ' . rrp_ttl() );

wp_test_reset( [ 'site' => [ 'id' => 'site', 'token' => 'secret' ] ] );
$queue   = new IndexQueue();
$indexer = new RrpCountingIndexer( 'translate', TRANSLATEWP_VERSION, $queue );
rrp_record( rrp_done_row( $queue, 1, 'de' ), 5 );
$reconcile = new ReadinessReconcile( 'translate', TRANSLATEWP_VERSION, $indexer, static fn ( string $language, array $hashes ): array => [], static fn (): int => 1000, false );
$reconcile->maybe_schedule();
$reconcile->run();
rrp_check( rrp_ttl() > 570 && rrp_ttl() <= 600, 'A site one pass covers settles on the ten-minute wait after its pass, got ' . rrp_ttl() );

/* A Lexicon change does not withdraw readiness: the record scope never included the terms. */

wp_test_reset( [ 'site' => [ 'id' => 'site', 'token' => 'secret' ] ] );
$GLOBALS['wp_test_lexicon_posts'] = [];
$queue                            = new IndexQueue();
$row                              = rrp_done_row( $queue, 1, 'de' );
rrp_record( $row, 3 );
rrp_check( 'current' === TranslationReadiness::manifest_state( (int) $row['id'], 'de' ), 'A fresh record belongs to the scope in force' );
$GLOBALS['wp_test_lexicon_posts'] = [ 21 => [ 'title' => 'Harbour', 'content' => 'The bakery name' ] ];
rrp_check( 'current' === TranslationReadiness::manifest_state( (int) $row['id'], 'de' ), 'Adding a Lexicon term leaves the record in scope' );
$GLOBALS['wp_test_options_store']['translations']['style']['tone'] = 'formal';
rrp_check( 'stale' === TranslationReadiness::manifest_state( (int) $row['id'], 'de' ), 'A changed tone still withdraws the record' );

/* The plan counts what the passes will send: a group many pages share is one look-up, not one per page. */

wp_test_reset( [ 'site' => [ 'id' => 'site', 'token' => 'secret' ] ] );
$queue = new IndexQueue();
foreach ( [ 'de', 'fr', 'lv' ] as $language ) {
	for ( $page = 1; $page <= 60; $page++ ) {
		$row    = rrp_done_row( $queue, $page, $language );
		$items  = [];
		$shared = [ 'header', 'footer' ];
		foreach ( [ 'header', 'footer', 'body', 'aside' ] as $group ) {
			$own     = in_array( $group, $shared, true ) ? '' : ':' . $row['id'];
			$items[] = [
				'groupId'       => $group,
				'cache'         => [ 'hash' => hash( 'sha256', $language . ':' . $group . $own ) ],
				'markerPayload' => '⟪item_0001⟫Text',
			];
		}
		TranslationReadiness::record( (int) $row['id'], $language, $items );
	}
}
$rows = $queue->list_rows();
$planned = TranslationReadiness::batch_count( $rows );
$asked   = [];
$lookup  = static function ( string $language, array $hashes ) use ( &$asked ): array {
	$asked[] = [ $language, count( $hashes ) ];
	return [];
};
add_filter( 'translatewp_readiness_batches_per_pass', static fn (): int => 1000 );
TranslationReadiness::refresh( $rows, 0, $lookup );
remove_filter( 'translatewp_readiness_batches_per_pass' );
rrp_check( 6 === $planned, 'Per language 122 distinct groups are two batches, six in all; counted by row it would have been eight, got ' . $planned );
rrp_check( $planned === count( $asked ), 'The plan says ' . $planned . ' batches and the sweep sent ' . count( $asked ) );
rrp_check( 366 === array_sum( array_column( $asked, 1 ) ), 'The sweep asked about each distinct group once, got ' . array_sum( array_column( $asked, 1 ) ) );

/* With proven groups left out of the look-ups, they are left out of the plan too. */

$prove = static function ( string $language, array $hashes ): array {
	return array_fill_keys( $hashes, '⟪item_0001⟫Texte' );
};
add_filter( 'translatewp_readiness_batches_per_pass', static fn (): int => 1000 );
TranslationReadiness::refresh( $rows, 0, $prove );
remove_filter( 'translatewp_readiness_batches_per_pass' );
add_filter( 'translatewp_readiness_skip_proven', static fn (): bool => true );
$asked = [];
rrp_check( 0 === TranslationReadiness::batch_count( $rows ), 'Nothing proven is left to plan, got ' . TranslationReadiness::batch_count( $rows ) );
add_filter( 'translatewp_readiness_batches_per_pass', static fn (): int => 1000 );
TranslationReadiness::refresh( $rows, 0, $lookup );
rrp_check( [] === $asked, 'and the sweep asks about nothing' );
remove_filter( 'translatewp_readiness_batches_per_pass' );
remove_filter( 'translatewp_readiness_skip_proven' );

if ( 0 === $failures ) {
	echo "ReadinessRequestPathTest: all assertions passed\n";
}
exit( $failures > 0 ? 1 : 0 );
