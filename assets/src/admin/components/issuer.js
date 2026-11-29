/**
 * Issuer (0.2.8): NIF and name (read-only when they come from the certificate; editable for a
 * certificate of a third party while there are no invoices) and the tax address by fields. Shared by
 * the setup (step «Issuer») and Settings > Issuer.
 */
import { Button, Notice, TextControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export const ADDRESS_FIELDS = [
	'line1',
	'line2',
	'postcode',
	'city',
	'province',
];

const emptyAddress = () =>
	Object.fromEntries( ADDRESS_FIELDS.map( ( f ) => [ f, '' ] ) );

const isEmpty = ( address ) =>
	ADDRESS_FIELDS.every( ( f ) => ! String( address?.[ f ] || '' ).trim() );

/**
 * Whether the address has what a complete invoice needs (same rule as IssuerAddress::is_complete()).
 *
 * @param {Object} address Address.
 * @return {boolean} Complete.
 */
export const addressComplete = ( address ) =>
	!! (
		String( address?.line1 || '' ).trim() &&
		String( address?.postcode || '' ).trim() &&
		String( address?.city || '' ).trim()
	);

/**
 * Initial values: the saved address or, when there is none, the address of the shop in WooCommerce.
 *
 * @param {Object|null} issuer       Issuer from the server.
 * @param {Object}      storeAddress Address of the shop (WooCommerce > Settings > General).
 * @return {Object} { nif, name, address, proposed }.
 */
export const initialIssuer = ( issuer, storeAddress ) => {
	const saved = issuer?.address || {};
	const proposed = isEmpty( saved ) && ! isEmpty( storeAddress );
	return {
		nif: issuer?.nif || '',
		name: issuer?.name || '',
		address: { ...emptyAddress(), ...( proposed ? storeAddress : saved ) },
		proposed,
	};
};

/**
 * Text fields of the address.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.value    Address.
 * @param {Function} props.onChange Receives the address.
 */
export function AddressFields( { value, onChange } ) {
	const set = ( key, v ) => onChange( { ...value, [ key ]: v } );
	return (
		<div className="factova-address">
			<TextControl
				__nextHasNoMarginBottom
				label={ __( 'Address (street and number)', 'factova' ) }
				value={ value.line1 }
				autoComplete="address-line1"
				onChange={ ( v ) => set( 'line1', v ) }
			/>
			<TextControl
				__nextHasNoMarginBottom
				label={ __( 'Address, line 2 (optional)', 'factova' ) }
				help={ __( 'Floor, door, building…', 'factova' ) }
				value={ value.line2 }
				autoComplete="address-line2"
				onChange={ ( v ) => set( 'line2', v ) }
			/>
			<div className="factova-address-row">
				<TextControl
					__nextHasNoMarginBottom
					label={ __( 'Postcode', 'factova' ) }
					value={ value.postcode }
					autoComplete="postal-code"
					onChange={ ( v ) => set( 'postcode', v ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					label={ __( 'City', 'factova' ) }
					value={ value.city }
					autoComplete="address-level2"
					onChange={ ( v ) => set( 'city', v ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					label={ __( 'Province', 'factova' ) }
					value={ value.province }
					autoComplete="address-level1"
					onChange={ ( v ) => set( 'province', v ) }
				/>
			</div>
		</div>
	);
}

/**
 * Explanation for the certificate of a third party: the data of the shop are typed by hand and the
 * holder needs a power of attorney in the e-office of the AEAT.
 */
export function ThirdPartyHelp() {
	return (
		<Notice status="info" isDismissible={ false }>
			<p>
				{ __(
					'The certificate belongs to someone else (your tax agency or an authorised person), so it does not say who your shop is. Type the NIF and the name of your shop exactly as they appear in the census of the AEAT (for companies, the company name; for self-employed people, surnames and name).',
					'factova'
				) }
			</p>
			<p>
				{ __(
					'The holder of the certificate must be authorised to submit the VERI*FACTU records on behalf of your shop: a power of attorney registered in the e-office of the AEAT (Registro de apoderamientos) or a social collaboration agreement. Without it, the AEAT will reject the submissions.',
					'factova'
				) }
			</p>
		</Notice>
	);
}

/**
 * NIF and name of the shop typed by hand (third party).
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.value    { nif, name }.
 * @param {Function} props.onChange Receives { nif, name }.
 */
export function IssuerIdentityFields( { value, onChange } ) {
	return (
		<>
			<TextControl
				__nextHasNoMarginBottom
				label={ __( 'NIF of your shop', 'factova' ) }
				help={ __(
					'Companies: the NIF (the old CIF, for example B12345674). Self-employed: DNI or NIE with its letter.',
					'factova'
				) }
				value={ value.nif }
				autoComplete="off"
				onChange={ ( v ) =>
					onChange( { ...value, nif: v.toUpperCase() } )
				}
			/>
			<TextControl
				__nextHasNoMarginBottom
				label={ __( 'Name or company name of your shop', 'factova' ) }
				help={ __(
					'As it appears in the census of the AEAT. It is printed on the invoices and sent to the AEAT.',
					'factova'
				) }
				value={ value.name }
				onChange={ ( v ) => onChange( { ...value, name: v } ) }
			/>
		</>
	);
}

/**
 * Issuer editor: identity (read-only or editable) and address.
 *
 * @param {Object}   props              Props.
 * @param {Object}   props.issuer       Issuer from the server (null before the certificate).
 * @param {Object}   props.storeAddress Address of the shop in WooCommerce.
 * @param {Function} props.onSave       Receives { nif, name, address }.
 * @param {string}   props.saveLabel    Text of the button.
 * @param {boolean}  props.busy         Saving.
 */
export default function IssuerEditor( {
	issuer,
	storeAddress,
	onSave,
	saveLabel,
	busy = false,
} ) {
	const [ value, setValue ] = useState( () =>
		initialIssuer( issuer, storeAddress )
	);
	if ( ! issuer ) {
		return (
			<p>
				{ __(
					'Upload the certificate first: it gives the NIF and the name of the issuer.',
					'factova'
				) }
			</p>
		);
	}
	const editable = !! issuer.editable;
	const fromCertificate = 'certificate' === issuer.source;
	return (
		<>
			{ editable ? (
				<IssuerIdentityFields
					value={ value }
					onChange={ ( v ) => setValue( { ...value, ...v } ) }
				/>
			) : (
				<>
					<dl className="factova-dl">
						<dt>{ __( 'NIF', 'factova' ) }</dt>
						<dd>{ issuer.nif }</dd>
						<dt>{ __( 'Name or company name', 'factova' ) }</dt>
						<dd>{ issuer.name }</dd>
					</dl>
					<p className="description">
						{ fromCertificate
							? __(
									'They come from your certificate and cannot be edited. To invoice with another NIF, upload the certificate of the new holder in the Certificate tab (only possible while the current issuer has no invoices).',
									'factova'
							  )
							: __(
									'This issuer already has invoices in production, so its NIF and name can no longer change.',
									'factova'
							  ) }
					</p>
				</>
			) }
			<h4>{ __( 'Tax address', 'factova' ) }</h4>
			{ ! issuer.address_complete && ! value.proposed && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'The tax address is missing or incomplete. Invoices are still issued, but complete invoices must show it: fill in at least the street, the postcode and the city.',
						'factova'
					) }
				</Notice>
			) }
			<p className="description">
				{ __(
					'It is printed on every invoice. It must be your tax address (the one in the census of the AEAT), which may differ from the address of the shop or the warehouse. If you change it, only the next invoices show the new one.',
					'factova'
				) }
			</p>
			{ value.proposed && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'We have filled in the address of your shop (WooCommerce > Settings > General). Check that it is your tax address before saving.',
						'factova'
					) }
				</Notice>
			) }
			<AddressFields
				value={ value.address }
				onChange={ ( address ) => setValue( { ...value, address } ) }
			/>
			{ ! isEmpty( storeAddress ) && (
				<p>
					<Button
						variant="link"
						onClick={ () =>
							setValue( {
								...value,
								address: { ...emptyAddress(), ...storeAddress },
								proposed: true,
							} )
						}
					>
						{ __(
							'Use the address of the shop in WooCommerce',
							'factova'
						) }
					</Button>
				</p>
			) }
			<Button
				variant="primary"
				isBusy={ busy }
				disabled={
					busy ||
					! addressComplete( value.address ) ||
					( editable && ( ! value.nif || ! value.name ) )
				}
				onClick={ () =>
					onSave( {
						nif: editable ? value.nif : issuer.nif,
						name: editable ? value.name : issuer.name,
						address: value.address,
					} )
				}
			>
				{ saveLabel }
			</Button>
			{ ! addressComplete( value.address ) && (
				<p className="description">
					{ __(
						'Fill in at least the street, the postcode and the city.',
						'factova'
					) }
				</p>
			) }
		</>
	);
}
