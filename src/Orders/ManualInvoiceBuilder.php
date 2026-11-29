<?php
/**
 * Manual invoices, not linked to an order.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

use Factova\Core\Settings;
use Factova\Fiscal\Codes\InvoiceType;
use Factova\Fiscal\Environment;
use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Money;
use Factova\Fiscal\Rate;
use Factova\Fiscal\Records\BreakdownLine;
use Factova\Fiscal\Records\Party;
use Factova\Fiscal\Rules\InvoiceTypeResolver;
use Factova\Fiscal\TaxId\Validator;
use Factova\Issuing\InvoiceDraft;
use Factova\Issuing\IssuerProfile;
use Factova\Issuing\SeriesRef;
use Factova\Tax\MappingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 4.2: lines with description, quantity, unit price (without tax) and a WooCommerce
 * tax rate with a reviewed mapping (or a tax-free scenario); optional recipient; F1 or F2 with the
 * same limits as orders; manual series (`M{YYYY}-{NUM:6}` by default). One at a time in the Lite.
 *
 * @since 0.4.0
 */
final class ManualInvoiceBuilder {

	/**
	 * Constructor.
	 *
	 * @param MappingRepository $mapping Mapping.
	 */
	public function __construct( private MappingRepository $mapping ) {
	}

	/**
	 * Builds the draft.
	 *
	 * @param IssuerProfile                                                                                                 $issuer      Obligado.
	 * @param list<array{description: string, quantity: int|float, unit_cents: int, rate_id?: int|null, scenario?: string}> $lines       Lines.
	 * @param array{name: string, tax_id: string, country: string}|null                                                     $recipient   Recipient.
	 * @param string                                                                                                        $description DescripcionOperacion.
	 * @param int                                                                                                           $user_id     Who.
	 * @return InvoiceDraft|HoldReason
	 */
	public function build( IssuerProfile $issuer, array $lines, ?array $recipient, string $description, int $user_id = 0 ): InvoiceDraft|HoldReason {
		$groups = array();
		$items  = array();
		foreach ( $lines as $line ) {
			$rate_id        = isset( $line['rate_id'] ) ? (int) $line['rate_id'] : null;
			$key            = null === $rate_id ? 'scenario:' . (string) ( $line['scenario'] ?? MappingRepository::SCENARIO_NO_TAX ) : 'rate:' . $rate_id;
			$amount         = (int) round( (float) $line['quantity'] * (int) $line['unit_cents'] );
			$groups[ $key ] = array(
				'rate_id'  => $rate_id,
				'scenario' => $line['scenario'] ?? MappingRepository::SCENARIO_NO_TAX,
				'base'     => ( $groups[ $key ]['base'] ?? 0 ) + $amount,
			);
			$items[]        = array(
				'type'     => 'manual',
				'name'     => (string) $line['description'],
				'quantity' => $line['quantity'],
				'total'    => $amount,
				'tax'      => 0,
			);
		}

		$breakdown = array();
		$total     = Money::zero();
		try {
			foreach ( $groups as $group ) {
				$mapping = null === $group['rate_id'] ? $this->mapping->for_scenario( (string) $group['scenario'] ) : $this->mapping->for_rate( $group['rate_id'] );
				if ( null === $mapping || ! $mapping->is_reviewed() || ( null === $group['rate_id'] && ( $mapping->is_taxed() || ! \Factova\Tax\Scenarios::admits( (string) $group['scenario'], $mapping ) ) ) || ( null !== $group['rate_id'] && ! \Factova\Tax\Scenarios::admits( null, $mapping ) ) ) {
					return new HoldReason( HoldReason::TAX_MAPPING_MISSING, null === $group['rate_id'] ? (string) $group['scenario'] : 'rate ' . $group['rate_id'] );
				}
				$base = Money::of_cents( $group['base'] );
				if ( $mapping->is_taxed() && null !== $group['rate_id'] ) {
					$rate_row = \WC_Tax::_get_tax_rate( (int) $group['rate_id'] );
					$rate     = Rate::from_decimal( number_format( (float) ( $rate_row['tax_rate'] ?? 0 ), 2, '.', '' ) );
					$quota    = $base->apply_rate( $rate );
					$line     = new BreakdownLine( $mapping->tax, $mapping->regime, $mapping->qualification, null, $rate, $base, $quota );
				} else {
					$line = new BreakdownLine( $mapping->tax, $mapping->regime, $mapping->qualification, $mapping->exemption, null, $base );
				}
				$breakdown[] = $line;
				$total       = $total->plus( $line->base )->plus( $line->total_quota() );
			}

			$party = null;
			if ( null !== $recipient && '' !== trim( (string) $recipient['tax_id'] ) ) {
				$result = ( new Validator() )->validate( (string) $recipient['tax_id'], (string) ( $recipient['country'] ?? 'ES' ) );
				if ( ! $result->is_valid() ) {
					return new HoldReason( HoldReason::TAX_ID_INVALID, $result->reason );
				}
				$party = new Party( (string) $recipient['name'], $result->nif(), $result->other_id() );
			}
		} catch ( FiscalException $e ) {
			return new HoldReason( HoldReason::RECORD_RULES, $e->reason() );
		}

		$decision = ( new InvoiceTypeResolver() )->resolve( null !== $party, null !== $party, $total, Settings::get( 'retail' ) === true );
		if ( $decision->is_hold() || null === $decision->type ) {
			return new HoldReason( (string) $decision->hold_reason );
		}
		$series = (array) ( (array) Settings::get( 'series' ) )['manual'];

		return new InvoiceDraft(
			issuer: $issuer,
			environment: Environment::tryFrom( (string) Settings::get( 'environment' ) ) ?? Environment::TEST,
			series: new SeriesRef( (string) $series[0], SeriesRef::KIND_MANUAL, (string) $series[1] ),
			type: $decision->type,
			description: $description,
			breakdown: $breakdown,
			recipients: InvoiceType::F1 === $decision->type && null !== $party ? array( $party ) : array(),
			source: 'manual',
			line_items: $items,
			external_ref: 'manual',
			created_by: $user_id
		);
	}
}
