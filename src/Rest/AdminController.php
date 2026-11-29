<?php
/**
 * REST routes of the admin app.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Rest;

use Factova\Admin\Capabilities;
use Factova\Admin\PendingService;
use Factova\Alerts\AlertService;
use Factova\Alerts\Monitor;
use Factova\Container;
use Factova\Core\Settings;
use Factova\Credentials\CredentialProviderInterface;
use Factova\Fiscal\Environment;
use Factova\Integrity\CloneGuard;
use Factova\Integrity\RestoreGuard;
use Factova\Issuing\IssuerProfile;
use Factova\Issuing\IssuingException;
use Factova\Issuing\IssuingService;
use Factova\Legal\Declaration;
use Factova\Pdf\Download;
use Factova\Persistence\Connection;
use Factova\Persistence\IssuerRepository;
use Factova\Setup\Consent;
use Factova\Setup\SettingsSanitizer;
use Factova\Setup\SetupService;
use Factova\Tax\MappingRepository;
use Factova\Tax\TaxMapping;
use Factova\Tools\Doctor;
use Factova\Tools\InvoiceQuery;

defined( 'ABSPATH' ) || exit;

/**
 * `factova/v1`. Read routes need `factova_view_invoices`; actions that create records need
 * `factova_issue_invoices`; settings and tools need `factova_manage_settings`; the certificate and the
 * clone and restore resolutions need `factova_manage_certificate` **and** the WordPress password.
 *
 * There is **no** route that edits or deletes an invoice, a record, an answer or an event (criterion
 * 8.1.9): the only writes create new records through the IssuingService, or change configuration.
 *
 * @since 0.5.0
 */
final class AdminController {

	public const NAMESPACE = 'factova/v1';

	/**
	 * Low-priority recommendations of the Overview that can be dismissed (0.2.8): `tax_based_on`
	 * (WooCommerce does not calculate the tax by the shipping address) and `outside_vat` (the tax rates
	 * of WooCommerce charge VAT to the Canary Islands, Ceuta or Melilla, while no order is held by it).
	 */
	public const TIPS = array( 'tax_based_on', 'outside_vat' );

	/**
	 * User meta with the dismissed recommendations.
	 */
	public const TIPS_META = 'factova_dismissed_tips';

	/**
	 * Nonce action of «Reviewed, no changes needed» on an invoice accepted with errors (0.2.8).
	 */
	public const REVIEW_NONCE = 'factova_review_aeat_warning';

	/**
	 * Constructor.
	 *
	 * @param Container $c Container.
	 */
	public function __construct( private Container $c ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Routes.
	 */
	public function routes(): void {
		$view     = self::can( Capabilities::VIEW_INVOICES );
		$issue    = self::can( Capabilities::ISSUE_INVOICES );
		$settings = self::can( Capabilities::MANAGE_SETTINGS );
		$cert     = self::can( Capabilities::MANAGE_CERTIFICATE );
		$id_arg   = array(
			'id' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
		);

		$this->route( '/overview', 'GET', array( $this, 'overview' ), $view );
		$this->route( '/invoices', 'GET', array( $this, 'invoices' ), $view );
		$this->route( '/invoices/(?P<id>\d+)', 'GET', array( $this, 'invoice' ), $view, $id_arg );
		$this->route( '/invoices/(?P<id>\d+)/cancel', 'POST', array( $this, 'cancel' ), $issue, $id_arg );
		$this->route( '/invoices/(?P<id>\d+)/rectify', 'POST', array( $this, 'form' ), $issue, $id_arg );
		$this->route( '/invoices/(?P<id>\d+)/correct', 'POST', array( $this, 'form' ), $issue, $id_arg );
		$this->route(
			'/invoices/(?P<id>\d+)/reviewed',
			'POST',
			array( $this, 'reviewed' ),
			$issue,
			array_merge(
				$id_arg,
				array(
					'confirm' => array(
						'type'     => 'boolean',
						'required' => true,
					),
					'nonce'   => array(
						'type'     => 'string',
						'required' => true,
					),
				)
			)
		);
		$this->route( '/invoices/manual', 'POST', array( $this, 'form' ), $issue );
		$this->route( '/invoices/substitute', 'POST', array( $this, 'form' ), $issue );
		$this->route( '/rates', 'GET', array( $this, 'rates' ), $issue );
		$this->route( '/issuers', 'GET', array( $this, 'issuers' ), $issue );
		$this->route( '/pending', 'GET', array( $this, 'pending' ), $view );
		$this->route( '/pending/orders/(?P<id>\d+)/issue', 'POST', array( $this, 'issue_order' ), $issue, $id_arg );
		$this->route( '/pending/orders/(?P<id>\d+)/rectify', 'POST', array( $this, 'rectify_cancelled' ), $issue, $id_arg );
		$this->route(
			'/pending/orders/(?P<id>\d+)/release',
			'POST',
			array( $this, 'release_order' ),
			$issue,
			array_merge(
				$id_arg,
				array(
					'confirm' => array(
						'type'     => 'boolean',
						'required' => true,
					),
					'nonce'   => array(
						'type'     => 'string',
						'required' => true,
					),
				)
			)
		);
		$this->route(
			'/pending/orders/(?P<id>\d+)/eu-vat',
			'POST',
			array( $this, 'confirm_eu_vat' ),
			$issue,
			array_merge(
				$id_arg,
				array(
					'confirm' => array(
						'type'     => 'boolean',
						'required' => true,
					),
					'nonce'   => array(
						'type'     => 'string',
						'required' => true,
					),
				)
			)
		);
		$this->route( '/pending/refunds/(?P<id>\d+)/allocation', 'POST', array( $this, 'allocation' ), $issue, $id_arg );
		$this->route( '/pending/refunds/(?P<id>\d+)/issue', 'POST', array( $this, 'issue_refund' ), $issue, $id_arg );
		$this->route( '/settings', 'GET', array( $this, 'get_settings' ), $settings );
		$this->route( '/settings', 'POST', array( $this, 'save_settings' ), $settings );
		$this->route( '/settings/logo/(?P<id>\d+)', 'GET', array( $this, 'logo_check' ), $settings, $id_arg );
		$this->route( '/settings/issuer', 'POST', array( $this, 'save_issuer' ), $settings );
		$this->route( '/settings/surcharge', 'POST', array( $this, 'save_surcharge' ), $settings );
		$this->route( '/consent/withdraw', 'POST', array( $this, 'withdraw' ), $settings );
		$this->route( '/setup', 'GET', array( $this, 'setup' ), $settings );
		$this->route( '/setup/(?P<step>scope|issuer|numbering|environment|fiscal|consent|connection|complete)', 'POST', array( $this, 'setup_step' ), $settings );
		$this->route( '/setup/certificate', 'POST', array( $this, 'upload_certificate' ), $cert );
		$this->route(
			'/certificate/delete',
			'POST',
			array( $this, 'delete_certificate' ),
			$cert,
			array(
				'confirm' => array(
					'type'     => 'boolean',
					'required' => true,
				),
				'nonce'   => array(
					'type'     => 'string',
					'required' => true,
				),
			)
		);
		$this->route( '/tools', 'GET', array( $this, 'tools' ), $settings );
		$this->route( '/tools/verify', 'POST', array( $this, 'verify' ), $settings );
		$this->route( '/tools/clone', 'POST', array( $this, 'clone' ), $cert );
		$this->route( '/tools/restore', 'POST', array( $this, 'restore' ), $cert );
		$this->route( '/tools/rekey', 'POST', array( $this, 'rekey' ), $cert );
		$this->route( '/about', 'GET', array( $this, 'about' ), $view );
		$this->route( '/welcome/dismiss', 'POST', array( $this, 'dismiss_welcome' ), $view );
		$this->route(
			'/tips/dismiss',
			'POST',
			array( $this, 'dismiss_tip' ),
			$view,
			array(
				'id' => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => self::TIPS,
				),
			)
		);
	}

