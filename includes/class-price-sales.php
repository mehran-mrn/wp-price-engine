<?php
/** Sale boundaries, including WooCommerce versions with only a daily sale cron. @package MRN_Price_Engine */
namespace MRNPE\Price_Engine;

final class Price_Sales {
	public function __construct( private Pricing_Engine $pricing ) {}

	public function register(): void {
		foreach ( array( 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_new_product_variation', 'woocommerce_update_product_variation' ) as $hook ) {
			add_action( $hook, array( $this, 'schedule' ) );
		}
		add_action( 'mrnpe_sale_boundary', array( $this, 'boundary' ), 10, 2 );
	}

	public function schedule( int $id ): void {
		$product = wc_get_product( $id );
		if ( ! $product || $product->is_type( 'variable' ) ) { return; }
		$config = $this->pricing->config( $id );
		$dates = $config['enabled']
			? array( 'start' => $config['sale_start'], 'end' => $config['sale_end'] )
			: array( 'start' => $product->get_date_on_sale_from( 'edit' )?->getTimestamp() ?? 0, 'end' => $product->get_date_on_sale_to( 'edit' )?->getTimestamp() ?? 0 );
		foreach ( $dates as $phase => $timestamp ) {
			$args = array( $id, $phase );
			if ( function_exists( 'as_next_scheduled_action' ) ) {
				$next = as_next_scheduled_action( 'mrnpe_sale_boundary', $args, 'mrnpe-sales' );
				if ( $next && (int) $next === (int) $timestamp && $timestamp > time() ) { continue; }
				if ( $next ) { as_unschedule_all_actions( 'mrnpe_sale_boundary', $args, 'mrnpe-sales' ); }
				if ( $timestamp > time() ) { as_schedule_single_action( (int) $timestamp, 'mrnpe_sale_boundary', $args, 'mrnpe-sales', true ); }
			} else {
				$next = wp_next_scheduled( 'mrnpe_sale_boundary', $args );
				if ( $next && (int) $next === (int) $timestamp && $timestamp > time() ) { continue; }
				if ( $next ) { wp_clear_scheduled_hook( 'mrnpe_sale_boundary', $args ); }
				if ( $timestamp > time() ) { wp_schedule_single_event( (int) $timestamp, 'mrnpe_sale_boundary', $args ); }
			}
		}
	}

	/** Read the latest dates; an obsolete queued event cannot reinstate an old promotion. */
	public function boundary( int $id, string $phase = '' ): void {
		$product = wc_get_product( $id );
		if ( ! $product || in_array( get_post_status( $id ), array( 'trash', 'auto-draft' ), true ) ) { return; }
		if ( 'yes' === get_post_meta( $id, '_mrnpe_enabled', true ) ) {
			$this->pricing->persist( $product );
		} else {
			$start = $product->get_date_on_sale_from( 'edit' )?->getTimestamp() ?? 0;
			$end = $product->get_date_on_sale_to( 'edit' )?->getTimestamp() ?? 0;
			$regular = $product->get_regular_price( 'edit' );
			$sale = $product->get_sale_price( 'edit' );
			if ( $end && $end <= time() ) {
				$product->set_sale_price( '' );
				$product->set_date_on_sale_from( null );
				$product->set_date_on_sale_to( null );
				$product->set_price( $regular );
			} elseif ( ! $start || $start <= time() ) {
				$product->set_date_on_sale_from( null );
				$product->set_price( '' !== $sale && (float) $sale < (float) $regular ? $sale : $regular );
			}
			$product->save();
		}
		wc_delete_product_transients( $id );
		if ( $product->get_parent_id() ) { \WC_Product_Variable::sync( $product->get_parent_id() ); wc_delete_product_transients( $product->get_parent_id() ); }
	}
}
