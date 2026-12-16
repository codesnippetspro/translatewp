<?php

namespace TranslateWP\Functionality\Elementor;

use TranslateWP\Functionality\ElementorSwitcher;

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
		echo ElementorSwitcher::markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		echo '</div>';
	}
}
