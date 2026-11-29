<?php
/**
 * Which issuers may issue new invoices.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Issuing;

use Factova\Persistence\Connection;
use Factova\Persistence\IssuerRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Lite 0.2.2 (AUDITORIA-FINAL H-1, DECISIONES «P-1»): only the main issuer issues **new** invoices
 * (manual invoices and invoices of orders) unless an extension allows another one through the filter
 * `factova_issuer_can_issue_new`. Corrective invoices, corrections and replacements of invoices
 * already issued keep using the issuer of that invoice and do not ask this policy.
 *
 * @since 0.2.2
 */
final class NewInvoicePolicy {

	/**
	 * Whether an issuer may issue a new invoice now.
	 *
	 * @param Connection $db        Connection.
	 * @param int        $issuer_id Issuer.
	 */
	public static function allows( Connection $db, int $issuer_id ): bool {
		$primary = ( new IssuerRepository( $db ) )->first_active();
		$default = null !== $primary && $issuer_id > 0 && (int) $primary['id'] === $issuer_id;
		/**
		 * Filters whether an issuer may issue new invoices (manual invoices and invoices of orders).
		 * Factova alone allows only the main issuer; an extension that manages other obligados returns
		 * `true` for them only while it may issue with them.
		 *
		 * @since 0.2.2
		 *
		 * @param bool $allowed   Whether the issuer may issue new invoices.
		 * @param int  $issuer_id Issuer id.
		 */
		return true === apply_filters( 'factova_issuer_can_issue_new', $default, $issuer_id );
	}
}
