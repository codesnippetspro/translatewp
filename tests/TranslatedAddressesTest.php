<?php

declare(strict_types=1);

// A page can have its own address in a language: /it/chi-siamo/ for the page
// at /about/. Off by default, with nothing read and nothing changed; once on,
// the translated address resolves, redirects when it is not the written form,
// and every address built for the page follows it.

use TranslateWP\Components\AddressStore;
use TranslateWP\Components\LanguageUrl;
use TranslateWP\Components\LinkLocalizer;
use TranslateWP\Components\PageLinks;
use TranslateWP\Components\Options;
use TranslateWP\Components\TranslatedAddresses;
use TranslateWP\Functionality\LanguageRouting;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

$failures = 0;

// WordPress's own rewrite rules, in the order core holds them.
$GLOBALS['wp_rewrite'] = new class() {
	public array $endpoints = [ [ 0, 'amp', 'amp' ] ];

	public function wp_rewrite_rules(): array {
		return [
			'category/(.+?)/feed/(feed|rdf|rss|rss2|atom)/?$' => 'index.php?category_name=$matches[1]&feed=$matches[2]',
			'category/(.+?)/?$'                               => 'index.php?category_name=$matches[1]',
			'tag/(.+?)/?$'                                    => 'index.php?tag=$matches[1]',
			'author/([^/]+)/?$'                               => 'index.php?author_name=$matches[1]',
			'search/(.+)/?$'                                  => 'index.php?s=$matches[1]',
			'type/([^/]+)/?$'                                 => 'index.php?post_format=$matches[1]',
			'shop/?$'                                         => 'index.php?post_type=product',
			'product/([^/]+)(?:/([0-9]+))?/?$'                => 'index.php?product=$matches[1]&page=$matches[2]',
			'blog/([0-9]{4})/([^/]+)(?:/([0-9]+))?/?$'        => 'index.php?year=$matches[1]&name=$matches[2]&page=$matches[3]',
			'([0-9]{4})/([0-9]{1,2})/?$'                      => 'index.php?year=$matches[1]&monthnum=$matches[2]',
			'([0-9]{4})/?$'                                   => 'index.php?year=$matches[1]',
			'(.?.+?)(?:/([0-9]+))?/?$'                        => 'index.php?pagename=$matches[1]&page=$matches[2]',
		];
	}
};

function assert_same( $expected, $actual, string $message ): void {
	global $failures;
	if ( $expected !== $actual ) {
		fwrite( STDERR, $message . ': expected ' . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $actual ) . "\n" );
		$failures++;
	}
}

class MemoryAddressStore implements AddressStore {
	public array $rows   = [];
	public int $touched  = 0;
	public bool $created = false;
	public bool $table_ok = true;
	public int $fail_in = 0;
	public bool $dropped = false;
	private int $next    = 1;

	public function find( string $locale, string $path_hash ): ?array {
		++$this->touched;
		foreach ( $this->rows as $row ) {
			if ( $row['locale'] === $locale && $row['path_hash'] === $path_hash ) {
				return $row;
			}
		}
		return null;
	}

	public function for_object( int $object_id, string $locale ): array {
		++$this->touched;
		return array_values( array_filter( $this->rows, static fn ( $row ) => $row['object_id'] === $object_id && $row['locale'] === $locale ) );
	}

	public function active_for_object( int $object_id ): array {
		++$this->touched;
		return array_values( array_filter( $this->rows, static fn ( $row ) => $row['object_id'] === $object_id && 'active' === $row['status'] ) );
	}

	public function active_for_objects( array $object_ids ): array {
		++$this->touched;
		return array_values( array_filter( $this->rows, static fn ( $row ) => in_array( $row['object_id'], array_map( 'intval', $object_ids ), true ) && 'active' === $row['status'] ) );
	}

	public function find_many( string $locale, array $path_hashes ): array {
		++$this->touched;
		$found = [];
		foreach ( $this->rows as $row ) {
			if ( $row['locale'] === $locale && in_array( $row['path_hash'], $path_hashes, true ) ) {
				$found[ $row['path_hash'] ] = $row;
			}
		}
		return $found;
	}

	public function active_locales(): array {
		++$this->touched;
		return array_values( array_unique( array_column( array_filter( $this->rows, static fn ( $row ) => 'active' === $row['status'] ), 'locale' ) ) );
	}

	public $before_activate = null;

	public function activate_if_absent( array $row ): ?int {
		++$this->touched;
		if ( null !== $this->before_activate ) {
			$hook                  = $this->before_activate;
			$this->before_activate = null;
			$hook();
		}
		foreach ( $this->rows as $existing ) {
			if ( (int) $existing['object_id'] === (int) $row['object_id'] && $existing['locale'] === $row['locale'] && 'active' === $existing['status'] ) {
				return null;
			}
		}
		return $this->save( [ 'status' => 'active' ] + $row );
	}

	public $before_swap = null;

	public function swap_suggestion( int $id, string $from, string $to ): bool {
		++$this->touched;
		if ( null !== $this->before_swap ) {
			$hook              = $this->before_swap;
			$this->before_swap = null;
			$hook();
		}
		if ( ! isset( $this->rows[ $id ] ) || (string) ( $this->rows[ $id ]['suggestion'] ?? '' ) !== $from ) {
			return false;
		}
		$this->rows[ $id ]['suggestion'] = $to;
		return true;
	}

	public bool $fail_retire = false;

	public function retire_active(): ?int {
		++$this->touched;
		if ( $this->fail_retire ) {
			return null;
		}
		$changed = 0;
		foreach ( $this->rows as $id => $row ) {
			if ( 'active' === $row['status'] ) {
				$this->rows[ $id ]['status']     = 'redirect';
				$this->rows[ $id ]['suggestion'] = '';
				$this->rows[ $id ]['updated']    = sprintf( '%08d', ++$this->clock );
				++$changed;
			}
		}
		return $changed;
	}

	public function crowded( int $limit ): array {
		++$this->touched;
		$counts = [];
		foreach ( $this->rows as $row ) {
			if ( 'redirect' === $row['status'] ) {
				$key = $row['object_id'] . '|' . $row['locale'];
				$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
			}
		}
		$pairs = [];
		foreach ( $counts as $key => $count ) {
			if ( $count > $limit ) {
				[ $object_id, $locale ] = explode( '|', $key );
				$pairs[]                = [ (int) $object_id, $locale ];
			}
		}
		return $pairs;
	}

	private int $clock = 0;

	public function save( array $row ): int {
		++$this->touched;
		if ( $this->fail_in > 0 && 0 === --$this->fail_in ) {
			return 0;
		}
		$row['updated']   = sprintf( '%08d', ++$this->clock );
		$row['object_id'] = (int) $row['object_id'];
		if ( empty( $row['id'] ) ) {
			$row['id'] = $this->next++;
		}
		$this->rows[ $row['id'] ] = $row;
		return (int) $row['id'];
	}

	public function delete( int $id ): void {
		unset( $this->rows[ $id ] );
	}

	public function delete_object( int $object_id ): void {
		$this->rows = array_filter( $this->rows, static fn ( $row ) => $row['object_id'] !== $object_id );
	}

	public function create(): bool {
		$this->created = $this->table_ok;
		return $this->table_ok;
	}

	public function drop(): void {
		$this->dropped = true;
	}
}

