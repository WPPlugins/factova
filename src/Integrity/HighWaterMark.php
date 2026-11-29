<?php
/**
 * High-water mark of each chain, outside the database.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Integrity;

defined( 'ABSPATH' ) || exit;

/**
 * After each COMMIT the highest seq and hash of the chain are written to a signed file outside the
 * database. If the database goes back (a database-only restore), its head is behind the mark and
 * issuing stops (ARCHITECTURE § 2.7). The mark never goes down.
 *
 * @since 0.2.0
 */
final class HighWaterMark {

	/**
	 * Constructor.
	 *
	 * @param string       $dir Private directory (created by the WordPress layer with index.php and .htaccess).
	 * @param IntegrityMac $mac MAC.
	 */
	public function __construct( private string $dir, private IntegrityMac $mac ) {
	}

	/**
	 * Raises the mark of a chain (never lowers it). Concurrent writers are serialised with flock().
	 *
	 * @param int    $chain_id Chain.
	 * @param int    $seq      Seq just committed.
	 * @param string $hash     Its hash.
	 */
	public function raise( int $chain_id, int $seq, string $hash ): void {
		if ( ! is_dir( $this->dir ) && ! mkdir( $this->dir, 0700, true ) && ! is_dir( $this->dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Private directory, also used without WordPress.
			return;
		}
		$path   = $this->path( $chain_id );
		$handle = fopen( $path, 'c+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flock() needs a stream.
		if ( false === $handle ) {
			return;
		}
		try {
			flock( $handle, LOCK_EX );
			$current = $this->decode( (string) stream_get_contents( $handle ) );
			if ( null !== $current && $current['seq'] >= $seq ) {
				return;
			}
			$data = sprintf( '%d|%d|%s', $chain_id, $seq, $hash );
			ftruncate( $handle, 0 );
			rewind( $handle );
			// phpcs:disable WordPress.WP.AlternativeFunctions -- Locked stream and plain JSON: also used without WordPress.
			fwrite(
				$handle,
				(string) json_encode(
					array(
						'chain_id' => $chain_id,
						'seq'      => $seq,
						'hash'     => $hash,
						'mac'      => $this->mac->mark( $data ),
					)
				)
			);
			// phpcs:enable
			fflush( $handle );
		} finally {
			flock( $handle, LOCK_UN );
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the locked stream opened above.
		}
	}

	/**
	 * Seals the mark again with the current key after a key change (AUDITORIA B1). Never lowers it:
	 * refuses when the stored mark is ahead of the given head (that would be a restore as well).
	 *
	 * @param int    $chain_id Chain.
	 * @param int    $seq      Head seq (verified).
	 * @param string $hash     Head hash.
	 * @return bool Whether it was written.
	 */
	public function reseal( int $chain_id, int $seq, string $hash ): bool {
		$current = $this->read( $chain_id );
		if ( null !== $current && $current['seq'] > $seq ) {
			return false;
		}
		$path = $this->path( $chain_id );
		if ( is_file( $path ) ) {
			file_put_contents( $path, '', LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Private file, also used without WordPress.
		}
		if ( $seq > 0 ) {
			$this->raise( $chain_id, $seq, $hash );
		}
		return true;
	}

	/**
	 * The mark of a chain.
	 *
	 * @param int $chain_id Chain.
	 * @return array{seq: int, hash: string, valid: bool}|null Null when there is no mark.
	 */
	public function read( int $chain_id ): ?array {
		$path = $this->path( $chain_id );
		if ( ! is_readable( $path ) ) {
			return null;
		}
		// Shared lock: a concurrent raise() truncates and rewrites the file under LOCK_EX, so an
		// unlocked read could see it empty or half-written and report a false restore.
		$handle = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flock() needs a stream.
		if ( false === $handle ) {
			return null;
		}
		flock( $handle, LOCK_SH );
		$content = (string) stream_get_contents( $handle );
		flock( $handle, LOCK_UN );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the locked stream opened above.
		if ( '' === $content ) {
			return null; // Created but never written (e.g. a crash before the first write).
		}
		$decoded = $this->decode( $content );
		return $decoded ?? array(
			'seq'   => 0,
			'hash'  => '',
			'valid' => false,
		);
	}

	/**
	 * Decodes and verifies the file content.
	 *
	 * @param string $content Content.
	 * @return array{seq: int, hash: string, valid: bool}|null
	 */
	private function decode( string $content ): ?array {
		if ( '' === $content ) {
			return null;
		}
		$data = json_decode( $content, true );
		if ( ! is_array( $data ) || ! isset( $data['chain_id'], $data['seq'], $data['hash'], $data['mac'] ) ) {
			return null;
		}
		$expected = $this->mac->mark( sprintf( '%d|%d|%s', (int) $data['chain_id'], (int) $data['seq'], (string) $data['hash'] ) );
		return array(
			'seq'   => (int) $data['seq'],
			'hash'  => (string) $data['hash'],
			'valid' => hash_equals( $expected, (string) $data['mac'] ),
		);
	}

	/**
	 * File of a chain.
	 *
	 * @param int $chain_id Chain.
	 */
	private function path( int $chain_id ): string {
		return rtrim( $this->dir, '/' ) . '/chainmark-' . $chain_id . '.json';
	}
}
