<?php
/**
 * Pure dynamic product price formula.
 *
 * @package MRN_Price_Engine
 */

namespace MRNPE\Price_Engine;

final class Pricing_Formula {
	/**
	 * Calculate regular and optional sale prices.
	 *
	 * Formula:
	 * material = rate × quantity × multiplier
	 * regular  = material + (material × percentage / 100) + fixed
	 * sale     = regular - (regular × sale_percentage / 100) - sale_fixed
	 *
	 * @param float                $rate Local asset rate.
	 * @param array<string, mixed> $config Product configuration.
	 * @return array<string, float|bool|null>
	 */
	public static function calculate( float $rate, array $config ): array {
		$quantity   = max( 0, (float) ( $config['quantity'] ?? 1 ) );
		$multiplier = max( 0, (float) ( $config['multiplier'] ?? 1 ) );
		$percentage = (float) ( $config['percentage'] ?? 0 );
		$fixed      = (float) ( $config['fixed'] ?? 0 );
		$material   = $rate * $quantity * $multiplier;
		$markup     = $material * $percentage / 100;
		$wage       = 0.0;
		$profit     = 0.0;
		if ( 'tiered' === ( $config['kind'] ?? '' ) ) {
			$multiplier = (float) ( self::band( $quantity, $config['tiers'] ?? array() )['multiplier'] ?? 1 );
			$material = $rate * $quantity * $multiplier;
			$markup = 0.0;
			$fixed = 0.0;
		} elseif ( 'gold' === ( $config['kind'] ?? '' ) ) {
			$material = $rate * $quantity;
			$wage = match ( $config['wage_type'] ?? 'fixed' ) {
				'percent' => $material * (float) ( $config['wage'] ?? 0 ) / 100,
				'per_unit' => $quantity * (float) ( $config['wage'] ?? 0 ),
				default => (float) ( $config['wage'] ?? 0 ),
			};
			$profit = ( $material + ( 'material' === ( $config['profit_base'] ?? '' ) ? 0 : $wage ) ) * (float) ( $config['profit'] ?? 0 ) / 100;
			$markup = $wage + $profit;
			$fixed = 0.0;
		}
		$regular    = max( 0, $material + $markup + $fixed );
		$factor = max( 0, (float) ( $config['adjustment_factor'] ?? 1 ) );
		$adjustment = (float) ( $config['adjustment_fixed'] ?? 0 );
		$regular = self::round_price( max( 0, $regular * $factor + $adjustment ), $config );
		$sale       = null;

		if ( ! empty( $config['sale_enabled'] ) ) {
			$sale_percentage = max( 0, min( 100, (float) ( $config['sale_percentage'] ?? 0 ) ) );
			$sale_fixed      = max( 0, (float) ( $config['sale_fixed'] ?? 0 ) );
			$candidate       = $regular - ( $regular * $sale_percentage / 100 ) - $sale_fixed;
			$candidate       = self::round_price( max( 0, $candidate ), ! empty( $config['sale_rounding'] ) ? $config['sale_rounding'] : $config );

			if ( $candidate >= 0 && $candidate < $regular ) {
				$sale = $candidate;
			}
		}

		$now = (int) ( $config['now'] ?? time() );
		$active = ( empty( $config['sale_start'] ) || $now >= (int) $config['sale_start'] ) && ( empty( $config['sale_end'] ) || $now < (int) $config['sale_end'] );
		return array(
			'rate'       => $rate,
			'quantity'   => $quantity,
			'multiplier' => $multiplier,
			'material'   => $material,
			'markup'     => $markup,
			'fixed'      => $fixed,
			'wage'       => $wage,
			'profit'     => $profit,
			'adjustment' => $adjustment,
			'regular'    => $regular,
			'sale'       => $sale,
			'sale_active' => $active && null !== $sale,
			'current'    => $active ? ( $sale ?? $regular ) : $regular,
		);
	}

	/**
	 * Round to a merchant-selected price step.
	 *
	 * @param float  $value Value to round.
	 * @param float  $step Price step. Zero disables step rounding.
	 * @param string $mode nearest, up or down.
	 * @return float
	 */
	public static function round( float $value, float $step, string $mode, float $offset = 0 ): float {
		if ( $step <= 0 || 'none' === $mode ) {
			return round( $value, 6 );
		}

		$scaled = round( ( $value - $offset ) / $step, 10 );
		$scaled = match ( $mode ) {
			'up'   => ceil( $scaled ),
			'down' => floor( $scaled ),
			default => round( $scaled ),
		};

		return max( 0, round( $scaled * $step + $offset, 6 ) );
	}

	public static function band( float $value, array $bands ): array {
		foreach ( $bands as $band ) {
			if ( null === $band['upper'] || $value <= (float) $band['upper'] ) {
				return $band;
			}
		}
		return array();
	}

	public static function round_price( float $value, array $config ): float {
		$rule = self::band( $value, $config['rounding_rules'] ?? array() ) + $config;
		return self::round( $value, (float) ( $rule['rounding_step'] ?? 0 ), (string) ( $rule['rounding_mode'] ?? 'nearest' ), (float) ( $rule['rounding_offset'] ?? 0 ) );
	}
}
