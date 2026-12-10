<?php
/** Public local quotes for calculators and form integrations. @package MRN_Price_Engine */
namespace MRNPE\Price_Engine;
defined( 'ABSPATH' ) || exit;
final class Local_Rates {
	public function __construct( private Asset_Repository $assets, private Pricing_Engine $pricing ) {}
	public function quote( string $symbol, ?string $currency = null ): ?array {
		$asset = $this->assets->find( $symbol );
		if ( ! $asset || 'inactive' === ( $asset->status ?? '' ) || ! is_numeric( $asset->value ) || ! is_finite( (float) $asset->value ) || (float) $asset->value <= 0 ) { return null; }
		$conversion = $this->pricing->normalize_asset_rate( $asset, $currency );
		if ( is_wp_error( $conversion ) || ! is_finite( (float) $conversion['value'] ) || $conversion['value'] <= 0 ) { return null; }
		$timestamp = empty( $asset->updated_at ) ? 0 : ( strtotime( $asset->updated_at . ' UTC' ) ?: 0 );
		return array( 'symbol' => $asset->symbol, 'name' => $asset->name, 'unit' => $asset->unit, 'value' => (float) $conversion['value'], 'currency' => $conversion['to'], 'updated_at' => $timestamp, 'stale' => 'error' === ( $asset->status ?? '' ) || ! $timestamp || time() - $timestamp > max( 1, (int) Settings::get( 'stale_after_minutes', 60 ) ) * MINUTE_IN_SECONDS );
	}
	public function all( array $symbols = array(), ?string $currency = null ): array {
		$quotes = array();
		foreach ( $this->assets->all( $symbols ? array( 'symbols' => $symbols ) : array() ) as $asset ) {
			if ( $symbols && ! in_array( (string) $asset->symbol, array_map( 'strtoupper', $symbols ), true ) ) { continue; }
			$quote = $this->quote( (string) $asset->symbol, $currency );
			if ( $quote ) { $quotes[ $asset->symbol ] = $quote; }
		}
		return $quotes;
	}
}
