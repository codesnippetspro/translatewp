<?php

namespace TranslateWP\Functionality;

use TranslateWP\Components\Audience;
use TranslateWP\Components\LanguageUrl;
use TranslateWP\Components\TranslatedAddresses;
use TranslateWP\Components\TranslationUrl;

/**
 * Serves a translated page at its language folder. A request for /de/about/
 * is the page /about/ in German: the folder is taken off the request before
 * WordPress resolves it, and the language is recorded for the rest of the
 * request. The old ?lang= form redirects permanently to the folder form.
 */
class LanguageRouting {

	private string $requested_uri = '';
	private string $address       = 'source';
	private string $canonical     = '';

	public function __construct( $plugin_name, $plugin_version ) {
		unset( $plugin_name, $plugin_version );

		add_filter( 'do_parse_request', [ $this, 'route' ], 1 );
		add_action( 'template_redirect', [ $this, 'redirect_lang_parameter' ], 0 );
		add_filter( 'redirect_canonical', [ $this, 'keep_language_on_canonical_redirect' ] );
		add_filter( 'wp_redirect', [ $this, 'keep_language_on_page_redirect' ] );
		add_action( 'switch_blog', [ TranslatedAddresses::class, 'forget' ] );
		if ( TranslatedAddresses::installed() ) {
			add_action( 'before_delete_post', [ TranslatedAddresses::class, 'forget_object' ] );
		}
		if ( TranslatedAddresses::enabled() ) {
			add_action( 'init', [ TranslatedAddresses::class, 'install' ] );
			add_filter( 'wp_sitemaps_posts_entry', [ $this, 'know_sitemap_entry' ], 10, 2 );
			add_filter( 'the_posts', [ $this, 'expect_posts' ], 20 );
			add_filter( 'wp_nav_menu_objects', [ $this, 'expect_menu_items' ], 5 );
		}
	}

	/** The posts a list on a translated page shows have their addresses read together, not one by one as their links print. */
	public function expect_posts( $posts ) {
		if ( is_array( $posts ) && '' !== LanguageUrl::requested_locale() ) {
			TranslatedAddresses::expect( array_map( static fn ( $post ): int => is_object( $post ) ? (int) ( $post->ID ?? 0 ) : 0, $posts ) );
		}

		return $posts;
	}

	/** The pages and posts a menu links to, and the addresses of its custom links, read together. */
	public function expect_menu_items( $items ) {
		if ( is_array( $items ) && '' !== LanguageUrl::requested_locale() ) {
			$custom = [];
			foreach ( $items as $item ) {
				$type = is_object( $item ) ? (string) ( $item->type ?? '' ) : '';
				if ( ! in_array( $type, [ 'post_type', 'taxonomy', 'post_type_archive' ], true ) && is_string( $item->url ?? null ) && '' !== $item->url ) {
					$custom[] = $item->url;
				}
			}

			TranslatedAddresses::expect(
				array_map(
					static fn ( $item ): int => is_object( $item ) && 'post_type' === ( $item->type ?? '' ) ? (int) ( $item->object_id ?? 0 ) : 0,
					$items
				)
			);
			TranslatedAddresses::expect_links( $custom, LanguageUrl::requested_locale() );
		}

		return $items;
	}

	/** A sitemap entry knows its post, so its translated addresses are found without a lookup by address. */
	public function know_sitemap_entry( $entry, $post = null ) {
		if ( is_array( $entry ) && isset( $entry['loc'] ) && is_object( $post ) ) {
			TranslatedAddresses::know( (string) $entry['loc'], (int) $post->ID );
		}

		return $entry;
	}

	/**
	 * WordPress reads the page to resolve from REQUEST_URI, so the language
	 * folder is taken off there, before it parses the request.
	 */
	public function route( $parse ) {
		$uri                 = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$this->requested_uri = $uri;
		if ( '' === $uri || is_admin() ) {
			return $parse;
		}

		$question = strpos( $uri, '?' );
		$path     = false === $question ? $uri : substr( $uri, 0, $question );
		$query    = false === $question ? '' : substr( $uri, $question );
		$split    = LanguageUrl::locate( $path );
		if ( '' === $split['locale'] ) {
			return $parse;
		}
		$this->address   = $split['address'];
		$this->canonical = $split['canonical'];

		// A visitor the role restriction leaves out gets the page itself, as
		// written: the address still resolves, but nothing treats it as translated.
		if ( Audience::allows_current_user() ) {
			LanguageUrl::set_requested_locale( $split['locale'] );
		}
		$_SERVER['REQUEST_URI'] = $split['path'] . $query;

		return $parse;
	}

	/** The address the visitor asked for, language folder included. */
	public function requested_url(): string {
		$home = wp_parse_url( home_url() );
		if ( ! is_array( $home ) || empty( $home['host'] ) ) {
			return '';
		}

		return ( $home['scheme'] ?? 'https' ) . '://' . $home['host']
			. ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' )
			. $this->requested_uri;
	}

	/**
	 * Where a request carrying ?lang= belongs, '' when the value is none of
	 * the site's languages. Another plugin may own a lang parameter of its
	 * own, so only a value naming one of this site's languages is acted on.
	 */
	public function lang_parameter_redirect(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public, read-only address parameter.
		$requested = isset( $_GET[ TranslationUrl::LANG_QUERY_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ TranslationUrl::LANG_QUERY_PARAM ] ) ) : '';
		if ( '' === $requested ) {
			return '';
		}

