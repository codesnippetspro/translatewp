<?php

declare(strict_types=1);

// A translated page keeps its visitors and its crawlers in the language: links
// to this site's pages carry the language folder; everything else is left alone.

use TranslateWP\Components\LanguageUrl;
use TranslateWP\Components\LinkLocalizer;
use TranslateWP\Components\PageLinks;
use TranslateWP\Components\TranslationStore;
use TranslateWP\Functionality\CrawlerResponse;
use TranslateWP\Functionality\LanguageRouting;
use TranslateWP\Functionality\LocalizedLinks;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function lk_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

/** The shop's page ids by name, as WooCommerce answers them. */
if ( ! function_exists( 'wc_get_page_id' ) ) {
	function wc_get_page_id( string $page ): int {
		return (int) ( $GLOBALS['wp_test_shop_pages'][ $page ] ?? 0 );
	}
}

/** A site in English with German and Italian on and French set up but switched off, asked for in $locale. */
function lk_request( string $locale = 'de' ): void {
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ],
			'setup'     => [ 'ended' => true ],
			'languages' => [ 'list' => [
				'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
				'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
				'it' => [ 'locale' => 'it', 'slug' => 'it', 'active' => true, 'default' => false ],
				'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => false, 'default' => false ],
			] ],
		]
	);
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
	unset( $GLOBALS['wp_test_doing_ajax'], $GLOBALS['wp_test_doing_cron'], $GLOBALS['wp_test_is_admin'] );
	LinkLocalizer::reset();
	LanguageUrl::set_requested_locale( $locale );
}

function lk_page( string $title, string $status = 'publish', array $meta = [] ): int {
	return (int) wp_insert_post( [ 'post_type' => 'page', 'post_title' => $title, 'post_status' => $status, 'meta_input' => $meta ] );
}

lk_request();
$H = 'https://example.com';

// A link to a page of the site keeps the language of the request, once.
lk_check( $H . '/de/about/' === LinkLocalizer::localize( $H . '/about/' ), 'A page link gets the language folder, got ' . LinkLocalizer::localize( $H . '/about/' ) );
lk_check( $H . '/de/about/' === LinkLocalizer::localize( $H . '/de/about/' ), 'A link already in the language is not prefixed twice' );
lk_check( $H . '/it/about/' === LinkLocalizer::localize( $H . '/it/about/' ), 'A link into another language is left, so the language switcher keeps working' );
lk_check( $H . '/de/' === LinkLocalizer::localize( $H . '/' ), 'The home link gets the folder' );
lk_check( '/de/about/?a=1#top' === LinkLocalizer::localize( '/about/?a=1#top' ), 'A root-relative link stays root-relative with its query and fragment, got ' . LinkLocalizer::localize( '/about/?a=1#top' ) );

// Links that are not pages of this site, or not in this language's gift, are untouched.
foreach ( [
	'https://other.example/about/'            => 'a link to another host',
	'mailto:me@example.com'                   => 'a mail link',
	'tel:+3712'                               => 'a phone link',
	'#top'                                    => 'an anchor',
	'about/team/'                             => 'a relative link without a slash',
	'javascript:void(0)'                      => 'a script link',
	$H . '/wp-admin/post.php?post=1'          => 'the admin',
	$H . '/wp-login.php?action=logout'        => 'the login',
	$H . '/wp-json/wp/v2/pages'               => 'the REST API',
	$H . '/wp-content/uploads/a.pdf'          => 'a file of the site',
	$H . '/guide.pdf'                         => 'a document',
	$H . '/blog/feed/'                        => 'a feed',
	$H . '/shop/?add-to-cart=12'              => 'an add to cart link',
	$H . '/shop/?wc-ajax=get_refreshed_fragments' => 'a shop AJAX link',
	$H . '/?wc-api=paypal'                    => 'a shop callback',
	$H . '/about/?_wpnonce=abc'               => 'a link with a nonce',
	$H . '/fr/about/'                         => 'a link into a language that is switched off',
] as $link => $what ) {
	lk_check( $link === LinkLocalizer::localize( $link ), "Untouched: $what, got " . LinkLocalizer::localize( $link ) );
}