	/**
	 * Overview.
	 */
	public function overview(): \WP_REST_Response {
		$query       = new InvoiceQuery( $this->db() );
		$environment = Environment::from( (string) Settings::get( 'environment' ) );
		$pending     = $this->c->get( PendingService::class )->lists();
		$rejected    = \Factova\Orders\RectificationEvents::rejected_count( $this->db() );
		if ( 0 === $rejected ) {
			AlertService::resolve( 'rectification_rejected' );
		}
		// 0.2.8: the alert says as many orders as are really waiting.
		AlertService::sync_count( 'held_orders', count( $pending['orders'] ) );
		AlertService::sync_rejected(); // 0.2.8 (N-1).
		// 0.2.8: from the invoices still open, never a stale alert.
		$open_warnings = ( new \Factova\Tools\AeatWarnings( $this->db() ) )->count( $environment->value );
		AlertService::sync_count( 'accepted_with_errors', $open_warnings );
		return new \WP_REST_Response(
			array(
				'environment'             => $environment->value,
				'setup_completed'         => SetupService::completed(),
				'consent'                 => Consent::is_current( $environment ),
				'chains'                  => $query->chains(),
				'held_orders'             => count( $pending['orders'] ),
				'held_refunds'            => count( $pending['refunds'] ),
				'certificate'             => $this->certificate(),
				'certificates'            => array_map(
					fn( array $row ): array => array(
						'issuer_id'   => (int) $row['id'],
						'nif'         => (string) $row['nif'],
						'name'        => (string) $row['name'],
						'certificate' => $this->certificate( $row ),
					),
					( new IssuerRepository( $this->db() ) )->active()
				),
				'verification'            => Monitor::last_verification(),
				'alerts'                  => AlertService::active(),
				'clone'                   => CloneGuard::flag(),
				'copy_pending'            => CloneGuard::copy_pending(),
				'restore'                 => $this->c->get( RestoreGuard::class )->behind(),
				'block_reason'            => Monitor::block_reason( $this->c->get( \Factova\Integrity\KeyGuard::class ) ),
				// 0.2.10: `migration` (FACTOVA_SECRET added, the certificate is kept) or `rekey`.
				'key_mode'                => $this->key_state()['mode'],
				'producer_ready'          => Declaration::producer_ready(),
				'declaration_signed'      => Declaration::from_resources()->signed(),
				'welcome_dismissed'       => (bool) get_user_meta( get_current_user_id(), 'factova_welcome_dismissed', true ),
				// 0.2.8: low-priority recommendations of the Overview this user dismissed.
				'dismissed_tips'          => self::dismissed_tips(),
				// 0.2.8 (RC-B1): the shared NIF question has an answer (shops set up before it was asked).
				'numbering_answered'      => SetupService::numbering_answered(),
				'invoice_plugins'         => \Factova\Compat\InvoicePlugins::active(),
				'rejected_rectifications' => $rejected,
				'cancelled_holds'         => count( array_filter( $pending['orders'], static fn( array $o ): bool => \Factova\Orders\HoldReason::CANCELLED_INVOICED === $o['reason'] ) ),
				// UX A3: the Overview offers «Go to production» unless this site is a marked copy.
				'production_disabled'     => CloneGuard::production_disabled(),
				// 0.2.8: the tax address of the issuer is missing or incomplete (it is printed on the invoices).
				'issuer_address_missing'  => self::issuer_address_missing( $this->db() ),
				// 0.2.8 (C-1): provinces outside the VAT where the tax rates of WooCommerce charge VAT.
				'outside_vat_taxed'       => \Factova\Tax\ExportTerritories::taxed_states(),
				// 0.2.8: orders really held because WooCommerce charged VAT there (the warning becomes a task).
				'outside_vat_held'        => self::outside_vat_held( $pending['orders'] ),
				'tax_based_on'            => \Factova\Tax\ExportTerritories::tax_based_on(),
				// 0.2.8: rows of the tax mapping without review while issuing is on (their orders are held).
				'mapping_unreviewed'      => SetupService::completed() ? self::unreviewed_rows( self::mapping() ) : 0,
				// 0.2.8: invoices accepted with a warning still open, one group per message of the AEAT.
				// R8-I1: the groups only when something is open (one COUNT on the status_action index).
				'aeat_warnings'           => $open_warnings > 0 ? ( new \Factova\Tools\AeatWarnings( $this->db() ) )->groups( $environment->value ) : array(),
			)
		);
	}

