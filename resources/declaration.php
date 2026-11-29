<?php
/**
 * Template of the responsible declaration (art. 13 RRSIF, art. 15 Orden HAC/1177/2024).
 *
 * Single source for the «Acerca de» screen and for bin/build-declaration.php (ARCHITECTURE § 7.4).
 * Legal document addressed to the AEAT: written in Spanish and not translated. The markers between
 * braces are filled from resources/producer.php and the plugin header at build time; while a marker
 * is empty, the declaration is a DRAFT and the release check (bin/check-declaration.php) fails.
 *
 * PENDING (Alvaro and a lawyer, MARCO-LEGAL § 4.2): review of the wording before the first release.
 *
 * @package Factova
 */

defined( 'ABSPATH' ) || exit;

return array(
	'title'       => 'DECLARACIÓN RESPONSABLE DEL SISTEMA INFORMÁTICO DE FACTURACIÓN',
	// Art. 15.1 Orden HAC/1177/2024, letters a) to l).
	'fields'      => array(
		'a' => array(
			'label' => 'a) Nombre del sistema informático de facturación',
			'value' => '{SISTEMA_NOMBRE}',
		),
		'b' => array(
			'label' => 'b) Código identificador del sistema informático de facturación',
			'value' => '{SISTEMA_ID}',
		),
		'c' => array(
			'label' => 'c) Identificador completo de la versión',
			'value' => '{VERSION}',
		),
		'd' => array(
			'label' => 'd) Componentes, hardware y software, y funcionalidades',
			'value' => "Componentes software: extensión (plugin) «Factova» para WordPress y WooCommerce, versión {VERSION}, escrita en PHP, que se ejecuta en el servidor web del obligado tributario junto con WordPress, WooCommerce, PHP 8.2 o superior y una base de datos MySQL o MariaDB con tablas InnoDB. Componentes de terceros incluidos: tFPDF (generación de PDF), chillerlan/php-qrcode (código QR) y la fuente Noto Sans. Hardware: el del servidor de alojamiento elegido por el obligado tributario; el sistema no incluye hardware propio.\n\nFuncionalidades: expedición de facturas completas (F1), simplificadas (F2), sustitutivas de simplificadas (F3) y rectificativas (R1 a R5, por diferencias o por sustitución) desde los pedidos y reembolsos de WooCommerce o de forma manual; generación del registro de facturación de alta y de anulación de cada factura, con su huella SHA-256 encadenada a la del registro anterior y la fecha, hora y huso horario de su generación; subsanación de registros; remisión automática y continuada de los registros a la AEAT por el servicio web VERI*FACTU, con control de flujo, reintentos y marca de incidencia; conservación de los registros, de los envíos y de las respuestas sin posibilidad de modificarlos; registro de eventos encadenado; detección de alteraciones, de copias del sitio y de restauraciones de copias de seguridad; código QR y leyenda «VERI*FACTU» en la factura en PDF; exportación de los registros.",
		),
		'e' => array(
			'label' => 'e) Funciona exclusivamente como sistema VERI*FACTU',
			'value' => 'Sí',
		),
		'f' => array(
			'label' => 'f) Permite su uso por varios obligados tributarios',
			'value' => 'No',
		),
		'g' => array(
			'label' => 'g) Tipos de firma utilizados (sistemas que no son VERI*FACTU)',
			'value' => 'No aplica: el sistema funciona exclusivamente en la modalidad VERI*FACTU.',
		),
		'h' => array(
			'label' => 'h) Nombre y apellidos o razón social de la persona o entidad productora',
			'value' => '{PRODUCTOR_NOMBRE}',
		),
		'i' => array(
			'label' => 'i) NIF de la persona o entidad productora',
			'value' => '{PRODUCTOR_NIF}',
		),
		'j' => array(
			'label' => 'j) Dirección postal completa de contacto de la persona o entidad productora',
			'value' => '{PRODUCTOR_DIRECCION}',
		),
		'k' => array(
			'label' => 'k) Declaración de cumplimiento',
			'value' => 'La persona o entidad productora declara que el sistema informático de facturación identificado en este documento, en la versión indicada, cumple con lo dispuesto en el artículo 29.2.j) de la Ley 58/2003, de 17 de diciembre, General Tributaria; en el Reglamento que establece los requisitos que deben adoptar los sistemas y programas informáticos o electrónicos que soporten los procesos de facturación de empresarios y profesionales, y la estandarización de formatos de los registros de facturación, aprobado por el Real Decreto 1007/2023, de 5 de diciembre; en la Orden HAC/1177/2024, de 17 de octubre; y en las especificaciones técnicas, funcionales y de contenido publicadas en la sede electrónica de la Agencia Estatal de Administración Tributaria.',
		),
		'l' => array(
			'label' => 'l) Fecha y lugar de suscripción',
			'value' => '{FIRMA_LUGAR}, a {FIRMA_FECHA}',
		),
	),
	// Art. 15.2: recommended content.
	'recommended' => array(
		array(
			'label' => 'Otros datos de contacto',
			'value' => '{PRODUCTOR_CONTACTO}',
		),
		array(
			'label' => 'Dirección web del sistema',
			'value' => 'https://wordpress.org/plugins/factova/',
		),
		array(
			'label' => 'Cómo se cumplen las especificaciones',
			'value' => 'Integridad e inalterabilidad: los registros se guardan en tablas de solo inserción; ninguna pantalla, ruta REST, orden de WP-CLI ni gancho permite modificarlos o borrarlos, y unos disparadores de la base de datos lo impiden cuando el alojamiento los admite. Trazabilidad: cada registro incluye la huella del anterior y una cadena interna de códigos de autenticación (HMAC) detecta cualquier alteración. Conservación, accesibilidad y legibilidad: los registros, los envíos y las respuestas se conservan sin plazo de borrado y se exportan en XML; desinstalar la extensión no los elimina. Remisión: cada registro se envía a la AEAT de forma automática con el certificado electrónico del obligado tributario. Registro de eventos: activación, consentimiento, cambios de configuración, exportaciones, detección de anomalías y resoluciones quedan encadenados.',
		),
	),
);
