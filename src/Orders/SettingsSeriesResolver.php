<?php
/**
 * Lite series resolver.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

use Factova\Core\Settings;
use Factova\Fiscal\Codes\InvoiceType;
use Factova\Issuing\IssuerProfile;
use Factova\Issuing\SeriesRef;

defined( 'ABSPATH' ) || exit;

/**
 * One series per kind, with the prefix and format from the settings (approved change: configurable
 * series in the Lite). Corrective invoices go in their own series (ARCHITECTURE § 4.3).
 *
 * @since 0.3.0
 */
final class SettingsSeriesResolver implements SeriesResolverInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @param InvoiceType    $type   Type.
	 * @param IssuerProfile  $issuer Issuer.
	 * @param \WC_Order|null $order  Order.
	 */
	public function for_type( InvoiceType $type, IssuerProfile $issuer, ?\WC_Order $order = null ): SeriesRef {
		$kind = match ( true ) {
			InvoiceType::F2 === $type => SeriesRef::KIND_SIMPLIFIED,
			InvoiceType::R5 === $type => SeriesRef::KIND_RECTIFICATIVE_SIMPLIFIED,
			$type->is_rectificative() => SeriesRef::KIND_RECTIFICATIVE,
			default                   => SeriesRef::KIND_ORDINARY,
		};
		$series = (array) Settings::get( 'series' );
		$entry  = (array) ( $series[ $kind ] ?? Settings::defaults()['series'][ $kind ] );
		return new SeriesRef( (string) $entry[0], $kind, (string) $entry[1] );
	}
}
