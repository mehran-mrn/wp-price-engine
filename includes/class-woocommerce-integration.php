<?php
/**
 * WooCommerce product editing, runtime pricing and order snapshots.
 *
 * @package MRN_Price_Engine
 */

namespace MRNPE\Price_Engine;

defined( 'ABSPATH' ) || exit;

final class WooCommerce_Integration {
	public function __construct(
		private Asset_Repository $assets,
		private Pricing_Engine $pricing
	) {}

	/**
	 * Register WooCommerce hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'post_row_actions', array( $this, 'recalculate_link' ), 10, 2 );
		add_action( 'woocommerce_variable_product_before_variations', array( $this, 'recalculate_button' ) );
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'product_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'product_panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product' ), 99 );
		add_action( 'woocommerce_variation_options_pricing', array( $this, 'variation_fields' ), 20, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation' ), 99, 2 );

		foreach ( array( 'price', 'regular_price', 'sale_price' ) as $price_type ) {
			add_filter( 'woocommerce_product_get_' . $price_type, array( $this, 'runtime_price' ), 99, 2 );
			add_filter( 'woocommerce_product_variation_get_' . $price_type, array( $this, 'runtime_price' ), 99, 2 );
		}

		add_filter( 'woocommerce_is_purchasable', array( $this, 'is_purchasable' ), 99, 2 );
		add_filter( 'woocommerce_variation_is_purchasable', array( $this, 'is_purchasable' ), 99, 2 );
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'cart_snapshot' ), 20, 3 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply_cart_snapshot' ), 20 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'order_snapshot' ), 20, 4 );
		add_action( 'woocommerce_single_product_summary', array( $this, 'product_breakdown' ), 25 );
	}

	public function recalculate_link( array $actions, \WP_Post $post ): array {
		if ( 'product' === $post->post_type && current_user_can( 'manage_woocommerce' ) && current_user_can( 'edit_post', $post->ID ) ) {
			$product = wc_get_product( $post->ID );
			if ( $product && ( $product->is_type( 'variable' ) || $this->pricing->config( $post->ID )['enabled'] ) ) {
				$actions['mrnpe_recalculate'] = '<a href="' . esc_url( admin_url( 'admin.php?page=mrnpe-pricing-catalog&mrnpe_product=' . $post->ID ) ) . '">' . esc_html__( 'بازسازی قیمت MRN', 'mrn-gold-currency-pricing' ) . '</a>';
			}
		}
		return $actions;
	}

	public function recalculate_button(): void {
		global $post;
		if ( ! $post || ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_post', $post->ID ) ) { return; }
		echo '<p class="form-row form-row-full"><a class="button" href="' . esc_url( admin_url( 'admin.php?page=mrnpe-pricing-catalog&mrnpe_product=' . (int) $post->ID ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'بازسازی قیمت همین محصول و تنوع‌ها با نرخ فعلی', 'mrn-gold-currency-pricing' ) . '</a></p>';
	}
	/**
	 * Add the dedicated product data tab.
	 *
	 * @param array<string, mixed> $tabs Product tabs.
	 * @return array<string, mixed>
	 */
	public function product_tab( array $tabs ): array {
		$tabs['mrnpe'] = array(
			'label'    => __( 'قیمت‌گذاری پویا', 'mrn-gold-currency-pricing' ),
			'target'   => 'mrnpe_product_data',
			'class'    => array( 'show_if_simple', 'show_if_external' ),
			'priority' => 61,
		);
		return $tabs;
	}

