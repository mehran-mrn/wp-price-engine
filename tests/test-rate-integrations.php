<?php
/** Contract tests: no Gravity Forms installation or external provider is required. */
namespace MRNPE\Price_Engine {
	define( 'ABSPATH', __DIR__ ); define( 'MINUTE_IN_SECONDS', 60 );
	final class Asset_Repository {
		public array $rows = array();
		public function find( $symbol ) { return $this->rows[ $symbol ] ?? null; }
		public function all( $filters = array() ) { return array_filter( $this->rows, fn( $row ) => empty( $filters['symbols'] ) || in_array( $row->symbol, $filters['symbols'], true ) ); }
	}
	final class Pricing_Engine {
		public function normalize_asset_rate( $asset, $currency ) { return array( 'value' => $asset->value * ( 'IRR' === $currency ? 10 : 1 ), 'to' => $currency ?: 'IRT' ); }
	}
	final class Settings { public static function get( $key, $default ) { return $default; } }
}
namespace {
	function is_wp_error( $value ) { return false; }
	function current_filter() { return $GLOBALS['hook'] ?? ''; }
	function wp_json_encode( $value ) { return json_encode( $value ); }
	function gform_update_meta( $id, $key, $value ) { $GLOBALS['entries'][ $id ][ $key ] = $value; }
	function gform_get_meta( $id, $key ) { return $GLOBALS['entries'][ $id ][ $key ] ?? ''; }
	function check( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }
	require dirname( __DIR__ ) . '/includes/class-local-rates.php';
	require dirname( __DIR__ ) . '/includes/class-gravity-forms.php';
	$assets = new MRNPE\Price_Engine\Asset_Repository();
	$assets->rows['USD_IRT'] = (object) array( 'symbol' => 'USD_IRT', 'name' => 'Dollar', 'unit' => 'USD', 'value' => 100, 'updated_at' => gmdate( 'Y-m-d H:i:s' ), 'secret' => 'not-public' );
	$rates = new MRNPE\Price_Engine\Local_Rates( $assets, new MRNPE\Price_Engine\Pricing_Engine() );
	check( 1000.0 === $rates->quote( 'USD_IRT', 'IRR' )['value'], 'Rial conversion' );
	check( ! isset( $rates->quote( 'USD_IRT' )['secret'] ), 'Private fields excluded' );
	check( null === $rates->quote( 'MISSING' ), 'Missing rate is not zero' );
	check( array() === $rates->all( array( 'MISSING' ) ), 'Symbol selection is respected' );
	$assets->rows['USD_IRT']->updated_at = '2020-01-01 00:00:00';
	check( $rates->quote( 'USD_IRT' )['stale'], 'Old quote is marked stale' );
	$bridge = new MRNPE\Price_Engine\Gravity_Forms( $rates );
	$field = (object) array( 'id' => 3, 'type' => 'number', 'allowsPrepopulate' => true, 'inputName' => 'mrnpe_rate_USD_IRT', 'defaultValue' => 'untouched' );
	$form = array( 'id' => 1, 'fields' => array( $field ) );
	$bridge->populate( $form ); check( 'untouched' === $field->defaultValue, 'Disabled form unchanged' );
	$form['mrnpe_rates_enabled'] = '1'; $GLOBALS['hook'] = 'gform_pre_validation'; $_POST['input_3'] = '1';
	$bridge->populate( $form ); check( '100' === $_POST['input_3'], 'Client-supplied rate overwritten before validation' );
	$bridge->capture( array( 'id' => 7 ), $form );
	$assets->rows['USD_IRT']->value = 200;
	check( '100' === $bridge->replace( '{mrnpe_rate:USD_IRT}', $form, array( 'id' => 7 ) ), 'Historical notification uses entry snapshot' );
	check( '' === $bridge->replace( '{mrnpe_rate:USD_IRT}', $form, array( 'id' => 8 ) ), 'Historical missing snapshot never uses a new rate' );
	check( '{mrnpe_rate:USD_IRT}' === $bridge->replace( '{mrnpe_rate:USD_IRT}', false ), 'Formless merge context is safe' );
	$missing = clone $field; $missing->inputName = 'mrnpe_rate_MISSING';
	check( ! $bridge->validate( array( 'is_valid' => true ), '', $form, $missing )['is_valid'], 'Missing rate blocks submission' );
	foreach ( array( 0, -1, INF, 'invalid' ) as $invalid ) { $assets->rows['USD_IRT']->value = $invalid; check( null === $rates->quote( 'USD_IRT' ), 'Invalid rate excluded' ); }
	echo "Rate integration contract tests passed.\n";
}
