<?php

namespace TranslateWP\Components;

/** What one page in one language costs in model tokens on this site, from the usage the dashboard shows. */
class PageLanguageCost {

	/**
	 * The tokens of the usage trend's days divided by the page-languages
	 * translated in them. Null without usage or without a translated page.
	 *
	 * @param array|null $usage The dashboard usage; read from the service when not given.
	 */
	public static function average( ?array $usage = null, ?IndexQueue $queue = null ): ?int {
		$usage  = $usage ?? SiteUsage::dashboard_usage();
		$trend  = is_array( $usage['tokenTrend'] ?? null ) ? $usage['tokenTrend'] : [];
		$tokens = array_sum( array_map( 'intval', array_column( $trend, 'totalTokens' ) ) );
		if ( $tokens <= 0 ) {
			return null;
		}
		$translated = ( $queue ?? new IndexQueue() )->done_push_rows_since( time() - count( $trend ) * DAY_IN_SECONDS );

		return $translated > 0 ? (int) round( $tokens / $translated ) : null;
	}
}
