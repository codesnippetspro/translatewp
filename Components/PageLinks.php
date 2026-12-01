<?php

namespace TranslateWP\Components;

/**
 * The links of a finished page for a crawler: the ones that lead to a page of
 * this site get the language of the request, wherever they came from (typed
 * into content, a theme, a custom menu). Links already in the language, links
 * to other hosts, scripts, styles and comments are left as they are.
 */
class PageLinks {

	/** Anchors rewritten and distinct addresses resolved at most, per page. */
	public const MAX_LINKS     = 500;
	public const MAX_ADDRESSES = 120;

	public static function localize( string $html ): string {
		if ( ! LinkLocalizer::applies() || false === stripos( $html, '<a' ) ) {
			return $html;
		}

		$parts = preg_split( '/(<script\b.*?<\/script>|<style\b.*?<\/style>|<!--.*?-->)/is', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return $html;
		}

		$seen      = [];
		$anchors   = 0;
		$addresses = 0;
		foreach ( $parts as $index => $part ) {
			// Odd positions are the scripts, styles and comments that are kept as they are.
			if ( 1 === $index % 2 || false === stripos( $part, '<a' ) ) {
				continue;
			}

			$parts[ $index ] = (string) preg_replace_callback(
				'/(<a\b[^>]*?\bhref\s*=\s*)(["\'])(.*?)\2/is',
				static function ( array $match ) use ( &$seen, &$anchors, &$addresses ): string {
					if ( $anchors >= self::MAX_LINKS ) {
						return $match[0];
					}
					++$anchors;

					$href = html_entity_decode( $match[3], ENT_QUOTES );
					if ( ! isset( $seen[ $href ] ) ) {
						if ( $addresses >= self::MAX_ADDRESSES ) {
							return $match[0];
						}
						++$addresses;
						$seen[ $href ] = LinkLocalizer::localize( $href );
					}

					return $seen[ $href ] === $href ? $match[0] : $match[1] . $match[2] . esc_attr( $seen[ $href ] ) . $match[2];
				},
				$part
			);
		}

		return implode( '', $parts );
	}
}