	/**
	 * Invoice list.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function invoices( \WP_REST_Request $request ): \WP_REST_Response {
		$filters                = array_intersect_key( (array) $request->get_params(), array_flip( array( 'type', 'kind', 'status', 'aeat_code', 'open', 'from', 'to', 'search', 'page', 'per_page' ) ) );
		$filters['environment'] = (string) Settings::get( 'environment' );
		$filters                = array_map( static fn( $v ) => is_scalar( $v ) ? sanitize_text_field( (string) $v ) : '', $filters );
		return new \WP_REST_Response( ( new InvoiceQuery( $this->db() ) )->list( $filters ) + array( 'issuer_address_missing' => self::issuer_address_missing( $this->db() ) ) );
	}

	/**
	 * Invoice detail.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function invoice( \WP_REST_Request $request ) {
		$detail = ( new InvoiceQuery( $this->db() ) )->detail( (int) $request['id'] );
		if ( null === $detail ) {
			return self::error( 'not_found', 404 );
		}
		$detail['pdf_url']   = html_entity_decode( Download::admin_url( (int) $detail['id'] ) );
		$detail['can_issue'] = current_user_can( Capabilities::ISSUE_INVOICES );
		$detail['codes']     = self::codes();
		// 0.2.8: accepted with a warning and not reviewed yet: «Reviewed, no changes needed».
		$open                   = ( new \Factova\Tools\AeatWarnings( $this->db() ) )->open_record( (int) $detail['id'] );
		$detail['warning_open'] = null !== $open;
		$detail['review_nonce'] = null !== $open && current_user_can( Capabilities::ISSUE_INVOICES ) ? wp_create_nonce( self::REVIEW_NONCE ) : '';
		return new \WP_REST_Response( $detail );
	}

	/**
	 * «Reviewed, no changes needed» (0.2.8): the merchant read the warning of the AEAT on an invoice
	 * accepted with errors and decides it needs no correction. Capability `factova_issue_invoices`,
	 * REST nonce, nonce of the action and the confirmation; recorded in the event log. Nothing fiscal
	 * changes: only the queue row stops asking for action.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function reviewed( \WP_REST_Request $request ) {
		if ( ! wp_verify_nonce( (string) $request->get_param( 'nonce' ), self::REVIEW_NONCE ) ) {
			return self::error( 'release_nonce', 403 );
		}
		if ( true !== $request->get_param( 'confirm' ) ) {
			return self::error( 'review_confirmation', 400 );
		}
		$id   = (int) $request['id'];
		$open = ( new \Factova\Tools\AeatWarnings( $this->db() ) )->open_record( $id );
		if ( null === $open || ! ( new \Factova\Persistence\QueueRepository( $this->db() ) )->acknowledge( (int) $open['record_id'] ) ) {
			return self::error( 'review_not_open', 409 );
		}
		$this->c->get( \Factova\Integrity\EventLog::class )->append(
			'aeat_warning_reviewed',
			array(
				'invoice_id' => $id,
				'record_id'  => (int) $open['record_id'],
				'number'     => (string) $open['num_serie_factura'],
				'error_code' => null === $open['error_code'] ? null : (int) $open['error_code'],
			),
			get_current_user_id()
		);
		AlertService::sync_with_errors();
		return $this->invoice( $request );
	}

	/**
	 * Anulación (ARCHITECTURE § 3.7): reason and the invoice number typed again.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cancel( \WP_REST_Request $request ) {
		$id      = (int) $request['id'];
		$invoice = ( new \Factova\Persistence\InvoiceRepository( $this->db() ) )->find( $id );
		if ( null === $invoice ) {
			return self::error( 'not_found', 404 );
		}
		$reason = trim( sanitize_textarea_field( (string) $request->get_param( 'reason' ) ) );
		if ( '' === $reason || (string) $request->get_param( 'confirm_number' ) !== (string) $invoice['num_serie_factura'] ) {
			return self::error( 'cancel_confirmation', 400 );
		}
		$issuer = ( new IssuerRepository( $this->db() ) )->find( (int) $invoice['issuer_id'] );
		if ( null === $issuer ) {
			return self::error( 'not_found', 404 );
		}
		try {
			$result = $this->c->get( IssuingService::class )->cancel( IssuerProfile::from_row( $issuer ), $id );
		} catch ( IssuingException $e ) {
			return self::error( $e->reason(), 409 );
		}
		$this->c->get( \Factova\Integrity\EventLog::class )->append(
			'cancel_requested',
			array(
				'invoice_id' => $id,
				'reason'     => $reason,
			),
			get_current_user_id()
		);
		return new \WP_REST_Response( array( 'record_id' => $result->record_id ) );
	}

	/**
	 * Forms that create records (manual invoice, F3, corrective invoice, subsanación).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function form( \WP_REST_Request $request ) {
		$forms = $this->c->get( \Factova\Admin\InvoiceForms::class );
		$in    = (array) $request->get_json_params() + (array) $request->get_body_params();
		$user  = get_current_user_id();
		$route = (string) $request->get_route();
		try {
			if ( str_ends_with( $route, '/manual' ) ) {
				$result = $forms->manual( $in, $user );
			} elseif ( str_ends_with( $route, '/substitute' ) ) {
				$result = $forms->substitute( $in, $user );
			} elseif ( str_ends_with( $route, '/rectify' ) ) {
				$result = $forms->rectify( (int) $request['id'], $in, $user );
			} else {
				$result = $forms->correct( (int) $request['id'], $in, $user );
			}
		} catch ( \InvalidArgumentException $e ) {
			return self::error( $e->getMessage(), 400 );
		}
		return new \WP_REST_Response(
			array(
				'invoice_id' => $result->invoice_id,
				'number'     => $result->num_serie,
				'record_id'  => $result->record_id,
			)
		);
	}

	/**
	 * Active issuers, for the selector of the manual invoice.
	 */
	public function issuers(): \WP_REST_Response {
		return new \WP_REST_Response(
			array_map(
				static fn( array $row ): array => array(
					'id'   => (int) $row['id'],
					'nif'  => (string) $row['nif'],
					'name' => (string) $row['name'],
				),
				array_values( array_filter( ( new IssuerRepository( $this->db() ) )->active(), fn( array $row ): bool => \Factova\Issuing\NewInvoicePolicy::allows( $this->db(), (int) $row['id'] ) ) )
			)
		);
	}

	/**
	 * Reviewed tax rates for the manual invoice form.
	 */
	public function rates(): \WP_REST_Response {
		$rates = array_values( array_filter( self::mapping()['rates'], static fn( array $r ): bool => $r['reviewed'] ) );
		return new \WP_REST_Response( $rates );
	}

	/**
	 * Pending lists.
	 */
	public function pending(): \WP_REST_Response {
		return new \WP_REST_Response( $this->c->get( PendingService::class )->lists() );
	}

