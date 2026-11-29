<?php
/**
 * Render of factova/order-invoice.
 *
 * @package Factova
 */

defined( 'ABSPATH' ) || exit;

if ( function_exists( 'factova' ) && factova()->is_loaded() && factova()->container()->has( \Factova\Pdf\OrderInvoiceBlock::class ) ) {
	echo factova()->container()->get( \Factova\Pdf\OrderInvoiceBlock::class )->render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in OrderInvoiceBlock::render().
}