// The query string and the fragment go back byte for byte.
foreach ( [ '/about/?b=2&a=1&a=3&x#frag', '/about/?q=a%20b&amp;c=d', '/about/?empty=&flag', '/about/#only-fragment' ] as $link ) {
	$expected = '/de' . $link;
	lk_check( $expected === LinkLocalizer::localize( $link ), "The query bytes of $link are kept, got " . LinkLocalizer::localize( $link ) );
}
lk_check( $H . '/de/about/?z=1&z=2#t' === LinkLocalizer::localize( $H . '/about/?z=1&z=2#t' ), 'An absolute link keeps duplicate keys and its fragment' );

// A site that lives in a folder: root-relative links are read against the origin, and only the site's own folder is touched.
lk_request();
$GLOBALS['wp_test_home_url'] = $H . '/blog';
LinkLocalizer::reset();
$secret = lk_page( 'Secret', 'publish', [ '_translatewp_exclude' => 1 ] );
$GLOBALS['wp_test_permalinks'][ $secret ] = $H . '/blog/secret/';
foreach ( [
	'/blog/about/'                  => '/blog/de/about/',
	'/blog/about/?a=1#x'            => '/blog/de/about/?a=1#x',
	'/blog/'                        => '/blog/de/',
	'/blog/de/about/'               => '/blog/de/about/',
	'/blog/secret/'                 => '/blog/secret/',
	'/other/'                       => '/other/',
	'/blogger/about/'               => '/blogger/about/',
	$H . '/blog/about/'             => $H . '/blog/de/about/',
	$H . '/blog/secret/'            => $H . '/blog/secret/',
	$H . '/other/'                  => $H . '/other/',
	$H . '/blog/wp-admin/'          => $H . '/blog/wp-admin/',
	'/blog/fr/about/'               => '/blog/fr/about/',
] as $link => $expected ) {
	lk_check( $expected === LinkLocalizer::localize( $link ), "Site in a folder: $link should give $expected, got " . LinkLocalizer::localize( $link ) );
}
$GLOBALS['wp_test_home_url'] = null;
lk_request();

// Protected destinations in every shape WordPress and the shop can be set up in.
foreach ( [
	$H . '/?feed=rss2'                           => 'a feed asked for by query',
	$H . '/?rest_route=/wp/v2/posts'             => 'the REST API asked for by query',
	$H . '/wc-api/WC_Gateway_Paypal/'            => 'a shop callback by path',
	'/wc-api/WC_Gateway_Paypal/'                 => 'a shop callback by a root-relative path',
	$H . '/about/?preview=true'                  => 'a preview',
	$H . '/about/?lang=it'                       => 'a link that names a language the old way',
	$H . '/about/?elementor-preview=5'           => 'a builder canvas',
] as $link => $what ) {
	lk_check( $link === LinkLocalizer::localize( $link ), "Protected, kept: $what, got " . LinkLocalizer::localize( $link ) );
}

// WordPress installed in a folder of its own while the site is served from the root: the folders come from WordPress's own settings.
lk_request();
$GLOBALS['wp_test_site_url']  = $H . '/wp';
$GLOBALS['wp_test_admin_url'] = $H . '/wp/wp-admin/';
$GLOBALS['wp_test_content_base'] = $H . '/wp/wp-content/';
LinkLocalizer::reset();
foreach ( [ '/wp/wp-login.php', '/wp/wp-login.php?action=logout', '/wp/wp-admin/', '/wp/wp-admin/edit.php', '/wp/wp-json/wp/v2/pages', '/wp/wp-content/uploads/x/', '/wp/wp-includes/js/jquery/', '/wp/xmlrpc.php', '/wp/wp-cron.php' ] as $link ) {
	lk_check( $link === LinkLocalizer::localize( $link ) && $H . $link === LinkLocalizer::localize( $H . $link ), "WordPress in /wp: $link is kept, got " . LinkLocalizer::localize( $link ) );
}
lk_check( '/de/wp-pages/' === LinkLocalizer::localize( '/wp-pages/' ), 'a page whose path only starts like the WordPress folder is still localized' );
unset( $GLOBALS['wp_test_site_url'], $GLOBALS['wp_test_admin_url'], $GLOBALS['wp_test_content_base'] );
lk_request();

