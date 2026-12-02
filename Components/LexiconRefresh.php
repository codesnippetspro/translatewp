<?php

namespace TranslateWP\Components;

/**
 * What a Lexicon change touches: the terms that changed, the languages they
 * apply to, and how far the walk through the pages the site has read has got.
 * One plan at a time, kept in a single small option; a new change replaces it.
 * Only the engine's step works on it, so it is behind the engine's own switch.
 */
class LexiconRefresh {

	public const OPTION = 'translatewp_lexicon_refresh';

	public const WALKING = 'walking';
	public const FOUND   = 'found';

	private const MAX_TERMS       = 50;
	private const MAX_TERM_LENGTH = 200;

	/**
	 * Starts a plan for changed terms, replacing any earlier one. The languages
	 * are those the change applies to, narrowed to the translation languages
	 * the site has now; none given means all of them. False when the engine is
	 * off or there is nothing usable to look for.
	 *
	 * @param string[] $terms     Term texts, old and new.
	 * @param string[] $languages Locales the change applies to.
	 */
	public static function begin( array $terms, array $languages = [] ): bool {
		if ( ! DemandReads::enabled() ) {
			return false;
		}

		$clean = [];
		foreach ( $terms as $term ) {
			$term = trim( (string) preg_replace( '/\s+/u', ' ', (string) $term ) );
			if ( '' !== $term && mb_strlen( $term, 'UTF-8' ) <= self::MAX_TERM_LENGTH ) {
				$clean[ $term ] = $term;
			}
		}
		$clean = array_slice( array_values( $clean ), 0, self::MAX_TERMS );
		if ( null === LexiconMatcher::compile( $clean ) ) {
			return false;
		}

		$targets = \TranslateWP\Functionality\Indexer::target_languages( null );
		$wanted  = [] === $languages ? $targets : array_values( array_intersect( $targets, array_map( 'strval', $languages ) ) );
		if ( [] === $wanted ) {
			return false;
		}

		update_option(
			self::OPTION,
			[
				'id'           => substr( md5( implode( "\n", $clean ) . '|' . EngineLock::now() ), 0, 12 ),
				'at'           => EngineLock::now(),
				'terms'        => $clean,
				'languages'    => $wanted,
				'state'        => self::WALKING,
				'cursor'       => 0,
				'pages_seen'   => 0,
				'texts'        => 0,
				'pages'        => 0,
				'degraded'     => LexiconMatcher::EVERYTHING === LexiconMatcher::compile( $clean ),
			],
			false
		);

		return true;
	}

	/** The plan, or null when there is none. */
	public static function plan(): ?array {
		$plan = get_option( self::OPTION, null );

		return is_array( $plan ) && isset( $plan['state'], $plan['terms'], $plan['languages'] ) ? $plan : null;
	}

	public static function walking(): bool {
		$plan = self::plan();

		return null !== $plan && self::WALKING === $plan['state'];
	}

	public static function save( array $plan ): void {
		update_option( self::OPTION, $plan, false );
	}

	public static function cancel(): void {
		delete_option( self::OPTION );
	}

	/**
	 * What the owner is told: the counts, exact once the walk has ended.
	 *
	 * @return array{state:string,texts:int,pages:int,languages:int,rows:int,looked_at:int,degraded:bool}|null
	 */
	public static function summary(): ?array {
		$plan = self::plan();
		if ( null === $plan ) {
			return null;
		}

		$languages = count( (array) $plan['languages'] );

		return [
			'state'     => (string) $plan['state'],
			'texts'     => (int) ( $plan['texts'] ?? 0 ),
			'pages'     => (int) ( $plan['pages'] ?? 0 ),
			'languages' => $languages,
			'rows'      => (int) ( $plan['pages'] ?? 0 ) * $languages,
			'looked_at' => (int) ( $plan['pages_seen'] ?? 0 ),
			'degraded'  => ! empty( $plan['degraded'] ),
		];
	}

	/** The count as the owner reads it. */
	public static function sentence( array $summary ): string {
		if ( self::FOUND !== $summary['state'] ) {
			/* translators: %s: number of pages looked at so far. */
			return sprintf( __( 'Finding the texts: %s pages looked at so far.', 'translate' ), number_format_i18n( $summary['looked_at'] ) );
		}
		if ( 0 === $summary['texts'] ) {
			return __( 'No translated text contains the changed terms.', 'translate' );
		}

		/* translators: %s: number of texts. */
		$texts = sprintf( _n( '%s text', '%s texts', $summary['texts'], 'translate' ), number_format_i18n( $summary['texts'] ) );
		/* translators: %s: number of pages. */
		$pages = sprintf( _n( '%s page', '%s pages', $summary['pages'], 'translate' ), number_format_i18n( $summary['pages'] ) );
		/* translators: %s: number of languages. */
		$languages = sprintf( _n( '%s language', '%s languages', $summary['languages'], 'translate' ), number_format_i18n( $summary['languages'] ) );

		/* translators: 1: number of texts, 2: number of pages, 3: number of languages. */
		return sprintf( __( 'This change affects %1$s on %2$s in %3$s.', 'translate' ), $texts, $pages, $languages );
	}
}