function seed( bool $on = true ): MemoryAddressStore {
	wp_test_reset( [] );
	$GLOBALS['wp_test_home_url'] = 'https://example.com';
	Options::update(
		'languages.list',
		[
			'en-us' => [ 'locale' => 'en-us', 'slug' => 'en', 'active' => true, 'default' => true ],
			'it'    => [ 'locale' => 'it', 'slug' => 'it', 'active' => true, 'default' => false ],
			'de'    => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
			'ru'    => [ 'locale' => 'ru', 'slug' => 'ru', 'active' => true, 'default' => false ],
		]
	);
	$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] = [
		[ 'ID' => 10, 'post_type' => 'page', 'post_name' => 'about' ],
		[ 'ID' => 11, 'post_type' => 'page', 'post_name' => 'team', 'post_parent' => 10 ],
		[ 'ID' => 12, 'post_type' => 'page', 'post_name' => 'contacts' ],
		[ 'ID' => 13, 'post_type' => 'page', 'post_name' => 'jobs' ],
		[ 'ID' => 14, 'post_type' => 'attachment', 'post_name' => 'photo' ],
		[ 'ID' => 99, 'post_type' => 'page', 'post_name' => 'home' ],
	];
	$GLOBALS['wp_test_permalinks']    = [
		10 => 'https://example.com/about/',
		11 => 'https://example.com/about/team/',
		12 => 'https://example.com/contacts/',
		13 => 'https://example.com/jobs/',
	];
	$GLOBALS['wp_test_url_to_postid'] = [
		'https://example.com/about/'      => 10,
		'https://example.com/about/team/' => 11,
		'https://example.com/contacts/'   => 12,
		'https://example.com/jobs/'       => 13,
	];
	update_option( 'page_on_front', 99 );
	update_option( 'permalink_structure', '/%postname%/' );
	update_option( TranslatedAddresses::OPTION, $on ? '1' : '' );
	update_option( TranslatedAddresses::SCHEMA_OPTION, '1' );
	$store = new MemoryAddressStore();
	TranslatedAddresses::use_store( $store );
	LanguageUrl::set_requested_locale( '' );

	return $store;
}

function routing( string $uri ): LanguageRouting {
	$_SERVER['REQUEST_URI']    = $uri;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	LanguageUrl::set_requested_locale( '' );

	return new LanguageRouting( 'translatewp', '1.0.0' );
}

// --- Off: nothing is read and every address is as before ---
$store          = seed( false );
$store->rows[1] = [ 'id' => 1, 'locale' => 'it', 'object_id' => 10, 'slug' => 'chi-siamo', 'path' => 'chi-siamo', 'path_hash' => md5( 'it|chi-siamo' ), 'status' => 'active', 'origin' => 'manual' ];
assert_same( [ 'locale' => 'it', 'path' => '/chi-siamo/' ], LanguageUrl::split_path( '/it/chi-siamo/' ), 'Off: the path after the folder is left as written' );
assert_same( 'https://example.com/it/about/', LanguageUrl::localize( 'https://example.com/about/', 'it' ), 'Off: the translated address is folder plus source path' );
assert_same( [], TranslatedAddresses::page_context(), 'Off: the page carries no addresses' );
assert_same( 0, $store->touched, 'Off: the table is never read' );

// --- On: a translated address resolves to its source page ---
$store = seed();
assert_same( true, TranslatedAddresses::set( 10, 'it', 'Chi Siamo' )['ok'], 'A page gets a translated address' );
assert_same( [ 'locale' => 'it', 'path' => '/about/' ], LanguageUrl::split_path( '/it/chi-siamo/' ), 'The translated address names the source page path' );
assert_same( [ 'locale' => 'it', 'path' => '/about' ], LanguageUrl::split_path( '/it/chi-siamo' ), 'The written form without a trailing slash is kept, so WordPress can redirect it' );
assert_same( [ 'locale' => 'it', 'path' => '/about/page/2/' ], LanguageUrl::split_path( '/it/chi-siamo/page/2/' ), 'A page number after the address is kept' );
assert_same( [ 'locale' => 'it', 'path' => '/about/feed/' ], LanguageUrl::split_path( '/it/chi-siamo/feed/' ), 'A feed after the address is kept' );
assert_same( [ 'locale' => 'it', 'path' => '/xyz/' ], LanguageUrl::split_path( '/it/xyz/' ), 'An unknown path stays as written' );
assert_same( [ 'locale' => 'it', 'path' => '/about/' ], LanguageUrl::split_path( '/it/about/' ), 'The source path of a page still resolves' );
assert_same( [ 'locale' => 'de', 'path' => '/chi-siamo/' ], LanguageUrl::split_path( '/de/chi-siamo/' ), 'An address belongs to its own language only' );

// --- Endpoints WordPress and plugins register follow the address ---
assert_same( [ 'locale' => 'it', 'path' => '/about/amp/' ], LanguageUrl::split_path( '/it/chi-siamo/amp/' ), 'A registered endpoint after the address is kept' );
assert_same( [ 'locale' => 'it', 'path' => '/about/trackback/' ], LanguageUrl::split_path( '/it/chi-siamo/trackback/' ), 'as is the trackback endpoint' );
assert_same( 'https://example.com/it/chi-siamo/amp/', LanguageUrl::localize( 'https://example.com/about/amp/', 'it' ), 'and is printed after the translated address' );
assert_same( [ 'locale' => 'it', 'path' => '/chi-siamo/unknown/' ], LanguageUrl::split_path( '/it/chi-siamo/unknown/' ), 'a path with an unregistered ending is left as written' );
$GLOBALS['wp_test_is_singular']       = true;
$GLOBALS['wp_test_queried_object_id'] = 10;
$routing = routing( '/it/about/amp/' );
$routing->route( true );
assert_same( 'https://example.com/it/chi-siamo/amp/', $routing->address_redirect(), 'The source path with an endpoint redirects with its endpoint' );
$GLOBALS['wp_test_is_singular'] = false;

// --- Every address built for the page follows it ---
assert_same( 'https://example.com/it/chi-siamo/', LanguageUrl::localize( 'https://example.com/about/', 'it' ), 'The page address in Italian is its translated address' );
assert_same( 'https://example.com/it/chi-siamo/?a=1#top', LanguageUrl::localize( 'https://example.com/about/?a=1#top', 'it' ), 'Query and fragment stay' );
assert_same( 'https://example.com/it/chi-siamo/page/2/', LanguageUrl::localize( 'https://example.com/about/page/2/', 'it' ), 'A page number stays after the translated address' );
assert_same( 'https://example.com/de/about/', LanguageUrl::localize( 'https://example.com/about/', 'de' ), 'A language without a translated address keeps folder plus source path' );
assert_same( 'https://example.com/about/', LanguageUrl::localize( 'https://example.com/it/chi-siamo/', 'en-us' ), 'Back to the default language gives the source address' );
assert_same( 'https://example.com/about/', LanguageUrl::source( 'https://example.com/it/chi-siamo/' ), 'The source address of a translated address' );
assert_same( 'https://example.com/de/about/', LanguageUrl::localize( 'https://example.com/it/chi-siamo/', 'de' ), 'From one language to another through the source page' );
assert_same( 'https://example.com/it/chi-siamo/', LanguageUrl::localize( 'https://example.com/it/about/', 'it', 10 ), 'A caller that knows the id needs no lookup' );
assert_same( 'https://example.com/it/', LanguageUrl::localize( 'https://example.com/', 'it' ), 'The home page keeps the folder only' );
assert_same( 'https://example.com/it/jobs/', LanguageUrl::localize( 'https://example.com/jobs/', 'it' ), 'A page without an address is unchanged' );

// --- Whether a language has any address is not read from the table on every request ---
TranslatedAddresses::forget();
$touched = $store->touched;
assert_same( true, TranslatedAddresses::has_any( 'it' ) && ! TranslatedAddresses::has_any( 'de' ), 'The languages that have addresses are known' );
assert_same( $touched, $store->touched, 'without reading the table' );

// --- The browser gets the addresses of the page being shown ---
$GLOBALS['wp_test_is_singular']       = true;
$GLOBALS['wp_test_queried_object_id'] = 10;
assert_same(
	[
		'source_url' => 'https://example.com/about/',
		'alternates' => [
			'en-us' => 'https://example.com/about/',
			'it'    => 'https://example.com/it/chi-siamo/',
			'de'    => 'https://example.com/de/about/',
			'ru'    => 'https://example.com/ru/about/',
		],
	],
	TranslatedAddresses::page_context(),
	'The page context names the source address and every language address'
);
$GLOBALS['wp_test_queried_object_id'] = 13;
assert_same( [], TranslatedAddresses::page_context(), 'A page without an address adds nothing to the context' );

