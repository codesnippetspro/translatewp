<?php

namespace TranslateWP\Functionality;

use TranslateWP\Functionality\Elementor\LanguageSwitcher;

/**
 * The language switcher as an Elementor widget. It prints the same inert
 * placeholder as [twp-languages], which the public bundle already finds and
 * fills, so no second script is loaded. Elementor 3.5 or newer.
 */
class ElementorSwitcher {

	public function __construct( $plugin_name, $plugin_version ) {
		unset( $plugin_name, $plugin_version );

		add_action( 'elementor/widgets/register', [ $this, 'register_widget' ] );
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
}
