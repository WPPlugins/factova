<?php
/**
 * Database schema: the twelve Factova tables.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * Table definitions (ARCHITECTURE § 2.1).
 *
 * - Every table is InnoDB (explicit ENGINE): the issuer needs row locks and transactions.
 * - Amounts are BIGINT cents; tax rates DECIMAL(5,2); internal dates in UTC (`*_gmt`) and, apart,
 *   the exact strings that go to the XML.
 * - The six fiscal tables are insert-only. No code may UPDATE or DELETE them (PHPStan rule
 *   `factova.fiscalTableMutation` and bin/check-fiscal-sql.sh).
 *
 * Column names avoid MySQL reserved words: the architecture's `lines` column is `line_items`.
 *
 * Schema 4 (0.2.8): no table change; the migration deletes the certificates of retired issuers.
 *
 * Schema 3 (0.2.8): `factova_invoices.issuer_data` freezes the issuer's NIF, name and postal address
 * with each new invoice (NULL in older invoices, which keep reading `factova_issuers`), and
 * `recipient_address` the postal address of the recipient of a complete invoice (art. 6.1.e).
 *
 * A chain belongs to an issuer, an environment and an installation number: a reinstall is a new
 * billing system with a new chain (AEAT developer FAQ § 4; DECISIONES 14-11-2026).
 *
 * @since 0.1.0
 */
final class Schema {

	/**
	 * Insert-only fiscal tables (suffixes, without the WordPress prefix).
	 *
	 * @var string[]
	 */
	public const FISCAL_TABLES = array(
		'factova_invoices',
		'factova_invoice_taxes',
		'factova_records',
		'factova_submissions',
		'factova_responses',
		'factova_events',
	);

	/**
	 * Mutable tables (configuration, counters under lock, chain heads, sending state).
	 *
	 * @var string[]
	 */
	public const MUTABLE_TABLES = array(
		'factova_issuers',
		'factova_credentials',
		'factova_series',
		'factova_chains',
		'factova_queue',
		'factova_dispatch_state',
	);

	/**
	 * All twelve table suffixes.
	 *
	 * @return string[]
	 */
	public static function table_suffixes(): array {
		return array_merge( self::MUTABLE_TABLES, self::FISCAL_TABLES );
	}