// --- A sitemap entry knows its post, so no lookup by address is made for it ---
update_option( TranslatedAddresses::OPTION, '1' );
$routing = new LanguageRouting( 'translatewp', '1.0.0' );
$mapped                           = $GLOBALS['wp_test_url_to_postid'];
$GLOBALS['wp_test_url_to_postid'] = [];
TranslatedAddresses::forget();
$routing->know_sitemap_entry( [ 'loc' => 'https://example.com/about/' ], (object) [ 'ID' => 10 ] );
assert_same( 'https://example.com/it/chi-siamo/', LanguageUrl::localize( 'https://example.com/about/', 'it' ), 'A known sitemap address is translated without a lookup by address' );
$GLOBALS['wp_test_url_to_postid'] = $mapped;
TranslatedAddresses::forget();

// --- Routing ---
$routing = routing( '/it/chi-siamo/?x=1' );
$routing->route( true );
assert_same( '/about/?x=1', $_SERVER['REQUEST_URI'], 'WordPress resolves the source page for a translated address' );
assert_same( 'it', LanguageUrl::requested_locale(), 'and the language is the folder language' );
assert_same( '', $routing->address_redirect(), 'The written form of an address does not redirect' );

$routing = routing( '/it/about/?x=1' );
$routing->route( true );
$GLOBALS['wp_test_queried_object_id'] = 10;
assert_same( 'https://example.com/it/chi-siamo/?x=1', $routing->address_redirect(), 'Folder plus source path of a page with an address redirects to it' );
$GLOBALS['wp_test_is_preview'] = true;
assert_same( '', $routing->address_redirect(), 'A preview is never redirected' );
$GLOBALS['wp_test_is_preview'] = false;

$routing = routing( '/de/about/' );
$routing->route( true );
assert_same( '', $routing->address_redirect(), 'A language without an address for the page does not redirect' );

$routing = routing( '/it/Chi-Siamo/' );
$routing->route( true );
assert_same( 'https://example.com/it/chi-siamo/', $routing->address_redirect(), 'Another case of the address redirects to the written form' );

// --- An address that was replaced redirects to the new one ---
assert_same( true, TranslatedAddresses::set( 10, 'it', 'Chi Siamo Noi' )['ok'], 'The address is edited' );
$routing = routing( '/it/chi-siamo/page/2/?x=1' );
$routing->route( true );
assert_same( '/about/page/2/?x=1', $_SERVER['REQUEST_URI'], 'The old address still names the page' );
assert_same( 'https://example.com/it/chi-siamo-noi/page/2/?x=1', $routing->address_redirect(), 'The old address redirects to the current one, suffix and query kept' );
assert_same( 'https://example.com/it/chi-siamo-noi/', LanguageUrl::localize( 'https://example.com/about/', 'it' ), 'Addresses built for the page use the new one' );
for ( $n = 1; $n <= 7; $n++ ) {
	TranslatedAddresses::set( 10, 'it', "nome $n" );
}
$redirects = array_filter( $store->rows, static fn ( $row ) => 10 === $row['object_id'] && 'redirect' === $row['status'] );
assert_same( 5, count( $redirects ), 'At most five old addresses are kept per page and language' );

// --- The old addresses kept are the most recently retired ---
$store = seed();
foreach ( [ 'a', 'b', 'c', 'd', 'e', 'f', 'a', 'g' ] as $word ) {
	TranslatedAddresses::set( 10, 'it', "nome-$word" );
}
$kept = array_map( static fn ( $row ) => $row['slug'], array_filter( $store->rows, static fn ( $row ) => 'redirect' === $row['status'] ) );
sort( $kept );
assert_same( [ 'nome-a', 'nome-c', 'nome-d', 'nome-e', 'nome-f' ], $kept, 'The address retired longest ago is dropped, not the one retired last' );

// --- A failed write keeps the address the page had ---
$store = seed();
TranslatedAddresses::set( 10, 'it', 'prima' );
$store->fail_in = 1;
assert_same( 'write_failed', TranslatedAddresses::set( 10, 'it', 'dopo' )['error'] ?? '', 'A new address that cannot be stored is reported' );
assert_same( [ 'prima' ], array_values( array_map( static fn ( $row ) => $row['slug'], array_filter( $store->rows, static fn ( $row ) => 'active' === $row['status'] ) ) ), 'and the page keeps the one it had' );
$store->fail_in = 2;
assert_same( 'write_failed', TranslatedAddresses::set( 10, 'it', 'dopo' )['error'] ?? '', 'An old address that cannot be retired is reported' );
assert_same( [ 'prima' ], array_values( array_map( static fn ( $row ) => $row['slug'], $store->rows ) ), 'and the new one is taken back, leaving the page as it was' );

// --- Setting an address ---
$store = seed();
TranslatedAddresses::set( 10, 'it', 'chi-siamo' );
assert_same( 'taken', TranslatedAddresses::set( 12, 'it', 'chi-siamo' )['error'] ?? '', 'Two pages cannot share an address in a language' );
assert_same( true, TranslatedAddresses::set( 12, 'de', 'chi-siamo' )['ok'], 'The same address in another language is fine' );
assert_same( 'reserved', TranslatedAddresses::set( 12, 'it', 'wp-json' )['error'] ?? '', 'A reserved word is refused' );
assert_same( 'reserved', TranslatedAddresses::set( 12, 'it', 'de' )['error'] ?? '', 'A language folder is refused' );
assert_same( 'source_address', TranslatedAddresses::set( 12, 'it', 'jobs' )['error'] ?? '', 'The source address of another page is refused' );
assert_same( 'front_page', TranslatedAddresses::set( 99, 'it', 'casa' )['error'] ?? '', 'The front page keeps the language home' );
assert_same( 'unsupported_object', TranslatedAddresses::set( 14, 'it', 'foto' )['error'] ?? '', 'Only posts and pages have addresses' );
update_option( 'permalink_structure', '' );
assert_same( 'plain_permalinks', TranslatedAddresses::set( 12, 'it', 'contatti' )['error'] ?? '', 'A site with plain permalinks has no translated addresses' );
update_option( 'permalink_structure', '/%postname%/' );
assert_same( 'unknown_language', TranslatedAddresses::set( 12, 'en-us', 'contatti' )['error'] ?? '', 'The default language has none' );
assert_same( 'empty_slug', TranslatedAddresses::set( 12, 'it', '---' )['error'] ?? '', 'Nothing is not an address' );
TranslatedAddresses::set( 12, 'it', 'contatti', 'manual' );
assert_same( 'manual_kept', TranslatedAddresses::set( 12, 'it', 'recapiti', 'ai' )['error'] ?? '', 'A manual address is never replaced by a generated one' );
assert_same( 'contatti', $store->for_object( 12, 'it' )[0]['slug'], 'and it stays' );

// --- An address can be checked without writing it ---
$store = seed();
TranslatedAddresses::set( 10, 'it', 'chi-siamo' );
$rows = $store->rows;
assert_same( [ 'ok' => true, 'path' => 'contatti', 'changed' => true ], TranslatedAddresses::check( 12, 'it', 'Contatti' ), 'A free address is accepted' );
assert_same( 'taken', TranslatedAddresses::check( 12, 'it', 'chi-siamo' )['error'] ?? '', 'a taken one is refused' );
assert_same( 'reserved', TranslatedAddresses::check( 12, 'it', 'category' )['error'] ?? '', 'a route is refused' );
assert_same( 'too_long', TranslatedAddresses::check( 12, 'it', str_repeat( 'あ', 22 ) )['error'] ?? '', 'an address too long once encoded is refused' );
assert_same( 'unknown_language', TranslatedAddresses::check( 12, 'en-us', 'contatti' )['error'] ?? '', 'as the same checks as set() make' );
assert_same( $rows, $store->rows, 'and nothing was written' );
assert_same( 'fe', TranslatedAddresses::fold( 'FÉ' ) === 'fé' ? 'fe' : 'no', 'Letters are folded to lower case' );
assert_same( TranslatedAddresses::fold( "Cafe\u{0301}" ), TranslatedAddresses::fold( 'Café' ), 'and to one composed form' );

