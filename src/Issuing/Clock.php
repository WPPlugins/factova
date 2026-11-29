<?php
/**
 * Clock.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Issuing;

defined( 'ABSPATH' ) || exit;

/**
 * Source of "now", injectable for tests.
 *
 * @since 0.2.0
 */
interface Clock {

	/**
	 * Current moment in a time zone.
	 *
	 * @param \DateTimeZone $tz Time zone.
	 */
	public function now( \DateTimeZone $tz ): \DateTimeImmutable;
}
