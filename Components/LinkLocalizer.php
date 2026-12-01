<?php

namespace TranslateWP\Components;

/**
 * Keeps the links on a translated page in its language: a link to a page of
 * this site gets the language folder of the request, so a visitor or a
 * crawler that follows it stays in the language. Only a front-end page request
 * in a translation language is touched; shop transactions, admin, REST, AJAX,
 * cron, feeds, files, pages left out of translation, other hosts and folders
 * of other languages keep their address.
 */
class LinkLocalizer {

	// Under the site's own folder, whatever else WordPress says.
	private const PROTECTED_FIRST_SEGMENTS = [ 'wp-admin', 'wp-login.php', 'wp-json', 'wp-cron.php', 'wp-content', 'wp-includes', 'xmlrpc.php', 'wc-api' ];

	// Query forms of the same destinations (plain permalinks), shop actions and links that already name a language.
	private const PROTECTED_QUERY_PARAMS = [ 'add-to-cart', 'remove_item', 'undo_item', 'wc-ajax', 'wc-api', '_wpnonce', 'rest_route', 'feed', 'lang' ];

	private static int $suspended = 0;

	/**
	 * Where the shop's cart, checkout and account pages are: their ids and
	 * the paths of those with a pretty permalink.
	 *
	 * @var array{ids: array<int,bool>, paths: string[]}|null
	 */
	private static ?array $shop = null;

	/**
	 * The paths WordPress itself is configured to serve its admin, login,
	 * REST API, content and cron from, whichever folder it is installed in.
	 *
	 * @var string[]|null
	 */
	private static ?array $wordpress_paths = null;

	/**
	 * The pages left out of translation, read once per request: their ids and
	 * their source paths, null in `paths` when there are too many to list.
	 *
	 * @var array{ids: array<int,bool>, paths: array<string,bool>, complete: bool}|null
	 */
	private static ?array $excluded = null;

	/** Pages left out of translation listed per request; beyond this an address alone is not rewritten. */
	public const MAX_EXCLUDED = 500;

	/** Runs the callback with no link rewritten, for code that needs the address as the source site has it. */
	public static function unfiltered( callable $callback ) {
		++self::$suspended;
		try {
			return $callback();
		} finally {
			--self::$suspended;
		}
	}

	public static function suspend(): void {
		++self::$suspended;
	}

	public static function resume(): void {
		self::$suspended = max( 0, self::$suspended - 1 );
	}

	public static function reset(): void {
		self::$suspended = 0;
		self::$shop            = null;
		self::$wordpress_paths = null;
		self::$excluded        = null;
	}

	/** Whether the request in hand is a front-end page of a translation language. */
	public static function applies(): bool {
		if ( self::$suspended > 0 || '' === LanguageUrl::requested_locale() ) {
			return false;
		}

		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ); // phpcs:ignore WordPress.Security
		if ( ! in_array( $method, [ 'GET', 'HEAD' ], true ) || is_admin() || wp_doing_ajax() || wp_doing_cron()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}

		global $wp_query;
		if ( is_object( $wp_query ) && ! empty( $wp_query->is_feed ) ) {
			return false;
		}

