<?php
// Needs MySQL: `bash tests/mysql/run.sh`. IndexQueue::counts() through its SQL must equal counts() through its row walk on the
// same rows, each meta key read as get_post_meta( ..., true ) reads it: the first stored value.
declare(strict_types=1);
use TranslateWP\Components\IndexQueue;
$repo = dirname( __DIR__, 2 );
require $repo . '/vendor/autoload.php';
require_once $repo . '/tests/wp-test-stubs.php';
if ( ! defined( 'TRANSLATEWP_VERSION' ) ) define( 'TRANSLATEWP_VERSION', '1.2.0' );
if ( ! defined( 'ARRAY_N' ) ) define( 'ARRAY_N', 'ARRAY_N' );
wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't' ],
  'languages' => [ 'list' => [ [ 'locale' => 'en', 'default' => true, 'active' => true ], [ 'locale' => 'de', 'active' => true ], [ 'locale' => 'it', 'active' => true ] ] ] ] );

$pdo = new PDO( 'mysql:host=' . ( getenv( 'TWP_DB_HOST' ) ?: 'localhost' ) . ';dbname=' . getenv( 'TWP_DB' ), 'root', (string) getenv( 'MYSQL_PWD' ), [ PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT ] );
class PdoWpdb { public $posts='wp_posts'; public $postmeta='wp_postmeta'; public $prefix='wp_'; public $last_error=''; public $last_query=''; public $captured=[]; public $refuse_grouping=false;
  function __construct( public PDO $pdo ) {}
  function prepare( string $q, ...$a ) { if ( 1 === count( $a ) && is_array( $a[0] ) ) $a = $a[0]; $i = 0;
    return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$i, $a ) { $v = $a[ $i++ ]; return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote( (string) $v ); }, $q ); }
  function get_results( string $q, $o = 'OBJECT' ) { $this->captured[] = $q; $this->last_query = $q; if ( $this->refuse_grouping && str_contains( $q, 'GROUP BY BINARY' ) ) { $this->last_error = 'refused'; return null; } $s = $this->pdo->query( $q );
    if ( ! $s ) { $this->last_error = implode( ' ', $this->pdo->errorInfo() ); return null; } $this->last_error = '';
    return 'ARRAY_N' === $o ? $s->fetchAll( PDO::FETCH_NUM ) : $s->fetchAll( PDO::FETCH_ASSOC ); } }

