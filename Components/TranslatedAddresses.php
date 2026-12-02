<?php

namespace TranslateWP\Components;

/**
 * Translated page addresses: /it/chi-siamo/ for the page at /about/. A
 * translated address is a language folder followed by the translated path of
 * one post or page, kept in its own table. The master switch is off until a
 * site turns it on; while it is off nothing here changes an address or reads
 * the table.
 */
class TranslatedAddresses {

	public const OPTION        = 'translatewp_translated_addresses';
	public const SCHEMA_OPTION = 'translatewp_addresses_db';
	public const LOCALES_OPTION = 'translatewp_address_locales';
	public const RETURNED_OPTION = 'translatewp_addresses_returned';
	public const SINCE_OPTION   = 'translatewp_addresses_since';

	private const SCHEMA        = '2';
	private const MAX_REDIRECTS = 5;
	private const MAX_SEGMENT   = 190;
	private const MAX_PATH      = 400;
	private const PRIME_CHUNK   = 500;
	private const MAX_RESOLVED  = 25;
	private const ORIGINS       = [ 'ai', 'manual', 'lexicon' ];
	private const RESERVED      = [ 'wp-admin', 'wp-json', 'wp-content', 'wp-includes', 'wp-login.php', 'wp-sitemap', 'sitemap.xml', 'robots.txt', 'feed', 'page', 'embed', 'attachment', 'comments', 'comment-page' ];

	private static ?AddressStore $store = null;
	private static array $matched       = [];
	private static array $occupied      = [];
	private static array $pending       = [];
	private static int $resolved        = 0;
	private static array $by_object     = [];
	private static array $objects       = [];
	private static ?array $locales      = null;

	public static function use_store( ?AddressStore $store ): void {
		self::$store = $store;
		self::forget();
	}

	public static function forget(): void {
		self::$pending   = [];
		self::$resolved  = 0;
		self::$occupied  = [];
		self::$matched   = [];
		self::$by_object = [];
		self::$objects   = [];
		self::$locales   = null;
	}

	private static function store(): AddressStore {
		return self::$store ?? new AddressTable();
	}

	public static function enabled(): bool {
		return '1' === (string) get_option( self::OPTION, '' );
	}

	/** Whether addresses were returned to the originals: the switch is off and the stored addresses redirect. */
	public static function returned(): bool {
		return ! self::enabled() && '1' === (string) get_option( self::RETURNED_OPTION, '' );
	}

	/**
	 * Turns translated addresses off for good: every translated address
	 * becomes a permanent redirect to the page's folder and source address,
	 * the most recent five kept per page and language. Pages are read at their
	 * original addresses from then on; the redirects keep the links already
	 * known working.
	 *
	 * @return array{ok: bool, redirected?: int, error?: string}
	 */
	public static function return_to_source(): array {
		$redirected = 0;
		if ( self::installed() ) {
			$retired = self::store()->retire_active();
			if ( null === $retired ) {
				return self::error( 'write_failed' );
			}

			$redirected = $retired;
			foreach ( self::store()->crowded( self::MAX_REDIRECTS ) as [ $object_id, $locale ] ) {
				self::trim_redirects( (int) $object_id, (string) $locale );
			}
			update_option( self::RETURNED_OPTION, '1', true );
			delete_option( self::LOCALES_OPTION );
		}

		self::set_enabled( false );

		return [
			'ok'         => true,
			'redirected' => $redirected,
		];
	}

	public static function set_enabled( bool $on ): void {
		update_option( self::OPTION, $on ? '1' : '', true );
		if ( $on ) {
			delete_option( self::RETURNED_OPTION );
			self::install();
			if ( 0 === (int) get_option( self::SINCE_OPTION, 0 ) ) {
				update_option( self::SINCE_OPTION, time(), true );
			}
		}
		self::forget();
		PageCachePurge::purge_all( 'translated addresses ' . ( $on ? 'on' : 'off' ) );
	}

	/** Creates the table once; runs again only when the schema changes. The marker is kept only when the table exists. */
	public static function install(): bool {
		if ( self::SCHEMA === (string) get_option( self::SCHEMA_OPTION, '' ) ) {
			return true;
		}
		if ( ! self::store()->create() ) {
			return false;
		}

		update_option( self::SCHEMA_OPTION, self::SCHEMA, true );

		return true;
	}

	/** Whether the table has been created for this site. */
	public static function installed(): bool {
		return '' !== (string) get_option( self::SCHEMA_OPTION, '' );
	}

	public static function uninstall(): void {
		if ( '' === (string) get_option( self::SCHEMA_OPTION, '' ) ) {
			return;
		}

		self::store()->drop();
		delete_option( self::SCHEMA_OPTION );
		self::forget();
	}

	public static function forget_object( $post_id ): void {
		self::store()->delete_object( (int) $post_id );
		self::forget();
	}

	/** The post types whose addresses can be translated. */
	public static function post_types(): array {
		return array_values( array_filter( (array) apply_filters( 'translatewp_address_post_types', [ 'post', 'page' ] ), 'is_string' ) );
	}

