# Factova: hooks para desarrolladores

Factova es un sistema de facturación sujeto al Reglamento VERI\*FACTU. Por eso **ningún hook permite modificar una factura, un registro, una respuesta de la AEAT o un evento ya guardados**, ni saltarse el consentimiento, la detección de copias o la cadena. Los filtros actúan sobre datos de entrada antes de expedir (descripción, serie, mapeo fiscal, nombre del destinatario, presentación del PDF) y las acciones son de solo lectura.

Versión de esta lista: 0.2.4 (cambia el contrato respecto a 0.1.0: ver «Cambios en 0.2.0»; 0.2.1, 0.2.2 y 0.2.4 solo añaden). Prefijo de todos los hooks: `factova_`.

## Acciones

| Hook | Argumentos | Cuándo |
|---|---|---|
| `factova_loaded` | `Factova\Plugin $plugin` | La Lite está lista para registrar servicios. Punto de entrada de las extensiones. |
| `factova_init` | `Factova\Container $container` | Después de arrancar todos los proveedores de servicios (en `init`, prioridad 5). |
| `factova_record_created` | `Factova\Issuing\RecordView $record` | Tras confirmar (COMMIT) un registro de alta, subsanación o anulación. Solo lectura. |
| `factova_order_held` | `int $order_id`, `Factova\Orders\HoldReason $reason` | Un pedido (o reembolso) queda sin factura con su motivo. |
| `factova_dispatch_finished` | `int $chain_id`, `Factova\Queue\DispatchOutcome $outcome` | Después de cada intento de envío a la AEAT de una cadena. |
| `factova_alert` | `string $type`, `array $data` | Se genera una alerta para el administrador (ver tipos abajo). Factova la envía por email agrupada. |
| `factova_provider_failed` | `string $provider`, `\Throwable $error` | Un proveedor de servicios falló al registrarse o arrancar; Factova sigue sin tumbar la tienda. |
| `factova_admin_enqueue` | `string $hook_suffix` | Después de encolar la app de administración, solo en sus páginas: las extensiones encolan aquí su JS. |
| `factova_alert_sent` | `string $type`, `bool $sent` | Después de enviar (o descartar, si las alertas están desactivadas) el email de un tipo de alerta. |
| `factova_rectification_pending` | `int $order_id`, `int $refund_id` (0 si viene del estado del pedido), `HoldReason $reason`, `int $amount` (céntimos, positivo) | Una rectificativa queda propuesta o retenida en «Pendientes» (pedido cancelado con factura, reembolso retenido). Solo lectura. Nuevo en 0.2.0. |
| `factova_corrective_invoice_email` | `int $order_id`, `int $invoice_id` | Se expide una rectificativa sin reembolso de WooCommerce en producción; Factova envía con ella el email «Corrective invoice (Factova)» de WooCommerce > Ajustes > Emails (id `factova_corrective_invoice`). Nuevo en 0.2.0. |
| `factova_order_released_to_primary` | `int $order_id`, `int $from_issuer` (0 si no se conoce), `string $reason` | El comerciante confirmó en «Pendientes» que una venta retenida para otro obligado la factura la empresa principal. Se dispara antes de expedir. Solo lectura. Nuevo en 0.2.1. |
| `factova_key_migrated` | `Factova\Credentials\KeyProvider $old`, `Factova\Credentials\KeyProvider $new` | La web añadió `FACTOVA_SECRET` sin cambiar las *salts* y Factova migró sus datos a la nueva clave con la anterior todavía disponible. Una extensión que cifre sus propios secretos con el `KeyProvider` de Factova los descifra con `$old` y los vuelve a cifrar con `$new`. Nuevo en 0.2.10. |
| `factova_key_accepted` | `string $mode` (`migration` o `rekey`) | Se aceptó una clave nueva (migración a `FACTOVA_SECRET` o recuperación en Herramientas). Factova vuelve a intentar los pedidos retenidos con `key_changed`. Nuevo en 0.2.10. |