// ---- fixtures: [label, post_status, post_name, meta list in insertion (meta_id) order]
$fx = [];
$r = fn ( $lang, $st, $stage, $extra = [] ) => array_merge( [ [ '_twp_language', $lang ], [ '_twp_status', $st ], [ '_twp_stage', $stage ] ], $extra );
$fx['base_done_translated']  = [ 'private', 'twp_row_a', $r( 'de', 'done', 'push', [ [ '_twp_translated_at', '100' ] ] ) ];
$fx['base_pending_extract']  = [ 'private', 'twp_row_b', $r( 'de', 'pending', 'extract' ) ];
$fx['base_dead']             = [ 'private', 'twp_row_c', $r( 'it', 'dead', 'push' ) ];
$fx['same_dup_status']       = [ 'private', 'twp_row_d', array_merge( $r( 'de', 'done', 'push' ), [ [ '_twp_status', 'done' ] ] ) ]; // the fix's target: identical dup
$fx['dup_status_conflict']   = [ 'private', 'twp_row_e', array_merge( $r( 'de', 'done', 'push', [ [ '_twp_translated_at', '100' ] ] ), [ [ '_twp_status', 'pending' ] ] ) ];
$fx['dup_lang_conflict']     = [ 'private', 'twp_row_f', [ [ '_twp_language', 'de' ], [ '_twp_language', 'it' ], [ '_twp_status', 'dead' ], [ '_twp_stage', 'push' ] ] ];
$fx['dup_lang_read_then_de'] = [ 'private', 'twp_row_g', [ [ '_twp_language', '' ], [ '_twp_language', 'de' ], [ '_twp_status', 'done' ], [ '_twp_stage', 'read' ] ] ];
$fx['dup_translated_0_100']  = [ 'private', 'twp_row_h', $r( 'it', 'done', 'push', [ [ '_twp_translated_at', '0' ], [ '_twp_translated_at', '100' ] ] ) ];
$fx['dup_stage_push_extract']= [ 'private', 'twp_row_i', $r( 'it', 'pending', 'push', [ [ '_twp_stage', 'extract' ] ] ) ];
$fx['neg_translated']        = [ 'private', 'twp_row_j', $r( 'it', 'done', 'push', [ [ '_twp_translated_at', '-5' ] ] ) ];
$fx['neg_cold']              = [ 'private', 'twp_row_k', $r( 'it', 'pending', 'push', [ [ '_twp_cold_retries', '-1' ] ] ) ];
$fx['frac_translated_0.5']   = [ 'private', 'twp_row_l', $r( 'it', 'done', 'push', [ [ '_twp_translated_at', '0.5' ] ] ) ];
$fx['frac_retranslate_0.9']  = [ 'private', 'twp_row_m', $r( 'it', 'pending', 'push', [ [ '_twp_retranslate', '0.9' ] ] ) ];
$fx['serialized_array_cold'] = [ 'private', 'twp_row_n', $r( 'it', 'pending', 'push', [ [ '_twp_cold_retries', serialize( [ 1 ] ) ] ] ) ];
$fx['junk_1abc_retrans']     = [ 'private', 'twp_row_o', $r( 'it', 'pending', 'push', [ [ '_twp_retranslate', '1abc' ] ] ) ];
$fx['case_Done']             = [ 'private', 'twp_row_p', $r( 'de', 'Done', 'push' ) ];
$fx['lang_trailing_space']   = [ 'private', 'twp_row_q', $r( 'de ', 'pending', 'push' ) ];
$fx['no_meta_at_all']        = [ 'private', 'twp_row_r', [] ];
$fx['only_status']           = [ 'private', 'twp_row_s', [ [ '_twp_status', 'pending' ] ] ];
$fx['removed_lang_fr']       = [ 'private', 'twp_row_t', $r( 'fr', 'done', 'push', [ [ '_twp_translated_at', '1' ] ] ) ];
$fx['setaside_archived']     = [ 'twp_archived', 'twp_row_u', $r( 'de', 'done', 'push', [ [ '_twp_translated_at', '1' ] ] ) ];
$fx['read_row']              = [ 'private', 'twp_row_v', $r( '', 'done', 'read', [ [ '_twp_translated_at', '1' ] ] ) ];
$fx['legacy_name_dup_page']  = [ 'private', 'post-123-de', $r( 'de', 'pending', 'push' ) ]; // pre-row_key name, same page as a new-name row
$fx['legacy_name_dup_page2'] = [ 'private', 'twp_row_w', $r( 'de', 'pending', 'push' ) ];
$fx['trash_row']             = [ 'trash', 'twp_row_x', $r( 'de', 'pending', 'push' ) ];
$fx['other_type']            = [ 'private', 'x', $r( 'de', 'pending', 'push' ), 'post' ];
$fx['held_with_reason']      = [ 'private', 'twp_row_y', $r( 'de', 'pending', 'push', [ [ '_twp_held_until', (string) ( time() + 3600 ) ], [ '_twp_hold_reason', 'byok_invalid_key' ] ] ) ];
$fx['held_reason_dup']       = [ 'private', 'twp_row_z', $r( 'it', 'pending', 'push', [ [ '_twp_held_until', (string) ( time() + 3600 ) ], [ '_twp_hold_reason', 'byok_model_unavailable' ], [ '_twp_hold_reason', 'busy' ] ] ) ];
$fx['hold_expired']          = [ 'private', 'twp_row_aa', $r( 'de', 'pending', 'push', [ [ '_twp_held_until', (string) ( time() - 60 ) ], [ '_twp_hold_reason', 'busy' ] ] ) ];
$fx['held_without_reason']   = [ 'private', 'twp_row_ab', $r( 'de', 'pending', 'push', [ [ '_twp_held_until', (string) ( time() + 3600 ) ] ] ) ];
$fx['purpose_spine']         = [ 'private', 'twp_row_ac', $r( 'it', 'pending', 'push', [ [ '_twp_purpose', 'spine' ] ] ) ];
$fx['purpose_background']    = [ 'private', 'twp_row_ad', $r( 'it', 'pending', 'push', [ [ '_twp_purpose', 'background_refresh' ] ] ) ];
$fx['pipe_in_stage']         = [ 'private', 'twp_row_ae', $r( 'de', 'done', 'x|push' ) ]; // with pipe_in_status: one key under a '|' join
$fx['pipe_in_status']        = [ 'private', 'twp_row_af', $r( 'de', 'done|x', 'push' ) ];

