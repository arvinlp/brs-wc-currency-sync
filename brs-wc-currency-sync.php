<?php
/**
 * Plugin Name: ALP WC Currency Sync
 * Plugin URI: https://arvinlp.ir/
 * Description: Fetches BRS currency rates and syncs WooCommerce product prices from source-currency amounts.
 * Version: 1.0.0
 * Author: Arvin Loripour
 * License: GPL-2.0-or-later
 * Requires Plugins: woocommerce
 * Text Domain: brs-wc-currency-sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'BRS_WC_Currency_Sync' ) ) {
	class BRS_WC_Currency_Sync {
		const VERSION               = '1.0.0';
		const OPTION_SETTINGS        = 'brs_wcfx_settings';
		const OPTION_RATES           = 'brs_wcfx_rates';
		const OPTION_LAST_FETCH      = 'brs_wcfx_last_fetch';
		const OPTION_LAST_ERROR      = 'brs_wcfx_last_error';
		const CRON_REFRESH_HOOK      = 'brs_wcfx_refresh_rates';
		const CRON_SYNC_HOOK         = 'brs_wcfx_sync_products';
		const META_ENABLED           = '_brs_wcfx_enabled';
		const META_BASE_PRICE        = '_brs_wcfx_base_price';
		const META_BASE_SALE_PRICE   = '_brs_wcfx_base_sale_price';
		const META_LAST_RATE         = '_brs_wcfx_last_rate';
		const META_LAST_SYNC         = '_brs_wcfx_last_sync';
		const META_LAST_CONVERTED    = '_brs_wcfx_last_converted';
		const NONCE_ACTION           = 'brs_wcfx_save_product';
		const NONCE_NAME             = 'brs_wcfx_nonce';
		const DEFAULT_SOURCE_CURRENCY = 'USD';

		private static $is_syncing = false;
		private static $instance    = null;

		public static function bootstrap() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		public function __construct() {
			add_action( 'init', array( $this, 'maybe_schedule_events' ) );
			add_filter( 'cron_schedules', array( __CLASS__, 'add_cron_schedules' ) );
			add_action( self::CRON_REFRESH_HOOK, array( __CLASS__, 'refresh_rates' ) );
			add_action( self::CRON_SYNC_HOOK, array( __CLASS__, 'sync_all_products' ) );

			if ( is_admin() ) {
				add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
				add_action( 'admin_init', array( $this, 'register_settings' ) );
				add_action( 'add_meta_boxes_product', array( $this, 'register_product_metabox' ) );
				add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_metabox' ), 20 );
				add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'plugin_action_links' ) );
				add_action( 'admin_notices', array( $this, 'admin_notices' ) );
			}
		}

		public static function activate() {
			self::schedule_events();
			self::refresh_rates();
		}

		public static function deactivate() {
			wp_clear_scheduled_hook( self::CRON_REFRESH_HOOK );
			wp_clear_scheduled_hook( self::CRON_SYNC_HOOK );
		}

		public static function add_cron_schedules( $schedules ) {
			$schedules['brs_every_minute'] = array(
				'interval' => 60,
				'display'  => __( 'Every Minute', 'brs-wc-currency-sync' ),
			);

			$schedules['brs_every_six_hours'] = array(
				'interval' => 6 * HOUR_IN_SECONDS,
				'display'  => __( 'Every Six Hours', 'brs-wc-currency-sync' ),
			);

			return $schedules;
		}

		public function maybe_schedule_events() {
			if ( ! self::is_woocommerce_ready() ) {
				return;
			}

			self::schedule_events();
		}

		private static function schedule_events() {
			if ( ! wp_next_scheduled( self::CRON_REFRESH_HOOK ) ) {
				wp_schedule_event( time() + 60, 'brs_every_minute', self::CRON_REFRESH_HOOK );
			}

			if ( ! wp_next_scheduled( self::CRON_SYNC_HOOK ) ) {
				wp_schedule_event( time() + 6 * HOUR_IN_SECONDS, 'brs_every_six_hours', self::CRON_SYNC_HOOK );
			}
		}

		private static function is_woocommerce_ready() {
			return function_exists( 'wc_get_product' ) && class_exists( 'WooCommerce' );
		}

		private static function default_settings() {
			return array(
				'api_key'          => '',
				'source_currency'   => self::DEFAULT_SOURCE_CURRENCY,
			);
		}

		public static function get_settings() {
			$settings = get_option( self::OPTION_SETTINGS, array() );
			return wp_parse_args( is_array( $settings ) ? $settings : array(), self::default_settings() );
		}

		public static function get_source_currency() {
			$settings = self::get_settings();
			$currency = isset( $settings['source_currency'] ) ? strtoupper( preg_replace( '/[^A-Z0-9]/', '', (string) $settings['source_currency'] ) ) : self::DEFAULT_SOURCE_CURRENCY;

			return $currency ? $currency : self::DEFAULT_SOURCE_CURRENCY;
		}

		public static function get_api_key() {
			$settings = self::get_settings();
			return isset( $settings['api_key'] ) ? trim( (string) $settings['api_key'] ) : '';
		}

		public function register_admin_menu() {
			add_submenu_page(
				'woocommerce',
				__( 'BRS Currency Sync', 'brs-wc-currency-sync' ),
				__( 'Currency Sync', 'brs-wc-currency-sync' ),
				'manage_woocommerce',
				'brs-wc-currency-sync',
				array( $this, 'render_settings_page' )
			);
		}

		public function register_settings() {
			register_setting(
				'brs_wcfx_settings_group',
				self::OPTION_SETTINGS,
				array( __CLASS__, 'sanitize_settings' )
			);
		}

		public static function sanitize_settings( $input ) {
			$defaults = self::default_settings();
			$input    = is_array( $input ) ? $input : array();

			$api_key = isset( $input['api_key'] ) ? sanitize_text_field( wp_unslash( $input['api_key'] ) ) : '';
			$currency = isset( $input['source_currency'] ) ? strtoupper( preg_replace( '/[^A-Z0-9]/', '', sanitize_text_field( wp_unslash( $input['source_currency'] ) ) ) ) : $defaults['source_currency'];

			if ( strlen( $currency ) < 2 ) {
				$currency = $defaults['source_currency'];
			}

			return array(
				'api_key'        => $api_key,
				'source_currency' => $currency,
			);
		}

		public function plugin_action_links( $links ) {
			$url = admin_url( 'admin.php?page=brs-wc-currency-sync' );
			array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'brs-wc-currency-sync' ) . '</a>' );
			return $links;
		}

		public function admin_notices() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				return;
			}

			if ( ! self::is_woocommerce_ready() ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'BRS WC Currency Sync needs WooCommerce to be active.', 'brs-wc-currency-sync' ) . '</p></div>';
				return;
			}

			$settings = self::get_settings();
			if ( empty( $settings['api_key'] ) ) {
				echo '<div class="notice notice-warning"><p>' . esc_html__( 'BRS WC Currency Sync is active, but no BRS API key is configured yet.', 'brs-wc-currency-sync' ) . '</p></div>';
			}

			$error = get_option( self::OPTION_LAST_ERROR, '' );
			if ( ! empty( $error ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
			}
		}

		public function render_settings_page() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'You do not have permission to access this page.', 'brs-wc-currency-sync' ) );
			}

			$settings      = self::get_settings();
			$rates         = get_option( self::OPTION_RATES, array() );
			$source_symbol = self::get_source_currency();
			$current_rate  = isset( $rates[ $source_symbol ]['price'] ) ? (float) $rates[ $source_symbol ]['price'] : 0;
			$last_fetch    = (int) get_option( self::OPTION_LAST_FETCH, 0 );
			$next_refresh  = wp_next_scheduled( self::CRON_REFRESH_HOOK );
			$next_sync     = wp_next_scheduled( self::CRON_SYNC_HOOK );
			?>
			<div class="wrap">
				<h1><?php echo esc_html__( 'BRS Currency Sync', 'brs-wc-currency-sync' ); ?></h1>
				<p><?php echo esc_html__( 'Use the source price fields on products, for example USD, and the plugin will keep the WooCommerce price in toman up to date.', 'brs-wc-currency-sync' ); ?></p>

				<div class="notice notice-info inline">
					<p>
						<strong><?php echo esc_html__( 'Current rate:', 'brs-wc-currency-sync' ); ?></strong>
						<?php echo esc_html( $current_rate > 0 ? self::format_price( $current_rate ) . ' toman per ' . $source_symbol : __( 'Not loaded yet', 'brs-wc-currency-sync' ) ); ?>
						<br />
						<strong><?php echo esc_html__( 'Last fetch:', 'brs-wc-currency-sync' ); ?></strong>
						<?php echo esc_html( $last_fetch ? self::format_datetime( $last_fetch ) : __( 'Never', 'brs-wc-currency-sync' ) ); ?>
						<br />
						<strong><?php echo esc_html__( 'Next rate refresh:', 'brs-wc-currency-sync' ); ?></strong>
						<?php echo esc_html( $next_refresh ? self::format_datetime( $next_refresh ) : __( 'Not scheduled', 'brs-wc-currency-sync' ) ); ?>
						<br />
						<strong><?php echo esc_html__( 'Next product sync:', 'brs-wc-currency-sync' ); ?></strong>
						<?php echo esc_html( $next_sync ? self::format_datetime( $next_sync ) : __( 'Not scheduled', 'brs-wc-currency-sync' ) ); ?>
					</p>
				</div>

				<form method="post" action="options.php">
					<?php settings_fields( 'brs_wcfx_settings_group' ); ?>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="brs_wcfx_api_key"><?php echo esc_html__( 'BRS API key', 'brs-wc-currency-sync' ); ?></label></th>
							<td>
								<input type="text" class="regular-text" id="brs_wcfx_api_key" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[api_key]" value="<?php echo esc_attr( $settings['api_key'] ); ?>" />
								<p class="description"><?php echo esc_html__( 'Get this key from the BRS API service page.', 'brs-wc-currency-sync' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="brs_wcfx_source_currency"><?php echo esc_html__( 'Source currency code', 'brs-wc-currency-sync' ); ?></label></th>
							<td>
								<input type="text" class="small-text" id="brs_wcfx_source_currency" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[source_currency]" value="<?php echo esc_attr( $settings['source_currency'] ); ?>" />
								<p class="description"><?php echo esc_html__( 'Default is USD. The plugin looks up this symbol in the BRS currency list and uses its toman rate.', 'brs-wc-currency-sync' ); ?></p>
							</td>
						</tr>
					</table>
					<?php submit_button( __( 'Save Settings', 'brs-wc-currency-sync' ) ); ?>
				</form>

				<hr />
				<h2><?php echo esc_html__( 'How it works', 'brs-wc-currency-sync' ); ?></h2>
				<p><?php echo esc_html__( 'Enter a base amount in the product metabox, for example 10 USD. The plugin will multiply it by the current rate and save the WooCommerce price in toman.', 'brs-wc-currency-sync' ); ?></p>
				<p><?php echo esc_html__( 'A minute-level cron job refreshes the exchange rate, and a six-hour sync job rechecks all auto-priced products as a safety net.', 'brs-wc-currency-sync' ); ?></p>
			</div>
			<?php
		}

		public function register_product_metabox() {
			add_meta_box(
				'brs_wcfx_product_box',
				__( 'Currency Price Sync', 'brs-wc-currency-sync' ),
				array( $this, 'render_product_metabox' ),
				'product',
				'side',
				'high'
			);
		}

		public function render_product_metabox( $post ) {
			wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );

			$enabled     = get_post_meta( $post->ID, self::META_ENABLED, true );
			$base_price  = get_post_meta( $post->ID, self::META_BASE_PRICE, true );
			$sale_price  = get_post_meta( $post->ID, self::META_BASE_SALE_PRICE, true );
			$currency    = self::get_source_currency();
			$rates       = get_option( self::OPTION_RATES, array() );
			$current_rate = isset( $rates[ $currency ]['price'] ) ? (float) $rates[ $currency ]['price'] : 0;
			$preview     = ( '' !== $base_price && $current_rate > 0 ) ? self::format_price( (float) $base_price * $current_rate ) : '';
			?>
			<p>
				<label>
					<input type="checkbox" name="brs_wcfx_enabled" value="yes" <?php checked( $enabled, 'yes' ); ?> />
					<?php echo esc_html__( 'Enable automatic pricing', 'brs-wc-currency-sync' ); ?>
				</label>
			</p>
			<p>
				<label for="brs_wcfx_base_price"><strong><?php echo esc_html( sprintf( __( 'Base price in %s', 'brs-wc-currency-sync' ), $currency ) ); ?></strong></label>
				<input type="number" step="0.01" min="0" class="widefat" id="brs_wcfx_base_price" name="brs_wcfx_base_price" value="<?php echo esc_attr( $base_price ); ?>" placeholder="10" />
			</p>
			<p>
				<label for="brs_wcfx_base_sale_price"><strong><?php echo esc_html( sprintf( __( 'Base sale price in %s', 'brs-wc-currency-sync' ), $currency ) ); ?></strong></label>
				<input type="number" step="0.01" min="0" class="widefat" id="brs_wcfx_base_sale_price" name="brs_wcfx_base_sale_price" value="<?php echo esc_attr( $sale_price ); ?>" placeholder="9" />
			</p>
			<p class="description">
				<?php echo esc_html__( 'If sale price is left empty, the sale price will be cleared when the product is synced.', 'brs-wc-currency-sync' ); ?>
			</p>
			<p class="description">
				<?php
				if ( $current_rate > 0 && '' !== $base_price ) {
					echo esc_html( sprintf( __( 'Preview: %s %s', 'brs-wc-currency-sync' ), $preview, 'toman' ) );
				} else {
					echo esc_html__( 'Save the product and refresh rates first to see the converted preview.', 'brs-wc-currency-sync' );
				}
				?>
			</p>
			<?php
		}

		public function save_product_metabox( $post_id ) {
			if ( self::$is_syncing ) {
				return;
			}

			if ( ! isset( $_POST[ self::NONCE_NAME ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION ) ) {
				return;
			}

			if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
				return;
			}

			if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
				return;
			}

			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				return;
			}

			$enabled = isset( $_POST['brs_wcfx_enabled'] ) ? 'yes' : 'no';
			$base_price = isset( $_POST['brs_wcfx_base_price'] ) ? self::normalize_amount( wp_unslash( $_POST['brs_wcfx_base_price'] ) ) : '';
			$base_sale  = isset( $_POST['brs_wcfx_base_sale_price'] ) ? self::normalize_amount( wp_unslash( $_POST['brs_wcfx_base_sale_price'] ) ) : '';

			update_post_meta( $post_id, self::META_ENABLED, $enabled );
			update_post_meta( $post_id, self::META_BASE_PRICE, $base_price );
			update_post_meta( $post_id, self::META_BASE_SALE_PRICE, $base_sale );

			if ( 'yes' === $enabled && '' !== $base_price ) {
				self::sync_product( $post_id, true );
			}
		}

		public static function refresh_rates() {
			$api_key = self::get_api_key();
			if ( '' === $api_key ) {
				self::set_last_error( __( 'BRS API key is missing.', 'brs-wc-currency-sync' ) );
				return new WP_Error( 'brs_wcfx_missing_api_key', __( 'BRS API key is missing.', 'brs-wc-currency-sync' ) );
			}

			$url      = add_query_arg( array( 'key' => $api_key ), 'https://Api.BrsApi.ir/Market/Gold_Currency.php' );
			$response = wp_remote_get(
				$url,
				array(
					'timeout' => 20,
					'headers' => array(
						'Accept' => 'application/json',
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				self::set_last_error( $response->get_error_message() );
				return $response;
			}

			$status_code = (int) wp_remote_retrieve_response_code( $response );
			$body        = trim( (string) wp_remote_retrieve_body( $response ) );
			$payload     = json_decode( $body, true );

			if ( 200 !== $status_code || ! is_array( $payload ) || empty( $payload['currency'] ) || ! is_array( $payload['currency'] ) ) {
				$error_message = __( 'Unable to read currency data from the BRS API response.', 'brs-wc-currency-sync' );
				self::set_last_error( $error_message );
				return new WP_Error( 'brs_wcfx_invalid_response', $error_message );
			}

			$previous_rates = get_option( self::OPTION_RATES, array() );
			$rates          = self::normalize_rates( $payload['currency'] );

			if ( empty( $rates ) ) {
				$error_message = __( 'No usable currency rates were found in the API response.', 'brs-wc-currency-sync' );
				self::set_last_error( $error_message );
				return new WP_Error( 'brs_wcfx_empty_rates', $error_message );
			}

			update_option( self::OPTION_RATES, $rates, false );
			update_option( self::OPTION_LAST_FETCH, time(), false );
			delete_option( self::OPTION_LAST_ERROR );

			$source_currency = self::get_source_currency();
			$old_rate        = self::extract_rate( $previous_rates, $source_currency );
			$new_rate        = self::extract_rate( $rates, $source_currency );

			if ( $new_rate > 0 && ( 0 === $old_rate || abs( $new_rate - $old_rate ) >= 0.01 ) ) {
				self::sync_all_products( $new_rate );
			}

			return $rates;
		}

		private static function normalize_rates( $items ) {
			$rates = array();
			foreach ( (array) $items as $item ) {
				if ( ! is_array( $item ) || empty( $item['symbol'] ) || ! isset( $item['price'] ) ) {
					continue;
				}

				$symbol = strtoupper( preg_replace( '/[^A-Z0-9]/', '', (string) $item['symbol'] ) );
				if ( '' === $symbol ) {
					continue;
				}

				$rates[ $symbol ] = array(
					'price'      => self::normalize_numeric( $item['price'] ),
					'unit'       => isset( $item['unit'] ) ? sanitize_text_field( (string) $item['unit'] ) : '',
					'name'       => isset( $item['name'] ) ? sanitize_text_field( (string) $item['name'] ) : '',
					'name_en'    => isset( $item['name_en'] ) ? sanitize_text_field( (string) $item['name_en'] ) : '',
					'time_unix'  => isset( $item['time_unix'] ) ? absint( $item['time_unix'] ) : 0,
					'updated_at' => time(),
				);
			}

			return $rates;
		}

		private static function extract_rate( $rates, $symbol ) {
			$symbol = strtoupper( preg_replace( '/[^A-Z0-9]/', '', (string) $symbol ) );
			if ( '' === $symbol || empty( $rates[ $symbol ]['price'] ) ) {
				return 0.0;
			}

			return (float) $rates[ $symbol ]['price'];
		}

		public static function sync_all_products( $rate = null ) {
			if ( ! self::is_woocommerce_ready() ) {
				return;
			}

			$source_currency = self::get_source_currency();
			$current_rate    = is_numeric( $rate ) && $rate > 0 ? (float) $rate : self::extract_rate( get_option( self::OPTION_RATES, array() ), $source_currency );

			if ( $current_rate <= 0 ) {
				$refreshed = self::refresh_rates();
				if ( is_wp_error( $refreshed ) ) {
					return;
				}

				$current_rate = self::extract_rate( get_option( self::OPTION_RATES, array() ), $source_currency );
				if ( $current_rate <= 0 ) {
					return;
				}
			}

			$query = new WP_Query(
				array(
					'post_type'              => 'product',
					'post_status'            => 'any',
					'posts_per_page'         => -1,
					'fields'                 => 'ids',
					'meta_query'             => array(
						array(
							'key'   => self::META_ENABLED,
							'value' => 'yes',
						),
					),
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);

			if ( empty( $query->posts ) ) {
				return;
			}

			foreach ( $query->posts as $product_id ) {
				self::sync_product( (int) $product_id, false, $current_rate );
			}
		}

		public static function sync_product( $product_id, $refresh_rate = true, $forced_rate = null ) {
			if ( ! self::is_woocommerce_ready() ) {
				return false;
			}

			$enabled    = get_post_meta( $product_id, self::META_ENABLED, true );
			$base_price = self::normalize_numeric( get_post_meta( $product_id, self::META_BASE_PRICE, true ) );
			$base_sale  = self::normalize_numeric( get_post_meta( $product_id, self::META_BASE_SALE_PRICE, true ) );

			if ( 'yes' !== $enabled || $base_price <= 0 ) {
				return false;
			}

			$source_currency = self::get_source_currency();
			$rate           = is_numeric( $forced_rate ) && $forced_rate > 0 ? (float) $forced_rate : self::extract_rate( get_option( self::OPTION_RATES, array() ), $source_currency );

			if ( $rate <= 0 && $refresh_rate ) {
				$refreshed = self::refresh_rates();
				if ( ! is_wp_error( $refreshed ) ) {
					$rate = self::extract_rate( get_option( self::OPTION_RATES, array() ), $source_currency );
				}
			}

			if ( $rate <= 0 ) {
				return false;
			}

			$regular_price = self::convert_amount( $base_price, $rate );
			$sale_price    = $base_sale > 0 ? self::convert_amount( $base_sale, $rate ) : '';
			$active_price  = '' !== $sale_price ? $sale_price : $regular_price;
			$product       = wc_get_product( $product_id );

			if ( ! $product ) {
				return false;
			}

			self::$is_syncing = true;
			try {
				$product->set_regular_price( self::format_price( $regular_price ) );
				$product->set_sale_price( '' !== $sale_price ? self::format_price( $sale_price ) : '' );
				$product->set_price( self::format_price( $active_price ) );
				$product->save();
			} finally {
				self::$is_syncing = false;
			}

			update_post_meta( $product_id, self::META_LAST_RATE, $rate );
			update_post_meta( $product_id, self::META_LAST_SYNC, time() );
			update_post_meta( $product_id, self::META_LAST_CONVERTED, $active_price );

			return true;
		}

		private static function convert_amount( $amount, $rate ) {
			return round( (float) $amount * (float) $rate );
		}

		private static function normalize_numeric( $value ) {
			if ( is_int( $value ) || is_float( $value ) ) {
				return (float) $value;
			}

			$value = is_string( $value ) ? trim( $value ) : '';
			if ( '' === $value ) {
				return 0.0;
			}

			$value = str_replace( array( ',', ' ' ), '', $value );

			return (float) $value;
		}

		private static function normalize_amount( $value ) {
			$numeric = self::normalize_numeric( $value );
			return $numeric > 0 ? (string) $numeric : '';
		}

		private static function format_price( $value ) {
			if ( function_exists( 'wc_format_decimal' ) ) {
				return wc_format_decimal( $value, 0 );
			}

			return number_format_i18n( round( (float) $value ), 0 );
		}

		private static function format_datetime( $timestamp ) {
			return wp_date( 'Y-m-d H:i', (int) $timestamp );
		}

		private static function set_last_error( $message ) {
			update_option( self::OPTION_LAST_ERROR, sanitize_text_field( (string) $message ), false );
		}
	}
}

register_activation_hook( __FILE__, array( 'BRS_WC_Currency_Sync', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'BRS_WC_Currency_Sync', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		if ( function_exists( 'wc_get_product' ) && class_exists( 'WooCommerce' ) ) {
			BRS_WC_Currency_Sync::bootstrap();
		}
	}
);
