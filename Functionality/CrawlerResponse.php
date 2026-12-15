<?php

namespace TranslateWP\Functionality;

use TranslateWP\Components\Audience;
use TranslateWP\Components\CrawlerDetection;
use TranslateWP\Components\CrawlerOutcomes;
use TranslateWP\Components\CrawlerTranslation;
use TranslateWP\Components\DemandReads;
use TranslateWP\Components\LanguageUrl;
use TranslateWP\Components\PageExclusion;
use TranslateWP\Components\PageLinks;
use TranslateWP\Components\PageTextTranslator;
use TranslateWP\Components\ProEligibility;
use TranslateWP\Components\RequestedPage;
use TranslateWP\Components\TranslationStore;

/**
 * What a crawler receives at a translated address. People get the page and
 * the browser runtime translates it; a crawler gets one of two finished
 * pages instead, and never the runtime:
 *
 * - the translation, when every text of the page has one or only a few
 *   have not (at most MAX_MISSING_SHARE of the text, at most
 *   MAX_MISSING_NODES texts, the main heading translated); the few texts
 *   without a translation stay as written, or
 * - the original page with a canonical to its source address and a
 *   Retry-After, when more is missing.
 */
class CrawlerResponse {

	public const RETRY_AFTER_SECONDS = 600;

	public const MAX_MISSING_SHARE = 0.05;
	public const MAX_MISSING_NODES = 8;

	public const RULE_COMPLETE  = 'complete';
	public const RULE_TOLERATED = 'tolerated';
	public const RULE_HEADING   = 'heading';
	public const RULE_NODES     = 'nodes';
	public const RULE_SHARE     = 'share';

	private static ?bool $applies = null;

	/**
	 * Headers this response sent, by name.
	 *
	 * @var array<string,string>
	 */
	private static array $sent_headers = [];

	public function __construct( $plugin_name, $plugin_version ) {
		unset( $plugin_name, $plugin_version );

		// After the routing redirects of priority 0, before any template output.
		add_action( 'template_redirect', [ $this, 'start' ], 1 );
	}

	/** Whether this request is a crawler asking for a page in a translation language. */
	public static function is_active(): bool {
		if ( null === self::$applies ) {
			$method        = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
			self::$applies = '' !== LanguageUrl::requested_locale()
				&& in_array( $method, [ 'GET', 'HEAD' ], true )
				&& CrawlerDetection::is_crawler_request()
				&& ! PageExclusion::is_current_page_excluded()
				&& Audience::allows_current_user();
		}

		return self::$applies;
	}

	public function applies(): bool {
		return self::is_active();
	}

	/** Forgets the verdict and the headers of the last request. For tests. */
	public static function reset(): void {
		self::$applies      = null;
		self::$sent_headers = [];
	}

	/**
	 * The headers this response sent, by name.
	 *
	 * @return array<string,string>
	 */
	public static function sent_headers(): array {
		return self::$sent_headers;
	}

	public function start(): void {
		if ( self::is_active() ) {
			ob_start( [ $this, 'render' ] );
		}
	}

	/** The finished page for the crawler, from the page WordPress rendered. */
	public function render( string $html ): string {
		$html    = PageLinks::localize( $html );
		$locale  = LanguageUrl::requested_locale();
		[ 'post_id' => $post_id, 'source' => $source, 'listing' => $listing ] = self::requested_page();

		$map = self::page_map( $post_id, $source, $locale, $listing );
		if ( $map ) {
			$translated = self::translate_page( $html, $map );
			$rule  = self::coverage_rule( $translated );
			$texts = $listing ? [] : static fn (): array => CrawlerTranslation::read_texts( $post_id, $translated['missing_texts'] );
			$kept  = in_array( $rule, [ self::RULE_COMPLETE, self::RULE_TOLERATED ], true );
			CrawlerOutcomes::record( $kept, $source, $locale, $translated['missing'], $texts, $rule );
			if ( $kept ) {
				return $translated['html'];
			}
		} else {
			CrawlerOutcomes::record( false, $source, $locale );
		}

		if ( ! $listing && $post_id > 0 ) {
			DemandReads::note( $post_id );
		}

		return $this->original_page( $html, $source );
	}

