<?php
/**
 * Consent stored by the setup wizard.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Reads `factova_consent`. Until the wizard (L8) records the explicit consent, nothing is sent.
 *
 * @since 0.2.0
 */
final class OptionConsentGate implements EnvironmentConsentGate {

	public const OPTION = 'factova_consent';

	/**
	 * {@inheritDoc}
	 */
	public function allows_sending(): bool {
		// AUDITORIA M3: the consent must cover the current environment and the texts shown.
		$environment = \Factova\Fiscal\Environment::tryFrom( (string) \Factova\Core\Settings::get( 'environment' ) );
		return null !== $environment && \Factova\Setup\Consent::is_current( $environment );
	}

	/**
	 * {@inheritDoc}
	 *
	 * The environment of the chain must be the environment of the settings and its consent must be
	 * current: a production chain is never sent with the consent of the test environment (U-1).
	 *
	 * @param \Factova\Fiscal\Environment $environment Environment of the chain.
	 */
	public function allows_sending_for( \Factova\Fiscal\Environment $environment ): bool {
		return (string) \Factova\Core\Settings::get( 'environment' ) === $environment->value && \Factova\Setup\Consent::is_current( $environment );
	}
}
