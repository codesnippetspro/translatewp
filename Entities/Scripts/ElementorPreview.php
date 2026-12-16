<?php

namespace TranslateWP\Entities\Scripts;

use TranslateWP\Entities\Script;
use TranslateWP\Functionality\ElementorSwitcher;

/**
 * Draws the configured switcher in the Elementor editor's preview frame,
 * where the public bundle does not run. It loads nowhere else.
 */
class ElementorPreview extends Script {

	protected string $type     = 'frontend';
	protected string $name     = 'elementor-preview';
	protected array $settings  = [ 'in_footer' => true ];

	public function __construct( $plugin_name, $plugin_version ) {
		parent::__construct( $plugin_name, $plugin_version );

		$this->inline_content = [ $this, 'preview_data' ];
	}

	public function conditions(): bool {
		return ElementorSwitcher::in_editor();
	}

	public function preview_data(): string {
		$options = TranslateWP::get_frontend_options();
		$data    = [
			'languages' => array_values( array_filter( (array) $options['languages']['list'], static fn( $language ): bool => is_array( $language ) && ! empty( $language['active'] ) ) ),
			'switcher'  => $options['languages']['switcher'],
		];

		return 'window.TranslateWPElementorPreview = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';';
	}
}