Tipos de alerta: `rejected`, `accepted_with_errors`, `incident`, `queue_stuck`, `envelope_error`, `certificate`, `certificate_expiry`, `consent`, `chain_integrity`, `possible_clone`, `possible_restore`, `held_orders`, `rectification_pending`, `rectification_rejected`, `missing_in_response`.

## Filtros

| Hook | Valor y argumentos | Para qué | Límites |
|---|---|---|---|
| `factova_service_providers` | `array $providers` | Añadir o sustituir proveedores de servicios (extensiones). | Los servicios sellados (emisión, cadena, guardas, consentimiento, configuración) no se pueden sustituir. |
| `factova_capabilities` | `array $map` capacidad → roles | Cambiar qué roles reciben las cuatro capacidades en la activación. | `factova_manage_certificate` debería quedarse en `administrator`. |
| `factova_releasable_hold_codes` | `string[] $codes` (por defecto `issuer_unavailable`) | Motivos de retención cuyos pedidos el comerciante puede facturar con el NIF principal desde «Pendientes», con confirmación expresa. Nuevo en 0.2.1. | Añade solo motivos que signifiquen «el pedido es de otro obligado que ahora no puede facturar». Nunca se aplica a un pedido con factura. |
| `factova_issuer_can_issue_new` | `bool $allowed` (por defecto, solo el NIF principal), `int $issuer_id` | Si un emisor puede expedir facturas **nuevas** (manuales y de pedidos). Se consulta en `POST /invoices/manual`, `GET /issuers` y antes de expedir la factura de un pedido. Nuevo en 0.2.2. | Devuelve `true` para otro obligado solo mientras la extensión pueda facturar con él. No afecta a rectificativas ni subsanaciones. |
| ~~`factova_force_locale`~~ | — | **Retirado en 0.2.8** (Factova y sus extensiones siguen el idioma de WordPress). Existió de 0.2.4 a 0.2.7. | — |
| `factova_order_issue_gate` | `true\|HoldReason $gate`, `WC_Order $order` | Retrasar la factura de un pedido. | Solo puede retener (el pedido queda en «Pendientes» con el motivo); nunca saltarse la factura. |
| `factova_operation_description` | `string $description`, `InvoiceDraft $draft` | Texto de `DescripcionOperacion`. | Máximo 500 caracteres; vacío no se acepta. |
| `factova_series_for_invoice` | `SeriesRef $series`, `InvoiceDraft $draft` | Elegir la serie de una factura. | Mismo tipo; código solo de letras y distinto del de los otros tipos; el formato empieza por el código. Si no, se usa la serie configurada. |
| `factova_tax_mapping_for_rate` | `TaxMapping\|null $mapping`, `int $rate_id`, `WC_Order $order` | Mapeo fiscal de un tipo de impuesto. | Debe devolver un mapeo **revisado**; `null` retiene el pedido. |
| `factova_recipient_data` | `string $name`, `WC_Order $order` | Formato del nombre o razón social del destinatario. | El NIF no se puede cambiar aquí. |
| `factova_pdf_templates` | `AbstractTemplate[] $templates` | Añadir plantillas de PDF. | Solo subclases de `AbstractTemplate`: el QR, «QR tributario:», «VERI\*FACTU», la identificación, las partes, el desglose y las menciones son métodos `final`. No se pueden sustituir `classic` ni `modern`. |
| `factova_pdf_presentation` | `array $presentation`, `string $number` | Colores, logo y textos libres del PDF. | Solo `template`, `accent`, `logo_path` y `footer`; los datos fiscales salen siempre de la factura guardada. |
| `factova_upgrade_url` | `string $url`, `string $placement` (`plans` o `start`) | Dirección de los enlaces de la pestaña «Pro». Nuevo en 0.2.8. | Solo `https`; si no, se usa la dirección por defecto. Factova nunca la consulta: solo la enlaza. |
| `factova_reconcile` (acción programada) | — | Barrido horario de pedidos pagados sin factura ni retención. | Solo los retiene; nunca expide. |
| `factova_hold_reason_message` | `string $message`, `string $code`, `string $detail` | Texto de un motivo de retención; las extensiones añaden los suyos. | — |
| `factova_reserved_series_codes` | `string[] $codes` | Códigos de serie reservados por extensiones (por ejemplo, series por canal o por obligado). Los ajustes de la Lite no pueden usarlos. | Cualquier serie que llegue al `Issuer` (ajustes, resolutor o filtro) tiene que ser válida: código solo de letras, formato que empieza por él y con `{YYYY}` o `{YY}`; si no, `series_invalid`. |
| `factova_invoice_plugins` | `array $known` id → `{ name, slugs?, constants?, classes? }` | Otros plugins de facturas sobre los que avisa Factova (asistente, Resumen y pantallas de pedidos). Además, cualquier plugin activo cuya carpeta contenga «verifactu». Nuevo en 0.2.0. | Solo avisa; nunca bloquea ni desactiva nada. |
| `factova_environment_type` | `string $type` (por defecto `wp_get_environment_type()`) | Tipo de entorno que usa la detección de copias. | Hay además la constante `FACTOVA_TRUST_ENVIRONMENT_TYPE` (`false` para hostings que informan mal). |

