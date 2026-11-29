<?php
/**
 * Builds the invoice draft of an order.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

use Factova\Checkout\TaxIdReader;
use Factova\Checkout\Vies;
use Factova\Core\Settings;
use Factova\Fiscal\Codes\InvoiceType;
use Factova\Fiscal\Environment;
use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Format;
use Factova\Fiscal\Money;
use Factova\Fiscal\Rate;
use Factova\Fiscal\Records\BreakdownLine;
use Factova\Fiscal\Records\Party;
use Factova\Fiscal\Rules\InvoiceTypeResolver;
use Factova\Fiscal\TaxId\TaxIdResult;
use Factova\Fiscal\TaxId\Validator;
use Factova\Issuing\InvoiceDraft;
use Factova\Tax\EquivalenceSurcharge;
use Factova\Tax\MappingRepository;
use Factova\Tax\TaxMapping;

defined( 'ABSPATH' ) || exit;

/**
 * From a WC_Order to an InvoiceDraft, or to a HoldReason (ARCHITECTURE § 4.1, § 4.2, § 4.5, § 4.6):
 *
 * - only EUR orders;
 * - every taxed line grouped by its WooCommerce IVA rate (and its paired surcharge rate); untaxed
 *   lines by scenario (export, intra-EU B2B, other);
 * - bases from the line totals, quotas from the order tax items (`WC_Order_Item_Tax`), so the
 *   amounts are exactly the ones WooCommerce charged;
 * - every group needs a **reviewed** mapping; quotas must match base × rate within one cent per line
 *   (WooCommerce rounds per line) and the sum must match the order total within the same tolerance;
 * - F1, F2 or hold with InvoiceTypeResolver.
 *
 * Input filters (`factova_operation_description`, `factova_recipient_data`, `factova_series_for_invoice`,
 * `factova_tax_mapping_for_rate`) act here, on the draft, before the validator (ARCHITECTURE D6).
 *
 * @since 0.3.0
 */
final class DraftBuilder {

	/**
	 * Neutral meta with the issuer id an order is bound to (any extension may write it).
	 */
	public const ISSUER_META = '_factova_issuer';

	/**
	 * Neutral meta with the issuer an extension routed an order to **without** binding it (Lite
	 * 0.2.1, DECISIONES «P-1»): e.g. an extension that cannot issue for an issuer holds the order and writes
	 * this one instead of ISSUER_META. The Lite treats it like ISSUER_META (never invoiced with
	 * another NIF on its own) until the merchant releases the order to the main NIF.
	 */
	public const HELD_ISSUER_META = '_factova_issuer_held';

	/**
	 * Neutral meta written when the merchant released an order to the main NIF with an express
	 * confirmation (Pending, Lite 0.2.1). Extensions that route orders must route it to the main NIF.
	 */
	public const RELEASED_META = '_factova_issuer_released';

	/**
	 * EU member states (ISO codes) other than Spain; GR is EL in VAT numbers.
	 */
	public const EU = array( 'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK' );

	/**
	 * Constructor.
	 *
	 * @param MappingRepository       $mapping Mapping.
	 * @param IssuerResolverInterface $issuers Issuer resolver.
	 * @param SeriesResolverInterface $series  Series resolver.
	 * @param TaxIdReader             $reader  Tax data reader.
	 */
	public function __construct(
		private MappingRepository $mapping,
		private IssuerResolverInterface $issuers,
		private SeriesResolverInterface $series,
		private TaxIdReader $reader
	) {
	}

