<?php
/** Optional, per-form cached-rate bridge for Gravity Forms 2.5+. @package MRN_Price_Engine */
namespace MRNPE\Price_Engine;
defined( 'ABSPATH' ) || exit;
final class Gravity_Forms {
	private array $snapshots = array();
	public function __construct( private Local_Rates $rates ) {}
	public function register(): void {
		add_filter( 'gform_form_settings_fields', array( $this, 'settings' ), 10, 2 );
		add_filter( 'gform_form_settings_before_save', array( $this, 'save_settings' ) );
		add_filter( 'gform_custom_merge_tags', array( $this, 'tags' ), 10, 4 );
		add_filter( 'gform_replace_merge_tags', array( $this, 'replace' ), 10, 7 );
		add_filter( 'gform_pre_render', array( $this, 'populate' ) );
		add_filter( 'gform_pre_validation', array( $this, 'populate' ) );
		add_filter( 'gform_pre_submission_filter', array( $this, 'populate' ) );
		add_filter( 'gform_field_validation', array( $this, 'validate' ), 10, 4 );
		add_filter( 'gform_entry_post_save', array( $this, 'capture' ), 5, 2 );
	}
	public static function enabled( array $form ): bool { return in_array( $form['mrnpe_rates_enabled'] ?? false, array( true, 1, '1', 'yes', 'on' ), true ); }
	public function settings( array $sections, array $form ): array {
		$sections['mrnpe_rates'] = array( 'title' => 'نرخ MRN', 'fields' => array( array( 'name' => 'mrnpe_rates', 'type' => 'checkbox', 'label' => 'اتصال نرخ‌های محلی', 'description' => 'نمایش نرخ با {mrnpe_rate:USD_IRT}؛ برای مقداردهی فیلد عددی یا مخفی، نام پارامتر را mrnpe_rate_USD_IRT بگذارید. واحد پول نرخ، واحد پول فروشگاه است.', 'choices' => array( array( 'name' => 'mrnpe_rates_enabled', 'label' => 'فعال‌سازی فقط برای این فرم' ) ) ) ) );
		return $sections;
	}
	public function save_settings( array $form ): array {
			// The Gravity Forms Settings API handles posted choices and its settings nonce.
		if ( array_key_exists( 'mrnpe_rates_enabled', $form ) ) { $form['mrnpe_rates_enabled'] = self::enabled( $form ) ? '1' : '0'; }
		return $form;
	}
	public function tags( array $tags, $form_id = 0, $fields = array(), $element = '' ): array {
		foreach ( $this->rates->all() as $symbol => $quote ) { $tags[] = array( 'label' => 'نرخ MRN: ' . $quote['name'] . ' (' . $quote['currency'] . ')', 'tag' => '{mrnpe_rate:' . $symbol . '}' ); }
		return $tags;
	}
	private function quote( array $form, string $symbol ): ?array {
		$id = (int) ( $form['id'] ?? 0 );
		if ( ! array_key_exists( $symbol, $this->snapshots[ $id ] ?? array() ) ) { $this->snapshots[ $id ][ $symbol ] = $this->rates->quote( $symbol ); }
		return $this->snapshots[ $id ][ $symbol ];
	}
	private function symbol( $field ): ?string {
		if ( ! in_array( $field->type ?? '', array( 'number', 'hidden', 'text' ), true ) || empty( $field->allowsPrepopulate ) ) { return null; }
		return preg_match( '/^mrnpe_rate_([A-Z0-9_\-]+)$/D', (string) ( $field->inputName ?? '' ), $match ) ? $match[1] : null;
	}
	public function populate( array $form ): array {
		if ( ! self::enabled( $form ) ) { return $form; }
		foreach ( $form['fields'] ?? array() as $field ) {
			$symbol = $this->symbol( $field );
			if ( ! $symbol ) { continue; }
			$quote = $this->quote( $form, $symbol );
			$value = $quote ? (string) $quote['value'] : '';
			$field->defaultValue = $value;
			// Rate fields always use the local server quote, never a URL or posted rate.
			if ( in_array( current_filter(), array( 'gform_pre_validation', 'gform_pre_submission_filter' ), true ) ) { $_POST[ 'input_' . (int) $field->id ] = $value; }
		}
		return $form;
	}
	public function validate( array $result, $value, array $form, $field ): array {
		if ( self::enabled( $form ) && ( $symbol = $this->symbol( $field ) ) && ! $this->quote( $form, $symbol ) ) { $result['is_valid'] = false; $result['message'] = 'نرخ معتبر در دسترس نیست؛ لطفاً پس از به‌روزرسانی نرخ دوباره تلاش کنید.'; }
		return $result;
	}
	public function capture( array $entry, array $form ): array {
		if ( self::enabled( $form ) && ! empty( $entry['id'] ) && function_exists( 'gform_update_meta' ) ) {
			// Snapshot all valid public quotes so later notification merge tags never drift.
			$quotes = $this->rates->all();
			foreach ( $this->snapshots[ (int) $form['id'] ] ?? array() as $symbol => $quote ) { $quotes[ $symbol ] = $quote; }
			gform_update_meta( (int) $entry['id'], 'mrnpe_rates_snapshot', wp_json_encode( array( 'captured_at' => time(), 'quotes' => $quotes ) ) );
		}
		return $entry;
	}
		public function replace( string $text, $form, $entry = array(), $url_encode = false, $escape = false, $nl2br = false, $format = 'html' ): string {
			if ( ! is_array( $form ) || ! self::enabled( $form ) || ! str_contains( $text, '{mrnpe_rate:' ) ) { return $text; }
		$snapshot = ! empty( $entry['id'] ) && function_exists( 'gform_get_meta' ) ? json_decode( (string) gform_get_meta( (int) $entry['id'], 'mrnpe_rates_snapshot' ), true ) : null;
		return preg_replace_callback( '/\{mrnpe_rate:([A-Z0-9_\-]+)\}/', function ( $match ) use ( $form, $entry, $snapshot, $url_encode ) {
			$quote = ! empty( $entry['id'] ) ? ( $snapshot['quotes'][ $match[1] ] ?? null ) : $this->quote( $form, $match[1] );
			$value = $quote ? (string) $quote['value'] : '';
			return $url_encode ? rawurlencode( $value ) : $value;
		}, $text );
	}
}
