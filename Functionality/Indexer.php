<?php

namespace TranslateWP\Functionality;

use TranslateWP\Components\AfterResponse;
use TranslateWP\Components\DemandReads;
use TranslateWP\Components\PlainText;
use TranslateWP\Components\PageExclusion;
use TranslateWP\Components\PageCachePurge;
use TranslateWP\Components\DebouncedTask;
use TranslateWP\Components\EngineSwitch;
use TranslateWP\Components\EngineWake;
use TranslateWP\Components\FillCursor;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\LinkLocalizer;
use TranslateWP\Components\TranslationStore;
use TranslateWP\Components\LoopbackKick;
use TranslateWP\Components\SiteConnection;
use TranslateWP\Components\SiteRequests;
use TranslateWP\Components\Sites;
use TranslateWP\Components\TranslationContext;
use TranslateWP\Components\TranslationFingerprint;
use TranslateWP\Components\TranslationProRetry;
use TranslateWP\Components\TranslationProviderFailure;
use TranslateWP\Components\TranslationProxyDedupe;
use TranslateWP\Components\TranslationProxySettings;
use TranslateWP\Components\TranslationReadiness;
use TranslateWP\Components\TranslationUrl;

/**
 * Warm-up indexer: enumerates public content into the index queue and
 * drains the push stage on WP-Cron. Extraction itself happens in the admin
 * browser with the production DOM extractor (fingerprint parity); this class
 * never parses DOM.
 */
class Indexer {
	public const JOB_POLL_CURSOR_OPTION = 'translatewp_job_poll_cursor';
	// Jobs whose outcome one status call reads.
	public const JOB_STATUS_BATCH = 200;
	private const TERMINAL_JOB_OUTCOMES = [ 'done', 'cancelled', 'failed', 'expired', 'unknown', 'deferred' ];


	public const DRAIN_HOOK = 'translatewp_index_queue_drain';
	public const FRONT_PAGE_READ_HOOK = 'translatewp_front_page_read';
	public const FRONT_PAGE_READ_PENDING_OPTION = 'translatewp_front_page_read_pending';

	public const BATCH_SIZE = 10;
	public const TICK_BUDGET_SECONDS = 20;
	public const RESCHEDULE_DELAY_SECONDS = 60;
	private const MISS_OBJECT_TYPE        = 'miss';

	public const SCHEDULED_LATE_INTERVALS = 2;
	public const LAST_DRAIN_STALE_SECONDS = 600;

	public const INLINE_BUDGET_SECONDS = 2.5;
	public const INLINE_MAX_CONCURRENT = 2;
	public const INLINE_SLOT_TTL_SECONDS = 30;
	public const INLINE_SLOT_TRANSIENT = 'translatewp_inline_drain_slots';

	public const PRIORITY_PINNED  = 0;
	public const PRIORITY_DEFAULT = 100;
	public const PRIORITY_FILL    = 1000;

	public const NOT_FOUND_OBJECT_TYPE = 'not_found';
	public const NOT_FOUND_OBJECT_ID   = -1;
	// An address no page answers, so the site serves its own 404 page there.
	public const NOT_FOUND_PATH = 'translatewp-page-not-found';
	// The home page is read and translated first, behind only a pinned page.
	public const PRIORITY_HOME    = 50;
	public const BACKGROUND_PURPOSE = 'background_refresh';
	public const SPINE_PURPOSE      = 'spine';
	public const FILL_PURPOSE       = 'fill';
	public const ENGINE_READ_PURPOSES = [ self::BACKGROUND_PURPOSE, self::FILL_PURPOSE ];
	private const SPINE_FRONT_PRIORITY = -10000;
	private const SPINE_CATALOG_MAX    = 200;
	private const LANE_REFUSED_CODE    = 'background_not_enabled';
	private const PINS_OPTION = 'translatewp_index_priority_pins';
	private const REPORTED_OPTION = 'translatewp_index_reported_languages';
	public const FIRST_PASS_OPTION = 'translatewp_first_pass_done_at';
	private const LAST_DRAIN_OPTION = 'translatewp_index_last_drain';
	private const JOB_POST_TIMEOUT_SECONDS = 30;
	private const CANCEL_TIMEOUT_SECONDS   = 2;
	private const SLOW_JOB_REASON          = 'deadline_after_job';
	public const SERVICE_DEFERRAL_CODE     = 'background_deferred';
	// The service holds work on the site's own provider key while the key cannot be used.
	public const OWN_KEY_HOLD_CODES        = [ 'byok_invalid_key', 'byok_model_unavailable', 'byok_rate_limited', 'byok_daily_limit' ];
	public const OWN_KEY_RATE_LIMITED      = 'byok_rate_limited';
	private const HOLD_MIN_SECONDS         = 60;
	private const HOLD_MAX_SECONDS         = 90000;
	private const HOLD_DEFAULT_SECONDS     = 3600;
	// Waits the service gives for one page: its row is held, the rest of the work goes on.
	private const PAGE_HOLD_REASONS        = [ 'allowance_hold' ];
	private const FALLBACK_LINK_CAP = 50;
	private const TITLE_CONTEXT_KEY = 'seo:title';
	private const TITLE_MARKER       = '⟪item_0001⟫';

	private IndexQueue $queue;

	/**
	 * Monotonic clock, injectable for budget tests.
	 *
	 * @var callable(): float
	 */
	private $clock;

	public function __construct( $plugin_name = '', $plugin_version = '', ?IndexQueue $queue = null, ?callable $clock = null, bool $register_hooks = true ) {
		unset( $plugin_name, $plugin_version );

		$this->queue = $queue ?? new IndexQueue();
		$this->clock = $clock ?? static function (): float {
			return microtime( true );
		};

		if ( ! $register_hooks ) {
			return;
		}

		add_action( 'init', [ IndexQueue::class, 'register_post_type' ], 5 );
		// The hook is run without arguments by cron and with an empty string by a plain do_action: neither is a budget.
		add_action( self::DRAIN_HOOK, [ $this, 'drain_tick' ], 10, 0 );
		add_action( 'translatewp_languages_saved', [ $this, 'on_languages_saved' ] );
		add_action( 'update_option_page_on_front', [ $this, 'watch_front_page_options' ] );
		add_action( 'update_option_show_on_front', [ $this, 'watch_front_page_options' ] );
		add_action( 'update_option_page_for_posts', [ $this, 'watch_front_page_options' ] );
		add_action( self::FRONT_PAGE_READ_HOOK, [ $this, 'queue_front_page_read' ] );
		EngineWake::register();
	}

	/** Read these options after all Reading settings updates finish. */
	public function watch_front_page_options(): void {
		self::schedule_front_page_read();
	}

	public static function schedule_front_page_read(): void {
		update_option( self::FRONT_PAGE_READ_PENDING_OPTION, 1, false );
		DebouncedTask::schedule( self::FRONT_PAGE_READ_HOOK );
	}

	public static function reschedule_pending_front_page_read(): void {
		if ( get_option( self::FRONT_PAGE_READ_PENDING_OPTION ) ) {
			self::schedule_front_page_read();
		}
	}

	/** With $only_post_id, only that page, and only if it is the front or posts page. */
	public function queue_front_page_read( int $only_post_id = 0 ): int {
		if ( 0 === $only_post_id ) {
			delete_option( self::FRONT_PAGE_READ_PENDING_OPTION );
		}
		if ( ! SiteConnection::is_connected() || ! TranslationProxySettings::active_lookup_languages() ) {
			return 0;
		}

		$pins = get_option( self::PINS_OPTION, [] );
		$pins = is_array( $pins ) ? array_map( 'intval', $pins ) : [];
		$rows = [];
		foreach ( $this->home_page_ids() as $post_id ) {
			if ( $only_post_id > 0 && $only_post_id !== $post_id ) {
				continue;
			}

			$post_type = 'home';
			if ( $post_id > 0 ) {
				$post_type = (string) get_post_type( $post_id );
				if ( 'publish' !== get_post_status( $post_id ) || ! in_array( $post_type, $this->indexable_post_types(), true ) || PageExclusion::is_excluded( $post_id ) ) {
					continue;
				}
			}

			if ( $this->queue->has_read_row( $post_type, $post_id ) ) {
				continue;
			}

			$row = $this->read_row( $post_id, $post_type, $pins );
			if ( null !== $row ) {
				$rows[] = $row;
			}
		}

		return $rows ? $this->queue->enqueue_read( $rows ) : 0;
	}

	/** One page's read row as the queue takes it, null when its address is no page address. */
	private function read_row( int $post_id, string $post_type, array $pins ): ?array {
		$url = self::object_url( $post_id, $post_type );
		if ( ! is_string( $url ) || '' === $url || ! TranslationUrl::is_indexable_url( $url ) ) {
			return null;
		}

		$priority = $this->base_priority( $post_id, $post_type, $pins );
		$priority = (int) apply_filters( 'translatewp/indexer_priority', $priority, $post_id, $post_type );

		return [
			'object_type' => $post_type,
			'object_id'   => $post_id,
			'url'         => $url,
			'page_title'  => self::object_title( $post_id, $post_type ),
			'language'    => IndexQueue::READ_LANGUAGE,
			'priority'    => $priority,
		];
	}

	/**
	 * Languages chosen post-connect: enumerate and enqueue.
	 *
	 * @param mixed $languages Active locales just synced to the API.
	 */
	public function on_languages_saved( $languages ): void {
		if ( ! is_array( $languages ) || ! $languages ) {
			return;
		}

		$languages = array_map( 'strval', $languages );
		$spine     = self::spine_fast_lane();
		if ( $spine ) {
			$languages = array_values( array_intersect( TranslationProxySettings::active_lookup_languages( false ), $languages ) );
		}
		if ( $this->start_translation( $languages, false, $spine ) > 0 ) {
			EngineWake::request();
		}
	}

	public static function spine_fast_lane(): bool {
		return DemandReads::enabled();
	}

	/**
	 * Queue every spine page for reading, one row per page with no
	 * language. The admin tab extracts them; nothing is sent to the service.
	 */
	public function enqueue_read_rows(): int {
		$pins = get_option( self::PINS_OPTION, [] );
		$pins = is_array( $pins ) ? array_map( 'intval', $pins ) : [];
		$rows = [];

		foreach ( $this->enumerate_objects() as $post_id => $post_type ) {
			$row = $this->read_row( (int) $post_id, (string) $post_type, $pins );
			if ( null !== $row ) {
				$rows[] = $row;
			}
		}

		return $rows ? $this->queue->enqueue_read( $rows ) : 0;
	}

	/** Queue only the pages saved since they were read for a fresh reading. */
	public function reread_changed(): int {
		return $this->queue->reread_changed();
	}

