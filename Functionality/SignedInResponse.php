<?php

namespace TranslateWP\Functionality;

use TranslateWP\Components\Audience;
use TranslateWP\Components\CrawlerTranslation;
use TranslateWP\Components\LanguageUrl;
use TranslateWP\Components\PageExclusion;
use TranslateWP\Components\PersonalRequest;
use TranslateWP\Components\TranslationStore;

/**
 * A signed-in person's ordinary page in a translation language, translated on
 * the site from the translations it already stores. Nothing is looked up or
 * sent: a text the site has no translation for stays as written.
 */
class SignedInResponse {

	public const EDIT_MODE_PARAM = 'twp-edit';

	private static ?bool $serves = null;

	private static ?bool $applies = null;

	/**
	 * Part of the response already left the buffer, so its end is not the whole page.
	 *
	 * @var bool
	 */
	private bool $streamed = false;

	/**
	 * The response headers so far; headers_list() unless a test sets it.
	 *
	 * @var callable|null
	 */
	public static $headers = null;

	public function __construct( $plugin_name, $plugin_version ) {
		unset( $plugin_name, $plugin_version );

		// Last, so the buffer opens after every other plugin's and closes first.
		add_action( 'template_redirect', [ $this, 'start' ], PHP_INT_MAX );
	}

	/** Whether the site translates this signed-in person's ordinary pages, so a language switch loads the page again. */
	public static function serves_user(): bool {
		if ( null === self::$serves ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the parameter only keeps the page as written for the editor.
			$editing      = isset( $_GET[ self::EDIT_MODE_PARAM ] );
			self::$serves = is_user_logged_in()
				&& ! $editing
				&& ! ( function_exists( 'is_preview' ) && is_preview() )
				&& ! ( function_exists( 'is_customize_preview' ) && is_customize_preview() )
				&& ! PersonalRequest::shop_screen()
				&& ! PageExclusion::is_current_page_excluded()
				&& Audience::allows_current_user();
		}

		return self::$serves;
	}

	public static function is_active(): bool {
		if ( null === self::$applies ) {
			$method        = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
			self::$applies = '' !== LanguageUrl::requested_locale()
				&& in_array( $method, [ 'GET', 'HEAD' ], true )
				&& ! self::other_response()
				&& self::serves_user();
		}

		return self::$applies;
	}

	/**
	 * The page's stored text pairs for the editor on a translated address opened
	 * with the edit parameter, which the site serves as written; [] elsewhere.
	 *
	 * @return array<string,string>
	 */
	public static function editor_texts(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the parameter only keeps the page as written for the editor.
		$locale = isset( $_GET[ self::EDIT_MODE_PARAM ] ) ? LanguageUrl::requested_locale() : '';
		if ( '' === $locale || ! is_user_logged_in() || PersonalRequest::shop_screen() || PageExclusion::is_current_page_excluded() ) {
			return [];
		}
		$page = CrawlerResponse::requested_page();

		return self::local_map( $page['post_id'], $page['source'], $locale, $page['listing'] );
	}

	/** Forgets the verdicts of the last request. For tests. */
	public static function reset(): void {
		self::$serves  = null;
		self::$applies = null;
	}

	public function start(): void {
		if ( self::is_active() ) {
			$this->streamed = false;
			ob_start( [ $this, 'filter' ] );
		}
	}

	/**
	 * The output handler. Only a whole HTML page that reaches the end of the
	 * buffer is translated: cleaned output is dropped, flushed output passes as
	 * it came and leaves the rest untranslated, and so does anything not a page.
	 */
	public function filter( string $chunk, int $phase ): string {
		if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
			return '';
		}
		if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
			$this->streamed = true;

			return $chunk;
		}
		if ( $this->streamed || ! self::is_document( $chunk ) || ! self::html_response() ) {
			return $chunk;
		}

		return $this->render( $chunk );
	}

	public function render( string $html ): string {
		try {
			$page = CrawlerResponse::requested_page();
			$map  = self::local_map( $page['post_id'], $page['source'], LanguageUrl::requested_locale(), $page['listing'] );
			if ( ! $map ) {
				return $html;
			}
			$marked = (string) preg_replace( '/<div\s+id=(["\'])wpadminbar\1/i', '$0 translate="no"', $html, 1 );

			return (string) CrawlerResponse::translate_page( $marked, $map )['html'];
		} catch ( \Throwable $error ) {
			return $html;
		}
	}

	/** What the site already holds for the page in the language: its looked-up map, its store and the shared texts. */
	public static function local_map( int $post_id, string $source, string $locale, bool $listing ): array {
		$own = $listing ? [] : CrawlerTranslation::cached( $post_id, $locale );

		return $own + TranslationStore::for_url( $source, $locale, $post_id ) + CrawlerTranslation::shared_map( $locale );
	}

	private static function other_response(): bool {
		return ( function_exists( 'is_admin' ) && is_admin() )
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			|| ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
			|| ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() )
			|| ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() )
			|| ( function_exists( 'is_feed' ) && is_feed() )
			|| ( function_exists( 'is_robots' ) && is_robots() )
			|| ( function_exists( 'is_favicon' ) && is_favicon() )
			|| ( function_exists( 'is_trackback' ) && is_trackback() )
			|| ( function_exists( 'is_embed' ) && is_embed() );
	}

	private static function is_document( string $html ): bool {
		return 1 === preg_match( '/^\s*(?:<!doctype\s+html|<html[\s>])/i', $html ) && false !== stripos( $html, '</html>' );
	}

	/** Whether the response, as its headers stand when it ends, is an HTML page and no download. */
	private static function html_response(): bool {
		$type = (string) ini_get( 'default_mimetype' );
		foreach ( null !== self::$headers ? (array) call_user_func( self::$headers ) : headers_list() as $header ) {
			[ $name, $value ] = array_map( 'trim', explode( ':', (string) $header, 2 ) + [ '', '' ] );
			if ( 0 === strcasecmp( $name, 'content-disposition' ) && false !== stripos( $value, 'attachment' ) ) {
				return false;
			}
			if ( 0 === strcasecmp( $name, 'content-type' ) ) {
				$type = $value;
			}
		}

		return 0 === stripos( $type, 'text/html' );
	}
}
