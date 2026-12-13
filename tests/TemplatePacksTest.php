<?php

declare(strict_types=1);

// Template phrases on personal shop pages come from WordPress.org language
// packs: installed for each translation language, loaded on personal requests.

use TranslateWP\Components\LanguageUrl;
use TranslateWP\Functionality\TemplatePacks;

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}
$lang_dir = sys_get_temp_dir() . '/twp-template-packs-' . getmypid();
define( 'WP_LANG_DIR', $lang_dir );

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

$failures = 0;
function tp_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function WC() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
	return (object) [ 'version' => '10.7.0', 'cart' => null ];
}
function is_checkout(): bool {
	return false;
}
function is_account_page(): bool {
	return false;
}
function is_cart(): bool {
	return false;
}
function determine_locale(): string {
	return 'en_US';
}
function unload_textdomain( string $domain, bool $reloadable = false ): bool {
	$GLOBALS['tp_unloaded'][] = $domain;
	return true;
}
function load_textdomain( string $domain, string $mofile, ?string $locale = null ): bool {
	$GLOBALS['tp_loaded'][ $domain ] = [ basename( $mofile ), $locale ];
	return true;
}

// WordPress's pot reader and MO writer, as far as the packs use them.
class PO {
	public $entries = [];
	public function import_from_file( string $file ): bool {
		foreach ( (array) json_decode( (string) file_get_contents( $file ), true ) as $entry ) {
			$this->entries[] = (object) ( $entry + [ 'context' => null, 'plural' => null, 'references' => [] ] );
		}
		return true;
	}
}
class Translation_Entry {
	public $args;
	public function __construct( array $args ) {
		$this->args = $args;
	}
}
class MO {
	public $headers = [];
	public $entries = [];
	public function set_headers( array $headers ): void {
		$this->headers = $headers;
	}
	public function add_entry( Translation_Entry $entry ): void {
		$this->entries[] = $entry->args;
	}
	public function export_to_file( string $file ): bool {
		return false !== file_put_contents( $file, (string) json_encode( [ 'headers' => $this->headers, 'entries' => $this->entries ] ) );
	}
}
function _x( string $text, string $context ): string {
	return 'pack:' . $context . ':' . $text;
}
function wp_localize_script( string $handle, string $name, array $data ): bool {
	$GLOBALS['tp_localized'][ $handle ][ $name ] = $data;
	return true;
}
if ( ! function_exists( 'wp_mkdir_p' ) ) {
	function wp_mkdir_p( string $dir ): bool {
		return is_dir( $dir ) || mkdir( $dir, 0777, true );
	}
}

function tp_site(): void {
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ],
			'setup'     => [ 'ended' => true ],
			'languages' => [ 'list' => [
				'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
				'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
				'lv' => [ 'locale' => 'lv', 'slug' => 'lv', 'active' => true, 'default' => false ],
				'tlh' => [ 'locale' => 'tlh', 'slug' => 'tlh', 'active' => true, 'default' => false ],
			] ],
		]
	);
	if ( isset( $GLOBALS['tp_state'] ) ) {
		update_option( TemplatePacks::OPTION, $GLOBALS['tp_state'] );
	}
	$GLOBALS['tp_loaded']   = [];
	$GLOBALS['tp_unloaded'] = [];
	unset( $GLOBALS['wp_test_logged_in'], $_GET['wc-ajax'], $_SERVER['HTTP_REFERER'], $_COOKIE[ LanguageUrl::CHOICE_COOKIE ] );
	LanguageUrl::set_requested_locale( '' );
}

// The WordPress.org locale of a translation language.
$available = array_fill_keys( [ 'de_DE', 'de_CH', 'lv', 'pt_BR', 'pt_PT', 'he_IL', 'zh_CN', 'zh_TW', 'fr_FR' ], [] );
foreach ( [ 'de' => 'de_DE', 'lv' => 'lv', 'pt-br' => 'pt_BR', 'he' => 'he_IL', 'zh' => '', 'fr-ca' => '', 'tlh' => '', 'de-ch' => 'de_CH' ] as $code => $expected ) {
	tp_check( $expected === TemplatePacks::wp_locale( $code, $available ), "{$code} maps to '{$expected}', got '" . TemplatePacks::wp_locale( $code, $available ) . "'" );
}

