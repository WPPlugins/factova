<?php
/**
 * Sanitising of the settings written from the admin.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Setup;

use Factova\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Only known keys with valid values reach `factova_settings`. Neither `environment` nor
 * `issuing_enabled` can be written from here: the wizard and the consent manage them.
 *
 * @since 0.5.0
 */
final class SettingsSanitizer {

	/**
	 * Tax settings (wizard step 6 and Settings).
	 *
	 * @param array<string, mixed> $in Input.
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException When no paid status is chosen.
	 */
	public static function fiscal( array $in ): array {
		$out = array();
		if ( isset( $in['issue_statuses'] ) ) {
			// AUDITORIA M7: only paid statuses issue invoices.
			$valid    = function_exists( 'wc_get_is_paid_statuses' ) ? (array) wc_get_is_paid_statuses() : array( 'processing', 'completed' );
			$statuses = array_values( array_intersect( array_map( 'sanitize_key', (array) $in['issue_statuses'] ), $valid ) );
			if ( ! $statuses ) {
				throw new \InvalidArgumentException( 'issue_statuses' );
			}
			$out['issue_statuses'] = $statuses;
		}
		// 0.2.8: «Start invoicing from», a past or present day of the site (null: the first activation
		// of Factova). Reauditoría 9: never later once issuing is on, and a later day that leaves held
		// orders without invoice needs `confirm_issue_from`.
		if ( array_key_exists( 'issue_from', $in ) ) {
			$date = is_scalar( $in['issue_from'] ) ? trim( (string) $in['issue_from'] ) : '';
			if ( '' === $date ) {
				$out['issue_from'] = null;
			} else {
				$day = date_create_immutable_from_format( '!Y-m-d', $date, wp_timezone() );
				if ( false === $day || $day->format( 'Y-m-d' ) !== $date || $date > wp_date( 'Y-m-d' ) ) {
					throw new \InvalidArgumentException( 'issue_from' );
				}
				$out['issue_from'] = $date;
			}
			$confirmed = isset( $in['confirm_issue_from'] ) && true === $in['confirm_issue_from'];
			\Factova\Orders\IssueFrom::check_change( $out['issue_from'], $confirmed );
		}
		foreach ( array( 'retail' ) as $flag ) {
			if ( isset( $in[ $flag ] ) ) {
				$out[ $flag ] = (bool) $in[ $flag ];
			}
		}
		if ( isset( $in['series'] ) && is_array( $in['series'] ) ) {
			$series = (array) Settings::get( 'series' );
			foreach ( array_keys( $series ) as $kind ) {
				$row = $in['series'][ $kind ] ?? null;
				if ( is_array( $row ) && 2 === count( $row ) ) {
					$series[ $kind ] = array( strtoupper( trim( (string) array_values( $row )[0] ) ), trim( (string) array_values( $row )[1] ) );
				}
			}
			// AUDITORIA B2: unique codes and formats that start with their code, or nothing is saved.
			if ( array() !== \Factova\Issuing\SeriesPolicy::problems( $series ) ) {
				throw new \InvalidArgumentException( 'series_collision' );
			}
			$out['series'] = $series;
		}
		// 0.2.8 (punto 17): a NIF that also invoices from another shop or program needs its own series
		// prefixes; the AEAT identifies an invoice by NIF + number + date, also in the test environment.
		if ( array_key_exists( 'other_systems', $in ) ) {
			$out['other_systems'] = null === $in['other_systems'] ? null : (bool) $in['other_systems'];
		}
		$shared = array_key_exists( 'other_systems', $out ) ? $out['other_systems'] : Settings::get( 'other_systems' );
		if ( true === $shared && ! \Factova\Issuing\SeriesPolicy::own_prefixes( (array) ( $out['series'] ?? Settings::get( 'series' ) ) ) ) {
			throw new \InvalidArgumentException( 'series_shared_nif' );
		}
		if ( isset( $in['description'] ) ) {
			$description = trim( sanitize_text_field( (string) $in['description'] ) );
			if ( '' !== $description ) {
				$out['description'] = mb_substr( $description, 0, 500 );
			}
		}
		return $out;
	}

	/**
	 * Settings screen.
	 *
	 * @param array<string, mixed> $in Input.
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException When the series could collide.
	 */
	public static function settings( array $in ): array {
		$out = self::fiscal( $in );
		foreach ( array( 'vies_enabled', 'vies_exemption', 'vies_requester' ) as $flag ) {
			if ( isset( $in[ $flag ] ) ) {
				$out[ $flag ] = (bool) $in[ $flag ];
			}
		}
		if ( isset( $in['pdf'] ) && is_array( $in['pdf'] ) ) {
			$pdf        = (array) Settings::get( 'pdf' );
			$accent     = sanitize_hex_color( (string) ( $in['pdf']['accent'] ?? '' ) );
			$out['pdf'] = array(
				'template' => in_array( $in['pdf']['template'] ?? '', array( 'classic', 'modern' ), true ) ? (string) $in['pdf']['template'] : (string) $pdf['template'],
				'accent'   => null === $accent || '' === $accent ? (string) $pdf['accent'] : $accent,
				'logo_id'  => absint( $in['pdf']['logo_id'] ?? $pdf['logo_id'] ),
				'footer'   => mb_substr( sanitize_text_field( (string) ( $in['pdf']['footer'] ?? $pdf['footer'] ) ), 0, 200 ),
			);
		}
		if ( isset( $in['alerts'] ) && is_array( $in['alerts'] ) ) {
			$emails        = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', (string) ( $in['alerts']['emails'] ?? '' ) ) ) ) );
			$out['alerts'] = array(
				'enabled' => (bool) ( $in['alerts']['enabled'] ?? true ),
				'emails'  => implode( ', ', $emails ),
			);
		}
		return $out;
	}
}