	/** Lower case, decoded, one slash between segments, none at the ends. */
	public static function normalise( string $path ): string {
		$path = rawurldecode( $path );
		if ( class_exists( 'Normalizer' ) ) {
			$composed = \Normalizer::normalize( $path, \Normalizer::FORM_C );
			$path     = is_string( $composed ) ? $composed : $path;
		}

		return trim( (string) preg_replace( '~/+~', '/', mb_strtolower( $path, 'UTF-8' ) ), '/' );
	}

	/** One address segment from free text: lower case words joined by hyphens, accents folded in Latin script only. */
	public static function slugify( string $text ): string {
		$text = mb_strtolower( trim( wp_strip_all_tags( $text ) ), 'UTF-8' );
		if ( 1 === preg_match( '/^[\p{Latin}\p{N}\p{P}\p{Zs}\p{S}\p{M}]*$/u', $text ) && function_exists( 'remove_accents' ) ) {
			$text = remove_accents( $text );
		}

		return trim( (string) preg_replace( '/[^\p{L}\p{N}\p{M}]+/u', '-', $text ), '-' );
	}

	/** Letters folded for comparing texts: composed form and lower case. */
	public static function fold( string $text ): string {
		if ( class_exists( 'Normalizer' ) ) {
			$composed = \Normalizer::normalize( $text, \Normalizer::FORM_C );
			$text     = is_string( $composed ) ? $composed : $text;
		}

		return mb_strtolower( trim( $text ), 'UTF-8' );
	}

	public static function encode( string $path ): string {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}

	/** When the feature was first switched on: pages created after it get their addresses made for them. */
	public static function since(): int {
		return (int) get_option( self::SINCE_OPTION, 0 );
	}

	/** Whether the page was created after the feature was switched on. */
	public static function is_new( int $object_id ): bool {
		$post  = get_post( $object_id );
		$since = self::since();
		$date  = is_object( $post ) ? (string) ( $post->post_date_gmt ?? '' ) : '';

		return $since > 0 && '' !== $date && '0000-00-00 00:00:00' !== $date && strtotime( $date . ' UTC' ) >= $since;
	}

	/** The better address offered for a page in a language, '' when none or when the owner kept the current one. */
	public static function suggestion( int $object_id, string $locale ): string {
		$row  = self::active_row( $object_id, $locale );
		$text = null === $row ? '' : (string) ( $row['suggestion'] ?? '' );

		return '!' === substr( $text, 0, 1 ) ? '' : $text;
	}

	/**
	 * Offers a better address: stored beside the current one, which keeps
	 * serving. An address written by hand is never judged, a candidate the
	 * owner kept the current address against is not offered again, and one
	 * that could not be set (taken, reserved, too long) is not offered.
	 */
	public static function suggest( int $object_id, string $locale, string $slug ): bool {
		$row  = self::active_row( $object_id, $locale );
		$slug = self::slugify( $slug );
		if ( null === $row || 'manual' === $row['origin'] || '' === $slug ) {
			return false;
		}

		$stored = (string) ( $row['suggestion'] ?? '' );
		if ( $slug === (string) $row['slug'] ) {
			if ( '' !== $stored ) {
				self::store()->save( [ 'suggestion' => '' ] + $row );
				self::forget();
			}

			return false;
		}
		if ( $stored === $slug || '!' . $slug === $stored || empty( self::check( $object_id, $locale, $slug, 'ai' )['ok'] ) ) {
			return false;
		}

		$saved = self::store()->save( [ 'suggestion' => $slug ] + $row );
		self::forget();

		return 0 !== $saved;
	}

	/**
	 * One click: the suggestion the owner was shown becomes the address and the
	 * old one a permanent redirect. With the shown value given, a suggestion
	 * that is no longer that one is refused (`suggestion_changed`), and the
	 * suggestion is taken out of the row in one conditional write, so two
	 * clicks can never both apply it or apply a different one.
	 */
	public static function accept_suggestion( int $object_id, string $locale, ?string $shown = null ): array {
		$row  = self::active_row( $object_id, $locale );
		$text = self::suggestion( $object_id, $locale );
		if ( null === $row || '' === $text ) {
			return self::error( null !== $shown && '' !== $shown ? 'suggestion_changed' : 'no_suggestion' );
		}
		if ( null !== $shown && $shown !== $text ) {
			return self::error( 'suggestion_changed' );
		}
		if ( 'manual' === $row['origin'] ) {
			return self::error( 'manual_kept' );
		}
		if ( null !== $shown && ! self::store()->swap_suggestion( (int) $row['id'], (string) $row['suggestion'], '' ) ) {
			self::forget();

			return self::error( 'suggestion_changed' );
		}

		$result = self::set( $object_id, $locale, $text, (string) $row['origin'] );
		if ( empty( $result['ok'] ) && null !== $shown ) {
			self::store()->swap_suggestion( (int) $row['id'], '', $text );
			self::forget();
		}

		return $result;
	}