## Servicios abiertos (las extensiones los sustituyen en `factova_service_providers`)

| Servicio | Contrato |
|---|---|
| `Orders\IssuerResolverInterface` | `for_order( WC_Order ): IssuerProfile\|HoldReason\|null`. Desde 0.2.0 puede devolver un `HoldReason` con un motivo propio. La Lite comprueba además el **emisor congelado** del pedido (`_factova_issuer`, la única meta que lee la Lite desde la auditoría final F-8: la extensión que reparte pedidos entre obligados debe escribirla): si no coincide con el que devuelve el resolutor, retiene `issuer_unavailable` y nunca factura con otro NIF. Las rectificativas de reembolsos usan siempre el emisor de la factura que corrigen |
| `Orders\SeriesResolverInterface` | `for_type( InvoiceType, IssuerProfile, ?WC_Order ): SeriesRef`, validada por el `Issuer` |
| `Issuing\SoftwareIdentityFactory` | `for_installation( string $installation_number, IssuerProfile $issuer ): SoftwareIdentity` (**cambia en 0.2.0**: recibe el obligado). Cada NIF tiene su propio `NumeroInstalacion` y su propia cadena (`Installer::installation_number_for()`); el principal conserva el número anterior. `IndicadorMultiplesOT` es `S` si hay más de un obligado activo o con facturas |
| `Credentials\CredentialProviderInterface` | `for_issuer( int $issuer_id ): ?Credential` |
| `Tax\ReCustomerResolverInterface` | `applies_to( int $user_id, ?WC_Order $order ): bool` (nuevo en 0.2.0): quién está en recargo de equivalencia |
| `Queue\ConsentGate` | **Sellado** desde 0.1.0 |

## Hooks JavaScript (`wp.hooks`, app de administración)

| Hook | Valor | Uso |
|---|---|---|
| `factova.admin.tabs` | `Array<{ name, title, render? }>` | Pestañas; `render` es un componente para las que añade la extensión |
| `factova.admin.settingsSections` | `Array<{ id, title, render }>` | Secciones al final de Ajustes (`render` recibe `settings`) |
| `factova.admin.invoiceActions` | `Array<{ id, label, onClick( invoice, reload ) }>`, recibe `invoice` | Botones en el detalle de factura; solo deben llamar a rutas que **crean** registros |
| `factova.admin.exporters` | `Array<{ kind, label }>` | Botones de exportación (envían `kind` a `admin-post.php?action=factova_export`; la extensión atiende su `kind`) |
| *Slots* | `FactovaInvoiceDetailAfter` (`invoice`, `reload`), `FactovaSettingsAfter` (`settings`) | `Fill` de `@wordpress/components` |

## Cambios en 0.2.10

