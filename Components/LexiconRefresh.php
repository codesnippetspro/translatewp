<?php

namespace TranslateWP\Components;

use TranslateWP\Functionality\Indexer;

class LexiconRefresh {

	public const OPTION     = 'translatewp_lexicon_refresh';
	public const RUN_OPTION = 'translatewp_lexicon_refresh_run';
	public const META_PREFIX = '_twp_lexicon_';

	public const WALKING  = 'walking';
	public const FOUND    = 'found';
	public const SENDING  = 'sending';
	public const WAITING  = 'waiting';
	public const SETTLING = 'settling';
	public const DONE     = 'done';

	public const SCOPE_TERMS = 'terms';
	public const SCOPE_ALL   = 'all';

	public const WIDE_TERMS = 'terms';
	public const WIDE_MANY  = 'many';
	public const WIDE_MOST  = 'most';

	public const MAX_TERMS          = 50;
	public const MAX_TERM_LENGTH    = 200;
	public const MAX_DISTINCT_TEXTS = 5000;
	public const MAX_SHARE_PERCENT  = 50;
	public const MAX_ALL_TEXTS      = 50000;

	public static function begin( array $terms, array $languages = [] ): bool {
		return self::propose( self::SCOPE_TERMS, $terms, $languages );
	}

	/**
	 * Proposes a refresh of every text in the given languages; none given means
	 * every translation language. A proposal still waiting joins it.
	 *
	 * @param string[] $languages Locales the change applies to.
	 */
	public static function begin_all( array $languages = [] ): bool {
		return self::propose( self::SCOPE_ALL, [], $languages );
	}

	private static function propose( string $scope, array $terms, array $languages ): bool {
		if ( ! DemandReads::enabled() ) {
			return false;
		}

		$previous = self::plan();
		$scope    = null !== $previous && self::SCOPE_ALL === ( $previous['scope'] ?? self::SCOPE_TERMS ) ? self::SCOPE_ALL : $scope;
		$all      = [] === $languages || ( null !== $previous && [] === (array) $previous['asked_languages'] );
		$asked    = $all ? [] : array_values( array_unique( array_merge( null !== $previous ? (array) $previous['asked_languages'] : [], array_map( 'strval', $languages ) ) ) );
		$clean    = null !== $previous ? array_combine( (array) $previous['terms'], (array) $previous['terms'] ) : [];
		foreach ( $terms as $term ) {
			$term = trim( (string) preg_replace( '/\s+/u', ' ', (string) $term ) );
			if ( '' !== $term && mb_strlen( $term, 'UTF-8' ) <= self::MAX_TERM_LENGTH ) {
				$clean[ $term ] = $term;
			}
		}
		$clean = array_values( $clean );
		if ( self::SCOPE_TERMS === $scope && [] === $clean ) {
			return false;
		}

		$targets = Indexer::target_languages( null );
		$wanted  = [] === $asked ? $targets : array_values( array_intersect( $targets, $asked ) );
		if ( [] === $wanted ) {
			return false;
		}

		if ( null !== $previous ) {
			delete_post_meta_by_key( self::META_PREFIX . $previous['id'] );
		}

		$compiled = self::SCOPE_TERMS === $scope && count( $clean ) > self::MAX_TERMS ? LexiconMatcher::EVERYTHING : '';
		update_option(
			self::OPTION,
			[
				'id'              => bin2hex( random_bytes( 6 ) ),
				'at'              => EngineLock::now(),
				'scope'           => $scope,
				'more'            => false,
				'terms'           => $clean,
				'asked_languages' => $asked,
				'languages'       => $wanted,
				'state'           => self::WALKING,
				'cursor'          => 0,
				'pages_seen'      => 0,
				'corrections'     => null,
				'retry_at'        => 0,
				'keys'            => [],
				'texts'           => 0,
				'pages'           => 0,
				'translations'    => 0,
				'items_total'     => 0,
				'items_matched'   => 0,
				'rows'            => 0,
				'wide'            => LexiconMatcher::EVERYTHING === $compiled ? self::WIDE_TERMS : '',
			],
			false
		);

		return true;
	}

	public static function plan(): ?array {
		$plan = get_option( self::OPTION, null );

		return is_array( $plan ) && isset( $plan['id'], $plan['state'], $plan['terms'], $plan['languages'] ) ? $plan : null;
	}

	public static function run(): ?array {
		$run = get_option( self::RUN_OPTION, null );

		return is_array( $run ) && isset( $run['id'], $run['state'], $run['languages'] ) ? $run : null;
	}

	public static function save( array $plan ): void {
		update_option( self::OPTION, $plan, false );
	}

	public static function save_run( array $run ): void {
		update_option( self::RUN_OPTION, $run, false );
	}

	public static function walking(): bool {
		$plan = self::plan();

		return null !== $plan && self::WALKING === $plan['state'];
	}

	public static function running(): bool {
		$run = self::run();

		return null !== $run && in_array( $run['state'], [ self::SENDING, self::WAITING, self::SETTLING ], true );
	}

	public static function due( int $now ): ?int {
		$times = [];
		$plan  = self::plan();
		if ( null !== $plan && self::WALKING === $plan['state'] ) {
			$times[] = max( 0, (int) ( $plan['retry_at'] ?? 0 ) );
		}
		$run = self::run();
		if ( self::running() ) {
			$times[] = max( 0, (int) ( self::run()['check_at'] ?? 0 ) );
		}

		return $times ? min( $times ) : null;
	}

