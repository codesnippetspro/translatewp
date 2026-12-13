<?php

declare(strict_types=1);

// The Elementor "Language Switcher" widget prints the shared placeholder on the
// page and a labelled stand-in inside the editor, and nothing else.

use TranslateWP\Functionality\ElementorSwitcher;
use TranslateWP\Functionality\SwitcherSurfaces;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function assert_same( $expected, $actual, string $message ): void {
	global $failures;
	if ( $expected !== $actual ) {
		fwrite( STDERR, $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . "\n" );
		$failures++;
	}
}

class ElementorTestManager {
	public array $registered = [];

	public function register( $widget ): void {
		$this->registered[] = $widget;
	}
}

wp_test_reset(
	[
		'languages' => [
			'list' => [
				[ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
				[ 'locale' => 'it', 'slug' => 'it', 'active' => true, 'default' => false ],
				[ 'locale' => 'de-at', 'slug' => 'de', 'active' => true, 'default' => false ],
				[ 'locale' => 'fr', 'slug' => 'fr', 'active' => false, 'default' => false ],
			],
		],
	]
);
new SwitcherSurfaces( 'translatewp', TRANSLATEWP_VERSION );
new ElementorSwitcher( 'translatewp', TRANSLATEWP_VERSION );

// --- Without Elementor nothing is registered and the editor is never detected ---
$manager = new ElementorTestManager();
do_action( 'elementor/widgets/register', $manager );
assert_same( [], $manager->registered, 'Without Elementor no widget is registered' );
assert_same( false, ElementorSwitcher::in_editor(), 'Without Elementor the page is not the editor' );

// --- No class in the folder the loader constructs from extends an Elementor class ---
foreach ( glob( dirname( __DIR__ ) . '/Functionality/*.php' ) as $file ) {
	assert_same( 0, preg_match( '/extends\s+\\\\?Elementor\\\\/', (string) file_get_contents( $file ) ), basename( $file ) . ' is loaded for every site and must not extend an Elementor class' );
}

// A minimal Elementor, as far as the widget uses it.
eval(
	'namespace Elementor {
		abstract class Widget_Base {
			public array $controls = [];
			protected function start_controls_section( $id, $args = [] ) {}
			protected function end_controls_section() {}
			protected function add_control( $id, $args = [] ) { $this->controls[ $id ] = $args; }
			protected function add_responsive_control( $id, $args = [] ) { $this->controls[ $id ] = $args; }
			public function build_controls() { $this->register_controls(); return $this->controls; }
			public function output() { ob_start(); $this->render(); return ob_get_clean(); }
		}
		class Controls_Manager { const TAB_CONTENT = "content"; const RAW_HTML = "raw_html"; const CHOOSE = "choose"; }
		class Editor { public bool $edit = false; public function is_edit_mode() { return $this->edit; } }
		class Preview { public bool $on = false; public function is_preview_mode() { return $this->on; } }
		class Plugin { public static $instance; public $editor; public $preview; }
	}'
);
\Elementor\Plugin::$instance          = new \Elementor\Plugin();
\Elementor\Plugin::$instance->editor  = new \Elementor\Editor();
\Elementor\Plugin::$instance->preview = new \Elementor\Preview();

// --- With Elementor the widget is registered once, under its own name ---
$manager = new ElementorTestManager();
do_action( 'elementor/widgets/register', $manager );
assert_same( 1, count( $manager->registered ), 'One widget is registered' );
$widget = $manager->registered[0];
assert_same( 'translatewp-language-switcher', $widget->get_name(), 'The widget has its own name' );
assert_same( 'Language Switcher', $widget->get_title(), 'and the switcher title' );

// --- On the page it is the shared placeholder and nothing that loads a script ---
$html = $widget->output();
assert_same( '<div class="twp-elementor-switcher">' . SwitcherSurfaces::PLACEHOLDER . '</div>', $html, 'On the page the widget prints the shared placeholder once' );
assert_same( 0, preg_match( '/<(script|link|style)/i', $html ), 'and loads no script or style of its own' );
assert_same( SwitcherSurfaces::PLACEHOLDER, (string) call_user_func( $GLOBALS['wp_test_shortcodes']['twp-languages'], [] ), 'The shortcode still prints the same placeholder' );

// --- In the editor, or its preview frame, it is a labelled stand-in without the placeholder ---
foreach ( [ 'editor' => 'edit', 'preview frame' => 'on' ] as $where => $flag ) {
	\Elementor\Plugin::$instance->editor->edit = false;
	\Elementor\Plugin::$instance->preview->on  = false;
	if ( 'edit' === $flag ) {
		\Elementor\Plugin::$instance->editor->edit = true;
	} else {
		\Elementor\Plugin::$instance->preview->on = true;
	}
	$html = $widget->output();
	assert_same( true, ElementorSwitcher::in_editor(), "The $where is detected" );
	assert_same( true, false !== strpos( $html, 'Language switcher' ) && false !== strpos( $html, 'Preview: visitors see the live switcher here.' ), "In the $where the stand-in is labelled" );
	assert_same( true, false !== strpos( $html, 'EN · IT · DE-AT' ) && false === strpos( $html, 'FR' ), "In the $where it lists the active languages only" );
	assert_same( 0, substr_count( $html, 'data-twp-switcher' ), "In the $where it carries no placeholder, so the public bundle never fills it twice" );
	assert_same( 1, substr_count( $html, 'data-twp-elementor-preview' ), "In the $where it carries one host for the editor bundle to draw the switcher into" );
}

