/**
 * «Does this NIF also invoice from another shop or program?» (0.2.8, punto 17). The AEAT identifies an
 * invoice by NIF + number + date, also in its test environment: two systems with the same NIF and the
 * same series prefixes repeat numbers and the AEAT rejects the second invoice (error 3000).
 */
import { Button, Notice, RadioControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const DEFAULT_CODES = [ 'A', 'S', 'R', 'RS', 'M' ];

/**
 * Whether every series has its own prefix (none of the default codes).
 *
 * @param {Object} series Kind => [code, format].
 * @return {boolean} Own prefixes.
 */
export const ownPrefixes = ( series ) =>
	Object.values( series || {} ).every(
		( pair ) =>
			! DEFAULT_CODES.includes(
				String( pair?.[ 0 ] || '' ).toUpperCase()
			)
	);

/**
 * The suggestion: «W» before every code (WA, WS, WR, WRS, WM), keeping the format.
 *
 * @param {Object} series Kind => [code, format].
 * @return {Object} Series.
 */
export const withOwnPrefix = ( series ) =>
	Object.fromEntries(
		Object.entries( series || {} ).map( ( [ kind, pair ] ) => {
			const code = String( pair[ 0 ] || '' );
			if ( ! DEFAULT_CODES.includes( code ) ) {
				return [ kind, pair ];
			}
			const format = String( pair[ 1 ] || '' );
			return [
				kind,
				[
					'W' + code,
					format.startsWith( code ) ? 'W' + format : format,
				],
			];
		} )
	);

/**
 * Prefixes of the series, «A, S, R, RS, M».
 *
 * @param {Object} series Kind => [code, format].
 * @return {string} List.
 */
export const prefixList = ( series ) =>
	Object.values( series || {} )
		.map( ( p ) => p[ 0 ] )
		.join( ', ' );

/**
 * What the last answer changed, in plain words (0.2.8, petición de Alvaro: the merchant must see what
 * happened right after answering, without opening anything).
 *
 * @param {Object} change    { kind: prefixed|already_own|kept, codes }.
 * @param {string} saveLabel Text of the button that saves.
 * @return {string} Text.
 */
export const changeText = ( change, saveLabel ) => {
	const save = sprintf(
		/* translators: %s: text of the save button, e.g. «Save the changes». */
		__( 'Press «%s» to apply it.', 'factova' ),
		saveLabel
	);
	if ( 'prefixed' === change.kind ) {
		return (
			sprintf(
				/* translators: %s: list of series prefixes, e.g. «WA, WS, WR, WRS, WM». */
				__(
					'We have changed your series to %s so they never repeat a number of your other shop or program.',
					'factova'
				),
				change.codes
			) +
			' ' +
			save
		);
	}
	if ( 'already_own' === change.kind ) {
		return (
			sprintf(
				/* translators: %s: list of series prefixes. */
				__(
					'Your series already have their own prefixes (%s): nothing to change in them.',
					'factova'
				),
				change.codes
			) +
			' ' +
			save
		);
	}
	return (
		sprintf(
			/* translators: %s: list of series prefixes. */
			__( 'You keep your current series (%s).', 'factova' ),
			change.codes
		) +
		' ' +
		save
	);
};

/**
 * The question, with what to do.
 *
 * @param {Object}   props           Props.
 * @param {*}        props.value     true, false or null (not answered).
 * @param {Object}   props.series    Series.
 * @param {Function} props.onChange  Receives ( value, series ).
 * @param {string}   props.saveLabel Text of the button that saves the answer.
 * @param {boolean}  props.pending   Whether there are unsaved changes (the result of the answer is
 *                                   hidden once saved).
 */
export default function SharedNifQuestion( {
	value,
	series,
	onChange,
	saveLabel,
	pending = true,
} ) {
	const [ change, setChange ] = useState( null );
	let selected = '';
	if ( true === value ) {
		selected = 'yes';
	} else if ( false === value ) {
		selected = 'no';
	}
	const answer = ( yes ) => {
		const next = yes ? withOwnPrefix( series ) : series;
		let kind = 'kept';
		if ( yes ) {
			kind =
				JSON.stringify( next ) === JSON.stringify( series )
					? 'already_own'
					: 'prefixed';
		}
		setChange( { kind, codes: prefixList( next ) } );
		onChange( yes, next );
	};
	const message = change && pending ? changeText( change, saveLabel ) : '';
	return (
		<div className="factova-question">
			<RadioControl
				label={ __(
					'Does this NIF also issue invoices from another shop or program (another WooCommerce, PrestaShop, a till, an invoicing program…)?',
					'factova'
				) }
				help={ __(
					'The AEAT identifies each invoice by NIF, number and date, also in its test environment. If two systems use your NIF with the same series (for example S2026–000001), the AEAT rejects the second invoice as «duplicate».',
					'factova'
				) }
				selected={ selected }
				options={ [
					{
						value: 'no',
						label: __( 'No, only this shop', 'factova' ),
					},
					{
						value: 'yes',
						label: __(
							'Yes, other systems also invoice with this NIF',
							'factova'
						),
					},
				] }
				onChange={ ( v ) => answer( 'yes' === v ) }
			/>
			{ message && (
				<Notice
					status="success"
					isDismissible={ false }
					spokenMessage={ message }
					className="factova-question-result"
				>
					<p>{ message }</p>
				</Notice>
			) }
			{ true === value && (
				<Notice
					status={ ownPrefixes( series ) ? 'info' : 'warning' }
					isDismissible={ false }
				>
					<p>
						{ sprintf(
							/* translators: %s: list of series prefixes. */
							__(
								'Factova uses its own series prefixes so it never repeats a number of the other system: %s. Make sure the other system does not use them. If you already have invoices in production, the change only applies to the next ones.',
								'factova'
							),
							prefixList( series )
						) }
					</p>
					{ ! ownPrefixes( series ) && (
						<Button
							variant="secondary"
							onClick={ () => answer( true ) }
						>
							{ __( 'Use WA, WS, WR, WRS and WM', 'factova' ) }
						</Button>
					) }
				</Notice>
			) }
		</div>
	);
}

/**
 * What the test environment is (0.2.8, punto 18).
 */
export function TestModeNote() {
	return (
		<Notice status="info" isDismissible={ false }>
			{ __(
				'Invoices are sent to the test environment of the AEAT: they have no fiscal validity, but the AEAT records and checks them like real ones (repeated numbers too). Do not repeat numbers with another shop that uses your NIF.',
				'factova'
			) }
		</Notice>
	);
}
