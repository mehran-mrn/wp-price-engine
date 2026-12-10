<?php
/** Previewed, resumable catalog operations. @package MRN_Price_Engine */
namespace MRNPE\Price_Engine;

final class Price_Jobs {
	public const META = array( 'enabled', 'asset_id', 'quantity', 'multiplier', 'percentage', 'fixed', 'profile_id', 'profile_override', 'wage_type', 'wage', 'profit', 'profit_base', 'rounding_override', 'rounding_step', 'rounding_mode', 'rounding_offset', 'rounding_rules', 'sale_enabled', 'sale_percentage', 'sale_fixed', 'sale_start', 'sale_end', 'sale_rounding', 'adjustment_factor', 'adjustment_fixed' );
	private string $jobs;
	private string $items;

	public function __construct( private Pricing_Engine $pricing, private Asset_Repository $assets ) {
		$db = new Database();
		$this->jobs = $db->table( 'price_jobs' );
		$this->items = $db->table( 'price_items' );
	}

	public static function ids( mixed $input ): array {
		$parts = is_array( $input ) ? $input : preg_split( '/[\s,،]+/u', trim( (string) $input ), -1, PREG_SPLIT_NO_EMPTY );
		if ( count( $parts ) > 1000 ) { throw new \InvalidArgumentException( 'حداکثر هزار شناسه در فیلتر وارد کنید.' ); }
		return array_values( array_unique( array_map( static function ( $id ) {
			$number = Price_Number::parse( $id, 1, 2147483647 );
			if ( floor( $number ) !== $number ) { throw new \InvalidArgumentException( 'شناسه باید عدد صحیح باشد.' ); }
			return (int) $number;
		}, $parts ) ) );
	}

	public static function filters( array $raw ): array {
		$pricing = (string) ( $raw['pricing'] ?? 'static' );
		if ( ! in_array( $pricing, array( 'all', 'static', 'dynamic', 'gold', 'currency' ), true ) ) { throw new \InvalidArgumentException( 'فیلتر قیمت‌گذاری معتبر نیست.' ); }
		$categories = self::ids( $raw['categories'] ?? array() );
		foreach ( $categories as $term ) {
			$children = get_term_children( $term, 'product_cat' );
			if ( ! is_wp_error( $children ) ) { $categories = array_merge( $categories, array_map( 'intval', $children ) ); }
		}
		$filters = array(
			'pricing' => $pricing,
			'categories' => array_values( array_unique( $categories ) ),
			'include' => self::ids( $raw['include'] ?? '' ), 'exclude' => self::ids( $raw['exclude'] ?? '' ),
			'asset_exclude' => self::ids( $raw['asset_exclude'] ?? array() ),
			'product_type' => in_array( $raw['product_type'] ?? '', array( 'simple', 'variation', 'external' ), true ) ? $raw['product_type'] : '',
			'profile' => sanitize_key( $raw['profile'] ?? '' ),
			'min' => '' === ( $raw['min'] ?? '' ) ? null : Price_Number::parse( $raw['min'] ),
			'max' => '' === ( $raw['max'] ?? '' ) ? null : Price_Number::parse( $raw['max'] ),
		);
		if ( null !== $filters['min'] && null !== $filters['max'] && $filters['min'] > $filters['max'] ) { throw new \InvalidArgumentException( 'حداقل قیمت از حداکثر بیشتر است.' ); }
		return $filters;
	}