- `FACTOVA_SECRET` es opcional y avanzada: el asistente ya no la pide y no hay avisos por no tenerla. Herramientas la explica en un bloque plegado.
- `Integrity\KeyMigration` (sellado): migración planificada de la clave de las *salts* a `FACTOVA_SECRET`. Sin datos fiscales se hace sola en la primera petición; con facturas, `POST /tools/rekey` (con la contraseña) la ejecuta y conserva el certificado. `Credentials\KeyProvider::from_salts()` y `salts_behind_secret()`; `Integrity\KeyGuard::id_of()`, `stored()` y `sealed_with()`; `Credentials\CredentialVault::rewrap()`; `Persistence\CredentialRepository::replace_secret()`.
- `Integrity\RekeyService` recibe el `CredentialVault` y solo borra los certificados que la clave actual no descifra; `certificate_lost()` y `certificates_kept()`.
- REST: `GET /tools` trae `key.mode` (`migration`, `rekey` o vacío); `POST /tools/rekey` devuelve además `key_result` (`mode`, `certificate_lost`); error nuevo `key_busy`. `GET /overview` trae `key_mode`.
- `Orders\Triggers::issue_held( $code )`, `release_key_holds( $after, $queue, $size )` y la acción programada `factova_issue_after_key` (argumento: último id del lote anterior): libera por lotes de 50 todos los pedidos y reembolsos retenidos con `key_changed`.
- Tras la auditoría: `Integrity\KeyLock` (el mismo `GET_LOCK` para la migración y para `RekeyService`); `CredentialVault::adopt_all( $otras )` y `readable()`; `RekeyService` recibe además el vault de las *salts* (si existen) y vuelve a cifrar en lugar de borrar. Los certificados se vuelven a cifrar **antes** de aceptar la clave. Errores REST nuevos `key_retry`, `no_previous_key` y `fiscal_data`.
- `Admin\AdminPage::ORDER_SCREENS` y `NOTICE_KEYS`; los avisos solo salen en las pantallas de pedidos. `Orders\InvoiceDifferences` ya no registra ningún aviso (la caja del pedido lo muestra).

## Cambios en 0.2.8

- `Credentials\Credential`: `holder_nif()` (titular, `serialNumber`), `entity_nif()` y `entity_name()` (entidad representada, `organizationIdentifier` y `O`), `holder_name()` (apellidos y nombre limpios, máx. 120), `Credential::clean_cn()`, `identifies( $nif )` y `representative_for( $issuer_nif )` (`Representante` de la Cabecera). `subject_nif()` sigue: el titular o, si no lo hay, la entidad.
- `Setup\SetupService`: `save_certificate( $p12, $password, $mode, $user_id, $issuer_nif = '', $issuer_name = '' )` con `$mode` `own|entity|seal|third_party` (`representative` = `third_party`); con los tres primeros el emisor sale del certificado y lo crea o lo sustituye (solo sin facturas). `save_issuer( $nif, $name, array|string $address, $user_id )` rechaza cambiar NIF o nombre que vienen del certificado (`issuer_from_certificate`). Nuevos `save_address()`, `delete_certificate()`, `issuer_for_screen()`, `issuer_from_certificate()`, `issuer_in_certificate()` y `mode()`. `describe()` añade `holder_name`, `entity_nif`, `entity_name` y `mode`.
- `Setup\IssuerAddress`: dirección por campos (`line1`, `line2`, `postcode`, `city`, `province`) en `factova_issuers.address`; `decode()` lee el texto libre de versiones anteriores como `line1`. Las extensiones que guardan direcciones deben usar `IssuerAddress::encode( IssuerAddress::normalize( $input ) )`.
- `Persistence\CredentialRepository`: `for_issuer()`, `delete_for_issuer( $issuer_id, $except = 0 )` y `reassign( $from, $to )`.
- Esquema 3: `factova_invoices.issuer_data` (NIF, nombre y dirección del emisor al expedir). `InvoiceRepository::SNAPSHOT_OPTIONAL_COLUMNS`: la columna entra en `snapshot_hash` solo cuando tiene valor. `Pdf\InvoiceData::issuer_as_issued()`.
- REST: `POST /settings/issuer` (`factova_manage_settings`), `POST /certificate/delete` (`factova_manage_certificate`, `confirm: true` y `nonce` de la acción `factova_delete_certificate`, que devuelve `GET /setup` en `delete_nonce`); `GET /settings` trae `issuer` y `GET /setup` trae `store_address`. Eventos `certificate_saved`, `certificate_deleted` e `issuer_address_changed`.