// --- Hierarchy ---
$store = seed();
TranslatedAddresses::set( 11, 'it', 'squadra' );
assert_same( 'about/squadra', $store->for_object( 11, 'it' )[0]['path'], 'A child page under a parent without an address uses the parent source segment' );
TranslatedAddresses::set( 10, 'it', 'chi-siamo' );
$active_child = array_values( array_filter( $store->for_object( 11, 'it' ), static fn ( $row ) => 'active' === $row['status'] ) )[0];
assert_same( 'chi-siamo/squadra', $active_child['path'], 'A parent address moves the addresses of its children' );
assert_same( [ 'locale' => 'it', 'path' => '/about/team/' ], LanguageUrl::split_path( '/it/chi-siamo/squadra/' ), 'The child resolves under the parent address' );
assert_same( [ 'locale' => 'it', 'path' => '/about/team/' ], LanguageUrl::split_path( '/it/about/squadra/' ), 'and under its old address' );
TranslatedAddresses::set( 10, 'it', 'noi' );
$active_child = array_values( array_filter( $store->for_object( 11, 'it' ), static fn ( $row ) => 'active' === $row['status'] ) )[0];
assert_same( 'noi/squadra', $active_child['path'], 'The child follows its parent again when the parent is renamed once more' );
assert_same( [ 'locale' => 'it', 'path' => '/about/team/' ], LanguageUrl::split_path( '/it/chi-siamo/squadra/' ), 'and the previous parent address still reaches it' );

// --- Routes WordPress keeps for itself are refused ---
$store = seed();
foreach ( [ 'category', 'tag', 'author', 'search', 'type', '2024', 'shop', 'product', '12' ] as $word ) {
	assert_same( 'reserved', TranslatedAddresses::set( 12, 'it', $word )['error'] ?? '', "'$word' is a route or a number and is refused" );
}
assert_same( true, TranslatedAddresses::set( 12, 'it', 'contatti' )['ok'], 'An ordinary word is accepted' );
assert_same( [], array_filter( $store->rows, static fn ( $row ) => 'contatti' !== $row['slug'] ), 'and nothing was stored for the refused ones' );

// --- The core route words are kept even when the rewrite rules are not at hand ---
$store    = seed();
$rules    = $GLOBALS['wp_rewrite'];
$GLOBALS['wp_rewrite'] = new class() {
	public string $category_base = '/themen/';
	public array $endpoints      = [];
};
foreach ( [ 'category', 'tag', 'author', 'search', 'type', 'themen' ] as $word ) {
	assert_same( 'reserved', TranslatedAddresses::set( 12, 'it', $word )['error'] ?? '', "'$word' is refused without rewrite rules" );
}
assert_same( true, TranslatedAddresses::set( 12, 'it', 'contatti' )['ok'], 'and an ordinary word is accepted' );
$GLOBALS['wp_rewrite'] = $rules;

// --- A page published later at an address a row holds never shares it ---
$store = seed();
TranslatedAddresses::set( 10, 'it', 'chi-siamo' );
TranslatedAddresses::set( 10, 'it', 'recapiti' );
$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][] = [ 'ID' => 20, 'post_type' => 'page', 'post_name' => 'recapiti' ];
$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][] = [ 'ID' => 21, 'post_type' => 'page', 'post_name' => 'chi-siamo' ];
$GLOBALS['wp_test_permalinks'][20]                          = 'https://example.com/recapiti/';
$GLOBALS['wp_test_permalinks'][21]                          = 'https://example.com/chi-siamo/';
$GLOBALS['wp_test_url_to_postid']['https://example.com/recapiti/']  = 20;
$GLOBALS['wp_test_url_to_postid']['https://example.com/chi-siamo/'] = 21;
TranslatedAddresses::forget();
assert_same( 'https://example.com/it/chi-siamo/', LanguageUrl::localize( 'https://example.com/chi-siamo/', 'it', 21 ), 'A page at the source address of an old address is printed there' );
assert_same( [ 'locale' => 'it', 'path' => '/chi-siamo/' ], LanguageUrl::split_path( '/it/chi-siamo/' ), 'and the old address gives way to it' );
$printed = LanguageUrl::localize( 'https://example.com/recapiti/', 'it', 20 );
assert_same( 'https://example.com/it/recapiti-2/', $printed, 'A page whose source address is an address in use gets an address of its own' );
assert_same( [ 'locale' => 'it', 'path' => '/recapiti/' ], LanguageUrl::split_path( '/it/recapiti-2/' ), 'which leads back to that page' );
assert_same( [ 'locale' => 'it', 'path' => '/about/' ], LanguageUrl::split_path( '/it/recapiti/' ), 'while the address in use keeps its page' );
assert_same( 'https://example.com/about/', LanguageUrl::source( 'https://example.com/it/recapiti/' ), 'and its source address' );

$store = seed();
TranslatedAddresses::set( 10, 'it', 'recapiti' );
$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][] = [ 'ID' => 20, 'post_type' => 'page', 'post_name' => 'recapiti' ];
$GLOBALS['wp_test_permalinks'][20]                          = 'https://example.com/recapiti/';
$GLOBALS['wp_test_url_to_postid']['https://example.com/recapiti/'] = 20;
TranslatedAddresses::forget();
assert_same( [ 'locale' => 'it', 'path' => '/about/' ], LanguageUrl::split_path( '/it/recapiti/' ), 'Asked for first, the address in use still answers with its page' );
assert_same( 'https://example.com/it/recapiti-2/', LanguageUrl::localize( 'https://example.com/recapiti/', 'it', 20 ), 'and the other page was already moved off it' );

// --- A post keeps the source permalink prefix and only its last segment is translated ---
$store = seed();
update_option( 'permalink_structure', '/blog/%year%/%postname%/' );
$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][] = [ 'ID' => 30, 'post_type' => 'post', 'post_name' => 'hello' ];
$GLOBALS['wp_test_permalinks'][30]                          = 'https://example.com/blog/2024/hello/';
assert_same( true, TranslatedAddresses::set( 30, 'it', 'ciao' )['ok'], 'A post gets an address' );
assert_same( 'blog/2024/ciao', $store->for_object( 30, 'it' )[0]['path'], 'which keeps the base and the date of its source permalink' );
assert_same( true, TranslatedAddresses::set( 12, 'it', 'ciao' )['ok'], 'A page can use the same last segment' );
assert_same( 'https://example.com/it/blog/2024/ciao/', LanguageUrl::localize( 'https://example.com/blog/2024/hello/', 'it', 30 ), 'The post is printed under its prefix' );
assert_same( [ 'locale' => 'it', 'path' => '/blog/2024/hello/' ], LanguageUrl::split_path( '/it/blog/2024/ciao/' ), 'and read back to its source permalink' );
assert_same( [ 'locale' => 'it', 'path' => '/contacts/' ], LanguageUrl::split_path( '/it/ciao/' ), 'while the page keeps the top level address' );

// --- A deleted page leaves no address behind even while the switch is off ---
$store = seed();
TranslatedAddresses::set( 12, 'it', 'contatti' );
update_option( TranslatedAddresses::OPTION, '' );
new LanguageRouting( 'translatewp', '1.0.0' );
do_action( 'before_delete_post', 12 );
assert_same( [], $store->rows, 'The addresses of a page deleted while the switch is off are removed' );

// --- What was read for one site is not reused for another on a network ---
$store = seed();
TranslatedAddresses::set( 10, 'it', 'chi-siamo' );
new LanguageRouting( 'translatewp', '1.0.0' );
assert_same( 'chi-siamo', TranslatedAddresses::path_of( 10, 'it' ), 'The address is read' );
$store->rows[ array_key_first( $store->rows ) ]['path'] = 'altro-sito';
assert_same( 'chi-siamo', TranslatedAddresses::path_of( 10, 'it' ), 'and kept for the request' );
do_action( 'switch_blog', 2, 1 );
assert_same( 'altro-sito', TranslatedAddresses::path_of( 10, 'it' ), 'but read again once the request moves to another site' );