	public static function confirm( string $plan_id ): string {
		$plan = self::plan();
		if ( null === $plan || $plan['id'] !== $plan_id ) {
			return 'changed';
		}
		if ( self::FOUND !== $plan['state'] || ( '' === $plan['wide'] && 0 === (int) $plan['translations'] ) ) {
			return 'not_ready';
		}
		if ( self::running() ) {
			return 'busy';
		}

		$previous = self::run();
		if ( null !== $previous ) {
			delete_post_meta_by_key( self::META_PREFIX . $previous['id'] );
		}

		$run = [
			'id'           => $plan['id'],
			'scope'        => (string) ( $plan['scope'] ?? self::SCOPE_TERMS ),
			'languages'    => $plan['languages'],
			'wide'         => $plan['wide'],
			'texts'        => (int) $plan['texts'],
			'pages'        => (int) $plan['pages'],
			'translations' => (int) $plan['translations'],
			'rows'         => (int) $plan['rows'],
			'state'        => self::SENDING,
			'cursor'       => 0,
			'deferred'     => [],
			'sent'         => 0,
			'check_at'     => 0,
			'confirmed_at' => EngineLock::now(),
		];
		delete_option( self::OPTION );

		if ( '' !== $run['wide'] ) {
			$result      = ( new Indexer() )->retranslate_everything( $run['languages'] );
			$run['sent'] = (int) ( $result['requeued'] ?? 0 );
			$run['state'] = self::DONE;
		}
		self::save_run( $run );

		return 'started';
	}

	public static function cancel(): void {
		$plan = self::plan();
		if ( null !== $plan ) {
			delete_post_meta_by_key( self::META_PREFIX . $plan['id'] );
		}
		delete_option( self::OPTION );
	}

	public static function summary(): array {
		$plan = self::plan();
		$run  = self::run();

		return [
			'plan' => null === $plan ? null : [
				'id'           => (string) $plan['id'],
				'state'        => (string) $plan['state'],
				'scope'        => (string) ( $plan['scope'] ?? self::SCOPE_TERMS ),
				'more'         => ! empty( $plan['more'] ),
				'texts'        => (int) $plan['texts'],
				'pages'        => (int) $plan['pages'],
				'languages'    => count( (array) $plan['languages'] ),
				'translations' => (int) $plan['translations'],
				'rows'         => (int) $plan['rows'],
				'looked_at'    => (int) $plan['pages_seen'],
				'wide'         => (string) $plan['wide'],
				'sentence'     => self::sentence( $plan ),
			],
			'run'  => null === $run ? null : [
				'id'           => (string) $run['id'],
				'state'        => (string) $run['state'],
				'scope'        => (string) ( $run['scope'] ?? self::SCOPE_TERMS ),
				'translations' => '' === $run['wide'] ? (int) $run['translations'] : (int) $run['rows'],
				'sent'         => (int) $run['sent'],
				'wide'         => (string) $run['wide'],
			],
		];
	}

	public static function sentence( array $plan ): string {
		if ( self::FOUND !== $plan['state'] ) {
			/* translators: %s: number of pages looked at so far. */
			return sprintf( __( 'Finding the texts this change affects: %s pages looked at so far.', 'translate' ), number_format_i18n( (int) $plan['pages_seen'] ) );
		}

		$languages = count( (array) $plan['languages'] );
		/* translators: %s: number of languages. */
		$in_languages = sprintf( _n( '%s language', '%s languages', $languages, 'translate' ), number_format_i18n( $languages ) );
		if ( '' !== (string) $plan['wide'] ) {
			$pages = (int) $plan['rows'];
			/* translators: %s: number of pages. */
			$on_pages = sprintf( _n( '%s page', '%s pages', $pages, 'translate' ), number_format_i18n( $pages ) );

			/* translators: 1: number of pages, counted once per language, 2: number of languages. */
			return sprintf( __( 'This change cannot be narrowed to the texts that hold its terms. Refreshing means translating %1$s again, across %2$s.', 'translate' ), $on_pages, $in_languages );
		}
		$all = self::SCOPE_ALL === ( $plan['scope'] ?? self::SCOPE_TERMS );
		if ( 0 === (int) $plan['translations'] ) {
			return $all
				? __( 'Nothing in these languages is translated yet, so nothing needs a refresh.', 'translate' )
				: __( 'No translated text contains the changed terms, so nothing needs a refresh.', 'translate' );
		}

		/* translators: %s: number of texts. */
		$texts = sprintf( _n( '%s text', '%s texts', (int) $plan['texts'], 'translate' ), number_format_i18n( (int) $plan['texts'] ) );
		/* translators: %s: number of pages. */
		$pages = sprintf( _n( '%s page', '%s pages', (int) $plan['pages'], 'translate' ), number_format_i18n( (int) $plan['pages'] ) );

		if ( $all && ! empty( $plan['more'] ) ) {
			/* translators: 1: number of texts, 2: number of pages, 3: number of languages. */
			return sprintf( __( 'This change affects more than %1$s on %2$s in %3$s.', 'translate' ), $texts, $pages, $in_languages );
		}
		if ( $all ) {
			/* translators: 1: number of texts, 2: number of pages, 3: number of languages. */
			return sprintf( __( 'This change affects all %1$s on %2$s in %3$s.', 'translate' ), $texts, $pages, $in_languages );
		}

		/* translators: 1: number of texts, 2: number of pages, 3: number of languages. */
		return sprintf( __( 'This change affects %1$s on %2$s in %3$s.', 'translate' ), $texts, $pages, $in_languages );
	}
}
