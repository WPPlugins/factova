<?php
/**
 * Translated messages of the admin errors.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * The services throw technical codes; only this class turns them into text for the merchant.
 *
 * @since 0.5.0
 */
final class ErrorMessages {

	/**
	 * Message of a code.
	 *
	 * @param string $code Code.
	 */
	public static function get( string $code ): string {
		$messages = array(
			'not_found'                     => __( 'Not found.', 'factova' ),
			'issuer_not_allowed'            => __( 'This issuer is managed by an extension that is not active now, so it cannot issue new invoices. Issue it with the main NIF, or reactivate the extension.', 'factova' ),
			'copy_unconfirmed'              => __( 'Confirm in Tools that this site is a copy. Until then nothing is issued.', 'factova' ),
			'production_final'              => __( 'This installation is already in production: no invoice is issued in the test environment.', 'factova' ),
			'clone_same_site'               => __( 'This is the same site as the shop (same address, database and prefix): it cannot be declared a copy. Choose «The real shop» or set WP_ENVIRONMENT_TYPE to production in wp-config.php.', 'factova' ),
			'clone_unsent_confirmation'     => __( 'Confirm that the production records still pending will not be sent from this installation.', 'factova' ),
			'release_nonce'                 => __( 'The page has expired: reload Pending and confirm again.', 'factova' ),
			'eu_vat_confirmation'           => __( 'Confirm that you checked the EU VAT number in VIES and it is valid.', 'factova' ),
			'release_confirmation'          => __( 'Confirm that this sale is invoiced by the main company.', 'factova' ),
			'invalid_nif'                   => __( 'The NIF is not valid. Check the letter and the digits.', 'factova' ),
			'invalid_name'                  => __( 'Enter the name or company name (up to 120 characters).', 'factova' ),
			'issuer_locked'                 => __( 'This issuer already has invoices in production: its NIF and name can no longer change. (Invoices of the test environment do not prevent it.)', 'factova' ),
			'no_issuer'                     => __( 'Upload the certificate first: it gives the issuer data. If it belongs to a tax agency or a representative, type the NIF and name of your shop in the same form.', 'factova' ),
			'issuer_needs_certificate'      => __( 'The NIF and the name of the issuer can only be typed with the certificate of a tax agency or an authorised representative. Upload it in the Certificate tab (choosing that type and typing the data of your shop), or upload the certificate of the issuer itself.', 'factova' ),
			'issuer_from_certificate'       => __( 'The NIF and the name of the issuer come from its certificate and cannot be edited. To change the issuer, upload the certificate of the new holder in the Certificate tab.', 'factova' ),
			'certificate_no_nif'            => __( 'The certificate does not carry a valid Spanish NIF for this type. Check the type you chose; if the certificate belongs to a tax agency or a representative, choose «Tax agency or authorised representative» and type the data of your shop.', 'factova' ),
			'certificate_no_name'           => __( 'The certificate does not carry the name of the holder. Choose «Tax agency or authorised representative» and type the data of your shop.', 'factova' ),
			'certificate_identifies_issuer' => __( 'This certificate belongs to the issuer itself (its NIF is in the certificate), not to a tax agency or representative. Choose «Mine, as a natural person», «Representative of my company» or «Electronic seal of my company»: the NIF and the name will come from the certificate.', 'factova' ),
			'certificate_is_company'        => __( 'This certificate belongs to a representative of a company (it carries the NIF of the company). Choose «Representative of my company».', 'factova' ),
			'certificate_not_company'       => __( 'This certificate does not carry the NIF and name of a company. If it is your own as a self-employed person, choose «Mine, as a natural person»; if it belongs to a tax agency or a representative, choose that option.', 'factova' ),
			'no_certificate_to_delete'      => __( 'There is no certificate to delete.', 'factova' ),
			'delete_cert_nonce'             => __( 'The page has expired: reload Certificate and confirm again.', 'factova' ),
			'delete_cert_confirmation'      => __( 'Confirm that you want to delete the certificate.', 'factova' ),
			'certificate_missing'           => __( 'Choose the certificate file (.p12 or .pfx).', 'factova' ),
			'certificate_unreadable'        => __( 'The certificate could not be read: check the file and its password.', 'factova' ),
			'certificate_expired'           => __( 'The certificate has expired.', 'factova' ),
			'certificate_other_nif'         => __( 'The certificate belongs to another NIF. Use the issuer\'s certificate, or choose «Tax agency or authorised representative» if it submits on the issuer\'s behalf.', 'factova' ),
			'invalid_environment'           => __( 'Unknown environment.', 'factova' ),
			'production_disabled'           => __( 'This installation was marked as a copy of the shop: sending to the production AEAT is disabled for good.', 'factova' ),
			'production_is_final'           => __( 'Production cannot be left once the setup is complete.', 'factova' ),
			'production_confirmation'       => __( 'To go to production, tick every check and type PRODUCCIÓN exactly.', 'factova' ),
			'not_reviewed'                  => __( 'Tick the box confirming you reviewed the tax configuration with your adviser.', 'factova' ),
			'scenario_taxed'                => __( 'A sale without tax cannot be «subject and not exempt» (S1, S2): choose an exemption (E1-E6) or not subject (N1, N2) for it, with your adviser.', 'factova' ),
			'invalid_mapping'               => __( 'A tax mapping is not valid: choose either a qualification or an exemption.', 'factova' ),
			'mapping_not_for_iva'           => __( 'A tax rate uses a code that does not exist for VAT: E7 and E8 are only for the IGIC of the Canary Islands, and regime key 21 too. Choose E1-E6 or a regime key of the list.', 'factova' ),
			'rate_export_or_intra_eu'       => __( 'A tax rate cannot be mapped as E2 (export) or E5 (intra-Community supply): Factova decides them for each order in the rows of sales without tax (VIES number, goods or services, destination). Map the rate to what applies to sales in Spain.', 'factova' ),
			'scenario_not_allowed'          => __( 'A case without tax uses a code that does not fit it: E5 is only for goods shipped to a business of another EU country; services to that business are usually N2; the OSS row only admits 17 + N2; and «Other sales without tax» (customers in Spain) cannot use 17 (OSS). Review the row with your adviser.', 'factova' ),
			'missing_box'                   => __( 'Tick the three boxes to continue.', 'factova' ),
			'texts_changed'                 => __( 'The texts changed while you were reading them. Reload the page and read them again.', 'factova' ),
			'no_consent'                    => __( 'Give your consent before testing the connection.', 'factova' ),
			'no_certificate'                => __( 'Upload the certificate before testing the connection.', 'factova' ),
			'setup_incomplete'              => __( 'Some steps are not finished yet.', 'factova' ),
			'cancel_confirmation'           => __( 'Write the reason and type the invoice number exactly to confirm the cancellation.', 'factova' ),
			'wrong_password'                => __( 'Your WordPress password is not correct.', 'factova' ),
			'no_clone'                      => __( 'No possible copy is flagged on this site.', 'factova' ),
			'clone_confirmation'            => __( 'Confirm that the previous site is no longer in service and upload the certificate again.', 'factova' ),
			'restore_confirmation'          => __( 'Confirm that you read the consequences of the recovery.', 'factova' ),
			'no_restore'                    => __( 'No chain is behind its high-water mark.', 'factova' ),
			'not_answered_yet'              => __( 'The AEAT has not answered the last record of this invoice yet. Try again when it does.', 'factova' ),
			'already_cancelled'             => __( 'This invoice is already cancelled.', 'factova' ),
			'possible_clone'                => __( 'Issuing is paused: this site looks like a copy of the shop.', 'factova' ),
			'chain_integrity'               => __( 'Issuing is blocked: the integrity check of the chain failed.', 'factova' ),
			'restored_backup'               => __( 'Issuing is blocked: the database looks restored from an older backup.', 'factova' ),
			'invalid_lines'                 => __( 'Each line needs a description, a quantity, a price above zero and a reviewed tax rate.', 'factova' ),
			'invalid_recipient'             => __( 'Enter the customer name and a valid tax ID (Spanish NIF, EU VAT number or foreign ID with its country).', 'factova' ),
			'confirm_total'                 => __( 'The total you confirmed does not match the one Factova calculates. Check the lines and confirm again.', 'factova' ),
			'confirm_number'                => __( 'Type the invoice number exactly to confirm.', 'factova' ),
			'choose_invoices'               => __( 'Choose at least one simplified invoice.', 'factova' ),
			'invalid_type'                  => __( 'Choose the type of corrective invoice and the method.', 'factova' ),
			'reason_required'               => __( 'Write the reason for the correction.', 'factova' ),
			'mixed_issuers'                 => __( 'The simplified invoices belong to different issuers: a replacing invoice can only replace invoices of one issuer.', 'factova' ),
			'series_invalid'                => __( 'The series chosen for this invoice is not valid (letters-only code, format that starts with it and includes the year).', 'factova' ),
			'description_required'          => __( 'Write the description of the operation.', 'factova' ),
			'no_amounts'                    => __( 'Enter at least one amount that changes.', 'factova' ),
			'not_allowed'                   => __( 'This operation is not allowed for this invoice (check the type: R5 corrects simplified invoices, R1-R4 the others; a correction cannot change amounts or identifiers; the customer\'s NIF can only be corrected while the AEAT has rejected the invoice, otherwise issue a corrective invoice).', 'factova' ),
			'too_old'                       => __( 'More than four years have passed since the original invoice.', 'factova' ),
			'record_rules'                  => __( 'The record would break an AEAT validation rule. Check the amounts and the tax mapping.', 'factova' ),
			'f2_over_limit'                 => __( 'Above the simplified invoice limit: add the customer and their tax ID.', 'factova' ),
			'tax_mapping_missing'           => __( 'A tax rate has no reviewed tax mapping.', 'factova' ),
			'series_shared_nif'             => __( 'This NIF also invoices from another shop or program: give every series its own prefix (for example WA, WS, WR, WRS and WM). The AEAT identifies an invoice by NIF, number and date, also in the test environment, so two systems with the same prefixes would repeat numbers and the AEAT would reject the second one.', 'factova' ),
			'numbering_unanswered'          => __( 'Answer whether this NIF also issues invoices from another shop or program. Factova needs it to choose series that never repeat a number of the other system.', 'factova' ),
			'review_confirmation'           => __( 'Confirm that you read the warning of the AEAT and the invoice needs no changes.', 'factova' ),
			'review_not_open'               => __( 'This invoice no longer has a warning of the AEAT to review (it was corrected, cancelled or already marked as reviewed).', 'factova' ),
			'issue_from'                    => __( 'Choose a valid day for «Start invoicing from», today or earlier.', 'factova' ),
			'issue_from_later'              => __( 'Factova is already invoicing: «Start invoicing from» can only move to an earlier day, so no paid order is left without its invoice.', 'factova' ),
			'issue_from_excludes'           => __( 'With this day, orders paid since you installed Factova that are waiting for their invoice would stay without it. Confirm it expressly, or choose an earlier day.', 'factova' ),
			'step_order'                    => __( 'Finish the previous steps of the setup first, in order.', 'factova' ),
			'series_collision'              => __( 'Each series needs its own code (letters only) and a format that starts with that code, so two kinds can never produce the same number.', 'factova' ),
			'issue_statuses'                => __( 'Choose at least one paid order status to issue the invoice.', 'factova' ),
			'duplicate_number'              => __( 'The invoice number already exists: check the series in Settings.', 'factova' ),
			'key_not_changed'               => __( 'The encryption key has not changed: there is nothing to confirm.', 'factova' ),
			'key_busy'                      => __( 'Factova is already applying the new key in another window. Wait a moment and reload this page.', 'factova' ),
			'key_retry'                     => __( 'The new key could not be applied completely, but nothing was lost: your invoices and your certificate are as they were. Try again in a moment.', 'factova' ),
			'no_previous_key'               => __( 'The previous encryption key is no longer available. Reload this page to confirm the change.', 'factova' ),
			'fiscal_data'                   => __( 'The shop has invoices now: confirm the new key in Tools.', 'factova' ),
			'aeat_chain_failed'             => __( 'The AEAT chain of fingerprints does not verify: this is not only a key change. Issuing stays blocked; export the data and contact support.', 'factova' ),
			'mark_ahead'                    => __( 'A high-water mark is ahead of its chain: the database may also be restored from a backup. Use the restore recovery first.', 'factova' ),
			'not_configured'                => __( 'The producer data of this version are not configured yet: no invoice can be issued.', 'factova' ),
		);
		return $messages[ $code ] ?? __( 'The action could not be completed.', 'factova' );
	}
}
