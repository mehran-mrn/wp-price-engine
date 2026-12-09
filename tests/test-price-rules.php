<?php
declare(strict_types=1);
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function absint( $value ) { return abs( (int) $value ); }
require_once dirname( __DIR__ ) . '/includes/class-price-number.php';
require_once dirname( __DIR__ ) . '/includes/class-pricing-profiles.php';
require_once dirname( __DIR__ ) . '/includes/class-pricing-formula.php';
use MRNPE\Price_Engine\Price_Number as Number;
use MRNPE\Price_Engine\Pricing_Profiles as Profiles;
use MRNPE\Price_Engine\Pricing_Formula as Formula;
function check( bool $value, string $message ): void { if ( ! $value ) { throw new RuntimeException( $message ); } }
function near( float $expected, float $actual ): void { check( abs( $expected - $actual ) < 0.000001, "Expected $expected, got $actual" ); }
function rejects( callable $callback ): void { try { $callback(); } catch ( InvalidArgumentException $error ) { return; } throw new RuntimeException( 'Invalid input accepted' ); }
near( 1234.5, Number::parse( '۱٬۲۳۴٫۵' ) );
near( 0, Number::parse( '۰' ) );
foreach ( array( '', '1,5', '12foo', 'NaN', '1e100', '=4+5', -1, INF, array() ) as $value ) { rejects( fn() => Number::parse( $value ) ); }
$tiers = Profiles::bands( array( array( 'upper' => 2, 'multiplier' => 1.1 ), array( 'upper' => 10, 'multiplier' => 1.05 ), array( 'upper' => '', 'multiplier' => 1.01 ) ), 'multiplier' );
foreach ( array( array( 2, 220 ), array( 2.001, 210.105 ), array( 10, 1050 ), array( 10.01, 1011.01 ) ) as [ $quantity, $expected ] ) { near( $expected, Formula::calculate( 100, array( 'kind' => 'tiered', 'quantity' => $quantity, 'tiers' => $tiers ) )['regular'] ); }
rejects( fn() => Profiles::bands( array( array( 'upper' => 2, 'multiplier' => 1 ) ), 'multiplier' ) );
rejects( fn() => Profiles::bands( array( array( 'upper' => '', 'multiplier' => 1 ), array( 'upper' => '', 'multiplier' => 1 ) ), 'multiplier' ) );
rejects( fn() => Profiles::bands( array( array( 'upper' => 10, 'multiplier' => 1 ), array( 'upper' => 2, 'multiplier' => 1 ), array( 'upper' => '', 'multiplier' => 1 ) ), 'multiplier' ) );
$gold = array( 'kind' => 'gold', 'quantity' => 2, 'wage_type' => 'per_unit', 'wage' => 10, 'profit' => 10, 'profit_base' => 'with_wage' );
$result = Formula::calculate( 100, $gold ); near( 20, $result['wage'] ); near( 22, $result['profit'] ); near( 242, $result['regular'] );
near( 240, Formula::calculate( 100, array_merge( $gold, array( 'profit_base' => 'material' ) ) )['regular'] );
near( 231, Formula::calculate( 100, array_merge( $gold, array( 'wage_type' => 'percent', 'wage' => 5 ) ) )['regular'] );
near( 231, Formula::calculate( 100, array_merge( $gold, array( 'wage_type' => 'fixed', 'wage' => 10 ) ) )['regular'] );
near( 0, Formula::calculate( 100, array( 'quantity' => 0 ) )['regular'] );
near( 2900, Formula::round( 2510, 1000, 'up', 900 ) );
near( 1900, Formula::round( 2510, 1000, 'down', 900 ) );
near( 2900, Formula::round( 2510, 1000, 'nearest', 900 ) );
near( 2510, Formula::round( 2510, 1000, 'none', 900 ) );
near( 0.3, Formula::round( 0.3, 0.1, 'up' ) );
rejects( fn() => Profiles::rounding( array( 'rounding_step' => 100, 'rounding_offset' => 100 ) ) );
$rules = Profiles::bands( array( array( 'upper' => 1000, 'rounding_step' => 100, 'rounding_mode' => 'up' ), array( 'upper' => '', 'rounding_step' => 1000, 'rounding_mode' => 'down' ) ), 'rounding' );
near( 1000, Formula::round_price( 999, array( 'rounding_rules' => $rules ) ) );
near( 1000, Formula::round_price( 1999, array( 'rounding_rules' => $rules ) ) );
$sale = array( 'quantity' => 10, 'sale_enabled' => true, 'sale_percentage' => 10, 'sale_start' => 100, 'sale_end' => 200 );
near( 1000, Formula::calculate( 100, $sale + array( 'now' => 99 ) )['current'] );
near( 900, Formula::calculate( 100, $sale + array( 'now' => 100 ) )['current'] );
near( 1000, Formula::calculate( 100, $sale + array( 'now' => 200 ) )['current'] );
near( 990, Formula::calculate( 100, $sale + array( 'now' => 150, 'adjustment_factor' => 1.1 ) )['current'] );
near( 0, (float) Formula::calculate( 100, array( 'sale_enabled' => true, 'sale_percentage' => 100 ) )['sale'] );
echo "Price rules tests passed.\n";