	/**
	 * The page being served: its post id, source address and whether it is a listing.
	 *
	 * @return array{post_id: int, source: string, listing: bool}
	 */
	public static function requested_page(): array {
		$is_404 = function_exists( 'is_404' ) && is_404();
		// A listing's queried object is a term or a post type, whose id is no post's.
		$listing = ! $is_404 && RequestedPage::is_listing();

		return [
			'post_id' => $is_404 ? Indexer::NOT_FOUND_OBJECT_ID : ( $listing ? 0 : (int) get_queried_object_id() ),
			'source'  => $is_404 ? home_url( '/' . Indexer::NOT_FOUND_PATH . '/' ) : RequestedPage::source_address(),
			'listing' => $listing,
		];
	}

	/** PageTextTranslator::translate() with the attributes and head tags the site's plan translates. */
	public static function translate_page( string $html, array $map ): array {
		// Alt text and the description tags are Pro translations; a Terrestrial page keeps them as written.
		$pro        = ProEligibility::unlocks_pro_features();
		$attributes = $pro
			? PageTextTranslator::TRANSLATED_ATTRIBUTES
			: array_values( array_diff( PageTextTranslator::TRANSLATED_ATTRIBUTES, [ 'alt' ] ) );
		$meta       = $pro ? PageTextTranslator::TRANSLATED_META : [ 'og:title', 'twitter:title' ];

		return PageTextTranslator::translate( $html, $map, $attributes, $meta );
	}

	/**
	 * Every translation a page in a language can be served with: the page's read
	 * segments from the service's cache, the site's header and footer included,
	 * whatever of them it holds; what the page's own store holds fills in what is
	 * left; then what the site's other pages already have translated.
	 */
	public static function page_map( int $post_id, string $source, string $locale, bool $listing, ?callable $lookup = null ): array {
		$own = $listing ? CrawlerTranslation::NO_PAGE_MAP : CrawlerTranslation::lookup( $post_id, $locale, $lookup );
		$map = $own['map'];
		if ( ! $own['complete'] ) {
			TranslationStore::resolve_pending( $source, $post_id, $locale );
			if ( 0 === TranslationStore::pending_count( $source, $locale, $post_id ) ) {
				$map += TranslationStore::for_url( $source, $locale, $post_id );
			}
		} else {
			// The head the SEO plugin prints now (title, description) can differ
			// from the one last read; what visitors reported since is in the store.
			$map += TranslationStore::for_url( $source, $locale, $post_id );
		}

		return $map + CrawlerTranslation::shared_map( $locale );
	}

	/**
	 * Which rule decides whether a page is served translated: complete when
	 * nothing is missing, tolerated when only a few texts are, otherwise the
	 * first of heading, nodes and share that the page breaks. A page with no
	 * translated text at all breaks none of them and is not served.
	 *
	 * @param array $translated The result of PageTextTranslator::translate().
	 */
	public static function coverage_rule( array $translated ): string {
		if ( $translated['translated'] < 1 ) {
			return '';
		}
		if ( 0 === $translated['missing'] ) {
			return self::RULE_COMPLETE;
		}
		if ( ! empty( $translated['heading_missing'] ) ) {
			return self::RULE_HEADING;
		}
		if ( $translated['missing'] > self::MAX_MISSING_NODES ) {
			return self::RULE_NODES;
		}
		if ( $translated['characters'] > 0 && $translated['missing_characters'] / $translated['characters'] > self::MAX_MISSING_SHARE ) {
			return self::RULE_SHARE;
		}

		return self::RULE_TOLERATED;
	}

	/**
	 * The page as written, saying so: its canonical is the source address,
	 * its language is the default one, and the crawler is asked to come back.
	 */
	private function original_page( string $html, string $source ): string {
		$this->send_header( 'Retry-After', (string) (int) apply_filters( 'translatewp_crawler_retry_after', self::RETRY_AFTER_SECONDS ) );

		$canonical = '<link rel="canonical" href="' . esc_url( $source ) . '" />';
		$html      = (string) preg_replace( '/<link\b[^>]*\brel=["\']canonical["\'][^>]*>\s*/i', '', $html );
		$html      = false !== stripos( $html, '</head>' )
			? (string) preg_replace( '/<\/head>/i', $canonical . "\n</head>", $html, 1 )
			: $canonical . $html;

		$default = LanguageUrl::default_locale();
		if ( '' !== $default ) {
			$html = (string) preg_replace(
				'/(<html\b[^>]*\blang=)(["\'])[^"\']*\2/i',
				'${1}${2}' . esc_attr( $default ) . '${2}',
				$html,
				1
			);
		}

		return $html;
	}

	private function send_header( string $name, string $value ): void {
		self::$sent_headers[ $name ] = $value;
		if ( ! headers_sent() ) {
			header( $name . ': ' . $value );
		}
	}
}