- 19-11-2026: `POST /pending/orders/<id>/eu-vat` (confirmación del NIF-IVA; `GET /pending` trae `eu_vat_nonce` y `tax_id`), `POST /settings/surcharge`, `GET /settings` trae `surcharge`, `/overview` e `/invoices` traen `issuer_address_missing`, `codes.labels` en `/settings`, `/setup` y el detalle de factura. Motivos de retención `eu_b2b_unverified` y `eu_consumer_no_vat`. `RefundMapper::propose( $refund, $taxes, ?array $remaining = null )`, `IssuingService::substitute_simplified( …, array $recipient_address = array() )`, `InvoiceDraft::with_recipient_address()`.

- 19-11-2026 (interfaz): paso del asistente `POST /setup/numbering` (`other_systems` booleano obligatorio y `series` opcional; errores `numbering_unanswered` y `series_shared_nif`; evento `numbering_answered`), `GET /setup` trae `numbering_answered` y `SetupService::complete()` puede devolver `numbering`. `SetupService::save_numbering( $other_systems, array $series, $user_id )` y `SetupService::numbering_answered()`. Filtro `factova_setup_step_allowed( bool $allowed, string $step, array $steps )` (orden del asistente en el servidor; error `step_order`). `POST /tips/dismiss` (`id`: `tax_based_on` u `outside_vat`; `factova_view_invoices`) `GET /overview` y `GET /settings` traen `outside_vat_held`, y `GET /overview` trae `dismissed_tips` y `numbering_answered` (RC-B1; `#/settings/numbering` abre Ajustes en el panel de numeración) (meta de usuario `factova_dismissed_tips`). `POST /invoices/<id>/reviewed` (`factova_issue_invoices`, `confirm: true`, `nonce` de la acción `factova_review_aeat_warning`, que trae el detalle en `review_nonce` junto a `warning_open`; evento `aeat_warning_reviewed`), `GET /overview` trae `aeat_warnings` (grupos `{code, text, count, invoices: [{id, number}]}`), `GET /invoices` admite `open=1` y `aeat_code`, `GET /setup` trae `consent_state` y `consent_given`. `Tools\AeatWarnings`, `QueueRepository::acknowledge()`, `AlertService::sync_with_errors()`, `Setup\Consent::given()`. Rutas de la pantalla: `#/invoices?id=N` y `#/overview?ready=1`. `window.factovaAdmin.taxSettingsUrl` (vacío sin `manage_woocommerce`).

## Cambios en 0.2.7

- `Pdf\Templates\AbstractTemplate`: `identification( $pdf, $data, float $width = 0, string $align = '' )` (sin los argumentos nuevos dibuja lo mismo que antes; con un ancho, las líneas forman una columna desde la X actual), y los auxiliares nuevos `identification_lines()`, `identification_width()`, `logo_size( $path, $max_w, $max_h )` (tamaño del logo encajado en una caja, o `null` si no hay logo o no es un PNG/JPEG válido) y `fitted_title()`. Las plantillas Clásica y Moderna ya no dibujan nada encima del logo.
- `logo_size()` devuelve `null` también para lo que tFPDF no dibuja (PNG de 16 bits o entrelazado, extensión que no coincide con el contenido). Si una plantilla de extensión dibuja un logo que el motor rechaza, `Renderer::document()` vuelve a dibujar la factura sin logo; otros fallos del motor salen como `\RuntimeException`.
- `AbstractTemplate::logo_problem( string $path ): string` (pública): por qué un logo no saldría en el PDF (`missing`, `format`, `extension`, `png_16bit`, `png_interlaced`, `damaged`, `too_large`; límites en `LOGO_MAX_BYTES` (2 MB de fichero), `LOGO_MAX_PIXELS` (25 Mpx) y `LOGO_MAX_PIXELS_ALPHA` (4 Mpx con transparencia)) o `''`. `logo_size()` la usa.
- `Legal\Declaration`: `signed()`, `sign_date()`, `signed_version()` y `signature_problem()`; `producer_ready()` no mira la firma. REST: `declaration_signed` en el Resumen, `logo_problem` en `GET /settings` y `GET /settings/logo/<id>`. `resources/producer.php` tiene `signed_version`: la fecha de firma solo vale para esa versión exacta (una extensión pasa la suya, de su `resources/signature.php`, para la combinación).

