/**
 * Small helpers shared by the screens: REST calls, money, dates and messages.
 */
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import { __, sprintf } from '@wordpress/i18n';

const settings = window.factovaAdmin || {};

export const config = settings;

/**
 * Calls a route of factova/v1.
 *
 * @param {string} path   Path after the namespace.
 * @param {Object} [data] Body (POST when present).
 * @return {Promise<any>} Response.
 */
export const api = ( path, data ) =>
	apiFetch( {
		path: '/factova/v1' + path,
		method: data ? 'POST' : 'GET',
		...( data ? { data } : {} ),
	} );

/**
 * Euros from cents, in the user's locale.
 *
 * @param {number} cents Cents.
 * @return {string} Amount.
 */
export const money = ( cents ) =>
	new Intl.NumberFormat( settings.locale || 'es-ES', {
		style: 'currency',
		currency: 'EUR',
	} ).format( ( Number( cents ) || 0 ) / 100 );

/**
 * Message of an error of apiFetch. Factova errors (`factova_*`, from ErrorMessages) are already
 * written for the merchant; anything else (a server or network error, often in English) is replaced
 * by a plain sentence and kept as technical detail (UX A2). An expired session (nonce) and a missing
 * permission have their own sentence, because the merchant can solve them (AUDITORIA-FINAL U-3).
 *
 * @param {Object} error Error.
 * @return {string} Text.
 */
export const errorText = ( error ) => {
	const code = String( error?.code || '' );
	if ( error?.message && code.startsWith( 'factova' ) ) {
		return error.message;
	}
	if ( 'rest_cookie_invalid_nonce' === code || 'invalid_nonce' === code ) {
		return __( 'Your session has expired: reload the page.', 'factova' );
	}
	const status = Number( error?.data?.status || 0 );
	if (
		'rest_forbidden' === code ||
		code.startsWith( 'rest_cannot' ) ||
		401 === status ||
		403 === status
	) {
		return __(
			'You do not have permission to do this. Ask an administrator of the shop.',
			'factova'
		);
	}
	return __(
		'The action could not be completed. Try again in a few minutes; if it happens again, copy the technical details and send them to support.',
		'factova'
	);
};

/**
 * Raw text of an error, for the «Technical details» disclosure (empty for Factova errors).
 *
 * @param {Object} error Error.
 * @return {string} Text.
 */
export const errorDetail = ( error ) => {
	const code = String( error?.code || '' );
	if ( code.startsWith( 'factova' ) ) {
		return '';
	}
	return [ code, error?.message ].filter( Boolean ).join( ': ' );
};

const pad = ( n ) => String( n ).padStart( 2, '0' );

/**
 * «14-11-2026» from «2026-11-14» (or any «Y-m-d…» string).
 *
 * @param {string} ymd Date.
 * @return {string} Date.
 */
export const formatDate = ( ymd ) => {
	const m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(
		String( ymd || '' )
	);
	if ( ! m ) {
		return ymd || '';
	}
	return m[ 4 ]
		? `${ m[ 3 ] }-${ m[ 2 ] }-${ m[ 1 ] } ${ m[ 4 ] }:${ m[ 5 ] }`
		: `${ m[ 3 ] }-${ m[ 2 ] }-${ m[ 1 ] }`;
};

/**
 * «14-11-2026 13:20» in the site time zone from a UTC «Y-m-d H:i:s» (UX M8: never UTC on screen).
 *
 * @param {string} gmt UTC date and time.
 * @return {string} Local date and time.
 */
export const formatGmt = ( gmt ) => {
	if ( ! gmt ) {
		return '';
	}
	const date = new Date( String( gmt ).replace( ' ', 'T' ) + 'Z' );
	if ( Number.isNaN( date.getTime() ) ) {
		return gmt;
	}
	let parts;
	try {
		parts = Object.fromEntries(
			new Intl.DateTimeFormat( 'en-GB', {
				timeZone: settings.timezone || undefined,
				year: 'numeric',
				month: '2-digit',
				day: '2-digit',
				hour: '2-digit',
				minute: '2-digit',
				hour12: false,
			} )
				.formatToParts( date )
				.map( ( p ) => [ p.type, p.value ] )
		);
	} catch ( e ) {
		return `${ pad( date.getDate() ) }-${ pad(
			date.getMonth() + 1
		) }-${ date.getFullYear() } ${ pad( date.getHours() ) }:${ pad(
			date.getMinutes()
		) }`;
	}
	return `${ parts.day }-${ parts.month }-${ parts.year } ${ parts.hour }:${ parts.minute }`;
};

/**
 * «21 %» from «21.00» (Spanish decimal comma, no trailing zeros).
 *
 * @param {string|number|null} value Rate.
 * @return {string} Percentage.
 */
export const percent = ( value ) =>
	new Intl.NumberFormat( settings.locale || 'es-ES', {
		maximumFractionDigits: 2,
	} ).format( Number( value ) || 0 ) + ' %';

/**
 * «Pruebas» or «Producción».
 *
 * @param {string} environment test|production.
 * @return {string} Label.
 */
export const environmentLabel = ( environment ) =>
	'production' === environment
		? __( 'Production', 'factova' )
		: __( 'Test', 'factova' );

/**
 * Announces a result to screen readers.
 *
 * @param {string} text Text.
 */
export const announce = ( text ) => speak( text, 'polite' );

/**
 * Label of an AEAT status.
 *
 * @param {string|null} status Queue status.
 * @return {string} Label.
 */
export const statusLabel = ( status ) => {
	const labels = {
		pending: __( 'Pending sending', 'factova' ),
		in_flight: __( 'Sending', 'factova' ),
		accepted: __( 'Accepted', 'factova' ),
		accepted_with_errors: __( 'Accepted with errors', 'factova' ),
		rejected: __( 'Rejected', 'factova' ),
		superseded: __( 'Replaced', 'factova' ),
	};
	return labels[ status ] || __( 'Unknown', 'factova' );
};

/**
 * Notice status of an AEAT status.
 *
 * @param {string|null} status Queue status.
 * @return {string} success|warning|error|info.
 */
export const statusTone = ( status ) =>
	( {
		accepted: 'success',
		accepted_with_errors: 'warning',
		rejected: 'error',
	} )[ status ] || 'info';

/**
 * «The AEAT warns about: <text> (code N)» (0.2.8), for the Overview and the invoice detail.
 *
 * @param {number|null} code Error code of the AEAT.
 * @param {string}      text Its message.
 * @return {string} Text.
 */
export const warningTitle = ( code, text ) => {
	const message =
		String( text || '' ).trim() || __( 'no description', 'factova' );
	return null === code || undefined === code
		? sprintf(
				/* translators: %s: message of the AEAT. */
				__( 'The AEAT warns about: %s', 'factova' ),
				message
		  )
		: sprintf(
				/* translators: 1: message of the AEAT, 2: its error code. */
				__( 'The AEAT warns about: %1$s (code %2$d)', 'factova' ),
				message,
				code
		  );
};
