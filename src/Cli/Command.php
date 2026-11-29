<?php
/**
 * WP-CLI commands (read only).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Cli;

use Factova\Core\Settings;
use Factova\Integrity\ChainVerifier;
use Factova\Persistence\ChainRepository;
use Factova\Tools\Doctor;
use Factova\Tools\InvoiceQuery;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the state of Factova. There is no command that issues, edits, deletes or sends anything
 * (ARCHITECTURE § 7.1, criterion 8.1.9).
 *
 * @since 0.5.0
 */
final class Command {

	/**
	 * Constructor.
	 *
	 * @param InvoiceQuery    $query    Queries.
	 * @param ChainVerifier   $verifier Verifier.
	 * @param ChainRepository $chains   Chains.
	 * @param Doctor          $doctor   Diagnosis.
	 */
	public function __construct( private InvoiceQuery $query, private ChainVerifier $verifier, private ChainRepository $chains, private Doctor $doctor ) {
	}

	/**
	 * Shows every chain: environment, last sequence, pending records and pause.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args );
		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $this->query->chains(), array( 'id', 'environment', 'installation_number', 'last_seq', 'pending', 'needs_action', 'paused_reason', 'last_success_at_gmt' ) );
	}

	/**
	 * Verifies the chains (fingerprints, sequence, internal MACs) without changing anything.
	 *
	 * ## OPTIONS
	 *
	 * [--chain=<id>]
	 * : Only this chain.
	 *
	 * @param array<int, string>    $args       Positional.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function verify( array $args, array $assoc_args ): void {
		unset( $args );
		$ids    = isset( $assoc_args['chain'] ) ? array( (int) $assoc_args['chain'] ) : $this->chains->ids();
		$failed = 0;
		foreach ( $ids as $id ) {
			$result = $this->verifier->verify( $id );
			if ( $result->ok() ) {
				\WP_CLI::log( sprintf( 'Chain %d: OK (%d records).', $id, $result->checked ) );
			} else {
				++$failed;
				\WP_CLI::warning( sprintf( 'Chain %d: %s', $id, implode( ', ', array_slice( $result->codes(), 0, 20 ) ) ) );
			}
		}
		$events = $this->verifier->verify_events();
		if ( ! $events->ok() ) {
			++$failed;
			\WP_CLI::warning( 'Events: ' . implode( ', ', array_slice( $events->codes(), 0, 20 ) ) );
		}
		if ( $failed ) {
			\WP_CLI::error( 'Verification failed.' );
		}
		\WP_CLI::success( 'Every chain and the event log are consistent.' );
	}

	/**
	 * Lists invoices of the current environment.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : F1, F2, F3, R1 to R5.
	 *
	 * [--status=<status>]
	 * : pending, accepted, accepted_with_errors or rejected.
	 *
	 * [--page=<page>]
	 * : Page (20 per page).
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function invoices( array $args, array $assoc_args ): void {
		unset( $args );
		$list = $this->query->list(
			array(
				'environment' => (string) Settings::get( 'environment' ),
				'type'        => (string) ( $assoc_args['type'] ?? '' ),
				'status'      => (string) ( $assoc_args['status'] ?? '' ),
				'page'        => (int) ( $assoc_args['page'] ?? 1 ),
			)
		);
		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $list['items'], array( 'id', 'number', 'issue_date', 'type', 'order_id', 'total', 'aeat_status' ) );
	}

	/**
	 * Diagnosis for support (no keys, certificates or customer data).
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function doctor( array $args, array $assoc_args ): void {
		unset( $args );
		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $this->doctor->report(), array( 'label', 'value', 'ok' ) );
	}
}
