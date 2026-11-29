/**
 * Editor of the tax mapping: each WooCommerce rate and each scenario without tax gets a regime key
 * and either a qualification (S1, S2, N1, N2) or an exemption (E1-E6 for VAT). Saved as reviewed by
 * the user. The codes each row admits and its «Recommended» come from the server (Tax\Scenarios).
 */
import { Button, SelectControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

const scenarioLabel = ( id ) =>
	( {
		intra_eu_b2b: __(
			'Goods shipped to a business of another EU country with a valid EU VAT number (intra-Community supply)',
			'factova'
		),
		intra_eu_b2b_services: __(
			'Services and products without shipping to a business of another EU country with a valid EU VAT number',
			'factova'
		),
		eu_consumer_oss: __(
			'Consumers of other EU countries without VAT, declared in the OSS (optional)',
			'factova'
		),
		export: __(
			'Export (customer outside the EU; goods to the Canary Islands, Ceuta or Melilla)',
			'factova'
		),
		no_tax: __( 'Other sales without tax (customers in Spain)', 'factova' ),
	} )[ id ] || id;

/**
 * Rows that never start with the recommendation (0.2.8, decisión de Alvaro): «other sales without
 * tax» depends on why the sale has no VAT, and the OSS row is optional (its default is «not used»:
 * preselecting 17 + N2 would declare OSS sales on the first save).
 */
const NO_PRESELECTION = [ 'no_tax', 'eu_consumer_oss' ];

/**
 * Whether a row starts with its recommendation: nothing saved, a recommendation, and not excluded.
 * A saved row the rules no longer admit (RB-B1) is saved, so it keeps its value and reason.
 *
 * @param {Object}      row Row from the REST API.
 * @param {string|null} id  Scenario id (null for a rate).
 * @return {boolean} Preselected.
 */
export const preselects = ( row, id = null ) =>
	! row?.saved &&
	!! row?.recommended &&
	! NO_PRESELECTION.includes( id ) &&
	! row?.optional;

/**
 * Values of a recommendation.
 *
 * @param {Object} base        Row values.
 * @param {Object} recommended { clave_regimen, choice: «Q:S1» or «E:E2» }.
 * @return {Object} Values.
 */
const withRecommended = ( base, recommended ) => ( {
	...base,
	clave_regimen: recommended.clave_regimen,
	calificacion: recommended.choice.startsWith( 'Q:' )
		? recommended.choice.slice( 2 )
		: '',
	exencion: recommended.choice.startsWith( 'E:' )
		? recommended.choice.slice( 2 )
		: '',
} );

/**
 * Initial values from the server data. Since 0.2.8 a row without a saved mapping starts with its
 * recommendation (except NO_PRESELECTION): nothing is applied until the merchant saves, and saving is
 * the review (who and when).
 *
 * @param {Object}  mapping   Mapping from the REST API.
 * @param {boolean} preselect Whether to preselect the recommendations (false: only what is saved,
 *                            to know whether the screen has something to save).
 * @return {Object} { rates: {id: {...}}, scenarios: {id: {...}} }.
 */
export const initialMapping = ( mapping, preselect = true ) => {
	// 0.2.8 (PRUEBAS-PREPORTAL F-3): a sale without tax never defaults to «taxed» (S1), and an old
	// S1/S2 saved for it is shown as «to choose»: the merchant chooses exempt or not subject.
	// 0.2.8 (AUDITORIA-0.2.8-B): a row only starts with the codes the server admits for it.
	const pick = ( m, row = null ) => {
		const scenario = !! row;
		const taxed = [ 'S1', 'S2' ].includes( m?.calificacion );
		let calificacion = m?.calificacion || '';
		if ( scenario && taxed ) {
			calificacion = '';
		} else if ( ! scenario && ! m?.calificacion && ! m?.exencion ) {
			calificacion = 'S1';
		}
		const regimes = row?.allowed?.regimes || [];
		let claveRegimen = m?.clave_regimen || '01';
		// RB-B1: a saved value the server no longer admits is shown as saved (with its reason), never
		// changed in silence.
		if (
			! row?.problem &&
			regimes.length &&
			! regimes.includes( claveRegimen )
		) {
			claveRegimen = regimes[ 0 ];
		}
		return {
			impuesto: m?.impuesto || '01',
			clave_regimen: claveRegimen,
			calificacion,
			exencion: m?.exencion || '',
			optional: !! row?.optional,
		};
	};
	return {
		rates: Object.fromEntries(
			mapping.rates.map( ( r ) => [
				r.id,
				preselect && preselects( r )
					? withRecommended( pick( r.mapping ), r.recommended )
					: pick( r.mapping ),
			] )
		),
		scenarios: Object.fromEntries(
			mapping.scenarios.map( ( s ) => [
				s.id,
				preselect && preselects( s, s.id )
					? withRecommended( pick( s.mapping, s ), s.recommended )
					: pick( s.mapping, s ),
			] )
		),
	};
};

/**
 * Whether a qualification or an exemption was chosen.
 *
 * @param {Object} v Values.
 * @return {boolean} Chosen.
 */
const isChosen = ( v ) => !! ( v?.exencion || v?.calificacion );

/**
 * Whether every scenario without tax has a valid choice (exempt or not subject, never S1/S2). An
 * optional scenario (OSS consumer) may stay unused.
 *
 * @param {Object} values Values.
 * @return {boolean} Complete.
 */
export const scenariosComplete = ( values ) =>
	Object.values( values.scenarios || {} ).every(
		( v ) =>
			( v.optional && ! isChosen( v ) ) ||
			!! v.exencion ||
			[ 'N1', 'N2' ].includes( v.calificacion )
	);

/**
 * Payload for the REST API (calificación XOR exención). Scenarios still without a choice are left
 * out (they stay unreviewed and their orders are held with an explanation); an optional scenario
 * without a choice is sent as `{ none: true }` (not used: its orders are held).
 *
 * @param {Object} values Values.
 * @return {Object} Payload.
 */
export const mappingPayload = ( values ) => {
	const clean = ( v ) => ( {
		impuesto: v.impuesto,
		clave_regimen: v.clave_regimen,
		...( v.exencion
			? { exencion: v.exencion }
			: { calificacion: v.calificacion } ),
	} );
	const map = ( group ) =>
		Object.fromEntries(
			Object.entries( group )
				.filter( ( [ , v ] ) => isChosen( v ) || v.optional )
				.map( ( [ k, v ] ) => [
					k,
					isChosen( v ) ? clean( v ) : { none: true },
				] )
		);
	return { rates: map( values.rates ), scenarios: map( values.scenarios ) };
};

/**
 * «01 · General regime»: the official code with its plain description (0.2.8). The descriptions
 * come from the server (Admin\CodeLabels, official lists L8A, L9 and L10 of the AEAT).
 *
 * @param {Object} codes Codes from the REST API (with `labels`).
 * @param {string} group regimes|qualifications|exemptions.
 * @param {string} code  Code.
 * @return {string} Label.
 */
export const codeLabel = ( codes, group, code ) => {
	const text = codes?.labels?.[ group ]?.[ code ];
	return text ? code + ' · ' + text : code;
};

const choiceOf = ( value ) => {
	if ( value.exencion ) {
		return 'E:' + value.exencion;
	}
	return value.calificacion ? 'Q:' + value.calificacion : '';
};

const choiceLabel = ( codes, choice ) =>
	choice.startsWith( 'E:' )
		? codeLabel( codes, 'exemptions', choice.slice( 2 ) )
		: codeLabel( codes, 'qualifications', choice.slice( 2 ) );

function Row( {
	label,
	reviewed,
	value,
	codes,
	onChange,
	scenario = false,
	recommended = null,
	allowed = null,
	optional = false,
	problem = '',
} ) {
	const choice = choiceOf( value );
	const notValid = __( '(saved, not valid here)', 'factova' );
	// 0.2.8 (AUDITORIA-0.2.8-B B-B4): the codes the server admits for this row (Tax\Scenarios);
	// without tax only «not subject» (N1, N2) or an exemption make sense.
	const regimes = allowed?.regimes || codes.regimes;
	const exemptions = allowed?.exemptions || codes.exemptions;
	const qualifications =
		allowed?.qualifications ||
		( scenario
			? codes.qualifications.filter( ( c ) =>
					[ 'N1', 'N2' ].includes( c )
			  )
			: codes.qualifications );
	// An optional row left unused (OSS) is a valid choice: no nudge to the recommendation.
	const differs =
		!! recommended &&
		( ! optional || !! choice ) &&
		( recommended.clave_regimen !== value.clave_regimen ||
			recommended.choice !== choice );
	const apply = () => onChange( withRecommended( value, recommended ) );
	return (
		<tr>
			<th scope="row">
				{ label }
				{ ! reviewed && ( ! optional || !! problem ) && (
					<span className="factova-badge is-warning">
						{ ! problem && ! differs && !! recommended
							? __(
									'Not reviewed: press Save to confirm the recommended one',
									'factova'
							  )
							: __( 'Not reviewed', 'factova' ) }
					</span>
				) }
				{ !! problem && (
					<span className="factova-column-help factova-problem">
						{ problem }
					</span>
				) }
				<span className="factova-recommended">
					{ recommended
						? sprintf(
								/* translators: 1: regime key with its description, 2: qualification or exemption with its description. */
								__( 'Recommended: %1$s + %2$s', 'factova' ),
								codeLabel(
									codes,
									'regimes',
									recommended.clave_regimen
								),
								choiceLabel( codes, recommended.choice )
						  )
						: scenario &&
						  __(
								'No recommendation: it depends on why the sale has no VAT. Ask your adviser.',
								'factova'
						  ) }
				</span>
				{ differs && (
					<Button variant="link" onClick={ apply }>
						{ __( 'Use the recommended one', 'factova' ) }
					</Button>
				) }
			</th>
			<td>
				<SelectControl
					__nextHasNoMarginBottom
					label={ __( 'Regime key', 'factova' ) }
					hideLabelFromVision
					value={ value.clave_regimen }
					options={ [
						...( value.clave_regimen &&
						! regimes.includes( value.clave_regimen )
							? [
									{
										value: value.clave_regimen,
										label:
											codeLabel(
												codes,
												'regimes',
												value.clave_regimen
											) +
											' ' +
											notValid,
									},
							  ]
							: [] ),
						...regimes.map( ( c ) => ( {
							value: c,
							label: codeLabel( codes, 'regimes', c ),
						} ) ),
					] }
					onChange={ ( v ) =>
						onChange( { ...value, clave_regimen: v } )
					}
				/>
			</td>
			<td>
				<SelectControl
					__nextHasNoMarginBottom
					label={ __( 'Qualification or exemption', 'factova' ) }
					hideLabelFromVision
					value={ choice }
					options={ [
						...( optional
							? [
									{
										value: '',
										label: __(
											'— Not used: hold these orders —',
											'factova'
										),
									},
							  ]
							: [] ),
						...( choice &&
						! [
							...qualifications.map( ( c ) => 'Q:' + c ),
							...exemptions.map( ( c ) => 'E:' + c ),
						].includes( choice )
							? [
									{
										value: choice,
										label:
											choiceLabel( codes, choice ) +
											' ' +
											notValid,
									},
							  ]
							: [] ),
						...( scenario && ! optional && ! choice
							? [
									{
										value: '',
										label: __( '— Choose —', 'factova' ),
									},
							  ]
							: [] ),
						...qualifications.map( ( c ) => ( {
							value: 'Q:' + c,
							label: codeLabel( codes, 'qualifications', c ),
						} ) ),
						...exemptions.map( ( c ) => ( {
							value: 'E:' + c,
							label: codeLabel( codes, 'exemptions', c ),
						} ) ),
					] }
					onChange={ ( v ) =>
						onChange( {
							...value,
							calificacion: v.startsWith( 'Q:' )
								? v.slice( 2 )
								: '',
							exencion: v.startsWith( 'E:' ) ? v.slice( 2 ) : '',
						} )
					}
				/>
			</td>
		</tr>
	);
}

export default function MappingEditor( { mapping, codes, values, onChange } ) {
	return (
		<>
			<table className="widefat factova-table factova-mapping">
				<caption>
					{ __(
						'Tax mapping (review it with your adviser)',
						'factova'
					) }
				</caption>
				<thead>
					<tr>
						<th scope="col">
							{ __( 'Rate or scenario', 'factova' ) }
						</th>
						<th scope="col">
							{ __( 'Regime key', 'factova' ) }
							<span className="factova-column-help">
								{ __(
									'The VAT regime of the sale. Almost every shop uses 01 (general regime); 02 for exports; 18 for sales to retailers under the equivalence surcharge.',
									'factova'
								) }
							</span>
						</th>
						<th scope="col">
							{ __( 'Qualification or exemption', 'factova' ) }
							<span className="factova-column-help">
								{ __(
									'Whether the sale carries VAT. With VAT: S1 (S2 if the customer pays it, reverse charge). Without VAT, the reason: exempt (E1-E6, with its article of the VAT law) or not subject (N1, N2).',
									'factova'
								) }
							</span>
						</th>
					</tr>
				</thead>
				<tbody>
					{ mapping.rates.map( ( rate ) => (
						<Row
							key={ rate.id }
							label={ sprintf(
								/* translators: 1: rate name, 2: percentage, 3: country. */
								__( '%1$s (%2$s %%, %3$s)', 'factova' ),
								rate.name,
								Number( rate.rate ),
								rate.country || '*'
							) }
							reviewed={ rate.reviewed }
							value={ values.rates[ rate.id ] }
							codes={ codes }
							recommended={ rate.recommended || null }
							allowed={ {
								regimes: codes.regimes,
								qualifications: codes.qualifications,
								exemptions: codes.exemptions,
							} }
							problem={ rate.problem || '' }
							onChange={ ( v ) =>
								onChange( {
									...values,
									rates: { ...values.rates, [ rate.id ]: v },
								} )
							}
						/>
					) ) }
					{ mapping.scenarios.map( ( scenario ) => (
						<Row
							key={ scenario.id }
							scenario
							label={ scenarioLabel( scenario.id ) }
							reviewed={ scenario.reviewed }
							value={ values.scenarios[ scenario.id ] }
							codes={ codes }
							recommended={ scenario.recommended || null }
							allowed={ scenario.allowed || null }
							optional={ !! scenario.optional }
							problem={ scenario.problem || '' }
							onChange={ ( v ) =>
								onChange( {
									...values,
									scenarios: {
										...values.scenarios,
										[ scenario.id ]: v,
									},
								} )
							}
						/>
					) ) }
				</tbody>
				<tfoot>
					<tr>
						<td colSpan="3" className="description">
							{ __(
								'Sales without tax (0 %) need a reason: an exemption (E1: art. 20 of the VAT law, for example education or health; E2: exports; E5: intra-Community supplies of goods…) or «not subject» (N1: art. 7 and 14 of the VAT law; N2: located outside Spain, for example services to a business of another EU country). S1 and S2 are only for sales with VAT. Choose them with your adviser.',
								'factova'
							) }
						</td>
					</tr>
				</tfoot>
			</table>
			<p className="description">
				{ __(
					'If in doubt, show this table to your adviser: these are the official codes of the AEAT (the same as in the SII). «Recommended» is what a usual shop uses; it is never applied for you.',
					'factova'
				) }
			</p>
		</>
	);
}