		$locale = LanguageUrl::locale_of_parameter( $requested );
		if ( '' === $locale ) {
			return '';
		}

		return LanguageUrl::localize( $this->requested_url(), $locale );
	}

	/**
	 * A translated page has one address, so a folder written in another case
	 * (/DE/about/) redirects to it. Only the folder is compared and replaced;
	 * the rest of the address goes back exactly as it was written.
	 */
	public function folder_case_redirect(): string {
		$slug = LanguageUrl::slug_of( LanguageUrl::requested_locale() );
		if ( '' === $slug ) {
			return '';
		}

		$home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$written   = (string) substr( $this->requested_uri, strlen( $home_path ) + 1, strlen( $slug ) );
		if ( $written === $slug || strtolower( $written ) !== $slug ) {
			return '';
		}

		$home = wp_parse_url( home_url() );

		return ( $home['scheme'] ?? 'https' ) . '://' . ( $home['host'] ?? '' )
			. ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' )
			. $home_path . '/' . $slug . substr( $this->requested_uri, strlen( $home_path ) + 1 + strlen( $slug ) );
	}

	/**
	 * A translated address has one written form: an old address, another
	 * case or encoding of it, or the source path of a page that has a
	 * translated address in this language all redirect to it.
	 */
	public function address_redirect(): string {
		$locale = LanguageUrl::requested_locale();
		$slug   = LanguageUrl::slug_of( $locale );
		if ( '' === $slug || ! ( TranslatedAddresses::enabled() || TranslatedAddresses::returned() ) ) {
			return '';
		}

		$question = strpos( $this->requested_uri, '?' );
		$path     = false === $question ? $this->requested_uri : substr( $this->requested_uri, 0, $question );
		$query    = false === $question ? '' : substr( $this->requested_uri, $question );
		$home     = wp_parse_url( home_url() );
		$prefix   = untrailingslashit( (string) ( $home['path'] ?? '' ) ) . '/' . $slug;
		$origin   = ( $home['scheme'] ?? 'https' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' );

		if ( '' !== $this->canonical ) {
			$written = (string) substr( $path, strlen( $prefix ) );

			return 'redirect' === $this->address || untrailingslashit( $written ) !== untrailingslashit( $this->canonical )
				? $origin . $prefix . $this->canonical . $query
				: '';
		}

		if ( ! TranslatedAddresses::enabled() || ! is_singular() || is_preview() || '' === TranslatedAddresses::path_of( (int) get_queried_object_id(), $locale ) ) {
			return '';
		}

		$target = LanguageUrl::localize( $this->requested_url(), $locale, (int) get_queried_object_id() );

		return $target === $this->requested_url() ? '' : $target;
	}

	public function redirect_lang_parameter(): void {
		$target = $this->lang_parameter_redirect();
		if ( '' === $target ) {
			$target = $this->folder_case_redirect();
		}
		if ( '' === $target ) {
			$target = $this->address_redirect();
		}
		if ( '' === $target ) {
			return;
		}

		wp_safe_redirect( $target, 301 );
		exit;
	}

	public function keep_language_on_page_redirect( $redirect_url ) {
		$locale = LanguageUrl::requested_locale();
		if ( ! is_string( $redirect_url ) || '' === $redirect_url || '' === $locale || is_admin()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $redirect_url;
		}

		$method = strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) );
		if ( ! in_array( $method, [ 'GET', 'HEAD' ], true ) ) {
			return $redirect_url;
		}

		$target    = wp_parse_url( $redirect_url );
		$requested = wp_parse_url( $this->requested_url() );
		if ( ! is_array( $target ) || ! is_array( $requested ) ) {
			return $redirect_url;
		}

		$default_port = 'https' === strtolower( (string) ( $requested['scheme'] ?? '' ) ) ? 443 : 80;
		if ( empty( $target['host'] ) || isset( $target['user'] ) || isset( $target['pass'] )
			|| strtolower( (string) ( $target['host'] ?? '' ) ) !== strtolower( (string) ( $requested['host'] ?? '' ) )
			|| strtolower( (string) ( $target['scheme'] ?? '' ) ) !== strtolower( (string) ( $requested['scheme'] ?? '' ) )
			|| ( $target['port'] ?? $default_port ) !== ( $requested['port'] ?? $default_port ) ) {
			return $redirect_url;
		}

		$path   = (string) ( $target['path'] ?? '/' );
		$source = LanguageUrl::split_path( (string) ( $requested['path'] ?? '/' ) );
		if ( '' !== LanguageUrl::split_path( $path )['locale']
			|| untrailingslashit( $path ) !== untrailingslashit( $source['path'] ) ) {
			return $redirect_url;
		}

		$separator = strcspn( $redirect_url, '?#' );
		$localized = LanguageUrl::localize( substr( $redirect_url, 0, $separator ), $locale ) . substr( $redirect_url, $separator );

		return $localized === $this->requested_url() ? $redirect_url : $localized;
	}

	/**
	 * WordPress compares the page it resolved with the address it believes was
	 * asked for, which no longer carries the folder; its redirect is put back
	 * into the requested language.
	 */
	public function keep_language_on_canonical_redirect( $redirect_url ) {
		$locale = LanguageUrl::requested_locale();
		if ( ! is_string( $redirect_url ) || '' === $redirect_url || '' === $locale ) {
			return $redirect_url;
		}

		$localized = LanguageUrl::localize( $redirect_url, $locale );

		return $localized === $this->requested_url() ? false : $localized;
	}
}