// --- Many links cost a few reads, not one each ---
$store = seed();
$resolver = new class() extends ArrayObject {
	public int $reads = 0;

	public function offsetGet( mixed $key ): mixed {
		++$this->reads;
		return parent::offsetGet( $key );
	}
};
$links = [];
for ( $n = 0; $n < 100; $n++ ) {
	$id                                                          = 1000 + $n;
	$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][] = [ 'ID' => $id, 'post_type' => 'page', 'post_name' => "p$n" ];
	$GLOBALS['wp_test_permalinks'][ $id ]                        = "https://example.com/p$n/";
	$resolver[ "https://example.com/p$n/" ]                      = $id;
	$links[ $n ]                                                 = "https://example.com/p$n/";
	if ( 0 === $n % 2 ) {
		TranslatedAddresses::set( $id, 'it', "indirizzo-$n" );
	}
}
$GLOBALS['wp_test_url_to_postid'] = $resolver;
$_SERVER['REQUEST_METHOD']        = 'GET';
LinkLocalizer::reset();
LanguageUrl::set_requested_locale( 'it' );

// Links WordPress builds from a post it holds: the addresses are read together.
TranslatedAddresses::forget();
$store->touched = 0;
TranslatedAddresses::expect( range( 1000, 1099 ) );
$printed = [];
foreach ( $links as $n => $url ) {
	$printed[ $n ] = LanguageUrl::localize( $url, 'it', 1000 + $n );
}
assert_same( 'https://example.com/it/indirizzo-0/', $printed[0], 'A link to a page with an address leads to it' );
assert_same( 'https://example.com/it/p1/', $printed[1], 'and one to a page without keeps folder plus source path' );
assert_same( true, $store->touched <= 4, "100 links to known posts read the table in a few queries, got $store->touched" );
assert_same( 0, $resolver->reads, 'and look up no address' );

// Links typed into content: only a bounded number are looked up, the rest keep folder plus source path.
TranslatedAddresses::forget();
$store->touched = 0;
$resolver->reads = 0;
$html            = '';
foreach ( $links as $url ) {
	$html .= '<a href="' . $url . '">x</a>';
}
$out = PageLinks::localize( $html );
assert_same( true, $resolver->reads <= 25, "100 distinct content links look up at most 25 addresses, got $resolver->reads" );
assert_same( true, $store->touched <= 6, "and read the table in a few queries, got $store->touched" );
assert_same( true, false !== strpos( $out, 'href="https://example.com/it/indirizzo-0/"' ), 'the links that were looked up lead to the address' );
assert_same( true, false !== strpos( $out, 'href="https://example.com/it/p98/"' ), 'the others keep folder plus source path, which redirects to the address' );

// Links WordPress already printed in the language are not looked at again: no read of the table, no lookup by address.
$counter = new class() extends ArrayObject {
	public int $asked = 0;

	public function offsetExists( mixed $key ): bool {
		++$this->asked;
		return parent::offsetExists( $key );
	}
};
foreach ( $resolver as $url => $id ) {
	$counter[ $url ] = $id;
}
$GLOBALS['wp_test_url_to_postid'] = $counter;
TranslatedAddresses::forget();
LinkLocalizer::reset();
LanguageUrl::set_requested_locale( 'it' );
$store->touched = 0;
$html           = '';
foreach ( range( 0, 99 ) as $n ) {
	$html .= '<a href="https://example.com/it/' . ( 0 === $n % 2 ? "indirizzo-$n" : "p$n" ) . '/">Menu ' . $n . '</a>';
}
assert_same( $html, PageLinks::localize( $html ), '100 links already in the language stay as they are' );
assert_same( [ 0, true ], [ $counter->asked, $store->touched <= 2 ], '100 links already in the language cost no lookup by address and at most 2 reads of the table, got ' . $counter->asked . ' lookups and ' . $store->touched . ' reads' );

$mixed = '';
foreach ( range( 0, 99 ) as $n ) {
	$mixed .= '<a href="' . ( 0 === $n % 2 ? "https://example.com/it/indirizzo-$n/" : "https://example.com/p$n/" ) . '">x</a>';
}
$counter->asked = 0;
TranslatedAddresses::forget();
LinkLocalizer::reset();
$store->touched = 0;
$out            = PageLinks::localize( $mixed );
assert_same( true, false !== strpos( $out, 'href="https://example.com/it/p99/"' ) && false !== strpos( $out, 'href="https://example.com/it/indirizzo-0/"' ), 'Links in the language and links not yet in it are told apart' );
assert_same( true, $counter->asked <= 25 && $store->touched <= 6, "50 links in the language and 50 not: at most 25 lookups and a few reads, got $counter->asked lookups and $store->touched reads" );

// An address already in another language folder is left as written, with no read either.
TranslatedAddresses::forget();
LinkLocalizer::reset();
$store->touched = 0;
$counter->asked = 0;
$other          = '<a href="https://example.com/de/indirizzo-0/">x</a><a href="https://example.com/ru/p1/">x</a>';
assert_same( $other, PageLinks::localize( $other ), 'Links in another language are left alone' );
assert_same( [ 0, true ], [ $counter->asked, $store->touched <= 2 ], 'and cost no lookup' );

// A fallback address that is another page's translated address is never printed.
$store = seed();
TranslatedAddresses::set( 10, 'it', 'recapiti' );
TranslatedAddresses::set( 12, 'it', 'contacts' );
$counter = new class() extends ArrayObject {
	public int $asked = 0;

	public function offsetExists( mixed $key ): bool {
		++$this->asked;
		return parent::offsetExists( $key );
	}
};
foreach ( [ 'https://example.com/about/' => 10, 'https://example.com/contacts/' => 12 ] as $url => $id ) {
	$counter[ $url ] = $id;
}
$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][] = [ 'ID' => 20, 'post_type' => 'page', 'post_name' => 'recapiti' ];
$GLOBALS['wp_test_permalinks'][20]                          = 'https://example.com/recapiti/';
$counter['https://example.com/recapiti/']                   = 20;
$html                                                       = '';
foreach ( range( 0, 29 ) as $n ) {
	$id                                                          = 1000 + $n;
	$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][] = [ 'ID' => $id, 'post_type' => 'page', 'post_name' => "p$n" ];
	$GLOBALS['wp_test_permalinks'][ $id ]                        = "https://example.com/p$n/";
	$counter[ "https://example.com/p$n/" ]                       = $id;
	$html                                                       .= '<a href="https://example.com/p' . $n . '/">x</a>';
}
$html .= '<a href="https://example.com/recapiti/">New page</a><a href="https://example.com/contacts/">Contacts</a><a href="https://example.com/about/">About</a><a href="https://example.com/recapiti/page/2/">Page 2</a>';
$GLOBALS['wp_test_url_to_postid'] = $counter;
TranslatedAddresses::forget();
LinkLocalizer::reset();
LanguageUrl::set_requested_locale( 'it' );
$store->touched = 0;
$out            = PageLinks::localize( $html );
assert_same( true, $counter->asked <= 25, "The lookup bound holds with a collision, got $counter->asked" );
assert_same( true, false === strpos( $out, 'href="https://example.com/it/recapiti/">New page' ), 'A page whose source address is another page\'s translated address is not given that address' );
assert_same( true, false !== strpos( $out, 'href="https://example.com/recapiti/">New page' ), 'it keeps its own address' );
assert_same( true, false !== strpos( $out, 'href="https://example.com/recapiti/page/2/">Page 2' ), 'with its page number' );
assert_same( true, false !== strpos( $out, 'href="https://example.com/it/contacts/">Contacts' ), 'a page whose address is its own source path keeps the language' );
assert_same( true, false !== strpos( $out, 'href="https://example.com/it/about/">About' ), 'a page that is not in the way keeps folder plus source path' );
assert_same( true, $store->touched <= 8, "and the addresses are checked together, got $store->touched reads" );
assert_same( 10, LanguageUrl::locate( '/it/recapiti/' )['object_id'], 'The address that was refused still belongs to the page that has it' );
assert_same( 'https://example.com/it/recapiti-2/', LanguageUrl::localize( 'https://example.com/recapiti/', 'it', 20 ), 'Asked for with its page, the page is given an address of its own' );
LanguageUrl::set_requested_locale( '' );
$GLOBALS['wp_test_url_to_postid'] = [];

