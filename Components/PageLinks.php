<?php

namespace TranslateWP\Components;

/**
 * The links of a finished page for a crawler: the ones that lead to a page of
 * this site get the language of the request, wherever they came from (typed
 * into content, a theme, a custom menu). Only the `href` attribute of an
 * anchor tag is read and replaced. Links already in the language, links to
 * other hosts, and everything inside scripts, styles, text areas, titles and
 * comments are left as they are.
 */
class PageLinks {

	/** Anchors rewritten at most, per page. */
	public const MAX_LINKS = 1000;

	// A comment, an element whose content is text rather than markup, or an anchor start tag (its quoted values may hold ">").
	private const TOKEN = '/<!--.*?-->|<(script|style|textarea|title|iframe|noembed|noframes|xmp)\b[^>]*>.*?<\/\1\s*>|<a(?=[\s\/>])(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/is';

	// One attribute: a name, and its value when it has one, quoted or not.
	private const ATTRIBUTE = '/([^\s"\'<>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/';

	public static function localize( string $html ): string {
		if ( ! LinkLocalizer::applies() ) {
			return $html;
		}

		if ( TranslatedAddresses::enabled() ) {
			$hrefs = [];
			self::rewrite(
				$html,
				static function ( string $href ) use ( &$hrefs ): string {
					$hrefs[] = $href;

					return $href;
				},
				self::MAX_LINKS
			);
			TranslatedAddresses::expect_links( $hrefs, LanguageUrl::requested_locale() );
		}

		return self::rewrite( $html, static fn ( string $href ): string => LinkLocalizer::localize( $href ), self::MAX_LINKS );
	}

	/**
	 * The page with the href of up to $max anchors passed through $map.
	 *
	 * @param string   $html The markup.
	 * @param callable $map  Takes an address as written and returns the address to write.
	 * @param int      $max  How many anchors are looked at.
	 */
	public static function rewrite( string $html, callable $map, int $max ): string {
		if ( false === stripos( $html, '<a' ) ) {
			return $html;
		}

		$seen  = [];
		$count = 0;
		$out   = preg_replace_callback(
			self::TOKEN,
			static function ( array $match ) use ( $map, $max, &$seen, &$count ): string {
				if ( 0 !== stripos( $match[0], '<a' ) || $count >= $max ) {
					return $match[0];
				}
				++$count;

				return self::rewrite_tag( $match[0], $map, $seen );
			},
			$html
		);

		return is_string( $out ) ? $out : $html;
	}

	/** The anchor tag with its first href passed through the map; nothing else in it changes. */
	private static function rewrite_tag( string $tag, callable $map, array &$seen ): string {
		if ( ! preg_match_all( self::ATTRIBUTE, $tag, $attributes, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, 2 ) ) {
			return $tag;
		}

		foreach ( $attributes as $attribute ) {
			if ( 'href' !== strtolower( $attribute[1][0] ) ) {
				continue;
			}

			foreach ( [ 2, 3, 4 ] as $group ) {
				if ( isset( $attribute[ $group ] ) && -1 !== $attribute[ $group ][1] ) {
					$written = html_entity_decode( $attribute[ $group ][0], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					if ( ! array_key_exists( $written, $seen ) ) {
						$seen[ $written ] = (string) $map( $written );
					}
					if ( $seen[ $written ] === $written ) {
						return $tag;
					}

					$escaped = esc_attr( $seen[ $written ] );

					return 4 === $group
						? substr( $tag, 0, $attribute[ $group ][1] ) . '"' . $escaped . '"' . substr( $tag, $attribute[ $group ][1] + strlen( $attribute[ $group ][0] ) )
						: substr( $tag, 0, $attribute[ $group ][1] ) . $escaped . substr( $tag, $attribute[ $group ][1] + strlen( $attribute[ $group ][0] ) );
				}
			}

			return $tag;
		}

		return $tag;
	}
}
