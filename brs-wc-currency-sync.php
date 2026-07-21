<?php
/**
 * Plugin Name: همگام‌ساز ارز و طلا
 * Plugin URI: https://arvinlp.ir/
 * Description: بروزرسانی خودکار نرخ ارز و طلا و همگام‌سازی قیمت محصولات ووکامرس.
 * Version: 1.1.0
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
		const VERSION                = '1.1.0';
		const OPTION_SETTINGS         = 'brs_wcfx_settings';
		const OPTION_MARKET_DATA      = 'brs_wcfx_market_data';
		const OPTION_RATES            = 'brs_wcfx_rates';
		const OPTION_LAST_FETCH       = 'brs_wcfx_last_fetch';
		const OPTION_LAST_SYNC        = 'brs_wcfx_last_sync';
		const OPTION_LAST_ERROR       = 'brs_wcfx_last_error';
		const OPTION_ADMIN_NOTICE     = 'brs_wcfx_admin_notice';
		const CRON_REFRESH_HOOK       = 'brs_wcfx_refresh_rates';
		const CRON_SYNC_HOOK          = 'brs_wcfx_sync_products';
		const META_ENABLED            = '_brs_wcfx_enabled';
		const META_PRICING_MODE       = '_brs_wcfx_pricing_mode';
		const META_SOURCE_AMOUNT      = '_brs_wcfx_source_amount';
		const META_SOURCE_SALE_AMOUNT = '_brs_wcfx_source_sale_amount';
		const META_GOLD_WEIGHT        = '_brs_wcfx_gold_weight';
		const META_GOLD_SYMBOL        = '_brs_wcfx_gold_symbol';
		const META_GOLD_WORK_PER_G    = '_brs_wcfx_gold_work_per_g';
		const META_GOLD_FIXED_WORK    = '_brs_wcfx_gold_fixed_work';
		const META_GOLD_EXTRA_FEE     = '_brs_wcfx_gold_extra_fee';
		const META_MANUAL_PRICE       = '_brs_wcfx_manual_price';
		const META_MANUAL_SALE_PRICE  = '_brs_wcfx_manual_sale_price';
		const META_LAST_RATE          = '_brs_wcfx_last_rate';
		const META_LAST_SYNC          = '_brs_wcfx_last_sync';
		const META_LAST_CONVERTED     = '_brs_wcfx_last_converted';
		const NONCE_ACTION            = 'brs_wcfx_save_product';
		const NONCE_NAME              = 'brs_wcfx_nonce';
		const DEFAULT_SOURCE_CURRENCY = 'USD';
		const DEFAULT_GOLD_SYMBOL     = 'IR_GOLD_18K';
		const DEFAULT_CAPABILITY      = 'manage_woocommerce';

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
			add_action( 'admin_post_brs_wcfx_run_action', array( $this, 'handle_admin_action' ) );
			add_action( 'update_option_' . self::OPTION_SETTINGS, array( __CLASS__, 'reschedule_events' ), 10, 3 );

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
			$settings = self::get_settings();

			if ( 'yes' === self::get_setting_value( $settings, 'enable_rate_refresh', 'yes' ) ) {
				$minutes = max( 1, absint( self::get_setting_value( $settings, 'rate_refresh_minutes', 1 ) ) );
				$schedules['brs_wcfx_rate_refresh'] = array(
					'interval' => $minutes * MINUTE_IN_SECONDS,
					'display'  => sprintf( __( 'هر %d دقیقه', 'brs-wc-currency-sync' ), $minutes ),
				);
			}

			if ( 'yes' === self::get_setting_value( $settings, 'enable_product_sync', 'yes' ) ) {
				$hours = max( 1, absint( self::get_setting_value( $settings, 'product_sync_hours', 6 ) ) );
				$schedules['brs_wcfx_product_sync'] = array(
					'interval' => $hours * HOUR_IN_SECONDS,
					'display'  => sprintf( __( 'هر %d ساعت', 'brs-wc-currency-sync' ), $hours ),
				);
			}

			return $schedules;
		}

		public function maybe_schedule_events() {
			if ( ! self::is_woocommerce_ready() ) {
				return;
			}

			self::schedule_events();
		}

		private static function schedule_events() {
			$settings = self::get_settings();

			if ( 'yes' === self::get_setting_value( $settings, 'enable_rate_refresh', 'yes' ) ) {
				$minutes = max( 1, absint( self::get_setting_value( $settings, 'rate_refresh_minutes', 1 ) ) );
				if ( ! wp_next_scheduled( self::CRON_REFRESH_HOOK ) ) {
					wp_schedule_event( time() + ( $minutes * MINUTE_IN_SECONDS ), 'brs_wcfx_rate_refresh', self::CRON_REFRESH_HOOK );
				}
			} else {
				wp_clear_scheduled_hook( self::CRON_REFRESH_HOOK );
			}

			if ( 'yes' === self::get_setting_value( $settings, 'enable_product_sync', 'yes' ) ) {
				$hours = max( 1, absint( self::get_setting_value( $settings, 'product_sync_hours', 6 ) ) );
				if ( ! wp_next_scheduled( self::CRON_SYNC_HOOK ) ) {
					wp_schedule_event( time() + ( $hours * HOUR_IN_SECONDS ), 'brs_wcfx_product_sync', self::CRON_SYNC_HOOK );
				}
			} else {
				wp_clear_scheduled_hook( self::CRON_SYNC_HOOK );
			}
		}

		private static function is_woocommerce_ready() {
			return function_exists( 'wc_get_product' ) && class_exists( 'WooCommerce' );
		}

		private static function default_settings() {
			return array(
				'api_key'                     => '',
				'source_currency'             => self::DEFAULT_SOURCE_CURRENCY,
				'gold_symbol'                 => self::DEFAULT_GOLD_SYMBOL,
				'admin_capability'            => self::DEFAULT_CAPABILITY,
				'enable_rate_refresh'         => 'yes',
				'rate_refresh_minutes'        => 1,
				'enable_product_sync'         => 'yes',
				'product_sync_hours'          => 6,
				'sync_on_rate_change'         => 'yes',
				'sync_change_threshold_percent' => 0,
				'sync_on_product_save'        => 'yes',
				'default_pricing_mode'        => 'currency',
				'default_gold_work_per_g'     => 0,
				'default_gold_fixed_work'     => 0,
				'default_gold_extra_fee'      => 0,
			);
		}

		public static function get_settings() {
			$settings = get_option( self::OPTION_SETTINGS, array() );
			return wp_parse_args( is_array( $settings ) ? $settings : array(), self::default_settings() );
		}

		public static function get_setting_value( $settings, $key, $default = '' ) {
			return isset( $settings[ $key ] ) ? $settings[ $key ] : $default;
		}

		public static function get_source_currency() {
			$settings = self::get_settings();
			$currency = isset( $settings['source_currency'] ) ? strtoupper( preg_replace( '/[^A-Z0-9]/', '', (string) $settings['source_currency'] ) ) : self::DEFAULT_SOURCE_CURRENCY;

			return $currency ? $currency : self::DEFAULT_SOURCE_CURRENCY;
		}

		public static function get_gold_symbol() {
			$settings = self::get_settings();
			$symbol   = isset( $settings['gold_symbol'] ) ? strtoupper( preg_replace( '/[^A-Z0-9_]/', '', (string) $settings['gold_symbol'] ) ) : self::DEFAULT_GOLD_SYMBOL;

			return $symbol ? $symbol : self::DEFAULT_GOLD_SYMBOL;
		}

		public static function get_api_key() {
			$settings = self::get_settings();
			return isset( $settings['api_key'] ) ? trim( (string) $settings['api_key'] ) : '';
		}

		public static function allowed_admin_capabilities() {
			return array(
				'manage_woocommerce' => __( 'مدیریت ووکامرس', 'brs-wc-currency-sync' ),
				'manage_options'     => __( 'مدیریت سایت', 'brs-wc-currency-sync' ),
				'edit_products'      => __( 'ویرایش محصولات', 'brs-wc-currency-sync' ),
				'publish_products'   => __( 'انتشار محصولات', 'brs-wc-currency-sync' ),
			);
		}

		public static function get_admin_capability() {
			$settings   = self::get_settings();
			$capability = isset( $settings['admin_capability'] ) ? sanitize_key( (string) $settings['admin_capability'] ) : self::DEFAULT_CAPABILITY;
			$allowed    = self::allowed_admin_capabilities();

			return isset( $allowed[ $capability ] ) ? $capability : self::DEFAULT_CAPABILITY;
		}

		public static function get_managed_pricing_modes() {
			return array(
				'currency' => __( 'ارزی', 'brs-wc-currency-sync' ),
				'gold'     => __( 'طلا', 'brs-wc-currency-sync' ),
				'manual'   => __( 'دستی', 'brs-wc-currency-sync' ),
			);
		}

		public static function get_gold_symbol_options() {
			return array(
				'IR_GOLD_18K'   => __( 'طلای ۱۸ عیار', 'brs-wc-currency-sync' ),
				'IR_GOLD_24K'   => __( 'طلای ۲۴ عیار', 'brs-wc-currency-sync' ),
				'IR_GOLD_MELTED' => __( 'طلای آب‌شده', 'brs-wc-currency-sync' ),
				'XAUUSD'        => __( 'انس طلا', 'brs-wc-currency-sync' ),
			);
		}

		public static function get_default_pricing_mode() {
			$settings = self::get_settings();
			$mode     = isset( $settings['default_pricing_mode'] ) ? sanitize_key( (string) $settings['default_pricing_mode'] ) : 'currency';
			$modes    = self::get_managed_pricing_modes();

			return isset( $modes[ $mode ] ) ? $mode : 'currency';
		}

		public static function get_rate_refresh_minutes() {
			$settings = self::get_settings();
			return max( 1, absint( self::get_setting_value( $settings, 'rate_refresh_minutes', 1 ) ) );
		}

		public static function get_product_sync_hours() {
			$settings = self::get_settings();
			return max( 1, absint( self::get_setting_value( $settings, 'product_sync_hours', 6 ) ) );
		}

		public static function get_rate_change_threshold_percent() {
			$settings = self::get_settings();
			return max( 0, (float) self::get_setting_value( $settings, 'sync_change_threshold_percent', 0 ) );
		}

		public static function is_rate_refresh_enabled() {
			$settings = self::get_settings();
			return 'yes' === self::get_setting_value( $settings, 'enable_rate_refresh', 'yes' );
		}

		public static function is_product_sync_enabled() {
			$settings = self::get_settings();
			return 'yes' === self::get_setting_value( $settings, 'enable_product_sync', 'yes' );
		}

		public static function is_sync_on_rate_change_enabled() {
			$settings = self::get_settings();
			return 'yes' === self::get_setting_value( $settings, 'sync_on_rate_change', 'yes' );
		}

		public static function is_sync_on_product_save_enabled() {
			$settings = self::get_settings();
			return 'yes' === self::get_setting_value( $settings, 'sync_on_product_save', 'yes' );
		}

		public static function get_market_data() {
			$data = get_option( self::OPTION_MARKET_DATA, array() );

			if ( ! is_array( $data ) || empty( $data ) ) {
				$legacy_rates = get_option( self::OPTION_RATES, array() );
				if ( is_array( $legacy_rates ) && ! empty( $legacy_rates ) ) {
					$data = array(
						'currency'   => $legacy_rates,
						'gold'       => array(),
						'cryptocurrency' => array(),
						'hashes'     => array(),
						'fetched_at' => (int) get_option( self::OPTION_LAST_FETCH, 0 ),
					);
				}
			}

			return is_array( $data ) ? $data : array();
		}

		public static function get_market_rate( $group, $symbol ) {
			$data  = self::get_market_data();
			$group  = sanitize_key( (string) $group );
			$symbol = strtoupper( preg_replace( '/[^A-Z0-9_]/', '', (string) $symbol ) );

			if ( '' === $group || '' === $symbol || empty( $data[ $group ] ) || ! is_array( $data[ $group ] ) ) {
				return 0.0;
			}

			return self::extract_rate( $data[ $group ], $symbol );
		}

		public static function get_market_group_hash( $group ) {
			$data  = self::get_market_data();
			$group = sanitize_key( (string) $group );

			if ( empty( $data[ $group ] ) || ! is_array( $data[ $group ] ) ) {
				return '';
			}

			return md5( wp_json_encode( $data[ $group ] ) );
		}

		public static function reschedule_events( $old_value = null, $value = null, $option = null ) {
			self::schedule_events();
		}

		public static function get_product_mode( $product_id ) {
			$mode = get_post_meta( $product_id, self::META_PRICING_MODE, true );
			$mode = sanitize_key( (string) $mode );

			$modes = self::get_managed_pricing_modes();
			if ( isset( $modes[ $mode ] ) ) {
				return $mode;
			}

			return self::get_default_pricing_mode();
		}

		public static function has_products_in_mode( $mode ) {
			$mode = sanitize_key( (string) $mode );
			$modes = self::get_managed_pricing_modes();
			if ( ! isset( $modes[ $mode ] ) ) {
				return false;
			}

			$query = new WP_Query(
				array(
					'post_type'              => 'product',
					'post_status'            => 'any',
					'posts_per_page'         => 1,
					'fields'                 => 'ids',
					'meta_query'             => array(
						array(
							'key'   => self::META_ENABLED,
							'value' => 'yes',
						),
						array(
							'key'   => self::META_PRICING_MODE,
							'value' => $mode,
						),
					),
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);

			return ! empty( $query->posts );
		}

		public function register_admin_menu() {
			add_submenu_page(
				'woocommerce',
				__( 'همگام‌ساز ارز و طلا', 'brs-wc-currency-sync' ),
				__( 'همگام‌ساز ارز و طلا', 'brs-wc-currency-sync' ),
				self::get_admin_capability(),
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

			$api_key     = isset( $input['api_key'] ) ? sanitize_text_field( wp_unslash( $input['api_key'] ) ) : '';
			$currency    = isset( $input['source_currency'] ) ? strtoupper( preg_replace( '/[^A-Z0-9]/', '', sanitize_text_field( wp_unslash( $input['source_currency'] ) ) ) ) : $defaults['source_currency'];
			$gold_symbol = isset( $input['gold_symbol'] ) ? strtoupper( preg_replace( '/[^A-Z0-9_]/', '', sanitize_text_field( wp_unslash( $input['gold_symbol'] ) ) ) ) : $defaults['gold_symbol'];
			$capability  = isset( $input['admin_capability'] ) ? sanitize_key( wp_unslash( $input['admin_capability'] ) ) : $defaults['admin_capability'];
			$modes       = self::get_managed_pricing_modes();
			$symbols     = self::get_gold_symbol_options();

			if ( strlen( $currency ) < 2 ) {
				$currency = $defaults['source_currency'];
			}

			if ( ! isset( $symbols[ $gold_symbol ] ) ) {
				$gold_symbol = $defaults['gold_symbol'];
			}

			if ( ! isset( self::allowed_admin_capabilities()[ $capability ] ) ) {
				$capability = $defaults['admin_capability'];
			}

			$pricing_mode = isset( $input['default_pricing_mode'] ) ? sanitize_key( wp_unslash( $input['default_pricing_mode'] ) ) : $defaults['default_pricing_mode'];
			if ( ! isset( $modes[ $pricing_mode ] ) ) {
				$pricing_mode = $defaults['default_pricing_mode'];
			}

			return array(
				'api_key'                      => $api_key,
				'source_currency'              => $currency,
				'gold_symbol'                  => $gold_symbol,
				'admin_capability'             => $capability,
				'enable_rate_refresh'          => isset( $input['enable_rate_refresh'] ) ? 'yes' : 'no',
				'rate_refresh_minutes'         => max( 1, absint( isset( $input['rate_refresh_minutes'] ) ? $input['rate_refresh_minutes'] : $defaults['rate_refresh_minutes'] ) ),
				'enable_product_sync'          => isset( $input['enable_product_sync'] ) ? 'yes' : 'no',
				'product_sync_hours'           => max( 1, absint( isset( $input['product_sync_hours'] ) ? $input['product_sync_hours'] : $defaults['product_sync_hours'] ) ),
				'sync_on_rate_change'          => isset( $input['sync_on_rate_change'] ) ? 'yes' : 'no',
				'sync_change_threshold_percent' => max( 0, (float) ( isset( $input['sync_change_threshold_percent'] ) ? str_replace( ',', '.', sanitize_text_field( wp_unslash( $input['sync_change_threshold_percent'] ) ) ) : $defaults['sync_change_threshold_percent'] ) ),
				'sync_on_product_save'         => isset( $input['sync_on_product_save'] ) ? 'yes' : 'no',
				'default_pricing_mode'         => $pricing_mode,
				'default_gold_work_per_g'      => self::normalize_numeric( isset( $input['default_gold_work_per_g'] ) ? wp_unslash( $input['default_gold_work_per_g'] ) : $defaults['default_gold_work_per_g'] ),
				'default_gold_fixed_work'      => self::normalize_numeric( isset( $input['default_gold_fixed_work'] ) ? wp_unslash( $input['default_gold_fixed_work'] ) : $defaults['default_gold_fixed_work'] ),
				'default_gold_extra_fee'       => self::normalize_numeric( isset( $input['default_gold_extra_fee'] ) ? wp_unslash( $input['default_gold_extra_fee'] ) : $defaults['default_gold_extra_fee'] ),
			);
		}

		public function plugin_action_links( $links ) {
			$url = admin_url( 'admin.php?page=brs-wc-currency-sync' );
			array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'تنظیمات فارسی', 'brs-wc-currency-sync' ) . '</a>' );
			return $links;
		}

		public function admin_notices() {
			if ( ! current_user_can( self::get_admin_capability() ) ) {
				return;
			}

			if ( ! self::is_woocommerce_ready() ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'افزونه همگام‌ساز ارز و طلا برای اجرا به ووکامرس نیاز دارد.', 'brs-wc-currency-sync' ) . '</p></div>';
				return;
			}

			$settings = self::get_settings();
			if ( empty( $settings['api_key'] ) ) {
				echo '<div class="notice notice-warning"><p>' . esc_html__( 'کلید API وب‌سرویس BRS هنوز ثبت نشده است.', 'brs-wc-currency-sync' ) . '</p></div>';
			}

			$error = get_option( self::OPTION_LAST_ERROR, '' );
			if ( ! empty( $error ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
			}

			$notice = get_option( self::OPTION_ADMIN_NOTICE, array() );
			if ( is_array( $notice ) && ! empty( $notice['message'] ) ) {
				delete_option( self::OPTION_ADMIN_NOTICE );
				$type = isset( $notice['type'] ) && 'error' === $notice['type'] ? 'notice-error' : 'notice-success';
				echo '<div class="notice ' . esc_attr( $type ) . '"><p>' . esc_html( $notice['message'] ) . '</p></div>';
			}
		}

		public function handle_admin_action() {
			if ( ! current_user_can( self::get_admin_capability() ) ) {
				wp_die( esc_html__( 'شما اجازه دسترسی به این بخش را ندارید.', 'brs-wc-currency-sync' ) );
			}

			check_admin_referer( 'brs_wcfx_run_action', 'brs_wcfx_nonce' );

			$action = isset( $_POST['brs_wcfx_action'] ) ? sanitize_key( wp_unslash( $_POST['brs_wcfx_action'] ) ) : '';
			$message = '';
			$type    = 'success';

			if ( 'refresh_rates' === $action ) {
				$result = self::refresh_rates();
				if ( is_wp_error( $result ) ) {
					$message = $result->get_error_message();
					$type    = 'error';
				} else {
					$message = __( 'نرخ‌ها با موفقیت از BRS دریافت شدند.', 'brs-wc-currency-sync' );
				}
			} elseif ( 'sync_products' === $action ) {
				$count   = self::sync_all_products();
				$message = sprintf( __( 'بروزرسانی محصولات انجام شد. تعداد محصولات همگام‌شده: %d', 'brs-wc-currency-sync' ), (int) $count );
			} elseif ( 'refresh_and_sync' === $action ) {
				$result = self::refresh_rates( false );
				if ( is_wp_error( $result ) ) {
					$message = $result->get_error_message();
					$type    = 'error';
				} else {
					$count   = self::sync_all_products();
					$message = sprintf( __( 'نرخ‌ها بروزرسانی شد و %d محصول همگام شد.', 'brs-wc-currency-sync' ), (int) $count );
				}
			} else {
				$message = __( 'عملیات نامعتبر است.', 'brs-wc-currency-sync' );
				$type    = 'error';
			}

			update_option(
				self::OPTION_ADMIN_NOTICE,
				array(
					'type'    => $type,
					'message' => $message,
				),
				false
			);

			wp_safe_redirect( admin_url( 'admin.php?page=brs-wc-currency-sync' ) );
			exit;
		}

		public function render_settings_page() {
			if ( ! current_user_can( self::get_admin_capability() ) ) {
				wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'brs-wc-currency-sync' ) );
			}

			$settings      = self::get_settings();
			$market_data    = self::get_market_data();
			$source_symbol = self::get_source_currency();
			$gold_symbol   = self::get_gold_symbol();
			$current_rate  = self::get_market_rate( 'currency', $source_symbol );
			$current_gold  = self::get_market_rate( 'gold', $gold_symbol );
			$last_fetch    = (int) get_option( self::OPTION_LAST_FETCH, 0 );
			$next_refresh  = wp_next_scheduled( self::CRON_REFRESH_HOOK );
			$next_sync     = wp_next_scheduled( self::CRON_SYNC_HOOK );
			$last_sync     = (int) get_option( self::OPTION_LAST_SYNC, 0 );
			$counts        = $this->count_managed_products();
			?>
			<div class="wrap">
				<h1><?php echo esc_html__( 'داشبورد همگام‌ساز ارز و طلا', 'brs-wc-currency-sync' ); ?></h1>
				<p><?php echo esc_html__( 'از اینجا می‌توانید زمان بروزرسانی، نوع بروزرسانی، سطح دسترسی پنل و فرمول قیمت‌گذاری ارز یا طلا را مدیریت کنید.', 'brs-wc-currency-sync' ); ?></p>

				<div class="notice notice-info inline">
					<p>
						<strong><?php echo esc_html__( 'نرخ ارز فعلی:', 'brs-wc-currency-sync' ); ?></strong>
						<?php echo esc_html( $current_rate > 0 ? self::format_price( $current_rate ) . ' تومان برای ' . $source_symbol : __( 'هنوز بارگذاری نشده', 'brs-wc-currency-sync' ) ); ?>
						<br />
						<strong><?php echo esc_html__( 'نرخ طلا فعلی:', 'brs-wc-currency-sync' ); ?></strong>
						<?php echo esc_html( $current_gold > 0 ? self::format_price( $current_gold ) . ' تومان برای ' . $gold_symbol : __( 'هنوز بارگذاری نشده', 'brs-wc-currency-sync' ) ); ?>
						<br />
						<strong><?php echo esc_html__( 'آخرین دریافت نرخ:', 'brs-wc-currency-sync' ); ?></strong>
						<?php echo esc_html( $last_fetch ? self::format_datetime( $last_fetch ) : __( 'هنوز دریافت نشده', 'brs-wc-currency-sync' ) ); ?>
						<br />
						<strong><?php echo esc_html__( 'بروزرسانی بعدی نرخ:', 'brs-wc-currency-sync' ); ?></strong>
						<?php echo esc_html( $next_refresh ? self::format_datetime( $next_refresh ) : __( 'زمان‌بندی نشده', 'brs-wc-currency-sync' ) ); ?>
						<br />
						<strong><?php echo esc_html__( 'بروزرسانی بعدی محصولات:', 'brs-wc-currency-sync' ); ?></strong>
						<?php echo esc_html( $next_sync ? self::format_datetime( $next_sync ) : __( 'زمان‌بندی نشده', 'brs-wc-currency-sync' ) ); ?>
						<br />
						<strong><?php echo esc_html__( 'آخرین بروزرسانی موفق محصولات:', 'brs-wc-currency-sync' ); ?></strong>
						<?php echo esc_html( $last_sync ? self::format_datetime( $last_sync ) : __( 'هنوز انجام نشده', 'brs-wc-currency-sync' ) ); ?>
					</p>
				</div>

				<div class="notice notice-success inline">
					<p>
						<strong><?php echo esc_html__( 'محصولات فعال:', 'brs-wc-currency-sync' ); ?></strong> <?php echo esc_html( (string) $counts['total'] ); ?>
						&nbsp;|&nbsp;
						<strong><?php echo esc_html__( 'ارزی:', 'brs-wc-currency-sync' ); ?></strong> <?php echo esc_html( (string) $counts['currency'] ); ?>
						&nbsp;|&nbsp;
						<strong><?php echo esc_html__( 'طلا:', 'brs-wc-currency-sync' ); ?></strong> <?php echo esc_html( (string) $counts['gold'] ); ?>
						&nbsp;|&nbsp;
						<strong><?php echo esc_html__( 'دستی:', 'brs-wc-currency-sync' ); ?></strong> <?php echo esc_html( (string) $counts['manual'] ); ?>
					</p>
				</div>

				<div style="margin:16px 0; display:flex; gap:12px; flex-wrap:wrap;">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'brs_wcfx_run_action', 'brs_wcfx_nonce' ); ?>
						<input type="hidden" name="action" value="brs_wcfx_run_action" />
						<input type="hidden" name="brs_wcfx_action" value="refresh_rates" />
						<?php submit_button( __( 'بروزرسانی نرخ‌ها', 'brs-wc-currency-sync' ), 'primary', 'submit', false ); ?>
					</form>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'brs_wcfx_run_action', 'brs_wcfx_nonce' ); ?>
						<input type="hidden" name="action" value="brs_wcfx_run_action" />
						<input type="hidden" name="brs_wcfx_action" value="sync_products" />
						<?php submit_button( __( 'بروزرسانی محصولات', 'brs-wc-currency-sync' ), 'secondary', 'submit', false ); ?>
					</form>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'brs_wcfx_run_action', 'brs_wcfx_nonce' ); ?>
						<input type="hidden" name="action" value="brs_wcfx_run_action" />
						<input type="hidden" name="brs_wcfx_action" value="refresh_and_sync" />
						<?php submit_button( __( 'نرخ و محصول باهم', 'brs-wc-currency-sync' ), 'secondary', 'submit', false ); ?>
					</form>
				</div>

				<form method="post" action="options.php">
					<?php settings_fields( 'brs_wcfx_settings_group' ); ?>
					<h2><?php echo esc_html__( 'اتصال و منابع نرخ', 'brs-wc-currency-sync' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="brs_wcfx_api_key"><?php echo esc_html__( 'کلید API BRS', 'brs-wc-currency-sync' ); ?></label></th>
							<td>
								<input type="text" class="regular-text" id="brs_wcfx_api_key" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[api_key]" value="<?php echo esc_attr( $settings['api_key'] ); ?>" />
								<p class="description"><?php echo esc_html__( 'کلید سرویس را از صفحه وب‌سرویس BRS وارد کنید.', 'brs-wc-currency-sync' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="brs_wcfx_source_currency"><?php echo esc_html__( 'ارز پایه', 'brs-wc-currency-sync' ); ?></label></th>
							<td>
								<input type="text" class="small-text" id="brs_wcfx_source_currency" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[source_currency]" value="<?php echo esc_attr( $settings['source_currency'] ); ?>" />
								<p class="description"><?php echo esc_html__( 'مثال: USD برای قیمت‌گذاری دلاری.', 'brs-wc-currency-sync' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="brs_wcfx_gold_symbol"><?php echo esc_html__( 'نماد طلای مرجع', 'brs-wc-currency-sync' ); ?></label></th>
							<td>
								<select id="brs_wcfx_gold_symbol" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[gold_symbol]">
									<?php foreach ( self::get_gold_symbol_options() as $symbol => $label ) : ?>
										<option value="<?php echo esc_attr( $symbol ); ?>" <?php selected( $settings['gold_symbol'], $symbol ); ?>><?php echo esc_html( $label . ' (' . $symbol . ')' ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php echo esc_html__( 'برای محاسبه قیمت طلا، به‌صورت پیش‌فرض طلای ۱۸ عیار استفاده می‌شود.', 'brs-wc-currency-sync' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="brs_wcfx_admin_capability"><?php echo esc_html__( 'سطح دسترسی پنل', 'brs-wc-currency-sync' ); ?></label></th>
							<td>
								<select id="brs_wcfx_admin_capability" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[admin_capability]">
									<?php foreach ( self::allowed_admin_capabilities() as $capability => $label ) : ?>
										<option value="<?php echo esc_attr( $capability ); ?>" <?php selected( $settings['admin_capability'], $capability ); ?>><?php echo esc_html( $label . ' (' . $capability . ')' ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php echo esc_html__( 'اگر بخواهید پنل برای نقش‌های بیشتری در دسترس باشد، اینجا سطح دسترسی را پایین‌تر انتخاب کنید.', 'brs-wc-currency-sync' ); ?></p>
							</td>
						</tr>
					</table>

					<h2><?php echo esc_html__( 'زمان‌بندی بروزرسانی', 'brs-wc-currency-sync' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php echo esc_html__( 'بروزرسانی خودکار نرخ‌ها', 'brs-wc-currency-sync' ); ?></th>
							<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[enable_rate_refresh]" value="yes" <?php checked( $settings['enable_rate_refresh'], 'yes' ); ?> /> <?php echo esc_html__( 'فعال باشد', 'brs-wc-currency-sync' ); ?></label></td>
						</tr>
						<tr>
							<th scope="row"><label for="brs_wcfx_rate_refresh_minutes"><?php echo esc_html__( 'فاصله بروزرسانی نرخ', 'brs-wc-currency-sync' ); ?></label></th>
							<td><input type="number" min="1" step="1" id="brs_wcfx_rate_refresh_minutes" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[rate_refresh_minutes]" value="<?php echo esc_attr( $settings['rate_refresh_minutes'] ); ?>" /> <span><?php echo esc_html__( 'دقیقه', 'brs-wc-currency-sync' ); ?></span></td>
						</tr>
						<tr>
							<th scope="row"><?php echo esc_html__( 'بروزرسانی خودکار محصولات', 'brs-wc-currency-sync' ); ?></th>
							<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[enable_product_sync]" value="yes" <?php checked( $settings['enable_product_sync'], 'yes' ); ?> /> <?php echo esc_html__( 'فعال باشد', 'brs-wc-currency-sync' ); ?></label></td>
						</tr>
						<tr>
							<th scope="row"><label for="brs_wcfx_product_sync_hours"><?php echo esc_html__( 'فاصله بروزرسانی محصولات', 'brs-wc-currency-sync' ); ?></label></th>
							<td><input type="number" min="1" step="1" id="brs_wcfx_product_sync_hours" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[product_sync_hours]" value="<?php echo esc_attr( $settings['product_sync_hours'] ); ?>" /> <span><?php echo esc_html__( 'ساعت', 'brs-wc-currency-sync' ); ?></span></td>
						</tr>
						<tr>
							<th scope="row"><?php echo esc_html__( 'همگام‌سازی هنگام تغییر نرخ', 'brs-wc-currency-sync' ); ?></th>
							<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[sync_on_rate_change]" value="yes" <?php checked( $settings['sync_on_rate_change'], 'yes' ); ?> /> <?php echo esc_html__( 'اگر نرخ عوض شد، محصولات هم بروزرسانی شوند', 'brs-wc-currency-sync' ); ?></label></td>
						</tr>
						<tr>
							<th scope="row"><label for="brs_wcfx_sync_change_threshold_percent"><?php echo esc_html__( 'آستانه تغییر نرخ', 'brs-wc-currency-sync' ); ?></label></th>
							<td><input type="number" min="0" step="0.01" id="brs_wcfx_sync_change_threshold_percent" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[sync_change_threshold_percent]" value="<?php echo esc_attr( $settings['sync_change_threshold_percent'] ); ?>" /> <span><?php echo esc_html__( 'درصد', 'brs-wc-currency-sync' ); ?></span></td>
						</tr>
						<tr>
							<th scope="row"><?php echo esc_html__( 'همگام‌سازی هنگام ذخیره محصول', 'brs-wc-currency-sync' ); ?></th>
							<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[sync_on_product_save]" value="yes" <?php checked( $settings['sync_on_product_save'], 'yes' ); ?> /> <?php echo esc_html__( 'فعال باشد', 'brs-wc-currency-sync' ); ?></label></td>
						</tr>
					</table>

					<h2><?php echo esc_html__( 'پیش‌فرض قیمت‌گذاری محصولات', 'brs-wc-currency-sync' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="brs_wcfx_default_pricing_mode"><?php echo esc_html__( 'حالت پیش‌فرض', 'brs-wc-currency-sync' ); ?></label></th>
							<td>
								<select id="brs_wcfx_default_pricing_mode" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[default_pricing_mode]">
									<?php foreach ( self::get_managed_pricing_modes() as $mode => $label ) : ?>
										<option value="<?php echo esc_attr( $mode ); ?>" <?php selected( $settings['default_pricing_mode'], $mode ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php echo esc_html__( 'این مقدار برای محصولات جدید به‌صورت پیش‌فرض استفاده می‌شود.', 'brs-wc-currency-sync' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="brs_wcfx_default_gold_work_per_g"><?php echo esc_html__( 'اجرت پیش‌فرض هر گرم', 'brs-wc-currency-sync' ); ?></label></th>
							<td><input type="number" min="0" step="0.01" id="brs_wcfx_default_gold_work_per_g" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[default_gold_work_per_g]" value="<?php echo esc_attr( $settings['default_gold_work_per_g'] ); ?>" /> <span><?php echo esc_html__( 'تومان', 'brs-wc-currency-sync' ); ?></span></td>
						</tr>
						<tr>
							<th scope="row"><label for="brs_wcfx_default_gold_fixed_work"><?php echo esc_html__( 'اجرت ثابت پیش‌فرض', 'brs-wc-currency-sync' ); ?></label></th>
							<td><input type="number" min="0" step="0.01" id="brs_wcfx_default_gold_fixed_work" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[default_gold_fixed_work]" value="<?php echo esc_attr( $settings['default_gold_fixed_work'] ); ?>" /> <span><?php echo esc_html__( 'تومان', 'brs-wc-currency-sync' ); ?></span></td>
						</tr>
						<tr>
							<th scope="row"><label for="brs_wcfx_default_gold_extra_fee"><?php echo esc_html__( 'هزینه اضافه پیش‌فرض', 'brs-wc-currency-sync' ); ?></label></th>
							<td><input type="number" min="0" step="0.01" id="brs_wcfx_default_gold_extra_fee" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[default_gold_extra_fee]" value="<?php echo esc_attr( $settings['default_gold_extra_fee'] ); ?>" /> <span><?php echo esc_html__( 'تومان', 'brs-wc-currency-sync' ); ?></span></td>
						</tr>
					</table>

					<?php submit_button( __( 'ذخیره تنظیمات', 'brs-wc-currency-sync' ) ); ?>
				</form>

				<h2><?php echo esc_html__( 'راهنمای سریع', 'brs-wc-currency-sync' ); ?></h2>
				<ol>
					<li><?php echo esc_html__( 'کلید API را وارد کنید.', 'brs-wc-currency-sync' ); ?></li>
					<li><?php echo esc_html__( 'اگر فروشگاه شما طلا دارد، نماد طلای مرجع را انتخاب کنید.', 'brs-wc-currency-sync' ); ?></li>
					<li><?php echo esc_html__( 'برای هر محصول حالت ارزی، طلا یا دستی را تعیین کنید.', 'brs-wc-currency-sync' ); ?></li>
					<li><?php echo esc_html__( 'اگر خواستید، بروزرسانی دستی یا خودکار را از همین صفحه اجرا کنید.', 'brs-wc-currency-sync' ); ?></li>
				</ol>
			</div>
			<?php
		}

		public function register_product_metabox() {
			add_meta_box(
				'brs_wcfx_product_box',
				__( 'محاسبه قیمت ارز و طلا', 'brs-wc-currency-sync' ),
				array( $this, 'render_product_metabox' ),
				'product',
				'side',
				'high'
			);
		}

		public function render_product_metabox( $post ) {
			wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );

			$settings          = self::get_settings();
			$enabled           = get_post_meta( $post->ID, self::META_ENABLED, true );
			$pricing_mode      = self::get_product_mode( $post->ID );
			$currency          = self::get_source_currency();
			$gold_symbol       = get_post_meta( $post->ID, self::META_GOLD_SYMBOL, true );
			$gold_symbol       = $gold_symbol ? $gold_symbol : self::get_gold_symbol();
			$currency_amount   = get_post_meta( $post->ID, self::META_SOURCE_AMOUNT, true );
			$currency_sale     = get_post_meta( $post->ID, self::META_SOURCE_SALE_AMOUNT, true );
			$gold_weight       = get_post_meta( $post->ID, self::META_GOLD_WEIGHT, true );
			$gold_work_per_g   = get_post_meta( $post->ID, self::META_GOLD_WORK_PER_G, true );
			$gold_fixed_work   = get_post_meta( $post->ID, self::META_GOLD_FIXED_WORK, true );
			$gold_extra_fee    = get_post_meta( $post->ID, self::META_GOLD_EXTRA_FEE, true );
			$manual_price      = get_post_meta( $post->ID, self::META_MANUAL_PRICE, true );
			$manual_sale_price = get_post_meta( $post->ID, self::META_MANUAL_SALE_PRICE, true );
			$currency_amount    = '' !== $currency_amount ? $currency_amount : '';
			$currency_sale      = '' !== $currency_sale ? $currency_sale : '';
			$gold_weight        = '' !== $gold_weight ? $gold_weight : '';
			$gold_work_per_g    = '' !== $gold_work_per_g ? $gold_work_per_g : self::get_setting_value( $settings, 'default_gold_work_per_g', 0 );
			$gold_fixed_work    = '' !== $gold_fixed_work ? $gold_fixed_work : self::get_setting_value( $settings, 'default_gold_fixed_work', 0 );
			$gold_extra_fee     = '' !== $gold_extra_fee ? $gold_extra_fee : self::get_setting_value( $settings, 'default_gold_extra_fee', 0 );
			$manual_price       = '' !== $manual_price ? $manual_price : '';
			$manual_sale_price  = '' !== $manual_sale_price ? $manual_sale_price : '';
			$currency_rate      = self::get_market_rate( 'currency', $currency );
			$gold_rate          = self::get_market_rate( 'gold', $gold_symbol );
			$preview            = '';

			if ( 'currency' === $pricing_mode && $currency_rate > 0 && '' !== $currency_amount ) {
				$preview = self::format_price( self::normalize_numeric( $currency_amount ) * $currency_rate );
			} elseif ( 'gold' === $pricing_mode && $gold_rate > 0 && '' !== $gold_weight ) {
				$weight = self::normalize_numeric( $gold_weight );
				$preview = self::format_price( ( $weight * $gold_rate ) + ( $weight * self::normalize_numeric( $gold_work_per_g ) ) + self::normalize_numeric( $gold_fixed_work ) + self::normalize_numeric( $gold_extra_fee ) );
			} elseif ( 'manual' === $pricing_mode && '' !== $manual_price ) {
				$preview = self::format_price( self::normalize_numeric( $manual_price ) );
			}
			?>
			<p>
				<label>
					<input type="checkbox" name="brs_wcfx_enabled" value="yes" <?php checked( $enabled, 'yes' ); ?> />
					<?php echo esc_html__( 'فعال‌سازی قیمت‌گذاری خودکار', 'brs-wc-currency-sync' ); ?>
				</label>
			</p>
			<p>
				<label for="brs_wcfx_pricing_mode"><strong><?php echo esc_html__( 'حالت قیمت‌گذاری', 'brs-wc-currency-sync' ); ?></strong></label>
				<select id="brs_wcfx_pricing_mode" name="brs_wcfx_pricing_mode" class="widefat">
					<?php foreach ( self::get_managed_pricing_modes() as $mode => $label ) : ?>
						<option value="<?php echo esc_attr( $mode ); ?>" <?php selected( $pricing_mode, $mode ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
			<div class="brs-wcfx-mode-section" data-mode="currency">
				<p>
					<label for="brs_wcfx_source_amount"><strong><?php echo esc_html( sprintf( __( 'مبلغ پایه به %s', 'brs-wc-currency-sync' ), $currency ) ); ?></strong></label>
					<input type="number" step="0.01" min="0" class="widefat" id="brs_wcfx_source_amount" name="brs_wcfx_source_amount" value="<?php echo esc_attr( $currency_amount ); ?>" placeholder="10" />
				</p>
				<p>
					<label for="brs_wcfx_source_sale_amount"><strong><?php echo esc_html( sprintf( __( 'مبلغ فروش به %s', 'brs-wc-currency-sync' ), $currency ) ); ?></strong></label>
					<input type="number" step="0.01" min="0" class="widefat" id="brs_wcfx_source_sale_amount" name="brs_wcfx_source_sale_amount" value="<?php echo esc_attr( $currency_sale ); ?>" placeholder="9" />
				</p>
				<p class="description"><?php echo esc_html__( 'این حالت برای محصولاتی است که قیمتشان را به دلار یا ارز دیگر وارد می‌کنید.', 'brs-wc-currency-sync' ); ?></p>
			</div>
			<div class="brs-wcfx-mode-section" data-mode="gold">
				<p>
					<label for="brs_wcfx_gold_weight"><strong><?php echo esc_html__( 'وزن طلا به گرم', 'brs-wc-currency-sync' ); ?></strong></label>
					<input type="number" step="0.01" min="0" class="widefat" id="brs_wcfx_gold_weight" name="brs_wcfx_gold_weight" value="<?php echo esc_attr( $gold_weight ); ?>" placeholder="5.5" />
				</p>
				<p>
					<label for="brs_wcfx_gold_symbol"><strong><?php echo esc_html__( 'نرخ مرجع طلا', 'brs-wc-currency-sync' ); ?></strong></label>
					<select id="brs_wcfx_gold_symbol" name="brs_wcfx_gold_symbol" class="widefat">
						<?php foreach ( self::get_gold_symbol_options() as $symbol => $label ) : ?>
							<option value="<?php echo esc_attr( $symbol ); ?>" <?php selected( $gold_symbol, $symbol ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<p>
					<label for="brs_wcfx_gold_work_per_g"><strong><?php echo esc_html__( 'اجرت هر گرم', 'brs-wc-currency-sync' ); ?></strong></label>
					<input type="number" step="0.01" min="0" class="widefat" id="brs_wcfx_gold_work_per_g" name="brs_wcfx_gold_work_per_g" value="<?php echo esc_attr( $gold_work_per_g ); ?>" placeholder="<?php echo esc_attr( self::get_setting_value( $settings, 'default_gold_work_per_g', 0 ) ); ?>" />
				</p>
				<p>
					<label for="brs_wcfx_gold_fixed_work"><strong><?php echo esc_html__( 'اجرت ثابت', 'brs-wc-currency-sync' ); ?></strong></label>
					<input type="number" step="0.01" min="0" class="widefat" id="brs_wcfx_gold_fixed_work" name="brs_wcfx_gold_fixed_work" value="<?php echo esc_attr( $gold_fixed_work ); ?>" placeholder="<?php echo esc_attr( self::get_setting_value( $settings, 'default_gold_fixed_work', 0 ) ); ?>" />
				</p>
				<p>
					<label for="brs_wcfx_gold_extra_fee"><strong><?php echo esc_html__( 'هزینه اضافه', 'brs-wc-currency-sync' ); ?></strong></label>
					<input type="number" step="0.01" min="0" class="widefat" id="brs_wcfx_gold_extra_fee" name="brs_wcfx_gold_extra_fee" value="<?php echo esc_attr( $gold_extra_fee ); ?>" placeholder="<?php echo esc_attr( self::get_setting_value( $settings, 'default_gold_extra_fee', 0 ) ); ?>" />
				</p>
				<p class="description"><?php echo esc_html__( 'فرمول این حالت: قیمت گرم طلا + اجرت هر گرم + اجرت ثابت + هزینه اضافه.', 'brs-wc-currency-sync' ); ?></p>
			</div>
			<div class="brs-wcfx-mode-section" data-mode="manual">
				<p>
					<label for="brs_wcfx_manual_price"><strong><?php echo esc_html__( 'قیمت دستی نهایی', 'brs-wc-currency-sync' ); ?></strong></label>
					<input type="number" step="0.01" min="0" class="widefat" id="brs_wcfx_manual_price" name="brs_wcfx_manual_price" value="<?php echo esc_attr( $manual_price ); ?>" placeholder="1000000" />
				</p>
				<p>
					<label for="brs_wcfx_manual_sale_price"><strong><?php echo esc_html__( 'قیمت فروش دستی', 'brs-wc-currency-sync' ); ?></strong></label>
					<input type="number" step="0.01" min="0" class="widefat" id="brs_wcfx_manual_sale_price" name="brs_wcfx_manual_sale_price" value="<?php echo esc_attr( $manual_sale_price ); ?>" placeholder="900000" />
				</p>
				<p class="description"><?php echo esc_html__( 'در این حالت افزونه فقط قیمت دستی را ذخیره می‌کند و دیگر بر اساس نرخ‌ها بازنویسی نمی‌شود.', 'brs-wc-currency-sync' ); ?></p>
			</div>
			<p class="description">
				<?php echo esc_html( $preview ? sprintf( __( 'پیش‌نمایش قیمت فعلی: %s تومان', 'brs-wc-currency-sync' ), $preview ) : __( 'برای دیدن پیش‌نمایش، نرخ باید در دسترس باشد و مقدار مورد نظر تکمیل شده باشد.', 'brs-wc-currency-sync' ) ); ?>
			</p>
			<style>
				#brs_wcfx_product_box .brs-wcfx-mode-section{margin-top:12px;padding-top:12px;border-top:1px solid #e5e5e5}
			</style>
			<script>
			(function () {
				const modeField = document.getElementById('brs_wcfx_pricing_mode');
				const sections = document.querySelectorAll('#brs_wcfx_product_box .brs-wcfx-mode-section');
				if (!modeField || !sections.length) {
					return;
				}
				const toggle = function () {
					sections.forEach(function (section) {
						section.style.display = section.dataset.mode === modeField.value ? 'block' : 'none';
					});
				};
				modeField.addEventListener('change', toggle);
				toggle();
			})();
			</script>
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

			$enabled           = isset( $_POST['brs_wcfx_enabled'] ) ? 'yes' : 'no';
			$pricing_mode      = isset( $_POST['brs_wcfx_pricing_mode'] ) ? sanitize_key( wp_unslash( $_POST['brs_wcfx_pricing_mode'] ) ) : self::get_default_pricing_mode();
			$modes             = self::get_managed_pricing_modes();
			$pricing_mode      = isset( $modes[ $pricing_mode ] ) ? $pricing_mode : self::get_default_pricing_mode();
			$source_amount     = isset( $_POST['brs_wcfx_source_amount'] ) ? self::normalize_amount( wp_unslash( $_POST['brs_wcfx_source_amount'] ) ) : '';
			$source_sale       = isset( $_POST['brs_wcfx_source_sale_amount'] ) ? self::normalize_amount( wp_unslash( $_POST['brs_wcfx_source_sale_amount'] ) ) : '';
			$gold_weight       = isset( $_POST['brs_wcfx_gold_weight'] ) ? self::normalize_amount( wp_unslash( $_POST['brs_wcfx_gold_weight'] ) ) : '';
			$gold_symbol       = isset( $_POST['brs_wcfx_gold_symbol'] ) ? strtoupper( preg_replace( '/[^A-Z0-9_]/', '', sanitize_text_field( wp_unslash( $_POST['brs_wcfx_gold_symbol'] ) ) ) ) : self::get_gold_symbol();
			$gold_symbols      = self::get_gold_symbol_options();
			$gold_symbol       = isset( $gold_symbols[ $gold_symbol ] ) ? $gold_symbol : self::get_gold_symbol();
			$gold_work_per_g   = isset( $_POST['brs_wcfx_gold_work_per_g'] ) ? self::normalize_amount( wp_unslash( $_POST['brs_wcfx_gold_work_per_g'] ) ) : '';
			$gold_fixed_work   = isset( $_POST['brs_wcfx_gold_fixed_work'] ) ? self::normalize_amount( wp_unslash( $_POST['brs_wcfx_gold_fixed_work'] ) ) : '';
			$gold_extra_fee    = isset( $_POST['brs_wcfx_gold_extra_fee'] ) ? self::normalize_amount( wp_unslash( $_POST['brs_wcfx_gold_extra_fee'] ) ) : '';
			$manual_price      = isset( $_POST['brs_wcfx_manual_price'] ) ? self::normalize_amount( wp_unslash( $_POST['brs_wcfx_manual_price'] ) ) : '';
			$manual_sale_price = isset( $_POST['brs_wcfx_manual_sale_price'] ) ? self::normalize_amount( wp_unslash( $_POST['brs_wcfx_manual_sale_price'] ) ) : '';

			update_post_meta( $post_id, self::META_ENABLED, $enabled );
			update_post_meta( $post_id, self::META_PRICING_MODE, $pricing_mode );
			update_post_meta( $post_id, self::META_SOURCE_AMOUNT, $source_amount );
			update_post_meta( $post_id, self::META_SOURCE_SALE_AMOUNT, $source_sale );
			update_post_meta( $post_id, self::META_GOLD_WEIGHT, $gold_weight );
			update_post_meta( $post_id, self::META_GOLD_SYMBOL, $gold_symbol );
			update_post_meta( $post_id, self::META_GOLD_WORK_PER_G, $gold_work_per_g );
			update_post_meta( $post_id, self::META_GOLD_FIXED_WORK, $gold_fixed_work );
			update_post_meta( $post_id, self::META_GOLD_EXTRA_FEE, $gold_extra_fee );
			update_post_meta( $post_id, self::META_MANUAL_PRICE, $manual_price );
			update_post_meta( $post_id, self::META_MANUAL_SALE_PRICE, $manual_sale_price );

			if ( 'yes' === $enabled && ( self::is_sync_on_product_save_enabled() || 'manual' === $pricing_mode ) ) {
				self::sync_product( $post_id, true );
			}
		}

		public static function refresh_rates( $auto_sync = true ) {
			$api_key = self::get_api_key();
			if ( '' === $api_key ) {
				self::set_last_error( __( 'کلید API BRS ثبت نشده است.', 'brs-wc-currency-sync' ) );
				return new WP_Error( 'brs_wcfx_missing_api_key', __( 'کلید API BRS ثبت نشده است.', 'brs-wc-currency-sync' ) );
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

			if ( 200 !== $status_code || ! is_array( $payload ) ) {
				$error_message = __( 'پاسخ وب‌سرویس BRS معتبر نیست.', 'brs-wc-currency-sync' );
				self::set_last_error( $error_message );
				return new WP_Error( 'brs_wcfx_invalid_response', $error_message );
			}

			$market_data = self::normalize_market_data( $payload );
			if ( empty( $market_data['currency'] ) && empty( $market_data['gold'] ) ) {
				$error_message = __( 'هیچ نرخ قابل استفاده‌ای در پاسخ API پیدا نشد.', 'brs-wc-currency-sync' );
				self::set_last_error( $error_message );
				return new WP_Error( 'brs_wcfx_empty_rates', $error_message );
			}

			$previous_data = self::get_market_data();
			$market_data['fetched_at'] = time();

			update_option( self::OPTION_MARKET_DATA, $market_data, false );
			update_option( self::OPTION_RATES, isset( $market_data['currency'] ) ? $market_data['currency'] : array(), false );
			update_option( self::OPTION_LAST_FETCH, time(), false );
			delete_option( self::OPTION_LAST_ERROR );

			$should_sync = false;
			$source_currency = self::get_source_currency();
			$gold_symbol     = self::get_gold_symbol();
			$threshold       = self::get_rate_change_threshold_percent();

			if ( $auto_sync && self::is_sync_on_rate_change_enabled() ) {
				if ( self::market_value_changed( $previous_data, $market_data, 'currency', $source_currency, $threshold ) ) {
					$should_sync = true;
				}

				if ( self::market_group_changed( $previous_data, $market_data, 'gold' ) ) {
					$should_sync = true;
				}
			}

			if ( $should_sync ) {
				self::sync_all_products();
			}

			return $market_data;
		}

		private static function normalize_market_data( $payload ) {
			$currency = self::normalize_market_group( isset( $payload['currency'] ) && is_array( $payload['currency'] ) ? $payload['currency'] : array() );
			$gold     = self::normalize_market_group( isset( $payload['gold'] ) && is_array( $payload['gold'] ) ? $payload['gold'] : array() );
			$crypto   = self::normalize_market_group( isset( $payload['cryptocurrency'] ) && is_array( $payload['cryptocurrency'] ) ? $payload['cryptocurrency'] : array() );

			return array(
				'currency'       => $currency,
				'gold'           => $gold,
				'cryptocurrency' => $crypto,
				'hashes'         => array(
					'currency' => md5( wp_json_encode( $currency ) ),
					'gold'     => md5( wp_json_encode( $gold ) ),
				),
			);
		}

		private static function normalize_market_group( $items ) {
			$rates = array();
			foreach ( (array) $items as $item ) {
				if ( ! is_array( $item ) || empty( $item['symbol'] ) || ! isset( $item['price'] ) ) {
					continue;
				}

				$symbol = strtoupper( preg_replace( '/[^A-Z0-9_]/', '', (string) $item['symbol'] ) );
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
			$symbol = strtoupper( preg_replace( '/[^A-Z0-9_]/', '', (string) $symbol ) );
			if ( '' === $symbol || empty( $rates[ $symbol ]['price'] ) ) {
				return 0.0;
			}

			return (float) $rates[ $symbol ]['price'];
		}

		private static function market_group_changed( $previous_data, $new_data, $group ) {
			$group = sanitize_key( (string) $group );
			$old   = isset( $previous_data[ $group ] ) && is_array( $previous_data[ $group ] ) ? $previous_data[ $group ] : array();
			$new   = isset( $new_data[ $group ] ) && is_array( $new_data[ $group ] ) ? $new_data[ $group ] : array();

			if ( empty( $old ) && empty( $new ) ) {
				return false;
			}

			return md5( wp_json_encode( $old ) ) !== md5( wp_json_encode( $new ) );
		}

		private static function market_value_changed( $previous_data, $new_data, $group, $symbol, $threshold_percent = 0 ) {
			$group  = sanitize_key( (string) $group );
			$symbol = strtoupper( preg_replace( '/[^A-Z0-9_]/', '', (string) $symbol ) );

			$old_rate = isset( $previous_data[ $group ][ $symbol ]['price'] ) ? (float) $previous_data[ $group ][ $symbol ]['price'] : 0;
			$new_rate = isset( $new_data[ $group ][ $symbol ]['price'] ) ? (float) $new_data[ $group ][ $symbol ]['price'] : 0;

			if ( $old_rate <= 0 && $new_rate > 0 ) {
				return true;
			}

			if ( $old_rate <= 0 || $new_rate <= 0 ) {
				return false;
			}

			$change_percent = abs( ( $new_rate - $old_rate ) / $old_rate ) * 100;
			return $change_percent > max( 0, (float) $threshold_percent );
		}

		public static function sync_all_products() {
			if ( ! self::is_woocommerce_ready() ) {
				return 0;
			}

			$market_data = self::get_market_data();
			if ( empty( $market_data['currency'] ) && empty( $market_data['gold'] ) ) {
				$refreshed = self::refresh_rates( false );
				if ( is_wp_error( $refreshed ) ) {
					return 0;
				}

				$market_data = self::get_market_data();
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
				update_option( self::OPTION_LAST_SYNC, time(), false );
				return 0;
			}

			$sync_count = 0;
			foreach ( $query->posts as $product_id ) {
				$mode = self::get_product_mode( (int) $product_id );
				if ( 'manual' === $mode ) {
					continue;
				}

				if ( self::sync_product( (int) $product_id, false ) ) {
					$sync_count++;
				}
			}

			update_option( self::OPTION_LAST_SYNC, time(), false );
			return $sync_count;
		}

		public static function sync_product( $product_id, $refresh_rate = true ) {
			if ( ! self::is_woocommerce_ready() ) {
				return false;
			}

			$enabled = get_post_meta( $product_id, self::META_ENABLED, true );
			if ( 'yes' !== $enabled ) {
				return false;
			}

			$mode = self::get_product_mode( $product_id );
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				return false;
			}

			$regular_price = '';
			$sale_price    = '';

			if ( 'currency' === $mode ) {
				$amount     = self::normalize_numeric( get_post_meta( $product_id, self::META_SOURCE_AMOUNT, true ) );
				$sale_value = self::normalize_numeric( get_post_meta( $product_id, self::META_SOURCE_SALE_AMOUNT, true ) );
				$rate       = self::get_market_rate( 'currency', self::get_source_currency() );

				if ( $rate <= 0 && $refresh_rate ) {
					$refreshed = self::refresh_rates( false );
					if ( ! is_wp_error( $refreshed ) ) {
						$rate = self::get_market_rate( 'currency', self::get_source_currency() );
					}
				}

				if ( $rate <= 0 || $amount <= 0 ) {
					return false;
				}

				$regular_price = self::convert_amount( $amount, $rate );
				if ( $sale_value > 0 ) {
					$sale_price = self::convert_amount( $sale_value, $rate );
				}
				update_post_meta( $product_id, self::META_LAST_RATE, $rate );
			} elseif ( 'gold' === $mode ) {
				$weight      = self::normalize_numeric( get_post_meta( $product_id, self::META_GOLD_WEIGHT, true ) );
				$gold_symbol = get_post_meta( $product_id, self::META_GOLD_SYMBOL, true );
				$gold_symbol = $gold_symbol ? $gold_symbol : self::get_gold_symbol();
				$gold_rate   = self::get_market_rate( 'gold', $gold_symbol );
				$work_per_g  = self::normalize_numeric( get_post_meta( $product_id, self::META_GOLD_WORK_PER_G, true ) );
				$fixed_work  = self::normalize_numeric( get_post_meta( $product_id, self::META_GOLD_FIXED_WORK, true ) );
				$extra_fee   = self::normalize_numeric( get_post_meta( $product_id, self::META_GOLD_EXTRA_FEE, true ) );

				if ( $gold_rate <= 0 && $refresh_rate ) {
					$refreshed = self::refresh_rates( false );
					if ( ! is_wp_error( $refreshed ) ) {
						$gold_rate = self::get_market_rate( 'gold', $gold_symbol );
					}
				}

				if ( $gold_rate <= 0 || $weight <= 0 ) {
					return false;
				}

				$regular_price = round( ( $weight * $gold_rate ) + ( $weight * $work_per_g ) + $fixed_work + $extra_fee );
				update_post_meta( $product_id, self::META_LAST_RATE, $gold_rate );
			} else {
				$manual_price = self::normalize_numeric( get_post_meta( $product_id, self::META_MANUAL_PRICE, true ) );
				$manual_sale  = self::normalize_numeric( get_post_meta( $product_id, self::META_MANUAL_SALE_PRICE, true ) );

				if ( $manual_price <= 0 ) {
					return false;
				}

				$regular_price = $manual_price;
				if ( $manual_sale > 0 ) {
					$sale_price = $manual_sale;
				}
			}

			$active_price = '' !== $sale_price ? $sale_price : $regular_price;

			self::$is_syncing = true;
			try {
				$product->set_regular_price( self::format_price( $regular_price ) );
				$product->set_sale_price( '' !== $sale_price ? self::format_price( $sale_price ) : '' );
				$product->set_price( self::format_price( $active_price ) );
				$product->save();
			} finally {
				self::$is_syncing = false;
			}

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

		private function count_managed_products() {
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

			$counts = array(
				'total'    => 0,
				'currency' => 0,
				'gold'     => 0,
				'manual'   => 0,
			);

			foreach ( $query->posts as $product_id ) {
				$mode = self::get_product_mode( (int) $product_id );
				$counts['total']++;
				if ( isset( $counts[ $mode ] ) ) {
					$counts[ $mode ]++;
				}
			}

			return $counts;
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