// The shop's pages by id as well as by address, with pretty and with plain permalinks.
$cart_page = lk_page( 'Cart' );
$checkout  = lk_page( 'Checkout' );
$account   = lk_page( 'My account' );
$GLOBALS['wp_test_shop_pages'] = [ 'cart' => $cart_page, 'checkout' => $checkout, 'myaccount' => $account ];
// Plain permalinks: every page is /?page_id=N, so the root path says nothing and the id does.
foreach ( [ $cart_page, $checkout, $account ] as $shop_id ) {
	$GLOBALS['wp_test_permalinks'][ $shop_id ] = $H . '/?page_id=' . $shop_id;
}
LinkLocalizer::reset();
foreach ( [ $cart_page, $checkout, $account ] as $shop_id ) {
	$link = $H . '/?page_id=' . $shop_id;
	lk_check( $link === LinkLocalizer::localize( $link, $shop_id ), "Shop page $shop_id by id, plain permalink, is kept" );
	lk_check( $link === LinkLocalizer::localize( $link ), "Shop page $shop_id by its plain address is kept" );
	lk_check( $H . '/?p=' . $shop_id === LinkLocalizer::localize( $H . '/?p=' . $shop_id ), "Shop page $shop_id by its short link is kept" );
}
lk_check( $H . '/de/?page_id=999' === LinkLocalizer::localize( $H . '/?page_id=999' ), 'another page by a plain permalink is localized' );
// Pretty permalinks: the pages and what is under them.
$GLOBALS['wp_test_permalinks'][ $cart_page ] = $H . '/basket/';
$GLOBALS['wp_test_permalinks'][ $account ]   = $H . '/my-account/';
LinkLocalizer::reset();
lk_check( $H . '/basket/' === LinkLocalizer::localize( $H . '/basket/' ) && $H . '/my-account/orders/' === LinkLocalizer::localize( $H . '/my-account/orders/' ) && $H . '/basket/' === LinkLocalizer::localize( $H . '/basket/', $cart_page ), 'Shop pages with pretty permalinks and their endpoints are kept' );
lk_check( $H . '/de/basketball/' === LinkLocalizer::localize( $H . '/basketball/' ), 'a path that only starts like a shop page is localized' );
unset( $GLOBALS['wp_test_shop_pages'] );
lk_request();

// A page left out of translation keeps its own address.
$excluded = lk_page( 'Private matters', 'publish', [ '_translatewp_exclude' => 1 ] );
$GLOBALS['wp_test_permalinks'][ $excluded ] = $H . '/secret/';
lk_check( $H . '/secret/' === LinkLocalizer::localize( $H . '/secret/' ), 'A page left out of translation keeps its address' );
lk_check( $H . '/secret/' === LinkLocalizer::localize( $H . '/secret/', $excluded ), 'A page left out, known by id, keeps its address' );

// The shop's transactional pages and everything beneath them keep the shop's address.
$cart = lk_page( 'Cart' );
$GLOBALS['wp_test_permalinks'][ $cart ] = $H . '/cart/';
$GLOBALS['wp_test_shop_pages'] = [ 'cart' => $cart ];
LinkLocalizer::reset();
lk_check( $H . '/cart/' === LinkLocalizer::localize( $H . '/cart/' ) && $H . '/cart/step/' === LinkLocalizer::localize( $H . '/cart/step/' ), 'The cart and what is beneath it are not localized' );
lk_check( $H . '/de/shop/' === LinkLocalizer::localize( $H . '/shop/' ), 'A shop catalogue page is localized' );
$GLOBALS['wp_test_shop_pages'] = [];
LinkLocalizer::reset();