	/**
	 * Render simple product formula controls.
	 *
	 * @return void
	 */
	public function product_panel(): void {
		global $post;
		$config = $this->pricing->config( (int) $post->ID );
		?>
		<div id="mrnpe_product_data" class="panel woocommerce_options_panel hidden mrnpe-product-panel">
			<div class="mrnpe-product-intro">
				<strong><?php esc_html_e( 'قیمت زنده، بدون درخواست زنده', 'mrn-gold-currency-pricing' ); ?></strong>
				<span><?php esc_html_e( 'قیمت از آخرین نرخ معتبر محلی محاسبه و برای مرتب‌سازی و فیلتر ووکامرس ذخیره می‌شود.', 'mrn-gold-currency-pricing' ); ?></span>
			</div>
			<?php
			woocommerce_wp_checkbox(
				array(
					'id'          => '_mrnpe_enabled',
					'label'       => __( 'فعال‌سازی قیمت پویا', 'mrn-gold-currency-pricing' ),
					'value'       => $config['enabled'] ? 'yes' : 'no',
					'description' => __( 'قیمت‌های ثابت محصول با فرمول زیر جایگزین می‌شوند.', 'mrn-gold-currency-pricing' ),
				)
			);
			$this->profile_controls( (int) $post->ID, 'mrnpe_formula', $config );
			$this->recalculate_button();
			$this->render_formula_fields( (int) $post->ID, '', $config );
			?>
			<div class="mrnpe-formula-preview" data-mrnpe-preview>
				<span><?php esc_html_e( 'پیش‌نمایش فرمول', 'mrn-gold-currency-pricing' ); ?></span>
				<strong><?php esc_html_e( 'پس از انتخاب نرخ نمایش داده می‌شود', 'mrn-gold-currency-pricing' ); ?></strong>
			</div>
		</div>
		<?php
	}

	/**
	 * Render pricing controls for a variation.
	 *
	 * @param int          $loop Variation loop index.
	 * @param array<mixed> $variation_data Variation data.
	 * @param \WP_Post     $variation Variation post.
	 * @return void
	 */
	public function variation_fields( int $loop, array $variation_data, \WP_Post $variation ): void {
		$config = $this->pricing->config( $variation->ID );
		?>
		<div class="mrnpe-variation-fields form-row form-row-full">
			<label>
				<input type="checkbox" name="mrnpe_variation[<?php echo esc_attr( (string) $loop ); ?>][enabled]" value="yes" <?php checked( $config['enabled'] ); ?>>
				<?php esc_html_e( 'قیمت‌گذاری پویای این متغیر', 'mrn-gold-currency-pricing' ); ?>
			</label>
			<?php $this->profile_controls( (int) $variation->ID, 'mrnpe_variation[' . $loop . ']', $config ); $this->render_variation_formula_fields( $loop, $config ); ?>
		</div>
		<?php
	}

	/**
	 * Shared rich product formula fields.
	 *
	 * @param int                  $product_id Product ID.
	 * @param string               $prefix Field prefix.
	 * @param array<string, mixed> $config Values.
	 * @return void
	 */
	private function render_formula_fields( int $product_id, string $prefix, array $config ): void {
		$options = array( '' => __( 'یک نرخ را انتخاب کنید…', 'mrn-gold-currency-pricing' ) );
		foreach ( $this->assets->all() as $asset ) {
			$rate_label = null !== $asset->value
				? number_format_i18n( (float) $asset->value, wc_get_price_decimals() ) . ' ' . strtoupper( (string) $asset->quote_currency )
				: __( 'بدون نرخ', 'mrn-gold-currency-pricing' );
			$options[ (string) $asset->id ] = sprintf( '%s — %s (%s)', $asset->name, $asset->symbol, $rate_label );
		}

		woocommerce_wp_select(
			array(
				'id'          => '_mrnpe_asset_id',
				'label'       => __( 'نرخ مبنا', 'mrn-gold-currency-pricing' ),
				'value'       => $config['asset_id'],
				'options'     => $options,
				'desc_tip'    => true,
				'description' => __( 'مثلاً قیمت هر گرم طلای ۱۸ عیار.', 'mrn-gold-currency-pricing' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_mrnpe_quantity',
					'label'             => __( 'وزن / مقدار پایه', 'mrn-gold-currency-pricing' ),
				'value'             => $config['quantity'],
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '0.000001',
				),
					'description'       => __( 'برای طلا: وزن به گرم؛ برای الگوی دلاری: قیمت یک واحد محصول به دلار.', 'mrn-gold-currency-pricing' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_mrnpe_multiplier',
				'label'             => __( 'ضریب محصول', 'mrn-gold-currency-pricing' ),
				'value'             => $config['multiplier'],
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '0.000001',
				),
				'description'       => __( 'برای عیار، پرت یا تبدیل واحد؛ مقدار عادی ۱ است.', 'mrn-gold-currency-pricing' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_mrnpe_percentage',
				'label'             => __( 'افزایش درصدی', 'mrn-gold-currency-pricing' ),
				'value'             => $config['percentage'],
				'type'              => 'number',
				'custom_attributes' => array( 'step' => '0.01' ),
				'description'       => '%',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_mrnpe_fixed',
				'label'             => __( 'مبلغ ثابت', 'mrn-gold-currency-pricing' ),
				'value'             => $config['fixed'],
				'type'              => 'number',
				'custom_attributes' => array( 'step' => '1' ),
				'description'       => get_woocommerce_currency_symbol(),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_mrnpe_rounding_step',
				'label'             => __( 'گام گرد کردن', 'mrn-gold-currency-pricing' ),
				'value'             => $config['rounding_step'],
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
				'description'       => __( 'مثلاً ۱۰۰۰؛ صفر یعنی بدون گرد کردن.', 'mrn-gold-currency-pricing' ),
			)
		);
		woocommerce_wp_select(
			array(
				'id'      => '_mrnpe_rounding_mode',
				'label'   => __( 'روش گرد کردن', 'mrn-gold-currency-pricing' ),
				'value'   => $config['rounding_mode'],
				'options' => array(
					'none'    => __( 'بدون گرد کردن', 'mrn-gold-currency-pricing' ),
					'nearest' => __( 'نزدیک‌ترین', 'mrn-gold-currency-pricing' ),
					'up'      => __( 'همیشه رو به بالا', 'mrn-gold-currency-pricing' ),
					'down'    => __( 'همیشه رو به پایین', 'mrn-gold-currency-pricing' ),
				),
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'    => '_mrnpe_sale_enabled',
				'label' => __( 'قیمت فروش ویژه پویا', 'mrn-gold-currency-pricing' ),
				'value' => $config['sale_enabled'] ? 'yes' : 'no',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_mrnpe_sale_percentage',
				'label'             => __( 'تخفیف درصدی', 'mrn-gold-currency-pricing' ),
				'value'             => $config['sale_percentage'],
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => '100',
					'step' => '0.01',
				),
				'description'       => '%',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_mrnpe_sale_fixed',
				'label'             => __( 'تخفیف ثابت', 'mrn-gold-currency-pricing' ),
				'value'             => $config['sale_fixed'],
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
				'description'       => get_woocommerce_currency_symbol(),
			)
		);
	}

