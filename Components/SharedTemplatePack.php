<?php

namespace TranslateWP\Components;

use TranslateWP\Functionality\TemplatePacks;

/**
 * The WooCommerce template phrases of a language WordPress.org has no pack
 * for: built once by the service from the phrases of the personal shop pages
 * and shared by every site, then written as the same files a WordPress.org
 * pack has (an MO file and one JSON file per script).
 */
class SharedTemplatePack {

	public const DIR = 'translatewp';

	private const SOURCES = [
		'templates/myaccount/',
		'templates/cart/',
		'templates/checkout/',
		'templates/order/',
		'templates/global/form-login',
		'includes/wc-account-functions',
		'includes/class-wc-form-handler',
		'includes/shortcodes/class-wc-shortcode-my-account',
		'includes/shortcodes/class-wc-shortcode-checkout',
		'includes/shortcodes/class-wc-shortcode-cart',
		'includes/class-wc-checkout',
		'includes/class-wc-cart',
		'includes/wc-cart-functions',
		'includes/class-wc-countries',
		'includes/wc-notice-functions',
		'i18n/countries.php',
		'src/StoreApi/',
		'includes/class-wc-frontend-scripts.php',
	];
	private const SCRIPTS = '#^assets/client/blocks/.*(cart|checkout)#';
	private const PLURAL_FORMS = '/^nplurals=([1-6]);\s*plural=[\sn0-9%=!<>&|?:()]+;?$/';

	/**
	 * The entries of the personal shop pages in WooCommerce's own pot, with the scripts that use them.
	 *
	 * @return array<int, array{ctx?: string, id: string, plural?: string, scripts: string[]}>
	 */
	public static function entries( string $pot ): array {
		if ( ! is_readable( $pot ) ) {
			return [];
		}
		if ( ! class_exists( 'PO', false ) ) {
			require_once ABSPATH . WPINC . '/pomo/po.php';
		}
		$po = new \PO();
		if ( ! $po->import_from_file( $pot ) ) {
			return [];
		}
		$entries = [];
		foreach ( $po->entries as $entry ) {
			$paths   = array_map( static fn ( string $ref ): string => (string) preg_replace( '/:\d+$/', '', $ref ), (array) $entry->references );
			$scripts = array_values( array_filter( $paths, static fn ( string $path ): bool => 1 === preg_match( self::SCRIPTS, $path ) ) );
			$wanted  = [] !== $scripts || [] !== array_filter( $paths, static fn ( string $path ): bool => [] !== array_filter( self::SOURCES, static fn ( string $source ): bool => 0 === strpos( $path, $source ) ) );
			if ( ! $wanted || '' === (string) $entry->singular ) {
				continue;
			}
			$entries[] = array_filter(
				[
					'ctx'    => (string) $entry->context,
					'id'     => (string) $entry->singular,
					'plural' => (string) $entry->plural,
				],
				'strlen'
			) + [ 'scripts' => $scripts ];
		}
		foreach ( TemplatePacks::PASSWORD_METER as [ $phrase, $context ] ) {
			$entries[] = [
				'ctx' => $context,
				'id' => $phrase,
				'scripts' => [],
			];
		}

		return $entries;
	}

	/** Changes when WooCommerce's phrases or the choice of them changes: a pack is asked for again then. */
	public static function signature( string $pot ): string {
		return is_readable( $pot ) ? md5( md5_file( $pot ) . wp_json_encode( [ self::SOURCES, self::SCRIPTS, TemplatePacks::PASSWORD_METER ] ) ) : '';
	}

	/** The entries as the service takes them. */
	public static function request_entries( array $entries ): array {
		return array_map( static fn ( array $entry ): array => array_diff_key( $entry, [ 'scripts' => true ] ), $entries );
	}

	/**
	 * Writes a ready pack for the language: the WooCommerce phrases, the
	 * password meter's, and each script's. False when the pack is unusable.
	 *
	 * @param string $code    The translation language.
	 * @param array  $answer  The service's ready answer.
	 * @param array  $entries What entries() gave.
	 */
	public static function write( string $code, array $answer, array $entries ): bool {
		$plural_forms = trim( (string) ( $answer['pluralForms'] ?? '' ) );
		$translations = is_array( $answer['translations'] ?? null ) ? $answer['translations'] : [];
		if ( 1 !== preg_match( self::PLURAL_FORMS, $plural_forms ) || [] === $translations ) {
			return false;
		}
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$woocommerce = self::mo( $code, $plural_forms );
		$core        = self::mo( $code, $plural_forms );
		$scripts     = [];
		foreach ( $entries as $entry ) {
			$key   = ( isset( $entry['ctx'] ) ? $entry['ctx'] . "\4" : '' ) . $entry['id'];
			$forms = $translations[ $key ] ?? null;
			if ( ! is_array( $forms ) || [] === $forms || array_filter( $forms, static fn ( $form ): bool => ! is_string( $form ) ) ) {
				continue;
			}
			$item   = new \Translation_Entry(
				array_filter(
					[
						'context'      => $entry['ctx'] ?? null,
						'singular'     => $entry['id'],
						'plural'       => $entry['plural'] ?? null,
						'translations' => array_values( $forms ),
					]
				)
			);
			$target = in_array( [ $entry['id'], $entry['ctx'] ?? '' ], array_values( TemplatePacks::PASSWORD_METER ), true ) ? $core : $woocommerce;
			$target->add_entry( $item );
			foreach ( $entry['scripts'] ?? [] as $script ) {
				$scripts[ $script ][ $key ] = array_values( $forms );
			}
		}
		$written = $woocommerce->export_to_file( self::file( 'woocommerce', $code ) ) && $core->export_to_file( self::file( 'default', $code ) );
		foreach ( $scripts as $script => $messages ) {
			$data    = [
				'' => [
					'domain' => 'messages',
					'lang' => $code,
					'plural-forms' => $plural_forms,
				],
			] + $messages;
			$written = false !== file_put_contents(
				$dir . '/woocommerce-' . $code . '-' . md5( $script ) . '.json',
				(string) wp_json_encode(
					[
						'domain'      => 'messages',
						'locale_data' => [ 'messages' => $data ],
					]
				)
			) && $written;
		}

		return $written;
	}

	/** The packs written here go with the plugin. */
	public static function delete_files(): void {
		$dir = self::dir();
		foreach ( array_merge( (array) glob( $dir . '/woocommerce-*.mo' ), (array) glob( $dir . '/default-*.mo' ), (array) glob( $dir . '/woocommerce-*.json' ) ) as $file ) {
			wp_delete_file( (string) $file );
		}
		if ( is_dir( $dir ) && [] === array_diff( (array) scandir( $dir ), [ '.', '..' ] ) ) {
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the folder only this plugin writes.
		}
	}

	/** Where a language's built pack of a domain is kept. */
	public static function file( string $domain, string $code ): string {
		return self::dir() . '/' . $domain . '-' . $code . '.mo';
	}

	public static function dir(): string {
		return WP_LANG_DIR . '/' . self::DIR;
	}

	private static function mo( string $code, string $plural_forms ): \MO {
		$mo = new \MO();
		$mo->set_headers(
			[
				'Content-Type' => 'text/plain; charset=UTF-8',
				'Language'     => $code,
				'Plural-Forms' => $plural_forms,
			]
		);

		return $mo;
	}
}
