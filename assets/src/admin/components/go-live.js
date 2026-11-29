/**
 * «Go to production» (UX A3): a button and a modal with a checklist, the irreversibility warning and
 * the word PRODUCCIÓN typed to confirm. It reuses the wizard route (`/setup/environment`, which
 * resets the connection test and asks again for the consent of the production environment) and then
 * opens the wizard on the next pending step: Consent and Connection test.
 */
import {
	Button,
	CheckboxControl,
	Modal,
	Notice,
	TextControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { api, config, errorText } from '../api';

/**
 * Word to type. Translatable, so a translation can choose its own word; the server only checks the
 * confirmation flag.
 *
 * @return {string} Word.
 */
const confirmWord = () =>
	/* translators: word the merchant types to confirm going to production. */
	__( 'PRODUCTION', 'factova' );

/**
 * Checklist of the modal.
 *
 * @param {boolean} otherPlugins Another invoicing plugin is active.
 * @return {Array<Object>} Checks.
 */
const checks = ( otherPlugins ) =>
	[
		{
			id: 'test_order',
			label: __(
				'I have made at least one test order and checked its PDF.',
				'factova'
			),
		},
		{
			id: 'adviser',
			label: __(
				'I have checked the taxes (the tax mapping) with my adviser.',
				'factova'
			),
		},
		{
			id: 'certificate',
			label: __(
				'I have the certificate I will use in production (the test one may not work).',
				'factova'
			),
		},
		otherPlugins && {
			id: 'plugins',
			label: __(
				'I have turned off the invoices of any other plugin.',
				'factova'
			),
		},
	].filter( Boolean );

/**
 * Explanation shown in the wizard and in the modal.
 */
export function IrreversibleNotice() {
	return (
		<Notice status="error" isDismissible={ false }>
			<strong>{ __( 'This cannot be undone.', 'factova' ) }</strong>{ ' ' }
			{ __(
				'From the first submission to production, invoices have fiscal validity, are numbered from the start in the production series and you cannot go back to test. Test invoices are kept apart.',
				'factova'
			) }
		</Notice>
	);
}

/**
 * Modal.
 *
 * @param {Object}   props              Props.
 * @param {boolean}  props.otherPlugins Another invoicing plugin is active.
 * @param {Function} props.onClose      Close.
 */
export function GoLiveModal( { otherPlugins, onClose } ) {
	const list = checks( otherPlugins );
	const [ ticked, setTicked ] = useState( {} );
	const [ word, setWord ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	// Capitals and accents do not matter («produccion» is fine).
	const plain = ( text ) =>
		String( text )
			.normalize( 'NFD' )
			.replace( /[̀-ͯ]/g, '' )
			.trim()
			.toUpperCase();
	const ready =
		list.every( ( c ) => ticked[ c.id ] ) &&
		plain( word ) === plain( confirmWord() );
	const submit = () => {
		setBusy( true );
		setError( '' );
		api( '/setup/environment', {
			environment: 'production',
			confirm_production: true,
		} ).then(
			() => {
				window.location.href = config.setupUrl;
			},
			( e ) => {
				setBusy( false );
				setError( errorText( e ) );
			}
		);
	};
	return (
		<Modal
			title={ __( 'Go to production', 'factova' ) }
			onRequestClose={ onClose }
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<p>
				{ __(
					'Before you go to production, check these points:',
					'factova'
				) }
			</p>
			{ list.map( ( c ) => (
				<CheckboxControl
					__nextHasNoMarginBottom
					key={ c.id }
					label={ c.label }
					checked={ !! ticked[ c.id ] }
					onChange={ ( v ) =>
						setTicked( { ...ticked, [ c.id ]: v } )
					}
				/>
			) ) }
			<IrreversibleNotice />
			<p>
				{ __(
					'Next you will give your consent for production and test the connection again. Until you finish, new orders wait in Pending and are invoiced afterwards.',
					'factova'
				) }
			</p>
			<TextControl
				__nextHasNoMarginBottom
				label={ sprintf(
					/* translators: %s: word to type (PRODUCTION). */
					__( 'Type %s to confirm', 'factova' ),
					confirmWord()
				) }
				value={ word }
				autoComplete="off"
				onChange={ setWord }
			/>
			<div className="factova-modal-actions">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Back', 'factova' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive
					isBusy={ busy }
					disabled={ busy || ! ready }
					onClick={ submit }
				>
					{ __( 'Go to production', 'factova' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * Button that opens the modal.
 *
 * @param {Object}  props              Props.
 * @param {boolean} props.otherPlugins Another invoicing plugin is active.
 * @param {string}  [props.variant]    Button variant.
 */
export default function GoLiveButton( { otherPlugins, variant = 'primary' } ) {
	const [ open, setOpen ] = useState( false );
	return (
		<>
			<Button variant={ variant } onClick={ () => setOpen( true ) }>
				{ __( 'Go to production…', 'factova' ) }
			</Button>
			{ open && (
				<GoLiveModal
					otherPlugins={ otherPlugins }
					onClose={ () => setOpen( false ) }
				/>
			) }
		</>
	);
}
