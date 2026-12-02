<?php

namespace TranslateWP\Functionality\Elementor;

use TranslateWP\Components\Options;
use TranslateWP\Functionality\ElementorSwitcher;
use TranslateWP\Functionality\SwitcherSurfaces;

/**
 * The Elementor "Language Switcher" widget. On the page it is the shared
 * placeholder; inside the Elementor editor, where the public bundle does not
 * run, it is a labelled stand-in listing the site's languages.
 */
class LanguageSwitcher extends \Elementor\Widget_Base {

	public function get_name() {
		return 'translatewp-language-switcher';
	}

	public function get_title() {
		return esc_html__( 'Language Switcher', 'translate' );
	}

	public function get_icon() {
		return 'eicon-globe';
	}

	public function get_categories() {
		return [ 'general' ];
	}

	public function get_keywords() {
		return [ 'language', 'translate', 'translatewp', 'switcher', 'multilingual' ];
	}

	protected function register_controls() {
		$this->start_controls_section(
			'twp_switcher_section',
			[
				'label' => esc_html__( 'Language Switcher', 'translate' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);
		$this->add_control(
			'twp_switcher_note',
			[
				'type'            => \Elementor\Controls_Manager::RAW_HTML,
				'raw'             => esc_html__( 'The switcher looks and behaves as set in TranslateWP, Settings, Switcher.', 'translate' ),
				'content_classes' => 'elementor-descriptor',
			]
		);
		$this->add_responsive_control(
			'twp_switcher_align',
			[
				'label'                => esc_html__( 'Alignment', 'translate' ),
				'type'                 => \Elementor\Controls_Manager::CHOOSE,
				'options'              => [
					'left'   => [
						'title' => esc_html__( 'Left', 'translate' ),
						'icon'  => 'eicon-text-align-left',
					],
					'center' => [
						'title' => esc_html__( 'Center', 'translate' ),
						'icon'  => 'eicon-text-align-center',
					],
					'right'  => [
						'title' => esc_html__( 'Right', 'translate' ),
						'icon'  => 'eicon-text-align-right',
					],
				],
				'selectors_dictionary' => [
					'left'   => 'flex-start',
					'center' => 'center',
					'right'  => 'flex-end',
				],
				'selectors'            => [
					'{{WRAPPER}} .twp-elementor-switcher' => 'display: flex; justify-content: {{VALUE}};',
				],
			]
		);
		$this->end_controls_section();
	}

	protected function render() {
		echo '<div class="twp-elementor-switcher">';
		echo ElementorSwitcher::in_editor() ? '<span data-twp-elementor-preview class="translatewp-no-translate">' . $this->stand_in() . '</span>' : SwitcherSurfaces::PLACEHOLDER; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both are built from escaped parts.
		echo '</div>';
	}

	/** What the editor shows in place of the live switcher: a labelled box with the site's languages. The editor bundle draws the real switcher over it. */
	private function stand_in(): string {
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