// Only a front-end page request in a translation language rewrites anything.
foreach ( [
	'a default-language request' => static function (): void { LanguageUrl::set_requested_locale( '' ); },
	'a POST'                     => static function (): void { $_SERVER['REQUEST_METHOD'] = 'POST'; },
	'an AJAX call'               => static function (): void { $GLOBALS['wp_test_doing_ajax'] = true; },
	'cron'                       => static function (): void { $GLOBALS['wp_test_doing_cron'] = true; },
	'the admin'                  => static function (): void { $GLOBALS['wp_test_is_admin'] = true; },
] as $what => $change ) {
	lk_request();
	$change();
	lk_check( $H . '/about/' === LinkLocalizer::localize( $H . '/about/' ), "Not rewritten on $what" );
}
lk_request();
LinkLocalizer::suspend();
lk_check( $H . '/about/' === LinkLocalizer::localize( $H . '/about/' ), 'Not rewritten while suspended' );
LinkLocalizer::resume();
lk_check( $H . '/about/' === LinkLocalizer::unfiltered( static fn () => LinkLocalizer::localize( $H . '/about/' ) ), 'unfiltered() hands back the source address' );
lk_check( $H . '/de/about/' === LinkLocalizer::localize( $H . '/about/' ), 'and rewriting resumes afterwards' );

// WordPress's own links: permalinks, term links, pagination, menus, the logo.
lk_request();
new LocalizedLinks( 'translatewp', TRANSLATEWP_VERSION );
$about = lk_page( 'About' );
lk_check( $H . '/de/about/' === apply_filters( 'page_link', $H . '/about/', $about, false ), 'page_link is localized' );
lk_check( $H . '/about/' === apply_filters( 'page_link', $H . '/about/', $about, true ), 'a sample permalink of the editor is not' );
lk_check( $H . '/de/2026/a-post/' === apply_filters( 'post_link', $H . '/2026/a-post/', (object) [ 'ID' => 5 ], false ), 'post_link is localized' );
lk_check( $H . '/de/product/hat/' === apply_filters( 'post_type_link', $H . '/product/hat/', (object) [ 'ID' => 6 ], false ), 'post_type_link (a shop product) is localized' );
lk_check( $H . '/de/category/news/' === apply_filters( 'term_link', $H . '/category/news/', (object) [], 'category' ), 'term_link is localized' );
lk_check( $H . '/de/blog/page/2/' === apply_filters( 'get_pagenum_link', $H . '/blog/page/2/' ), 'pagination is localized' );
lk_check( 5 === (int) apply_filters( 'page_link', 5, $about, false ), 'something that is not an address passes through' );
$menu = apply_filters( 'nav_menu_link_attributes', [ 'href' => $H . '/contact/', 'class' => 'x' ] );
lk_check( $H . '/de/contact/' === $menu['href'] && 'x' === $menu['class'], 'a custom menu link is localized and keeps its attributes' );
$logo = apply_filters( 'get_custom_logo', '<a href="' . $H . '/" class="custom-logo-link"><img src="' . $H . '/logo.png"></a>' );
lk_check( false !== strpos( $logo, 'href="' . $H . '/de/"' ) && false !== strpos( $logo, 'src="' . $H . '/logo.png"' ), 'the logo link is localized and its image is not, got ' . $logo );

// The head is left as it is built: rewriting is off from the first head hook to the last.
lk_request();
$GLOBALS['wp_test_action_registrations'] = [];
new LocalizedLinks( 'translatewp', TRANSLATEWP_VERSION );
$head = array_values( array_filter( $GLOBALS['wp_test_action_registrations'], static fn ( array $hook ): bool => 'wp_head' === $hook['tag'] ) );
$state = [];
$head[] = [ 'tag' => 'wp_head', 'priority' => 10, 'callback' => static function () use ( &$state, $H ): void { $state[] = LinkLocalizer::localize( $H . '/about/' ); } ];
usort( $head, static fn ( array $a, array $b ): int => $a['priority'] <=> $b['priority'] );
foreach ( $head as $hook ) {
	call_user_func( $hook['callback'] );
}
lk_check( [ $H . '/about/' ] === $state, 'No link is rewritten while the head is built, got ' . wp_json_encode( $state ) );
lk_check( $H . '/de/about/' === LinkLocalizer::localize( $H . '/about/' ), 'and rewriting is back after the head' );

