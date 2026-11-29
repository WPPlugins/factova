<?php
/**
 * Equivalence surcharge: switch it on and flag customers.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Admin;

use Factova\Integrity\EventLog;
use Factova\Tax\EquivalenceSurcharge;

defined( 'ABSPATH' ) || exit;

/**
 * 0.2.8 (PRUEBAS-PREPORTAL B-1): the surcharge was announced but nothing switched it on. Settings >
 * Equivalence surcharge creates (or removes) the surcharge rates of WooCommerce paired with the
 * Spanish VAT rates, and the profile of each customer has a box «under the equivalence surcharge»
 * (user meta `factova_re`, read by the open service ReCustomerResolverInterface).
 *
 * @since 0.2.8
 */
final class SurchargeAdmin {

	public const NONCE = 'factova_re_profile';

	/**
	 * Constructor.
	 *
	 * @param EventLog $log Event log.
	 */
	public function __construct( private EventLog $log ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'show_user_profile', array( $this, 'profile_field' ) );
		add_action( 'edit_user_profile', array( $this, 'profile_field' ) );
		add_action( 'personal_options_update', array( $this, 'save_profile' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save_profile' ) );
	}

	/**
	 * State for Settings.
	 *
	 * @return array{enabled: bool, rates: list<array{re_rate_id: int, iva_rate_id: int}>, customers: int}
	 */
	public static function state(): array {
		$rates = array();
		foreach ( EquivalenceSurcharge::rate_pairs() as $re => $iva ) {
			$rates[] = array(
				're_rate_id'  => (int) $re,
				'iva_rate_id' => (int) $iva,
			);
		}
		$customers = get_users(
			array(
				'meta_key'   => EquivalenceSurcharge::USER_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Count shown in Settings.
				'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Count shown in Settings.
				'fields'     => 'ID',
				'number'     => 1000,
			)
		);
		return array(
			'enabled'   => array() !== $rates,
			'rates'     => $rates,
			'customers' => count( $customers ),
		);
	}

	/**
	 * Switches the surcharge on (creates the paired rates) or off (removes them).
	 *
	 * @param bool $enable  On or off.
	 * @param int  $user_id User.
	 * @return array{enabled: bool, rates: list<array{re_rate_id: int, iva_rate_id: int}>, customers: int}
	 */
	public function set_enabled( bool $enable, int $user_id ): array {
		if ( $enable ) {
			$pairs = EquivalenceSurcharge::ensure_rates();
		} else {
			foreach ( array_keys( EquivalenceSurcharge::rate_pairs() ) as $re_rate_id ) {
				\WC_Tax::_delete_tax_rate( (int) $re_rate_id );
			}
			delete_option( EquivalenceSurcharge::RATES_OPTION );
			$pairs = array();
		}
		$this->log->append(
			'surcharge_' . ( $enable ? 'enabled' : 'disabled' ),
			array( 'rates' => $pairs ),
			$user_id
		);
		return self::state();
	}

	/**
	 * Box in the user profile.
	 *
	 * @param \WP_User $user User.
	 */
	public function profile_field( $user ): void {
		if ( ! $user instanceof \WP_User || ! current_user_can( Capabilities::MANAGE_SETTINGS ) || ! EquivalenceSurcharge::rate_pairs() ) {
			return;
		}
		$checked = EquivalenceSurcharge::is_customer_flagged( $user->ID );
		?>
		<h2><?php esc_html_e( 'Invoices (Factova)', 'factova' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Equivalence surcharge', 'factova' ); ?></th>
				<td>
					<?php wp_nonce_field( self::NONCE, 'factova_re_nonce' ); ?>
					<label for="factova-re">
						<input type="checkbox" name="factova_re" id="factova-re" value="1" <?php checked( $checked ); ?> />
						<?php esc_html_e( 'This customer is a retailer under the equivalence surcharge', 'factova' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'Their orders add the surcharge (5.2 %, 1.4 % or 0.5 %, according to the VAT rate) and always get a complete invoice with their NIF. Tick it only if the customer has told you they are under this special regime.', 'factova' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Saves the box.
	 *
	 * @param int $user_id User being edited.
	 */
	public function save_profile( $user_id ): void {
		$user_id = (int) $user_id;
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		$nonce = isset( $_POST['factova_re_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['factova_re_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			return;
		}
		$flag   = isset( $_POST['factova_re'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['factova_re'] ) );
		$before = EquivalenceSurcharge::is_customer_flagged( $user_id );
		if ( $flag === $before ) {
			return;
		}
		if ( $flag ) {
			update_user_meta( $user_id, EquivalenceSurcharge::USER_META, '1' );
		} else {
			delete_user_meta( $user_id, EquivalenceSurcharge::USER_META );
		}
		$this->log->append(
			'surcharge_customer',
			array(
				'customer' => $user_id,
				'flag'     => $flag,
			),
			get_current_user_id()
		);
	}
}