// Install: every translation language WordPress.org translates; what a language has is what is on disk, so a failed download keeps the pack installed.
tp_site();
@mkdir( $lang_dir . '/plugins', 0777, true );
touch( $lang_dir . '/plugins/woocommerce-de_DE.mo' );
$asked     = [];
$installer = [
	'available'   => static fn (): array => $available,
	'pot'         => static fn (): string => '',
	'shared'      => static function (): ?array { throw new RuntimeException( 'no shared pack is asked for without a pot' ); },
	'core'        => static function ( string $wp ) use ( &$asked, $lang_dir ): bool {
		$asked[] = 'core:' . $wp;
		if ( 'de_DE' !== $wp ) {
			return false;
		}
		touch( $lang_dir . '/' . $wp . '.l10n.php' );
		return true;
	},
	'woocommerce' => static function ( string $wp, string $version ) use ( &$asked, $lang_dir ): bool {
		$asked[] = 'woocommerce:' . $wp . '@' . $version;
		if ( 'lv' !== $wp ) {
			return false;
		}
		touch( $lang_dir . '/plugins/woocommerce-lv.mo' );
		return true;
	},
];
TemplatePacks::install( $installer );
$state             = get_option( TemplatePacks::OPTION );
$GLOBALS['tp_state'] = $state;
tp_check( [ 'core:de_DE', 'woocommerce:de_DE@10.7.0', 'core:lv', 'woocommerce:lv@10.7.0' ] === $asked, 'asks WordPress.org for each translatable language and the running WooCommerce, got ' . wp_json_encode( $asked ) );
tp_check( [ 'de_DE', true, true ] === [ $state['de']['wp_locale'] ?? null, $state['de']['core'] ?? null, $state['de']['woocommerce'] ?? null ], 'de: core installed, the WooCommerce pack kept after a failed download, got ' . wp_json_encode( $state['de'] ?? null ) );
tp_check( [ 'lv', false, true ] === [ $state['lv']['wp_locale'] ?? null, $state['lv']['core'] ?? null, $state['lv']['woocommerce'] ?? null ], 'lv: only what landed on disk, got ' . wp_json_encode( $state['lv'] ?? null ) );
tp_check( abs( (int) wp_next_scheduled( TemplatePacks::HOOK ) - ( time() + DAY_IN_SECONDS ) ) <= 5, 'the next run is a day out, got ' . wp_json_encode( wp_next_scheduled( TemplatePacks::HOOK ) ) );
tp_check( '' === ( $state['tlh']['wp_locale'] ?? null ) && ! isset( $state['en'] ), 'a language WordPress.org does not translate is recorded without a pack; the site language is not a target' );

// Loading: the language's packs replace the two domains, filed under the request's own locale.
tp_check( TemplatePacks::load( 'de' ) && [ 'default' => [ 'de_DE.mo', 'en_US' ], 'woocommerce' => [ 'woocommerce-de_DE.mo', 'en_US' ] ] === $GLOBALS['tp_loaded'], 'de loads both packs, got ' . wp_json_encode( $GLOBALS['tp_loaded'] ) );
$script = static fn ( string $file, string $domain ): string => (string) apply_filters( 'load_script_translation_file', $file, 'wc-cart-block', $domain );
tp_check( '/l/plugins/woocommerce-de_DE-0a1b.json' === $script( '/l/plugins/woocommerce-en_US-0a1b.json', 'woocommerce' ) && '/l/de_DE-9f8e.json' === $script( '/l/en_US-9f8e.json', 'default' ), 'the scripts\' phrases (blocks cart and checkout) come from the same packs' );
tp_check( '/l/plugins/elementor-en_US-0a1b.json' === $script( '/l/plugins/elementor-en_US-0a1b.json', 'elementor' ), 'other plugins\' script phrases are left alone' );
tp_check( '/l/plugins/woocommerce-en_US-0a1b.json' === TemplatePacks::script_file( '/l/plugins/woocommerce-en_US-0a1b.json', 'woocommerce', 'en_US', [ 'default' => [ 'lv', '' ] ] ), 'a domain without a loaded pack keeps its file' );
$GLOBALS['tp_localized'] = [];
do_action( 'wp_enqueue_scripts' );
tp_check( 'pack:password strength:Very weak' === ( $GLOBALS['tp_localized']['password-strength-meter']['pwsL10n']['short'] ?? null ) && 'pack:password mismatch:Mismatch' === ( $GLOBALS['tp_localized']['password-strength-meter']['pwsL10n']['mismatch'] ?? null ), 'the password meter, localized before the pack loaded, is given the pack\'s words, got ' . wp_json_encode( $GLOBALS['tp_localized'] ) );
$GLOBALS['tp_loaded'] = [];
tp_check( TemplatePacks::load( 'lv' ) && [ 'woocommerce' ] === array_keys( $GLOBALS['tp_loaded'] ), 'lv loads only the pack it has' );
$GLOBALS['tp_loaded']   = [];
$GLOBALS['tp_unloaded'] = [];
tp_check( ! TemplatePacks::load( 'tlh' ) && ! TemplatePacks::load( '' ) && [] === $GLOBALS['tp_loaded'] && [] === $GLOBALS['tp_unloaded'], 'no pack, or the site language: the phrases stay as they are' );

