<?php
/** Accessible conversion calculator using cached quotes only. @package MRN_Price_Engine */
namespace MRNPE\Price_Engine;
defined( 'ABSPATH' ) || exit;
final class Rate_Calculator {
	public function __construct( private Local_Rates $rates ) {}
	public function register(): void { add_shortcode( 'mrnpe_calculator', array( $this, 'render' ) ); }
	public function render( array $atts = array() ): string {
		$atts = shortcode_atts( array( 'symbols' => '', 'currency' => '', 'default' => '', 'title' => 'محاسبه‌گر طلا و ارز' ), $atts, 'mrnpe_calculator' );
		$symbols = array_filter( array_map( 'trim', explode( ',', (string) $atts['symbols'] ) ) );
		$currency = strtoupper( sanitize_key( (string) $atts['currency'] ) );
		if ( $currency && ! preg_match( '/^[A-Z]{3}$/D', $currency ) ) { return ''; }
		$quotes = $this->rates->all( $symbols, $currency ?: null );
		if ( ! $quotes ) { return '<p>' . esc_html__( 'نرخ معتبر برای محاسبه در دسترس نیست.', 'mrn-gold-currency-pricing' ) . '</p>'; }
		wp_enqueue_style( 'mrnpe-calculator', MRNPE_URL . 'assets/css/calculator.css', array(), MRNPE_VERSION );
		wp_enqueue_script( 'mrnpe-calculator', MRNPE_URL . 'assets/js/calculator.js', array(), MRNPE_VERSION, true );
		$id = wp_unique_id( 'mrnpe-calc-' );
		$selected = isset( $quotes[ $atts['default'] ] ) ? $atts['default'] : array_key_first( $quotes );
		ob_start(); ?>
		<section class="mrnpe-calculator" dir="rtl" data-mrnpe-calculator data-quotes="<?php echo esc_attr( wp_json_encode( $quotes ) ); ?>">
			<h3><?php echo esc_html( $atts['title'] ); ?></h3>
			<div class="mrnpe-calculator__fields"><label for="<?php echo esc_attr( $id . '-symbol' ); ?>"><?php esc_html_e( 'ارز / طلا', 'mrn-gold-currency-pricing' ); ?><select id="<?php echo esc_attr( $id . '-symbol' ); ?>" data-calc-symbol><?php foreach ( $quotes as $symbol => $quote ) : ?><option value="<?php echo esc_attr( $symbol ); ?>" <?php selected( $selected, $symbol ); ?>><?php echo esc_html( $quote['name'] . ' · ' . $quote['unit'] ); ?></option><?php endforeach; ?></select></label>
			<label for="<?php echo esc_attr( $id . '-amount' ); ?>"><?php esc_html_e( 'مقدار / وزن', 'mrn-gold-currency-pricing' ); ?><input id="<?php echo esc_attr( $id . '-amount' ); ?>" data-calc-amount type="text" inputmode="decimal" value="1" maxlength="24" autocomplete="off"></label></div>
			<p data-calc-rate></p><div class="mrnpe-calculator__result" aria-live="polite" aria-atomic="true"><span><?php esc_html_e( 'مبلغ تقریبی', 'mrn-gold-currency-pricing' ); ?></span><output data-calc-result>—</output></div><p data-calc-status></p>
			<small><?php esc_html_e( 'بر اساس آخرین نرخ ذخیره‌شده؛ این برآورد شامل اجرت، سود، مالیات و تخفیف محصول نیست.', 'mrn-gold-currency-pricing' ); ?></small>
		</section>
		<?php return ob_get_clean();
	}
}