// The crawler's finished page.
lk_request();
$excluded = lk_page( 'Private matters', 'publish', [ '_translatewp_exclude' => 1 ] );
$GLOBALS['wp_test_permalinks'][ $excluded ] = $H . '/secret/';
$html = '<html><head><title>T</title><link rel="canonical" href="' . $H . '/about/"><script>var a = "<a href=\'' . $H . '/in-script/\'>";</script></head><body>'
	. '<a href="' . $H . '/about/">About</a> <a href=\'/contact/\' class="x">Contact</a> <a href="' . $H . '/de/team/">Team</a>'
	. ' <a href="https://other.example/">Other</a> <a href="mailto:a@b.c">Mail</a> <a href="#top">Top</a> <a href="' . $H . '/wp-admin/">Admin</a>'
	. ' <a href="' . $H . '/secret/">Secret</a> <a href="' . $H . '/fr/old/">French</a>'
	. '<!-- <a href="' . $H . '/in-comment/">c</a> --></body></html>';
$out = PageLinks::localize( $html );
foreach ( [
	'href="' . $H . '/de/about/"'   => 'a typed link is localized',
	"href='/de/contact/'"           => 'a root-relative link stays relative and keeps its quotes and attributes',
	'href="' . $H . '/de/team/"'    => 'a link already in the language is left',
	'href="https://other.example/"' => 'an external link is left',
	'href="mailto:a@b.c"'           => 'a mail link is left',
	'href="#top"'                   => 'an anchor is left',
	'href="' . $H . '/wp-admin/"'   => 'an admin link is left',
	'href="' . $H . '/secret/"'     => 'a page left out is left',
	'href="' . $H . '/fr/old/"'     => 'a switched-off language is left',
	'<link rel="canonical" href="' . $H . '/about/">' => 'the canonical tag is not an anchor',
	'/in-script/'                   => 'script text is left',
	'/in-comment/'                  => 'a comment is left',
] as $needle => $what ) {
	lk_check( false !== strpos( $out, $needle ), "Page links: $what, got $out" );
}
lk_check( false === strpos( $out, '/de/in-script/' ) && false === strpos( $out, '/de/in-comment/' ), 'nothing inside a script or a comment was rewritten' );
lk_check( $out === PageLinks::localize( $out ), 'a second pass changes nothing' );

// A page with a great many links is capped, not slowed down.
$many = '';
for ( $n = 0; $n < PageLinks::MAX_LINKS + 200; $n++ ) {
	$many .= '<a href="' . $H . '/p' . $n . '/">p</a>';
}
$out = PageLinks::localize( $many );
lk_check( PageLinks::MAX_LINKS === substr_count( $out, '/de/p' ), 'The anchors rewritten per page are capped, got ' . substr_count( $out, '/de/p' ) );

