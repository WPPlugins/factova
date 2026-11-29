<?php
/**
 * Responsible declaration of the installed version.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Legal;

use Factova\Pdf\Document;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 7.4. Resolves the markers of resources/declaration.php with resources/producer.php
 * and the version, for the «Acerca de» screen and for the PDF built by bin/build-declaration.php.
 * The same producer file feeds the SistemaInformatico block of every record, so the declaration and
 * the records cannot diverge.
 *
 * @since 0.5.0
 */
final class Declaration {

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $template Template (resources/declaration.php).
	 * @param array<string, mixed> $producer Producer (resources/producer.php).
	 * @param string               $version  Version.
	 */
	public function __construct( private array $template, private array $producer, private string $version ) {
	}

	/**
	 * From the files of the plugin.
	 */
	public static function from_resources(): self {
		$template = include FACTOVA_PATH . 'resources/declaration.php';
		$producer = include FACTOVA_PATH . 'resources/producer.php';
		return new self( is_array( $template ) ? $template : array(), is_array( $producer ) ? $producer : array(), FACTOVA_VERSION );
	}

	/**
	 * Whether the producer data that the records use are filled (name, NIF, system name and id) and
	 * those of the declaration besides the signature (address and place). The date of signature is
	 * NOT part of it (AUDITORIA AA-1): an unsigned version issues and sends exactly the same; see
	 * signed().
	 */
	public static function producer_ready(): bool {
		return array() === array_diff( self::from_resources()->missing(), array( '{FIRMA_FECHA}' ) );
	}

	/**
	 * Whether the declaration of this version is signed (date of signature given for this exact
	 * version). Unsigned, the declaration is a draft: nothing else changes.
	 */
	public function signed(): bool {
		return '' !== $this->sign_date() && ! in_array( '{FIRMA_FECHA}', $this->missing(), true );
	}

	/**
	 * Marker values.
	 *
	 * @return array<string, string>
	 */
	public function markers(): array {
		$p = $this->producer;
		return array(
			'{SISTEMA_NOMBRE}'      => (string) ( $p['system_name'] ?? '' ),
			'{SISTEMA_ID}'          => (string) ( $p['system_id'] ?? '' ),
			'{VERSION}'             => $this->version,
			'{PRODUCTOR_NOMBRE}'    => (string) ( $p['name'] ?? '' ),
			'{PRODUCTOR_NIF}'       => (string) ( $p['nif'] ?? '' ),
			'{PRODUCTOR_DIRECCION}' => (string) ( $p['address'] ?? '' ),
			'{PRODUCTOR_CONTACTO}'  => (string) ( $p['contact'] ?? '' ),
			'{FIRMA_LUGAR}'         => (string) ( $p['sign_place'] ?? '' ),
			'{FIRMA_FECHA}'         => $this->sign_date(),
		);
	}

	/**
	 * Date of signature, only when it was given for THIS version (AUDITORIA Z-2): `signed_version`
	 * of resources/producer.php must be exactly the version of the declaration. The signature of an
	 * earlier version is never reused: until it is updated, the declaration is a draft.
	 */
	public function sign_date(): string {
		return $this->signed_version() === $this->version ? (string) ( $this->producer['sign_date'] ?? '' ) : '';
	}

	/**
	 * Version the date of signature belongs to ('' when none).
	 */
	public function signed_version(): string {
		return (string) ( $this->producer['signed_version'] ?? '' );
	}

	/**
	 * Why the date of signature is not used ('' when it is, or when there is none to use).
	 */
	public function signature_problem(): string {
		if ( '' === (string) ( $this->producer['sign_date'] ?? '' ) || $this->signed_version() === $this->version ) {
			return '';
		}
		return '' === $this->signed_version()
			? 'sign_date has no signed_version: say which version was signed.'
			: 'sign_date belongs to version ' . $this->signed_version() . ', not to ' . $this->version . ': the signature of another version is not reused.';
	}

	/**
	 * Required markers still empty (the contact is optional).
	 *
	 * @return list<string>
	 */
	public function missing(): array {
		$out = array();
		foreach ( $this->markers() as $marker => $value ) {
			if ( '{PRODUCTOR_CONTACTO}' !== $marker && '' === trim( $value ) ) {
				$out[] = $marker;
			}
		}
		if ( '' !== $this->sign_date() && ! preg_match( '/^\d{2}-\d{2}-\d{4}$/', $this->sign_date() ) ) {
			$out[] = '{FIRMA_FECHA}';
		}
		return $out;
	}

