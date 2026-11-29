<?php
/**
 * Connection over $wpdb.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's connection. Uses the same mysqli handle as WordPress so transactions see the same
 * session. With HyperDB/LudicrousDB, reads are sent to the primary (ARCHITECTURE § 2.5).
 *
 * @since 0.2.0
 */
final class WpdbConnection implements Connection {

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb WordPress database object.
	 */
	public function __construct( private \wpdb $wpdb ) {
		if ( method_exists( $wpdb, 'send_reads_to_masters' ) ) {
			$wpdb->send_reads_to_masters();
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function prefix(): string {
		return $this->wpdb->prefix;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string       $sql  SQL.
	 * @param array<mixed> $args Arguments.
	 */
	public function execute( string $sql, array $args = array() ): int {
		return (int) $this->run( $sql, $args, 'query' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function insert_id(): int {
		return (int) $this->wpdb->insert_id;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string       $sql  SQL.
	 * @param array<mixed> $args Arguments.
	 */
	public function row( string $sql, array $args = array() ): ?array {
		return $this->rows( $sql, $args )[0] ?? null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string       $sql  SQL.
	 * @param array<mixed> $args Arguments.
	 */
	public function rows( string $sql, array $args = array() ): array {
		$rows = (array) $this->run( $sql, $args, 'get_results' );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[] = array_map( static fn( $v ): ?string => null === $v ? null : (string) $v, (array) $row );
		}
		return $out;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string       $sql  SQL.
	 * @param array<mixed> $args Arguments.
	 */
	public function value( string $sql, array $args = array() ): ?string {
		$row = $this->row( $sql, $args );
		return null === $row ? null : ( array_values( $row )[0] ?? null );
	}

	/**
	 * {@inheritDoc}
	 */
	public function begin(): void {
		$this->run( 'START TRANSACTION', array(), 'query' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function commit(): void {
		$this->run( 'COMMIT', array(), 'query' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function rollback(): void {
		$suppress = $this->wpdb->suppress_errors( true );
		$this->wpdb->query( 'ROLLBACK' );
		$this->wpdb->suppress_errors( $suppress );
	}

	/**
	 * Last error of wpdb ('' when none).
	 *
	 * @param \wpdb $wpdb Database.
	 */
	private static function last_error( \wpdb $wpdb ): string {
		return (string) $wpdb->last_error;
	}

	/**
	 * The query with its values through `$wpdb->prepare()` (0.2.8, review for WordPress.org). The
	 * placeholders are `%d` and `%s`, in order; `prepare()` has no NULL, so a null value turns its
	 * placeholder into the literal NULL first (the same SQL the persistence layer always sent).
	 *
	 * @param string       $sql  SQL with %d/%s placeholders.
	 * @param array<mixed> $args Arguments.
	 * @throws \InvalidArgumentException When the number of arguments does not match.
	 */
	public function prepare( string $sql, array $args ): string {
		if ( array() === $args ) {
			return $sql;
		}
		$args  = array_values( $args );
		$index = 0;
		$keep  = array();
		$sql   = (string) preg_replace_callback(
			'/%[ds]/',
			static function ( array $m ) use ( &$index, &$keep, $args ): string {
				if ( ! array_key_exists( $index, $args ) ) {
					throw new \InvalidArgumentException( 'Missing SQL argument.' );
				}
				$value = $args[ $index++ ];
				if ( null === $value ) {
					return 'NULL';
				}
				$keep[] = '%d' === $m[0] ? (int) $value : (string) $value;
				return $m[0];
			},
			$sql
		);
		if ( count( $args ) !== $index ) {
			throw new \InvalidArgumentException( 'Too many SQL arguments.' );
		}
		if ( array() === $keep ) {
			// Only NULLs: no placeholder left; «%%» goes back to «%» as prepare() would do.
			return str_replace( '%%', '%', $sql );
		}
		return (string) $this->wpdb->prepare( $sql, ...$keep ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The SQL of the persistence layer, with its %d/%s placeholders and their values in order.
	}

	/**
	 * Runs a query through wpdb and turns errors into DbException with the MySQL error number.
	 *
	 * @param string       $sql    SQL with %d/%s placeholders.
	 * @param array<mixed> $args   Arguments.
	 * @param string       $method `query` or `get_results`.
	 * @return mixed
	 * @throws DbException On error.
	 */
	private function run( string $sql, array $args, string $method ): mixed {
		$wpdb  = $this->wpdb;
		$query = $this->prepare( $sql, $args );

		$suppress         = $wpdb->suppress_errors( true );
		$wpdb->last_error = '';
		$result           = 'get_results' === $method ? $wpdb->get_results( $query, ARRAY_A ) : $wpdb->query( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $query comes from $this->prepare() just above, which runs $wpdb->prepare() with the %d/%s values; without values it is a fixed statement of the persistence layer (its own tables).
		$wpdb->suppress_errors( $suppress );

		$error = self::last_error( $wpdb );
		if ( '' !== $error ) {
			// The MySQL error number (1213 deadlock, 1205 lock wait) decides the retries of the callers.
			$dbh = $wpdb->__get( 'dbh' );
			throw new DbException( esc_html( $error ), $dbh instanceof \mysqli ? (int) $dbh->errno : 0 );
		}
		return $result;
	}
}
