<?php
/**
 * Consent to send.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Nothing is sent to the AEAT without the merchant's explicit consent (criterion 8.1.1). The
 * WordPress implementation reads the consent recorded by the setup wizard (L8).
 *
 * @since 0.2.0
 */
interface ConsentGate {

	/**
	 * Whether sending is allowed.
	 */
	public function allows_sending(): bool;
}
