/**
 * Classic checkout: shows the tax ID field when it is needed (box ticked or total above the F2
 * ceiling) and gives immediate feedback for Spanish NIF/NIE/CIF control characters. The server
 * always validates again (ClassicFields::validate). No jQuery.
 */
import { __ } from '@wordpress/i18n';

const LETTERS = 'TRWAGMYFPDXBNJZSQVHLCKE';

/**
 * Mirror of Factova\Fiscal\TaxId\Validator::spanish_kind() for immediate feedback.
 *
 * @param {string} raw Value typed by the customer.
 * @return {boolean|null} true valid, false invalid, null not a Spanish format (left to the server).
 */
export function spanishTaxIdValid( raw ) {
	const v = String( raw )
		.toUpperCase()
		.replace( /[\s.\-/]/g, '' )
		.replace( /^ES(?=[0-9A-Z]{9}$)/, '' );
	let m = v.match( /^(\d{8})([A-Z])$/ );
	if ( m ) {
		return LETTERS[ Number( m[ 1 ] ) % 23 ] === m[ 2 ];
	}
	m = v.match( /^([XYZ])(\d{7})([A-Z])$/ );
	if ( m ) {
		return (
			LETTERS[ Number( 'XYZ'.indexOf( m[ 1 ] ) + m[ 2 ] ) % 23 ] ===
			m[ 3 ]
		);
	}
	m = v.match( /^([KLM])(\d{7})([A-Z])$/ );
	if ( m ) {
		return LETTERS[ Number( m[ 2 ] ) % 23 ] === m[ 3 ];
	}
	m = v.match( /^([ABCDEFGHJNPQRSUVW])(\d{7})([0-9A-J])$/ );
	if ( m ) {
		let sum = 0;
		for ( let i = 0; i < 7; i++ ) {
			let n = Number( m[ 2 ][ i ] );
			if ( i % 2 === 0 ) {
				n *= 2;
				sum += Math.floor( n / 10 ) + ( n % 10 );
			} else {
				sum += n;
			}
		}
		const check = ( 10 - ( sum % 10 ) ) % 10;
		const letter = 'JABCDEFGHI'[ check ];
		if ( 'ABEH'.includes( m[ 1 ] ) ) {
			return String( check ) === m[ 3 ];
		}
		if ( 'NPQRSW'.includes( m[ 1 ] ) ) {
			return letter === m[ 3 ];
		}
		return String( check ) === m[ 3 ] || letter === m[ 3 ];
	}
	return null;
}

function init() {
	const settings = window.factovaCheckout || {};
	const box = document.getElementById( 'billing_factova_wants_invoice' );
	const input = document.getElementById( 'billing_factova_tax_id' );
	const row = document.getElementById( 'billing_factova_tax_id_field' );
	if ( ! box || ! input || ! row ) {
		return;
	}
	const over =
		Boolean( settings.overLimit ) &&
		Number( settings.totalCents ) > Number( settings.limitCents );

	const message = document.createElement( 'p' );
	message.id = 'factova-tax-id-error';
	message.setAttribute( 'role', 'alert' );
	message.className = 'factova-tax-id-error';
	row.appendChild( message );
	input.setAttribute(
		'aria-describedby',
		`${
			input.getAttribute( 'aria-describedby' ) || ''
		} factova-tax-id-error`.trim()
	);

	const update = () => {
		const needed = box.checked || over;
		row.hidden = ! needed;
		input.required = needed;
		input.setAttribute( 'aria-required', needed ? 'true' : 'false' );
	};
	const check = () => {
		const valid = input.value ? spanishTaxIdValid( input.value ) : null;
		const invalid = false === valid;
		input.setAttribute( 'aria-invalid', invalid ? 'true' : 'false' );
		message.textContent = invalid
			? __(
					'This NIF/NIE/CIF does not look right. Check the number and the control letter.',
					'factova'
			  )
			: '';
	};

	box.addEventListener( 'change', update );
	input.addEventListener( 'blur', check );
	update();
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
