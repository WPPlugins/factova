<?php
/**
 * Orders, checkout, tax mapping and surcharge.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Providers;

use Factova\Checkout\BlocksFields;
use Factova\Checkout\ClassicFields;
use Factova\Checkout\TaxIdReader;
use Factova\Container;
use Factova\Integrity\EventLog;
use Factova\Issuing\IssuingService;
use Factova\Orders\DraftBuilder;
use Factova\Orders\IssuerResolverInterface;
use Factova\Orders\InvoiceDifferences;
use Factova\Orders\InvoiceFilter;
use Factova\Orders\ManualInvoiceBuilder;
use Factova\Orders\OrderDeletion;
use Factova\Orders\RefundMapper;
use Factova\Orders\OrderScreens;
use Factova\Orders\SeriesResolverInterface;
use Factova\Orders\SettingsSeriesResolver;
use Factova\Orders\SingleIssuerResolver;
use Factova\Orders\Triggers;
use Factova\Persistence\Connection;
use Factova\Queue\ConsentGate;
use Factova\ServiceProviderInterface;
use Factova\Tax\EquivalenceSurcharge;
use Factova\Tax\MappingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Wires L4 and L5. The resolvers are open input services for extensions; the draft builder and the
 * triggers are sealed.
 *
 * @since 0.3.0
 */
final class OrdersProvider implements ServiceProviderInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $c Container.
	 */
	public function register( Container $c ): void {
		$c->set( MappingRepository::class, static fn( Container $c ): MappingRepository => new MappingRepository( $c->get( EventLog::class ) ) );
		$c->set( IssuerResolverInterface::class, static fn( Container $c ): IssuerResolverInterface => new SingleIssuerResolver( $c->get( Connection::class ) ) );
		$c->set( SeriesResolverInterface::class, static fn(): SeriesResolverInterface => new SettingsSeriesResolver() );
		$c->set( TaxIdReader::class, static fn(): TaxIdReader => new TaxIdReader() );
		$c->set(
			DraftBuilder::class,
			static fn( Container $c ): DraftBuilder => new DraftBuilder(
				$c->get( MappingRepository::class ),
				$c->get( IssuerResolverInterface::class ),
				$c->get( SeriesResolverInterface::class ),
				$c->get( TaxIdReader::class )
			)
		);
		$c->set(
			Triggers::class,
			static fn( Container $c ): Triggers => new Triggers(
				$c->get( Connection::class ),
				$c->get( DraftBuilder::class ),
				static fn(): IssuingService => $c->get( IssuingService::class ),
				$c->get( ConsentGate::class )
			)
		);
		$c->set(
			RefundMapper::class,
			static fn( Container $c ): RefundMapper => new RefundMapper(
				$c->get( Connection::class ),
				$c->get( IssuerResolverInterface::class ),
				$c->get( SeriesResolverInterface::class ),
				static fn(): IssuingService => $c->get( IssuingService::class )
			)
		);
		$c->set(
			\Factova\Orders\CancelledInvoices::class,
			static fn( Container $c ): \Factova\Orders\CancelledInvoices => new \Factova\Orders\CancelledInvoices(
				$c->get( Connection::class ),
				$c->get( IssuerResolverInterface::class ),
				$c->get( SeriesResolverInterface::class ),
				static fn(): IssuingService => $c->get( IssuingService::class )
			)
		);
		$c->set( \Factova\Orders\RectificationEvents::class, static fn( Container $c ): \Factova\Orders\RectificationEvents => new \Factova\Orders\RectificationEvents( $c->get( Connection::class ), $c->get( \Factova\Orders\CancelledInvoices::class ) ) );
		$c->set( ManualInvoiceBuilder::class, static fn( Container $c ): ManualInvoiceBuilder => new ManualInvoiceBuilder( $c->get( MappingRepository::class ) ) );
		$c->set( InvoiceFilter::class, static fn( Container $c ): InvoiceFilter => new InvoiceFilter( $c->get( Connection::class ) ) );
		$c->set( InvoiceDifferences::class, static fn( Container $c ): InvoiceDifferences => new InvoiceDifferences( $c->get( Connection::class ) ) );
		$c->set( OrderScreens::class, static fn( Container $c ): OrderScreens => new OrderScreens( $c->get( Connection::class ) ) );
		$c->set( OrderDeletion::class, static fn( Container $c ): OrderDeletion => new OrderDeletion( $c->get( Connection::class ), $c->get( EventLog::class ) ) );
		$c->set( EquivalenceSurcharge::class, static fn(): EquivalenceSurcharge => new EquivalenceSurcharge() );
		// Open service (not sealed): who is a customer under the equivalence surcharge.
		$c->set( \Factova\Tax\ReCustomerResolverInterface::class, static fn(): \Factova\Tax\ReCustomerResolverInterface => new \Factova\Tax\UserMetaReCustomerResolver() );
		$c->set( BlocksFields::class, static fn(): BlocksFields => new BlocksFields() );
		$c->set( \Factova\Orders\Reconciler::class, static fn( Container $c ): \Factova\Orders\Reconciler => new \Factova\Orders\Reconciler( $c->get( Connection::class ), $c->get( \Factova\Orders\CancelledInvoices::class ) ) );
		$c->set( \Factova\Checkout\CartExemption::class, static fn(): \Factova\Checkout\CartExemption => new \Factova\Checkout\CartExemption() );
		$c->set( ClassicFields::class, static fn(): ClassicFields => new ClassicFields() );

		$c->seal( DraftBuilder::class, Triggers::class, RefundMapper::class, \Factova\Orders\CancelledInvoices::class, \Factova\Orders\RectificationEvents::class, ManualInvoiceBuilder::class, MappingRepository::class, TaxIdReader::class );

		// `woocommerce_init` fires before our boot (init:5): the block checkout fields hook in now.
		$c->get( BlocksFields::class )->register();
		$c->get( \Factova\Orders\Reconciler::class )->register();
		$c->get( \Factova\Checkout\CartExemption::class )->register();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $c Container.
	 */
	public function boot( Container $c ): void {
		$c->get( Triggers::class )->register();
		$c->get( RefundMapper::class )->register();
		$c->get( \Factova\Orders\CancelledInvoices::class )->register();
		$c->get( \Factova\Orders\RectificationEvents::class )->register();
		$c->get( EquivalenceSurcharge::class )->register();
		$c->get( ClassicFields::class )->register();
		$c->get( OrderDeletion::class )->register();
		if ( is_admin() ) {
			$c->get( OrderScreens::class )->register();
			$c->get( InvoiceFilter::class )->register();
		}
	}
}
