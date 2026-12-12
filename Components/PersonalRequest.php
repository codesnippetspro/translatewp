<?php

namespace TranslateWP\Components;

class PersonalRequest {

	public static function current(): bool {
		return is_user_logged_in() || self::shop_screen();
	}

	public static function shop_screen(): bool {
		if ( ! function_exists( 'WC' ) ) {
			return false;
		}
		if ( ( function_exists( 'is_checkout' ) && is_checkout() ) || ( function_exists( 'is_account_page' ) && is_account_page() ) ) {
			return true;
		}

		return function_exists( 'is_cart' ) && is_cart() && null !== WC()->cart && ! WC()->cart->is_empty();
	}

	public static function proxy_write( string $page_url ): bool {
		return 0 < (int) wp_validate_auth_cookie( '', 'logged_in' ) || self::personal_address( $page_url );
	}

	private static function personal_address( string $url ): bool {
		if ( '' === $url || ! function_exists( 'wc_get_page_permalink' ) ) {
			return false;
		}

		$path = untrailingslashit( LanguageUrl::split_path( (string) wp_parse_url( $url, PHP_URL_PATH ) )['path'] );
		foreach ( [ 'cart', 'checkout', 'myaccount' ] as $page ) {
			$base = untrailingslashit( (string) wp_parse_url( (string) wc_get_page_permalink( $page ), PHP_URL_PATH ) );
			if ( '' !== $base && ( $path === $base || 0 === strpos( $path, $base . '/' ) ) ) {
				return true;
			}
		}

		return false;
	}
}