## Cambios en 0.2.6

- Interfaz opcional `Queue\EnvironmentConsentGate` (`allows_sending_for( Environment $environment ): bool`), que extiende `ConsentGate`. Si el servicio sellado `ConsentGate` la implementa (lo hace `OptionConsentGate`), el `Dispatcher` solo envía una cadena cuando el consentimiento vigente cubre su entorno. Las implementaciones de `ConsentGate` de 0.2.0 siguen siendo válidas.
- `SetupService::production_started()` y la opción `factova_production_since`: el paso a producción es irreversible.

## Cambios en 0.2.2

- Filtro `factova_issuer_can_issue_new` y `Issuing\NewInvoicePolicy::allows()` (auditoría H-1).
- La liberación al NIF principal admite pedidos con la factura rectificada por completo y vueltos a pagar; la factura nueva sale con `Triggers::reinvoice()` (H-2). Cerrojo por pedido; la nota y el evento se escriben después de expedir. Respuesta nueva `release_busy`.
- La extensión que reparte pedidos debe mandar al NIF principal la factura nueva de un pedido con `_factova_issuer_released` cuya factura esté rectificada por completo.

## Cambios en 0.2.1

- Salida en «Pendientes» para pedidos retenidos por pertenecer a otro obligado que no puede facturar (DECISIONES «P-1»): `PendingService::release_to_primary()`, ruta `POST /pending/orders/<id>/release` (`factova_issue_invoices`, `confirm: true` y `nonce` de la acción `factova_release_issuer`, que devuelve `GET /pending` en `release_nonce`). Cada pedido de `GET /pending` trae `release` y la respuesta trae `primary` (`nif`, `name`).
- Metas neutras nuevas: `_factova_issuer_held` (`DraftBuilder::HELD_ISSUER_META`, el emisor para el que una extensión retiene un pedido sin congelarlo; la Lite la trata como `_factova_issuer`) y `_factova_issuer_released` (`DraftBuilder::RELEASED_META`, pedido liberado al NIF principal; la extensión que reparte pedidos debe mandarlo al principal).
- Evento `issuer_released_to_primary` en el registro de eventos y nota en el pedido.

## Cambios en 0.2.0

