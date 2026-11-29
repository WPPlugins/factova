<?php
/**
 * Outcome of a dispatch run.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * What a run of the dispatcher did, and when it should run again.
 *
 * @since 0.2.0
 */
final class DispatchOutcome {

	public const NOTHING   = 'nothing';
	public const PAUSED    = 'paused';
	public const LOCKED    = 'locked';
	public const THROTTLED = 'throttled';
	public const SENT      = 'sent';
	public const INCIDENT  = 'incident';
	public const FAULT     = 'client_fault';

	/**
	 * Constructor.
	 *
	 * @param string        $status   One of the constants.
	 * @param int|null      $next_run Timestamp of the next run, or null when nothing is pending.
	 * @param int           $sent     Records sent.
	 * @param array<string> $alerts   Alert codes for the notification layer.
	 * @param string        $detail   Detail.
	 */
	public function __construct(
		public readonly string $status,
		public readonly ?int $next_run = null,
		public readonly int $sent = 0,
		public readonly array $alerts = array(),
		public readonly string $detail = ''
	) {
	}
}