if ( getenv( 'LIST' ) ) {
  echo implode( "\n", array_filter( array_keys( $fx ), static fn ( string $label ): bool => ! str_starts_with( $label, 'base_' ) ) ) . "\n";
  exit( 0 );
}
$only = getenv( 'ONLY' ); // optional: run single fixture + bases
$pdo->exec( 'DELETE FROM wp_posts' ); $pdo->exec( 'DELETE FROM wp_postmeta' );
$ids = [];
foreach ( $fx as $label => $f ) {
  if ( $only && ! in_array( $label, explode( ',', $only ), true ) ) continue;
  $st = $pdo->prepare( 'INSERT INTO wp_posts (post_type, post_status, post_name, post_title) VALUES (?,?,?,?)' );
  $st->execute( [ $f[3] ?? 'twp_index_item', $f[0], $f[1], $label ] ); $id = (int) $pdo->lastInsertId(); $ids[ $id ] = $label;
  foreach ( $f[2] as [ $k, $v ] ) $pdo->prepare( 'INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?,?,?)' )->execute( [ $id, $k, $v ] );
}

foreach ( $pdo->query( 'SELECT ID, post_type, post_status, post_name FROM wp_posts ORDER BY ID' )->fetchAll( PDO::FETCH_ASSOC ) as $post ) {
  $meta = [];
  $stmt = $pdo->prepare( 'SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id=? ORDER BY meta_id ASC' );
  $stmt->execute( [ (int) $post['ID'] ] );
  foreach ( $stmt->fetchAll( PDO::FETCH_NUM ) as [ $k, $v ] ) { $meta[ $k ] ??= maybe_unserialize( $v ); }
  $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][] = [ 'ID' => (int) $post['ID'], 'post_type' => $post['post_type'], 'post_status' => $post['post_status'], 'post_name' => $post['post_name'], 'meta_input' => $meta ];
  $GLOBALS[ wp_test_blog_store( 'wp_test_posts' ) ][ $post['post_type'] ][] = (int) $post['ID'];
}

$GLOBALS['wpdb'] = $w = new PdoWpdb( $pdo );
$q = new IndexQueue();
$new = $q->counts();
$w->refuse_grouping = true;
$ref = $q->counts();
ksort( $new ); ksort( $ref );
$sql = end( $w->captured );
file_put_contents( sys_get_temp_dir() . '/twp-counts-generated.sql', $sql . "\n" );
echo 'fixtures=' . implode( ',', $ids ) . "\n";
echo 'NEW ' . json_encode( $new ) . "\nREF " . json_encode( $ref ) . "\n";
echo ( $new === $ref ? 'PARITY' : 'MISMATCH' ) . "\n";
if ( [] === $ref && [] !== $new ) { echo "the row walk found no rows\n"; exit( 1 ); }
if ( $new !== $ref ) foreach ( array_unique( array_merge( array_keys( $new ), array_keys( $ref ) ) ) as $l ) foreach ( ( $new[ $l ] ?? $ref[ $l ] ) as $k => $_ ) if ( ( $new[ $l ][ $k ] ?? null ) !== ( $ref[ $l ][ $k ] ?? null ) ) echo "  $l.$k new=" . json_encode( $new[ $l ][ $k ] ?? null ) . ' ref=' . json_encode( $ref[ $l ][ $k ] ?? null ) . "\n";
exit( $new === $ref ? 0 : 1 );
