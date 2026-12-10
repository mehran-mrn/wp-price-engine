( function ( global ) {
	'use strict';
	function amount( value ) {
		let text = String( value ).trim().replace( /[۰-۹]/g, c => String( c.charCodeAt( 0 ) - 1776 ) ).replace( /[٠-٩]/g, c => String( c.charCodeAt( 0 ) - 1632 ) ).replace( /٫/g, '.' ).replace( /٬/g, ',' );
		if ( text.includes( ',' ) && ! /^\d{1,3}(,\d{3})+(\.\d{1,6})?$/.test( text ) ) { return null; }
		text = text.replace( /,/g, '' );
		if ( ! /^\d+(\.\d{1,6})?$/.test( text ) || ! Number.isFinite( Number( text ) ) || Number( text ) > 1e12 ) { return null; }
		return Number( text );
	}
	global.MRNRateCalculator = { amount: amount };
	if ( typeof document === 'undefined' ) { return; }
	document.querySelectorAll( '[data-mrnpe-calculator]' ).forEach( root => {
		const quotes = JSON.parse( root.dataset.quotes ), select = root.querySelector( '[data-calc-symbol]' ), input = root.querySelector( '[data-calc-amount]' );
		const format = number => new Intl.NumberFormat( 'fa-IR', { maximumFractionDigits: 6 } ).format( number );
		const unit = code => ( { IRT: 'تومان', IRR: 'ریال' }[ code ] || code );
		const update = () => {
			const quote = quotes[ select.value ], value = amount( input.value );
			input.setAttribute( 'aria-invalid', value === null ? 'true' : 'false' );
			root.querySelector( '[data-calc-result]' ).textContent = value === null || ! Number.isFinite( value * quote.value ) ? '—' : format( value * quote.value ) + ' ' + unit( quote.currency );
			root.querySelector( '[data-calc-rate]' ).textContent = 'نرخ هر ' + quote.unit + ': ' + format( quote.value ) + ' ' + unit( quote.currency );
			root.querySelector( '[data-calc-status]' ).textContent = value === null ? 'مقدار معتبر و غیرمنفی وارد کنید.' : ( quote.stale ? 'نرخ قدیمی است؛ پیش از خرید آخرین قیمت را بررسی کنید. ' : '' ) + ( quote.updated_at ? 'به‌روزرسانی: ' + new Intl.DateTimeFormat( 'fa-IR', { dateStyle: 'short', timeStyle: 'short' } ).format( new Date( quote.updated_at * 1000 ) ) : 'زمان به‌روزرسانی مشخص نیست.' );
		};
		input.addEventListener( 'input', update ); select.addEventListener( 'change', update ); update();
	} );
}( typeof window === 'undefined' ? globalThis : window ) );