	/**
	 * Resolved fields; an empty required marker stays visible as the marker itself. The optional
	 * contact is left out when it is empty (art. 15.2: recommended content).
	 *
	 * @return array{title: string, fields: list<array{key: string, label: string, value: string}>, recommended: list<array{label: string, value: string}>, draft: bool, missing: list<string>, version: string}
	 */
	public function resolved(): array {
		$markers = array_map( static fn( string $v ): string => $v, $this->markers() );
		$replace = array();
		foreach ( $markers as $marker => $value ) {
			$replace[ $marker ] = '' === trim( $value ) && '{PRODUCTOR_CONTACTO}' !== $marker ? $marker : $value;
		}
		$fields = array();
		foreach ( (array) ( $this->template['fields'] ?? array() ) as $key => $field ) {
			$fields[] = array(
				'key'   => (string) $key,
				'label' => (string) $field['label'],
				'value' => strtr( (string) $field['value'], $replace ),
			);
		}
		$recommended = array();
		foreach ( (array) ( $this->template['recommended'] ?? array() ) as $field ) {
			$value = trim( strtr( (string) $field['value'], $replace ) );
			if ( '' === $value ) {
				continue; // Optional and empty.
			}
			$recommended[] = array(
				'label' => (string) $field['label'],
				'value' => $value,
			);
		}
		$missing = $this->missing();
		return array(
			'title'       => (string) ( $this->template['title'] ?? '' ),
			'fields'      => $fields,
			'recommended' => $recommended,
			'draft'       => array() !== $missing,
			'missing'     => $missing,
			'version'     => $this->version,
		);
	}

	/**
	 * For the «Acerca de» screen: the declaration and the link to the PDF shipped in the plugin.
	 *
	 * @return array<string, mixed>
	 */
	public function for_screen(): array {
		$data             = $this->resolved();
		$file             = 'declarations/' . self::file_name( $this->version );
		$data['pdf_url']  = is_readable( FACTOVA_PATH . $file ) ? FACTOVA_URL . $file : '';
		$data['software'] = array(
			'name'    => (string) ( $this->producer['system_name'] ?? '' ),
			'id'      => (string) ( $this->producer['system_id'] ?? '' ),
			'version' => $this->version,
		);
		return $data;
	}

	/**
	 * File name of the PDF of a version.
	 *
	 * @param string $version Version.
	 */
	public static function file_name( string $version ): string {
		return 'declaracion-responsable-factova-' . $version . '.pdf';
	}

	/**
	 * PDF of the declaration. The version goes in the Keywords of the document so the release check
	 * can compare it with the plugin header without parsing the content.
	 */
	public function pdf(): string {
		$data             = $this->resolved();
		$pdf              = new Document( FACTOVA_PATH . 'resources/fonts' );
		$pdf->watermark   = $data['draft'] ? 'BORRADOR - SIN VALIDEZ' : '';
		$pdf->footer_text = 'Factova ' . $this->version;
		$pdf->SetTitle( $data['title'], true );
		$pdf->SetKeywords( 'factova-version:' . $this->version . ' factova-draft:' . ( $data['draft'] ? '1' : '0' ) );
		$pdf->AddPage();
		$pdf->SetFont( 'Noto', 'B', 13 );
		$pdf->MultiCell( 0, 7, $data['title'], 0, 'C' );
		$pdf->Ln( 4 );
		foreach ( $data['fields'] as $field ) {
			$pdf->SetFont( 'Noto', 'B', 9.5 );
			$pdf->MultiCell( 0, 5, $field['label'] );
			$pdf->SetFont( 'Noto', '', 9.5 );
			$pdf->MultiCell( 0, 5, $field['value'] );
			$pdf->Ln( 2 );
		}
		$pdf->Ln( 2 );
		$pdf->SetFont( 'Noto', 'B', 10 );
		$pdf->MultiCell( 0, 6, 'Contenido adicional (art. 15.2 de la Orden HAC/1177/2024)' );
		foreach ( $data['recommended'] as $field ) {
			$pdf->SetFont( 'Noto', 'B', 9.5 );
			$pdf->MultiCell( 0, 5, $field['label'] );
			$pdf->SetFont( 'Noto', '', 9.5 );
			$pdf->MultiCell( 0, 5, $field['value'] );
			$pdf->Ln( 2 );
		}
		return $pdf->Output( 'S' );
	}
}
