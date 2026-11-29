<?php
/**
 * Stored certificates (encrypted).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * `factova_credentials`: a credential, not fiscal data, so it can be replaced and deleted.
 *
 * @since 0.2.0
 */
final class CredentialRepository {

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Inserts.
	 *
	 * @param array<string, string|int|null> $row Columns.
	 */
	public function insert( array $row ): int {
		return Rows::insert( $this->db, $this->db->prefix() . 'factova_credentials', $row );
	}

	/**
	 * By id.
	 *
	 * @param int $id Id.
	 * @return array<string, string|null>|null
	 */
	public function find( int $id ): ?array {
		$p = $this->db->prefix();
		return $this->db->row( "SELECT * FROM {$p}factova_credentials WHERE id = %d", array( $id ) );
	}

	/**
	 * Newest credential for an issuer, or the newest representative one valid for any issuer.
	 *
	 * @param int $issuer_id Issuer.
	 * @return array<string, string|null>|null
	 */
	public function latest_for( int $issuer_id ): ?array {
		$p = $this->db->prefix();
		return $this->db->row( "SELECT * FROM {$p}factova_credentials WHERE issuer_id = %d OR issuer_id IS NULL ORDER BY (issuer_id IS NULL) ASC, id DESC LIMIT 1", array( $issuer_id ) );
	}

	/**
	 * Deletes a credential (replacement or removal by the merchant).
	 *
	 * @param int $id Id.
	 */
	public function delete( int $id ): void {
		$p = $this->db->prefix();
		$this->db->execute( "DELETE FROM {$p}factova_credentials WHERE id = %d", array( $id ) );
	}

	/**
	 * Replaces the encrypted data of a credential (0.2.10: the same certificate encrypted again with a new
	 * key). The certificate itself, its issuer and its dates do not change.
	 *
	 * @since 0.2.10
	 *
	 * @param int    $id         Id.
	 * @param string $ciphertext Ciphertext.
	 * @param string $nonce      Nonce.
	 * @param string $key_ref    Key source and algorithm, e.g. `secret/sodium`.
	 */
	public function replace_secret( int $id, string $ciphertext, string $nonce, string $key_ref ): void {
		$p = $this->db->prefix();
		$this->db->execute( "UPDATE {$p}factova_credentials SET ciphertext = %s, nonce = %s, key_ref = %s WHERE id = %d", array( $ciphertext, $nonce, $key_ref, $id ) );
	}

	/**
	 * Credentials of an issuer (not the shared ones, issuer_id NULL), newest first, without the
	 * encrypted data.
	 *
	 * @since 0.2.8
	 *
	 * @param int $issuer_id Issuer.
	 * @return list<array<string, string|null>>
	 */
	public function for_issuer( int $issuer_id ): array {
		$p = $this->db->prefix();
		return array_values( $this->db->rows( "SELECT id, issuer_id, kind, subject_cn, subject_nif, sha256_fingerprint, not_after, created_at_gmt FROM {$p}factova_credentials WHERE issuer_id = %d ORDER BY id DESC", array( $issuer_id ) ) );
	}

	/**
	 * Deletes the credentials of an issuer, except one (the one just uploaded): a replaced
	 * certificate leaves no encrypted copy behind (0.2.8).
	 *
	 * @since 0.2.8
	 *
	 * @param int $issuer_id Issuer.
	 * @param int $except    Credential to keep (0: none).
	 * @return list<int> Deleted ids.
	 */
	public function delete_for_issuer( int $issuer_id, int $except = 0 ): array {
		$deleted = array();
		foreach ( $this->for_issuer( $issuer_id ) as $row ) {
			if ( (int) $row['id'] !== $except ) {
				$this->delete( (int) $row['id'] );
				$deleted[] = (int) $row['id'];
			}
		}
		return $deleted;
	}

	/**
	 * Moves the credentials of an issuer to another (a third-party certificate when a mistyped NIF
	 * is corrected before the first invoice), keeping only the newest.
	 *
	 * @since 0.2.8
	 *
	 * @param int $from Issuer retired.
	 * @param int $to   New issuer.
	 */
	public function reassign( int $from, int $to ): void {
		$rows = $this->for_issuer( $from );
		if ( ! $rows ) {
			return;
		}
		$keep = (int) $rows[0]['id'];
		$this->delete_for_issuer( $from, $keep );
		$p = $this->db->prefix();
		$this->db->execute( "UPDATE {$p}factova_credentials SET issuer_id = %d WHERE id = %d", array( $to, $keep ) );
	}
}
