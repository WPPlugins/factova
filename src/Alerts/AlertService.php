<?php
/**
 * Email alerts for the administrator.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Alerts;

use Factova\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 7.3: `wp_mail` only, no external service. At most one email per alert type and hour:
 * the first one goes at once, the next ones of the same type are grouped in a summary sent by an
 * Action Scheduler action one hour after the previous email. The active alerts are also shown in the
 * Overview until they are resolved.
 *
 * @since 0.5.0
 */
final class AlertService {

	public const OPTION    = 'factova_alerts';
	public const SEND_HOOK = 'factova_send_alerts';
	public const INTERVAL  = HOUR_IN_SECONDS;

	/**
	 * Orders with a corrective invoice alert in this request (no second «held orders» alert).
	 *
	 * @var array<int, true>
	 */
	private array $rectification_orders = array();

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'factova_alert', array( $this, 'raise' ), 10, 2 );
		add_action( self::SEND_HOOK, array( $this, 'send_due' ) );
		add_action( 'factova_dispatch_finished', array( $this, 'on_dispatch' ), 10, 2 );
		add_action( 'factova_order_held', array( $this, 'on_held' ), 10, 2 );
		add_action(
			'factova_rectification_pending',
			function ( $order_id ): void {
				$this->rectification_orders[ (int) $order_id ] = true;
			},
			5
		);
	}

	/**
	 * Alert types and their text.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'rejected'               => __( 'The AEAT rejected a billing record. Open the invoice in Facturas > Invoices: its detail says why. If the NIF or the name of the customer do not match the census of the AEAT (error 1239), correct them with «Correct the record (subsanación)».', 'factova' ),
			'accepted_with_errors'   => __( 'The AEAT accepted invoices but warns about a problem. Open each one in Facturas > Invoices: correct it (subsanación) if needed, or mark it «Reviewed, no changes needed».', 'factova' ),
			'incident'               => __( 'The AEAT could not be reached: the records will be sent again automatically.', 'factova' ),
			'queue_stuck'            => __( 'Some billing records have been waiting to be sent for more than 24 hours.', 'factova' ),
			'envelope_error'         => __( 'The AEAT refused a submission as a whole: sending is paused and will be retried.', 'factova' ),
			'certificate'            => __( 'The certificate could not be used to send to the AEAT: sending is paused. Upload a valid certificate.', 'factova' ),
			'certificate_expiry'     => __( 'The certificate used to send to the AEAT expires soon. Renew it and upload the new one.', 'factova' ),
			'consent'                => __( 'Sending to the AEAT is paused because the consent was withdrawn.', 'factova' ),
			'chain_integrity'        => __( 'The integrity check of the invoice chain failed: issuing is blocked. Do not edit the database; see Facturas > Tools.', 'factova' ),
			'consent_outdated'       => __( 'The consent texts of Factova changed: issuing and sending are paused until you accept them again in the setup.', 'factova' ),
			'key_changed'            => __( 'The encryption key of the site changed (security keys of wp-config.php or FACTOVA_SECRET). Issuing is paused: confirm the change in Facturas > Tools.', 'factova' ),
			'possible_clone'         => __( 'This site looks like a copy of the shop: issuing and sending are paused until an administrator resolves it.', 'factova' ),
			'possible_restore'       => __( 'The AEAT already had an invoice with this number. It happens after restoring a backup, or when another shop or program invoices with your NIF and the same series (also in the test environment). Do not issue more invoices: go to Facturas > Tools > Restored backup. If another system uses your NIF, give Factova its own series prefixes in Settings. Issuing of invoices of this issuer is paused (all its series, in that environment) and orders wait in Pending until the recovery.', 'factova' ),
			'held_orders'            => __( 'Some orders are waiting for their invoice. Review them in Facturas > Pending.', 'factova' ),
			'rectification_pending'  => __( 'A corrective invoice is waiting in Facturas > Pending: an invoiced order was cancelled, or a refund needs your review.', 'factova' ),
			'rectification_rejected' => __( 'The AEAT rejected a corrective invoice. Correct it (subsanación) from Facturas.', 'factova' ),
			'missing_in_response'    => __( 'The AEAT answer did not include every record sent: they will be sent again.', 'factova' ),
		);
	}

	/**
	 * Raises an alert.
	 *
	 * @param string               $type Type.
	 * @param array<string, mixed> $data Data (shown in the email).
	 */
	public function raise( $type, $data = array() ): void {
		$type = sanitize_key( (string) $type );
		if ( '' === $type ) {
			return;
		}
		$state                    = self::state();
		$now                      = time();
		$active                   = $state['active'][ $type ] ?? array(
			'count'    => 0,
			'first'    => $now,
			'unsent'   => 0,
			'last_msg' => array(),
		);
		$active['count']          = (int) $active['count'] + 1;
		$active['unsent']         = (int) $active['unsent'] + 1;
		$active['last']           = $now;
		$active['last_msg']       = is_array( $data ) ? array_slice( $data, 0, 10, true ) : array();
		$state['active'][ $type ] = $active;
		self::save( $state );

		$last_sent = (int) ( $state['last_sent'][ $type ] ?? 0 );
		if ( $now - $last_sent >= self::INTERVAL ) {
			$this->send( $type );
		} elseif ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::SEND_HOOK, array(), 'factova' ) ) {
			as_schedule_single_action( $last_sent + self::INTERVAL, self::SEND_HOOK, array(), 'factova', true );
		}
	}

	/**
	 * Sends the grouped alerts whose hour has passed.
	 */
	public function send_due(): void {
		$state = self::state();
		foreach ( (array) ( $state['active'] ?? array() ) as $type => $active ) {
			if ( (int) ( $active['unsent'] ?? 0 ) > 0 && time() - (int) ( $state['last_sent'][ $type ] ?? 0 ) >= self::INTERVAL ) {
				$this->send( (string) $type );
			}
		}
	}

	/**
	 * Marks an alert as resolved (it leaves the Overview).
	 *
	 * @param string $type Type.
	 */
	public static function resolve( string $type ): void {
		$state = self::state();
		unset( $state['active'][ $type ] );
		self::save( $state );
	}

	/**
	 * Sets the count of an alert to what is really pending now (0 resolves it). 0.2.8: «orders
	 * waiting» counted every hold, also of orders already invoiced.
	 *
	 * @param string $type  Type.
	 * @param int    $count Real count.
	 */
	public static function sync_count( string $type, int $count ): void {
		$state = self::state();
		if ( ! isset( $state['active'][ $type ] ) ) {
			return;
		}
		if ( $count <= 0 ) {
			self::resolve( $type );
			return;
		}
		$state['active'][ $type ]['count'] = $count;
		self::save( $state );
	}

	/**
	 * «The AEAT rejected a record» counts the records still rejected (0.2.8, PRUEBAS-PREPORTAL N-1):
	 * once every rejection is corrected (subsanación accepted, it supersedes the rejected record) the
	 * alert closes.
	 */
	public static function sync_rejected(): void {
		if ( ! function_exists( 'factova' ) || ! factova()->container()->has( \Factova\Persistence\Connection::class ) ) {
			return;
		}
		self::sync_count( 'rejected', ( new \Factova\Persistence\QueueRepository( factova()->container()->get( \Factova\Persistence\Connection::class ) ) )->rejected_open() );
	}

	/**
	 * «Accepted with errors» counts the invoices still open in the current environment (0.2.8): the
	 * alert closes once every one is corrected, cancelled or marked «Reviewed».
	 */
	public static function sync_with_errors(): void {
		$warnings = self::warnings();
		if ( null !== $warnings ) {
			self::sync_count( 'accepted_with_errors', $warnings->count( (string) Settings::get( 'environment' ) ) );
		}
	}

	/**
	 * Query of the open warnings, or null without the plugin container (tests of the core).
	 */
	private static function warnings(): ?\Factova\Tools\AeatWarnings {
		if ( ! function_exists( 'factova' ) || ! factova()->container()->has( \Factova\Persistence\Connection::class ) ) {
			return null;
		}
		return new \Factova\Tools\AeatWarnings( factova()->container()->get( \Factova\Persistence\Connection::class ) );
	}

	/**
	 * Lines of the email for the open warnings: one block per message of the AEAT with its invoices
	 * (0.2.8, same criterion as the Overview). Empty when nothing is open.
	 *
	 * @return list<string>
	 */
	public static function with_errors_lines(): array {
		$warnings = self::warnings();
		if ( null === $warnings ) {
			return array();
		}
		$lines = array();
		foreach ( $warnings->groups( (string) Settings::get( 'environment' ) ) as $group ) {
			$lines[] = self::warning_title( $group['code'], $group['text'] );
			foreach ( $group['invoices'] as $invoice ) {
				$lines[] = '- ' . wp_strip_all_tags( $invoice['number'] ) . ': ' . admin_url( 'admin.php?page=factova#/invoices?id=' . $invoice['id'] );
			}
			$more = $group['count'] - count( $group['invoices'] );
			if ( $more > 0 ) {
				/* translators: %d: number of invoices not listed. */
				$lines[] = '- ' . sprintf( _n( 'and %d more', 'and %d more', $more, 'factova' ), $more ) . ': ' . admin_url( 'admin.php?page=factova#/invoices?status=accepted_with_errors&open=1' . ( null === $group['code'] ? '' : '&aeat_code=' . $group['code'] ) );
			}
			$lines[] = '';
		}
		return $lines;
	}

	/**
	 * «The AEAT warns about: <text> (code N)».
	 *
	 * @param int|null $code Error code of the AEAT.
	 * @param string   $text Its text.
	 */
	public static function warning_title( ?int $code, string $text ): string {
		// The text comes from the AEAT: plain text only (the alert email is text/plain).
		$text = trim( wp_strip_all_tags( $text ) );
		$text = '' !== $text ? $text : __( 'no description', 'factova' );
		if ( null === $code ) {
			/* translators: %s: message of the AEAT. */
			return sprintf( __( 'The AEAT warns about: %s', 'factova' ), $text );
		}
		/* translators: 1: message of the AEAT, 2: its error code. */
		return sprintf( __( 'The AEAT warns about: %1$s (code %2$d)', 'factova' ), $text, $code );
	}

	/**
	 * Active alerts for the Overview.
	 *
	 * @return list<array{type: string, message: string, count: int, last: string}>
	 */
	public static function active(): array {
		$labels = self::labels();
		$out    = array();
		foreach ( (array) ( self::state()['active'] ?? array() ) as $type => $active ) {
			$out[] = array(
				'type'    => (string) $type,
				'message' => $labels[ $type ] ?? (string) $type,
				'count'   => (int) ( $active['count'] ?? 0 ),
				'last'    => gmdate( 'Y-m-d H:i:s', (int) ( $active['last'] ?? 0 ) ),
			);
		}
		return $out;
	}

	/**
	 * Dispatcher outcome → alerts.
	 *
	 * @param mixed $chain_id Chain.
	 * @param mixed $outcome  DispatchOutcome.
	 */
	public function on_dispatch( $chain_id, $outcome ): void {
		if ( ! $outcome instanceof \Factova\Queue\DispatchOutcome ) {
			return;
		}
		// 0.2.8 (PRUEBAS-PREPORTAL): an exchange with the AEAT that worked closes the alerts of the
		// connection (they stayed active after the connection came back).
		if ( \Factova\Queue\DispatchOutcome::SENT === $outcome->status ) {
			foreach ( array( 'incident', 'envelope_error', 'certificate', 'missing_in_response' ) as $type ) {
				if ( ! in_array( $type, $outcome->alerts, true ) ) {
					self::resolve( $type );
				}
			}
			self::sync_rejected();
			self::sync_with_errors();
		}
		// 0.2.8 (punto 16): a duplicate the AEAT already had blocks the chain until the recovery.
		if ( in_array( 'possible_restore', $outcome->alerts, true ) && function_exists( 'factova' ) && factova()->container()->has( \Factova\Integrity\RestoreGuard::class ) ) {
			factova()->container()->get( \Factova\Integrity\RestoreGuard::class )->signal_duplicate( (int) $chain_id );
		}
		foreach ( array_unique( $outcome->alerts ) as $alert ) {
			$this->raise(
				(string) $alert,
				array(
					'chain'  => (int) $chain_id,
					'detail' => mb_substr( $outcome->detail, 0, 300 ),
				)
			);
		}
	}

	/**
	 * Held order → grouped alert.
	 *
	 * @param mixed $order_id Order.
	 * @param mixed $reason   HoldReason.
	 */
	public function on_held( $order_id, $reason ): void {
		$code = $reason instanceof \Factova\Orders\HoldReason ? $reason->code : '';
		// "Setup incomplete" is expected until the wizard ends: no email for it.
		if ( \Factova\Orders\HoldReason::SETUP_INCOMPLETE === $code ) {
			return;
		}
		// A corrective invoice waiting has its own alert (Orders\RectificationEvents).
		if ( isset( $this->rectification_orders[ (int) $order_id ] ) ) {
			return;
		}
		$this->raise(
			'held_orders',
			array(
				'order'  => (int) $order_id,
				'reason' => $code,
			)
		);
	}

	/**
	 * Sends the email of a type.
	 *
	 * @param string $type Type.
	 */
	private function send( string $type ): void {
		$state  = self::state();
		$active = $state['active'][ $type ] ?? null;
		if ( ! is_array( $active ) ) {
			return;
		}
		// 0.2.8: the invoices still open, read now; nothing open means nothing to say.
		$details = array();
		if ( 'accepted_with_errors' === $type ) {
			$details = self::with_errors_lines();
			if ( array() === $details && null !== self::warnings() ) {
				self::resolve( $type );
				return;
			}
		}
		$settings = (array) Settings::get( 'alerts' );
		$sent     = false;
		if ( false !== ( $settings['enabled'] ?? true ) ) {
			$to      = '' !== (string) ( $settings['emails'] ?? '' ) ? array_map( 'trim', explode( ',', (string) $settings['emails'] ) ) : array( (string) get_option( 'admin_email' ) );
			$labels  = self::labels();
			$site    = wp_strip_all_tags( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
			$message = $labels[ $type ] ?? $type;
			/* translators: 1: site name, 2: alert text. */
			$subject = sprintf( __( '[%1$s] Factova: %2$s', 'factova' ), $site, mb_substr( $message, 0, 80 ) );
			$lines   = array(
				$message,
				'',
				/* translators: %d: number of times. */
				sprintf( _n( 'It happened %d time since the last email.', 'It happened %d times since the last email.', (int) $active['unsent'], 'factova' ), (int) $active['unsent'] ),
			);
			if ( array() !== $details ) {
				$lines[] = '';
				$lines   = array_merge( $lines, $details );
			} else {
				foreach ( (array) $active['last_msg'] as $key => $value ) {
					$lines[] = sanitize_key( (string) $key ) . ': ' . wp_strip_all_tags( is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ) );
				}
			}
			$lines[] = '';
			$lines[] = admin_url( 'admin.php?page=factova' );
			// 0.2.8 (REVISION-PREVIA-WPORG R8-I2): plain text, also if another plugin sets HTML mail.
			$sent = wp_mail( $to, $subject, implode( "\n", $lines ), array( 'Content-Type: text/plain; charset=UTF-8' ) );
		}
		$state['active'][ $type ]['unsent'] = 0;
		$state['last_sent'][ $type ]        = time();
		self::save( $state );
		/**
		 * Fires after an alert email was sent (or skipped because alerts are disabled).
		 *
		 * @since 0.5.0
		 *
		 * @param string $type Alert type.
		 * @param bool   $sent Whether wp_mail accepted it.
		 */
		do_action( 'factova_alert_sent', $type, $sent );
	}

	/**
	 * State.
	 *
	 * @return array<string, mixed>
	 */
	private static function state(): array {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Saves the state (not autoloaded).
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function save( array $state ): void {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $state, '', false );
			return;
		}
		update_option( self::OPTION, $state, false );
	}
}
