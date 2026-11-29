<?php
/**
 * Fiscal core services.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Providers;

use Factova\Container;
use Factova\Fiscal\Hash\HashCalculator;
use Factova\Fiscal\Qr\QrUrl;
use Factova\Fiscal\RecordFactory;
use Factova\Fiscal\Rules\InvoiceTypeResolver;
use Factova\Fiscal\Rules\RecordRules;
use Factova\Fiscal\Rules\RefundRules;
use Factova\Fiscal\TaxId\Validator;
use Factova\Fiscal\Xml\EnvelopeBuilder;
use Factova\Fiscal\Xml\RecordXmlBuilder;
use Factova\Fiscal\Xml\ResponseParser;
use Factova\ServiceProviderInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the pure fiscal core and seals every service that hashes, serialises or interprets
 * records (ARCHITECTURE § 1.4): extensions can consume them, never replace them.
 *
 * @since 0.1.0
 */
final class FiscalProvider implements ServiceProviderInterface {

	/**
	 * Sealed service ids.
	 *
	 * @var string[]
	 */
	public const SEALED = array(
		HashCalculator::class,
		RecordXmlBuilder::class,
		RecordRules::class,
		RecordFactory::class,
		EnvelopeBuilder::class,
		ResponseParser::class,
		QrUrl::class,
		InvoiceTypeResolver::class,
		RefundRules::class,
		Validator::class,
	);

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $container Container.
	 */
	public function register( Container $container ): void {
		$container->set( HashCalculator::class, static fn(): HashCalculator => new HashCalculator() );
		$container->set( RecordXmlBuilder::class, static fn(): RecordXmlBuilder => new RecordXmlBuilder() );
		$container->set( RecordRules::class, static fn(): RecordRules => new RecordRules() );
		$container->set(
			RecordFactory::class,
			static fn( Container $c ): RecordFactory => new RecordFactory(
				$c->get( RecordRules::class ),
				$c->get( HashCalculator::class ),
				$c->get( RecordXmlBuilder::class )
			)
		);
		$container->set( EnvelopeBuilder::class, static fn(): EnvelopeBuilder => new EnvelopeBuilder() );
		$container->set( ResponseParser::class, static fn(): ResponseParser => new ResponseParser() );
		$container->set( QrUrl::class, static fn(): QrUrl => new QrUrl() );
		$container->set( InvoiceTypeResolver::class, static fn(): InvoiceTypeResolver => new InvoiceTypeResolver() );
		$container->set( RefundRules::class, static fn(): RefundRules => new RefundRules() );
		$container->set( Validator::class, static fn(): Validator => new Validator() );

		$container->seal( ...self::SEALED );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $container Container.
	 */
	public function boot( Container $container ): void {
	}
}