// A menu of custom links is checked together as well.
$store = seed();
TranslatedAddresses::set( 10, 'it', 'recapiti' );
$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][] = [ 'ID' => 20, 'post_type' => 'page', 'post_name' => 'recapiti' ];
$GLOBALS['wp_test_permalinks'][20]                          = 'https://example.com/recapiti/';
$GLOBALS['wp_test_url_to_postid']['https://example.com/recapiti/'] = 20;
$items                                                      = [];
foreach ( range( 0, 59 ) as $n ) {
	$items[] = (object) [ 'type' => 'custom', 'url' => "https://example.com/n$n/", 'object_id' => 0 ];
}
$items[] = (object) [ 'type' => 'custom', 'url' => 'https://example.com/recapiti/', 'object_id' => 0 ];
$_SERVER['REQUEST_METHOD'] = 'GET';
TranslatedAddresses::forget();
LinkLocalizer::reset();
LanguageUrl::set_requested_locale( 'it' );
$routing = new LanguageRouting( 'translatewp', '1.0.0' );
$store->touched = 0;
$routing->expect_menu_items( $items );
foreach ( $items as $item ) {
	$printed[ $item->url ] = LinkLocalizer::localize( $item->url );
}
assert_same( true, $store->touched <= 4, "61 custom menu links read the table in a few queries, got $store->touched" );
assert_same( 'https://example.com/recapiti/', $printed['https://example.com/recapiti/'], 'and the one that would be another page\'s address is not printed as it' );
assert_same( 'https://example.com/it/n7/', $printed['https://example.com/n7/'], 'while the others keep the language' );
LanguageUrl::set_requested_locale( '' );
$GLOBALS['wp_test_url_to_postid'] = [];

// --- A page left out of translation keeps its source address everywhere ---
$store = seed();
TranslatedAddresses::set( 10, 'it', 'chi-siamo' );
$GLOBALS['wp_test_is_singular']       = true;
$GLOBALS['wp_test_queried_object_id'] = 10;
update_post_meta( 10, '_translatewp_exclude', '1' );
TranslatedAddresses::forget();
assert_same( [ 'locale' => 'it', 'path' => '/chi-siamo/' ], LanguageUrl::split_path( '/it/chi-siamo/' ), 'An excluded page no longer answers at its translated address' );
assert_same( 'https://example.com/it/about/', LanguageUrl::localize( 'https://example.com/about/', 'it', 10 ), 'its address in a language is folder plus source path' );
assert_same( [], TranslatedAddresses::page_context(), 'its context names no translated address' );
$routing = routing( '/it/about/' );
$routing->route( true );
assert_same( '', $routing->address_redirect(), 'and the source path is not redirected to the address' );
assert_same( 'excluded', TranslatedAddresses::set( 10, 'it', 'chi-siamo-2' )['error'] ?? '', 'No new address is set for it' );
delete_post_meta( 10, '_translatewp_exclude' );
TranslatedAddresses::forget();
assert_same( [ 'locale' => 'it', 'path' => '/about/' ], LanguageUrl::split_path( '/it/chi-siamo/' ), 'Taking it out of the exclusion brings the address back' );
$GLOBALS['wp_test_is_singular'] = false;

// --- A parent whose source segment is percent-encoded, as WordPress stores a non-Latin slug ---
$store = seed();
$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][] = [ 'ID' => 15, 'post_type' => 'page', 'post_name' => '%d0%bf%d0%b0%d0%ba%d0%b0', 'post_parent' => 0 ];
$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][] = [ 'ID' => 16, 'post_type' => 'page', 'post_name' => 'sub', 'post_parent' => 15 ];
$GLOBALS['wp_test_permalinks'][16] = 'https://example.com/%d0%bf%d0%b0%d0%ba%d0%b0/sub/';
TranslatedAddresses::set( 16, 'it', 'figlio' );
assert_same( 'пака/figlio', $store->for_object( 16, 'it' )[0]['path'], 'A parent segment WordPress stores percent-encoded is kept as readable text' );
assert_same( 'https://example.com/it/%D0%BF%D0%B0%D0%BA%D0%B0/figlio/', LanguageUrl::localize( 'https://example.com/%d0%bf%d0%b0%d0%ba%d0%b0/sub/', 'it', 16 ), 'and printed encoded' );

// --- Scripts: native letters and encoding ---
$store = seed();
assert_same( 'привет-мир', TranslatedAddresses::slugify( 'Привет, Мир!' ), 'Other scripts keep their letters' );
assert_same( true, TranslatedAddresses::set( 12, 'ru', 'Привет Мир' )['ok'], 'A Cyrillic address is stored' );
$encoded = '%D0%BF%D1%80%D0%B8%D0%B2%D0%B5%D1%82-%D0%BC%D0%B8%D1%80';
assert_same( "https://example.com/ru/$encoded/", LanguageUrl::localize( 'https://example.com/contacts/', 'ru' ), 'It is printed percent-encoded' );
assert_same( [ 'locale' => 'ru', 'path' => '/contacts/' ], LanguageUrl::split_path( "/ru/$encoded/" ), 'and read back from the encoded request' );
assert_same( [ 'locale' => 'ru', 'path' => '/contacts/' ], LanguageUrl::split_path( '/ru/%D0%9F%D0%A0%D0%98%D0%92%D0%95%D0%A2-%D0%9C%D0%98%D0%A0/' ), 'in any letter case' );
$routing = routing( '/ru/' . strtolower( $encoded ) . '/' );
$routing->route( true );
assert_same( "https://example.com/ru/$encoded/", $routing->address_redirect(), 'Lower case hex redirects to the written form' );

// --- The links of a translated page follow the address ---
$store = seed();
TranslatedAddresses::set( 10, 'it', 'chi-siamo' );
$_SERVER['REQUEST_METHOD'] = 'GET';
LinkLocalizer::reset();
LanguageUrl::set_requested_locale( 'it' );
assert_same( 'https://example.com/it/chi-siamo/', LinkLocalizer::localize( 'https://example.com/about/', 10 ), 'A link to a page with an address leads to the address' );
assert_same( 'https://example.com/it/chi-siamo/', LinkLocalizer::localize( 'https://example.com/about/' ), 'also when only the address is known' );
assert_same( 'https://example.com/it/jobs/', LinkLocalizer::localize( 'https://example.com/jobs/', 13 ), 'A page without an address keeps folder plus source path' );
assert_same( 'https://example.com/it/about/', LinkLocalizer::localize( 'https://example.com/about/', 0, false ), 'An archive link is not looked up as a page' );
LanguageUrl::set_requested_locale( '' );

// --- Page caches are cleared when the switch moves ---
$store  = seed( false );
$purged = 0;
add_action( 'translatewp_page_cache_purged', static function () use ( &$purged ): void { ++$purged; } );
TranslatedAddresses::set_enabled( true );
assert_same( 1, $purged, 'Turning the switch on clears the page caches once' );
assert_same( true, TranslatedAddresses::enabled(), 'and turns it on' );

// --- Before the table exists nothing reads it ---
$store = seed();
delete_option( TranslatedAddresses::SCHEMA_OPTION );
assert_same( [], TranslatedAddresses::locales_with_addresses(), 'No language has addresses before the table is created' );
assert_same( 0, $store->touched, 'and the table is not read' );