	/**
	 * Full table name with the site prefix.
	 *
	 * @param string $suffix Table suffix, e.g. `factova_invoices`.
	 */
	public static function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . $suffix;
	}

	/**
	 * CREATE TABLE statements in the format dbDelta() expects.
	 *
	 * @param string|null $prefix  Table prefix (default: the site's).
	 * @param string|null $charset Charset clause (default: the site's).
	 * @return array<string, string> Suffix => SQL.
	 */
	public static function create_statements( ?string $prefix = null, ?string $charset = null ): array {
		global $wpdb;

		$charset ??= $wpdb->get_charset_collate();
		$engine    = 'ENGINE=InnoDB';
		$p         = $prefix ?? $wpdb->prefix;

		$sql = array();

		$sql['factova_issuers'] = "CREATE TABLE {$p}factova_issuers (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  nif varchar(9) NOT NULL,
  name varchar(120) NOT NULL,
  address longtext NULL,
  tax_territory varchar(20) NOT NULL DEFAULT 'common',
  status varchar(20) NOT NULL DEFAULT 'active',
  created_at_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY nif (nif)
) {$engine} {$charset};";

		$sql['factova_credentials'] = "CREATE TABLE {$p}factova_credentials (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  issuer_id bigint(20) unsigned NULL,
  kind varchar(20) NOT NULL,
  subject_cn varchar(255) NOT NULL DEFAULT '',
  subject_nif varchar(20) NOT NULL DEFAULT '',
  issuer_dn text NULL,
  serial varchar(128) NOT NULL DEFAULT '',
  not_before datetime NULL,
  not_after datetime NULL,
  sha256_fingerprint char(64) NOT NULL,
  ciphertext longblob NOT NULL,
  nonce varbinary(64) NOT NULL,
  key_ref varchar(20) NOT NULL,
  created_at_gmt datetime NOT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY issuer_id (issuer_id)
) {$engine} {$charset};";

		$sql['factova_series'] = "CREATE TABLE {$p}factova_series (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  issuer_id bigint(20) unsigned NOT NULL,
  environment varchar(10) NOT NULL,
  code varchar(20) NOT NULL,
  kind varchar(30) NOT NULL,
  year smallint(5) unsigned NOT NULL,
  format varchar(60) NOT NULL,
  next_number bigint(20) unsigned NOT NULL DEFAULT 1,
  issued_count bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY issuer_env_code_year (issuer_id,environment,code,year)
) {$engine} {$charset};";

		$sql['factova_chains'] = "CREATE TABLE {$p}factova_chains (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  issuer_id bigint(20) unsigned NOT NULL,
  environment varchar(10) NOT NULL,
  installation_number varchar(100) NOT NULL,
  last_seq bigint(20) unsigned NOT NULL DEFAULT 0,
  last_record_id bigint(20) unsigned NULL,
  last_hash char(64) NULL,
  last_generated_at varchar(25) NULL,
  last_id_factura longtext NULL,
  created_at_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY issuer_env_installation (issuer_id,environment,installation_number)
) {$engine} {$charset};";

		$sql['factova_invoices'] = "CREATE TABLE {$p}factova_invoices (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  issuer_id bigint(20) unsigned NOT NULL,
  environment varchar(10) NOT NULL,
  series_id bigint(20) unsigned NOT NULL,
  num_serie_factura varchar(60) NOT NULL,
  issue_date char(10) NOT NULL,
  operation_date char(10) NULL,
  invoice_type char(2) NOT NULL,
  rectification_type char(1) NULL,
  source varchar(20) NOT NULL,
  order_id bigint(20) unsigned NULL,
  refund_id bigint(20) unsigned NULL,
  order_original_key bigint(20) unsigned NULL,
  recipient longtext NULL,
  line_items longtext NOT NULL,
  totals longtext NOT NULL,
  refs longtext NULL,
  currency char(3) NOT NULL,
  cuota_total bigint(20) NOT NULL,
  importe_total bigint(20) NOT NULL,
  issuer_data longtext NULL,
  recipient_address longtext NULL,
  snapshot_hash char(64) NOT NULL,
  created_at_gmt datetime NOT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  UNIQUE KEY issuer_env_number (issuer_id,environment,num_serie_factura),
  UNIQUE KEY order_original (order_original_key,environment),
  KEY order_id (order_id),
  KEY refund_id (refund_id)
) {$engine} {$charset};";

		$sql['factova_invoice_taxes'] = "CREATE TABLE {$p}factova_invoice_taxes (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  invoice_id bigint(20) unsigned NOT NULL,
  impuesto char(2) NOT NULL,
  clave_regimen char(2) NULL,
  calificacion char(2) NULL,
  exencion char(2) NULL,
  tipo decimal(5,2) NULL,
  base bigint(20) NOT NULL,
  cuota bigint(20) NULL,
  tipo_re decimal(5,2) NULL,
  cuota_re bigint(20) NULL,
  wc_rate_id bigint(20) unsigned NULL,
  PRIMARY KEY  (id),
  KEY invoice_id (invoice_id)
) {$engine} {$charset};";

		$sql['factova_records'] = "CREATE TABLE {$p}factova_records (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  chain_id bigint(20) unsigned NOT NULL,
  seq bigint(20) unsigned NOT NULL,
  invoice_id bigint(20) unsigned NOT NULL,
  kind varchar(10) NOT NULL,
  subsanacion char(1) NULL,
  rechazo_previo char(1) NULL,
  sin_registro_previo char(1) NULL,
  generated_at varchar(25) NOT NULL,
  prev_hash char(64) NULL,
  hash char(64) NOT NULL,
  hash_input text NOT NULL,
  record_xml longtext NOT NULL,
  xsd_version varchar(10) NOT NULL,
  software_version varchar(50) NOT NULL,
  installation_number varchar(100) NOT NULL,
  integrity_mac char(64) NOT NULL,
  created_at_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY chain_seq (chain_id,seq),
  UNIQUE KEY hash (hash),
  KEY invoice_id (invoice_id)
) {$engine} {$charset};";

		$sql['factova_queue'] = "CREATE TABLE {$p}factova_queue (
  record_id bigint(20) unsigned NOT NULL,
  chain_id bigint(20) unsigned NOT NULL,
  status varchar(25) NOT NULL DEFAULT 'pending',
  attempts int(10) unsigned NOT NULL DEFAULT 0,
  next_attempt_at_gmt datetime NOT NULL,
  last_submission_id bigint(20) unsigned NULL,
  incident tinyint(1) NOT NULL DEFAULT 0,
  needs_action tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (record_id),
  KEY chain_status_next (chain_id,status,next_attempt_at_gmt),
  KEY status_action (status,needs_action)
) {$engine} {$charset};";

		$sql['factova_dispatch_state'] = "CREATE TABLE {$p}factova_dispatch_state (
  chain_id bigint(20) unsigned NOT NULL,
  next_allowed_at_gmt datetime NULL,
  wait_seconds int(10) unsigned NOT NULL DEFAULT 60,
  locked_until_gmt datetime NULL,
  paused_reason varchar(20) NULL,
  last_success_at_gmt datetime NULL,
  PRIMARY KEY  (chain_id)
) {$engine} {$charset};";

		$sql['factova_submissions'] = "CREATE TABLE {$p}factova_submissions (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  chain_id bigint(20) unsigned NOT NULL,
  environment varchar(10) NOT NULL,
  endpoint varchar(255) NOT NULL,
  record_count int(10) unsigned NOT NULL,
  incident_flag tinyint(1) NOT NULL DEFAULT 0,
  request_xml longblob NOT NULL,
  http_status smallint(5) unsigned NULL,
  response_xml longblob NULL,
  csv varchar(64) NULL,
  estado_envio varchar(25) NULL,
  wait_seconds int(10) unsigned NULL,
  transport_error text NULL,
  started_at_gmt datetime NOT NULL,
  finished_at_gmt datetime NULL,
  server_date varchar(64) NULL,
  PRIMARY KEY  (id),
  KEY chain_id (chain_id)
) {$engine} {$charset};";

		$sql['factova_responses'] = "CREATE TABLE {$p}factova_responses (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  submission_id bigint(20) unsigned NOT NULL,
  record_id bigint(20) unsigned NOT NULL,
  estado_registro varchar(25) NOT NULL,
  error_code int(10) unsigned NULL,
  error_text text NULL,
  duplicate_info longtext NULL,
  received_at_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY submission_id (submission_id),
  KEY record_id (record_id)
) {$engine} {$charset};";

		$sql['factova_events'] = "CREATE TABLE {$p}factova_events (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type varchar(50) NOT NULL,
  actor_user_id bigint(20) unsigned NULL,
  payload longtext NOT NULL,
  created_at_gmt datetime NOT NULL,
  prev_mac char(64) NULL,
  mac char(64) NOT NULL,
  PRIMARY KEY  (id),
  KEY type (type)
) {$engine} {$charset};";

		return $sql;
	}
}
