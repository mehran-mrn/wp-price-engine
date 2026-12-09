<?php
/** Numeric inputs shared by pricing forms and spreadsheets. @package MRN_Price_Engine */
namespace MRNPE\Price_Engine;

final class Price_Number {
	public static function parse( mixed $value, float $min = 0, float $max = 1000000000000 ): float {
		if ( is_int( $value ) || is_float( $value ) ) {
			if ( ! is_finite( (float) $value ) || $value < $min || $value > $max ) { throw new \InvalidArgumentException( 'عدد خارج از محدوده یا نامعتبر است.' ); }
			return (float) $value;
		}
		if ( ! is_scalar( $value ) || is_bool( $value ) ) {
			throw new \InvalidArgumentException( 'عدد معتبر وارد کنید.' );
		}
		$text = strtr( trim( (string) $value ), array_combine( preg_split( '//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY ), str_split( '01234567890123456789' ) ) );
		$text = str_replace( array( '٬', '٫' ), array( ',', '.' ), $text );
		if ( str_contains( $text, ',' ) && ! preg_match( '/^-?\d{1,3}(?:,\d{3})+(?:\.\d+)?$/D', $text ) ) {
			throw new \InvalidArgumentException( 'جداکنندهٔ هزارگان یا اعشار معتبر نیست.' );
		}
		$text = str_replace( ',', '', $text );
		if ( ! preg_match( '/^-?\d+(?:\.\d+)?$/D', $text ) || ! is_finite( (float) $text ) || (float) $text < $min || (float) $text > $max ) {
			throw new \InvalidArgumentException( 'عدد خارج از محدوده یا نامعتبر است.' );
		}
		return (float) $text;
	}
}