	/**
	 * «Issue» on a held order.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function issue_order( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->c->get( PendingService::class )->issue_order( (int) $request['id'], get_current_user_id() ) );
	}

	/**
	 * «Issue corrective invoice» on an order cancelled with invoice.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function rectify_cancelled( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->c->get( PendingService::class )->rectify_cancelled( (int) $request['id'], get_current_user_id() ) );
	}

	/**
	 * «Invoice with the main NIF» on an order held for another issuer (Lite 0.2.1, DECISIONES «P-1»):
	 * capability `factova_issue_invoices`, the REST nonce of the session, the nonce of the action and
	 * the express confirmation.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function release_order( \WP_REST_Request $request ) {
		if ( ! wp_verify_nonce( (string) $request->get_param( 'nonce' ), PendingService::RELEASE_NONCE ) ) {
			return self::error( 'release_nonce', 403 );
		}
		if ( true !== $request->get_param( 'confirm' ) ) {
			return self::error( 'release_confirmation', 400 );
		}
		return new \WP_REST_Response( $this->c->get( PendingService::class )->release_to_primary( (int) $request['id'], get_current_user_id(), true ) );
	}

	/**
	 * «I checked the EU VAT number» on an order held with `eu_b2b_unverified` (0.2.8, G-1): capability
	 * `factova_issue_invoices`, the REST nonce, the nonce of the action and the confirmation.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function confirm_eu_vat( \WP_REST_Request $request ) {
		if ( ! wp_verify_nonce( (string) $request->get_param( 'nonce' ), PendingService::EU_VAT_NONCE ) ) {
			return self::error( 'release_nonce', 403 );
		}
		if ( true !== $request->get_param( 'confirm' ) ) {
			return self::error( 'eu_vat_confirmation', 400 );
		}
		return new \WP_REST_Response( $this->c->get( PendingService::class )->confirm_eu_vat( (int) $request['id'], get_current_user_id(), true ) );
	}

	/**
	 * «Issue» on a held refund.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function issue_refund( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->c->get( PendingService::class )->issue_refund( (int) $request['id'], get_current_user_id() ) );
	}

	/**
	 * Confirmation of the split of a refund.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function allocation( \WP_REST_Request $request ): \WP_REST_Response {
		$allocation = array();
		foreach ( (array) $request->get_param( 'allocation' ) as $line => $cents ) {
			$allocation[ (int) $line ] = (int) $cents;
		}
		return new \WP_REST_Response( $this->c->get( PendingService::class )->confirm_allocation( (int) $request['id'], $allocation, get_current_user_id() ) );
	}

	/**
	 * Settings with the tax mapping.
	 */
	public function get_settings(): \WP_REST_Response {
		$settings = Settings::all();
		return new \WP_REST_Response(
			array(
				'settings'          => $settings,
				'today'             => wp_date( 'Y-m-d' ),
				// 0.2.8: the day in force when none is chosen (the day the setup ended).
				// 0.2.8: the day in force (by default the first activation) and, R9: the days of the held
				// orders (to count what a later day leaves out) and whether it can only move back.
				'issue_from'        => \Factova\Orders\IssueFrom::effective_date(),
				'held_days'         => \Factova\Orders\IssueFrom::held_days(),
				'issue_from_locked' => SetupService::completed(),
				'statuses'          => function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array(),
				'mapping'           => self::mapping(),
				'codes'             => self::codes(),
				'consent'           => Consent::current(),
				// UX A9: preview of the logo chosen in the media library.
				'logo_url'          => (string) wp_get_attachment_image_url( (int) ( $settings['pdf']['logo_id'] ?? 0 ), 'medium' ),
				// AUDITORIA AA-6: whether the saved logo can be drawn in the PDF ('' = yes).
				'logo_problem'      => self::logo_problem( (int) ( $settings['pdf']['logo_id'] ?? 0 ) ),
				// 0.2.8: Settings > Issuer.
				'issuer'            => $this->issuer_screen(),
				// 0.2.8 (B-1): equivalence surcharge.
				'surcharge'         => \Factova\Admin\SurchargeAdmin::state(),
				'outside_vat_taxed' => \Factova\Tax\ExportTerritories::taxed_states(),
				'outside_vat_held'  => self::outside_vat_held( $this->c->get( PendingService::class )->lists()['orders'] ),
				'tax_based_on'      => \Factova\Tax\ExportTerritories::tax_based_on(),
			)
		);
	}

	/**
	 * Issuer for Settings (null before the setup creates it), with the address of the shop to propose.
	 *
	 * @return array<string, mixed>|null
	 */
	private function issuer_screen(): ?array {
		$row = ( new IssuerRepository( $this->db() ) )->first_active();
		if ( null === $row ) {
			return null;
		}
		try {
			$credential = $this->c->get( CredentialProviderInterface::class )->for_issuer( (int) $row['id'] );
		} catch ( \Throwable $e ) {
			$credential = null;
		}
		$out = $this->c->get( SetupService::class )->issuer_for_screen( $row, $credential );
		$credential?->wipe();
		return $out + array( 'store_address' => \Factova\Setup\IssuerAddress::store_default() );
	}

	/**
	 * Settings > Issuer: address (always) and, for a third-party certificate without invoices, NIF and name.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_issuer( \WP_REST_Request $request ) {
		try {
			$this->c->get( SetupService::class )->save_issuer( (string) $request->get_param( 'nif' ), (string) $request->get_param( 'name' ), self::address_param( $request ), get_current_user_id() );
		} catch ( \InvalidArgumentException $e ) {
			return self::error( $e->getMessage(), 400 );
		}
		return $this->get_settings();
	}

	/**
	 * Whether the main issuer has no complete tax address (street, postcode, city). A warning only:
	 * invoices are still issued (0.2.8).
	 *
	 * @param Connection $db Connection.
	 */
	private static function issuer_address_missing( Connection $db ): bool {
		$issuer = ( new IssuerRepository( $db ) )->first_active();
		return null !== $issuer && ! \Factova\Setup\IssuerAddress::is_complete( \Factova\Setup\IssuerAddress::decode( $issuer['address'] ?? '' ) );
	}

	/**
	 * Switches the equivalence surcharge on or off (0.2.8, B-1).
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function save_surcharge( \WP_REST_Request $request ): \WP_REST_Response {
		$this->c->get( \Factova\Admin\SurchargeAdmin::class )->set_enabled( true === $request->get_param( 'enabled' ), get_current_user_id() );
		return $this->get_settings();
	}

	/**
	 * Address of a request: an object by fields or, from older screens, text.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|string
	 */
	private static function address_param( \WP_REST_Request $request ): array|string {
		$address = $request->get_param( 'address' );
		return is_array( $address ) ? $address : (string) $address;
	}

