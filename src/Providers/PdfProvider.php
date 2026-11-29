<?php
/**
 * PDF, downloads, emails, My Account and the order-invoice block.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Providers;

use Factova\Container;
use Factova\Integrity\PrivateDirectory;
use Factova\Pdf\CustomerScreens;
use Factova\Pdf\Download;
use Factova\Pdf\OrderInvoiceBlock;
use Factova\Pdf\Renderer;
use Factova\Pdf\Storage;
use Factova\Persistence\Connection;
use Factova\ServiceProviderInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Wires L7. The renderer and the storage are sealed; templates are added through
 * `factova_pdf_templates`.
 *
 * @since 0.4.0
 */
final class PdfProvider implements ServiceProviderInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $c Container.
	 */
	public function register( Container $c ): void {
		$c->set( Renderer::class, static fn( Container $c ): Renderer => new Renderer( $c->get( Connection::class ), FACTOVA_PATH . 'resources/fonts' ) );
		$c->set( Storage::class, static fn( Container $c ): Storage => new Storage( $c->get( Connection::class ), PrivateDirectory::path(), $c->get( Renderer::class ) ) );
		$c->set( Download::class, static fn( Container $c ): Download => new Download( $c->get( Connection::class ), $c->get( Storage::class ), $c->get( Renderer::class ) ) );
		$c->set( CustomerScreens::class, static fn( Container $c ): CustomerScreens => new CustomerScreens( $c->get( Download::class ), $c->get( Storage::class ) ) );
		$c->set( OrderInvoiceBlock::class, static fn( Container $c ): OrderInvoiceBlock => new OrderInvoiceBlock( $c->get( Download::class ) ) );
		$c->seal( Renderer::class, Storage::class, Download::class );

		// The block type registers on init; hook it now so it is ready before init runs.
		$c->get( OrderInvoiceBlock::class )->register();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $c Container.
	 */
	public function boot( Container $c ): void {
		$c->get( Download::class )->register();
		$c->get( CustomerScreens::class )->register();
	}
}
