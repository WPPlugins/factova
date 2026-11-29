<?php
/**
 * Why an order is waiting for its invoice.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * An order is never skipped silently (art. 201 bis.1.b LGT): it is held with a visible reason until
 * the problem is solved (ARCHITECTURE § 4.1). Stored informatively in the order meta
 * `_factova_hold` through the CRUD.
 *
 * @since 0.3.0
 */
final class HoldReason {

	public const META = '_factova_hold';

	public const SETUP_INCOMPLETE      = 'setup_incomplete';
	public const NO_ISSUER             = 'no_issuer';
	public const CURRENCY              = 'currency';
	public const TAX_MAPPING_MISSING   = 'tax_mapping_missing';
	public const QUOTA_MISMATCH        = 'quota_mismatch';
	public const TOTALS_MISMATCH       = 'totals_mismatch';
	public const F2_OVER_LIMIT         = 'f2_over_limit';
	public const TAX_ID_INVALID        = 'tax_id_invalid';
	public const RE_NEEDS_FULL_INVOICE = 'equivalence_surcharge_needs_full_invoice';
	public const FULL_INVOICE_REQUIRED = 'full_invoice_required';
	public const RECORD_RULES          = 'record_rules';
	public const ISSUING               = 'issuing';
	public const GATE                  = 'gate';
	public const REFUND_ALLOCATION     = 'refund_needs_allocation';
	public const TOO_OLD               = 'too_old';
	public const CLONE                 = 'possible_clone';
	public const RESTORED              = 'restored_backup';
	public const CHAIN_INTEGRITY       = 'chain_integrity';
	public const DUPLICATE_NUMBER      = 'duplicate_number';
	public const MISSED                = 'missed';
	public const KEY_CHANGED           = 'key_changed';
	public const SECRET_REQUIRED       = 'secret_required';
	public const CONSENT_OUTDATED      = 'consent_outdated';
	public const ISSUER_UNAVAILABLE    = 'issuer_unavailable';
	public const SERIES_INVALID        = 'series_invalid';
	public const CANCELLED_INVOICED    = 'cancelled_invoiced';
	public const REINVOICE             = 'reinvoice_needed';
	public const NOT_CANCELLED         = 'order_not_cancelled';
	public const REFUND_OVER_BALANCE   = 'refund_exceeds_balance';
	public const EXCEEDS_BALANCE       = 'exceeds_balance';
	public const PRODUCTION_FINAL      = 'production_final';
	public const COPY_UNCONFIRMED      = 'copy_unconfirmed';
	public const EU_B2B_UNVERIFIED     = 'eu_b2b_unverified';
	public const EU_CONSUMER_NO_VAT    = 'eu_consumer_no_vat';
	public const OUTSIDE_VAT_TAXED     = 'outside_vat_taxed';
	public const EU_B2B_SUPPLY_UNKNOWN = 'eu_b2b_supply_unknown';
	public const EU_B2B_GOODS_IN_SPAIN = 'eu_b2b_goods_in_spain';

	/**
	 * Detail prefix of TAX_MAPPING_MISSING for a tax rate whose saved mapping the rates no longer admit
	 * (E2/E5 or a code not valid for VAT; AUDITORIA-0.2.8-B RB-M1), followed by the rate id.
	 */
	public const RATE_NOT_ADMITTED = 'rate_not_admitted:';

	/**
	 * Constructor.
	 *
	 * @param string $code   One of the constants (or a code of IssuingException).
	 * @param string $detail Technical detail.
	 */
	public function __construct( public readonly string $code, public readonly string $detail = '' ) {
	}

