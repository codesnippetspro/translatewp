<?php
// Not part of the PHP test chain: needs a local MySQL. `bash tests/mysql/run.sh` runs the real aggregate SQL of IndexQueue::counts()
// against a disposable database and compares it with the row walk (first meta value per key, as get_post_meta returns).
// Runs the ACTUAL SQL built by IndexQueue::count_groups_in_database (33d1fa6) against real MySQL,
// and compares to a reference walk using WordPress get_post_meta first-value semantics + old (8931e7d) counts() loop.
declare(strict_types=1);
use TranslateWP\Components\IndexQueue;
$repo = dirname( __DIR__, 2 );
require $repo . '/vendor/autoload.php';
require_once $repo . '/tests/wp-test-stubs.php';
if ( ! defined( 'TRANSLATEWP_VERSION' ) ) define( 'TRANSLATEWP_VERSION', '1.2.0' );
if ( ! defined( 'ARRAY_N' ) ) define( 'ARRAY_N', 'ARRAY_N' );
wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't' ],
  'languages' => [ 'list' => [ [ 'locale' => 'en', 'default' => true, 'active' => true ], [ 'locale' => 'de', 'active' => true ], [ 'locale' => 'it', 'active' => true ] ] ] ] );

$pdo = new PDO( 'mysql:host=localhost;dbname=' . getenv( 'TWP_DB' ), 'root', '', [ PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT ] );
class PdoWpdb { public $posts='wp_posts'; public $postmeta='wp_postmeta'; public $prefix='wp_'; public $last_error=''; public $last_query=''; public $captured=[];
  function __construct( public PDO $pdo ) {}
  function prepare( string $q, ...$a ) { if ( 1 === count( $a ) && is_array( $a[0] ) ) $a = $a[0]; $i = 0;
    return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$i, $a ) { $v = $a[ $i++ ]; return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote( (string) $v ); }, $q ); }
  function get_results( string $q, $o = 'OBJECT' ) { $this->captured[] = $q; $this->last_query = $q; $s = $this->pdo->query( $q );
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

$only = getenv( 'ONLY' ); // optional: run single fixture + bases
$pdo->exec( 'DELETE FROM wp_posts' ); $pdo->exec( 'DELETE FROM wp_postmeta' );
$ids = [];
foreach ( $fx as $label => $f ) {
  if ( $only && ! in_array( $label, explode( ',', $only ), true ) ) continue;
  $st = $pdo->prepare( 'INSERT INTO wp_posts (post_type, post_status, post_name, post_title) VALUES (?,?,?,?)' );
  $st->execute( [ $f[3] ?? 'twp_index_item', $f[0], $f[1], $label ] ); $id = (int) $pdo->lastInsertId(); $ids[ $id ] = $label;
  foreach ( $f[2] as [ $k, $v ] ) $pdo->prepare( 'INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?,?,?)' )->execute( [ $id, $k, $v ] );
}

// ---- reference: WP_Query(post_type, post_status=private) + get_post_meta(..., true) first-by-meta_id + maybe_unserialize, then OLD counts() loop.
function ref_counts( PDO $pdo ): array {
  $rows = $pdo->query( "SELECT ID FROM wp_posts WHERE post_type='twp_index_item' AND post_status='private' ORDER BY ID" )->fetchAll( PDO::FETCH_COLUMN );
  $c = [];
  foreach ( $rows as $id ) {
    $meta = [];
    $stmt = $pdo->prepare( 'SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id=? ORDER BY meta_id ASC' );
    $stmt->execute( [ (int) $id ] );
    foreach ( $stmt->fetchAll( PDO::FETCH_NUM ) as [ $k, $v ] ) { $meta[ $k ] ??= maybe_unserialize( $v ); }
    $m = fn ( $k ) => $meta[ $k ] ?? '';
    $lang = (string) $m( '_twp_language' );
    if ( ! IndexQueue::is_target_row_language( $lang ) ) continue;
    $c[ $lang ] ??= [ 'total' => 0, 'done' => 0, 'dead' => 0, 'pending_extract' => 0, 'pending_push' => 0, 'waiting_push' => 0, 'translated' => 0, 'confirming' => 0, 'repairing' => 0, 'retranslating' => 0 ];
    $c[ $lang ]['total']++;
    $s = (string) $m( '_twp_status' );
    if ( 'done' === $s ) { $c[ $lang ]['done']++;
      if ( (int) $m( '_twp_translated_at' ) > 0 ) $c[ $lang ]['translated']++; elseif ( (int) $m( '_twp_retranslating' ) > 0 ) $c[ $lang ]['retranslating']++; else $c[ $lang ]['confirming']++;
    } elseif ( 'dead' === $s ) { $c[ $lang ]['dead']++; }
    else { if ( 'extract' === (string) $m( '_twp_stage' ) ) $c[ $lang ]['pending_extract']++; else $c[ $lang ]['pending_push']++;
      if ( (int) $m( '_twp_cold_retries' ) > 0 ) $c[ $lang ]['repairing']++; elseif ( (int) $m( '_twp_retranslate' ) > 0 ) $c[ $lang ]['retranslating']++; }
  }
  return $c;
}

$GLOBALS['wpdb'] = $w = new PdoWpdb( $pdo );
$q = new IndexQueue();
$new = $q->counts();               // production code path: count_groups() -> count_groups_in_database() with snapshot null
$ref = ref_counts( $pdo );
ksort( $new ); ksort( $ref );
$sql = end( $w->captured );
file_put_contents( sys_get_temp_dir() . '/twp-counts-generated.sql', $sql . "\n" );
echo 'fixtures=' . implode( ',', $ids ) . "\n";
echo 'NEW ' . json_encode( $new ) . "\nREF " . json_encode( $ref ) . "\n";
echo ( $new === $ref ? 'PARITY' : 'MISMATCH' ) . "\n";
if ( $new !== $ref ) foreach ( array_unique( array_merge( array_keys( $new ), array_keys( $ref ) ) ) as $l ) foreach ( ( $new[ $l ] ?? $ref[ $l ] ) as $k => $_ ) if ( ( $new[ $l ][ $k ] ?? null ) !== ( $ref[ $l ][ $k ] ?? null ) ) echo "  $l.$k new=" . json_encode( $new[ $l ][ $k ] ?? null ) . ' ref=' . json_encode( $ref[ $l ][ $k ] ?? null ) . "\n";