// Only the href attribute of an anchor is read and replaced.
lk_request();
$cases = [
	'<a data-href="/modal/" href="/about/">About</a>'                    => '<a data-href="/modal/" href="/de/about/">About</a>',
	'<a title="example href=\'/preview/\'" href="/about/">About</a>'     => '<a title="example href=\'/preview/\'" href="/de/about/">About</a>',
	'<a href=/about/>About</a>'                                          => '<a href="/de/about/">About</a>',
	'<a HREF="/about/" class="x">About</a>'                               => '<a HREF="/de/about/" class="x">About</a>',
	"<a class='x' href = '/about/' id=\"y\">About</a>"                    => "<a class='x' href = '/de/about/' id=\"y\">About</a>",
	'<a href="/about/" href="/contact/">Twice</a>'                       => '<a href="/de/about/" href="/contact/">Twice</a>',
	'<textarea name="example"><a href="/about/">About</a></textarea>'     => '<textarea name="example"><a href="/about/">About</a></textarea>',
	'<title><a href="/about/">T</a></title>'                              => '<title><a href="/about/">T</a></title>',
	'<abbr href="/about/">A</abbr><a-custom href="/about/">B</a-custom>'  => '<abbr href="/about/">A</abbr><a-custom href="/about/">B</a-custom>',
	'<a data-x="a > b" href="/about/">About</a>'                          => '<a data-x="a > b" href="/de/about/">About</a>',
	'<a href="/about/?a=1&amp;b=%22q%22#s">About</a>'                     => '<a href="/de/about/?a=1&amp;b=%22q%22#s">About</a>',
	'<a data-href="/about/">no href at all</a>'                          => '<a data-href="/about/">no href at all</a>',
	'<a href>empty</a><a href="">empty</a>'                              => '<a href>empty</a><a href="">empty</a>',
	'<map><area href="/about/"></map>'                                    => '<map><area href="/about/"></map>',
];
foreach ( $cases as $input => $expected ) {
	lk_check( $expected === PageLinks::localize( $input ), "Attribute-aware: $input should give $expected, got " . PageLinks::localize( $input ) );
}
$parsed = new DOMDocument();
@$parsed->loadHTML( PageLinks::localize( '<a data-href="/modal/" title="example href=\'/preview/\'" href="/about/">About</a>' ) );
$anchor = $parsed->getElementsByTagName( 'a' )->item( 0 );
lk_check( '/de/about/' === $anchor->getAttribute( 'href' ) && '/modal/' === $anchor->getAttribute( 'data-href' ) && "example href='/preview/'" === $anchor->getAttribute( 'title' ), 'A parser sees the href changed and every other attribute as written' );
new LocalizedLinks( 'translatewp', TRANSLATEWP_VERSION );
$logo = apply_filters( 'get_custom_logo', '<a class="custom-logo-link" data-href="/' . '" title="Home href=\'/x/\'" href="' . $H . '/"><img src="' . $H . '/logo.png" alt="Logo"></a>' );
lk_check( false !== strpos( $logo, 'href="' . $H . '/de/"' ) && false !== strpos( $logo, 'data-href="/"' ) && false !== strpos( $logo, "title=\"Home href='/x/'\"" ), 'The logo link is rewritten the same attribute-aware way, got ' . $logo );

// No page lookup per link: archive and pagination links need none, and the typed links share one read of the excluded pages.
class Lk_Counter implements ArrayAccess {
	public int $asked = 0;
	public function offsetExists( $offset ): bool {
		++$this->asked;
		return false;
	}
	public function offsetGet( $offset ): mixed {
		return 0;
	}
	public function offsetSet( $offset, $value ): void {}
	public function offsetUnset( $offset ): void {}
}
lk_request();
$GLOBALS['wp_test_post_reads'] = [];
new LocalizedLinks( 'translatewp', TRANSLATEWP_VERSION );
$counter = new Lk_Counter();
$GLOBALS['wp_test_url_to_postid'] = $counter;
for ( $n = 0; $n < 100; $n++ ) {
	apply_filters( 'term_link', $H . '/category/c' . $n . '/', (object) [], 'category' );
}
for ( $n = 0; $n < 5; $n++ ) {
	apply_filters( 'get_pagenum_link', $H . '/blog/page/' . $n . '/' );
}
lk_check( 0 === $counter->asked && 0 === (int) ( $GLOBALS['wp_test_post_reads']['public-pages'] ?? 0 ), '105 archive and pagination links ask for no page, got ' . $counter->asked . ' lookups and ' . (int) ( $GLOBALS['wp_test_post_reads']['public-pages'] ?? 0 ) . ' reads' );
$typed = '';
for ( $n = 0; $n < 100; $n++ ) {
	$typed .= '<a href="' . $H . '/typed-' . $n . '/">t</a>';
}
$out = PageLinks::localize( $typed );
lk_check( 100 === substr_count( $out, '/de/typed-' ) && 0 === $counter->asked, '100 typed links are localized with no url_to_postid, got ' . $counter->asked );
lk_check( 3 === (int) ( $GLOBALS['wp_test_post_reads']['public-pages'] ?? 0 ), 'and one read of the excluded pages (three queries), got ' . (int) ( $GLOBALS['wp_test_post_reads']['public-pages'] ?? 0 ) );
$id = lk_page( 'Known' );
apply_filters( 'page_link', $H . '/known/', $id, false );
apply_filters( 'post_link', $H . '/a-post/', (object) [ 'ID' => 9 ], false );
lk_check( 0 === $counter->asked && 3 === (int) ( $GLOBALS['wp_test_post_reads']['public-pages'] ?? 0 ), 'a permalink uses the id it is given and reads nothing more' );

