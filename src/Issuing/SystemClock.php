<?php
/**
 * System clock.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Issuing;

defined( 'ABSPATH' ) || exit;

/**
 * Server clock (seconds precision, as FechaHoraHusoGenRegistro).
 *
 * @since 0.2.0
 */
final class SystemClock implements Clock {

	/**
	 * {@inheritDoc}
	 *
	 * @param \DateTimeZone $tz Time zone.
	 */
	public function now( \DateTimeZone $tz ): \DateTimeImmutable {
		return ( new \DateTimeImmutable( '@' . time() ) )->setTimezone( $tz );
	}
}