	/** Keeps the current address; the same suggestion is not offered again. Only the suggestion that was shown, when it is given. */
	public static function dismiss_suggestion( int $object_id, string $locale, ?string $shown = null ): bool {
		$row  = self::active_row( $object_id, $locale );
		$text = self::suggestion( $object_id, $locale );
		if ( null === $row || '' === $text || ( null !== $shown && $shown !== $text ) ) {
			return false;
		}

		$saved = null === $shown
			? 0 !== self::store()->save( [ 'suggestion' => '!' . $text ] + $row )
			: self::store()->swap_suggestion( (int) $row['id'], (string) $row['suggestion'], '!' . $text );
		self::forget();

		return $saved;
	}

	/**
	 * The addresses of a page in every translation language, for an edit screen.
	 *
	 * @return array<int, array{locale: string, folder: string, slug: string, path: string, origin: string, suggestion: string, url: string}>
	 */
	public static function overview( int $object_id ): array {
		$source = self::raw_permalink( $object_id );
		$rows   = [];
		foreach ( LanguageUrl::locales() as $locale ) {
			$folder = LanguageUrl::slug_of( $locale );
			if ( '' === $folder ) {
				continue;
			}

			$row    = self::active_row( $object_id, $locale );
			$rows[] = [
				'locale'     => $locale,
				'folder'     => $folder,
				'slug'       => null === $row ? '' : (string) $row['slug'],
				'path'       => null === $row ? '' : (string) $row['path'],
				'origin'     => null === $row ? '' : (string) $row['origin'],
				'suggestion' => self::suggestion( $object_id, $locale ),
				'url'        => LanguageUrl::localize( $source, $locale, $object_id ),
			];
		}

		return $rows;
	}

	/** The post an address can be set for, or the error that says why not. */
	private static function eligible( int $object_id, string $locale, string $origin ) {
		$post = get_post( $object_id );
		if ( ! is_object( $post ) || ! in_array( (string) ( $post->post_type ?? '' ), self::post_types(), true ) ) {
			return self::error( 'unsupported_object' );
		}
		if ( (int) get_option( 'page_on_front' ) === $object_id ) {
			return self::error( 'front_page' );
		}
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return self::error( 'plain_permalinks' );
		}
		if ( ! in_array( $origin, self::ORIGINS, true ) ) {
			return self::error( 'invalid_origin' );
		}
		if ( '' === LanguageUrl::slug_of( $locale ) ) {
			return self::error( 'unknown_language' );
		}
		if ( PageExclusion::is_excluded( $object_id ) ) {
			return self::error( 'excluded' );
		}

