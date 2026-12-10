<?php
/** Catalog pricing workspace and protected actions. @package MRN_Price_Engine */
namespace MRNPE\Price_Engine;

final class Price_Tools {
	private const PAGE = 'mrnpe-pricing-catalog';
	private Price_Jobs $jobs;
	public function __construct( private Pricing_Engine $pricing, private Asset_Repository $assets ) { $this->jobs = new Price_Jobs( $pricing, $assets ); }

	public function register(): void {
		if ( ! class_exists( 'WooCommerce' ) ) { return; }
		add_action( 'admin_menu', array( $this, 'menu' ), 30 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'wp_ajax_mrnpe_price_tools', array( $this, 'ajax' ) );
		add_action( 'admin_post_mrnpe_price_download', array( $this, 'download' ) );
		add_action( 'mrnpe_price_job', array( $this, 'work' ) );
	}
	public function menu(): void {
		add_submenu_page( 'mrnpe-pricing', 'مدیریت قیمت محصولات', 'قیمت محصولات', 'manage_woocommerce', self::PAGE, array( $this, 'render' ) );
	}
	public function assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || ( ! str_contains( $screen->id, self::PAGE ) && ! in_array( $screen->id, array( 'product', 'edit-product' ), true ) ) ) { return; }
		wp_enqueue_style( 'mrnpe-price-tools', MRNPE_URL . 'assets/css/price-tools.css', array(), MRNPE_VERSION );
		wp_enqueue_script( 'mrnpe-pricing-math', MRNPE_URL . 'assets/js/pricing.js', array(), MRNPE_VERSION, true );
		wp_enqueue_script( 'mrnpe-price-tools', MRNPE_URL . 'assets/js/price-tools.js', array( 'mrnpe-pricing-math', 'mrnpe-admin' ), MRNPE_VERSION, true );
		wp_localize_script( 'mrnpe-price-tools', 'mrnpe_tools', array( 'url' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'mrnpe_price_tools' ), 'profiles' => Pricing_Profiles::all(), 'currency' => get_woocommerce_currency(), 'decimals' => wc_get_price_decimals(), 'timezone' => wp_timezone_string(), 'download' => wp_nonce_url( admin_url( 'admin-post.php?action=mrnpe_price_download' ), 'mrnpe_price_download' ) ) );
	}
	private function authorize(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! function_exists( 'wc_get_product' ) ) { throw new \RuntimeException( 'برای مدیریت قیمت‌ها به دسترسی مدیریت ووکامرس نیاز دارید.' ); }
	}
	public function ajax(): void {
		try {
			$this->authorize();
			check_ajax_referer( 'mrnpe_price_tools', 'nonce' );
			$raw = wp_unslash( $_POST );
			$command = sanitize_key( $raw['command'] ?? '' );
			if ( 'profile' === $command || 'delete_profile' === $command ) {
				$profiles = Pricing_Profiles::all();
				$id = sanitize_key( $raw['profile_id'] ?? '' );
				if ( 'delete_profile' === $command ) {
					global $wpdb;
					if ( ! $id || (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE meta_key = '_mrnpe_profile_id' AND meta_value = %s", $wpdb->postmeta, $id ) ) ) { throw new \RuntimeException( 'این الگو به محصول متصل است؛ ابتدا الگوی محصولات را تغییر دهید.' ); }
					unset( $profiles[ $id ] );
				} else {
					$id = $id ?: wp_generate_uuid4();
					if ( count( $profiles ) >= 100 && ! isset( $profiles[ $id ] ) ) { throw new \RuntimeException( 'حداکثر صد الگو مجاز است.' ); }
					$profile = Pricing_Profiles::sanitize( (array) ( $raw['profile'] ?? array() ) );
					$asset = $this->assets->find( $profile['asset_id'] );
					if ( ! $asset ) { throw new \RuntimeException( 'نرخ مبنا پیدا نشد.' ); }
					if ( 'tiered' === $profile['kind'] && ! preg_match( '/^(USD|USD[_\/-])/i', $asset->symbol ) ) { throw new \RuntimeException( 'برای الگوی دلاری، نرخ یک دلار (USD) را انتخاب کنید.' ); }
					$profiles[ $id ] = $profile;
				}
				update_option( 'mrnpe_price_profiles', $profiles, false );
				do_action( 'mrnpe_rates_updated', array() );
				wp_send_json_success( array( 'profile_id' => $id ) );
			}
			if ( in_array( $command, array( 'bulk', 'export', 'import' ), true ) ) {
				if ( 'import' === $command ) {
					$file = $_FILES['workbook'] ?? array();
					if ( UPLOAD_ERR_OK !== ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( $file['tmp_name'] ?? '' ) || strtolower( pathinfo( $file['name'] ?? '', PATHINFO_EXTENSION ) ) !== 'xlsx' ) { throw new \RuntimeException( 'فایل XLSX خروجی افزونه را انتخاب کنید.' ); }
					$id = $this->jobs->create( get_current_user_id(), 'import', array() );
					$this->jobs->stage_import( $id, $file['tmp_name'] );
				} else {
					$config = array( 'filters' => Price_Jobs::filters( (array) ( $raw['filters'] ?? array() ) ) );
					if ( 'bulk' === $command ) { $config['operation'] = Price_Jobs::operation( (array) ( $raw['operation'] ?? array() ) ); }
					$id = $this->jobs->create( get_current_user_id(), $command, $config );
				}
				$this->work( $id );
				wp_send_json_success( $this->jobs->report( $id ) );
			}
			$id = absint( $raw['job'] ?? 0 );
			$job = $this->jobs->get( $id );
			if ( ! $job || (int) $job->user_id !== get_current_user_id() ) { throw new \RuntimeException( 'عملیات متعلق به شما نیست یا پیدا نشد.' ); }
			if ( ! in_array( $command, array( 'apply', 'cancel', 'status' ), true ) ) { throw new \RuntimeException( 'درخواست معتبر نیست.' ); }
			$this->jobs->command( $id, $command );
			$this->work( $id );
			wp_send_json_success( $this->jobs->report( $id, absint( $raw['page'] ?? 1 ) ) );
		} catch ( \Throwable $error ) { wp_send_json_error( array( 'message' => $error->getMessage() ), 400 ); }
	}
	public function work( int $id ): void {
		try { $this->jobs->step( $id ); }
		catch ( \Throwable $error ) {
			global $wpdb;
			$wpdb->update( ( new Database() )->table( 'price_jobs' ), array( 'status' => 'failed' ), array( 'id' => $id ) );
			( new Database() )->log( 'error', 'catalog', 'خطا در پردازش قیمت محصولات: ' . $error->getMessage(), array( 'job' => $id ) );
		}
		$job = $this->jobs->get( $id );
		if ( $job && in_array( $job->status, array( 'building', 'applying' ), true ) && ! wp_next_scheduled( 'mrnpe_price_job', array( $id ) ) ) { wp_schedule_single_event( time() + 10, 'mrnpe_price_job', array( $id ) ); }
	}
	public function download(): void {
		$path = '';
		try {
			$this->authorize();
			check_admin_referer( 'mrnpe_price_download' );
			$id = absint( $_GET['job'] ?? 0 );
			$job = $this->jobs->get( $id );
			if ( ! $job || (int) $job->user_id !== get_current_user_id() || 'export' !== $job->kind || 'ready' !== $job->status ) { throw new \RuntimeException( 'خروجی هنوز آماده نیست یا دسترسی ندارید.' ); }
			$path = tempnam( sys_get_temp_dir(), 'mrnpe-prices-' );
			Price_Workbook::write( $path, $this->jobs->export_rows( $id ) );
			nocache_headers();
			header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
			header( 'Content-Disposition: attachment; filename="mrn-prices-' . $id . '.xlsx"' );
			header( 'Content-Length: ' . filesize( $path ) );
			readfile( $path );
		} catch ( \Throwable $error ) { wp_die( esc_html( $error->getMessage() ) ); }
		finally { if ( $path && is_file( $path ) ) { unlink( $path ); } }
		exit;
	}

	public function render(): void {
		try { $this->authorize(); } catch ( \Throwable $error ) { wp_die( esc_html( $error->getMessage() ) ); }
		$profiles = Pricing_Profiles::all();
		$selected = sanitize_key( wp_unslash( $_GET['profile'] ?? '' ) );
		$profile = $profiles[ $selected ] ?? array();
		$tab = isset( $_GET['profile'] ) ? 'profiles' : 'bulk';
		?>
		<div class="wrap mrnpe-catalog" dir="rtl" data-price-workspace data-initial-tab="<?php echo esc_attr( $tab ); ?>">
			<header class="mrnpe-catalog-hero"><div><span class="mrnpe-eyebrow">MRN / مدیریت قیمت</span><h1>قیمت‌ها، تحت کنترل شما</h1><p>انتخاب محصولات، بررسی نتیجه و اعمال تغییر؛ از یک فضای واحد.</p></div><a class="mrnpe-back" href="<?php echo esc_url( admin_url( 'admin.php?page=mrnpe-pricing' ) ); ?>">داشبورد نرخ‌ها ←</a></header>
			<?php if ( isset( $_GET['mrnpe_product'] ) ) : ?><p class="mrnpe-catalog-hint">بازسازی محدود به محصول #<?php echo esc_html( absint( $_GET['mrnpe_product'] ) ); ?> و تنوع‌های پویای آن است. نرخ و فرمول فعلی در پیش‌نمایش بررسی می‌شوند؛ قیمتی تا تأیید شما تغییر نمی‌کند.</p><?php endif; ?>
			<nav class="mrnpe-catalog-tabs" aria-label="ابزارهای قیمت"><button type="button" data-catalog-tab="bulk">تغییر گروهی و تخفیف</button><button type="button" data-catalog-tab="excel">لیست قیمت اکسل</button><button type="button" data-catalog-tab="profiles">الگوهای قیمت‌گذاری</button></nav>
			<div class="mrnpe-catalog-notice" role="status" data-tools-notice hidden></div>
			<section data-catalog-pane="bulk"><form data-tools-form="bulk" class="mrnpe-catalog-card">
				<div class="mrnpe-section-title"><span>۰۱</span><div><h2>کدام محصولات؟</h2><p>پیش‌فرض، محصولات با قیمت عادی است؛ محصولات پویا فقط با انتخاب شما وارد عملیات می‌شوند.</p></div></div>
				<?php $this->filter_fields(); ?>
				<div class="mrnpe-section-title"><span>۰۲</span><div><h2>چه تغییری؟</h2><p>تغییر درصدی یا مبلغی، گرد کردن و تخفیف با زمان شروع و پایان.</p></div></div>
				<div class="mrnpe-catalog-grid">
					<?php self::select_field( 'operation[operation]', 'نوع تغییر', array( 'recalculate' => 'بازسازی با آخرین نرخ (محصول پویا)', 'percent' => 'افزایش / کاهش درصدی', 'fixed' => 'افزایش / کاهش مبلغ ثابت', 'round' => 'فقط گرد کردن', 'discount_percent' => 'تخفیف درصدی زمان‌دار', 'discount_fixed' => 'تخفیف مبلغی زمان‌دار', 'clear_discount' => 'حذف تخفیف' ), isset( $_GET['mrnpe_product'] ) ? 'recalculate' : 'percent', 'data-operation-kind' ); ?>
					<label data-operation-value>مقدار تغییر<input name="operation[value]" type="text" inputmode="decimal" value="10"><small>برای کاهش، عدد منفی وارد کنید.</small></label>
					<?php self::select_field( 'operation[scope]', 'اعمال روی', array( 'both' => 'هر دو قیمت عادی و ویژه', 'regular' => 'فقط قیمت عادی', 'sale' => 'فقط قیمت ویژه' ), 'both', 'data-operation-scope' ); ?>
				</div>
				<div class="mrnpe-catalog-grid" data-discount-dates hidden><label>شروع تخفیف<input type="datetime-local" name="operation[start]"><small>خالی یعنی شروع فوری؛ منطقهٔ زمانی: <?php echo esc_html( wp_timezone_string() ); ?></small></label><label>پایان تخفیف<input type="datetime-local" name="operation[end]"><small>تخفیف جدید جایگزین تخفیف قبلی می‌شود.</small></label></div>
				<details class="mrnpe-catalog-details" data-operation-rounding><summary>گرد کردن قیمت و پایان دلخواه</summary><label class="mrnpe-inline-check"><input type="checkbox" name="operation[use_rounding]" value="1"> گرد کردن بعد از محاسبه</label><p class="mrnpe-catalog-hint">در عملیات تخفیف، قیمت عادی حفظ می‌شود و فقط قیمت ویژه گرد می‌شود.</p><?php self::rounding_fields( 'operation', array(), true ); ?></details>
				<footer class="mrnpe-catalog-actions"><button class="mrnpe-catalog-primary" type="submit">بررسی و پیش‌نمایش تغییرات ←</button><span>در این مرحله قیمتی تغییر نمی‌کند.</span></footer>
			</form></section>
			<section data-catalog-pane="excel" hidden><div class="mrnpe-catalog-columns">
				<form data-tools-form="export" class="mrnpe-catalog-card"><span class="mrnpe-eyebrow">خروجی XLSX</span><h2>لیست قیمت فروشگاه</h2><p>محصولات را انتخاب کنید و فایل قابل ویرایش در اکسل بگیرید.</p><?php $this->filter_fields(); ?><button type="submit" class="mrnpe-catalog-primary">آماده‌سازی فایل اکسل</button></form>
				<form data-tools-form="import" class="mrnpe-catalog-card"><span class="mrnpe-eyebrow">ورود XLSX</span><h2>قیمت‌های جدید، از اکسل</h2><p>در فایل خروجی، ستون‌های سبز «قیمت عادی جدید» و «قیمت ویژه جدید» را پر کنید. برای محصولات پویا فقط «مقدار پایه جدید» را تغییر دهید.</p><ul class="mrnpe-catalog-help"><li>سلول خالی: بدون تغییر؛ عدد صفر: قیمت صفر.</li><li>علامت - در قیمت ویژه جدید: حذف تخفیف.</li><li>شناسه، واحد پول و نسخهٔ ردیف را تغییر ندهید.</li><li>فرمول اکسل را به مقدار تبدیل کنید. XLSX تا ۲۰ مگابایت و ۵۰ هزار محصول پشتیبانی می‌شود.</li></ul><label class="mrnpe-upload">انتخاب فایل قیمت‌ها<input name="workbook" type="file" accept=".xlsx" required></label><button type="submit" class="mrnpe-catalog-primary">بررسی فایل و پیش‌نمایش</button></form>
			</div><?php if ( ! Price_Workbook::available() ) : ?><p class="notice notice-warning">برای استفاده از اکسل، افزونه‌های ZIP و XML در PHP سرور را فعال کنید.</p><?php endif; ?></section>
			<section data-catalog-pane="profiles" hidden><div class="mrnpe-catalog-columns mrnpe-catalog-columns--profiles">
				<aside class="mrnpe-catalog-card"><span class="mrnpe-eyebrow">یک بار تنظیم، چند محصول</span><h2>الگوهای شما</h2><a class="mrnpe-profile-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&profile=' ) ); ?>">＋ الگوی جدید</a><?php foreach ( $profiles as $id => $item ) : ?><a class="mrnpe-profile-link <?php echo $selected === $id ? 'is-selected' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&profile=' . $id ) ); ?>"><?php echo esc_html( $item['name'] ); ?><small><?php echo 'gold' === $item['kind'] ? 'طلا با اجرت و سود' : 'دلاری با ضریب بازه‌ای'; ?></small></a><?php endforeach; ?><p>در تب قیمت‌گذاری پویا در ویرایش محصول، الگو را انتخاب کنید و وزن یا قیمت دلاری را وارد کنید.</p></aside>
				<form data-tools-form="profile" class="mrnpe-catalog-card"><input type="hidden" name="profile_id" value="<?php echo esc_attr( $selected ); ?>"><h2><?php echo $profile ? 'ویرایش الگو' : 'ساخت الگوی قیمت'; ?></h2><p>تغییر الگو روی همهٔ محصولات متصل اعمال می‌شود.</p><div class="mrnpe-catalog-grid"><label>نام الگو<input name="profile[name]" value="<?php echo esc_attr( $profile['name'] ?? '' ); ?>" required maxlength="100" placeholder="مثلاً طلای ساخته‌شده"></label><?php self::select_field( 'profile[kind]', 'روش محاسبه', array( 'gold' => 'طلا با اجرت و سود', 'tiered' => 'دلاری با ضریب بازه‌ای' ), $profile['kind'] ?? 'gold', 'data-profile-kind' ); ?><?php $options = array( '' => 'انتخاب نرخ…' ); foreach ( $this->assets->all() as $asset ) { $options[ $asset->id ] = $asset->name . ' — ' . $asset->symbol; } self::select_field( 'profile[asset_id]', 'نرخ مبنا', $options, $profile['asset_id'] ?? '' ); ?></div>
				<div data-profile-gold class="mrnpe-catalog-grid"><?php self::gold_fields( 'profile', $profile ); ?></div>
				<div data-profile-tiered hidden><p>بازه بر اساس قیمت دلاری یک واحد محصول پیش از تبدیل و تخفیف است. سقف هر بازه شامل خود آن عدد است؛ سقف آخر را خالی بگذارید.</p><?php self::bands_fields( 'profile[tiers]', $profile['tiers'] ?? array( array( 'upper' => 2, 'multiplier' => 1.1 ), array( 'upper' => 10, 'multiplier' => 1.05 ), array( 'upper' => null, 'multiplier' => 1.01 ) ), false ); ?></div>
				<details class="mrnpe-catalog-details"><summary>گرد کردن و پایان قیمت</summary><?php self::rounding_fields( 'profile', $profile, true ); ?></details>
				<div class="mrnpe-catalog-actions"><button type="submit" class="mrnpe-catalog-primary">ذخیره الگو</button><?php if ( $profile ) : ?><button type="button" class="mrnpe-catalog-danger" data-delete-profile="<?php echo esc_attr( $selected ); ?>">حذف الگو</button><?php endif; ?></div></form>
			</div></section>
			<section class="mrnpe-catalog-card mrnpe-job" data-job-panel hidden aria-live="polite"><div class="mrnpe-section-title"><span>۰۳</span><div><h2 data-job-title>پیش‌نمایش و نتیجه</h2><p data-job-status></p></div></div><div class="mrnpe-job-counts" data-job-counts></div><div class="mrnpe-job-progress"><i data-job-progress></i></div><div class="mrnpe-catalog-table-scroll"><table class="mrnpe-catalog-table"><thead><tr><th>محصول</th><th>قیمت عادی قبلی ← جدید</th><th>قیمت ویژه قبلی ← جدید</th><th>وضعیت</th></tr></thead><tbody data-job-rows></tbody></table></div><div class="mrnpe-catalog-actions"><button class="mrnpe-catalog-primary" type="button" data-job-apply hidden>تأیید و اعمال ردیف‌های معتبر</button><a class="mrnpe-catalog-primary" data-job-download hidden>دریافت اکسل</a><button type="button" data-job-cancel>توقف عملیات</button><button type="button" data-job-prev>صفحه قبل</button><span data-job-page></span><button type="button" data-job-next>صفحه بعد</button></div><p>ردیف‌های خطادار تغییر نمی‌کنند. توقف عملیات، تغییرات انجام‌شده را برنمی‌گرداند. قیمت سبدهای قفل‌شده طبق تنظیمات قبلی حفظ می‌شود.</p></section>
			<section class="mrnpe-catalog-card"><h2>عملیات اخیر شما</h2><div class="mrnpe-job-history"><?php foreach ( $this->jobs->recent( get_current_user_id() ) as $job ) : ?><button type="button" data-open-job="<?php echo esc_attr( $job->id ); ?>">#<?php echo esc_html( $job->id ); ?> · <?php echo esc_html( array( 'bulk' => 'تغییر گروهی', 'import' => 'ورود اکسل', 'export' => 'خروجی اکسل' )[ $job->kind ] ?? '' ); ?><small><?php echo esc_html( wp_date( 'Y/m/d H:i', strtotime( $job->created_at . ' UTC' ) ) ); ?></small></button><?php endforeach; ?></div></section>
		</div>
		<?php
	}

	private function filter_fields(): void {
		$categories = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		?>
		<div class="mrnpe-catalog-grid"><?php self::select_field( 'filters[pricing]', 'روش قیمت‌گذاری محصولات', array( 'static' => 'فقط قیمت عادی (بدون محصولات پویا)', 'all' => 'تمام روش‌های قیمت‌گذاری', 'dynamic' => 'فقط محصولات پویا', 'gold' => 'فقط محصولات پویای طلا / سکه', 'currency' => 'فقط محصولات پویای ارزی' ), isset( $_GET['mrnpe_product'] ) ? 'dynamic' : 'static' ); ?><label>دسته‌بندی‌ها<select name="filters[categories][]" multiple size="4"><?php if ( ! is_wp_error( $categories ) ) { foreach ( $categories as $term ) { echo '<option value="' . esc_attr( $term->term_id ) . '">' . esc_html( $term->name ) . '</option>'; } } ?></select><small>خالی یعنی همه؛ زیردسته‌ها هم انتخاب می‌شوند.</small></label><label>حداقل قیمت فعلی<input type="text" inputmode="decimal" name="filters[min]" placeholder="بدون محدودیت"></label><label>حداکثر قیمت فعلی<input type="text" inputmode="decimal" name="filters[max]" placeholder="بدون محدودیت"><small>بر اساس قیمت فعال یک واحد، در واحد پول فروشگاه: <?php echo esc_html( get_woocommerce_currency() ); ?></small></label></div>
		<details class="mrnpe-catalog-details"><summary>انتخاب دقیق‌تر محصولات</summary><div class="mrnpe-catalog-grid"><?php self::select_field( 'filters[product_type]', 'نوع محصول', array( '' => 'همهٔ انواع پشتیبانی‌شده', 'simple' => 'ساده', 'variation' => 'تنوع‌های محصول', 'external' => 'خارجی / وابسته' ), '' ); $options = array( '' => 'همهٔ الگوها' ); foreach ( Pricing_Profiles::all() as $id => $profile ) { $options[ $id ] = $profile['name']; } self::select_field( 'filters[profile]', 'الگوی مشخص', $options, '' ); ?><label>فقط شناسه‌های محصول<input name="filters[include]" value="<?php echo esc_attr( isset( $_GET['mrnpe_product'] ) ? (string) absint( $_GET['mrnpe_product'] ) : '' ); ?>" placeholder="120, 121, 122"><small>شناسهٔ محصول متغیر، تمام تنوع‌های آن را شامل می‌شود.</small></label><label>به‌جز شناسه‌های محصول<input name="filters[exclude]" placeholder="125, 126"></label><label>مستثنا کردن نرخ‌های پویا<select name="filters[asset_exclude][]" multiple size="4"><?php foreach ( $this->assets->all() as $asset ) { echo '<option value="' . esc_attr( $asset->id ) . '">' . esc_html( $asset->name ) . '</option>'; } ?></select></label></div></details>
		<?php
	}
	public static function select_field( string $name, string $label, array $options, mixed $value, string $attribute = '' ): void {
		echo '<label ' . $attribute . '>' . esc_html( $label ) . '<select name="' . esc_attr( $name ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute is an internal literal.
		foreach ( $options as $key => $text ) { echo '<option value="' . esc_attr( $key ) . '" ' . selected( $value, $key, false ) . '>' . esc_html( $text ) . '</option>'; }
		echo '</select></label>';
	}
	public static function gold_fields( string $prefix, array $values ): void {
		self::select_field( $prefix . '[wage_type]', 'نوع اجرت', array( 'fixed' => 'مبلغ ثابت برای محصول', 'per_unit' => 'مبلغ به‌ازای هر گرم', 'percent' => 'درصد ارزش طلا' ), $values['wage_type'] ?? 'fixed' );
		foreach ( array( 'wage' => 'مقدار اجرت', 'profit' => 'درصد سود' ) as $key => $label ) { echo '<label>' . esc_html( $label ) . '<input type="text" inputmode="decimal" name="' . esc_attr( $prefix . '[' . $key . ']' ) . '" value="' . esc_attr( $values[ $key ] ?? 0 ) . '"></label>'; }
		self::select_field( $prefix . '[profit_base]', 'مبنای محاسبه سود', array( 'with_wage' => 'ارزش طلا + اجرت', 'material' => 'فقط ارزش طلا' ), $values['profit_base'] ?? 'with_wage' );
	}
	public static function rounding_fields( string $prefix, array $values, bool $bands = false ): void {
		echo '<div class="mrnpe-catalog-grid">';
		self::select_field( $prefix . '[rounding_mode]', 'روش گرد کردن', array( 'none' => 'بدون گرد کردن', 'nearest' => 'نزدیک‌ترین', 'up' => 'رو به بالا', 'down' => 'رو به پایین' ), $values['rounding_mode'] ?? 'none' );
		foreach ( array( 'rounding_step' => 'گام گرد کردن', 'rounding_offset' => 'پایان قیمت در هر گام' ) as $key => $label ) { echo '<label>' . esc_html( $label ) . '<input type="text" inputmode="decimal" name="' . esc_attr( $prefix . '[' . $key . ']' ) . '" value="' . esc_attr( $values[ $key ] ?? 0 ) . '"></label>'; }
		echo '</div><p class="mrnpe-catalog-hint">مثال: گام ۱۰۰۰ و پایان ۹۰۰ → قیمت‌های ۱۹۰۰، ۲۹۰۰، ۳۹۰۰ و … . گام صفر یعنی بدون گرد کردن.</p>';
		if ( $bands ) {
			echo '<details class="mrnpe-catalog-details"><summary>قواعد گرد کردن برای بازه‌های قیمت</summary><label class="mrnpe-inline-check"><input type="checkbox" name="' . esc_attr( $prefix . '[use_rounding_rules]' ) . '" value="1" ' . checked( ! empty( $values['rounding_rules'] ), true, false ) . '> استفاده از بازه‌ها به‌جای قاعدهٔ ثابت</label><p>بازه بر اساس قیمت محاسبه‌شده پیش از گرد کردن است. سقف آخر را خالی بگذارید.</p>';
			self::bands_fields( $prefix . '[rounding_rules]', $values['rounding_rules'] ?? array(), true );
			echo '</details>';
		}
	}
	private static function bands_fields( string $prefix, array $rows, bool $rounding ): void {
		if ( ! $rows ) { $rows = array( array( 'upper' => null, 'multiplier' => 1, 'rounding_mode' => 'nearest', 'rounding_step' => 1000, 'rounding_offset' => 0 ) ); }
		echo '<div data-bands data-prefix="' . esc_attr( $prefix ) . '"><div data-band-rows>';
		foreach ( $rows as $index => $row ) {
			echo '<div class="mrnpe-band-row" data-band-row><label>تا مبلغ (شامل)<input name="' . esc_attr( $prefix . '[' . $index . '][upper]' ) . '" value="' . esc_attr( $row['upper'] ?? '' ) . '" placeholder="خالی: بدون سقف" inputmode="decimal"></label>';
			if ( $rounding ) { self::rounding_fields( $prefix . '[' . $index . ']', $row ); }
			else { echo '<label>ضریب<input name="' . esc_attr( $prefix . '[' . $index . '][multiplier]' ) . '" value="' . esc_attr( $row['multiplier'] ) . '" inputmode="decimal"></label>'; }
			echo '<button type="button" data-remove-band aria-label="حذف بازه">×</button></div>';
		}
		echo '</div><button type="button" class="mrnpe-catalog-secondary" data-add-band>＋ افزودن بازه</button></div>';
	}
}