	/**
	 * Whether a logo of the media library can be drawn in the PDF, checked when it is chosen
	 * (AUDITORIA AA-6): the same check as the PDF itself (AbstractTemplate::logo_problem()).
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function logo_check( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'problem' => self::logo_problem( absint( $request['id'] ) ) ) );
	}

	/**
	 * Why the logo of an attachment would not be drawn in the PDF ('' when it would, or when there is
	 * no logo).
	 *
	 * @param int $attachment_id Attachment.
	 */
	private static function logo_problem( int $attachment_id ): string {
		if ( $attachment_id <= 0 ) {
			return '';
		}
		return \Factova\Pdf\Templates\AbstractTemplate::logo_problem( (string) get_attached_file( $attachment_id ) );
	}

	/**
	 * Saves the settings (never environment nor issuing_enabled).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_settings( \WP_REST_Request $request ) {
		try {
			$clean = SettingsSanitizer::settings( (array) $request->get_param( 'settings' ) );
		} catch ( \InvalidArgumentException $e ) {
			return self::error( $e->getMessage(), 400 );
		}
		$before = \Factova\Orders\IssueFrom::timestamp();
		Settings::update( $clean );
		$this->c->get( \Factova\Integrity\EventLog::class )->append( 'settings_changed', array( 'keys' => array_keys( $clean ) ), get_current_user_id() );
		\Factova\Orders\IssueFrom::after_save( $before, get_current_user_id() );
		return $this->get_settings();
	}

	/**
	 * Withdraws the consent.
	 */
	public function withdraw(): \WP_REST_Response {
		$this->c->get( Consent::class )->withdraw( get_current_user_id() );
		return new \WP_REST_Response( array( 'ok' => true ) );
	}

	/**
	 * Wizard state, with the tax rates to review.
	 */
	public function setup(): \WP_REST_Response {
		try {
			$status = $this->c->get( SetupService::class )->status();
		} catch ( \Throwable $e ) {
			// Without a safe key (AUDITORIA M6) nothing can be decrypted: only the requirements matter.
			$environment = \Factova\Fiscal\Environment::from( (string) Settings::get( 'environment' ) );
			$status      = array(
				'requirements'        => SetupService::requirements(),
				'requirements_ok'     => false,
				'questions'           => array_map( static fn( array $q ): string => $q['question'], \Factova\Setup\Scope::questions() ),
				'scope'               => \Factova\Setup\Scope::normalize( array() ),
				'scope_blocks'        => array(),
				'issuer'              => null,
				'store_address'       => \Factova\Setup\IssuerAddress::store_default(),
				'delete_nonce'        => '',
				'certificate_owned'   => false,
				'certificate'         => null,
				'certificate_error'   => '',
				'environment'         => $environment->value,
				'production_disabled' => CloneGuard::production_disabled(),
				'numbering_answered'  => SetupService::numbering_answered(),
				'fiscal_reviewed'     => false,
				'consent_texts'       => Consent::texts( $environment ),
				'consent_hash'        => Consent::current_hash( $environment ),
				'consent'             => false,
				'consent_state'       => \Factova\Setup\Consent::state( $environment ),
				'consent_given'       => \Factova\Setup\Consent::given(),
				'connection'          => null,
				'completed'           => false,
			);
		}
		$status['mapping']           = self::mapping();
		$status['codes']             = self::codes();
		$status['outside_vat_taxed'] = \Factova\Tax\ExportTerritories::taxed_states();
		$status['tax_based_on']      = \Factova\Tax\ExportTerritories::tax_based_on();
		$status['settings']          = Settings::all();
		$status['today']             = wp_date( 'Y-m-d' );
		$status['issue_from']        = \Factova\Orders\IssueFrom::effective_date();
		$status['held_days']         = \Factova\Orders\IssueFrom::held_days();
		$status['statuses']          = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
		return new \WP_REST_Response( $status );
	}

	/**
	 * Wizard steps.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function setup_step( \WP_REST_Request $request ) {
		$setup = $this->c->get( SetupService::class );
		$user  = get_current_user_id();
		// 0.2.8: a step is saved only when the previous ones are done (until the shop is set up).
		try {
			if ( ! $setup->step_allowed( (string) $request['step'] ) ) {
				return self::error( 'step_order', 409 );
			}
		} catch ( \Throwable $e ) {
			return self::error( 'step_order', 409 );
		}
		try {
			switch ( (string) $request['step'] ) {
				case 'scope':
					$blocks = $setup->save_scope( (array) $request->get_param( 'answers' ), $user );
					return new \WP_REST_Response( array( 'blocks' => $blocks ) );
				case 'issuer':
					$setup->save_issuer( (string) $request->get_param( 'nif' ), (string) $request->get_param( 'name' ), self::address_param( $request ), $user );
					break;
				case 'numbering':
					$setup->save_numbering( $request->get_param( 'other_systems' ), (array) $request->get_param( 'series' ), $user );
					break;
				case 'environment':
					// UX A3: going to production is irreversible, so it needs an explicit confirmation
					// (the checks and the word typed in the screen), from the wizard and from the Overview.
					if ( 'production' === (string) $request->get_param( 'environment' ) && 'production' !== (string) Settings::get( 'environment' ) && true !== $request->get_param( 'confirm_production' ) ) {
						return self::error( 'production_confirmation', 400 );
					}
					$setup->save_environment( (string) $request->get_param( 'environment' ), $user );
					break;
				case 'fiscal':
					$setup->save_fiscal( (array) $request->get_param( 'rates' ), (array) $request->get_param( 'scenarios' ), (array) $request->get_param( 'settings' ), true === $request->get_param( 'reviewed' ), $user );
					break;
				case 'consent':
					$boxes = array_map( static fn( $v ): bool => true === $v, (array) $request->get_param( 'boxes' ) );
					$setup->give_consent( $boxes, (string) $request->get_param( 'hash' ), $user );
					break;
				case 'connection':
					return new \WP_REST_Response( $setup->test_connection( $user ) );
				case 'complete':
					$missing = $setup->complete( $user );
					if ( $missing ) {
						return self::error( 'setup_incomplete', 400, array( 'missing' => $missing ) );
					}
					break;
			}
		} catch ( \InvalidArgumentException $e ) {
			return self::error( $e->getMessage(), 400 );
		}
		return $this->setup();
	}

	/**
	 * Certificate upload (multipart `file` + `password` + `kind`: own|entity|seal|third_party; a third
	 * party also sends `issuer_nif` and `issuer_name`). The password is never stored.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function upload_certificate( \WP_REST_Request $request ) {
		$p12 = self::uploaded( $request );
		if ( null === $p12 ) {
			return self::error( 'certificate_missing', 400 );
		}
		try {
			$in_order = $this->c->get( SetupService::class )->step_allowed( 'certificate' );
		} catch ( \Throwable $e ) {
			$in_order = true; // Unreadable stored certificate (keys changed): a new upload is the fix.
		}
		if ( ! $in_order ) {
			return self::error( 'step_order', 409 );
		}
		try {
			$this->c->get( SetupService::class )->save_certificate( $p12, (string) $request->get_param( 'password' ), sanitize_key( (string) $request->get_param( 'kind' ) ), get_current_user_id(), sanitize_text_field( (string) $request->get_param( 'issuer_nif' ) ), sanitize_text_field( (string) $request->get_param( 'issuer_name' ) ) );
		} catch ( \InvalidArgumentException $e ) {
			return self::error( $e->getMessage(), 400 );
		}
		AlertService::resolve( 'certificate' );
		return $this->setup();
	}

	/**
	 * «Delete the certificate» (Certificate tab, 0.2.8): capability `factova_manage_certificate`, the
	 * REST nonce of the session, the nonce of the action and the express confirmation. Issuing goes
	 * on and the records wait in the queue until another certificate is uploaded; the deletion is in
	 * the event log.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_certificate( \WP_REST_Request $request ) {
		if ( ! wp_verify_nonce( (string) $request->get_param( 'nonce' ), SetupService::DELETE_NONCE ) ) {
			return self::error( 'delete_cert_nonce', 403 );
		}
		if ( true !== $request->get_param( 'confirm' ) ) {
			return self::error( 'delete_cert_confirmation', 400 );
		}
		try {
			$this->c->get( SetupService::class )->delete_certificate( get_current_user_id() );
		} catch ( \InvalidArgumentException $e ) {
			return self::error( $e->getMessage(), 400 );
		}
		return $this->setup();
	}

	/**
	 * Tools state.
	 */
	public function tools(): \WP_REST_Response {
		$restore = $this->c->get( RestoreGuard::class );
		return new \WP_REST_Response(
			array(
				'verification'     => Monitor::last_verification(),
				'key'              => $this->key_state(),
				'clone'            => $this->c->get( CloneGuard::class )->for_screen(),
				'copy_pending'     => CloneGuard::copy_pending(),
				'copy_key'         => CloneGuard::copy_key_changed(),
				'restore'          => $restore->behind(),
				'series'           => $restore->series(),
				'proposal'         => $restore->proposal(), // 0.2.8 (punto 16): from the 3000 answers and, with an extension, its reconciliation.
				// AUDITORIA-0.2.8-B I-B2: the recovery renews the installation number of the whole site, so a
				// recovery of test chains also starts new production chains; the screen says it beforehand.
				'production_chain' => \Factova\Setup\ProductionLock::own_production_chain(),
				'doctor'           => $this->c->get( Doctor::class )->report(),
				'export_nonce'     => wp_create_nonce( 'factova_export' ),
				'export_url'       => admin_url( 'admin-post.php' ),
			)
		);
	}

