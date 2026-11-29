# Changelog

All notable changes to Factova. The format follows Keep a Changelog; versions follow SemVer.
Each version ships its own responsible declaration (`declarations/`).

## [0.2.10] - unreleased

Respuesta a la primera revisión de WordPress.org (avisos, nonces y servicios externos) y decisión del
26-11-2026: Factova deja de pedir `FACTOVA_SECRET`.

### Changed
- El asistente ya no pide `FACTOVA_SECRET`: el requisito solo aparece, como bloqueante, si las claves de
  seguridad de wp-config.php faltan o son las de ejemplo, o si la constante está mal formada.
- `FACTOVA_SECRET` pasa a ser una opción avanzada y opcional, explicada en un bloque plegado de
  Herramientas, con la línea para copiar.
- Avisos (guía 11): fuera de las pantallas de Factova solo en las de pedidos de WooCommerce y solo
  cuando la expedición está detenida (cambio de clave, copia del sitio, integridad, consentimiento
  desactualizado o configuración sin terminar), con «Ocultar una semana». Ya no hay avisos en Plugins,
  ni sobre `FACTOVA_SECRET`, ni de otros plugins de facturas o rectificativas (están en el Resumen).
- El aviso de diferencias entre pedido y factura deja de ser un aviso de administración: ya lo dice la
  caja de Factova del pedido.
- La fila del plugin solo enlaza a «Ajustes». La pestaña de la versión de pago es sobria: dos listas y
  un enlace de texto, sin botones, precios ni llamada a la prueba.
- La sección «External services» del readme describe cada conexión (qué es, qué datos, cuándo,
  direcciones de producción y pruebas) con el aviso legal y la política de privacidad oficiales.

### Fixed
- Añadir `FACTOVA_SECRET` después de activar ya no pausa la expedición si aún no hay facturas: se
  trata como una migración planificada y se acepta sola (se verifica todo con la clave anterior, se
  vuelve a sellar y el certificado se vuelve a cifrar en su misma fila).
- Con facturas, la confirmación en Herramientas hace esa migración y conserva el certificado. Si la
  clave anterior no lo verifica todo, o ya no existe, se usa la recuperación de siempre (solo huellas
  de la AEAT).
- La recuperación tras un cambio de clave ya no borra los certificados que se descifran con la clave
  actual, y dice si hay que volver a subir el certificado.
- Los pedidos retenidos por el cambio de clave se emiten solos al confirmarlo.
- Descarte de avisos: comprueba el nonce antes de leer nada más y la capacidad del usuario. Descarga del
  PDF y «Emitir la factura ahora»: el nonce se comprueba antes de leer el resto de la petición.
  Checkout clásico: Factova comprueba también el nonce del checkout de WooCommerce antes de leer el
  formulario.

## [0.2.9] - unreleased

Primera versión pública. Es la 0.2.8 (que no llegó a publicarse) preparada para WordPress.org: readme en
inglés, nombre «Factova – VeriFactu: AEAT invoices for WooCommerce», Plugin Check sin errores ni avisos
y la web en https://factova.es. Sin cambios de funcionamiento.

### Added
- Facturas VeriFactu de los pedidos, emitidas automáticamente al cobrarlos (o al completarlos, si se
  elige así): completa (F1), simplificada (F2) y la que sustituye a simplificadas (F3).
- Rectificativas: R1 y R5 automáticas desde los reembolsos de WooCommerce, propuesta de rectificativa
  para los pedidos facturados que se cancelan, y R2, R3, R4 y rectificativas por sustitución una a una.
- Facturas manuales sin pedido.
- Registro de facturación encadenado (huella SHA-256) que no se puede editar ni borrar; subsanación y
  anulación con registros nuevos.
- Envío automático a la AEAT (servicio web VERI*FACTU) con el certificado del emisor, respetando el
  tiempo de espera de la AEAT y reintentando tras una caída.
- PDF con código QR, dos plantillas con logo y color, adjunto a los emails de WooCommerce, en Mi cuenta
  y en el bloque «Factura del pedido».
- Campo de NIF en el checkout por bloques y en el clásico, comprobación VIES opcional, recargo de
  equivalencia, exportaciones y operaciones exentas.
- Asistente de configuración con consentimiento expreso y prueba de conexión; Resumen, Facturas,
  Pendientes, Ajustes, Certificado, Herramientas y Acerca de.
- Alertas por email, verificación diaria de la cadena, detección de copias del sitio y de copias de
  seguridad restauradas.
- Exportaciones (registros en XML, facturas en CSV y PDF en ZIP) y WP-CLI de solo lectura.
- Compatible con HPOS y con el almacenamiento clásico de pedidos.
