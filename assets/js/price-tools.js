( function () {
	'use strict';
	const config = window.mrnpe_tools || {};
	const one = ( selector, root = document ) => root.querySelector( selector );
	const all = ( selector, root = document ) => Array.from( root.querySelectorAll( selector ) );
	const labels = { building: 'در حال بررسی محصولات؛ هنوز قیمتی تغییر نمی‌کند.', ready: 'پیش‌نمایش آماده است. ردیف‌های معتبر را بررسی و سپس اعمال کنید.', applying: 'در حال اعمال تغییرات؛ می‌توانید این صفحه را ببندید.', complete: 'عملیات پایان یافت؛ نتیجهٔ هر ردیف در جدول آمده است.', cancelled: 'عملیات متوقف شد. ردیف‌های انجام‌شده حفظ شده‌اند.', failed: 'عملیات متوقف شد؛ واحد پول، دسترسی و گزارش سیستم را بررسی کنید.', pending: 'آمادهٔ اعمال', draft: 'در حال بررسی', done: 'انجام شد', error: 'اعمال نمی‌شود' };
	let currentJob = 0, page = 1, timer, busy = false;
	const workspace = one( '[data-price-workspace]' );
	function notice( message, error = false ) {
		const node = one( '[data-tools-notice]' );
		if ( ! node ) { return; }
		node.hidden = false; node.textContent = message; node.classList.toggle( 'is-error', error );
	}
	async function request( data ) {
		data.set( 'action', 'mrnpe_price_tools' ); data.set( 'nonce', config.nonce );
		const response = await fetch( config.url, { method: 'POST', body: data, credentials: 'same-origin' } );
		const json = await response.json();
		if ( ! json.success ) { throw new Error( json.data?.message || 'درخواست انجام نشد. دوباره تلاش کنید.' ); }
		return json.data;
	}
	const money = value => value === '' || value === null || value === undefined ? '—' : new Intl.NumberFormat( 'fa-IR', { maximumFractionDigits: 6 } ).format( Number( value ) );
	function display( report ) {
		currentJob = report.id;
		const panel = one( '[data-job-panel]' ); panel.hidden = false;
		one( '[data-job-status]' ).textContent = '#' + report.id + ' · ' + ( labels[ report.status ] || report.status );
		const counts = one( '[data-job-counts]' ); counts.replaceChildren();
		const total = Object.values( report.counts ).reduce( ( sum, value ) => sum + value, 0 );
		[ [ 'انتخاب‌شده', total ], [ 'آماده', report.counts.pending || 0 ], [ 'انجام‌شده', report.counts.done || 0 ], [ 'خطا', report.counts.error || 0 ] ].forEach( item => {
			const card = document.createElement( 'div' ), strong = document.createElement( 'strong' ), caption = document.createElement( 'span' );
			strong.textContent = money( item[ 1 ] ); caption.textContent = item[ 0 ]; card.append( strong, caption ); counts.append( card );
		} );
		one( '[data-job-progress]' ).style.width = ( report.status === 'building' ? 15 : report.status === 'ready' ? 100 : total ? 100 * ( ( report.counts.done || 0 ) + ( report.counts.error || 0 ) ) / total : 100 ) + '%';
		const rows = one( '[data-job-rows]' ); rows.replaceChildren();
		report.rows.forEach( row => {
			const tr = document.createElement( 'tr' );
				const values = [ '#' + row.id + ' · ' + ( row.before.name || '' ), money( row.before.regular_display ?? row.before.regular ) + ' ← ' + money( row.after.regular ?? row.after.regular_price ), money( row.before.sale_display ?? row.before.sale ) + ' ← ' + money( row.after.sale ?? row.after.sale_price ), row.message || labels[ row.status ] || row.status ];
			values.forEach( value => { const td = document.createElement( 'td' ); td.textContent = value; tr.append( td ); } );
			if ( row.status === 'error' ) { tr.classList.add( 'is-error' ); }
			rows.append( tr );
		} );
		one( '[data-job-apply]' ).hidden = report.status !== 'ready' || report.kind === 'export' || ! report.counts.pending;
		const download = one( '[data-job-download]' ); download.hidden = report.kind !== 'export' || report.status !== 'ready'; download.href = config.download + '&job=' + report.id;
		one( '[data-job-cancel]' ).hidden = ! [ 'building', 'ready', 'applying' ].includes( report.status );
		one( '[data-job-prev]' ).disabled = page <= 1;
		one( '[data-job-next]' ).disabled = page * 25 >= total;
		one( '[data-job-page]' ).textContent = 'صفحه ' + money( page );
		clearTimeout( timer );
		if ( [ 'building', 'applying' ].includes( report.status ) ) { timer = setTimeout( () => command( 'status' ), 1800 ); }
	}
	async function command( name ) {
		if ( busy || ! currentJob ) { return; }
		busy = true;
		try { const data = new FormData(); data.set( 'command', name ); data.set( 'job', currentJob ); data.set( 'page', page ); display( await request( data ) ); }
		catch ( error ) { notice( error.message, true ); }
		finally { busy = false; }
	}
	function toggleForm( form ) {
		const kind = one( '[name="operation[operation]"]', form )?.value;
		if ( kind ) {
			one( '[data-discount-dates]', form ).hidden = ! kind.startsWith( 'discount' );
			one( '[data-operation-value]', form ).hidden = [ 'recalculate', 'round', 'clear_discount' ].includes( kind );
			one( '[data-operation-scope]', form ).hidden = kind.startsWith( 'discount' ) || kind === 'clear_discount' || kind === 'recalculate';
			one( '[name="operation[end]"]', form ).required = kind.startsWith( 'discount' );
				const rounding = one( '[data-operation-rounding]', form );
				rounding.hidden = kind === 'recalculate';
				all( 'input, select', rounding ).forEach( field => { field.disabled = kind === 'recalculate'; } );
		}
		const profileKind = one( '[name="profile[kind]"]', form )?.value;
		if ( profileKind ) { one( '[data-profile-gold]', form ).hidden = profileKind !== 'gold'; one( '[data-profile-tiered]', form ).hidden = profileKind !== 'tiered'; }
	}
	if ( workspace ) {
		const tab = name => { all( '[data-catalog-pane]' ).forEach( pane => { pane.hidden = pane.dataset.catalogPane !== name; } ); all( '[data-catalog-tab]' ).forEach( button => { const active = button.dataset.catalogTab === name; button.classList.toggle( 'is-active', active ); button.setAttribute( 'aria-pressed', active ); } ); };
		tab( workspace.dataset.initialTab || 'bulk' );
		all( '[data-catalog-tab]' ).forEach( button => button.addEventListener( 'click', () => tab( button.dataset.catalogTab ) ) );
		all( '[data-tools-form]' ).forEach( form => {
			toggleForm( form ); form.addEventListener( 'change', () => toggleForm( form ) );
			form.addEventListener( 'submit', async event => {
				event.preventDefault(); if ( busy ) { return; } busy = true; clearTimeout( timer );
				const button = one( '[type="submit"]', form ); button.disabled = true;
				try {
					const data = new FormData( form ); data.set( 'command', form.dataset.toolsForm );
					const response = await request( data );
					if ( form.dataset.toolsForm === 'profile' ) { location.href = '?page=mrnpe-pricing-catalog&profile=' + response.profile_id; return; }
					page = 1; display( response ); notice( 'عملیات ثبت شد. پیش‌نمایش پایین صفحه را بررسی کنید.' ); one( '[data-job-panel]' ).scrollIntoView( { behavior: 'smooth', block: 'start' } );
				} catch ( error ) { notice( error.message, true ); }
				finally { busy = false; button.disabled = false; }
			} );
		} );
		one( '[data-job-apply]' ).addEventListener( 'click', () => command( 'apply' ) );
		one( '[data-job-cancel]' ).addEventListener( 'click', () => command( 'cancel' ) );
		one( '[data-job-prev]' ).addEventListener( 'click', () => { if ( page > 1 ) { page--; command( 'status' ); } } );
		one( '[data-job-next]' ).addEventListener( 'click', () => { page++; command( 'status' ); } );
		all( '[data-open-job]' ).forEach( button => button.addEventListener( 'click', () => { currentJob = Number( button.dataset.openJob ); page = 1; command( 'status' ); } ) );
		one( '[data-delete-profile]' )?.addEventListener( 'click', async event => {
			try { const data = new FormData(); data.set( 'command', 'delete_profile' ); data.set( 'profile_id', event.target.dataset.deleteProfile ); await request( data ); location.href = '?page=mrnpe-pricing-catalog&profile='; } catch ( error ) { notice( error.message, true ); }
		} );
		all( '[data-bands]' ).forEach( group => {
			const reindex = () => all( '[data-band-row]', group ).forEach( ( row, index ) => all( '[name]', row ).forEach( field => { field.name = field.name.replace( /\[\d+\](?=\[)/, '[' + index + ']' ); } ) );
			group.addEventListener( 'click', event => {
				if ( event.target.closest( '[data-add-band]' ) ) { const rows = all( '[data-band-row]', group ); if ( rows.length >= 50 ) { return; } const clone = rows[ rows.length - 1 ].cloneNode( true ); all( 'input', clone ).forEach( input => { if ( input.name.endsWith( '[upper]' ) ) { input.value = ''; } } ); one( '[data-band-rows]', group ).append( clone ); reindex(); }
				if ( event.target.closest( '[data-remove-band]' ) && all( '[data-band-row]', group ).length > 1 ) { event.target.closest( '[data-band-row]' ).remove(); reindex(); }
			} );
		} );
	}

	function initProduct( root ) {
		const controls = one( '[data-formula-controls]', root );
		if ( ! controls || controls.dataset.ready ) { return; } controls.dataset.ready = '1';
		const original = JSON.parse( controls.dataset.config );
		const field = key => one( '[name$="[' + key + ']"]', controls ) || one( '[name="_mrnpe_' + key + '"]', root ) || one( '[name$="[' + key + ']"]', root );
		const extra = document.createElement( 'details' ); extra.className = 'mrnpe-formula-extra';
		const summary = document.createElement( 'summary' ); summary.textContent = 'ضریب، افزایش ساده و تخفیف'; extra.append( summary );
		root.append( extra );
		[ 'multiplier', 'percentage', 'fixed', 'rounding_step', 'rounding_mode', 'sale_enabled', 'sale_percentage', 'sale_fixed' ].forEach( key => {
			const wrapper = field( key )?.closest( 'p.form-field, .mrnpe-variation-grid > label' );
			if ( wrapper ) { wrapper.dataset.priceKey = key; ( key.startsWith( 'rounding_' ) ? one( '[data-product-rounding]', controls ) : extra ).append( wrapper ); }
		} );
		const preview = one( '[data-mrnpe-preview]', root ) || ( () => { const node = document.createElement( 'div' ); node.className = 'mrnpe-formula-preview'; node.innerHTML = '<span></span><strong></strong>'; root.append( node ); return node; } )();
		const update = () => {
			const selected = field( 'profile_id' ).value, profile = config.profiles?.[ selected ];
			const values = Object.assign( {}, original, profile || { kind: 'simple', tiers: [], rounding_rules: [] } );
			[ 'quantity', 'multiplier', 'percentage', 'fixed', 'sale_percentage', 'sale_fixed' ].forEach( key => { if ( field( key ) ) { values[ key ] = Number( field( key ).value || 0 ); } } );
			if ( ! profile || field( 'rounding_override' )?.checked ) { [ 'rounding_step', 'rounding_offset', 'rounding_mode' ].forEach( key => { if ( field( key ) ) { values[ key ] = field( key ).value; } } ); }
			if ( field( 'profile_override' )?.checked ) { [ 'wage_type', 'wage', 'profit', 'profit_base' ].forEach( key => { values[ key ] = field( key ).value; } ); }
			values.sale_enabled = Boolean( field( 'sale_enabled' )?.checked );
			[ 'start', 'end' ].forEach( key => { const input = field( 'sale_' + key ); if ( input ) { values[ 'sale_' + key ] = window.MRNPrice.dateInStore( input.value, config.timezone || 'UTC' ); } } );
			const asset = window.mrnpe_admin?.assets?.[ profile?.asset_id || field( 'asset_id' )?.value ];
			one( '[data-gold-overrides]', controls ).hidden = profile?.kind !== 'gold';
			[ 'asset_id', 'multiplier', 'percentage', 'fixed' ].forEach( key => { const input = field( key ); const wrapper = input?.closest( '[data-price-key], p.form-field, .mrnpe-variation-grid > label' ); if ( wrapper ) { wrapper.hidden = Boolean( profile ); } } );
			one( '[data-profile-hint]', controls ).textContent = profile ? ( profile.kind === 'gold' ? 'وزن به گرم؛ اجرت و سود از الگو محاسبه می‌شوند.' : 'مقدار پایه را به دلار وارد کنید؛ ضریب مناسب بازه خودکار انتخاب می‌شود.' ) : 'فرمول ساده: نرخ × مقدار × ضریب + درصد + مبلغ ثابت';
			if ( ! asset || asset.localValue === null ) { one( 'strong', preview ).textContent = asset?.conversionError || 'نرخ معتبر در دسترس نیست'; return; }
			const result = window.MRNPrice.calculate( Number( asset.localValue ), values );
			one( 'strong', preview ).textContent = money( Number( result.current.toFixed( config.decimals ?? 2 ) ) ) + ' ' + config.currency;
			one( 'span', preview ).textContent = profile?.kind === 'gold' ? 'ارزش طلا ' + money( result.material ) + ' + اجرت ' + money( result.wage ) + ' + سود ' + money( result.profit ) : 'ضریب ' + money( result.multiplier ) + ' · پیش‌نمایش قیمت نهایی';
		};
		root.addEventListener( 'input', update ); root.addEventListener( 'change', update ); update();
	}
	all( '.mrnpe-product-panel, .mrnpe-variation-fields' ).forEach( initProduct );
	if ( window.jQuery ) { window.jQuery( document ).on( 'woocommerce_variations_loaded woocommerce_variations_added', () => all( '.mrnpe-variation-fields' ).forEach( initProduct ) ); }
} )();