	/**
	 * Issuer frozen on an order: the neutral `_factova_issuer` (AUDITORIA-FINAL F-8: the only meta the
	 * Lite reads; an extension that routes orders to another obligado writes this one) or, when
	 * there is none, the issuer the order is held for (`_factova_issuer_held`, Lite 0.2.1).
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function frozen_issuer( \WC_Order $order ): ?int {
		$id = (int) $order->get_meta( self::ISSUER_META );
		if ( $id <= 0 ) {
			$id = (int) $order->get_meta( self::HELD_ISSUER_META );
		}
		return $id > 0 ? $id : null;
	}

	/**
	 * Builds the draft.
	 *
	 * @param \WC_Order $order Order.
	 * @return InvoiceDraft|HoldReason
	 */
	public function build( \WC_Order $order ): InvoiceDraft|HoldReason {
		if ( 'EUR' !== $order->get_currency() ) {
			return new HoldReason( HoldReason::CURRENCY, $order->get_currency() );
		}
		$issuer = $this->issuers->for_order( $order );
		if ( $issuer instanceof HoldReason ) {
			return $issuer;
		}
		if ( null === $issuer ) {
			return new HoldReason( HoldReason::NO_ISSUER );
		}
		// Frozen issuer (DECISIONES «P0-P2»): an order routed to another obligado is never
		// invoiced with a different NIF, e.g. after deactivating an extension.
		$frozen = self::frozen_issuer( $order );
		if ( null !== $frozen && $frozen !== $issuer->id ) {
			return new HoldReason( HoldReason::ISSUER_UNAVAILABLE, 'frozen issuer ' . $frozen . ', resolver gave ' . $issuer->id );
		}

		// Recipient data.
		$data      = $this->reader->read( $order );
		$country   = '' === $data['country'] ? 'ES' : $data['country'];
		$tax_id    = '' === $data['tax_id'] ? null : ( new Validator() )->validate( $data['tax_id'], $country );
		$has_tax   = null !== $tax_id && $tax_id->is_valid();
		$is_eu_b2b = $has_tax && TaxIdResult::KIND_EU_VAT === $tax_id->kind && in_array( $country, self::EU, true );
		// 0.2.8 (PRUEBAS-PREPORTAL G-1, DECISIONES 19-11-2026): an intra-Community supply (E5) needs
		// the EU VAT number confirmed as valid, by VIES (checkout) or by the merchant with an express
		// confirmation in Pending (`_factova_vies` with source `manual`). Without it a sale without VAT
		// to an EU business is held, never declared exempt under another article. AUDITORIA-0.2.8-B
		// B-M2: the confirmation counts only for the number that was checked.
		$exempt_eu = $is_eu_b2b && self::vies_confirms( $order, $tax_id, $country );

		// Breakdown.
		$groups = $this->group_lines( $order, $country, $exempt_eu, $is_eu_b2b, \Factova\Tax\ExportTerritories::goods_destination( $order ) );
		if ( $groups instanceof HoldReason ) {
			return $groups;
		}
		$breakdown = array();
		$rate_ids  = array();
		$total     = Money::zero();
		$lines     = 0;
		foreach ( $groups as $group ) {
			$line = $this->line_for_group( $group, $order );
			if ( $line instanceof HoldReason ) {
				return $line;
			}
			$breakdown[] = $line;
			$rate_ids[]  = $group['rate_id'];
			$total       = $total->plus( $line->base )->plus( $line->total_quota() );
			$lines      += $group['items'];
		}
		if ( ! $breakdown ) {
			return new HoldReason( HoldReason::TOTALS_MISMATCH, 'empty order' );
		}
		if ( count( $breakdown ) > 12 ) {
			return new HoldReason( HoldReason::RECORD_RULES, 'more than 12 tax lines' );
		}
		$order_total = self::cents( $order->get_total() );
		if ( abs( $order_total - $total->cents() ) > max( 1, $lines ) ) {
			return new HoldReason( HoldReason::TOTALS_MISMATCH, sprintf( 'order %s, breakdown %s', Format::amount( Money::of_cents( $order_total ) ), Format::amount( $total ) ) );
		}

		// Invoice type.
		$re       = 'yes' === (string) $order->get_meta( EquivalenceSurcharge::ORDER_META );
		$retail   = true === Settings::get( 'retail' );
		$decision = ( new InvoiceTypeResolver() )->resolve( $has_tax, $data['wants_invoice'], $total, $retail, $re, $exempt_eu );
		if ( $decision->is_hold() || null === $decision->type ) {
			return new HoldReason( (string) $decision->hold_reason, '' );
		}
		$type = $decision->type;

		// Recipient (F1).
		$recipients = array();
		if ( InvoiceType::F1 === $type && null !== $tax_id ) {
			$recipient = $this->recipient( $order, $tax_id );
			if ( $recipient instanceof HoldReason ) {
				return $recipient;
			}
			$recipients[] = $recipient;
		}

		$tz          = $issuer->tz();
		$paid        = $order->get_date_paid() ?? $order->get_date_created();
		$operation   = null === $paid ? null : ( new \DateTimeImmutable( '@' . $paid->getTimestamp() ) )->setTimezone( $tz );
		$description = (string) Settings::get( 'description' );
		$environment = Environment::tryFrom( (string) Settings::get( 'environment' ) ) ?? Environment::TEST;

		$draft = new InvoiceDraft(
			issuer: $issuer,
			environment: $environment,
			series: $this->series->for_type( $type, $issuer, $order ),
			type: $type,
			description: $description,
			breakdown: $breakdown,
			recipients: $recipients,
			source: 'order',
			line_items: $this->line_items( $order ),
			order_id: $order->get_id(),
			is_order_original: true,
			operation_date: $operation,
			external_ref: (string) $order->get_order_number(),
			wc_rate_ids: $rate_ids,
			created_by: get_current_user_id(),
			recipient_address: $recipients ? self::billing_address( $order ) : array()
		);

		/**
		 * Filters the operation description (DescripcionOperacion, max. 500 characters). Input data:
		 * the validator runs after it and the record cannot be changed later.
		 *
		 * @since 0.3.0
		 *
		 * @param string       $description Description.
		 * @param InvoiceDraft $draft       Draft (read-only).
		 */
		$filtered = apply_filters( 'factova_operation_description', $description, $draft );
		if ( is_string( $filtered ) && '' !== Format::text( $filtered, 500 ) && $description !== $filtered ) {
			$draft = self::with_description( $draft, $filtered );
		}

		/**
		 * Filters the series of an invoice. Only an existing series of the same kind is accepted.
		 *
		 * @since 0.3.0
		 *
		 * @param \Factova\Issuing\SeriesRef $series Series.
		 * @param InvoiceDraft               $draft  Draft.
		 */
		$series = apply_filters( 'factova_series_for_invoice', $draft->series, $draft );
		if ( $series instanceof \Factova\Issuing\SeriesRef && $series->kind === $draft->series->kind && \Factova\Issuing\SeriesPolicy::allowed( $series, (array) \Factova\Core\Settings::get( 'series' ) ) ) {
			$draft = self::with_series( $draft, $series );
		}

		return $draft;
	}