// --- A better address is offered, never put in place by itself ---
$store = seed();
TranslatedAddresses::set( 10, 'it', 'chi-siamo', 'ai' );
assert_same( true, TranslatedAddresses::suggest( 10, 'it', 'Chi Siamo Noi' ), 'A better address is stored as a suggestion' );
assert_same( 'chi-siamo-noi', TranslatedAddresses::suggestion( 10, 'it' ), 'and can be read back' );
assert_same( [ 'locale' => 'it', 'path' => '/about/' ], LanguageUrl::split_path( '/it/chi-siamo/' ), 'while the current address keeps serving' );
assert_same( [ 'locale' => 'it', 'path' => '/chi-siamo-noi/' ], LanguageUrl::split_path( '/it/chi-siamo-noi/' ), 'and the suggestion serves nothing yet' );
assert_same( false, TranslatedAddresses::suggest( 10, 'it', 'chi-siamo-noi' ), 'The same suggestion is not stored twice' );
assert_same( false, TranslatedAddresses::suggest( 10, 'it', 'category' ), 'an address that could not be set is not offered' );
$accepted = TranslatedAddresses::accept_suggestion( 10, 'it' );
assert_same( 'chi-siamo-noi', $accepted['path'] ?? '', 'One click makes the suggestion the address' );
assert_same( [ 'locale' => 'it', 'path' => '/about/' ], LanguageUrl::split_path( '/it/chi-siamo-noi/' ), 'which serves the page' );
assert_same( [ 'locale' => 'it', 'path' => '/about/' ], LanguageUrl::split_path( '/it/chi-siamo/' ), 'and the old address still reaches it' );
$routing = routing( '/it/chi-siamo/' );
$routing->route( true );
assert_same( 'https://example.com/it/chi-siamo-noi/', $routing->address_redirect(), 'with a redirect to the new one' );
assert_same( '', TranslatedAddresses::suggestion( 10, 'it' ), 'and no suggestion left' );
TranslatedAddresses::suggest( 10, 'it', 'chi-siamo-noi-due' );
assert_same( true, TranslatedAddresses::dismiss_suggestion( 10, 'it' ), 'Keeping the current address dismisses the suggestion' );
assert_same( '', TranslatedAddresses::suggestion( 10, 'it' ), 'nothing is shown any more' );
assert_same( false, TranslatedAddresses::suggest( 10, 'it', 'chi-siamo-noi-due' ), 'and the same one is not offered again' );
assert_same( true, TranslatedAddresses::suggest( 10, 'it', 'altra-via' ), 'while a different one is' );
TranslatedAddresses::set( 12, 'it', 'contatti', 'manual' );
assert_same( false, TranslatedAddresses::suggest( 12, 'it', 'recapiti' ), 'An address written by hand is never judged' );
assert_same( 'no_suggestion', TranslatedAddresses::accept_suggestion( 12, 'it' )['error'] ?? '', 'and has nothing to accept' );
assert_same( 'altra-via', TranslatedAddresses::suggestion( 10, 'it' ), 'A suggestion is waiting' );
assert_same( false, TranslatedAddresses::suggest( 10, 'it', 'chi-siamo-noi' ), 'A candidate equal to the current address is no suggestion' );
assert_same( '', TranslatedAddresses::suggestion( 10, 'it' ), 'and takes back the one that was waiting, since the current address is the best again' );

// --- Only the suggestion the owner was shown is put in place ---
$store = seed();
TranslatedAddresses::set( 10, 'it', 'first-auto', 'ai' );
TranslatedAddresses::suggest( 10, 'it', 'candidate-a' );
$shown = TranslatedAddresses::overview( 10 )[0]['suggestion'];
TranslatedAddresses::suggest( 10, 'it', 'candidate-b' );
$refused = TranslatedAddresses::accept_suggestion( 10, 'it', $shown );
assert_same( [ false, 'suggestion_changed' ], [ $refused['ok'], $refused['error'] ?? '' ], 'A suggestion that changed since it was shown is not taken' );
assert_same( [ 'first-auto', 'candidate-b' ], [ TranslatedAddresses::path_of( 10, 'it' ), TranslatedAddresses::suggestion( 10, 'it' ) ], 'the address stays and the new suggestion waits to be shown' );
assert_same( false, TranslatedAddresses::dismiss_suggestion( 10, 'it', $shown ), 'and keeping the current address for what was shown does not dismiss the new one either' );
assert_same( 'candidate-b', TranslatedAddresses::suggestion( 10, 'it' ), 'which is still offered' );
$taken = TranslatedAddresses::accept_suggestion( 10, 'it', 'candidate-b' );
assert_same( [ true, 'candidate-b', '' ], [ $taken['ok'], TranslatedAddresses::path_of( 10, 'it' ), TranslatedAddresses::suggestion( 10, 'it' ) ], 'The suggestion that is shown is taken' );
assert_same( 'suggestion_changed', TranslatedAddresses::accept_suggestion( 10, 'it', 'candidate-b' )['error'] ?? '', 'and a second click on the same screen applies nothing' );
TranslatedAddresses::suggest( 10, 'it', 'candidate-c' );
assert_same( true, TranslatedAddresses::dismiss_suggestion( 10, 'it', 'candidate-c' ), 'The suggestion that is shown can be kept off' );
assert_same( false, TranslatedAddresses::suggest( 10, 'it', 'candidate-c' ), 'and is not offered again' );
// Two clicks that both read the suggestion before either writes: only one applies it.
TranslatedAddresses::suggest( 10, 'it', 'candidate-d' );
$store->rows[ array_key_first( array_filter( $store->rows, static fn ( $row ) => 'active' === $row['status'] && 10 === $row['object_id'] ) ) ]['suggestion'] = 'candidate-d';
$rival = null;
$store->before_swap = static function () use ( &$rival ): void {
	$rival = TranslatedAddresses::accept_suggestion( 10, 'it', 'candidate-d' );
};
$mine = TranslatedAddresses::accept_suggestion( 10, 'it', 'candidate-d' );
assert_same( [ true, false ], [ $rival['ok'] ?? null, $mine['ok'] ], 'when two clicks race for the same suggestion exactly one applies it' );
assert_same( 'candidate-d', TranslatedAddresses::path_of( 10, 'it' ), 'and the address is the one that was shown' );

// --- A first address is written only while the page has none ---
$store  = seed();
$filled = TranslatedAddresses::fill( 10, 'it', 'Chi Siamo' );
assert_same( [ true, 'chi-siamo' ], [ $filled['ok'], TranslatedAddresses::path_of( 10, 'it' ) ], 'A page with no address gets its first one' );
$again = TranslatedAddresses::fill( 10, 'it', 'altro' );
assert_same( [ false, 'exists', 'chi-siamo' ], [ $again['ok'], $again['error'] ?? '', TranslatedAddresses::path_of( 10, 'it' ) ], 'and a page that has one keeps it' );
assert_same( 0, count( array_filter( $store->rows, static fn ( $row ) => 10 === $row['object_id'] && 'redirect' === $row['status'] ) ), 'nothing was turned into a redirect' );
$store = seed();
$rival = null;
$store->before_activate = static function () use ( &$rival ): void {
	$rival = TranslatedAddresses::set( 10, 'it', 'first-auto', 'ai' );
};
$mine = TranslatedAddresses::fill( 10, 'it', 'second-auto' );
assert_same( [ true, false, 'exists' ], [ $rival['ok'] ?? null, $mine['ok'], $mine['error'] ?? '' ], 'When another writer installs an address between the check and the write, the first fill gives way' );
assert_same( [ 'first-auto', 0 ], [ TranslatedAddresses::path_of( 10, 'it' ), count( array_filter( $store->rows, static fn ( $row ) => 'redirect' === $row['status'] ) ) ], 'its address stays and nothing was replaced or redirected' );
$store->rows = [];
TranslatedAddresses::set( 12, 'it', 'contatti', 'ai' );
TranslatedAddresses::set( 12, 'it', 'recapiti', 'ai' );
$store->rows[ array_key_first( array_filter( $store->rows, static fn ( $row ) => 'recapiti' === $row['slug'] ) ) ]['status'] = 'redirect';
$store->rows[ array_key_first( array_filter( $store->rows, static fn ( $row ) => 'contatti' === $row['slug'] ) ) ]['status'] = 'redirect';
$back = TranslatedAddresses::fill( 12, 'it', 'contatti' );
assert_same( [ true, 'contatti' ], [ $back['ok'], TranslatedAddresses::path_of( 12, 'it' ) ], 'A page whose old address is the one asked for gets it back as its first' );