	/**
	 * Translation starts from what was read. Every read page is
	 * fanned out into one push row per target language, each item carrying
	 * the fingerprint for that language, and the drain is kicked. A page and
	 * language that already hold a live row are left alone unless $force is
	 * set (a fresh read of the site). A site with nothing read yet falls back
	 * to the per-language extraction.
	 */
	public function start_translation( ?array $languages = null, bool $force = false, bool $prioritize_spine = false ): int {
		$languages = $this->target_languages( $languages );
		if ( ! $languages ) {
			return 0;
		}

		$read_rows = $this->queue->read_rows();
		if ( ! $read_rows ) {
			return $this->enqueue_for_languages( $languages );
		}

		$spine = $prioritize_spine ? $this->spine_objects( self::indexable_post_types(), false ) : [];
		$queued = $this->fan_out_read_rows( $read_rows, $languages, $force, null, $spine );
		\TranslateWP\Components\ActionLog::record( sprintf( '%s queued %d page translations for %s', $force ? 'Forced retranslation' : 'Translation run', $queued, implode( ', ', $languages ) ) );

		\TranslateWP\Components\TranslationProxyRateLimit::seed_completed_languages( Sites::registered_id() );
		$reported = get_option( self::REPORTED_OPTION, [] );
		$reported = is_array( $reported ) ? $reported : [];
		update_option( self::REPORTED_OPTION, array_values( array_diff( $reported, $languages ) ) );

		if ( $queued > 0 ) {
			self::schedule_drain();
			LoopbackKick::fire();
		}

		return $queued;
	}

	/**
	 * Copy read pages into one push row per target language, each item carrying
	 * that language's fingerprint. A page and language that already hold a live
	 * row are left alone unless $force is set. Returns the rows queued.
	 */
	private function fan_out_read_rows( array $read_rows, array $languages, bool $force, ?string $purpose = null, array $spine = [] ): int {
		$source_lang = TranslationProxySettings::default_locale();
		$queued      = 0;

		foreach ( $languages as $language_index => $language ) {
			$ai_settings = TranslationProxySettings::ai_settings( $language );

			foreach ( $read_rows as $read_row ) {
				if ( ! $force && $this->queue->has_live_row( $read_row['object_type'], $read_row['object_id'], $language ) ) {
					continue;
				}

				$row = $this->push_row( $read_row, (string) $language, (int) $language_index, $purpose, $spine, $source_lang, $ai_settings );
				if ( null !== $row && false !== $this->queue->enqueue_push( $row ) ) {
					$queued++;
				}
			}
		}

		return $queued;
	}

	public function push_rows_for( array $pages, ?string $purpose ): array {
		$source_lang = TranslationProxySettings::default_locale();
		$ai_settings = [];
		$rows        = [];
		foreach ( $pages as [ $read_row, $languages ] ) {
			foreach ( array_values( $languages ) as $language_index => $language ) {
				$ai_settings[ $language ] ??= TranslationProxySettings::ai_settings( (string) $language );
				$row = $this->push_row( $read_row, (string) $language, $language_index, $purpose, [], $source_lang, $ai_settings[ $language ] );
				if ( null !== $row ) {
					$rows[] = $row;
				}
			}
		}

		return $rows;
	}

	private function push_row( array $read_row, string $language, int $language_index, ?string $purpose, array $spine, string $source_lang, array $ai_settings ): ?array {
		$items = $this->stamp_hashes( $language, $read_row['items'], $source_lang, $ai_settings );
		if ( ! $items ) {
			return null;
		}

		$object_id = $read_row['object_id'];
		$is_spine  = isset( $spine[ $object_id ] ) && $spine[ $object_id ] === $read_row['object_type'];
		$priority  = self::FILL_PURPOSE === $purpose ? self::PRIORITY_FILL : $read_row['priority'];
		if ( $is_spine ) {
			$offset   = $object_id === $this->front_page_id() ? 0 : 1;
			$priority = self::SPINE_FRONT_PRIORITY + ( 2 * $language_index ) + $offset;
		}

		return [
			'object_type' => $read_row['object_type'],
			'object_id'   => $read_row['object_id'],
			'url'         => $read_row['url'],
			'page_title'  => $read_row['page_title'],
			'language'    => $language,
			'priority'    => $priority,
			'payload'     => (string) wp_json_encode( $items ),
			'purpose'     => $is_spine ? self::SPINE_PURPOSE : (string) $purpose,
		];
	}

	/**
	 * What the work the site makes for itself is for: refilling and repairing
	 * pages nobody asked for is background work whenever the demand engine is
	 * on, and carries the purpose to every drain that sends it. Work somebody
	 * asked for carries none. The engine reads that work, and pages an admin
	 * sent back to be read.
	 */
	public static function engine_read_purposes(): array {
		return array_merge( FillCursor::on() ? self::ENGINE_READ_PURPOSES : [ self::BACKGROUND_PURPOSE ], [ IndexQueue::OPERATOR_READ ] );
	}

	public static function automatic_purpose(): string {
		return DemandReads::enabled() ? self::BACKGROUND_PURPOSE : '';
	}

	/**
	 * Copies one finished read page into a push row for each target language that has none. True when every language has one.
	 * A purpose is kept on the rows made here, so whoever drains them sends them as that kind of work.
	 */
	public function fan_out_page( string $object_type, int $object_id, ?string $purpose = null ): bool {
		$read_row = $this->queue->finished_read_row( $object_type, $object_id );
		if ( null === $read_row ) {
			return false;
		}

		$languages = self::target_languages( null );
		if ( $languages && $this->fan_out_read_rows( [ $read_row ], $languages, false, $purpose ) > 0 ) {
			self::schedule_drain();
		}

		return ! $this->fan_out_missing( $object_type, $object_id );
	}

	/** Whether a finished read page still lacks a push row for some target language. */
	public function fan_out_missing( string $object_type, int $object_id ): bool {
		foreach ( self::target_languages( null ) as $language ) {
			if ( ! $this->queue->has_live_row( $object_type, $object_id, $language ) ) {
				return true;
			}
		}

		return false;
	}

	/** The target languages to translate into: the given or active ones, minus the source. */
	public static function target_languages( ?array $languages ): array {
		$languages = $languages ?? TranslationProxySettings::active_lookup_languages();
		$languages = array_values( array_unique( array_filter( array_map( 'trim', array_map( 'strval', $languages ) ) ) ) );
		$default   = TranslationProxySettings::default_locale();
		if ( '' !== $default && 'auto' !== $default ) {
			$languages = array_values(
				array_filter(
					$languages,
					static function ( string $language ) use ( $default ): bool {
						return $language !== $default;
					}
				)
			);
		}

		return $languages;
	}

	/** One drain batch now, for the loopback kick; nothing when a batch is already running. */
	public function drain_now(): array {
		$result = [
			'ran' => false,
			'processed' => 0,
			'failed' => 0,
			'released' => 0,
		];
		$ran    = LoopbackKick::run_locked(
			function () use ( &$result ): void {
				$result = $this->drain_tick() + [ 'ran' => true ];
			}
		);
		$result['ran'] = $ran;
		if ( $ran && $result['processed'] > 0 && self::spine_fast_lane() && $this->queue->has_pending_spine() ) {
			LoopbackKick::fire();
		}

		return $result;
	}

	/**
	 * Post types eligible for warm-up. Configurable, never hardcoded.
	 */
	public static function indexable_post_types(): array {
		$types = get_post_types( [ 'public' => true ], 'names' );
		unset( $types['attachment'] );

		$types = apply_filters( 'translatewp/indexer_post_types', array_values( $types ) );

		return is_array( $types ) ? array_values( array_filter( array_map( 'strval', $types ) ) ) : [];
	}

