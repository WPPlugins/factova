<?php
/**
 * Plain descriptions of the official codes of the tax mapping.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * 0.2.8 (petición de Alvaro, «interfaz intuitiva»): the regime keys, qualifications and exemptions
 * of the tax mapping are shown with their meaning, not as bare codes. The texts follow the official
 * lists of the AEAT (DsRegistroVeriFactu.xlsx, sheet «6) Listas»: L8A ClaveRegimen for IVA, L9
 * CalificacionOperacion and L10 OperacionExenta; the same as in the SII), shortened in plain words.
 * Only the codes admitted for IVA are listed (RegimeKey::for_iva(), Exemption::for_iva()).
 *
 * @since 0.2.8
 */
final class CodeLabels {

	/**
	 * Labels by code.
	 *
	 * @return array{regimes: array<int|string, string>, qualifications: array<string, string>, exemptions: array<string, string>}
	 */
	public static function all(): array {
		return array(
			'regimes'        => array(
				'01' => __( 'General regime', 'factova' ),
				'02' => _x( 'Export', 'regime key', 'factova' ),
				'03' => __( 'Second-hand goods, works of art, antiques and collectors\' items (REBU)', 'factova' ),
				'04' => __( 'Investment gold', 'factova' ),
				'05' => __( 'Travel agencies', 'factova' ),
				'06' => __( 'Group of entities in VAT (advanced level)', 'factova' ),
				'07' => __( 'Cash accounting (criterio de caja)', 'factova' ),
				'08' => __( 'Operations subject to IPSI or IGIC', 'factova' ),
				'09' => __( 'Travel agencies acting as intermediaries (D.A. 4ª RD 1619/2012)', 'factova' ),
				'10' => __( 'Collection of fees on behalf of third parties (associations, professional bodies)', 'factova' ),
				'11' => __( 'Rental of business premises', 'factova' ),
				'14' => __( 'VAT pending accrual: works certifications for a Public Administration', 'factova' ),
				'15' => __( 'VAT pending accrual: successive supplies', 'factova' ),
				'17' => __( 'OSS or IOSS regimes', 'factova' ),
				'18' => __( 'Equivalence surcharge', 'factova' ),
				'19' => __( 'Agriculture, livestock and fishing (REAGYP)', 'factova' ),
				'20' => __( 'Simplified regime', 'factova' ),
			),
			'qualifications' => array(
				'S1' => __( 'Subject and not exempt (carries VAT)', 'factova' ),
				'S2' => __( 'Subject and not exempt, reverse charge (the customer pays the VAT)', 'factova' ),
				'N1' => __( 'Not subject (arts. 7, 14 and others of the VAT law)', 'factova' ),
				'N2' => __( 'Not subject by place-of-supply rules', 'factova' ),
			),
			'exemptions'     => array(
				'E1' => __( 'Exempt, art. 20 of the VAT law (e.g. education, health)', 'factova' ),
				'E2' => __( 'Exempt, art. 21: export', 'factova' ),
				'E3' => __( 'Exempt, art. 22: treated as export', 'factova' ),
				'E4' => __( 'Exempt, arts. 23 and 24: customs regimes', 'factova' ),
				'E5' => __( 'Exempt, art. 25: intra-Community supply', 'factova' ),
				'E6' => __( 'Exempt for other reasons', 'factova' ),
			),
		);
	}
}