// Which requests: personal pages in a translation language, the checkout's own calls and the Store API in the visitor's language.
$cases = [
	[ 'a guest on an ordinary page in German', static function (): void { LanguageUrl::set_requested_locale( 'de' ); }, 'load_for_request', null ],
	[ 'a signed-in user on a German page', static function (): void { $GLOBALS['wp_test_logged_in'] = true; LanguageUrl::set_requested_locale( 'de' ); }, 'load_for_request', 'de_DE.mo' ],
	[ 'a signed-in user on a page in the site language', static function (): void { $GLOBALS['wp_test_logged_in'] = true; }, 'load_for_request', null ],
	[ 'a checkout call from a German page', static function (): void { $_GET['wc-ajax'] = 'update_order_review'; $_SERVER['HTTP_REFERER'] = 'https://example.com/de/checkout/'; }, 'load_for_request', 'de_DE.mo' ],
	[ 'a checkout call from a visitor who chose German', static function (): void { $_GET['wc-ajax'] = 'update_order_review'; $_COOKIE[ LanguageUrl::CHOICE_COOKIE ] = 'de'; }, 'load_for_request', 'de_DE.mo' ],
	[ 'a Store API cart call from a German page', static function (): void { $_SERVER['HTTP_REFERER'] = 'https://example.com/de/cart/'; }, '/wc/store/v1/cart', 'de_DE.mo' ],
	[ 'another REST call from a German page', static function (): void { $_SERVER['HTTP_REFERER'] = 'https://example.com/de/cart/'; }, '/wp/v2/posts', null ],
];
foreach ( $cases as [ $what, $arrange, $entry, $expected ] ) {
	tp_site();
	$arrange();
	if ( 'load_for_request' === $entry ) {
		TemplatePacks::load_for_request();
	} else {
		tp_check( 'passed' === TemplatePacks::load_for_store_api( 'passed', null, new WP_REST_Request( 'GET', $entry ) ), 'the Store API answer is passed through' );
	}
	tp_check( $expected === ( $GLOBALS['tp_loaded']['default'][0] ?? null ), $what . ': expected ' . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $GLOBALS['tp_loaded'] ) );
}

tp_site();
LanguageUrl::set_requested_locale( 'lv' );
$_SERVER['HTTP_REFERER']                    = 'https://example.com/de/checkout/';
$_COOKIE[ LanguageUrl::CHOICE_COOKIE ] = 'de';
tp_check( 'lv' === LanguageUrl::visitor_locale(), 'the address\'s own folder wins over the referring page and the last choice' );

// An install or an update brings the packs in at once; afterwards a run a day.
tp_site();
$GLOBALS['wp_test_scheduled'] = [];
update_option( \TranslateWP\Components\Migrations::VERSION_OPTION, '1.1.2' );
\TranslateWP\Components\Migrations::maybe_run();
tp_check( abs( (int) wp_next_scheduled( TemplatePacks::HOOK ) - time() ) <= 5, 'an update runs the packs at once, got ' . wp_json_encode( wp_next_scheduled( TemplatePacks::HOOK ) ) );
$GLOBALS['wp_test_scheduled'] = [];
\TranslateWP\Components\Migrations::maybe_run();
tp_check( false === wp_next_scheduled( TemplatePacks::HOOK ), 'the same version does not again' );

tp_check( in_array( TemplatePacks::OPTION, \TranslateWP\Components\CleanupInventory::INFRASTRUCTURE_OPTIONS, true ), 'uninstall removes what each language has' );