	/**
	 * Full verification on demand.
	 */
	public function verify(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'chains' => $this->c->get( Monitor::class )->verify() ) );
	}

	/**
	 * Clone resolution: `shop` (with a re-uploaded certificate) or `copy`.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function clone( \WP_REST_Request $request ) {
		if ( ! self::password_ok( (string) $request->get_param( 'wp_password' ) ) ) {
			return self::error( 'wrong_password', 403 );
		}
		$guard = $this->c->get( CloneGuard::class );
		// Y-1: a copy flag pending confirmation is confirmed here, with the password.
		if ( null === CloneGuard::flag() && CloneGuard::copy_pending() && 'copy' === $request->get_param( 'resolution' ) ) {
			$guard->confirm_copy( get_current_user_id() );
			return $this->tools();
		}
		if ( null === CloneGuard::flag() ) {
			return self::error( 'no_clone', 400 );
		}
		if ( 'copy' === $request->get_param( 'resolution' ) ) {
			// V-1: the shop itself (same fingerprint, only the environment type changed) is never a copy.
			if ( ! $guard->copy_allowed() ) {
				return self::error( 'clone_same_site', 400 );
			}
			// V-1: the production records still pending will never be sent from here: express confirmation.
			if ( $guard->production_pending() > 0 && true !== $request->get_param( 'confirm_unsent' ) ) {
				return self::error( 'clone_unsent_confirmation', 400, array( 'pending' => $guard->production_pending() ) );
			}
			$guard->resolve_as_copy( get_current_user_id() );
		} elseif ( 'shop' === $request->get_param( 'resolution' ) && true === $request->get_param( 'old_site_offline' ) ) {
			$p12 = self::uploaded( $request );
			if ( null === $p12 ) {
				return self::error( 'certificate_missing', 400 );
			}
			try {
				$this->c->get( SetupService::class )->save_certificate( $p12, (string) $request->get_param( 'password' ), sanitize_key( (string) $request->get_param( 'kind' ) ), get_current_user_id(), sanitize_text_field( (string) $request->get_param( 'issuer_nif' ) ), sanitize_text_field( (string) $request->get_param( 'issuer_name' ) ) );
			} catch ( \InvalidArgumentException $e ) {
				return self::error( $e->getMessage(), 400 );
			}
			$guard->resolve_as_shop( get_current_user_id() );
		} else {
			return self::error( 'clone_confirmation', 400 );
		}
		AlertService::resolve( 'possible_clone' );
		return $this->tools();
	}

	/**
	 * Recovery after a restored backup.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restore( \WP_REST_Request $request ) {
		if ( ! self::password_ok( (string) $request->get_param( 'wp_password' ) ) ) {
			return self::error( 'wrong_password', 403 );
		}
		if ( true !== $request->get_param( 'confirm' ) ) {
			return self::error( 'restore_confirmation', 400 );
		}
		$last = array();
		foreach ( (array) $request->get_param( 'last_issued' ) as $series_id => $number ) {
			$last[ (int) $series_id ] = max( 0, (int) $number );
		}
		try {
			$this->c->get( RestoreGuard::class )->recover( get_current_user_id(), $last );
		} catch ( \InvalidArgumentException $e ) {
			return self::error( 'no_restore', 400 );
		}
		AlertService::resolve( 'possible_restore' );
		return $this->tools();
	}

	/**
	 * State of the encryption key for Tools (0.2.10).
	 *
	 * - `mode`: `migration` when FACTOVA_SECRET was added and the old key (the salts) is still there,
	 *   so the certificate is kept; `rekey` when the old key is gone, so the certificate has to be
	 *   uploaded again; '' without a pending change.
	 * - `line`: a line for wp-config.php, only for the folded advanced block (Factova never asks for it).
	 *
	 * @return array{changed: bool, mode: string, has_secret: bool, line: string}
	 */
	private function key_state(): array {
		$changed = $this->c->get( \Factova\Integrity\KeyGuard::class )->changed();
		$mode    = '';
		if ( $changed ) {
			$mode = $this->c->get( \Factova\Integrity\KeyMigration::class )->available() ? 'migration' : 'rekey';
		}
		return array(
			'changed'    => $changed,
			'mode'       => $mode,
			'has_secret' => \Factova\Credentials\KeyProvider::has_secret(),
			'line'       => \Factova\Credentials\KeyProvider::has_secret() ? '' : SetupService::secret_line(),
		);
	}

	/**
	 * Confirmation of a change of the integrity key (AUDITORIA B1), with the WordPress password.
	 *
	 * 0.2.10: when FACTOVA_SECRET was added and the salts did not change, the data are migrated with the
	 * old key and the certificate is kept (`KeyMigration`). If the old key does not verify everything, or
	 * it is gone, the recovery of `RekeyService` runs: the AEAT chain of fingerprints is checked and only
	 * the certificates the new key cannot read are deleted. The answer says which one ran
	 * (`key_result.mode`) and whether the certificate has to be uploaded again
	 * (`key_result.certificate_lost`).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rekey( \WP_REST_Request $request ) {
		if ( ! self::password_ok( (string) $request->get_param( 'wp_password' ) ) ) {
			return self::error( 'wrong_password', 403 );
		}
		$migration = $this->c->get( \Factova\Integrity\KeyMigration::class );
		$result    = null;
		if ( $migration->available() ) {
			try {
				$done   = $migration->migrate( get_current_user_id() );
				$result = array(
					'mode'             => 'migration',
					'certificate_lost' => $done['certificate_lost'],
				);
			} catch ( \InvalidArgumentException $e ) {
				// AUDITORIA-0.2.10 M-2: only «the old key does not verify everything» goes to the recovery
				// below (AEAT chain only); anything else is answered as it is and can be retried.
				if ( 'old_key_failed' !== $e->getMessage() ) {
					return self::error( $e->getMessage(), 409 );
				}
			} catch ( \Throwable $e ) {
				// A write error half-way: nothing was accepted and nothing was deleted (M-1).
				return self::error( 'key_retry', 503 );
			}
		}
		if ( null === $result ) {
			$rekey = $this->c->get( \Factova\Integrity\RekeyService::class );
			try {
				$rekey->rekey( get_current_user_id() );
			} catch ( \InvalidArgumentException $e ) {
				return self::error( $e->getMessage(), 409 );
			} catch ( \Throwable $e ) {
				return self::error( 'key_retry', 503 );
			}
			$result = array(
				'mode'             => 'rekey',
				'certificate_lost' => $rekey->certificate_lost(),
			);
		}
		$this->c->get( Monitor::class )->verify();
		AlertService::resolve( 'key_changed' );
		AlertService::resolve( 'chain_integrity' );
		$response = $this->tools();
		$response->set_data( array_merge( (array) $response->get_data(), array( 'key_result' => $result ) ) );
		return $response;
	}

	/**
	 * Responsible declaration of the installed version.
	 */
	public function about(): \WP_REST_Response {
		return new \WP_REST_Response( $this->c->get( Declaration::class )->for_screen() );
	}

	/**
	 * Dismisses the welcome panel for good (user meta).
	 */
	public function dismiss_welcome(): \WP_REST_Response {
		update_user_meta( get_current_user_id(), 'factova_welcome_dismissed', 1 );
		return new \WP_REST_Response( array( 'ok' => true ) );
	}

	/**
	 * Dismisses a low-priority recommendation of the Overview for good (user meta), 0.2.8.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function dismiss_tip( \WP_REST_Request $request ): \WP_REST_Response {
		$id = (string) $request->get_param( 'id' );
		if ( in_array( $id, self::TIPS, true ) ) {
			$tips = array_values( array_unique( array_merge( self::dismissed_tips(), array( $id ) ) ) );
			update_user_meta( get_current_user_id(), self::TIPS_META, $tips );
		}
		return new \WP_REST_Response( array( 'dismissed_tips' => self::dismissed_tips() ) );
	}

	/**
	 * Orders held because WooCommerce charged VAT to the Canary Islands, Ceuta or Melilla.
	 *
	 * @param array<int, array<string, mixed>> $orders Held orders (PendingService::lists()).
	 */
	private static function outside_vat_held( array $orders ): int {
		return count( array_filter( $orders, static fn( array $o ): bool => \Factova\Orders\HoldReason::OUTSIDE_VAT_TAXED === ( $o['reason'] ?? '' ) ) );
	}

	/**
	 * Recommendations the current user dismissed.
	 *
	 * @return list<string>
	 */
	private static function dismissed_tips(): array {
		$tips = get_user_meta( get_current_user_id(), self::TIPS_META, true );
		return array_values( array_intersect( self::TIPS, is_array( $tips ) ? array_map( 'strval', $tips ) : array() ) );
	}

	/**
	 * Official codes of the tax mapping admitted for IVA, with their plain description (0.2.8).
	 *
	 * @return array<string, mixed>
	 */
	private static function codes(): array {
		// AUDITORIA-0.2.8-B B-B4: the same lists the server admits (Tax\Scenarios::allowed(), E1-E6 for
		// IVA: E7 and E8 are IGIC only, validations 15.5).
		return \Factova\Tax\Scenarios::allowed( null ) + array( 'labels' => \Factova\Admin\CodeLabels::all() );
	}

	/**
	 * Tax rates of WooCommerce with their mapping (or the proposal) and the scenarios.
	 *
	 * @return array{rates: list<array<string, mixed>>, scenarios: list<array<string, mixed>>}
	 */
	public static function mapping(): array {
		global $wpdb;
		$rows  = $wpdb->get_results( "SELECT tax_rate_id, tax_rate_country, tax_rate, tax_rate_name, tax_rate_class FROM {$wpdb->prefix}woocommerce_tax_rates ORDER BY tax_rate_order, tax_rate_id", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read of WooCommerce tax rates for the mapping screen.
		$repo  = new MappingRepository();
		$rates = array();
		foreach ( (array) $rows as $row ) {
			$rates[ (int) $row['tax_rate_id'] ] = (int) round( (float) $row['tax_rate'] * 100 );
		}
		$proposals = MappingRepository::proposals( $rates );
		$re_pairs  = \Factova\Tax\EquivalenceSurcharge::rate_pairs();
		$out       = array(
			'rates'     => array(),
			'scenarios' => array(),
		);
		foreach ( (array) $rows as $row ) {
			$id = (int) $row['tax_rate_id'];
			if ( isset( $re_pairs[ $id ] ) ) {
				continue; // Surcharge rates follow their VAT rate (§ 4.5).
			}
			$current        = $repo->for_rate( $id );
			$mapping        = $current ?? ( $proposals['rates'][ $id ] ?? null );
			$out['rates'][] = array(
				'id'          => $id,
				'country'     => (string) $row['tax_rate_country'],
				'rate'        => (string) $row['tax_rate'],
				'name'        => (string) $row['tax_rate_name'],
				'class'       => (string) $row['tax_rate_class'],
				'mapping'     => $mapping instanceof TaxMapping ? $mapping->to_array() : null,
				// 0.2.8: whether a mapping is saved (without one, the screen preselects the recommendation).
				'saved'       => $current instanceof TaxMapping,
				// AUDITORIA-0.2.8-B RB-B1: a saved mapping the rules no longer admit is «Not reviewed»,
				// shown as saved and with the reason.
				'reviewed'    => $current instanceof TaxMapping && $current->is_reviewed() && \Factova\Tax\Scenarios::admits( null, $current ),
				'problem'     => $current instanceof TaxMapping ? \Factova\Tax\Scenarios::problem( null, $current ) : '',
				'recommended' => \Factova\Tax\Scenarios::recommended( null, $rates[ $id ] ),
			);
		}
		// 0.2.8 (AUDITORIA-0.2.8-B): the recommendation and the codes each row admits come from the
		// server (Tax\Scenarios), the same rules save_fiscal() applies.
		foreach ( \Factova\Tax\Scenarios::ALL as $scenario ) {
			$current            = $repo->for_scenario( $scenario );
			$mapping            = $current ?? ( $proposals['scenarios'][ $scenario ] ?? null );
			$out['scenarios'][] = array(
				'id'          => $scenario,
				'mapping'     => $mapping instanceof TaxMapping ? $mapping->to_array() : null,
				'saved'       => $current instanceof TaxMapping,
				'reviewed'    => $current instanceof TaxMapping && $current->is_reviewed() && \Factova\Tax\Scenarios::admits( $scenario, $current ),
				'problem'     => $current instanceof TaxMapping ? \Factova\Tax\Scenarios::problem( $scenario, $current ) : '',
				'recommended' => \Factova\Tax\Scenarios::recommended( $scenario ),
				'allowed'     => \Factova\Tax\Scenarios::allowed( $scenario ),
				'optional'    => in_array( $scenario, \Factova\Tax\Scenarios::OPTIONAL, true ),
			);
		}
		return $out;
	}

	/**
	 * Rows of the tax mapping still to review (an optional row left unused does not count).
	 *
	 * @param array{rates: list<array<string, mixed>>, scenarios: list<array<string, mixed>>} $mapping mapping().
	 */
	public static function unreviewed_rows( array $mapping ): int {
		$rows = array_merge( $mapping['rates'], $mapping['scenarios'] );
		return count( array_filter( $rows, static fn( array $r ): bool => ! $r['reviewed'] && ! ( ! empty( $r['optional'] ) && empty( $r['saved'] ) && '' === (string) ( $r['problem'] ?? '' ) ) ) );
	}

	/**
	 * Certificate summary for the Overview.
	 *
	 * @param array<string, string|null>|null $issuer Issuer row (null: primary).
	 * @return array<string, mixed>|null
	 */
	private function certificate( ?array $issuer = null ): ?array {
		$issuer = $issuer ?? ( new IssuerRepository( $this->db() ) )->first_active();
		if ( null === $issuer ) {
			return null;
		}
		try {
			$credential = $this->c->get( CredentialProviderInterface::class )->for_issuer( (int) $issuer['id'] );
		} catch ( \Throwable $e ) {
			return array( 'error' => 'unreadable' );
		}
		if ( null === $credential ) {
			return null;
		}
		$out = SetupService::describe( $credential, (string) $issuer['nif'] );
		$credential->wipe();
		return $out;
	}

	/**
	 * Uploaded certificate: multipart file or base64 `file_base64`.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	private static function uploaded( \WP_REST_Request $request ): ?string {
		$files = $request->get_file_params();
		if ( isset( $files['file']['tmp_name'] ) && is_uploaded_file( (string) $files['file']['tmp_name'] ) && (int) $files['file']['size'] <= \Factova\Credentials\P12Importer::MAX_BYTES ) {
			$data = file_get_contents( (string) $files['file']['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Uploaded temporary file, never stored.
			return false === $data ? null : $data;
		}
		$base64 = (string) $request->get_param( 'file_base64' );
		if ( '' !== $base64 && strlen( $base64 ) <= \Factova\Credentials\P12Importer::MAX_BYTES * 2 ) {
			$data = base64_decode( $base64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary certificate sent as JSON by the admin app.
			return false === $data ? null : $data;
		}
		return null;
	}

	/**
	 * Re-authentication with the WordPress password.
	 *
	 * @param string $password Password.
	 */
	private static function password_ok( string $password ): bool {
		$user = wp_get_current_user();
		return $user->exists() && '' !== $password && wp_check_password( $password, $user->user_pass, $user->ID );
	}

	/**
	 * Registers a route.
	 *
	 * @param string               $path       Path.
	 * @param string               $method     Method.
	 * @param callable             $callback   Callback.
	 * @param callable             $permission Permission.
	 * @param array<string, mixed> $args       Args.
	 */
	private function route( string $path, string $method, callable $callback, callable $permission, array $args = array() ): void {
		register_rest_route(
			self::NAMESPACE,
			$path,
			array(
				'methods'             => $method,
				'callback'            => $callback,
				'permission_callback' => $permission,
				'args'                => $args,
			)
		);
	}

	/**
	 * Permission callback for a capability.
	 *
	 * @param string $capability Capability.
	 */
	private static function can( string $capability ): callable {
		return static fn(): bool => current_user_can( $capability );
	}

	/**
	 * Connection.
	 */
	private function db(): Connection {
		return $this->c->get( Connection::class );
	}

	/**
	 * Translated error.
	 *
	 * @param string               $code   Code.
	 * @param int                  $status HTTP status.
	 * @param array<string, mixed> $extra  Extra data.
	 */
	private static function error( string $code, int $status, array $extra = array() ): \WP_Error {
		return new \WP_Error( 'factova_' . $code, ErrorMessages::get( $code ), array_merge( array( 'status' => $status ), $extra ) );
	}
}
