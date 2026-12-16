<?php

namespace TranslateWP\Components;

/**
 * The address of a page in a translation language: its language folder put
 * in front of the page path, /de/about/ for the page at /about/. The default
 * language keeps the plain address. On a site that lives in a folder the
 * language folder follows the site folder.
 */
class LanguageUrl {

	public const CHOICE_COOKIE = 'translatewp_last_choice';

	private static string $requested_locale = '';

	/** The translation language the current request asked for, '' for the default language. */
	public static function requested_locale(): string {
		return self::$requested_locale;
	}

	/**
	 * The translation language of the visitor behind this request: the address's
	 * folder, the folder of the page that made the call (a checkout's own calls
	 * carry none), or the language they last chose. '' for the site's language.
	 */
	public static function visitor_locale(): string {
		$locale = self::requested_locale();
		if ( '' === $locale && isset( $_SERVER['HTTP_REFERER'] ) ) {
			$locale = self::split_path( (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ), PHP_URL_PATH ) )['locale'];
		}
		if ( '' === $locale && isset( $_COOKIE[ self::CHOICE_COOKIE ] ) ) {
			$locale = sanitize_text_field( wp_unslash( $_COOKIE[ self::CHOICE_COOKIE ] ) );
		}

		return $locale;
	}

	public static function set_requested_locale( string $locale ): void {
		self::$requested_locale = '' !== self::slug_of( $locale ) ? $locale : '';
	}

	/**
	 * Splits a request path into the translation language its folder names
	 * and the path of the page itself. A translated address gives the path of
	 * the source page it stands for.
	 *
	 * @return array{locale: string, path: string}
	 */
	public static function split_path( string $path ): array {
		$located = self::locate( $path );

		return [
			'locale' => $located['locale'],
			'path'   => $located['path'],
		];
	}

	/**
	 * What a request path names: its language, the source page path, and when
	 * the path is a translated address (or an old one that redirects) the
	 * object and the address as it should be written.
	 *
	 * @return array{locale: string, path: string, object_id: int, address: string, canonical: string}
	 */
	public static function locate( string $path ): array {
		$path      = '/' . ltrim( $path, '/' );
		$home_path = self::home_path();
		$unchanged = [
			'locale'    => '',
			'path'      => $path,
			'object_id' => 0,
			'address'   => 'source',
			'canonical' => '',
		];

		if ( '' !== $home_path && 0 !== strpos( $path . '/', $home_path . '/' ) ) {
			return $unchanged;
		}

		$rest     = (string) substr( $path, strlen( $home_path ) );
		$segments = explode( '/', ltrim( $rest, '/' ), 2 );
		$locale   = self::locale_of( (string) $segments[0] );
		if ( '' === $locale ) {
			return $unchanged;
		}

		$located = [
			'locale'    => $locale,
			'path'      => $home_path . '/' . ( $segments[1] ?? '' ),
			'object_id' => 0,
			'address'   => 'source',
			'canonical' => '',
		];

		$hit = TranslatedAddresses::match( $locale, (string) ( $segments[1] ?? '' ) );
		if ( null === $hit ) {
			return $located;
		}

		$source = TranslatedAddresses::source_path( $hit['object_id'] );
		if ( '' === $source || '/' === $source ) {
			return $located;
		}

		$trailing = '/' === substr( $path, -1 );

		return [
			'locale'    => $locale,
			'path'      => rtrim( $source, '/' ) . $hit['suffix'] . ( $trailing ? '/' : '' ),
			'object_id' => $hit['object_id'],
			'address'   => 'active' === $hit['status'] ? 'slug' : 'redirect',
			'canonical' => '/' . TranslatedAddresses::encode( $hit['path'] ) . $hit['suffix'] . ( $trailing ? '/' : '' ),
		];
	}

	/**
	 * The address of the same page in the given language. A caller that knows
	 * the post the address belongs to passes its id.
	 */
	public static function localize( string $url, string $locale, int $object_id = 0 ): string {
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url() );
		if ( ! is_array( $parts ) || ! is_array( $home ) || empty( $parts['host'] )
			|| strtolower( (string) $parts['host'] ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
			return $url;
		}

		$home_path = self::home_path();
		$located   = self::locate( (string) ( $parts['path'] ?? '/' ) );
		$path      = $located['path'];
		if ( '' !== $home_path && 0 !== strpos( $path . '/', $home_path . '/' ) ) {
			return $url;
		}

		$slug = self::slug_of( $locale );
		$rest = '/' . ltrim( (string) substr( $path, strlen( $home_path ) ), '/' );
		if ( '' !== $slug ) {
			$translated = TranslatedAddresses::translated_rest( $rest, 0 !== $object_id ? $object_id : $located['object_id'], $locale );
			$path       = $home_path . ( null === $translated ? $rest : '/' . $slug . $translated );
		} else {
			$path = $home_path . $rest;
		}

		$query = [];
		parse_str( (string) ( $parts['query'] ?? '' ), $query );
		unset( $query[ TranslationUrl::LANG_QUERY_PARAM ] );

		return ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host']
			. ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' )
			. $path
			. ( $query ? '?' . http_build_query( $query ) : '' )
			. ( isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '' );
	}

	/** The default-language address a translated address stands for. */
	public static function source( string $url ): string {
		return self::localize( $url, self::default_locale() );
	}

	public static function default_locale(): string {
		foreach ( self::active_languages() as $language ) {
			if ( ! empty( $language['default'] ) ) {
				return (string) $language['locale'];
			}
		}

		return '';
	}

	/** Every active language, the default included. */
	public static function locales(): array {
		return array_map( static fn ( array $language ): string => (string) $language['locale'], self::active_languages() );
	}

	/** The folders of the active translation languages. */
	public static function folders(): array {
		$folders = [];
		foreach ( self::active_languages() as $language ) {
			if ( empty( $language['default'] ) ) {
				$folders[] = self::slug( $language );
			}
		}

		return $folders;
	}

	/** The folder of a translation language, '' for the default or an inactive language. */
	public static function slug_of( string $locale ): string {
		foreach ( self::active_languages() as $language ) {
			if ( (string) $language['locale'] === $locale ) {
				return empty( $language['default'] ) ? self::slug( $language ) : '';
			}
		}

		return '';
	}

	/**
	 * Whether the first folder of a path is the folder of a translation
	 * language the site has set up, switched on or not.
	 */
	public static function names_language_folder( string $path ): bool {
		$home_path = self::home_path();
		$path      = '/' . ltrim( $path, '/' );
		if ( '' !== $home_path && 0 !== strpos( $path . '/', $home_path . '/' ) ) {
			return false;
		}

		$first     = strtolower( (string) explode( '/', ltrim( (string) substr( $path, strlen( $home_path ) ), '/' ), 2 )[0] );
		$languages = Options::get( 'languages.list', [] );
		foreach ( is_array( $languages ) ? $languages : [] as $language ) {
			if ( is_array( $language ) && ! empty( $language['locale'] ) && empty( $language['default'] ) && '' !== $first && self::slug( $language ) === $first ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The language an old ?lang= value names: the locale or the slug of an
	 * active language, the default language included. '' for anything else.
	 */
	public static function locale_of_parameter( string $value ): string {
		$value = strtolower( $value );
		foreach ( self::active_languages() as $language ) {
			if ( strtolower( (string) $language['locale'] ) === $value || self::slug( $language ) === $value ) {
				return (string) $language['locale'];
			}
		}

		return '';
	}

	private static function locale_of( string $segment ): string {
		$segment = strtolower( $segment );
		if ( '' === $segment ) {
			return '';
		}

		foreach ( self::active_languages() as $language ) {
			if ( empty( $language['default'] ) && self::slug( $language ) === $segment ) {
				return (string) $language['locale'];
			}
		}

		return '';
	}

	private static function slug( array $language ): string {
		$slug = (string) ( $language['slug'] ?? '' );

		return strtolower( '' !== $slug ? $slug : LanguageSlugs::from_locale( (string) $language['locale'] ) );
	}

	private static function active_languages(): array {
		$languages = Options::get( 'languages.list', [] );

		return array_values(
			array_filter(
				is_array( $languages ) ? $languages : [],
				static function ( $language ): bool {
					return is_array( $language ) && ! empty( $language['active'] ) && ! empty( $language['locale'] );
				}
			)
		);
	}

	private static function home_path(): string {
		return untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
	}
}