	/**
	 * Groups the order lines by tax rate or scenario.
	 *
	 * @param \WC_Order $order     Order.
	 * @param string    $country   Billing country.
	 * @param bool      $exempt_eu Whether it is an exempt intra-EU B2B supply.
	 * @param bool      $is_eu_b2b Whether the customer is a business of another EU country (0.2.8, G-1).
	 * @param string    $outside_vat Province of goods shipped to the Canary Islands, Ceuta or Melilla (0.2.8, C-1), or ''.
	 * @return array<string, array{rate_id: int|null, re_rate_id: int|null, scenario: string|null, base: int, items: int}>|HoldReason
	 */
	private function group_lines( \WC_Order $order, string $country, bool $exempt_eu, bool $is_eu_b2b = false, string $outside_vat = '' ): array|HoldReason {
		$re_pairs = EquivalenceSurcharge::rate_pairs();
		$groups   = array();
		// AUDITORIA-0.2.8-B B-A1: E5 (art. 25 LIVA) is for goods shipped to the EU business; services
		// and products without shipping go to their own scenario (N2 proposed, art. 69.Uno.1º LIVA).
		// Shipping and fees follow the goods when the order ships something (accessory to the supply).
		$ships_goods = $exempt_eu && self::ships_goods( $order );
		// AUDITORIA-PRESTASHOP-0.1.2 I-1/I-2: an intra-Community supply needs the goods transported to
		// another member state. E5 depends on where the goods go (shipping address), not on the country
		// of the EU VAT number.
		$goods_to = $exempt_eu ? self::goods_country( $order ) : '';
		foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product && ! $item instanceof \WC_Order_Item_Shipping && ! $item instanceof \WC_Order_Item_Fee ) {
				continue;
			}
			$base  = self::cents( $item->get_total() );
			$taxes = (array) ( $item->get_taxes()['total'] ?? array() );
			$iva   = null;
			$re    = null;
			foreach ( $taxes as $rate_id => $amount ) {
				if ( '' === (string) $amount ) {
					continue;
				}
				if ( isset( $re_pairs[ (int) $rate_id ] ) ) {
					$re = (int) $rate_id;
				} elseif ( null === $iva ) {
					$iva = (int) $rate_id;
				} else {
					return new HoldReason( HoldReason::TAX_MAPPING_MISSING, 'a line with two tax rates' );
				}
			}
			if ( null !== $re && ( null === $iva || $re_pairs[ $re ] !== $iva ) ) {
				return new HoldReason( HoldReason::TAX_MAPPING_MISSING, 'surcharge without its IVA rate' );
			}
			// 0.2.8 (PRUEBAS-PREPORTAL C-1): goods shipped to the Canary Islands, Ceuta or Melilla are an
			// export (art. 21 LIVA): Spanish VAT charged there means the tax rates of WooCommerce are wrong.
			// A 0 % rate for those provinces (the right set-up of WooCommerce) is no VAT at all.
			if ( '' !== $outside_vat && null !== $iva && null === $re && 0 === self::cents( (float) ( $taxes[ $iva ] ?? 0 ) ) ) {
				$iva = null;
			}
			if ( '' !== $outside_vat && null !== $iva ) {
				return new HoldReason( HoldReason::OUTSIDE_VAT_TAXED, $outside_vat );
			}
			// AUDITORIA-0.2.8-B RB-M1: for a customer outside Spain, a line with a WooCommerce rate of 0 %
			// (an «EU zero rate», whatever its name) is a sale without VAT: it goes through the scenarios
			// (VIES, goods or services, export), never through the mapping of that rate. Sales in Spain
			// keep the mapping of their 0 % rates (exemptions E1-E4/E6, N1, N2 or a real 0 % S1).
			if ( 'ES' !== $country && null !== $iva && null === $re && self::zero_rate( $iva ) ) {
				$iva = null;
			}

