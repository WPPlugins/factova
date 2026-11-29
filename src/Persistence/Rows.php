<?php
/**
 * Generic INSERT.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and runs an INSERT from an associative array. The only write primitive the insert-only
 * repositories have.
 *
 * @since 0.2.0
 */
final class Rows {

	/**
	 * Inserts a row and returns the generated id (0 for tables without AUTO_INCREMENT).
	 *
	 * @param Connection                          $db     Connection.
	 * @param string                              $table  Full table name.
	 * @param array<string, string|int|bool|null> $row    Column => value.
	 * @param bool                                $ignore INSERT IGNORE.
	 * @throws \InvalidArgumentException On an invalid column name (database errors throw DbException).
	 */
	public static function insert( Connection $db, string $table, array $row, bool $ignore = false ): int {
		$columns      = array();
		$placeholders = array();
		$values       = array();
		foreach ( $row as $column => $value ) {
			if ( ! preg_match( '/^[a-z][a-z0-9_]*$/', $column ) ) {
				throw new \InvalidArgumentException( 'Invalid column name.' );
			}
			$columns[]      = '`' . $column . '`';
			$placeholders[] = is_int( $value ) || is_bool( $value ) ? '%d' : '%s';
			$values[]       = is_bool( $value ) ? (int) $value : $value;
		}
		$db->execute(
			sprintf( 'INSERT %sINTO `%s` (%s) VALUES (%s)', $ignore ? 'IGNORE ' : '', $table, implode( ', ', $columns ), implode( ', ', $placeholders ) ),
			$values
		);
		return $db->insert_id();
	}
}
