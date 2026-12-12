<?php

declare(strict_types=1);

use TranslateWP\Components\PersonalRequest;
use TranslateWP\Entities\Scripts\TranslateWP;
use TranslateWP\Functionality\Endpoints\TranslationJobs;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function pr_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function pr_site( bool $woocommerce = true ): void {
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ],
			'setup'     => [ 'ended' => true ],
			'languages' => [ 'list' => [
				'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
				'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
			] ],
		]
	);
	$GLOBALS['pr_woocommerce'] = $woocommerce;
	$GLOBALS['pr_screen']      = '';
	$GLOBALS['pr_cart_items']  = 0;
	$GLOBALS['pr_cookie_user'] = 0;
	unset( $GLOBALS['wp_test_logged_in'] );
}

function WC() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
	return (object) [ 'cart' => new class() {
		public function is_empty(): bool {
			return 0 === $GLOBALS['pr_cart_items'];
		}
	} ];
}
function is_checkout(): bool {
	return $GLOBALS['pr_woocommerce'] && 'checkout' === $GLOBALS['pr_screen'];
}
function is_account_page(): bool {
	return $GLOBALS['pr_woocommerce'] && 'account' === $GLOBALS['pr_screen'];
}
function is_cart(): bool {
	return $GLOBALS['pr_woocommerce'] && 'cart' === $GLOBALS['pr_screen'];
}
function wc_get_page_permalink( string $page ): string {
	return [ 'cart' => 'https://example.com/cart/', 'checkout' => 'https://example.com/checkout/', 'myaccount' => 'https://example.com/my-account/' ][ $page ] ?? '';
}
function wp_validate_auth_cookie( $cookie = '', $scheme = '' ) {
	unset( $cookie, $scheme );
	return $GLOBALS['pr_cookie_user'] > 0 ? $GLOBALS['pr_cookie_user'] : false;
}

foreach ( [
	[ 'a signed-in user on any page', static function (): void { $GLOBALS['wp_test_logged_in'] = true; }, true ],
	[ 'a guest on the checkout (order received and order pay included)', static function (): void { $GLOBALS['pr_screen'] = 'checkout'; }, true ],
	[ 'a guest on an account screen (lost password included)', static function (): void { $GLOBALS['pr_screen'] = 'account'; }, true ],
	[ 'a guest on a cart with items', static function (): void { $GLOBALS['pr_screen'] = 'cart'; $GLOBALS['pr_cart_items'] = 2; }, true ],
	[ 'a guest on an empty cart', static function (): void { $GLOBALS['pr_screen'] = 'cart'; }, false ],
	[ 'a guest on an ordinary page', static function (): void {}, false ],
] as [ $what, $arrange, $personal ] ) {
	pr_site();
	$arrange();
	pr_check( $personal === PersonalRequest::current(), ( $personal ? 'Personal: ' : 'Not personal: ' ) . $what );
}
pr_site( false );
$GLOBALS['pr_screen'] = 'checkout';
pr_check( false === PersonalRequest::current(), 'Without WooCommerce only a signed-in user makes a page personal' );

pr_site();
$GLOBALS['wp_test_logged_in'] = true;
$data = ( new TranslateWP( 'translatewp', TRANSLATEWP_VERSION ) )->frontend_data();
pr_check( false !== strpos( $data, '"personal":true' ), 'A signed-in page tells the runtime it is personal, got ' . $data );
pr_site();
$data = ( new TranslateWP( 'translatewp', TRANSLATEWP_VERSION ) )->frontend_data();
pr_check( false !== strpos( $data, '"personal":false' ), 'An ordinary page does not, got ' . $data );

$manager_data = static function ( string $screen ): array {
	pr_site();
	$GLOBALS['wp_test_logged_in']    = true;
	$GLOBALS['wp_test_current_user'] = 3;
	$GLOBALS['wp_test_caps']         = [ 'manage_options' ];
	$GLOBALS['pr_screen']            = $screen;
	$data = ( new TranslateWP( 'translatewp', TRANSLATEWP_VERSION ) )->frontend_data();
	$GLOBALS['wp_test_current_user'] = 0;
	$GLOBALS['wp_test_caps']         = [];

	return json_decode( substr( $data, strpos( $data, '{' ), -1 ), true );
};
$ordinary = $manager_data( '' );
pr_check( true === $ordinary['context']['personal'] && true === $ordinary['can']['edit'] && true === $ordinary['canManage'] && array_key_exists( 'page_object', $ordinary['context'] ), 'A manager on an ordinary page keeps the editor and edit mode' );
foreach ( [ 'checkout', 'account' ] as $screen ) {
	$shop = $manager_data( $screen );
	pr_check( [ 'edit' => false, 'retranslate' => false, 'settings' => false, 'lexicon' => false ] === $shop['can'] && false === $shop['canManage'], "A manager on the $screen screen gets no editor" );
	pr_check( ! array_key_exists( 'page_object', $shop['context'] ) && ! array_key_exists( 'settings_revision', $shop['context'] ), "Edit mode does not open on the $screen screen" );
}

foreach ( [
	[ 'https://example.com/de/checkout/order-received/12/?key=wc_order_x', 0, true, 'an order-received address in a language' ],
	[ 'https://example.com/my-account/orders/', 0, true, 'an account endpoint' ],
	[ 'https://example.com/de/cart/', 0, true, 'the cart' ],
	[ 'https://example.com/de/about/', 7, true, 'any page from a signed-in browser' ],
	[ 'https://example.com/de/about/', 0, false, 'an ordinary page from a guest' ],
	[ 'https://example.com/checkout-guide/', 0, false, 'a page whose address only starts like the checkout' ],
	[ '', 0, false, 'a request that names no page' ],
] as [ $url, $user, $refused, $what ] ) {
	pr_site();
	$GLOBALS['pr_cookie_user'] = $user;
	pr_check( $refused === PersonalRequest::proxy_write( $url ), ( $refused ? 'Refused: ' : 'Taken: ' ) . $what );
}

$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
foreach ( [ 'miss', 'create-job', 'push-batch' ] as $route ) {
	pr_site();
	$GLOBALS['pr_cookie_user'] = 7;
	$answer = $jobs->personal_writes_check( new WP_REST_Request( 'POST', '/translatewp/v1/translation/' . $route, [ 'url' => 'https://example.com/de/about/' ], [], '' ) );
	pr_check( is_wp_error( $answer ) && 'personal_page' === $answer->get_error_code() && 403 === ( $answer->get_error_data()['status'] ?? 0 ), "The $route write from a signed-in browser is refused" );
}
pr_site();
$routes = [];
foreach ( $jobs->define_endpoints() as $endpoint ) {
	$routes[ $endpoint->getPath() ] = $endpoint;
}
foreach ( [ 'miss', 'create-job', 'push-batch' ] as $route ) {
	$callback = isset( $routes[ $route ] ) ? $routes[ $route ]->getPermissionCallback() : null;
	pr_check( is_array( $callback ) && 'personal_writes_check' === $callback[1], "The $route route asks the personal check" );
}
pr_check( true === $jobs->personal_writes_check( new WP_REST_Request( 'POST', '/translatewp/v1/translation/miss', [ 'url' => 'https://example.com/de/about/' ], [], '' ) ), 'A guest\'s write for an ordinary page is taken' );

if ( $failures > 0 ) {
	fwrite( STDERR, "PersonalRequestTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "PersonalRequestTest passed\n";
