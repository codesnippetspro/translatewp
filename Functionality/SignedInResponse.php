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

	private static ?bool $applies = null;

	private string $buffer = '';

	public function __construct( $plugin_name, $plugin_version ) {
		unset( $plugin_name, $plugin_version );

		// Last, so the buffer opens after every other plugin's and closes first.
		add_action( 'template_redirect', [ $this, 'start' ], PHP_INT_MAX );
	}

	public static function is_active(): bool {
		if ( null === self::$applies ) {
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the parameter only keeps the page as written for the editor.
			$editing       = isset( $_GET[ self::EDIT_MODE_PARAM ] );
			self::$applies = is_user_logged_in()
				&& '' !== LanguageUrl::requested_locale()
				&& in_array( $method, [ 'GET', 'HEAD' ], true )
				&& ! $editing
				&& ! ( function_exists( 'is_preview' ) && is_preview() )
				&& ! ( function_exists( 'is_customize_preview' ) && is_customize_preview() )
				&& ! PersonalRequest::shop_screen()
				&& ! CrawlerResponse::is_active()
				&& ! PageExclusion::is_current_page_excluded()
				&& Audience::allows_current_user();
		}

		return self::$applies;
	}

	/** Forgets the verdict of the last request. For tests. */
	public static function reset(): void {
		self::$applies = null;
	}

	public function start(): void {
		if ( self::is_active() ) {
			$this->buffer = '';
			ob_start( [ $this, 'collect' ] );
		}
	}

	/** The output handler: holds the page until its end, then translates it whole. */
	public function collect( string $chunk, int $phase ): string {
		if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
			$this->buffer = '';
		}
		$this->buffer .= $chunk;
		if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
			return '';
		}

		$html         = $this->buffer;
		$this->buffer = '';

		return $this->render( $html );
	}

	public function render( string $html ): string {
		try {
			$page = CrawlerResponse::requested_page();
			$map  = self::local_map( $page['post_id'], $page['source'], LanguageUrl::requested_locale(), $page['listing'] );
			if ( ! $map ) {
				return $html;
			}
			$html = (string) preg_replace( '/<div\s+id=(["\'])wpadminbar\1/i', '$0 translate="no"', $html, 1 );

			return (string) CrawlerResponse::translate_page( $html, $map )['html'];
		} catch ( \Throwable $error ) {
			return $html;
		}
	}

	/** What the site already holds for the page in the language: its looked-up map, its store and the shared texts. */
	public static function local_map( int $post_id, string $source, string $locale, bool $listing ): array {
		$own = $listing ? [] : CrawlerTranslation::cached( $post_id, $locale );

		return $own + TranslationStore::for_url( $source, $locale, $post_id ) + CrawlerTranslation::shared_map( $locale );
	}
}
