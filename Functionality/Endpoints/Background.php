<?php

namespace TranslateWP\Functionality\Endpoints;

use PluboRoutes\Endpoint\PostEndpoint;
use TranslateWP\Components\DemandReads;
use TranslateWP\Components\EngineSignature;
use TranslateWP\Components\EngineStep;
use TranslateWP\Components\EngineSwitch;
use TranslateWP\Components\FillCursor;

/** The signed background step endpoint. */
class Background extends BaseApiEndpoints {

	private const MAX_PAGE_BYTES = 2097152;

	private bool $nonce_busy = false;

	public function __construct( $plugin_name = '', $plugin_version = '' ) {
		parent::__construct( $plugin_name, $plugin_version, 'translatewp/v1/background' );
	}

	public function define_endpoints() {
		return [
			new PostEndpoint( $this->namespace, 'step', [ $this, 'step' ], [ $this, 'step_permissions_check' ] ),
		];
	}

	public function step_permissions_check( $request ) {
		$verified         = EngineSignature::verify( $request );
		$this->nonce_busy = null === $verified;
		if ( true === $verified || $this->nonce_busy ) {
			return true;
		}
		if ( preg_match( '/^v2=[a-f0-9]{64}$/D', (string) $request->get_header( 'X-TranslateWP-Signature' ) ) ) {
			EngineSignature::refresh_after_failure();
		}

		return new \WP_Error( 'background_unauthorized', 'Unauthorized.', [ 'status' => 401 ] );
	}

	public function step( $request ): array {
		if ( $this->nonce_busy ) {
			return [
				'state' => 'busy',
				'pending' => [
					'read' => 0,
					'push' => 0,
					'refill' => 0,
					'visitor' => 0,
				],
				'v' => 1,
			];
		}

		EngineSwitch::called();

		$body = json_decode( $request->get_body(), true );
		$body = is_array( $body ) ? $body : [];
		EngineSwitch::set_paused( true === ( $body['pause'] ?? false ) );
		FillCursor::observe( $body['fill'] ?? null );

		$pages = [];
		if ( DemandReads::enabled() && is_array( $body['pages'] ?? null ) ) {
			foreach ( array_slice( $body['pages'], 0, EngineStep::MAX_WANT ) as $page ) {
				if ( ! is_array( $page ) || ! is_string( $page['url'] ?? null ) ) {
					continue;
				}
				$html = is_string( $page['html'] ?? null ) ? $page['html'] : '';
				$pages[] = [
					'url'   => esc_url_raw( $page['url'] ),
					'error' => sanitize_key( (string) ( $page['error'] ?? '' ) ),
					'retry_after' => absint( $page['retryAfter'] ?? 0 ),
					'html'  => strlen( $html ) > self::MAX_PAGE_BYTES ? '' : wp_check_invalid_utf8( $html ),
				];
			}
		}

		return EngineStep::run( [ 'pages' => $pages ] );
	}
}