// --- The classic TranslateWP widget prints the same switcher as the Elementor widget: the placeholder on the page, the stand-in in the editor ---
$classic      = new \TranslateWP\Functionality\SwitcherWidget();
$classic_html = static function () use ( $classic ): string {
	ob_start();
	$classic->widget( [ 'before_widget' => '<div class="widget">', 'after_widget' => '</div>' ], [] );
	return (string) ob_get_clean();
};
foreach ( [ 'editor' => 'edit', 'preview frame' => 'on' ] as $where => $flag ) {
	\Elementor\Plugin::$instance->editor->edit = 'edit' === $flag;
	\Elementor\Plugin::$instance->preview->on  = 'on' === $flag;
	$native = $widget->output();
	$html   = $classic_html();
	assert_same( '<div class="twp-elementor-switcher">' . substr( $html, strlen( '<div class="widget">' ), -strlen( '</div>' ) ) . '</div>', $native, "In the $where the classic widget prints exactly the native widget's stand-in" );
	assert_same( 1, substr_count( $html, 'data-twp-elementor-preview' ), "In the $where it carries one host for the editor bundle" );
	assert_same( 0, substr_count( $html, 'data-twp-switcher' ), "In the $where it carries no empty placeholder" );
}
\Elementor\Plugin::$instance->editor->edit = false;
\Elementor\Plugin::$instance->preview->on  = false;
assert_same( '<div class="widget">' . SwitcherSurfaces::PLACEHOLDER . '</div>', $classic_html(), 'On the page the classic widget prints the shared placeholder, as before' );

// --- Where Elementor loads its front-end styles (live pages and the editor frame) both switcher widgets keep their content width ---
wp_register_style( 'elementor-frontend', 'https://example.com/elementor/frontend.css' );
assert_same( null, $GLOBALS['wp_test_inline_styles']['elementor-frontend'] ?? null, 'Nothing is added before Elementor loads its styles' );
do_action( 'elementor/frontend/after_enqueue_styles' );
$style = (string) ( $GLOBALS['wp_test_inline_styles']['elementor-frontend'] ?? '' );
assert_same( true, false !== strpos( $style, '.elementor-element.elementor-widget-translatewp-language-switcher' ) && false !== strpos( $style, '.elementor-element.elementor-widget-wp-widget-translatewp_language_switcher' ), 'The rule names the native and the classic widget, above Elementor\'s own element rule' );
assert_same( 1, preg_match( '/\{--flex-shrink:0\}$/', $style ), 'and sets the shrink Elementor reads to 0, so a widget\'s own Layout setting still wins' );

// --- The editor bundle loads only in the editor frame, with the site's real switcher settings ---
require_once dirname( __DIR__ ) . '/Entities/Scripts/TranslateWP.php';
require_once dirname( __DIR__ ) . '/Entities/Scripts/ElementorPreview.php';
$preview = new \TranslateWP\Entities\Scripts\ElementorPreview( 'translatewp', TRANSLATEWP_VERSION );
\Elementor\Plugin::$instance->editor->edit = false;
\Elementor\Plugin::$instance->preview->on  = false;
assert_same( false, $preview->conditions(), 'The editor bundle does not load on the live page' );
\Elementor\Plugin::$instance->preview->on = true;
assert_same( true, $preview->conditions(), 'The editor bundle loads in the preview frame' );
$data = json_decode( substr( $preview->preview_data(), strlen( 'window.TranslateWPElementorPreview = ' ), -1 ), true );
assert_same( [ 'en', 'it', 'de-at' ], array_column( $data['languages'], 'locale' ), 'The editor bundle is given the active languages only' );
assert_same( 'dropdown', $data['switcher']['type'], 'and the configured switcher settings' );
\Elementor\Plugin::$instance->preview->on = false;

// --- The controls are the alignment of the box and a note, no styling system ---
$controls = $widget->build_controls();
assert_same( [ 'twp_switcher_note', 'twp_switcher_align' ], array_keys( $controls ), 'Only a note and the alignment are offered' );
assert_same( [ 'left' => 'flex-start', 'center' => 'center', 'right' => 'flex-end' ], $controls['twp_switcher_align']['selectors_dictionary'], 'Alignment maps to the box justification' );

if ( $failures > 0 ) {
	fwrite( STDERR, "ElementorSwitcherTest failed with $failures assertion(s)\n" );
	exit( 1 );
}

echo "ElementorSwitcherTest passed\n";