// Pages left out of translation in every form: flagged, private, password-protected, plain permalinks, and too many to list.
lk_request();
$flagged   = lk_page( 'Flagged', 'publish', [ '_translatewp_exclude' => 1 ] );
$private   = lk_page( 'Private', 'private' );
$protected = (int) wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'Protected', 'post_status' => 'publish', 'post_password' => 'secret' ] );
foreach ( [ $flagged => '/flagged/', $private => '/private-page/', $protected => '/protected/' ] as $excluded_id => $slug ) {
	$GLOBALS['wp_test_permalinks'][ $excluded_id ] = $H . $slug;
}
LinkLocalizer::reset();
foreach ( [
	$H . '/flagged/'              => 'a flagged page',
	'/flagged/'                   => 'a flagged page by a root-relative link',
	$H . '/private-page/'         => 'a private page',
	$H . '/protected/'            => 'a password-protected page',
	$H . '/?page_id=' . $flagged  => 'a flagged page by a plain permalink',
	$H . '/?p=' . $private        => 'a private page by its short link',
] as $link => $what ) {
	lk_check( $link === LinkLocalizer::localize( $link ), "Left out of translation, kept: $what, got " . LinkLocalizer::localize( $link ) );
}
lk_check( $H . '/de/ordinary/' === LinkLocalizer::localize( $H . '/ordinary/' ), 'an ordinary page is localized next to them' );
lk_request();
for ( $n = 0; $n <= LinkLocalizer::MAX_EXCLUDED; $n++ ) {
	lk_page( 'Excluded ' . $n, 'publish', [ '_translatewp_exclude' => 1 ] );
}
LinkLocalizer::reset();
lk_check( $H . '/ordinary/' === LinkLocalizer::localize( $H . '/ordinary/' ), 'With more excluded pages than can be listed an address alone is not rewritten' );
lk_check( $H . '/de/ordinary/' === LinkLocalizer::localize( $H . '/ordinary/', 77 ), 'while a link whose page is known still is' );
lk_check( $H . '/de/category/x/' === LinkLocalizer::localize( $H . '/category/x/', 0, false ), 'and so is an archive link' );

// Capped flag rows that are all false must not hide an excluded page.
lk_request();
$hidden = lk_page( 'Hidden', 'publish', [ '_translatewp_exclude' => 1 ] );
$GLOBALS['wp_test_permalinks'][ $hidden ] = $H . '/hidden-page/';
for ( $n = 0; $n <= LinkLocalizer::MAX_EXCLUDED; $n++ ) {
	lk_page( 'Plain ' . $n, 'publish', [ '_translatewp_exclude' => 0 ] );
}
LinkLocalizer::reset();
lk_check( $H . '/hidden-page/' === LinkLocalizer::localize( $H . '/hidden-page/' ), 'False flags filling the read cap do not make an excluded page localize' );

