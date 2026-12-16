<?php

namespace TranslateWP\Components;

/**
 * Canonical URL keying shared by the translation store, the miss-report
 * endpoint, and the page-map read so a page is keyed identically wherever it is
 * written or looked up: the scheme forced to https, the host lower-cased, the
 * trailing slash removed (bar the root), the language folder and the old `lang`
 * parameter dropped,
 * any other query kept, and the fragment removed.
 */
class TranslationUrl {

	// The characters that separate the parts of an address, and the escape sign itself.
	private const KEPT_ESCAPED    = ":/?#[]@!$&'()*+,;=%";
	private const FIRST_PRINTABLE = 0x21;

	public const LANG_QUERY_PARAM = 'lang';

	private const BLOCKED_FIRST_PATH_SEGMENTS = [ 'wp-admin', 'wp-login.php' ];

	private const BLOCKED_QUERY_PARAMS = [
		'customize_changeset_uuid',
		'customize_theme',
		'customize_messenger_channel',
		'preview',
		'preview_id',
		'preview_nonce',
		'wp_customize',
	];

	private const BUILDER_QUERY_PARAMS = [
		'elementor-preview'  => null,
		'bricks'             => [ 'run' ],
		'ct_builder'         => null,
		'breakdance'         => [ 'builder', 'iframe' ],
		'breakdance_iframe'  => null,
		'et_fb'              => [ '1' ],
		'fl_builder'         => null,
		'vc_editable'        => [ 'true' ],
	];

	public static function is_builder_canvas_url( string $url ): bool {
		$query = wp_parse_url( $url, PHP_URL_QUERY );
		if ( ! is_string( $query ) || '' === $query ) {
			return false;
		}
		$params = [];
		parse_str( $query, $params );
		foreach ( self::BUILDER_QUERY_PARAMS as $key => $values ) {
			if ( array_key_exists( $key, $params )
				&& ( null === $values || in_array( $params[ $key ], $values, true ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A queued page keeps its path when the site's address changes;
	 * a stored URL on another host is rebased onto the current home address so
	 * indexing never fetches a host that no longer serves the site. A canonical
	 * URL on the home host takes the home scheme too, since canonicalizing
	 * forces https and a site served over http cannot be fetched that way.
	 */
	public static function rebase_to_home( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		$home  = wp_parse_url( home_url() );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! is_array( $home ) || empty( $home['host'] ) ) {
			return $url;
		}
		$scheme = (string) ( $home['scheme'] ?? 'https' );
		if ( strtolower( (string) $parts['host'] ) === strtolower( (string) $home['host'] )
			&& strtolower( (string) ( $parts['scheme'] ?? $scheme ) ) === strtolower( $scheme ) ) {
			return $url;
		}

		$port   = isset( $home['port'] ) ? ':' . (int) $home['port'] : '';
		$path   = (string) ( $parts['path'] ?? '/' );
		$query  = isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '';

		return $scheme . '://' . strtolower( (string) $home['host'] ) . $port . $path . $query;
	}

	public static function canonicalize( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		$host = strtolower( (string) $parts['host'] );
		$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';

		$path = untrailingslashit( LanguageUrl::split_path( (string) ( $parts['path'] ?? '' ) )['path'] );
		if ( '' === $path ) {
			$path = '/';
		}

		$query = self::canonical_query( (string) ( $parts['query'] ?? '' ) );

		return 'https://' . $host . $port . $path . ( '' !== $query ? '?' . $query : '' );
	}

	/**
	 * The form two addresses of the same page share, whichever side wrote
	 * them: canonical, default port dropped, percent-escapes decoded and
	 * Unicode composed (NFC), so a Cyrillic or accented slug written raw,
	 * percent-encoded or decomposed compares equal.
	 *
	 * @param string $url An address.
	 */
	public static function match_key( string $url ): string {
		// Raw Unicode is escaped first so the address parser sees plain ASCII, whichever side wrote it.
		$escaped   = (string) preg_replace_callback( '/[^\x00-\x7F]+/', static fn( array $match ): string => rawurlencode( $match[0] ), $url );
		$canonical = self::canonicalize( $escaped );
		if ( '' === $canonical ) {
			return '';
		}

		$canonical = (string) preg_replace( '#^https://([^/:]+):(?:80|443)(?=/|$)#', 'https://$1', $canonical );
		// An escaped delimiter is part of a name, not a separator: it stays escaped, so two different pages never share a key.
		$decoded = (string) preg_replace_callback(
			'/%[0-9A-Fa-f]{2}/',
			static function ( array $octet ): string {
				$char = rawurldecode( $octet[0] );

				return false !== strpos( self::KEPT_ESCAPED, $char ) || ord( $char ) < self::FIRST_PRINTABLE ? strtoupper( $octet[0] ) : $char;
			},
			$canonical
		);
		if ( class_exists( '\Normalizer' ) ) {
			$composed = \Normalizer::normalize( $decoded, \Normalizer::FORM_C );

			return false === $composed ? $decoded : $composed;
		}

		// Without the intl extension the letters are compared as written: an accent is part of the address.
		return $decoded;
	}

	/**
	 * A browser also fetches scripts, data, media and robots files from the
	 * site; a path ending in a file name with an extension (up to 16 letters
	 * and digits, at least one letter) is never a page,
	 * except an .html, .htm or .php page. A trailing slash is a directory.
	 *
	 * @param string $path The URL path.
	 */
	public static function is_file_path( string $path ): bool {
		if ( '' === $path || '/' === substr( $path, -1 ) ) {
			return false;
		}

		$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		return 1 === preg_match( '/^(?=.*[a-z])[a-z0-9]{1,16}$/', $extension ) && ! in_array( $extension, [ 'html', 'htm', 'php' ], true );
	}

	/**
	 * False for a WordPress preview/builder or admin URL: a Customizer preview
	 * (`customize_changeset_uuid`, `customize_theme`, `customize_messenger_channel`),
	 * a post/page-builder preview (`preview`, `preview_id`, `preview_nonce`,
	 * `elementor-preview`, `et_fb`, `vc_editable`, `fl_builder`), the
	 * `wp_customize` flag, a path under wp-admin, or the wp-login.php script.
	 * Shared by the indexer and the miss-report path so neither ever records
	 * such a URL as a page.
	 */
	public static function is_indexable_url( string $url ): bool {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) ) {
			return false;
		}

		$path     = strtolower( (string) ( $parts['path'] ?? '' ) );
		if ( self::is_file_path( $path ) ) {
			return false;
		}

		$segments = array_values( array_filter( explode( '/', $path ), static fn( string $segment ): bool => '' !== $segment ) );
		if ( in_array( $segments[0] ?? '', self::BLOCKED_FIRST_PATH_SEGMENTS, true ) ) {
			return false;
		}

		$query = (string) ( $parts['query'] ?? '' );
		if ( '' === $query ) {
			return true;
		}

		$params = [];
		parse_str( $query, $params );

		foreach ( array_merge( self::BLOCKED_QUERY_PARAMS, array_keys( self::BUILDER_QUERY_PARAMS ) ) as $blocked_param ) {
			if ( array_key_exists( $blocked_param, $params ) ) {
				return false;
			}
		}

		return true;
	}

	private static function canonical_query( string $query ): string {
		if ( '' === $query ) {
			return '';
		}

		$params = [];
		parse_str( $query, $params );
		unset( $params[ self::LANG_QUERY_PARAM ] );

		return $params ? http_build_query( $params ) : '';
	}
}