// A language WordPress.org has no WooCommerce pack for: the shared pack the service builds, from the personal pages' phrases.
tp_site();
unset( $GLOBALS['tp_state'] );
$pot = $lang_dir . '/woocommerce.pot.json';
file_put_contents( $pot, (string) json_encode( [
	[ 'singular' => 'Hello %1$s', 'references' => [ 'templates/myaccount/dashboard.php:30' ] ],
	[ 'singular' => '%d item', 'plural' => '%d items', 'references' => [ 'includes/wc-cart-functions.php:12' ] ],
	[ 'singular' => 'Proceed to Checkout', 'references' => [ 'assets/client/blocks/cart.js:1', 'templates/cart/proceed-to-checkout-button.php:20' ] ],
	[ 'singular' => 'Order', 'context' => 'admin screen', 'references' => [ 'includes/admin/class-wc-admin.php:5' ] ],
	[ 'singular' => 'Add to cart', 'references' => [ 'assets/client/blocks/product-button.js:1' ] ],
] ) );
$asks    = [];
$answer  = [ 'state' => 'building', 'retryAfterSeconds' => 3600 ];
$shared  = [
	'available'   => static fn (): array => $available,
	'core'        => static fn (): bool => false,
	'woocommerce' => static fn (): bool => false,
	'pot'         => static fn (): string => $pot,
	'shared'      => static function ( string $code, array $entries ) use ( &$asks, &$answer ): ?array {
		$asks[] = [ $code, $entries ];
		return $answer;
	},
];
TemplatePacks::install( $shared );
$sent = array_column( $asks[0][1] ?? [], 'id' );
tp_check( [ 'tlh' ] === array_column( $asks, 0 ), 'only the language without a WooCommerce pack is asked for, got ' . wp_json_encode( array_column( $asks, 0 ) ) );
tp_check( [ 'Hello %1$s', '%d item', 'Proceed to Checkout', 'Password strength unknown', 'Very weak', 'Weak', 'Medium', 'Strong', 'Mismatch' ] === $sent, 'the personal pages\' phrases and the password meter\'s are sent, nothing else, got ' . wp_json_encode( $sent ) );
tp_check( ! isset( $asks[0][1][0]['scripts'] ) && '%d items' === ( $asks[0][1][1]['plural'] ?? '' ), 'as the service takes them: text, plural and context only' );
tp_check( ! isset( get_option( TemplatePacks::OPTION )['tlh']['shared'] ) && ! TemplatePacks::load( 'tlh' ), 'while it is built the phrases stay as they are' );

$asks   = [];
$answer = [
	'state'        => 'ready',
	'potHash'      => str_repeat( 'a', 64 ),
	'pluralForms'  => 'nplurals=2; plural=(n != 1);',
	'translations' => [ 'Hello %1$s' => [ "nuqneH %1\$s" ], '%d item' => [ '%d Doch', '%d Dochmey' ], 'Proceed to Checkout' => [ 'yIje\'' ], "password strength\4Weak" => [ 'puj' ] ],
];
TemplatePacks::install( $shared );
$woo = json_decode( (string) file_get_contents( $lang_dir . '/translatewp/woocommerce-tlh.mo' ), true );
$core = json_decode( (string) file_get_contents( $lang_dir . '/translatewp/default-tlh.mo' ), true );
$cart = json_decode( (string) file_get_contents( $lang_dir . '/translatewp/woocommerce-tlh-' . md5( 'assets/client/blocks/cart.js' ) . '.json' ), true );
tp_check( [ 'Hello %1$s', '%d item', 'Proceed to Checkout' ] === array_column( $woo['entries'] ?? [], 'singular' ) && 'nplurals=2; plural=(n != 1);' === ( $woo['headers']['Plural-Forms'] ?? '' ), 'the WooCommerce phrases are written as a pack, got ' . wp_json_encode( $woo ) );
tp_check( [ [ 'context' => 'password strength', 'singular' => 'Weak', 'translations' => [ 'puj' ] ] ] === ( $core['entries'] ?? null ), 'the password meter\'s phrase goes to the core pack, got ' . wp_json_encode( $core ) );
tp_check( [ "yIje'" ] === ( $cart['locale_data']['messages']['Proceed to Checkout'] ?? null ) && 1 === count( $cart['locale_data']['messages'] ) - 1, 'the cart script gets its own phrases, as WordPress names the file, got ' . wp_json_encode( $cart ) );
tp_check( TemplatePacks::load( 'tlh' ) && [ 'default' => [ 'default-tlh.mo', 'en_US' ], 'woocommerce' => [ 'woocommerce-tlh.mo', 'en_US' ] ] === $GLOBALS['tp_loaded'], 'the shared pack is loaded like an official one, got ' . wp_json_encode( $GLOBALS['tp_loaded'] ) );
tp_check( $lang_dir . '/translatewp/woocommerce-tlh-0a1b.json' === $script( '/l/plugins/woocommerce-en_US-0a1b.json', 'woocommerce' ), 'and its script phrases come from its folder' );

$asks = [];
TemplatePacks::install( $shared );
tp_check( [] === $asks, 'a ready pack is not asked for again while WooCommerce\'s phrases stay the same' );
file_put_contents( $pot, (string) file_get_contents( $pot ) . ' ' );
TemplatePacks::install( $shared );
tp_check( [ 'tlh' ] === array_column( $asks, 0 ), 'a WooCommerce update asks again' );

array_map( 'unlink', array_merge( glob( $lang_dir . '/translatewp/*' ), glob( $lang_dir . '/plugins/*' ), glob( $lang_dir . '/*.*' ) ) );
rmdir( $lang_dir . '/translatewp' );
rmdir( $lang_dir . '/plugins' );
rmdir( $lang_dir );

if ( $failures > 0 ) {
	fwrite( STDERR, "TemplatePacksTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}
echo "TemplatePacksTest passed\n";