// --- An edit screen can read every language of a page ---
$store = seed();
TranslatedAddresses::set( 10, 'it', 'chi-siamo', 'ai' );
TranslatedAddresses::suggest( 10, 'it', 'noi' );
$overview = TranslatedAddresses::overview( 10 );
assert_same( [ 'it', 'de', 'ru' ], array_column( $overview, 'locale' ), 'Every translation language is listed, not the default' );
assert_same( [ 'chi-siamo', 'ai', 'noi', 'https://example.com/it/chi-siamo/' ], [ $overview[0]['slug'], $overview[0]['origin'], $overview[0]['suggestion'], $overview[0]['url'] ], 'with its address, who made it, the suggestion and where it lives' );
assert_same( [ '', '', 'https://example.com/de/about/' ], [ $overview[1]['slug'], $overview[1]['suggestion'], $overview[1]['url'] ], 'a language without an address shows the folder and source path' );

// --- Pages created after the feature was switched on are told apart ---
$store = seed( false );
$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][] = [ 'ID' => 40, 'post_type' => 'page', 'post_name' => 'old', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 86400 ) ];
$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][] = [ 'ID' => 41, 'post_type' => 'page', 'post_name' => 'new', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + 60 ) ];
assert_same( false, TranslatedAddresses::is_new( 41 ), 'Nothing is new before the switch has been turned on' );
TranslatedAddresses::set_enabled( true );
assert_same( [ false, true ], [ TranslatedAddresses::is_new( 40 ), TranslatedAddresses::is_new( 41 ) ], 'A page older than the switch is not new, a later one is' );
$since = TranslatedAddresses::since();
TranslatedAddresses::set_enabled( false );
TranslatedAddresses::set_enabled( true );
assert_same( $since, TranslatedAddresses::since(), 'and turning it off and on again keeps the first date' );

// --- A table made by the earlier version is upgraded ---
$store = seed();
update_option( TranslatedAddresses::SCHEMA_OPTION, '1' );
assert_same( true, TranslatedAddresses::installed(), 'A table of the earlier schema counts as there' );
assert_same( true, TranslatedAddresses::install() && $store->created, 'and is brought up to date' );
assert_same( '2', (string) get_option( TranslatedAddresses::SCHEMA_OPTION ), 'once' );

// --- A table that was not created is not marked as created ---
$store           = seed();
$store->table_ok = false;
delete_option( TranslatedAddresses::SCHEMA_OPTION );
assert_same( false, TranslatedAddresses::install(), 'A failed creation is reported' );
assert_same( false, TranslatedAddresses::installed(), 'and the table is not marked as created' );

// --- The table is created once and dropped on uninstall ---
$store = seed();
delete_option( TranslatedAddresses::SCHEMA_OPTION );
TranslatedAddresses::install();
assert_same( true, $store->created, 'The table is created' );
$store->created = false;
TranslatedAddresses::install();
assert_same( false, $store->created, 'and only once' );
TranslatedAddresses::set( 12, 'it', 'contatti' );
TranslatedAddresses::forget_object( 12 );
assert_same( [], $store->rows, 'The addresses of a deleted page go with it' );
TranslatedAddresses::uninstall();
assert_same( true, $store->dropped, 'The table is dropped on uninstall' );

// --- Returning to the original addresses ---
$store = seed();
TranslatedAddresses::set( 10, 'it', 'chi-siamo' );
TranslatedAddresses::set( 10, 'it', 'chi-siamo-nuovo' );
TranslatedAddresses::set( 12, 'it', 'contacts' );
for ( $n = 1; $n <= 6; $n++ ) {
	TranslatedAddresses::set( 13, 'it', "lavora-$n" );
}
TranslatedAddresses::set( 10, 'de', 'ueber-uns' );
assert_same( 5, count( array_filter( $store->rows, static fn ( $row ) => 13 === $row['object_id'] && 'redirect' === $row['status'] ) ), 'A page keeps five old addresses and one in use' );
$result = TranslatedAddresses::return_to_source();
assert_same( [ true, 4 ], [ $result['ok'], $result['redirected'] ], 'Returning to the originals says how many addresses now redirect' );
assert_same( [ false, true ], [ TranslatedAddresses::enabled(), TranslatedAddresses::returned() ], 'The switch is off and the return is remembered' );
assert_same( 0, count( array_filter( $store->rows, static fn ( $row ) => 'active' === $row['status'] ) ), 'no address is in use any more' );
assert_same( [ 'redirect', '/about/', '/about/' ], [ LanguageUrl::locate( '/it/chi-siamo/' )['address'], LanguageUrl::locate( '/it/chi-siamo/' )['canonical'], LanguageUrl::locate( '/it/chi-siamo/' )['path'] ], 'An address known before leads to the page at its folder and source address' );
$routing = routing( '/it/chi-siamo-nuovo/page/2/?x=1' );
$routing->route( true );
assert_same( 'https://example.com/it/about/page/2/?x=1', $routing->address_redirect(), 'and answers 301 to it, with the page number and the query' );
$routing = routing( '/de/ueber-uns/' );
$routing->route( true );
assert_same( 'https://example.com/de/about/', $routing->address_redirect(), 'in every language' );
$routing = routing( '/it/about/' );
$routing->route( true );
assert_same( '', $routing->address_redirect(), 'while the folder and source address itself answers as it is' );
$routing = routing( '/it/lavora-6/' );
$routing->route( true );
assert_same( 'https://example.com/it/jobs/', $routing->address_redirect(), 'The last five addresses of a page redirect' );
assert_same( [ 'source', '/lavora-1/' ], [ LanguageUrl::locate( '/it/lavora-1/' )['address'], LanguageUrl::locate( '/it/lavora-1/' )['path'] ], 'and the one retired longest ago is gone' );
$routing = routing( '/it/contacts/' );
$routing->route( true );
assert_same( [ '', '/contacts/' ], [ $routing->address_redirect(), LanguageUrl::locate( '/it/contacts/' )['path'] ], 'An address that is the folder and source address already does not redirect to itself' );
assert_same( [ false, 'https://example.com/it/about/', [] ], [ TranslatedAddresses::has_any( 'it' ), LanguageUrl::localize( 'https://example.com/about/', 'it', 10 ), TranslatedAddresses::page_context() ], 'Links, hreflang and the browser go back to folder plus source address' );
TranslatedAddresses::set( 13, 'it', 'nuovo' );
assert_same( 'source', LanguageUrl::locate( '/it/nuovo/' )['address'], 'An address set after the return is not served while the switch is off' );
TranslatedAddresses::set_enabled( true );
assert_same( [ true, false ], [ TranslatedAddresses::enabled(), TranslatedAddresses::returned() ], 'Turning the switch on again ends the return' );
assert_same( [ 'redirect', '/about/' ], [ LanguageUrl::locate( '/it/chi-siamo/' )['address'], LanguageUrl::locate( '/it/chi-siamo/' )['canonical'] ], 'and the old addresses keep leading to their page until it is given a new one' );
TranslatedAddresses::set( 10, 'it', 'chi-siamo-bis' );
assert_same( '/chi-siamo-bis/', LanguageUrl::locate( '/it/chi-siamo/' )['canonical'], 'once it has one, they lead to it' );

// A site that never had the table, and a write that fails, leave nothing half done.
$store = seed();
delete_option( TranslatedAddresses::SCHEMA_OPTION );
$store->touched = 0;
assert_same( [ true, 0, false, 0 ], [ TranslatedAddresses::return_to_source()['ok'], TranslatedAddresses::return_to_source()['redirected'], TranslatedAddresses::returned(), $store->touched ], 'Without the table the switch goes off and nothing is read or marked' );
$store = seed();
TranslatedAddresses::set( 10, 'it', 'chi-siamo' );
$store->fail_retire = true;
$failed             = TranslatedAddresses::return_to_source();
assert_same( [ false, 'write_failed', true, false ], [ $failed['ok'], $failed['error'] ?? '', TranslatedAddresses::enabled(), TranslatedAddresses::returned() ], 'A failed write changes nothing: the switch stays on, no return is recorded' );

if ( $failures > 0 ) {
	fwrite( STDERR, "TranslatedAddressesTest failed with $failures assertion(s)\n" );
	exit( 1 );
}

echo "TranslatedAddressesTest passed\n";