			if ( null === $iva ) {
				// G-1: a line without VAT for a customer of another EU country is an intra-Community
				// operation only with a confirmed EU VAT number; otherwise it is held (business without
				// the confirmation, or consumer: distance sales carry Spanish or, with OSS, destination
				// VAT). B-M1: a consumer sale goes on only when the merchant mapped its own scenario
				// «OSS consumer» (17 + N2), never through «Other sales without tax» (sales in Spain).
				$eu_consumer = false;
				if ( ! $exempt_eu && in_array( $country, self::EU, true ) ) {
					if ( $is_eu_b2b ) {
						return new HoldReason( HoldReason::EU_B2B_UNVERIFIED, $country );
					}
					$oss = $this->mapping->for_scenario( MappingRepository::SCENARIO_EU_CONSUMER_OSS );
					if ( ! $oss instanceof TaxMapping || ! $oss->is_reviewed() || ! \Factova\Tax\Scenarios::admits( MappingRepository::SCENARIO_EU_CONSUMER_OSS, $oss ) ) {
						return new HoldReason( HoldReason::EU_CONSUMER_NO_VAT, $country );
					}
					$eu_consumer = true;
				}
				if ( $exempt_eu ) {
					$goods = $item instanceof \WC_Order_Item_Product ? self::item_ships( $item ) : $ships_goods;
					if ( null === $goods ) {
						return new HoldReason( HoldReason::EU_B2B_SUPPLY_UNKNOWN, (string) $item->get_name() );
					}
					if ( ! $goods ) {
						// Services (N2) do not depend on where anything is shipped.
						$scenario = MappingRepository::SCENARIO_INTRA_EU_B2B_SERVICES;
					} elseif ( '' !== $outside_vat ) {
						// Canary Islands, Ceuta or Melilla: an export (art. 21 LIVA), as for any customer.
						$scenario = MappingRepository::SCENARIO_EXPORT;
					} elseif ( in_array( $goods_to, self::EU, true ) ) {
						$scenario = MappingRepository::SCENARIO_INTRA_EU_B2B;
					} elseif ( 'ES' === $goods_to ) {
						// Delivered in Spain (peninsula or Balearic Islands): no transport to another member
						// state, so no exemption; the sale carries Spanish VAT.
						return new HoldReason( HoldReason::EU_B2B_GOODS_IN_SPAIN, $goods_to );
					} else {
						$scenario = MappingRepository::SCENARIO_EXPORT;
					}
				} elseif ( $eu_consumer ) {
					$scenario = MappingRepository::SCENARIO_EU_CONSUMER_OSS;
				} else {
					$scenario = ( '' !== $outside_vat || ( 'ES' !== $country && ! in_array( $country, self::EU, true ) ) ) ? MappingRepository::SCENARIO_EXPORT : MappingRepository::SCENARIO_NO_TAX;
				}
				$key = 'scenario:' . $scenario;
			} else {
				$scenario = null;
				$key      = 'rate:' . $iva . ':' . (int) $re;
			}
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'rate_id'    => $iva,
					're_rate_id' => $re,
					'scenario'   => $scenario,
					'base'       => 0,
					'items'      => 0,
				);
			}
			$groups[ $key ]['base']  += $base;
			$groups[ $key ]['items'] += 1;
		}
		return $groups;
	}

	/**
	 * Whether a product line is goods that are shipped (0.2.8, B-A1): `needs_shipping()` of its
	 * product; null when the product no longer exists (Factova cannot tell goods from a service).
	 *
	 * @param \WC_Order_Item_Product $item Line.
	 */
	private static function item_ships( \WC_Order_Item_Product $item ): ?bool {
		$product = $item->get_product();
		return $product instanceof \WC_Product ? $product->needs_shipping() : null;
	}

	/**
	 * Country the goods are delivered to: the shipping address, or the billing address when the order
	 * has none (as `ExportTerritories::goods_destination()`).
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function goods_country( \WC_Order $order ): string {
		$country = (string) $order->get_shipping_country();
		if ( '' === $country ) {
			$country = (string) $order->get_billing_country();
		}
		return strtoupper( $country );
	}

	/**
	 * Whether the order ships goods (some product line needs shipping).
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function ships_goods( \WC_Order $order ): bool {
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( $item instanceof \WC_Order_Item_Product && true === self::item_ships( $item ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the EU VAT number of the order is confirmed as valid (AUDITORIA-0.2.8-B B-M2): a VIES
	 * result `valid` for **the same number** the order has now. The checkout and the confirmation in
	 * Pending store the number they checked (`number`). A result without it (checkout of an earlier
	 * build) does not count (I-B3).
	 *
	 * @param \WC_Order        $order   Order.
	 * @param TaxIdResult|null $tax_id  Validated tax id of the order.
	 * @param string           $country Billing country.
	 */
	public static function vies_confirms( \WC_Order $order, ?TaxIdResult $tax_id, string $country ): bool {
		$vies = $order->get_meta( Vies::META );
		if ( null === $tax_id || ! is_array( $vies ) || Vies::VALID !== ( $vies['status'] ?? '' ) ) {
			return false;
		}
		// AUDITORIA-0.2.8-B I-B3: a result without the number (checkout of an earlier build) is not enough,
		// not even with the tax id meta of that checkout (it can be edited without a new check): the order
		// is held and the shop confirms the number in Pending with one click.
		$checked = (string) ( $vies['number'] ?? '' );
		return '' !== $checked && ( new Validator() )->validate( $checked, $country )->normalized === $tax_id->normalized;
	}

	/**
	 * Billing address of the order, for the recipient block of a complete invoice (0.2.8,
	 * RD 1619/2012 art. 6.1.e). Frozen with the invoice (`factova_invoices.recipient_address`).
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string, string>
	 */
	public static function billing_address( \WC_Order $order ): array {
		$country  = (string) $order->get_billing_country();
		$state    = (string) $order->get_billing_state();
		$province = $state;
		if ( '' !== $state && '' !== $country && function_exists( 'WC' ) ) {
			$states   = WC()->countries->get_states( $country );
			$province = is_array( $states ) && isset( $states[ $state ] ) ? html_entity_decode( (string) $states[ $state ], ENT_QUOTES, 'UTF-8' ) : $state;
		}
		$address = \Factova\Setup\IssuerAddress::normalize(
			array(
				'line1'    => (string) $order->get_billing_address_1(),
				'line2'    => (string) $order->get_billing_address_2(),
				'postcode' => (string) $order->get_billing_postcode(),
				'city'     => (string) $order->get_billing_city(),
				'province' => $province,
			)
		);
		if ( '' === implode( '', $address ) ) {
			return array();
		}
		return $address + array( 'country' => strtoupper( substr( sanitize_key( $country ), 0, 2 ) ) );
	}

	/**
	 * DetalleDesglose of a group.
	 *
	 * @param array{rate_id: int|null, re_rate_id: int|null, scenario: string|null, base: int, items: int} $group Group.
	 * @param \WC_Order                                                                                    $order Order.
	 */
	private function line_for_group( array $group, \WC_Order $order ): BreakdownLine|HoldReason {
		$mapping = null === $group['rate_id'] ? $this->mapping->for_scenario( (string) $group['scenario'] ) : $this->mapping->for_rate( $group['rate_id'] );

		/**
		 * Filters the fiscal mapping of a tax rate. Must return a reviewed TaxMapping; null holds the order.
		 *
		 * @since 0.3.0
		 *
		 * @param TaxMapping|null $mapping Mapping.
		 * @param int             $rate_id Rate id (0 for tax-free scenarios).
		 * @param \WC_Order       $order   Order.
		 */
		$mapping = apply_filters( 'factova_tax_mapping_for_rate', $mapping, (int) $group['rate_id'], $order );
		if ( ! $mapping instanceof TaxMapping || ! $mapping->is_reviewed() ) {
			return new HoldReason( HoldReason::TAX_MAPPING_MISSING, null === $group['rate_id'] ? (string) $group['scenario'] : 'rate ' . $group['rate_id'] );
		}
		// 0.2.8 (PRUEBAS-PREPORTAL F-3): a sale without tax mapped as taxed (S1/S2) would be rejected by
		// the AEAT; it is held with the scenario to review (exempt E1-E6 or not subject N1/N2).
		if ( null === $group['rate_id'] && $mapping->is_taxed() ) {
			return new HoldReason( HoldReason::TAX_MAPPING_MISSING, (string) $group['scenario'] );
		}
		// AUDITORIA-0.2.8-B (B-A1, B-M1): a mapping saved before the rules of its scenario (for example
		// «Other sales without tax» as 17 + N2, or E5 outside the goods to EU businesses) is reviewed again.
		if ( null === $group['rate_id'] && ! \Factova\Tax\Scenarios::admits( (string) $group['scenario'], $mapping ) ) {
			return new HoldReason( HoldReason::TAX_MAPPING_MISSING, (string) $group['scenario'] );
		}
		// RB-M1: a tax rate saved as E2 or E5 (or any code the rates no longer admit) is reviewed again.
		if ( null !== $group['rate_id'] && ! \Factova\Tax\Scenarios::admits( null, $mapping ) ) {
			return new HoldReason( HoldReason::TAX_MAPPING_MISSING, HoldReason::RATE_NOT_ADMITTED . (int) $group['rate_id'] );
		}

		$base       = Money::of_cents( $group['base'] );
		$tolerance  = max( 1, $group['items'] );
		$quota_c    = null === $group['rate_id'] ? 0 : self::tax_total( $order, $group['rate_id'] );
		$re_quota_c = null === $group['re_rate_id'] ? null : self::tax_total( $order, $group['re_rate_id'] );

		try {
			if ( ! $mapping->is_taxed() ) {
				if ( 0 !== $quota_c || null !== $re_quota_c ) {
					return new HoldReason( HoldReason::QUOTA_MISMATCH, 'tax charged on an exempt or not subject line' );
				}
				return new BreakdownLine( $mapping->tax, $mapping->regime, $mapping->qualification, $mapping->exemption, null, $base );
			}

			$rate  = self::rate( (int) $group['rate_id'] );
			$quota = Money::of_cents( $quota_c );
			if ( abs( $base->apply_rate( $rate )->cents() - $quota_c ) > $tolerance ) {
				return new HoldReason( HoldReason::QUOTA_MISMATCH, sprintf( 'rate %s: base %s, tax %s', Format::rate( $rate ), Format::amount( $base ), Format::amount( $quota ) ) );
			}
			$re_rate  = null;
			$re_quota = null;
			if ( null !== $re_quota_c ) {
				$re_rate  = self::rate( (int) $group['re_rate_id'] );
				$re_quota = Money::of_cents( $re_quota_c );
				if ( abs( $base->apply_rate( $re_rate )->cents() - $re_quota_c ) > $tolerance ) {
					return new HoldReason( HoldReason::QUOTA_MISMATCH, 'surcharge ' . Format::rate( $re_rate ) );
				}
			}
			return new BreakdownLine( $mapping->tax, $mapping->regime, $mapping->qualification, null, $rate, $base, $quota, $re_rate, $re_quota );
		} catch ( FiscalException $e ) {
			return new HoldReason( HoldReason::RECORD_RULES, $e->reason() );
		}
	}

	/**
	 * Recipient party.
	 *
	 * @param \WC_Order   $order  Order.
	 * @param TaxIdResult $tax_id Validated tax id.
	 */
	private function recipient( \WC_Order $order, TaxIdResult $tax_id ): Party|HoldReason {
		$name = trim( (string) $order->get_billing_company() );
		if ( '' === $name ) {
			$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}

		/**
		 * Filters the recipient name format. The tax id cannot be changed here: it always comes from
		 * the data captured and validated at checkout.
		 *
		 * @since 0.3.0
		 *
		 * @param string    $name  Name or company name.
		 * @param \WC_Order $order Order.
		 */
		$filtered = apply_filters( 'factova_recipient_data', $name, $order );
		if ( is_string( $filtered ) && '' !== trim( $filtered ) ) {
			$name = $filtered;
		}
		try {
			return new Party( '' === $name ? $tax_id->normalized : $name, $tax_id->nif(), $tax_id->other_id() );
		} catch ( FiscalException $e ) {
			return new HoldReason( HoldReason::TAX_ID_INVALID, $e->reason() );
		}
	}

	/**
	 * Lines for the PDF.
	 *
	 * @param \WC_Order $order Order.
	 * @return list<array<string, mixed>>
	 */
	private function line_items( \WC_Order $order ): array {
		$out = array();
		foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product && ! $item instanceof \WC_Order_Item_Shipping && ! $item instanceof \WC_Order_Item_Fee ) {
				continue;
			}
			$out[] = array(
				'type'     => $item->get_type(),
				'name'     => $item->get_name(),
				'quantity' => $item instanceof \WC_Order_Item_Product ? $item->get_quantity() : 1,
				'total'    => self::cents( $item->get_total() ),
				'tax'      => self::cents( $item->get_total_tax() ),
			);
		}
		return $out;
	}

	/**
	 * Tax charged for a rate in the order (items + shipping), in cents.
	 *
	 * @param \WC_Order $order   Order.
	 * @param int       $rate_id Rate.
	 */
	private static function tax_total( \WC_Order $order, int $rate_id ): int {
		$sum = 0;
		foreach ( $order->get_items( 'tax' ) as $tax ) {
			if ( $tax instanceof \WC_Order_Item_Tax && $tax->get_rate_id() === $rate_id ) {
				$sum += self::cents( $tax->get_tax_total() ) + self::cents( $tax->get_shipping_tax_total() );
			}
		}
		return $sum;
	}

	/**
	 * Whether a WooCommerce tax rate is 0 % (RB-M1). By its percentage, not by the amount: a tiny line
	 * of a 21 % rate whose tax rounds to 0 is still taxed.
	 *
	 * @param int $rate_id Rate.
	 */
	private static function zero_rate( int $rate_id ): bool {
		$rate = \WC_Tax::_get_tax_rate( $rate_id );
		return is_array( $rate ) && isset( $rate['tax_rate'] ) && 0.0 === (float) $rate['tax_rate'];
	}

	/**
	 * Rate of a WooCommerce tax rate.
	 *
	 * @param int $rate_id Rate.
	 * @throws FiscalException When it does not exist.
	 */
	private static function rate( int $rate_id ): Rate {
		$rate = \WC_Tax::_get_tax_rate( $rate_id );
		if ( ! is_array( $rate ) || ! isset( $rate['tax_rate'] ) ) {
			throw new FiscalException( 'rate_missing', 'The WooCommerce tax rate does not exist.' );
		}
		return Rate::from_decimal( number_format( (float) $rate['tax_rate'], 2, '.', '' ) );
	}

	/**
	 * WooCommerce amount (string or float with up to 6 decimals) to cents, half up.
	 *
	 * @param mixed $amount Amount.
	 */
	public static function cents( $amount ): int {
		return (int) round( (float) $amount * 100 );
	}

	/**
	 * Copy with another description.
	 *
	 * @param InvoiceDraft $d           Draft.
	 * @param string       $description Description.
	 */
	private static function with_description( InvoiceDraft $d, string $description ): InvoiceDraft {
		return new InvoiceDraft( $d->issuer, $d->environment, $d->series, $d->type, $description, $d->breakdown, $d->recipients, $d->source, $d->line_items, $d->order_id, $d->refund_id, $d->is_order_original, $d->operation_date, $d->rectification_type, $d->rectified, $d->substituted, $d->rectified_amounts, $d->external_ref, $d->wc_rate_ids, $d->created_by, $d->currency, $d->original_round, $d->recipient_address );
	}

	/**
	 * Copy with another series.
	 *
	 * @param InvoiceDraft               $d      Draft.
	 * @param \Factova\Issuing\SeriesRef $series Series.
	 */
	private static function with_series( InvoiceDraft $d, \Factova\Issuing\SeriesRef $series ): InvoiceDraft {
		return new InvoiceDraft( $d->issuer, $d->environment, $series, $d->type, $d->description, $d->breakdown, $d->recipients, $d->source, $d->line_items, $d->order_id, $d->refund_id, $d->is_order_original, $d->operation_date, $d->rectification_type, $d->rectified, $d->substituted, $d->rectified_amounts, $d->external_ref, $d->wc_rate_ids, $d->created_by, $d->currency, $d->original_round, $d->recipient_address );
	}
}
