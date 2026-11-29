<?php
/**
 * Issuers (configuration).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * `factova_issuers`. Configuration data: changes are logged in `factova_events` by the admin layer.
 *
 * @since 0.2.0
 */
final class IssuerRepository {

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Creates an issuer.
	 *
	 * @param string $nif       NIF.
	 * @param string $name      Name.
	 * @param string $territory Tax territory.
	 */
	public function create( string $nif, string $name, string $territory = 'common' ): int {
		return Rows::insert(
			$this->db,
			$this->db->prefix() . 'factova_issuers',
			array(
				'nif'            => $nif,
				'name'           => $name,
				'tax_territory'  => $territory,
				'status'         => 'active',
				'created_at_gmt' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * Issuer by id.
	 *
	 * @param int $id Id.
	 * @return array<string, string|null>|null
	 */
	public function find( int $id ): ?array {
		$p = $this->db->prefix();
		return $this->db->row( "SELECT * FROM {$p}factova_issuers WHERE id = %d", array( $id ) );
	}

	/**
	 * First active issuer (the Lite has one).
	 *
	 * @return array<string, string|null>|null
	 */
	public function first_active(): ?array {
		$p = $this->db->prefix();
		return $this->db->row( "SELECT * FROM {$p}factova_issuers WHERE status = %s ORDER BY id ASC LIMIT 1", array( 'active' ) );
	}

	/**
	 * Updates the name (configuration change).
	 *
	 * @param int    $id   Id.
	 * @param string $name Name.
	 */
	public function rename( int $id, string $name ): void {
		$p = $this->db->prefix();
		$this->db->execute( "UPDATE {$p}factova_issuers SET name = %s WHERE id = %d", array( $name, $id ) );
	}

	/**
	 * Updates the postal address (configuration, shown on the PDF).
	 *
	 * @param int    $id      Id.
	 * @param string $address Address.
	 */
	public function set_address( int $id, string $address ): void {
		$p = $this->db->prefix();
		$this->db->execute( "UPDATE {$p}factova_issuers SET address = %s WHERE id = %d", array( $address, $id ) );
	}

	/**
	 * Retires an issuer without invoices (the NIF was mistyped in the wizard).
	 *
	 * @param int $id Id.
	 */
	public function retire( int $id ): void {
		$p = $this->db->prefix();
		$this->db->execute( "UPDATE {$p}factova_issuers SET status = %s WHERE id = %d", array( 'retired', $id ) );
	}

	/**
	 * Every active issuer (one, or several with an extension).
	 *
	 * @return list<array<string, string|null>>
	 */
	public function active(): array {
		$p = $this->db->prefix();
		return $this->db->rows( "SELECT * FROM {$p}factova_issuers WHERE status = %s ORDER BY id ASC", array( 'active' ) );
	}
}
