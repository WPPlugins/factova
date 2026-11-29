<?php
/**
 * Retry schedule.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Incidents (network, timeouts, HTTP 5xx, server Faults) are retried at 1, 2, 5, 15, 30 and 60
 * minutes and then every 60 minutes at most: the Orden requires retrying at least every hour
 * (art. 16; ARCHITECTURE § 3.6). Client Faults (the message must be fixed) retry every 6 hours and
 * as soon as the configuration changes.
 *
 * @since 0.2.0
 */
final class RetryPolicy {

	/**
	 * Delays in seconds by attempt number (1-based).
	 */
	private const STEPS = array( 60, 120, 300, 900, 1800, 3600 );

	/**
	 * Hard ceiling: never wait more than one hour after an incident.
	 */
	public const MAX_INCIDENT_DELAY = 3600;

	/**
	 * Delay after a client Fault.
	 */
	public const CLIENT_FAULT_DELAY = 21600;

	/**
	 * Delay before the next attempt after an incident.
	 *
	 * @param int $attempt Attempts already made (1 after the first failure).
	 */
	public static function incident_delay( int $attempt ): int {
		return self::STEPS[ max( 0, min( $attempt, count( self::STEPS ) ) - 1 ) ];
	}
}
