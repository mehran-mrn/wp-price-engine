( function ( global ) {
	'use strict';
	function band( value, bands ) { return ( bands || [] ).find( function ( item ) { return item.upper === null || value <= Number( item.upper ); } ) || {}; }
	function roundPrice( value, config ) {
		const rule = Object.assign( {}, config, band( value, config.rounding_rules ) );
		const step = Number( rule.rounding_step || 0 ), offset = Number( rule.rounding_offset || 0 );
		if ( step <= 0 || rule.rounding_mode === 'none' ) { return Math.round( value * 1e6 ) / 1e6; }
		const scaled = Math.round( ( value - offset ) / step * 1e10 ) / 1e10;
		const rounded = rule.rounding_mode === 'up' ? Math.ceil( scaled ) : rule.rounding_mode === 'down' ? Math.floor( scaled ) : Math.sign( scaled ) * Math.round( Math.abs( scaled ) );
		return Math.max( 0, Math.round( ( rounded * step + offset ) * 1e6 ) / 1e6 );
	}
	function calculate( rate, config ) {
		const quantity = Number( config.quantity ?? 1 );
		let multiplier = Number( config.multiplier ?? 1 ), fixed = Number( config.fixed || 0 );
		let material = rate * quantity * multiplier, markup = material * Number( config.percentage || 0 ) / 100, wage = 0, profit = 0;
		if ( config.kind === 'tiered' ) {
			multiplier = Number( band( quantity, config.tiers ).multiplier ?? 1 ); material = rate * quantity * multiplier; markup = 0; fixed = 0;
		} else if ( config.kind === 'gold' ) {
			material = rate * quantity;
			wage = Number( config.wage || 0 ) * ( config.wage_type === 'percent' ? material / 100 : config.wage_type === 'per_unit' ? quantity : 1 );
			profit = ( material + ( config.profit_base === 'material' ? 0 : wage ) ) * Number( config.profit || 0 ) / 100;
			markup = wage + profit; fixed = 0;
		}
		const raw = Math.max( 0, material + markup + fixed );
		const factor = Number( config.adjustment_factor ?? 1 ), adjustment = Number( config.adjustment_fixed || 0 );
		const regular = roundPrice( Math.max( 0, raw * factor + adjustment ), config );
		let sale = null;
		if ( config.sale_enabled ) {
			const saleRule = Object.keys( config.sale_rounding || {} ).length ? config.sale_rounding : config;
			const candidate = roundPrice( Math.max( 0, regular - regular * Math.min( 100, Math.max( 0, Number( config.sale_percentage || 0 ) ) ) / 100 - Number( config.sale_fixed || 0 ) ), saleRule );
			if ( candidate >= 0 && candidate < regular ) { sale = candidate; }
		}
		const now = Number( config.now ?? Date.now() / 1000 );
		const active = ( ! config.sale_start || now >= Number( config.sale_start ) ) && ( ! config.sale_end || now < Number( config.sale_end ) );
		return { regular: regular, sale: sale, current: active && sale !== null ? sale : regular, material: material, wage: wage, profit: profit, multiplier: multiplier };
	}
	function dateInStore( value, timezone ) {
		if ( ! value ) { return 0; }
		const parts = value.split( /[-T:]/ ).map( Number );
		const wall = Date.UTC( parts[0], parts[1] - 1, parts[2], parts[3], parts[4] );
		const offset = /^([+-])(\d{2}):(\d{2})$/.exec( timezone );
		if ( offset ) { return ( wall - ( offset[1] === '-' ? -1 : 1 ) * ( Number( offset[2] ) * 60 + Number( offset[3] ) ) * 60000 ) / 1000; }
		let guess = wall;
		const formatter = new Intl.DateTimeFormat( 'en-GB', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' } );
		for ( let i = 0; i < 2; i++ ) {
			const converted = Object.fromEntries( formatter.formatToParts( new Date( guess ) ).map( part => [ part.type, part.value ] ) );
			const actual = Date.UTC( Number( converted.year ), Number( converted.month ) - 1, Number( converted.day ), Number( converted.hour ), Number( converted.minute ), Number( converted.second ) );
			guess += wall - actual;
		}
		return guess / 1000;
	}
	global.MRNPrice = { calculate: calculate, round: roundPrice, dateInStore: dateInStore };
}( typeof window === 'undefined' ? globalThis : window ) );
