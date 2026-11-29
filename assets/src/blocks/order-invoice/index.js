/**
 * Editor side of factova/order-invoice: a placeholder (the block is rendered on the server).
 */
import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps } from '@wordpress/block-editor';
import { Placeholder } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import metadata from './block.json';

function Edit() {
	return (
		<div { ...useBlockProps() }>
			<Placeholder
				label={ __( 'Order invoice (VERI*FACTU)', 'factova' ) }
				instructions={ __(
					'Customers see the link to download their invoice here, or a note that it will arrive by email.',
					'factova'
				) }
			/>
		</div>
	);
}

registerBlockType( metadata.name, { edit: Edit, save: () => null } );
