<?php
/**
 * Flow control.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Art. 16.2 Orden HAC/1177/2024 and web services spec § 6.4.4.1 [V]: send when the wait returned by
 * the AEAT (TiempoEsperaEnvio, 60 s initially) has passed **or** when 1,000 records are waiting,
 * whichever comes first. At most 1,000 records per submission.
 *
 * @since 0.2.0
 */
final class FlowControl {

	public const MAX_RECORDS  = 1000;
	public const DEFAULT_WAIT = 60;

	/**
	 * Whether a submission may be sent now.
	 *
	 * @param int         $now_ts           Now (timestamp).
	 * @param string|null $next_allowed_gmt next_allowed_at_gmt or null.
	 * @param int         $due              Records waiting.
	 */
	public static function may_send( int $now_ts, ?string $next_allowed_gmt, int $due ): bool {
		if ( $due <= 0 ) {
			return false;
		}
		if ( $due >= self::MAX_RECORDS || null === $next_allowed_gmt || '' === $next_allowed_gmt ) {
			return true;
		}
		return $now_ts >= (int) strtotime( $next_allowed_gmt . ' UTC' );
	}
}