	public static function operation( array $raw ): array {
		$kind = $raw['operation'] ?? 'percent';
		if ( ! in_array( $kind, array( 'recalculate', 'percent', 'fixed', 'round', 'discount_percent', 'discount_fixed', 'clear_discount' ), true ) ) { throw new \InvalidArgumentException( 'عملیات معتبر نیست.' ); }
		$value = in_array( $kind, array( 'recalculate', 'round', 'clear_discount' ), true ) ? 0 : Price_Number::parse( $raw['value'] ?? '', str_starts_with( $kind, 'discount' ) ? 0 : ( 'percent' === $kind ? -100 : -1000000000000 ), str_contains( $kind, 'percent' ) ? ( 'discount_percent' === $kind ? 100 : 1000 ) : 1000000000000 );
		$operation = array( 'operation' => $kind, 'value' => $value, 'scope' => in_array( $raw['scope'] ?? '', array( 'regular', 'sale', 'both' ), true ) ? $raw['scope'] : 'both', 'use_rounding' => ! empty( $raw['use_rounding'] ) || ! empty( $raw['use_rounding_rules'] ) || 'round' === $kind );
		$operation += Pricing_Profiles::rounding( $raw );
		$operation['rounding_rules'] = empty( $raw['use_rounding_rules'] ) ? array() : Pricing_Profiles::bands( (array) ( $raw['rounding_rules'] ?? array() ), 'rounding' );
		foreach ( array( 'start', 'end' ) as $key ) {
			$input = trim( (string) ( $raw[ $key ] ?? '' ) );
			$date = '' === $input ? null : \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $input, wp_timezone() );
			if ( false === $date || ( $date && $date->format( 'Y-m-d\TH:i' ) !== $input ) ) { throw new \InvalidArgumentException( 'زمان شروع یا پایان معتبر نیست.' ); }
			$operation[ $key ] = $date ? $date->getTimestamp() : 0;
		}
		if ( str_starts_with( $kind, 'discount' ) && ( ! $operation['end'] || $operation['end'] <= max( time(), $operation['start'] ) ) ) { throw new \InvalidArgumentException( 'پایان تخفیف باید بعد از شروع و در آینده باشد.' ); }
		return $operation;
	}

	public function snapshot( \WC_Product $product ): array {
		$id = $product->get_id();
		$meta = array();
		foreach ( self::META as $key ) { $meta[ $key ] = get_post_meta( $id, '_mrnpe_' . $key, true ); }
		$dynamic = 'yes' === $meta['enabled'];
		$data = array(
			'id' => $id, 'name' => $product->get_name(), 'sku' => $product->get_sku(), 'type' => $product->get_type(),
			'currency' => get_woocommerce_currency(), 'dynamic' => $dynamic, 'meta' => $meta,
			'regular' => $product->get_regular_price( 'edit' ), 'sale' => $product->get_sale_price( 'edit' ),
			'start' => $product->get_date_on_sale_from( 'edit' )?->getTimestamp() ?? 0,
			'end' => $product->get_date_on_sale_to( 'edit' )?->getTimestamp() ?? 0,
		);
		$fingerprint = array( $id, $data['type'], $data['currency'], $meta );
		if ( $dynamic ) {
			$result = $this->pricing->calculate( $id );
			if ( is_wp_error( $result ) ) { throw new \RuntimeException( $result->get_error_message() ); }
			$data['regular'] = wc_format_decimal( $result['regular'] );
			$data['sale'] = null === $result['sale'] ? '' : wc_format_decimal( $result['sale'] );
			$data['current'] = $result['current'];
			$data['rate'] = $result['rate'];
			$data['config'] = $result['config'];
			$data['start'] = $result['config']['sale_start'];
			$data['end'] = $result['config']['sale_end'];
			$fingerprint[] = $result['config'];
		} else {
			$data['current'] = '' !== $data['sale'] && ( ! $data['start'] || $data['start'] <= time() ) && ( ! $data['end'] || $data['end'] > time() ) ? (float) $data['sale'] : (float) $data['regular'];
			$fingerprint[] = array( $data['regular'], $data['sale'], $data['start'], $data['end'] );
		}
		$data['version'] = hash_hmac( 'sha256', wp_json_encode( $fingerprint ), wp_salt( 'auth' ) );
		return $data;
	}

	private function matches( \WC_Product $product, array $filters ): bool {
		$id = $product->get_id();
		$parent = $product->get_parent_id();
		if ( ! in_array( $product->get_type(), array( 'simple', 'variation', 'external' ), true ) || ( $filters['product_type'] && $filters['product_type'] !== $product->get_type() ) ) { return false; }
		if ( $filters['include'] && ! array_intersect( array( $id, $parent ), $filters['include'] ) ) { return false; }
		if ( array_intersect( array( $id, $parent ), $filters['exclude'] ) ) { return false; }
		if ( $filters['categories'] && ! has_term( $filters['categories'], 'product_cat', $parent ?: $id ) ) { return false; }
		$config = $this->pricing->config( $id );
		if ( $filters['profile'] && $filters['profile'] !== $config['profile_id'] ) { return false; }
		if ( $config['enabled'] && in_array( (int) $config['asset_id'], $filters['asset_exclude'], true ) ) { return false; }
		if ( 'all' === $filters['pricing'] ) { return true; }
		if ( 'static' === $filters['pricing'] ) { return ! $config['enabled']; }
		if ( ! $config['enabled'] ) { return false; }
		if ( 'dynamic' === $filters['pricing'] ) { return true; }
		$asset = $this->assets->find( (int) $config['asset_id'] );
		$gold = 'gold' === ( $config['kind'] ?? '' ) || ( $asset && ( in_array( $asset->category, array( 'gold', 'metal', 'coin' ), true ) || preg_match( '/GOLD|XAU/i', $asset->symbol ) ) );
		return 'gold' === $filters['pricing'] ? (bool) $gold : ( ! $gold && $asset && 'currency' === $asset->category );
	}

	public function plan( array $before, array $operation ): array {
		$kind = $operation['operation'];
		if ( 'recalculate' === $kind ) {
			if ( ! $before['dynamic'] ) { throw new \RuntimeException( 'بازسازی نرخ فقط برای محصول پویا است.' ); }
			return array( 'regular' => $before['regular'], 'sale' => $before['sale'], 'start' => $before['start'], 'end' => $before['end'], 'current' => $before['current'], 'meta' => array() );
		}
		$meta = array();
		$after = array( 'regular' => $before['regular'], 'sale' => $before['sale'], 'start' => $before['start'], 'end' => $before['end'] );
		if ( '' === $before['regular'] ) { throw new \RuntimeException( 'محصول قیمت عادی ندارد.' ); }
		if ( $before['dynamic'] ) {
			if ( in_array( $kind, array( 'percent', 'fixed' ), true ) && 'both' !== $operation['scope'] ) { throw new \RuntimeException( 'در محصول پویا تغییر قیمت بر کل فرمول اعمال می‌شود؛ دامنه را «هر دو قیمت» انتخاب کنید.' ); }
			if ( in_array( $kind, array( 'percent', 'fixed' ), true ) ) {
				$factor = 'percent' === $kind ? 1 + $operation['value'] / 100 : 1;
				$meta['adjustment_factor'] = $before['config']['adjustment_factor'] * $factor;
				$meta['adjustment_fixed'] = $before['config']['adjustment_fixed'] * $factor + ( 'fixed' === $kind ? $operation['value'] : 0 );
			}
			if ( str_starts_with( $kind, 'discount' ) || 'clear_discount' === $kind ) {
				$meta += array( 'sale_enabled' => 'clear_discount' === $kind ? 'no' : 'yes', 'sale_percentage' => 'discount_percent' === $kind ? $operation['value'] : 0, 'sale_fixed' => 'discount_fixed' === $kind ? $operation['value'] : 0, 'sale_start' => $operation['start'], 'sale_end' => $operation['end'] );
				$meta['sale_rounding'] = $operation['use_rounding'] ? array_intersect_key( $operation, array_flip( array( 'rounding_step', 'rounding_mode', 'rounding_offset', 'rounding_rules' ) ) ) : array();
			}
			if ( $operation['use_rounding'] && ! str_starts_with( $kind, 'discount' ) && 'clear_discount' !== $kind ) {
				$meta += array_intersect_key( $operation, array_flip( array( 'rounding_step', 'rounding_mode', 'rounding_offset', 'rounding_rules' ) ) );
				$meta['rounding_override'] = 'yes';
				$meta['sale_rounding'] = array();
			}
			$result = $this->pricing->calculate( $before['id'], $meta );
			if ( is_wp_error( $result ) ) { throw new \RuntimeException( $result->get_error_message() ); }
			$after = array( 'regular' => wc_format_decimal( $result['regular'] ), 'sale' => null === $result['sale'] ? '' : wc_format_decimal( $result['sale'] ), 'start' => $result['config']['sale_start'], 'end' => $result['config']['sale_end'], 'current' => $result['current'], 'meta' => $meta );
		} else {
			foreach ( array( 'regular', 'sale' ) as $key ) {
				if ( ! in_array( $kind, array( 'percent', 'fixed', 'round' ), true ) ) { continue; }
				if ( '' === $after[ $key ] || ( 'both' !== $operation['scope'] && $key !== $operation['scope'] ) ) { continue; }
				$value = (float) $after[ $key ];
				$value = match ( $kind ) { 'percent' => $value * ( 1 + $operation['value'] / 100 ), 'fixed' => $value + $operation['value'], default => $value };
				$after[ $key ] = wc_format_decimal( $operation['use_rounding'] ? Pricing_Formula::round_price( max( 0, $value ), $operation ) : max( 0, $value ) );
			}
			if ( str_starts_with( $kind, 'discount' ) ) {
				$value = 'discount_percent' === $kind ? (float) $after['regular'] * ( 1 - $operation['value'] / 100 ) : (float) $after['regular'] - $operation['value'];
				$after['sale'] = wc_format_decimal( $operation['use_rounding'] ? Pricing_Formula::round_price( max( 0, $value ), $operation ) : max( 0, $value ) );
				$after['start'] = $operation['start'];
				$after['end'] = $operation['end'];
			} elseif ( 'clear_discount' === $kind ) { $after['sale'] = ''; $after['start'] = 0; $after['end'] = 0; }
			$after['meta'] = array();
		}
		self::valid_prices( $after );
		return $after;
	}

	private static function valid_prices( array $after ): void {
		Price_Number::parse( $after['regular'] );
		if ( '' !== $after['sale'] && ( Price_Number::parse( $after['sale'] ) >= (float) $after['regular'] ) ) { throw new \RuntimeException( 'قیمت ویژه باید کمتر از قیمت عادی باشد؛ این ردیف اعمال نمی‌شود.' ); }
	}

	private function import_plan( array $before, array $source ): array {
		if ( $source['currency'] !== $before['currency'] || ! hash_equals( $before['version'], $source['revision'] ) ) { throw new \RuntimeException( 'قیمت، تنظیمات یا واحد پول پس از خروجی تغییر کرده؛ خروجی تازه بگیرید.' ); }
		$after = array_intersect_key( $before, array_flip( array( 'regular', 'sale', 'start', 'end' ) ) );
		$after['meta'] = array();
		if ( $before['dynamic'] ) {
			if ( '' !== $source['new_regular_price'] || '' !== $source['new_sale_price'] ) { throw new \RuntimeException( 'برای محصول پویا فقط «مقدار پایه جدید» را ویرایش کنید.' ); }
			$meta = array( 'quantity' => Price_Number::parse( $source['new_base_amount'] ) );
			$result = $this->pricing->calculate( $before['id'], $meta );
			if ( is_wp_error( $result ) ) { throw new \RuntimeException( $result->get_error_message() ); }
			$after['regular'] = wc_format_decimal( $result['regular'] );
			$after['sale'] = null === $result['sale'] ? '' : wc_format_decimal( $result['sale'] );
			$after['meta'] = $meta;
			$after['current'] = $result['current'];
		} else {
			if ( '' !== $source['new_base_amount'] ) { throw new \RuntimeException( 'مقدار پایه فقط برای محصول پویا است.' ); }
			if ( '' !== $source['new_regular_price'] ) { $after['regular'] = wc_format_decimal( Price_Number::parse( $source['new_regular_price'] ) ); }
			if ( '' !== $source['new_sale_price'] ) {
				$after['sale'] = '-' === $source['new_sale_price'] ? '' : wc_format_decimal( Price_Number::parse( $source['new_sale_price'] ) );
				if ( '' === $after['sale'] ) { $after['start'] = 0; $after['end'] = 0; }
			}
		}
		self::valid_prices( $after );
		return $after;
	}

	public function create( int $user, string $kind, array $config ): int {
		global $wpdb;
		$config['currency'] = get_woocommerce_currency();
		if ( false === $wpdb->insert( $this->jobs, array( 'user_id' => $user, 'kind' => $kind, 'config' => wp_json_encode( $config ), 'status' => 'import' === $kind ? 'uploading' : 'building', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) ) ) { throw new \RuntimeException( 'ساخت عملیات ممکن نشد.' ); }
		return (int) $wpdb->insert_id;
	}

	public function stage_import( int $job, string $path ): void {
		global $wpdb;
		$seen = array();
		try {
			foreach ( Price_Workbook::read( $path ) as $source ) {
				$id = self::ids( array( $source['product_id'] ) )[0];
				if ( isset( $seen[ $id ] ) ) { throw new \RuntimeException( 'شناسهٔ تکراری در فایل؛ هیچ قیمتی تغییر نکرد.' ); }
				$seen[ $id ] = true;
				if ( '' === $source['new_regular_price'] && '' === $source['new_sale_price'] && '' === $source['new_base_amount'] ) { continue; }
				if ( false === $wpdb->insert( $this->items, array( 'job_id' => $job, 'product_id' => $id, 'status' => 'draft', 'before_data' => '{}', 'after_data' => wp_json_encode( $source ), 'message' => '' ) ) ) { throw new \RuntimeException( 'ثبت ردیف فایل ناموفق بود.' ); }
			}
			$wpdb->update( $this->jobs, array( 'status' => 'building' ), array( 'id' => $job ) );
		} catch ( \Throwable $error ) {
			$wpdb->update( $this->jobs, array( 'status' => 'failed' ), array( 'id' => $job ) );
			throw $error;
		}
	}

	public function get( int $id ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->jobs, $id ) );
	}

	public function recent( int $user ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id DESC LIMIT 10', $this->jobs, $user ) );
	}

	public function command( int $id, string $command ): void {
		global $wpdb;
		$job = $this->get( $id );
		if ( ! $job ) { throw new \RuntimeException( 'عملیات پیدا نشد.' ); }
		if ( 'cancel' === $command && in_array( $job->status, array( 'building', 'ready', 'applying' ), true ) ) {
			$wpdb->update( $this->jobs, array( 'status' => 'cancelled' ), array( 'id' => $id ) );
		} elseif ( 'apply' === $command && 'ready' === $job->status && 'export' !== $job->kind ) {
			$wpdb->update( $this->jobs, array( 'status' => 'applying' ), array( 'id' => $id, 'status' => 'ready' ) );
		}
	}

	/** One lock serializes plugin bulk writers. Expired locks are reclaimed atomically. */
	public function step( int $id ): void {
		global $wpdb;
		$lock = 'mrnpe_price_job_lock';
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d', $wpdb->options, $lock, time() - 120 ) );
		wp_cache_delete( $lock, 'options' );
		$owner = time() . ':' . wp_generate_uuid4();
		if ( ! add_option( $lock, $owner, '', false ) ) { return; }
		try {
			$job = $this->get( $id );
			if ( ! $job || ! in_array( $job->status, array( 'building', 'applying' ), true ) ) { return; }
			if ( ! user_can( $job->user_id, 'manage_woocommerce' ) ) { $wpdb->update( $this->jobs, array( 'status' => 'failed' ), array( 'id' => $id ) ); return; }
			$config = json_decode( $job->config, true );
			if ( $config['currency'] !== get_woocommerce_currency() ) { $wpdb->update( $this->jobs, array( 'status' => 'failed' ), array( 'id' => $id ) ); return; }
			if ( 'applying' === $job->status ) { $this->apply_batch( $job ); return; }
			if ( 'import' === $job->kind ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE job_id = %d AND status = 'draft' ORDER BY id LIMIT 20", $this->items, $id ) );
				foreach ( $rows as $row ) { $this->prepare_item( $job, (int) $row->product_id, $config, $row ); }
				if ( ! $rows ) { $wpdb->update( $this->jobs, array( 'status' => 'ready' ), array( 'id' => $id, 'status' => 'building' ) ); }
				return;
			}
			$ids = $this->candidate_ids( $job, $config['filters'] );
			foreach ( $ids as $product_id ) { $this->prepare_item( $job, (int) $product_id, $config ); }
			if ( ! $ids ) { $wpdb->update( $this->jobs, array( 'status' => 'ready' ), array( 'id' => $id, 'status' => 'building' ) ); }
			else { $wpdb->update( $this->jobs, array( 'scan_id' => (int) end( $ids ) ), array( 'id' => $id, 'status' => 'building' ) ); }
		} finally {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $lock, $owner ) );
			wp_cache_delete( $lock, 'options' );
		}
	}

	/** Narrow the scan before loading WooCommerce objects, including parent filters for variations. */
	private function candidate_ids( object $job, array $filters ): array {
		global $wpdb;
		$sql = $wpdb->prepare( "SELECT p.ID FROM %i p WHERE p.post_type IN ('product','product_variation') AND p.post_status IN ('publish','private','draft','pending') AND p.ID > %d", $wpdb->posts, $job->scan_id );
		foreach ( array( 'include', 'exclude' ) as $key ) {
			if ( $filters[ $key ] ) {
				$ids = implode( ',', array_map( 'intval', $filters[ $key ] ) );
				$sql .= 'include' === $key ? " AND (p.ID IN ($ids) OR p.post_parent IN ($ids))" : " AND p.ID NOT IN ($ids) AND p.post_parent NOT IN ($ids)";
			}
		}
		if ( 'all' !== $filters['pricing'] ) {
			$sql .= 'static' === $filters['pricing'] ? ' AND NOT EXISTS ' : ' AND EXISTS ';
			$sql .= $wpdb->prepare( "(SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key = '_mrnpe_enabled' AND m.meta_value = 'yes')", $wpdb->postmeta );
		}
		if ( $filters['categories'] ) {
			$terms = implode( ',', array_map( 'intval', $filters['categories'] ) );
			$sql .= $wpdb->prepare( " AND EXISTS (SELECT 1 FROM %i r INNER JOIN %i t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE t.taxonomy = 'product_cat' AND t.term_id IN ($terms) AND r.object_id = CASE WHEN p.post_parent > 0 THEN p.post_parent ELSE p.ID END)", $wpdb->term_relationships, $wpdb->term_taxonomy );
		}
		return $wpdb->get_col( $sql . ' ORDER BY p.ID LIMIT 30' );
	}

	private function prepare_item( object $job, int $id, array $config, ?object $row = null ): void {
		global $wpdb;
		$before = array( 'id' => $id, 'name' => '#' . $id );
		$after = array();
		$status = 'pending';
		$message = '';
		try {
			$product = wc_get_product( $id );
			if ( ! $product || ! in_array( $product->get_type(), array( 'simple', 'variation', 'external' ), true ) || in_array( get_post_status( $id ), array( 'trash', 'auto-draft' ), true ) ) {
				if ( ! $row ) { return; }
				throw new \RuntimeException( 'محصول قابل قیمت‌گذاری پیدا نشد.' );
			}
			if ( ! $row && ! $this->matches( $product, $config['filters'] ) ) { return; }
			if ( ! user_can( $job->user_id, 'edit_post', $id ) ) { throw new \RuntimeException( 'اجازهٔ ویرایش این محصول را ندارید.' ); }
			$before = $this->snapshot( $product );
			if ( ! $row && ( ( null !== $config['filters']['min'] && $before['current'] < $config['filters']['min'] ) || ( null !== $config['filters']['max'] && $before['current'] > $config['filters']['max'] ) ) ) { return; }
			if ( 'export' === $job->kind ) { $after = $this->export_row( $before ); $status = 'done'; }
			elseif ( $row ) { $after = $this->import_plan( $before, json_decode( $row->after_data, true ) ); }
			else {
				$after = $this->plan( $before, $config['operation'] );
				if ( 'recalculate' === $config['operation']['operation'] ) {
					$before['regular_display'] = $product->get_regular_price( 'edit' );
					$before['sale_display'] = $product->get_sale_price( 'edit' );
				}
			}
		} catch ( \Throwable $error ) { $status = 'error'; $message = $error->getMessage(); }
		$data = array( 'status' => $status, 'before_data' => wp_json_encode( $before ), 'after_data' => wp_json_encode( $after ), 'message' => $message );
		if ( $row ) { $result = $wpdb->update( $this->items, $data, array( 'id' => $row->id ) ); }
		else { $result = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (job_id, product_id, status, before_data, after_data, message) VALUES (%d,%d,%s,%s,%s,%s)', $this->items, $job->id, $id, $status, $data['before_data'], $data['after_data'], $message ) ); }
		if ( false === $result ) { throw new \RuntimeException( 'ذخیرهٔ پیش‌نمایش ناموفق بود.' ); }
	}

	private function apply_batch( object $job ): void {
		global $wpdb;
		$config = json_decode( $job->config, true );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE job_id = %d AND status = 'pending' ORDER BY id LIMIT 10", $this->items, $job->id ) );
		foreach ( $rows as $row ) {
			if ( 'applying' !== $this->get( (int) $job->id )->status ) { break; }
			try {
				if ( str_starts_with( $config['operation']['operation'] ?? '', 'discount' ) && $config['operation']['end'] <= time() ) { throw new \RuntimeException( 'زمان تخفیف پیش از اعمال پایان یافته است.' ); }
				$product = wc_get_product( $row->product_id );
				if ( ! $product || ! user_can( $job->user_id, 'edit_post', $row->product_id ) || in_array( get_post_status( $row->product_id ), array( 'trash', 'auto-draft' ), true ) ) { throw new \RuntimeException( 'محصول حذف شده یا دسترسی آن تغییر کرده است.' ); }
				if ( (string) $job->id === (string) $product->get_meta( '_mrnpe_price_job' ) ) {
					$wpdb->update( $this->items, array( 'status' => 'done' ), array( 'id' => $row->id ) ); continue;
				}
				$before = json_decode( $row->before_data, true );
				$after = json_decode( $row->after_data, true );
				$fresh = $this->snapshot( $product );
				if ( ! hash_equals( $before['version'], $fresh['version'] ) || ( $before['dynamic'] && (float) $before['rate'] !== (float) $fresh['rate'] ) ) { throw new \RuntimeException( 'محصول یا نرخ پس از پیش‌نمایش تغییر کرده؛ این ردیف اعمال نشد.' ); }
				$wpdb->query( 'START TRANSACTION' );
				foreach ( $after['meta'] as $key => $value ) { $product->update_meta_data( '_mrnpe_' . $key, $value ); }
				$product->set_regular_price( $after['regular'] );
				$product->set_sale_price( $after['sale'] );
				$product->set_date_on_sale_from( $after['start'] ?: null );
				$product->set_date_on_sale_to( $after['end'] ?: null );
				$active = ( ! $after['start'] || $after['start'] <= time() ) && ( ! $after['end'] || $after['end'] > time() );
				$product->set_price( $active && '' !== $after['sale'] ? $after['sale'] : $after['regular'] );
				$product->update_meta_data( '_mrnpe_price_job', (string) $job->id );
				$product->save();
				if ( false === $wpdb->update( $this->items, array( 'status' => 'done' ), array( 'id' => $row->id ) ) ) { throw new \RuntimeException( 'ثبت نتیجه ناموفق بود.' ); }
				$wpdb->query( 'COMMIT' );
				wc_delete_product_transients( $product->get_id() );
				if ( $product->get_parent_id() ) { \WC_Product_Variable::sync( $product->get_parent_id() ); wc_delete_product_transients( $product->get_parent_id() ); }
			} catch ( \Throwable $error ) {
				$wpdb->query( 'ROLLBACK' );
				clean_post_cache( $row->product_id );
				$wpdb->update( $this->items, array( 'status' => 'error', 'message' => $error->getMessage() ), array( 'id' => $row->id ) );
			}
		}
		if ( ! $rows ) { $wpdb->update( $this->jobs, array( 'status' => 'complete' ), array( 'id' => $job->id, 'status' => 'applying' ) ); }
	}

	private function export_row( array $data ): array {
		$profile = Pricing_Profiles::all()[ $data['meta']['profile_id'] ]['name'] ?? '';
		return array( 'product_id' => $data['id'], 'sku' => $data['sku'], 'name' => $data['name'], 'pricing' => $data['dynamic'] ? 'پویا' : 'عادی', 'currency' => $data['currency'], 'regular_price' => '' === $data['regular'] ? '' : (float) $data['regular'], 'sale_price' => '' === $data['sale'] ? '' : (float) $data['sale'], 'base_amount' => $data['dynamic'] ? (float) $data['config']['quantity'] : '', 'profile' => $profile, 'revision' => $data['version'] );
	}

	public function report( int $id, int $page = 1 ): array {
		global $wpdb;
		$job = $this->get( $id );
		$counts = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i WHERE job_id = %d GROUP BY status', $this->items, $id ), OBJECT_K );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %d ORDER BY id LIMIT 25 OFFSET %d', $this->items, $id, ( max( 1, $page ) - 1 ) * 25 ) );
		return array( 'id' => $id, 'status' => $job->status, 'kind' => $job->kind, 'counts' => array_map( static fn( $count ) => (int) $count->total, $counts ), 'rows' => array_map( static fn( $row ) => array( 'id' => (int) $row->product_id, 'status' => $row->status, 'before' => json_decode( $row->before_data, true ), 'after' => json_decode( $row->after_data, true ), 'message' => $row->message ), $rows ) );
	}

	public function export_rows( int $id ): \Generator {
		global $wpdb;
		$cursor = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, after_data FROM %i WHERE job_id = %d AND status = 'done' AND id > %d ORDER BY id LIMIT 100", $this->items, $id, $cursor ) );
			foreach ( $rows as $row ) { $cursor = (int) $row->id; yield json_decode( $row->after_data, true ); }
		} while ( $rows );
	}
}