		return true;
	}

	/**
	 * The address of a page of this site in the language of the request.
	 *
	 * The query string and the fragment are kept byte for byte.
	 *
	 * @param string $url     An absolute address, or a root-relative one.
	 * @param int    $post_id The page it leads to when the caller knows it.
	 * @param bool   $lookup  Whether an address with no known page is checked against the pages left out of translation; false for archive and pagination links.
	 */
	public static function localize( string $url, int $post_id = 0, bool $lookup = true ): string {
		if ( '' === $url || ! self::applies() ) {
			return $url;
		}

		$cut  = strcspn( $url, '?#' );
		$base = substr( $url, 0, $cut );
		$tail = substr( $url, $cut );

		$parts = wp_parse_url( $base );
		$home  = wp_parse_url( home_url() );
		if ( ! is_array( $parts ) || ! is_array( $home ) || ( isset( $parts['scheme'] ) && ! in_array( strtolower( (string) $parts['scheme'] ), [ 'http', 'https' ], true ) ) ) {
			return $url;
		}
		if ( isset( $parts['host'] ) && strtolower( (string) $parts['host'] ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
			return $url;
		}

		$relative = ! isset( $parts['host'] );
		$path     = (string) ( $parts['path'] ?? '' );
		if ( $relative && '/' !== substr( $path, 0, 1 ) ) {
			return $url;
		}
		if ( '' === $path ) {
			$path = '/';
		}

		$home_path = untrailingslashit( (string) ( $home['path'] ?? '' ) );
		if ( '' !== $home_path && $path !== $home_path && 0 !== strpos( $path, $home_path . '/' ) ) {
			return $url;
		}

		$query    = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$origin   = (string) ( $home['scheme'] ?? 'https' ) . '://' . (string) $home['host'] . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' );
		$absolute = $relative ? $origin . $path : $base;
		if ( false !== strpos( $url, '%postname%' ) || self::is_protected( $absolute, $path, $query, $post_id ) || LanguageUrl::names_language_folder( $path ) ) {
			return $url;
		}
		if ( $post_id > 0 ? PageExclusion::is_excluded( $post_id ) : ( $lookup && self::is_excluded_address( $path, $query ) ) ) {
			return $url;
		}

		$localized = LanguageUrl::localize( $absolute, LanguageUrl::requested_locale(), $post_id > 0 ? $post_id : ( $lookup ? 0 : -1 ) );
		if ( $relative ) {
			$out       = wp_parse_url( $localized );
			$localized = is_array( $out ) ? (string) ( $out['path'] ?? '/' ) : $base;
		}

		return $localized . $tail;
	}

	/**
	 * Destinations that keep the address WordPress or the shop gives them:
	 * admin, login, REST API, cron, content and includes, feeds, files, the
	 * shop's cart, checkout, account and callbacks, previews, builder canvases
	 * and links that already name a language.
	 */
	private static function is_protected( string $absolute, string $path, string $query, int $post_id ): bool {
		$home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$rest      = '' !== $home_path && 0 === strpos( $path, $home_path . '/' ) ? substr( $path, strlen( $home_path ) ) : $path;
		$segments  = array_values( array_filter( explode( '/', strtolower( $rest ) ), static fn ( string $segment ): bool => '' !== $segment ) );

		if ( in_array( $segments[0] ?? '', self::PROTECTED_FIRST_SEGMENTS, true ) || in_array( 'feed', $segments, true )
			|| TranslationUrl::is_file_path( $path ) || ! TranslationUrl::is_indexable_url( $absolute . ( '' !== $query ? '?' . $query : '' ) ) ) {
			return true;
		}

		$params = [];
		if ( '' !== $query ) {
			parse_str( $query, $params );
			foreach ( self::PROTECTED_QUERY_PARAMS as $param ) {
				if ( array_key_exists( $param, $params ) ) {
					return true;
				}
			}
		}

		$normalized = untrailingslashit( LanguageUrl::split_path( $path )['path'] );
		foreach ( self::wordpress_paths() as $wordpress_path ) {
			if ( $normalized === $wordpress_path || 0 === strpos( $normalized, $wordpress_path . '/' ) ) {
				return true;
			}
		}

		return self::is_shop_page( $post_id, $params, $normalized );
	}

	/** The cart, checkout and account pages, by id or address, and everything beneath them. */
	private static function is_shop_page( int $post_id, array $params, string $normalized_path ): bool {
		if ( null === self::$shop ) {
			self::$shop = [
				'ids'   => [],
				'paths' => [],
			];
			if ( function_exists( 'wc_get_page_id' ) ) {
				foreach ( [ 'cart', 'checkout', 'myaccount' ] as $page ) {
					$id = (int) wc_get_page_id( $page );
					if ( $id > 0 ) {
						self::$shop['ids'][ $id ] = true;
						$link                     = self::unfiltered( static fn () => get_permalink( $id ) );
						$path                     = is_string( $link ) ? untrailingslashit( (string) wp_parse_url( $link, PHP_URL_PATH ) ) : '';
						if ( '' !== $path ) {
							self::$shop['paths'][] = $path;
						}
					}
				}
			}
		}

		if ( isset( self::$shop['ids'][ $post_id ] ) ) {
			return true;
		}
		foreach ( [ 'page_id', 'p' ] as $key ) {
			if ( isset( $params[ $key ] ) && is_scalar( $params[ $key ] ) && isset( self::$shop['ids'][ (int) $params[ $key ] ] ) ) {
				return true;
			}
		}
		foreach ( self::$shop['paths'] as $shop_path ) {
			if ( $normalized_path === $shop_path || 0 === strpos( $normalized_path, $shop_path . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The folders WordPress serves its own endpoints from, as it is configured.
	 *
	 * @return string[]
	 */
	private static function wordpress_paths(): array {
		if ( null === self::$wordpress_paths ) {
			$urls = [];
			foreach ( [ 'admin_url', 'wp_login_url', 'rest_url', 'content_url', 'includes_url' ] as $function ) {
				$urls[] = function_exists( $function ) ? (string) $function() : '';
			}
			foreach ( [ 'xmlrpc.php', 'wp-cron.php' ] as $file ) {
				$urls[] = function_exists( 'site_url' ) ? (string) site_url( $file ) : '';
			}

			self::$wordpress_paths = [];
			foreach ( $urls as $url ) {
				$path = untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );
				if ( '' !== $path ) {
					self::$wordpress_paths[ $path ] = $path;
				}
			}
			self::$wordpress_paths = array_values( self::$wordpress_paths );
		}

		return self::$wordpress_paths;
	}

	/** Whether an address with no known page leads to a page left out of translation, or might. */
	private static function is_excluded_address( string $path, string $query ): bool {
		$excluded = self::excluded_pages();
		if ( ! $excluded['complete'] ) {
			return true;
		}

		$params = [];
		parse_str( $query, $params );
		foreach ( [ 'page_id', 'p' ] as $key ) {
			if ( isset( $params[ $key ] ) && is_scalar( $params[ $key ] ) && isset( $excluded['ids'][ (int) $params[ $key ] ] ) ) {
				return true;
			}
		}

		return isset( $excluded['paths'][ untrailingslashit( LanguageUrl::split_path( $path )['path'] ) ] );
	}

	/**
	 * The pages left out of translation, in three queries once per request:
	 * those an editor excluded, the private ones and the password-protected
	 * ones. Not complete when there are more than MAX_EXCLUDED.
	 *
	 * @return array{ids: array<int,bool>, paths: array<string,bool>, complete: bool}
	 */
	private static function excluded_pages(): array {
		if ( null !== self::$excluded ) {
			return self::$excluded;
		}

		$types = get_post_types( [ 'public' => true ], 'names' );
		$ask   = static fn ( array $args ): array => array_map(
			'intval',
			(array) get_posts(
				array_merge(
					[
						'post_type'      => $types,
						'post_status'    => 'any',
						'fields'         => 'ids',
						'posts_per_page' => self::MAX_EXCLUDED + 1,
						'no_found_rows'  => true,
						'orderby'        => 'ID',
					],
					$args
				)
			)
		);

		$ids        = [];
		$flag_rows  = $ask( [ 'meta_key' => PageExclusion::META_KEY ] );
		$truncated  = count( $flag_rows ) > self::MAX_EXCLUDED;
		foreach ( $flag_rows as $id ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the few pages an editor excluded.
			if ( PageExclusion::is_excluded( $id ) ) {
				$ids[ $id ] = true;
			}
		}
		if ( ! PageExclusion::protected_pages_translated() ) {
			foreach ( array_merge( $ask( [ 'post_status' => 'private' ] ), $ask( [ 'has_password' => true ] ) ) as $id ) {
				$ids[ $id ] = true;
			}
		}

		$paths = [];
		if ( count( $ids ) <= self::MAX_EXCLUDED ) {
			foreach ( array_keys( $ids ) as $id ) {
				$link = self::unfiltered( static fn () => get_permalink( $id ) );
				$path = is_string( $link ) ? untrailingslashit( (string) wp_parse_url( $link, PHP_URL_PATH ) ) : '';
				if ( '' !== $path ) {
					$paths[ $path ] = true;
				}
			}
		}

		self::$excluded = [
			'ids'      => $ids,
			'paths'    => $paths,
			'complete' => ! $truncated && count( $ids ) <= self::MAX_EXCLUDED,
		];

		return self::$excluded;
	}
}