// Through the crawler response: the links keep the language whether the page is served translated or falls back to the original.
function lk_crawler( array $pairs ): CrawlerResponse {
	lk_request();
	$page = lk_page( 'Contact' );
	$GLOBALS['wp_test_permalinks'][ $page ]                           = 'https://example.com/de/contact/'; // what the filtered permalink looks like on this request
	$GLOBALS['wp_test_url_to_postid']['https://example.com/contact/'] = $page;
	$GLOBALS['wp_test_queried_object_id']                             = $page;
	$GLOBALS['wp_test_is_singular']                                   = true;
	CrawlerResponse::reset();
	TranslationStore::flush_read_cache();
	$segments = [];
	$answers  = [];
	foreach ( array_keys( $pairs ) as $n => $source ) {
		$segments[]          = [ 'hash' => 's' . $n, 'markerPayload' => '⟪item_0001⟫' . $source ];
		$answers[ 's' . $n ] = '⟪item_0001⟫' . $pairs[ $source ];
	}
	if ( $segments ) {
		TranslationStore::record_pending( 'https://example.com/contact/', $page, 'de', 'en', $segments );
		TranslationStore::resolve_pending( 'https://example.com/contact/', $page, 'de', static fn ( string $locale, array $hashes ): array => array_intersect_key( $answers, array_flip( $hashes ) ) );
	}

	return new CrawlerResponse( 'translatewp', TRANSLATEWP_VERSION );
}

$page_html = '<html lang="de"><head><title>Contact</title></head><body><h1>Contact</h1><p>Call us.</p><a href="https://example.com/about/">About</a> <a href="https://other.example/">Other</a></body></html>';
$served    = lk_crawler( [ 'Contact' => 'Kontakt', 'Call us.' => 'Rufen Sie an.', 'About' => 'Über', 'Other' => 'Anderes' ] )->render( $page_html );
lk_check( false !== strpos( $served, '<h1>Kontakt</h1>' ) && false !== strpos( $served, 'href="https://example.com/de/about/"' ) && false !== strpos( $served, 'href="https://other.example/"' ), 'A page served translated has its internal links in the language, got ' . $served );

$fallback = lk_crawler( [ 'Contact' => 'Kontakt' ] )->render( $page_html );
lk_check( false !== strpos( $fallback, '<h1>Contact</h1>' ) && false !== strpos( $fallback, 'href="https://example.com/de/about/"' ) && false !== strpos( $fallback, 'href="https://other.example/"' ), 'A page that falls back to the original still leads crawlers to the pages in the language, got ' . $fallback );
lk_check( false !== strpos( $fallback, '<link rel="canonical" href="https://example.com/contact/" />' ), 'and its canonical is the source address even though the permalink was localized, got ' . $fallback );

// A random-content request (WordPress 7.2) is answered with a redirect to the chosen post's permalink.
function lk_random_redirect( string $uri, bool $excluded ): string {
	lk_request( '' );
	$_SERVER['REQUEST_URI'] = $uri;
	$post_id  = (int) wp_insert_post( [ 'post_type' => 'post', 'post_title' => 'A post', 'post_status' => 'publish', 'meta_input' => $excluded ? [ '_translatewp_exclude' => true ] : [] ] );
	$post     = new WP_Post();
	$post->ID = $post_id;
	new LocalizedLinks( 'translatewp', TRANSLATEWP_VERSION );
	( new LanguageRouting( 'translatewp', TRANSLATEWP_VERSION ) )->route( true );

	return (string) apply_filters( 'wp_redirect', apply_filters( 'post_link', 'https://example.com/blog/a-post/', $post, false ), 302 );
}

foreach ( [
	[ '/de/random/', false, $H . '/de/blog/a-post/', 'from a language folder goes to the post in that language' ],
	[ '/de/?random', false, $H . '/de/blog/a-post/', 'by its query form goes to the post in that language' ],
	[ '/de/random/', true, $H . '/blog/a-post/', 'to a post left out of translation keeps the post\'s own address' ],
	[ '/fr/random/', false, $H . '/blog/a-post/', 'from a language that is switched off gets no language folder' ],
	[ '/random/', false, $H . '/blog/a-post/', 'without a language folder is unchanged' ],
] as [ $uri, $excluded, $expected, $what ] ) {
	$target = lk_random_redirect( $uri, $excluded );
	lk_check( $expected === $target, "A random-content redirect $what, got $target" );
}

if ( $failures > 0 ) {
	fwrite( STDERR, "LinkLocalizerTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "LinkLocalizerTest passed\n";
