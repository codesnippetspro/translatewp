<?php

namespace TranslateWP\Functionality;

use TranslateWP\Components\Options;
use TranslateWP\Functionality\Elementor\LanguageSwitcher;

/**
 * The language switcher as an Elementor widget. It prints the same inert
 * placeholder as [twp-languages], which the public bundle already finds and
 * fills, so no second script is loaded. Elementor 3.5 or newer.
 */
class ElementorSwitcher {

	/**
	 * An Elementor container shrinks its widgets below their content; a switcher keeps its own width, up to the container's.
	 * A widget's own Layout setting is more specific and still applies.
	 */
	public const WIDGET_STYLE = '.elementor-element.elementor-widget-translatewp-language-switcher,.elementor-element.elementor-widget-wp-widget-translatewp_language_switcher{--flex-shrink:0}';

	public function __construct( $plugin_name, $plugin_version ) {
		unset( $plugin_name, $plugin_version );

		add_action( 'elementor/widgets/register', [ $this, 'register_widget' ] );
		add_action( 'elementor/frontend/after_enqueue_styles', [ $this, 'add_widget_style' ] );
	}

	public function add_widget_style(): void {
		wp_add_inline_style( 'elementor-frontend', self::WIDGET_STYLE );
	}

	public function register_widget( $widgets_manager ): void {
		if ( is_object( $widgets_manager ) && class_exists( '\\Elementor\\Widget_Base' ) ) {
			$widgets_manager->register( new LanguageSwitcher() );
		}
	}

	/**
	 * Whether the page is the Elementor editor or the frame it edits in. The
	 * public bundle never loads there, so the placeholder would stay empty.
	 */
	public static function in_editor(): bool {
		$plugin = '\\Elementor\\Plugin';
		if ( ! class_exists( $plugin ) || ! is_object( $plugin::$instance ) ) {
			return false;
		}

		$elementor = $plugin::$instance;

		return ( is_object( $elementor->editor ) && $elementor->editor->is_edit_mode() )
			|| ( is_object( $elementor->preview ) && $elementor->preview->is_preview_mode() );
	}

	/** The switcher as a widget prints it: the editor's stand-in inside Elementor's editor, the shared placeholder everywhere else. */
	public static function markup(): string {
		return self::in_editor() ? '<span data-twp-elementor-preview class="translatewp-no-translate">' . self::stand_in() . '</span>' : SwitcherSurfaces::PLACEHOLDER;
	}

	/** What the editor shows in place of the live switcher: a labelled box with the site's languages. The editor bundle draws the real switcher over it. */
	private static function stand_in(): string {
		$codes = [];
		foreach ( (array) Options::get( 'languages.list', [] ) as $language ) {
			if ( is_array( $language ) && ! empty( $language['active'] ) && ! empty( $language['locale'] ) ) {
				$codes[] = esc_html( strtoupper( (string) $language['locale'] ) );
			}
		}

		return '<span class="twp-elementor-standin translatewp-no-translate" style="display:inline-flex;align-items:center;gap:.6em;padding:.5em .9em;border:1px dashed #8c8f94;border-radius:6px;background:#f6f7f7;color:#1d2327;font:14px/1.4 sans-serif">'
			. '<strong>' . esc_html__( 'Language switcher', 'translate' ) . '</strong>'
			. '<span>' . ( [] === $codes ? esc_html__( 'No languages yet', 'translate' ) : implode( ' · ', $codes ) ) . '</span>'
			. '<em style="opacity:.7">' . esc_html__( 'Preview: visitors see the live switcher here.', 'translate' ) . '</em>'
			. '</span>';
	}
}
