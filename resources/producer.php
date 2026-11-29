<?php
/**
 * Identity of the producer of the billing system (SistemaInformatico block).
 *
 * Single source shared with the responsible declaration (ARCHITECTURE § 7.4). `system_id` = FV
 * (DECISIONES 14-11-2026). Producer: natural person (Alvaro, 14-11-2026), with the address, place
 * and date of signature of the responsible declaration.
 * Tests inject a test producer through the open SoftwareIdentityFactory service, from tests/ only.
 *
 * @package Factova
 */

defined( 'ABSPATH' ) || exit;

return array(
	'name'           => 'Álvaro Alonso Parrondo',                    // NombreRazon of the producer (max. 120).
	'nif'            => '51543822V',                                 // NIF of the producer (9 characters).
	'system_name'    => 'Factova',                                   // NombreSistemaInformatico (max. 30).
	'system_id'      => 'FV',                                        // IdSistemaInformatico (DECISIONES 14-11-2026).
	// Responsible declaration (resources/declaration.php).
	'address'        => 'C/ Sauce, 37, 28729 Navalafuente (Madrid)', // Full postal address of the producer.
	'contact'        => '',                                          // Other contact data (email or web), optional (art. 15.2).
	'sign_place'     => 'Madrid (España)',                           // Place of signature, with the country (art. 15.1 l; DECISIONES 17-11-2026, from 0.2.8).
	// Signature of THIS version only (AUDITORIA Z-2): the date is used only when signed_version is
	// exactly FACTOVA_VERSION; otherwise the declaration is a draft and bin/check-declaration.php fails.
	// Fill both with: php bin/sign-declarations.php DD-MM-YYYY.
	// Last date used: 14-11-2026 (declarations of 0.2.6 and earlier).
	'sign_date'      => '27-11-2026', // Date of signature (DD-MM-YYYY), set by Alvaro when he signs.
	'signed_version' => '0.2.10', // Version that date belongs to (e.g. 0.2.7).
);
