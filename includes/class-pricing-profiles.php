<?php
/** Reusable, opt-in pricing profiles. @package MRN_Price_Engine */
namespace MRNPE\Price_Engine;

final class Pricing_Profiles {
	public static function all(): array {
		return (array) get_option( 'mrnpe_price_profiles', array() );
	}

	public static function sanitize( array $raw ): array {
		$name = sanitize_text_field( (string) ( $raw['name'] ?? '' ) );
		if ( '' === $name || ! in_array( $raw['kind'] ?? '', array( 'gold', 'tiered' ), true ) ) {
			throw new \InvalidArgumentException( 'نام و روش محاسبهٔ الگو را مشخص کنید.' );
		}
		$result = array(
			'name' => $name, 'kind' => $raw['kind'],
			'asset_id' => absint( $raw['asset_id'] ?? 0 ),
			'wage_type' => in_array( $raw['wage_type'] ?? '', array( 'fixed', 'per_unit', 'percent' ), true ) ? $raw['wage_type'] : 'fixed',
			'wage' => Price_Number::parse( $raw['wage'] ?? 0 ),
			'profit' => Price_Number::parse( $raw['profit'] ?? 0, 0, 1000 ),
			'profit_base' => ( $raw['profit_base'] ?? '' ) === 'material' ? 'material' : 'with_wage',
		);
		if ( ! $result['asset_id'] ) {
			throw new \InvalidArgumentException( 'نرخ مبنای الگو را انتخاب کنید.' );
		}
		$result = array_merge( $result, self::rounding( $raw ) );
		$result['tiers'] = 'tiered' === $result['kind'] ? self::bands( (array) ( $raw['tiers'] ?? array() ), 'multiplier' ) : array();
		$result['rounding_rules'] = empty( $raw['use_rounding_rules'] ) ? array() : self::bands( (array) ( $raw['rounding_rules'] ?? array() ), 'rounding' );
		return $result;
	}

	public static function rounding( array $raw ): array {
		$mode = (string) ( $raw['rounding_mode'] ?? 'nearest' );
		if ( ! in_array( $mode, array( 'none', 'nearest', 'up', 'down' ), true ) ) {
			throw new \InvalidArgumentException( 'روش گرد کردن معتبر نیست.' );
		}
		$step = Price_Number::parse( $raw['rounding_step'] ?? 0 );
		$offset = Price_Number::parse( $raw['rounding_offset'] ?? 0 );
		if ( $offset && ( ! $step || $offset >= $step ) ) {
			throw new \InvalidArgumentException( 'پایان قیمت باید کوچک‌تر از گام گرد کردن باشد.' );
		}
		return array( 'rounding_step' => $step, 'rounding_mode' => $mode, 'rounding_offset' => $offset );
	}

	/** Upper bounds are inclusive; the last, unbounded row is required. */
	public static function bands( array $rows, string $kind ): array {
		$bands = array();
		$previous = -1;
		if ( ! $rows || count( $rows ) > 50 ) {
			throw new \InvalidArgumentException( 'بین ۱ تا ۵۰ بازه تعریف کنید.' );
		}
		foreach ( array_values( $rows ) as $index => $row ) {
			if ( ! is_array( $row ) ) {
				throw new \InvalidArgumentException( 'ساختار بازه معتبر نیست.' );
			}
			$upper = trim( (string) ( $row['upper'] ?? '' ) );
			$upper = '' === $upper ? null : Price_Number::parse( $upper );
			if ( ( null === $upper && $index !== count( $rows ) - 1 ) || ( null !== $upper && $upper <= $previous ) ) {
				throw new \InvalidArgumentException( 'سقف بازه‌ها باید صعودی باشد؛ فقط سقف آخرین ردیف را خالی بگذارید.' );
			}
			$band = array( 'upper' => $upper );
			$band = array_merge( $band, 'rounding' === $kind ? self::rounding( $row ) : array( 'multiplier' => Price_Number::parse( $row['multiplier'] ?? '', 0.000001, 1000 ) ) );
			$bands[] = $band;
			$previous = $upper ?? $previous;
		}
		if ( null !== $bands[ count( $bands ) - 1 ]['upper'] ) {
			throw new \InvalidArgumentException( 'سقف آخرین بازه را خالی بگذارید تا تمام قیمت‌ها پوشش داده شوند.' );
		}
		return $bands;
	}
}