	/**
	 * Text for the merchant.
	 */
	public function message(): string {
		$messages = array(
			self::SETUP_INCOMPLETE      => __( 'Factova setup is not finished: the invoice will be issued when you finish it (unless you confirm a later «Start invoicing from» day).', 'factova' ),
			self::NO_ISSUER             => __( 'No issuer (company or self-employed) is configured.', 'factova' ),
			self::CURRENCY              => __( 'Only orders in euros can be invoiced in this version.', 'factova' ),
			self::TAX_MAPPING_MISSING   => __( 'A tax rate of the order has no reviewed fiscal mapping. Review it in Facturas > Settings > Taxes, save, and press Issue here.', 'factova' ),
			self::QUOTA_MISMATCH        => __( 'The tax amount of the order does not match base × rate.', 'factova' ),
			self::TOTALS_MISMATCH       => __( 'The order total does not match the sum of bases and taxes.', 'factova' ),
			self::F2_OVER_LIMIT         => __( 'Above the simplified invoice limit and without the customer\'s tax ID. Ask the customer for it, add it to the order (billing details) and press Issue.', 'factova' ),
			self::TAX_ID_INVALID        => __( 'The customer asked for a complete invoice but the tax ID is missing or not valid.', 'factova' ),
			self::RE_NEEDS_FULL_INVOICE => __( 'Customer under the equivalence surcharge without a tax ID: a complete invoice is required.', 'factova' ),
			self::FULL_INVOICE_REQUIRED => __( 'This operation requires a complete invoice with the customer\'s tax ID.', 'factova' ),
			self::RECORD_RULES          => __( 'The invoice would break an AEAT rule, so it was not issued. It is usually the tax mapping: review it in Facturas > Settings > Taxes (the technical detail says which rule), then press Issue here.', 'factova' ),
			self::GATE                  => __( 'Held by an extension.', 'factova' ),
			self::REFUND_ALLOCATION     => __( 'Amount-only refund of an invoice with several tax rates: confirm how the amount is split before the corrective invoice is issued.', 'factova' ),
			self::TOO_OLD               => __( 'More than four years since the original invoice: no corrective invoice can be issued.', 'factova' ),
			self::CLONE                 => __( 'This site looks like a copy of the shop: issuing is paused until an administrator resolves it in Facturas > Tools.', 'factova' ),
			self::RESTORED              => __( 'The database looks restored from an older backup: issuing is blocked until the recovery in Facturas > Tools.', 'factova' ),
			self::CHAIN_INTEGRITY       => __( 'The integrity check of the invoice chain failed: issuing is blocked. See Facturas > Tools.', 'factova' ),
			self::ISSUER_UNAVAILABLE    => __( 'The order belongs to another company or self-employed (issuer) that is not available now (it is managed by an extension that is not active, or the issuer was retired). It is never invoiced with the main NIF on its own: reactivate the extension, or invoice it with the main NIF from Pending with your express confirmation.', 'factova' ),
			self::SERIES_INVALID        => __( 'The series chosen for this invoice is not valid (its code must be letters only and the format must start with it and include the year).', 'factova' ),
			self::CONSENT_OUTDATED      => __( 'The consent texts changed in this version of Factova: accept them again in the setup (Consent step) so invoices are issued and sent again.', 'factova' ),
			self::DUPLICATE_NUMBER      => __( 'The invoice number already exists (two series produce the same numbers?). Check the series in Settings and issue it again.', 'factova' ),
			self::MISSED                => __( 'This order was paid while Factova was not working (it was deactivated, a requirement failed or there was an error). Press Issue to make its invoice now.', 'factova' ),
			self::KEY_CHANGED           => __( 'The encryption key of the site changed (security keys or FACTOVA_SECRET): issuing is paused until an administrator confirms it in Facturas > Tools.', 'factova' ),
			self::CANCELLED_INVOICED    => __( 'Cancelled with invoice: the order was invoiced and is now cancelled, failed or pending payment. An invoice is never cancelled at the AEAT; issue the proposed corrective invoice for the outstanding amount, or refund the order in WooCommerce.', 'factova' ),
			self::REINVOICE             => __( 'The order is paid again, but its invoice was fully corrected (for example after a cancellation): issue a new invoice for it from Pending.', 'factova' ),
			self::NOT_CANCELLED         => __( 'The order is no longer cancelled, failed or pending payment: no corrective invoice is issued. Reload Pending.', 'factova' ),
			self::REFUND_OVER_BALANCE   => __( 'The refund is larger than what is left to correct of the invoice (another corrective invoice already corrected part of it). Review the order: no corrective invoice was issued.', 'factova' ),
			self::EXCEEDS_BALANCE       => __( 'The corrective invoice would correct more than what is left of the invoice (another corrective invoice was issued meanwhile). Reload Pending.', 'factova' ),
			self::COPY_UNCONFIRMED      => __( 'Confirm in Facturas > Tools that this site is a copy. Until then nothing is issued, neither in production nor in test.', 'factova' ),
			self::PRODUCTION_FINAL      => __( 'This installation is already in production: no invoice is issued in the test environment. Review the environment in Facturas > Overview.', 'factova' ),
			self::EU_B2B_UNVERIFIED     => __( 'Sale without VAT to a business of another EU country. It goes without Spanish VAT only if its EU VAT number is valid in VIES: goods shipped to it are an intra-Community supply (exempt, E5) and services or products without shipping are not subject in Spain (reverse charge, the row «Services and products without shipping to a business of another EU country» of the tax mapping). Check the number in VIES (ec.europa.eu/taxation_customs/vies) and confirm it here with «I checked the VAT number», or enable the VIES check in Settings. If the number is not valid, the sale carries Spanish VAT: correct the order in WooCommerce and press Issue.', 'factova' ),
			self::EU_B2B_GOODS_IN_SPAIN => __( 'Sale without VAT to a business of another EU country, but the goods are delivered in Spain (shipping address in the peninsula or the Balearic Islands). An intra-Community supply (exempt, E5) needs the goods transported to another EU country, so this sale carries Spanish VAT. If the address is right, charge the Spanish VAT: edit the order in WooCommerce, recalculate the taxes (or ask the customer to pay it) and press Issue. If the goods really go to another EU country, correct the shipping address of the order and press Issue.', 'factova' ),
			self::EU_B2B_SUPPLY_UNKNOWN => __( 'Sale without VAT to a business of another EU country with a product that no longer exists in the shop, so Factova cannot tell whether it was goods shipped (intra-Community supply, E5) or a service (not subject, N2). Restore the product (or recreate it with the same shipping setting and change it in the order), then press Issue; or issue the invoice by hand with your adviser.', 'factova' ),
			self::OUTSIDE_VAT_TAXED     => __( 'The order ships goods to the Canary Islands, Ceuta or Melilla, which are outside the Spanish VAT: it is an export (exempt, art. 21 of the VAT law) and must not carry VAT. WooCommerce charged VAT because its tax rates do not exclude those provinces, or because it calculates the tax by the billing address. 1) In WooCommerce > Settings > Tax, set «Calculate tax based on» to «Customer shipping address» (the goods are taxed where they are delivered). 2) In every tax class (Standard, Reduced rate…), add rows with country ES and provinces GC, TF, CE and ML at 0 % and drag them above the general row of Spain. Then recalculate the order (or refund the VAT to the customer) and press Issue.', 'factova' ),
			self::EU_CONSUMER_NO_VAT    => __( 'Sale without VAT to a consumer of another EU country. Distance sales carry Spanish VAT (or, above 10,000 € a year with the OSS, the VAT of the customer\'s country). Add the VAT rates for EU countries in WooCommerce > Settings > Tax, recalculate the order and press Issue. Only if you declare these sales in the OSS and WooCommerce does not charge their VAT, choose 17 + N2 in the row «Consumers of other EU countries without VAT, declared in the OSS» of Facturas > Settings > Taxes (never change «Other sales without tax», which is for sales in Spain). If the customer is a business, add its EU VAT number to the order.', 'factova' ),
			self::SECRET_REQUIRED       => __( 'The security keys of wp-config.php are missing or are the sample ones: add FACTOVA_SECRET to wp-config.php before issuing.', 'factova' ),
		);
		// 0.2.8 (PRUEBAS-PREPORTAL F-3): what to review, and where.
		if ( self::TAX_MAPPING_MISSING === $this->code && in_array( $this->detail, \Factova\Tax\Scenarios::ALL, true ) ) {
			$messages[ self::TAX_MAPPING_MISSING ] = match ( $this->detail ) {
				'no_tax'                => __( 'The order has no VAT (0 %) and Factova needs to know why. In Facturas > Settings > Taxes, in «Other sales without tax», choose whether these sales are exempt (E1-E6, with your adviser) or not subject (N1, N2), tick that you reviewed it and save. Then press Issue here.', 'factova' ),
				'intra_eu_b2b_services' => __( 'The order sells services or products without shipping, without VAT, to a business of another EU country. That is not an intra-Community supply of goods (E5): it is usually not subject in Spain by place-of-supply rules (N2, art. 69 of the VAT law, the customer pays the VAT in its country). Review the row «Services and products without shipping to a business of another EU country» in Facturas > Settings > Taxes with your adviser, save, and press Issue here.', 'factova' ),
				default                 => __( 'The order has no VAT and its case (export or intra-Community supply) has no valid reviewed mapping. Review it in Facturas > Settings > Taxes, save, and press Issue here.', 'factova' ),
			};
		}
		if ( self::TAX_MAPPING_MISSING === $this->code && str_starts_with( $this->detail, self::RATE_NOT_ADMITTED ) ) {
			$messages[ self::TAX_MAPPING_MISSING ] = __( 'A tax rate of the order is mapped with a code that a tax rate cannot use any more (for example E5 or E2 in an «EU zero rate»). Export and intra-Community supply are decided by Factova for each order (VIES number, goods or services, destination). In Facturas > Settings > Taxes, the rate shows «Not reviewed» and why: map it to what applies to sales in Spain, save, and press Issue here.', 'factova' );
		}
		$message = $messages[ $this->code ] ?? __( 'The invoice could not be issued yet; it will be retried.', 'factova' );
		/**
		 * Filters the text of a hold reason (extensions add their own motives).
		 *
		 * @since 0.2.0
		 *
		 * @param string $message Text for the merchant.
		 * @param string $code    Reason code.
		 * @param string $detail  Technical detail.
		 */
		return (string) apply_filters( 'factova_hold_reason_message', $message, $this->code, $this->detail );
	}

	/**
	 * As stored in the order.
	 *
	 * @return array{code: string, detail: string, at: string}
	 */
	public function to_array(): array {
		return array(
			'code'   => $this->code,
			'detail' => $this->detail,
			'at'     => gmdate( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * From the order meta.
	 *
	 * @param mixed $data Meta value.
	 */
	public static function from_meta( $data ): ?self {
		return is_array( $data ) && ! empty( $data['code'] ) ? new self( (string) $data['code'], (string) ( $data['detail'] ?? '' ) ) : null;
	}
}
