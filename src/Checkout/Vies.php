<?php
/**
 * Optional VIES check.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Checkout;

use Factova\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Checks an EU VAT number in the European Commission VIES REST service
 * (https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number, verified on 14-11-2026
 * against the official OpenAPI contract and the test service).
 *
 * Disabled by default and only after the merchant's explicit activation (ARCHITECTURE § 5.3): it is
 * the only external call besides the AEAT. Sends only the country code and the number (and the
 * merchant's own VAT number only if "request identifier" is enabled). 8 s timeout, 24 h cache.
 * VIES being down never blocks the checkout: the result is "unavailable".
 *
 * @since 0.3.0
 */
final class Vies {

	public const URL         = 'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number';
	public const META        = '_factova_vies';
	public const VALID       = 'valid';
	public const INVALID     = 'invalid';
	public const UNAVAILABLE = 'unavailable';

	/**
	 * Constructor.
	 *
	 * @param string|null $requester_vat Merchant VAT number for the request identifier, or null.
	 */
	public function __construct( private ?string $requester_vat = null ) {
	}

	/**
	 * Client with the merchant's VAT number as requester when the setting is on (AUDITORIA L2):
	 * VIES then returns a consultation number that proves the check.
	 */
	public static function from_settings(): self {
		if ( true !== Settings::get( 'vies_requester' ) ) {
			return new self();
		}
		global $wpdb;
		$nif = (string) $wpdb->get_var( $wpdb->prepare( "SELECT nif FROM {$wpdb->prefix}factova_issuers WHERE status = %s ORDER BY id LIMIT 1", 'active' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Issuer NIF, read once per check.
		return new self( '' === $nif ? null : 'ES' . $nif );
	}

	/**
	 * Whether the merchant enabled VIES.
	 */
	public static function enabled(): bool {
		return true === Settings::get( 'vies_enabled' );
	}

	/**
	 * Checks a normalised EU VAT number with its prefix (e.g. DE123456789).
	 *
	 * @param string $vat_number VAT number.
	 * @return array{status: string, checked_at: string, request_identifier: string}|null Null when VIES is disabled.
	 */
	public function check( string $vat_number ): ?array {
		if ( ! self::enabled() || ! preg_match( '/^([A-Z]{2})([A-Z0-9]{2,12})$/', $vat_number, $m ) ) {
			return null;
		}
		$cache_key = 'factova_vies_' . md5( $vat_number );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$body = array(
			'countryCode' => $m[1],
			'vatNumber'   => $m[2],
		);
		if ( null !== $this->requester_vat && preg_match( '/^([A-Z]{2})([A-Z0-9]+)$/', $this->requester_vat, $r ) ) {
			$body['requesterMemberStateCode'] = $r[1];
			$body['requesterNumber']          = $r[2];
		}

		$response = wp_remote_post(
			self::URL,
			array(
				'timeout' => 8,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'    => (string) wp_json_encode( $body ),
			)
		);

		$result = array(
			'status'             => self::UNAVAILABLE,
			'checked_at'         => gmdate( 'Y-m-d H:i:s' ),
			'request_identifier' => '',
		);
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$data       = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$user_error = is_array( $data ) ? strtoupper( (string) ( $data['userError'] ?? '' ) ) : '';
			// AUDITORIA L8: a member state that is not available is not an "invalid" number.
			if ( is_array( $data ) && isset( $data['valid'] ) && is_bool( $data['valid'] ) && ( $data['valid'] || in_array( $user_error, array( '', 'VALID', 'INVALID' ), true ) ) ) {
				$result['status']             = $data['valid'] ? self::VALID : self::INVALID;
				$result['request_identifier'] = (string) ( $data['requestIdentifier'] ?? '' );
			}
		}
		// Only definitive answers are cached; "unavailable" is retried next time.
		if ( self::UNAVAILABLE !== $result['status'] ) {
			set_transient( $cache_key, $result, DAY_IN_SECONDS );
		}
		return $result;
	}
}
