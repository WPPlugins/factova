<?php
/**
 * Consent per environment.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Queue;

use Factova\Fiscal\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * AUDITORIA-FINAL U-1: a chain is only sent when the consent in force covers **its** environment.
 * Records of a production chain are never sent under the consent of the test environment, nor the
 * other way round. Optional extension of ConsentGate (implementations of 0.2.0 stay valid).
 *
 * @since 0.2.6
 */
interface EnvironmentConsentGate extends ConsentGate {

	/**
	 * Whether the records of a chain of this environment may be sent now.
	 *
	 * @param Environment $environment Environment of the chain.
	 */
	public function allows_sending_for( Environment $environment ): bool;
}