		return $post;
	}

	/** Sets the translated address of a post or page in a language; the old one becomes a permanent redirect. */
	public static function set( int $object_id, string $locale, string $slug, string $origin = 'manual' ): array {
		$post = self::eligible( $object_id, $locale, $origin );
		if ( is_array( $post ) ) {
			return $post;
		}

		$result = self::write( $post, $locale, $slug, $origin );
		if ( ! empty( $result['ok'] ) ) {
			self::remember_locale( $locale );
			self::refresh_descendants( $post, $locale );
			self::forget();
		}

		return $result;
	}

	/**
	 * Gives a page its first address in a language: written only while the page
	 * has none, and the check is part of the write. When another writer got
	 * there first, nothing is replaced and the answer is `exists`, so the caller
	 * can offer its candidate as a suggestion instead.
	 */
	public static function fill( int $object_id, string $locale, string $slug, string $origin = 'ai' ): array {
		$post = self::eligible( $object_id, $locale, $origin );
		if ( is_array( $post ) ) {
			return $post;
		}

		$result = self::write( $post, $locale, $slug, $origin, false, true );
		if ( ! empty( $result['ok'] ) ) {
			self::remember_locale( $locale );
			self::refresh_descendants( $post, $locale );
		}
		self::forget();

		return $result;
	}

	/** What set() would answer for the address, with nothing written: the path it would take or the reason it would be refused. */
	public static function check( int $object_id, string $locale, string $slug, string $origin = 'manual' ): array {
		$post = self::eligible( $object_id, $locale, $origin );

		return is_array( $post ) ? $post : self::write( $post, $locale, $slug, $origin, true );
	}

	private static function write( object $post, string $locale, string $slug, string $origin, bool $dry = false, bool $fill_only = false ): array {
		$slug = self::slugify( $slug );
		if ( '' === $slug ) {
			return self::error( 'empty_slug' );
		}

		$path = self::normalise( self::path_with_ancestors( $post, $locale, $slug ) );
		if ( strlen( rawurlencode( $slug ) ) > self::MAX_SEGMENT || strlen( self::encode( $path ) ) > self::MAX_PATH ) {
			return self::error( 'too_long' );
		}
		if ( self::is_reserved( $post, $path, $slug ) ) {
			return self::error( 'reserved' );
		}

		$store    = self::store();
		$id       = (int) $post->ID;
		$hash     = md5( $locale . '|' . $path );
		$existing = $store->find( $locale, $hash );
		if ( null !== $existing && (int) $existing['object_id'] !== $id ) {
			return self::error( 'taken' );
		}

		$rows   = $store->for_object( $id, $locale );
		$active = null;
		foreach ( $rows as $row ) {
			if ( 'active' === $row['status'] ) {
				$active = $row;
			}
		}
		if ( $fill_only && null !== $active ) {
			return self::error( 'exists' );
		}
		if ( null !== $active && 'manual' === $active['origin'] && 'manual' !== $origin ) {
			return self::error( 'manual_kept' );
		}
		if ( null === $existing && self::source_address_exists( $path, $id ) ) {
			return self::error( 'source_address' );
		}
		if ( null !== $existing && 'active' === $existing['status'] ) {
			return [
				'ok'      => true,
				'path'    => $path,
				'changed' => false,
			];
		}

		if ( $dry ) {
			return [
				'ok'      => true,
				'path'    => $path,
				'changed' => true,
			];
		}

		$row   = [
			'slug'       => $slug,
			'path'       => $path,
			'status'     => 'active',
			'origin'     => $origin,
			'suggestion' => '',
		] + ( $existing ?? [] ) + [
			'locale'    => $locale,
			'object_id' => $id,
			'path_hash' => $hash,
		];
		$saved = $fill_only ? $store->activate_if_absent( $row ) : $store->save( $row );
		if ( null === $saved ) {
			return self::error( 'exists' );
		}
		if ( 0 === $saved ) {
			// A competing writer that got in first can make this write fail; what it wrote stays.
			return self::error( $fill_only && null !== self::active_row( $id, $locale ) ? 'exists' : 'write_failed' );
		}

		if ( null !== $active ) {
			$active['status']     = 'redirect';
			$active['suggestion'] = '';
			if ( 0 === $store->save( $active ) ) {
				null === $existing ? $store->delete( $saved ) : $store->save( $existing );

				return self::error( 'write_failed' );
			}
		}

		self::trim_redirects( $id, $locale );

		return [
			'ok'      => true,
			'path'    => $path,
			'changed' => true,
		];
	}

	private static function error( string $code ): array {
		return [
			'ok'    => false,
			'error' => $code,
		];
	}

	/**
	 * The path of a page: the translated segments of its ancestors (the source
	 * segment where an ancestor has none), then this one. Any other post keeps
	 * the part of its source permalink in front of the last segment.
	 */
	private static function path_with_ancestors( object $post, string $locale, string $slug ): string {
		if ( ! function_exists( 'is_post_type_hierarchical' ) || ! is_post_type_hierarchical( (string) $post->post_type ) ) {
			$source   = explode( '/', trim( self::source_rest( (int) $post->ID ), '/' ) );
			$segments = array_slice( $source, 0, -1 );
		} else {
			$segments = [];
			foreach ( array_reverse( function_exists( 'get_post_ancestors' ) ? (array) get_post_ancestors( $post ) : [] ) as $ancestor_id ) {
				$row        = self::active_row( (int) $ancestor_id, $locale );
				$ancestor   = get_post( (int) $ancestor_id );
				$segments[] = null !== $row ? (string) $row['slug'] : (string) ( is_object( $ancestor ) ? $ancestor->post_name : '' );
			}
		}
		$segments[] = $slug;

		return implode( '/', array_filter( $segments, 'strlen' ) );
	}

	/** The source permalink path of a post below the home address. */
	private static function source_rest( int $object_id ): string {
		$home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$path      = self::source_path( $object_id );

		return '' !== $home_path && 0 === strpos( $path, $home_path . '/' ) ? (string) substr( $path, strlen( $home_path ) ) : $path;
	}

	private static function refresh_descendants( object $post, string $locale ): void {
		if ( ! function_exists( 'get_pages' ) || ! function_exists( 'is_post_type_hierarchical' ) || ! is_post_type_hierarchical( (string) $post->post_type ) ) {
			return;
		}

		$children = get_pages(
			[
				'child_of'    => (int) $post->ID,
				'post_type'   => (string) $post->post_type,
				'post_status' => [ 'publish', 'private', 'draft', 'pending', 'future' ],
			]
		);
		if ( ! is_array( $children ) ) {
			return;
		}
		usort(
			$children,
			static fn ( $a, $b ): int => count( get_post_ancestors( $a ) ) <=> count( get_post_ancestors( $b ) )
		);
		foreach ( $children as $child ) {
			$row = self::active_row( (int) $child->ID, $locale );
			if ( null !== $row ) {
				self::write( $child, $locale, (string) $row['slug'], (string) $row['origin'] );
			}
		}
	}

	/** Keeps the most recently retired old addresses; the one retired longest ago goes first. */
	private static function trim_redirects( int $object_id, string $locale ): void {
		$redirects = array_values(
			array_filter(
				self::store()->for_object( $object_id, $locale ),
				static fn ( array $row ): bool => 'redirect' === $row['status']
			)
		);
		usort(
			$redirects,
			static fn ( array $a, array $b ): int => [ (string) ( $a['updated'] ?? '' ), (int) $a['id'] ] <=> [ (string) ( $b['updated'] ?? '' ), (int) $b['id'] ]
		);
		foreach ( array_slice( $redirects, 0, max( 0, count( $redirects ) - self::MAX_REDIRECTS ) ) as $row ) {
			self::store()->delete( (int) $row['id'] );
		}
	}

	private static function active_row( int $object_id, string $locale ): ?array {
		foreach ( self::store()->for_object( $object_id, $locale ) as $row ) {
			if ( 'active' === $row['status'] ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Whether the address is a word or route WordPress keeps for itself: the
	 * fixed reserved words, a language folder, a number alone (it would read
	 * as a page number or a year), the first word of an archive, feed or
	 * search route, or a path a route other than a page or post would answer.
	 */
	private static function is_reserved( object $post, string $path, string $slug ): bool {
		$segments = explode( '/', $path );
		if ( in_array( $segments[0], array_merge( self::RESERVED, LanguageUrl::folders() ), true ) || ctype_digit( $slug ) ) {
			return true;
		}

		$top_level_page = 1 === count( $segments ) && function_exists( 'is_post_type_hierarchical' ) && is_post_type_hierarchical( (string) $post->post_type );

		return ( $top_level_page && in_array( $segments[0], self::route_words(), true ) ) || self::routed_elsewhere( $path );
	}

	/** The rewrite rules WordPress holds, as pattern => query. */
	private static function rewrite_rules(): array {
		global $wp_rewrite;
		$rules = is_object( $wp_rewrite ) && method_exists( $wp_rewrite, 'wp_rewrite_rules' ) ? $wp_rewrite->wp_rewrite_rules() : [];

		return is_array( $rules ) ? $rules : [];
	}

	private static function answers_with_a_post( string $query ): bool {
		return 1 === preg_match( '/[?&](pagename|name|p|page_id|attachment|attachment_id)=/', $query );
	}

	/**
	 * The first words WordPress and plugins keep for archives, feeds and
	 * search: those of the rules that answer with something other than a page
	 * or post, the core ones (category, tag, author, search, post formats),
	 * the bases the site set for them, and the slugs of public post types and
	 * taxonomies.
	 */
	private static function route_words(): array {
		global $wp_rewrite;
		$words = [ 'category', 'tag', 'author', 'search', 'type' ];
		foreach ( self::rewrite_rules() as $pattern => $query ) {
			if ( ! self::answers_with_a_post( (string) $query ) && 1 === preg_match( '~^([A-Za-z0-9_-]+)(?:/|\$|\(|\?)~', (string) $pattern, $first ) ) {
				$words[] = $first[1];
			}
		}
		foreach ( [ 'category_base', 'tag_base', 'author_base', 'search_base', 'comments_base', 'pagination_base', 'feed_base' ] as $base ) {
			if ( is_object( $wp_rewrite ) && is_string( $wp_rewrite->$base ?? null ) && '' !== trim( $wp_rewrite->$base, '/' ) ) {
				$words[] = strtolower( explode( '/', trim( $wp_rewrite->$base, '/' ) )[0] );
			}
		}
		foreach ( [ 'get_post_types', 'get_taxonomies' ] as $registry ) {
			foreach ( function_exists( $registry ) ? (array) $registry( [ 'public' => true ], 'objects' ) : [] as $type ) {
				if ( is_object( $type ) ) {
					$slug    = is_array( $type->rewrite ?? null ) ? (string) ( $type->rewrite['slug'] ?? '' ) : '';
					$archive = is_string( $type->has_archive ?? null ) ? $type->has_archive : '';
					foreach ( [ $slug, $archive ] as $word ) {
						if ( '' !== trim( $word, '/' ) ) {
							$words[] = strtolower( explode( '/', trim( $word, '/' ) )[0] );
						}
					}
				}
			}
		}

		return array_values( array_unique( $words ) );
	}

	/** Whether the first rule that matches the path answers with something other than a page or post. */
	private static function routed_elsewhere( string $path ): bool {
		foreach ( self::rewrite_rules() as $pattern => $query ) {
			if ( 1 === @preg_match( '#^' . $pattern . '#', $path . '/' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a rule another plugin wrote may not compile.
				return ! self::answers_with_a_post( (string) $query );
			}
		}

		return false;
	}

	private static function source_address_exists( string $path, int $object_id ): bool {
		$found = self::object_at( '/' . $path . '/' );

		return $found > 0 && $found !== $object_id;
	}

	/**
	 * The post at a source address, read once per request. A bounded read
	 * (links being printed) resolves at most MAX_RESOLVED addresses per
	 * request and answers 0 for the rest, which then keep folder plus source
	 * path; that address still reaches the page through its redirect.
	 */
	public static function object_at( string $home_relative_path, bool $bounded = false ): int {
		if ( ! isset( self::$objects[ $home_relative_path ] ) ) {
			if ( $bounded && self::$resolved >= self::MAX_RESOLVED ) {
				return 0;
			}
			++self::$resolved;
			self::$objects[ $home_relative_path ] = (int) url_to_postid( home_url( $home_relative_path ) );
		}

		return self::$objects[ $home_relative_path ];
	}

	/** Tells which post a source address belongs to, so no lookup by address is needed for it. */
	public static function know( string $source_url, int $object_id ): void {
		$path      = (string) wp_parse_url( $source_url, PHP_URL_PATH );
		$home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		if ( '' === $home_path || 0 === strpos( $path, $home_path . '/' ) ) {
			self::$objects[ '/' . ltrim( (string) substr( $path, strlen( $home_path ) ), '/' ) ] = $object_id;
			self::expect( [ $object_id ] );
		}
	}

	/**
	 * The address a request path names: the object, whether the path is its
	 * current address or an old one that redirects, and the suffix (page/2,
	 * feed) the path carries after the address.
	 *
	 * @return array{object_id:int,status:string,path:string,suffix:string}|null
	 */
	public static function match( string $locale, string $rest ): ?array {
		$normal = self::normalise( $rest );
		if ( '' === $normal || ! ( self::enabled() || self::returned() ) ) {
			return null;
		}

		$suffix = '';
		$hit    = self::lookup( $locale, $normal );
		if ( null === $hit && 1 === preg_match( self::suffix_pattern(), $normal, $parts ) ) {
			$hit    = self::lookup( $locale, $parts[1] );
			$suffix = $parts[2];
		}

		return null === $hit ? null : $hit + [ 'suffix' => $suffix ];
	}

	private static function lookup( string $locale, string $normal ): ?array {
		$hash = md5( $locale . '|' . $normal );
		if ( ! array_key_exists( $locale . $hash, self::$matched ) ) {
			$row = self::store()->find( $locale, $hash );
			if ( null !== $row && ( PageExclusion::is_excluded( (int) $row['object_id'] ) || ( 'active' === $row['status'] && ! self::enabled() ) ) ) {
				$row = null;
			}
			if ( null !== $row ) {
				$row = self::settled( $row, $locale, $normal );
			}
			$current = null !== $row && 'active' !== $row['status'] ? self::redirect_target( $row, $locale ) : $row;
			self::$matched[ $locale . $hash ] = null === $row || null === $current ? null : [
				'object_id' => (int) $row['object_id'],
				'status'    => (string) $row['status'],
				'path'      => (string) $current['path'],
			];
		}

		return self::$matched[ $locale . $hash ];
	}

	/** Where an old address leads: the page's current address, or its folder and source address when it has none (null when that is the address itself). */
	private static function redirect_target( array $row, string $locale ): ?array {
		$current = self::returned() ? null : self::active_row( (int) $row['object_id'], $locale );
		if ( null !== $current ) {
			return $current;
		}

		$source = trim( self::source_rest( (int) $row['object_id'] ), '/' );

		return '' === $source || self::normalise( $source ) === self::normalise( (string) $row['path'] ) ? null : [ 'path' => $source ];
	}

	/**
	 * A page that exists at the source address a row names: an old address
	 * gives way to it; an address in use stays, and the page moves to an
	 * address of its own, so one address never names two pages.
	 */
	private static function settled( array $row, string $locale, string $normal ): ?array {
		$owner = self::object_at( '/' . self::encode( $normal ) . '/' );
		if ( $owner <= 0 || $owner === (int) $row['object_id'] ) {
			return $row;
		}
		if ( 'active' === $row['status'] ) {
			self::reassign( $owner, $locale );

			return $row;
		}

		return null;
	}

	/** Gives a page that has no address in the language one that cannot be taken for another page's. */
	private static function reassign( int $object_id, string $locale ): void {
		$post = get_post( $object_id );
		if ( ! is_object( $post ) || ! in_array( (string) ( $post->post_type ?? '' ), self::post_types(), true )
			|| PageExclusion::is_excluded( $object_id ) || (int) get_option( 'page_on_front' ) === $object_id || '' !== self::path_of( $object_id, $locale ) ) {
			return;
		}

		$last = explode( '/', trim( self::source_rest( $object_id ), '/' ) );
		$base = self::slugify( rawurldecode( (string) end( $last ) ) );
		for ( $number = 2; '' !== $base && $number <= 9; $number++ ) {
			$result = self::write( $post, $locale, $base . '-' . $number, 'auto' );
			if ( ! empty( $result['ok'] ) || ! in_array( $result['error'] ?? '', [ 'taken', 'source_address' ], true ) ) {
				break;
			}
		}
		self::remember_locale( $locale );
		self::$matched   = [];
		self::$by_object = [];
		self::$occupied  = [];
	}

	/** The page whose active translated address in the language is this source path, 0 when there is none. */
	private static function owner_at( string $locale, string $base ): int {
		$normal = self::normalise( $base );
		$hash   = md5( $locale . '|' . $normal );
		if ( ! array_key_exists( $locale . $hash, self::$occupied ) ) {
			$row                               = '' === $normal ? null : self::store()->find( $locale, $hash );
			self::$occupied[ $locale . $hash ] = null !== $row && 'active' === $row['status'] ? (int) $row['object_id'] : 0;
		}

		return self::$occupied[ $locale . $hash ];
	}

	/** Whether another page's translated address is this page's folder-and-source address in the language. */
	private static function occupied_by_other( string $locale, string $base, int $object_id ): bool {
		$owner = self::owner_at( $locale, $base );

		return $owner > 0 && $owner !== $object_id;
	}

	/** Tells that the addresses of these posts are about to be asked for, so they are read together. */
	public static function expect( array $object_ids ): void {
		foreach ( $object_ids as $object_id ) {
			$object_id = (int) $object_id;
			if ( $object_id > 0 && ! isset( self::$by_object[ $object_id ] ) ) {
				self::$pending[ $object_id ] = $object_id;
			}
		}
	}

	/** Reads the addresses of many posts, and which of them stand where another page's address is, in a few queries. */
	public static function prime( array $object_ids ): void {
		$ids = [];
		foreach ( $object_ids as $object_id ) {
			$object_id = (int) $object_id;
			if ( $object_id > 0 && ! isset( self::$by_object[ $object_id ] ) ) {
				$ids[ $object_id ] = $object_id;
			}
		}

		foreach ( array_chunk( array_values( $ids ), self::PRIME_CHUNK ) as $chunk ) {
			if ( function_exists( 'update_meta_cache' ) ) {
				update_meta_cache( 'post', $chunk );
			}
			foreach ( $chunk as $object_id ) {
				self::$by_object[ $object_id ] = [];
				unset( self::$pending[ $object_id ] );
			}
			$eligible = array_values( array_filter( $chunk, static fn ( int $object_id ): bool => ! PageExclusion::is_excluded( $object_id ) ) );
			foreach ( self::store()->active_for_objects( $eligible ) as $row ) {
				self::$by_object[ (int) $row['object_id'] ][ (string) $row['locale'] ] = (string) $row['path'];
			}
			self::prime_collisions( $eligible );
		}
	}

	/** For the posts with no address in a language: whether another page's address is where their source address would be. */
	private static function prime_collisions( array $object_ids ): void {
		$wanted = [];
		foreach ( self::locales_with_addresses() as $locale ) {
			foreach ( $object_ids as $object_id ) {
				$normal = '' === ( self::$by_object[ $object_id ][ $locale ] ?? '' ) ? self::normalise( self::source_rest( $object_id ) ) : '';
				if ( '' !== $normal ) {
					$wanted[ $locale ][ md5( $locale . '|' . $normal ) ] = true;
				}
			}
		}

		foreach ( $wanted as $locale => $hashes ) {
			self::read_owners( (string) $locale, array_keys( $hashes ) );
		}
	}

	/** Reads, together, which pages hold the translated addresses with these hashes in a language. */
	private static function read_owners( string $locale, array $hashes ): void {
		$hashes = array_values( array_filter( $hashes, static fn ( string $hash ): bool => ! array_key_exists( $locale . $hash, self::$occupied ) ) );
		foreach ( array_chunk( $hashes, self::PRIME_CHUNK ) as $chunk ) {
			$found = self::store()->find_many( $locale, $chunk );
			foreach ( $chunk as $hash ) {
				$row                               = $found[ $hash ] ?? null;
				self::$occupied[ $locale . $hash ] = null !== $row && 'active' === $row['status'] ? (int) $row['object_id'] : 0;
			}
		}
	}

	/** The active translated path of an object in a language, '' when it has none. */
	public static function path_of( int $object_id, string $locale ): string {
		if ( ! isset( self::$by_object[ $object_id ] ) ) {
			$batch         = array_slice( self::$pending, 0, self::PRIME_CHUNK - 1, true );
			self::$pending = array_diff_key( self::$pending, $batch );
			self::prime( array_merge( [ $object_id ], array_values( $batch ) ) );
		}

		return self::$by_object[ $object_id ][ $locale ] ?? '';
	}

	/** The languages in which a page has had a translated address; read from the table once, then kept in an option. */
	public static function locales_with_addresses(): array {
		if ( ! self::installed() ) {
			return [];
		}
		if ( null === self::$locales ) {
			$stored = get_option( self::LOCALES_OPTION, null );
			if ( ! is_array( $stored ) ) {
				$stored = self::store()->active_locales();
				update_option( self::LOCALES_OPTION, $stored, true );
			}
			self::$locales = $stored;
		}

		return self::$locales;
	}

	private static function remember_locale( string $locale ): void {
		$locales = self::locales_with_addresses();
		if ( ! in_array( $locale, $locales, true ) ) {
			$locales[] = $locale;
			update_option( self::LOCALES_OPTION, $locales, true );
		}
	}

	/** Whether any page has a translated address in the language. */
	public static function has_any( string $locale ): bool {
		return self::enabled() && in_array( $locale, self::locales_with_addresses(), true );
	}

	/** The permalink of a post as the source language prints it, with no address rewritten. */
	public static function raw_permalink( int $object_id ): string {
		$url = LinkLocalizer::unfiltered( static fn () => get_permalink( $object_id ) );

		return is_string( $url ) ? $url : '';
	}

	public static function source_path( int $object_id ): string {
		return (string) wp_parse_url( self::raw_permalink( $object_id ), PHP_URL_PATH );
	}

	/**
	 * The path that follows a language folder for a source path: the
	 * translated address when the page has one in the language. Null when the
	 * page cannot be told and folder plus source path would be another page's
	 * address, so no address in the language is safe to print.
	 *
	 * @param string $source_rest Home-relative source path, with its slashes.
	 * @param int    $object_id   The post it leads to, 0 when not known, -1 when it leads to no post.
	 */
	public static function translated_rest( string $source_rest, int $object_id, string $locale ): ?string {
		if ( '/' === $source_rest || $object_id < 0 || ! self::has_any( $locale ) ) {
			return $source_rest;
		}

		[ $base, $suffix ] = self::split_suffix( $source_rest );

		$object_id = $object_id > 0 ? $object_id : self::object_at( $base, true );
		if ( 0 === $object_id ) {
			$owner = self::owner_at( $locale, $base );
			if ( $owner > 0 && self::normalise( self::source_rest( $owner ) ) !== self::normalise( $base ) ) {
				return null;
			}
			$object_id = $owner;
		}

		$path = $object_id > 0 ? self::path_of( $object_id, $locale ) : '';
		if ( '' === $path && $object_id > 0 && self::occupied_by_other( $locale, $base, $object_id ) ) {
			self::reassign( $object_id, $locale );
			$path = self::path_of( $object_id, $locale );
		}
		if ( '' === $path ) {
			return $source_rest;
		}

		return '/' . self::encode( $path ) . $suffix . ( '/' === substr( $source_rest, -1 ) ? '/' : '' );
	}

	/** What can follow a page address: a page number, a feed, a comment page, or an endpoint WordPress or a plugin registered. */
	private static function suffix_pattern(): string {
		global $wp_rewrite;
		$endpoints = [ 'embed', 'trackback' ];
		foreach ( is_object( $wp_rewrite ) && is_array( $wp_rewrite->endpoints ?? null ) ? $wp_rewrite->endpoints : [] as $endpoint ) {
			if ( is_array( $endpoint ) && isset( $endpoint[1] ) && 1 === preg_match( '/^[a-z0-9_-]+$/i', (string) $endpoint[1] ) ) {
				$endpoints[] = (string) $endpoint[1];
			}
		}

		return '~^(.+?)((?:/(?:page/\d+|feed(?:/[a-z0-9]+)?|comment-page-\d+|\d+|' . implode( '|', array_map( 'preg_quote', array_unique( $endpoints ) ) ) . '))+)$~iu';
	}

	/** A source path as the address of one page and the page number, feed or endpoint after it. */
	private static function split_suffix( string $source_rest ): array {
		if ( 1 === preg_match( self::suffix_pattern(), trim( $source_rest, '/' ), $parts ) ) {
			return [ '/' . $parts[1] . '/', $parts[2] ];
		}

		return [ $source_rest, '' ];
	}

	/**
	 * Reads, ahead of printing them, the posts that the addresses written in a
	 * page's content lead to; a bounded number of them are looked up, and the
	 * rest are checked together against the addresses the language holds.
	 * Addresses that already name a language folder are left out: they are
	 * printed as they are.
	 */
	public static function expect_links( array $hrefs, string $locale ): void {
		if ( ! self::has_any( $locale ) ) {
			return;
		}

		$home      = wp_parse_url( home_url() );
		$home_path = untrailingslashit( (string) ( $home['path'] ?? '' ) );
		$ids       = [];
		$unknown   = [];
		foreach ( array_unique( array_map( 'strval', $hrefs ) ) as $href ) {
			$parts = wp_parse_url( $href );
			if ( ! is_array( $parts ) || ( isset( $parts['host'] ) && strtolower( (string) $parts['host'] ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) ) {
				continue;
			}

			$path = (string) ( $parts['path'] ?? '/' );
			if ( ( '' !== $home_path && 0 !== strpos( $path . '/', $home_path . '/' ) ) || LanguageUrl::names_language_folder( $path ) ) {
				continue;
			}

			$rest = '/' . ltrim( (string) substr( $path, strlen( $home_path ) ), '/' );
			if ( '/' === $rest ) {
				continue;
			}

			$base = self::split_suffix( $rest )[0];
			$id   = self::object_at( $base, true );
			if ( $id > 0 ) {
				$ids[] = $id;
			} else {
				$unknown[] = $base;
			}
		}

		self::expect( $ids );
		self::read_owners( $locale, array_map( static fn ( string $base ): string => md5( $locale . '|' . self::normalise( $base ) ), array_filter( $unknown, static fn ( string $base ): bool => '' !== self::normalise( $base ) ) ) );
	}

	/** The addresses of the page being shown, for the browser; empty unless the page has translated ones. */
	public static function page_context(): array {
		if ( ! self::enabled() || ! is_singular() ) {
			return [];
		}

		$id = (int) get_queried_object_id();
		if ( $id <= 0 ) {
			return [];
		}
		self::prime( [ $id ] );
		if ( [] === ( self::$by_object[ $id ] ?? [] ) ) {
			return [];
		}

		$source     = self::raw_permalink( $id );
		$alternates = [];
		foreach ( LanguageUrl::locales() as $locale ) {
			$alternates[ $locale ] = LanguageUrl::localize( $source, $locale, $id );
		}

		return [
			'source_url' => $source,
			'alternates' => $alternates,
		];
	}
}