- `SoftwareIdentityFactory::for_installation()` recibe el `IssuerProfile` (incompatible con implementaciones de 0.1.0).
- `IssuerResolverInterface::for_order()` puede devolver `HoldReason` (las implementaciones que devuelven `?IssuerProfile` siguen siendo válidas).
- Un `NumeroInstalacion` y una cadena por obligado.
- Pedidos facturados que pasan a cancelado, fallido o pendiente de pago: motivo `cancelled_invoiced` («cancelado con factura»), servicio sellado `Orders\CancelledInvoices`, ruta `POST /pending/orders/<id>/rectify` (y `/issue` sobre ese motivo hace lo mismo). Nunca se anula.
- Rectificativas visibles: `Persistence\RectificationQuery` (solo lectura), `rectifies` y `rectified` en `GET /invoices` y `/invoices/<id>`, filtro `kind=rectifications|originals`; notas del pedido, alertas `rectification_pending` y `rectification_rejected`, email `factova_corrective_invoice`.
- `RefundMapper` también escucha `woocommerce_order_partially_refunded` y `woocommerce_order_fully_refunded` (prioridad 5) para que el email de reembolso lleve la rectificativa; `woocommerce_order_refunded` sigue como red de seguridad (idempotente). El adjunto también va en `customer_partially_refunded_order`.
- `Reconciler` acepta un segundo argumento opcional (`?CancelledInvoices`) y `PendingService` un quinto (`?CancelledInvoices`).
- Auditoría final (F-1 a F-8):
  - `InvoiceDraft` tiene un argumento final opcional `int $original_round = 1` y los métodos `original_key()` y `as_round()`. La 2.ª, 3.ª… factura de un pedido cuya factura anterior quedó rectificada por completo usa `order_original_key = ronda × 10^15 + id` (equivalente numérico de «order:<id>:<ronda>»; el esquema no cambia). Quien copie borradores con `new InvoiceDraft(…)` debe pasar `original_round`.
  - `Triggers::reinvoice( WC_Order )` expide esa factura nueva; motivo `reinvoice_needed`. Otros motivos nuevos: `order_not_cancelled`, `refund_exceeds_balance` y `exceeds_balance`.
  - El `Issuer` rechaza, con la cadena bloqueada, una rectificativa por diferencias que corrija más de lo que queda de la factura (`IssuingException::EXCEEDS_BALANCE`). Afecta también a las rectificativas de las extensiones.
  - `RefundMapper` limita la rectificativa al saldo por línea; con saldo 0 marca el reembolso con `_factova_refund_covered` (`RefundMapper::COVERED_META`) y no expide.
  - `NumeroInstalacion` por obligado en filas propias (`factova_installation_primary_<h>` y `factova_installation_issuer_<id>_<h>`, con `<h>` derivado del número de la instalación) creadas con `INSERT IGNORE` (`Installer::claim_row()`); ya no se escribe `by_issuer` ni `primary_issuer` en `factova_installation` (se respetan si existen).
  - `IndicadorMultiplesOT` cuenta NIF distintos. `TipoUsoPosibleMultiOT` no cambia ([ASESOR]).
  - **Emisor congelado: solo se lee `_factova_issuer`.** La meta antigua de las extensiones ya no se lee: deben escribir `_factova_issuer`.
- Nuevos hooks: `factova_rectification_pending`, `factova_corrective_invoice_email`, `factova_invoice_plugins`. `GET /overview` y `GET /setup` devuelven `invoice_plugins`; `/overview`, además, `cancelled_holds` y `rejected_rectifications`.
- Nuevos: `factova_hold_reason_message`, `factova_reserved_series_codes`, `factova_admin_enqueue`, `ReCustomerResolverInterface`, hooks JS, ruta `GET /issuers` y `issuer_id` en `POST /invoices/manual`.

## API REST (`factova/v1`)

Solo para la aplicación de administración. Requiere sesión y las capacidades de Factova. Lectura: `GET /overview`, `/invoices`, `/invoices/<id>`, `/pending`, `/settings`, `/setup`, `/tools`, `/about`. Escritura: crear registros nuevos (`POST /invoices/<id>/cancel`, `/pending/orders/<id>/issue`, `/pending/orders/<id>/rectify`, `/pending/refunds/<id>/allocation`) o cambiar configuración. No hay rutas `PUT`, `PATCH` ni `DELETE`.

## WP-CLI (solo lectura)

```
wp factova status    # cadenas: entorno, registros, pendientes, pausas
wp factova verify    # verificación completa de huellas, secuencia y MAC (no cambia nada)
wp factova invoices  # lista de facturas del entorno actual (--type, --status, --page, --format)
wp factova doctor    # diagnóstico sin claves ni datos de clientes
```

## Constantes

| Constante | Efecto |
|---|---|
| `FACTOVA_SECRET` | Opcional. Origen de la clave de cifrado del certificado y de la cadena interna de MAC (si no, `AUTH_KEY` + `SECURE_AUTH_SALT`). Añadida antes de la primera factura se adopta sola; con facturas se confirma en Herramientas y el certificado se conserva (0.2.10). |
| `FACTOVA_TRUST_ENVIRONMENT_TYPE` | `false` desactiva la regla «producción en un sitio que no es de producción» de la detección de copias. |