	/**
	 * Compact raw fields for variation rows.
	 *
	 * @param int                  $loop Variation loop.
	 * @param array<string, mixed> $config Values.
	 * @return void
	 */
	private function render_variation_formula_fields( int $loop, array $config ): void {
		$name = 'mrnpe_variation[' . $loop . ']';
		?>
		<div class="mrnpe-variation-grid">
			<label><?php esc_html_e( 'نرخ مبنا', 'mrn-gold-currency-pricing' ); ?>
				<select name="<?php echo esc_attr( $name . '[asset_id]' ); ?>">
					<option value=""><?php esc_html_e( 'انتخاب نرخ…', 'mrn-gold-currency-pricing' ); ?></option>
					<?php foreach ( $this->assets->all() as $asset ) : ?>
						<option value="<?php echo esc_attr( (string) $asset->id ); ?>" <?php selected( $config['asset_id'], $asset->id ); ?>><?php echo esc_html( $asset->name . ' — ' . $asset->symbol ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<?php
			$fields = array(
				'quantity'        => __( 'مقدار / وزن', 'mrn-gold-currency-pricing' ),
				'multiplier'      => __( 'ضریب', 'mrn-gold-currency-pricing' ),
				'percentage'      => __( 'افزایش %', 'mrn-gold-currency-pricing' ),
				'fixed'           => __( 'مبلغ ثابت', 'mrn-gold-currency-pricing' ),
				'rounding_step'   => __( 'گام گرد کردن', 'mrn-gold-currency-pricing' ),
				'sale_percentage' => __( 'تخفیف %', 'mrn-gold-currency-pricing' ),
				'sale_fixed'      => __( 'تخفیف ثابت', 'mrn-gold-currency-pricing' ),
			);
			foreach ( $fields as $key => $label ) :
				?>
				<label><?php echo esc_html( $label ); ?>
					<input type="number" step="0.000001" name="<?php echo esc_attr( $name . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( (string) $config[ $key ] ); ?>">
				</label>
			<?php endforeach; ?>
			<label><?php esc_html_e( 'گرد کردن', 'mrn-gold-currency-pricing' ); ?>
				<select name="<?php echo esc_attr( $name . '[rounding_mode]' ); ?>">
						<option value="none" <?php selected( $config['rounding_mode'], 'none' ); ?>><?php esc_html_e( 'بدون گرد کردن', 'mrn-gold-currency-pricing' ); ?></option>
					<option value="nearest" <?php selected( $config['rounding_mode'], 'nearest' ); ?>><?php esc_html_e( 'نزدیک‌ترین', 'mrn-gold-currency-pricing' ); ?></option>
					<option value="up" <?php selected( $config['rounding_mode'], 'up' ); ?>><?php esc_html_e( 'رو به بالا', 'mrn-gold-currency-pricing' ); ?></option>
					<option value="down" <?php selected( $config['rounding_mode'], 'down' ); ?>><?php esc_html_e( 'رو به پایین', 'mrn-gold-currency-pricing' ); ?></option>
				</select>
			</label>
			<label class="mrnpe-check"><input type="checkbox" name="<?php echo esc_attr( $name . '[sale_enabled]' ); ?>" value="yes" <?php checked( $config['sale_enabled'] ); ?>> <?php esc_html_e( 'فروش ویژه', 'mrn-gold-currency-pricing' ); ?></label>
		</div>
		<?php
	}

	/**
	 * Save simple product pricing configuration and materialized price.
	 *
	 * @param \WC_Product $product Product object.
	 * @return void
	 */
	public function save_product( \WC_Product $product ): void {
		if ( $product->is_type( 'variable' ) ) {
			return;
		}

		$this->save_meta( $product->get_id(), wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the product nonce.

		if ( 'yes' === get_post_meta( $product->get_id(), '_mrnpe_enabled', true ) ) {
			$this->pricing->persist( $product );
		}
	}

	/**
	 * Save variation formula.
	 *
	 * @param int $variation_id Variation ID.
	 * @param int $loop Variation loop.
	 * @return void
	 */
	public function save_variation( int $variation_id, int $loop ): void {
		$rows = isset( $_POST['mrnpe_variation'] ) ? wp_unslash( (array) $_POST['mrnpe_variation'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$data = isset( $rows[ $loop ] ) ? (array) $rows[ $loop ] : array();
		$this->save_meta( $variation_id, $data, '' );

		$product = wc_get_product( $variation_id );
		if ( $product && 'yes' === get_post_meta( $variation_id, '_mrnpe_enabled', true ) ) {
			$this->pricing->persist( $product );
		}
	}

	/**
	 * Sanitize and save product pricing meta.
	 *
	 * @param int                  $product_id Product ID.
	 * @param array<string, mixed> $data Request values.
	 * @param string               $field_prefix Optional request field prefix.
	 * @return void
	 */
	private function save_meta( int $product_id, array $data, string $field_prefix = '_' ): void {
			$data = array_merge( $data, isset( $data['mrnpe_formula'] ) && is_array( $data['mrnpe_formula'] ) ? $data['mrnpe_formula'] : array() );
			$profile_id = sanitize_key( $data['profile_id'] ?? '' );
			if ( $profile_id && ! isset( Pricing_Profiles::all()[ $profile_id ] ) ) { return; }
			try {
				$rounding = Pricing_Profiles::rounding( array( 'rounding_step' => $data[ $field_prefix . 'mrnpe_rounding_step' ] ?? $data['rounding_step'] ?? 0, 'rounding_mode' => $data[ $field_prefix . 'mrnpe_rounding_mode' ] ?? $data['rounding_mode'] ?? 'nearest', 'rounding_offset' => $data['rounding_offset'] ?? 0 ) );
				$wage = Price_Number::parse( $data['wage'] ?? 0 );
				$profit = Price_Number::parse( $data['profit'] ?? 0, 0, 1000 );
				$dates = array();
				foreach ( array( 'start', 'end' ) as $key ) {
					$input = trim( (string) ( $data[ 'sale_' . $key ] ?? '' ) );
					$date = '' === $input ? null : \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $input, wp_timezone() );
					if ( false === $date || ( $date && $date->format( 'Y-m-d\TH:i' ) !== $input ) ) { throw new \InvalidArgumentException( 'زمان تخفیف معتبر نیست.' ); }
					$dates[ $key ] = $date ? $date->getTimestamp() : 0;
				}
				if ( $dates['end'] && $dates['start'] && $dates['end'] <= $dates['start'] ) { throw new \InvalidArgumentException( 'پایان تخفیف باید بعد از شروع باشد.' ); }
			} catch ( \InvalidArgumentException $error ) {
				if ( class_exists( '\WC_Admin_Meta_Boxes' ) ) { \WC_Admin_Meta_Boxes::add_error( $error->getMessage() ); }
				return;
			}
			update_post_meta( $product_id, '_mrnpe_profile_id', $profile_id );
			update_post_meta( $product_id, '_mrnpe_profile_override', empty( $data['profile_override'] ) ? 'no' : 'yes' );
			update_post_meta( $product_id, '_mrnpe_wage_type', in_array( $data['wage_type'] ?? '', array( 'fixed', 'per_unit', 'percent' ), true ) ? $data['wage_type'] : 'fixed' );
			update_post_meta( $product_id, '_mrnpe_wage', $wage );
			update_post_meta( $product_id, '_mrnpe_profit', $profit );
			update_post_meta( $product_id, '_mrnpe_profit_base', 'material' === ( $data['profit_base'] ?? '' ) ? 'material' : 'with_wage' );
			update_post_meta( $product_id, '_mrnpe_rounding_override', empty( $data['rounding_override'] ) ? 'no' : 'yes' );
			update_post_meta( $product_id, '_mrnpe_rounding_offset', $rounding['rounding_offset'] );
		$source = array();
		foreach ( array( 'enabled', 'asset_id', 'quantity', 'multiplier', 'percentage', 'fixed', 'rounding_step', 'rounding_mode', 'sale_enabled', 'sale_percentage', 'sale_fixed' ) as $field ) {
			$request_key      = $field_prefix . 'mrnpe_' . $field;
			$source[ $field ] = $data[ $request_key ] ?? $data[ $field ] ?? null;
		}

		update_post_meta( $product_id, '_mrnpe_enabled', 'yes' === $source['enabled'] ? 'yes' : 'no' );
		update_post_meta( $product_id, '_mrnpe_asset_id', absint( $source['asset_id'] ) );
		update_post_meta( $product_id, '_mrnpe_quantity', max( 0, (float) $source['quantity'] ) );
		update_post_meta( $product_id, '_mrnpe_multiplier', max( 0, (float) $source['multiplier'] ) );
		update_post_meta( $product_id, '_mrnpe_percentage', (float) $source['percentage'] );
		update_post_meta( $product_id, '_mrnpe_fixed', (float) $source['fixed'] );
		update_post_meta( $product_id, '_mrnpe_rounding_step', max( 0, (float) $source['rounding_step'] ) );
			update_post_meta( $product_id, '_mrnpe_rounding_mode', $rounding['rounding_mode'] );
		update_post_meta( $product_id, '_mrnpe_sale_enabled', 'yes' === $source['sale_enabled'] ? 'yes' : 'no' );
		update_post_meta( $product_id, '_mrnpe_sale_percentage', max( 0, min( 100, (float) $source['sale_percentage'] ) ) );
			update_post_meta( $product_id, '_mrnpe_sale_fixed', max( 0, (float) $source['sale_fixed'] ) );
			foreach ( array( 'start', 'end' ) as $key ) {
				if ( isset( $data[ 'sale_' . $key ] ) ) {
					update_post_meta( $product_id, '_mrnpe_sale_' . $key, $dates[ $key ] );
				}
			}
	}

		private function profile_controls( int $product_id, string $name, array $config ): void {
			$profiles = array( '' => 'فرمول ساده (فعلی)' );
			foreach ( Pricing_Profiles::all() as $id => $profile ) { $profiles[ $id ] = $profile['name']; }
			?>
			<div class="mrnpe-formula-controls" data-formula-controls data-config="<?php echo esc_attr( wp_json_encode( $config ) ); ?>">
				<?php Price_Tools::select_field( $name . '[profile_id]', 'الگوی قیمت‌گذاری', $profiles, $config['profile_id'] ); ?>
				<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=mrnpe-pricing-catalog&profile=' ) ); ?>" target="_blank" rel="noopener">مدیریت الگوهای طلا و دلار بازه‌ای ↗</a></p>
				<details data-gold-overrides><summary>اجرت و سود اختصاصی این محصول</summary><label class="mrnpe-inline-check"><input type="checkbox" name="<?php echo esc_attr( $name . '[profile_override]' ); ?>" value="1" <?php checked( 'yes', get_post_meta( $product_id, '_mrnpe_profile_override', true ) ); ?>> جایگزینی مقادیر الگو برای این محصول</label><div class="mrnpe-catalog-grid"><?php Price_Tools::gold_fields( $name, $config ); ?></div></details>
				<details data-product-rounding><summary>گرد کردن اختصاصی و زمان تخفیف</summary><label class="mrnpe-inline-check"><input type="checkbox" name="<?php echo esc_attr( $name . '[rounding_override]' ); ?>" value="1" <?php checked( 'yes', get_post_meta( $product_id, '_mrnpe_rounding_override', true ) ); ?>> استفاده از گرد کردن محصول به‌جای الگو</label><label>پایان قیمت در هر گام<input type="number" min="0" step="0.000001" name="<?php echo esc_attr( $name . '[rounding_offset]' ); ?>" value="<?php echo esc_attr( $config['rounding_offset'] ?? 0 ); ?>"></label><div class="mrnpe-catalog-grid"><?php foreach ( array( 'start' => 'شروع تخفیف پویا', 'end' => 'پایان تخفیف پویا' ) as $key => $label ) : ?><label><?php echo esc_html( $label ); ?><input type="datetime-local" name="<?php echo esc_attr( $name . '[sale_' . $key . ']' ); ?>" value="<?php echo esc_attr( empty( $config[ 'sale_' . $key ] ) ? '' : wp_date( 'Y-m-d\TH:i', (int) $config[ 'sale_' . $key ] ) ); ?>"></label><?php endforeach; ?></div></details>
				<p class="mrnpe-catalog-hint" data-profile-hint></p>
			</div>
			<?php
		}

	/**
	 * Return a live local calculation for WooCommerce reads.
	 *
	 * @param string|float $value Stored price.
	 * @param \WC_Product  $product Product.
	 * @return string|float
	 */
	public function runtime_price( string|float $value, \WC_Product $product ): string|float {
		$result = $this->pricing->calculate( $product->get_id() );
		if ( is_wp_error( $result ) ) {
			return $value;
		}

		$filter = current_filter();
		if ( str_ends_with( $filter, '_regular_price' ) ) {
			return wc_format_decimal( $result['regular'] );
		}
		if ( str_ends_with( $filter, '_sale_price' ) ) {
			return $result['sale_active'] ? wc_format_decimal( $result['sale'] ) : '';
		}
		return wc_format_decimal( $result['current'] );
	}

	/**
	 * Disable purchasing only when the merchant chose strict stale handling.
	 *
	 * @param bool        $purchasable Current value.
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	public function is_purchasable( bool $purchasable, \WC_Product $product ): bool {
		if ( 'disable_purchase' !== Settings::get( 'stale_policy', 'last_known' ) ) {
			return $purchasable;
		}

		$result = $this->pricing->calculate( $product->get_id() );
		if ( is_wp_error( $result ) ) {
			return 'mrnpe_not_dynamic' === $result->get_error_code() ? $purchasable : false;
		}

		$stale = max( 1, (int) Settings::get( 'stale_after_minutes', 60 ) ) * MINUTE_IN_SECONDS;
		foreach ( (array) ( $result['rate_assets'] ?? array( $result['asset'] ) ) as $rate_asset ) {
			$updated = $rate_asset->updated_at ? strtotime( $rate_asset->updated_at . ' UTC' ) : 0;
			if ( ! $updated || time() > $updated + $stale ) {
				return false;
			}
		}

		return $purchasable;
	}

	/**
	 * Capture the rate and price when the item enters the cart.
	 *
	 * @param array<string, mixed> $cart_item_data Cart data.
	 * @param int                  $product_id Product ID.
	 * @param int                  $variation_id Variation ID.
	 * @return array<string, mixed>
	 */
	public function cart_snapshot( array $cart_item_data, int $product_id, int $variation_id ): array {
		if ( 'yes' !== Settings::get( 'cart_price_lock', 'yes' ) ) {
			return $cart_item_data;
		}

		$id     = $variation_id ?: $product_id;
		$result = $this->pricing->calculate( $id );
		if ( is_wp_error( $result ) ) {
			return $cart_item_data;
		}

		$cart_item_data['mrnpe_snapshot'] = array(
			'asset_id'          => (int) $result['asset']->id,
			'symbol'            => (string) $result['asset']->symbol,
			'asset_name'        => (string) $result['asset']->name,
			'source_rate'       => (float) $result['source_rate'],
			'source_currency'   => (string) $result['source_currency'],
			'rate'              => (float) $result['rate'],
			'target_currency'   => (string) $result['target_currency'],
			'conversion_path'   => implode( ' → ', (array) $result['conversion']['path'] ),
			'quantity'          => (float) $result['quantity'],
			'price'             => (float) $result['current'],
			'captured_at'       => time(),
			'formula'           => $result['config'],
			'wage'              => $result['wage'],
			'profit'            => $result['profit'],
		);
		return $cart_item_data;
	}

	/**
	 * Keep a cart item at its captured price.
	 *
	 * @param \WC_Cart $cart Cart.
	 * @return void
	 */
	public function apply_cart_snapshot( \WC_Cart $cart ): void {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}

		foreach ( $cart->get_cart() as $item ) {
			if ( isset( $item['mrnpe_snapshot']['price'] ) && isset( $item['data'] ) && $item['data'] instanceof \WC_Product ) {
				$item['data']->set_price( wc_format_decimal( $item['mrnpe_snapshot']['price'] ) );
			}
		}
	}

	/**
	 * Persist an auditable rate snapshot on order items.
	 *
	 * @param \WC_Order_Item_Product $item Order item.
	 * @param string                 $cart_item_key Cart key.
	 * @param array<string, mixed>   $values Cart values.
	 * @param \WC_Order              $order Order.
	 * @return void
	 */
	public function order_snapshot( \WC_Order_Item_Product $item, string $cart_item_key, array $values, \WC_Order $order ): void {
		if ( empty( $values['mrnpe_snapshot'] ) ) {
			return;
		}

		$snapshot = $values['mrnpe_snapshot'];
		$item->add_meta_data( '_mrnpe_rate_snapshot', wp_json_encode( $snapshot, JSON_UNESCAPED_UNICODE ), true );
		$item->add_meta_data(
			__( 'مبنای قیمت', 'mrn-gold-currency-pricing' ),
			sprintf(
				'%1$s — %2$s %3$s → %4$s × %5$s',
				$snapshot['asset_name'],
				wc_format_localized_decimal( $snapshot['source_rate'] ),
				$snapshot['source_currency'],
				wp_strip_all_tags( wc_price( $snapshot['rate'] ) ),
				$snapshot['quantity']
			),
			true
		);
	}

	/**
	 * Show a compact, theme-neutral formula summary on product pages.
	 *
	 * @return void
	 */
	public function product_breakdown(): void {
		if ( 'yes' !== Settings::get( 'show_product_breakdown', 'yes' ) ) {
			return;
		}

		global $product;
		if ( ! $product instanceof \WC_Product || $product->is_type( 'variable' ) ) {
			return;
		}

		$result = $this->pricing->calculate( $product->get_id() );
		if ( is_wp_error( $result ) ) {
			return;
		}

		wp_enqueue_style( 'mrnpe-frontend', MRNPE_URL . 'assets/css/frontend.css', array(), MRNPE_VERSION );
		?>
		<div class="mrnpe-product-breakdown">
			<span class="mrnpe-product-breakdown__mark" aria-hidden="true"></span>
			<div>
				<strong><?php echo esc_html( $result['asset']->name ); ?></strong>
				<small>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: 1: quantity, 2: unit, 3: last update. */
							__( '%1$s %2$s بر پایه آخرین نرخ محلی • به‌روزرسانی %3$s', 'mrn-gold-currency-pricing' ),
							wc_format_localized_decimal( $result['quantity'] ),
							esc_html( $result['asset']->unit ),
							esc_html( human_time_diff( strtotime( $result['asset']->updated_at . ' UTC' ), time() ) . ' پیش' )
						)
					);
					?>
				</small>
				<?php if ( 'gold' === ( $result['config']['kind'] ?? '' ) ) : ?><small><?php echo wp_kses_post( 'ارزش طلا: ' . wc_price( $result['material'] ) . ' · اجرت: ' . wc_price( $result['wage'] ) . ' · سود: ' . wc_price( $result['profit'] ) ); ?></small><?php endif; ?>
			</div>
		</div>
		<?php
	}
}
