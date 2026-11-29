/**
 * Extends the @wordpress/scripts config with the WooCommerce dependency extraction, so @woocommerce/*
 * packages are externals (wc-blocks-checkout, wc-settings...).
 *
 * Entries are added per milestone: admin app (L8), checkout NIF field (L5), order-invoice block (L7).
 */
const path = require( 'path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const WooCommerceDependencyExtractionWebpackPlugin = require( '@woocommerce/dependency-extraction-webpack-plugin' );

const src = ( file ) => path.resolve( __dirname, 'assets/src', file );

module.exports = {
	...defaultConfig,
	entry: {
		admin: src( 'admin/index.js' ),
		deactivation: src( 'deactivation/index.js' ),
		'classic-checkout': src( 'classic/classic-checkout.js' ),
		'blocks/order-invoice/index': src( 'blocks/order-invoice/index.js' ),
	},
	plugins: [
		...defaultConfig.plugins.filter(
			( plugin ) =>
				plugin.constructor.name !== 'DependencyExtractionWebpackPlugin'
		),
		new WooCommerceDependencyExtractionWebpackPlugin(),
	],
};
