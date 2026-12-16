<?php
// Not part of the PHP test chain: needs a local MySQL (see run.sh). Runs the real claim and reclaim SQL of IndexQueue
// against a disposable database: duplicate and differently written statuses, and the hand-off between reclaimers and takers.
declare(strict_types=1);

use TranslateWP\Components\IndexQueue;

$repo = dirname( __DIR__, 2 );
require $repo . '/vendor/autoload.php';
require_once $repo . '/tests/wp-test-stubs.php';
if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}
wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't' ] ] );

$pdo = new PDO( 'mysql:host=' . ( getenv( 'TWP_DB_HOST' ) ?: 'localhost' ) . ';dbname=' . getenv( 'TWP_DB' ), 'root', (string) getenv( 'MYSQL_PWD' ), [ PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT ] );

class PdoClaimWpdb {
	public $posts = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	public $prefix = 'wp_';
	public $last_error = '';
	public $seam = null;

	public function __construct( public PDO $pdo ) {}

	public function prepare( string $q, ...$a ) {
		if ( 1 === count( $a ) && is_array( $a[0] ) ) {
			$a = $a[0];
		}
		$i = 0;

		return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$i, $a ) {
			$v = $a[ $i++ ];

			return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote( (string) $v );
		}, $q );
	}

	public function query( string $q ) {
		if ( $this->seam && preg_match( '/SET s\.meta_value = \'claimed\'/', $q ) ) {
			( $this->seam )( 'take' );
		} elseif ( $this->seam && preg_match( '/SET s\.meta_value = \'pending\'/', $q ) ) {
			( $this->seam )( 'reset' );
		}
		$n = $this->pdo->exec( $q );

		return false === $n ? false : (int) $n;
	}

	public function get_var( string $q ) {
		$s = $this->pdo->query( $q );
		$v = $s ? $s->fetchColumn() : false;

		return false === $v ? null : (string) $v;
	}

	public function delete( string $table, array $where ) {
		if ( $this->seam ) {
			( $this->seam )( 'delete' );
		}
		$st = $this->pdo->prepare( "DELETE FROM {$table} WHERE post_id = ? AND meta_key = ? AND meta_value = ?" );
		$st->execute( [ $where['post_id'], $where['meta_key'], $where['meta_value'] ] );

		return $st->rowCount();
	}
}

$GLOBALS['wpdb'] = $w = new PdoClaimWpdb( $pdo );
$queue = new IndexQueue();
$call  = static function ( string $method, ...$args ) use ( $queue ) {
	$m = new ReflectionMethod( IndexQueue::class, $method );
	$m->setAccessible( true );

	return $m->invoke( $queue, ...$args );
};
$fail = 0;
$check = static function ( bool $ok, string $label ) use ( &$fail ): void {
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
	$fail += $ok ? 0 : 1;
};
$row = static function ( array $meta ) use ( $pdo ): int {
	$pdo->exec( "INSERT INTO wp_posts (post_type, post_status, post_name, post_title) VALUES ('twp_index_item','private','r','r')" );
	$id = (int) $pdo->lastInsertId();
	foreach ( $meta as [ $k, $v ] ) {
		$pdo->prepare( 'INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?,?,?)' )->execute( [ $id, $k, $v ] );
	}

	return $id;
};
$status = static fn ( int $id ): array => $pdo->query( "SELECT meta_value FROM wp_postmeta WHERE post_id = $id AND meta_key = '_twp_status' ORDER BY meta_id" )->fetchAll( PDO::FETCH_COLUMN );
$stamp  = static fn ( int $id ): array => $pdo->query( "SELECT meta_value FROM wp_postmeta WHERE post_id = $id AND meta_key = '_twp_claimed_at' ORDER BY meta_id" )->fetchAll( PDO::FETCH_COLUMN );

