<?php

namespace TranslateWP\Functionality;

use TranslateWP\Components\LanguageUrl;
use TranslateWP\Components\PersonalRequest;

/**
 * The template phrases of personal shop pages (account, cart, checkout, orders)
 * come from WordPress.org language packs: installed for every translation
 * language at language save and daily, never on a visitor request, and loaded
 * for the woocommerce and default text domains on such a request only. Nothing
 * of a personal page leaves the site.
 */
class TemplatePacks {

	public const HOOK    = 'translatewp_template_packs';
	public const OPTION  = 'translatewp_template_packs';
	private const STORE  = '/wc/store';

	public function __construct( $plugin_name = '', $plugin_version = '' ) {
		unset( $plugin_name, $plugin_version );
		add_action( 'translatewp_languages_saved', [ self::class, 'schedule_install' ] );
		add_action( self::HOOK, [ self::class, 'install' ] );
		add_action( 'init', [ self::class, 'schedule_next' ] );
		add_action( 'wp', [ self::class, 'load_for_request' ] );
		add_filter( 'rest_pre_dispatch', [ self::class, 'load_for_store_api' ], 10, 3 );
	}

	public static function schedule_install(): void {
		wp_schedule_single_event( time(), self::HOOK );
	}

	/** Packs follow WooCommerce and WordPress.org updates: a run a day while the shop is there. */
	public static function schedule_next(): void {
		if ( function_exists( 'WC' ) && false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + DAY_IN_SECONDS, self::HOOK );
		}
	}

	/**
	 * Installs or updates the core and WooCommerce packs of every translation
	 * language that WordPress.org translates, and records what each language has.
	 *
	 * @param array|null $installer Test seam: callables available(), core(string), woocommerce(string, string).
	 */
	public static function install( ?array $installer = null ): void {
		if ( ! function_exists( 'WC' ) ) {
			return;
		}
		$installer = $installer ?? self::wordpress_installer();
		$available = (array) call_user_func( $installer['available'] );
		$version   = (string) WC()->version;
		$state     = [];
		foreach ( Indexer::target_languages( null ) as $code ) {
			$code = (string) $code;
			$wp   = self::wp_locale( $code, $available );
			if ( '' === $wp ) {
				$state[ $code ] = [
					'wp_locale' => '',
					'at' => time(),
				];
				continue;
			}
			// A download that fails keeps the pack already installed: what a language has is what is on disk.
			call_user_func( $installer['core'], $wp );
			call_user_func( $installer['woocommerce'], $wp, $version );
			$state[ $code ] = [
				'wp_locale'   => $wp,
				'core'        => self::installed( self::files( $wp )['default'] ),
				'woocommerce' => self::installed( self::files( $wp )['woocommerce'] ),
				'at'          => time(),
			];
		}
		update_option( self::OPTION, $state, false );
		self::schedule_next();
	}

	/**
	 * The WordPress.org locale for a translation language: the exact region,
	 * then the language's own (de_DE, lv), then the only one there is (he_IL).
	 *
	 * @param string               $code      The translation language.
	 * @param array<string, mixed> $available WordPress.org locales, keyed.
	 */
	public static function wp_locale( string $code, array $available ): string {
		$parts  = explode( '-', strtolower( $code ), 2 );
		$lang   = $parts[0];
		$region = $parts[1] ?? '';
		if ( '' !== $region ) {
			$exact = $lang . '_' . strtoupper( $region );

			return isset( $available[ $exact ] ) ? $exact : '';
		}
		foreach ( [ $lang . '_' . strtoupper( $lang ), $lang ] as $candidate ) {
			if ( isset( $available[ $candidate ] ) ) {
				return $candidate;
			}
		}
		$same = array_values( array_filter( array_map( 'strval', array_keys( $available ) ), static fn ( string $key ): bool => strtolower( explode( '_', $key )[0] ) === $lang ) );

		return 1 === count( $same ) ? $same[0] : '';
	}

	/** On a personal request in a translation language, the template phrases in that language. */
	public static function load_for_request(): void {
		$checkout_call = isset( $_GET['wc-ajax'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only names the request kind.
		if ( ! $checkout_call && ! PersonalRequest::current() ) {
			return;
		}
		self::load( $checkout_call ? LanguageUrl::visitor_locale() : LanguageUrl::requested_locale() );
	}

	/**
	 * The Store API's cart and checkout answers, in the visitor's language.
	 *
	 * @param mixed            $result  Passed through.
	 * @param mixed            $server  Unused.
	 * @param \WP_REST_Request $request The request.
	 * @return mixed
	 */
	public static function load_for_store_api( $result, $server, $request ) {
		unset( $server );
		if ( is_object( $request ) && method_exists( $request, 'get_route' ) && 0 === strpos( (string) $request->get_route(), self::STORE ) ) {
			self::load( LanguageUrl::visitor_locale() );
		}

		return $result;
	}

	/** Swaps the woocommerce and default text domains to the language's installed pack, for this request. */
	public static function load( string $code ): bool {
		$state = get_option( self::OPTION, [] );
		$wp    = is_array( $state ) ? (string) ( $state[ $code ]['wp_locale'] ?? '' ) : '';
		if ( '' === $code || '' === $wp ) {
			return false;
		}
		$locale = determine_locale();
		$loaded = [];
		foreach ( self::files( $wp ) as $domain => $file ) {
			if ( ! self::installed( $file ) ) {
				continue;
			}
			unload_textdomain( $domain, true );
			// Filed under the request's own locale: WordPress reads a domain in its current locale, which other plugins' loading resets.
			if ( load_textdomain( $domain, $file, $locale ) ) {
				$loaded[ $domain ] = true;
			}
		}
		if ( $loaded ) {
			add_filter(
				'load_script_translation_file',
				static fn ( $file, $handle, $domain ) => self::script_file( (string) $file, (string) $domain, $locale, $wp, $loaded ),
				10,
				3
			);
		}

		return [] !== $loaded;
	}

	/**
	 * The pack's file of a script's phrases (blocks cart and checkout): WordPress
	 * names it after the current locale, which stays the site's.
	 *
	 * @param string              $file   The file WordPress looks for.
	 * @param string              $domain The script's text domain.
	 * @param string              $locale The request's own locale.
	 * @param string              $wp     The pack's locale.
	 * @param array<string, bool> $loaded The domains whose packs are loaded.
	 */
	public static function script_file( string $file, string $domain, string $locale, string $wp, array $loaded ): string {
		if ( '' === $file || empty( $loaded[ $domain ] ) ) {
			return $file;
		}
		$from = 'default' === $domain ? $locale . '-' : $domain . '-' . $locale . '-';
		$to   = 'default' === $domain ? $wp . '-' : $domain . '-' . $wp . '-';
		$name = basename( $file );

		return 0 === strpos( $name, $from ) ? dirname( $file ) . '/' . $to . substr( $name, strlen( $from ) ) : $file;
	}

	/**
	 * Where WordPress keeps a locale's core and WooCommerce packs.
	 *
	 * @return array{default: string, woocommerce: string}
	 */
	private static function files( string $wp ): array {
		return [
			'default'     => WP_LANG_DIR . '/' . $wp . '.mo',
			'woocommerce' => WP_LANG_DIR . '/plugins/woocommerce-' . $wp . '.mo',
		];
	}

	private static function installed( string $mo ): bool {
		return is_readable( $mo ) || is_readable( substr( $mo, 0, -3 ) . '.l10n.php' );
	}

	/** WordPress's own translation installers. */
	private static function wordpress_installer(): array {
		require_once ABSPATH . 'wp-admin/includes/translation-install.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		return [
			'available'   => static fn (): array => (array) wp_get_available_translations(),
			'core'        => static fn ( string $wp ): bool => wp_download_language_pack( $wp ) === $wp,
			'woocommerce' => static function ( string $wp, string $version ): bool {
				static $packs = null;
				if ( null === $packs ) {
					$api   = translations_api(
                        'plugins',
                        [
							'slug' => 'woocommerce',
							'version' => $version,
						]
                    );
					$packs = is_wp_error( $api ) ? [] : (array) ( $api['translations'] ?? [] );
				}
				foreach ( $packs as $pack ) {
					if ( ( $pack['language'] ?? '' ) !== $wp ) {
						continue;
					}
					$result = ( new \Language_Pack_Upgrader( new \Automatic_Upgrader_Skin() ) )->bulk_upgrade(
						[
							(object) [
								'type'       => 'plugin',
								'slug'       => 'woocommerce',
								'language'   => $wp,
								'version'    => $pack['version'] ?? $version,
								'package'    => $pack['package'] ?? '',
								'autoupdate' => true,
							],
						],
						[ 'clear_update_cache' => false ]
					);

					return is_array( $result ) && ! empty( $result[0] ) && ! is_wp_error( $result[0] );
				}

				return false;
			},
		];
	}
}
