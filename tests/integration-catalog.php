<?php
/** Run with wp eval-file on a disposable WooCommerce installation. */
if ( '1' !== getenv( 'MRNPE_INTEGRATION_TESTS' ) || ! defined( 'ABSPATH' ) ) { throw new RuntimeException( 'Disposable WordPress test site required.' ); }
use MRNPE\Price_Engine\Price_Jobs;
use MRNPE\Price_Engine\Price_Workbook;
use MRNPE\Price_Engine\Pricing_Profiles;
wp_set_current_user( 1 );
function verify( bool $value, string $message ): void { if ( ! $value ) { throw new RuntimeException( 'FAIL: ' . $message ); } echo "PASS: $message\n"; }
function close_price( float $expected, float $actual, string $message ): void { verify( abs( $expected - $actual ) < 0.001, "$message ($actual)" ); }
$settings = MRNPE\Price_Engine\Settings::all(); $settings['default_rounding_step'] = 0; update_option( 'mrnpe_settings', $settings );
$pricing = mrnpe_plugin()->pricing(); $assets = mrnpe_plugin()->assets(); $jobs = new Price_Jobs( $pricing, $assets );
global $wpdb;
$suffix = substr( wp_generate_uuid4(), 0, 8 );
function make_asset( string $symbol, string $category ): int {
	global $wpdb;
	$wpdb->insert( $wpdb->prefix . 'mrnpe_assets', array( 'symbol' => $symbol, 'name' => $symbol, 'category' => $category, 'unit' => 'unit', 'quote_currency' => 'IRT', 'value' => 100, 'status' => 'active', 'provider' => 'manual', 'updated_at' => gmdate( 'Y-m-d H:i:s' ), 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	return (int) $wpdb->insert_id;
}
$usd = make_asset( 'USD_QA_' . $suffix, 'currency' ); $gold = make_asset( 'GOLD_QA_' . $suffix, 'gold' );
$profiles = array(
	'qa-gold' => Pricing_Profiles::sanitize( array( 'name' => 'طلای آزمایشی', 'kind' => 'gold', 'asset_id' => $gold, 'wage_type' => 'per_unit', 'wage' => 10, 'profit' => 10, 'rounding_mode' => 'none' ) ),
	'qa-dollar' => Pricing_Profiles::sanitize( array( 'name' => 'دلاری آزمایشی', 'kind' => 'tiered', 'asset_id' => $usd, 'rounding_mode' => 'none', 'tiers' => array( array( 'upper' => 2, 'multiplier' => 1.1 ), array( 'upper' => 10, 'multiplier' => 1.05 ), array( 'upper' => '', 'multiplier' => 1.01 ) ) ) ),
);
update_option( 'mrnpe_price_profiles', $profiles );
$cat = wp_insert_term( 'دسته آزمایشی ' . $suffix, 'product_cat' )['term_id'];
$child = wp_insert_term( 'زیردسته ' . $suffix, 'product_cat', array( 'parent' => $cat ) )['term_id'];
$other = wp_insert_term( 'سایر ' . $suffix, 'product_cat' )['term_id'];
function make_product( string $name, float $price, int $category, array $meta = array(), ?float $sale = null ): int {
	$product = new WC_Product_Simple(); $product->set_name( $name ); $product->set_status( 'publish' ); $product->set_regular_price( $price ); $product->set_price( $price ); $product->set_category_ids( array( $category ) );
	if ( null !== $sale ) { $product->set_sale_price( $sale ); }
	foreach ( $meta as $key => $value ) { $product->update_meta_data( '_mrnpe_' . $key, $value ); }
	return $product->save();
}
$a = make_product( 'محصول عادی با تخفیف', 1000, $cat, array(), 800 );
$b = make_product( 'محصول دسته دیگر', 2500, $other );
$c = make_product( 'محصول زیردسته', 1500, $child );
$d = make_product( 'محصول دلاری', 220, $cat, array( 'enabled' => 'yes', 'profile_id' => 'qa-dollar', 'quantity' => 2 ) );
$g = make_product( 'محصول طلا', 242, $cat, array( 'enabled' => 'yes', 'profile_id' => 'qa-gold', 'quantity' => 2 ) );
$legacy = make_product( 'فرمول قدیمی', 1234, $other, array( 'enabled' => 'yes', 'asset_id' => $usd, 'quantity' => 3, 'multiplier' => 1, 'percentage' => 10, 'fixed' => 20, 'rounding_step' => 0 ) );
$parent = new WC_Product_Variable(); $parent->set_name( 'محصول متغیر' ); $parent->set_status( 'publish' ); $parent->set_category_ids( array( $cat ) ); $parent_id = $parent->save();
$variations = array(); foreach ( array( 100, 200 ) as $index => $price ) { $v = new WC_Product_Variation(); $v->set_parent_id( $parent_id ); $v->set_status( 'publish' ); $v->set_regular_price( $price ); $v->set_price( $price ); $v->set_attributes( array( 'size' => (string) $index ) ); $variations[] = $v->save(); }
WC_Product_Variable::sync( $parent_id );
$all = array( $a, $b, $c, $d, $g, $legacy, $parent_id );
$default_filters = array( 'include' => implode( ',', $all ) );
function run_job( Price_Jobs $jobs, string $kind, array $filters, array $operation = array() ): int {
	$config = array( 'filters' => Price_Jobs::filters( $filters ) );
	if ( 'bulk' === $kind ) { $config['operation'] = Price_Jobs::operation( $operation ); }
	$id = $jobs->create( 1, $kind, $config ); finish_phase( $jobs, $id ); return $id;
}
function finish_phase( Price_Jobs $jobs, int $id ): void { for ( $i = 0; $i < 300; $i++ ) { $job = $jobs->get( $id ); if ( ! in_array( $job->status, array( 'building', 'applying' ), true ) ) { return; } $jobs->step( $id ); } throw new RuntimeException( 'Job failed to finish' ); }
function apply_job( Price_Jobs $jobs, int $id ): array { $jobs->command( $id, 'apply' ); finish_phase( $jobs, $id ); return $jobs->report( $id ); }
close_price( 350, $pricing->calculate( $legacy )['regular'], 'Legacy formula remains compatible' );
close_price( 242, $pricing->calculate( $g )['regular'], 'Gold wage and profit' );
close_price( 220, $pricing->calculate( $d )['regular'], 'Inclusive dollar band boundary' );
$id = run_job( $jobs, 'bulk', $default_filters + array( 'categories' => array( $cat ), 'min' => '700', 'max' => '1600' ), array( 'operation' => 'percent', 'value' => 10 ) );
verify( ( $jobs->report( $id )['counts']['pending'] ?? 0 ) === 2, 'Category descendants and active-price range; excludes all dynamic products' );
close_price( 1000, (float) wc_get_product( $a )->get_regular_price( 'edit' ), 'Preview makes no changes' );
$report = apply_job( $jobs, $id ); verify( ( $report['counts']['done'] ?? 0 ) === 2, 'All previewed static products applied' );
close_price( 1100, (float) wc_get_product( $a )->get_regular_price( 'edit' ), 'Static regular increased' );
close_price( 880, (float) wc_get_product( $a )->get_sale_price( 'edit' ), 'Static sale increased' );
close_price( 242, $pricing->calculate( $g )['regular'], 'Gold excluded from static operation' );
apply_job( $jobs, $id ); close_price( 1100, (float) wc_get_product( $a )->get_regular_price( 'edit' ), 'Retry does not double-apply' );
$id = run_job( $jobs, 'bulk', array( 'include' => (string) $parent_id, 'categories' => array( $cat ) ), array( 'operation' => 'percent', 'value' => 10 ) );
verify( ( $jobs->report( $id )['counts']['pending'] ?? 0 ) === 2, 'Variable-parent ID includes both variations' ); apply_job( $jobs, $id );
close_price( 110, (float) wc_get_product( $variations[0] )->get_regular_price( 'edit' ), 'Variation updated' );
close_price( 110, (float) wc_get_product( $parent_id )->get_variation_price( 'min' ), 'Variable parent price cache synchronized' );
$id = run_job( $jobs, 'bulk', $default_filters + array( 'pricing' => 'currency', 'asset_exclude' => array( $usd ) ), array( 'operation' => 'percent', 'value' => 10 ) ); verify( ! $jobs->report( $id )['rows'], 'Excluded dynamic rate source' );
$id = run_job( $jobs, 'bulk', array( 'include' => (string) $d, 'pricing' => 'dynamic' ), array( 'operation' => 'percent', 'value' => 10 ) ); apply_job( $jobs, $id ); close_price( 242, $pricing->calculate( $d )['regular'], 'Dynamic increase stored in formula' );
$wpdb->update( $wpdb->prefix . 'mrnpe_assets', array( 'value' => 200 ), array( 'id' => $usd ) );
close_price( 484, $pricing->calculate( $d )['regular'], 'Increase survives exchange-rate refresh' );
$id = run_job( $jobs, 'bulk', array( 'include' => (string) $d, 'pricing' => 'dynamic' ), array( 'operation' => 'recalculate' ) );
verify( ( $jobs->report( $id )['counts']['pending'] ?? 0 ) === 1, 'Scoped recalculation previews only the selected product' );
close_price( 242, (float) $jobs->report( $id )['rows'][0]['before']['regular_display'], 'Recalculation preview shows the old stored price' );
close_price( 484, (float) $jobs->report( $id )['rows'][0]['after']['regular'], 'Recalculation preview shows the newly calculated price' );
apply_job( $jobs, $id );
close_price( 484, (float) wc_get_product( $d )->get_regular_price( 'edit' ), 'Scoped recalculation persists the current rate' );
close_price( 1100, (float) wc_get_product( $a )->get_regular_price( 'edit' ), 'Scoped recalculation leaves unrelated products unchanged' );
$id = run_job( $jobs, 'bulk', array( 'include' => (string) $a ), array( 'operation' => 'recalculate' ) );
verify( ( $jobs->report( $id )['counts']['error'] ?? 0 ) === 1, 'Static product cannot be recalculated as a dynamic formula' );
foreach ( $variations as $index => $variation_id ) { update_post_meta( $variation_id, '_mrnpe_enabled', 'yes' ); update_post_meta( $variation_id, '_mrnpe_profile_id', 'qa-dollar' ); update_post_meta( $variation_id, '_mrnpe_quantity', 2 + $index ); }
$id = run_job( $jobs, 'bulk', array( 'include' => (string) $parent_id, 'pricing' => 'dynamic' ), array( 'operation' => 'recalculate' ) );
verify( ( $jobs->report( $id )['counts']['pending'] ?? 0 ) === 2, 'Scoped parent recalculation includes both dynamic variations' );
apply_job( $jobs, $id );
close_price( 440, (float) wc_get_product( $variations[0] )->get_regular_price( 'edit' ), 'Scoped variation uses the current rate' );
close_price( 440, (float) wc_get_product( $parent_id )->get_variation_price( 'min' ), 'Scoped recalculation synchronizes parent price cache' );
$start = wp_date( 'Y-m-d\TH:i', time() + 600 ); $end = wp_date( 'Y-m-d\TH:i', time() + 1200 );
$id = run_job( $jobs, 'bulk', array( 'include' => (string) $b ), array( 'operation' => 'discount_percent', 'value' => 20, 'start' => $start, 'end' => $end, 'use_rounding' => 1, 'rounding_mode' => 'nearest', 'rounding_step' => 1000 ) ); apply_job( $jobs, $id );
close_price( 2500, (float) wc_get_product( $b )->get_regular_price( 'edit' ), 'Promotion rounding preserves regular price' );
$product = wc_get_product( $b ); close_price( 2000, (float) $product->get_sale_price( 'edit' ), 'Scheduled static discount stored' ); verify( ! $product->is_on_sale(), 'Future discount is not active early' );
$sales = new MRNPE\Price_Engine\Price_Sales( $pricing );
verify( (bool) as_next_scheduled_action( 'mrnpe_sale_boundary', array( $b, 'start' ), 'mrnpe-sales' ), 'Sale start has an individual scheduled event' );
update_post_meta( $b, '_sale_price_dates_from', time() - 10 ); clean_post_cache( $b ); $sales->boundary( $b, 'start' ); close_price( 2000, (float) wc_get_product( $b )->get_price( 'edit' ), 'Static sale starts at its boundary' );
update_post_meta( $b, '_sale_price_dates_to', time() - 1 ); clean_post_cache( $b ); $sales->boundary( $b, 'end' ); close_price( 2500, (float) wc_get_product( $b )->get_price( 'edit' ), 'Static sale ends at its boundary' );
verify( '' === wc_get_product( $b )->get_sale_price( 'edit' ), 'Expired static sale is cleared' );
$id = run_job( $jobs, 'bulk', array( 'include' => (string) $g, 'pricing' => 'gold' ), array( 'operation' => 'discount_percent', 'value' => 10, 'start' => $start, 'end' => $end, 'use_rounding' => 1, 'rounding_mode' => 'nearest', 'rounding_step' => 100 ) ); apply_job( $jobs, $id ); close_price( 242, $pricing->calculate( $g )['current'], 'Future dynamic discount inactive; sale rounding preserves normal formula' );
update_post_meta( $g, '_mrnpe_sale_start', time() - 10 ); close_price( 200, $pricing->calculate( $g )['current'], 'Dynamic discount becomes active with its own rounding' );
update_post_meta( $g, '_mrnpe_sale_end', time() - 1 ); close_price( 242, $pricing->calculate( $g )['current'], 'Dynamic discount expires' );
$id = run_job( $jobs, 'bulk', array( 'include' => (string) $c ), array( 'operation' => 'percent', 'value' => 10 ) );
$product = wc_get_product( $c ); $product->set_regular_price( 999 ); $product->save(); $report = apply_job( $jobs, $id ); verify( ( $report['counts']['error'] ?? 0 ) === 1, 'Concurrent edit blocks stale preview' ); close_price( 999, (float) wc_get_product( $c )->get_regular_price( 'edit' ), 'Concurrent edit preserved' );
$export = run_job( $jobs, 'export', array( 'include' => "$a,$d", 'pricing' => 'all' ) ); $rows = iterator_to_array( $jobs->export_rows( $export ) ); verify( count( $rows ) === 2, 'Export contains static and dynamic products' );
foreach ( $rows as &$row ) { if ( $row['product_id'] === $a ) { $row['new_regular_price'] = '۱٬۲۳۴'; $row['new_sale_price'] = '-'; } else { $row['new_base_amount'] = 6; } } unset( $row );
$file = tempnam( sys_get_temp_dir(), 'mrnpe-import-test-' ); Price_Workbook::write( $file, $rows );
$id = $jobs->create( 1, 'import', array() ); $jobs->stage_import( $id, $file ); finish_phase( $jobs, $id ); $report = apply_job( $jobs, $id ); verify( ( $report['counts']['done'] ?? 0 ) === 2, 'XLSX import applied both pricing methods' );
close_price( 1234, (float) wc_get_product( $a )->get_regular_price( 'edit' ), 'Persian Excel price imported' ); verify( '' === wc_get_product( $a )->get_sale_price( 'edit' ), 'Dash clears sale price' ); close_price( 1386, $pricing->calculate( $d )['regular'], 'Imported dollar base chooses new band and preserves adjustment' );
$id = $jobs->create( 1, 'import', array() ); $jobs->stage_import( $id, $file ); finish_phase( $jobs, $id ); verify( ( $jobs->report( $id )['counts']['error'] ?? 0 ) === 2, 'Old workbook rejected after price/config changes' );
Price_Workbook::write( $file, array( $rows[0], $rows[0] ) ); $id = $jobs->create( 1, 'import', array() ); $rejected = false; try { $jobs->stage_import( $id, $file ); } catch ( RuntimeException $error ) { $rejected = true; } verify( $rejected && 'failed' === $jobs->get( $id )->status, 'Duplicate IDs reject the whole upload before applying' ); unlink( $file );
$settings['default_rounding_step'] = 1000; update_option( 'mrnpe_settings', $settings ); update_post_meta( $legacy, '_mrnpe_quantity', 6.17 ); update_post_meta( $legacy, '_mrnpe_percentage', 0 ); update_post_meta( $legacy, '_mrnpe_fixed', 0 ); close_price( 1234, $pricing->calculate( $legacy )['regular'], 'Explicit rounding zero does not inherit global step' );
update_post_meta( $legacy, '_mrnpe_quantity', 0 ); close_price( 0, $pricing->calculate( $legacy )['regular'], 'Explicit zero quantity remains zero' );
update_post_meta( $legacy, '_mrnpe_profile_id', 'missing-profile' ); verify( is_wp_error( $pricing->calculate( $legacy ) ), 'Missing profile never silently changes formula' );
if ( getenv( 'MRNPE_QA_FIXTURES' ) ) { file_put_contents( getenv( 'MRNPE_QA_FIXTURES' ), wp_json_encode( compact( 'a', 'b', 'c', 'd', 'g', 'parent_id', 'variations', 'usd', 'gold', 'cat' ) ) ); }
echo "Catalog integration tests passed.\n";
