<?php
/** Cached dashboard rates and the plugin's public support destination. @package MRN_Price_Engine */
namespace MRNPE\Price_Engine;

defined( 'ABSPATH' ) || exit;

final class Dashboard {
	public const SUPPORT_URL = 'https://mrnwp.ir/mrnnerkh/#respond';

	public function __construct( private Asset_Repository $assets ) {}

	private function allowed(): bool {
		return current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
	}

	public function register(): void {
		add_action( 'wp_dashboard_setup', array( $this, 'setup' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'styles' ) );
		add_action( 'admin_menu', array( $this, 'menu' ), 35 );
		add_action( 'admin_footer', array( $this, 'footer' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( MRNPE_FILE ), array( $this, 'links' ) );
	}

	public function setup(): void {
		if ( $this->allowed() ) {
			wp_add_dashboard_widget( 'mrnpe_market_rates', __( 'آخرین نرخ دلار و طلا — MRN', 'mrn-gold-currency-pricing' ), array( $this, 'widget' ) );
		}
	}

	public function styles( string $hook ): void {
		if ( $this->allowed() && ( 'index.php' === $hook || str_contains( $hook, 'mrnpe-pricing' ) ) ) {
			wp_enqueue_style( 'mrnpe-dashboard', MRNPE_URL . 'assets/css/dashboard.css', array(), MRNPE_VERSION );
		}
	}

	/** Pick the latest valid local quote; empty default assets do not hide configured sources. */
	public static function select_rates( array $assets ): array {
		$rates = array( 'usd' => null, 'gold' => null );
		foreach ( $assets as $asset ) {
			if ( ! in_array( strtoupper( $asset->quote_currency ), array( 'IRT', 'IRR' ), true ) || ! is_numeric( $asset->value ) || ! is_finite( (float) $asset->value ) || (float) $asset->value <= 0 ) { continue; }
			$symbol = strtoupper( $asset->symbol );
			$key = preg_match( '/^USD_(IRT|IRR)$/D', $symbol ) ? 'usd' : ( preg_match( '/^GOLD_18K(?:_|$)/D', $symbol ) ? 'gold' : '' );
			if ( ! $key ) { continue; }
			$timestamp = empty( $asset->updated_at ) ? 0 : ( strtotime( $asset->updated_at . ' UTC' ) ?: 0 );
			if ( ! $rates[ $key ] || $timestamp > $rates[ $key ]['timestamp'] ) {
				$rates[ $key ] = array( 'value' => (float) $asset->value / ( 'IRR' === strtoupper( $asset->quote_currency ) ? 10 : 1 ), 'timestamp' => $timestamp, 'name' => $asset->name );
			}
		}
		return $rates;
	}

	public function widget(): void {
		if ( ! $this->allowed() ) { return; }
		$rates = self::select_rates( $this->assets->all() );
		?>
		<div class="mrnpe-market" dir="rtl">
			<div class="mrnpe-market__brand"><img src="<?php echo esc_url( MRNPE_URL . 'assets/images/logo.png' ); ?>" alt="" width="34" height="34"><div><strong>MRN Nerkh</strong><small><?php esc_html_e( 'آخرین نرخ‌های ذخیره‌شدهٔ سایت', 'mrn-gold-currency-pricing' ); ?></small></div><bdi>v<?php echo esc_html( MRNPE_VERSION ); ?></bdi></div>
			<div class="mrnpe-market__rates">
			<?php foreach ( array( 'usd' => __( 'دلار آمریکا', 'mrn-gold-currency-pricing' ), 'gold' => __( 'هر گرم طلای ۱۸ عیار', 'mrn-gold-currency-pricing' ) ) as $key => $label ) : $rate = $rates[ $key ]; ?>
				<section class="mrnpe-market__rate"><h3><?php echo esc_html( $label ); ?></h3>
				<?php if ( $rate ) : ?>
					<strong><bdi><?php echo esc_html( number_format_i18n( $rate['value'], 0 ) ); ?></bdi> <small><?php esc_html_e( 'تومان', 'mrn-gold-currency-pricing' ); ?></small></strong>
					<span><?php echo esc_html( $rate['name'] ); ?></span>
					<?php if ( $rate['timestamp'] ) : ?><time datetime="<?php echo esc_attr( gmdate( DATE_W3C, $rate['timestamp'] ) ); ?>"><?php echo esc_html( wp_date( 'Y/m/d H:i', $rate['timestamp'] ) ); ?></time><?php endif; ?>
					<?php if ( ! $rate['timestamp'] || time() - $rate['timestamp'] > max( 1, (int) Settings::get( 'stale_after_minutes', 60 ) ) * MINUTE_IN_SECONDS ) : ?><em><?php esc_html_e( 'نیاز به به‌روزرسانی نرخ', 'mrn-gold-currency-pricing' ); ?></em><?php endif; ?>
				<?php else : ?><strong>—</strong><span><?php esc_html_e( 'هنوز نرخ معتبری ذخیره نشده است.', 'mrn-gold-currency-pricing' ); ?></span><?php endif; ?>
				</section>
			<?php endforeach; ?>
			</div>
			<div class="mrnpe-market__links"><a href="<?php echo esc_url( admin_url( 'admin.php?page=mrnpe-pricing-rates' ) ); ?>"><?php esc_html_e( 'مدیریت نرخ‌ها', 'mrn-gold-currency-pricing' ); ?></a><?php self::support_link(); ?></div>
		</div>
		<?php
	}

	public static function support_link(): void {
		echo '<a href="' . esc_url( self::SUPPORT_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'نظرات، پیشنهادات و پشتیبانی', 'mrn-gold-currency-pricing' ) . ' ↗</a>';
	}

	public function menu(): void {
		add_submenu_page( 'mrnpe-pricing', __( 'پشتیبانی MRN Nerkh', 'mrn-gold-currency-pricing' ), __( 'پشتیبانی و پیشنهادات', 'mrn-gold-currency-pricing' ), 'manage_woocommerce', 'mrnpe-pricing-support', array( $this, 'support' ) );
	}

	public function support(): void {
		if ( ! $this->allowed() ) { return; }
		?><div class="wrap" dir="rtl"><h1><?php esc_html_e( 'پشتیبانی و پیشنهادات MRN Nerkh', 'mrn-gold-currency-pricing' ); ?></h1><section class="mrnpe-support"><h2><?php esc_html_e( 'سؤال، مشکل یا پیشنهادی دارید؟', 'mrn-gold-currency-pricing' ); ?></h2><p><?php esc_html_e( 'در بخش نظرات صفحهٔ اختصاصی افزونه در MRNWP، سؤال یا پیشنهادتان را ثبت کنید. برای بررسی بهتر مشکلات، نسخهٔ افزونه و شرح اتفاقی که افتاده را بنویسید.', 'mrn-gold-currency-pricing' ); ?></p><?php self::support_link(); ?></section></div><?php
	}

	public function footer(): void {
		$screen = get_current_screen();
		if ( ! $this->allowed() || ! $screen || ! str_contains( $screen->id, 'mrnpe-pricing' ) || str_contains( $screen->id, 'support' ) ) { return; }
		echo '<div class="mrnpe-support mrnpe-support--footer" dir="rtl">';
		echo '<p>' . esc_html__( 'برای ثبت نظر، پیشنهاد قابلیت جدید یا دریافت پشتیبانی، به صفحهٔ افزونه در MRNWP سر بزنید.', 'mrn-gold-currency-pricing' ) . '</p>';
		self::support_link();
		echo '</div>';
	}

	public function links( array $links ): array {
		$links[] = '<a href="' . esc_url( self::SUPPORT_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'پشتیبانی', 'mrn-gold-currency-pricing' ) . '</a>';
		return $links;
	}
}