	/**
	 * Object ids in scope, as [ id => post_type ]; filterable.
	 */
	private function enumerate_objects(): array {
		$types   = $this->indexable_post_types();
		$objects = apply_filters( 'translatewp/indexer_objects', $this->spine_objects( $types ), $types );
		if ( ! is_array( $objects ) ) {
			return [];
		}

		// Applied after the filter, so pages another plugin adds are held to
		// the same rule. Key 0 is the posts-page home, which is no post.
		return array_filter(
			$objects,
			static function ( $post_id ): bool {
				return ! PageExclusion::is_excluded( (int) $post_id );
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	private function spine_objects( array $types, bool $legacy = true ): array {
		$home_ids  = $this->home_page_ids();
		$spine_ids = array_values( array_filter( $home_ids ) );

		$menu_ids = [];
		foreach ( wp_get_nav_menus() as $menu ) {
			$items = wp_get_nav_menu_items( $menu );
			if ( ! is_array( $items ) ) {
				continue;
			}

			foreach ( $items as $item ) {
				if ( 'post_type' === ( $item->type ?? '' ) && (int) ( $item->object_id ?? 0 ) > 0 ) {
					$menu_ids[] = (int) $item->object_id;
				}
			}
		}

		$objects = in_array( 0, $home_ids, true ) ? [ 0 => 'home' ] : [];
		if ( $legacy ) {
			$spine_ids = array_merge( $spine_ids, $menu_ids ? $menu_ids : $this->front_page_link_ids(), self::commerce_page_ids() );
			$objects[ self::NOT_FOUND_OBJECT_ID ] = self::NOT_FOUND_OBJECT_TYPE;
		} else {
			$shop_id   = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0;
			$spine_ids = array_filter( array_merge( $spine_ids, [ (int) get_option( 'page_for_posts' ), $shop_id ], $menu_ids ), static fn( int $id ): bool => $id > 0 );
		}
		foreach ( array_values( array_unique( $spine_ids ) ) as $post_id ) {
			if ( 'publish' !== get_post_status( $post_id ) ) {
				continue;
			}

			$post_type = (string) get_post_type( $post_id );
			if ( ! in_array( $post_type, $types, true ) ) {
				continue;
			}

			$objects[ $post_id ] = $post_type;
		}

		return $objects;
	}

	public static function spine_source_key( string $object_type, int $object_id ): string {
		return $object_id > 0 ? 'post:' . $object_type . ':' . $object_id : 'route:' . hash( 'sha256', '/' );
	}

	public static function spine_catalog(): array {
		$indexer = new self( '', '', null, null, false );
		$sources = [];
		foreach ( $indexer->spine_objects( self::indexable_post_types(), false ) as $id => $type ) {
			$url = self::object_url( (int) $id, (string) $type );
			if ( is_string( $url ) && TranslationUrl::is_indexable_url( $url ) && ! PageExclusion::is_excluded( (int) $id ) ) {
				$sources[] = [
					'key'     => self::spine_source_key( (string) $type, (int) $id ),
					'pageUrl' => $url,
				];
			}
		}
		return array_slice( $sources, 0, self::SPINE_CATALOG_MAX );
	}

	/**
	 * The shop's cart, checkout and account pages when WooCommerce is active.
	 * They are read ahead so the first shopper in a language sees them
	 * translated, always as an anonymous visitor: an empty cart, a login form.
	 *
	 * @return int[]
	 */
	public static function commerce_page_ids(): array {
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return [];
		}

		$ids = [];
		foreach ( [ 'cart', 'checkout', 'myaccount' ] as $page ) {
			$id = (int) wc_get_page_id( $page );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	public static function is_commerce_page( int $post_id ): bool {
		return $post_id > 0 && in_array( $post_id, self::commerce_page_ids(), true );
	}

	/** The address of a page as the source site has it, whatever language the request is in. */
	public static function object_url( int $post_id, string $post_type ) {
		if ( 'home' === $post_type ) {
			return home_url( '/' );
		}
		if ( self::NOT_FOUND_OBJECT_TYPE === $post_type ) {
			return home_url( '/' . self::NOT_FOUND_PATH . '/' );
		}

		return LinkLocalizer::unfiltered( static fn () => get_permalink( $post_id ) );
	}

	public static function object_title( int $post_id, string $post_type ): string {
		if ( 'home' === $post_type ) {
			return PlainText::site_name();
		}
		if ( self::NOT_FOUND_OBJECT_TYPE === $post_type ) {
			return __( 'Page not found', 'translate' );
		}

		return PlainText::title( $post_id );
	}

	private function base_priority( int $post_id, string $post_type, array $pins ): int {
		if ( in_array( $post_id, $pins, true ) ) {
			return self::PRIORITY_PINNED;
		}

		$is_home = 'home' === $post_type || ( $post_id > 0 && $post_id === $this->front_page_id() );

		return $is_home ? self::PRIORITY_HOME : self::PRIORITY_DEFAULT;
	}

	private function home_page_ids(): array {
		$front_page = $this->front_page_id();
		if ( 0 === $front_page ) {
			return [ 0 ];
		}

		$posts_page = (int) get_option( 'page_for_posts', 0 );

		return $posts_page > 0 ? [ $front_page, $posts_page ] : [ $front_page ];
	}

	private function front_page_id(): int {
		return 'posts' === get_option( 'show_on_front', 'page' ) ? 0 : (int) get_option( 'page_on_front', 0 );
	}

	/**
	 * Fallback spine source: same-host internal links on the rendered front
	 * page, resolved to object ids, capped.
	 */
	private function front_page_link_ids(): array {
		$front_page = $this->front_page_id();
		$front_url  = $front_page > 0 ? get_permalink( $front_page ) : home_url( '/' );
		if ( ! is_string( $front_url ) || '' === $front_url ) {
			return [];
		}

		// Only ever fetch our own front page — never let a filtered permalink /
		// home_url send this server-side request to another host (SSRF guard).
		if ( (string) parse_url( $front_url, \PHP_URL_HOST ) !== (string) parse_url( home_url( '/' ), \PHP_URL_HOST ) ) {
			return [];
		}

		$response = wp_remote_get( $front_url, [ 'timeout' => 15 ] );
		if ( is_wp_error( $response ) ) {
			return [];
		}

		$html = (string) wp_remote_retrieve_body( $response );
		if ( '' === $html ) {
			return [];
		}

		$home_host = (string) parse_url( home_url( '/' ), \PHP_URL_HOST );
		$ids       = [];

		foreach ( $this->extract_link_hrefs( $html ) as $href ) {
			if ( count( $ids ) >= self::FALLBACK_LINK_CAP ) {
				break;
			}

			$link_host = (string) parse_url( $href, \PHP_URL_HOST );
			if ( '' !== $link_host && $link_host !== $home_host ) {
				continue;
			}

			$post_id = (int) url_to_postid( $href );
			if ( $post_id > 0 && ! in_array( $post_id, $ids, true ) ) {
				$ids[] = $post_id;
			}
		}

		return $ids;
	}

	/**
	 * Collect anchor href values from markup in document order.
	 *
	 * @return string[]
	 */
	private function extract_link_hrefs( string $html ): array {
		if ( class_exists( '\WP_HTML_Tag_Processor' ) ) {
			$hrefs     = [];
			$processor = new \WP_HTML_Tag_Processor( $html );
			while ( $processor->next_tag( 'a' ) ) {
				$href = (string) $processor->get_attribute( 'href' );
				if ( '' !== $href ) {
					$hrefs[] = $href;
				}
			}

			return $hrefs;
		}

		preg_match_all( '/<a\s[^>]*href=["\']([^"\']+)["\']/i', $html, $matches );

		return $matches[1] ?? [];
	}

	/**
	 * Enumerate in-scope objects and enqueue one extract row per object and
	 * language. Returns the number of newly enqueued rows.
	 */
	public function enqueue_for_languages( ?array $languages = null ): int {
		$languages = $languages ?? TranslationProxySettings::active_lookup_languages();
		$languages = array_values( array_filter( array_map( 'trim', $languages ) ) );

		// The source (default) locale is the untranslated original: never enqueue
		// it for extraction or translation. A row for it warms a source->source
		// job the API cannot resolve, so the language sits forever "Translating"
		// and never completes.
		$default = TranslationProxySettings::default_locale();
		if ( '' !== $default && 'auto' !== $default ) {
			$languages = array_values(
				array_filter(
					$languages,
					static function ( string $language ) use ( $default ): bool {
						return $language !== $default;
					}
				)
			);
		}

		if ( ! $languages ) {
			return 0;
		}

		$pins = get_option( self::PINS_OPTION, [] );
		$pins = is_array( $pins ) ? array_map( 'intval', $pins ) : [];

		$rows = [];
		foreach ( $this->enumerate_objects() as $post_id => $post_type ) {
			$url = self::object_url( (int) $post_id, (string) $post_type );
			if ( ! is_string( $url ) || '' === $url || ! TranslationUrl::is_indexable_url( $url ) ) {
				continue;
			}

			$page_title = self::object_title( (int) $post_id, (string) $post_type );

			$priority = $this->base_priority( (int) $post_id, (string) $post_type, $pins );
			/**
			 * Priority resolver: manual pins beat everything; global
			 * language popularity slots between pins and the rest once
			 * the demand data is exposed to the plugin.
			 */
			$priority = (int) apply_filters( 'translatewp/indexer_priority', $priority, (int) $post_id, $post_type );

			foreach ( $languages as $language ) {
				$rows[] = [
					'object_type' => $post_type,
					'object_id'   => (int) $post_id,
					'url'         => $url,
					'page_title'  => $page_title,
					'language'    => $language,
					'priority'    => $priority,
				];
			}
		}

		if ( ! $rows ) {
			return 0;
		}

		\TranslateWP\Components\TranslationProxyRateLimit::seed_completed_languages( Sites::registered_id() );
		$reported = get_option( self::REPORTED_OPTION, [] );
		$reported = is_array( $reported ) ? $reported : [];
		update_option( self::REPORTED_OPTION, array_values( array_diff( $reported, $languages ) ) );

		$enqueued = $this->queue->enqueue( $rows );
		self::schedule_drain();

		return $enqueued;
	}

	public function claim_extract_batch( int $limit = self::BATCH_SIZE ): array {
		return $this->queue->claim_batch( IndexQueue::STAGE_EXTRACT, $limit );
	}

	public function submit_extraction( int $id, array $items, bool $is_final = true ): bool {
		// A non-final batch buffers on the row and stays in the extract stage; the
		// final batch stores the whole payload (or completes an empty page). An
		// empty final submission is a finished, translation-free page, not a
		// failure.
		$stored = $this->queue->append_extraction( $id, $items, $is_final );
		if ( $stored && $is_final ) {
			\TranslateWP\Components\Serveability::forget_profile( $id );
		}

		if ( $stored && $is_final && $items ) {
			self::schedule_drain();
		}

		if ( $stored && $is_final && $this->translate_reread_page( $id ) ) {
			self::schedule_drain();
			LoopbackKick::fire();
		}

		return $stored;
	}

	/**
	 * A page read again because it changed is translated again as soon as the
	 * new reading lands; unchanged text hits the service cache. The rows keep
	 * the purpose the re-reading was asked for.
	 */
	public function translate_reread_page( int $id ): bool {
		$read_row = $this->queue->take_translate_on_read( $id );

		return null !== $read_row && $this->fan_out_read_rows( [ $read_row ], self::target_languages( null ), true, (string) $read_row['purpose'] ) > 0;
	}

	/**
	 * Revive one dead page and claim it for a fresh extraction in the admin tab.
	 * Returns the claimed row, or null when the row is not a failed page.
	 */
	public function reextract_row( int $id ): ?array {
		return $this->queue->revive_failed_row( $id );
	}

	public function mark_extract_failed( int $id, string $reason ): bool {
		return $this->queue->fail( $id, $reason );
	}

	/**
	 * Manual priority pins: replace the pin set and re-prioritize any
	 * queued rows so pinned objects drain first.
	 */
	public function set_priority_pins( array $object_ids ): array {
		$object_ids = array_values( array_unique( array_filter( array_map( 'intval', $object_ids ) ) ) );
		update_option( self::PINS_OPTION, $object_ids );
		$this->queue->reprioritize( $object_ids, self::PRIORITY_PINNED, self::PRIORITY_DEFAULT );

		return $object_ids;
	}

	public function priority_pins(): array {
		$pins = get_option( self::PINS_OPTION, [] );

		return is_array( $pins ) ? array_values( array_map( 'intval', $pins ) ) : [];
	}

	public function failed_items( ?string $language = null ): array {
		return $this->queue->failed_items( $language );
	}

	/**
	 * Re-queue the dead rows (optionally one language) with their attempts
	 * reset and schedule a drain if anything was revived.
	 */
	public function retry_failed( ?string $language = null ): int {
		$revived = $this->queue->retry_failed( $language );
		if ( $revived > 0 ) {
			self::schedule_drain();
			LoopbackKick::fire();
			EngineWake::request();
		}

		return $revived;
	}

	public function clear_failed( ?string $language = null ): int {
		return $this->queue->clear_failed( $language );
	}

	/**
	 * Re-queue the given pages for a forced retranslation pass and schedule a
	 * drain. Each row is built by the caller as [ object_type, object_id, url,
	 * page_title, language, priority ]. Returns how many rows were (re)queued.
	 */
	public function retranslate( array $rows ): int {
		$queued = $this->queue->enqueue_retranslate( $rows );
		if ( $queued > 0 ) {
			self::schedule_drain();
		}

		return $queued;
	}

	public function everything_rows( array $only_languages = [] ): array {
		$rows      = [];
		$purges    = [];
		$languages = [];
		foreach ( $this->queue->list_rows( true ) as $row ) {
			$language = (string) $row['language'];
			if ( ! IndexQueue::is_target_row_language( $language ) || ( $only_languages && ! in_array( $language, $only_languages, true ) ) ) {
				continue;
			}
			$languages[ $language ] = true;
			$rows[]                 = [
				'object_type' => (string) $row['object_type'],
				'object_id'   => (int) $row['object_id'],
				'url'         => (string) $row['url'],
				'page_title'  => (string) $row['page_title'],
				'language'    => $language,
				'priority'    => self::PRIORITY_DEFAULT,
			];
			$purges[]               = [
				'url'     => (string) $row['url'],
				'post_id' => self::MISS_OBJECT_TYPE === (string) $row['object_type'] ? 0 : (int) $row['object_id'],
				'locale'  => $language,
			];
		}

		return [ $rows, $purges, $languages ];
	}

	public function retranslate_everything( array $only_languages = [] ): array {
		[ $rows, $purges, $languages ] = $this->everything_rows( $only_languages );

		$requeued = $this->retranslate( $rows );
		$site_id  = Sites::registered_id();
		foreach ( $purges as $purge ) {
			$hashes = TranslationStore::clear_entry( $purge['url'], $purge['post_id'], $purge['locale'] );
			if ( '' !== $site_id && $hashes ) {
				TranslationProxyDedupe::release_segments( $site_id, $purge['locale'], $hashes );
			}
		}
		if ( $languages ) {
			TranslationStore::bump_cache_generation( array_keys( $languages ) );
		}

		return [
			'requeued'  => $requeued,
			'languages' => array_keys( $languages ),
		];
	}

	/**
	 * Heal cold pages. A page with a site reading is pushed again from it as an
	 * ordinary push: the service serves the pieces it already holds from its
	 * cache and translates only what is missing, and no page waits for an
	 * extraction nobody runs. A page without a reading falls back to a fresh
	 * extraction. Pages only a visitor opened are left to the visitor path.
	 */
	public function self_heal_cold( array $rows, int $max_attempts ): array {
		$reads = [];
		foreach ( $this->queue->read_rows() as $read_row ) {
			$reads[ $read_row['object_type'] . ':' . $read_row['object_id'] ] = $read_row;
		}

		$result    = [
			'requeued' => 0,
			'failed'   => 0,
		];
		$reextract = [];
		foreach ( $rows as $row ) {
			if ( self::MISS_OBJECT_TYPE === (string) $row['object_type'] ) {
				continue;
			}
			$read_row = $reads[ $row['object_type'] . ':' . $row['object_id'] ] ?? null;
			if ( null === $read_row ) {
				$reextract[] = $row;
				continue;
			}
			if ( ! $this->queue->charge_cold_retry( (int) $row['id'], $max_attempts ) ) {
				++$result['failed'];
				continue;
			}
			$result['requeued'] += $this->fan_out_read_rows( [ $read_row ], [ (string) $row['language'] ], true, self::automatic_purpose() );
		}

		if ( $reextract ) {
			$fallback            = $this->queue->requeue_cold( $reextract, $max_attempts, self::automatic_purpose() );
			$result['requeued'] += $fallback['requeued'];
			$result['failed']   += $fallback['failed'];
		}

		if ( $result['requeued'] > 0 ) {
			self::schedule_drain();
			LoopbackKick::fire();
		}
		return $result;
	}

	/**
	 * The pages of a job the service handed back are put back in line as
	 * background work, from their reading when the site has one and from a
	 * fresh extraction when it has not.
	 * No repair counter is spent. A page that cannot be read again from here
	 * is left to the visitor path.
	 *
	 * A wait that belongs to one page holds only that page's row.
	 *
	 * @param int[]  $rows        The finished job's rows.
	 * @param int    $retry_after Seconds the job as a whole waits.
	 * @param string $reason      Why, in the service's word; empty when it gave none.
	 * @param array  $pages       Page address => [ seconds, reason ] for each page the service named.
	 */
	private function requeue_deferred_job( array $rows, int $retry_after, string $reason = '', array $pages = [], string $provider = '' ): void {
		$held = [];
		foreach ( $rows as $row_id ) {
			$row = $this->queue->row_identity( (int) $row_id );
			if ( '' === $row['language'] || self::MISS_OBJECT_TYPE === $row['object_type'] ) {
				continue;
			}
			$page = $pages[ TranslationUrl::canonicalize( $row['url'] ) ] ?? null;
			if ( $pages && null === $page ) {
				continue;
			}
			[ $wait, $why ] = $page ?? [ $retry_after, $reason ];
			$job_purpose    = $this->queue->job_purpose( (int) $row_id );
			$spine          = self::SPINE_PURPOSE === $job_purpose;
			$purpose        = in_array( $job_purpose, [ self::SPINE_PURPOSE, self::FILL_PURPOSE ], true ) ? $job_purpose : self::BACKGROUND_PURPOSE;
			$read           = $this->queue->finished_read_row( $row['object_type'], $row['object_id'] );
			if ( null !== $read ) {
				$this->fan_out_read_rows( [ $read ], [ $row['language'] ], true, $purpose, $spine ? [ $row['object_id'] => $row['object_type'] ] : [] );
			} else {
				$this->queue->enqueue_rewarm( [ array_merge( $row, [ 'purpose' => $purpose ] ) ] );
			}
			if ( self::holds_one_row( $why ) ) {
				$this->queue->hold_row( (int) $row_id, time() + $wait, $why, $row['priority'], $why === $reason ? $provider : '' );
				continue;
			}
			$held[ $purpose ] = [ max( $wait, $held[ $purpose ][0] ?? 0 ), $why ];
		}
		if ( ! $held && ! $pages && ! self::holds_one_row( $reason ) ) {
			$held[ self::BACKGROUND_PURPOSE ] = [ $retry_after, $reason ];
		}
		foreach ( $held as $purpose => [ $wait, $why ] ) {
			$this->hold_work( $purpose, $wait, $why );
		}
		$this->schedule_wake();
	}

	/** The pages a finished job names as waiting: page address => [ seconds, reason ]. */
	private static function held_pages( array $failure ): array {
		$pages = [];
		foreach ( is_array( $failure['pages'] ?? null ) ? $failure['pages'] : [] as $page ) {
			$address = is_array( $page ) ? TranslationUrl::canonicalize( (string) ( $page['pageUrl'] ?? '' ) ) : '';
			if ( '' !== $address ) {
				$pages[ $address ] = [ self::hold_seconds( $page['retryAfterSeconds'] ?? null ), sanitize_key( (string) ( $page['reason'] ?? '' ) ) ];
			}
		}

		return $pages;
	}

	/** The wait the service asked for, kept inside the bounds a hold may have. */
	private static function hold_seconds( $seconds ): int {
		return max( self::HOLD_MIN_SECONDS, min( self::HOLD_MAX_SECONDS, (int) ( $seconds ?? self::HOLD_DEFAULT_SECONDS ) ) );
	}

	/**
	 * Whether the translation job a row was pushed in has finished. A row with
	 * no remembered job, or a job the service no longer knows, counts as
	 * finished; a failed status read does not.
	 *
	 * @param int   $row_id Queue row whose job is checked.
	 * @param array $known  Job states already read during one reconcile pass.
	 */
	public function job_finished_for_row( int $row_id, array &$known, bool $poll = true ): bool {
		return in_array( $this->job_outcome_for_row( $row_id, $known, $poll ), self::TERMINAL_JOB_OUTCOMES, true );
	}

	/**
	 * What became of the job a row was pushed to: 'done', 'cancelled',
	 * 'unknown' (the service no longer has it, or none was recorded) or
	 * 'open'. One status call per job per pass through $known.
	 */
	public function job_outcome_for_row( int $row_id, array &$known, bool $poll = true ): string {
		$job_id = $this->queue->job_id( $row_id );
		if ( '' === $job_id ) {
			return $this->queue->job_outcome( $row_id );
		}
		if ( ! isset( $known[ $job_id ] ) && $poll ) {
			$known[ $job_id ] = $this->read_job_outcome( $job_id, \TranslateWP\Components\SiteRequests::DEFAULT_TIMEOUT_SECONDS );
		}
		$outcome = $known[ $job_id ] ?? 'open';
		return 'unavailable' === $outcome ? 'open' : $outcome;
	}

	private function read_job_outcome( string $job_id, float $timeout ): string {
		return $this->apply_job_status( $job_id, SiteRequests::get( '/v1/translation/jobs/' . rawurlencode( $job_id ) . '/status', [], $timeout ), $this->queue->rows_of_jobs( [ $job_id ] )[ $job_id ] ?? [] );
	}

	/**
	 * What became of these jobs, in order, read in one call and applied while
	 * the pass has time: the jobs read, each with its outcome. A failed call
	 * reads them all as unavailable; a service without the batch read answers
	 * the first job alone; a job the service does not list is unknown to it.
	 *
	 * @param string[]                                $job_ids At most JOB_STATUS_BATCH jobs.
	 * @param float                                   $timeout Seconds the call may take.
	 * @param \TranslateWP\Components\ReadinessBudget $budget  The pass's time, checked before each further call and each job applied.
	 * @return array<string, string> Job id => outcome, for the jobs read.
	 */
	private function read_job_outcomes( array $job_ids, float $timeout, \TranslateWP\Components\ReadinessBudget $budget ): array {
		$answer = SiteRequests::post( '/v1/translation/jobs/status', [ 'jobIds' => array_values( $job_ids ) ], $timeout );
		$error  = is_wp_error( $answer ) ? (array) $answer->get_error_data() : [];
		if ( 404 === (int) ( $error['status'] ?? 0 ) ) {
			$first = (string) reset( $job_ids );
			$left  = min( $timeout, $budget->remaining_seconds() );

			return $left > 0 ? [ $first => $this->read_job_outcome( $first, $left ) ] : [];
		}
		if ( is_wp_error( $answer ) || ! is_array( $answer['jobs'] ?? null ) ) {
			return array_fill_keys( $job_ids, 'unavailable' );
		}
		$listed = [];
		foreach ( $answer['jobs'] as $status ) {
			if ( is_array( $status ) && is_string( $status['jobId'] ?? null ) ) {
				$listed[ $status['jobId'] ] = $status;
			}
		}
		$rows     = $this->queue->rows_of_jobs( $job_ids );
		$outcomes = [];
		foreach ( $job_ids as $job_id ) {
			if ( $budget->remaining_seconds() <= 0 ) {
				break;
			}
			$outcomes[ $job_id ] = $this->apply_job_status( $job_id, $listed[ $job_id ] ?? new \WP_Error( 'job_not_found', '', [ 'status' => 404 ] ), $rows[ $job_id ] ?? [] );
		}

		return $outcomes;
	}

	/**
	 * Acts on one job's status as the service gave it: pages it handed back go
	 * back in line, and a finished job lets go of its rows.
	 *
	 * A job's rows are acted on once: only the rows this answer lets go of the
	 * job are put back in line, so an answer another pass already applied, or
	 * a row since given to another job, changes nothing.
	 *
	 * @param string          $job_id The job.
	 * @param array|\WP_Error $status The status answer, or the error reading it.
	 * @param int[]           $rows   The rows still waiting on the job.
	 */
	private function apply_job_status( string $job_id, $status, array $rows ): string {
		$failure = [];
		$own_key = false;
		if ( is_wp_error( $status ) ) {
			$data = (array) $status->get_error_data();
			$state = in_array( (int) ( $data['status'] ?? 0 ), [ 404, 410 ], true ) ? 'unknown' : 'unavailable';
		} else {
			$state = (string) ( $status['state'] ?? '' );
			$state = in_array( $state, [ 'finished', 'completed' ], true ) ? 'done' : ( 'canceled' === $state ? 'cancelled' : $state );
			$state = 'open' === $state || in_array( $state, self::TERMINAL_JOB_OUTCOMES, true ) ? $state : 'unavailable';
			$failure = is_array( $status['failure'] ?? null ) ? $status['failure'] : [];
			$own_key = in_array( (string) ( $failure['code'] ?? '' ), self::OWN_KEY_HOLD_CODES, true );
			if ( 'done' === $state && ( $own_key || self::SERVICE_DEFERRAL_CODE === (string) ( $failure['code'] ?? '' ) ) ) {
				// Groups the service held back past the life of the job are not translated and not failed: their pages go back in line.
				$state = 'deferred';
			}
		}
		$finished = $rows && in_array( $state, self::TERMINAL_JOB_OUTCOMES, true ) ? $this->queue->finish_job( $job_id, $state, $rows ) : [];
		if ( 'deferred' === $state && $finished ) {
			$this->requeue_deferred_job(
				$finished,
				self::hold_seconds( $failure['retryAfterSeconds'] ?? null ),
				sanitize_key( (string) ( $own_key ? $failure['code'] : ( $failure['reason'] ?? '' ) ) ),
				$own_key ? [] : self::held_pages( $failure ),
				self::OWN_KEY_RATE_LIMITED === (string) $failure['code'] ? sanitize_key( (string) ( $failure['reason'] ?? '' ) ) : ''
			);
		}
		return $state;
	}

	public function poll_remembered_jobs( \TranslateWP\Components\ReadinessBudget $budget ): array {
		$groups = $this->queue->remembered_jobs();
		$pending = get_option( \TranslateWP\Components\Migrations::JOB_CLEANUP_OPTION, false );
		$ids = array_values( array_unique( array_merge( is_array( $pending ) ? $pending : [], array_keys( $groups ) ) ) );
		$last = array_search( get_option( self::JOB_POLL_CURSOR_OPTION, '' ), $ids, true );
		$job_count = count( $ids );
		$start = false === $last ? 0 : ( $last + 1 ) % max( 1, $job_count );
		$due = [];
		for ( $offset = 0; $offset < $job_count; ++$offset ) {
			$id = $ids[ ( $start + $offset ) % $job_count ];
			if ( isset( $groups[ $id ] ) ) {
				$due[] = $id;
			} elseif ( is_array( $pending ) ) {
				$pending = array_values( array_diff( $pending, [ $id ] ) );
			}
		}
		$known = [];
		$next  = 0;
		$total = count( $due );
		while ( $next < $total ) {
			$timeout = $budget->claim_status_timeout();
			if ( $timeout <= 0 ) {
				break;
			}
			$read = $this->read_job_outcomes( array_slice( $due, $next, self::JOB_STATUS_BATCH ), $timeout, $budget );
			if ( ! $read ) {
				break;
			}
			foreach ( $read as $id => $outcome ) {
				$known[ $id ] = $outcome;
				if ( 'unavailable' !== $outcome && is_array( $pending ) ) {
					$pending = array_values( array_diff( $pending, [ $id ] ) );
				}
			}
			$next += count( $read );
			update_option( self::JOB_POLL_CURSOR_OPTION, $due[ $next - 1 ], false );
		}
		if ( is_array( $pending ) ) {
			update_option( \TranslateWP\Components\Migrations::JOB_CLEANUP_OPTION, $pending, false );
		}
		return $known;
	}

	public function reset_cold_retries( array $ids ): void {
		$this->queue->reset_cold_retries( $ids );
	}

	public function mark_translated( array $ids ): void {
		$this->queue->mark_translated( $ids );
	}

	public function retry_dead_automatically( int $max_attempts, int $backoff_seconds, int $now ): int {
		$revived = $this->queue->retry_dead_automatically( $max_attempts, $backoff_seconds, $now, self::automatic_purpose() );
		if ( $revived > 0 ) {
			self::schedule_drain();
			LoopbackKick::fire();
		}
		return $revived;
	}

	/**
	 * Every queue row for the admin page list: object identity, url/title,
	 * language, stage/status, and the retranslate flag.
	 */
	public function page_rows( bool $include_read = false ): array {
		$rows = $this->queue->list_rows();
		if ( $include_read ) {
			foreach ( $this->queue->read_rows() as $read ) {
				$rows[] = $read + [
					'language' => '',
					'status'   => IndexQueue::STATUS_DONE,
					'reason'   => '',
					'updated'  => 0,
				];
			}
		}

		return $rows;
	}

	/**
	 * Drop duplicate queue rows for the same page and language, keeping the
	 * newest of each. Returns how many stale rows were removed.
	 */
	public function collapse_stale_duplicates(): int {
		return $this->queue->collapse_stale_duplicates();
	}

	public static function schedule_drain( int $delay_seconds = 0 ): void {
		if ( ! wp_next_scheduled( self::DRAIN_HOOK ) ) {
			wp_schedule_single_event( time() + $delay_seconds, self::DRAIN_HOOK );
		}
	}

	/**
	 * How many rows one drain claims. Filterable so a site can trade a longer
	 * tick for fewer waits between ticks.
	 */
	public static function drain_batch_size(): int {
		return max( 1, (int) apply_filters( 'translatewp_drain_batch_size', self::BATCH_SIZE ) );
	}

	/** How long one drain may run before it releases what it has not started. */
	public static function drain_tick_budget(): float {
		return max( 1.0, (float) apply_filters( 'translatewp_drain_tick_budget', self::TICK_BUDGET_SECONDS ) );
	}

	/** How long to wait before the next drain while work is still queued. */
	public static function drain_reschedule_delay(): int {
		return max( 0, (int) apply_filters( 'translatewp_drain_reschedule_delay', self::RESCHEDULE_DELAY_SECONDS ) );
	}

	/**
	 * One cron tick: claim up to BATCH_SIZE push rows and relay each stored
	 * payload through the remote job pipeline within the tick budget.
	 */
	public function drain_tick( ?float $budget = null ): array {
		$started = ( $this->clock )();
		$result  = [
			'processed' => 0,
			'failed'    => 0,
			'released'  => 0,
			'deferred'  => 0,
		];

		if ( ! SiteConnection::is_connected() || EngineSwitch::off() ) {
			return $result;
		}

		// An action hook passes no argument; the engine passes its own, smaller, budget.
		$budget   = is_float( $budget ) || is_int( $budget ) ? min( (float) $budget, self::drain_tick_budget() ) : self::drain_tick_budget();
		$deadline = $started + $budget;

		update_option( self::LAST_DRAIN_OPTION, time() );

		$rows = $this->queue->claim_batch( IndexQueue::STAGE_PUSH, self::drain_batch_size() );

		// Group rows per language and retranslate flag: one job + one batch push
		// per group per tick instead of one HTTP round-trip per row. Retranslate
		// rows form their own batch so the forced-overwrite flag never charges a
		// normal warm-up row a fresh translation.
		$groups = [];
		foreach ( $rows as $index => $row ) {
			if ( ( ( $this->clock )() - $started ) >= $budget ) {
				foreach ( array_slice( $rows, $index ) as $unprocessed ) {
					$this->queue->release( (int) $unprocessed['id'] );
					$result['released']++;
				}
				break;
			}

			$items = json_decode( (string) $row['payload'], true );
			if ( ! is_array( $items ) || ! $items ) {
				$this->queue->fail( (int) $row['id'], 'invalid_stored_payload' );
				$result['failed']++;
				continue;
			}

			$this->add_row_to_groups( $groups, $row, $items );
		}

		foreach ( $groups as $group ) {
			// A push is a network call that can run for its timeout: none starts once the budget is spent.
			if ( ( ( $this->clock )() - $started ) >= $budget ) {
				foreach ( $group['rows'] as $unprocessed ) {
					$this->queue->release( (int) $unprocessed['id'] );
					$result['released']++;
				}
				continue;
			}
			if ( $this->held_since_claim( $group, $result ) ) {
				continue;
			}
			$this->push_language_rows( (string) $group['language'], $group['rows'], $result, (bool) $group['retranslate'], self::group_purpose( $group ), $deadline );
		}

		$counts = $this->queue->counts();
		$this->report_completed_languages( $counts, $deadline );

		if ( $this->has_pending( $counts ) ) {
			self::schedule_drain( self::drain_reschedule_delay() );
		}
		$this->schedule_wake();

		return $result;
	}

	/**
	 * A hold the service set while this drain was running covers the groups of
	 * that kind (background or spine) the drain has not sent yet: their rows go
	 * back, charged nothing.
	 */
	private function held_since_claim( array $group, array &$result ): bool {
		if ( ! in_array( self::group_purpose( $group ), $this->queue->held_purposes(), true ) ) {
			return false;
		}
		foreach ( $group['rows'] as $held ) {
			$this->queue->release( (int) $held['id'] );
			$result['deferred']++;
		}

		return true;
	}

	/**
	 * Work that waits for a time (a hold, a failed push backing off) has a
	 * drain planned for that time at the latest, so it is driven again without
	 * anybody asking: a drain planned later is brought forward, one planned
	 * sooner is kept.
	 */
	private function schedule_wake(): void {
		$due = $this->queue->next_push_due();
		if ( null === $due ) {
			return;
		}
		$planned = wp_next_scheduled( self::DRAIN_HOOK );
		if ( false !== $planned && (int) $planned > $due ) {
			wp_unschedule_event( (int) $planned, self::DRAIN_HOOK );
		}
		self::schedule_drain( max( 0, $due - time() ) );
	}

	/**
	 * Push one language's claimed rows as a single job/batch; charges
	 * failures and completes successes on the queue.
	 *
	 * @param string $language      Target language of every row.
	 * @param array  $language_rows Rows of [ id, items ].
	 * @param array  $result        Drain counters, mutated in place.
	 * @param bool   $retranslate   Force the API to overwrite its cache for this
	 *                              batch instead of treating a fingerprint match
	 *                              as a cache hit.
	 */
	private function push_language_rows( string $language, array $language_rows, array &$result, bool $retranslate = false, ?string $purpose = null, ?float $deadline = null ): void {
		// Every segment leaves under the fingerprint this site computes for
		// it (its source language, the target and its own model profile),
		// whatever hash the extracting browser attached; the miss proxy, the
		// store look-ups and the visitor cache all key on that same
		// fingerprint. An index row then claims every segment for the dedupe
		// window before it leaves, and a segment another request already
		// holds in flight (a visitor's job) stays out of this batch: the store
		// back-fill resolves it from the cache once that job lands. A miss row
		// arrives with the claims its proxy request took and is pushed as it
		// is. Claims are released on failure here and by the store as each
		// hash resolves.
		$site_id = Sites::registered_id();
		$readiness_items = [];
		$claim_keys      = [];
		foreach ( $language_rows as $row_key => &$language_row ) {
			if ( self::MISS_OBJECT_TYPE === (string) ( $language_row['object_type'] ?? '' ) ) {
				$readiness_items[ (int) $language_row['id'] ] = $language_row['items'];
				continue;
			}
			$title = empty( $language_row['only_these'] ) ? self::title_item( (string) ( $language_row['page_title'] ?? '' ) ) : null;
			if ( null !== $title ) {
				$language_row['items'][] = $title;
			}
			$language_row['items'] = $this->stamp_hashes( $language, $language_row['items'] );
			$readiness_items[ (int) $language_row['id'] ] = $language_row['items'];
			// A forced retranslation overwrites whatever is in flight or
			// cached, so it pushes every segment.
			if ( ! empty( $language_row['retranslate'] ) ) {
				continue;
			}
			$claim_keys[] = $row_key;
		}
		unset( $language_row );

		// One claim for the whole batch: the segments of every row, in order. A segment already held, or met earlier in the batch,
		// stays out of this one.
		$hashes = [];
		foreach ( $claim_keys as $row_key ) {
			foreach ( $language_rows[ $row_key ]['items'] as $item ) {
				$hash = is_array( $item ) ? (string) ( $item['cache']['hash'] ?? '' ) : '';
				if ( '' !== $hash ) {
					$hashes[] = $hash;
				}
			}
		}
		$free = TranslationProxyDedupe::claim_segments( $site_id, $language, $hashes );
		// Claims that could not be stored do not hold anything back: every segment goes.
		$free = array_flip( null === $free ? $hashes : $free );
		foreach ( $claim_keys as $row_key ) {
			$owned = [];
			foreach ( $language_rows[ $row_key ]['items'] as $item ) {
				$hash = is_array( $item ) ? (string) ( $item['cache']['hash'] ?? '' ) : '';
				if ( '' !== $hash ) {
					if ( ! isset( $free[ $hash ] ) ) {
						continue;
					}
					unset( $free[ $hash ] );
				}
				$owned[] = $item;
			}
			$language_rows[ $row_key ]['items'] = $owned;
		}

		$batch_items = [];
		$page_titles = [];
		foreach ( $language_rows as $language_row ) {
			// A combined batch can span several pages; tag each row's items with
			// its own page so the API attributes a failure to the right one.
			$page_url = TranslationUrl::canonicalize( (string) ( $language_row['url'] ?? '' ) );
			foreach ( $language_row['items'] as $item ) {
				if ( '' !== $page_url && is_array( $item ) ) {
					$item['pageUrl'] = $page_url;
				}
				$batch_items[] = $item;
			}

			$page_title = (string) ( $language_row['page_title'] ?? '' );
			if ( '' !== $page_title ) {
				$page_titles[] = $page_title;
			}
		}

		$store_rows = [];
		foreach ( $language_rows as $language_row ) {
			$store_row          = $language_row;
			$store_row['items'] = $readiness_items[ (int) $language_row['id'] ] ?? [];
			$store_rows[]       = $store_row;
		}

		if ( ! $batch_items ) {
			foreach ( $language_rows as $language_row ) {
				TranslationReadiness::record(
					(int) $language_row['id'],
					$language,
					$readiness_items[ (int) $language_row['id'] ] ?? [],
					empty( $language_row['only_these'] ) && ! in_array( (string) ( $language_row['object_type'] ?? '' ), [ self::MISS_OBJECT_TYPE ], true )
				);
				// Nothing was sent because another request holds every segment: the row is finished here and counts as translated
				// only once its segments are proven in the cache.
				$this->queue->complete( $language_row['id'] );
				$result['processed']++;
			}
			$this->announce_pushed_rows( $language, $store_rows );
			return;
		}

		// Each network call of a drain with a deadline starts only while time is left, and is given no longer than what is left.
		if ( $this->out_of_time( $deadline ) ) {
			$this->defer_rows( $language, $language_rows, $result );
			return;
		}

		$job = $this->create_job( $language, $purpose, $this->request_timeout( $deadline ), null === $deadline ? null : $this->retry_seconds( $deadline ) );
		if ( 'deferred' === $job['reason'] ) {
			// The service will not take background work now: the rows keep their place, charged nothing, and wait with the rest.
			$this->hand_back_rows( $language, $language_rows, $result, (int) $job['retry_after'], $purpose, (string) ( $job['cause'] ?? '' ), (string) ( $job['provider'] ?? '' ) );
			return;
		}
		if ( TranslationProRetry::DEADLINE_SPENT === $job['reason'] ) {
			// The first answer called for a retry and the budget had no time for it: nothing was sent that charges, so the rows wait.
			$this->defer_rows( $language, $language_rows, $result );
			return;
		}
		if ( '' === $job['id'] ) {
			$this->charge_rows( $language, $language_rows, $result, (string) $job['reason'] );
			return;
		}
		$job_id = $job['id'];

		if ( $this->out_of_time( $deadline ) ) {
			// The job exists but its batch would start after the budget: close it. The rows are charged an attempt and wait,
			// or a service that answers slowly would have the same rows open and close a job on every pass.
			SiteRequests::post( '/v1/translation/jobs/' . rawurlencode( $job_id ) . '/cancel', [], self::CANCEL_TIMEOUT_SECONDS );
			$this->charge_rows( $language, $language_rows, $result, self::SLOW_JOB_REASON );
			return;
		}

		$base_body = [
			'batchId'    => 'index-' . (int) $language_rows[0]['id'],
			'items'      => $batch_items,
			'closeInput' => true,
			// Warm-up work yields to text a visitor is waiting on.
			'origin'     => 'index',
			'context'    => TranslationContext::build( $page_titles ),
			'aiSettings' => apply_filters( 'translatewp_translation_ai_settings', TranslationProxySettings::ai_settings( $language ) ),
		];

		if ( $retranslate ) {
			$base_body['retranslate'] = true;
		}

		$batch_body = apply_filters(
			'translatewp_translation_batch_request_body',
			$base_body,
			$job_id,
			$language
		);

		$pushed = TranslationProRetry::post(
			'/v1/translation/jobs/' . rawurlencode( $job_id ) . '/batches',
			$batch_body,
			$this->request_timeout( $deadline ),
			$language,
			null === $deadline ? null : $this->retry_seconds( $deadline )
		);

		$batch_hold = is_wp_error( $pushed ) ? self::service_deferral( $pushed ) : null;
		if ( null !== $batch_hold ) {
			SiteRequests::post( '/v1/translation/jobs/' . rawurlencode( $job_id ) . '/cancel', [], self::CANCEL_TIMEOUT_SECONDS );
			$this->hand_back_rows( $language, $language_rows, $result, $batch_hold, $purpose, self::service_hold_reason( $pushed ), self::service_hold_provider( $pushed ) );
			return;
		}

		if ( is_wp_error( $pushed ) && TranslationProRetry::DEADLINE_SPENT === $pushed->get_error_code() ) {
			SiteRequests::post( '/v1/translation/jobs/' . rawurlencode( $job_id ) . '/cancel', [], self::CANCEL_TIMEOUT_SECONDS );
			$this->defer_rows( $language, $language_rows, $result );
			return;
		}

		if ( is_wp_error( $pushed ) ) {
			$reason = TranslationProviderFailure::reason( $pushed, $pushed->get_error_code() );
			\TranslateWP\Components\ActionLog::record( sprintf( 'A translation batch for %s was refused: %s (%d rows)', $language, $reason, count( $language_rows ) ), 'error' );
			$this->charge_rows( $language, $language_rows, $result, $reason );
			return;
		}

		foreach ( $language_rows as $language_row ) {
			$this->queue->remember_job( (int) $language_row['id'], $job_id, (string) $purpose );
			TranslationReadiness::record(
				(int) $language_row['id'],
				$language,
				$readiness_items[ (int) $language_row['id'] ] ?? [],
				empty( $language_row['only_these'] ) && ! in_array( (string) ( $language_row['object_type'] ?? '' ), [ self::MISS_OBJECT_TYPE ], true )
			);
			$this->queue->complete( $language_row['id'] );
			$result['processed']++;
		}

		$this->announce_pushed_rows( $language, $store_rows );
	}

	/** A call starts only with a whole second of the budget left, so none outlasts it. */
	private function out_of_time( ?float $deadline ): bool {
		return null !== $deadline && ( $this->clock )() > $deadline - 1;
	}

	/** The request timeout: the usual one, or the whole seconds left of the drain's budget when that is less. */
	private function request_timeout( ?float $deadline ): int {
		if ( null === $deadline ) {
			return self::JOB_POST_TIMEOUT_SECONDS;
		}

		return (int) max( 1, min( self::JOB_POST_TIMEOUT_SECONDS, floor( $deadline - ( $this->clock )() ) ) );
	}

	/** What each retry inside a job or batch post may take: the seconds left, none once the budget is spent. */
	private function retry_seconds( ?float $deadline ): callable {
		return fn (): int => $this->out_of_time( $deadline ) ? 0 : $this->request_timeout( $deadline );
	}

	/** Charges claimed rows an attempt for a push that failed; their dedupe claims are released and they wait before the next try. */
	private function charge_rows( string $language, array $language_rows, array &$result, string $reason ): void {
		foreach ( $language_rows as $language_row ) {
			$this->release_row_claims( $language, $language_row['items'] );
			$this->queue->fail( (int) $language_row['id'], $reason );
			$result['failed']++;
		}
	}

	/** Gives claimed rows back to the queue without charging an attempt; their dedupe claims are released too. */
	private function defer_rows( string $language, array $language_rows, array &$result ): void {
		foreach ( $language_rows as $language_row ) {
			$this->release_row_claims( $language, $language_row['items'] );
			$this->queue->release( (int) $language_row['id'] );
			$result['released']++;
		}
	}

	/**
	 * Gives claimed rows back, uncharged, and holds them for the time the
	 * service asked: only these rows when the hold is theirs alone, else all
	 * work of their kind.
	 */
	private function hand_back_rows( string $language, array $language_rows, array &$result, int $retry_after, ?string $purpose = null, string $reason = '', string $provider = '' ): void {
		$own = self::holds_one_row( $reason );
		foreach ( $language_rows as $language_row ) {
			$this->release_row_claims( $language, $language_row['items'] );
			$this->queue->release( (int) $language_row['id'] );
			if ( $own ) {
				$this->queue->hold_row( (int) $language_row['id'], time() + $retry_after, $reason, (int) ( $language_row['priority'] ?? self::PRIORITY_DEFAULT ), $provider );
			}
			$result['deferred']++;
		}
		if ( $own ) {
			self::schedule_drain( $retry_after );
			$this->schedule_wake();
			return;
		}
		$this->hold_work( (string) $purpose, $retry_after, $reason );
	}

	/** A wait that holds only its own rows: one page's, or one language's on the site's own provider key. */
	private static function holds_one_row( string $reason ): bool {
		return in_array( $reason, self::PAGE_HOLD_REASONS, true ) || in_array( $reason, self::OWN_KEY_HOLD_CODES, true );
	}

	/**
	 * Announce a language's just-pushed rows so the translation store can
	 * record their source segments for later back-fill from the API cache.
	 */
	private function announce_pushed_rows( string $language, array $pushed_rows ): void {
		if ( ! $pushed_rows ) {
			return;
		}

		do_action(
			'translatewp_index_rows_pushed',
			$language,
			TranslationProxySettings::default_locale(),
			$pushed_rows
		);
	}

	/**
	 * Release the miss-proxy dedupe claims held by a row's items so a later
	 * visitor miss can re-enqueue the segments after the row fails.
	 */
	private function release_row_claims( string $language, array $items ): void {
		$hashes = [];
		foreach ( $items as $item ) {
			$hash = (string) ( $item['cache']['hash'] ?? '' );
			if ( '' !== $hash ) {
				$hashes[] = $hash;
			}
		}
		TranslationProxyDedupe::release_segments( Sites::registered_id(), $language, $hashes );
	}

	/**
	 * Inline fast-path: drain EXACTLY the given queue rows within a tight
	 * budget — a visitor is waiting. Rows that don't fit the budget release
	 * back to the queue without an attempt charge; cron remains primary.
	 */
	public function drain_rows( array $ids, float $budget_seconds = self::INLINE_BUDGET_SECONDS ): array {
		$started = ( $this->clock )();
		$result  = [
			'processed' => 0,
			'failed'    => 0,
			'released'  => 0,
			'deferred'  => 0,
		];

		if ( ! SiteConnection::is_connected() ) {
			return $result;
		}

		$rows = $this->queue->claim_rows( $ids );

		$groups = [];
		foreach ( $rows as $index => $row ) {
			if ( ( ( $this->clock )() - $started ) >= $budget_seconds ) {
				foreach ( array_slice( $rows, $index ) as $unprocessed ) {
					$this->queue->release( (int) $unprocessed['id'] );
					$result['released']++;
				}
				return $result;
			}

			$items = json_decode( (string) $row['payload'], true );
			if ( ! is_array( $items ) || ! $items ) {
				$this->queue->fail( (int) $row['id'], 'invalid_stored_payload' );
				$result['failed']++;
				continue;
			}

			$this->add_row_to_groups( $groups, $row, $items );
		}

		foreach ( $groups as $group ) {
			if ( ( ( $this->clock )() - $started ) >= $budget_seconds ) {
				foreach ( $group['rows'] as $group_row ) {
					$this->queue->release( $group_row['id'] );
					$result['released']++;
				}
				continue;
			}
			if ( $this->held_since_claim( $group, $result ) ) {
				continue;
			}

			$this->push_language_rows( (string) $group['language'], $group['rows'], $result, (bool) $group['retranslate'], self::group_purpose( $group ) );
		}

		// Rows this pass left waiting for a time need a drain at that time; a pass that left none plans nothing.
		if ( $result['failed'] > 0 || $result['deferred'] > 0 ) {
			$this->schedule_wake();
		}

		return $result;
	}

	/**
	 * Bucket one claimed push row into its language + retranslate group. Rows
	 * carrying the retranslate flag are kept in a separate batch so the
	 * forced-overwrite flag applies only to the pages the operator asked to
	 * refresh.
	 *
	 * @param array $groups Groups keyed by language and flag, mutated in place.
	 * @param array $row    One claimed push row.
	 * @param array $items  The row's decoded push items.
	 */
	/**
	 * Give every item the fingerprint this site computes for it in the given
	 * target language, dropping empty items and repeats of the same
	 * fingerprint.
	 *
	 * @param string      $language    Target language of the items.
	 * @param array       $items       Items with markerPayload and contextKind.
	 * @param string|null $source_lang Source locale; the site default when null.
	 * @param array|null  $ai_settings Model profile; the language's when null.
	 */
	public function stamp_hashes( string $language, array $items, ?string $source_lang = null, ?array $ai_settings = null ): array {
		$source_lang = $source_lang ?? TranslationProxySettings::default_locale();
		$ai_settings = $ai_settings ?? TranslationProxySettings::ai_settings( $language );
		$site_id     = Sites::registered_id();
		$stamped     = [];
		$seen        = [];

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$marker_payload = (string) ( $item['markerPayload'] ?? '' );
			$context_kind   = (string) ( $item['contextKind'] ?? TranslationFingerprint::CONTEXT_KIND_TEXT_FLOW );
			if ( '' === $marker_payload ) {
				continue;
			}
			$hash = TranslationFingerprint::compute_hash( $marker_payload, $source_lang, $language, $context_kind, $ai_settings );
			if ( isset( $seen[ $hash ] ) ) {
				continue;
			}
			$seen[ $hash ] = true;
			$item['cache'] = [
				'siteId' => $site_id,
				'hash'   => $hash,
			];
			$stamped[]     = $item;
		}

		return $stamped;
	}

	public static function title_item( string $title ): ?array {
		$title = trim( $title );
		if ( '' === $title ) {
			return null;
		}

		return [
			'groupId'       => 'seo:' . self::TITLE_CONTEXT_KEY,
			'markerPayload' => self::TITLE_MARKER . $title,
			'contextKey'    => self::TITLE_CONTEXT_KEY,
			'contextKind'   => TranslationFingerprint::CONTEXT_KIND_ATTRIBUTE,
		];
	}

	/** The purpose a group's job carries: the one its rows were made for, none for visitor and manual work. */
	private static function group_purpose( array $group ): ?string {
		return '' !== (string) ( $group['purpose'] ?? '' ) ? (string) $group['purpose'] : null;
	}

	private function add_row_to_groups( array &$groups, array $row, array $items ): void {
		$language    = (string) $row['language'];
		$retranslate = ! empty( $row['retranslate'] );
		$visitor     = self::MISS_OBJECT_TYPE === (string) ( $row['object_type'] ?? '' );
		// A row's own purpose decides: a visitor's page that is retried unattended is background work, and a real visitor clears the purpose when taking the row.
		$stored      = (string) ( $row['purpose'] ?? '' );
		$purpose     = in_array( $stored, [ self::BACKGROUND_PURPOSE, self::SPINE_PURPOSE, self::FILL_PURPOSE ], true ) ? $stored : '';
		$front       = self::SPINE_PURPOSE === $purpose && self::SPINE_FRONT_PRIORITY === (int) ( $row['priority'] ?? 0 );
		$key         = $language . '|' . ( $retranslate ? '1' : '0' ) . '|' . ( $visitor ? 'v' : 'b' ) . '|' . $purpose . ( $front ? '|front' : '' );

		if ( ! isset( $groups[ $key ] ) ) {
			$groups[ $key ] = [
				'language'    => $language,
				'retranslate' => $retranslate,
				'visitor'     => $visitor,
				'purpose'     => $purpose,
				'rows'        => [],
			];
		}

		$groups[ $key ]['rows'][] = [
			'id'          => (int) $row['id'],
			'items'       => $items,
			'url'         => (string) ( $row['url'] ?? '' ),
			'page_title'  => (string) ( $row['page_title'] ?? '' ),
			'object_type' => (string) ( $row['object_type'] ?? '' ),
			'object_id'   => (int) ( $row['object_id'] ?? 0 ),
			'retranslate' => $retranslate,
			'only_these'  => ! empty( $row['only_these'] ),
			'purpose'     => $purpose,
		];
	}

	/**
	 * Acquire an inline-drain slot. A transient counter caps concurrent
	 * inline drains; the TTL frees slots of crashed requests.
	 */
	public static function acquire_inline_slot(): bool {
		$count = (int) get_transient( self::INLINE_SLOT_TRANSIENT );
		if ( $count >= self::INLINE_MAX_CONCURRENT ) {
			return false;
		}

		return set_transient( self::INLINE_SLOT_TRANSIENT, $count + 1, self::INLINE_SLOT_TTL_SECONDS );
	}

	/**
	 * Run the inline fast-path for the given rows after the response is
	 * flushed, on a server that can flush first (PHP-FPM, LiteSpeed);
	 * everywhere else the already fired spawn_cron owns the work. Returns the
	 * chosen mode for tests.
	 *
	 * @param int[]         $ids            Queue rows to drain.
	 * @param callable|null $after_response fn( callable $work ): void; the server's own when null.
	 */
	public static function schedule_inline_drain( array $ids, ?callable $after_response = null ): string {
		$after_response ??= AfterResponse::runner();
		if ( null === $after_response ) {
			return 'cron';
		}

		if ( ! self::acquire_inline_slot() ) {
			return 'capped';
		}

		$after_response(
			static function () use ( $ids ): void {
				try {
					( new self() )->drain_rows( array_map( 'intval', $ids ) );
				} finally {
					self::release_inline_slot();
				}
			}
		);

		return 'inline';
	}

	public static function release_inline_slot(): void {
		$count = (int) get_transient( self::INLINE_SLOT_TRANSIENT );
		if ( $count > 1 ) {
			set_transient( self::INLINE_SLOT_TRANSIENT, $count - 1, self::INLINE_SLOT_TTL_SECONDS );
		} else {
			delete_transient( self::INLINE_SLOT_TRANSIENT );
		}
	}

	/**
	 * Queue status per language plus completion flags — the "indexing n/m"
	 * source of truth for the admin UI.
	 */
	public function status(): array {
		return $this->queue->with_snapshot( fn (): array => $this->queue_status() );
	}

	/** Runs a read-only pass over the queue against one load of it. */
	public function with_queue_snapshot( callable $read ) {
		return $this->queue->with_snapshot( $read );
	}

	private function queue_status(): array {
		$counts    = $this->queue->counts();
		$reported  = get_option( self::REPORTED_OPTION, [] );
		$reported  = is_array( $reported ) ? $reported : [];
		$rows      = $this->queue->list_rows();
		$indexed   = [];
		$progress  = [];
		$languages = [];
		$fill      = FillCursor::running_pass( $this->queue );

		// Progress counts the pages indexing covers, once each per language. A
		// page only a visitor opened (miss rows alone, no index or read row)
		// still translates but never holds its language back from complete; a
		// miss row standing in for an indexed page counts only while no page
		// row exists for that page and language.
		$page_rows = [];
		$canonical = [];
		foreach ( array_merge( $rows, $this->queue->read_rows() ) as $row ) {
			if ( self::MISS_OBJECT_TYPE !== (string) $row['object_type'] ) {
				$url             = $canonical[ $row['url'] ] ??= TranslationUrl::canonicalize( (string) $row['url'] );
				$indexed[ $url ] = true;
				if ( '' !== (string) ( $row['language'] ?? '' ) ) {
					$page_rows[ $url . '|' . (string) $row['language'] ] = true;
				}
			}
		}

		foreach ( $rows as $row ) {
			$language = (string) $row['language'];
			if ( '' === $language ) {
				continue;
			}
			if ( self::MISS_OBJECT_TYPE === (string) $row['object_type'] ) {
				$url = $canonical[ $row['url'] ] ??= TranslationUrl::canonicalize( (string) $row['url'] );
				if ( ! isset( $indexed[ $url ] ) || isset( $page_rows[ $url . '|' . $language ] ) ) {
					continue;
				}
			}

			$progress[ $language ] = $progress[ $language ] ?? [
				'translated' => 0,
				'dead'       => 0,
				'total'      => 0,
			];
			$progress[ $language ]['total']++;
			if ( IndexQueue::STATUS_DEAD === (string) $row['status'] ) {
				$progress[ $language ]['dead']++;
			} elseif ( ! empty( $row['translated'] ) ) {
				$progress[ $language ]['translated']++;
				if ( isset( $fill['ready'][ $language ] ) && $row['object_id'] > 0 && self::MISS_OBJECT_TYPE !== $row['object_type'] ) {
					++$fill['ready'][ $language ];
				}
			}
		}

		$first_pass_done     = (int) get_option( self::FIRST_PASS_OPTION, 0 ) > 0;
		$languages_with_pages = 0;
		$languages_settled    = 0;
		$any_translated       = false;
		foreach ( $counts as $language => $count ) {
			$language_progress      = $progress[ $language ] ?? [
				'translated' => 0,
				'dead'       => 0,
				'total'      => 0,
			];
			$settled                = $language_progress['total'] > 0
				&& $language_progress['translated'] + $language_progress['dead'] >= $language_progress['total'];
			if ( $language_progress['total'] > 0 ) {
				++$languages_with_pages;
				$languages_settled += $settled ? 1 : 0;
				$any_translated     = $any_translated || $language_progress['translated'] > 0;
			}
			$languages[ $language ] = $count + [
				'complete'      => $this->is_language_complete( $count ),
				'reported'      => in_array( $language, $reported, true ),
				'ready'         => $language_progress['translated'],
				'readyTotal'    => $language_progress['total'],
				'readyComplete' => $settled,
			];
		}
		$rate_limited = array_filter( $languages, static fn ( array $count ): bool => ( $count['held_reasons'][ self::OWN_KEY_RATE_LIMITED ] ?? 0 ) > 0 );
		if ( $rate_limited ) {
			foreach ( $this->queue->held_until_by_language( self::OWN_KEY_RATE_LIMITED ) as $language => $wait ) {
				if ( isset( $rate_limited[ $language ] ) ) {
					$languages[ $language ]['key_wait'] = $wait;
				}
			}
		}
		// The first pass is over once every language with pages has nothing in
		// flight and at least one of them translated something.
		$all_settled = $languages_with_pages > 0 && $languages_settled === $languages_with_pages && $any_translated;
		if ( $all_settled && ! $first_pass_done ) {
			update_option( self::FIRST_PASS_OPTION, time(), false );
			$first_pass_done = true;
		}

		return [
			'firstPassDone'      => $first_pass_done,
			'languages'          => $languages,
			'read'               => $this->queue->read_counts(),
			'changedPages'       => $this->queue->changed_since_read_count(),
			'scan'               => $this->queue->read_scan_progress(),
			'drainScheduled'     => (bool) wp_next_scheduled( self::DRAIN_HOOK ),
			'scheduledTasksLate' => $this->scheduled_tasks_late( $counts ),
			'lastRun'            => $this->last_drain_run(),
			'failed'             => $this->failed_items_for_status(),
			'fill'               => $fill,
		];
	}

	/**
	 * True when push rows are waiting but the drain is not being serviced: our
	 * own event is not scheduled at all, is overdue by more than two intervals,
	 * or the last drain ran more than the stale window ago. A broken WP-Cron
	 * shows up here even when the event was never left scheduled, which a plain
	 * overdue check misses. Rows still waiting for extraction do not count: the
	 * admin tab extracts them, not a scheduled task, and the page list already
	 * says so per language.
	 */
	public function scheduled_tasks_late( array $counts ): bool {
		if ( ! SiteConnection::is_connected() || ! $this->has_pending( $counts ) ) {
			return false;
		}

		// A drain that ran inside the stale window means the work is moving,
		// whether a scheduled event, a page hit or the loopback kick ran it;
		// a host with no cron at all is not late while its kicks keep draining.
		$last_run = $this->last_drain_run();
		if ( null !== $last_run && $last_run > time() - self::LAST_DRAIN_STALE_SECONDS ) {
			return false;
		}

		$next = wp_next_scheduled( self::DRAIN_HOOK );
		if ( false === $next ) {
			return true;
		}

		if ( (int) $next <= time() - self::SCHEDULED_LATE_INTERVALS * self::RESCHEDULE_DELAY_SECONDS ) {
			return true;
		}

		return null !== $last_run;
	}

	private function last_drain_run(): ?int {
		$stored = (int) get_option( self::LAST_DRAIN_OPTION, 0 );

		return $stored > 0 ? $stored : null;
	}

	/**
	 * Dead rows shaped for the admin UI: camelCase object fields, the page url,
	 * and the stored failure reason.
	 */
	private function failed_items_for_status(): array {
		return array_map(
			static function ( array $item ): array {
				return [
					'id'         => (string) $item['id'],
					'language'   => (string) $item['language'],
					'url'        => (string) $item['url'],
					'reason'     => (string) $item['reason'],
					'objectType' => (string) $item['object_type'],
					'objectId'   => (string) $item['object_id'],
					'attempts'   => (int) $item['attempts'],
				];
			},
			$this->queue->failed_items()
		);
	}

	/**
	 * Opens a job for the language. On failure the reason is returned for display.
	 *
	 * @return array{id:string,reason:string}
	 */
	private function create_job( string $language, ?string $purpose = null, int $timeout = self::JOB_POST_TIMEOUT_SECONDS, ?callable $seconds_left = null ): array {
		$request = [
			// The visitor pipeline fingerprints with the site default
			// locale as sourceLang — the warm-up must match it.
			'sourceLang' => TranslationProxySettings::default_locale(),
			'targetLang' => $language,
			'context'    => TranslationContext::build(),
			'aiSettings' => apply_filters( 'translatewp_translation_ai_settings', TranslationProxySettings::ai_settings( $language ) ),
		];
		if ( null !== $purpose ) {
			$request['purpose'] = $purpose;
		}
		$job_body = apply_filters( 'translatewp_translation_job_request_body', $request );

		$response = TranslationProRetry::post(
			'/v1/translation/jobs',
			$job_body,
			$timeout,
			'',
			$seconds_left
		);

		if ( is_wp_error( $response ) ) {
			if ( TranslationProRetry::DEADLINE_SPENT === $response->get_error_code() ) {
				return [
					'id'     => '',
					'reason' => TranslationProRetry::DEADLINE_SPENT,
				];
			}

			$hold = self::service_deferral( $response );
			if ( null !== $hold ) {
				return [
					'id'          => '',
					'reason'      => 'deferred',
					'retry_after' => $hold,
					'cause'       => self::service_hold_reason( $response ),
					'provider'    => self::service_hold_provider( $response ),
				];
			}

			if ( self::SPINE_PURPOSE === $purpose && self::lane_refused( $response ) ) {
				return $this->create_job( $language, null, $timeout, $seconds_left );
			}

			return [
				'id'     => '',
				'reason' => self::job_failure_reason( $response ),
			];
		}

		// Background work runs only where the service says it is background work: no echo, no batch.
		if ( null !== $purpose && ( $response['purpose'] ?? '' ) !== $purpose ) {
			return [
				'id'     => '',
				'reason' => 'purpose_not_echoed',
			];
		}

		return [
			'id'     => sanitize_text_field( (string) ( $response['jobId'] ?? '' ) ),
			'reason' => '',
		];
	}

	private static function error_payload( \WP_Error $error ): array {
		$data = (array) $error->get_error_data();

		return is_array( $data['payload'] ?? null ) ? $data['payload'] : [];
	}

	/** Whether the pages go as ordinary work. */
	private static function lane_refused( \WP_Error $error ): bool {
		$status = (int) ( ( (array) $error->get_error_data() )['status'] ?? 0 );

		return 400 === $status || ( 403 === $status && self::LANE_REFUSED_CODE === (string) ( self::error_payload( $error )['code'] ?? '' ) );
	}

	/**
	 * The seconds the work waits, when the answer is an explicit deferral or a
	 * hold on the site's own provider key; null for anything else. Neither is
	 * charged to the rows.
	 */
	public static function service_deferral( \WP_Error $error ): ?int {
		$data    = (array) $error->get_error_data();
		$payload = is_array( $data['payload'] ?? null ) ? $data['payload'] : [];
		$status  = (int) ( $data['status'] ?? 0 );
		$code    = (string) ( $payload['code'] ?? '' );
		if ( ! ( 429 === $status && self::SERVICE_DEFERRAL_CODE === $code ) && ! ( 409 === $status && in_array( $code, self::OWN_KEY_HOLD_CODES, true ) ) ) {
			return null;
		}

		return self::hold_seconds( $payload['retryAfterSeconds'] ?? null );
	}

	/** Why the service asked the work to wait: its own word for a deferral, the hold code for the site's own key. */
	private static function service_hold_reason( \WP_Error $error ): string {
		$payload = self::error_payload( $error );
		$code    = (string) ( $payload['code'] ?? '' );

		return sanitize_key( in_array( $code, self::OWN_KEY_HOLD_CODES, true ) ? $code : (string) ( $payload['cause'] ?? '' ) );
	}

	/** The provider the service named with a rate limit on the site's own key; empty for any other answer. */
	private static function service_hold_provider( \WP_Error $error ): string {
		$payload = self::error_payload( $error );

		return self::OWN_KEY_RATE_LIMITED === (string) ( $payload['code'] ?? '' ) ? sanitize_key( (string) ( $payload['provider'] ?? '' ) ) : '';
	}

	/**
	 * Holds the site's background work for the time the service asked and puts
	 * the next drain at its end. Nothing in the rows is charged.
	 */
	private function hold_background_work( int $retry_after ): void {
		$this->queue->hold_background( time() + $retry_after );
		self::schedule_drain( $retry_after );
		$this->schedule_wake();
	}

	/** Spine work waits apart from background work, with the reason the service gave, so one never holds the other. */
	private function hold_work( string $purpose, int $retry_after, string $reason = '' ): void {
		if ( self::SPINE_PURPOSE !== $purpose ) {
			$this->hold_background_work( $retry_after );
			return;
		}

		$this->queue->hold_spine( time() + $retry_after, $reason );
		\TranslateWP\Components\ActionLog::record( sprintf( 'The service asked the first translation of the main pages to wait %d seconds (%s)', $retry_after, '' !== $reason ? $reason : 'no reason given' ), 'warning' );
		self::schedule_drain( $retry_after );
		$this->schedule_wake();
	}

	/**
	 * The queue reason for a refused job.
	 */
	public static function job_failure_reason( \WP_Error $error ): string {
		$data    = (array) $error->get_error_data();
		$status  = (int) ( $data['status'] ?? 0 );
		$payload = is_array( $data['payload'] ?? null ) ? $data['payload'] : [];
		$code    = sanitize_key( (string) ( $payload['code'] ?? '' ) );

		if ( 'limit_exceeded' === $code ) {
			return 'quota_exceeded';
		}
		if ( 429 === $status || 'rate_limited' === $code ) {
			return 'rate_limited';
		}

		return 'job_create_failed';
	}

	/**
	 * A drained queue counts as first-pass complete only if something was
	 * actually warmed — an all-dead queue must not end the quota-free window.
	 */
	private function is_language_complete( array $count ): bool {
		return $count['done'] > 0
			&& 0 === $count['pending_extract']
			&& 0 === $count['pending_push']
			&& $count['done'] + $count['dead'] === $count['total'];
	}

	private function has_pending( array $counts ): bool {
		foreach ( $counts as $count ) {
			if ( $count['pending_push'] > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * First-pass completion: languages whose queue fully drained are reported
	 * to the API once (stamps first_pass_completed_at; the API stamps
	 * initial_index_completed_at when every language is done).
	 */
	private function report_completed_languages( array $counts, ?float $deadline = null ): void {
		$reported = get_option( self::REPORTED_OPTION, [] );
		$reported = is_array( $reported ) ? $reported : [];
		$changed  = false;

		foreach ( $counts as $language => $count ) {
			if ( ! $this->is_language_complete( $count ) || in_array( $language, $reported, true )
				|| FillCursor::holds_completion( $this->queue, (string) $language, $count ) ) {
				continue;
			}
			// The report is repeated by the next drain; it does not start once this one's budget is spent.
			if ( $this->out_of_time( $deadline ) ) {
				break;
			}

			$response = SiteRequests::post(
				'/v1/site/index-complete',
				[ 'language' => (string) $language ],
				$this->request_timeout( $deadline )
			);

			if ( ! is_wp_error( $response ) ) {
				\TranslateWP\Components\TranslationProxyRateLimit::complete_first_pass( Sites::registered_id(), (string) $language );
				$reported[] = (string) $language;
				$changed    = true;
			}
		}

		if ( $changed ) {
			update_option( self::REPORTED_OPTION, array_values( $reported ) );
			PageCachePurge::purge_all( 'first_pass_complete' );
		}
	}
}