// --- Which statuses are taken ---
foreach ( [ [ 'pending' ], [ 'done', 'pending' ], [ 'claimed', 'pending' ], [ 'Pending' ], [ 'pending ' ], [ 'PENDING' ], [ 'done' ] ] as $values ) {
	$id    = $row( array_map( static fn ( $v ) => [ '_twp_status', $v ], $values ) );
	$taken = $call( 'take_pending_row', $id );
	$check( $taken === ( [ 'pending' ] === $values ), 'status ' . json_encode( $values ) . ( $taken ? ' is taken' : ' is not taken' ) );
}
$id = $row( [ [ '_twp_status', 'pending' ] ] );
$check( true === $call( 'take_pending_row', $id ) && false === $call( 'take_pending_row', $id ) && [ 'claimed' ] === $status( $id ), 'a pending row is taken once and then no more' );
$id = $row( [ [ '_twp_status', 'pending' ], [ '_twp_status', 'pending' ] ] );
$check( true === $call( 'take_pending_row', $id ), 'two identical pending statuses: the row is taken' );

$id = $row( [ [ '_twp_status', 'pending' ], [ '_twp_stage', 'push' ], [ '_twp_stage', 'extract' ] ] );
$check( false === $call( 'take_pending_row', $id, 'extract' ) && [ 'pending' ] === $status( $id ), 'a stale extract selection cannot claim a pending push row' );
$id = $row( [ [ '_twp_status', 'pending' ], [ '_twp_stage', 'extract' ] ] );
$check( true === $call( 'take_pending_row', $id, 'extract' ) && [ 'claimed' ] === $status( $id ), 'an extraction can still take a pending extract row' );

// --- A claim with no time yet is not stale; an old time is ---
$id = $row( [ [ '_twp_status', 'claimed' ] ] );
$call( 'reclaim_if_stale', $id, time() );
$check( [ 'claimed' ] === $status( $id ), 'a claim with no claim time yet is left alone' );
$id = $row( [ [ '_twp_status', 'claimed' ], [ '_twp_claimed_at', '100' ] ] );
$call( 'reclaim_if_stale', $id, time() );
$check( [ 'pending' ] === $status( $id ) && [] === $stamp( $id ), 'a stale claim goes back to pending without its time' );
$id = $row( [ [ '_twp_status', 'claimed' ], [ '_twp_claimed_at', (string) ( time() + 3600 ) ] ] );
$call( 'reclaim_if_stale', $id, time() );
$check( [ 'claimed' ] === $status( $id ), 'a fresh claim stays' );

// --- The hand-off: reclaimer B, a second reclaimer A in the middle, then two takers ---
$id = $row( [ [ '_twp_status', 'claimed' ], [ '_twp_claimed_at', '100' ] ] );
$w->seam = function ( string $kind ) use ( $w, $call, $id, &$inner ): void {
	if ( 'reset' === $kind && ! $inner ) {
		$inner   = true;
		$w->seam = null;
		$call( 'reclaim_if_stale', $id, time() );
	}
};
$inner = false;
$call( 'reclaim_if_stale', $id, time() );
$w->seam = null;
$c = $call( 'take_pending_row', $id );
$pdo->prepare( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, '_twp_claimed_at', '2000')" )->execute( [ $id ] );
$d = $call( 'take_pending_row', $id );
$check( true === $c && false === $d && [ 'claimed' ] === $status( $id ) && [ '2000' ] === $stamp( $id ), 'after the hand-off exactly one worker owns the row, with its own claim time' );

// --- A claim time renewed between the read and the delete is not taken back ---
$id = $row( [ [ '_twp_status', 'claimed' ], [ '_twp_claimed_at', '100' ] ] );
$w->seam = function ( string $kind ) use ( $w, $pdo, $id ): void {
	if ( 'delete' === $kind ) {
		$w->seam = null;
		$pdo->exec( "UPDATE wp_postmeta SET meta_value = '" . ( time() + 3600 ) . "' WHERE post_id = $id AND meta_key = '_twp_claimed_at'" );
	}
};
$call( 'reclaim_if_stale', $id, time() );
$w->seam = null;
$check( [ 'claimed' ] === $status( $id ) && 1 === count( $stamp( $id ) ), 'a claim renewed in the meantime stays claimed with its new time' );

echo $fail ? "FAILED: $fail\n" : "ALL OK\n";
exit( $fail ? 1 : 0 );
